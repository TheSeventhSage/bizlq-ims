<?php
/**
 * SMB → Enterprise upgrade wizard (FR-UPG). Resumable, staged, non-blocking: the
 * tenant keeps operating as SMB throughout; only the final commit flips the tier.
 *
 * Stages:  scaffold → enrich → preview → (commit)
 * Gate:    Tier::isEligible() (eligible AND not already enterprise) AND Plan::hasAccess().
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

// ── Already Enterprise: show the active panel (with the non-destructive downgrade). ──
if (Tier::isEnterprise()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'downgrade') {
        CSRF::require();
        $res = UpgradeModel::downgrade('Tenant-initiated return to SMB');
        $res['success'] ? Flash::success('Returned to SMB. Your enterprise setup is kept and will be restored if you upgrade again.')
                        : Flash::error($res['error'] ?? 'Downgrade failed.');
        redirect('upgrade_enterprise.php');
    }
    $mainLoc = Database::fetchOne('SELECT name FROM locations WHERE tenant_id=? AND is_main=1', [Tenant::id()]);
    ob_start(); ?>
    <div class="max-w-2xl mx-auto">
      <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-8 text-center">
        <div class="w-14 h-14 mx-auto rounded-full bg-indigo-100 text-indigo-600 flex items-center justify-center mb-4">
          <svg class="w-7 h-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
        </div>
        <h1 class="text-xl font-bold text-slate-900">Enterprise is active</h1>
        <p class="text-sm text-slate-500 mt-2">Your account is on the Enterprise tier<?= $mainLoc ? ', operating from <strong>' . e($mainLoc['name']) . '</strong>' : '' ?>. Enterprise modules unlock as they ship.</p>
      </div>
      <div class="mt-4 bg-white rounded-xl border border-slate-200 shadow-sm p-5" x-data="{ open:false }">
        <button @click="open=!open" class="text-xs text-slate-400 hover:text-slate-600">Return to SMB…</button>
        <div x-show="open" x-cloak class="mt-3">
          <p class="text-xs text-slate-500 mb-3">This hides Enterprise features and returns the SMB view. <strong>Nothing is deleted</strong> - your enterprise setup is retained and restored if you upgrade again.</p>
          <form method="POST" data-confirm="Return to the SMB view? Your enterprise data is kept, not deleted.">
            <?= CSRF::field() ?>
            <button type="submit" name="action" value="downgrade" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-sm font-medium">Return to SMB</button>
          </form>
        </div>
      </div>
    </div>
    <?php
    renderView('', ['pageTitle' => 'Enterprise', 'content' => ob_get_clean()]);
    exit;
}

// ── Not eligible: explain, don't 404. ────────────────────────────────────────────
if (!Tier::isEligible() || !Plan::hasAccess()) {
    ob_start(); ?>
    <div class="max-w-lg mx-auto text-center py-16">
      <div class="w-14 h-14 mx-auto rounded-full bg-slate-100 text-slate-400 flex items-center justify-center mb-4">
        <svg class="w-7 h-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z"/></svg>
      </div>
      <h1 class="text-lg font-semibold text-slate-900">Enterprise upgrade isn't available yet</h1>
      <p class="text-sm text-slate-500 mt-2">Your account isn't enabled for the Enterprise upgrade. Contact your administrator to unlock it<?= !Plan::hasAccess() ? ', and ensure your subscription is active' : '' ?>.</p>
      <a href="<?= BASE_URL ?>/index.php" class="inline-block mt-6 text-sm font-medium text-indigo-600 hover:text-indigo-700">← Back to dashboard</a>
    </div>
    <?php
    renderView('', ['pageTitle' => 'Enterprise', 'content' => ob_get_clean()]);
    exit;
}

// ── POST: stage submissions ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';

    if ($action === 'abandon') {
        UpgradeModel::abandon();
        Flash::success('Enterprise setup cancelled. You can restart any time.');
        redirect('index.php');
    }

    if ($action === 'save_scaffold') {
        UpgradeModel::saveStage('enrich', ['scaffold' => [
            'company_legal_name' => Sanitize::string($_POST['company_legal_name'] ?? '', 200),
            'tax_id'             => Sanitize::string($_POST['tax_id'] ?? '', 100),
            'main_location_name' => Sanitize::string($_POST['main_location_name'] ?? '', 120) ?: 'Main Location',
            'operating_mode'     => in_array($_POST['operating_mode'] ?? '', ['daily', 'auto'], true) ? $_POST['operating_mode'] : 'continuous',
        ]]);
        redirect('upgrade_enterprise.php?stage=enrich');
    }

    if ($action === 'save_enrich') {
        // Category-level defaults (inherited); per-product overrides layered on top.
        $categories = [];
        foreach (($_POST['cat_tax'] ?? []) as $cid => $_) { $categories[(int)$cid] = []; }
        foreach (array_keys($_POST['cat_supplier'] ?? []) as $cid) { $categories[(int)$cid] = $categories[(int)$cid] ?? []; }
        foreach ($categories as $cid => $_) {
            $entry = [];
            $tax = Sanitize::string($_POST['cat_tax'][$cid] ?? '', 60);
            $sup = Sanitize::string($_POST['cat_supplier'][$cid] ?? '', 120);
            $uom = Sanitize::string($_POST['cat_uom'][$cid] ?? '', 40);
            if ($tax !== '') $entry['tax_class'] = $tax;
            if ($sup !== '') $entry['default_supplier'] = $sup;
            if ($uom !== '') $entry['base_uom'] = $uom;
            $entry['batch_tracked'] = !empty($_POST['cat_batch'][$cid]);
            $categories[$cid] = $entry;
        }

        $overrides = [];
        foreach (($_POST['ov_tax'] ?? []) as $pid => $val) {
            $pid = (int)$pid; $o = [];
            $tax = Sanitize::string($val ?? '', 60);
            $sup = Sanitize::string($_POST['ov_supplier'][$pid] ?? '', 120);
            $uom = Sanitize::string($_POST['ov_uom'][$pid] ?? '', 40);
            $batch = $_POST['ov_batch'][$pid] ?? 'inherit'; // inherit | yes | no
            if ($tax !== '') $o['tax_class'] = $tax;
            if ($sup !== '') $o['default_supplier'] = $sup;
            if ($uom !== '') $o['base_uom'] = $uom;
            if ($batch === 'yes') $o['batch_tracked'] = true;
            if ($batch === 'no')  $o['batch_tracked'] = false;
            if ($o) $overrides[$pid] = $o;
        }

        UpgradeModel::saveStage('preview', ['enrichment' => [
            'categories' => $categories, 'overrides' => $overrides,
        ]]);
        redirect('upgrade_enterprise.php?stage=preview');
    }

    if ($action === 'commit') {
        $res = UpgradeModel::commit();
        if ($res['success']) {
            Flash::success('Welcome to Enterprise! ' . (int)($res['products_assigned'] ?? 0) . ' products assigned to your Main Location.');
            redirect('index.php');
        }
        Flash::error($res['error'] ?? 'Upgrade failed.');
        redirect('upgrade_enterprise.php?stage=preview');
    }
}

// ── GET: render the current stage ────────────────────────────────────────────────
$session = UpgradeModel::session();
$data    = UpgradeModel::data();
$stages  = ['scaffold' => 'Organisation', 'enrich' => 'Catalogue', 'preview' => 'Review'];
$stageKeys = array_keys($stages);
$sessionIdx = array_search($session['stage'], $stageKeys, true);
$sessionIdx = $sessionIdx === false ? 0 : $sessionIdx;
// Allow navigating to any stage already reached; default to the session's stage.
$requested  = $_GET['stage'] ?? $session['stage'];
$reqIdx     = array_search($requested, $stageKeys, true);
$stage      = ($reqIdx !== false && $reqIdx <= $sessionIdx) ? $requested : $session['stage'];
$stageIdx   = array_search($stage, $stageKeys, true);

$scaffold = $data['scaffold'] ?? [];

ob_start(); ?>
<div class="max-w-4xl mx-auto">

  <!-- Header + stepper -->
  <div class="mb-6">
    <div class="flex items-center gap-3">
      <div class="w-10 h-10 rounded-lg bg-indigo-600 flex items-center justify-center">
        <svg class="w-5 h-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21"/></svg>
      </div>
      <div>
        <h1 class="text-xl font-bold text-slate-900">Upgrade to Enterprise</h1>
        <p class="text-sm text-slate-500">You'll keep running as normal - nothing changes until you confirm the final step.</p>
      </div>
    </div>

    <ol class="flex items-center gap-2 mt-6">
      <?php foreach ($stageKeys as $i => $key): ?>
      <li class="flex items-center gap-2 <?= $i < count($stageKeys)-1 ? 'flex-1' : '' ?>">
        <?php $done = $i < $stageIdx; $curr = $i === $stageIdx; ?>
        <a href="<?= BASE_URL ?>/upgrade_enterprise.php?stage=<?= $key ?>"
           class="flex items-center gap-2 <?= $i <= $sessionIdx ? '' : 'pointer-events-none opacity-60' ?>">
          <span class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-bold
            <?= $curr ? 'bg-indigo-600 text-white' : ($done ? 'bg-indigo-100 text-indigo-600' : 'bg-slate-100 text-slate-400') ?>">
            <?= $done ? '✓' : $i+1 ?>
          </span>
          <span class="text-sm font-medium <?= $curr ? 'text-slate-900' : 'text-slate-400' ?>"><?= e($stages[$key]) ?></span>
        </a>
        <?php if ($i < count($stageKeys)-1): ?><span class="flex-1 h-px bg-slate-200"></span><?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ol>
  </div>

  <?php if ($stage === 'scaffold'): ?>
  <!-- ── Stage 1: Organisation scaffolding (FR-UPG-03) ── -->
  <form method="POST" class="bg-white rounded-xl border border-slate-200 shadow-sm p-6 space-y-5">
    <?= CSRF::field() ?>
    <div>
      <h2 class="text-base font-semibold text-slate-800">Organisation details</h2>
      <p class="text-sm text-slate-500 mt-0.5">The foundations your enterprise catalogue will reference. You can refine these later.</p>
    </div>
    <div class="grid sm:grid-cols-2 gap-4">
      <div>
        <label class="block text-sm font-medium text-slate-700 mb-1">Registered company name</label>
        <input type="text" name="company_legal_name" maxlength="200" value="<?= e($scaffold['company_legal_name'] ?? '') ?>"
               class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" placeholder="e.g. Acme Trading Ltd">
      </div>
      <div>
        <label class="block text-sm font-medium text-slate-700 mb-1">Tax / VAT ID <span class="text-slate-400">(optional)</span></label>
        <input type="text" name="tax_id" maxlength="100" value="<?= e($scaffold['tax_id'] ?? '') ?>"
               class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" placeholder="e.g. 01234567-0001">
      </div>
      <div class="sm:col-span-2">
        <label class="block text-sm font-medium text-slate-700 mb-1">Main location name</label>
        <input type="text" name="main_location_name" maxlength="120" value="<?= e($scaffold['main_location_name'] ?? 'Main Location') ?>"
               class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" placeholder="Main Location">
        <p class="text-xs text-slate-400 mt-1">All your current stock will be assigned to this location, quantities unchanged.</p>
      </div>
      <div class="sm:col-span-2">
        <label class="block text-sm font-medium text-slate-700 mb-1" for="op_mode">How do you trade?</label>
        <select id="op_mode" name="operating_mode" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
          <option value="continuous" <?= ($scaffold['operating_mode'] ?? 'continuous') === 'continuous' ? 'selected' : '' ?>>Continuously, with no daily open and close</option>
          <option value="auto" <?= ($scaffold['operating_mode'] ?? '') === 'auto' ? 'selected' : '' ?>>Day by day, opened and closed automatically at midnight</option>
          <option value="daily" <?= ($scaffold['operating_mode'] ?? '') === 'daily' ? 'selected' : '' ?>>Day by day: open and close each business day</option>
        </select>
        <p class="text-xs text-slate-400 mt-1">You can change this later in Settings.</p>
      </div>
    </div>
    <div class="flex items-center gap-3 pt-2 border-t border-slate-100">
      <button type="submit" name="action" value="save_scaffold" class="px-5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-medium rounded-lg text-sm">Continue</button>
      <button type="submit" name="action" value="abandon" formnovalidate class="px-4 py-2 text-slate-500 hover:text-slate-700 text-sm">Cancel</button>
    </div>
  </form>

  <?php elseif ($stage === 'enrich'): ?>
  <!-- ── Stage 2: Catalogue enrichment (FR-UPG-04/05) ── -->
  <?php $catalog = UpgradeModel::catalog(); ?>
  <form method="POST" class="space-y-4" x-data>
    <?= CSRF::field() ?>
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
      <h2 class="text-base font-semibold text-slate-800">Classify your catalogue</h2>
      <p class="text-sm text-slate-500 mt-0.5">Set enterprise attributes <strong>once per category</strong> - every product in it inherits them. Open a category to override individual products. Applied going forward; history is untouched.</p>
    </div>

    <?php if (empty($catalog)): ?>
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-6 text-center text-sm text-slate-400">No active products to classify.</div>
    <?php else: foreach ($catalog as $cat):
      $cid = $cat['category_id'];
      $cdef = $data['enrichment']['categories'][(string)$cid] ?? [];
    ?>
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden" x-data="{ open:false }">
      <div class="p-5">
        <div class="flex items-center justify-between mb-3">
          <h3 class="text-sm font-bold text-slate-800"><?= e($cat['category_name']) ?> <span class="text-slate-400 font-normal">· <?= count($cat['products']) ?> product<?= count($cat['products'])===1?'':'s' ?></span></h3>
        </div>
        <div class="grid sm:grid-cols-4 gap-3">
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Tax class</label>
            <input type="text" name="cat_tax[<?= $cid ?>]" maxlength="60" value="<?= e($cdef['tax_class'] ?? '') ?>" placeholder="e.g. Standard VAT" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm">
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Default supplier</label>
            <input type="text" name="cat_supplier[<?= $cid ?>]" maxlength="120" value="<?= e($cdef['default_supplier'] ?? '') ?>" placeholder="e.g. Acme" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm">
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Base unit</label>
            <input type="text" name="cat_uom[<?= $cid ?>]" maxlength="40" value="<?= e($cdef['base_uom'] ?? '') ?>" placeholder="e.g. piece" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm">
          </div>
          <div class="flex items-end">
            <label class="inline-flex items-center gap-2 text-sm text-slate-700 pb-1.5">
              <input type="checkbox" name="cat_batch[<?= $cid ?>]" value="1" <?= !empty($cdef['batch_tracked']) ? 'checked' : '' ?> class="rounded border-slate-300 text-indigo-600">
              Batch-tracked
            </label>
          </div>
        </div>
        <button type="button" @click="open=!open" class="mt-3 text-xs font-medium text-indigo-600 hover:text-indigo-700">
          <span x-text="open ? 'Hide product overrides' : 'Override individual products'"></span>
        </button>
      </div>
      <div x-show="open" x-cloak class="border-t border-slate-100 bg-slate-50 p-5 space-y-2">
        <?php foreach ($cat['products'] as $p): $pid = $p['product_id']; $ov = $data['enrichment']['overrides'][(string)$pid] ?? []; ?>
        <div class="grid sm:grid-cols-5 gap-2 items-center">
          <span class="text-sm text-slate-700 truncate"><?= e($p['product_name']) ?></span>
          <input type="text" name="ov_tax[<?= $pid ?>]" maxlength="60" value="<?= e($ov['tax_class'] ?? '') ?>" placeholder="Tax (inherit)" class="px-2 py-1.5 border border-slate-200 rounded text-sm">
          <input type="text" name="ov_supplier[<?= $pid ?>]" maxlength="120" value="<?= e($ov['default_supplier'] ?? '') ?>" placeholder="Supplier (inherit)" class="px-2 py-1.5 border border-slate-200 rounded text-sm">
          <input type="text" name="ov_uom[<?= $pid ?>]" maxlength="40" value="<?= e($ov['base_uom'] ?? '') ?>" placeholder="Unit (inherit)" class="px-2 py-1.5 border border-slate-200 rounded text-sm">
          <select name="ov_batch[<?= $pid ?>]" class="px-2 py-1.5 border border-slate-200 rounded text-sm bg-white">
            <?php $bv = array_key_exists('batch_tracked',$ov) ? ($ov['batch_tracked'] ? 'yes':'no') : 'inherit'; ?>
            <option value="inherit" <?= $bv==='inherit'?'selected':'' ?>>Batch: inherit</option>
            <option value="yes" <?= $bv==='yes'?'selected':'' ?>>Batch: yes</option>
            <option value="no" <?= $bv==='no'?'selected':'' ?>>Batch: no</option>
          </select>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endforeach; endif; ?>

    <div class="flex items-center gap-3">
      <a href="<?= BASE_URL ?>/upgrade_enterprise.php?stage=scaffold" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium rounded-lg text-sm">← Back</a>
      <button type="submit" name="action" value="save_enrich" class="px-5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-medium rounded-lg text-sm">Review</button>
    </div>
  </form>

  <?php else: /* preview */ ?>
  <!-- ── Stage 3: Review & confirm (FR-UPG-06/07) ── -->
  <?php $prev = UpgradeModel::preview(); ?>
  <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-6">
    <h2 class="text-base font-semibold text-slate-800">Review your upgrade</h2>
    <p class="text-sm text-slate-500 mt-0.5">Here's exactly what activating Enterprise will do. Nothing is applied until you confirm.</p>
    <dl class="mt-5 grid sm:grid-cols-2 gap-3">
      <?php
      $rows = [
        ['Main location',        e($prev['main_location'])],
        ['Products assigned',    number_format($prev['product_count']) . ' → Main Location (quantities unchanged)'],
        ['Categories',           number_format($prev['category_count']) . ' classified'],
        ['Tax-classified',       number_format($prev['tax_classified']) . ' products'],
        ['Batch-tracked',        number_format($prev['batch_tracked']) . ' products'],
        ['Suppliers referenced', number_format($prev['supplier_count'])],
      ];
      if ($prev['company'] !== '') array_unshift($rows, ['Company', e($prev['company'])]);
      foreach ($rows as [$k,$v]): ?>
      <div class="flex justify-between gap-4 px-4 py-3 bg-slate-50 rounded-lg">
        <dt class="text-sm text-slate-500"><?= $k ?></dt>
        <dd class="text-sm font-semibold text-slate-800 text-right"><?= $v ?></dd>
      </div>
      <?php endforeach; ?>
    </dl>
    <div class="mt-5 p-3 rounded-lg bg-indigo-50 border border-indigo-100 text-xs text-indigo-700">
      Historical sales and stock records stay exactly as they are - enterprise attributes apply going forward (FR-UPG-12). You can return to SMB later without losing anything.
    </div>
  </div>

  <form method="POST" class="mt-4 flex items-center gap-3" data-confirm="Activate Enterprise now? Your SMB data will be carried over and the tier will switch.">
    <?= CSRF::field() ?>
    <a href="<?= BASE_URL ?>/upgrade_enterprise.php?stage=enrich" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium rounded-lg text-sm">← Back</a>
    <button type="submit" name="action" value="commit" class="px-6 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white font-semibold rounded-lg text-sm">Activate Enterprise</button>
    <button type="submit" name="action" value="abandon" formnovalidate class="px-4 py-2 text-slate-500 hover:text-slate-700 text-sm">Cancel</button>
  </form>
  <?php endif; ?>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Upgrade to Enterprise', 'content' => $content]);
