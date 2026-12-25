<?php

/**
 * PanelDnsApi — HTTP client for the PanelDNS API, used by the paneldns HostBill module
 * (reseller tier, /api/v1).
 *
 * Conventions:
 *   - No Composer, no namespaces (lives in shared/ copied into the module).
 *   - cURL only (no Guzzle).
 *   - HTTPS only, and the certificate is always checked.
 *   - IPv4 only, to a public address that is checked before anything is sent.
 *   - Returns ['ok' => bool, 'status' => int, 'data' => array|null, 'error' => string|null, …].
 *   - The API key, passwords and login links are never logged.
 *
 * This file is adapted from the WHMCS counterpart (shared/PanelDnsApi.php in
 * the paneldns-whmcs monorepo) with all WHMCS-specific calls removed.
 */

class PanelDnsApiHb
{
    const MODE_PLATFORM = 'platform';
    const MODE_RESELLER = 'reseller';

    /**
     * UA-VERSION-01 (v2.5.3): the module's release version, sent in the User-Agent. PanelDNS
     * names the integration an org uses from the `paneldns-hostbill/` prefix. Up to 2.5.2 this
     * was a separate constant that always said 1.0.0. Equal to the module class's $version.
     */
    const MODULE_VERSION = '2.9.1';

    /** @var string */ private $baseUrl;
    /** @var string */ private $apiKey;
    /** @var string */ private $mode;
    /** @var int */    private $timeout = 15;

    /** @var callable|null */ private $logger;

    /**
     * @param string        $baseUrl   Full base URL, e.g. https://my.paneldns.io
     * @param string        $apiKey    Platform API key (Bearer token)
     * @param string        $mode      'platform' or 'reseller'
     * @param callable|null $logger    Optional callable(string $action, array $request, mixed $response): void
     */
    public function __construct(
        string $baseUrl,
        string $apiKey,
        string $mode = self::MODE_PLATFORM,
        ?callable $logger = null
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey  = $apiKey;
        $this->mode    = $mode === self::MODE_PLATFORM ? self::MODE_PLATFORM : self::MODE_RESELLER;
        $this->logger  = $logger;
    }

    /** Returns the URL prefix used for this mode. */
    public function prefix(): string
    {
        return $this->mode === self::MODE_PLATFORM ? '/platform/v1' : '/api/v1';
    }

    /**
     * Stable opaque identifier for THIS server+key+mode tuple.
     * Used for cache keys so two servers with different keys don't collide.
     * Never includes the raw key.
     */
    public function identityHash(): string
    {
        return substr(hash('sha256', $this->baseUrl . '|' . $this->mode . '|' . $this->apiKey), 0, 16);
    }

    // ── Generic HTTP ──────────────────────────────────────────────────────────

    public function get(string $path, array $query = []): array
    {
        $url = $this->baseUrl . $path . (!empty($query) ? '?' . http_build_query($query) : '');
        return $this->request('GET', $url);
    }

    public function post(string $path, array $body = []): array
    {
        return $this->request('POST', $this->baseUrl . $path, $body);
    }

    public function put(string $path, array $body = []): array
    {
        return $this->request('PUT', $this->baseUrl . $path, $body);
    }

    public function patch(string $path, array $body = []): array
    {
        return $this->request('PATCH', $this->baseUrl . $path, $body);
    }

    public function delete(string $path): array
    {
        return $this->request('DELETE', $this->baseUrl . $path);
    }

    /** ON-BEHALF-01: PanelDNS then says "you" for this change in the customer's own history. */
    const ON_BEHALF_HEADER = 'X-PanelDNS-On-Behalf-Of: sub-client';

    private bool $onBehalf = false;

    /**
     * ON-BEHALF-01 (2.9.0): a change the customer makes here, as opposed to one by staff or by the
     * module itself. An older PanelDNS ignores the header.
     */
    public function customerWrite(string $method, string $path, ?array $body = null): array
    {
        $this->onBehalf = true;
        try {
            return $this->request(strtoupper($method), $this->baseUrl . $path, $body);
        } finally {
            $this->onBehalf = false;
        }
    }

    /** @return string[] headers that differ per call */
    protected function callHeaders(): array
    {
        return $this->onBehalf ? [self::ON_BEHALF_HEADER] : [];
    }

    /**
     * QUEUE-FULL-01: a 429 that is not about speed: too many changes to this zone wait for
     * approval. Waiting a minute does not help, and other calls work.
     */
    private static function isQueueFull(int $status, string $raw): bool
    {
        return $status === 429 && stripos($raw, 'pending changes') !== false;
    }

    // ── Health / status ───────────────────────────────────────────────────────

    public function ping(): array
    {
        return $this->mode === self::MODE_PLATFORM
            ? $this->get('/platform/v1/ping')
            : $this->get('/api/ping');
    }

    public function licenceStatus(): array
    {
        return $this->get('/api/v1/licence-status');
    }

    // ── Platform tier helpers ─────────────────────────────────────────────────

    public function plans(): array { return $this->get('/platform/v1/plans'); }

    public function getLegalVersion(): array { return $this->get('/platform/v1/legal-version'); }

    /**
     * SEC-LINK-01: PanelDNS 3.104.1+ answers 409 reason=owner_email_exists when
     * owner.email already belongs to a PanelDNS account, and creates nothing. Callers
     * must surface that to the admin and stop. Never retry with a modified email, and
     * never fall back to looking the account up by email and attaching it.
     */
    public function createOrg(array $data): array { return $this->post('/platform/v1/orgs', $data); }

    public function getOrg(int $id): array { return $this->get("/platform/v1/orgs/{$id}"); }

    public function patchOrg(int $id, array $d): array { return $this->patch("/platform/v1/orgs/{$id}", $d); }

    public function changePlan(int $id, int $planId): array
    {
        return $this->put("/platform/v1/orgs/{$id}/plan", ['plan_id' => $planId]);
    }

    public function suspendOrg(int $id): array { return $this->post("/platform/v1/orgs/{$id}/suspend"); }

    public function unsuspendOrg(int $id): array { return $this->post("/platform/v1/orgs/{$id}/unsuspend"); }

    public function terminateOrg(int $id): array { return $this->delete("/platform/v1/orgs/{$id}"); }

    public function orgSummary(int $id): array { return $this->get("/platform/v1/orgs/{$id}/summary"); }

    /**
     * SEC-SSO-01: takes the org ID only. It used to accept an optional user_email and
     * forward it, which let whoever controlled that string choose which PanelDNS user
     * the SSO token logged in as. A billing-system email is client-entered and
     * unverified, so it must never pick the identity. PanelDNS 3.104.1+ answers 403
     * reason=sso_refused_platform_admin when the resolved user is a platform admin.
     */
    public function mintOrgSsoToken(int $id): array
    {
        return $this->post("/platform/v1/orgs/{$id}/sso-token");
    }

    // ── Reseller tier helpers ─────────────────────────────────────────────────

    public function summary(): array { return $this->get('/api/v1/summary'); }

    public function nameservers(): array { return $this->get('/api/v1/org/nameservers'); }

    public function getResellerLegalVersion(): array { return $this->get('/api/v1/legal-version'); }

    public function createSubClient(array $data): array { return $this->post('/api/v1/sub-clients', $data); }

    public function patchSubClient(int $id, array $data): array { return $this->patch("/api/v1/sub-clients/{$id}", $data); }

    public function deleteSubClient(int $id): array { return $this->delete("/api/v1/sub-clients/{$id}"); }

    public function subClientSummary(int $id): array { return $this->get("/api/v1/sub-clients/{$id}/summary"); }

    /**
     * ZONE-LINK-01 (2.8.1): with $zoneId the link opens that zone. PanelDNS refuses a zone of
     * another sub-client (reason zone_not_of_sub_client); one older than 3.245.0 does not know the
     * field and opens the list of zones.
     */
    public function mintSubClientSsoToken(int $id, ?int $zoneId = null): array
    {
        return $this->post("/api/v1/sub-clients/{$id}/sso-token", $zoneId !== null ? ['zone_id' => $zoneId] : []);
    }

    /** SETUP-CHECK-01: what this API token may do. An older PanelDNS answers 404. */
    public function tokenInfo(): array { return $this->get('/api/v1/token'); }

    // ── Internals ─────────────────────────────────────────────────────────────

    public static function userAgent(): string
    {
        return 'paneldns-hostbill/' . self::MODULE_VERSION;
    }

    /** RATE-429-01: longest wait taken from a Retry-After header, in seconds. */
    const MAX_RETRY_AFTER = 300;

    /**
     * RATE-429-01: identity hash => time until which PanelDNS asked us to stay quiet.
     *
     * @var array<string, int>
     */
    private static array $blockedUntil = [];

    /** @internal for tests. */
    public static function resetRateLimit(): void
    {
        self::$blockedUntil = [];
    }

    private function request(string $method, string $url, ?array $body = null): array
    {
        $identity = $this->identityHash();
        $wait     = (self::$blockedUntil[$identity] ?? 0) - time();
        if ($wait > 0) {
            return self::shapeResponse(429, '', $wait);
        }

        // SSRF-PIN-01: the address is resolved once, checked before anything is sent, and
        // cURL connects to exactly that address.
        $target = self::targetFor($url, fn (string $host): array => $this->resolveHost($host));
        if (is_string($target)) {
            $this->logCall($method, $url, $body, 0, null, $target);
            return ['error' => $target] + self::shapeResponse(0, '');
        }

        $res    = $this->transport($method, $url, $body, $target[0]);
        $status = (int) $res['status'];
        $raw    = (string) $res['body'];
        $err    = (string) $res['curl_error'];
        $this->logCall($method, $url, $body, $status, $raw, $err);

        if ($err !== '') {
            // The cURL text names hosts and addresses: it is in the log, not in the result.
            return ['error' => 'Could not connect to PanelDNS.'] + self::shapeResponse(0, '');
        }

        $retryAfter = null;
        if ($status === 429 && !self::isQueueFull($status, $raw)) {
            $retryAfter = self::retryAfterSeconds($res['retry_after']);
            self::$blockedUntil[$identity] = time() + $retryAfter;
        }

        return self::shapeResponse($status, $raw, $retryAfter);
    }

    /**
     * One HTTP request, to the address in $pin only. Tests replace this method.
     *
     * @param string $pin "host:port:ip" for CURLOPT_RESOLVE; '' when the host is an address
     * @return array{status:int, body:string, curl_error:string, retry_after:?string}
     */
    protected function transport(string $method, string $url, ?array $body, string $pin): array
    {
        $retryAfter = null;
        $headers    = [
            'Accept: application/json',
            'Authorization: Bearer ' . $this->apiKey,
            'User-Agent: ' . self::userAgent(),
            ...$this->callHeaders(),
        ];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            // TLS-01: the certificate is always checked.
            CURLOPT_SSL_VERIFYPEER => 1,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$retryAfter): int {
                if (stripos($line, 'retry-after:') === 0) {
                    $retryAfter = trim(substr($line, 12));
                }
                return strlen($line);
            },
        ];
        if ($pin !== '') {
            $opts[CURLOPT_RESOLVE] = [$pin];
        }
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $headers[] = 'Content-Type: application/json';
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;

        $ch = curl_init();
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        // PHP8-CURL-01: the handle is freed by refcount; curl_close() is deprecated in PHP 8.5.
        return [
            'status'      => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body'        => is_string($raw) ? $raw : '',
            'curl_error'  => (string) curl_error($ch),
            'retry_after' => $retryAfter,
        ];
    }

    /** @return string[] The host's IPv4 addresses. Tests replace this method. */
    protected function resolveHost(string $host): array
    {
        return gethostbynamel($host) ?: [];
    }

    const PROBLEM_ADDRESS    = 'The server address is not a valid https:// address.';
    const PROBLEM_UNRESOLVED = 'The server address could not be found.';
    const PROBLEM_PRIVATE    = 'The server address points to a private network, which is not allowed.';

    /**
     * SSRF-PIN-01: may this URL be called? HTTPS only, no user name in it, and every
     * address of the host must be public.
     *
     * @param callable(string): string[] $resolve
     * @return string|array{0:string} a PROBLEM_* text, or [CURLOPT_RESOLVE entry or '']
     */
    private static function targetFor(string $url, callable $resolve): string|array
    {
        $parts = parse_url($url);
        $host  = strtolower((string) ($parts['host'] ?? ''));
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $host) !== 1) {
            return self::PROBLEM_ADDRESS;
        }

        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $ips  = $isIp ? [$host] : $resolve($host);
        if ($ips === []) {
            return self::PROBLEM_UNRESOLVED;
        }
        foreach ($ips as $ip) {
            if (self::isPrivateIp((string) $ip)) {
                return self::PROBLEM_PRIVATE;
            }
        }
        return [$isIp ? '' : $host . ':' . (int) ($parts['port'] ?? 443) . ':' . $ips[0]];
    }

    /** What is wrong with the server address, or null. Sends nothing. */
    public function addressProblem(): ?string
    {
        $target = self::targetFor($this->baseUrl . '/', fn (string $host): array => $this->resolveHost($host));
        return is_string($target) ? $target : null;
    }

    private static function retryAfterSeconds(?string $header): int
    {
        $header = trim((string) $header);
        $time   = $header !== '' && !ctype_digit($header) ? strtotime($header) : false;
        $secs   = ctype_digit($header) ? (int) $header : ($time !== false ? $time - time() : 60);
        return max(1, min(self::MAX_RETRY_AFTER, $secs));
    }

    /**
     * Turn a status code and raw body into the result array every caller uses.
     *
     * SEC-LINK-01: 'reason' carries PanelDNS's machine-readable refusal code and 'errors'
     * Laravel's per-field validation messages, so callers can tell an email conflict apart
     * from any other failure without parsing the human-readable message.
     *
     * @internal public for unit testing.
     */
    public static function shapeResponse(int $status, string $raw, ?int $retryAfter = null): array
    {
        $decoded = json_decode($raw !== '' ? $raw : 'null', true);
        $body    = is_array($decoded) ? $decoded : [];
        $ok      = $status >= 200 && $status < 300 && !empty($body['ok']);

        return [
            'ok'          => $ok,
            'status'      => $status,
            'data'        => is_array($decoded) ? ($body['data'] ?? $body) : null,
            'error'       => $ok ? null : self::errorText($body, $status, $retryAfter),
            'reason'      => match (true) {
                self::isQueueFull($status, $raw)                 => 'approval_queue_full',
                !$ok && is_string($body['reason'] ?? null)       => $body['reason'],
                default                                          => null,
            },
            'errors'      => (!$ok && is_array($body['errors'] ?? null)) ? $body['errors'] : null,
            // DELETE-WARN-01: a 200 zone delete can carry a `warning` (the DNS server refused).
            'warning'     => ($ok && is_string($body['warning'] ?? null)) ? $body['warning'] : null,
            // PAGE-01: list endpoints carry {page, per_page, total}; getAllPages() follows it.
            'meta'        => is_array($body['meta'] ?? null) ? $body['meta'] : null,
            'retry_after' => $status === 429 ? ($retryAfter ?? 60) : null,
            'raw_body'    => $raw,
        ];
    }

    /**
     * ERR-TEXT-01: why a call failed. PanelDNS explains a refusal in `error`, and wrong
     * input in `message` and `errors` ({"field": ["text"]}).
     */
    private static function errorText(array $body, int $status, ?int $retryAfter): string
    {
        if ($status === 429) {
            return 'Too many requests. Try again in ' . ($retryAfter ?? 60) . ' seconds.';
        }

        $fields = [];
        foreach (is_array($body['errors'] ?? null) ? $body['errors'] : [] as $messages) {
            $first = is_array($messages) ? reset($messages) : $messages;
            if (is_string($first) && trim($first) !== '') {
                $fields[] = trim($first);
            }
        }
        $text = implode(' ', $fields);
        foreach (['error', 'message'] as $key) {
            if ($text === '' && is_string($body[$key] ?? null)) {
                $text = trim($body[$key]);
            }
        }
        if ($text === '') {
            return $status === 0 ? 'Could not connect to PanelDNS.' : "HTTP {$status}";
        }
        return mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text), 0, 500, 'UTF-8');
    }

    /** PAGE-01: hard stop for getAllPages(), so a bad `meta` can never loop for ever. */
    const MAX_PAGES = 100;

    /**
     * PAGE-01: fetch every page of a list endpoint.
     *
     * `/api/v1/zones` and `/api/v1/sub-clients` page at a fixed 50 and ignore `per_page`;
     * `/zones/{id}/records` honours `per_page` 1-500. Stops when `page * meta.per_page`
     * reaches `meta.total`, on an empty page, on a body without `meta` (one page), or at
     * $maxPages, in which case `truncated` is true.
     *
     * @return array{ok: bool, data: array<int, array>, error: ?string, status: int, retry_after: ?int, truncated: bool}
     */
    public function getAllPages(string $path, array $query = [], int $maxPages = self::MAX_PAGES): array
    {
        $items    = [];
        $maxPages = max(1, $maxPages);

        for ($page = 1; $page <= $maxPages; $page++) {
            $resp = $this->get($path, $query + ['page' => $page]);
            if (!$resp['ok']) {
                return ['ok' => false, 'data' => $items, 'error' => $resp['error'] ?? null,
                        'status' => (int) ($resp['status'] ?? 0), 'retry_after' => $resp['retry_after'] ?? null,
                        'truncated' => false];
            }

            // A page of rows is a JSON array; an object body is not.
            $data = $resp['data'];
            $rows = (is_array($data) && array_keys($data) === array_keys(array_values($data))) ? $data : [];
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $items[] = $row;
                }
            }

            $meta    = is_array($resp['meta'] ?? null) ? $resp['meta'] : null;
            $total   = (int) ($meta['total'] ?? 0);
            $perPage = (int) ($meta['per_page'] ?? 0);
            if ($meta === null || $rows === [] || $perPage <= 0 || $page * $perPage >= $total) {
                return ['ok' => true, 'data' => $items, 'error' => null, 'status' => (int) $resp['status'],
                        'retry_after' => null, 'truncated' => false];
            }
        }

        return ['ok' => true, 'data' => $items, 'error' => null, 'status' => 200, 'retry_after' => null, 'truncated' => true];
    }

    /**
     * NS-EFFECTIVE-01: the nameservers to show a customer, from a
     * GET /api/v1/org/nameservers `data` body.
     *
     * PanelDNS 3.152.0+ sends `effective`: the org's verified white-label names, else its
     * server group's, else the platform defaults. `nameservers` is the configured
     * white-label set, verified or not. A server without `effective` is older, and then
     * `nameservers` is all there is.
     *
     * @return string[]
     */
    public static function nameserversFrom($data): array
    {
        if (!is_array($data)) {
            return [];
        }
        return self::nameList(array_key_exists('effective', $data) ? $data['effective'] : ($data['nameservers'] ?? []));
    }

    /** A list from the API as trimmed, non-empty, unique names. @return string[] */
    public static function nameList($list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $name) {
            $name = is_scalar($name) ? trim((string) $name) : '';
            if ($name !== '') {
                $out[] = $name;
            }
        }
        return array_values(array_unique($out));
    }

    // ── Logging ───────────────────────────────────────────────────────────────

    /** Names whose values are never logged. */
    const SECRET_KEY = '/pass(?:word|phrase)?|secret|token|api[_-]?key|authori[sz]ation|access[_-]?hash|login[_-]?url|sso[_-]?url/i';

    /**
     * LOG-01: hand one call to the logger, if there is one. A successful answer is logged by
     * its status only: it holds customer data. A failed one adds PanelDNS's error text.
     */
    private function logCall(string $method, string $url, ?array $body, int $status, ?string $raw, ?string $curlError): void
    {
        if ($this->logger === null) {
            return;
        }

        $answer = ['status' => $status];
        if ((string) $curlError !== '') {
            $answer['problem'] = $curlError;
        } elseif ($status < 200 || $status >= 300) {
            $shaped          = self::shapeResponse($status, (string) $raw);
            $answer['error'] = $shaped['error'];
            if ($shaped['reason'] !== null) {
                $answer['reason'] = $shaped['reason'];
            }
        }

        ($this->logger)($method . ' ' . $this->clean($this->redactUrl($url)), $this->redact($body ?? []), $this->redact($answer));
    }

    /** Secrets, and the length instead of the text of a zone file. */
    private function redact(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $out[$key] = match (true) {
                preg_match(self::SECRET_KEY, (string) $key) === 1 => '[REDACTED]',
                $key === 'zone_file' && is_string($value)         => '[' . strlen($value) . ' bytes]',
                is_array($value)                                  => $this->redact($value),
                is_string($value)                                 => $this->clean($value),
                default                                           => $value,
            };
        }
        return $out;
    }

    /** The API key can never be in a log line, wherever it came from. */
    private function clean(string $text): string
    {
        $secret = explode('|', $this->apiKey, 2)[1] ?? $this->apiKey;
        return $secret === '' ? $text : str_replace([$this->apiKey, $secret], '[REDACTED]', $text);
    }

    private function redactUrl(string $url): string
    {
        return (string) preg_replace('/([?&])(search|email|token|key|password|secret)=([^&]*)/i', '$1$2=[REDACTED]', $url);
    }

    /** True for an address that is not on the public internet (IPv6 included). */
    private static function isPrivateIp(string $ip): bool
    {
        $long = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? ip2long($ip) : false;
        if ($long === false) {
            return true;
        }
        foreach ([
            '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
            '192.0.0.0/24', '192.0.2.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
            '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        ] as $range) {
            [$net, $bits] = explode('/', $range);
            $mask = -1 << (32 - (int) $bits);
            if (($long & $mask) === (ip2long($net) & $mask)) {
                return true;
            }
        }
        return false;
    }
}
