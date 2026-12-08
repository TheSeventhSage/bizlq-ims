<?php
// Scan a code, receive stock, scan next.
/** @var string $csrfToken @var bool $canCreate @var list<array> $cats */
$camBtn = bz_button_class('secondary');
$inputCls = bz_input_class();
?>
<?= bz_page('Add new stock', ['subtitle' => 'Scan or enter a product, record what came in, then save.']) ?>
<div class="max-w-xl space-y-4"
     x-data="stockIntake(<?= e(json_encode(BASE_URL)) ?>, <?= e(json_encode($csrfToken)) ?>)"
     x-init="init()">

  <div x-show="showFind()">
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
          <?php if ($canCreate): ?>
          <button type="button" x-show="canAddNew()" x-cloak @click="startNew()" class="<?= e(bz_button_class('secondary')) ?> w-full sm:w-auto">Add it as a new product</button>
          <?php endif; ?>
          <?= bz_button('Find', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?>
        </form>
      </div>
    <?= bz_card_close() ?>
  </div>

  <?php if ($canCreate): ?>
  <div x-show="isNew()" x-cloak>
    <?= bz_card_open(['title' => 'New product']) ?>
      <p class="mb-4 text-base text-ink-2">Code <span class="font-mono text-ink" x-text="fresh.code"></span></p>
      <?php if (!$cats): ?>
      <p class="text-base text-ink-2">Add a category first. <?= bz_link('Categories', BASE_URL . '/categories') ?></p>
      <?php else: ?>
      <div class="space-y-4">
        <?= bz_field('Name', '<input type="text" id="np_name" x-ref="newName" x-model="fresh.name" maxlength="200" required class="' . e($inputCls) . '">', ['for' => 'np_name']) ?>
        <?= bz_field('Category', bz_select('', array_column($cats, 'name', 'id'), null, ['id' => 'np_cat', 'x-model' => 'fresh.category_id']), ['for' => 'np_cat']) ?>
        <div class="grid grid-cols-2 gap-4">
          <?= bz_field('Selling price (₦)', '<input type="number" id="np_price" x-model="fresh.selling_price" step="0.01" min="0" inputmode="decimal" class="' . e($inputCls) . ' text-right">', ['for' => 'np_price']) ?>
          <?= bz_field('Cost price (₦)', '<input type="number" id="np_cost" x-model="fresh.cost_price" step="0.01" min="0" inputmode="decimal" class="' . e($inputCls) . ' text-right">', ['for' => 'np_cost']) ?>
        </div>
        <?= bz_field('Quantity received', '<input type="number" id="np_qty" x-model="fresh.quantity" step="0.0001" min="0.0001" inputmode="decimal" class="' . e($inputCls) . ' text-right">', ['for' => 'np_qty']) ?>
      </div>
      <p x-show="freshError" x-text="freshError" class="mt-4 text-sm font-medium text-danger-fg" role="alert"></p>
      <div class="mt-6 flex flex-col-reverse sm:flex-row sm:justify-end gap-3">
        <button type="button" @click="cancelNew()" class="<?= e(bz_button_class('secondary')) ?>">Cancel</button>
        <button type="button" @click="saveNew()" :disabled="saving" class="<?= e(bz_button_class('primary', 'lg')) ?>">
          <span x-text="saving ? 'Saving...' : 'Add and scan next'"></span>
        </button>
      </div>
      <?php endif; ?>
    <?= bz_card_close() ?>
  </div>
  <?php endif; ?>

  <div x-show="product" x-cloak>
    <?= bz_card_open(['title' => 'Receive stock']) ?>
      <p class="font-semibold text-ink" x-text="product ? product.name : ''"></p>
      <p class="mb-4 text-sm text-ink-3" x-text="product ? ('Unit: ' + product.unit) : ''"></p>

      <div class="grid sm:grid-cols-2 gap-4">
        <div class="sm:col-span-2" x-show="isSerial()" x-cloak>
          <?= bz_field('Serial numbers', '<textarea id="si_sn" x-ref="snInput" x-model="form.serials" rows="4" autocomplete="off" placeholder="Scan or type one per line" class="' . e($inputCls) . ' h-auto py-2 font-mono"></textarea>', ['for' => 'si_sn']) ?>
          <p class="mt-1 text-sm text-ink-3"><span x-text="serialCount()"></span> received</p>
        </div>
        <div x-show="!isSerial()">
          <?= bz_field('Quantity received', '<input type="number" id="si_qty" x-ref="qtyInput" x-model.number="form.quantity" step="0.0001" min="0.0001" inputmode="decimal" class="' . e($inputCls) . ' text-right">', ['for' => 'si_qty']) ?>
        </div>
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
    form: { quantity: 1, unit_cost: 0, code: '', expiry_date: '', serials: '' },
    saving: false,
    saveError: '',
    log: [],
    fresh: null,
    freshError: '',
    unknownCode: '',

    showFind() { return !this.product && !this.fresh; },
    isNew() { return !!this.fresh; },
    canAddNew() { return !!this.unknownCode && !this.fresh; },
    startNew() {
      const cat = document.getElementById('np_cat');
      this.fresh = { code: this.unknownCode, name: '', category_id: cat ? cat.value : '', selling_price: '', cost_price: '', quantity: 1 };
      this.freshError = '';
      this.$nextTick(() => { if (this.$refs.newName) this.$refs.newName.focus(); });
    },
    cancelNew() { this.fresh = null; this.unknownCode = ''; this.$nextTick(() => { if (this.$refs.codeInput) this.$refs.codeInput.focus(); }); },
    async saveNew() {
      if (!this.fresh || this.saving) return;
      this.saving = true;
      this.freshError = '';
      try {
        const body = new URLSearchParams(Object.assign({ ajax: 'create', csrf_token: csrfToken }, this.fresh));
        const data = await (await fetch(`${baseUrl}/stock_intake.php`, { method: 'POST', body })).json();
        if (data.success) {
          this.log.unshift({ name: data.product_name, unit: data.unit, quantity: data.quantity, new_quantity: data.new_quantity });
          this.cancelNew();
          this.manualCode = '';
        } else {
          this.freshError = data.error || Object.values(data.errors || {})[0] || 'Could not add this product.';
        }
      } catch (e) {
        this.freshError = 'Save failed. Check your connection and try again.';
      } finally {
        this.saving = false;
      }
    },
    isSerial() { return !!(this.product && this.product.track_serials); },
    serialList() { return this.form.serials.split(/[\r\n,]+/).map((s) => s.trim()).filter(Boolean); },
    serialCount() { const n = this.serialList().length; return n + (n === 1 ? ' unit' : ' units'); },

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
      this.unknownCode = '';
      try {
        const res = await fetch(`${baseUrl}/stock_intake.php?ajax=scan&code=${encodeURIComponent(code)}`);
        const data = await res.json();
        if (data.error) {
          this.lookupError = data.error;
          this.unknownCode = data.unknown ? code : '';
          this.product = null;
        } else {
          this.product = data;
          this.form = { quantity: 1, unit_cost: data.cost_price || 0, code: '', expiry_date: '', serials: '' };
          this.saveError = '';
          this.$nextTick(() => { const f = data.track_serials ? this.$refs.snInput : this.$refs.qtyInput; if (f) f.focus(); });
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
          serials: this.isSerial() ? this.serialList().join('\n') : '',
          unit_cost: this.form.unit_cost,
        });
        const res = await fetch(`${baseUrl}/stock_intake.php`, { method: 'POST', body });
        const data = await res.json();
        if (data.success) {
          this.log.unshift({
            name: data.product_name,
            unit: data.unit,
            quantity: data.quantity || this.form.quantity,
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
