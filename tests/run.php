<?php
// Standalone regression checks. Run with php tests/run.php.
if (PHP_SAPI !== 'cli' && !defined('IPINFO_TEST_WASM')) exit;
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);
use function Zac\IPinfo\{settings,visitor,trusted,cached,make_cookie,resolve,permitted,diagnostics,clean_settings,endpoint,boot,output_script};
$raw = $hooks = [];
$pretty = true;
$calls = $checks = 0;
function check($ok, $label) {
    global $checks;
    if (!$ok) throw new Exception($label);
    $checks++;
}
function add_action($name, $fn, $priority = 10) { $GLOBALS['hooks'][$name] = [$fn, $priority]; }
function add_filter($name,$fn) { $GLOBALS['filters'][$name] = $fn; }
function has_filter($name,$fn) { return ($GLOBALS['filters'][$name] ?? null) === $fn ? 10 : false; }
function do_action($name) { if ($name === 'ipinfo_geolocation_purge') $GLOBALS['purges']++; }
function is_multisite() { return !empty($GLOBALS['network_plugins']); }
function get_site_option($name,$default) { return $GLOBALS['network_plugins'] ?? $default; }
function esc_html($s) { return htmlspecialchars($s); }
function register_activation_hook(...$args) {}
function register_deactivation_hook(...$args) {}
function is_admin() { return true; }
function is_ssl() { return true; }
function home_url($path = '') { return 'https://example.org/site' . $path; }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function trailingslashit($s) { return rtrim($s,'/') . '/'; }
function esc_url($s) { return $s; }
function add_query_arg($k, $v, $url) { return "$url?$k=$v"; }
function get_option($key, $default = false) { if ($key === 'active_plugins') return $GLOBALS['active'] ?? [];
    return $key === 'permalink_structure' ? $GLOBALS['pretty'] : $GLOBALS['raw']; }
function get_current_blog_id() { return 1; }
function wp_salt($key) { return 'test-only'; }
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
function wp_unslash($s) { return stripslashes($s); }
function wp_remote_get($url, $args) {
    $GLOBALS['calls']++;
    check(strpos($url, 'test-secret') === false && !$args['redirection'], 'secret or redirect');
    return $GLOBALS['response'];
}
function wp_remote_retrieve_response_code($r) { return $r[0]; }
function wp_remote_retrieve_body($r) { return $r[1]; }
require dirname(__DIR__) . '/ipinfo-geolocation.php';
if (defined('IPINFO_SERVE_TEST')) {
    $raw = ['schema'=>2, 'enable'=>true, 'token'=>'test-secret'];
    $response = [200,'{"country":"AU","region":"Victoria","city":"Melbourne"}'];
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    $_SERVER['REQUEST_URI'] = '/site/ipinfo-geolocation/resolve/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['HTTP_SEC_FETCH_SITE'] = IPINFO_SERVE_TEST;
    if (defined('IPINFO_COOKIE')) {
        $_COOKIE['geoip'] = addslashes(urldecode(IPINFO_COOKIE));
        $response = [500,''];
    }
    boot();
    call_user_func($hooks['init'][0]);
    exit;
}
function nocache_headers() {}
function status_header($status) { http_response_code($status); }
$cfg = settings();
check(!$cfg['enable'] && !$cfg['all'] && $cfg['days'] === 90, 'fresh');
$raw = ['schema' => 2, 'days' => 30];
check(settings()['days'] === 30, 'saved lifetime');
$raw = ['ipinfo_geolocation_enable'=>'1','ipinfo_geolocation_priority'=>'-999','ipinfo_geolocation_token'=>'test-secret'];
check(settings()['all'] && settings()['days'] === 365 && !settings()['anonymise'], 'upgrade');
$_SERVER['REQUEST_URI'] = '/site/ipinfo-geolocation/resolve/';
boot();
check(isset($hooks['init']) && $hooks['wp_head'][1] === -999, 'pretty path and priority');
ob_start();
output_script();
$html = ob_get_clean();
check(strpos($html, 'https://example.org/site/ipinfo-geolocation/resolve/') !== false && strpos($html, 'window.geoip') === false, 'static markup');
$pretty = false;
unset($hooks['init']);
$_SERVER['REQUEST_URI'] = '/site/?ipinfo-geolocation=1';
$_GET['ipinfo-geolocation'] = '1';
boot();
check(isset($hooks['init']) && endpoint() === 'https://example.org/site/?ipinfo-geolocation=1', 'plain path');
$cfg['token'] = 'test-secret';
foreach (['203.0.113.9'=>'203.0.113.0', '::ffff:203.0.113.9'=>'203.0.113.0','2001:db8:3:4:5::7'=>'2001:db8:3:4::','bad'=>''] as $addr=>$want) {
    check(visitor($cfg, ['REMOTE_ADDR'=>$addr])[0] === $want, $addr);
}
check(trusted('2001:db8::1','2001:db8::/33') && !trusted('2001:db8:8000::','2001:db8::/33'), 'partial bits');
$proxy = array_replace($cfg,['source'=>'xff','trusted'=>'192.0.2.0/24']);
$server = ['REMOTE_ADDR'=>'192.0.2.1','HTTP_X_FORWARDED_FOR'=>'1.1.1.1, 203.0.113.12, 192.0.2.2'];
check(visitor($proxy,$server)[0] === '203.0.113.0','proxy chain');
$server['REMOTE_ADDR'] = '198.51.100.3';
check(visitor($proxy,$server)[0] === '198.51.100.0','untrusted');
$input = ['priority'=>'-1000','timeout'=>'800','days'=>'90','fields'=>['city'],'extra'=>'asn'];
check(clean_settings($input + ['token'=>''], $cfg)['token'] === 'test-secret', 'empty token preserves secret');
check(clean_settings($input + ['token'=>'new-token'], $cfg)['token'] === 'new-token', 'replace secret');
check(clean_settings($input + ['forget'=>'on'], $cfg)['token'] === '', 'remove secret when disabled');
check(clean_settings(array_diff_key($input, ['fields'=>1,'extra'=>1]), $cfg)['fields'] === ['ip'], 'disabled IP stays selected');
try {
    clean_settings($input + ['token'=>'********'], $cfg);
    check(false, 'accepted placeholder');
} catch (InvalidArgumentException $e) { check(true, 'placeholder rejected'); }
check(clean_settings($input,$cfg)['fields'] === ['ip','city','asn'], 'field selection');
try {
    clean_settings($input + ['source'=>'xff','trusted'=>'0.0.0.0/0'],$cfg);
    check(false,'unbounded proxy');
} catch (InvalidArgumentException $e) { check(true,'proxy rejected'); }
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$response = [200,'{"country":"AU","region":"Victoria","city":"Melbourne"}'];
$data = resolve($cfg);
check(!isset($data['city']) && $data['ip'] === '203.0.113.0' && $data['country'] === 'AU','filtered result');
$ip = $data['ip'];
$value = make_cookie($cfg,$data,time()+3600);
$_COOKIE['geoip'] = addslashes($value);
check(resolve($cfg) === $data && $calls === 1,'cookie hit');
foreach (['{}',str_replace('Victoria','Ohio',$value),make_cookie($cfg,$data,time()-10)] as $bad) {
    check(cached($cfg,$bad,$ip) === null,'invalid cookie');
}
check(!cached($cfg,$value,'198.51.100.0'),'IP change');
check(!cached(array_replace($cfg,['days'=>3]),$value,$ip),'config change');
check(!make_cookie($cfg,['city'=>str_repeat('a',4000)],time()+300),'oversized');
unset($_COOKIE['geoip']);
foreach ([[429,'{}'],[0,''],[200,'null'],[200,'{"country":[]}'],[200,'{"bogon":true}']] as $response) {
    check(resolve($cfg) === ['country'=>'XX'],'failure');
}
$response = [200,'{"country":"AU"}'];
check(diagnostics($cfg,'three')['Suggested timeout (ms)'] >= 500,'timing');
$response = [200,'{"token":"test-secret","requests":{"limit":50000,"month":45}}'];
$usage = diagnostics($cfg,'usage');
check($usage['Account usage']['requests']['limit'] === 50000 && !strpos(json_encode($usage),'test-secret'),'usage');
$get = ['REQUEST_METHOD'=>'GET'];
check(permitted($get) && !permitted($get+['HTTP_SEC_FETCH_SITE'=>'cross-site']) && !permitted(['REQUEST_METHOD'=>'POST']),'request policy');
$legacy = ['ipinfo_geolocation_enable'=>'1','ipinfo_geolocation_priority'=>'-1000'];
$enabled = ['schema'=>2,'enable'=>true,'priority'=>-1000];
$off = ['schema'=>2,'enable'=>false];
$purges = 0;
$hooks['add_option_ipinfo_geolocation_settings'][0]('ipinfo_geolocation_settings', $off);
$change = $hooks['update_option_ipinfo_geolocation_settings'][0];
$change($off, $off + ['priority'=>4]);
$change($legacy, $enabled);
$change($enabled, $enabled + ['days'=>12,'source'=>'xff','token'=>'changed','timeout'=>600,'fields'=>['ip']]);
check($purges === 0, 'no irrelevant purges');
$hooks['add_option_ipinfo_geolocation_settings'][0]('ipinfo_geolocation_settings', $enabled);
$change($enabled, array_replace($enabled,['priority'=>0]));
$change($enabled, $off);
$change($off, $enabled);
check($purges === 4, 'first enable, priority and both toggles');
check(Zac\IPinfo\MARKUP_REVISION === '0.2.0', 'same markup as previous release');
$active = ['autoptimize/autoptimize.php','unrelated/plugin.php'];
$network_plugins = ['wp-super-cache/wp-cache.php'=>1,'autoptimize/autoptimize.php'=>1];
check(array_keys(Zac\IPinfo\active_caches()) === ['autoptimize','wp-super-cache'], 'network plugin detection');
function panel($enabled) {
    ob_start();
    Zac\IPinfo\cache_panel($enabled);
    return ob_get_clean();
}
check(strpos(panel(true),'filter registered') !== false,'our Autoptimize filter registered');
check(strpos(panel(false),'Exclusion inactive') !== false,'disabled plugin');
$filters['autoptimize_filter_js_exclude'] = 'some_other_callback';
check(strpos(panel(true),'filter missing') !== false,'foreign callback');
$active = $network_plugins = [];
check(strpos(panel(true),'No recognised') !== false,'no recognised plugins');
echo "$checks checks passed\n";
