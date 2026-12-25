# Changelog

## v2.9.1 — 2026-12-25

One small fix. **Nobody has run this version inside a real HostBill yet.** No setting or saved field
changed.

- **Copy the records of a domain (SCAN-01)** now has room for one more lookup. For a domain with four or
  more other host names of its own, such as several mail servers, the last lookup could be left out. The
  page then said that some records may be missing.

## v2.9.0 — 2026-12-25

More that customers can do in Quick edit, and more for staff and billing. **Nobody has run this version
inside a real HostBill yet**: README.md has a list to go through on a test copy. No saved field changed.

Upgrading: copy all files. There are three new folders: `billing`, `lang` and `lib`. The three new
settings are off. **Open DNS control panel** is still the main button on every page.

### Customers

- **Copy the records of a domain (SCAN-01).** After a domain is added, or later from its page, the
  module looks up which records it has now and the customer ticks which to add. DNS gives no full list,
  and the page says so.
- **Easier record forms (RECORD-FORM-01).** SRV, CAA, TLSA and SSHFP have a field for each part.
  ALIAS records can be added.
- **Notes on records (RECORD-NOTE-01).** Customers can write a note on a record. They see only their own
  notes, never one that you wrote in PanelDNS.
- **Nameservers (NS-CHANGE-01).** A page checks whether the domain points here. With the new setting
  **Customers Can Change Nameservers of Domains Registered Here**, one button changes the nameservers
  of a domain the client bought from you. It shows them before and after, and asks about DNSSEC first.
- **Google Workspace and Microsoft 365 (EMAIL-SETUP-01).** The module shows which records it will add,
  change and delete, and does it after a click.
- **Search (SEARCH-01)** in long lists of domains and records, which now come in pages.
- **Web redirects (REDIRECTS-01)** send a web address on to another one, if your PanelDNS plan has them.
- **Change history with Undo (HISTORY-01)** for the records of the last 90 days.
- **Certificates and lookups (ZONE-INFO-01).** A domain's page says when its website's security certificate
  ends, and how many DNS lookups there were in the last 24 hours. That is a total, without addresses
  of visitors.
- **Other languages (LANG-01):** German, French, Spanish, Portuguese and Brazilian Portuguese, by the
  language of the client in HostBill. They were translated by a computer.

### Staff and billing

- **Login as Client (STAFF-LOGIN-01)**, a new staff action, gives a link into the customer's DNS control
  panel. It works once, for a minute, and is not logged.
- **Call log (API-LOG-01).** With **Log Every PanelDNS Call** on, each call is in HostBill's log of the
  service, without tokens, passwords or sign-in links.
- **Two DNS services for one client (SECOND-SERVICE-01).** The second service gets an account of its
  own, instead of an error about the email. The customer opens it from HostBill only.
- **Metered billing (METERED-01).** With **Report Usage for Metered Billing** on, the daily task
  reports the number of domains and records of each service. Read "Billing by usage" in README.md first:
  one setting of HostBill must be right, or customers pay too much.
- **Synchronisation and import (SYNC-01).** HostBill's Synchronize sees whether an account is active,
  suspended or gone. An imported account brings its email and its Sub-client ID.
- **SOA Email** now says in its name that it is only used in the welcome email.

### Not in this version

Being a choice under HostBill's own **DNS Services**, and a "Manage DNS" link on the domain page.
HostBill has no public description of how a module does that.

## v2.8.1 — 2026-12-25

Two small changes to the customer's DNS manager. **Nobody has run this version inside a real HostBill
yet.** No setting or saved field changed.

- **The panel opens at the domain (ZONE-LINK-01).** On a domain's page, **Open DNS control panel** now
  opens the panel at that domain, not at the list. It needs PanelDNS 3.245.0 or later; an older one
  still opens the list. A domain that is gone, or is not the customer's, does not open the panel.
- **Import lists only domains that can take a file (IMPORT-LIST-01).** Paused domains, and domains
  whose records are copied from another server, are left out, and the page says so. Such an import is
  also refused before anything is sent to PanelDNS; the text the customer pasted is kept.

## v2.8.0 — 2026-12-25

A new look for the customer and staff pages. **Nobody has run this version inside a real HostBill
yet**: README.md has a list to go through on a test copy. No setting or saved field changed.

**The main button has changed (PANEL-FIRST-01).** It is now **Open DNS control panel**, on every page
of the customer's DNS manager. It signs the customer in to the full panel, as the link to the full DNS
panel did before. The pages inside HostBill are all still there, now called **Quick edit**.

Upgrading: copy all files. The look is in two new ones, `templates/dns.css` and `templates/dns.js`.
More customers will now open the panel, so check first which address they see there: see "Choosing the
hostname" in README.md.

### Customers

- **If the panel does not open**, the page says so and offers Quick edit, for the same domain.
- **Records come first on a phone (PHONE-FIRST-01).** A notice and the nameservers are one line each
  that opens, and Download, Import and Delete are behind "More", next to "Add a record".
- **One look for all pages (LOOK-01).** Every page has the same menu line and a heading with its main
  button. Each status has a colour and a word. The main colour comes from your own theme, and the
  pages follow a dark theme.
- **Records** read as type, name and value. The form for a new record opens from a button above the
  list, and changing a record uses the same place. The TTL shows only when it is not 3600.
- **Delete asks on a page of its own (DELETE-ASK-01)**, for a domain and for a record. It no longer
  depends on a pop-up of the browser, which did not ask at all without JavaScript.
- **Add a domain** lists the customer's domains with a button each, and leaves out those that are
  here already.
- **Import** is also on the page of a domain, with that domain chosen. Export is now called Download.
- A second click no longer sends a form twice.

### Staff

- The PanelDNS panel is one card with the status, the use of the plan and the domains.
- Expired accounts are in a table, with the button that deletes them below it.

## v2.7.1 — 2026-12-25

Makes the screens easier and safer to use. **Nobody has run this version inside a real HostBill
yet**: README.md has a list to go through on a test copy. No setting or saved field changed.

### Customers

- **Records and domains on a phone (PHONE-01).** Each record is a block of its own, with its buttons
  in view. Buttons are larger, and one that is on every row says which row it is for.
- **Adding a record (RECORD-HELP-01).** Each type says what it is for, the usual ones come first and
  the form shows an example. The priority shows only for MX and SRV, and the TTL is folded away.
- **A refused record (FORM-ERROR-01)** says why in its own form, with the cursor in that field.
- **An import needs a tick (IMPORT-CONFIRM-01)** that the file has every record to keep. The page
  says first that an import replaces the domain's records, and how to save a copy.
- **Nameservers come with steps (NS-STEPS-01):** first the records, then the change at the registrar.
  The standard welcome email says so too. A welcome text of your own stays as it is.
- **A full plan says so (PLAN-FULL-01)** instead of offering Add a domain.
- Deleting a record asks with its type, name and value. Switching DNSSEC on says first that the
  registrar needs a DS record afterwards. The reason a domain is paused is on the page, not in a tip.

### Staff

- **Accounts are deleted only after you saw them (GRACE-LIST-01).** On the actions page, **Show
  Expired Accounts** replaces Process Grace Expiry. It lists the accounts; a second button deletes
  just those. The daily task works as before.
- The actions page says which actions are for one service and which for the whole server.
- The panel shows the status of a domain that is not active.

## v2.7.0 — 2026-12-25

Connects the parts that 2.6.0 had built but not connected. Each uses a name or format from a
HostBill page, sample or older guide; the sources are in README.md. **Nobody has run this version
inside a real HostBill yet**: README.md has a list to go through on a test copy.

### Upgrading

Coming from 2.5.3 or older, read "Upgrading" for 2.6.0 below first.

1. Copy **all** new files, including the folders `admin`, `cron`, `templates` and `widgets`.
2. On each product, open **Client Functions** and switch on **DNS Manager**.
3. Look at your terminated services before the first daily task: accounts whose Deletion Date has
   passed, and that nothing else uses, are now deleted by it.
4. A test copy of your HostBill needs its own PanelDNS account or token.

### Added

- **DNS manager as a client function (WIDGET-01).** Customers open it on their service.
- **Staff panel and actions (STAFF-01).** The service page shows the account, and a link to Resync
  Status, Resend Welcome Email, Bulk Sync and Process Grace Expiry. The actions page opens only for
  a service that the person opened in HostBill, and every action needs a form token.
- **Daily task (CRON-01).** Deletes accounts whose grace period is over, compares statuses and
  checks the API token, for each server. HostBill emails the result to staff.
- **Domain and client events (EVENTS-01).** Registered and transferred domains are added, expired
  and deleted ones removed, as the product says. A changed client name goes to PanelDNS, the
  email never.
- Test Connection and the staff panel say when this HostBill does not offer events or its API.

### Changed

- **A client's domains are read from HostBill (API-INT-01).** Customers can add their own active
  domains, and the domain of an order is added, without "Allow Domains Not in the Client's
  Account". If the list cannot be read completely, the answer is still no.
- **The welcome email goes through HostBill (MAIL-01)**, and through PHP's `mail()` only when
  HostBill does not offer that.
- The module connects by itself when HostBill has not called `connect()` (CONNECT-02).

### Not connected

No public HostBill source describes these, so nothing was guessed: saving the fields of another
service (Bulk Sync still lists what to do by hand, and Move Old Fields is not on the actions page),
a login button outside the DNS manager, buttons next to Create and Suspend, and usage figures.

## v2.6.0 — 2026-12-25

**Read "Upgrading" before you install this version: the fields on each service moved.**

HostBill's developer guide is not public. This version uses only what HostBill's public pages
and samples show. The pages, buttons and jobs listed under "Not confirmed in HostBill" are
built and tested on their own, but nobody has seen them inside a HostBill yet.

### Upgrading

1. **Back up your HostBill database.**
2. **Write down the PanelDNS fields of your services.** Their places changed, because HostBill's
   own samples use the first three for user name, password and domain (FIELDS-01):

   | Field | Up to 2.5.3 | From 2.6.0 |
   |---|---|---|
   | 1 | PanelDNS Sub-client ID | User name |
   | 2 | Deletion date | Password |
   | 3 | Zone Limit Override | Domain |
   | 4 | Max Records Per Zone Override | The same |
   | 5 | | PanelDNS Sub-client ID |
   | 6 | | Deletion Date |
   | 7 | | Zone Limit Override |

3. **Copy the new files over the old ones.**
4. **Move the fields on every service:** the old field 1 to "PanelDNS Sub-client ID", the old
   field 2 to "Deletion Date" and the old field 3 to "Zone Limit Override". Then put the user
   name, password and domain back in fields 1 to 3, or leave them empty. If your HostBill shows
   a **Move Old Fields** button, it does this for one service; check the result. Until a service
   is moved, Create, Suspend, Unsuspend, Terminate and package changes stop with a message and
   change nothing.
5. **Check the App.** The address must be `https://` with a certificate that is valid. The
   setting to switch the certificate check off is gone. Press **Test Connection** and read what
   it says about the token.
6. **Check your products.**
   - A Zone Limit or Max Records that is empty or not a number now means the default (5 and
     100). Enter `0` for "no own limit".
   - **Allow Domains Not in the Client's Account** is off. HostBill's public pages do not show
     how a module reads a client's domains, so for now customers can add a domain, and the domain
     of a new order is added, only when you switch it on. With it on, a customer can add any name
     that is still free in PanelDNS.

### Added

- **Setup check (SETUP-CHECK-01).** Test Connection says which permission of the API token is
  missing and what stops working without it, when the token expires, whether it is limited to
  selected domains, and whether PanelDNS has a default DNS server. An older PanelDNS that cannot
  answer this is still accepted.
- **Sell more domains and records (ORDER-OPTIONS-01).** Add a dropdown or radio field to the
  product's order form with the variable name `paneldns_zones` or `paneldns_records`. Its option
  values are the limits; `unlimited` removes the limit. Any other value, and any field a customer
  can type in, uses the product's limit. A staff override on the service always wins.
- **Records for new domains (DEFAULT-RECORDS-01).** A product setting: `name type value`,
  separated by `|`, for example `@ A 203.0.113.10|www CNAME @|@ MX 10 mail.@`. Up to 20.
- **DNS server per product (ZONE-SERVER-01).**
- **Customers pick from their own active domains (PICK-DOMAIN-01, DOMAIN-OWN-01).** The name is
  checked again when the form is sent. See step 6 above for what still has to be connected.
- **Your own service name and welcome email (BRAND-01, WELCOME-01).** Three product settings.
- `ci.yml`: tests on PHP 8.1 to 8.5 and a check of the release ZIP, for every pull request and
  before every release.

### Changed

- **Customer pages never name PanelDNS**, and API messages are put into the customer's words.
  The original goes to the server's error log. The exported zone file has no PanelDNS comment.
- **Terminate deletes only when it is sure (DELETE-SAFE-01).** Deleting an account deletes its
  domains. The module first checks in HostBill's `hb_accounts` table that no other live service
  uses the account. If one does, the account is left alone. If it cannot check, it suspends the
  account and tells you to delete it in PanelDNS. The delayed deletion reads the service again
  just before each deletion, and keeps the account when anything cannot be confirmed.
- **Bulk Sync reads the right table and guesses nothing (DB-01, BULK-LIMITS-01).** It lists the
  services without an account and what to do for each. HostBill's public pages do not show how a
  module saves another service's fields, so it asks you to run Create on them.
- **A domain is removed only when the client's domains can be read** and it is not an active one of
  them. Until then "Auto-Delete Zone on Domain Expiry" removes nothing.
- **Staff messages say why** PanelDNS refused, instead of pointing to a log.
- **The welcome email has no login link.** The link worked for 60 seconds only. A failure to
  send is now reported and never undoes Create.
- **A client's language is not sent any more**: PanelDNS ignored it.
- The API client speaks HTTPS only, always checks the certificate, connects only to a public
  address it has checked, and waits when PanelDNS asks it to.

### Fixed

- `connect()` reads the address as `hostname` or `host`, and takes any parameter type
  (CONNECT-01).
- Create on a service whose account was deleted sets up a new account, and Create on an existing
  one applies the current limits (RETURN-01). Create and Unsuspend clear the deletion date.
  Terminate succeeds when the account is already gone.
- A domain that PanelDNS put on no DNS server was shown as added. It now says it is not live yet,
  and staff are told what to set.
- Each domain shows its own nameservers (ZONE-NS-01).
- The record count for all domains was compared with the limit per domain (RECORDS-LIMIT-01).
- Locked records had Edit and Delete buttons, and editing a record type the form does not know
  could turn it into an A record (RECORD-LOCK-01).
- Switching DNSSEC off said "disabled" while it was still on. It now asks to remove the DS record
  first and says when it is waiting for the registrar (DNSSEC-OFF-01).
- A change that waits for approval was shown as done (APPROVAL-01).
- A refused form lost what was typed, the edit form stayed open after saving, and changing an MX
  record to another type kept its priority (FORM-KEEP-01, PRIORITY-CLEAR-01).
- An expired form showed a bare error page (FORM-EXPIRED-01).
- Suspended customers saw edit buttons. They now see their DNS without them, and every change is
  refused (SUSPEND-01).
- The licence message said PanelDNS could not be reached when it had refused.

### Not confirmed in HostBill

These work when they are called. Whether HostBill calls them, or shows them, has to be checked
with its developer guide or a real installation:

- the customer's DNS manager (`clientArea()`), its sign-in button (`ssoLogin()`) and the usage
  figures (`getUsage()`);
- the staff buttons (Resend Welcome Email, Resync Status, Bulk Sync, Process Grace Expiry, Move
  Old Fields) and the details panel (`getServiceDetails()`);
- adding and removing domains when they are registered or expire, and sending a changed client
  name (`domainReady()`, `domainGone()`, `clientChanged()`);
- a daily run (`dailyJob()`): until something calls it, accounts whose grace period is over are
  not deleted by themselves;
- the exact form of the customer's choices from the order form.

## v2.5.3 — 2026-12-24

### Fixed

- **Create failed for a service password of 12 to 14 characters (PASS-03).** PanelDNS raised
  its rule for new passwords to at least 15 characters and at most 72 bytes; the module still
  let 12 to 255 characters through, and PanelDNS answered 422. The module now checks the
  current rule and, as before, replaces a password that does not fit with a random one and
  tells the admin.
- **Create failed for a password found in a known data leak (PASS-03).** Only PanelDNS can
  tell, so when it refuses the password and nothing else, Create sends the same request once
  more with a random password and shows the same message.
- **The User-Agent said 1.0.0 (UA-VERSION-01).** Every API call sent
  `paneldns-hostbill/1.0.0`. It now sends the module version. The `paneldns-hostbill/` prefix
  is unchanged.

### Tests

- New `php tests/module-test.php`: a standalone script (no HostBill, no Composer) for the
  password rule, the single retry and the version strings. It is not part of the ZIP.

## v2.5.2 — 2026-11-30

Smaller fixes found while fixing 2.5.1, each checked against the PanelDNS 3.153.0 Reseller
API source.

### Fixed

- **The client saw PanelDNS's raw error text (ERR-LEAK-01).** The zones and records pages and
  every mutation flash showed the API's error verbatim. On a 5xx that can be DNS-provider
  exception text (internal hosts, paths, provider responses), and on status 0 the cURL error
  names the host. As paneldns-reseller-whmcs 1.9.6: `clientError()` shows "The DNS server
  could not complete this request. Please try again later." for status 0 and 5xx and writes
  the detail to the server error log. A 4xx (validation, quota, not found, a rate limit) is
  still shown, capped at 256 characters, and the module's own messages are unchanged.
- **The consent banner and the zone list's Records column read fields the API never returns.**
  `requires_consent` and `portal_sso_url` are not in `SubClientApiResource`, and
  `record_count` is not in `ZoneApiResource` (the column always said 0). Both are removed.
- **The zone-delete confirm used `addslashes(h($name))` inside a JavaScript string
  (JS-ESC-01).** That is HTML escaping in a JS context: the browser decodes `&#039;` back to
  `'` before the script runs, so only the zone-name regex kept it safe. The literal is now
  built by `jsString()` (`json_encode` with `JSON_HEX_TAG|APOS|QUOT|AMP`) and HTML-escaped for
  the attribute.
- **Auto-delete looked the zone up with `search=` and an ignored `per_page=5`
  (ZONE-LOOKUP-01).** `search` is a substring match and `/zones` pages at a fixed 50, so with
  more than 50 zones containing the domain the exact zone could be missed and the delete
  skipped. It now uses `?name=` (exact, lower-cased) with `sub_client_id`, still checks the
  name and sub-client of the result, and logs a failed lookup instead of treating it as
  "already gone".
- **Cache keys (CACHE-KEY-01).** The static summary cache was keyed by sub-client id only,
  and ids repeat across PanelDNS servers; it is now keyed by the server's `identityHash()` and
  the id. The nameserver cache stored the resolved list, product overrides (option4–7)
  included, under the server alone, so two products on one server with different overrides
  showed whichever rendered first. Overrides are read fresh; only the org's list is cached.
- **The admin service details sent `per_page=20` (ADMIN-PAGE-01).** `/zones` ignores it (fixed
  50), and "… and more" appeared whenever 20 or more came back. It now shows the first page
  and "… and N more" from `meta.total`. The client overview's zone-health widget dropped the
  same ignored parameter.
- **A refused zone name showed PanelDNS's wording (ZONE-OWN-03).** A 409 ("Zone already
  exists.", which can be another customer's zone in the same org) or a 422 about the name
  being taken or overlapping now shows only "This zone name is unavailable.", as
  paneldns-reseller-whmcs does since 1.9.5; the detail goes to the error log. Other
  refusals (zone limit, plan restrictions) are shown as before, and 5xx goes through
  ERR-LEAK-01.
- **No welcome email at all when the SSO link could not be minted (WELCOME-NOLINK-01).** The
  email is now sent without the link: it gives the portal URL and says to sign in from the
  client area or use Forgot password, and the mint failure goes to the error log. **Resend
  Welcome Email** mints once (it minted twice), tells the admin when the resend had no link,
  and still refuses for a platform-administrator account.

### Tested

The standalone stub script from 2.5.1, extended (not committed): **80 passed** (the 30 from
2.5.1, kept passing, plus 50 new). It covers `clientError()` on 0/5xx/4xx with the error-log
check, the zones, records and import pages hiding 5xx detail, the delete confirm parsed back
out of the rendered HTML with a zone name holding `'`, `"`, `</script>` and `&`, the overview
and admin panel requests, the auto-delete lookup (exact name, error, empty, another
sub-client's zone), both caches across two servers and two products, the welcome email
and resend with and without a link, and zone create's 409, name-conflict 422, zone-limit
422 and 502 replies. `php -l` on every changed file. Not run on a live
HostBill install.

---

## v2.5.1 — 2026-11-30

API parity with PanelDNS 3.152.0. Each fix was checked against the PanelDNS Reseller API
source.

### Fixed

- **Zone import never worked (IMPORT-API-01).** `POST /api/v1/zones/{id}/import` requires
  `zone_file`; the module sent `bind`, so every import failed validation. It also allowed
  512 KB where PanelDNS accepts 51,200 characters, and read `data.imported`, which the
  endpoint does not return (`data` is null). It now sends `zone_file`, refuses a longer file
  before sending (counted in characters, `maxlength` on the textarea) and says
  "Zone file imported.". The form no longer says the import only adds records: some DNS
  servers replace records that are not in the file.
- **Account import listed only 50 sub-clients (PAGE-01).** `getAccounts()` sent
  `per_page=100` and stopped on a page shorter than 100 rows. `/api/v1/sub-clients` pages at
  a fixed 50 and ignores `per_page`, so the first page always looked like the last. It now
  pages by the API's `meta` (`page`, `per_page`, `total`) through the new
  `PanelDnsApiHb::getAllPages()`, up to 100 pages.
- **Zone list and import picker showed 50 zones; the records page 200 records (PAGE-01).**
  They read one page. All three read every page now; records at 500 per page.
- **Create failed for a service password under 12 characters (PASS-02).** PanelDNS requires
  12 to 255 characters and answered 422. A password outside that range is now replaced with
  a random 32-character one, and Create's info message tells the admin. The customer signs
  in by SSO (client area, welcome email) or Forgot password; the welcome email now says so.
- **Nameservers could be unverified white-label names (NS-EFFECTIVE-01).** The service info
  message, welcome email and nameserver cards read `nameservers` from
  `GET /api/v1/org/nameservers`, the configured white-label names whether verified or not.
  They now read `effective` (verified white-label, else the server group's, else the
  platform defaults) and fall back to `nameservers` on servers older than 3.152.0. Product
  NS overrides (option4–7) still win.
- **A refused zone delete said "Zone deleted." (DELETE-WARN-01).** A 200 with a `warning`
  (deleted in PanelDNS, the DNS server refused, the nightly purge retries) now shows the
  warning. Found in this pass, not in the original list.

### Changed

- `PanelDnsApiHb::shapeResponse()` results carry `meta` and `warning`.
- README: the token scopes are `sub_clients:read/write`, `zones:read/write` and
  `records:read/write` (the embedded DNS manager and domain zone hooks need the zone and
  record scopes), and the token is the whole `<id>|pdns_…` value. option10 "Auto-Delete
  Zone on Domain Expiry" deletes the domain's zone on `terminateDomain()`; it never governed
  service termination, and since PanelDNS 3.106.1 deleting a sub-client deletes its zones
  server-side except Panel Sync zones. The import path is `/zones/{id}/import`.

### Tested

A standalone script with `HostingModule` stubbed and the HTTP layer replaced by a
`PanelDnsApiHb` subclass (not committed): **30 passed**. It covers paging (3 pages, no
`meta`, the page bound, a failure part-way through `getAccounts()`), the zone list, picker
and records page, `effective` versus `nameservers` and product overrides, the import field,
cap and multibyte count, the password rule and a full `doCreate()` with a short password, and
the zone-delete warning. `php -l` on every changed file. Not run on a live HostBill install.

---

## v2.5.0 — 2026-11-17

Security release. **Upgrade promptly, and run PanelDNS 3.104.1 or later.**

### Security

- **Bulk Sync no longer links services to existing sub-clients by email (SEC-LINK-01,
  critical).** For each service with no Sub-client ID, Bulk Sync searched PanelDNS for a
  sub-client with the client's email and stored the first exact match. HostBill does not
  verify client email addresses, so anyone could sign up with another customer's email,
  and the next Bulk Sync handed them that customer's sub-client. The SSO link and the
  embedded DNS manager both follow the stored ID, so that meant full control of the
  victim's DNS zones. Bulk Sync now:
  - creates a new sub-client for an unlinked service and stores the ID PanelDNS issued for
    it, as before;
  - **reports** any service whose email matches an existing sub-client, or whose create is
    refused because the email is taken, and leaves it unlinked. The admin message lists each
    service and the matching sub-client ID. Linking is a manual step: confirm the customer
    owns that sub-client, then enter its ID in the service's **PanelDNS Sub-client ID** field.
  - says `needs manual review N` where it used to say `linked N`.

  Services linked by an earlier Bulk Sync run keep their stored ID. **Review them:** for
  each service that Bulk Sync linked rather than created, confirm the HostBill client
  really owns that sub-client.
- **Create explains an email conflict (SEC-LINK-01).** When PanelDNS refuses a new account
  because its email is already in use (422 on the Reseller API; 409 `owner_email_exists` /
  `user_email_exists` on the Platform API), the admin now sees "A PanelDNS account already
  uses `<email>`. For security, the module will not attach an existing PanelDNS account to
  this service automatically. Use a different client email, or link the service manually…"
  instead of a generic failure. The module never retries with a modified email and never
  looks the existing account up to attach it.
- **SSO never takes a client-controlled identity (SEC-SSO-01).** `PanelDnsApiHb::mintOrgSsoToken()`
  no longer accepts or forwards a `user_email`. The module never called it, but the
  parameter let any caller choose which PanelDNS user an SSO token logged in as. Sub-client
  SSO was already minted by the stored sub-client ID only.
- **SSO refusal for platform admins is reported clearly.** A 403
  `sso_refused_platform_admin` from PanelDNS 3.104.1+ shows the customer "PanelDNS refused
  single sign-on for this account. Please contact support.", logs the reason, and tells the
  admin on **Resend Welcome Email** that the linked account is a platform administrator.
  The welcome email is skipped in that case.
- **Client profile sync no longer sends the email (SEC-LINK-01).** `updateClient()` sent the
  HostBill client's email in its PATCH. PanelDNS already ignored it (the sub-client's email
  is its login identity and is not patchable over the Reseller API), so nothing changes in
  practice; the module no longer pushes an unverified email toward an account identity.
  Change a sub-client's email in PanelDNS.

### Changed

- `PanelDnsApiHb` results now carry `reason` (PanelDNS's refusal code, e.g.
  `owner_email_exists`) and `errors` (per-field validation messages) on failure, via the
  new `PanelDnsApiHb::shapeResponse()`.
- Bulk Sync fetches the legal-terms version once per run instead of once per service, and
  its per-row error log names the service ID rather than the client email.

### Requirements

- **PanelDNS 3.104.1 or later.** This module uses the Reseller API, where sub-client emails
  were already unique per org, so the module is safe against older servers. But PanelDNS
  before 3.104.1 still attaches an existing account when a Platform API caller creates an
  org with that account's email, and still issues SSO for platform admins. Upgrade the
  PanelDNS server too.

---

## v2.4.0 — 2026-08-27

Licence enforcement is now active. Previously this module enforced nothing.

### Changed

- **Licence gate enabled in `doCreate()`.** The gate existed but was commented out, marked
  "enable when shipping as a paid module", so an install with no active PanelDNS
  subscription was never blocked from provisioning.
- **The commented line was also wrong** and would have broken every install if enabled as
  written. It passed the literal `'reseller'`; the server emits `'whmcs-reseller'`
  (`REQUIRED_MODULE_RESELLER`). Verified against a live PanelDNS v3.91.8 server with the org
  on an active plan:

  | slug passed | result |
  |---|---|
  | `'reseller'` (as commented) | locked — "status: active (module not unlocked)" |
  | `'whmcs-reseller'` (constant) | UNLOCKED — "Subscription active" |

  The error a mismatch produces is indistinguishable from an expired plan, so the customer
  would check their invoice instead of reporting a bug. It now passes the constant, never a
  literal, so it cannot drift again.
- **Only provisioning is gated.** Suspend, unsuspend, cancel and every read path stay open,
  so a lapsed subscription never strands existing customers or blocks a wind-down.

### Fixed

- **Past-due grace window never expired (GRACE-CLOCK-01).** Grace was measured as
  `now - fetched_at`, but `fetched_at` resets on every successful fetch and the cache
  refreshes daily, so elapsed time never reached the 7-day threshold — the grace-expired
  branch was unreachable and a past-due subscription stayed unlocked indefinitely. Now
  tracked via `first_past_due_at`, preserved across refreshes and cleared on return to
  active. Simulated day 0→10: locks on day 7.
- **`curl_close()` removed** (PHP8-CURL-01). Deprecated in PHP 8.5, emitting a notice on
  every API call.
- **`$version` corrected from a stale `2.2.0`** to match the release line.

---

## v2.3.0 — 2026-06-25

Full lifecycle parity with the PanelDNS WHMCS reseller module.

### Added

- **`terminateDomain()`** — HostBill calls this when a domain expires; if `option10` (auto-delete zone) is set, the matching zone is deleted from the sub-client
- **`doAutoCreateZone()`** (private) — creates a zone via `POST /api/v1/zones` after successful `Create()` if `option9` (auto-create zone) is set; non-fatal
- **`doAutoDeleteZone()`** (private) — finds and deletes the matching zone via the API; used by `terminateDomain()`
- **`updateClient()`** — HostBill calls this when a client's profile is updated; syncs name, email, and locale to the sub-client via `PATCH /api/v1/sub-clients/{id}`; locale is mapped from HostBill language names to ISO codes (en/es/fr/de/pt/zh). *(v2.5.0: the email is no longer sent — see SEC-LINK-01.)*
- **`getAccounts()`** — returns a list of all sub-clients (paginated, up to 50 pages) for HostBill account discovery / import
- **`bulkSync()`** — new admin button; scans up to 200 active/suspended services on this server; for each without a `sub_client_id`, searches by email and links to the existing sub-client, or creates a new one; reports counts via `addInfo()`. *(v2.5.0: linking by email was an account-takeover route and is removed. Email matches are now reported for manual review — see SEC-LINK-01.)*
- **`processGraceExpiry()`** — new admin button (also writable to HostBill Task Scheduler); scans terminated services with a non-empty grace deadline (`details.option2`); for each where `deadline <= today`, calls `DELETE /api/v1/sub-clients/{id}` and clears the field

### Changed

- `$buttons` now includes `'Bulk Sync' => 'bulkSync'` and `'Process Grace Expiry' => 'processGraceExpiry'`

---

## v2.2.0 — 2026-06-10

### Added

- **Per-account zone and record limit overrides** (CFG-01) — two new per-account detail
  fields allow an individual service to have different quotas from the product default,
  without changing the default for all other customers on the same product:

  | Detail field | Name | Behaviour |
  |---|---|---|
  | `details.option3` | Zone Limit Override | When > 0, overrides `options.option1` (Zone Limit) for this service |
  | `details.option4` | Max Records Per Zone Override | When > 0, overrides `options.option2` (Max Records Per Zone) for this service |

  Both fields default to `0` (inherit product default). Set them in the HostBill admin
  service detail view to give one customer a custom quota.

  `Create()` and `ChangePackage()` now resolve limits via new `resolveZoneLimit()` and
  `resolveMaxRecords()` helpers that apply the per-account → product-level precedence.

  Mirrors the `$params['configoptions']['Zone Limit']` / `$params['configoptions']['Max
  Records Per Zone']` override pattern in the WHMCS reseller module's `createAccount()`
  and `changePackage()`.

---

## v2.1.0 — 2026-06-09

Parity fixes against `paneldns-reseller-whmcs` identified by gap analysis.

### Fixed

- **Exception wrapping in lifecycle methods** (ERR-01) — `Create()`, `Suspend()`,
  `Unsuspend()`, `Terminate()`, and `ChangePackage()` now catch all `\Throwable` exceptions,
  log them via `error_log()` with class + message, and return a generic error string to
  HostBill. Stack traces containing API tokens or internal paths can no longer reach the
  HostBill admin UI. Mirrors `PanelDnsResellerService::run()` in the WHMCS module.

- **Rate limiting in `clientArea()`** (RATE-01) — all client-area requests are now limited
  to 60 per minute per service using a session-based sliding-window counter. Returns an alert
  and blocks further rendering when the limit is exceeded. Mirrors `EmbeddedDnsManager`'s
  `FIX-M6` rate limiter; uses session storage in place of `\WHMCS\Cache\Store` which is not
  available in HostBill.

- **Zone import redirects to records page** — `doZoneImport()` now navigates to the records
  page for the just-imported zone on success instead of the zones list. Matches WHMCS
  `EmbeddedDnsManager::doZoneImport()` which calls `redirectTo('records', "&zone={$zoneId}")`.

- **SSO failure logging** (LOG-SSO-01) — `ssoLogin()` now logs a failure message via
  `error_log()` when `mintSubClientSsoToken()` returns a non-OK response or an invalid URL.
  The error is not shown to the client. Mirrors `logModuleCall()` usage in the WHMCS module's
  `clientSso()` and `adminSso()` methods.

- **Sub-client creation uses HostBill service password** (PASS-01) — `Create()` now reads
  `$this->account_details['password']` first; falls back to `bin2hex(random_bytes(12))` only
  when no service password is present. Mirrors `$params['password']` in the WHMCS module's
  `createAccount()`.

- **Grace period deadline persisted to per-account details** (GRACE-01) — `Terminate()` now
  writes the calculated grace deadline (`YYYY-MM-DD`) to `$this->details['option2']['value']`
  (the new "Grace Period Deadline" detail field) when suspending under a grace period. This
  makes the deadline visible in the HostBill admin service view and queryable by the Task
  Scheduler, mirroring the `[paneldns-grace:{deadline}]` marker written to `tblhosting.notes`
  in the WHMCS module. The field is also cleared on a hard delete.

### Added

- **`Grace Period Deadline` per-account detail field** (`details.option2`) — a new read-only
  field shown in the HostBill admin service view. Populated by `Terminate()` when a grace
  period is configured; empty for immediate terminations.
- **`rateLimitExceeded()` private helper** — sliding-window session-based rate limit (60
  req/min per service). Window resets after 60 s.
- **`doCreate()` private helper** — extracted from `Create()` so the try/catch wrapper in
  the public method is separate from the business logic.

---

## v2.0.0 — 2026-06-09

**BREAKING CHANGE — complete rebuild. v1.x used the Platform API (`/platform/v1`) to
provision reseller orgs. v2.0.0 switches to the Reseller API (`/api/v1`) to provision
sub-clients — matching `paneldns-reseller-whmcs` feature-for-feature.**

### Migration from v1.x

v1.x and v2.0.0 are incompatible at the server/product level:

- v1.x required an **operator-level Platform API key**; v2.0.0 requires a **reseller-level
  Sanctum Bearer token** (from the reseller's own PanelDNS dashboard → API Tokens).
- v1.x stored a **PanelDNS Org ID** per service; v2.0.0 stores a **Sub-client ID**.
- Product options have changed (plan_id → zone_limit + max_records).
- Existing services provisioned by v1.x must be migrated manually: create matching
  sub-clients via the PanelDNS reseller portal, then update the Sub-client ID in the
  HostBill per-account detail field.

### Changed

- **API tier**: Platform (`/platform/v1`, operator key) → Reseller (`/api/v1`, Sanctum token).
- **Entity**: Reseller orgs → Sub-clients. All lifecycle hooks now call `/api/v1/sub-clients`.
- **Authentication**: operator Platform API key → per-reseller Sanctum Bearer token.
- **Server field**: `hash` field labelled "Reseller API Key" (was "Platform API Key").
- **Product options** completely redesigned to match `paneldns-reseller-whmcs` v1.7.2:
  - option1: Zone Limit (was: PanelDNS Plan ID)
  - option2: Max Records Per Zone (new)
  - option3: Send Welcome Email (unchanged)
  - option4–7: NS1–NS4 Hostname overrides (unchanged)
  - option8: SOA Email (unchanged)
  - option9: Auto-Create Zone on Domain Order (new)
  - option10: Auto-Delete Zone on Domain Expiry (new; was Portal ToS URL)
  - option11: Termination Grace Period (Days) (was option9)
- **Per-account detail**: "PanelDNS Sub-client ID" (was "PanelDNS Org ID").
- **`testConnection()`**: now calls `/api/v1/summary` instead of `/ping` + `/plans`, so
  the token's reseller scopes are verified.
- **`Create()`**: calls `POST /api/v1/sub-clients` with zone_limit, max_records, GDPR
  consent stamping, and idempotent create (unsuspend if already provisioned).
- **`Suspend()` / `Unsuspend()`**: `PATCH /api/v1/sub-clients/{id}` `{status: suspended/active}`
  (was POST `.../suspend` and `.../unsuspend`).
- **`Terminate()`**: `DELETE /api/v1/sub-clients/{id}` with configurable grace period.
  Grace period suspends the account; documented to use HostBill Task Scheduler for cleanup.
- **`ChangePackage()`**: `PATCH /api/v1/sub-clients/{id}` `{zone_limit, max_records}`
  (was `PUT /platform/v1/orgs/{id}/plan`).
- **`getUsage()`**: maps zones → disk, records → bandwidth (was zones → disk, sub_clients → bandwidth).
- **`getServiceDetails()`**: now shows Sub-client ID, Sub-client Email, Zones used/limit and
  Records used/limit with colour-coded progress bars, Last sync, and the first 20 zone names.
- **`clientArea()`**: completely rewritten as a full embedded DNS manager (see Added below).
- **`driftSync()`**: now accepts `['sub_client_id' => int, 'status' => string]` pairs
  (was `['org_id' => int, 'status' => string]`).
- **`ssoLogin()`**: now calls `POST /api/v1/sub-clients/{id}/sso-token`
  (was `/platform/v1/orgs/{id}/sso-token`).
- **`sendWelcomeEmail()`**: context updated to reseller sub-client (portal_url, org_slug,
  nameservers, soa_email) matching the WHMCS reseller module's welcome email.
- **`resendWelcome()`**: calls `mintSubClientSsoToken()` (was `mintOrgSsoToken()`).
- **`resyncStatus()`**: calls `subClientSummary()` (was `orgSummary()`).
- **`shared/PanelDnsApi.php`**: added `getResellerLegalVersion()`, `createSubClient()`,
  `patchSubClient()`, `deleteSubClient()`, `subClientSummary()`, `mintSubClientSsoToken()`,
  `searchSubClients()` reseller-tier helper methods.

### Added

- **Full embedded DNS manager in `clientArea()`** — matches `EmbeddedDnsManager` in
  `paneldns-reseller-whmcs`. All pages return raw HTML (HostBill does not use Smarty):
  - **Overview page**: usage cards (zones, records) with progress bars, nameservers widget,
    zone health widget (surfaces non-active zones), SSO and Manage DNS Zones buttons.
  - **Zones list**: table of all zones with status, record count, Manage/Export/Delete actions.
  - **Records page**: full record table with inline edit form, Add Record form, and DNSSEC
    panel (sign/unsigned toggle + DS records for registrar).
  - **Zone create form**: name input with validation (≤253 chars, no `..`, alphanumeric
    format), quota pre-flight check before API call.
  - **Zone import form**: BIND text TEXTAREA for bulk zone import via `/api/v1/zones/import`.
  - **Zone export (BIND)**: `?pdns=zone-export&zone=N` streams the zone as `text/plain` and
    exits; ownership-checked before stream.
  - **GDPR consent banner** (CONSENT-R-02): yellow warning with portal SSO link when
    `sub_client.requires_consent` is true.
  - **Suspension notice** rendered in overview when status is suspended.
  - **CSRF protection**: per-service session token (`paneldns_csrf_{serviceId}`),
    `bin2hex(random_bytes(24))`, rotated via `rotateCsrf()` after each successful mutation.
    All POST forms include a `csrf` hidden field; `requireCsrf()` validates with `hash_equals()`.
  - **Flash messages**: session key `paneldns_flash_{serviceId}`, capped at 512 chars;
    shown at the top of the next page render.
  - **Record validation**: 13-type allowlist (A, AAAA, CNAME, MX, TXT, NS, SRV, CAA, PTR,
    TLSA, SSHFP, HTTPS, NAPTR), name ≤253 chars, content ≤4096 chars, TTL ≥60 s.
  - **Zone validation**: name ≤253 chars, no consecutive dots, regex-validated format.
  - **QUOTA-01 pre-flight**: checks zones_used vs zones_limit before `POST /api/v1/zones`.
  - **Ownership check** (SEC-OWN): `fetchOwnZone()` verifies `sub_client_id` on every zone
    action — never trusts a client-submitted zone ID alone.
  - **DNSSEC**: `fetchDnssecStatus()` / `doDnssecToggle()` — null = provider unsupported.
  - **Client SSO page**: `?pdns=sso` mints a token and uses a JS `window.location.href`
    redirect (HostBill `clientArea()` returns HTML; `header()` redirect is not used).
  - **NS-CARD-01**: nameservers "point your domain here" card shown at the top of the
    records page.
- **Progress bars** in `getServiceDetails()` and overview usage cards — colour-coded:
  blue (< 75%), amber (75–90%), red (≥ 90%).
- **`resolveNameservers()`**: prefers option4–7 product overrides; falls back to
  `/api/v1/org/nameservers`.
- **`cachedNameservers()`**: 5-minute in-process cache keyed by `identityHash()`.
- **`cachedSubClientSummary()`**: 60-second in-process cache keyed by sub-client ID;
  `resyncStatus()` and zone export bypass the cache.
- **`isPrivateOrUnresolvable()`** SSRF guard: blocks connections to private, loopback,
  link-local, and shared-address-space IPs at `connect()` time, in addition to the
  `CURLOPT_IPRESOLVE_V4` + response-IP guard in `PanelDnsApiHb`.

---

## v1.2.0 — 2026-06-09

### Added

- **60-second in-process summary cache** (`$summaryCache` static property + `cachedOrgSummary()` helper) —
  `getServiceDetails()`, `clientArea()`, and `getUsage()` now share a 60-second static cache on
  `orgSummary()` responses, preventing repeated API calls when HostBill renders multiple panels in
  the same request. `resyncStatus()` bypasses the cache and always fetches live data.
- **GDPR consent banner in `clientArea()`** — when `org.requires_consent` is `true` and
  `option10` (Portal Terms of Service URL) is configured, a yellow warning banner is rendered
  below the usage line prompting the reseller to review and accept updated terms. Mirrors the
  WHMCS module's `paneldns_requires_consent` template variable.
- **Nameservers surfaced after `Create()`** — after a successful org creation, the assigned
  NS hostnames are fetched via `getOrg()` and surfaced as an `addInfo()` message so the admin
  can immediately give the client their nameserver details without opening PanelDNS. Mirrors
  WHMCS `writeNameserversToServiceNotes()`.
- **Plan name in `clientArea()`** — a "Plan: {name}" line is now shown above the zones/sub-clients
  usage summary when a plan name is available.
- **Usage limits in `getUsage()`** — `disk_limit` and `bandwidth_limit` keys are now returned
  alongside `disk` and `bandwidth`, populated from `plan.zones` and `plan.clients` respectively.
  Returns `0` (unlimited in HostBill graph) when the plan has no cap on that dimension.
- **Dynamic version in `getServiceDetails()`** — the module version row now reads from
  `$this->version` rather than a hardcoded string, so it will be correct for all future releases.
- Version bumped to `1.2.0`.

## v1.1.0 — 2026-06-09

### Added

- **option10 / option11** — Product-level options for the Portal Terms of Service URL and
  Portal Privacy Policy URL. Both are PATCHed onto the new org immediately after `Create()`
  succeeds (non-fatal — provisioning is not rolled back on PATCH failure).
- **`$buttons` property** — `'Resend Welcome Email' => 'resendWelcome'` and
  `'Resync Status' => 'resyncStatus'` buttons appear on the HostBill admin service page.
- **`resendWelcome(): bool`** — Mints a fresh SSO token, validates the `https://` scheme,
  and resends the welcome email via the HostBill `Emails` component (falls back to `@mail()`).
- **`resyncStatus(): bool`** — Calls `orgSummary()` and surfaces zone/sub-client counts as an
  admin info message.
- **`ssoLogin(): void`** — Mints an SSO token and performs a `302` redirect to the validated
  `https://` login URL. Called by HostBill when the client clicks the SSO link.
- **`getUsage(): array`** — Returns `['disk' => active_zones, 'bandwidth' => sub_clients]`
  for HostBill's usage graph. Non-fatal — returns zeros on API failure.
- **`getServiceDetails(): string`** — Returns a minimal HTML table (Org ID, status, plan name,
  zones, sub-clients, API calls, module version) for the HostBill admin service detail panel.
  All values escaped with `htmlspecialchars()`.
- **`clientArea(): string`** — Returns a self-contained HTML block with an SSO login button
  and live usage summary (zones, sub-clients). Non-fatal if `orgSummary()` fails; shows just
  the button. Suspended orgs receive a plain-text note.
- **`driftSync(): array`** — Compares PanelDNS org statuses against a caller-supplied
  `['org_id' => int, 'status' => string]` map and returns mismatched pairs. Intended for
  HostBill Task Scheduler integration.
- Version bumped to `1.1.0`.

## v1.0.0 — 2026-06-08

Initial release.

### Added

- `class.paneldns.php` — HostBill `HostingModule` extending the PanelDNS Platform API.
  - `connect()` — initialises `PanelDnsApiHb` from App config; includes SSRF pre-flight.
  - `testConnection()` — validates Base URL reachability and API key via `/ping` + `/plans`.
  - `Create()` — provisions a new PanelDNS reseller org; sends welcome email with SSO link.
  - `Suspend()` / `Unsuspend()` — delegate to `/orgs/{id}/suspend|unsuspend`.
  - `Terminate()` — deletes org immediately or suspends with a configurable grace period.
  - `ChangePackage()` — switches the org's plan via `/orgs/{id}/plan`.
  - `getPlans()` — loadable field helper for the Plan ID product option.
- `shared/PanelDnsApi.php` — cURL HTTP client for PanelDNS Platform + Reseller APIs.
  - IPv4-only SSRF guard (`CURLOPT_IPRESOLVE_V4` + response-IP check).
  - TLS verification on by default; per-server override flag.
  - Pluggable logger callback — no hard dependency on HostBill's activity log.
- `shared/LicenceCheck.php` — file-based licence cache (no WHMCS dependency).
  - 7-day grace period for `past_due` subscriptions.
  - 2-day stale hard-lock if PanelDNS is unreachable.
- `.github/workflows/release.yml` — GitHub Actions workflow that builds a HostBill-ready
  ZIP on tag push and attaches it to a GitHub Release.
- `README.md` — installation guide, App config reference, product option reference,
  security notes, and local build instructions.
