<?php
// Find one unit by serial, for warranty checks.
/** @var string $q @var list<array> $found */
use Ims\Modules\Stock\Serials;
$status = ['in_stock' => ['In stock', 'success'], 'sold' => ['Sold', 'info'], 'removed' => ['Removed', 'warning']];
?>
<?= bz_page('Find a serial', ['subtitle' => 'See where a unit came from and who bought it.']) ?>
<div class="max-w-2xl space-y-5">
  <form method="get" class="flex flex-col sm:flex-row gap-3">
    <?= bz_search('serial-q', 'Scan or type a serial number', ['name' => 'q', 'value' => $q, 'autofocus' => true]) ?>
    <?= bz_button('Find', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?>
  </form>

  <?php if ($q !== '' && !$found): ?>
  <p class="text-base text-ink-3">No unit has the serial <span class="font-mono text-ink"><?= e($q) ?></span>.</p>
  <?php endif; ?>

  <?php foreach ($found as $u): [$label, $tone] = $status[$u['status']] ?? ['Unknown', 'neutral']; ?>
  <?= bz_card_open() ?>
    <div class="flex items-start gap-3">
      <div class="flex-1 min-w-0">
        <p class="text-lg font-semibold text-ink [overflow-wrap:anywhere]"><?= e($u['product_name']) ?></p>
        <p class="mt-1 text-base font-mono text-ink-2 [overflow-wrap:anywhere]"><?= e($u['serial']) ?></p>
      </div>
      <?= bz_badge($label, $tone) ?>
    </div>
    <ol class="mt-4 divide-y divide-line">
      <?php foreach ($u['events'] as $ev): ?>
      <li class="py-3">
        <p class="text-base text-ink"><span class="font-semibold"><?= e(Serials::EVENTS[$ev['event']] ?? $ev['event']) ?></span>
          <span class="text-ink-3">· <?= e((new DateTimeImmutable($ev['created_at']))->format('j M Y')) ?></span></p>
        <?php if ($ev['sale_id'] || $ev['customer'] || $ev['note']): ?>
        <p class="mt-1 text-sm text-ink-3">
          <?php if ($ev['sale_id']): ?><?= bz_link('Sale #' . (int)$ev['sale_id'], BASE_URL . '/sales.php?action=view&id=' . (int)$ev['sale_id']) ?><?php endif; ?>
          <?= $ev['customer'] ? ' · ' . e($ev['customer']) : '' ?><?= $ev['note'] ? ' · ' . e($ev['note']) : '' ?>
        </p>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ol>
  <?= bz_card_close() ?>
  <?php endforeach; ?>
</div>
