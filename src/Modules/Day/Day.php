<?php
declare(strict_types=1);

namespace Ims\Modules\Day;

use Bizlq\Core\Database;
use Ims\Modules\Settings\SettingsService;
use Ims\Modules\Stock\{Qty, Stock};
use RuntimeException;

// The business day: open, close, reopen, and the date sales use.
final class Day
{
    private static array $rolled = [];

    public static function continuous(int $tid): bool
    {
        return SettingsService::valueOf($tid, 'day.mode') === 'continuous'
            && Database::fetchValue('SELECT tier FROM tenants WHERE id = ?', [$tid]) === 'enterprise';
    }

    public static function automatic(int $tid): bool
    {
        return SettingsService::valueOf($tid, 'day.mode') === 'auto';
    }

    /** @return list<array{id:int|string}> businesses whose days run themselves */
    public static function automaticBusinesses(): array
    {
        $default = json_encode(\Ims\Modules\Settings\SettingsRegistry::schema()->def('day.mode')['default']);
        return Database::fetchAll("SELECT t.id FROM tenants t LEFT JOIN tenant_settings s ON s.tenant_id = t.id AND s.`key` = 'day.mode'
                                   WHERE COALESCE(s.`value`, ?) = '\"auto\"'", [$default]);
    }

    // Automatic mode: close earlier open days, open today.
    public static function rollover(int $tid, string $today): void
    {
        if (isset(self::$rolled[$tid . $today]) || !self::automatic($tid)) return;
        self::$rolled[$tid . $today] = true;
        $open = self::openRow($tid);
        if ($open && $open['date'] === $today && !self::olderOpen($tid, $today)) return;
        $run = function () use ($tid, $today) {
            Database::fetchValue('SELECT id FROM tenants WHERE id = ? FOR UPDATE', [$tid]);
            foreach (Database::fetchAll("SELECT id, `date` FROM business_days WHERE tenant_id = ? AND status = 'open' AND `date` < ? ORDER BY `date` FOR UPDATE", [$tid, $today]) as $d) {
                self::autoClose($tid, (int)$d['id'], (string)$d['date']);
            }
            self::ensureOpen($tid, $today);
        };
        Database::inTransaction() ? $run() : Database::transaction($run, retry: true);
    }

    private static function olderOpen(int $tid, string $today): bool
    {
        return (bool)Database::fetchValue("SELECT 1 FROM business_days WHERE tenant_id = ? AND status = 'open' AND `date` < ? LIMIT 1", [$tid, $today]);
    }

    private static function ensureOpen(int $tid, string $today): void
    {
        Database::query("INSERT INTO business_days (tenant_id, `date`, status, opened_at) VALUES (?, ?, 'open', NOW())
                         ON DUPLICATE KEY UPDATE status = 'open', closed_at = NULL", [$tid, $today]);
    }

    // Uncounted close; expected is the ledger balance at day end.
    private static function autoClose(int $tid, int $dayId, string $date): void
    {
        Database::query("INSERT INTO closing_stock_records (tenant_id, product_id, record_date, physical_quantity, expected_quantity, variance, notes)
                         SELECT p.tenant_id, p.id, ?, NULL,
                                COALESCE((SELECT sm.balance_after FROM stock_movements sm WHERE sm.product_id = p.id AND sm.tenant_id = p.tenant_id
                                           AND sm.created_at < DATE_ADD(?, INTERVAL 1 DAY) ORDER BY sm.id DESC LIMIT 1), 0), NULL, 'Closed automatically'
                           FROM products p WHERE p.tenant_id = ? AND p.is_deleted = 0
                         ON DUPLICATE KEY UPDATE product_id = product_id", [$date, $date, $tid]);
        Database::query("UPDATE business_days SET status = 'closed', closed_at = CONCAT(`date`, ' 23:59:59') WHERE id = ?", [$dayId]);
    }

    /** The open day, newest first; it trades past midnight until closed. */
    public static function openRow(int $tid, string $lock = ''): ?array
    {
        return Database::fetchOne("SELECT * FROM business_days WHERE tenant_id = ? AND status = 'open' ORDER BY `date` DESC LIMIT 1" . $lock, [$tid]);
    }

    public static function businessDate(int $tid, string $today): string
    {
        if (self::continuous($tid)) return $today;
        self::rollover($tid, $today);
        return self::automatic($tid) ? $today : (self::openRow($tid)['date'] ?? $today);
    }

    /** Inside the posting transaction: shared lock on the open day (F-059). */
    public static function forPosting(int $tid, string $today): string
    {
        if (!Database::inTransaction()) throw new \LogicException('Post inside a transaction.');
        if (self::continuous($tid)) return $today;
        if (self::automatic($tid)) {
            $status = Database::fetchValue('SELECT status FROM business_days WHERE tenant_id = ? AND `date` = ?', [$tid, $today]);
            $later = $status === 'closed' ? self::openRow($tid) : null;
            if ($later && $later['date'] > $today) $today = (string)$later['date'];
            elseif ($status !== 'open') self::ensureOpen($tid, $today);
            Database::fetchValue('SELECT id FROM business_days WHERE tenant_id = ? AND `date` = ? LOCK IN SHARE MODE', [$tid, $today]);
            return $today;
        }
        $row = self::openRow($tid, ' LOCK IN SHARE MODE');
        if (!$row) throw new RuntimeException('No active business day. Open the day from the dashboard before recording sales.');
        return (string)$row['date'];
    }

    // Blank counts are not counted; a closed day never reopens here.
    public static function open(int $tid, string $today, array $counts = [], array $notes = []): void
    {
        Database::transaction(function () use ($tid, $today, $counts, $notes) {
            Database::fetchValue('SELECT id FROM tenants WHERE id = ? FOR UPDATE', [$tid]);
            if (self::openRow($tid)) throw new RuntimeException('A business day is already open. Close it first.');
            $same = Database::fetchValue('SELECT status FROM business_days WHERE tenant_id = ? AND `date` = ?', [$tid, $today]);
            if ($same === 'closed') throw new RuntimeException('Today was already closed. Reopen it instead (this is recorded).');
            $mine = array_map('intval', array_column(Database::fetchAll('SELECT id FROM products WHERE tenant_id = ?', [$tid]), 'id'));
            foreach (self::counted($counts) as $pid => $q) {
                if (!in_array($pid, $mine, true)) throw new RuntimeException('A count names a product that is not yours.');
                $note = ($notes[$pid] ?? '') !== '' ? mb_substr($notes[$pid], 0, 1000) : null;
                Database::query('INSERT INTO opening_stock_records (tenant_id, product_id, record_date, quantity_recorded, notes) VALUES (?,?,?,?,?)
                                 ON DUPLICATE KEY UPDATE quantity_recorded = VALUES(quantity_recorded), notes = VALUES(notes)', [$tid, $pid, $today, Qty::str($q), $note]);
                Stock::count($tid, $pid, Qty::str($q), 'opening_count', null, ($notes[$pid] ?? '') !== '' ? $notes[$pid] : "Opening count for {$today}");
            }
            Database::query("INSERT INTO business_days (tenant_id, `date`, status, opened_at) VALUES (?, ?, 'open', NOW())", [$tid, $today]);
        }, retry: true);
    }

    // Expected stock is read under the locks at save time (RV-02).
    public static function close(int $tid, string $date, array $counts = [], array $notes = [], array $reasons = []): array
    {
        return Database::transaction(function () use ($tid, $date, $counts, $notes, $reasons) {
            $day = Database::fetchOne('SELECT id, status FROM business_days WHERE tenant_id = ? AND `date` = ? FOR UPDATE', [$tid, $date]);
            if (!$day || $day['status'] !== 'open') throw new RuntimeException('That business day is not open, so it cannot be closed.');
            $counted = self::counted($counts);
            $pids = array_map('intval', array_column(Database::fetchAll('SELECT id FROM products WHERE tenant_id = ? AND is_deleted = 0 ORDER BY id', [$tid]), 'id'));
            $onHand = Stock::lock($tid, $pids);
            foreach ($pids as $pid) {
                $expected = Qty::of($onHand[$pid] ?? 0);
                $phys = $counted[$pid] ?? null;
                $differs = $phys !== null && $phys !== $expected;
                Database::query('INSERT INTO closing_stock_records (tenant_id, product_id, record_date, physical_quantity, expected_quantity, variance, notes, edit_reason, edit_note)
                                 VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE physical_quantity = VALUES(physical_quantity), expected_quantity = VALUES(expected_quantity),
                                 variance = VALUES(variance), notes = VALUES(notes), edit_reason = VALUES(edit_reason), edit_note = VALUES(edit_note)',
                    [$tid, $pid, $date, $phys === null ? null : Qty::str($phys), Qty::str($expected), $phys === null ? null : Qty::str($phys - $expected), ($notes[$pid] ?? '') !== '' ? $notes[$pid] : null,
                     $differs && ($reasons[$pid]['reason'] ?? '') !== '' ? $reasons[$pid]['reason'] : null, $differs && ($reasons[$pid]['note'] ?? '') !== '' ? $reasons[$pid]['note'] : null]);
                if ($phys !== null && $phys !== $expected) Stock::count($tid, $pid, Qty::str($phys), 'closing_adjustment', null, "Closing count for {$date}");
            }
            Database::query("UPDATE business_days SET status = 'closed', closed_at = NOW() WHERE id = ?", [(int)$day['id']]);
            return ['counted' => count($counted), 'not_counted' => count($pids) - count(array_intersect_key($counted, array_flip($pids)))];
        }, retry: true);
    }

    /** Reopen a closed day only while no later day exists (RV-25). */
    public static function reopen(int $tid, string $date): void
    {
        Database::transaction(function () use ($tid, $date) {
            Database::fetchValue('SELECT id FROM tenants WHERE id = ? FOR UPDATE', [$tid]);
            $day = Database::fetchOne('SELECT id, status FROM business_days WHERE tenant_id = ? AND `date` = ? FOR UPDATE', [$tid, $date]);
            if (!$day || $day['status'] !== 'closed') throw new RuntimeException('Only a closed day can be reopened.');
            if (Database::fetchValue('SELECT 1 FROM business_days WHERE tenant_id = ? AND `date` > ?', [$tid, $date])) throw new RuntimeException('A later day exists, so this day stays closed. Post an adjustment instead.');
            if (self::openRow($tid)) throw new RuntimeException('Close the open day before reopening another.');
            Database::query("UPDATE business_days SET status = 'open', closed_at = NULL WHERE id = ?", [(int)$day['id']]);
        }, retry: true);
    }

    /** @return array<int,int> product id => scaled count, blanks dropped */
    private static function counted(array $counts): array
    {
        $out = [];
        foreach ($counts as $pid => $v) {
            if ($v === null || trim((string)$v) === '') continue;
            if (!preg_match('/^\d+(\.\d{1,4})?$/', trim((string)$v))) throw new RuntimeException('A count must be a number with at most 4 decimals.');
            $out[(int)$pid] = Qty::of(trim((string)$v));
        }
        return $out;
    }
}
