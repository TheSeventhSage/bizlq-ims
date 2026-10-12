<?php
declare(strict_types=1);
// Kernel gate with a database: transactions, retry, time zone, limits, idempotency.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }

use Bizlq\Core\Database;
use Bizlq\Core\Kernel\{Abilities, App, Clock, Context, DbSettingsStore, FixedClock, Idempotency, Kernel, RateLimiter, Request, Response, Router, Session, Settings, Testing};

require_once dirname(__DIR__) . '/autoload.php';

if (!defined('DB_NAME')) {
    define('DB_HOST', getenv('CORE_DB_HOST') ?: 'localhost');
    define('DB_PORT', (int)(getenv('CORE_DB_PORT') ?: 3306));
    define('DB_USER', getenv('CORE_DB_USER') ?: 'root');
    define('DB_PASS', getenv('CORE_DB_PASS') ?: '');
    define('DB_CHARSET', 'utf8mb4');
    define('DB_NAME', Testing::testDatabaseName('CORE_TEST_DB', 'core_test'));
    $boot = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT, DB_USER, DB_PASS);
    $boot->exec('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '`');
}
if (!str_ends_with(DB_NAME, '_test')) { fwrite(STDERR, "Refusing: not a test database.\n"); exit(2); }
Testing::assertTestDatabase();

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
$T = 'kd' . getmypid();
Database::query("CREATE TABLE {$T}_items (id INT PRIMARY KEY, v INT NOT NULL DEFAULT 0) ENGINE=InnoDB");
Database::query("CREATE TABLE {$T}_rl (bucket VARCHAR(191) PRIMARY KEY, attempts INT UNSIGNED NOT NULL DEFAULT 0, window_start DATETIME NOT NULL) ENGINE=InnoDB");
Database::query("CREATE TABLE {$T}_idem (`key` CHAR(64) PRIMARY KEY, tenant_id INT NULL, status SMALLINT NULL, location VARCHAR(500) NULL, created_at DATETIME NOT NULL) ENGINE=InnoDB");
Database::query("CREATE TABLE {$T}_set (tenant_id INT NOT NULL, `key` VARCHAR(64) NOT NULL, `value` TEXT NOT NULL, updated_by INT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (tenant_id, `key`)) ENGINE=InnoDB");
register_shutdown_function(function () use ($T) { foreach (['items', 'rl', 'idem', 'set'] as $x) { try { Database::query("DROP TABLE IF EXISTS {$T}_{$x}"); } catch (Throwable) {} } });
for ($i = 1; $i <= 60; $i++) Database::query("INSERT INTO {$T}_items (id) VALUES (?)", [$i]);

echo "\n=== D1: connection ===\n";
check('session time zone is +01:00', Database::fetchValue('SELECT @@session.time_zone') === '+01:00');
$q0 = Database::stats()['queries'];
Database::fetchValue('SELECT 1'); Database::fetchValue('SELECT 2');
check('query counter counts', Database::stats()['queries'] - $q0 === 2);

echo "\n=== D2: transactions, savepoints, after-commit ===\n";
$log = [];
Database::transaction(function () use ($T, &$log) {
    Database::query("UPDATE {$T}_items SET v = 1 WHERE id = 1");
    Database::afterCommit(function () use (&$log) { $log[] = 'outer'; });
    try {
        Database::transaction(function () use ($T, &$log) {
            Database::query("UPDATE {$T}_items SET v = 99 WHERE id = 2");
            Database::afterCommit(function () use (&$log) { $log[] = 'inner-failed'; });
            throw new RuntimeException('inner fails');
        });
    } catch (RuntimeException) {}
    Database::transaction(function () use ($T, &$log) {
        Database::query("UPDATE {$T}_items SET v = 3 WHERE id = 3");
        Database::afterCommit(function () use (&$log) { $log[] = 'inner-ok'; });
    });
    check('after-commit callbacks wait for the outer commit', $log === []);
});
check('inner savepoint rolled back alone', (int)Database::fetchValue("SELECT v FROM {$T}_items WHERE id = 2") === 0 && (int)Database::fetchValue("SELECT v FROM {$T}_items WHERE id = 1") === 1);
check('callbacks from a failed savepoint are dropped; others run in order', $log === ['outer', 'inner-ok'], implode(',', $log));
$log = [];
try { Database::transaction(function () use (&$log) { Database::afterCommit(function () use (&$log) { $log[] = 'x'; }); throw new RuntimeException('outer fails'); }); } catch (RuntimeException) {}
check('outer rollback drops every callback', $log === [] && !Database::inTransaction());
Database::afterCommit(function () use (&$log) { $log[] = 'now'; });
check('outside a transaction a callback runs at once', $log === ['now']);
Database::transaction(function () { Database::afterCommit(function () { throw new RuntimeException('callback breaks'); }); });
check('a failing callback does not break the commit', !Database::inTransaction());
Database::beginTransaction(); $log = [];
Database::afterCommit(function () use (&$log) { $log[] = 'manual'; });
Database::commit();
check('legacy begin/commit also flushes callbacks', $log === ['manual']);

echo "\n=== D3: deadlock retry ===\n";
$child = <<<'PHP'
<?php
[$h, $p, $u, $pw, $db, $t] = array_slice($argv, 1);
$pdo = new PDO("mysql:host=$h;port=$p;dbname=$db", $u, $pw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->beginTransaction();
$pdo->exec("UPDATE {$t}_items SET v = v + 1 WHERE id BETWEEN 2 AND 60");
fwrite(STDOUT, "ready\n"); fflush(STDOUT);
fgets(STDIN);
try { $pdo->exec("UPDATE {$t}_items SET v = v + 1 WHERE id = 1"); $pdo->commit(); fwrite(STDOUT, "child committed\n"); }
catch (Throwable $e) { fwrite(STDOUT, 'child error ' . $e->getMessage() . "\n"); }
PHP;
$childFile = sys_get_temp_dir() . "/{$T}_child.php";
file_put_contents($childFile, $child);
function deadlockOnce(string $T, string $childFile, bool $retry): array
{
    $proc = proc_open([PHP_BINARY, $childFile, DB_HOST, (string)DB_PORT, DB_USER, DB_PASS, DB_NAME, $T], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    while (($line = fgets($pipes[1])) !== false && !str_contains($line, 'ready')) {}
    $attempts = 0; $err = null;
    try {
        Database::transaction(function () use ($T, &$attempts, $pipes) {
            $attempts++;
            Database::query("UPDATE {$T}_items SET v = v + 100 WHERE id = 1");
            if ($attempts === 1) {
                fwrite($pipes[0], "go\n"); fflush($pipes[0]);
                usleep(400000);
                Database::query("UPDATE {$T}_items SET v = v + 100 WHERE id = 2");
            }
        }, $retry);
    } catch (Throwable $e) { $err = $e; }
    $out = stream_get_contents($pipes[1]); proc_close($proc);
    return [$attempts, $err, trim($out)];
}
Database::query("UPDATE {$T}_items SET v = 0");
[$attempts, $err, $childOut] = deadlockOnce($T, $childFile, true);
$v1 = (int)Database::fetchValue("SELECT v FROM {$T}_items WHERE id = 1");
check('a deadlock victim retries and then commits', $err === null && $attempts === 2 && $v1 === 101, "attempts {$attempts}, id1 v {$v1}, child: {$childOut}" . ($err ? ', error ' . $err->getMessage() : ''));
Database::query("UPDATE {$T}_items SET v = 0");
[$attempts, $err] = deadlockOnce($T, $childFile, false);
check('without opt-in the deadlock surfaces (no retry)', $attempts === 1 && $err !== null && Database::isRetryable($err), $err ? substr($err->getMessage(), 0, 80) : 'no error');
$pe = new PDOException('lock wait'); $pe->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
check('only a deadlock is retryable: not a lock wait timeout, not a duplicate key', !Database::isRetryable($pe) && !Database::isRetryable((function () { $e = new PDOException('dup'); $e->errorInfo = ['23000', 1062, 'dup']; return $e; })()));

// A lock wait timeout inside a savepoint must undo the whole inner unit.
Database::query("UPDATE {$T}_items SET v = 0 WHERE id IN (10, 11)");
$blocker = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$blocker->beginTransaction(); $blocker->query("SELECT * FROM {$T}_items WHERE id = 11 FOR UPDATE")->fetchAll();
Database::query('SET SESSION innodb_lock_wait_timeout = 1');
Database::transaction(function () use ($T) {
    try {
        Database::transaction(function () use ($T) {
            Database::query("UPDATE {$T}_items SET v = 10 WHERE id = 10");
            Database::query("UPDATE {$T}_items SET v = 11 WHERE id = 11");   // waits, then times out
        });
    } catch (PDOException) {}
});
$blocker->rollBack();
Database::query('SET SESSION innodb_lock_wait_timeout = 50');
check('a timed-out savepoint leaves none of its earlier writes', (int)Database::fetchValue("SELECT v FROM {$T}_items WHERE id = 10") === 0);
// A deadlock inside a savepoint kills the whole transaction: nothing may run after it.
function deadlockInSavepoint(string $T, string $childFile, bool $retry): array
{
    $proc = proc_open([PHP_BINARY, $childFile, DB_HOST, (string)DB_PORT, DB_USER, DB_PASS, DB_NAME, $T], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    while (($line = fgets($pipes[1])) !== false && !str_contains($line, 'ready')) {}
    $attempts = 0; $after = []; $err = null;
    try {
        Database::transaction(function () use ($T, &$attempts, &$after, $pipes) {
            $attempts++;
            Database::query("UPDATE {$T}_items SET v = v + 100 WHERE id = 1");
            try {
                Database::transaction(function () use ($T, $attempts, $pipes) {
                    if ($attempts === 1) {
                        fwrite($pipes[0], "go\n"); fflush($pipes[0]);
                        usleep(400000);
                        Database::query("UPDATE {$T}_items SET v = v + 100 WHERE id = 2");
                    }
                });
            } catch (PDOException) {}
            try { Database::query("UPDATE {$T}_items SET v = v + 1000 WHERE id = 3"); $after[] = "write ran on attempt {$attempts}"; }
            catch (RuntimeException $e) { $after[] = "refused on attempt {$attempts}"; }
        }, $retry);
    } catch (Throwable $e) { $err = $e; }
    stream_get_contents($pipes[1]); proc_close($proc);
    return [$attempts, $after, $err];
}
Database::query("UPDATE {$T}_items SET v = 0");
[$attempts, $after, $err] = deadlockInSavepoint($T, $childFile, false);
check('after a deadlock in a savepoint, later writes are refused and the commit fails',
      // Item 3 holds only the other connection's +1.
      $after === ['refused on attempt 1'] && $err !== null && (int)Database::fetchValue("SELECT v FROM {$T}_items WHERE id = 3") === 1, json_encode($after) . ' ' . ($err ? get_class($err) : 'no error'));
Database::query("UPDATE {$T}_items SET v = 0");
[$attempts, $after, $err] = deadlockInSavepoint($T, $childFile, true);
check('with retry the whole unit runs again cleanly and commits once',
      $err === null && $attempts === 2 && (int)Database::fetchValue("SELECT v FROM {$T}_items WHERE id = 1") === 101 && (int)Database::fetchValue("SELECT v FROM {$T}_items WHERE id = 3") === 1001,
      json_encode($after) . ' id1=' . Database::fetchValue("SELECT v FROM {$T}_items WHERE id = 1") . ' id3=' . Database::fetchValue("SELECT v FROM {$T}_items WHERE id = 3"));
@unlink($childFile);

echo "\n=== D4: rate limiter ===\n";
$clock = new FixedClock('2026-05-01 10:00:00');
$rl = new RateLimiter("{$T}_rl", $clock);
$hits = [$rl->hit('login:1.2.3.4', 3, 60), $rl->hit('login:1.2.3.4', 3, 60), $rl->hit('login:1.2.3.4', 3, 60), $rl->hit('login:1.2.3.4', 3, 60)];
check('budget of 3 allows 3 and refuses the 4th', $hits === [true, true, true, false]);
check('another bucket is separate', $rl->hit('login:5.6.7.8', 3, 60));
$clock->advance('+61 seconds');
check('a new window starts after the period', $rl->hit('login:1.2.3.4', 3, 60));

echo "\n=== D5: idempotency ===\n";
$idem = new Idempotency("{$T}_idem", $clock);
$key = Idempotency::scope(Idempotency::newKey(), 'sess1');
check('first claim proceeds', $idem->claim($key, 7)[0] === 'new');
[$st, $res] = $idem->claim($key, 7);
check('a repeat while the first runs is told to wait (409)', $st === 'busy' && $res->status === 409);
$idem->finish($key, Response::redirect('/sales/41', 303));
[$st, $res] = $idem->claim($key, 7);
check('a repeat after success replays the same result', $st === 'done' && $res->status === 303 && $res->headers['Location'] === '/sales/41');
$k2 = Idempotency::scope(Idempotency::newKey(), 'sess1');
$idem->claim($k2, 7);
$idem->finish($k2, Response::html('form with errors', 422));
check('a failed attempt frees the key so the person can retry', $idem->claim($k2, 7)[0] === 'new');
$k3 = Idempotency::scope(Idempotency::newKey(), 'sess1');
$idem->claim($k3, 7);
$idem->finish($k3, Response::redirect('/sales/new', 303)->withFlash('error', 'Price is required.'));
check('a redirect back with an error is not replayed as saved', $idem->claim($k3, 7)[0] === 'new');
check('the same raw key in another session is a different key', Idempotency::scope('abc', 's1') !== Idempotency::scope('abc', 's2'));

echo "\n=== D6: kernel double submit ===\n";
final class IdemApp extends App
{
    public int $runs = 0;
    public function sessionName(): string { return 'T'; }
    public function routes(Router $r): void { $r->post('/sales', function () { $this->runs++; return Response::redirect('/sales/' . $this->runs, 303); })->ability('sales.record')->flag('idempotent'); }
    public function identify(Request $req, Session $s): ?array { return ['id' => 1]; }
    public function context(Request $req, ?array $u, Clock $c, string $n, string $r): Context { return new Context(7, 1, new Abilities(['sales.record']), Settings::empty(), $c); }
}
$app = new IdemApp();
$k = (new Kernel($app, $clock))->withIdempotency($idem);
$_SESSION = ['csrf_token' => str_repeat('b', 64)];
$form = ['csrf_token' => str_repeat('b', 64), 'idem_key' => Idempotency::newKey()];
$a = Testing::request($k, 'POST', '/sales', $form);
$b = Testing::request($k, 'POST', '/sales', $form);
check('a double-clicked sale runs once and both answers point to it', $app->runs === 1 && $a->headers['Location'] === '/sales/1' && $b->headers['Location'] === '/sales/1');
check('a form without a key is refused', Testing::request($k, 'POST', '/sales', ['csrf_token' => str_repeat('b', 64)])->status === 400 && $app->runs === 1);

final class TxApp extends App
{
    public array $denials = [];
    public function sessionName(): string { return 'T'; }
    public function routes(Router $r): void { $r->get('/leaky', function () { Database::beginTransaction(); throw new \Bizlq\Core\Kernel\Forbidden('x.y'); })->ability('a.b'); }
    public function identify(Request $req, Session $s): ?array { return ['id' => 1]; }
    public function context(Request $req, ?array $u, Clock $c, string $n, string $r): Context { return new Context(7, 1, new Abilities(['a.b']), Settings::empty(), $c); }
    public function denied(Context $ctx, Request $req, \Bizlq\Core\Kernel\Forbidden $e): void { $this->denials[] = Database::inTransaction() ? 'inside a transaction' : 'after rollback'; }
}
$txApp = new TxApp();
$_SESSION = [];
Testing::request(new Kernel($txApp, $clock), 'GET', '/leaky');
check('a refusal is audited after the open transaction is rolled back', $txApp->denials === ['after rollback'] && !Database::inTransaction(), json_encode($txApp->denials));

echo "\n=== D7: settings store ===\n";
$store = new DbSettingsStore("{$T}_set", $clock);
$store->save(7, 'tenders', ['cash', 'pos'], 3);
$store->save(7, 'tenders', ['cash'], 4);
$store->save(8, 'tenders', ['ussd'], 4);
check('save upserts per business', $store->load(7) === ['tenders' => ['cash']] && $store->load(8) === ['tenders' => ['ussd']]);
check('who and when recorded', Database::fetchOne("SELECT updated_by, updated_at FROM {$T}_set WHERE tenant_id = 7") === ['updated_by' => 4, 'updated_at' => '2026-05-01 10:01:01']);
check('bad table names refused', (function () { try { new DbSettingsStore('x; DROP'); return false; } catch (InvalidArgumentException) { return true; } })());

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
