<?php
/**
 * Job worker (NFR-REL-01). Drains the `jobs` queue and, with --notify, first sweeps enterprise
 * tenants to enqueue any due notification digests (FR-NOTIF-01).
 *
 * Run from cron / Windows Task Scheduler, e.g. every 5 minutes:
 *     php database/run_jobs.php --notify
 *
 * Idempotent: digests are throttled to once/day per type; jobs are claimed under a row lock so
 * parallel runners never double-send.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../src/bootstrap.php';

$opts = getopt('', ['notify', 'reconcile', 'max::']);
$max  = isset($opts['max']) ? max(1, (int)$opts['max']) : 100;

// Customer sync housekeeping (cheap, and only while the integration is on): forget old request ids, purge the feed
// past its retention (never below the safe minimum), drop expired sign-in codes and long-dead CRM sessions.
if (Crm::enabled()) {
    try {
        $n = DbNonceStore::purge(); $f = FeedModel::purge(); $s = SsoModel::purge();
        fwrite(STDOUT, "Customer sync: purged {$n} nonce(s), {$f} feed row(s), {$s} sso row(s).
");
    } catch (Throwable $e) {
        Logger::error('Customer sync housekeeping failed: ' . $e->getMessage());
        fwrite(STDOUT, "Customer sync housekeeping error (logged).
");
    }
}

// Automatic days: close yesterday and open today.
foreach (Database::fetchAll("SELECT id FROM tenants WHERE operating_mode = 'auto'") as $t) {
    try { Ims\Modules\Day\Day::rollover((int)$t['id'], date('Y-m-d')); }
    catch (Throwable $e) { Logger::error('Day rollover failed for business ' . $t['id'] . ': ' . $e->getMessage()); }
}

// Order page housekeeping: forget orders handled more than a year ago (the sale is the record).
try { $o = OrderModel::purge(); if ($o) fwrite(STDOUT, "Orders: purged {$o} old handled order(s).
"); }
catch (Throwable $e) { Logger::error('Order housekeeping failed: ' . $e->getMessage()); }

// 0) Payment reconciliation sweep (NFR-REL-02): re-verify pending payments a missed webhook left
//    behind. Applies success/failure idempotently.
if (isset($opts['reconcile'])) {
    try {
        $r = PaymentModel::reconcilePending(300, 50);
        fwrite(STDOUT, "Reconcile: checked {$r['checked']}, applied {$r['applied']}, failed {$r['failed']}.\n");
    } catch (Throwable $e) {
        Logger::error('Reconcile sweep failed: ' . $e->getMessage());
        fwrite(STDOUT, "Reconcile sweep error (logged).\n");
    }
}

// 1) Notification sweep - enqueue digests for every Enterprise tenant that opted in.
if (isset($opts['notify'])) {
    $tenants = Database::fetchAll("SELECT id FROM tenants WHERE tier = 'enterprise'");
    $enq = 0;
    foreach ($tenants as $t) {
        try { $enq += NotificationModel::enqueueDigests((int)$t['id']); }
        catch (Throwable $e) { Logger::error('Digest sweep failed for tenant ' . $t['id'] . ': ' . $e->getMessage()); }
    }
    fwrite(STDOUT, "Notification sweep: enqueued {$enq} email(s).\n");
}

// 2) Drain the queue.
$done = 0; $failed = 0;
for ($i = 0; $i < $max; $i++) {
    $job = JobModel::claimNext();
    if (!$job) break;
    try {
        if (JobModel::run($job)) { JobModel::markDone((int)$job['id']); $done++; }
        else { JobModel::markFailed((int)$job['id'], 'run() returned false', (int)$job['attempts']); $failed++; }
    } catch (Throwable $e) {
        JobModel::markFailed((int)$job['id'], $e->getMessage(), (int)$job['attempts']);
        Logger::error('Job ' . $job['id'] . ' threw: ' . $e->getMessage());
        $failed++;
    }
}
fwrite(STDOUT, "Processed {$done} job(s), {$failed} failure(s). Pending: " . JobModel::pendingCount() . "\n");
