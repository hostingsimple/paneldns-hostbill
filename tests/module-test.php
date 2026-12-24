<?php

/**
 * Standalone checks: php tests/module-test.php. Needs no HostBill and no Composer, and is
 * not copied into the release ZIP.
 */

class HostingModule
{
    protected $details = [];
    protected $options = [];
    protected $client_data = [];
    protected $account_details = [];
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

// The licence check caches its answer in a file; remove this run's.
@unlink(sys_get_temp_dir() . '/paneldns_hb_cache/paneldns-hb-licence-' . (new FakeApi([]))->identityHash() . '.json');

echo $failed === 0 ? "\nAll passed.\n" : "\n{$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
