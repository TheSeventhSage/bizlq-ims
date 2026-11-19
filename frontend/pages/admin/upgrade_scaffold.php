<?php
// Stage 1: company name, tax id, main location, how you trade.
$mode = $scaffold['operating_mode'] ?? 'continuous';
$modes = [
    'continuous' => 'Continuously, with no daily open and close',
    'auto'       => 'Day by day, opened and closed automatically at midnight',
    'daily'      => 'Day by day: open and close each business day',
];
?>
<?= bz_page('Upgrade to Enterprise', ['subtitle' => "You'll keep running as normal - nothing changes until you confirm the final step."]) ?>
<?php require __DIR__ . '/upgrade_steps.php'; ?>
<?= bz_card_open(['title' => 'Organisation details', 'note' => 'The foundations your enterprise catalogue will reference. You can refine these later.', 'class' => 'max-w-3xl']) ?>
  <form method="POST" class="space-y-4">
    <?= CSRF::field() ?>
    <div class="grid gap-4 sm:grid-cols-2">
      <?= bz_field('Registered company name', bz_input('company_legal_name', ['id' => 'up_company', 'maxlength' => 200, 'value' => $scaffold['company_legal_name'] ?? '', 'placeholder' => 'e.g. Acme Trading Ltd']), ['for' => 'up_company']) ?>
      <?= bz_field('Tax / VAT ID (optional)', bz_input('tax_id', ['id' => 'up_tax', 'maxlength' => 100, 'value' => $scaffold['tax_id'] ?? '', 'placeholder' => 'e.g. 01234567-0001']), ['for' => 'up_tax']) ?>
    </div>
    <?= bz_field('Main location name', bz_input('main_location_name', ['id' => 'up_loc', 'maxlength' => 120, 'value' => $scaffold['main_location_name'] ?? 'Main Location', 'placeholder' => 'Main Location']), ['for' => 'up_loc', 'hint' => 'All your current stock will be assigned to this location, quantities unchanged.']) ?>
    <?= bz_field('How do you trade?', bz_select('operating_mode', $modes, $mode, ['id' => 'op_mode']), ['for' => 'op_mode', 'hint' => 'You can change this later in Settings.']) ?>
    <div class="flex flex-col-reverse gap-3 border-t border-line pt-4 sm:flex-row-reverse sm:justify-start">
      <?= bz_button('Continue', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'name="action" value="save_scaffold"', 'class' => 'w-full sm:w-auto']) ?>
      <?= bz_button('Cancel', ['type' => 'submit', 'variant' => 'quiet', 'attrs' => 'name="action" value="abandon" formnovalidate', 'class' => 'w-full sm:w-auto']) ?>
    </div>
  </form>
<?= bz_card_close() ?>
