<?php
declare(strict_types=1);

namespace Ims\Modules\Finance;

use Bizlq\Core\Database;

// Gap-free document numbers per business; a rollback returns the number.
final class Sequences
{
    public const PREFIX = ['invoice' => 'INV', 'credit_note' => 'CN', 'receipt' => 'RCP'];

    public static function next(int $tid, string $kind): string
    {
        if (!isset(self::PREFIX[$kind])) throw new \InvalidArgumentException("Unknown document kind {$kind}.");
        if (!Database::inTransaction()) throw new \LogicException('Take a document number inside the posting transaction.');
        Database::query('INSERT INTO document_sequences (tenant_id, kind, next) VALUES (?, ?, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE next = LAST_INSERT_ID(next + 1)', [$tid, $kind]);
        $n = (int)Database::fetchValue('SELECT LAST_INSERT_ID()');
        return self::PREFIX[$kind] . '-' . str_pad((string)$n, 6, '0', STR_PAD_LEFT);
    }
}
