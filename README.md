<p align="center">
  <a href="https://amwal.tech/?utm_source=github&utm_medium=logo" target="_blank">
    <img src="https://uploads-ssl.webflow.com/62294ce746440b7bc08b4fc5/624352eb48193d537d329386_1-2-p-500.png" alt="Amwal" width="180" height="60">
  </a>
</p>

# Amwal Payments for Magento 2 (V2)

[![Latest Stable Version](https://poser.pugx.org/amwal/payments/v/stable)](https://packagist.org/packages/amwal/payments)
[![Lint](https://github.com/amwal-tech/amwal-magento/actions/workflows/lint.yml/badge.svg?branch=master)](https://github.com/amwal-tech/amwal-magento/actions/workflows/lint.yml)
[![Coding standard](https://github.com/amwal-tech/amwal-magento/actions/workflows/coding-standard.yml/badge.svg?branch=master)](https://github.com/amwal-tech/amwal-magento/actions/workflows/coding-standard.yml)
[![Tests](https://github.com/amwal-tech/amwal-magento/actions/workflows/tests.yml/badge.svg?branch=master)](https://github.com/amwal-tech/amwal-magento/actions/workflows/tests.yml)
[![GitHub release](https://img.shields.io/github/v/release/amwal-tech/amwal-magento?sort=semver)](https://github.com/amwal-tech/amwal-magento/releases)
[![Last commit](https://img.shields.io/github/last-commit/amwal-tech/amwal-magento)](https://github.com/amwal-tech/amwal-magento/commits)
[![PHP](https://img.shields.io/badge/PHP-8.3%20%7C%208.4%20%7C%208.5-777bb4?logo=php&logoColor=white)](#requirements)
[![Magento](https://img.shields.io/badge/Magento-2.4.7%20%7C%202.4.8%20%7C%202.4.9-f26322?logo=magento&logoColor=white)](#requirements)
[![License](https://poser.pugx.org/amwal/payments/license)](https://packagist.org/packages/amwal/payments)
[![Total Downloads](https://poser.pugx.org/amwal/payments/downloads)](https://packagist.org/packages/amwal/payments)

Amwal is an emerging leader in authentication, identity orchestration and frictionless payment solutions.
This module accepts Amwal payments in Magento 2. Customers pay on the Amwal hosted page (a full redirect,
or a pop-up on the product and cart pages) and return to the store.

**An order is only created after the payment is confirmed.** Abandoned or failed payments leave no order
behind, and the payment is always re-checked with Amwal before an order is placed.

## Table of Contents
- [Requirements](#requirements)
- [Install](#install)
- [Configure](#configure)
- [How a payment flows](#how-a-payment-flows)
- [What is in the admin](#what-is-in-the-admin)
- [Upgrading from V1](#upgrading-from-v1)
- [Development](#development)
- [Support](#support)

## Requirements
- Magento 2.4.7 or newer (CI covers 2.4.7, 2.4.8 and 2.4.9)
- PHP 8.3, 8.4 or 8.5
- An Amwal merchant account (merchant ID, secret key, store ID)

## Install
```bash
composer require amwal/payments:^2.0
bin/magento module:enable Amwal_Payments
bin/magento setup:upgrade
bin/magento setup:di:compile            # production mode
bin/magento setup:static-content:deploy # production mode
bin/magento cache:flush
```
V1 and V2 are the same module name and are never installed together. V2 upgrades V1 in place.

**Manual install:** download the zip from the [releases page](https://github.com/amwal-tech/amwal-magento/releases),
unzip it to `app/code/Amwal/Payments`, then run the same `bin/magento` commands as above, without `composer require`.

## Configure
Stores > Configuration > Sales > Payment Methods > Amwal.

1. Enter the **Merchant ID**, **Secret key** and **Store ID** (new in V2), then save.
2. Click **Test connection**.
3. In the Amwal portal, register a webhook that points to `https://<your-store>/rest/V1/amwal/webhook` and
   select the events `order.success`, `order.updated` and `payment_link.expired`.
4. Paste the webhook **public key** from the portal and click **Validate webhook key**. It checks the
   registered URL, the selected events and that the key matches your sandbox or production merchant key.

| Setting | Where to get it |
|---|---|
| Merchant ID, Secret key, Store ID | Your merchant account at [merchant.sa.amwal.tech](https://merchant.sa.amwal.tech/) |
| Webhook public key | The webhook section of the Amwal portal |

Sandbox and production keys are separate. A production key only works once Amwal has activated the merchant.

## How a payment flows
1. The customer clicks pay. The server creates a payment link and saves it with the cart (quote) id.
2. The customer pays on the Amwal page and is sent back to the store.
3. The return page, the signed webhook, the reminder bar's payment check and the admin **Sync** button all
   use one idempotent finalizer. It re-queries Amwal, checks amount and currency, then places and invoices
   the order exactly once.
4. If something does not match (for example a different amount), the payment is put in **review** for the
   merchant and no order is created.

The webhook is verified locally with RSA-PSS before anything else happens. Unsigned or wrongly signed
requests get a 401.

## What is in the admin
- **Amwal tab on each order:** payment timeline, transaction details, resend webhook, sync.
- **Failed payments grid:** payments that were paid but have no order, with a mass action to retry them.
- **Insights dashboard:** funnel and the latest Amwal orders, including whether the webhook, the return
  page, a payment check or an admin sync confirmed each order.
- **Webhook log**, kept 90 days.
- Optional Sentry error monitoring (`composer require sentry/sdk`) and Google Analytics 4 events.

## Refunds
Refunds made in the Amwal portal are synced back by the webhook as an offline credit memo.

## Upgrading from V1
- Enter the new **Store ID**. Payment links cannot be created without it.
- Re-check the webhook key. Unsigned webhooks are rejected now.
- Removed routes: `get-quote`, `place-order`, `pay-order`, `clean-quote`, `button/*`, `order/*`,
  `settings`, `currency`, `health-check`, the React express button and the pending/cancelled-order crons.
- Not ported yet: mini-cart express button, Apple Pay and bank-installment variants.

## Development
Unit tests need a Magento codebase, because they use its classes (no database).

```bash
cd vendor/amwal/payments
../../bin/phpunit -c phpunit.xml.dist
../../bin/phpcs --standard=phpcs.xml.dist
```
Arabic translations are in `i18n/ar_SA.csv`.

### CI
Three workflows run on every push and pull request, each with its own badge above:
- **Lint** (PHP 8.3, 8.4, 8.5): `composer validate`, PHP syntax, XML and the translation file.
- **Coding standard** (PHP 8.3, 8.4, 8.5): PHPCS with the Magento standard.
- **Tests** (Magento 2.4.7, 2.4.8, 2.4.9 via Mage-OS): unit tests and `setup:di:compile`.
  PHPStan runs too, for information only.

## Support
Documentation: https://docs.amwal.tech/docs/magento-installation.
Questions or problems: [support@amwal.tech](mailto:support@amwal.tech). More about Amwal at [amwal.tech](https://amwal.tech).

## License
OSL-3.0
