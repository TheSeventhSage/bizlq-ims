<?php
declare(strict_types=1);

namespace Ims\Modules\Platform;

use Bizlq\Core\Database;
use Bizlq\Core\Kernel\Context;

// Audit rows for every plan; written in the caller's transaction.
final class Audit
{
    public static function record(Context $ctx, string $action, ?string $entityType = null, ?int $entityId = null,
                                  ?array $before = null, ?array $after = null, string $ip = ''): void
    {
        Database::query(
            'INSERT INTO tenant_audit_log (tenant_id, actor_id, actor_name, action, entity_type, entity_id, before_json, after_json, ip, created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$ctx->requireBusiness(), $ctx->userId, $ctx->user['username'] ?? null, $action, $entityType, $entityId,
             $before !== null ? json_encode($before, JSON_UNESCAPED_UNICODE) : null,
             $after !== null ? json_encode($after, JSON_UNESCAPED_UNICODE) : null,
             $ip !== '' ? substr($ip, 0, 45) : null, $ctx->now()->format('Y-m-d H:i:s')]
        );
    }
}
