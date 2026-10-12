<?php
use Bizlq\Core\Time;

/**
 * SsoModel - the IMS as identity provider for the CRM (docs/CRM-INTEGRATION-PLAN.md Sec. 3).
 *
 * Authorization-code flow: the browser gets a 60-second single-use code (stored only as sha256), the CRM exchanges it
 * over a signed call for the identity and a session id (`sid`, 256-bit, stored only as sha256). The CRM asks about
 * the sid every two minutes, so a sign-out, a deactivated user, a changed role or an expired plan is honoured
 * within about two minutes. Events are not a security mechanism; revalidation is.
 *
 * Nothing here reads the browser session: it is called from the internal API (no session) and from authorize.php.
 */
class SsoModel
{
    public const CODE_TTL_SECONDS = 60;
    public const SESSION_MAX_AGE  = 43200;   // 12 hours, then the CRM must sign in again
    public const PERMISSIONS      = ['crm.view', 'crm.manage', 'crm.export'];

    // ── codes ─────────────────────────────────────────────────────────────────

    /** Issue a code for a signed-in user. Only its hash is stored. */
    public static function issueCode(string $client, int $userId, int $tenantId, string $redirectUri): string
    {
        $code = bin2hex(random_bytes(32));
        Database::query(
            'INSERT INTO sso_codes (code_hash, client, user_id, tenant_id, redirect_uri, expires_at) VALUES (?,?,?,?,?, NOW() + INTERVAL ? SECOND)',
            [hash('sha256', $code), $client, $userId, $tenantId, $redirectUri, self::CODE_TTL_SECONDS]
        );
        return $code;
    }

    /**
     * Redeem a code, atomically and once. Returns the identity payload (with a fresh sid), or null for any code that
     * is unknown, already used, expired or issued to another client. The single UPDATE is the race guard: of two
     * concurrent exchanges only one sees a row change.
     */
    public static function exchange(string $code, string $client): ?array
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $code)) return null;
        $hash = hash('sha256', $code);
        $used = Database::query(
            'UPDATE sso_codes SET used_at = NOW() WHERE code_hash = ? AND client = ? AND used_at IS NULL AND expires_at > NOW()',
            [$hash, $client]
        );
        if ($used->rowCount() !== 1) return null;
        $c = Database::fetchOne('SELECT user_id, tenant_id FROM sso_codes WHERE code_hash = ?', [$hash]);
        if (!$c) return null;

        $sid = bin2hex(random_bytes(32));
        Database::query(
            'INSERT INTO sso_sessions (sid_hash, client, user_id, tenant_id, created_at, last_seen_at) VALUES (?,?,?,?,NOW(),NOW())',
            [hash('sha256', $sid), $client, (int)$c['user_id'], (int)$c['tenant_id']]
        );
        $identity = self::identity((int)$c['user_id'], (int)$c['tenant_id'], $sid);
        if ($identity === null) {   // the user was deactivated between authorize and exchange
            self::revokeSid($sid);
            return null;
        }
        return $identity;
    }

    // ── sessions ──────────────────────────────────────────────────────────────

    /**
     * Revalidate a session id. Returns the identity payload when it is still good, else
     * ['valid' => false, 'reason' => signed_out|inactive|expired|unknown].
     */
    public static function validate(string $sid, string $client): array
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $sid)) return ['valid' => false, 'reason' => 'unknown'];
        $s = Database::fetchOne('SELECT * FROM sso_sessions WHERE sid_hash = ? AND client = ?', [hash('sha256', $sid), $client]);
        if (!$s) return ['valid' => false, 'reason' => 'unknown'];
        if ($s['revoked_at'] !== null) return ['valid' => false, 'reason' => 'signed_out'];
        if (time() - strtotime($s['created_at']) > self::SESSION_MAX_AGE) return ['valid' => false, 'reason' => 'expired'];

        $identity = self::identity((int)$s['user_id'], (int)$s['tenant_id'], $sid);
        if ($identity === null) return ['valid' => false, 'reason' => 'inactive'];
        Database::query('UPDATE sso_sessions SET last_seen_at = NOW() WHERE sid_hash = ?', [$s['sid_hash']]);
        return $identity;
    }

    /** End every CRM session of a user (they signed out of the IMS). Returns how many were ended. */
    public static function revokeUser(int $userId): int
    {
        return Database::query('UPDATE sso_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL', [$userId])->rowCount();
    }

    public static function revokeSid(string $sid): void
    {
        Database::query('UPDATE sso_sessions SET revoked_at = NOW() WHERE sid_hash = ? AND revoked_at IS NULL', [hash('sha256', $sid)]);
    }

    // ── identity ──────────────────────────────────────────────────────────────

    /**
     * The identity payload (contracts/v1/identity.json), or null when the user is gone or inactive, or the business
     * is not switched on. Everything is read fresh: role and plan changes show at the next revalidation.
     */
    public static function identity(int $userId, int $tenantId, string $sid): ?array
    {
        $u = Database::fetchOne('SELECT * FROM users WHERE id = ? AND tenant_id = ?', [$userId, $tenantId]);
        $t = Database::fetchOne('SELECT * FROM tenants WHERE id = ?', [$tenantId]);
        if (!$u || !$t || (int)$u['is_active'] !== 1 || (int)$t['crm_enabled'] !== 1) return null;
        [$role, $perms] = self::roleAndPermissions($u);
        return [
            'ok' => true, 'sid' => $sid,
            'user' => ['id' => (int)$u['id'], 'name' => (string)$u['username'], 'username' => (string)$u['username'],
                       'email' => ($u['email'] ?? '') !== '' ? $u['email'] : null, 'active' => true],
            'tenant' => ['id' => (int)$t['id'], 'name' => (string)$t['business_name'], 'tier' => (string)$t['tier'], 'plan' => (string)$t['plan'],
                         'plan_expires_at' => Time::toIso($t['plan_expires_at']), 'access' => Plan::accessOf($t)],
            'role' => ['name' => $role],
            'permissions' => $perms,
        ];
    }

    /**
     * Role name and the CRM permission keys of a user. The original single admin (role tenant_admin, no role row) is
     * the Owner and holds both keys; everyone else holds what their role grants.
     *
     * @return array{0:string, 1:string[]}
     */
    public static function roleAndPermissions(array $u): array
    {
        if (($u['role'] ?? '') === 'tenant_admin') return ['Owner', self::PERMISSIONS];
        if (!empty($u['role_id'])) {
            $r = Database::fetchOne('SELECT name, is_system FROM roles WHERE id = ? AND tenant_id = ?', [(int)$u['role_id'], (int)$u['tenant_id']]);
            if ($r) {
                if ((int)$r['is_system'] === 1 && $r['name'] === 'Owner') return ['Owner', self::PERMISSIONS];
                $keys = array_column(Database::fetchAll(
                    'SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                      WHERE rp.role_id = ? AND rp.tenant_id = ? AND p.`key` IN (\'crm.view\', \'crm.manage\') ORDER BY p.`key`',
                    [(int)$u['role_id'], (int)$u['tenant_id']]
                ), 'key');
                return [(string)$r['name'], $keys];
            }
        }
        return ['Member', []];
    }

    /** May this user open the CRM at all? (crm.view or crm.manage) */
    public static function mayUseCrm(array $u): bool
    {
        return self::roleAndPermissions($u)[1] !== [];
    }

    // ── housekeeping ──────────────────────────────────────────────────────────

    /** Drop expired codes and long-dead sessions. Called by the job runner. */
    public static function purge(): int
    {
        $n  = Database::query('DELETE FROM sso_codes WHERE expires_at < (NOW() - INTERVAL 1 DAY)')->rowCount();
        $n += Database::query('DELETE FROM sso_sessions WHERE created_at < (NOW() - INTERVAL 2 DAY)')->rowCount();
        return $n;
    }
}
