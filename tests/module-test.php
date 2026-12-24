<?php

/**
 * Standalone checks: php tests/module-test.php. Needs no HostBill and no Composer, and is
 * not copied into the release ZIP. Exit code 0 = passed.
 *
 * HostingModule below has only what HostBill documents (see the top of the module). PanelDNS
 * is played by class World, behind the module's own HTTP client; hb_accounts is a table in
 * memory. So nothing here proves that a real HostBill calls the module.
 */

error_reporting(E_ALL);
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
$logFile = tempnam(sys_get_temp_dir(), 'pdnslog');
ini_set('error_log', $logFile);
session_id('paneldnstest' . getmypid());
session_save_path(sys_get_temp_dir());
session_start();

/** A warning or notice in the module is a failure. */
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if (error_reporting() & $no) {
        check('no PHP warning (' . $msg . ', ' . basename($file) . ':' . $line . ')', false);
    }
    return true;
});

class HostingModule
{
    protected $details = [];
    protected $options = [];
    protected $client_data = [];
    protected $account_details = [];
    protected $account_config = [];
    protected $db = null;
    public array $errors = [];
    public array $infos = [];

    public function addError($m) { $this->errors[] = $m; }
    public function addInfo($m) { $this->infos[] = $m; }
}

require __DIR__ . '/../modules/servers/paneldns/class.paneldns.php';

$failed = 0;
function check(string $what, bool $ok): void
{
    global $failed;
    $failed += $ok ? 0 : 1;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
}

/** Answers createSubClient() from a queue and records each payload. */
class FakeApi extends PanelDnsApiHb
{
    public array $sent = [];

    public function __construct(public array $answers)
    {
        parent::__construct('https://dns.example.com', '1|pdns_test', self::MODE_RESELLER);
    }

    public function createSubClient(array $data): array
    {
        $this->sent[] = $data;

        return array_shift($this->answers) ?? throw new LogicException('one create too many');
    }

    // No network: the licence is active, and every other call is an unreachable server.
    public function get(string $path, array $query = []): array
    {
        if ($path === '/api/v1/licence-status') {
            return self::shapeResponse(200, json_encode(['ok' => true, 'data' => [
                'sub_status' => 'active', 'modules_unlocked' => ['whmcs-reseller'],
            ]]));
        }

        return self::shapeResponse(0, '');
    }
}

function refused(array $errors): array
{
    return PanelDnsApiHb::shapeResponse(422, json_encode(['message' => 'invalid', 'errors' => $errors]));
}

/** @return array{0: bool, 1: FakeApi, 2: paneldns} */
function create(string $password, array $answers): array
{
    $module = new paneldns();
    $api    = new FakeApi($answers);
    $set    = static function (string $name, $value) use ($module): void {
        $p = new ReflectionProperty($module, $name);
        $p->setValue($module, $value);
    };
    $set('api', $api);
    $set('client_data', ['email' => 'client@example.com', 'firstname' => 'A', 'lastname' => 'B']);
    $set('account_details', ['id' => 7, 'password' => $password]);
    $set('options', []);
    $set('details', ['option1' => ['value' => '']]);

    return [$module->Create(), $api, $module];
}

$ok     = PanelDnsApiHb::shapeResponse(201, json_encode(['ok' => true, 'data' => ['id' => 42]]));
$leaked = refused(['password' => ['The given password has appeared in a data leak.']]);

$pick = new ReflectionMethod('paneldns', 'subClientPassword');
$kept = static fn (string $p): bool => $pick->invoke(null, $p) === [$p, false];

check('14 characters are replaced', !$kept(str_repeat('a', 14)));
check('15 characters are kept', $kept(str_repeat('a', 15)));
check('72 bytes are kept', $kept(str_repeat('a', 72)));
check('73 bytes are replaced', !$kept(str_repeat('a', 73)));
check('40 two-byte characters (80 bytes) are replaced', !$kept(str_repeat("\u{e9}", 40)));
[$random, $told] = $pick->invoke(null, 'short');
check('the replacement fits the rule and the admin is told', $told && preg_match('/^[0-9a-f]{32}$/', $random) === 1);
check('an empty password is replaced without a message', $pick->invoke(null, '')[1] === false);

[$result, $api, $module] = create('a-good-long-password', [$ok]);
check('a usable password is sent once', $result && array_column($api->sent, 'password') === ['a-good-long-password']);
check('and the admin gets no password message', !str_contains(implode(' ', $module->infos), 'random password'));

[$result, $api, $module] = create('password-in-a-leak', [$leaked, $ok]);
check('a leaked password is retried once with a random one', $result && count($api->sent) === 2
    && $api->sent[0]['password'] === 'password-in-a-leak'
    && preg_match('/^[0-9a-f]{32}$/', $api->sent[1]['password']) === 1);
check('the retry changes only the password', array_diff_key($api->sent[0], ['password' => 1]) === array_diff_key($api->sent[1], ['password' => 1]));
check('and the admin is told', str_contains(implode(' ', $module->infos), 'random password'));

[$result, $api] = create('password-in-a-leak', [$leaked, $leaked]);
check('a second refusal fails, with no third try', $result === false && count($api->sent) === 2);

[$result, $api] = create('password-in-a-leak', [refused(['password' => ['leak'], 'name' => ['too long']])]);
check('no retry when another field is refused too', $result === false && count($api->sent) === 1);

[$result, $api, $module] = create('a-good-long-password', [refused(['email' => ['The email has already been taken.']])]);
check('an email conflict is never retried', $result === false && count($api->sent) === 1
    && str_contains(implode(' ', $module->errors), 'already uses'));

$version = (new ReflectionClass('paneldns'))->getDefaultProperties()['version'];
check('the User-Agent carries the module version', PanelDnsApiHb::userAgent() === 'paneldns-hostbill/' . $version);
check('PanelDNS recognises the User-Agent', preg_match('#^paneldns-hostbill/#i', PanelDnsApiHb::userAgent()) === 1);
preg_match('/^## v(\S+)/m', (string) file_get_contents(__DIR__ . '/../CHANGELOG.md'), $top);
check('the top CHANGELOG entry is the module version', ($top[1] ?? '') === $version);

// ── The stand-ins for the rest ───────────────────────────────────────────────

/** A small PanelDNS: answers as the Reseller API does, and keeps every call. */
final class World
{
    public array $calls = [];
    /** "METHOD /path" => [status, body (array or string), retry-after] or a closure. */
    public array $set = [];
    public array $subs = [42 => ['id' => 42, 'name' => 'A B', 'email' => 'client@example.com', 'status' => 'active', 'zone_limit' => 5, 'max_records' => 100]];
    public array $zones = [
        1 => ['id' => 1, 'name' => 'mine.example', 'status' => 'active', 'kind' => 'primary', 'provider_id' => 3, 'sub_client_id' => 42, 'nameservers' => ['ns1.zone.example', 'ns2.zone.example']],
        9 => ['id' => 9, 'name' => 'theirs.example', 'status' => 'active', 'kind' => 'primary', 'provider_id' => 3, 'sub_client_id' => 77, 'nameservers' => []],
    ];
    public array $records = [
        1 => [
            11 => ['id' => 11, 'name' => 'www', 'type' => 'A', 'content' => '203.0.113.10', 'ttl' => 3600, 'priority' => null],
            12 => ['id' => 12, 'name' => '@', 'type' => 'MX', 'content' => 'mail.mine.example', 'ttl' => 3600, 'priority' => 10],
            13 => ['id' => 13, 'name' => '@', 'type' => 'NS', 'content' => 'ns1.zone.example', 'ttl' => 3600, 'priority' => null, 'is_protected' => true],
            14 => ['id' => 14, 'name' => 'geo', 'type' => 'A', 'content' => '203.0.113.11', 'ttl' => 3600, 'priority' => null, 'read_only' => true, 'read_only_reason' => 'geo'],
            15 => ['id' => 15, 'name' => 'shop', 'type' => 'ALIAS', 'content' => 'shop.example.com', 'ttl' => 3600, 'priority' => null],
        ],
        9 => [91 => ['id' => 91, 'name' => 'www', 'type' => 'A', 'content' => '203.0.113.99', 'ttl' => 3600, 'priority' => null]],
    ];
    public array $dnssec = ['enabled' => false, 'algorithm' => null, 'ds_records' => [], 'disable_pending' => false];
    public array $token = ['name' => 'HostBill', 'scopes' => ['sub_clients:read', 'sub_clients:write', 'zones:read', 'zones:write', 'records:read', 'records:write'],
        'restricted' => false, 'days_left' => 200, 'default_dns_server' => ['id' => 3, 'name' => 'Main']];
    private int $next = 500;

    /** @return array{0:int, 1:array|string, 2?:?string} */
    public function answer(string $method, string $url, ?array $body): array
    {
        $path  = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->calls[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body];
        $key = $method . ' ' . $path;
        if (isset($this->set[$key])) {
            return is_callable($this->set[$key]) ? ($this->set[$key])($body, $query) : $this->set[$key];
        }
        $ok   = static fn ($data, int $status = 200, array $more = []): array => [$status, ['ok' => true, 'data' => $data] + $more];
        $lost = [404, ['ok' => false, 'error' => 'Not found.']];
        $page = static fn (array $rows): array => $ok(array_values($rows), 200, ['meta' => ['page' => (int) ($query['page'] ?? 1), 'per_page' => 500, 'total' => count($rows)]]);

        if ($key === 'GET /api/v1/licence-status') return $ok(['sub_status' => 'active', 'modules_unlocked' => ['whmcs-reseller']]);
        if ($key === 'GET /api/v1/token') return $ok($this->token);
        if ($key === 'GET /api/v1/org/nameservers') return $ok(['effective' => ['ns1.org.example', 'ns2.org.example']]);
        if ($key === 'GET /api/v1/sub-clients') return $page($this->subs);
        if ($key === 'POST /api/v1/sub-clients') {
            $id = $this->next++;
            return $ok($this->subs[$id] = ['id' => $id] + $body, 201);
        }
        if (preg_match('#^/api/v1/sub-clients/(\d+)(/summary|/sso-token)?$#', $path, $m) === 1) {
            $id = (int) $m[1];
            if (!isset($this->subs[$id])) return $lost;
            if (($m[2] ?? '') === '/sso-token') return $ok(['login_url' => 'https://dns.reseller.example/sso/abc?x=1&y=2']);
            if (($m[2] ?? '') === '/summary') {
                $mine = array_filter($this->zones, static fn ($z) => $z['sub_client_id'] === $id);
                return $ok(['sub_client' => $this->subs[$id], 'limits' => ['zones' => 5, 'records' => 100],
                    'usage' => ['zones' => count($mine), 'records' => 240]]);
            }
            if ($method === 'PATCH') return $ok($this->subs[$id] = $body + $this->subs[$id]);
            if ($method === 'DELETE') { unset($this->subs[$id]); return $ok(null); }
        }
        if ($key === 'GET /api/v1/zones') {
            return $page(array_filter($this->zones, static fn ($z) => $z['sub_client_id'] === (int) ($query['sub_client_id'] ?? 0)
                && (!isset($query['name']) || $z['name'] === $query['name'])));
        }
        if ($key === 'POST /api/v1/zones') {
            $id = $this->next++;
            return $ok($this->zones[$id] = ['id' => $id, 'status' => 'active', 'kind' => 'primary', 'provider_id' => 3, 'nameservers' => []] + $body, 201);
        }
        if (preg_match('#^/api/v1/zones/(\d+)(?:/(records|dnssec|export|import))?(?:/(\d+))?$#', $path, $m) === 1) {
            $id = (int) $m[1];
            if (!isset($this->zones[$id])) return $lost;
            $part = $m[2] ?? '';
            $rid  = (int) ($m[3] ?? 0);
            if ($part === '' && $method === 'GET') return $ok($this->zones[$id]);
            if ($part === '' && $method === 'DELETE') { unset($this->zones[$id]); return $ok(null); }
            if ($part === 'export') return [200, "; Generated by PanelDNS on 2026-12-24\n\$ORIGIN mine.example.\nwww 3600 IN A 203.0.113.10\n"];
            if ($part === 'import') return $ok(null);
            if ($part === 'dnssec') {
                if ($method === 'POST') $this->dnssec = ['enabled' => true, 'disable_pending' => !$body['enable'], 'ds_records' => ['12345 13 2 ABCDEF']] + $this->dnssec;
                return $ok($this->dnssec);
            }
            if ($part === 'records' && $rid === 0 && $method === 'GET') return $page($this->records[$id] ?? []);
            if ($part === 'records' && $rid === 0) {
                $rid = $this->next++;
                return $ok($this->records[$id][$rid] = ['id' => $rid] + $body, 201);
            }
            if ($part === 'records') {
                if (!isset($this->records[$id][$rid])) return $lost;
                if ($method === 'PATCH') $this->records[$id][$rid] = $body + $this->records[$id][$rid];
                if ($method === 'DELETE') { unset($this->records[$id][$rid]); return $ok(null); }
                return $ok($this->records[$id][$rid]);
            }
        }
        return $lost;
    }

    /** The calls that change something, as "METHOD /path". */
    public function changes(): array
    {
        $out = [];
        foreach ($this->calls as $c) {
            if ($c['method'] !== 'GET' && !str_ends_with($c['path'], '/sso-token')) $out[] = $c['method'] . ' ' . $c['path'];
        }
        return $out;
    }

    public function body(string $method, string $path): ?array
    {
        foreach (array_reverse($this->calls) as $c) {
            if ($c['method'] === $method && $c['path'] === $path) return $c['body'];
        }
        return null;
    }
}

/** The module's own client, with the network replaced by World. */
class WorldApi extends PanelDnsApiHb
{
    public static ?World $world = null;
    public static array $dns = ['93.184.216.34'];
    public static array $pins = [];

    protected function transport(string $method, string $url, ?array $body, string $pin): array
    {
        self::$pins[] = $pin;
        [$status, $answer, $retry] = self::$world->answer($method, $url, $body) + [2 => null];
        return ['status' => $status, 'body' => is_string($answer) ? $answer : (string) json_encode($answer),
            'curl_error' => $status === 0 ? 'Failed to connect to secret-host.internal' : '', 'retry_after' => $retry];
    }

    protected function resolveHost(string $host): array { return self::$dns; }
}

/** The module, with the parts that need a real HostBill filled in as each test wants. */
class TestModule extends paneldns
{
    public ?array $domains = null;      // clientDomainRows()
    public array $contexts = [];        // serviceContext() by service ID
    public bool $canSave = false;       // saveServiceFields()
    public array $saved = [];
    public array $mails = [];
    public bool $mailWorks = true;
    public array $files = [];
    public ?PDO $pdo = null;
    public bool $built = false;         // use the built-in versions of the HostBill parts

    protected function makeApi(string $baseUrl, string $token): PanelDnsApiHb { return new WorldApi($baseUrl, $token, PanelDnsApiHb::MODE_RESELLER); }
    protected function clientDomainRows(int $clientId): ?array { return $this->built ? parent::clientDomainRows($clientId) : $this->domains; }
    protected function serviceContext(array $row): ?array { return $this->built ? parent::serviceContext($row) : ($this->contexts[$row['id']] ?? null); }
    protected function saveServiceFields(int $serviceId, array $changes): bool
    {
        if ($this->built || !$this->canSave) return $this->built ? parent::saveServiceFields($serviceId, $changes) : false;
        $this->saved[$serviceId] = $changes;
        return true;
    }
    protected function sendMail(string $to, string $subject, string $text): bool { $this->mails[] = [$to, $subject, $text]; return $this->mailWorks; }
    protected function sendFile(string $name, string $text): string { $this->files[] = [$name, $text]; return 'FILE'; }

    public function put(string $property, $value): void { $this->$property = $value; }
    public function field(string $key): string { return (string) ($this->details[$key]['value'] ?? ''); }
    public function said(): string { return implode("\n", array_merge($this->errors, $this->infos)); }
    public function forget(): void { $this->errors = $this->infos = []; }
}

/** One hb_accounts row. */
function row(int $id, array $fields = [], array $more = []): array
{
    return $more + ['id' => $id, 'client_id' => 5, 'server_id' => 3, 'status' => 'Active', 'domain' => '', 'date_terminated' => '0000-00-00',
        'extra_details' => json_encode($fields + ['option1' => 'user', 'option2' => 'pass', 'option3' => 'x.example', 'option4' => '0', 'option5' => '', 'option6' => '', 'option7' => '0'])];
}

/**
 * A connected module for service 7 of client 5 on server 3, whose account is sub-client 42.
 *
 * @param array $o options, fields, account, client, config, rows
 * @return array{0: TestModule, 1: World}
 */
function service(array $o = []): array
{
    static $n = 0;
    $m = new TestModule();
    WorldApi::$world = $w = new World();
    WorldApi::$dns   = ['93.184.216.34'];
    PanelDnsApiHb::resetRateLimit();
    $class = new ReflectionClass('paneldns');
    foreach (['summaryCache', 'nsCache'] as $cache) $class->setStaticPropertyValue($cache, []);
    $_SESSION = [];

    $defaults = $class->getDefaultProperties();
    $options  = $defaults['options'];
    foreach ($o['options'] ?? [] as $k => $v) $options[$k]['value'] = $v;
    $details = $defaults['details'];
    foreach (($o['fields'] ?? []) + ['option5' => '42'] as $k => $v) $details[$k]['value'] = $v;
    $m->put('options', $options);
    $m->put('details', $details);
    $m->put('account_details', ($o['account'] ?? []) + ['id' => 7, 'client_id' => 5, 'server_id' => 3, 'status' => 'Active', 'password' => 'a-good-long-password', 'domain' => '']);
    $m->put('client_data', ($o['client'] ?? []) + ['id' => 5, 'email' => 'client@example.com', 'firstname' => 'Ann', 'lastname' => 'Bell']);
    $m->put('account_config', $o['config'] ?? []);

    if (array_key_exists('rows', $o)) {
        $m->pdo = new PDO('sqlite::memory:');
        $m->pdo->exec('CREATE TABLE hb_accounts (id INTEGER, client_id INTEGER, server_id INTEGER, status TEXT, domain TEXT, date_terminated TEXT, extra_details TEXT)');
        foreach ($o['rows'] as $r) {
            $m->pdo->prepare('INSERT INTO hb_accounts VALUES (?,?,?,?,?,?,?)')->execute([$r['id'], $r['client_id'], $r['server_id'], $r['status'], $r['domain'], $r['date_terminated'], $r['extra_details']]);
        }
        $m->put('db', $m->pdo);
    }
    // A new token each time: caches and rate limits are kept per server and token.
    $m->connect(['hostname' => 'https://dns.example.com', 'hash' => (++$n) . '|pdns_secret' . $n]);
    return [$m, $w];
}

/** The page after a customer request with a valid form token. */
function submit(TestModule $m, array $post, array $get = []): string
{
    $page = $m->customerPage(['pdns' => 'zones'], [], '/clientarea?service=7');
    $_SESSION['paneldns_csrf_7'] ??= 'none';
    return $m->customerPage($get, $post + ['csrf' => $_SESSION['paneldns_csrf_7']], '/clientarea?service=7');
}

function has(string $text, string ...$parts): bool
{
    foreach ($parts as $part) {
        if (!str_contains($text, $part)) return false;
    }
    return true;
}

// ── Connection and setup check ───────────────────────────────────────────────

/** Test Connection's answer with these settings. */
function connection($connect, array $dns = ['93.184.216.34'], ?callable $prepare = null): array
{
    [$m, $w] = service();
    if ($prepare) $prepare($w);
    WorldApi::$dns = $dns;
    $m->connect($connect);
    return [$m->testConnection(), $m->said(), $w];
}
$good = ['hostname' => 'dns.example.com', 'hash' => '1|pdns_secretconn'];

check('hostname without https:// connects over HTTPS', connection($good)[0]);
check('the address can also arrive as host', connection(['host' => 'https://dns.example.com', 'hash' => '1|pdns_secretconn'])[0]);
check('the token can also arrive as password', connection(['hostname' => 'dns.example.com', 'password' => '1|pdns_secretconn'])[0]);
check('connect() accepts something that is not an array', connection(null)[0] === false);
foreach ([
    'no address'          => [['hash' => '1|x'], [], 'No server address'],
    'no token'            => [['hostname' => 'dns.example.com'], [], 'No API token'],
    'http:// address'     => [['hostname' => 'http://dns.example.com'] + $good, ['93.184.216.34'], 'https://'],
    'a user name in it'   => [['hostname' => 'https://a:b@dns.example.com'] + $good, ['93.184.216.34'], 'https://'],
    'unknown host'        => [$good, [], 'could not be found'],
    'private address'     => [$good, ['10.0.0.5'], 'private network'],
    'one private address' => [$good, ['93.184.216.34', '127.0.0.1'], 'private network'],
    'carrier address'     => [$good, ['100.64.1.1'], 'private network'],
    'a private IP'        => [['hostname' => 'https://192.168.1.1'] + $good, [], 'private network'],
    'an IPv6 address'     => [['hostname' => 'https://[::1]'] + $good, [], 'https://'],
] as $what => [$connect, $dns, $text]) {
    [$ok2, $said, $w] = connection($connect, $dns);
    check("Test Connection names the problem and sends nothing: {$what}", !$ok2 && has($said, $text) && $w->calls === []);
}
foreach ([401 => 'expired', 403 => 'IP addresses', 429 => 'busy', 503 => 'problem right now', 302 => 'not like PanelDNS', 0 => 'No answer'] as $status => $text) {
    [$ok2, $said] = connection($good, ['93.184.216.34'], static fn (World $w) => $w->set['GET /api/v1/token'] = [$status, ['ok' => false, 'error' => 'no']]);
    check("Test Connection explains HTTP {$status}", !$ok2 && has($said, $text));
}
check('a token that sees selected domains only is a problem', has(connection($good, prepare: static fn (World $w) => $w->token['restricted'] = true)[1], 'limited to selected domains'));
[$ok2, $said] = connection($good, prepare: static fn (World $w) => $w->token['scopes'] = ['sub_clients:read', 'zones:read']);
check('a missing needed scope is a problem, by name', !$ok2 && has($said, 'sub_clients:write') && !has($said, 'without: sub_clients:read'));
[$ok2, $said] = connection($good, prepare: static function (World $w): void { $w->token['days_left'] = 9; $w->token['default_dns_server'] = null; $w->token['scopes'] = ['sub_clients:read', 'sub_clients:write', 'zones:read', 'zones:write', 'records:read']; });
check('expiry, no default DNS server and an optional scope are notes', $ok2 && has($said, 'expires in 9 days', 'no default DNS server', 'records:write'));
[$ok2, $said] = connection($good, prepare: static function (World $w): void { $w->set['GET /api/v1/token'] = [404, ['ok' => false]]; $w->set['GET /api/v1/summary'] = [200, ['ok' => true, 'data' => []]]; });
check('an older PanelDNS still connects, and says what was not checked', $ok2 && has($said, 'not checked'));

[$m, $w] = service();
WorldApi::$pins = [];
$m->resyncStatus();
check('requests go to the address that was checked', WorldApi::$pins === ['dns.example.com:443:93.184.216.34']);
WorldApi::$dns = ['127.0.0.1'];
$w->calls = [];
check('an address that turns private later is refused before sending', $m->resyncStatus() === false && $w->calls === []);

$w2 = service()[1];
$w2->set['GET /api/v1/token'] = [429, ['message' => 'Too Many Attempts.'], '30'];
$api = new WorldApi('https://dns.example.com', '9|pdns_ratelimit', 'reseller');
$first = $api->tokenInfo();
$api->tokenInfo();
check('after a 429 nothing is sent until the wait is over', $first['retry_after'] === 30 && has($first['error'], '30 seconds') && count($w2->calls) === 1);
check('error text comes from error, message or the fields', PanelDnsApiHb::shapeResponse(422, '{"message":"m","errors":{"a":["First."],"b":["Second."]}}')['error'] === 'First. Second.'
    && PanelDnsApiHb::shapeResponse(403, '{"message":"Suspended."}')['error'] === 'Suspended.' && PanelDnsApiHb::shapeResponse(409, '{"error":"Taken."}')['error'] === 'Taken.');

$logged = [];
WorldApi::$world = new World();
$api = new WorldApi('https://dns.example.com', '8|pdns_topsecret', 'reseller', static function (...$a) use (&$logged): void { $logged[] = json_encode($a); });
$api->post('/api/v1/sub-clients', ['name' => 'uses 8|pdns_topsecret', 'password' => 'hunter2hunter2', 'nested' => ['api_token' => 'abc123']]);
$api->mintSubClientSsoToken(42);
WorldApi::$world->set['GET /api/v1/token'] = [401, ['error' => 'bad token pdns_topsecret']];
$api->tokenInfo();
check('the logger never gets the token, a password or a login link', count($logged) === 3
    && preg_match('/pdns_topsecret|hunter2|abc123|sso\/abc/', implode('', $logged)) === 0);

$transport = (string) file_get_contents(__DIR__ . '/../shared/PanelDnsApi.php');
check('the certificate is always checked, and only HTTPS is spoken', has($transport, 'CURLOPT_SSL_VERIFYPEER => 1', 'CURLOPT_SSL_VERIFYHOST => 2', 'CURLPROTO_HTTPS') && !has($transport, 'tlsVerify'));

// ── Create, suspend, terminate ───────────────────────────────────────────────

[$m, $w] = service(['options' => ['option11' => '0'], 'fields' => ['option6' => '2026-01-01'], 'account' => ['status' => 'Terminated']]);
$w->subs[42]['status'] = 'suspended';
check('Create on an account that exists wakes it up with the current limits and clears the deletion date',
    $m->Create() && $w->body('PATCH', '/api/v1/sub-clients/42') === ['status' => 'active', 'zone_limit' => 5, 'max_records' => 100] && $m->field('option6') === '');

[$m, $w] = service(['fields' => ['option5' => '99']]);
check('Create on a deleted account sets up a new one', $m->Create() && $m->field('option5') === '500' && has($m->said(), '#99 no longer exists'));
[$m, $w] = service(['fields' => ['option5' => '99']]);
$w->set['PATCH /api/v1/sub-clients/99'] = [503, ['error' => 'down']];
check('but not when PanelDNS only failed to answer', !$m->Create() && $w->body('POST', '/api/v1/sub-clients') === null && $m->field('option5') === '99');

[$m, $w] = service(['fields' => ['option5' => ''], 'client' => ['firstname' => str_repeat('x', 200)]]);
$m->Create();
check('a long name is cut to what PanelDNS accepts', mb_strlen($w->body('POST', '/api/v1/sub-clients')['name']) === 128);

[$m, $w] = service(['fields' => ['option5' => '']]);
$w->set['POST /api/v1/sub-clients'] = [422, ['message' => 'invalid', 'errors' => ['email' => ['The email has already been taken.']]]];
check('an email that is taken stops Create, looks nothing up and links nothing', !$m->Create() && $m->field('option5') === ''
    && array_filter($w->calls, static fn ($c) => $c['path'] === '/api/v1/sub-clients' && $c['method'] === 'GET') === [] && has($m->said(), 'already uses client@example.com'));

[$m, $w] = service();
$w->set['PATCH /api/v1/sub-clients/42'] = [403, ['message' => 'Your account is <b>suspended</b>.']];
check('staff see why PanelDNS refused, escaped', !$m->Suspend() && has($m->said(), 'suspended&lt;/b&gt;', 'HTTP 403') && !has($m->said(), 'activity log'));
[$m, $w] = service(['fields' => ['option6' => '2026-01-01']]);
check('Unsuspend clears the deletion date', $m->Unsuspend() && $m->field('option6') === '');
[$m, $w] = service(['options' => ['option1' => '7', 'option2' => 'abc'], 'fields' => ['option7' => '0']]);
check('ChangePackage sends the limits; a product limit that is no number uses the default, never "no limit"',
    $m->ChangePackage() && $w->body('PATCH', '/api/v1/sub-clients/42') === ['zone_limit' => 7, 'max_records' => 100]);

$mine = row(7, ['option5' => '42']);
[$m, $w] = service(['rows' => [$mine, row(8, ['option5' => '43'])]]);
check('Terminate deletes an account nobody else uses, and clears its number', $m->Terminate() && $w->changes() === ['DELETE /api/v1/sub-clients/42'] && $m->field('option5') === '');
[$m, $w] = service(['rows' => [$mine, row(8, ['option5' => '42'])]]);
check('Terminate leaves an account another live service uses', $m->Terminate() && $w->changes() === [] && has($m->said(), 'service #8 uses it'));
[$m, $w] = service(['rows' => [$mine, row(8, ['option1' => '42', 'option2' => '', 'option3' => '0'])]]);
check('also when that service still has its fields in the old order', $m->Terminate() && $w->changes() === []);
[$m, $w] = service(['rows' => [$mine, row(8, ['option5' => '42'], ['status' => 'Terminated'])]]);
check('a terminated service does not count', $m->Terminate() && $w->changes() === ['DELETE /api/v1/sub-clients/42']);
foreach ([
    'without a database'                       => null,
    'when its own row is missing'              => [row(8)],
    'when its own row shows another account'   => [row(7, ['option5' => '41'])],
    'when a row on its server is unreadable'   => [$mine, row(8, [], ['extra_details' => 'garbage'])],
    'when an unreadable row has the number'    => [$mine, row(8, [], ['extra_details' => '?42?', 'server_id' => 4])],
    'when another server has the same number'  => [$mine, row(8, ['option5' => '42'], ['server_id' => 4])],
] as $what => $rows) {
    [$m, $w] = service($rows === null ? [] : ['rows' => $rows]);
    check("Terminate suspends instead of deleting {$what}", $m->Terminate() && $w->changes() === ['PATCH /api/v1/sub-clients/42']
        && $w->subs[42]['status'] === 'suspended' && has($m->said(), 'NOT deleted') && $m->field('option5') === '42' && $m->field('option6') === '');
}
[$m, $w] = service(['rows' => [$mine], 'options' => ['option11' => '14']]);
check('with a grace period it suspends and sets the date', $m->Terminate() && $w->changes() === ['PATCH /api/v1/sub-clients/42'] && $m->field('option6') === date('Y-m-d', strtotime('+14 days')));
[$m, $w] = service(['rows' => [row(7, ['option5' => '99'])], 'fields' => ['option5' => '99']]);
check('Terminate succeeds when the account is already gone', $m->Terminate() && $m->field('option5') === '');
[$m, $w] = service(['rows' => [row(7, ['option5' => '99'])], 'fields' => ['option5' => '99']]);
$w->token['restricted'] = true;
check('but "not found" proves nothing for a limited token', !$m->Terminate() && $m->field('option5') === '99');

$saved = ['option5' => '42', 'option6' => 'x'];
check('saved fields are read as an array, JSON or PHP text', paneldns::readFields($saved) === $saved && paneldns::readFields(json_encode($saved)) === $saved
    && paneldns::readFields(serialize(['option5' => ['value' => '42'], 'option6' => 'x'])) === $saved && paneldns::readFields('') === [] && paneldns::readFields('junk') === null);
final class Wakes { public static int $woke = 0; public function __wakeup(): void { self::$woke++; } }
paneldns::readFields(serialize(['option5' => new Wakes()]));
check('and never create objects', Wakes::$woke === 0);

// ── Account fields of 2.5.3 ──────────────────────────────────────────────────

$old = ['option1' => '42', 'option2' => '', 'option3' => '3', 'option4' => '50', 'option5' => ''];
foreach (['Create', 'Suspend', 'Unsuspend', 'Terminate', 'ChangePackage'] as $method) {
    [$m, $w] = service(['fields' => $old]);
    check("{$method} does nothing while the fields have the old order", !$m->$method() && $w->calls === [] && has($m->said(), 'Upgrading'));
}
[$m, $w] = service(['fields' => $old]);
$m->moveOldFields();
check('Move Old Fields moves them', [$m->field('option1'), $m->field('option3'), $m->field('option4'), $m->field('option5'), $m->field('option7')] === ['', '', '50', '42', '3']);
$m->ChangePackage();
check('and the overrides work after it', $w->body('PATCH', '/api/v1/sub-clients/42') === ['zone_limit' => 3, 'max_records' => 50]);
[$m, $w] = service(['fields' => ['option1' => '1234', 'option2' => '', 'option3' => 'mine.example', 'option5' => '']]);
check('a user name that is a number is never taken for an account', $m->Create() && $m->field('option5') === '500');
[$m] = service(['fields' => ['option1' => '1234', 'option2' => 'pass', 'option3' => '3', 'option5' => '']]);
$m->moveOldFields();
check('and is not moved', $m->field('option5') === '');
$fields = (new ReflectionClass('paneldns'))->getDefaultProperties()['details'];
check('fields 1 to 3 are user name, password and domain', array_column(array_slice($fields, 0, 3), 'name') === ['username', 'password', 'domain']);
$options = (new ReflectionClass('paneldns'))->getDefaultProperties()['options'];
check('the product settings of 2.5.3 kept their places', $options['option1']['name'] === 'Zone Limit' && $options['option9']['name'] === 'Auto-Create Zone on Domain Order'
    && $options['option11']['name'] === 'Termination Grace Period (Days)' && array_keys($options) === array_map(static fn ($i) => "option{$i}", range(1, 17)));

// ── Limits the customer orders ───────────────────────────────────────────────

$ordered = static fn ($value, string $type = 'select'): int => paneldns::orderedLimit(['paneldns_zones' => ['type' => $type, 'value' => $value]], 'paneldns_zones', 5);
check('an ordered number is the limit', $ordered('50') === 50 && $ordered('50', 'radio') === 50);
check('only "unlimited" removes the limit', $ordered('unlimited') === 0 && $ordered('Unlimited') === 0);
foreach (['0', '', '-1', 'ten', '1e9', '5.5', '50 domains', 'unlimited plus', null, ['50'], '9999999999999'] as $bad) {
    check('an ordered ' . json_encode($bad) . ' uses the product limit', $ordered($bad) === 5);
}
foreach (['input', 'text', 'textarea', 'qty', 'slider', ''] as $type) {
    check("a field of type \"{$type}\" never counts", $ordered('50', $type) === 5 && $ordered('unlimited', $type) === 5);
}
check('no choice, two choices or an unknown shape use the product limit', paneldns::orderedLimit(null, 'x', 5) === 5 && paneldns::orderedLimit(['x' => '50'], 'x', 5) === 5
    && paneldns::orderedLimit(['x' => [['type' => 'select', 'value' => '50'], ['type' => 'select', 'value' => '60']]], 'x', 5) === 5);
$config = ['paneldns_zones' => ['type' => 'select', 'value' => '50'], 'paneldns_records' => [['type' => 'radio', 'value' => 'unlimited']]];
[$m, $w] = service(['config' => $config]);
$m->ChangePackage();
check('the order wins over the product', $w->body('PATCH', '/api/v1/sub-clients/42') === ['zone_limit' => 50, 'max_records' => 0]);
[$m, $w] = service(['config' => $config, 'fields' => ['option7' => '3', 'option4' => '20']]);
$m->ChangePackage();
check('the staff override wins over the order', $w->body('PATCH', '/api/v1/sub-clients/42') === ['zone_limit' => 3, 'max_records' => 20]);
[$m, $w] = service(['fields' => ['option7' => '999999']]);
$m->ChangePackage();
check('no limit goes over what PanelDNS accepts', $w->body('PATCH', '/api/v1/sub-clients/42')['zone_limit'] === 10000);

// ── Domains ──────────────────────────────────────────────────────────────────

$dom = static fn (string $name, string $status = 'Active', int $cid = 5): array => ['id' => 1, 'name' => $name, 'cid' => $cid, 'status' => $status];
check('only the client\'s own active domains count', paneldns::activeDomains([$dom('Good.example'), $dom('old.example', 'Expired'), $dom('pend.example', 'Pending'),
    $dom('other.example', 'Active', 6), $dom('good.example'), $dom('bad name'), 'x'], 5) === ['good.example']);
check('and nobody\'s without a client', paneldns::activeDomains([$dom('a.example', 'Active', 0)], 0) === []);

$add = ['pdns_action' => 'do-zone-create'];
[$m, $w] = service();
$m->domains = [$dom('new.example'), $dom('old.example', 'Expired')];
check('a customer picks from a list of their domains', has($m->customerPage(['pdns' => 'zone-create'], []), '<option value="new.example">') && !has($m->customerPage(['pdns' => 'zone-create'], []), 'old.example', 'name="name"'));
$page = submit($m, $add + ['domain' => 'new.example']);
check('and adds one', has($page, 'new.example was added.') && $w->body('POST', '/api/v1/zones') === ['name' => 'new.example', 'sub_client_id' => 42]);
foreach (['someone.example', 'old.example', 'sub.new.example', 'new.example.evil.example'] as $name) {
    foreach (['domain', 'name'] as $input) {
        [$m, $w] = service();
        $m->domains = [$dom('new.example'), $dom('old.example', 'Expired')];
        check("{$name} sent as {$input} is refused", has(submit($m, $add + [$input => $name]), 'only add a domain that is active') && $w->changes() === []);
    }
}
[$m, $w] = service();
check('no domain can be added when the client\'s domains cannot be read', has(submit($m, $add + ['domain' => 'new.example']), 'alert-danger') && $w->changes() === []);
$m->built = true;
check('which is the case until HostBill\'s own call is connected', has(submit($m, $add + ['name' => 'new.example']), 'no active domain') && $w->changes() === []);
[$m, $w] = service(['options' => ['option14' => '1']]);
check('a product can allow any domain', has(submit($m, $add + ['name' => 'Any.Example.']), 'any.example was added.') && $w->body('POST', '/api/v1/zones')['name'] === 'any.example');
$page = submit($m, $add + ['name' => 'not a <domain>']);
check('a refused name stays in the form, escaped', has($page, 'not a valid domain', 'value="not a &lt;domain&gt;"'));

foreach ([409 => ['error' => 'Zone already exists.'], 422 => ['message' => 'x', 'errors' => ['name' => ['Overlaps with other.example of sub-client 77.']]]] as $status => $answer) {
    [$m, $w] = service(['options' => ['option14' => '1']]);
    $w->set['POST /api/v1/zones'] = [$status, $answer];
    $page = submit($m, $add + ['name' => 'taken.example']);
    check("a taken name says nothing about who has it (HTTP {$status})", has($page, paneldns::MSG_UNAVAILABLE) && !has($page, 'exists') && !has($page, 'Overlaps'));
}

[$m, $w] = service(['options' => ['option14' => '1', 'option12' => '8', 'option15' => "@ A 203.0.113.5|www CNAME @|@ MX 10 mail.@\n@ TXT \"v=spf1 -all\"|bad line"]]);
$w->set['POST /api/v1/zones'] = static fn ($b) => [201, ['ok' => true, 'data' => $w->zones[60] = ['id' => 60, 'status' => 'active', 'kind' => 'primary', 'nameservers' => []] + $b]];
$page = submit($m, $add + ['name' => 'new.example']);
$made = array_values(array_map(static fn ($c) => $c['body'], array_filter($w->calls, static fn ($c) => $c['path'] === '/api/v1/zones/60/records' && $c['method'] === 'POST')));
check('the product\'s DNS server is used', $w->body('POST', '/api/v1/zones')['provider_id'] === 8);
check('the product\'s records are added to a new domain', array_map(static fn ($r) => $r['name'] . ' ' . $r['type'] . ' ' . ($r['priority'] ?? '') . ' ' . $r['content'], $made)
    === ['@ A  203.0.113.5', 'www CNAME  new.example', '@ MX 10 mail.new.example', '@ TXT  "v=spf1 -all"']);
check('and the customer hears that one was not', has($page, 'not all of its standard records'));
$parsed = paneldns::parseDefaultRecords(implode('|', array_fill(0, 25, 'a A 203.0.113.1')) . '|x A nope', 'n.example');
check('at most 20 records are read, and wrong ones are named', count($parsed['records']) === 20 && $parsed['errors'] !== []
    && has(paneldns::parseDefaultRecords('x A nope|# note|y SOA z', 'n.example')['errors'][0], 'number 1: Enter an IPv4'));

[$m, $w] = service(['options' => ['option14' => '1', 'option15' => '@ A 203.0.113.5']]);
$w->set['POST /api/v1/zones'] = static fn ($b) => [201, ['ok' => true, 'data' => $w->zones[61] = ['id' => 61, 'status' => 'active', 'kind' => 'primary', 'provider_id' => null, 'nameservers' => []] + $b, 'warning' => 'No DNS server.']];
$page = submit($m, $add + ['name' => 'new.example']);
check('a domain on no DNS server is never called added or active', has($page, 'not live yet') && !has($page, 'was added') && $w->body('POST', '/api/v1/zones/61/records') === null);

foreach ([
    'the client owns it'                    => [[$dom('order.example')], '0', true, 'order.example was added'],
    'the client does not own it'            => [[$dom('else.example')], '0', false, 'not an active domain'],
    'that cannot be checked'                => [null, '0', false, 'could not check'],
    'the product allows any domain'         => [null, '1', true, 'order.example was added'],
] as $what => [$domains, $any, $added, $text]) {
    [$m, $w] = service(['fields' => ['option5' => ''], 'account' => ['domain' => 'order.example'], 'options' => ['option14' => $any]]);
    $m->domains = $domains;
    check("the domain of a new order, when {$what}: " . ($added ? 'added' : 'not added'), $m->Create() && ($w->body('POST', '/api/v1/zones') !== null) === $added && has($m->said(), $text));
}

[$m, $w] = service();
check('a new domain of the client is added', has((string) $m->domainReady('fresh.example', 5), 'fresh.example was added') && $w->body('POST', '/api/v1/zones')['name'] === 'fresh.example');
[$m, $w] = service();
check('not for another client, nor when switched off or suspended', $m->domainReady('fresh.example', 6) === null && service(['options' => ['option9' => '0']])[0]->domainReady('fresh.example', 5) === null
    && service(['account' => ['status' => 'Suspended']])[0]->domainReady('fresh.example', 5) === null && $w->changes() === []);
$gone = static function (?array $domains, int $client = 5, string $on = '1', string $name = 'mine.example') use ($dom): array {
    [$m, $w] = service(['options' => ['option10' => $on]]);
    $m->domains = $domains;
    return [$m->domainGone($name, $client), $w->changes()];
};
check('an expired domain is removed when the product says so', $gone([]) === [true, ['DELETE /api/v1/zones/1']]);
check('but kept when off, for another client, still active, or unknown', $gone([], 5, '0')[1] === [] && $gone([], 6)[1] === [] && $gone([$dom('mine.example')])[1] === [] && $gone(null)[1] === []);
check('and another account\'s domain is never touched', $gone([], 5, '1', 'theirs.example')[1] === []);

foreach ([[[], 1], [null, 0], [[$dom('mine.example')], 0]] as [$domains, $deleted]) {
    [$m, $w] = service(['options' => ['option10' => '1'], 'account' => ['domain' => 'mine.example']]);
    $m->domains = $domains;
    check('terminateDomain() checks the same: ' . json_encode($domains), $m->terminateDomain() && count($w->changes()) === $deleted);
}

[$m, $w] = service();
check('a changed client name is sent, the email never', $m->clientChanged(['id' => 5, 'firstname' => 'New', 'lastname' => 'Name', 'email' => 'other@example.com']) && $w->body('PATCH', '/api/v1/sub-clients/42') === ['name' => 'New Name']);
[$m, $w] = service();
check('companyname is used without a first and last name', $m->clientChanged(['id' => 5, 'companyname' => 'Acme']) && $w->body('PATCH', '/api/v1/sub-clients/42') === ['name' => 'Acme']);
check('another client\'s change is ignored', !$m->clientChanged(['id' => 6, 'firstname' => 'X']));

// ── Customer pages ───────────────────────────────────────────────────────────

$all = '';
[$m, $w] = service(['options' => ['option13' => 'Acme DNS', 'option14' => '1']]);
foreach (['', 'zones', 'zone-create', 'zone-import', 'sso'] as $p) $all .= $m->customerPage(['pdns' => $p], []);
$all .= $records = $m->customerPage(['pdns' => 'records', 'zone' => '1'], []);
check('no customer page names PanelDNS', stripos($all, 'paneldns') === false && has($all, 'Acme DNS'));
check('the overview shows the total and the limit per domain apart', has($m->customerPage([], []), '240', 'Up to 100 per domain') && !has($m->customerPage([], []), '240<span'));
check('a domain\'s page shows its own nameservers', has($records, 'ns1.zone.example') && !has($records, 'ns1.org.example'));
check('the overview shows the account\'s', has($m->customerPage([], []), 'ns1.org.example'));
check('the sign-in link is used as PanelDNS gives it', $m->loginUrl() === 'https://dns.reseller.example/sso/abc?x=1&y=2');
foreach (['javascript:alert(1)', 'http://x.example/', "https://x.example/\r\nSet-Cookie: a", 'https://x.example/"><script>', null] as $url) {
    $w->set['POST /api/v1/sub-clients/42/sso-token'] = [200, ['ok' => true, 'data' => ['login_url' => $url]]];
    check('not a link like ' . json_encode($url), $m->loginUrl() === null);
}
$w->set['POST /api/v1/sub-clients/42/sso-token'] = [403, ['error' => 'PanelDNS refuses.', 'reason' => 'sso_refused_platform_admin']];
check('a refused sign-in shows a neutral message', has($m->customerPage(['pdns' => 'sso'], []), paneldns::MSG_NO_LOGIN) && !has($m->customerPage(['pdns' => 'sso'], []), 'refuses'));

[$m, $w] = service();
$w->zones[1]['name'] = '"><script>x</script>';
$w->records[1][11]['content'] = '<img src=x>';
$page = $m->customerPage(['pdns' => 'zones'], []) . $m->customerPage(['pdns' => 'records', 'zone' => '1'], [], '//evil.example/"><b>?service=7&a="');
check('names, values and the page address are escaped', !has($page, '<script>x') && !has($page, '<img') && !has($page, '"><b>') && !has($page, 'action="//'));

$m = service(['fields' => ['option5' => '']])[0];
check('a service that is not set up says so', has($m->customerPage([], []), 'being set up'));
$m = service()[0];
$m->connect([]);
check('a broken connection shows no details', $m->customerPage([], []) === '<div class="alert alert-danger" style="margin-bottom:12px;">' . paneldns::MSG_SERVER_ERROR . '</div>');

// Every change, for a domain of another account and without a valid token.
$every = [
    'do-zone-delete'   => ['zone_id' => 'Z'],
    'do-zone-import'   => ['zone_id' => 'Z', 'bind' => 'www IN A 203.0.113.1'],
    'do-record-create' => ['zone_id' => 'Z', 'name' => 'a', 'type' => 'A', 'content' => '203.0.113.1'],
    'do-record-update' => ['zone_id' => 'Z', 'record_id' => 'R', 'name' => 'a', 'type' => 'A', 'content' => '203.0.113.1'],
    'do-record-delete' => ['zone_id' => 'Z', 'record_id' => 'R'],
    'do-dnssec-toggle' => ['zone_id' => 'Z', 'enable' => '1'],
];
foreach ($every as $action => $input) {
    $fill = static fn (string $zone, string $record): array => ['pdns_action' => $action] + str_replace(['Z', 'R'], [$zone, $record], $input);
    [$m, $w] = service();
    submit($m, $fill('1', '11'));
    check("{$action} works on the customer's own domain", count($w->changes()) === 1);
    [$m, $w] = service();
    $page = submit($m, $fill('9', '91'));
    check("{$action} is refused on another account's domain", $w->changes() === [] && has($page, 'could not find'));
    [$m, $w] = service();
    $page = $m->customerPage([], $fill('1', '11') + ['csrf' => 'wrong']);
    check("{$action} needs the form token, and says the page expired", $w->changes() === [] && has($page, 'had expired') && !has($page, '203.0.113.1<'));
    [$m, $w] = service();
    $w->subs[42]['status'] = 'suspended';
    $page = submit($m, $fill('1', '11'));
    check("{$action} is refused while the account is suspended", $w->changes() === [] && has($page, 'suspended'));
    [$m, $w] = service(['account' => ['status' => 'Suspended']]);
    submit($m, $fill('1', '11'));
    check("{$action} is refused while the service is suspended in HostBill", $w->changes() === []);
    [$m, $w] = service();
    $w->set['GET /api/v1/sub-clients/42/summary'] = [503, ['error' => 'db01.internal is down']];
    $page = submit($m, $fill('1', '11'));
    check("{$action} is refused when that cannot be checked", $w->changes() === [] && !has($page, 'db01'));
}
[$m, $w] = service();
submit($m, ['pdns_action' => 'do-record-delete', 'zone_id' => '1', 'record_id' => '91']);
check('a record of another domain is not found in this one', $w->changes() === []);
[$m, $w] = service();
$_SESSION['paneldns_csrf_8'] = 'token-of-service-8';
$m->customerPage([], ['pdns_action' => 'do-zone-delete', 'zone_id' => '1', 'csrf' => 'token-of-service-8']);
check('another service\'s token does not work', $w->changes() === []);
[$m, $w] = service();
$m->customerPage([], ['pdns_action' => 'do-zone-delete', 'zone_id' => '1', 'csrf' => '']);
check('an empty token does not work', $w->changes() === []);

[$m, $w] = service();
$w->subs[42]['status'] = 'suspended';
$page = $m->customerPage([], []) . $m->customerPage(['pdns' => 'zones'], []) . $m->customerPage(['pdns' => 'records', 'zone' => '1', 'edit' => '11'], []) . $m->customerPage(['pdns' => 'zone-create'], []) . $m->customerPage(['pdns' => 'zone-import'], []);
check('a suspended customer sees their DNS but no way to change it', has($page, 'mine.example', '203.0.113.10', 'suspended') && !has($page, '<form') && !has($page, 'pdns=sso') && !has($page, 'edit='));

// Records.
$tableRow = static fn (string $page, string $value): string => (string) strstr(strstr((string) strstr($page, '<tbody>'), ">{$value}<") ?: '', '</tr>', true);
$page = service()[0]->customerPage(['pdns' => 'records', 'zone' => '1'], []);
check('locked records have no buttons', !has($tableRow($page, 'ns1.zone.example'), 'btn') && has($tableRow($page, 'ns1.zone.example'), 'Locked') && !has($tableRow($page, '203.0.113.11'), 'btn') && has($tableRow($page, '203.0.113.10'), 'edit=11'));
foreach (['13', '14'] as $id) {
    foreach (['do-record-update', 'do-record-delete'] as $action) {
        [$m, $w] = service();
        $page = submit($m, ['pdns_action' => $action, 'zone_id' => '1', 'record_id' => $id, 'name' => '@', 'type' => 'A', 'content' => '203.0.113.1']);
        check("{$action} is refused for locked record {$id}", $w->changes() === [] && has($page, 'is locked'));
    }
}
[$m, $w] = service();
check('an unknown type is shown, not offered as A', has($page = $m->customerPage(['pdns' => 'records', 'zone' => '1', 'edit' => '15'], []), 'value="ALIAS"', 'disabled'));
submit($m, ['pdns_action' => 'do-record-update', 'zone_id' => '1', 'record_id' => '15', 'name' => 'shop', 'type' => 'A', 'content' => 'new.example.com', 'ttl' => '600']);
check('and keeps its type when saved', $w->body('PATCH', '/api/v1/zones/1/records/15') === ['name' => 'shop', 'content' => 'new.example.com', 'ttl' => 600]);

$save = ['pdns_action' => 'do-record-update', 'zone_id' => '1', 'record_id' => '12', 'name' => '@', 'ttl' => '3600'];
[$m, $w] = service();
$page = submit($m, $save + ['type' => 'TXT', 'content' => 'hello', 'priority' => '10'], ['pdns' => 'records', 'zone' => '1', 'edit' => '12']);
check('changing MX to TXT clears the priority', array_key_exists('priority', $w->body('PATCH', '/api/v1/zones/1/records/12')) && $w->body('PATCH', '/api/v1/zones/1/records/12')['priority'] === null);
check('after saving, the edit form is closed', has($page, 'The record was saved.') && !has($page, 'do-record-update'));
$page = submit($m, $save + ['type' => 'MX', 'content' => 'typed.example.com', 'priority' => 'x'], []);
check('a mistake is explained, and the edit form keeps what was typed', has($page, 'need a priority', 'do-record-update', 'value="typed.example.com"'));
[$m, $w] = service();
$w->set['POST /api/v1/zones/1/records'] = [422, ['ok' => false, 'error' => 'Sub-client record limit reached (100 records).']];
$new  = ['pdns_action' => 'do-record-create', 'zone_id' => '1', 'name' => 'blog', 'type' => 'A', 'content' => '203.0.113.77', 'ttl' => '300'];
$page = submit($m, $new);
check('a refused new record keeps what was typed, in the customer\'s words', has($page, 'value="blog"', 'value="203.0.113.77"', 'up to 100 records in your plan') && !has($page, 'ub-client'));
foreach (['do-record-create' => ['POST /api/v1/zones/1/records', 'added'], 'do-record-update' => ['PATCH /api/v1/zones/1/records/11', 'saved'], 'do-record-delete' => ['DELETE /api/v1/zones/1/records/11', 'deleted']] as $action => [$call, $word]) {
    [$m, $w] = service();
    $w->set[$call] = [202, ['ok' => true, 'data' => ['pending_change_id' => 5]]];
    $page = submit($m, ['pdns_action' => $action, 'record_id' => '11'] + $new);
    check("{$action} that waits for approval says so", has($page, 'sent for approval') && !has($page, "was {$word}"));
}
$payload = new ReflectionMethod('paneldns', 'recordPayload');
foreach ([['A', '2001:db8::1'], ['AAAA', '203.0.113.1'], ['CNAME', 'http://x.example'], ['MX', '203.0.113.1'], ['SRV', 'sip.example.com'], ['CAA', 'letsencrypt.org'], ['TXT', "a\nb"], ['TXT', ''], ['BOGUS', 'x'], ['ALIAS', 'x.example.com']] as [$type, $content]) {
    try {
        $payload->invoke(null, ['name' => 'x', 'type' => $type, 'content' => $content, 'priority' => '1']);
        $refusedIt = false;
    } catch (InvalidArgumentException $e) {
        $refusedIt = true;
    }
    check("{$type} " . json_encode($content) . ' is refused before it is sent', $refusedIt);
}

// DNSSEC.
$off = ['pdns_action' => 'do-dnssec-toggle', 'zone_id' => '1', 'enable' => '0'];
[$m, $w] = service();
$w->dnssec = ['enabled' => true, 'ds_records' => ['12345 13 2 ABCDEF'], 'disable_pending' => false];
$page = $m->customerPage(['pdns' => 'records', 'zone' => '1'], []);
check('the page says to remove the DS record first', has($page, 'remove the DS record at your registrar', 'name="ds_removed"', '12345 13 2 ABCDEF'));
check('DNSSEC stays on without that confirmation', has(submit($m, $off), 'DNSSEC is still on') && $w->changes() === []);
$page = submit($m, $off + ['ds_removed' => '1']);
check('switching off says it is waiting, not that it is off', has($page, 'Waiting for your registrar') && !has($page, 'DNSSEC is off') && !has($page, 'do-dnssec-toggle') && !has($page, 'needs this DS record'));
[$m, $w] = service();
$w->set['POST /api/v1/zones/1/dnssec'] = [200, ['ok' => true, 'data' => ['enabled' => false]]];
check('and says off when it is off', has(submit($m, $off + ['ds_removed' => '1']), 'DNSSEC is off.'));

// Export, import, delete.
[$m, $w] = service();
$m->customerPage(['pdns' => 'zone-export', 'zone' => '1'], []);
check('an export has no word about PanelDNS', $m->files === [['mine.example.zone', "\$ORIGIN mine.example.\nwww 3600 IN A 203.0.113.10\n"]]);
$m->files = [];
$m->customerPage(['pdns' => 'zone-export', 'zone' => '9'], []);
check('another account\'s domain is never exported', $m->files === []);
$w->set['GET /api/v1/zones/1/export'] = [502, ['ok' => false, 'error' => 'ssh to 10.0.0.9 failed']];
check('a failed export shows no details', !has($m->customerPage(['pdns' => 'zone-export', 'zone' => '1'], []), '10.0.0.9') && $m->files === []);
[$m, $w] = service();
$page = submit($m, ['pdns_action' => 'do-zone-import', 'zone_id' => '1', 'bind' => str_repeat('x', 51201)]);
check('a zone file that is too long is not sent', has($page, 'too long') && $w->changes() === []);
$w->set['POST /api/v1/zones/1/import'] = [422, ['ok' => false, 'error' => 'The zone file contains no records.']];
check('a refused import keeps the text', has(submit($m, ['pdns_action' => 'do-zone-import', 'zone_id' => '1', 'bind' => '; my text']), '; my text</textarea>', 'no records to import'));
[$m, $w] = service();
$w->set['DELETE /api/v1/zones/1'] = [200, ['ok' => true, 'data' => null, 'warning' => 'pdns01.internal refused']];
check('a delete with a warning says so in plain words', has($page = submit($m, ['pdns_action' => 'do-zone-delete', 'zone_id' => '1']), 'up to a day') && !has($page, 'pdns01'));

// Error text.
$client = static fn (int $status, string $error, array $more = []): string => paneldns::clientError(['status' => $status, 'error' => $error] + $more, 'FALLBACK');
check('a server error is generic', $client(502, 'x.internal') === paneldns::MSG_SERVER_ERROR && $client(0, 'curl') === paneldns::MSG_SERVER_ERROR);
check('a 401, a 403 and API words are never shown', $client(401, 'Unauthenticated.') === 'FALLBACK' && $client(403, 'Missing something.') === 'FALLBACK' && $client(422, 'The provider rejected your organisation.') === 'FALLBACK');
check('what the customer typed wrong is shown', $client(422, "'x' is not a valid IPv4 address.") === "'x' is not a valid IPv4 address.");
check('a duplicate record, a busy server and a lost item have their own words', $client(422, 'x', ['reason' => 'duplicate_record']) === 'This domain already has that record.' && $client(429, 'x') === paneldns::MSG_BUSY && $client(404, 'Zone 5 not found') === paneldns::MSG_NOT_FOUND);

[$m] = service();
for ($i = 0; $i < 60; $i++) $page = $m->customerPage(['pdns' => 'none'], []);
check('60 requests a minute work and the 61st waits', !has($page, 'a lot of requests') && has($m->customerPage([], []), 'a lot of requests'));

[$m] = service();
$_SESSION['paneldns_flash_8'] = ['kind' => 'success', 'text' => 'for service 8'];
check('a message for one service does not show on another', !has($m->customerPage([], []), 'for service 8'));

// ── Welcome email ────────────────────────────────────────────────────────────

[$m, $w] = service(['fields' => ['option5' => '']]);
$m->Create();
[$to, $subject, $text] = $m->mails[0];
check('the welcome email has the nameservers, no link and no PanelDNS', $to === 'client@example.com' && $subject === 'Your DNS Hosting is ready' && has($text, 'Hello Ann,', "ns1.org.example\nns2.org.example")
    && stripos($subject . $text, 'paneldns') === false && !has($text, 'http') && !has($text, '{'));
[$m, $w] = service(['options' => ['option13' => 'Acme DNS', 'option16' => 'Hi {firstname}', 'option17' => 'Use {service}:|{nameservers}|{lastname}'], 'client' => ['firstname' => "A\r\nBcc: x@example.com", 'lastname' => '{service}']]);
$mail = $m->welcomeEmail();
check('its text comes from the product, and a name cannot add lines or placeholders', $mail === ['subject' => 'Hi A Bcc: x@example.com', 'text' => "Use Acme DNS:\nns1.org.example\nns2.org.example\n{service}"]);
[$m, $w] = service(['fields' => ['option5' => '']]);
$m->mailWorks = false;
check('an email that fails does not undo Create, and staff are told', $m->Create() && has($m->said(), 'was NOT sent'));
check('Resend Welcome Email reports it as an error', !$m->resendWelcome());
[$m, $w] = service(['client' => ['email' => 'not-an-address']]);
check('nothing is sent to an address that is not one', !$m->resendWelcome() && $m->mails === []);

// ── Staff actions over several services ──────────────────────────────────────

$rows = [
    row(7, ['option5' => '42']), row(20), row(21, [], ['status' => 'Suspended']), row(22, [], ['server_id' => 4]), row(23, [], ['status' => 'Terminated']),
    row(24, ['option1' => '42', 'option2' => '', 'option3' => '0']), row(25, [], ['extra_details' => 'garbage']),
];
[$m, $w] = service(['rows' => $rows]);
check('Bulk Sync names what staff must do, and creates nothing it cannot set up right', $m->bulkSync() && $w->changes() === []
    && has($m->said(), '4 service(s) without', 'service #20: run Create on it', 'service #24: its fields still have the old order', 'service #25: its fields could not be read') && !has($m->said(), '#22:') && !has($m->said(), '#23:'));
$context = static fn (string $email, string $zones): array => ['options' => ['option1' => ['value' => $zones], 'option2' => ['value' => '100']], 'account_config' => [], 'client' => ['firstname' => 'Client', 'lastname' => $zones, 'email' => $email]];
[$m, $w] = service(['rows' => $rows, 'options' => ['option1' => '1']]);
$m->contexts = [20 => $context('a@example.com', '20'), 21 => $context('b@example.com', '30')];
$m->canSave  = true;
$m->bulkSync();
$made = array_values(array_filter($w->calls, static fn ($c) => $c['method'] === 'POST'));
check('with each service\'s own settings it sets them up: limits, name and status', count($made) === 2 && $made[0]['body']['zone_limit'] === 20 && $made[0]['body']['name'] === 'Client 20' && $made[0]['body']['status'] === 'active'
    && $made[1]['body']['zone_limit'] === 30 && $made[1]['body']['status'] === 'suspended' && $m->saved === [20 => ['option5' => '500'], 21 => ['option5' => '501']] && has($m->said(), '2 set up'));
[$m, $w] = service(['rows' => $rows]);
$m->contexts = [20 => $context('a@example.com', '20'), 21 => $context('b@example.com', '30')];
$m->bulkSync();
check('an account that could not be saved is reported, not counted, and the run stops creating', count($w->changes()) === 1 && has($m->said(), '0 set up', 'enter 500 as its Sub-client ID'));
[$m, $w] = service(['rows' => $rows]);
$m->contexts = [20 => $context('a@example.com', '20')];
$m->canSave  = true;
$w->set['POST /api/v1/sub-clients'] = [422, ['message' => 'x', 'errors' => ['email' => ['The email has already been taken.']]]];
$m->bulkSync();
check('Bulk Sync never links an account by email', $m->saved === [] && has($m->said(), 'Check who owns it') && !has($m->said(), '#42'));
[$m, $w] = service();
check('Bulk Sync says so when HostBill\'s services cannot be read', !$m->bulkSync() && has($m->said(), 'nothing was checked'));

$yesterday = date('Y-m-d', strtotime('-1 day'));
$ended     = static fn (int $id, array $fields = [], array $more = []): array => row($id, $fields + ['option5' => '42', 'option6' => $yesterday], $more + ['status' => 'Terminated', 'date_terminated' => date('Y-m-d', strtotime('-15 days')) . ' 10:00:00']);
[$m, $w] = service(['rows' => [$ended(30)]]);
check('an account whose grace period is over is deleted', $m->processGraceExpiry() && $w->changes() === ['DELETE /api/v1/sub-clients/42'] && has($m->said(), '1 due, 1 deleted'));
$m->forget();
check('and not again the next day, though its number is still saved', $m->processGraceExpiry() && count($w->changes()) === 1 && has($m->said(), '0 due'));
foreach ([
    'a date that has not come'             => [$ended(30, ['option6' => date('Y-m-d', strtotime('+1 day'))])],
    'a date that is not a date'            => [$ended(30, ['option6' => 'soon'])],
    'an active service'                    => [$ended(30, [], ['status' => 'Active'])],
    'a cancelled one'                      => [$ended(30, [], ['status' => 'Cancelled'])],
    'another server\'s service'            => [$ended(30, [], ['server_id' => 4])],
    'no termination date'                  => [$ended(30, [], ['date_terminated' => '0000-00-00'])],
    'a date from an earlier termination'   => [$ended(30, [], ['date_terminated' => date('Y-m-d')])],
    'an account a live service uses'       => [$ended(30), row(31, ['option5' => '42'])],
    'a service list that is not readable'  => [$ended(30), row(31, [], ['extra_details' => 'garbage'])],
] as $what => $r) {
    [$m, $w] = service(['rows' => $r]);
    $m->processGraceExpiry();
    $due = in_array($what, ['no termination date', 'a date from an earlier termination', 'an account a live service uses', 'a service list that is not readable'], true);
    check("nothing is deleted for {$what}", $w->changes() === [] && has($m->said(), $due ? '1 due, 0 deleted, 1 kept' : '0 due'));
}
[$m, $w] = service(['rows' => array_map(static fn ($i) => $ended($i, ['option5' => (string) $i]), range(100, 151))]);
foreach (range(100, 151) as $i) $w->subs[$i] = ['id' => $i, 'status' => 'suspended'];
$m->processGraceExpiry();
check('one run deletes at most 50 accounts', count($w->changes()) === 50 && has($m->said(), 'left for the next run'));
[$m, $w] = service(['rows' => [$ended(30)]]);
$w->set['GET /api/v1/sub-clients'] = static function () use ($m, $w): array {
    $m->pdo->exec("UPDATE hb_accounts SET status = 'Active'");
    return [200, ['ok' => true, 'data' => array_values($w->subs), 'meta' => ['page' => 1, 'per_page' => 50, 'total' => 1]]];
};
$m->processGraceExpiry();
check('a service that came back while this ran is kept', $w->changes() === [] && has($m->said(), 'changed while this was running'));
[$m, $w] = service(['rows' => [$ended(30)]]);
$w->set['GET /api/v1/sub-clients'] = [503, ['error' => 'x']];
check('nothing is deleted when PanelDNS\'s list cannot be read', !$m->processGraceExpiry() && $w->changes() === []);

[$m, $w] = service(['rows' => [$ended(30, ['option5' => '43']), row(7, ['option5' => '42'], ['status' => 'Suspended']), row(32, ['option5' => '999'])]]);
$w->subs[43] = ['id' => 43, 'status' => 'suspended'];
$lines = implode("\n", $m->dailyJob());
check('the daily job deletes, compares and checks the token, and changes no status', $w->changes() === ['DELETE /api/v1/sub-clients/43'] && has($lines, '1 due, 1 deleted', 'Sub-client #42 is active in PanelDNS but suspended in HostBill', '1 not found', '200 days left'));
[$m, $w] = service();
check('without a database the status check says so', $m->driftSync()['error'] !== null);
$m->put('options', ['drift_sync_map' => [['sub_client_id' => 42, 'status' => 'Suspended'], ['sub_client_id' => 0, 'status' => 'Active']]]);
check('driftSync() still takes a list', $m->driftSync() === ['checked' => 1, 'mismatched' => [['sub_client_id' => 42, 'hb_status' => 'suspended', 'pdns_status' => 'active']], 'missing' => [], 'error' => null]);

// ── What staff see ───────────────────────────────────────────────────────────

[$m, $w] = service();
$w->zones[2] = ['id' => 2, 'name' => 'dead.example', 'provider_id' => null] + $w->zones[1];
$details = $m->adminDetails();
check('the details show the total and the limit per domain, and domains on no server', $details['Records'] === '240 in total, up to 100 per domain' && has($details['Domain names'], 'dead.example (on no DNS server)') && !has($details['Domain names'], 'mine.example ('));
check('the usage figures have no record limit', $m->getUsage() === ['disk' => 2, 'bandwidth' => 240, 'disk_limit' => 5, 'bandwidth_limit' => 0]);
$w->set['GET /api/v1/sub-clients/42/summary'] = [200, ['ok' => true, 'data' => ['sub_client' => ['status' => '<b>']]]];
[$m2] = [$m];
(new ReflectionClass('paneldns'))->setStaticPropertyValue('summaryCache', []);
check('and are escaped as HTML', has($m2->getServiceDetails(), '&lt;b&gt;') && !has($m2->getServiceDetails(), '<b>'));

check('the licence message says what went wrong', has(PanelDnsLicenceCheckHb::formatErrorBanner(['sub_status' => 'unknown', 'reason' => 'PanelDNS refused the licence check (HTTP 401).']), 'HTTP 401') && !has(PanelDnsLicenceCheckHb::formatErrorBanner(['sub_status' => 'unknown', 'reason' => 'X']), 'could not be reached'));

$log = (string) file_get_contents($logFile);
check('no token, sign-in link or password is in the error log', $log !== '' && preg_match('/pdns_secret|sso\/abc|a-good-long-password/', $log) === 0);

// ── Clean up ─────────────────────────────────────────────────────────────────

session_destroy();
@unlink($logFile);
// The licence check caches its answers in files; remove this run's.
foreach (range(1, 2000) as $n) {
    @unlink(sys_get_temp_dir() . '/paneldns_hb_cache/paneldns-hb-licence-' . (new WorldApi('https://dns.example.com', "{$n}|pdns_secret{$n}", 'reseller'))->identityHash() . '.json');
}
@unlink(sys_get_temp_dir() . '/paneldns_hb_cache/paneldns-hb-licence-' . (new FakeApi([]))->identityHash() . '.json');

echo $failed === 0 ? "\nAll passed.\n" : "\n{$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
