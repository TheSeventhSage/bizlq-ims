<?php
/** Tenant audit log (FR-AUDIT-01). Enterprise-tier; requires 'audit.view'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise() || !Tier::feature('audit')) { Flash::error('The audit log is an Enterprise feature.'); redirect('index.php'); }
Permission::require('audit.view');

$filters = ['action' => $_GET['action'] ?? '', 'entity_type' => $_GET['entity'] ?? ''];
$result  = AuditModel::all($filters, max(1, (int)($_GET['page'] ?? 1)));
$actions = AuditModel::actions();
$baseUrl = BASE_URL . '/audit_log.php?' . http_build_query(array_filter($filters));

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
    return $parts ? implode('<span class="text-slate-300"> · </span>', $parts) : '<span class="text-slate-400">—</span>';
}

ob_start(); ?>
<div class="max-w-5xl mx-auto">
  <h1 class="text-lg font-semibold text-slate-900 mb-1">Audit log</h1>
  <p class="text-sm text-slate-500 mb-5">Every privileged action — who, what, when, and what changed.</p>

  <form method="GET" class="flex flex-wrap gap-2 mb-4">
    <select name="action" onchange="this.form.submit()" class="px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
      <option value="">All actions</option>
      <?php foreach ($actions as $a): ?><option value="<?= e($a) ?>" <?= $filters['action'] === $a ? 'selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?>
    </select>
    <?php if ($filters['action'] || $filters['entity_type']): ?><a href="<?= BASE_URL ?>/audit_log.php" class="px-3 py-2 text-sm text-slate-500 hover:underline">Clear</a><?php endif; ?>
  </form>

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
