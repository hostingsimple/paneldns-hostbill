<?php

/**
 * PanelDnsApi — HTTP client wrapping the PanelDNS Platform + Public APIs.
 *
 * Used by the paneldns HostBill server module (operator tier, /platform/v1).
 *
 * Conventions:
 *   - No Composer, no namespaces (lives in shared/ copied into the module).
 *   - cURL only (no Guzzle).
 *   - IPv4 only (CURLOPT_IPRESOLVE_V4) — SSRF guard.
 *   - TLS verify ON by default; per-server tls_verify flag honoured.
 *   - Returns ['ok' => bool, 'status' => int, 'data' => array|null, 'error' => string|null].
 *   - Redacts the API key from any logged payload.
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
    const MODULE_VERSION = '2.5.3';

    /** @var string */ private $baseUrl;
    /** @var string */ private $apiKey;
    /** @var string */ private $mode;
    /** @var bool */   private $tlsVerify;
    /** @var int */    private $timeout = 15;

    /** @var callable|null */ private $logger;

    /**
     * @param string        $baseUrl   Full base URL, e.g. https://my.paneldns.io
     * @param string        $apiKey    Platform API key (Bearer token)
     * @param string        $mode      'platform' or 'reseller'
     * @param bool          $tlsVerify Whether to verify TLS certificates
     * @param callable|null $logger    Optional callable(string $action, array $request, mixed $response): void
     */
    public function __construct(
        string $baseUrl,
        string $apiKey,
        string $mode = self::MODE_PLATFORM,
        bool $tlsVerify = true,
        ?callable $logger = null
    ) {
        $this->baseUrl   = rtrim($baseUrl, '/');
        $this->apiKey    = $apiKey;
        $this->mode      = $mode === self::MODE_PLATFORM ? self::MODE_PLATFORM : self::MODE_RESELLER;
        $this->tlsVerify = $tlsVerify;
        $this->logger    = $logger;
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

    public function mintSubClientSsoToken(int $id): array { return $this->post("/api/v1/sub-clients/{$id}/sso-token"); }

    /**
     * SEC-LINK-01: for reporting candidates to an admin only. A match on a
     * client-entered email proves nothing about who owns the sub-client, so the
     * result must never be stored against a service automatically.
     */
    public function searchSubClients(string $email): array { return $this->get('/api/v1/sub-clients', ['search' => $email, 'per_page' => 10]); }

    // ── Internals ─────────────────────────────────────────────────────────────

    public static function userAgent(): string
    {
        return 'paneldns-hostbill/' . self::MODULE_VERSION;
    }

    private function request(string $method, string $url, ?array $body = null): array
    {
        $ch = curl_init();
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $this->apiKey,
            'User-Agent: ' . self::userAgent(),
        ];

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,   // SSRF guard: IPv4 only
            CURLOPT_SSL_VERIFYPEER => $this->tlsVerify ? 1 : 0,
            CURLOPT_SSL_VERIFYHOST => $this->tlsVerify ? 2 : 0,
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        ];

        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;

        curl_setopt_array($ch, $opts);
        $raw       = curl_exec($ch);
        $status    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $primaryIp = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
        $err       = curl_error($ch);
        // PHP8-CURL-01: the handle is intentionally left to be freed by refcount. The
        // explicit close has had no effect since PHP 8.0 and is deprecated in PHP 8.5,
        // where it emits a deprecation notice on EVERY API call. WHMCS 8.7, HostBill and
        // Blesta 5 all require PHP 8, so no supported platform still needs it.

        $this->logCall($method, $url, $body, $status, $raw, $err);

        if ($err) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $err];
        }

        // Belt-and-braces SSRF guard: block responses from private IPs even when
        // CURLOPT_IPRESOLVE_V4 is set (dual-stack environments).
        if ($primaryIp !== '' && self::isPrivateIp($primaryIp)) {
            return [
                'ok'    => false,
                'status' => 0,
                'data'  => null,
                'error' => 'SSRF guard: target resolved to a private IP address',
            ];
        }

        return self::shapeResponse($status, is_string($raw) ? $raw : '');
    }

    /**
     * Turn a status code and raw body into the result array every caller uses.
     *
     * SEC-LINK-01: 'reason' carries PanelDNS's machine-readable refusal code
     * (owner_email_exists, user_email_exists, sso_refused_platform_admin) and
     * 'errors' carries Laravel's per-field validation messages (a 422 for a sub-client
     * email already used in the org), so callers can tell an email conflict apart
     * from any other failure without parsing the human-readable message.
     *
     * @internal public for unit testing.
     */
    public static function shapeResponse(int $status, string $raw): array
    {
        $decoded = json_decode($raw !== '' ? $raw : 'null', true);
        $ok      = $status >= 200 && $status < 300 && is_array($decoded) && !empty($decoded['ok']);

        return [
            'ok'       => $ok,
            'status'   => $status,
            'data'     => is_array($decoded) ? ($decoded['data'] ?? $decoded) : null,
            'error'    => $ok ? null : ($decoded['error'] ?? "HTTP {$status}"),
            'reason'   => (!$ok && is_array($decoded) && is_string($decoded['reason'] ?? null)) ? $decoded['reason'] : null,
            'errors'   => (!$ok && is_array($decoded) && is_array($decoded['errors'] ?? null)) ? $decoded['errors'] : null,
            // DELETE-WARN-01: a 200 zone delete can carry a `warning` (the DNS server refused).
            'warning'  => ($ok && is_string($decoded['warning'] ?? null)) ? $decoded['warning'] : null,
            // PAGE-01: list endpoints carry {page, per_page, total}; getAllPages() follows it.
            'meta'     => (is_array($decoded) && is_array($decoded['meta'] ?? null)) ? $decoded['meta'] : null,
            'raw_body' => $raw,
        ];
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
     * @return array{ok: bool, data: array<int, array>, error: ?string, status: int, truncated: bool}
     */
    public function getAllPages(string $path, array $query = [], int $maxPages = self::MAX_PAGES): array
    {
        $items    = [];
        $maxPages = max(1, $maxPages);

        for ($page = 1; $page <= $maxPages; $page++) {
            $resp = $this->get($path, $query + ['page' => $page]);
            if (!$resp['ok']) {
                return ['ok' => false, 'data' => $items, 'error' => $resp['error'] ?? null,
                        'status' => (int) ($resp['status'] ?? 0), 'truncated' => false];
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
                return ['ok' => true, 'data' => $items, 'error' => null,
                        'status' => (int) $resp['status'], 'truncated' => false];
            }
        }

        return ['ok' => true, 'data' => $items, 'error' => null, 'status' => 200, 'truncated' => true];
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
        $list = array_key_exists('effective', $data) ? $data['effective'] : ($data['nameservers'] ?? []);
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $ns) {
            $ns = is_scalar($ns) ? trim((string) $ns) : '';
            if ($ns !== '') {
                $out[] = $ns;
            }
        }
        return array_values(array_unique($out));
    }

    private function logCall(
        string $method,
        string $url,
        ?array $body,
        int $status,
        ?string $rawResponse,
        ?string $curlError
    ): void {
        if ($this->logger === null) return;

        $bodyRedacted = $this->redact($body ?? []);
        $loggedUrl    = $this->redactUrl($url);
        $truncated    = $this->truncate($rawResponse, 4096);

        ($this->logger)(
            "{$method} {$loggedUrl}",
            $bodyRedacted,
            ['status' => $status, 'response' => $truncated, 'curl_error' => $curlError]
        );
    }

    private function redact(array $payload): array
    {
        $copy = $payload;
        foreach (['password', 'api_key', 'token', 'secret', 'authorization', 'access_hash'] as $key) {
            if (isset($copy[$key])) {
                $copy[$key] = '[REDACTED]';
            }
        }
        return $copy;
    }

    private function truncate(?string $s, int $max): ?string
    {
        if ($s === null) return null;
        return strlen($s) > $max ? substr($s, 0, $max) . '...' : $s;
    }

    private function redactUrl(string $url): string
    {
        return preg_replace(
            '/([?&])(search|email|token|key|password|secret)=([^&]*)/i',
            '$1$2=[REDACTED]',
            $url
        );
    }

    /**
     * Return true if the IPv4 address falls within a private, loopback,
     * link-local, or shared-address-space range (RFC 1918 / RFC 5735 / RFC 6598).
     */
    private static function isPrivateIp(string $ip): bool
    {
        $long = ip2long($ip);
        if ($long === false) return true; // unparseable — block to be safe
        foreach ([
            ['10.0.0.0',    8],   // RFC 1918 private
            ['172.16.0.0',  12],  // RFC 1918 private
            ['192.168.0.0', 16],  // RFC 1918 private
            ['127.0.0.0',   8],   // loopback
            ['169.254.0.0', 16],  // link-local
            ['0.0.0.0',     8],   // "this" network
            ['100.64.0.0',  10],  // RFC 6598 shared address space
        ] as [$subnet, $bits]) {
            $mask = -1 << (32 - $bits);
            if (($long & $mask) === (ip2long($subnet) & $mask)) return true;
        }
        return false;
    }
}
