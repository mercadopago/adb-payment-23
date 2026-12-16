# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.3.5] - 2026-12-16
### Changed
- The store category selector uses a static list of the 23 categories instead of the deprecated `/item_categories` endpoint. Saved category IDs are preserved.

### Fixed
- Checkout Pro: the expiration of the payment preference uses `PUT /checkout/preferences/{id}/expire`. The previous `PUT` on the preference answered HTTP 401 `not_allow_list` for preferences created through the module, so the cancellation cron logged a failure for every cancelled order and the preference stayed payable until its deadline.

## [1.3.4] - 2026-12-10
### Security
- The payment debug log (`var/log/payment.log`) no longer records the access token, card tokens or the buyer's personal data (email, document, name, phone, address, IP). If you ran with the payment debug on, delete the old `payment.log` files.
- `notification_id` of the notifications is validated before it is used in the call to Mercado Pago.

### Fixed
- Boleto checkout no longer fails with `Undefined index: financial_institution`, which left the payment pending at Mercado Pago without an order.
- A declined card now shows the mapped message instead of a schema error (`Invalid Document Element 'message'`) with Magento in developer mode.
- Approved payments fetched from Mercado Pago no longer fail on PHP installations without the gettext extension.
- The status reconciliation crons (Pix, Boleto/offline methods, PSE and Webpay) and the `mercadopago:order:fetch_status` command no longer stop on the first order.
- Notifications (webhooks): an invalid `notification_id` answers HTTP 400; a failure while processing a notification answers HTTP 500, so Mercado Pago sends it again; a resend that changes nothing no longer writes an order comment; an approved notification for a closed order answers 412.
- A notification or a status reconciliation is skipped only when every saved payment field is the same (payment method, last four digits, installments and expiration included); a change in any of them updates the order.
- Refunds made directly in Mercado Pago are idempotent when the credit memo fails and the notification is resent.
- The Checkout Pro expiration cron checks the payments of the preference on Mercado Pago before canceling an order, and keeps the order when in doubt.
- Two-card checkout keeps the installments chosen for each card when the totals are refreshed.
- The Mercado Pago account data (`/users/me`) is saved only when valid, the admin is warned when it cannot be read, and credentials are cleared only when Mercado Pago refuses them.

### Upgrade notes
- Run `bin/magento setup:upgrade`, `bin/magento setup:di:compile` and `bin/magento cache:flush`.
- The first runs of the status crons after the upgrade check every Pix, Boleto/offline, PSE and Webpay order still in `new`, including old ones, and update them to the status on Mercado Pago.

## [1.3.3] - 2026-12-02
### Security
- Security fixes

## [1.3.2] - 2024-12-05
### Fixed
- Fixed financial cost exhibition on order resume

## [1.3.1] - 2023-08-07
### Fixed
- Added sponsor_id in payment request
- Added and adjusted flags
- Fixed congratulation screen defaulting
- Fixed links to DevSite and Wiki
- Fixed policy prefetch-src in JS
- Fixed logo icon and translation
- Fixed the rounding of the value of the second card
- Fixed focus entered in value field, when entered incorrectly
- Added expiration_date_to field to expire preference
- Added pull_request_template.md

## [1.3.0] - 2023-06-13
### Fixed
- Fixed manual capture flow
- Fixed refund flow
- Fixed the refund process and update information in notifications
- Fixed validation of color save in Checkout Pro options in admin
- Fix installments flickr

## [1.2.1] - 2023-05-26
### Update version management

## [1.2.0] - 2023-05-25
### Stable version

## [1.1.0] - 2023-05-22
### Added
- Improve refund flow

## [1.0.0] - 2023-05-08
### First Release
