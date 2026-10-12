<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

use Bizlq\Core\Database;

// One-time form keys: a repeated submit gets the first result back.
final class Idempotency
{
    public const FIELD = 'idem_key';

    public function __construct(private string $table = 'idempotency_keys', private ?Clock $clock = null)
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $table)) throw new \InvalidArgumentException('Bad table name.');
    }

    public static function newKey(): string { return bin2hex(random_bytes(16)); }

    public static function field(string $key): string
    {
        return '<input type="hidden" name="' . self::FIELD . '" value="' . htmlspecialchars($key, ENT_QUOTES) . '">';
    }

    // Keys are bound to the session so one user cannot replay another's.
    public static function scope(string $key, string $sessionId): string
    {
        return hash('sha256', $sessionId . '|' . $key);
    }

    /** @return array{0:string,1:?Response} 'new' to proceed, else 'done' or 'busy' with a response */
    public function claim(string $scoped, ?int $businessId): array
    {
        $now = ($this->clock ?? new SystemClock())->now()->format('Y-m-d H:i:s');
        $ins = Database::query("INSERT IGNORE INTO `{$this->table}` (`key`, tenant_id, created_at) VALUES (?,?,?)", [$scoped, $businessId, $now]);
        if ($ins->rowCount() === 1) return ['new', null];
        $row = Database::fetchOne("SELECT status, location FROM `{$this->table}` WHERE `key` = ?", [$scoped]);
        if ($row && $row['location'] !== null) {
            return ['done', Response::redirect((string)$row['location'], 303)->withFlash('warning', 'That was already saved; it was not saved twice.')];
        }
        return ['busy', Response::status(409, 'That request is still being processed. Wait a moment, then reload.')];
    }

    // A redirect is the result to replay; anything else frees the key.
    public function finish(string $scoped, Response $res): void
    {
        $failed = array_filter($res->flash, fn($f) => $f[0] === 'error');
        if ($res->isRedirect() && !$failed) {
            Database::query("UPDATE `{$this->table}` SET status = ?, location = ? WHERE `key` = ?", [$res->status, $res->headers['Location'], $scoped]);
        } else {
            $this->release($scoped);
        }
    }

    public function release(string $scoped): void
    {
        Database::query("DELETE FROM `{$this->table}` WHERE `key` = ? AND location IS NULL", [$scoped]);
    }
}
