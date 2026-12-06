<?php
declare(strict_types=1);

namespace Ims\Modules\Platform\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\{Page, Urls};

// Sign in, two-step, sign out, sign up, verify, password reset.
final class AuthPages
{
    use Page;

    private const EXPIRED = 'This page has expired. Refresh it and try again.';

    public function login(Request $req, Context $ctx): Response
    {
        if ($ctx->userId !== null) return $this->home();
        $error = $this->q($req, 'error') === 'unverified' ? 'Your email address has not been verified. Please check your inbox.' : '';
        if ($req->method === 'POST') {
            if (!\CSRF::verify()) $error = self::EXPIRED;
            elseif (!\RateLimiter::check('login:' . \RateLimiter::clientIp(), 10, 300)) $error = 'Too many attempts from your network. Please wait a few minutes and try again.';
            else {
                $result = \Auth::attempt(\Sanitize::string($this->p($req, 'username')), (string)($req->post['password'] ?? ''));
                if ($result === true) return $this->home();
                if ($result === '2fa') return $this->to('login_2fa.php');
                $error = (string)$result;
            }
        }
        return $this->auth('login', 'Sign in', compact('error'));
    }

    public function twoFactor(Request $req, Context $ctx): Response
    {
        if ($ctx->userId !== null) return $this->home();
        if (!\Auth::pendingTwoFactor()) return $this->to('login.php');
        $error = '';
        if ($req->method === 'POST') {
            if (!\RateLimiter::check('login2fa:' . \RateLimiter::clientIp(), 20, 300)) {
                $error = 'Too many attempts from your network. Please wait a few minutes and try again.';
            } else {
                $result = \Auth::completeTwoFactor($this->p($req, 'code'));
                if ($result === true) return $this->home();
                $error = (string)$result;
                if (!\Auth::pendingTwoFactor()) return $this->to('login.php', 'error', $error);
            }
        }
        return $this->auth('login_2fa', 'Two-step sign-in', compact('error'));
    }

    // A GET only asks; the POST signs out.
    public function logout(Request $req, Context $ctx): Response
    {
        $candidate = (string)($req->post['return'] ?? $req->query['return'] ?? '');
        $return = (\Crm::enabled() && \Crm::logoutReturnAllowed($candidate)) ? $candidate : '';
        if ($req->method === 'POST' && \CSRF::verify()) {
            if (\Crm::enabled() && $ctx->userId !== null) {
                try { \SsoModel::revokeUser($ctx->userId); }
                catch (\Throwable $e) { \Logger::error('Could not end SSO sessions at sign-out: ' . $e->getMessage()); }
            }
            \Auth::logout();
            return Response::redirect($return !== '' ? $return : Urls::to('login.php'), 303);
        }
        if ($ctx->userId === null) return $return !== '' ? Response::redirect($return) : $this->to('login.php');
        return $this->auth('logout', 'Sign out', ['return' => $return]);
    }

    public function register(Request $req, Context $ctx): Response
    {
        if ($ctx->userId !== null) return $this->to('index.php');
        $errors = [];
        $old = ['business_name' => '', 'username' => '', 'email' => ''];
        $pending = isset($req->query['pending']);
        $warn = isset($req->query['warn']);
        if ($req->method === 'POST') {
            [$errors, $old, $sent] = $this->signUp($req, $ctx);
            if ($sent !== null) return $this->to('register.php?' . ($sent ? 'pending=1' : 'warn=1'));
        }
        return $this->auth('register', 'Create your account', compact('errors', 'old', 'pending', 'warn'));
    }

    // Returns errors, the typed values, and whether the email went.
    private function signUp(Request $req, Context $ctx): array
    {
        $errors = [];
        if (!\RateLimiter::check('register:' . \RateLimiter::clientIp(), 5, 3600)) $errors[] = 'Too many sign-up attempts from your network. Please try again later.';
        $businessName = \Sanitize::string($this->p($req, 'business_name'), 200);
        $username = \Sanitize::string($this->p($req, 'username'), 100);
        $email = mb_strtolower($this->p($req, 'email'));
        $password = (string)($req->post['password'] ?? '');
        $old = ['business_name' => $businessName, 'username' => $username, 'email' => $email];

        if ($businessName === '') $errors[] = 'Business name is required.';
        if ($username === '') $errors[] = 'Your name is required.';
        if (str_contains($username, '@')) $errors[] = 'Your username cannot contain an @ sign (you can sign in with your email address instead).';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid email address is required.';
        if (strlen($password) < 8) $errors[] = 'Password must be at least 8 characters.';
        if ($password !== (string)($req->post['confirm_password'] ?? '')) $errors[] = 'Passwords do not match.';
        if (!$errors && \Database::fetchValue('SELECT COUNT(*) FROM users WHERE email = ?', [$email])) $errors[] = 'That email address is already registered.';
        // Usernames sign people in, so they are unique everywhere.
        if (!$errors && \Database::fetchValue('SELECT COUNT(*) FROM users WHERE username = ?', [$username])) $errors[] = 'That username is already taken. Please choose a different one.';
        if ($errors) return [$errors, $old, null];

        $token = bin2hex(random_bytes(32));
        $trialEnds = $ctx->now()->modify('+' . TRIAL_DAYS . ' days')->format('Y-m-d H:i:s');
        \Database::beginTransaction();
        try {
            \Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, trial_ends_at) VALUES (?, ?, 'free', 'none', ?)", [$businessName, $email, $trialEnds]);
            $tenantId = (int)\Database::lastInsertId();
            \Ims\Modules\Locations\LocationService::ensureMain($tenantId);
            \Database::query('INSERT INTO users (tenant_id, username, email, email_verified, password_hash, role_id) VALUES (?, ?, ?, 0, ?, ?)',
                [$tenantId, $username, $email, password_hash($password, PASSWORD_BCRYPT), \RoleModel::ensureSystemRoles($tenantId)['Owner']]);
            $userId = (int)\Database::lastInsertId();
            \Database::query('INSERT INTO email_verifications (tenant_id, user_id, token, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))', [$tenantId, $userId, $token]);
            \Database::commit();
        } catch (\Throwable $e) {
            \Database::rollback();
            \Logger::error('Registration failed: ' . $e->getMessage());
            // Two sign-ups racing past the checks above.
            $dup = $e instanceof \PDOException && (int)($e->errorInfo[1] ?? 0) === 1062;
            $errors[] = !$dup ? 'Something went wrong creating your account. Please try again.'
                : (str_contains($e->getMessage(), 'uq_username') ? 'That username is already taken. Please choose a different one.' : 'That email address is already registered.');
            return [$errors, $old, null];
        }
        return [[], $old, \Mailer::sendVerification($email, $username, BASE_URL . '/verify_email.php?token=' . $token)];
    }

    // The emailed link verifies, then signs the owner in.
    public function verifyEmail(Request $req, Context $ctx): Response
    {
        $token = $this->q($req, 'token');
        $row = $token !== '' ? \Database::fetchOne(
            'SELECT ev.id, ev.user_id FROM email_verifications ev WHERE ev.token = ? AND ev.used_at IS NULL AND ev.expires_at > NOW() LIMIT 1', [$token]) : null;
        if (!$row) return $this->auth('verify_email', 'Verification failed', [], 400);
        \Database::beginTransaction();
        try {
            \Database::query('UPDATE users SET email_verified = 1 WHERE id = ?', [$row['user_id']]);
            \Database::query('UPDATE email_verifications SET used_at = NOW() WHERE id = ?', [$row['id']]);
            \Database::commit();
        } catch (\Throwable $e) {
            \Database::rollback();
            \Logger::error('Email verification commit failed: ' . $e->getMessage());
        }
        \Auth::finishLogin(\Database::fetchOne('SELECT id, username, tenant_id FROM users WHERE id = ?', [$row['user_id']]));
        $days = \Plan::trialDaysLeft();
        return $this->to('index.php', 'success', 'Email verified! Your free trial has started' . ($days !== null ? " - {$days} day(s) remaining." : '.'));
    }

    // The same answer whether or not the email exists.
    public function forgotPassword(Request $req, Context $ctx): Response
    {
        if ($ctx->userId !== null) return $this->to('index.php');
        $done = false; $error = '';
        if ($req->method === 'POST') {
            if (!\CSRF::verify()) $error = self::EXPIRED;
            elseif (!\RateLimiter::check('pwreset:' . \RateLimiter::clientIp(), 5, 600)) $error = 'Too many requests. Please wait a few minutes and try again.';
            else {
                $email = \Sanitize::string($this->p($req, 'email'), 200);
                $user = $email !== '' ? \Database::fetchOne('SELECT id, tenant_id, username, email, is_active FROM users WHERE email = ?', [$email]) : null;
                if ($user && (int)$user['is_active'] === 1) {
                    $raw = bin2hex(random_bytes(32));
                    \Database::query('DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL', [$user['id']]);
                    \Database::query('INSERT INTO password_resets (tenant_id, user_id, token_hash, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))',
                        [$user['tenant_id'], $user['id'], hash('sha256', $raw)]);
                    \Mailer::sendPasswordReset($user['email'], $user['username'], BASE_URL . '/reset_password.php?token=' . $raw);
                }
                $done = true;
            }
        }
        return $this->auth('forgot_password', 'Reset password', compact('done', 'error'));
    }

    public function resetPassword(Request $req, Context $ctx): Response
    {
        if ($ctx->userId !== null) return $this->to('index.php');
        $raw = (string)($req->query['token'] ?? $req->post['token'] ?? '');
        $reset = $raw === '' ? null : \Database::fetchOne('SELECT * FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1', [hash('sha256', $raw)]);
        $error = '';
        if ($req->method === 'POST' && $reset) {
            $pw = (string)($req->post['password'] ?? '');
            if (!\CSRF::verify()) $error = self::EXPIRED;
            elseif (strlen($pw) < 8) $error = 'Password must be at least 8 characters.';
            elseif ($pw !== (string)($req->post['password_confirm'] ?? '')) $error = 'Passwords do not match.';
            else {
                \Database::query('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?', [password_hash($pw, PASSWORD_BCRYPT), $reset['user_id']]);
                \Database::query('UPDATE password_resets SET used_at = NOW() WHERE id = ?', [$reset['id']]);
                return $this->to('login.php', 'success', 'Your password has been reset. Please sign in.');
            }
        }
        return $this->auth('reset_password', 'Set a new password', compact('raw', 'reset', 'error'));
    }

    private function home(): Response
    {
        return $this->to(\Auth::afterLoginTarget());
    }

    // An auth screen inside the small centred layout.
    private function auth(string $view, string $title, array $vars, int $status = 200): Response
    {
        require_once dirname(__DIR__, 3) . '/Views/view_helper.php';
        $html = (static function (string $__view, string $authTitle, array $__vars): string {
            extract($__vars);
            ob_start();
            require FRONTEND_PATH . '/pages/auth/' . $__view . '.php';
            $content = (string)ob_get_clean();
            ob_start();
            require FRONTEND_PATH . '/layouts/auth.php';
            return (string)ob_get_clean();
        })($view, $title, $vars);
        return Response::html($html, $status);
    }
}
