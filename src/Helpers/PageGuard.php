<?php
// Bridge: one permission map for every old page (RV-01).
final class PageGuard
{
    // Each page: GET abilities, action overrides, POST action abilities.
    public const MAP = [
        'index.php'             => ['get' => []],
        'sales.php'             => ['get' => ['sales.record', 'sales.view_all'], 'get_action' => ['new' => ['sales.record']],
                                    'post' => ['create_sale' => ['sales.record'], 'save_note' => ['sales.record'], 'void' => ['sales.void'], '*' => ['sales.record']]],
        'expenses.php'          => ['get' => ['expenses.record', 'financials.view'], 'post' => ['create' => ['expenses.record'], '*' => ['expenses.manage']]],
        'reports.php'           => ['get' => ['financials.view']],
        'cash_up.php'           => ['get' => ['cash.count', 'financials.view'], 'post' => ['decide' => ['cash.approve'], 'save_settings' => ['settings.manage'], '*' => ['cash.count']]],
        'purchase_orders.php'   => ['get' => ['purchasing.manage'], 'post' => ['*' => ['purchasing.manage']]],
        'payments/initiate.php' => ['get' => ['billing.manage'], 'post' => ['*' => ['billing.manage']]],
        'payments/callback.php' => ['get' => ['billing.manage']],
    ];

    // Routed pages in the menu until it reads the router.
    public const ROUTES = ['products' => ['products.view'], 'categories' => ['products.view'], 'locations' => ['locations.manage'],
                           'tax-classes' => ['tax.manage'], 'settings' => ['settings.manage'],
                           'financial.php' => ['financials.view'], 'analytics.php' => ['financials.view'], 'product_lifecycle.php' => ['financials.view'],
                           'vat_report.php' => ['financials.view'], 'audit_log.php' => ['audit.view'],
                           'export.php' => ['financials.view'], 'reorder.php' => ['purchasing.manage'], 'suppliers.php' => ['suppliers.manage', 'purchasing.manage'], 'transfers.php' => ['transfers.manage'], 'batches.php' => ['stock.view'], 'product_units.php' => ['products.manage'],
                           'users.php' => ['users.manage'], 'roles.php' => ['users.manage'], 'api_tokens.php' => ['api.manage'], 'notifications.php' => ['settings.manage'], 'upgrade.php' => ['billing.manage'], 'upgrade_enterprise.php' => ['billing.manage'], 'security.php' => [],
                           'customers.php' => ['customers.view'], 'invoices.php' => ['customers.view', 'financials.view'], 'invoice_print.php' => ['customers.view', 'financials.view'], 'customer_lookup.php' => ['sales.record', 'crm.view'], 'customer_sync.php' => ['crm.manage'], 'orders.php' => ['orders.manage', 'orders.settings'], 'returns.php' => ['returns.create', 'sales.view_all'],
                           'inventory.php' => ['stock.view'], 'movements.php' => ['stock.view'], 'stock_intake.php' => ['stock.receive'], 'cycle_count.php' => ['stock.count'], 'opening_stock.php' => ['day.open', 'day.close'], 'closing_stock.php' => ['day.open', 'day.close', 'day.reopen']];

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

    // Called by Auth::require after sign-in; refuses with a 403.
    public static function enforce(): void
    {
        $page = self::page();
        $need = self::needed($page, $_SERVER['REQUEST_METHOD'] ?? 'GET', $_GET, $_POST);
        if ($need === null || $need === [] || Permission::canAny($need)) return;
        Permission::recordDenial(implode('|', $need));
        Permission::refuse();
    }

    // For the menu: may the user open this page?
    public static function canOpen(string $href): bool
    {
        $need = self::ROUTES[$href] ?? self::needed($href, 'GET', [], []);
        return $need === null || $need === [] || Permission::canAny($need);
    }
}
