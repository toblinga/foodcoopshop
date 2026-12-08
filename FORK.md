# FoodCoopShop fork "lieblingsspeis"

Stand: Fork auf Basis 4.3 mit Teilen aus 4.4 von [FoodCoopShop](https://github.com/foodcoopshop/foodcoopshop). It adds a REST API,
a few settings for shops that bill outside of FoodCoopShop, and some hardening. Everything lives on the branch
`lieblingsspeis`. The other branches are working branches (`fix/*`, `feature/*`) or a mirror of the original (`upstream-develop`).

Nothing here has been sent to the original project. Single features can be offered as pull requests later.

* [What is different from the original](#what-is-different-from-the-original)
* [REST API](#rest-api)
* [Settings](#settings)
* [Cronjobs](#cronjobs)
* [Installation and update](#installation-and-update)
* [Tests](#tests)

## What is different from the original

| Area | Change |
|---|---|
| REST API `/api/v1` | Read and change products (with variants), manufacturers and customers, read orders, place instant orders and move pickup days, read members' contact data. Bearer tokens, per-user permissions. |
| Permissions | New table `fcs_customer_permissions`: rights are granted per user in addition to the customer group. No new user group. |
| API tokens | Tokens are stored as hash and shown only once. They expire after 12 months by default ("no expiry" must be chosen explicitly). One token per app, each can be revoked on its own. Creating and revoking is written to the action log. |
| Address book | Members' contact data as JSON, vCard and read-only CardDAV (for the phone address book). Which members are included is a setting. |
| Billing without invoices | New setting: the invoice cronjob only marks old orders as billed, without PDFs, invoice numbers or e-mails. |
| Pickup day exceptions | Taken over from the unreleased 4.4 development of the original (move single pickup days, e.g. Christmas). |
| Start page and shop | `shop.<domain>` redirects to `/shop`. The blocks of the start page are shown to guests only. Products on the start page depend on the setting for guests. |
| Pages and addresses | Pages have addresses (slugs) like `/ueber-uns/darum-bio`. The old address `/content/{id}-{slug}` redirects with 301. Private pages are closed to guests under both addresses. Child pages are shown as tiles. |
| Recipes | Recipe pages under `/rezepte/{slug}`. |
| Blog categories and tags | Blog overview by category `…/kategorie/{slug}` and by tag `…/stichwort/{slug}` (the route names are translated). |
| Category view | Products are shown as tiles by default. The cookie `fcsProductView=liste` switches to the list. |
| MariaDB | Migrations choose the collation per server, so the whole upgrade chain 3.5 → 4.3 also runs on MariaDB 10.11. |
| Order list without customer info | Setting per manufacturer (`order_list_without_customer_info`, off by default): the manufacturer only receives the order list grouped by product with amount and product name. |
| Newsletter | Own newsletter module: double opt-in sign-up, subscribers and suppression list (bounces, complaints), campaigns with block editor, templates, spam check, size check, test mail, scheduled sending, web view and unsubscribe link. Manual: [NEWSLETTER.md](NEWSLETTER.md). |
| Mail route | All mails go through Amazon SES (recommended, `FCS_MAIL_TRANSPORT = ses`, region eu-north-1), own SMTP or a relay, with a per-minute limit. Bounce and complaint notifications are received at `/ses/events` via SNS. |
| Mail log | Every mail the shop sends is logged with content and status (queued, sent, failed, attempts, SMTP answer, SES message ID) on the super admin page `/admin/mail-logs` (homepage administration → mail log). SES delivery, bounce, complaint, reject and delay events are shown per mail. Passwords and reset/activation links are masked. Entries expire after a configurable time (default 72 hours). |
| Redirects | Old addresses are redirected (table `fcs_redirects`, data from `config/redirects/*.csv`), only for paths that would otherwise be a 404. |
| Start page credit | Each start page block can show a short image credit under the photo. |
| Retention periods | Deletion periods of the privacy policy, daily cronjob `DataRetention`: inactive customers are announced and deleted (off by default, preview `/admin/inactive-customers`), unconfirmed newsletter sign-ups, newsletter delivery status per recipient, shop log files, database backups, action log. See [Data retention](#data-retention). |
| Order round marker | Members' every 10th order is marked with a package icon in the order list and in the PDF "orders per member" (admin and superadmin only). |
| Hardening | No CORS headers on the API, every API route checks its permission (covered by a test), invalid dates give 422 instead of 500, upload hardening from the original (`harden pdf uploads`, `harden image uploads`, `terms of use upload fix`). |

## REST API

Base URL: `https://<your-shop>/api/v1`. Answers are JSON. Errors look like `{"error": "...", "details": {...}}`.

### Authentication

Send the token as bearer token: `Authorization: Bearer <token>`. `GET /api/v1/me` returns the user, the permissions and
`token_expires`.

Tokens and permissions are managed by a super admin in the admin area under **Homepage administration → API and permissions**:

1. Create (or pick) a user. A technical user ("API user") cannot sign in to the shop, does not order and does not appear in lists or invoices.
2. Tick the permissions the app needs (table below). Admins do **not** get any API permission automatically.
3. Create one token per app. Copy it right away, it is not shown again. The default expiry is 12 months; "no expiry" is possible.
4. To lock out an app, revoke its token. The other tokens keep working.

Use HTTPS only.

Known open point: there is no rate limit on `/api/v1` and CardDAV. If needed, limit the requests in front of the shop (web server or firewall).

### Permissions

| Permission | Allows |
|---|---|
| `api.products.read` / `api.products.write` | read / change products and variants |
| `api.manufacturers.read` / `api.manufacturers.write` | read / create / change manufacturers |
| `api.customers.read` / `api.customers.write` | read / change customers (never passwords, groups or consents) |
| `api.orders.read` | read order items |
| `api.orders.write` | place instant orders for a member and move pickup days |
| `contacts.read` | contact data of members (JSON, vCard, CardDAV); can also be given to normal users |

### Endpoints

| Method and path | Permission | Description |
|---|---|---|
| `GET /me` | any token | user, permissions, token expiry |
| `GET /products` | `api.products.read` | list incl. variants; filters `modified_since`, `manufacturer_id`, `active` |
| `GET /products/{id}` | `api.products.read` | one product |
| `PATCH /products/{id}` | `api.products.write` | name, texts, unit, gross price, deposit, active, quantity, always available |
| `PATCH /products/{id}/attributes/{attributeId}` | `api.products.write` | same for a variant |
| `GET /manufacturers`, `GET /manufacturers/{id}` | `api.manufacturers.read` | read |
| `POST /manufacturers`, `PATCH /manufacturers/{id}` | `api.manufacturers.write` | create / change, same rules as the admin form |
| `GET /customers`, `GET /customers/{id}` | `api.customers.read` | read; filters `active`, `modified_since` |
| `PATCH /customers/{id}` | `api.customers.write` | change |
| `GET /orders` | `api.orders.read` | order items; at least one filter is required: `pickup_day_from`, `pickup_day_to`, `product_id`, `customer_id`, `modified_since` |
| `POST /orders` | `api.orders.write` | instant order for a member directly for a pickup day (see below) |
| `PUT /pickup-day-comment` | `api.orders.write` | comment of a member for a pickup day with an order (needs the order comment setting) |
| `PATCH /orders` | `api.orders.write` | move the order of a member to another pickup day (see below) |
| `GET /contacts`, `GET /contacts.vcf` | `contacts.read` | contact data as JSON / vCard 3.0 |
| `/carddav/`, `/.well-known/carddav` | `contacts.read` | read-only CardDAV address book (user name: anything, password: API token) |

Common behavior of all writing calls:

* `?dry_run=1` only checks and returns what would happen. Nothing is saved.
* `if_unmodified_since` answers with **409** when the record was changed meanwhile (no silent overwriting of an admin's change).
* Validation uses the same table methods as the admin area. Every change is written to the action log (with the token name).
* Invalid input gives **422**, a missing permission **403**.

#### Instant order

```
POST /api/v1/orders?dry_run=1
{"customer_id": 12, "pickup_day": "2026-11-27",
 "items": [{"product_id": 346, "attribute_id": 0, "amount": 2, "quantity_in_units": 0.8}]}
```

Uses the same cart code as the admin's instant order (availability, prices, deposit, tax, stock, confirmation e-mail, action log),
but the pickup day is chosen by the caller, so no second step "change pickup day" is needed. The answer contains all order lines with prices.
`pickup_day` must not be in the past. The call is refused (409) while customers select the pickup day themselves.
A real call may carry `expected_total` (the total from the preview); if the total changed meanwhile, the call is refused with 409.

#### Move pickup day

```
PATCH /api/v1/orders?dry_run=1
{"customer_id": 12, "from_pickup_day": "2026-11-20", "pickup_day": "2026-11-27"}
```

Same effects as "change pickup day" in the admin order list. The optional `order_detail_ids` pin exactly the previewed rows.

## Settings

Admin area → **Settings** (super admin).

| Setting | Meaning |
|---|---|
| Bill orders in the cronjob without invoices (`FCS_BILL_ORDERS_WITHOUT_INVOICES`) | **No** (default): invoices are created as before. **Yes**: the cronjob "send invoices to customers" does not create invoices but marks all open order items with a pickup day **before the run day** as billed (cashless payments: status 11, cash: 12). No PDFs, no invoice numbers, no e-mails, no call to a cash register system. The result is written to the action log. Meant for shops that bill in another system. Needs the retail mode (`FCS_SEND_INVOICES_TO_CUSTOMERS`). |
| Address book (`FCS_CONTACTS_MODE`) | Which members appear in the address book (only for users with `contacts.read`): *only members who agreed* (default, checkbox in the member's profile), *all active members except those who objected* or *all active members*. "Active" means an enabled account that is not an API user. With the two last modes the privacy policy text is extended. Every retrieval is logged. |
| Address book: ordered within … months (`FCS_CONTACTS_ORDERED_WITHIN_MONTHS`) | 0 = all active members. Otherwise only members with an order in the last X months (future orders count). Combined with the selection above. |
| Mail route (`FCS_MAIL_TRANSPORT`) | Recommended: `ses` (Amazon SES, `FCS_SES_*` settings, region eu-north-1). Also available: `own_smtp` (default value, EmailTransport `default`) and `relay` (EmailTransport `relay`). Applies to all mails. If the chosen route is not fully configured, `default` is used and a warning is logged. |
| Mail limit (`FCS_MAIL_MAX_PER_MINUTE`) | Maximum mails per minute for the queue, 0 = unlimited. Newsletter mails have their own limit (`FCS_NEWSLETTER_SENDS_PER_MINUTE`, default 20). |
| Mail log: retention in hours (`FCS_MAIL_LOG_RETENTION_HOURS`) | How long sent mails with their content stay in the mail log. Default 72, at most 2160 (90 days), 0 = mail log off. SES delivery and delivery-delay events use the same time; with 0 they are not stored at all. |
| SES feedback: retention in days (`FCS_SES_FEEDBACK_RETENTION_DAYS`) | How long SES bounces, complaints and rejects are kept (page "Newsletter → Rückmeldungen" and the mail log). Default 30, minimum 7 (the window for a series of transient bounces), maximum 3650. Bounces and complaints of an address that is still on the suppression list or has the status "bounced" are kept until it is lifted, because lifting resets the status only if such an event exists. |
| Inactive customers (`FCS_INACTIVE_CUSTOMER_DELETION_ENABLED`, `_AFTER_MONTHS`, `_NOTICE_DAYS`, `_MAX_PER_RUN`) | Off by default. Notice after 36 months without an order (12–120), deletion 28 days after the notice was sent (14–365), at most 3 notices and 3 deletions per run (1–500, deliberately small to start with). Deactivated accounts are included. See [Data retention](#data-retention). |
| Newsletter: unconfirmed sign-ups (`FCS_NEWSLETTER_PENDING_RETENTION_DAYS`) | Deleted this many days after the confirmation mail. Default 30, minimum 7 (link validity), maximum 365. |
| Newsletter: delivery status (`FCS_NEWSLETTER_DELIVERY_STATUS_RETENTION_MONTHS`) | Rows of `fcs_newsletter_campaign_recipients` older than this are deleted; campaign and totals stay. Default 12 (1–120). |
| Log files (`FCS_LOG_FILES_RETENTION_DAYS`) | Entries in `logs/*.log` older than this are removed, rotated files deleted. Default 30, 0 = off. |
| Database backups (`FCS_DB_BACKUP_RETENTION_DAYS`) | Backups in `files_private/db-backups` older than this are deleted; the latest backup is always kept. Default 14, 0 = off, at most 3650. |
| Action log (`FCS_ACTION_LOG_RETENTION_MONTHS`) | Entries of `fcs_action_logs` older than this are deleted (in batches). Default 24, 0 = off, at most 240. |
| Newsletter settings (`FCS_NEWSLETTER_*`) | Sender name and address, consent text, size warning and stop limits in KB. Details in [NEWSLETTER.md](NEWSLETTER.md). |
| Pickup day exceptions (`FCS_PICKUP_DAY_EXCEPTIONS`) | Move single pickup days to an earlier day, with an own order deadline (e.g. Christmas, New Year). The moved pickup day is shown in the catalog and the cart. |

### One-off: mark old orders as billed

If a shop never billed inside FoodCoopShop, all order lines stay "open" and the order list gets slower with every order. After switching on the
setting above, a plain `UPDATE` can mark everything up to a day as billed once (no invoices, no e-mails). Back up the database first and
use a preview (`SELECT`) and a backup table so the change can be reverted.

## Cronjobs

In addition to the cronjobs of the original (see the [documentation](https://foodcoopshop.github.io)):

* **Send invoices to customers**: with the setting "Bill orders in the cronjob without invoices" this is the job that marks old orders as billed. Activate it in the admin area (Cronjobs), e.g. weekly on Saturday morning.
* **Newsletter scheduled sending**: `bin/cake newsletter send_due` every 5 minutes (starts campaigns whose planned time has come).
* **Newsletter housekeeping**: `bin/cake newsletter purge_pending` deletes unconfirmed sign-ups after `FCS_NEWSLETTER_PENDING_RETENTION_DAYS`. This also runs in the cronjob `DataRetention`, a separate server cron entry is no longer needed.
* **Queue worker**: e-mails (also the confirmation of API orders) are sent by the queue, so the worker must run as in the original.
* **Clean up mail log** (`CleanupMailLogs`, FCS cronjob, daily from 03:40, created and activated by a migration): deletes expired mail log entries and expired SES events (see the two retention settings). It runs through the FCS cronjob system like the database backup, so no extra server cron entry is needed. Expired entries are also deleted while mails are sent and when the mail log or feedback page is opened.

* **Retention periods** (`DataRetention`, FCS cronjob, daily from 03:50, created and activated by a migration): see [Data retention](#data-retention).

## Data retention

The cronjob `DataRetention` (`bin/cake data_retention`, `--dry-run` only counts and changes nothing) applies the periods of the privacy policy
(`templates/element/legal/de_DE/privacyPolicy.php`). Every part works with cut-off dates, so a run after a longer pause catches up.

**Inactive customers (3.6.4)**, only if `FCS_INACTIVE_CUSTOMER_DELETION_ENABLED` is on:

* Concerned: groups self-service customer (2) and member (3, called "customer" in retail mode) with a customer address, active and deactivated
  accounts alike (same period, same notice, same exceptions). Never admins, superadmins,
  API users, the hosting user, manufacturer logins (e-mail of the account = e-mail of a manufacturer address, as in `Customer::isManufacturer()`,
  checked trimmed/lower-case and with the FCS query) or contact persons of a manufacturer (`fcs_manufacturer.id_customer`); the preview page
  counts the excluded accounts. `CustomerDeletionService::delete()` checks manufacturer login and contact person again right before deleting
  and refuses (also in the admin area). FCS has no separate group for "customers"
  versus "members"; in this shop the member group is the customer group.
* Inactive since = latest of registration (`date_add`), last order (`fcs_order_detail.created`) and the last reaction to an earlier notice.
  FCS does not store the last sign-in, so a sign-in only counts as a reaction after a notice.
* Notice: e-mail `inactive_customer_deletion_notice` with a sign-in link. Deactivated accounts cannot sign in (`CustomersTable::findAuth`),
  so their notice has no sign-in link and asks them to reply to the mail if they want to keep the account. Stored in `fcs_inactive_customer_notices` (`notified`, `mail_sent`
  set by the queue task after sending), so nobody is announced twice. The period counts from `mail_sent`; without a sent mail nothing is deleted.
* Reaction: any request while signed in (checked at most every 15 minutes per session in `AppController`), an order after the notice, or
  activating the account in the admin area (customer list → status; `reaction` = `reactivated`, the way to keep a deactivated account).
  The notice is closed (`reacted`, `reaction`) and the inactivity period starts again.
* Deletion: `App\Services\CustomerDeletionService`, the same code as "delete member" in the admin area (moved out of
  `Admin\Traits\Customers\DeleteTrait`), with the same checks: credit balance 0, no order items not yet billed to the manufacturer,
  no unapproved payments of the last two years, no manufacturer assigned. Blocked accounts are neither announced nor deleted, they are
  listed on the preview page and reported once by e-mail to `FCS_APP_EMAIL`.
* What deletion keeps (unchanged from the original): order items, invoices (rows and PDFs) and payments with the customer ID, for the
  bookkeeping; the newsletter subscription (own consent; the notice mail mentions it if there is an active subscription by customer ID or e-mail). Deleted: customer row, address, feedback, profile image; name and e-mail are
  replaced in the action log. Action log types: `inactive_customer_notice_sent`, `inactive_customer_reacted`, `inactive_customer_deleted`
  (ID only), `cronjob_data_retention`.
* Protection: at most `FCS_INACTIVE_CUSTOMER_MAX_PER_RUN` (default 3) notices and deletions per run; if more are due, the rest follows in the next runs
  and `FCS_APP_EMAIL` gets a report.
* Preview: `/admin/inactive-customers` (super admin, homepage administration → inactive customers). It changes nothing.

**Newsletter (3.7.6)**: unconfirmed sign-ups are deleted after `FCS_NEWSLETTER_PENDING_RETENTION_DAYS` (unsubscribed and suppressed addresses
stay); rows of `fcs_newsletter_campaign_recipients` (address, status, time, error per recipient) after
`FCS_NEWSLETTER_DELIVERY_STATUS_RETENTION_MONTHS`; the campaign totals are updated before and the campaign page falls back to them.

**Log files (3.1.4)**: entries older than `FCS_LOG_FILES_RETENTION_DAYS` are removed from `logs/*.log`, rotated files (`*.log.N`) are deleted.
Web server logs and backups are not part of FoodCoopShop.

**Database backups**: files of the cronjob `BackupDatabase` (`files_private/db-backups/{host}-YYYY-MM-DD_HH-MM-SS.bz2`) whose time stamp in the
file name is older than `FCS_DB_BACKUP_RETENTION_DAYS` are deleted. The latest backup is always kept, even if it is older (e.g. when the backup
did not run for a while). Other files in the folder are not touched. The original FoodCoopShop never cleaned up this folder.

**Action log**: entries of `fcs_action_logs` older than `FCS_ACTION_LOG_RETENTION_MONTHS` (column `date`, indexed) are deleted in batches of
5000. The original FoodCoopShop has no cleanup of the action log. The run of the cronjob itself is logged after the cleanup.

The preview page `/admin/inactive-customers` and the dry run also show how many deactivated accounts are among the candidates and how many
backup files and action log entries the next run would delete.

Not covered by code: e-mail enquiries (mailbox, 12 months), web server logs (7 days) and their backups (14 days), financial data after
the legal retention period (7 years), copies of the database backups outside `files_private/db-backups` (e.g. the backup mail to the hosting address).

## Newsletter and mail route

The newsletter is described in detail in [NEWSLETTER.md](NEWSLETTER.md) (German). In short:

* Sign-up with double opt-in on `/newsletter` and from the start page. Unsubscribe by link or by the One-Click header (RFC 8058).
* Addresses that bounce permanently, get a complaint or fail three times within seven days are put on a suppression list and receive no further newsletters. The list is shown in the subscriber list and can be lifted per address.
* Campaigns are sent through the queue in batches (`FCS_NEWSLETTER_SENDS_PER_MINUTE`). Sending can be planned; "send now" asks for confirmation first.
* Amazon SES as the recommended mail route: identity lieblingsspeis.at in region eu-north-1 with DKIM, MAIL-FROM domain mail.lieblingsspeis.at, DMARC (start with `p=none`), a configuration set with SNS topic, and an HTTPS subscription to `https://<shop>/ses/events`. Event types of the event destination: *Hard bounces*, *Complaints*, *Deliveries*, *Rejects* and *Delivery delays* (the last three only for the mail log). *Opens* and *Clicks* stay off.
* Mail log: SES events are matched to the logged mail by the SES message ID (`fcs_mail_logs.transport_message_id`, taken from the SMTP answer `250 Ok <id>`, equals `mail.messageId` in the SNS message, stored as `fcs_ses_events.ses_message_id`). This works only for mails sent over the `ses` route.
* Open points: the bounce events need the configuration set as default for the identity (the code sets no header). The Scaleway route (branch `feature/scaleway-tem`) is not part of this fork and is not merged.

## Installation and update

* Requirements as in the [README](README.md). No extra PHP extension is needed (the monthly invoices to manufacturers do not use `calendar`).
* Update from 3.5 or 4.x: put the code of branch `lieblingsspeis` on the server, back up the database, run `bin/cake migrations migrate` (and the plugin migrations as in the original update guide), clear the cache.
* After the update run `bin/cake pages_rebuild_slugs` once. It computes the page addresses (slugs) again.
* MariaDB 10.11 and MySQL 8.0 are both tested. Maintainer's own checklist for the production switch is not part of this repository.

## Tests

PHPUnit tests as in the original (`vendor/bin/phpunit`). New tests: `ApiOrdersWriteTest`, `ApiOrderCommentTest`, `ApiSecurityTest`, `ApiActionLogTest`, `ApiContactsSettingsTest`,
`BillOrdersWithoutInvoicesCommandTest`, plus the tests of the API controllers. Mail log: `MailLogServiceTest`, `MailLogsControllerTest`, `SesEventsTableTest`, `SesEventsProcessorTest`. Retention periods: `DataRetentionCommandTest`. The suite passes (08.12.2026): 1125 tests, 9 skipped, no failures.
