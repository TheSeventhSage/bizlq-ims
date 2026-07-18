<?php
/** Suppliers — supplier master (FR-PUR-01). Enterprise-tier; requires 'purchasing.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Suppliers are an Enterprise feature.'); redirect('index.php'); }
Permission::require('purchasing.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';
    $data = [
        'name' => Sanitize::string($_POST['name'] ?? '', 160),
        'contact_name' => Sanitize::string($_POST['contact_name'] ?? '', 120),
        'email' => Sanitize::string($_POST['email'] ?? '', 200),
        'phone' => Sanitize::string($_POST['phone'] ?? '', 60),
        'terms' => Sanitize::string($_POST['terms'] ?? '', 200),
        'is_active' => isset($_POST['is_active']) ? 1 : 0,
    ];
    if ($action === 'create')      { [$ok,$e] = SupplierModel::create($data); }
    elseif ($action === 'update')  { [$ok,$e] = SupplierModel::update((int)$_POST['id'], $data); }
    elseif ($action === 'delete')  { [$ok,$e] = SupplierModel::delete((int)$_POST['id']); }
    else { $ok = false; $e = 'Unknown action.'; }
    $ok ? Flash::success('Saved.') : Flash::error($e);
    redirect('suppliers.php');
}

$suppliers = SupplierModel::all();
ob_start(); ?>
<div class="max-w-5xl mx-auto" x-data="{ addOpen:false, editing:null }">
  <div class="flex items-center justify-between mb-5">
    <div><h1 class="text-lg font-semibold text-slate-900">Suppliers</h1><p class="text-sm text-slate-500">Who you buy stock from.</p></div>
    <button @click="addOpen=!addOpen" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">+ Add supplier</button>
  </div>

  <div x-show="addOpen" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <form method="POST" class="grid sm:grid-cols-3 gap-3 items-end">
      <?= CSRF::field() ?><input type="hidden" name="action" value="create">
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Name *</label><input name="name" required maxlength="160" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Contact</label><input name="contact_name" maxlength="120" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Email</label><input type="email" name="email" maxlength="200" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Phone</label><input name="phone" maxlength="60" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Terms</label><input name="terms" maxlength="200" placeholder="e.g. Net 30" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Create</button>
    </form>
  </div>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Supplier</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Contact</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Terms</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">POs</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Actions</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$suppliers): ?>
        <tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">No suppliers yet.</td></tr>
        <?php else: foreach ($suppliers as $s): ?>
        <tr>
          <td class="px-4 py-3"><div class="font-medium text-slate-900"><?= e($s['name']) ?></div><div class="text-xs text-slate-400"><?= e($s['email'] ?? '') ?></div></td>
          <td class="px-4 py-3 text-slate-600"><?= e($s['contact_name'] ?? '—') ?><?= $s['phone'] ? '<div class="text-xs text-slate-400">'.e($s['phone']).'</div>' : '' ?></td>
          <td class="px-4 py-3 text-slate-600"><?= e($s['terms'] ?? '—') ?></td>
          <td class="px-4 py-3 text-slate-600"><?= (int)$s['po_count'] ?></td>
          <td class="px-4 py-3"><span class="inline-flex px-2 py-0.5 rounded text-xs font-medium <?= $s['is_active'] ? 'bg-green-100 text-green-700' : 'bg-slate-200 text-slate-600' ?>"><?= $s['is_active'] ? 'Active' : 'Inactive' ?></span></td>
          <td class="px-4 py-3 text-right">
            <button @click="editing = editing===<?= $s['id'] ?> ? null : <?= $s['id'] ?>" class="text-xs font-medium text-indigo-600 hover:text-indigo-700">Edit</button>
            <?php if ((int)$s['po_count'] === 0 && (int)$s['is_system'] === 0): ?>
            <form method="POST" class="inline" onsubmit="return confirm('Delete <?= e(addslashes($s['name'])) ?>?');"><?= CSRF::field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $s['id'] ?>"><button class="ml-2 text-xs font-medium text-red-600 hover:text-red-700">Delete</button></form>
            <?php endif; ?>
          </td>
        </tr>
        <tr x-show="editing===<?= $s['id'] ?>" x-cloak><td colspan="6" class="px-4 py-4 bg-slate-50">
          <form method="POST" class="grid sm:grid-cols-3 gap-3 items-end">
            <?= CSRF::field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= $s['id'] ?>">
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Name *</label><input name="name" required value="<?= e($s['name']) ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Contact</label><input name="contact_name" value="<?= e($s['contact_name'] ?? '') ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Email</label><input name="email" value="<?= e($s['email'] ?? '') ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Phone</label><input name="phone" value="<?= e($s['phone'] ?? '') ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Terms</label><input name="terms" value="<?= e($s['terms'] ?? '') ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
            <label class="inline-flex items-center gap-2 text-sm text-slate-700 pb-1.5"><input type="checkbox" name="is_active" value="1" <?= $s['is_active'] ? 'checked' : '' ?> class="rounded border-slate-300 text-indigo-600"> Active</label>
            <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Save</button>
          </form>
        </td></tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php
renderView('', ['pageTitle' => 'Suppliers', 'content' => ob_get_clean()]);
