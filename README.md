# Receivify for Magento 2 / Adobe Commerce

[![CI](https://github.com/receivify/receivify-magento/actions/workflows/ci.yml/badge.svg)](https://github.com/receivify/receivify-magento/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/receivify/receivify-magento)](https://github.com/receivify/receivify-magento/releases/latest)
[![License: MIT](https://img.shields.io/badge/license-MIT-a3e635.svg)](LICENSE)

Accept Bitcoin, Ethereum, USDT, USDC and other crypto in your Magento 2 / Adobe Commerce store with [Receivify](https://receivify.io).
Customers pay on a hosted checkout, the payment is checked on the blockchain, and the money is forwarded
straight to **your own wallet**, minus a 1% fee. Non-custodial, no ID checks, signed webhooks mark orders paid.

This repository is the full, readable source of the official plugin, so you can audit exactly what runs in your store.

## Requirements

- Magento Open Source / Adobe Commerce 2.4.x
- PHP 7.4, 8.1, 8.2 or 8.3
- A Receivify account (free) with an API key and webhook secret

## Install

1. Download `receivify-magento.zip` from the [latest release](https://github.com/receivify/receivify-magento/releases/latest)
   (or from [receivify.io/plugins/receivify-magento.zip](https://receivify.io/plugins/receivify-magento.zip)).
2. Unzip `receivify-magento.zip` so the module lands at `app/code/Receivify/Payments`.
3. Run `bin/magento module:enable Receivify_Payments && bin/magento setup:upgrade && bin/magento cache:flush`.
4. Go to **Stores → Configuration → Sales → Payment Methods → Receivify**.

## Configure

In your Receivify dashboard create an **API key** (Dashboard → API keys) and copy your **webhook secret**
(Dashboard → Webhooks), then paste both into the plugin settings. The webhook URL (`https://your-store.com/receivify/webhook`) is sent with every invoice automatically, so there is nothing to paste.

## Test before going live

1. In the Receivify dashboard open **Webhooks → Send test** and check your store accepts the signed message.
2. Place one small real order at the coin's minimum (a stablecoin on a cheap network costs a few cents in fees),
   pay it from your own wallet, and watch the order move to paid when the webhook lands.

## Support

- Website: https://receivify.io
- Documentation: https://receivify.io/docs
- Terms of service: https://receivify.io/terms
- Integration guide: https://receivify.io/integrations/magento
- Help: https://receivify.io/support
- Issues with this plugin: [open an issue](https://github.com/receivify/receivify-magento/issues)

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Security

Please report vulnerabilities privately to **security@receivify.io** (see our
[disclosure policy](https://receivify.io/bug-bounty)). Do not open public issues for security problems.

## License

MIT. See [LICENSE](LICENSE).

---

## Detailed guide

Accept Bitcoin & crypto in Magento 2 via Receivify. Non-custodial: funds settle to
your own payout addresses; the store only ever sees a hosted checkout URL and a
signed webhook.

Targets **Magento Open Source 2.4.x** (PHP 7.4 / 8.1+).

## How it works

1. The customer picks **Bitcoin & crypto (Receivify)** at checkout, chooses a
   coin and network from the cards shown (each with the coin's logo and a small
   network badge, e.g. USDT with a Tron badge), and clicks Place Order. Magento
   creates the order in `pending_payment`.
2. The method renderer sends the browser to `/receivify/checkout/start?coin=<ticker>`.
   That controller checks the coin is one you enabled (it comes from the
   browser, so it is never trusted), then creates a **fiat-priced** invoice (`POST /api/v1/invoices` with
   `amount_fiat` + the order currency) with `reference` =
   `m2-<store token>-<increment id>`, then redirects to Receivify's hosted checkout.
3. Receivify POSTs a **signed** webhook to `https://yourstore/receivify/webhook`.
   The controller verifies the HMAC, de-duplicates on `(event, sequence)`, and
   only then invoices and moves the order.

The API key never reaches the browser: the invoice is created server-side, in
step 2, from a controller.

All HTTP and HMAC work is the shared [PHP SDK](../php-sdk/README.md), vendored at
`Lib/Receivify.php`. The module contains no HTTP client and no crypto of its own.

## Install

```bash
# app/code install
mkdir -p <magento-root>/app/code
cp -r Receivify <magento-root>/app/code/

cd <magento-root>
bin/magento module:enable Receivify_Payments
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy   # production mode only
bin/magento cache:flush
```

`setup:upgrade` creates the `receivify_webhook_event` table from
`etc/db_schema.xml`.

Then **Stores → Configuration → Sales → Payment Methods → Receivify**. Since
1.4.1 the settings are split into six numbered groups, each with a one-line
intro, and every field says what it does and its default:

1. **Connection** — *Turn on crypto payments*, *Receivify address* (default
   `https://receivify.io`), *API key* (`rcv_live_…`, stored encrypted),
   *Webhook secret* (`whsec_…`, stored encrypted), the *Check the connection*
   button, the read-only *Your Receivify account* summary, and last the
   *Old webhook secret* used only while rotating.
2. **Coins** — *How customers pick a coin* (customer chooses, default, or one
   fixed coin), *Accepted coins* (multiselect grouped by category; nothing
   ticked = BTC, LTC, ETH, USDT (Tron), USDT (Ethereum), USDC (Base), SOL; each
   needs a payout address in Receivify), *The one coin to charge in*,
   *Group coins under headings*. A search box appears by itself above 8 coins.
3. **Checkout** — *After the customer pays* (back automatically, default, or a
   "Back to store" button only), *Wait before going back (seconds)* (0–30,
   default 3), *Position in the payment list*.
4. **Appearance** — *Payment option name* (per store view), *Coin list style*
   (grid / list / dropdown), *Show logos next to coins*, *Show network badges*,
   *Highlight colour* (`#rrggbb`, refused on save with a plain message
   otherwise), *Custom CSS* (scoped to the picker with `.receivify-scope`,
   comments and `<` removed, over 10,000 characters is refused).
5. **Order handling** — status while waiting / once paid, what each payment
   event does (see the table below), and which countries can use the method.
6. **Advanced** — *Keep a troubleshooting log* (`var/log/receivify.log`;
   never keys, secrets, signatures or bodies).

Every field keeps its flat `payment/receivify_payments/<field>` path via
`config_path`, so regrouping moved no stored value and all option values are
unchanged.

**Check the connection** checks the SAVED configuration: calls
`GET /api/v1/settings` with your API key (account email, display currency,
fee), reads `GET /api/v1/assets` to list which accepted coins can settle now,
checks the webhook secret looks like `whsec_…`, and prints the webhook URL.
Admin only (ACL `Magento_Payment::payment`, form key).

**Your Receivify account** (default scope) reads `GET /api/v1/account` with the
saved key, cached 5 minutes (Refresh skips the cache): plan and fee with the
next fee tier, the masked account email, payout networks ready / missing and
held payments, a warning when webhook deliveries are failing, 30-day activity,
each feature as Unlocked / Locked with how to unlock it, and dashboard links.
Every value comes from the response and is escaped. On no key, an error, a 404
or invalid JSON it renders nothing.

### Upgrading from 1.1

1.1 had a single **Settlement coin**. On `setup:upgrade`, the data patch
`Setup/Patch/Data/MigrateSingleCoin` sets **Coins = One fixed coin** for every
scope that was already configured, keeping that coin as **Fixed coin** — your
checkout does not change until you switch to *Customer chooses*. **Accepted
coins** is pre-filled with your old coin plus the defaults.

### The coin list and logos

`etc/coins.php` (+ `coins.json`) and the logos in
`view/frontend/web/assets/{coins,chains}/` are **generated** from the Receivify
repository's real ticker list by `scripts/build-plugin-assets.mjs` — do not edit
them by hand. The logos are bundled in the module and served by Magento's own
static files, so the checkout never loads an image from Receivify (no
third-party request, works offline). Restyle the picker with the
`--receivify-*` CSS variables documented in
`view/frontend/web/assets/receivify-coins.css`, e.g. in your theme:

```css
.receivify-coins { --receivify-accent: #1979c3; --receivify-radius: 4px; }
```

Finally, register `https://yourstore/receivify/webhook` in Receivify as a webhook
endpoint. The same URL is also sent as the per-invoice `callback_url`, so
payments work even before an account-level endpoint exists.

In your Receivify dashboard open **Webhooks → Send test** to confirm your store accepts the signed message, then place one small real order at the coin's minimum (a stablecoin on a cheap network costs a few cents in fees) and pay it from your own wallet.

## 1.4.3: Fee Guard

If you switch on **Fee Guard** in your Receivify dashboard (Settings, off by default), a coin whose network fee is unusually high is left out of the coin picker for a while and comes back by itself. The plugin reads it from the same assets answer it already uses for payout readiness (`fee_guard.hidden`): no extra request. If every coin would be hidden the full list stays, a fixed coin is never filtered, and a coin that was on the page when a customer opened it can still be paid. An older Receivify server, or an answer older than 15 minutes, changes nothing.

## 1.4.2: payment details on the order

Every order paid with Receivify carries a **Receivify payment** panel:

- **Order total (locked)** — the invoice's own fiat amount and currency, fixed
  when the invoice was created. Never a live conversion.
- **Crypto amount** — amount, symbol and network, e.g. *25.123 USDC on Base*,
  and what was received (with its value at that same locked rate).
- **Transactions** — every incoming payment (partial payments and top-ups add
  more), shortened for display with a **Copy** button and a link to the block
  explorer Receivify returns for that chain (`payments[].explorer_url`; only
  `http`/`https` links are ever printed). Confirmations per transaction.
- **Status**, **paid time**, and an honest **Underpaid: … short** /
  **Overpaid: … extra** line when the amount does not match.

The details are stored on the order from the signed webhook (which now carries
`asset`, `chain`, `decimals`, the locked fiat and `payments[]`), so the order
pages make no API call. Later webhooks refresh them (more confirmations, extra
payments). Repeated webhooks change nothing and add no note: each new
transaction gets exactly one order note, with its explorer link. A webhook from
an older Receivify without `payments` costs one read of the public status
endpoint instead.

Where it appears: the order's payment block — the admin order view
(*Payment & Shipping Method*), the customer's **My Account → My Orders → order
view**, order emails, and (as text rows with full transaction IDs) invoice and
order PDFs. It is the module's own payment info block
(`Block/Info.php`, template `view/base/templates/info/receivify.phtml`, set as
`infoBlockType` in `etc/di.xml`). Stored on the order payment's additional
information as `receivify_payment`. Strings are in `i18n/en_US.csv`. After
upgrading run `bin/magento setup:upgrade` and `bin/magento setup:di:compile`.

## 1.4.0: return delay and payout addresses

- **After payment on the Receivify page** (Stores → Configuration → Sales → Payment Methods → Receivify): *Return to my store
  automatically* after a delay of 0–30 seconds (default 3, what the hosted page
  always did), or *Show a Back to store button only*. Sent on invoice create as
  `return_redirect_seconds` (0 for the button), validated as a whole number and
  clamped to 0–30.
- **Payout addresses.** Receivify refuses to invoice a coin whose network has
  no active payout address (409 `payout_address_missing`). Coins without one are left out of the checkout picker (`Config::getOfferedCoins()`), and when no accepted coin is ready the method is hidden at checkout (`Model/Config/ActiveValueHandler`, the method's `active` value). "Test connection" still lists every configured coin. The
  readiness is read from the authenticated `GET /api/v1/assets`
  (`payout_ready`) through `ReceivifyPayoutGate` in the bundled SDK: cached for
  5 minutes; if Receivify is unreachable the last known state is kept for up to
  an hour, then no coin is offered (fail safe). An invoice still refused with
  `payout_address_missing` sends the customer back with "This coin isn't
  available right now, please choose another" and re-reads the state.
  Payout addresses can only be changed in the Receivify dashboard, never from
  the store: the API key lives on the store server and must not be able to
  redirect funds.
- **On-site payment page designs** are a WooCommerce (and plain-php) feature:
  this module always uses Receivify's hosted checkout, so it has no on-site
  page to design.

### Test
1. Set *Return delay* to 10, pay a small order: the hosted paid screen counts
   down 10 s and returns to the store. Choose *Back to store button only*: no
   countdown, just the button. Type 45: it is saved as 30 (or refused).
2. Remove the payout address of one accepted coin's network in the Receivify
   dashboard: within 5 minutes that coin disappears from the checkout picker.
   Remove them all: the payment method is hidden at checkout. Set them again:
   it comes back within 5 minutes.

## Order-status mapping

Configurable under **5. Order handling** (1.3.0). The defaults are the 1.2
behaviour:

| Receivify event | Default | Options |
|---|---|---|
| *(order placed)* | `pending_payment` (**New order status**) + history comment naming the invoice, amount and address | any "new" status |
| `invoice.confirming` | history comment, no state change (do **not** ship) | comment, or put on hold |
| `invoice.paid`, `invoice.swept`, `sweep.sent` | offline-capture invoice created, order → `processing`, customer notified | any status of the Processing state |
| `invoice.partial`, `invoice.partial_expired` | history comment naming received vs expected base units | comment, or put on hold |
| `invoice.expired` | `$order->cancel()` (stock returned) + comment | cancel, or comment only |
| `invoice.cancelled` | `$order->cancel()` + comment | cancel, or comment only |
| `invoice.failed` | order held + comment | hold, comment only, or cancel |
| `test`, `forward.*`, anything unknown | 200, nothing changed | — |

**Never downgraded:** an order that is already invoiced, shipped, processing,
complete or closed is never moved by a non-payment event; it only gets a
comment. A hold set by "payment detected" or "under-payment" is released
automatically (`unhold()`) when the payment is confirmed, before invoicing.

A payment that arrives for an already-cancelled or closed order does **not**
silently reopen it: it adds a comment saying a human is needed.

## Server-side hook (1.6.0)

Payment happens on Receivify's hosted page, so there is no on-site live status.
After each verified webhook updates the order, the module dispatches the
Magento event `receivify_payment_status` with `order`, `status` (`paid`,
`confirming`, `underpaid`, `underpaid_expired`, `expired`, `cancelled`,
`failed`), `event` (e.g. `invoice.paid`) and `data` (the invoice). Observe it
in your module's `etc/events.xml`:

```xml
<event name="receivify_payment_status">
    <observer name="my_receivify" instance="My\Module\Observer\PaymentStatus"/>
</event>
```

## Webhook security

- `X-Receivify-Signature: t=<unix>,v1=<hex>` where
  `v1 = HMAC-SHA256(secret, "<t>.<rawBody>")`.
- Verified against the **raw** request body (`$request->getContent()`) — never
  re-encoded JSON — in constant time, with a 300-second replay window.
- A failed verification answers **401** and writes nothing.
- Magento's CSRF form-key check is disabled for this one route via
  `CsrfAwareActionInterface`, as it must be for any machine callback. The HMAC is
  the authentication.
- **Rotation:** put the new secret in *Webhook secret* and the old one in
  *Previous webhook secret*. Receivify signs with the current secret, but the
  previous one stays acceptable until its grace window closes (24h by default),
  so a receiver must accept either. Clear the previous field afterwards.

## Idempotency

- **Outbound:** `reference` and `Idempotency-Key` are both
  `m2-<store token>-<increment_id>` (token in the flag table,
  `receivify_store_token`). Both de-duplicate server-side, so a retried
  checkout can never mint a second invoice.
  The store token is random, created once per install and never changed, so two
  shops on one Receivify account (or a reinstalled shop that restarts its order
  numbers) never collide. Webhooks carrying another shop's token are
  acknowledged and ignored; bare references from older invoices still work.
- **Inbound:** every delivery is claimed in `receivify_webhook_event` keyed on
  `"<event>:<sequence>"` before anything is written. A retry or a manual replay
  answers `200 duplicate` and changes nothing.
- If applying a claimed event throws, the controller releases the claim and
  answers `500`, so Receivify's retry (with backoff, for up to 24 hours) applies
  it again; applying is safe to repeat. A database error while claiming is also
  a `500`, never a false "duplicate".

## Files

```
Receivify/Payments/
  registration.php, composer.json
  etc/module.xml, config.xml, di.xml, db_schema.xml
  etc/adminhtml/system.xml
  etc/frontend/di.xml, routes.xml
  Controller/Checkout/Start.php        creates the invoice, redirects
  Controller/Webhook/Index.php         verifies + applies the callback
  Model/Config.php                     config access + SDK client factory
  Model/EventGuard.php                 (event, sequence) de-duplication
  Model/OrderUpdater.php               event -> order transition
  Model/StoreToken.php                 per-install token for unique invoice references
  Model/Ui/ConfigProvider.php          checkout config
  Model/Coins.php                      the coin catalogue (reads etc/coins.php)
  Model/Adminhtml/Source/Asset.php     coin options (Accepted coins / Fixed coin)
  Model/Adminhtml/Source/CoinMode.php  customer chooses | one fixed coin
  Model/Adminhtml/Source/PickerLayout.php, ReturnMode.php, HoldAction.php, CancelAction.php, FailedAction.php
  Model/Appearance.php                 accent colour + custom CSS cleaning and scoping
  Model/Config/Backend/AccentColor.php, CustomCss.php   validate / clean on save
  Model/DebugLogger.php                optional var/log/receivify.log (redacting)
  Block/Adminhtml/System/Config/TestConnection.php      the "Test connection" button
  Controller/Adminhtml/Connection/Test.php              its admin endpoint
  Block/Adminhtml/System/Config/AccountSummary.php      "Your Receivify account" summary
  Model/AccountSummary.php             GET /api/v1/account, cached 5 minutes, fails soft
  etc/adminhtml/routes.xml             admin route for it
  Setup/Patch/Data/MigrateSingleCoin.php  1.1 -> 1.2 settings migration
  etc/coins.php, coins.json            GENERATED coin list
  Lib/Receivify.php                    the shared PHP SDK (vendored)
  view/frontend/…                      layout, method renderer (coin picker), template
  view/frontend/web/assets/            GENERATED logos + picker CSS
```

The payment method itself is a `Magento\Payment\Model\Method\Adapter` virtual
type declared in `di.xml` — the supported route since 2.3 — with a config value
handler and no command pool. There is nothing to capture through Magento: the
money moves on-chain and the webhook reports it.

## Not verified

This module has **not** been installed or run against a live Magento instance.
Every PHP file passes the repo's syntax self-check (`node scripts/check-php-balance.mjs`, `php -l` when PHP is installed) and the structure follows 2.4 conventions, but the
following have not been exercised:

- `bin/magento setup:upgrade` / `setup:di:compile` completing cleanly (in
  particular, that the `di.xml` virtual types compile and the `db_schema.xml`
  validates against your Magento version),
- the payment method appearing on the checkout page and the Knockout renderer
  binding,
- the coin picker rendering (Knockout template, `ko foreach`), the 1.3.0
  grouping, search, layouts and the `<style>` text binding for custom CSS,
- the optgroups in the Accepted coins multiselect, the `config_path` fields
  inside the sub-groups, the Test connection button and its admin route, the
  debug log virtual types in `di.xml`, and the source model
  `Magento\Sales\Model\Config\Source\Order\Status\Processing`, the
  `Setup/Patch/Data/MigrateSingleCoin` data patch, and the static asset URLs
  (`Receivify_Payments::assets/...`) after `setup:static-content:deploy`,
- `restoreQuote()` behaviour on a failed invoice create,
- the offline-capture invoice + `processing` transition and the emails it sends,
- `$request->getContent()` returning the untouched raw body on your stack (there
  is a `php://input` fallback, but neither path has been observed live).

Test on a staging store first: send a test webhook from the dashboard, then take one small real payment before going live.
