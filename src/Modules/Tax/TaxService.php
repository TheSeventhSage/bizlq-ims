<?php
declare(strict_types=1);

namespace Ims\Modules\Tax;

use Bizlq\Core\Database;
use Bizlq\Core\Kernel\Context;
use Ims\Modules\Platform\Audit;

// Tax classes for one business: kinds, rates, one default, audited.
final class TaxService
{
    public const KINDS = ['standard' => 'Standard (VAT charged)', 'zero_rated' => 'Zero-rated (0%, input VAT recoverable)', 'exempt' => 'Exempt (outside VAT)'];

    /** @return list<array> classes with how many products and categories use each */
    /** @return array{rate:float, kind:string, class_id:?int} product, then category, then default class */
    public static function resolve(int $businessId, int $productId): array
    {
        $row = Database::fetchOne(
            "SELECT COALESCE(pt.id, ct.id, dt.id) AS class_id, COALESCE(pt.rate, ct.rate, dt.rate, 0) AS rate, COALESCE(pt.kind, ct.kind, dt.kind, 'standard') AS kind
               FROM products p
               LEFT JOIN tax_classes pt ON pt.id = p.tax_class_id AND pt.is_active = 1
               LEFT JOIN categories c ON c.id = p.category_id AND c.tenant_id = p.tenant_id
               LEFT JOIN tax_classes ct ON ct.id = c.tax_class_id AND ct.is_active = 1
               LEFT JOIN tax_classes dt ON dt.tenant_id = p.tenant_id AND dt.is_default = 1 AND dt.is_active = 1
              WHERE p.id = ? AND p.tenant_id = ?", [$productId, $businessId]);
        if (!$row || $row['class_id'] === null) return ['rate' => 0.0, 'kind' => 'none', 'class_id' => null];
        return ['rate' => $row['kind'] === 'standard' ? round((float)$row['rate'], 2) : 0.0, 'kind' => (string)$row['kind'], 'class_id' => (int)$row['class_id']];
    }

    public function all(Context $ctx): array
    {
        return Database::fetchAll(
            'SELECT t.*, (SELECT COUNT(*) FROM products p WHERE p.tax_class_id = t.id AND p.tenant_id = t.tenant_id AND p.is_deleted = 0) AS products,
                    (SELECT COUNT(*) FROM categories c WHERE c.tax_class_id = t.id AND c.tenant_id = t.tenant_id) AS categories
             FROM tax_classes t WHERE t.tenant_id = ? ORDER BY t.is_default DESC, t.name', [$ctx->requireBusiness()]);
    }

    /** @return list<array{id:int,name:string,tax_class_id:?int}> */
    public function categories(Context $ctx): array
    {
        return Database::fetchAll('SELECT id, name, tax_class_id FROM categories WHERE tenant_id = ? ORDER BY name', [$ctx->requireBusiness()]);
    }

    /** @return array{0:bool,1:string} saved (id as text), or false and the reason */
    public function save(Context $ctx, ?int $id, array $in, string $ip = ''): array
    {
        $ctx->authorize('tax.manage');
        $name = trim((string)($in['name'] ?? ''));
        $kind = (string)($in['kind'] ?? 'standard');
        if ($name === '' || mb_strlen($name) > 120) return [false, 'Give the tax class a name (up to 120 characters).'];
        if (!isset(self::KINDS[$kind])) return [false, 'Choose a kind: standard, zero-rated or exempt.'];
        $rateText = trim((string)($in['rate'] ?? '0'));
        if ($kind === 'standard') {
            if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $rateText) || (float)$rateText <= 0 || (float)$rateText > 100) return [false, 'A standard rate must be above 0 and at most 100, with up to 2 decimals.'];
            $rate = round((float)$rateText, 2);
        } else {
            $rate = 0.0;   // Zero-rated and exempt classes always carry a 0% rate
        }
        $isDefault = !empty($in['is_default']) ? 1 : 0;
        $isActive = !array_key_exists('is_active', $in) || !empty($in['is_active']) ? 1 : 0;
        if ($isDefault && !$isActive) return [false, 'A switched-off class cannot be the default.'];
        $tid = $ctx->requireBusiness();
        $clash = (int)Database::fetchValue('SELECT COUNT(*) FROM tax_classes WHERE tenant_id = ? AND name = ? AND id <> ?', [$tid, $name, $id ?? 0]);
        if ($clash) return [false, 'Another tax class already uses that name.'];
        $old = $id !== null ? Database::fetchOne('SELECT * FROM tax_classes WHERE id = ? AND tenant_id = ?', [$id, $tid]) : null;
        if ($id !== null && !$old) return [false, 'That tax class does not exist.'];
        $newId = Database::transaction(function () use ($ctx, $tid, $id, $old, $name, $rate, $kind, $isDefault, $isActive, $ip) {
            if ($isDefault) Database::query('UPDATE tax_classes SET is_default = 0 WHERE tenant_id = ?', [$tid]);
            $after = ['name' => $name, 'rate' => $rate, 'kind' => $kind, 'is_default' => $isDefault, 'is_active' => $isActive];
            if ($id === null) {
                Database::query('INSERT INTO tax_classes (tenant_id, name, rate, kind, is_default, is_active) VALUES (?,?,?,?,?,?)', [$tid, $name, $rate, $kind, $isDefault, $isActive]);
                $id = (int)Database::lastInsertId();
                Audit::record($ctx, 'tax.create', 'tax_class', $id, null, $after, $ip);
            } else {
                Database::query('UPDATE tax_classes SET name = ?, rate = ?, kind = ?, is_default = ?, is_active = ? WHERE id = ? AND tenant_id = ?', [$name, $rate, $kind, $isDefault, $isActive, $id, $tid]);
                Audit::record($ctx, 'tax.update', 'tax_class', $id, array_intersect_key($old, $after), $after, $ip);
            }
            return $id;
        }, retry: true);
        return [true, (string)$newId];
    }

    /** @return array{0:bool,1:string} */
    public function delete(Context $ctx, int $id, string $ip = ''): array
    {
        $ctx->authorize('tax.manage');
        $tid = $ctx->requireBusiness();
        $old = Database::fetchOne('SELECT * FROM tax_classes WHERE id = ? AND tenant_id = ?', [$id, $tid]);
        if (!$old) return [false, 'That tax class does not exist.'];
        $p = (int)Database::fetchValue('SELECT COUNT(*) FROM products WHERE tax_class_id = ? AND tenant_id = ?', [$id, $tid]);
        $c = (int)Database::fetchValue('SELECT COUNT(*) FROM categories WHERE tax_class_id = ? AND tenant_id = ?', [$id, $tid]);
        if ($p + $c > 0) return [false, "This tax class is used by {$p} product(s) and {$c} category(ies). Switch it off instead."];
        Database::transaction(function () use ($ctx, $id, $tid, $old, $ip) {
            Database::query('DELETE FROM tax_classes WHERE id = ? AND tenant_id = ?', [$id, $tid]);
            Audit::record($ctx, 'tax.delete', 'tax_class', $id, ['name' => $old['name'], 'rate' => $old['rate'], 'kind' => $old['kind']], null, $ip);
        });
        return [true, ''];
    }

    /** @return array{0:bool,1:string} */
    public function assignCategory(Context $ctx, int $categoryId, ?int $classId, string $ip = ''): array
    {
        $ctx->authorize('tax.manage');
        $tid = $ctx->requireBusiness();
        $cat = Database::fetchOne('SELECT id, name, tax_class_id FROM categories WHERE id = ? AND tenant_id = ?', [$categoryId, $tid]);
        if (!$cat) return [false, 'That category does not exist.'];
        if ($classId !== null && !Database::fetchValue('SELECT 1 FROM tax_classes WHERE id = ? AND tenant_id = ?', [$classId, $tid])) return [false, 'That tax class does not exist.'];
        Database::transaction(function () use ($ctx, $categoryId, $classId, $tid, $cat, $ip) {
            Database::query('UPDATE categories SET tax_class_id = ? WHERE id = ? AND tenant_id = ?', [$classId, $categoryId, $tid]);
            Audit::record($ctx, 'tax.assign_category', 'category', $categoryId, ['tax_class_id' => $cat['tax_class_id']], ['tax_class_id' => $classId], $ip);
        });
        return [true, ''];
    }
}
