<?php
// Prints "<retention days>|<warning or none>" for the configuration this process was started with.
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';
echo 'RESULT:', Crm::retentionDays(), '|', Crm::retentionWarning() === null ? 'none' : 'warned';
