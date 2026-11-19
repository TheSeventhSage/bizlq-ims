<?php
// Enterprise already on: confirmation and a quiet way back to SMB.
$back = '<p class="text-base text-ink-2">This hides Enterprise features and returns the SMB view. <strong>Nothing is deleted</strong> - your enterprise setup is retained and restored if you upgrade again.</p>'
      . '<form method="POST" data-confirm="Return to the SMB view? Your enterprise data is kept, not deleted.">' . CSRF::field()
      . bz_button('Return to SMB', ['type' => 'submit', 'variant' => 'secondary', 'attrs' => 'name="action" value="downgrade"', 'class' => 'w-full sm:w-auto']) . '</form>';
?>
<?= bz_page('Enterprise') ?>
<?= bz_card_open(['class' => 'max-w-2xl']) ?>
  <p class="flex items-center gap-3 text-2xl font-bold text-ink"><span class="text-success-fg"><?= ui_icon('check-circle', 'w-7 h-7', 1.8) ?></span>Enterprise is active</p>
  <p class="mt-2 text-base text-ink-2">Your account is on the Enterprise tier<?= $mainLoc ? ', operating from <strong>' . e($mainLoc['name']) . '</strong>' : '' ?>. Enterprise modules unlock as they ship.</p>
  <div class="mt-3 border-t border-line pt-1"><?= bz_disclosure('Return to SMB…', $back) ?></div>
<?= bz_card_close() ?>
