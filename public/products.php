<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$action = $_GET['action'] ?? 'list';
$id     = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

// ── HANDLE FORM POSTS ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $postAction = $_POST['action'] ?? '';

    if ($postAction === 'create' || $postAction === 'update') {
        $data = [
            'category_id'      => Sanitize::int($_POST['category_id'] ?? 0),
            'name'             => Sanitize::string($_POST['name'] ?? '', 200),
            'cost_price'       => Sanitize::decimal($_POST['cost_price'] ?? 0),
            'selling_price'    => Sanitize::decimal($_POST['selling_price'] ?? 0),
            'unit'             => Sanitize::string($_POST['unit'] ?? 'pieces', 50),
            'reorder_level'    => Sanitize::int($_POST['reorder_level'] ?? 0),
            'description'      => Sanitize::string($_POST['description'] ?? ''),
            'initial_quantity' => Sanitize::decimal($_POST['initial_quantity'] ?? 0),
        ];

        $errors = [];
        if (!$data['name'])         $errors[] = 'Product name is required.';
        if (!$data['category_id'])  $errors[] = 'Category is required.';
        if ($data['cost_price'] < 0)    $errors[] = 'Cost price cannot be negative.';
        if ($data['selling_price'] < 0) $errors[] = 'Selling price cannot be negative.';

        // Handle image upload
        if (!empty($_FILES['image']['name'])) {
            $imgPath = ProductModel::uploadImage($_FILES['image']);
            if ($imgPath === null) {
                $errors[] = 'Image upload failed. Use JPG/PNG/WEBP under 2MB.';
            } else {
                $data['image_path'] = $imgPath;
            }
        }

        // FR-TAX-02: the per-product tax class override. Applied alongside the product save
        // rather than inside ProductModel, so the SMB product path is untouched (INV-1).
        $taxClassId = Tier::feature('tax') ? (Sanitize::int($_POST['tax_class_id'] ?? 0) ?: null) : null;

        if ($errors) {
            Flash::error(implode(' ', $errors));
        } elseif ($postAction === 'create') {
            $newId = ProductModel::create($data);
            if (Tier::feature('tax') && $newId) TaxModel::setProductClass((int)$newId, $taxClassId);
            Flash::success('Product created successfully.');
            redirect('products.php');
        } else {
            ProductModel::update($id, $data);
            if (Tier::feature('tax')) TaxModel::setProductClass($id, $taxClassId);
            Flash::success('Product updated.');
            redirect('products.php');
        }
    }

    if ($postAction === 'delete') {
        ProductModel::softDelete($id);
        Flash::success('Product removed.');
        redirect('products.php');
    }
}

// ── VIEWS ──────────────────────────────────────────────────────────────────────
$categories = CategoryModel::allSimple();

if ($action === 'create' || $action === 'edit') {
    $product = $action === 'edit' ? ProductModel::find($id) : null;
    if ($action === 'edit' && !$product) {
        http_response_code(404);
        require VIEW_PATH . '/errors/404.php';
        exit;
    }
    $pageTitle = $action === 'create' ? 'Add Product' : 'Edit Product';
    ob_start(); ?>
    <div class="max-w-2xl">
      <a href="<?= BASE_URL ?>/products.php" class="text-sm text-blue-600 hover:underline mb-4 inline-block">← Back to Products</a>
      <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-6">
        <form method="POST" enctype="multipart/form-data" class="space-y-5">
          <?= CSRF::field() ?>
          <input type="hidden" name="action" value="<?= $action === 'edit' ? 'update' : 'create' ?>">
          <?php if ($action === 'edit'): ?><input type="hidden" name="id" value="<?= $id ?>"><?php endif; ?>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
            <div class="sm:col-span-2">
              <label class="block text-sm font-medium text-slate-700 mb-1">Product Name *</label>
              <input type="text" name="name" required maxlength="200"
                     value="<?= e($product['name'] ?? '') ?>"
                     class="w-full px-3 py-2 border border-slate-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent text-sm">
            </div>
            <div>
              <label class="block text-sm font-medium text-slate-700 mb-1">Category *</label>
              <select name="category_id" required class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
                <option value="">— Select —</option>
                <?php foreach ($categories as $cat): ?>
                <option value="<?= $cat['id'] ?>" <?= ($product['category_id'] ?? '') == $cat['id'] ? 'selected' : '' ?>>
                  <?= e($cat['name']) ?>
                </option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php if (Tier::feature('tax')): $taxClasses = TaxModel::all(null, true); ?>
            <div>
              <label class="block text-sm font-medium text-slate-700 mb-1">Tax class</label>
              <select name="tax_class_id" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
                <option value="">Inherit from category</option>
                <?php foreach ($taxClasses as $tc): ?>
                <option value="<?= $tc['id'] ?>" <?= (int)($product['tax_class_id'] ?? 0) === (int)$tc['id'] ? 'selected' : '' ?>>
                  <?= e($tc['name']) ?> (<?= number_format((float)$tc['rate'], 2) ?>%)
                </option>
                <?php endforeach; ?>
              </select>
              <p class="text-xs text-slate-400 mt-1">Overrides the category's class for this product only.</p>
            </div>
            <?php endif; ?>
            <div>
              <label class="block text-sm font-medium text-slate-700 mb-1">Unit</label>
              <input type="text" name="unit" placeholder="e.g. pieces, kg, litres"
                     value="<?= e($product['unit'] ?? 'pieces') ?>"
                     class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
            </div>
            <div>
              <label class="block text-sm font-medium text-slate-700 mb-1">Cost Price (<?= CURRENCY_SYMBOL ?>) *</label>
              <input type="number" name="cost_price" step="0.01" min="0" required
                     value="<?= $product['cost_price'] ?? '' ?>"
                     class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
            </div>
            <div>
              <label class="block text-sm font-medium text-slate-700 mb-1">Selling Price (<?= CURRENCY_SYMBOL ?>) *</label>
              <input type="number" name="selling_price" step="0.01" min="0" required
                     value="<?= $product['selling_price'] ?? '' ?>"
                     class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
            </div>
            <?php if ($action === 'create'): ?>
            <div>
              <label class="block text-sm font-medium text-slate-700 mb-1">Initial Quantity</label>
              <input type="number" name="initial_quantity" step="0.01" min="0" value="0"
                     class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
            </div>
            <?php else: ?>
            <div class="sm:col-span-2">
              <div class="flex items-start gap-3 bg-blue-50 border border-blue-200 rounded-lg px-4 py-3">
                <svg class="w-5 h-5 text-blue-500 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <div class="text-sm text-blue-800">
                  <p class="font-medium">Quantity is not edited here.</p>
                  <p class="text-blue-700 mt-0.5">
                    Stock is ledger-driven, so changing it requires a recorded adjustment (with a reason) for a proper audit trail.
                    Update it on the
                    <a href="<?= BASE_URL ?>/inventory.php" class="font-semibold underline hover:text-blue-900">Inventory</a>
                    page, or review this product's
                    <a href="<?= BASE_URL ?>/inventory.php?movements=<?= $id ?>" class="font-semibold underline hover:text-blue-900">stock movement history</a>.
                  </p>
                </div>
              </div>
            </div>
            <?php endif; ?>
            <div>
              <label class="block text-sm font-medium text-slate-700 mb-1">Reorder Level</label>
              <input type="number" name="reorder_level" min="0" value="<?= $product['reorder_level'] ?? 0 ?>"
                     class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
            </div>
            <div class="sm:col-span-2">
              <label class="block text-sm font-medium text-slate-700 mb-1">Product Image</label>
              <?php if (!empty($product['image_path'])): ?>
              <img src="<?= BASE_URL ?>/<?= e($product['image_path']) ?>" class="h-16 rounded mb-2">
              <?php endif; ?>
              <input type="file" name="image" accept=".jpg,.jpeg,.png,.webp"
                     class="text-sm text-slate-600">
              <p class="text-xs text-slate-400 mt-1">JPG, PNG, WEBP — max 2MB</p>
            </div>
            <div class="sm:col-span-2">
              <label class="block text-sm font-medium text-slate-700 mb-1">Description</label>
              <textarea name="description" rows="3" maxlength="1000"
                        class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"><?= e($product['description'] ?? '') ?></textarea>
            </div>
          </div>
          <div class="flex gap-3 pt-2">
            <button type="submit"
                    class="px-5 py-2 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg text-sm">
              <?= $action === 'create' ? 'Create Product' : 'Update Product' ?>
            </button>
            <a href="<?= BASE_URL ?>/products.php" class="px-5 py-2 border border-slate-300 rounded-lg text-sm hover:bg-slate-50">Cancel</a>
          </div>
        </form>
      </div>
    </div>
    <?php
    $content = ob_get_clean();
} else {
    // List view
    $page     = max(1, (int)($_GET['page'] ?? 1));
    $filters  = [
        'search'      => Sanitize::string($_GET['search'] ?? ''),
        'category_id' => Sanitize::int($_GET['category_id'] ?? 0),
        'sort'        => $_GET['sort'] ?? 'p.name',
        'dir'         => $_GET['dir'] ?? 'asc',
    ];
    $result   = ProductModel::all($filters, $page);
    $products = $result['data'];
    $pg       = $result['pagination'];
    $pageTitle = 'Products';
    $baseUrl  = BASE_URL . '/products.php?' . http_build_query(array_filter([
        'search'      => $filters['search'],
        'category_id' => $filters['category_id'],
    ]));

    ob_start(); ?>
    <!-- Toolbar -->
    <div class="flex flex-wrap gap-3 mb-5">
      <form class="flex gap-2 flex-1 min-w-0" method="GET">
        <input type="text" name="search" placeholder="Search products…" value="<?= e($filters['search']) ?>"
               class="flex-1 px-3 py-2 border border-slate-300 rounded-lg text-sm min-w-0">
        <select name="category_id" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
          <option value="">All Categories</option>
          <?php foreach ($categories as $cat): ?>
          <option value="<?= $cat['id'] ?>" <?= $filters['category_id'] == $cat['id'] ? 'selected' : '' ?>>
            <?= e($cat['name']) ?>
          </option>
          <?php endforeach; ?>
        </select>
        <button type="submit" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 rounded-lg text-sm">Filter</button>
        <?php if ($filters['search'] || $filters['category_id']): ?>
        <a href="<?= BASE_URL ?>/products.php" class="px-4 py-2 text-slate-500 hover:text-slate-700 text-sm">Clear</a>
        <?php endif; ?>
      </form>
      <a href="<?= BASE_URL ?>/products.php?action=create"
         class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-medium whitespace-nowrap">
        + Add Product
      </a>
    </div>

    <!-- Table -->
    <div class="bg-white rounded-xl border border-slate-100 shadow-sm overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-slate-50 border-b border-slate-200">
            <tr>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Image</th>
              <th class="text-left px-4 py-3 font-medium text-slate-600"><?= sortLink('Name','p.name',$filters['sort'],$filters['dir'],$baseUrl) ?></th>
              <th class="text-left px-4 py-3 font-medium text-slate-600"><?= sortLink('Category','c.name',$filters['sort'],$filters['dir'],$baseUrl) ?></th>
              <th class="text-right px-4 py-3 font-medium text-slate-600"><?= sortLink('Cost','p.cost_price',$filters['sort'],$filters['dir'],$baseUrl) ?></th>
              <th class="text-right px-4 py-3 font-medium text-slate-600"><?= sortLink('Price','p.selling_price',$filters['sort'],$filters['dir'],$baseUrl) ?></th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Margin</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600"><?= sortLink('Qty','i.quantity',$filters['sort'],$filters['dir'],$baseUrl) ?></th>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Actions</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php if (empty($products)): ?>
            <tr><td colspan="9" class="px-4 py-10 text-center text-slate-400">No products found.</td></tr>
            <?php else: foreach ($products as $p): ?>
            <tr class="hover:bg-slate-50">
              <td class="px-4 py-3">
                <?php if ($p['image_path']): ?>
                <img src="<?= BASE_URL ?>/<?= e($p['image_path']) ?>" class="w-10 h-10 object-cover rounded-lg">
                <?php else: ?>
                <div class="w-10 h-10 bg-slate-100 rounded-lg flex items-center justify-center text-slate-400 text-xs">—</div>
                <?php endif; ?>
              </td>
              <td class="px-4 py-3 font-medium text-slate-900"><?= e($p['name']) ?></td>
              <td class="px-4 py-3 text-slate-600"><?= e($p['category_name']) ?></td>
              <td class="px-4 py-3 text-right text-slate-600"><?= money($p['cost_price']) ?></td>
              <td class="px-4 py-3 text-right font-medium"><?= money($p['selling_price']) ?></td>
              <td class="px-4 py-3 text-right text-green-700"><?= number_format($p['margin_pct'], 1) ?>%</td>
              <td class="px-4 py-3 text-right font-mono"><?= number_format($p['quantity'], 2) ?></td>
              <td class="px-4 py-3">
                <?php if ($p['quantity'] == 0): ?>
                <span class="px-2 py-0.5 bg-red-100 text-red-700 rounded text-xs font-medium">Out of Stock</span>
                <?php elseif ($p['quantity'] <= $p['reorder_level']): ?>
                <span class="px-2 py-0.5 bg-amber-100 text-amber-700 rounded text-xs font-medium">Low</span>
                <?php else: ?>
                <span class="px-2 py-0.5 bg-green-100 text-green-700 rounded text-xs font-medium">OK</span>
                <?php endif; ?>
              </td>
              <td class="px-4 py-3 text-right">
                <a href="?action=edit&id=<?= $p['id'] ?>" class="text-blue-600 hover:underline text-xs mr-3">Edit</a>
                <form method="POST" class="inline" onsubmit="return confirm('Delete this product?')">
                  <?= CSRF::field() ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= $p['id'] ?>">
                  <button type="submit" class="text-red-500 hover:underline text-xs">Delete</button>
                </form>
              </td>
            </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
      <?php if ($pg['totalPages'] > 1): ?>
      <div class="px-4 py-3 border-t border-slate-100">
        <?= paginationHtml($pg, $baseUrl) ?>
      </div>
      <?php endif; ?>
    </div>
    <?php
    $content = ob_get_clean();
}

renderView('', ['pageTitle' => $pageTitle, 'content' => $content]);
