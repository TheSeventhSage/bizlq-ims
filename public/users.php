<?php
/**
 * Users - tenant user management (FR-RBAC-01/05/07). Enterprise-tier only; every action
 * requires the 'users.manage' permission. The founding Owner is protected throughout.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

if (!Tier::isEnterprise()) { Flash::error('User management is an Enterprise feature.'); redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        [$ok, $err] = UserModel::create(
            Sanitize::string($_POST['username'] ?? '', 100),
            Sanitize::string($_POST['email'] ?? '', 200),
            (string)($_POST['password'] ?? ''),
            (int)($_POST['role_id'] ?? 0)
        );
        $ok ? Flash::success('User added.') : Flash::error($err);
    } elseif ($action === 'set_role') {
        [$ok, $err] = UserModel::setRole((int)$_POST['user_id'], (int)$_POST['role_id']);
        $ok ? Flash::success('Role updated.') : Flash::error($err);
    } elseif ($action === 'set_locations') {
        [$ok, $err] = UserModel::setLocations((int)$_POST['user_id'], array_map('intval', (array)($_POST['location_ids'] ?? [])));
        $ok ? Flash::success('Locations updated.') : Flash::error($err);
    } elseif ($action === 'toggle_active') {
        [$ok, $err] = UserModel::setActive((int)$_POST['user_id'], ($_POST['active'] ?? '') === '1');
        $ok ? Flash::success('User updated.') : Flash::error($err);
    } elseif ($action === 'delete') {
        [$ok, $err] = UserModel::delete((int)$_POST['user_id']);
        $ok ? Flash::success('User removed.') : Flash::error($err);
    }
    redirect('users.php');
}

$users      = UserModel::all();
$assignable = RoleModel::assignable();
$userLocs   = Tier::feature('locations') ? LocationModel::all(null, true) : [];
$showLocs   = count($userLocs) > 1;
$locName    = array_column($userLocs, 'name', 'id');

ob_start();
require FRONTEND_PATH . '/pages/admin/users.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Users', 'content' => $content]);
