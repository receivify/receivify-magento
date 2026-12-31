# Changelog

All notable changes to Receivify for Magento 2. Versions follow [semver](https://semver.org).

## 1.4.6 (2026-12-31)

- **Security hardening:** a payment whose reference is a bare order number is ignored, because another shop on the same Receivify account could have made it. Orders paid through this plugin are not affected.

## 1.4.5 (2026-12-26)

- **Security: a paid invoice completes an order only when its price and currency cover the order's current total.** If the total went up after the invoice was made, the order is flagged for review instead.
- A webhook counts as paid only when the invoice in it is itself paid; a forwarded part payment never completes an order (bundled PHP library).

## 1.4.4 (2026-12-03)

- **Fix (important): the Place Order button stayed disabled** for the Receivify payment method, so customers could not complete a Receivify order. The button now enables when the method is selected, as Magento's own payment templates do. 1.0.0 to 1.4.3 are affected; please update.
- Cache-key names use SHA-256 instead of MD5 (one cache miss after upgrading, no other effect).
- Admin order info template uses `$escaper` instead of the deprecated `$block->escapeHtml()`; small template and line-ending clean-ups for the Magento coding standard.
- Bundled PHP library updated to Receivify PHP SDK 2.3.0 (adds payment-link and account calls; checkout and webhook code unchanged).
- Tested end to end on Magento 2.4.8-p3 / PHP 8.3 (setup:upgrade, di:compile, checkout, signed webhooks, duplicates, bad and stale signatures).

## 1.4.3

- Fee Guard (opt-in in your Receivify dashboard): a coin whose network fee is unusually high is left out of the coin picker for a while and comes back by itself.

## 1.4.2

- "Receivify payment" on the order: locked fiat total, crypto amount and network, every transaction ID with an explorer link, confirmations and status.

## 1.4.0

- After payment on the Receivify page: return to the store automatically after 0–30 seconds, or show a Back to store button only.
- Payout-address status: coins without a payout address are hidden at checkout.
- Event `receivify_payment_status` after each verified webhook.

## 1.0.0

- Previous GitHub release (hosted checkout, fiat-priced invoices, signed webhooks). See the git history for details.
