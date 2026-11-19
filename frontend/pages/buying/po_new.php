<?php
// New purchase order: supplier, details and product lines.
/** @var array $suppliers */
/** @var array $products */
/** @var bool $poUomEnabled */
/** @var array $poUomMap */
$poUrl  = BASE_URL . '/purchase_orders.php';
$field  = bz_input_class();
$select = 'h-11 px-3 rounded-lg border border-line bg-surface text-base text-ink focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20';
?>
<?= bz_page('New purchase order', ['back' => [$poUrl, 'All purchase orders']]) ?>
<?php if (!$suppliers): ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden max-w-3xl']) ?>
  <?= bz_empty('Add a supplier first.', bz_button('Add a supplier', ['href' => BASE_URL . '/suppliers.php', 'variant' => 'secondary'])) ?>
<?= bz_card_close() ?>
<?php else: ?>
<div x-data="poForm()">
<form method="POST" action="<?= e($poUrl) ?>">
  <?= CSRF::field() ?><input type="hidden" name="action" value="create">
  <?= bz_card_open(['class' => 'max-w-3xl']) ?>
    <div class="space-y-4">
      <?= bz_field('Supplier', bz_select('supplier_id', array_column($suppliers, 'name', 'id'), null, ['id' => 'po_supplier', 'required' => true]), ['for' => 'po_supplier']) ?>
      <div class="grid sm:grid-cols-2 gap-4">
        <?= bz_field('Expected date', bz_input('expected_date', ['id' => 'po_expected', 'type' => 'date']), ['for' => 'po_expected']) ?>
        <?= bz_field('Note', bz_input('note', ['id' => 'po_note', 'maxlength' => 255]), ['for' => 'po_note']) ?>
      </div>
    </div>

    <h2 class="mt-6 text-base font-semibold text-ink">Lines</h2>
    <div class="mt-2 divide-y divide-line">
      <template x-for="(line, i) in lines" :key="i">
        <div class="py-4 space-y-3">
          <div class="flex items-center gap-2">
            <select :name="'product_id['+i+']'" x-model="line.pid" aria-label="Product" class="flex-1 min-w-0 <?= $select ?>">
              <option value="">Product…</option>
              <?php foreach ($products as $p): ?><option value="<?= (int)$p['id'] ?>" data-cost="<?= e(Money::input((int)$p['cost_price'])) ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
            </select>
            <?= bz_icon_button('x', 'Remove line', ['attrs' => '@click="removeLine(i)"']) ?>
          </div>
          <div class="grid grid-cols-2 gap-3">
            <?php if ($poUomEnabled): ?>
            <select :name="'uom_id['+i+']'" x-model="line.uom" x-show="(uoms[line.pid]||[]).length" x-cloak aria-label="Unit" class="col-span-2 <?= $select ?>">
              <option value="">base unit</option>
              <template x-for="u in (uoms[line.pid]||[])" :key="u.id"><option :value="u.id" x-text="u.name"></option></template>
            </select>
            <?php endif; ?>
            <input :name="'quantity['+i+']'" x-model="line.qty" type="number" step="0.0001" min="0" inputmode="decimal" placeholder="Quantity" aria-label="Quantity" class="<?= $field ?> text-right tabular-nums">
            <input :name="'unit_cost['+i+']'" x-model="line.cost" type="number" step="0.01" min="0" inputmode="decimal" placeholder="Unit cost" aria-label="Unit cost" class="<?= $field ?> text-right tabular-nums">
          </div>
        </div>
      </template>
    </div>
    <div class="mt-2"><?= bz_button('Add a line', ['variant' => 'secondary', 'icon' => 'plus', 'attrs' => '@click="addLine()"']) ?></div>

    <div class="mt-6 flex sm:justify-end border-t border-line pt-5">
      <?= bz_button('Create draft PO', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?>
    </div>
  <?= bz_card_close() ?>
</form>
</div>
<script nonce="<?= csp_nonce() ?>">
function poForm(){
  return {
    uoms: <?= json_encode((object)$poUomMap) ?>,
    lines: [{pid:'', qty:'', cost:'', uom:''}],
    addLine(){ this.lines.push({pid:'', qty:'', cost:'', uom:''}); },
    removeLine(i){ this.lines.splice(i,1); if(!this.lines.length) this.addLine(); },
  };
}
document.addEventListener('alpine:init', () => Alpine.data('poForm', poForm));
</script>
<?php endif; ?>
