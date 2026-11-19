<?php
/** API token management (FR-API-01). Enterprise-tier; requires 'api.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise() || !Tier::feature('api')) { Flash::error('The API is an Enterprise feature.'); redirect('index.php'); }

$plaintext = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        [$secret] = ApiTokenModel::create(Sanitize::string($_POST['name'] ?? '', 120), Sanitize::string($_POST['scopes'] ?? 'read', 120));
        // Show the plaintext exactly once via a one-shot flash-like session var.
        $_SESSION['new_api_token'] = $secret;
        Flash::success('Token created - copy it now, it will not be shown again.');
        redirect('api_tokens.php');
    }
    if ($action === 'revoke') {
        [$ok, $e] = ApiTokenModel::revoke((int)($_POST['id'] ?? 0));
        $ok ? Flash::success('Token revoked.') : Flash::error($e);
        redirect('api_tokens.php');
    }
}

if (!empty($_SESSION['new_api_token'])) { $plaintext = $_SESSION['new_api_token']; unset($_SESSION['new_api_token']); }
$tokens  = ApiTokenModel::all();
$apiBase = BASE_URL . '/api/v1.php';

ob_start();
require FRONTEND_PATH . '/pages/admin/tokens.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'API Tokens', 'content' => $content]);
