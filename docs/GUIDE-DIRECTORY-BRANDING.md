# [GUIDE] WordPress.org directory branding

V3 banner/icon and screenshot selection shipped with 0.4.3 on November 15, 2026: SVN trunk/assets `r3803918`, tag `r3803919`. Public package contents matched the approved ZIP.

Canonical identity: `paycrypto-me/branding`, V3 C +8. Application sources and standalone instructions: [`platforms/wordpress-org/`](https://github.com/paycrypto-me/branding/tree/main/platforms/wordpress-org) on `main` after the authorized integration push. The local source is `../branding/platforms/wordpress-org/`; the vector icon is byte-identical to `symbol/symbol-square-dark.svg`. The banner's approved outlined wordmark and supporting outlined copy need no fonts for export. This application is newer than the immutable `v3.0.0` branding release.

| Local directory file | Use |
| --- | --- |
| `src/assets/banner-772x250.png` | Standard WordPress.org banner, 772 × 250 |
| `src/assets/banner-1544x500.png` | Retina banner, 1544 × 500; keep the standard banner too |
| `src/assets/icon.svg` | Scalable dark square faceted-P icon |
| `src/assets/icon-128x128.png` | Standard icon / SVG fallback, 128 × 128 |
| `src/assets/icon-256x256.png` | Retina icon / SVG fallback, 256 × 256 |
| `src/assets/screenshot-1.png` through `src/assets/screenshot-8.png` | Real full-resolution screenshots, ordered to match the local readme |

Banner copy: **Bitcoin payments for WooCommerce** / **Direct to your wallet. No third-party custody.** Removed the old hand-and-Bitcoin logo and unsupported cryptocurrency artwork. Preserve the gold facets, internal Bitcoin mark, C +8 optical positioning, square icon padding, and exact aspect ratios.

## Render and sync

From the branding checkout, verify then render/sync with pinned Python dependencies:

```sh
python scripts/verify.py
python scripts/render-wordpress-assets.py --plugin-dir /path/to/paycrypto-me-for-woocommerce
```

Thirteen images sync. Update the local `src/trunk/readme.txt` Screenshots section separately to match: Blocks, classic checkout, customer payment details, admin order, gateway list, on-chain settings, Lightning settings, and mobile Blocks.

- **Source captures:** the real 0.4.2 landing-page showcase captured November 8, 2026 (WooCommerce 11.2.2, Twenty Twenty-Four 1.6 Onyx). Original WebPs, hashes, source commit, and exact captions live in the branding application's `screenshots.json` and screenshots folder.
- **Image output:** PNGs are lossless and pixel-identical to the source, with original dimensions and no quantization. Per the [official specifications](https://developer.wordpress.org/plugins/wordpress-org/plugin-assets/) checked November 15, 2026, banners must be PNG/JPEG at the named dimensions (max 4 MB); icons accept SVG plus a PNG fallback (max 1 MB). Outputs are optimized vectors, optionally using pngquant at quality 95–100 if smaller.
- **Capture environment:** dark storefront styling belongs to the demonstration theme/CSS, not a plugin dark-mode feature. The 0.5.1 settings captures use Dark Mode for WP Dashboard in the demonstration. Keep the capture account in English, use fictional values, and resolve environment notices before capturing.
- **Intentional demo data:** fictional customer/product, pending testnet order, and example Lightning credentials are deliberate. No live Lightning connection or payment occurred.
- **Historical captures:** existing old branding inside the released UI/product thumbnail remains as actually captured. Update the demo and recapture rather than retouching screenshots. Runtime order-payment icons and QR generation remain unchanged; the optional donation block is integrated separately as described in [GUIDE-DONATION-BRANDING.md](GUIDE-DONATION-BRANDING.md). Review the offline branding preview before publication.

## Artwork-only publication

For artwork-only publication, copy the thirteen images into top-level SVN `assets/`, beside `trunk/` and `tags/`, flattening the screenshots folder. Review status and MIME properties, and commit only authorized paths.

- Artwork alone needs no version bump. The 0.4.3 release publishes the updated captions with its new stable-tag readme.
- Captions come from the readme parsed for the stable tag; do not assume publishing trunk or images alone updates that section.
- Inspect remote metadata and the project's immutable-tag convention before choosing an authorized metadata/release route. No SVN tag has been modified here.
- Do not invoke `release.sh --svn-publish` just to upload artwork: it also publishes software. Read [GUIDE-RELEASE.md](GUIDE-RELEASE.md) for SVN operational details.
- A Git push alone does not update WordPress.org. Record the approved Git commit and published SVN revision when publication occurs; allow for CDN caching.

## Canonical WooCommerce gallery and runtime icons

The approved asset source is `paycrypto-me/branding` at commit `5ff48b29bbcfc764e31eb6e99f1fa1559741e48c`. Its `platforms/wordpress-org/screenshots.json` defines the directory gallery and captions. Its `platforms/woocommerce-gateways/` holds transparent, graphite, and white gateway applications; the plugin uses transparent 256×256 PNGs. Express and payment QR network icons keep their dedicated assets.

From the approved branding checkout, run:

```sh
python scripts/sync-woocommerce.py --plugin ../paycrypto-me-for-woocommerce
```

This verifies canonical hashes and copies the eight directory PNGs, matching captions, and selected runtime icons. The capture environment lives in the landing repository under `design/woocommerce-showcase/`. Send new candidate captures to branding for approval before syncing consumers. The approved gallery depicts a fictional testnet shop using 0.5.1 with pending visual changes; the gallery and transparent runtime icons shipped in 0.5.2. The [release guide](GUIDE-RELEASE.md#last-verified-publication) records the latest verification of the directory assets.
