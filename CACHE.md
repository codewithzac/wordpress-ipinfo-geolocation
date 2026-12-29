# Cache and release checks

Keep HTML caching on. Exclude the GeoIP **response** from storage and the **script tag** from all rewriting, aggregation, minification, delay, deferral and offloading. Excluding a script from optimisation alone cannot prevent a cached response.

Use the exact script URL from page source. For pretty permalinks the path ends in `/ipinfo-geolocation/resolve/`. Include the installation subdirectory where applicable. For plain and index.php permalinks bypass requests with query key `ipinfo-geolocation` before any cache strips query parameters. If a provider ignores query parameters and cannot bypass that key, use pretty permalinks or disable that cache. Never cache this route by cookie or IP. Keep the script on the page's origin.

The plugin marks requests DONOTCACHEPAGE, sends private/no-store, adds noptimize markers and script attributes, and appends the identifier to Autoptimize's JS exclusions. Early page caches, CDNs and service workers may answer before PHP. Verify the final response. These are configuration starting points, not certified integrations.

## Checking exclusions

Settings → IPinfo.io Geolocation → Cache compatibility lists recognised active plugins, including network activations. Use the endpoint shown there. The links below describe where to check settings. Labels vary by version. Check the delivered script before adding redundant rules.

### Autoptimize

Open Settings → Autoptimize → JS, CSS & HTML. The plugin registers its own callback on `autoptimize_filter_js_exclude` to append `ipinfo-geolocation` at runtime. This does not edit the saved exclusions box. A registered filter confirms only that WordPress has our callback. In logged-out page source the original script URL should remain in the head without async or defer. If rewritten, add `ipinfo-geolocation` to the JS exclusions and review minification of excluded files. Clear Autoptimize first, then the HTML cache.

### WP Super Cache

Open Settings → WP Super Cache → Advanced. Under rejected URL strings, check for `/ipinfo-geolocation/resolve/` if using pretty URLs. With plain URLs keep caching of GET parameters disabled. Dynamic caching and Late init are unnecessary. Delete cached pages and repeat the two-network check.

### LiteSpeed Cache

Under Cache → Excludes, use Do Not Cache URIs for the endpoint path or Do Not Cache Query Strings for the parameter name. Under Page Optimization → Tuning, check JS Excludes and JS Deferred/Delayed Excludes for `ipinfo-geolocation`. Purge LiteSpeed and check any edge cache.

### WP Rocket

Under Advanced Rules check Never Cache URL(s) for the path. Keep the query key out of cacheable parameters. Under File Optimization check exclusions for JS optimisation, delay and defer separately. Clear the page cache and confirm the script still runs without interaction.

### W3 Total Cache

Check Performance → Page Cache → Advanced for rejected pages and the query-string policy. Under Minify check rejected JS files. Confirm the endpoint stays on the original host and is absent from bundles.

### WP Fastest Cache

Under Exclude, add an Exclude Page rule matching the path if needed. Check JS exclusions for the identifier. Clear cached and minified files before checking source.

### SG CachePress

In SiteGround Speed Optimizer check Exclude URLs from Caching for dynamic and file caches. Review Frontend JavaScript exclusions and confirm that host-level caching also bypasses the endpoint.

### Breeze

Check Advanced Rules → Never Cache URLs. Keep the key off the cacheable query list. Review JS exclusions under File Optimization and check Varnish separately.

### Flying Press

In FlyingPress check Exclude Pages from Cache for the endpoint path. Exclude the script identifier from JS delay and deferral. Purge and verify on a logged-out page before interacting.

### WP Hummingbird

In Hummingbird check Page Caching exclusions and the list of cacheable query strings. Check Asset Optimization for script combination or deferral. Purge and inspect the script in the browser.

## Purges

Activation, deactivation, uninstall, enabling or disabling the script, changing its priority while enabled and changes to the markup revision request a purge. Revision changes are checked on the first administrator visit. Changes to API, proxy, field selection, cookie and timeout settings alone do not purge pages. The markup revision remains unchanged for the 0.2.0 to 0.2.1 update.

The plugin attempts available cache hooks for WP Super Cache, Autoptimize, WP Rocket, W3 Total Cache, SiteGround and LiteSpeed. Other integrations may use the ipinfo_geolocation_purge action. Clear remaining layers manually. Uninstall removes the current site's plugin options. Existing cookies on other browsers expire naturally.

## Staging acceptance

1. Verify a fresh installation and an upgrade with a backup. Check defaults, proxy detection and saved secret handling. Review the diagnostic response and usage on the intended plan.
2. From two networks with different prefixes fetch the same logged-out page twice. View source must contain a single script reference before the regional loader, no resolved visitor data, async or defer. Confirm the second HTML request can still hit the page cache.
3. In the browser network panel confirm both script responses are JavaScript, private/no-store, never a shared cache hit. Compare window.geoip with the diagnostic address on each network. Direct navigation may be refused by Fetch Metadata. Test the endpoint from a shell with separate cookie jars if needed.
4. Check a fresh lookup, reload with the cookie, move networks and change fields. Check the cookie is HttpOnly and Secure on HTTPS. Verify CookieConsent sees the selected fields on first execution.
5. Simulate timeouts and quota errors on staging. Verify XX and the consuming application's missing-script fallback. Check rate limits and blocked cross-site script requests.
6. Compare cold and warm page rendering, endpoint time, concurrent PHP worker use and API consumption against baseline. Record tail latency before release.
7. Disable and uninstall. Verify no script references remain on warm HTML pages and no unrelated Redis data was flushed.
