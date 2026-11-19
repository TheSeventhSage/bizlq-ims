<?php
/** Tenant audit log (FR-AUDIT-01). Enterprise-tier; requires 'audit.view'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise() || !Tier::feature('audit')) { Flash::error('The audit log is an Enterprise feature.'); redirect('index.php'); }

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
    return $parts ? implode('<span class="text-ink-3"> · </span>', $parts) : '<span class="text-ink-3">-</span>';
}

ob_start();
require FRONTEND_PATH . '/pages/admin/audit.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Audit Log', 'content' => $content]);
