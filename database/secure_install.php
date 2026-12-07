<?php
// Run once on a new server: locks seeded logins, sets superadmin password.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../src/bootstrap.php';

if (APP_ENV !== 'production') { fwrite(STDERR, "Refusing: APP_ENV is not 'production' in config/config.php.\n"); exit(2); }
$password = (string)($argv[1] ?? '');
if (strlen($password) < 12) { fwrite(STDERR, "Usage: php database/secure_install.php 'new-superadmin-password' (12+ characters)\n"); exit(2); }

$locked = 0;
foreach (Database::fetchAll("SELECT id, password_hash FROM users WHERE username = 'admin' AND tenant_id = 1") as $u) {
    if (!password_verify('password', $u['password_hash']) && !password_verify('admin123', $u['password_hash'])) continue;
    Database::query('UPDATE users SET is_active = 0, password_hash = ? WHERE id = ?', [password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT), $u['id']]);
    $locked++;
}
Database::query("UPDATE super_admins SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE username = 'superadmin'",
    [password_hash($password, PASSWORD_BCRYPT)]);
echo "Seeded admin login locked: {$locked}. Superadmin password set.\n";
