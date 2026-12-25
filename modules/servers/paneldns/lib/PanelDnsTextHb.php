<?php

/**
 * CLIENT-TEXT-01 (2.9.0): what the customer's pages know about record types, and the words
 * for what PanelDNS answers. The texts themselves are in lang/ (LANG-01). Nothing here is HTML.
 */
final class PanelDnsTextHb
{
    /** Record types a customer can add => an example value. */
    const RECORD_TYPES = [
        'A'     => '203.0.113.10',
        'AAAA'  => '2001:db8::10',
        'CNAME' => 'shop.example.com',
        'ALIAS' => 'shop.example.com',
        'MX'    => 'mail.example.com',
        'TXT'   => 'v=spf1 include:example.com ~all',
        'NS'    => 'ns1.example.com',
        'SRV'   => '5 5060 sip.example.com',
        'CAA'   => '0 issue "letsencrypt.org"',
        'PTR'   => 'host.example.com',
        'TLSA'  => '3 1 1 9f86d081884c7d65…',
        'SSHFP' => '4 2 9f86d081884c7d65…',
        'HTTPS' => '1 . alpn="h2,h3"',
        'NAPTR' => '100 10 "u" "E2U+sip" "!^.*$!sip:info@example.com!" .',
    ];

    /** The usual types, first in the list. */
    const COMMON_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

    /** The types with a separate priority. */
    const PRIORITY_TYPES = ['MX', 'SRV'];

    /** RECORD-FORM-01: what the value of a type is; "Value" for the others. */
    const VALUE_KEYS = ['A' => 'value_ipv4', 'AAAA' => 'value_ipv6', 'CNAME' => 'value_points_to', 'ALIAS' => 'value_points_to',
        'MX' => 'value_mail_server', 'TXT' => 'value_text', 'NS' => 'value_nameserver', 'PTR' => 'value_points_to'];

    /** Words that belong to PanelDNS or the reseller, never to a customer. */
    const JARGON = '/panel\s*dns|sub-?client|organi[sz]ation|\borg\b|scope|token|\bapi\b|provider|platform|reseller|tenant|bearer|unauthenticated|unauthorized|quota|\bHTTP\b/i';

    /**
     * A known PanelDNS message => the text the customer reads. What the brackets in the pattern
     * find becomes `:max`.
     */
    const MESSAGES = [
        '/sub-client zone limit reached\s*\(\d+\/(\d+)\)/i' => 'api_domains_max',
        '/sub-client zone limit/i'                          => 'api_domains_full',
        '/zone limit reached/i'                             => 'api_full',
        '/record limit.*?\((\d+) records/i'                 => 'api_records_max',
        '/record limit/i'                                   => 'api_records_full',
        "/record type '([A-Z0-9]{1,12})' is not allowed/i"  => 'api_type',
        '/ALIAS records are not available/i'                => 'api_alias',
        '/ALIAS records can.t be used on a DNSSEC/i'        => 'api_alias_dnssec',
        '/has ALIAS records/i'                              => 'api_has_alias',
        '/\bsecondary zone\b/i'                             => 'api_secondary',
        '/protected|read-?only/i'                           => 'locked',
        '/suspended|frozen|freeze/i'                        => 'paused',
        '/need approval/i'                                  => 'api_import_approval',
        '/similar name is being created/i'                  => 'api_similar',
        '/is not permitted|public suffix|reverse zones|shared .*nameservers|classless reverse/i'
                                                            => 'api_name',
        '/dnssec is not available/i'                        => 'api_no_dnssec',
        '/no provider|provider not found/i'                 => 'api_not_live',
        '/contains no records/i'                            => 'api_file_empty',
        '/MX records require a priority/i'                  => 'api_mx_priority',
        '/server not found/i'                               => 'cannot_add',
    ];

    /** RECORD-LOCK-01: why a record cannot be changed here, or ''. */
    public static function recordLock(array $rec): string
    {
        if (!empty($rec['read_only'])) {
            return PanelDnsLangHb::t('lock_managed');
        }
        if (!empty($rec['is_protected'])) {
            return PanelDnsLangHb::t(strtoupper((string) ($rec['type'] ?? '')) === 'NS' ? 'lock_needed' : 'lock_protected');
        }
        return '';
    }

    /** A date from PanelDNS (ISO 8601) in this server's time zone. No month name: that needs a language. */
    public static function date(mixed $iso, bool $time = true): string
    {
        $iso = is_string($iso) ? trim($iso) : '';
        if ($iso === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($iso, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format($time ? 'Y-m-d H:i' : 'Y-m-d');
        } catch (\Throwable $e) {
            return '';
        }
    }
}
