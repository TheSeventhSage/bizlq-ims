<?php
declare(strict_types=1);

namespace Ims\Modules\Sales\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\Page;

// Online orders and returns at the counter.
final class CounterPages
{
    use Page;

    private function setting(Context $ctx, string $key): mixed
    {
        return (new \Ims\Modules\Settings\SettingsService())->forBusiness($ctx->requireBusiness())->get($key);
    }

    // Cashiers confirm only while the business allows it.
    private function canConfirm(Context $ctx): bool
    {
        return $ctx->can('orders.manage') && ($ctx->can('orders.settings') || (bool)$this->setting($ctx, 'orders.cashier_confirm'));
    }

    public function orders(Request $req, Context $ctx): Response
    {
        $this->any($ctx, ['orders.manage', 'orders.settings']);
        $tid = $ctx->requireBusiness();
        $canSet = $ctx->can('orders.settings');
        $canConfirm = $this->canConfirm($ctx);
        $t = \Database::fetchOne('SELECT business_name, order_slug, orders_enabled, order_intro FROM tenants WHERE id = ?', [$tid]);
        $lists = \OrderModel::listFor($tid);
        $enabled = (int)$t['orders_enabled'] === 1 && !empty($t['order_slug']);
        $link = !empty($t['order_slug']) ? BASE_URL . '/order.php?b=' . rawurlencode($t['order_slug']) : '';
        $suggest = $t['order_slug'] ?: \OrderModel::slugify((string)$t['business_name']);
        $qty = static fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.');
        return $this->page('orders/orders', compact('canSet', 'canConfirm', 't', 'lists', 'enabled', 'link', 'suggest', 'qty'), 'Online orders');
    }

    public function saveOrder(Request $req, Context $ctx): Response
    {
        $act = $this->p($req, 'action');
        $ctx->authorize($act === 'settings' ? 'orders.settings' : 'orders.manage');
        $tid = $ctx->requireBusiness();
        $uid = (int)$ctx->userId;
        $id = \Sanitize::int($this->p($req, 'id', '0'));
        if ($act === 'confirm') {
            if (!$this->canConfirm($ctx)) return $this->to('orders.php', 'error', 'Only a manager can confirm online orders here.');
            if (!\ReconPolicy::salesAllowed()) return $this->to('orders.php', 'error', 'No active business day. Open the day from the dashboard before confirming an order.');
            $r = \OrderModel::confirm($id, $tid, $uid);
            if (!$r['ok']) return $this->to('orders.php', 'error', $r['error']);
            \AuditModel::log('order.confirm', 'order', $id, null, ['sale_id' => $r['sale_id']], $tid);
            return $this->to('sales.php?action=view&id=' . $r['sale_id'], 'success', "Order confirmed as sale #{$r['sale_id']}.");
        }
        if ($act === 'cancel') {
            if (!\OrderModel::cancel($id, $tid, $uid)) return $this->to('orders.php', 'error', 'That order was already handled.');
            \AuditModel::log('order.cancel', 'order', $id, null, null, $tid);
            return $this->to('orders.php', 'success', 'Order cancelled.');
        }
        if ($act === 'settings') {
            $slug = $this->p($req, 'order_slug');
            $on = !empty($req->post['orders_enabled']);
            $res = \OrderModel::saveSettings($tid, $on, $slug, is_string($req->post['order_intro'] ?? null) ? $req->post['order_intro'] : '');
            if (!$res['ok']) return $this->to('orders.php', 'error', $res['error']);
            \AuditModel::log('order.settings', 'tenant', $tid, null, ['enabled' => $on, 'slug' => $slug], $tid);
            return $this->to('orders.php', 'success', 'Order page settings saved.');
        }
        return $this->to('orders.php');
    }

    private function returnsOpen(Context $ctx): bool
    {
        return $this->enterprise($ctx) || $this->setting($ctx, 'returns.later_day') || !\ReconPolicy::isManual();
    }

    public function returns(Request $req, Context $ctx): Response
    {
        $action = $this->q($req, 'action', 'list');
        if ($action === 'new') $ctx->authorize('returns.create');
        else $this->any($ctx, ['returns.create', 'sales.view_all']);
        if (!$this->returnsOpen($ctx)) return $this->to('index.php', 'error', 'Refunds on a later day are switched off in Settings.');
        $page = max(1, (int)$this->q($req, 'page', '1'));
        if ($action === 'view' && $this->q($req, 'id') !== '') {
            $ret = \ReturnModel::find((int)$this->q($req, 'id'));
            if (!$ret) $this->notFound();
            $lines = \ReturnModel::lines((int)$ret['id']);
            return $this->page('returns/view', compact('ret', 'lines'), 'Return #' . $ret['id']);
        }
        if ($action === 'new') {
            $saleId = (int)$this->q($req, 'sale_id', '0');
            $sale = $saleId ? \SaleModel::find($saleId) : null;
            if (!$sale) {
                $recent = \SaleModel::all(['status' => 'completed'], $page);
                return $this->page('returns/pick_sale', compact('recent', 'saleId'), 'New Return');
            }
            $lines = \ReturnModel::returnableLines($saleId);
            $anyLeft = (bool)array_filter($lines, fn($l) => $l['returnable_qty'] > 0.005);
            $hasCust = !empty($sale['customer_id']);
            $serials = \Ims\Modules\Stock\Serials::returnable($ctx->requireBusiness(), array_column($lines, 'id'));
            return $this->page('returns/form', compact('saleId', 'sale', 'lines', 'anyLeft', 'hasCust', 'serials'), 'New Return');
        }
        $result = \ReturnModel::all($page);
        return $this->page('returns/list', compact('result'), 'Returns');
    }

    public function saveReturn(Request $req, Context $ctx): Response
    {
        if (!$this->returnsOpen($ctx)) return $this->to('index.php', 'error', 'Refunds on a later day are switched off in Settings.');
        $saleId = (int)$this->p($req, 'sale_id', '0');
        $lines = [];
        foreach ((is_array($req->post['lines'] ?? null) ? $req->post['lines'] : []) as $saleItemId => $l) {
            if (!is_array($l)) continue;
            $sn = is_array($l['serials'] ?? null) ? array_values(array_filter($l['serials'], 'is_string')) : [];
            $qty = $sn ? count($sn) : \Sanitize::decimal(is_scalar($l['quantity'] ?? null) ? (string)$l['quantity'] : '0');
            if ($qty > 0) $lines[] = ['sale_item_id' => (int)$saleItemId, 'quantity' => $qty, 'write_off' => !empty($l['write_off']), 'serials' => $sn];
        }
        $res = \ReturnModel::create($saleId, $lines, $this->p($req, 'refund_method', 'cash'), \Sanitize::string($this->p($req, 'reason'), 255));
        if ($res['success']) {
            $msg = "Return #{$res['return_id']} recorded." . (!empty($res['credit_note_id']) ? ' Credit note issued against the customer balance.' : '');
            return $this->to('returns.php?action=view&id=' . $res['return_id'], 'success', $msg);
        }
        return $this->to('returns.php' . ($saleId ? '?action=new&sale_id=' . $saleId : ''), 'error', $res['error']);
    }
}
