# Changelog

All notable changes to SentryGate are documented in this file.

## 1.1.2 - 2026-11-30

Fewer response headers on the login request (no CSP/Permissions-Policy and no cache-control extras on wp-login.php once the check is passed), gate cookie set only once on subdirectory installs; helps hosts behind nginx with small proxy buffers, especially together with other 2FA plugins.

### Fixed

* Login gate cookie (`sentrygate_gate`) is set once on a canonical path (`SITECOOKIEPATH`, or `COOKIEPATH` when the custom login URL module is active) instead of on both `COOKIEPATH` and `SITECOOKIEPATH`.
* Clearing/expiring the gate cookie sends a single Set-Cookie; a leftover cookie on the alternate path is expired only when the browser actually sent the cookie.
* Trusted-device cookie (`sentrygate_trusted`) uses the same canonical path. Existing devices with `path=/` remain valid because browsers still send that cookie to `/wp/` and deeper paths.
* Security headers on `wp-login.php` omit CSP and Permissions-Policy and are emitted only once per request (no stacking via multiple hooks).
* No-cache extras (`X-LiteSpeed-Cache-Control`, `CDN-Cache-Control`, …) are sent only while the challenge is shown or evaluated—not on login requests that already carry a valid gate cookie.
* Gate cookie is not re-issued on normal GETs when a valid gate cookie is already present (unchanged behaviour, covered by tests).

### Added

* Filter `sentrygate_gate_cookie_path` for unusual login URL layouts.
* FAQ entry for nginx `upstream sent too big header` / `proxy_buffer_size` / `fastcgi_buffer_size`.
* PHPUnit coverage for single Set-Cookie with `COOKIEPATH=/` and `SITECOOKIEPATH=/wp/`, SentryGate header budget on the login POST, and nocache headers skipped when the gate is already valid.

## 1.1.1 - 2026-11-30

Robust symbol challenge without transients (works with object/page caches and WordPress in a subdirectory), 30-minute lifetime with automatic refresh, expired/reused/invalid challenges no longer count toward lockout, explicit no-cache headers on the login page, audit log throttling, Site Health check, and bundled German translations.

### Fixed

* Login/form symbol challenges no longer rely on WordPress transients (or object-cache drop-ins). Challenges are HMAC-signed tokens (30-minute lifetime) with single-use nonces stored in the options table (`autoload = no`).
* Expired or unknown challenge tokens no longer count toward lockout; the gate shows a fresh challenge with a clear message.
* Challenge pages send explicit no-cache headers (including LiteSpeed / CDN) and define `DONOTCACHEPAGE` / `DONOTCACHEDB` / `DONOTMINIFY` when missing.
* Login challenge JavaScript uses relative `expiresIn` (client clock at receipt), a coarse interval plus visibility/pageshow/focus checks, a 60s minimum between automatic refreshes, and stops after consecutive refresh failures.
* Soft-failure audit rows are throttled to at most one per IP per 10 minutes; used-nonce claims use atomic `INSERT IGNORE` into the options table.
* Challenge min-time uses signed token `iat` (server clock only); client `loaded_at` is ignored so skewed clocks cannot fail or bypass the wait after refresh.
* Invalid/tampered tokens soft-fail before min-age (no lockout); bundled `/languages` translations gap-fill missing strings when an older WP.org language pack is present.

### Added

* Bundled German translations in `/languages` (`.mo` + `.l10n.php`) loaded on `init`; they fill strings missing from older WP.org language packs.
* Site Health cross-request transient probe (no false fail on fresh installs) and object-cache drop-in note.
* Audit log entries distinguish expired vs unknown challenge tokens (`challenge_token` / `reason`).
* PHPUnit coverage for valid solve, expired/reused/tampered tokens, transient failure, subdirectory URLs, `expiresIn`, audit throttle, atomic nonce claim, and min-age / refreshed challenges.
