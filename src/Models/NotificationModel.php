<?php
/**
 * NotificationModel - per-tenant notification preferences + enqueuing of digest emails via the
 * durable job queue (FR-NOTIF-01/02, NFR-REL-01). Enterprise-tier.
 *
 * Nothing here sends mail synchronously: each notice becomes an 'email' job that the worker
 * (database/run_jobs.php) drains. Digests are throttled to at most once per day per type via the
 * *_last_sent columns, so running the sweep repeatedly is safe (idempotent per day).
 */
class NotificationModel
{
    /** Preferences with safe defaults (a missing row = all-on to the owner's email). */
    public static function prefs(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $row = Database::fetchOne('SELECT * FROM notification_prefs WHERE tenant_id = ?', [$tenantId]);
        if ($row) return $row;
        return [
            'tenant_id' => $tenantId, 'email_to' => self::ownerEmail($tenantId),
            'low_stock' => 1, 'near_expiry' => 1, 'trial_ending' => 1,
            'payment_receipt' => 1, 'daily_summary' => 0,
            'low_stock_last_sent' => null, 'near_expiry_last_sent' => null, 'daily_summary_last_sent' => null,
        ];
    }

    private static function ownerEmail(int $tenantId): ?string
    {
        return Database::fetchValue(
            "SELECT u.email FROM users u LEFT JOIN roles r ON r.id = u.role_id AND r.tenant_id = u.tenant_id
             WHERE u.tenant_id = ? ORDER BY (r.name = 'Owner' AND r.is_system = 1) DESC, u.id ASC LIMIT 1",
            [$tenantId]
        );
    }

    public static function save(array $d, ?int $tenantId = null): void
    {
        $tenantId ??= Tenant::id();
        Database::query(
            'INSERT INTO notification_prefs (tenant_id, email_to, low_stock, near_expiry, trial_ending, payment_receipt, daily_summary)
             VALUES (?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE email_to=VALUES(email_to), low_stock=VALUES(low_stock),
                near_expiry=VALUES(near_expiry), trial_ending=VALUES(trial_ending),
                payment_receipt=VALUES(payment_receipt), daily_summary=VALUES(daily_summary)',
            [$tenantId, ($d['email_to'] ?? '') ?: null,
             !empty($d['low_stock']) ? 1 : 0, !empty($d['near_expiry']) ? 1 : 0,
             !empty($d['trial_ending']) ? 1 : 0, !empty($d['payment_receipt']) ? 1 : 0,
             !empty($d['daily_summary']) ? 1 : 0]
        );
    }

    /**
     * Build & enqueue any due digest emails for one tenant, honouring prefs + daily throttle.
     * Returns the number of emails enqueued. Called by the sweep (run_jobs.php --notify) per tenant.
     */
    public static function enqueueDigests(int $tenantId): int
    {
        $prefs = self::prefs($tenantId);
        $to    = $prefs['email_to'] ?: self::ownerEmail($tenantId);
        if (!$to) return 0;
        $today = date('Y-m-d');
        $queued = 0;

        // Low stock
        if ((int)$prefs['low_stock'] === 1 && $prefs['low_stock_last_sent'] !== $today) {
            $low = InventoryModel::lowStockProducts($tenantId);
            if ($low) {
                $rows = implode('', array_map(
                    fn($p) => '<li>' . htmlspecialchars($p['name']) . ' - <strong>' . (float)$p['quantity'] . '</strong> left</li>', $low));
                self::queueEmail($to, 'Low-stock alert (' . count($low) . ' item' . (count($low) === 1 ? '' : 's') . ')',
                    '<h2>Low stock</h2><ul>' . $rows . '</ul>', $tenantId);
                Database::query('UPDATE notification_prefs SET low_stock_last_sent = ? WHERE tenant_id = ?', [$today, $tenantId]);
                $queued++;
            }
        }

        // Near expiry (batch-tracked, Enterprise)
        if ((int)$prefs['near_expiry'] === 1 && $prefs['near_expiry_last_sent'] !== $today
            && class_exists('BatchModel') && Database::fetchValue('SELECT tier FROM tenants WHERE id = ?', [$tenantId]) === 'enterprise') {
            $exp = BatchModel::expiring(30, $tenantId);
            if ($exp) {
                $rows = implode('', array_map(
                    fn($b) => '<li>' . htmlspecialchars($b['product_name']) . ' - batch ' . htmlspecialchars($b['code'])
                            . ', expires ' . htmlspecialchars((string)$b['expiry_date']) . '</li>', $exp));
                self::queueEmail($to, 'Near-expiry alert (' . count($exp) . ' batch' . (count($exp) === 1 ? '' : 'es') . ')',
                    '<h2>Batches near expiry</h2><ul>' . $rows . '</ul>', $tenantId);
                Database::query('UPDATE notification_prefs SET near_expiry_last_sent = ? WHERE tenant_id = ?', [$today, $tenantId]);
                $queued++;
            }
        }

        // Renewal / trial-ending reminder (NFR-REL): fire once when the plan or trial is within 7
        // days of lapsing (and not already past), throttled to once/day.
        if ((int)$prefs['trial_ending'] === 1 && ($prefs['renewal_last_sent'] ?? null) !== $today) {
            $t = Database::fetchOne('SELECT plan, plan_expires_at, trial_ends_at FROM tenants WHERE id = ?', [$tenantId]);
            $ends = $t['plan_expires_at'] ?: ($t['trial_ends_at'] ?: null);
            if ($ends) {
                $days = (int)floor((strtotime($ends) - time()) / 86400);
                if ($days >= 0 && $days <= 7) {
                    $what = $t['plan_expires_at'] ? 'subscription' : 'trial';
                    self::queueEmail($to, "Your BIZLQ {$what} ends in {$days} day" . ($days === 1 ? '' : 's'),
                        "<h2>Renewal reminder</h2><p>Your {$what} ends on <strong>" . htmlspecialchars((string)$ends)
                        . "</strong> ({$days} day" . ($days === 1 ? '' : 's') . " left). Renew to keep uninterrupted access.</p>", $tenantId);
                    Database::query('UPDATE notification_prefs SET renewal_last_sent = ? WHERE tenant_id = ?', [$today, $tenantId]);
                    $queued++;
                }
            }
        }

        // Daily sales summary (yesterday)
        if ((int)$prefs['daily_summary'] === 1 && $prefs['daily_summary_last_sent'] !== $today) {
            $y = date('Y-m-d', strtotime('-1 day'));
            // Yesterday's figures come from the ledger, returns included (RV-06).
            $led = \Ims\Modules\Reports\Reports::totals($tenantId, $y, $y);
            $rev = $led['revenue'];
            $gp  = $led['revenue'] - $led['cogs'];
            $cnt = (int)Database::fetchValue("SELECT COUNT(*) FROM sales WHERE tenant_id=? AND status='completed' AND sale_date=?", [$tenantId, $y]);
            self::queueEmail($to, "Daily summary for {$y}",
                "<h2>Summary - {$y}</h2><p>Sales: <strong>{$cnt}</strong><br>Revenue: <strong>" . Money::format($rev)
                . "</strong><br>Gross profit: <strong>" . Money::format($gp) . '</strong></p>', $tenantId);
            Database::query('UPDATE notification_prefs SET daily_summary_last_sent = ? WHERE tenant_id = ?', [$today, $tenantId]);
            $queued++;
        }
        return $queued;
    }

    private static function queueEmail(string $to, string $subject, string $bodyHtml, int $tenantId): void
    {
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:560px;margin:0 auto;color:#0f172a">'
              . $bodyHtml . '<p style="font-size:12px;color:#94a3b8;margin-top:24px">Sent by BIZLQ. '
              . 'Manage alerts in Settings → Notifications.</p></div>';
        JobModel::enqueue('email', ['to' => $to, 'to_name' => '', 'subject' => $subject,
            'html' => $html, 'text' => strip_tags($bodyHtml)], $tenantId);
    }
}
