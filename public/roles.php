<?php
/**
 * Roles - named permission sets (FR-RBAC-04). Enterprise-tier only; requires 'users.manage'.
 * Built-in roles (Owner/Manager/Cashier/Accountant) are read-only; tenants add custom roles.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

if (!Tier::isEnterprise()) { Flash::error('Roles are an Enterprise feature.'); redirect('index.php'); }
Permission::require('users.manage');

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

ob_start(); ?>
<div class="max-w-5xl mx-auto" x-data="{ newOpen:false, editing:null }">
  <div class="flex items-center justify-between mb-5">
    <div>
      <h1 class="text-lg font-semibold text-slate-900">Roles &amp; permissions</h1>
      <p class="text-sm text-slate-500">Control exactly what each role can do. Built-in roles are provided ready to use.</p>
    </div>
    <button @click="newOpen=!newOpen" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">+ New role</button>
  </div>

  <!-- New role -->
  <div x-show="newOpen" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <form method="POST" class="space-y-4">
      <?= CSRF::field() ?><input type="hidden" name="action" value="create">
      <div class="grid sm:grid-cols-2 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Role name</label>
          <input type="text" name="name" required maxlength="60" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm" placeholder="e.g. Stock Clerk"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Description</label>
          <input type="text" name="description" maxlength="200" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      </div>
      <?php include __DIR__ . '/_perm_checkboxes.php'; renderPermCheckboxes($catalogue, []); ?>
      <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Create role</button>
    </form>
  </div>

  <div class="space-y-3">
    <?php foreach ($roles as $r): $isSys = (int)$r['is_system'] === 1; $keys = $roleKeys[$r['id']]; ?>
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
      <div class="flex items-start justify-between gap-4">
        <div class="min-w-0">
          <div class="flex items-center gap-2">
            <h3 class="text-sm font-bold text-slate-800"><?= e($r['name']) ?></h3>
            <?php if ($isSys): ?><span class="px-2 py-0.5 rounded bg-slate-100 text-slate-500 text-xs font-medium">Built-in</span><?php endif; ?>
          </div>
          <p class="text-xs text-slate-500 mt-0.5"><?= e($r['description'] ?? '') ?></p>
          <p class="text-xs text-slate-400 mt-1"><?= (int)$r['user_count'] ?> user(s) · <?= $r['name']==='Owner' ? 'all permissions' : (int)$r['permission_count'].' permission(s)' ?></p>
        </div>
        <?php if (!$isSys): ?>
        <div class="flex items-center gap-2 flex-shrink-0">
          <button @click="editing = editing===<?= $r['id'] ?> ? null : <?= $r['id'] ?>" class="text-xs font-medium text-indigo-600 hover:text-indigo-700">Edit</button>
          <form method="POST" data-confirm="Delete this role?">
            <?= CSRF::field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="role_id" value="<?= $r['id'] ?>">
            <button type="submit" class="text-xs font-medium text-red-600 hover:text-red-700">Delete</button>
          </form>
        </div>
        <?php endif; ?>
      </div>

      <?php if (!$isSys): ?>
      <div x-show="editing===<?= $r['id'] ?>" x-cloak class="mt-4 pt-4 border-t border-slate-100">
        <form method="POST" class="space-y-4">
          <?= CSRF::field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="role_id" value="<?= $r['id'] ?>">
          <div class="grid sm:grid-cols-2 gap-3">
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Role name</label>
              <input type="text" name="name" required maxlength="60" value="<?= e($r['name']) ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Description</label>
              <input type="text" name="description" maxlength="200" value="<?= e($r['description'] ?? '') ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
          </div>
          <?php renderPermCheckboxes($catalogue, $keys); ?>
          <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Save changes</button>
        </form>
      </div>
      <?php else: ?>
      <div class="mt-3 flex flex-wrap gap-1.5">
        <?php if ($r['name'] === 'Owner'): ?>
        <span class="px-2 py-0.5 rounded bg-indigo-50 text-indigo-600 text-xs">Everything</span>
        <?php else: foreach ($keys as $k): ?>
        <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-600 text-xs font-mono"><?= e($k) ?></span>
        <?php endforeach; endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Roles', 'content' => $content]);
