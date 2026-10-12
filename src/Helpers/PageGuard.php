<?php
// Bridge: one permission map for every old page (RV-01), until its module moves.
final class PageGuard
{
    // page => GET abilities (any one), GET ?action= overrides, POST action => abilities ('*' for the rest).
    public const MAP = [
        'index.php'             => ['get' => []],
        'products.php'          => ['get' => ['products.view'], 'post' => ['*' => ['products.manage']]],
        'categories.php'        => ['get' => ['products.view'], 'post' => ['*' => ['products.manage']]],
        'product_units.php'     => ['get' => ['products.manage'], 'post' => ['*' => ['products.manage']]],
        'inventory.php'         => ['get' => ['stock.view'], 'post' => ['*' => ['stock.adjust']]],
        'movements.php'         => ['get' => ['stock.view']],
        'stock_intake.php'      => ['get' => ['stock.receive'], 'post' => ['*' => ['stock.receive']]],
        'cycle_count.php'       => ['get' => ['stock.count'], 'post' => ['*' => ['stock.count']]],
        'batches.php'           => ['get' => ['stock.view'], 'post' => ['*' => ['stock.receive']]],
        'transfers.php'         => ['get' => ['transfers.manage'], 'post' => ['*' => ['transfers.manage']]],
        'locations.php'         => ['get' => ['locations.manage'], 'post' => ['*' => ['locations.manage']]],
        'opening_stock.php'     => ['get' => ['day.open', 'day.close'], 'post' => ['*' => ['day.open']]],
        'closing_stock.php'     => ['get' => ['day.open', 'day.close'], 'post' => ['*' => ['day.close']]],
        'sales.php'             => ['get' => ['sales.record', 'sales.view_all'], 'get_action' => ['new' => ['sales.record']],
                                    'post' => ['create_sale' => ['sales.record'], 'save_note' => ['sales.record'], 'void' => ['sales.void'], '*' => ['sales.record']]],
        'returns.php'           => ['get' => ['returns.create', 'sales.view_all'], 'get_action' => ['new' => ['returns.create']], 'post' => ['*' => ['returns.create']]],
        'customer_lookup.php'   => ['get' => ['sales.record', 'crm.view']],
        'customers.php'         => ['get' => ['customers.view'], 'post' => ['payment' => ['payments.record'], 'create' => ['customers.create'], '*' => ['customers.manage']]],
        'invoices.php'          => ['get' => ['customers.view', 'financials.view'], 'post' => ['*' => ['payments.record']]],
        'invoice_print.php'     => ['get' => ['customers.view', 'financials.view'], 'post' => ['*' => ['customers.manage']]],
        'expenses.php'          => ['get' => ['expenses.record', 'financials.view'], 'post' => ['create' => ['expenses.record'], '*' => ['expenses.manage']]],
        'financial.php'         => ['get' => ['financials.view']],
        'reports.php'           => ['get' => ['financials.view']],
        'analytics.php'         => ['get' => ['financials.view']],
        'product_lifecycle.php' => ['get' => ['financials.view']],
        'export.php'            => ['get' => ['financials.view']],
        'vat_report.php'        => ['get' => ['financials.view']],
        'cash_up.php'           => ['get' => ['cash.count', 'financials.view'], 'post' => ['decide' => ['cash.approve'], 'save_settings' => ['settings.manage'], '*' => ['cash.count']]],
        'suppliers.php'         => ['get' => ['suppliers.manage', 'purchasing.manage'], 'post' => ['*' => ['suppliers.manage']]],
        'purchase_orders.php'   => ['get' => ['purchasing.manage'], 'post' => ['*' => ['purchasing.manage']]],
        'reorder.php'           => ['get' => ['purchasing.manage'], 'post' => ['*' => ['purchasing.manage']]],
        'tax_classes.php'       => ['get' => ['tax.manage'], 'post' => ['*' => ['tax.manage']]],
        'orders.php'            => ['get' => ['orders.manage', 'orders.settings'], 'post' => ['settings' => ['orders.settings'], '*' => ['orders.manage']]],
        'customer_sync.php'     => ['get' => ['crm.manage'], 'post' => ['*' => ['crm.manage']]],
        'users.php'             => ['get' => ['users.manage'], 'post' => ['*' => ['users.manage']]],
        'roles.php'             => ['get' => ['users.manage'], 'post' => ['*' => ['users.manage']]],
        'notifications.php'     => ['get' => ['settings.manage'], 'post' => ['*' => ['settings.manage']]],
        'audit_log.php'         => ['get' => ['audit.view']],
        'api_tokens.php'        => ['get' => ['api.manage'], 'post' => ['*' => ['api.manage']]],
        'security.php'          => ['get' => []],
        'upgrade.php'           => ['get' => ['billing.manage']],
        'upgrade_enterprise.php' => ['get' => ['billing.manage'], 'post' => ['*' => ['billing.manage']]],
        'payments/initiate.php' => ['get' => ['billing.manage'], 'post' => ['*' => ['billing.manage']]],
        'payments/callback.php' => ['get' => ['billing.manage']],
    ];

    /** The page key: path under public/, e.g. "payments/initiate.php". */
    public static function page(): string
    {
        $script = str_replace('\\', '/', (string)realpath($_SERVER['SCRIPT_FILENAME'] ?? ''));
        $public = str_replace('\\', '/', (string)realpath(PUBLIC_PATH));
        return ($public !== '' && str_starts_with($script, $public . '/')) ? substr($script, strlen($public) + 1) : basename($script);
    }

    /** @return list<string>|null abilities needed (any one), [] for none, null if unmapped */
    public static function needed(string $page, string $method, array $get, array $post): ?array
    {
        $rule = self::MAP[$page] ?? null;
        if ($rule === null) return null;
        if ($method === 'POST') {
            $p = $rule['post'] ?? [];
            $action = is_string($post['action'] ?? null) ? $post['action'] : '';
            return $p[$action] ?? $p['*'] ?? $rule['get'];
        }
        $a = is_string($get['action'] ?? null) ? $get['action'] : '';
        return $rule['get_action'][$a] ?? $rule['get'];
    }

    // Called by Auth::require after sign-in checks; refuses with a real 403.
    public static function enforce(): void
    {
        $page = self::page();
        $need = self::needed($page, $_SERVER['REQUEST_METHOD'] ?? 'GET', $_GET, $_POST);
        if ($need === null || $need === [] || Permission::canAny($need)) return;
        Permission::recordDenial(implode('|', $need));
        Permission::refuse();
    }

    // For the menu: may the user open this page at all?
    public static function canOpen(string $href): bool
    {
        $need = self::needed($href, 'GET', [], []);
        return $need === null || $need === [] || Permission::canAny($need);
    }
}
