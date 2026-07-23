<?php
class ExpenseModel
{
    public const CATEGORIES = [
        'Rent','Salary','Transport','Fuel','Utilities','Maintenance','Miscellaneous'
    ];

    public static function all(array $filters = [], int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $where  = ['tenant_id = ?'];
        $params = [$tenantId];

        if (!empty($filters['from'])) {
            $where[]  = 'expense_date >= ?';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[]  = 'expense_date <= ?';
            $params[] = $filters['to'];
        }
        if (!empty($filters['category'])) {
            $where[]  = 'category = ?';
            $params[] = $filters['category'];
        }

        $whereStr = 'WHERE ' . implode(' AND ', $where);
        $total    = (int)Database::fetchValue("SELECT COUNT(*) FROM expenses {$whereStr}", $params);
        $pg       = paginate($total, $page);

        $rows = Database::fetchAll(
            "SELECT * FROM expenses {$whereStr}
             ORDER BY expense_date DESC, id DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$pg['perPage'], $pg['offset']])
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne('SELECT * FROM expenses WHERE id=? AND tenant_id=?', [$id, $tenantId]);
    }

    public static function create(string $category, float $amount, string $date, string $desc): int
    {
        $tenantId = Tenant::id();
        Database::beginTransaction();
        try {
            Database::query(
                'INSERT INTO expenses (tenant_id, category, amount, expense_date, description) VALUES (?,?,?,?,?)',
                [$tenantId, $category, $amount, $date, $desc]
            );
            $id = (int)Database::lastInsertId();
            Database::query(
                'INSERT INTO financial_ledger (tenant_id, type, amount, reference_id, reference_type, ledger_date, description)
                 VALUES (?,"expense",?,?,"expense",?,?)',
                [$tenantId, $amount, $id, $date, "{$category}: {$desc}"]
            );
            Database::commit();
            return $id;
        } catch (Exception $e) {
            Database::rollback();
            Logger::error('Expense create failed: ' . $e->getMessage());
            throw $e;
        }
    }

    public static function update(int $id, string $category, float $amount, string $date, string $desc): void
    {
        $tenantId = Tenant::id();
        Database::beginTransaction();
        try {
            $old = self::find($id, $tenantId);
            Database::query(
                'UPDATE expenses SET category=?,amount=?,expense_date=?,description=? WHERE id=? AND tenant_id=?',
                [$category, $amount, $date, $desc, $id, $tenantId]
            );
            // FR-RECON-08: append-only ledger - reverse the prior entry with a contra row
            // and post the corrected one, rather than mutating history in place.
            if ($old) {
                Database::query(
                    'INSERT INTO financial_ledger (tenant_id, type, amount, reference_id, reference_type, ledger_date, description)
                     VALUES (?,"expense",?,?,"expense",?,?)',
                    [$tenantId, -(float)$old['amount'], $id, $old['expense_date'], "Reversal (edit) of expense #{$id}"]
                );
            }
            Database::query(
                'INSERT INTO financial_ledger (tenant_id, type, amount, reference_id, reference_type, ledger_date, description)
                 VALUES (?,"expense",?,?,"expense",?,?)',
                [$tenantId, $amount, $id, $date, "{$category}: {$desc}"]
            );
            Database::commit();
        } catch (Exception $e) {
            Database::rollback();
            Logger::error('Expense update failed: ' . $e->getMessage());
            throw $e;
        }
    }

    public static function delete(int $id): void
    {
        $tenantId = Tenant::id();
        Database::beginTransaction();
        try {
            $exp = self::find($id, $tenantId);
            Database::query('DELETE FROM expenses WHERE id=? AND tenant_id=?', [$id, $tenantId]);
            // FR-RECON-08: reverse the ledger with a contra entry rather than deleting
            // the original row, keeping the audit trail intact (ledger nets to zero).
            if ($exp) {
                Database::query(
                    'INSERT INTO financial_ledger (tenant_id, type, amount, reference_id, reference_type, ledger_date, description)
                     VALUES (?,"expense",?,?,"expense",?,?)',
                    [$tenantId, -(float)$exp['amount'], $id, $exp['expense_date'], "Reversal (delete) of expense #{$id}"]
                );
            }
            Database::commit();
        } catch (Exception $e) {
            Database::rollback();
            throw $e;
        }
    }

    public static function todayTotal(?int $tenantId = null): float
    {
        $tenantId ??= Tenant::id();
        return (float)Database::fetchValue(
            'SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date=? AND tenant_id=?',
            [date('Y-m-d'), $tenantId]
        );
    }

    public static function summaryByCategory(string $from, string $to, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            'SELECT category, COALESCE(SUM(amount),0) AS total
             FROM expenses
             WHERE expense_date BETWEEN ? AND ? AND tenant_id=?
             GROUP BY category
             ORDER BY total DESC',
            [$from, $to, $tenantId]
        );
    }

    public static function trend(int $days = 30, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT expense_date AS date, COALESCE(SUM(amount),0) AS amount
             FROM expenses
             WHERE expense_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY) AND tenant_id=?
             GROUP BY expense_date
             ORDER BY expense_date",
            [$days, $tenantId]
        );
    }
}

class FinancialModel
{
    public static function pnl(string $from, string $to, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $revenue = (float)Database::fetchValue(
            "SELECT COALESCE(SUM(revenue),0) FROM sales WHERE sale_date BETWEEN ? AND ? AND status='completed' AND tenant_id=?",
            [$from, $to, $tenantId]
        );
        $cogs = (float)Database::fetchValue(
            "SELECT COALESCE(SUM(cogs),0) FROM sales WHERE sale_date BETWEEN ? AND ? AND status='completed' AND tenant_id=?",
            [$from, $to, $tenantId]
        );
        $grossProfit = $revenue - $cogs;

        $expenses       = ExpenseModel::summaryByCategory($from, $to, $tenantId);
        $totalExpenses  = array_sum(array_column($expenses, 'total'));
        $netProfit      = $grossProfit - $totalExpenses;

        return compact('revenue','cogs','grossProfit','expenses','totalExpenses','netProfit');
    }

    public static function dailySummary(string $date, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $sales    = Database::fetchAll(
            "SELECT s.id, s.revenue, s.gross_profit, s.status, s.created_at
             FROM sales s WHERE s.sale_date=? AND s.tenant_id=? ORDER BY s.created_at DESC",
            [$date, $tenantId]
        );
        $expenses = Database::fetchAll(
            'SELECT * FROM expenses WHERE expense_date=? AND tenant_id=? ORDER BY id DESC',
            [$date, $tenantId]
        );
        $revenue  = array_sum(array_filter(array_column($sales, 'revenue'),
            fn($v, $k) => $sales[$k]['status'] === 'completed', ARRAY_FILTER_USE_BOTH));
        $totalExp = array_sum(array_column($expenses, 'amount'));

        return compact('sales','expenses','revenue','totalExp','date');
    }

    public static function exportCsv(string $from, string $to, ?int $tenantId = null): string
    {
        $pnl  = self::pnl($from, $to, $tenantId);
        $rows = [['Metric', 'Amount']];
        $rows[] = ['Period', "{$from} to {$to}"];
        $rows[] = ['Total Revenue', number_format($pnl['revenue'], 2)];
        $rows[] = ['Total COGS', number_format($pnl['cogs'], 2)];
        $rows[] = ['Gross Profit', number_format($pnl['grossProfit'], 2)];
        $rows[] = ['', ''];
        $rows[] = ['Expenses by Category', ''];
        foreach ($pnl['expenses'] as $e) {
            $rows[] = [$e['category'], number_format($e['total'], 2)];
        }
        $rows[] = ['Total Expenses', number_format($pnl['totalExpenses'], 2)];
        $rows[] = ['Net Profit', number_format($pnl['netProfit'], 2)];

        $out = fopen('php://temp', 'r+');
        foreach ($rows as $r) fputcsv($out, $r);
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        return $csv;
    }
}
