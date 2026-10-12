<?php

namespace Bizlq\Core;

use PDO;
use PDOException;
use PDOStatement;
use Throwable;

// PDO singleton built from the app's DB_* constants.
class Database
{
    private const DEADLOCK = 1213;
    private const MAX_RETRIES = 2;

    private static ?PDO $instance = null;
    private static int $depth = 0;
    /** @var array<int, list<callable>> after-commit callbacks by savepoint depth */
    private static array $after = [];
    private static int $queries = 0;
    // Set when the server killed the transaction; later statements must not run.
    private static ?Throwable $doomedBy = null;
    private static float $queryTime = 0.0;

    public static function getInstance(): PDO
    {
        if (self::$instance === null) {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
            $tz = defined('DB_TIME_ZONE') ? DB_TIME_ZONE : '+01:00';
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '" . preg_replace('/[^0-9:+\-]/', '', $tz) . "'",
            ];
            try {
                self::$instance = new PDO($dsn, DB_USER, DB_PASS, $options);
            } catch (PDOException $e) {
                Logger::error('DB connection failed: ' . $e->getMessage());
                if (PHP_SAPI !== 'cli') {
                    http_response_code(503);
                    die('Service temporarily unavailable. Please try again later.');
                }
                throw $e;
            }
        }
        return self::$instance;
    }

    public static function query(string $sql, array $params = []): PDOStatement
    {
        self::refuseIfDoomed();
        $t = microtime(true);
        self::$queries++;
        try {
            $stmt = self::getInstance()->prepare($sql);
            $stmt->execute($params);
        } catch (PDOException $e) {
            if (self::isDeadlock($e) && self::inTransaction()) self::$doomedBy = $e;
            throw $e;
        } finally {
            self::$queryTime += microtime(true) - $t;
        }
        return $stmt;
    }

    public static function fetchAll(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll();
    }

    public static function fetchOne(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch();
        return $row !== false ? $row : null;
    }

    public static function fetchValue(string $sql, array $params = []): mixed
    {
        return self::query($sql, $params)->fetchColumn();
    }

    public static function lastInsertId(): string
    {
        return self::getInstance()->lastInsertId();
    }

    public static function beginTransaction(): void
    {
        self::getInstance()->beginTransaction();
        self::$queries++;
        self::$after = [0 => []];
        self::$doomedBy = null;
    }

    public static function commit(): void
    {
        self::refuseIfDoomed();
        self::getInstance()->commit();
        self::$queries++;
        self::flushAfterCommit();
    }

    public static function rollback(): void
    {
        if (self::inTransaction()) self::$instance->rollBack();
        self::$after = [];
        self::$doomedBy = null;
    }

    // Never opens a connection just to answer.
    public static function inTransaction(): bool
    {
        return self::$instance !== null && self::$instance->inTransaction();
    }

    // Runs now outside a transaction; otherwise after the outermost commit.
    public static function afterCommit(callable $fn): void
    {
        if (!self::inTransaction()) { $fn(); return; }
        self::$after[self::$depth][] = $fn;
    }

    /** @return array{queries:int, seconds:float} */
    public static function stats(): array
    {
        return ['queries' => self::$queries, 'seconds' => self::$queryTime];
    }

    public static function resetStats(): void
    {
        self::$queries = 0;
        self::$queryTime = 0.0;
    }

    // One unit of work; nested calls become savepoints; retry is opt-in.
    public static function transaction(callable $fn, bool $retry = false): mixed
    {
        if (self::inTransaction()) return self::savepoint($fn);

        for ($attempt = 0; ; $attempt++) {
            self::beginTransaction();
            try {
                $result = $fn();
                self::refuseIfDoomed();
                self::getInstance()->commit();
                self::$queries++;
            } catch (Throwable $e) {
                self::rollback();
                if ($retry && $attempt < self::MAX_RETRIES && self::isRetryable($e)) {
                    usleep(random_int(10000, 50000) * ($attempt + 1));
                    continue;
                }
                throw $e;
            }
            self::flushAfterCommit();
            return $result;
        }
    }

    // Only deadlocks retry; a lock wait timeout surfaces at once.
    public static function isRetryable(Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if (self::isDeadlock($e)) return true;
        }
        return false;
    }

    private static function isDeadlock(Throwable $e): bool
    {
        return $e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === self::DEADLOCK;
    }

    private static function refuseIfDoomed(): void
    {
        if (self::$doomedBy !== null && self::inTransaction()) {
            throw new \RuntimeException('The database rolled this transaction back (deadlock); its work was not saved.', 0, self::$doomedBy);
        }
    }

    private static function savepoint(callable $fn): mixed
    {
        $sp = 'sp_' . (++self::$depth);
        self::$after[self::$depth] = [];
        self::getInstance()->exec("SAVEPOINT {$sp}");
        try {
            $result = $fn();
            self::getInstance()->exec("RELEASE SAVEPOINT {$sp}");
            self::$after[self::$depth - 1] = array_merge(self::$after[self::$depth - 1] ?? [], self::$after[self::$depth]);
            return $result;
        } catch (Throwable $e) {
            // A deadlock already killed the whole transaction; otherwise undo this unit.
            if (self::$doomedBy === null && !self::isRetryable($e)) {
                try { self::getInstance()->exec("ROLLBACK TO SAVEPOINT {$sp}"); }
                catch (Throwable $rb) { self::$doomedBy = $rb; }
            } elseif (self::$doomedBy === null) {
                self::$doomedBy = $e;
            }
            throw $e;
        } finally {
            unset(self::$after[self::$depth]);
            self::$depth--;
        }
    }

    private static function flushAfterCommit(): void
    {
        $queue = self::$after[0] ?? [];
        self::$after = [];
        foreach ($queue as $fn) {
            try { $fn(); } catch (Throwable $e) { Logger::error('after-commit callback failed: ' . $e->getMessage()); }
        }
    }
}
