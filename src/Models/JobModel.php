<?php
/**
 * JobModel - a durable job queue so a web request never blocks on a slow side-effect like SMTP
 * (NFR-REL-01). Jobs are enqueued in-request and drained out-of-band by database/run_jobs.php
 * (a cron / scheduled task). Currently used for outbound email (notifications, receipts).
 *
 * Claiming is concurrency-safe: a worker flips exactly one pending row to 'running' under a
 * row lock (FOR UPDATE + SKIP LOCKED where available) so two workers never take the same job.
 */
class JobModel
{
    private const MAX_ATTEMPTS = 5;

    /** Enqueue a job. Safe to call from any request; returns the job id. */
    public static function enqueue(string $type, array $payload = [], ?int $tenantId = null, ?string $runAfter = null): int
    {
        Database::query(
            'INSERT INTO jobs (tenant_id, type, payload, status, run_after)
             VALUES (?,?,?,"pending",?)',
            [$tenantId, $type, json_encode($payload), $runAfter ?: date('Y-m-d H:i:s')]
        );
        return (int)Database::lastInsertId();
    }

    /** Claim the next due pending job, marking it 'running'. Returns the row or null. */
    public static function claimNext(): ?array
    {
        Database::beginTransaction();
        try {
            // SKIP LOCKED keeps parallel workers from contending on the same row (MariaDB 10.6+);
            // it degrades gracefully to plain FOR UPDATE where unsupported.
            $sql = 'SELECT * FROM jobs WHERE status = "pending" AND run_after <= NOW()
                    ORDER BY id LIMIT 1 FOR UPDATE';
            try { $row = Database::fetchOne($sql . ' SKIP LOCKED'); }
            catch (Throwable $e) { $row = Database::fetchOne($sql); }

            if (!$row) { Database::commit(); return null; }
            Database::query('UPDATE jobs SET status = "running", attempts = attempts + 1 WHERE id = ?', [$row['id']]);
            Database::commit();
            // Reflect the just-applied increment so the caller's retry/backoff math is consistent
            // with what's now in the row (the SELECT captured the pre-claim value).
            $row['attempts'] = (int)$row['attempts'] + 1;
            return $row;
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Job claim failed: ' . $e->getMessage());
            return null;
        }
    }

    public static function markDone(int $id): void
    {
        Database::query('UPDATE jobs SET status = "done", last_error = NULL WHERE id = ?', [$id]);
    }

    /** Mark failed. Retries with backoff until MAX_ATTEMPTS, then parks as 'failed'. */
    public static function markFailed(int $id, string $error, int $attempts): void
    {
        if ($attempts >= self::MAX_ATTEMPTS) {
            Database::query('UPDATE jobs SET status = "failed", last_error = ? WHERE id = ?', [mb_substr($error, 0, 500), $id]);
        } else {
            $delay = (int)pow(2, $attempts) * 60; // exponential backoff, minutes → seconds
            Database::query(
                'UPDATE jobs SET status = "pending", last_error = ?, run_after = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id = ?',
                [mb_substr($error, 0, 500), $delay, $id]
            );
        }
    }

    /** Run one job by dispatching on its type. Returns true on success. */
    public static function run(array $job): bool
    {
        $payload = $job['payload'] ? json_decode($job['payload'], true) : [];
        switch ($job['type']) {
            case 'email':
                return Mailer::sendRaw(
                    (string)($payload['to'] ?? ''), (string)($payload['to_name'] ?? ''),
                    (string)($payload['subject'] ?? ''), (string)($payload['html'] ?? ''),
                    (string)($payload['text'] ?? '')
                );
            default:
                Logger::error('Unknown job type: ' . $job['type']);
                return false;
        }
    }

    public static function pendingCount(): int
    {
        return (int)Database::fetchValue('SELECT COUNT(*) FROM jobs WHERE status = "pending"');
    }
}
