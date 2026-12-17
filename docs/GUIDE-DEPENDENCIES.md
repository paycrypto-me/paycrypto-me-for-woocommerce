# [GUIDE] Composer dependencies

The crypto dependencies are official upstream packages from Packagist with no forks and no VCS `repositories` block. `bitwasp/bitcoin` `^1.1` is the only crypto package in `require`; it pulls `bitwasp/buffertools`, `bitwasp/bech32`, and `paragonie/ecc` transitively.

- **Math adapter:** `paragonie/ecc` ships hardened `ConstantTimeMath`, but the adapter loaded on the derivation path is `GmpMath` (measured). That matches E4 in the archived dependency record (`docs/archive/DONE-CRYPTO-DEPENDENCIES.md`): constant-time math protects a *secret* scalar, while this plugin only derives public keys from an xPub. Do not cite `ConstantTimeMath` as hot path.
- **Install access:** a fresh `composer install` needs **no private repo and no token**, and no `minimum-stability: dev`.
- **Packagist rate limits:** Packagist serves metadata, but dist zips still come from `codeload.github.com`. Anonymous downloads can fail with `HTTP/2 429 … Source fallback is disabled` (measured). Use a repo-root `auth.json` (`release.sh` forwards it via `COMPOSER_AUTH`) or `--prefer-source` to clone instead of downloading zips.

## PHP floor and platform pin

`config.platform.php` is pinned to **`8.1`** — the plugin's real PHP floor, matching `Requires PHP:` in the plugin header. `composer.json` also carries `"replace": {"lastguest/murmurhash": "2.0.0"}`. The two go together:

- `bitwasp/bitcoin v1.1.0` requires the **exact** `murmurhash` version `v2.0.0`, which declares `php: ^7`; honest PHP 8 resolution refuses to install it.
- `replace` removes it from the tree so the pin does not have to lie about the platform. Raising our own requirement cannot help because the upstream constraint is exact and conflicts with anything else; the fix is removing both only after upstream supports the required floor with the real transitive package.

The pin used to be `7.4`, which resolved the whole tree as PHP 7.4. That shipped `paragonie/sodium_compat` a major behind (v1 instead of v2) and `paragonie/random_compat`, a PHP 5 polyfill measured at **0 files loaded**. Both are gone; the crypto chain (`bitwasp/*`, `paragonie/ecc`) was byte-identical across the change. Historical measurements: `docs/archive/DONE-LEAN-VENDOR-TREE.md` (archived, may be absent; see the archive policy in [the QA guide](GUIDE-QA.md#documentation-maintenance)).

### Cost of `replace` and mitigation

`murmurhash` goes from installed-but-never-executed to not installed. `BitWasp\Bitcoin\Crypto\Hash::murmur3()` — reachable only from `Bloom/BloomFilter.php:250` — would fatal instead of no-op. `VendorReplaceGuardTest` greps every shipped hand-written PHP file (`includes/`, `exceptions/`, `templates/`, the entrypoint, and `uninstall.php`) for `lastguest\Murmur`, `murmur3`, and `BloomFilter`, failing in development rather than in a store.

The guard granularity is the **method**, not the class: `Hash::sha256()` and the other seven statics are unaffected and safe. Never widen it to ban `Crypto\Hash` wholesale.

### Platform pin audit

`./scripts/check-platform-pin.sh` runs `composer why-not --locked php <floor>` (floor read from the header; `--locked` audits the lock without requiring `vendor/`) and distinguishes two regimes:

| Pin vs floor | Meaning | Audit rule |
|---|---|---|
| **pin >= floor** | Declaration only: hides nothing and makes resolution reproducible. | **Any** package blocking the floor fails the script. |
| **pin < floor** | Suppression. | Audited against `ALLOWED_OFFENDERS`, currently **empty**; keep it that way. |

Never widen the allowlist or lower the pin to make the script pass. The audit runs automatically in `release.sh`'s *Platform pin audit* phase. Background: `docs/archive/DONE-CRYPTO-DEPENDENCIES.md` → E7/E7.1/E7.2 (archived, may be absent; see the archive policy in [the QA guide](GUIDE-QA.md#documentation-maintenance)).

Remove `replace` and its guard only after the locked upstream version supports the required PHP floor with the real transitive package. Confirm the changed lock and run the platform audit and address vectors before removing either.

> **The two `lucas-rosa95/*` forks were retired** — see
> `docs/archive/DONE-CRYPTO-DEPENDENCIES.md` (archived, may be absent). The `bitcoin` fork carried no source fix, was one method *behind* upstream (its absence a fatal on class load), and upstream `v1.1.0` passes the full suite and all 60 address vectors unchanged. Side-channel advisories previously in `config.audit.ignore` were for `mdanter/ecc`. Run `composer audit --locked` for the current dependency set.

## Invalid public children in the pinned backend

In BitWasp v1.1.0 (`527b1ee7d2cd958b5ce011c7918801ffbfb53f97`), `HierarchicalKey::deriveChild()` checks the left HMAC half with `validatePrivateKey()` and throws `InvalidDerivationException` on rejection. This also rejects a zero tweak, which CKDpub permits; the gateway treats this as deterministic rejection by the pinned library. Zero-tweak compatibility is a separate dependency concern.

For a valid scalar whose public point cancels the parent, the PhpEcc adapter wraps the sum from `Point::add()` in a public key. `BitcoinAddressService` checks `isInfinity()` before using a child as a parent or hashing its key. BitWasp can also select the Secp256k1 adapter with the optional native secp256k1 0.2.x extension, where a failed tweak-add raises a generic runtime exception.

| Situation | Handling |
|---|---|
| Native runtime failure | Service replays the exact public child with PhpEcc; a valid replay propagates the original error. |
| Invalid intermediate child at `0` | Fails the whole external branch. |
| Confirmed invalid terminal child at `0/<index>` | Raises `InvalidTerminalChildException`, with the BitWasp derivation exception as previous. Exact-path calls stop there. |
| WooCommerce managed allocation | Only this path may skip a confirmed terminal failure and take a fresh reservation; the policy does not extend to Primitives. |

Recheck both adapters when changing the dependency. See [Managed xpub allocation](GUIDE-DB-SCHEMA-UPGRADE.md#managed-xpub-allocation).
