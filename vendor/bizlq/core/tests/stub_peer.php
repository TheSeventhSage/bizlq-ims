<?php
/**
 * A stub peer for the core gate, run with PHP's built-in server:  php -S 127.0.0.1:PORT tests/stub_peer.php
 * It verifies every request with Bizlq\Core\Integration::verify exactly as an app endpoint would, and
 * answers with the standard JSON shapes. Paths: /ok (verifies, returns the method and body), /slow (sleeps).
 */
require_once dirname(__DIR__) . '/autoload.php';

use Bizlq\Core\{Integration, NonceStore};

$secret = str_repeat('ab', 32);
$nonceFile = sys_get_temp_dir() . '/bizlq-core-stub-nonces-' . (int)($_SERVER['SERVER_PORT'] ?? 0) . '.json';   // one file per run

$nonces = new class($nonceFile) implements NonceStore {
    public function __construct(private string $file) {}
    public function seen(string $client, string $nonce, int $ttlSeconds): bool {
        $d = is_file($this->file) ? (json_decode((string)file_get_contents($this->file), true) ?: []) : [];
        $k = $client . ':' . $nonce; $was = isset($d[$k]); $d[$k] = time();
        file_put_contents($this->file, json_encode($d));
        return $was;
    }
};

header('Content-Type: application/json');
$path = $_SERVER['REQUEST_URI'] ?? '/';
$body = (string)file_get_contents('php://input');

if (str_starts_with($path, '/slow')) { usleep(1500000); echo json_encode(['ok' => true]); exit; }

$err = Integration::verify(['k1' => $secret], Integration::headersFromServer($_SERVER), $_SERVER['REQUEST_METHOD'], $path, $body, ['ims', 'crm'], $nonces);
if ($err !== null) {
    http_response_code(Integration::ERROR_STATUS[$err] ?? 401);
    echo json_encode(Integration::errorBody($err, 'Request not accepted.'));
    exit;
}
echo json_encode(['ok' => true, 'method' => $_SERVER['REQUEST_METHOD'], 'body' => $body, 'contract' => $_SERVER['HTTP_X_BIZLQ_CONTRACT'] ?? null]);
