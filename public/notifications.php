<?php
/** Notification preferences (FR-NOTIF-02). Enterprise-tier; requires 'settings.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Notifications are an Enterprise feature.'); redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    NotificationModel::save([
        'email_to'        => Sanitize::string($_POST['email_to'] ?? '', 200),
        'low_stock'       => isset($_POST['low_stock']),
        'near_expiry'     => isset($_POST['near_expiry']),
        'trial_ending'    => isset($_POST['trial_ending']),
        'payment_receipt' => isset($_POST['payment_receipt']),
        'daily_summary'   => isset($_POST['daily_summary']),
    ]);
    Flash::success('Notification preferences saved.');
    redirect('notifications.php');
}

$p = NotificationModel::prefs();
$rows = [
    ['low_stock',       'Low-stock alerts',   'When products hit their reorder level or run out.'],
    ['near_expiry',     'Near-expiry alerts', 'When batch-tracked stock is within 30 days of expiry.'],
    ['daily_summary',   'Daily sales summary','Yesterday\'s sales, revenue and gross profit each morning.'],
    ['trial_ending',    'Trial ending',       'A reminder before your trial or subscription lapses.'],
    ['payment_receipt', 'Payment receipts',   'A confirmation when a subscription payment succeeds.'],
];
ob_start();
require FRONTEND_PATH . '/pages/admin/notifications.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Notifications', 'content' => $content]);
