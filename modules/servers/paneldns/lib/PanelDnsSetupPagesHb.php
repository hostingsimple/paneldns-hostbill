<?php

/**
 * The pages that help a customer move a domain here: copy the records it has now (SCAN-01),
 * set up email (EMAIL-SETUP-01), and point the domain here (NS-CHANGE-01). 2.9.0.
 *
 * Used by class paneldns, which has the API client, the session, the form token and the
 * messages. Every domain in here is checked with fetchOwnZone() before anything is done.
 */
trait PanelDnsSetupPagesHb
{
    /** Seconds a list of found records can be used after the lookup. */
    private static int $scanKept = 1800;

    /** Seconds before the same domain is looked up again. */
    private static int $lookupPause = 60;

    /** A copy stops after this many seconds; the rest stays in the list for the next press. */
    private static float $copySeconds = 20.0;

    /** ... or after this many records: the smallest PanelDNS plan allows 60 calls a minute, for all customers together. */
    private static int $copyRecords = 20;

    // ── Copy existing records (SCAN-01) ───────────────────────────────────────

    /** @return list<array>|null the domain's records, or null when they could not be read */
    private function zoneRecords(int $zoneId): ?array
    {
        $resp = $this->api->getAllPages("/api/v1/zones/{$zoneId}/records", ['per_page' => 500]);
        return $resp['ok'] ? $resp['data'] : null;
    }

    /** What the last lookup of this domain found, while it can still be used. */
    private function lastScan(int $zoneId): ?array
    {
        $scan = $this->session('scan_' . $zoneId);
        return is_array($scan) && (int) ($scan['at'] ?? 0) > time() - self::$scanKept ? $scan : null;
    }

    private static function rowId(array $row): string
    {
        return substr(sha1((string) json_encode([$row['name'], $row['type'], $row['content'], $row['priority']])), 0, 16);
    }

    /**
     * What to do with one found record, given the records the domain has here.
     *
     * @return array{state:string, why:string} state: new | differs (not ticked) | have | no
     */
    private static function rowState(array $row, array $records, string $zoneName): array
    {
        $isSpf   = PanelDnsRecordHb::isSpf($row['type'], $row['content']);
        $isDmarc = PanelDnsRecordHb::isDmarc($row['type'], $row['content']);
        $state   = ['state' => 'new', 'why' => ''];
        foreach ($records as $r) {
            if (PanelDnsRecordHb::relativeName((string) ($r['name'] ?? ''), $zoneName) !== $row['name']) {
                continue;
            }
            $type    = strtoupper((string) ($r['type'] ?? ''));
            $content = (string) ($r['content'] ?? '');
            if ($type === $row['type'] && PanelDnsRecordHb::comparable($type, $content) === PanelDnsRecordHb::comparable($type, $row['content'])) {
                return ['state' => 'have', 'why' => self::t('scan_have')];
            }
            if ($type === 'CNAME' || $row['type'] === 'CNAME') {
                $state = ['state' => 'no', 'why' => self::t('scan_other', ['record' => "{$type} {$content}"])];
            } elseif ($isSpf && PanelDnsRecordHb::isSpf($type, $content)) {
                $state = ['state' => 'no', 'why' => self::t('scan_spf')];
            } elseif ($isDmarc && PanelDnsRecordHb::isDmarc($type, $content)) {
                $state = ['state' => 'no', 'why' => self::t('scan_dmarc')];
            } elseif ($state['state'] === 'new' && $type === $row['type'] && in_array($type, ['A', 'AAAA', 'MX', 'ALIAS'], true)) {
                $state = ['state' => 'differs', 'why' => self::t('scan_differs', ['value' => $content])];
            } elseif ($state['state'] === 'new' && $type === 'ALIAS' && in_array($row['type'], ['A', 'AAAA'], true)) {
                $state = ['state' => 'no', 'why' => self::t('scan_alias')];
            }
        }
        if ($state['state'] === 'no') {
            return $state;
        }
        try {
            PanelDnsRecordHb::payload($row);
        } catch (PanelDnsFieldErrorHb $e) {
            return ['state' => 'no', 'why' => self::t('scan_refused') . ' ' . $e->getMessage()];
        }
        return $state;
    }

    private function renderScan(): string
    {
        $zone = $this->zoneOf($this->get);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        if (!$this->canChange() || !self::takesRecords($zone)) {
            return $this->renderRecords(); // says why nothing can be changed
        }
        $zoneId = (int) $zone['id'];
        $name   = (string) ($zone['name'] ?? '');
        $scan   = $this->lastScan($zoneId);
        $out    = $this->zoneTop($zone, 'records') . '<h2>' . $this->th('scan_title', ['name' => $name]) . '</h2><p class="dnsm-intro">' . $this->th('scan_about') . '</p>'
            . '<ul class="dnsm-facts"><li>' . self::icon('info') . '<span>' . $this->th('scan_not_all') . ' <a href="' . $this->h($this->pageUrl('zone-import', ['zone' => $zoneId])) . '">' . $this->th('scan_import') . '</a></span></li></ul>';
        $out .= !PanelDnsLookupHb::available() ? $this->notice('warning', self::t('scan_cannot'))
            : $this->formOpen('do-scan', ['zone_id' => $zoneId], 'records') . '<button type="submit" class="btn ' . ($scan !== null ? 'btn-default' : 'btn-primary') . '">' . self::icon('search')
                . $this->th($scan !== null ? 'scan_again' : 'scan_start') . '</button><p class="dnsm-help">' . $this->th('scan_takes') . '</p></form>';
        if ($scan === null) {
            return $out;
        }
        $out .= '<section class="dnsm-section" aria-labelledby="dnsm-found"><div class="dnsm-head"><h3 id="dnsm-found">' . $this->th('scan_found') . '</h3></div>';
        if ($scan['rows'] === []) {
            return $out . '<div class="dnsm-empty">' . self::tile('search', true) . '<p>' . $this->th($scan['answered'] ? 'scan_none' : 'scan_no_answer') . '</p></div></section>';
        }
        $records = $this->zoneRecords($zoneId);
        if ($records === null) {
            return $out . $this->notice('danger', self::t('load_failed')) . '</section>';
        }
        $rows  = '';
        $ready = 0;
        foreach ($scan['rows'] as $row) {
            $state = self::rowState($row, $records, $name);
            $can   = in_array($state['state'], ['new', 'differs'], true);
            $ready += $can ? 1 : 0;
            $label = self::t('add_label', ['type' => $row['type'], 'host' => self::fullName($row['name'], $name), 'value' => $row['content']]);
            $rows .= '<tr role="row"><td role="cell" data-label="' . $this->th('add') . '">' . ($can
                    ? '<input type="checkbox" name="pick[]" value="' . self::rowId($row) . '"' . ($state['state'] === 'new' ? ' checked' : '') . ' aria-label="' . $this->h($label) . '">'
                    : '<span class="dnsm-dim">' . $this->th('no') . '</span>') . '</td>'
                . $this->valueCells($row['type'], $row['name'], $name, $row['content'], [$row['type'] === 'MX' || $row['type'] === 'SRV' ? self::t('priority_n', ['n' => (string) $row['priority']]) : '', $state['why']]) . '</tr>';
        }
        return $out . ($scan['complete'] ? '' : $this->notice('warning', self::t('scan_incomplete'))) . '<p>' . $this->th('scan_proxy') . '</p>'
            . $this->formOpen('do-scan-add', ['zone_id' => $zoneId], 'records') . $this->changeTable('add', 'dnsm-found', $rows)
            . ($ready > 0 ? '<div class="dnsm-actions dnsm-submit"><button type="submit" class="btn btn-primary">' . $this->th('scan_add_ticked') . '</button></div>'
                : '<p class="dnsm-after">' . $this->th('scan_complete') . ' <a href="' . $this->h($this->pageUrl('nameservers', ['zone' => $zoneId])) . '">' . $this->th('ns_change') . '</a></p>')
            . '</form></section>';
    }

    /** A table of records to add or change; $first is the text of the first column. */
    private function changeTable(string $first, string $labelledBy, string $rows): string
    {
        $head = '';
        foreach ([$first => '', 'type' => '', 'name' => ' class="dnsm-w-host"', 'value' => ''] as $key => $class) {
            $head .= '<th role="columnheader" scope="col"' . $class . '>' . $this->th($key) . '</th>';
        }
        return '<table class="table dnsm-rows" role="table" aria-labelledby="' . $labelledBy . '"><thead role="rowgroup"><tr role="row">' . $head . '</tr></thead><tbody role="rowgroup">' . $rows . '</tbody></table>';
    }

    /** The type, name and value of one record; $help are lines below the value. */
    private function valueCells(string $type, string $name, string $zoneName, string $content, array $help): string
    {
        $more = implode('', array_map(fn (string $line): string => '<div class="dnsm-help">' . $this->h($line) . '</div>', array_filter($help, static fn (string $line): bool => $line !== '')));
        return '<td role="cell" data-label="' . $this->th('type') . '" data-plain>' . $this->typeHtml($type) . '</td>'
            . '<td role="cell" data-label="' . $this->th('name') . '" data-plain class="dnsm-mono">' . $this->hostHtml($name, $zoneName) . '</td>'
            . '<td role="cell" data-label="' . $this->th('value') . '" data-plain><div class="dnsm-to">' . self::icon('arrow') . '<div><span class="dnsm-mono">' . $this->h($content) . '</span>' . $more . '</div></div></td>';
    }

    /** Look the domain up. This takes up to PanelDnsLookupHb::SECONDS; the page says so. */
    private function doScan(): string
    {
        $zone = $this->zoneOf($this->post);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $this->get = ['zone' => (string) $zone['id']];
        $scan      = $this->lastScan((int) $zone['id']);
        if ($scan === null || $scan['at'] < time() - self::$lookupPause) {
            $kept = &$this->session('scan_' . (int) $zone['id']);
            $kept = PanelDnsLookupHb::scan((string) ($zone['name'] ?? '')) + ['at' => time()];
        }
        $this->rotateCsrf();
        return $this->renderScan();
    }

    /**
     * Add the ticked records. The form sends only their ids: the records themselves come from
     * the lookup kept in the session, so a form cannot bring in records of its own. Each one is
     * still checked like a typed record, against the domain's live records.
     */
    private function doScanAdd(): string
    {
        $zone = $this->zoneOf($this->post);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $zoneId    = (int) $zone['id'];
        $this->get = ['zone' => (string) $zoneId];
        if (!self::takesRecords($zone)) {
            return $this->renderRecords(); // says why nothing can be changed
        }
        $refuse = function (string $kind, string $why): string {
            $this->flash($kind, $why);
            return $this->renderScan();
        };
        $scan  = $this->lastScan($zoneId);
        $known = [];
        foreach ($scan['rows'] ?? [] as $row) {
            $known[self::rowId($row)] = $row;
        }
        $pick = array_values(array_unique(array_map(static fn ($v): string => is_string($v) ? $v : '', is_array($this->post['pick'] ?? null) ? $this->post['pick'] : [])));
        if ($scan === null || array_diff($pick, array_keys($known)) !== []) {
            return $refuse('warning', self::t('scan_old'));
        }
        if ($pick === []) {
            return $refuse('error', self::t('scan_tick'));
        }
        $records = $this->zoneRecords($zoneId);
        if ($records === null) {
            return $refuse('error', self::t('nothing_added') . ' ' . self::t('server_error'));
        }

        $name    = (string) ($zone['name'] ?? '');
        $end     = microtime(true) + self::$copySeconds;
        $added   = $waiting = $left = $sent = 0;
        $refused = [];
        foreach ($pick as $i => $id) {
            if (microtime(true) >= $end || $sent >= self::$copyRecords) {
                $left = count($pick) - $i;
                break;
            }
            $row   = $known[$id];
            $label = $row['type'] . ' ' . ($row['name'] === '@' ? $name : $row['name']);
            $state = self::rowState($row, $records, $name);
            if ($state['state'] === 'have') {
                continue;
            }
            if ($state['state'] === 'no') {
                $refused[] = $label . ': ' . $state['why'];
                continue;
            }
            $sent++;
            $resp = $this->api->customerWrite('POST', "/api/v1/zones/{$zoneId}/records", PanelDnsRecordHb::payload($row));
            if ($resp['ok']) {
                (int) $resp['status'] === 202 ? $waiting++ : $added++;
                $records[] = $row; // so a second SPF in the same list is refused too
                continue;
            }
            $refused[] = $label . ': ' . $this->apiError($resp);
            if (in_array((int) $resp['status'], [0, 401, 403, 429], true) || (int) $resp['status'] >= 500) {
                $left = count($pick) - $i - 1; // the rest would fail the same way
                break;
            }
        }

        $done = self::t($added === 1 ? 'one_added' : 'many_added', ['count' => $added]) . ($waiting > 0 ? ' ' . self::t('some_waiting', ['count' => $waiting]) : '');
        if ($refused !== [] || $left > 0) {
            $why = $done . ($left > 0 ? ' ' . self::t('not_tried', ['count' => $left]) : '')
                . ($refused !== [] ? ' ' . self::t('not_added') . ' ' . implode(' ', array_slice($refused, 0, 3)) . (count($refused) > 3 ? ' ' . self::t('and_more', ['count' => count($refused) - 3]) : '') : '');
            $added + $waiting > 0 ? $this->changed('warning', $why) : $this->flash('error', $why);
            return $this->renderScan();
        }
        $this->changed($waiting > 0 ? 'warning' : 'success', $done . ' ' . self::t($waiting > 0 ? 'scan_waiting' : 'scan_done'));
        return $this->renderRecords();
    }

    // ── Email setup (EMAIL-SETUP-01) ──────────────────────────────────────────

    /** @return array{mail:string, mx:string, host:?string} the choice in an address or a form */
    private function chosenMail(array $from): array
    {
        $mail  = $this->input($from, 'pdnsmail');
        $mail  = isset(PanelDnsEmailSetupHb::SERVICES[$mail]) ? $mail : '';
        $typed = mb_substr(mb_scrub($this->input($from, 'pdnsmx'), 'UTF-8'), 0, 253, 'UTF-8');
        return ['mail' => $mail, 'mx' => $typed, 'host' => match ($mail) {
            'google'    => '',
            'microsoft' => PanelDnsEmailSetupHb::microsoftHost($typed),
            default     => null,
        }];
    }

    private function renderEmail(): string
    {
        $zone = $this->zoneOf($this->get);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        if (!$this->canChange() || !self::takesRecords($zone) || !$this->zoneState($zone)['live']) {
            return $this->renderRecords(); // says why nothing can be changed
        }
        $zoneId = (int) $zone['id'];
        $name   = (string) ($zone['name'] ?? '');
        ['mail' => $mail, 'mx' => $mx, 'host' => $host] = $this->chosenMail($this->get);
        $records = $host !== null ? $this->zoneRecords($zoneId) : null;
        $plan    = $records !== null ? PanelDnsEmailSetupHb::plan($mail, $host, $records, $name) : null;

        $picks = '';
        foreach (PanelDnsEmailSetupHb::SERVICES as $key => $service) {
            $picks .= '<label class="dnsm-pick"><input type="radio" name="pdnsmail" value="' . $key . '"' . ($key === $mail ? ' checked' : '') . ' required> <span>' . $this->h($service['label']) . '</span>' . self::icon('mail') . '</label>';
        }
        $out = $this->zoneTop($zone, 'email') . '<h2>' . $this->th('email_title', ['name' => $name]) . '</h2><p class="dnsm-intro">' . $this->th('email_intro') . '</p>'
            . $this->lookFormOpen('email', ['zone' => $zoneId]) . '<fieldset><legend>' . $this->th('email_service') . '</legend><div class="dnsm-picks">' . $picks . '</div></fieldset>'
            // dns.js shows this only while Microsoft 365 is chosen.
            . '<div class="form-group dnsm-narrow" data-dnsm-mail="microsoft"><label for="pdns-mx">' . $this->th('email_mx') . '</label><input type="text" class="form-control" id="pdns-mx" name="pdnsmx" value="' . $this->h($mx)
            . '" maxlength="253" autocapitalize="none" autocomplete="off" spellcheck="false" aria-describedby="pdns-mx-help"><p class="dnsm-help" id="pdns-mx-help">' . $this->th('email_mx_help') . '</p></div>'
            . '<button type="submit" class="btn ' . ($plan !== null ? 'btn-default' : 'btn-primary') . '">' . $this->th('email_show') . '</button></form>';
        if ($plan === null) {
            return $out . match (true) {
                $mail === ''    => '',
                $host !== null  => $this->notice('danger', self::t('load_failed')),
                $mx !== ''      => $this->notice('danger', self::t('email_bad_mx')),
                default         => $this->notice('info', self::t('email_need_mx')),
            };
        }

        $label = PanelDnsEmailSetupHb::SERVICES[$mail]['label'];
        $out  .= '<section class="dnsm-section" aria-labelledby="dnsm-plan"><div class="dnsm-head"><h3 id="dnsm-plan">' . $this->th('email_changes', ['service' => $label]) . '</h3></div>'
            . implode('', array_map(fn (string $p): string => $this->notice('warning', $p), $plan['problems']))
            . ($plan['already'] === [] ? '' : '<ul class="dnsm-facts">' . implode('', array_map(fn (string $a): string => '<li>' . self::icon('check') . '<span>' . $this->h($a) . '</span></li>', $plan['already'])) . '</ul>');
        if ($plan['changes'] === []) {
            $out .= $this->notice('success', self::t('email_nothing'));
        } else {
            $rows = '';
            foreach ($plan['changes'] as $c) {
                $rows .= '<tr role="row"><td role="cell" data-label="' . $this->th('change') . '" data-plain>' . $this->doneHtml($c['do'], self::t(['add' => 'add', 'change' => 'change', 'delete' => 'delete'][$c['do']])) . '</td>'
                    . $this->valueCells($c['type'], $c['name'], $name, $c['content'], [$c['type'] === 'MX' ? self::t('priority_n', ['n' => (string) $c['priority']]) : '', ($c['old'] ?? '') !== '' ? self::t('now_is') . ' ' . $c['old'] : '']) . '</tr>';
            }
            $out .= $this->changeTable('change', 'dnsm-plan', $rows)
                . $this->formOpen('do-email', ['zone_id' => $zoneId, 'pdnsmail' => $mail, 'pdnsmx' => $mx, 'plan' => $plan['hash']], 'records')
                . ($plan['replaces'] ? '<label class="dnsm-check dnsm-after"><input type="checkbox" name="replace_ok" value="1" required><span>' . $this->th('email_confirm', ['service' => $label]) . '</span></label>' : '')
                . '<div class="dnsm-actions dnsm-submit"><button type="submit" class="btn btn-primary">' . $this->th('email_button') . '</button></div></form>';
        }
        return $out . '<ul class="dnsm-facts dnsm-after"><li>' . self::icon('info') . '<span>' . $this->th('email_more', ['service' => $label]) . '</span></li></ul></section>';
    }

    /** "Added", "Changed" or "Deleted" with its sign. $kind: add | change | delete. */
    private function doneHtml(string $kind, string $text): string
    {
        [$tone, $icon] = ['add' => ['ok', 'added'], 'change' => ['warn', 'sync'], 'delete' => ['bad', 'minus']][$kind];
        return '<span class="dnsm-do" data-s="' . $tone . '">' . self::icon($icon) . $this->h($text) . '</span>';
    }

    private function doEmail(): string
    {
        $zone = $this->zoneOf($this->post);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $zoneId    = (int) $zone['id'];
        ['mail' => $mail, 'mx' => $mx, 'host' => $host] = $this->chosenMail($this->post);
        $this->get = ['zone' => (string) $zoneId, 'pdnsmail' => $mail, 'pdnsmx' => $mx];
        if ($host === null || !self::takesRecords($zone) || !$this->zoneState($zone)['live']) {
            return $this->renderEmail();
        }
        $refuse = function (string $kind, string $why): string {
            $this->flash($kind, $why);
            return $this->renderEmail();
        };
        $records = $this->zoneRecords($zoneId);
        if ($records === null) {
            return $refuse('error', self::t('nothing_changed') . ' ' . self::t('server_error'));
        }
        $plan = PanelDnsEmailSetupHb::plan($mail, $host, $records, (string) ($zone['name'] ?? ''));
        if ($plan['changes'] === []) {
            return $this->renderEmail();
        }
        // Only what was shown: the records may have changed since.
        if (!hash_equals($plan['hash'], $this->input($this->post, 'plan'))) {
            return $refuse('warning', self::t('email_old'));
        }
        if ($plan['replaces'] && $this->input($this->post, 'replace_ok') !== '1') {
            return $refuse('error', self::t('email_tick'));
        }

        $done = $waiting = 0;
        foreach ($plan['changes'] as $c) {
            $path = "/api/v1/zones/{$zoneId}/records";
            $resp = match ($c['do']) {
                'add'    => $this->api->customerWrite('POST', $path, PanelDnsRecordHb::payload($c)),
                'change' => $this->api->customerWrite('PATCH', "{$path}/" . (int) $c['id'], ['content' => $c['content']]),
                'delete' => $this->api->customerWrite('DELETE', "{$path}/" . (int) $c['id']),
            };
            if (!$resp['ok']) {
                $some = $done + $waiting > 0;
                $why  = self::t($some ? 'email_partly' : 'nothing_changed') . ' ' . $this->apiError($resp);
                $some ? $this->changed('warning', $why) : $this->flash('error', $why);
                return $this->renderEmail();
            }
            (int) $resp['status'] === 202 ? $waiting++ : $done++;
        }
        $waiting > 0 ? $this->changed('warning', self::t('approval_wait'))
            : $this->changed('success', self::t('email_done', ['service' => PanelDnsEmailSetupHb::SERVICES[$mail]['label']]) . ' ' . self::t('spread'));
        return $this->renderRecords();
    }

    // ── Nameservers (NS-CHANGE-01) ────────────────────────────────────────────

    /** @return string[] valid host names, lower-cased */
    private static function hostNames(array $list): array
    {
        $out = [];
        foreach ($list as $name) {
            $name = is_scalar($name) ? strtolower(rtrim(trim((string) $name), '.')) : '';
            if (str_contains($name, '.') && self::cleanDomain($name) === $name) {
                $out[] = $name;
            }
        }
        return array_values(array_unique($out));
    }

    private function renderNameservers(): string
    {
        $zone = $this->zoneOf($this->get);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $zoneId = (int) $zone['id'];
        $name   = (string) ($zone['name'] ?? '');
        $out    = $this->zoneTop($zone, 'nameservers') . '<h2>' . $this->th('ns_title', ['name' => $name]) . '</h2>';
        if (!$this->zoneState($zone)['live']) {
            return $out . $this->notice('warning', self::t('ns_not_live'));
        }
        $names   = $this->zoneNameservers($zone);
        $records = $this->zoneRecords($zoneId);
        // Changing over to a domain without records takes the website and email down.
        $useful  = $records === null ? [[]] : array_filter($records, static fn (array $r): bool => !in_array(strtoupper((string) ($r['type'] ?? '')), ['NS', 'SOA'], true));
        $copy    = $this->canChange() && self::takesRecords($zone) ? ' <a class="alert-link" href="' . $this->h($this->pageUrl('scan', ['zone' => $zoneId])) . '">' . $this->th('copy_records') . '</a>' : '';
        return $out . $this->nameserverCheckHtml($zone)
            . ($names === [] ? $this->notice('warning', self::t('ns_no_names'))
                : '<p class="dnsm-intro">' . $this->th('ns_about') . '</p><div class="dnsm-tight dnsm-panel"><ul class="dnsm-ns dnsm-mono">' . implode('', array_map(fn (string $n): string => '<li>' . self::icon('server') . '<span>' . $this->h($n) . '</span></li>', $names)) . '</ul></div>')
            . '<section class="dnsm-section" aria-labelledby="dnsm-change"><div class="dnsm-head"><h3 id="dnsm-change">' . $this->th('ns_change') . '</h3></div>'
            . $this->nameserverChangeHtml($zone, '<div class="alert alert-' . ($useful === [] ? 'danger' : 'warning') . '" role="status">' . $this->th($useful === [] ? 'ns_empty' : 'ns_last') . $copy . '</div>') . '</section>';
    }

    /** The change itself, when it can be made here, else how to make it. $first is HTML. */
    private function nameserverChangeHtml(array $zone, string $first): string
    {
        $plan = $this->nameserverPlan($zone);
        if ($plan['why'] !== '') {
            return $first . '<p>' . $this->h($plan['why']) . '</p><p>' . $this->th('ns_by_hand') . '</p>';
        }
        if (self::sameNames($plan['old'], $plan['new'])) {
            return $this->notice('success', self::t('ns_is_set'));
        }
        $list = fn (array $names): string => implode('', array_map(fn (string $n): string => '<div>' . $this->h($n) . '</div>', $names));
        return $first . '<table class="table" role="table" aria-labelledby="dnsm-change"><thead role="rowgroup"><tr role="row"><th role="columnheader" scope="col">' . $this->th('now') . '</th><th role="columnheader" scope="col">' . $this->th('after') . '</th></tr></thead>'
            . '<tbody role="rowgroup"><tr role="row"><td role="cell" data-label="' . $this->th('now') . '" class="dnsm-mono dnsm-dim">' . $list($plan['old']) . '</td>'
            . '<td role="cell" data-label="' . $this->th('after') . '" class="dnsm-mono"><div class="dnsm-to">' . self::icon('arrow') . '<div class="dnsm-host">' . $list($plan['new']) . '</div></div></td></tr></tbody></table>'
            . $this->formOpen('do-nameservers', ['zone_id' => (int) $zone['id'], 'plan' => self::planHash($plan)], 'nameservers') . '<p class="dnsm-after">' . $this->th('ns_dnssec') . '</p>'
            . '<label class="dnsm-check"><input type="checkbox" name="ds_ok" value="1" required><span>' . $this->th('ns_dnssec_ok') . '</span></label>'
            . '<div class="dnsm-actions dnsm-submit"><button type="submit" class="btn btn-primary">' . $this->th('ns_button', ['name' => (string) ($zone['name'] ?? '')]) . '</button></div></form>';
    }

    private static function sameNames(array $a, array $b): bool
    {
        sort($a);
        sort($b);
        return $a === $b;
    }

    private static function planHash(array $plan): string
    {
        return sha1((string) json_encode([$plan['domain_id'], $plan['old'], $plan['new']]));
    }

    /**
     * NS-CHANGE-01: what changing the nameservers of this domain would do. 'why' says why it
     * cannot be done here, or is ''.
     *
     * Only for a domain that is active in HostBill for this service's client, and only when the
     * product allows it: HostBill does not document how a module learns that the visitor is an
     * extra contact without rights over domains.
     *
     * https://api2.hostbillapp.com/domains/getDomainDetails.html (2025): details.client_id,
     * details.status and details.nameservers.
     *
     * @return array{why:string, domain_id:int, old:string[], new:string[]}
     */
    private function nameserverPlan(array $zone): array
    {
        $name = strtolower((string) ($zone['name'] ?? ''));
        $plan = ['why' => '', 'domain_id' => 0, 'old' => [], 'new' => self::hostNames($this->zoneNameservers($zone))];
        $no   = static fn (string $key): array => ['why' => self::t($key)] + $plan;
        if (!$this->optionOn('option18') || !$this->canChange()) {
            return $no('ns_no_server');
        }
        if (count($plan['new']) < 2) {
            return $no('ns_no_names');
        }
        $rows = $this->clientId() > 0 ? $this->clientDomainRows($this->clientId()) : null;
        if ($rows === null) {
            return $no('check_failed');
        }
        foreach ($rows as $row) {
            if (self::activeDomains([$row], $this->clientId()) === [$name]) {
                $plan['domain_id'] = (int) $row['id'];
            }
        }
        if ($plan['domain_id'] <= 0) {
            return $no('ns_not_bought');
        }
        $plan['old'] = $this->registeredNameservers($plan['domain_id'], $name);
        return $plan['old'] === [] ? $no('ns_unreadable') : $plan;
    }

    /** What HostBill says the domain's nameservers are; [] when it does not, or the domain is not this client's. */
    private function registeredNameservers(int $domainId, string $name): array
    {
        $domain = $this->hostbill('getDomainDetails', ['id' => $domainId])['details'] ?? null;
        return is_array($domain) && (int) ($domain['id'] ?? 0) === $domainId && (int) ($domain['client_id'] ?? 0) === $this->clientId()
            && self::cleanDomain((string) ($domain['name'] ?? '')) === $name && ($domain['status'] ?? '') === 'Active'
            ? self::hostNames(is_array($domain['nameservers'] ?? null) ? $domain['nameservers'] : []) : [];
    }

    /**
     * Change them with HostBill's own API, which asks the registrar: "For active domains it will
     * trigger registry NS change" (https://api2.hostbillapp.com/domains/domainEdit.html, 2026).
     * That page does not say how a refusal by the registrar is reported, so the domain is read
     * again, and only what HostBill then shows is called done.
     */
    private function doNameservers(): string
    {
        $zone = $this->zoneOf($this->post);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $this->get = ['zone' => (string) $zone['id']];
        $refuse    = function (string $kind, string $why): string {
            $this->flash($kind, $why);
            return $this->renderNameservers();
        };
        if (!$this->zoneState($zone)['live']) {
            return $this->renderNameservers(); // says why
        }
        $name = strtolower((string) ($zone['name'] ?? ''));
        $plan = $this->nameserverPlan($zone);
        if ($plan['why'] !== '') {
            return $refuse('error', self::t('nothing_changed') . ' ' . $plan['why']);
        }
        if (self::sameNames($plan['old'], $plan['new'])) {
            return $this->renderNameservers();
        }
        // Only what was shown: they may have changed since.
        if (!hash_equals(self::planHash($plan), $this->input($this->post, 'plan'))) {
            return $refuse('warning', self::t('ns_old'));
        }
        if ($this->input($this->post, 'ds_ok') !== '1') {
            return $refuse('error', self::t('ns_tick'));
        }
        $sent = $this->hostbill('domainEdit', ['id' => $plan['domain_id'], 'nameservers' => $plan['new']]) !== null;
        $done = $sent && self::sameNames($this->registeredNameservers($plan['domain_id'], $name), $plan['new']);
        $this->staffLog("nameservers of {$name} (domain #{$plan['domain_id']}) " . ($done ? 'changed' : ($sent ? 'sent to HostBill, which does not show the change yet' : 'NOT changed, HostBill refused'))
            . ': from ' . implode(', ', $plan['old']) . ' to ' . implode(', ', $plan['new']) . ', by the customer of service #' . $this->serviceId());
        $check = &$this->session('nscheck_' . (int) $zone['id']);
        $check = null;
        if (!$sent) {
            return $refuse('error', self::t('ns_failed'));
        }
        $done ? $this->changed('success', self::t('ns_done')) : $this->changed('warning', self::t('ns_sent'));
        return $this->renderNameservers();
    }

    /** The question every customer has, answered in one place. */
    private function nameserverCheckHtml(array $zone): string
    {
        $check = $this->lastCheck((int) $zone['id']);
        [$tone, $icon, $say] = match ($check['state'] ?? '') {
            'here'      => ['ok', 'check', 'ns_here'],
            'partly'    => ['warn', 'alert', 'ns_partly'],
            'elsewhere' => ['warn', 'clock', 'ns_elsewhere'],
            'unknown'   => ['mute', 'ask', 'ns_unknown'],
            default     => ['mute', 'ask', ''],
        };
        $out = '<section class="dnsm-verdict" data-s="' . $tone . '" aria-labelledby="dnsm-check">' . self::icon($icon) . '<div><h3 id="dnsm-check">' . $this->th('ns_check_title') . '</h3>';
        if ($check !== null) {
            $out .= '<div role="status"><p class="dnsm-say">' . $this->th($say) . '</p>'
                . ($check['seen'] === [] ? '' : '<p id="dnsm-seen">' . $this->th('ns_seen') . '</p><ul class="dnsm-ns dnsm-mono" aria-labelledby="dnsm-seen">' . implode('', array_map(fn (string $n): string => '<li>' . $this->h($n) . '</li>', $check['seen'])) . '</ul>')
                . '<p class="dnsm-help">' . $this->th('checked_on', ['when' => date('Y-m-d H:i', $check['at'])]) . '</p></div>';
        }
        if (!$this->canChange()) {
            return $out . '</div></section>';
        }
        return $out . (!PanelDnsLookupHb::available() ? '<p>' . $this->th('ns_cannot_check') . '</p>'
            : $this->formOpen('do-ns-check', ['zone_id' => (int) $zone['id']], 'records') . '<button type="submit" class="btn btn-default btn-sm">' . self::icon('sync') . $this->th($check !== null ? 'check_again' : 'check_now') . '</button></form>') . '</div></section>';
    }

    /** The last check, never a new one: a page never waits for DNS. */
    private function lastCheck(int $zoneId): ?array
    {
        $check = $this->session('nscheck_' . $zoneId);
        return is_array($check) && $check['at'] > time() - ($check['state'] === 'here' ? 3600 : 300) ? $check : null;
    }

    /** "Does my domain point here?": one short lookup, only when asked. */
    private function doNameserverCheck(): string
    {
        $zone = $this->zoneOf($this->post);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $zoneId    = (int) $zone['id'];
        $this->get = ['zone' => (string) $zoneId];
        $check     = $this->lastCheck($zoneId);
        if ($check === null || $check['at'] < time() - self::$lookupPause) {
            $new   = self::hostNames($this->zoneNameservers($zone));
            $seen  = PanelDnsLookupHb::nameservers((string) ($zone['name'] ?? ''));
            $ours  = $seen === null ? [] : array_intersect($seen, $new);
            $kept  = &$this->session('nscheck_' . $zoneId);
            $kept  = ['state' => match (true) {
                $seen === null || $new === [] => 'unknown',
                $ours === []                  => 'elsewhere',
                count($ours) === count($seen) => 'here',
                default                       => 'partly',
            }, 'seen' => $seen ?? [], 'at' => time()];
        }
        $this->rotateCsrf();
        return $this->renderNameservers();
    }
}
