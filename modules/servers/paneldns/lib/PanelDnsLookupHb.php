<?php

/**
 * SCAN-01 / NS-CHANGE-01 (2.9.0): what the internet says about a customer's domain today.
 *
 * Asks this server's own DNS resolver only, and only about names inside the given domain
 * (one of the customer's zones): a fixed list of common names, plus names in the same
 * domain that a found record points to. Nothing here runs on the records page; the caller
 * does it when the customer asks and keeps the answer.
 *
 * dns_get_record() has no timeout argument
 * (https://www.php.net/manual/en/function.dns-get-record.php). The resolver's is set with
 * RES_OPTIONS (https://man7.org/linux/man-pages/man5/resolv.conf.5.html) for the length of
 * a lookup, and the whole scan stops at SECONDS, at MAX_LOOKUPS and after a few lookups in a
 * row without an answer.
 */

final class PanelDnsLookupHb
{
    /** No new lookup starts after this many seconds. */
    const SECONDS      = 8.0;
    const MAX_LOOKUPS  = 110;
    const MAX_ROWS     = 50;
    const MAX_EXTRA    = 10;
    const MAX_FAILURES = 3;

    /** Common names of websites and services: CNAME, else A and AAAA. */
    const HOSTS = [
        'www', 'mail', 'webmail', 'smtp', 'imap', 'pop', 'autodiscover', 'autoconfig', 'ftp', 'shop', 'store', 'blog',
        'app', 'api', 'portal', 'support', 'm', 'cdn', 'static', 'dev', 'staging', 'vpn', 'remote',
    ];

    /** Names that hold email settings: CNAME, else TXT. */
    const TEXTS = [
        '_dmarc', 'default._domainkey', 'google._domainkey', 'selector1._domainkey', 'selector2._domainkey',
        'k1._domainkey', '_mta-sts', '_smtp._tls',
    ];

    /** Names of services: SRV. */
    const SERVICES = ['_autodiscover._tcp', '_submission._tcp', '_imaps._tcp', '_sip._tls', '_sipfederationtls._tcp'];

    /**
     * @internal test seam: fn (string $name, string $type): array|false, like dns_get_record()
     * @var null|\Closure
     */
    public static $resolver = null;

    /** @internal test seam: seconds, as microtime(true) @var null|\Closure */
    public static $clock = null;

    private float $end;
    private int $lookups = 0;
    private int $failed = 0;
    private int $inARow = 0;
    private bool $stopped = false;

    private function __construct(private string $domain, float $seconds)
    {
        $this->domain = strtolower(rtrim(trim($domain), '.'));
        $this->end    = self::now() + $seconds;
    }

    public static function available(): bool
    {
        return self::$resolver !== null || function_exists('dns_get_record');
    }

    /**
     * The nameservers the domain uses now, lower-cased; null when there was no usable answer.
     *
     * @return string[]|null
     */
    public static function nameservers(string $domain): ?array
    {
        $self = new self($domain, 2.0);
        $out  = array_column($self->ask('@', 'NS') ?? [], 'content');
        sort($out);
        return $out === [] ? null : array_values(array_unique($out));
    }

    /**
     * @return array{rows: list<array{name:string,type:string,content:string,ttl:int,priority:?int}>, complete: bool, answered: bool}
     *   `complete` is false when the time or a limit ran out, or a lookup got no answer
     */
    public static function scan(string $domain): array
    {
        $s    = new self($domain, self::SECONDS);
        $rows = [];
        $add  = function (?array $found) use (&$rows): void {
            foreach ($found ?? [] as $r) $rows[$r['name'] . ' ' . $r['type'] . ' ' . $r['priority'] . ' ' . $r['content']] ??= $r;
        };

        foreach (['A', 'AAAA', 'MX', 'TXT', 'CAA'] as $type) $add($s->ask('@', $type));

        // A name nobody uses: when it answers, the domain has a "*" record, and every name
        // with that same answer comes from it.
        $any      = 'dns-check-' . bin2hex(random_bytes(6));
        $wildcard = $s->host($any);
        $add(array_map(static fn (array $r) => ['name' => '*'] + $r, $wildcard));
        // A "*" CNAME answers for text records too; without one, "*" can have texts of its own.
        $texts = ($wildcard[0]['type'] ?? '') === 'CNAME' ? $wildcard : ($s->ask($any, 'TXT') ?? []);
        $add(array_map(static fn (array $r) => ['name' => '*'] + $r, $texts));
        // Sorted: a DNS server can give the same records in another order each time.
        $same = static function (array $list): array {
            $out = array_map(static fn (array $r) => $r['type'] . ' ' . $r['content'], $list);
            sort($out);
            return $out;
        };

        $queue = self::HOSTS;
        $extra = 0;
        $follow = function () use (&$queue, &$rows, &$extra, $s): void {
            foreach ($rows as $r) {
                if (!in_array($r['type'], ['MX', 'CNAME', 'SRV'], true)) continue;
                $parts = explode(' ', $r['content']);
                $name  = $s->relative((string) end($parts));
                if ($name === null || $name === '@' || in_array($name, $queue, true) || $extra >= self::MAX_EXTRA) continue;
                $queue[] = $name;
                $extra++;
            }
        };
        foreach (self::SERVICES as $name) $add($s->ask($name, 'SRV'));
        foreach (self::TEXTS as $name) {
            $found = $s->ask($name, 'CNAME') ?: ($s->ask($name, 'TXT') ?? []);
            if ($texts === [] || $same($found) !== $same($texts)) $add($found);
        }
        $follow();
        for ($i = 0; $i < count($queue); $i++) {
            $found = $s->host($queue[$i]);
            if ($wildcard !== [] && $same($found) === $same($wildcard)) continue;
            $add($found);
            $follow();
        }

        $all = array_values($rows);
        return [
            'rows'     => array_slice($all, 0, self::MAX_ROWS),
            'complete' => !$s->stopped && $s->failed === 0 && count($all) <= self::MAX_ROWS && $extra < self::MAX_EXTRA,
            'answered' => $s->lookups > $s->failed,
        ];
    }

    /** @return list<array> CNAME, else A and AAAA */
    private function host(string $name): array
    {
        $cname = $this->ask($name, 'CNAME') ?? [];
        return $cname !== [] ? $cname : array_merge($this->ask($name, 'A') ?? [], $this->ask($name, 'AAAA') ?? []);
    }

    /** One lookup; null when it was not made or got no answer. @return list<array>|null */
    private function ask(string $name, string $type): ?array
    {
        if ($this->stopped || self::now() >= $this->end || $this->lookups >= self::MAX_LOOKUPS) {
            $this->stopped = true;
            return null;
        }
        $this->lookups++;
        $answer = self::resolve(($name === '@' ? '' : $name . '.') . $this->domain, $type);
        if ($answer === false) {
            $this->failed++;
            if (++$this->inARow >= self::MAX_FAILURES) $this->stopped = true;
            return null;
        }
        $this->inARow = 0;

        $out = [];
        foreach ($answer as $r) {
            if (!is_array($r) || ($r['type'] ?? '') !== $type) continue;
            $content = match ($type) {
                'A'     => (string) ($r['ip'] ?? ''),
                'AAAA'  => (string) ($r['ipv6'] ?? ''),
                'TXT'   => (string) ($r['txt'] ?? ''),
                'CAA'   => (int) ($r['flags'] ?? 0) . ' ' . strtolower((string) ($r['tag'] ?? '')) . ' "' . (string) ($r['value'] ?? '') . '"',
                'SRV'   => (int) ($r['weight'] ?? 0) . ' ' . (int) ($r['port'] ?? 0) . ' ' . self::hostName($r['target'] ?? ''),
                default => self::hostName($r['target'] ?? ''),
            };
            if (trim($content) === '') continue;
            $out[] = [
                'name'     => $name,
                'type'     => $type,
                'content'  => mb_scrub($content, 'UTF-8'),
                // The remaining life of a cached answer says nothing, so the normal value.
                'ttl'      => PanelDnsRecordHb::TTL_DEFAULT,
                'priority' => $type === 'MX' || $type === 'SRV' ? (int) ($r['pri'] ?? 0) : null,
            ];
        }
        return $out;
    }

    private static function hostName($v): string
    {
        $v = strtolower(trim((string) $v));
        return $v === '.' ? '.' : rtrim($v, '.');
    }

    /** A host name as a name of this domain, or null when it is outside it. */
    private function relative(string $host): ?string
    {
        $host = rtrim($host, '.');
        if ($host === $this->domain) return '@';
        return str_ends_with($host, '.' . $this->domain) ? substr($host, 0, -strlen($this->domain) - 1) : null;
    }

    private static function now(): float
    {
        return self::$clock !== null ? (float) (self::$clock)() : microtime(true);
    }

    /** @return array|false */
    private static function resolve(string $name, string $type)
    {
        if (self::$resolver !== null) return (self::$resolver)($name, $type);

        $const = 'DNS_' . $type; // DNS_CAA is missing on some platforms
        if (!function_exists('dns_get_record') || !defined($const)) return [];

        $env    = function_exists('putenv') ? getenv('RES_OPTIONS') : null;
        $quiet  = static fn (): bool => true; // no answer is a normal outcome here, not a warning
        if ($env !== null) putenv('RES_OPTIONS=timeout:1 attempts:1');
        set_error_handler($quiet);
        try {
            return dns_get_record($name . '.', constant($const)); // the dot: never this server's search domain
        } finally {
            restore_error_handler();
            if ($env !== null) putenv($env === false ? 'RES_OPTIONS' : 'RES_OPTIONS=' . $env);
        }
    }
}
