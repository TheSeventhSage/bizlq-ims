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
                "INSERT INTO users (tenant_id, username, email, email_verified, password_hash, role)
                 VALUES (?,?,?,0,?, 'tenant_admin')",
                [$tenantId, $username, $email, password_hash($password, PASSWORD_BCRYPT)]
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
?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-900" data-theme="dark">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Create your BIZLQ account</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css">
</head>
<body class="h-full flex items-center justify-center py-10">
  <div class="w-full max-w-md">
    <div class="text-center mb-6">
      <div class="w-14 h-14 bg-blue-600 rounded-2xl flex items-center justify-center mx-auto mb-3 text-white text-2xl font-bold">B</div>
      <h1 class="text-2xl font-bold text-white">Create your account</h1>
      <p class="text-slate-400 mt-1"><?= (int)TRIAL_DAYS ?>-day free trial · no card required</p>
    </div>

    <?php if ($pending): ?>
    <div class="bg-slate-800 rounded-2xl p-8 text-center">
      <div class="text-4xl mb-3">📧</div>
      <h2 class="text-lg font-bold text-white mb-2">Check your email</h2>
      <p class="text-slate-300 text-sm">We've sent a verification link to your inbox. Click it to activate your account and start your free trial.</p>
      <a href="<?= BASE_URL ?>/login.php" class="inline-block mt-6 text-blue-400 hover:underline text-sm">← Back to sign in</a>
    </div>
    <?php elseif ($warn): ?>
    <div class="bg-slate-800 rounded-2xl p-8 text-center">
      <div class="text-4xl mb-3">⚠️</div>
      <h2 class="text-lg font-bold text-white mb-2">Account created</h2>
      <p class="text-slate-300 text-sm">Your account was created, but the verification email failed to send. Please contact support to verify your account.</p>
      <a href="<?= BASE_URL ?>/login.php" class="inline-block mt-6 text-blue-400 hover:underline text-sm">← Back to sign in</a>
    </div>
    <?php else: ?>
    <?php if ($errors): ?>
    <div class="mb-4 px-4 py-3 bg-red-900/50 border border-red-700 rounded-lg text-red-300 text-sm">
      <?php foreach ($errors as $err): ?><div><?= e($err) ?></div><?php endforeach; ?>
    </div>
    <?php endif; ?>

    <form method="POST" class="bg-slate-800 rounded-2xl p-8 space-y-4">
      <?= CSRF::field() ?>
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">Business Name</label>
        <input type="text" name="business_name" required maxlength="200" value="<?= e($old['business_name']) ?>"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-blue-500">
      </div>
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">Your Name</label>
        <input type="text" name="username" required maxlength="100" value="<?= e($old['username']) ?>"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-blue-500">
      </div>
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">Email Address</label>
        <input type="email" name="email" required maxlength="200" value="<?= e($old['email']) ?>"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-blue-500">
      </div>
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">Password</label>
        <input type="password" name="password" required minlength="8" autocomplete="new-password"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-blue-500"
               placeholder="At least 8 characters">
      </div>
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">Confirm Password</label>
        <input type="password" name="confirm_password" required minlength="8" autocomplete="new-password"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-blue-500">
      </div>
      <button type="submit" class="w-full py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-semibold rounded-lg">Create Account</button>
    </form>
    <p class="text-center text-slate-400 text-sm mt-6">
      Already have an account? <a href="<?= BASE_URL ?>/login.php" class="text-blue-400 hover:underline">Sign in</a>
    </p>
    <p class="text-center mt-3"><a href="<?= BASE_URL ?>/landing.php" class="text-slate-500 hover:text-slate-300 text-xs">← Back to home</a></p>
    <?php endif; ?>
  </div>
</body>
</html>
