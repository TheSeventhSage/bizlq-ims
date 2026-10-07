<?php

namespace Bizlq\Core;

use PDO;
use PDOException;
use PDOStatement;
use Throwable;
/**
 * Database - PDO singleton wrapper. Reads DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS and DB_CHARSET from the app's config.php.
 */
class Database
{
    private static ?PDO $instance = null;
    private static int $depth = 0;

    public static function getInstance(): PDO
    {
        if (self::$instance === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
            );
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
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

    /** Execute a query with params; return PDOStatement. */
    public static function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::getInstance()->prepare($sql);
        $stmt->execute($params);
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

    public static function beginTransaction(): void { self::getInstance()->beginTransaction(); }
    public static function commit(): void           { self::getInstance()->commit(); }

    public static function rollback(): void
    {
        if (self::getInstance()->inTransaction()) {
            self::getInstance()->rollBack();
        }
    }

    public static function inTransaction(): bool
    {
        return self::getInstance()->inTransaction();
    }

    /**
     * Run $fn inside one transaction: commit on return, roll back and rethrow on any
     * Throwable. Every multi-table write goes through here.
     */
    public static function transaction(callable $fn): mixed
    {
        // Already inside a transaction (for example a backfill dry run): use a savepoint so the
        // inner unit can fail alone and the outer one stays in charge of commit or rollback.
        if (self::inTransaction()) {
            $sp = 'sp_' . (++self::$depth);
            self::getInstance()->exec("SAVEPOINT {$sp}");
            try {
                $result = $fn();
                self::getInstance()->exec("RELEASE SAVEPOINT {$sp}");
                return $result;
            } catch (Throwable $e) {
                self::getInstance()->exec("ROLLBACK TO SAVEPOINT {$sp}");
                throw $e;
            } finally {
                self::$depth--;
            }
        }

        self::beginTransaction();
        try {
            $result = $fn();
            self::commit();
            return $result;
        } catch (Throwable $e) {
            self::rollback();
            throw $e;
        }
    }
}
