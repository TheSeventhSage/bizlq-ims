<?php
class ExpenseModel
{
    public const CATEGORIES = [
        'Rent','Salary','Transport','Fuel','Utilities','Maintenance','Miscellaneous'
    ];

    public static function all(array $filters = [], int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $where  = ['e.tenant_id = ?'];
        $params = [$tenantId];

        if (!empty($filters['from'])) {
            $where[]  = 'e.expense_date >= ?';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[]  = 'e.expense_date <= ?';
            $params[] = $filters['to'];
        }
        if (!empty($filters['category'])) {
            $where[]  = 'e.category = ?';
            $params[] = $filters['category'];
        }

        $whereStr = 'WHERE ' . implode(' AND ', $where);
        $total    = (int)Database::fetchValue("SELECT COUNT(*) FROM expenses e {$whereStr}", $params);
        $pg       = paginate($total, $page);

        // F2: who recorded this expense, for the list's "Recorded by" column. A plain LEFT
        // JOIN -- null for an expense predating this column, so nothing else changes.
        $rows = Database::fetchAll(
            "SELECT e.*, u.username AS created_by_username
             FROM expenses e
             LEFT JOIN users u ON u.id = e.created_by AND u.tenant_id = e.tenant_id
             {$whereStr}
             ORDER BY e.expense_date DESC, e.id DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$pg['perPage'], $pg['offset']])
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne(
            'SELECT e.*, u.username AS created_by_username
             FROM expenses e
             LEFT JOIN users u ON u.id = e.created_by AND u.tenant_id = e.tenant_id
             WHERE e.id=? AND e.tenant_id=?',
            [$id, $tenantId]
        );
    }

    /** Receipt image upload (backlog F1) -- same validation as ProductModel::uploadImage. */
    public static function uploadReceipt(array $file): ?string
    {
        if ($file['error'] !== UPLOAD_ERR_OK) return null;
        if ($file['size'] > MAX_UPLOAD_SIZE) return null;

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($file['tmp_name']);
        if (!in_array($mime, ALLOWED_IMAGE_TYPES)) return null;

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ALLOWED_IMAGE_EXTENSIONS)) return null;

        $filename = 'receipt_' . uniqid() . '.' . $ext;
        $dest     = UPLOAD_PATH . '/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $dest)) return null;

        return 'uploads/' . $filename;
    }

    public static function create(string $category, int $amount, string $date, string $desc, ?string $receiptPath = null): int
    {
        $tenantId = Tenant::id();
        Database::beginTransaction();
        try {
            Database::query(
                'INSERT INTO expenses (tenant_id, created_by, category, amount, expense_date, description, receipt_path) VALUES (?,?,?,?,?,?,?)',
                [$tenantId, $_SESSION['user_id'] ?? null, $category, $amount, $date, $desc, $receiptPath]
            );
            $id = (int)Database::lastInsertId();
            Database::query(
                'INSERT INTO financial_ledger (tenant_id, type, amount, reference_id, reference_type, ledger_date, description)
                 VALUES (?,"expense",?,?,"expense",?,?)',
                [$tenantId, $amount, $id, $date, "{$category}: {$desc}"]
            );
            Database::commit();
            AuditModel::log('expense.create', 'expense', $id, null, ['category' => $category, 'amount' => $amount, 'date' => $date, 'description' => $desc], $tenantId);
            return $id;
        } catch (Exception $e) {
            Database::rollback();
            Logger::error('Expense create failed: ' . $e->getMessage());
            throw $e;
        }
    }

    public static function update(int $id, string $category, int $amount, string $date, string $desc, ?string $receiptPath = null): void
    {
        $tenantId = Tenant::id();
        Database::beginTransaction();
        try {
            $old = self::find($id, $tenantId);
            // A new receipt replaces the old one; leaving it null (no re-upload) keeps
            // whatever was already on file via COALESCE.
            Database::query(
                'UPDATE expenses SET category=?,amount=?,expense_date=?,description=?,receipt_path=COALESCE(?,receipt_path) WHERE id=? AND tenant_id=?',
                [$category, $amount, $date, $desc, $receiptPath, $id, $tenantId]
            );
            // FR-RECON-08: append-only ledger - reverse the prior entry with a contra row
            // and post the corrected one, rather than mutating history in place.
            if ($old) {
                Database::query(
                    'INSERT INTO financial_ledger (tenant_id, type, amount, reference_id, reference_type, ledger_date, description)
                     VALUES (?,"expense",?,?,"expense",?,?)',
                    [$tenantId, -(int)$old['amount'], $id, $old['expense_date'], "Reversal (edit) of expense #{$id}"]
                );
            }
            Database::query(
                'INSERT INTO financial_ledger (tenant_id, type, amount, reference_id, reference_type, ledger_date, description)
                 VALUES (?,"expense",?,?,"expense",?,?)',
                [$tenantId, $amount, $id, $date, "{$category}: {$desc}"]
            );
            Database::commit();
            AuditModel::log('expense.update', 'expense', $id,
                AuditModel::snap($old, ['category', 'amount', 'expense_date', 'description']),
                ['category' => $category, 'amount' => $amount, 'expense_date' => $date, 'description' => $desc], $tenantId);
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
                    [$tenantId, -(int)$exp['amount'], $id, $exp['expense_date'], "Reversal (delete) of expense #{$id}"]
                );
            }
            Database::commit();
            if ($exp) AuditModel::log('expense.delete', 'expense', $id, AuditModel::snap($exp, ['category', 'amount', 'expense_date', 'description']), null, $tenantId);
        } catch (Exception $e) {
            Database::rollback();
            throw $e;
        }
    }

    public static function todayTotal(?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        return (int)Database::fetchValue(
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
        $revenue = (int)Database::fetchValue(
            "SELECT COALESCE(SUM(revenue),0) FROM sales WHERE sale_date BETWEEN ? AND ? AND status='completed' AND tenant_id=?",
            [$from, $to, $tenantId]
        );
        $cogs = (int)Database::fetchValue(
            "SELECT COALESCE(SUM(cogs),0) FROM sales WHERE sale_date BETWEEN ? AND ? AND status='completed' AND tenant_id=?",
            [$from, $to, $tenantId]
        );
        $grossProfit = $revenue - $cogs;

        $expenses       = ExpenseModel::summaryByCategory($from, $to, $tenantId);
        $totalExpenses  = (int)array_sum(array_column($expenses, 'total'));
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
        $revenue  = (int)array_sum(array_filter(array_column($sales, 'revenue'),
            fn($v, $k) => $sales[$k]['status'] === 'completed', ARRAY_FILTER_USE_BOTH));
        $totalExp = (int)array_sum(array_column($expenses, 'amount'));

        return compact('sales','expenses','revenue','totalExp','date');
    }

    public static function exportCsv(string $from, string $to, ?int $tenantId = null): string
    {
        $pnl  = self::pnl($from, $to, $tenantId);
        $rows = [['Metric', 'Amount']];
        $rows[] = ['Period', "{$from} to {$to}"];
        $rows[] = ['Total Revenue', Money::input($pnl['revenue'])];
        $rows[] = ['Total COGS', Money::input($pnl['cogs'])];
        $rows[] = ['Gross Profit', Money::input($pnl['grossProfit'])];
        $rows[] = ['', ''];
        $rows[] = ['Expenses by Category', ''];
        foreach ($pnl['expenses'] as $e) {
            $rows[] = [$e['category'], Money::input((int)$e['total'])];
        }
        $rows[] = ['Total Expenses', Money::input($pnl['totalExpenses'])];
        $rows[] = ['Net Profit', Money::input($pnl['netProfit'])];

        $out = fopen('php://temp', 'r+');
        foreach ($rows as $r) fputcsv($out, $r);
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        return $csv;
    }
}
