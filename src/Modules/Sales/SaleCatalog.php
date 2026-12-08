<?php
declare(strict_types=1);

namespace Ims\Modules\Sales;

use Bizlq\Core\Database;
use Ims\Modules\Stock\{Qty, Stock};

// Sale screen product search; never loads every product.
final class SaleCatalog
{
    public const LIMIT = 40;

    /** @return list<array<string,mixed>> */
    public static function search(int $tid, string $q, int $categoryId, ?int $locationId, array $opt): array
    {
        $q = trim(mb_substr($q, 0, 100));
        $where = ['p.tenant_id = ?', 'p.is_deleted = 0'];
        $args = [$tid];
        if ($categoryId > 0) { $where[] = 'p.category_id = ?'; $args[] = $categoryId; }
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = '(p.name LIKE ? OR p.sku = ?)';
            array_push($args, $like, $q);
        }
        if ($q === '' && $categoryId === 0) {
            $top = array_map('intval', array_column(Database::fetchAll(
                "SELECT si.product_id FROM sale_items si JOIN sales s ON s.id = si.sale_id
                  WHERE s.tenant_id = ? AND s.status = 'completed' AND s.sale_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                  GROUP BY si.product_id ORDER BY COUNT(*) DESC LIMIT " . self::LIMIT, [$tid]), 'product_id'));
            $rows = $top ? self::rows($where, $args, 'FIELD(p.id,' . implode(',', $top) . ')', $top) : [];
            if (count($rows) < self::LIMIT) {
                $more = self::rows(array_merge($where, $top ? ['p.id NOT IN (' . implode(',', $top) . ')'] : []), $args, 'p.name', [], self::LIMIT - count($rows));
                $rows = array_merge($rows, $more);
            }
        } else {
            $order = 'p.name';
            if ($q !== '') { $order = '(p.name LIKE ?) DESC, p.name'; $args[] = addcslashes($q, '%_\\') . '%'; }
            $rows = self::rows($where, $args, $order, []);
        }
        return self::shape($tid, $rows, $locationId, $opt);
    }

    /** @return list<array<string,mixed>> */
    public static function byIds(int $tid, array $ids, ?int $locationId, array $opt): array
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, 200);
        if (!$ids) return [];
        $rows = Database::fetchAll(
            'SELECT p.id, p.name, p.unit, p.sku, p.image_path, p.selling_price, p.cost_price, p.category_id, p.track_serials, COALESCE(i.quantity, 0) AS quantity
               FROM products p LEFT JOIN inventory i ON i.product_id = p.id AND i.tenant_id = p.tenant_id
              WHERE p.tenant_id = ? AND p.is_deleted = 0 AND p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', array_merge([$tid], $ids));
        return self::shape($tid, $rows, $locationId, $opt);
    }

    private static function rows(array $where, array $args, string $order, array $only, int $limit = self::LIMIT): array
    {
        if ($only) $where[] = 'p.id IN (' . implode(',', array_map('intval', $only)) . ')';
        return Database::fetchAll(
            'SELECT p.id, p.name, p.unit, p.sku, p.image_path, p.selling_price, p.cost_price, p.category_id, p.track_serials, COALESCE(i.quantity, 0) AS quantity
               FROM products p LEFT JOIN inventory i ON i.product_id = p.id AND i.tenant_id = p.tenant_id
              WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $order . ' LIMIT ' . max(1, $limit), $args);
    }

    private static function shape(int $tid, array $rows, ?int $locationId, array $opt): array
    {
        $uoms = [];
        if (!empty($opt['uom']) && $rows) {
            $ids = array_map(fn($r) => (int)$r['id'], $rows);
            foreach (Database::fetchAll('SELECT id, product_id, name, factor FROM product_uoms WHERE tenant_id = ? AND product_id IN (' . implode(',', $ids) . ') ORDER BY factor', [$tid]) as $u) {
                $uoms[(int)$u['product_id']][] = ['id' => (int)$u['id'], 'name' => $u['name'], 'factor' => (float)$u['factor']];
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $pid = (int)$r['id'];
            $qty = $locationId ? Qty::float(Stock::onHandAt($tid, $pid, $locationId)) : (float)$r['quantity'];
            $out[] = [
                'id' => $pid, 'name' => $r['name'], 'unit' => $r['unit'], 'sku' => $r['sku'], 'cat' => (int)$r['category_id'],
                'img' => $r['image_path'] ?: null,
                'price' => (int)$r['selling_price'], 'cost' => !empty($opt['money']) ? (int)$r['cost_price'] : 0, 'qty' => $qty,
                'rate' => !empty($opt['tax']) ? (float)\Ims\Modules\Tax\TaxService::resolve($tid, $pid)['rate'] : 0.0,
                'uoms' => $uoms[$pid] ?? [],
                'sn' => (int)$r['track_serials'] === 1,
            ];
        }
        return $out;
    }
}
