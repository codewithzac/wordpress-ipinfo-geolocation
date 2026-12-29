<?php
defined('WP_UNINSTALL_PLUGIN') || exit;
// Deactivation purges pages while the plugin and its cache hooks are still loaded.
delete_option('ipinfo_geolocation_settings');
delete_option('ipinfo_geo_version');
require_once __DIR__ . '/ipinfo-cache.php';
\Zac\IPinfo\purge();
