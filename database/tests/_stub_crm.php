<?php
/**
 * A stand-in for the CRM's GET /api/v1/customers/lookup.php, for the lookup gate (run with `php -S ... _stub_crm.php`).
 * It verifies the IMS signature exactly as the real CRM must, then behaves according to the last four digits of the phone:
 *
 *   1111  fast, found (renamed, with tags)       2222  fast, not found
 *   3333  slow (1.5 s, over the 1 s limit)                              4444  HTTP 500
 *   5555  garbage (not JSON)                      6666  200 but breaks the contract
 *   7777  HTTP 403 (the CRM refuses)
 *
 * Every request that passes the signature check appends "tenant_id phone" to the file named by STUB_LOG, so the test can
 * count how many times the CRM was actually called.
 */
require __DIR__ . '/../../vendor/bizlq/core/autoload.php';

use Bizlq\Core\Integration;
use Bizlq\Core\NonceStore;

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH);
if ($path !== '/api/v1/customers/lookup.php') { http_response_code(404); exit; }

$nonces = new class implements NonceStore {
    public function seen(string $client, string $nonce, int $ttl): bool {
        $f = sys_get_temp_dir() . '/ims-stub-crm-nonces.json';
        $all = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
        $all = array_filter($all, fn($t) => $t > time() - $ttl);
        $k = $client . ':' . $nonce; $seen = isset($all[$k]); $all[$k] = time();
        file_put_contents($f, json_encode($all));
        return $seen;
    }
};
$reason = Integration::verify(['k1' => str_repeat('ab', 32)], Integration::headersFromServer($_SERVER), $_SERVER['REQUEST_METHOD'], $uri, '', ['ims'], $nonces);
header('Content-Type: application/json; charset=utf-8');
if ($reason !== null) { http_response_code(401); echo json_encode(['ok' => false, 'error' => ['code' => $reason, 'message' => 'refused']]); exit; }

$tenant = (int)($_GET['tenant_id'] ?? 0);
$phone = (string)($_GET['phone'] ?? '');
if (getenv('STUB_LOG')) file_put_contents(getenv('STUB_LOG'), "{$tenant} {$phone}\n", FILE_APPEND | LOCK_EX);
$tail = substr($phone, -4);

switch ($tail) {
    case '1111':
        echo json_encode(['ok' => true, 'found' => true, 'customer' => ['id' => 123, 'name' => 'Chika Eze-Okafor', 'phone' => $phone, 'tags' => ['Wholesale', 'VIP'], 'purchase_count' => 7, 'last_purchase_at' => '2026-09-30T11:20:00+01:00', 'profile_url' => 'http://crm.example/customer.php?id=123']]);
        break;
    case '2222': echo json_encode(['ok' => true, 'found' => false]); break;
    case '3333': usleep(1500000); echo json_encode(['ok' => true, 'found' => false]); break;
    case '4444': http_response_code(500); echo json_encode(['ok' => false, 'error' => ['code' => 'server_error', 'message' => 'boom']]); break;
    case '5555': echo '<html>not json</html>'; break;
    case '6666': echo json_encode(['ok' => true, 'found' => true, 'customer' => ['name' => 'No id and no phone']]); break;
    case '7777': http_response_code(403); echo json_encode(['ok' => false, 'error' => ['code' => 'integration_disabled', 'message' => 'no']]); break;
    default: echo json_encode(['ok' => true, 'found' => false]);
}
