<?php

/**
 * The parts HostBill calls: the customer's page, the staff panel, the daily task, events, and
 * HostBill's own API. Run: php tests/hostbill-test.php (exit code 0 = passed).
 *
 * The classes and data below have the shapes HostBill documents; each names its source. They are
 * not HostBill: nothing here proves that a real HostBill does the same.
 *
 * The admin and cron controllers have the same class name, as HostBill wants, so the daily task
 * is tested in a process of its own, and so are the cases where HostBill lacks something.
 */

$part = $argv[1] ?? 'all';
if ($part === 'all') {
    $failedParts = 0;
    foreach (['main', 'cron', 'other-observer', 'no-hostbill'] as $name) {
        echo "\n== {$name}\n";
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . " {$name}", $exit);
        $failedParts += $exit === 0 ? 0 : 1;
    }
    exit($failedParts === 0 ? 0 : 1);
}

const MODULE_DIR = __DIR__ . '/../modules/servers/paneldns';

// ── HostBill, as documented ──────────────────────────────────────────────────

if ($part === 'main' || $part === 'cron') {
    // https://hooks.hostbillapp.com/: `implements Observer`, with no methods it asks for.
    interface Observer {}
}
if ($part === 'other-observer') {
    interface Observer { public function somethingElse(); }
}
if ($part !== 'no-hostbill') {
    class HostingWidget {}

    class HBController
    {
        public $template;
        public $authorization;
    }

    /** https://api2.hostbillapp.com/local.html: `$api = new ApiWrapper(); $api->getClientDomains(['id' => $ID]);` */
    class ApiWrapper
    {
        /** call => answer, or a function of the parameters. */
        public static array $answers = [];
        /** @var list<array{0:string, 1:array}> */
        public static array $calls = [];

        public function getClientDomains($p) { return $this->answer('getClientDomains', $p); }
        public function getDomainDetails($p) { return $this->answer('getDomainDetails', $p); }
        public function getClientDetails($p) { return $this->answer('getClientDetails', $p); }
        public function getAccountDetails($p) { return $this->answer('getAccountDetails', $p); }
        public function getServerDetails($p) { return $this->answer('getServerDetails', $p); }
        public function sendMessage($p) { return $this->answer('sendMessage', $p); }

        private function answer(string $call, $p)
        {
            self::$calls[] = [$call, $p];
            $answer = self::$answers[$call] ?? ['success' => false];
            return $answer instanceof Closure ? $answer($p) : $answer;
        }

        public static function called(string $call): array
        {
            return array_column(array_filter(self::$calls, static fn (array $c): bool => $c[0] === $call), 1);
        }
    }
}

require __DIR__ . '/support.php';

/** HostBill's $this->template, with the two methods the guide names. */
final class Template
{
    public array $vars = [];
    public ?array $rendered = null;

    public function assign($name, $value) { $this->vars[$name] = $value; }
    public function render($file, $vars = [], $frame = false) { $this->rendered = [$file, $frame]; $this->vars = $vars + $this->vars; }
    public function html(string $file): string { return smarty((string) file_get_contents($file), $this->vars); }
}

/** Enough Smarty for the module's templates: foreach, if/else, {$a.b} and |escape. */
function smarty(string $tpl, array $vars): string
{
    $value = static function (string $path) use (&$vars) {
        $at = $vars;
        foreach (explode('.', $path) as $key) $at = is_array($at) ? ($at[$key] ?? null) : null;
        return $at;
    };
    if (preg_match('/^(.*?)\{(foreach from=\$([\w.]+) item=(\w+)|if \$([\w.]+))\}(.*)$/s', $tpl, $m) === 1) {
        $tag   = str_starts_with($m[2], 'foreach') ? 'foreach' : 'if';
        $depth = 1;
        $else  = null;
        preg_match_all('/\{(\/?)' . $tag . '\b[^}]*\}|\{else\}/', $m[6], $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($tags as $t) {
            if ($t[0][0] === '{else}') { if ($depth === 1 && $tag === 'if') $else = $t[0][1]; continue; }
            $depth += $t[1][0] === '/' ? -1 : 1;
            if ($depth === 0) {
                $body = substr($m[6], 0, $t[0][1]);
                $rest = substr($m[6], $t[0][1] + strlen($t[0][0]));
                break;
            }
        }
        if ($depth !== 0) throw new LogicException("unclosed {$tag}");
        $out = smarty($m[1], $vars);
        if ($tag === 'foreach') {
            foreach ($value($m[3]) ?: [] as $item) $out .= smarty($body, [$m[4] => $item] + $vars);
        } else {
            $yes  = $else === null ? $body : substr($body, 0, $else);
            $no   = $else === null ? '' : substr($body, $else + 6);
            $out .= smarty($value($m[5]) ? $yes : $no, $vars);
        }
        return $out . smarty($rest, $vars);
    }
    return (string) preg_replace_callback('/\{([^}\s][^}]*)\}/', static function (array $m) use ($value): string {
        if (preg_match('/^\$([\w.]+)(\|escape)?$/', $m[1], $v) !== 1) throw new LogicException("not in this Smarty: {$m[0]}");
        $text = (string) $value($v[1]);
        return isset($v[2]) ? htmlspecialchars($text, ENT_QUOTES, 'UTF-8') : $text;
    }, $tpl);
}

/** One getAccountDetails answer: https://api2.hostbillapp.com/accounts/getAccountDetails.html */
function account(array $row, array $options = []): array
{
    return ['success' => true, 'call' => 'getAccountDetails', 'details' => [
        'id' => (string) $row['id'], 'client_id' => (string) $row['client_id'], 'product_id' => '6727', 'domain' => $row['domain'],
        'server_id' => (string) $row['server_id'], 'status' => $row['status'], 'username' => 'gogoglgc', 'password' => 'service-password-secret',
        'rootpassword' => 'root-password-secret', 'date_terminated' => $row['date_terminated'], 'extra_details' => json_decode($row['extra_details'], true),
        'module' => '120', 'mod' => 'PanelDNS', 'firstname' => 'Ann', 'lastname' => 'Bell', 'companyname' => '',
        'options' => $options + ['option1' => '5', 'option2' => '100', 'option3' => '1', 'option9' => '1', 'option10' => '0', 'option14' => '0'],
    ]];
}

/** One row of getClientDomains: https://api2.hostbillapp.com/clients/getClientDomains.html */
function domainRow(int $id, string $name, string $status = 'Active', int $client = 5): array
{
    return ['id' => (string) $id, 'name' => $name, 'cid' => (string) $client, 'status' => $status, 'type' => 'Register', 'module' => 'NetEarthOne'];
}

/**
 * The module as HostBill makes it for an event, the daily task or a controller: no service, no
 * connect(). Server 3 and 4 use it, server 8 uses another module.
 *
 * @return array{0: TestModule, 1: World}
 */
function plainModule(array $rows, array $options = []): array
{
    static $n = 5000;
    $n++;
    [$m, $w] = service(['rows' => $rows]);
    $pdo = $m->pdo;
    // https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/4228874241
    $pdo->exec('CREATE TABLE hb_servers (id INTEGER, default_module INTEGER); CREATE TABLE hb_modules_configuration (id INTEGER, filename TEXT);'
        . " INSERT INTO hb_modules_configuration VALUES (120, 'class.paneldns.php'), (9, 'class.cpanel2.php'); INSERT INTO hb_servers VALUES (3, 120), (4, 120), (8, 9)");
    $m = new TestModule();
    $m->built = true;
    $m->put('db', $pdo);
    $m->pdo = $pdo;
    $m->builtMail = true;
    if (class_exists('ApiWrapper')) {
        ApiWrapper::$calls   = [];
        ApiWrapper::$answers = [
            // https://api2.hostbillapp.com/apps/getServerDetails.html: `host` and `hash`.
            'getServerDetails'  => static fn (array $p): array => ['success' => true, 'server' => ['id' => (string) $p['id'], 'name' => 'DNS', 'username' => '',
                'password' => '', 'ip' => '', 'host' => 'dns.example.com', 'hash' => "{$n}{$p['id']}|pdns_secret{$n}{$p['id']}", 'secure' => '1', 'default_module' => '120']],
            'getAccountDetails' => static function (array $p) use ($rows, $options): array {
                foreach ($rows as $r) if ($r['id'] === $p['id']) return account($r, $options);
                return ['success' => false];
            },
            'getClientDetails'  => ['success' => true, 'client' => ['id' => '5', 'email' => 'client@example.com', 'firstname' => 'Ann', 'lastname' => 'Bell', 'password' => 'client-hash-secret', 'cardnum' => null]],
            'sendMessage'       => ['success' => true, 'sent' => true],
        ];
    }
    return [$m, $w];
}

/** getClientDomains with these rows on one page, as in https://api2.hostbillapp.com/remote.html. */
function clientDomains(array $rows): void
{
    ApiWrapper::$answers['getClientDomains'] = ['success' => true, 'domains' => $rows,
        'sorter' => ['perpage' => 25, 'totalpages' => 1, 'sorterrecords' => count($rows), 'sorterpage' => 1]];
}

/** None of these is in the text. */
function hasNone(string $text, string ...$parts): bool
{
    foreach ($parts as $part) {
        if (str_contains($text, $part)) return false;
    }
    return true;
}

function finish(): never
{
    global $failed, $logFile;
    $log = (string) file_get_contents($logFile);
    check('no password, token or sign-in link is in the error log', preg_match('/secret|sso\/abc/', $log) === 0);
    session_destroy();
    @unlink($logFile);
    echo $failed === 0 ? "All passed.\n" : "{$failed} failed.\n";
    exit($failed === 0 ? 0 : 1);
}

$mine = static fn (array $more = []): array => row(7, ['option5' => '42'], $more);

// ── The daily task ───────────────────────────────────────────────────────────

if ($part === 'cron') {
    require MODULE_DIR . '/cron/class.paneldns_controller.php';
    $run = static function ($module) {
        $c = new paneldns_controller();
        $c->module = $module;
        return $c->call_Daily();
    };
    check('the cron controller is one HostBill can load', is_subclass_of('paneldns_controller', 'HBController'));

    $past  = static fn (int $id, int $server, string $sub): array => row($id, ['option5' => $sub, 'option6' => date('Y-m-d', strtotime('-1 day'))],
        ['server_id' => $server, 'status' => 'Terminated', 'date_terminated' => date('Y-m-d', strtotime('-9 days'))]);
    [$m, $w] = plainModule([$mine(), $past(30, 3, '43'), $past(31, 4, '44'), $past(32, 8, '45')]);
    foreach ([43, 44, 45] as $id) $w->subs[$id] = ['id' => $id, 'status' => 'suspended'];
    $text = $run($m);
    check('call_Daily() returns text for the staff email, for each server of this module', is_string($text) && has($text, 'server #3', 'server #4', '1 due, 1 deleted, 0 kept') && !has($text, 'server #8'));
    check('it deletes what is due on its own servers only', $w->changes() === ['DELETE /api/v1/sub-clients/43', 'DELETE /api/v1/sub-clients/44']);
    check('it asks HostBill for each server by its number', ApiWrapper::called('getServerDetails') === [['id' => 3], ['id' => 4]]);
    check('and the text has no token', !has($text, 'secret'));

    [$m, $w] = plainModule([$mine(), $past(31, 4, '44')]);
    $w->subs[44] = ['id' => 44, 'status' => 'suspended'];
    $working = ApiWrapper::$answers['getServerDetails'];
    ApiWrapper::$answers['getServerDetails'] = static fn (array $p) => $p['id'] === 3 ? throw new RuntimeException('server secret') : $working($p);
    $text = $run($m);
    check('one server that cannot be read does not stop the others', has($text, "server #3:\nNo connection", "server #4:\nDelayed deletion: 1 due, 1 deleted") && !has($text, 'secret'));

    [$m, $w] = plainModule([$past(30, 3, '42')]);
    $m->pdo->exec('DROP TABLE hb_servers');
    check('without the server list nothing is done, and it says so', has($run($m), 'could not be read, so nothing was done') && $w->calls === []);
    [$m, $w] = plainModule([$past(30, 3, '42')]);
    $m->pdo->exec('DROP TABLE hb_accounts');
    check('without the services nothing is deleted, and it says so', has($run($m), 'nothing was deleted') && $w->changes() === []);
    [$m] = plainModule([]);
    $m->pdo->exec('DELETE FROM hb_servers');
    check('no server is not an error', $run($m) === 'PanelDNS: no server uses this module.');
    check('without the module it says so', has($run(null), 'could not run') && has($run(new stdClass()), 'could not run'));
    check('an error in the module does not reach HostBill', has($run(new class { public function dailyReport() { throw new Error('secret'); } }), 'could not run'));
    finish();
}

// ── A HostBill that lacks something ──────────────────────────────────────────

if ($part === 'other-observer') {
    check('an Observer with methods this module does not know does not stop it from loading', !paneldns::hasEvents());
    [$m] = plainModule([$mine()]);
    clientDomains([]);
    check('and the staff panel says events are missing', has($m->forService(7)->adminDetails()['Not available'], 'does not send events'));
    finish();
}

if ($part === 'no-hostbill') {
    foreach (['admin/class.paneldns_controller.php', 'cron/class.paneldns_controller.php', 'widgets/dns_manager/widget.dns_manager.php'] as $file) {
        ob_start();
        require MODULE_DIR . '/' . $file;
        check("opened without HostBill, it does and shows nothing: {$file}", ob_get_clean() === '' && !class_exists('paneldns_controller', false) && !class_exists('widget_dns_manager', false));
    }
    check('the module loads without Observer', !paneldns::hasEvents());
    [$m, $w] = plainModule([$mine()], ['option10' => '1']);
    $m->after_domainregister(['id' => 27, 'name' => 'new.example']);
    $m->after_domainexpire(['id' => 27, 'name' => 'mine.example', 'status' => 'Expired']);
    $m->after_clientedit(['previous' => [], 'new' => ['id' => 5, 'firstname' => 'New']]);
    check('without ApiWrapper events change nothing and do not fail', $w->changes() === []);
    check('no service is loaded', $m->forService(7) === null);
    check('the daily report says there is no connection', has($m->dailyReport(), 'No connection: HostBill did not give the settings'));
    [$m] = service();
    $m->built = true;
    check('Test Connection still works, and says what is missing', $m->testConnection() && has($m->said(), 'does not let modules use its API', 'does not send events'));
    [$m] = service();
    $m->builtMail = true;
    $m->resendWelcome();
    check('the welcome email goes through PHP', count($m->phpMails) === 1 && $m->errors === []);
    finish();
}

// ── The customer's page ──────────────────────────────────────────────────────

require MODULE_DIR . '/widgets/dns_manager/widget.dns_manager.php';
require MODULE_DIR . '/admin/class.paneldns_controller.php';

$widget = new widget_dns_manager();
check('the widget has the names HostBill asks for', $widget instanceof HostingWidget && preg_match('/^[a-z_]+$/', basename(MODULE_DIR . '/widgets/dns_manager')) === 1
    && is_file(MODULE_DIR . '/widgets/dns_manager/widget.dns_manager.php') && (new ReflectionMethod($widget, 'clientFunction'))->getParameters()[0]->isPassedByReference());
$shown = (new ReflectionClass($widget))->getDefaultProperties();
check('and a name and description, the customer\'s without PanelDNS', $shown['widgetfullname'] === 'DNS Manager' && $shown['description'] !== '');
foreach (['big' => 24, 'small' => 16] as $icon => $size) {
    check("{$icon}.png is there, as in HostBill's sample", (getimagesize(MODULE_DIR . "/widgets/dns_manager/{$icon}.png")[0] ?? 0) === $size);
}

$_SERVER['REQUEST_URI'] = '/clientarea/services/dns/7/?widget=dns_manager&id=7';
[$m, $w] = service();
$_GET = ['pdns' => 'zone-delete', 'zone' => '1'];
$page = $widget->clientFunction($m);
check('clientFunction() returns the DNS manager as text', is_string($page) && has($page, 'mine.example', 'widget=dns_manager') && hasNone($page, 'theirs.example', 'PanelDNS'));
$_POST = ['pdns_action' => 'do-zone-delete', 'zone_id' => '1', 'csrf' => 'wrong'];
$widget->clientFunction($m);
check('a form without its token changes nothing', $w->changes() === []);
$_POST['csrf'] = $_SESSION['paneldns_csrf_7'] ?? '';
$widget->clientFunction($m);
check('a form with it is carried out', $w->changes() === ['DELETE /api/v1/zones/1']);

$_GET = ['pdns' => 'zones', 'id' => '7', 'service' => '7', 'account_id' => '7'];
$_POST = [];
[$m, $w] = plainModule([$mine()]);
$page = $widget->clientFunction($m);
check('a module without a service shows an error and never takes the number from the address', has($page, 'alert-danger') && $w->calls === [] && ApiWrapper::$calls === []);
[$m, $w] = plainModule([$mine()]);
$m->put('account_details', ['id' => 7, 'client_id' => 5, 'server_id' => 3, 'status' => 'Active']);
$m->put('details', ['option5' => ['value' => '42']]);
check('a service HostBill did not connect is connected with its server\'s settings', has($widget->clientFunction($m), 'mine.example') && ApiWrapper::called('getServerDetails') === [['id' => 3]]);
[$m, $w] = service(['fields' => ['option5' => '']]);
$m->put('account_details', []);
check('a connected module without a service shows an error, not "being set up"', has($widget->clientFunction($m), 'alert-danger') && $w->calls === []);
$none = null;
$bad  = new class { public function clientArea() { throw new Error('secret'); } };
check('no module, or an error in it, shows a plain message', has($widget->clientFunction($none), 'not available right now') && has($widget->clientFunction($bad), 'not available right now') && !has($widget->clientFunction($bad), 'secret'));
$_GET = [];

// ── The client's own domains ─────────────────────────────────────────────────

/** ownDomains() with these pages. */
$own = static function (array $pages): ?array {
    [$m] = service();
    $m->built = true;
    ApiWrapper::$calls = [];
    ApiWrapper::$answers['getClientDomains'] = static fn (array $p) => $pages[$p['page']] ?? $pages['more'] ?? ['success' => true, 'domains' => []];
    return (new ReflectionMethod('paneldns', 'ownDomains'))->invoke($m);
};
$sorted = static fn (array $rows, int $pages, int $total): array => ['success' => true, 'domains' => $rows, 'sorter' => ['perpage' => 2, 'totalpages' => $pages, 'sorterrecords' => $total, 'sorterpage' => 1]];
$list   = [$sorted([domainRow(1, 'a.example'), domainRow(2, 'b.example', 'Expired')], 2, 3), $sorted([domainRow(3, 'C.example')], 2, 3)];
check('every page of getClientDomains is read, from page 0, and only active domains count', $own($list) === ['a.example', 'c.example']
    && ApiWrapper::called('getClientDomains') === [['id' => 5, 'page' => 0], ['id' => 5, 'page' => 1]]);
check('a domain of another client does not count', $own([$sorted([domainRow(1, 'a.example', 'Active', 6)], 1, 1)]) === []);
check('a client without domains has none', $own([$sorted([], 0, 0)]) === []);
check('without page numbers it reads until nothing new comes', $own([['success' => true, 'domains' => [domainRow(1, 'a.example')]], ['success' => true, 'domains' => [domainRow(2, 'b.example')]]]) === ['a.example', 'b.example']);
check('and stops when every page is the same', $own(['more' => ['success' => true, 'domains' => [domainRow(1, 'a.example')]]]) === ['a.example'] && count(ApiWrapper::$calls) === 2);
foreach ([
    'a page fails'               => [$list[0], ['success' => false]],
    'the total does not match'   => [$sorted([domainRow(1, 'a.example')], 1, 2)],
    'HostBill does not say success' => [['domains' => [domainRow(1, 'a.example')]]],
    'a row has no ID'            => [$sorted([['name' => 'a.example', 'cid' => '5', 'status' => 'Active']], 1, 1)],
    'the answer is not a list'   => [['success' => true, 'domains' => 'a.example']],
    'HostBill gives nothing'     => ['more' => 'x'],
] as $what => $pages) {
    check("the list counts as unreadable when {$what}", $own($pages) === null);
}
[$m, $w] = service();
$m->built = true;
clientDomains([domainRow(1, 'fresh.example'), domainRow(2, 'old.example', 'Expired')]);
submit($m, ['pdns_action' => 'do-zone-create', 'name' => 'old.example', 'domain' => 'old.example']);
check('a customer cannot add a domain that is not active in their account', $w->changes() === []);
check('the domain of an order is added when it is the client\'s own', (function () {
    [$m, $w] = service(['fields' => ['option5' => ''], 'account' => ['domain' => 'fresh.example'], 'options' => ['option3' => '0']]);
    $m->built = true;
    clientDomains([domainRow(1, 'fresh.example')]);
    return $m->Create() && ($w->body('POST', '/api/v1/zones')['name'] ?? '') === 'fresh.example';
})());

// ── Email through HostBill ───────────────────────────────────────────────────

[$m] = service();
$m->builtMail = true;
ApiWrapper::$calls   = [];
ApiWrapper::$answers['sendMessage'] = ['success' => true, 'sent' => true];
$m->resendWelcome();
$sent = ApiWrapper::called('sendMessage');
check('the welcome email goes through HostBill\'s sendMessage', count($sent) === 1 && array_keys($sent[0]) === ['to', 'subject', 'body'] && $sent[0]['to'] === 'client@example.com'
    && has($sent[0]['body'], 'Hello Ann') && $m->phpMails === [] && $m->errors === []);
foreach (['not sent' => ['success' => true, 'sent' => false], 'refused' => ['success' => false], 'an error' => static fn () => throw new RuntimeException('secret')] as $what => $answer) {
    [$m] = service();
    $m->builtMail = true;
    ApiWrapper::$answers['sendMessage'] = $answer;
    check("when HostBill does not send it, staff are told and it is not sent twice: {$what}", !$m->resendWelcome() && has($m->said(), 'not sent') && $m->phpMails === []);
}

// ── Staff ────────────────────────────────────────────────────────────────────

/** @return array{0: paneldns_controller, 1: Template} */
$admin = static function ($module): array {
    $c = new paneldns_controller();
    $c->module   = $module;
    $c->template = new Template();
    return [$c, $c->template];
};
/** accountdetails() with the documented parameters. */
$open = static fn ($c, int $id = 7) => $c->accountdetails(['cmd' => 'accounts', 'action' => 'edit', 'id' => (string) $id,
    'account' => ['id' => (string) $id, 'client_id' => '5', 'server_id' => '3', 'status' => 'Active', 'extra_details' => ['option5' => '42']]]);
/** The actions page. */
$visit = static function ($module, int $id, ?array $post = null) use ($admin): string {
    [$c, $t] = $admin($module);
    $_GET    = ['cmd' => 'paneldns', 'action' => 'paneldns_service', 'id' => (string) $id];
    $_POST   = $post ?? [];
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    $c->paneldns_service($_GET + $_POST);
    if ($t->rendered === null || $t->rendered[1] !== true) throw new LogicException('no page');
    return $t->html($t->rendered[0]);
};

[$m, $w] = plainModule([$mine()]);
$w->subs[42]['email'] = '<b>x</b>@example.com';
[$c, $t] = $admin($m);
$open($c);
$panel = $t->html($t->vars['custom_template']);
check('accountdetails() gives HostBill a custom_template that exists', is_subclass_of($c, 'HBController') && is_file($t->vars['custom_template']) && $t->rendered === null);
check('the panel shows the account, escaped', has($panel, 'Sub-client ID', 'Sub-client ID 42<', 'mine.example', '&lt;b&gt;x&lt;/b&gt;') && !has($panel, '<b>') && has($panel, '<progress max="5"', 'data-s="ok">Active<'));
check('with the style of the customer\'s pages', has($panel, '<style>' . file_get_contents(MODULE_DIR . '/templates/dns.css') . '</style>'));
check('and links to the actions, with no form inside HostBill\'s own', has($panel, 'href="?cmd=paneldns&amp;action=paneldns_service&amp;id=7"') && hasNone($panel, '<form', '<button', '<input'));
check('it shows no password', !has($panel, 'secret'));
check('opening the service changes nothing', $w->changes() === []);

$page  = $visit($m, 7);
$token = $_SESSION['paneldns_staff'][7];
check('the actions page has the five actions and the token', substr_count($page, '<form method="post"') === 5 && has($page, 'value="login"', 'value="resync"', 'value="welcome"', 'value="bulk"', 'value="grace"', $token, 'action=edit&amp;id=7'));
$say = static fn (string $action, array $more = []): array => $more + ['paneldns_action' => $action, 'paneldns_token' => $token];

check('Resync Status shows the answer', has($visit($m, 7, $say('resync')), 'sub-client #42 is active, with 1 domains'));
$page = $visit($m, 7, $say('welcome'));
check('Resend Welcome Email sends to the client\'s address in HostBill', array_column(ApiWrapper::called('sendMessage'), 'to') === ['client@example.com'] && has($page, 'alert-info', 'client@example.com') && !has($page, 'secret'));

[$m, $w] = plainModule([$mine(), row(8), row(9, [], ['server_id' => 8]),
    row(30, ['option5' => '43', 'option6' => date('Y-m-d')], ['status' => 'Terminated', 'date_terminated' => date('Y-m-d', strtotime('-3 days'))])]);
$w->subs[43] = ['id' => 43, 'status' => 'suspended'];
$_SESSION['paneldns_staff'] = [7 => $token]; // a new module here starts a new session
check('Bulk Sync lists this server\'s services without an account and creates none', has($visit($m, 7, $say('bulk')), 'service #8: run Create on it') && !has($visit($m, 7, $say('bulk')), 'service #9') && $w->changes() === []);
check('a wrong or missing token does nothing', has($visit($m, 7, $say('grace', ['paneldns_token' => 'x'])), 'had expired') && has($visit($m, 7, ['paneldns_action' => 'grace']), 'had expired') && $w->changes() === []);
$visit($m, 7, $say('Terminate'));
$visit($m, 7, $say('moveOldFields'));
$visit($m, 7, ['paneldns_action' => ['grace'], 'paneldns_token' => $token]);
check('nothing else can be called', $w->changes() === []);
$_GET['paneldns_action'] = 'grace';
check('a link does nothing, only the form', hasNone($visit($m, 7), 'Grace Expiry:', 'had expired') && $w->changes() === []);
$w->subs[43] += ['name' => 'O\'Neil <b>', 'email' => 'o@example.com'];
$page = $visit($m, 7, $say('grace'));
check('Show Expired Accounts lists them and deletes nothing', $w->changes() === [] && has($page, '<strong>#30</strong>', '>43<', '>O&#039;Neil &lt;b&gt;, o@example.com<', '>' . date('Y-m-d') . '<', 'value="grace-delete"', 'name="paneldns_services" value="30"', 'Delete 1 account<'));
check('the page has that button only after the list', hasNone($visit($m, 7), 'grace-delete', '<button type="submit" class="btn btn-danger"') && hasNone($visit($m, 7, $say('resync')), 'grace-delete'));
foreach (['no list' => [], 'an empty one' => ['paneldns_services' => ''], 'text' => ['paneldns_services' => '30,x'], 'an array' => ['paneldns_services' => ['30']], 'other services' => ['paneldns_services' => '7,8,31']] as $what => $sent) {
    $visit($m, 7, $say('grace-delete', $sent));
    check("nothing is deleted with {$what}", $w->changes() === []);
}
check('the list needs the token too', has($visit($m, 7, ['paneldns_action' => 'grace-delete', 'paneldns_services' => '30', 'paneldns_token' => 'x']), 'had expired') && $w->changes() === []);
check('confirming the list deletes it', has($visit($m, 7, $say('grace-delete', ['paneldns_services' => '30'])), '1 due, 1 deleted') && $w->changes() === ['DELETE /api/v1/sub-clients/43']);
check('and then the list is empty', has($page = $visit($m, 7, $say('grace')), 'no account on this server can be deleted now') && !has($page, 'grace-delete'));
[$m, $w] = plainModule([$mine(), row(31, ['option5' => '43']),
    row(30, ['option5' => '43', 'option6' => date('Y-m-d')], ['status' => 'Terminated', 'date_terminated' => date('Y-m-d', strtotime('-3 days'))])]);
$w->subs[43] = ['id' => 43, 'status' => 'suspended'];
$_SESSION['paneldns_staff'] = [7 => $token];
check('an account that would be kept is not offered, and the page says why', has($page = $visit($m, 7, $say('grace')), 'will be kept, because service #31 uses the account too') && !has($page, 'grace-delete'));
$page = $visit($m, 7);
check('the page says which actions are for the whole server', strpos($page, 'This service') < strpos($page, 'value="welcome"') && strpos($page, 'value="welcome"') < strpos($page, 'All services on this server') && strpos($page, 'All services on this server') < strpos($page, 'value="bulk"')
    && substr_count($page, 'confirm(') === 1);

[$m, $w] = plainModule([$mine(), row(8, ['option5' => '43'])]);
$_SESSION['paneldns_staff'] = [7 => $token];
$page = $visit($m, 8, $say('resync'));
check('a service this person did not open first is refused', has($page, 'Open the service in HostBill first') && hasNone($page, '<form', 'ub-client ID', 'Account</h3>', '<span class="dnsm-pill"') && $w->calls === [] && ApiWrapper::$calls === []);
[$c, $t] = $admin($m);
$c->authorization = new class { public function get_login_status() { return false; } };
$_GET = ['id' => '7'];
$c->paneldns_service($_GET);
check('and so is someone who is not signed in', has($t->html($t->rendered[0]), 'Open the service in HostBill first') && $w->calls === []);

[$m, $w] = plainModule([row(9, ['option5' => '42'], ['server_id' => 8])]);
[$c, $t] = $admin($m);
$open($c, 9);
check('a service on another module\'s server is not loaded', has($t->html($t->vars['custom_template']), 'did not give the module this service') && $t->vars['paneldns_link'] === '' && !isset($_SESSION['paneldns_staff'][9]) && $w->calls === []);
ApiWrapper::$answers['getAccountDetails'] = static fn () => throw new RuntimeException('secret');
$open($c, 9);
[$c, $t] = $admin(null);
$open($c);
$c->accountdetails(null);
$c->template = null;
$open($c);
check('without the module, or with odd parameters, nothing breaks', has($t->html($t->vars['custom_template']), 'did not give the module'));
[$m] = plainModule([$mine()]);
ApiWrapper::$answers['getAccountDetails'] = static fn () => account(row(8, ['option5' => '43']));
check('an answer about another service is refused', $m->forService(7) === null);
$loose = account(row(7, ['option5' => '42']));
unset($loose['details']['options']['option1']);
ApiWrapper::$answers['getAccountDetails'] = $loose;
check('and one without the product\'s settings', $m->forService(7) === null);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = $_POST = [];

// ── Events ───────────────────────────────────────────────────────────────────

check('the module is an Observer with a method for each event', new paneldns() instanceof Observer && paneldns::hasEvents()
    && array_diff(['after_domainregister', 'after_domaintransfer', 'after_domainexpire', 'after_domaindelete', 'after_clientedit'], get_class_methods('paneldns')) === []);

/** One event about domain 27, which HostBill says belongs to $client. */
$event = static function (string $name, array $payload, array $o = []) use ($mine): array {
    [$m, $w] = plainModule($o['rows'] ?? [$mine()], $o['options'] ?? []);
    ApiWrapper::$answers['getDomainDetails'] = $o['domain'] ?? ['success' => true, 'details' => ['id' => '27', 'client_id' => (string) ($o['client'] ?? 5), 'name' => $payload['name'] ?? '', 'status' => 'Active']];
    clientDomains($o['domains'] ?? []);
    if (isset($o['prepare'])) $o['prepare']($m, $w);
    $m->$name($payload);
    return [$w->changes(), $w, $m];
};
$new = ['id' => 27, 'name' => 'New.Example'];
foreach (['after_domainregister', 'after_domaintransfer'] as $name) {
    [$did, $w] = $event($name, $new);
    check("{$name} adds the domain to its client's account", $did === ['POST /api/v1/zones'] && $w->body('POST', '/api/v1/zones') === ['name' => 'new.example', 'sub_client_id' => 42]);
}
check('HostBill is asked whose the domain is', ApiWrapper::called('getDomainDetails') === [['id' => 27]]);
[$did] = $event('after_domainregister', $new, ['rows' => [$mine(), row(8, ['option5' => '43'])]]);
check('it is added once, also when the client has two services', $did === ['POST /api/v1/zones']);
foreach ([
    'the domain is another client\'s'         => ['client' => 6],
    'HostBill does not know the domain'       => ['domain' => ['success' => false]],
    'the names differ'                        => ['domain' => ['success' => true, 'details' => ['id' => '27', 'client_id' => '5', 'name' => 'other.example']]],
    'the product does not want it'            => ['options' => ['option9' => '0']],
    'the service is suspended'                => ['rows' => [$mine(['status' => 'Suspended'])]],
    'the service is on another module\'s server' => ['rows' => [$mine(['server_id' => 8])]],
    'the service has no account'              => ['rows' => [row(7)]],
    'the servers cannot be read'              => ['prepare' => static fn ($m) => $m->pdo->exec('DROP TABLE hb_servers')],
    'the services cannot be read'             => ['prepare' => static fn ($m) => $m->pdo->exec('DROP TABLE hb_accounts')],
    'HostBill\'s API fails'                   => ['prepare' => static fn () => ApiWrapper::$answers['getDomainDetails'] = static fn () => throw new Error('secret')],
] as $what => $o) {
    check("nothing is added when {$what}", $event('after_domainregister', $new, $o)[0] === []);
}
$gone = ['id' => 27, 'name' => 'mine.example', 'status' => 'Expired'];
$on   = ['options' => ['option10' => '1']];
foreach (['after_domainexpire', 'after_domaindelete'] as $name) {
    check("{$name} removes the domain when the product says so", $event($name, $gone, $on + ['domains' => [domainRow(27, 'mine.example', 'Expired')]])[0] === ['DELETE /api/v1/zones/1']);
    check("{$name} removes nothing by default", $event($name, $gone)[0] === []);
    check("{$name} keeps a domain that is still active", $event($name, $gone, $on + ['domains' => [domainRow(28, 'mine.example')]])[0] === []);
    check("{$name} keeps it when the client's domains cannot be read", $event($name, $gone, $on + ['prepare' => static fn () => ApiWrapper::$answers['getClientDomains'] = ['success' => false]])[0] === []);
    check("{$name} never touches another account's domain", $event($name, ['id' => 27, 'name' => 'theirs.example'], $on)[0] === []);
}
[$m, $w] = plainModule([$mine()]);
foreach (['after_domainregister', 'after_domaintransfer', 'after_domainexpire', 'after_domaindelete', 'after_clientedit'] as $name) {
    foreach ([null, 'text', [], ['id' => []], ['id' => 27, 'name' => ['x']], ['new' => 'x', 'previous' => 1], new stdClass()] as $odd) $m->$name($odd);
}
check('odd events do not fail and change nothing', $w->calls === []);

$ann  = ['id' => 5, 'type' => 'Personal', 'companyname' => '', 'firstname' => 'Ann', 'lastname' => 'Bell', 'email' => 'client@example.com'];
$edit = static function (array $change, array $rows) use ($ann): array {
    [$m, $w] = plainModule($rows);
    $w->subs[43] = ['id' => 43, 'name' => 'Ann Bell'] + $w->subs[42];
    $m->after_clientedit(['previous' => $ann, 'new' => $change + $ann]);
    return [$w->changes(), $w];
};
$all = [$mine(), row(8, ['option5' => '43'], ['status' => 'Suspended']), row(10, ['option5' => '44'], ['status' => 'Terminated']), row(11, ['option5' => '45'], ['client_id' => 6])];
[$did, $w] = $edit(['lastname' => 'Smith', 'email' => 'new@example.com'], $all);
check('after_clientedit sends the new name for each of the client\'s services', $did === ['PATCH /api/v1/sub-clients/42', 'PATCH /api/v1/sub-clients/43']);
check('and never the email', $w->body('PATCH', '/api/v1/sub-clients/42') === ['name' => 'Ann Smith']);
check('a change of anything else sends nothing', $edit(['email' => 'new@example.com'], $all)[0] === [] && ApiWrapper::$calls === []);
finish();
