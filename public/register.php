<?php
require_once __DIR__ . '/../src/bootstrap.php';

if (Auth::check()) {
    redirect('index.php');
}

$errors = [];
$old    = ['business_name' => '', 'username' => '', 'email' => ''];
$pending = isset($_GET['pending']);
$warn    = isset($_GET['warn']); // account created but verification email failed

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();

    if (!RateLimiter::check('register:' . RateLimiter::clientIp(), 5, 3600)) {
        $errors[] = 'Too many sign-up attempts from your network. Please try again later.';
    }

    $businessName = Sanitize::string($_POST['business_name'] ?? '', 200);
    $username     = Sanitize::string($_POST['username'] ?? '', 100);
    $email        = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $password     = (string)($_POST['password'] ?? '');
    $confirm      = (string)($_POST['confirm_password'] ?? '');
    $old = ['business_name' => $businessName, 'username' => $username, 'email' => $email];

    if ($businessName === '') $errors[] = 'Business name is required.';
    if ($username === '')     $errors[] = 'Your name is required.';
    if (str_contains($username, '@')) $errors[] = 'Your username cannot contain an @ sign (you can sign in with your email address instead).';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid email address is required.';
    if (strlen($password) < 8) $errors[] = 'Password must be at least 8 characters.';
    if ($password !== $confirm) $errors[] = 'Passwords do not match.';

    if (!$errors && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $exists = Database::fetchValue('SELECT COUNT(*) FROM users WHERE email = ?', [$email]);
        if ($exists) $errors[] = 'That email address is already registered.';
    }

    // username is the login identifier (uq_username), so it must be unique across
    // ALL tenants, not just within one - check it explicitly rather than surfacing
    // the raw duplicate-key error from the insert below.
    if (!$errors && $username !== '') {
        $exists = Database::fetchValue('SELECT COUNT(*) FROM users WHERE username = ?', [$username]);
        if ($exists) $errors[] = 'That username is already taken. Please choose a different one.';
    }

    if (!$errors) {
        $token     = bin2hex(random_bytes(32));
        $trialEnds = date('Y-m-d H:i:s', strtotime('+' . TRIAL_DAYS . ' days'));
        $userId = $tenantId = null;

        Database::beginTransaction();
        try {
            // 1. Tenant (free plan, trial window opens now)
            Database::query(
                "INSERT INTO tenants (business_name, email, plan, plan_source, trial_ends_at)
                 VALUES (?,?, 'free', 'none', ?)",
                [$businessName, $email, $trialEnds]
            );
            $tenantId = (int)Database::lastInsertId();
            \Ims\Modules\Locations\LocationService::ensureMain($tenantId);   // every business has a Main location

            // 2. Tenant-admin user (unverified)
            Database::query(
                "INSERT INTO users (tenant_id, username, email, email_verified, password_hash, role_id)
                 VALUES (?,?,?,0,?,?)",
                [$tenantId, $username, $email, password_hash($password, PASSWORD_BCRYPT), RoleModel::ensureSystemRoles($tenantId)['Owner']]
            );
            $userId = (int)Database::lastInsertId();

            // 3-4. Verification token (24h)
            Database::query(
                "INSERT INTO email_verifications (tenant_id, user_id, token, expires_at)
                 VALUES (?,?,?, DATE_ADD(NOW(), INTERVAL 24 HOUR))",
                [$tenantId, $userId, $token]
            );

            Database::commit();
        } catch (PDOException $e) {
            Database::rollback();
            Logger::error('Registration failed: ' . $e->getMessage());
            // Pre-checks above catch this in the common case; this is the fallback for a
            // race (two signups with the same username/email landing at once).
            if ((int)($e->errorInfo[1] ?? 0) === 1062 && str_contains($e->getMessage(), 'uq_username')) {
                $errors[] = 'That username is already taken. Please choose a different one.';
            } elseif ((int)($e->errorInfo[1] ?? 0) === 1062) {
                $errors[] = 'That email address is already registered.';
            } else {
                $errors[] = 'Something went wrong creating your account. Please try again.';
            }
        } catch (Exception $e) {
            Database::rollback();
            Logger::error('Registration failed: ' . $e->getMessage());
            $errors[] = 'Something went wrong creating your account. Please try again.';
        }

        // 5. Send verification email (best-effort - records already committed).
        if (!$errors) {
            $verifyUrl = BASE_URL . '/verify_email.php?token=' . $token;
            $sent = Mailer::sendVerification($email, $username, $verifyUrl);
            redirect('register.php?' . ($sent ? 'pending=1' : 'warn=1'));
        }
    }
}

require_once VIEW_PATH . '/view_helper.php';
ob_start();
require FRONTEND_PATH . '/pages/auth/register.php';
$content = ob_get_clean();
$authTitle = 'Create your account';
require FRONTEND_PATH . '/layouts/auth.php';
