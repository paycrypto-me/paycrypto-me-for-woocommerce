# Donation section design study

Local visual proposal for the donation block at the bottom of both gateway settings pages, separate from WordPress.org directory branding. The owner-supplied replacement address lives in the gateway base class with a regenerated branded donation PNG. The approved compact card is integrated into runtime templates and admin CSS/JS for 0.4.3, published to WordPress.org on November 15, 2026 (trunk `r3803918`, tag `r3803919`). See [donation branding and destination](../../docs/GUIDE-DONATION-BRANDING.md) for the canonical runtime contract.

## Design and theme behavior

The card adapts to light and dark surroundings:

- **Light mode** blends with standard WordPress admin.
- **Dark mode** uses graphite `#080A0D` / `#101318`, warm light text, and restrained brand gold.
- **QR:** the code and full quiet zone always stay opaque white, without inversion or filters.
- **Hierarchy:** a restrained gold inset, the approved faceted P inside the QR, the full selectable address, a copy button with inline feedback, and a secondary wallet link. No animation, blocking alert, preset donation amount, or automatic wallet opening.

The laboratory's **Preview theme** selector offers System, Light, and Dark. System follows `prefers-color-scheme`, including live preference changes; explicit choices override it and are reflected in shareable `?theme=light` / `?theme=dark` URLs. This control is for design review, not an additional plugin setting. Production integration follows the effective admin theme's explicit signal when present before considering system preference. Standard WordPress admin color schemes do not necessarily mean a dark page; no third-party admin theme integration has been implemented or validated.

### Compact revision metrics

| Property | Desktop | Mobile |
|---|---:|---:|
| Card padding | 16 × 18 px | 14 px |
| Column gap | 18 px | — |
| QR display | 128 px | 128 px |
| Empty copy feedback | no reserved height | no reserved height |

Copy/address spacing is tighter; typography and button hit areas retain their previous sizes. Copy feedback occupies space only after interaction.

Approved copy: **Help move the project forward** / **Finding the plugin useful? Your Bitcoin donation helps support ongoing development.** Keep **PayCrypto.Me · Open source**, **Copy address**, and **Open wallet**. The invitation describes support for development without pressure or promising features in exchange. The same wording is translated in all seven bundled runtime locales.

`brand.svg` is an exact copy of the canonical V3 `symbol/symbol-square-dark.svg` from the branding repository; do not redraw it. The QR is generated programmatically from the current `support_btc_address` in the gateway abstract class, so displayed address and BIP21 payload both come from the same exported JSON. New address changes must be explicitly supplied by the owner, validated, and rendered again.

Current authorized mainnet donation address: `bc1qca6mftuav8al60ag7g2wrwv9dj4m35hlw94uum`. The renderer validates its Bech32 checksum, witness version, and 20-byte program length before generating. Its address validation intentionally accepts only this mainnet SegWit-v0 format; a future format requires a deliberate validator update.

## Reproduce

```sh
python -m venv /tmp/paycrypto-donation-tools
/tmp/paycrypto-donation-tools/bin/pip install -r design/donation-section/requirements.txt
/tmp/paycrypto-donation-tools/bin/python design/donation-section/render.py
# Explicitly synchronize the bundled donation PNG after successful decode checks:
/tmp/paycrypto-donation-tools/bin/python design/donation-section/render.py --sync-runtime
python -m http.server 4327 --bind 127.0.0.1 --directory design/donation-section
```

Open `http://127.0.0.1:4327/preview.html`. The page fetches local JSON, so use HTTP rather than a file. No remote requests or real payment occur. Save changes is deliberately inactive in this preview.

Segno generates a standard QR at error correction H, with a **four-module quiet zone**, square graphite modules on opaque white, and a nine-module white center plate around the seven-module brand tile. The logo does not cover finder patterns.

Error correction percentages do not guarantee a branded QR will decode; the renderer checks the actual result with the independent ZXing-C++ decoder at 95/110/120/128/144/160/240/256 px and native resolution. This covers runtime 95/110 px and study 128 px sizes. It fails if the decoded string differs from the exact donation URI; `--sync-runtime` copies the PNG only after checks pass.

These checks do not guarantee every camera/wallet. Perform real-wallet camera review before shipping a final destination, without sending funds.

Historical screenshots in directory assets depict the real 0.4.2 UI and previous donation details. They are capture evidence, not active donation configuration; do not paint over them. Refresh them from a new real demonstration build when updating the directory gallery. Do not modify historical Git/SVN release snapshots during a destination update.

Margin reference: [DENSO WAVE QR sizing guidance](https://www.qrcode.com/en/howto/code.html). Runtime integration preserves order-payment `QrCodeService`, payment payloads, and gateway network icons, keeps the copy button from submitting settings, localizes new settings copy, and synchronizes QR, visible address, and wallet link from one authoritative address; verify copy success/failure and mobile layout. Updating runtime UI requires a plugin release; uploading directory assets alone will not install it.
