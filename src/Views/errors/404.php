<?php
/**
 * Branded 404 view. Required directly (then exit) from pages after a tenant-scoped
 * lookup returns null — which now covers both "record doesn't exist" and "record
 * belongs to another tenant" (FR-TEN-05 / NFR-SEC-06: return 404, never 403, so we
 * don't leak whether a foreign record exists).
 *
 * Assumes view_helper.php is already loaded (renderView) and the caller has already
 * sent http_response_code(404).
 */
$pageTitle = 'Not Found';
ob_start(); ?>
<div class="max-w-lg mx-auto text-center py-20">
  <div class="w-16 h-16 bg-slate-100 rounded-2xl flex items-center justify-center mx-auto mb-6">
    <svg class="w-8 h-8 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
        d="M9.172 16.172a4 4 0 015.656 0M9 10h.01M15 10h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
    </svg>
  </div>
  <h1 class="text-3xl font-bold text-slate-900 mb-2">404</h1>
  <p class="text-slate-600 mb-1">The record you're looking for doesn't exist.</p>
  <p class="text-sm text-slate-400 mb-8">It may have been removed, or it belongs to a different account.</p>
  <a href="<?= BASE_URL ?>/index.php"
     class="inline-block px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg text-sm">
    ← Back to Dashboard
  </a>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => $pageTitle, 'content' => $content]);
