# IPinfo.io Geolocation for WordPress

Make a visitor's location available to CookieConsent, Tealium iQ, GTM or other scripts through `window.geoip`. Cached HTML contains only a script URL. A separate same-origin request returns the visitor's selected fields and reuses a signed first-party cookie on subsequent page views. Requires WordPress 5.7+ and PHP 7.4+. No Redis, per-IP database entries or scheduled cleanup.

## Installation and upgrade

1. Copy the plugin directory to `wp-content/plugins/ipinfo-geolocation/`, keeping `ipinfo-geolocation.php` at its root. Activate it and open **Settings → IPinfo.io Geolocation**.
2. Enter a token for the [IPinfo legacy JSON endpoint](https://ipinfo.io/developers), save, then test the connection. The endpoint must provide a two-letter `country` value. IPinfo Lite and Core use different endpoints and schemas. This version does not switch between them.
3. Review the source, selected fields and retention period. Enable geolocation and save. Purge all HTML, optimisation, reverse proxy and CDN caches. Old HTML can still contain a previous visitor's data until purged.
4. Verify from two networks using the same ordinary page URL while logged out. See [cache setup and acceptance checks](CACHE.md).

New installations start disabled, with anonymisation on, priority -1000, timeout 1000 ms, 90 days and `ip`, `country`, `region`. Upgrades read v0.1 settings in place, including a missing anonymisation checkbox as off. They preserve the one-year lifetime and full location response until you change them. Review full payload mode because newly available fields may appear there. The previously ineffective head priority now applies. Forwarded headers require explicit configuration after upgrade.

The plugin emits a classic blocking script during `wp_head`. It must precede dependent scripts. The browser waits for it before parsing subsequent markup. Scripts already running asynchronously can still run earlier. For example, read `geoip.country` and `geoip.region` as JavaScript variables in GTM or dotted variables in Tealium. Check for a missing object if the browser blocks the script. Failed lookups return `{"country":"XX"}` and don't persist a failure for a year. Configure the consuming application to handle both cases.

## Addresses and privacy

Use REMOTE_ADDR by default, including when your server already resolves the visitor. For proxy mode, list the trusted immediate peers and intermediate proxies by address or CIDR. Only use headers the proxy overwrites or appends to correctly. X-Forwarded-For is read right to left to the first untrusted address. Cloudflare and custom header modes require a single address. Maintain the trusted networks yourself. Untrusted direct connections use REMOTE_ADDR. A missing or malformed required address yields XX.

Anonymisation masks IPv4 to /24 and IPv6 to /64 before the server contacts IPinfo. IPv4-mapped IPv6 uses /24. With it off, the full address is processed. The same selected top-level fields are stored and exposed in JavaScript. Missing fields are omitted. Additional fields can include nested objects. Keep only fields you need. The IP is required for cookie reuse. Never rely on location as an authorisation check.

The readable `geoip` cookie is scoped to the host and /, HttpOnly, SameSite=Lax and Secure on HTTPS. HMAC-SHA256 authenticates the payload with WordPress secret material. No encryption. The signature binds settings and site ID, and expiry is absolute. IP, settings or salt changes can trigger fresh requests. Invalid and unsigned cookies are replaced after a successful lookup. Oversized values (over 3600 URL-encoded bytes) are served without persistence. Reduce the field set if diagnostics warn. Review your privacy disclosures and retention settings before enabling. Scripts running on your site can read the result.

## Performance and diagnostics

Each page view executing the script starts a WordPress request. The plugin exits early on init before the main query. New visitors, changed addresses, expired cookies, bots and concurrent tabs can consume API quota. Apply appropriate rate limits at the host. The endpoint accepts no caller-selected lookup address. Fetch metadata checks and same-origin resource policy restrict browser inclusion but cannot prevent direct HTTP clients from using quota.

Administrators can test one or three lookups with saved settings. Each test bypasses the cookie, uses the current administrator's address and consumes requests. Tests stop on failure. The proposed timeout doubles the slowest successful result, rounds up to 100 ms and floors at 500 ms. Review before saving (500–5000 ms). The measurement covers the server's HTTP call only. DNS, transport rounding, PHP queueing and browser networking can add time. No hard page-load deadline is guaranteed.

Usage queries IPinfo /me on demand and shows available numeric account counters only. The account may cover multiple applications. No local statistics or diagnostic responses are stored. If unavailable, use the [IPinfo dashboard](https://ipinfo.io/account).

## Development

Run `php tests/run.php` for isolated tests with WordPress stubs and simulated IPinfo responses. No token required. Repeat the manual checks in CACHE.md with a real site before release.
