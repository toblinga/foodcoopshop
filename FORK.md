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
| Newsletter | Own newsletter module: double opt-in sign-up, subscribers and suppression list (bounces, complaints), campaigns with block editor, templates, spam check, size check, test mail, scheduled sending, web view and unsubscribe link. Manual: [NEWSLETTER.md](NEWSLETTER.md). |
| Mail route | All mails go through Scaleway Transactional Email (recommended, `FCS_MAIL_TRANSPORT = tem`), own SMTP, a relay or Amazon SES, with a per-minute limit. Bounce and complaint notifications are received at `/tem/events` (Scaleway) or `/ses/events` (SES). The Scaleway route is on branch `feature/scaleway-tem`. |
| Redirects | Old addresses are redirected (table `fcs_redirects`, data from `config/redirects/*.csv`), only for paths that would otherwise be a 404. |
| Start page credit | Each start page block can show a short image credit under the photo. |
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
| Mail route (`FCS_MAIL_TRANSPORT`) | Recommended: `tem` (Scaleway Transactional Email, `FCS_TEM_*` settings, branch `feature/scaleway-tem`). Also available: `own_smtp` (default value, EmailTransport `default`), `relay` (EmailTransport `relay`) and `ses` (Amazon SES, `FCS_SES_*` settings). Applies to all mails. If the chosen route is not fully configured, `default` is used and a warning is logged. |
| Mail limit (`FCS_MAIL_MAX_PER_MINUTE`) | Maximum mails per minute for the queue, 0 = unlimited. Newsletter mails have their own limit (`FCS_NEWSLETTER_SENDS_PER_MINUTE`, default 20). |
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
* **Newsletter housekeeping**: `bin/cake newsletter purge_pending` once a day (deletes unconfirmed sign-ups whose link has expired).
* **Queue worker**: e-mails (also the confirmation of API orders) are sent by the queue, so the worker must run as in the original.

## Newsletter and mail route

The newsletter is described in detail in [NEWSLETTER.md](NEWSLETTER.md) (German). In short:

* Sign-up with double opt-in on `/newsletter` and from the start page. Unsubscribe by link or by the One-Click header (RFC 8058).
* Addresses that bounce permanently, get a complaint or fail three times within seven days are put on a suppression list and receive no further newsletters. The list is shown in the subscriber list and can be lifted per address.
* Campaigns are sent through the queue in batches (`FCS_NEWSLETTER_SENDS_PER_MINUTE`). Sending can be planned; "send now" asks for confirmation first.
* Scaleway Transactional Email as the recommended mail route: project with Transactional Email enabled, sender domain verified with the SPF and DKIM records shown by Scaleway, DMARC (start with `p=none`), API secret key with Transactional Email permission, and a webhook to `https://<shop>/tem/events` for `email_dropped`, `email_deferred` and `email_spam`. The route is on branch `feature/scaleway-tem`.
* Open points: the signature check of the Scaleway webhook is not confirmed by the documentation and must be verified before operation. Amazon SES stays available as an option; there the bounce events need a configuration set as default for the identity (the code sets no header).

## Installation and update

* Requirements as in the [README](README.md). No extra PHP extension is needed (the monthly invoices to manufacturers do not use `calendar`).
* Update from 3.5 or 4.x: put the code of branch `lieblingsspeis` on the server, back up the database, run `bin/cake migrations migrate` (and the plugin migrations as in the original update guide), clear the cache.
* After the update run `bin/cake pages_rebuild_slugs` once. It computes the page addresses (slugs) again.
* MariaDB 10.11 and MySQL 8.0 are both tested. Maintainer's own checklist for the production switch is not part of this repository.

## Tests

PHPUnit tests as in the original (`vendor/bin/phpunit`). New tests: `ApiOrdersWriteTest`, `ApiOrderCommentTest`, `ApiSecurityTest`, `ApiActionLogTest`, `ApiContactsSettingsTest`,
`BillOrdersWithoutInvoicesCommandTest`, plus the tests of the API controllers. The suite (818 tests) passes: 818 tests, 8 skipped, no failures.
