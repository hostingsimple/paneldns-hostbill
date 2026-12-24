# paneldns-hostbill

[![Latest Release](https://img.shields.io/github/v/release/hostingsimple/paneldns-hostbill)](https://github.com/hostingsimple/paneldns-hostbill/releases/latest) [![Release](https://github.com/hostingsimple/paneldns-hostbill/actions/workflows/release.yml/badge.svg)](https://github.com/hostingsimple/paneldns-hostbill/actions/workflows/release.yml) [![License](https://img.shields.io/github/license/hostingsimple/paneldns-hostbill)](LICENSE) ![PHP](https://img.shields.io/badge/PHP-8.0%2B-777BB4?logo=php&logoColor=white) ![HostBill](https://img.shields.io/badge/HostBill-Latest-blue)

HostBill server module for selling **PanelDNS sub-client DNS hosting** as an orderable product.

This module integrates with the PanelDNS Reseller API (`/api/v1`) so resellers running
PanelDNS can onboard their own customers (sub-clients) automatically through HostBill's
standard provisioning lifecycle — and give each customer a full embedded DNS manager inside
the HostBill client portal.

> **v2.0.0 is a BREAKING change from v1.x.** v1.x used the Platform API to provision
> reseller orgs. v2.0.0 uses the Reseller API to provision sub-clients, matching the WHMCS
> reseller module (`paneldns-reseller-whmcs`) feature-for-feature. See
> [CHANGELOG.md](CHANGELOG.md) for migration notes.

## Requirements

- HostBill 5.x or later
- PHP 8.2+
- cURL extension enabled
- An active PanelDNS **reseller** account with an API token
  (PanelDNS Dashboard → API Tokens → Create Token) with the scopes `sub_clients:read`,
  `sub_clients:write`, `zones:read`, `zones:write`, `records:read` and `records:write`.
  Provisioning needs the sub-client scopes; the embedded DNS manager and the domain zone
  hooks need the zone and record scopes.
- Checked against the PanelDNS **3.152.0** API. The nameserver lists use `effective` from
  `GET /api/v1/org/nameservers`, which 3.152.0 added; on an older server the module shows
  the org's configured nameservers instead.
- **PanelDNS 3.104.1 or later** on the server. Module v2.5.0 stops linking HostBill services
  to existing PanelDNS accounts by email (see [Security Notes](#security-notes)). PanelDNS
  before 3.104.1 still attaches an existing account when a Platform API caller creates an
  org with that account's email, and still issues SSO for platform admins, so upgrading this
  module alone does not close that route. Upgrade PanelDNS as well.

## Installation

### 1. Download

Download the latest release ZIP from the
[Releases page](https://github.com/Veeau/paneldns-hostbill/releases).

### 2. Extract and copy

```
paneldns-hostbill-vX.X.X.zip
└── includes/
    └── modules/
        └── Hosting/
            └── paneldns/
                ├── class.paneldns.php
                └── shared/
                    ├── PanelDnsApi.php
                    └── LicenceCheck.php
```

Copy the `includes/` folder into your HostBill installation root so that
`includes/modules/Hosting/paneldns/class.paneldns.php` exists.

### 3. Add the App (Server)

1. Log in to HostBill admin.
2. Go to **Settings → Apps → Add New App**.
3. Choose **PanelDNS** from the module list.
4. Fill in the fields:

| Field | Description |
|---|---|
| **PanelDNS Base URL** | Full URL of your PanelDNS install, e.g. `https://my.paneldns.io` |
| **Reseller API Key** | Your API token from PanelDNS Dashboard → API Tokens, the whole value (`<id>|pdns_…`). Scopes required: `sub_clients:read`, `sub_clients:write`, `zones:read`, `zones:write`, `records:read`, `records:write`. |
| **Verify TLS Certificate** | Recommended: **ON**. Disable only for self-signed certs in development. |

5. Click **Test Connection** to verify the credentials.

### 4. Create a Product

1. Go to **Settings → Products & Services → Add New Product**.
2. In the **Module** tab, select **PanelDNS** and choose the App you configured above.
3. Configure the product options:

| Option | Key | Description |
|---|---|---|
| **Zone Limit** | option1 | Maximum number of DNS zones the sub-client can create. `0` = unlimited (inherits reseller plan). Default: `5`. |
| **Max Records Per Zone** | option2 | Maximum records per zone. `0` = unlimited. Default: `100`. |
| **Send Welcome Email** | option3 | Check to email a one-time SSO login link to the customer immediately after provisioning. If PanelDNS cannot issue the link, the email is still sent without it (portal URL, sign in from the client area or use Forgot password) and the reason goes to the server error log. |
| **NS1 Hostname** | option4 | Vanity nameserver 1 (e.g. `ns1.myhosting.com`). Optional — leave blank to use PanelDNS defaults. |
| **NS2 Hostname** | option5 | Vanity nameserver 2. |
| **NS3 Hostname** | option6 | Vanity nameserver 3 (optional). |
| **NS4 Hostname** | option7 | Vanity nameserver 4 (optional). |
| **SOA Email** | option8 | SOA contact email for new zones. Optional — defaults to a sensible value if blank. |
| **Auto-Create Zone on Domain Order** | option9 | Check to automatically create a zone matching the service domain when the order is placed. |
| **Auto-Delete Zone on Domain Expiry** | option10 | When HostBill terminates the service's **domain** (`terminateDomain()`), delete the one zone with that domain's name from this sub-client (looked up with `GET /api/v1/zones?name=…`, an exact match). It does not affect service termination: since PanelDNS 3.106.1, deleting the sub-client (Terminate) deletes all of its zones server-side whatever this option says, except Panel Sync zones, which go back to the org. |
| **Termination Grace Period (Days)** | option11 | Days to wait before permanently deleting the sub-client after a Terminate event. `0` = delete immediately (default). During the grace period the sub-client is suspended. Maximum: 365 days. |

4. Save the product.

## Provisioning Lifecycle

| HostBill Event | PanelDNS Action |
|---|---|
| Create | `POST /api/v1/sub-clients` — provisions a new sub-client with zone and record limits |
| Suspend | `PATCH /api/v1/sub-clients/{id}` `{status: "suspended"}` |
| Unsuspend | `PATCH /api/v1/sub-clients/{id}` `{status: "active"}` |
| Terminate | `DELETE /api/v1/sub-clients/{id}` (or suspend if grace > 0). PanelDNS 3.106.1+ deletes the sub-client's zones with it; Panel Sync zones are not deleted from DNS but go back to the org |
| ChangePackage | `PATCH /api/v1/sub-clients/{id}` `{zone_limit, max_records}` |

The PanelDNS Sub-client ID is stored in the **PanelDNS Sub-client ID** per-account field
(`details.option1`). HostBill displays this in the service detail view.

### Sub-client password

PanelDNS requires a sub-client password of at least 15 characters and at most 72 bytes, and
refuses one found in a known data leak. Create sends the HostBill service password when
PanelDNS accepts it. When it does not (HostBill's generated passwords are often shorter), the sub-client gets a random 32-character password instead, and Create says so in
an info message. The password HostBill shows then does not work on the PanelDNS portal: the
customer signs in by single sign-on from the client area or the welcome email, or sets a
password with **Forgot password** on the portal. Before v2.5.1 Create failed with a 422 for
such a password.

### Idempotent Create

If `Create()` is called on a service that already has a Sub-client ID stored,
the module unsuspends the existing sub-client instead of creating a duplicate.

### Email already in use

If PanelDNS refuses the new sub-client because its email is already in use, `Create()`
fails with this admin message:

> PanelDNS: a PanelDNS account already uses `<email>`. For security, the module will not
> attach an existing PanelDNS account to this service automatically. Use a different client
> email, or link the service manually: confirm the customer owns that account, then enter its
> ID in the service's PanelDNS Sub-client ID field.

The module never retries with a modified email and never looks the existing account up to
attach it. See [Linking an existing sub-client](#linking-an-existing-sub-client).

### Linking an existing sub-client

A service is tied to a PanelDNS sub-client **only** by the **PanelDNS Sub-client ID**
field. The module fills it in with the ID PanelDNS returns for a sub-client it has just
created. Nothing in the module fills it in by matching email addresses or any other
client-entered data.

To attach a sub-client that already exists (a migration, or an account flagged by
**Bulk Sync**):

1. Confirm out of band that the HostBill client owns that sub-client. A matching email is
   not proof: HostBill does not verify client email addresses.
2. Enter the sub-client's numeric ID in the service's **PanelDNS Sub-client ID** field.

Accounts imported through HostBill's account import (`getAccounts()`) also arrive unlinked
and need this step.

## Per-Account Details

After provisioning, the service detail page in HostBill admin shows:

| Field | Description |
|---|---|
| **PanelDNS Sub-client ID** | The numeric ID of the sub-client on the PanelDNS platform |

## SSO (Single Sign-On)

When the client clicks the SSO link in their HostBill portal, HostBill calls the module's
`ssoLogin()` method. The module:

1. Fetches a one-time login URL from `POST /api/v1/sub-clients/{id}/sso-token`, using the
   stored Sub-client ID. No email or other client-entered value is sent.
2. Validates that the returned URL starts with `https://` (prevents redirect injection).
3. Issues a `302 Location` redirect to the login URL.

The SSO token is valid for 60 seconds. If the mint request fails, a plain-text error message
is shown and the redirect does not happen. If PanelDNS refuses because the linked account is
a platform administrator (403 `sso_refused_platform_admin`, PanelDNS 3.104.1+), the customer
sees "PanelDNS refused single sign-on for this account. Please contact support." The reason
is written to the server error log, and **Resend Welcome Email** tells the admin.

Clients can also navigate to their portal directly from the embedded DNS manager via the
**Open Full Portal** button (JavaScript `window.location.href` redirect).

Admin staff can trigger a resend of the welcome email (which includes a fresh SSO link)
via the **Resend Welcome Email** button on the service page. If no link can be minted, the
email goes out without one and the admin is told; a platform-administrator refusal is
reported to the admin and nothing is sent.

## Admin Detail Panel

When viewing a service in the HostBill admin area, the module renders a usage table via
`getServiceDetails()`:

| Field | Source |
|---|---|
| Module version | `$this->version` |
| Sub-client ID | `$this->details['option1']` — bold |
| Status | `sub_client.status` — green (active), amber (suspended) |
| Sub-client Email | `sub_client.email` |
| Zones used / limit | `usage.zones` / `limits.zones` + colour-coded progress bar |
| Records used / limit | `usage.records` / `limits.records` + colour-coded progress bar |
| Last sync | `usage.last_synced_at` |
| Zones | Zone names from the first page of `GET /api/v1/zones` (up to 50; the API ignores `per_page`), then "… and N more" from `meta.total` |

**Progress bars** are colour-coded: blue (< 75%), amber (75–90%), red (≥ 90%).

Four admin action buttons are also shown:

| Button | Method | Action |
|---|---|---|
| **Resend Welcome Email** | `resendWelcome()` | Mints a fresh SSO token and resends the welcome email |
| **Resync Status** | `resyncStatus()` | Fetches live sub-client summary and shows zone/record counts |
| **Bulk Sync** | `bulkSync()` | Scans up to 200 active/suspended services on this server that have no Sub-client ID. Creates a new sub-client for each and stores its ID. A service whose client email matches an existing sub-client is **reported, not linked**. |
| **Process Grace Expiry** | `processGraceExpiry()` | Deletes sub-clients of terminated services whose grace deadline has passed |

**Bulk Sync never links a service to an existing sub-client.** If a service's client email
matches a sub-client that already exists, or PanelDNS refuses the create because the email is
taken, Bulk Sync leaves that service unlinked. It lists the service and the matching
sub-client ID under "needs manual review". Before v2.5.0 Bulk Sync linked these
automatically, which let anyone who signed up with another customer's email take over that
customer's DNS. If you ran Bulk Sync on an earlier version, review the services it linked.
See [Linking an existing sub-client](#linking-an-existing-sub-client).

## Embedded DNS Manager (Client Area)

HostBill calls `clientArea()` to render HTML in the client portal service view. The module
returns a self-contained HTML block containing a full DNS zone and record manager — matching
the embedded DNS manager in `paneldns-reseller-whmcs`.

### Overview Page (default)

- **Usage cards** — zones and records used vs. plan limits with colour-coded progress bars.
- **Nameservers widget** — "Point your domains here" card: the product's NS overrides, else
  the org's `effective` nameservers (verified white-label, else server group, else platform
  defaults).
- **Zone health widget** — surfaces any zones not in `active` state among the first 50 so
  problems are visible immediately. Non-fatal if the API is unavailable.
- **Suspension notice** — red alert when the sub-client account is suspended.
- **Manage DNS Zones** button → zones list.
- **Open Full Portal** button → SSO redirect to the full PanelDNS portal.

### Zones List

- Table of all zones (name, status), every page of `GET /api/v1/zones`
  (50 per page, up to 5,000 zones).
- Per-zone **Manage** (records page), **Export** (BIND download), **Delete** (with JS confirm).
  When PanelDNS deletes the zone but its DNS server refused, the `warning` it returns is
  shown instead of "Zone deleted.".
- **+ Add Zone** and **Import BIND** buttons.

### Records Page

- Full record table with **Name**, **Type**, **Content**, **TTL**, **Priority** columns
  (every page, 500 records per request).
- **Inline edit**: clicking Edit inline-expands an edit form in the table row.
- **Add Record form** below the table.
- **DNSSEC panel**: shows signing status, DS records (for registrar), enable/disable button.
  Rendered only when the provider supports DNSSEC (null = hidden).
- **NS card** at the top: "Point your domain here" with NS hostnames.

### Zone Create

- Zone name input with client-side and server-side validation:
  - ≤253 characters, no consecutive dots, `^[a-zA-Z0-9]([a-zA-Z0-9_\-]|\.[a-zA-Z0-9])*$` format.
- **Quota pre-flight** (QUOTA-01): checks zones_used < zones_limit before calling the API.
- A name PanelDNS refuses as taken (409, or a 422 about the name) shows only "This zone name is
  unavailable." (ZONE-OWN-03); the detail goes to the server error log.

### Zone Import

- BIND-format text TEXTAREA, up to 51,200 characters (PanelDNS's limit).
- Calls `POST /api/v1/zones/{id}/import` with `{zone_file: <text>}`.
- Depending on the zone's DNS server, records missing from the file may be replaced.

### Zone Export

`?pdns=zone-export&zone=N` streams the zone as `text/plain` (BIND format) and exits.
Ownership is verified before streaming.

### Security

- **CSRF**: every POST form includes a `csrf` hidden field. Tokens are per-service session
  values (`paneldns_csrf_{serviceId}`), generated with `bin2hex(random_bytes(24))`, compared
  with `hash_equals()`, and rotated after each successful mutation.
- **Flash messages**: stored in session (`paneldns_flash_{serviceId}`), capped at 512 chars,
  consumed and cleared on the next page render.
- **Ownership check** (SEC-OWN): `fetchOwnZone()` verifies `sub_client_id === $this->subClientId()`
  on every zone action. Never trusts a client-submitted zone ID alone.
- **Record validation**: 13-type allowlist (A, AAAA, CNAME, MX, TXT, NS, SRV, CAA, PTR, TLSA,
  SSHFP, HTTPS, NAPTR), name ≤253 chars, content ≤4096 chars, TTL ≥60 s.
- **Output escaping**: all server-supplied values are escaped with `htmlspecialchars()` via the
  `h()` helper. No raw user data is injected into HTML.

## Usage Graphs

HostBill calls `getUsage()` to populate usage bar charts on the service detail page.

| HostBill key | PanelDNS field |
|---|---|
| `disk` | `usage.zones` |
| `bandwidth` | `usage.records` |
| `disk_limit` | `limits.zones` (0 = unlimited) |
| `bandwidth_limit` | `limits.records` (0 = unlimited) |

Returns zeros for all keys on API failure (non-fatal). Results are cached for 60 seconds
alongside `getServiceDetails()` and `clientArea()`.

## Drift Sync

`driftSync()` checks whether the PanelDNS sub-client status is consistent with the local
HostBill service status. It accepts an array of `['sub_client_id' => int, 'status' => string]`
pairs and returns:

```php
['checked' => int, 'mismatched' => [['sub_client_id' => int, 'hb_status' => string, 'pdns_status' => string]]]
```

A mismatch is flagged when:
- HostBill says **Active** but PanelDNS says **suspended**.
- HostBill says **Suspended** but PanelDNS says **active**.

Wire this into **Settings → Task Scheduler** in HostBill to run nightly or hourly. The caller
is responsible for acting on returned mismatches (e.g. calling `Suspend()` / `Unsuspend()`).

## PanelDNS Reseller API

| Endpoint | Description |
|---|---|
| `GET /api/v1/summary` | Reseller account summary (used by Test Connection) |
| `GET /api/v1/org/nameservers` | Nameservers for this reseller org (`effective`, else `nameservers`) |
| `GET /api/v1/legal-version` | Current ToS version for GDPR stamping at create time |
| `POST /api/v1/sub-clients` | Create a new sub-client |
| `PATCH /api/v1/sub-clients/{id}` | Update sub-client (status, limits) |
| `DELETE /api/v1/sub-clients/{id}` | Delete a sub-client |
| `GET /api/v1/sub-clients/{id}/summary` | Usage summary (zones, records, limits) |
| `POST /api/v1/sub-clients/{id}/sso-token` | Mint a one-time SSO login URL |
| `GET /api/v1/zones` | List zones (filtered by `sub_client_id`; fixed 50 per page) |
| `POST /api/v1/zones` | Create a zone |
| `DELETE /api/v1/zones/{id}` | Delete a zone |
| `GET /api/v1/zones/{id}/records` | List records for a zone |
| `POST /api/v1/zones/{id}/records` | Create a record |
| `PUT /api/v1/zones/{id}/records/{rid}` | Update a record |
| `DELETE /api/v1/zones/{id}/records/{rid}` | Delete a record |
| `GET /api/v1/zones/{id}/export` | Export zone as BIND text |
| `POST /api/v1/zones/{id}/import` | Import BIND text into a zone (`zone_file`, max 51,200 characters) |
| `GET /api/v1/zones/{id}/dnssec` | DNSSEC status + DS records |
| `POST /api/v1/zones/{id}/dnssec` | Enable/disable DNSSEC |

Authentication: `Authorization: Bearer {RESELLER_API_TOKEN}` on every request. `getAccounts()`
lists every page of `GET /api/v1/sub-clients` (fixed 50 per page, up to 5,000).

## File Structure

```
paneldns-hostbill/
├── modules/
│   └── servers/
│       └── paneldns/
│           └── class.paneldns.php      # Main module class
├── shared/
│   ├── PanelDnsApi.php                 # HTTP client for PanelDNS APIs
│   └── LicenceCheck.php                # Subscription validation (optional gate)
├── .github/
│   └── workflows/
│       └── release.yml                 # GitHub Actions: ZIP on tag push
├── CHANGELOG.md
└── README.md
```

The release ZIP re-packages the files into HostBill's expected layout:
```
includes/modules/Hosting/paneldns/
├── class.paneldns.php
└── shared/
    ├── PanelDnsApi.php
    └── LicenceCheck.php
```

## Security Notes

- The Reseller API token is stored in HostBill's App configuration (encrypted at rest).
- The HTTP client forces `CURLOPT_IPRESOLVE_V4` — cURL never resolves to IPv6, preventing dual-stack SSRF.
- A belt-and-braces SSRF guard in `connect()` rejects server hostnames that resolve to private or reserved IPs
  (`isPrivateOrUnresolvable()`), in addition to the response-IP check in `PanelDnsApiHb`.
- TLS certificate verification is enabled by default. Disable only for development environments.
- Minted SSO URLs are validated for the `https://` scheme before use in redirects or emails.
- CSRF tokens are per-service session values (`bin2hex(random_bytes(24))`), rotated after each mutation,
  and compared with `hash_equals()` to prevent timing oracle attacks.
- All client-area output is escaped with `htmlspecialchars()` — no raw user data in HTML.
- Zone ownership is verified on every zone action (`fetchOwnZone()` checks `sub_client_id`).
- Record content is validated against a 13-type allowlist and length limits before any API call.
- **No linking by email (SEC-LINK-01, v2.5.0).** HostBill does not verify client email
  addresses, so the module treats the email as attacker-controlled. A service is tied to a
  PanelDNS account only by the stored Sub-client ID. That ID comes from a sub-client the
  module has just created, or an admin enters it by hand. Bulk Sync reports email matches
  instead of linking them. Create reports an email conflict instead of attaching the existing
  account, and never retries with an altered email. Client profile sync does not send the
  email.
- **SSO identity is never client-chosen (SEC-SSO-01).** SSO tokens are minted by the stored ID
  only. The API client's `mintOrgSsoToken()` no longer accepts a `user_email`. A PanelDNS
  refusal to issue SSO for a platform admin is shown as a refusal, never retried another way.
- Requires PanelDNS 3.104.1+ on the server for the platform-side half of this fix (see
  [Requirements](#requirements)).

## Development

```bash
git clone https://github.com/Veeau/paneldns-hostbill.git
cd paneldns-hostbill
```

To run a local syntax check:
```bash
php -l modules/servers/paneldns/class.paneldns.php
php -l shared/PanelDnsApi.php
php -l shared/LicenceCheck.php
```

To create a release ZIP manually (mirrors the GitHub Actions workflow):
```bash
VERSION=v2.0.0
mkdir -p dist
STAGING=$(mktemp -d)/paneldns-hostbill
MODDIR="${STAGING}/includes/modules/Hosting/paneldns"
mkdir -p "${MODDIR}/shared"
cp modules/servers/paneldns/class.paneldns.php "${MODDIR}/class.paneldns.php"
cp shared/PanelDnsApi.php   "${MODDIR}/shared/PanelDnsApi.php"
cp shared/LicenceCheck.php  "${MODDIR}/shared/LicenceCheck.php"
sed -i "s|require_once __DIR__ . '/../../../shared/PanelDnsApi.php'|require_once __DIR__ . '/shared/PanelDnsApi.php'|g" "${MODDIR}/class.paneldns.php"
sed -i "s|require_once __DIR__ . '/../../../shared/LicenceCheck.php'|require_once __DIR__ . '/shared/LicenceCheck.php'|g" "${MODDIR}/class.paneldns.php"
(cd "$(dirname "${STAGING}")"; zip -r "${OLDPWD}/dist/paneldns-hostbill-${VERSION}.zip" paneldns-hostbill)
echo "dist/paneldns-hostbill-${VERSION}.zip"
```

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

Proprietary. Part of the PanelDNS product suite.