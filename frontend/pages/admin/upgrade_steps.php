<?php
// Progress bar and links to stages already reached.
$stepNo = $stageIdx + 1;
$stepCt = count($stageKeys);
?>
<div class="mb-4 max-w-3xl">
  <p class="text-base font-semibold text-ink">Step <?= $stepNo ?> of <?= $stepCt ?> · <?= e($stages[$stageKeys[$stageIdx]]) ?></p>
  <div class="mt-2 grid grid-cols-3 gap-1" role="progressbar" aria-valuemin="1" aria-valuemax="<?= $stepCt ?>" aria-valuenow="<?= $stepNo ?>">
    <?php foreach ($stageKeys as $i => $key): ?><span class="h-1.5 rounded-sm <?= $i <= $stageIdx ? 'bg-primary' : 'bg-line' ?>"></span><?php endforeach; ?>
  </div>
  <nav class="mt-1 grid grid-cols-3 gap-1" aria-label="Upgrade steps">
    <?php foreach ($stageKeys as $i => $key): $on = $i === $stageIdx; ?>
    <?php if ($i <= $sessionIdx): ?>
    <a href="<?= BASE_URL ?>/upgrade_enterprise.php?stage=<?= e($key) ?>"<?= $on ? ' aria-current="step"' : '' ?> class="flex min-h-[44px] items-center text-sm <?= $on ? 'font-semibold text-primary-strong' : 'font-medium text-ink-2 hover:text-ink' ?>"><?= $i < $stageIdx ? '✓ ' : '' ?><?= e($stages[$key]) ?></a>
    <?php else: ?>
    <span class="flex min-h-[44px] items-center text-sm text-ink-3"><?= e($stages[$key]) ?></span>
    <?php endif; ?>
    <?php endforeach; ?>
  </nav>
</div>
