<p align="center"><a href="https://lunixi.com"><img src="https://raw.githubusercontent.com/Lunixi-Payment/lunixi-symfony/main/.github/assets/lunixi-logo.svg" alt="Lunixi" height="64"></a></p>

> Version 1.0.0 changes all money to canonical minor-unit strings. Read [the migration guide](MIGRATION-1.0.md).

# Lunixi Symfony Bundle

[![CI](https://github.com/Lunixi-Payment/lunixi-symfony/actions/workflows/ci.yml/badge.svg)](https://github.com/Lunixi-Payment/lunixi-symfony/actions/workflows/ci.yml) · [Türkçe](README.tr.md) · [Documentation](https://docs.lunixi.com/sdks/symfony) · [MIT](LICENSE)

Inject the existing Lunixi PHP SDK into Symfony, or enable its durable checkout workflow on the same Doctrine connection as your orders. The bundle registers services and a schema command; your application owns routes, authentication, order permissions and fulfillment. No public payment endpoint is silently installed.

Requires PHP 8.1+, a supported Symfony 6.4/7.4/8.1 release and PHP SDK ^2.0.1 (wallet customer sessions: ^2.3.0, not released yet). Commerce needs a transactional Doctrine DBAL connection: MySQL/InnoDB, PostgreSQL or SQLite. The application must use the same connection for its order changes. Native local verification used Symfony 8.1.10, DBAL 4.5.0, PHP 8.4, SQLite and MariaDB; see [verification](docs/VERIFICATION.md).

## Install

Install published version **2.0.0** from [Packagist](https://packagist.org/packages/lunixi/symfony-bundle); its [PHP SDK 2.0.1 dependency](https://packagist.org/packages/lunixi/php-sdk) is also published:

```sh
composer require "lunixi/symfony-bundle:^2.0"
```

Composer resolves the published PHP SDK dependency; normal installation needs no
VCS override or local SDK source. The corresponding [v2.0.0 source tag](https://github.com/Lunixi-Payment/lunixi-symfony/tree/v2.0.0) remains available for review.

Register the bundle in `config/bundles.php`:

```php
return [Lunixi\Symfony\LunixiBundle::class => ['all' => true]];
```

Configure `config/packages/lunixi.yaml`. Keep credentials in Symfony Secrets or your server secret manager, outside the web root; never commit them:

```yaml
lunixi:
  key_id: '%env(LUNIXI_KEY_ID)%'
  private_key: '%env(LUNIXI_PRIVATE_KEY_PEM)%'
  # The key determines TEST/LIVE. The default gateway is HTTPS.
  base_url: 'https://api-gateway.lunixi.com'
  cache_pool: 'cache.app'
  commerce_enabled: true
  connection_service: 'doctrine.dbal.default_connection'
  merchant_id: '%env(LUNIXI_MERCHANT_ID)%'
  webhook_secret: '%env(LUNIXI_WEBHOOK_SECRET)%'
  storage_key: '%env(base64:LUNIXI_STORAGE_KEY)%'
```

`LUNIXI_STORAGE_KEY` is a separate base64-encoded random 32-byte key for stored checkout tokens. Back it up and plan rotation; it is not a webhook secret. A private cache pool stores short-lived bearer tokens. `allowed_origins` defaults to the production origin; explicitly configure an operator-approved HTTPS origin if a different gateway is required. It is not a customer-supplied URL. A custom SDK `HttpClientInterface` service can be selected with `http_client_service`.

If DoctrineBundle is already installed, its connection service can be reused. Otherwise register your own shared DBAL connection. For example, a private SQLite application connection:

```yaml
services:
  app.payment_connection:
    class: Doctrine\DBAL\Connection
    factory: ['Doctrine\DBAL\DriverManager', 'getConnection']
    arguments:
      - { driver: pdo_sqlite, path: '%kernel.project_dir%/var/payments.sqlite' }
```

Set `connection_service: app.payment_connection` and use that same service for native order writes. Do not wrap checkout creation in another transaction: the attempt reservation must commit before the gateway request.

Run the explicit migration command during deployment:

```sh
php bin/console lunixi:ledger:install
```

It creates the attempt and event tables without deleting existing financial history. Never run schema DDL from a webhook. Uninstalling the bundle must not delete the application's ledger or pending payments.

## Services and checkout

| Service | Purpose |
| --- | --- |
| `Lunixi\Sdk\LunixiClient` / `lunixi.client` | Complete PHP SDK service clients, including payments, fraud and other documented products |
| `CheckoutService` | Durable checkout attempts, authenticated reconciliation, capture/refund/void and operation status |
| `MerchantContext` | Configured merchant identity and raw Symfony Request webhook verification |
| `DoctrineLedgerStore` / `LedgerStore` | Transaction-aware per-order lock, encrypted-token record and atomic event claim |
| `CacheTokenStore` | Private PSR-6 token persistence between requests |

Inject `CheckoutService` and `MerchantContext` in an authorized application service. Read and lock your own server-side order; do not accept its amount, currency or ownership from browser input:

Every payment carries the order details: the buyer, the billing address and at least one basket item (a `PHYSICAL` item also needs the shipping address), with item prices adding up to the amount. `start()` refuses an incomplete order with `ConfigurationException` before reserving the attempt; `buyer.ip` may be left out because the Lunixi form takes it from the buyer's browser.

```php
use Lunixi\Sdk\Commerce\{CheckoutService, Money, OrderSnapshot};
use Lunixi\Sdk\Payment\{Address, BasketItem, Buyer};
use Lunixi\Symfony\MerchantContext;

$order = (new OrderSnapshot($merchant->merchantId(), 'order-1001', Money::minor('100.50', 2), 'TRY'))
    ->withBuyer(new Buyer([
        'name' => 'Ada', 'surname' => 'Yilmaz', 'identityNumber' => '11111111111', 'email' => 'ada@example.com',
        'gsmNumber' => '+905350000000', 'city' => 'Istanbul', 'country' => 'Turkey', 'zipCode' => '34000',
    ]))
    ->withBillingAddress(new Address([
        'contactName' => 'Ada Yilmaz', 'address' => 'Example Street 1', 'city' => 'Istanbul', 'country' => 'Turkey', 'zipCode' => '34000',
    ]))
    ->withBasketItems([new BasketItem([
        'id' => 'SKU-1', 'name' => 'Gift card', 'category1' => 'Digital', 'itemType' => BasketItem::TYPE_VIRTUAL, 'price' => '10050',
    ])]);
$session = $checkout->start('order-1001', $order, 'https://shop.example/payment/return');
// Render browserConfig() with the official checkout bundle on the owned merchant page.
```

Embedded checkout is the default: the Lunixi form opens on your own website. Load the fixed `https://cdn.lunixi.com/lunixi-checkout.min.js`, provide `#lunixi-checkout-form`, pass the script-safe JSON from `$session->browserConfig()` to `Lunixi.checkout.create`, then call `checkout.mount('#lunixi-checkout-form')`. Preserve your application's CSP nonce and send `Cache-Control: private, no-store`. Do not render gateway HTML or collect PAN/CVV. For an optional hosted flow, pass `true` as the fourth argument before creating the attempt and redirect to `$session->hostedUrl()`: this is the exact validated backend `paymentPageUrl`, encrypted with the attempt. Never construct it from the embedded token, which may have another origin binding. Missing legacy URLs require reconciliation; never rotate a key to get around them.

Payment methods, installments and eligible split flows come from the merchant's Lunixi form configuration. They are not duplicated as Symfony switches. The fifth `start` argument enables preauthorization; `AUTHORIZED` holds an order and never fulfills it. `Money::exponent` and exact decimal conversion reject unsupported/native precision mismatches. Split functionality also requires gateway rollout and merchant eligibility.

## Webhooks and fulfillment

Create one dedicated POST route that reads the raw Symfony Request before JSON middleware. Exempt only that signed provider route from browser CSRF; customer checkout/admin routes still require native authentication, authorization and CSRF.

```php
$event = $merchant->verifyWebhook($request, $checkout);
// Signed data.orderId may locate a candidate owned order; it is not payment proof.
$decision = $checkout->reconcile($orderKey, $applyNativeOrder, $event);
```

The shared SDK verifies freshness and v2 HMAC, matches the persisted payment against authenticated GET, checks merchant/order/currency/amount/settlement counters and requires a complete split-parent aggregate. A browser return never marks paid. A lost create response can bind only its exact opaque reservation after authenticated recovery. The application callback runs inside the DBAL transaction; lock and compare the current native order against its original snapshot, retain fraud/manual holds, and make invoice/stock transitions idempotent by payment ID. Queue notifications in a transactional outbox; send them after commit. Return 2xx only after commit. Database, signature and uncertain-provider failures must not be acknowledged as paid.

A Para Transferi (`BANK_TRANSFER`, havale / EFT / FAST) payment stays `PROCESSING` until the buyer's transfer reaches your bank account, up to the end of its deadline (1–3 business days after the payment opened, your setting); keep the order waiting that long instead of cancelling it after a short timeout. The result is `payment.captured`, or `payment.failed` when the deadline passes without the money. `payment.bank_transfer.*` events (`Lunixi\Sdk\Payment\BankTransferEvents`) report partial, short, excess or late transfers and do not change the payment status; an accepted late transfer opens a new captured payment for the same order (`acceptedPaymentId`). The PHP SDK's `PaymentClient` (`listBankTransferExceptions()`, `acceptBankTransferException()`, `markBankTransferExceptionRefunded()`) handles the exceptions.

Repeated events skip application; changed content under the same event ID is rejected. Failed native writes roll the receipt back, so redelivery can succeed. Schedule authenticated reconciliation for pending/review attempts. Avoid logging credentials, tokens, headers, raw webhooks or buyer data.

## Capture, refund and void

Protect native admin actions with permission and CSRF checks, and persist a stable native operation ID before calling:

```php
$checkout->mutate($orderKey, 'refund:1001:1', 'refund', '5000', $applyNativeOrder);
$status = $checkout->operationStatus($orderKey, 'refund:1001:1');
```

Only `state === 'confirmed'` is a completed operation. An asynchronous 2xx can remain `pending`; a timeout is `uncertain`. Retry the same ID/body; fresh operation IDs are blocked while an operation is unresolved. Use `capture` with a minor-unit amount or `void` with `null`. Partial capture stays on hold; refunds are limited to captured funds. Native credit notes, tax adjustments, restocking and notifications remain your domain policy. See the SDK's [commerce contract](https://github.com/Lunixi-Payment/lunixi-php/blob/main/COMMERCE.md).

## Wallet customer sessions

> Needs PHP SDK ^2.3.0 (not released yet); the gateway routes are not live yet.

Open a merchant-vouched wallet session for a signed-in customer and call that customer's own wallet routes from your server. The key needs `wallet:customer-session:create` and `wallet:enduser:read`. Install `symfony/lock`, enable a lock store and the session services; no routes or controllers are added:

```yaml
framework:
  lock: '%env(LOCK_DSN)%'   # shared by every server: redis://…, pdo, or flock on one host
lunixi:
  wallet_customer_session:
    enabled: true
    client_label: 'Example Store'                          # shown in the code message, 2-64 characters
    encryption_key: '%env(base64:LUNIXI_WALLET_SESSION_KEY)%'  # separate random 32-byte key
    client_instance_id: '%env(default::LUNIXI_WALLET_CLIENT_INSTANCE_ID)%'
    # client_instance_id_file: '%kernel.project_dir%/var/lunixi/wallet-client-instance-id'
    # refresh_skew: 30          # seconds, 30-600
    # cache_pool: 'cache.app'   # a private pool shared by every server
    # lock_factory: 'lock.factory'
```

```php
use Lunixi\Symfony\WalletCustomers;

$target = $customers->target($programId, $externalCustomerId);
$start = $lunixi->wallet()->customerSessions->start($target + ['clientLabel' => $customers->clientLabel(), 'locale' => 'tr'], $idempotencyKey);
$issued = $lunixi->wallet()->customerSessions->complete($target + ['challengeId' => $start['challengeId'], 'code' => $code]);
$customers->saveSession($customerKey, $issued);
$balances = $customers->portal($customerKey)->balances();
```

`$customerKey` is your own stable id of the signed-in customer, never request input. Tokens are sealed with `encryption_key` in `cache_pool` under a hash of the customer key until the refresh token expires; clearing the pool or changing the key signs customers out. A refresh runs under the customer's lock, so a single-use refresh token is never sent twice. `client_instance_id` identifies this installation: when empty, a random id is created once in `client_instance_id_file` (never derived from the domain). Several servers must share one id: set it explicitly. `forgetSession()` is your sign-out; `customerSessions->revoke($target)` revokes this installation's access.

## Development and checks

```sh
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse --no-progress
composer audit --locked
```

Database integration tests require an explicitly disposable `lunixi_` database and `LUNIXI_TEST_DB_FILE`; see [verification](docs/VERIFICATION.md). They create/drop only randomized test-prefix tables. No real merchant request or funds movement is performed. The native kernel and real DB tests exercise autowiring, private cache persistence, encrypted token storage, webhook tampering, DBAL nesting, rollback, order-key isolation and two-process exactly-once application.

Financial outcomes that remain uncertain are held for review. `FAILED` alone does not authorize a new attempt: the public payment read does not expose definitive provider outcome certainty. Unresolved financial retries stop after 23 hours; authenticated GET reconciliation remains available. A timeout, token expiry or browser callback never generates a fresh financial key.
