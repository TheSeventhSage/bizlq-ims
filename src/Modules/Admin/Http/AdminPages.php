<?php
declare(strict_types=1);

namespace Ims\Modules\Admin\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\Page;

// Team, roles, tokens, notifications, security and plan pages.
final class AdminPages
{
    use Page;

    private function arr(Request $req, string $key): array
    {
        $v = $req->post[$key] ?? [];
        return is_array($v) ? $v : [];
    }

    public function users(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'User management is an Enterprise feature.');
        $users = \UserModel::all();
        $assignable = \RoleModel::assignable();
        $userLocs = $ctx->feature('locations') ? \LocationModel::all(null, true) : [];
        $showLocs = count($userLocs) > 1;
        $locName = array_column($userLocs, 'name', 'id');
        return $this->page('admin/users', compact('users', 'assignable', 'userLocs', 'showLocs', 'locName'), 'Users');
    }

    public function saveUser(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'User management is an Enterprise feature.');
        $uid = (int)$this->p($req, 'user_id', '0');
        $role = (int)$this->p($req, 'role_id', '0');
        [$ok, $err, $msg] = match ($this->p($req, 'action')) {
            'add' => [...\UserModel::create(\Sanitize::string($this->p($req, 'username'), 100), \Sanitize::string($this->p($req, 'email'), 200),
                        is_string($req->post['password'] ?? null) ? $req->post['password'] : '', $role), 'User added.'],
            'set_role' => [...\UserModel::setRole($uid, $role), 'Role updated.'],
            'set_locations' => [...\UserModel::setLocations($uid, array_map('intval', $this->arr($req, 'location_ids'))), 'Locations updated.'],
            'toggle_active' => [...\UserModel::setActive($uid, $this->p($req, 'active') === '1'), 'User updated.'],
            'delete' => [...\UserModel::delete($uid), 'User removed.'],
            default => [true, '', ''],
        };
        return $msg === '' ? $this->to('users.php') : $this->result((bool)$ok, 'users.php', $msg, (string)$err);
    }

    public function roles(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Roles are an Enterprise feature.');
        $roles = \RoleModel::all();
        $catalogue = \Permission::catalogue();
        $roleKeys = [];
        foreach ($roles as $r) $roleKeys[$r['id']] = \RoleModel::permissionKeys((int)$r['id']);
        return $this->page('admin/roles', compact('roles', 'catalogue', 'roleKeys'), 'Roles');
    }

    public function saveRole(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Roles are an Enterprise feature.');
        $keys = array_values(array_map('strval', array_filter($this->arr($req, 'perms'), 'is_scalar')));
        $name = \Sanitize::string($this->p($req, 'name'), 60);
        $desc = \Sanitize::string($this->p($req, 'description'), 200);
        $id = (int)$this->p($req, 'role_id', '0');
        switch ($this->p($req, 'action')) {
            case 'create':
                if ($name === '') return $this->to('roles.php', 'error', 'Give the role a name.');
                \RoleModel::create($name, $desc, $keys);
                return $this->to('roles.php', 'success', 'Role created.');
            case 'update':
                // Hidden CRM permissions are kept, not silently dropped.
                if (!\Crm::tenantEnabled()) {
                    $keys = array_values(array_unique(array_merge(
                        array_filter($keys, fn($k) => !str_starts_with($k, 'crm.')),
                        array_filter(\RoleModel::permissionKeys($id), fn($k) => str_starts_with($k, 'crm.')))));
                }
                return $this->result(\RoleModel::update($id, $name, $desc, $keys), 'roles.php', 'Role updated.', 'Built-in roles cannot be edited.');
            case 'delete':
                [$ok, $err] = \RoleModel::delete($id);
                return $this->result($ok, 'roles.php', 'Role deleted.', (string)$err);
        }
        return $this->to('roles.php');
    }

    public function tokens(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx) || !$ctx->feature('api')) return $this->to('index.php', 'error', 'The API is an Enterprise feature.');
        $plaintext = $this->session()->pull('new_api_token') ?: null;
        $tokens = \ApiTokenModel::all();
        $apiBase = BASE_URL . '/api/v1.php';
        return $this->page('admin/tokens', compact('plaintext', 'tokens', 'apiBase'), 'API Tokens');
    }

    public function saveToken(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx) || !$ctx->feature('api')) return $this->to('index.php', 'error', 'The API is an Enterprise feature.');
        if ($this->p($req, 'action') === 'create') {
            [$secret] = \ApiTokenModel::create(\Sanitize::string($this->p($req, 'name'), 120), \Sanitize::string($this->p($req, 'scopes', 'read'), 120));
            // Shown once on the next page, then gone.
            $this->session()->set('new_api_token', $secret);
            return $this->to('api_tokens.php', 'success', 'Token created - copy it now, it will not be shown again.');
        }
        if ($this->p($req, 'action') === 'revoke') {
            [$ok, $e] = \ApiTokenModel::revoke((int)$this->p($req, 'id', '0'));
            return $this->result($ok, 'api_tokens.php', 'Token revoked.', (string)$e);
        }
        return $this->to('api_tokens.php');
    }

    public function notifications(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Notifications are an Enterprise feature.');
        $p = \NotificationModel::prefs();
        $rows = [
            ['low_stock', 'Low-stock alerts', 'When products hit their reorder level or run out.'],
            ['near_expiry', 'Near-expiry alerts', 'When batch-tracked stock is within 30 days of expiry.'],
            ['daily_summary', 'Daily sales summary', 'Yesterday\'s sales, revenue and gross profit each morning.'],
            ['trial_ending', 'Trial ending', 'A reminder before your trial or subscription lapses.'],
            ['payment_receipt', 'Payment receipts', 'A confirmation when a subscription payment succeeds.'],
        ];
        return $this->page('admin/notifications', compact('p', 'rows'), 'Notifications');
    }

    public function saveNotifications(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Notifications are an Enterprise feature.');
        $on = fn(string $k) => isset($req->post[$k]);
        \NotificationModel::save(['email_to' => \Sanitize::string($this->p($req, 'email_to'), 200), 'low_stock' => $on('low_stock'), 'near_expiry' => $on('near_expiry'),
            'trial_ending' => $on('trial_ending'), 'payment_receipt' => $on('payment_receipt'), 'daily_summary' => $on('daily_summary')]);
        return $this->to('notifications.php', 'success', 'Notification preferences saved.');
    }

    public function plans(Request $req, Context $ctx): Response
    {
        $planRow = \Tenant::plan();
        $level = \Plan::level();
        $proPrice = defined('PRO_PLAN_PRICE_NGN') ? PRO_PLAN_PRICE_NGN : 550000;
        $entPrice = defined('ENTERPRISE_PLAN_PRICE_NGN') ? ENTERPRISE_PLAN_PRICE_NGN : 1500000;
        $proFeatures = ['Everything to run a single shop end-to-end', 'Advanced analytics & forecasting', 'Product lifecycle & stock-out projection', 'Priority support'];
        $entFeatures = ['Everything in Pro, plus:', 'Multiple locations & stock transfers', 'Team members with roles & permissions', 'Purchasing, suppliers & invoicing'];
        return $this->page('admin/upgrade', compact('planRow', 'level', 'proPrice', 'entPrice', 'proFeatures', 'entFeatures'), 'Plans');
    }

    public function security(Request $req, Context $ctx, ?array $newCodes = null): Response
    {
        $uid = (int)$ctx->userId;
        $tid = $ctx->requireBusiness();
        $user = \UserModel::find($uid, $tid);
        $enabled = (int)$user['totp_enabled'] === 1;
        $setup = $this->session()->get('totp_setup');
        $required = (int)\Database::fetchValue('SELECT require_2fa FROM tenants WHERE id = ?', [$tid]) === 1;
        $codesLeft = $enabled ? (int)\Database::fetchValue('SELECT COUNT(*) FROM user_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$uid]) : 0;
        return $this->page('admin/security', compact('user', 'enabled', 'setup', 'required', 'codesLeft', 'newCodes'), 'Security');
    }

    // Replaces the user's recovery codes; the plain codes show once.
    private function issueCodes(int $uid): array
    {
        \Database::query('DELETE FROM user_recovery_codes WHERE user_id = ?', [$uid]);
        $codes = \Totp::newRecoveryCodes();
        foreach ($codes as $c) \Database::query('INSERT INTO user_recovery_codes (user_id, code_hash) VALUES (?,?)', [$uid, \Totp::hashRecovery($c)]);
        return $codes;
    }

    public function saveSecurity(Request $req, Context $ctx): Response
    {
        $uid = (int)$ctx->userId;
        $tid = $ctx->requireBusiness();
        $user = \UserModel::find($uid, $tid);
        $s = $this->session();
        $password = is_string($req->post['password'] ?? null) ? $req->post['password'] : '';
        switch ($this->p($req, 'action')) {
            case 'start':
                $s->set('totp_setup', \Totp::generateSecret());
                return $this->to('security.php');
            case 'confirm':
                $secret = (string)$s->get('totp_setup', '');
                $step = $secret !== '' ? \Totp::verify($secret, $this->p($req, 'code')) : null;
                if ($step === null) return $this->to('security.php', 'error', 'That code did not match. Check the app and try again.');
                \Database::query('UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_last_step = ? WHERE id = ?', [\Totp::encrypt($secret), $step, $uid]);
                $s->forget('totp_setup');
                $codes = $this->issueCodes($uid);
                \AuditModel::log('user.2fa_enable', 'user', $uid, null, ['two_factor' => 'on'], $tid);
                // Shown on this page, beside the new codes.
                \Flash::success('Two-step sign-in is on.');
                return $this->security($req, $ctx, $codes);
            case 'codes':
                if (!password_verify($password, (string)$user['password_hash'])) return $this->to('security.php', 'error', 'That password was not right.');
                \Flash::success('New recovery codes issued. The old ones no longer work.');
                return $this->security($req, $ctx, $this->issueCodes($uid));
            case 'disable':
                if (\Auth::mustEnrollTwoFactor() || (int)\Database::fetchValue('SELECT require_2fa FROM tenants WHERE id = ?', [$tid]) === 1) {
                    return $this->to('security.php', 'error', 'Your business requires two-step sign-in, so it cannot be turned off.');
                }
                if (!password_verify($password, (string)$user['password_hash'])) return $this->to('security.php', 'error', 'That password was not right.');
                \Database::query('UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_last_step = NULL WHERE id = ?', [$uid]);
                \Database::query('DELETE FROM user_recovery_codes WHERE user_id = ?', [$uid]);
                \AuditModel::log('user.2fa_disable', 'user', $uid, ['two_factor' => 'on'], ['two_factor' => 'off'], $tid);
                return $this->to('security.php', 'success', 'Two-step sign-in is off.');
            case 'require':
                if (!\Permission::isOwner()) return $this->to('security.php', 'error', 'Only the Owner can change this.');
                $on = $this->p($req, 'require') === '1' ? 1 : 0;
                if ($on && (int)$user['totp_enabled'] !== 1) return $this->to('security.php', 'error', 'Turn it on for your own account first.');
                \Database::query('UPDATE tenants SET require_2fa = ? WHERE id = ?', [$on, $tid]);
                \AuditModel::log('tenant.2fa_required', 'tenant', $tid, null, ['require_2fa' => $on], $tid);
                return $this->to('security.php', 'success', $on ? 'Everyone must now use two-step sign-in. Each person is asked to set it up at their next page.' : 'Two-step sign-in is optional again.');
        }
        return $this->to('security.php');
    }

    public function enterpriseSetup(Request $req, Context $ctx): Response
    {
        if ($this->enterprise($ctx)) {
            $mainLoc = \Database::fetchOne('SELECT name FROM locations WHERE tenant_id=? AND is_main=1', [$ctx->requireBusiness()]);
            return $this->page('admin/upgrade_active', compact('mainLoc'), 'Enterprise');
        }
        if (!\Tier::isEligible() || !\Plan::hasAccess()) return $this->page('admin/upgrade_locked', [], 'Enterprise');
        $session = \UpgradeModel::session();
        $data = \UpgradeModel::data();
        $stages = ['scaffold' => 'Organisation', 'enrich' => 'Catalogue', 'preview' => 'Review'];
        $stageKeys = array_keys($stages);
        $sessionIdx = array_search($session['stage'], $stageKeys, true);
        $sessionIdx = $sessionIdx === false ? 0 : $sessionIdx;
        // Any stage already reached can be revisited.
        $requested = $this->q($req, 'stage', (string)$session['stage']);
        $reqIdx = array_search($requested, $stageKeys, true);
        $stage = ($reqIdx !== false && $reqIdx <= $sessionIdx) ? $requested : $session['stage'];
        $stageIdx = array_search($stage, $stageKeys, true);
        $scaffold = $data['scaffold'] ?? [];
        $vars = compact('session', 'data', 'stages', 'stageKeys', 'sessionIdx', 'stage', 'stageIdx', 'scaffold');
        return match ($stage) {
            'scaffold' => $this->page('admin/upgrade_scaffold', $vars, 'Upgrade to Enterprise'),
            'enrich' => $this->page('admin/upgrade_enrich', $vars + ['catalog' => \UpgradeModel::catalog()], 'Upgrade to Enterprise'),
            default => $this->page('admin/upgrade_review', $vars + ['prev' => \UpgradeModel::preview()], 'Upgrade to Enterprise'),
        };
    }

    public function saveEnterpriseSetup(Request $req, Context $ctx): Response
    {
        $action = $this->p($req, 'action');
        if ($this->enterprise($ctx)) {
            if ($action !== 'downgrade') return $this->to('upgrade_enterprise.php');
            $res = \UpgradeModel::downgrade('Tenant-initiated return to SMB');
            return $this->result((bool)$res['success'], 'upgrade_enterprise.php', 'Returned to SMB. Your enterprise setup is kept and will be restored if you upgrade again.', $res['error'] ?? 'Downgrade failed.');
        }
        if (!\Tier::isEligible() || !\Plan::hasAccess()) return $this->page('admin/upgrade_locked', [], 'Enterprise');
        switch ($action) {
            case 'abandon':
                \UpgradeModel::abandon();
                return $this->to('index.php', 'success', 'Enterprise setup cancelled. You can restart any time.');
            case 'save_scaffold':
                $mode = $this->p($req, 'operating_mode');
                \UpgradeModel::saveStage('enrich', ['scaffold' => [
                    'company_legal_name' => \Sanitize::string($this->p($req, 'company_legal_name'), 200),
                    'tax_id' => \Sanitize::string($this->p($req, 'tax_id'), 100),
                    'main_location_name' => \Sanitize::string($this->p($req, 'main_location_name'), 120) ?: 'Main Location',
                    'operating_mode' => in_array($mode, ['daily', 'auto'], true) ? $mode : 'continuous',
                ]]);
                return $this->to('upgrade_enterprise.php?stage=enrich');
            case 'save_enrich':
                \UpgradeModel::saveStage('preview', ['enrichment' => $this->enrichment($req)]);
                return $this->to('upgrade_enterprise.php?stage=preview');
            case 'commit':
                $res = \UpgradeModel::commit();
                if ($res['success']) return $this->to('index.php', 'success', 'Welcome to Enterprise! ' . (int)($res['products_assigned'] ?? 0) . ' products assigned to your Main Location.');
                return $this->to('upgrade_enterprise.php?stage=preview', 'error', $res['error'] ?? 'Upgrade failed.');
        }
        return $this->to('upgrade_enterprise.php');
    }

    // Category defaults, then per-product overrides on top.
    private function enrichment(Request $req): array
    {
        $str = fn(string $k, int $id, int $len) => \Sanitize::string(is_scalar($this->arr($req, $k)[$id] ?? null) ? (string)$this->arr($req, $k)[$id] : '', $len);
        $categories = [];
        foreach (array_merge(array_keys($this->arr($req, 'cat_tax')), array_keys($this->arr($req, 'cat_supplier'))) as $cid) {
            $cid = (int)$cid;
            $entry = array_filter(['tax_class' => $str('cat_tax', $cid, 60), 'default_supplier' => $str('cat_supplier', $cid, 120), 'base_uom' => $str('cat_uom', $cid, 40)], fn($v) => $v !== '');
            $entry['batch_tracked'] = !empty($this->arr($req, 'cat_batch')[$cid]);
            $categories[$cid] = $entry;
        }
        $overrides = [];
        foreach (array_keys($this->arr($req, 'ov_tax')) as $pid) {
            $pid = (int)$pid;
            $o = array_filter(['tax_class' => $str('ov_tax', $pid, 60), 'default_supplier' => $str('ov_supplier', $pid, 120), 'base_uom' => $str('ov_uom', $pid, 40)], fn($v) => $v !== '');
            $batch = $this->arr($req, 'ov_batch')[$pid] ?? 'inherit';
            if ($batch === 'yes') $o['batch_tracked'] = true;
            if ($batch === 'no') $o['batch_tracked'] = false;
            if ($o) $overrides[$pid] = $o;
        }
        return ['categories' => $categories, 'overrides' => $overrides];
    }
}
