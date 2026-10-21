<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * My Account learning tabs in the dashboard design:
 *
 *  - My Courses (gps-courses): every ticket the user attends, upcoming (ticket,
 *    QR, calendar, directions) and past (check-in and certificate). Replaces
 *    the old My Tickets and Attendance History tabs, which now redirect here
 *    (ticket downloads keep working on any account URL);
 *  - Monthly Seminars (gps-seminars): progress, next session, every session's
 *    status and single-session tickets;
 *  - CE Credits & Certificates (gps-ce-credits): totals per year, certificates
 *    and the credit history;
 *  - Addresses (myaccount/my-address.php) as cards.
 *
 * Reversible: GPS Courses › Settings › Course page › "My Account tabs" =
 * Classic (default) | GPS design. Administrators can preview with
 * ?gps_account_v2=1 and see a customer's tabs with ?gps_view_as=<user id>.
 */
class Account_Tabs {

    const OPT        = 'gps_account_tabs';  // classic | gps
    const QUERY_ARG  = 'gps_account_v2';
    const VIEW_AS    = 'gps_view_as';
    const ENDPOINTS  = ['gps-courses', 'gps-seminars', 'gps-ce-credits'];
    const RETIRED    = ['gps-tickets', 'gps-attendance'];

    public static function init() {
        add_action('wp', [__CLASS__, 'swap_renderers']);
        add_action('template_redirect', [__CLASS__, 'redirect_retired'], 20);
        add_filter('woocommerce_account_menu_items', [__CLASS__, 'menu_items'], 60);
        add_filter('wc_get_template', [__CLASS__, 'locate_template'], 30, 2);
        add_filter('woocommerce_get_endpoint_url', [__CLASS__, 'keep_admin_args'], 20, 4);
        add_filter('body_class', function ($classes) {
            if (function_exists('is_account_page') && is_account_page() && self::enabled()) {
                $classes[] = 'gps-account-v2';
            }
            return $classes;
        });
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('gpsc_course_page_settings_rows', [__CLASS__, 'settings_rows']);
    }

    /* ============================================================
     * Switch
     * ============================================================ */

    public static function site_mode() {
        return 'gps' === get_option(self::OPT, 'classic') ? 'gps' : 'classic';
    }

    /** true / false from ?gps_account_v2 for administrators, null otherwise. */
    public static function preview_flag() {
        if (!isset($_GET[self::QUERY_ARG]) || !current_user_can('manage_options')) {
            return null;
        }
        return '0' !== sanitize_key(wp_unslash($_GET[self::QUERY_ARG]));
    }

    public static function enabled() {
        if (!is_user_logged_in()) {
            return false;
        }
        $preview = self::preview_flag();
        return null !== $preview ? $preview : 'gps' === self::site_mode();
    }

    /** Whose tabs to show: the user, or (administrators) ?gps_view_as. */
    public static function user_id() {
        if (isset($_GET[self::VIEW_AS]) && current_user_can('manage_options')) {
            $id = absint($_GET[self::VIEW_AS]);
            if ($id && get_userdata($id)) {
                return $id;
            }
        }
        return get_current_user_id();
    }

    /** Account URL that keeps an administrator's preview / view-as arguments. */
    public static function url($endpoint, $args = []) {
        $url = 'dashboard' === $endpoint ? wc_get_page_permalink('myaccount') : wc_get_account_endpoint_url($endpoint);
        if (current_user_can('manage_options')) {
            foreach ([self::QUERY_ARG, self::VIEW_AS] as $key) {
                if (isset($_GET[$key])) {
                    $args[$key] = sanitize_key(wp_unslash($_GET[$key]));
                }
            }
        }
        return $args ? add_query_arg($args, $url) : $url;
    }

    public static function swap_renderers() {
        if (!self::enabled()) {
            return;
        }
        $legacy = [
            'gps-courses'    => 'my_courses_content',
            'gps-seminars'   => 'my_seminars_content',
            'gps-ce-credits' => 'ce_credits_content',
        ];
        foreach ($legacy as $endpoint => $method) {
            remove_action('woocommerce_account_' . $endpoint . '_endpoint', [__NAMESPACE__ . '\\Woo', $method]);
            add_action('woocommerce_account_' . $endpoint . '_endpoint', function () use ($endpoint) {
                self::render($endpoint);
            });
        }
    }

    /** Old My Tickets / Attendance History → My Courses (ticket downloads still work). */
    public static function redirect_retired() {
        if (!self::enabled() || isset($_GET['download_ticket']) || !function_exists('is_account_page') || !is_account_page()) {
            return;
        }
        global $wp;
        foreach (self::RETIRED as $endpoint) {
            // Registered with add_rewrite_endpoint() only, so is_wc_endpoint_url() never sees them
            if (isset($wp->query_vars[$endpoint])) {
                wp_safe_redirect(self::url('gps-courses'), 302);
                exit;
            }
        }
    }

    /** Administrators previewing: menu links keep ?gps_account_v2 / ?gps_view_as. */
    public static function keep_admin_args($url, $endpoint, $value, $permalink) {
        if (is_admin() || !current_user_can('manage_options') || (!isset($_GET[self::QUERY_ARG]) && !isset($_GET[self::VIEW_AS]))) {
            return $url;
        }
        $args = [];
        foreach ([self::QUERY_ARG, self::VIEW_AS] as $key) {
            if (isset($_GET[$key])) {
                $args[$key] = sanitize_key(wp_unslash($_GET[$key]));
            }
        }
        return add_query_arg($args, $url);
    }

    public static function menu_items($items) {
        if (!self::enabled()) {
            return $items;
        }
        foreach (self::RETIRED as $endpoint) {
            unset($items[$endpoint]);
        }
        if (isset($items['gps-ce-credits'])) {
            $items['gps-ce-credits'] = __('CE Credits & Certificates', 'gps-courses');
        }
        return $items;
    }

    public static function locate_template($template, $name) {
        if (!in_array($name, ['myaccount/my-address.php', 'myaccount/payment-methods.php'], true) || !self::enabled()) {
            return $template;
        }
        $ours = GPSC_PATH . 'templates/' . $name;
        return file_exists($ours) ? $ours : $template;
    }

    /** Echo one tab (templates/myaccount/<endpoint>.php). */
    public static function render($endpoint) {
        if (!in_array($endpoint, self::ENDPOINTS, true)) {
            return;
        }
        $uid  = self::user_id();
        $file = GPSC_PATH . 'templates/myaccount/' . $endpoint . '.php';
        if (!file_exists($file)) {
            return;
        }
        switch ($endpoint) {
            case 'gps-courses':
                $d = self::courses($uid);
                break;
            case 'gps-seminars':
                $d = self::seminars($uid);
                break;
            default:
                $d = self::credits($uid);
        }
        $view_as = $uid !== get_current_user_id() ? get_userdata($uid) : null;
        include $file;
    }

    /* ============================================================
     * Settings (row in Settings › Course page)
     * ============================================================ */

    public static function register_settings() {
        register_setting('gps_course_page_settings', self::OPT, [
            'type' => 'string', 'default' => 'classic',
            'sanitize_callback' => function ($v) { return 'gps' === $v ? 'gps' : 'classic'; },
        ]);
    }

    public static function settings_rows() {
        $mode = self::site_mode();
        ?>
        <tr>
            <th scope="row"><label for="gps-account-tabs"><?php esc_html_e('My Account tabs', 'gps-courses'); ?></label></th>
            <td>
                <select id="gps-account-tabs" name="<?php echo esc_attr(self::OPT); ?>">
                    <option value="classic" <?php selected($mode, 'classic'); ?>><?php esc_html_e('Classic tables (5 tabs)', 'gps-courses'); ?></option>
                    <option value="gps" <?php selected($mode, 'gps'); ?>><?php esc_html_e('GPS design (My Courses, Monthly Seminars, CE Credits & Certificates)', 'gps-courses'); ?></option>
                </select>
                <p class="description">
                    <?php esc_html_e('GPS design: My Tickets and Attendance History move into My Courses (their links redirect there). Administrators: add ?gps_account_v2=1 to preview and ?gps_view_as=<user ID> to see a customer\'s tabs.', 'gps-courses'); ?>
                    <?php if (function_exists('wc_get_account_endpoint_url')) : ?>
                        <a href="<?php echo esc_url(add_query_arg(self::QUERY_ARG, '1', wc_get_account_endpoint_url('gps-courses'))); ?>" target="_blank" rel="noopener"><?php esc_html_e('Preview', 'gps-courses'); ?></a>
                    <?php endif; ?>
                </p>
            </td>
        </tr>
        <?php
    }

    /* ============================================================
     * Data
     * ============================================================ */

    /** Tickets the user attends: theirs (not handed to someone else) or designated to them. */
    public static function courses($uid) {
        global $wpdb;
        $today = current_time('Y-m-d');
        $user  = get_userdata($uid);
        $email = $user ? strtolower($user->user_email) : '';

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.id, t.ticket_code, t.event_id, t.attendee_name, t.attendee_email, t.qr_code_path, t.status, t.user_id, t.designated_attendee_id,
                    p.post_title, p.post_status,
                    s.meta_value AS start_date, e.meta_value AS end_date,
                    (SELECT MIN(a.checked_in_at) FROM {$wpdb->prefix}gps_attendance a WHERE a.ticket_id = t.id) AS checked_in_at,
                    (SELECT c.id FROM {$wpdb->prefix}gps_certificates c WHERE c.ticket_id = t.id ORDER BY c.generated_at DESC LIMIT 1) AS cert_id
             FROM {$wpdb->prefix}gps_tickets t
             JOIN {$wpdb->posts} p ON p.ID = t.event_id
             LEFT JOIN {$wpdb->postmeta} s ON s.post_id = t.event_id AND s.meta_key = '_gps_start_date'
             LEFT JOIN {$wpdb->postmeta} e ON e.post_id = t.event_id AND e.meta_key = '_gps_end_date'
             WHERE (t.user_id = %d OR t.designated_attendee_id = %d)
               AND t.status <> 'cancelled'
             ORDER BY s.meta_value DESC, t.id DESC",
            $uid, $uid
        ));

        $upcoming = [];
        $past     = [];
        $cert_base = self::url('gps-ce-credits');
        foreach ((array) $rows as $r) {
            $event = (int) $r->event_id;
            $start = substr((string) $r->start_date, 0, 10);
            $end   = $r->end_date ? substr((string) $r->end_date, 0, 10) : $start;
            $title = (string) $r->post_title;
            $url   = 'publish' === $r->post_status ? (string) get_permalink($event) : '';
            $loc   = Account_Dashboard::event_location($event);
            $t1    = (string) get_post_meta($event, '_gps_start_time', true);
            $t2    = (string) get_post_meta($event, '_gps_end_time', true);
            $item  = [
                'id'          => (int) $r->id,
                'title'       => $title,
                'url'         => $url,
                'start'       => $start,
                'end'         => $end,
                'when'        => Account_Dashboard::date_range($start, $end),
                'start_time'  => $t1,
                'end_time'    => $t2,
                'location'    => $loc,
                'ce'          => (float) get_post_meta($event, '_gps_ce_credits', true),
                'code'        => (string) $r->ticket_code,
                'qr'          => Account_Dashboard::qr_url((string) $r->qr_code_path),
                'attendee'    => (string) $r->attendee_name,
                // Bought for someone else: handed to another account, or in another person's name
                'for_other'   => ((int) $r->designated_attendee_id && (int) $r->designated_attendee_id !== (int) $uid)
                    || ('' !== $email && '' !== (string) $r->attendee_email && strtolower((string) $r->attendee_email) !== $email),
                'checked_in'  => (string) $r->checked_in_at,
                // The certificate belongs to the attendee: only they (or an admin) can download it
                'cert_url'    => ($r->cert_id && (!(int) $r->designated_attendee_id || (int) $r->designated_attendee_id === (int) $uid))
                    ? add_query_arg('download_certificate', (int) $r->cert_id, $cert_base) : '',
                'cert_other'  => $r->cert_id && (int) $r->designated_attendee_id && (int) $r->designated_attendee_id !== (int) $uid,
                'ticket_url'  => add_query_arg('download_ticket', (int) $r->id, self::url('gps-courses')),
                'calendar'    => $start ? Account_Dashboard::calendar_url($title, $start, $end, $t1, $t2, $loc, $url ?: home_url('/')) : '',
                'directions'  => $loc ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($loc) : '',
                'days'        => $start ? (int) floor((strtotime($start) - strtotime($today)) / DAY_IN_SECONDS) : null,
            ];
            // A ticket checked in before the course's current dates (or with a certificate)
            // belongs to an earlier run of the course: the course moved to new dates
            // while the old tickets stayed on it (before editions existed)
            $used = $r->cert_id || ($r->checked_in_at && '' !== $start && substr((string) $r->checked_in_at, 0, 10) < $start);
            if ($used) {
                $day           = substr((string) $r->checked_in_at, 0, 10);
                $item['when']  = $day ? date_i18n('M j, Y', strtotime($day)) : $item['when'];
                $item['start'] = $day ?: $start;
            }
            if (!$used && ('' === $start || $end >= $today)) {
                $upcoming[] = $item;
            } else {
                $past[] = $item;
            }
        }
        usort($past, function ($a, $b) { return strcmp($b['start'], $a['start']); });
        usort($upcoming, function ($a, $b) {
            if ('' === $a['start'] || '' === $b['start']) {
                return ('' === $a['start']) - ('' === $b['start']); // dateless last
            }
            return strcmp($a['start'], $b['start']);
        });

        return [
            'upcoming'    => $upcoming,
            'past'        => $past,
            'courses_url' => Account_Dashboard::courses_url(),
            'orders_url'  => self::url('orders'),
            'help_email'  => self::help_email(),
        ];
    }

    /** Seminar registrations (active and completed) with every session's status. */
    public static function seminars($uid) {
        global $wpdb;
        $today = current_time('Y-m-d');
        $regs  = $wpdb->get_results($wpdb->prepare(
            "SELECT r.*, p.post_title FROM {$wpdb->prefix}gps_seminar_registrations r
             LEFT JOIN {$wpdb->posts} p ON p.ID = r.seminar_id
             WHERE r.user_id = %d AND r.status IN ('active', 'completed', 'on_hold')
             ORDER BY (r.status = 'active') DESC, r.id DESC",
            $uid
        ));

        $out = [];
        foreach ((array) $regs as $reg) {
            $sid      = (int) $reg->seminar_id;
            $sessions = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}gps_seminar_sessions WHERE seminar_id = %d ORDER BY session_date ASC, session_time_start ASC",
                $sid
            ));
            $att = [];
            foreach ((array) $wpdb->get_results($wpdb->prepare(
                "SELECT session_id, credits_awarded, is_makeup, checked_in_at FROM {$wpdb->prefix}gps_seminar_attendance WHERE registration_id = %d AND attended = 1",
                (int) $reg->id
            )) as $a) {
                $att[(int) $a->session_id] = $a;
            }

            $since   = substr((string) ($reg->start_session_date ?: $reg->registration_date), 0, 10);
            $rows    = [];
            $next    = null;
            $missed  = 0;
            $credits = 0.0;
            foreach ((array) $sessions as $s) {
                $date = (string) $s->session_date;
                if (isset($att[(int) $s->id])) {
                    $status   = !empty($att[(int) $s->id]->is_makeup) ? 'makeup' : 'attended';
                    $credits += (float) $att[(int) $s->id]->credits_awarded;
                } elseif ($since && $date < $since) {
                    $status = 'before';
                } elseif ($date < $today) {
                    $status = 'active' === $reg->status ? 'missed' : 'closed';
                    $missed += 'missed' === $status ? 1 : 0;
                } elseif (!$next && 'active' === $reg->status) {
                    $status = 'next';
                } else {
                    $status = 'upcoming';
                }
                $row = [
                    'n'      => (int) $s->session_number,
                    'topic'  => (string) $s->topic,
                    'date'   => $date,
                    'when'   => date_i18n('D, M j, Y', strtotime($date)) . self::time_range($date, (string) $s->session_time_start, (string) $s->session_time_end),
                    'status' => $status,
                    'credits'=> isset($att[(int) $s->id]) ? (float) $att[(int) $s->id]->credits_awarded : 0.0,
                ];
                if ('next' === $status) {
                    $location = (string) apply_filters('gps_seminar_location', 'GPS Dental Training Center · 6320 Sugarloaf Parkway, Duluth, GA 30097', $sid);
                    $t1 = ($s->session_time_start && '00:00:00' !== $s->session_time_start) ? substr((string) $s->session_time_start, 0, 5) : '';
                    $t2 = ($t1 && $s->session_time_end && '00:00:00' !== $s->session_time_end) ? substr((string) $s->session_time_end, 0, 5) : '';
                    $next = $row + [
                        'location' => $location,
                        'calendar' => Account_Dashboard::calendar_url(
                            /* translators: 1: session number, 2: topic */
                            sprintf(__('Monthly Seminar · Session %1$d%2$s', 'gps-courses'), (int) $s->session_number, $s->topic ? ': ' . $s->topic : ''),
                            $date, $date, $t1, $t2, $location, home_url('/')
                        ),
                    ];
                }
                $rows[] = $row;
            }

            $completed = (int) $reg->sessions_completed;
            $total     = max(10, $completed + (int) $reg->sessions_remaining);
            // Progress dots: the sessions since the registration started
            $dots = array_slice(array_values(array_filter(array_map(function ($r) { return $r['status']; }, $rows), function ($st) {
                return 'before' !== $st;
            })), 0, $total);
            $dots = array_pad($dots, $total, 'upcoming');

            $year = (int) current_time('Y');
            $out[] = [
                'id'          => (int) $reg->id,
                'title'       => (string) $reg->post_title,
                'status'      => (string) $reg->status,
                'enrolled'    => $reg->registration_date ? date_i18n('M j, Y', strtotime($reg->registration_date)) : '',
                'completed'   => $completed,
                'total'       => $total,
                'credits'     => $credits,
                'max_credits' => $total * 2,
                'makeup_used' => (bool) $reg->makeup_used,
                'missed'      => $missed,
                'next_cert'   => date_i18n('M j, Y', strtotime($today <= $year . '-06-30' ? $year . '-06-30' : $year . '-12-31')),
                'qr'          => Account_Dashboard::qr_url((string) $reg->qr_code_path),
                'code'        => (string) $reg->qr_code,
                'next'        => $next,
                'sessions'    => $rows,
                'dots'        => $dots,
                'url'         => self::seminar_url($sid),
            ];
        }

        $singles = class_exists(__NAMESPACE__ . '\\Session_Tickets') ? (array) Session_Tickets::get_user_session_tickets($uid) : [];

        return [
            'registrations' => $out,
            'singles'       => array_map(function ($t) {
                return [
                    'title'   => (string) $t->seminar_title,
                    'n'       => (int) $t->session_number,
                    'topic'   => (string) $t->topic,
                    'when'    => date_i18n('M j, Y', strtotime($t->session_date)) . self::time_range((string) $t->session_date, (string) $t->session_time_start, (string) $t->session_time_end),
                    'ce'      => (float) $t->ce_credits,
                    'code'    => (string) $t->ticket_code,
                    'checked' => !empty($t->checked_in_at),
                    'past'    => (string) $t->session_date < current_time('Y-m-d'),
                ];
            }, $singles),
            'seminar_url'   => self::seminar_url(0),
            'help_email'    => self::help_email(),
        ];
    }

    public static function credits($uid) {
        global $wpdb;
        $l      = $wpdb->prefix . 'gps_ce_ledger';
        $years  = $wpdb->get_results($wpdb->prepare(
            "SELECT YEAR(awarded_at) AS y, SUM(credits) AS c FROM {$l} WHERE user_id = %d GROUP BY YEAR(awarded_at) ORDER BY y DESC",
            $uid
        ));
        $types  = [
            'earned'     => __('Earned', 'gps-courses'),
            'adjustment' => __('Adjustment', 'gps-courses'),
            'revoked'    => __('Revoked', 'gps-courses'),
        ];
        $ledger = [];
        foreach ((array) Credits::get_ledger($uid) as $e) {
            $event = (int) $e->event_id;
            $type  = (string) $e->transaction_type;
            $type  = in_array($type, ['attendance', 'certificate', ''], true) ? 'earned' : $type;
            $ledger[] = [
                'date'   => $e->awarded_at ? date_i18n('M j, Y', strtotime($e->awarded_at)) : '',
                'title'  => $event ? get_the_title($event) : '',
                'url'    => $event && 'publish' === get_post_status($event) && 'gps_event' === get_post_type($event) ? (string) get_permalink($event) : '',
                'notes'  => (string) $e->notes,
                'type'   => $type,
                'label'  => isset($types[$type]) ? $types[$type] : ucwords(str_replace('_', ' ', $type)),
                'credits'=> (float) $e->credits,
            ];
        }

        $certs = Account_Dashboard::certificates($uid);
        foreach ($certs as &$c) {
            $c['url']  = add_query_arg('download_certificate', $c['id'], self::url('gps-ce-credits'));
            $c['date'] = $c['generated'] ? date_i18n('M j, Y', strtotime($c['generated'])) : '';
        }
        unset($c);

        return [
            'total'        => (float) Credits::get_total($uid),
            'years'        => array_map(function ($y) { return ['year' => (int) $y->y, 'credits' => (float) $y->c]; }, (array) $years),
            'certificates' => $certs,
            'ledger'       => $ledger,
            'courses_url'  => Account_Dashboard::courses_url(),
            'validate_url' => apply_filters('gps_certificate_validation_url', home_url('/certificate/')),
        ];
    }

    /* ============================================================
     * Helpers
     * ============================================================ */

    /** " · 6:00 PM – 8:00 PM", or '' without a start time. */
    protected static function time_range($date, $start, $end) {
        if ('' === $start || '00:00:00' === $start) {
            return '';
        }
        $fmt = get_option('time_format');
        $t1  = date_i18n($fmt, strtotime($date . ' ' . $start));
        $t2  = ('' !== $end && '00:00:00' !== $end) ? date_i18n($fmt, strtotime($date . ' ' . $end)) : '';
        return ' · ' . $t1 . ($t2 ? ' – ' . $t2 : '');
    }

    /** The seminar's product page (or the first seminar product). */
    protected static function seminar_url($seminar_id) {
        $pid = $seminar_id ? (int) get_post_meta($seminar_id, '_gps_seminar_product_id', true) : 0;
        if ($pid && 'publish' === get_post_status($pid)) {
            return (string) get_permalink($pid);
        }
        return class_exists(__NAMESPACE__ . '\\About_Page') ? About_Page::seminar_url() : '';
    }

    protected static function help_email() {
        return (string) apply_filters('gps_account_help_email', get_option('woocommerce_email_from_address') ?: get_option('admin_email'));
    }

    public static function num($n) {
        return Account_Dashboard::num($n);
    }
}
