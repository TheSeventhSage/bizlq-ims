<?php
// Plan comparison: next step is primary, the other plan is quieter.
$rank = ['free' => 0, 'pro' => 1, 'enterprise' => 2];
$next = $level === 'free' ? 'pro' : 'enterprise';

$planButton = function (string $card) use ($level, $rank, $next): string {
    if ($rank[$level] > $rank[$card]) {
        return '<div class="flex h-12 w-full items-center justify-center rounded-lg bg-surface-2 text-base font-semibold text-ink-3">Included in your plan</div>';
    }
    $label = $rank[$level] === $rank[$card] ? 'Renew - Pay with Paystack' : 'Choose ' . ucfirst($card) . ' - Pay with Paystack';
    return '<form method="POST" action="' . BASE_URL . '/payments/initiate.php">' . CSRF::field()
         . '<input type="hidden" name="plan" value="' . $card . '">'
         . bz_button($label, ['type' => 'submit', 'size' => 'lg', 'variant' => $card === $next ? 'primary' : 'secondary', 'class' => 'w-full'])
         . '</form>';
};

$planCard = function (string $name, string $card, float $price, string $tagline, array $features, bool $lead) use ($planButton, $level): string {
    $items = '';
    foreach ($features as $i => $f) {
        $head = $lead && $i === 0;
        $items .= '<li class="flex items-start gap-3 text-base ' . ($head ? 'font-semibold text-ink-2' : 'text-ink') . '">'
                . ($head ? '<span class="w-5 shrink-0"></span>' : '<span class="mt-0.5 shrink-0 text-success-fg">' . ui_icon('check', 'w-5 h-5', 2) . '</span>')
                . e($f) . '</li>';
    }
    return bz_card_open(['class' => 'flex flex-col' . ($card === ($level === 'free' ? 'pro' : 'enterprise') ? ' ring-2 ring-primary' : '')])
         . '<h2 class="text-base font-semibold text-ink">' . e($name) . '</h2>'
         . '<p class="mt-1 text-2xl font-bold tabular-nums text-ink">' . CURRENCY_SYMBOL . number_format($price, 0) . ' <span class="text-sm font-normal text-ink-3">/ year</span></p>'
         . '<p class="mt-1 text-sm text-ink-3">' . e($tagline) . '</p>'
         . '<ul class="my-5 space-y-3">' . $items . '</ul>'
         . '<div class="mt-auto">' . $planButton($card) . '</div>'
         . ($card === 'enterprise' && $level === 'enterprise' && !Tier::isEnterprise()
             ? '<div class="mt-3">' . bz_button('Finish setting up Enterprise →', ['href' => BASE_URL . '/upgrade_enterprise.php', 'variant' => 'quiet', 'class' => 'w-full']) . '</div>' : '')
         . bz_card_close();
};

$sub = $level === 'enterprise' ? "You're on Enterprise" : ($level === 'pro' ? "You're on Pro - grow into Enterprise any time" : 'Start with Pro, or go straight to Enterprise');
$sub .= '.' . (!empty($planRow['plan_expires_at']) && $level !== 'free' ? ' Active until ' . date('j M Y', strtotime($planRow['plan_expires_at'])) . '.' : '');
?>
<?= bz_page('Choose your plan', ['subtitle' => $sub]) ?>
<div class="grid grid-cols-1 max-w-4xl items-start gap-4 md:grid-cols-2 [&>*]:min-w-0">
  <?= $planCard('Pro', 'pro', (float)$proPrice, 'The complete single-shop system.', $proFeatures, false) ?>
  <?= $planCard('Enterprise', 'enterprise', (float)$entPrice, 'For multi-location operations & teams.', $entFeatures, true) ?>
</div>
<div class="mt-4 max-w-4xl"><?= bz_disclosure('Is payment secure?', '<p class="text-base text-ink-2">Secure payment via Paystack. Card details are never handled by BIZLQ.</p>') ?></div>
