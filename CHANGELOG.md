# Changelog

All notable changes to SentryGate are documented in this file.

## Unreleased

### Fixed

* Login/form symbol challenges no longer rely on WordPress transients (or object-cache drop-ins). Challenges are HMAC-signed tokens (30-minute lifetime) with single-use nonces stored in the options table (`autoload = no`).
* Expired or unknown challenge tokens no longer count toward lockout; the gate shows a fresh challenge with a clear message.
* Challenge pages send explicit no-cache headers (including LiteSpeed / CDN) and define `DONOTCACHEPAGE` / `DONOTCACHEDB` / `DONOTMINIFY` when missing.
* Login challenge JavaScript uses relative `expiresIn` (client clock at receipt), a coarse interval plus visibility/pageshow/focus checks, a 60s minimum between automatic refreshes, and stops after consecutive refresh failures.
* Soft-failure audit rows are throttled to at most one per IP per 10 minutes; used-nonce claims use atomic `INSERT IGNORE` into the options table.
* Challenge min-time uses signed token `iat` (server clock only); client `loaded_at` is ignored so skewed clocks cannot fail or bypass the wait after refresh.
* Invalid/tampered tokens soft-fail before min-age (no lockout); bundled `/languages` translations gap-fill missing strings when an older WP.org language pack is present.

### Added

* Bundled German translations in `/languages` (`.mo` + `.l10n.php`) loaded via `load_plugin_textdomain` (WP.org language packs still win when present).
* Site Health cross-request transient probe (no false fail on fresh installs) and object-cache drop-in note.
* Audit log entries distinguish expired vs unknown challenge tokens (`challenge_token` / `reason`).
* PHPUnit coverage for valid solve, expired/reused/tampered tokens, transient failure, subdirectory URLs, `expiresIn`, audit throttle, atomic nonce claim, and min-age / refreshed challenges.
