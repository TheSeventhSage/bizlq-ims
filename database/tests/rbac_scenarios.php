<?php
/**
 * Phase 2 RBAC scenario tests (FR-RBAC-04/05/07/08).
 *
 * Drives the real Permission/RoleModel/UserModel against a disposable tenant: Owner is
 * full-access & protected, roles grant exactly their permissions, the last Owner can't be
 * removed/demoted/deactivated, and deactivated users can't sign in.
 *
 *   php database/tests/rbac_scenarios.php
 *
 * The test tenant and all its rows are hard-deleted on exit.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name','ok','detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}

Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES ('__RBAC_TEST__','rbac@bizlq.local','pro','override','enterprise')");
$TENANT = (int)Database::lastInsertId();
$_SESSION['tenant_id'] = $TENANT;

register_shutdown_function(function () use ($TENANT) {
    foreach (['tenant_audit_log','password_resets','role_permissions','roles','users','tenants'] as $t) {
        $col = $t === 'tenants' ? 'id' : 'tenant_id';
        try { Database::query("DELETE FROM `{$t}` WHERE `{$col}` = ?", [$TENANT]); } catch (Throwable $e) {}
    }
    fwrite(STDOUT, "\nCleaned up test tenant #{$TENANT}.\n");
});

function makeUser(int $tenant, string $u, string $role, ?int $roleId, string $pw = 'password123'): int {
    Database::query(
        "INSERT INTO users (tenant_id, role_id, is_active, username, email, email_verified, password_hash)
         VALUES (?,?,1,?,?,1,?)",
        [$tenant, $role === 'tenant_admin' && $roleId === null ? ownerRole($tenant) : $roleId, $u, $u . '@rbac.local', password_hash($pw, PASSWORD_BCRYPT)]
    );
    return (int)Database::lastInsertId();
}
function actAs(int $uid): void { $_SESSION['user_id'] = $uid; Permission::flush(); }

// Founding owner + seeded system roles (as the upgrade commit would do).
$ownerId = makeUser($TENANT, 'owner', 'tenant_admin', null);
$roleIds = RoleModel::ensureSystemRoles($TENANT);
Database::query('UPDATE users SET role_id=? WHERE id=?', [$roleIds['Owner'], $ownerId]);

echo "\n=== A: Owner has full access (FR-RBAC-07/08) ===\n";
actAs($ownerId);
check('isOwner() true', Permission::isOwner());
check('can users.manage', Permission::can('users.manage'));
check('can sales.void', Permission::can('sales.void'));

echo "\n=== B: a Cashier is limited to its role's permissions (FR-RBAC-04/05) ===\n";
$cashierId = makeUser($TENANT, 'cashier', 'member', $roleIds['Cashier']);
actAs($cashierId);
check('not owner', !Permission::isOwner());
check('can sales.record', Permission::can('sales.record'));
check('cannot users.manage', !Permission::can('users.manage'));
check('cannot financials.view', !Permission::can('financials.view'));

echo "\n=== C: Owner is protected (FR-RBAC-07) ===\n";
actAs($ownerId);
[$okDel] = UserModel::delete($ownerId);
check('owner cannot be deleted', $okDel === false);
[$okAct] = UserModel::setActive($ownerId, false);
check('last owner cannot be deactivated', $okAct === false);
[$okRole] = UserModel::setRole($ownerId, $roleIds['Cashier']);
check('owner role cannot be changed', $okRole === false);
check('exactly one owner', UserModel::ownerCount($TENANT) === 1);

echo "\n=== D: custom role - create, enforce, delete guard (FR-RBAC-04) ===\n";
$clerkRole = RoleModel::create('Clerk', 'Stock only', ['inventory.manage']);
$clerkId   = makeUser($TENANT, 'clerk', 'member', $clerkRole);
actAs($clerkId);
check('clerk can inventory.manage', Permission::can('inventory.manage'));
check('clerk cannot sales.void', !Permission::can('sales.void'));
actAs($ownerId);
[$delOk, $delErr] = RoleModel::delete($clerkRole);
check('role in use cannot be deleted', $delOk === false, $delErr);
UserModel::delete($clerkId);
[$delOk2] = RoleModel::delete($clerkRole);
check('unused role can be deleted', $delOk2 === true);

echo "\n=== E: built-in role is immutable ===\n";
check('cannot edit a system role', RoleModel::update($roleIds['Manager'], 'X', 'x', []) === false);

echo "\n=== F: deactivated users cannot sign in (FR-RBAC-07) ===\n";
$loginId = makeUser($TENANT, 'logintest', 'member', $roleIds['Cashier'], 'secretpw123');
check('active user can authenticate', Auth::attempt('logintest', 'secretpw123') === true);
check('the same user can sign in with their email address', Auth::attempt('logintest@rbac.local', 'secretpw123') === true);
check('a wrong password by email is refused', Auth::attempt('logintest@rbac.local', 'nope') !== true);
check('an unknown email is refused', Auth::attempt('nobody@rbac.local', 'secretpw123') !== true);
UserModel::setActive($loginId, false, $TENANT);
$res = Auth::attempt('logintest', 'secretpw123');
check('deactivated user is refused', is_string($res) && stripos($res, 'deactivated') !== false, is_string($res) ? $res : 'logged in!');

echo "
=== G: a refused action lands in the tenant audit log (FR-RBAC-05) ===
";
$denials = fn() => Database::fetchAll("SELECT actor_id, after_json FROM tenant_audit_log WHERE tenant_id = ? AND action = 'permission.denied' ORDER BY id", [$TENANT]);
actAs($ownerId);
Permission::can('users.manage');   // an allowed check records nothing
check('no denial row for an owner', count($denials()) === 0);
actAs($cashierId);
$_SERVER['REQUEST_URI'] = '/ims/public/users.php';
Permission::recordDenial('users.manage');
$rows = $denials();
check('a denial writes exactly one audit row', count($rows) === 1);
$after = json_decode($rows[0]['after_json'] ?? '[]', true);
check('the row names the permission and the URL', ($after['permission'] ?? '') === 'users.manage' && ($after['url'] ?? '') === '/ims/public/users.php');
check('the row records who was refused', (int)$rows[0]['actor_id'] === $cashierId);
unset($_SERVER['REQUEST_URI']);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
