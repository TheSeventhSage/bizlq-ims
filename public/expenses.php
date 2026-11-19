<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $postAction = $_POST['action'] ?? '';
    $id         = Sanitize::int($_POST['id'] ?? 0);

    if (in_array($postAction, ['create', 'update'])) {
        $cat    = Sanitize::string($_POST['category'] ?? '', 50);
        $amount = Sanitize::money($_POST['amount'] ?? 0);
        $date   = Sanitize::date($_POST['expense_date'] ?? date('Y-m-d')) ?? date('Y-m-d');
        $desc   = Sanitize::string($_POST['description'] ?? '');

        if (!in_array($cat, ExpenseModel::CATEGORIES)) { Flash::error('Invalid category.'); redirect('expenses.php'); }
        if ($amount <= 0) { Flash::error('Amount must be greater than 0.'); redirect('expenses.php'); }

        // F1: an attached receipt image is optional; a bad/missing upload never blocks
        // recording the expense itself (same tolerance as the product image upload).
        $receiptPath    = null;
        $receiptFailed  = false;
        if (!empty($_FILES['receipt']['name'])) {
            $receiptPath   = ExpenseModel::uploadReceipt($_FILES['receipt']);
            $receiptFailed = $receiptPath === null;
        }

        if ($postAction === 'create') {
            $paidFrom = ($_POST['paid_from'] ?? 'drawer') === 'bank' ? 'bank' : 'drawer';
            $locId = Tier::feature('locations') && !empty($_POST['location_id']) && LocationModel::find((int)$_POST['location_id']) ? (int)$_POST['location_id'] : null;
            ExpenseModel::create($cat, $amount, $date, $desc, $receiptPath, $paidFrom, $locId);
            $msg = 'Expense recorded.';
        } else {
            ExpenseModel::update($id, $cat, $amount, $date, $desc, $receiptPath);
            $msg = 'Expense updated.';
        }
        // Flash holds a single message, so a receipt failure (non-fatal) takes priority
        // over the success message -- otherwise it would silently overwrite unseen.
        $receiptFailed
            ? Flash::error("{$msg} Receipt upload failed (use JPG/PNG/WEBP under 2MB) - saved without it.")
            : Flash::success($msg);
        redirect('expenses.php');
    }

    if ($postAction === 'delete') {
        ExpenseModel::delete($id);
        Flash::success('Expense deleted.');
        redirect('expenses.php');
    }
}

$page    = max(1,(int)($_GET['page']??1));
$filters = [
    'from'     => Sanitize::date($_GET['from'] ?? '') ?? '',
    'to'       => Sanitize::date($_GET['to']   ?? '') ?? '',
    'category' => $_GET['category'] ?? '',
];
$result   = ExpenseModel::all($filters, $page);
$expenses = $result['data'];
$pg       = $result['pagination'];
$editId   = (int)($_GET['edit'] ?? 0);
$editExp  = $editId ? ExpenseModel::find($editId) : null;
if ($editId && !$editExp) {
    http_response_code(404);
    require VIEW_PATH . '/errors/404.php';
    exit;
}
$summary  = !empty($filters['from']) && !empty($filters['to'])
            ? ExpenseModel::summaryByCategory($filters['from'], $filters['to']) : [];
$baseUrl  = BASE_URL . '/expenses.php?' . http_build_query(array_filter($filters));

ob_start();
require FRONTEND_PATH . '/pages/expenses/' . ($editExp ? 'form' : 'list') . '.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Expenses', 'content' => $content]);
