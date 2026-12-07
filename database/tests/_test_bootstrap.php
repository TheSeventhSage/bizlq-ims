<?php
// The business's Owner role id, creating built-in roles first.
function ownerRole(int $t): int { static $c = []; return $c[$t] ??= RoleModel::ensureSystemRoles($t)['Owner']; }
// Sets one business setting directly, for fixtures.
function setting(int $t, string $key, mixed $value): void { \Ims\Modules\Settings\SettingsService::put($t, $key, $value); }
// Boots the app for a test script, on the test database only.
require_once __DIR__ . '/_test_env.php';
require_once __DIR__ . '/../../src/bootstrap.php';
if (!str_ends_with((string)Database::fetchValue('SELECT DATABASE()'), '_test')) {
    fwrite(STDERR, "Refusing to run: connected database is not a test database.\n");
    exit(2);
}
