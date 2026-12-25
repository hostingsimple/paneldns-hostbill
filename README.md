# paneldns-hostbill

[![Latest Release](https://img.shields.io/github/v/release/hostingsimple/paneldns-hostbill)](https://github.com/hostingsimple/paneldns-hostbill/releases/latest) [![Release](https://github.com/hostingsimple/paneldns-hostbill/actions/workflows/release.yml/badge.svg)](https://github.com/hostingsimple/paneldns-hostbill/actions/workflows/release.yml) ![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)

HostBill module for selling DNS hosting with [PanelDNS](https://paneldns.com).

Each HostBill service gets its own PanelDNS account (a "sub-client"). HostBill's Create,
Suspend, Unsuspend, Terminate and package change set it up, pause it, delete it and change its
limits.

> **Upgrading from 2.5.3 or older?** The fields on each service moved in 2.6.0. Read "Upgrading"
> in [CHANGELOG.md](CHANGELOG.md) first.

## What is confirmed, and what is not

**This version has not been run inside a real HostBill yet.** HostBill's current developer guide
is not public. The module is connected the way HostBill's public pages, its
[sample modules](https://github.com/HostBill-zz/oop_devkit) and a copy of its older guide
describe, and is tested without a HostBill.

| Part | Connected | Based on |
|---|---|---|
| Test Connection, Create, Suspend, Unsuspend, Terminate, package change | Yes | [Sample modules](https://github.com/HostBill-zz/oop_devkit) (2012) |
| DNS manager for customers | Yes, as a client function | [Older guide](https://web.archive.org/web/20120611053005/http://dev.hostbillapp.com/dev-kit/provisioning-modules/client-area/) (2012), [Client Functions](https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/352845825) (2026) |
| Staff panel and staff actions | Yes, on the service page | [Older guide](https://web.archive.org/web/20120611052958/http://dev.hostbillapp.com/dev-kit/provisioning-modules/admin-area/) (2012) |
| Daily task | Yes | [Older guide](https://web.archive.org/web/20120924071205/http://dev.hostbillapp.com/dev-kit/advanced-topics/adding-cron-to-your-modules/) (2012), [Task List](https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/491919/Task+List) (2026) |
| New, transferred, expired and deleted domains; changed client names | Yes | [Hooks](https://hooks.hostbillapp.com/) (2023) |
| Reading a client's domains | Yes | [API inside HostBill](https://api2.hostbillapp.com/local.html) (2025) |
| Welcome email through HostBill | Yes | [sendMessage](https://api2.hostbillapp.com/misc/sendMessage.html) (2025) |
| Limits from the order form | Yes | [Forms](https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/377651504/Forms); the exact form of the values is not public |
| Saving another service's own fields (Bulk Sync, Move Old Fields) | **No** | No public source |
| A login button outside the DNS manager | **No** | No public source for its name |
| Buttons next to Create and Suspend | **No** | No public source; the staff panel has them instead |
| Changing the nameservers of a domain | Yes, off by default | [domainEdit](https://api2.hostbillapp.com/domains/domainEdit.html), [getDomainDetails](https://api2.hostbillapp.com/domains/getDomainDetails.html); how a refusal by the registrar is reported is not public |
| Billing by usage | Yes, off by default | [meteredAddUsageBulk](https://api2.hostbillapp.com/invoices/meteredAddUsageBulk.html), [Metered Billing](https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/6160386/Metered+Billing); the file `billing/metered.yml` from the [older guide](https://web.archive.org/web/20120611053045/http://dev.hostbillapp.com:80/dev-kit/provisioning-modules/metered-billing/) (2012) |
| The client's language | Yes | [getClientDetails](https://api2.hostbillapp.com/clients/getClientDetails.html) |
| Call log | Yes, off by default | [Older guide](https://web.archive.org/web/20120927153324/http://dev.hostbillapp.com:80/additional-resources/errorevents-logging-in-hostbill/) (2012) |
| Synchronize | Yes | [Older guide](https://web.archive.org/web/20130424011528/http://dev.hostbillapp.com/dev-kit/provisioning-modules/account-synchronization/) (2013) |
| Importing accounts | Partly | The names of the columns come from a [public module](https://github.com/xephia-eu/hostbill-wispgg), not from HostBill |
| Rights of a client's extra contacts | Partly | HostBill has [rights per service and function](https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/1212784/Client+Contacts); how a module learns who is looking is not public |
| HostBill's own DNS Services, "Manage DNS" on the domain page | **No** | No public source |

If your HostBill does not offer one of the connected parts, the rest keeps working. **Test
Connection** and the staff panel say what is missing.

### Try this on a test HostBill first

On a copy of your HostBill, use **another PanelDNS account or token** than the live one: the
daily task can delete accounts.

1. Copy the files, add the App and press **Test Connection**. It should not say that HostBill's
   API or events are missing.
2. Order a service and run Create. Reload it: is **PanelDNS Sub-client ID** filled in?
3. Open the product's **Client Functions**. Is **DNS Manager** listed? Switch it on.
4. Sign in as the customer and open it. Do you see a page, not HTML code? Add, change and delete a
   record. If a form comes back without doing anything, HostBill may want its own form token. Do the
   main buttons have your theme's colour, and is every text easy to read? Look at the page on a phone
   too: each record should be a block with its buttons below it.
   Press **Open DNS control panel**: are you signed in, and does the browser show your own address?
   Press it on a domain's page too: does the panel open at that domain?
5. Sign in as another customer and open the address of that page. It must not show the first
   customer's domains.
6. Open the service as staff. Is there a **PanelDNS** panel, and do HostBill's own fields still look
   and work as before? Try each action. Try it too as staff with fewer rights.
7. Did the welcome email arrive, and is it in HostBill's email log?
8. Let the daily tasks run. Does the staff email have a part that starts with "PanelDNS, server"?
9. Terminate a service with a grace period of 1 day. Is **Deletion Date** saved? Is the account
   deleted after that day?
10. Register or transfer a domain for a client with a DNS service. Is it added? Then let it expire,
    with **Auto-Delete Zone on Domain Expiry** on.
11. Change a client's name. Does it change in PanelDNS?
12. Order with a choice of domains or records. Is the limit right in PanelDNS?
13. Add a domain that is in use elsewhere. Does the lookup find its records? This needs a server that
    may ask DNS. Try the search, Email service, Web redirects and Change history pages too, also on a phone.
14. Switch on **Customers Can Change Nameservers of Domains Registered Here** and change those of a test
    domain. Did the registrar get the change? Try one that the registrar refuses: what does the page say?
15. Give a client a language other than English in HostBill. Are the pages in that language?
16. Make an extra contact without rights to the service. Can the contact open the DNS manager or
    change anything? Do the same with rights to the service but not to **DNS Manager**, and to domains.
17. Use **Login as Client**. Does the link open that client's panel? It must not be in any HostBill log.
18. Switch on **Log Every PanelDNS Call**. Are the calls in the log of the service, without a token?
19. Order a second DNS service for the same client. Does Create work, and does each service show its
    own domains only?
20. Set up "Billing by usage" on a test product. Do both variables appear? After **two** daily tasks,
    is the amount that of one day, not of both added up?
21. Press **Synchronize** on a service, then suspend its account in PanelDNS and press it again. Does
    HostBill show the difference?
22. Import an account. Is **PanelDNS Sub-client ID** filled in, and is it with the right client?

To look up in HostBill's developer guide:

- how a module saves the fields of another service;
- the name of the method for a login button, and how to add buttons next to Create;
- how a module becomes a choice under **DNS Services**: the class it extends, its methods, and whether
  `getDNSZones` and `addDNSZone` then use it;
- how a module adds a link or page to a domain in the client area. Without code, HostBill can show
  a [Direct Link](https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/352845825);
- how a module learns that the visitor is an extra contact, and which rights that contact has;
- what `domainEdit` answers when the registrar refuses the nameservers;
- the keys of a row in `getAccounts()`, and how `metered.yml` looks today.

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
   `includes/modules/Hosting/paneldns/class.paneldns.php` exists, with the folders `admin`, `billing`,
   `cron`, `lang`, `lib`, `shared`, `templates` and `widgets` next to it.
3. In HostBill, go to **Settings → Apps → Add New App**, choose **PanelDNS** and fill in:

   | Field | What to enter |
   |---|---|
   | Hostname | **Your own portal address**, for example `https://dns.yourbrand.com`: customers see it. See [Choosing the hostname](#choosing-the-hostname). HTTPS only, with a valid certificate, and not a private address. |
   | Access hash | The whole API token, for example `12\|pdns_…` |
   | Password | Leave empty. Put the token here only if Test Connection says that no token is set. |

4. Press **Test Connection**. It names what is wrong or missing.
5. In PanelDNS, choose a **default DNS server**, or enter a DNS Server ID on each product.
   Without one, new domains are saved but do not work.
6. On each product, open **Client Functions** and switch on **DNS Manager**. Customers do not see
   it before that. If it is not listed, refresh the list of functions.

### Choosing the hostname

**Do this before customers use the module.** The main button of their pages, **Open DNS control
panel**, signs them in to PanelDNS, and their browser shows the address of that page.

**Recommended: your own portal address**, for example `dns.yourbrand.com`.

1. Set it up in PanelDNS under **Settings → Branding** and wait until it is verified and active
   ([White-labelling](https://devdocs.paneldns.com/portal/white-labelling)). Before that, HTTPS does
   not work on it.
2. Enter it as the hostname of the App.
3. Sign in as a customer and press **Open DNS control panel**. Does the browser show your address?

Customers then see only your brand. A recent PanelDNS uses your verified portal address for the
sign-in link even when the hostname here is another one. An older PanelDNS uses the hostname you
enter here.

**Otherwise** enter the address PanelDNS gave you, for example `https://my.paneldns.io`. Everything
works, but a customer who opens the DNS control panel may see that address.

## Product settings

| Setting | What it does | Default |
|---|---|---|
| Zone Limit | How many domains. `0` = no own limit | 5 |
| Max Records Per Zone | How many records per domain. `0` = no own limit | 100 |
| Send Welcome Email | Send it after Create | On |
| NS1 to NS4 Hostname | Your own nameserver names. Empty = those of your PanelDNS account | |
| SOA Email | Only fills in `{soa_email}` in the welcome email | |
| Auto-Create Zone on Domain Order | Add the domain of the order after Create, and new domains later. See "Domains" | On |
| Auto-Delete Zone on Domain Expiry | Remove a domain that expired or was deleted. See "Domains" | Off |
| Termination Grace Period (Days) | Suspend at Terminate and allow deletion after this many days, up to 365 | 0 |
| DNS Server ID | The PanelDNS server for new domains. Empty = the default in PanelDNS | |
| Service Name Shown to Customers | Used on customer pages and in the email | DNS Hosting |
| Allow Domains Not in the Client's Account | See "Domains" | Off |
| Records for New Domains | See below | |
| Welcome Email Subject, Welcome Email Text | Empty = the standard text. `\|` starts a new line | |
| Customers Can Change Nameservers of Domains Registered Here | See "Nameservers" | Off |
| Report Usage for Metered Billing | See "Billing by usage" | Off |
| Log Every PanelDNS Call | Writes each call to HostBill's log of the service, without tokens, passwords or sign-in links. For finding a problem; switch it off afterwards | Off |

**Records for New Domains** is a list of `name type value`, separated by `|`:

```
@ A 203.0.113.10|www CNAME @|@ MX 10 mail.@|@ TXT v=spf1 mx -all
```

`@` is the domain itself. MX and SRV values start with the priority. Up to 20 records.

**The welcome email** can use `{firstname}`, `{lastname}`, `{service}`, `{nameservers}` and
`{soa_email}`. It is sent through HostBill, or with PHP's `mail()` when your HostBill does not let
modules do that. You can also switch it off and use a
[HostBill message template](https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/491931/Message+templates).

### Selling more domains or records

Add a **dropdown** or **radio** field to the product's
[order form](https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/377651504/Forms) with the
variable name `paneldns_zones` (domains) or `paneldns_records` (records per domain). Each option's
value is the limit, for example `10`, `25` or `unlimited`. Any other value uses the product's
limit. Fields a customer can type or slide in are ignored on purpose.

Place a test order and check the limit in PanelDNS before you sell it.

### Billing by usage

The daily task can report how many domains and records each service has, for HostBill's
[Metered Billing](https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/6160386/Metered+Billing).

1. Set the product to metered billing. It offers **DNS domains** (`dns_domains`) and **DNS records**
   (`dns_records`). Set your prices.
2. **Switch on "Don't accumulate" for both.** The module reports the total of that day, every day.
   Without this, HostBill adds the days up, and a customer with 5 domains pays for 150 after a month.
3. Switch on **Report Usage for Metered Billing** on the product.
4. Check an invoice of a test service before you sell it.

A number that could not be read is not reported, and never as 0. Two services that use the same account
are left out. With more than 150 services on a server, each day does the next part.

## Domains

A customer may add only domains that are active in their own HostBill account. The same rule holds
for the domain a customer typed in an order. If the module cannot read the client's domains, the
answer is no.

With **Allow Domains Not in the Client's Account** on, customers can add any name that is still
free in PanelDNS, including one they do not own.

When HostBill reports that a domain was registered or transferred, the module adds it to the
client's active DNS service, if **Auto-Create Zone on Domain Order** is on. When a domain expired or
was deleted, the module removes it if **Auto-Delete Zone on Domain Expiry** is on and it is no
longer an active domain of the client. If HostBill no longer knows whose a deleted domain was, the
module leaves it; delete it in PanelDNS.

### Nameservers

A domain works here only when its nameservers point here. The domain's page says how, and can check it.

With **Customers Can Change Nameservers of Domains Registered Here** on, a customer can change them with one
button, for a domain that is active in their own HostBill account. HostBill then asks the registrar.
The page says "done" only when HostBill shows the new nameservers.

Keep this off if your clients have extra contacts who may not change domains: the module cannot see
who is looking.

When a client's name changes, the new name goes to PanelDNS. The email never does, because it is
the login.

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

**Grace period.** After the deletion date, HostBill's daily task or **Show Expired Accounts** deletes
the account and its domains, if the service is still terminated and nothing else uses the account.
Look in PanelDNS for suspended accounts from time to time.

**Password.** PanelDNS needs 15 characters or more, at most 72 bytes, and refuses passwords from
known leaks. If the HostBill password does not fit, the account gets a random one and Create says
so. The customer can use Forgot password.

### The email is already in use

If PanelDNS already has an account with the client's email, Create stops and says so. The module
never links an existing account by itself and never looks one up by email: HostBill does not check
who owns an email address.

To link an existing account, first make sure the customer owns it. A matching email is not proof.
Then enter its ID in **PanelDNS Sub-client ID**.

### Two DNS services for one client

A client can have more than one DNS service on the same server. The first account has the client's email.
The next service gets an account of its own, with its own domains and limits and without a password: the
customer opens it from HostBill. Its name ends with the number of the service. This needs PanelDNS
3.245.0 or later; on an older one Create says that the email is already in use.

### Importing accounts

HostBill can import the accounts that are in PanelDNS already. **Check the client of each one before you
import it.** HostBill may match them by email, and a matching email is not proof.

## Staff actions

Open a service in HostBill. The **PanelDNS** panel below the account details shows the account's
status, domains and records. **PanelDNS actions** opens a page with:

| Action | What it does |
|---|---|
| Login as Client | Gives a link that signs you in to the DNS control panel as this client. It works once, for a minute. What you change there is changed for the client |
| Resend Welcome Email | Sends it again and says when it could not |
| Resync Status | Shows the account's status and counts |
| Bulk Sync | Lists the active and suspended services without an account, and what to do for each |
| Show Expired Accounts | Lists the accounts whose grace period is over; a second button deletes the ones in the list |

Bulk Sync and Show Expired Accounts work on all services of the same server. Anyone who can open a
service in HostBill can use the actions.

Services from 2.5.3 or older: the module cannot save moved fields itself, so move them by hand. See
"Upgrading" for 2.6.0 in the changelog.

**Every day** the module deletes accounts whose grace period is over, compares the status of each
service with PanelDNS and checks the API token. It changes no status. HostBill emails the result
to staff with its other daily results.

## The customer's DNS manager

Customers open it as **DNS Manager** on their service. It has:

- **Open DNS control panel**, the main button: it signs the customer in to the full panel, where
  everything can be done. On a domain's page it opens that domain (PanelDNS 3.245.0 or later). They
  see [your portal address](#choosing-the-hostname) there;
- **Quick edit**, for a small change without leaving HostBill. The rest of this list is part of it.
  If the panel does not open, the customer is offered Quick edit;
- an overview with the number of domains, records and the nameservers;
- domains: add, delete, import and download a zone file. Delete asks first on a page of its own. An
  import replaces the domain's records, so the customer has to confirm that the file is complete;
- records: search, add, edit and delete A, AAAA, CNAME, ALIAS, MX, TXT, NS, SRV, CAA, PTR, TLSA, SSHFP,
  HTTPS and NAPTR. Other types can be edited but keep their type. Locked records cannot be changed;
- copy records: looks up the records a domain has now, so that they can be added before it moves, up to
  20 at a time;
- nameservers: where the domain points now, and how to change that. See "Nameservers";
- email service: the records for Google Workspace or Microsoft 365. Each change is shown first;
- web redirects, if your PanelDNS plan has them;
- change history of the last 90 days, with Undo (PanelDNS 3.245.0 or later);
- the end date of the website's security certificate and the number of DNS lookups, if your plan has them;
- DNSSEC on and off, with the DS record for the registrar.

A suspended customer can look but not change anything.

**Notes.** Customers can write a note on a record. In PanelDNS it starts with `Customer note: `. Only notes
that start with this are shown to the customer, so a note of your own stays private.

**Languages.** English, German, French, Spanish, Portuguese and Brazilian Portuguese, by the language of the
client in HostBill. All others see English. The texts are in `lang/`, translated by a computer: let someone
who speaks the language read them. Staff pages, logs and the standard welcome email are in English.

**Extra contacts.** Which contacts can open the DNS manager is up to HostBill's own rights for the service.
Whoever can open it can use all of it.

The pages take the colour of their main buttons from your theme and follow a dark theme. The rest of
the look is in `templates/dns.css`; an update of the module replaces that file.

## Security

- Every request checks that the domain belongs to the service's own account. An ID from the
  browser is never trusted.
- Every change needs a form token that belongs to the session and the service, and a fresh check
  that the account is active.
- The API is called over HTTPS only, the certificate is always checked, and the address must be
  public. The token, passwords and sign-in links are never logged.
- Sign-in links are made with the stored Sub-client ID only, never with an email.
- Web redirects belong to the whole PanelDNS account. The module compares the domain of each one before it
  shows, changes or deletes it.
- Records found by a lookup, and changes for email or nameservers, are worked out again on the server:
  a form cannot bring in its own.
- Customer pages show no raw error text. The details are in the server's PHP error log, on lines
  that start with `[paneldns-hostbill]`.

## Development

```bash
git clone https://github.com/hostingsimple/paneldns-hostbill.git
cd paneldns-hostbill
php tests/module-test.php   # needs pdo_sqlite, no HostBill
php tests/features-test.php # the features of 2.9.0
php tests/hostbill-test.php # what HostBill calls, against classes shaped as its pages describe
php tests/zip-test.php      # builds the release ZIP; needs bash and zip
```

```
modules/servers/paneldns/class.paneldns.php   the module, with the events
modules/servers/paneldns/widgets/dns_manager/ the customer's page
modules/servers/paneldns/admin/, templates/   the staff panel and actions
modules/servers/paneldns/templates/dns.css    the look of all pages; dns.js goes with it
modules/servers/paneldns/cron/                the daily task
modules/servers/paneldns/lib/                 records, texts, and the pages of Quick edit
modules/servers/paneldns/lang/                the customer's texts, one file per language
modules/servers/paneldns/billing/metered.yml  the variables for metered billing
shared/PanelDnsApi.php                        the API client
shared/LicenceCheck.php                       checks the PanelDNS subscription before Create
```

Pushing a tag `vX.Y.Z` runs the tests, builds the ZIP and publishes a release.

## License

Proprietary. Part of the PanelDNS product suite.
