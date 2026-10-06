<?php
/**
 * Mobile scan-driven stock intake (backlog E1/E2). Scan a barcode with the camera, or type a
 * code/SKU, to identify a product; fill in only the fields that matter; save; scan the next one -
 * no per-item add -> record -> save round trip. Shares BatchModel::receiveStock() with the manual
 * "opening batch" form on batches.php. Works for both SMB and Enterprise tenants: receiveStock()
 * already branches on whether the product is batch-tracked, and BarcodeModel::resolve() falls
 * back to matching the product SKU even without the Enterprise-only barcodes feature.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
Permission::require('inventory.manage');

// AJAX: resolve a scanned/typed code to a product.
if (isset($_GET['ajax']) && $_GET['ajax'] === 'scan') {
    $hit = BarcodeModel::resolve((string)($_GET['code'] ?? ''));
    jsonResponse($hit ? [
        'product_id'       => (int)$hit['product_id'],
        'name'             => $hit['name'],
        'unit'             => $hit['unit'],
        'is_batch_tracked' => (bool)$hit['is_batch_tracked'] && Tier::feature('batches'),
        'cost_price'       => ((int)$hit['cost_price']) / 100,   // naira for the form field
    ] : ['error' => 'No product matches that code.']);
}

// AJAX: record one intake (a single scan-and-save). Each save commits independently via
// BatchModel::receiveStock(), so there is no server-side "session" state to open/close.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === 'receive') {
    CSRF::require();
    $pid  = (int)($_POST['product_id'] ?? 0);
    $qty  = Sanitize::decimal($_POST['quantity'] ?? 0);
    $code = Sanitize::string($_POST['code'] ?? '', 80) ?: null;
    $exp  = Sanitize::date($_POST['expiry_date'] ?? '') ?: null;
    $cost = Sanitize::money($_POST['unit_cost'] ?? 0);

    $product = ProductModel::find($pid);
    if (!$product) {
        jsonResponse(['success' => false, 'error' => 'Product not found.']);
    }

    $result = BatchModel::receiveStock($pid, $qty, $code, $exp, $cost);
    jsonResponse($result + ['product_name' => $product['name'], 'unit' => $product['unit']]);
}

$csrfToken = CSRF::token();

ob_start(); ?>
<div class="max-w-xl mx-auto"
     x-data="stockIntake(<?= e(json_encode(BASE_URL)) ?>, <?= e(json_encode($csrfToken)) ?>)"
     x-init="init()">

  <?= ui_page_header('Stock intake', [
        'subtitle' => 'Scan or enter a product, record what came in, save, then scan the next one.',
  ]) ?>

  <?= ui_panel_open(['title' => 'Find a product']) ?>
    <div class="flex flex-wrap items-center gap-2 mb-3">
      <button type="button" x-show="cameraSupported" x-cloak @click="toggleCamera()"
              class="inline-flex items-center gap-2 rounded-lg font-semibold transition-colors whitespace-nowrap px-4 py-2 text-sm bg-primary text-primary-fg hover:bg-primary-strong shadow-sm">
        <?= ui_icon('scan', 'w-4 h-4', 2) ?>
        <span x-text="cameraOn ? 'Stop camera' : 'Scan with camera'"></span>
      </button>
      <p x-show="!cameraSupported" x-cloak class="text-xs text-ink-3">
        Camera scanning isn't supported on this device or browser. Use the code field below.
      </p>
    </div>

    <div x-show="cameraOn" x-cloak class="mb-3 rounded-xl overflow-hidden border border-line bg-shell">
      <video x-ref="video" autoplay playsinline muted class="w-full aspect-video object-cover"></video>
    </div>

    <form @submit.prevent="lookup()" class="flex gap-2">
      <input type="text" x-model="manualCode" x-ref="codeInput" autofocus
             placeholder="Scan or type a barcode / SKU"
             class="flex-1 min-w-0 px-3 py-2 border border-line rounded-lg text-sm font-mono bg-surface text-ink focus:ring-2 focus:ring-primary focus:border-transparent">
      <?= ui_btn('Find', ['type' => 'submit', 'variant' => 'ghost']) ?>
    </form>
    <p class="text-xs mt-2 min-h-[1rem]" :class="lookupError ? 'text-danger' : 'text-ink-3'" x-text="lookupError"></p>
  <?= ui_panel_close() ?>

  <div x-show="product" x-cloak class="mt-4">
    <?= ui_panel_open(['title' => 'Receive stock']) ?>
      <p class="text-sm font-semibold text-ink" x-text="product ? product.name : ''"></p>
      <p class="text-xs text-ink-3 mb-4" x-text="product ? ('Unit: ' + product.unit) : ''"></p>

      <div class="grid grid-cols-2 gap-3">
        <?= ui_field('<input type="number" x-ref="qtyInput" x-model.number="form.quantity" step="0.01" min="0.01" inputmode="decimal"
                       class="w-full px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink text-right">',
                     ['label' => 'Quantity received', 'required' => true]) ?>
        <?= ui_field('<input type="number" x-model.number="form.unit_cost" step="0.01" min="0" inputmode="decimal"
                       class="w-full px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink text-right">',
                     ['label' => 'Unit cost']) ?>
        <div class="col-span-2" x-show="product && product.is_batch_tracked" x-cloak>
          <?= ui_field('<input type="text" x-model="form.code" maxlength="80" :required="product && product.is_batch_tracked"
                         class="w-full px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink">',
                       ['label' => 'Batch code', 'required' => true]) ?>
        </div>
        <div class="col-span-2" x-show="product && product.is_batch_tracked" x-cloak>
          <?= ui_field('<input type="date" x-model="form.expiry_date"
                         class="w-full px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink">',
                       ['label' => 'Expiry (optional)']) ?>
        </div>
      </div>

      <p class="text-xs mt-3 min-h-[1rem] text-danger" x-text="saveError"></p>

      <div class="flex gap-3 mt-3">
        <button type="button" @click="save()" :disabled="saving"
                class="inline-flex items-center gap-2 rounded-lg font-semibold transition-colors whitespace-nowrap px-4 py-2 text-sm bg-primary text-primary-fg hover:bg-primary-strong shadow-sm disabled:opacity-50">
          <span x-text="saving ? 'Saving...' : 'Save and scan next'"></span>
        </button>
        <button type="button" @click="product = null"
                class="inline-flex items-center gap-2 rounded-lg font-semibold transition-colors whitespace-nowrap px-4 py-2 text-sm bg-surface text-ink border border-line hover:bg-surface-2 shadow-sm">
          Cancel
        </button>
      </div>
    <?= ui_panel_close() ?>
  </div>

  <div class="mt-4">
    <?= ui_panel_open(['title' => 'This session']) ?>
      <div x-show="log.length === 0" class="text-sm text-ink-3">Nothing received yet this session.</div>
      <ul class="space-y-2" x-show="log.length > 0">
        <template x-for="(entry, idx) in log" :key="idx">
          <li class="flex items-center justify-between text-sm border-b border-line last:border-0 pb-2 last:pb-0">
            <span class="text-ink"><span x-text="entry.name"></span> <span class="text-ink-3">+<span x-text="entry.quantity"></span> <span x-text="entry.unit"></span></span></span>
            <span class="text-ink-3 text-xs">now <span x-text="entry.new_quantity"></span> <span x-text="entry.unit"></span></span>
          </li>
        </template>
      </ul>
      <div class="flex items-center justify-between mt-4 pt-3 border-t border-line">
        <span class="text-xs text-ink-3"><span x-text="log.length"></span> item<span x-show="log.length !== 1">s</span> received</span>
        <button type="button" @click="stopSession()"
                class="inline-flex items-center gap-2 rounded-lg font-semibold transition-colors whitespace-nowrap px-4 py-2 text-sm bg-danger text-white hover:brightness-95 shadow-sm">
          Stop
        </button>
      </div>
    <?= ui_panel_close() ?>
  </div>
</div>

<script src="<?= BASE_URL ?>/assets/vendor/zxing.min.js"></script>
<script src="<?= BASE_URL ?>/assets/js/scanner.js"></script>
<script nonce="<?= csp_nonce() ?>">
function stockIntake(baseUrl, csrfToken) {
  return {
    cameraSupported: false,
    cameraOn: false,
    manualCode: '',
    lookupError: '',
    product: null,
    form: { quantity: 1, unit_cost: 0, code: '', expiry_date: '' },
    saving: false,
    saveError: '',
    log: [],

    init() {
      this.cameraSupported = window.BizlqScanner ? window.BizlqScanner.supported() : false;
    },

    toggleCamera() {
      if (this.cameraOn) { this.stopCamera(); return; }
      this.cameraOn = true;
      this.$nextTick(() => {
        window.BizlqScanner.start(this.$refs.video, (text) => {
          this.stopCamera();
          this.manualCode = text;
          this.lookup();
        }, (reason) => {
          this.cameraOn = false;
          this.lookupError = reason === 'permission_denied'
            ? 'Camera permission was denied. Use the code field instead.'
            : 'Could not start the camera. Use the code field instead.';
        });
      });
    },

    stopCamera() {
      if (window.BizlqScanner) window.BizlqScanner.stop();
      this.cameraOn = false;
    },

    async lookup() {
      const code = this.manualCode.trim();
      if (!code) return;
      this.lookupError = '';
      try {
        const res = await fetch(`${baseUrl}/stock_intake.php?ajax=scan&code=${encodeURIComponent(code)}`);
        const data = await res.json();
        if (data.error) {
          this.lookupError = data.error;
          this.product = null;
        } else {
          this.product = data;
          this.form = { quantity: 1, unit_cost: data.cost_price || 0, code: '', expiry_date: '' };
          this.saveError = '';
          this.$nextTick(() => { if (this.$refs.qtyInput) this.$refs.qtyInput.focus(); });
        }
      } catch (e) {
        this.lookupError = 'Lookup failed. Check your connection and try again.';
        this.product = null;
      }
    },

    async save() {
      if (!this.product || this.saving) return;
      this.saving = true;
      this.saveError = '';
      try {
        const body = new URLSearchParams({
          ajax: 'receive',
          csrf_token: csrfToken,
          product_id: this.product.product_id,
          quantity: this.form.quantity,
          code: this.form.code,
          expiry_date: this.form.expiry_date,
          unit_cost: this.form.unit_cost,
        });
        const res = await fetch(`${baseUrl}/stock_intake.php`, { method: 'POST', body });
        const data = await res.json();
        if (data.success) {
          this.log.unshift({
            name: data.product_name,
            unit: data.unit,
            quantity: this.form.quantity,
            new_quantity: data.new_quantity,
          });
          this.product = null;
          this.manualCode = '';
          this.$nextTick(() => { if (this.$refs.codeInput) this.$refs.codeInput.focus(); });
        } else {
          this.saveError = data.error || 'Could not save this intake.';
        }
      } catch (e) {
        this.saveError = 'Save failed. Check your connection and try again.';
      } finally {
        this.saving = false;
      }
    },

    stopSession() {
      this.stopCamera();
      window.location.href = `${baseUrl}/batches.php`;
    },
  };
}
document.addEventListener('alpine:init', () => Alpine.data('stockIntake', stockIntake));
</script>
<?php
renderView('', ['pageTitle' => 'Stock intake', 'content' => ob_get_clean()]);
