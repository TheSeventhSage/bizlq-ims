<?php
$modeText = $continuous ? 'Continuous (sales never gated)' : 'Daily (open/close day)';
$subtitle = $modeText . ' · variance limit ' . html_entity_decode(money($threshold))
    . ($tenant['period_lock_date'] ? ' · locked up to ' . date('j M Y', strtotime($tenant['period_lock_date'])) : '');
$dateLabel = date('j M Y', strtotime($date));
$multiLoc  = count($cashLocs) > 1;

$locOptions = $cashRestricted ? [] : ['' => 'All locations'];
foreach ($cashLocs as $l) $locOptions[(string)(int)$l['id']] = $l['name'];
$locField = ($multiLoc || $cashRestricted)
    ? bz_field('Location', bz_select('location_id', $locOptions, null, ['id' => 'cu-loc']), ['for' => 'cu-loc'])
    : '';
$moveLocs = array_column($cashLocs, 'name', 'id');
$moveLocField = ($multiLoc || $cashRestricted)
    ? bz_field('Location', bz_select('location_id', $moveLocs, null, ['id' => 'cm-loc']), ['for' => 'cm-loc'])
    : '';

$statusTone = ['open' => 'neutral', 'counted' => 'warning', 'approved' => 'success', 'rejected' => 'danger'];
$statusText = ['open' => 'Open', 'counted' => 'Counted', 'approved' => 'Finalized', 'rejected' => 'Rejected'];
$statusBadge = fn(string $s): string => bz_badge($statusText[$s] ?? ucfirst($s), $statusTone[$s] ?? 'neutral');
$varClass = fn($v): string => (int)$v === 0 ? 'text-ink' : ((float)$v < 0 ? 'text-danger-fg' : 'text-warning-fg');
$varText  = fn($v): string => ((float)$v > 0 ? '+' : '') . money($v);

$settingsBtn = $canManage ? bz_button('Operating settings', ['variant' => 'secondary', 'attrs' => bz_sheet_trigger('cash-settings'), 'class' => 'flex-1 sm:flex-none']) : '';
$modeTip = bz_tip('Automatic: days close at midnight and open by themselves. Manual: open a business day, trade, count, close; sales need an open day. Continuous: trade all day and night, sales are never blocked; reconcile with a cash-up and a period lock.', 'Operating mode');
$expectedTip = bz_tip('Credit sales are left out. They are money owed to you, not cash in the drawer.' . ($multiLoc ? ' A cash-up for one location counts the cash sales and refunds made there. Customer receipts belong to the all-locations figure.' : ''), 'Expected cash');
$varTip = bz_tip('Counted cash minus expected cash. A minus means cash is missing; a plus means there is extra.', 'Variance');
$moveTip = bz_tip('Cash in: change or float added. Cash drop: cash taken to the safe or bank. Supplier paid: a supplier paid from the drawer.', 'Cash in and out');
?>
<?= bz_page('Cash-up', ['subtitle' => $subtitle, 'actions' => $settingsBtn]) ?>
<div class="max-w-4xl space-y-5">

  <?= bz_card_open(['pad' => false]) ?>
    <?= bz_toolbar('<form method="get" class="w-full sm:w-auto">'
        . '<label for="cu-date" class="sr-only">Business date</label>'
        . bz_input('date', ['id' => 'cu-date', 'type' => 'date', 'value' => $date, 'max' => $today, 'data-autosubmit' => true, 'aria-label' => 'Business date', 'class' => 'sm:w-48'])
        . '</form>') ?>
  <?= bz_card_close() ?>

  <?php if (!$blind): ?>
  <?= bz_card_open(['title' => 'Expected drawer cash', 'note' => $dateLabel . ($multiLoc ? ' · all locations' : ''), 'action' => $expectedTip]) ?>
    <p class="mb-2 text-2xl font-bold text-ink tabular-nums"><?= money($breakdown['expected']) ?></p>
    <?= bz_kv(array_values(array_filter([
        ['Opening float',     money($breakdown['float'] ?? 0)],
        ['Plus cash sales',   money($breakdown['sales'])],
        ['Plus cash receipts', '<span class="text-success-fg">' . money($breakdown['receipts']) . '</span>'],
        ($breakdown['pay_ins'] ?? 0) ? ['Plus cash in', '<span class="text-success-fg">' . money($breakdown['pay_ins']) . '</span>'] : null,
        ['Minus cash refunds', '<span class="text-danger-fg">' . money($breakdown['refunds']) . '</span>'],
        ['Minus drawer expenses', '<span class="text-danger-fg">' . money($breakdown['drawer_expenses'] ?? 0) . '</span>'],
        ($breakdown['cash_out'] ?? 0) ? ['Minus cash out', '<span class="text-danger-fg">' . money($breakdown['cash_out']) . '</span>'] : null,
    ]))) ?>
  <?= bz_card_close() ?>
  <?php endif; ?>

  <?php foreach ($todays as $cu):
      $needsApproval = CashUpModel::requiresApproval($cu);
      $recount = CashUpModel::needsRecount($cu);
      $cid = (int)$cu['id'];
      $where = !empty($cu['location_id']) ? ' · ' . ($locNames[(int)$cu['location_id']] ?? 'Location') : ($multiLoc ? ' · All locations' : '');
      $showCount = $canCount && ($cu['status'] === 'open' || $recount);
  ?>
  <?= bz_card_open(['title' => 'Shift: ' . $cu['shift'] . $where, 'action' => ($cu['status'] === 'open' || $blind ? '' : $varTip) . $statusBadge($recount ? 'rejected' : $cu['status'])]) ?>
    <?php if ($cu['status'] !== 'open'): ?>
      <?php if ($blind): ?>
      <?= bz_kv([['Counted', money($cu['counted_cash'])]]) ?>
      <?php else: ?>
      <?= bz_kv([
          ['Expected', money($cu['expected_cash'])],
          ['Counted',  money($cu['counted_cash'])],
          ['Variance', '<span class="font-semibold ' . $varClass($cu['variance']) . '">' . $varText($cu['variance']) . '</span>'],
      ]) ?>
      <?php endif; ?>
    <?php endif; ?>
    <?php if ($showCount): ?>
    <form method="post" class="<?= $cu['status'] === 'open' ? '' : 'mt-4 ' ?>space-y-4">
      <?= CSRF::field() ?><input type="hidden" name="action" value="count"><input type="hidden" name="id" value="<?= $cid ?>">
      <?= bz_field($recount ? 'Recount drawer cash (₦)' : 'Counted drawer cash (₦)', bz_input('counted_cash', ['id' => 'cu-count-' . $cid, 'type' => 'number', 'step' => '0.01', 'min' => '0', 'required' => true, 'inputmode' => 'decimal', 'class' => 'text-right']), ['for' => 'cu-count-' . $cid]) ?>
      <?= bz_field('Note', bz_input('note', ['id' => 'cu-note-' . $cid, 'maxlength' => 500]), ['for' => 'cu-note-' . $cid]) ?>
      <?= bz_button('Record count', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?>
    </form>
    <?php elseif ($cu['status'] === 'counted' && !$canApprove): ?>
    <p class="mt-4 text-base text-ink-2"><?= $needsApproval && !$blind ? 'The difference is over ' . money($threshold) . '. A manager must review it.' : 'Counted. A manager finalizes it.' ?></p>
    <?php endif; ?>
    <?php if ($cu['status'] === 'counted' && $canApprove && !$recount): ?>
    <form method="post" class="mt-4 space-y-4">
      <?= CSRF::field() ?><input type="hidden" name="action" value="decide"><input type="hidden" name="id" value="<?= $cid ?>">
      <?php if ($needsApproval): ?>
      <?= bz_field('Reason (recommended)', bz_input('reason', ['id' => 'cu-reason-' . $cid, 'maxlength' => 500]), ['for' => 'cu-reason-' . $cid]) ?>
      <?php endif; ?>
      <div class="flex flex-col sm:flex-row-reverse sm:justify-end gap-3">
        <button type="submit" name="decision" value="approved" class="<?= bz_button_class('primary', 'lg') ?> w-full sm:w-auto"><?= $needsApproval ? 'Approve' : 'Finalize' ?></button>
        <button type="submit" name="decision" value="rejected" data-confirm="Reject this cash-up? A recount will be needed." data-confirm-ok="Reject" data-confirm-tone="danger" class="<?= bz_button_class('secondary') ?>">Reject</button>
      </div>
    </form>
    <?php endif; ?>
    <?php $apprs = $cu['status'] === 'open' ? [] : CashUpModel::approvals($cid); if ($apprs): ?>
    <ul class="mt-4 pt-3 border-t border-line space-y-1 text-sm text-ink-2">
      <?php foreach ($apprs as $a): ?>
      <li><span class="font-semibold <?= $a['action'] === 'approved' ? 'text-success-fg' : 'text-danger-fg' ?>"><?= e(ucfirst($a['action'])) ?></span> by <?= e($a['actor_name'] ?? 'system') ?> · <?= e(date('j M Y, H:i', strtotime($a['created_at']))) ?><?= $a['reason'] ? ' - ' . e($a['reason']) : '' ?></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  <?= bz_card_close() ?>
  <?php endforeach; ?>

  <?php if ($canCount): ?>
  <?php if (!$existing): ?>
  <?= bz_card_open(['title' => 'Start a cash-up', 'note' => $dateLabel]) ?>
    <form method="post" class="space-y-4">
      <?= CSRF::field() ?><input type="hidden" name="action" value="open">
      <?= bz_field('Shift label', bz_input('shift', ['id' => 'cu-shift', 'value' => 'default', 'maxlength' => 40]), ['for' => 'cu-shift']) ?>
      <?= $locField ?>
      <?= bz_button('Start cash-up', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?>
    </form>
  <?= bz_card_close() ?>
  <?php else: ?>
  <form method="post" class="space-y-3">
    <?= CSRF::field() ?><input type="hidden" name="action" value="open">
    <input type="hidden" name="shift" value="shift-<?= count($todays) + 1 ?>">
    <?= $locField ?>
    <?= bz_button('Add another shift for ' . $dateLabel, ['type' => 'submit', 'variant' => 'secondary', 'class' => 'w-full sm:w-auto']) ?>
  </form>
  <?php endif; ?>
  <?php endif; ?>

  <?= bz_card_open(['title' => 'Cash in and out', 'note' => $dateLabel, 'action' => $moveTip, 'pad' => false, 'class' => 'overflow-hidden']) ?>
    <?php if (!$moves): ?>
    <?= bz_empty('No cash added or taken out.', $canCount ? bz_button('Record cash in or out', ['variant' => 'secondary', 'attrs' => bz_sheet_trigger('cash-move')]) : '') ?>
    <?php else: ?>
    <ul class="divide-y divide-line">
      <?php foreach ($moves as $m): $in = $m['kind'] === 'pay_in'; ?>
      <li class="flex items-center gap-3 px-4 py-3 sm:px-5">
        <div class="min-w-0 flex-1">
          <p class="text-base font-medium text-ink"><?= e(\Ims\Modules\Finance\CashMovements::KINDS[$m['kind']] ?? $m['kind']) ?><?= $m['supplier_name'] ? ' · ' . e($m['supplier_name']) : '' ?></p>
          <p class="text-sm text-ink-3"><?= e(date('H:i', strtotime($m['created_at']))) ?> · <?= e($m['by_name'] ?? 'system') ?><?= !empty($m['location_id']) && $multiLoc ? ' · ' . e($locNames[(int)$m['location_id']] ?? '') : '' ?><?= $m['note'] ? ' · ' . e($m['note']) : '' ?></p>
        </div>
        <span class="text-base font-semibold tabular-nums <?= $in ? 'text-success-fg' : 'text-danger-fg' ?>"><?= ($in ? '+' : '-') . money($m['amount']) ?></span>
        <?php if ($canApprove): ?>
        <form method="post" class="m-0" data-confirm="Remove this entry?" data-confirm-ok="Remove" data-confirm-tone="danger">
          <?= CSRF::field() ?><input type="hidden" name="action" value="unmove"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
          <button type="submit" class="inline-flex items-center justify-center w-11 h-11 rounded-lg text-ink-2 hover:bg-surface-2 transition-colors" aria-label="Remove entry"><?= ui_icon('x', 'w-5 h-5', 1.8) ?></button>
        </form>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($canCount): ?>
    <div class="border-t border-line px-4 py-3 sm:px-5"><?= bz_button('Record cash in or out', ['variant' => 'secondary', 'attrs' => bz_sheet_trigger('cash-move'), 'class' => 'w-full sm:w-auto']) ?></div>
    <?php endif; ?>
    <?php endif; ?>
  <?= bz_card_close() ?>

  <?= bz_card_open(['title' => 'Recent cash-ups', 'pad' => false, 'class' => 'overflow-hidden']) ?>
    <?php if (!$history['data']): ?>
    <?= bz_empty('No cash-ups yet.') ?>
    <?php else: ?>
    <?= bz_table_open($blind ? ['Date', 'Shift', ['Counted', 'right'], 'Status'] : ['Date', 'Shift', ['Expected', 'right'], ['Counted', 'right'], ['Variance', 'right'], 'Status']) ?>
      <?php foreach ($history['data'] as $h): $open = $h['status'] === 'open'; $href = BASE_URL . '/cash_up.php?date=' . $h['business_date']; ?>
      <tr class="<?= bz_tr_class() ?>" data-href="<?= e($href) ?>">
        <td class="<?= bz_td_class('', 'title') ?>"><a href="<?= e($href) ?>" class="text-primary-strong hover:underline"><?= e(date('j M Y', strtotime($h['business_date']))) ?></a></td>
        <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($h['shift']) ?></td>
        <?php if (!$blind): ?><td class="<?= bz_td_class('right') ?>"><?= money($h['expected_cash']) ?></td><?php endif; ?>
        <td class="<?= bz_td_class('right') ?>"><?= $open ? '-' : money($h['counted_cash']) ?></td>
        <?php if (!$blind): ?><td class="<?= bz_td_class('right', 'value') ?> <?= $open ? 'text-ink-3' : $varClass($h['variance']) ?>"><?= $open ? '-' : $varText($h['variance']) ?></td><?php endif; ?>
        <td class="<?= bz_td_class('', 'state') ?>"><?= $statusBadge($h['status']) ?></td>
      </tr>
      <?php endforeach; ?>
    <?= bz_table_close() ?>
    <?= bz_pagination($history['pagination'], BASE_URL . '/cash_up.php?x=1', 'cash-ups') ?>
    <?php endif; ?>
  <?= bz_card_close() ?>
</div>

<?php if ($canCount): ?>
<?= bz_sheet_open('cash-move', 'Cash in or out') ?>
  <form method="post" id="cash-move-f" class="space-y-5">
    <?= CSRF::field() ?><input type="hidden" name="action" value="move">
    <?= bz_field('What happened', bz_select('kind', ['drop' => 'Cash taken out (to safe or bank)', 'pay_in' => 'Cash put in', 'supplier' => 'Paid a supplier'], 'drop',
        ['id' => 'cm-kind', 'data-toggle-target' => 'cm-sup', 'data-toggle-value' => 'supplier']), ['for' => 'cm-kind']) ?>
    <?= bz_field('Amount (₦)', bz_input('amount', ['id' => 'cm-amount', 'type' => 'number', 'step' => '0.01', 'min' => '0.01', 'required' => true, 'inputmode' => 'decimal', 'class' => 'text-right']), ['for' => 'cm-amount']) ?>
    <div id="cm-sup" class="hidden flex-col">
      <?= $suppliers
          ? bz_field('Supplier', bz_select('supplier_id', ['' => 'Choose a supplier'] + $suppliers, null, ['id' => 'cm-supplier']), ['for' => 'cm-supplier'])
          : '<p class="text-base text-ink-2">Add the supplier on the Suppliers page first.</p>' ?>
    </div>
    <?= $moveLocField ?>
    <?= bz_field('Note', bz_input('note', ['id' => 'cm-note', 'maxlength' => 255]), ['for' => 'cm-note']) ?>
  </form>
<?= bz_sheet_close(bz_button('Record', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="cash-move-f"'])) ?>
<?php endif; ?>

<?php if ($canManage): ?>
<?= bz_sheet_open('cash-settings', 'Operating settings') ?>
  <form method="post" id="cash-settings-f" class="space-y-5">
    <?= CSRF::field() ?><input type="hidden" name="action" value="save_settings">
    <div>
      <p class="mb-1 flex items-center gap-1 text-sm font-medium text-ink-2">How your days work <?= $modeTip ?></p>
      <?= bz_segmented('operating_mode', ['auto' => 'Automatic', 'daily' => 'Manual', 'continuous' => 'Continuous'], $opMode, 'Operating mode') ?>
    </div>
    <?= bz_field('Variance approval threshold (₦)', bz_input('cash_variance_threshold', ['id' => 'cu-threshold', 'type' => 'number', 'step' => '0.01', 'min' => '0', 'inputmode' => 'decimal', 'value' => Money::input($threshold), 'class' => 'text-right']), ['for' => 'cu-threshold', 'hint' => 'A variance beyond this needs manager approval.']) ?>
    <?= bz_field('Period lock date', bz_input('period_lock_date', ['id' => 'cu-lock', 'type' => 'date', 'value' => $tenant['period_lock_date'] ?? '']), ['for' => 'cu-lock', 'hint' => 'Freezes voids, returns and adjustments on or before this date.']) ?>
  </form>
<?= bz_sheet_close(bz_button('Save settings', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="cash-settings-f"'])) ?>
<?php endif; ?>
