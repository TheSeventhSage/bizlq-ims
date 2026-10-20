<?php
/**
 * PaymentModel - applies a successful Paystack charge (FR-PAY-06/08).
 *
 * `markPaid()` is the shared, idempotent routine that the webhook calls when a
 * charge.success arrives. It is invoked ONLY by the verified webhook (and tests) - that,
 * plus the super-admin override, are the sole writers of tenants.plan.
 *
 * The paid ladder is a superset: paying for Enterprise grants plan='enterprise' AND
 * enterprise_eligible=1 (the self-serve unlock), so the tenant can then run the wizard to
 * activate tier='enterprise'. Paying for Pro grants plan='pro'.
 */
class PaymentModel
{
    /**
     * Mark a payment succeeded and grant its plan. Idempotent: a missing row or one already
     * 'success' is a no-op (duplicate delivery). Returns ['applied'=>bool, 'plan'=>?string].
     */
    public static function markPaid(string $reference, string $payload = ''): array
    {
        if ($reference === '') return ['applied' => false, 'plan' => null];

        $payment = Database::fetchOne('SELECT * FROM payments WHERE reference = ?', [$reference]);
        if (!$payment || $payment['status'] === 'success') {
            return ['applied' => false, 'plan' => $payment['plan'] ?? null];
        }

        $grantPlan = ($payment['plan'] ?? 'pro') === 'enterprise' ? 'enterprise' : 'pro';

        // The gateway must confirm the amount and currency asked (RV-09).
        $data = json_decode($payload, true)['data'] ?? [];
        if ((int)($data['amount'] ?? -1) !== (int)$payment['amount'] || strtoupper((string)($data['currency'] ?? '')) !== 'NGN') {
            Logger::error("Payment {$reference} refused: gateway amount/currency does not match the order.");
            // Not final; a correct payload may still arrive later.
            Database::query("UPDATE payments SET gateway_response=? WHERE id=? AND status='pending'", [$payload, $payment['id']]);
            return ['applied' => false, 'plan' => null, 'mismatch' => true];
        }

        Database::beginTransaction();
        try {
            // Only the first success wins; a repeat changes nothing (RV-08).
            $won = Database::query(
                "UPDATE payments SET status='success', paid_at=NOW(), gateway_response=? WHERE id=? AND status IN ('pending','failed')",
                [$payload, $payment['id']]
            )->rowCount();
            if ($won !== 1) { Database::rollback(); return ['applied' => false, 'plan' => $payment['plan'] ?? null]; }
            Database::fetchValue('SELECT id FROM tenants WHERE id = ? FOR UPDATE', [$payment['tenant_id']]);

            // FR-PAY-08: extend 1 year from the GREATER of now or the current expiry, so an
            // early renewal (or renewal atop an override) never loses remaining time.
            $tenant = Database::fetchOne('SELECT plan, plan_expires_at FROM tenants WHERE id=?', [$payment['tenant_id']]);
            // A lower plan never replaces a higher running one.
            if ($tenant && $tenant['plan'] === 'enterprise' && (empty($tenant['plan_expires_at']) || strtotime($tenant['plan_expires_at']) > time())) $grantPlan = 'enterprise';
            $base   = ($tenant && $tenant['plan_expires_at'] && strtotime($tenant['plan_expires_at']) > time())
                    ? $tenant['plan_expires_at'] : date('Y-m-d H:i:s');
            $newExpiry = date('Y-m-d H:i:s', strtotime($base . ' +1 year'));

            if ($grantPlan === 'enterprise') {
                Database::query(
                    "UPDATE tenants SET plan='enterprise', plan_expires_at=?, plan_source='paystack', enterprise_eligible=1 WHERE id=?",
                    [$newExpiry, $payment['tenant_id']]
                );
            } else {
                Database::query(
                    "UPDATE tenants SET plan='pro', plan_expires_at=?, plan_source='paystack' WHERE id=?",
                    [$newExpiry, $payment['tenant_id']]
                );
            }

            Database::commit();

            // NFR-REL: queue a receipt email out-of-band (never block the webhook on SMTP).
            self::queueReceipt((int)$payment['tenant_id'], $grantPlan, (int)$payment['amount'], $reference);
            return ['applied' => true, 'plan' => $grantPlan];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('PaymentModel::markPaid failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Mark a payment failed (FR-PAY: charge.failed handling). Idempotent; only a still-pending row
     * is moved to 'failed'. Never touches tenants.plan (a failed charge grants nothing).
     */
    public static function markFailed(string $reference, string $payload = ''): array
    {
        if ($reference === '') return ['applied' => false];
        $payment = Database::fetchOne('SELECT * FROM payments WHERE reference = ?', [$reference]);
        if (!$payment || $payment['status'] !== 'pending') return ['applied' => false];
        Database::query("UPDATE payments SET status='failed', gateway_response=? WHERE id=?", [$payload, $payment['id']]);
        Logger::error('Payment ' . $reference . ' marked failed (charge.failed).');
        return ['applied' => true];
    }

    /**
     * Reconciliation sweep (NFR-REL-02): a webhook can be missed (e.g. it never reaches localhost).
     * This re-verifies still-pending payments older than $minAgeSecs and applies whatever it finds.
     * Safe to run repeatedly (markPaid/markFailed are idempotent).
     *
     * $verifier lets a test inject a fake in place of the live Paystack call (defaults to
     * Paystack::verify); it takes a reference and returns Paystack's verify response array. $tenantId
     * scopes the sweep to one tenant (null = ALL tenants, the production cron default) - a test always
     * passes its own id so it can never touch another tenant's real payments.
     * Returns ['checked'=>, 'applied'=>, 'failed'=>].
     */
    public static function reconcilePending(int $minAgeSecs = 300, int $limit = 50,
                                            ?callable $verifier = null, ?int $tenantId = null): array
    {
        $verifier ??= [Paystack::class, 'verify'];
        $where  = ["status='pending'", 'created_at <= DATE_SUB(NOW(), INTERVAL ? SECOND)'];
        $params = [$minAgeSecs];
        if ($tenantId !== null) { $where[] = 'tenant_id = ?'; $params[] = $tenantId; }
        $params[] = $limit;

        $rows = Database::fetchAll(
            'SELECT reference FROM payments WHERE ' . implode(' AND ', $where) . ' ORDER BY id LIMIT ?',
            $params
        );

        $checked = 0; $applied = 0; $failed = 0;
        foreach ($rows as $r) {
            $checked++;
            try {
                $res = $verifier($r['reference']);
                // Paystack shape: { status: <API-call ok bool>, data: { status: <txn state> } }.
                $txn = ($res['status'] ?? false) ? ($res['data']['status'] ?? null) : null;
                if ($txn === 'success') {
                    if (self::markPaid($r['reference'], json_encode($res))['applied']) $applied++;
                } elseif (in_array($txn, ['failed', 'abandoned', 'reversed'], true)) {
                    if (self::markFailed($r['reference'], json_encode($res))['applied']) $failed++;
                }
                // Anything else (still pending/ongoing, or an unreadable response) is left untouched
                // to be retried on the next sweep.
            } catch (Throwable $e) {
                Logger::error('Reconcile of ' . $r['reference'] . ' failed: ' . $e->getMessage());
            }
        }
        return ['checked' => $checked, 'applied' => $applied, 'failed' => $failed];
    }

    /** Queue a payment-receipt email if the tenant wants receipts (best-effort, non-blocking). */
    private static function queueReceipt(int $tenantId, string $plan, int $amount, string $reference): void
    {
        try {
            if (!class_exists('NotificationModel') || !class_exists('JobModel')) return;
            $prefs = NotificationModel::prefs($tenantId);
            if ((int)($prefs['payment_receipt'] ?? 1) !== 1) return;
            $to = $prefs['email_to'] ?? null;
            if (!$to) return;
            $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:520px;margin:0 auto;color:#0f172a">'
                  . '<h2 style="color:#2563eb">Payment received</h2>'
                  . '<p>Your ' . htmlspecialchars(ucfirst($plan)) . ' subscription is active.</p>'
                  . '<p>Amount: <strong>' . Money::format($amount) . '</strong><br>Reference: ' . htmlspecialchars($reference) . '</p>'
                  . '<p style="font-size:12px;color:#94a3b8">Thank you for using BIZLQ.</p></div>';
            JobModel::enqueue('email', ['to' => $to, 'to_name' => '', 'subject' => 'Your BIZLQ payment receipt',
                'html' => $html, 'text' => "Payment received for {$plan}. Amount " . Money::format($amount) . ". Ref {$reference}."], $tenantId);
        } catch (Throwable $e) {
            Logger::error('Receipt enqueue failed: ' . $e->getMessage());
        }
    }
}
