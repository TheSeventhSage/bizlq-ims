<?php
/** Tenant audit log (FR-AUDIT-01). Enterprise-tier; requires 'audit.view'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise() || !Tier::feature('audit')) { Flash::error('The audit log is an Enterprise feature.'); redirect('index.php'); }
Permission::require('audit.view');

$filters = [
    'category'  => (string)($_GET['category'] ?? ''),
    'kind'      => (string)($_GET['kind'] ?? ''),
    'action'    => (string)($_GET['action'] ?? ''),
    'entity_type' => (string)($_GET['entity'] ?? ''),
    'entity_id' => (int)($_GET['entity_id'] ?? 0) ?: '',
    'actor_id'  => (int)($_GET['actor_id'] ?? 0) ?: '',
    'from'      => Sanitize::date($_GET['from'] ?? '') ?: '',
    'to'        => Sanitize::date($_GET['to'] ?? '') ?: '',
    'q'         => trim((string)($_GET['q'] ?? '')),
];
$result     = AuditModel::all($filters, max(1, (int)($_GET['page'] ?? 1)));
$actions    = AuditModel::actions();
$categories = AuditModel::categories();
$actors     = AuditModel::actors();
$baseUrl    = BASE_URL . '/audit_log.php?' . http_build_query(array_filter($filters, fn($v) => $v !== '' && $v !== 0));
$active     = (bool)array_filter($filters, fn($v) => $v !== '' && $v !== 0);
$inp        = 'px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white';

/** Compact human diff of before→after JSON. */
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
    return $parts ? implode('<span class="text-slate-300"> · </span>', $parts) : '<span class="text-slate-400">-</span>';
}

ob_start(); ?>
<div class="max-w-5xl mx-auto">
  <h1 class="text-lg font-semibold text-slate-900 mb-1">Audit log</h1>
  <p class="text-sm text-slate-500 mb-5">Every privileged action - who, what, when, and what changed.</p>

  <form method="GET" class="flex flex-wrap items-end gap-2 mb-4">
    <div><label class="block text-xs font-medium text-slate-600 mb-1">What</label>
      <select name="category" data-autosubmit class="<?= $inp ?>">
        <option value="">Everything</option>
        <?php foreach ($categories as $k => $label): ?><option value="<?= e($k) ?>" <?= $filters['category'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
      </select></div>
    <div><label class="block text-xs font-medium text-slate-600 mb-1">Kind</label>
      <select name="kind" data-autosubmit class="<?= $inp ?>">
        <option value="">Any</option>
        <?php foreach (['create' => 'Added', 'edit' => 'Changed', 'delete' => 'Deleted or voided', 'denied' => 'Refused'] as $k => $label): ?>
        <option value="<?= $k ?>" <?= $filters['kind'] === $k ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
      </select></div>
    <div><label class="block text-xs font-medium text-slate-600 mb-1">Who</label>
      <select name="actor_id" data-autosubmit class="<?= $inp ?>">
        <option value="">Anyone</option>
        <?php foreach ($actors as $id => $name): ?><option value="<?= (int)$id ?>" <?= (int)$filters['actor_id'] === (int)$id ? 'selected' : '' ?>><?= e($name ?: 'user #' . $id) ?></option><?php endforeach; ?>
      </select></div>
    <div><label class="block text-xs font-medium text-slate-600 mb-1">From</label><input type="date" name="from" value="<?= e($filters['from']) ?>" data-autosubmit class="<?= $inp ?>"></div>
    <div><label class="block text-xs font-medium text-slate-600 mb-1">To</label><input type="date" name="to" value="<?= e($filters['to']) ?>" data-autosubmit class="<?= $inp ?>"></div>
    <div><label class="block text-xs font-medium text-slate-600 mb-1">Exact action</label>
      <select name="action" data-autosubmit class="<?= $inp ?>">
        <option value="">Any</option>
        <?php foreach ($actions as $a): ?><option value="<?= e($a) ?>" <?= $filters['action'] === $a ? 'selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?>
      </select></div>
    <div><label class="block text-xs font-medium text-slate-600 mb-1">Record no.</label><input type="number" name="entity_id" min="1" value="<?= e((string)$filters['entity_id']) ?>" placeholder="e.g. 57" class="<?= $inp ?> w-24"></div>
    <div class="flex-1 min-w-[10rem]"><label class="block text-xs font-medium text-slate-600 mb-1">Search</label><input type="text" name="q" value="<?= e($filters['q']) ?>" placeholder="name, value, note..." class="<?= $inp ?> w-full"></div>
    <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Search</button>
    <?php if ($active): ?><a href="<?= BASE_URL ?>/audit_log.php" class="px-3 py-2 text-sm text-slate-500 hover:underline">Clear</a><?php endif; ?>
  </form>
  <p class="text-xs text-slate-400 mb-3"><?= number_format($result['pagination']['total']) ?> entr<?= $result['pagination']['total'] === 1 ? 'y' : 'ies' ?><?= $active ? ' match' : '' ?>.</p>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">When</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Who</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Action</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Change</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$result['data']): ?>
        <tr><td colspan="4" class="px-4 py-10 text-center text-slate-400">No audit entries yet.</td></tr>
        <?php else: foreach ($result['data'] as $r): ?>
        <tr>
          <td class="px-4 py-3 text-slate-500 whitespace-nowrap"><?= e(date('d M Y H:i', strtotime($r['created_at']))) ?></td>
          <td class="px-4 py-3 text-slate-700"><?= e($r['actor_name'] ?? 'system') ?></td>
          <td class="px-4 py-3"><span class="inline-flex px-2 py-0.5 rounded text-xs font-medium bg-slate-100 text-slate-700 font-mono"><?= e($r['action']) ?></span>
            <?= $r['entity_type'] ? '<span class="text-xs text-slate-400 ml-1">' . e($r['entity_type']) . ($r['entity_id'] ? ' #' . (int)$r['entity_id'] : '') . '</span>' : '' ?></td>
          <td class="px-4 py-3 text-xs text-slate-600"><?= auditDiff($r['before_json'], $r['after_json']) ?></td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
    <?php if ($result['pagination']['totalPages'] > 1): ?>
    <div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($result['pagination'], $baseUrl) ?></div>
    <?php endif; ?>
  </div>
</div>
<?php
renderView('', ['pageTitle' => 'Audit Log', 'content' => ob_get_clean()]);
