<?php
declare(strict_types=1);

namespace Ims\Modules\Finance;

use Bizlq\Core\Database;

// The only writer of financial_ledger; every row names its location.
final class Ledger
{
    public const TYPES = ['revenue', 'cogs', 'expense'];

    public static function post(int $tid, string $type, int $amount, string $refType, ?int $refId, string $date, string $description, ?int $locationId = null): int
    {
        if (!in_array($type, self::TYPES, true)) throw new \InvalidArgumentException("Unknown ledger type {$type}.");
        $loc = $locationId ?: \Ims\Modules\Stock\Stock::mainId($tid);
        Database::query('INSERT INTO financial_ledger (tenant_id, location_id, type, amount, reference_id, reference_type, ledger_date, description) VALUES (?,?,?,?,?,?,?,?)',
            [$tid, $loc, $type, $amount, $refId, $refType, $date, $description]);
        return (int)Database::lastInsertId();
    }
}
