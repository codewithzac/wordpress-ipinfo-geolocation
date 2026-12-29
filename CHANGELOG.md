# Changelog

## 0.2.1 (unreleased)

- Clarify how selected geolocation fields reach JavaScript and link the plugin author to codewithzac on GitHub.
- Show active caching plugins, exclusion guides and Autoptimize callback status in settings.
- Avoid purging pages for changes that leave the script markup unchanged.

## 0.2.0

- Move visitor-specific JavaScript out of reusable HTML and honour the configured head priority.
- Sign and validate the geoip cookie, support custom retention and fields, and replace legacy cookies after lookup.
- Add trusted proxy configuration, address masking, API timeout, connection diagnostics and account usage.
- Add cache controls, optimisation exclusions, lifecycle purges and regression tests.
- Review proxy configuration and purge external caches when upgrading. Direct cookie access from JavaScript is no longer supported. Continue reading window.geoip.

## 0.1

- Original IPinfo lookup, cookie and inline JavaScript.
