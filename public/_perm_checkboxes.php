<?php
/**
 * Shared renderer for the permission checkbox grid used by the role editor (roles.php).
 * $catalogue is Permission::catalogue() (group => rows); $selected is an array of granted keys.
 */
if (!function_exists('renderPermCheckboxes')) {
    function renderPermCheckboxes(array $catalogue, array $selected): void
    {
        ?>
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-4">
          <?php foreach ($catalogue as $group => $perms): ?>
          <div>
            <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2"><?= e($group) ?></p>
            <div class="space-y-1.5">
              <?php foreach ($perms as $p): ?>
              <label class="flex items-start gap-2 text-sm text-slate-700">
                <input type="checkbox" name="perms[]" value="<?= e($p['key']) ?>"
                       <?= in_array($p['key'], $selected, true) ? 'checked' : '' ?>
                       class="mt-0.5 rounded border-slate-300 text-indigo-600">
                <span><?= e($p['label']) ?></span>
              </label>
              <?php endforeach; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <?php
    }
}
