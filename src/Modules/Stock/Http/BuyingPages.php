<?php
declare(strict_types=1);

namespace Ims\Modules\Stock\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\Page;

// Enterprise stock pages: orders, reorder, suppliers, transfers, batches, units.
final class BuyingPages
{
    use Page;

    public function orders(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Purchasing is an Enterprise feature.');
        $tid = $ctx->requireBusiness();
        $statusTone = ['draft' => 'neutral', 'sent' => 'info', 'partial' => 'warning', 'received' => 'success', 'cancelled' => 'danger'];
        if (($id = (int)$this->q($req, 'id', '0')) > 0) {
            $po = \PurchaseOrderModel::find($id, $tid) ?? $this->notFound();
            $lines = \PurchaseOrderModel::lines($id, $tid);
            $grns = \PurchaseOrderModel::receipts($id, $tid);
            $canReceive = !in_array($po['status'], ['cancelled', 'received'], true);
            return $this->page('buying/po_detail', compact('po', 'lines', 'grns', 'canReceive', 'statusTone'), 'PO #' . $po['id']);
        }
        if (isset($req->query['new'])) {
            $suppliers = \SupplierModel::all($tid, true);
            $products = \ProductModel::allActive();
            // Products with other units can be ordered in them.
            $poUomEnabled = $ctx->feature('uom');
            $poUomMap = [];
            if ($poUomEnabled) {
                $uomRows = \UomModel::allByProduct();
                foreach ($products as $p) {
                    if ($rows = $uomRows[(int)$p['id']] ?? []) $poUomMap[$p['id']] = array_map(fn($u) => ['id' => (int)$u['id'], 'name' => $u['name']], $rows);
                }
            }
            return $this->page('buying/po_new', compact('suppliers', 'products', 'poUomEnabled', 'poUomMap'), 'New purchase order');
        }
        $result = \PurchaseOrderModel::all([], max(1, (int)$this->q($req, 'page', '1')), $tid);
        $pg = $result['pagination'];
        return $this->page('buying/po_list', compact('result', 'pg', 'statusTone'), 'Purchase Orders');
    }

    public function saveOrder(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Purchasing is an Enterprise feature.');
        $tid = $ctx->requireBusiness();
        $action = $this->p($req, 'action');
        $id = (int)$this->p($req, 'id', '0');
        $list = fn(string $k): array => is_array($req->post[$k] ?? null) ? $req->post[$k] : [];
        if ($action === 'create') {
            $qty = $list('quantity'); $cost = $list('unit_cost'); $uom = $list('uom_id');
            $lines = [];
            foreach ($list('product_id') as $i => $pid) {
                if (!is_scalar($pid)) continue;
                $lines[] = ['product_id' => (int)$pid, 'quantity' => (float)(is_scalar($qty[$i] ?? null) ? $qty[$i] : 0),
                            'unit_cost' => \Sanitize::money(is_scalar($cost[$i] ?? null) ? (string)$cost[$i] : '0'), 'uom_id' => (int)(is_scalar($uom[$i] ?? null) ? $uom[$i] : 0) ?: null];
            }
            [$ok, $res] = \PurchaseOrderModel::create((int)$this->p($req, 'supplier_id', '0'), \Sanitize::string($this->p($req, 'note'), 255),
                \Sanitize::date($this->p($req, 'expected_date')) ?: null, $lines, $tid);
            return $ok ? $this->to('purchase_orders.php?id=' . $res, 'success', 'Purchase order created.') : $this->to('purchase_orders.php?new=1', 'error', (string)$res);
        }
        if ($action === 'send' || $action === 'cancel') {
            [$ok, $e] = \PurchaseOrderModel::setStatus($id, $action === 'send' ? 'sent' : 'cancelled', $tid);
            return $this->result((bool)$ok, 'purchase_orders.php?id=' . $id, 'Updated.', (string)$e);
        }
        if ($action === 'receive') {
            $recv = [];
            foreach ($list('recv') as $lineId => $q) if (is_scalar($q) && (float)$q > 0) $recv[(int)$lineId] = (float)$q;
            $batchInfo = [];
            foreach ($list('batch') as $lineId => $b) {
                if (!is_array($b)) continue;
                $batchInfo[(int)$lineId] = ['code' => \Sanitize::string(is_scalar($b['code'] ?? null) ? (string)$b['code'] : '', 80),
                                            'expiry' => \Sanitize::date(is_scalar($b['expiry'] ?? null) ? (string)$b['expiry'] : '') ?: null];
            }
            $loc = $ctx->feature('locations') && (int)$this->p($req, 'location_id', '0') > 0 ? (int)$this->p($req, 'location_id') : null;
            if ($loc !== null && !\Permission::canUseLocation($loc, $tid)) return $this->to('purchase_orders.php?id=' . $id, 'error', 'You do not have access to that location.');
            [$ok, $e] = \PurchaseOrderModel::receive($id, $recv, \Sanitize::string($this->p($req, 'note'), 255), $tid, $batchInfo, $loc);
            return $this->result((bool)$ok, 'purchase_orders.php?id=' . $id, 'Goods received - stock updated.', (string)$e);
        }
        return $this->to('purchase_orders.php');
    }

    public function reorder(Request $req, Context $ctx): Response
    {
        if (!$ctx->feature('purchasing')) return $this->to('index.php', 'error', 'Reorder planning is an Enterprise feature.');
        $suggestions = \ReorderModel::suggestions();
        $draftable = count(array_filter($suggestions, fn($s) => $s['supplier_id'] !== null));
        return $this->page('buying/reorder', compact('suggestions', 'draftable'), 'Reorder Planning');
    }

    public function autodraft(Request $req, Context $ctx): Response
    {
        if (!$ctx->feature('purchasing')) return $this->to('index.php', 'error', 'Reorder planning is an Enterprise feature.');
        if ($this->p($req, 'action') !== 'autodraft') return $this->to('reorder.php');
        [$created, $skipped] = \ReorderModel::autoDraft();
        if ($created > 0) {
            $msg = "Drafted {$created} purchase order" . ($created === 1 ? '' : 's') . '.';
            if ($skipped) $msg .= " {$skipped} product(s) skipped - no known supplier.";
            return $this->to('purchase_orders.php', 'success', $msg);
        }
        return $this->to('reorder.php', 'error', $skipped ? "Nothing drafted - {$skipped} suggested product(s) have no supplier on any past PO." : 'Nothing to reorder right now.');
    }

    public function suppliers(Request $req, Context $ctx): Response
    {
        $this->any($ctx, ['suppliers.manage', 'purchasing.manage']);
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Suppliers are an Enterprise feature.');
        $suppliers = \SupplierModel::all();
        return $this->page('buying/suppliers', compact('suppliers'), 'Suppliers');
    }

    public function saveSupplier(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Suppliers are an Enterprise feature.');
        $data = [
            'name' => \Sanitize::string($this->p($req, 'name'), 160),
            'contact_name' => \Sanitize::string($this->p($req, 'contact_name'), 120),
            'email' => \Sanitize::string($this->p($req, 'email'), 200),
            'phone' => \Sanitize::string($this->p($req, 'phone'), 60),
            'terms' => \Sanitize::string($this->p($req, 'terms'), 200),
            'is_active' => isset($req->post['is_active']) ? 1 : 0,
        ];
        $id = (int)$this->p($req, 'id', '0');
        [$ok, $e] = match ($this->p($req, 'action')) {
            'create' => \SupplierModel::create($data),
            'update' => \SupplierModel::update($id, $data),
            'delete' => \SupplierModel::delete($id),
            default => [false, 'Unknown action.'],
        };
        return $this->result($ok, 'suppliers.php', 'Saved.', (string)$e);
    }

    public function transfers(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Transfers are an Enterprise feature.');
        $locations = \LocationModel::all(null, true);
        $fromLocations = \Permission::filterLocations($locations);
        $products = \ProductModel::allActive();
        $result = \TransferModel::all(max(1, (int)$this->q($req, 'page', '1')));
        return $this->page('buying/transfers', compact('locations', 'fromLocations', 'products', 'result'), 'Transfers');
    }

    public function moveStock(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Transfers are an Enterprise feature.');
        $act = $this->p($req, 'action', 'send');
        if ($act === 'receive' || $act === 'cancel') {
            $id = (int)$this->p($req, 'id', '0');
            [$ok, $e] = $act === 'receive' ? \TransferModel::receive($id) : \TransferModel::cancel($id);
            return $this->result($ok, 'transfers.php', $act === 'receive' ? 'Stock received.' : 'Transfer cancelled - stock is back at the source.', (string)$e);
        }
        $args = [(int)$this->p($req, 'product_id', '0'), (int)$this->p($req, 'from_location_id', '0'), (int)$this->p($req, 'to_location_id', '0'),
                 (float)$this->p($req, 'quantity', '0'), \Sanitize::string($this->p($req, 'note'), 255)];
        // "Move at once" skips the in-transit step.
        $instant = $this->p($req, 'instant') !== '';
        [$ok, $e] = $instant ? \TransferModel::transfer(...$args) : \TransferModel::dispatch(...$args);
        return $this->result($ok, 'transfers.php', $instant ? 'Stock transferred.' : 'Sent. It stays in transit until it is received.', (string)$e);
    }

    public function batches(Request $req, Context $ctx): Response
    {
        if (!$ctx->feature('batches')) return $this->to('index.php', 'error', 'Batch tracking is an Enterprise feature.');
        $expiring = \BatchModel::expiring(30);
        $result = \BatchModel::all(max(1, (int)$this->q($req, 'page', '1')));
        $tracked = array_filter(\ProductModel::allActive(), fn($p) => (int)($p['is_batch_tracked'] ?? 0) === 1);
        $pg = $result['pagination'];
        return $this->page('buying/batches', compact('expiring', 'result', 'tracked', 'pg'), 'Batches');
    }

    public function addBatch(Request $req, Context $ctx): Response
    {
        if (!$ctx->feature('batches')) return $this->to('index.php', 'error', 'Batch tracking is an Enterprise feature.');
        if ($this->p($req, 'action') !== 'add_batch') return $this->to('batches.php');
        $pid = (int)$this->p($req, 'product_id', '0');
        if (!\ProductModel::find($pid)) return $this->to('batches.php', 'error', 'Product not found.');
        if (!\BatchModel::isTracked($pid)) return $this->to('batches.php', 'error', 'That product is not batch-tracked. Enable it on the Units & Barcodes page first.');
        $r = \BatchModel::receiveStock($pid, \Sanitize::decimal($this->p($req, 'quantity', '0')), \Sanitize::string($this->p($req, 'code'), 80),
            \Sanitize::date($this->p($req, 'expiry_date')) ?: null, \Sanitize::money($this->p($req, 'unit_cost', '0')));
        return $this->result((bool)$r['success'], 'batches.php', 'Batch added.', (string)($r['error'] ?? ''));
    }

    public function units(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Units & barcodes are an Enterprise feature.');
        $pid = (int)$this->q($req, 'product', '0');
        $products = \ProductModel::allActive();
        $product = $pid ? \ProductModel::find($pid) : null;
        $uoms = $product ? \UomModel::forProduct($pid) : [];
        $barcodes = $product ? \BarcodeModel::forProduct($pid) : [];
        $batchOn = $ctx->feature('batches');
        return $this->page('buying/units', compact('pid', 'products', 'product', 'uoms', 'barcodes', 'batchOn'), 'Units & Barcodes');
    }

    public function saveUnits(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Units & barcodes are an Enterprise feature.');
        $pid = (int)$this->p($req, 'product_id', '0');
        if (!\ProductModel::find($pid)) return $this->to('product_units.php', 'error', 'Product not found.');
        $back = 'product_units.php?product=' . $pid;
        switch ($this->p($req, 'action')) {
            case 'save_identity':
                [$ok, $e] = \BarcodeModel::setSku($pid, \Sanitize::string($this->p($req, 'sku'), 64));
                if ($ok && $ctx->feature('batches')) {
                    \Database::query('UPDATE products SET is_batch_tracked = ? WHERE id = ? AND tenant_id = ?', [isset($req->post['is_batch_tracked']) ? 1 : 0, $pid, $ctx->requireBusiness()]);
                }
                return $this->result($ok, $back, 'Product identity saved.', (string)$e);
            case 'add_uom':
                [$ok, $e] = \UomModel::create($pid, \Sanitize::string($this->p($req, 'name'), 50), $this->p($req, 'factor'));
                return $this->result($ok, $back, 'Unit added.', (string)$e);
            case 'del_uom':
                [$ok, $e] = \UomModel::delete((int)$this->p($req, 'uom_id', '0'));
                return $this->result($ok, $back, 'Unit removed.', (string)$e);
            case 'add_barcode':
                [$ok, $e] = \BarcodeModel::create($pid, \Sanitize::string($this->p($req, 'barcode'), 64), ((int)$this->p($req, 'uom_id', '0')) ?: null);
                return $this->result($ok, $back, 'Barcode added.', (string)$e);
            case 'del_barcode':
                \BarcodeModel::delete((int)$this->p($req, 'barcode_id', '0'));
                return $this->to($back, 'success', 'Barcode removed.');
        }
        return $this->to($back);
    }
}
