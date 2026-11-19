<?php
// API tokens: list, create in a sheet, revoke from the row menu.
$scopeOpts = [
    'read'                  => 'Read only',
    'read:products,read:inventory' => 'Read products and stock only',
    'read:sales'            => 'Read sales only',
    'read:purchase-orders'  => 'Read purchase orders only',
    'read,write'            => 'Read & write (reserved)',
];
$add   = bz_button('New token', ['icon' => 'plus', 'attrs' => bz_sheet_trigger('tok-add'), 'class' => 'flex-1 sm:flex-none']);
$count = count($tokens);
$apiUrl = BASE_URL . '/api_tokens.php';
?>
<?= bz_page('API tokens', ['subtitle' => 'Programmatic, read-only access to your data.']) ?>

<?php if ($plaintext): ?>
<div class="mb-4 rounded-2xl border border-line bg-success-bg p-4">
  <p class="text-base font-semibold text-success-fg">Your new token (copy it now - it won't be shown again):</p>
  <code class="mt-2 block rounded-lg border border-line bg-surface px-3.5 py-2.5 font-mono text-base text-ink [overflow-wrap:anywhere]"><?= e($plaintext) ?></code>
</div>
<?php endif; ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar('<p class="flex-1 text-base text-ink-2">' . $count . ($count === 1 ? ' token' : ' tokens') . '</p>', $add) ?>
  <?php if (!$tokens): ?>
  <?= bz_empty('No API tokens yet.', bz_button('New token', ['icon' => 'plus', 'attrs' => bz_sheet_trigger('tok-add')])) ?>
  <?php else: ?>
  <?= bz_table_open(['Name', 'Token', 'Scope', 'Last used', 'Status', '']) ?>
    <?php foreach ($tokens as $t): $live = !$t['revoked_at']; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($t['name']) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?> font-mono">…<?= e($t['last_four']) ?></td>
      <td class="<?= bz_td_class('muted') ?>"><?= e($t['scopes']) ?></td>
      <td class="<?= bz_td_class('muted', 'value') ?> whitespace-nowrap"><?= $t['last_used_at'] ? e(date('j M Y, H:i', strtotime($t['last_used_at']))) : 'never' ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= $live ? bz_badge('Active', 'success') : bz_badge('Revoked', 'danger') ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= $live ? bz_menu([
          bz_menu_post('Revoke', $apiUrl, ['action' => 'revoke', 'id' => (int)$t['id']], ['confirm' => 'Revoke this token? Any integration using it will stop working.', 'danger' => true]),
      ]) : '' ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php
$usage = '<pre class="rounded-lg border border-line bg-surface-2 p-3 text-sm text-ink overflow-x-auto">curl -H "Authorization: Bearer ' . e(ApiTokenModel::PREFIX) . '…" \
     ' . e($apiBase) . '?resource=products</pre>'
    . '<p class="text-sm text-ink-3">Resources: products · inventory · sales · purchase-orders. Rate limit 120 req/min per token.</p>';
?>
<div class="mt-4"><?= bz_disclosure('Using the API', $usage) ?></div>

<?= bz_sheet_open('tok-add', 'New token') ?>
  <form method="POST" id="tok-add-f" class="space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="create">
    <?= bz_field('Name', bz_input('name', ['id' => 'tok_name', 'required' => true, 'maxlength' => 120, 'placeholder' => 'e.g. Reporting integration']), ['for' => 'tok_name']) ?>
    <?= bz_field('Scope', bz_select('scopes', $scopeOpts, 'read', ['id' => 'tok_scope']), ['for' => 'tok_scope']) ?>
  </form>
<?= bz_sheet_close(bz_button('Generate token', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="tok-add-f"'])) ?>
