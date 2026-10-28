<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Tools › Not found (404): every front-end "page not found", so old links can
 * be redirected (Yoast Premium › Redirects).
 *
 * One row per address + referrer + visitor class (bot / human) in
 * {prefix}gps_404_log, written with a single INSERT … ON DUPLICATE KEY UPDATE
 * (hits + 1, last seen). Admin, AJAX, REST, cron and CLI requests and static
 * files (scripts, styles, images, fonts) are not recorded. A daily cron keeps
 * 90 days and at most the 2,000 most recently seen rows.
 */
class Not_Found_Log {

    const TABLE     = 'gps_404_log';
    const PAGE      = 'gps-404-log';
    const CRON      = 'gpsc_404_prune';
    const CLEAR     = 'gps_404_clear';
    const MAX_ROWS  = 2000;
    const MAX_DAYS  = 90;
    const MAX_LEN   = 300;
    const LIST_ROWS = 200;

    /** Static files: a missing one is not a page (themes, scanners, old builds). */
    const ASSET_RE = '/\.(?:js|mjs|css|map|png|jpe?g|gif|svg|webp|avif|ico|bmp|woff2?|ttf|otf|eot)$/i';

    /** User agents counted as bots (crawlers, monitors, scripts, scanners). */
    const BOT_RE = '/bot|crawl|spider|slurp|archiver|facebookexternalhit|embedly|preview|curl|wget|python|httpclient|http_request|java\/|go-http|okhttp|axios|node-fetch|libwww|scrapy|headless|phantom|lighthouse|pingdom|uptime|monitor|scan|nikto|sqlmap|zgrab|masscan|semrush|ahrefs|mj12|petal|bytespider|gptbot|claude|perplexity|feedfetcher|validator/i';

    public static function init() {
        add_action('template_redirect', [__CLASS__, 'record'], 99); // after redirect_canonical / redirect plugins
        add_action('init', [__CLASS__, 'schedule']);
        add_action(self::CRON, [__CLASS__, 'prune']);
        add_action('admin_menu', [__CLASS__, 'menu'], 40);
        add_action('admin_post_' . self::CLEAR, [__CLASS__, 'handle_clear']);
    }

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public static function schedule() {
        if (!wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON);
        }
    }

    /* ============================================================
     * Recording
     * ============================================================ */

    /** Text cut to the column size without splitting a UTF-8 character. */
    protected static function cut($text) {
        $text = preg_replace('/[\x00-\x1F\x7F]+/', '', (string) $text);
        if (strlen($text) <= self::MAX_LEN) {
            return $text;
        }
        return function_exists('mb_strcut') ? mb_strcut($text, 0, self::MAX_LEN, 'UTF-8') : substr($text, 0, self::MAX_LEN);
    }

    /** Query parameters whose values are never stored (reset links, tokens, emails). */
    const SENSITIVE_RE = '/^(?:key|token|login|email|e-mail|mail|user|username|pwd|pass|password|code|otp|nonce|_wpnonce|hash|sig|signature|auth|session|sid|access_token|api_?key|secret|order_key|order|rp_key)$/i';

    /** Path + query with the values of sensitive parameters replaced by "x". */
    public static function redact($uri) {
        $uri = (string) $uri;
        $uri = strtok($uri, '#');
        $pos = strpos((string) $uri, '?');
        if (false === $pos) {
            return (string) $uri;
        }
        $pairs = explode('&', substr($uri, $pos + 1));
        foreach ($pairs as $i => $pair) {
            $kv  = explode('=', $pair, 2);
            $key = strtolower(rawurldecode(str_replace('+', ' ', $kv[0])));
            if (preg_match(self::SENSITIVE_RE, $key) || (isset($kv[1]) && false !== strpos(rawurldecode($kv[1]), '@'))) {
                $pairs[$i] = $kv[0] . '=x';
            }
        }
        return substr($uri, 0, $pos) . '?' . implode('&', $pairs);
    }

    /** Is this request one we never record? $uri = path + query. */
    public static function skip($uri) {
        if (is_admin() || wp_doing_ajax() || wp_doing_cron()
            || (defined('REST_REQUEST') && REST_REQUEST)
            || (defined('WP_CLI') && WP_CLI)
            || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) {
            return true;
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return true;
        }
        if (isset($_GET[Not_Found_Page::QUERY_ARG])) {
            return true; // the Settings preview
        }
        $path = (string) strtok((string) $uri, '?#');
        if ('' === $path || preg_match(self::ASSET_RE, $path)) {
            return true;
        }
        return (bool) apply_filters('gpsc_404_log_skip', false, $uri);
    }

    /** 1 for crawlers, monitors, scripts and empty user agents, else 0. */
    public static function is_bot($ua) {
        $ua = trim((string) $ua);
        return ('' === $ua || preg_match(self::BOT_RE, $ua)) ? 1 : 0;
    }

    /** "host/path" of a referrer URL ('' when none). */
    public static function referrer($url) {
        $url = trim((string) $url);
        if ('' === $url) {
            return '';
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }
        return self::cut(strtolower($parts['host']) . (isset($parts['path']) ? $parts['path'] : '/'));
    }

    /** template_redirect: record the current 404. */
    public static function record() {
        if (!is_404()) {
            return;
        }
        $uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash((string) $_SERVER['REQUEST_URI']) : '';
        if (self::skip($uri)) {
            return;
        }
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? wp_unslash((string) $_SERVER['HTTP_USER_AGENT']) : '';
        self::log($uri, function_exists('wp_get_raw_referer') ? (string) wp_get_raw_referer() : '', $ua);
    }

    /** Insert or count one hit (one prepared upsert). */
    public static function log($uri, $referrer_url = '', $ua = '') {
        global $wpdb;
        $path = self::cut(self::redact($uri));
        if ('' === $path || !preg_match('//u', $path)) { // empty or invalid UTF-8 (the column would reject it)
            return false;
        }
        $ref  = self::referrer($referrer_url);
        $bot  = self::is_bot($ua);
        $now  = current_time('mysql');
        $hash = md5($path . "\n" . $ref . "\n" . $bot);
        $table = self::table();
        $prev  = $wpdb->suppress_errors(true); // a missing table must never break the page
        $done  = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (hash, path, referrer, is_bot, hits, first_seen, last_seen)
             VALUES (%s, %s, %s, %d, 1, %s, %s)
             ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = %s",
            $hash, $path, $ref, $bot, $now, $now, $now
        ));
        $wpdb->suppress_errors($prev);
        return false !== $done;
    }

    /** Daily: drop rows not seen for 90 days, then keep the 2,000 most recently seen. */
    public static function prune() {
        global $wpdb;
        $table = self::table();
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE last_seen < %s", gmdate('Y-m-d H:i:s', strtotime(current_time('mysql')) - self::MAX_DAYS * DAY_IN_SECONDS)));
        $cutoff = $wpdb->get_var($wpdb->prepare("SELECT last_seen FROM {$table} ORDER BY last_seen DESC, id DESC LIMIT 1 OFFSET %d", self::MAX_ROWS - 1));
        if ($cutoff) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE last_seen < %s", $cutoff));
        }
    }

    /* ============================================================
     * Admin
     * ============================================================ */

    public static function menu() {
        add_submenu_page('gps-dashboard', __('Not found (404)', 'gps-courses'), __('Not found (404)', 'gps-courses'), 'manage_options', self::PAGE, [__CLASS__, 'render']);
    }

    public static function handle_clear() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'gps-courses'), 403);
        }
        check_admin_referer(self::CLEAR);
        global $wpdb;
        $wpdb->query('DELETE FROM ' . self::table()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name only
        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'cleared' => 1], admin_url('admin.php')));
        exit;
    }

    /**
     * Addresses by hits: total hits, last seen and the referrer that sent the
     * most hits ('' = none / direct).
     *
     * @param string $who all | human | bot
     */
    public static function rows($who = 'all', $limit = self::LIST_ROWS) {
        global $wpdb;
        $table = self::table();
        $where = 'human' === $who ? 'WHERE is_bot = 0' : ('bot' === $who ? 'WHERE is_bot = 1' : '');
        $prev  = $wpdb->suppress_errors(true);
        $wpdb->query('SET SESSION group_concat_max_len = 65535');
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT path, SUM(hits) AS hits, MAX(last_seen) AS last_seen, MIN(first_seen) AS first_seen,
                    MAX(is_bot) AS any_bot, MIN(is_bot) AS min_bot,
                    SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(referrer, '') ORDER BY hits DESC SEPARATOR '\n'), '\n', 1) AS top_referrer
             FROM {$table} {$where}
             GROUP BY path
             ORDER BY hits DESC, last_seen DESC
             LIMIT %d",
            (int) $limit
        ), ARRAY_A);
        $wpdb->suppress_errors($prev);
        return is_array($rows) ? $rows : [];
    }

    /** Hits and addresses per visitor class: ['human' => [hits, paths], 'bot' => [...]]. */
    protected static function totals() {
        global $wpdb;
        $out  = ['human' => [0, 0], 'bot' => [0, 0]];
        $prev = $wpdb->suppress_errors(true);
        $rows = $wpdb->get_results('SELECT is_bot, SUM(hits) AS hits, COUNT(DISTINCT path) AS paths FROM ' . self::table() . ' GROUP BY is_bot', ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name only
        $wpdb->suppress_errors($prev);
        foreach ((array) $rows as $r) {
            $out[(int) $r['is_bot'] ? 'bot' : 'human'] = [(int) $r['hits'], (int) $r['paths']];
        }
        return $out;
    }

    /** Full URL of a recorded address (REQUEST_URI already carries any install folder). */
    public static function site_url($path) {
        $home = wp_parse_url(home_url('/'));
        $base = (isset($home['scheme']) ? $home['scheme'] : 'https') . '://' . (isset($home['host']) ? $home['host'] : '') . (isset($home['port']) ? ':' . $home['port'] : '');
        return $base . '/' . ltrim((string) $path, '/');
    }

    /** Yoast Premium's redirect manager, or '' when Yoast Premium is not active. */
    public static function redirects_url() {
        return (defined('WPSEO_PREMIUM_VERSION') || defined('WPSEO_PREMIUM_FILE') || class_exists('WPSEO_Premium'))
            ? admin_url('admin.php?page=wpseo_redirects')
            : '';
    }

    public static function render() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to view this page.', 'gps-courses'));
        }
        $who    = isset($_GET['who']) ? sanitize_key(wp_unslash($_GET['who'])) : 'human';
        $who    = in_array($who, ['all', 'human', 'bot'], true) ? $who : 'human';
        $rows   = self::rows($who);
        $totals = self::totals();
        $yoast  = self::redirects_url();
        $base   = admin_url('admin.php?page=' . self::PAGE);
        $tabs   = [
            'human' => __('People', 'gps-courses'),
            'bot'   => __('Bots', 'gps-courses'),
            'all'   => __('All', 'gps-courses'),
        ];
        ?>
        <div class="wrap gps-tools-wrap">
            <div id="gps-settings" class="gps-tools gps-nf">
                <header class="gps-tl-header">
                    <h1 class="gps-set-h1"><?php esc_html_e('Not found (404)', 'gps-courses'); ?></h1>
                    <p class="gps-tl-lead"><?php esc_html_e('Addresses on the site that answered "page not found", most visited first. Redirect the ones people still use (old links, moved courses) to the right page. Kept 90 days, up to 2,000 entries.', 'gps-courses'); ?></p>
                </header>
                <hr class="wp-header-end">

                <?php if (isset($_GET['cleared'])) : ?>
                    <p class="gps-tl-note is-info" role="status"><?php esc_html_e('The 404 log was cleared.', 'gps-courses'); ?></p>
                <?php endif; ?>

                <section class="gps-tl-kpis" aria-label="<?php esc_attr_e('Totals', 'gps-courses'); ?>">
                    <div class="gps-tl-kpi">
                        <span class="gps-tl-kpi__label"><?php esc_html_e('Hits from people', 'gps-courses'); ?></span>
                        <span class="gps-tl-kpi__value"><?php echo esc_html(number_format_i18n($totals['human'][0])); ?></span>
                    </div>
                    <div class="gps-tl-kpi">
                        <span class="gps-tl-kpi__label"><?php esc_html_e('Addresses hit by people', 'gps-courses'); ?></span>
                        <span class="gps-tl-kpi__value"><?php echo esc_html(number_format_i18n($totals['human'][1])); ?></span>
                    </div>
                    <div class="gps-tl-kpi">
                        <span class="gps-tl-kpi__label"><?php esc_html_e('Hits from bots', 'gps-courses'); ?></span>
                        <span class="gps-tl-kpi__value"><?php echo esc_html(number_format_i18n($totals['bot'][0])); ?></span>
                    </div>
                </section>

                <section class="gps-set-card gps-tl-card" aria-labelledby="gps-nf-h">
                    <div class="gps-tl-card__head">
                        <h2 id="gps-nf-h"><?php esc_html_e('Addresses not found', 'gps-courses'); ?></h2>
                        <p><?php
                            echo esc_html($yoast
                                ? __('"Create redirect" opens Yoast Premium › Redirects: paste the copied address as the Old URL and choose the new page.', 'gps-courses')
                                : __('Yoast Premium is not active: copy the address and add the redirect in your redirect tool.', 'gps-courses'));
                        ?></p>
                    </div>
                    <p class="gps-tl-meta">
                        <?php foreach ($tabs as $key => $label) : ?>
                            <?php if ($key === $who) : ?>
                                <strong aria-current="page"><?php echo esc_html($label); ?></strong>
                            <?php else : ?>
                                <a href="<?php echo esc_url(add_query_arg('who', $key, $base)); ?>"><?php echo esc_html($label); ?></a>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </p>
                    <div class="gps-tl-scroll" tabindex="0" role="region" aria-labelledby="gps-nf-h">
                        <table class="gps-tl-table is-wide">
                            <thead>
                                <tr>
                                    <th scope="col"><?php esc_html_e('Address', 'gps-courses'); ?></th>
                                    <th scope="col"><?php esc_html_e('Hits', 'gps-courses'); ?></th>
                                    <th scope="col"><?php esc_html_e('Last seen', 'gps-courses'); ?></th>
                                    <th scope="col"><?php esc_html_e('Top referrer', 'gps-courses'); ?></th>
                                    <th scope="col"><?php esc_html_e('Redirect', 'gps-courses'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!$rows) : ?>
                                    <tr class="is-empty"><td colspan="5"><?php esc_html_e('No missing addresses recorded yet.', 'gps-courses'); ?></td></tr>
                                <?php else : foreach ($rows as $r) :
                                    $path = (string) $r['path'];
                                    $ref  = (string) $r['top_referrer'];
                                    ?>
                                    <tr>
                                        <td class="gps-tl-mono">
                                            <a href="<?php echo esc_url(self::site_url($path)); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($path); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'gps-courses'); ?></span></a>
                                            <?php if ('all' === $who && (int) $r['any_bot'] && !(int) $r['min_bot']) : ?> <span class="gps-tl-pill is-info"><?php esc_html_e('people + bots', 'gps-courses'); ?></span><?php elseif ('all' === $who && (int) $r['min_bot']) : ?> <span class="gps-tl-pill is-warn"><?php esc_html_e('bots', 'gps-courses'); ?></span><?php endif; ?>
                                        </td>
                                        <td><?php echo esc_html(number_format_i18n((int) $r['hits'])); ?></td>
                                        <td><?php echo esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), (string) $r['last_seen'])); ?></td>
                                        <td class="gps-tl-mono"><?php echo '' !== $ref ? esc_html($ref) : '<span class="gps-tl-sub">' . esc_html__('none (typed or bookmarked)', 'gps-courses') . '</span>'; ?></td>
                                        <td>
                                            <div class="gps-tl-actions">
                                                <button type="button" class="gps-tl-action" data-gps-copy="<?php echo esc_attr($path); ?>"><?php esc_html_e('Copy address', 'gps-courses'); ?></button>
                                                <?php if ($yoast) : ?>
                                                    <a class="gps-tl-action is-primary" href="<?php echo esc_url($yoast); ?>" target="_blank" rel="noopener"><?php esc_html_e('Create redirect', 'gps-courses'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'gps-courses'); ?></span></a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="gps-set-card gps-tl-card is-warn" aria-labelledby="gps-nf-clear-h">
                    <div class="gps-tl-card__head">
                        <h2 id="gps-nf-clear-h"><?php esc_html_e('Clear the log', 'gps-courses'); ?></h2>
                        <p><?php esc_html_e('Deletes every entry, for example after adding the redirects. New 404s are recorded again from now on.', 'gps-courses'); ?></p>
                    </div>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('<?php echo esc_js(__('Delete every entry of the 404 log?', 'gps-courses')); ?>');">
                        <input type="hidden" name="action" value="<?php echo esc_attr(self::CLEAR); ?>">
                        <?php wp_nonce_field(self::CLEAR); ?>
                        <button type="submit" class="gps-tl-action"><?php esc_html_e('Clear', 'gps-courses'); ?></button>
                    </form>
                </section>
            </div>
        </div>
        <script>
        (function () {
            document.addEventListener('click', function (e) {
                var b = e.target.closest ? e.target.closest('[data-gps-copy]') : null;
                if (!b) { return; }
                var text = b.getAttribute('data-gps-copy'), label = b.textContent;
                var done = function () { b.textContent = <?php echo wp_json_encode(__('Copied', 'gps-courses')); ?>; setTimeout(function () { b.textContent = label; }, 1500); };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(done, function () { window.prompt(<?php echo wp_json_encode(__('Copy the address:', 'gps-courses')); ?>, text); });
                } else {
                    window.prompt(<?php echo wp_json_encode(__('Copy the address:', 'gps-courses')); ?>, text);
                }
            });
        })();
        </script>
        <?php
    }
}
