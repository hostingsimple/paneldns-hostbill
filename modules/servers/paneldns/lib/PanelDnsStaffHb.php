<?php

/**
 * What the module does for staff and for billing, apart from HostBill's own buttons:
 * a second DNS service for one client, signing in as a client, HostBill's synchronisation and
 * the daily counts for metered billing. For class paneldns only.
 *
 * File: includes/modules/Hosting/paneldns/lib/PanelDnsStaffHb.php
 */

trait PanelDnsStaffHb
{
    /** STAFF-LOGIN-01: the sign-in link that a staff action just made, for the page only. */
    private string $signIn = '';

    // ── A second service of the same client ───────────────────────────────────

    /**
     * SECOND-SERVICE-01 (2.9.0): the email is taken, and this same HostBill client has another
     * live service on this server. Make a second PanelDNS account for the same customer. It has
     * its own domains and limits, no password, and opens only from HostBill.
     *
     * HostBill's client id decides, never the email (SEC-LINK-01): the first account is the one
     * stored on the client's own service, which only staff can edit. PanelDNS checks that it is
     * one of this token's organisation, and gives the new account nothing of it but its address.
     *
     * @return array{id:int, first:int, problem:string}|null null when it does not apply, so that
     *   the taken email is reported as before
     */
    private function secondAccount(array $limits): ?array
    {
        $serviceId = $this->serviceId();
        $first     = $serviceId > 0 ? $this->firstAccountOfClient($serviceId) : 0;
        if ($first <= 0) {
            return null;
        }
        $stop = static fn (string $why): array => ['id' => 0, 'first' => $first, 'problem' => $why];

        $resp = $this->api->get("/api/v1/sub-clients/{$first}");
        if (!$resp['ok']) {
            return (int) $resp['status'] === 404 ? null
                : $stop('the account of this client\'s first DNS service could not be read: ' . self::plain((string) $resp['error']) . ' Run Create again.');
        }
        // A PanelDNS that does not know second services does not name the field.
        if (!is_array($resp['data']) || !array_key_exists('same_client_as_sub_client_id', $resp['data'])) {
            return null;
        }
        $same = [$first, (int) $resp['data']['same_client_as_sub_client_id'] ?: $first];

        // The service's number in the name tells the two apart, and finds an account that an
        // earlier Create made when its answer never arrived.
        $tag  = self::serviceTag($serviceId);
        $name = self::taggedName(self::clientName($this->client_data), $tag);

        $list = $this->api->getAllPages('/api/v1/sub-clients', ['search' => $tag], 5);
        $rows = $this->serviceRows();
        if (!$list['ok'] || $list['truncated'] || $rows === null) {
            return $stop('it could not be checked whether this second DNS service has an account already, so nothing was made. Run Create again.');
        }
        $used = array_map(static fn (array $row): int => (int) ($row['fields'][self::FIELD_SUB_CLIENT] ?? 0), $rows);
        foreach ($list['data'] as $account) {
            $id = is_array($account) ? (int) ($account['id'] ?? 0) : 0;
            if ($id > 0 && str_ends_with((string) ($account['name'] ?? ''), $tag) && !in_array($id, $used, true)
                && in_array((int) ($account['same_client_as_sub_client_id'] ?? 0), $same, true)) {
                $resp = $this->api->patchSubClient($id, ['status' => 'active'] + $limits);
                return $resp['ok'] ? ['id' => $id, 'first' => $first, 'problem' => '']
                    : $stop("sub-client #{$id} was made for this service before, but could not be made active: " . self::plain((string) $resp['error']));
            }
        }

        $resp = $this->api->createSubClient(['name' => $name, 'same_client_as_sub_client_id' => $first, 'status' => 'active'] + $limits);
        if (($resp['reason'] ?? null) === 'same_client_unavailable') {
            return null;
        }
        $id = $resp['ok'] ? (int) ($resp['data']['id'] ?? 0) : 0;
        if ($id > 0) {
            return ['id' => $id, 'first' => $first, 'problem' => ''];
        }
        return $stop($resp['ok'] || (int) $resp['status'] === 0 || (int) $resp['status'] >= 500
            ? 'PanelDNS gave no clear answer, so the account of this second DNS service may or may not exist. Run Create again: it looks for that account first.'
            : 'could not create the second sub-client: ' . self::plain((string) $resp['error']));
    }

    private static function serviceTag(int $serviceId): string
    {
        return "(service #{$serviceId})";
    }

    private static function taggedName(string $name, string $tag): string
    {
        return trim(mb_substr($name !== '' ? $name : 'DNS', 0, self::NAME_MAX - 1 - strlen($tag), 'UTF-8')) . ' ' . $tag;
    }

    /** The account of this client's oldest other live service on this server, or 0. */
    private function firstAccountOfClient(int $serviceId): int
    {
        $clientId = $this->clientId();
        $serverId = (int) ($this->account_details['server_id'] ?? 0);
        foreach ($clientId > 0 && $serverId > 0 ? ($this->serviceRows(0, $clientId) ?? []) : [] as $id => $row) {
            $account = $row['fields'] !== null && !self::looksOld($row['fields']) ? (int) ($row['fields'][self::FIELD_SUB_CLIENT] ?? 0) : 0;
            if ($id !== $serviceId && $account > 0 && $row['client_id'] === $clientId && $row['server_id'] === $serverId
                && in_array($row['status'], ['Active', 'Suspended'], true)) {
                return $account;
            }
        }
        return 0;
    }

    // ── Sign in as the client ─────────────────────────────────────────────────

    /** STAFF-LOGIN-01 (2.9.0): a link into this client's DNS control panel. It works once, for a minute. */
    private function staffLogin(): void
    {
        $id = $this->subClientId();
        if ($id <= 0) {
            $this->tell(false, 'PanelDNS: this service has no Sub-client ID, so there is no account to open.');
            return;
        }
        $url = $this->loginUrl();
        if ($url === null) {
            $this->tell(false, 'PanelDNS: no sign-in link could be made. A suspended account cannot be opened. The server\'s PHP error log says more.');
            return;
        }
        // The link itself goes to the page only: not to HostBill's messages and not to a log.
        $this->signIn = $url;
        $this->accountLog("PanelDNS: staff asked for a link to sign in as sub-client #{$id}.");
        $this->tell(true, "PanelDNS: the link for sub-client #{$id} works once, in the next minute. You will be signed in as this client, so what you change there is changed for them.");
    }

    /**
     * One line in HostBill's log of this service.
     *
     * hbm_log_account(), "anywhere from your module":
     * https://web.archive.org/web/20120927153324/http://dev.hostbillapp.com:80/additional-resources/errorevents-logging-in-hostbill/
     * (2012). Without it, or without a service, the line goes to the server's PHP error log.
     */
    private function accountLog(string $line): void
    {
        if ($this->serviceId() > 0 && function_exists('hbm_log_account')) {
            // A customer's text can be in it, and HostBill shows its log as a page.
            hbm_log_account($this->h($line), $this->serviceId());
            return;
        }
        $this->staffLog($line);
    }

    // ── HostBill's synchronisation ────────────────────────────────────────────

    /**
     * SYNC-01 (2.9.0): HostBill's Synchronize button. It compares what this returns with the
     * service: 'user' is '0' when the account does not exist, 'suspended' is '1' or '0', and
     * false means that it could not be read.
     *
     * https://web.archive.org/web/20130424011528/http://dev.hostbillapp.com/dev-kit/provisioning-modules/account-synchronization/
     * (2013). That page's 'domain' is left out: a PanelDNS account has no single domain.
     *
     * @return array{user?:string, suspended?:string}|false
     */
    public function getSynchInfo()
    {
        try {
            $id = $this->subClientId();
            if (!$this->api || $id <= 0 || $this->hasOldFields()) {
                return false;
            }
            $resp = $this->api->subClientSummary($id);
            if ((int) $resp['status'] === 404) {
                return ['user' => '0'];
            }
            $status = $resp['ok'] ? strtolower((string) ($resp['data']['sub_client']['status'] ?? '')) : '';
            return in_array($status, ['active', 'suspended'], true) ? ['suspended' => $status === 'suspended' ? '1' : '0'] : false;
        } catch (\Throwable $e) {
            $this->staffLog('the synchronisation stopped: ' . get_class($e) . ' at line ' . $e->getLine());
            return false;
        }
    }

    // ── Metered billing ───────────────────────────────────────────────────────

    /**
     * METERED-01 (2.9.0): the number of domains and records of each service whose product asks
     * for it, for HostBill's metered billing. The variables are in billing/metered.yml.
     *
     * https://api2.hostbillapp.com/invoices/meteredAddUsageBulk.html (2026)
     * https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/6160386/Metered+Billing
     *
     * These are totals of today, not what was added since yesterday, so the product must have
     * "Don't accumulate" on (see README.md). A count that could not be read is not reported,
     * and never as 0. Two services with one account are left out: both would pay for the same.
     *
     * One call per service, 50 a minute: the smallest PanelDNS plan allows 60, shared with the
     * customers. With more than METERED_PER_RUN services each day does the next part.
     */
    private function reportUsage(): ?string
    {
        $serverId = (int) ($this->account_details['server_id'] ?? 0);
        $accounts = [];
        foreach ($serverId > 0 ? ($this->serviceRows() ?? []) : [] as $id => $row) {
            $account = (int) ($row['fields'][self::FIELD_SUB_CLIENT] ?? 0);
            if ($account > 0 && $row['server_id'] === $serverId && in_array($row['status'], ['Active', 'Suspended'], true)) {
                $accounts[$id] = $account;
            }
        }
        $uses  = array_count_values($accounts);
        $wants = array_filter($accounts, function (int $account, int $id): bool {
            $service = $this->hostbill('getAccountDetails', ['id' => $id])['details'] ?? null;
            return is_array($service) && (int) ($service['id'] ?? 0) === $id && is_array($service['options'] ?? null)
                && self::isOn(self::optionValue($service['options'], 'option19'));
        }, ARRAY_FILTER_USE_BOTH);
        if ($wants === []) {
            return null;
        }
        $single = array_filter($wants, static fn (int $account): bool => $uses[$account] === 1);
        $batch  = self::turn($single, self::METERED_PER_RUN, intdiv(time(), 86400));
        $sent   = $unread = $refused = $down = 0;
        $first  = true;
        foreach ($batch as $id => $account) {
            $first ? $first = false : $this->pause();
            $resp   = $this->api->subClientSummary($account);
            $counts = [];
            foreach (['dns_domains' => 'zones', 'dns_records' => 'records'] as $variable => $key) {
                $count = $resp['ok'] ? ($resp['data']['usage'][$key] ?? null) : null;
                if (is_int($count) && $count >= 0) {
                    $counts[$variable] = ['qty' => $count];
                }
            }
            if (count($counts) === 2) {
                $down = 0;
                $this->hostbill('meteredAddUsageBulk', ['account_id' => $id, 'variables' => $counts]) !== null ? $sent++ : $refused++;
                continue;
            }
            $unread++;
            $status = (int) $resp['status'];
            if (in_array($status, [401, 403, 429], true) || (($status === 0 || $status >= 500) && ++$down >= 3)) {
                break;
            }
        }
        $line = "Usage for billing: {$sent} of " . count($wants) . ' services reported.';
        $line .= count($wants) > count($single) ? ' ' . (count($wants) - count($single)) . ' left out, because another service uses the same account.' : '';
        $line .= $unread > 0 ? " {$unread} could not be read from PanelDNS." : '';
        $line .= $refused > 0 ? " HostBill did not take {$refused}: does the product use metered billing with these variables?" : '';
        return $line . (count($single) > count($batch) ? ' The next days do the others.' : '');
    }

    /** At most $max of them, and tomorrow the next ones. @internal public for unit testing. */
    public static function turn(array $all, int $max, int $day): array
    {
        $count = count($all);
        if ($count <= $max) {
            return $all;
        }
        $from = ($day * $max) % $count;
        return array_slice($all, $from, $max, true) + array_slice($all, 0, max(0, $from + $max - $count), true);
    }

    protected function pause(): void
    {
        usleep(1200000);
    }
}
