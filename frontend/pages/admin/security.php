<?php
// Two-step sign-in set-up for this user; Owner can require it for all.
$self = BASE_URL . '/security.php';
$full = 'w-full sm:w-auto';
?>
<?= bz_page('Security', ['subtitle' => 'Two-step sign-in asks for a code from an app on your phone as well as your password.']) ?>
<div class="max-w-2xl space-y-4">

<?php if ($newCodes): ?>
<section class="rounded-2xl bg-warning-bg p-5 text-warning-fg" role="alert">
  <h2 class="text-base font-semibold">Save your recovery codes now</h2>
  <p class="mt-1 text-sm">Each works once if you lose your phone. They are shown only this one time.</p>
  <div class="mt-3 grid grid-cols-2 gap-2 font-mono text-base text-ink">
    <?php foreach ($newCodes as $c): ?><div class="rounded-lg border border-line bg-surface px-3 py-2"><?= e($c) ?></div><?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?= bz_card_open(['title' => 'Your two-step sign-in', 'action' => $enabled ? bz_badge('On', 'success') : bz_badge('Off')]) ?>
  <?php if (!$enabled && !$setup): ?>
  <p class="text-base text-ink-2">You will need an authenticator app such as Google Authenticator, Microsoft Authenticator or Authy.</p>
  <form method="POST" action="<?= e($self) ?>" class="mt-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="start">
    <?= bz_button('Set up two-step sign-in', ['type' => 'submit', 'size' => 'lg', 'class' => $full]) ?>
  </form>

  <?php elseif (!$enabled && $setup): ?>
  <ol class="list-decimal space-y-3 pl-5 text-base text-ink-2">
    <li>In your authenticator app choose <strong class="font-semibold text-ink">Add account</strong>, then <strong class="font-semibold text-ink">Enter a setup key</strong>.</li>
    <li>Name it <strong class="font-semibold text-ink">BIZLQ</strong> and type this key (spaces do not matter):
      <div class="mt-2 select-all rounded-lg border border-line bg-surface-2 px-3.5 py-3 font-mono text-base text-ink [overflow-wrap:anywhere]"><?= e(trim(chunk_split($setup, 4, ' '))) ?></div>
      <?= bz_disclosure('Use a link instead', '<p class="text-sm text-ink-3 [overflow-wrap:anywhere]">Or open this link on your phone: ' . e(Totp::uri($setup, (string)($user['email'] ?: $user['username']))) . '</p>') ?></li>
    <li>Type the 6-digit code the app shows now.</li>
  </ol>
  <form method="POST" action="<?= e($self) ?>" class="mt-4 space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="confirm">
    <?= bz_field('Code from the app', bz_input('code', ['id' => 'tf_code', 'required' => true, 'inputmode' => 'numeric', 'autocomplete' => 'one-time-code', 'maxlength' => 7, 'placeholder' => '123456', 'class' => 'sm:w-48 text-center tracking-widest']), ['for' => 'tf_code']) ?>
    <?= bz_button('Turn on', ['type' => 'submit', 'size' => 'lg', 'class' => $full]) ?>
  </form>

  <?php else: ?>
  <p class="text-base text-ink-2">You have <strong class="font-semibold text-ink"><?= $codesLeft ?></strong> unused recovery code<?= $codesLeft === 1 ? '' : 's' ?>.</p>
  <div class="mt-4 flex flex-col gap-3 sm:flex-row">
    <?= bz_button('New recovery codes', ['variant' => 'secondary', 'attrs' => bz_sheet_trigger('sec-codes'), 'class' => $full]) ?>
    <?= bz_button('Turn off', ['variant' => 'secondary', 'attrs' => bz_sheet_trigger('sec-off'), 'class' => $full]) ?>
  </div>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php if (Permission::isOwner()): ?>
<?= bz_card_open(['title' => 'Require it for everyone', 'action' => $required ? bz_badge('Required', 'success') : bz_badge('Optional')]) ?>
  <p class="text-base text-ink-2">When on, every user in your business is asked to set up two-step sign-in before they can use anything else.</p>
  <form method="POST" action="<?= e($self) ?>" class="mt-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="require"><input type="hidden" name="require" value="<?= $required ? '0' : '1' ?>">
    <?= bz_button($required ? 'Make optional' : 'Require for everyone', ['type' => 'submit', 'variant' => 'secondary', 'class' => $full]) ?>
  </form>
<?= bz_card_close() ?>
<?php endif; ?>

</div>

<?php if ($enabled): ?>
<?= bz_sheet_open('sec-codes', 'New recovery codes') ?>
  <form method="POST" action="<?= e($self) ?>" id="sec-codes-f" class="space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="codes">
    <?= bz_field('Your password', bz_input('password', ['id' => 'sc_pw', 'type' => 'password', 'required' => true, 'autocomplete' => 'current-password']), ['for' => 'sc_pw', 'hint' => 'The old codes stop working.']) ?>
  </form>
<?= bz_sheet_close(bz_button('Issue new codes', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="sec-codes-f"'])) ?>

<?= bz_sheet_open('sec-off', 'Turn off two-step sign-in') ?>
  <form method="POST" action="<?= e($self) ?>" id="sec-off-f" class="space-y-4" data-confirm="Turn off two-step sign-in?">
    <?= CSRF::field() ?><input type="hidden" name="action" value="disable">
    <?= bz_field('Your password', bz_input('password', ['id' => 'so_pw', 'type' => 'password', 'required' => true, 'autocomplete' => 'current-password']), ['for' => 'so_pw']) ?>
  </form>
<?= bz_sheet_close(bz_button('Turn off', ['type' => 'submit', 'variant' => 'danger', 'size' => 'lg', 'attrs' => 'form="sec-off-f"'])) ?>
<?php endif; ?>
