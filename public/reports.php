<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$report = is_string($_GET['report'] ?? null) ? $_GET['report'] : 'inventory';
$from   = Sanitize::date($_GET['from'] ?? date('Y-m-01')) ?? date('Y-m-01');
$to     = Sanitize::date($_GET['to']   ?? date('Y-m-d'))  ?? date('Y-m-d');
$export = isset($_GET['export']);
$tenantId = Tenant::id(); // reports.php runs raw queries; scope every one (NFR-SEC-01)

function csvOut(array $headers, array $rows, string $filename): never
{
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    csv_put($out, $headers);
    foreach ($rows as $r) csv_put($out, $r);
    fclose($out);
    exit;
}

// ── REPORTS DATA ──────────────────────────────────────────────────────────────
$data = [];
$title = '';

switch ($report) {
  case 'inventory':
    $title = 'Inventory Report';
    $data  = Database::fetchAll(
        "SELECT p.name, c.name AS category, p.unit, p.cost_price, p.selling_price,
                COALESCE(i.quantity,0) AS quantity,
                ROUND(COALESCE(i.quantity,0) * p.cost_price) AS inventory_value,
                CASE WHEN COALESCE(i.quantity,0)=0 THEN 'Out of Stock'
                     WHEN COALESCE(i.quantity,0)<=p.reorder_level THEN 'Low'
                     ELSE 'OK' END AS stock_status
         FROM products p
         LEFT JOIN categories c ON c.id=p.category_id
         LEFT JOIN inventory i ON i.product_id=p.id
         WHERE p.is_deleted=0 AND p.tenant_id=?
         ORDER BY p.name",
        [$tenantId]
    );
    if ($export) csvOut(
        ['Product','Category','Unit','Cost Price','Selling Price','Quantity','Inventory Value','Status'],
        array_map(fn($r)=>[$r['name'],$r['category'],$r['unit'],Money::input((int)$r['cost_price']),Money::input((int)$r['selling_price']),$r['quantity'],Money::input((int)$r['inventory_value']),$r['stock_status']], $data),
        'inventory_report.csv'
    );
    break;

  case 'sales':
    $title = 'Sales Report';
    $salesSql = "SELECT s.id, s.sale_date, s.revenue - COALESCE(rt.net, 0) AS revenue, s.cogs - COALESCE(rt.cogs, 0) AS cogs,
                        (s.revenue - COALESCE(rt.net, 0)) - (s.cogs - COALESCE(rt.cogs, 0)) AS gross_profit, s.status
                 FROM sales s
                 LEFT JOIN (SELECT sale_id, SUM(refund_net) AS net, SUM(cogs_restored) AS cogs FROM `returns` WHERE tenant_id = ? GROUP BY sale_id) rt ON rt.sale_id = s.id
                 WHERE s.sale_date BETWEEN ? AND ? AND s.tenant_id = ?";
    $productsFor = function (array $ids): array {
        if (!$ids) return [];
        $out = [];
        foreach (Database::fetchAll('SELECT si.sale_id, p.name FROM sale_items si JOIN products p ON p.id = si.product_id WHERE si.sale_id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY p.name') as $r) $out[(int)$r['sale_id']][] = $r['name'];
        return array_map(fn($n) => implode(', ', $n), $out);
    };
    if ($export) {
        // Streamed in chunks, so the first bytes arrive at once whatever the size.
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="sales_report_' . $from . '_' . $to . '.csv"');
        $out = fopen('php://output', 'w');
        csv_put($out, ['Sale #','Date','Products','Revenue','COGS','Gross Profit','Status']);
        $last = PHP_INT_MAX;
        while (true) {
            $chunk = Database::fetchAll($salesSql . ' AND s.id < ? ORDER BY s.id DESC LIMIT 1000', [$tenantId, $from, $to, $tenantId, $last]);
            if (!$chunk) break;
            $names = $productsFor(array_column($chunk, 'id'));
            foreach ($chunk as $r) csv_put($out, [$r['id'], $r['sale_date'], $names[(int)$r['id']] ?? '', Money::input((int)$r['revenue']), Money::input((int)$r['cogs']), Money::input((int)$r['gross_profit']), $r['status']]);
            $last = (int)end($chunk)['id'];
            flush();
        }
        fclose($out);
        exit;
    }
    // The page shows the latest 500; the CSV has them all.
    $data = Database::fetchAll($salesSql . ' ORDER BY s.sale_date DESC, s.id DESC LIMIT 500', [$tenantId, $from, $to, $tenantId]);
    $names = $productsFor(array_column($data, 'id'));
    foreach ($data as &$row) $row['products'] = $names[(int)$row['id']] ?? '';
    unset($row);
    break;

  case 'expenses':
    $title = 'Expense Report';
    $data  = Database::fetchAll(
        "SELECT expense_date, category, amount, description FROM expenses
         WHERE expense_date BETWEEN ? AND ? AND tenant_id=?
         ORDER BY expense_date DESC",
        [$from, $to, $tenantId]
    );
    if ($export) csvOut(
        ['Date','Category','Amount','Description'],
        array_map(fn($r)=>[$r['expense_date'],ExpenseModel::label((string)$r['category']),Money::input((int)$r['amount']),$r['description']], $data),
        "expenses_report_{$from}_{$to}.csv"
    );
    break;

  case 'movements':
    $title = 'Stock Movement Report';
    $data  = Database::fetchAll(
        "SELECT sm.created_at, p.name AS product, sm.movement_type, sm.quantity, sm.notes
         FROM stock_movements sm
         JOIN products p ON p.id=sm.product_id
         WHERE sm.created_at >= TIMESTAMP(?) AND sm.created_at < DATE_ADD(?, INTERVAL 1 DAY) AND sm.tenant_id=?
         ORDER BY sm.created_at DESC",
        [$from, $to, $tenantId]
    );
    if ($export) csvOut(
        ['Date/Time','Product','Type','Quantity','Notes'],
        array_map(fn($r)=>[$r['created_at'],$r['product'],$r['movement_type'],$r['quantity'],$r['notes']], $data),
        "movements_report_{$from}_{$to}.csv"
    );
    break;

  case 'reconciliation':
    $title = 'Opening/Closing Reconciliation';
    $reconcDate = Sanitize::date($_GET['date'] ?? date('Y-m-d')) ?? date('Y-m-d');
    $data  = ClosingStockModel::reconciliationReport($reconcDate);
    if ($export) csvOut(
        ['Product','Unit','Opening Qty','Expected Closing','Actual Closing','Variance','Notes'],
        array_map(fn($r)=>[$r['name'],$r['unit'],$r['opening_qty'],$r['expected_qty'],$r['closing_qty'],$r['variance'],$r['notes']], $data),
        "reconciliation_{$reconcDate}.csv"
    );
    break;
}

$views = ['inventory', 'sales', 'expenses', 'movements', 'reconciliation'];
ob_start();
require FRONTEND_PATH . '/pages/money/reports_' . (in_array($report, $views, true) ? $report : 'inventory') . '.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => $title, 'content' => $content]);
