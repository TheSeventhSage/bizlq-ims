<?php
declare(strict_types=1);
/**
 * Core gate: every BIZLQ app runs this same file (from its vendored copy of the core) and the core repository
 * runs it too. No database, no network.
 *
 *   php tests/core_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }

use Bizlq\Core\{CircuitBreaker, CircuitStore, Csrf, Flash, Http, HttpClient, Integration, Logger, Money, NonceStore, Phone, Sanitize, Schema, SignedClient, Time, Uuid};

require_once dirname(__DIR__) . '/autoload.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
function vec(string $file): array { return json_decode((string)file_get_contents(dirname(__DIR__) . '/vectors/' . $file), true); }

echo "\n=== A: Phone::normalize vectors ===\n";
$bad = [];
foreach (vec('phone.json')['normalize'] as [$in, $out]) if (Phone::normalize($in) !== $out) $bad[] = "'{$in}' => " . var_export(Phone::normalize($in), true);
check(count(vec('phone.json')['normalize']) . ' vectors', !$bad, implode('; ', $bad));
check('local, compact and whatsapp forms', Phone::local('+2348031234567') === '0803 123 4567' && Phone::localCompact('+2348031234567') === '08031234567' && Phone::whatsappDigits('+2348031234567') === '2348031234567');
check('looksLikePhone', Phone::looksLikePhone('0803 123') && !Phone::looksLikePhone('Chika') && !Phone::looksLikePhone('08'));

echo "\n=== B: Money vectors ===\n";
$m = vec('money.json'); $bad = [];
foreach ($m['parse'] as [$in, $out])           if (Money::parse($in) !== $out) $bad[] = "parse({$in})";
foreach ($m['parseNaira'] as [$in, $out])      if (Money::parseNaira($in) !== $out) $bad[] = "parseNaira({$in})";
foreach ($m['format'] as [$in, $out])          if (Money::format($in) !== $out) $bad[] = "format({$in})";
foreach ($m['input'] as [$in, $out])           if (Money::input($in) !== $out) $bad[] = "input({$in})";
foreach ($m['naira'] as [$in, $out])           if (Money::naira($in) !== $out) $bad[] = "naira({$in})";
foreach ($m['mulQty'] as [$k, $q, $out])       if (Money::mulQty($k, $q) !== $out) $bad[] = "mulQty({$k},{$q})";
foreach ($m['pct'] as [$k, $r, $out])          if (Money::pct($k, $r) !== $out) $bad[] = "pct({$k},{$r})";
foreach ($m['ratio'] as [$k, $n, $d, $out])    if (Money::ratio($k, $n, $d) !== $out) $bad[] = "ratio({$k})";
foreach ($m['perUnit'] as [$k, $q, $out])      if (Money::perUnit($k, $q) !== $out) $bad[] = "perUnit({$k})";
foreach ($m['average'] as [$t, $c, $out])      if (Money::average($t, $c) !== $out) $bad[] = "average({$t},{$c})";
foreach ($m['split'] as [$t, $w, $out])        if (Money::split($t, $w) !== $out) $bad[] = "split({$t})";
check('all money vectors', !$bad, implode(', ', $bad));
check('split sums exactly for awkward inputs', (function () { foreach ([[1, [1, 1, 1]], [100, [3, 3, 3]], [7, [1, 2, 4]], [1000001, [13, 29, 31, 7]]] as [$t, $w]) if (array_sum(Money::split($t, $w)) !== $t) return false; return true; })());
check('split handles a N100M line with a N10M discount without overflow', Money::split(1_000_000_000, [10_000_000_000, 5]) === [1_000_000_000, 0] && Money::split(1_000_000_000, [10_000_000_000, 10_000_000_000]) === [500_000_000, 500_000_000]);
check('split refuses a negative weight', (function () { try { Money::split(10, [5, -1]); return false; } catch (InvalidArgumentException) { return true; } })());
$over = false; try { Money::mulQty(PHP_INT_MAX >> 1, 9999); } catch (RuntimeException $e) { $over = true; }
check('absurd amounts throw instead of overflowing', $over);
check('format/parse round trip over a sweep', (function () { for ($k = -250000; $k <= 250000; $k += 137) if (Money::parse(Money::input($k)) !== $k) return false; return true; })());

echo "\n=== C: request signing (the scheme in CRM-INTEGRATION-PLAN Sec. 7.1) ===\n";
$sv = vec('signing.json'); $secret = $sv['secret']; $ts = $sv['timestamp']; $nonce = $sv['nonce'];
$bad = [];
foreach ($sv['cases'] as $c) if (Integration::sign($secret, $ts, $nonce, $c['method'], $c['path'], $c['body']) !== $c['signature']) $bad[] = $c['method'] . ' ' . $c['path'];
check('golden signatures reproduce (an independent implementation must match these)', !$bad, implode('; ', $bad));
check('method case does not matter', Integration::sign($secret, $ts, $nonce, 'get', $sv['cases'][0]['path'], '') === $sv['cases'][0]['signature']);

final class MemoryNonces implements NonceStore {
    public array $seen = [];
    public function seen(string $client, string $nonce, int $ttlSeconds): bool { $k = $client . ':' . $nonce; $was = isset($this->seen[$k]); $this->seen[$k] = true; return $was; }
}
$keys = ['k1' => $secret, 'k2' => str_repeat('cd', 32)];
$path = '/api/internal/v1/changes.php?after_id=0&limit=200';
$hdr = function (string $key, string $client = 'crm', string $method = 'GET', ?string $p = null, string $body = '', ?int $at = null) use ($keys, $path) {
    $lines = Integration::headers($key, $keys[$key], $client, $method, $p ?? $path, $body, $at ?? time());
    $out = []; foreach ($lines as $l) { [$n, $v] = explode(': ', $l, 2); $out[$n] = $v; } return $out;
};
$ver = fn(array $h, string $method = 'GET', ?string $p = null, string $body = '', ?MemoryNonces $n = null, ?int $now = null) => Integration::verify($keys, $h, $method, $p ?? $path, $body, ['crm'], $n, $now);

check('a valid request verifies', $ver($hdr('k1')) === null);
check('so does one signed with the second (rotation) key', $ver($hdr('k2')) === null);
check('a tampered body is rejected', $ver($hdr('k1', 'crm', 'POST', '/x', '{"a":1}'), 'POST', '/x', '{"a":2}') === 'bad_signature');
check('a different path or query is rejected', $ver($hdr('k1'), 'GET', '/api/internal/v1/changes.php?after_id=1&limit=200') === 'bad_signature');
check('a different method is rejected', $ver($hdr('k1'), 'POST') === 'bad_signature');
check('a stale timestamp is rejected (301 s old)', $ver($hdr('k1', 'crm', 'GET', null, '', time() - 301)) === 'stale_timestamp');
check('and a future one too', $ver($hdr('k1', 'crm', 'GET', null, '', time() + 301)) === 'stale_timestamp');
check('300 s of clock skew is tolerated', $ver($hdr('k1', 'crm', 'GET', null, '', time() - 300)) === null);
check('an unknown client is rejected', $ver($hdr('k1', 'evil')) === 'unknown_client');
$h = $hdr('k1'); $h['X-Bizlq-Key'] = 'k9';
check('an unknown key id is rejected', $ver($h) === 'unknown_key');
$h = $hdr('k1'); $h['X-Bizlq-Key'] = 'k2';
check('a signature made with another key is rejected', $ver($h) === 'bad_signature');
$h = $hdr('k1'); $h['X-Bizlq-Timestamp'] = 'soon';
check('a non-numeric timestamp is rejected', $ver($h) === 'bad_timestamp');
$h = $hdr('k1'); unset($h['X-Bizlq-Signature']);
check('a missing signature is rejected', $ver($h) === 'bad_signature');
$nonces = new MemoryNonces(); $h = $hdr('k1');
check('first use of a nonce passes', $ver($h, 'GET', null, '', $nonces) === null);
check('the same request replayed is rejected', $ver($h, 'GET', null, '', $nonces) === 'replayed');
$nonces2 = new MemoryNonces();
$forged = $hdr('k1'); $forged['X-Bizlq-Signature'] = base64_encode('nope');
$ver($forged, 'GET', null, '', $nonces2);
check('an unsigned or forged request never reaches the nonce store', $nonces2->seen === []);
check('headersFromServer reads the X-Bizlq headers', Integration::headersFromServer(['HTTP_X_BIZLQ_CLIENT' => 'ims', 'HTTP_X_BIZLQ_KEY' => 'k1', 'HTTP_X_BIZLQ_NONCE' => 'ab', 'HTTP_OTHER' => 'x']) === ['X-Bizlq-Client' => 'ims', 'X-Bizlq-Key' => 'k1', 'X-Bizlq-Nonce' => 'ab']);
$short = false; try { Integration::sign('short', 1, 'ab', 'GET', '/', ''); } catch (InvalidArgumentException $e) { $short = true; }
check('a secret shorter than 32 characters is refused', $short);

echo "\n=== D: contracts (the golden files both apps validate against) ===\n";
foreach (['sale.upserted', 'customer.upserted', 'changes.response', 'changes.resync', 'ack.request', 'identity', 'crm.lookup.response', 'error'] as $name) {
    $errs = Schema::validate($name, Schema::example($name));
    check("the example in {$name}.json is valid against its own schema", !$errs, implode('; ', $errs));
}
$sale = Schema::example('sale.upserted');
$mut = fn(callable $f) => (function () use ($sale, $f) { $s = $sale; $f($s); return $s; })();
check('a float amount of money is refused (money is integer kobo)', Schema::validate('sale.upserted', $mut(fn(&$s) => $s['data']['total_kobo'] = 9000.5)) !== []);
check('a decimal-string amount is refused', Schema::validate('sale.upserted', $mut(fn(&$s) => $s['data']['items'][0]['unit_price_kobo'] = '4500.00')) !== []);
check('an un-normalised phone is refused', Schema::validate('sale.upserted', $mut(fn(&$s) => $s['data']['customer']['phone'] = '08031234567')) !== []);
check('an unknown status is refused', Schema::validate('sale.upserted', $mut(fn(&$s) => $s['data']['status'] = 'refunded')) !== []);
$erased = Schema::example('customer.upserted'); $erased['data'] = ['ims_customer_id' => 57, 'name' => 'Erased customer', 'phone' => null, 'email' => null, 'is_active' => false, 'erased' => true];
check('an erased customer event (phone null) is valid', Schema::validate('customer.upserted', $erased) === []);
$badPhone = Schema::example('customer.upserted'); $badPhone['data']['phone'] = '08031234567';
check('a live customer still needs a normalised phone', Schema::validate('customer.upserted', $badPhone) !== []);
check('the changes page may carry an epoch', Schema::validate('changes.response', Schema::example('changes.response') + ['epoch' => 'abc']) === [] && isset(Schema::example('changes.response')['epoch']));
$ack = Schema::example('ack.request'); $ack['links'][0]['tenant_id'] = 4;
check('an ack link may name its business', Schema::validate('ack.request', $ack) === []);
check('a missing required field is refused', Schema::validate('sale.upserted', $mut(function (&$s) { unset($s['data']['sale_id']); })) !== []);
check('an extra unknown field is accepted (additive changes within a major)', Schema::validate('sale.upserted', $mut(fn(&$s) => $s['data']['loyalty_points'] = 5)) === []);
check('a timestamp without an offset is refused', Schema::validate('sale.upserted', $mut(fn(&$s) => $s['occurred_at'] = '2026-10-06 14:05:00')) !== []);
check('the resync response requires the head and the oldest retained id', Schema::validate('changes.resync', ['ok' => false, 'error' => ['code' => 'resync_needed', 'message' => 'x']]) !== []);

echo "\n=== E: circuit breaker ===\n";
final class MemoryStore implements CircuitStore {
    public array $d = [];
    public function get(string $name): ?string { return $this->d[$name] ?? null; }
    public function set(string $name, string $value): void { $this->d[$name] = $value; }
}
$cb = new CircuitBreaker(new MemoryStore(), 'crm', 3, 60);
$t = 1000;
check('closed at the start', $cb->allow($t));
$cb->failure($t); $cb->failure($t);
check('still closed after two failures', $cb->allow($t));
$cb->failure($t);
check('open after three consecutive failures', !$cb->allow($t) && $cb->isOpen($t + 59));
check('one trial is allowed after 60 seconds', $cb->allow($t + 60));
$cb->failure($t + 60);
check('a failed trial re-opens it', !$cb->allow($t + 61));
$cb->success();
check('a success closes it', $cb->allow($t + 61));
$cb->failure($t); $cb->failure($t); $cb->success(); $cb->failure($t);
check('a success resets the count (failures must be consecutive)', $cb->allow($t));

echo "\n=== F: Sanitize, Time, Uuid ===\n";
check('Sanitize::string strips tags, control characters and trims', Sanitize::string("  <b>Ada</b>\x07 Obi ") === 'Ada Obi' && Sanitize::string(['x']) === '');
check('Sanitize::string honours the length cap (multibyte safe)', Sanitize::string('abcdef', 3) === 'abc' && Sanitize::string('ééééé', 2) === 'éé');
check('Sanitize::text keeps newlines', Sanitize::text("line one\r\nline two") === "line one\nline two");
check('Sanitize::date accepts real dates only', Sanitize::date('2026-10-06') === '2026-10-06' && Sanitize::date('2026-02-30') === null && Sanitize::date('06/10/2026') === null);
check('Sanitize::email', Sanitize::email('ada@example.com') === 'ada@example.com' && Sanitize::email('nope') === null && Sanitize::email('') === null);
check('Time uses Africa/Lagos', Time::tz()->getName() === 'Africa/Lagos');
check('Time::fromIso converts any offset to Lagos local time', Time::fromIso('2026-10-06T13:05:00Z') === '2026-10-06 14:05:00' && Time::fromIso('2026-10-06T14:05:00+01:00') === '2026-10-06 14:05:00' && Time::fromIso('garbage') === null);
check('Time::toIso gives an offset', Time::toIso('2026-10-06 14:05:00') === '2026-10-06T14:05:00+01:00');
check('Time::minutesAgo and ago', Time::minutesAgo((new DateTimeImmutable('-5 minutes', Time::tz()))->format('Y-m-d H:i:s')) === '5 minutes ago' && Time::ago(null) === 'never' && Time::ago(Time::today() . ' 00:00:01') === 'today');
check('Uuid v4 shape and uniqueness', Uuid::isValid(Uuid::v4()) && Uuid::v4() !== Uuid::v4());
check('Uuid v5 is deterministic and name dependent', Uuid::v5(Uuid::NS_BIZLQ_BACKFILL, 'backfill:sale:4:981') === Uuid::v5(Uuid::NS_BIZLQ_BACKFILL, 'backfill:sale:4:981') && Uuid::v5(Uuid::NS_BIZLQ_BACKFILL, 'a') !== Uuid::v5(Uuid::NS_BIZLQ_BACKFILL, 'b'));
check('Uuid v5 matches the RFC 4122 DNS example', Uuid::v5('6ba7b810-9dad-11d1-80b4-00c04fd430c8', 'python.org') === '886313e1-3b8a-5372-9b90-0c9aee199e5d');

echo "\n=== G: Csrf, Flash, Http, Logger ===\n";
$_SESSION = [];
$tok = Csrf::token();
check('a CSRF token is 64 hex characters and stable within a session', preg_match('/^[0-9a-f]{64}$/', $tok) === 1 && Csrf::token() === $tok);
$_POST = ['csrf_token' => $tok]; check('the right token verifies', Csrf::verify());
$_POST = ['csrf_token' => 'x' . substr($tok, 1)]; check('a wrong token fails', !Csrf::verify());
$_POST = ['csrf_token' => ['a']]; check('an array token fails safely', !Csrf::verify());
$_POST = [];
check('the field carries the token', strpos(Csrf::field(), $tok) !== false);
Flash::error('boom'); $f = Flash::get();
check('a flash message is delivered once', $f === ['type' => 'error', 'msg' => 'boom'] && Flash::get() === null);
check('the strict CSP allows no inline script and no eval', strpos(Http::STRICT_CSP, "script-src 'self';") !== false && strpos(Http::STRICT_CSP, 'unsafe') === false);
$logDir = sys_get_temp_dir() . '/bizlq-core-test-' . getmypid(); define('LOG_PATH', $logDir);
Logger::error('core gate probe');
check('the logger writes to LOG_PATH', is_file($logDir . '/app.log') && strpos((string)file_get_contents($logDir . '/app.log'), 'core gate probe') !== false);
@unlink($logDir . '/app.log'); @rmdir($logDir);

echo "\n=== H: a signed client talks to a verifying peer (real HTTP, stub server) ===\n";
$port = random_int(20000, 40000);
$php = PHP_BINARY;
$proc = proc_open([$php, '-S', "127.0.0.1:{$port}", __DIR__ . '/stub_peer.php'], [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . "/bizlq-stub-{$port}.out", 'w'], 2 => ['file', sys_get_temp_dir() . "/bizlq-stub-{$port}.err", 'w']], $pipes);
$up = false;
for ($i = 0; $i < 40 && !$up; $i++) { $fp = @fsockopen('127.0.0.1', $port, $en, $es, 0.2); if ($fp) { fclose($fp); $up = true; } else usleep(100000); }
check('the stub peer started', $up);
if ($up) {
    $good = new SignedClient('k1', str_repeat('ab', 32), 'crm');
    $r = $good->get("http://127.0.0.1:{$port}/ok?after_id=0&limit=200");
    check('a correctly signed GET is accepted', $r['status'] === 200 && ($r['json']['ok'] ?? false) === true && $r['json']['method'] === 'GET', "status {$r['status']}");
    $r = $good->post("http://127.0.0.1:{$port}/ok", ['through_id' => 5, 'note' => 'naira: ' . "\u{20A6}"]);
    check('a signed POST body arrives intact and the body hash verifies', $r['status'] === 200 && json_decode($r['json']['body'], true)['through_id'] === 5, "status {$r['status']}");
    check('the contract version header is sent', ($r['json']['contract'] ?? null) === '1');
    $r = (new SignedClient('k1', str_repeat('cd', 32), 'crm'))->get("http://127.0.0.1:{$port}/ok");
    check('the wrong secret is refused with the standard error body', $r['status'] === 401 && ($r['json']['error']['code'] ?? '') === 'bad_signature', "status {$r['status']}");
    $r = (new SignedClient('k9', str_repeat('ab', 32), 'crm'))->get("http://127.0.0.1:{$port}/ok");
    check('an unknown key id is refused', $r['status'] === 401 && ($r['json']['error']['code'] ?? '') === 'unknown_key');
    $r = (new SignedClient('k1', str_repeat('ab', 32), 'intruder'))->get("http://127.0.0.1:{$port}/ok");
    check('an unknown client is refused', $r['status'] === 401 && ($r['json']['error']['code'] ?? '') === 'unknown_client');
    // Replay: send the very same signed request twice.
    $h = Integration::headers('k1', str_repeat('ab', 32), 'crm', 'GET', '/ok');
    $call = function () use ($port, $h) { return HttpClient::request('GET', "http://127.0.0.1:{$port}/ok", $h); };
    $first = $call(); $second = $call();
    check('replaying the identical request is refused', $first['status'] === 200 && $second['status'] === 401 && (json_decode($second['body'], true)['error']['code'] ?? '') === 'replayed', "{$first['status']} then {$second['status']}");
    $r = (new SignedClient('k1', str_repeat('ab', 32), 'crm', 0.3, 5.0))->get("http://127.0.0.1:{$port}/slow", 0.4);
    check('a slow peer is cut off at the timeout and reported as status 0, never an exception', $r['status'] === 0 && $r['error'] !== null && $r['ms'] < 1200, "{$r['ms']} ms");
}
$r = (new SignedClient('k1', str_repeat('ab', 32), 'crm', 0.3, 0.5))->get('http://127.0.0.1:1/unreachable');
check('an unreachable peer is status 0 with an error string', $r['status'] === 0 && is_string($r['error']) && $r['json'] === null);
if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
@unlink(sys_get_temp_dir() . '/bizlq-core-stub-nonces.json');

echo "
=== I: the package is complete when vendored ===
";
$root = dirname(__DIR__);
$need = ['autoload.php', 'functions.php', 'compat/globals.php', 'views/components.php', 'VERSION', 'docs/ADOPTING.md'];
$missing = array_values(array_filter($need, fn($f) => !is_file($root . '/' . $f)));
check('every file the docs tell an app to load is present (autoload, functions, compat, views)', $missing === [], implode(', ', $missing));

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
