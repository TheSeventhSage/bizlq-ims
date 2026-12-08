<?php
class SaleModel
{
    public static function all(array $filters = [], int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $where  = ['s.tenant_id = ?'];
        $params = [$tenantId];

        if (!empty($filters['from'])) {
            $where[]  = 's.sale_date >= ?';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[]  = 's.sale_date <= ?';
            $params[] = $filters['to'];
        }
        if (!empty($filters['status'])) {
            $where[]  = 's.status = ?';
            $params[] = $filters['status'];
        }

        $whereStr = 'WHERE ' . implode(' AND ', $where);
        $total    = (int)Database::fetchValue("SELECT COUNT(*) FROM sales s {$whereStr}", $params);
        $pg       = paginate($total, $page);

        // D/C4: who bought (customer) and who recorded (operator) this sale, for the list's
        // reference column. Both are plain LEFT JOINs -- null on either side for an
        // anonymous/SMB sale, so the query and its result shape are unchanged when unused.
        $rows = Database::fetchAll(
            "SELECT s.*, cu.name AS customer_name, u.username AS created_by_username
             FROM sales s
             LEFT JOIN customers cu ON cu.id = s.customer_id AND cu.tenant_id = s.tenant_id
             LEFT JOIN users u ON u.id = s.created_by AND u.tenant_id = s.tenant_id
             {$whereStr}
             ORDER BY s.created_at DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$pg['perPage'], $pg['offset']])
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne(
            "SELECT s.*, cu.name AS customer_name, u.username AS created_by_username
             FROM sales s
             LEFT JOIN customers cu ON cu.id = s.customer_id AND cu.tenant_id = s.tenant_id
             LEFT JOIN users u ON u.id = s.created_by AND u.tenant_id = s.tenant_id
             WHERE s.id=? AND s.tenant_id=?",
            [$id, $tenantId]
        );
    }

    public static function items(int $saleId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT si.*, p.name AS product_name, p.unit
             FROM sale_items si
             JOIN products p ON p.id=si.product_id
             WHERE si.sale_id=? AND si.tenant_id=?",
            [$saleId, $tenantId]
        );
    }

    /**
     * Sale summary (backlog): the sale's line items grouped by product category, product names
     * listed under each. Computed fresh from current category assignments (no historical
     * snapshot), so a category rename/reassignment is reflected on any past sale, same as the
     * rest of the app treats category as a live attribute.
     * Returns [['category' => 'Beverages', 'products' => ['Coca-Cola 50cl', 'Bottled Water']], ...].
     */
    public static function summary(int $saleId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $rows = Database::fetchAll(
            "SELECT DISTINCT COALESCE(c.name, 'Uncategorized') AS category_name, p.name AS product_name
               FROM sale_items si
               JOIN products p ON p.id = si.product_id
               LEFT JOIN categories c ON c.id = p.category_id
              WHERE si.sale_id = ? AND si.tenant_id = ?
              ORDER BY category_name, product_name",
            [$saleId, $tenantId]
        );
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['category_name']][] = $row['product_name'];
        }
        $summary = [];
        foreach ($grouped as $category => $products) {
            $summary[] = ['category' => $category, 'products' => $products];
        }
        return $summary;
    }

    /**
     * Append a note to the sale's existing `notes` (backlog: "note anything again after a sale").
     * A blank submission is a no-op; an existing note is kept, the new text added on its own line.
     */
    public static function appendNote(int $saleId, string $note, ?int $tenantId = null): void
    {
        $tenantId ??= Tenant::id();
        $note = trim($note);
        if ($note === '') return;

        $current = (string)Database::fetchValue(
            'SELECT notes FROM sales WHERE id = ? AND tenant_id = ?',
            [$saleId, $tenantId]
        );
        $updated = $current !== '' ? $current . "\n\n" . $note : $note;
        Database::query(
            'UPDATE sales SET notes = ? WHERE id = ? AND tenant_id = ?',
            [$updated, $saleId, $tenantId]
        );
    }

    /**
     * Create a sale with line items.
     * $items = [['product_id'=>, 'quantity'=>, 'unit_price'=>], ...]   (unit_price in KOBO; quantity decimal)
     * $opts  = optional Enterprise extras:
     *            ['customer_id'=>int, 'credit'=>bool, 'due_date'=>?string,   (FR-CUST)
     *             'order_discount'=>int kobo,                                 (FR-TAX-04)
     *             'location_id'=>int]                                         (FR-LOC-04)
     *          Line-level discounts ride on each $item as 'discount' (kobo).
     *          Empty for SMB / anonymous cash sales - the path below is then byte-identical (INV-1).
     *
     * ALL MONEY IS INTEGER KOBO (Money). Every product of money and a quantity or a rate is
     * rounded exactly once, half away from zero, so a sale's totals are the exact sum of its lines.
     *
     * MONEY MODEL (FR-TAX-03): `revenue` is NET - after discount, excluding tax. VAT is collected
     * for the tax authority, so it is never revenue. `gross_total` (= revenue + tax) is what the
     * customer pays and what a credit invoice is raised for. With no tax class and no discount
     * (always true for SMB) tax = 0 and discount = 0, so revenue == gross == qty × price and every
     * figure equals the pre-Phase-6 behaviour exactly (FR-TAX-06).
     */
    // A deadlock retries the whole sale, up to twice.
    public static function create(string $date, array $items, string $notes = '', array $opts = []): array
    {
        for ($try = 0; ; $try++) {
            $r = self::createOnce($date, $items, $notes, $opts);
            if (empty($r['retry']) || $try >= 2) return $r + ['success' => false];
            usleep(20000 * ($try + 1));
        }
    }

    private static function createOnce(string $date, array $items, string $notes = '', array $opts = []): array
    {
        $tenantId = Tenant::id();

        $items = array_values(array_filter($items, fn($i) => (float)($i['quantity'] ?? 0) > 0));
        if (!$items) return ['success' => false, 'error' => 'Add at least one product to the sale.'];
        // A repeated submit with one key returns the first sale.
        $idem = isset($opts['idem_key']) && $opts['idem_key'] !== '' ? substr((string)$opts['idem_key'], 0, 64) : null;
        if ($idem !== null && ($dup = Database::fetchOne('SELECT id FROM sales WHERE tenant_id = ? AND idem_key = ?', [$tenantId, $idem]))) {
            return ['success' => true, 'sale_id' => (int)$dup['id'], 'invoice_id' => null, 'duplicate' => true];
        }
        // Sales post to the open business day, even past midnight (RV-11).
        $bizDate = \Ims\Modules\Day\Day::businessDate($tenantId, date('Y-m-d'));
        if ($date !== date('Y-m-d') && $date !== $bizDate) {
            return ['success' => false, 'error' => 'Sales can only be recorded for the current business day.'];
        }
        $date = $bizDate;

        // FR-CUST-02/03: an Enterprise sale MAY be attributed to a customer, and MAY be a
        // credit sale (which raises a receivable). Resolved only when the feature is on; for
        // SMB $customerId stays null and $credit false, so nothing below changes.
        $custEnabled = class_exists('Tier') && Tier::feature('customers');
        $customerId  = null; $credit = false; $dueDate = null;
        if ($custEnabled && !empty($opts['customer_id'])) {
            $cust = CustomerModel::find((int)$opts['customer_id'], $tenantId);
            if (!$cust) return ['success' => false, 'error' => 'Selected customer not found.'];
            $customerId = (int)$cust['id'];
            $credit  = !empty($opts['credit']);
            $dueDate = $opts['due_date'] ?? null;
        }

        // Customer sync (docs/CRM-INTEGRATION-PLAN.md Sec. 4.1): while the integration is on for this business a sale
        // may carry the buyer's phone and name. An Enterprise customer with a valid phone supplies both itself. With the
        // integration off $crmPhone stays null and nothing below runs, so the sale is written exactly as before.
        $crmPhone = null; $crmName = null;
        if (class_exists('Crm') && Crm::tenantEnabled($tenantId)) {
            if ($customerId !== null && ($cp = ($cust['phone_e164'] ?? null) ?: Phone::normalize((string)($cust['phone'] ?? '')))) {
                $crmPhone = $cp; $crmName = (string)$cust['name'];
            } elseif (trim((string)($opts['customer_phone'] ?? '')) !== '') {
                $crmPhone = Phone::normalize((string)$opts['customer_phone']);
                if ($crmPhone === null) {
                    return ['success' => false, 'error' => 'Enter a Nigerian mobile number like 0803 123 4567, or leave it empty.'];
                }
                $crmName = trim((string)($opts['customer_name'] ?? '')) ?: null;
                if ($crmName !== null) $crmName = mb_substr($crmName, 0, 160);
            }
        }

        // FR-LOC-04: an Enterprise sale is made AT a location (default: the Main Location). Stock leaves
        // that location, and a void or return puts it back there. For SMB $locationId stays null.
        $locOn = class_exists('Tier') && Tier::feature('locations');
        $locationId = null;
        if ($locOn && !empty($opts['location_id'])) {
            $loc = LocationModel::find((int)$opts['location_id'], $tenantId);
            if (!$loc) return ['success' => false, 'error' => 'Selected location not found.'];
            if ((int)$loc['is_active'] !== 1) return ['success' => false, 'error' => 'That location is inactive.'];
            $locationId = (int)$loc['id'];
        }
        if ($locOn && !Permission::canUseLocation($locationId, $tenantId)) {
            return ['success' => false, 'error' => 'You do not have access to that location.'];
        }
        // Where availability is judged: the chosen location, else Main (not the product total, which also
        // counts stock held at other locations).
        $availLocId = $locOn ? ($locationId ?? LocationModel::mainId($tenantId)) : null;

        // FR-UOM-01: alternate units are honoured only when the feature is on; otherwise every
        // quantity is already a base quantity (factor 1).
        $uomEnabled = class_exists('Tier') && Tier::feature('uom');

        Database::beginTransaction();
        try {
            // A shared day lock, so a close cannot slip in (F-059).
            $date = \Ims\Modules\Day\Day::forPosting($tenantId, $date);
            // The costing method is read under a shared business lock.
            Database::fetchValue('SELECT id FROM tenants WHERE id = ? LOCK IN SHARE MODE', [$tenantId]);
            $useFifo = \Ims\Modules\Stock\Costing::method($tenantId) !== 'simple';
            // Products lock in ascending id, whatever the cart order.
            \Ims\Modules\Stock\Stock::lock($tenantId, array_map('intval', array_column($items, 'product_id')));
            $totalRevenue   = 0;
            $totalCogs      = 0;
            $totalDiscount  = 0;
            $totalTax       = 0;
            $listSubtotal   = 0; // sum of qty x price, before any discount

            // Validate stock and price each line at list, capturing any line discount.
            foreach ($items as &$item) {
                $product = ProductModel::find((int)$item['product_id'], $tenantId);
                if (!$product) throw new RuntimeException("Product #{$item['product_id']} not found.");

                // FR-UOM-01: the operator may enter the quantity in an alternate unit (2 Cartons),
                // priced per that unit. Convert to BASE units here, at the boundary - everything
                // downstream (stock, ledger, FIFO, batches, returns) works in base units only.
                // With no UoM the factor is 1, so this is a no-op and SMB is byte-identical.
                $uomId  = ($uomEnabled && !empty($item['uom_id'])) ? (int)$item['uom_id'] : null;
                $factor = UomModel::factor($uomId, (int)$item['product_id'], $tenantId);
                $uomQty = (float)$item['quantity'];          // as typed, in the chosen unit
                $baseQty = round($uomQty * $factor, 4);      // what actually leaves the shelf

                $available = $availLocId
                    ? LocationModel::productQtyAt((int)$item['product_id'], $availLocId, $tenantId)
                    : InventoryModel::getQuantity((int)$item['product_id'], $tenantId);
                if ($baseQty > $available) {
                    $where = $availLocId ? ' at ' . (LocationModel::find($availLocId, $tenantId)['name'] ?? 'this location') : '';
                    throw new RuntimeException(
                        "Insufficient stock for {$product['name']}{$where}. Available: {$available} {$product['unit']}."
                    );
                }
                $item['sn'] = [];
                if (!empty($product['track_serials']) && (!empty($opts['require_serials']) || !empty($item['serials']))) {
                    // One serial per unit; the till always sends them.
                    if ($uomId) throw new RuntimeException("Sell {$product['name']} in {$product['unit']}, one serial number each.");
                    $item['sn'] = \Ims\Modules\Stock\Serials::parse($item['serials'] ?? []);
                    if (count($item['sn']) != $baseQty) throw new RuntimeException("{$product['name']} needs one serial number for each unit sold ({$baseQty}).");
                }

                $item['unit_cost']  = (int)$product['cost_price'];         // kobo, always per BASE unit
                $item['unit_price'] = isset($item['unit_price']) ? (int)$item['unit_price'] : (int)$product['selling_price'];
                $item['price_in'] = $item['unit_price'];
                $unitList = (int)round((int)$product['selling_price'] * $factor);
                $item['price_pct'] = $unitList > 0 ? ($item['unit_price'] - $unitList) * 100 / $unitList : 0.0;
                $item['pname'] = (string)$product['name'];
                // Money comes from what was typed (exact); stock comes from the base conversion.
                // Deriving list_total from uomQty x price avoids any per-unit rounding drift.
                $item['list_total'] = Money::mulQty($item['unit_price'], $uomQty);

                $item['uom_id']       = $uomId;
                $item['uom_factor']   = $factor;
                $item['uom_quantity'] = $uomId ? $uomQty : null;
                $item['quantity']     = $baseQty;   // BASE from here on - the one stock unit
                if ($uomId) {
                    // Re-express the price per base unit so `quantity x unit_price == line_revenue`
                    // still holds (to the kobo) for every downstream reader. Only touched when a
                    // UoM is in play.
                    $item['unit_price'] = $baseQty > 0 ? Money::perUnit($item['list_total'], $baseQty) : 0;
                }

                $item['qty_in'] = $uomQty;
                $item['line_cogs']  = Money::mulQty($item['unit_cost'], $baseQty);
                $listSubtotal += $item['list_total'];
            }
            unset($item);

            // Discounts, VAT and rounding come from one calculator (F-049).
            $inclusive = (bool)\Ims\Modules\Settings\SettingsService::valueOf($tenantId, 'tax.vat_inclusive');
            $taxOn = class_exists('Tier') && Tier::feature('tax');
            $pricing = [];
            foreach ($items as $it) {
                $pricing[] = ['unit_price' => $it['price_in'], 'qty' => $it['qty_in'], 'discount' => (int)($it['discount'] ?? 0),
                              'rate' => $taxOn ? \Ims\Modules\Tax\TaxService::resolve($tenantId, (int)$it['product_id'])['rate'] : 0];
            }
            $orderDiscount = max((int)($opts['order_discount'] ?? 0), 0);
            $priced = \Ims\Modules\Tax\Pricing::price($pricing, $orderDiscount, $inclusive);
            $afterLine = 0; $policy = [];
            foreach ($items as $i => $it) {
                $lineDisc = min(max((int)($it['discount'] ?? 0), 0), $priced['lines'][$i]['list_total']);
                $afterLine += $priced['lines'][$i]['list_total'] - $lineDisc;
                $policy[] = ['name' => $it['pname'], 'list_total' => $priced['lines'][$i]['list_total'], 'line_discount' => $lineDisc, 'price_changed_pct' => $it['price_pct'],
                             'net' => $priced['lines'][$i]['net'], 'cost' => $it['line_cogs'], 'free' => !empty($it['free'])];
            }
            $audits = \Ims\Modules\Sales\SalePolicy::check($policy, $orderDiscount, $afterLine);
            foreach ($items as $i => &$item) {
                $pl = $priced['lines'][$i];
                $item['discount_amount']   = $pl['discount'];
                $item['line_revenue']      = $pl['net'];
                $item['tax_rate']          = $pricing[$i]['rate'];
                $item['tax_amount']        = $pl['tax'];
                $item['line_gross_profit'] = $item['line_revenue'] - $item['line_cogs'];
                $totalRevenue  += $item['line_revenue'];
                $totalCogs     += $item['line_cogs'];
                $totalDiscount += $item['discount_amount'];
                $totalTax      += $item['tax_amount'];
            }
            unset($item);

            $grossTotal  = $totalRevenue + $totalTax;
            $grossProfit = $totalRevenue - $totalCogs;

            // Credit limit, checked under the customer lock (RV-13).
            if ($credit && !empty($_SESSION['user_id']) && !Permission::can('credit.sell')) throw new RuntimeException('You may not sell on credit.');
            if ($credit && $customerId !== null) {
                $limit = (int)Database::fetchValue('SELECT credit_limit FROM customers WHERE id = ? AND tenant_id = ? FOR UPDATE', [$customerId, $tenantId]);
                // A locking read, so the balance is never stale.
                $owed = (int)Database::fetchValue("SELECT COALESCE(SUM(total - amount_paid),0) FROM invoices WHERE customer_id = ? AND tenant_id = ? AND status IN ('unpaid','partial') FOR UPDATE", [$customerId, $tenantId]);
                $enforce = (new \Ims\Modules\Settings\SettingsService())->forBusiness($tenantId)->get('customers.enforce_credit_limit');
                if ($enforce && $limit > 0 && $owed + $grossTotal > $limit) {
                    if (!empty($opts['credit_override']) && !empty($_SESSION['user_id']) && Permission::can('credit.override')) $audits[] = 'sale.credit_override';
                    else throw new RuntimeException('This credit sale would take the customer over their credit limit of ' . Money::format($limit) . '.');
                }
            }
            // Tenders show how the sale was paid; credit has none.
            $tenders = [];
            if (!$credit) {
                $tenders = $opts['payments'] ?? [['method' => $opts['method'] ?? 'cash', 'amount' => $grossTotal]];
                $paid = 0;
                foreach ($tenders as $t) {
                    if (!in_array($t['method'] ?? '', ['cash', 'pos', 'transfer', 'ussd'], true) || (int)$t['amount'] < 0) throw new RuntimeException('Choose how the sale was paid.');
                    $paid += (int)$t['amount'];
                }
                if ($paid !== $grossTotal) throw new RuntimeException('The payments must add up to the total of ' . Money::format($grossTotal) . '.');
            }

            // Insert sale header. created_by (D2) is the logged-in operator, exactly the same
            // $_SESSION['user_id'] ?? null stamp already used by PurchaseOrderModel/TransferModel/
            // ReturnModel -- absent in a CLI/test context, so existing tests are unaffected.
            Database::query(
                'INSERT INTO sales (tenant_id, created_by, location_id, sale_date, revenue, discount_total, tax_total, gross_total, cogs, gross_profit, status, notes)
                 VALUES (?,?,?,?,?,?,?,?,?,?,"completed",?)',
                [$tenantId, $_SESSION['user_id'] ?? null, $locationId, $date, $totalRevenue, $totalDiscount, $totalTax, $grossTotal, $totalCogs, $grossProfit, $notes]
            );
            $saleId = (int)Database::lastInsertId();
            $methods = array_values(array_unique(array_column($tenders, 'method')));
            Database::query('UPDATE sales SET idem_key = ?, payment_method = ? WHERE id = ?', [$idem, $credit ? 'credit' : (count($methods) > 1 ? 'split' : ($methods[0] ?? 'cash')), $saleId]);
            foreach ($tenders as $t) if ((int)$t['amount'] > 0) Database::query('INSERT INTO sale_payments (tenant_id, sale_id, method, amount, reference) VALUES (?,?,?,?,?)', [$tenantId, $saleId, $t['method'], (int)$t['amount'], $t['reference'] ?? null]);
            foreach ($audits as $a) AuditModel::log($a, 'sale', $saleId, null, ['gross_total' => $grossTotal], $tenantId);

            // Insert line items + deduct inventory
            $actualCogs = 0;
            foreach ($items as $item) {
                Database::query(
                    'INSERT INTO sale_items
                     (tenant_id,sale_id,product_id,uom_id,uom_factor,uom_quantity,quantity,unit_price,
                      discount_amount,tax_rate,tax_amount,
                      unit_cost,line_revenue,line_cogs,line_gross_profit)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [
                        $tenantId, $saleId, $item['product_id'],
                        $item['uom_id'], $item['uom_factor'], $item['uom_quantity'],
                        $item['quantity'],
                        $item['unit_price'], $item['discount_amount'], $item['tax_rate'], $item['tax_amount'],
                        $item['unit_cost'],
                        $item['line_revenue'], $item['line_cogs'], $item['line_gross_profit'],
                    ]
                );
                $saleItemId = (int)Database::lastInsertId();
                if ($item['sn']) \Ims\Modules\Stock\Serials::sell($tenantId, (int)$item['product_id'], $saleId, $saleItemId, $item['sn'], null);

                // Deduct inventory + log movement via the append-only, row-locking
                // primitive (FR-RECON-05/08). Its FOR UPDATE lock is the real oversell
                // guard under concurrency; the pre-check above is just for a nice message.
                // $item['quantity'] is a BASE quantity (UoM already converted above).
                InventoryModel::postMovement(
                    (int)$item['product_id'], -(float)$item['quantity'], 'sale', $saleId, "Sale #{$saleId}", $tenantId, $locationId
                );

                // FR-BATCH-02: for a batch-tracked product, draw the stock from real batches
                // FEFO (soonest expiry first) and record which ones, so a void/return puts it
                // back exactly where it came from. Inert for untracked products and for SMB.
                if (BatchModel::isTracked((int)$item['product_id'], $tenantId)) {
                    BatchModel::consumeFefo($saleId, $saleItemId, (int)$item['product_id'], (float)$item['quantity'], $tenantId);
                }

                if ($useFifo) {
                    $lineCogs = \Ims\Modules\Stock\Costing::saleCost($tenantId, $saleId, $saleItemId, (int)$item['product_id'], (string)$item['quantity'], (int)$item['unit_cost']);
                    $unitCost = $item['quantity'] > 0 ? Money::perUnit($lineCogs, $item['quantity']) : 0;
                    Database::query(
                        'UPDATE sale_items SET unit_cost=?, line_cogs=?, line_gross_profit=? WHERE id=?',
                        [$unitCost, $lineCogs, $item['line_revenue'] - $lineCogs, $saleItemId]
                    );
                    $actualCogs += $lineCogs;
                } else {
                    $actualCogs += $item['line_cogs'];
                }
            }

            // Final COGS from the costing method; simple equals $totalCogs.
            $finalCogs = $actualCogs;
            if ($useFifo && $finalCogs !== $totalCogs) {
                Database::query(
                    'UPDATE sales SET cogs=?, gross_profit=? WHERE id=? AND tenant_id=?',
                    [$finalCogs, $totalRevenue - $finalCogs, $saleId, $tenantId]
                );
            }

            // Financial ledger entries (COGS uses the final, possibly FIFO-derived value).
            \Ims\Modules\Finance\Ledger::post($tenantId, 'revenue', $totalRevenue, 'sale', $saleId, $date, "Revenue from Sale #{$saleId}", $locationId);
            \Ims\Modules\Finance\Ledger::post($tenantId, 'cogs', $finalCogs, 'sale', $saleId, $date, "COGS from Sale #{$saleId}", $locationId);

            // FR-CUST-02/03: attribute the sale to a customer and, for a credit sale, raise a
            // receivable - all inside this transaction. Revenue is still recognised above
            // (accrual); the invoice is the AR side and never re-posts to the ledger. No-op
            // for SMB (both null/false), so the SMB row is written exactly as before.
            $invoiceId = null;
            if ($customerId !== null) {
                Database::query(
                    'UPDATE sales SET customer_id = ?, payment_type = ? WHERE id = ? AND tenant_id = ?',
                    [$customerId, $credit ? 'credit' : 'cash', $saleId, $tenantId]
                );
                if ($credit) {
                    // No due date given: the business's credit days apply.
                    if (empty($dueDate)) {
                        $days = (int)(new \Ims\Modules\Settings\SettingsService())->forBusiness($tenantId)->get('customers.credit_days');
                        $dueDate = (new DateTimeImmutable($date))->modify("+{$days} days")->format('Y-m-d');
                    }
                    // The receivable is the GROSS amount - the customer owes revenue + tax.
                    $invoiceId = InvoiceModel::createForSale($saleId, $customerId, $grossTotal, $date, $dueDate, $tenantId);
                    // FR-RET-03: settle any standing credit (from an earlier credit note) against
                    // this fresh invoice, so a customer's credit isn't left sitting unused.
                    if (class_exists('CreditNoteModel')) {
                        CreditNoteModel::applyStandingCreditInTransaction($customerId, $tenantId);
                    }
                }
            }

            // Customer sync: record the person on the sale and add its feed pointer in THIS transaction, so the sale cannot
            // commit without its pointer and a rolled-back sale leaves none.
            if ($crmPhone !== null) {
                Database::query('UPDATE sales SET customer_phone = ?, customer_name = ? WHERE id = ? AND tenant_id = ?', [$crmPhone, $crmName, $saleId, $tenantId]);
                FeedModel::record($tenantId, 'sale', $saleId);
            }

            // The receipt number is taken last, per the lock order.
            Database::query('UPDATE sales SET receipt_number = ? WHERE id = ? AND tenant_id = ?', [\Ims\Modules\Finance\Sequences::next($tenantId, 'receipt'), $saleId, $tenantId]);
            Database::commit();
            AuditModel::log('sale.create', 'sale', $saleId, null, ['gross_total' => $grossTotal, 'customer_id' => $customerId, 'location_id' => $locationId, 'credit' => $credit], $tenantId);
            return ['success' => true, 'sale_id' => $saleId, 'invoice_id' => $invoiceId];
        } catch (Exception $e) {
            Database::rollback();
            if ($e instanceof PDOException && in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205], true)) return ['success' => false, 'retry' => true, 'error' => 'The system was busy. Please try again.'];
            if ($idem !== null && $e instanceof PDOException && str_contains($e->getMessage(), 'uq_sales_idem')) {
                $dup = Database::fetchOne('SELECT id FROM sales WHERE tenant_id = ? AND idem_key = ?', [$tenantId, $idem]);
                if ($dup) return ['success' => true, 'sale_id' => (int)$dup['id'], 'invoice_id' => null, 'duplicate' => true];
            }
            Logger::error('Sale creation failed: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    // A deadlock retries the void, up to twice (plan 3.8).
    public static function void(int $saleId): array
    {
        for ($try = 0; ; $try++) {
            $r = self::voidOnce($saleId);
            if (empty($r['retry']) || $try >= 2) return $r + ['success' => false];
            usleep(20000 * ($try + 1));
        }
    }

    private static function voidOnce(int $saleId): array
    {
        $tenantId = Tenant::id();
        $sale = self::find($saleId, $tenantId);
        if (!$sale) return ['success' => false, 'error' => 'Sale not found.'];
        if ($sale['status'] === 'cancelled') return ['success' => false, 'error' => 'Sale already cancelled.'];
        if ($sale['sale_date'] !== \Ims\Modules\Day\Day::businessDate($tenantId, date('Y-m-d'))) {
            return ['success' => false, 'error' => \Ims\Modules\Day\Day::automatic($tenantId)
                ? 'This sale is from an earlier day. Refund it instead; the refund is recorded today.'
                : 'Sales can only be voided on the same day.'];
        }
        // FR-RECON-03/11: once the period is reconciled, adding a sale's stock back would
        // over-count. In daily mode that means today's day is closed; in continuous mode it
        // means the sale's date is on/before the period lock. Either way, block the void and
        // route the correction through an adjustment. ReconPolicy keeps SMB behaviour identical.
        if (ReconPolicy::isLocked($sale['sale_date'], $tenantId)) {
            return ['success' => false, 'error' => ReconPolicy::lockedReason($tenantId)];
        }

        Database::beginTransaction();
        try {
            // Lock order: day, products, then the sale (F-059, F-050).
            \Ims\Modules\Day\Day::forPosting($tenantId, $sale['sale_date']);
            \Ims\Modules\Stock\Stock::lock($tenantId, array_map('intval', array_column(self::items($saleId, $tenantId), 'product_id')));
            $locked = Database::fetchOne('SELECT status FROM sales WHERE id = ? AND tenant_id = ? FOR UPDATE', [$saleId, $tenantId]);
            if (!$locked || $locked['status'] === 'cancelled') {
                Database::rollback();
                return ['success' => false, 'error' => 'Sale already cancelled.'];
            }
            if (\Ims\Modules\Returns\Returns::hasReturns($tenantId, $saleId)) {
                Database::rollback();
                return ['success' => false, 'error' => 'This sale has a return, so it cannot be voided. Return the rest instead.'];
            }
            $items = self::items($saleId, $tenantId);
            foreach ($items as $item) {
                // Restore inventory via the append-only primitive (FR-RECON-08).
                // Back to the location the sale took it from (NULL = Main / no locations).
                InventoryModel::postMovement(
                    (int)$item['product_id'], (float)$item['quantity'], 'void', $saleId, "Void of Sale #{$saleId}", $tenantId,
                    $sale['location_id'] ? (int)$sale['location_id'] : null
                );
            }
            // Lots or average cost come back as they left.
            \Ims\Modules\Stock\Costing::restoreSale($tenantId, $saleId, $items);
            // Put the exact batches back too (FR-BATCH-02). No-op unless the sale drew batches.
            if (class_exists('BatchModel')) {
                BatchModel::restoreForSale($saleId, $tenantId);
            }
            \Ims\Modules\Stock\Serials::voidSale($tenantId, $saleId, null);
            // FR-CUST: void the sale's receivable too (refuses if it already has payments -
            // that path needs a return/credit note, Phase 6). No-op for a cash/SMB sale.
            if (class_exists('InvoiceModel')) {
                [$vok, $verr] = InvoiceModel::voidForSale($saleId, $tenantId);
                if (!$vok) throw new RuntimeException($verr);
            }
            Database::query("UPDATE sales SET status='cancelled' WHERE id=? AND tenant_id=?", [$saleId, $tenantId]);
            // Customer sync: a void of a sale that carried a phone is a new pointer; the CRM then reads it as cancelled.
            if (!empty($sale['customer_phone']) && class_exists('Crm') && Crm::tenantEnabled($tenantId)) {
                Database::query('UPDATE sales SET voided_at = NOW() WHERE id = ? AND tenant_id = ?', [$saleId, $tenantId]);
                FeedModel::record($tenantId, 'sale', $saleId);
            }
            // FR-RECON-08: reverse the ledger with contra entries - never DELETE. The
            // original revenue/cogs rows stay; these negate them so the ledger nets to
            // zero while preserving the full audit trail.
            $saleLoc = $sale['location_id'] ? (int)$sale['location_id'] : null;
            \Ims\Modules\Finance\Ledger::post($tenantId, 'revenue', -(int)$sale['revenue'], 'sale', $saleId, $sale['sale_date'], "Reversal (void) of Sale #{$saleId}", $saleLoc);
            \Ims\Modules\Finance\Ledger::post($tenantId, 'cogs', -(int)$sale['cogs'], 'sale', $saleId, $sale['sale_date'], "Reversal (void) of Sale #{$saleId}", $saleLoc);
            Database::commit();
            AuditModel::log('sale.void', 'sale', $saleId, ['status' => 'completed', 'gross_total' => $sale['gross_total']], ['status' => 'cancelled'], $tenantId);
            return ['success' => true];
        } catch (Exception $e) {
            Database::rollback();
            if ($e instanceof PDOException && in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205], true)) return ['success' => false, 'retry' => true, 'error' => 'The system was busy. Please try again.'];
            Logger::error('Sale void failed: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    // Dashboard tiles read the ledger, so returns show at once.
    public static function todayRevenue(?int $tenantId = null): int
    {
        $d = \Ims\Modules\Day\Day::businessDate($tenantId ?? Tenant::id(), date('Y-m-d'));
        return \Ims\Modules\Reports\Reports::totals($tenantId ?? Tenant::id(), $d, $d)['revenue'];
    }

    public static function todayGrossProfit(?int $tenantId = null): int
    {
        $d = \Ims\Modules\Day\Day::businessDate($tenantId ?? Tenant::id(), date('Y-m-d'));
        $t = \Ims\Modules\Reports\Reports::totals($tenantId ?? Tenant::id(), $d, $d);
        return $t['revenue'] - $t['cogs'];
    }

    public static function trend(int $days = 30, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        // From the ledger, so the chart agrees with the tiles.
        return Database::fetchAll(
            "SELECT ledger_date AS date,
                    COALESCE(SUM(CASE WHEN type = 'revenue' THEN amount END),0) AS revenue,
                    COALESCE(SUM(CASE WHEN type = 'revenue' THEN amount WHEN type = 'cogs' THEN -amount END),0) AS gross_profit
             FROM financial_ledger
             WHERE ledger_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY) AND type IN ('revenue','cogs') AND tenant_id=?
             GROUP BY ledger_date
             ORDER BY ledger_date",
            [$days, $tenantId]
        );
    }
}
