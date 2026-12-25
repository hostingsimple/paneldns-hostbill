<?php

/**
 * The page of one domain's records: the list with search and filter (SEARCH-01), the form for
 * one record (RECORD-FORM-01) and the changes it sends.
 *
 * Used by class paneldns, which has the API client, the session, the form token and the
 * messages. Every domain in here is checked with fetchOwnZone() before anything is done.
 */
trait PanelDnsRecordPagesHb
{
    // ── Search and pages (SEARCH-01, 2.9.0) ───────────────────────────────────

    /** @return array{q:string, type:string, page:int} what the customer looks for */
    private function search(): array
    {
        return [
            'q'    => mb_substr(mb_scrub($this->input($this->get, 'pdnsq'), 'UTF-8'), 0, 100, 'UTF-8'),
            'type' => strtoupper(mb_substr($this->input($this->get, 'pdnst'), 0, 12)),
            'page' => max(1, min(1000, (int) $this->input($this->get, 'pdnsp'))),
        ];
    }

    /**
     * The start of a form that only looks: GET. A browser drops the address's own parameters
     * then, so HostBill's are in the form.
     */
    private function lookFormOpen(string $page, array $more, string $class = '', string $role = ''): string
    {
        [$path, $query] = explode('?', $this->pageUrl($page, $more), 2) + [1 => ''];
        $out = '<form method="GET" action="' . $this->h($path) . '"' . ($class !== '' ? ' class="' . $class . '"' : '') . ($role !== '' ? ' role="' . $role . '"' : '') . '>';
        foreach (array_filter(explode('&', $query)) as $pair) {
            [$name, $value] = array_map('urldecode', explode('=', $pair, 2) + [1 => '']);
            $out .= '<input type="hidden" name="' . $this->h($name) . '" value="' . $this->h($value) . '">';
        }
        return $out;
    }

    /** @param string[] $types the types to choose from; none: no choice */
    private function searchHtml(string $page, array $more, string $label, array $search, array $types = []): string
    {
        $out = $this->lookFormOpen($page, $more, 'dnsm-search' . ($types !== [] ? ' dnsm-search-k' : ''), 'search')
            . '<div class="dnsm-search-text"><label for="pdns-q">' . $this->th($label) . '</label><input type="search" class="form-control" id="pdns-q" name="pdnsq" value="'
            . $this->h($search['q']) . '" maxlength="100" autocapitalize="none" spellcheck="false"></div>';
        if ($types !== []) {
            $out .= '<div><label for="pdns-t">' . $this->th('type') . '</label><select class="form-control" id="pdns-t" name="pdnst"><option value="">' . $this->th('all') . '</option>';
            foreach ($types as $type) {
                $out .= '<option value="' . $this->h($type) . '"' . ($type === $search['type'] ? ' selected' : '') . '>' . $this->h($type) . '</option>';
            }
            $out .= '</select></div>';
        }
        return $out . '<button type="submit" class="btn btn-default">' . self::icon('search') . '<span class="dnsm-word">' . $this->th('search') . '</span></button></form>';
    }

    /** "Page 2 of 5" with the way to the others; '' when there is one page. */
    private function pagerHtml(string $label, int $total, int $perPage, int $now, string $page, array $more = []): string
    {
        $pages = max(1, (int) ceil($total / $perPage));
        if ($pages < 2 && $now < 2) {
            return '';
        }
        $to = fn (int $n, string $text): string => $this->link($this->pageUrl($page, array_filter($more, static fn ($v): bool => (string) $v !== '') + ['pdnsp' => $n]), self::t($text), 'btn-default btn-sm');
        return '<nav class="dnsm-pager" aria-label="' . $this->th($label) . '">' . ($now > 1 ? $to(min($now - 1, $pages), 'previous') : '')
            . '<span>' . $this->th('page_of', ['pages' => $pages, 'page' => $now]) . '</span>' . ($now < $pages ? $to($now + 1, 'next') : '') . '</nav>';
    }

    // ── The page ──────────────────────────────────────────────────────────────

    /** The records of one domain, with the forms and DNSSEC. */
    private function renderRecords(): string
    {
        $zone = $this->zoneOf($this->get);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $zoneId  = (int) $zone['id'];
        $state   = $this->zoneState($zone);
        $active  = $this->canChange();
        $can     = $active && ($zone['status'] ?? '') !== 'suspended';
        $canEdit = $active && self::takesRecords($zone);
        $name    = (string) ($zone['name'] ?? '');
        $actions = '<div class="dnsm-actions">' . $this->link($this->pageUrl('zone-export', ['zone' => $zoneId]), self::t('download_records'), 'btn-default btn-sm', self::t('download_records_of', ['name' => $name]), 'down')
            . ($canEdit ? $this->link($this->pageUrl('zone-import', ['zone' => $zoneId]), self::t('import'), 'btn-default btn-sm', self::t('import_into', ['name' => $name]), 'up') : '')
            . ($can ? $this->link($this->pageUrl('zone-delete', ['zone' => $zoneId]), self::t('delete_domain'), 'btn-sm dnsm-quiet', self::t('delete_domain_name', ['name' => $name]), 'trash') : '') . '</div>';
        $top = $this->nav('zones', $active, $zoneId) . $this->flashHtml();
        // PHONE-FIRST-01 (2.8.0): on a phone the actions are behind More, beside "Add a record".
        $out = $this->zoneHero($zone, 'records', '<div class="dnsm-desk">' . $actions . '</div>');
        if ($state['help'] !== '') {
            $out .= $this->lineNotice('warning', $state['label'] . ($state['live'] || $state['tone'] === 'mute' ? '' : ': ' . $state['short']), $state['label'] . '. ' . $state['help']);
        } elseif (!$can) {
            $out .= $this->lineNotice('danger', self::t('suspended_short'), self::t('service_suspended'));
        } elseif (!$canEdit) {
            $out .= $this->lineNotice('info', self::t('copied_short'), self::t('copied'));
        }
        $facts = $state['live'] ? $this->zoneFacts($zone) : ['alerts' => '', 'more' => ''];
        $out  .= $facts['alerts'] . $this->nameserverHtml($this->zoneNameservers($zone), $canEdit ? $zoneId : 0);

        // PAGE-01: records honour per_page (1-500); read every page.
        $records = $this->api->getAllPages("/api/v1/zones/{$zoneId}/records", ['per_page' => 500]);
        if (!$records['ok']) {
            return $top . $this->refusedHtml() . $out . $this->notice('danger', $this->apiError($records)) . '<div class="dnsm-phone">' . $actions . '</div>';
        }
        // One form above the list: for a new record, or for the one that is being changed.
        $edit   = null;
        $editId = (int) $this->input($this->get, 'edit');
        foreach ($records['data'] as $rec) {
            if ($canEdit && $editId > 0 && (int) ($rec['id'] ?? 0) === $editId && PanelDnsTextHb::recordLock($rec) === '') {
                $edit = $rec;
            }
        }
        // RECORD-NOTE-01: a PanelDNS that keeps notes sends the field with every record.
        $notes = array_filter($records['data'], static fn (array $r): bool => array_key_exists('comment', $r)) !== [];
        $typed = $this->typed['record-' . ($edit === null ? 'new' : (int) $edit['id'])] ?? [];
        $count = count($records['data']);
        $limit = $active ? (int) ($this->cachedSubClientSummary($this->subClientId())['data']['limits']['records'] ?? 0) : 0;
        $form  = !$canEdit ? '' : '<details' . ($edit !== null || $typed !== [] || $count === 0 ? ' open' : '') . '><summary>' . self::icon($edit !== null ? 'edit' : 'plus') . '<h3>' . $this->th($edit !== null ? 'edit_record' : 'add_record_title') . '</h3></summary>'
            . $this->recordFormHtml($zoneId, $edit, $typed, $notes) . '</details>';
        $out .= '<section class="dnsm-add" aria-labelledby="dnsm-records-title"><div class="dnsm-head"><h2 id="dnsm-records-title">' . $this->th('records') . '</h2>'
            . '<p class="dnsm-help dnsm-num">' . ($limit > 0 ? $this->th('used_of', ['used' => $count, 'limit' => $limit]) : $count) . '</p></div>' . $form
            . '<details class="dnsm-more dnsm-phone"><summary>' . $this->th('more') . self::icon('turn') . '</summary>' . $actions . '</details><div class="dnsm-wide">' . $this->recordListHtml($zoneId, $name, $records['data'], $canEdit) . '</div></section>';
        return $top . $this->refusedHtml() . $out . $this->dnssecHtml($zoneId, $can) . $facts['more'];
    }

    /**
     * FORM-ERROR-01 (2.7.1): what is above the page after a refused record. The form itself has
     * the reason; when that form is not on the page, the reason is here.
     */
    private function refusedHtml(): string
    {
        if ($this->refused === []) {
            return '';
        }
        return $this->notice('danger', $this->refusedShown ? self::t('form_refused') : implode(' ', array_column($this->refused, 'text')));
    }

    /** The full name of a record: www in example.com is www.example.com. */
    private static function fullName(string $name, string $zone): string
    {
        $name = rtrim($name, '.');
        if ($name === '' || $name === '@' || $name === $zone) {
            return $zone;
        }
        return str_ends_with($name, '.' . $zone) ? $name : "{$name}.{$zone}";
    }

    /** A name with the domain's own part dimmed. */
    private function hostHtml(string $name, string $zoneName): string
    {
        $full = self::fullName($name, $zoneName);
        return $full === $zoneName ? '<span class="dnsm-host">' . $this->h($zoneName) . '</span>'
            : '<span class="dnsm-host">' . $this->h(substr($full, 0, -strlen($zoneName) - 1)) . '</span><wbr><span class="dnsm-dim">.' . $this->h($zoneName) . '</span>';
    }

    /**
     * SEARCH-01 (2.9.0): the records that fit the search, a hundred at a time. PanelDNS has no
     * search for records, and all of them are here already.
     */
    private function recordListHtml(int $zoneId, string $zoneName, array $records, bool $canEdit): string
    {
        $search = $this->search();
        $types  = array_values(array_unique(array_map(static fn (array $r): string => strtoupper((string) ($r['type'] ?? '')), $records)));
        sort($types);
        $search['type'] = in_array($search['type'], $types, true) ? $search['type'] : '';
        $found = array_values(array_filter($records, static fn (array $r): bool =>
            ($search['type'] === '' || strtoupper((string) ($r['type'] ?? '')) === $search['type'])
            && ($search['q'] === '' || mb_stripos(implode("\n", [self::fullName((string) ($r['name'] ?? ''), $zoneName), (string) ($r['type'] ?? ''), (string) ($r['content'] ?? ''), (string) PanelDnsRecordHb::note($r)]), $search['q'], 0, 'UTF-8') !== false)));
        $looks  = $search['q'] !== '' || $search['type'] !== '';
        $here   = ['zone' => $zoneId];
        $out    = $looks || count($records) > self::SEARCH_FROM ? $this->searchHtml('records', $here, 'find_record', $search, $types) : '';
        if ($looks) {
            $out .= '<p role="status">' . $this->th(count($found) === 1 ? 'one_record_found' : 'records_found', ['count' => count($found)])
                . ' <a href="' . $this->h($this->pageUrl('records', $here)) . '">' . $this->th('show_all') . '</a></p>';
        }
        $page  = min($search['page'], max(1, (int) ceil(count($found) / self::RECORDS_SHOWN)));
        $shown = array_slice($found, ($page - 1) * self::RECORDS_SHOWN, self::RECORDS_SHOWN);
        if ($looks && $shown === []) {
            return $out . '<div class="dnsm-empty">' . self::tile('search', true) . '<p>' . $this->th('no_records_here') . '</p></div>';
        }
        return $out . $this->recordsTableHtml($zoneId, $zoneName, $shown, $canEdit)
            . $this->pagerHtml('record_pages', count($found), self::RECORDS_SHOWN, $page, 'records', $here + ['pdnsq' => $search['q'], 'pdnst' => $search['type']]);
    }

    private function recordsTableHtml(int $zoneId, string $zoneName, array $records, bool $canEdit): string
    {
        if ($records === []) {
            return '<div class="dnsm-empty">' . self::tile('list', true) . '<p>' . $this->th('no_records') . ($canEdit ? ' ' . $this->th('no_records_add') : '') . '</p>'
                . ($canEdit ? $this->link($this->pageUrl('scan', ['zone' => $zoneId]), self::t('copy_records'), 'btn-default', '', 'search') : '') . '</div>';
        }
        $rows = '';
        foreach ($records as $rec) {
            $id    = (int) ($rec['id'] ?? 0);
            $lock  = $canEdit ? PanelDnsTextHb::recordLock($rec) : ''; // RECORD-LOCK-01 (2.6.0): a locked record has no buttons.
            $type  = strtoupper((string) ($rec['type'] ?? ''));
            $about = ['type' => $type, 'host' => self::fullName((string) ($rec['name'] ?? ''), $zoneName)];
            $note  = (string) PanelDnsRecordHb::note($rec);
            $more  = array_filter([(string) ($rec['priority'] ?? '') !== '' ? self::t('priority_n', ['n' => (string) $rec['priority']]) : '',
                !in_array((int) ($rec['ttl'] ?? 0), [0, PanelDnsRecordHb::TTL_DEFAULT], true) ? self::t('ttl_is', ['n' => (int) $rec['ttl']]) : '']);
            $rows .= '<tr role="row"><td role="cell" data-label="' . $this->th('type') . '" data-plain class="dnsm-c1">' . $this->typeHtml($type) . '</td>'
                . '<td role="cell" data-label="' . $this->th('name') . '" data-plain class="dnsm-mono dnsm-c2">' . $this->hostHtml((string) ($rec['name'] ?? ''), $zoneName) . '</td>'
                . '<td role="cell" data-label="' . $this->th('value') . '" data-plain' . ($lock !== '' ? ' colspan="2"' : '') . '><div class="dnsm-to">' . self::icon('arrow') . '<div><span class="dnsm-mono">' . $this->h($rec['content'] ?? '') . '</span>'
                . ($more !== [] ? '<div class="dnsm-help">' . $this->h(implode(', ', $more)) . '</div>' : '')
                . ($note !== '' ? '<div class="dnsm-help">' . $this->th('note_is', ['note' => $note]) . '</div>' : '')
                . ($lock !== '' ? '<div class="dnsm-help dnsm-lock">' . self::icon('lock') . '<span>' . $this->h($lock) . '</span></div>' : '') . '</div></div></td>'
                . (!$canEdit || $lock !== '' ? '' : '<td role="cell" class="dnsm-actions-cell"><div class="dnsm-actions">'
                    . $this->link($this->pageUrl('records', ['zone' => $zoneId, 'edit' => $id]), self::t('edit'), 'btn-default btn-sm', self::t('edit_label', $about), 'edit')
                    . $this->link($this->pageUrl('record-delete', ['zone' => $zoneId, 'record' => $id]), self::t('delete'), 'btn-sm dnsm-quiet', self::t('delete_label', $about), 'trash') . '</div></td>') . '</tr>';
        }
        return '<table class="table dnsm-rec" role="table" aria-labelledby="dnsm-records-title"><thead role="rowgroup"><tr role="row"><th role="columnheader" scope="col" class="dnsm-w-type">' . $this->th('type') . '</th>'
            . '<th role="columnheader" scope="col" class="dnsm-w-name">' . $this->th('name') . '</th><th role="columnheader" scope="col">' . $this->th('value') . '</th>' . ($canEdit ? '<th role="columnheader" scope="col" class="dnsm-actions-cell">' . $this->th('actions') . '</th>' : '') . '</tr></thead>'
            . '<tbody role="rowgroup">' . $rows . '</tbody></table>';
    }

    // ── The form ──────────────────────────────────────────────────────────────

    /**
     * The form for a new record ($rec null) or an existing one. FORM-KEEP-01: $typed is what
     * the customer entered when it was refused, and wins over the stored values.
     *
     * RECORD-FORM-01 (2.9.0): SRV, CAA, TLSA and SSHFP have a field per part. Only the chosen
     * type's are enabled; dns.js switches them.
     */
    private function recordFormHtml(int $zoneId, ?array $rec, array $typed, bool $notes): string
    {
        $types   = PanelDnsTextHb::RECORD_TYPES;
        $key     = $rec === null ? 'new' : (string) (int) ($rec['id'] ?? 0);
        $error   = $this->refused['record-' . $key] ?? null;
        $value   = fn (string $name, $default): string => (string) ($typed[$name] ?? $rec[$name] ?? $default);
        $stored  = strtoupper((string) ($rec['type'] ?? ''));
        // RECORD-LOCK-01: a type the form cannot change is shown, not chosen.
        $known   = $rec === null || (isset($types[$stored]) && $stored !== 'ALIAS');
        $current = strtoupper($value('type', 'A'));
        $current = $known ? (isset($types[$current]) ? $current : 'A') : $stored;
        $guided  = $known && isset(PanelDnsRecordHb::GUIDED[$current]);

        // What the one line and the fields of the current type hold.
        $parts = $guided && $rec !== null && $stored === $current ? PanelDnsRecordHb::split($current, (string) ($rec['content'] ?? '')) : [];
        $raw   = $typed['raw_content'] ?? ($typed === [] && $parts === null ? (string) ($rec['content'] ?? '') : '');
        if ($guided && $raw === '' && isset($typed['content'])) {
            $raw = $typed['content']; // sent without JavaScript
        }

        // FORM-ERROR-01 (2.7.1): the field that is wrong says so and gets the cursor, so a phone
        // scrolls to it.
        $wrongField = $error === null ? '' : ($error['field'] === 'content' && $guided ? 'raw_content' : $error['field']);
        $state = function (string $name, string $hint = '') use ($wrongField, $key): string {
            $wrong = $wrongField === $name && $name !== '';
            $ids   = trim(($wrong ? "pdns-error-{$key} " : '') . $hint);
            return ($wrong ? ' aria-invalid="true" autofocus' : '') . ($ids !== '' ? ' aria-describedby="' . $ids . '"' : '');
        };
        $field = fn (string $label, string $html, string $help = '', string $class = '', string $more = ''): string =>
            '<div' . ($class !== '' ? ' class="' . $class . '"' : '') . $more . '><label>' . $label . $html . '</label>' . $help . '</div>';
        $text  = fn (string $name, string $now, string $more, string $hint = ''): string =>
            '<input name="' . $name . '" value="' . $this->h($now) . '" class="form-control" autocomplete="off" ' . $more . $state($name, $hint) . '>';
        $plain = 'autocapitalize="none" spellcheck="false"';

        if (!$known) {
            $type = '<input type="text" value="' . $this->h($stored) . '" class="form-control" disabled>';
        } else {
            // RECORD-HELP-01 (2.7.1): each type says what it is for, the usual ones first.
            $type = '<select name="type" class="form-control"' . $state('type') . '>';
            foreach (['most_used' => true, 'advanced' => false] as $group => $common) {
                $type .= '<optgroup label="' . $this->th($group) . '">';
                foreach ($types as $name => $example) {
                    if (in_array($name, PanelDnsTextHb::COMMON_TYPES, true) === $common && ($rec === null || $name !== 'ALIAS')) {
                        $type .= '<option value="' . $name . '" data-example="' . $this->h($example) . '" data-label="' . $this->th(PanelDnsTextHb::VALUE_KEYS[$name] ?? 'value') . '"'
                            . (in_array($name, PanelDnsTextHb::PRIORITY_TYPES, true) ? ' data-priority="1"' : '')
                            . ($name === $current ? ' selected' : '') . '>' . $this->h($name . ': ' . self::t('use_' . strtolower($name))) . '</option>';
                    }
                }
                $type .= '</optgroup>';
            }
            $type .= '</select>';
        }
        $hint = isset($types[$current]) ? '<p class="dnsm-help">' . $this->th('example') . ' <span class="dnsm-mono" id="pdns-hint-' . $key . '">' . $this->h($types[$current]) . '</span></p>' : '';
        $ttl  = $value('ttl', PanelDnsRecordHb::TTL_DEFAULT);

        $out = $this->formOpen(
            $rec === null ? 'do-record-create' : 'do-record-update',
            ['zone_id' => $zoneId] + ($rec === null ? [] : ['record_id' => (int) ($rec['id'] ?? 0)]),
            'records',
            'id="pdns-record-' . $key . '"'
        )
            . ($error !== null ? '<div class="alert alert-danger" role="alert" id="pdns-error-' . $key . '">' . $this->h($error['text']) . '</div>' : '')
            . '<div class="dnsm-fields">'
            . $field($this->th('type'), $type)
            . $field($this->th('name'), $text('name', $value('name', '@'), 'type="text" maxlength="253" required ' . $plain, "pdns-at-{$key}"), '<p class="dnsm-help" id="pdns-at-' . $key . '">' . $this->th('name_at') . '</p>')
            . $field('<span class="pdns-value-label">' . $this->th(PanelDnsTextHb::VALUE_KEYS[$current] ?? 'value') . '</span>',
                $text('content', $guided ? '' : $value('content', ''), 'type="text" maxlength="4096" required ' . $plain . ($guided ? ' disabled' : ''), $hint !== '' ? "pdns-hint-{$key}" : ''), $hint, 'pdns-value', $guided ? ' hidden' : '');
        foreach ($known ? PanelDnsRecordHb::GUIDED : [] as $name => $fields) {
            $out .= $this->guidedHtml($name, $fields, $name === $current ? $typed + self::namedParts($name, $parts ?? []) : [], $name === $current ? (string) $raw : '', $name === $current, $field, $text);
        }
        // A type that is only shown keeps the priority it has, and most have none.
        $out .= !$known ? '' : $field($this->th('priority'), $text('priority', $value('priority', ''), 'type="number" min="0" max="65535"', "pdns-prio-{$key}"), '<p class="dnsm-help" id="pdns-prio-' . $key . '">' . $this->th('priority_help') . '</p>', 'pdns-priority');
        $note = $rec === null ? '' : PanelDnsRecordHb::note($rec);
        if ($notes && $note !== null) { // RECORD-NOTE-01: a note of the reseller is not shown and not replaced
            $out .= $field($this->th('note_label'), $text('note', (string) ($typed['note'] ?? $note), 'type="text" maxlength="' . PanelDnsRecordHb::noteMax() . '"', "pdns-note-{$key}"), '<p class="dnsm-help" id="pdns-note-' . $key . '">' . $this->th('note_help') . '</p>', 'dnsm-wide');
        }
        return $out . '</div>'
            // Opens by itself when the browser refuses the number in it.
            . '<details' . ($ttl !== (string) PanelDnsRecordHb::TTL_DEFAULT ? ' open' : '') . '><summary>' . self::icon('turn') . $this->th('ttl_label') . '</summary><div class="dnsm-narrow">'
            . $field($this->th('ttl_help'), $text('ttl', $ttl, 'type="number" min="60" max="86400" oninvalid="this.closest(\'details\').open=true"'))
            . '</div></details><div class="dnsm-actions dnsm-submit">'
            . '<button type="submit" class="btn btn-primary">' . $this->th($rec === null ? 'add_record' : 'save_record') . '</button>'
            . ($rec === null ? '' : $this->link($this->pageUrl('records', ['zone' => $zoneId]), self::t('cancel'), 'btn-default'))
            . '</div></form>' . $this->sawRefusal($error !== null);
    }

    /** @return array<string,string> the parts of a value under the names of their fields */
    private static function namedParts(string $type, array $parts): array
    {
        $out = [];
        foreach ($parts as $key => $value) {
            $out[strtolower("{$type}_{$key}")] = $value;
        }
        return $out;
    }

    /** The fields of one guided type; $now has their values by field name, $raw the one line. */
    private function guidedHtml(string $type, array $parts, array $now, string $raw, bool $on, \Closure $field, \Closure $text): string
    {
        $out = '<fieldset class="dnsm-wide" data-dnsm-parts="' . $type . '"' . ($on ? '' : ' hidden disabled') . '><legend>' . $this->th('type_settings', ['type' => $type]) . '</legend><div class="dnsm-parts">';
        foreach ($parts as $key => $part) {
            $name  = strtolower("{$type}_{$key}"); // also the key of its texts
            $value = (string) ($now[$name] ?? $part['default']);
            $help  = self::t($name . '_help');
            if (isset($part['options'])) {
                $html = '<select name="' . $name . '" class="form-control">';
                foreach ($part['options'] as $v => $label) {
                    $html .= '<option value="' . $v . '"' . ((string) $v === $value ? ' selected' : '') . '>' . $this->h($label !== '' ? $label : self::t("{$name}_{$v}")) . '</option>';
                }
                $html .= '</select>';
            } else {
                $html = $text($name, $value, 'type="text" maxlength="1024" autocapitalize="none" spellcheck="false"', $help !== '' ? "pdns-{$name}-help" : '');
            }
            $out .= $field($this->th($name), $html, $help !== '' ? '<p class="dnsm-help" id="pdns-' . $name . '-help">' . $this->h($help) . '</p>' : '');
        }
        $id = 'pdns-raw-' . strtolower($type);
        return $out . '</div><details' . ($raw !== '' ? ' open' : '') . '><summary>' . self::icon('turn') . $this->th('one_line') . '</summary>'
            . $field($this->th('whole_value'), $text('raw_content', $raw, 'type="text" maxlength="4096" autocapitalize="none" spellcheck="false"', $id),
                '<p class="dnsm-help" id="' . $id . '">' . $this->th('one_line_help') . ' ' . $this->th('example') . ' <span class="dnsm-mono">' . $this->h(PanelDnsTextHb::RECORD_TYPES[$type]) . '</span></p>')
            . '</details></fieldset>';
    }

    /** Remembers that a form on this page shows its own error. */
    private function sawRefusal(bool $shown): string
    {
        $this->refusedShown = $this->refusedShown || $shown;
        return '';
    }

    // ── Changes ───────────────────────────────────────────────────────────────

    /** What the customer entered in a record form. @return array<string,string> */
    private function typedRecord(): array
    {
        $typed = [];
        foreach (PanelDnsRecordHb::formFields() as $key) {
            if (is_scalar($this->post[$key] ?? null)) {
                $typed[$key] = mb_substr($this->input($this->post, $key), 0, 5000, 'UTF-8');
            }
        }
        return $typed;
    }

    /** Keep why a record form ('new' or the record's ID) was refused, for the form to show. */
    private function refuseRecord(string $form, string $why, string $field = ''): void
    {
        $this->refused['record-' . $form] = ['field' => $field, 'text' => $why];
    }

    /** The field PanelDNS names in a validation error, or ''. */
    private static function refusedField(array $resp): string
    {
        $named = is_array($resp['errors'] ?? null) ? array_keys($resp['errors']) : [];
        return (string) (array_values(array_intersect(['name', 'type', 'content', 'ttl', 'priority'], $named))[0] ?? '');
    }

    /** APPROVAL-01 (2.6.0): PanelDNS answers 202 when a person has to approve the change. */
    private function recordChanged(array $resp, string $done): void
    {
        (int) $resp['status'] === 202
            ? $this->changed('warning', self::t('approval_wait'))
            : $this->changed('success', $done);
    }

    private function doRecordCreate(): string
    {
        $zone = $this->zoneOf($this->post);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $this->get = ['zone' => (string) $zone['id']];
        $typed     = $this->typedRecord();
        $this->typed['record-new'] = $typed;
        try {
            $resp = $this->api->customerWrite('POST', '/api/v1/zones/' . (int) $zone['id'] . '/records', PanelDnsRecordHb::payload($typed));
            $resp['ok'] ? $this->recordChanged($resp, self::t('record_added')) : $this->refuseRecord('new', $this->apiError($resp), self::refusedField($resp));
        } catch (PanelDnsFieldErrorHb $e) {
            $this->refuseRecord('new', $e->getMessage(), $e->field);
        }
        return $this->renderRecords();
    }

    private function doRecordUpdate(): string
    {
        [$zoneId, $rec] = $this->ownRecord();
        if ($rec === null) {
            return $this->renderZonesList();
        }
        $id        = (int) $rec['id'];
        $typed     = $this->typedRecord();
        $this->get = ['zone' => (string) $zoneId, 'edit' => (string) $id];
        $this->typed['record-' . $id] = $typed;
        if (PanelDnsTextHb::recordLock($rec) !== '') {
            $this->refuseRecord((string) $id, self::t('locked'));
            return $this->renderRecords();
        }
        if (PanelDnsRecordHb::note($rec) === null) {
            unset($typed['note']); // RECORD-NOTE-01: the reseller's own note stays as it is
        }
        try {
            $resp = $this->api->customerWrite('PATCH', "/api/v1/zones/{$zoneId}/records/{$id}", PanelDnsRecordHb::payload($typed, (string) ($rec['type'] ?? '')));
            $resp['ok'] ? $this->recordChanged($resp, self::t('record_saved')) : $this->refuseRecord((string) $id, $this->apiError($resp), self::refusedField($resp));
        } catch (PanelDnsFieldErrorHb $e) {
            $this->refuseRecord((string) $id, $e->getMessage(), $e->field);
        }
        return $this->renderRecords();
    }

    private function doRecordDelete(): string
    {
        [$zoneId, $rec] = $this->ownRecord();
        if ($rec === null) {
            return $this->renderZonesList();
        }
        $this->get = ['zone' => (string) $zoneId];
        if (PanelDnsTextHb::recordLock($rec) !== '') {
            $this->flash('error', self::t('locked'));
            return $this->renderRecords();
        }
        $resp = $this->api->customerWrite('DELETE', "/api/v1/zones/{$zoneId}/records/" . (int) $rec['id']);
        $resp['ok'] ? $this->recordChanged($resp, self::t('record_deleted')) : $this->flash('error', $this->apiError($resp));
        return $this->renderRecords();
    }

    /**
     * FIX-H3: the submitted record, only when its domain is this account's and PanelDNS finds
     * it in that domain. @return array{0:int, 1:?array}
     */
    private function ownRecord(): array
    {
        $zoneId = (int) $this->input($this->post, 'zone_id');
        $id     = (int) $this->input($this->post, 'record_id');
        $rec    = $this->fetchOwnZone($zoneId) !== null ? $this->findRecord($zoneId, $id) : null;
        if ($rec === null) {
            $this->flash('error', self::t('not_found'));
        }
        return [$zoneId, $rec];
    }

    /** One record of a domain whose ownership was checked before, or null. */
    private function findRecord(int $zoneId, int $id): ?array
    {
        $resp = $id > 0 ? $this->api->get("/api/v1/zones/{$zoneId}/records/{$id}") : ['ok' => false];
        return $resp['ok'] && is_array($resp['data']) && (int) ($resp['data']['id'] ?? 0) === $id ? $resp['data'] : null;
    }
}
