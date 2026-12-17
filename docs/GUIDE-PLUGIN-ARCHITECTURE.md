# [GUIDE] Plugin architecture

The [schema guide](GUIDE-DB-SCHEMA-UPGRADE.md) owns database lifecycle and storage; the [QA guide](GUIDE-QA.md) owns verification commands. See [extension contracts](GUIDE-EXTENSION-CONTRACTS.md) for the hook table and [dependencies](GUIDE-DEPENDENCIES.md) for Composer.

## Directory layout

```
paycrypto-me-for-woocommerce/
├── AGENTS.md                     ← repository agent entrypoint
├── README.md
├── docs/                         ← maintained guides
├── src/trunk/                    ← plugin root (everything that ships)
│   ├── paycrypto-me-for-woocommerce.php   ← entrypoint / plugin header
│   ├── includes/                 ← all PHP logic
│   │   ├── abstract-class-wc-gateway-paycrypto-me.php
│   │   ├── class-wc-gateway-paycrypto-me.php         (On-Chain gateway)
│   │   ├── class-wc-gateway-paycrypto-me-lightning.php (Lightning gateway)
│   │   ├── class-paycrypto-me.php, class-available-payment-gateways-filter.php
│   │   ├── blocks/               ← WooCommerce Gutenberg block classes + JS sources
│   │   │   ├── js/paycrypto_me-blocks.js              ← JS SOURCE (edit here)
│   │   │   └── js/paycrypto_me_lightning-blocks.js    ← JS SOURCE (edit here)
│   │   ├── contracts/            ← public capability registry
│   │   ├── http/                 ← HTTP client contract and transport
│   │   ├── invoices/             ← Lightning projection result
│   │   ├── processors/           ← payment processor classes
│   │   ├── services/             ← addresses, QR, DB statements, display data, invoices, installer
│   │   ├── strategies/           ← ProcessorStrategiesFactory (composition roots)
│   │   ├── validators/           ← LightningConfigValidator
│   │   └── utils/                ← AssetManager, OrderGatewayMatcher, EnvironmentRequirements
│   ├── assets/                   ← static admin sources and compiled Blocks output
│   │   └── blocks/               ← webpack output from includes/blocks/js/
│   ├── templates/                ← WooCommerce PHP templates (checkout, order-details)
│   ├── exceptions/               ← PayCryptoMeException, PayCryptoMePaymentException,
│   │                               InvalidTerminalChildException
│   ├── tests/                    ← PHPUnit unit tests with WP shims and real-MySQL integration tests
│   ├── uninstall.php             ← deletes settings options (incl. secrets); keeps payment records by default; optional payment/log cleanup
│   ├── package.json              ← npm scripts for JS build
│   ├── webpack.config.js
│   └── composer.json
├── src/assets/                   ← WordPress.org directory artwork
├── scripts/                      ← shell scripts (build-translations, release, smoke-minimal-host, etc.)
└── docker-compose.yml            ← dev stack (`wordpress`+`wp_db`+`cron`) + ephemeral `release` build service (profile `release`)
```

**Never edit** `src/trunk/assets/blocks/` directly (webpack output). Edit `src/trunk/includes/blocks/js/` and run `npm run build` from `src/trunk`.

## Architecture

### PHP class hierarchy

```
WC_Payment_Gateway  (WooCommerce core)
  └── Abstract_WC_Gateway_PayCryptoMe
        ├── WC_Gateway_PayCryptoMe          (id = paycrypto_me)
        └── WC_Gateway_PayCryptoMe_Lightning (id = paycrypto_me_lightning)
```

Namespace: `PayCryptoMe\WooCommerce`. Autoloaded via Composer classmap from `includes/` and `exceptions/`.

### Payment flow (On-Chain)

1. `WC_Gateway_PayCryptoMe::process_payment($order_id)` → `PaymentProcessor::process_payment()`.
2. `PaymentProcessor` validates the order and gateway via `PaymentOrderValidator`, fires hooks, and calls `ProcessorStrategiesFactory::create($gateway)`.
3. The factory maps `paycrypto_me` → `BitcoinProcessorStrategiesFactory`, the **composition root**: it builds `new BitcoinPaymentProcessor($gateway, new BitcoinAddressService(), new PayCryptoMeDBStatementsService())`. Constructor parameters are nullable with internal `new Service()` fallbacks, so `new BitcoinPaymentProcessor($gateway)` still works.
4. `BitcoinPaymentProcessor::process()` runs `resolve_bitcoin_network()` → `resolve_derived_address()` → `build_payment_uri()`:
   - **Static address:** `network_identifier` uses the address directly.
   - **HD key:** an account-level xPub/ypub/zpub/tpub/upub/vpub at BIP32 depth 3 uses `BitcoinAddressService::generate_address_from_xPub()` with an auto-incremented non-hardened derivation index. The gateway derives the relative `0/index` path and rejects indexes above `2147483647`.
   - **First wallet use:** concurrent checkouts share the unique (xPub, network) wallet ID; each order then reserves its own index. A failed wallet write stops checkout before reservation.
   - **Invalid children:** only WooCommerce managed allocation skips a confirmed invalid terminal child at `0/<index>`, reserving fresh per retry. `MAX_TERMINAL_DERIVATION_ATTEMPTS = 5` keeps one checkout below the BIP-44 gap limit of 20. An invalid intermediate child at `0` fails immediately, as does exhaustion at the final non-hardened index (`2_147_483_647`). Exact-path derivation fails at the requested component; Primitives has its own contract. See [managed xpub allocation](GUIDE-DB-SCHEMA-UPGRADE.md#managed-xpub-allocation).
   - **Persistence:** records via `PayCryptoMeDBStatementsService`.
   - **Reuse:** an order with an existing row (checkout retry, `order-pay`) reuses the stored address as-is without re-validating it against the selected network. Switching mainnet↔testnet keeps the address the customer already saw. If a concurrent insert loses the race (`insert_address()`/`insert_static_address()` returns false because another request recorded the order), checkout re-reads and returns that row instead of failing. See `PayCryptoMeDBStatementsService::insert_address()` and `BitcoinPaymentProcessor::resolve_static_address()`/`resolve_derived_address()`.
5. `PaymentProcessor` saves `_paycrypto_me_*` order meta. An already-pending order needs no status write. A retry moves back to pending through WooCommerce CRUD only while the authoritative order row still holds its starting status.

### Payment flow (Lightning)

1. `WC_Gateway_PayCryptoMe_Lightning::process_payment($order_id)` → `PaymentProcessor::process_payment()` → `ProcessorStrategiesFactory::create($gateway)`.
2. The factory maps `paycrypto_me_lightning` → `LightningProcessorStrategiesFactory` (composition root), routing by the `node_type` setting (`btcpay` or `lnd_rest`) to `new BtcpayLightningProcessor($gateway, new BtcpayInvoiceService($http, $gateway), $db)` or the lnd equivalent. Both extend `AbstractLightningProcessor` and use the same nullable-with-fallback constructors.
3. `AbstractLightningProcessor::process()` is a `final` template method:
   - **Invoice reuse:** `$this->db->get_by_order_id()` returns a still-valid (unexpired) invoice and reuses it as-is without creating a new node invoice; this mirrors on-chain `resolve_derived_address()` for checkout retries and `order-pay`.
   - **Creation:** builds invoice args (order_id, memo, expiry + `base_invoice_args($order)`), applies `paycryptome_lightning_btcpay_invoice_args` / `paycryptome_lightning_lnd_invoice_args`, and calls `$this->service->create_invoice($args)` (`BtcpayInvoiceService` or `LndRestInvoiceService`, both extending `AbstractLightningInvoiceService` and implementing `LightningInvoiceServiceContract`).
   - **Async payment request:** if `payment_request` is empty (BTCPay may generate BOLT11 asynchronously), `resolve_payment_request()` retries a fixed 2 times with 750ms delay before raising `PayCryptoMePaymentException`.
   - **Persistence:** `PayCryptoMeLightningDBStatementsService::insert_invoice()` for a new order or compare-and-swap `replace_invoice()` for an expired invoice. If either loses a double-submit race, the processor re-reads and returns the winner's stored invoice so order meta and webhook lookup stay aligned; a genuine persistence failure with no stored row raises `PayCryptoMePaymentException`.
4. `PaymentProcessor` saves order meta and applies the same conditional retry transition as On-Chain.

### Reporting failures honestly

These rules exist because a valid mainnet `zpub` was once rejected with *"not valid for the selected network"* on a host without `gmp` — a host defect reported as the store owner's mistake.

1. **`\Error` is never invalid input.** `BitcoinAddressService::validate_extended_pubkey()` / `validate_bitcoin_address()` catch **`\Exception`** only: genuine invalid key/address failures (`Base58ChecksumFailure`, `ParserOutOfRange`, `InvalidArgumentException`) are exceptions. A missing extension surfaces as `\Error` and propagates; `WC_Gateway_PayCryptoMe::validate_xpub_address()`/`validate_network_identifier()` convert it into `PayCryptoMeException`, and `process_admin_options()` reports an internal error that is explicitly *not* the key's fault. Never widen those catches to `\Throwable`.
2. **Check the environment before validation, only where it matters.** `process_admin_options()` skips validation and saves when the submitted identifier needs GMP math and the extension is absent; blocking the form would also lock the admin out of the title, enable checkbox, and other settings. The dependency is narrower than the gateway: `BitcoinAddressService::requires_gmp_math()` returns false for bech32 because `bitwasp/bech32` is pure PHP while xPubs and base58 addresses reach `Base58::decode()`/`gmp_init()`. **A host without GMP still accepts On-Chain payments to a fixed bc1/tb1 address**; only xPub derivation is unavailable.
   - `validate_bitcoin_address()` routes bech32 to `validate_segwit_address()` because `AddressCreator::fromString()` tries base58 first and its `catch (\Exception)` cannot stop the `\Error` raised there.
   - `WC_Gateway_PayCryptoMe::admin_options()` renders a warning on the settings screen pointing at that route.
3. **One source for unavailability.** Each gateway implements `unavailability_reasons(): array{environment: string[], configuration: string[]}`; `Abstract_WC_Gateway_PayCryptoMe::is_available()` derives from it and `render_unavailability_notice()` renders it, so the applied reason and displayed reason cannot drift. Concrete gateways must not re-implement `is_available()`.
   - The notice renders **only on that gateway's own settings section** (`on_own_settings_screen()`: screen `woocommerce_page_wc-settings` plus `$_GET['section']` matching `$this->id` **exactly**; a prefix match would put the On-Chain notice on the Lightning screen because `paycrypto_me` is a prefix of `paycrypto_me_lightning`). It previously rendered on every WooCommerce screen, posting each gateway's notice on the other's settings page, Orders, and Plugins.
   - A gateway that prints its environment reasons inline from `admin_options()` returns true from `renders_environment_notice_inline()` (On-Chain does, via `render_missing_extension_notice()`) so the same host defect is not stated twice.
   - The `admin_notices` hook lives in `WC_PayCryptoMe::render_gateway_unavailability_notices()` — one registration that loops loaded gateways — **never in the gateway constructor**. WooCommerce rebuilds every gateway after a settings save (`WC_Settings_Payment_Gateways::save()` → `WC_Payment_Gateways::init()`), and WordPress cannot dedupe two callbacks bound to two distinct objects; a per-instance hook printed the warning twice on the saved screen, the first from the pre-save instance with stale `$this->settings`. The `enabled` check happens at render time, not hook time, for the same reason.

The plugin load path follows the same rule. Bundled `vendor/` is resolved for the PHP floor in `Requires PHP:`, so Composer's generated `platform_check.php` throws from `vendor/autoload.php` below that floor — a site-wide fatal that never names the plugin.

The entrypoint checks `PHP_VERSION_ID` **before** that require and returns an admin notice instead, like the neighbouring guard for missing `vendor/`. WordPress blocks activation and updates below the header floor; this catches a site downgraded afterwards. The floor is written in four places — plugin header, `readme.txt`, `config.platform.php`, and this guard — and `PhpFloorConsistencyTest` fails if any drifts; they matter only together.

Silent degradation follows the same principle: `QrCodeService` accepts optional `?callable $logger` (forwarded by `PaymentDisplayDataBuilder::build()` from the gateway) so a QR that cannot be drawn is reported instead of showing a blank order page; `HttpClientContract::ERROR_KEY` carries the transport reason so a DNS/TLS failure isn't shown as "HTTP 0"; and `LightningConfigValidator` raises an error when `esc_url_raw()` empties a URL instead of silently saving nothing.

Silencing **accepted third-party** noise is scoped tightly. `BitcoinAddressService::suppress_vendor_deprecations()` masks **only** `E_DEPRECATED`, and only around `bitwasp` calls, because those libraries emit `Use of "parent" in callables` (and tentative return-type) notices mid-request that printed during the On-Chain settings save and broke its post-save redirect ("headers already sent"). It restores `error_reporting()` in a `finally` and **never catches** — a missing-extension `\Error` still propagates under rule 1, and the eventual PHP 9 fatal (a thrown `Error`, not a diagnostic) is not hidden.

Never widen it to silence our own deprecations. See `docs/archive/DONE-CRYPTO-DEPRECATION-CONTINGENCY.md` (local archive; recovery in the QA guide).

### Order-details rendering

`Abstract_WC_Gateway_PayCryptoMe` owns `render_admin_order_details_section()`/`render_checkout_order_details_section()`. Each gateway implements abstract `build_order_display_args(\WC_Order $order): ?array` for the differing parts: guard-meta check, network label, crypto amount/currency, and confirmations required. Shared `PaymentDisplayDataBuilder` (constructor-injected with `QrCodeService`) turns those args into the final display array (QR code, formatted expiry, `crypto_label`) consumed by `templates/order-details/paycrypto-me-order-details.php`.

The template renders both on the customer's order page (no surrounding form) and inside WooCommerce's admin order `<form>`. Every `<button>` must carry explicit `type="button"` — the HTML default is `submit`, so the copy-address button used to save the order and answer "Order updated." on every click. `OrderDetailsTemplateMarkupTest` pins this because `wc_get_template()` is stubbed in the unit suite and nothing else sees the markup.

Order presentation is recomputed on read. `get_order_display_data()` returns null for checkout drafts, other methods, and missing identifiers. Its additional keys are `order_status` (WooCommerce slug), `payment_state` (localized by the template), `payment_action` (`pay`, `retry`, `none`), and `refunded_amount` (decimal string in order currency). Consumers must gate payment controls on `payment_action`; identifier and URI remain historical references. `is_expired` describes the request deadline even if the order was since paid. Filters that change eligibility must update the action and state together. Native retry URLs are generated only in the authorized customer view.

Stable `payment_state` values: `refunded`, `cancelled`, `paid`, `on_hold`, `failed`, `no_payment_due`, `expired`, `unavailable`, `awaiting_payment`, and `order_status`. The last delegates the human-readable label to WooCommerce. Partial refunds are an additional amount; a paid order stays paid after a partial refund.

The active theme override remains `woocommerce/order-details/paycrypto-me-order-details.php`. Closed orders and native retries use `woocommerce/order-details/paycrypto-me-order-summary.php`; its bundled layout exposes the historical reference only in admin. Neither rendering nor projection writes an order or invoice; WooCommerce manages stock and status transitions.

### Uninstall and data retention

Keep visibility and debugging with general settings. Reserve the Danger Area for actions with data-loss consequences. Both gateways share the per-site option `paycrypto_me_uninstall_cleanup`. WordPress deletion removes gateway settings and credentials. Saving consent requires `manage_options`, the nonce for the current gateway, and successful form validation. Each unchecked or absent choice preserves its corresponding records at uninstall. For merchant-facing retention rules and the wallet address reuse warning, maintain [the plugin readme](../src/trunk/readme.txt).

When changing storage, review `UninstallCleanup` alongside the writer. Match Base order meta keys exactly in classic and HPOS storage, including synchronized copies. Match the exact WooCommerce log source in both native handlers. Keep consent until cleanup succeeds so deletion can be retried. On multisite, a shared log directory requires consent from every site using it before removing its files.

### Key services

| Class | File | Responsibility |
|-------|------|----------------|
| `BitcoinAddressService` | `services/class-bitcoin-address-service.php` | Generate/validate Bitcoin addresses (p2pkh, p2sh-p2wpkh, p2wpkh) from account-level xpub/ypub/zpub/tpub/upub/vpub nodes at BIP32 depth 3 using `bitwasp/bitcoin`; fail closed on unsupported policies and non-hardened indexes outside `0..2147483647`; `requires_gmp_math()`/`validate_segwit_address()` keep bech32 usable without GMP. |
| `PayCryptoMeDBStatementsService` | `services/pay-crypto-me-db-statements-service.php` | CRUD for the 3 On-Chain tables; atomic index reservation via MySQL advisory lock; schema v3 marks confirmed terminal skips `invalid_terminal` and restricts refunds to `allocated` reservations. Before upgrade, checkout retains skips and refunds retryable failures using the composite key. `insert_static_address()` records fixed-address payments through `insert_address()` and `exists_for_order()`, using the `WALLET_ID_STATIC_ADDRESS` sentinel. |
| `PayCryptoMeLightningDBStatementsService` | `services/class-paycrypto-me-lightning-db-statements-service.php` | CRUD on `paycrypto_me_lightning_invoices`; `transition_status()` compare-and-swaps `order_id` + invoice identity + expected status and returns a typed outcome, so concurrent write-backs emit at most one transition and a delayed webhook cannot settle a replacement invoice; `update_status()` is a deprecated compatibility wrapper. |
| `PaymentStatusProjectionCapabilities` | `contracts/class-payment-status-projection-capabilities.php` | Versioned discovery API for add-ons: Lightning invoice CAS is v1; on-chain confirmation projection is explicitly absent (`0`). |
| `LightningStatusTransitionResult` | `invoices/class-lightning-status-transition-result.php` | Immutable result of a Lightning projection attempt: `applied`, `already_applied`, `conflict`, `not_found`, or `error`, with invoice/current-state diagnostics. |
| `AbstractLightningInvoiceService` | `services/abstract-class-lightning-invoice-service.php` | Base for the two Lightning invoice services: shared constructor (`HttpClientContract`, `WC_Payment_Gateway`) and `parse_response()`, parameterized by `error_log_label()`/`payment_failed_message()`. |
| `BtcpayInvoiceService` | `services/class-btcpay-invoice-service.php` | Creates/resolves/checks BTCPay Server invoices via REST. |
| `LndRestInvoiceService` | `services/class-lnd-rest-invoice-service.php` | Creates/checks lnd invoices via REST (macaroon auth, optional TLS cert via `request_with_cert()`). |
| `LightningConnectionTester` | `services/class-lightning-connection-tester.php` | Backs the admin "Test connection" AJAX buttons for BTCPay/lnd through `HttpClientContract`, never `wp_remote_get` directly. |
| `PaymentDisplayDataBuilder` | `services/class-payment-display-data-builder.php` | Turns `build_order_display_args()` output into the final order-details display array (QR, formatted expiry, `is_expired`, `crypto_label`). Expiry comes from `_paycrypto_me_payment_expires_ts` (absolute, written by the Lightning processor) when present; legacy `_paycrypto_me_payment_expires_at` hours meta is only a fallback because it is anchored to order creation and a reused invoice's remaining hours do not start there. |
| `LightningConfigValidator` | `validators/class-lightning-config-validator.php` | Pure/stateless validation for Lightning's 9 `validate_*_field()` settings and `is_lnd_rest_selected()`. The gateway keeps one-line public stubs delegating here for WooCommerce's `method_exists($this, 'validate_<key>_field')` dispatch. |
| `QrCodeService` | `services/class-qr-code-service.php` | Generate QR code as data URI (`endroid/qr-code`). |
| `AssetManager` | `utils/class-asset-manager.php` | Register WooCommerce Gutenberg block scripts/styles. |
| `EnvironmentRequirements` | `utils/class-environment-requirements.php` | Which PHP extensions a capability needs (`gmp` on-chain; `gd`/`iconv`/`fileinfo` for QR), which the host misses, and `describe()` for the user-facing message. Single source for the settings-save guard, `unavailability_reasons()`, and `QrCodeService` — a missing extension must never be reported as bad user input. |
| `DbInstaller` | `services/class-db-installer.php` | Activation/upgrade of the 4 custom tables and failed-install admin notice; owns `DB_VERSION`. `activate()` (zero-argument, activation hook target) force-repairs regardless of recorded version; `install(bool $force = false)` is serialized on the table set's `AdvisoryLockName::install()` lock; `maybe_upgrade()` is forward-only (`version_compare`), hooked on `admin_init`/`upgrader_process_complete` (never front-end), and throttled-probes (`paycrypto_me_db_health_check`, 12h) that the 4 tables still exist even when current; `is_current()` tells callers when newer structure is ready; `tables()` is the one source for the 4 bare table names. |
| `DbDeltaRunner` | `services/class-db-delta-runner.php` | Runs one table's `dbDelta()` and verifies it applied: `$wpdb->last_error` first, then `dbDelta($sql, false)` dry run for anything still structurally missing (F5 in the schema guide). `$wpdb->last_error` alone misses a failing non-final statement. Used by both `*GatewayActivate::activate()` methods, one call per table. |
| `OrderGatewayMatcher` | `utils/class-order-gateway-matcher.php` | Pure helper: whether `$order->get_payment_method()` matches a gateway id (accepting `{id}_express`). Shared by `PaymentOrderValidator` and both gateways' `build_order_display_args()` guards so accepted values never drift. |
| `AvailablePaymentGatewaysFilter` | `class-available-payment-gateways-filter.php` | Hooks `woocommerce_available_payment_gateways` to hide the alternate PayCryptoMe gateway on "Pay for order" once the order already has payment meta from one gateway, preventing rail switching mid-flow (registered once in `WC_PayCryptoMe::__construct()`). |

**Gateway registration:** `WC_PayCryptoMe::add_gateway()` always registers both gateways. It previously read the On-Chain gateway's `hide_for_non_admin_users` and registered *neither* when set, silently hiding Lightning and ignoring Lightning's own setting. `Abstract_WC_Gateway_PayCryptoMe::is_available()` applies each gateway's own value, the only place that decision belongs.
