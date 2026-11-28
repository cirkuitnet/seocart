# Changelog

All notable changes to SEOCart are documented in this file.

The format is based on [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/), and
the project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html). Before
version 1.0, a **minor** version may contain breaking changes and a **patch** version does
not; no compatibility promise exists until 1.0.

Every pull request that changes behaviour a merchant or a developer can see adds an entry
under `[Unreleased]`. The release process moves those entries under the new version heading.

## [Unreleased]

This is the platform foundation and the two proofs built on it: a product with its stock,
and money through one calculation pipeline to a placed, paid and partially refundable
order. **The storefront so far is three blocks for a product's page,** its price, its options
and an add-to-cart form; past adding to the cart, a shopper reaches the cart and checkout only
through the Store API (`seocart/store/v1`), payment is by bank transfer, cheque or cash on
delivery, which the merchant records as received, and the only admin surface is the product editor's Product data area. The plugin registers the store
settings route (`GET` and `PATCH`), the stock adjustment route, ability and command, the
product route at `wp/v2/seocart-products`, the Store API's cart, checkout and order-status
routes, the `wp seocart` maintenance commands, three Site Health tests and its own
background jobs. Activation installs the plugin's database tables, its roles and
capabilities, one installation record, a data key for secret settings and the recurring
jobs. The rest is the skeleton and the checks that keep it releasable.

### Added

- The plugin main file, `seocart.php`. It checks the PHP and WordPress versions, registers a
  PSR-4 autoloader for the `SEOCart\` namespace, and hooks the kernel to `plugins_loaded`.
  On a site below PHP 8.3 or WordPress 7.1 it shows an admin notice and does not load.
- A kernel, `SEOCart\Platform\Kernel\Kernel`, that boots once per request and builds each
  module only when it is first used.
- An `uninstall.php` that deletes nothing. Uninstalling preserves store data by design.
- The planned directory layout under `src/`, `assets/`, `templates/`,
  `languages/` and `tests/`.
- Composer and npm tooling, with committed lockfiles. Runtime libraries are copied into
  `vendor-scoped/` and prefixed by Strauss; Action Scheduler is copied without a prefix.
- Quality gates: a PHP syntax check, PHP_CodeSniffer with the WordPress Coding Standards
  and PHPCompatibilityWP, PHPStan at level 5 with no baseline, ESLint, Stylelint and
  Prettier, and a compiled-asset size budget that runs on every build.
- A PHPUnit configuration with three suites: `unit` and `tools`, which never load WordPress,
  and `integration`, which runs against WordPress and a real MySQL database.
- A unit test that keeps the plugin header, the version constants, the package manifests
  and the requirements table in `README.md` in agreement.
- A custom PHP_CodeSniffer standard, `SEOCart`, with its own self-tests. It rejects a
  JSON-Schema array spelled out outside the schema module, a raw option write outside the
  settings registry, money arithmetic in an interface adapter, and `eval()`.
- The integration test harness: query, hook and file-load counters, and a test that holds
  an idle request to zero plugin queries, 8 loaded files and 13 registered hooks.
- The end-to-end harness: Playwright with the WordPress test utilities and axe-core, and a
  first test that finds SEOCart active on the Plugins screen.
- Scripts under `bin/dev/` that create and remove a disposable WordPress site or test
  database, optionally with WooCommerce or Polylang active, and a check that nothing is
  left behind.
- Release packaging: `bin/build-zip.php` builds a reproducible zip from `.distignore`, and
  `bin/check-zip.php` rejects a zip that is over budget or holds a file that must not ship.
- `readme.txt` for the WordPress.org directory, with checks for its headers, its build
  steps, the licences of bundled libraries, and an "External services" section generated
  from the one list of outbound endpoints.
- GitHub Actions workflows for pull requests, nightly runs, end-to-end tests, code scanning,
  releases and the WordPress.org deployment, and a script that lints them.
- Contributor documentation: `README.md`, `CONTRIBUTING.md`, `SECURITY.md`,
  `CODE_OF_CONDUCT.md`, issue templates and a pull request template that
  carries the definition of done.
- Developer documentation under `docs/`: development setup, testing, releasing, a tour of the
  architecture, migrations, and a walkthrough that adds a field to one operation and shows the
  route, the ability, the command and the OpenAPI document change from that one edit.
- The capability model, which activation installs: fine-grained `seocart_`
  capabilities that fail closed, role bundles for store staff and customers with an
  installer that never re-grants a capability a merchant removed, the product post type's
  capability map, one `map_meta_cap` callback, and a test that fails when a SEOCart REST
  route does not use the plugin's permission callback.
- The shared kernel under `SEOCart\Support`: exact money in integer minor units with
  checked overflow and largest-remainder allocation, fixed-scale decimals without floats or
  PHP extensions, the ISO 4217 currencies with their minor units, amounts carrying net, tax
  and gross, frozen exchange rates with a fingerprint, locales, addresses, time-ordered
  identifiers, and one table of error codes with its HTTP status and
  translatable message per code.
- The database layer, `SEOCart\Platform\Database`. It has
  three parts:
    - A transaction wrapper that nests with savepoints, refuses to commit after `$wpdb`
      reconnects or after a commit it did not send, and re-runs a deadlocked unit of work.
    - A lock service that uses `GET_LOCK` where a probe shows it can be trusted and a
      `locks` table otherwise.
    - A migrator that records each migration and checks every table against its declaration
      in `information_schema`. It runs as `wp seocart migrate`.
- The authorization check that application services use: the acting user or process is
  named explicitly, never assumed from the logged-in user, and an action it may not take
  fails with a "not allowed" error (HTTP 403) that names the capability it needs.
- The operations mechanism: one declaration per operation compiles its REST route, its
  ability, its WP-CLI command, its permission check, the privacy rules of its fields, and
  the generated OpenAPI document and reference pages (`docs/openapi.json`,
  `docs/reference/`). The first operations read and change the store settings.
- A data registry. It lists every table, migration, option, capability, role and job group
  the plugin owns, the privacy handling of each personal-data column, and the retention
  policies. Tests fail when a site holds a plugin table, column or option that nothing
  registered.
- One documented error shape for the REST API, abilities and WP-CLI commands: every error
  carries `status`, `details` and `correlation_id`. Internal failures, such as database
  errors, reach a client only as a generic message with the correlation id, and their
  details go to the error log. Every operation response is sent with
  `Cache-Control: no-store, private`, plus `Vary: Cookie` when the request was
  cookie-authenticated.
- Domain events and a transactional outbox. An event that must not be lost is stored in the
  same transaction as the change that raised it and is delivered after the commit, at least
  once, as a `seocart_` action, with each listener contained so one failure cannot stop the
  others. A delivery that fails is retried after 1, 4, 16 and 60 minutes, then parked. `wp
seocart outbox drain|status|prune` runs and inspects delivery.
- A typed settings registry. Every plugin option is declared
  once, listed in the data registry and written only through the settings store, and none
  is autoloaded. An independent setting has an option of its own; settings that belong
  together share one versioned document saved by compare-and-swap. The first settings are
  the store's base currency (default USD) and the capability installer's per-site record of
  what it has granted.
- Encrypted secret settings. A setting classed as secret is sealed with XChaCha20-Poly1305
  under a random data key, which `SEOCART_ENCRYPTION_KEY` in `wp-config.php` wraps when it
  is defined; the WordPress salts are never used. A canary record, a Site Health test and
  `wp seocart secrets status|rotate|rekey` report, rotate and re-seal the keys. No read,
  error, log line or command ever prints a secret.
- A logger and `wp seocart doctor`. Log lines go to a new `logs` table, kept 30 days, each
  with the correlation id of the request that caused it. Personal data is redacted and
  secrets are dropped according to the plugin's own data declarations, card numbers are
  removed from every line, and a line written by work that is later rolled back is still
  kept. `wp seocart doctor` checks the schema, the migrations, the locks and the event
  outbox without changing anything, and exits non-zero when it finds a problem.
- Installation. Activating the plugin installs it on the current site (and on each new site
  of a network as it is created): its database tables, the store roles and capabilities,
  and one small installation record, the only option the plugin autoloads. Deactivating and
  uninstalling remove nothing, and a capability the site owner took away is never granted
  again. While the database schema and the code disagree, the store refuses every change
  with `store.unavailable` (HTTP 503) and says so in an admin notice. When the site's
  address changes, or the site looks like a copy, Safe Mode stops the copy from acting as
  the store until an administrator confirms it.
- Background jobs on the bundled Action Scheduler. A job with a key is queued once; a
  failing job is retried, then recorded as failed and counted; jobs run on WP-Cron, from `wp
seocart jobs run` and from a short tick on admin requests; `wp seocart jobs status`
  reports them; and cleanup touches only the plugin's own jobs, never another plugin's. The
  first jobs deliver missed events, prune the event outbox and apply database migrations a
  little at a time. A request that publishes events ends its response before their listeners
  run, or, where the server cannot end it early, hands their delivery to the job runner. The
  main file now loads the bundled Action Scheduler so that it takes part in choosing the
  newest copy on the site.
- `wp seocart doctor` now checks background jobs: that a runner has started one recently,
  that a supported copy of Action Scheduler with its own store is in control, and that
  none has failed. `--residue` also lists the plugin's leftover jobs. Log lines past
  their retention period are deleted by a daily job.
- The foundation modules now run in the plugin. `GET`/`PATCH /seocart/v1/settings` and
  `wp seocart settings get|update` read and change the store settings for users with
  `seocart_manage_settings`. `wp seocart migrate|safe-mode|outbox|jobs|doctor|secrets` are
  available. Background jobs run on WP-Cron, from admin requests and from
  `wp seocart jobs run`. Site Health shows SEOCart's database schema, stored secrets and
  background jobs. When the stored secrets can't be opened, Safe Mode turns on and says why.
  Deactivating cancels the plugin's own background jobs and changes nothing else. An idle
  front-end request still runs no plugin query.
- An operation whose input or output holds personal data or a secret can't be exposed to
  agents.
- The `seocart_product` post type, served at `wp/v2/seocart-products` (by the plugin's own controller, as a later entry
  says), and the catalog's tables for products, the posts they are bound to,
  variants and prices. A product is written through that route or the product editor, and a
  product post created by another path is an incomplete product that cannot be sold until it is saved that way. Deactivating the plugin removes the product permalinks;
  reactivating adds them back.
- A generated hooks reference, `docs/reference/hooks.md`: the `seocart_` action fired for
  each domain event, with its delivery and payload, and every filter the plugin applies
  (today `seocart_end_response_early`). It is regenerated by `composer docs:generate` and
  checked for drift by `composer docs:check`.
- Stock for each product variant: a stock item per variant, an append-only stock ledger,
  expiring checkout holds and order allocations. Holds are taken without overselling, even
  under concurrent checkouts; an expired hold is reclaimed at once by the next checkout that
  needs its units and by a sweep every five minutes. Adjusting on-hand stock writes a ledger
  entry and fires `seocart_stock_adjusted`; reclaiming an expired hold fires
  `seocart_stock_hold_expired`. `wp seocart doctor` checks that every stock counter agrees
  with its rows.
- Stock adjustment, the first store operation offered on every surface from one
  declaration: `POST /seocart/v1/stock-items/{variant_id}/adjustments`, the ability
  `seocart/adjust-stock` and `wp seocart stock adjust`. It needs `seocart_manage_inventory`,
  on REST takes the variant from the URL only, and accepts an optional `expected_on_hand` so a
  retried request cannot apply twice. The ability is marked destructive and is not offered to
  agents.
- A product write service that saves a product's post and its commerce fields (SKU, a price
  in the store's base currency, a compare-at price and a weight) in one database
  transaction, gives the product's variant its stock item, and records
  `seocart_product_saved` through the outbox. A save that fails leaves a live product on
  sale as it was; a save cut short by a crash, a lost connection or another plugin ending
  the transaction leaves the product unsellable until it is saved again; a save without a
  price leaves the product incomplete.
- The block editor saves a product's title, content, SKU, price, compare-at price and
  weight in one request: `wp/v2/seocart-products` is served by the plugin's own posts
  controller, which adds a `seocart` object to product responses (with the product's sale
  status), and the Product data area in the product editor edits it. Autosaves and restoring a
  revision never touch the commerce fields.
- A product post created by a path the plugin doesn't own (`wp post create`, an import, a duplicator, another plugin) becomes an incomplete product that can't be sold until it is saved through the product editor or the REST API. Trashing a product releases its checkout holds, and deleting its post deletes the product, its commerce rows and its stock item while keeping the stock ledger, or refuses the delete when that can't be done cleanly, for example while an order holds its stock. If the product can't be changed after WordPress has deleted the post, the product is kept and `wp seocart doctor` reports it.
- `wp seocart doctor` also checks the catalog: products with no post, product posts with no product, bindings to deleted posts, variants with no stock item, stock items with no variant, saves left unfinished and other orphaned rows, plus third-party callbacks on the product save and delete hooks and, with a multilingual plugin, product posts whose binding disagrees with their translation group. `wp seocart doctor --repair` fixes what is structural and fully recoverable, then runs the checks again; it never changes a price, a variant, a product's source post or the stock ledger.
- A product can have one post per language. With Polylang active, a product's translations share its one SKU, price and stock, and the product endpoint sets and reads a post's language and the post it translates (`seocart.locale`, `seocart.translation_of`), which Polylang's free edition doesn't offer over REST. Deleting a translation removes it from the product only; deleting the product's source post hands the source to the oldest remaining published translation. A product is not for sale in a language it has no post in.
- Products are served at `/products/<slug>/`, with their archive at `/products/`, whatever the site's permalink front. `wp seocart doctor`'s runner check passes on a new site until one of SEOCart's jobs has waited longer than the runner's window.
- The Store API namespace, `seocart/store/v1`, and its session read (`GET /seocart/store/v1/session`), which returns a REST nonce and the signed-in user's id without ever setting a cookie. Every Store API write needs the `X-SEOCart-Store: 1` header, a valid nonce when the request carries a login cookie, and the cart token once a cart exists (the `seocart_cart_token` cookie, sent by cart writes and never by a read, or the `X-SEOCart-Cart-Token` header), and is rate-limited per client in a counter table (or the persistent object cache) that is emptied after a day; a proxy's forwarded address is trusted only when `SEOCART_TRUSTED_PROXIES` names the proxy. A request to an unknown path or with the wrong method under the plugin's namespaces answers in the plugin's error shape.
- The calculation pipeline, the one place that produces totals: a pure engine that prices a cart's lines in the store's base currency, applies promotion discounts and free shipping, adds shipping and fees, computes tax on net- or gross-authored prices, and allocates every rounded figure so that parts sum to their whole, with a trace of each step and rounding. It reads all prices in one query, takes its shipping and tax quotes from built-in flat-rate stand-ins for now, and is reachable through the Store API's cart and checkout.
- Orders, which the checkout creates: the order tables (lines, adjustments, tax components, addresses, totals snapshots with their calculation trace, an append-only event history), a status registry whose allowed transitions are enforced by the database update itself, order numbers allocated atomically (never reused, not guaranteed gapless), a guest access key stored only as a hash and valid for 72 hours, lookups by uuid only, and the frozen exchange-rate context each order references. An order copies every name and amount it displays, so later catalog changes never alter it. Three events: `seocart_order_created`, `seocart_order_placed` and `seocart_order_status_changed`.
- Tax-inclusive pricing: every authored amount (a price, a promotion, a shipping rate, a fee) keeps the basis it was entered in, net or gross, and tax is worked out under two new store settings, the cross-zone policy (`fixed_net`, the default, keeps a gross price's net the same everywhere; `fixed_gross` keeps the gross the same) and the tax rounding mode (`per_line`, the default, or `per_subtotal`). Compound and additive tax rates, tax-exempt customers and discounts or fees spanning net and gross prices are supported, and every line, adjustment and tax component keeps net + tax = gross, in the cart's currency and the store's base currency. The totals' subtotal, discount, shipping and fee figures are net amounts.
- A cart through the Store API: `GET /seocart/store/v1/cart`, `POST /seocart/store/v1/cart/lines` (a batch of lines) and `PATCH /seocart/store/v1/cart/lines/{line_identity}` (a new quantity; 0 removes the line). No cart exists until its first line; that write sends the cart token, and every later write renews the cookie for as long as the cart is kept (7 days after a guest's last write, 30 days after a signed-in customer's). Once a cart has become an order, the next write starts a new cart. Every answer carries the cart's version, its lines and its totals from the calculation pipeline; every write must name the version it was based on, and a write based on an older one is refused with `cart.version_stale`, whose details carry the current version and totals. Identical lines merge; a cart holds up to 50 lines and a line up to 99,999 units; a client may start up to 50 carts a day; an expired cart is invisible at once and removed by an hourly job.
- An order-status read for shoppers, `GET /seocart/store/v1/orders/{uuid}`: the order's number, status, payment status, totals and lines, with no address or email. It answers only the order's own customer or a request carrying the order's access key (the `X-SEOCart-Order-Key` header, never a query parameter, so the key stays out of server and browser logs) before the key expires; every other request, whatever the reason, gets the same 404. Orders are addressed by uuid only, and the response is never cached.
- Payments, which the checkout reaches: payment intents and an append-only transaction ledger, a gateway contract with a built-in stand-in gateway, and one path that applies a gateway's result exactly once however often it is delivered. A result whose amount or currency does not match the order is recorded without being applied, and the order is put on hold and flagged for review; refunds can never exceed what was captured, in the order's currency or the store's. `seocart doctor` checks the ledger against each order's payment figures. Five events: `seocart_payment_intent_created`, `seocart_payment_authorized`, `seocart_payment_captured`, `seocart_payment_failed` and `seocart_payment_status_changed`.
- Partial refunds, without a screen for them yet: a refund names units of an order's lines and, optionally, its shipping, and returns exactly the net, tax and gross the order stored for them, in the order's currency and at the exchange rate the order was placed at, whatever the rates are now. Refunds can never exceed the units sold, any tax component, or what was captured, and a line refunded unit by unit returns its stored figures to the cent. A refund records its claim before the gateway is asked, so a refund whose answer was lost is found and recorded once: the same refund asked again while its claim is open asks the gateway what became of it instead of asking for it again, a claim the gateway cannot account for waits for a person (a user with `seocart_override_money_state` settles it, and until one does, the payment takes no other refund), a different refund of the same payment waits until that claim is settled, a declined refund asked again is a new refund, and `seocart doctor` reports a claim nobody settled. A refund the gateway made but the store could not record is kept for review and the order flagged. `seocart doctor` checks each refund against its parts. One event: `seocart_refund_recorded`.
- A checkout session through the Store API: `PUT /seocart/store/v1/checkout` stores the cart's billing and shipping addresses and the chosen shipping and payment methods, replacing the whole session each time, and moves the cart's version on. Once a shipping address is set, every cart answer's totals include shipping to it. The session is removed with its cart. Also the idempotency keys an order placement claims, kept for 30 days and pruned hourly; `seocart doctor` reports a key left claimed for over an hour, and `--repair` removes it.
- Order placement through the Store API: `POST /seocart/store/v1/checkout` with an `Idempotency-Key` header turns a cart with a complete checkout session into an order. It checks that every line can be sold, holds stock, records the order and its promotion uses, then asks the payment gateway (the built-in stand-in for now) outside any database transaction and settles the result: an accepted payment allocates the stock and converts the cart, a decline releases everything and reopens the cart, and a payment that does not match the order puts it on hold. A retry with the same key gets the first answer instead of a second order, and a request made while one is in progress is told when to retry. The answer carries the order's access key once; the copy kept for retries is sealed so that only a retry with the same idempotency key and cart token can read it. A cart whose total is zero is placed without a payment and accepted as paid. A payment that is still waiting when its window ends is treated as declined, and its stock and promotion uses are released. Declined attempts are limited per cart, and a job every five minutes settles placements whose answer was lost. The plugin refuses to activate on a database that replicates with a statement-format binary log, and `seocart doctor` reports it. A product's REST object now carries its `variant_id`. A placement writes the stock holds and the allocations of all its lines in one statement each and reads the checkout session once, so a ten-line order costs about a sixth fewer database statements than it first did. One event: `seocart_stock_allocated`.
- Switching a cart's currency: `POST /seocart/store/v1/cart/currency` moves an open cart to another currency the store sells in, drops the checkout's frozen shipping and tax quotes and reprices the cart, using a variant's own price in that currency or converting its base price where the currency allows it. It is one versioned cart write, so a stale request is refused with the current totals; it is refused while an order from the cart is being paid; a currency the store does not sell in gets the same refusal whatever the reason; and switches are limited per cart.
- Selling in more than one currency, without a screen for it yet: a store's enabled currencies, each with its own rounding rule, and manual exchange rates saved as append-only versions. A cart priced in an enabled currency uses a variant's price in that currency when one exists and otherwise converts the base price at the current rate version, if the currency allows conversion; a variant with neither is left unpriced. Saving a new rate version changes what carts show from then on and never an order already placed, which keeps the exchange-rate context it was placed at.
- Promotion codes: percentage, fixed-amount and free-shipping promotions with a currency, a validity window and an optional usage limit that cannot be exceeded however many checkouts race for the last use. A shopper applies a code with `POST /seocart/store/v1/cart/codes` and removes it with `DELETE /seocart/store/v1/cart/codes/{code}`; the cart's answer lists its codes and its totals show each discount. A cart holds up to five codes, made of letters, digits, `_` and `-`. An unknown, expired, used-up or wrong-currency code gets the same refusal, and the codes tried are limited per cart and per client. `seocart doctor` checks each promotion's use count against its usage records. Nothing creates a promotion yet except code and tests.
- An outbound HTTP client, `SEOCart\Contracts\HttpClient`, the one way the plugin and its extensions will call an external service. A request goes only to a host declared together with what the readme's External services section discloses about it, over HTTPS through WordPress's HTTP API. It follows no redirect, gives up after at most 30 seconds or at an answer over 1 MB, is never retried, and is logged without its query string, headers or body. Where WordPress sends with cURL, as it does wherever PHP has the extension, its certificate checks, timeouts, URL and no-redirect rule are re-asserted at the last hooks WordPress offers before cURL sends, and a call whose arguments or options can no longer be recognised as its own is refused rather than sent. Code in the same process that replaces the Requests library's hooks or transport, or hooks in after the client, can still interfere, and WordPress's socket transport, used without cURL, runs hooks of its own. Nothing in the plugin calls an external service yet.
- Payment gateways as separate plugins. The gateway port is now a public, versioned payment contract in `SEOCart\Contracts\Payment` (0.2.0): a gateway plugin registers on the `seocart_register_payment_gateways` action and declares which operations it supports in which currencies, which external services it calls, and its credentials, which are kept as one sealed settings document per gateway and read only when a call needs them. A payment records the mode it was created in, test or live, and keeps using that mode's credentials; an operation its gateway does not declare is refused before the gateway is asked (`payment.operation_unsupported`), and a gateway that is not installed or cannot read its credentials is unavailable (`payment.gateway_unavailable`) without affecting any other. A checkout's payment method is now any gateway the store has set up: the session accepts only a registered, configured gateway, and placement also checks the order's currency (`checkout.payment_method_unavailable`). The built-in stand-in gateway is not registered on a production site unless `SEOCART_STUB_GATEWAY` is defined as `true`.
- Where WP-Cron does not run reliably, Site Health and `wp seocart doctor` now advise a system cron that runs `wp cron event run --due-now` as well as `wp seocart jobs run`, which runs only SEOCart's own jobs.
- Operating payment gateways: `wp seocart gateway status|enable|disable|mode|configure`. Switching a gateway off takes it out of checkout at once, while the payments it already holds can still be captured, refunded and reconciled; under Safe Mode every gateway takes new payments in test mode and live calls are refused. `configure` writes a gateway's settings from a private JSON file and, for a gateway plugin that implements `SEOCart\Contracts\Payment\ProvisionsWebhooks`, sets up the provider's webhook endpoint for this site and stores its signing secret. The status reports each gateway's mode, credentials and open payments, and a gateway plugin whose registration was refused, with the reason. Site Health and `wp seocart doctor` gain a gateways check (open payments a gateway can no longer be asked about, critical after a day), and doctor now fails on the stored secrets' critical verdict, as Site Health does, for example without `SEOCART_ENCRYPTION_KEY`.
- Refunds by operation: `POST /seocart/v1/orders/{order_uuid}/refunds` and `wp seocart order refund <order_uuid>`, for users with `seocart_refund_orders`, refund units of an order's lines and its shipping with a reason from a declared list and an optional note. The `Idempotency-Key` header (`--idempotency_key` on the command line) is required: asking again with the same key returns the same refund, never a second one, and the same key with a different request is refused. The shipped order-agent role's refunds are capped per order and per rolling 24 hours, in the store's base currency (`refund_caps` settings, 250.00 and 1000.00 by default; empty means uncapped), and a refund over a cap is refused whole (`payment.refund_cap_exceeded`). Every refund adds a `refund_recorded` event to the order's history, and a note that carries a card number is refused. On the command line, a field that takes a list is given as JSON and a yes/no field is a flag.
- Settling a refund claim and clearing the unreconciled-money flag, for users with `seocart_override_money_state`: `POST /seocart/v1/refund-claims/{refund_uuid}/settlement` and `wp seocart refund settle <refund_uuid> --statement=refunded|not_refunded --note=<text>` end a refund claim the gateway could not answer. Core asks the gateway once more and its reading decides when it can; only when it cannot does the person's statement decide, and a refund recorded on a person's word flags the order as holding unreconciled money. A claim declined this way frees the order for a new refund. `POST /seocart/v1/orders/{order_uuid}/money-reconciliation` and `wp seocart order reconcile <order_uuid> --note=<text>` clear that flag, and provider results that landed before the clearance no longer block refunds. Both are recorded in the order's history, and a note that carries a card number is refused.
- Capturing and voiding payments by operation: `POST /seocart/v1/payments/{intent_uuid}/captures` and `wp seocart payment capture <intent_uuid> [--amount_minor=<amount_minor>]`, for users with `seocart_capture_payments`, capture an authorized payment in full or, where the gateway declares partial capture, in part; `POST /seocart/v1/payments/{intent_uuid}/voids` and `wp seocart payment void <intent_uuid> --reason=<code>`, for users with `seocart_void_payments`, void an authorized payment with a reason from a declared list. A void leaves the accepted order alone, or holds it for a person when nobody asked for the void. A gateway's answer about a state the payment has already left changes nothing, and an approval that arrives after the payment moved on is kept for a person; a provider's approval that arrives after it declined the same payment is kept for a person too, never mistaken for a repeat. When a payment provider needs the shopper to act (for example to confirm with their bank), placement now answers `next_action` with what to do and a return address that carries only the payment's identifier, keeps it for a retry of the same request, and `POST /seocart/store/v1/checkout/resume` settles the payment once the shopper is back, or answers that the provider is still waiting on them. When the shopper's time to act runs out, the payment is voided at the gateway before the order's stock and cart are released, whether the end is noticed by the store's own check or by a late resume, and a shopper who finished in time is settled as approved instead. A capture or a void goes on once a person has cleared the order's unreconciled money, and is refused only for money that landed since. An authorization the store refused to send is declined locally and released at once, and is not counted against the shopper's decline cap. New errors: `payment.not_voidable`, `payment.capture_exceeds_authorized`, `payment.operation_declined`, `payment.gateway_no_answer`.
- Webhooks: `POST /seocart/v1/webhooks/{gateway_id}/{mode}` receives a payment provider's signed deliveries for a gateway plugin and the mode it names. The gateway plugin checks the signature before anything of the delivery is read; a delivery that fails it is refused and only logged, up to a limit per sender and hour. Every accepted delivery leaves a receipt, kept for thirty days, that says what was decided: an authorization or a void of an order still waiting for its payment is settled the way a placement is; a capture or a void of an accepted order is applied to it; a void the store never asked for holds the order for a person; a provider's answer about a state the payment has already left changes nothing; a repeat of a delivery already decided is a repeat; a dispute is recorded against its order without holding it. A refund the provider reports is matched to the claim that asked for it, and a refund nobody asked for, a refund of another amount, or a refund the provider later reports failed after the store counted it, is kept for a person with the order held and its money flagged as unreconciled. `wp seocart doctor` counts the deliveries kept for a person by reason, and says that a delivery failing on every retry leaves no receipt and shows only in the log.
- Products can be organised in categories, brands and tags, each with its own archive page. Categories form a tree, and a product can be in as many as you like. WordPress's own screens under Products manage them, a product is given them in the block editor, and each category, brand and tag lists its products at `/product-category/<parent>/<child>/`, `/product-brand/<slug>/` or `/product-tag/<slug>/`, in your theme's archive template. Store managers and catalog editors manage them. Deleting a category, brand or tag never deletes a product, and a copy of a product keeps them.
- Stock kept per location, without a screen for locations yet: every store starts with one location, its default, named after the site, and an upgrade puts all the stock the store had there. Every stock count, checkout hold, order allocation and stock movement now records its location, while whether a variant's stock is counted, its backorder policy and its low-stock threshold are kept once for all its locations. Checkout holds stock at the default location, and the stock adjustment route, ability and command count stock there; a paid order whose hold has lapsed takes its units from wherever the store has them. Three store settings say how an order that no single location can ship whole will be fulfilled once checkout routes orders, `inventory.multi_location_fulfilment` (`split`, the default, `transfer` or `refuse`), and how many days a transfer between locations takes and is warned of ahead (`inventory.transfer_lead_days` and `inventory.transfer_warning_days`). `wp seocart doctor` checks the stock of every location and reports stock at a location that no longer exists, a store with no default location or none that ships online orders, and units left at a deactivated location; `--repair` makes a store's first active location its default when it has none, and gives a variant without its stock policy or its stock at the default location what it lacks. The stock events still name each variant once with all its units, and now also name the units at each location (`location_variant_ids`, `location_ids` and `location_quantities`); a stock adjustment's event gives the variant's units on hand and available over every location, and the location's own beside them (`location_id`, `location_on_hand` and `location_available`).
- Locations can be listed, added, changed, deactivated and deleted, before their screen exists: `GET` and `POST /seocart/v1/locations`, `PATCH` and `DELETE /seocart/v1/locations/{location_uuid}`, `POST /seocart/v1/locations/{location_uuid}/deactivation`, and `wp seocart location list|create|update|deactivate|delete`, with an ability for each. A location has a name, an address, which appears on documents your customers receive, a phone number, shown only to people who may see personal data, whether it ships online orders and offers pickup, how soon pickup orders are ready, pickup instructions, its pickup hours day by day, and its priority when orders are routed. A change touches only the fields you give it. Making another active location the default leaves the store with exactly one default. The default location cannot be deactivated or deleted, and a location with any stock history, stock, checkout holds, orders or transfers is kept and can only be deactivated, which stops orders being routed to it at once and leaves its stock where it is. Stock can be adjusted at a location you name (`location_uuid` on the adjustment route, ability and command; left out, the default location), and `GET /seocart/v1/stock-items?variant_ids=…` and `wp seocart stock list --variant_ids=…` show, for up to 200 variants, each one's stock settings, its units at every location and how many are for sale. Users with `seocart_manage_inventory` list locations and stock; users with `seocart_manage_settings` change locations. `wp seocart doctor` also reports stock history at a location that no longer exists. New errors: `stock.location_in_use`, `stock.location_is_default`, `stock.location_invalid`, `stock.variant_ids_invalid`.
- Stock can be transferred between locations, before their screen exists: a transfer of up to 500 lines is drafted from one location to another, sent whole, which takes its units out of the source at once and is refused when the source cannot send every line, and received in parts at its destination, with units lost on the way written off. `GET` and `POST /seocart/v1/stock-transfers`, `GET` and `PATCH /seocart/v1/stock-transfers/{transfer_uuid}`, `POST` to its `dispatch`, `receipts` and `cancellation`, and `wp seocart transfer list|get|create|update|send|receive|cancel`, with an ability for each; a receipt says how many units of each line it expects already received and already lost, so the same receipt sent twice is recorded once, one that only writes units off included. Deactivating a location can move its available stock to another location as one transfer, worked in the background (`move_stock_to` on the deactivation route and on `wp seocart location deactivate`), and asking again answers the same move, or, once that move has finished and the location has available units again, starts a new one; turning the location on again ends the move, the units moved so far staying where they arrived. Users with `seocart_manage_inventory` manage transfers, and moving a deactivated location's stock needs it beside `seocart_manage_settings`. `wp seocart doctor` also checks transfers: lines that received or lost more than they sent, units on the way that the stock history does not explain, transfers waiting longer than `inventory.transfer_warning_days`, and transfers naming a location that no longer exists. New errors: `stock.transfer_invalid`, `stock.transfer_not_found`, `stock.transfer_receipt_conflict`, `stock.transfer_refused`, `stock.transfer_same_location`, `stock.transfer_state`.
- The storefront can list products newest first, search them by name or SKU, and filter them by category, brand, tag and availability, and the Store API answers that list: `GET /seocart/store/v1/products`, a page at a time. Each product's availability on the list follows its stock as units are received, adjusted or taken by a paid order, as expired checkout holds give units back, and as the product is saved; `wp seocart catalog summarize-stock` summarises the products saved before, and `wp seocart doctor` says when any is left. The list also follows a checkout holding stock or giving it back, and units sent between locations or received, a moment after the checkout or the transfer. Checkout always checks the stock again.
- The storefront can order products by price, low to high or high to low, in any currency the store sells in, filter them by a price range, and order a search by how well each product matches its title, excerpt and SKUs: `orderby=price_asc`, `price_desc` or `relevance`, with `currency`, `min_price_minor` and `max_price_minor`, on `GET /seocart/store/v1/products`. A product's listed price and its searchable words follow every save, including an edit of its post made outside the plugin such as Quick Edit, and every new exchange-rate version. A store upgrading lists nothing in these orders until `wp seocart catalog project-prices` and `wp seocart catalog index-products` have run once; `wp seocart doctor` counts what they have yet to do.
- An order is held and fulfilled from the location that can ship it: split across locations or brought together by a requested transfer, as the store's multi-location setting says, and the shopper is told how many extra days a transfer adds.
- A cart now says which of its items can no longer be bought in the quantity wanted, and how many are left: every cart answer of the Store API lists them, judged against the stock when it is built. The items stay in the cart, and the order is still checked against stock when it is placed.
- The `seocart_stock_reserved` and `seocart_stock_reservation_released` actions reach their listeners through the event outbox, like the other stock actions: at least once, after the response or sometimes from a later background run, and never inside the request that took the hold or gave it back.
- A product can have option axes, such as size and grind, whose values combine into its variants, each with its own SKU, weight, price in each currency the store offers and stock at each location, all saved in one request.
- The product editor has a full-width Product data area under the content, with pricing per currency, inventory by location, shipping and the variant grid, all saved with the post in one request; the sidebar keeps a read-only product summary.
- Bank transfer, cheque and cash on delivery are built in, as offline payment methods every store has: an order paid that way is accepted at once and waits for the money; the merchant records the payment received with the day it arrived and its reference (`wp seocart payment capture <intent_uuid> --received_on=<date> --reference=<text>`), and refunds it as money returned outside a provider. Each method's name for shoppers, the instructions they are given and the days an order may wait before Site Health and `wp seocart doctor` remind the merchant are set with `wp seocart gateway configure`.
- A payment plugin's form, such as a card form, appears inside the checkout's payment section, and a bank's confirmation step completes there before the order is confirmed. A payment method whose plugin form is missing is shown unavailable rather than left out.
- An order placed by a logged-in shopper now belongs to that shopper's customer account, and a logged-in customer can list and read their own orders without the order's key.
- Each checkout field can be hidden, optional or required from one setting, and a store can set a minimum and a maximum order amount for each currency it sells in: the checkout tells the shopper where the cart stands, and an order outside the limits is not placed.
- A shopper can leave an order note at checkout, and extensions can add checkout fields of their own, such as a purchase order number or a delivery slot; the store chooses whether each is hidden, optional or required, and the order keeps every value with the words the shopper saw, for staff to read (`GET /seocart/v1/orders/{order_uuid}/field-values`, `wp seocart order field-values`).
- A store can now require shoppers to sign in before they place an order, with the "Accounts at checkout" setting (`accounts`: `optional`, the default, `required` or `guest_only`); and a signed-in customer can now read one of their own orders with its billing and shipping addresses, which nobody else can, an order's key included.
- A shopper who placed an order as a guest can now add it to their account, once signed in, from the browser that placed it, when the account's email address is the one the order was placed with; the order then belongs to their account, and the change is recorded among the order's events.
- Three storefront blocks for a product's page: Product price, Variant picker and Add to cart.
  The server renders them the same for every visitor, so a page cache can serve the page. Picking
  an option changes the price, the legend and the button; adding sends the selected variant and
  quantity through the Store API, one write at a time at the cart's version, sends an add the
  version refused once more, fetches a logged-in shopper's REST nonce when the first write needs
  one, and says in the form what came of it, including a quantity past the units for sale. The
  blocks are styled only through `--seocart-*` CSS variables over the theme's own, listed with
  their classes in `docs/styling.md`.
- A data layer for tag managers: the storefront blocks push `view_item` once for each product
  whose add-to-cart form is on the page, when the page is first shown, and `add_to_cart` for each
  add the store accepts, onto `window.dataLayer`, with the keys `docs/data-layer.md` publishes.
  SEOCart loads no tag manager and sends the data nowhere.
- Cart, checkout and order totals are shown with tax or without it, as the store's prices were
  entered, and always add up: with tax, each row includes its tax and the total says how much tax
  it includes; without tax, the tax is a row of its own. Each order keeps the way it was shown and
  is shown that way afterwards; an order placed before this is shown without tax.
- Order confirmation and new-order emails. When an order is placed and accepted, the customer
  gets an "Order received" email, in the language they shopped in, with the order's lines,
  totals, payment method and addresses, and the payment instructions of a bank transfer, cheque
  or cash on delivery; the store's staff get a "New order" email with what to pack, where it
  ships from and the customer's contact details. Both are sent in the background once the order
  is saved, never for an order that was not, and a send the mail server refuses is tried again
  after 1, 4, 16 and 60 minutes.
- Settings for the store's emails, in the `notifications` group of `wp seocart settings` and the
  settings route: the sender's name and address (WordPress's own sender until they are set), a
  reply-to address, up to ten staff recipients (the site's administration email until they are
  set) and a switch for each email.
- Emails are not sent from a copy of a store: while the store is in Safe Mode its emails wait, and
  an email not sent within 72 hours of its order is not sent at all.

### Changed

- An order now needs a name, an address line and a city on both addresses, and the checkout refuses text with control characters or invisible direction characters, such as a right-to-left override, while names written in any script still go through.

### Fixed

- A log line or a refund note that quotes an identifier is no longer mistaken for a card number. The card-number check treated any run of 13 to 19 digits that passes the card checksum as a card, and about one time-ordered identifier in 400 contains such a run across its dashed groups, so those lines lost part of their identifier and such a note was refused. A digit group inside an identifier no longer counts; a card number written beside one is still removed.
- SEOCart runs on MariaDB as well as MySQL. Three statements used forms only MySQL accepts (`CAST(… AS JSON)` when a placement keeps what a shopper must do next, `FOR SHARE` in two reads), and a derived-row alias was a word MariaDB reserves, so on MariaDB a placement that needed the shopper to act answered a database error and every refund failed. A unit test now refuses any statement that one of the two servers would not accept.
- On MariaDB, an upgrade no longer re-applies a change to every integer column of every existing plugin table.
- A rejected webhook delivery's log line writes the body's hash in groups of eight separated by colons, so the card-number check no longer removes part of it; an ignored or failed delivery's line writes a made-up event id's hash the same way.
- On MariaDB, a gateway settings save or a secrets-key rotation that another save beat now answers that the settings changed meanwhile, as on MySQL; a doctor repair or a data migration that meets a concurrent change runs again instead of failing; a first save of a product whose post another request bound meanwhile answers a write conflict; and a refused post write says the post changed meanwhile.
- The built-in stand-in gateway no longer reports a refund whose answer was lost as made. It keeps no record of its refunds, so it now says it cannot tell what became of one, and the refund waits for a person to settle its claim.
- A payment gateway's answer is recorded only against the payment SEOCart asked it about. An answer that named a different payment, or another gateway, could change that other payment's record: capture it, release it, refund it, or accept its order. Such an answer is now refused as the gateway's error and nothing is recorded, so the payment can be asked about again; a webhook delivery whose two references name two different payments is ignored.
- A payment gateway's answer is recorded only as the operation SEOCart asked it for. A void the gateway answered as a capture was recorded as a capture and the order shown as paid, even when the person who asked could only void, and a capture answered as a void failed with an internal error. An answer for another operation is now refused as the gateway's error and nothing is recorded, so the void or the capture can be asked again.
- A payment the provider captured or refunded while the shopper's action was pending, such as one captured in the provider's dashboard, no longer stops the store's reconciliation of the payments after it. It is kept for a person to settle, or applied when the payment's state allows it, for example when the provider was still processing the payment. A payment whose reconciliation fails for any other reason is reported and skipped, and the run goes on to the next.
- `wp seocart doctor` now reports a checkout hold whose stock record is missing, which no expiry or release could ever give back, and `--repair` recreates the record at zero and releases the hold.
- A payment the provider captured and reported by webhook while it was still processing now completes its order the way a captured payment does: its stock is allocated, its discounts are recorded and the cart is closed, instead of the stock staying on hold until the hold expired. A capture reported while the shopper was still asked to confirm the payment, or before the provider had answered at all, still puts the order on hold for a person to settle, now with its stock allocated.
- A second authorization the provider reports for a payment that was already authorized, captured or partly refunded now puts the order on hold for a person to settle, instead of every delivery of it being refused.
- A payment the provider captured for less than the order's total while it was still processing now puts the order on hold for a person to settle, instead of the order being accepted as paid in part with the rest never collectable; and a payment whose stock sold out while the shopper's confirmation was pending, its order already on hold for a person, now completes its authorization instead of every report the provider sent about it being refused.
- The Product data area's checks that hold a save (a variant without a price or a SKU, options that make too many variants) now hold in the code editor as well. A save from the template editor, from a synced pattern's editor or from the "site changes" panel is refused with a message while they hold, so a product can no longer be saved off sale from any of them without a word.
- A placement that another person or a visitor sends from a cart whose earlier placement by a signed-in person was declined is no longer refused `checkout.idempotency_key_reused` because the client reused that placement's idempotency key: a signed-in person's placement keys are now their own, so the request is placed as one with a new key is. A guest's placement key stays the cart's: its kept answer is still given to whoever presents the cart and the key, after signing in too.
