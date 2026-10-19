<?php
use Bizlq\Core\Time;

/**
 * FeedModel - the change feed to the CRM (docs/CRM-INTEGRATION-PLAN.md Sec. 4).
 *
 * `integration_feed` holds pointers only (entity + id), written INSIDE the transaction of the change that caused
 * them, so a sale cannot commit without its pointer and a rolled-back sale leaves none. The CRM reads the feed
 * through changes.php, which renders each entity's CURRENT state when it is read: every event is an idempotent
 * upsert, so a sale created and then voided is simply read as voided, in whatever order the pointers are seen.
 *
 * Nothing here is tenant-session based: it is called from the internal API (no session) with explicit tenant ids.
 */
class FeedModel
{
    public const WATERMARK = 'feed_purged_through';
    public const CURSOR    = 'crm_cursor';

    // ── writing ───────────────────────────────────────────────────────────────

    /**
     * Add a pointer. Call it inside the caller's open transaction. A no-op when the integration is off for the
     * tenant, which is what keeps the IMS byte-identical to before when the switches are off.
     */
    public static function record(int $tenantId, string $entity, int $entityId): void
    {
        if (!Crm::tenantEnabled($tenantId)) return;
        Database::query('INSERT INTO integration_feed (tenant_id, entity, entity_id) VALUES (?,?,?)', [$tenantId, $entity, $entityId]);
    }

    // ── state ─────────────────────────────────────────────────────────────────

    public static function state(string $name, ?string $default = null): ?string
    {
        $v = Database::fetchValue('SELECT value FROM integration_state WHERE name = ?', [$name]);
        return $v === false ? $default : (string)$v;
    }

    public static function setState(string $name, string $value): void
    {
        Database::query('INSERT INTO integration_state (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$name, $value]);
    }

    // The feed's generation id; the CRM resyncs when it changes (CRM-006).
    public static function epoch(): string
    {
        $e = self::state('feed_epoch');
        if ($e === null) { $e = bin2hex(random_bytes(8)); self::setState('feed_epoch', $e); }
        return $e;
    }

    public static function rotateEpoch(): string
    {
        $e = bin2hex(random_bytes(8));
        self::setState('feed_epoch', $e);
        return $e;
    }

    public static function headId(): int
    {
        return (int)Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM integration_feed');
    }

    /** The highest feed id ever purged (0 if nothing has been). A cursor below it has lost events. */
    public static function purgedThrough(): int
    {
        return (int)self::state(self::WATERMARK, '0');
    }

    public static function oldestRetainedId(): int
    {
        return (int)Database::fetchValue('SELECT COALESCE(MIN(id), 0) FROM integration_feed');
    }

    // ── reading: the page the CRM pulls ───────────────────────────────────────

    /**
     * One page of the feed after $afterId.
     *
     * @return array{resync:bool, head_id:int, oldest_retained_id?:int, next_after_id?:?int, events?:array}
     */
    public static function page(int $afterId, int $limit): array
    {
        $afterId = max($afterId, 0);
        $limit   = min(max($limit, 1), 500);
        $head    = self::headId();

        // Never skip ahead silently (Sec. 4.6): a cursor below the purge watermark has lost events it never saw.
        if ($afterId < self::purgedThrough()) {
            $oldest = self::oldestRetainedId();
            return ['resync' => true, 'head_id' => $head, 'oldest_retained_id' => $oldest > 0 ? $oldest : $head];
        }

        // Pointers of businesses that are switched off are passed over (a later enable runs a snapshot).
        $rows = Database::fetchAll(
            'SELECT f.id, f.tenant_id, f.entity, f.entity_id, f.created_at
               FROM integration_feed f JOIN tenants t ON t.id = f.tenant_id AND t.crm_enabled = 1
              WHERE f.id > ? ORDER BY f.id LIMIT ' . ($limit + 1),
            [$afterId]
        );
        $more = count($rows) > $limit;
        if ($more) array_pop($rows);

        // Repeated pointers to the same entity are rendered once, at the position of the latest.
        $latest = [];
        foreach ($rows as $r) $latest[$r['tenant_id'] . ':' . $r['entity'] . ':' . $r['entity_id']] = $r;

        $events = [];
        foreach ($latest as $r) {
            $ev = $r['entity'] === 'sale'
                ? self::saleEvent((int)$r['entity_id'], (int)$r['tenant_id'], (int)$r['id'], $r['created_at'])
                : self::customerEvent((int)$r['entity_id'], (int)$r['tenant_id'], (int)$r['id'], $r['created_at']);
            if ($ev) $events[] = $ev;
        }
        return [
            'resync'        => false,
            'head_id'       => $head,
            'next_after_id' => $more && $rows ? (int)end($rows)['id'] : null,
            'events'        => $events,
        ];
    }

    // ── rendering ─────────────────────────────────────────────────────────────

    /** The sale as it is now, or null when it has no phone (it is not synced) or belongs to another tenant. */
    public static function saleEvent(int $saleId, int $tenantId, int $feedId = 0, ?string $occurredAt = null): ?array
    {
        $data = self::saleData($saleId, $tenantId);
        if ($data === null) return null;
        return [
            'feed_id' => $feedId, 'type' => 'sale.upserted', 'tenant_id' => $tenantId,
            'occurred_at' => Time::toIso($occurredAt ?? date('Y-m-d H:i:s')), 'data' => $data,
        ];
    }

    public static function customerEvent(int $customerId, int $tenantId, int $feedId = 0, ?string $occurredAt = null): ?array
    {
        $data = self::customerData($customerId, $tenantId);
        if ($data === null) return null;
        return [
            'feed_id' => $feedId, 'type' => 'customer.upserted', 'tenant_id' => $tenantId,
            'occurred_at' => Time::toIso($occurredAt ?? date('Y-m-d H:i:s')), 'data' => $data,
        ];
    }

    /** Wire shape of a sale (contracts/v1/sale.upserted.json). The tenant id in the query is the isolation guarantee. */
    public static function saleData(int $saleId, int $tenantId): ?array
    {
        $s = Database::fetchOne(
            'SELECT s.*, l.name AS location_name, u.username AS recorder
               FROM sales s
               LEFT JOIN locations l ON l.id = s.location_id AND l.tenant_id = s.tenant_id
               LEFT JOIN users u ON u.id = s.created_by AND u.tenant_id = s.tenant_id
              WHERE s.id = ? AND s.tenant_id = ?',
            [$saleId, $tenantId]
        );
        if (!$s || !Phone::normalize((string)($s['customer_phone'] ?? ''))) return null;

        $items = [];
        foreach (Database::fetchAll(
            'SELECT si.product_id, p.name, p.unit, si.quantity, si.unit_price, si.line_revenue, si.tax_amount
               FROM sale_items si JOIN products p ON p.id = si.product_id AND p.tenant_id = si.tenant_id
              WHERE si.sale_id = ? AND si.tenant_id = ? ORDER BY si.id',
            [$saleId, $tenantId]
        ) as $i) {
            $q = (float)$i['quantity'];
            $items[] = [
                'product_id' => (int)$i['product_id'], 'name' => (string)$i['name'],
                'qty' => $q == floor($q) ? (int)$q : $q, 'unit' => (string)$i['unit'],
                'unit_price_kobo' => (int)$i['unit_price'],
                // Net of any discount plus its tax, so the lines add up to total_kobo.
                'line_total_kobo' => (int)$i['line_revenue'] + (int)$i['tax_amount'],
            ];
        }

        return [
            'sale_id' => (int)$s['id'], 'sale_ref' => '#' . $s['id'],
            'status' => $s['status'] === 'cancelled' ? 'cancelled' : 'completed',
            'sold_at' => Time::toIso($s['created_at']), 'business_date' => $s['sale_date'],
            'voided_at' => Time::toIso($s['voided_at'] ?? null),
            'total_kobo' => (int)$s['gross_total'], 'tax_kobo' => (int)$s['tax_total'], 'discount_kobo' => (int)$s['discount_total'],
            'payment_method' => $s['payment_method'] ?? null, 'payment_ref' => $s['payment_ref'] ?? null, 'order_ref' => $s['order_ref'] ?? null,
            'location' => $s['location_id'] ? ['id' => (int)$s['location_id'], 'name' => (string)$s['location_name']] : null,
            'items' => $items,
            'customer' => [
                'phone' => $s['customer_phone'], 'name' => $s['customer_name'] !== '' ? $s['customer_name'] : null,
                'ims_customer_id' => $s['customer_id'] ? (int)$s['customer_id'] : null,
            ],
            'recorded_by' => $s['created_by'] ? ['user_id' => (int)$s['created_by'], 'name' => (string)$s['recorder']] : null,
        ];
    }

    /** Wire shape of an Enterprise customer; null when it has no valid phone (an IMS-only credit account). */
    public static function customerData(int $customerId, int $tenantId): ?array
    {
        $c = Database::fetchOne('SELECT * FROM customers WHERE id = ? AND tenant_id = ?', [$customerId, $tenantId]);
        if ($c && !empty($c['erased_at'])) {
            return ['ims_customer_id' => (int)$c['id'], 'name' => 'Erased customer', 'phone' => null, 'email' => null, 'is_active' => false, 'erased' => true];
        }
        if (!$c || empty($c['phone_e164'])) return null;
        return [
            'ims_customer_id' => (int)$c['id'], 'name' => (string)$c['name'], 'phone' => $c['phone_e164'],
            'email' => ($c['email'] ?? '') !== '' ? $c['email'] : null, 'is_active' => (int)$c['is_active'] === 1,
        ];
    }

    /** Re-render one entity (the CRM's Retry). The feed id is that of its newest pointer, or the head when it has none. */
    public static function entityEvent(string $entity, int $id, int $tenantId): ?array
    {
        $p = Database::fetchOne(
            'SELECT id, created_at FROM integration_feed WHERE tenant_id = ? AND entity = ? AND entity_id = ? ORDER BY id DESC LIMIT 1',
            [$tenantId, $entity, $id]
        );
        $feedId = $p ? (int)$p['id'] : max(self::headId(), 1);
        return $entity === 'sale'
            ? self::saleEvent($id, $tenantId, $feedId, $p['created_at'] ?? null)
            : self::customerEvent($id, $tenantId, $feedId, $p['created_at'] ?? null);
    }

    /** The tenant that owns an entity (the entity endpoint takes no tenant id), or null. */
    public static function ownerOf(string $entity, int $id): ?int
    {
        $t = Database::fetchValue($entity === 'sale' ? 'SELECT tenant_id FROM sales WHERE id = ?' : 'SELECT tenant_id FROM customers WHERE id = ?', [$id]);
        return $t === false ? null : (int)$t;
    }

    // ── snapshot (first-time backfill and resync) ─────────────────────────────

    /**
     * A page of live rows in the event data shape plus `id`. Only businesses switched on are served; for any other
     * tenant the answer is an empty page (never an error), so one disabled business cannot abort a resync that
     * covers every business the CRM holds a mirror of.
     *
     * @return array{data:array, next_after_id:?int, enabled:bool}
     */
    public static function snapshot(string $kind, int $tenantId, int $afterId, int $limit): array
    {
        $limit = min(max($limit, 1), 500);
        if (!Crm::tenantEnabled($tenantId)) return ['data' => [], 'next_after_id' => null, 'enabled' => false];

        $ids = $kind === 'sales'
            ? Database::fetchAll(
                "SELECT id FROM sales WHERE tenant_id = ? AND id > ? AND customer_phone IS NOT NULL AND customer_phone <> '' ORDER BY id LIMIT " . ($limit + 1),
                [$tenantId, max($afterId, 0)])
            : Database::fetchAll(
                'SELECT id FROM customers WHERE tenant_id = ? AND id > ? AND phone_e164 IS NOT NULL ORDER BY id LIMIT ' . ($limit + 1),
                [$tenantId, max($afterId, 0)]);
        $more = count($ids) > $limit;
        if ($more) array_pop($ids);

        $data = [];
        foreach ($ids as $r) {
            $d = $kind === 'sales' ? self::saleData((int)$r['id'], $tenantId) : self::customerData((int)$r['id'], $tenantId);
            if ($d !== null) $data[] = ['id' => (int)$r['id']] + $d;
        }
        return ['data' => $data, 'next_after_id' => $more && $ids ? (int)end($ids)['id'] : null, 'enabled' => true];
    }

    // ── acknowledgement ───────────────────────────────────────────────────────

    /**
     * Record what the CRM reports: the cursor, what it could not apply, and the CRM ids to link back. Ids are
     * global (auto-increment), so a link updates the one row that has that id.
     */
    public static function acknowledge(array $ack): void
    {
        $through = max((int)($ack['through_id'] ?? 0), 0);
        Database::beginTransaction();
        try {
            if ($through > (int)self::state(self::CURSOR, '0') || !empty($ack['reset_cursor'])) self::setState(self::CURSOR, (string)$through);
            self::setState('crm_last_ack_at', date('Y-m-d H:i:s'));

            foreach ((array)($ack['failed'] ?? []) as $f) {
                $entity = $f['entity'] ?? '';
                if (!in_array($entity, ['sale', 'customer'], true)) continue;
                $tenant = self::ownerOf($entity, (int)$f['entity_id']);
                if ($tenant === null || (isset($f['tenant_id']) && (int)$f['tenant_id'] !== $tenant)) continue;
                Database::query(
                    'INSERT INTO integration_failures (tenant_id, feed_id, entity, entity_id, code, message) VALUES (?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE feed_id = VALUES(feed_id), code = VALUES(code), message = VALUES(message), reported_at = NOW()',
                    [$tenant, (int)($f['feed_id'] ?? 0), $entity, (int)$f['entity_id'], substr((string)($f['code'] ?? 'error'), 0, 60), substr((string)($f['message'] ?? ''), 0, 300)]
                );
            }
            foreach ((array)($ack['links'] ?? []) as $l) {
                $entity = $l['entity'] ?? '';
                $crmId  = (int)($l['crm_customer_id'] ?? 0);
                if (!in_array($entity, ['sale', 'customer'], true) || $crmId <= 0) continue;
                // Only a business with Customer sync on can link.
                $owner = self::ownerOf($entity, (int)$l['entity_id']);
                if ($owner === null || (isset($l['tenant_id']) && (int)$l['tenant_id'] !== $owner) || !(int)Database::fetchValue('SELECT crm_enabled FROM tenants WHERE id = ?', [$owner])) continue;
                Database::query($entity === 'sale' ? 'UPDATE sales SET crm_customer_id = ? WHERE id = ?' : 'UPDATE customers SET crm_customer_id = ? WHERE id = ?', [$crmId, (int)$l['entity_id']]);
                // An entity that now links has been applied: its earlier failure is resolved.
                Database::query('DELETE FROM integration_failures WHERE entity = ? AND entity_id = ?', [$entity, (int)$l['entity_id']]);
            }
            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
    }

    // ── retention ─────────────────────────────────────────────────────────────

    /**
     * Purge feed rows older than the retention, never below the safe minimum, and move the watermark so a cursor
     * that has fallen behind gets `resync_needed` instead of a silent gap. Returns the number purged.
     */
    public static function purge(): int
    {
        if (($w = Crm::retentionWarning()) !== null) Logger::warning($w);
        $days = Crm::retentionDays();
        $top = Database::fetchValue('SELECT MAX(id) FROM integration_feed WHERE created_at < (NOW() - INTERVAL ? DAY)', [$days]);
        if ($top === null || $top === false) return 0;
        Database::beginTransaction();
        try {
            $n = Database::query('DELETE FROM integration_feed WHERE id <= ?', [(int)$top])->rowCount();
            if ((int)$top > self::purgedThrough()) self::setState(self::WATERMARK, (string)(int)$top);
            Database::commit();
            return $n;
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
    }

    // ── enabling a business ───────────────────────────────────────────────────

    /**
     * Switch the integration on for one business: make sure every Enterprise customer's normalised phone is filled in
     * (the snapshot and the lookup read it), then set the flag. Safe to repeat. Returns what the CRM should end up
     * holding, so the owner can compare after the backfill: sales with a phone, customers with a valid phone.
     */
    public static function enableTenant(int $tenantId): array
    {
        $set = Database::getInstance()->prepare('UPDATE customers SET phone_e164 = ? WHERE id = ? AND tenant_id = ?');
        foreach (Database::fetchAll("SELECT id, phone, phone_e164 FROM customers WHERE tenant_id = ? AND phone IS NOT NULL AND phone <> ''", [$tenantId]) as $c) {
            $norm = Phone::normalize((string)$c['phone']);
            if ($norm !== ($c['phone_e164'] ?? null)) $set->execute([$norm, $c['id'], $tenantId]);
        }
        Database::query('UPDATE tenants SET crm_enabled = 1 WHERE id = ?', [$tenantId]);
        Crm::flush();
        return self::counts($tenantId);
    }

    public static function disableTenant(int $tenantId): void
    {
        Database::query('UPDATE tenants SET crm_enabled = 0 WHERE id = ?', [$tenantId]);
        Crm::flush();
    }

    /** What the CRM should hold for this business once it has caught up. */
    public static function counts(int $tenantId): array
    {
        return [
            'sales_with_phone'     => (int)Database::fetchValue("SELECT COUNT(*) FROM sales WHERE tenant_id = ? AND customer_phone IS NOT NULL AND customer_phone <> ''", [$tenantId]),
            'completed_with_phone' => (int)Database::fetchValue("SELECT COUNT(*) FROM sales WHERE tenant_id = ? AND customer_phone IS NOT NULL AND customer_phone <> '' AND status = 'completed'", [$tenantId]),
            'customers_with_phone' => (int)Database::fetchValue('SELECT COUNT(*) FROM customers WHERE tenant_id = ? AND phone_e164 IS NOT NULL', [$tenantId]),
            'distinct_phones'      => (int)Database::fetchValue("SELECT COUNT(DISTINCT customer_phone) FROM sales WHERE tenant_id = ? AND customer_phone IS NOT NULL AND customer_phone <> ''", [$tenantId]),
        ];
    }

    // ── the Customer sync panel ───────────────────────────────────────────────

    /** Numbers for the panel and the health check: pending, oldest pending age, last acknowledgement, failures. */
    public static function stats(?int $tenantId = null): array
    {
        $cursor = (int)self::state(self::CURSOR, '0');
        $where  = $tenantId ? ' AND f.tenant_id = ' . (int)$tenantId : '';
        $row = Database::fetchOne(
            "SELECT COUNT(*) AS pending, MIN(f.created_at) AS oldest
               FROM integration_feed f JOIN tenants t ON t.id = f.tenant_id AND t.crm_enabled = 1
              WHERE f.id > ?{$where}",
            [$cursor]
        );
        $oldest = $row['oldest'] ?? null;
        $failWhere = $tenantId ? ' WHERE tenant_id = ' . (int)$tenantId : '';
        return [
            'cursor' => $cursor, 'head_id' => self::headId(),
            'pending' => (int)($row['pending'] ?? 0),
            'oldest_pending_age_s' => $oldest ? max(time() - strtotime($oldest), 0) : null,
            'last_ack_at' => self::state('crm_last_ack_at'),
            'failures' => (int)Database::fetchValue('SELECT COUNT(*) FROM integration_failures' . $failWhere),
            'purged_through' => self::purgedThrough(),
            'retention_days' => Crm::retentionDays(), 'retention_warning' => Crm::retentionWarning(),
        ];
    }

    public static function failures(int $tenantId, int $limit = 50): array
    {
        return Database::fetchAll('SELECT * FROM integration_failures WHERE tenant_id = ? ORDER BY reported_at DESC LIMIT ' . (int)$limit, [$tenantId]);
    }

    /** Add a fresh pointer for an entity so the CRM reads it again (the IMS side of a retry). */
    public static function resend(int $tenantId, string $entity, int $entityId): bool
    {
        if (self::ownerOf($entity, $entityId) !== $tenantId) return false;
        Database::query('INSERT INTO integration_feed (tenant_id, entity, entity_id) VALUES (?,?,?)', [$tenantId, $entity, $entityId]);
        Database::query('DELETE FROM integration_failures WHERE tenant_id = ? AND entity = ? AND entity_id = ?', [$tenantId, $entity, $entityId]);
        return true;
    }
}
