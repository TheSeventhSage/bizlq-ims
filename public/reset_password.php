<?php
/**
 * Reset password (FR-RBAC-02) - consume a one-time token and set a new password.
 * The token is validated (unused + unexpired) on both the GET form and the POST.
 */
require_once __DIR__ . '/../src/bootstrap.php';
if (Auth::check()) redirect('index.php');

/** Look up a live reset row for a raw token, or null. */
function liveReset(string $raw): ?array
{
    if ($raw === '') return null;
    return Database::fetchOne(
        'SELECT * FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1',
        [hash('sha256', $raw)]
    );
}

$raw   = (string)($_GET['token'] ?? ($_POST['token'] ?? ''));
$reset = liveReset($raw);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $reset) {
    $pw  = (string)($_POST['password'] ?? '');
    $pw2 = (string)($_POST['password_confirm'] ?? '');
    if (!CSRF::verify()) {
        $error = 'This page has expired. Refresh it and try again.';
    } elseif (strlen($pw) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($pw !== $pw2) {
        $error = 'Passwords do not match.';
    } else {
        Database::query('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?',
            [password_hash($pw, PASSWORD_BCRYPT), $reset['user_id']]);
        Database::query('UPDATE password_resets SET used_at = NOW() WHERE id = ?', [$reset['id']]);
        Flash::success('Your password has been reset. Please sign in.');
        redirect('login.php');
    }
}

require_once VIEW_PATH . '/view_helper.php';
ob_start();
require FRONTEND_PATH . '/pages/auth/reset_password.php';
$content = ob_get_clean();
$authTitle = 'Set a new password';
require FRONTEND_PATH . '/layouts/auth.php';
