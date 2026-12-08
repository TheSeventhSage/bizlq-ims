<?php
declare(strict_types=1);

namespace Ims\Modules\Returns;

use Bizlq\Core\Database;
use Bizlq\Core\Money;
use Ims\Modules\Day\Day;
use Ims\Modules\Finance\Ledger;
use Ims\Modules\Stock\{Qty, Serials, Stock};
use RuntimeException;

// Returns: cumulative refunds, restock or write-off, under the sale lock.
final class Returns
{
    /** @param list<array{sale_item_id:int, quantity:float|string, write_off?:bool, serials?:list<string>}> $lines */
    public static function record(int $tid, int $saleId, array $lines, string $refundMethod, string $reason, string $today, ?int $actorId): array
    {
        $refundMethod = $refundMethod === 'credit_note' ? 'credit_note' : 'cash';
        return Database::transaction(function () use ($tid, $saleId, $lines, $refundMethod, $reason, $today, $actorId) {
            $date = Day::forPosting($tid, $today);
            $want = [];
            foreach ($lines as $l) {
                $q = Qty::of($l['quantity'] ?? 0);
                if ($q <= 0) continue;
                $id = (int)($l['sale_item_id'] ?? 0);
                $want[$id] = ['q' => ($want[$id]['q'] ?? 0) + $q, 'write_off' => !empty($l['write_off']), 'sn' => array_merge($want[$id]['sn'] ?? [], Serials::parse($l['serials'] ?? []))];
            }
            if (!$want) throw new RuntimeException('Select at least one line (with a quantity) to return.');
            $items = Database::fetchAll('SELECT * FROM sale_items WHERE sale_id = ? AND tenant_id = ? AND id IN (' . implode(',', array_fill(0, count($want), '?')) . ')',
                array_merge([$saleId, $tid], array_keys($want)));
            if (count($items) !== count($want)) throw new RuntimeException('A line does not belong to this sale.');
            // Lock order: day, products, customer, then the sale (plan 3.8).
            Stock::lock($tid, array_column($items, 'product_id'));
            $cid = Database::fetchValue('SELECT customer_id FROM sales WHERE id = ? AND tenant_id = ?', [$saleId, $tid]);
            if ($cid) Database::fetchValue('SELECT id FROM customers WHERE id = ? AND tenant_id = ? FOR UPDATE', [(int)$cid, $tid]);
            $sale = Database::fetchOne('SELECT * FROM sales WHERE id = ? AND tenant_id = ? FOR UPDATE', [$saleId, $tid]);
            if (!$sale || $sale['status'] !== 'completed') throw new RuntimeException('This sale was cancelled - there is nothing to return.');
            $customerId = $sale['customer_id'] ? (int)$sale['customer_id'] : null;
            if ($refundMethod === 'credit_note' && !$customerId) throw new RuntimeException('A credit note needs a customer - this was an anonymous sale. Refund cash instead.');

            // An unpaid credit sale refunds by credit note, never cash.
            if ($refundMethod === 'cash' && ($sale['payment_type'] ?? 'cash') === 'credit'
                && (int)Database::fetchValue("SELECT COALESCE(SUM(total - amount_paid),0) FROM invoices WHERE sale_id = ? AND tenant_id = ? AND status IN ('unpaid','partial')", [$saleId, $tid]) > 0) {
                throw new RuntimeException('This credit sale is not fully paid yet, so refund it by credit note.');
            }
            $snLeft = Serials::returnable($tid, array_keys($want));
            foreach ($items as $si) {
                $w = $want[(int)$si['id']];
                // Serials on record must be named, one per unit.
                if (!empty($snLeft[(int)$si['id']]) && !$w['sn']) throw new RuntimeException('Choose which serial numbers came back.');
                if ($w['sn'] && count($w['sn']) !== (int)round(Qty::float($w['q']))) throw new RuntimeException('Choose one serial number for each unit returned.');
            }
            $inclusive = (bool)\Ims\Modules\Settings\SettingsService::valueOf($tid, 'tax.vat_inclusive');
            $prepared = [];
            foreach ($items as $si) {
                $sid = (int)$si['id'];
                $q = $want[$sid]['q'];
                $writeOff = $want[$sid]['write_off'];
                $before = Database::fetchOne("SELECT COALESCE(SUM(quantity), 0) AS q, COALESCE(SUM(line_net), 0) AS net, COALESCE(SUM(tax_amount), 0) AS tax,
                                                     COALESCE(SUM(CASE WHEN disposition = 'restock' THEN quantity ELSE 0 END), 0) AS rq, COALESCE(SUM(line_cogs), 0) AS cogs
                                              FROM return_lines WHERE sale_item_id = ? AND tenant_id = ? LOCK IN SHARE MODE", [$sid, $tid]);
                $sold = Qty::of($si['quantity']);
                $done = Qty::of($before['q']);
                if ($done + $q > $sold) throw new RuntimeException('Cannot return ' . fmt_qty(Qty::float($q)) . ' - only ' . fmt_qty(Qty::float($sold - $done)) . ' of that line remains returnable.');
                // Cumulative shares end exactly on the line totals (RV-16).
                $soldS = Qty::str($sold);
                if ($inclusive) {
                    // With VAT included, share gross and tax; net is left.
                    $gross = Money::ratio((int)$si['line_revenue'] + (int)$si['tax_amount'], Qty::str($done + $q), $soldS) - ((int)$before['net'] + (int)$before['tax']);
                    $tax = min($gross, Money::ratio((int)$si['tax_amount'], Qty::str($done + $q), $soldS) - (int)$before['tax']);
                    $net = $gross - $tax;
                } else {
                    $net = Money::ratio((int)$si['line_revenue'], Qty::str($done + $q), $soldS) - (int)$before['net'];
                    $tax = Money::ratio((int)$si['tax_amount'], Qty::str($done + $q), $soldS) - (int)$before['tax'];
                }
                $restocked = Qty::of($before['rq']) + ($writeOff ? 0 : $q);
                $cogs = $writeOff ? 0 : Money::ratio((int)$si['line_cogs'], Qty::str($restocked), $soldS) - (int)$before['cogs'];
                $prepared[] = ['si' => $si, 'q' => $q, 'net' => $net, 'tax' => $tax, 'cogs' => $cogs, 'write_off' => $writeOff, 'sn' => $want[$sid]['sn']];
            }
            $refundNet = array_sum(array_column($prepared, 'net'));
            $refundTax = array_sum(array_column($prepared, 'tax'));
            $cogsBack = array_sum(array_column($prepared, 'cogs'));
            Database::query('INSERT INTO `returns` (tenant_id, sale_id, customer_id, return_date, refund_method, refund_net, refund_tax, refund_gross, cogs_restored, reason, created_by)
                             VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$tid, $saleId, $customerId, $date, $refundMethod, $refundNet, $refundTax, $refundNet + $refundTax, $cogsBack, $reason ?: null, $actorId]);
            $returnId = (int)Database::lastInsertId();
            $loc = $sale['location_id'] ? (int)$sale['location_id'] : null;
            foreach ($prepared as $p) {
                $si = $p['si'];
                Database::query('INSERT INTO return_lines (tenant_id, return_id, sale_item_id, product_id, quantity, unit_price, unit_cost, line_net, tax_rate, tax_amount, line_cogs, disposition)
                                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [$tid, $returnId, (int)$si['id'], (int)$si['product_id'], Qty::str($p['q']), (int)$si['unit_price'], (int)$si['unit_cost'],
                                 $p['net'], $si['tax_rate'], $p['tax'], $p['cogs'], $p['write_off'] ? 'write_off' : 'restock']);
                if ($p['sn']) Serials::returnItems($tid, (int)$si['id'], $p['sn'], $p['write_off'], $returnId, $actorId);
                if ($p['write_off']) continue;
                Stock::post($tid, (int)$si['product_id'], Qty::str($p['q']), 'return', $returnId, "Return #{$returnId} (Sale #{$saleId})", $loc, (int)$si['unit_cost']);
                if (class_exists('BatchModel') && \BatchModel::isTracked((int)$si['product_id'], $tid)) \BatchModel::restoreForSaleItem((int)$si['id'], Qty::float($p['q']), $tid);
            }
            Ledger::post($tid, 'revenue', -$refundNet, 'return', $returnId, $date, "Return #{$returnId} of Sale #{$saleId}", $loc);
            Ledger::post($tid, 'cogs', -$cogsBack, 'return', $returnId, $date, "Return #{$returnId} of Sale #{$saleId}", $loc);
            $note = $refundMethod === 'credit_note' ? \CreditNoteModel::issueInTransaction($customerId, $refundNet + $refundTax, $returnId, $date, $tid) : null;
            return ['return_id' => $returnId, 'credit_note_id' => $note, 'refund_gross' => $refundNet + $refundTax];
        }, retry: true);
    }

    public static function hasReturns(int $tid, int $saleId): bool
    {
        return (bool)Database::fetchValue('SELECT 1 FROM `returns` WHERE sale_id = ? AND tenant_id = ? LIMIT 1', [$saleId, $tid]);
    }
}
