<?php

/**
 * EMAIL-SETUP-01 (2.9.0): the DNS records for Google Workspace and Microsoft 365.
 *
 * plan() compares a domain's records with what the company asks for and lists the changes;
 * it changes nothing. The customer sees that list first, and it is worked out again from the
 * live records when they confirm.
 *
 * The values, read on 2026-12-24:
 *   Google MX     https://knowledge.workspace.google.com/admin/domains/set-up-mx-records-for-google-workspace
 *                 ("smtp.google.com", priority 1; the older aspmx records keep working)
 *   Google SPF    https://knowledge.workspace.google.com/admin/security/set-up-spf
 *   Microsoft     https://learn.microsoft.com/microsoft-365/domains/create-dns-records-at-any-dns-hosting-provider
 *                 https://learn.microsoft.com/microsoft-365/enterprise/external-domain-name-system-records
 *   Microsoft MX names ending in mx.microsoft (domains with DNSSEC)
 *                 https://learn.microsoft.com/exchange/security-and-compliance/how-dane-secures-email
 * The Microsoft mail server name is different for every customer, so it is asked for. The
 * DKIM and verification records are personal too; the customer copies those.
 */

final class PanelDnsEmailSetupHb
{
    const SERVICES = [
        'google'    => ['label' => 'Google Workspace', 'include' => 'include:_spf.google.com', 'spf' => 'v=spf1 include:_spf.google.com ~all'],
        'microsoft' => ['label' => 'Microsoft 365', 'include' => 'include:spf.protection.outlook.com', 'spf' => 'v=spf1 include:spf.protection.outlook.com -all'],
    ];

    const GOOGLE_MX = '/^(smtp\.google\.com|(alt[1-4]\.)?aspmx\.l\.google\.com|aspmx[2-5]\.googlemail\.com)$/D';

    /** RFC 7208, section 4.6.4: at most ten terms that need a lookup. */
    const SPF_LOOKUPS = 10;

    /** The customer's Microsoft mail server name, cleaned; null when it is not one. */
    public static function microsoftHost(string $typed): ?string
    {
        $host = strtolower(rtrim(trim($typed), '.'));
        return strlen($host) <= 253
            && preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*\.(mail\.protection\.outlook\.com|mx\.microsoft)$/D', $host) === 1
            ? $host : null;
    }

    /**
     * @param array  $records the domain's records from the API
     * @param string $mx      microsoftHost(), for Microsoft
     * @return array{changes: list<array>, already: list<string>, problems: list<string>, replaces: bool, hash: string}
     *   A change is {do: add|change|delete, id: int, name, type, content, priority: ?int, old: string}.
     */
    public static function plan(string $service, string $mx, array $records, string $zone): array
    {
        $rows = [];
        foreach ($records as $r) {
            if (!is_array($r)) continue;
            $rows[] = [
                'id'       => (int) ($r['id'] ?? 0),
                'name'     => PanelDnsRecordHb::relativeName((string) ($r['name'] ?? ''), $zone),
                'type'     => strtoupper((string) ($r['type'] ?? '')),
                'content'  => (string) ($r['content'] ?? ''),
                'priority' => isset($r['priority']) ? (int) $r['priority'] : null,
                'locked'   => PanelDnsTextHb::recordLock($r) !== '',
            ];
        }
        $plan = ['changes' => [], 'already' => [], 'problems' => [], 'replaces' => false];
        $change = static function (string $do, array $r, string $old = '') use (&$plan): void {
            $plan['changes'][] = ['do' => $do, 'id' => $r['id'] ?? 0, 'name' => $r['name'], 'type' => $r['type'],
                'content' => $r['content'], 'priority' => $r['priority'] ?? null, 'old' => $old];
        };
        $at = static fn (string $name): array => array_values(array_filter($rows, static fn (array $r) => $r['name'] === $name));

        // ── Where email arrives ──
        $want   = $service === 'google' ? ['content' => 'smtp.google.com', 'priority' => 1] : ['content' => $mx, 'priority' => 0];
        $have   = array_values(array_filter($at('@'), static fn (array $r) => $r['type'] === 'MX'));
        $host   = static fn (array $r): string => strtolower(rtrim(trim($r['content']), '.'));
        $right  = array_filter($have, static fn (array $r) => $service === 'google'
            ? preg_match(self::GOOGLE_MX, $host($r)) === 1 : $host($r) === $want['content']);
        $others = array_udiff($have, $right, static fn (array $a, array $b) => $a['id'] <=> $b['id']);
        $locked = array_filter($others, static fn (array $r) => $r['locked']);
        $delete = [];
        if ($locked !== []) {
            $plan['problems'][] = PanelDnsLangHb::t('email_mx_locked');
        } else {
            if ($right === []) {
                $change('add', ['name' => '@', 'type' => 'MX'] + $want);
            } else {
                $plan['already'][] = PanelDnsLangHb::t('email_mx_ok', ['service' => self::SERVICES[$service]['label']]);
            }
            $delete = $others; // after the new one is there, so email always has a server
        }

        // ── Who may send email (SPF): one record, always ──
        $include = self::SERVICES[$service]['include'];
        $spf     = array_values(array_filter($at('@'), static fn (array $r) => PanelDnsRecordHb::isSpf($r['type'], $r['content'])));
        if (count($spf) > 1 || ($spf !== [] && $spf[0]['type'] !== 'TXT')) {
            $plan['problems'][] = PanelDnsLangHb::t('email_spf_many');
        } elseif ($spf === []) {
            $change('add', ['name' => '@', 'type' => 'TXT', 'content' => self::SERVICES[$service]['spf']]);
        } else {
            $old    = PanelDnsRecordHb::txt($spf[0]['content']);
            $merged = self::mergeSpf($old, $include);
            if ($merged === $old) {
                $plan['already'][] = PanelDnsLangHb::t('email_spf_ok', ['service' => self::SERVICES[$service]['label']]);
            } elseif ($spf[0]['locked']) {
                $plan['problems'][] = PanelDnsLangHb::t('email_spf_locked', ['value' => $include]);
            } elseif ($merged === null) {
                $plan['problems'][] = PanelDnsLangHb::t('email_spf_full');
            } else {
                $change('change', ['content' => $merged] + $spf[0], $old);
            }
        }

        foreach ($delete as $r) $change('delete', $r);

        // ── Outlook finds its settings ──
        if ($service === 'microsoft') {
            $target = 'autodiscover.outlook.com';
            $have   = $at('autodiscover');
            $first  = $have[0] ?? null;
            if (count($have) === 1 && $first['type'] === 'CNAME' && $host($first) === $target) {
                $plan['already'][] = PanelDnsLangHb::t('email_outlook_ok');
            } elseif (array_filter($have, static fn (array $r) => $r['locked']) !== []) {
                $plan['problems'][] = PanelDnsLangHb::t('email_outlook_locked');
            } else {
                foreach ($have as $r) $change('delete', $r); // a CNAME cannot share its name
                $change('add', ['name' => 'autodiscover', 'type' => 'CNAME', 'content' => $target]);
            }
        }

        $plan['replaces'] = in_array('delete', array_column($plan['changes'], 'do'), true);
        $plan['hash']     = sha1((string) json_encode([$service, $plan['changes']]));
        return $plan;
    }

    /**
     * $spf with $include added in front of its "all" or "redirect"; $spf itself when it is
     * there already. One that is there with a "?", "~" or "-" becomes a plain one: the first
     * match counts, so a second one after it would do nothing. Null when that would need more lookups than SPF allows.
     */
    public static function mergeSpf(string $spf, string $include): ?string
    {
        $terms = preg_split('/\s+/', trim($spf)) ?: [];
        foreach ($terms as $t) {
            if (strtolower(ltrim($t, '+')) === $include) return $spf;
        }
        foreach ($terms as $n => $t) {
            if (strtolower(ltrim($t, '?~-')) === $include) return implode(' ', array_replace($terms, [$n => $include]));
        }
        $lookups = array_filter($terms, static fn (string $t) => preg_match('/^[+\-~?]?(include:|a([:\/]|$)|mx([:\/]|$)|ptr(:|$)|exists:)|^redirect=/i', $t) === 1);
        if (count($lookups) >= self::SPF_LOOKUPS) return null;

        $i = 0;
        while ($i < count($terms) && preg_match('/^([+\-~?]?all$|redirect=)/i', $terms[$i]) !== 1) $i++;
        array_splice($terms, $i, 0, [$include]);
        return implode(' ', $terms);
    }
}
