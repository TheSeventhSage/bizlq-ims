<?php
// Notification preferences: one address and five switches.
$switches = '';
foreach ($rows as [$key, $label, $desc]) {
    $switches .= bz_toggle($key, $label, ['hint' => $desc, 'checked' => (bool)(int)($p[$key] ?? 0)]);
}
$how = '<p class="text-sm text-ink-3">Delivery runs via <code class="font-mono">php database/run_jobs.php --notify</code> (scheduled task).</p>';
?>
<?= bz_page('Notifications', ['subtitle' => 'Digest emails are sent asynchronously (at most once a day per type).']) ?>
<?= bz_card_open(['class' => 'max-w-2xl']) ?>
  <form method="POST" class="space-y-5">
    <?= CSRF::field() ?>
    <?= bz_field('Send alerts to', bz_input('email_to', ['id' => 'n_email', 'type' => 'email', 'value' => $p['email_to'] ?? '', 'placeholder' => 'owner@business.com']), ['for' => 'n_email', 'hint' => "Leave blank to use the Owner's account email."]) ?>
    <div class="space-y-2 border-t border-line pt-3"><?= $switches ?></div>
    <?= bz_disclosure('How delivery works', $how) ?>
    <div class="flex sm:justify-end"><?= bz_button('Save preferences', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?></div>
  </form>
<?= bz_card_close() ?>
