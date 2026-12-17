# FoodCoopShop fork "lieblingsspeis"

Stand: Fork auf Basis 4.3 mit Teilen aus 4.4 von [FoodCoopShop](https://github.com/foodcoopshop/foodcoopshop). It adds a REST API,
a few settings for shops that bill outside of FoodCoopShop, and some hardening. Everything lives on the branch
`lieblingsspeis`. The other branches are working branches (`fix/*`, `feature/*`) or a mirror of the original (`upstream-develop`).

Nothing here has been sent to the original project. Single features can be offered as pull requests later.

* [What is different from the original](#what-is-different-from-the-original)
* [REST API](#rest-api)
* [Online period of products](#online-period-of-products)
* [Settings](#settings)
* [Cronjobs](#cronjobs)
* [High-resolution images](#high-resolution-images)
* [Installation and update](#installation-and-update)
* [Tests](#tests)

## What is different from the original

| Area | Change |
|---|---|
| REST API `/api/v1` | Read, create and change products (with variants, categories, manufacturer), read categories and tax rates, read and change manufacturers and customers, read orders, place instant orders and move pickup days, read members' contact data. Bearer tokens, per-user permissions. |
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
| Shop search | The result page has sections: manufacturers (name), products, recipes and blog posts (title, teaser, content), in this order. Products are found by name, variant name (attributes) and both descriptions, ranked in this order, each listed once; a matching manufacturer name alone is no product match. Only visible text is searched (no HTML tags, attributes or file names), comparison like `utf8mb4_german2_ci`, `%` and `_` are literal. Empty sections are left out, only products are paginated. Code: `App\Services\Search\ShopSearchService`, `SearchTextMatcher`. The self-service search is unchanged (`CatalogService::addKeywordFilter()`). |
| MariaDB | Migrations choose the collation per server, so the whole upgrade chain 3.5 → 4.3 also runs on MariaDB 10.11. |
| Order list without customer info | Setting per manufacturer (`order_list_without_customer_info`, off by default): the manufacturer only receives the order list grouped by product with amount and product name. |
| Newsletter | Own newsletter module: double opt-in sign-up, subscribers and suppression list (bounces, complaints), campaigns with block editor, templates, spam check, size check, test mail, scheduled sending, web view and unsubscribe link. Manual: [NEWSLETTER.md](NEWSLETTER.md). |
| Mail route | All mails go through Amazon SES (recommended, `FCS_MAIL_TRANSPORT = ses`, region eu-north-1), own SMTP or a relay, with a per-minute limit. Bounce and complaint notifications are received at `/ses/events` via SNS. |
| Mail log | Every mail the shop sends is logged with content and status (queued, sent, failed, attempts, SMTP answer, SES message ID) on the super admin page `/admin/mail-logs` (homepage administration → mail log). SES delivery, bounce, complaint, reject and delay events are shown per mail. Passwords and reset/activation links are masked. Entries expire after a configurable time (default 72 hours). |
| Redirects | Old addresses are redirected (table `fcs_redirects`, data from `config/redirects/*.csv`), only for paths that would otherwise be a 404. |
| Online period of products | Products can be online for a period only ("online from" / "online until", date and time, both optional). Outside of the period they are hidden and cannot be ordered. "Only next order day" sets "online until" to the order deadline of the next pickup day. A cronjob puts expired products offline. Details: [Online period of products](#online-period-of-products). |
| Start page credit | Each start page block can show a short image credit under the photo. |
| High-resolution images | Product, blog, manufacturer and category images keep the upload as a protected original and get a width ladder (200 to 2400 px, each also as WebP), delivered with `<picture>`/`srcset`/`sizes`. Details: [High-resolution images](#high-resolution-images). |
| Earlier order deadline | Setting per manufacturer (`early_order_deadline_mode`) for products whose order list is sent earlier than usual (delivery rhythm → send order list weekday): between their own order deadline and the start of the next order round they are offered *as before* for the pickup day after next (default), are *hidden* or are *visible but not orderable* with the hint "Bestellschluss vorbei – wieder bestellbar ab Donnerstag, 10.12.". Details below. |
| Retention periods | Deletion periods of the privacy policy, daily cronjob `DataRetention`, **off by default** (main switch `FCS_DATA_RETENTION_ENABLED`, nothing is deleted until it is switched on): inactive customers are announced and deleted (off by default, preview `/admin/inactive-customers`), unconfirmed newsletter sign-ups, newsletter delivery status per recipient, shop log files, database backups, action log. See [Data retention](#data-retention). |
| Order round marker | Members' every 10th order is marked with a package icon in the order list and in the PDF "orders per member" (admin and superadmin only). |
| Product discounts ("Aktionen") | Per product a discount in percent with optional period (from/to, each optional, day-granular, inclusive). Valid for all variants. No cronjob: the period is checked on every request, the order time counts. The catalog shows a "−x %" badge on the image and the old price struck through; the shop page `/aktionen` lists all products with a discount valid today, its menu item only appears if there is at least one. Deposit is never discounted. Members who buy at purchase price or zero price get no extra discount. Admins set and end discounts per product or for marked products (action log). Each order line with a discount gets a row in `fcs_order_detail_discounts` (percent and price without discount); the paid price stays in `fcs_order_detail` as before, so invoices and billing use it unchanged. |
| Hardening | No CORS headers on the API, every API route checks its permission (covered by a test), invalid dates give 422 instead of 500, upload hardening from the original (`harden pdf uploads`, `harden image uploads`, `terms of use upload fix`). |

## Earlier order deadline

FoodCoopShop has no deadline field of its own. A product gets an earlier deadline through its delivery rhythm: the
weekday on which its order list is sent (`products.delivery_rhythm_send_order_list_weekday`). The last order day is the
day before. Example (pickup Friday, order lists normally on Thursday): meat with order lists on Wednesday can be ordered
until Tuesday 23:59, the other products until Wednesday 23:59; the next order round starts on Thursday 00:00. In that
window FoodCoopShop offers the meat for the pickup day after next.

The manufacturer setting **Products with an earlier order deadline** (admin: manufacturer → settings; manufacturers can
change it for themselves like the delivery break) decides what happens in that window:

| Value | Behavior |
|---|---|
| `next_pickup_day` (default) | as before: orderable for the pickup day after next |
| `hide` | not shown in the shop (all product lists, search, categories, manufacturer page, new products, start page, product page gives 404), not addable to the cart, also not in instant orders and API orders |
| `not_orderable` | shown like a product during a delivery break, button "Bestellschluss vorbei", hint "Bestellschluss vorbei – wieder bestellbar ab Donnerstag, 10.12." instead of the pickup day |

* Nothing is switched offline in the database. The catalog query and the cart check the state per day (same rule as all
  pickup days: deadline = end of the last order day), the catalog cache key contains the day, so the state changes
  exactly at 00:00.
* A product is "late" when its next pickup day (own order list weekday) is later than the pickup day it would get with
  the default order list weekday. Pickup day exceptions (e.g. Christmas) are respected: if the exception closes the
  round for all products, nothing is hidden. "Orderable again from" is the first day of the next round whose pickup
  day is not a delivery break (manufacturer or global).
* Not affected: products with "individual date" (they have their own fixed deadline and are already hidden afterwards),
  stock products of manufacturers with stock management, shops where customers select the pickup day, self-service mode.
* Cart: if the deadline is reached while the product is in the cart, ordering stops with "Der Bestellschluss für das
  Produkt … ist vorbei. Es ist ab … wieder bestellbar. Bitte lösche das Produkt …" (same as other products that can no
  longer be ordered).
* There is no setting per product and no global switch: the earlier deadline itself is already set per product, and
  products with the regular deadline are never affected.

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
| `GET /products` | `api.products.read` | list incl. variants; filters `modified_since`, `manufacturer_id`, `active`, `discount_active=1` (only products with a discount valid today). Each product has `category_ids`, `delivery_rhythm` and `early_order_deadline`: `{mode, deadline_over, orderable, orderable_again_from}` |
| `GET /products/{id}` | `api.products.read` | one product |
| `POST /products` | `api.products.write` | create a product (offline), optionally from a template (see below) |
| `PATCH /products/{id}` | `api.products.write` | name, texts, unit, gross price, deposit, active, quantity, always available, tax rate, price per unit, online period, categories (see below); not the manufacturer |
| `POST /products/{id}/attributes` | `api.products.write` | add a variant to a product, optionally from a template (see below) |
| `GET /categories` | `api.products.read` | categories: `id`, `name`, `parent_id`, `active`, `path`; filter `active` |
| `GET /taxes` | `api.products.read` | tax rates: `id`, `rate`, `active` (0 % only if the shop allows it) |
| `GET /products/{id}/next-order-day` | `api.products.read` | next pickup day of the product, its last order day and the `online_to` that `online_next_order_day` would set |
| `PATCH /products/{id}/attributes/{attributeId}` | `api.products.write` | same for a variant |
| `GET /manufacturers`, `GET /manufacturers/{id}` | `api.manufacturers.read` | read |
| `POST /manufacturers`, `PATCH /manufacturers/{id}` | `api.manufacturers.write` | create / change, same rules as the admin form (incl. `early_order_deadline_mode`) |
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

#### Discounts ("Aktionen")

Products (`GET /products`, `GET /products/{id}`) contain:

* `discount`: `percent` (null = no discount), `from`, `to` (`YYYY-MM-DD` or null), `status` (`none`, `active`, `planned`, `expired`), `active` (true if valid today)
* `discounted_gross_price` and `discounted_price_incl_per_unit`: price with today's discount (null if no discount is valid), also per variant. `gross_price` stays the normal price.

Order items (`GET /orders`) contain `discount_percent` (null = no discount), `original_unit_price_tax_incl`, `original_price_incl_per_unit` (weight products),
`original_total_price_tax_incl`, `original_total_price_tax_excl` (price of the line without discount) and `discount_amount_tax_incl`
(difference to the paid `total_price_tax_incl`). The answer of an instant order lists `discount_percent` and `original_price` per item.
Discounts can not be changed through the API.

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

#### Online period of a product

```
PATCH /api/v1/products/1428
{"online_next_order_day": true}

PATCH /api/v1/products/1428
{"online_from": "2026-12-08T08:00:00+01:00", "online_to": "2026-12-09T23:59:59+01:00"}
```

`GET /products` and `GET /products/{id}` return `online_from`, `online_to` (ISO 8601 or `null`) and `online_status`
(`none`, `planned`, `online_until`, `started`, `expired`). `online_from` / `online_to` accept ISO 8601 (with time zone),
`2026-12-09 18:00`, `2026-12-09T18:00` or a date (`online_to` then means 23:59:59). `null` removes a value.
`online_next_order_day: true` sets `online_to` to the order deadline of the next pickup day (see below) and removes `online_from`;
it cannot be combined with the two fields. A period puts the product online (`active` becomes 1); `active: 0` together with a period is refused (422),
as are a past `online_to` and `online_to` before `online_from`. `dry_run` and the action log work as for the other fields.

#### Categories, manufacturer and tax rates of products

```
GET /api/v1/categories
{"count": 2, "categories": [
  {"id": 16, "name": "Fleischprodukte", "parent_id": null, "active": 1, "path": "Fleischprodukte"},
  {"id": 21, "name": "Würste", "parent_id": 16, "active": 0, "path": "Fleischprodukte > Würste"}]}

GET /api/v1/taxes
{"count": 4, "taxes": [{"id": 0, "rate": 0.0, "active": 1}, {"id": 2, "rate": 10.0, "active": 1}, ...]}

PATCH /api/v1/products/346?dry_run=1
{"category_ids": [16, 21]}
→ {"dry_run": true, "id": "346", "changes": {"category_ids": {"old": [], "new": [16, 21]}}}

PATCH /api/v1/products/346
{"manufacturer_id": 4}
→ 422 {"error": {"status": 422, "message": "manufacturer_id cannot be changed; create a copy with POST /products (template_id, manufacturer_id) and set the old product offline", "details": {"manufacturer_id": 4}}}
```

* The internal categories (root, home, "all products") are not listed. Every product is always in "all products"; it is
  not part of `category_ids` and is kept when the categories are changed.
* `category_ids` replaces the categories of the product (`[]` = none). Unknown ids give 422 with the list of unknown ids.
* The manufacturer of a product cannot be changed: order lists and the manufacturer's billing assign order items via the
  current manufacturer of the product, so a change would move existing orders to the new manufacturer. `PATCH` with
  `manufacturer_id` gives 422, also with the current value (nothing else of the request is saved). To move a product to
  another manufacturer, create a copy with `POST /products` (`template_id` = old product, new `manufacturer_id`, name,
  price) and put the old product offline with `PATCH {"active": 0}`.
* `tax_rate` accepts the rates of `GET /taxes`, now also `0` when the shop allows 0 %.
* Action log: "Kategorien: Gemüse → Fleischprodukte, Würste".

#### Create a product or a variant

```
POST /api/v1/products?dry_run=1
{"template_id": 347, "name": "Forelle geräuchert", "gross_price": 7.00}

POST /api/v1/products
{"manufacturer_id": 5, "name": "Rote Rüben", "category_ids": [16], "tax_rate": 10, "gross_price": 2.50,
 "deposit": 0.30, "unity": "ca. 1 kg", "always_available": true}
→ 201 {"id": 353, "product": {...same as GET /products/353, "active": 0...}}

POST /api/v1/products/348/attributes
{"attribute_name": "2 kg", "template_id": "348-12", "gross_price": 15.00}
→ 201 {"id": "348-16", "product_id": 348, "attribute_id": 16, "attribute": {...}, "product": {...}}
```

Fields of `POST /products`: `manufacturer_id`, `name` (required, at least 2 characters), `category_ids`, `tax_rate`, `gross_price`,
`deposit`, `unity`, `price_per_unit`, `description_short`, `description`, `quantity`, `always_available`, `template_id`.
Fields of `POST /products/{id}/attributes`: `attribute_name` (variant name like "500 g"; a name that does not exist yet is
created) **or** `attribute_name_id` (id of an existing variant name, see `attribute_name_id` of the variants in `GET /products`),
`gross_price`, `deposit`, `price_per_unit`, `quantity`, `always_available`, `template_id`.

* **New products are always offline.** Put them online with `PATCH {"active": 1}` (or an online period). `active` is not accepted.
* **Template** (`template_id`): a product id (`347`) or a variant (`"348-12"`). Taken from the template unless given in the request:
  manufacturer, categories, tax rate, unit text (`unity`), deposit, price per unit settings (unit, amount, approximate weight,
  "use weight as amount") and the delivery rhythm incl. order deadline (only `POST /products`). For a template product with
  variants and without a given variant, deposit and price per unit come from its default variant. Never taken over: stock, images,
  descriptions, barcode, purchase price, discount, online period, variants. Without a template the tax rate is the manufacturer's default
  and the delivery rhythm the shop's default, like a product created in the admin area.
* **Price**: `gross_price` is the price of one piece. `price_per_unit` is `{"price_incl_per_unit": 24.90, "name": "kg"|"g"|"l",
  "amount": 1, "quantity_in_units": 0.5, "use_weight_as_amount": false}` or `null` (no price per unit even if the template has one).
  The price of the template is never used: if only `gross_price` is given, the price per unit is calculated from it
  (`gross_price / quantity_in_units * amount`); if only `price_incl_per_unit` is given, `gross_price` is calculated from it.
* `dry_run=1` checks everything and returns the values the new product/variant would get (`"dry_run": true, "product": {...}`
  resp. `"attribute": {...}`, incl. `attribute_name_created` and `first_variant`), nothing is saved.
* Same code as the admin: `ProductsTable::add()` (stock, "all products", purchase price setting), `ProductAttributesTable::add()`
  (as in the admin, the first variant sets the price of the product itself to 0), then the same price, deposit and stock methods as `PATCH`.
* Action log: `product_added_via_api` resp. `product_attribute_added_via_api` (and `attribute_added` for a new variant name), e.g.
  "API (ls-zentrale): **Forelle geräuchert** (Demo Fleisch-Hersteller, ID 353): neu angelegt (offline), Vorlage: Forelle (ID 347). Preis (brutto): 7,00 €, …".

#### Move pickup day

```
PATCH /api/v1/orders?dry_run=1
{"customer_id": 12, "from_pickup_day": "2026-11-20", "pickup_day": "2026-11-27"}
```

Same effects as "change pickup day" in the admin order list. The optional `order_detail_ids` pin exactly the previewed rows.

## Online period of products

Admin area → Products: clock button in the column *Status* (one product) or *Actions… → Online period for selected products*.
Manufacturers can use it for their own products (same rights as switching a product online/offline). The dialog has
*online from*, *online until*, the button *Only next order day* and *Remove period*.

* **Visibility**: a product is shown and can be ordered when `active = 1` **and** `online_from <= now <= online_to` (empty = open).
  This is a condition of the catalog query (`CatalogService::addDefaultConditions`), so it applies to the shop, search, categories,
  manufacturers, new products, start page, product page, instant orders, self-service and API orders. The catalog cache key contains the
  last passed limit, so the cache is renewed exactly when a period starts or ends.
* **Cart**: a product in the cart whose period is over is treated like a deactivated product: adding it is refused, finishing the order shows
  "… ist leider nicht mehr aktiviert …" and the product has to be removed from the cart.
* **Online from in the future**: saving a period sets `active = 1`. Until *online from* the product is *planned* (hidden, list shows "geplant ab …").
  This keeps a single switch for the admin and needs no job to put the product online on time.
* **Cronjob** `DeactivateExpiredProducts` (FCS cronjob, daily from 00:05, created and activated by a migration): products whose *online until* is over
  get `active = 0`, both fields are cleared and an action log entry is written per product (`product_online_period_expired`).
  A reached *online from* is cleared. The cronjob only tidies up the admin view; visibility does not depend on it.
* **Only next order day**: *online until* = last order day 23:59:59 of the next pickup day of the product, as shown in the shop: delivery rhythm,
  own send day of the order list, pickup day exceptions (e.g. Christmas, earlier deadline wins), and "individual date" (order possible until).
  Pickup days with a delivery break of the manufacturer or a global delivery break are skipped. Not available when members select the pickup day.
* **Individual date** (Sammelbestellung): the order deadline "order possible until" stays the deciding date for ordering. The online period is an
  additional, independent limit (both must allow the order). "Only next order day" gives the same date as "order possible until".
* Duplicated products do not take over the period.

## Settings

Admin area → **Settings** (super admin).

| Setting | Meaning |
|---|---|
| Bill orders in the cronjob without invoices (`FCS_BILL_ORDERS_WITHOUT_INVOICES`) | **No** (default): invoices are created as before. **Yes**: the cronjob "send invoices to customers" does not create invoices but marks all open order items with a pickup day **before the run day** as billed (cashless payments: status 11, cash: 12). No PDFs, no invoice numbers, no e-mails, no call to a cash register system. The result is written to the action log. Meant for shops that bill in another system. Needs the retail mode (`FCS_SEND_INVOICES_TO_CUSTOMERS`). |
| Address book (`FCS_CONTACTS_MODE`) | Which members appear in the address book (only for users with `contacts.read`): *only members who agreed* (default, checkbox in the member's profile), *all active members except those who objected* or *all active members*. "Active" means an enabled account that is not an API user. With the two last modes the privacy policy text is extended. Every retrieval is logged (type `customer_contacts_exported`); the admin activities list hides these entries unless the filter checkbox `showContactExports=1` is set or the type is selected in `types[]`. The checkbox is only shown if somebody has `contacts.read` or such entries exist (for non-admins: only their own). |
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
* **Deactivate products with an expired online period** (`DeactivateExpiredProducts`, FCS cronjob, daily from 00:05, created and activated by a migration): see [Online period of products](#online-period-of-products).
* **Clean up mail log** (`CleanupMailLogs`, FCS cronjob, daily from 03:40, created and activated by a migration): deletes expired mail log entries and expired SES events (see the two retention settings). It runs through the FCS cronjob system like the database backup, so no extra server cron entry is needed. Expired entries are also deleted while mails are sent and when the mail log or feedback page is opened.

* **Retention periods** (`DataRetention`, FCS cronjob, daily from 03:50, created and activated by a migration): see [Data retention](#data-retention). The cronjob runs, but deletes nothing until `FCS_DATA_RETENTION_ENABLED` is switched on.

## Data retention

The cronjob `DataRetention` (`bin/cake data_retention`, `--dry-run` only counts and changes nothing) applies the periods of the privacy policy
(`templates/element/legal/de_DE/privacyPolicy.php`). Every part works with cut-off dates, so a run after a longer pause catches up.

**Main switch `FCS_DATA_RETENTION_ENABLED` (default: off).** After the migrations nothing is deleted automatically, also on other installations
of this version. As long as the switch is off, the cronjob runs successfully but deletes nothing and sends nothing (no action log cleanup, no
database backups, log files, unconfirmed newsletter sign-ups, newsletter delivery status or inactive accounts, no notices); it logs the numbers of
what would be deleted, starting with "Löschfristen sind ausgeschaltet". The dry run and the preview page `/admin/inactive-customers` still show
the numbers and a clear hint with a link to the setting. Deleting inactive accounts needs this switch **and** its own switch
`FCS_INACTIVE_CUSTOMER_DELETION_ENABLED`. The mail log (`CleanupMailLogs`, `FCS_MAIL_LOG_RETENTION_HOURS`, SES events) does not depend on it.
The manual command `bin/cake newsletter purge_pending` still deletes when called by hand.

**Switching on:** first run `bin/cake data_retention --dry-run` and look at `/admin/inactive-customers`, then set "Löschfristen aktiv?" to yes
(settings). The first run catches up on everything that is overdue: on a copy of the shop's test data it would delete about 78 % of the action log
(entries older than 24 months) and all database backups older than 14 days except the latest one. Adjust the periods before, if needed.

**Inactive customers (3.6.4)**, only if `FCS_DATA_RETENTION_ENABLED` and `FCS_INACTIVE_CUSTOMER_DELETION_ENABLED` are on:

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

## High-resolution images

For **products, blog posts (and recipes), manufacturers and categories** (`app.responsiveImages.types` in `config/app_config.php`):

* **Original**: the upload is kept in `files_private/image-originals/<type>/<id>.<ext>` (outside the web root, not reachable by URL), longest edge at most 4000 px (`originalMaxEdge`), JPEG stored with quality 92, without metadata (see below). It is the source for later regeneration.
* **Width ladder**: `<id>-w<width>.<ext>` and `<id>-w<width>.webp` next to the existing files (e.g. `files/images/products/1/2/12-w800.jpg`). Widths and quality per width in `app.responsiveImages.widths` (default 200, 400, 800, 1200, 1600, 2400). Never upscaled: widths above the source are skipped, a source between two steps gets one step in its own width. The file name carries the real width, so the `srcset` is built without reading the images. Metadata is stripped from these public files.
* **Existing sizes stay** unchanged (`-home_default`, `-large_default`, `-thickbox_default`, `-home-default`, `-single-default`, `-medium_default`, `-large_default`, `-category_default`): admin, cart, PDFs, newsletter, the network plugin and the original's paths still use them. They are the `src` fallback in the templates.
* **Templates**: product list, tiles, product detail and lightbox, start page "products of the week", blog grid/carousel, recipe grid, blog detail, manufacturer list and detail, category image. Lazy images use lazysizes with `data-sizes="auto"` (the browser takes the real width, also after switching list/tiles); other images have a fixed `sizes` per layout. Without ladder (old image not yet regenerated) the plain `<img>` is rendered as before.
* **Delete**: deleting an image removes the old sizes, the ladder (only `<id>-w<number>.<image extension>`) and the original. `deleteUploadedImage` now only deletes image files, so the drawings of the start page blocks (`<id>-block.svg`) stay.
* **REST API**: `GET /api/v1/products` and `/products/{id}` return `image` (null without image) with `id`, `home`, `large`, `thickbox`, `srcset`, `webp_srcset` and `variants` (`width`, `src`, `webp`), all absolute URLs.
* **Network plugin** (`/api/updateProducts`): images from another shop have no original; the ladder is built from the largest copied file.
* Not converted: member photos (private, already 1200 px), slider, pages, start page blocks (own ladder 500/1000/1500).

### Metadata is removed on upload

Every image upload loses its metadata (EXIF including GPS, IPTC, XMP, comments, embedded profiles) before anything is stored
(`App\Services\ImageMetadataService`, Imagick):

1. the EXIF orientation is applied first (the pixels are rotated, so no image appears turned),
2. an embedded colour profile (e.g. Adobe RGB) is converted to sRGB with lcms, so colours do not get paler; CMYK without profile is converted to sRGB; an image without profile is treated as sRGB,
3. then all metadata and profiles are stripped. Files without metadata are not re-encoded. Animated GIF/WebP: metadata stripped per frame, no rotation or conversion.

Covered: every admin upload (they all go through `/admin/tools/doTmpImageUpload` or `doTmpPageImageUpload`: products, blog posts, manufacturers, categories, member photos, pages, start page blocks, so also the protected original), images taken over by the network plugin, images in the newsletter editor and the file manager in the editors (elFinder, hook in `config/elfinder/php/connector.minimal.php`). There is no separate slider upload in this fork.

The sRGB profile is `app.srgbIccProfile` (default: `vendor/tecnickcom/tcpdf/include/sRGB.icc`, part of the TCPDF dependency). If it is missing, metadata is still removed but colours are not converted. Without Imagick nothing is changed and a warning is logged.

Existing files: `bin/cake images_regenerate --clean-public` (dry run) / `--clean-public --execute` removes metadata from all images under `webroot/files` and the member photos, `--clean-originals [--execute]` from the protected originals. `--force` also cleans the public images. Only files with metadata or EXIF rotation are rewritten.

### Regenerate existing images

```
bin/cake images_regenerate                          # dry run: shows what would be generated (-v lists every image)
bin/cake images_regenerate --execute                # generate where the ladder is missing or incomplete
bin/cake images_regenerate --execute --force        # generate everything again (e.g. after changing widths or quality)
bin/cake images_regenerate --type products --id 123 --execute
bin/cake images_regenerate --clean-public [--execute]     # remove metadata from existing public images (no new ladder)
bin/cake images_regenerate --clean-originals [--execute]  # remove metadata from the protected originals
bin/cake cache clear_all                            # afterwards, the product lists are cached
```

Source is the original, for old images without original the widest existing file (for products usually the 800 px
`-thickbox_default`). Old images therefore get the ladder only up to their current width; sharper images need a new upload.
The command is idempotent and can be run again at any time. Run it as the web server user so the new files are writable for the shop.

Storage, roughly: for the 1127 product and 76 blog images of the test data (old images up to 800 px) the ladder adds about
150 MB (WebP about a third of it). A new 4000 px photo needs roughly 1 to 3 MB for the ladder plus 2 to 5 MB for the original.

## Installation and update

* Requirements as in the [README](README.md). No extra PHP extension is needed (the monthly invoices to manufacturers do not use `calendar`).
* Update from 3.5 or 4.x: put the code of branch `lieblingsspeis` on the server, back up the database, run `bin/cake migrations migrate` (and the plugin migrations as in the original update guide), clear the cache.
* After the update run `bin/cake pages_rebuild_slugs` once. It computes the page addresses (slugs) again.
* Copy `config/elfinder/php/connector.minimal.php` to `webroot/js/elfinder/php/` again (metadata hook for the file manager).
* For the high-resolution images run `bin/cake images_regenerate` (dry run), then `bin/cake images_regenerate --execute` as the web server user and clear the cache. The folder `files_private/image-originals` must be writable.
* MariaDB 10.11 and MySQL 8.0 are both tested. Maintainer's own checklist for the production switch is not part of this repository.

## Tests

PHPUnit tests as in the original (`vendor/bin/phpunit`). New tests: `ApiOrdersWriteTest`, `ApiOrderCommentTest`, `ApiSecurityTest`, `ApiActionLogTest`, `ApiContactsSettingsTest`, `ApiProductBaseTest` (categories, tax rates, creating products and variants),
`BillOrdersWithoutInvoicesCommandTest`, `ProductOnlinePeriodTest`, `ShopSearchTest`, plus the tests of the API controllers. Images: `ResponsiveImageServiceTest`, `ImagesRegenerateCommandTest`, `ImageMetadataServiceTest`. Mail log: `MailLogServiceTest`, `MailLogsControllerTest`, `SesEventsTableTest`, `SesEventsProcessorTest`. Discounts: `ProductDiscountServiceTest`, `ProductDiscountTest`. Earlier order deadline: `EarlyOrderDeadlineTest` (uses `DateTime::setTestNow()`, which `MyTimeHelper::getCurrentDay()` now follows). Newsletter download, automatic preheader and feedback page: `NewsletterCampaignsControllerTest`, `NewsletterPreheaderServiceTest`, `NewsletterSesEventsControllerTest`. Retention periods: `DataRetentionCommandTest`. Activities filter for contact exports: `ActionLogsControllerTest` (Admin plugin). The suite passes (08.12.2026, merged release state): 1236 tests, 9 skipped, no failures; with the product base API (`feature/api-produktbasis`): 1254 tests, 9 skipped, no failures.
