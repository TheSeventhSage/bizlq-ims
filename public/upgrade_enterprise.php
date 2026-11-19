<?php
/**
 * SMB → Enterprise upgrade wizard (FR-UPG). Resumable, staged, non-blocking: the
 * tenant keeps operating as SMB throughout; only the final commit flips the tier.
 *
 * Stages:  scaffold → enrich → preview → (commit)
 * Gate:    Tier::isEligible() (eligible AND not already enterprise) AND Plan::hasAccess().
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

// ── Already Enterprise: show the active panel (with the non-destructive downgrade). ──
if (Tier::isEnterprise()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'downgrade') {
        CSRF::require();
        $res = UpgradeModel::downgrade('Tenant-initiated return to SMB');
        $res['success'] ? Flash::success('Returned to SMB. Your enterprise setup is kept and will be restored if you upgrade again.')
                        : Flash::error($res['error'] ?? 'Downgrade failed.');
        redirect('upgrade_enterprise.php');
    }
    $mainLoc = Database::fetchOne('SELECT name FROM locations WHERE tenant_id=? AND is_main=1', [Tenant::id()]);
    ob_start();
    require FRONTEND_PATH . '/pages/admin/upgrade_active.php';
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'Enterprise', 'content' => $content]);
    exit;
}

// ── Not eligible: explain, don't 404. ────────────────────────────────────────────
if (!Tier::isEligible() || !Plan::hasAccess()) {
    ob_start();
    require FRONTEND_PATH . '/pages/admin/upgrade_locked.php';
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'Enterprise', 'content' => $content]);
    exit;
}

// ── POST: stage submissions ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';

    if ($action === 'abandon') {
        UpgradeModel::abandon();
        Flash::success('Enterprise setup cancelled. You can restart any time.');
        redirect('index.php');
    }

    if ($action === 'save_scaffold') {
        UpgradeModel::saveStage('enrich', ['scaffold' => [
            'company_legal_name' => Sanitize::string($_POST['company_legal_name'] ?? '', 200),
            'tax_id'             => Sanitize::string($_POST['tax_id'] ?? '', 100),
            'main_location_name' => Sanitize::string($_POST['main_location_name'] ?? '', 120) ?: 'Main Location',
            'operating_mode'     => in_array($_POST['operating_mode'] ?? '', ['daily', 'auto'], true) ? $_POST['operating_mode'] : 'continuous',
        ]]);
        redirect('upgrade_enterprise.php?stage=enrich');
    }

    if ($action === 'save_enrich') {
        // Category-level defaults (inherited); per-product overrides layered on top.
        $categories = [];
        foreach (($_POST['cat_tax'] ?? []) as $cid => $_) { $categories[(int)$cid] = []; }
        foreach (array_keys($_POST['cat_supplier'] ?? []) as $cid) { $categories[(int)$cid] = $categories[(int)$cid] ?? []; }
        foreach ($categories as $cid => $_) {
            $entry = [];
            $tax = Sanitize::string($_POST['cat_tax'][$cid] ?? '', 60);
            $sup = Sanitize::string($_POST['cat_supplier'][$cid] ?? '', 120);
            $uom = Sanitize::string($_POST['cat_uom'][$cid] ?? '', 40);
            if ($tax !== '') $entry['tax_class'] = $tax;
            if ($sup !== '') $entry['default_supplier'] = $sup;
            if ($uom !== '') $entry['base_uom'] = $uom;
            $entry['batch_tracked'] = !empty($_POST['cat_batch'][$cid]);
            $categories[$cid] = $entry;
        }

        $overrides = [];
        foreach (($_POST['ov_tax'] ?? []) as $pid => $val) {
            $pid = (int)$pid; $o = [];
            $tax = Sanitize::string($val ?? '', 60);
            $sup = Sanitize::string($_POST['ov_supplier'][$pid] ?? '', 120);
            $uom = Sanitize::string($_POST['ov_uom'][$pid] ?? '', 40);
            $batch = $_POST['ov_batch'][$pid] ?? 'inherit'; // inherit | yes | no
            if ($tax !== '') $o['tax_class'] = $tax;
            if ($sup !== '') $o['default_supplier'] = $sup;
            if ($uom !== '') $o['base_uom'] = $uom;
            if ($batch === 'yes') $o['batch_tracked'] = true;
            if ($batch === 'no')  $o['batch_tracked'] = false;
            if ($o) $overrides[$pid] = $o;
        }

        UpgradeModel::saveStage('preview', ['enrichment' => [
            'categories' => $categories, 'overrides' => $overrides,
        ]]);
        redirect('upgrade_enterprise.php?stage=preview');
    }

    if ($action === 'commit') {
        $res = UpgradeModel::commit();
        if ($res['success']) {
            Flash::success('Welcome to Enterprise! ' . (int)($res['products_assigned'] ?? 0) . ' products assigned to your Main Location.');
            redirect('index.php');
        }
        Flash::error($res['error'] ?? 'Upgrade failed.');
        redirect('upgrade_enterprise.php?stage=preview');
    }
}

// ── GET: render the current stage ────────────────────────────────────────────────
$session = UpgradeModel::session();
$data    = UpgradeModel::data();
$stages  = ['scaffold' => 'Organisation', 'enrich' => 'Catalogue', 'preview' => 'Review'];
$stageKeys = array_keys($stages);
$sessionIdx = array_search($session['stage'], $stageKeys, true);
$sessionIdx = $sessionIdx === false ? 0 : $sessionIdx;
// Allow navigating to any stage already reached; default to the session's stage.
$requested  = $_GET['stage'] ?? $session['stage'];
$reqIdx     = array_search($requested, $stageKeys, true);
$stage      = ($reqIdx !== false && $reqIdx <= $sessionIdx) ? $requested : $session['stage'];
$stageIdx   = array_search($stage, $stageKeys, true);

$scaffold = $data['scaffold'] ?? [];

ob_start();
if ($stage === 'scaffold') {
    require FRONTEND_PATH . '/pages/admin/upgrade_scaffold.php';
} elseif ($stage === 'enrich') {
    $catalog = UpgradeModel::catalog();
    require FRONTEND_PATH . '/pages/admin/upgrade_enrich.php';
} else {
    $prev = UpgradeModel::preview();
    require FRONTEND_PATH . '/pages/admin/upgrade_review.php';
}
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Upgrade to Enterprise', 'content' => $content]);
