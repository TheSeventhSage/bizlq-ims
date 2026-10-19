<?php
/** API token management (FR-API-01). Enterprise-tier; requires 'api.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise() || !Tier::feature('api')) { Flash::error('The API is an Enterprise feature.'); redirect('index.php'); }

$plaintext = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        [$secret] = ApiTokenModel::create(Sanitize::string($_POST['name'] ?? '', 120), Sanitize::string($_POST['scopes'] ?? 'read', 120));
        // Show the plaintext exactly once via a one-shot flash-like session var.
        $_SESSION['new_api_token'] = $secret;
        Flash::success('Token created - copy it now, it will not be shown again.');
        redirect('api_tokens.php');
    }
    if ($action === 'revoke') {
        [$ok, $e] = ApiTokenModel::revoke((int)($_POST['id'] ?? 0));
        $ok ? Flash::success('Token revoked.') : Flash::error($e);
        redirect('api_tokens.php');
    }
}

if (!empty($_SESSION['new_api_token'])) { $plaintext = $_SESSION['new_api_token']; unset($_SESSION['new_api_token']); }
$tokens  = ApiTokenModel::all();
$apiBase = BASE_URL . '/api/v1.php';

ob_start(); ?>
<div class="max-w-4xl mx-auto" x-data="{ addOpen:false }">
  <div class="flex items-center justify-between mb-5">
    <div><h1 class="text-lg font-semibold text-slate-900">API tokens</h1><p class="text-sm text-slate-500">Programmatic, read-only access to your data.</p></div>
    <button @click="addOpen=!addOpen" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">+ New token</button>
  </div>

  <?php if ($plaintext): ?>
  <div class="bg-green-50 border border-green-200 rounded-xl p-4 mb-4">
    <p class="text-sm font-semibold text-green-800 mb-1">Your new token (copy it now - it won't be shown again):</p>
    <code class="block bg-white border border-green-200 rounded-lg px-3 py-2 text-sm font-mono text-slate-800 break-all"><?= e($plaintext) ?></code>
  </div>
  <?php endif; ?>

  <div x-show="addOpen" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <form method="POST" class="grid sm:grid-cols-3 gap-3 items-end">
      <?= CSRF::field() ?><input type="hidden" name="action" value="create">
      <div class="sm:col-span-2"><label class="block text-xs font-medium text-slate-600 mb-1">Name</label><input name="name" required maxlength="120" placeholder="e.g. Reporting integration" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Scope</label>
        <select name="scopes" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white"><option value="read">Read only</option><option value="read:products,read:inventory">Read products and stock only</option><option value="read:sales">Read sales only</option><option value="read:purchase-orders">Read purchase orders only</option><option value="read,write">Read &amp; write (reserved)</option></select></div>
      <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Generate token</button>
    </form>
  </div>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden mb-5">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Name</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Token</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Scope</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Last used</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600"></th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$tokens): ?>
        <tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">No API tokens yet.</td></tr>
        <?php else: foreach ($tokens as $t): ?>
        <tr class="<?= $t['revoked_at'] ? 'opacity-50' : '' ?>">
          <td class="px-4 py-3 font-medium text-slate-900"><?= e($t['name']) ?></td>
          <td class="px-4 py-3 font-mono text-slate-500">…<?= e($t['last_four']) ?></td>
          <td class="px-4 py-3 text-slate-600"><?= e($t['scopes']) ?></td>
          <td class="px-4 py-3 text-slate-500"><?= $t['last_used_at'] ? e(date('d M Y H:i', strtotime($t['last_used_at']))) : 'never' ?></td>
          <td class="px-4 py-3"><?= $t['revoked_at'] ? '<span class="text-xs text-red-600">Revoked</span>' : '<span class="text-xs text-green-600">Active</span>' ?></td>
          <td class="px-4 py-3 text-right">
            <?php if (!$t['revoked_at']): ?>
            <form method="POST" data-confirm="Revoke this token? Any integration using it will stop working."><?= CSRF::field() ?><input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?= $t['id'] ?>"><button class="text-xs font-medium text-red-600 hover:text-red-700">Revoke</button></form>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>

  <div class="bg-slate-50 border border-slate-200 rounded-xl p-4 text-sm text-slate-600">
    <p class="font-semibold text-slate-700 mb-1">Using the API</p>
    <pre class="bg-white border border-slate-200 rounded-lg p-3 text-xs overflow-x-auto">curl -H "Authorization: Bearer <?= e(ApiTokenModel::PREFIX) ?>…" \
     <?= e($apiBase) ?>?resource=products</pre>
    <p class="text-xs text-slate-400 mt-2">Resources: products · inventory · sales · purchase-orders. Rate limit 120 req/min per token.</p>
  </div>
</div>
<?php
renderView('', ['pageTitle' => 'API Tokens', 'content' => ob_get_clean()]);
