<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

// FR-RECON-09: cycle counts can be recorded any time - they do NOT require an open
// business day, because the perpetual ledger (not a daily full count) is the source of
// truth. Counting a subset and posting the deltas is the standard drift-correction path.
// FR-LOC: an Enterprise tenant with several locations counts one location at a time.
$countLocs = Tier::feature('locations') ? Permission::filterLocations(LocationModel::all(null, true)) : [];
$restricted = Permission::allowedLocationIds() !== null;       // a restricted user counts one of their own locations
$countLoc  = null;
$wantLoc   = (int)($_POST['location_id'] ?? $_GET['location'] ?? 0);
if ($wantLoc && isset(array_column($countLocs, 'name', 'id')[$wantLoc]) && (count($countLocs) > 1 || $restricted)) $countLoc = $wantLoc;
if ($restricted && $countLoc === null && $countLocs) $countLoc = (int)$countLocs[0]['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $counts = [];
    foreach ($_POST['counted'] ?? [] as $pid => $val) {
        if ($val === '' || $val === null) continue; // only products the operator actually counted
        $counts[] = [
            'product_id' => (int)$pid,
            'counted'    => Sanitize::decimal($val),
            'note'       => Sanitize::string($_POST['note'][$pid] ?? '', 500),
        ];
    }
    if (empty($counts)) {
        Flash::error('Enter a counted quantity for at least one product.');
        redirect('cycle_count.php' . ($countLoc ? '?location=' . $countLoc : ''));
    }
    try {
        $n = CycleCountModel::record($counts, null, $countLoc);
        $n > 0
            ? Flash::success("Cycle count recorded - {$n} product" . ($n === 1 ? '' : 's') . " adjusted.")
            : Flash::success('Cycle count recorded - all counted products already matched.');
    } catch (Throwable $e) {
        Flash::error('Cycle count failed. Please try again.');
    }
    redirect('cycle_count.php' . ($countLoc ? '?location=' . $countLoc : ''));
}

$products = CycleCountModel::products(null, $countLoc);

ob_start();
require FRONTEND_PATH . '/pages/stock/count.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Count stock', 'content' => $content]);
