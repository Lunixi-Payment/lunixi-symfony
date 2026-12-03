# Changelog

## 2.1.0 — 2026-12-03

- Wallet customer sessions (requires PHP SDK ^2.3.0, not released yet; the gateway routes are not live yet). New `wallet_customer_session` configuration (disabled by default): `client_instance_id`, `client_instance_id_file`, `client_label`, `refresh_skew` (30-600 s), `cache_pool`, `lock_factory`, `encryption_key`. When enabled: `WalletCustomerTokenStore` (the SDK's `CustomerTokenStoreInterface`; PSR-6 pool, sealed with a separate 32-byte key, keyed by a hash of the customer key, kept until the refresh token expires), `WalletCustomerSessionLock` (`CustomerSessionLockInterface` on `symfony/lock`), `WalletClientInstanceId` (configured, or a random id created once in a file; never derived from the domain) and `WalletCustomers` (`target()`, `clientLabel()`, `saveSession()`, `hasSession()`, `forgetSession()`, `portal()`). `symfony/lock` is suggested. No routes or controllers are added.

## 2.0.0 — 2026-11-21

- **Breaking:** requires PHP SDK ^2.0.1. Payment requests require the order details (buyer, billing address, at least one basket item; shipping address for a `PHYSICAL` item): `CheckoutService::start()` refuses an `OrderSnapshot` without them (`withBuyer()`, `withBillingAddress()`, `withShippingAddress()`, `withBasketItems()`) before reserving the attempt. The README examples pass them. See the PHP SDK 2.0.0 changelog.
- Docs: Para Transferi (`BANK_TRANSFER`) waits until the transfer deadline; `payment.bank_transfer.*` events do not change the payment status; exceptions are handled with the PHP SDK's `PaymentClient`. No code change.

## 1.0.0 — 2026-11-01

- Breaking: monetary minor units are canonical integer strings in requests, responses and platform settlement records. Numeric money is rejected; counts, rates and quantities retain their existing types.
- Convert persisted decimal text with the currency exponent; retain exact values above the JavaScript safe-integer limit up to signed64 for fiat. Capture/refund omission retains its existing meaning; explicit zero is invalid.
- Align with PHP SDK 1.0.0 and preserve raw webhook signatures, merchant identity checks, operation keys and order-state ownership. See [MIGRATION-1.0.md](MIGRATION-1.0.md) before upgrading.

## 0.1.2 — 2026-10-31

- Require PHP SDK0.29.5: embedded checkout is the default; optional redirects use the backend paymentPageUrl with encrypted durable persistence and no token-to-URL reconstruction.

## 0.1.1 — 2026-10-31

- Validate the configuration array root across Symfony 6.4/7.4/8.1 and detect SQLite through standard DBAL drivers across DBAL 3/4. Preserve original exceptions when a native callback already rolled back.

## 0.1.0

- Symfony service configuration and autowiring for the complete Lunixi PHP SDK.
- Private PSR-6 bearer-token cache and operator-approved HTTPS origins.
- Shared commerce orchestration, protected merchant webhook context and explicit ledger installation command.
- Same-connection Doctrine DBAL ledger for MySQL/InnoDB, PostgreSQL and SQLite, with atomic native writes, collision-safe inbox and per-order locks.
- Native Symfony kernel, SQLite and real MariaDB concurrency/rollback tests; English and Turkish setup guides.
