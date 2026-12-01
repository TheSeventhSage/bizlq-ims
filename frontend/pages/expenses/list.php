<?php
// Expense list with date and category filters and a record sheet.
$filtered = (bool)array_filter($filters);
$catOpts  = ['' => 'All categories'];
foreach ($categories as $c) $catOpts[$c] = ExpenseModel::label($c);
$dateIn = fn(string $n, string $label) => bz_input($n, ['type' => 'date', 'value' => $filters[$n], 'aria-label' => $label, 'data-autosubmit' => true, 'class' => 'w-[calc(50%-0.375rem)] sm:w-44']);
$filterForm = '<form method="GET" class="flex flex-1 flex-wrap items-center gap-3 min-w-0">' . $dateIn('from', 'From date') . $dateIn('to', 'To date')
    . bz_select('category', $catOpts, $filters['category'], ['aria-label' => 'Category', 'data-autosubmit' => true, 'class' => 'w-full sm:w-52'])
    . ($filtered ? bz_link('Clear', BASE_URL . '/expenses.php') : '') . '</form>';
$record = ($canManage ? bz_button('Categories', ['variant' => 'secondary', 'attrs' => bz_sheet_trigger('exp-cats'), 'class' => 'flex-1 sm:flex-none']) : '')
    . ($canRecord ? bz_button('Record expense', ['icon' => 'plus', 'attrs' => bz_sheet_trigger('exp-add'), 'class' => 'flex-1 sm:flex-none']) : '');
$fid = 'exp-new';
$editExp = null;
?>
<?= bz_page('Expenses', ['subtitle' => 'Money your business spent.']) ?>

<?php if ($summary):
    $rowsKv = [];
    foreach ($summary as $s) $rowsKv[] = [ExpenseModel::label((string)$s['category']), '<span class="tabular-nums">' . (money((int)$s['total'])) . '</span>'];
    $rowsKv[] = ['Total', '<span class="font-semibold tabular-nums">' . (money((int)array_sum(array_column($summary, 'total')))) . '</span>'];
?>
<?= bz_card_open(['title' => 'Summary by category', 'note' => date('j M Y', strtotime($filters['from'])) . ' to ' . date('j M Y', strtotime($filters['to'])), 'class' => 'mb-4 max-w-2xl']) ?>
  <?= bz_kv($rowsKv) ?>
<?= bz_card_close() ?>
<?php endif; ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($filterForm, $record) ?>
  <?php if (empty($expenses)): ?>
  <?= $filtered
      ? bz_empty('No expenses match these filters.', bz_button('Clear filters', ['href' => BASE_URL . '/expenses.php', 'variant' => 'secondary']))
      : bz_empty('No expenses yet.', $canRecord ? bz_button('Record your first expense', ['attrs' => bz_sheet_trigger('exp-add')]) : '') ?>
  <?php else: ?>
  <?= bz_table_open(['Category', 'Date', ['Amount', 'right'], 'Description', 'Receipt', 'Recorded by', '']) ?>
    <?php foreach ($expenses as $exp): ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e(ExpenseModel::label((string)$exp['category'])) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= date('j M Y', strtotime($exp['expense_date'])) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money((int)$exp['amount']) ?><?php if ((int)$exp['input_tax'] > 0): ?><span class="block text-sm font-normal text-ink-3">VAT <?= money((int)$exp['input_tax']) ?><?= $exp['tax_recoverable'] ? ', claimed' : '' ?></span><?php endif; ?></td>
      <td class="<?= bz_td_class('muted') ?>"><?= e(mb_strimwidth($exp['description'] ?? '', 0, 50, '…')) ?></td>
      <td class="<?= bz_td_class() ?>">
        <?php if (!empty($exp['receipt_path'])): ?>
        <a href="<?= BASE_URL ?>/<?= e($exp['receipt_path']) ?>" target="_blank" rel="noopener">
          <img src="<?= BASE_URL ?>/<?= e($exp['receipt_path']) ?>" alt="Receipt" class="w-10 h-10 object-cover rounded-lg border border-line">
        </a>
        <?php else: ?><span class="text-ink-3">-</span><?php endif; ?>
      </td>
      <td class="<?= bz_td_class('muted') ?>"><?= $exp['created_by_username'] ? e($exp['created_by_username']) : '-' ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= $canManage ? bz_menu([
          bz_menu_link('Edit', BASE_URL . '/expenses.php?edit=' . (int)$exp['id']),
          bz_menu_post('Delete', BASE_URL . '/expenses.php', ['action' => 'delete', 'id' => (int)$exp['id']], ['confirm' => 'Delete this expense?', 'danger' => true]),
      ]) : '' ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $baseUrl, 'expenses') ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php if ($canRecord): ?>
<?= bz_sheet_open('exp-add', 'Record expense') ?>
  <form method="POST" enctype="multipart/form-data" id="exp-add-f">
    <?= CSRF::field() ?>
    <input type="hidden" name="action" value="create">
    <?php require __DIR__ . '/fields.php'; ?>
  </form>
<?= bz_sheet_close(bz_button('Save expense', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="exp-add-f"'])) ?>
<?php endif; ?>

<?php if ($canManage): ?>
<?= bz_sheet_open('exp-cats', 'Expense categories') ?>
  <ul class="divide-y divide-line">
    <?php foreach ($allCategories as $c): $cid = (int)$c['id']; $on = (int)$c['is_active'] === 1; ?>
    <li class="py-3">
      <form method="POST" class="flex items-end gap-2">
        <?= CSRF::field() ?><input type="hidden" name="action" value="category_rename"><input type="hidden" name="id" value="<?= $cid ?>">
        <div class="min-w-0 flex-1">
          <label for="cat-<?= $cid ?>" class="sr-only">Category name</label>
          <?= bz_input('name', ['id' => 'cat-' . $cid, 'value' => $c['name'], 'maxlength' => 60, 'required' => true, 'class' => $on ? '' : 'text-ink-3']) ?>
          <p class="mt-1 text-sm text-ink-3"><?= (int)$c['used'] === 1 ? '1 expense' : (int)$c['used'] . ' expenses' ?><?= $on ? '' : ' · hidden' ?></p>
        </div>
        <?= bz_button('Save', ['type' => 'submit', 'variant' => 'secondary']) ?>
      </form>
      <form method="POST" class="mt-2">
        <?= CSRF::field() ?><input type="hidden" name="action" value="<?= $on ? 'category_hide' : 'category_restore' ?>"><input type="hidden" name="id" value="<?= $cid ?>">
        <?= bz_button($on ? 'Hide from the list' : 'Show in the list again', ['type' => 'submit', 'variant' => 'quiet']) ?>
      </form>
    </li>
    <?php endforeach; ?>
  </ul>
  <form method="POST" id="exp-cat-add-f" class="mt-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="category_add">
    <?= bz_field('New category', bz_input('name', ['id' => 'cat-new', 'maxlength' => 60, 'required' => true, 'placeholder' => 'For example, Internet']), ['for' => 'cat-new']) ?>
  </form>
<?= bz_sheet_close(bz_button('Add category', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="exp-cat-add-f"'])) ?>
<?php endif; ?>
