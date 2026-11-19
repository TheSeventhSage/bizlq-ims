<?php
// Customer sync panel: backlog figures and records that failed.
$explain = bz_tip('Every sale that carries a customer phone number, and every customer with a valid phone, is passed to the Customers app. It collects them on a schedule, so a short delay is normal. Sales are never held up by this.', 'How sync works');
$lastAckText = $st['last_ack_at'] ? date('j M Y, H:i', strtotime($st['last_ack_at'])) : 'never';
?>
<?= bz_page('Customer sync', ['subtitle' => 'How far behind the Customers app is.']) ?>
<div class="max-w-4xl space-y-5">
  <?php if ($late): ?>
  <p class="rounded-lg bg-warning-bg px-4 py-3 text-base text-warning-fg" role="alert">The Customers app has not collected for <?= e($ageText) ?>. Sales are safe and will go across when it is running again.</p>
  <?php endif; ?>
  <?php if ($st['retention_warning']): ?>
  <p class="rounded-lg bg-warning-bg px-4 py-3 text-base text-warning-fg" role="alert"><?= e($st['retention_warning']) ?></p>
  <?php endif; ?>

  <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
    <?= bz_stat(['title' => 'Waiting to go across', 'side' => $explain, 'value' => '<span class="' . ($st['pending'] ? 'text-warning-fg' : 'text-ink') . '">' . (int)$st['pending'] . '</span>']) ?>
    <?= bz_stat(['title' => 'Oldest waiting', 'value' => e($ageText)]) ?>
    <?= bz_stat(['title' => 'Last heard from the Customers app', 'value' => e($lastAckText)]) ?>
    <?= bz_stat(['title' => 'Could not be applied', 'value' => '<span class="' . ($failures ? 'text-danger-fg' : 'text-ink') . '">' . count($failures) . '</span>']) ?>
  </div>

  <?= bz_card_open(['title' => 'Records the Customers app could not apply', 'pad' => false, 'class' => 'overflow-hidden']) ?>
    <?php if (!$failures): ?>
    <?= bz_empty('Nothing has failed.') ?>
    <?php else: ?>
    <?= bz_table_open(['Record', 'Reason', 'When', '']) ?>
      <?php foreach ($failures as $f): ?>
      <tr class="<?= bz_tr_class() ?>">
        <td class="<?= bz_td_class('', 'title') ?>"><?= $f['entity'] === 'sale' ? 'Sale #' : 'Customer #' ?><?= (int)$f['entity_id'] ?></td>
        <td class="<?= bz_td_class('muted', 'sub') ?>"><span class="rounded-md bg-surface-2 px-1.5 py-0.5 text-sm"><?= e($f['code']) ?></span> <?= e((string)$f['message']) ?></td>
        <td class="<?= bz_td_class('muted', 'value') ?> whitespace-nowrap"><?= e(date('j M Y, H:i', strtotime($f['reported_at']))) ?></td>
        <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([
            bz_menu_post('Resend', BASE_URL . '/customer_sync.php', ['action' => 'resend', 'entity' => $f['entity'], 'entity_id' => (int)$f['entity_id']]),
        ]) ?></td>
      </tr>
      <?php endforeach; ?>
    <?= bz_table_close() ?>
    <?php endif; ?>
  <?= bz_card_close() ?>
</div>
