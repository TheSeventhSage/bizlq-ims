<?php
/**
 * Paystack redirect callback. Unlike the webhook (which Paystack calls server-to-server and
 * cannot reach a localhost dev box), this runs an OUTBOUND verify to Paystack - which works
 * everywhere - and applies the payment itself via PaymentModel::markPaid (idempotent, so it's
 * safe even if the webhook also lands). No full-page reloads: if the charge is still pending,
 * a small fetch loop polls the ?ajax endpoint.
 */
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/Views/view_helper.php';
Auth::require();

// Paystack appends ?reference / ?trxref; fall back to the tenant's latest pending payment.
$reference = (string)($_GET['reference'] ?? $_GET['trxref'] ?? '');
if ($reference === '') {
    $p = Database::fetchOne(
        "SELECT reference FROM payments WHERE tenant_id=? AND status='pending' ORDER BY id DESC LIMIT 1",
        [Tenant::id()]
    );
    $reference = $p['reference'] ?? '';
}

/** Verify with Paystack and apply if paid. Returns 'success'|'pending'|'failed'|'error'. */
function confirmPayment(string $reference): string
{
    if ($reference === '') return 'error';

    // Only act on this tenant's own payment (defence in depth).
    $row = Database::fetchOne('SELECT status FROM payments WHERE reference=? AND tenant_id=?', [$reference, Tenant::id()]);
    if (!$row) return 'error';
    if ($row['status'] === 'success') return 'success'; // webhook may have won the race

    try {
        $resp = Paystack::verify($reference);
    } catch (Throwable $e) {
        Logger::error('Payment callback verify failed for ' . $reference . ': ' . $e->getMessage());
        return 'error';
    }

    $status = $resp['data']['status'] ?? '';
    if (!empty($resp['status']) && $status === 'success') {
        $r = PaymentModel::markPaid($reference, json_encode($resp));
        return !empty($r['mismatch']) ? 'failed' : 'success';
    }
    if (in_array($status, ['failed', 'abandoned', 'reversed'], true)) return 'failed';
    return 'pending';
}

// Lightweight JSON poll endpoint (called by fetch - no page reload).
if (isset($_GET['ajax'])) {
    jsonResponse(['state' => confirmPayment($reference)]);
}

// Synchronous first attempt - the common case resolves immediately.
$state = confirmPayment($reference);
if ($state === 'success') {
    Flash::success('Payment confirmed - your ' . ucfirst(Plan::level()) . ' plan is now active. Welcome aboard!');
    redirect('index.php');
}

$pageTitle = 'Confirming Payment';
ob_start(); ?>
<div class="max-w-md mx-auto text-center py-20" x-data="payPoll(<?= htmlspecialchars(json_encode($state), ENT_QUOTES) ?>)" x-init="run()">
  <!-- Pending / working -->
  <div x-show="state === 'pending'">
    <div class="w-14 h-14 border-4 border-amber-200 border-t-amber-500 rounded-full animate-spin mx-auto mb-6"></div>
    <h1 class="text-xl font-bold text-slate-900 mb-2">Confirming your payment…</h1>
    <p class="text-slate-600 text-sm">Checking with the payment gateway - this only takes a moment.</p>
    <p class="text-slate-400 text-xs mt-2" x-show="tries > 3">Still working… you can safely wait on this page.</p>
    <button @click="check()" x-show="tries >= max" x-cloak class="mt-6 px-4 py-2 bg-amber-500 hover:bg-amber-600 text-white rounded-lg text-sm font-medium">Check again</button>
  </div>
  <!-- Failed -->
  <div x-show="state === 'failed'" x-cloak>
    <div class="w-14 h-14 bg-red-100 text-red-600 rounded-full flex items-center justify-center mx-auto mb-6"><svg class="w-7 h-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg></div>
    <h1 class="text-xl font-bold text-slate-900 mb-2">Payment not completed</h1>
    <p class="text-slate-600 text-sm mb-6">The payment wasn't successful. You can try again - you won't be charged twice.</p>
    <div class="flex gap-3 justify-center">
      <a href="<?= BASE_URL ?>/upgrade.php" class="px-4 py-2 bg-amber-500 hover:bg-amber-600 text-white rounded-lg text-sm font-medium">Try again</a>
      <a href="<?= BASE_URL ?>/index.php" class="px-4 py-2 border border-slate-300 rounded-lg text-sm hover:bg-slate-50">Back to Dashboard</a>
    </div>
  </div>
  <!-- Error (couldn't verify) -->
  <div x-show="state === 'error'" x-cloak>
    <div class="w-14 h-14 bg-amber-100 rounded-full flex items-center justify-center mx-auto mb-6 text-2xl">⏳</div>
    <h1 class="text-xl font-bold text-slate-900 mb-2">Couldn't confirm just yet</h1>
    <p class="text-slate-600 text-sm mb-6">We couldn't reach the payment gateway to confirm. If you completed payment, it will activate shortly - try checking again.</p>
    <div class="flex gap-3 justify-center">
      <button @click="retry()" class="px-4 py-2 bg-amber-500 hover:bg-amber-600 text-white rounded-lg text-sm font-medium">Check again</button>
      <a href="<?= BASE_URL ?>/index.php" class="px-4 py-2 border border-slate-300 rounded-lg text-sm hover:bg-slate-50">Back to Dashboard</a>
    </div>
  </div>
</div>
<script nonce="<?= csp_nonce() ?>">
function payPoll(initial) {
  return {
    state: initial, tries: 0, max: 10,
    async check() {
      try {
        const r = await fetch('<?= BASE_URL ?>/payments/callback.php?ajax=1&reference=<?= rawurlencode($reference) ?>');
        const j = await r.json();
        this.state = j.state;
        if (j.state === 'success') { window.location = '<?= BASE_URL ?>/index.php'; return true; }
        return j.state === 'failed';
      } catch (e) { this.state = 'error'; return true; }
    },
    async run() {
      // Only the 'pending' state needs polling; do it with fetch (no page reload).
      while (this.state === 'pending' && this.tries < this.max) {
        this.tries++;
        await new Promise(r => setTimeout(r, 3000));
        if (await this.check()) break;
      }
    },
    retry() { this.state = 'pending'; this.tries = 0; this.run(); }
  };
}
document.addEventListener('alpine:init', () => Alpine.data('payPoll', payPoll));
</script>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => $pageTitle, 'content' => $content]);
