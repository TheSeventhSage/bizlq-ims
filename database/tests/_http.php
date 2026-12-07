<?php
// Shared helpers for HTTP gates: requests, sign-in, form tokens, fixtures.
require_once __DIR__ . '/_test_server.php';

function http(int $port, string $method, string $path, string $jar, array $post = [], array $headers = []): array
{
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar];
    if ($method === 'POST') { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
    if ($headers) $o[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    $head = substr($raw, 0, $hs);
    return ['status' => $st, 'head' => $head, 'body' => substr($raw, $hs), 'location' => preg_match('/^Location:\s*(.+)$/mi', $head, $m) ? trim($m[1]) : ''];
}

function login(int $port, string $user, string $password = 'pw-123456'): string
{
    $jar = tempnam(sys_get_temp_dir(), 'jar');
    http($port, 'POST', '/login.php', $jar, ['username' => $user, 'password' => $password, 'csrf_token' => ims_login_token($port, $jar)]);
    return $jar;
}

function token(string $html): string { return preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) ? $m[1] : ''; }

// A business with one user per system role; removed at shutdown.
function roleBusiness(string $tier = 'enterprise'): array
{
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier, enterprise_eligible, tier_activated_at) VALUES (?, ?, 'enterprise', 'override', ?, 1, NOW())",
        ['__ROLES__ ' . uniqid(), 'roles' . uniqid() . '@bizlq.local', $tier]);
    $t = (int)Database::lastInsertId();
    setting($t, 'day.mode', 'daily');
    $_SESSION['tenant_id'] = $t;
    \Ims\Modules\Locations\LocationService::ensureMain($t);
    $roles = RoleModel::ensureSystemRoles($t);
    $users = [];
    foreach (['Owner', 'Manager', 'Cashier', 'Accountant'] as $role) {
        $u = strtolower($role) . '_' . substr(uniqid(), -7);
        Database::query("INSERT INTO users (tenant_id, role_id, is_active, username, email, email_verified, password_hash) VALUES (?, ?, 1, ?, ?, 1, ?)",
            [$t, $roles[$role], $u, $u . '@t.test', password_hash('pw-123456', PASSWORD_BCRYPT)]);
        $users[$role] = $u;
    }
    register_shutdown_function(function () use ($t) {
        foreach (['business_days', 'tenant_settings', 'tenant_audit_log', 'tax_classes', 'products', 'categories', 'inventory', 'stock_movements', 'locations', 'role_permissions', 'roles', 'users', 'tenants'] as $tbl) {
            try { Database::query("DELETE FROM `{$tbl}` WHERE " . ($tbl === 'tenants' ? 'id' : 'tenant_id') . ' = ?', [$t]); } catch (Throwable) {}
        }
    });
    Database::query('DELETE FROM rate_limits');
    return [$t, $users];
}
