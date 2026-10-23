<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Promotional QR analytics dashboard.
 *
 * Reads from wp_gps_qr_codes / wp_gps_qr_scans (populated by
 * QR_Tracker on each scan) and renders KPIs, charts and a sortable
 * detail table under the gps-dashboard admin menu.
 *
 * Bots (is_bot=1) are excluded from all aggregations. scanned_at is stored
 * in site time (current_time('mysql')), so windows start from site time,
 * never from the database server's NOW().
 */
class QR_Dashboard {

    const MENU_SLUG = 'gps-qr-analytics';
    const CHART_JS  = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'register_menu'], 30);
        add_action('admin_init', [__CLASS__, 'maybe_redirect']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
    }

    /** Reports > QR codes (the old standalone page now lives there). */
    public static function view_url($range = '') {
        $url = admin_url('admin.php?page=' . Reports_Dashboard::PAGE . '&view=qr');
        return $range ? add_query_arg('range', rawurlencode($range), $url) : $url;
    }

    /** Hidden page: keeps the old slug (and its bookmarks) working. */
    public static function register_menu() {
        add_submenu_page(
            '',
            __('QR codes', 'gps-courses'),
            __('QR codes', 'gps-courses'),
            'manage_options',
            self::MENU_SLUG,
            [__CLASS__, 'redirect_page']
        );
    }

    /** admin.php?page=gps-qr-analytics -> Reports > QR codes, keeping the range. */
    public static function maybe_redirect() {
        if (!isset($_GET['page']) || self::MENU_SLUG !== $_GET['page'] || !current_user_can('manage_options')) {
            return;
        }
        $range = isset($_GET['range']) ? sanitize_text_field(wp_unslash($_GET['range'])) : '';
        wp_safe_redirect(self::view_url($range));
        exit;
    }

    /** Fallback if headers were already sent before admin_init could redirect. */
    public static function redirect_page() {
        $range = isset($_GET['range']) ? sanitize_text_field(wp_unslash($_GET['range'])) : '';
        printf('<p><a href="%s">%s</a></p>', esc_url(self::view_url($range)), esc_html__('This report moved to Reports > QR codes.', 'gps-courses'));
    }

    /** Chart.js on the Reports > QR codes view only (the charts are added inline after it). */
    public static function enqueue($hook) {
        if (Reports_Dashboard::HOOK !== $hook || !isset($_GET['view']) || 'qr' !== sanitize_key(wp_unslash($_GET['view']))) {
            return;
        }
        wp_enqueue_script('gps-chartjs', self::CHART_JS, [], '4.4.1', true);
    }

    /** The QR codes view of Reports (rendered inside #gps-rd, under the Reports subnav). */
    public static function render_view() {
        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'gps-courses'));
        }

        $range = isset($_GET['range']) ? sanitize_text_field(wp_unslash($_GET['range'])) : '30d';
        $allowed = ['7d' => 7, '30d' => 30, '90d' => 90, '365d' => 365, 'all' => null];
        if (!array_key_exists($range, $allowed)) {
            $range = '30d';
        }
        $days = $allowed[$range];

        $kpis        = self::query_kpis($days);
        $daily       = self::query_daily_scans($days);
        $devices     = self::query_devices($days);
        $top_qrs     = self::query_top_qrs($days, 10);
        $countries   = self::query_countries($days, 10);
        $details     = self::query_qr_details($days);
        $all_url     = 'all' === $range ? '' : self::view_url('all');
        $period_label = 'all' === $range ? __('Scans', 'gps-courses') : __('This period', 'gps-courses');
        $has_daily   = false;
        foreach ($daily as $d) {
            if ($d['scans'] > 0) {
                $has_daily = true;
                break;
            }
        }

        ?>
        <header class="gps-rd-header">
            <div class="gps-rd-header__title">
                <h2 class="gps-rd-h1"><?php esc_html_e('QR codes', 'gps-courses'); ?></h2>
                <p><?php esc_html_e('Promotional QR scan metrics. Bot traffic excluded.', 'gps-courses'); ?></p>
            </div>
            <div class="gps-rd-header__tools">
                <div class="gps-rd-presets" role="group" aria-label="<?php esc_attr_e('Date range', 'gps-courses'); ?>">
                    <?php
                    foreach ($allowed as $key => $_) {
                        $is_active = $key === $range;
                        $label = 'all' === $key ? __('All time', 'gps-courses') : sprintf(__('Last %s', 'gps-courses'), str_replace('d', ' days', $key));
                        printf(
                            '<a href="%s"%s>%s</a>',
                            esc_url(self::view_url($key)),
                            $is_active ? ' class="is-current" aria-current="true"' : '',
                            esc_html($label)
                        );
                    }
                    ?>
                </div>
            </div>
        </header>

        <div class="gps-rd-kpis">
            <?php
            self::render_kpi(__('Total scans', 'gps-courses'),  number_format_i18n($kpis['total_scans']));
            self::render_kpi(__('Unique scans', 'gps-courses'), number_format_i18n($kpis['unique_scans']));
            self::render_kpi(__('Active QR codes', 'gps-courses'), number_format_i18n($kpis['active_qrs']));
            self::render_kpi(__('Avg / QR', 'gps-courses'),     number_format_i18n($kpis['avg_per_qr'], 1));
            ?>
        </div>

        <div class="gps-rd-qr-grid">
            <?php self::render_chart_card(__('Scans over time', 'gps-courses'), 'gpsQrDaily', 320, $has_daily, $all_url); ?>
            <?php self::render_chart_card(__('Device breakdown', 'gps-courses'), 'gpsQrDevices', 320, !empty($devices), $all_url); ?>
            <?php self::render_chart_card(__('Top QR codes', 'gps-courses'), 'gpsQrTop', 320, !empty($top_qrs), $all_url); ?>
            <?php self::render_chart_card(__('Top countries', 'gps-courses'), 'gpsQrCountries', 320, !empty($countries), $all_url); ?>
        </div>

        <section class="gps-rd-card" aria-labelledby="gps-rd-qr-all-h">
            <div class="gps-rd-card__head">
                <h2 id="gps-rd-qr-all-h"><?php esc_html_e('All QR codes', 'gps-courses'); ?> <span class="gps-rd-count"><?php echo esc_html(number_format_i18n(count($details))); ?></span></h2>
            </div>
            <?php if (empty($details)): ?>
                <p class="gps-rd-empty"><?php esc_html_e('No QR codes generated yet. Edit an event or seminar to create one.', 'gps-courses'); ?></p>
            <?php else: ?>
            <div class="gps-rd-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e('All QR codes', 'gps-courses'); ?>">
                <table class="gps-rd-table" style="min-width:760px;">
                    <thead>
                        <tr>
                            <th scope="col"><?php esc_html_e('Post', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Type', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Short Code', 'gps-courses'); ?></th>
                            <th scope="col" class="is-num"><?php echo esc_html($period_label); ?></th>
                            <th scope="col" class="is-num"><?php echo esc_html('all' === $range ? __('Unique', 'gps-courses') : __('Unique (period)', 'gps-courses')); ?></th>
                            <th scope="col" class="is-num"><?php esc_html_e('All time', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Last Scan', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Created', 'gps-courses'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($details as $row): ?>
                        <tr>
                            <td class="gps-rd-course">
                                <?php if ($row->edit_url): ?>
                                    <a href="<?php echo esc_url($row->edit_url); ?>"><?php echo esc_html($row->title); ?></a>
                                <?php else: ?>
                                    <em><?php esc_html_e('(deleted post)', 'gps-courses'); ?></em>
                                <?php endif; ?>
                            </td>
                            <td><?php echo esc_html(self::pretty_post_type($row->post_type)); ?></td>
                            <td><code><?php echo esc_html($row->short_code); ?></code></td>
                            <td class="is-num"><strong class="gps-rd-strong"><?php echo esc_html(number_format_i18n((int) $row->period_scans)); ?></strong></td>
                            <td class="is-num"><?php echo esc_html(number_format_i18n((int) $row->unique_scans)); ?></td>
                            <td class="is-num"><?php echo esc_html(number_format_i18n((int) $row->all_scans)); ?></td>
                            <td>
                                <?php
                                if ($row->last_scanned_at) {
                                    echo esc_html(human_time_diff(strtotime($row->last_scanned_at), current_time('timestamp')) . ' ' . __('ago', 'gps-courses'));
                                } else {
                                    echo '<span class="gps-rd-note">&mdash;</span>';
                                }
                                ?>
                            </td>
                            <td><?php echo esc_html(date_i18n(get_option('date_format'), strtotime($row->created_at))); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <p class="gps-rd-note"><?php esc_html_e('All time counts every human scan in the log; the period columns follow the range above.', 'gps-courses'); ?></p>
        </section>
        <?php
        $data = [
            'daily'     => $has_daily ? $daily : [],
            'devices'   => $devices,
            'top'       => $top_qrs,
            'countries' => $countries,
            'scans'     => __('Scans', 'gps-courses'),
            'unknown'   => __('Unknown', 'gps-courses'),
        ];
        // Chart.js is enqueued as gps-chartjs; the charts run right after it in the footer
        wp_add_inline_script('gps-chartjs', 'window.gpsQrData = ' . wp_json_encode($data) . ';' . self::chart_js(), 'after');
    }

    /** The charts; each one only when its canvas is on the page (empty ones show a message). */
    protected static function chart_js() {
        return <<<'JS'
(function () {
    if (typeof Chart === 'undefined' || !window.gpsQrData) { return; }
    var D = window.gpsQrData;
    var palette = ['#0B52AC', '#DDC89D', '#10b981', '#f59e0b', '#8b5cf6', '#ef4444', '#06b6d4', '#ec4899', '#84cc16', '#64748b'];
    function el(id) { return document.getElementById(id); }
    if (el('gpsQrDaily')) {
        new Chart(el('gpsQrDaily'), {
            type: 'line',
            data: { labels: D.daily.map(function (d) { return d.date; }), datasets: [{ label: D.scans, data: D.daily.map(function (d) { return parseInt(d.scans, 10); }), borderColor: '#0B52AC', backgroundColor: 'rgba(11,82,172,0.1)', fill: true, tension: 0.3 }] },
            options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }
        });
    }
    if (el('gpsQrDevices')) {
        new Chart(el('gpsQrDevices'), {
            type: 'doughnut',
            data: { labels: D.devices.map(function (d) { return d.device_type || 'unknown'; }), datasets: [{ data: D.devices.map(function (d) { return parseInt(d.cnt, 10); }), backgroundColor: palette }] },
            options: { responsive: true, maintainAspectRatio: false }
        });
    }
    if (el('gpsQrTop')) {
        new Chart(el('gpsQrTop'), {
            type: 'bar',
            data: { labels: D.top.map(function (q) { return q.title || q.short_code; }), datasets: [{ label: D.scans, data: D.top.map(function (q) { return parseInt(q.scans, 10); }), backgroundColor: '#0B52AC' }] },
            options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }
        });
    }
    if (el('gpsQrCountries')) {
        new Chart(el('gpsQrCountries'), {
            type: 'bar',
            data: { labels: D.countries.map(function (c) { return c.country || D.unknown; }), datasets: [{ label: D.scans, data: D.countries.map(function (c) { return parseInt(c.cnt, 10); }), backgroundColor: '#DDC89D' }] },
            options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }
        });
    }
})();
JS;
    }

    /* ====================================================================
     * Rendering helpers
     * ==================================================================== */

    protected static function render_kpi($label, $value) {
        ?>
        <div class="gps-rd-kpi">
            <span class="gps-rd-kpi__label"><?php echo esc_html($label); ?></span>
            <span class="gps-rd-kpi__value"><?php echo esc_html($value); ?></span>
        </div>
        <?php
    }

    /** A chart card, or "No scans in this period" + "Show all time" when it has no data. */
    protected static function render_chart_card($title, $canvas_id, $height, $has_data = true, $all_url = '') {
        ?>
        <section class="gps-rd-card">
            <div class="gps-rd-card__head"><h2><?php echo esc_html($title); ?></h2></div>
            <?php if ($has_data): ?>
                <div class="gps-rd-qr-chart" style="height:<?php echo (int) $height; ?>px;">
                    <canvas id="<?php echo esc_attr($canvas_id); ?>" role="img" aria-label="<?php echo esc_attr($title); ?>"></canvas>
                </div>
            <?php else: ?>
                <div class="gps-rd-empty gps-rd-qr-empty">
                    <p><?php esc_html_e('No scans in this period', 'gps-courses'); ?></p>
                    <?php if ($all_url): ?>
                        <a href="<?php echo esc_url($all_url); ?>"><?php esc_html_e('Show all time', 'gps-courses'); ?></a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    protected static function pretty_post_type($pt) {
        $map = [
            'gps_event'   => __('Event', 'gps-courses'),
            'gps_seminar' => __('Seminar', 'gps-courses'),
        ];
        return $map[$pt] ?? $pt;
    }

    /* ====================================================================
     * Queries
     * ==================================================================== */

    /** Start of the window: midnight (site time) of the day $days - 1 days ago. */
    protected static function since($days) {
        $today = current_time('Y-m-d');
        return gmdate('Y-m-d', strtotime($today . ' 12:00:00 UTC') - max(0, (int) $days - 1) * DAY_IN_SECONDS) . ' 00:00:00';
    }

    protected static function date_clause($days, $alias = 's') {
        if ($days === null) return '1=1';
        global $wpdb;
        return $wpdb->prepare("$alias.scanned_at >= %s", self::since($days));
    }

    protected static function query_kpis($days) {
        global $wpdb;
        $dc = self::date_clause($days);

        $total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_qr_scans s WHERE $dc AND s.is_bot = 0"
        );
        $unique = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT s.ip_hash) FROM {$wpdb->prefix}gps_qr_scans s WHERE $dc AND s.is_bot = 0 AND s.ip_hash <> ''"
        );
        $active = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT s.qr_id) FROM {$wpdb->prefix}gps_qr_scans s WHERE $dc AND s.is_bot = 0"
        );

        // Avg / QR: scans per QR code scanned in the period
        return [
            'total_scans'  => $total,
            'unique_scans' => $unique,
            'active_qrs'   => $active,
            'avg_per_qr'   => $active > 0 ? round($total / $active, 1) : 0,
        ];
    }

    protected static function query_daily_scans($days) {
        global $wpdb;
        $window = $days === null ? 365 : $days;
        $since  = self::since($window);

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DATE(scanned_at) AS date, COUNT(*) AS scans
             FROM {$wpdb->prefix}gps_qr_scans
             WHERE scanned_at >= %s AND is_bot = 0
             GROUP BY DATE(scanned_at)
             ORDER BY date ASC",
            $since
        ));

        // Fill missing days with zero so the chart line is continuous
        $by_date = [];
        foreach ((array) $rows as $r) $by_date[$r->date] = (int) $r->scans;

        $out = [];
        $start = new \DateTime(substr($since, 0, 10));
        for ($i = 0; $i < $window; $i++) {
            $d = $start->format('Y-m-d');
            $out[] = ['date' => $d, 'scans' => $by_date[$d] ?? 0];
            $start->modify('+1 day');
        }
        return $out;
    }

    protected static function query_devices($days) {
        global $wpdb;
        $dc = self::date_clause($days);
        return $wpdb->get_results(
            "SELECT COALESCE(NULLIF(device_type, ''), 'unknown') AS device_type, COUNT(*) AS cnt
             FROM {$wpdb->prefix}gps_qr_scans s
             WHERE $dc AND s.is_bot = 0
             GROUP BY device_type
             ORDER BY cnt DESC"
        );
    }

    protected static function query_top_qrs($days, $limit = 10) {
        global $wpdb;
        $dc = self::date_clause($days);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.qr_id, c.short_code, c.post_id, COUNT(*) AS scans
             FROM {$wpdb->prefix}gps_qr_scans s
             JOIN {$wpdb->prefix}gps_qr_codes c ON c.id = s.qr_id
             WHERE $dc AND s.is_bot = 0
             GROUP BY s.qr_id
             ORDER BY scans DESC
             LIMIT %d",
            $limit
        ));
        foreach ((array) $rows as $r) {
            $post = get_post($r->post_id);
            $r->title = $post ? $post->post_title : ('#' . $r->post_id);
        }
        return $rows;
    }

    protected static function query_countries($days, $limit = 10) {
        global $wpdb;
        $dc = self::date_clause($days);
        return $wpdb->get_results($wpdb->prepare(
            "SELECT country, COUNT(*) AS cnt
             FROM {$wpdb->prefix}gps_qr_scans s
             WHERE $dc AND s.is_bot = 0 AND country IS NOT NULL AND country <> ''
             GROUP BY country
             ORDER BY cnt DESC
             LIMIT %d",
            $limit
        ));
    }

    /** Every QR code: scans and unique visitors in the period, scans all time (bots excluded). */
    protected static function query_qr_details($days = null) {
        global $wpdb;
        $since = null === $days ? '1970-01-01 00:00:00' : self::since($days);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT c.*,
                    COUNT(s.id) AS all_scans,
                    COALESCE(SUM(CASE WHEN s.scanned_at >= %s THEN 1 ELSE 0 END), 0) AS period_scans,
                    COUNT(DISTINCT CASE WHEN s.scanned_at >= %s AND s.ip_hash <> '' THEN s.ip_hash END) AS unique_scans
             FROM {$wpdb->prefix}gps_qr_codes c
             LEFT JOIN {$wpdb->prefix}gps_qr_scans s ON s.qr_id = c.id AND s.is_bot = 0
             WHERE c.deleted_at IS NULL
             GROUP BY c.id
             ORDER BY period_scans DESC, all_scans DESC, c.created_at DESC",
            $since,
            $since
        ));
        foreach ((array) $rows as $r) {
            $post = get_post($r->post_id);
            $r->title    = $post ? $post->post_title : null;
            $r->edit_url = $post ? get_edit_post_link($r->post_id) : null;
        }
        return $rows;
    }
}
