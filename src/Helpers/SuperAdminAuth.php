<?php
/**
 * SuperAdminAuth - authentication for platform super admins.
 *
 * Deliberately a separate auth domain from tenant Auth (NFR-SEC-03):
 *   - distinct session cookie name (IMS_SUPERADMIN_SESSION),
 *   - stores ONLY $_SESSION['super_admin_id'] - never touches $_SESSION['user_id']
 *     or $_SESSION['tenant_id'], so the two contexts can never be confused,
 *   - require() redirects to the super-admin login, not the tenant login.
 *
 * Lockout + bcrypt policy mirrors tenant Auth (NFR-SEC-04). Pages using this must
 * define IMS_NO_TENANT_SESSION before including bootstrap so the tenant session is
 * never started alongside it.
 */
class SuperAdminAuth
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            ]);
            session_name('IMS_SUPERADMIN_SESSION');
            session_start();
        }
        if (isset($_SESSION['last_activity'])) {
            if (time() - $_SESSION['last_activity'] > SESSION_TIMEOUT) {
                self::logout();
                return;
            }
        }
        if (self::check()) {
            $_SESSION['last_activity'] = time();
        }
    }

    public static function check(): bool
    {
        return !empty($_SESSION['super_admin_id']);
    }

    public static function require(): void
    {
        if (!self::check()) {
            redirect('superadmin/login.php');
        }
    }

    public static function attempt(string $username, string $password): bool|string
    {
        $admin = Database::fetchOne('SELECT * FROM super_admins WHERE username = ?', [$username]);
        if (!$admin) return 'Invalid credentials.';

        if ($admin['locked_until'] && strtotime($admin['locked_until']) > time()) {
            $remaining = ceil((strtotime($admin['locked_until']) - time()) / 60);
            return "Account locked. Try again in {$remaining} minute(s).";
        }

        if (!password_verify($password, $admin['password_hash'])) {
            $attempts = $admin['failed_attempts'] + 1;
            if ($attempts >= MAX_LOGIN_ATTEMPTS) {
                $lockUntil = date('Y-m-d H:i:s', time() + LOCKOUT_DURATION);
                Database::query(
                    'UPDATE super_admins SET failed_attempts=?, locked_until=? WHERE id=?',
                    [$attempts, $lockUntil, $admin['id']]
                );
                return 'Too many failed attempts. Account locked for 15 minutes.';
            }
            Database::query(
                'UPDATE super_admins SET failed_attempts=? WHERE id=?',
                [$attempts, $admin['id']]
            );
            return 'Invalid credentials.';
        }

        Database::query(
            'UPDATE super_admins SET failed_attempts=0, locked_until=NULL WHERE id=?',
            [$admin['id']]
        );
        session_regenerate_id(true);
        unset($_SESSION['csrf_token']);
        $_SESSION['super_admin_id'] = $admin['id'];
        $_SESSION['super_admin_username'] = $admin['username'];
        $_SESSION['last_activity']  = time();
        return true;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    }

    public static function id(): ?int
    {
        return self::check() ? (int)$_SESSION['super_admin_id'] : null;
    }

    public static function username(): ?string
    {
        return $_SESSION['super_admin_username'] ?? null;
    }

    /** Append a row to the super-admin audit trail (FR-SA-06). */
    public static function log(string $actionType, ?int $tenantId = null, string $details = ''): void
    {
        Database::query(
            'INSERT INTO super_admin_audit_log (super_admin_id, tenant_id, action_type, details)
             VALUES (?,?,?,?)',
            [self::id(), $tenantId, $actionType, $details]
        );
    }
}
