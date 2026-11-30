# Changelog

All notable changes to SentryGate are documented in this file.

## Unreleased

### Fixed

* Login/form symbol challenges no longer rely on WordPress transients (or object-cache drop-ins). Challenges are HMAC-signed tokens (30-minute lifetime) with single-use nonces stored in the options table (`autoload = no`).
* Expired or unknown challenge tokens no longer count toward lockout; the gate shows a fresh challenge with a clear message.
* Challenge pages send explicit no-cache headers (including LiteSpeed / CDN) and define `DONOTCACHEPAGE` / `DONOTCACHEDB` / `DONOTMINIFY` when missing.
* Login challenge JavaScript auto-refreshes after bfcache restore, when a tab becomes visible again after more than 8 minutes, and before token expiry—without depending on a stale WordPress AJAX nonce.

### Added

* Site Health test that verifies a transient round-trip (helps diagnose broken object caches).
* Audit log entries distinguish expired vs unknown challenge tokens (`challenge_token` / `reason`).
* PHPUnit coverage for valid solve, expired/reused/tampered tokens, transient failure, and subdirectory URLs.
