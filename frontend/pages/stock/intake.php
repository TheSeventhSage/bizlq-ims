<?php
// Scan a code, receive stock, scan next.
/** @var string $csrfToken */
$camBtn = bz_button_class('secondary');
$inputCls = bz_input_class();
?>
<?= bz_page('Add new stock', ['subtitle' => 'Scan or enter a product, record what came in, then save.']) ?>
<div class="max-w-xl space-y-4"
     x-data="stockIntake(<?= e(json_encode(BASE_URL)) ?>, <?= e(json_encode($csrfToken)) ?>)"
     x-init="init()">

  <div x-show="!product">
    <?= bz_card_open(['title' => 'Find a product']) ?>
      <div class="space-y-4">
        <div x-show="cameraSupported" x-cloak>
          <button type="button" @click="toggleCamera()" class="<?= e($camBtn) ?> w-full sm:w-auto">
            <?= ui_icon('scan', 'w-5 h-5', 2) ?>
            <span x-text="cameraOn ? 'Stop camera' : 'Scan with camera'"></span>
          </button>
        </div>
        <p x-show="!cameraSupported" x-cloak class="text-sm text-ink-3">
          Camera scanning isn't supported on this device or browser. Use the code field below.
        </p>

        <div x-show="cameraOn" x-cloak class="rounded-lg overflow-hidden border border-line bg-surface-2">
          <video x-ref="video" autoplay playsinline muted class="w-full aspect-video object-cover"></video>
        </div>

        <form @submit.prevent="lookup()" class="space-y-3">
          <?= bz_field('Barcode or SKU', '<input type="text" id="si_code" x-model="manualCode" x-ref="codeInput" autofocus autocomplete="off" placeholder="Scan or type a code" class="' . e($inputCls) . ' font-mono">', ['for' => 'si_code']) ?>
          <p x-show="lookupError" x-text="lookupError" class="text-sm font-medium text-danger-fg" role="alert"></p>
          <?= bz_button('Find', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?>
        </form>
      </div>
    <?= bz_card_close() ?>
  </div>

  <div x-show="product" x-cloak>
    <?= bz_card_open(['title' => 'Receive stock']) ?>
      <p class="font-semibold text-ink" x-text="product ? product.name : ''"></p>
      <p class="mb-4 text-sm text-ink-3" x-text="product ? ('Unit: ' + product.unit) : ''"></p>

      <div class="grid sm:grid-cols-2 gap-4">
        <?= bz_field('Quantity received', '<input type="number" id="si_qty" x-ref="qtyInput" x-model.number="form.quantity" step="0.0001" min="0.0001" inputmode="decimal" required class="' . e($inputCls) . ' text-right">', ['for' => 'si_qty']) ?>
        <?= bz_field('Unit cost', '<input type="number" id="si_cost" x-model.number="form.unit_cost" step="0.01" min="0" inputmode="decimal" class="' . e($inputCls) . ' text-right">', ['for' => 'si_cost']) ?>
        <div x-show="product && product.is_batch_tracked" x-cloak>
          <?= bz_field('Batch code', '<input type="text" id="si_batch" x-model="form.code" maxlength="80" :required="product && product.is_batch_tracked" class="' . e($inputCls) . '">', ['for' => 'si_batch']) ?>
        </div>
        <div x-show="product && product.is_batch_tracked" x-cloak>
          <?= bz_field('Expiry (optional)', '<input type="date" id="si_exp" x-model="form.expiry_date" class="' . e($inputCls) . '">', ['for' => 'si_exp']) ?>
        </div>
      </div>

      <p x-show="saveError" x-text="saveError" class="mt-4 text-sm font-medium text-danger-fg" role="alert"></p>

      <div class="mt-6 flex flex-col-reverse sm:flex-row sm:justify-end gap-3">
        <button type="button" @click="product = null" class="<?= e(bz_button_class('secondary')) ?>">Cancel</button>
        <button type="button" @click="save()" :disabled="saving" class="<?= e(bz_button_class('primary', 'lg')) ?>">
          <span x-text="saving ? 'Saving...' : 'Save and scan next'"></span>
        </button>
      </div>
    <?= bz_card_close() ?>
  </div>

  <?= bz_card_open(['title' => 'This session']) ?>
    <p x-show="log.length === 0" class="text-base text-ink-3">Nothing received yet this session.</p>
    <ul class="divide-y divide-line" x-show="log.length > 0" x-cloak>
      <template x-for="(entry, idx) in log" :key="idx">
        <li class="py-3 first:pt-0">
          <p class="font-medium text-ink [overflow-wrap:anywhere]" x-text="entry.name"></p>
          <p class="text-sm text-ink-3">+<span x-text="entry.quantity"></span> <span x-text="entry.unit"></span>, now <span x-text="entry.new_quantity"></span> <span x-text="entry.unit"></span></p>
        </li>
      </template>
    </ul>
    <div class="mt-4 flex items-center justify-between gap-4 border-t border-line pt-4">
      <span class="text-sm text-ink-3"><span x-text="log.length"></span> item<span x-show="log.length !== 1">s</span> received</span>
      <button type="button" @click="stopSession()" class="<?= e(bz_button_class('secondary')) ?>">Stop</button>
    </div>
  <?= bz_card_close() ?>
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
