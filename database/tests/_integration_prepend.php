<?php
/**
 * auto_prepend_file for the test web server and the integration gates (never used by the real app).
 * Defines the integration constants BEFORE config.php runs; config.php only defines what is still undefined.
 * Controlled by environment variables so one file serves the "on" and the "off" server:
 *
 *   IMS_TEST_INTEGRATION=1       INTEGRATION_ENABLED true (anything else: false)
 *   IMS_TEST_CRM_URL=http://...  CRM_URL (the stub CRM)
 *   IMS_TEST_FEED_RETENTION=N    FEED_RETENTION_DAYS
 *   IMS_TEST_BASE_URL=http://...  BASE_URL (for a two-app run on real ports)
 *   IMS_TEST_SECRET=<64 hex>     the single key k1 (to share the CRM's dev secret in a two-app run)
 */
define('INTEGRATION_ENABLED', getenv('IMS_TEST_INTEGRATION') === '1');
if (getenv('IMS_TEST_CRM_URL')) define('CRM_URL', getenv('IMS_TEST_CRM_URL'));
if (getenv('IMS_TEST_BASE_URL')) define('BASE_URL', getenv('IMS_TEST_BASE_URL'));
if (getenv('IMS_TEST_FEED_RETENTION')) define('FEED_RETENTION_DAYS', (int)getenv('IMS_TEST_FEED_RETENTION'));
define('INTEGRATION_KEY_ID', 'k1');
define('INTEGRATION_KEYS', getenv('IMS_TEST_SECRET') ? ['k1' => getenv('IMS_TEST_SECRET')] : ['k1' => str_repeat('ab', 32), 'k2' => str_repeat('cd', 32)]);
