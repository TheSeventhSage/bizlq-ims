<?php
// Test-only constants, loaded before config.php; refuses non-test databases.
if (defined('IMS_TESTING')) return;
define('IMS_TESTING', true);

function ims_test_refuse(string $msg): never
{
    if (PHP_SAPI === 'cli') fwrite(STDERR, "Refusing to run: {$msg}\n");
    else { error_log("Refusing to run: {$msg}"); http_response_code(500); echo 'Test environment refused: ' . htmlspecialchars($msg); }
    exit(2);
}

$__testDb = getenv('IMS_TEST_DB') ?: 'ims_test';
if (!preg_match('/^ims(_[a-z0-9]+)*_test\z/', $__testDb)) ims_test_refuse("test database must be ims_..._test, got '{$__testDb}'.");
if (defined('DB_NAME') && DB_NAME !== $__testDb) ims_test_refuse("DB_NAME is already '" . DB_NAME . "'.");
defined('DB_NAME') || define('DB_NAME', $__testDb);

// A MySQL user granted only on ims_%test databases, when configured.
if (getenv('IMS_TEST_DB_USER')) {
    define('DB_USER', getenv('IMS_TEST_DB_USER'));
    define('DB_PASS', (string)getenv('IMS_TEST_DB_PASS'));
}

// Outside services: the other app is a stub or unreachable, never the dev copy.
$__crm = getenv('IMS_TEST_CRM_URL') ?: 'http://127.0.0.1:9';
$__crmHost = strtolower((string)parse_url($__crm, PHP_URL_HOST));
if (!in_array($__crmHost, ['127.0.0.1', 'localhost'], true) && !str_ends_with($__crmHost, '.invalid')) ims_test_refuse("CRM URL must be local or .invalid, got '{$__crm}'.");
define('INTEGRATION_ENABLED', getenv('IMS_TEST_INTEGRATION') === '1');
define('CRM_URL', $__crm);
if (getenv('IMS_TEST_BASE_URL')) define('BASE_URL', getenv('IMS_TEST_BASE_URL'));
if (getenv('IMS_TEST_FEED_RETENTION')) define('FEED_RETENTION_DAYS', (int)getenv('IMS_TEST_FEED_RETENTION'));
define('INTEGRATION_KEY_ID', 'k1');
define('INTEGRATION_KEYS', getenv('IMS_TEST_SECRET') ? ['k1' => getenv('IMS_TEST_SECRET')] : ['k1' => str_repeat('ab', 32), 'k2' => str_repeat('cd', 32)]);
