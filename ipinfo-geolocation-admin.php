<?php
namespace Zac\IPinfo;

defined('ABSPATH') || exit;

add_action('admin_menu', static function () {
    $page = add_options_page('IPinfo.io Geolocation', 'IPinfo.io Geolocation', 'manage_options',
        'ipinfo_geolocation_settings', __NAMESPACE__ . '\admin_page');
    add_action('load-' . $page, __NAMESPACE__ . '\handle_admin');
});

function clean_settings($input, $cfg) {
    foreach (['enable', 'anonymise', 'all'] as $toggle) {
        $cfg[$toggle] = !empty($input[$toggle]);
    }
    $token = trim((string) ($input['token'] ?? ''));
    if ($token !== '') {
        if (!preg_match('/^[a-zA-Z0-9._-]+$/D', $token)) {
            throw new \InvalidArgumentException('Check the token format.');
        }
        $cfg['token'] = $token;
    } elseif (isset($input['forget'])) {
        $cfg['token'] = '';
    }
    if ($cfg['enable'] && !$cfg['token']) {
        throw new \InvalidArgumentException('Enter an IPinfo token before enabling lookups.');
    }
    foreach (['timeout' => [500, 5000], 'days' => [1, 365], 'priority' => [-100000, 100000]] as $key => $limits) {
        $n = filter_var($input[$key] ?? null, FILTER_VALIDATE_INT);
        if ($n === false || $n < $limits[0] || $n > $limits[1]) {
            throw new \InvalidArgumentException('Check the range for ' . $key . '.');
        }
        $cfg[$key] = $n;
    }
    $cfg['fields'] = ['ip'];
    foreach (array_merge((array) ($input['fields'] ?? []), explode(',', $input['extra'] ?? '')) as $name) {
        $name = trim($name);
        if ($name === '') {
            continue;
        }
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', $name)
            || in_array($name, ['token', 'error', 'constructor', 'prototype'], true)) {
            throw new \InvalidArgumentException('Check the optional field names.');
        }
        $cfg['fields'][] = $name;
    }
    $cfg['fields'] = array_values(array_unique($cfg['fields']));
    $cfg['source'] = $input['source'] ?? 'remote';
    $cfg['trusted'] = trim($input['trusted'] ?? '');
    $cfg['header'] = trim($input['header'] ?? '');
    if (!in_array($cfg['source'], ['remote','xff','custom','cloudflare'], true)
        || ($cfg['source'] === 'custom' && !preg_match('/^[a-zA-Z][a-zA-Z0-9-]{0,63}$/D', $cfg['header']))) {
        throw new \InvalidArgumentException('Check the IP source and custom header.');
    }
    if ($cfg['source'] !== 'remote') {
        foreach (preg_split('/[\s,]+/', $cfg['trusted']) as $range) {
            if (!network($range)) {
                throw new \InvalidArgumentException('Enter trusted proxy addresses or CIDRs, one per line.');
            }
        }
    }
    return $cfg;
}

function handle_admin() {
    if (!current_user_can('manage_options') || !isset($_POST['ipinfo_action'])) {
        return;
    }
    check_admin_referer(OPTION);
    nocache_headers();
    if ($_POST['ipinfo_action'] === 'save') {
        try {
            $cfg = clean_settings(wp_unslash($_POST), settings());
            update_option(OPTION, $cfg, false);
            wp_safe_redirect(admin_url('options-general.php?page=ipinfo_geolocation_settings&saved=1'));
            exit;
        } catch (\InvalidArgumentException $e) {
            add_settings_error(OPTION, 'invalid', $e->getMessage());
        }
    }
}

function diagnostics($cfg, $action) {
    if ($action === 'usage') {
        [$code, $body] = api($cfg, 'me');
        $out = [];
        foreach (['requests', 'limit', 'limits'] as $key) {
            foreach (['day', 'month', 'daily', 'monthly', 'limit', 'remaining'] as $period) {
                $value = $body[$key][$period] ?? null;
                if (is_numeric($value)) {
                    $out[$key][$period] = (int) $value;
                }
            }
        }
        return ['HTTP' => $code, 'Account usage' => $out ?: 'Unavailable. See the IPinfo dashboard.'];
    }
    if (!in_array($action, ['one', 'three'], true)) {
        return [];
    }
    [$ip, $source] = visitor($cfg, $_SERVER);
    $out = ['Source' => $source, 'Lookup address' => $ip];
    if (!$ip || !$cfg['token']) {
        return $out + ['Error' => 'Check the address source and saved token.'];
    }
    $times = [];
    for ($i = 0; $i < ($action === 'three' ? 3 : 1); $i++) {
        [$code, $body, $ms] = api($cfg, $ip . '/json');
        $ok = valid_location($body);
        $out['Tests'][] = ['HTTP' => $code, 'ms' => $ms, 'valid' => (bool) $ok];
        if (!$ok) {
            break;
        }
        $times[] = $ms;
        unset($body['token']);
        $out['Response'] = $body;
        if (!make_cookie($cfg, select_fields($cfg, $body, $ip), time() + $cfg['days'] * DAY_IN_SECONDS)) {
            $out['Warning'] = 'Cookie too large. Select fewer fields or every view may need a lookup.';
        }
    }
    if ($times && count($times) === count($out['Tests'])) {
        $out['Suggested timeout (ms)'] = max(500, ceil(max($times) / 50) * 100);
    }
    return $out;
}

function admin_page() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $cfg = settings();
    $result = diagnostics($cfg, $_POST['ipinfo_action'] ?? '');
    $suggestion = $result['Suggested timeout (ms)'] ?? 0;
    ?>
    <div class="wrap">
    <h1>IPinfo.io Geolocation</h1>
    <?php settings_errors(OPTION); ?>
    <?php if (isset($_GET['saved'])) : ?><p>Settings saved.</p><?php endif; ?>
    <?php if ($cfg['all']) : ?><p><strong>Full payload enabled.</strong> Review which fields your integrations need.</p><?php endif; ?>
    <form method="post">
    <?php wp_nonce_field(OPTION); ?>
    <h2>General</h2>
    <p><label><input type="checkbox" name="enable" <?php checked($cfg['enable']); ?>> Enable geolocation</label></p>
    <p><label>API token <input type="password" autocomplete="new-password" name="token" placeholder="<?php echo $cfg['token'] ? 'Saved. Leave blank to keep.' : 'Required'; ?>"></label>
    <label><input type="checkbox" name="forget"> Remove saved token</label></p>
    <p><label>Head priority <input name="priority" type="number" min="-100000" max="100000" value="<?php echo (int) $cfg['priority']; ?>"></label></p>
    <p><label>Timeout in milliseconds <input id="geo-time" name="timeout" type="number" min="500" max="5000" value="<?php echo (int) $cfg['timeout']; ?>"></label> Longer waits can delay rendering.</p>
    <h2>Visitor address</h2>
    <p><label><input type="checkbox" name="anonymise" <?php checked($cfg['anonymise']); ?>> Anonymise before lookup (IPv4 /24, IPv6 /64)</label></p>
    <label>Source <select id="geo-source" name="source">
    <?php foreach (['remote'=>'Server (REMOTE_ADDR)', 'xff'=>'X-Forwarded-For', 'cloudflare'=>'Cloudflare', 'custom'=>'Custom header'] as $key=>$label) : ?>
        <option value="<?php echo esc_attr($key); ?>" <?php selected($cfg['source'], $key); ?>><?php echo esc_html($label); ?></option>
    <?php endforeach; ?>
    </select></label>
    <div id="geo-proxies">
    <p id="geo-custom"><label>Custom header <input name="header" value="<?php echo esc_attr($cfg['header']); ?>"></label></p>
    <p><label>Trusted proxy IPs or CIDRs, one per line<br><textarea name="trusted" rows="4" cols="45"><?php echo esc_textarea($cfg['trusted']); ?></textarea></label></p>
    Only trust proxies that overwrite client-supplied headers. Other peers use REMOTE_ADDR.
    </div>
    <h2>Cookie and window.geoip</h2>
    <p><label>Lifetime in days <input name="days" type="number" min="1" max="365" value="<?php echo (int) $cfg['days']; ?>"></label></p>
    <p><label><input id="geo-all" name="all" type="checkbox" <?php checked($cfg['all']); ?>> Keep all available location fields (legacy behaviour)</label></p>
    <div id="geo-fields">
    <?php foreach (KNOWN_FIELDS as $field) : ?>
        <label><input type="checkbox" name="fields[]" value="<?php echo esc_attr($field); ?>" <?php checked(in_array($field, $cfg['fields'], true)); disabled($field, 'ip'); ?>><?php echo esc_html($field); ?></label>
    <?php endforeach; ?>
    <p><label>Additional top-level fields, comma separated <input class="regular-text" name="extra" value="<?php echo esc_attr(implode(', ', array_diff($cfg['fields'], KNOWN_FIELDS))); ?>"></label></p>
    IP is required. Include country and region when used for regional consent.
    </div>
    <p>Changing settings invalidates existing cookies and may temporarily increase API usage.</p>
    <button class="button button-primary" name="ipinfo_action" value="save">Save changes</button>
    </form>
    <h2>Diagnostics</h2>
    <p>Use saved settings and your current address. Tests bypass the cookie and consume API requests. Usage covers the account.</p>
    <form method="post"><?php wp_nonce_field(OPTION); ?>
    <button class="button" name="ipinfo_action" value="one">Test once</button>
    <button class="button" name="ipinfo_action" value="three">Test 3 times</button>
    <button class="button" name="ipinfo_action" value="usage">Check usage</button>
    <a href="https://ipinfo.io/account">IPinfo dashboard</a></form>
    <?php if ($result) : ?>
        <pre style="white-space:pre-wrap;overflow-wrap:anywhere"><?php echo esc_html(wp_json_encode($result, JSON_PRETTY_PRINT)); ?></pre>
    <?php endif; ?>
    <?php if ($suggestion > 2000) : ?><p>Slow response. A timeout above two seconds can noticeably delay rendering.</p><?php endif; ?>
    <?php if ($suggestion && $suggestion <= 5000) : ?>
        <button type="button" class="button" id="geo-use" data-ms="<?php echo (int) $suggestion; ?>">Use suggestion and review before saving</button>
    <?php endif; ?>
    </div>
    <script>
    (function(){
        var el = function(id){ return document.getElementById('geo-' + id); };
        function refresh(){
            el('proxies').hidden = el('source').value === 'remote';
            el('custom').hidden = el('source').value !== 'custom';
            el('fields').hidden = el('all').checked;
        }
        el('source').onchange = el('all').onchange = refresh;
        refresh();
        if (el('use')) el('use').onclick = function(){
            el('time').value = this.dataset.ms;
            el('time').focus();
        };
    }());
    </script>
    <?php
}
