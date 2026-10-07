<?php
require_once __DIR__ . '/../src/bootstrap.php';

// Signing out of the IMS also ends the user's CRM sessions (the CRM notices at its next revalidation), and the CRM may
// send people here to sign out of both: `return` is honoured only when it is on the configured allowlist.
$return = '';
if (Crm::enabled()) {
    try {
        if (!empty($_SESSION['user_id'])) SsoModel::revokeUser((int)$_SESSION['user_id']);
    } catch (Throwable $e) {
        Logger::error('Could not end SSO sessions at sign-out: ' . $e->getMessage());
    }
    $candidate = (string)($_GET['return'] ?? '');
    if (Crm::logoutReturnAllowed($candidate)) $return = $candidate;
}
Auth::logout();
if ($return !== '') { header('Location: ' . $return); exit; }
redirect('login.php');
