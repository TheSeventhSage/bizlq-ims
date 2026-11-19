<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$gate = isset($_GET['gate']);
if (($gate || $_SERVER['REQUEST_METHOD'] === 'POST') && Ims\Modules\Day\Day::automatic(Tenant::id())) {
    Flash::success('Days now open and close by themselves at midnight. Count your stock here any time.');
    redirect('cycle_count.php');
}

// ─── DATA ENTRY (POST) ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $date = Sanitize::date($_POST['record_date'] ?? '') ?? date('Y-m-d');
    if (($_POST['action'] ?? '') === 'reopen') {
        try { Ims\Modules\Day\Day::reopen(Tenant::id(), $date); AuditModel::log('day.reopen', 'business_day', null, ['status' => 'closed'], ['date' => $date, 'status' => 'open']); Flash::success('The day is open again. This was recorded.'); redirect('index.php'); }
        catch (RuntimeException $e) { Flash::error($e->getMessage()); redirect('index.php'); }
    }
    $counts = []; $notes = []; $reasons = [];
    foreach ($_POST['physical_qty'] ?? [] as $pid => $qty) {
        $pid = (int)$pid;
        $counts[$pid] = is_string($qty) ? $qty : '';
        $reason = Sanitize::string($_POST['reason'][$pid] ?? '', 100);
        $note = Sanitize::string($_POST['notes'][$pid] ?? '');
        $notes[$pid] = $note;
        $reasons[$pid] = ['reason' => $reason, 'note' => Sanitize::string($_POST['custom_note'][$pid] ?? '')];
    }
    try {
        $r = Ims\Modules\Day\Day::close(Tenant::id(), $date, $counts, $notes, $reasons);
        AuditModel::log('day.close', 'business_day', null, null, ['date' => $date] + $r);
        Flash::success('Business day closed. ' . $r['counted'] . ' counted, ' . $r['not_counted'] . ' not counted.');
        redirect('index.php');
    } catch (RuntimeException $e) {
        Flash::error($e->getMessage());
        redirect('closing_stock.php?gate=1&date=' . $date);
    } catch (Exception $e) {
        Logger::error('Close day failed: ' . $e->getMessage());
        Flash::error('Failed to close the business day.');
        redirect('closing_stock.php?gate=1&date=' . $date);
    }
}

// ─── HISTORY VIEW ───────────────────────────────────────────────────────────────
// Without ?gate=1 this page is a read-only history view (reached from the sidebar).
if (!$gate) {
    $date = Sanitize::date($_GET['date'] ?? date('Y-m-d')) ?? date('Y-m-d');
    if ($date > date('Y-m-d')) $date = date('Y-m-d');
    $products = ClosingStockModel::getForDate($date);
    $canClose = BusinessDayModel::isOpenOn($date) && ReconPolicy::isManual();

    ob_start();
    require FRONTEND_PATH . '/pages/day/closing_history.php';
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'Closing stock', 'content' => $content]);
    exit;
}

// ─── GATED DATA ENTRY VIEW ──────────────────────────────────────────────────────
// Closing data entry requires an open business day - today by default, but the
// tenant may also target a specific past day left open (FR-RECON-06 remediation).
$date = Sanitize::date($_GET['date'] ?? date('Y-m-d')) ?? date('Y-m-d');
if ($date > date('Y-m-d')) $date = date('Y-m-d');
if (!BusinessDayModel::isOpenOn($date)) {
    if (BusinessDayModel::isClosedOn($date) && Permission::can('day.reopen')) {
        ob_start();
        require FRONTEND_PATH . '/pages/day/closing_reopen.php';
        renderView('', ['pageTitle' => 'Closing stock', 'content' => ob_get_clean()]);
        exit;
    }
    Flash::error('No open business day for that date to close. Open the day from the dashboard first.');
    redirect('index.php');
}

$products = ClosingStockModel::getForDate($date);
$reasons  = ['Unrecorded Sale', 'Spoilage / Damage', 'Internal Use', 'Counting Error'];
ob_start();
require FRONTEND_PATH . '/pages/day/closing_form.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Close business day', 'content' => $content]);
