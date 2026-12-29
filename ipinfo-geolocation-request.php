<?php
namespace Zac\IPinfo;

defined('ABSPATH') || exit;

function network($range) {
    $parts = explode('/', trim($range), 2);
    $base = @inet_pton($parts[0]);
    $length = strlen((string) $base) * 8;
    $bits = $parts[1] ?? (string) $length;
    if (!$base || !ctype_digit($bits) || $bits < 1 || $bits > $length) {
        return false;
    }
    return [$base, (int) $bits];
}

function trusted($ip, $ranges) {
    $bytes = @inet_pton($ip);
    if (!$bytes) {
        return false;
    }
    foreach (preg_split('/[\s,]+/', trim($ranges)) as $range) {
        $block = network($range);
        if (!$block || strlen($bytes) !== strlen($block[0])) {
            continue;
        }
        [$base, $bits] = $block;
        $whole = intdiv($bits, 8);
        $extra = $bits % 8;
        if (substr($bytes, 0, $whole) === substr($base, 0, $whole)
            && (!$extra || ((ord($bytes[$whole]) ^ ord($base[$whole])) >> (8 - $extra)) === 0)) {
            return true;
        }
    }
    return false;
}

function visitor($cfg, $server) {
    $ip = $server['REMOTE_ADDR'] ?? '';
    $source = 'REMOTE_ADDR';
    if ($cfg['source'] !== 'remote' && trusted($ip, $cfg['trusted'])) {
        $headers = ['cloudflare' => 'CF-Connecting-IP', 'xff' => 'X-Forwarded-For', 'custom' => $cfg['header']];
        $source = $headers[$cfg['source']];
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $source));
        $hops = explode(',', $server[$key] ?? '');
        if ($cfg['source'] !== 'xff' && count($hops) !== 1) {
            return ['', $source];
        }
        do {
            $ip = trim(array_pop($hops));
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                return ['', $source];
            }
        } while ($hops && trusted($ip, $cfg['trusted']));
    }
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return ['', $source];
    }
    $bytes = inet_pton($ip);
    if (substr($bytes, 0, 12) === str_repeat(chr(0), 10) . "\xff\xff") {
        $bytes = substr($bytes, 12);
    }
    if ($cfg['anonymise']) {
        $n = strlen($bytes) === 4 ? 1 : 8;
        $bytes = substr($bytes, 0, -$n) . str_repeat(chr(0), $n);
    }
    return [inet_ntop($bytes), $source];
}

// Keep the API token out of request URLs and disallow redirects.
function api($cfg, $path) {
    if (!$cfg['token']) {
        return [0, [], 0];
    }
    $start = microtime(true);
    $response = wp_remote_get('https://ipinfo.io/' . $path, [
        'headers' => ['Authorization' => 'Bearer ' . $cfg['token'], 'Accept' => 'application/json'],
        'timeout' => $cfg['timeout'] / 1000, 'redirection' => 0, 'limit_response_size' => 65536,
    ]);
    $ms = (int) ceil((microtime(true) - $start) * 1000);
    $status = (int) wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);
    return [$status, $status === 200 && is_array($body) ? $body : [], $ms];
}

function valid_location($data) {
    return isset($data['country']) && is_string($data['country'])
        && preg_match('/^[A-Z]{2}$/D', $data['country']) && $data['country'] !== 'XX';
}

function select_fields($cfg, $data, $ip) {
    $data['ip'] = $ip;
    unset($data['token'], $data['error']);
    return $cfg['all'] ? $data : array_intersect_key($data, array_flip($cfg['fields']));
}

function signature($cfg, $json) {
    return hash_hmac('sha256', 'ipinfo-v2|' . get_current_blog_id() . '|' . wp_json_encode($cfg) . '|' . $json, wp_salt('auth'));
}

function make_cookie($cfg, $data, $expires) {
    $json = wp_json_encode(['v' => 2, 'exp' => $expires, 'data' => $data]);
    if (!$json) {
        return '';
    }
    $value = signature($cfg, $json) . '.' . $json;
    return strlen(urlencode($value)) <= 3600 ? $value : '';
}

function cached($cfg, $value, $ip) {
    if (!is_string($value) || strlen($value) > 3600 || substr($value, 64, 1) !== '.') {
        return null;
    }
    $json = substr($value, 65);
    if (!hash_equals(signature($cfg, $json), substr($value, 0, 64))) {
        return null;
    }
    $cookie = json_decode($json, true);
    if (($cookie['v'] ?? 0) !== 2 || ($cookie['exp'] ?? 0) <= time()
        || ($cookie['data']['ip'] ?? '') !== $ip) {
        return null;
    }
    return $cookie['data'];
}

function resolve($cfg) {
    [$ip] = visitor($cfg, $_SERVER);
    $unknown = ['country' => 'XX'];
    if (!$ip || !$cfg['token']) {
        return $unknown;
    }
    $hit = cached($cfg, wp_unslash($_COOKIE['geoip'] ?? ''), $ip);
    if ($hit !== null) {
        return $hit;
    }
    [, $data] = api($cfg, $ip . '/json');
    if (!valid_location($data)) {
        return $unknown;
    }
    $data = select_fields($cfg, $data, $ip);
    $expiry = time() + $cfg['days'] * DAY_IN_SECONDS;
    $value = make_cookie($cfg, $data, $expiry);
    if ($value && !headers_sent()) {
        $opts = ['path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'];
        // Expire the old domain cookie before setting its host-only replacement.
        if (isset($_COOKIE['geoip'])) {
            setcookie('geoip', '', $opts + ['domain' => wp_parse_url(home_url(), PHP_URL_HOST), 'expires' => 1]);
        }
        setcookie('geoip', $value, $opts + ['expires' => $expiry]);
    }
    return $data;
}

function permitted($server) {
    return ($server['REQUEST_METHOD'] ?? '') === 'GET'
        && ($server['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') === 'same-origin'
        && ($server['HTTP_SEC_FETCH_DEST'] ?? 'script') === 'script';
}

function serve() {
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    header('Content-Type: application/javascript; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cross-Origin-Resource-Policy: same-origin');
    header_remove('Access-Control-Allow-Origin');
    if (!permitted($_SERVER)) {
        status_header(($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' ? 403 : 405);
        exit;
    }
    ob_start();
    try {
        $json = wp_json_encode(resolve(settings()), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    } catch (\Throwable $e) {
        $json = false;
    }
    ob_end_clean();
    echo 'window.geoip = ' . ($json ?: '{"country":"XX"}') . ';';
    exit;
}
