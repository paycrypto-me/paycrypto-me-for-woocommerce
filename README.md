# PayCrypto.Me for WooCommerce

Accept Bitcoin On-Chain and Lightning Network payments directly in your WooCommerce store. PayCrypto.Me is self-hosted and non-custodial: payments go straight to a wallet or node you control, with no PayCrypto.Me account, intermediary, or percentage fee from us.

[Learn more](https://paycrypto.me/woocommerce) · [Install from WordPress.org](https://wordpress.org/plugins/paycrypto-me-for-woocommerce/) · [Get support](https://wordpress.org/support/plugin/paycrypto-me-for-woocommerce/)

![PayCrypto.Me for WooCommerce banner](src/assets/banner-1544x500.png)

## Features

- **Bitcoin On-Chain:** derive a unique address per order from an account-level xPub, yPub, or zPub, or use a fixed receiving address.
- **Bitcoin Lightning:** connect directly to your own BTCPay Server or lnd node.
- **Non-custodial:** your store uses infrastructure you own; funds never pass through PayCrypto.Me.
- **Modern checkout:** supports WooCommerce Blocks, classic checkout, and High-Performance Order Storage (HPOS).
- **Express Payment:** optional one-click “Buy with Bitcoin” button at checkout.
- **Customer payment details:** QR codes, copy-to-clipboard, and wallet deep links on the Thank You and My Account pages.
- **Merchant tools:** payment details on the admin order screen, connection testing, and WooCommerce debug logs.
- **Translations:** Brazilian Portuguese, Spanish, French, German, Italian, Russian, and Simplified Chinese.

Bitcoin is the only supported cryptocurrency. The free plugin does not automatically confirm payments or convert fiat order totals to BTC/sats; these remain manual workflows.

## Installation

Install from the official WordPress Plugin Directory:

1. In WordPress, go to **Plugins → Add New Plugin**.
2. Search for **PayCrypto.Me for WooCommerce**.
3. Click **Install Now**, then **Activate**.
4. Go to **WooCommerce → Settings → Payments**.
5. Configure and enable **Bitcoin** (On-Chain), **Bitcoin Lightning**, or both.

You can also [download the plugin from WordPress.org](https://wordpress.org/plugins/paycrypto-me-for-woocommerce/) and upload the ZIP through **Plugins → Add New Plugin → Upload Plugin**.

WooCommerce must be installed and active. The plugin requires WordPress 6.5+ and PHP 8.1+. HD address derivation requires PHP `gmp`; a fixed bech32 address works without it. QR-code generation requires PHP `gd`.

## Configuration

### Bitcoin On-Chain

Add an account-level xPub, yPub, or zPub to derive a fresh receiving address per order (recommended), or configure a fixed bech32 address. The extended key must be the account node at BIP32 depth 3 (`m/purpose'/coin_type'/account'`); the plugin derives the external path `0/index` using non-hardened indexes from 0 through 2,147,483,647. Choose the network matching the key or address.

### Bitcoin Lightning

Choose BTCPay Server or lnd REST, enter the node connection details, and use **Test connection** before enabling the gateway. API keys, macaroons, and TLS certificates are sensitive credentials; use least-privilege access and protect your WordPress database and backups.

Never enter a wallet seed or private key into this plugin. For stored data, deletion choices, and suggested store privacy policy wording, see the [plugin readme](src/trunk/readme.txt).

Enable debug logging in the gateway settings and inspect events under **WooCommerce → Status → Logs**, source `paycrypto_me`.

## Development

The distributable WordPress plugin lives in `src/trunk`. Start with the [architecture guide](docs/GUIDE-PLUGIN-ARCHITECTURE.md), then use the [QA guide](docs/GUIDE-QA.md) for tests and the [release guide](docs/GUIDE-RELEASE.md) for packaging and publication.

The Base plugin exposes a versioned payment-status projection contract for the separate Pro add-on through [extension contracts](docs/GUIDE-EXTENSION-CONTRACTS.md). Since 0.3.0 it publishes capability discovery and an atomic, invoice-identified Lightning status write-back; confirmation, polling, reconciliation, and fiat conversion remain outside this plugin.

## Contributing

Bug reports, feature requests, and pull requests are welcome through this GitHub repository. Write repository documentation in English. Include reproduction steps and tests for bug reports and fixes.

## Support

- [Plugin overview and documentation](https://paycrypto.me/woocommerce)
- [WordPress.org support forum](https://wordpress.org/support/plugin/paycrypto-me-for-woocommerce/)
- [GitHub issues](https://github.com/paycrypto-me/paycrypto-me-for-woocommerce/issues)

## License

Licensed under GPL-3.0-or-later. See [`LICENSE`](LICENSE) for details.
