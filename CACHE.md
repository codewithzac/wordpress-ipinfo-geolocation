# Cache and release checks

Keep HTML caching on. Exclude the GeoIP **response** from storage and the **script tag** from all rewriting, aggregation, minification, delay, deferral and offloading. Excluding a script from optimisation alone cannot prevent a cached response.

Use the exact script URL from page source. For pretty permalinks the path ends in `/ipinfo-geolocation/resolve/`. Include the installation subdirectory where applicable. For plain and index.php permalinks bypass requests with query key `ipinfo-geolocation` before any cache strips query parameters. If a provider ignores query parameters and cannot bypass that key, use pretty permalinks or disable that cache. Never cache this route by cookie or IP. Keep the script on the page's origin.

The plugin marks requests DONOTCACHEPAGE, sends private/no-store, adds noptimize markers and script attributes, and appends the identifier to Autoptimize's JS exclusions. Early page caches, CDNs and service workers may answer before PHP. Verify the final response. These are configuration starting points, not certified integrations.

| Product | Response and script checks |
| --- | --- |
| WP Super Cache | Add the endpoint path to rejected URI strings. Keep GET parameter caching disabled for plain URLs. Dynamic caching and Late init are unnecessary. |
| Autoptimize | Check the final script is excluded. Add ipinfo-geolocation in JS exclusions if needed and check minification of excluded files. |
| LiteSpeed Cache | Use Do Not Cache URIs or Do Not Cache Query Strings. Add the identifier to JS Excludes and JS Deferred/Delayed Excludes. |
| WP Rocket | Use Never Cache URL(s) for the path. Keep the query key out of cacheable parameters. Check JS optimisation, delay and defer exclusions separately. |
| W3 Total Cache | Use Page Cache rejected pages and Minify rejected JS files. Check the query-string policy. |
| WP Fastest Cache | Add an Exclude Page rule matching the path and exclude the script from JS processing. |
| SiteGround Speed Optimizer | Exclude the URL from dynamic and file caching. Check frontend JS exclusions and server-side rules. |
| Breeze | Use Never Cache URLs and leave the key off the cacheable query list. Check JS exclusions and Varnish separately. |
| FlyingPress | Exclude the page path and exclude the script identifier from JS delay and deferral. |
| Hummingbird | Add the URL string to page caching exclusions. Check query strings and Asset Optimization separately. |

Activation, first administrator visit after upgrade, settings changes, deactivation and uninstall attempt available cache hooks for WP Super Cache, Autoptimize, WP Rocket, W3 Total Cache, SiteGround and LiteSpeed. Other integrations may use the ipinfo_geolocation_purge action. Clear remaining layers manually. Uninstall removes the current site's plugin options. Existing cookies on other browsers expire naturally.

## Staging acceptance

1. Verify a fresh installation and an upgrade with a backup. Check defaults, proxy detection and saved secret handling. Review the diagnostic response and usage on the intended plan.
2. From two networks with different prefixes fetch the same logged-out page twice. View source must contain a single script reference before the regional loader, no resolved visitor data, async or defer. Confirm the second HTML request can still hit the page cache.
3. In the browser network panel confirm both script responses are JavaScript, private/no-store, never a shared cache hit. Compare window.geoip with the diagnostic address on each network. Direct navigation may be refused by Fetch Metadata. Test the endpoint from a shell with separate cookie jars if needed.
4. Check a fresh lookup, reload with the cookie, move networks and change fields. Check the cookie is HttpOnly and Secure on HTTPS. Verify CookieConsent sees the selected fields on first execution.
5. Simulate timeouts and quota errors on staging. Verify XX and the consuming application's missing-script fallback. Check rate limits and blocked cross-site script requests.
6. Compare cold and warm page rendering, endpoint time, concurrent PHP worker use and API consumption against baseline. Record tail latency before release.
7. Disable and uninstall. Verify no script references remain on warm HTML pages and no unrelated Redis data was flushed.
