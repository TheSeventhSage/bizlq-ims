<?php
// Test-only constants, loaded before config.php; refuses non-test databases.
if (defined('IMS_TESTING')) return;
define('IMS_TESTING', true);

$__testDb = getenv('IMS_TEST_DB') ?: 'ims_test';
if (!preg_match('/^[a-z0-9_]+_test$/', $__testDb)) {
    fwrite(STDERR, "Refusing to run: test database must end in _test, got '{$__testDb}'.\n");
    exit(2);
}
if (defined('DB_NAME') && DB_NAME !== $__testDb) {
    fwrite(STDERR, "Refusing to run: DB_NAME is already '" . DB_NAME . "'.\n");
    exit(2);
}
defined('DB_NAME') || define('DB_NAME', $__testDb);

// Outside services: the other app is a stub or unreachable, never the dev copy.
define('INTEGRATION_ENABLED', getenv('IMS_TEST_INTEGRATION') === '1');
define('CRM_URL', getenv('IMS_TEST_CRM_URL') ?: 'http://127.0.0.1:9');
if (getenv('IMS_TEST_BASE_URL')) define('BASE_URL', getenv('IMS_TEST_BASE_URL'));
if (getenv('IMS_TEST_FEED_RETENTION')) define('FEED_RETENTION_DAYS', (int)getenv('IMS_TEST_FEED_RETENTION'));
define('INTEGRATION_KEY_ID', 'k1');
define('INTEGRATION_KEYS', getenv('IMS_TEST_SECRET') ? ['k1' => getenv('IMS_TEST_SECRET')] : ['k1' => str_repeat('ab', 32), 'k2' => str_repeat('cd', 32)]);
