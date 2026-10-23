<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * GPS Courses › Reports (slug gps-reports): the reports dashboard.
 *
 * Views (?view=): overview (default), course (&id=, a course run; a course
 * with editions shows all of them, &scope=legacy only its own older tickets)
 * audience (Audience_Report: people by topic), qr (QR_Dashboard: promotional QR scans) and exports (Report_Exports).
 * Figures come from Report_Data, whose
 * docblock defines every metric. Styles: assets/css/admin-reports-dashboard.css
 * scoped under #gps-rd; behaviour: assets/js/admin-reports-dashboard.js.
 */
class Reports_Dashboard {

    const PAGE   = 'gps-reports';
    const HOOK   = 'gps-courses_page_gps-reports';
    const NONCE  = 'gps_reports_refresh';

    public static function init() {
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
    }

    public static function enqueue($hook) {
        if (self::HOOK !== $hook) {
            return;
        }
        $css = GPSC_PATH . 'assets/css/admin-reports-dashboard.css';
        $js  = GPSC_PATH . 'assets/js/admin-reports-dashboard.js';
        wp_enqueue_style('gps-reports-dashboard', GPSC_URL . 'assets/css/admin-reports-dashboard.css', [], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
        wp_enqueue_script('gps-reports-dashboard', GPSC_URL . 'assets/js/admin-reports-dashboard.js', [], file_exists($js) ? (string) filemtime($js) : GPSC_VERSION, true);
        wp_localize_script('gps-reports-dashboard', 'gpsReportsDashboard', [
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce(Report_Exports::NONCE),
            'i18n'    => [
                /* translators: %s: number of rows */
                'rows'     => __('%s rows will be exported', 'gps-courses'),
                'row'      => __('1 row will be exported', 'gps-courses'),
                'counting' => __('Counting rows…', 'gps-courses'),
                'error'    => __('Could not count the rows. Try again.', 'gps-courses'),
                'nocols'   => __('Pick at least one column.', 'gps-courses'),
                'preview'  => __('Preview of the first 5 rows', 'gps-courses'),
                /* translators: %d: number of visible rows */
                'shown'    => __('%d shown', 'gps-courses'),
            ],
        ]);
    }

    /* ============================================================
     * Page
     * ============================================================ */

    public static function render() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to view reports.', 'gps-courses'));
        }
        if (isset($_GET['refresh'], $_GET['_wpnonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), self::NONCE)) {
            Report_Data::bust();
        }
        $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : 'overview';

        echo '<div class="wrap" id="gps-rd">';
        echo '<h1 class="screen-reader-text">' . esc_html__('Reports', 'gps-courses') . '</h1>';
        self::subnav($view);
        if ('exports' === $view) {
            Report_Exports::render_page();
        } elseif ('course' === $view) {
            self::render_course();
        } elseif ('audience' === $view && class_exists(__NAMESPACE__ . '\\Audience_Report')) {
            Audience_Report::render();
        } elseif ('qr' === $view && class_exists(__NAMESPACE__ . '\\QR_Dashboard')) {
            QR_Dashboard::render_view();
        } else {
            self::render_overview();
        }
        echo '</div>';
    }

    protected static function subnav($view) {
        $items = [
            'overview' => [__('Overview', 'gps-courses'), self::url(['view' => null, 'id' => null, 'scope' => null])],
            'seminars' => [__('Seminars', 'gps-courses'), admin_url('admin.php?page=gps-seminar-reports')],
            'audience' => [__('Audience', 'gps-courses'), self::url(['view' => 'audience', 'id' => null, 'scope' => null], false)],
            'qr'       => [__('QR codes', 'gps-courses'), self::url(['view' => 'qr', 'id' => null, 'scope' => null, 'range' => null, 'from' => null, 'to' => null], false)],
            'exports'  => [__('Exports', 'gps-courses'), self::url(['view' => 'exports', 'id' => null, 'scope' => null], false)],
        ];
        echo '<nav class="gps-rd-subnav" aria-label="' . esc_attr__('Report views', 'gps-courses') . '">';
        foreach ($items as $key => $item) {
            $on = $key === $view || ('overview' === $key && 'course' === $view);
            echo '<a href="' . esc_url($item[1]) . '"' . ($on ? ' class="is-current" aria-current="page"' : '') . '>' . esc_html($item[0]) . '</a>';
        }
        echo '</nav>';
    }

    /* ============================================================
     * Formatting
     * ============================================================ */

    public static function currency_symbol() {
        return function_exists('get_woocommerce_currency_symbol') ? html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8') : '$';
    }

    /** $1,234 / $1,234.50 / −$40 */
    public static function money($n, $decimals = null) {
        $n = round((float) $n, 2);
        if (null === $decimals) {
            $decimals = abs($n - round($n)) < 0.005 ? 0 : 2;
        }
        return ($n < 0 ? '−' : '') . self::currency_symbol() . number_format_i18n(abs($n), $decimals);
    }

    /** $21.3k for chart labels. */
    public static function short_money($n) {
        $n = (float) $n;
        if (abs($n) < 0.005) {
            return '—';
        }
        if (abs($n) >= 1000) {
            return ($n < 0 ? '−' : '') . self::currency_symbol() . number_format_i18n(abs($n) / 1000, 1) . 'k';
        }
        return self::money($n, 0);
    }

    public static function pct($rate) {
        return null === $rate ? '—' : number_format_i18n(round($rate * 100)) . '%';
    }

    protected static function num($n) {
        return Credits::format($n);
    }

    /** Admin datetime "Oct 20, 4:12 PM". */
    public static function when($datetime) {
        $ts = $datetime ? strtotime((string) $datetime) : 0;
        return $ts ? date_i18n('M j, Y g:i A', $ts) : '';
    }

    /** Reports URL keeping the range arguments. Null values drop an argument. */
    public static function url(array $args = [], $keep_range = true) {
        $base = admin_url('admin.php?page=' . self::PAGE);
        $keep = [];
        if ($keep_range) {
            foreach (['range', 'from', 'to'] as $k) {
                if (isset($_GET[$k]) && '' !== $_GET[$k]) {
                    $keep[$k] = sanitize_text_field(wp_unslash($_GET[$k]));
                }
            }
        }
        $all = array_merge($keep, $args);
        $all = array_filter($all, function ($v) { return null !== $v && '' !== $v; });
        return $all ? add_query_arg(array_map('rawurlencode', $all), $base) : $base;
    }

    /** Trend line under a KPI. $good_when_down: refunds, where less is better. */
    protected static function trend_html($cur, $prev, $good_when_down = false) {
        $t = Report_Data::trend($cur, $prev);
        if (null === $t['pct']) {
            return '<span class="gps-rd-trend is-flat">' . esc_html__('— no data for the previous period', 'gps-courses') . '</span>';
        }
        $arrow = 'up' === $t['dir'] ? '▲' : ('down' === $t['dir'] ? '▼' : '■');
        $good  = 'flat' === $t['dir'] ? 'is-flat' : ((('up' === $t['dir']) xor $good_when_down) ? 'is-good' : 'is-bad');
        /* translators: %s: percent change, e.g. 12.5% */
        $text = sprintf(__('%s vs previous period', 'gps-courses'), number_format_i18n(abs($t['pct']), 1) . '%');
        $sr   = 'up' === $t['dir'] ? __('Up', 'gps-courses') : ('down' === $t['dir'] ? __('Down', 'gps-courses') : __('Unchanged', 'gps-courses'));
        return '<span class="gps-rd-trend ' . esc_attr($good) . '"><span aria-hidden="true">' . esc_html($arrow) . '</span> <span class="screen-reader-text">' . esc_html($sr) . '</span>' . esc_html($text) . '</span>';
    }

    protected static function kpi($label, $value_html, $sub_html) {
        echo '<div class="gps-rd-kpi"><span class="gps-rd-kpi__label">' . esc_html($label) . '</span>';
        echo '<span class="gps-rd-kpi__value">' . $value_html . '</span>'; // escaped by the caller
        echo $sub_html; // escaped by the caller
        echo '</div>';
    }

    /* ============================================================
     * Overview
     * ============================================================ */

    protected static function render_overview() {
        $range = Report_Data::range_from_request();
        $d     = Report_Data::overview($range);
        self::header($range);

        $rev = $d['revenue'];
        $att = $d['attendance'];
        $cr  = $d['credits'];
        $rf  = $d['refunds'];
        ?>
        <section class="gps-rd-kpis" aria-label="<?php esc_attr_e('Key figures', 'gps-courses'); ?>">
            <?php
            self::kpi(__('Revenue', 'gps-courses'), esc_html(self::money($rev['total'], 0)), self::trend_html($rev['total'], $d['revenue_prev']['total']));
            self::kpi(
                __('Seats sold', 'gps-courses'),
                esc_html(number_format_i18n($d['seats']['sold'])),
                self::trend_html($d['seats']['sold'], $d['seats_prev']['sold'])
                /* translators: %d: complimentary seats */
                . ($d['seats']['comp'] ? '<span class="gps-rd-kpi__sub">' . esc_html(sprintf(_n('incl. %d complimentary', 'incl. %d complimentary', $d['seats']['comp'], 'gps-courses'), $d['seats']['comp'])) . '</span>' : '')
            );
            self::kpi(
                __('Attendance (past courses)', 'gps-courses'),
                esc_html(self::pct($att['rate'])),
                '<span class="gps-rd-kpi__sub">' . esc_html($att['seats']
                    /* translators: 1: checked-in seats, 2: seats, 3: number of courses */
                    ? sprintf(_n('%1$s of %2$s checked in · %3$s course', '%1$s of %2$s checked in · %3$s courses', $att['runs'], 'gps-courses'), number_format_i18n($att['checked']), number_format_i18n($att['seats']), number_format_i18n($att['runs']))
                    : __('No course ended in this period', 'gps-courses')) . '</span>'
            );
            self::kpi(
                __('CE credits issued', 'gps-courses'),
                esc_html(self::num($cr['net'])),
                self::trend_html($cr['net'], $d['credits_prev']['net'])
                . '<span class="gps-rd-kpi__sub">' . esc_html(sprintf(
                    /* translators: 1: course credits, 2: seminar credits, 3: revoked credits */
                    __('Courses %1$s · seminars %2$s · %3$s revoked', 'gps-courses'),
                    self::num($cr['courses']),
                    self::num($cr['seminars']),
                    self::num($cr['revoked'])
                )) . '</span>'
            );
            self::kpi(
                __('Refunds & cancellations', 'gps-courses'),
                esc_html(number_format_i18n($rf['orders'])),
                self::trend_html($rf['orders'], $d['refunds_prev']['orders'], true)
                . '<span class="gps-rd-kpi__sub">' . esc_html(sprintf(
                    /* translators: 1: refunded orders, 2: amount, 3: cancelled orders */
                    __('%1$s refunded (%2$s) · %3$s cancelled', 'gps-courses'),
                    number_format_i18n($rf['refunded']),
                    self::money($rf['amount']),
                    number_format_i18n($rf['cancelled'])
                )) . '</span>'
            );
            ?>
        </section>

        <div class="gps-rd-row">
            <?php self::revenue_chart($d['series'], $range); ?>
            <?php self::mix($d['mix']); ?>
        </div>

        <?php self::course_table($d['courses']); ?>

        <div class="gps-rd-cards">
            <?php self::seminar_card($d['seminars']); ?>
            <?php self::demand_card($d['demand']); ?>
            <?php self::qr_card($d['qr']); ?>
        </div>

        <p class="gps-rd-note">
            <?php
            $ex = $d['excluded'];
            echo esc_html(sprintf(
                /* translators: 1: number of test orders, 2: number of complimentary seats */
                __('%1$s excluded · %2$s counted in seats sold', 'gps-courses'),
                /* translators: %s: number of test orders */
                sprintf(_n('%s test order', '%s test orders', $ex['test_orders'], 'gps-courses'), number_format_i18n($ex['test_orders'])),
                /* translators: %s: number of complimentary seats */
                sprintf(_n('%s complimentary seat', '%s complimentary seats', $ex['comp_seats'], 'gps-courses'), number_format_i18n($ex['comp_seats']))
            ));
            ?>
            · <a href="<?php echo esc_url(Test_Orders::list_url()); ?>"><?php esc_html_e('View test orders', 'gps-courses'); ?></a>
            · <a href="<?php echo esc_url(admin_url('admin.php?page=gps-settings&section=test-orders')); ?>"><?php esc_html_e('Test order emails', 'gps-courses'); ?></a>
            · <?php esc_html_e('Figures refresh every 10 minutes.', 'gps-courses'); ?>
            <a href="<?php echo esc_url(wp_nonce_url(self::url(['refresh' => 1]), self::NONCE)); ?>"><?php esc_html_e('Refresh now', 'gps-courses'); ?></a>
        </p>
        <?php
    }

    protected static function header(array $range) {
        $labels = Report_Data::preset_labels();
        ?>
        <header class="gps-rd-header">
            <div class="gps-rd-header__title">
                <h2 class="gps-rd-h1"><?php esc_html_e('Reports', 'gps-courses'); ?></h2>
                <p><?php esc_html_e('Paid orders only · test orders, cancellations and refunds excluded', 'gps-courses'); ?></p>
            </div>
            <div class="gps-rd-header__tools">
                <div class="gps-rd-presets" role="group" aria-label="<?php esc_attr_e('Date range', 'gps-courses'); ?>">
                    <?php foreach ($labels as $key => $label):
                        if ('custom' === $key) {
                            continue;
                        }
                        $on = $range['preset'] === $key; ?>
                        <a href="<?php echo esc_url(self::url(['range' => $key, 'from' => null, 'to' => null])); ?>"<?php echo $on ? ' class="is-current" aria-current="true"' : ''; ?>><?php echo esc_html($label); ?></a>
                    <?php endforeach; ?>
                    <details class="gps-rd-custom">
                        <summary class="<?php echo 'custom' === $range['preset'] ? 'is-current' : ''; ?>"><?php esc_html_e('Custom…', 'gps-courses'); ?></summary>
                        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="gps-rd-custom__form">
                            <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>">
                            <input type="hidden" name="range" value="custom">
                            <label><?php esc_html_e('From', 'gps-courses'); ?> <input type="date" name="from" value="<?php echo esc_attr($range['start']); ?>" required></label>
                            <label><?php esc_html_e('To', 'gps-courses'); ?> <input type="date" name="to" value="<?php echo esc_attr($range['end']); ?>" required></label>
                            <button type="submit" class="gps-rd-btn"><?php esc_html_e('Apply', 'gps-courses'); ?></button>
                        </form>
                    </details>
                </div>
                <span class="gps-rd-range">
                    <?php
                    /* translators: 1: current date range, 2: previous date range */
                    echo esc_html(sprintf(__('%1$s · vs %2$s', 'gps-courses'), $range['label'], $range['prev_label']));
                    ?>
                </span>
                <a class="gps-rd-btn gps-rd-btn--primary" href="<?php echo esc_url(self::url(['view' => 'exports', 'from' => $range['start'], 'to' => $range['end'], 'range' => null])); ?>"><?php esc_html_e('Export', 'gps-courses'); ?></a>
            </div>
        </header>
        <?php
    }

    /** Revenue by month (day for short ranges): HTML bars, stacked courses / seminars. */
    protected static function revenue_chart(array $series, array $range) {
        $max = 0.0;
        $best = null;
        $sum = 0.0;
        foreach ($series as $b) {
            $max = max($max, $b['total']);
            $sum += $b['total'];
            if (!$best || $b['total'] > $best['total']) {
                $best = $b;
            }
        }
        $title = $range['daily'] ? __('Revenue by day', 'gps-courses') : __('Revenue by month', 'gps-courses');
        $n = max(1, count($series));
        $every = $n > 16 ? (int) ceil($n / 8) : 1;
        ?>
        <section class="gps-rd-card gps-rd-chart" aria-labelledby="gps-rd-rev-h">
            <div class="gps-rd-card__head">
                <h2 id="gps-rd-rev-h"><?php echo esc_html($title); ?></h2>
                <div class="gps-rd-legend" aria-hidden="true"><span><i class="is-course"></i><?php esc_html_e('Courses', 'gps-courses'); ?></span><span><i class="is-seminar"></i><?php esc_html_e('Seminars', 'gps-courses'); ?></span></div>
            </div>
            <?php if ($sum <= 0): ?>
                <p class="gps-rd-empty"><?php esc_html_e('No paid revenue in this period.', 'gps-courses'); ?> <a href="<?php echo esc_url(self::url(['range' => '12m', 'from' => null, 'to' => null])); ?>"><?php esc_html_e('Show the last 12 months', 'gps-courses'); ?></a></p>
            <?php else:
                $aria = sprintf(
                    /* translators: 1: total revenue, 2: best bucket label, 3: its revenue */
                    __('Revenue %1$s in total; highest %2$s at %3$s. Exact values follow in a table.', 'gps-courses'),
                    self::money($sum, 0),
                    $best['label'],
                    self::money($best['total'], 0)
                ); ?>
                <div class="gps-rd-bars" role="img" aria-label="<?php echo esc_attr($aria); ?>" style="grid-template-columns: repeat(<?php echo (int) $n; ?>, minmax(0, 1fr));">
                    <?php foreach ($series as $i => $b):
                        $hc = $max > 0 ? max(0, $b['courses']) / $max * 100 : 0;
                        $hs = $max > 0 ? max(0, $b['seminars']) / $max * 100 : 0; ?>
                        <div class="gps-rd-bar" title="<?php echo esc_attr($b['label'] . ': ' . self::money($b['total'])); ?>">
                            <span class="gps-rd-bar__val"><?php echo ($n <= 16 || $b === $best) ? esc_html(self::short_money($b['total'])) : ''; ?></span>
                            <span class="gps-rd-bar__stack">
                                <span class="gps-rd-bar__seg is-seminar<?php echo $hs > 0 ? ' is-top' : ''; ?>" style="height: <?php echo esc_attr(round($hs, 2)); ?>%"></span>
                                <span class="gps-rd-bar__seg is-course<?php echo $hs > 0 ? '' : ' is-top'; ?>" style="height: <?php echo esc_attr(round($hc, 2)); ?>%"></span>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="gps-rd-bars__labels" aria-hidden="true" style="grid-template-columns: repeat(<?php echo (int) $n; ?>, minmax(0, 1fr));">
                    <?php foreach ($series as $i => $b): ?>
                        <span><?php echo 0 === $i % $every ? esc_html($range['daily'] ? $b['label'] : date_i18n('M', strtotime($b['key'] . '-15'))) : ''; ?></span>
                    <?php endforeach; ?>
                </div>
                <table class="screen-reader-text">
                    <caption><?php echo esc_html($title); ?></caption>
                    <thead><tr><th scope="col"><?php esc_html_e('Period', 'gps-courses'); ?></th><th scope="col"><?php esc_html_e('Courses', 'gps-courses'); ?></th><th scope="col"><?php esc_html_e('Seminars', 'gps-courses'); ?></th><th scope="col"><?php esc_html_e('Total', 'gps-courses'); ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($series as $b): ?>
                        <tr><th scope="row"><?php echo esc_html($b['label']); ?></th><td><?php echo esc_html(self::money($b['courses'])); ?></td><td><?php echo esc_html(self::money($b['seminars'])); ?></td><td><?php echo esc_html(self::money($b['total'])); ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
        <?php
    }

    protected static function mix(array $mix) {
        $max = 0.0;
        foreach ($mix as $m) {
            $max = max($max, $m['amount']);
        }
        ?>
        <section class="gps-rd-card gps-rd-mix" aria-labelledby="gps-rd-mix-h">
            <h2 id="gps-rd-mix-h"><?php esc_html_e('Where revenue comes from', 'gps-courses'); ?></h2>
            <?php if (!$mix): ?>
                <p class="gps-rd-empty"><?php esc_html_e('No paid revenue in this period.', 'gps-courses'); ?></p>
            <?php else: ?>
                <ul class="gps-rd-barlist">
                    <?php foreach ($mix as $m):
                        $w = $max > 0 ? max(1, round(max(0, $m['amount']) / $max * 100)) : 0; ?>
                        <li>
                            <div class="gps-rd-barlist__row">
                                <span class="gps-rd-barlist__name"><?php echo esc_html($m['name']); ?></span>
                                <span class="gps-rd-barlist__val"><?php echo esc_html(self::money($m['amount'], 0)); ?></span>
                            </div>
                            <span class="gps-rd-meter" aria-hidden="true"><span class="<?php echo 'seminar' === $m['kind'] ? 'is-seminar' : 'is-course'; ?>" style="width: <?php echo (int) $w; ?>%"></span></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p class="gps-rd-muted"><?php esc_html_e('Edition revenue rolls up into its course. Net of discounts and refunds.', 'gps-courses'); ?></p>
            <?php endif; ?>
        </section>
        <?php
    }

    protected static function course_table(array $rows) {
        ?>
        <section class="gps-rd-card" aria-labelledby="gps-rd-courses-h" data-gps-rd-table>
            <div class="gps-rd-card__head">
                <h2 id="gps-rd-courses-h"><?php esc_html_e('Courses', 'gps-courses'); ?> <span class="gps-rd-count" data-gps-rd-shown></span></h2>
                <div class="gps-rd-filters">
                    <label><?php esc_html_e('Show', 'gps-courses'); ?>
                        <select data-gps-rd-state>
                            <option value=""><?php esc_html_e('All courses', 'gps-courses'); ?></option>
                            <option value="upcoming"><?php esc_html_e('Upcoming', 'gps-courses'); ?></option>
                            <option value="past"><?php esc_html_e('Past', 'gps-courses'); ?></option>
                            <option value="undated"><?php esc_html_e('Without dates', 'gps-courses'); ?></option>
                        </select>
                    </label>
                    <label class="screen-reader-text" for="gps-rd-search"><?php esc_html_e('Search courses', 'gps-courses'); ?></label>
                    <input type="search" id="gps-rd-search" data-gps-rd-search placeholder="<?php esc_attr_e('Search…', 'gps-courses'); ?>">
                </div>
            </div>
            <p class="gps-rd-muted"><?php esc_html_e('Courses that take place in this period, are still to come or sold seats in it. Figures are for the whole course run.', 'gps-courses'); ?></p>
            <?php if (!$rows): ?>
                <p class="gps-rd-empty"><?php esc_html_e('No courses in this period.', 'gps-courses'); ?></p>
            <?php else: ?>
            <div class="gps-rd-scroll">
                <table class="gps-rd-table">
                    <thead>
                        <tr>
                            <?php
                            $cols = [
                                'name'    => [__('Course', 'gps-courses'), 'text', ''],
                                'date'    => [__('Date', 'gps-courses'), 'text', ''],
                                'seats'   => [__('Seats sold', 'gps-courses'), 'num', 'gps-rd-col-seats'],
                                'revenue' => [__('Revenue', 'gps-courses'), 'num', 'is-num'],
                                'checkin' => [__('Check-in', 'gps-courses'), 'num', 'is-num'],
                                'certs'   => [__('Certificates', 'gps-courses'), 'num', 'is-num'],
                                'wait'    => [__('Waitlist', 'gps-courses'), 'num', 'is-num'],
                            ];
                            foreach ($cols as $key => $c): ?>
                                <th scope="col" class="<?php echo esc_attr($c[2]); ?>" aria-sort="<?php echo 'date' === $key ? 'descending' : 'none'; ?>">
                                    <button type="button" data-gps-rd-sort="<?php echo esc_attr($key); ?>" data-type="<?php echo esc_attr($c[1]); ?>"><?php echo esc_html($c[0]); ?><span aria-hidden="true" class="gps-rd-sorticon"></span></button>
                                </th>
                            <?php endforeach; ?>
                            <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Open', 'gps-courses'); ?></span></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $r):
                        $url  = self::url(['view' => 'course', 'id' => $r['id'], 'scope' => $r['legacy'] ? 'legacy' : null]);
                        $name = $r['title'];
                        $sub  = [];
                        if ($r['legacy']) {
                            $sub[] = __('Tickets on the course itself (earlier dates)', 'gps-courses');
                        } elseif ('' !== $r['edition']) {
                            /* translators: %s: edition label */
                            $sub[] = sprintf(__('Edition %s', 'gps-courses'), $r['edition']);
                        }
                        if ('publish' !== $r['status'] && !$r['legacy']) {
                            $obj = get_post_status_object($r['status']);
                            $sub[] = $obj ? $obj->label : $r['status'];
                        }
                        $date = $r['legacy'] ? '' : Account_Dashboard::date_range($r['start'], $r['end']);
                        $cap  = $r['capacity'];
                        $fill = $cap ? min(100, round($r['seats'] / max(1, $cap) * 100)) : ($r['seats'] ? 100 : 0);
                        $state = 'current' === $r['state'] ? 'upcoming' : $r['state'];
                        if ('upcoming' === $r['state']) {
                            $chip = ['is-muted', __('Upcoming', 'gps-courses')];
                        } elseif (null === $r['rate']) {
                            $chip = ['is-muted', '—'];
                        } else {
                            $chip = [$r['rate'] >= 0.85 ? 'is-good' : ($r['rate'] >= 0.6 ? 'is-warn' : 'is-bad'), self::pct($r['rate'])];
                        }
                        $label = $name . ($r['legacy'] ? ' ' . __('(earlier dates)', 'gps-courses') : '');
                        ?>
                        <tr data-state="<?php echo esc_attr($state); ?>"
                            data-search="<?php echo esc_attr(strtolower($label . ' ' . implode(' ', $sub) . ' ' . $date)); ?>"
                            data-name="<?php echo esc_attr(strtolower($label)); ?>"
                            data-date="<?php echo esc_attr($r['start'] ?: '0000'); ?>"
                            data-seats="<?php echo (int) $r['seats']; ?>"
                            data-revenue="<?php echo esc_attr($r['revenue']); ?>"
                            data-checkin="<?php echo null === $r['rate'] ? -1 : esc_attr(round($r['rate'], 4)); ?>"
                            data-certs="<?php echo (int) $r['certs']; ?>"
                            data-wait="<?php echo (int) $r['waitlist']; ?>">
                            <td class="gps-rd-course">
                                <a href="<?php echo esc_url($url); ?>"><?php echo esc_html($label); ?></a>
                                <?php if ($sub): ?><span><?php echo esc_html(implode(' · ', $sub)); ?></span><?php endif; ?>
                            </td>
                            <td class="gps-rd-nowrap"><?php echo $date ? esc_html($date) : '<span class="gps-rd-muted">' . esc_html__('No dates', 'gps-courses') . '</span>'; ?></td>
                            <td class="gps-rd-col-seats">
                                <div class="gps-rd-seats">
                                    <span class="gps-rd-meter" aria-hidden="true"><span class="is-course" style="width: <?php echo (int) $fill; ?>%"></span></span>
                                    <span class="gps-rd-num"><?php
                                        echo esc_html(null === $cap ? number_format_i18n($r['seats']) : number_format_i18n($r['seats']) . ' / ' . number_format_i18n($cap));
                                    ?></span>
                                </div>
                                <?php if ($r['comp']): ?><span class="gps-rd-muted gps-rd-small"><?php
                                    /* translators: %d: complimentary seats */
                                    echo esc_html(sprintf(_n('%d complimentary', '%d complimentary', $r['comp'], 'gps-courses'), $r['comp'])); ?></span><?php endif; ?>
                            </td>
                            <td class="is-num gps-rd-strong"><?php echo esc_html(self::money($r['revenue'], 0)); ?></td>
                            <td class="is-num"><span class="gps-rd-chip <?php echo esc_attr($chip[0]); ?>"><?php echo esc_html($chip[1]); ?></span></td>
                            <td class="is-num"><?php echo 'upcoming' === $r['state'] && !$r['certs'] ? '—' : esc_html(number_format_i18n($r['certs'])); ?></td>
                            <td class="is-num"><?php echo esc_html(number_format_i18n($r['waitlist'])); ?></td>
                            <td class="is-num"><a class="gps-rd-open" href="<?php echo esc_url($url); ?>" aria-label="<?php echo esc_attr(sprintf(/* translators: %s: course */ __('Open the report of %s', 'gps-courses'), $label)); ?>"><?php esc_html_e('Open', 'gps-courses'); ?> <span aria-hidden="true">→</span></a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="gps-rd-empty" data-gps-rd-none hidden><?php esc_html_e('No course matches.', 'gps-courses'); ?></p>
            <?php endif; ?>
        </section>
        <?php
    }

    protected static function seminar_card(array $s) {
        ?>
        <section class="gps-rd-card gps-rd-mini is-seminar" aria-labelledby="gps-rd-sem-h">
            <div class="gps-rd-card__head"><h2 id="gps-rd-sem-h"><?php esc_html_e('Monthly Seminars', 'gps-courses'); ?></h2><a href="<?php echo esc_url(admin_url('admin.php?page=gps-seminar-reports')); ?>"><?php esc_html_e('Open', 'gps-courses'); ?> <span aria-hidden="true">→</span></a></div>
            <span class="gps-rd-big"><?php echo esc_html(number_format_i18n($s['active'])); ?> <small><?php esc_html_e('active members', 'gps-courses'); ?></small></span>
            <span><?php
                /* translators: %s: revenue */
                echo esc_html(sprintf(__('%s revenue in this period', 'gps-courses'), self::money($s['revenue'], 0))); ?></span>
            <span class="gps-rd-muted"><?php
                $parts = [];
                if ($s['last']) {
                    $parts[] = sprintf(
                        /* translators: 1: session number, 2: date, 3: members attended, 4: attendance rate */
                        __('Last session #%1$d (%2$s): %3$s members (%4$s)', 'gps-courses'),
                        $s['last']['number'],
                        date_i18n('M j', strtotime($s['last']['date'])),
                        number_format_i18n($s['last']['members']),
                        self::pct($s['last']['rate'])
                    ) . ($s['last']['singles'] ? ' + ' . sprintf(/* translators: %d: single-session tickets */ _n('%d single ticket', '%d single tickets', $s['last']['singles'], 'gps-courses'), $s['last']['singles']) : '');
                }
                if ($s['next']) {
                    /* translators: %s: date */
                    $parts[] = sprintf(__('next session %s', 'gps-courses'), date_i18n('M j, Y', strtotime($s['next']['date'])));
                }
                echo esc_html($parts ? implode(' · ', $parts) : __('No sessions scheduled.', 'gps-courses'));
            ?></span>
        </section>
        <?php
    }

    protected static function demand_card(array $d) {
        ?>
        <section class="gps-rd-card gps-rd-mini" aria-labelledby="gps-rd-dem-h">
            <div class="gps-rd-card__head"><h2 id="gps-rd-dem-h"><?php esc_html_e('Demand', 'gps-courses'); ?></h2><a href="<?php echo esc_url(admin_url('admin.php?page=gps-waitlist')); ?>"><?php esc_html_e('Waitlist', 'gps-courses'); ?> <span aria-hidden="true">→</span></a></div>
            <span class="gps-rd-big"><?php echo esc_html(number_format_i18n($d['waitlist'] + $d['seminar'])); ?> <small><?php esc_html_e('waiting for a seat', 'gps-courses'); ?></small></span>
            <span><?php
                /* translators: %s: number of people */
                echo esc_html(sprintf(__('%s on interest lists for the next dates', 'gps-courses'), number_format_i18n($d['interest']))); ?></span>
            <?php if ($d['seminar']): ?><span class="gps-rd-muted"><?php
                /* translators: %s: number of people */
                echo esc_html(sprintf(__('incl. %s on the seminar waitlist', 'gps-courses'), number_format_i18n($d['seminar']))); ?></span><?php endif; ?>
        </section>
        <?php
    }

    protected static function qr_card(array $q) {
        ?>
        <section class="gps-rd-card gps-rd-mini" aria-labelledby="gps-rd-qr-h">
            <div class="gps-rd-card__head"><h2 id="gps-rd-qr-h"><?php esc_html_e('Promotional QR', 'gps-courses'); ?></h2><a href="<?php echo esc_url(self::url(['view' => 'qr', 'range' => null, 'from' => null, 'to' => null], false)); ?>"><?php esc_html_e('Open', 'gps-courses'); ?> <span aria-hidden="true">→</span></a></div>
            <span class="gps-rd-big"><?php echo esc_html(number_format_i18n($q['period'])); ?> <small><?php esc_html_e('scans in this period', 'gps-courses'); ?></small></span>
            <span><?php
                /* translators: %s: number of scans */
                echo esc_html(sprintf(__('%s scans all time', 'gps-courses'), number_format_i18n($q['all']))); ?></span>
            <span class="gps-rd-muted"><?php echo esc_html($q['top']
                /* translators: 1: page title, 2: scans */
                ? sprintf(__('Top: %1$s (%2$s)', 'gps-courses'), $q['top']['title'], number_format_i18n($q['top']['n']))
                : __('No scans in this period.', 'gps-courses')); ?></span>
        </section>
        <?php
    }

    /* ============================================================
     * Course report
     * ============================================================ */

    protected static function render_course() {
        $id    = isset($_GET['id']) ? absint($_GET['id']) : 0;
        $scope = isset($_GET['scope']) && 'legacy' === sanitize_key(wp_unslash($_GET['scope'])) ? 'legacy' : 'all';
        // Edition picker: r<edition> | a<course> (all editions) | l<course> (earlier dates)
        if (isset($_GET['pick']) && preg_match('/^([ral])(\d+)$/', sanitize_key(wp_unslash($_GET['pick'])), $m)) {
            $id    = (int) $m[2];
            $scope = 'l' === $m[1] ? 'legacy' : 'all';
        }
        $show_test = !empty($_GET['test']);
        $c = $id ? Report_Data::course($id, $scope) : null;
        if (!$c) {
            echo '<div class="gps-rd-card"><p>' . esc_html__('This course was not found.', 'gps-courses') . ' <a href="' . esc_url(self::url(['view' => null, 'id' => null])) . '">' . esc_html__('Back to Reports', 'gps-courses') . '</a></p></div>';
            return;
        }
        $k = $c['kpi'];
        $rows = $c['attendees'];
        $tests = 0;
        foreach ($rows as $i => $r) {
            if ($r['test']) {
                $tests++;
                if (!$show_test) {
                    unset($rows[$i]);
                }
            }
        }
        $counts = ['all' => count($rows), 'checked_in' => 0, 'no_show' => 0, 'upcoming' => 0, 'cancelled' => 0, 'unpaid' => 0];
        foreach ($rows as $r) {
            $counts[$r['state']]++;
        }

        $title = $c['title'];
        if ('legacy' === $c['scope']) {
            $title .= ' ' . __('(earlier dates)', 'gps-courses');
        }
        $meta = [];
        if ($c['start']) {
            $meta[] = Account_Dashboard::date_range($c['start'], $c['end']);
        }
        if ('' !== $c['edition']) {
            /* translators: %s: edition label */
            $meta[] = sprintf(__('Edition %s', 'gps-courses'), $c['edition']);
        }
        $place = trim($c['venue'] . ($c['city'] ? ', ' . $c['city'] : ''), ', ');
        if ($place && !$c['is_master']) {
            $meta[] = $place;
        }
        if ($c['ce'] > 0 && !$c['is_master']) {
            /* translators: %s: CE credits */
            $meta[] = sprintf(__('%s CE', 'gps-courses'), self::num($c['ce']));
        }
        $cur_value = $c['is_master'] ? ('legacy' === $c['scope'] ? 'l' . $c['id'] : 'a' . $c['id']) : 'r' . $c['id'];
        $export_scope = $c['is_master'] ? ('legacy' === $c['scope'] ? 'l:' . $c['id'] : 'c:' . $c['id']) : 'c:' . $c['id'];
        ?>
        <nav class="gps-rd-crumbs" aria-label="<?php esc_attr_e('Breadcrumb', 'gps-courses'); ?>"><a href="<?php echo esc_url(self::url(['view' => null, 'id' => null, 'scope' => null])); ?>"><?php esc_html_e('Reports', 'gps-courses'); ?></a> <span aria-hidden="true">›</span> <?php esc_html_e('Courses', 'gps-courses'); ?> <span aria-hidden="true">›</span> <span aria-current="page"><?php echo esc_html($title); ?></span></nav>

        <header class="gps-rd-header">
            <div class="gps-rd-header__title">
                <h2 class="gps-rd-h1"><?php echo esc_html($title); ?></h2>
                <?php if ($meta): ?><p><?php echo esc_html(implode(' · ', $meta)); ?></p><?php endif; ?>
            </div>
            <div class="gps-rd-header__tools">
                <?php if ($c['editions']): ?>
                    <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="gps-rd-inline" data-gps-rd-autosubmit>
                        <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>">
                        <input type="hidden" name="view" value="course">
                        <label><?php esc_html_e('Edition', 'gps-courses'); ?>
                            <select name="pick">
                                <?php foreach ($c['editions'] as $e): ?>
                                    <option value="r<?php echo (int) $e['id']; ?>" <?php selected($cur_value, 'r' . $e['id']); ?>><?php echo esc_html($e['dates'] ?: $e['label']); ?></option>
                                <?php endforeach; ?>
                                <option value="a<?php echo (int) $c['master']; ?>" <?php selected($cur_value, 'a' . $c['master']); ?>><?php esc_html_e('All editions', 'gps-courses'); ?></option>
                                <option value="l<?php echo (int) $c['master']; ?>" <?php selected($cur_value, 'l' . $c['master']); ?>><?php esc_html_e('Earlier dates (tickets on the course itself)', 'gps-courses'); ?></option>
                            </select>
                        </label>
                        <button type="submit" class="gps-rd-btn"><?php esc_html_e('Go', 'gps-courses'); ?></button>
                    </form>
                <?php endif; ?>
                <a class="gps-rd-btn gps-rd-btn--primary" href="<?php echo esc_url(self::url(['view' => 'exports', 'dataset' => 'attendees', 'scope' => $export_scope, 'id' => null, 'range' => null, 'from' => null, 'to' => null], false)); ?>"><?php esc_html_e('Export attendees', 'gps-courses'); ?></a>
                <a class="gps-rd-btn" href="<?php echo esc_url(get_edit_post_link($c['id']) ?: admin_url('post.php?post=' . $c['id'] . '&action=edit')); ?>"><?php esc_html_e('Edit course', 'gps-courses'); ?></a>
            </div>
        </header>

        <section class="gps-rd-kpis" aria-label="<?php esc_attr_e('Key figures', 'gps-courses'); ?>">
            <?php
            self::kpi(__('Revenue', 'gps-courses'), esc_html(self::money($k['revenue'], 0)), '<span class="gps-rd-kpi__sub">' . esc_html($k['refunded'] > 0
                /* translators: %s: refunded amount */
                ? sprintf(__('net of discounts and %s refunded', 'gps-courses'), self::money($k['refunded']))
                : __('net of discounts and refunds', 'gps-courses')) . '</span>');
            $cap = $k['capacity'];
            self::kpi(
                __('Seats sold', 'gps-courses'),
                esc_html(number_format_i18n($k['seats'])) . (null !== $cap ? ' <small>/ ' . esc_html(number_format_i18n($cap)) . '</small>' : ''),
                '<span class="gps-rd-kpi__sub">' . esc_html(null !== $cap
                    /* translators: %s: percent of capacity */
                    ? sprintf(__('%s of capacity', 'gps-courses'), self::pct($cap > 0 ? $k['seats'] / $cap : null))
                    : __('No seat limit', 'gps-courses'))
                    /* translators: %d: complimentary seats */
                    . ($k['comp'] ? ' · ' . esc_html(sprintf(_n('%d complimentary', '%d complimentary', $k['comp'], 'gps-courses'), $k['comp'])) : '') . '</span>'
            );
            if ('upcoming' === $c['state']) {
                self::kpi(__('Checked in', 'gps-courses'), esc_html__('Upcoming', 'gps-courses'), '<span class="gps-rd-kpi__sub">' . esc_html__('Check-in opens on the course day', 'gps-courses') . '</span>');
            } else {
                self::kpi(
                    __('Checked in', 'gps-courses'),
                    esc_html(number_format_i18n($k['checked'])) . ' <small>' . esc_html(self::pct($k['rate'])) . '</small>',
                    /* translators: %d: no-shows */
                    '<span class="gps-rd-kpi__sub">' . esc_html(sprintf(_n('%d no-show', '%d no-shows', $counts['no_show'], 'gps-courses'), $counts['no_show'])) . '</span>'
                );
            }
            self::kpi(
                __('Certificates', 'gps-courses'),
                esc_html(number_format_i18n($k['certs'])) . ' <small>' . esc_html(sprintf(/* translators: %s: sent certificates */ __('%s sent', 'gps-courses'), number_format_i18n($k['certs_sent']))) . '</small>',
                /* translators: %s: CE credits */
                '<span class="gps-rd-kpi__sub">' . esc_html(sprintf(__('%s CE credits issued', 'gps-courses'), self::num($k['credits']))) . '</span>'
            );
            $types = [];
            foreach ($c['by_type'] as $name => $n) {
                $types[] = $name . ' ' . number_format_i18n($n);
            }
            self::kpi(__('By ticket type', 'gps-courses'), '<span class="gps-rd-kpi__list">' . esc_html($types ? implode(' · ', $types) : '—') . '</span>', '');
            ?>
        </section>

        <?php self::sales_chart($c); ?>

        <section class="gps-rd-card" aria-labelledby="gps-rd-att-h" data-gps-rd-attendees>
            <div class="gps-rd-card__head">
                <h2 id="gps-rd-att-h"><?php
                    /* translators: %s: number of attendees */
                    echo esc_html(sprintf(__('Attendees · %s', 'gps-courses'), number_format_i18n($counts['all']))); ?></h2>
                <div class="gps-rd-presets" role="group" aria-label="<?php esc_attr_e('Filter attendees', 'gps-courses'); ?>">
                    <?php
                    $filters = [
                        ''           => __('All', 'gps-courses'),
                        'checked_in' => __('Checked in', 'gps-courses'),
                        'no_show'    => __('No-show', 'gps-courses'),
                        'upcoming'   => __('Upcoming', 'gps-courses'),
                        'cancelled'  => __('Cancelled', 'gps-courses'),
                        'unpaid'     => __('Not paid', 'gps-courses'),
                    ];
                    foreach ($filters as $key => $label):
                        $n = '' === $key ? $counts['all'] : $counts[$key];
                        if ('' !== $key && !$n && in_array($key, ['upcoming', 'unpaid'], true)) {
                            continue;
                        } ?>
                        <button type="button" data-gps-rd-filter="<?php echo esc_attr($key); ?>" aria-pressed="<?php echo '' === $key ? 'true' : 'false'; ?>"><?php echo esc_html($label); ?> <span class="gps-rd-num"><?php echo esc_html(number_format_i18n($n)); ?></span></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if ($tests): ?>
                <p class="gps-rd-muted"><?php
                    echo esc_html($show_test
                        /* translators: %d: test orders */
                        ? sprintf(_n('Showing %d ticket from test orders (not counted above).', 'Showing %d tickets from test orders (not counted above).', $tests, 'gps-courses'), $tests)
                        /* translators: %d: test orders */
                        : sprintf(_n('%d ticket from test orders hidden.', '%d tickets from test orders hidden.', $tests, 'gps-courses'), $tests)); ?>
                    <a href="<?php echo esc_url(self::url(['view' => 'course', 'id' => $c['id'], 'scope' => 'legacy' === $c['scope'] ? 'legacy' : null, 'test' => $show_test ? null : 1])); ?>"><?php echo esc_html($show_test ? __('Hide them', 'gps-courses') : __('Show them', 'gps-courses')); ?></a>
                </p>
            <?php endif; ?>
            <?php if (!$rows): ?>
                <p class="gps-rd-empty"><?php esc_html_e('No tickets for this course yet.', 'gps-courses'); ?></p>
            <?php else: ?>
            <div class="gps-rd-scroll">
                <table class="gps-rd-table">
                    <thead><tr>
                        <th scope="col"><?php esc_html_e('Attendee', 'gps-courses'); ?></th>
                        <th scope="col"><?php esc_html_e('Bought by', 'gps-courses'); ?></th>
                        <th scope="col"><?php esc_html_e('Ticket', 'gps-courses'); ?></th>
                        <th scope="col"><?php esc_html_e('Order', 'gps-courses'); ?></th>
                        <th scope="col"><?php esc_html_e('Check-in', 'gps-courses'); ?></th>
                        <th scope="col"><?php esc_html_e('Certificate', 'gps-courses'); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($rows as $r):
                        $state_labels = [
                            'checked_in' => ['is-good', self::when($r['checked_in_at'])],
                            'no_show'    => ['is-bad', __('No-show', 'gps-courses')],
                            'upcoming'   => ['is-muted', __('Upcoming', 'gps-courses')],
                            'cancelled'  => ['is-muted', __('Cancelled', 'gps-courses')],
                            'unpaid'     => ['is-warn', __('Order not paid', 'gps-courses')],
                        ];
                        $st = $state_labels[$r['state']];
                        $same_buyer = strtolower($r['buyer_email']) === strtolower($r['email']); ?>
                        <tr data-state="<?php echo esc_attr($r['state']); ?>">
                            <td class="gps-rd-course"><strong><?php echo esc_html($r['name'] ?: '—'); ?></strong>
                                <span><?php echo esc_html(implode(' · ', array_filter([$r['email'], $r['phone']]))); ?></span></td>
                            <td><?php echo $same_buyer ? '<span class="gps-rd-muted">' . esc_html__('Self', 'gps-courses') . '</span>' : esc_html($r['buyer_name'] ?: $r['buyer_email']); ?></td>
                            <td><?php echo esc_html($r['ticket_type'] ?: '—'); ?>
                                <?php if (null !== $r['price']): ?><span class="gps-rd-muted gps-rd-small gps-rd-block"><?php echo esc_html($r['price'] > 0 ? self::money($r['price']) : __('Complimentary', 'gps-courses')); ?></span><?php endif; ?></td>
                            <td class="gps-rd-nowrap">
                                <?php if ($r['order_url']): ?>
                                    <a href="<?php echo esc_url($r['order_url']); ?>">#<?php echo esc_html($r['order_number']); ?></a>
                                <?php elseif ($r['order_number']): ?>#<?php echo esc_html($r['order_number']); ?><?php else: ?>—<?php endif; ?>
                                <?php if ($r['order_status'] && !in_array($r['order_status'], ['completed'], true)): ?><span class="gps-rd-muted gps-rd-small gps-rd-block"><?php echo esc_html(function_exists('wc_get_order_status_name') ? wc_get_order_status_name($r['order_status']) : $r['order_status']); ?></span><?php endif; ?>
                                <?php if ($r['test']): ?><span class="gps-rd-chip is-warn"><?php esc_html_e('Test', 'gps-courses'); ?></span><?php endif; ?>
                            </td>
                            <td><span class="gps-rd-chip <?php echo esc_attr($st[0]); ?>"><?php echo esc_html($st[1]); ?></span></td>
                            <td><?php
                                if ($r['cert_sent']) {
                                    /* translators: %s: date */
                                    echo esc_html(sprintf(__('Sent %s', 'gps-courses'), date_i18n('M j, Y', strtotime($r['cert_sent']))));
                                } elseif ($r['cert']) {
                                    esc_html_e('Generated, not sent', 'gps-courses');
                                } else {
                                    echo '<span class="gps-rd-muted">—</span>';
                                } ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="gps-rd-empty" data-gps-rd-none hidden><?php esc_html_e('No attendee matches.', 'gps-courses'); ?></p>
            <?php endif; ?>
        </section>
        <?php
    }

    /** Cumulative seats sold by day, inline SVG. */
    protected static function sales_chart(array $c) {
        $pts = $c['sales'];
        ?>
        <section class="gps-rd-card" aria-labelledby="gps-rd-sales-h">
            <h2 id="gps-rd-sales-h"><?php esc_html_e('Sales over time', 'gps-courses'); ?> <span class="gps-rd-muted"><?php esc_html_e('· cumulative seats sold', 'gps-courses'); ?></span></h2>
            <?php if (!$pts): ?>
                <p class="gps-rd-empty"><?php esc_html_e('No seats sold yet.', 'gps-courses'); ?></p>
            <?php else:
                $first = strtotime($pts[0]['date']);
                $last_date = end($pts);
                $end = strtotime($last_date['date']);
                if ($c['start'] && strtotime($c['start']) > $end && strtotime($c['start']) <= strtotime(current_time('Y-m-d'))) {
                    $end = strtotime($c['start']);
                }
                $span = max(1, $end - $first);
                $max = max(1, $last_date['seats']);
                $coords = ['0,150'];
                $prev_y = 150;
                foreach ($pts as $p) {
                    $x = round((strtotime($p['date']) - $first) / $span * 1000, 1);
                    $y = round(150 - ($p['seats'] / $max * 140), 1);
                    $coords[] = $x . ',' . $prev_y; // step
                    $coords[] = $x . ',' . $y;
                    $prev_y = $y;
                }
                $coords[] = '1000,' . $prev_y;
                $line = implode(' ', $coords);
                $aria = sprintf(
                    /* translators: 1: seats, 2: first sale date, 3: last sale date */
                    __('Cumulative seats sold: %1$s seats between %2$s and %3$s.', 'gps-courses'),
                    number_format_i18n($last_date['seats']),
                    date_i18n('M j, Y', $first),
                    date_i18n('M j, Y', strtotime($last_date['date']))
                ); ?>
                <div class="gps-rd-line" role="img" aria-label="<?php echo esc_attr($aria); ?>">
                    <svg viewBox="0 0 1000 150" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                        <polygon points="<?php echo esc_attr('0,150 ' . $line . ' 1000,150'); ?>" class="gps-rd-line__area"></polygon>
                        <polyline points="<?php echo esc_attr($line); ?>" class="gps-rd-line__stroke" vector-effect="non-scaling-stroke"></polyline>
                    </svg>
                </div>
                <div class="gps-rd-line__axis"><span><?php echo esc_html(date_i18n('M j, Y', $first)); ?></span><span><?php echo esc_html(sprintf(/* translators: %s: seats */ __('%s seats', 'gps-courses'), number_format_i18n($last_date['seats']))); ?></span><span><?php echo esc_html(date_i18n('M j, Y', $end)); ?></span></div>
            <?php endif; ?>
        </section>
        <?php
    }
}
