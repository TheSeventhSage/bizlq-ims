<?php
/** Stock transfers between locations (FR-LOC-03). Enterprise-tier; requires 'locations.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Transfers are an Enterprise feature.'); redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $act = $_POST['action'] ?? 'send';
    if ($act === 'receive' || $act === 'cancel') {
        [$ok, $e] = $act === 'receive'
            ? TransferModel::receive((int)($_POST['id'] ?? 0))
            : TransferModel::cancel((int)($_POST['id'] ?? 0));
        $ok ? Flash::success($act === 'receive' ? 'Stock received.' : 'Transfer cancelled - stock is back at the source.') : Flash::error($e);
        redirect('transfers.php');
    }
    $args = [
        (int)($_POST['product_id'] ?? 0),
        (int)($_POST['from_location_id'] ?? 0),
        (int)($_POST['to_location_id'] ?? 0),
        (float)($_POST['quantity'] ?? 0),
        Sanitize::string($_POST['note'] ?? '', 255),
    ];
    // "Move at once" skips the in-transit step, for two places that are really one.
    $instant = !empty($_POST['instant']);
    [$ok, $e] = $instant ? TransferModel::transfer(...$args) : TransferModel::dispatch(...$args);
    $ok ? Flash::success($instant ? 'Stock transferred.' : 'Sent. It stays in transit until it is received.') : Flash::error($e);
    redirect('transfers.php');
}

$locations = LocationModel::all(null, true);
$fromLocations = Permission::filterLocations($locations);   // a restricted user sends only from their own locations
$products  = ProductModel::allActive();
$result    = TransferModel::all(max(1, (int)($_GET['page'] ?? 1)));

ob_start();
require FRONTEND_PATH . '/pages/buying/transfers.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Transfers', 'content' => $content]);
