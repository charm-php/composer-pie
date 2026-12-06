# Changelog

## Unreleased

- `vendor/bin/php` says "run vendor/bin/pie install to update the project's extensions" only when the extensions composer.json and composer.lock ask for changed (an `ext-*` requirement, or a php-ext package's version), not after any `composer require`. `pie install` writes what it installed from into `vendor/php-ext/stamp`; a stamp from an earlier version gives the hint once more.
- The line `vendor/bin/pie install <package>` ends with says how the binary came: `(pre-built binary, through PIE)`, or from the release download with `sha256 verified against the release's SHA256SUMS`, or `(built from source)`.
- The release-download fallback (GitHub's API refused PIE, or no unzip) installs a binary only when its release's `SHA256SUMS` lists it with the same sha256: without `SHA256SUMS`, unlisted or different, it is refused with a message and nothing is loaded. Before, the downloaded binary was loaded into PHP unchecked. Its downloads follow redirects to `https://` only and send no credentials.
- CI runs the README's quick start as written in a new project (`.github/workflows/readme.yml`): on changes, weekly, and by hand.
- `dev-main` is an alias of `0.1.x-dev` (`extra.branch-alias`), so `charm/composer-pie:dev-main` satisfies `^0.1` (swerve's `^0.1.1`) without an `as` alias.
- When GitHub's API refuses PIE ("Could not authenticate against github.com": the anonymous limit of 60 requests an hour per IP address, or a bad token), the pre-built binary is downloaded from the release's public URL instead, which that limit does not apply to. If that fails too, composer-pie says how to give PIE a token.
- A pre-built `.zip` binary installs on a PHP without ext-zip and without `unzip` (the official Docker images, where PIE says "The zip extension and unzip/7z commands are both missing"): composer-pie unpacks it itself.
- `GITHUB_TOKEN` is passed to PIE (as `COMPOSER_AUTH`) when `COMPOSER_AUTH` is not set.
- Composer is found as `COMPOSER_BINARY`, `composer` on `PATH` or `composer.phar` in the project. Without any, one message says what was not recorded in `config.platform`, instead of "composer: not found" and a `composer update --lock` hint for a change that was never made.
- README: the PHP versions and systems composer-pie runs on. CI runs the tests on PHP 8.3 to 8.6.

## 0.1.1 (2026-11-29)

- `vendor/bin/pie install <package>` is quiet: one line as it starts and one when done (`installed vendor/package:1.2.3 (pre-built binary)` or `(built from source)`); PIE's full output only when it fails, or with `-v`. Project mode (`vendor/bin/pie install` without a package) shows PIE's output as before, since PIE may ask which package to use.
- composer.lock's content hash is refreshed after composer-pie writes `config.platform` (`composer update --lock --no-install`), so `composer install` no longer calls the lock file outdated and there is no `composer update --lock` hint to follow.
- Fix: an extension whose tag has no GitHub release is built from source instead of failing ("Could not find release by tag name").

## 0.1.0 (2026-11-18)

First release.

- `vendor/bin/pie` runs the real PIE (pinned 1.5.5, sha256-verified) so extensions install into the project (`vendor/php-ext/`), never into the system PHP; PIE's state and Composer cache stay out of the user's config.
- `vendor/bin/php` runs the real PHP with the project's extensions loaded (`PHP_INI_SCAN_DIR`), one conf.d per PHP binary; `composer exec` and Composer scripts find it through `PATH`.
- PIE's project mode (`vendor/bin/pie install` with no package) works through the wrapper; `--select` choices are remembered in `composer.json`.
- Installed extensions are recorded in `composer.json` `config.platform`, so Composer accepts packages that require them.
- Pre-built binaries first; then the system's build tools; otherwise, with consent (`--install-toolchain`), a C toolchain (micromamba + pinned conda-forge gcc, Linux glibc x86_64/aarch64) and php-src dev files in the user cache.
- `vendor/bin/pie uninstall` removes a project extension without touching the system.

Limits: CLI and long-running servers only (not php-fpm), Linux and macOS (macOS without the toolchain), not Windows. `pie show` and `pie upgrade` do not understand project installs.
