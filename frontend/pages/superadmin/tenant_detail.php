<?php
// One business: plan and Enterprise status, overrides, customer sync, payments.
$tid      = (int)$tenant['id'];
$name     = (string)$tenant['business_name'];
$eligible = !empty($tenant['enterprise_eligible']);
$day      = fn($d): string => $d ? date('j M Y', strtotime((string)$d)) : '-';
$dayTime  = fn($d): string => $d ? date('j M Y, H:i', strtotime((string)$d)) : '-';
$planBadge = $isPro ? bz_badge('Pro', 'success')
           : ($tenant['plan'] === 'pro' ? bz_badge('Pro (expired)', 'warning') : bz_badge(ucfirst($tenant['plan'])));
$payTone = ['success' => 'success', 'pending' => 'warning', 'failed' => 'danger'];
$change  = bz_button('Change plan', ['attrs' => bz_sheet_trigger('sa-plan'), 'class' => 'flex-1 sm:flex-none']);
?>
<?= bz_page($name, ['subtitle' => 'Tenant #' . $tid . ' · joined ' . $day($tenant['created_at']), 'back' => [BASE_URL . '/superadmin/index.php', 'Tenants'], 'actions' => $change]) ?>

<div class="max-w-6xl grid gap-5 lg:grid-cols-3 items-start">
  <div class="space-y-5">
    <?= bz_card_open(['title' => 'Plan']) ?>
      <?= bz_kv([
          ['Plan', $planBadge],
          ['Source', e($tenant['plan_source'])],
          ['Expires', $tenant['plan_expires_at'] ? e($day($tenant['plan_expires_at'])) : 'No expiry'],
      ]) ?>
    <?= bz_card_close() ?>

    <?= bz_card_open(['title' => 'Enterprise tier', 'action' => bz_tip('Independent of plan. Granting eligibility only unlocks the tenant\'s upgrade wizard. It never activates Enterprise.')]) ?>
      <?= bz_kv([
          ['Tier', $isEnt ? bz_badge('Enterprise', 'info') : bz_badge('SMB')],
          ['Wizard eligibility', $eligible ? bz_badge('Eligible', 'success') : bz_badge('Not eligible')],
          ['Activated', $isEnt && !empty($tenant['tier_activated_at']) ? e($day($tenant['tier_activated_at'])) : ''],
      ]) ?>
      <?php if ($isEnt): ?>
      <p class="mt-3 text-sm text-ink-3">This tenant activated Enterprise through the upgrade wizard.</p>
      <?php else: ?>
      <div class="mt-3"><?= bz_button($eligible ? 'Revoke eligibility' : 'Grant eligibility', ['variant' => 'secondary', 'attrs' => bz_sheet_trigger('sa-ent'), 'class' => 'w-full']) ?></div>
      <?php endif; ?>
    <?= bz_card_close() ?>

    <?php if ($crmCounts !== null): ?>
    <?= bz_card_open(['title' => 'Customer sync (CRM)']) ?>
      <?= bz_kv([
          ['Status', $crmOnT ? bz_badge('On', 'success') : bz_badge('Off')],
          ['Sales with a phone', (string)(int)$crmCounts['sales_with_phone']],
          ['Customers with a valid phone', (string)(int)$crmCounts['customers_with_phone']],
      ]) ?>
      <form method="POST" data-confirm="<?= e(($crmOnT ? 'Switch Customer sync off' : 'Switch Customer sync on') . ' for ' . $name . '?') ?>" class="mt-3">
        <?= CSRF::field() ?>
        <input type="hidden" name="tenant_id" value="<?= $tid ?>">
        <?= bz_button($crmOnT ? 'Switch off' : 'Switch on', ['type' => 'submit', 'variant' => 'secondary', 'class' => 'w-full', 'attrs' => 'name="crm_action" value="' . ($crmOnT ? 'disable' : 'enable') . '"']) ?>
      </form>
    <?= bz_card_close() ?>
    <?php endif; ?>

    <?= bz_card_open(['title' => 'View data (read only)']) ?>
      <div class="flex flex-wrap gap-3">
        <?php foreach ($drillPages as $dp): ?>
        <?= bz_button(ucfirst($dp), ['href' => BASE_URL . '/superadmin/tenant_view.php?id=' . $tid . '&page=' . $dp, 'variant' => 'secondary']) ?>
        <?php endforeach; ?>
      </div>
    <?= bz_card_close() ?>
  </div>

  <?= bz_card_open(['title' => 'Payment history', 'pad' => false, 'class' => 'overflow-hidden lg:col-span-2']) ?>
    <?php if (empty($payments)): ?>
    <?= bz_empty('No payments recorded.') ?>
    <?php else: ?>
    <?= bz_table_open(['Reference', ['Amount', 'right'], 'Status', 'Paid at', 'Created']) ?>
      <?php foreach ($payments as $p): ?>
      <tr class="<?= bz_tr_class() ?>">
        <td class="<?= bz_td_class('', 'title') ?> font-mono text-sm"><?= e($p['reference']) ?></td>
        <td class="<?= bz_td_class('right', 'value') ?>"><?= money($p['amount']) ?></td>
        <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge(ucfirst($p['status']), $payTone[$p['status']] ?? 'neutral') ?></td>
        <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= e($dayTime($p['paid_at'])) ?></td>
        <td class="<?= bz_td_class('muted') ?> whitespace-nowrap"><?= e($dayTime($p['created_at'])) ?></td>
      </tr>
      <?php endforeach; ?>
    <?= bz_table_close() ?>
    <?php endif; ?>
  <?= bz_card_close() ?>
</div>

<?= bz_sheet_open('sa-plan', 'Change plan') ?>
  <form method="POST" id="sa-plan-f" data-confirm="<?= e('Apply this plan override for ' . $name . '?') ?>" class="space-y-4">
    <?= CSRF::field() ?>
    <input type="hidden" name="tenant_id" value="<?= $tid ?>">
    <p class="text-sm text-ink-3">Independent of any Paystack payment. Every change is logged.</p>
    <?= bz_field('Expiry date (optional)', bz_input('expiry_date', ['id' => 'sa_expiry', 'type' => 'date', 'value' => $tenant['plan_expires_at'] ? date('Y-m-d', strtotime($tenant['plan_expires_at'])) : '']), ['for' => 'sa_expiry', 'hint' => 'Leave blank for no expiry.']) ?>
    <?= bz_field('Reason (logged)', bz_textarea('reason', '', ['id' => 'sa_reason', 'rows' => 2, 'maxlength' => 1000, 'placeholder' => 'Why is this override being applied?']), ['for' => 'sa_reason']) ?>
  </form>
<?= bz_sheet_close('<div class="flex gap-3">'
    . bz_button('Grant Pro', ['type' => 'submit', 'size' => 'lg', 'class' => 'flex-1', 'attrs' => 'form="sa-plan-f" name="override_action" value="grant"'])
    . bz_button('Revoke', ['type' => 'submit', 'size' => 'lg', 'variant' => 'secondary', 'class' => 'flex-1', 'attrs' => 'form="sa-plan-f" name="override_action" value="revoke"'])
    . '</div>') ?>

<?php if (!$isEnt): ?>
<?= bz_sheet_open('sa-ent', $eligible ? 'Revoke Enterprise eligibility' : 'Grant Enterprise eligibility') ?>
  <form method="POST" id="sa-ent-f" data-confirm="<?= e('Change Enterprise eligibility for ' . $name . '?') ?>" class="space-y-4">
    <?= CSRF::field() ?>
    <input type="hidden" name="tenant_id" value="<?= $tid ?>">
    <?= bz_field('Reason (logged)', bz_textarea('reason', '', ['id' => 'sa_ent_reason', 'rows' => 2, 'maxlength' => 1000, 'placeholder' => 'e.g. negotiated enterprise deal']), ['for' => 'sa_ent_reason']) ?>
  </form>
<?= bz_sheet_close(bz_button($eligible ? 'Revoke eligibility' : 'Grant eligibility', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="sa-ent-f" name="eligible_action" value="' . ($eligible ? 'revoke' : 'grant') . '"'])) ?>
<?php endif; ?>
