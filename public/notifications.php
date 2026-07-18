<?php
/** Notification preferences (FR-NOTIF-02). Enterprise-tier; requires 'settings.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Notifications are an Enterprise feature.'); redirect('index.php'); }
Permission::require('settings.manage');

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
ob_start(); ?>
<div class="max-w-2xl mx-auto">
  <h1 class="text-lg font-semibold text-slate-900 mb-1">Notifications</h1>
  <p class="text-sm text-slate-500 mb-5">Digest emails are sent asynchronously (at most once a day per type).</p>

  <form method="POST" class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-4">
    <?= CSRF::field() ?>
    <div>
      <label class="block text-xs font-medium text-slate-600 mb-1">Send alerts to</label>
      <input type="email" name="email_to" value="<?= e($p['email_to'] ?? '') ?>" placeholder="owner@business.com"
             class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
      <p class="text-xs text-slate-400 mt-1">Leave blank to use the Owner's account email.</p>
    </div>
    <div class="divide-y divide-slate-100 border-t border-slate-100">
      <?php foreach ($rows as [$key, $label, $desc]): ?>
      <label class="flex items-start gap-3 py-3 cursor-pointer">
        <input type="checkbox" name="<?= $key ?>" value="1" <?= (int)($p[$key] ?? 0) ? 'checked' : '' ?> class="mt-0.5 rounded border-slate-300 text-indigo-600">
        <span><span class="block text-sm font-medium text-slate-800"><?= e($label) ?></span><span class="block text-xs text-slate-500"><?= e($desc) ?></span></span>
      </label>
      <?php endforeach; ?>
    </div>
    <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Save preferences</button>
  </form>
  <p class="text-xs text-slate-400 mt-3">Delivery runs via <code>php database/run_jobs.php --notify</code> (scheduled task).</p>
</div>
<?php
renderView('', ['pageTitle' => 'Notifications', 'content' => ob_get_clean()]);
