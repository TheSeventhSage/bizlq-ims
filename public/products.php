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
            'cost_price'       => Sanitize::money($_POST['cost_price'] ?? 0),
            'selling_price'    => Sanitize::money($_POST['selling_price'] ?? 0),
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

$listFilters = [
    'search'      => Sanitize::string($_GET['search'] ?? ''),
    'category_id' => Sanitize::int($_GET['category_id'] ?? 0),
    'sort'        => $_GET['sort'] ?? 'p.name',
    'dir'         => $_GET['dir'] ?? 'asc',
];

// CSV export (backlog B3): same search/category filters as the list.
if (($_GET['export'] ?? '') === 'csv') {
    $rows = ProductModel::exportRows($listFilters);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="products_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Product', 'Category', 'Unit', 'Cost price', 'Selling price', 'Margin %', 'Quantity', 'Reorder level']);
    foreach ($rows as $r) {
        fputcsv($out, [$r['name'], $r['category_name'], $r['unit'], Money::input((int)$r['cost_price']), Money::input((int)$r['selling_price']),
                       $r['margin_pct'], $r['quantity'], $r['reorder_level']]);
    }
    fclose($out);
    exit;
}

$inputCls = 'w-full px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink focus:ring-2 focus:ring-primary focus:border-transparent';
$labelCls = 'block text-sm font-medium text-ink-2 mb-1';

if ($action === 'create' || $action === 'edit') {
    $product = $action === 'edit' ? ProductModel::find($id) : null;
    if ($action === 'edit' && !$product) {
        http_response_code(404);
        require VIEW_PATH . '/errors/404.php';
        exit;
    }
    $pageTitle = $action === 'create' ? 'Add product' : 'Edit product';
    ob_start(); ?>
    <div class="max-w-2xl">
      <a href="<?= BASE_URL ?>/products.php" class="inline-flex items-center gap-1 text-sm font-semibold text-primary-strong hover:text-primary mb-4">
        <?= ui_icon('chevron-r', 'w-4 h-4 rotate-180', 2.2) ?> Back to Products
      </a>
      <div class="bg-surface rounded-2xl border border-line shadow-sm p-6">
        <form method="POST" enctype="multipart/form-data" class="space-y-5">
          <?= CSRF::field() ?>
          <input type="hidden" name="action" value="<?= $action === 'edit' ? 'update' : 'create' ?>">
          <?php if ($action === 'edit'): ?><input type="hidden" name="id" value="<?= $id ?>"><?php endif; ?>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
            <div class="sm:col-span-2">
              <label class="<?= $labelCls ?>">Product name <span class="text-danger">*</span></label>
              <input type="text" name="name" required maxlength="200" value="<?= e($product['name'] ?? '') ?>" class="<?= $inputCls ?>">
            </div>
            <div>
              <label class="<?= $labelCls ?>">Category <span class="text-danger">*</span></label>
              <select name="category_id" required class="<?= $inputCls ?>">
                <option value="">Select a category</option>
                <?php foreach ($categories as $cat): ?>
                <option value="<?= $cat['id'] ?>" <?= ($product['category_id'] ?? '') == $cat['id'] ? 'selected' : '' ?>><?= e($cat['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php if (Tier::feature('tax')): $taxClasses = TaxModel::all(null, true); ?>
            <div>
              <label class="<?= $labelCls ?>">Tax class</label>
              <select name="tax_class_id" class="<?= $inputCls ?>">
                <option value="">Inherit from category</option>
                <?php foreach ($taxClasses as $tc): ?>
                <option value="<?= $tc['id'] ?>" <?= (int)($product['tax_class_id'] ?? 0) === (int)$tc['id'] ? 'selected' : '' ?>>
                  <?= e($tc['name']) ?> (<?= number_format((float)$tc['rate'], 2) ?>%)
                </option>
                <?php endforeach; ?>
              </select>
              <p class="text-xs text-ink-3 mt-1">Overrides the category's class for this product only.</p>
            </div>
            <?php endif; ?>
            <div>
              <label class="<?= $labelCls ?>">Unit</label>
              <input type="text" name="unit" placeholder="e.g. pieces, kg, litres" value="<?= e($product['unit'] ?? 'pieces') ?>" class="<?= $inputCls ?>">
            </div>
            <div>
              <label class="<?= $labelCls ?>">Cost price (<?= CURRENCY_SYMBOL ?>) <span class="text-danger">*</span></label>
              <input type="number" name="cost_price" step="0.01" min="0" required value="<?= isset($product['cost_price']) ? Money::input((int)$product['cost_price']) : '' ?>" class="<?= $inputCls ?>">
            </div>
            <div>
              <label class="<?= $labelCls ?>">Selling price (<?= CURRENCY_SYMBOL ?>) <span class="text-danger">*</span></label>
              <input type="number" name="selling_price" step="0.01" min="0" required value="<?= isset($product['selling_price']) ? Money::input((int)$product['selling_price']) : '' ?>" class="<?= $inputCls ?>">
            </div>
            <?php if ($action === 'create'): ?>
            <div>
              <label class="<?= $labelCls ?>">Initial quantity</label>
              <input type="number" name="initial_quantity" step="0.01" min="0" value="0" class="<?= $inputCls ?>">
            </div>
            <?php else: ?>
            <div class="sm:col-span-2">
              <div class="flex items-start gap-3 bg-info-bg border border-info-border rounded-lg px-4 py-3">
                <span class="text-info shrink-0 mt-0.5"><?= ui_icon('info', 'w-5 h-5', 2) ?></span>
                <div class="text-sm text-info-fg">
                  <p class="font-semibold">Quantity is not edited here.</p>
                  <p class="mt-0.5">
                    Stock is ledger-driven, so changing it needs a recorded adjustment (with a reason) for a proper audit trail.
                    Update it on the <a href="<?= BASE_URL ?>/inventory.php" class="font-semibold underline">Inventory</a> page,
                    or review this product's <a href="<?= BASE_URL ?>/inventory.php?movements=<?= $id ?>" class="font-semibold underline">stock changes</a>.
                  </p>
                </div>
              </div>
            </div>
            <?php endif; ?>
            <div>
              <label class="<?= $labelCls ?>">Reorder level</label>
              <input type="number" name="reorder_level" min="0" value="<?= $product['reorder_level'] ?? 0 ?>" class="<?= $inputCls ?>">
            </div>
            <div class="sm:col-span-2">
              <label class="<?= $labelCls ?>">Product image</label>
              <?php if (!empty($product['image_path'])): ?>
              <img src="<?= BASE_URL ?>/<?= e($product['image_path']) ?>" class="h-16 rounded-lg mb-2 border border-line">
              <?php endif; ?>
              <input type="file" name="image" accept=".jpg,.jpeg,.png,.webp" class="text-sm text-ink-2">
              <p class="text-xs text-ink-3 mt-1">JPG, PNG, WEBP, max 2MB.</p>
            </div>
            <div class="sm:col-span-2">
              <label class="<?= $labelCls ?>">Description</label>
              <textarea name="description" rows="3" maxlength="1000" class="<?= $inputCls ?>"><?= e($product['description'] ?? '') ?></textarea>
            </div>
          </div>
          <div class="flex gap-3 pt-2">
            <?= ui_btn($action === 'create' ? 'Create product' : 'Update product', ['type' => 'submit', 'variant' => 'primary']) ?>
            <?= ui_btn('Cancel', ['href' => BASE_URL . '/products.php', 'variant' => 'ghost']) ?>
          </div>
        </form>
      </div>
    </div>
    <?php
    $content = ob_get_clean();
} else {
    // List view
    $page     = max(1, (int)($_GET['page'] ?? 1));
    $result   = ProductModel::all($listFilters, $page);
    $products = $result['data'];
    $pg       = $result['pagination'];
    $pageTitle = 'Products';
    $keep     = array_filter(['search' => $listFilters['search'], 'category_id' => $listFilters['category_id'] ?: null]);
    $baseUrl  = BASE_URL . '/products.php?' . http_build_query($keep);
    $exportUrl = BASE_URL . '/products.php?export=csv' . ($keep ? '&' . http_build_query($keep) : '');

    ob_start(); ?>
    <?= ui_page_header('Products', [
          'subtitle' => number_format($pg['total']) . ' product' . ($pg['total'] === 1 ? '' : 's') . ' in your catalog.',
          'actions'  => ui_export($exportUrl) . ui_btn('Add product', ['href' => BASE_URL . '/products.php?action=create', 'variant' => 'primary', 'icon' => 'plus']),
    ]) ?>

    <!-- Toolbar -->
    <form class="flex flex-wrap items-center gap-2 mb-4" method="GET">
      <div class="flex items-center gap-2 flex-1 min-w-[200px] px-3 py-2 bg-surface border border-line rounded-lg shadow-sm">
        <?= ui_icon('search', 'w-4 h-4 text-ink-3', 2) ?>
        <input type="text" name="search" value="<?= e($listFilters['search']) ?>" placeholder="Search products..."
               class="flex-1 min-w-0 bg-transparent outline-none text-sm text-ink">
      </div>
      <select name="category_id" class="px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink shadow-sm">
        <option value="">All categories</option>
        <?php foreach ($categories as $cat): ?>
        <option value="<?= $cat['id'] ?>" <?= $listFilters['category_id'] == $cat['id'] ? 'selected' : '' ?>><?= e($cat['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <?= ui_btn('Search', ['type' => 'submit', 'variant' => 'ghost', 'size' => 'sm']) ?>
      <?php if ($listFilters['search'] || $listFilters['category_id']): ?>
      <a href="<?= BASE_URL ?>/products.php" class="px-3 py-1.5 text-ink-3 hover:text-ink text-sm font-semibold">Clear</a>
      <?php endif; ?>
    </form>

    <!-- Table -->
    <div class="bg-surface rounded-2xl border border-line shadow-sm overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full border-collapse min-w-[760px]">
          <?php $th = 'px-4 py-3 text-[11px] font-bold uppercase tracking-wider text-ink-3 bg-surface-2 border-b border-line whitespace-nowrap'; ?>
          <thead>
            <tr>
              <th class="<?= $th ?> text-left">Image</th>
              <th class="<?= $th ?> text-left"><?= sortLink('Name', 'p.name', $listFilters['sort'], $listFilters['dir'], $baseUrl) ?></th>
              <th class="<?= $th ?> text-left"><?= sortLink('Category', 'c.name', $listFilters['sort'], $listFilters['dir'], $baseUrl) ?></th>
              <th class="<?= $th ?> text-right"><?= sortLink('Cost', 'p.cost_price', $listFilters['sort'], $listFilters['dir'], $baseUrl) ?></th>
              <th class="<?= $th ?> text-right"><?= sortLink('Price', 'p.selling_price', $listFilters['sort'], $listFilters['dir'], $baseUrl) ?></th>
              <th class="<?= $th ?> text-right">Margin</th>
              <th class="<?= $th ?> text-right"><?= sortLink('Qty', 'i.quantity', $listFilters['sort'], $listFilters['dir'], $baseUrl) ?></th>
              <th class="<?= $th ?> text-left">Status</th>
              <th class="<?= $th ?> text-right">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($products)): ?>
            <tr><td colspan="9" class="px-4 py-12"><?= ui_empty(['icon' => 'box', 'title' => 'No products found', 'body' => 'Add your first product or clear the filters.']) ?></td></tr>
            <?php else: foreach ($products as $p):
              $tone = $p['quantity'] == 0 ? 'danger' : ($p['quantity'] <= $p['reorder_level'] ? 'warning' : 'success');
              $lbl  = $p['quantity'] == 0 ? 'Out of stock' : ($p['quantity'] <= $p['reorder_level'] ? 'Low' : 'OK');
            ?>
            <tr class="hover:bg-surface-2 border-b border-line last:border-0">
              <td class="px-4 py-3">
                <?php if ($p['image_path']): ?>
                <img src="<?= BASE_URL ?>/<?= e($p['image_path']) ?>" class="w-10 h-10 object-cover rounded-lg border border-line">
                <?php else: ?>
                <div class="w-10 h-10 bg-surface-2 rounded-lg flex items-center justify-center text-ink-3"><?= ui_icon('box', 'w-5 h-5', 1.6) ?></div>
                <?php endif; ?>
              </td>
              <td class="px-4 py-3 text-sm font-semibold text-ink"><?= e($p['name']) ?></td>
              <td class="px-4 py-3 text-sm text-ink-2"><?= e($p['category_name']) ?></td>
              <td class="px-4 py-3 text-right text-sm text-ink-2 mono"><?= money($p['cost_price']) ?></td>
              <td class="px-4 py-3 text-right text-sm font-semibold text-ink mono"><?= money($p['selling_price']) ?></td>
              <td class="px-4 py-3 text-right text-sm text-success-fg mono"><?= number_format($p['margin_pct'], 1) ?>%</td>
              <td class="px-4 py-3 text-right mono"><?= number_format($p['quantity'], 2) ?></td>
              <td class="px-4 py-3"><?= ui_badge($lbl, $tone) ?></td>
              <td class="px-4 py-3 text-right whitespace-nowrap">
                <a href="?action=edit&id=<?= $p['id'] ?>" class="text-primary-strong hover:text-primary text-xs font-semibold mr-3">Edit</a>
                <form method="POST" class="inline" x-data @submit="if (!confirm('Delete this product?')) $event.preventDefault()">
                  <?= CSRF::field() ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= $p['id'] ?>">
                  <button type="submit" class="text-danger hover:brightness-90 text-xs font-semibold">Delete</button>
                </form>
              </td>
            </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
      <?php if ($pg['totalPages'] > 1): ?>
      <div class="px-4 py-3 border-t border-line"><?= paginationHtml($pg, $baseUrl) ?></div>
      <?php endif; ?>
    </div>
    <?php
    $content = ob_get_clean();
}

renderView('', ['pageTitle' => $pageTitle, 'content' => $content]);
