<?php
declare(strict_types=1);

namespace Ims\Modules\Admin\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\Page;

// Paying for a plan with Paystack: start, then confirm.
final class PaymentPages
{
    use Page;

    // Only the plan comes from the form; the price never does.
    public function initiate(Request $req, Context $ctx): Response
    {
        $tid = $ctx->requireBusiness();
        $plan = $this->p($req, 'plan', 'pro') === 'enterprise' ? 'enterprise' : 'pro';
        $amount = ($plan === 'enterprise' ? (defined('ENTERPRISE_PLAN_PRICE_NGN') ? ENTERPRISE_PLAN_PRICE_NGN : 1500000) : PRO_PLAN_PRICE_NGN) * 100;
        $contact = \Database::fetchOne('SELECT u.email AS user_email, t.email AS tenant_email FROM users u JOIN tenants t ON t.id = u.tenant_id WHERE u.id = ?', [$ctx->userId]) ?? [];
        $email = filter_var($contact['user_email'] ?? '', FILTER_VALIDATE_EMAIL)
            ?: (filter_var($contact['tenant_email'] ?? '', FILTER_VALIDATE_EMAIL) ?: "tenant{$tid}@bizlq.local");
        // The reference carries the business id for the webhook.
        $reference = 'ims_' . $tid . '_' . $ctx->now()->getTimestamp() . '_' . bin2hex(random_bytes(4));
        \Database::query("INSERT INTO payments (tenant_id, reference, amount, plan, status) VALUES (?, ?, ?, ?, 'pending')", [$tid, $reference, $amount, $plan]);

        try {
            $resp = \Paystack::initialize($email, $amount, $reference);
        } catch (\RuntimeException $e) {
            $this->fail($reference, $e->getMessage());
            return $this->to('upgrade.php', 'error', 'Could not reach the payment gateway. Please try again.');
        }
        $url = $resp['data']['authorization_url'] ?? null;
        if (empty($resp['status']) || !$url) {
            $msg = (string)($resp['message'] ?? 'Payment could not be initialized.');
            $this->fail($reference, (string)json_encode($resp));
            \Logger::error('Paystack initialize failed: ' . $msg);
            return $this->to('upgrade.php', 'error', 'Payment could not be started: ' . $msg);
        }
        return Response::redirect((string)$url);
    }

    // Paystack sends the buyer back here; the page polls until settled.
    public function callback(Request $req, Context $ctx): Response
    {
        $tid = $ctx->requireBusiness();
        $reference = $this->q($req, 'reference', $this->q($req, 'trxref'));
        if ($reference === '') {
            $reference = (string)\Database::fetchValue("SELECT reference FROM payments WHERE tenant_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$tid]);
        }
        $state = $this->confirm($tid, $reference);
        if ($this->q($req, 'ajax') !== '') return Response::json(['state' => $state]);
        if ($state === 'success') return $this->to('index.php', 'success', 'Payment confirmed - your ' . ucfirst(\Plan::level()) . ' plan is now active. Welcome aboard!');
        return $this->page('admin/payment_confirm', compact('state', 'reference'), 'Confirming payment');
    }

    // Paystack's server calls this; ImsApp checked the signature.
    public function webhook(Request $req, Context $ctx): Response
    {
        $event = json_decode($req->rawBody, true);
        $type = is_array($event) ? (string)($event['event'] ?? '') : '';
        $reference = is_array($event) ? (string)($event['data']['reference'] ?? '') : '';
        try {
            if ($type === 'charge.success') \PaymentModel::markPaid($reference, $req->rawBody);
            elseif ($type === 'charge.failed') \PaymentModel::markFailed($reference, $req->rawBody);
        } catch (\Throwable $e) {
            \Logger::error('Webhook processing failed: ' . $e->getMessage());
            return Response::status(500);
        }
        return Response::text('OK');
    }

    // Verify with Paystack; success, pending, failed or error.
    private function confirm(int $tid, string $reference): string
    {
        if ($reference === '') return 'error';
        $status = \Database::fetchValue('SELECT status FROM payments WHERE reference = ? AND tenant_id = ?', [$reference, $tid]);
        if ($status === null || $status === false) return 'error';
        if ($status === 'success') return 'success';
        try {
            $resp = \Paystack::verify($reference);
        } catch (\Throwable $e) {
            \Logger::error('Payment callback verify failed for ' . $reference . ': ' . $e->getMessage());
            return 'error';
        }
        $paid = $resp['data']['status'] ?? '';
        if (!empty($resp['status']) && $paid === 'success') {
            return !empty(\PaymentModel::markPaid($reference, (string)json_encode($resp))['mismatch']) ? 'failed' : 'success';
        }
        return in_array($paid, ['failed', 'abandoned', 'reversed'], true) ? 'failed' : 'pending';
    }

    private function fail(string $reference, string $why): void
    {
        \Database::query("UPDATE payments SET status = 'failed', gateway_response = ? WHERE reference = ?", [$why, $reference]);
    }
}
