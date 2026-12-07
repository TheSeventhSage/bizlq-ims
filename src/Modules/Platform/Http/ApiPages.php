<?php
declare(strict_types=1);

namespace Ims\Modules\Platform\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};

// REST API v1: read-only, one business per token.
final class ApiPages
{
    private const RESOURCES = ['products', 'inventory', 'sales', 'purchase-orders'];

    public function v1(Request $req, Context $ctx): Response
    {
        $tid = (int)$ctx->businessId;
        $tokenId = (int)($ctx->user['token_id'] ?? 0);
        if (!$ctx->feature('api')) return $this->out(['error' => 'The API is not enabled for this account.'], 403);
        if (!\RateLimiter::check('api_' . $tokenId, 120, 60)) return $this->out(['error' => 'Rate limit exceeded. Try again shortly.'], 429);

        $resource = strtolower(trim((string)($req->params['resource'] ?? $req->query['resource'] ?? ''), '/'));
        if ($req->method !== 'GET') {
            if (!$this->scoped($ctx, 'write')) return $this->out(['error' => 'This token is read-only.'], 403);
            return $this->out(['error' => 'No writable endpoints in v1.'], 501);
        }
        if (!$this->scoped($ctx, 'read:' . $resource)) return $this->out(['error' => 'This token may not read that resource.'], 403);
        \AuditModel::log('api.request', 'api', $tokenId, null, ['resource' => $resource, 'method' => $req->method], $tid);

        $page = max(1, (int)($req->query['page'] ?? 1));
        return match ($resource) {
            'products' => $this->list($this->stock($tid, true), fn($p) => [
                'id' => (int)$p['id'], 'name' => $p['name'], 'sku' => $p['sku'], 'unit' => $p['unit'],
                ...$this->money('selling_price', (int)$p['selling_price']), ...$this->money('cost_price', (int)$p['cost_price']),
                'quantity' => (float)$p['quantity'], 'reorder_level' => (float)$p['reorder_level'],
            ]),
            'inventory' => $this->list($this->stock($tid, false), fn($r) => [
                'product_id' => (int)$r['id'], 'name' => $r['name'], 'quantity' => (float)$r['quantity'], 'reorder_level' => (float)$r['reorder_level'],
            ]),
            'sales' => $this->paged(\SaleModel::all([], $page, $tid), fn($s) => [
                'id' => (int)$s['id'], 'sale_date' => $s['sale_date'], 'status' => $s['status'],
                ...$this->money('revenue', (int)$s['revenue']), ...$this->money('tax_total', (int)($s['tax_total'] ?? 0)),
                ...$this->money('gross_total', (int)($s['gross_total'] ?? $s['revenue'])), ...$this->money('gross_profit', (int)$s['gross_profit']),
            ]),
            'purchase-orders' => $this->paged(\PurchaseOrderModel::all([], $page, $tid), fn($po) => [
                'id' => (int)$po['id'], 'status' => $po['status'], 'supplier_id' => (int)$po['supplier_id'],
                ...$this->money('subtotal', (int)$po['subtotal']), 'created_at' => $po['created_at'],
            ]),
            '' => $this->out(['name' => 'BIZLQ API', 'version' => 'v1', 'resources' => self::RESOURCES]),
            default => $this->out(['error' => "Unknown resource '{$resource}'."], 404),
        };
    }

    private function scoped(Context $ctx, string $scope): bool
    {
        return \ApiTokenModel::hasScope(['scopes' => (string)$ctx->tokenScope], $scope);
    }

    private function stock(int $tid, bool $full): array
    {
        $cols = $full ? 'p.id, p.name, p.sku, p.unit, p.selling_price, p.cost_price, p.reorder_level' : 'p.id, p.name, p.reorder_level';
        return \Database::fetchAll("SELECT {$cols}, COALESCE(i.quantity, 0) AS quantity FROM products p
            LEFT JOIN inventory i ON i.product_id = p.id AND i.tenant_id = p.tenant_id WHERE p.tenant_id = ? AND p.is_deleted = 0 ORDER BY p.name", [$tid]);
    }

    // Naira as a decimal for old clients, plus exact kobo.
    private function money(string $field, int $kobo): array
    {
        return [$field => (float)\Money::input($kobo), $field . '_kobo' => $kobo];
    }

    private function list(array $rows, callable $map): Response
    {
        return $this->out(['data' => array_map($map, $rows), 'count' => count($rows)]);
    }

    private function paged(array $res, callable $map): Response
    {
        return $this->out(['data' => array_map($map, $res['data']), 'pagination' => $res['pagination']]);
    }

    private function out(array $data, int $status = 200): Response
    {
        return Response::json($data, $status);
    }
}
