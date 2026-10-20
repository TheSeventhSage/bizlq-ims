<?php
/**
 * PurchaseOrderModel - purchase orders and goods receipts (FR-PUR-02/03/04/06).
 *
 * Lifecycle: draft → sent → partial → received (or cancelled). Receiving a PO creates a
 * Goods-Received Note (GRN) that, in one transaction: posts a typed 'purchase' stock-in
 * movement per line (append-only, FR-RECON-08), creates a FIFO cost lot per line
 * (FR-PUR-04), and advances the received quantities. Enterprise-tier only.
 */
class PurchaseOrderModel
{
    public static function all(array $filters = [], int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $where = ['po.tenant_id = ?']; $params = [$tenantId];
        if (!empty($filters['status'])) { $where[] = 'po.status = ?'; $params[] = $filters['status']; }
        $whereStr = 'WHERE ' . implode(' AND ', $where);

        $total = (int)Database::fetchValue("SELECT COUNT(*) FROM purchase_orders po {$whereStr}", $params);
        $pg    = paginate($total, $page);
        $rows  = Database::fetchAll(
            "SELECT po.*, s.name AS supplier_name,
                    (SELECT COUNT(*) FROM po_lines l WHERE l.po_id = po.id) AS line_count
             FROM purchase_orders po
             JOIN suppliers s ON s.id = po.supplier_id
             {$whereStr}
             ORDER BY po.created_at DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$pg['perPage'], $pg['offset']])
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne(
            "SELECT po.*, s.name AS supplier_name FROM purchase_orders po
             JOIN suppliers s ON s.id = po.supplier_id
             WHERE po.id = ? AND po.tenant_id = ?",
            [$id, $tenantId]
        );
    }

    /**
     * Received-purchase history for a single product (backlog H1): every goods-receipt line for
     * the product, with the vendor it came from, newest first. Reads existing purchasing data
     * (no schema change). Empty for a product never received through a purchase order.
     */
    public static function historyForProduct(int $productId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT gr.created_at AS received_at, s.name AS supplier_name,
                    gl.quantity, gl.unit_cost, ROUND(gl.quantity * gl.unit_cost) AS line_total,
                    gr.po_id, gr.id AS grn_id
             FROM grn_lines gl
             JOIN goods_receipts gr ON gr.id = gl.grn_id
             JOIN suppliers s ON s.id = gr.supplier_id
             WHERE gl.product_id = ? AND gl.tenant_id = ?
             ORDER BY gr.created_at DESC, gl.id DESC",
            [$productId, $tenantId]
        );
    }

    public static function lines(int $poId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT l.*, p.name AS product_name, p.unit
             FROM po_lines l JOIN products p ON p.id = l.product_id
             WHERE l.po_id = ? AND l.tenant_id = ? ORDER BY l.id",
            [$poId, $tenantId]
        );
    }

    public static function receipts(int $poId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll('SELECT * FROM goods_receipts WHERE po_id = ? AND tenant_id = ? ORDER BY id DESC', [$poId, $tenantId]);
    }

    /** Create a draft PO. $lines = [['product_id','quantity','unit_cost' (kobo)], ...]. */
    public static function create(int $supplierId, string $note, ?string $expectedDate, array $lines, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        if (!SupplierModel::find($supplierId, $tenantId)) return [false, 'Choose a valid supplier.'];

        $uomEnabled = class_exists('Tier') && Tier::feature('uom');
        $clean = [];
        foreach ($lines as $l) {
            $pid = (int)($l['product_id'] ?? 0);
            $qty = round((float)($l['quantity'] ?? 0), 4);
            $cost = (int)($l['unit_cost'] ?? 0);
            if ($pid <= 0 || $qty <= 0) continue;
            // FR-UOM-01: order in an alternate unit; store the factor so receipt converts to base.
            $uomId  = ($uomEnabled && !empty($l['uom_id'])) ? (int)$l['uom_id'] : null;
            $factor = UomModel::factor($uomId, $pid, $tenantId);
            $clean[] = ['product_id' => $pid, 'quantity' => $qty, 'unit_cost' => $cost,
                        'uom_id' => $uomId, 'uom_factor' => $factor];
        }
        if (!$clean) return [false, 'Add at least one product line.'];

        Database::beginTransaction();
        try {
            $subtotal = 0;
            foreach ($clean as $l) $subtotal += Money::mulQty($l['unit_cost'], $l['quantity']);

            Database::query(
                'INSERT INTO purchase_orders (tenant_id, supplier_id, status, note, expected_date, subtotal, created_by)
                 VALUES (?, ?, "draft", ?, ?, ?, ?)',
                [$tenantId, $supplierId, $note ?: null, $expectedDate ?: null, $subtotal, $_SESSION['user_id'] ?? null]
            );
            $poId = (int)Database::lastInsertId();
            foreach ($clean as $l) {
                // FR-TAX-05: capture the input-tax rate in force now, so the VAT report values
                // receipts at the rate that actually applied. 0 when tax isn't configured.
                $rate = (class_exists('Tier') && Tier::feature('tax')) ? \Ims\Modules\Tax\TaxService::resolve($tenantId, (int)$l['product_id'])['rate'] : 0.0;
                Database::query(
                    'INSERT INTO po_lines (tenant_id, po_id, product_id, uom_id, uom_factor, quantity_ordered, unit_cost, tax_rate) VALUES (?,?,?,?,?,?,?,?)',
                    [$tenantId, $poId, $l['product_id'], $l['uom_id'], $l['uom_factor'], $l['quantity'], $l['unit_cost'], $rate]
                );
            }
            Database::commit();
            AuditModel::log('purchase.create', 'purchase_order', $poId, null, ['supplier_id' => $supplierId, 'subtotal' => $subtotal, 'lines' => count($clean)], $tenantId);
            return [true, $poId];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('PO create failed: ' . $e->getMessage());
            return [false, 'Could not create the purchase order.'];
        }
    }

    public static function setStatus(int $id, string $status, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $po = self::find($id, $tenantId);
        if (!$po) return [false, 'Purchase order not found.'];
        // The status change waits for any receipt in progress.
        Database::beginTransaction();
        $now = Database::fetchValue('SELECT status FROM purchase_orders WHERE id = ? AND tenant_id = ? FOR UPDATE', [$id, $tenantId]);
        $po['status'] = $now !== false ? $now : $po['status'];
        if ($status === 'sent' && $po['status'] !== 'draft') { Database::rollback(); return [false, 'Only a draft can be sent.']; }
        if ($status === 'cancelled' && in_array($po['status'], ['received', 'cancelled'], true)) {
            Database::rollback();
            return [false, 'This order can no longer be cancelled.'];
        }
        Database::query('UPDATE purchase_orders SET status = ? WHERE id = ? AND tenant_id = ?', [$status, $id, $tenantId]);
        Database::commit();
        AuditModel::log('purchase.status', 'purchase_order', $id, ['status' => $po['status']], ['status' => $status], $tenantId);
        return [true, ''];
    }

    /**
     * Receive goods against a PO (FR-PUR-03/04/06). $receive = [po_line_id => quantity].
     * Atomically creates a GRN, posts typed stock-in movements, creates cost lots, and advances
     * received quantities + PO status. Never receives more than a line's outstanding quantity.
     * $batchInfo = [po_line_id => ['code'=>?, 'expiry'=>?]] supplies batch details for
     * batch-tracked products (FR-BATCH-01); ignored for untracked products and SMB.
     */
    public static function receive(int $poId, array $receive, string $note = '', ?int $tenantId = null, array $batchInfo = [], ?int $locationId = null): array
    {
        $tenantId ??= Tenant::id();
        $po = self::find($poId, $tenantId);
        if (!$po) return [false, 'Purchase order not found.'];
        if (in_array($po['status'], ['cancelled', 'received'], true)) {
            return [false, 'This purchase order cannot receive more goods.'];
        }

        $lines = self::lines($poId, $tenantId);
        $byId  = array_column($lines, null, 'id');

        // Validate the requested receipt against outstanding quantities.
        $toReceive = [];
        foreach ($receive as $lineId => $qty) {
            $lineId = (int)$lineId; $qty = round((float)$qty, 4);
            if ($qty <= 0) continue;
            if (!isset($byId[$lineId])) return [false, 'Unknown order line.'];
            $line = $byId[$lineId];
            $outstanding = (float)$line['quantity_ordered'] - (float)$line['quantity_received'];
            if ($qty - $outstanding > 0.0000001) {
                return [false, "Cannot receive more than outstanding for {$line['product_name']} (max {$outstanding})."];
            }
            $toReceive[$lineId] = $qty;
        }
        if (!$toReceive) return [false, 'Enter at least one quantity to receive.'];

        if ($locationId !== null && !LocationModel::find($locationId, $tenantId)) return [false, 'Choose one of your locations.'];
        Database::beginTransaction();
        try {
            // Over-receipt is checked again under the order's lock (plan 3.8).
            $st = Database::fetchValue('SELECT status FROM purchase_orders WHERE id = ? AND tenant_id = ? FOR UPDATE', [$poId, $tenantId]);
            if (in_array($st, ['cancelled', 'received'], true)) { Database::rollback(); return [false, 'This purchase order cannot receive more goods.']; }
            $locked = array_column(Database::fetchAll('SELECT id, quantity_ordered, quantity_received FROM po_lines WHERE po_id = ? AND tenant_id = ? ORDER BY id FOR UPDATE', [$poId, $tenantId]), null, 'id');
            foreach ($toReceive as $lineId => $qty) {
                if ($qty - ((float)$locked[$lineId]['quantity_ordered'] - (float)$locked[$lineId]['quantity_received']) > 0.0000001) {
                    Database::rollback();
                    return [false, "Cannot receive more than outstanding for {$byId[$lineId]['product_name']}; it was received meanwhile."];
                }
            }
            Database::query(
                'INSERT INTO goods_receipts (tenant_id, po_id, supplier_id, note, received_by) VALUES (?,?,?,?,?)',
                [$tenantId, $poId, $po['supplier_id'], $note ?: null, $_SESSION['user_id'] ?? null]
            );
            $grnId = (int)Database::lastInsertId();

            foreach ($toReceive as $lineId => $qty) {
                $line = $byId[$lineId];
                $cost = (int)$line['unit_cost'];     // kobo per ORDERED unit (e.g. per carton)

                // FR-UOM-01: a PO line may be ordered in an alternate unit. `$qty` above is in the
                // ordered unit (its outstanding is tracked that way, and VAT input tax = qty × cost
                // stays correct in ordered units). Convert to BASE units for what actually enters
                // stock, and cost each base unit accordingly. factor 1 ⇒ no-op (SMB / no UoM).
                $factor   = max((float)($line['uom_factor'] ?? 1), 0.0000001);
                $baseQty  = round($qty * $factor, 4);
                $baseCost = Money::perUnit($cost, $factor);   // kobo per base unit, so lot value == qty x cost

                Database::query(
                    'INSERT INTO grn_lines (tenant_id, grn_id, po_line_id, product_id, quantity, unit_cost) VALUES (?,?,?,?,?,?)',
                    [$tenantId, $grnId, $lineId, $line['product_id'], $qty, $cost]
                );
                $grnLineId = (int)Database::lastInsertId();

                // FR-BATCH-01: a batch-tracked product receives into a batch. Its code/expiry
                // come from the receive form keyed by po_line_id; default the code to the GRN ref.
                $batchId = null;
                if (class_exists('BatchModel') && BatchModel::isTracked((int)$line['product_id'], $tenantId)) {
                    $bInfo  = $batchInfo[$lineId] ?? [];
                    $code   = trim((string)($bInfo['code'] ?? '')) ?: "GRN{$grnId}-{$lineId}";
                    $expiry = ($bInfo['expiry'] ?? '') ?: null;
                    $batchId = BatchModel::addBatch((int)$line['product_id'], $code, $expiry, $baseQty, $baseCost, $grnLineId, $tenantId);
                    Database::query('UPDATE grn_lines SET batch_id = ? WHERE id = ?', [$batchId, $grnLineId]);
                }

                // Typed, append-only stock-in referencing this GRN (FR-PUR-03 / FR-RECON-08).
                // The receipt carries its cost; Costing opens the lot.
                InventoryModel::postMovement((int)$line['product_id'], $baseQty, 'purchase', $grnId, "GRN #{$grnId} (PO #{$poId})", $tenantId, $locationId, $baseCost, $grnLineId);
                // Advance the line (in ordered units).
                Database::query('UPDATE po_lines SET quantity_received = quantity_received + ? WHERE id = ? AND tenant_id = ?', [$qty, $lineId, $tenantId]);
            }

            // Recompute PO status from line completion.
            $fresh = self::lines($poId, $tenantId);
            $allDone = true; $anyReceived = false;
            foreach ($fresh as $l) {
                if ((float)$l['quantity_received'] > 0) $anyReceived = true;
                if ((float)$l['quantity_received'] + 0.0000001 < (float)$l['quantity_ordered']) $allDone = false;
            }
            $newStatus = $allDone ? 'received' : ($anyReceived ? 'partial' : $po['status']);
            Database::query('UPDATE purchase_orders SET status = ? WHERE id = ? AND tenant_id = ?', [$newStatus, $poId, $tenantId]);

            Database::commit();
            AuditModel::log('purchase.receive', 'purchase_order', $poId, ['status' => $po['status']], ['status' => $newStatus, 'grn_id' => $grnId], $tenantId);
            return [true, $grnId];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('PO receive failed: ' . $e->getMessage());
            return [false, 'Could not record the goods receipt.'];
        }
    }
}
