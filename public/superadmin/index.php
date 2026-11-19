<?php
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/Views/view_helper.php';
SuperAdminAuth::start();
SuperAdminAuth::require();

$metrics = TenantModel::platformMetrics();

$page    = max(1, (int)($_GET['page'] ?? 1));
$filters = [
    'search' => Sanitize::string($_GET['search'] ?? ''),
    'plan'   => $_GET['plan'] ?? '',
];
$result   = TenantModel::directory($filters, $page);
$tenants  = $result['data'];
$pg       = $result['pagination'];
$baseUrl  = BASE_URL . '/superadmin/index.php?' . http_build_query(array_filter([
    'search' => $filters['search'],
    'plan'   => $filters['plan'],
]));

// Customer sync lag: warn past 15 minutes (plan Sec. 4.5). Shown only while the integration is on.
$crmSt = Crm::enabled() ? FeedModel::stats() : null;

ob_start();
require FRONTEND_PATH . '/pages/superadmin/index.php';
$content = ob_get_clean();
renderSuperAdmin('', ['pageTitle' => 'Tenants', 'content' => $content]);
