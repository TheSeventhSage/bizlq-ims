<?php
/**
 * Users - tenant user management (FR-RBAC-01/05/07). Enterprise-tier only; every action
 * requires the 'users.manage' permission. The founding Owner is protected throughout.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

if (!Tier::isEnterprise()) { Flash::error('User management is an Enterprise feature.'); redirect('index.php'); }
Permission::require('users.manage');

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

ob_start(); ?>
<div class="max-w-5xl mx-auto" x-data="{ addOpen:false }">
  <div class="flex items-center justify-between mb-5">
    <div>
      <h1 class="text-lg font-semibold text-slate-900">Users</h1>
      <p class="text-sm text-slate-500">Invite teammates and assign what they can do.</p>
    </div>
    <button @click="addOpen=!addOpen" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">+ Add user</button>
  </div>

  <!-- Add user -->
  <div x-show="addOpen" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <form method="POST" class="grid sm:grid-cols-5 gap-3 items-end">
      <?= CSRF::field() ?>
      <input type="hidden" name="action" value="add">
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Username</label>
        <input type="text" name="username" required maxlength="100" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Email</label>
        <input type="email" name="email" required maxlength="200" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Password</label>
        <input type="password" name="password" required minlength="8" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Role</label>
        <select name="role_id" required class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm bg-white">
          <?php foreach ($assignable as $r): ?><option value="<?= $r['id'] ?>"><?= e($r['name']) ?></option><?php endforeach; ?>
        </select></div>
      <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Create</button>
    </form>
  </div>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-slate-50 border-b border-slate-200">
          <tr>
            <th class="text-left px-4 py-3 font-medium text-slate-600">User</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Role</th>
            <?php if ($showLocs): ?><th class="text-left px-4 py-3 font-medium text-slate-600">Works at</th><?php endif; ?>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Last login</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Actions</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <?php foreach ($users as $u): ?>
          <tr class="<?= $u['is_active'] ? '' : 'bg-slate-50/60' ?>">
            <td class="px-4 py-3">
              <div class="font-medium text-slate-900"><?= e($u['username']) ?></div>
              <div class="text-xs text-slate-400"><?= e($u['email'] ?? '') ?></div>
            </td>
            <td class="px-4 py-3">
              <?php if ($u['is_owner']): ?>
              <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-indigo-100 text-indigo-700 text-xs font-semibold">Owner</span>
              <?php else: ?>
              <form method="POST" class="inline">
                <?= CSRF::field() ?><input type="hidden" name="action" value="set_role"><input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                <select name="role_id" data-autosubmit class="px-2 py-1 border border-slate-200 rounded text-sm bg-white">
                  <?php foreach ($assignable as $r): ?>
                  <option value="<?= $r['id'] ?>" <?= (int)$u['role_id'] === (int)$r['id'] ? 'selected' : '' ?>><?= e($r['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </form>
              <?php endif; ?>
            </td>
            <?php if ($showLocs): $assigned = $u['is_owner'] ? [] : UserModel::locationIds((int)$u['id']); ?>
            <td class="px-4 py-3 align-top">
              <?php if ($u['is_owner']): ?>
              <span class="text-xs text-slate-500">All locations</span>
              <?php else: ?>
              <details>
                <summary class="text-xs cursor-pointer text-slate-700"><?= $assigned ? e(implode(', ', array_map(fn($id) => $locName[$id] ?? '?', $assigned))) : 'All locations' ?></summary>
                <form method="POST" class="mt-2 space-y-1">
                  <?= CSRF::field() ?><input type="hidden" name="action" value="set_locations"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                  <?php foreach ($userLocs as $l): ?>
                  <label class="flex items-center gap-2 text-xs text-slate-700"><input type="checkbox" name="location_ids[]" value="<?= (int)$l['id'] ?>" <?= in_array((int)$l['id'], $assigned, true) ? 'checked' : '' ?> class="rounded border-slate-300"> <?= e($l['name']) ?></label>
                  <?php endforeach; ?>
                  <p class="text-[11px] text-slate-400">Tick none for every location.</p>
                  <button type="submit" class="text-xs font-semibold text-indigo-600 hover:underline">Save</button>
                </form>
              </details>
              <?php endif; ?>
            </td>
            <?php endif; ?>
            <td class="px-4 py-3">
              <span class="inline-flex px-2 py-0.5 rounded text-xs font-medium <?= $u['is_active'] ? 'bg-green-100 text-green-700' : 'bg-slate-200 text-slate-600' ?>"><?= $u['is_active'] ? 'Active' : 'Inactive' ?></span>
            </td>
            <td class="px-4 py-3 text-slate-500"><?= $u['last_login_at'] ? e(date('d M Y', strtotime($u['last_login_at']))) : '-' ?></td>
            <td class="px-4 py-3">
              <?php if ($u['is_owner']): ?>
              <span class="text-xs text-slate-400">Protected</span>
              <?php else: ?>
              <div class="flex items-center gap-2 justify-end">
                <form method="POST" class="inline">
                  <?= CSRF::field() ?><input type="hidden" name="action" value="toggle_active"><input type="hidden" name="user_id" value="<?= $u['id'] ?>"><input type="hidden" name="active" value="<?= $u['is_active'] ? '0' : '1' ?>">
                  <button type="submit" class="text-xs font-medium text-slate-600 hover:text-slate-900"><?= $u['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                </form>
                <form method="POST" class="inline" data-confirm="Remove <?= e(($u['username'])) ?>?">
                  <?= CSRF::field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                  <button type="submit" class="text-xs font-medium text-red-600 hover:text-red-700">Delete</button>
                </form>
              </div>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Users', 'content' => $content]);
