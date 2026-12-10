# Changelog

All notable changes to **Online elállás WooCommerce-hez** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.2.0] - 2026-12-10

First public release (versions up to 2.1 ran privately as a single-store mu-plugin, `ap-elallas.php`).

### Added
- **Settings page** (WP Admin → Elállások → Beállítások) for brand, company name, registered address, return address, phone, notification/reply e-mail, terms and privacy URLs, withdrawal page slug and return-cost wording; with a setup checklist.
- `wcel_settings` and `wcel_cloudflare_cidrs` filters.
- New primary shortcode `[elallas_urlap]` (the legacy `[ap_elallas_urlap]` keeps working).
- Works as a regular plugin **and** as a mu-plugin; declares WooCommerce HPOS compatibility when installed as a regular plugin.
- Detects the legacy `ap-elallas.php` mu-plugin and refuses to double-load (admin notice instead).
- `uninstall.php`: removes settings, stale locks and scheduled retries; **keeps** the recorded declarations (legal audit records).
- Standalone unit tests (CIDR/IPv6 matching, Cloudflare-aware client IP, order-number normalisation, business identity and legal texts, settings merge) and a PHP 8.0–8.4 CI + release workflow.

### Changed
- All business data (names, addresses, phone, e-mail, URLs) is configurable instead of hard-coded; texts adapt when optional fields are empty.
- Order totals in the internal note use the order currency instead of a fixed "Ft".
- Defensive `REQUEST_METHOD` handling.

### Compatibility
- Storage keys are unchanged (`ap_elallas` post type, `_ap_*` meta, `ap_el_*` transients, `ap_elallas_sid` cookie, `ap_elallas_retry_mail` retries), so existing declarations and in-flight sessions survive the switch from the legacy mu-plugin.
