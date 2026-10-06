<?php
/** Locations - warehouses/stores + per-location stock (FR-LOC-01/02). Enterprise; 'locations.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Locations are an Enterprise feature.'); redirect('index.php'); }
Permission::require('locations.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';
    $name = Sanitize::string($_POST['name'] ?? '', 120);
    $addr = Sanitize::string($_POST['address'] ?? '', 255);
    if ($action === 'create')      { [$ok,$e] = LocationModel::create($name, $addr); }
    elseif ($action === 'update')  { [$ok,$e] = LocationModel::update((int)$_POST['id'], $name, $addr, isset($_POST['is_active'])); }
    elseif ($action === 'delete')  { [$ok,$e] = LocationModel::delete((int)$_POST['id']); }
    else { $ok = false; $e = 'Unknown action.'; }
    $ok ? Flash::success('Saved.') : Flash::error($e);
    redirect('locations.php');
}

$locations = LocationModel::overview();
$products  = array_slice(ProductModel::allActive(), 0, 60); // matrix cap for readability
$activeLocs = LocationModel::all(null, true);

ob_start(); ?>
<div class="max-w-5xl mx-auto" x-data="{ addOpen:false, editing:null }">
  <div class="flex items-center justify-between mb-5">
    <div><h1 class="text-lg font-semibold text-slate-900">Locations</h1><p class="text-sm text-slate-500">Your warehouses and stores. Stock is tracked per location.</p></div>
    <button @click="addOpen=!addOpen" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">+ Add location</button>
  </div>

  <div x-show="addOpen" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <form method="POST" class="grid sm:grid-cols-3 gap-3 items-end">
      <?= CSRF::field() ?><input type="hidden" name="action" value="create">
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Name *</label><input name="name" required maxlength="120" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm" placeholder="e.g. Ikeja Store"></div>
      <div class="sm:col-span-1"><label class="block text-xs font-medium text-slate-600 mb-1">Address</label><input name="address" maxlength="255" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Create</button>
    </form>
  </div>

  <!-- Location cards -->
  <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
    <?php foreach ($locations as $loc): ?>
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
      <div class="flex items-start justify-between">
        <div>
          <div class="flex items-center gap-2">
            <h3 class="font-semibold text-slate-800"><?= e($loc['name']) ?></h3>
            <?php if ((int)$loc['is_main'] === 1): ?><span class="px-2 py-0.5 rounded bg-indigo-100 text-indigo-700 text-xs font-medium">Main</span>
            <?php elseif (!$loc['is_active']): ?><span class="px-2 py-0.5 rounded bg-slate-200 text-slate-600 text-xs font-medium">Inactive</span><?php endif; ?>
          </div>
          <p class="text-xs text-slate-400 mt-0.5"><?= e($loc['address'] ?? '') ?: '&nbsp;' ?></p>
        </div>
        <?php if ((int)$loc['is_main'] === 0): ?>
        <button @click="editing = editing===<?= $loc['id'] ?> ? null : <?= $loc['id'] ?>" class="text-xs font-medium text-indigo-600 hover:text-indigo-700">Edit</button>
        <?php endif; ?>
      </div>
      <div class="mt-4 flex items-end justify-between">
        <div><p class="text-xs text-slate-400">On hand</p><p class="text-lg font-bold text-slate-900"><?= number_format($loc['total_qty'], 0) ?></p></div>
        <div class="text-right"><p class="text-xs text-slate-400">Value</p><p class="text-sm font-semibold text-slate-700"><?= CURRENCY_SYMBOL ?><?= Money::format((int)$loc['total_value']) ?></p></div>
      </div>
      <?php if ((int)$loc['is_main'] === 0): ?>
      <div x-show="editing===<?= $loc['id'] ?>" x-cloak class="mt-4 pt-4 border-t border-slate-100">
        <form method="POST" class="space-y-2">
          <?= CSRF::field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= $loc['id'] ?>">
          <input name="name" required value="<?= e($loc['name']) ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm">
          <input name="address" value="<?= e($loc['address'] ?? '') ?>" placeholder="Address" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm">
          <label class="inline-flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" name="is_active" value="1" <?= $loc['is_active'] ? 'checked' : '' ?> class="rounded border-slate-300 text-indigo-600"> Active</label>
          <div class="flex gap-2">
            <button type="submit" class="px-3 py-1.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Save</button>
            <?php if ((float)$loc['total_qty'] <= 0): ?>
            <button type="submit" name="action" value="delete" onclick="return confirm('Delete this location?')" formnovalidate class="px-3 py-1.5 text-red-600 hover:text-red-700 text-sm font-medium">Delete</button>
            <?php endif; ?>
          </div>
        </form>
      </div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- Stock-by-location matrix -->
  <?php if (count($activeLocs) > 1 && $products): ?>
  <h2 class="text-sm font-semibold text-slate-700 mb-2">Stock by location</h2>
  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-x-auto">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
        <?php foreach ($activeLocs as $l): ?><th class="text-right px-4 py-3 font-medium text-slate-600"><?= e($l['name']) ?></th><?php endforeach; ?>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php foreach ($products as $p): ?>
        <tr>
          <td class="px-4 py-2.5 font-medium text-slate-900"><?= e($p['name']) ?></td>
          <?php foreach ($activeLocs as $l): $q = LocationModel::productQtyAt((int)$p['id'], (int)$l['id']); ?>
          <td class="px-4 py-2.5 text-right font-mono <?= $q <= 0 ? 'text-slate-300' : 'text-slate-700' ?>"><?= number_format($q, 0) ?></td>
          <?php endforeach; ?>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="text-xs text-slate-400 mt-2">The Main Location holds whatever isn't assigned to another location. Move stock with <a href="<?= BASE_URL ?>/transfers.php" class="text-indigo-600 hover:underline">Transfers</a>.</p>
  <?php endif; ?>
</div>
<?php
renderView('', ['pageTitle' => 'Locations', 'content' => ob_get_clean()]);
