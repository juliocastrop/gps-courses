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
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
    }

    public static function register_menu() {
        add_submenu_page(
            'gps-dashboard',
            __('QR Analytics', 'gps-courses'),
            __('QR Analytics', 'gps-courses'),
            'manage_options',
            self::MENU_SLUG,
            [__CLASS__, 'render_page']
        );
    }

    /** Chart.js on this screen only (the charts are added inline after it). */
    public static function enqueue($hook) {
        if ('gps-courses_page_' . self::MENU_SLUG !== $hook) {
            return;
        }
        wp_enqueue_script('gps-chartjs', self::CHART_JS, [], '4.4.1', true);
    }

    public static function render_page() {
        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'gps-courses'));
        }

        $range = isset($_GET['range']) ? sanitize_text_field($_GET['range']) : '30d';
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
        $all_url     = 'all' === $range ? '' : add_query_arg('range', 'all', remove_query_arg('range'));
        $period_label = 'all' === $range ? __('Scans', 'gps-courses') : __('This period', 'gps-courses');
        $has_daily   = false;
        foreach ($daily as $d) {
            if ($d['scans'] > 0) {
                $has_daily = true;
                break;
            }
        }

        ?>
        <div class="wrap gps-qr-analytics">
            <h1 style="margin-bottom: 8px;"><?php esc_html_e('QR Analytics', 'gps-courses'); ?></h1>
            <p style="color:#64748b; margin-top:0;"><?php esc_html_e('Promotional QR scan metrics. Bot traffic excluded.', 'gps-courses'); ?></p>

            <div style="margin: 16px 0;">
                <?php
                $base = remove_query_arg('range');
                foreach ($allowed as $key => $_) {
                    $url = add_query_arg('range', $key, $base);
                    $is_active = $key === $range;
                    $label = $key === 'all' ? __('All time', 'gps-courses') : sprintf(__('Last %s', 'gps-courses'), str_replace('d', ' days', $key));
                    printf(
                        '<a href="%s" class="button %s" style="margin-right:6px;"%s>%s</a>',
                        esc_url($url),
                        $is_active ? 'button-primary' : '',
                        $is_active ? ' aria-current="true"' : '',
                        esc_html($label)
                    );
                }
                ?>
            </div>

            <!-- KPIs -->
            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:16px; margin-bottom:24px;">
                <?php
                self::render_kpi(__('Total Scans', 'gps-courses'),    number_format_i18n($kpis['total_scans']),  '#0B52AC');
                self::render_kpi(__('Unique Scans', 'gps-courses'),   number_format_i18n($kpis['unique_scans']), '#10b981');
                self::render_kpi(__('Active QRs', 'gps-courses'),     number_format_i18n($kpis['active_qrs']),   '#f59e0b');
                self::render_kpi(__('Avg / QR', 'gps-courses'),       number_format_i18n($kpis['avg_per_qr'], 1), '#8b5cf6');
                ?>
            </div>

            <!-- Charts row 1 -->
            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap:16px; margin-bottom:24px;">
                <?php self::render_chart_card(__('Scans Over Time', 'gps-courses'), 'gpsQrDaily', 360, $has_daily, $all_url); ?>
                <?php self::render_chart_card(__('Device Breakdown', 'gps-courses'), 'gpsQrDevices', 360, !empty($devices), $all_url); ?>
            </div>

            <!-- Charts row 2 -->
            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap:16px; margin-bottom:24px;">
                <?php self::render_chart_card(__('Top QR Codes', 'gps-courses'), 'gpsQrTop', 360, !empty($top_qrs), $all_url); ?>
                <?php self::render_chart_card(__('Top Countries', 'gps-courses'), 'gpsQrCountries', 360, !empty($countries), $all_url); ?>
            </div>

            <!-- Detail table -->
            <h2 style="margin-top:32px;"><?php esc_html_e('All QR Codes', 'gps-courses'); ?></h2>
            <div style="overflow-x:auto;">
            <table class="wp-list-table widefat striped">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Post', 'gps-courses'); ?></th>
                        <th><?php esc_html_e('Type', 'gps-courses'); ?></th>
                        <th><?php esc_html_e('Short Code', 'gps-courses'); ?></th>
                        <th><?php echo esc_html($period_label); ?></th>
                        <th><?php echo esc_html('all' === $range ? __('Unique', 'gps-courses') : __('Unique (period)', 'gps-courses')); ?></th>
                        <th><?php esc_html_e('All time', 'gps-courses'); ?></th>
                        <th><?php esc_html_e('Last Scan', 'gps-courses'); ?></th>
                        <th><?php esc_html_e('Created', 'gps-courses'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($details)): ?>
                        <tr><td colspan="8" style="text-align:center; padding:24px; color:#64748b;">
                            <?php esc_html_e('No QR codes generated yet. Edit an event or seminar to create one.', 'gps-courses'); ?>
                        </td></tr>
                    <?php else: foreach ($details as $row): ?>
                        <tr>
                            <td>
                                <?php if ($row->edit_url): ?>
                                    <a href="<?php echo esc_url($row->edit_url); ?>"><strong><?php echo esc_html($row->title); ?></strong></a>
                                <?php else: ?>
                                    <em><?php esc_html_e('(deleted post)', 'gps-courses'); ?></em>
                                <?php endif; ?>
                            </td>
                            <td><?php echo esc_html(self::pretty_post_type($row->post_type)); ?></td>
                            <td><code><?php echo esc_html($row->short_code); ?></code></td>
                            <td><strong><?php echo esc_html(number_format_i18n((int) $row->period_scans)); ?></strong></td>
                            <td><?php echo esc_html(number_format_i18n((int) $row->unique_scans)); ?></td>
                            <td><?php echo esc_html(number_format_i18n((int) $row->all_scans)); ?></td>
                            <td>
                                <?php
                                if ($row->last_scanned_at) {
                                    echo esc_html(human_time_diff(strtotime($row->last_scanned_at), current_time('timestamp')) . ' ' . __('ago', 'gps-courses'));
                                } else {
                                    echo '<span style="color:#94a3b8;">—</span>';
                                }
                                ?>
                            </td>
                            <td><?php echo esc_html(date_i18n(get_option('date_format'), strtotime($row->created_at))); ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
            </div>
            <p style="color:#64748b;"><?php esc_html_e('All time counts every human scan in the log; the period columns follow the range above.', 'gps-courses'); ?></p>
        </div>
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

    protected static function render_kpi($label, $value, $color) {
        ?>
        <div style="background:#fff; border-left:4px solid <?php echo esc_attr($color); ?>; padding:16px 20px; border-radius:6px; box-shadow:0 1px 2px rgba(0,0,0,0.05);">
            <div style="font-size:12px; color:#64748b; text-transform:uppercase; letter-spacing:0.5px; margin-bottom:4px;"><?php echo esc_html($label); ?></div>
            <div style="font-size:28px; font-weight:700; color:#0f172a;"><?php echo esc_html($value); ?></div>
        </div>
        <?php
    }

    /** A chart card, or "No scans in this period" + "Show all time" when it has no data. */
    protected static function render_chart_card($title, $canvas_id, $height, $has_data = true, $all_url = '') {
        ?>
        <div style="background:#fff; padding:16px 20px; border-radius:6px; box-shadow:0 1px 2px rgba(0,0,0,0.05); min-width:0;">
            <h3 style="margin:0 0 12px; font-size:14px; color:#0f172a;"><?php echo esc_html($title); ?></h3>
            <?php if ($has_data): ?>
                <div style="height:<?php echo (int) $height; ?>px;">
                    <canvas id="<?php echo esc_attr($canvas_id); ?>" role="img" aria-label="<?php echo esc_attr($title); ?>"></canvas>
                </div>
            <?php else: ?>
                <div style="min-height:160px; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:8px; color:#64748b; text-align:center; border:1px dashed #e3e7ee; border-radius:8px;">
                    <p style="margin:0; font-size:14px;"><?php esc_html_e('No scans in this period', 'gps-courses'); ?></p>
                    <?php if ($all_url): ?>
                        <a href="<?php echo esc_url($all_url); ?>"><?php esc_html_e('Show all time', 'gps-courses'); ?></a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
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
