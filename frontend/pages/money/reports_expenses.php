<?php
$total  = array_sum(array_column($data, 'amount'));
$byCat  = [];
foreach ($data as $r) $byCat[(string)$r['category']] = ($byCat[(string)$r['category']] ?? 0) + (int)$r['amount'];
arsort($byCat);
$topCat = $byCat ? (string)array_key_first($byCat) : '';
?>
<?= bz_page('Expense report', ['subtitle' => date('j M Y', strtotime($from)) . ' to ' . date('j M Y', strtotime($to))]) ?>
<?php require __DIR__ . '/reports_head.php'; ?>

<?php if ($data): ?>
<section class="mb-5 grid grid-cols-2 lg:grid-cols-3 gap-4" aria-label="Summary">
  <?= bz_stat(['title' => 'Total spent', 'value' => money($total), 'note' => 'In these dates']) ?>
  <?= bz_stat(['title' => 'Expenses recorded', 'value' => number_format(count($data)), 'note' => 'Average ' . money((int)round($total / count($data)))]) ?>
  <?= bz_stat(['title' => 'Biggest category', 'value' => e(ExpenseModel::label($topCat)), 'note' => html_entity_decode(money($byCat[$topCat])), 'side' => bz_tip('The category with the highest spending in these dates.')]) ?>
</section>
<?php endif; ?>

<?= bz_card_open(['title' => 'Expenses', 'pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (!$data): ?>
  <?= bz_empty('No expenses in these dates.') ?>
  <?php else: ?>
  <?= bz_table_open(['Date', 'Category', ['Amount', 'right'], 'Description']) ?>
    <?php foreach ($data as $r): ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= date('j M Y', strtotime($r['expense_date'])) ?></td>
      <td class="<?= bz_td_class('', 'title') ?>"><?= e(ExpenseModel::label((string)$r['category'])) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money((int)$r['amount']) ?></td>
      <td class="<?= bz_td_class('muted') ?> text-sm"><?= e($r['description'] ?? '') ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>
