<?php

/**
 * Standalone checks of what 2.9.0 added: php tests/features-test.php. See module-test.php for
 * what plays HostBill and PanelDNS here, and what that cannot prove. Exit code 0 = passed.
 */

require __DIR__ . '/support.php';

const MODULE_DIR = __DIR__ . '/../modules/servers/paneldns';

/** What HostBill's API answers, and what it was asked. */
class FakeHostBill
{
    public array $calls = [];
    public array $ns = ['ns1.old.example', 'ns2.old.example'];
    public string $language = 'English';
    /** what domainEdit does: change | wait | refuse */
    public string $edit = 'change';
    public array $domain = [];
    /** service id => options */
    public array $services = [];
    public bool $metered = true;

    public function getClientDetails($p) { return $this->said('getClientDetails', $p, ['client' => ['id' => 5, 'language' => $this->language, 'email' => 'client@example.com']]); }
    public function getDomainDetails($p) { return $this->said('getDomainDetails', $p, ['details' => $this->domain + ['id' => $p['id'], 'client_id' => 5, 'name' => 'mine.example', 'status' => 'Active', 'nameservers' => $this->ns]]); }
    public function domainEdit($p)
    {
        if ($this->edit === 'change') $this->ns = array_values($p['nameservers']);
        return $this->said('domainEdit', $p, [], $this->edit !== 'refuse');
    }
    public function getAccountDetails($p) { return $this->said('getAccountDetails', $p, ['details' => ['id' => $p['id'], 'options' => $this->services[$p['id']] ?? []]]); }
    public function meteredAddUsageBulk($p) { return $this->said('meteredAddUsageBulk', $p, [], $this->metered); }
    private function said(string $call, array $p, array $answer, bool $ok = true): array
    {
        $this->calls[] = [$call, $p];
        return ['success' => $ok] + $answer;
    }
    public function called(string $call): array { return array_column(array_filter($this->calls, static fn ($c) => $c[0] === $call), 1); }
}

/** HostBill's log of a service (see accountLog() in lib/PanelDnsStaffHb.php). */
$hostbillLog = [];
function hbm_log_account($text, $id): void { $GLOBALS['hostbillLog'][] = [$text, $id]; }

$mine = [['id' => 70, 'cid' => 5, 'name' => 'mine.example', 'status' => 'Active']];
/** @return array{0:TestModule, 1:World, 2:FakeHostBill} */
$new = static function (array $o = []) use ($mine): array {
    [$m, $w] = service($o);
    $m->hb = new FakeHostBill();
    $m->domains = $mine;
    PanelDnsLookupHb::$resolver = static fn (string $name, string $type): array => [];
    return [$m, $w, $m->hb];
};
$look = static fn (TestModule $m, string $page, array $more = []): string => (string) preg_replace('~<(style|script)>.*?</\1>~s', '', $m->customerPage(['pdns' => $page, 'zone' => '1'] + $more, []));
$dns  = static function (array $answers): void {
    PanelDnsLookupHb::$resolver = static fn (string $name, string $type): array => $answers["{$name} {$type}"] ?? [];
};
$hidden = static fn (string $page, string $name): string => preg_match('/name="' . $name . '" value="([^"]*)"/', $page, $m) === 1 ? $m[1] : '';

// ── Guided forms, ALIAS and notes ───────────────────────────────────────

[$m, $w] = $new();
submit($m, ['pdns_action' => 'do-record-create', 'zone_id' => '1', 'name' => '_sip._tls', 'type' => 'SRV', 'priority' => '10', 'srv_weight' => '5', 'srv_port' => '5061', 'srv_target' => 'sip.example.com', 'raw_content' => '']);
check('the fields of an SRV record make its value', ($w->body('POST', '/api/v1/zones/1/records')['content'] ?? '') === '5 5061 sip.example.com' && $w->body('POST', '/api/v1/zones/1/records')['priority'] === 10);
[$m, $w] = $new();
$page = submit($m, ['pdns_action' => 'do-record-create', 'zone_id' => '1', 'name' => '_sip._tls', 'type' => 'SRV', 'priority' => '10', 'srv_weight' => '5', 'srv_port' => 'x', 'srv_target' => 'sip.example.com']);
check('a wrong port is refused at its own field, and what was typed is kept', $w->changes() === [] && preg_match('/name="srv_port" value="x"[^>]*aria-invalid="true"/', $page) === 1 && has($page, 'value="sip.example.com"'));
[$m, $w] = $new();
submit($m, ['pdns_action' => 'do-record-create', 'zone_id' => '1', 'name' => '@', 'type' => 'CAA', 'caa_flags' => '0', 'caa_tag' => 'issue', 'caa_value' => 'letsencrypt.org', 'raw_content' => '']);
check('the same for CAA', ($w->body('POST', '/api/v1/zones/1/records')['content'] ?? '') === '0 issue "letsencrypt.org"');
[$m, $w] = $new();
submit($m, ['pdns_action' => 'do-record-create', 'zone_id' => '1', 'name' => '@', 'type' => 'ALIAS', 'content' => 'shops.example.com']);
check('an ALIAS can be added', ($w->body('POST', '/api/v1/zones/1/records')['type'] ?? '') === 'ALIAS');

[$m, $w] = $new();
$w->records[1][11]['comment'] = 'Pays late, do not help';
$w->records[1][15]['comment'] = 'Customer note: our <shop>';
$list = $look($m, 'records');
$edit = $look($m, 'records', ['edit' => '11']);
check('a customer sees their own note, escaped, and never the note of the reseller', has($list, 'our &lt;shop&gt;') && !has($list . $edit, 'Pays late') && !has($edit, 'name="note"'));
submit($m, ['pdns_action' => 'do-record-update', 'zone_id' => '1', 'record_id' => '11', 'name' => 'www', 'type' => 'A', 'content' => '203.0.113.12', 'note' => 'mine now']);
$sent = $w->body('PATCH', '/api/v1/zones/1/records/11');
check('and cannot replace the reseller\'s note', $sent['content'] === '203.0.113.12' && !array_key_exists('comment', $sent));
submit($m, ['pdns_action' => 'do-record-create', 'zone_id' => '1', 'name' => 'a', 'type' => 'A', 'content' => '203.0.113.12', 'note' => 'web server']);
check('a note is marked as the customer\'s', $w->body('POST', '/api/v1/zones/1/records')['comment'] === 'Customer note: web server');

// ── Search and filter ──────────────────────────────────────────────────

[$m, $w] = $new();
check('a short list has no search field', !has($look($m, 'records'), 'name="pdnsq"'));
foreach (range(1, 130) as $i) $w->records[1][1000 + $i] = ['id' => 1000 + $i, 'name' => "host{$i}", 'type' => $i % 2 ? 'A' : 'TXT', 'content' => $i % 2 ? "198.51.100.{$i}" : "text {$i}", 'ttl' => 3600, 'priority' => null];
$page = $look($m, 'records');
check('a long list has one, and shows a hundred records at a time', has($page, 'name="pdnsq"', 'pdnsp=2') && substr_count($page, 'pdns=record-delete&amp;') <= 100);
$page = $look($m, 'records', ['pdnsq' => 'HOST13', 'pdnst' => 'A']);
check('it finds by name and by type', has($page, 'host13<', '198.51.100.13<') && !has($page, 'host130<') && !has($page, 'www<'));
check('what was searched for is escaped', !has($look($m, 'records', ['pdnsq' => '"><b>x']), '"><b>x'));
[$m, $w] = $new();
foreach (range(100, 160) as $i) $w->zones[$i] = ['id' => $i, 'name' => "d{$i}.example", 'sub_client_id' => 42] + $w->zones[1];
$page = $look($m, 'zones', ['pdnsq' => 'd10']);
$ask  = array_values(array_filter($w->calls, static fn ($c) => $c['path'] === '/api/v1/zones' && isset($c['query']['search'])));
check('a domain is searched for in PanelDNS, among this customer\'s domains only', $ask[0]['query'] == ['sub_client_id' => '42', 'search' => 'd10'] && has($page, 'd100.example') && !has($page, 'mine.example<'));
check('the next fifty domains are on the next page', has($look($m, 'zones'), 'pdnsp=2'));

// ── Copy the records a domain has now ───────────────────────────────────

[$m, $w] = $new(['options' => ['option15' => '']]);
$m->domains[] = ['id' => 71, 'cid' => 5, 'name' => 'new.example', 'status' => 'Active'];
$page = submit($m, ['pdns_action' => 'do-zone-create', 'name' => 'new.example']);
check('after a domain is added, the next step is to copy its records', has($page, 'Copy the records of new.example', 'value="do-scan"') && $w->changes() === ['POST /api/v1/zones']);

$found = ['mine.example A' => [['type' => 'A', 'ip' => '198.51.100.7']], 'mine.example MX' => [['type' => 'MX', 'target' => 'mx.old.example', 'pri' => 5]],
    'www.mine.example A' => [['type' => 'A', 'ip' => '203.0.113.10']], 'mine.example TXT' => [['type' => 'TXT', 'txt' => '<script>x</script>']]];
[$m, $w] = $new();
$dns($found);
$page = submit($m, ['pdns_action' => 'do-scan', 'zone_id' => '1']);
check('it shows what the domain has now, escaped, and changes nothing', $w->changes() === [] && has($page, '198.51.100.7', 'mx.old.example', '&lt;script&gt;x') && !has($page, '<script>x'));
preg_match_all('/name="pick\[\]" value="(\w+)"( checked)?/', $page, $picks, PREG_SET_ORDER);
check('a record that is here already cannot be ticked, and one that differs is not ticked', count($picks) === 3 && count(array_filter($picks, static fn ($p) => isset($p[2]))) === 2 && has($page, 'Already here'));
$asked = 0;
PanelDnsLookupHb::$resolver = static function () use (&$asked): array { $asked++; return []; };
submit($m, ['pdns_action' => 'do-scan', 'zone_id' => '1']);
check('the same domain is not looked up again within a minute', $asked === 0);
submit($m, ['pdns_action' => 'do-scan-add', 'zone_id' => '1', 'pick' => ['made-up']]);
submit($m, ['pdns_action' => 'do-scan-add', 'zone_id' => '1', 'pick' => [], 'name' => 'x', 'type' => 'A', 'content' => '192.0.2.1']);
check('only records from the lookup can be added', $w->changes() === []);
$page = submit($m, ['pdns_action' => 'do-scan-add', 'zone_id' => '1', 'pick' => array_column(array_filter($picks, static fn ($p) => isset($p[2])), 1)]);
check('the ticked records are added, and no other', $w->changes() === ['POST /api/v1/zones/1/records', 'POST /api/v1/zones/1/records'] && in_array('198.51.100.7', array_column($w->records[1], 'content'), true) && !in_array('mx.old.example', array_column($w->records[1], 'content'), true));

// What is made here has to be what the owner made: a "*" record answers for every name.
$rowsOf = static fn (array $scan): array => array_map(static fn ($r) => $r['name'] . ' ' . $r['type'] . ' ' . $r['content'], $scan['rows']);
$under  = static fn (string $name): bool => str_ends_with($name, '.mine.example');
PanelDnsLookupHb::$resolver = static fn (string $name, string $type): array => $under($name) && $type === 'CNAME' ? [['type' => 'CNAME', 'target' => 'host.other.example']] : [];
check('a "*" CNAME is copied once, not for each name', $rowsOf(PanelDnsLookupHb::scan('mine.example')) === ['* CNAME host.other.example']);
$turn = 0;
PanelDnsLookupHb::$resolver = static function (string $name, string $type) use ($under, &$turn): array {
    $two = [['type' => 'A', 'ip' => '198.51.100.1'], ['type' => 'A', 'ip' => '198.51.100.2']];
    return $under($name) && $type === 'A' ? ($turn++ % 2 ? array_reverse($two) : $two) : [];
};
check('also when its addresses come in another order each time', count(PanelDnsLookupHb::scan('mine.example')['rows']) === 2);
PanelDnsLookupHb::$resolver = static fn (string $name, string $type): array => $type !== 'TXT' ? [] : ($name === '_dmarc.mine.example' ? [['type' => 'TXT', 'txt' => 'v=DMARC1; p=none']]
    : ($under($name) ? [['type' => 'TXT', 'txt' => 'v=spf1 -all']] : []));
$rows = $rowsOf(PanelDnsLookupHb::scan('mine.example'));
sort($rows);
check('the same for a "*" text, and a text of its own is still found', $rows === ['* TXT v=spf1 -all', '_dmarc TXT v=DMARC1; p=none']);

$dns(['mine.example MX' => array_map(static fn (int $i): array => ['type' => 'MX', 'pri' => $i, 'target' => "mx{$i}.mine.example"], range(1, 4))]);
check('there are enough lookups for four mail servers of the domain itself', PanelDnsLookupHb::scan('mine.example')['complete']);

[$m, $w] = $new();
$dns(['mine.example TXT' => array_map(static fn (int $i): array => ['type' => 'TXT', 'txt' => "text-{$i}"], range(1, 45))]);
preg_match_all('/name="pick\[\]" value="(\w+)"/', submit($m, ['pdns_action' => 'do-scan', 'zone_id' => '1']), $all);
$page = submit($m, ['pdns_action' => 'do-scan-add', 'zone_id' => '1', 'pick' => $all[1]]);
check('at most 20 records are added at a time, and the page says how many are left', count($all[1]) === 45 && count($w->changes()) === 20 && has($page, PanelDnsLangHb::t('not_tried', ['count' => 25])));

// ── Google Workspace and Microsoft 365 ─────────────────────────────────

[$m, $w] = $new();
$page = $look($m, 'email', ['pdnsmail' => 'google']);
$plan = $hidden($page, 'plan');
check('email setup shows every change first', $w->changes() === [] && has($page, 'smtp.google.com', 'v=spf1 include:_spf.google.com ~all', 'mail.mine.example', 'name="replace_ok"') && $plan !== '');
submit($m, ['pdns_action' => 'do-email', 'zone_id' => '1', 'pdnsmail' => 'google', 'plan' => $plan]);
check('old mail records are deleted only when that was ticked', $w->changes() === []);
$w->records[1][16] = ['id' => 16, 'name' => '@', 'type' => 'TXT', 'content' => 'v=spf1 include:other.example ~all', 'ttl' => 3600, 'priority' => null];
submit($m, ['pdns_action' => 'do-email', 'zone_id' => '1', 'pdnsmail' => 'google', 'plan' => $plan, 'replace_ok' => '1']);
check('and nothing is done when the records changed since they were shown', $w->changes() === []);
unset($w->records[1][16]);
submit($m, ['pdns_action' => 'do-email', 'zone_id' => '1', 'pdnsmail' => 'google', 'plan' => $plan, 'replace_ok' => '1']);
$mx = array_values(array_filter($w->records[1], static fn ($r) => $r['type'] === 'MX'));
check('then the domain has Google\'s mail server only, and the other records', count($mx) === 1 && $mx[0]['content'] === 'smtp.google.com' && isset($w->records[1][11], $w->records[1][13], $w->records[1][15]));
check('an SPF record that has the service as "neutral" gets a plain one in its place', PanelDnsEmailSetupHb::mergeSpf('v=spf1 ?include:_spf.google.com ~all', 'include:_spf.google.com') === 'v=spf1 include:_spf.google.com ~all');
check('Microsoft 365 needs the customer\'s own mail server name', has($look($m, 'email', ['pdnsmail' => 'microsoft', 'pdnsmx' => 'evil.example']), 'alert-danger') && has($look($m, 'email', ['pdnsmail' => 'microsoft', 'pdnsmx' => 'mine-example.mail.protection.outlook.com']), 'spf.protection.outlook.com'));

// ── Change the nameservers ──────────────────────────────────────────────

$on = ['options' => ['option18' => '1']];
[$m, $w, $hb] = $new();
$page = $look($m, 'nameservers');
check('unless the product allows it, the page says how to change them by hand', has($page, 'ns1.zone.example') && !has($page, 'do-nameservers') && $hb->called('getDomainDetails') === []);
submit($m, ['pdns_action' => 'do-nameservers', 'zone_id' => '1', 'plan' => 'x', 'ds_ok' => '1']);
check('and the server refuses it too', $hb->called('domainEdit') === []);
[$m, $w, $hb] = $new($on);
$page = $look($m, 'nameservers');
$plan = $hidden($page, 'plan');
check('allowed, it shows the nameservers now and after', has($page, 'ns1.old.example', 'ns1.zone.example', 'value="do-nameservers"', 'name="ds_ok"') && $plan !== '');
$change = static fn (TestModule $m, string $plan, array $more = ['ds_ok' => '1']): string => submit($m, ['pdns_action' => 'do-nameservers', 'zone_id' => '1', 'plan' => $plan] + $more);
$change($m, $plan, []);
check('DNSSEC has to be confirmed', $hb->called('domainEdit') === []);
$hb->ns = ['ns7.other.example', 'ns8.other.example'];
$change($m, $plan);
check('nothing is changed when they are no longer what was shown', $hb->called('domainEdit') === []);
$hb->ns = ['ns1.old.example', 'ns2.old.example'];
$page = $change($m, $plan);
check('HostBill is asked to change this domain to our nameservers', $hb->called('domainEdit') === [['id' => 70, 'nameservers' => ['ns1.zone.example', 'ns2.zone.example']]] && has($page, 'alert-success'));
[$m, $w, $hb] = $new($on);
$hb->edit = 'wait';
$page = $change($m, $hidden($look($m, 'nameservers'), 'plan'));
check('it is not called done until HostBill shows it', count($hb->called('domainEdit')) === 1 && has($page, 'The change was sent') && !has($page, 'data-dnsm-message class="alert alert-success"'));
[$m, $w, $hb] = $new($on);
$hb->edit = 'refuse';
check('a refusal is an error', has($change($m, $hidden($look($m, 'nameservers'), 'plan')), 'data-dnsm-message class="alert alert-danger"'));
foreach (['another client\'s domain' => [['client_id' => 6], null], 'a domain with another name' => [['name' => 'other.example'], null], 'an expired domain' => [['status' => 'Expired'], null],
    'a domain not bought here' => [[], []], 'a list that cannot be read' => [[], false]] as $what => [$domain, $rows]) {
    [$m, $w, $hb] = $new($on);
    $hb->domain = $domain;
    if ($rows !== null) $m->domains = $rows === false ? null : $rows;
    check("no change is offered for {$what}", !has($look($m, 'nameservers'), 'do-nameservers'));
}
[$m, $w] = $new();
$dns(['mine.example NS' => [['type' => 'NS', 'target' => 'NS1.zone.example'], ['type' => 'NS', 'target' => 'ns2.zone.example.']]]);
check('the check says that the domain points here', has(submit($m, ['pdns_action' => 'do-ns-check', 'zone_id' => '1']), 'dnsm-verdict" data-s="ok"'));

// ── History and undo ───────────────────────────────────────────────────

$changes = [['id' => 900, 'at' => '2026-12-24T10:00:00Z', 'action' => 'record.updated', 'type' => 'A', 'name' => 'www', 'made_by' => 'you', 'can_undo' => true,
    'before' => ['name' => 'www', 'type' => 'A', 'content' => '203.0.113.9', 'ttl' => 3600], 'after' => ['name' => 'www', 'type' => 'A', 'content' => '203.0.113.10', 'ttl' => 3600]],
    ['id' => 899, 'at' => '2026-12-23T10:00:00Z', 'action' => 'record.created', 'type' => 'TXT', 'name' => '@', 'made_by' => 'provider', 'can_undo' => false, 'undo_blocked' => 'changed_since', 'before' => null,
        'after' => ['name' => '@', 'type' => 'TXT', 'content' => '<i>x', 'ttl' => 3600]]];
[$m, $w] = $new();
$w->history[1] = $changes;
$page = $look($m, 'history');
check('the history shows each change, escaped, and an Undo only where it can be undone', has($page, '203.0.113.9', '203.0.113.10', '&lt;i&gt;x', 'name="change_id" value="900"') && !has($page, 'value="899"') && !has($page, '<i>x'));
$page = submit($m, ['pdns_action' => 'do-undo', 'zone_id' => '1', 'change_id' => '900']);
check('Undo undoes that change of that domain', $w->changes() === ['POST /api/v1/zones/1/changes/900/undo'] && has($page, 'alert-success'));
$w->set['POST /api/v1/zones/1/changes/900/undo'] = [409, ['ok' => false, 'error' => 'internal: row 17', 'reason' => 'changed_since']];
$page = submit($m, ['pdns_action' => 'do-undo', 'zone_id' => '1', 'change_id' => '900']);
check('a refusal says why in plain words', has($page, 'alert-danger', PanelDnsLangHb::t('undo_changed_since')) && !has($page, 'row 17'));
[$m, $w] = $new();
$w->set['GET /api/v1/zones/1/changes'] = [404, ['ok' => false, 'error' => 'Not found.']];
check('without history in PanelDNS there is no such tab', !has($look($m, 'records'), 'pdns=history'));

// ── Web redirects ──────────────────────────────────────────────────────

[$m, $w] = $new();
check('without redirects in the plan there is no such tab', !has($look($m, 'records'), 'pdns=redirects'));
$redirect = static fn (int $id, int $zone, string $host): array => ['id' => $id, 'zone_id' => $zone, 'hostname' => $host, 'target_url' => 'https://www.example.net/', 'status_code' => 301, 'mode' => 'redirect', 'enabled' => true, 'keep_path' => true, 'keep_query' => false, 'records_managed' => true, 'status' => ['ok' => true, 'checks' => ['secret-target.internal']]];
[$m, $w] = $new();
$w->redirects = [1 => $redirect(1, 1, 'old.mine.example'), 2 => $redirect(2, 9, 'old.theirs.example')];
$w->set['GET /api/v1/url-redirects'] = [200, ['ok' => true, 'data' => array_values($w->redirects), 'meta' => ['total' => 2]]];
$page = $look($m, 'redirects');
check('only the redirects of this domain are shown, also when PanelDNS sends more', has($page, 'https://www.example.net/', 'redirect=1') && !has($page, 'theirs.example') && !has($page, 'secret-target'));
unset($w->set['GET /api/v1/url-redirects']);
submit($m, ['pdns_action' => 'do-redirect-create', 'zone_id' => '1', 'name' => 'promo', 'target' => 'example.net/sale', 'code' => '302', 'keep_path' => '1']);
$sent = $w->body('POST', '/api/v1/url-redirects');
check('a redirect is made in this domain', $sent == ['target_url' => 'https://example.net/sale', 'status_code' => 302, 'keep_path' => true, 'keep_query' => false, 'hostname' => 'promo.mine.example', 'mode' => 'redirect', 'enabled' => true, 'manage_records' => true, 'zone_id' => 1]);
foreach (['javascript:alert(1)', 'https://user:pw@example.net/', 'https://promo2.mine.example/', 'http://localhost/', ''] as $target) {
    $n = count($w->changes());
    submit($m, ['pdns_action' => 'do-redirect-create', 'zone_id' => '1', 'name' => 'promo2', 'target' => $target, 'code' => '301']);
    check('refused as a target: ' . json_encode($target), count($w->changes()) === $n);
}
$n = count($w->changes());
submit($m, ['pdns_action' => 'do-redirect-update', 'zone_id' => '1', 'redirect_id' => '2', 'target' => 'https://evil.example/', 'code' => '301', 'enabled' => '1']);
submit($m, ['pdns_action' => 'do-redirect-delete', 'zone_id' => '1', 'redirect_id' => '2']);
check('another customer\'s redirect can be neither changed nor deleted', count($w->changes()) === $n && $w->redirects[2]['target_url'] === 'https://www.example.net/');
$w->zones[10] = ['id' => 10, 'name' => 'shop.mine.example', 'sub_client_id' => 77] + $w->zones[9];
$w->set['GET /api/v1/zones'] = static fn ($b, $q): array => [200, ['ok' => true, 'data' => ($q['name'] ?? '') === 'shop.mine.example' ? [$w->zones[10]] : (isset($q['name']) ? [] : [$w->zones[1]]), 'meta' => ['total' => 1]]];
submit($m, ['pdns_action' => 'do-redirect-create', 'zone_id' => '1', 'name' => 'www.shop', 'target' => 'https://example.net/', 'code' => '301']);
check('nor can one be made inside a part that is a domain of someone else', count($w->changes()) === $n);
unset($w->set['GET /api/v1/zones']);
submit($m, ['pdns_action' => 'do-redirect-delete', 'zone_id' => '1', 'redirect_id' => '1']);
check('the customer\'s own one can be deleted', !isset($w->redirects[1]));

// ── Certificates and lookups ───────────────────────────────────────────

[$m, $w] = $new();
$soon = gmdate('Y-m-d\TH:i:s\Z', time() + 5 * 86400);
$w->expiry  = [['kind' => 'certificate', 'zone_id' => 1, 'host' => 'www.mine.example', 'status' => 'ok', 'days_left' => 5, 'expires_at' => $soon]];
$w->queries = ['per_minute' => ['totals' => ['queries' => 12345]], 'top_clients' => ['198.51.100.200']];
$page = $look($m, 'records');
check('a certificate that ends soon is named, with its date', has($page, 'alert-warning', PanelDnsLangHb::t('cert_ends', ['name' => 'www.mine.example', 'date' => PanelDnsTextHb::date($soon)])));
check('the lookups are a total only: never a visitor\'s address', has($page, '12,345') && !has($page, '198.51.100.200'));
[$m, $w] = $new();
check('and nothing is said when PanelDNS does not count', !has($look($m, 'records'), 'lookups in the last'));

// ── Every new change: whose domain, form token, suspended ───────────────────

$ready = static function () use ($new, $dns, $found, $changes, $redirect, $look, $hidden): array {
    [$m, $w, $hb] = $new(['options' => ['option18' => '1']]);
    $w->history   = [1 => $changes, 9 => $changes];
    $w->redirects = [1 => $redirect(1, 1, 'old.mine.example'), 2 => $redirect(2, 9, 'old.theirs.example')];
    $dns($found + ['theirs.example A' => [['type' => 'A', 'ip' => '198.51.100.9']]]);
    $scan = submit($m, ['pdns_action' => 'do-scan', 'zone_id' => '1']);
    preg_match('/name="pick\[\]" value="(\w+)" checked/', $scan, $p);
    $plans = ['email' => $hidden($look($m, 'email', ['pdnsmail' => 'google']), 'plan'), 'ns' => $hidden($look($m, 'nameservers'), 'plan')];
    $m->customerPage(['pdns' => 'zones'], []); // shows and clears the messages so far
    $w->calls = $hb->calls = [];
    WorldApi::$onBehalf = 0;
    return [$m, $w, $hb, $p[1] ?? '', $plans];
};
$every = static fn (string $zone, string $pick, array $plans): array => [
    'do-scan-add'        => ['zone_id' => $zone, 'pick' => [$pick]],
    'do-email'           => ['zone_id' => $zone, 'pdnsmail' => 'google', 'plan' => $plans['email'], 'replace_ok' => '1'],
    'do-nameservers'     => ['zone_id' => $zone, 'plan' => $plans['ns'], 'ds_ok' => '1'],
    'do-undo'            => ['zone_id' => $zone, 'change_id' => '900'],
    'do-redirect-create' => ['zone_id' => $zone, 'name' => 'go', 'target' => 'https://example.net/', 'code' => '301'],
    'do-redirect-update' => ['zone_id' => $zone, 'redirect_id' => $zone === '1' ? '1' : '2', 'target' => 'https://example.net/', 'code' => '301', 'enabled' => '1'],
    'do-redirect-delete' => ['zone_id' => $zone, 'redirect_id' => $zone === '1' ? '1' : '2'],
];
$did = static fn (World $w, FakeHostBill $hb): int => count($w->changes()) + count($hb->called('domainEdit'));
foreach (array_keys($every('1', '', ['email' => '', 'ns' => ''])) as $action) {
    [$m, $w, $hb, $pick, $plans] = $ready();
    submit($m, ['pdns_action' => $action] + $every('1', $pick, $plans)[$action]);
    check("{$action} works on the customer's own domain", $did($w, $hb) >= 1);
    check("{$action} asks PanelDNS on behalf of the customer", $action === 'do-nameservers' || WorldApi::$onBehalf >= 1);
    [$m, $w, $hb, $pick, $plans] = $ready();
    $page = submit($m, ['pdns_action' => $action] + $every('9', $pick, $plans)[$action]);
    check("{$action} is refused on another account's domain", $did($w, $hb) === 0 && has($page, 'could not find'));
    [$m, $w, $hb, $pick, $plans] = $ready();
    $page = $m->customerPage([], ['pdns_action' => $action, 'csrf' => 'wrong'] + $every('1', $pick, $plans)[$action]);
    check("{$action} needs the form token", $did($w, $hb) === 0 && has($page, 'had expired'));
    [$m, $w, $hb, $pick, $plans] = $ready();
    $w->subs[42]['status'] = 'suspended';
    submit($m, ['pdns_action' => $action] + $every('1', $pick, $plans)[$action]);
    check("{$action} is refused while the account is suspended", $did($w, $hb) === 0);
    [$m, $w, $hb, $pick, $plans] = $ready();
    $w->zones[1]['status'] = 'suspended';
    submit($m, ['pdns_action' => $action] + $every('1', $pick, $plans)[$action]);
    check("{$action} is refused for a paused domain", $action === 'do-undo' || $action === 'do-redirect-delete' || $did($w, $hb) === 0);
}
foreach (['scan', 'email', 'nameservers', 'history', 'redirects', 'redirect-delete'] as $name) {
    [$m, $w] = $ready();
    $page = $m->customerPage(['pdns' => $name, 'zone' => '9', 'redirect' => '2'], []);
    check("the page {$name} shows nothing of another account's domain", !has($page, 'theirs.example') && has($page, 'could not find'));
    [$m, $w] = $ready();
    check("the page {$name} keeps the control panel first, and never names PanelDNS", has($page = $look($m, $name, ['redirect' => '1']), 'pdns=sso', 'Open DNS control panel') && !has(strtolower($page), 'paneldns'));
}

// ── Languages ──────────────────────────────────────────────────────────

$english = include MODULE_DIR . '/lang/english.php';
$places  = static function (string $text): array {
    preg_match_all('/:[a-z]+\b/', $text, $all);
    $all = array_unique($all[0]);
    sort($all);
    return $all;
};
foreach (['german' => 'de', 'french' => 'fr', 'spanish' => 'es', 'portuguese-pt' => 'pt', 'portuguese-br' => 'pt-BR'] as $name => $code) {
    $texts = include MODULE_DIR . "/lang/{$name}.php";
    $wrong = array_filter($english, static fn (string $text, string $key): bool => ($texts[$key] ?? '') === '' || $places($texts[$key]) !== $places($text) || stripos($texts[$key], 'paneldns') !== false, ARRAY_FILTER_USE_BOTH);
    check("{$name} has every text, with the same places to fill in", $wrong === [] && array_keys($texts) === array_keys($english) && $texts['html_lang'] === $code);
    [$m, $w, $hb] = $new();
    $hb->language = ucfirst($name);
    $page = $m->customerPage(['pdns' => 'records', 'zone' => '1'], []);
    check("a client with {$name} reads it", has($page, ' lang="' . $code . '"', htmlspecialchars($texts['open_portal'], ENT_QUOTES)) && !has($page, 'Open DNS control panel'));
}
check('and staff, logs and the next request stay English', PanelDnsLangHb::t('quick_edit') === 'Quick edit');
check('every text in English is plain text', array_filter($english, static fn ($t) => preg_match('/<[a-z]|&[a-z]+;|paneldns/i', $t) === 1) === []);
[$m, $w, $hb] = $new();
$hb->language = 'Klingon';
check('an unknown language is English', has($m->customerPage([], []), ' lang="en"', 'Open DNS control panel'));
[$m, $w, $hb] = $new();
$hb->language = 'German';
$w->set['POST /api/v1/zones/1/records'] = [422, ['ok' => false, 'error' => 'Some new reason in English.']];
$page = submit($m, ['pdns_action' => 'do-record-create', 'zone_id' => '1', 'name' => 'a', 'type' => 'A', 'content' => '203.0.113.1']);
check('an unknown refusal is not shown in English to a German reader', !has($page, 'Some new reason') && has($page, 'pdns-error-new'));
[$m, $w, $hb] = $new(['account' => ['client_id' => 6]]);
$hb->language = 'German';
check('the language of another client is not used', has($m->customerPage([], []), ' lang="en"'));

// ── Login as client, and the call log ──────────────────────────────────

[$m, $w] = $new();
$hostbillLog = [];
$said = $m->staffAction('login');
check('Login as Client gives staff the link, on the page only', count($said) === 1 && $said[0]['ok'] && $said[0]['link'] === 'https://dns.reseller.example/sso/abc?x=1&y=2' && !has($said[0]['text'] . $m->said() . json_encode($hostbillLog, JSON_UNESCAPED_SLASHES), 'sso/abc'));
check('and HostBill\'s log of the service says that it was made', count($hostbillLog) === 1 && $hostbillLog[0][1] === 7 && has($hostbillLog[0][0], 'staff asked for a link'));
$w->set['POST /api/v1/sub-clients/42/sso-token'] = [422, ['ok' => false, 'error' => 'suspended']];
$said = $m->staffAction('login');
check('without a link it says so', !$said[0]['ok'] && $said[0]['link'] === '');
check('no other action has a link', $m->staffAction('resync')[0]['link'] === '');

[$m, $w] = $new();
$hostbillLog = [];
$look($m, 'records');
check('calls are not logged unless the product says so', $hostbillLog === []);
[$m, $w] = $new(['options' => ['option20' => '1'], 'fields' => ['option5' => ''], 'account' => ['password' => 'a-very-secret-password']]);
$w->set['GET /api/v1/token'] = [403, ['ok' => false, 'error' => 'No <b>right</b>.']];
$m->Create();
$m->loginUrl();
$m->setupReport();
$log = implode("\n", array_column($hostbillLog, 0));
check('with it, every call is in HostBill\'s log of the service, escaped', has($log, 'POST https://dns.example.com/api/v1/sub-clients ', '/sso-token', '201', '403', '&lt;b&gt;') && !has($log, '<b>') && array_unique(array_column($hostbillLog, 1)) === [7]);
check('with no token, password or sign-in link', !has($log, 'pdns_secret') && !has($log, 'very-secret') && !has($log, 'sso/abc') && has($log, '[REDACTED]'));

// ── Two services for one client ────────────────────────────────────────

$taken = static fn ($b): ?array => isset($b['email']) ? [422, ['message' => 'x', 'errors' => ['email' => ['The email has already been taken.']]]] : null;
$second = static function (array $rows, array $o = []) use ($new, $taken): array {
    [$m, $w] = $new($o + ['fields' => ['option5' => ''], 'rows' => $rows]);
    $w->subs[42]['same_client_as_sub_client_id'] = null;
    $w->set['POST /api/v1/sub-clients'] = static function ($b) use ($w, $taken) {
        return $taken($b) ?? [201, ['ok' => true, 'data' => $w->subs[600] = ['id' => 600] + $b]];
    };
    return [$m, $w];
};
$posts = static fn (World $w): array => array_values(array_filter($w->calls, static fn ($c) => $c['method'] === 'POST' && $c['path'] === '/api/v1/sub-clients'));
$rows  = [row(6, ['option5' => '42']), row(7, ['option5' => ''])];
[$m, $w] = $second($rows);
$ok = $m->Create();
$body = $posts($w)[1]['body'] ?? [];
check('a second service of the same client gets an account of its own', $ok && $m->field('option5') === '600' && ($body['same_client_as_sub_client_id'] ?? 0) === 42 && !isset($body['email']) && !isset($body['password']) && str_ends_with($body['name'], '(service #7)') && $body['zone_limit'] === 5);
foreach (['another client\'s service' => ['client_id' => 6], 'another server' => ['server_id' => 4], 'a terminated service' => ['status' => 'Terminated']] as $what => $more) {
    [$m, $w] = $second([row(6, ['option5' => '42'], $more), row(7, ['option5' => ''])]);
    check("the first account is never taken from {$what}", !$m->Create() && count($posts($w)) === 1 && has($m->said(), 'already uses') && $m->field('option5') === '');
}
[$m, $w] = $second($rows);
$w->subs[601] = ['id' => 601, 'name' => 'Ann Bell (service #7)', 'status' => 'active', 'same_client_as_sub_client_id' => 42];
check('an account that an earlier Create made is used, not made again', $m->Create() && $m->field('option5') === '601' && count($posts($w)) === 1);
[$m, $w] = $second([row(6, ['option5' => '42']), row(7, ['option5' => '']), row(8, ['option5' => '601'], ['client_id' => 9])]);
$w->subs[601] = ['id' => 601, 'name' => 'Ann Bell (service #7)', 'status' => 'active', 'same_client_as_sub_client_id' => 42];
check('but never one that another service has', $m->Create() && $m->field('option5') === '600');
[$m, $w] = $new();
$w->subs[42]['name'] = 'Ann Bell (service #7)';
$m->clientChanged(['id' => 5, 'firstname' => 'Ann', 'lastname' => str_repeat('x', 200)]);
check('a new client name keeps the number of the service', str_ends_with($w->subs[42]['name'], 'xx (service #7)') && mb_strlen($w->subs[42]['name']) <= 128);
[$m, $w] = $new();
$m->clientChanged(['id' => 5, 'firstname' => 'Ann', 'lastname' => 'Smith']);
check('and the first account has none', $w->subs[42]['name'] === 'Ann Smith');
[$m, $w] = $second($rows);
$w->set['POST /api/v1/sub-clients'] = static fn ($b): array => $taken($b) ?? [503, 'gone'];
check('without a clear answer it asks to run Create again', !$m->Create() && has($m->said(), 'Run Create again') && $m->field('option5') === '');

// ── Synchronisation and import ─────────────────────────────────────────

[$m, $w] = $new();
check('getSynchInfo() says that the account is not suspended', $m->getSynchInfo() === ['suspended' => '0']);
$w->subs[42]['status'] = 'suspended';
check('and when it is', $m->getSynchInfo() === ['suspended' => '1']);
unset($w->subs[42]);
check('and when it is gone', $m->getSynchInfo() === ['user' => '0']);
$w->set['GET /api/v1/sub-clients/42/summary'] = [503, 'x'];
check('and false when that is not known', $m->getSynchInfo() === false && service(['fields' => ['option5' => '']])[0]->getSynchInfo() === false);
[$m, $w] = $new();
$row = $m->getAccounts()[0];
check('an imported account has its email and its number', $row['email'] === 'client@example.com' && $row['extra_details'] === ['option5' => '42']);

// ── Metered billing ────────────────────────────────────────────────────

$usage = static function (TestModule $m): ?string {
    return (new ReflectionMethod('paneldns', 'reportUsage'))->invoke($m);
};
$rows = [row(6, ['option5' => '42']), row(7, ['option5' => '43']), row(8, ['option5' => '44'], ['status' => 'Terminated']), row(9, ['option5' => '45'], ['server_id' => 4]), row(10, ['option5' => '46'])];
$metered = static function (array $rows) use ($new): array {
    [$m, $w, $hb] = $new(['rows' => $rows]);
    foreach ([43, 44, 45, 46] as $id) $w->subs[$id] = ['id' => $id, 'status' => 'active'];
    foreach ([6, 7, 8, 9] as $id) $hb->services[$id] = ['option19' => ['value' => '1']];
    return [$m, $w, $hb];
};
[$m, $w, $hb] = $metered($rows);
$w->set['GET /api/v1/sub-clients/43/summary'] = [200, ['ok' => true, 'data' => ['usage' => ['zones' => 0, 'records' => 0]]]];
$line = $usage($m);
check('the counts of live services whose product asks for it go to HostBill, also a real 0', $hb->called('meteredAddUsageBulk') === [
    ['account_id' => 6, 'variables' => ['dns_domains' => ['qty' => 1], 'dns_records' => ['qty' => 240]]],
    ['account_id' => 7, 'variables' => ['dns_domains' => ['qty' => 0], 'dns_records' => ['qty' => 0]]]] && has($line, '2 of 2') && $m->pauses === 1);
check('the names are the ones in billing/metered.yml', preg_match_all('/^  (\w+):$/m', str_replace("\r", '', (string) file_get_contents(MODULE_DIR . '/billing/metered.yml')), $names) === 2 && $names[1] === ['dns_domains', 'dns_records']);
[$m, $w, $hb] = $metered($rows);
$w->set['GET /api/v1/sub-clients/42/summary'] = [200, ['ok' => true, 'data' => ['usage' => ['zones' => null]]]];
$w->set['GET /api/v1/sub-clients/43/summary'] = [500, 'x'];
check('a count that could not be read is never reported', has($usage($m), '0 of 2', '2 could not be read') && $hb->called('meteredAddUsageBulk') === []);
[$m, $w, $hb] = $metered([row(6, ['option5' => '42']), row(7, ['option5' => '42'])]);
check('two services with one account are not both billed', has($usage($m), 'left out') && $hb->called('meteredAddUsageBulk') === []);
[$m, $w, $hb] = $metered($rows);
$hb->metered = false;
check('a refusal by HostBill is in the daily report', has(implode("\n", $m->dailyJob()), 'HostBill did not take 2'));
[$m, $w, $hb] = $metered($rows);
$hb->services = [];
check('without the setting nothing is read or reported', $usage($m) === null && $hb->called('meteredAddUsageBulk') === [] && $w->calls === []);
$all = array_combine(range(1, 10), range(1, 10));
$got = paneldns::turn($all, 4, 0) + paneldns::turn($all, 4, 1) + paneldns::turn($all, 4, 2);
check('with many services, each has its turn', count(paneldns::turn($all, 4, 2)) === 4 && count($got) === 10 && paneldns::turn($all, 10, 5) === $all);

echo $failed === 0 ? "\nAll passed.\n" : "\n{$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
