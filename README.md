# paneldns-hostbill

[![Latest Release](https://img.shields.io/github/v/release/hostingsimple/paneldns-hostbill)](https://github.com/hostingsimple/paneldns-hostbill/releases/latest) [![Release](https://github.com/hostingsimple/paneldns-hostbill/actions/workflows/release.yml/badge.svg)](https://github.com/hostingsimple/paneldns-hostbill/actions/workflows/release.yml) ![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)

HostBill module for selling DNS hosting with [PanelDNS](https://paneldns.com).

Each HostBill service gets its own PanelDNS account (a "sub-client"). HostBill's Create,
Suspend, Unsuspend, Terminate and package change set it up, pause it, delete it and change its
limits.

> **Upgrading from 2.5.3 or older?** The fields on each service moved in 2.6.0. Read "Upgrading"
> in [CHANGELOG.md](CHANGELOG.md) first.

## What is confirmed, and what is not

HostBill's developer guide is not public. The module is built from HostBill's
[public pages](https://hostbill.atlassian.net/wiki/spaces/DOCS) and
[sample modules](https://github.com/HostBill-zz/oop_devkit), and tested without a HostBill.

| Part | State |
|---|---|
| Test Connection, Create, Suspend, Unsuspend, Terminate, package change | Uses names HostBill documents |
| Limits from the order form | HostBill documents the form; the exact form of the values is not public |
| DNS manager for customers, sign-in button, usage figures | Built and tested; whether HostBill shows them is **not confirmed** |
| Staff buttons and details panel | Built and tested; whether HostBill shows them is **not confirmed** |
| Domain and client events, daily run | The work is built and tested; **not connected** to HostBill |

Try it on a test HostBill before you sell it.

## Requirements

- HostBill on PHP 8.1 or later
  ([HostBill's requirements](https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/53745197/System+requirements)),
  with the cURL and mbstring extensions. `intl` is needed for domains with accents.
- A PanelDNS reseller account on PanelDNS **3.104.1 or later**.
- An API token, see below.

### The API token

Create it in the PanelDNS dashboard, API Tokens. Only an owner or admin can. If your PanelDNS
offers the **billing** preset, use it. Otherwise choose:

| Permission | Needed for |
|---|---|
| `sub_clients:read`, `sub_clients:write` | Everything |
| `zones:read`, `zones:write` | Domains |
| `records:read`, `records:write` | Records |

- **Tokens expire, normally after 90 days. Everything stops then.** The billing preset can last up
  to 365 days when you limit it to the IP address of your HostBill server. Test Connection shows
  the days left. Put a reminder in your calendar.
- Do not limit the token to selected domains: it cannot set up customers then.

## Installation

1. Download the ZIP from the
   [Releases page](https://github.com/hostingsimple/paneldns-hostbill/releases).
2. Copy its `includes/` folder into your HostBill folder, so that
   `includes/modules/Hosting/paneldns/class.paneldns.php` exists.
3. In HostBill, go to **Settings → Apps → Add New App**, choose **PanelDNS** and fill in:

   | Field | What to enter |
   |---|---|
   | Hostname | The address of your PanelDNS, for example `https://my.paneldns.io`. HTTPS only, with a valid certificate, and not a private address. |
   | Access hash | The whole API token, for example `12\|pdns_…` |
   | Password | Leave empty. Put the token here only if Test Connection says that no token is set. |

4. Press **Test Connection**. It names what is wrong or missing.
5. In PanelDNS, choose a **default DNS server**, or enter a DNS Server ID on each product.
   Without one, new domains are saved but do not work.

## Product settings

| Setting | What it does | Default |
|---|---|---|
| Zone Limit | How many domains. `0` = no own limit | 5 |
| Max Records Per Zone | How many records per domain. `0` = no own limit | 100 |
| Send Welcome Email | Send it after Create | On |
| NS1 to NS4 Hostname | Your own nameserver names. Empty = those of your PanelDNS account | |
| SOA Email | Only fills in `{soa_email}` in the welcome email | |
| Auto-Create Zone on Domain Order | Add the domain of the order after Create. See "Domains" | On |
| Auto-Delete Zone on Domain Expiry | Remove a domain that expired. Not connected yet, see above | Off |
| Termination Grace Period (Days) | Suspend at Terminate and allow deletion after this many days, up to 365 | 0 |
| DNS Server ID | The PanelDNS server for new domains. Empty = the default in PanelDNS | |
| Service Name Shown to Customers | Used on customer pages and in the email | DNS Hosting |
| Allow Domains Not in the Client's Account | See "Domains" | Off |
| Records for New Domains | See below | |
| Welcome Email Subject, Welcome Email Text | Empty = the standard text. `\|` starts a new line | |

**Records for New Domains** is a list of `name type value`, separated by `|`:

```
@ A 203.0.113.10|www CNAME @|@ MX 10 mail.@|@ TXT v=spf1 mx -all
```

`@` is the domain itself. MX and SRV values start with the priority. Up to 20 records.

**The welcome email** can use `{firstname}`, `{lastname}`, `{service}`, `{nameservers}` and
`{soa_email}`. It is sent with PHP's `mail()`, because HostBill's public pages do not show how a
module sends mail. If your server cannot do that, switch it off and use a
[HostBill message template](https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/491931/Message+templates).

### Selling more domains or records

Add a **dropdown** or **radio** field to the product's
[order form](https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/377651504/Forms) with the
variable name `paneldns_zones` (domains) or `paneldns_records` (records per domain). Each option's
value is the limit, for example `10`, `25` or `unlimited`. Any other value uses the product's
limit. Fields a customer can type or slide in are ignored on purpose.

Place a test order and check the limit in PanelDNS before you sell it.

## Domains

A customer may add only domains that are active in their own HostBill account. HostBill's public
pages do not show how a module reads that list, so this check always says no for now. To let
customers add domains, switch on **Allow Domains Not in the Client's Account**. They can then add
any name that is still free in PanelDNS, including one they do not own.

The same rule holds for the domain a customer typed in an order.

## Fields on each service

| Field | What it is |
|---|---|
| username, password, domain | HostBill's own. The password is used once, at Create |
| Max Records Per Zone Override | Wins over the order and the product. `0` = not used |
| PanelDNS Sub-client ID | **The only link between the service and its PanelDNS account.** Set by Create |
| Deletion Date | Set by Terminate when there is a grace period |
| Zone Limit Override | Wins over the order and the product. `0` = not used |

## What each step does

| HostBill | PanelDNS |
|---|---|
| Create | Sets up an account. If the service has one, wakes it up with the current limits. If that one was deleted, sets up a new one |
| Suspend, Unsuspend | Pauses the account, or wakes it up |
| Terminate | Deletes the account and its domains, or suspends it when there is a grace period |
| Package change | Sends the new limits |

**Terminate deletes only when it is sure.** The module checks in HostBill's `hb_accounts` table
that no other live service uses the account. If one does, nothing changes. If the check is not
possible, the account is suspended and a message asks you to delete it in PanelDNS.

**Grace period.** After the deletion date, **Process Grace Expiry** or a daily run deletes the
account, if the service is still terminated and nothing else uses the account. As neither is
confirmed in HostBill, look in PanelDNS for suspended accounts from time to time.

**Password.** PanelDNS needs 15 characters or more, at most 72 bytes, and refuses passwords from
known leaks. If the HostBill password does not fit, the account gets a random one and Create says
so. The customer can use Forgot password.

### The email is already in use

If PanelDNS already has an account with the client's email, Create stops and says so. The module
never links an existing account by itself and never looks one up by email: HostBill does not check
who owns an email address.

To link an existing account, first make sure the customer owns it. A matching email is not proof.
Then enter its ID in **PanelDNS Sub-client ID**.

## Staff actions

Whether HostBill shows these as buttons is not confirmed.

| Action | What it does |
|---|---|
| Resend Welcome Email | Sends it again and says when it could not |
| Resync Status | Shows the account's status and counts |
| Bulk Sync | Lists the active and suspended services without an account, and what to do for each |
| Process Grace Expiry | Deletes accounts whose grace period is over |
| Move Old Fields | Moves one service's fields from the order of 2.5.3 |

## The customer's DNS manager

Whether HostBill shows it is not confirmed. It has:

- an overview with the number of domains, records and the nameservers;
- domains: add, delete, import and export a zone file;
- records: add, edit and delete A, AAAA, CNAME, MX, TXT, NS, SRV, CAA, PTR, TLSA, SSHFP, HTTPS and
  NAPTR. Other types can be edited but keep their type. Locked records cannot be changed;
- DNSSEC on and off, with the DS record for the registrar;
- a link to the full DNS panel.

A suspended customer can look but not change anything.

## Security

- Every request checks that the domain belongs to the service's own account. An ID from the
  browser is never trusted.
- Every change needs a form token that belongs to the session and the service, and a fresh check
  that the account is active.
- The API is called over HTTPS only, the certificate is always checked, and the address must be
  public. The token, passwords and sign-in links are never logged.
- Sign-in links are made with the stored Sub-client ID only, never with an email.
- Customer pages show no raw error text. The details are in the server's PHP error log, on lines
  that start with `[paneldns-hostbill]`.

## Development

```bash
git clone https://github.com/hostingsimple/paneldns-hostbill.git
cd paneldns-hostbill
php tests/module-test.php   # needs pdo_sqlite, no HostBill
php tests/zip-test.php      # builds the release ZIP; needs bash and zip
```

```
modules/servers/paneldns/class.paneldns.php   the module
shared/PanelDnsApi.php                        the API client
shared/LicenceCheck.php                       checks the PanelDNS subscription before Create
```

Pushing a tag `vX.Y.Z` runs the tests, builds the ZIP and publishes a release.

## License

Proprietary. Part of the PanelDNS product suite.
