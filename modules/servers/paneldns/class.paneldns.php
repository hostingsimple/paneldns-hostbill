<?php

/**
 * paneldns — HostBill provisioning module for selling DNS hosting with PanelDNS.
 *
 * For a reseller with a PanelDNS account. Each HostBill service gets one PanelDNS
 * sub-client, through the Reseller API (/api/v1):
 *
 *   Create        → POST   /sub-clients
 *   Suspend       → PATCH  /sub-clients/{id} {status: suspended}
 *   Unsuspend     → PATCH  /sub-clients/{id} {status: active}
 *   Terminate     → DELETE /sub-clients/{id}, at once or after a grace period
 *   ChangePackage → PATCH  /sub-clients/{id} {zone_limit, max_records}
 *
 * What HostBill documents, and what this file uses of it:
 *   - The class extends HostingModule, connect() is called first, the method names above and
 *     testConnection(), $options, $details, $serverFields, addError() and addInfo():
 *     https://github.com/HostBill-zz/oop_devkit (advancedexample) and
 *     https://web.archive.org/web/20120611043108/http://dev.hostbillapp.com/dev-kit/provisioning-modules/
 *   - $this->db is a PDO connection:
 *     https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/492193/Using+native+PHP+mysql+functions+in+HostBill
 *   - The table hb_accounts holds the services:
 *     https://hooks.hostbillapp.com/accounts/before_accountcreate.html
 *
 *   - The customer's page is a "client function" (widgets/), the staff panel an admin
 *     controller (admin/) and the daily task a cron controller (cron/); sources in those files.
 *   - Events: a method named after the event, in a class that implements Observer:
 *     https://hooks.hostbillapp.com/ (2023) and
 *     https://web.archive.org/web/20120610042743/http://dev.hostbillapp.com/dev-kit/advanced-topics/module-events/
 *   - Modules can call HostBill's API with `new ApiWrapper()`:
 *     https://api2.hostbillapp.com/local.html (2025)
 *
 * Methods marked "NOT CONFIRMED" are entry points HostBill's public documentation does not
 * mention: they work when called, but nothing shows that HostBill calls them.
 *
 * Changes per version: CHANGELOG.md.
 *
 * File: includes/modules/Hosting/paneldns/class.paneldns.php
 *
 * @package paneldns-hostbill
 */

// Require shared helpers. HostBill loads the module class from
// includes/modules/Hosting/paneldns/, so __DIR__ points there.
require_once __DIR__ . '/../../../shared/PanelDnsApi.php';
require_once __DIR__ . '/../../../shared/LicenceCheck.php';

/** Stands in for Observer below when this HostBill has none. */
interface PanelDnsNoEventsHb
{
}

// EVENTS-01: HostBill sends events to a module that implements its interface Observer. Naming
// an interface that does not exist, or one with methods this class lacks, would stop the module
// from loading, so then it loads without events and the staff panel says so.
class_alias(
    interface_exists('Observer') && (new ReflectionClass('Observer'))->getMethods() === [] ? 'Observer' : 'PanelDnsNoEventsHb',
    'PanelDnsEventsHb'
);

class paneldns extends HostingModule implements PanelDnsEventsHb
{
    /** Displayed in HostBill admin when choosing a module. */
    protected $description = 'PanelDNS — Sub-client DNS Hosting (Reseller)';

    /**
     * Module version — bump in lockstep with the repo release tag and
     * PanelDnsApiHb::MODULE_VERSION (tests/module-test.php checks all of them).
     */
    protected $version = '2.8.1';

    /** IMPORT-API-01: PanelDNS's limit for POST /zones/{id}/import (`zone_file` max:51200). */
    const IMPORT_MAX_CHARS = 51200;

    /**
     * PASS-03: PanelDNS's rule for new passwords (App\Support\PasswordPolicy): at least 15
     * characters, at most 72 bytes of UTF-8. It also refuses a password found in a known data
     * leak, which only PanelDNS can tell; see isPasswordRefusal().
     */
    const PASSWORD_MIN = 15;
    const PASSWORD_MAX_BYTES = 72;

    /** PanelDNS's limits for a sub-client: name, zone_limit, max_records. */
    const NAME_MAX    = 128;
    const ZONES_MAX   = 10000;
    const RECORDS_MAX = 100000;

    /**
     * Server fields shown in Settings → Apps.
     *
     * CONNECT-01: 'hash' is a field of the sample kit, but the guide does not list it among
     * the values connect() receives, while it does list 'password'. So the token can also be
     * put in 'password', in case a HostBill version does not pass 'hash' on.
     */
    protected $serverFields = [
        'hostname'    => true,
        'ip'          => false,
        'maxaccounts' => false,
        'status_url'  => false,
        'username'    => false,
        'password'    => true,
        'hash'        => true,
        'ssl'         => false,
        'nameservers' => false,
    ];

    protected $serverFieldsDescription = [
        'hostname' => 'PanelDNS address (e.g. https://my.paneldns.io)',
        'hash'     => 'PanelDNS API token (PanelDNS dashboard, API Tokens)',
        'password' => 'Leave empty. Put the API token here only if Test Connection says no token is set',
    ];

    /**
     * Product settings, the same for every service of a product. HostBill stores them by
     * position: add new ones at the end, never in between.
     */
    protected $options = [
        'option1'  => ['name' => 'Zone Limit',                        'value' => '5',   'type' => 'input', 'default' => '5'],
        'option2'  => ['name' => 'Max Records Per Zone',              'value' => '100', 'type' => 'input', 'default' => '100'],
        'option3'  => ['name' => 'Send Welcome Email',                'value' => '1',   'type' => 'check', 'default' => '1'],
        'option4'  => ['name' => 'NS1 Hostname',                      'value' => '',    'type' => 'input', 'default' => ''],
        'option5'  => ['name' => 'NS2 Hostname',                      'value' => '',    'type' => 'input', 'default' => ''],
        'option6'  => ['name' => 'NS3 Hostname',                      'value' => '',    'type' => 'input', 'default' => ''],
        'option7'  => ['name' => 'NS4 Hostname',                      'value' => '',    'type' => 'input', 'default' => ''],
        'option8'  => ['name' => 'SOA Email (only for the welcome email)', 'value' => '', 'type' => 'input', 'default' => ''],
        'option9'  => ['name' => 'Auto-Create Zone on Domain Order',  'value' => '1',   'type' => 'check', 'default' => '1'],
        'option10' => ['name' => 'Auto-Delete Zone on Domain Expiry', 'value' => '0',   'type' => 'check', 'default' => '0'],
        'option11' => ['name' => 'Termination Grace Period (Days)',   'value' => '0',   'type' => 'input', 'default' => '0'],
        // New in 2.6.0.
        'option12' => ['name' => 'DNS Server ID (empty = the default in PanelDNS)', 'value' => '', 'type' => 'input', 'default' => ''],
        'option13' => ['name' => 'Service Name Shown to Customers',   'value' => 'DNS Hosting', 'type' => 'input', 'default' => 'DNS Hosting'],
        'option14' => ['name' => 'Allow Domains Not in the Client\'s Account', 'value' => '0', 'type' => 'check', 'default' => '0'],
        'option15' => ['name' => 'Records for New Domains (name type value, separated by |)', 'value' => '', 'type' => 'input', 'default' => ''],
        'option16' => ['name' => 'Welcome Email Subject (empty = standard)', 'value' => '', 'type' => 'input', 'default' => ''],
        'option17' => ['name' => 'Welcome Email Text (empty = standard; | starts a new line)', 'value' => '', 'type' => 'input', 'default' => ''],
    ];

    /**
     * FIELDS-01 (2.6.0): the fields of one service. 1 to 3 are username, password and domain
     * in both of HostBill's sample modules, so ours start at 4. Up to 2.5.3 they were:
     * 1 Sub-client ID, 2 deletion date, 3 zone limit override, 4 record limit override.
     * Field 4 kept its meaning; see hasOldFields() and moveOldFields().
     */
    protected $details = [
        'option1' => ['name' => 'username', 'value' => false, 'type' => 'input',  'default' => false],
        'option2' => ['name' => 'password', 'value' => false, 'type' => 'input',  'default' => false],
        'option3' => ['name' => 'domain',   'value' => false, 'type' => 'hidden', 'default' => false],
        'option4' => ['name' => 'Max Records Per Zone Override (0 = none)', 'value' => '0', 'type' => 'input', 'default' => '0'],
        'option5' => ['name' => 'PanelDNS Sub-client ID', 'value' => '', 'type' => 'input', 'default' => ''],
        'option6' => ['name' => 'Deletion Date (set by the module)', 'value' => '', 'type' => 'input', 'default' => ''],
        'option7' => ['name' => 'Zone Limit Override (0 = none)', 'value' => '0', 'type' => 'input', 'default' => '0'],
    ];

    const FIELD_MAX_RECORDS = 'option4';
    const FIELD_SUB_CLIENT  = 'option5';
    const FIELD_DELETE_ON   = 'option6';
    const FIELD_ZONE_LIMIT  = 'option7';

    /** Admin buttons, label => method. NOT CONFIRMED: `$buttons` is in no public HostBill document; see STAFF_ACTIONS. */
    protected $buttons = [
        'Resend Welcome Email' => 'resendWelcome',
        'Resync Status'        => 'resyncStatus',
        'Bulk Sync'            => 'bulkSync',
        'Process Grace Expiry' => 'processGraceExpiry',
        'Move Old Fields'      => 'moveOldFields',
    ];

    // ── Internal state ────────────────────────────────────────────────────────

    /** @var PanelDnsApiHb|null */ private $api = null;

    /** Why there is no connection, for staff. */
    private ?string $connectProblem = null;

    /** Everything told to staff, for the staff page. @var list<array{ok:bool, text:string}> */
    private array $told = [];

    /** The customer's request, given to customerPage(). */
    private array $get = [];
    private array $post = [];
    private string $uri = '/';

    /** FORM-KEEP-01: what was typed in a form that was refused, by form name. */
    private array $typed = [];

    /** @var array<string, array{field:string, text:string}> FORM-ERROR-01: why a record form was refused */
    private array $refused = [];
    private bool $refusedShown = false;

    /**
     * CACHE-01: 60-second in-process summary cache keyed by server identity + sub-client ID.
     *
     * @var array<string, array{ts: int, resp: array}>
     */
    private static array $summaryCache = [];

    /**
     * CACHE-02: 5-minute in-process cache of the org's nameservers, keyed by identity
     * hash. Product NS overrides are not cached (CACHE-KEY-01).
     *
     * @var array<string, array{ts: int, ns: string[]}>
     */
    private static array $nsCache = [];

    // ── Connection ────────────────────────────────────────────────────────────

    /**
     * Called by HostBill before every other method, with the App's settings.
     *
     * CONNECT-01: no type on the parameter, as in HostBill's sample: a type its own class
     * does not have would stop the module from loading. The address arrives as `host` in the
     * guide and as `hostname` in the sample kit, so both are read. The guide and the sample
     * also differ on the name of the SSL setting; it is not used, because the connection is
     * always HTTPS and the certificate is always checked (TLS-01).
     *
     * @param array $connect
     */
    public function connect($connect)
    {
        $this->api = null;
        $value     = static fn (string $key): string =>
            is_array($connect) && is_scalar($connect[$key] ?? null) ? trim((string) $connect[$key]) : '';

        $address = $value('hostname') !== '' ? $value('hostname') : $value('host');
        $token   = $value('hash');
        if ($token === '' && preg_match('/^\d+\|\S+$/D', $value('password')) === 1) {
            $token = $value('password');
        }

        if ($address === '') {
            $this->connectProblem = 'No server address is set.';
            return;
        }
        if ($token === '') {
            $this->connectProblem = 'No API token is set.';
            return;
        }
        if (preg_match('/^[\x21-\x7E]+$/D', $token) !== 1) {
            $this->connectProblem = 'The API token has spaces or other characters a token cannot have.';
            return;
        }

        $api = $this->makeApi(str_contains($address, '://') ? $address : 'https://' . $address, $token);
        $this->connectProblem = $api->addressProblem();
        if ($this->connectProblem === null) {
            $this->api = $api;
        }
    }

    protected function makeApi(string $baseUrl, string $token): PanelDnsApiHb
    {
        return new PanelDnsApiHb($baseUrl, $token, PanelDnsApiHb::MODE_RESELLER);
    }

    /** Called when staff press "Test Connection" on the App. */
    public function testConnection(): bool
    {
        $report = $this->setupReport();
        foreach ($report['problems'] as $problem) {
            $this->tell(false, 'PanelDNS: ' . $problem);
        }
        foreach (array_merge($report['notes'], $this->missingInHostBill()) as $note) {
            $this->tell(true, 'PanelDNS: ' . $note);
        }
        if ($report['problems'] !== []) {
            return false;
        }
        $this->tell(true, 'PanelDNS: connection OK.');
        return true;
    }

    /** SETUP-CHECK-01: scopes without which no customer can be set up. */
    const SCOPES_NEEDED = ['sub_clients:read', 'sub_clients:write'];

    /** SETUP-CHECK-01: scope => what does not work without it. */
    const SCOPES_USED = [
        'zones:read'    => 'customers cannot see their domains',
        'zones:write'   => 'customers cannot add, delete or import a domain',
        'records:read'  => 'customers cannot see their records',
        'records:write' => 'customers cannot change their records',
    ];

    /** SETUP-CHECK-01: warn this many days before the token expires. */
    const TOKEN_WARN_DAYS = 14;

    /**
     * SETUP-CHECK-01: what is wrong with the connection (problems: it will not work) and what
     * staff should know (notes). GET /api/v1/token says what the token may do; an older
     * PanelDNS answers 404 and only the connection itself is checked.
     *
     * @return array{problems: string[], notes: string[]}
     */
    public function setupReport(): array
    {
        if (!$this->api) {
            return ['problems' => [$this->connectProblem ?? 'The server connection is not set up.'], 'notes' => []];
        }

        $resp = $this->api->tokenInfo();
        if ((int) $resp['status'] === 404) {
            $resp = $this->api->summary();
            return $resp['ok']
                ? ['problems' => [], 'notes' => ['this PanelDNS version cannot say what the API token may do, so its scopes and expiry date were not checked.']]
                : ['problems' => [self::connectionReason($resp)], 'notes' => []];
        }
        if (!$resp['ok'] || !is_array($resp['data'])) {
            return ['problems' => [self::connectionReason($resp)], 'notes' => []];
        }

        $token    = $resp['data'];
        $problems = [];
        $notes    = [];
        if (!empty($token['restricted'])) {
            $problems[] = 'This API token is limited to selected domains, so it cannot set up customers. Create a token without that limit.';
        } elseif (is_array($token['scopes'] ?? null)) {
            $has     = array_map('strval', array_filter($token['scopes'], 'is_scalar'));
            $missing = static fn (array $want): array => in_array('*', $has, true) ? [] : array_values(array_diff($want, $has));
            if ($missing(self::SCOPES_NEEDED) !== []) {
                $problems[] = 'The API token is missing scopes the module cannot work without: '
                    . implode(', ', $missing(self::SCOPES_NEEDED)) . '.';
            }
            foreach ($missing(array_keys(self::SCOPES_USED)) as $scope) {
                $notes[] = "the API token is missing the scope {$scope}: " . self::SCOPES_USED[$scope] . '.';
            }
        }

        if (is_numeric($token['days_left'] ?? null)) {
            $days = (int) $token['days_left'];
            if ($days <= self::TOKEN_WARN_DAYS) {
                $notes[] = 'the API token expires ' . ($days < 1 ? 'today' : "in {$days} day" . ($days === 1 ? '' : 's'))
                    . '. Everything stops then. Create a new token and enter it here.';
            } else {
                $notes[] = "the API token has {$days} days left.";
            }
        }

        if (array_key_exists('default_dns_server', $token) && $token['default_dns_server'] === null) {
            $notes[] = 'PanelDNS has no default DNS server, so new domains will not work. Choose one in PanelDNS,'
                . ' or enter a "DNS Server ID" on each product.';
        }
        return ['problems' => $problems, 'notes' => $notes];
    }

    /** TESTCONN-01: why the connection does not work, one reason per cause. */
    private static function connectionReason(array $resp): string
    {
        $status = (int) ($resp['status'] ?? 0);
        return match (true) {
            $status === 0   => 'No answer from the server. Check the address, and that this HostBill server can reach it.',
            $status === 401 => 'The API token was refused. It may have expired (most tokens last 90 days) or been deleted. Create a new one in PanelDNS.',
            $status === 403 => 'PanelDNS refused this request: ' . self::plain((string) $resp['error'])
                . ' If the token only works from certain IP addresses, add this server\'s address to it.',
            $status === 429 => 'PanelDNS is busy. ' . self::plain((string) $resp['error']),
            $status >= 500  => "PanelDNS has a problem right now (HTTP {$status}). Try again later.",
            default         => "The server answered, but not like PanelDNS (HTTP {$status}). Check the address.",
        };
    }

    // ── HostBill lifecycle ────────────────────────────────────────────────────

    /** Set up a PanelDNS account for this service, or wake up the one it has. */
    public function Create(): bool
    {
        return $this->run('Create', fn (): bool => $this->doCreate());
    }

    private function doCreate(): bool
    {
        // LICENCE-HB-01: gates setting up accounts ONLY: suspend, unsuspend, cancel and every
        // read path stay open, so a lapsed subscription never strands existing customers.
        // The slug must be REQUIRED_MODULE_RESELLER ('whmcs-reseller'): the server never sends
        // a bare 'reseller', which would lock every install.
        if ($err = PanelDnsLicenceCheckHb::gateOrError($this->api, PanelDnsLicenceCheckHb::REQUIRED_MODULE_RESELLER)) {
            $this->tell(false, self::plain($err));
            return false;
        }

        $limits   = $this->limits();
        $existing = $this->subClientId();
        if ($existing > 0) {
            $resp = $this->api->patchSubClient($existing, ['status' => 'active'] + $limits);
            if ($resp['ok']) {
                $this->setDetail(self::FIELD_DELETE_ON, '');
                $this->tell(true, "PanelDNS: sub-client #{$existing} is active again, with this service's current limits.");
                return true;
            }
            if ((int) $resp['status'] !== 404) {
                return $this->staffError('could not reactivate sub-client #' . $existing, $resp);
            }
            // RETURN-01: the old account is gone. Set up a new one; the old number is only
            // replaced once that worked.
            $this->tell(true, "PanelDNS: sub-client #{$existing} no longer exists, so a new one is being set up.");
        }

        [$newId, $generated, $resp] = $this->createSubClient(
            $this->client_data,
            $limits,
            'active',
            (string) ($this->account_details['password'] ?? '')
        );
        if ($newId <= 0) {
            // SEC-LINK-01: the email already belongs to a PanelDNS account. Stop and tell the
            // staff. Never look that account up and never store its ID: HostBill does not
            // verify client emails, so whoever typed it may not own that account.
            if (self::isEmailConflict($resp)) {
                $this->tell(false, self::emailConflictMessage(trim((string) ($this->client_data['email'] ?? ''))));
                return false;
            }
            return $resp['ok']
                ? $this->staffFail('the sub-client was created, but PanelDNS returned no ID.')
                : $this->staffError('could not create the sub-client', $resp);
        }

        // The guide says fields changed in Create are saved with the service.
        $this->setDetail(self::FIELD_SUB_CLIENT, (string) $newId);
        $this->setDetail(self::FIELD_DELETE_ON, '');

        // PASS-02: the HostBill password was not usable, so nobody knows this one.
        if ($generated) {
            $this->tell(true, 'PanelDNS: the service password does not meet PanelDNS\'s password rule (at least '
                . self::PASSWORD_MIN . ' characters, at most ' . self::PASSWORD_MAX_BYTES . ' bytes, and not '
                . 'found in a known data leak), so the sub-client got a random password instead. The password '
                . 'HostBill shows will not work there; the customer can use Forgot password.');
        }

        $ns = $this->resolveNameservers();
        if ($ns !== []) {
            $this->tell(true, 'PanelDNS nameservers: ' . implode(', ', $ns));
        }

        // None of the rest may undo the account that was just created.
        if ($this->optionOn('option9') && $this->serviceDomain() !== '') {
            $this->tell(true, 'PanelDNS: ' . $this->addServiceDomain($this->serviceDomain()));
        }
        if ($this->optionOn('option3')) {
            $problem = $this->sendWelcomeEmail();
            if ($problem !== null) {
                $this->tell(true, 'PanelDNS: the welcome email was NOT sent: ' . $problem);
            }
        }

        $this->tell(true, "PanelDNS: sub-client #{$newId} created.");
        return true;
    }

    /**
     * Create a sub-client. Never retries with another email.
     *
     * @param array{zone_limit:int, max_records:int} $limits
     * @return array{0:int, 1:bool, 2:array} [new ID or 0, the usable password was replaced, response]
     */
    private function createSubClient(array $client, array $limits, string $status, string $servicePassword): array
    {
        $email = trim((string) ($client['email'] ?? ''));
        $name  = self::clientName($client);

        // PASS-01 / PASS-02: see subClientPassword().
        [$password, $generated] = self::subClientPassword($servicePassword);

        $payload = [
            'name'               => $name !== '' ? $name : mb_substr($email, 0, self::NAME_MAX, 'UTF-8'),
            'email'              => $email,
            'password'           => $password,
            'status'             => $status,
            'terms_acknowledged' => true,
        ] + $limits;

        // GDPR-LEGAL-01: which version of the terms the customer accepted.
        $legal = $this->api->getResellerLegalVersion();
        if ($legal['ok'] && (string) ($legal['data']['version'] ?? '') !== '') {
            $payload['terms_version'] = (string) $legal['data']['version'];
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

        return [$resp['ok'] ? (int) ($resp['data']['id'] ?? 0) : 0, $generated, $resp];
    }

    /** Suspend the PanelDNS account (for example an overdue invoice). */
    public function Suspend(): bool
    {
        return $this->run('Suspend', function (): bool {
            $id = $this->subClientId();
            if ($id <= 0) {
                return $this->staffFail('this service has no Sub-client ID, so there is nothing to suspend. Was it ever created?');
            }
            $resp = $this->api->patchSubClient($id, ['status' => 'suspended']);
            if (!$resp['ok']) {
                return $this->staffError("could not suspend sub-client #{$id}", $resp);
            }
            $this->tell(true, "PanelDNS: sub-client #{$id} suspended.");
            return true;
        });
    }

    /** Unsuspend the PanelDNS account (for example a paid invoice). */
    public function Unsuspend(): bool
    {
        return $this->run('Unsuspend', function (): bool {
            $id = $this->subClientId();
            if ($id <= 0) {
                return $this->staffFail('this service has no Sub-client ID, so there is nothing to unsuspend. Run Create first.');
            }
            $resp = $this->api->patchSubClient($id, ['status' => 'active']);
            if (!$resp['ok']) {
                return $this->staffError("could not unsuspend sub-client #{$id}", $resp);
            }
            // GRACE-01: a live service has no deletion date.
            $this->setDetail(self::FIELD_DELETE_ON, '');
            $this->tell(true, "PanelDNS: sub-client #{$id} unsuspended.");
            return true;
        });
    }

    /**
     * Terminate the PanelDNS account.
     *
     * GRACE-01: with a grace period the account is suspended now and its deletion date is
     * kept in the service's fields for processGraceExpiry().
     *
     * DELETE-SAFE-01 (2.6.0): deleting an account deletes its domains, so it happens only
     * when HostBill's own table shows that no other live service uses the same account. When
     * that cannot be read, the account is suspended and staff are told to delete it.
     */
    public function Terminate(): bool
    {
        return $this->run('Terminate', function (): bool {
            $id = $this->subClientId();
            if ($id <= 0) {
                $this->tell(true, 'PanelDNS: this service has no Sub-client ID, so nothing was deleted. If it was set up with'
                    . ' module 2.5.3 or older, check its fields: see "Upgrading" for 2.6.0 in CHANGELOG.md.');
                return true;
            }

            $others = $this->liveServicesUsing($id, $this->serviceId());
            if ($others !== null && $others !== []) {
                $this->setDetail(self::FIELD_DELETE_ON, '');
                $this->tell(true, "PanelDNS: sub-client #{$id} was kept as it is, because service #" . implode(', #', $others) . ' uses it too.');
                return true;
            }

            $graceDays = min(365, max(0, (int) $this->option('option11')));
            if ($graceDays > 0 || $others === null) {
                $resp = $this->api->patchSubClient($id, ['status' => 'suspended']);
                if ((int) $resp['status'] === 404) {
                    return $this->alreadyGone($id);
                }
                if (!$resp['ok']) {
                    return $this->staffError("could not suspend sub-client #{$id}", $resp);
                }
                $date = $graceDays > 0 ? date('Y-m-d', strtotime("+{$graceDays} days")) : '';
                $this->setDetail(self::FIELD_DELETE_ON, $date);
                $this->tell(true, $graceDays > 0
                    ? "PanelDNS: sub-client #{$id} suspended. It can be deleted from {$date}: by HostBill's daily task, with Process Grace Expiry, or in PanelDNS."
                    : "PanelDNS: sub-client #{$id} was suspended, NOT deleted: the module could not check whether another service"
                        . ' uses it. If none does, delete it in PanelDNS.');
                return true;
            }

            $resp = $this->api->deleteSubClient($id);
            if ((int) $resp['status'] === 404) {
                return $this->alreadyGone($id);
            }
            if (!$resp['ok']) {
                return $this->staffError("could not delete sub-client #{$id}", $resp);
            }
            $this->forgetAccount();
            $this->tell(true, "PanelDNS: sub-client #{$id} deleted." . ($resp['warning'] !== null ? ' ' . self::plain($resp['warning']) : ''));
            return true;
        });
    }

    /** RETURN-01: PanelDNS says the account does not exist. */
    private function alreadyGone(int $id): bool
    {
        if ($this->tokenIsRestricted()) {
            return $this->staffFail("PanelDNS did not find sub-client #{$id}, but this API token only sees selected domains, so that proves nothing. Nothing was deleted.");
        }
        $this->forgetAccount();
        $this->tell(true, "PanelDNS: sub-client #{$id} does not exist any more, so there was nothing to delete. If you have"
            . ' switched to another PanelDNS account since, delete it in the old one.');
        return true;
    }

    /** A token limited to selected domains gets "not found" for every sub-client. */
    private function tokenIsRestricted(): bool
    {
        $token = $this->api->tokenInfo();
        // 404: an older PanelDNS, which cannot say. Any other failure: assume the worst.
        return $token['ok'] ? !empty($token['data']['restricted']) : (int) $token['status'] !== 404;
    }

    private function forgetAccount(): void
    {
        $this->setDetail(self::FIELD_SUB_CLIENT, '');
        $this->setDetail(self::FIELD_DELETE_ON, '');
    }

    /** Apply the limits of the service's current product, order and overrides. */
    public function ChangePackage(): bool
    {
        return $this->run('ChangePackage', function (): bool {
            $id = $this->subClientId();
            if ($id <= 0) {
                return $this->staffFail('this service has no Sub-client ID, so its limits cannot be changed. Run Create first.');
            }
            $limits = $this->limits();
            $resp   = $this->api->patchSubClient($id, $limits);
            if (!$resp['ok']) {
                return $this->staffError("could not change the limits of sub-client #{$id}", $resp);
            }
            $this->tell(true, "PanelDNS: sub-client #{$id} updated (domains: {$limits['zone_limit']}, records per domain: {$limits['max_records']}; 0 = no own limit).");
            return true;
        });
    }

    /** Run a staff action: connection and fields first, and no exception text on screen. */
    private function run(string $what, callable $action): bool
    {
        try {
            if (!$this->api) {
                return $this->staffFail($this->connectProblem ?? 'the server connection is not set up. Check the App.');
            }
            if ($this->hasOldFields()) {
                return $this->staffFail(self::MSG_OLD_FIELDS);
            }
            return $action();
        } catch (\Throwable $e) {
            // ERR-01: never show exception text, and log only where it happened.
            $this->staffLog("{$what} for service #" . $this->serviceId() . ' stopped: ' . get_class($e) . ' at line ' . $e->getLine());
            return $this->staffFail("something unexpected went wrong during {$what}. The server's PHP error log says where.");
        }
    }

    /** Show a message to staff the way HostBill documents, and keep it for the staff page. */
    private function tell(bool $ok, string $message): void
    {
        $this->told[] = ['ok' => $ok, 'text' => $message];
        $ok ? $this->addInfo($message) : $this->addError($message);
    }

    private function staffFail(string $message): bool
    {
        $this->tell(false, 'PanelDNS: ' . $message);
        return false;
    }

    /** ERR-TEXT-01: a failed call with PanelDNS's own reason, for staff. Always false. */
    private function staffError(string $what, array $resp): bool
    {
        $status = (int) ($resp['status'] ?? 0);
        $why    = $status === 404
            ? 'PanelDNS does not know it with this API token. If it was deleted, run Create to set up a new one.'
            : self::plain((string) ($resp['error'] ?? 'no reason given'));
        return $this->staffFail("{$what}: {$why}" . ($status > 0 ? " (HTTP {$status})" : ''));
    }

    /** API text for HostBill's message boxes. */
    private static function plain(string $text): string
    {
        return htmlspecialchars(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_NOQUOTES, 'UTF-8');
    }

    private function staffLog(string $message): void
    {
        error_log('[paneldns-hostbill] ' . mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message), 0, 1000, 'UTF-8'));
    }

    // ── Moving from 2.5.3 and older ───────────────────────────────────────────

    const MSG_OLD_FIELDS = 'this service still has its fields in the order of module 2.5.3 or older, so nothing was done.'
        . ' Move them first: see "Upgrading" for 2.6.0 in CHANGELOG.md.';

    /**
     * FIELDS-01: do these fields look like 2.5.3's: a number in field 1 (now the username),
     * nothing or a date in field 2 (now the password), a number in field 3 (now the domain)?
     * They are never read as an account number: a username can be a number too.
     */
    private static function looksOld(array $fields): bool
    {
        return trim((string) ($fields[self::FIELD_SUB_CLIENT] ?? '')) === ''
            && preg_match('/^[1-9]\d*$/D', trim((string) ($fields['option1'] ?? ''))) === 1
            && preg_match('/^(\d{4}-\d{2}-\d{2})?$/D', trim((string) ($fields['option2'] ?? ''))) === 1
            && preg_match('/^\d+$/D', trim((string) ($fields['option3'] ?? ''))) === 1;
    }

    private function hasOldFields(): bool
    {
        return self::looksOld(array_map(static fn ($d) => is_array($d) ? ($d['value'] ?? '') : '', $this->details));
    }

    /**
     * Staff action: move this service's fields to their new places. Whether HostBill saves
     * fields changed outside Create is NOT CONFIRMED, so the message says what to check.
     */
    public function moveOldFields(): bool
    {
        if (!$this->hasOldFields()) {
            $this->tell(true, 'PanelDNS: this service has no fields to move.');
            return true;
        }
        $id   = $this->detail('option1');
        $date = $this->detail('option2');
        $zones = $this->detail('option3');
        $this->setDetail(self::FIELD_SUB_CLIENT, $id);
        $this->setDetail(self::FIELD_DELETE_ON, $date);
        $this->setDetail(self::FIELD_ZONE_LIMIT, $zones);
        foreach (['option1', 'option2', 'option3'] as $field) {
            $this->setDetail($field, '');
        }
        $this->tell(true, "PanelDNS: the fields were moved. Reload this service and check them: PanelDNS Sub-client ID {$id}, "
            . "Zone Limit Override {$zones}" . ($date !== '' ? ", Deletion Date {$date}" : '') . '. If they were not saved, enter them by hand.');
        return true;
    }

    // ── Staff actions ─────────────────────────────────────────────────────────

    /** Send the welcome email again. */
    public function resendWelcome(): bool
    {
        return $this->run('Resend Welcome Email', function (): bool {
            if ($this->subClientId() <= 0) {
                return $this->staffFail('this service has no Sub-client ID yet, so the welcome email was not sent.');
            }
            $problem = $this->sendWelcomeEmail();
            if ($problem !== null) {
                return $this->staffFail('the welcome email was not sent: ' . $problem);
            }
            $this->tell(true, 'PanelDNS: the welcome email was handed to the mail server for '
                . self::plain((string) ($this->client_data['email'] ?? '')) . '.');
            return true;
        });
    }

    /** Read the account's status and counts from PanelDNS now, without the cache. */
    public function resyncStatus(): bool
    {
        return $this->run('Resync Status', function (): bool {
            $id = $this->subClientId();
            if ($id <= 0) {
                return $this->staffFail('this service has no Sub-client ID, so there is nothing to read.');
            }
            $resp = $this->api->subClientSummary($id);
            if (!$resp['ok']) {
                return $this->staffError("could not read sub-client #{$id}", $resp);
            }
            $this->tell(true, "PanelDNS: sub-client #{$id} is " . self::plain((string) ($resp['data']['sub_client']['status'] ?? 'unknown'))
                . ', with ' . (int) ($resp['data']['usage']['zones'] ?? 0) . ' domains and '
                . (int) ($resp['data']['usage']['records'] ?? 0) . ' records.');
            return true;
        });
    }

    // ── HostBill's services ───────────────────────────────────────────────────

    /** @return object|null HostBill's PDO connection (see the top of this file). */
    protected function db(): ?object
    {
        $db = @$this->db;
        return is_object($db) ? $db : null;
    }

    /**
     * DB-01: services from hb_accounts, or null when they cannot be read.
     *
     * Only the table name, its `id` and `$this->db` are documented. The other names are those
     * of the same details in HostBill's Admin API (https://api2.hostbillapp.com/
     * getAccountDetails). A name that turns out to be different is missing here, and every
     * caller treats a missing value as "not confirmed".
     *
     * @return array<int, array{id:int, client_id:int, server_id:int, status:string, domain:string, terminated:string, fields:?array, raw:string}>|null
     */
    private function serviceRows(int $onlyId = 0, int $clientId = 0): ?array
    {
        $db = $this->db();
        if ($db === null) {
            return null;
        }
        try {
            $rows = [];
            $last = 0;
            do {
                $query = $db->prepare($onlyId > 0
                    ? 'SELECT * FROM hb_accounts WHERE id = ?'
                    : 'SELECT * FROM hb_accounts WHERE id > ?' . ($clientId > 0 ? ' AND client_id = ?' : '') . ' ORDER BY id LIMIT 500');
                if (!$query || !$query->execute($onlyId > 0 ? [$onlyId] : ($clientId > 0 ? [$last, $clientId] : [$last]))) {
                    return null;
                }
                $page = $query->fetchAll(\PDO::FETCH_ASSOC);
                foreach ($page as $row) {
                    $id = (int) ($row['id'] ?? 0);
                    if ($id <= $last) {
                        return null;
                    }
                    $text      = static fn (string $key): string => is_scalar($row[$key] ?? null) ? trim((string) $row[$key]) : '';
                    $rows[$id] = [
                        'id'         => $id,
                        'client_id'  => (int) $text('client_id'),
                        'server_id'  => (int) $text('server_id'),
                        'status'     => $text('status'),
                        'domain'     => $text('domain'),
                        'terminated' => substr($text('date_terminated'), 0, 10),
                        'fields'     => array_key_exists('extra_details', $row) ? self::readFields($row['extra_details']) : null,
                        'raw'        => $text('extra_details'),
                    ];
                    $last = $id;
                }
            } while ($onlyId === 0 && count($page) === 500);
            return $rows;
        } catch (\Throwable $e) {
            $this->staffLog('hb_accounts could not be read: ' . get_class($e));
            return null;
        }
    }

    /**
     * DB-01: a service's saved fields, field => text, or null when they cannot be understood.
     * How HostBill stores them is not documented, so an array, JSON and PHP's own format are
     * read, with plain values or {"value": …}. Never creates objects.
     *
     * @internal public for unit testing.
     */
    public static function readFields($saved): ?array
    {
        if ($saved === null || $saved === '') {
            return [];
        }
        if (is_string($saved)) {
            $text  = $saved;
            $saved = json_decode($text, true);
            if (!is_array($saved)) {
                $saved = @unserialize($text, ['allowed_classes' => false]);
            }
        }
        if (!is_array($saved)) {
            return null;
        }
        $fields = [];
        foreach ($saved as $key => $value) {
            $value        = is_array($value) ? ($value['value'] ?? '') : $value;
            $fields[$key] = is_scalar($value) ? trim((string) $value) : '';
        }
        return $fields;
    }

    /**
     * DELETE-SAFE-01: the other services that use this account and are not terminated, or
     * null when that cannot be established. $serviceId's own row must show the same account:
     * that proves the fields were read correctly. The same number on another server can be
     * another account or the same one, so it proves nothing either.
     *
     * @return int[]|null
     */
    private function liveServicesUsing(int $subClientId, int $serviceId): ?array
    {
        $rows = $this->serviceRows();
        if ((int) ($rows[$serviceId]['fields'][self::FIELD_SUB_CLIENT] ?? 0) !== $subClientId) {
            return null;
        }
        $live      = [];
        $elsewhere = false;
        foreach ($rows as $id => $row) {
            if ($id === $serviceId || $row['status'] === 'Terminated') {
                continue;
            }
            $fields = $row['fields'];
            if ($fields === null) {
                if ($row['server_id'] === $rows[$serviceId]['server_id'] || str_contains($row['raw'], (string) $subClientId)) {
                    return null;
                }
                continue;
            }
            $field = self::looksOld($fields) ? 'option1' : self::FIELD_SUB_CLIENT;
            if ((int) ($fields[$field] ?? 0) === $subClientId) {
                if ($row['server_id'] !== $rows[$serviceId]['server_id']) {
                    $elsewhere = true;
                } else {
                    $live[] = $id;
                }
            }
        }
        return $live === [] && $elsewhere ? null : $live;
    }

    /**
     * Save fields of ANOTHER service than the one HostBill loaded. True only when saved.
     *
     * NOT CONNECTED: HostBill documents editAccountDetails
     * (https://api2.hostbillapp.com/accounts/editAccountDetails.html, 2025), but its fields do
     * not include a module's own ones, so this saves nothing and says so.
     */
    protected function saveServiceFields(int $serviceId, array $changes): bool
    {
        return false;
    }

    /**
     * The product settings, order choices and client of ANOTHER service, or null.
     *
     * NOT CONNECTED on purpose: forService() could give them, but Bulk Sync must not set up an
     * account whose ID it cannot save; see saveServiceFields().
     *
     * @return array{options: array, account_config: mixed, client: array}|null
     */
    protected function serviceContext(array $row): ?array
    {
        return null;
    }

    // ── HostBill's own API, servers and services ──────────────────────────────

    /** API-INT-01: HostBill's API inside HostBill, or null: https://api2.hostbillapp.com/local.html (2025). */
    protected function hostbillApi(): ?object
    {
        return class_exists('ApiWrapper') ? new \ApiWrapper() : null;
    }

    /** What this HostBill does not offer the module, and what stops working. @return string[] */
    private function missingInHostBill(): array
    {
        $missing = [];
        if (!class_exists('ApiWrapper')) {
            $missing[] = 'This HostBill does not let modules use its API, so the staff panel, the daily task, events and the check of a client\'s own domains do not work.';
        }
        if (!self::hasEvents()) {
            $missing[] = 'This HostBill does not send events to the module, so new and expired domains and changed client names are not passed on.';
        }
        return $missing;
    }

    /**
     * API-INT-01: one call to it. Null when this HostBill does not have it, or it did not
     * answer `success`. Never logs the answer: some contain passwords.
     */
    private function hostbill(string $call, array $params): ?array
    {
        try {
            $api = $this->hostbillApi();
            if ($api === null || !is_callable([$api, $call])) {
                $this->staffLog("HostBill's {$call} is not available to modules here");
                return null;
            }
            $answer = $api->$call($params);
            if (is_array($answer) && !empty($answer['success'])) {
                return $answer;
            }
            $this->staffLog("HostBill's {$call} gave no usable answer");
        } catch (\Throwable $e) {
            $this->staffLog("HostBill's {$call} failed: " . get_class($e));
        }
        return null;
    }

    /**
     * SERVERS-01: the IDs of the HostBill servers (Apps) that use this module, or null when they
     * cannot be read. Tables as in HostBill's own instructions
     * (https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/4228874241, 2026).
     *
     * @return int[]|null
     */
    protected function ownServers(): ?array
    {
        try {
            $query = $this->db()?->prepare('SELECT s.id FROM hb_servers s JOIN hb_modules_configuration m ON s.default_module = m.id WHERE m.filename = ?');
            if (!$query || !$query->execute(['class.paneldns.php'])) {
                return null;
            }
            return array_values(array_filter(array_map('intval', $query->fetchAll(\PDO::FETCH_COLUMN))));
        } catch (\Throwable $e) {
            $this->staffLog('hb_servers could not be read: ' . get_class($e));
            return null;
        }
    }

    /** A module object with nothing of any service in it, connected to a server of HostBill. */
    private function forServer(int $serverId): self
    {
        $module   = clone $this;
        $defaults = (new \ReflectionClass(self::class))->getDefaultProperties();
        $module->details         = $defaults['details'];
        $module->options         = $defaults['options'];
        $module->client_data     = [];
        $module->account_config  = [];
        $module->account_details = ['server_id' => $serverId];
        $module->api             = null;
        $module->connectProblem  = null;
        $module->told            = [];
        $module->typed           = [];
        $module->connectToServer();
        return $module;
    }

    /**
     * CONNECT-02: connect() with the settings of the service's server, when HostBill has not
     * called it (https://api2.hostbillapp.com/apps/getServerDetails.html, 2025).
     */
    private function connectToServer(): void
    {
        $id = (int) ($this->account_details['server_id'] ?? 0);
        if ($this->api !== null || $this->connectProblem !== null || $id <= 0) {
            return;
        }
        $server = $this->hostbill('getServerDetails', ['id' => $id])['server'] ?? null;
        if (is_array($server) && (int) ($server['id'] ?? 0) === $id) {
            $this->connect($server);
        } else {
            $this->connectProblem = 'HostBill did not give the settings of the server.';
        }
    }

    /**
     * SERVICE-LOAD-01: this module, loaded for one service of its own, or null when HostBill
     * does not give all of it. For events and the staff page, where HostBill loads no service.
     * https://api2.hostbillapp.com/accounts/getAccountDetails.html (2025)
     */
    public function forService(int $serviceId): ?self
    {
        try {
            $account = $serviceId > 0 ? ($this->hostbill('getAccountDetails', ['id' => $serviceId])['details'] ?? null) : null;
            if (!is_array($account) || (int) ($account['id'] ?? 0) !== $serviceId || (int) ($account['client_id'] ?? 0) <= 0
                || !in_array((int) ($account['server_id'] ?? 0), $this->ownServers() ?? [], true)) {
                return null;
            }
            $fields  = self::readFields($account['extra_details'] ?? null);
            $options = is_array($account['options'] ?? null) ? $account['options'] : [];
            if ($fields === null || !array_key_exists('option1', $options)) {
                return null;
            }
            // Not needed after Create, so not kept.
            unset($account['password'], $account['rootpassword']);

            $module = $this->forServer((int) $account['server_id']);
            $module->account_details = $account;
            foreach (array_intersect_key($fields, $module->details) as $key => $value) {
                $module->details[$key]['value'] = $value;
            }
            foreach (array_intersect_key($options, $module->options) as $key => $value) {
                $module->options[$key]['value'] = is_array($value) ? ($value['value'] ?? '') : $value;
            }
            $module->client_data = ['id' => (int) $account['client_id']];
            return $module;
        } catch (\Throwable $e) {
            $this->staffLog("service #{$serviceId} could not be loaded: " . get_class($e) . ' at line ' . $e->getLine());
            return null;
        }
    }

    /** The client of a service from forService(), for its email address. */
    private function loadClient(): void
    {
        $id     = $this->clientId();
        $client = $id > 0 ? ($this->hostbill('getClientDetails', ['id' => $id])['client'] ?? null) : null;
        if (is_array($client) && (int) ($client['id'] ?? 0) === $id) {
            unset($client['password'], $client['cardnum'], $client['expdate']);
            $this->client_data = $client;
        }
    }

    // ── The staff page ────────────────────────────────────────────────────────

    /** STAFF-01: action => [label, what it does]. Move Old Fields is not here: it cannot save. */
    const STAFF_ACTIONS = [
        'resync'  => ['Resync Status', 'Read this account from PanelDNS again.', self::FOR_SERVICE, '', 'sync'],
        'welcome' => ['Resend Welcome Email', 'Send it to this client again.', self::FOR_SERVICE, 'Send the welcome email to this client again?', 'mail'],
        'bulk'    => ['Bulk Sync', 'List the services on this server that have no PanelDNS account.', self::FOR_SERVER, '', 'link'],
        'grace'   => ['Show Expired Accounts', 'List the accounts whose deletion date has come. You can delete them after you have seen the list.', self::FOR_SERVER, '', 'clock'],
    ];
    const FOR_SERVICE = 'This service';
    const FOR_SERVER  = 'All services on this server';

    /** @var list<array{id:int, account:int, who:string, date:string}> GRACE-LIST-01: what the last 'grace' action found */
    private array $expired = [];

    /** @return list<array{id:int, account:int, who:string, date:string}> */
    public function expired(): array
    {
        return $this->expired;
    }

    /**
     * STAFF-01: run one action on a service from forService(). Never fails.
     *
     * @return list<array{ok:bool, text:string}> what to show, as plain text
     */
    public function staffAction(string $action, array $services = []): array
    {
        $this->told    = [];
        $this->expired = [];
        if ($action === 'welcome') {
            $this->loadClient();
        }
        match ($action) {
            'resync'  => $this->resyncStatus(),
            'welcome' => $this->resendWelcome(),
            'bulk'    => $this->bulkSync(),
            'grace'   => $this->listExpired(),
            // Only what staff saw in the list, never everything.
            'grace-delete' => $services === [] ? null : $this->deleteExpired(array_map('intval', $services)),
            default   => null,
        };
        // plain() made them HTML; the page escapes text itself.
        return array_map(static fn (array $m): array =>
            ['ok' => $m['ok'], 'text' => html_entity_decode($m['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8')], $this->told);
    }

    /**
     * BULK-SYNC-01: find the services on this server without a PanelDNS account, and set up
     * a new account for each when the module can read that service's own settings.
     *
     * SEC-LINK-01: never links a service to an existing account, and never looks one up by
     * email. PanelDNS refuses an email it already has; staff are then told.
     * BULK-LIMITS-01 (2.6.0): each service gets its own limits, order choices and name; if
     * they cannot be read, it is listed for staff to run Create on.
     */
    public function bulkSync(): bool
    {
        return $this->run('Bulk Sync', function (): bool {
            $serverId = (int) ($this->account_details['server_id'] ?? 0);
            $rows     = $serverId > 0 ? $this->serviceRows() : null;
            if ($rows === null) {
                return $this->staffFail('Bulk Sync could not read HostBill\'s services, so nothing was checked or changed.');
            }

            $found   = 0;
            $created = 0;
            $byHand  = []; // service ID => what to do
            $stop    = null;
            foreach ($rows as $id => $row) {
                if ($row['server_id'] !== $serverId || !in_array($row['status'], ['Active', 'Suspended'], true)) {
                    continue;
                }
                $fields = $row['fields'];
                if ((int) ($fields[self::FIELD_SUB_CLIENT] ?? 0) > 0) {
                    continue;
                }
                $found++;
                if ($fields === null || !array_key_exists(self::FIELD_SUB_CLIENT, $fields)) {
                    $byHand[$id] = 'its fields could not be read; check its Sub-client ID';
                    continue;
                }
                if (self::looksOld($fields)) {
                    $byHand[$id] = 'its fields still have the old order; move them first';
                    continue;
                }
                $context = $this->serviceContext($row);
                if ($stop !== null || $context === null || trim((string) ($context['client']['email'] ?? '')) === '') {
                    $byHand[$id] = $stop ?? 'run Create on it';
                    continue;
                }
                if ($err = PanelDnsLicenceCheckHb::gateOrError($this->api, PanelDnsLicenceCheckHb::REQUIRED_MODULE_RESELLER)) {
                    $this->tell(false, self::plain($err));
                    return false;
                }

                [$newId, , $resp] = $this->createSubClient(
                    $context['client'],
                    self::limitsFrom($context['options'] ?? [], $fields, $context['account_config'] ?? null),
                    $row['status'] === 'Suspended' ? 'suspended' : 'active',
                    ''
                );
                if ($newId <= 0) {
                    $byHand[$id] = self::isEmailConflict($resp)
                        ? 'PanelDNS already has an account with its client\'s email. Check who owns it before you enter its ID'
                        : 'not created: ' . self::plain((string) $resp['error']);
                    if (in_array((int) $resp['status'], [0, 401, 403, 429], true)) {
                        $stop = 'not tried, because PanelDNS stopped answering';
                    }
                } elseif ($this->saveServiceFields($id, [self::FIELD_SUB_CLIENT => (string) $newId])) {
                    $created++;
                } else {
                    $byHand[$id] = "sub-client #{$newId} was created for it, but could not be saved: enter {$newId} as its Sub-client ID";
                    $stop        = 'run Create on it';
                }
            }

            $this->tell(true, "PanelDNS Bulk Sync: {$found} service(s) without a PanelDNS account; {$created} set up, "
                . count($byHand) . ' for you to do by hand. No service is ever linked to an existing account automatically.');
            if ($byHand !== []) {
                $lines = [];
                foreach (array_slice($byHand, 0, 30, true) as $id => $todo) {
                    $lines[] = "service #{$id}: {$todo}";
                }
                $more = count($byHand) - count($lines);
                $this->tell(true, 'PanelDNS Bulk Sync, by hand: ' . implode('; ', $lines) . ($more > 0 ? "; and {$more} more" : '') . '.');
            }
            return true;
        });
    }

    /** GRACE-LIST-01 (2.7.1): find the accounts that can be deleted now, and delete nothing. */
    private function listExpired(): bool
    {
        return $this->run('Show Expired Accounts', function (): bool {
            $result = $this->expireGrace((int) ($this->account_details['server_id'] ?? 0), null, false);
            if ($result === null) {
                return $this->staffFail('HostBill\'s services or PanelDNS\'s accounts could not be read, so there is no list.');
            }
            $this->expired = $result['found'];
            if ($result['found'] === []) {
                $this->tell(true, 'PanelDNS: no account on this server can be deleted now.');
            }
            if ($result['notes'] !== []) {
                $this->tell(true, 'PanelDNS: ' . implode(' ', array_slice($result['notes'], 0, 30)));
            }
            return true;
        });
    }

    /** Delete the accounts whose grace period is over. */
    public function processGraceExpiry(): bool
    {
        return $this->deleteExpired(null);
    }

    /** @param int[]|null $only just these services; null for every one that is due */
    private function deleteExpired(?array $only): bool
    {
        return $this->run('Process Grace Expiry', function () use ($only): bool {
            $result = $this->expireGrace((int) ($this->account_details['server_id'] ?? 0), $only);
            if ($result === null) {
                return $this->staffFail('HostBill\'s services or PanelDNS\'s accounts could not be read, so nothing was deleted.');
            }
            $this->tell(true, "PanelDNS Grace Expiry: {$result['due']} due, {$result['deleted']} deleted, {$result['kept']} kept.");
            if ($result['notes'] !== []) {
                $this->tell(true, 'PanelDNS Grace Expiry: ' . implode(' ', array_slice($result['notes'], 0, 30)));
            }
            return true;
        });
    }

    /** Most accounts one run deletes: each one reads the services again. */
    const GRACE_PER_RUN = 50;

    /**
     * GRACE-02 / DELETE-SAFE-01: delete the accounts of terminated services on one server
     * whose deletion date has come.
     *
     * Just before each deletion the service is read again: it must still be terminated, still
     * on this server and still linked to the account, its date must have come and belong to
     * this termination, and no live service may use the account. Anything that cannot be
     * confirmed is kept.
     *
     * GRACE-LIST-01 (2.7.1): without $delete the same checks are made and 'found' lists what
     * would be deleted.
     *
     * @param int[]|null $only just these services; null for all
     * @return array{due:int, deleted:int, kept:int, notes:string[], found:list<array{id:int, account:int, who:string, date:string}>}|null null: nothing could be read
     */
    private function expireGrace(int $serverId, ?array $only = null, bool $delete = true): ?array
    {
        $rows = $serverId > 0 ? $this->serviceRows() : null;
        $due  = [];
        foreach ($rows ?? [] as $id => $row) {
            if ($row['server_id'] === $serverId && $this->isDue($row) && ($only === null || in_array($id, $only, true))) {
                $due[] = $id;
            }
        }
        // Old services keep their number and date when they cannot be cleared, so ask PanelDNS
        // which accounts still exist instead of deleting them again every day.
        $known  = $rows === null ? null : ($due === [] ? [] : $this->subClients());
        if ($known === null) {
            return null;
        }

        $result = ['due' => 0, 'deleted' => 0, 'kept' => 0, 'notes' => [], 'found' => []];
        foreach ($due as $id) {
            $row         = $this->serviceRows($id)[$id] ?? null;
            $subClientId = (int) ($row['fields'][self::FIELD_SUB_CLIENT] ?? 0);
            if ($row !== null && !isset($known[$subClientId])) {
                continue;
            }
            if ($result['due'] >= self::GRACE_PER_RUN) {
                $result['notes'][] = 'The rest is left for the next run.';
                break;
            }
            $result['due']++;

            $why = null;
            if ($row === null || $row['server_id'] !== $serverId || !$this->isDue($row)) {
                $why = 'it changed while this was running';
            } elseif (preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $row['terminated']) !== 1) {
                $why = 'the date it was terminated could not be read';
            } elseif ($row['fields'][self::FIELD_DELETE_ON] < $row['terminated']) {
                $why = 'its deletion date is from an earlier termination';
            } else {
                $others = $this->liveServicesUsing($subClientId, $id);
                if ($others === null) {
                    $why = 'the module could not check whether another service uses the account';
                } elseif ($others !== []) {
                    $why = 'service #' . implode(', #', $others) . ' uses the account too';
                }
            }

            if ($why === null && !$delete) {
                // Plain text: the page escapes it.
                $who = implode(', ', array_filter([$known[$subClientId]['name'] ?? '', $known[$subClientId]['email'] ?? ''], static fn ($v): bool => is_string($v) && $v !== ''));
                $result['found'][] = ['id' => $id, 'account' => $subClientId, 'who' => $who, 'date' => $row['fields'][self::FIELD_DELETE_ON]];
                continue;
            }
            if ($why === null) {
                $resp = $this->api->deleteSubClient($subClientId);
                if ($resp['ok']) {
                    $result['deleted']++;
                    $this->saveServiceFields($id, [self::FIELD_SUB_CLIENT => '', self::FIELD_DELETE_ON => '']);
                    continue;
                }
                $why = 'PanelDNS refused: ' . self::plain((string) $resp['error']);
            }
            $result['kept']++;
            $result['notes'][] = "Service #{$id}: sub-client #{$subClientId} " . ($delete ? 'was' : 'will be') . " kept, because {$why}.";
        }
        return $result;
    }

    /** A terminated service with an account and a deletion date that has come. */
    private function isDue(array $row): bool
    {
        $date = (string) ($row['fields'][self::FIELD_DELETE_ON] ?? '');
        return $row['status'] === 'Terminated'
            && (int) ($row['fields'][self::FIELD_SUB_CLIENT] ?? 0) > 0
            && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1
            && $date <= date('Y-m-d');
    }

    /** @return array<int, array>|null the accounts by ID, or null when the list is not complete */
    private function subClients(): ?array
    {
        $list = $this->api->getAllPages('/api/v1/sub-clients');
        if (!$list['ok'] || $list['truncated']) {
            return null;
        }
        $accounts = [];
        foreach ($list['data'] as $account) {
            $accounts[(int) ($account['id'] ?? 0)] = $account;
        }
        unset($accounts[0]);
        return $accounts;
    }

    /** @return array<int, string>|null account ID => status, or null when the list is not complete */
    private function subClientStatuses(): ?array
    {
        $accounts = $this->subClients();
        return $accounts === null ? null : array_map(static fn (array $a): string => strtolower((string) ($a['status'] ?? '')), $accounts);
    }

    /**
     * Compare the status of each service with its PanelDNS account. Changes nothing.
     *
     * Takes the services from $this->options['drift_sync_map'] ([['sub_client_id' => 123,
     * 'status' => 'Active'], …]) when that is set, else from HostBill's table.
     *
     * @return array{checked:int, mismatched:list<array{sub_client_id:int, hb_status:string, pdns_status:string}>, missing:int[], error:?string}
     */
    public function driftSync(): array
    {
        $result = ['checked' => 0, 'mismatched' => [], 'missing' => [], 'error' => null];
        $map    = $this->options['drift_sync_map'] ?? null;
        if (!is_array($map)) {
            $serverId = (int) ($this->account_details['server_id'] ?? 0);
            $rows     = $serverId > 0 ? $this->serviceRows() : null;
            if ($rows === null) {
                return ['error' => 'HostBill\'s services could not be read.'] + $result;
            }
            $map = [];
            foreach ($rows as $row) {
                if ($row['server_id'] === $serverId) {
                    $map[] = ['sub_client_id' => $row['fields'][self::FIELD_SUB_CLIENT] ?? 0, 'status' => $row['status']];
                }
            }
        }

        $wanted = [];
        foreach ($map as $entry) {
            $id     = (int) ($entry['sub_client_id'] ?? 0);
            $status = strtolower(trim((string) ($entry['status'] ?? '')));
            if ($id > 0 && in_array($status, ['active', 'suspended'], true)) {
                $wanted[] = [$id, $status];
            }
        }
        if ($wanted === []) {
            return $result;
        }

        $known = $this->api ? $this->subClientStatuses() : null;
        if ($known === null) {
            return ['error' => 'PanelDNS\'s accounts could not be read.'] + $result;
        }
        foreach ($wanted as [$id, $status]) {
            $result['checked']++;
            if (!isset($known[$id])) {
                $result['missing'][] = $id;
            } elseif (in_array($known[$id], ['active', 'suspended'], true) && $known[$id] !== $status) {
                $result['mismatched'][] = ['sub_client_id' => $id, 'hb_status' => $status, 'pdns_status' => $known[$id]];
            }
        }
        return $result;
    }

    /**
     * DAILY-01: everything that has to happen once a day for one server: delete accounts
     * whose grace period is over, compare statuses, and look at the API token.
     *
     * Returns the lines to show or log. See dailyReport().
     *
     * @return string[]
     */
    public function dailyJob(): array
    {
        if (!$this->api) {
            return ['No connection: ' . ($this->connectProblem ?? 'not set up.')];
        }
        $lines = [];

        $grace   = $this->expireGrace((int) ($this->account_details['server_id'] ?? 0));
        $lines[] = $grace === null
            ? 'Delayed deletion: HostBill\'s services or PanelDNS\'s accounts could not be read, so nothing was deleted.'
            : "Delayed deletion: {$grace['due']} due, {$grace['deleted']} deleted, {$grace['kept']} kept.";
        array_push($lines, ...($grace['notes'] ?? []));

        $drift   = $this->driftSync();
        $lines[] = $drift['error'] !== null
            ? 'Status check: ' . $drift['error']
            : "Status check: {$drift['checked']} checked, " . count($drift['mismatched']) . ' different, ' . count($drift['missing']) . ' not found in PanelDNS.';
        foreach ($drift['mismatched'] as $d) {
            $lines[] = "Sub-client #{$d['sub_client_id']} is {$d['pdns_status']} in PanelDNS but {$d['hb_status']} in HostBill. Change whichever is wrong.";
        }

        $setup = $this->setupReport();
        return array_merge($lines, $setup['problems'], array_map('ucfirst', $setup['notes']));
    }

    /**
     * CRON-01: dailyJob() for each of this module's servers, as text. HostBill's daily task calls
     * it through cron/class.paneldns_controller.php and emails the text to staff. Never fails.
     */
    public function dailyReport(): string
    {
        $servers = $this->ownServers();
        if ($servers === null) {
            return 'PanelDNS: the servers that use this module could not be read, so nothing was done.';
        }
        $report = [];
        foreach ($servers as $id) {
            try {
                $lines = $this->forServer($id)->dailyJob();
            } catch (\Throwable $e) {
                $this->staffLog("the daily task for server #{$id} stopped: " . get_class($e) . ' at line ' . $e->getLine());
                $lines = ['Something unexpected went wrong. The server\'s PHP error log says where.'];
            }
            $report[] = "PanelDNS, server #{$id}:\n" . implode("\n", array_map([self::class, 'plain'], $lines));
        }
        return $report === [] ? 'PanelDNS: no server uses this module.' : implode("\n\n", $report);
    }

    // ── Domains and clients ───────────────────────────────────────────────────

    /** EVENTS-01: does HostBill send this module events? See the top of the class. */
    public static function hasEvents(): bool
    {
        return is_subclass_of(self::class, 'Observer');
    }

    // The names and what they are given: https://hooks.hostbillapp.com/domains/ and
    // https://hooks.hostbillapp.com/clients/after_clientedit.html (2023). There is no public
    // event before a domain is deleted, and afterwards its client may be unknown: then nothing
    // is removed.
    public function after_domainregister($details) { $this->domainEvent($details, true); }
    public function after_domaintransfer($details) { $this->domainEvent($details, true); }
    public function after_domainexpire($details) { $this->domainEvent($details, false); }
    public function after_domaindelete($details) { $this->domainEvent($details, false); }

    /**
     * EVENTS-01: a domain came or went. The event names only the domain, so HostBill is asked
     * whose it is (https://api2.hostbillapp.com/domains/getDomainDetails.html, 2025). Must
     * never fail: it runs inside HostBill's own work.
     */
    private function domainEvent($event, bool $ready): void
    {
        try {
            $id     = is_array($event) && is_scalar($event['id'] ?? null) ? (int) $event['id'] : 0;
            $name   = is_array($event) && is_scalar($event['name'] ?? null) ? self::cleanDomain((string) $event['name']) : null;
            $domain = $id > 0 && $name !== null ? ($this->hostbill('getDomainDetails', ['id' => $id])['details'] ?? null) : null;
            if (!is_array($domain) || (int) ($domain['id'] ?? 0) !== $id || self::cleanDomain((string) ($domain['name'] ?? '')) !== $name) {
                $this->staffLog(($name ?? 'a domain') . ': HostBill did not say whose it is, so its DNS was not changed');
                return;
            }
            $clientId = (int) ($domain['client_id'] ?? 0);
            foreach ($this->servicesOf($clientId, ['Active']) as $service) {
                if (!$ready) {
                    $service->domainGone($name, $clientId);
                    continue;
                }
                $done = $service->domainReady($name, $clientId);
                if ($done !== null) {
                    // One service only: PanelDNS holds each domain once.
                    $this->staffLog('service #' . $service->serviceId() . ": {$done}");
                    return;
                }
            }
        } catch (\Throwable $e) {
            $this->staffLog('a domain event stopped: ' . get_class($e) . ' at line ' . $e->getLine());
        }
    }

    /** EVENTS-01: a client's details changed. Must never fail either. */
    public function after_clientedit($details)
    {
        try {
            $new      = is_array($details) && is_array($details['new'] ?? null) ? $details['new'] : [];
            $previous = is_array($details) && is_array($details['previous'] ?? null) ? $details['previous'] : [];
            if (self::clientName($new) === self::clientName($previous)) {
                return;
            }
            foreach ($this->servicesOf((int) ($new['id'] ?? 0), ['Active', 'Suspended']) as $service) {
                $service->clientChanged($new);
            }
        } catch (\Throwable $e) {
            $this->staffLog('a client event stopped: ' . get_class($e) . ' at line ' . $e->getLine());
        }
    }

    /**
     * This module, loaded for each of a client's services that have a PanelDNS account.
     *
     * @return \Generator<self>
     */
    private function servicesOf(int $clientId, array $statuses): \Generator
    {
        $rows    = $clientId > 0 ? $this->serviceRows(0, $clientId) : [];
        $servers = $rows === [] ? [] : $this->ownServers();
        if ($rows === null || $servers === null) {
            $this->staffLog("the services of client #{$clientId} could not be read, so nothing was changed in DNS");
            return;
        }
        foreach ($rows as $id => $row) {
            if ($row['client_id'] === $clientId && in_array($row['server_id'], $servers, true) && in_array($row['status'], $statuses, true)
                && (int) ($row['fields'][self::FIELD_SUB_CLIENT] ?? 0) > 0) {
                $service = $this->forService($id);
                if ($service === null) {
                    $this->staffLog("service #{$id} could not be loaded, so nothing was changed in its DNS");
                } else {
                    yield $service;
                }
            }
        }
    }

    /**
     * DOMAIN-01: add the domain on the service itself, at Create. Returns what happened.
     *
     * DOMAIN-OWN-01 (2.6.0): the customer typed that name in the order, so it is added only
     * when it is one of the client's own active domains, or the product allows others.
     */
    private function addServiceDomain(string $typed): string
    {
        $domain = self::cleanDomain($typed);
        $shown  = self::plain($domain ?? $typed);
        if ($domain === null) {
            return "{$shown} was not added: it is not a valid domain name.";
        }
        if (!$this->optionOn('option14')) {
            $own = $this->ownDomains();
            if ($own === null) {
                return "{$shown} was not added: the module could not check that the client owns it. Add it in PanelDNS,"
                    . ' or allow other domains on the product.';
            }
            if (!in_array($domain, $own, true)) {
                return "{$shown} was not added: it is not an active domain of this client.";
            }
        }
        return $this->addZoneForStaff($domain);
    }

    private function addZoneForStaff(string $domain): string
    {
        $resp = $this->createZone($domain);
        if (!$resp['ok']) {
            return "{$domain} was not added: " . self::plain((string) $resp['error']);
        }
        if (!$resp['live']) {
            return "{$domain} was added but is on NO DNS server, so it does not work yet. Choose a default DNS server in PanelDNS, or enter a DNS Server ID on the product.";
        }
        return "{$domain} was added." . ($resp['record_problems'] !== []
            ? ' Not all "Records for New Domains" were: ' . self::plain(implode('; ', $resp['record_problems'])) . '.' : '');
    }

    /**
     * A domain of client $clientId was registered or its transfer finished: add it, when the
     * product says so. Returns what happened, or null for nothing.
     *
     * Called by domainEvent().
     */
    public function domainReady(string $domain, int $clientId): ?string
    {
        $domain = self::cleanDomain($domain);
        if ($domain === null || !$this->optionOn('option9') || !$this->isLiveServiceOf($clientId)) {
            return null;
        }
        return $this->addZoneForStaff($domain);
    }

    /**
     * A domain of client $clientId expired, or was cancelled or deleted: remove it from DNS,
     * when the product says so. True when it is gone. Kept when the client still has it as an
     * active domain, or when that cannot be checked. Called by domainEvent().
     */
    public function domainGone(string $domain, int $clientId): bool
    {
        $domain = self::cleanDomain($domain);
        if ($domain === null || !$this->optionOn('option10') || !$this->isLiveServiceOf($clientId)) {
            return false;
        }
        $own = $this->ownDomains();
        if ($own === null || in_array($domain, $own, true)) {
            $this->staffLog("{$domain} was kept: " . ($own === null ? 'the client\'s domains could not be read' : 'it is still an active domain of the client'));
            return false;
        }
        return $this->deleteZoneByName($domain);
    }

    private function isLiveServiceOf(int $clientId): bool
    {
        return $this->api !== null && $this->subClientId() > 0 && $clientId > 0 && $clientId === $this->clientId()
            && $this->serviceIsActive();
    }

    /** NOT CONFIRMED as something HostBill calls: the service's own domain is gone. Never fails. */
    public function terminateDomain(): bool
    {
        $this->domainGone($this->serviceDomain(), $this->clientId());
        return true;
    }

    /**
     * Add a domain to this service's account, with the product's records.
     *
     * ZONE-SERVER-01 (2.6.0): 'live' is false when PanelDNS put it on no DNS server: then
     * nothing answers for it, although its status is "active".
     */
    private function createZone(string $domain): array
    {
        $body   = ['name' => $domain, 'sub_client_id' => $this->subClientId()];
        $server = $this->option('option12');
        if (preg_match('/^[1-9]\d{0,9}$/D', $server) === 1) {
            $body['provider_id'] = (int) $server;
        } elseif ($server !== '' && $server !== '0') {
            $this->staffLog('the product\'s DNS Server ID is not a number, so PanelDNS\'s default is used');
        }

        $resp = $this->api->post('/api/v1/zones', $body);
        $resp['live']            = $resp['ok'] && !self::zoneIsOnNoServer(is_array($resp['data']) ? $resp['data'] : []);
        $resp['record_problems'] = [];
        if ($resp['live'] && (int) ($resp['data']['id'] ?? 0) > 0) {
            $resp['record_problems'] = $this->addDefaultRecords((int) $resp['data']['id'], $domain);
        }
        if ($resp['ok'] && !$resp['live']) {
            $this->staffLog("{$domain} (service #" . $this->serviceId() . ') is on no DNS server: set a default server in PanelDNS or a DNS Server ID on the product');
        }
        if ($resp['record_problems'] !== []) {
            $this->staffLog("{$domain} (service #" . $this->serviceId() . '): not all "Records for New Domains" were added: '
                . implode('; ', $resp['record_problems']));
        }
        return $resp;
    }

    /** An older PanelDNS that leaves provider_id out says nothing either way. */
    private static function zoneIsOnNoServer(array $zone): bool
    {
        return array_key_exists('provider_id', $zone) && $zone['provider_id'] === null
            && ($zone['kind'] ?? 'primary') !== 'secondary';
    }

    /** DEFAULT-RECORDS-01: more records than this are ignored (one API call each). */
    const DEFAULT_RECORDS_MAX = 20;

    /**
     * DEFAULT-RECORDS-01 (2.6.0): read the product's "Records for New Domains": "name type
     * value" each, separated by | or a new line. MX and SRV values start with the priority;
     * @ in a host name is the domain itself.
     *
     * @return array{records: list<array<string,mixed>>, errors: list<string>}
     * @internal public for unit testing.
     */
    public static function parseDefaultRecords(string $text, string $domain): array
    {
        $records = [];
        $errors  = [];
        foreach (preg_split('/\r\n|\r|\n|\|/', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: [] as $i => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (count($records) >= self::DEFAULT_RECORDS_MAX) {
                $errors[] = 'only the first ' . self::DEFAULT_RECORDS_MAX . ' are used';
                break;
            }
            $parts = preg_split('/\s+/', $line, 3) ?: [];
            $type  = strtoupper($parts[1] ?? '');
            $value = $parts[2] ?? '';
            if ($value === '' || !in_array($type, ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SRV', 'CAA'], true)) {
                $errors[] = 'number ' . ($i + 1) . ' is not "name type value"';
                continue;
            }
            $in = ['name' => $parts[0], 'type' => $type, 'content' => $value, 'ttl' => 3600];
            if (in_array($type, self::PRIORITY_TYPES, true)) {
                [$in['priority'], $in['content']] = (preg_split('/\s+/', $value, 2) ?: []) + ['', ''];
            }
            if (in_array($type, ['CNAME', 'MX', 'NS', 'SRV'], true)) {
                $in['content'] = (string) preg_replace('/(^|[.\s])@$/', '${1}' . $domain, $in['content']);
            }
            try {
                $records[] = self::recordPayload($in);
            } catch (\InvalidArgumentException $e) {
                $errors[] = 'number ' . ($i + 1) . ': ' . $e->getMessage();
            }
        }
        return ['records' => $records, 'errors' => $errors];
    }

    /** @return string[] what went wrong; the domain stays either way */
    private function addDefaultRecords(int $zoneId, string $domain): array
    {
        $parsed   = self::parseDefaultRecords($this->option('option15'), $domain);
        $problems = $parsed['errors'];
        foreach ($parsed['records'] as $record) {
            $resp = $this->api->post("/api/v1/zones/{$zoneId}/records", $record);
            if ($resp['ok'] || $resp['reason'] === 'duplicate_record') {
                continue;
            }
            $problems[] = "{$record['name']} {$record['type']}: " . $resp['error'];
            if (in_array((int) $resp['status'], [0, 401, 403, 429], true)) {
                $problems[] = 'the rest were not tried';
                break;
            }
        }
        return $problems;
    }

    /**
     * ZONE-LOOKUP-01: delete this account's domain with exactly this name. `name` is
     * PanelDNS's exact, case-insensitive match. True when it is gone.
     */
    private function deleteZoneByName(string $domain): bool
    {
        $id   = $this->subClientId();
        $find = $id > 0 ? $this->api->get('/api/v1/zones', ['name' => $domain, 'sub_client_id' => $id]) : ['ok' => false, 'error' => 'no Sub-client ID'];
        if (!$find['ok']) {
            $this->staffLog("{$domain} was not removed: " . $find['error']);
            return false;
        }
        foreach (is_array($find['data']) ? $find['data'] : [] as $zone) {
            if (is_array($zone) && strtolower((string) ($zone['name'] ?? '')) === $domain && (int) ($zone['sub_client_id'] ?? 0) === $id) {
                $resp = $this->api->delete('/api/v1/zones/' . (int) ($zone['id'] ?? 0));
                if (!$resp['ok'] && (int) $resp['status'] !== 404) {
                    $this->staffLog("{$domain} was not removed: " . $resp['error']);
                    return false;
                }
            }
        }
        return true;
    }

    /** A domain name in lower case and ASCII, or null when it is not one. */
    private static function cleanDomain(string $name): ?string
    {
        $name = rtrim(trim($name), '.');
        if (preg_match('/[^\x00-\x7F]/', $name) === 1 && function_exists('idn_to_ascii')) {
            $name = (string) idn_to_ascii($name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        }
        $name = strtolower($name);
        return strlen($name) <= 253 && preg_match('/^[a-z0-9]([a-z0-9_-]|\.[a-z0-9_])*$/D', $name) === 1 ? $name : null;
    }

    /** API-INT-01: more pages than this are not read; the list then counts as unreadable. */
    const CLIENT_DOMAIN_PAGES = 100;

    /**
     * All of the client's domains, as rows of HostBill's getClientDomains, or null when they
     * cannot all be read. https://api2.hostbillapp.com/clients/getClientDomains.html; pages
     * count from 0: https://api2.hostbillapp.com/remote.html (both 2025).
     *
     * @return list<array<string,mixed>>|null
     */
    protected function clientDomainRows(int $clientId): ?array
    {
        $rows = [];
        for ($page = 0; $page < self::CLIENT_DOMAIN_PAGES; $page++) {
            $answer = $this->hostbill('getClientDomains', ['id' => $clientId, 'page' => $page]);
            if ($answer === null || !is_array($answer['domains'] ?? null)) {
                return null;
            }
            $before = count($rows);
            foreach ($answer['domains'] as $row) {
                if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) {
                    return null;
                }
                $rows[(int) $row['id']] = $row;
            }
            $pages = $answer['sorter']['totalpages'] ?? null;
            if (is_numeric($pages) ? $page + 1 >= (int) $pages : count($rows) === $before) {
                // Without page numbers, a page that brings nothing new is the end.
                $total = $answer['sorter']['sorterrecords'] ?? null;
                return !is_numeric($total) || (int) $total === count($rows) ? array_values($rows) : null;
            }
        }
        return null;
    }

    /**
     * DOMAIN-OWN-01: the client's own active domains. @return string[]|null
     */
    private function ownDomains(): ?array
    {
        $rows = $this->clientId() > 0 ? $this->clientDomainRows($this->clientId()) : null;
        return $rows === null ? null : self::activeDomains($rows, $this->clientId());
    }

    /**
     * Names from getClientDomains rows that belong to the client (`cid`) and are "Active",
     * HostBill's status for a registered domain
     * (https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/420282409/Domain+details).
     *
     * @return string[]
     * @internal public for unit testing.
     */
    public static function activeDomains(array $rows, int $clientId): array
    {
        $names = [];
        foreach ($rows as $row) {
            if (is_array($row) && $clientId > 0 && (int) ($row['cid'] ?? 0) === $clientId && ($row['status'] ?? '') === 'Active') {
                $names[] = self::cleanDomain((string) ($row['name'] ?? ''));
            }
        }
        return array_values(array_unique(array_filter($names)));
    }

    /** NOT CONFIRMED as something HostBill calls: send the client's name to PanelDNS. Never fails. */
    public function updateClient(): bool
    {
        $this->clientChanged($this->client_data);
        return true;
    }

    /**
     * CLIENT-SYNC-01: the client's details changed; send the new name to PanelDNS. The email
     * is never sent: it is the sub-client's login, and HostBill does not verify it.
     * Called by after_clientedit().
     */
    public function clientChanged(array $new): bool
    {
        $id   = $this->subClientId();
        $name = self::clientName($new);
        if (!$this->api || $id <= 0 || $name === '' || (int) ($new['id'] ?? $this->clientId()) !== $this->clientId()) {
            return false;
        }
        $resp = $this->api->patchSubClient($id, ['name' => $name]);
        if (!$resp['ok']) {
            $this->staffLog("the new client name was not saved for sub-client #{$id}: " . $resp['error']);
        }
        return $resp['ok'];
    }

    /** First and last name, else the company. */
    private static function clientName(array $client): string
    {
        $text = static fn (string $key): string => is_scalar($client[$key] ?? null) ? trim((string) $client[$key]) : '';
        $name = trim($text('firstname') . ' ' . $text('lastname'));
        foreach (['companyname', 'company'] as $key) {
            $name = $name !== '' ? $name : $text($key);
        }
        return mb_substr($name, 0, self::NAME_MAX, 'UTF-8');
    }

    /**
     * LIST-ACCOUNTS-01: every sub-client, as rows for an account list. NOT CONFIRMED: the
     * format HostBill's Import Accounts expects.
     *
     * SEC-LINK-01: the rows carry no Sub-client ID, so nothing here links a HostBill service
     * to an existing sub-client.
     *
     * @return array<int, array{username: string, domain: string, plan: string, status: string}>
     */
    public function getAccounts(): array
    {
        if (!$this->api) {
            return [];
        }
        $resp = $this->api->getAllPages('/api/v1/sub-clients');
        // A failure part-way returns the rows read so far.
        if (!$resp['ok'] || $resp['truncated']) {
            $this->staffLog('the account list is not complete: ' . ($resp['error'] ?? 'more than ' . PanelDnsApiHb::MAX_PAGES . ' pages'));
        }

        $accounts = [];
        foreach ($resp['data'] as $sc) {
            $accounts[] = [
                'username' => (string) ($sc['email'] ?? ''),
                'domain'   => (string) ($sc['name'] ?? ''),
                'plan'     => (string) ($sc['zone_limit'] ?? ''),
                'status'   => (string) ($sc['status'] ?? 'active'),
            ];
        }
        return $accounts;
    }

    // ── Usage and details for staff ───────────────────────────────────────────

    /**
     * Domains as "disk" and records as "bandwidth". NOT CONFIRMED as something HostBill calls.
     *
     * RECORDS-LIMIT-01 (2.6.0): PanelDNS's record limit is per domain, so the total has no limit.
     *
     * @return array{disk: int, bandwidth: int, disk_limit: int, bandwidth_limit: int}
     */
    public function getUsage(): array
    {
        $id   = $this->subClientId();
        $resp = $this->api && $id > 0 ? $this->cachedSubClientSummary($id) : ['ok' => false];
        $data = $resp['ok'] ? $resp['data'] : [];
        return [
            'disk'            => (int) ($data['usage']['zones']   ?? 0),
            'bandwidth'       => (int) ($data['usage']['records'] ?? 0),
            'disk_limit'      => (int) ($data['limits']['zones']  ?? 0),
            'bandwidth_limit' => 0,
        ];
    }

    /**
     * What staff should see about this service. Plain text: templates/ escapes it.
     *
     * In 'usage', 'limit' is 0 when there is nothing to draw a bar of. In 'names', 'note' is '' for a
     * domain that is fine.
     *
     * @return array{id:string, status:string, tone:string, problem:string, email:string, usage:list<array{label:string, text:string, used:int, limit:int, tone:string}>,
     *     names:list<array{name:string, note:string}>, more:string, missing:string, version:string}
     */
    public function staffView(): array
    {
        $id   = $this->subClientId();
        $view = ['id' => '', 'status' => 'Problem', 'tone' => 'bad', 'problem' => '', 'email' => '', 'usage' => [], 'names' => [], 'more' => '', 'missing' => '', 'version' => (string) $this->version];
        if ($this->hasOldFields()) {
            return ['problem' => 'PanelDNS: ' . self::MSG_OLD_FIELDS] + $view;
        }
        if ($id <= 0) {
            return ['status' => 'Not set up', 'tone' => 'mute'] + $view;
        }
        $view['id'] = (string) $id;
        if (!$this->api) {
            return ['problem' => 'No connection: ' . ($this->connectProblem ?? 'not set up.')] + $view;
        }
        $resp = $this->cachedSubClientSummary($id);
        if (!$resp['ok']) {
            return ['problem' => 'Could not be read: ' . $resp['error']] + $view;
        }

        $data    = $resp['data'];
        $status  = (string) ($data['sub_client']['status'] ?? 'unknown');
        $zones   = (int) ($data['limits']['zones'] ?? 0);
        $records = (int) ($data['limits']['records'] ?? 0);
        $used    = (int) ($data['usage']['zones'] ?? 0);
        $view    = [
            'status'  => ucfirst($status),
            'tone'    => ['active' => 'ok', 'suspended' => 'warn'][$status] ?? 'mute',
            'email'   => (string) ($data['sub_client']['email'] ?? ''),
            'usage'   => [
                ['label' => 'Domains', 'text' => $used . ($zones > 0 ? " of {$zones}" : ' (no own limit)'), 'used' => $zones > 0 ? min($used, $zones) : 0, 'limit' => max(0, $zones), 'tone' => $used >= $zones ? 'warn' : ''],
                // RECORDS-LIMIT-01 (2.6.0): the record limit is per domain, the count is for all.
                ['label' => 'Records', 'text' => (int) ($data['usage']['records'] ?? 0) . ' in total' . ($records > 0 ? ", up to {$records} per domain" : ''), 'used' => 0, 'limit' => 0, 'tone' => ''],
            ],
            'missing' => implode(' ', $this->missingInHostBill()),
        ] + $view;

        // ZONE-LIST-01: the first page of names (a fixed 50).
        $list = $this->api->get('/api/v1/zones', ['sub_client_id' => $id]);
        foreach ($list['ok'] && is_array($list['data']) ? $list['data'] : [] as $zone) {
            if (is_array($zone)) {
                $status = strtolower((string) ($zone['status'] ?? 'active'));
                $view['names'][] = ['name' => (string) ($zone['name'] ?? ''), 'note' => self::zoneIsOnNoServer($zone) ? 'On no DNS server' : ($status !== 'active' ? ucfirst($status) : '')];
            }
        }
        $more = (int) ($list['meta']['total'] ?? 0) - count($view['names']);
        $view['more'] = $view['names'] !== [] && $more > 0 ? "and {$more} more" : '';
        return $view;
    }

    /** staffView() as label => text (not escaped). @return array<string, string> */
    public function adminDetails(): array
    {
        $view = $this->staffView();
        $rows = ['Sub-client ID' => $view['id'], 'Problem' => $view['problem']];
        if ($view['problem'] === '') {
            $rows += ['Status' => $view['status'], 'Sub-client email' => $view['email']] + array_column($view['usage'], 'text', 'label') + [
                'Domain names'   => trim(implode(', ', array_map(static fn (array $z): string => $z['name'] . ($z['note'] !== '' ? ' (' . lcfirst($z['note']) . ')' : ''), $view['names'])) . ' ' . $view['more']),
                'Not available'  => $view['missing'],
                'Module version' => $view['version'],
            ];
        }
        return array_filter($rows, static fn (string $text): bool => $text !== '');
    }

    /** adminDetails() as a table. NOT CONFIRMED as something HostBill calls. */
    public function getServiceDetails(): string
    {
        $out = '';
        foreach ($this->adminDetails() as $label => $text) {
            $out .= '<tr><th style="text-align:left;vertical-align:top;padding:3px 8px;">' . $this->h($label) . '</th>'
                . '<td style="padding:3px 8px;">' . $this->h($text) . '</td></tr>';
        }
        return '<table style="border-collapse:collapse;font-size:13px;width:100%;">' . $out . '</table>';
    }

    // ── Sign-in to PanelDNS ───────────────────────────────────────────────────

    /** Shown to the customer when there is no sign-in link; the reason goes to the log. */
    const MSG_NO_LOGIN = 'We could not open the DNS control panel right now. Please try again in a few minutes.';

    /**
     * SEC-SSO-01: a fresh one-time sign-in link for this service's own account, or null.
     *
     * Minted by the stored Sub-client ID only: no email or other customer-controlled value
     * ever chooses who is signed in. LOGIN-URL-01 (2.6.0): the link is used exactly as
     * PanelDNS gives it (it can be on the reseller's own portal domain).
     *
     * ZONE-LINK-01 (2.8.1): $zone is the domain the panel opens at; PanelDNS checks that it is
     * this account's. $reason is PanelDNS's code when it refuses.
     */
    public function loginUrl(int $zone = 0, ?string &$reason = null): ?string
    {
        $id = $this->subClientId();
        if (!$this->api || $id <= 0) {
            return null;
        }
        $resp = $this->api->mintSubClientSsoToken($id, $zone > 0 ? $zone : null);
        $url  = $resp['ok'] && is_string($resp['data']['login_url'] ?? null) ? $resp['data']['login_url'] : '';
        // SEC: no javascript: or data: link, and nothing that can break out of a header.
        if (preg_match('#^https://[^\s"\'<>\\\\]+$#D', $url) === 1) {
            return $url;
        }
        $reason = is_string($resp['reason'] ?? null) ? $resp['reason'] : null;
        $this->staffLog("no sign-in link for sub-client #{$id}: " . (self::isSsoRefusedPlatformAdmin($resp)
            ? 'PanelDNS does not sign in a platform administrator (sso_refused_platform_admin)'
            : ($resp['error'] ?? 'the answer has no https login_url')));
        return null;
    }

    /**
     * Send the browser to PanelDNS. NOT CONFIRMED as something HostBill calls: accountModuleSSO
     * (https://api2.hostbillapp.com/accounts/accountModuleSSO.html, 2025) starts a module's
     * login, but the name of the module's method is in no public document. Customers use the link
     * on the DNS page instead.
     */
    public function ssoLogin(): void
    {
        $url = $this->loginUrl();
        if ($url === null) {
            echo $this->h(self::MSG_NO_LOGIN);
            exit();
        }
        header('Location: ' . $url, true, 302);
        exit();
    }

    // ── Customer pages ────────────────────────────────────────────────────────

    /**
     * The customer's DNS manager. HostBill shows it through widgets/dns_manager; that it calls
     * a method with this name by itself is NOT CONFIRMED. The work is in customerPage().
     */
    public function clientArea(): string
    {
        return $this->customerPage($_GET, $_POST, (string) ($_SERVER['REQUEST_URI'] ?? '/'));
    }

    /**
     * One page of the DNS manager as HTML, for this service's customer.
     *
     * Pages are chosen by `pdns` in $get; changes are sent as `pdns_action` in $post, with a
     * form token. Everything from the customer or PanelDNS is escaped.
     *
     * WIDGET-01: HostBill loads the module for the service the signed-in customer opened. No
     * service number is ever read from the request here.
     */
    public function customerPage(array $get, array $post, string $uri = '/'): string
    {
        $this->get   = $get;
        $this->post  = $post;
        $this->uri   = $uri;
        $this->typed = [];
        $this->refused      = [];
        $this->refusedShown = false;

        $this->connectToServer();
        if (!$this->api) {
            $this->staffLog('customer page for service #' . $this->serviceId() . ': ' . ($this->connectProblem ?? 'no connection'));
            return $this->wrap($this->notice('danger', self::MSG_SERVER_ERROR));
        }
        if ($this->subClientId() <= 0) {
            if ($this->serviceId() <= 0) {
                $this->staffLog('customer page: HostBill gave the module no service');
                return $this->wrap($this->notice('danger', self::MSG_SERVER_ERROR));
            }
            return $this->wrap($this->hero('globe', $this->serviceName()) . $this->notice('info', 'Your DNS service is being set up. Please check back shortly, or contact support.'));
        }
        // RATE-01: 60 requests a minute per service and session.
        if ($this->rateLimitExceeded()) {
            return $this->wrap($this->notice('danger', self::MSG_BUSY));
        }

        $action = $this->input($post, 'pdns_action');
        if ($action !== '') {
            return $this->wrap($this->change($action));
        }
        return $this->wrap(match ($this->input($get, 'pdns')) {
            'zones'         => $this->renderZonesList(),
            'records'       => $this->renderRecords(),
            'record-delete' => $this->renderRecordDelete(),
            'zone-create'   => $this->renderZoneCreate(),
            'zone-delete'   => $this->renderZoneDelete(),
            'zone-import'   => $this->renderZoneImport(),
            'zone-export'   => $this->doZoneExport(),
            'sso'           => $this->renderSignIn(),
            default         => $this->renderOverview(),
        });
    }

    /**
     * LOOK-01 (2.8.0): one page with its style and script. They are in the page itself, because
     * HostBill's pages do not say how a module adds a file. Everything in them applies inside
     * .dnsm only. A space follows every { so that a template engine leaves it alone.
     */
    private function wrap(string $page): string
    {
        return '<div class="dnsm" id="dns-manager"><style>' . $this->template('dns.css') . '</style>' . $page . '<script>' . $this->template('dns.js') . '</script></div>';
    }

    /** A file of templates/. Without it the pages still work. */
    private function template(string $file): string
    {
        $text = @file_get_contents(__DIR__ . '/templates/' . $file);
        if ($text === false) {
            $this->staffLog("templates/{$file} is missing or cannot be read, so customer pages do not look right");
        }
        return (string) $text;
    }

    // Parts of a page. Each returns HTML with its text escaped.

    private static function icon(string $name): string
    {
        return '<span class="dnsm-i dnsm-i-' . $name . '" aria-hidden="true"></span>';
    }

    private static function tile(string $icon, bool $small = false): string
    {
        return '<span class="dnsm-tile' . ($small ? ' dnsm-tile-s' : '') . '" aria-hidden="true">' . self::icon($icon) . '</span>';
    }

    private function pill(array $state): string
    {
        return '<span class="dnsm-pill" data-s="' . $state['tone'] . '">' . $this->h($state['label']) . '</span>';
    }

    /**
     * Where am I: the same line on every page. $can is canChange().
     *
     * PANEL-FIRST-01 (2.8.0): the DNS control panel is the main button of every page; these pages
     * are for a quick change. $zone is the domain the panel opens at, and to come back to when it does not.
     */
    private function nav(string $on, bool $can, int $zone = 0): string
    {
        $item = fn (string $page, string $icon, string $label): string => '<li><a'
            . ($page === $on ? ' aria-current="page"' : '') . ' href="' . $this->h($this->pageUrl($page)) . '">' . self::icon($icon) . $label . '</a></li>';
        // A file is imported into a domain, so there must be one.
        $import = $can && (int) ($this->cachedSubClientSummary($this->subClientId())['data']['usage']['zones'] ?? 0) > 0;
        return '<nav class="dnsm-nav" aria-label="DNS"><ul>' . $item('', 'home', 'Overview') . $item('zones', 'edit', 'Quick edit')
            . ($import ? $item('zone-import', 'up', 'Import') : '') . ($can && $on !== '' ? '<li class="dnsm-last">' . $this->panelLink($zone) . '</li>' : '') . '</ul></nav>';
    }

    private function panelLink(int $zone = 0): string
    {
        return $this->link($this->pageUrl('sso', $zone > 0 ? ['zone' => $zone] : []), 'Open DNS control panel', 'btn-primary', '', 'out');
    }

    /** PHONE-FIRST-01 (2.8.0): a notice above the records. On a phone it is one line that opens. */
    private function lineNotice(string $kind, string $short, string $text): string
    {
        return '<div class="dnsm-desk">' . $this->notice($kind, $text) . '</div>'
            . '<details class="dnsm-line dnsm-phone" data-s="' . $kind . '"><summary><span>' . $this->h($short) . '</span>' . self::icon('turn') . '</summary><p>' . $this->h($text) . '</p></details>';
    }

    /** The band that says what a page is about. $more, $actions and $pill are HTML. */
    private function hero(string $icon, string $title, string $more = '', string $actions = '', string $pill = ''): string
    {
        return '<div class="dnsm-hero"><div class="dnsm-hero-top">' . self::tile($icon) . '<div class="dnsm-hero-text"><div class="dnsm-title"><h2>' . $this->h($title) . '</h2>' . $pill . '</div>' . $more . '</div>'
            . ($actions !== '' ? '<div class="dnsm-actions">' . $actions . '</div>' : '') . '</div></div>';
    }

    /** How much of a limit is used; '' when there is no limit. */
    private static function meter(int $used, int $limit): string
    {
        return $limit <= 0 ? '' : '<progress max="' . $limit . '" value="' . min($used, $limit) . '"' . ($used >= $limit ? ' data-s="warn"' : '') . ' aria-hidden="true"></progress>';
    }

    /** One submitted value as trimmed text; '' when it is missing or not text. */
    private function input(array $from, string $key): string
    {
        return is_scalar($from[$key] ?? null) ? trim((string) $from[$key]) : '';
    }

    /**
     * One change by the customer. The form token is checked first, then that the service and
     * its account are active; each change checks the ownership of the domain itself.
     */
    private function change(string $action): string
    {
        $changes = [
            'do-zone-create'   => fn (): string => $this->doZoneCreate(),
            'do-zone-import'   => fn (): string => $this->doZoneImport(),
            'do-zone-delete'   => fn (): string => $this->doZoneDelete(),
            'do-record-create' => fn (): string => $this->doRecordCreate(),
            'do-record-update' => fn (): string => $this->doRecordUpdate(),
            'do-record-delete' => fn (): string => $this->doRecordDelete(),
            'do-dnssec-toggle' => fn (): string => $this->doDnssecToggle(),
        ];
        if (!isset($changes[$action])) {
            return $this->renderOverview();
        }
        if (!$this->csrfValid()) {
            // FORM-EXPIRED-01: nothing from an unverified request is used, not even its text.
            $this->post = [];
            $this->flash('error', 'This page had expired, so nothing was changed. Please try again.');
            return $this->renderZonesList();
        }
        $problem = $this->changeProblem();
        if ($problem !== null) {
            $this->flash('error', $problem);
            return $this->renderOverview();
        }
        return $changes[$action]();
    }

    const MSG_SUSPENDED = 'This service is suspended, so your DNS cannot be changed. Please contact support.';

    /**
     * SUSPEND-01 (2.6.0): why this customer may change nothing now, or null. Asks PanelDNS
     * without the cache; no answer means no change.
     */
    private function changeProblem(): ?string
    {
        if (!$this->serviceIsActive()) {
            return self::MSG_SUSPENDED;
        }
        $id   = $this->subClientId();
        $resp = $this->api->subClientSummary($id);
        if (!$resp['ok']) {
            return $this->apiError($resp);
        }
        self::$summaryCache[$this->api->identityHash() . ':' . $id] = ['ts' => time(), 'resp' => $resp];
        return ($resp['data']['sub_client']['status'] ?? '') === 'active' ? null : self::MSG_SUSPENDED;
    }

    /** HostBill's own status of the service, when it gave one. */
    private function serviceIsActive(): bool
    {
        return in_array((string) ($this->account_details['status'] ?? ''), ['', 'Active'], true);
    }

    /** Whether the edit buttons are shown; changeProblem() decides whether a change is made. */
    private function canChange(): bool
    {
        if (!$this->serviceIsActive()) {
            return false;
        }
        $resp = $this->cachedSubClientSummary($this->subClientId());
        return $resp['ok'] && ($resp['data']['sub_client']['status'] ?? '') === 'active';
    }

    // ── Pages ─────────────────────────────────────────────────────────────────

    /** The service's name for customers (BRAND-01: never PanelDNS). */
    private function serviceName(): string
    {
        $name = $this->option('option13');
        return $name !== '' ? $name : 'DNS Hosting';
    }

    private function notice(string $kind, string $text): string
    {
        return '<div class="alert alert-' . $kind . '" role="' . ($kind === 'danger' ? 'alert' : 'status') . '">' . $this->h($text) . '</div>';
    }

    /** NAME-01 (2.7.1): $about says which row a repeated button belongs to, for screen readers. */
    private function link(string $url, string $label, string $class, string $about = '', string $icon = '', string $after = ''): string
    {
        return '<a href="' . $this->h($url) . '" class="btn ' . $class . '"' . ($about !== '' ? ' aria-label="' . $this->h("{$label} {$about}") . '"' : '') . '>'
            . ($icon !== '' ? self::icon($icon) : '') . $this->h($label) . ($after !== '' ? self::icon($after) : '') . '</a>';
    }

    /** The start of a form: action, token and hidden fields. The action never keeps ?edit=. */
    private function formOpen(string $action, array $hidden = [], string $page = 'zones', string $attributes = ''): string
    {
        $out = '<form method="POST" action="' . $this->h($this->pageUrl($page, isset($hidden['zone_id']) && $page === 'records' ? ['zone' => $hidden['zone_id']] : [])) . '"'
            . ($attributes !== '' ? ' ' . $attributes : '') . '>';
        foreach (['pdns_action' => $action, 'csrf' => $this->csrfToken()] + $hidden as $name => $value) {
            $out .= '<input type="hidden" name="' . $this->h($name) . '" value="' . $this->h($value) . '">';
        }
        return $out;
    }

    private function renderOverview(): string
    {
        $id   = $this->subClientId();
        $resp = $this->cachedSubClientSummary($id);
        $can  = $resp['ok'] && $this->canChange();
        $top  = $this->nav('', $can) . $this->flashHtml() . $this->hero('globe', $this->serviceName(), '<p>Control where your website and email point.' . ($can ? ' For a small change, use Quick edit.' : '') . '</p>',
            !$resp['ok'] ? '' : ($can ? $this->panelLink() . $this->link($this->pageUrl('zones'), 'Quick edit', 'btn-default', '', 'edit')
                : $this->link($this->pageUrl('zones'), 'View domains', 'btn-primary', '', '', 'arrow')));
        if (!$resp['ok']) {
            return $top . '<div class="alert alert-warning" role="alert"><p>' . $this->h($this->apiError($resp)) . '</p>'
                . $this->link($this->pageUrl(), 'Try again', 'btn-default btn-sm', '', 'sync') . '</div>';
        }
        // RECORDS-LIMIT-01 (2.6.0): the record limit is per domain, the count is for all.
        $zones   = (int) ($resp['data']['limits']['zones'] ?? 0);
        $records = (int) ($resp['data']['limits']['records'] ?? 0);
        $used    = (int) ($resp['data']['usage']['zones'] ?? 0);
        $out     = $top . ($can ? $this->planFullHtml($used, $zones) : $this->notice('danger', self::MSG_SUSPENDED));

        // ADMIN-PAGE-01: the first page (a fixed 50) is enough for a warning.
        $list = $this->api->get('/api/v1/zones', ['sub_client_id' => $id]);
        $out .= $this->zoneProblemsHtml($list['ok'] && is_array($list['data']) ? $list['data'] : []);

        $names = $this->cachedNameservers();
        $total = (int) ($resp['data']['usage']['records'] ?? 0);
        return $out . '<div class="dnsm-cols dnsm-top dnsm-section">'
            . ($names === [] ? '' : '<section class="dnsm-panel" aria-labelledby="dnsm-connect"><div class="dnsm-ph">' . self::tile('server', true) . '<h3 id="dnsm-connect">Connect your domain</h3></div>'
                . $this->stepsHtml($names) . '<p class="dnsm-help">Does your domain use these nameservers already? Then you are done. If the page of a domain shows other nameservers, use those for that domain.</p></section>')
            . '<section class="dnsm-panel" aria-labelledby="dnsm-usage"><div class="dnsm-ph">' . self::tile('layers', true) . '<h3 id="dnsm-usage">Domains</h3></div>'
            . '<p class="dnsm-use"><strong>' . ($zones > 0 ? "{$used} of {$zones} used" : "{$used} in use") . '</strong></p>' . self::meter($used, $zones)
            . '<p class="dnsm-help">' . $total . ' DNS records in total.' . ($records > 0 ? " Up to {$records} per domain." : '') . '</p></section></div>';
    }

    /**
     * NS-STEPS-01 (2.7.1): the nameservers, with what to do first: a domain that is pointed here
     * before its records are in place takes the website and email offline.
     */
    private function stepsHtml(array $names): string
    {
        return '<ol class="dnsm-steps"><li><div>First add the records that your website and email need. Without them, both stop working after step 2.</div></li>'
            . '<li><div>At the company where you registered the domain, replace its nameservers with these:<ul class="dnsm-ns dnsm-mono">'
            . implode('', array_map(fn ($n) => '<li><span>' . $this->h($n) . '</span></li>', $names)) . '</ul></div></li>'
            . '<li><div>Wait. It can take up to two days before everyone sees the change.</div></li></ol>';
    }

    private function zoneProblemsHtml(array $zones): string
    {
        $items = '';
        foreach ($zones as $zone) {
            $state = is_array($zone) ? $this->zoneState($zone) : ['help' => ''];
            if ($state['help'] !== '') {
                $items .= '<li><div class="dnsm-grow"><strong>' . $this->h($zone['name'] ?? '') . '</strong><p class="dnsm-help">' . $this->h($state['help']) . '</p></div>' . $this->pill($state) . '</li>';
            }
        }
        return $items === '' ? '' : '<section class="dnsm-section" aria-labelledby="dnsm-issues"><div class="dnsm-head"><h3 id="dnsm-issues">These domains need attention</h3></div><ul class="dnsm-list">' . $items . '</ul></section>';
    }

    /**
     * What a domain's status means to the customer; 'help' is '' for one that is fine, and 'short'
     * goes behind the label on a phone.
     *
     * @return array{tone:string, label:string, short:string, help:string, live:bool}
     */
    private function zoneState(array $zone): array
    {
        $status = strtolower((string) ($zone['status'] ?? 'active'));
        if ($status === 'active' && self::zoneIsOnNoServer($zone)) {
            return ['tone' => 'warn', 'label' => 'Not live yet', 'short' => 'contact support', 'help' => 'It is saved, but does not work yet. Please contact support.', 'live' => false];
        }
        return match ($status) {
            'active'                  => ['tone' => 'ok', 'label' => 'Active', 'short' => '', 'help' => '', 'live' => true],
            'provisioning', 'pending' => ['tone' => 'warn', 'label' => 'Being set up', 'short' => 'a few minutes', 'help' => 'This normally takes a few minutes. If it has not finished in an hour, contact support.', 'live' => false],
            'suspended'               => ['tone' => 'warn', 'label' => 'Paused', 'short' => 'contact support', 'help' => 'You cannot change it right now. Contact support to find out why.', 'live' => false],
            'deleted'                 => ['tone' => 'mute', 'label' => 'Being removed', 'short' => '', 'help' => 'No action is needed.', 'live' => false],
            default                   => ['tone' => 'bad', 'label' => 'Needs attention', 'short' => 'contact support', 'help' => 'Contact support and give them its name.', 'live' => false],
        };
    }

    /** ZONE-NS-01 (2.6.0): a domain's own nameservers, else the service's. @return string[] */
    private function zoneNameservers(array $zone): array
    {
        $own = PanelDnsApiHb::nameList($zone['nameservers'] ?? null);
        return $own !== [] ? $own : $this->cachedNameservers();
    }

    /** The nameservers of one domain, closed; the steps are inside. */
    private function nameserverHtml(array $names): string
    {
        return $names === [] ? '' : '<details class="dnsm-nspanel"><summary>' . self::icon('server') . '<span>Nameservers</span>'
            . '<span class="dnsm-mono">' . $this->h(implode(', ', $names)) . '</span>' . self::icon('turn') . '</summary>'
            . $this->stepsHtml($names) . '<p>Does your domain use these nameservers already? Then you are done.</p></details>';
    }

    /** PLAN-FULL-01 (2.7.1): why no domain can be added, or ''. A limit of 0 is no limit. */
    private function planFullHtml(int $used, int $limit): string
    {
        if ($limit <= 0 || $used < $limit) {
            return '';
        }
        return $this->notice('info', ($limit === 1 ? 'You are using the 1 domain' : "You are using all {$limit} domains")
            . ' in your plan. To add another, delete one you no longer need, or contact support about a bigger plan.');
    }

    /** The number of domains in this customer's plan; 0 when there is no limit or it is not known. */
    private function zoneLimit(): int
    {
        $resp = $this->cachedSubClientSummary($this->subClientId());
        return $resp['ok'] ? (int) ($resp['data']['limits']['zones'] ?? 0) : 0;
    }

    private function renderZonesList(): string
    {
        $can  = $this->canChange();
        $top  = $this->nav('zones', $can) . $this->flashHtml();
        // PAGE-01: zones page at a fixed 50 (per_page is ignored); read every page.
        $resp = $this->api->getAllPages('/api/v1/zones', ['sub_client_id' => $this->subClientId()]);
        if (!$resp['ok']) {
            return $top . $this->hero('globe', 'Your domains') . $this->notice('danger', $this->apiError($resp));
        }
        $count = count($resp['data']);
        $limit = $can ? $this->zoneLimit() : 0; // without an answer, canChange() asked already
        $full  = $can ? $this->planFullHtml($count, $limit) : '';
        $add   = $this->link($this->pageUrl('zone-create'), 'Add a domain', 'btn-default', '', 'plus');
        $out   = $top . $this->hero('globe', 'Your domains', $limit > 0 ? '<div class="dnsm-use"><span class="dnsm-help">' . "{$count} of {$limit} used" . '</span>' . self::meter($count, $limit) . '</div>' : '',
            $can && $full === '' && $count > 0 ? $add : '') . ($can ? $full : $this->notice('danger', self::MSG_SUSPENDED));
        if ($count === 0) {
            return $out . '<div class="dnsm-empty">' . self::tile('globe', true) . '<p>You have no domains here yet.' . ($can ? ' Add one to start; you can then add its records.' : '') . '</p>' . ($can ? $add : '') . '</div>';
        }
        $rows = '';
        foreach ($resp['data'] as $zone) {
            $zoneId = (int) ($zone['id'] ?? 0);
            $name   = (string) ($zone['name'] ?? '');
            $state  = $this->zoneState($zone);
            $edit   = $can && ($zone['status'] ?? '') !== 'suspended';
            $open   = $this->pageUrl('records', ['zone' => $zoneId]);
            $rows  .= '<tr role="row"><td role="cell" data-label="Domain" data-plain><a class="dnsm-host" href="' . $this->h($open) . '">' . $this->h($name) . '</a></td>'
                . '<td role="cell" data-label="Status" data-plain>' . $this->pill($state) . ($state['help'] !== '' ? '<div class="dnsm-help">' . $this->h($state['help']) . '</div>' : '') . '</td>'
                . '<td role="cell" class="dnsm-actions-cell"><div class="dnsm-actions">' . $this->link($open, $edit ? 'Manage' : 'View', 'btn-default btn-sm', $name, '', 'arrow')
                . $this->link($this->pageUrl('zone-export', ['zone' => $zoneId]), 'Download', 'btn-default btn-sm', $name, 'down')
                . ($edit ? $this->link($this->pageUrl('zone-delete', ['zone' => $zoneId]), 'Delete', 'btn-sm dnsm-quiet', $name, 'trash') : '') . '</div></td></tr>';
        }
        return $out . '<table class="table dnsm-rows" role="table" aria-label="Your domains"><thead role="rowgroup"><tr role="row"><th role="columnheader" scope="col">Domain</th><th role="columnheader" scope="col">Status</th>'
            . '<th role="columnheader" scope="col" class="dnsm-actions-cell">Actions</th></tr></thead><tbody role="rowgroup">' . $rows . '</tbody></table>';
    }

    /** DELETE-ASK-01 (2.8.0): the page that asks before a domain is deleted. */
    private function renderZoneDelete(): string
    {
        $zoneId = (int) $this->input($this->get, 'zone');
        $zone   = $this->fetchOwnZone($zoneId);
        if ($zone === null) {
            $this->flash('error', self::MSG_NOT_FOUND);
            return $this->renderZonesList();
        }
        if (!$this->canChange() || ($zone['status'] ?? '') === 'suspended') {
            return $this->renderRecords(); // says why nothing can be changed
        }
        $name = (string) ($zone['name'] ?? '');
        return $this->nav('zones', true) . '<div class="dnsm-narrow dnsm-panel"><h2>Delete ' . $this->h($name) . '?</h2>'
            . $this->notice('danger', "This deletes {$name} and all its DNS records. This cannot be undone.")
            . '<p>Do you want to keep a copy? <a href="' . $this->h($this->pageUrl('zone-export', ['zone' => $zoneId])) . '">Download the records</a> first.</p>'
            . $this->formOpen('do-zone-delete', ['zone_id' => $zoneId], 'zones') . $this->deleteOrKeep('Delete domain', $this->pageUrl('zones'));
    }

    /** DELETE-ASK-01 (2.8.0): the same for one record. */
    private function renderRecordDelete(): string
    {
        $zoneId = (int) $this->input($this->get, 'zone');
        $zone   = $this->fetchOwnZone($zoneId);
        if ($zone === null) {
            $this->flash('error', self::MSG_NOT_FOUND);
            return $this->renderZonesList();
        }
        if (!$this->canChange() || ($zone['status'] ?? '') === 'suspended' || ($zone['kind'] ?? 'primary') === 'secondary') {
            return $this->renderRecords(); // says why nothing can be changed
        }
        $id  = (int) $this->input($this->get, 'record');
        $rec = $this->findRecord($zoneId, $id);
        if ($rec === null || self::recordLock($rec) !== '') {
            $this->flash('error', $rec === null ? self::MSG_NOT_FOUND : self::MSG_LOCKED);
            return $this->renderRecords();
        }
        $type = strtoupper((string) ($rec['type'] ?? ''));
        return $this->nav('zones', true) . '<div class="dnsm-narrow dnsm-panel"><h2>Delete this ' . $this->h($type) . ' record?</h2>'
            . '<p>' . $this->h(self::fullName((string) ($rec['name'] ?? ''), (string) ($zone['name'] ?? ''))) . ' has this ' . $this->h($type) . ' record:</p>'
            . '<div class="dnsm-one">' . $this->typeHtml($type) . '<div class="dnsm-code dnsm-mono">' . $this->h($rec['content'] ?? '') . '</div></div>'
            . $this->notice('warning', 'This cannot be undone.')
            . $this->formOpen('do-record-delete', ['zone_id' => $zoneId, 'record_id' => $id], 'records') . $this->deleteOrKeep('Delete record', $this->pageUrl('records', ['zone' => $zoneId]));
    }

    private function deleteOrKeep(string $delete, string $back): string
    {
        return '<div class="dnsm-actions dnsm-submit"><button type="submit" class="btn btn-danger">' . $delete . '</button>' . $this->link($back, 'Keep it', 'btn-default') . '</div></form></div>';
    }

    private function typeHtml(string $type): string
    {
        return '<span class="dnsm-type" data-t="' . $this->h($type) . '">' . $this->h($type) . '</span>';
    }

    /** The records of one domain, with the forms and DNSSEC. */
    private function renderRecords(): string
    {
        $zoneId = (int) $this->input($this->get, 'zone');
        $zone   = $this->fetchOwnZone($zoneId);
        if ($zone === null) {
            $this->flash('error', self::MSG_NOT_FOUND);
            return $this->renderZonesList();
        }
        $state   = $this->zoneState($zone);
        $active  = $this->canChange();
        $can     = $active && ($zone['status'] ?? '') !== 'suspended';
        $canEdit = $can && ($zone['kind'] ?? 'primary') !== 'secondary';
        $name    = (string) ($zone['name'] ?? '');
        $top     = $this->nav('zones', $active, $zoneId) . $this->flashHtml();
        $actions = '<div class="dnsm-actions">' . $this->link($this->pageUrl('zone-export', ['zone' => $zoneId]), 'Download records', 'btn-default btn-sm', 'of ' . $name, 'down')
            . ($canEdit ? $this->link($this->pageUrl('zone-import', ['zone' => $zoneId]), 'Import', 'btn-default btn-sm', 'into ' . $name, 'up') : '')
            . ($can ? $this->link($this->pageUrl('zone-delete', ['zone' => $zoneId]), 'Delete domain', 'btn-sm dnsm-quiet', $name, 'trash') : '') . '</div>';
        // PHONE-FIRST-01 (2.8.0): on a phone these are behind More, beside "Add a record".
        $out     = '<div class="dnsm-hero dnsm-hero-z"><div class="dnsm-hero-top">' . self::tile('globe') . '<div class="dnsm-hero-text"><div class="dnsm-title"><h2>' . $this->h($name) . '</h2>' . $this->pill($state) . '</div></div></div>'
            . '<div class="dnsm-desk">' . $actions . '</div></div>';
        if ($state['help'] !== '') {
            $out .= $this->lineNotice('warning', $state['label'] . ($state['live'] || $state['tone'] === 'mute' ? '' : ': ' . $state['short']), $state['label'] . '. ' . $state['help']);
        } elseif (!$can) {
            $out .= $this->lineNotice('danger', 'Suspended: contact support', self::MSG_SUSPENDED);
        } elseif (!$canEdit) {
            $out .= $this->lineNotice('info', 'Copied from another server: view only', 'The records of this domain are copied from another server, so they cannot be changed here.');
        }
        $out .= $this->nameserverHtml($this->zoneNameservers($zone));

        // PAGE-01: records honour per_page (1-500); read every page.
        $records = $this->api->getAllPages("/api/v1/zones/{$zoneId}/records", ['per_page' => 500]);
        if (!$records['ok']) {
            return $top . $this->refusedHtml() . $out . $this->notice('danger', $this->apiError($records)) . '<div class="dnsm-phone">' . $actions . '</div>';
        }
        // One form above the list: for a new record, or for the one that is being changed.
        $edit   = null;
        $editId = (int) $this->input($this->get, 'edit');
        foreach ($records['data'] as $rec) {
            if ($canEdit && $editId > 0 && (int) ($rec['id'] ?? 0) === $editId && self::recordLock($rec) === '') {
                $edit = $rec;
            }
        }
        $typed = $this->typed['record-' . ($edit === null ? 'new' : (int) $edit['id'])] ?? [];
        $count = count($records['data']);
        $limit = $active ? (int) ($this->cachedSubClientSummary($this->subClientId())['data']['limits']['records'] ?? 0) : 0;
        $form  = !$canEdit ? '' : '<details' . ($edit !== null || $typed !== [] || $count === 0 ? ' open' : '') . '><summary>' . self::icon($edit !== null ? 'edit' : 'plus') . '<h3>' . ($edit !== null ? 'Edit this record' : 'Add a record') . '</h3></summary>'
            . $this->recordFormHtml($zoneId, $edit, $typed) . '</details>';
        $out .= '<section class="dnsm-add" aria-labelledby="dnsm-records-title"><div class="dnsm-head"><h2 id="dnsm-records-title">Records</h2>'
            . '<p class="dnsm-help dnsm-num">' . ($limit > 0 ? "{$count} of {$limit} used" : $count) . '</p></div>' . $form
            . '<details class="dnsm-more dnsm-phone"><summary>More' . self::icon('turn') . '</summary>' . $actions . '</details><div class="dnsm-wide">' . $this->recordsTableHtml($zoneId, $name, $records['data'], $canEdit) . '</div></section>';
        return $top . $this->refusedHtml() . $out . $this->dnssecHtml($zoneId, $can);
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
        return $this->notice('danger', $this->refusedShown
            ? 'Nothing was saved yet. The form below says what to correct.'
            : implode(' ', array_column($this->refused, 'text')));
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

    private function recordsTableHtml(int $zoneId, string $zoneName, array $records, bool $canEdit): string
    {
        if ($records === []) {
            return '<div class="dnsm-empty">' . self::tile('list', true) . '<p>This domain has no records yet.' . ($canEdit ? ' Add the ones your website and email need.' : '') . '</p></div>';
        }
        $rows = '';
        foreach ($records as $rec) {
            $id    = (int) ($rec['id'] ?? 0);
            $lock  = $canEdit ? self::recordLock($rec) : ''; // RECORD-LOCK-01 (2.6.0): a locked record has no buttons.
            $type  = strtoupper((string) ($rec['type'] ?? ''));
            $full  = self::fullName((string) ($rec['name'] ?? ''), $zoneName);
            $about = "{$type} record of {$full}";
            $host  = $full === $zoneName ? '<span class="dnsm-host">' . $this->h($zoneName) . '</span>'
                : '<span class="dnsm-host">' . $this->h(substr($full, 0, -strlen($zoneName) - 1)) . '</span><wbr><span class="dnsm-dim">.' . $this->h($zoneName) . '</span>';
            $more  = array_filter([(string) ($rec['priority'] ?? '') !== '' ? 'Priority ' . $rec['priority'] : '', !in_array((int) ($rec['ttl'] ?? 0), [0, self::TTL_DEFAULT], true) ? 'TTL ' . (int) $rec['ttl'] . ' seconds' : '']);
            $rows .= '<tr role="row"><td role="cell" data-label="Type" data-plain class="dnsm-c1">' . $this->typeHtml($type) . '</td>'
                . '<td role="cell" data-label="Name" data-plain class="dnsm-mono dnsm-c2">' . $host . '</td>'
                . '<td role="cell" data-label="Value" data-plain' . ($lock !== '' ? ' colspan="2"' : '') . '><div class="dnsm-to">' . self::icon('arrow') . '<div><span class="dnsm-mono">' . $this->h($rec['content'] ?? '') . '</span>'
                . ($more !== [] ? '<div class="dnsm-help">' . $this->h(implode(', ', $more)) . '</div>' : '')
                . ($lock !== '' ? '<div class="dnsm-help dnsm-lock">' . self::icon('lock') . '<span>' . $this->h($lock) . '</span></div>' : '') . '</div></div></td>'
                . (!$canEdit || $lock !== '' ? '' : '<td role="cell" class="dnsm-actions-cell"><div class="dnsm-actions">'
                    . $this->link($this->pageUrl('records', ['zone' => $zoneId, 'edit' => $id]), 'Edit', 'btn-default btn-sm', $about, 'edit')
                    . $this->link($this->pageUrl('record-delete', ['zone' => $zoneId, 'record' => $id]), 'Delete', 'btn-sm dnsm-quiet', $about, 'trash') . '</div></td>') . '</tr>';
        }
        return '<table class="table dnsm-rec" role="table" aria-labelledby="dnsm-records-title"><thead role="rowgroup"><tr role="row"><th role="columnheader" scope="col" class="dnsm-w-type">Type</th>'
            . '<th role="columnheader" scope="col" class="dnsm-w-name">Name</th><th role="columnheader" scope="col">Value</th>' . ($canEdit ? '<th role="columnheader" scope="col" class="dnsm-actions-cell">Actions</th>' : '') . '</tr></thead>'
            . '<tbody role="rowgroup">' . $rows . '</tbody></table>';
    }

    /**
     * The form for a new record ($rec null) or an existing one. FORM-KEEP-01: $typed is what
     * the customer entered when it was refused, and wins over the stored values.
     */
    private function recordFormHtml(int $zoneId, ?array $rec, array $typed): string
    {
        $key     = $rec === null ? 'new' : (string) (int) ($rec['id'] ?? 0);
        $error   = $this->refused['record-' . $key] ?? null;
        $value   = fn (string $name, $default): string => (string) ($typed[$name] ?? $rec[$name] ?? $default);
        $stored  = strtoupper((string) ($rec['type'] ?? ''));
        $current = strtoupper($value('type', 'A'));
        $known   = $rec === null || isset(self::RECORD_TYPES[$stored]);
        $current = isset(self::RECORD_TYPES[$current]) ? $current : 'A';

        // FORM-ERROR-01 (2.7.1): the field that is wrong says so and gets the cursor, so a phone
        // scrolls to it.
        $state = function (string $name, string $hint = '') use ($error, $key): string {
            $wrong = $error !== null && $error['field'] === $name;
            $ids   = trim(($wrong ? "pdns-error-{$key} " : '') . $hint);
            return ($wrong ? ' aria-invalid="true" autofocus' : '') . ($ids !== '' ? ' aria-describedby="' . $ids . '"' : '');
        };
        $field = fn (string $label, string $html, string $help = '', string $class = ''): string =>
            '<div' . ($class !== '' ? ' class="' . $class . '"' : '') . '><label>' . $this->h($label) . $html . '</label>' . $help . '</div>';
        $text  = fn (string $name, $default, string $more, string $hint = ''): string =>
            '<input name="' . $name . '" value="' . $this->h($value($name, $default)) . '" class="form-control" autocomplete="off" ' . $more . $state($name, $hint) . '>';

        if (!$known) {
            // RECORD-LOCK-01: the form does not know this type, so it cannot be changed.
            $type = '<input type="text" value="' . $this->h($stored) . '" class="form-control" disabled>';
        } else {
            // RECORD-HELP-01 (2.7.1): each type says what it is for, the usual ones first.
            $type = '<select name="type" class="form-control"' . $state('type') . '>';
            foreach (['Most used' => true, 'Advanced' => false] as $group => $common) {
                $type .= '<optgroup label="' . $group . '">';
                foreach (self::RECORD_TYPES as $name => $example) {
                    if (in_array($name, self::COMMON_TYPES, true) === $common) {
                        $type .= '<option value="' . $name . '" data-example="' . $this->h($example) . '"' . (in_array($name, self::PRIORITY_TYPES, true) ? ' data-priority="1"' : '')
                            . ($name === $current ? ' selected' : '') . '>' . $this->h($name . ': ' . self::RECORD_USES[$name]) . '</option>';
                    }
                }
                $type .= '</optgroup>';
            }
            $type .= '</select>';
        }
        $hint = $known ? '<p class="dnsm-help">Example: <span class="dnsm-mono" id="pdns-hint-' . $key . '">' . $this->h(self::RECORD_TYPES[$current]) . '</span></p>' : '';
        $ttl  = $value('ttl', self::TTL_DEFAULT);

        return $this->formOpen(
            $rec === null ? 'do-record-create' : 'do-record-update',
            ['zone_id' => $zoneId] + ($rec === null ? [] : ['record_id' => (int) ($rec['id'] ?? 0)]),
            'records',
            'id="pdns-record-' . $key . '"'
        )
            . ($error !== null ? '<div class="alert alert-danger" role="alert" id="pdns-error-' . $key . '">' . $this->h($error['text']) . '</div>' : '')
            . '<div class="dnsm-fields">'
            . $field('Type', $type)
            . $field('Name', $text('name', '@', 'type="text" maxlength="253" required autocapitalize="none" spellcheck="false"', "pdns-at-{$key}"), '<p class="dnsm-help" id="pdns-at-' . $key . '">@ is the domain itself</p>')
            . $field('Value', $text('content', '', 'type="text" maxlength="4096" required autocapitalize="none" spellcheck="false"', $known ? "pdns-hint-{$key}" : ''), $hint)
            . $field('Priority', $text('priority', '', 'type="number" min="0" max="65535"', "pdns-prio-{$key}"), '<p class="dnsm-help" id="pdns-prio-' . $key . '">Only for MX and SRV</p>', 'pdns-priority')
            . '</div>'
            // Opens by itself when the browser refuses the number in it.
            . '<details' . ($ttl !== (string) self::TTL_DEFAULT ? ' open' : '') . '><summary>' . self::icon('turn') . 'How long others remember it (TTL)</summary><div class="dnsm-narrow">'
            . $field('TTL in seconds. 3600 (one hour) is right for most records.', $text('ttl', self::TTL_DEFAULT, 'type="number" min="60" max="86400" oninvalid="this.closest(\'details\').open=true"'))
            . '</div></details><div class="dnsm-actions dnsm-submit">'
            . '<button type="submit" class="btn btn-primary">' . ($rec === null ? 'Add record' : 'Save record') . '</button>'
            . ($rec === null ? '' : $this->link($this->pageUrl('records', ['zone' => $zoneId]), 'Cancel', 'btn-default'))
            . '</div></form>' . $this->sawRefusal($error !== null);
    }

    /** Remembers that a form on this page shows its own error. */
    private function sawRefusal(bool $shown): string
    {
        $this->refusedShown = $this->refusedShown || $shown;
        return '';
    }

    /** DNSSEC-01: signing state and DS records; nothing when the domain has no DNSSEC. */
    private function dnssecHtml(int $zoneId, bool $can): string
    {
        $resp = $this->api->get("/api/v1/zones/{$zoneId}/dnssec");
        if (!$resp['ok'] || !is_array($resp['data'])) {
            return '';
        }
        $on      = !empty($resp['data']['enabled']);
        $pending = $on && !empty($resp['data']['disable_pending']);
        $out     = '<section class="dnsm-section dnsm-panel" aria-labelledby="dnsm-dnssec-title"><div class="dnsm-ph">' . self::tile('shield', true) . '<h3 id="dnsm-dnssec-title">DNSSEC</h3>'
            . $this->pill($pending ? ['tone' => 'warn', 'label' => 'Switching off'] : ($on ? ['tone' => 'ok', 'label' => 'On'] : ['tone' => 'mute', 'label' => 'Off'])) . '</div>';
        if ($pending) {
            return $out . $this->notice('info', self::MSG_DNSSEC_PENDING) . '</section>';
        }
        $ds = array_filter(is_array($resp['data']['ds_records'] ?? null) ? $resp['data']['ds_records'] : [], 'is_string');
        if ($on && $ds !== []) {
            $out .= '<p>Your domain registrar needs this DS record:</p>' . implode('', array_map(fn ($line) => '<div class="dnsm-code dnsm-mono">' . $this->h($line) . '</div>', $ds));
        }
        $form = $this->formOpen('do-dnssec-toggle', ['zone_id' => $zoneId, 'enable' => $on ? '0' : '1'], 'records');
        if ($can && $on) {
            // DNSSEC-OFF-01 (2.6.0): with the DS record still at the registrar, a domain without
            // DNSSEC stops working for many visitors.
            $out .= '<details' . (isset($this->typed['dnssec-off']) ? ' open' : '') . '><summary>' . self::icon('turn') . 'Switch DNSSEC off</summary><p><strong>Before you switch it off:</strong> remove the DS record at your registrar and wait two days. Otherwise your domain can stop working.</p>' . $form
                . '<label class="dnsm-check"><input type="checkbox" name="ds_removed" value="1" required><span>I removed the DS record at my registrar.</span></label><div class="dnsm-actions dnsm-submit"><button type="submit" class="btn btn-danger">Switch DNSSEC off</button></div></form></details>';
        } elseif ($can) {
            $out .= '<p>It protects visitors against forged DNS answers. Your domain works without it.</p>'
                . '<p><strong>Switching it on takes two steps:</strong> after you click, this page shows a DS record. Give that to the company where you registered the domain. Until then, nothing changes for visitors.</p>'
                . $form . '<button type="submit" class="btn btn-default">Switch DNSSEC on</button></form>';
        }
        return $out . '</section>';
    }

    const MSG_DNSSEC_PENDING = 'Waiting for your registrar. DNSSEC switches off by itself once the DS record is gone there. This can take a day or two.';

    /** PICK-DOMAIN-01 (2.6.0): add one of the client's own domains, or type one if allowed. */
    private function renderZoneCreate(): string
    {
        $can    = $this->canChange();
        $typed  = $this->typed['zone'] ?? [];
        $top    = $this->nav('zones', $can) . $this->flashHtml();
        $title  = 'Add a domain';
        if (!$can) {
            return $top . $this->hero('globe', $title) . $this->notice('danger', self::MSG_SUSPENDED);
        }
        $limits = $this->cachedSubClientSummary($this->subClientId());
        $full   = $this->planFullHtml((int) ($limits['data']['usage']['zones'] ?? 0), $this->zoneLimit());
        if ($full !== '') {
            return $top . $this->hero('globe', $title) . $full;
        }
        $any    = $this->optionOn('option14');
        $all    = $this->ownDomains() ?? [];
        // A domain that is here already is not offered. When the list cannot be read, all are.
        $zones  = $all === [] ? [] : $this->api->getAllPages('/api/v1/zones', ['sub_client_id' => $this->subClientId()])['data'];
        $own    = array_values(array_diff($all, array_map('strtolower', array_filter(array_column($zones, 'name'), 'is_string'))));
        if (!$any && $own === []) {
            return $top . $this->hero('globe', $title) . $this->notice('info', $all === [] ? self::MSG_NO_DOMAINS : 'All your active domains are here already.');
        }
        $out    = $top . $this->hero('globe', $title, $own !== [] ? '<p>Choose one of your domains.</p>' : '');
        if ($own !== []) {
            $out .= '<ul class="dnsm-list">';
            foreach ($own as $domain) {
                $out .= '<li><span class="dnsm-grow dnsm-host">' . $this->h($domain) . '</span>' . $this->formOpen('do-zone-create', ['domain' => $domain], 'zones')
                    . '<button type="submit" class="btn btn-default btn-sm" aria-label="' . $this->h("Add {$domain}") . '">' . self::icon('plus') . 'Add</button></form></li>';
            }
            $out .= '</ul>';
        }
        if ($any) {
            $out .= '<section class="dnsm-narrow dnsm-panel">' . $this->formOpen('do-zone-create', [], 'zones')
                . '<div class="form-group"><label for="pdns-name">' . ($own === [] ? 'Domain' : 'Another domain') . '</label><input id="pdns-name" type="text" name="name" value="' . $this->h($typed['name'] ?? '') . '" class="form-control" autocomplete="off" autocapitalize="none" spellcheck="false" required aria-describedby="pdns-name-help"' . (($typed['name'] ?? '') !== '' ? ' aria-invalid="true"' : '') . '>'
                . '<p class="dnsm-help" id="pdns-name-help">Example: <span class="dnsm-mono">example.com</span></p></div><div class="dnsm-actions dnsm-submit"><button type="submit" class="btn btn-primary">Add domain</button></div></form></section>';
        }
        return $out;
    }

    private function renderZoneImport(): string
    {
        $can = $this->canChange();
        $out = $this->nav('zone-import', $can) . $this->flashHtml() . $this->hero('up', 'Import a zone file');
        if (!$can) {
            return $out . $this->notice('danger', self::MSG_SUSPENDED);
        }
        // PAGE-01: every page, so a domain after the 50th can be picked.
        $resp = $this->api->getAllPages('/api/v1/zones', ['sub_client_id' => $this->subClientId()]);
        if (!$resp['ok']) {
            return $out . $this->notice('danger', $this->apiError($resp));
        }
        if ($resp['data'] === []) {
            return $out . $this->notice('info', 'You have no domains here yet. Add one first.');
        }
        // IMPORT-LIST-01 (2.8.1): only domains whose records can be changed here.
        $zones = array_filter($resp['data'], self::takesImport(...));
        if ($zones === []) {
            return $out . $this->notice('info', 'None of your domains can take a file right now. ' . self::MSG_NO_IMPORT);
        }
        $typed   = $this->typed['import'] ?? [];
        $chosen  = (string) ($typed['zone_id'] ?? $this->input($this->get, 'zone'));
        $copy    = 'choose Download next to the domain in <a href="' . $this->h($this->pageUrl('zones')) . '">your domains</a>.';
        $hidden  = count($zones) < count($resp['data']);
        $options = '<option value="">Choose a domain</option>';
        foreach ($zones as $zone) {
            $id       = (string) ($zone['id'] ?? '');
            $options .= '<option value="' . $this->h($id) . '"' . ($id === $chosen ? ' selected' : '') . '>' . $this->h($zone['name'] ?? '') . '</option>';
            $copy     = $id === $chosen ? '<a href="' . $this->h($this->pageUrl('zone-export', ['zone' => $id])) . '">Download the records of ' . $this->h($zone['name'] ?? '') . '</a>.' : $copy;
        }
        return $out . $this->formOpen('do-zone-import', [], 'zones')
            // IMPORT-CONFIRM-01 (2.7.1): PanelDNS replaces the records the domain has.
            . '<div class="alert alert-warning"><p><strong>An import replaces the records the domain has now.</strong></p><p>Records that are not in the file can be lost, and your website or email with them. Save a copy first: ' . $copy . '</p></div>'
            . '<div class="form-group dnsm-narrow"><label for="pdns-zone">Domain</label><select id="pdns-zone" name="zone_id" class="form-control" required' . ($hidden ? ' aria-describedby="pdns-zone-help"' : '') . '>' . $options . '</select>'
            . ($hidden ? '<p class="dnsm-help" id="pdns-zone-help">' . self::MSG_NO_IMPORT . '</p>' : '') . '</div>'
            . '<div class="form-group"><label for="pdns-bind">Zone file (BIND format)</label><textarea id="pdns-bind" name="bind" class="form-control dnsm-mono" rows="10" maxlength="' . self::IMPORT_MAX_CHARS . '" required autocapitalize="none" spellcheck="false" aria-describedby="pdns-bind-help">'
            . $this->h($typed['bind'] ?? '') . '</textarea><p class="dnsm-help" id="pdns-bind-help">Up to 51,200 characters.</p></div>'
            . '<label class="dnsm-check"><input type="checkbox" name="replace_ok" value="1" required><span>The file has every record I want to keep.</span></label>'
            . '<div class="dnsm-actions dnsm-submit"><button type="submit" class="btn btn-primary">Import</button></div></form>';
    }

    /** IMPORT-LIST-01: which domains the import page leaves out. */
    const MSG_NO_IMPORT = 'Paused domains, and domains whose records are copied from another server, are not listed.';

    /** IMPORT-LIST-01: PanelDNS refuses a file for a paused domain and for a copied one. */
    private static function takesImport(array $zone): bool
    {
        return ($zone['status'] ?? '') !== 'suspended' && ($zone['kind'] ?? 'primary') !== 'secondary';
    }

    /** The page behind "Open DNS control panel": forwards to a fresh sign-in link. */
    private function renderSignIn(): string
    {
        if (!$this->canChange()) {
            $this->flash('error', self::MSG_NO_LOGIN);
            return $this->renderOverview();
        }
        $zone = (int) $this->input($this->get, 'zone');
        $url  = $this->loginUrl($zone, $reason);
        if ($url === null && $reason === 'zone_not_of_sub_client') {
            // Deleted or moved since the page was made, or never this customer's.
            $this->flash('error', self::MSG_NOT_FOUND);
            return $this->renderZonesList();
        }
        if ($url === null) {
            // PANEL-FIRST-01 (2.8.0): the way on is Quick edit. That page checks whose domain it is.
            return $this->nav('zones', false) . '<div class="alert alert-danger" role="alert" tabindex="-1" data-dnsm-message><p>' . $this->h(self::MSG_NO_LOGIN) . '</p><p>You can also make your change here, with Quick edit.</p><div class="dnsm-actions">'
                . $this->link($zone > 0 ? $this->pageUrl('records', ['zone' => $zone]) : $this->pageUrl('zones'), 'Quick edit', 'btn-default', '', 'edit')
                . $this->link($this->pageUrl('sso', $zone > 0 ? ['zone' => $zone] : []), 'Try again', 'btn-default', '', 'sync') . '</div></div>';
        }
        return '<h2>Opening your DNS control panel</h2><p role="status">You are signed in automatically.</p>'
            . '<p>' . $this->link($url, 'Continue', 'btn-primary') . '</p><script>window.location.href=' . self::jsString($url) . ';</script>';
    }

    // ── Changes ───────────────────────────────────────────────────────────────

    const MSG_NOT_FOUND = 'We could not find that. It may have been deleted already.';

    /** ZONE-OWN-03: what a customer sees when a domain name is taken. */
    const MSG_UNAVAILABLE = 'This domain name is unavailable.';

    /** DOMAIN-OWN-01: when no domain can be offered. */
    const MSG_NO_DOMAINS = 'You have no active domain to add. Register or transfer a domain with us first, or contact support.';

    /** After an accepted change: a new token (FIX-M5), and no edit form or typed text left. */
    private function changed(string $kind, string $message): void
    {
        $this->rotateCsrf();
        unset($this->get['edit']);
        $this->typed = [];
        // The number of domains can be different now.
        unset(self::$summaryCache[$this->api->identityHash() . ':' . $this->subClientId()]);
        $this->flash($kind, $message);
    }

    const RECORD_FIELDS = ['name', 'type', 'content', 'ttl', 'priority'];

    /** FORM-ERROR-01 (2.7.1): a mistake in one field of a record form. */
    private static function wrong(string $field, string $why): \InvalidArgumentException
    {
        return new \InvalidArgumentException($why, 1 + (int) array_search($field, self::RECORD_FIELDS, true));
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
        return (string) (array_values(array_intersect(self::RECORD_FIELDS, $named))[0] ?? '');
    }

    /** APPROVAL-01 (2.6.0): PanelDNS answers 202 when a person has to approve the change. */
    private function recordChanged(array $resp, string $done): void
    {
        (int) $resp['status'] === 202
            ? $this->changed('warning', 'Your change was sent for approval. It goes live once it is approved.')
            : $this->changed('success', $done);
    }

    private function doZoneCreate(): string
    {
        $chosen = $this->input($this->post, 'domain');
        $typed  = $this->input($this->post, 'name');
        $this->typed['zone'] = ['name' => $typed];
        $refuse = function (string $why): string {
            $this->flash('error', $why);
            return $this->renderZoneCreate();
        };

        $entered = $chosen !== '' ? $chosen : $typed;
        if ($entered === '') {
            return $refuse('Choose or enter a domain.');
        }
        $name = self::cleanDomain($entered);
        if ($name === null) {
            return $refuse('That is not a valid domain name. Enter it like example.com.');
        }
        // DOMAIN-OWN-01: whatever the form offered, the name is checked again here.
        if (!$this->optionOn('option14')) {
            $own = $this->ownDomains();
            if ($own === null) {
                $this->staffLog('a customer of service #' . $this->serviceId() . ' could not add a domain: the client\'s domains cannot be read, and the product does not allow others');
            }
            if (!in_array($name, $own ?? [], true)) {
                return $refuse('You can only add a domain that is active in your account.');
            }
        }

        $resp = $this->createZone($name);
        if (!$resp['ok']) {
            return $refuse($this->zoneCreateError($resp, $name));
        }
        if (!$resp['live']) {
            // ZONE-SERVER-01: never say it works when nothing answers for it.
            $this->changed('warning', "{$name} was saved, but is not live yet. Please contact support.");
        } elseif ($resp['record_problems'] !== []) {
            $this->changed('warning', "{$name} was added, but not all of its standard records were. Please check its records.");
        } else {
            $this->changed('success', "{$name} was added.");
        }
        return $this->renderZonesList();
    }

    /**
     * ZONE-OWN-03: a 409 (which can be another customer's domain) or a 422 about the name
     * being taken shows only MSG_UNAVAILABLE, so the customer learns nothing about who holds
     * it. The detail goes to the log.
     */
    private function zoneCreateError(array $resp, string $name): string
    {
        $status = (int) ($resp['status'] ?? 0);
        if ($status === 409 || ($status === 422 && self::isNameConflict($resp))) {
            $this->staffLog("{$name} refused for service #" . $this->serviceId() . " (HTTP {$status}): " . ($resp['error'] ?? ''));
            return self::MSG_UNAVAILABLE;
        }
        return $this->apiError($resp);
    }

    /**
     * A 422 that refuses the name because it is taken or overlaps another domain: a
     * validation error on `name`, or wording such as "already exists" or "unavailable". The
     * name's format is checked before the request, so a `name` error here is a conflict.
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

    private function doZoneImport(): string
    {
        $zoneId = (int) $this->input($this->post, 'zone_id');
        $text   = $this->input($this->post, 'bind');
        $refuse = function (string $why) use ($zoneId): string {
            $this->typed['import']['zone_id'] = (string) $zoneId;
            $this->flash('error', $why);
            return $this->renderZoneImport();
        };
        // SEC-H9: ownership before anything is done with the text.
        $zone = $this->fetchOwnZone($zoneId);
        if ($zone === null) {
            return $refuse($zoneId > 0 ? self::MSG_NOT_FOUND : 'Choose a domain.');
        }
        if (!self::takesImport($zone)) {
            $this->typed['import'] = ['bind' => $text];
            return $refuse('A file cannot be imported into this domain right now, because it is paused or copied from another server. Nothing was imported.');
        }
        if ($text === '') {
            return $refuse('Paste the text of your zone file.');
        }
        // IMPORT-API-01: PanelDNS accepts at most IMPORT_MAX_CHARS characters.
        if (mb_strlen($text, 'UTF-8') > self::IMPORT_MAX_CHARS) {
            return $refuse('That zone file is too long. It can have up to 51,200 characters.');
        }
        $this->typed['import'] = ['bind' => $text];
        if ($this->input($this->post, 'replace_ok') !== '1') {
            return $refuse('Tick the box to confirm that the file has every record you want to keep. Nothing was imported.');
        }

        $resp = $this->api->post("/api/v1/zones/{$zoneId}/import", ['zone_file' => $text]);
        if (!$resp['ok']) {
            return $refuse($this->apiError($resp));
        }
        $this->changed('success', 'The zone file was imported.');
        $this->get['zone'] = (string) $zoneId;
        return $this->renderRecords();
    }

    private function doZoneDelete(): string
    {
        $zoneId = (int) $this->input($this->post, 'zone_id');
        if ($this->fetchOwnZone($zoneId) === null) {
            $this->flash('error', self::MSG_NOT_FOUND);
            return $this->renderZonesList();
        }
        $resp = $this->api->delete("/api/v1/zones/{$zoneId}");
        if (!$resp['ok']) {
            $this->flash('error', $this->apiError($resp));
        } elseif ($resp['warning'] !== null) {
            // DELETE-WARN-01: deleted, but its DNS server refused; PanelDNS tries again nightly.
            $this->staffLog("domain #{$zoneId} deleted with a warning: " . $resp['warning']);
            $this->changed('warning', 'The domain was deleted, but it can take up to a day until it stops answering.');
        } else {
            $this->changed('success', 'The domain was deleted.');
        }
        return $this->renderZonesList();
    }

    private function doRecordCreate(): string
    {
        $zoneId = (int) $this->input($this->post, 'zone_id');
        if ($this->fetchOwnZone($zoneId) === null) {
            $this->flash('error', self::MSG_NOT_FOUND);
            return $this->renderZonesList();
        }
        $this->get = ['zone' => (string) $zoneId];
        $typed     = $this->typedRecord();
        $this->typed['record-new'] = $typed;
        try {
            $resp = $this->api->post("/api/v1/zones/{$zoneId}/records", self::recordPayload($typed));
            $resp['ok'] ? $this->recordChanged($resp, 'The record was added.') : $this->refuseRecord('new', $this->apiError($resp), self::refusedField($resp));
        } catch (\InvalidArgumentException $e) {
            $this->refuseRecord('new', $e->getMessage(), self::RECORD_FIELDS[$e->getCode() - 1] ?? '');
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
        try {
            if (self::recordLock($rec) !== '') {
                throw new \InvalidArgumentException(self::MSG_LOCKED);
            }
            $resp = $this->api->patch("/api/v1/zones/{$zoneId}/records/{$id}", self::recordPayload($typed, (string) ($rec['type'] ?? '')));
            $resp['ok'] ? $this->recordChanged($resp, 'The record was saved.') : $this->refuseRecord((string) $id, $this->apiError($resp), self::refusedField($resp));
        } catch (\InvalidArgumentException $e) {
            $this->refuseRecord((string) $id, $e->getMessage(), self::RECORD_FIELDS[$e->getCode() - 1] ?? '');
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
        if (self::recordLock($rec) !== '') {
            $this->flash('error', self::MSG_LOCKED);
            return $this->renderRecords();
        }
        $resp = $this->api->delete("/api/v1/zones/{$zoneId}/records/" . (int) $rec['id']);
        $resp['ok'] ? $this->recordChanged($resp, 'The record was deleted.') : $this->flash('error', $this->apiError($resp));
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
            $this->flash('error', self::MSG_NOT_FOUND);
        }
        return [$zoneId, $rec];
    }

    /** One record of a domain whose ownership was checked before, or null. */
    private function findRecord(int $zoneId, int $id): ?array
    {
        $resp = $id > 0 ? $this->api->get("/api/v1/zones/{$zoneId}/records/{$id}") : ['ok' => false];
        return $resp['ok'] && is_array($resp['data']) && (int) ($resp['data']['id'] ?? 0) === $id ? $resp['data'] : null;
    }

    private function doDnssecToggle(): string
    {
        $zoneId = (int) $this->input($this->post, 'zone_id');
        if ($this->fetchOwnZone($zoneId) === null) {
            $this->flash('error', self::MSG_NOT_FOUND);
            return $this->renderZonesList();
        }
        $this->get = ['zone' => (string) $zoneId];
        $enable    = $this->input($this->post, 'enable') === '1';
        if (!$enable && $this->input($this->post, 'ds_removed') !== '1') {
            $this->flash('error', 'Remove the DS record at your registrar first, then tick the box to confirm. DNSSEC is still on.');
            $this->typed['dnssec-off'] = []; // the box is behind a summary: open it
            return $this->renderRecords();
        }

        $resp = $this->api->post("/api/v1/zones/{$zoneId}/dnssec", ['enable' => $enable]);
        if (!$resp['ok']) {
            $this->flash('error', $this->apiError($resp));
        } elseif ($enable) {
            $this->changed('success', 'DNSSEC is on. To finish, give the DS record below to your registrar.');
        } elseif (!empty($resp['data']['disable_pending']) || !empty($resp['data']['enabled'])) {
            // DNSSEC-OFF-01: it stays signed until the registrar has dropped the DS record.
            $this->changed('warning', self::MSG_DNSSEC_PENDING);
        } else {
            $this->changed('success', 'DNSSEC is off.');
        }
        return $this->renderRecords();
    }

    /** EXPORT-01: the zone file as a download; a page with a message when that fails. */
    private function doZoneExport(): string
    {
        $file = $this->zoneFile((int) $this->input($this->get, 'zone'));
        if ($file === null) {
            $this->flash('error', 'This domain cannot be exported right now. Please try again, or contact support.');
            return $this->renderZonesList();
        }
        return $this->sendFile($file['name'], $file['text']);
    }

    /** @return array{name:string, text:string}|null this account's domain as a zone file */
    private function zoneFile(int $zoneId): ?array
    {
        $zone = $this->fetchOwnZone($zoneId);
        if ($zone === null) {
            return null;
        }
        // The answer is text, not JSON, so `ok` says nothing here.
        $resp = $this->api->get("/api/v1/zones/{$zoneId}/export");
        if ((int) $resp['status'] !== 200 || trim($resp['raw_body']) === '' || str_starts_with(ltrim($resp['raw_body']), '{')) {
            $this->staffLog("export of domain #{$zoneId} failed: " . ($resp['error'] ?? 'no zone file in the answer') . ' (HTTP ' . (int) $resp['status'] . ')');
            return null;
        }
        return [
            'name' => preg_replace('/[^a-z0-9._-]/i', '_', (string) ($zone['name'] ?? 'zone')) . '.zone',
            // BRAND-01: older PanelDNS versions name themselves in a comment.
            'text' => (string) preg_replace('/^;[ \t]*Generated by PanelDNS[^\r\n]*(\r?\n|$)/mi', '', $resp['raw_body']),
        ];
    }

    protected function sendFile(string $name, string $text): string
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($text));
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('X-Content-Type-Options: nosniff');
        echo $text;
        exit;
    }

    // ── Records ───────────────────────────────────────────────────────────────

    const TTL_DEFAULT = 3600;

    /** Record types a customer can add => an example value. */
    const RECORD_TYPES = [
        'A'     => '203.0.113.10',
        'AAAA'  => '2001:db8::10',
        'CNAME' => 'shop.example.com',
        'MX'    => 'mail.example.com',
        'TXT'   => 'v=spf1 include:example.com ~all',
        'NS'    => 'ns1.example.com',
        'SRV'   => '5 5060 sip.example.com (weight, port, server)',
        'CAA'   => '0 issue "letsencrypt.org"',
        'PTR'   => 'host.example.com',
        'TLSA'  => '3 1 1 followed by the certificate hash',
        'SSHFP' => '4 2 followed by the key hash',
        'HTTPS' => '1 . alpn="h2,h3"',
        'NAPTR' => '100 10 "u" "E2U+sip" "!^.*$!sip:info@example.com!" .',
    ];

    /** RECORD-HELP-01 (2.7.1): what each type is for. */
    const RECORD_USES = [
        'A'     => 'website address (IPv4)',
        'AAAA'  => 'website address (IPv6)',
        'CNAME' => 'points to another name',
        'MX'    => 'mail server',
        'TXT'   => 'verification, email security',
        'NS'    => 'nameserver of a subdomain',
        'SRV'   => 'where a service runs',
        'CAA'   => 'who may issue certificates',
        'PTR'   => 'name of an IP address',
        'TLSA'  => 'certificate check',
        'SSHFP' => 'SSH key check',
        'HTTPS' => 'HTTPS settings',
        'NAPTR' => 'phone and SIP rules',
    ];
    const COMMON_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

    /** The types with a separate priority. */
    const PRIORITY_TYPES = ['MX', 'SRV'];

    const MSG_LOCKED = 'This record is locked and cannot be changed here. Contact support if you need it changed.';

    /** RECORD-LOCK-01 (2.6.0): why a record cannot be changed here, or ''. */
    private static function recordLock(array $rec): string
    {
        if (!empty($rec['read_only'])) {
            return 'Managed for you. Contact support to change it.';
        }
        if (!empty($rec['is_protected'])) {
            return strtoupper((string) ($rec['type'] ?? '')) === 'NS'
                ? 'Locked: your domain needs this record to work.'
                : 'Locked. Contact support to change it.';
        }
        return '';
    }

    /** What the customer entered in a record form. @return array<string,string> */
    private function typedRecord(): array
    {
        $typed = [];
        foreach (['name', 'type', 'content', 'ttl', 'priority'] as $key) {
            if (is_scalar($this->post[$key] ?? null)) {
                $typed[$key] = mb_substr($this->input($this->post, $key), 0, 5000, 'UTF-8');
            }
        }
        return $typed;
    }

    /**
     * RECORD-FORM-01: what to send to PanelDNS for a record someone entered. SEC-M02: only
     * listed types, and the value is checked by type so a mistake is explained; PanelDNS
     * checks everything again.
     *
     * @param array   $in         untrusted: name, type, content, ttl, priority
     * @param ?string $storedType the type of the record that is edited, null for a new one
     * @throws \InvalidArgumentException with a message for the customer
     */
    private static function recordPayload(array $in, ?string $storedType = null): array
    {
        $text   = static fn (string $key): string => is_scalar($in[$key] ?? null) ? trim((string) $in[$key]) : '';
        $type   = strtoupper($text('type'));
        // RECORD-LOCK-01: a type the form does not know stays as it is: it is not sent, and
        // PATCH keeps what is not sent.
        $keep = $storedType !== null && !isset(self::RECORD_TYPES[strtoupper($storedType)]);
        if (!$keep && !isset(self::RECORD_TYPES[$type])) {
            throw self::wrong('type', 'Choose a record type from the list.');
        }

        $name = $text('name') !== '' ? $text('name') : '@';
        if (strlen($name) > 253 || preg_match('/[\x00-\x20\x7F]/', $name)) {
            throw self::wrong('name', 'That name is too long or has characters a name cannot have.');
        }
        $content = $text('content');
        if ($content === '') {
            throw self::wrong('content', 'Enter a value.');
        }
        if (strlen($content) > 4096 || preg_match('/[\x00-\x1F\x7F]/', $content)) {
            throw self::wrong('content', 'That value is too long, or has line breaks in it.');
        }
        if (!$keep && ($problem = self::valueProblem($type, $content)) !== null) {
            throw self::wrong('content', $problem);
        }

        $ttl     = $text('ttl') !== '' ? (int) $text('ttl') : self::TTL_DEFAULT;
        $payload = ['name' => $name, 'type' => $type, 'content' => $content, 'ttl' => min(86400, max(60, $ttl))];
        if ($keep) {
            unset($payload['type']);
        } elseif (in_array($type, self::PRIORITY_TYPES, true)) {
            if (!ctype_digit($text('priority')) || (int) $text('priority') > 65535) {
                throw self::wrong('priority', "{$type} records need a priority: a number from 0 to 65535, for example 10.");
            }
            $payload['priority'] = (int) $text('priority');
        } elseif ($storedType !== null) {
            // PRIORITY-CLEAR-01 (2.6.0): PATCH keeps what is not sent, so an MX record changed
            // to another type kept its priority.
            $payload['priority'] = null;
        }
        return $payload;
    }

    /** What is wrong with a value of this type, for the customer; null when it looks right. */
    private static function valueProblem(string $type, string $content): ?string
    {
        $isIp = filter_var($content, FILTER_VALIDATE_IP) !== false;
        $host = !$isIp && strlen($content) <= 254 && !str_contains($content, '..')
            && preg_match('/^[A-Za-z0-9_]([A-Za-z0-9._-]*[A-Za-z0-9_])?\.?$/D', $content) === 1;
        $ok = match ($type) {
            'A'     => filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
            'AAAA'  => filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
            'CNAME', 'NS', 'PTR', 'MX' => $host,
            'SRV'   => preg_match('/^\d{1,5}\s+\d{1,5}\s+(\.|[A-Za-z0-9._-]+)$/D', $content) === 1,
            'CAA'   => preg_match('/^\d{1,3}\s+[A-Za-z0-9]+\s+"[^"]*"$/D', $content) === 1,
            'TLSA'  => preg_match('/^[0-3]\s+[01]\s+[0-2]\s+[0-9A-Fa-f]{4,}$/D', $content) === 1,
            'SSHFP' => preg_match('/^[1-46]\s+[12]\s+[0-9A-Fa-f]{40,128}$/D', $content) === 1,
            default => true,
        };
        if ($ok) {
            return null;
        }
        return match ($type) {
            'A'     => 'Enter an IPv4 address, like 203.0.113.10.',
            'AAAA'  => 'Enter an IPv6 address, like 2001:db8::10.',
            'CNAME', 'NS', 'PTR', 'MX' => 'Enter a full name, like host.example.com, without http:// and without spaces.',
            default => "That is not a complete {$type} value. Example: " . self::RECORD_TYPES[$type],
        };
    }

    // ── What a customer reads ─────────────────────────────────────────────────

    const MSG_SERVER_ERROR = 'The DNS server could not complete this request. Please try again later.';
    const MSG_REFUSED      = 'We could not make this change. Check what you entered, or contact support.';
    const MSG_BUSY         = 'That was a lot of requests in a short time. Please wait a minute and try again.';

    /** Words that belong to PanelDNS or the reseller, never to a customer. */
    const JARGON = '/panel\s*dns|sub-?client|organi[sz]ation|\borg\b|scope|token|\bapi\b|provider|platform|reseller|tenant|bearer|unauthenticated|unauthorized|quota|\bHTTP\b/i';

    /** A known PanelDNS message => what the customer reads. $1 is taken from the match. */
    const MESSAGES = [
        '/sub-client zone limit reached\s*\(\d+\/(\d+)\)/i' => 'You have used all $1 domains in your plan.',
        '/sub-client zone limit/i'                          => 'You have used all the domains in your plan.',
        '/zone limit reached/i'                             => 'We cannot add another domain right now. Please contact support.',
        '/record limit.*?\((\d+) records/i'                 => 'A domain can have up to $1 records in your plan. Delete some you no longer need first.',
        '/record limit/i'                                   => 'This domain has reached the number of records in your plan. Delete some you no longer need first.',
        "/record type '([A-Z0-9]{1,12})' is not allowed/i"  => '$1 records are not available for this domain.',
        '/has ALIAS records/i'                              => 'This domain has ALIAS records, which do not work with DNSSEC. Replace them with A or AAAA records first.',
        '/protected|read-?only/i'                           => self::MSG_LOCKED,
        '/suspended|frozen|freeze/i'                        => 'DNS changes are paused for this domain right now. Please contact support.',
        '/need approval/i'                                  => 'Changes to your DNS need approval, so a file cannot be imported. Add the records one at a time instead.',
        '/similar name is being created/i'                  => 'A similar name is being added right now. Please try again in a moment.',
        '/is not permitted|public suffix|reverse zones|shared .*nameservers|classless reverse/i'
                                                            => 'This name cannot be added here. Contact support if you need it.',
        '/dnssec is not available/i'                        => 'DNSSEC is not available for this domain.',
        '/no provider|provider not found/i'                 => 'This domain is saved but not live yet, so this cannot be done. Please contact support.',
        '/contains no records/i'                            => 'That file has no records to import.',
        '/MX records require a priority/i'                  => 'MX records need a priority, for example 10.',
        '/server not found/i'                               => 'We cannot add this domain right now. Please contact support.',
    ];

    private function apiError(array $resp): string
    {
        return self::clientError($resp, self::MSG_REFUSED, 'service#' . $this->serviceId());
    }

    /**
     * ERR-LEAK-01 / BRAND-01: the text a CUSTOMER may see for a failed PanelDNS call. The
     * original always goes to the log.
     *
     * No answer or a 5xx (which can name hosts and paths): MSG_SERVER_ERROR. A known message:
     * the customer's words for it. An unknown one is shown only when it is about what was
     * typed: no 401 or 403, and no word from JARGON.
     *
     * @internal public for the stub test.
     */
    public static function clientError(array $resp, string $fallback, string $context = 'client'): string
    {
        $status = (int) ($resp['status'] ?? 0);
        $detail = html_entity_decode((string) ($resp['error'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        error_log("[paneldns-hostbill] customer request refused ({$context}, HTTP {$status}): "
            . mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $detail), 0, 1000, 'UTF-8'));

        if ($status === 0 || $status >= 500) {
            return self::MSG_SERVER_ERROR;
        }
        if ($status === 429) {
            return self::MSG_BUSY;
        }
        if (($resp['reason'] ?? null) === 'duplicate_record') {
            return 'This domain already has that record.';
        }
        foreach (self::MESSAGES as $pattern => $text) {
            if (preg_match($pattern, $detail, $m) === 1) {
                return str_replace('$1', $m[1] ?? '', $text);
            }
        }
        if ($status === 404) {
            return self::MSG_NOT_FOUND;
        }
        if (trim($detail) === '' || $status === 401 || $status === 403 || preg_match(self::JARGON, $detail) === 1) {
            return $fallback;
        }
        return mb_substr((string) preg_replace(
            ['/\bRecord content\b/', '/\bRecord name\b/', '/\bcontent must\b/', '/\bzone file\b/i', '/\bzone\b/', '/\bZone\b/'],
            ['The value', 'The name', 'value must', 'file', 'domain', 'Domain'],
            $detail
        ), 0, 256, 'UTF-8');
    }

    // ── Passwords and refusals ────────────────────────────────────────────────

    /**
     * PASS-01 / PASS-02 / PASS-03: the password to create a sub-client with.
     *
     * HostBill's generated service passwords are often shorter than PanelDNS accepts. A
     * password PanelDNS would refuse is replaced with a random one; the second element says
     * so, and staff are told. The customer is not locked out: signing in from the client area
     * and Forgot password never need it.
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

    /** PASS-03: PanelDNS refused a create because of the password and nothing else. */
    private static function isPasswordRefusal(array $resp): bool
    {
        $errors = $resp['errors'] ?? null;
        return (int) ($resp['status'] ?? 0) === 422 && is_array($errors) && array_keys($errors) === ['password'];
    }

    /**
     * SEC-LINK-01: PanelDNS refused a create because the email already belongs to an account:
     * 409 with reason owner_email_exists / user_email_exists, or 422 with an "already taken"
     * error on `email`. A malformed email is not a conflict.
     */
    private static function isEmailConflict(array $resp): bool
    {
        $status = (int) ($resp['status'] ?? 0);
        if ($status === 409 && in_array($resp['reason'] ?? '', ['owner_email_exists', 'user_email_exists'], true)) {
            return true;
        }
        $errors = $status === 422 ? ($resp['errors']['email'] ?? null) : null;
        foreach (is_array($errors) ? $errors : [] as $message) {
            if (preg_match('/\b(taken|exists|already)\b/i', (string) $message)) {
                return true;
            }
        }
        return false;
    }

    /** SEC-LINK-01: for staff. The email is typed by the customer, so it is escaped. */
    private static function emailConflictMessage(string $email): string
    {
        $shown = $email !== '' ? htmlspecialchars($email, ENT_QUOTES, 'UTF-8') : 'this email address';
        return "PanelDNS: a PanelDNS account already uses {$shown}. For security, the module never links an existing "
            . 'account to a service by itself. Use a different client email, or link it by hand: make sure the customer '
            . "owns that account, then enter its ID in the service's PanelDNS Sub-client ID field.";
    }

    /** SEC-SSO-01: PanelDNS never signs in a platform administrator. */
    private static function isSsoRefusedPlatformAdmin(array $resp): bool
    {
        return (int) ($resp['status'] ?? 0) === 403 && ($resp['reason'] ?? null) === 'sso_refused_platform_admin';
    }

    // ── Settings, fields and limits ───────────────────────────────────────────

    private static function optionValue(array $options, string $key): string
    {
        $option = $options[$key] ?? '';
        $value  = is_array($option) ? ($option['value'] ?? '') : $option;
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function option(string $key): string
    {
        return self::optionValue($this->options, $key);
    }

    private function optionOn(string $key): bool
    {
        return in_array(strtolower($this->option($key)), ['1', 'on', 'yes', 'true'], true);
    }

    private function detail(string $key): string
    {
        return self::optionValue($this->details, $key);
    }

    private function setDetail(string $key, string $value): void
    {
        $this->details[$key]['value'] = $value;
    }

    /**
     * The service's PanelDNS Sub-client ID, or 0.
     *
     * SEC-LINK-01: this ID is the ONLY thing that ties a service to a PanelDNS account. It is
     * written by Create() from the ID PanelDNS returned, or typed in by staff. Never derive
     * it from an email or any other customer-entered value.
     */
    private function subClientId(): int
    {
        $value = $this->detail(self::FIELD_SUB_CLIENT);
        return preg_match('/^[1-9]\d{0,17}$/D', $value) === 1 ? (int) $value : 0;
    }

    private function serviceId(): int
    {
        return (int) ($this->account_details['id'] ?? 0);
    }

    /** The service's client; 0 when HostBill gave none, or two different ones. */
    private function clientId(): int
    {
        $ids = array_unique(array_filter([
            (int) ($this->account_details['client_id'] ?? 0),
            (int) ($this->client_data['id'] ?? 0),
        ]));
        return count($ids) === 1 ? (int) reset($ids) : 0;
    }

    /** The domain on the service: typed by the customer in the order. */
    private function serviceDomain(): string
    {
        $domain = $this->account_details['domain'] ?? '';
        return is_string($domain) && trim($domain) !== '' ? trim($domain) : $this->detail('option3');
    }

    /** @return array{zone_limit:int, max_records:int} */
    private function limits(): array
    {
        $fields = [];
        foreach (array_keys($this->details) as $key) {
            $fields[$key] = $this->detail((string) $key);
        }
        return self::limitsFrom($this->options, $fields, $this->account_config ?? null);
    }

    /**
     * CFG-01 / ORDER-OPTIONS-01: a service's limits (0 = no own limit). The staff's override
     * on the service wins, then what the customer ordered, then the product.
     *
     * @return array{zone_limit:int, max_records:int}
     */
    private static function limitsFrom(array $options, array $fields, $config): array
    {
        $limit = static function (string $override, string $ordered, string $product, int $default, int $max) use ($options, $fields, $config): int {
            $staff = trim((string) ($fields[$override] ?? ''));
            if (ctype_digit($staff) && (int) $staff > 0) {
                return min((int) $staff, $max);
            }
            $value = self::optionValue($options, $product);
            return min(self::orderedLimit($config, $ordered, ctype_digit($value) ? (int) $value : $default), $max);
        };
        return [
            'zone_limit'  => $limit(self::FIELD_ZONE_LIMIT, 'paneldns_zones', 'option1', 5, self::ZONES_MAX),
            'max_records' => $limit(self::FIELD_MAX_RECORDS, 'paneldns_records', 'option2', 100, self::RECORDS_MAX),
        ];
    }

    /**
     * ORDER-OPTIONS-01 (2.6.0): a limit the customer chose in the order form, from the form
     * field with this variable name
     * (https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/377651504/Forms).
     *
     * Only a dropdown or radio field counts, because its values are the reseller's own; a
     * field a customer can type in never does. A whole number above 0 is the limit, and
     * exactly "unlimited" removes it. Anything else uses the product's limit.
     *
     * NOT CONFIRMED: the shape of $this->account_config and that `value` holds the option's
     * value. If it differs, the product's limit applies.
     *
     * @internal public for unit testing.
     */
    public static function orderedLimit($config, string $variable, int $product): int
    {
        $entry = is_array($config) ? ($config[$variable] ?? null) : null;
        if (is_array($entry) && array_is_list($entry) && count($entry) === 1) {
            $entry = $entry[0];
        }
        if (!is_array($entry) || !in_array($entry['type'] ?? null, ['select', 'radio'], true) || !is_scalar($entry['value'] ?? null)) {
            return $product;
        }
        $value = strtolower(trim((string) $entry['value']));
        if ($value === 'unlimited') {
            return 0;
        }
        return preg_match('/^\d{1,9}$/D', $value) === 1 && (int) $value > 0 ? (int) $value : $product;
    }

    // ── Reading from PanelDNS ─────────────────────────────────────────────────

    /** The product's own nameservers, else the PanelDNS account's. @return string[] */
    private function resolveNameservers(): array
    {
        $own = $this->productNameservers();
        return $own !== [] ? $own : $this->orgNameservers();
    }

    /** @return string[] */
    private function productNameservers(): array
    {
        return PanelDnsApiHb::nameList(array_map(fn (string $key): string => $this->option($key), ['option4', 'option5', 'option6', 'option7']));
    }

    /** @return string[] */
    private function orgNameservers(): array
    {
        $ns = $this->api ? $this->api->nameservers() : ['ok' => false];
        return $ns['ok'] ? PanelDnsApiHb::nameserversFrom($ns['data']) : [];
    }

    /**
     * CACHE-01: the account's summary, at most 60 seconds old. CACHE-KEY-01: keyed by server
     * and account, because account IDs repeat across PanelDNS servers.
     */
    private function cachedSubClientSummary(int $id): array
    {
        $key = $this->api->identityHash() . ':' . $id;
        if (isset(self::$summaryCache[$key]) && time() - self::$summaryCache[$key]['ts'] < 60) {
            return self::$summaryCache[$key]['resp'];
        }
        $resp = $this->api->subClientSummary($id);
        if ($resp['ok']) {
            self::$summaryCache[$key] = ['ts' => time(), 'resp' => $resp];
        }
        return $resp;
    }

    /** CACHE-02: as resolveNameservers(), the account's list at most 5 minutes old. @return string[] */
    private function cachedNameservers(): array
    {
        $own = $this->productNameservers();
        if ($own !== []) {
            return $own;
        }
        $key = $this->api->identityHash();
        if (!isset(self::$nsCache[$key]) || time() - self::$nsCache[$key]['ts'] >= 300) {
            self::$nsCache[$key] = ['ts' => time(), 'ns' => $this->orgNameservers()];
        }
        return self::$nsCache[$key]['ns'];
    }

    /** SEC-OWN: a domain, only when it belongs to this service's own account. */
    private function fetchOwnZone(int $zoneId): ?array
    {
        $account = $this->subClientId();
        if ($zoneId <= 0 || $account <= 0) {
            return null;
        }
        $resp = $this->api->get("/api/v1/zones/{$zoneId}");
        $zone = $resp['ok'] && is_array($resp['data']) ? $resp['data'] : [];
        return (int) ($zone['id'] ?? 0) === $zoneId && (int) ($zone['sub_client_id'] ?? 0) === $account ? $zone : null;
    }

    // ── Session: rate limit, form token, messages ─────────────────────────────

    /** A value kept for this service in the customer's session. */
    private function &session(string $name): mixed
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        $key = 'paneldns_' . $name . '_' . $this->serviceId();
        $_SESSION[$key] ??= null;
        return $_SESSION[$key];
    }

    /** RATE-01: more than 60 requests in a minute, per service and session. */
    private function rateLimitExceeded(): bool
    {
        $window = &$this->session('rate');
        if (!is_array($window) || time() - (int) ($window['since'] ?? 0) >= 60) {
            $window = ['since' => time(), 'hits' => 0];
        }
        return ++$window['hits'] > 60;
    }

    /** The form token: bound to the session and the service. */
    private function csrfToken(): string
    {
        $token = &$this->session('csrf');
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(24));
        }
        return $token;
    }

    /** FIX-M5: a new token after each accepted change. */
    private function rotateCsrf(): void
    {
        $token = &$this->session('csrf');
        $token = bin2hex(random_bytes(24));
    }

    private function csrfValid(): bool
    {
        $expected = $this->session('csrf');
        return is_string($expected) && $expected !== '' && hash_equals($expected, $this->input($this->post, 'csrf'));
    }

    /** FLASH-KEY-01 (2.6.0): one message per service, so it cannot show on another one. */
    private function flash(string $kind, string $message): void
    {
        $flash = &$this->session('flash');
        $flash = ['kind' => $kind, 'text' => mb_substr($message, 0, 512, 'UTF-8')];
    }

    /** What the last action did. dns.js puts the focus on it, so a screen reader says it first. */
    private function flashHtml(): string
    {
        $flash = &$this->session('flash');
        $shown = is_array($flash) ? $flash : null;
        $flash = null;
        return $shown === null ? '' : str_replace('<div ', '<div tabindex="-1" data-dnsm-message ', $this->notice(
            ['success' => 'success', 'warning' => 'warning'][$shown['kind'] ?? ''] ?? 'danger',
            (string) ($shown['text'] ?? '')
        ));
    }

    /** The current page's address with another `pdns` page, keeping HostBill's own parameters. */
    private function pageUrl(string $page = '', array $more = []): string
    {
        $parts = explode('?', $this->uri, 2);
        $query = [];
        parse_str(explode('#', $parts[1] ?? '', 2)[0], $query);
        unset($query['pdns'], $query['edit'], $query['zone'], $query['record']);
        if ($page !== '') {
            $query['pdns'] = $page;
        }
        // One slash at the start, so the address can never point to another site.
        return '/' . ltrim($parts[0], '/\\') . (($query += $more) !== [] ? '?' . http_build_query($query) : '');
    }

    // ── Welcome email ─────────────────────────────────────────────────────────

    /** WELCOME-01: | starts a new line; see welcomeEmail() for the words in braces. */
    const WELCOME_SUBJECT = 'Your {service} is ready';
    const WELCOME_TEXT = "Hello {firstname},\n\nYour {service} is ready.\n\nTo manage your DNS, sign in to our client area and open this service.\n\n"
        . self::WELCOME_NAMESERVERS . "Thank you.";
    const WELCOME_NAMESERVERS = "To connect a domain, first add the records its website and email need. Then replace its nameservers, at the company where you registered it, with these:\n{nameservers}\n\n";

    /**
     * WELCOME-01 (2.6.0): subject and text, from the product or the standard ones. There is no
     * sign-in link in it: such a link works for 60 seconds only.
     *
     * Usable in both: {firstname}, {lastname}, {service}, {nameservers}, {soa_email}.
     *
     * @return array{subject:string, text:string}
     */
    public function welcomeEmail(): array
    {
        $line   = static fn ($value): string => trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', is_scalar($value) ? (string) $value : ''));
        $values = [
            '{firstname}'   => $line($this->client_data['firstname'] ?? ''),
            '{lastname}'    => $line($this->client_data['lastname'] ?? ''),
            '{service}'     => $line($this->serviceName()),
            '{nameservers}' => implode("\n", $this->resolveNameservers()),
            '{soa_email}'   => $line($this->option('option8')),
        ];
        $custom = static fn (string $text): string => html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $subject = $this->option('option16') !== '' ? $custom($this->option('option16')) : self::WELCOME_SUBJECT;
        $text    = $this->option('option17') !== '' ? str_replace('|', "\n", $custom($this->option('option17'))) : self::WELCOME_TEXT;
        if ($values['{nameservers}'] === '') {
            $text = str_replace(self::WELCOME_NAMESERVERS, '', $text);
        }
        return ['subject' => $line(strtr($subject, $values)), 'text' => str_replace('Hello ,', 'Hello,', strtr($text, $values))];
    }

    /** Send the welcome email. Returns why not, or null when the mail server took it. */
    private function sendWelcomeEmail(): ?string
    {
        $to = is_scalar($this->client_data['email'] ?? null) ? trim((string) $this->client_data['email']) : '';
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return 'the client has no valid email address.';
        }
        $mail = $this->welcomeEmail();
        return $this->sendMail($to, $mail['subject'], $mail['text'])
            ? null
            : 'this server could not send it. Send the customer their nameservers yourself, or use a HostBill email template.';
    }

    /**
     * MAIL-01: send one plain-text email through HostBill
     * (https://api2.hostbillapp.com/misc/sendMessage.html, 2025), or with PHP's mail() when this
     * HostBill cannot. True means it was accepted. Never sends twice: once HostBill has been
     * asked, its answer counts.
     */
    protected function sendMail(string $to, string $subject, string $text): bool
    {
        try {
            $api = $this->hostbillApi();
        } catch (\Throwable $e) {
            $api = null;
        }
        if ($api !== null && is_callable([$api, 'sendMessage'])) {
            return !empty($this->hostbill('sendMessage', ['to' => $to, 'subject' => $subject, 'body' => $text])['sent']);
        }
        return $this->sendPhpMail($to, $subject, $text);
    }

    protected function sendPhpMail(string $to, string $subject, string $text): bool
    {
        return function_exists('mail') && @mail(
            $to,
            mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n"),
            str_replace("\n", "\r\n", str_replace("\r", '', $text)),
            "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit"
        );
    }

    // ── HTML helpers ──────────────────────────────────────────────────────────

    private function h(mixed $v): string
    {
        return htmlspecialchars(is_scalar($v) ? (string) $v : '', ENT_QUOTES, 'UTF-8');
    }

    /**
     * JS-ESC-01: a value as a JavaScript string literal, quotes included.
     *
     * The JSON_HEX_* flags turn < > ' " & into \u escapes, so the literal can close neither a
     * string, an attribute nor a <script>. Inside an HTML attribute, pass the result through
     * h() as well: the browser decodes the attribute before JavaScript sees it.
     *
     * @internal public for the stub test.
     */
    public static function jsString(string $v): string
    {
        $json = json_encode($v, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return $json === false ? '""' : $json;
    }
}
