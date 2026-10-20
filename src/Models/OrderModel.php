<?php
/**
 * Order requests from the public order page. A customer picks items and sends a request; the business confirms it
 * into a sale (SaleModel::create, so stock, ledger, cost and the customer-sync pointer all behave exactly as for a
 * sale typed at the counter). Nothing is paid here and no stock is held: stock is checked when the request is sent
 * and again, for real, when the business confirms.
 *
 * Every method takes the tenant explicitly: the public page has no signed-in user.
 */
class OrderModel
{
    public const MAX_LINES         = 40;
    public const MAX_QTY           = 9999;
    public const MAX_OPEN_PER_PHONE = 3;
    public const MAX_OPEN_PER_TENANT = 100;
    private const REF_ALPHABET     = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I/L

    /** Names a business may not take as its address (they are real paths or would confuse people). */
    private const RESERVED = ['admin', 'api', 'login', 'register', 'orders', 'order', 'www', 'bizlq', 'ims', 'crm', 'sso', 'test', 'help', 'support'];

    // ── the business's page ───────────────────────────────────────────────────

    /** A usable address: 3 to 40 of a-z, 0-9 and hyphen, starting and ending with a letter or digit. */
    public static function validSlug(string $slug): bool
    {
        return (bool)preg_match('/^[a-z0-9](?:[a-z0-9-]{1,38})[a-z0-9]$/', $slug) && !str_contains($slug, '--') && !in_array($slug, self::RESERVED, true);
    }

    /** Make something typed by a person into a candidate address ("Mama Chidi's Store" becomes mama-chidis-store). */
    public static function slugify(string $text): string
    {
        $s = strtolower(trim($text));
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        return substr(trim($s, '-'), 0, 40);
    }

    /**
     * The business behind an address, only while its page is switched on. 'open' is false when its plan has lapsed
     * (the app is then behind the paywall, so the page says it is not taking orders right now).
     */
    public static function pageFor(string $slug): ?array
    {
        if (!self::validSlug($slug)) return null;
        $t = Database::fetchOne('SELECT * FROM tenants WHERE order_slug = ? AND orders_enabled = 1', [$slug]);
        if (!$t) return null;
        $t['open'] = Plan::accessOf($t) !== 'expired';
        return $t;
    }

    /** @return array{ok:bool, error?:string} */
    public static function saveSettings(int $tenantId, bool $enabled, string $slug, string $intro): array
    {
        $slug  = strtolower(trim($slug));
        $intro = mb_substr(trim($intro), 0, 300);
        if ($enabled && !self::validSlug($slug)) {
            return ['ok' => false, 'error' => 'Choose an address of 3 to 40 letters, numbers or hyphens, such as mama-chidi-store.'];
        }
        if ($slug !== '') {
            if (!self::validSlug($slug)) return ['ok' => false, 'error' => 'That address is not allowed. Use 3 to 40 letters, numbers or hyphens.'];
            $taken = Database::fetchValue('SELECT COUNT(*) FROM tenants WHERE order_slug = ? AND id <> ?', [$slug, $tenantId]);
            if ((int)$taken > 0) return ['ok' => false, 'error' => 'That address is already used by another business. Try another.'];
        }
        Database::query(
            'UPDATE tenants SET orders_enabled = ?, order_slug = ?, order_intro = ? WHERE id = ?',
            [$enabled ? 1 : 0, $slug !== '' ? $slug : null, $intro !== '' ? $intro : null, $tenantId]
        );
        return ['ok' => true];
    }

    // ── what the customer sees ────────────────────────────────────────────────

    // Shown net of open orders; a display hold only.
    // Products orderable now, priced in kobo; cost is never shown.
    public static function catalogue(int $tenantId): array
    {
        return Database::fetchAll(
            "SELECT p.id, p.name, p.unit, p.image_path, p.description, p.selling_price AS price_kobo,
                    COALESCE(i.quantity,0) - COALESCE((SELECT SUM(ol.quantity) FROM order_lines ol JOIN orders o ON o.id = ol.order_id
                        WHERE ol.product_id = p.id AND o.tenant_id = p.tenant_id AND o.status IN ('new','confirming')), 0) AS quantity,
                    COALESCE(c.name, 'Other') AS category
               FROM products p
               LEFT JOIN categories c ON c.id = p.category_id
               LEFT JOIN inventory i ON i.product_id = p.id
              WHERE p.is_deleted = 0 AND p.tenant_id = ? AND p.selling_price > 0
              HAVING quantity > 0
              ORDER BY c.name, p.name",
            [$tenantId]
        );
    }

    /**
     * Take a request from the public page. $input: name, phone, note, qty[product_id] => quantity.
     * Prices always come from the database, never from the browser.
     *
     * @return array{ok:bool, error?:string, ref?:string, token?:string}
     */
    public static function place(int $tenantId, array $input): array
    {
        $name  = trim(mb_substr((string)($input['name'] ?? ''), 0, 160));
        $note  = trim(mb_substr((string)($input['note'] ?? ''), 0, 500));
        $phone = Phone::normalize((string)($input['phone'] ?? ''));
        if (mb_strlen($name) < 2) return ['ok' => false, 'error' => 'Please enter your name.'];
        if ($phone === null)      return ['ok' => false, 'error' => 'Enter a Nigerian mobile number like 0803 123 4567.'];

        $wanted = [];
        foreach ((array)($input['qty'] ?? []) as $pid => $q) {
            $pid = (int)$pid;
            if ($pid <= 0 || !is_scalar($q) || !is_numeric($q)) continue;
            $q = round((float)$q, 4);
            if ($q <= 0) continue;
            if ($q > self::MAX_QTY) return ['ok' => false, 'error' => 'That quantity is too large. Please send a smaller number.'];
            $wanted[$pid] = $q;
        }
        if (!$wanted) return ['ok' => false, 'error' => 'Choose at least one item.'];
        if (count($wanted) > self::MAX_LINES) return ['ok' => false, 'error' => 'That is a lot of different items. Please send two smaller orders.'];

        $open = (int)Database::fetchValue("SELECT COUNT(*) FROM orders WHERE tenant_id = ? AND status IN ('new','confirming')", [$tenantId]);
        if ($open >= self::MAX_OPEN_PER_TENANT) return ['ok' => false, 'error' => 'This business has a lot of orders waiting. Please try again a little later.'];
        $mine = (int)Database::fetchValue("SELECT COUNT(*) FROM orders WHERE tenant_id = ? AND customer_phone = ? AND status IN ('new','confirming')", [$tenantId, $phone]);
        if ($mine >= self::MAX_OPEN_PER_PHONE) return ['ok' => false, 'error' => 'You already have orders waiting with this business. They will contact you soon.'];

        $products = [];
        foreach (self::catalogue($tenantId) as $p) $products[(int)$p['id']] = $p;
        $lines = []; $total = 0;
        foreach ($wanted as $pid => $q) {
            $p = $products[$pid] ?? null;
            if (!$p) return ['ok' => false, 'error' => 'One of the items is no longer available. Please refresh the page and choose again.'];
            if ($q > (float)$p['quantity']) return ['ok' => false, 'error' => $p['name'] . ': only ' . rtrim(rtrim(number_format((float)$p['quantity'], 2, '.', ''), '0'), '.') . ' left.'];
            $lineTotal = Money::mulQty((int)$p['price_kobo'], $q);
            $lines[] = [$pid, (string)$p['name'], $q, (int)$p['price_kobo'], $lineTotal];
            $total += $lineTotal;
        }

        $token = bin2hex(random_bytes(16));
        Database::beginTransaction();
        try {
            $orderId = 0; $ref = '';
            for ($try = 0; $try < 8 && !$orderId; $try++) {
                $ref = self::newRef();
                try {
                    Database::query(
                        "INSERT INTO orders (tenant_id, ref, token, customer_name, customer_phone, note, total_kobo) VALUES (?,?,?,?,?,?,?)",
                        [$tenantId, $ref, $token, $name, $phone, $note !== '' ? $note : null, $total]
                    );
                    $orderId = (int)Database::lastInsertId();
                } catch (PDOException $e) {
                    if ($e->getCode() !== '23000') throw $e;   // a clash on ref: draw another
                }
            }
            if (!$orderId) throw new RuntimeException('Could not allocate an order reference.');
            foreach ($lines as [$pid, $pname, $q, $price, $lt]) {
                Database::query(
                    'INSERT INTO order_lines (tenant_id, order_id, product_id, product_name, quantity, unit_price_kobo, line_total_kobo) VALUES (?,?,?,?,?,?,?)',
                    [$tenantId, $orderId, $pid, $pname, $q, $price, $lt]
                );
            }
            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            error_log('Order request failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Something went wrong and your order was not sent. Please try again.'];
        }
        return ['ok' => true, 'ref' => $ref, 'token' => $token];
    }

    private static function newRef(): string
    {
        $r = '';
        for ($i = 0; $i < 6; $i++) $r .= self::REF_ALPHABET[random_int(0, strlen(self::REF_ALPHABET) - 1)];
        return $r;
    }

    /** The customer's own view of one request, found by the unguessable token (never by id). */
    public static function byToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) return null;
        $o = Database::fetchOne('SELECT o.*, t.business_name, t.order_slug FROM orders o JOIN tenants t ON t.id = o.tenant_id WHERE o.token = ?', [$token]);
        if ($o) $o['lines'] = self::lines((int)$o['id'], (int)$o['tenant_id']);
        return $o;
    }

    public static function lines(int $orderId, int $tenantId): array
    {
        return Database::fetchAll('SELECT * FROM order_lines WHERE order_id = ? AND tenant_id = ? ORDER BY id', [$orderId, $tenantId]);
    }

    // ── what the business sees and does ───────────────────────────────────────

    public static function countNew(int $tenantId): int
    {
        return (int)Database::fetchValue("SELECT COUNT(*) FROM orders WHERE tenant_id = ? AND status = 'new'", [$tenantId]);
    }

    /** Waiting orders (oldest first) and the latest handled ones, each with its lines. */
    public static function listFor(int $tenantId): array
    {
        $waiting = Database::fetchAll("SELECT * FROM orders WHERE tenant_id = ? AND status IN ('new','confirming') ORDER BY created_at, id", [$tenantId]);
        $done    = Database::fetchAll("SELECT * FROM orders WHERE tenant_id = ? AND status IN ('confirmed','cancelled') ORDER BY handled_at DESC, id DESC LIMIT 25", [$tenantId]);
        foreach ([&$waiting, &$done] as &$set) {
            foreach ($set as &$o) $o['lines'] = self::lines((int)$o['id'], $tenantId);
            unset($o);
        }
        return ['waiting' => $waiting, 'done' => $done];
    }

    public static function find(int $id, int $tenantId): ?array
    {
        $o = Database::fetchOne('SELECT * FROM orders WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        if ($o) $o['lines'] = self::lines($id, $tenantId);
        return $o;
    }

    /**
     * Turn a waiting order into a sale. The order is claimed first (new to confirming) so two people pressing the button
     * cannot make two sales; if the sale is refused the order goes back to waiting with the reason shown to the person.
     * Must be called by a signed-in user of $tenantId (SaleModel::create reads the session).
     *
     * @return array{ok:bool, error?:string, sale_id?:int}
     */
    public static function confirm(int $orderId, int $tenantId, int $userId): array
    {
        // A stuck confirming order is retried; sale key protects.
        $claimed = Database::query("UPDATE orders SET status = 'confirming' WHERE id = ? AND tenant_id = ? AND status IN ('new','confirming')", [$orderId, $tenantId])->rowCount();
        if ($claimed !== 1 && Database::fetchValue('SELECT status FROM orders WHERE id = ? AND tenant_id = ?', [$orderId, $tenantId]) !== 'confirming') return ['ok' => false, 'error' => 'That order was already handled.'];

        $o = self::find($orderId, $tenantId);
        $items = [];
        foreach ($o['lines'] as $l) {
            $items[] = ['product_id' => (int)$l['product_id'], 'quantity' => (float)$l['quantity'], 'unit_price' => (int)$l['unit_price_kobo']];
        }
        $note = 'Order ' . $o['ref'] . ' from ' . $o['customer_name'] . ' ' . $o['customer_phone']
              . ($o['note'] ? '. Note: ' . $o['note'] : '');
        try {
            $res = SaleModel::create(date('Y-m-d'), $items, mb_substr($note, 0, 1000), [
                'customer_phone' => $o['customer_phone'],
                'customer_name'  => $o['customer_name'],
                'idem_key'       => 'order-' . $orderId,
            ]);
        } catch (Throwable $e) {
            error_log('Order confirm failed: ' . $e->getMessage());
            $res = ['success' => false, 'error' => 'The sale could not be recorded. Please try again.'];
        }
        if (empty($res['success'])) {
            Database::query("UPDATE orders SET status = 'new' WHERE id = ? AND tenant_id = ? AND status = 'confirming'", [$orderId, $tenantId]);
            return ['ok' => false, 'error' => (string)($res['error'] ?? 'The sale could not be recorded.')];
        }
        Database::query('UPDATE sales SET order_ref = ? WHERE id = ? AND tenant_id = ?', [$o['ref'], (int)$res['sale_id'], $tenantId]);
        Database::query(
            "UPDATE orders SET status = 'confirmed', sale_id = ?, handled_by = ?, handled_at = NOW() WHERE id = ? AND tenant_id = ?",
            [(int)$res['sale_id'], $userId, $orderId, $tenantId]
        );
        return ['ok' => true, 'sale_id' => (int)$res['sale_id']];
    }

    public static function cancel(int $orderId, int $tenantId, int $userId): bool
    {
        return Database::query(
            "UPDATE orders SET status = 'cancelled', handled_by = ?, handled_at = NOW() WHERE id = ? AND tenant_id = ? AND status = 'new'",
            [$userId, $orderId, $tenantId]
        )->rowCount() === 1;
    }

    /** Housekeeping: handled orders older than a year (the sale itself is the record). */
    public static function purge(): int
    {
        return Database::query("DELETE FROM orders WHERE status IN ('confirmed','cancelled') AND handled_at < (NOW() - INTERVAL 365 DAY)")->rowCount();
    }
}
