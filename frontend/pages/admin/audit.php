<?php
// Audit log: search, filters, entries table with before and after changes.
// Compact human diff of before and after JSON.
if (!function_exists('auditDiff')) {
function auditDiff(?string $before, ?string $after): string {
    $b = $before ? json_decode($before, true) : [];
    $a = $after ? json_decode($after, true) : [];
    if (!is_array($b)) $b = []; if (!is_array($a)) $a = [];
    $keys = array_unique(array_merge(array_keys($b), array_keys($a)));
    $parts = [];
    foreach ($keys as $k) {
        $bv = $b[$k] ?? null; $av = $a[$k] ?? null;
        if ($bv === $av) continue;
        $fmt = fn($v) => $v === null ? '∅' : e(is_scalar($v) ? (string)$v : json_encode($v));
        if ($before === null) $parts[] = e($k) . ': ' . $fmt($av);
        elseif ($after === null) $parts[] = e($k) . ': ' . $fmt($bv);
        else $parts[] = e($k) . ': ' . $fmt($bv) . ' → ' . $fmt($av);
    }
    return $parts ? implode('<span class="text-ink-3"> · </span>', $parts) : '<span class="text-ink-3">-</span>';
}
}
$total = (int)$result['pagination']['total'];
$sel   = fn(string $name, array $opts, $val, string $label) => bz_select($name, $opts, $val, ['aria-label' => $label, 'data-autosubmit' => true, 'class' => 'w-full sm:w-44']);

$catOpts = ['' => 'Everything'] + $categories;
$actOpts = ['' => 'Any'];
foreach ($actions as $a) $actOpts[$a] = $a;
$whoOpts = ['' => 'Anyone'];
foreach ($actors as $id => $name) $whoOpts[(int)$id] = $name ?: 'user #' . $id;
$kindOpts = ['' => 'Any', 'create' => 'Added', 'edit' => 'Changed', 'delete' => 'Deleted or voided', 'denied' => 'Refused'];
$dateIn = fn(string $n, string $label) => bz_input($n, ['type' => 'date', 'value' => $filters[$n], 'aria-label' => $label, 'data-autosubmit' => true, 'class' => 'w-[calc(50%-0.375rem)] sm:w-40']);

$more = '<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">'
    . bz_field('Kind', bz_select('kind', $kindOpts, $filters['kind'], ['id' => 'au_kind', 'data-autosubmit' => true]), ['for' => 'au_kind'])
    . bz_field('Who', bz_select('actor_id', $whoOpts, (int)$filters['actor_id'] ?: '', ['id' => 'au_who', 'data-autosubmit' => true]), ['for' => 'au_who'])
    . bz_field('Exact action', bz_select('action', $actOpts, $filters['action'], ['id' => 'au_act', 'data-autosubmit' => true]), ['for' => 'au_act'])
    . bz_field('Record no.', bz_input('entity_id', ['id' => 'au_rec', 'type' => 'number', 'min' => 1, 'value' => (string)$filters['entity_id'], 'placeholder' => 'e.g. 57']), ['for' => 'au_rec'])
    . '</div>';

$filterForm = '<form method="GET" class="flex flex-1 flex-wrap items-center gap-3 min-w-0">'
    . bz_search('au_q', 'Search name, value, note...', ['name' => 'q', 'value' => $filters['q']])
    . $sel('category', $catOpts, $filters['category'], 'What')
    . $dateIn('from', 'From date') . $dateIn('to', 'To date')
    . '<div class="w-full">' . bz_disclosure('More filters', $more) . '</div>'
    . '</form>';
$clear = $active ? bz_button('Clear filters', ['href' => BASE_URL . '/audit_log.php', 'variant' => 'secondary', 'class' => 'flex-1 sm:flex-none']) : '';
?>
<?= bz_page('Audit log', ['subtitle' => 'Who did what, and what changed · ' . number_format($total) . ($total === 1 ? ' entry' : ' entries') . ($active ? ' match' : '')]) ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($filterForm, $clear) ?>
  <?php if (!$result['data']): ?>
  <?= bz_empty($active ? 'No audit entries match these filters.' : 'No audit entries yet.') ?>
  <?php else: ?>
  <?= bz_table_open(['When', 'Who', 'Action', 'Change']) ?>
    <?php foreach ($result['data'] as $r): ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= e(date('j M Y H:i', strtotime($r['created_at']))) ?></td>
      <td class="<?= bz_td_class('', 'value') ?> font-normal text-ink-2"><?= e($r['actor_name'] ?? 'system') ?></td>
      <td class="<?= bz_td_class('', 'title') ?>">
        <?= bz_badge($r['action']) ?>
        <?= $r['entity_type'] ? '<span class="ml-1 text-sm font-normal text-ink-3">' . e($r['entity_type']) . ($r['entity_id'] ? ' #' . (int)$r['entity_id'] : '') . '</span>' : '' ?>
      </td>
      <td class="<?= bz_td_class('muted') ?> text-sm"><?= auditDiff($r['before_json'], $r['after_json']) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($result['pagination'], $baseUrl, 'entries') ?>
  <?php endif; ?>
<?= bz_card_close() ?>
