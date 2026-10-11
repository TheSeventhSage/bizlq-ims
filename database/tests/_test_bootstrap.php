<?php
// Boots the app for a test script, on the test database only.
require_once __DIR__ . '/_test_env.php';
require_once __DIR__ . '/../../src/bootstrap.php';
if (!str_ends_with((string)Database::fetchValue('SELECT DATABASE()'), '_test')) {
    fwrite(STDERR, "Refusing to run: connected database is not a test database.\n");
    exit(2);
}
