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
    $date   = date('Y-m-d');
    $counts = [];
    $notes  = [];
    $suggested = array_column(OpeningStockModel::getForDate($date), 'suggested_quantity', 'product_id');
    $field = fn(string $k, $pid, int $max = 500) => is_array($_POST[$k] ?? null) && is_string($_POST[$k][$pid] ?? null) ? Sanitize::string($_POST[$k][$pid], $max) : '';
    foreach ($_POST['qty'] ?? [] as $pid => $qty) {
        $pid = (int)$pid;
        $counts[$pid] = is_string($qty) ? $qty : '';
        $counted = is_numeric($counts[$pid]);
        // A reason applies only when the count differs from suggested.
        $differs = $counted && abs((float)$counts[$pid] - (float)($suggested[$pid] ?? 0)) > 0.00005;
        $reason = $differs ? $field('reason', $pid, 100) : '';
        $text = implode(' ', array_filter([$field('notes', $pid), $differs ? $field('custom_note', $pid) : '']));
        $notes[$pid] = trim(($reason !== '' ? "[{$reason}] " : '') . $text);
    }
    try {
        Ims\Modules\Day\Day::open(Tenant::id(), $date, $counts, $notes);
        AuditModel::log('day.open', 'business_day', null, null, ['date' => $date]);
        Flash::success('Business day opened successfully.');
        redirect('index.php');
    } catch (RuntimeException $e) {
        Flash::error($e->getMessage());
        redirect('opening_stock.php?gate=1');
    } catch (Exception $e) {
        Logger::error('Open day failed: ' . $e->getMessage());
        Flash::error('Failed to open the business day.');
        redirect('opening_stock.php?gate=1');
    }
}

// ─── GATE ─────────────────────────────────────────────────────────────────────
// Without ?gate=1 this page is a read-only history view (reached from the sidebar).
if (!$gate) {
    $date = Sanitize::date($_GET['date'] ?? date('Y-m-d')) ?? date('Y-m-d');
    if ($date > date('Y-m-d')) $date = date('Y-m-d');
    $products = OpeningStockModel::getForDate($date);

    ob_start();
    require FRONTEND_PATH . '/pages/day/opening_history.php';
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'Opening stock', 'content' => $content]);
    exit;
}

// ─── GATED DATA ENTRY VIEW ──────────────────────────────────────────────────────
$date     = date('Y-m-d');
$products = OpeningStockModel::getForDate($date);
$reasons  = ['Unrecorded Sale', 'Spoilage / Damage', 'Internal Use', 'Counting Error'];
ob_start();
require FRONTEND_PATH . '/pages/day/opening_form.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Open business day', 'content' => $content]);
