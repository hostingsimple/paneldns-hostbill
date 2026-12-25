<?php

/**
 * What module-test.php and hostbill-test.php share: a HostingModule, a small PanelDNS and a
 * module to test. Not a test of its own, and not in the release ZIP.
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
    /** Zone id => rows of GET /zones/{id}/changes. */
    public array $history = [];
    public ?array $expiry = null;
    public ?array $queries = null;
    /** id => redirect; null = the plan has none. */
    public ?array $redirects = null;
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
            return $ok($this->subs[$id] = ['id' => $id] + $body + ['same_client_as_sub_client_id' => null], 201);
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
            if ($method === 'GET') return $ok($this->subs[$id] + ['same_client_as_sub_client_id' => null]);
            if ($method === 'PATCH') return $ok($this->subs[$id] = $body + $this->subs[$id]);
            if ($method === 'DELETE') { unset($this->subs[$id]); return $ok(null); }
        }
        if (preg_match('#^/api/v1/url-redirects(?:/(\d+))?$#', $path, $m) === 1) {
            if ($this->redirects === null) return [403, ['ok' => false, 'error' => 'Your plan has no redirects.']];
            $id = (int) ($m[1] ?? 0);
            if ($id === 0 && $method === 'GET') return $page(array_filter($this->redirects, static fn ($r) => (int) ($query['zone_id'] ?? 0) === (int) $r['zone_id']));
            if ($id === 0) { $id = $this->next++; return $ok($this->redirects[$id] = ['id' => $id] + $body, 201); }
            if (!isset($this->redirects[$id])) return $lost;
            if ($method === 'PATCH') $this->redirects[$id] = $body + $this->redirects[$id];
            if ($method === 'DELETE') { unset($this->redirects[$id]); return $ok(null); }
            return $ok($this->redirects[$id]);
        }
        if ($key === 'GET /api/v1/zones') {
            return $page(array_filter($this->zones, static fn ($z) => $z['sub_client_id'] === (int) ($query['sub_client_id'] ?? 0)
                && (!isset($query['name']) || $z['name'] === $query['name']) && (!isset($query['search']) || str_contains($z['name'], $query['search']))));
        }
        if ($key === 'POST /api/v1/zones') {
            $id = $this->next++;
            return $ok($this->zones[$id] = ['id' => $id, 'status' => 'active', 'kind' => 'primary', 'provider_id' => 3, 'nameservers' => []] + $body, 201);
        }
        if (preg_match('#^/api/v1/zones/(\d+)(?:/(records|dnssec|export|import|changes|expiry|query-logs))?(?:/(\d+|summary))?(/undo)?$#', $path, $m) === 1) {
            $id = (int) $m[1];
            if (!isset($this->zones[$id])) return $lost;
            $part = $m[2] ?? '';
            $rid  = (int) ($m[3] ?? 0);
            if ($part === '' && $method === 'GET') return $ok($this->zones[$id]);
            if ($part === '' && $method === 'DELETE') { unset($this->zones[$id]); return $ok(null); }
            if ($part === 'changes' && $rid === 0) return $page($this->history[$id] ?? []);
            if ($part === 'changes' && ($m[4] ?? '') === '/undo' && $method === 'POST') return $ok(['message' => 'Undone.']);
            if ($part === 'expiry') return $this->expiry === null ? $lost : $ok($this->expiry, 200, ['meta' => ['certificates' => true]]);
            if ($part === 'query-logs') return $this->queries === null ? [403, ['ok' => false, 'error' => 'Not in your plan.']] : $ok($this->queries);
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
    /** Calls that said they were made for a customer (customerWrite()). */
    public static int $onBehalf = 0;

    protected function transport(string $method, string $url, ?array $body, string $pin): array
    {
        self::$pins[] = $pin;
        self::$onBehalf += in_array(self::ON_BEHALF_HEADER, $this->callHeaders(), true) ? 1 : 0;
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
    public bool $builtMail = false;     // use the built-in sendMail()
    public array $phpMails = [];        // sendPhpMail()
    public array $files = [];
    public ?PDO $pdo = null;
    public ?object $hb = null;          // hostbillApi()
    public int $pauses = 0;
    public bool $built = false;         // use the built-in versions of the HostBill parts

    protected function makeApi(string $baseUrl, string $token): PanelDnsApiHb { return new WorldApi($baseUrl, $token, PanelDnsApiHb::MODE_RESELLER, $this->logApiCall(...)); }
    protected function hostbillApi(): ?object { return $this->hb ?? parent::hostbillApi(); }
    protected function pause(): void { $this->pauses++; }
    protected function clientDomainRows(int $clientId): ?array { return $this->built ? parent::clientDomainRows($clientId) : $this->domains; }
    protected function serviceContext(array $row): ?array { return $this->built ? parent::serviceContext($row) : ($this->contexts[$row['id']] ?? null); }
    protected function saveServiceFields(int $serviceId, array $changes): bool
    {
        if ($this->built || !$this->canSave) return $this->built ? parent::saveServiceFields($serviceId, $changes) : false;
        $this->saved[$serviceId] = $changes;
        return true;
    }
    protected function sendMail(string $to, string $subject, string $text): bool
    {
        if ($this->builtMail) return parent::sendMail($to, $subject, $text);
        $this->mails[] = [$to, $subject, $text];
        return $this->mailWorks;
    }
    protected function sendPhpMail(string $to, string $subject, string $text): bool { $this->phpMails[] = [$to, $subject, $text]; return true; }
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
