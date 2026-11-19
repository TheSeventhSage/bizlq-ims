<?php
/**
 * Roles - named permission sets (FR-RBAC-04). Enterprise-tier only; requires 'users.manage'.
 * Built-in roles (Owner/Manager/Cashier/Accountant) are read-only; tenants add custom roles.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

if (!Tier::isEnterprise()) { Flash::error('Roles are an Enterprise feature.'); redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';
    $keys   = array_values(array_map('strval', $_POST['perms'] ?? []));

    if ($action === 'create') {
        $name = Sanitize::string($_POST['name'] ?? '', 60);
        if ($name === '') { Flash::error('Give the role a name.'); redirect('roles.php'); }
        RoleModel::create($name, Sanitize::string($_POST['description'] ?? '', 200), $keys);
        Flash::success('Role created.');
    } elseif ($action === 'update') {
        // The Customers (CRM) permissions are hidden in the editor while the integration is off for this business; saving
        // must not silently drop what the role already holds, so they are carried over untouched.
        if (!Crm::tenantEnabled()) {
            $keys = array_values(array_unique(array_merge(
                array_filter($keys, fn($k) => !str_starts_with($k, 'crm.')),
                array_filter(RoleModel::permissionKeys((int)$_POST['role_id']), fn($k) => str_starts_with($k, 'crm.'))
            )));
        }
        $ok = RoleModel::update((int)$_POST['role_id'], Sanitize::string($_POST['name'] ?? '', 60),
              Sanitize::string($_POST['description'] ?? '', 200), $keys);
        $ok ? Flash::success('Role updated.') : Flash::error('Built-in roles cannot be edited.');
    } elseif ($action === 'delete') {
        [$ok, $err] = RoleModel::delete((int)$_POST['role_id']);
        $ok ? Flash::success('Role deleted.') : Flash::error($err);
    }
    redirect('roles.php');
}

$roles     = RoleModel::all();
$catalogue = Permission::catalogue();
// Pre-resolve each role's granted keys for the editor.
$roleKeys = [];
foreach ($roles as $r) { $roleKeys[$r['id']] = RoleModel::permissionKeys((int)$r['id']); }

include __DIR__ . '/_perm_checkboxes.php';
ob_start();
require FRONTEND_PATH . '/pages/admin/roles.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Roles', 'content' => $content]);
