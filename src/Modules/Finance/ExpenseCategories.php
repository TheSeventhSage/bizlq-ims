<?php
declare(strict_types=1);

namespace Ims\Modules\Finance;

use Bizlq\Core\Database;

// Each business's own expense categories.
final class ExpenseCategories
{
    public const DEFAULTS = ['Rent', 'Salary', 'Transport', 'Fuel', 'Utilities', 'Maintenance', 'Miscellaneous'];

    /** @return list<array{id:int,name:string,is_active:int,used:int}> */
    public static function all(int $tid): array
    {
        self::seed($tid);
        return Database::fetchAll(
            'SELECT c.id, c.name, c.is_active, (SELECT COUNT(*) FROM expenses e WHERE e.tenant_id = c.tenant_id AND e.category = c.name) AS used
               FROM expense_categories c WHERE c.tenant_id = ? ORDER BY c.is_active DESC, c.name',
            [$tid]
        );
    }

    /** @return list<string> names that new expenses may use */
    public static function active(int $tid): array
    {
        self::seed($tid);
        return array_column(Database::fetchAll('SELECT name FROM expense_categories WHERE tenant_id = ? AND is_active = 1 ORDER BY name', [$tid]), 'name');
    }

    public static function isActive(int $tid, string $name): bool
    {
        return in_array($name, self::active($tid), true);
    }

    /** @return array{0:bool,1:string} */
    public static function add(int $tid, string $name): array
    {
        $name = self::clean($name);
        if ($why = self::invalid($tid, $name)) return [false, $why];
        self::seed($tid);
        Database::query('INSERT INTO expense_categories (tenant_id, name) VALUES (?, ?)', [$tid, $name]);
        \AuditModel::log('expense_category.create', 'expense_category', (int)Database::lastInsertId(), null, ['name' => $name], $tid);
        return [true, ''];
    }

    /** @return array{0:bool,1:string} */
    public static function rename(int $tid, int $id, string $name): array
    {
        $old = Database::fetchOne('SELECT * FROM expense_categories WHERE id = ? AND tenant_id = ?', [$id, $tid]);
        if (!$old) return [false, 'That category was not found.'];
        $name = self::clean($name);
        if ($name === $old['name']) return [true, ''];
        if ($why = self::invalid($tid, $name, $id)) return [false, $why];
        // Past expenses follow the new name.
        Database::transaction(function () use ($tid, $id, $old, $name) {
            Database::query('UPDATE expense_categories SET name = ? WHERE id = ? AND tenant_id = ?', [$name, $id, $tid]);
            Database::query('UPDATE expenses SET category = ? WHERE tenant_id = ? AND category = ?', [$name, $tid, $old['name']]);
        });
        \AuditModel::log('expense_category.rename', 'expense_category', $id, ['name' => $old['name']], ['name' => $name], $tid);
        return [true, ''];
    }

    /** @return array{0:bool,1:string} */
    public static function setActive(int $tid, int $id, bool $on): array
    {
        $row = Database::fetchOne('SELECT * FROM expense_categories WHERE id = ? AND tenant_id = ?', [$id, $tid]);
        if (!$row) return [false, 'That category was not found.'];
        if (!$on && (int)Database::fetchValue('SELECT COUNT(*) FROM expense_categories WHERE tenant_id = ? AND is_active = 1', [$tid]) <= 1) {
            return [false, 'Keep at least one category.'];
        }
        Database::query('UPDATE expense_categories SET is_active = ? WHERE id = ? AND tenant_id = ?', [(int)$on, $id, $tid]);
        \AuditModel::log('expense_category.' . ($on ? 'restore' : 'hide'), 'expense_category', $id, null, ['name' => $row['name']], $tid);
        return [true, ''];
    }

    private static function clean(string $name): string
    {
        return trim((string)preg_replace('/\s+/', ' ', $name));
    }

    private static function invalid(int $tid, string $name, int $exceptId = 0): string
    {
        $len = mb_strlen($name);
        if ($len < 2 || $len > 60) return 'Use 2 to 60 characters for the name.';
        if (str_contains($name, '(')) return 'Leave brackets out of the name.';
        $taken = Database::fetchValue('SELECT 1 FROM expense_categories WHERE tenant_id = ? AND name = ? AND id <> ?', [$tid, $name, $exceptId]);
        return $taken ? 'A category with that name already exists.' : '';
    }

    // A business starts with the usual categories.
    private static function seed(int $tid): void
    {
        if (Database::fetchValue('SELECT 1 FROM expense_categories WHERE tenant_id = ? LIMIT 1', [$tid])) return;
        foreach (self::DEFAULTS as $n) Database::query('INSERT IGNORE INTO expense_categories (tenant_id, name) VALUES (?, ?)', [$tid, $n]);
    }
}
