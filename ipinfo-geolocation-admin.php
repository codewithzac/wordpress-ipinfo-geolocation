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
    wp_enqueue_style("ipinfo-admin", plugins_url("ipinfo-admin.css", __FILE__), [], filemtime(__DIR__ . "/ipinfo-admin.css"));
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

function cache_guides() {
    return [
        'autoptimize' => ['Autoptimize', 'Check JavaScript optimisation, aggregation and deferral.'],
        'wp-super-cache' => ['WP Super Cache', 'Check rejected URL strings and the GET parameter rule.'],
        'litespeed-cache' => ['LiteSpeed Cache', 'Check URI exclusions and JavaScript delay and defer lists.'],
        'wp-rocket' => ['WP Rocket', 'Check Never Cache URLs and JavaScript optimisation exclusions.'],
        'w3-total-cache' => ['W3 Total Cache', 'Check rejected pages and JavaScript minification exclusions.'],
        'wp-fastest-cache' => ['WP Fastest Cache', 'Check Exclude Page and JavaScript rules.'],
        'sg-cachepress' => ['SiteGround Speed Optimizer', 'Check dynamic caching, file caching and frontend optimisation.'],
        'breeze' => ['Breeze', 'Check Never Cache URLs, JavaScript exclusions and Varnish.'],
        'flying-press' => ['FlyingPress', 'Check page exclusions and delayed scripts.'],
        'wp-hummingbird' => ['Hummingbird', 'Check page caching and Asset Optimization.'],
    ];
}

function active_caches() {
    $paths = (array) get_option('active_plugins', []);
    if (is_multisite()) {
        $paths = array_merge($paths, array_keys((array) get_site_option('active_sitewide_plugins', [])));
    }
    $aliases = ['hummingbird-performance' => 'wp-hummingbird', 'flyingpress' => 'flying-press'];
    $active = [];
    foreach ($paths as $path) {
        $slug = dirname($path);
        $active[$aliases[$slug] ?? $slug] = true;
    }
    return array_intersect_key(cache_guides(), $active);
}

function cache_panel($enabled) {
    $active = active_caches();
    $guide = 'https://github.com/codewithzac/wordpress-ipinfo-geolocation/blob/main/CACHE.md';
    ?>
    <section id="geo-cache" tabindex="-1">
        <h2>Cache compatibility</h2>
        <p><?php echo $enabled ? 'Keep this address out of shared caches. The script must run before dependent scripts.' : 'Geolocation is disabled. Check exclusions before enabling it.'; ?></p>
        <code class="geo-endpoint"><?php echo esc_html(endpoint()); ?></code>
        <?php if (!$active) : ?>
            <p>No recognised page caching or optimisation plugins detected.</p>
        <?php endif; ?>
        <?php foreach ($active as $slug => [$name, $hint]) : ?>
            <div class="geo-row">
                <strong><?php echo esc_html($name); ?></strong>
                <div>
                    <?php if ($slug === 'autoptimize') : ?>
                        <?php if (!$enabled) : ?>
                            <strong>Exclusion inactive while geolocation is disabled.</strong>
                        <?php elseif (false !== has_filter('autoptimize_filter_js_exclude', __NAMESPACE__ . '\exclude_geoip')) : ?>
                            <strong>JavaScript exclusion filter registered.</strong>
                        <?php else : ?>
                            <strong>JavaScript exclusion filter missing. Check exclusions manually.</strong>
                        <?php endif; ?>
                    <?php endif; ?>
                    <p class="description"><?php echo esc_html($hint); ?></p>
                    <a href="<?php echo esc_url($guide . '#' . $slug); ?>" target="_blank" rel="noopener noreferrer">Check <?php echo esc_html($name); ?> exclusions (new tab)</a>
                </div>
            </div>
        <?php endforeach; ?>
        <p class="description">Detection covers active plugins in standard folders. It cannot verify the delivered script, hosting caches or CDNs.
            <a href="<?php echo esc_url($guide . '#staging-acceptance'); ?>" target="_blank" rel="noopener noreferrer">Verify in your browser (new tab)</a>
        </p>
    </section>
    <?php
}

function admin_page() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $cfg = settings();
    $result = diagnostics($cfg, $_POST['ipinfo_action'] ?? '');
    $suggestion = $result['Suggested timeout (ms)'] ?? 0;
    ?>
    <div class="wrap ipinfo-admin">
        <h1>IPinfo.io Geolocation</h1>
        <hr class="wp-header-end">
        <?php settings_errors(OPTION); ?>
        <?php if (isset($_GET['saved'])) : ?>
            <div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
        <?php endif; ?>
        <nav aria-label="Geolocation settings">
            <a href="#geo-general">General</a>
            <a href="#geo-address">Visitor IP</a>
            <a href="#geo-cookie">Cookie &amp; fields</a>
            <a href="#geo-diagnostics">Diagnostics</a>
            <a href="#geo-cache">Cache compatibility</a>
        </nav>
        <form method="post" action="#">
            <?php wp_nonce_field(OPTION); ?>
            <section id="geo-general" tabindex="-1">
                <h2>General</h2>
                <div class="geo-row">
                    <strong>Geolocation</strong>
                    <label><input type="checkbox" name="enable" <?php checked($cfg['enable']); ?>> Enable IPinfo lookups</label>
                </div>
                <div class="geo-row">
                    <label for="geo-token">API token</label>
                    <div>
                        <input id="geo-token" class="regular-text" type="password" autocomplete="new-password" name="token" placeholder="<?php echo $cfg['token'] ? '********' : ''; ?>" aria-describedby="geo-token-help">
                        <p class="description" id="geo-token-help"><?php echo $cfg['token'] ? 'Token saved. Check the Remove saved token box to remove, or enter a new token to update.' : 'Enter your IPinfo token to enable lookups.'; ?></p>
                        <label><input type="checkbox" name="forget"> Remove saved token</label>
                    </div>
                </div>
                <div class="geo-row">
                    <label for="geo-time">Request timeout</label>
                    <div>
                        <input id="geo-time" name="timeout" type="number" min="500" max="5000" value="<?php echo (int) $cfg['timeout']; ?>" aria-describedby="geo-time-help"> ms
                        <p id="geo-time-help" class="description">500–5,000 ms. Longer waits can delay rendering. <a href="#geo-diagnostics">Test the connection</a></p>
                    </div>
                </div>
                <div class="geo-row">
                    <label for="geo-priority">Head priority</label>
                    <div>
                        <input id="geo-priority" name="priority" type="number" min="-100000" max="100000" value="<?php echo (int) $cfg['priority']; ?>">
                        <p class="description">Lower numbers load the script earlier in <code>wp_head</code>.</p>
                    </div>
                </div>
            </section>
            <section id="geo-address" tabindex="-1">
                <h2>Visitor IP</h2>
                <div class="geo-row">
                    <label for="geo-source">Address source</label>
                    <select id="geo-source" name="source">
                        <?php foreach (['remote'=>'Server (REMOTE_ADDR)', 'xff'=>'X-Forwarded-For', 'cloudflare'=>'Cloudflare', 'custom'=>'Custom header'] as $key=>$label) : ?>
                            <option value="<?php echo esc_attr($key); ?>" <?php selected($cfg['source'], $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div id="geo-proxies">
                    <div id="geo-custom" class="geo-row">
                        <label for="geo-header">Custom header</label>
                        <input id="geo-header" name="header" value="<?php echo esc_attr($cfg['header']); ?>">
                    </div>
                    <div class="geo-row">
                        <label for="geo-networks">Trusted proxies</label>
                        <div>
                            <textarea id="geo-networks" name="trusted" rows="4" cols="45"><?php echo esc_textarea($cfg['trusted']); ?></textarea>
                            <p class="description">Enter one IP or CIDR per line. Only trust proxies that overwrite client-supplied headers. Other peers use REMOTE_ADDR.</p>
                        </div>
                    </div>
                </div>
                <div class="geo-row">
                    <strong>Privacy</strong>
                    <div>
                        <label><input type="checkbox" name="anonymise" <?php checked($cfg['anonymise']); ?>> Anonymise the IP before lookup</label>
                        <p class="description">Masks IPv4 to /24 and IPv6 to /64.</p>
                    </div>
                </div>
            </section>
            <section id="geo-cookie" tabindex="-1">
                <h2>Cookie &amp; fields</h2>
                <div class="geo-row">
                    <label for="geo-days">Cookie lifetime</label>
                    <div><input id="geo-days" name="days" type="number" min="1" max="365" value="<?php echo (int) $cfg['days']; ?>"> days (1–365)</div>
                </div>
                <div class="geo-row">
                    <strong>Location data</strong>
                    <div>
                        <label><input id="geo-all" name="all" type="checkbox" <?php checked($cfg['all']); ?>> Keep all available fields (legacy behaviour)</label>
                        <p class="description">Clear this option to choose what the cookie stores and <code>window.geoip</code> exposes.</p>
                    </div>
                </div>
                <div id="geo-fields">
                    <div class="geo-row">
                        <strong id="geo-select-label">Selected fields</strong>
                        <div>
                            <div class="geo-grid" role="group" aria-labelledby="geo-select-label">
                                <?php foreach (KNOWN_FIELDS as $field) : ?>
                                    <label><input type="checkbox" name="fields[]" value="<?php echo esc_attr($field); ?>" <?php if ($field === 'ip') : ?>checked disabled<?php else : ?><?php checked(in_array($field, $cfg['fields'], true)); ?><?php endif; ?>> <?php echo esc_html($field); ?></label>
                                <?php endforeach; ?>
                            </div>
                            <p class="description">IP is required. Include country and region for regional consent.</p>
                        </div>
                    </div>
                    <div class="geo-row">
                        <label for="geo-extra">Additional fields</label>
                        <div>
                            <input id="geo-extra" class="regular-text" name="extra" value="<?php echo esc_attr(implode(', ', array_diff($cfg['fields'], KNOWN_FIELDS))); ?>">
                            <p class="description">Separate top-level field names with commas.</p>
                        </div>
                    </div>
                </div>
            </section>
            <div class="geo-actions">
                <button class="button button-primary" name="ipinfo_action" value="save">Save changes</button>
                <span>Changing settings invalidates existing cookies and may temporarily increase API usage.</span>
            </div>
        </form>
        <section id="geo-diagnostics" tabindex="-1">
            <h2>Diagnostics</h2>
            <p>Tests use your saved settings and current address. Each test bypasses the cookie and consumes one API request. Usage covers the whole account.</p>
            <form method="post" action="#geo-diagnostics" class="geo-actions">
                <?php wp_nonce_field(OPTION); ?>
                <button class="button" name="ipinfo_action" value="one">Test once</button>
                <button class="button" name="ipinfo_action" value="three">Test 3 times</button>
                <button class="button" name="ipinfo_action" value="usage">Check usage</button>
                <a href="https://ipinfo.io/account">IPinfo dashboard</a>
            </form>
            <?php if ($result) : ?>
                <?php if (isset($result['Source'])) : ?>
                    <p>Lookup address <code><?php echo esc_html($result['Lookup address'] ?: 'Unavailable'); ?></code> via <?php echo esc_html($result['Source']); ?></p>
                <?php endif; ?>
                <?php if (!empty($result['Tests'])) : ?>
                    <table class="widefat striped" aria-label="Connection results">
                        <thead><tr><th scope="col">Test</th><th scope="col">HTTP</th><th scope="col">Time</th><th scope="col">Result</th></tr></thead>
                        <tbody>
                        <?php foreach ($result['Tests'] as $i => $test) : ?>
                            <tr><th scope="row"><?php echo (int) $i + 1; ?></th>
                                <td><?php echo $test['HTTP'] ? (int) $test['HTTP'] : '—'; ?></td>
                                <td><?php echo (int) $test['ms']; ?> ms</td>
                                <td><?php echo $test['valid'] ? 'Valid' : 'Failed'; ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
                <?php if (isset($result['Account usage'])) : ?>
                    <p>Account usage · HTTP <?php echo (int) $result['HTTP']; ?></p>
                    <?php if (is_array($result['Account usage'])) : ?>
                        <?php foreach ($result['Account usage'] as $category => $counters) : ?>
                            <?php foreach ($counters as $name => $count) : ?>
                                <div class="geo-row"><strong><?php echo esc_html(ucfirst($category) . ' · ' . $name); ?></strong><?php echo esc_html(number_format_i18n($count)); ?></div>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    <?php else : ?>
                        <p><?php echo esc_html($result['Account usage']); ?></p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php foreach (['Error', 'Warning'] as $key) : ?>
                    <?php if (isset($result[$key])) : ?><p role="alert"><strong><?php echo esc_html($result[$key]); ?></strong></p><?php endif; ?>
                <?php endforeach; ?>
                <?php if ($suggestion) : ?>
                    <p>Suggested timeout <strong><?php echo (int) $suggestion; ?> ms</strong></p>
                    <?php if ($suggestion > 2000) : ?><p>A timeout above two seconds can noticeably delay rendering.</p><?php endif; ?>
                    <?php if ($suggestion <= 5000) : ?>
                        <button type="button" class="button" id="geo-use" data-ms="<?php echo (int) $suggestion; ?>">Use suggestion and review before saving</button>
                    <?php endif; ?>
                <?php endif; ?>
                <details><summary>View full diagnostic result</summary><pre><?php echo esc_html(wp_json_encode($result, JSON_PRETTY_PRINT)); ?></pre></details>
            <?php endif; ?>
        </section>
        <?php cache_panel($cfg['enable']); ?>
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
