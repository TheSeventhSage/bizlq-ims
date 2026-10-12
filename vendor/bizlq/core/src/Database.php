<?php

namespace Bizlq\Core;

use PDO;
use PDOException;
use PDOStatement;
use Throwable;

// PDO singleton built from the app's DB_* constants.
class Database
{
    private const RETRY_CODES = [1213, 1205];   // deadlock, lock wait timeout
    private const MAX_RETRIES = 2;

    private static ?PDO $instance = null;
    private static int $depth = 0;
    /** @var array<int, list<callable>> after-commit callbacks by savepoint depth */
    private static array $after = [];
    private static int $queries = 0;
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
        $t = microtime(true);
        $stmt = self::getInstance()->prepare($sql);
        $stmt->execute($params);
        self::$queries++;
        self::$queryTime += microtime(true) - $t;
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
        self::$after = [0 => []];
    }

    public static function commit(): void
    {
        self::getInstance()->commit();
        self::flushAfterCommit();
    }

    public static function rollback(): void
    {
        if (self::inTransaction()) self::$instance->rollBack();
        self::$after = [];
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
                self::getInstance()->commit();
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

    public static function isRetryable(Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof PDOException && in_array((int)($e->errorInfo[1] ?? 0), self::RETRY_CODES, true)) return true;
        }
        return false;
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
            // After a deadlock InnoDB already rolled everything back; keep the real error.
            if (!self::isRetryable($e) && self::getInstance()->inTransaction()) {
                try { self::getInstance()->exec("ROLLBACK TO SAVEPOINT {$sp}"); } catch (Throwable) {}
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
