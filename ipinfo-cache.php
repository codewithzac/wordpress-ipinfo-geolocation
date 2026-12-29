<?php
namespace Zac\IPinfo;

defined('ABSPATH') || exit;

function purge() {
    if (is_callable(['autoptimizeCache', 'clearall'])) {
        \autoptimizeCache::clearall();
    }
    foreach (['wp_cache_clear_cache', 'rocket_clean_domain', 'w3tc_flush_posts', 'sg_cachepress_purge_cache'] as $fn) {
        if (is_callable($fn)) {
            $fn();
        }
    }
    do_action('litespeed_purge_all');
    do_action('ipinfo_geolocation_purge');
}
