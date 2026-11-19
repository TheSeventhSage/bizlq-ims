<?php
// Returns list; each row opens its return.
/** @var array $result */
$rows = $result['data'];
$refundBadge = fn(string $m): string => bz_badge($m === 'credit_note' ? 'Credit note' : 'Cash', $m === 'credit_note' ? 'info' : 'success');
$newBtn = bz_button('New return', ['href' => BASE_URL . '/returns.php?action=new', 'icon' => 'plus', 'class' => 'flex-1 sm:flex-none']);
?>
<?= bz_page('Returns', ['subtitle' => 'Goods coming back, restocked, with revenue reversed.', 'actions' => $newBtn]) ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (!$rows): ?>
  <?= bz_empty('No returns recorded.', bz_button('Record a return', ['href' => BASE_URL . '/returns.php?action=new', 'variant' => 'secondary'])) ?>
  <?php else: ?>
  <?= bz_table_open(['Return', 'Date', 'Sale', 'Customer', 'Refund', ['Amount', 'right']]) ?>
    <?php foreach ($rows as $r): $href = BASE_URL . '/returns.php?action=view&id=' . (int)$r['id']; ?>
    <tr class="<?= bz_tr_class() ?>" data-href="<?= e($href) ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><a href="<?= e($href) ?>" class="text-primary-strong hover:underline">#<?= (int)$r['id'] ?></a></td>
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= date('j M Y', strtotime($r['return_date'])) ?></td>
      <td class="<?= bz_td_class('muted') ?>"><a href="<?= BASE_URL ?>/sales.php?action=view&amp;id=<?= (int)$r['sale_id'] ?>" class="hover:underline">#<?= (int)$r['sale_id'] ?></a></td>
      <td class="<?= bz_td_class('muted') ?>"><?= e($r['customer_name'] ?? '-') ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= $refundBadge((string)$r['refund_method']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-danger-fg"><?= money($r['refund_gross']) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($result['pagination'], BASE_URL . '/returns.php', 'returns') ?>
  <?php endif; ?>
<?= bz_card_close() ?>
