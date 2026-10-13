<?php
declare(strict_types=1);
// Kernel gate without a database: routing, guard, settings, forms, views, pipeline.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }

use Bizlq\Core\Csv;
use Bizlq\Core\Kernel\{Abilities, App, Clock, Context, FixedClock, Form, Forbidden, Kernel, Request, Response, Route, Router, Session, Settings, SettingsSchema, SettingsStore, Testing, View};

require_once dirname(__DIR__) . '/autoload.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
function threw(callable $fn, string $class = Throwable::class): bool { try { $fn(); return false; } catch (Throwable $e) { return $e instanceof $class; } }

echo "\n=== K1: router ===\n";
$r = new Router('/app');
$r->get('/customers', fn() => null)->name('c.list');
$r->get('/customers/{id}', fn() => null)->name('c.show');
$r->post('/customers/{id}/notes', fn() => null)->name('c.note');
$r->alias('GET', '/customer.php', 'c.show', ['id' => 'query:id']);
[$m, $p, $s] = $r->match('GET', '/customers/42');
check('path parameter extracted', $m?->name === 'c.show' && $p === ['id' => '42'] && $s === 200);
check('an {id} segment takes digits only', $r->match('GET', '/customers/4abc')[2] === 404 && $r->match('GET', '/customers/-1')[2] === 404);
check('trailing slash tolerated', $r->match('GET', '/customers/')[0]?->name === 'c.list');
check('wrong method is 405', $r->match('DELETE', '/customers/42')[2] === 405);
check('unknown path is 404', $r->match('GET', '/nope')[2] === 404);
check('HEAD matches GET', $r->match('HEAD', '/customers')[0]?->name === 'c.list');
check('static paths are case-sensitive', $r->match('GET', '/Customers')[2] === 404);
check('url builds with base path and encodes', $r->url('c.show', ['id' => 'a b']) === '/app/customers/a%20b');
check('extra params become the query', $r->url('c.list', ['page' => 2]) === '/app/customers?page=2');
check('missing param throws', threw(fn() => $r->url('c.show')));
check('a param cannot inject a path segment', !str_contains($r->url('c.show', ['id' => '../x']), '/../'));
$alias = $r->match('GET', '/customer.php')[0];
$req = new Request('GET', '/customer.php', '/customer.php?id=7', ['id' => '7']);
check('legacy alias targets the named route', $alias?->aliasOf === 'c.show' && $r->aliasTarget($alias, $req) === '/app/customers/7');
check('POST needs CSRF by default, GET does not', $r->match('POST', '/customers/1/notes')[0]->needsCsrf() && !$r->match('GET', '/customers')[0]->needsCsrf());
check('signed routes never need CSRF', !(new Route('POST', '/x', fn() => null, 'signed'))->needsCsrf());
check('unknown auth kind refused', threw(fn() => new Route('GET', '/x', fn() => null, 'admin')));
check('an ability cannot be put on a public or signed route', threw(fn() => (new Route('POST', '/x', fn() => null, 'signed'))->ability('a.b'), LogicException::class)
      && threw(fn() => (new Route('GET', '/x', fn() => null, 'public'))->ability('a.b'), LogicException::class));
$rp = new Router();
$rp->get('/p/{a}/{b}', fn() => null);
check('two parameters', $rp->match('GET', '/p/1/2')[1] === ['a' => '1', 'b' => '2']);
check('a parameter never spans a slash', $rp->match('GET', '/p/1/2/3')[2] === 404);

echo "\n=== K2: abilities and context ===\n";
$ab = new Abilities(['crm.manage', 'expenses.manage'], ['crm.manage' => ['crm.view'], 'expenses.manage' => ['expenses.record'], 'expenses.record' => ['expenses.view']], false, ['sales.discount' => 10]);
check('implication expands', $ab->has('crm.view') && $ab->has('expenses.record'));
check('implication is transitive', $ab->has('expenses.view'));
check('nothing extra', !$ab->has('crm.export'));
check('limit read', $ab->limit('sales.discount') === 10 && $ab->limit('sales.price_override') === null);
$cyc = new Abilities(['a'], ['a' => ['b'], 'b' => ['a']]);
check('a cycle in the map terminates', $cyc->has('a') && $cyc->has('b'));
$owner = new Abilities([], [], true, ['sales.discount' => 5]);
check('all-abilities has everything and no limit', $owner->has('anything') && $owner->limit('sales.discount') === null);
$clock = new FixedClock('2026-03-31 23:50:00');
$ctx = new Context(7, 3, $ab, Settings::empty(), $clock);
check('authorize passes', !threw(fn() => $ctx->authorize('crm.view')));
check('authorize throws Forbidden', threw(fn() => $ctx->authorize('billing.manage'), Forbidden::class));
check('today from the clock', $ctx->today() === '2026-03-31');
$clock->advance('+20 minutes');
check('clock advances', $ctx->today() === '2026-04-01');
$dayCtx = new Context(7, 3, $ab, Settings::empty(), $clock, 'active', [], [], [], '', '', fn(Context $c) => '2026-03-31');
check('business date comes from the app rule', $dayCtx->businessDate() === '2026-03-31' && $dayCtx->today() === '2026-04-01');
$sys = Context::system(null, $clock);
check('system context: no user, no business, all abilities', $sys->isSystem() && $sys->businessId === null && $sys->can('x'));
check('requireBusiness throws without one', threw(fn() => $sys->requireBusiness(), LogicException::class));
check('unknown access state refused', threw(fn() => new Context(1, 1, $ab, Settings::empty(), $clock, 'paused')));

echo "\n=== K3: settings ===\n";
$schema = (new SettingsSchema())
    ->define('vat_inclusive', 'bool', false, 'Tax', 'Prices include VAT')
    ->define('float', 'money', 0, 'Cash', 'Opening float', 'settings.manage', null, '', 0)
    ->define('costing', 'enum', 'product', 'Stock', 'Costing method', 'settings.manage', ['product', 'fifo', 'average'])
    ->define('tenders', 'list', ['cash', 'pos', 'transfer'], 'Sales', 'Payment methods', 'settings.manage', ['cash', 'pos', 'transfer', 'ussd'])
    ->define('intro', 'string', '', 'Orders', 'Order page intro', 'orders.settings', null, '', null, 300);
check('declare twice refused', threw(fn() => $schema->define('float', 'int', 0, 'x', 'x')));
check('a default that fails its rule is refused', threw(fn() => (new SettingsSchema())->define('x', 'enum', 'z', 's', 'l', 'a', ['a', 'b'])));
check('bool accepts on/off forms', $schema->validate('vat_inclusive', 'on') === [true, true] && $schema->validate('vat_inclusive', '0') === [true, false]);
check('bool refuses junk', $schema->validate('vat_inclusive', 'maybe')[0] === false);
check('money min enforced', $schema->validate('float', -1)[0] === false && $schema->validate('float', '500000') === [true, 500000]);
check('money refuses decimals as text', $schema->validate('float', '12.5')[0] === false);
check('enum allowed only', $schema->validate('costing', 'lifo')[0] === false);
$intEnum = (new SettingsSchema())->define('days', 'enum', 7, 'S', 'Days', 'a', [7, 14, 30]);
check('an enum of numbers accepts the submitted text "14"', $intEnum->validate('days', '14') === [true, 14]);
check('an unchecked box (null) is off, not an error', $schema->validate('vat_inclusive', null) === [true, false]);
check('a 20-digit number is refused, not a crash', $schema->validate('float', '12345678901234567890')[0] === false);
check('list cleans and checks members', $schema->validate('tenders', [' cash', 'cash', 'pos', '']) === [true, ['cash', 'pos']] && $schema->validate('tenders', ['bitcoin'])[0] === false);
check('string max length', $schema->validate('intro', str_repeat('a', 301))[0] === false);
$mem = new class implements SettingsStore {
    public array $rows = [];
    public function load(int $b): array { return $this->rows[$b] ?? []; }
    public function save(int $b, string $k, mixed $v, ?int $u): void { $this->rows[$b][$k] = $v; }
};
$mem->rows[7] = ['costing' => 'lifo', 'float' => 250000];
$set = Settings::load($schema, $mem, 7);
check('stored value used', $set->get('float') === 250000);
check('stored value that fails its rule falls back to default', $set->get('costing') === 'product');
check('missing value gives default', $set->get('tenders') === ['cash', 'pos', 'transfer']);
check('unknown key throws', threw(fn() => $set->get('nope')));
$noAdmin = new Context(7, 3, new Abilities(['sales.record']), $set, $clock);
check('set needs the ability', threw(fn() => $set->set($noAdmin, $mem, 'float', 1000), Forbidden::class));
$admin = new Context(7, 3, new Abilities(['settings.manage']), $set, $clock);
check('set saves a valid value', $set->set($admin, $mem, 'float', '100000') === [true, ''] && $mem->rows[7]['float'] === 100000 && $set->get('float') === 100000);
[$ok, $why] = $set->set($admin, $mem, 'costing', 'lifo');
check('set refuses an invalid value with a reason', !$ok && str_contains($why, 'Costing method'));
check('system context with no business loads defaults', Settings::load($schema, $mem, null)->get('float') === 0);

echo "\n=== K4: CSV, forms, sessions ===\n";
check('formula cells neutralised', Csv::line(['=SUM(A1)', '+1', '-x', '@a']) === "'=SUM(A1),'+1,'-x,'@a\r\n");
check('numbers stay numbers, negative included', Csv::line([-500, 12.5, 0]) === "-500,12.5,0\r\n");
check('a number held as text is not treated as a formula', Csv::line(['-5', '-12.50', '-5+1']) === "-5,-12.50,'-5+1\r\n");
check('quotes, commas and newlines escaped', Csv::line(['a,b', 'say "hi"', "x\ny"]) === "\"a,b\",\"say \"\"hi\"\"\",\"x\ny\"\r\n");
check('per-column formatter runs before safety', Csv::line(['08031234567'], [0 => fn($v) => '=' . $v]) === "'=08031234567\r\n");
$f = Form::check(['qty' => '2.5', 'price' => '1,500.50', 'm' => 'pos', 'when' => '2026-02-30', 'email' => ' A@B.COM ', 'ph' => '+234 0803 123 4567'],
    ['qty' => 'required|qty|min:0.0001', 'price' => 'required|money|min:1', 'm' => 'in:cash,pos', 'when' => 'date', 'email' => 'email', 'ph' => 'phone', 'note' => 'len:5']);
check('qty, money, enum, email, phone clean', $f->get('qty') === '2.5' && $f->get('price') === 150050 && $f->get('m') === 'pos' && $f->get('email') === 'a@b.com' && $f->get('ph') === '+2348031234567');
check('impossible date refused', isset($f->errors['when']));
check('optional empty field is null', array_key_exists('note', $f->values) && $f->values['note'] === null);
$g = Form::check(['price' => 'abc', 'qty' => '1.23456', 'n' => ['x'], 'r' => ''], ['price' => 'money', 'qty' => 'qty', 'n' => 'int', 'r' => 'required']);
check('junk amount refused (not silently zero)', isset($g->errors['price']));
$h = Form::check(['a' => '12345678901234567890', 'n' => '123456789012345678901'], ['a' => 'money', 'n' => 'int']);
check('a 20-digit amount or number is refused, not a crash', isset($h->errors['a']) && isset($h->errors['n']));
check('more than 4 decimals refused', isset($g->errors['qty']));
check('an array where text is expected refused', isset($g->errors['n']));
check('required empty refused', isset($g->errors['r']) && !$g->ok());
check('unknown rule throws', threw(fn() => Form::check(['a' => '1'], ['a' => 'shiny'])));
check('safeReturn keeps local paths', Session::safeReturn('/customers/7?x=1') === '/customers/7?x=1');
foreach (['//evil.com', 'https://evil.com', "/a\r\nSet-Cookie:x", '/a\\b', 'relative'] as $bad) {
    if (Session::safeReturn($bad) !== null) check('safeReturn refuses ' . json_encode($bad), false);
}
check('safeReturn refuses off-site and header tricks', true);
check('safeReturn refuses a tab that browsers would strip into //', Session::safeReturn("/\t/evil.com") === null && Session::safeReturn("/\x00x") === null);

echo "\n=== K5: views and responses ===\n";
$dir = sys_get_temp_dir() . '/bizlq_view_' . getmypid();
@mkdir($dir);
file_put_contents("$dir/layout.php", '<main><?= $v->section("title") ?>|<?= $v->section("content") ?></main>');
file_put_contents("$dir/page.php", '<?php $v->layout("layout"); $v->start("title"); ?>T:<?= $v->e($name) ?><?php $v->stop(); ?>Hi <?= $v->e($name) ?>');
file_put_contents("$dir/boom.php", '<?php throw new RuntimeException("x");');
file_put_contents("$dir/outer.php", '<html><?= $v->section("content") ?></html>');
file_put_contents("$dir/inner.php", '<?php $v->layout("outer"); ?><nav>N</nav><?= $v->section("content") ?>');
file_put_contents("$dir/leaf.php", '<?php $v->layout("inner"); ?>PAGE');
file_put_contents("$dir/unclosed.php", '<?php $v->start("x"); ?>half');
$view = new View([$dir]);
check('layout with sections and escaping', $view->render('page', ['name' => '<b>Ada</b>']) === '<main>T:&lt;b&gt;Ada&lt;/b&gt;|Hi &lt;b&gt;Ada&lt;/b&gt;</main>');
$lvl = ob_get_level();
check('a failing template throws and leaves no open buffer', threw(fn() => $view->render('boom')) && ob_get_level() === $lvl);
check('template name with .. refused', threw(fn() => $view->render('../etc/passwd')));
check('nested layouts keep the inner layout', $view->render('leaf') === '<html><nav>N</nav>PAGE</html>', $view->render('leaf'));
$lvl = ob_get_level();
check('start() without stop() is an error and leaks no buffer', threw(fn() => $view->render('unclosed'), LogicException::class) && ob_get_level() === $lvl);
array_map('unlink', glob("$dir/*.php")); @rmdir($dir);
$post = new Request('POST', '/logout', '/logout', [], [], [], '', [], [], '127.0.0.1', false, 'ims.local');
$off = Response::redirect('https://crm.example/login.php?signed_out=1', 303)->forPostOrigin($post);
check('POST redirect to another origin becomes a 200 refresh page', $off->status === 200 && str_contains($off->body, 'http-equiv="refresh"') && !isset($off->headers['Location']));
check('POST redirect on the same origin is untouched', Response::redirect('/sales', 303)->forPostOrigin($post)->status === 303);
check('POST redirect to the same host on another port is treated as another origin', Response::redirect('http://ims.local:8080/x', 303)->forPostOrigin($post)->status === 200);
check('POST redirect from https down to http is treated as another origin', Response::redirect('http://ims.local/x', 303)->forPostOrigin(new Request('POST', '/', '/', [], [], [], '', [], [], '', true, 'ims.local'))->status === 200);
check('POST redirect to the same full origin is untouched', Response::redirect('http://IMS.local:80/sales', 303)->forPostOrigin($post)->status === 303);
check('GET redirect off-origin is untouched', Response::redirect('https://crm.example/')->forPostOrigin(new Request('GET', '/', '/', [], [], [], '', [], [], '', false, 'ims.local'))->status === 302);
$csv = Response::csv('sales 2026.csv', ['name', 'total'], (function () { yield ['=bad', 100]; })());
check('CSV streams with BOM, safe cells, no-store, safe filename', Testing::body($csv) === "\xEF\xBB\xBFname,total\r\n'=bad,100\r\n" && $csv->headers['Cache-Control'] === 'no-store' && str_contains($csv->headers['Content-Disposition'], 'sales_2026.csv'));

if (function_exists('imagecreatetruecolor')) {
    $img = imagecreatetruecolor(1, 1); ob_start(); imagepng($img); $png = (string)ob_get_clean();
    $png = substr($png, 0, 16) . pack('NN', 12000, 12000) . substr($png, 24);   // claims 12000 x 12000
    $tmp = tempnam(sys_get_temp_dir(), 'up'); file_put_contents($tmp, $png);
    [$name, $why] = \Bizlq\Core\Kernel\Upload::image(['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'size' => strlen($png)], sys_get_temp_dir() . '/up_' . getmypid());
    check('a tiny file claiming a giant canvas is refused before decoding', $name === null && str_contains($why, 'megapixels'), $why);
    @unlink($tmp);
}

echo "\n=== K6: kernel pipeline (fake app) ===\n";
class FakeApp extends App
{
    public array $users = [1 => ['id' => 1, 'abilities' => ['sales.record'], 'access' => 'active'], 2 => ['id' => 2, 'abilities' => ['sales.record'], 'access' => 'read_only'],
                          3 => ['id' => 3, 'abilities' => [], 'access' => 'expired'], 4 => ['id' => 4, 'abilities' => [], 'access' => 'active', 'needs2fa' => true]];
    public array $denied = [];
    public ?Response $revalidate = null;
    public array $logs = [];
    public bool $signedOk = false;
    public function sessionName(): string { return 'TESTSESS'; }
    public function loginUrl(): string { return '/login'; }
    public function routes(Router $r): void
    {
        $r->get('/login', fn(Request $q, Context $c) => Response::html('login form'), 'public')->name('login');
        $r->get('/home', fn(Request $q, Context $c) => Response::html('home ' . $c->userId), 'user');
        $r->get('/security', fn(Request $q, Context $c) => Response::html('sec'), 'user')->flag('skip2fa');
        $r->get('/sales', fn(Request $q, Context $c) => Response::html('sales list'))->ability('sales.record');
        $r->post('/sales', fn(Request $q, Context $c) => Response::redirect('/sales/9', 303)->withFlash('success', 'Saved'))->ability('sales.record')->flag('idempotent');
        $r->post('/void', fn(Request $q, Context $c) => Response::html('voided'))->ability('sales.void');
        $r->get('/reports', fn(Request $q, Context $c) => Response::html('r'))->ability('sales.record')->feature('analytics');
        $r->get('/svc', function (Request $q, Context $c) { $c->authorize('billing.manage'); return Response::html('x'); })->ability('sales.record');
        $r->get('/bad', fn(Request $q, Context $c) => 'not a response', 'user');
        $r->get('/crash', function () { throw new RuntimeException('boom'); }, 'user');
        $r->post('/billing/pay', fn(Request $q, Context $c) => Response::html('paying'))->ability('sales.record')->flag('readOnlyAllowed');
        $r->post('/api/ack', fn(Request $q, Context $c) => Response::json(['ok' => true]), 'signed');
        $r->alias('GET', '/sales.php', 'login');
    }
    public function identify(Request $req, Session $s): ?array { $id = $s->get('user_id'); return $id ? ($this->users[$id] ?? null) : null; }
    public function context(Request $req, ?array $user, Clock $clock, string $nonce, string $rid): Context
    {
        return new Context($user ? 7 : null, $user['id'] ?? null, new Abilities($user['abilities'] ?? []), Settings::empty(), $clock, $user['access'] ?? 'active', [], $user ?? [], ['analytics' => false], $rid, $nonce);
    }
    public function revalidate(Request $req, Session $s, array $user): ?Response { return $this->revalidate; }
    public function gate(Request $req, Context $ctx, Route $route): ?Response
    {
        return !empty($ctx->user['needs2fa']) && !$route->has('skip2fa') ? Response::redirect('/security') : null;
    }
    public function signed(Request $req, Route $route): ?Response { return $this->signedOk ? null : Response::json(['error' => 'bad_signature'], 401); }
    public function denied(Context $ctx, Request $req, Forbidden $e): void { $this->denied[] = $e->ability; }
    public function log(Request $req, Response $res, float $s, array $db): void { $this->logs[] = [$req->path, $res->status]; }
}
$GLOBALS['reqCount'] = 0;
function kreq(Kernel $k, string $m, string $p, array $post = [], array $q = [], array $h = []): Response { $GLOBALS['reqCount']++; return Testing::request($k, $m, $p, $post, $q, $h); }
$app = new FakeApp();
$k = new Kernel($app, new FixedClock());
$_SESSION = [];
$res = kreq($k, 'GET', '/home');
check('signed-out user goes to login, path remembered', $res->status === 302 && $res->headers['Location'] === '/login' && ($_SESSION['return_to'] ?? '') === '/home');
check('public page served', kreq($k, 'GET', '/login')->body === 'login form');
check('security headers and CSP with nonce on every page', ($r1 = kreq($k, 'GET', '/login'))->headers['X-Frame-Options'] === 'DENY' && preg_match("/script-src 'self' 'nonce-[A-Za-z0-9_-]{22}'/", $r1->headers['Content-Security-Policy']) === 1);
$_SESSION = ['user_id' => 1, 'csrf_token' => str_repeat('a', 64)];
check('user route served to a signed-in user', kreq($k, 'GET', '/home')->body === 'home 1');
check('ability route allowed', kreq($k, 'GET', '/sales')->body === 'sales list');
$app->denied = [];
$res = kreq($k, 'POST', '/void', ['csrf_token' => str_repeat('a', 64)]);
check('missing ability gives a real 403 and is audited', $res->status === 403 && $app->denied === ['sales.void']);
check('a service-level authorize also gives 403', kreq($k, 'GET', '/svc')->status === 403 && end($app->denied) === 'billing.manage');
check('POST without CSRF token refused', kreq($k, 'POST', '/sales', [])->status === 403);
check('POST with wrong token refused', kreq($k, 'POST', '/sales', ['csrf_token' => 'x'])->status === 403);
check('CSRF token as an array refused cleanly', kreq($k, 'POST', '/sales', ['csrf_token' => ['a']])->status === 403);
check('CSRF via header accepted (no idempotency store wired)', kreq($k, 'POST', '/sales', [], [], ['X-CSRF-Token' => str_repeat('a', 64)])->status === 303);
check('flash moved into the session on redirect', ($_SESSION['flash']['msg'] ?? '') === 'Saved');
check('feature off gives 404', kreq($k, 'GET', '/reports')->status === 404);
check('handler not returning a Response gives 500', kreq($k, 'GET', '/bad')->status === 500);
check('a crash gives 500, not a white page', kreq($k, 'GET', '/crash')->status === 500);
check('a route without an ability is refused when the kernel starts', threw(function () {
    $bad = new class extends FakeApp { public function routes(Router $r): void { $r->get('/x', fn() => Response::html('x')); } };
    new Kernel($bad, new FixedClock());
}, LogicException::class));
check('a 405 lists the allowed methods', ($m405 = kreq($k, 'PUT', '/sales'))->status === 405 && ($m405->headers['Allow'] ?? '') === 'GET, POST');
check('unknown path 404, wrong method 405', kreq($k, 'GET', '/zzz')->status === 404 && kreq($k, 'PUT', '/sales')->status === 405);
check('legacy alias answers 308', ($a = kreq($k, 'GET', '/sales.php'))->status === 308 && $a->headers['Location'] === '/login');
$_SESSION = ['user_id' => 2, 'csrf_token' => str_repeat('a', 64)];
check('read-only business: viewing allowed', kreq($k, 'GET', '/sales')->status === 200);
check('read-only business: changes refused', kreq($k, 'POST', '/sales', ['csrf_token' => str_repeat('a', 64)])->status === 403);
check('read-only business: flagged route allowed', kreq($k, 'POST', '/billing/pay', ['csrf_token' => str_repeat('a', 64)])->body === 'paying');
$_SESSION = ['user_id' => 3];
check('expired business gets 402', kreq($k, 'GET', '/sales')->status === 402);
$_SESSION = ['user_id' => 4];
check('2FA enrolment gate redirects', kreq($k, 'GET', '/home')->headers['Location'] === '/security');
check('skip2fa route reachable during enrolment', kreq($k, 'GET', '/security')->body === 'sec');
$_SESSION = ['user_id' => 1, 'keep' => 'x'];
$app->revalidate = Response::redirect('/login?error=inactive');
$res = kreq($k, 'GET', '/home');
check('revalidate can end the session', $res->headers['Location'] === '/login?error=inactive' && !isset($_SESSION['keep']));
$app->revalidate = null;
$_SESSION = [];
check('signed route refused without signature, no session started', kreq($k, 'POST', '/api/ack')->status === 401 && $_SESSION === []);
$app->signedOk = true;
check('signed route served with signature, no CSRF needed', kreq($k, 'POST', '/api/ack')->body === '{"ok":true}');
$_SESSION = ['user_id' => 1, 'last_activity' => (new FixedClock())->now()->getTimestamp() - 7200];
check('idle session expired goes to login', kreq($k, 'GET', '/home')->status === 302);
check('every request was logged', count($app->logs) === $GLOBALS['reqCount'], count($app->logs) . ' logged of ' . $GLOBALS['reqCount']);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
