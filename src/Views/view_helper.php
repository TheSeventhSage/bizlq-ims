<?php
/**
 * Render a view inside the main layout.
 * $vars must include 'content' (pre-rendered HTML string) and 'pageTitle'.
 */

// Shared icons, toast and the bz_ components, on every rendered page.
require_once __DIR__ . '/../../../core/views/components.php';
require_once __DIR__ . '/../../../core/views/ui.php';

if (!function_exists('renderView')) {
    function renderView(string $view, array $vars = []): void
    {
        extract($vars);
        require FRONTEND_PATH . '/layouts/app.php';
    }
}

/**
 * Render a super-admin view inside the super-admin layout (visually distinct from
 * the tenant shell). $vars must include 'content' and 'pageTitle'.
 */
if (!function_exists('renderSuperAdmin')) {
    function renderSuperAdmin(string $view, array $vars = []): void
    {
        extract($vars);
        require FRONTEND_PATH . '/layouts/superadmin.php';
    }
}

/**
 * Tailwind badge classes for a stock movement type (shared across movement views).
 * sale=red (out), adjustment=purple, opening=green, closing=blue, void=amber (reversal).
 */
if (!function_exists('movementBadge')) {
    function movementBadge(string $type): string
    {
        $map = [
            'sales'       => 'bg-danger-bg text-danger-fg',
            'received'    => 'bg-success-bg text-success-fg',
            'returns'     => 'bg-warning-bg text-warning-fg',
            'adjustments' => 'bg-secondary-soft text-secondary-strong',
            'counts'      => 'bg-info-bg text-info-fg',
            'transfers'   => 'bg-primary-soft text-primary-strong',
        ];
        return $map[InventoryModel::categoryOf($type)] ?? 'bg-surface-2 text-ink-2';
    }
}

/**
 * Split a movement note into its optional "[Reason]" prefix and the remaining text,
 * as written by the opening/closing stock edit logic. Returns ['reason'=>?, 'text'=>string].
 */
if (!function_exists('parseMovementNotes')) {
    function parseMovementNotes(?string $notes): array
    {
        $notes = (string)$notes;
        if (preg_match('/^\s*\[([^\]]+)\]\s*(.*)$/s', $notes, $m)) {
            return ['reason' => trim($m[1]), 'text' => trim($m[2])];
        }
        return ['reason' => null, 'text' => $notes];
    }
}

/**
 * Build the tenant's active notifications for the site-wide notification system
 * (header bell + drawer, persistent bottom banner). Returns an ordered list of
 * notices, most urgent first. Each notice: tone, icon (slug), title, body (may
 * contain inline HTML), optional action [href,label], and `important` (whether it
 * surfaces in the fixed bottom banner). Safe to call on any authenticated page.
 */
if (!function_exists('buildNotifications')) {
    function buildNotifications(): array
    {
        if (!class_exists('Auth') || !Auth::check()) return [];

        $notices = [];

        // FR-RECON-10: the business-day notices below are a DAILY-mode concept. A continuous-mode
        // (Enterprise) tenant has no open/close day, so skip them entirely - cash-up replaces them.
        $dailyMode = !class_exists('ReconPolicy') || ReconPolicy::isManual();

        // FR-RECON-06: prior business days left open.
        $unclosedPrior = $dailyMode ? BusinessDayModel::unclosedPriorDays() : [];
        if (!empty($unclosedPrior)) {
            $n    = count($unclosedPrior);
            $days = e(implode(', ', array_map(
                fn($d) => date('D, d M', strtotime($d['date'])),
                array_slice($unclosedPrior, 0, 6)
            ))) . ($n > 6 ? '…' : '');
            // unclosedPriorDays() is ordered newest-first; the oldest (last element) is the
            // one to close first, so the action jumps straight to it instead of "today".
            $oldest = end($unclosedPrior)['date'];
            $notices[] = [
                'tone' => 'red', 'icon' => 'calendar', 'important' => true,
                'title' => "{$n} earlier business day" . ($n === 1 ? '' : 's') . ' left open',
                'body'  => "Close them to keep stock reconciliation accurate - {$days}.",
                'action'=> ['href' => BASE_URL . '/closing_stock.php?gate=1&date=' . $oldest, 'label' => 'Close oldest day'],
            ];
        }

        // Business-day status (daily mode only - continuous tenants trade without a day).
        if ($dailyMode) {
            $dayRecord = BusinessDayModel::today();
            $dayState  = $dayRecord === null ? 'none' : $dayRecord['status'];
            if ($dayState === 'none') {
                $notices[] = [
                    'tone' => 'amber', 'icon' => 'warning', 'important' => true,
                    'title' => 'No business day is open',
                    'body'  => "Open today's day before recording sales or stock movements.",
                    'action'=> ['href' => BASE_URL . '/opening_stock.php?gate=1', 'label' => 'Open new day'],
                ];
            } elseif ($dayState === 'open') {
                $notices[] = [
                    'tone' => 'green', 'icon' => 'check', 'important' => false,
                    'title' => 'Business day is open',
                    'body'  => date('l, d M Y') . ' - sales are being recorded.',
                    'action'=> ['href' => BASE_URL . '/closing_stock.php?gate=1', 'label' => 'Close day'],
                ];
            } else { // closed
                $notices[] = [
                    'tone' => 'slate', 'icon' => 'lock', 'important' => false,
                    'title' => 'Business day is closed',
                    'body'  => 'Sales are locked until a new day is opened.',
                ];
            }
        }

        // Low stock - important only when something is fully out of stock.
        $low     = InventoryModel::lowStockProducts();
        $outCnt  = count(array_filter($low, fn($i) => (float)$i['quantity'] <= 0));
        $lowOnly = count($low) - $outCnt;
        if ($low) {
            $parts = [];
            if ($outCnt)  $parts[] = "<span class=\"font-semibold text-red-700\">{$outCnt} out of stock</span>";
            if ($lowOnly) $parts[] = "<span class=\"font-medium\">{$lowOnly} at or below reorder level</span>";
            $notices[] = [
                'tone' => 'amber', 'icon' => 'box', 'important' => $outCnt > 0,
                'title' => count($low) . ' product' . (count($low) > 1 ? 's need' : ' needs') . ' restocking',
                'body'  => implode(' &middot; ', $parts),
                'action'=> ['href' => BASE_URL . '/inventory.php', 'label' => 'Review'],
            ];
        }

        // Near-expiry batches (FR-BATCH-02) - Enterprise, batch-tracked tenants only. Important
        // when something is already expired. Inert for SMB (feature off → empty).
        if (class_exists('Tier') && Tier::feature('batches')) {
            $exp = BatchModel::expiring(30);
            if ($exp) {
                $expired = count(array_filter($exp, fn($b) => (int)$b['days_left'] < 0));
                $soon    = count($exp) - $expired;
                $parts = [];
                if ($expired) $parts[] = "<span class=\"font-semibold text-red-700\">{$expired} expired</span>";
                if ($soon)    $parts[] = "<span class=\"font-medium\">{$soon} expiring within 30 days</span>";
                $notices[] = [
                    'tone' => 'amber', 'icon' => 'warning', 'important' => $expired > 0,
                    'title' => count($exp) . ' batch' . (count($exp) === 1 ? '' : 'es') . ' need attention',
                    'body'  => implode(' &middot; ', $parts),
                    'action'=> ['href' => BASE_URL . '/batches.php', 'label' => 'Review'],
                ];
            }
        }

        // Enterprise eligibility nudge (FR-TIER-02): an SMB tenant unlocked for the
        // upgrade wizard. Advisory, not important (bell/drawer only, no bottom banner).
        if (class_exists('Tier') && Tier::isEligible()) {
            $notices[] = [
                'tone' => 'indigo', 'icon' => 'building', 'important' => false,
                'title' => 'Your account is eligible for Enterprise',
                'body'  => 'Unlock multi-location, purchasing, staff roles and more - set up in a few guided steps.',
                'action'=> ['href' => BASE_URL . '/upgrade_enterprise.php', 'label' => 'Start upgrade'],
            ];
        }

        return $notices;
    }
}

