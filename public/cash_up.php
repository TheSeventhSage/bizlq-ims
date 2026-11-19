<?php
/**
 * Cash-up & variance approval + operating-model settings (FR-CASH, FR-RECON-10/11).
 * Enterprise-tier. Viewing/counting needs 'financials.view'; approving an over-threshold
 * variance needs 'cash.approve'; changing the operating mode needs 'settings.manage'.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise() || !Tier::feature('cash_up')) { Flash::error('Cash-up is an Enterprise feature.'); redirect('index.php'); }

$date = Sanitize::date($_GET['date'] ?? '') ?: date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_settings') {
        Permission::require('settings.manage');
        $mode = (string)($_POST['operating_mode'] ?? 'auto');
        if (!in_array($mode, ['auto', 'daily', 'continuous'], true) || ($mode === 'continuous' && !Tier::isEnterprise())) $mode = 'auto';
        $threshold = max(0, Sanitize::money($_POST['cash_variance_threshold'] ?? 0));
        $lock = Sanitize::date($_POST['period_lock_date'] ?? '') ?: null;
        $prev = Database::fetchOne('SELECT operating_mode, cash_variance_threshold, period_lock_date FROM tenants WHERE id = ?', [Tenant::id()]);
        Database::query(
            'UPDATE tenants SET operating_mode = ?, cash_variance_threshold = ?, period_lock_date = ? WHERE id = ?',
            [$mode, $threshold, $lock, Tenant::id()]
        );
        AuditModel::log('operating.settings_change', 'tenant', Tenant::id(), $prev,
            ['operating_mode' => $mode, 'cash_variance_threshold' => $threshold, 'period_lock_date' => $lock]);
        Flash::success('Operating settings saved.');
        redirect('cash_up.php');
    }

    if ($action === 'open') {
        $locId = Tier::feature('locations') && !empty($_POST['location_id']) ? (int)$_POST['location_id'] : null;
        [$ok, $cu] = CashUpModel::open($date, Sanitize::string($_POST['shift'] ?? 'default', 40), $locId);
        $ok ? Flash::success('Cash-up opened.') : Flash::error('Could not open the cash-up.');
        redirect('cash_up.php?date=' . $date);
    }

    if ($action === 'count') {
        [$ok, $e] = CashUpModel::recordCount((int)($_POST['id'] ?? 0), Sanitize::money($_POST['counted_cash'] ?? 0), Sanitize::string($_POST['note'] ?? '', 500));
        $ok ? Flash::success('Count recorded.') : Flash::error($e);
        redirect('cash_up.php?date=' . $date);
    }

    if ($action === 'decide') {
        $id = (int)($_POST['id'] ?? 0);
        $decision = ($_POST['decision'] ?? '') === 'rejected' ? 'rejected' : 'approved';
        $cu = CashUpModel::find($id);
        if (!$cu) { Flash::error('Cash-up not found.'); redirect('cash_up.php?date=' . $date); }
        // FR-CASH-03: an over-threshold variance can only be decided by a cash.approve holder.
        // Within threshold, the operator may self-finalize (approve only).
        if (CashUpModel::requiresApproval($cu)) {
            Permission::require('cash.approve');
        } elseif ($decision === 'rejected') {
            Permission::require('cash.approve');
        }
        [$ok, $e] = CashUpModel::decide($id, $decision, Sanitize::string($_POST['reason'] ?? '', 500));
        $ok ? Flash::success($decision === 'approved' ? 'Cash-up finalized.' : 'Cash-up rejected - recount required.') : Flash::error($e);
        redirect('cash_up.php?date=' . $date);
    }
}

$tenant   = Database::fetchOne('SELECT operating_mode, period_lock_date, cash_variance_threshold FROM tenants WHERE id = ?', [Tenant::id()]);
$opMode = (string)($tenant['operating_mode'] ?? 'auto');
$continuous = $opMode === 'continuous';
$threshold  = (int)($tenant['cash_variance_threshold'] ?? 0);
$breakdown  = CashUpModel::expectedCash($date);
$existing   = Database::fetchOne(
    'SELECT * FROM cash_ups WHERE tenant_id = ? AND business_date = ? ORDER BY id',
    [Tenant::id(), $date]
);
$todays     = Database::fetchAll('SELECT * FROM cash_ups WHERE tenant_id = ? AND business_date = ? ORDER BY id', [Tenant::id(), $date]);
$history    = CashUpModel::all(max(1, (int)($_GET['page'] ?? 1)));
$cashLocs   = Tier::feature('locations') ? Permission::filterLocations(LocationModel::all(null, true)) : [];
$cashRestricted = Permission::allowedLocationIds() !== null;
$locNames   = array_column($cashLocs, 'name', 'id');
if ($cashRestricted) {
    // A user restricted to certain locations sees only their own drawers, not the whole business.
    $b = ['sales' => 0, 'receipts' => 0, 'refunds' => 0, 'expected' => 0];
    foreach ($cashLocs as $l) {
        $x = CashUpModel::expectedCash($date, null, (int)$l['id']);
        foreach ($b as $k => $_) $b[$k] += $x[$k];
    }
    $breakdown = $b;
    $todays    = array_values(array_filter($todays, fn($c) => !empty($c['location_id']) && Permission::canUseLocation((int)$c['location_id'])));
    $existing  = $todays[0] ?? null;
}
$canManage  = Permission::can('settings.manage');
$canApprove = Permission::can('cash.approve');

ob_start();
require FRONTEND_PATH . '/pages/money/cashup.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Cash-up', 'content' => $content]);
