<?php
// Which menu links this user may open.
final class PageGuard
{
    // Routed pages in the menu until it reads the router.
    public const ROUTES = ['products' => ['products.view'], 'categories' => ['products.view'], 'locations' => ['locations.manage'],
                           'tax-classes' => ['tax.manage'], 'settings' => ['settings.manage'],
                           'financial.php' => ['financials.view'], 'analytics.php' => ['financials.view'], 'holding_cost.php' => ['financials.view'], 'product_lifecycle.php' => ['financials.view'],
                           'vat_report.php' => ['financials.view'], 'audit_log.php' => ['audit.view'],
                           'export.php' => ['financials.view'], 'reorder.php' => ['purchasing.manage'], 'suppliers.php' => ['suppliers.manage', 'purchasing.manage'], 'transfers.php' => ['transfers.manage'], 'batches.php' => ['stock.view'], 'product_units.php' => ['products.manage'],
                           'users.php' => ['users.manage'], 'roles.php' => ['users.manage'], 'api_tokens.php' => ['api.manage'], 'notifications.php' => ['settings.manage'], 'upgrade.php' => ['billing.manage'], 'upgrade_enterprise.php' => ['billing.manage'], 'security.php' => [],
                           'customers.php' => ['customers.view'], 'invoices.php' => ['customers.view', 'financials.view'], 'invoice_print.php' => ['customers.view', 'financials.view'], 'customer_lookup.php' => ['sales.record', 'crm.view'], 'customer_sync.php' => ['crm.manage'], 'orders.php' => ['orders.manage', 'orders.settings'], 'returns.php' => ['returns.create', 'sales.view_all'],
                           'inventory.php' => ['stock.view'], 'movements.php' => ['stock.view'], 'serials.php' => ['stock.view'], 'stock_intake.php' => ['stock.receive'], 'cycle_count.php' => ['stock.count'], 'opening_stock.php' => ['day.open', 'day.close'], 'closing_stock.php' => ['day.open', 'day.close', 'day.reopen'],
                           'cash_up.php' => ['cash.count', 'financials.view'], 'expenses.php' => ['expenses.record', 'financials.view'], 'reports.php' => ['financials.view'], 'purchase_orders.php' => ['purchasing.manage'], 'sales.php' => ['sales.record', 'sales.view_all'], 'index.php' => []];

    // For the menu: may the user open this page?
    public static function canOpen(string $href): bool
    {
        $need = self::ROUTES[$href] ?? null;
        return $need === null || $need === [] || Permission::canAny($need);
    }
}
