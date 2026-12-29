<?php
/**
 * Plugin Name: IPinfo.io Geolocation
 * Description: Retrieves geolocation data from IPinfo.io, makes selected fields available to JavaScript and stores them in a cookie.
 * Version: 0.2.1
 * Requires PHP: 7.4
 * Requires at least: 5.7
 * Author: codewithzac
 * Author URI: https://github.com/codewithzac
 */
namespace Zac\IPinfo;

defined('ABSPATH') || exit;

const OPTION = 'ipinfo_geolocation_settings';
const PREFIX = 'ipinfo_geolocation_';
const VERSION = '0.2.1';
const SLUG = 'ipinfo-geolocation/resolve/';
const DEFAULT_FIELDS = ['ip', 'country', 'region'];
const KNOWN_FIELDS = ['ip', 'country', 'region', 'city', 'postal', 'loc', 'org', 'timezone', 'hostname'];

function settings() {
    $raw = (array) get_option(OPTION, []);
    $legacy = !empty($raw) && !isset($raw['schema']);
    $config = [
        'schema' => 2, 'enable' => false, 'anonymise' => !$legacy,
        'priority' => -1000, 'token' => '', 'timeout' => 1000,
        'days' => $legacy ? 365 : 90, 'fields' => DEFAULT_FIELDS,
        'all' => $legacy, 'source' => 'remote', 'header' => '', 'trusted' => '',
    ];
    foreach ($config as $key => $default) {
        $config[$key] = $raw[PREFIX . $key] ?? $raw[$key] ?? $default;
    }
    return $config;
}

function endpoint() {
    $structure = get_option('permalink_structure');
    return $structure && strpos($structure, 'index.php') === false
        ? home_url('/' . SLUG)
        : add_query_arg('ipinfo-geolocation', '1', home_url('/'));
}

function output_script() {
    echo '<!--noptimize--><script data-cfasync="false" data-no-optimize="1" data-nowprocket src="'
        . esc_url(endpoint()) . '"></script><!--/noptimize-->' . "\n";
}

require_once __DIR__ . '/ipinfo-cache.php';

function activate() {
    update_option('ipinfo_geo_version', VERSION, false);
    purge();
}

register_activation_hook(__FILE__, __NAMESPACE__ . '\activate');
register_deactivation_hook(__FILE__, __NAMESPACE__ . '\purge');
add_action('update_option_' . OPTION, __NAMESPACE__ . '\purge');
add_action('add_option_' . OPTION, __NAMESPACE__ . '\purge');
add_action('admin_init', static function () {
    if (get_option('ipinfo_geo_version') !== VERSION && current_user_can('manage_options')) {
        activate();
    }
});

require_once __DIR__ . '/ipinfo-geolocation-request.php';
if (is_admin()) {
    require_once __DIR__ . '/ipinfo-geolocation-admin.php';
}

function boot() {
    $config = settings();
    if (!$config['enable']) {
        return;
    }
    $path = explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0];
    if (substr($path, -strlen(SLUG)) === SLUG || isset($_GET['ipinfo-geolocation'])) {
        $home = trailingslashit(wp_parse_url(home_url('/'), PHP_URL_PATH));
        if ($path === $home . SLUG || ($path === $home && ($_GET['ipinfo-geolocation'] ?? '') === '1')) {
            if (!defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }
            add_action('init', __NAMESPACE__ . '\serve', -10000);
        }
    }
    add_action('wp_head', __NAMESPACE__ . '\output_script', (int) $config['priority']);
    add_filter('autoptimize_filter_js_exclude', static function ($list) {
        return $list . ',ipinfo-geolocation';
    });
}
add_action('plugins_loaded', __NAMESPACE__ . '\boot');
