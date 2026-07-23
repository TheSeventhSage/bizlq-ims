<?php
/**
 * AuditModel - tenant-side audit log of privileged actions (FR-AUDIT-01/02). Enterprise-tier.
 *
 * Records who did what, when, and the before→after state. Deliberately best-effort and
 * non-blocking: a failure to write an audit row must NEVER break the action being audited, so
 * log() swallows its own errors (they still reach the app log). This complements the existing
 * super-admin audit, which is platform-level; this one is tenant-scoped.
 */
class AuditModel
{
    /**
     * Record a privileged action. $before/$after are arbitrary arrays snapshotted as JSON.
     * Safe to call unconditionally - it no-ops for a non-Enterprise tenant (INV-1) and never throws.
     */
    public static function log(string $action, ?string $entityType = null, ?int $entityId = null,
                               ?array $before = null, ?array $after = null, ?int $tenantId = null): void
    {
        try {
            $tenantId ??= Tenant::id();
            if (class_exists('Tier') && !Tier::feature('audit')) return; // SMB: nothing to audit
            $actorId   = $_SESSION['user_id'] ?? null;
            $actorName = $_SESSION['username'] ?? null;
            $ip        = $_SERVER['REMOTE_ADDR'] ?? null;
            Database::query(
                'INSERT INTO tenant_audit_log
                    (tenant_id, actor_id, actor_name, action, entity_type, entity_id, before_json, after_json, ip)
                 VALUES (?,?,?,?,?,?,?,?,?)',
                [$tenantId, $actorId, $actorName, $action, $entityType, $entityId,
                 $before !== null ? json_encode($before) : null,
                 $after  !== null ? json_encode($after)  : null, $ip]
            );
        } catch (Throwable $e) {
            Logger::error('Audit log write failed for "' . $action . '": ' . $e->getMessage());
        }
    }

    public static function all(array $filters = [], int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $where = ['tenant_id = ?']; $params = [$tenantId];
        if (!empty($filters['action']))      { $where[] = 'action = ?';      $params[] = $filters['action']; }
        if (!empty($filters['entity_type'])) { $where[] = 'entity_type = ?'; $params[] = $filters['entity_type']; }
        if (!empty($filters['actor_id']))    { $where[] = 'actor_id = ?';    $params[] = (int)$filters['actor_id']; }
        $whereStr = 'WHERE ' . implode(' AND ', $where);
        $total = (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log {$whereStr}", $params);
        $pg = paginate($total, $page);
        $rows = Database::fetchAll(
            "SELECT * FROM tenant_audit_log {$whereStr} ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?",
            array_merge($params, [$pg['perPage'], $pg['offset']])
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    /** Distinct action names present, for the filter dropdown. */
    public static function actions(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return array_column(
            Database::fetchAll('SELECT DISTINCT action FROM tenant_audit_log WHERE tenant_id = ? ORDER BY action', [$tenantId]),
            'action'
        );
    }
}
