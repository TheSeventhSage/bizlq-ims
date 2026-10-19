<?php
/**
 * ApiTokenModel - tenant-scoped API tokens (FR-API-01 / NFR-SEC-10). Enterprise-tier.
 *
 * Tokens are hashed at rest (SHA-256); the plaintext is shown exactly once, at creation. Each token
 * carries scopes ('read' or 'read,write') and is revocable. resolve() authenticates an inbound
 * Bearer token in constant-ish time and returns the tenant + scopes.
 */
class ApiTokenModel
{
    public const PREFIX = 'bizlq_';

    public static function all(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            'SELECT id, name, last_four, scopes, last_used_at, revoked_at, created_at
               FROM api_tokens WHERE tenant_id = ? ORDER BY id DESC',
            [$tenantId]
        );
    }

    /**
     * Create a token. Returns [plaintext, id]. The plaintext is the ONLY time the caller sees it -
     * only its hash and last 4 chars are stored.
     */
    public static function create(string $name, string $scopes = 'read', ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $name  = trim($name) !== '' ? trim($name) : 'API token';
        // 'read' is every resource; 'read:products,read:sales' limits a token to those (F-046).
        $list = array_values(array_unique(array_filter(array_map('trim', explode(',', $scopes)), fn($x) => preg_match('/^(read|write|read:(products|inventory|sales|purchase-orders))$/', $x))));
        $scopes = $list ? implode(',', $list) : 'read';
        $secret = self::PREFIX . bin2hex(random_bytes(24));
        $hash   = hash('sha256', $secret);
        Database::query(
            'INSERT INTO api_tokens (tenant_id, name, token_hash, last_four, scopes, created_by)
             VALUES (?,?,?,?,?,?)',
            [$tenantId, $name, $hash, substr($secret, -4), $scopes, $_SESSION['user_id'] ?? null]
        );
        $id = (int)Database::lastInsertId();
        if (class_exists('AuditModel')) AuditModel::log('api.token_create', 'api_token', $id, null, ['name' => $name, 'scopes' => $scopes], $tenantId);
        return [$secret, $id];
    }

    public static function revoke(int $id, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $tok = Database::fetchOne('SELECT * FROM api_tokens WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        if (!$tok) return [false, 'Token not found.'];
        if ($tok['revoked_at']) return [false, 'Already revoked.'];
        Database::query('UPDATE api_tokens SET revoked_at = NOW() WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        if (class_exists('AuditModel')) AuditModel::log('api.token_revoke', 'api_token', $id, ['name' => $tok['name']], null, $tenantId);
        return [true, ''];
    }

    /**
     * Authenticate a plaintext bearer token. Returns the token row (with tenant_id, scopes) or null.
     * Updates last_used_at on success. Does NOT set a session - the API is stateless.
     */
    public static function resolve(string $plaintext): ?array
    {
        $plaintext = trim($plaintext);
        if ($plaintext === '' || !str_starts_with($plaintext, self::PREFIX)) return null;
        $row = Database::fetchOne(
            'SELECT * FROM api_tokens WHERE token_hash = ? AND revoked_at IS NULL',
            [hash('sha256', $plaintext)]
        );
        if (!$row) return null;
        Database::query('UPDATE api_tokens SET last_used_at = NOW() WHERE id = ?', [$row['id']]);
        return $row;
    }

    public static function hasScope(array $token, string $scope): bool
    {
        $have = array_map('trim', explode(',', (string)$token['scopes']));
        // A plain read scope covers every resource.
        return in_array($scope, $have, true) || (str_starts_with($scope, 'read:') && in_array('read', $have, true));
    }
}
