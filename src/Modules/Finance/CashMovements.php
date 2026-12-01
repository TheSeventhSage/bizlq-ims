<?php
declare(strict_types=1);

namespace Ims\Modules\Finance;

use Bizlq\Core\Database;

// Cash put into or taken out of a drawer during the day.
final class CashMovements
{
    public const KINDS = ['pay_in' => 'Cash in', 'drop' => 'Cash drop', 'supplier' => 'Supplier paid'];

    /** @return array{pay_in:int, out:int} */
    public static function totals(int $tid, string $date, ?int $locationId = null): array
    {
        [$sql, $params] = self::scope($tid, $locationId);
        $row = Database::fetchOne(
            "SELECT COALESCE(SUM(CASE WHEN kind = 'pay_in' THEN amount END),0) AS pay_in, COALESCE(SUM(CASE WHEN kind <> 'pay_in' THEN amount END),0) AS out_total
               FROM cash_movements WHERE tenant_id = ? AND business_date = ?{$sql}",
            array_merge([$tid, $date], $params)
        ) ?? [];
        return ['pay_in' => (int)($row['pay_in'] ?? 0), 'out' => (int)($row['out_total'] ?? 0)];
    }

    public static function forDay(int $tid, string $date, ?array $locationIds = null): array
    {
        $locSql = $locationIds !== null ? ' AND m.location_id IN (' . (implode(',', array_map('intval', $locationIds)) ?: '0') . ')' : '';
        return Database::fetchAll(
            "SELECT m.*, u.username AS by_name, s.name AS supplier_name
               FROM cash_movements m
               LEFT JOIN users u ON u.id = m.created_by
               LEFT JOIN suppliers s ON s.id = m.supplier_id AND s.tenant_id = m.tenant_id
              WHERE m.tenant_id = ? AND m.business_date = ?{$locSql}
              ORDER BY m.id",
            [$tid, $date]
        );
    }

    /** @return array{0:bool, 1:string} */
    public static function record(int $tid, ?int $uid, string $date, string $kind, int $amount, ?int $locationId, ?int $supplierId, string $note): array
    {
        if (!isset(self::KINDS[$kind])) return [false, 'Choose what the cash was for.'];
        if ($amount <= 0) return [false, 'Enter an amount above zero.'];
        if ($kind === 'supplier') {
            if (!$supplierId || !Database::fetchValue('SELECT 1 FROM suppliers WHERE id = ? AND tenant_id = ?', [$supplierId, $tid])) return [false, 'Choose the supplier you paid.'];
        } else {
            $supplierId = null;
        }
        if ($why = self::closed($tid, $date, $locationId)) return [false, $why];
        Database::query(
            'INSERT INTO cash_movements (tenant_id, location_id, business_date, kind, amount, supplier_id, note, created_by) VALUES (?,?,?,?,?,?,?,?)',
            [$tid, $locationId, $date, $kind, $amount, $supplierId, $note !== '' ? $note : null, $uid]
        );
        $id = (int)Database::lastInsertId();
        \AuditModel::log('cash.' . $kind, 'cash_movement', $id, null, ['amount' => $amount, 'date' => $date, 'location_id' => $locationId, 'supplier_id' => $supplierId, 'note' => $note], $tid);
        return [true, ''];
    }

    /** @return array{0:bool, 1:string} */
    public static function remove(int $tid, int $id): array
    {
        $m = Database::fetchOne('SELECT * FROM cash_movements WHERE id = ? AND tenant_id = ?', [$id, $tid]);
        if (!$m) return [false, 'That entry was not found.'];
        if ($why = self::closed($tid, $m['business_date'], $m['location_id'] !== null ? (int)$m['location_id'] : null)) return [false, $why];
        Database::query('DELETE FROM cash_movements WHERE id = ? AND tenant_id = ?', [$id, $tid]);
        \AuditModel::log('cash.remove', 'cash_movement', $id, $m, null, $tid);
        return [true, ''];
    }

    // Why the drawer for this day can no longer change, or ''.
    private static function closed(int $tid, string $date, ?int $locationId): string
    {
        if (\ReconPolicy::isLocked($date, $tid)) return 'That date is locked. Pick a later date.';
        $rows = Database::fetchAll(
            'SELECT status FROM cash_ups WHERE tenant_id = ? AND business_date = ? AND ((location_id IS NULL AND ? IS NULL) OR location_id = ?)',
            [$tid, $date, $locationId, $locationId]
        );
        $statuses = array_column($rows, 'status');
        if ($statuses && !array_diff($statuses, ['approved'])) return 'The cash-up for that day is finalized.';
        return '';
    }

    // Main also owns rows with no location.
    private static function scope(int $tid, ?int $locationId): array
    {
        if (!$locationId) return ['', []];
        $isMain = (int)Database::fetchValue('SELECT is_main FROM locations WHERE id = ? AND tenant_id = ?', [$locationId, $tid]) === 1;
        return $isMain ? [' AND (location_id IS NULL OR location_id = ?)', [$locationId]] : [' AND location_id = ?', [$locationId]];
    }
}
