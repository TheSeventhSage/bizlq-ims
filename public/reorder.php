<?php
/** Reorder suggestions + auto-draft POs (FR-ANALYTICS-01/02). Enterprise; 'purchasing.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise() || !Tier::feature('purchasing')) { Flash::error('Reorder planning is an Enterprise feature.'); redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'autodraft') {
    CSRF::require();
    [$created, $skipped] = ReorderModel::autoDraft();
    if ($created > 0) {
        $msg = "Drafted {$created} purchase order" . ($created === 1 ? '' : 's') . '.';
        if ($skipped) $msg .= " {$skipped} product(s) skipped - no known supplier.";
        Flash::success($msg);
        redirect('purchase_orders.php');
    } else {
        Flash::error($skipped ? "Nothing drafted - {$skipped} suggested product(s) have no supplier on any past PO." : 'Nothing to reorder right now.');
    }
    redirect('reorder.php');
}

$suggestions = ReorderModel::suggestions();
$draftable   = count(array_filter($suggestions, fn($s) => $s['supplier_id'] !== null));

ob_start();
require FRONTEND_PATH . '/pages/buying/reorder.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Reorder Planning', 'content' => $content]);
