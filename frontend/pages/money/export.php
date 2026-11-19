<?= bz_page('Accounting exports', ['subtitle' => 'Download standard reports as CSV for your accountant.']) ?>

<?= bz_card_open(['class' => 'max-w-2xl']) ?>
  <form method="GET" class="space-y-5">
    <div class="grid sm:grid-cols-2 gap-4">
      <?= bz_field('From', bz_input('from', ['type' => 'date', 'value' => $from, 'id' => 'exp-from']), ['for' => 'exp-from']) ?>
      <?= bz_field('To', bz_input('to', ['type' => 'date', 'value' => $to, 'id' => 'exp-to']), ['for' => 'exp-to']) ?>
    </div>
    <div class="flex flex-col sm:flex-row sm:flex-wrap gap-3">
      <?= bz_button('Profit and loss', ['type' => 'submit', 'icon' => 'download', 'size' => 'lg', 'attrs' => 'name="type" value="pl"', 'class' => 'w-full sm:w-auto']) ?>
      <?= bz_button('VAT return', ['type' => 'submit', 'variant' => 'secondary', 'icon' => 'download', 'attrs' => 'name="type" value="vat"', 'class' => 'w-full sm:w-auto']) ?>
      <?= bz_button('Ledger (raw)', ['type' => 'submit', 'variant' => 'secondary', 'icon' => 'download', 'attrs' => 'name="type" value="ledger"', 'class' => 'w-full sm:w-auto']) ?>
    </div>
  </form>
<?= bz_card_close() ?>
