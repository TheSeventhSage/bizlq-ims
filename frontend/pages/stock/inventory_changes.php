<?php
// One product's stock changes, with type and date filters.
$inventoryUrl = BASE_URL . '/inventory.php';
$typeNames = [];
foreach (['sale', 'purchase', 'adjustment', 'opening', 'closing', 'return', 'void', 'transfer'] as $t) $typeNames[$t] = InventoryModel::typeLabel($t);
$filtered = $filters['type'] !== '' || $filters['from'] !== '' || $filters['to'] !== '';
$net      = (float)$summary['net'];
$netTx    = ($net > 0 ? '+' : ($net < 0 ? '−' : '')) . fmt_qty(abs($net));
$dateIn   = fn(string $n, string $label) => bz_input($n, ['type' => 'date', 'value' => $filters[$n], 'aria-label' => $label, 'data-autosubmit' => true, 'class' => 'w-[calc(50%-0.375rem)] sm:w-44']);

$filterForm = '<form method="GET" action="' . e($inventoryUrl) . '" class="flex flex-1 flex-wrap items-center gap-3 min-w-0">'
    . '<input type="hidden" name="movements" value="' . (int)$productId . '">'
    . bz_select('type', ['' => 'All types'] + $typeNames, $filters['type'], ['aria-label' => 'Type', 'data-autosubmit' => true, 'class' => 'w-full sm:w-44'])
    . $dateIn('from', 'From date') . $dateIn('to', 'To date')
    . ($filtered ? bz_link('Clear', $inventoryUrl . '?movements=' . (int)$productId) : '') . '</form>';
?>
<?= bz_page('Stock changes', ['subtitle' => $product['name'], 'back' => [$inventoryUrl, 'Back to stock']]) ?>

<section class="mb-4 grid grid-cols-2 lg:grid-cols-3 gap-4" aria-label="Summary">
  <?= bz_stat(['title' => 'Total in', 'value' => '+' . fmt_qty((float)$summary['total_in'])]) ?>
  <?= bz_stat(['title' => 'Total out', 'value' => fmt_qty((float)$summary['total_out'])]) ?>
  <div class="col-span-2 lg:col-span-1 flex flex-col">
    <?= bz_stat(['title' => 'Net change', 'value' => $netTx, 'note' => 'Total in ' . fmt_qty((float)$summary['total_in']) . ' − Total out ' . fmt_qty(abs((float)$summary['total_out'])) . ' = Net change ' . $netTx, 'side' => bz_tip('Stock in minus stock out, for the dates and type you picked.')]) ?>
  </div>
</section>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($filterForm) ?>
  <?php if (empty($moves)): ?>
  <?= bz_empty('No stock changes found.', $filtered ? bz_button('Clear filters', ['href' => $inventoryUrl . '?movements=' . (int)$productId, 'variant' => 'secondary']) : '') ?>
  <?php else: ?>
  <?= bz_table_open(['Type', 'Date and time', ['Quantity', 'right'], 'Notes']) ?>
    <?php foreach ($moves as $m): $parsed = parseMovementNotes($m['notes'] ?? ''); $q = (float)$m['quantity']; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e(InventoryModel::typeLabel((string)$m['movement_type'])) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= date('j M Y, g:i a', strtotime($m['created_at'])) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold <?= $q >= 0 ? 'text-success-fg' : 'text-danger-fg' ?>"><?= ($q >= 0 ? '+' : '') . fmt_qty($m['quantity']) ?></td>
      <td class="<?= bz_td_class('muted') ?> text-sm">
        <?php if ($parsed['reason']): ?><?= bz_badge((string)$parsed['reason'], 'warning') ?> <?php endif; ?>
        <?= e($parsed['text']) ?>
      </td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $baseUrl, 'changes') ?>
  <?php endif; ?>
<?= bz_card_close() ?>
