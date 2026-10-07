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

    /** Pick the named fields out of a row, for a compact before/after snapshot. */
    public static function snap(?array $row, array $fields): ?array
    {
        if ($row === null) return null;
        $out = [];
        foreach ($fields as $f) if (array_key_exists($f, $row)) $out[$f] = $row[$f];
        return $out;
    }

    /** Action suffixes that mean each kind of change, for the "what happened" filter. */
    public const KINDS = [
        'create' => ['create', 'dispatch', 'intake', 'move'],
        'edit'   => ['update', 'adjust', 'assign', 'status', 'role_change', 'locations', 'settings_change', 'cycle_count', 'receive', 'record'],
        'delete' => ['delete', 'void', 'cancel', 'token_revoke'],
        'denied' => ['denied'],
    ];

    /** Plain-English names for the category (the part of the action before the dot). */
    public const CATEGORIES = [
        'product' => 'Products', 'category' => 'Categories', 'customer' => 'Customers', 'supplier' => 'Suppliers',
        'expense' => 'Expenses', 'sale' => 'Sales', 'return' => 'Returns', 'stock' => 'Stock', 'transfer' => 'Transfers',
        'purchase' => 'Purchasing', 'payment' => 'Payments', 'tax' => 'Tax', 'location' => 'Locations', 'uom' => 'Units',
        'role' => 'Roles', 'user' => 'Users', 'permission' => 'Denied access', 'cashup' => 'Cash-up', 'operating' => 'Settings',
        'api' => 'API', 'export' => 'Exports', 'reorder' => 'Reorder',
    ];

    /**
     * Filters: category (action prefix), kind (create/edit/delete/denied), action, entity_type, entity_id,
     * actor_id, from and to (dates), q (free text: action, who, or anything in the before/after data).
     */
    public static function all(array $filters = [], int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $where = ['tenant_id = ?']; $params = [$tenantId];
        if (!empty($filters['category'])) { $where[] = 'action LIKE ?'; $params[] = str_replace(['%', '_'], ['\\%', '\\_'], $filters['category']) . '.%'; }
        if (!empty($filters['kind']) && isset(self::KINDS[$filters['kind']])) {
            $ors = [];
            foreach (self::KINDS[$filters['kind']] as $suf) { $ors[] = 'action LIKE ?'; $params[] = '%.' . $suf; }
            $where[] = '(' . implode(' OR ', $ors) . ')';
        }
        if (!empty($filters['action']))      { $where[] = 'action = ?';      $params[] = $filters['action']; }
        if (!empty($filters['entity_type'])) { $where[] = 'entity_type = ?'; $params[] = $filters['entity_type']; }
        if (!empty($filters['entity_id']))   { $where[] = 'entity_id = ?';   $params[] = (int)$filters['entity_id']; }
        if (!empty($filters['actor_id']))    { $where[] = 'actor_id = ?';    $params[] = (int)$filters['actor_id']; }
        if (!empty($filters['from']))        { $where[] = 'created_at >= ?'; $params[] = $filters['from'] . ' 00:00:00'; }
        if (!empty($filters['to']))          { $where[] = 'created_at <= ?'; $params[] = $filters['to'] . ' 23:59:59'; }
        if (!empty($filters['q'])) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $filters['q']) . '%';
            $where[] = '(action LIKE ? OR actor_name LIKE ? OR before_json LIKE ? OR after_json LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }
        $whereStr = 'WHERE ' . implode(' AND ', $where);
        $total = (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log {$whereStr}", $params);
        $pg = paginate($total, $page);
        $rows = Database::fetchAll(
            "SELECT * FROM tenant_audit_log {$whereStr} ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?",
            array_merge($params, [$pg['perPage'], $pg['offset']])
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    /** Categories that actually appear in this tenant's log, as [prefix => label]. */
    public static function categories(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $out = [];
        foreach (Database::fetchAll("SELECT DISTINCT SUBSTRING_INDEX(action, '.', 1) AS c FROM tenant_audit_log WHERE tenant_id = ? ORDER BY c", [$tenantId]) as $r) {
            if ($r['c'] !== '') $out[$r['c']] = self::CATEGORIES[$r['c']] ?? ucfirst($r['c']);
        }
        return $out;
    }

    /** People who appear as actors, as [id => name], for the "who" filter. */
    public static function actors(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return array_column(Database::fetchAll(
            'SELECT actor_id, MAX(actor_name) AS n FROM tenant_audit_log WHERE tenant_id = ? AND actor_id IS NOT NULL GROUP BY actor_id ORDER BY n',
            [$tenantId]
        ), 'n', 'actor_id');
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
