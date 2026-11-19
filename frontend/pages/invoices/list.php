<?php
// Invoice list with All, Open and Paid tabs.
/** @var array $result */
/** @var array $filters */
/** @var float|int $outTotal */
/** @var string $baseUrl */
$rows = $result['data'];
$tone = ['unpaid' => 'warning', 'partial' => 'info', 'paid' => 'success'];
$tabCurrent = $filters['open'] ? 'open' : ($filters['status'] === 'paid' ? 'paid' : (!$filters['status'] ? 'all' : ''));
$tabs = [
    'all'  => ['All', BASE_URL . '/invoices.php'],
    'open' => ['Open', BASE_URL . '/invoices.php?open=1'],
    'paid' => ['Paid', BASE_URL . '/invoices.php?status=paid'],
];
$actions = bz_button('Aged report', ['href' => BASE_URL . '/invoices.php?action=aged', 'variant' => 'secondary', 'class' => 'flex-1 sm:flex-none'])
         . bz_button('Customers', ['href' => BASE_URL . '/customers.php', 'variant' => 'secondary', 'class' => 'flex-1 sm:flex-none']);
?>
<?= bz_page('Invoices', ['subtitle' => 'Total outstanding: ' . html_entity_decode(money($outTotal)), 'actions' => $actions]) ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_tabs($tabs, $tabCurrent) ?>
  <?php if (!$rows): ?>
  <?= bz_empty('No invoices found.') ?>
  <?php else: ?>
  <?= bz_table_open(['Invoice', 'Customer', 'Date', ['Total', 'right'], ['Outstanding', 'right'], 'Status']) ?>
    <?php foreach ($rows as $i): $href = BASE_URL . '/invoices.php?action=view&id=' . (int)$i['id']; $owing = (float)$i['outstanding'] > 0; ?>
    <tr class="<?= bz_tr_class() ?><?= $i['status'] === 'void' ? ' opacity-60' : '' ?>" data-href="<?= e($href) ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><a href="<?= e($href) ?>" class="text-primary-strong hover:underline"><?= e($i['invoice_number']) ?></a></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($i['customer_name']) ?></td>
      <td class="<?= bz_td_class('muted') ?> whitespace-nowrap"><?= date('j M Y', strtotime($i['invoice_date'])) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= money($i['total']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold <?= $owing ? 'text-danger-fg' : 'text-ink-3' ?>"><?= money($i['outstanding']) ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge(ucfirst((string)$i['status']), $tone[$i['status']] ?? 'neutral') ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($result['pagination'], $baseUrl, 'invoices') ?>
  <?php endif; ?>
<?= bz_card_close() ?>
