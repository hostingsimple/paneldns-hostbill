<?php

/**
 * paneldns — HostBill server module for selling PanelDNS sub-client DNS hosting.
 *
 * v2.5.3 — PASS-03: the current password rule (15 characters, 72 bytes, not in a known
 *           leak); the User-Agent sends the module version (UA-VERSION-01).
 * v2.5.2 — generic client errors on 0/5xx (ERR-LEAK-01); JS-string delete confirm;
 *           exact ?name= auto-delete lookup; cache keys by server; first-page admin
 *           zone list; welcome email sent without the link when SSO fails; a refused
 *           zone name shows "This zone name is unavailable." (ZONE-OWN-03).
 * v2.5.1 — API parity with PanelDNS 3.152.0: zone import sends zone_file (51,200-char
 *           cap); every list pages by the API's meta; short service passwords replaced;
 *           effective nameservers; zone-delete warnings shown.
 * v2.5.0 — SEC-LINK-01: never link a service to an existing sub-client by email.
 *           Bulk Sync reports email matches for an admin to verify instead of
 *           linking them; Create explains an email conflict instead of failing blind.
 * v2.3.0 — auto-create/delete zone on domain lifecycle, bulk sync, grace expiry,
 *           updateClient(), getAccounts(), terminateDomain() hooks.
 * v2.0.0 — reseller-tier Reseller API (/api/v1). Provisions sub-clients.
 *
 * UPGRADE NOTE: v1.x used the Platform API (/platform/v1) to provision
 * reseller orgs. v2.0.0 is a BREAKING rebuild to the reseller tier so
 * this module matches paneldns-reseller-whmcs feature-for-feature.
 *
 * Drives the reseller-tier API (/api/v1). Used by a reseller who has a
 * PanelDNS org and wants to sell DNS hosting to their own customers via
 * HostBill:
 *
 *   - HostBill Create        → POST /api/v1/sub-clients
 *   - HostBill Suspend       → PATCH /api/v1/sub-clients/{id} {status: suspended}
 *   - HostBill Unsuspend     → PATCH /api/v1/sub-clients/{id} {status: active}
 *   - HostBill Terminate     → DELETE /api/v1/sub-clients/{id}
 *   - HostBill ChangePackage → PATCH /api/v1/sub-clients/{id} {zone_limit, max_records}
 *   - Client SSO             → POST /api/v1/sub-clients/{id}/sso-token → 302 redirect
 *
 * Authentication: a per-user Sanctum Bearer token issued by the reseller's
 * PanelDNS dashboard (Dashboard → API Tokens), of the form `<id>|pdns_…`. Scopes
 * required: sub_clients:read/write, zones:read/write, records:read/write (the
 * embedded DNS manager and the domain zone hooks call /zones and /records).
 *
 * HostBill conventions:
 *   - Class name MUST match the file name (without class. prefix and .php).
 *   - Extends HostingModule (HostBill base class for provisioning modules).
 *   - connect($connect) is called before every lifecycle method.
 *   - Return true/false from lifecycle methods; call $this->addError() for
 *     failures, $this->addInfo() for success messages.
 *   - $this->client_data   — client details (email, firstname, lastname, …).
 *   - $this->account_details — service/account details (id, server_id, …).
 *   - $this->options       — product-level configuration (shared across all
 *     accounts on the same product).
 *   - $this->details       — per-account data (stored per service).
 *
 * File: includes/modules/Hosting/paneldns/class.paneldns.php
 *
 * @package paneldns-hostbill
 */

// Require shared helpers. HostBill loads the module class from
// includes/modules/Hosting/paneldns/, so __DIR__ points there.
require_once __DIR__ . '/../../../shared/PanelDnsApi.php';
require_once __DIR__ . '/../../../shared/LicenceCheck.php';

class paneldns extends HostingModule
{
    /** Displayed in HostBill admin when choosing a module. */
    protected $description = 'PanelDNS — Sub-client DNS Hosting (Reseller)';

    /**
     * Module version — bump in lockstep with the repo release tag and
     * PanelDnsApiHb::MODULE_VERSION (tests/module-test.php checks all of them).
     */
    protected $version = '2.5.3';

    /** IMPORT-API-01: PanelDNS's limit for POST /zones/{id}/import (`zone_file` max:51200). */
    const IMPORT_MAX_CHARS = 51200;

    /**
     * PASS-03: PanelDNS's rule for new passwords (App\Support\PasswordPolicy): at least 15
     * characters, at most 72 bytes of UTF-8. It also refuses a password found in a known data
     * leak, which only PanelDNS can tell; see isPasswordRefusal().
     */
    const PASSWORD_MIN = 15;
    const PASSWORD_MAX_BYTES = 72;


    /**
     * Server fields shown in Settings → Apps when configuring the server.
     * 'hostname' = PanelDNS base URL (e.g. https://my.paneldns.io).
     * 'hash'     = Reseller API key (Sanctum Bearer token).
     * 'ssl'      = TLS certificate verification (keep ON in production).
     */
    protected $serverFields = [
        'hostname'    => true,
        'ip'          => false,
        'maxaccounts' => false,
        'status_url'  => false,
        'username'    => false,
        'password'    => false,
        'hash'        => true,
        'ssl'         => true,
        'nameservers' => false,
    ];

    protected $serverFieldsDescription = [
        'hostname' => 'PanelDNS Base URL (e.g. https://my.paneldns.io)',
        'hash'     => 'Reseller API Key (PanelDNS dashboard → API Tokens; scopes sub_clients, zones and records, read + write)',
        'ssl'      => 'Verify TLS Certificate (recommended: ON)',
    ];

    /**
     * Product-level configuration options.
     * These values are the same for all accounts created from a given product.
     *
     * option1  — Zone Limit (0 = inherit org plan limit)
     * option2  — Max Records Per Zone (0 = inherit org plan limit)
     * option3  — Send Welcome Email on Create (yes/no)
     * option4  — NS1 Hostname override (shown in welcome email / client area)
     * option5  — NS2 Hostname override
     * option6  — NS3 Hostname override
     * option7  — NS4 Hostname override
     * option8  — SOA Email (shown in welcome email)
     * option9  — Auto-Create Zone on Domain Order (yes/no)
     * option10 — Auto-Delete Zone on Domain Expiry (yes/no): on terminateDomain(), delete
     *            the zone named after the service's domain. Service Terminate deletes the
     *            sub-client, and PanelDNS 3.106.1+ deletes its zones then regardless
     *            (except Panel Sync zones, which go back to the org).
     * option11 — Termination Grace Period (days; 0 = delete immediately)
     */
    protected $options = [
        'option1'  => ['name' => 'Zone Limit',                        'value' => '5',   'type' => 'input', 'default' => '5'],
        'option2'  => ['name' => 'Max Records Per Zone',               'value' => '100', 'type' => 'input', 'default' => '100'],
        'option3'  => ['name' => 'Send Welcome Email',                 'value' => '1',   'type' => 'check', 'default' => '1'],
        'option4'  => ['name' => 'NS1 Hostname',                       'value' => '',    'type' => 'input', 'default' => ''],
        'option5'  => ['name' => 'NS2 Hostname',                       'value' => '',    'type' => 'input', 'default' => ''],
        'option6'  => ['name' => 'NS3 Hostname',                       'value' => '',    'type' => 'input', 'default' => ''],
        'option7'  => ['name' => 'NS4 Hostname',                       'value' => '',    'type' => 'input', 'default' => ''],
        'option8'  => ['name' => 'SOA Email',                          'value' => '',    'type' => 'input', 'default' => ''],
        'option9'  => ['name' => 'Auto-Create Zone on Domain Order',   'value' => '1',   'type' => 'check', 'default' => '1'],
        'option10' => ['name' => 'Auto-Delete Zone on Domain Expiry',  'value' => '0',   'type' => 'check', 'default' => '0'],
        'option11' => ['name' => 'Termination Grace Period (Days)',     'value' => '0',   'type' => 'input', 'default' => '0'],
    ];

    /**
     * Per-account details stored by HostBill against each individual service.
     *
     * option1 — PanelDNS Sub-client ID (set after Create; used by all hooks).
     * option2 — Grace Period Deadline (YYYY-MM-DD; set by Terminate when grace > 0).
     * option3 — Zone Limit Override (per-account; 0 = use product-level option1 default).
     *           Mirrors $params['configoptions']['Zone Limit'] in the WHMCS module.
     *           Set this on an individual service to give one customer a different quota
     *           without changing the product default for everyone else.
     * option4 — Max Records Per Zone Override (per-account; 0 = use product-level option2).
     *           Mirrors $params['configoptions']['Max Records Per Zone'] in the WHMCS module.
     */
    protected $details = [
        'option1' => [
            'name'    => 'PanelDNS Sub-client ID',
            'value'   => false,
            'type'    => 'input',
            'default' => false,
        ],
        'option2' => [
            'name'    => 'Grace Period Deadline',
            'value'   => '',
            'type'    => 'input',
            'default' => '',
        ],
        'option3' => [
            'name'    => 'Zone Limit Override',
            'value'   => '0',
            'type'    => 'input',
            'default' => '0',
        ],
        'option4' => [
            'name'    => 'Max Records Per Zone Override',
            'value'   => '0',
            'type'    => 'input',
            'default' => '0',
        ],
    ];

    /**
     * Custom admin buttons shown on the service detail page.
     * HostBill calls the named method on this class when clicked.
     */
    protected $buttons = [
        'Resend Welcome Email' => 'resendWelcome',
        'Resync Status'        => 'resyncStatus',
        'Bulk Sync'            => 'bulkSync',
        'Process Grace Expiry' => 'processGraceExpiry',
    ];

    // ── Internal state ────────────────────────────────────────────────────────

    /** @var PanelDnsApiHb|null */ private $api = null;

    /**
     * CACHE-01: 60-second in-process summary cache keyed by server identity + sub-client ID.
     * Prevents repeated subClientSummary() API calls when HostBill renders
     * the admin detail panel, client area, and usage graphs in the same request.
     *
     * @var array<string, array{ts: int, resp: array}>
     */
    private static array $summaryCache = [];

    /**
     * CACHE-02: 5-minute in-process cache of the org's nameservers, keyed by identity
     * hash. Prevents repeated /api/v1/org/nameservers calls within one request. Product
     * NS overrides are not cached (CACHE-KEY-01).
     *
     * @var array<string, array{ts: int, ns: string[]}>
     */
    private static array $nsCache = [];

    // ── HostBill lifecycle ────────────────────────────────────────────────────

    /**
     * Called by HostBill before every other method.
     * Receives the server app configuration from Settings → Apps.
     *
     * @param array $connect {
     *   'hostname' string  PanelDNS base URL
     *   'hash'     string  Reseller API key (Sanctum Bearer token)
     *   'secure'   int     1 = verify TLS, 0 = skip
     * }
     */
    public function connect(array $connect): void
    {
        $baseUrl   = rtrim((string) ($connect['hostname'] ?? ''), '/');
        $apiKey    = (string) ($connect['hash'] ?? '');
        $tlsVerify = !empty($connect['secure']);

        // SSRF pre-flight: reject if base URL resolves to a private/reserved IP.
        $host = parse_url($baseUrl, PHP_URL_HOST);
        if ($host !== null && $host !== false) {
            $resolved = gethostbyname($host);
            if (self::isPrivateOrUnresolvable($resolved, $host)) {
                $this->api = null;
                return;
            }
        }

        $this->api = new PanelDnsApiHb($baseUrl, $apiKey, PanelDnsApiHb::MODE_RESELLER, $tlsVerify);
    }

    /**
     * Called when admin clicks "Test Connection" on the App configuration page.
     */
    public function testConnection(): bool
    {
        if (!$this->api) {
            $this->addError('PanelDNS: server hostname is invalid or resolves to a private IP.');
            return false;
        }

        // Use /api/v1/summary rather than /ping so the token scopes are verified.
        $resp = $this->api->summary();
        if (!$resp['ok']) {
            $this->addError('PanelDNS: authentication failed — check the Reseller API Key.');
            return false;
        }

        $this->addInfo('PanelDNS: connection OK.');
        return true;
    }

    /**
     * Create a new PanelDNS sub-client for this service.
     *
     * On success: sets $this->details['option1']['value'] to the new sub-client ID.
     * Returns true so HostBill marks the service Active.
     */
    public function Create(): bool
    {
        try {
            return $this->doCreate();
        } catch (\Throwable $e) {
            // ERR-01: never surface stack traces or token values to the HostBill UI.
            error_log('[paneldns-hostbill] Create exception: ' . get_class($e) . ': ' . $e->getMessage());
            $this->addError('PanelDNS: unexpected error during provisioning — check server error log.');
            return false;
        }
    }

    private function doCreate(): bool
    {
        if (!$this->api) {
            $this->addError('PanelDNS: server connection not initialised — check App configuration.');
            return false;
        }

        // LICENCE-HB-01: licence gate, live. Gates provisioning ONLY - suspend,
        // unsuspend, cancel and every read path stay open, so a lapsed subscription
        // never strands existing customers or blocks an orderly wind-down.
        //
        // The slug MUST be REQUIRED_MODULE_RESELLER ('whmcs-reseller'), not the bare
        // 'reseller' this line carried while commented out. The server never emits
        // 'reseller', so that spelling matched nothing and would have locked every
        // install on a healthy active subscription. Verified against a live server on
        // an active plan:
        //
        //   'reseller'        -> locked   "status: active (module not unlocked)"
        //   'whmcs-reseller'  -> UNLOCKED "Subscription active"
        //
        // Use the constant, never a literal, so this cannot drift again.
        if ($err = PanelDnsLicenceCheckHb::gateOrError($this->api, PanelDnsLicenceCheckHb::REQUIRED_MODULE_RESELLER)) {
            $this->addError($err);
            return false;
        }

        // Idempotency: if already provisioned, just unsuspend.
        $existing = $this->subClientId();
        if ($existing > 0) {
            $resp = $this->api->patchSubClient($existing, ['status' => 'active']);
            if ($resp['ok']) {
                $this->addInfo("PanelDNS: sub-client #{$existing} unsuspended (idempotent create).");
                return true;
            }
            $this->addError('PanelDNS: unsuspend failed — see module activity log.');
            return false;
        }

        $clientName = trim(
            (($this->client_data['firstname'] ?? '') . ' ' . ($this->client_data['lastname'] ?? ''))
        );
        if ($clientName === '') {
            $clientName = $this->client_data['email'] ?? 'unknown';
        }

        // CFG-01: per-account override takes precedence over product-level default.
        // Mirrors $params['configoptions']['Zone Limit'] in the WHMCS module.
        $zoneLimit  = $this->resolveZoneLimit();
        $maxRecords = $this->resolveMaxRecords();

        // GDPR-LEGAL-01: stamp legal consent at provisioning time so the
        // sub-client account is covered from creation (actor_type=reseller_api).
        $legalResp    = $this->api->getResellerLegalVersion();
        $legalVersion = ($legalResp['ok'] ?? false) ? (string) ($legalResp['data']['version'] ?? '') : '';

        // PASS-01 / PASS-02: send the HostBill service password when PanelDNS will take it;
        // otherwise a random one. See subClientPassword().
        [$password, $generated] = self::subClientPassword((string) ($this->account_details['password'] ?? ''));

        $clientEmail = trim((string) ($this->client_data['email'] ?? ''));

        $payload = [
            'name'               => $clientName,
            'email'              => $clientEmail,
            'password'           => $password,
            'zone_limit'         => $zoneLimit,
            'max_records'        => $maxRecords,
            'status'             => 'active',
            'terms_acknowledged' => true,
        ];
        if ($legalVersion !== '') {
            $payload['terms_version'] = $legalVersion;
        }

        $resp = $this->api->createSubClient($payload);

        // PASS-03: PanelDNS can refuse a password that passes the length check (a known data
        // leak, or a rule newer than this module). Nothing was created, so send the same
        // request once more with a random password.
        if (!$resp['ok'] && !$generated && self::isPasswordRefusal($resp)) {
            $payload['password'] = self::randomPassword();
            $generated           = true;
            $resp                = $this->api->createSubClient($payload);
        }

        if (!$resp['ok']) {
            // SEC-LINK-01: the email already belongs to a PanelDNS account. Stop and
            // tell the admin. Do not retry with an altered email, and do not look the
            // existing account up and store its ID: HostBill does not verify client
            // emails, so whoever typed it may not own that account.
            if (self::isEmailConflict($resp)) {
                $this->addError(self::emailConflictMessage($clientEmail));
                return false;
            }
            $this->addError('PanelDNS: sub-client creation failed — see module activity log.');
            return false;
        }

        $newId = (int) ($resp['data']['id'] ?? 0);
        if ($newId <= 0) {
            $this->addError('PanelDNS: sub-client created but no ID returned.');
            return false;
        }

        // Persist sub-client ID in per-account details so all future hooks can find it.
        $this->details['option1']['value'] = (string) $newId;

        // PASS-02: the HostBill password was not usable, so the customer's PanelDNS
        // password is one nobody knows. They get in by single sign-on (the client-area
        // buttons and the welcome email link) or Forgot password on the portal.
        if ($generated) {
            $this->addInfo('PanelDNS: the service password does not meet PanelDNS\'s password rule (at least '
                . self::PASSWORD_MIN . ' characters, at most ' . self::PASSWORD_MAX_BYTES . ' bytes, and not '
                . 'found in a known data leak), so the sub-client got a random password instead. The password HostBill shows will not work on the PanelDNS portal; the '
                . 'customer signs in from the client area (single sign-on) or uses Forgot password.');
        }

        // NS-NOTES-01: surface assigned nameservers to admin via addInfo() so
        // support staff can tell the client where to point their domain without
        // opening PanelDNS. Mirrors WHMCS writeNameserversToServiceNotes().
        $ns = $this->resolveNameservers();
        if (!empty($ns)) {
            $this->addInfo('PanelDNS nameservers: ' . implode(', ', $ns));
        }

        if (!empty($this->options['option3']['value'])) {
            $this->sendWelcomeEmail($newId);
        }

        // DOMAIN-01: auto-create a DNS zone for the service domain on provisioning.
        // option9 = "Auto-Create Zone on Domain Order". Non-fatal — a zone creation
        // failure must never roll back sub-client provisioning.
        if (!empty($this->options['option9']['value'])) {
            $domain = trim((string) ($this->account_details['domain'] ?? ''));
            if ($domain !== '') {
                $this->doAutoCreateZone($domain);
            }
        }

        $this->addInfo("PanelDNS: sub-client #{$newId} created successfully.");
        return true;
    }

    /**
     * Suspend the sub-client's PanelDNS account (e.g. overdue invoice).
     */
    public function Suspend(): bool
    {
        try {
            if (!$this->api) { $this->addError('PanelDNS: server connection not initialised.'); return false; }
            $id = $this->subClientId();
            if ($id <= 0) { $this->addError('PanelDNS: no Sub-client ID found — cannot suspend (was the service provisioned?).'); return false; }
            $resp = $this->api->patchSubClient($id, ['status' => 'suspended']);
            if (!$resp['ok']) { $this->addError('PanelDNS: suspend failed — see module activity log.'); return false; }
            $this->addInfo("PanelDNS: sub-client #{$id} suspended.");
            return true;
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] Suspend exception: ' . get_class($e) . ': ' . $e->getMessage());
            $this->addError('PanelDNS: unexpected error during suspend — check server error log.');
            return false;
        }
    }

    /**
     * Unsuspend the sub-client's PanelDNS account (e.g. invoice paid).
     */
    public function Unsuspend(): bool
    {
        try {
            if (!$this->api) { $this->addError('PanelDNS: server connection not initialised.'); return false; }
            $id = $this->subClientId();
            if ($id <= 0) { $this->addError('PanelDNS: no Sub-client ID found — cannot unsuspend.'); return false; }
            $resp = $this->api->patchSubClient($id, ['status' => 'active']);
            if (!$resp['ok']) { $this->addError('PanelDNS: unsuspend failed — see module activity log.'); return false; }
            $this->addInfo("PanelDNS: sub-client #{$id} unsuspended.");
            return true;
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] Unsuspend exception: ' . get_class($e) . ': ' . $e->getMessage());
            $this->addError('PanelDNS: unexpected error during unsuspend — check server error log.');
            return false;
        }
    }

    /**
     * Terminate (delete) the sub-client's PanelDNS account.
     *
     * GRACE-01: if option11 (Termination Grace Period) > 0, the sub-client is
     * suspended now rather than deleted. The deadline is stored in
     * $this->details['option2']['value'] (visible in HostBill admin) so the
     * HostBill Task Scheduler can identify and process expired grace accounts.
     * Wire driftSync() into HostBill Task Scheduler to run nightly.
     */
    public function Terminate(): bool
    {
        try {
            if (!$this->api) { $this->addError('PanelDNS: server connection not initialised.'); return false; }

            $id = $this->subClientId();
            if ($id <= 0) {
                $this->addInfo('PanelDNS: no Sub-client ID to terminate (already deleted or never provisioned).');
                return true;
            }

            // FIX-L4: clamp grace period to prevent absurdly large values.
            $graceDays = min(365, max(0, (int) ($this->options['option11']['value'] ?? 0)));

            if ($graceDays > 0) {
                $resp = $this->api->patchSubClient($id, ['status' => 'suspended']);
                if (!$resp['ok']) {
                    $this->addError('PanelDNS: grace-period suspend failed — see module activity log.');
                    return false;
                }
                $deadline = date('Y-m-d', strtotime("+{$graceDays} days"));
                // GRACE-01: persist deadline in per-account details so Task Scheduler
                // and admins can see when the account should be hard-deleted.
                // Mirrors [paneldns-grace:{deadline}] written to tblhosting.notes in WHMCS.
                $this->details['option2']['value'] = $deadline;
                $this->addInfo("PanelDNS: sub-client #{$id} suspended. Grace period ends {$deadline} "
                    . '(stored in Grace Period Deadline field). Wire driftSync() into Task Scheduler to delete after deadline.');
                return true;
            }

            $resp = $this->api->deleteSubClient($id);
            if (!$resp['ok']) { $this->addError('PanelDNS: terminate failed — see module activity log.'); return false; }

            $this->details['option1']['value'] = '';
            $this->details['option2']['value'] = '';
            $this->addInfo("PanelDNS: sub-client #{$id} deleted.");
            return true;
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] Terminate exception: ' . get_class($e) . ': ' . $e->getMessage());
            $this->addError('PanelDNS: unexpected error during termination — check server error log.');
            return false;
        }
    }

    /**
     * Upgrade or downgrade the zone/record limits for this sub-client.
     */
    public function ChangePackage(): bool
    {
        try {
            if (!$this->api) { $this->addError('PanelDNS: server connection not initialised.'); return false; }

            $id = $this->subClientId();
            if ($id <= 0) { $this->addError('PanelDNS: no Sub-client ID — cannot change package.'); return false; }

            // CFG-01: per-account override takes precedence over product-level default.
            $zoneLimit  = $this->resolveZoneLimit();
            $maxRecords = $this->resolveMaxRecords();

            $resp = $this->api->patchSubClient($id, [
                'zone_limit'  => $zoneLimit,
                'max_records' => $maxRecords,
            ]);
            if (!$resp['ok']) { $this->addError('PanelDNS: package change failed — see module activity log.'); return false; }

            $this->addInfo("PanelDNS: sub-client #{$id} updated (zones: {$zoneLimit}, records/zone: {$maxRecords}).");
            return true;
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] ChangePackage exception: ' . get_class($e) . ': ' . $e->getMessage());
            $this->addError('PanelDNS: unexpected error during package change — check server error log.');
            return false;
        }
    }

    // ── Admin buttons ─────────────────────────────────────────────────────────

    /**
     * Re-mint a one-time SSO login URL and resend the welcome email.
     * Shown as an admin button ("Resend Welcome Email") on the service page.
     */
    public function resendWelcome(): bool
    {
        if (!$this->api) {
            $this->addError('PanelDNS: server connection not initialised.');
            return false;
        }

        $id = $this->subClientId();
        if ($id <= 0) {
            $this->addError('PanelDNS: service not provisioned — cannot send welcome email.');
            return false;
        }

        $sso = $this->api->mintSubClientSsoToken($id);
        if (self::isSsoRefusedPlatformAdmin($sso)) {
            $this->addError('PanelDNS refused to issue a login link: the account linked to this service is a '
                . 'PanelDNS platform administrator, and PanelDNS never issues single sign-on for those. '
                . "Check the PanelDNS Sub-client ID on this service (#{$id}).");
            return false;
        }
        // WELCOME-NOLINK-01: one mint (it used to mint here and again in sendWelcomeEmail()),
        // and a failed mint still sends the email, without the link.
        $withLink = $this->sendWelcomeEmail($id, $sso);
        $email    = $this->client_data['email'] ?? '';
        if ($withLink) {
            $this->addInfo("PanelDNS: welcome email resent to {$email}.");
        } else {
            $this->addInfo("PanelDNS: welcome email resent to {$email} without a login link: PanelDNS could not "
                . 'issue one (see the error log). It tells the customer to sign in from the client area or use '
                . 'Forgot password on the portal.');
        }
        return true;
    }

    /**
     * Fetch live sub-client summary and surface key metrics as an info message.
     * Shown as an admin button ("Resync Status") on the service page.
     * Bypasses the 60-second cache so the result is always live.
     */
    public function resyncStatus(): bool
    {
        if (!$this->api) {
            $this->addError('PanelDNS: server connection not initialised.');
            return false;
        }

        $id = $this->subClientId();
        if ($id <= 0) {
            $this->addError('PanelDNS: no Sub-client ID found — cannot resync.');
            return false;
        }

        $resp = $this->api->subClientSummary($id);
        if (!$resp['ok']) {
            $this->addError('PanelDNS: resync failed — see module activity log.');
            return false;
        }

        $usage  = $resp['data']['usage']  ?? [];
        $limits = $resp['data']['limits'] ?? [];
        $zones  = (int) ($usage['zones']   ?? 0);
        $recs   = (int) ($usage['records'] ?? 0);
        $this->addInfo("PanelDNS: sub-client #{$id} — {$zones} zones, {$recs} records.");
        return true;
    }

    // ── Admin buttons (bulk / grace) ──────────────────────────────────────────

    /**
     * BULK-SYNC-01: scan up to 200 active/suspended paneldns services on this
     * server that have no sub_client_id, and provision a new sub-client for each.
     *
     * SEC-LINK-01: this never links a service to an EXISTING sub-client. It used to
     * search by the client's email and store the first exact match, which was an
     * account takeover: HostBill does not verify client emails, so anyone could sign
     * up with another customer's address, and the next Bulk Sync handed them that
     * customer's sub-client (SSO and the embedded DNS manager both follow the
     * stored ID). For each service without option1 (sub_client_id):
     *   1. Search by email: GET /api/v1/sub-clients?search={email}&per_page=10.
     *      An exact match is REPORTED to the admin as a candidate and skipped.
     *      Nothing is stored.
     *   2. Otherwise create via POST /api/v1/sub-clients and store the ID that
     *      PanelDNS issued for that new sub-client.
     *   3. If the create is refused because the email is taken (the search can
     *      miss), report it as a candidate too.
     * Linking a candidate is a manual admin step: confirm the customer owns that
     * sub-client, then enter its ID in the service's PanelDNS Sub-client ID field.
     *
     * Because HostBill's ORM varies by version, we use the server_id stored on
     * $this->account_details to scope the query.
     */
    public function bulkSync(): bool
    {
        if (!$this->api) {
            $this->addError('PanelDNS: server connection not initialised.');
            return false;
        }

        // BULK-SYNC-02: query HostBill services for this server that have no
        // sub_client_id stored (option1 is null/empty).
        // HostBill stores per-account module data in the `settings` table or
        // a dedicated accounts table depending on version. We use a raw DB query
        // against the common `tbl_accounts` / `accounts` pattern; adjust the
        // table name if your HostBill version differs.
        $created    = 0;
        $errors     = 0;
        $candidates = []; // list<array{account_id: int, email: string, sub_client_id: int}>
        $legalVersion = null;

        try {
            // Attempt HostBill DB access via the App::get('db') singleton or
            // fall back to a direct PDO/MySQLi query using HostBill constants.
            $db      = null;
            $rows    = [];

            if (class_exists('App') && method_exists('App', 'get')) {
                /** @var \DB $db */
                $db = \App::get('db');
            }

            if ($db !== null) {
                // HostBill DB wrapper: select up to 200 active/suspended services
                // on this server where the module option storing sub_client_id is empty.
                // Table: accounts; columns: id, client_id, status, option1, server_id.
                $serverId = (int) ($this->account_details['server_id'] ?? 0);
                $db->query(
                    "SELECT a.id, a.client_id, a.status, a.option1, c.email
                     FROM accounts a
                     JOIN clients c ON c.id = a.client_id
                     WHERE a.server_id = ?
                       AND a.status IN ('Active','Suspended')
                       AND (a.option1 IS NULL OR a.option1 = '')
                     LIMIT 200",
                    [$serverId]
                );
                $rows = $db->fetchAll();
            }
        } catch (\Throwable $e) {
            // DB access failed — log and continue with empty rows rather than
            // raising a fatal error visible to the end user.
            error_log('[paneldns-hostbill] bulkSync DB query failed: ' . get_class($e) . ': ' . $e->getMessage());
        }

        foreach ($rows as $row) {
            $accountId = (int) ($row['id'] ?? 0);
            $email     = trim((string) ($row['email'] ?? ''));
            if ($accountId <= 0 || $email === '') {
                $errors++;
                continue;
            }

            try {
                // Step 1 (SEC-LINK-01): an existing sub-client with this email is a
                // candidate for the admin to verify. Report it; never store its ID.
                $candidateId = $this->findSubClientIdByExactEmail($email);
                if ($candidateId > 0) {
                    $candidates[] = ['account_id' => $accountId, 'email' => $email, 'sub_client_id' => $candidateId];
                    continue;
                }

                // Step 2: create a new sub-client. The ID stored is the one PanelDNS
                // issued for the sub-client created right here, never one looked up.
                $name = trim((string) ($row['name'] ?? $email));
                if ($name === '') $name = $email;

                $payload = [
                    'name'               => $name,
                    'email'              => $email,
                    'password'           => bin2hex(random_bytes(12)),
                    'zone_limit'         => $this->resolveZoneLimit(),
                    'max_records'        => $this->resolveMaxRecords(),
                    'status'             => strtolower((string) ($row['status'] ?? 'active')) === 'suspended' ? 'suspended' : 'active',
                    'terms_acknowledged' => true,
                ];

                if ($legalVersion === null) {
                    $legalResp    = $this->api->getResellerLegalVersion();
                    $legalVersion = ($legalResp['ok'] ?? false) ? (string) ($legalResp['data']['version'] ?? '') : '';
                }
                if ($legalVersion !== '') {
                    $payload['terms_version'] = $legalVersion;
                }

                $create = $this->api->createSubClient($payload);
                if ($create['ok'] && ($newId = (int) ($create['data']['id'] ?? 0)) > 0) {
                    $this->bulkSyncSaveOption1($accountId, $newId);
                    $created++;
                } elseif (self::isEmailConflict($create)) {
                    // Step 3: the search missed an existing account (it is a LIKE
                    // search capped at 10 rows). Same rule: report, do not link.
                    $candidates[] = ['account_id' => $accountId, 'email' => $email, 'sub_client_id' => 0];
                } else {
                    $errors++;
                }
            } catch (\Throwable $e) {
                error_log('[paneldns-hostbill] bulkSync per-row error for account #' . $accountId . ': ' . get_class($e));
                $errors++;
            }
        }

        $total = count($rows);
        $this->addInfo(
            "PanelDNS Bulk Sync: scanned {$total} unlinked service(s) — "
            . "created {$created}, needs manual review " . count($candidates) . ", errors {$errors}. "
            . 'No service is ever linked to an existing sub-client automatically.'
        );

        if ($candidates !== []) {
            $this->addInfo(self::bulkSyncCandidateReport($candidates));
            foreach ($candidates as $c) {
                error_log('[paneldns-hostbill] bulkSync: account #' . $c['account_id']
                    . ' left unlinked; its client email matches an existing PanelDNS account'
                    . ($c['sub_client_id'] > 0 ? ' (sub-client #' . $c['sub_client_id'] . ')' : '')
                    . '. Admin must verify ownership and link manually.');
            }
        }
        return true;
    }

    /**
     * SEC-LINK-01: return the ID of a sub-client whose email exactly matches
     * (case-insensitive), or 0 when there is none or the lookup fails.
     *
     * For REPORTING ONLY. The caller must never store this ID against a service:
     * a client-entered email is not proof of ownership. A failed lookup returns 0,
     * which is safe because the follow-up create is refused for a taken email.
     */
    private function findSubClientIdByExactEmail(string $email): int
    {
        $search = $this->api->searchSubClients($email);
        if (!$search['ok'] || empty($search['data']) || !is_array($search['data'])) {
            return 0;
        }
        foreach ($search['data'] as $sc) {
            if (is_array($sc) && strcasecmp((string) ($sc['email'] ?? ''), $email) === 0) {
                return (int) ($sc['id'] ?? 0);
            }
        }
        return 0;
    }

    /**
     * SEC-LINK-01: admin-facing report of services Bulk Sync left unlinked because
     * their client email matches an existing PanelDNS account. Capped at 20 lines.
     *
     * @param list<array{account_id: int, email: string, sub_client_id: int}> $candidates
     */
    private static function bulkSyncCandidateReport(array $candidates): string
    {
        $lines = [];
        foreach (array_slice($candidates, 0, 20) as $c) {
            $lines[] = 'service #' . (int) $c['account_id']
                . ' (' . htmlspecialchars((string) $c['email'], ENT_QUOTES, 'UTF-8') . ')'
                . ((int) $c['sub_client_id'] > 0 ? ' matches sub-client #' . (int) $c['sub_client_id'] : ' matches an existing account');
        }
        $more = count($candidates) - count($lines);
        if ($more > 0) {
            $lines[] = "… and {$more} more (see the server error log)";
        }

        return 'PanelDNS Bulk Sync: ' . count($candidates) . ' service(s) were NOT linked because their client '
            . 'email already belongs to a PanelDNS account. HostBill does not verify client email addresses, '
            . 'so a matching email does not prove the customer owns that account. Verify ownership, then enter '
            . 'the Sub-client ID on each service by hand, or change the client email and re-run: '
            . implode('; ', $lines) . '.';
    }

    /**
     * BULK-SYNC-03: persist the sub_client_id (option1) for a service row.
     * Uses HostBill's DB wrapper when available; falls through to a raw UPDATE.
     */
    private function bulkSyncSaveOption1(int $accountId, int $subClientId): void
    {
        try {
            if (class_exists('App') && method_exists('App', 'get')) {
                $db = \App::get('db');
                $db->query(
                    'UPDATE accounts SET option1 = ? WHERE id = ?',
                    [(string) $subClientId, $accountId]
                );
            }
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] bulkSyncSaveOption1 failed for account #' . $accountId . ': ' . get_class($e));
        }
    }

    /**
     * GRACE-02: process expired grace periods — hard-delete sub-clients whose
     * grace_period_deadline (details option2) has passed. Can be triggered
     * manually via the admin button or wired into HostBill Task Scheduler to
     * run nightly alongside driftSync().
     *
     * Mirrors PanelDnsResellerHooks::processExpiredGracePeriods() in the WHMCS module.
     *
     * Queries HostBill DB for Terminated services on this server where option2
     * (grace deadline) is non-empty and the deadline date <= today. For each:
     *   1. DELETE /api/v1/sub-clients/{id}
     *   2. Clear option2 (deadline) so the row is not reprocessed.
     */
    public function processGraceExpiry(): bool
    {
        if (!$this->api) {
            $this->addError('PanelDNS: server connection not initialised.');
            return false;
        }

        $today    = date('Y-m-d');
        $deleted  = 0;
        $errors   = 0;
        $rows     = [];

        try {
            if (class_exists('App') && method_exists('App', 'get')) {
                $db       = \App::get('db');
                $serverId = (int) ($this->account_details['server_id'] ?? 0);
                $db->query(
                    "SELECT id, option1, option2
                     FROM accounts
                     WHERE server_id = ?
                       AND status = 'Terminated'
                       AND option2 IS NOT NULL
                       AND option2 != ''
                       AND option2 <= ?
                     LIMIT 200",
                    [$serverId, $today]
                );
                $rows = $db->fetchAll();
            }
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] processGraceExpiry DB query failed: ' . get_class($e));
        }

        foreach ($rows as $row) {
            $accountId   = (int) ($row['id']      ?? 0);
            $subClientId = (int) ($row['option1'] ?? 0);
            $deadline    = (string) ($row['option2'] ?? '');

            // Safety: skip rows where deadline hasn't arrived yet (belt-and-braces
            // in case the DB comparison above included tomorrow by time-zone skew).
            if ($deadline > $today) continue;

            if ($subClientId <= 0) {
                // No sub-client to delete; just clear the deadline.
                $this->graceClearOption2($accountId);
                continue;
            }

            try {
                $resp = $this->api->deleteSubClient($subClientId);
                if ($resp['ok'] || ($resp['status'] ?? 0) === 404) {
                    // 404 = already gone — treat as success.
                    $this->graceClearOption2($accountId);
                    $deleted++;
                } else {
                    error_log('[paneldns-hostbill] processGraceExpiry: delete sub-client #' . $subClientId
                        . ' failed for account #' . $accountId);
                    $errors++;
                }
            } catch (\Throwable $e) {
                error_log('[paneldns-hostbill] processGraceExpiry exception for account #' . $accountId . ': ' . get_class($e));
                $errors++;
            }
        }

        $this->addInfo(
            'PanelDNS Grace Expiry: scanned ' . count($rows) . ' expired account(s) — '
            . "deleted {$deleted}, errors {$errors}."
        );
        return true;
    }

    /**
     * GRACE-03: clear the grace period deadline (option2) after successful deletion.
     */
    private function graceClearOption2(int $accountId): void
    {
        try {
            if (class_exists('App') && method_exists('App', 'get')) {
                $db = \App::get('db');
                $db->query("UPDATE accounts SET option2 = '' WHERE id = ?", [$accountId]);
            }
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] graceClearOption2 failed for account #' . $accountId . ': ' . get_class($e));
        }
    }

    // ── SSO ───────────────────────────────────────────────────────────────────

    /**
     * Called by HostBill when the client clicks the SSO login link.
     * Mints a 60-second SSO token, validates the returned URL, then redirects.
     */
    public function ssoLogin(): void
    {
        if (!$this->api) {
            echo $this->h('PanelDNS: server connection not initialised.');
            exit();
        }

        $id = $this->subClientId();
        if ($id <= 0) {
            echo $this->h('PanelDNS: service not provisioned.');
            exit();
        }

        // SEC-SSO-01: mint by the stored, PanelDNS-issued sub-client ID only. No email
        // or other client-controlled value ever chooses the identity logged in as.
        $resp = $this->api->mintSubClientSsoToken($id);

        if (self::isSsoRefusedPlatformAdmin($resp)) {
            // The client is told only that SSO was refused; the reason goes to the log.
            error_log('[paneldns-hostbill] ssoLogin refused for sub-client #' . $id
                . ': PanelDNS will not issue SSO for a platform administrator (sso_refused_platform_admin).');
            echo $this->h(self::SSO_REFUSED_CLIENT_MESSAGE);
            exit();
        }

        // SEC: validate returned URL scheme — prevents javascript:/data: injection.
        if (
            !$resp['ok']
            || empty($resp['data']['login_url'])
            || !str_starts_with((string) ($resp['data']['login_url'] ?? ''), 'https://')
        ) {
            // LOG-SSO-01: log SSO failures so admins can diagnose token minting errors
            // without exposing details to the client. Mirrors logModuleCall() in WHMCS.
            error_log('[paneldns-hostbill] ssoLogin failed for sub-client #' . $id
                . ': ' . ($resp['error'] ?? 'invalid or missing login_url'));
            echo $this->h('PanelDNS: could not generate portal login link. Please try again or contact support.');
            exit();
        }

        $loginUrl = (string) $resp['data']['login_url'];
        header('Location: ' . $loginUrl, true, 302);
        exit();
    }

    // ── Usage / detail ────────────────────────────────────────────────────────

    /**
     * Called by HostBill to populate usage graphs.
     * Maps zones → disk and records → bandwidth (standard DNS module pattern).
     *
     * @return array{disk: int, bandwidth: int, disk_limit: int, bandwidth_limit: int}
     */
    public function getUsage(): array
    {
        $empty = ['disk' => 0, 'bandwidth' => 0, 'disk_limit' => 0, 'bandwidth_limit' => 0];

        if (!$this->api) return $empty;

        $id = $this->subClientId();
        if ($id <= 0) return $empty;

        $resp = $this->cachedSubClientSummary($id);
        if (!$resp['ok']) return $empty;

        $usage  = $resp['data']['usage']  ?? [];
        $limits = $resp['data']['limits'] ?? [];

        return [
            'disk'            => (int) ($usage['zones']   ?? 0),
            'bandwidth'       => (int) ($usage['records'] ?? 0),
            // 0 = unlimited in HostBill graph rendering.
            'disk_limit'      => (int) ($limits['zones']  ?? 0),
            'bandwidth_limit' => (int) ($limits['records'] ?? 0),
        ];
    }

    /**
     * Called by HostBill to render extra info in the admin service view.
     * Returns a self-contained HTML snippet; all values are escaped.
     * Matches the adminServicesTabFields() detail panel in the WHMCS module.
     *
     * @return string HTML string.
     */
    public function getServiceDetails(): string
    {
        $id = $this->subClientId();
        if ($id <= 0) return '<em>Not provisioned.</em>';
        if (!$this->api) return '<em>PanelDNS: server connection not initialised.</em>';

        $resp = $this->cachedSubClientSummary($id);
        if (!$resp['ok']) {
            return '<em>PanelDNS: could not load service details ('
                . $this->h($resp['error'] ?? 'API error') . ').</em>';
        }

        $sub    = $resp['data']['sub_client'] ?? [];
        $usage  = $resp['data']['usage']      ?? [];
        $limits = $resp['data']['limits']     ?? [];
        $server = $resp['data']['server']     ?? [];

        $status = $sub['status'] ?? 'unknown';
        $colour = match ($status) {
            'active'    => '#0a7',
            'suspended' => '#c80',
            default     => '#888',
        };

        $zonesUsed  = (int) ($usage['zones']   ?? 0);
        $zonesLimit = (int) ($limits['zones']  ?? 0);
        $recsUsed   = (int) ($usage['records'] ?? 0);
        $recsLimit  = (int) ($limits['records'] ?? 0);

        $zoneBar = $this->progressBar($zonesUsed, $zonesLimit);
        $recsBar = $this->progressBar($recsUsed, $recsLimit);

        $lastSync = $usage['last_synced_at']
            ?? $sub['last_synced_at']
            ?? $server['last_synced_at']
            ?? null;
        $lastSyncStr = $lastSync
            ? $this->h($lastSync)
            : '<span style="color:#9ca3af;">—</span>';

        // ZONE-LIST-01 / ADMIN-PAGE-01 (v2.5.2): the first page of zone names. /api/v1/zones
        // pages at a fixed 50 and ignores per_page; the module sent per_page=20 and said
        // "… and more" after 20 rows, so it said so for 20-50 zones it had all shown. The
        // remainder now comes from meta.total.
        $zoneNames = '<span style="color:#9ca3af;">—</span>';
        $zonesResp = $this->api->get('/api/v1/zones', ['sub_client_id' => $id]);
        if ($zonesResp['ok'] && !empty($zonesResp['data']) && is_array($zonesResp['data'])) {
            $rows      = array_values(array_filter($zonesResp['data'], 'is_array'));
            $names     = array_map(fn ($z) => $this->h($z['name'] ?? ''), $rows);
            $zoneNames = implode('<br>', $names);
            $total     = (int) ($zonesResp['meta']['total'] ?? 0);
            if ($total > count($names)) {
                $zoneNames .= '<br><em style="color:#9ca3af;font-size:11px;">… and '
                    . $this->h(number_format($total - count($names))) . ' more</em>';
            }
        }

        return '<table style="border-collapse:collapse;font-size:13px;width:100%;">'
            . '<tr><th style="text-align:left;padding:3px 8px;">Module version</th>'
            .     '<td style="padding:3px 8px;color:#6b7280;">paneldns-hostbill v' . $this->h($this->version) . '</td></tr>'
            . '<tr><th style="text-align:left;padding:3px 8px;">Sub-client ID</th>'
            .     '<td style="padding:3px 8px;font-weight:600;">' . $this->h($id) . '</td></tr>'
            . '<tr><th style="text-align:left;padding:3px 8px;">Status</th>'
            .     '<td style="padding:3px 8px;color:' . $this->h($colour) . ';font-weight:600;text-transform:capitalize;">' . $this->h($status) . '</td></tr>'
            . '<tr><th style="text-align:left;padding:3px 8px;">Sub-client Email</th>'
            .     '<td style="padding:3px 8px;">' . $this->h($sub['email'] ?? '') . '</td></tr>'
            . '<tr><th style="text-align:left;padding:3px 8px;">Zones used / limit</th>'
            .     '<td style="padding:3px 8px;">'
            .         $this->h("{$zonesUsed} / " . ($zonesLimit > 0 ? $zonesLimit : '∞'))
            .         $zoneBar
            .     '</td></tr>'
            . '<tr><th style="text-align:left;padding:3px 8px;">Records used / limit</th>'
            .     '<td style="padding:3px 8px;">'
            .         $this->h("{$recsUsed} / " . ($recsLimit > 0 ? $recsLimit : '∞'))
            .         $recsBar
            .     '</td></tr>'
            . '<tr><th style="text-align:left;padding:3px 8px;">Last sync</th>'
            .     '<td style="padding:3px 8px;">' . $lastSyncStr . '</td></tr>'
            . '<tr><th style="text-align:left;padding:3px 8px;vertical-align:top;">Zones</th>'
            .     '<td style="padding:3px 8px;font-size:12px;">' . $zoneNames . '</td></tr>'
            . '</table>';
    }

    // ── Client area ───────────────────────────────────────────────────────────

    /**
     * Called by HostBill to render HTML in the client portal service view.
     * Returns a self-contained HTML block embedded in HostBill's page.
     *
     * Navigation is GET-based (?pdns=zones, ?pdns=records&zone=N, etc.).
     * Mutations are POST-based (hidden pdns_action field in each form).
     * All server-supplied values are escaped with htmlspecialchars().
     */
    public function clientArea(): string
    {
        if (!$this->api) {
            return '<div class="alert alert-danger">PanelDNS: server connection not configured. Please contact support.</div>';
        }

        if ($this->subClientId() <= 0) {
            return '<div class="alert alert-info">Your DNS hosting account is being set up. Please check back shortly or contact support.</div>';
        }

        // RATE-01: rate-limit all client-area requests to 60 per minute per service.
        // Uses a session counter since \WHMCS\Cache\Store is not available in HostBill.
        // Mirrors the FIX-M6 rate limit in EmbeddedDnsManager::handle() in the WHMCS module.
        if ($this->rateLimitExceeded()) {
            return '<div class="alert alert-danger">Too many requests. Please wait a moment and try again.</div>';
        }

        // POST mutations take priority over GET page renders.
        $postAction = trim((string) ($_POST['pdns_action'] ?? ''));
        if ($postAction !== '') {
            return $this->dispatchPostAction($postAction);
        }

        $getPage = trim((string) ($_GET['pdns'] ?? ''));

        // SSO redirect: mint a token and use a JS redirect (since we return HTML).
        if ($getPage === 'sso') {
            return $this->doClientSsoRedirect();
        }

        // EXPORT-01: BIND zone download — streams file and exits (never returns HTML).
        if ($getPage === 'zone-export') {
            return $this->doZoneExport();
        }

        return match ($getPage) {
            'zones'       => $this->renderZonesList(),
            'records'     => $this->renderRecords(),
            'zone-create' => $this->renderZoneCreate(),
            'zone-import' => $this->renderZoneImport(),
            default       => $this->renderOverview(),
        };
    }

    // ── POST dispatch ─────────────────────────────────────────────────────────

    /**
     * Dispatch a POST mutation after verifying CSRF.
     * All mutating form submissions go through here.
     */
    private function dispatchPostAction(string $action): string
    {
        $this->requireCsrf();

        return match ($action) {
            'do-zone-create'   => $this->doZoneCreate(),
            'do-zone-import'   => $this->doZoneImport(),
            'do-zone-delete'   => $this->doZoneDelete(),
            'do-record-create' => $this->doRecordCreate(),
            'do-record-update' => $this->doRecordUpdate(),
            'do-record-delete' => $this->doRecordDelete(),
            'do-dnssec-toggle' => $this->doDnssecToggle(),
            default            => $this->renderOverview(),
        };
    }

    // ── Client area pages ─────────────────────────────────────────────────────

    /**
     * Overview — default client area view.
     * Shows usage cards, nameservers, zone health widget, and action buttons.
     */
    private function renderOverview(): string
    {
        $id   = $this->subClientId();
        $out  = $this->flashHtml();

        $resp = $this->cachedSubClientSummary($id);
        if (!$resp['ok']) {
            return $out
                . '<div class="alert alert-warning">Could not load account details. Please try again or contact support.</div>'
                . '<a href="' . $this->h($this->pageUrl('sso')) . '" class="btn btn-primary">Login to PanelDNS Portal</a>';
        }

        $sub    = $resp['data']['sub_client'] ?? [];
        $usage  = $resp['data']['usage']      ?? [];
        $limits = $resp['data']['limits']     ?? [];
        $status = $sub['status'] ?? 'unknown';

        // Suspension notice.
        if ($status === 'suspended') {
            $out .= '<div class="alert alert-danger"><strong>Your account is currently suspended.</strong> '
                . 'Please contact support to restore access.</div>';
        }

        // Usage cards.
        $zonesUsed  = (int) ($usage['zones']   ?? 0);
        $zonesLimit = (int) ($limits['zones']  ?? 0);
        $recsUsed   = (int) ($usage['records'] ?? 0);
        $recsLimit  = (int) ($limits['records'] ?? 0);

        $out .= '<div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:16px;">';
        $out .= $this->usageCard('DNS Zones',   $zonesUsed, $zonesLimit);
        $out .= $this->usageCard('DNS Records', $recsUsed,  $recsLimit);
        $out .= '</div>';

        // Nameservers.
        $ns = $this->cachedNameservers();
        if (!empty($ns)) {
            $out .= '<div class="panel panel-default" style="margin-bottom:16px;">'
                . '<div class="panel-heading"><strong>Your Nameservers</strong></div>'
                . '<div class="panel-body"><p style="margin-bottom:8px;color:#6b7280;font-size:13px;">'
                . 'Point your domains to these nameservers:</p>'
                . '<ul style="margin:0;padding-left:20px;">';
            foreach ($ns as $n) {
                $out .= '<li><code>' . $this->h($n) . '</code></li>';
            }
            $out .= '</ul></div></div>';
        }

        // Zone health widget: surface only troubled zones so client sees problems first.
        // ADMIN-PAGE-01: the first page (a fixed 50); per_page=20 was ignored.
        try {
            $zonesResp = $this->api->get('/api/v1/zones', ['sub_client_id' => $id]);
            if ($zonesResp['ok'] && !empty($zonesResp['data'])) {
                $troubled = array_filter($zonesResp['data'], fn ($z) => ($z['status'] ?? 'active') !== 'active');
                if (!empty($troubled)) {
                    $out .= '<div class="alert alert-warning"><strong>Zone issues detected:</strong>'
                        . '<ul style="margin:4px 0 0 16px;">';
                    foreach ($troubled as $z) {
                        $out .= '<li>' . $this->h($z['name'] ?? '') . ' — ' . $this->h($z['status'] ?? '') . '</li>';
                    }
                    $out .= '</ul></div>';
                }
            }
        } catch (\Throwable $e) { /* non-fatal — widget simply does not render */ }

        // Action buttons.
        $out .= '<div style="display:flex;gap:8px;flex-wrap:wrap;">';
        $out .= '<a href="' . $this->h($this->pageUrl('zones')) . '" class="btn btn-primary">Manage DNS Zones</a> ';
        $out .= '<a href="' . $this->h($this->pageUrl('sso'))   . '" class="btn btn-default">Open Full Portal</a>';
        $out .= '</div>';

        return $out;
    }

    /**
     * Zones list — table of all zones for this sub-client.
     */
    private function renderZonesList(): string
    {
        $id    = $this->subClientId();
        // PAGE-01: zones page at a fixed 50 (per_page is ignored); read every page.
        $resp  = $this->api->getAllPages('/api/v1/zones', ['sub_client_id' => $id]);
        $zones = $resp['ok'] ? $resp['data'] : [];
        $csrf  = $this->csrfToken();
        $out   = $this->flashHtml();

        $out .= '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">'
            . '<h4 style="margin:0;">DNS Zones</h4>'
            . '<div>'
            . '<a href="' . $this->h($this->pageUrl('zone-create')) . '" class="btn btn-sm btn-success">+ Add Zone</a> '
            . '<a href="' . $this->h($this->pageUrl('zone-import')) . '" class="btn btn-sm btn-default">Import BIND</a> '
            . '<a href="' . $this->h($this->pageUrl()) . '" class="btn btn-sm btn-link">← Overview</a>'
            . '</div></div>';

        if (!$resp['ok']) {
            // ERR-LEAK-01: generic on 0/5xx, the detail to the error log.
            $out .= '<div class="alert alert-danger">Could not load zones: ' . $this->h($this->apiError($resp, 'API error')) . '</div>';
            return $out;
        }

        if (empty($zones)) {
            $out .= '<div class="alert alert-info">No zones yet. '
                . '<a href="' . $this->h($this->pageUrl('zone-create')) . '">Add your first zone →</a></div>';
            return $out;
        }

        $out .= '<table class="table table-striped table-hover" style="font-size:13px;">'
            . '<thead><tr><th>Zone Name</th><th>Status</th><th>Actions</th></tr></thead>'
            . '<tbody>';

        foreach ($zones as $zone) {
            $zid      = (int) ($zone['id'] ?? 0);
            $name     = (string) ($zone['name'] ?? '');
            $zstatus  = (string) ($zone['status'] ?? 'active');
            $zcolour  = $zstatus === 'active' ? '#0a7' : '#c80';

            $recordsUrl = $this->pageUrl('records') . '&zone=' . $zid;
            $exportUrl  = $this->pageUrl('zone-export') . '&zone=' . $zid;

            $out .= '<tr>'
                . '<td>' . $this->h($name) . '</td>'
                . '<td><span style="color:' . $this->h($zcolour) . ';font-weight:600;text-transform:capitalize;">'
                .     $this->h($zstatus) . '</span></td>'
                . '<td>'
                .     '<a href="' . $this->h($recordsUrl) . '" class="btn btn-xs btn-primary">Manage</a> '
                .     '<a href="' . $this->h($exportUrl)  . '" class="btn btn-xs btn-default">Export</a> '
                .     '<form method="POST" action="" style="display:inline;" '
                // JS-ESC-01: a JS string literal (jsString()), then HTML-escaped for the attribute.
                .         'onsubmit="return confirm(' . $this->h(self::jsString('Delete zone ' . $name . '? This cannot be undone.')) . ')">'
                .         '<input type="hidden" name="pdns_action" value="do-zone-delete">'
                .         '<input type="hidden" name="zone_id" value="' . $this->h($zid) . '">'
                .         '<input type="hidden" name="csrf" value="' . $this->h($csrf) . '">'
                .         '<button type="submit" class="btn btn-xs btn-danger">Delete</button>'
                .     '</form>'
                . '</td>'
                . '</tr>';
        }

        $out .= '</tbody></table>';
        return $out;
    }

    /**
     * Records page — table of records for one zone, plus add/edit forms and DNSSEC.
     */
    private function renderRecords(): string
    {
        $zoneId = (int) ($_GET['zone'] ?? 0);
        if ($zoneId <= 0) { return $this->renderZonesList(); }

        $zone = $this->fetchOwnZone($zoneId);
        if (!$zone) {
            $this->flash('error', 'Zone not found.');
            return $this->renderZonesList();
        }

        // PAGE-01: records honour per_page (1-500); read every page, not the first 200.
        $records = $this->api->getAllPages("/api/v1/zones/{$zoneId}/records", ['per_page' => 500]);
        $recs    = $records['ok'] ? $records['data'] : [];
        $dnssec  = $this->fetchDnssecStatus($zoneId);
        $ns      = $this->cachedNameservers();
        $csrf    = $this->csrfToken();
        $editId  = (int) ($_GET['edit'] ?? 0) ?: null;
        $out     = $this->flashHtml();

        // Header.
        $out .= '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">'
            . '<h4 style="margin:0;">Records: <strong>' . $this->h($zone['name'] ?? '') . '</strong></h4>'
            . '<a href="' . $this->h($this->pageUrl('zones')) . '" class="btn btn-sm btn-link">← Zones</a>'
            . '</div>';

        // NS-CARD-01: nameservers "point your domain here" card.
        if (!empty($ns)) {
            $out .= '<div style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:4px;padding:10px 14px;margin-bottom:14px;font-size:13px;">'
                . '<strong>Point your domain here:</strong> '
                . implode(', ', array_map(fn ($n) => '<code>' . $this->h($n) . '</code>', $ns))
                . '</div>';
        }

        if (!$records['ok']) {
            // ERR-LEAK-01: generic on 0/5xx, the detail to the error log.
            $out .= '<div class="alert alert-danger">Could not load records: ' . $this->h($this->apiError($records, 'API error')) . '</div>';
        } elseif (empty($recs)) {
            $out .= '<div class="alert alert-info">No records yet. Add one below.</div>';
        } else {
            $out .= '<table class="table table-condensed table-hover" style="font-size:12px;">'
                . '<thead><tr><th>Name</th><th>Type</th><th>Content</th><th>TTL</th><th>Prio</th><th>Actions</th></tr></thead>'
                . '<tbody>';

            foreach ($recs as $rec) {
                $rid    = (int) ($rec['id'] ?? 0);
                $isEdit = ($editId !== null && $editId === $rid);

                if ($isEdit) {
                    $out .= '<tr style="background:#fffbeb;"><td colspan="6">'
                        . $this->recordEditFormHtml($zoneId, $rec, $csrf)
                        . '</td></tr>';
                } else {
                    $editUrl = $this->pageUrl('records') . '&zone=' . $zoneId . '&edit=' . $rid;
                    $out .= '<tr>'
                        . '<td>' . $this->h($rec['name'] ?? '') . '</td>'
                        . '<td><span class="label label-default">' . $this->h($rec['type'] ?? '') . '</span></td>'
                        . '<td style="max-width:280px;word-break:break-all;">' . $this->h($rec['content'] ?? '') . '</td>'
                        . '<td>' . $this->h($rec['ttl'] ?? '') . '</td>'
                        . '<td>' . $this->h($rec['priority'] ?? '') . '</td>'
                        . '<td>'
                        .     '<a href="' . $this->h($editUrl) . '" class="btn btn-xs btn-default">Edit</a> '
                        .     '<form method="POST" action="" style="display:inline;" onsubmit="return confirm(\'Delete this record?\')">'
                        .         '<input type="hidden" name="pdns_action" value="do-record-delete">'
                        .         '<input type="hidden" name="zone_id" value="' . $this->h($zoneId) . '">'
                        .         '<input type="hidden" name="record_id" value="' . $this->h($rid) . '">'
                        .         '<input type="hidden" name="csrf" value="' . $this->h($csrf) . '">'
                        .         '<button type="submit" class="btn btn-xs btn-danger">Del</button>'
                        .     '</form>'
                        . '</td></tr>';
                }
            }
            $out .= '</tbody></table>';
        }

        // Add record form.
        $out .= '<div class="panel panel-default" style="margin-top:16px;">'
            . '<div class="panel-heading"><strong>Add Record</strong></div>'
            . '<div class="panel-body">'
            . $this->recordAddFormHtml($zoneId, $csrf)
            . '</div></div>';

        // DNSSEC-01: signing state + DS records card. null if provider doesn't support it.
        if ($dnssec !== null) {
            $enabled = (bool) ($dnssec['enabled'] ?? false);
            $out .= '<div class="panel panel-default" style="margin-top:12px;">'
                . '<div class="panel-heading"><strong>DNSSEC</strong></div>'
                . '<div class="panel-body">'
                . '<p>Signing is currently <strong>' . ($enabled ? 'enabled' : 'disabled') . '</strong>.</p>';
            if ($enabled && !empty($dnssec['ds_records'])) {
                $out .= '<p><strong>DS Records</strong> (add these to your domain registrar):</p>'
                    . '<ul style="font-family:monospace;font-size:12px;">';
                foreach ($dnssec['ds_records'] as $ds) {
                    $out .= '<li>' . $this->h($ds) . '</li>';
                }
                $out .= '</ul>';
            }
            $out .= '<form method="POST" action="">'
                . '<input type="hidden" name="pdns_action" value="do-dnssec-toggle">'
                . '<input type="hidden" name="zone_id" value="' . $this->h($zoneId) . '">'
                . '<input type="hidden" name="enable" value="' . ($enabled ? '0' : '1') . '">'
                . '<input type="hidden" name="csrf" value="' . $this->h($csrf) . '">'
                . '<button type="submit" class="btn btn-sm ' . ($enabled ? 'btn-warning' : 'btn-success') . '">'
                . ($enabled ? 'Disable DNSSEC' : 'Enable DNSSEC')
                . '</button></form>'
                . '</div></div>';
        }

        return $out;
    }

    /**
     * Zone create form.
     */
    private function renderZoneCreate(): string
    {
        $csrf = $this->csrfToken();
        $out  = $this->flashHtml();
        $out .= '<div style="max-width:480px;">'
            . '<div style="display:flex;justify-content:space-between;margin-bottom:12px;">'
            .     '<h4 style="margin:0;">Add DNS Zone</h4>'
            .     '<a href="' . $this->h($this->pageUrl('zones')) . '" class="btn btn-sm btn-link">← Zones</a>'
            . '</div>'
            . '<form method="POST" action="">'
            .     '<input type="hidden" name="pdns_action" value="do-zone-create">'
            .     '<input type="hidden" name="csrf" value="' . $this->h($csrf) . '">'
            .     '<div class="form-group">'
            .         '<label>Zone Name (domain)</label>'
            .         '<input type="text" name="name" class="form-control" placeholder="example.com" required autocomplete="off">'
            .     '</div>'
            .     '<button type="submit" class="btn btn-primary">Create Zone</button>'
            . '</form></div>';
        return $out;
    }

    /**
     * Zone import form (BIND-format text input).
     */
    private function renderZoneImport(): string
    {
        $csrf     = $this->csrfToken();
        $id       = $this->subClientId();
        // PAGE-01: every page, so a zone after the 50th can be picked.
        $zonesRsp = $this->api->getAllPages('/api/v1/zones', ['sub_client_id' => $id]);
        $zones    = $zonesRsp['ok'] ? $zonesRsp['data'] : [];
        $out      = $this->flashHtml();

        $out .= '<div style="max-width:640px;">'
            . '<div style="display:flex;justify-content:space-between;margin-bottom:12px;">'
            .     '<h4 style="margin:0;">Import BIND Zone</h4>'
            .     '<a href="' . $this->h($this->pageUrl('zones')) . '" class="btn btn-sm btn-link">← Zones</a>'
            . '</div>'
            . '<form method="POST" action="">'
            .     '<input type="hidden" name="pdns_action" value="do-zone-import">'
            .     '<input type="hidden" name="csrf" value="' . $this->h($csrf) . '">'
            .     '<div class="form-group">'
            .         '<label>Target Zone</label>'
            .         '<select name="zone_id" class="form-control" required>'
            .         '<option value="">— Select zone —</option>';
        foreach ($zones as $zone) {
            $out .= '<option value="' . $this->h($zone['id'] ?? '') . '">'
                . $this->h($zone['name'] ?? '') . '</option>';
        }
        $out .=     '</select></div>'
            . '<div class="form-group">'
            .     '<label>BIND Zone Data</label>'
            .     '<textarea name="bind" class="form-control" rows="12" maxlength="' . self::IMPORT_MAX_CHARS . '" '
            .         'placeholder="; paste BIND-format zone text here" required '
            .         'style="font-family:monospace;font-size:12px;"></textarea>'
            .     '<small class="text-muted">Maximum 51,200 characters. Depending on the zone\'s DNS server, '
            .         'records that are not in the file may be replaced, so include every record you want to keep.</small>'
            . '</div>'
            . '<button type="submit" class="btn btn-primary">Import</button>'
            . '</form></div>';
        return $out;
    }

    // ── Mutations ─────────────────────────────────────────────────────────────

    private function doZoneCreate(): string
    {
        $name = trim((string) ($_POST['name'] ?? ''));
        if ($name === '') {
            $this->flash('error', 'Zone name is required.');
            return $this->renderZoneCreate();
        }

        // FIX-H4: validate zone name — 253 char limit, no consecutive dots, RFC-safe chars.
        if (
            strlen($name) > 253
            || str_contains($name, '..')
            || !preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9_\-]|\.[a-zA-Z0-9])*$/', $name)
        ) {
            $this->flash('error', 'Invalid zone name.');
            return $this->renderZoneCreate();
        }

        $id = $this->subClientId();

        // QUOTA-01: pre-flight check — friendly message rather than a raw API error.
        $summary = $this->api->subClientSummary($id);
        if ($summary['ok']) {
            $used  = (int) ($summary['data']['usage']['zones']  ?? 0);
            $limit = (int) ($summary['data']['limits']['zones'] ?? 0);
            if ($limit > 0 && $used >= $limit) {
                $this->flash('error', "You've reached your zone limit ({$used}/{$limit}). Please contact support to upgrade.");
                return $this->renderZoneCreate();
            }
        }

        $resp = $this->api->post('/api/v1/zones', [
            'name'          => $name,
            'sub_client_id' => $id,
        ]);

        if (!$resp['ok']) {
            $this->flash('error', $this->zoneCreateError($resp, $name));
            return $this->renderZoneCreate();
        }

        $this->rotateCsrf();
        $this->flash('success', 'Zone ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ' created.');
        return $this->renderZonesList();
    }

    /** ZONE-OWN-03: what a client sees when PanelDNS refuses a zone name as taken. */
    const MSG_UNAVAILABLE = 'This zone name is unavailable.';

    /**
     * ZONE-OWN-03 (v2.5.2, as paneldns-reseller-whmcs 1.9.5): the client-facing line for a
     * failed create. A 409 ("Zone already exists.", which can be another customer's zone in
     * the same org) or a 422 about the name being taken shows only MSG_UNAVAILABLE, so the
     * client learns nothing about who holds the name; the PanelDNS detail goes to the
     * error log. Everything else (zone limit, plan restrictions, 5xx via ERR-LEAK-01) is
     * shown as before.
     */
    private function zoneCreateError(array $resp, string $name): string
    {
        $status = (int) ($resp['status'] ?? 0);
        if ($status === 409 || ($status === 422 && self::isNameConflict($resp))) {
            error_log('[paneldns-hostbill] zone create refused for service #' . $this->serviceId()
                . ' (' . $name . '): PanelDNS HTTP ' . $status . ': ' . substr((string) ($resp['error'] ?? '(no message)'), 0, 256));
            return self::MSG_UNAVAILABLE;
        }
        return 'Failed to create zone: ' . $this->apiError($resp);
    }

    /**
     * A 422 that refuses the name because it is taken or overlaps another zone: a
     * validation error on `name`, or wording such as "already exists" or "unavailable".
     * Same test as paneldns-reseller-whmcs's EmbeddedDnsManager::isNameConflict(). The
     * name's format is checked before the request, so a `name` validation error here is a
     * conflict, not a typo.
     *
     * @internal public for the stub test.
     */
    public static function isNameConflict(array $resp): bool
    {
        if (is_array($resp['errors'] ?? null) && array_key_exists('name', $resp['errors'])) {
            return true;
        }
        return (bool) preg_match(
            '/already\s+exist|unavailable|not\s+available|overlap|conflict|in\s+use|already\s+been\s+taken|duplicate/i',
            (string) ($resp['error'] ?? '')
        );
    }

    /**
     * EXPORT-01: stream the zone's BIND-format text as a file download.
     * Must be triggered via GET (?pdns=zone-export&zone=N). Outputs headers
     * + body and exits; never returns to the client area template.
     */
    private function doZoneExport(): string
    {
        $zoneId = (int) ($_GET['zone'] ?? 0);
        if ($zoneId <= 0) {
            $this->flash('error', 'Zone ID required for export.');
            return $this->renderZonesList();
        }

        $zone = $this->fetchOwnZone($zoneId);
        if (!$zone) {
            $this->flash('error', 'Zone not found.');
            return $this->renderZonesList();
        }

        $resp = $this->api->get("/api/v1/zones/{$zoneId}/export");

        // Export returns text/plain — check HTTP status, not 'ok' (which requires JSON).
        if (
            ($resp['status'] ?? 0) < 200
            || ($resp['status'] ?? 0) >= 300
            || trim((string) ($resp['raw_body'] ?? '')) === ''
        ) {
            $this->flash('error', 'Export failed. The zone may not have a DNS provider configured yet.');
            return $this->renderZonesList();
        }

        $zoneName = preg_replace('/[^a-z0-9._-]/i', '_', (string) ($zone['name'] ?? 'zone'));
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $zoneName . '.zone"');
        header('Content-Length: ' . strlen((string) $resp['raw_body']));
        header('Cache-Control: no-cache, no-store, must-revalidate');
        echo $resp['raw_body'];
        exit;
    }

    private function doZoneImport(): string
    {
        $zoneId   = (int) ($_POST['zone_id'] ?? 0);
        $bindText = (string) ($_POST['bind'] ?? '');

        if ($zoneId <= 0) { $this->flash('error', 'Pick a zone first.'); return $this->renderZoneImport(); }
        // SEC-H9: ownership check BEFORE size cap — prevents large payload allocation for non-owned zones.
        if (!$this->fetchOwnZone($zoneId)) { $this->flash('error', 'Zone not found.'); return $this->renderZoneImport(); }
        if (trim($bindText) === '') { $this->flash('error', 'Paste BIND-format zone text.'); return $this->renderZoneImport(); }
        // SEC-M03 / IMPORT-API-01: PanelDNS accepts at most IMPORT_MAX_CHARS characters
        // (`zone_file` max:51200, counted in characters), so refuse a longer file here.
        if (mb_strlen($bindText, 'UTF-8') > self::IMPORT_MAX_CHARS) {
            $this->flash('error', 'Zone file too large (max 51,200 characters).');
            return $this->renderZoneImport();
        }

        // IMPORT-API-01: the field is `zone_file`. The module sent `bind`, which PanelDNS
        // does not read, so every import failed validation (422).
        $resp = $this->api->post("/api/v1/zones/{$zoneId}/import", ['zone_file' => $bindText]);
        if (!$resp['ok']) {
            $this->flash('error', 'Import failed: ' . $this->apiError($resp));
            return $this->renderZoneImport();
        }

        // IMPORT-API-01: the reply is `data: null`; there is no imported-record count.
        $this->rotateCsrf();
        $this->flash('success', 'Zone file imported.');
        // Redirect to the records page for the just-imported zone, matching WHMCS behaviour
        // (EmbeddedDnsManager::doZoneImport() calls redirectTo('records', "&zone={$zoneId}")).
        $_GET['zone'] = $zoneId;
        return $this->renderRecords();
    }

    private function doZoneDelete(): string
    {
        $zoneId = (int) ($_POST['zone_id'] ?? 0);
        if ($zoneId <= 0 || !$this->fetchOwnZone($zoneId)) {
            $this->flash('error', 'Zone not found.');
            return $this->renderZonesList();
        }

        $resp = $this->api->delete("/api/v1/zones/{$zoneId}");
        if (!$resp['ok']) {
            $this->flash('error', 'Delete failed: ' . $this->apiError($resp));
            return $this->renderZonesList();
        }

        $this->rotateCsrf();
        if (!empty($resp['warning'])) {
            // DELETE-WARN-01: deleted in PanelDNS, but its DNS server refused; PanelDNS
            // retries nightly and says so in `warning`. Show it rather than "Zone deleted."
            $this->flash('warning', 'Zone deleted in PanelDNS, with a warning: ' . (string) $resp['warning']);
        } else {
            $this->flash('success', 'Zone deleted.');
        }
        return $this->renderZonesList();
    }

    private function doRecordCreate(): string
    {
        $zoneId = (int) ($_POST['zone_id'] ?? 0);
        if (!$this->fetchOwnZone($zoneId)) {
            $this->flash('error', 'Zone not found.');
            return $this->renderZonesList();
        }

        try {
            $payload = $this->recordPayloadFromPost();
        } catch (\InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
            return $this->renderRecords();
        }

        $resp = $this->api->post("/api/v1/zones/{$zoneId}/records", $payload);
        if (!$resp['ok']) {
            $this->flash('error', 'Add record failed: ' . $this->apiError($resp));
        } else {
            $this->rotateCsrf();
            $this->flash('success', 'Record added.');
        }
        return $this->renderRecords();
    }

    private function doRecordUpdate(): string
    {
        $zoneId   = (int) ($_POST['zone_id']   ?? 0);
        $recordId = (int) ($_POST['record_id'] ?? 0);

        if (!$this->fetchOwnZone($zoneId) || $recordId <= 0) {
            $this->flash('error', 'Record not found.');
            return $this->renderZonesList();
        }

        // FIX-H3: verify the record belongs to this zone before mutating it.
        $rec = $this->api->get("/api/v1/zones/{$zoneId}/records/{$recordId}");
        if (!$rec['ok']) {
            $this->flash('error', 'Record not found.');
            return $this->renderZonesList();
        }

        try {
            $payload = $this->recordPayloadFromPost();
        } catch (\InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
            return $this->renderRecords();
        }

        $resp = $this->api->patch("/api/v1/zones/{$zoneId}/records/{$recordId}", $payload);
        if (!$resp['ok']) {
            $this->flash('error', 'Update failed: ' . $this->apiError($resp));
        } else {
            $this->rotateCsrf();
            $this->flash('success', 'Record updated.');
        }
        return $this->renderRecords();
    }

    private function doRecordDelete(): string
    {
        $zoneId   = (int) ($_POST['zone_id']   ?? 0);
        $recordId = (int) ($_POST['record_id'] ?? 0);

        if (!$this->fetchOwnZone($zoneId) || $recordId <= 0) {
            $this->flash('error', 'Record not found.');
            return $this->renderZonesList();
        }

        // FIX-H3: verify the record belongs to this zone before deleting it.
        $rec = $this->api->get("/api/v1/zones/{$zoneId}/records/{$recordId}");
        if (!$rec['ok']) {
            $this->flash('error', 'Record not found.');
            return $this->renderZonesList();
        }

        $resp = $this->api->delete("/api/v1/zones/{$zoneId}/records/{$recordId}");
        if (!$resp['ok']) {
            $this->flash('error', 'Delete failed: ' . $this->apiError($resp));
        } else {
            $this->rotateCsrf();
            $this->flash('success', 'Record deleted.');
        }
        return $this->renderRecords();
    }

    /**
     * DNSSEC-01: toggle DNSSEC signing on a zone.
     */
    private function doDnssecToggle(): string
    {
        $zoneId = (int) ($_POST['zone_id'] ?? 0);
        if (!$this->fetchOwnZone($zoneId)) {
            $this->flash('error', 'Zone not found.');
            return $this->renderZonesList();
        }

        $enable = isset($_POST['enable']) && (string) $_POST['enable'] === '1';
        $resp   = $this->api->post("/api/v1/zones/{$zoneId}/dnssec", ['enable' => $enable]);

        if (!$resp['ok']) {
            $this->flash('error', 'DNSSEC ' . ($enable ? 'enable' : 'disable') . ' failed: ' . $this->apiError($resp));
        } else {
            $this->rotateCsrf();
            $this->flash(
                'success',
                $enable
                    ? 'DNSSEC enabled. Add the DS records shown below to your domain registrar to complete setup.'
                    : 'DNSSEC disabled.'
            );
        }
        return $this->renderRecords();
    }

    /**
     * SSO redirect from within the client area (GET ?pdns=sso).
     * Uses JavaScript window.location since we are returning HTML — cannot
     * issue a real 302 from inside clientArea() without exiting.
     */
    private function doClientSsoRedirect(): string
    {
        $id   = $this->subClientId();
        $resp = $this->api->mintSubClientSsoToken($id);

        if (self::isSsoRefusedPlatformAdmin($resp)) {
            error_log('[paneldns-hostbill] client-area SSO refused for sub-client #' . $id
                . ': PanelDNS will not issue SSO for a platform administrator (sso_refused_platform_admin).');
            $this->flash('error', self::SSO_REFUSED_CLIENT_MESSAGE);
            return $this->renderOverview();
        }

        if (
            $resp['ok']
            && !empty($resp['data']['login_url'])
            && str_starts_with((string) ($resp['data']['login_url'] ?? ''), 'https://')
        ) {
            $url = $this->h($resp['data']['login_url']);
            return '<script>window.location.href="' . $url . '";</script>'
                . '<p>Redirecting to PanelDNS portal…</p>'
                . '<p><a href="' . $url . '">Click here if not redirected automatically</a>.</p>';
        }

        $this->flash('error', 'Could not generate portal login link. Please try again or contact support.');
        return $this->renderOverview();
    }

    // ── Drift sync ────────────────────────────────────────────────────────────

    /**
     * Drift-sync check: compare PanelDNS sub-client statuses against the
     * caller-supplied HostBill service status map and report mismatches.
     *
     * Wire this into HostBill's Task Scheduler to run nightly or hourly.
     * Pass the service map via $this->options['drift_sync_map']:
     *
     *   [
     *     ['sub_client_id' => 123, 'status' => 'Active'],
     *     ['sub_client_id' => 456, 'status' => 'Suspended'],
     *   ]
     *
     * @return array{
     *   checked: int,
     *   mismatched: list<array{sub_client_id: int, hb_status: string, pdns_status: string}>
     * }
     */
    public function driftSync(): array
    {
        $map = $this->options['drift_sync_map'] ?? [];
        if (!is_array($map) || empty($map)) {
            return ['checked' => 0, 'mismatched' => []];
        }

        $checked    = 0;
        $mismatched = [];

        foreach ($map as $entry) {
            $scId     = (int)   ($entry['sub_client_id'] ?? 0);
            $hbStatus = strtolower(trim((string) ($entry['status'] ?? '')));
            if ($scId <= 0 || $hbStatus === '') continue;
            if (!$this->api) continue;

            $resp = $this->api->subClientSummary($scId);
            if (!$resp['ok']) continue;

            $checked++;
            $pdnsStatus = strtolower((string) ($resp['data']['sub_client']['status'] ?? ''));

            // Mismatch: PanelDNS says suspended but HostBill considers active, or vice versa.
            if (
                ($hbStatus === 'active'    && $pdnsStatus === 'suspended')
                || ($hbStatus === 'suspended' && $pdnsStatus === 'active')
            ) {
                $mismatched[] = [
                    'sub_client_id' => $scId,
                    'hb_status'     => $hbStatus,
                    'pdns_status'   => $pdnsStatus,
                ];
            }
        }

        return ['checked' => $checked, 'mismatched' => $mismatched];
    }

    // ── Domain lifecycle hooks ────────────────────────────────────────────────

    /**
     * DOMAIN-02: auto-delete the DNS zone when a domain is terminated.
     * HostBill calls this method (if it exists) on domain termination.
     *
     * Gated on option10 ("Auto-Delete Zone on Domain Expiry"). Non-fatal —
     * zone deletion failure must never block the billing-level domain termination.
     */
    public function terminateDomain(): bool
    {
        if (empty($this->options['option10']['value'])) {
            return true; // feature disabled — no-op
        }

        if (!$this->api) {
            return true; // can't reach PanelDNS — best-effort, return success
        }

        $domain = trim((string) ($this->account_details['domain'] ?? ''));
        if ($domain === '') {
            return true;
        }

        $this->doAutoDeleteZone($domain);
        return true;
    }

    /**
     * DOMAIN-01 helper: create a zone on PanelDNS for this sub-client.
     *
     * Validates the domain name (253 char limit, no consecutive dots, RFC chars)
     * then calls POST /api/v1/zones. Non-fatal — logs errors without throwing.
     */
    private function doAutoCreateZone(string $domain): bool
    {
        $subClientId = $this->subClientId();
        if ($subClientId <= 0) {
            error_log('[paneldns-hostbill] doAutoCreateZone: no sub_client_id for domain ' . $domain);
            return false;
        }

        // ZONE-VALID-01: mirrors DnsManagerValidator zone name checks.
        if (
            strlen($domain) > 253
            || str_contains($domain, '..')
            || !preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9_\-]|\.[a-zA-Z0-9])*$/', $domain)
        ) {
            error_log('[paneldns-hostbill] doAutoCreateZone: invalid domain "' . $domain . '"');
            return false;
        }

        try {
            $resp = $this->api->post('/api/v1/zones', [
                'name'          => $domain,
                'sub_client_id' => $subClientId,
            ]);

            if (!$resp['ok']) {
                error_log('[paneldns-hostbill] doAutoCreateZone: API error for "' . $domain . '": '
                    . ($resp['error'] ?? 'unknown'));
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] doAutoCreateZone exception for "' . $domain . '": ' . get_class($e));
            return false;
        }
    }

    /**
     * DOMAIN-02 helper: find and delete the zone for this sub-client.
     *
     * Calls GET /api/v1/zones?name={domain}&sub_client_id={id} to locate the zone, then
     * DELETE /api/v1/zones/{id}. Non-fatal.
     *
     * ZONE-LOOKUP-01 (v2.5.2): `name` is PanelDNS's exact, case-insensitive match
     * (ZoneController::index lower-cases it). The module sent `search`, a substring match,
     * with `per_page=5`, which /zones ignores (fixed 50 per page): with more than 50 zones
     * containing the domain (example.com inside sub.example.com, myexample.com, …) the
     * exact zone could be off the first page and the delete was silently skipped. A failed
     * lookup is now logged and reported, not treated as "already gone".
     */
    private function doAutoDeleteZone(string $domain): bool
    {
        $subClientId = $this->subClientId();
        if ($subClientId <= 0) {
            error_log('[paneldns-hostbill] doAutoDeleteZone: no sub_client_id for domain ' . $domain);
            return false;
        }

        try {
            $search = $this->api->get('/api/v1/zones', [
                'name'          => strtolower($domain),
                'sub_client_id' => $subClientId,
            ]);

            if (!$search['ok']) {
                error_log('[paneldns-hostbill] doAutoDeleteZone: zone lookup failed for "' . $domain . '": '
                    . ($search['error'] ?? 'unknown'));
                return false;
            }
            if (empty($search['data']) || !is_array($search['data'])) {
                return true; // no such zone: already gone
            }

            // Belt and braces: the exact name, and this sub-client's zone.
            $zoneId = 0;
            foreach ($search['data'] as $z) {
                if (is_array($z)
                    && strtolower((string) ($z['name'] ?? '')) === strtolower($domain)
                    && (int) ($z['sub_client_id'] ?? 0) === $subClientId) {
                    $zoneId = (int) ($z['id'] ?? 0);
                    break;
                }
            }

            if ($zoneId <= 0) {
                return true; // not found — already gone
            }

            $resp = $this->api->delete("/api/v1/zones/{$zoneId}");
            if (!$resp['ok'] && ($resp['status'] ?? 0) !== 404) {
                error_log('[paneldns-hostbill] doAutoDeleteZone: API error for "' . $domain . '": '
                    . ($resp['error'] ?? 'unknown'));
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] doAutoDeleteZone exception for "' . $domain . '": ' . get_class($e));
            return false;
        }
    }

    // ── Client profile sync ───────────────────────────────────────────────────

    /**
     * CLIENT-SYNC-01: push HostBill client profile updates to PanelDNS.
     * HostBill calls this method (if it exists) whenever a client profile is updated.
     *
     * Builds a PATCH payload from the client's name and locale, and calls
     * PATCH /api/v1/sub-clients/{id}, addressed by the stored sub-client ID only.
     * Non-fatal — always returns true; errors are logged but do not interrupt the
     * HostBill save flow.
     *
     * SEC-LINK-01: the email is deliberately NOT sent. It is the sub-client's login
     * identity, HostBill does not verify a changed client email, and PanelDNS keeps
     * the Reseller API PATCH email-free for the same reason (it ignored the field).
     * Change a sub-client's email in PanelDNS itself.
     *
     * Mirrors PanelDnsResellerHooks::onClientEdit() from the WHMCS module.
     */
    public function updateClient(): bool
    {
        if (!$this->api) {
            return true; // no connection — best-effort
        }

        $subClientId = $this->subClientId();
        if ($subClientId <= 0) {
            return true; // not yet provisioned — nothing to sync
        }

        // Build name: prefer firstname + lastname; fall back to company name.
        $firstName = trim((string) ($this->client_data['firstname'] ?? ''));
        $lastName  = trim((string) ($this->client_data['lastname']  ?? ''));
        $company   = trim((string) ($this->client_data['company']   ?? ''));
        $name      = trim($firstName . ' ' . $lastName);
        if ($name === '') $name = $company;
        if ($name === '') $name = (string) ($this->client_data['email'] ?? '');

        $locale = $this->resolveLocale((string) ($this->client_data['language'] ?? ''));

        $patch = array_filter([
            'name'   => $name  !== '' ? $name  : null,
            'locale' => $locale !== '' ? $locale : null,
        ], fn ($v) => $v !== null);

        if (empty($patch)) {
            return true;
        }

        try {
            $resp = $this->api->patch("/api/v1/sub-clients/{$subClientId}", $patch);
            if (!$resp['ok']) {
                error_log('[paneldns-hostbill] updateClient: PATCH failed for sub-client #' . $subClientId
                    . ': ' . ($resp['error'] ?? 'unknown'));
            }
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] updateClient exception for sub-client #' . $subClientId . ': ' . get_class($e));
        }

        return true; // always non-fatal
    }

    /**
     * CLIENT-SYNC-02: map HostBill language names to ISO 639-1 locale codes.
     * HostBill stores language as a full English name (e.g. "English", "Spanish").
     * PanelDNS expects an ISO code (e.g. "en", "es").
     */
    private function resolveLocale(string $language): string
    {
        $map = [
            'english'    => 'en',
            'spanish'    => 'es',
            'french'     => 'fr',
            'german'     => 'de',
            'portuguese' => 'pt',
            'chinese'    => 'zh',
            'italian'    => 'it',
            'dutch'      => 'nl',
            'russian'    => 'ru',
            'japanese'   => 'ja',
            'arabic'     => 'ar',
            'polish'     => 'pl',
            'turkish'    => 'tr',
            'swedish'    => 'sv',
            'norwegian'  => 'no',
            'danish'     => 'da',
            'finnish'    => 'fi',
            'czech'      => 'cs',
            'hungarian'  => 'hu',
            'romanian'   => 'ro',
        ];

        $key = strtolower(trim($language));
        // If it's already an ISO code (2 letters), pass through.
        if (preg_match('/^[a-z]{2}(-[a-zA-Z]{2,4})?$/', $key)) {
            return $key;
        }
        return $map[$key] ?? '';
    }

    // ── Account discovery ─────────────────────────────────────────────────────

    /**
     * LIST-ACCOUNTS-01: fetch all sub-clients from PanelDNS for import/discovery.
     * HostBill calls this for account listing / import from a live server.
     *
     * PAGE-01: pages GET /api/v1/sub-clients by the API's own `meta` (page, per_page,
     * total) through PanelDnsApiHb::getAllPages(), up to 100 pages (5,000 sub-clients).
     * It used to send per_page=100 and stop on a page shorter than 100 rows; the server
     * pages at a fixed 50 and ignores per_page, so only the first 50 were ever listed.
     * Returns an array in HostBill's expected format: each row has username, domain,
     * plan, status.
     *
     * Mirrors ListAccounts() in the WHMCS provisioning module.
     *
     * SEC-LINK-01: discovery only. The rows carry no Sub-client ID, so an account
     * imported from this list stays unlinked (subClientId() = 0: no SSO, no DNS
     * access) until an admin enters its Sub-client ID by hand. Bulk Sync no longer
     * completes that link by email, so nothing here attaches a HostBill account to
     * an existing sub-client because the emails match.
     *
     * @return array<int, array{username: string, domain: string, plan: string, status: string}>
     */
    public function getAccounts(): array
    {
        if (!$this->api) {
            return [];
        }

        try {
            $resp = $this->api->getAllPages('/api/v1/sub-clients');
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] getAccounts: API exception: ' . get_class($e));
            return [];
        }

        // As before, a failure part-way returns the rows read so far.
        if (!$resp['ok']) {
            error_log('[paneldns-hostbill] getAccounts: listing stopped early: ' . ($resp['error'] ?? 'API error'));
        }
        if ($resp['truncated']) {
            error_log('[paneldns-hostbill] getAccounts: more than ' . PanelDnsApiHb::MAX_PAGES . ' pages; the rest were not listed.');
        }

        $accounts = [];
        foreach ($resp['data'] as $sc) {
            $accounts[] = [
                // HostBill uses 'username' as the unique identifier column.
                'username' => (string) ($sc['email'] ?? ''),
                // 'domain' is used as the display name / label in HostBill.
                'domain'   => (string) ($sc['name'] ?? ''),
                // 'plan' maps to the zone limit so admins can see the quota tier.
                'plan'     => (string) ($sc['zone_limit'] ?? ''),
                // 'status' maps to active/suspended directly.
                'status'   => (string) ($sc['status'] ?? 'active'),
            ];
        }

        return $accounts;
    }

    // ── HTML component helpers ────────────────────────────────────────────────

    private function usageCard(string $label, int $used, int $limit): string
    {
        $limitStr = $limit > 0 ? (string) $limit : '∞';
        $bar      = $this->progressBar($used, $limit);
        return '<div style="border:1px solid #e5e7eb;border-radius:6px;padding:12px 16px;min-width:160px;">'
            . '<div style="font-size:11px;color:#6b7280;text-transform:uppercase;letter-spacing:.05em;">'
            .     $this->h($label)
            . '</div>'
            . '<div style="font-size:22px;font-weight:700;margin:4px 0;">'
            .     $this->h((string) $used)
            .     '<span style="font-size:14px;color:#9ca3af;">/' . $this->h($limitStr) . '</span>'
            . '</div>'
            . $bar
            . '</div>';
    }

    private function progressBar(int $used, int $limit): string
    {
        if ($limit <= 0) return '';
        $pct   = min(100, (int) round($used * 100 / $limit));
        $color = $pct >= 90 ? '#dc2626' : ($pct >= 75 ? '#f59e0b' : '#0891b2');
        return ' <span style="display:inline-block;width:80px;height:8px;background:#e5e7eb;border-radius:4px;vertical-align:middle;overflow:hidden;">'
            . '<span style="display:block;height:100%;width:' . $pct . '%;background:' . $color . ';border-radius:4px;"></span>'
            . '</span>'
            . ' <span style="color:#6b7280;font-size:11px;">' . $pct . '%</span>';
    }

    private function recordAddFormHtml(int $zoneId, string $csrf): string
    {
        $types    = ['A','AAAA','CNAME','MX','TXT','NS','SRV','CAA','PTR','TLSA','SSHFP','HTTPS','NAPTR'];
        $typeOpts = implode('', array_map(fn ($t) => '<option>' . $this->h($t) . '</option>', $types));

        return '<div style="display:grid;grid-template-columns:1fr 90px 1fr 80px 70px auto;gap:6px;align-items:end;">'
            . '<form method="POST" action="" style="display:contents;">'
            .   '<input type="hidden" name="pdns_action" value="do-record-create">'
            .   '<input type="hidden" name="zone_id" value="' . $this->h($zoneId) . '">'
            .   '<input type="hidden" name="csrf" value="' . $this->h($csrf) . '">'
            .   '<div><label style="font-size:11px;display:block;margin-bottom:2px;">Name</label>'
            .       '<input type="text" name="name" value="@" class="form-control input-sm" required></div>'
            .   '<div><label style="font-size:11px;display:block;margin-bottom:2px;">Type</label>'
            .       '<select name="type" class="form-control input-sm">' . $typeOpts . '</select></div>'
            .   '<div><label style="font-size:11px;display:block;margin-bottom:2px;">Content</label>'
            .       '<input type="text" name="content" class="form-control input-sm" required></div>'
            .   '<div><label style="font-size:11px;display:block;margin-bottom:2px;">TTL</label>'
            .       '<input type="number" name="ttl" value="3600" min="60" class="form-control input-sm"></div>'
            .   '<div><label style="font-size:11px;display:block;margin-bottom:2px;">Prio</label>'
            .       '<input type="number" name="priority" value="" class="form-control input-sm"></div>'
            .   '<div><button type="submit" class="btn btn-sm btn-primary">Add</button></div>'
            . '</form>'
            . '</div>';
    }

    private function recordEditFormHtml(int $zoneId, array $rec, string $csrf): string
    {
        $rid      = (int) ($rec['id'] ?? 0);
        $types    = ['A','AAAA','CNAME','MX','TXT','NS','SRV','CAA','PTR','TLSA','SSHFP','HTTPS','NAPTR'];
        $current  = strtoupper((string) ($rec['type'] ?? 'A'));
        $typeOpts = implode('', array_map(
            fn ($t) => '<option' . ($t === $current ? ' selected' : '') . '>' . $this->h($t) . '</option>',
            $types
        ));
        $cancelUrl = $this->pageUrl('records') . '&zone=' . $zoneId;

        return '<div style="display:grid;grid-template-columns:1fr 90px 1fr 80px 70px auto;gap:6px;align-items:end;">'
            . '<form method="POST" action="" style="display:contents;">'
            .   '<input type="hidden" name="pdns_action" value="do-record-update">'
            .   '<input type="hidden" name="zone_id" value="' . $this->h($zoneId) . '">'
            .   '<input type="hidden" name="record_id" value="' . $this->h($rid) . '">'
            .   '<input type="hidden" name="csrf" value="' . $this->h($csrf) . '">'
            .   '<div><label style="font-size:11px;">Name</label>'
            .       '<input type="text" name="name" value="' . $this->h($rec['name'] ?? '@') . '" class="form-control input-sm" required></div>'
            .   '<div><label style="font-size:11px;">Type</label>'
            .       '<select name="type" class="form-control input-sm">' . $typeOpts . '</select></div>'
            .   '<div><label style="font-size:11px;">Content</label>'
            .       '<input type="text" name="content" value="' . $this->h($rec['content'] ?? '') . '" class="form-control input-sm" required></div>'
            .   '<div><label style="font-size:11px;">TTL</label>'
            .       '<input type="number" name="ttl" value="' . $this->h($rec['ttl'] ?? 3600) . '" min="60" class="form-control input-sm"></div>'
            .   '<div><label style="font-size:11px;">Prio</label>'
            .       '<input type="number" name="priority" value="' . $this->h($rec['priority'] ?? '') . '" class="form-control input-sm"></div>'
            .   '<div style="display:flex;gap:4px;">'
            .       '<button type="submit" class="btn btn-sm btn-success">Save</button>'
            .       '<a href="' . $this->h($cancelUrl) . '" class="btn btn-sm btn-default">Cancel</a>'
            .   '</div>'
            . '</form>'
            . '</div>';
    }

    // ── Account-linking safety (SEC-LINK-01 / SEC-SSO-01) ──────────────────────

    /** Shown to the customer when PanelDNS refuses SSO; the reason goes to the log. */
    private const SSO_REFUSED_CLIENT_MESSAGE =
        'PanelDNS refused single sign-on for this account. Please contact support.';

    /**
     * PASS-01 / PASS-02 / PASS-03: the password to create a sub-client with.
     *
     * PanelDNS refuses a sub-client password shorter than 15 characters or longer than
     * 72 bytes (422, PasswordPolicy), and HostBill's default generated service passwords
     * are often shorter, so Create failed for them. A password PanelDNS
     * would refuse is replaced with a random 32-character one; the second element says
     * so, and the caller tells the admin. The client is not locked out: SSO (ssoLogin(),
     * the client-area buttons, the welcome email) never needs the password.
     *
     * @return array{0: string, 1: bool} [password, generated]
     */
    private static function subClientPassword(string $servicePassword): array
    {
        $servicePassword = trim($servicePassword);
        if (mb_strlen($servicePassword, 'UTF-8') >= self::PASSWORD_MIN
            && strlen($servicePassword) <= self::PASSWORD_MAX_BYTES) {
            return [$servicePassword, false];
        }

        // An empty service password is the old "generate one" case: nothing to tell.
        return [self::randomPassword(), $servicePassword !== ''];
    }

    /** 32 hex characters: inside PanelDNS's length rule. */
    private static function randomPassword(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * PASS-03: true when PanelDNS refused a create because of the password and nothing
     * else. With any other field in the errors a new password would not help.
     */
    private static function isPasswordRefusal(array $resp): bool
    {
        $errors = $resp['errors'] ?? null;

        return (int) ($resp['status'] ?? 0) === 422
            && is_array($errors)
            && array_keys($errors) === ['password'];
    }

    /**
     * SEC-LINK-01: true when PanelDNS refused a create because the email already
     * belongs to an existing account:
     *   - 409 reason=owner_email_exists / user_email_exists (Platform API, PanelDNS 3.104.1+)
     *   - 422 with an "already taken" error on the email field (Reseller API: a
     *     sub-client email is unique within the reseller's org)
     * A 422 for a malformed email is NOT a conflict and is reported as a plain failure.
     */
    private static function isEmailConflict(array $resp): bool
    {
        $status = (int) ($resp['status'] ?? 0);
        $reason = (string) ($resp['reason'] ?? '');

        if ($status === 409 && in_array($reason, ['owner_email_exists', 'user_email_exists'], true)) {
            return true;
        }

        if ($status === 422) {
            $emailErrors = $resp['errors']['email'] ?? null;
            foreach (is_array($emailErrors) ? $emailErrors : [] as $msg) {
                if (preg_match('/\b(taken|exists|already)\b/i', (string) $msg)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * SEC-LINK-01: admin-facing explanation of an email conflict on create.
     * The email is client-entered, so it is escaped before it reaches the admin UI.
     */
    private static function emailConflictMessage(string $email): string
    {
        $shown = $email !== '' ? htmlspecialchars($email, ENT_QUOTES, 'UTF-8') : 'this email address';
        return "PanelDNS: a PanelDNS account already uses {$shown}. For security, the module will not attach "
            . 'an existing PanelDNS account to this service automatically. Use a different client email, or '
            . 'link the service manually: confirm the customer owns that account, then enter its ID in the '
            . "service's PanelDNS Sub-client ID field.";
    }

    /**
     * SEC-SSO-01: true when PanelDNS (3.104.1+) refused to mint SSO because the
     * resolved user is a platform super-admin.
     */
    private static function isSsoRefusedPlatformAdmin(array $resp): bool
    {
        return (int) ($resp['status'] ?? 0) === 403
            && ($resp['reason'] ?? null) === 'sso_refused_platform_admin';
    }

    // ── Core helpers ──────────────────────────────────────────────────────────

    /**
     * Return the stored PanelDNS Sub-client ID for this service, or 0 if not set.
     *
     * SEC-LINK-01: this ID is the ONLY thing that ties a service to a PanelDNS
     * account. It is written by Create()/Bulk Sync from the ID PanelDNS returned
     * for a sub-client they just created, or typed in by an admin. Never derive it
     * from an email or any other client-entered field.
     */
    private function subClientId(): int
    {
        $v = $this->details['option1']['value'] ?? '';
        return is_numeric($v) ? (int) $v : 0;
    }

    /**
     * Return the HostBill service ID (used as CSRF session key discriminator).
     */
    private function serviceId(): int
    {
        return (int) ($this->account_details['id'] ?? 0);
    }

    /**
     * CFG-01: resolve the effective zone limit for this service.
     *
     * Per-account details.option3 (Zone Limit Override) takes precedence over the
     * product-level options.option1 (Zone Limit). A value of 0 in either field means
     * "use the other level's value" — if both are 0 the sub-client inherits the
     * reseller org's plan limit (PanelDNS enforces this server-side).
     *
     * Mirrors the $params['configoptions']['Zone Limit'] check in the WHMCS module's
     * createAccount() and changePackage().
     */
    private function resolveZoneLimit(): int
    {
        $override = (int) ($this->details['option3']['value'] ?? 0);
        if ($override > 0) return $override;
        return (int) ($this->options['option1']['value'] ?? 5);
    }

    /**
     * CFG-01: resolve the effective max-records-per-zone for this service.
     *
     * Per-account details.option4 (Max Records Per Zone Override) takes precedence
     * over the product-level options.option2 (Max Records Per Zone).
     *
     * Mirrors $params['configoptions']['Max Records Per Zone'] in the WHMCS module.
     */
    private function resolveMaxRecords(): int
    {
        $override = (int) ($this->details['option4']['value'] ?? 0);
        if ($override > 0) return $override;
        return (int) ($this->options['option2']['value'] ?? 100);
    }

    /**
     * Resolve the nameserver list for this product/service.
     * Prefers per-product NS overrides (option4-7); falls back to the org's
     * nameservers from /api/v1/org/nameservers: `effective` (NS-EFFECTIVE-01,
     * PanelDNS 3.152.0+), else `nameservers` on an older server. Mirrors
     * PanelDnsResellerService::resolveNameservers() in the WHMCS module.
     *
     * @return string[]
     */
    private function resolveNameservers(): array
    {
        $overrides = $this->productNameserverOverrides();
        return !empty($overrides) ? $overrides : $this->orgNameservers();
    }

    /** The product's NS overrides (option4-7), blanks dropped. @return string[] */
    private function productNameserverOverrides(): array
    {
        return array_values(array_filter([
            trim((string) ($this->options['option4']['value'] ?? '')),
            trim((string) ($this->options['option5']['value'] ?? '')),
            trim((string) ($this->options['option6']['value'] ?? '')),
            trim((string) ($this->options['option7']['value'] ?? '')),
        ], fn ($v) => $v !== ''));
    }

    /** GET /api/v1/org/nameservers, reduced to the list to show. @return string[] */
    private function orgNameservers(): array
    {
        if (!$this->api) return [];
        // NS-EFFECTIVE-01: `nameservers` is the configured white-label set, verified or
        // not; `effective` is what the org's new zones get.
        $ns = $this->api->nameservers();
        return $ns['ok'] ? PanelDnsApiHb::nameserversFrom($ns['data']) : [];
    }

    /**
     * CACHE-01: fetch sub-client summary, returning the cached result if younger
     * than 60 seconds. Falls through to a live call on miss.
     * resyncStatus() bypasses this and always calls the API directly.
     *
     * CACHE-KEY-01 (v2.5.2): keyed by server + sub-client. Sub-client ids repeat across
     * PanelDNS servers (and orgs), and the cache is static, so a key of the id alone
     * handed one server's summary to a service on another within the same PHP process.
     */
    private function cachedSubClientSummary(int $id): array
    {
        $now = time();
        $key = $this->api->identityHash() . ':' . $id;
        if (
            isset(self::$summaryCache[$key])
            && ($now - self::$summaryCache[$key]['ts']) < 60
        ) {
            return self::$summaryCache[$key]['resp'];
        }
        $resp = $this->api->subClientSummary($id);
        if ($resp['ok']) {
            self::$summaryCache[$key] = ['ts' => $now, 'resp' => $resp];
        }
        return $resp;
    }

    /**
     * CACHE-02: nameservers with a 5-minute in-process cache.
     *
     * CACHE-KEY-01 (v2.5.2): only the org's list (GET /org/nameservers) is cached, by the
     * server's identityHash(). The product's NS overrides (option4-7) are read fresh and
     * win. Up to 2.5.1 the whole resolved list, overrides included, was cached by server
     * alone, so two products on one server with different overrides showed whichever
     * rendered first.
     *
     * @return string[]
     */
    private function cachedNameservers(): array
    {
        $overrides = $this->productNameserverOverrides();
        if (!empty($overrides)) return $overrides;

        if (!$this->api) return [];
        $key = $this->api->identityHash();
        $now = time();
        if (isset(self::$nsCache[$key]) && ($now - self::$nsCache[$key]['ts']) < 300) {
            return self::$nsCache[$key]['ns'];
        }
        $ns = $this->orgNameservers();
        self::$nsCache[$key] = ['ts' => $now, 'ns' => $ns];
        return $ns;
    }

    /**
     * Verify a zone belongs to the current sub-client before any mutation.
     * SEC-OWN: never trust a zone ID submitted by the client alone.
     */
    private function fetchOwnZone(int $zoneId): ?array
    {
        if ($zoneId <= 0) return null;
        $resp = $this->api->get("/api/v1/zones/{$zoneId}");
        if (!$resp['ok']) return null;
        $z = $resp['data'] ?? null;
        if (!$z) return null;
        if ((int) ($z['sub_client_id'] ?? 0) !== $this->subClientId()) return null;
        return $z;
    }

    /**
     * DNSSEC-01: fetch current DNSSEC state for a zone.
     * Returns null if zone has no provider or provider doesn't support DNSSEC.
     *
     * @return array{enabled: bool, algorithm: string|null, ds_records: string[]}|null
     */
    private function fetchDnssecStatus(int $zoneId): ?array
    {
        $resp = $this->api->get("/api/v1/zones/{$zoneId}/dnssec");
        if (!$resp['ok']) return null;
        $d = $resp['data'] ?? null;
        if (!is_array($d)) return null;
        return [
            'enabled'    => (bool) ($d['enabled'] ?? false),
            'algorithm'  => isset($d['algorithm']) && $d['algorithm'] !== '' ? (string) $d['algorithm'] : null,
            'ds_records' => is_array($d['ds_records']) ? array_values($d['ds_records']) : [],
        ];
    }

    /**
     * Validate and extract a DNS record payload from $_POST.
     * SEC-M02: allowlists record type; validates name/content length and chars.
     *
     * @throws \InvalidArgumentException on invalid input.
     */
    private function recordPayloadFromPost(): array
    {
        static $allowed = [
            'A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SRV', 'CAA',
            'PTR', 'TLSA', 'SSHFP', 'HTTPS', 'NAPTR',
        ];

        $type = strtoupper(trim((string) ($_POST['type'] ?? 'A')));
        if (!in_array($type, $allowed, true)) {
            throw new \InvalidArgumentException('Invalid record type: ' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8'));
        }

        $name    = trim((string) ($_POST['name']    ?? '@'));
        $content = trim((string) ($_POST['content'] ?? ''));

        // FIX-M3/M4: validate name and content lengths; reject control characters.
        if (strlen($name) > 253 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new \InvalidArgumentException('Record name is invalid or too long.');
        }
        if (strlen($content) > 4096 || preg_match('/[\x00\r\n]/', $content)) {
            throw new \InvalidArgumentException('Record content is invalid or too long.');
        }

        return array_filter([
            'name'     => $name,
            'type'     => $type,
            'content'  => $content,
            // FIX-M4: enforce minimum TTL of 60 seconds server-side.
            'ttl'      => max(60, (int) ($_POST['ttl'] ?? 3600)),
            'priority' => isset($_POST['priority']) && $_POST['priority'] !== ''
                ? (int) $_POST['priority']
                : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * Build a URL for a given page, preserving current query-string params
     * (minus the existing pdns= param) and appending the new page.
     */
    private function pageUrl(string $page = ''): string
    {
        $base = strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?');
        $qs   = [];
        parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $qs);
        unset($qs['pdns'], $qs['edit']);
        if ($page !== '') {
            $qs['pdns'] = $page;
        }
        return $base . ($qs ? '?' . http_build_query($qs) : '');
    }

    // ── Rate limiting ─────────────────────────────────────────────────────────

    /**
     * RATE-01: sliding-window rate limit, 60 requests per minute per service.
     *
     * Uses session counters since \WHMCS\Cache\Store is not available in HostBill.
     * The window resets when more than 60 seconds have elapsed since the first hit.
     * Mirrors FIX-M6 (EmbeddedDnsManager::handle()) in the WHMCS reseller module.
     *
     * NOTE: session-based counters are per-PHP-process, not shared across workers.
     * For a shared-cache backend, replace with a HostBill cache API call when one
     * becomes available.
     */
    private function rateLimitExceeded(): bool
    {
        if (session_status() === PHP_SESSION_NONE) { session_start(); }
        $hitKey = 'paneldns_rl_' . $this->serviceId();
        $tsKey  = 'paneldns_rl_ts_' . $this->serviceId();
        $now    = time();

        // Reset the window if more than 60 seconds have passed.
        if (empty($_SESSION[$tsKey]) || ($now - (int) $_SESSION[$tsKey]) >= 60) {
            $_SESSION[$tsKey] = $now;
            $_SESSION[$hitKey] = 1;
            return false;
        }

        $hits = (int) ($_SESSION[$hitKey] ?? 0) + 1;
        $_SESSION[$hitKey] = $hits;
        return $hits > 60;
    }

    // ── CSRF ─────────────────────────────────────────────────────────────────

    /**
     * Generate a per-session CSRF token tied to the customer's session and the
     * specific service ID. Bound to service so a token from one product can't be
     * used to mutate another's DNS.
     */
    private function csrfToken(): string
    {
        if (session_status() === PHP_SESSION_NONE) { session_start(); }
        $key = 'paneldns_csrf_' . $this->serviceId();
        if (empty($_SESSION[$key])) {
            $_SESSION[$key] = bin2hex(random_bytes(24));
        }
        return $_SESSION[$key];
    }

    /**
     * FIX-M5: rotate the CSRF token after each successful mutation to prevent
     * replay attacks. The new token is stored in session for the next render.
     */
    private function rotateCsrf(): void
    {
        if (session_status() === PHP_SESSION_NONE) { session_start(); }
        $_SESSION['paneldns_csrf_' . $this->serviceId()] = bin2hex(random_bytes(24));
    }

    private function requireCsrf(): void
    {
        if (session_status() === PHP_SESSION_NONE) { session_start(); }
        $expected = $_SESSION['paneldns_csrf_' . $this->serviceId()] ?? '';
        $supplied = (string) ($_POST['csrf'] ?? '');
        if ($expected === '' || !hash_equals($expected, $supplied)) {
            http_response_code(403);
            die('CSRF token mismatch. Please return to the previous page and try again.');
        }
    }

    // ── Flash messages ────────────────────────────────────────────────────────

    private function flash(string $type, string $msg): void
    {
        if (session_status() === PHP_SESSION_NONE) { session_start(); }
        // FIX-M1: cap flash message length — prevents excessively long API errors
        // from leaking to the client area.
        $_SESSION['paneldns_flash'] = ['type' => $type, 'msg' => substr((string) $msg, 0, 512)];
    }

    private function popFlash(): ?array
    {
        if (session_status() === PHP_SESSION_NONE) { session_start(); }
        $f = $_SESSION['paneldns_flash'] ?? null;
        unset($_SESSION['paneldns_flash']);
        return $f;
    }

    private function flashHtml(): string
    {
        $f = $this->popFlash();
        if (!$f) return '';
        $cls = ['success' => 'alert-success', 'warning' => 'alert-warning'][$f['type'] ?? ''] ?? 'alert-danger';
        return '<div class="alert ' . $cls . '" style="margin-bottom:12px;">'
            . $this->h((string) ($f['msg'] ?? ''))
            . '</div>';
    }

    /**
     * ERR-LEAK-01: what a client sees when PanelDNS, or the DNS server behind it, failed
     * (no answer, or HTTP 5xx). The detail goes to the error log. Same text as
     * paneldns-reseller-whmcs's EmbeddedDnsManager::MSG_SERVER_ERROR.
     */
    const MSG_SERVER_ERROR = 'The DNS server could not complete this request. Please try again later.';

    /** FIX-M17: cap API error strings before use in flash messages. */
    private function apiError(array $resp, string $fallback = 'Unknown error.'): string
    {
        return self::clientError($resp, $fallback, 'service#' . $this->serviceId());
    }

    /**
     * ERR-LEAK-01 (v2.5.2, as paneldns-reseller-whmcs 1.9.6): the text a CLIENT may see for
     * a failed PanelDNS call.
     *
     * No answer (status 0: a cURL error naming the host, or the SSRF guard) or HTTP 5xx:
     * MSG_SERVER_ERROR, with the detail written to the error log. PanelDNS passes
     * DNS-provider exception text through on those (zone export and import answer 502 with
     * the provider's message), which can name internal hosts, paths and provider
     * responses; up to 2.5.1 it reached the client verbatim. A 4xx (validation, quota, a
     * rate limit, not found) is PanelDNS's own wording and is shown, capped at 256.
     *
     * @internal public for the stub test.
     */
    public static function clientError(array $resp, string $fallback, string $context = 'client'): string
    {
        $status = (int) ($resp['status'] ?? 0);
        $detail = (string) ($resp['error'] ?? '');
        if ($status === 0 || $status >= 500) {
            error_log('[paneldns-hostbill] client-area PanelDNS error (' . $context . ', HTTP ' . $status . '): '
                . substr($detail, 0, 1000));
            return self::MSG_SERVER_ERROR;
        }
        return substr($detail !== '' ? $detail : $fallback, 0, 256);
    }

    // ── Welcome email ─────────────────────────────────────────────────────────

    /**
     * Mint a one-time SSO login URL and send the welcome email via HostBill's
     * built-in mail system (or PHP mail() as a fallback). Best-effort — failures
     * are non-fatal and do not block provisioning.
     *
     * Matches PanelDnsResellerService::sendWelcomeEmail() in the WHMCS module
     * using the same context fields (portal_url, org_slug, nameservers, soa_email).
     *
     * WELCOME-NOLINK-01 (v2.5.2): when the SSO link cannot be minted, the email is still
     * sent, without the link: it gives the portal URL and says to sign in from the client
     * area or use Forgot password, and the SSO failure goes to the error log. Up to 2.5.1
     * a failed mint (a PanelDNS hiccup, a sub-client not yet active) meant no welcome email
     * at all, silently, and the customer was never told their nameservers.
     *
     * @param array|null $sso an sso-token response the caller already minted (resendWelcome),
     *                        or null to mint one here
     * @return bool true when the email carries a login link
     */
    private function sendWelcomeEmail(int $subClientId, ?array $sso = null): bool
    {
        $sso ??= $this->api->mintSubClientSsoToken($subClientId);

        // SEC: validate returned URL scheme — prevents javascript:/data: injection.
        $loginUrl = (string) ($sso['data']['login_url'] ?? '');
        if (!($sso['ok'] ?? false) || !str_starts_with($loginUrl, 'https://')) {
            $loginUrl = '';
            $why = self::isSsoRefusedPlatformAdmin($sso)
                ? 'PanelDNS will not issue SSO for a platform administrator (sso_refused_platform_admin)'
                : 'HTTP ' . (int) ($sso['status'] ?? 0) . ': '
                    . substr((string) ($sso['error'] ?? 'no https login_url in the reply'), 0, 200);
            error_log('[paneldns-hostbill] welcome email for sub-client #' . $subClientId
                . ' sent without a login link: the SSO link could not be minted (' . $why . ').');
        }

        // Pull portal URL + org slug from /api/v1/summary.
        $portalUrl = '';
        $orgSlug   = '';
        $sum       = $this->api->summary();
        if ($sum['ok']) {
            $portalUrl = (string) ($sum['data']['links']['portal'] ?? '');
            $orgSlug   = (string) ($sum['data']['org']['slug']    ?? '');
        }

        // NS-01: prefer per-product NS overrides; fallback to org nameservers.
        $ns       = $this->resolveNameservers();
        $soaEmail = trim((string) ($this->options['option8']['value'] ?? ''));
        $email    = $this->client_data['email'] ?? '';

        $subject = 'Your PanelDNS DNS Hosting Account is Ready';
        $signIn  = $loginUrl !== ''
            ? "Log in now (link valid for 60 seconds):\n{$loginUrl}\n\n"
            // WELCOME-NOLINK-01: no link could be minted; say how to get in instead.
            : 'To sign in, use the PanelDNS button in your client area'
                . ($portalUrl ? ', or open your portal URL below' : '')
                . ". If you do not know your PanelDNS password, use Forgot password on the portal to set one.\n\n";
        $body    = "Hello,\n\n"
            . "Your PanelDNS DNS hosting account has been set up.\n\n"
            . $signIn
            . ($portalUrl ? "Portal URL:\n{$portalUrl}\n\n" : '')
            . ($orgSlug   ? "Organisation slug: {$orgSlug}\n\n" : '')
            . (!empty($ns) ? "Your nameservers:\n" . implode("\n", $ns) . "\n\n" : '')
            . ($soaEmail   ? "SOA Contact Email:\n{$soaEmail}\n\n" : '')
            . "To log in again later, use the PanelDNS button in your client area, or your portal URL "
            . "directly (use Forgot password there if you have no PanelDNS password).\n\nThank you.";

        if (class_exists('Emails')) {
            // HostBill Emails component — preferred.
            try {
                $emails = new Emails();
                $emails->send([
                    'to'      => $email,
                    'subject' => $subject,
                    'body'    => nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')),
                ]);
            } catch (\Throwable $e) {
                // Non-fatal — provisioning succeeded even if the email failed.
            }
        } else {
            // Last-resort fallback — plain PHP mail().
            @mail($email, $subject, $body);
        }

        return $loginUrl !== '';
    }

    // ── HTML helpers ──────────────────────────────────────────────────────────

    /** Shorthand for htmlspecialchars with ENT_QUOTES + UTF-8. */
    private function h(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    /**
     * JS-ESC-01 (v2.5.2): a value as a JavaScript string literal, quotes included.
     *
     * The JSON_HEX_* flags turn < > ' " & into \u escapes, so the literal can close neither
     * a string, an attribute nor a <script>. Inside an HTML attribute, pass the result
     * through h() as well: the browser decodes the attribute before JavaScript sees it.
     * The zone-delete confirm used addslashes(h($name)): HTML escaping inside a JS string
     * (the browser decodes &#039; back to a bare ' before the JS runs), safe only while the
     * zone-name regex keeps quotes out of zone names.
     *
     * @internal public for the stub test.
     */
    public static function jsString(string $v): string
    {
        $json = json_encode($v, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return $json === false ? '""' : $json;
    }

    // ── SSRF guard ────────────────────────────────────────────────────────────

    /**
     * Return true if the resolved hostname is a private or unresolvable IP.
     * Used in connect() as a belt-and-braces SSRF pre-flight check.
     */
    private static function isPrivateOrUnresolvable(string $resolved, string $originalHost): bool
    {
        // gethostbyname() returns the original string unchanged when DNS lookup fails.
        if ($resolved === $originalHost) {
            if (!filter_var($resolved, FILTER_VALIDATE_IP)) {
                return true; // not an IP and did not resolve
            }
        }
        return filter_var(
            $resolved,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false;
    }
}
