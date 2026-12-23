# Changelog

All notable changes to SentryGate are documented in this file.

## 1.2.0 - UNRELEASED (Datum beim Release setzen)

Neues Admin-Design (Wiedenroth Admin-Kit 1.3.1) ohne Änderung an Struktur, Reihenfolge oder Einstellungen. Untermenüs der WordPress-Seitenleiste folgen dem geöffneten Tab. Deutsche Übersetzungen für die neue Oberfläche. Readme mit Screenshots-Abschnitt und Hinweis auf BlockForge.

(Details der Änderungen siehe unten.)

* Interface hardening: `?ver=` an CSS/JS-URLs wird nicht mehr ersatzlos entfernt, sondern durch einen neutralen Cache-Buster `?v=<8-hex>` ersetzt (lokales `filemtime` bzw. Original-`ver` + Site-Salt). Andere Query-Parameter und Fragmente bleiben erhalten; echte Versionsnummern leaken nicht mehr, Browser-Caches werden nach Updates dennoch invalidiert.
* Admin-Kit 1.3.1: Kennzahlen-Kacheln als Standard (weiße Einzelkarten, 42px-Symbolflächen); Ergebnis-Kacheln ohne farbige Flächen; Prefix/JS-Global `SentryGate` / `SentryGateAdminUi`; Notice-Inbox JS-only; Assets nur auf eigenen Screens.
* Inbox-Label: Kit-Asset-Version und Legacy-JS-Global, damit nach dem Global-Rename nicht die gecachte `wt-admin.js` englisch „1 message“ schreibt.
* Admin-Kit 1.2.2: englische Chrome-Quellstrings; deutsche Übersetzungen (de_DE / de_DE_formal) für Save/Search/Tip/Pagination/Footer ergänzt; `empty_state` ohne Default-Icon-Kachel.
* WordPress-Check: AJAX-Ergebnis nutzt denselben CSS-Klassen-Prefix wie die Admin-UI (`{slug}-wt-*`), damit Banner, Kacheln und Chips nach „Jetzt prüfen“ korrekt gestylt sind.
* Admin-UI an das gemeinsame Wiedenroth Admin-Kit 1.1.0 angeglichen (Flush-Tabellen mit `table__primary`/`desc`/`badge`, Speichern-Leiste mit AJAX, Kit-Notices mit Aktionen, Kit-Promo für Scanner, keine Card-Trennlinien, kein Dashboard-Widget).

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
