<?php
declare(strict_types=1);

namespace Ims\Modules\Stock\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\Page;
use Ims\Modules\Day\Day;
use Ims\Modules\Stock\{Qty, Serials, Stock};

// Stock list, changes, intake, counts, and opening and closing the day.
final class StockPages
{
    use Page;

    private const REASONS = ['Unrecorded Sale', 'Spoilage / Damage', 'Internal Use', 'Counting Error'];

    private function locationParam(Context $ctx, string $value): ?int
    {
        return $ctx->feature('locations') && (int)$value > 0 ? (int)$value : null;
    }

    public function inventory(Request $req, Context $ctx): Response
    {
        $tid = $ctx->requireBusiness();
        if ($this->q($req, 'ajax') === 'onhand') {
            $loc = $this->locationParam($ctx, $this->q($req, 'loc'));
            try {
                if (!\Permission::canUseLocation($loc, $tid)) throw new \RuntimeException('No access to that location.');
                $q = Stock::onHandAt($tid, \Sanitize::int($this->q($req, 'pid', '0')), $loc);
                return Response::json(['ok' => true, 'qty' => fmt_qty(Qty::float($q), false), 'sn' => Serials::tracked($tid, \Sanitize::int($this->q($req, 'pid', '0')))]);
            } catch (\RuntimeException $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
            }
        }
        $status = $this->q($req, 'status');
        $listFilters = ['search' => $this->q($req, 'q'), 'status' => in_array($status, ['out', 'low', 'ok'], true) ? $status : '', 'category' => (int)$this->q($req, 'category', '0')];
        $canMoney = $ctx->can('financials.view');
        if ($this->q($req, 'export') === 'csv') return $this->inventoryCsv($ctx, $listFilters, $canMoney);
        if (isset($req->query['movements'])) return $this->productChanges($req, $ctx);
        if (isset($req->query['purchases'])) return $this->productPurchases($req, $ctx);

        $page = max(1, (int)$this->q($req, 'page', '1'));
        $result = \InventoryModel::all($page, null, $listFilters);
        $items = $result['data'];
        $pg = $result['pagination'];
        $total = $canMoney ? \InventoryModel::totalValue() : 0;
        $cats = \Database::fetchAll('SELECT id, name FROM categories WHERE tenant_id = ? ORDER BY name', [$tid]);
        $showPurchases = $ctx->feature('purchasing');
        $keep = array_filter(['q' => $listFilters['search'], 'category' => $listFilters['category'] ?: null]);
        $chipBase = BASE_URL . '/inventory.php' . ($keep ? '?' . http_build_query($keep) : '');
        $baseUrl = BASE_URL . '/inventory.php?' . http_build_query(array_filter(['q' => $listFilters['search'], 'status' => $listFilters['status'], 'category' => $listFilters['category'] ?: null])) . '&';
        $exportUrl = BASE_URL . '/inventory.php?export=csv' . ($keep ? '&' . http_build_query($keep) : '') . ($listFilters['status'] ? '&status=' . $listFilters['status'] : '');
        $hasSerials = Serials::inUse($tid);
        return $this->page('stock/inventory_list', compact('listFilters', 'canMoney', 'page', 'result', 'items', 'pg', 'total', 'cats', 'showPurchases', 'keep', 'chipBase', 'baseUrl', 'exportUrl', 'hasSerials'), 'Stock');
    }

    private function inventoryCsv(Context $ctx, array $filters, bool $canMoney): Response
    {
        $m = fn($k) => \Money::input((int)$k);
        $rows = array_map(fn($r) => $canMoney
            ? [$r['name'], $r['unit'], $r['category_name'], $r['quantity'], $m($r['cost_price']), $m($r['selling_price']), $m($r['inventory_value']), $r['reorder_level'], $r['stock_status']]
            : [$r['name'], $r['unit'], $r['category_name'], $r['quantity'], $m($r['selling_price']), $r['reorder_level'], $r['stock_status']], \InventoryModel::exportRows($filters));
        $head = $canMoney ? ['Product', 'Unit', 'Category', 'Quantity', 'Cost price', 'Selling price', 'Inventory value', 'Reorder level', 'Status']
                          : ['Product', 'Unit', 'Category', 'Quantity', 'Selling price', 'Reorder level', 'Status'];
        return Response::csv('inventory_' . $ctx->now()->format('Ymd_His') . '.csv', $head, $rows, false);
    }

    private function productChanges(Request $req, Context $ctx): Response
    {
        $productId = \Sanitize::int($this->q($req, 'movements', '0'));
        $product = \ProductModel::find($productId);
        if (!$product) $this->notFound();
        $filters = ['type' => $this->q($req, 'type'), 'from' => \Sanitize::date($this->q($req, 'from')) ?? '', 'to' => \Sanitize::date($this->q($req, 'to')) ?? ''];
        $page = max(1, (int)$this->q($req, 'page', '1'));
        $result = \InventoryModel::movements($productId, $filters, $page);
        $moves = $result['data'];
        $pg = $result['pagination'];
        $summary = \InventoryModel::movementSummary($productId, $filters);
        $baseUrl = BASE_URL . '/inventory.php?movements=' . $productId . '&' . http_build_query(array_filter($filters));
        return $this->page('stock/inventory_changes', compact('productId', 'product', 'filters', 'page', 'result', 'moves', 'pg', 'summary', 'baseUrl'), 'Stock changes');
    }

    private function productPurchases(Request $req, Context $ctx): Response
    {
        if (!$ctx->feature('purchasing')) return $this->to('inventory.php');
        $productId = \Sanitize::int($this->q($req, 'purchases', '0'));
        $product = \ProductModel::find($productId);
        if (!$product) $this->notFound();
        $history = \PurchaseOrderModel::historyForProduct($productId);
        $vendors = []; $totalQty = 0.0; $totalSpent = 0;
        foreach ($history as $h) {
            $vendors[$h['supplier_name']] = ($vendors[$h['supplier_name']] ?? 0) + (float)$h['quantity'];
            $totalQty += (float)$h['quantity'];
            $totalSpent += (int)$h['line_total'];
        }
        return $this->page('stock/inventory_purchases', compact('productId', 'product', 'history', 'vendors', 'totalQty', 'totalSpent'), 'Purchase history');
    }

    public function adjust(Request $req, Context $ctx): Response
    {
        $tid = $ctx->requireBusiness();
        $productId = \Sanitize::int($this->p($req, 'product_id', '0'));
        $note = \Sanitize::string($this->p($req, 'note'));
        $count = $this->p($req, 'count');
        $seen = $this->p($req, 'seen');
        $loc = $this->locationParam($ctx, $this->p($req, 'location_id'));
        $reason = $this->p($req, 'reason');
        if (!preg_match('/^\d+(\.\d{1,4})?$/', $count) || !preg_match('/^\d+(\.\d{1,4})?$/', $seen)) return $this->to('inventory.php', 'error', 'Type the stock as a number with at most 4 decimals.');
        $dir = \Ims\Modules\Stock\Qty::of($count) <=> \Ims\Modules\Stock\Qty::of($seen);
        if ($dir !== 0 && !in_array($reason, $dir < 0 ? Stock::LOSS_REASONS : Stock::GAIN_REASONS, true)) {
            return $this->to('inventory.php', 'error', $dir < 0 ? 'Choose why stock is lower.' : 'Choose why stock is higher.');
        }
        if (!\Permission::canUseLocation($loc, $tid)) return $this->to('inventory.php', 'error', 'You do not have access to that location.');
        $note = $note !== '' ? $note : (Stock::REASONS[$reason] ?? 'Adjustment');
        try {
            $sn = $dir !== 0 && Serials::tracked($tid, $productId) ? Serials::parse($this->p($req, 'serials')) : [];
            if ($sn && Qty::of((string)count($sn)) !== abs(Qty::of($count) - Qty::of($seen))) return $this->to('inventory.php', 'error', 'Name one serial number for each unit, or leave the serials empty.');
            $d = \Database::transaction(function () use ($tid, $productId, $count, $seen, $note, $loc, $dir, $reason, $sn, $ctx) {
                $d = Stock::countIfUnchanged($tid, $productId, $count, $seen, $note, $loc, $dir !== 0 ? $reason : null);
                if ($sn && $dir < 0) Serials::remove($tid, $productId, $sn, $ctx->userId, $note);
                if ($sn && $dir > 0) Serials::receive($tid, $productId, $sn, 'found', null, null, $ctx->userId, $note);
                return $d;
            }, retry: true);
            \AuditModel::log('stock.adjust', 'product', $productId, ['quantity' => $seen], ['quantity' => $count, 'delta' => $d, 'reason' => $reason, 'note' => $note, 'location_id' => $loc, 'serials' => $sn]);
            return $this->to('inventory.php', 'success', $d == 0 ? 'No change: stock already matched.' : 'Stock updated.');
        } catch (\RuntimeException $e) {
            return $this->to('inventory.php', 'error', $e->getMessage());
        }
    }

    public function movements(Request $req, Context $ctx): Response
    {
        $tid = $ctx->requireBusiness();
        $cats = \InventoryModel::CATEGORIES;
        $cat = isset($cats[$this->q($req, 'cat')]) ? $this->q($req, 'cat') : '';
        $filters = [
            'product_id' => \Sanitize::int($this->q($req, 'product_id', '0')),
            'category' => $cat,
            'type' => $this->q($req, 'type'),
            'from' => \Sanitize::date($this->q($req, 'from')) ?? $ctx->now()->modify('-7 days')->format('Y-m-d'),
            'to' => \Sanitize::date($this->q($req, 'to')) ?? $ctx->today(),
        ];
        $showLoc = $ctx->feature('locations');
        if (isset($req->query['export'])) {
            $rows = [];
            $page = 1;
            do {
                $res = \InventoryModel::allMovements($tid, $filters, $page);
                foreach ($res['data'] as $r) {
                    [$refLabel] = \InventoryModel::referenceOf($r['reference_type'] ?? null, $r['reference_id'] ? (int)$r['reference_id'] : null);
                    $rows[] = [$r['created_at'], $r['product_name'], $r['unit'], $cats[\InventoryModel::categoryOf($r['movement_type'])]['label'], \InventoryModel::typeLabel($r['movement_type']),
                               $r['quantity'], $r['balance_after'] ?? '', $refLabel, $r['done_by'] ?? '', $r['location_name'] ?? ($showLoc ? 'Main' : ''), $r['notes']];
                }
                $page++;
            } while ($page <= $res['pagination']['totalPages']);
            $head = ['Date/Time', 'Product', 'Unit', 'Category', 'Type', 'Change', 'Balance after', 'Reference', 'Done by', 'Location', 'Notes'];
            return Response::csv('stock_changes_' . $filters['from'] . '_' . $filters['to'] . '.csv', $head, $rows, false);
        }
        $page = max(1, (int)$this->q($req, 'page', '1'));
        $result = \InventoryModel::allMovements($tid, $filters, $page);
        $moves = $result['data'];
        $pg = $result['pagination'];
        $summary = \InventoryModel::categorySummary($tid, $filters);
        $allCount = array_sum(array_column($summary, 'count'));
        $products = \ProductModel::allActive();
        $keep = ['product_id' => $filters['product_id'], 'from' => $filters['from'], 'to' => $filters['to']];
        $link = fn(array $extra = []) => BASE_URL . '/movements.php?' . http_build_query(array_filter($keep + $extra, fn($v) => $v !== '' && $v !== 0 && $v !== null));
        $baseUrl = $link(['cat' => $cat, 'type' => $filters['type']]);
        $qty = fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ','), '0'), '.');
        $typesIn = $cat ? $cats[$cat]['types'] : array_merge(...array_column($cats, 'types'));
        return $this->page('stock/movements', compact('tid', 'cats', 'cat', 'filters', 'showLoc', 'page', 'result', 'moves', 'pg', 'summary', 'allCount', 'products', 'keep', 'link', 'baseUrl', 'qty', 'typesIn'), 'Stock changes');
    }

    public function serials(Request $req, Context $ctx): Response
    {
        $tid = $ctx->requireBusiness();
        $q = trim(mb_substr($this->q($req, 'q'), 0, Serials::MAX));
        $found = $q !== '' ? Serials::find($tid, $q) : [];
        return $this->page('stock/serials', compact('q', 'found'), 'Find a serial');
    }

    public function intake(Request $req, Context $ctx): Response
    {
        if ($this->q($req, 'ajax') === 'scan') {
            $hit = \BarcodeModel::resolve($this->q($req, 'code'));
            return Response::json($hit ? [
                'product_id' => (int)$hit['product_id'], 'name' => $hit['name'], 'unit' => $hit['unit'],
                'is_batch_tracked' => (bool)$hit['is_batch_tracked'] && $ctx->feature('batches'),
                'track_serials' => Serials::tracked($ctx->requireBusiness(), (int)$hit['product_id']),
                // Naira, for the form field.
                'cost_price' => ((int)$hit['cost_price']) / 100,
            ] : ['error' => 'No product has this code yet.', 'unknown' => true]);
        }
        $csrfToken = \CSRF::token();
        $canCreate = $ctx->can('products.manage');
        $cats = $canCreate ? \Database::fetchAll('SELECT id, name FROM categories WHERE tenant_id = ? ORDER BY name', [$ctx->requireBusiness()]) : [];
        return $this->page('stock/intake', compact('csrfToken', 'canCreate', 'cats'), 'Add new stock');
    }

    public function receive(Request $req, Context $ctx): Response
    {
        if ($this->p($req, 'ajax') === 'create') return Response::json($this->createScanned($req, $ctx));
        if ($this->p($req, 'ajax') !== 'receive') return $this->to('stock_intake.php');
        $pid = (int)$this->p($req, 'product_id', '0');
        $product = \ProductModel::find($pid);
        if (!$product) return Response::json(['success' => false, 'error' => 'Product not found.']);
        if ((int)$product['track_serials'] === 1) return Response::json($this->receiveSerials($req, $ctx, $product) + ['product_name' => $product['name'], 'unit' => $product['unit']]);
        $result = \BatchModel::receiveStock($pid, \Sanitize::decimal($this->p($req, 'quantity', '0')), \Sanitize::string($this->p($req, 'code'), 80) ?: null,
            \Sanitize::date($this->p($req, 'expiry_date')) ?: null, \Sanitize::money($this->p($req, 'unit_cost', '0')));
        return Response::json($result + ['product_name' => $product['name'], 'unit' => $product['unit']]);
    }

    // An unknown code becomes a product, with its first stock.
    private function createScanned(Request $req, Context $ctx): array
    {
        if (!$ctx->can('products.manage')) return ['success' => false, 'error' => 'You may not add products.'];
        $tid = $ctx->requireBusiness();
        $code = trim(\Sanitize::string($this->p($req, 'code'), 64));
        if ($code === '') return ['success' => false, 'error' => 'Scan or type the code first.'];
        if (\BarcodeModel::resolve($code, $tid)) return ['success' => false, 'error' => 'That code already belongs to a product. Scan it again.'];
        $qty = $this->p($req, 'quantity', '0');
        if (!preg_match('/^\d+(\.\d{1,4})?$/', $qty) || Qty::of($qty) <= 0) return ['success' => false, 'errors' => ['quantity' => 'Type how many came in.']];
        $in = ['name' => $this->p($req, 'name'), 'category_id' => $this->p($req, 'category_id'), 'selling_price' => $this->p($req, 'selling_price'),
               'cost_price' => $this->p($req, 'cost_price'), 'unit' => $this->p($req, 'unit') ?: 'pieces', 'initial_quantity' => '0'];
        try {
            $r = \Database::transaction(function () use ($ctx, $tid, $in, $code, $qty, $req) {
                [$ok, $res] = (new \Ims\Modules\Catalog\CatalogService())->saveProduct($ctx, null, $in, null, $req->ip);
                if (!$ok) throw new \DomainException(json_encode($res));
                $pid = (int)$res;
                \Database::query('UPDATE products SET sku = ? WHERE id = ? AND tenant_id = ?', [$code, $pid, $tid]);
                $cost = (int)\Database::fetchValue('SELECT cost_price FROM products WHERE id = ?', [$pid]);
                $now = Stock::post($tid, $pid, $qty, 'intake', null, 'Stock intake, new product', null, $cost > 0 ? $cost : null);
                return ['success' => true, 'product_id' => $pid, 'new_quantity' => $now];
            });
        } catch (\DomainException $e) {
            return ['success' => false, 'errors' => json_decode($e->getMessage(), true) ?: ['name' => 'Could not add this product.']];
        }
        \AuditModel::log('stock.intake', 'product', $r['product_id'], null, ['quantity' => $qty, 'new_product' => true, 'code' => $code], $tid);
        return $r + ['product_name' => (string)$in['name'], 'unit' => (string)$in['unit'], 'quantity' => $qty];
    }

    // Serial products: the serials set the quantity.
    private function receiveSerials(Request $req, Context $ctx, array $product): array
    {
        $tid = $ctx->requireBusiness();
        $pid = (int)$product['id'];
        $batch = $ctx->feature('batches') && (int)$product['is_batch_tracked'] === 1;
        $code = \Sanitize::string($this->p($req, 'code'), 80);
        if ($batch && $code === '') return ['success' => false, 'error' => 'A batch code is required for this product.'];
        try {
            $sn = Serials::parse($this->p($req, 'serials'));
            if (!$sn) return ['success' => false, 'error' => 'Add one serial number for each unit.'];
            $cost = \Sanitize::money($this->p($req, 'unit_cost', '0'));
            $expiry = \Sanitize::date($this->p($req, 'expiry_date')) ?: null;
            $qty = \Database::transaction(function () use ($tid, $pid, $sn, $cost, $batch, $code, $expiry, $ctx) {
                Stock::lock($tid, [$pid]);
                $ref = $batch ? \BatchModel::addBatch($pid, $code, $expiry, count($sn), $cost, null, $tid) : null;
                $now = Stock::post($tid, $pid, count($sn), 'intake', $ref, 'Stock intake, ' . count($sn) . ' serial' . (count($sn) === 1 ? '' : 's'), null, $cost > 0 ? $cost : null);
                Serials::receive($tid, $pid, $sn, 'received', 'intake', $ref, $ctx->userId);
                return $now;
            });
        } catch (\RuntimeException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
        \AuditModel::log('stock.intake', 'product', $pid, null, ['quantity' => count($sn), 'serials' => $sn, 'unit_cost' => $cost], $tid);
        return ['success' => true, 'new_quantity' => $qty, 'quantity' => count($sn)];
    }

    // One location at a time when the business has several.
    private function countLocation(Request $req, Context $ctx): array
    {
        $locs = $ctx->feature('locations') ? \Permission::filterLocations(\LocationModel::all(null, true)) : [];
        $restricted = \Permission::allowedLocationIds() !== null;
        $want = (int)($this->p($req, 'location_id') ?: $this->q($req, 'location', '0'));
        $loc = ($want && isset(array_column($locs, 'name', 'id')[$want]) && (count($locs) > 1 || $restricted)) ? $want : null;
        if ($restricted && $loc === null && $locs) $loc = (int)$locs[0]['id'];
        return [$locs, $loc];
    }

    public function count(Request $req, Context $ctx): Response
    {
        [$countLocs, $countLoc] = $this->countLocation($req, $ctx);
        $restricted = \Permission::allowedLocationIds() !== null;
        $products = \CycleCountModel::products(null, $countLoc);
        return $this->page('stock/count', compact('countLocs', 'countLoc', 'restricted', 'products'), 'Count stock');
    }

    public function saveCount(Request $req, Context $ctx): Response
    {
        [, $countLoc] = $this->countLocation($req, $ctx);
        $back = 'cycle_count.php' . ($countLoc ? '?location=' . $countLoc : '');
        $notes = is_array($req->post['note'] ?? null) ? $req->post['note'] : [];
        $counts = [];
        foreach ((is_array($req->post['counted'] ?? null) ? $req->post['counted'] : []) as $pid => $val) {
            // Only products someone actually counted.
            if (!is_scalar($val) || $val === '') continue;
            $counts[] = ['product_id' => (int)$pid, 'counted' => \Sanitize::decimal((string)$val), 'note' => \Sanitize::string(is_string($notes[$pid] ?? null) ? $notes[$pid] : '', 500)];
        }
        if (!$counts) return $this->to($back, 'error', 'Enter a counted quantity for at least one product.');
        try {
            $n = \CycleCountModel::record($counts, null, $countLoc);
            return $this->to($back, 'success', $n > 0 ? "Cycle count recorded - {$n} product" . ($n === 1 ? '' : 's') . ' adjusted.' : 'Cycle count recorded - all counted products already matched.');
        } catch (\Throwable $e) {
            return $this->to($back, 'error', 'Cycle count failed. Please try again.');
        }
    }

    // Days that run themselves send counting to the count page.
    private function automatic(Context $ctx): ?Response
    {
        return Day::automatic($ctx->requireBusiness()) ? $this->to('cycle_count.php', 'success', 'Days now open and close by themselves at midnight. Count your stock here any time.') : null;
    }

    private function pastDate(Request $req, Context $ctx): string
    {
        $date = \Sanitize::date($this->q($req, 'date')) ?? $ctx->today();
        return $date > $ctx->today() ? $ctx->today() : $date;
    }

    public function opening(Request $req, Context $ctx): Response
    {
        $this->any($ctx, ['day.open', 'day.close']);
        $gate = isset($req->query['gate']);
        if ($gate && ($r = $this->automatic($ctx))) return $r;
        if (!$gate) {
            $date = $this->pastDate($req, $ctx);
            $products = \OpeningStockModel::getForDate($date);
            return $this->page('day/opening_history', compact('date', 'products'), 'Opening stock');
        }
        $date = $ctx->today();
        $products = \OpeningStockModel::getForDate($date);
        $reasons = self::REASONS;
        return $this->page('day/opening_form', compact('date', 'products', 'reasons'), 'Open business day');
    }

    public function openDay(Request $req, Context $ctx): Response
    {
        if ($r = $this->automatic($ctx)) return $r;
        $tid = $ctx->requireBusiness();
        $date = $ctx->today();
        $suggested = array_column(\OpeningStockModel::getForDate($date), 'suggested_quantity', 'product_id');
        $field = fn(string $k, $pid, int $max = 500) => is_array($req->post[$k] ?? null) && is_string($req->post[$k][$pid] ?? null) ? \Sanitize::string($req->post[$k][$pid], $max) : '';
        $counts = []; $notes = [];
        foreach ((is_array($req->post['qty'] ?? null) ? $req->post['qty'] : []) as $pid => $qty) {
            $pid = (int)$pid;
            $counts[$pid] = is_string($qty) ? $qty : '';
            // A reason applies only when the count differs.
            $differs = is_numeric($counts[$pid]) && abs((float)$counts[$pid] - (float)($suggested[$pid] ?? 0)) > 0.00005;
            $reason = $differs ? $field('reason', $pid, 100) : '';
            $text = implode(' ', array_filter([$field('notes', $pid), $differs ? $field('custom_note', $pid) : '']));
            $notes[$pid] = trim(($reason !== '' ? "[{$reason}] " : '') . $text);
        }
        try {
            Day::open($tid, $date, $counts, $notes);
            \AuditModel::log('day.open', 'business_day', null, null, ['date' => $date]);
            return $this->to('index.php', 'success', 'Business day opened successfully.');
        } catch (\RuntimeException $e) {
            return $this->to('opening_stock.php?gate=1', 'error', $e->getMessage());
        } catch (\Exception $e) {
            \Logger::error('Open day failed: ' . $e->getMessage());
            return $this->to('opening_stock.php?gate=1', 'error', 'Failed to open the business day.');
        }
    }

    public function closing(Request $req, Context $ctx): Response
    {
        $this->any($ctx, ['day.open', 'day.close', 'day.reopen']);
        $gate = isset($req->query['gate']);
        if ($gate && ($r = $this->automatic($ctx))) return $r;
        $date = $this->pastDate($req, $ctx);
        if (!$gate) {
            $products = \ClosingStockModel::getForDate($date);
            $canClose = \BusinessDayModel::isOpenOn($date) && \ReconPolicy::isManual();
            return $this->page('day/closing_history', compact('date', 'products', 'canClose'), 'Closing stock');
        }
        // An open day: today, or a past day left open.
        if (!\BusinessDayModel::isOpenOn($date)) {
            if (\BusinessDayModel::isClosedOn($date) && $ctx->can('day.reopen')) return $this->page('day/closing_reopen', compact('date'), 'Closing stock');
            return $this->to('index.php', 'error', 'No open business day for that date to close. Open the day from the dashboard first.');
        }
        $products = \ClosingStockModel::getForDate($date);
        $reasons = self::REASONS;
        return $this->page('day/closing_form', compact('date', 'products', 'reasons'), 'Close business day');
    }

    public function closeDay(Request $req, Context $ctx): Response
    {
        $reopen = $this->p($req, 'action') === 'reopen';
        $ctx->authorize($reopen ? 'day.reopen' : 'day.close');
        if ($r = $this->automatic($ctx)) return $r;
        $tid = $ctx->requireBusiness();
        $date = \Sanitize::date($this->p($req, 'record_date')) ?? $ctx->today();
        if ($reopen) {
            try {
                Day::reopen($tid, $date);
                \AuditModel::log('day.reopen', 'business_day', null, ['status' => 'closed'], ['date' => $date, 'status' => 'open']);
                return $this->to('index.php', 'success', 'The day is open again. This was recorded.');
            } catch (\RuntimeException $e) {
                return $this->to('index.php', 'error', $e->getMessage());
            }
        }
        $arr = fn(string $k) => is_array($req->post[$k] ?? null) ? $req->post[$k] : [];
        $str = fn(string $k, $pid, int $max = 500) => \Sanitize::string(is_string($arr($k)[$pid] ?? null) ? $arr($k)[$pid] : '', $max);
        $counts = []; $notes = []; $reasons = [];
        foreach ($arr('physical_qty') as $pid => $qty) {
            $pid = (int)$pid;
            $counts[$pid] = is_string($qty) ? $qty : '';
            $notes[$pid] = $str('notes', $pid);
            $reasons[$pid] = ['reason' => $str('reason', $pid, 100), 'note' => $str('custom_note', $pid)];
        }
        $back = 'closing_stock.php?gate=1&date=' . $date;
        try {
            $r = Day::close($tid, $date, $counts, $notes, $reasons);
            \AuditModel::log('day.close', 'business_day', null, null, ['date' => $date] + $r);
            return $this->to('index.php', 'success', 'Business day closed. ' . $r['counted'] . ' counted, ' . $r['not_counted'] . ' not counted.');
        } catch (\RuntimeException $e) {
            return $this->to($back, 'error', $e->getMessage());
        } catch (\Exception $e) {
            \Logger::error('Close day failed: ' . $e->getMessage());
            return $this->to($back, 'error', 'Failed to close the business day.');
        }
    }
}
