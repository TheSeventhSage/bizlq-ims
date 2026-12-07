<?php
declare(strict_types=1);

namespace Ims\Modules\Finance\Http;

use Bizlq\Core\Database;
use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\Page;
use Ims\Modules\Finance\CashMovements;
use Ims\Modules\Settings\SettingsService;

// Cash-up: count the drawer, cash in and out, approvals.
final class CashUpPages
{
    use Page;

    public function show(Request $req, Context $ctx): Response
    {
        $this->any($ctx, ['cash.count', 'financials.view']);
        if ($r = $this->gate($ctx)) return $r;
        $tid = $ctx->requireBusiness();
        $date = $this->day($req, $ctx);
        $tenant = Database::fetchOne('SELECT period_lock_date FROM tenants WHERE id = ?', [$tid]) ?? [];
        $settings = (new SettingsService())->forBusiness($tid);
        $opMode = (string)$settings->get('day.mode');
        $continuous = $opMode === 'continuous';
        $threshold = (int)$settings->get('cash.variance_threshold');
        $cashLocs = $ctx->feature('locations') ? \Permission::filterLocations(\LocationModel::all(null, true)) : [];
        $cashRestricted = \Permission::allowedLocationIds() !== null;
        $locNames = array_column($cashLocs, 'name', 'id');
        $breakdown = \CashUpModel::expectedCash($date, $tid);
        $todays = Database::fetchAll('SELECT * FROM cash_ups WHERE tenant_id = ? AND business_date = ? ORDER BY id', [$tid, $date]);
        if ($cashRestricted) {
            // Restricted staff see only their own drawers.
            $breakdown = array_fill_keys(array_keys($breakdown), 0);
            foreach ($cashLocs as $l) foreach (\CashUpModel::expectedCash($date, $tid, (int)$l['id']) as $k => $v) $breakdown[$k] += $v;
            $todays = array_values(array_filter($todays, fn($c) => !empty($c['location_id']) && \Permission::canUseLocation((int)$c['location_id'])));
        }
        $existing = $todays[0] ?? null;
        $history = \CashUpModel::all(max(1, (int)$this->q($req, 'page', '1')), $tid);
        $moves = CashMovements::forDay($tid, $date, $cashRestricted ? array_map('intval', array_column($cashLocs, 'id')) : null);
        $canManage = $ctx->can('settings.manage');
        $canApprove = $ctx->can('cash.approve');
        $canCount = $ctx->can('cash.count');
        $blind = $this->blind($ctx, $tid);
        $suppliers = $canCount ? array_column(\SupplierModel::all($tid, true), 'name', 'id') : [];
        $today = $ctx->today();
        return $this->page('money/cashup', compact('date', 'today', 'tenant', 'opMode', 'continuous', 'threshold', 'cashLocs', 'cashRestricted', 'locNames',
            'breakdown', 'todays', 'existing', 'history', 'moves', 'canManage', 'canApprove', 'canCount', 'blind', 'suppliers'), 'Cash-up');
    }

    public function save(Request $req, Context $ctx): Response
    {
        if ($r = $this->gate($ctx)) return $r;
        $tid = $ctx->requireBusiness();
        $date = $this->day($req, $ctx);
        $back = 'cash_up.php?date=' . $date;
        $action = $this->p($req, 'action');
        $ctx->authorize(match ($action) { 'save_settings' => 'settings.manage', 'decide', 'unmove' => 'cash.approve', default => 'cash.count' });

        if ($action === 'save_settings') return $this->saveSettings($req, $ctx, $tid);

        if ($action === 'open') {
            $loc = $this->location($req, $ctx);
            [$ok] = \CashUpModel::open($date, \Sanitize::string($this->p($req, 'shift', 'default'), 40), $loc, $tid);
            return $this->result((bool)$ok, $back, 'Cash-up opened.', 'Could not open the cash-up.');
        }

        if ($action === 'move') {
            $loc = $this->location($req, $ctx);
            if (\Permission::allowedLocationIds() !== null && $loc === null) return $this->to($back, 'error', 'Choose your location.');
            if ($loc !== null && !\Permission::canUseLocation($loc, $tid)) return $this->to($back, 'error', 'You do not have access to that location.');
            $kind = $this->p($req, 'kind');
            [$ok, $e] = CashMovements::record($tid, $ctx->userId, $date, $kind, \Sanitize::money($this->p($req, 'amount', '0')), $loc,
                (int)$this->p($req, 'supplier_id', '0') ?: null, \Sanitize::string($this->p($req, 'note'), 255));
            return $this->result($ok, $back, (CashMovements::KINDS[$kind] ?? 'Cash') . ' recorded.', $e);
        }

        if ($action === 'unmove') {
            [$ok, $e] = CashMovements::remove($tid, (int)$this->p($req, 'id', '0'));
            return $this->result($ok, $back, 'Entry removed.', $e);
        }

        $cu = \CashUpModel::find((int)$this->p($req, 'id', '0'), $tid);
        if (!$cu || !$this->mine($cu, $tid)) return $this->to($back, 'error', 'Cash-up not found.');

        if ($action === 'count') {
            // Blind counters count once, again only after a rejection.
            if ($this->blind($ctx, $tid) && $cu['status'] !== 'open' && !\CashUpModel::needsRecount($cu, $tid)) {
                return $this->to($back, 'error', 'This drawer is already counted. A manager can send it back for a recount.');
            }
            [$ok, $e] = \CashUpModel::recordCount((int)$cu['id'], \Sanitize::money($this->p($req, 'counted_cash', '0')), \Sanitize::string($this->p($req, 'note'), 500), $tid);
            return $this->result((bool)$ok, $back, 'Count recorded.', (string)$e);
        }

        if ($action === 'decide') {
            $decision = $this->p($req, 'decision') === 'rejected' ? 'rejected' : 'approved';
            [$ok, $e] = \CashUpModel::decide((int)$cu['id'], $decision, \Sanitize::string($this->p($req, 'reason'), 500), $tid);
            return $this->result((bool)$ok, $back, $decision === 'approved' ? 'Cash-up finalized.' : 'Cash-up rejected - recount required.', (string)$e);
        }
        return $this->to($back);
    }

    private function saveSettings(Request $req, Context $ctx, int $tid): Response
    {
        $mode = $this->p($req, 'operating_mode', 'auto');
        if (!in_array($mode, ['auto', 'daily', 'continuous'], true)) $mode = 'auto';
        [$ok, $errors] = (new SettingsService())->save($ctx, ['day.mode' => $mode, 'cash.variance_threshold' => max(0, \Sanitize::money($this->p($req, 'cash_variance_threshold', '0')))]);
        if (!$ok) return $this->to('cash_up.php', 'error', implode(' ', $errors));
        $lock = \Sanitize::date($this->p($req, 'period_lock_date')) ?: null;
        $prev = Database::fetchValue('SELECT period_lock_date FROM tenants WHERE id = ?', [$tid]) ?: null;
        if ($prev !== $lock) {
            Database::query('UPDATE tenants SET period_lock_date = ? WHERE id = ?', [$lock, $tid]);
            \AuditModel::log('operating.settings_change', 'tenant', $tid, ['period_lock_date' => $prev], ['period_lock_date' => $lock], $tid);
        }
        return $this->to('cash_up.php', 'success', 'Operating settings saved.');
    }

    private function gate(Context $ctx): ?Response
    {
        return $this->enterprise($ctx) && $ctx->feature('cash_up') ? null : $this->to('index.php', 'error', 'Cash-up is an Enterprise feature.');
    }

    private function day(Request $req, Context $ctx): string
    {
        $d = \Sanitize::date($this->q($req, 'date')) ?: $ctx->today();
        return $d > $ctx->today() ? $ctx->today() : $d;
    }

    private function location(Request $req, Context $ctx): ?int
    {
        return $ctx->feature('locations') && (int)$this->p($req, 'location_id', '0') > 0 ? (int)$this->p($req, 'location_id') : null;
    }

    // Approvers always see the figures.
    private function blind(Context $ctx, int $tid): bool
    {
        return !$ctx->can('cash.approve') && (bool)(new SettingsService())->forBusiness($tid)->get('cash.blind_count');
    }

    // Restricted staff touch only their own drawers.
    private function mine(array $cu, int $tid): bool
    {
        if (\Permission::allowedLocationIds() === null) return true;
        return !empty($cu['location_id']) && \Permission::canUseLocation((int)$cu['location_id'], $tid);
    }
}
