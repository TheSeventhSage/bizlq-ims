<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $postAction = $_POST['action'] ?? '';
    $id         = Sanitize::int($_POST['id'] ?? 0);

    if ($postAction === 'create') {
        $name = Sanitize::string($_POST['name'] ?? '', 100);
        $desc = Sanitize::string($_POST['description'] ?? '');
        if (!$name) { Flash::error('Name is required.'); }
        elseif (CategoryModel::nameExists($name)) { Flash::error('Category name already exists.'); }
        else { CategoryModel::create($name, $desc); Flash::success('Category created.'); }
        redirect('categories.php');
    }
    if ($postAction === 'update') {
        $name = Sanitize::string($_POST['name'] ?? '', 100);
        $desc = Sanitize::string($_POST['description'] ?? '');
        if (!$name) { Flash::error('Name is required.'); }
        elseif (CategoryModel::nameExists($name, $id)) { Flash::error('Name already taken.'); }
        else { CategoryModel::update($id, $name, $desc); Flash::success('Category updated.'); }
        redirect('categories.php');
    }
    if ($postAction === 'delete') {
        $ok = CategoryModel::delete($id);
        $ok ? Flash::success('Category deleted.') : Flash::error('Cannot delete — products are assigned to this category.');
        redirect('categories.php');
    }
}

$page   = max(1,(int)($_GET['page']??1));
$sort   = $_GET['sort'] ?? 'name';
$dir    = $_GET['dir']  ?? 'asc';
$result = CategoryModel::all($sort, $dir, $page);
$cats   = $result['data'];
$pg     = $result['pagination'];
$editId = (int)($_GET['edit'] ?? 0);
$editCat = $editId ? CategoryModel::find($editId) : null;
if ($editId && !$editCat) {
    http_response_code(404);
    require VIEW_PATH . '/errors/404.php';
    exit;
}
$baseUrl = BASE_URL . '/categories.php?';


ob_start(); ?>
<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">

  <!-- Form panel -->
  <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-5">
    <h2 class="text-sm font-semibold text-slate-800 mb-4">
      <?= $editCat ? 'Edit Category' : 'New Category' ?>
    </h2>
    <form method="POST" class="space-y-4">
      <?= CSRF::field() ?>
      <input type="hidden" name="action" value="<?= $editCat ? 'update' : 'create' ?>">
      <?php if ($editCat): ?><input type="hidden" name="id" value="<?= $editCat['id'] ?>"><?php endif; ?>
      <div>
        <label class="block text-xs font-medium text-slate-700 mb-1">Name *</label>
        <input type="text" name="name" required maxlength="100"
               value="<?= e($editCat['name'] ?? '') ?>"
               class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
      </div>
      <div>
        <label class="block text-xs font-medium text-slate-700 mb-1">Description</label>
        <textarea name="description" rows="3" maxlength="1000"
                  class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"><?= e($editCat['description'] ?? '') ?></textarea>
      </div>
      <div class="flex gap-2">
        <button type="submit" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-medium">
          <?= $editCat ? 'Update' : 'Create' ?>
        </button>
        <?php if ($editCat): ?>
        <a href="<?= BASE_URL ?>/categories.php" class="px-4 py-2 border border-slate-300 rounded-lg text-sm hover:bg-slate-50">Cancel</a>
        <?php endif; ?>
      </div>
    </form>
  </div>

  <!-- Table -->
  <div class="lg:col-span-2 bg-white rounded-xl border border-slate-100 shadow-sm overflow-hidden">
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-slate-50 border-b border-slate-200">
          <tr>
            <th class="text-left px-4 py-3 font-medium text-slate-600">
              <?= sortLink('Name','name',$sort,$dir,$baseUrl) ?>
            </th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Description</th>
            <th class="text-center px-4 py-3 font-medium text-slate-600">Products</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Actions</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <?php if (empty($cats)): ?>
          <tr><td colspan="4" class="px-4 py-10 text-center text-slate-400">No categories yet.</td></tr>
          <?php else: foreach ($cats as $cat): ?>
          <tr class="hover:bg-slate-50">
            <td class="px-4 py-3 font-medium text-slate-900"><?= e($cat['name']) ?></td>
            <td class="px-4 py-3 text-slate-500"><?= e(mb_strimwidth($cat['description'] ?? '', 0, 60, '…')) ?></td>
            <td class="px-4 py-3 text-center">
              <span class="px-2 py-0.5 bg-blue-100 text-blue-700 rounded text-xs"><?= $cat['product_count'] ?></span>
            </td>
            <td class="px-4 py-3 text-right">
              <a href="?edit=<?= $cat['id'] ?>" class="text-blue-600 hover:underline text-xs mr-3">Edit</a>
              <?php if ($cat['product_count'] == 0): ?>
              <form method="POST" class="inline" onsubmit="return confirm('Delete this category?')">
                <?= CSRF::field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $cat['id'] ?>">
                <button class="text-red-500 hover:underline text-xs">Delete</button>
              </form>
              <?php else: ?>
              <span class="text-slate-300 text-xs">Delete</span>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <?php if ($pg['totalPages'] > 1): ?>
    <div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($pg, $baseUrl) ?></div>
    <?php endif; ?>
  </div>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Categories', 'content' => $content]);
