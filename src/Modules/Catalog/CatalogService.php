<?php
declare(strict_types=1);

namespace Ims\Modules\Catalog;

use Bizlq\Core\Database;
use Bizlq\Core\Kernel\{Context, Form, Upload};
use Ims\Modules\Platform\Audit;

// Products and categories; cost needs financials.view to show.
final class CatalogService
{
    public const SORTS = ['name' => 'p.name', 'category' => 'c.name', 'price' => 'p.selling_price', 'cost' => 'p.cost_price', 'stock' => 'quantity', 'reorder' => 'p.reorder_level'];
    private const AUDIT_FIELDS = ['name', 'category_id', 'cost_price', 'selling_price', 'unit', 'reorder_level', 'tax_class_id', 'description', 'image_path', 'track_serials'];

    /** @return array{data:list<array>, pagination:array} */
    public function products(Context $ctx, array $f, int $page, int $perPage = 25): array
    {
        $tid = $ctx->requireBusiness();
        [$where, $params] = $this->filters($tid, $f);
        $sortKey = $f['sort'] ?? 'name';
        if ($sortKey === 'cost' && !$ctx->can('financials.view')) $sortKey = 'name';
        $sort = self::SORTS[$sortKey] ?? 'p.name';
        $dir = ($f['dir'] ?? '') === 'desc' ? 'DESC' : 'ASC';
        $total = (int)Database::fetchValue("SELECT COUNT(*) FROM products p WHERE {$where}", $params);
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        $rows = Database::fetchAll(
            "SELECT p.id, p.name, p.image_path, p.unit, p.reorder_level, p.selling_price, p.cost_price, p.category_id, p.tax_class_id,
                    COALESCE(c.name, 'Uncategorised') AS category_name, COALESCE(i.quantity, 0) AS quantity
             FROM products p LEFT JOIN categories c ON c.id = p.category_id AND c.tenant_id = p.tenant_id
             LEFT JOIN inventory i ON i.product_id = p.id
             WHERE {$where} ORDER BY {$sort} {$dir}, p.id LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, ($page - 1) * $perPage]));
        $money = $ctx->can('financials.view');
        foreach ($rows as &$r) $r = $this->withFigures($r, $money);
        unset($r);
        return ['data' => $rows, 'pagination' => ['page' => $page, 'perPage' => $perPage, 'total' => $total, 'totalPages' => $pages, 'offset' => ($page - 1) * $perPage]];
    }

    /** @return list<array> every matching product, for CSV export */
    public function exportRows(Context $ctx, array $f): array
    {
        $tid = $ctx->requireBusiness();
        [$where, $params] = $this->filters($tid, $f);
        $rows = Database::fetchAll(
            "SELECT p.name, COALESCE(c.name, 'Uncategorised') AS category_name, p.unit, p.selling_price, p.cost_price, COALESCE(i.quantity, 0) AS quantity, p.reorder_level
             FROM products p LEFT JOIN categories c ON c.id = p.category_id AND c.tenant_id = p.tenant_id LEFT JOIN inventory i ON i.product_id = p.id
             WHERE {$where} ORDER BY p.name", $params);
        $money = $ctx->can('financials.view');
        return array_map(fn($r) => $this->withFigures($r, $money), $rows);
    }

    public function product(Context $ctx, int $id): ?array
    {
        $r = Database::fetchOne(
            "SELECT p.id, p.category_id, p.tax_class_id, p.name, p.sku, p.image_path, p.cost_price, p.selling_price, p.unit, p.reorder_level, p.description, p.track_serials,
                    COALESCE(c.name, 'Uncategorised') AS category_name, COALESCE(i.quantity, 0) AS quantity
             FROM products p LEFT JOIN categories c ON c.id = p.category_id AND c.tenant_id = p.tenant_id LEFT JOIN inventory i ON i.product_id = p.id
             WHERE p.id = ? AND p.tenant_id = ? AND p.is_deleted = 0", [$id, $ctx->requireBusiness()]);
        return $r ? $this->withFigures($r, $ctx->can('financials.view')) : null;
    }

    /** @return array{0:bool,1:string|array<string,string>} id as text, or field errors */
    public function saveProduct(Context $ctx, ?int $id, array $in, ?array $image = null, string $ip = ''): array
    {
        $ctx->authorize('products.manage');
        $tid = $ctx->requireBusiness();
        $old = $id !== null ? Database::fetchOne('SELECT * FROM products WHERE id = ? AND tenant_id = ? AND is_deleted = 0', [$id, $tid]) : null;
        if ($id !== null && !$old) return [false, ['name' => 'That product does not exist.']];
        $rules = ['name' => 'required|len:200', 'category_id' => 'required|int|min:1', 'selling_price' => 'required|money|min:0',
                  'unit' => 'required|len:50', 'reorder_level' => 'int|min:0', 'description' => 'len:2000'];
        if ($ctx->can('financials.view') || $id === null) $rules['cost_price'] = 'required|money|min:0';
        if ($id === null) $rules['initial_quantity'] = 'qty';
        $form = Form::check($in, $rules, ['category_id' => 'Category', 'selling_price' => 'Selling price', 'cost_price' => 'Cost price', 'initial_quantity' => 'Opening stock', 'reorder_level' => 'Reorder level']);
        $errors = $form->errors;
        $catId = (int)$form->get('category_id', 0);
        if ($catId && !Database::fetchValue('SELECT 1 FROM categories WHERE id = ? AND tenant_id = ?', [$catId, $tid])) $errors['category_id'] = 'Choose one of your categories.';
        $price = $form->get('selling_price');
        // Changing an existing selling price needs prices.manage.
        if ($old && $price !== null && (int)$price !== (int)$old['selling_price'] && !$ctx->can('prices.manage')) $errors['selling_price'] = 'You may not change selling prices.';
        $cost = array_key_exists('cost_price', $rules) ? $form->get('cost_price') : (int)$old['cost_price'];
        $taxClass = null;
        if ($ctx->feature('tax')) {
            // A missing field keeps the current class, even switched off.
            $taxClass = array_key_exists('tax_class_id', $in) ? ((int)$in['tax_class_id'] ?: null) : ($old['tax_class_id'] ?? null);
            if ($taxClass && !Database::fetchValue('SELECT 1 FROM tax_classes WHERE id = ? AND tenant_id = ?', [(int)$taxClass, $tid])) $errors['tax_class_id'] = 'Choose one of your tax classes.';
        } elseif ($old) {
            $taxClass = $old['tax_class_id'] !== null ? (int)$old['tax_class_id'] : null;
        }
        $imagePath = null;
        if (!$errors && $image && ($image['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            [$name, $why] = Upload::image($image, UPLOAD_PATH, (int)MAX_UPLOAD_SIZE);
            if ($name === null) $errors['image'] = $why; else $imagePath = 'uploads/' . $name;
        }
        if ($errors) return [false, $errors];
        $row = ['category_id' => $catId, 'name' => (string)$form->get('name'), 'cost_price' => (int)$cost, 'selling_price' => (int)$price,
                'unit' => (string)$form->get('unit'), 'reorder_level' => (int)($form->get('reorder_level') ?? 0), 'description' => $form->get('description'), 'tax_class_id' => $taxClass !== null ? (int)$taxClass : null,
                'image_path' => $imagePath ?? ($old['image_path'] ?? null),
                'track_serials' => array_key_exists('track_serials', $in) ? (int)!empty($in['track_serials']) : (int)($old['track_serials'] ?? 0)];
        try {
        $newId = Database::transaction(function () use ($ctx, $tid, $id, $old, $row, $imagePath, $form, $ip) {
            // Locked so a delete cannot remove them meanwhile.
            if (!Database::fetchValue('SELECT id FROM categories WHERE id = ? AND tenant_id = ? FOR UPDATE', [$row['category_id'], $tid])) throw new \DomainException('That category was just removed. Choose another.');
            if ($row['tax_class_id'] !== null && !Database::fetchValue('SELECT id FROM tax_classes WHERE id = ? AND tenant_id = ? FOR UPDATE', [$row['tax_class_id'], $tid])) throw new \DomainException('That tax class was just removed. Choose another.');
            if ($id === null) {
                Database::query('INSERT INTO products (tenant_id, category_id, name, image_path, cost_price, selling_price, unit, reorder_level, description, tax_class_id, track_serials) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                    [$tid, $row['category_id'], $row['name'], $imagePath, $row['cost_price'], $row['selling_price'], $row['unit'], $row['reorder_level'], $row['description'], $row['tax_class_id'], $row['track_serials']]);
                $id = (int)Database::lastInsertId();
                // Opening stock is posted through the stock ledger.
                \InventoryModel::postCount($id, (float)($form->get('initial_quantity') ?? 0), 'adjustment', null, 'Initial stock on product creation', $tid);
                Audit::record($ctx, 'product.create', 'product', $id, null, array_intersect_key($row, array_flip(self::AUDIT_FIELDS)), $ip);
            } else {
                Database::query('UPDATE products SET category_id = ?, name = ?, cost_price = ?, selling_price = ?, unit = ?, reorder_level = ?, description = ?, tax_class_id = ?, track_serials = ?'
                    . ($imagePath !== null ? ', image_path = ?' : '') . ' WHERE id = ? AND tenant_id = ?',
                    array_merge([$row['category_id'], $row['name'], $row['cost_price'], $row['selling_price'], $row['unit'], $row['reorder_level'], $row['description'], $row['tax_class_id'], $row['track_serials']],
                        $imagePath !== null ? [$imagePath] : [], [$id, $tid]));
                Audit::record($ctx, 'product.update', 'product', $id, array_intersect_key($old, array_flip(self::AUDIT_FIELDS)), array_intersect_key($row, array_flip(self::AUDIT_FIELDS)), $ip);
            }
            return $id;
        }, retry: true);
        } catch (\DomainException $e) {
            if ($imagePath !== null) @unlink(UPLOAD_PATH . '/' . basename($imagePath));
            return [false, ['category_id' => $e->getMessage()]];
        }
        if ($imagePath !== null && !empty($old['image_path']) && $old['image_path'] !== $imagePath) @unlink(UPLOAD_PATH . '/' . basename((string)$old['image_path']));
        return [true, (string)$newId];
    }

    /** @return array{0:bool,1:string} */
    public function deleteProduct(Context $ctx, int $id, string $ip = ''): array
    {
        $ctx->authorize('products.manage');
        $tid = $ctx->requireBusiness();
        $old = Database::fetchOne('SELECT * FROM products WHERE id = ? AND tenant_id = ? AND is_deleted = 0', [$id, $tid]);
        if (!$old) return [false, 'That product does not exist.'];
        Database::transaction(function () use ($ctx, $id, $tid, $old, $ip) {
            Database::query('UPDATE products SET is_deleted = 1 WHERE id = ? AND tenant_id = ?', [$id, $tid]);
            Audit::record($ctx, 'product.delete', 'product', $id, array_intersect_key($old, array_flip(self::AUDIT_FIELDS)), null, $ip);
        });
        return [true, ''];
    }

    /** @return list<array> categories with product counts */
    public function categories(Context $ctx): array
    {
        return Database::fetchAll(
            'SELECT c.id, c.name, c.description, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id AND p.tenant_id = c.tenant_id AND p.is_deleted = 0) AS products
             FROM categories c WHERE c.tenant_id = ? ORDER BY c.name', [$ctx->requireBusiness()]);
    }

    /** @return array{0:bool,1:string} */
    public function saveCategory(Context $ctx, ?int $id, string $name, string $description, string $ip = ''): array
    {
        $ctx->authorize('products.manage');
        $tid = $ctx->requireBusiness();
        $name = trim($name); $description = trim($description);
        if ($name === '' || mb_strlen($name) > 100) return [false, 'Give the category a name (up to 100 characters).'];
        if (mb_strlen($description) > 500) return [false, 'The description can be up to 500 characters.'];
        if ((int)Database::fetchValue('SELECT COUNT(*) FROM categories WHERE tenant_id = ? AND name = ? AND id <> ?', [$tid, $name, $id ?? 0])) return [false, 'Another category already uses that name.'];
        $old = $id !== null ? Database::fetchOne('SELECT * FROM categories WHERE id = ? AND tenant_id = ?', [$id, $tid]) : null;
        if ($id !== null && !$old) return [false, 'That category does not exist.'];
        Database::transaction(function () use ($ctx, $tid, $id, $old, $name, $description, $ip) {
            if ($id === null) {
                Database::query('INSERT INTO categories (tenant_id, name, description) VALUES (?, ?, ?)', [$tid, $name, $description ?: null]);
                Audit::record($ctx, 'category.create', 'category', (int)Database::lastInsertId(), null, ['name' => $name], $ip);
            } else {
                Database::query('UPDATE categories SET name = ?, description = ? WHERE id = ? AND tenant_id = ?', [$name, $description ?: null, $id, $tid]);
                Audit::record($ctx, 'category.update', 'category', $id, ['name' => $old['name'], 'description' => $old['description']], ['name' => $name, 'description' => $description ?: null], $ip);
            }
        }, retry: true);
        return [true, ''];
    }

    /** @return array{0:bool,1:string} */
    public function deleteCategory(Context $ctx, int $id, string $ip = ''): array
    {
        $ctx->authorize('products.manage');
        $tid = $ctx->requireBusiness();
        $old = Database::fetchOne('SELECT * FROM categories WHERE id = ? AND tenant_id = ?', [$id, $tid]);
        if (!$old) return [false, 'That category does not exist.'];
        return Database::transaction(function () use ($ctx, $id, $tid, $old, $ip) {
            Database::fetchValue('SELECT id FROM categories WHERE id = ? AND tenant_id = ? FOR UPDATE', [$id, $tid]);
            $n = (int)Database::fetchValue('SELECT COUNT(*) FROM products WHERE category_id = ? AND tenant_id = ? AND is_deleted = 0', [$id, $tid]);
            if ($n > 0) return [false, "This category still has {$n} product(s). Move them to another category first."];
            $gone = (int)Database::fetchValue('SELECT COUNT(*) FROM products WHERE category_id = ? AND tenant_id = ?', [$id, $tid]);
            if ($gone > 0) return [false, 'Removed products still point at this category, so it is kept for their history.'];
            Database::query('DELETE FROM categories WHERE id = ? AND tenant_id = ?', [$id, $tid]);
            Audit::record($ctx, 'category.delete', 'category', $id, ['name' => $old['name']], null, $ip);
            return [true, ''];
        });
    }

    /** @return list<array{id:int,name:string}> */
    public function categoryOptions(Context $ctx): array
    {
        return Database::fetchAll('SELECT id, name FROM categories WHERE tenant_id = ? ORDER BY name', [$ctx->requireBusiness()]);
    }

    /** @return list<array{id:int,name:string,rate:string}> */
    public function taxOptions(Context $ctx, ?int $current = null): array
    {
        return $ctx->feature('tax') ? Database::fetchAll('SELECT id, name, rate FROM tax_classes WHERE tenant_id = ? AND (is_active = 1 OR id = ?) ORDER BY name', [$ctx->requireBusiness(), $current ?? 0]) : [];
    }

    // Margin is over selling price, markup over cost.
    private function withFigures(array $r, bool $money): array
    {
        $sell = (int)$r['selling_price']; $cost = (int)$r['cost_price'];
        if ($money) {
            $r['margin_pct'] = $sell > 0 ? round(($sell - $cost) * 100 / $sell, 2) : null;
            $r['markup_pct'] = $cost > 0 ? round(($sell - $cost) * 100 / $cost, 2) : null;
            $r['stock_value'] = (int)round((float)$r['quantity'] * $cost);
        } else {
            unset($r['cost_price']);
        }
        return $r;
    }

    /** @return array{0:string,1:list<mixed>} */
    private function filters(int $tid, array $f): array
    {
        $where = ['p.tenant_id = ?', 'p.is_deleted = 0'];
        $params = [$tid];
        $q = trim((string)($f['search'] ?? ''));
        if ($q !== '') { $where[] = '(p.name LIKE ? OR p.sku = ?)'; $params[] = '%' . addcslashes($q, '%_\\') . '%'; $params[] = $q; }
        $cat = (int)($f['category_id'] ?? 0);
        if ($cat > 0) { $where[] = 'p.category_id = ?'; $params[] = $cat; }
        return [implode(' AND ', $where), $params];
    }
}
