<?php
/** Tax classes + category assignment (FR-TAX-01/02). Enterprise; requires 'settings.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Tax is an Enterprise feature.'); redirect('index.php'); }
Permission::require('settings.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';

    if ($action === 'assign_category') {
        $classId = (int)($_POST['tax_class_id'] ?? 0);
        TaxModel::setCategoryClass((int)($_POST['category_id'] ?? 0), $classId ?: null);
        Flash::success('Category tax class updated.');
        redirect('tax_classes.php');
    }

    $data = [
        'name'       => Sanitize::string($_POST['name'] ?? '', 120),
        'rate'       => Sanitize::decimal($_POST['rate'] ?? 0),
        'is_default' => isset($_POST['is_default']) ? 1 : 0,
        'is_active'  => isset($_POST['is_active']) ? 1 : 0,
    ];
    if ($action === 'create')     { [$ok, $e] = TaxModel::create($data); }
    elseif ($action === 'update') { [$ok, $e] = TaxModel::update((int)$_POST['id'], $data); }
    elseif ($action === 'delete') { [$ok, $e] = TaxModel::delete((int)$_POST['id']); }
    else { $ok = false; $e = 'Unknown action.'; }
    $ok ? Flash::success('Saved.') : Flash::error($e);
    redirect('tax_classes.php');
}

$classes    = TaxModel::all();
$categories = TaxModel::categoriesWithClass();

ob_start(); ?>
<div class="max-w-5xl mx-auto" x-data="{ addOpen:false, editing:null }">
  <div class="flex items-center justify-between mb-5">
    <div>
      <h1 class="text-lg font-semibold text-slate-900">Tax classes</h1>
      <p class="text-sm text-slate-500">Rates applied to your sales. A product inherits its category's class unless it overrides it.</p>
    </div>
    <div class="flex gap-2">
      <a href="<?= BASE_URL ?>/vat_report.php" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-sm font-semibold">VAT report</a>
      <button @click="addOpen=!addOpen" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">+ Add tax class</button>
    </div>
  </div>

  <?php if (!$classes): ?>
  <div class="bg-blue-50 border border-blue-200 rounded-xl p-4 text-sm text-blue-800 mb-4">
    No tax classes yet - so nothing is taxed and your sales behave exactly as before. Add one (e.g. <strong>Standard VAT, 7.5%</strong>) and assign it to a category to start charging tax.
  </div>
  <?php endif; ?>

  <div x-show="addOpen" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <form method="POST" class="grid sm:grid-cols-4 gap-3 items-end">
      <?= CSRF::field() ?><input type="hidden" name="action" value="create">
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Name *</label><input name="name" required maxlength="120" placeholder="Standard VAT" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Rate (%) *</label><input type="number" name="rate" step="0.01" min="0" max="100" required value="7.5" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm text-right"></div>
      <label class="inline-flex items-center gap-2 text-sm text-slate-700 pb-1.5"><input type="checkbox" name="is_default" value="1" class="rounded border-slate-300 text-indigo-600"> Default</label>
      <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Create</button>
    </form>
  </div>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden mb-6">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Tax class</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Rate</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Actions</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$classes): ?>
        <tr><td colspan="4" class="px-4 py-10 text-center text-slate-400">No tax classes yet.</td></tr>
        <?php else: foreach ($classes as $c): ?>
        <tr>
          <td class="px-4 py-3 font-medium text-slate-900"><?= e($c['name']) ?>
            <?php if ($c['is_default']): ?><span class="ml-1 inline-flex px-1.5 py-0.5 rounded text-xs bg-indigo-100 text-indigo-700">Default</span><?php endif; ?>
          </td>
          <td class="px-4 py-3 text-right font-mono"><?= number_format((float)$c['rate'], 2) ?>%</td>
          <td class="px-4 py-3"><span class="inline-flex px-2 py-0.5 rounded text-xs font-medium <?= $c['is_active'] ? 'bg-green-100 text-green-700' : 'bg-slate-200 text-slate-600' ?>"><?= $c['is_active'] ? 'Active' : 'Inactive' ?></span></td>
          <td class="px-4 py-3 text-right">
            <button @click="editing = editing===<?= $c['id'] ?> ? null : <?= $c['id'] ?>" class="text-xs font-medium text-indigo-600 hover:text-indigo-700">Edit</button>
            <form method="POST" class="inline" onsubmit="return confirm('Delete <?= e(addslashes($c['name'])) ?>?');"><?= CSRF::field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="ml-2 text-xs font-medium text-red-600 hover:text-red-700">Delete</button></form>
          </td>
        </tr>
        <tr x-show="editing===<?= $c['id'] ?>" x-cloak><td colspan="4" class="px-4 py-4 bg-slate-50">
          <form method="POST" class="grid sm:grid-cols-5 gap-3 items-end">
            <?= CSRF::field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= $c['id'] ?>">
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Name *</label><input name="name" required value="<?= e($c['name']) ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Rate (%) *</label><input type="number" name="rate" step="0.01" min="0" max="100" required value="<?= (float)$c['rate'] ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm text-right"></div>
            <label class="inline-flex items-center gap-2 text-sm text-slate-700 pb-1.5"><input type="checkbox" name="is_default" value="1" <?= $c['is_default'] ? 'checked' : '' ?> class="rounded border-slate-300 text-indigo-600"> Default</label>
            <label class="inline-flex items-center gap-2 text-sm text-slate-700 pb-1.5"><input type="checkbox" name="is_active" value="1" <?= $c['is_active'] ? 'checked' : '' ?> class="rounded border-slate-300 text-indigo-600"> Active</label>
            <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Save</button>
          </form>
        </td></tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>

  <h2 class="text-sm font-semibold text-slate-700 mb-2">Category tax classes</h2>
  <p class="text-sm text-slate-500 mb-3">Products inherit their category's class. Override an individual product on its own edit form.</p>
  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Category</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Tax class</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$categories): ?>
        <tr><td colspan="2" class="px-4 py-10 text-center text-slate-400">No categories yet.</td></tr>
        <?php else: foreach ($categories as $cat): ?>
        <tr>
          <td class="px-4 py-3 font-medium text-slate-900"><?= e($cat['name']) ?></td>
          <td class="px-4 py-3">
            <form method="POST" class="flex items-center gap-2">
              <?= CSRF::field() ?><input type="hidden" name="action" value="assign_category"><input type="hidden" name="category_id" value="<?= $cat['id'] ?>">
              <select name="tax_class_id" onchange="this.form.submit()" class="px-2 py-1.5 border border-slate-300 rounded text-sm bg-white">
                <option value="">- No tax -</option>
                <?php foreach ($classes as $c): ?>
                <option value="<?= $c['id'] ?>" <?= (int)($cat['tax_class_id'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?> (<?= number_format((float)$c['rate'], 2) ?>%)</option>
                <?php endforeach; ?>
              </select>
            </form>
          </td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php
renderView('', ['pageTitle' => 'Tax Classes', 'content' => ob_get_clean()]);
