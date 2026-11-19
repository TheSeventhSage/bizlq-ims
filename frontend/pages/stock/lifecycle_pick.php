<?php
// Choose a product to open its lifecycle.
$opts = ['' => 'Choose a product'];
foreach ($products as $p) $opts[(int)$p['id']] = $p['name'];
?>
<?= bz_page('Product lifecycle', ['subtitle' => 'See the full stock and profit history of one product.']) ?>
<?php if (count($opts) === 1): ?>
<?= bz_card_open(['pad' => false, 'class' => 'max-w-lg']) ?>
  <?= bz_empty('No products yet.', bz_button('Add a product', ['href' => BASE_URL . '/products.php', 'icon' => 'plus'])) ?>
<?= bz_card_close() ?>
<?php else: ?>
<form method="GET" class="max-w-lg">
  <?= bz_card_open() ?>
    <?= bz_field('Product', bz_select('product_id', $opts, '', ['id' => 'lc_product', 'required' => true]), ['for' => 'lc_product']) ?>
    <div class="mt-6 flex sm:justify-end">
      <?= bz_button('View lifecycle', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?>
    </div>
  <?= bz_card_close() ?>
</form>
<?php endif; ?>
