<?php
declare(strict_types=1);

namespace Ims\Modules\Finance\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\Page;
use Ims\Modules\Finance\ExpenseCategories;

// Expenses: record, edit, delete, categories.
final class ExpensePages
{
    use Page;

    public function show(Request $req, Context $ctx): Response
    {
        $this->any($ctx, ['expenses.record', 'financials.view']);
        $tid = $ctx->requireBusiness();
        $today = $ctx->today();
        $page = max(1, (int)$this->q($req, 'page', '1'));
        $filters = [
            'from' => \Sanitize::date($this->q($req, 'from')) ?? '',
            'to' => \Sanitize::date($this->q($req, 'to')) ?? '',
            'category' => $this->q($req, 'category'),
        ];
        $editExp = null;
        if (($editId = (int)$this->q($req, 'edit', '0')) > 0) {
            $ctx->authorize('expenses.manage');
            $editExp = \ExpenseModel::find($editId, $tid) ?? $this->notFound();
        }
        $categories = ExpenseCategories::active($tid);
        if ($editExp && !in_array($editExp['category'], $categories, true)) $categories[] = $editExp['category'];
        $locOpts = $ctx->feature('locations') ? array_column(\LocationModel::all(null, true), 'name', 'id') : [];
        $showVat = $ctx->feature('tax');
        $canRecord = $ctx->can('expenses.record');
        $canManage = $ctx->can('expenses.manage');
        $vars = compact('filters', 'editExp', 'categories', 'locOpts', 'showVat', 'today', 'canRecord', 'canManage');
        if ($editExp) return $this->page('expenses/form', $vars, 'Edit expense');

        $result = \ExpenseModel::all($filters, $page, $tid);
        $allCategories = $canManage ? ExpenseCategories::all($tid) : [];
        $summary = $filters['from'] !== '' && $filters['to'] !== '' ? \ExpenseModel::summaryByCategory($filters['from'], $filters['to'], $tid) : [];
        $baseUrl = BASE_URL . '/expenses.php?' . http_build_query(array_filter($filters));
        return $this->page('expenses/list', $vars + ['expenses' => $result['data'], 'pg' => $result['pagination'], 'summary' => $summary, 'baseUrl' => $baseUrl, 'allCategories' => $allCategories], 'Expenses');
    }

    public function save(Request $req, Context $ctx): Response
    {
        $action = $this->p($req, 'action');
        $ctx->authorize($action === 'create' ? 'expenses.record' : 'expenses.manage');
        $tid = $ctx->requireBusiness();
        $id = (int)$this->p($req, 'id', '0');

        if ($action === 'delete') {
            if (!\ExpenseModel::find($id, $tid)) return $this->to('expenses.php', 'error', 'That expense was not found.');
            \ExpenseModel::delete($id);
            return $this->to('expenses.php', 'success', 'Expense deleted.');
        }
        if ($action === 'category_add') {
            [$ok, $e] = ExpenseCategories::add($tid, $this->p($req, 'name'));
            return $this->result($ok, 'expenses.php', 'Category added.', $e);
        }
        if ($action === 'category_rename') {
            [$ok, $e] = ExpenseCategories::rename($tid, $id, $this->p($req, 'name'));
            return $this->result($ok, 'expenses.php', 'Category renamed.', $e);
        }
        if ($action === 'category_hide' || $action === 'category_restore') {
            [$ok, $e] = ExpenseCategories::setActive($tid, $id, $action === 'category_restore');
            return $this->result($ok, 'expenses.php', $action === 'category_hide' ? 'Category hidden.' : 'Category restored.', $e);
        }
        if ($action !== 'create' && $action !== 'update') return $this->to('expenses.php');

        $old = $action === 'update' ? \ExpenseModel::find($id, $tid) : null;
        if ($action === 'update' && !$old) return $this->to('expenses.php', 'error', 'That expense was not found.');
        $back = $old ? 'expenses.php?edit=' . $id : 'expenses.php';
        $cat = \Sanitize::string($this->p($req, 'category'), 60);
        // A hidden category may stay on an expense that already has it.
        if (!ExpenseCategories::isActive($tid, $cat) && !($old && $old['category'] === $cat)) return $this->to($back, 'error', 'Choose a category from the list.');
        $amount = \Sanitize::money($this->p($req, 'amount', '0'));
        if ($amount <= 0) return $this->to($back, 'error', 'Amount must be greater than 0.');
        $date = \Sanitize::date($this->p($req, 'expense_date')) ?? $ctx->today();
        if ($date > $ctx->today()) return $this->to($back, 'error', 'The date cannot be in the future.');
        $desc = \Sanitize::string($this->p($req, 'description'), 1000);
        [$tax, $claim] = $ctx->feature('tax') && array_key_exists('input_tax', $req->post)
            ? [\Sanitize::money($this->p($req, 'input_tax', '0')), $this->p($req, 'tax_recoverable') === '1']
            : [null, null];
        if ($tax !== null && $tax > $amount) return $this->to($back, 'error', 'The VAT cannot be more than the amount.');

        $receipt = null; $receiptFailed = false;
        $file = $req->files['receipt'] ?? null;
        if (is_array($file) && !empty($file['name'])) {
            $receipt = \ExpenseModel::uploadReceipt($file);
            $receiptFailed = $receipt === null;
        }
        if ($action === 'create') {
            $paidFrom = $this->p($req, 'paid_from', 'drawer') === 'bank' ? 'bank' : 'drawer';
            $loc = (int)$this->p($req, 'location_id', '0');
            $loc = $ctx->feature('locations') && $loc > 0 && \LocationModel::find($loc, $tid) ? $loc : null;
            \ExpenseModel::create($cat, $amount, $date, $desc, $receipt, $paidFrom, $loc, (int)$tax, (bool)$claim);
            $msg = 'Expense recorded.';
        } else {
            \ExpenseModel::update($id, $cat, $amount, $date, $desc, $receipt, $tax, $claim);
            $msg = 'Expense updated.';
        }
        return $receiptFailed
            ? $this->to('expenses.php', 'error', "{$msg} Receipt upload failed (use JPG/PNG/WEBP under 2MB) - saved without it.")
            : $this->to('expenses.php', 'success', $msg);
    }
}
