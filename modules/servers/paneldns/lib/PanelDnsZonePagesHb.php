<?php

/**
 * What else a customer can see and do for one domain (2.9.0): its change history with undo
 * (HISTORY-01), web redirects (REDIRECTS-01), when its security certificates end and how many
 * DNS lookups it gets (ZONE-INFO-01).
 *
 * Each needs a recent PanelDNS, and some need the reseller's plan to include them. Where
 * PanelDNS answers 404 the feature is not there: its links are not shown, and there is never
 * an error on a customer's page (offered()).
 *
 * Used by class paneldns, which has the API client, the session, the form token and the
 * messages. Every domain in here is checked with fetchOwnZone() before anything is done.
 */
trait PanelDnsZonePagesHb
{
    // ── What this PanelDNS offers ─────────────────────────────────────────────

    /** @return array|null {v: mixed} what the session remembers under this name */
    private function remembered(string $what): ?array
    {
        $all = $this->session('facts');
        $hit = is_array($all) ? ($all[$what] ?? null) : null;
        return is_array($hit) && (int) ($hit['until'] ?? 0) > time() ? $hit : null;
    }

    private function remember(string $what, mixed $value, int $seconds): void
    {
        $all = &$this->session('facts');
        $all = array_filter(is_array($all) ? $all : [], static fn ($hit): bool => is_array($hit) && (int) ($hit['until'] ?? 0) > time());
        $all[$what] = ['v' => $value, 'until' => time() + $seconds];
    }

    /**
     * Does PanelDNS answer this path? A yes counts for an hour, a no for a quarter. When
     * PanelDNS is busy or down, the link is hidden and it is asked again a minute later, so a
     * slow PanelDNS does not hold up every page.
     */
    private function offered(string $feature, string $path, array $query): bool
    {
        $known = $this->remembered('offers-' . $feature);
        if ($known !== null) {
            return $known['v'] === true;
        }
        $resp = $this->api->get($path, $query);
        $this->rememberOffer($feature, $resp['ok'], $resp['ok'] || in_array((int) $resp['status'], [403, 404], true) ? null : 60);
        return $resp['ok'];
    }

    private function rememberOffer(string $feature, bool $yes, ?int $seconds = null): void
    {
        $this->remember('offers-' . $feature, $yes, $seconds ?? ($yes ? 3600 : 900));
    }

    private function hasHistory(int $zoneId): bool
    {
        return $this->offered('history', "/api/v1/zones/{$zoneId}/changes", ['per_page' => 1]);
    }

    private function hasRedirects(int $zoneId): bool
    {
        return $this->offered('redirects', '/api/v1/url-redirects', ['zone_id' => $zoneId, 'per_page' => 1]);
    }

    // ── Change history (HISTORY-01) ───────────────────────────────────────────

    /** The last 90 days, newest first. */
    private function renderHistory(): string
    {
        $zone = $this->zoneOf($this->get);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $zoneId = (int) $zone['id'];
        $name   = (string) ($zone['name'] ?? '');
        $page   = $this->search()['page'];
        $resp   = $this->api->get("/api/v1/zones/{$zoneId}/changes", ['page' => $page, 'per_page' => self::HISTORY_SHOWN]);
        if (!$resp['ok'] && (int) $resp['status'] === 404) {
            $this->rememberOffer('history', false);
            return $this->renderRecords();
        }
        if ($resp['ok']) {
            $this->rememberOffer('history', true);
        }
        $out = $this->zoneTop($zone, 'history') . '<h2>' . $this->th('hist_title', ['name' => $name]) . '</h2><p class="dnsm-intro">' . $this->th('hist_intro') . ' ' . $this->th('hist_note') . '</p>';
        if (!$resp['ok']) {
            return $out . $this->notice('danger', $this->apiError($resp)) . $this->link($this->pageUrl('history', ['zone' => $zoneId]), self::t('try_again'), 'btn-default btn-sm', '', 'sync');
        }
        $can  = $this->canChange() && ($zone['status'] ?? '') !== 'suspended';
        $rows = '';
        foreach (is_array($resp['data']) ? $resp['data'] : [] as $row) {
            $rows .= is_array($row) ? $this->changeRow($row, $zoneId, $name, $page, $can) : '';
        }
        if ($rows === '') {
            return $out . '<div class="dnsm-empty">' . self::tile('clock', true) . '<p>' . $this->th($page > 1 ? 'hist_empty_page' : 'hist_empty') . '</p></div>'
                . $this->pagerHtml('hist_pages', (int) ($resp['meta']['total'] ?? 0), self::HISTORY_SHOWN, $page, 'history', ['zone' => $zoneId]);
        }
        $head = '';
        foreach (['hist_when' => '', 'hist_what' => '', 'value' => '', 'actions' => ' class="dnsm-actions-cell"'] as $key => $class) {
            $head .= '<th role="columnheader" scope="col"' . $class . '>' . $this->th($key) . '</th>';
        }
        return $out . '<table class="table" role="table" aria-label="' . $this->th('history') . '"><thead role="rowgroup"><tr role="row">' . $head . '</tr></thead><tbody role="rowgroup">' . $rows . '</tbody></table>'
            . $this->pagerHtml('hist_pages', (int) ($resp['meta']['total'] ?? 0), self::HISTORY_SHOWN, $page, 'history', ['zone' => $zoneId]);
    }

    /** One change: only this module's own words and the customer's own records. */
    private function changeRow(array $row, int $zoneId, string $zoneName, int $page, bool $can): string
    {
        $before = is_array($row['before'] ?? null) ? $row['before'] : null;
        $after  = is_array($row['after'] ?? null) ? $row['after'] : null;
        $name   = (string) ($row['name'] ?? $after['name'] ?? $before['name'] ?? '');
        $type   = strtoupper((string) ($row['type'] ?? ''));
        $when   = PanelDnsTextHb::date(is_string($row['at'] ?? null) ? $row['at'] : null);
        $both   = $before !== null && $after !== null;
        $ttl    = $both && ($before['ttl'] ?? null) !== ($after['ttl'] ?? null);
        $side   = function (?array $r, string $label) use ($ttl, $both): string {
            if ($r === null) {
                return '';
            }
            $more = array_filter([
                in_array(strtoupper((string) ($r['type'] ?? '')), PanelDnsTextHb::PRIORITY_TYPES, true) && (string) ($r['priority'] ?? '') !== '' ? self::t('priority_n', ['n' => (string) $r['priority']]) : '',
                $ttl ? self::t('hist_ttl', ['n' => (string) ($r['ttl'] ?? '')]) : '',
            ]);
            return '<div>' . ($both ? '<span class="dnsm-help">' . $this->th($label) . '</span> ' : '') . '<div><span class="dnsm-mono">' . $this->h($r['content'] ?? '') . '</span>'
                . implode('', array_map(fn (string $m): string => ' <span class="dnsm-help">' . $this->h($m) . '</span>', $more)) . '</div></div>';
        };
        $renamed = $both && ($before['name'] ?? '') !== ($after['name'] ?? '');
        $id      = (int) ($row['id'] ?? 0);
        $blocked = match ((string) ($row['undo_blocked'] ?? '')) {
            'changed_since'  => self::t('hist_changed_since'),
            'already_undone' => self::t('hist_undone_before'),
            'protected'      => self::t('hist_locked'),
            default          => '',
        };
        $undo = match (true) {
            $can && ($row['can_undo'] ?? false) === true && $id > 0 => $this->formOpen('do-undo', ['zone_id' => $zoneId, 'change_id' => $id, 'pdnsp' => $page], 'history')
                . '<button type="submit" class="btn btn-default btn-sm" aria-label="' . $this->th('undo_label', ['when' => $when, 'type' => $type, 'host' => self::fullName($name, $zoneName)]) . '">' . $this->th('undo') . '</button></form>',
            $blocked !== '' => '<span class="dnsm-help">' . $this->h($blocked) . '</span>',
            default         => '',
        };
        return '<tr role="row"><td role="cell" data-label="' . $this->th('hist_when') . '" data-plain><span class="dnsm-date">' . $this->h($when) . '</span><div class="dnsm-help">'
            . $this->th('hist_by', ['who' => self::t(match ((string) ($row['made_by'] ?? '')) {
                'you'      => 'hist_you',
                'provider' => 'hist_team',
                'system'   => 'hist_auto',
                default    => 'hist_other',
            })]) . '</div></td><td role="cell" data-label="' . $this->th('hist_what') . '" data-plain><div class="dnsm-what">'
            . $this->doneHtml($before === null ? 'add' : ($after === null ? 'delete' : 'change'), self::t(match ((string) ($row['action'] ?? '')) {
                'record.created' => 'hist_added',
                'record.deleted' => 'hist_deleted',
                default          => 'hist_changed',
            })) . ' ' . $this->typeHtml($type) . '</div> <div class="dnsm-mono">' . $this->hostHtml($name, $zoneName) . '</div>'
            . ($renamed ? '<div class="dnsm-help">' . $this->th('hist_was_name', ['name' => self::fullName((string) ($before['name'] ?? '@'), $zoneName)]) . '</div>' : '')
            . (!empty($row['undo_of']) ? '<div class="dnsm-help">' . $this->th('hist_is_undo') . '</div>' : '')
            . '</td><td role="cell" data-label="' . $this->th('value') . '" data-plain><div' . ($both ? ' class="dnsm-diff"' : '') . '>' . $side($before, 'hist_before') . $side($after, 'hist_after')
            . '</div></td><td role="cell" class="dnsm-actions-cell">' . $undo . '</td></tr>';
    }

    /**
     * PanelDNS looks the change up inside this domain, and only undoes it when the record is
     * still as that change left it.
     */
    private function doUndo(): string
    {
        $zone = $this->zoneOf($this->post);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $zoneId    = (int) $zone['id'];
        $this->get = ['zone' => (string) $zoneId, 'pdnsp' => $this->input($this->post, 'pdnsp')];
        $change    = $this->input($this->post, 'change_id');
        if (preg_match('/^[1-9]\d{0,17}$/D', $change) !== 1) {
            $this->flash('error', self::t('not_found'));
            return $this->renderHistory();
        }
        $resp = $this->api->customerWrite('POST', "/api/v1/zones/{$zoneId}/changes/{$change}/undo");
        if (!$resp['ok']) {
            $why = (int) $resp['status'] === 409 ? self::t(match ((string) $resp['reason']) {
                'changed_since'  => 'undo_changed_since',
                'already_undone' => 'undo_already',
                'not_undoable'   => 'undo_not_possible',
                'undo_pending'   => 'undo_waiting',
                default          => 'refused',
            }) : $this->apiError($resp);
            $this->flash('error', self::t('undo_failed') . ' ' . $why);
            return $this->renderHistory();
        }
        // APPROVAL-01: 202 is not done yet.
        (int) $resp['status'] === 202 ? $this->changed('warning', self::t('undo_approval'))
            : $this->changed('success', self::t('undo_done') . ' ' . self::t('spread'));
        return $this->renderHistory();
    }

    // ── Web redirects (REDIRECTS-01) ──────────────────────────────────────────

    /**
     * REDIRECT-ZONE-01: the web redirects of this domain. PanelDNS keeps them for the whole
     * account, so each row must name this domain: whatever else comes back is left out.
     *
     * @return array{resp:array, rows:list<array>}
     */
    private function zoneRedirects(int $zoneId): array
    {
        $resp = $this->api->getAllPages('/api/v1/url-redirects', ['zone_id' => $zoneId, 'per_page' => 100], 5);
        return ['resp' => $resp, 'rows' => array_values(array_filter($resp['data'], static fn (array $r): bool => self::isOfZone($r, $zoneId)))];
    }

    private static function isOfZone(array $redirect, int $zoneId): bool
    {
        $id = $redirect['zone_id'] ?? null;
        return $zoneId > 0 && (is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id === $zoneId;
    }

    /** @param array|null $form the form as it was sent, after a failure */
    private function renderRedirects(?array $form = null): string
    {
        $zone = $this->zoneOf($this->get);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $zoneId = (int) $zone['id'];
        $name   = (string) ($zone['name'] ?? '');
        $list   = $this->zoneRedirects($zoneId);
        if (!$list['resp']['ok'] && (int) $list['resp']['status'] === 404) {
            $this->rememberOffer('redirects', false);
            return $this->renderRecords();
        }
        if ($list['resp']['ok']) {
            $this->rememberOffer('redirects', true);
        }
        $live   = $this->zoneState($zone)['live'];
        $can    = $live && $this->canChange() && self::takesRecords($zone);
        $editId = $form === null ? (int) $this->input($this->get, 'edit') : $form['id'];
        $rows   = '';
        $found  = false;
        foreach ($list['rows'] as $r) {
            $row = self::redirectRow($r);
            if ($editId > 0 && $row['id'] === $editId) {
                $found = true;
                // The address and the kind never come from the form.
                $form = ['host' => $row['host'], 'parked' => $row['parked']] + ($form ?? $row + ['name' => '']);
            }
            $rows .= '<tr role="row"><td role="cell" data-label="' . $this->th('redirect_from') . '" data-plain class="dnsm-mono">' . $this->hostHtml($row['host'], $name) . '</td>'
                . '<td role="cell" data-label="' . $this->th('redirect_to') . '" data-plain><div class="dnsm-to">' . self::icon('arrow') . '<div>' . ($row['parked'] ? $this->th('redirect_parked') : '<span class="dnsm-mono">' . $this->h($row['target']) . '</span>') . '</div></div></td>'
                . '<td role="cell" data-label="' . $this->th('status') . '" data-plain><span class="dnsm-pill" data-s="' . $row['tone'] . '">' . $this->h($row['state']) . '</span>' . ($row['help'] !== '' ? '<div class="dnsm-help">' . $this->h($row['help']) . '</div>' : '') . '</td>'
                . ($can ? '<td role="cell" class="dnsm-actions-cell"><div class="dnsm-actions">'
                    . $this->link($this->pageUrl('redirects', ['zone' => $zoneId, 'edit' => $row['id']]), self::t('edit'), 'btn-default btn-sm', self::t('redirect_edit_label', ['name' => $row['host']]), 'edit')
                    . $this->link($this->pageUrl('redirect-delete', ['zone' => $zoneId, 'redirect' => $row['id']]), self::t('delete'), 'btn-sm dnsm-quiet', self::t('redirect_delete_label', ['name' => $row['host']]), 'trash') . '</div></td>' : '') . '</tr>';
        }
        if ($editId > 0 && !$found && $list['resp']['ok']) {
            $this->flash('warning', self::t('redirect_gone'));
            $form = null;
        }

        $out = $this->zoneTop($zone, 'redirects') . '<h2>' . $this->th('redirects_title', ['name' => $name]) . '</h2><p class="dnsm-intro">' . $this->th('redirects_intro') . '</p>'
            . ($live ? '' : $this->notice('warning', self::t('zone_not_live')));
        if (!$list['resp']['ok']) {
            return $out . $this->notice('danger', $this->apiError($list['resp'])) . $this->link($this->pageUrl('redirects', ['zone' => $zoneId]), self::t('try_again'), 'btn-default btn-sm', '', 'sync');
        }
        if ($rows === '') {
            $out .= '<div class="dnsm-empty">' . self::tile('redirect', true) . '<p>' . $this->th('redirects_empty') . '</p></div>';
        } else {
            $head = '';
            foreach (['redirect_from' => ' class="dnsm-w-from"', 'redirect_to' => ' class="dnsm-w-to"', 'status' => ''] + ($can ? ['actions' => ' class="dnsm-actions-cell"'] : []) as $key => $class) {
                $head .= '<th role="columnheader" scope="col"' . $class . '>' . $this->th($key) . '</th>';
            }
            $out .= '<table class="table dnsm-rows" role="table" aria-label="' . $this->th('redirects') . '"><thead role="rowgroup"><tr role="row">' . $head . '</tr></thead><tbody role="rowgroup">' . $rows . '</tbody></table>';
        }
        return $out . ($can ? $this->redirectFormHtml($zoneId, $name, $form ?? ['id' => 0, 'name' => '', 'host' => '', 'target' => '', 'code' => 301, 'keep_path' => false, 'keep_query' => false, 'enabled' => true, 'parked' => false]) : '');
    }

    private function redirectFormHtml(int $zoneId, string $zoneName, array $form): string
    {
        $new    = $form['id'] === 0;
        $parked = !empty($form['parked']);
        $tick   = fn (string $name, string $label): string => '<label class="dnsm-check"><input type="checkbox" name="' . $name . '" value="1"' . (!empty($form[$name]) ? ' checked' : '') . '> <span>' . $this->th($label) . '</span></label>';
        $plain  = 'class="form-control" autocapitalize="none" spellcheck="false" autocomplete="off"';

        $out = '<section class="dnsm-section dnsm-panel" aria-labelledby="dnsm-redirect-title"><div class="dnsm-ph">' . self::tile('redirect', true) . '<h3 id="dnsm-redirect-title">'
            . ($new ? $this->th('redirect_add') : $this->th('redirect_edit', ['name' => $form['host']])) . '</h3></div>'
            . $this->formOpen($new ? 'do-redirect-create' : 'do-redirect-update', ['zone_id' => $zoneId] + ($new ? [] : ['redirect_id' => $form['id']]), 'redirects');
        if ($new) {
            $out .= '<div class="dnsm-pair"><div class="form-group"><label for="pdns-from">' . $this->th('name') . '</label><input type="text" id="pdns-from" name="name" value="' . $this->h($form['name']) . '" maxlength="253" aria-describedby="pdns-from-help" ' . $plain . '>'
                . '<p class="dnsm-help" id="pdns-from-help">' . $this->th('name_help', ['name' => $zoneName]) . ' ' . $this->th('example') . ' <span class="dnsm-mono">www</span></p></div>' . self::icon('arrow');
        }
        if (!$parked) {
            $out .= '<div class="form-group' . ($new ? '' : ' dnsm-narrow') . '"><label for="pdns-to">' . $this->th('redirect_target') . '</label><input type="text" inputmode="url" id="pdns-to" name="target" value="' . $this->h($form['target']) . '" maxlength="2048" required aria-describedby="pdns-to-help" ' . $plain . '>'
                . '<p class="dnsm-help" id="pdns-to-help">' . $this->th('redirect_target_help') . '</p></div>';
        }
        $out .= $new ? '</div>' : '';
        if (!$parked) {
            $out .= '<div class="form-group dnsm-narrow"><label for="pdns-code">' . $this->th('redirect_kind') . '</label><select class="form-control" id="pdns-code" name="code" aria-describedby="pdns-code-help">';
            foreach ([301, 302, 307, 308] as $code) {
                // The two rare ones only when the redirect has one of them.
                $out .= $code > 302 && $form['code'] !== $code ? '' : '<option value="' . $code . '"' . ($form['code'] === $code ? ' selected' : '') . '>' . $this->th('redirect_' . $code) . '</option>';
            }
            $out .= '</select><p class="dnsm-help" id="pdns-code-help">' . $this->th('redirect_kind_help') . '</p></div>'
                . $tick('keep_path', 'redirect_keep_path') . $tick('keep_query', 'redirect_keep_query');
        }
        return $out . ($new ? '<div class="dnsm-after">' . $this->notice('warning', self::t('redirect_replaces')) . '</div>' : $tick('enabled', 'redirect_enabled'))
            . '<div class="dnsm-actions dnsm-submit"><button type="submit" class="btn btn-primary">' . $this->th($new ? 'redirect_add' : 'redirect_save') . '</button>'
            . ($new ? '' : $this->link($this->pageUrl('redirects', ['zone' => $zoneId]), self::t('cancel'), 'btn-default')) . '</div></form></section>';
    }

    /**
     * What the customer sees of a redirect. PanelDNS also sends its own DNS targets, a check
     * value and the text of each check; those are for the reseller and stay here.
     */
    private static function redirectRow(array $r): array
    {
        $enabled = ($r['enabled'] ?? false) === true;
        $works   = is_array($r['status'] ?? null) && ($r['status']['ok'] ?? null) === true;
        return [
            'id'         => (int) ($r['id'] ?? 0),
            'host'       => (string) ($r['hostname'] ?? ''),
            'target'     => (string) ($r['target_url'] ?? ''),
            'parked'     => ($r['mode'] ?? '') === 'parked',
            'code'       => (int) ($r['status_code'] ?? 301),
            'keep_path'  => !empty($r['keep_path']),
            'keep_query' => !empty($r['keep_query']),
            'enabled'    => $enabled,
            'state'      => self::t(!$enabled ? 'redirect_off' : ($works ? 'redirect_works' : 'redirect_not_yet')),
            'tone'       => !$enabled ? 'mute' : ($works ? 'ok' : 'warn'),
            'help'       => $enabled && !$works ? self::t('redirect_not_yet_help') : '',
        ];
    }

    /** FORM-KEEP-01: the redirect form as the customer sent it. */
    private function postedRedirect(int $id): array
    {
        $text = fn (string $key, int $max): string => mb_substr(mb_scrub($this->input($this->post, $key), 'UTF-8'), 0, $max, 'UTF-8');
        return [
            'id'         => $id,
            'name'       => $text('name', 253),
            'target'     => $text('target', 2048),
            'code'       => (int) $this->input($this->post, 'code'),
            'keep_path'  => $this->input($this->post, 'keep_path') === '1',
            'keep_query' => $this->input($this->post, 'keep_query') === '1',
            'enabled'    => $id === 0 || $this->input($this->post, 'enabled') === '1',
        ];
    }

    /**
     * REDIRECT-ZONE-01: the redirect, read again, when it is one of this domain; else null.
     * PanelDNS finds a redirect by its id in the whole account, so before every change its
     * own zone_id is compared here, whatever the form says.
     *
     * @return array{0:?array, 1:string} the redirect, or why there is none
     */
    private function ownRedirect(int $zoneId, int $id): array
    {
        $resp = $id > 0 ? $this->api->get("/api/v1/url-redirects/{$id}", ['zone_id' => $zoneId]) : null;
        $r    = $resp !== null && $resp['ok'] && is_array($resp['data']) ? $resp['data'] : null;
        if ($r !== null && (int) ($r['id'] ?? 0) === $id && self::isOfZone($r, $zoneId)) {
            return [$r, ''];
        }
        return [null, $resp === null || $resp['ok'] ? self::t('not_found') : $this->apiError($resp)];
    }

    /** Add a redirect, or change one. */
    private function doRedirectSave(bool $new): string
    {
        $zone = $this->zoneOf($this->post);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $zoneId    = (int) $zone['id'];
        $id        = $new ? 0 : (int) $this->input($this->post, 'redirect_id');
        $this->get = ['zone' => (string) $zoneId];
        if (!$new && $id <= 0) { // must not become a new one
            $this->flash('error', self::t('not_found'));
            return $this->renderRedirects();
        }
        if (!self::takesRecords($zone) || !$this->zoneState($zone)['live']) {
            return $this->renderRedirects();
        }
        $form = $this->postedRedirect($id);
        $fail = function (string $why) use ($form): string {
            $this->flash('error', self::t('redirect_not_saved') . ' ' . $why);
            return $this->renderRedirects($form);
        };
        $old = null;
        if ($id > 0) {
            [$old, $why] = $this->ownRedirect($zoneId, $id);
            if ($old === null) {
                return $fail($why);
            }
        }
        try {
            $host = $old !== null ? (string) ($old['hostname'] ?? '') : self::redirectHost($form['name'], (string) ($zone['name'] ?? ''));
            $body = $old !== null && ($old['mode'] ?? '') === 'parked' ? [] : [
                'target_url'  => self::redirectTarget($form['target'], $host),
                'status_code' => in_array($form['code'], [301, 302, 307, 308], true) ? $form['code'] : 301,
                'keep_path'   => $form['keep_path'],
                'keep_query'  => $form['keep_query'],
            ];
        } catch (\InvalidArgumentException $e) {
            return $fail($e->getMessage());
        }

        if ($old !== null) {
            $resp = $this->api->customerWrite('PATCH', "/api/v1/url-redirects/{$id}", $body + ['enabled' => $form['enabled'], 'zone_id' => $zoneId]);
        } else {
            $why = $this->redirectHostRefusal($host, (string) ($zone['name'] ?? ''), $zoneId);
            if ($why !== null) {
                return $fail($why);
            }
            $resp = $this->api->customerWrite('POST', '/api/v1/url-redirects', $body + [
                'hostname' => $host, 'mode' => 'redirect', 'enabled' => true, 'manage_records' => true, 'zone_id' => $zoneId,
            ]);
        }
        if (!$resp['ok']) {
            return $fail($this->redirectRefusal($resp));
        }
        if ($old === null && (!is_array($resp['data']) || !self::isOfZone($resp['data'], $zoneId))) {
            return $fail($this->undoMisplacedRedirect((array) $resp['data'], $host));
        }

        // They name DNS servers and records PanelDNS could not write: for staff.
        $raw      = json_decode((string) $resp['raw_body'], true);
        $warnings = array_filter(is_array($raw) && is_array($raw['warnings'] ?? null) ? $raw['warnings'] : [], static fn ($w): bool => is_string($w) && $w !== '');
        if ($warnings !== []) {
            $this->staffLog("the web redirect {$host} of service #" . $this->serviceId() . ' was saved, with a warning: ' . mb_substr(implode(' ', $warnings), 0, 300, 'UTF-8'));
            $this->changed('warning', self::t('redirect_saved_partly'));
        } else {
            $this->changed('success', self::t($old !== null ? 'redirect_saved' : 'redirect_added', ['name' => $host]));
        }
        return $this->renderRedirects();
    }

    private function renderRedirectDelete(): string
    {
        $zone = $this->zoneOf($this->get);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $zoneId = (int) $zone['id'];
        [$redirect, $why] = $this->canChange() ? $this->ownRedirect($zoneId, (int) $this->input($this->get, 'redirect')) : [null, self::t('service_suspended')];
        if ($redirect === null) {
            $this->flash('error', $why);
            return $this->renderRedirects();
        }
        $row = self::redirectRow($redirect);
        $about = ['name' => $row['host']];
        return $this->nav('zones', true) . '<div class="dnsm-narrow dnsm-panel"><h2>' . $this->th('redirect_delete_title', $about) . '</h2>'
            . $this->notice('warning', self::t('redirect_delete_help', $about) . (empty($redirect['records_managed']) ? '' : ' ' . self::t('redirect_delete_records', $about)))
            . $this->formOpen('do-redirect-delete', ['zone_id' => $zoneId, 'redirect_id' => $row['id']], 'redirects')
            . $this->deleteOrKeep(self::t('redirect_delete_button'), $this->pageUrl('redirects', ['zone' => $zoneId]));
    }

    private function doRedirectDelete(): string
    {
        $zone = $this->zoneOf($this->post);
        if ($zone === null) {
            return $this->renderZonesList();
        }
        $zoneId    = (int) $zone['id'];
        $this->get = ['zone' => (string) $zoneId];
        [$redirect, $why] = $this->ownRedirect($zoneId, (int) $this->input($this->post, 'redirect_id'));
        if ($redirect !== null) {
            // DELETE has no body, so zone_id goes in the address.
            $resp = $this->api->customerWrite('DELETE', '/api/v1/url-redirects/' . (int) $redirect['id'] . "?zone_id={$zoneId}");
            $why  = $resp['ok'] ? '' : $this->redirectRefusal($resp);
        }
        $why === '' ? $this->changed('success', self::t('redirect_deleted', ['name' => (string) ($redirect['hostname'] ?? '')]))
            : $this->flash('error', self::t('redirect_not_deleted') . ' ' . $why);
        return $this->renderRedirects();
    }

    /** The address a redirect is for: "" or @ is the domain itself. @throws \InvalidArgumentException */
    private static function redirectHost(string $name, string $zoneName): string
    {
        $name = rtrim(strtolower($name), '.');
        $zone = strtolower($zoneName);
        $host = $name === '' || $name === '@' || $name === $zone ? $zone : (str_ends_with($name, '.' . $zone) ? $name : "{$name}.{$zone}");
        $sub  = $host === $zone ? [] : explode('.', substr($host, 0, -strlen($zone) - 1));
        foreach ($sub as $label) {
            if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D', $label) !== 1) {
                throw new \InvalidArgumentException(self::t('err_name'));
            }
        }
        if ($zone === '' || strlen($host) > 253 || count($sub) > self::REDIRECT_LABELS) {
            throw new \InvalidArgumentException(self::t('err_name'));
        }
        return $host;
    }

    /** Where it goes: a public web address. PanelDNS checks it again. @throws \InvalidArgumentException */
    private static function redirectTarget(string $url, string $host): string
    {
        if ($url === '') {
            throw new \InvalidArgumentException(self::t('redirect_no_target'));
        }
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $url) !== 1) {
            $url = 'https://' . $url;
        }
        $parts = parse_url($url);
        $to    = is_array($parts) ? strtolower(rtrim((string) ($parts['host'] ?? ''), '.')) : '';
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1 || !str_contains($to, '.')
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException(self::t('redirect_bad_target'));
        }
        if ($to === strtolower($host)) {
            throw new \InvalidArgumentException(self::t('redirect_loop'));
        }
        return $url;
    }

    /**
     * REDIRECT-ZONE-01: may this address get a redirect here? Not when a part of the domain is
     * a zone of its own: www.shop.example.com belongs to shop.example.com, which another
     * customer of the reseller can hold. PanelDNS compares this too when it gets zone_id, but
     * an older one ignores that field and picks the zone from the address alone.
     */
    private function redirectHostRefusal(string $host, string $zoneName, int $zoneId): ?string
    {
        foreach ($this->zoneRedirects($zoneId)['rows'] as $r) {
            if (strtolower((string) ($r['hostname'] ?? '')) === $host) {
                return self::t('redirect_exists', ['name' => $host]);
            }
        }
        for ($name = $host; $name !== strtolower($zoneName); $name = substr($name, strpos($name, '.') + 1)) {
            $resp = $this->api->get('/api/v1/zones', ['name' => $name]);
            if (!$resp['ok'] || !is_array($resp['data'])) {
                return self::t('check_failed');
            }
            foreach ($resp['data'] as $z) {
                // An API without the filter answers with a list of other names.
                if (is_array($z) && strtolower((string) ($z['name'] ?? '')) === $name) {
                    return self::t('unavailable');
                }
            }
        }
        return null;
    }

    /**
     * REDIRECT-ZONE-01: PanelDNS put the new redirect somewhere else. That takes a change
     * between the check and the create, on a PanelDNS that ignores zone_id. Take it back.
     */
    private function undoMisplacedRedirect(array $redirect, string $host): string
    {
        $id   = (int) ($redirect['id'] ?? 0);
        $gone = $id > 0 && $this->api->delete("/api/v1/url-redirects/{$id}")['ok'];
        $this->staffLog("the web redirect {$host} (#{$id}) was not made in the domain of service #" . $this->serviceId()
            . ($gone ? ' and was deleted again' : ' and could not be deleted: check it in PanelDNS'));
        return self::t('unavailable');
    }

    /** Why PanelDNS refused, in the customer's words. Its own text goes to the log. */
    private function redirectRefusal(array $resp): string
    {
        $shown = $this->apiError($resp);
        return match (true) {
            $resp['reason'] === 'approval_required'    => self::t('redirect_approval'),
            $resp['reason'] === 'hostname_not_in_zone' => self::t('unavailable'),
            (int) $resp['status'] === 422              => self::t('redirect_refused'),
            (int) $resp['status'] === 404              => self::t('redirect_none'),
            default                                    => $shown,
        };
    }

    // ── Certificates and lookups (ZONE-INFO-01) ───────────────────────────────

    /** @return array{alerts:string, more:string} what needs attention, and the rest */
    private function zoneFacts(array $zone): array
    {
        $line = fn (string $icon, string $text): string => '<p class="dnsm-fact">' . self::icon($icon) . '<span>' . $this->h($text) . '</span></p>';
        $out  = ['alerts' => '', 'more' => ''];
        foreach ($this->certificates((int) $zone['id']) as $c) {
            $c['bad'] ? $out['alerts'] .= $this->lineNotice('warning', $c['short'], $c['text']) : $out['more'] .= $line('lock', $c['text']);
        }
        $lookups = $this->lookups((int) $zone['id']);
        $out['more'] .= $lookups !== '' ? $line('chart', $lookups) : '';
        return $out;
    }

    /**
     * When the security certificates of this domain's websites end, those that need attention
     * first, at most five. [] when PanelDNS does not say, or the plan does not include it.
     *
     * @return list<array{bad:bool, text:string, short:string}>
     */
    private function certificates(int $zoneId): array
    {
        $rows = $this->zoneInfo('certificates', $zoneId, function () use ($zoneId): array {
            $resp = $this->api->get("/api/v1/zones/{$zoneId}/expiry", ['kind' => 'certificate', 'per_page' => 100]);
            $none = $resp['ok'] && ($resp['meta']['certificates'] ?? null) !== true;
            $rows = [];
            foreach ($resp['ok'] && !$none && is_array($resp['data']) ? $resp['data'] : [] as $r) {
                if (is_array($r) && ($r['kind'] ?? '') === 'certificate' && (int) ($r['zone_id'] ?? 0) === $zoneId
                    && in_array($r['status'] ?? '', ['ok', 'mismatch'], true) && is_int($r['days_left'] ?? null) && is_string($r['expires_at'] ?? null)) {
                    $rows[] = ['host' => (string) ($r['host'] ?? ''), 'mismatch' => $r['status'] === 'mismatch', 'at' => $r['expires_at']];
                }
            }
            return [$resp, $none, $rows];
        });

        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $left = (strtotime($r['at']) ?: 0) - time();
            $key  = match (true) {
                $left < 0          => 'cert_ended',
                $r['mismatch']     => 'cert_mismatch',
                $left < 30 * 86400 => 'cert_ends',
                default            => 'cert_ok',
            };
            $out[] = ['bad' => $key !== 'cert_ok', 'left' => $left, 'text' => self::t($key, ['name' => $r['host'], 'date' => PanelDnsTextHb::date($r['at'])]),
                'short' => $key === 'cert_ok' ? '' : self::t($key . '_short', ['date' => PanelDnsTextHb::date($r['at'], false)])];
        }
        usort($out, static fn (array $a, array $b): int => [$b['bad'], $a['left']] <=> [$a['bad'], $b['left']]);
        return array_slice($out, 0, 5);
    }

    /** "DNS lookups in the last 24 hours: 1,234" (a total only), or '' when PanelDNS does not count them. */
    private function lookups(int $zoneId): string
    {
        $n = $this->zoneInfo('lookups', $zoneId, function () use ($zoneId): array {
            $resp = $this->api->get("/api/v1/zones/{$zoneId}/query-logs/summary", ['hours' => 24]);
            $n    = $resp['ok'] ? ($resp['data']['per_minute']['totals']['queries'] ?? null) : null;
            return [$resp, false, is_int($n) && $n >= 0 ? $n : null]; // no number is not 0
        });
        return is_int($n) ? self::t('lookups_day', ['count' => PanelDnsLangHb::number($n)]) : '';
    }

    /**
     * One fact about a domain, remembered for a quarter of an hour. A 404, or $none, means this
     * plan does not have it, so other domains are not asked either. Any other failure is
     * remembered for a minute.
     *
     * @param \Closure(): array{0:array, 1:bool, 2:mixed} $read the answer, "not in this plan", the fact
     */
    private function zoneInfo(string $what, int $zoneId, \Closure $read): mixed
    {
        $offer = $this->remembered('offers-' . $what);
        if ($offer !== null && $offer['v'] === false) {
            return null;
        }
        $hit = $this->remembered("{$what}-{$zoneId}");
        if ($hit !== null) {
            return $hit['v'];
        }
        [$resp, $none, $value] = $read();
        if ($none || (int) $resp['status'] === 404) {
            $this->rememberOffer($what, false);
            return null;
        }
        $this->remember("{$what}-{$zoneId}", $value, $resp['ok'] || (int) $resp['status'] === 403 ? 900 : 60);
        return $value;
    }
}
