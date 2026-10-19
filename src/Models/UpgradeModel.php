<?php
/**
 * UpgradeModel - the SMB→Enterprise upgrade wizard engine (FR-UPG) and the SINGLE
 * writer of tier='enterprise' (FR-TIER-04 / INV-3).
 *
 * The wizard is resumable (FR-UPG-02): progress lives in `upgrade_sessions` and the
 * tenant keeps operating as SMB throughout (non-blocking, INV-1/INV-2). Flow:
 *   scaffold  → Stage 1: org scaffolding (Main Location + company details)   FR-UPG-03
 *   enrich    → Stage 2: catalog enrichment, category-inherited + overrides   FR-UPG-04/05
 *   preview   → Stage 3: dry-run summary of what commit will do              FR-UPG-06/07
 *   commit    → atomic: snapshot → backfill → tier='enterprise'              FR-UPG-08..13
 *
 * Reconciliation (INV-2): the backfill CREATES enterprise structures and never
 * rewrites SMB history. Downgrade HIDES (never deletes) so re-upgrade restores
 * without re-entry (FR-TIER-07/08). Every multi-table write is transactional.
 */
class UpgradeModel
{
    public const STAGES = ['scaffold', 'enrich', 'preview'];

    // ── Session lifecycle ────────────────────────────────────────────────────────

    /** The tenant's active (in_progress) upgrade session, creating one if absent. */
    public static function session(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $row = Database::fetchOne(
            "SELECT * FROM upgrade_sessions
             WHERE tenant_id = ? AND status = 'in_progress'
             ORDER BY id DESC LIMIT 1",
            [$tenantId]
        );
        if ($row) return $row;

        Database::query(
            "INSERT INTO upgrade_sessions (tenant_id, status, stage, data)
             VALUES (?, 'in_progress', 'scaffold', '{}')",
            [$tenantId]
        );
        return Database::fetchOne('SELECT * FROM upgrade_sessions WHERE id = ?', [(int)Database::lastInsertId()]);
    }

    /** Decoded `data` payload of the active session. */
    public static function data(?int $tenantId = null): array
    {
        $s = self::session($tenantId);
        $d = json_decode($s['data'] ?? '{}', true);
        return is_array($d) ? $d : [];
    }

    /**
     * Merge a stage's payload into the session data and advance the recorded stage.
     * $patch is shallow-merged at the top level (e.g. ['scaffold'=>[...]]).
     */
    public static function saveStage(string $stage, array $patch, ?int $tenantId = null): void
    {
        $tenantId ??= Tenant::id();
        $s    = self::session($tenantId);
        $data = json_decode($s['data'] ?? '{}', true);
        if (!is_array($data)) $data = [];
        foreach ($patch as $k => $v) { $data[$k] = $v; }

        Database::query(
            'UPDATE upgrade_sessions SET data = ?, stage = ? WHERE id = ?',
            [json_encode($data), $stage, $s['id']]
        );
    }

    /** Abandon the active session (tenant stays SMB, nothing else changes). */
    public static function abandon(?int $tenantId = null): void
    {
        $tenantId ??= Tenant::id();
        Database::query(
            "UPDATE upgrade_sessions SET status = 'abandoned'
             WHERE tenant_id = ? AND status = 'in_progress'",
            [$tenantId]
        );
    }

    // ── Catalog (pulled up for enrichment + preview) - FR-UPG-04 ─────────────────

    /** Active catalog grouped by category, each with its products and on-hand qty. */
    public static function catalog(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $rows = Database::fetchAll(
            "SELECT COALESCE(c.id,0) AS category_id,
                    COALESCE(c.name,'Uncategorised') AS category_name,
                    p.id AS product_id, p.name AS product_name,
                    COALESCE(i.quantity,0) AS quantity
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             LEFT JOIN inventory  i ON i.product_id = p.id AND i.tenant_id = p.tenant_id
             WHERE p.is_deleted = 0 AND p.tenant_id = ?
             ORDER BY category_name, p.name",
            [$tenantId]
        );
        $grouped = [];
        foreach ($rows as $r) {
            $cid = (int)$r['category_id'];
            if (!isset($grouped[$cid])) {
                $grouped[$cid] = ['category_id' => $cid, 'category_name' => $r['category_name'], 'products' => []];
            }
            $grouped[$cid]['products'][] = [
                'product_id' => (int)$r['product_id'],
                'product_name' => $r['product_name'],
                'quantity' => (float)$r['quantity'],
            ];
        }
        return array_values($grouped);
    }

    /**
     * Resolve the effective enrichment for one product: its category defaults with
     * per-product overrides applied on top (FR-UPG-05). Empty array when nothing set.
     */
    public static function effectiveEnrichment(int $categoryId, int $productId, array $data): array
    {
        $enr  = $data['enrichment'] ?? [];
        $cat  = $enr['categories'][(string)$categoryId] ?? ($enr['categories'][$categoryId] ?? []);
        $over = $enr['overrides'][(string)$productId]   ?? ($enr['overrides'][$productId]   ?? []);
        return array_merge(is_array($cat) ? $cat : [], is_array($over) ? $over : []);
    }

    // ── Preview (dry-run) - FR-UPG-06 ────────────────────────────────────────────

    /** Summary of everything the commit will create/change, for confirmation. */
    public static function preview(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $data     = self::data($tenantId);
        $catalog  = self::catalog($tenantId);

        $productCount = 0; $taxClassified = 0; $batchTracked = 0;
        $suppliers = [];
        foreach ($catalog as $cat) {
            foreach ($cat['products'] as $p) {
                $productCount++;
                $eff = self::effectiveEnrichment($cat['category_id'], $p['product_id'], $data);
                if (!empty($eff['tax_class']))    $taxClassified++;
                if (!empty($eff['batch_tracked'])) $batchTracked++;
                if (!empty($eff['default_supplier'])) $suppliers[trim($eff['default_supplier'])] = true;
            }
        }

        $mainLocation = trim($data['scaffold']['main_location_name'] ?? '') ?: 'Main Location';

        return [
            'main_location'   => $mainLocation,
            'product_count'   => $productCount,   // all assigned to Main Location (FR-UPG-09)
            'category_count'  => count($catalog),
            'tax_classified'  => $taxClassified,
            'batch_tracked'   => $batchTracked,
            'supplier_count'  => count($suppliers),
            'company'         => trim($data['scaffold']['company_legal_name'] ?? ''),
        ];
    }

    // ── Commit - the single tier='enterprise' writer (FR-TIER-04, FR-UPG-08) ─────

    /**
     * Atomically activate Enterprise for the current tenant. Snapshots state, backfills
     * SMB data into enterprise structures, then flips tier. Idempotent w.r.t. existing
     * enterprise rows so a re-upgrade after downgrade restores hidden data (FR-TIER-07).
     *
     * @return array{success:bool, error?:string, location_id?:int, products_assigned?:int}
     */
    public static function commit(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();

        $tenant = Database::fetchOne('SELECT id, tier, enterprise_eligible FROM tenants WHERE id = ?', [$tenantId]);
        if (!$tenant) return ['success' => false, 'error' => 'Tenant not found.'];
        if ($tenant['tier'] === 'enterprise') return ['success' => false, 'error' => 'Already on the Enterprise tier.'];
        if ((int)$tenant['enterprise_eligible'] !== 1) {
            return ['success' => false, 'error' => 'Not eligible for Enterprise. Ask an administrator to grant access.'];
        }

        $data = self::data($tenantId);
        $mainLocationName = trim($data['scaffold']['main_location_name'] ?? '') ?: 'Main Location';

        Database::beginTransaction();
        try {
            // 1) Snapshot current state for recoverability (FR-UPG-08 / NFR-REL-03).
            self::snapshot($tenantId, 'upgrade', $data, 'Pre-commit snapshot');

            // 2) Main Location - reuse if a re-upgrade left one behind (hide-don't-delete).
            $locationId = \Ims\Modules\Locations\LocationService::ensureMain($tenantId, $mainLocationName);
            if (!Database::fetchValue('SELECT 1 FROM locations WHERE tenant_id = ? AND name = ? AND id <> ?', [$tenantId, $mainLocationName, $locationId])) {
                Database::query('UPDATE locations SET name = ?, is_active = 1 WHERE id = ? AND tenant_id = ?', [$mainLocationName, $locationId, $tenantId]);
            }

            // Main holds what other locations do not (F-054).
            $assigned = (int)Database::fetchValue('SELECT COUNT(*) FROM inventory WHERE tenant_id = ?', [$tenantId]);
            \Ims\Modules\Stock\Stock::clearLocation($tenantId, $locationId);

            // 4) Owner mapping (FR-UPG-10 / FR-RBAC): seed the built-in roles and make the
            //    founding tenant_admin the Owner. The admin keeps role='tenant_admin' (still
            //    treated as Owner by Permission), and also gets the Owner role_id for clarity.
            $roleIds = RoleModel::ensureSystemRoles($tenantId);
            if (!empty($roleIds['Owner'])) {
                Database::query(
                    "UPDATE users SET role_id = ? WHERE tenant_id = ? AND role = 'tenant_admin' AND role_id IS NULL",
                    [$roleIds['Owner'], $tenantId]
                );
            }

            // The wizard's choices are applied, not just shown (F-054): tax class, batch tracking, supplier.
            $classes = array_column(Database::fetchAll('SELECT id, name FROM tax_classes WHERE tenant_id = ? AND is_active = 1', [$tenantId]), 'id', 'name');
            $classes = array_change_key_case($classes, CASE_LOWER);
            foreach (self::catalog($tenantId) as $cat) {
                foreach ($cat['products'] as $p) {
                    $eff = self::effectiveEnrichment($cat['category_id'], $p['product_id'], $data);
                    $cid = $classes[strtolower(trim((string)($eff['tax_class'] ?? '')))] ?? null;
                    if ($cid) Database::query('UPDATE products SET tax_class_id = ? WHERE id = ? AND tenant_id = ?', [(int)$cid, $p['product_id'], $tenantId]);
                    if (!empty($eff['batch_tracked'])) Database::query('UPDATE products SET is_batch_tracked = 1 WHERE id = ? AND tenant_id = ?', [$p['product_id'], $tenantId]);
                    $sup = trim((string)($eff['default_supplier'] ?? ''));
                    if ($sup !== '' && !Database::fetchValue('SELECT 1 FROM suppliers WHERE tenant_id = ? AND name = ?', [$tenantId, $sup])) SupplierModel::create(['name' => $sup], $tenantId);
                }
            }
            // The owner picks the day mode and costing at upgrade; the defaults keep today's behaviour.
            $mode = ($data['scaffold']['operating_mode'] ?? 'continuous') === 'daily' ? 'daily' : 'continuous';
            Database::query("INSERT IGNORE INTO tenant_settings (tenant_id, `key`, `value`, updated_at) VALUES (?, 'stock.costing', '\"fifo\"', NOW())", [$tenantId]);

            // 5) Flip tier - the ONLY write of tier='enterprise' in the codebase (FR-TIER-04).
            //    Also default operating_mode to 'continuous' (FR-RECON-10, BUSINESS-DAY-MODEL.md Sec. 6):
            //    Enterprise trades without a day gate out of the box; the tenant can still switch
            //    back to 'daily' from Cash-up settings if they genuinely want the SMB lifecycle.
            Database::query(
                "UPDATE tenants SET tier = 'enterprise', tier_activated_at = NOW(), operating_mode = ? WHERE id = ?",
                [$mode, $tenantId]
            );

            // 6) Close the wizard session.
            Database::query(
                "UPDATE upgrade_sessions SET status = 'committed', stage = 'preview'
                 WHERE tenant_id = ? AND status = 'in_progress'",
                [$tenantId]
            );

            Database::commit();
            return ['success' => true, 'location_id' => $locationId, 'products_assigned' => $assigned];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Enterprise upgrade commit failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Upgrade failed and was rolled back. You remain on SMB.'];
        }
    }

    // ── Downgrade - non-destructive (FR-TIER-07/08) ──────────────────────────────

    /**
     * Enterprise→SMB. Hides enterprise data (never deletes): tier flips to 'smb' and the
     * enterprise rows (locations, stock_by_location) are retained, gated off by Tier. A
     * later re-upgrade reuses them, so nothing is re-entered (FR-TIER-07). Writes 'smb'
     * only - never 'enterprise' (that stays the commit's exclusive right, FR-TIER-04).
     */
    public static function downgrade(string $note = '', ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $tenant = Database::fetchOne('SELECT id, tier FROM tenants WHERE id = ?', [$tenantId]);
        if (!$tenant) return ['success' => false, 'error' => 'Tenant not found.'];
        if ($tenant['tier'] !== 'enterprise') return ['success' => false, 'error' => 'Tenant is not on Enterprise.'];

        Database::beginTransaction();
        try {
            self::snapshot($tenantId, 'downgrade', self::snapshotState($tenantId), $note ?: 'Downgrade to SMB');
            Database::query(
                "UPDATE tenants SET tier = 'smb', tier_activated_at = NULL WHERE id = ?",
                [$tenantId]
            );
            Database::commit();
            return ['success' => true];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Enterprise downgrade failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Downgrade failed and was rolled back.'];
        }
    }

    // ── Snapshots ────────────────────────────────────────────────────────────────

    /** Capture a point-in-time state blob (tier + inventory + enterprise structures). */
    private static function snapshotState(int $tenantId): array
    {
        return [
            'tenant'            => Database::fetchOne('SELECT tier, enterprise_eligible, tier_activated_at FROM tenants WHERE id = ?', [$tenantId]),
            'inventory'         => Database::fetchAll('SELECT product_id, quantity FROM inventory WHERE tenant_id = ?', [$tenantId]),
            'locations'         => Database::fetchAll('SELECT id, name, is_main, is_active FROM locations WHERE tenant_id = ?', [$tenantId]),
            'stock_by_location' => Database::fetchAll('SELECT location_id, product_id, quantity FROM stock_by_location WHERE tenant_id = ?', [$tenantId]),
        ];
    }

    private static function snapshot(int $tenantId, string $kind, array $extra, string $note): void
    {
        $blob = ['state' => self::snapshotState($tenantId), 'wizard' => $extra];
        Database::query(
            'INSERT INTO tier_snapshots (tenant_id, kind, snapshot, note) VALUES (?, ?, ?, ?)',
            [$tenantId, $kind, json_encode($blob), $note]
        );
    }
}
