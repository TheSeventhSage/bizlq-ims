<?php
// Brand colours as CSS for one business's public pages.
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../src/load.php';

$tid = (int)($_GET['b'] ?? 0);
$css = $tid > 0 ? Ims\Modules\Settings\Branding::css(Ims\Modules\Settings\Branding::for($tid)['color']) : '';
header('Content-Type: text/css; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=86400');
echo $css;
