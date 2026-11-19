<?php
/**
 * Logger - writes to logs/app.log
 */
class Logger
{
    public static function error(string $msg): void   { self::write('ERROR', $msg); }
    public static function warning(string $msg): void { self::write('WARNING', $msg); }
    public static function info(string $msg): void    { self::write('INFO', $msg); }

    private static function write(string $level, string $msg): void
    {
        // Ensure the log directory exists - without this, file_put_contents silently
        // fails and nothing is ever logged (the original "no logs anywhere" bug).
        if (!is_dir(LOG_PATH)) { @mkdir(LOG_PATH, 0775, true); }

        $ctx  = '';
        if (PHP_SAPI !== 'cli') {
            $uri  = $_SERVER['REQUEST_URI'] ?? '';
            $tid  = $_SESSION['tenant_id'] ?? '-';
            $ctx  = " [tenant:{$tid}] [{$uri}]";
        }
        $line = sprintf("[%s] [%s]%s %s\n", date('Y-m-d H:i:s'), $level, $ctx, $msg);
        @file_put_contents(LOG_PATH . '/app.log', $line, FILE_APPEND | LOCK_EX);
    }
}

/**
 * Auth - session-based authentication.
 */
class Auth
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            // Harden the session cookie: not readable by JS, sent same-site, and only
            // over HTTPS when the request itself is HTTPS (so local http dev still works).
            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            ]);
            session_name('IMS_SESSION');
            session_start();
        }
        // Check idle timeout
        if (isset($_SESSION['last_activity'])) {
            if (time() - $_SESSION['last_activity'] > SESSION_TIMEOUT) {
                self::logout();
                // A fresh session, so the next form token is saved.
                session_id(session_create_id());
                session_start();
                return;
            }
        }
        if (self::check()) {
            $_SESSION['last_activity'] = time();
        }
    }

    public static function check(): bool
    {
        return !empty($_SESSION['user_id']);
    }

    public static function require(): void
    {
        if (!self::check()) {
            header('Location: ' . BASE_URL . '/login.php');
            exit;
        }

        // Gate 1 - email verified and still active (a deactivated user is signed out).
        $user = Database::fetchOne('SELECT email_verified, is_active FROM users WHERE id = ?', [$_SESSION['user_id']]);
        if ($user && (int)$user['is_active'] !== 1) {
            self::logout();
            header('Location: ' . BASE_URL . '/login.php');
            exit;
        }
        if (!$user || (int)$user['email_verified'] !== 1) {
            self::logout();
            header('Location: ' . BASE_URL . '/login.php?error=unverified');
            exit;
        }

        // Gate 1b - the Owner may require two-factor for everyone: until a user has set it up, the only
        // places they can go are the security page and sign-out.
        if (self::mustEnrollTwoFactor() && !in_array(basename($_SERVER['PHP_SELF']), ['security.php', 'logout.php'], true)) {
            Flash::warning('Your business requires two-factor sign-in. Set it up to continue.');
            header('Location: ' . BASE_URL . '/security.php');
            exit;
        }

        // Gate 2 - hard paywall with free trial: every page except the payment flow
        // redirects to upgrade.php unless the tenant has access (Pro OR active trial).
        // Whitelist is matched on basename($_SERVER['PHP_SELF']); the payment-flow files
        // live in subdirs but their basenames are unique, so filename matching is safe.
        $whitelist   = ['upgrade.php', 'initiate.php', 'callback.php', 'logout.php'];
        $currentPage = basename($_SERVER['PHP_SELF']);
        if (!in_array($currentPage, $whitelist, true) && !Plan::hasAccess()) {
            // After expiry records stay readable and exportable; writes are refused.
            $reads = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && $currentPage !== 'index.php';
            if ($reads) {
                define('IMS_READ_ONLY', true);
            } else {
                if (!Permission::can('billing.manage')) Plan::endedForStaff();
                header('Location: ' . BASE_URL . '/upgrade.php');
                exit;
            }
        }

        // Gate 3 - the page and action need an ability (PageGuard::MAP).
        PageGuard::enforce();
    }

    /** True when the business requires two-factor and this user has not set it up yet. */
    public static function mustEnrollTwoFactor(): bool
    {
        if (!self::check() || empty($_SESSION['tenant_id'])) return false;
        $r = Database::fetchOne('SELECT u.totp_enabled, t.require_2fa FROM users u JOIN tenants t ON t.id = u.tenant_id WHERE u.id = ?', [$_SESSION['user_id']]);
        return $r && (int)$r['require_2fa'] === 1 && (int)$r['totp_enabled'] !== 1;
    }

    public static function attempt(string $username, string $password): bool|string
    {
        // Sign in with a username or an email address (FR-RBAC-01/02). Both are unique platform-wide, and
        // an "@" can never appear in a username that registration accepts, so there is no ambiguity.
        $username = trim($username);
        $user = Database::fetchOne(
            str_contains($username, '@') ? 'SELECT * FROM users WHERE email = ?' : 'SELECT * FROM users WHERE username = ?',
            [$username]
        );
        if (!$user) return 'Invalid credentials.';

        // Check lockout
        if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
            $remaining = ceil((strtotime($user['locked_until']) - time()) / 60);
            return "Account locked. Try again in {$remaining} minute(s).";
        }

        if (!password_verify($password, $user['password_hash'])) {
            $attempts = $user['failed_attempts'] + 1;
            if ($attempts >= MAX_LOGIN_ATTEMPTS) {
                $lockUntil = date('Y-m-d H:i:s', time() + LOCKOUT_DURATION);
                Database::query(
                    'UPDATE users SET failed_attempts=?, locked_until=? WHERE id=?',
                    [$attempts, $lockUntil, $user['id']]
                );
                return 'Too many failed attempts. Account locked for 15 minutes.';
            }
            Database::query(
                'UPDATE users SET failed_attempts=? WHERE id=?',
                [$attempts, $user['id']]
            );
            return 'Invalid credentials.';
        }

        // Deactivated accounts (FR-RBAC-07) cannot sign in even with valid credentials.
        if (isset($user['is_active']) && (int)$user['is_active'] === 0) {
            return 'This account has been deactivated. Contact your administrator.';
        }

        // Password correct. With two-factor on, the session is NOT established yet: park the user and
        // ask for a code (login_2fa.php -> completeTwoFactor).
        if ((int)($user['totp_enabled'] ?? 0) === 1) {
            if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
            $_SESSION['pending_2fa'] = ['user_id' => (int)$user['id'], 'at' => time(), 'tries' => 0];
            return '2fa';
        }
        self::finishLogin($user);
        return true;
    }

    /**
     * Where to send a user who has just signed in: the SSO authorize request that was waiting for them (kept in the
     * session by sso/authorize.php, and only ever that one page), otherwise the dashboard.
     */
    public static function afterLoginTarget(): string
    {
        $next = (string)($_SESSION['login_next'] ?? '');
        unset($_SESSION['login_next']);
        return preg_match('#^sso/authorize\.php\?[A-Za-z0-9_%=&.\-:/+~]*$#', $next) ? $next : 'index.php';
    }

    /** Is a user waiting at the second step? */
    public static function pendingTwoFactor(): bool
    {
        $p = $_SESSION['pending_2fa'] ?? null;
        return $p && (time() - $p['at']) <= 300 && $p['tries'] < 5;
    }

    /**
     * Second step: a 6-digit code from the authenticator app, or a single-use recovery code. Five wrong
     * tries or five minutes end the attempt. Returns true when signed in, else an error message.
     */
    public static function completeTwoFactor(string $code): bool|string
    {
        if (!self::pendingTwoFactor()) { unset($_SESSION['pending_2fa']); return 'That sign-in expired. Please start again.'; }
        $user = Database::fetchOne('SELECT * FROM users WHERE id = ?', [$_SESSION['pending_2fa']['user_id']]);
        if (!$user || (int)$user['totp_enabled'] !== 1) { unset($_SESSION['pending_2fa']); return 'That sign-in expired. Please start again.'; }

        $ok = false;
        $secret = Totp::decrypt((string)$user['totp_secret']);
        if ($secret !== null && ($step = Totp::verify($secret, $code, $user['totp_last_step'] !== null ? (int)$user['totp_last_step'] : null)) !== null) {
            Database::query('UPDATE users SET totp_last_step = ? WHERE id = ?', [$step, $user['id']]);
            $ok = true;
        } else {
            $hash = Totp::hashRecovery($code);
            $used = Database::query('UPDATE user_recovery_codes SET used_at = NOW() WHERE user_id = ? AND code_hash = ? AND used_at IS NULL LIMIT 1', [$user['id'], $hash]);
            $ok = $used->rowCount() === 1;
        }
        if (!$ok) {
            $_SESSION['pending_2fa']['tries']++;
            return 'That code was not right. Check the app and try again, or use a recovery code.';
        }
        unset($_SESSION['pending_2fa']);
        self::finishLogin($user);
        return true;
    }

    /** Establish the signed-in session for a verified user (FR-SA-02 bookkeeping included). */
    public static function finishLogin(array $user): void
    {
        // Success - reset counters and stamp last login (FR-SA-02).
        Database::query(
            'UPDATE users SET failed_attempts=0, locked_until=NULL, last_login_at=NOW() WHERE id=?',
            [$user['id']]
        );
        if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
        unset($_SESSION['csrf_token']);   // a fresh form token for the signed-in session
        $_SESSION['user_id']       = $user['id'];
        $_SESSION['username']      = $user['username'];
        $_SESSION['tenant_id']     = (int)$user['tenant_id']; // FR-TEN-04: bind the session to a tenant
        $_SESSION['last_activity'] = time();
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

    public static function user(): ?array
    {
        if (!self::check()) return null;
        return ['id' => $_SESSION['user_id'], 'username' => $_SESSION['username']];
    }
}

/**
 * CSRF - token generation and validation.
 */
class CSRF
{
    public static function token(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function field(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . self::token() . '">';
    }

    public static function verify(): bool
    {
        $token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        return is_string($token) && $token !== '' && !empty($_SESSION['csrf_token']) && hash_equals((string)$_SESSION['csrf_token'], $token);
    }

    public static function require(): void
    {
        if (!self::verify()) {
            http_response_code(403);
            die('Invalid request token.');
        }
    }
}

/**
 * Flash - one-time session messages.
 */
class Flash
{
    public static function set(string $type, string $msg): void
    {
        $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
    }
    public static function success(string $msg): void { self::set('success', $msg); }
    public static function error(string $msg): void   { self::set('error', $msg); }
    public static function warning(string $msg): void { self::set('warning', $msg); }

    public static function get(): ?array
    {
        if (isset($_SESSION['flash'])) {
            $f = $_SESSION['flash'];
            unset($_SESSION['flash']);
            return $f;
        }
        return null;
    }
}

/**
 * Sanitizer - input cleaning.
 */
class Sanitize
{
    public static function string(mixed $v, int $maxLen = 1000): string
    {
        return mb_substr(trim(strip_tags((string)$v)), 0, $maxLen);
    }
    public static function decimal(mixed $v): float
    {
        return round((float)$v, 4);
    }
    /** A naira amount typed by a person (form field, CSV) -> integer kobo. Quantities use decimal(). */
    public static function money(mixed $v): int
    {
        return Money::parse($v);
    }
    public static function int(mixed $v): int
    {
        return (int)$v;
    }
    public static function date(mixed $v): ?string
    {
        if (!is_string($v)) return null;
        $d = DateTime::createFromFormat('Y-m-d', $v);
        if ($d && $d->format('Y-m-d') === (string)$v) {
            return $v;
        }
        return null;
    }
}

/**
 * Redirect helper.
 */
function redirect(string $path): never
{
    header('Location: ' . BASE_URL . '/' . ltrim($path, '/'));
    exit;
}

/**
 * JSON response helper (for AJAX endpoints).
 */
function jsonResponse(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// Old pages' policy; only printable documents may use inline styles.
function csp_send(bool $inlineStyles = false): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-" . csp_nonce() . "'; "
         . "style-src 'self'" . ($inlineStyles ? " 'unsafe-inline'" : '') . "; img-src 'self' data:; font-src 'self'; object-src 'none'; base-uri 'self'");
}

/**
 * The Content-Security-Policy nonce for this request. Put it on every inline <script>:
 * <script nonce="<?= csp_nonce() ?>">. A fresh value per request, generated on first use.
 */
function csp_nonce(): string
{
    // Routed pages must print the nonce the kernel sent in its CSP.
    $ctx = class_exists('CurrentContext') ? CurrentContext::get() : null;
    if ($ctx !== null && $ctx->cspNonce !== '') return $ctx->cspNonce;
    static $nonce = null;
    return $nonce ??= rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
}

/**
 * Format currency. Takes integer KOBO (every amount in the app is kobo, see Money).
 */
function money(int $kobo): string
{
    return ($kobo < 0 ? '-' : '') . CURRENCY_SYMBOL . Money::format(abs($kobo));
}

/**
 * Escape HTML output.
 */
// A stock quantity, up to four decimals, trailing zeros trimmed.
function fmt_qty(float|int|string|null $q, bool $thousands = true): string
{
    $s = number_format((float)$q, 4, '.', $thousands ? ',' : '');
    return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
}

// One CSV line, formula-safe, to an open stream.
function csv_put($out, array $row): void
{
    fwrite($out, \Bizlq\Core\Csv::line($row));
}

function e(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Pagination helper.
 */
function paginate(int $total, int $page, int $perPage = ITEMS_PER_PAGE): array
{
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page       = max(1, min($page, $totalPages));
    $offset     = ($page - 1) * $perPage;
    return compact('total', 'page', 'perPage', 'totalPages', 'offset');
}

// The BIZLQ mark, linked when a site address is set.
function powered_by_bizlq(): string
{
    $mark = 'Powered by <strong>BIZLQ</strong>';
    return '<a href="' . e(bizlq_site_url()) . '" target="_blank" rel="noopener">' . $mark . '</a>';
}

function bizlq_site_url(): string
{
    $url = defined('BIZLQ_SITE_URL') ? (string)BIZLQ_SITE_URL : '';
    return $url !== '' ? $url : BASE_URL . '/landing.php';
}
