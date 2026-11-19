<?php
// Step 1 of a return: choose the sale the goods came from.
/** @var array $recent */
$rows = $recent['data'];
?>
<?= bz_page('New return', ['subtitle' => 'Choose the sale the goods came from. Sales from closed days are fine; the return posts to today.', 'back' => [BASE_URL . '/returns.php', 'Back to Returns']]) ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (!$rows): ?>
  <?= bz_empty('No completed sales to return against.') ?>
  <?php else: ?>
  <?= bz_table_open(['Sale', 'Date', ['Total', 'right'], '']) ?>
    <?php foreach ($rows as $s): $href = BASE_URL . '/returns.php?action=new&sale_id=' . (int)$s['id']; ?>
    <tr class="<?= bz_tr_class() ?>" data-href="<?= e($href) ?>">
      <td class="<?= bz_td_class('', 'title') ?>">#<?= (int)$s['id'] ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= date('j M Y', strtotime($s['sale_date'])) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= money($s['gross_total'] ?: $s['revenue']) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= bz_button('Return items', ['href' => $href, 'variant' => 'secondary']) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($recent['pagination'], BASE_URL . '/returns.php?action=new', 'sales') ?>
  <?php endif; ?>
<?= bz_card_close() ?>
