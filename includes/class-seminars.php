<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Monthly Seminars Management
 *
 * Handles GPS Monthly Seminars - a 10-session program with one-time $750 payment,
 * automatic CE credits (2 per session), and comprehensive tracking.
 */
class Seminars {

    /**
     * Initialize seminars functionality
     */
    public static function init() {
        // Admin hooks
        add_action('admin_menu', [__CLASS__, 'add_admin_menu']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_assets']);

        // AJAX handlers
        add_action('wp_ajax_gps_create_seminar_session', [__CLASS__, 'ajax_create_session']);
        add_action('wp_ajax_gps_delete_seminar_session', [__CLASS__, 'ajax_delete_session']);
        add_action('wp_ajax_gps_update_seminar_session', [__CLASS__, 'ajax_update_session']);
        add_action('wp_ajax_gps_get_seminar_stats', [__CLASS__, 'ajax_get_stats']);

        // Registrants › Resend QR (the welcome email with the check-in code)
        add_action('admin_post_' . self::ACTION_RESEND_QR, [__CLASS__, 'handle_resend_qr']);
    }

    /**
     * Add admin menu pages
     */
    public static function add_admin_menu() {
        add_submenu_page(
            'gps-dashboard',
            __('Seminars Overview', 'gps-courses'),
            __('Monthly Seminars', 'gps-courses'),
            'manage_options',
            'gps-seminars',
            [__CLASS__, 'render_seminars_page']
        );

        add_submenu_page(
            'gps-dashboard',
            __('Registrants', 'gps-courses'),
            __('Seminar Registrants', 'gps-courses'),
            'manage_options',
            'gps-seminar-registrants',
            [__CLASS__, 'render_registrants_page']
        );

        add_submenu_page(
            'gps-dashboard',
            __('Seminar Sessions', 'gps-courses'),
            __('Session Attendance', 'gps-courses'),
            'manage_options',
            'gps-seminar-attendance',
            [__CLASS__, 'render_attendance_page']
        );

        add_submenu_page(
            'gps-dashboard',
            __('Waitlist', 'gps-courses'),
            __('Seminar Waitlist', 'gps-courses'),
            'manage_options',
            'gps-seminar-waitlist',
            [__CLASS__, 'render_waitlist_page']
        );

        add_submenu_page(
            'gps-dashboard',
            __('Seminar Reports', 'gps-courses'),
            __('Seminar Reports', 'gps-courses'),
            'manage_options',
            'gps-seminar-reports',
            [__CLASS__, 'render_reports_page']
        );

        // Seminar Notifications moved to Emails › Schedule (Email_Hub)
    }

    /**
     * Enqueue admin assets
     */
    public static function enqueue_admin_assets($hook) {
        // Program editor (post.php / post-new.php for gps_seminar)
        if (in_array($hook, ['post.php', 'post-new.php'], true)) {
            $screen = function_exists('get_current_screen') ? get_current_screen() : null;
            if ($screen && 'gps_seminar' === $screen->post_type) {
                self::enqueue_look();
                $ed_css = GPSC_PATH . 'assets/css/admin-seminar-editor.css';
                $ed_js = GPSC_PATH . 'assets/js/admin-seminar-editor.js';
                wp_enqueue_style('gps-seminar-editor', GPSC_URL . 'assets/css/admin-seminar-editor.css', ['gps-settings'], file_exists($ed_css) ? (string) filemtime($ed_css) : GPSC_VERSION);
                // After post.js has bound the Publish box (the buttons are moved, not copied)
                wp_enqueue_script('gps-seminar-editor', GPSC_URL . 'assets/js/admin-seminar-editor.js', ['jquery', 'post'], file_exists($ed_js) ? (string) filemtime($ed_js) : GPSC_VERSION, true);
                wp_localize_script('gps-seminar-editor', 'gpsSeminarEditor', [
                    'currency' => html_entity_decode((string) (function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$'), ENT_QUOTES, 'UTF-8'),
                    'i18n' => [
                        'off'       => __('Off', 'gps-courses'),
                        'noPrice'   => __('no price', 'gps-courses'),
                        'publish'   => __('Publish program', 'gps-courses'),
                        'save'      => __('Update program', 'gps-courses'),
                        'saveDraft' => __('Save draft', 'gps-courses'),
                        'untitled'  => __('New program', 'gps-courses'),
                    ],
                ]);
            }
            return;
        }

        if (strpos($hook, 'gps-seminar') === false) {
            return;
        }

        // Overview, Registrants, Waitlist and Reports: the GPS admin look
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $look = in_array($page, self::LOOK_PAGES, true);
        if ($look) {
            self::enqueue_look();
        }

        // Check if CSS file exists before enqueuing
        $css_path = GPSC_PATH . 'assets/css/admin-seminars.css';
        if (file_exists($css_path)) {
            wp_enqueue_style(
                'gps-seminars-admin',
                GPSC_URL . 'assets/css/admin-seminars.css',
                $look ? ['gps-settings'] : [],
                (string) filemtime($css_path)
            );
        }

        // Session check-in: the check-in look, the camera library and its own script
        if ($hook === 'gps-courses_page_gps-seminar-attendance') {
            Attendance::enqueue_checkin_styles();
            Attendance::enqueue_checkin_kit();
            $ci_js = GPSC_PATH . 'assets/js/admin-seminar-checkin.js';
            wp_enqueue_script(
                'gps-seminar-checkin',
                GPSC_URL . 'assets/js/admin-seminar-checkin.js',
                ['jquery', 'html5-qrcode', 'gps-checkin-kit'],
                file_exists($ci_js) ? (string) filemtime($ci_js) : GPSC_VERSION,
                true
            );
            wp_localize_script('gps-seminar-checkin', 'gpsSeminarCheckin', [
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('gps_seminars_nonce'),
                'i18n' => [
                    'start_camera' => __('Start camera', 'gps-courses'),
                    'processing' => __('Processing...', 'gps-courses'),
                    'enter_code' => __('Please enter a QR code', 'gps-courses'),
                    'no_session' => __('No session selected', 'gps-courses'),
                    'failed' => __('Check-in failed', 'gps-courses'),
                    'connection' => __('Connection error. Please try again.', 'gps-courses'),
                    'problem' => __('Not checked in', 'gps-courses'),
                    'checked_in_name' => __('Checked in: %s', 'gps-courses'),
                    'welcome' => __('Welcome, %s', 'gps-courses'),
                    'checked_in_at' => __('checked in at %s', 'gps-courses'),
                    'already' => __('Already checked in', 'gps-courses'),
                    'already_sub' => __('Already checked in to this session', 'gps-courses'),
                    'at_time' => __('at %s', 'gps-courses'),
                    'session_n' => __('Session %1$d of %2$d', 'gps-courses'),
                    'credits' => __('%s CE', 'gps-courses'),
                    'makeup' => __('Makeup', 'gps-courses'),
                    'package' => __('Seminar', 'gps-courses'),
                    'individual' => __('Session ticket', 'gps-courses'),
                    'manual' => __('Found by name', 'gps-courses'),
                    'scan' => __('Scanned', 'gps-courses'),
                    'check_in' => __('Check in', 'gps-courses'),
                    'confirm' => __('Check in %s?', 'gps-courses'),
                    'progress' => __('%d / 10 sessions', 'gps-courses'),
                    'nobody' => __('Everyone is checked in.', 'gps-courses'),
                    'no_match' => __('Nobody matches.', 'gps-courses'),
                    'no_checkins' => __('No check-ins yet.', 'gps-courses'),
                    'guest' => __('Guest', 'gps-courses'),
                    'n_waiting' => __('%d not checked in', 'gps-courses'),
                ],
            ]);
        }

        // Check if JS file exists before enqueuing
        $js_path = GPSC_PATH . 'assets/js/admin-seminars.js';
        if (file_exists($js_path)) {
            $dependencies = ['jquery', 'jquery-ui-datepicker'];

            // Add html5-qrcode dependency for attendance page
            if ($hook === 'gps-courses_page_gps-seminar-attendance') {
                $dependencies[] = 'html5-qrcode';
            }

            wp_enqueue_script(
                'gps-seminars-admin',
                GPSC_URL . 'assets/js/admin-seminars.js',
                $dependencies,
                (string) filemtime($js_path),
                true
            );

            wp_localize_script('gps-seminars-admin', 'gpsSeminars', [
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('gps_seminars_nonce'),
                // Waitlist actions (gps_notify_waitlist / gps_remove_from_waitlist) check this one
                'courses_nonce' => 'gps-seminar-waitlist' === $page ? wp_create_nonce('gps_courses_nonce') : '',
                'i18n' => [
                    'notify_next_confirm' => __('Notify the next person on the waitlist?', 'gps-courses'),
                    'notify_confirm' => __('Notify this person?', 'gps-courses'),
                    'remove_confirm' => __('Remove this person from the waitlist?', 'gps-courses'),
                    'notifying' => __('Notifying...', 'gps-courses'),
                    'removing' => __('Removing...', 'gps-courses'),
                    'error' => __('An error occurred. Please try again.', 'gps-courses'),
                    'starting' => __('Starting...', 'gps-courses'),
                    'start_camera' => __('Start Camera Scanner', 'gps-courses'),
                    'stop_camera' => __('Stop Camera', 'gps-courses'),
                    'scanner_started' => __('Scanner started. Point camera at QR code.', 'gps-courses'),
                    'camera_error' => __('Camera access error', 'gps-courses'),
                    'scanner_stopped' => __('Scanner stopped.', 'gps-courses'),
                    'processing' => __('Processing...', 'gps-courses'),
                    'check_in_success' => __('Check-in Successful!', 'gps-courses'),
                    'check_in_failed' => __('Check-in Failed', 'gps-courses'),
                ],
            ]);
        }
    }

    /** Inter + the Settings look (admin-settings.css, #gps-settings). */
    public static function enqueue_look() {
        $set_css = GPSC_PATH . 'assets/css/admin-settings.css';
        wp_enqueue_style('gps-sm-font', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap', [], null);
        wp_enqueue_style('gps-settings', GPSC_URL . 'assets/css/admin-settings.css', ['gps-sm-font'], file_exists($set_css) ? (string) filemtime($set_css) : GPSC_VERSION);
    }

    /**
     * Get all seminars
     */
    public static function get_all_seminars($args = []) {
        $defaults = [
            'post_type' => 'gps_seminar',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'orderby' => 'meta_value_num',
            'meta_key' => '_gps_seminar_year',
            'order' => 'DESC',
        ];

        $args = wp_parse_args($args, $defaults);
        return get_posts($args);
    }

    /**
     * Get seminar by ID
     */
    public static function get_seminar($seminar_id) {
        $post = get_post($seminar_id);

        if (!$post || $post->post_type !== 'gps_seminar') {
            return null;
        }

        return [
            'id' => $post->ID,
            'title' => $post->post_title,
            'year' => get_post_meta($post->ID, '_gps_seminar_year', true),
            'capacity' => (int) get_post_meta($post->ID, '_gps_seminar_capacity', true) ?: 50,
            'enrolled_count' => self::get_enrollment_count($post->ID),
            'product_id' => get_post_meta($post->ID, '_gps_seminar_product_id', true),
            'status' => $post->post_status,
        ];
    }

    /**
     * Get enrollment count for a seminar
     */
    public static function get_enrollment_count($seminar_id) {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_registrations
             WHERE seminar_id = %d AND status IN ('active', 'completed')",
            $seminar_id
        ));
    }

    /**
     * Get sessions for a seminar
     */
    public static function get_sessions($seminar_id, $orderby = 'session_date ASC') {
        global $wpdb;

        $order_clause = $orderby === 'session_number' ? 'ORDER BY session_number ASC' : 'ORDER BY session_date ASC, session_time_start ASC';

        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_seminar_sessions
             WHERE seminar_id = %d
             {$order_clause}",
            $seminar_id
        ));
    }

    /**
     * Create a new session
     */
    public static function create_session($data) {
        global $wpdb;
        Course_Catalog::bump();

        $defaults = [
            'seminar_id' => 0,
            'session_number' => 1,
            'session_date' => '',
            'session_time_start' => '18:00:00',
            'session_time_end' => '20:00:00',
            'topic' => '',
            'description' => '',
            'capacity' => 50,
            'registered_count' => 0,
        ];

        $data = wp_parse_args($data, $defaults);

        $result = $wpdb->insert(
            $wpdb->prefix . 'gps_seminar_sessions',
            $data,
            ['%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d']
        );
        if ($result) {
            do_action('gpsc_seminar_sessions_changed', (int) $data['seminar_id']);
        }

        return $result ? $wpdb->insert_id : false;
    }

    /**
     * Update a session
     */
    public static function update_session($session_id, $data) {
        global $wpdb;
        Course_Catalog::bump();

        $result = $wpdb->update(
            $wpdb->prefix . 'gps_seminar_sessions',
            $data,
            ['id' => $session_id],
            null,
            ['%d']
        );
        do_action('gpsc_seminar_sessions_changed', self::session_seminar_id($session_id));
        return $result;
    }

    /**
     * Delete a session
     */
    public static function delete_session($session_id) {
        global $wpdb;
        Course_Catalog::bump();

        $seminar_id = self::session_seminar_id($session_id);
        $result = $wpdb->delete(
            $wpdb->prefix . 'gps_seminar_sessions',
            ['id' => $session_id],
            ['%d']
        );
        do_action('gpsc_seminar_sessions_changed', $seminar_id);
        return $result;
    }

    /** The seminar a session belongs to (0 if unknown). */
    public static function session_seminar_id($session_id) {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT seminar_id FROM {$wpdb->prefix}gps_seminar_sessions WHERE id = %d",
            $session_id
        ));
    }

    /**
     * Get next upcoming session for a seminar
     */
    public static function get_next_session($seminar_id) {
        global $wpdb;

        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_seminar_sessions
             WHERE seminar_id = %d
             AND session_date >= CURDATE()
             ORDER BY session_date ASC, session_time_start ASC
             LIMIT 1",
            $seminar_id
        ));
    }

    /**
     * Check if seminar is full
     */
    public static function is_full($seminar_id) {
        $seminar = self::get_seminar($seminar_id);
        return $seminar && $seminar['enrolled_count'] >= $seminar['capacity'];
    }

    /**
     * Get available spots
     */
    public static function get_available_spots($seminar_id) {
        $seminar = self::get_seminar($seminar_id);
        return $seminar ? max(0, $seminar['capacity'] - $seminar['enrolled_count']) : 0;
    }

    /**
     * AJAX: Create session
     */
    public static function ajax_create_session() {
        check_ajax_referer('gps_seminars_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $session_id = self::create_session($_POST);

        if ($session_id) {
            wp_send_json_success(['session_id' => $session_id]);
        } else {
            wp_send_json_error(['message' => __('Failed to create session', 'gps-courses')]);
        }
    }

    /**
     * AJAX: Delete session
     */
    public static function ajax_delete_session() {
        check_ajax_referer('gps_seminars_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $session_id = (int) $_POST['session_id'];
        $result = self::delete_session($session_id);

        if ($result) {
            wp_send_json_success();
        } else {
            wp_send_json_error(['message' => __('Failed to delete session', 'gps-courses')]);
        }
    }

    /**
     * AJAX: Update session
     */
    public static function ajax_update_session() {
        check_ajax_referer('gps_seminars_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $session_id = (int) $_POST['session_id'];
        unset($_POST['session_id'], $_POST['action'], $_POST['nonce']);

        $result = self::update_session($session_id, $_POST);

        if ($result !== false) {
            wp_send_json_success();
        } else {
            wp_send_json_error(['message' => __('Failed to update session', 'gps-courses')]);
        }
    }

    /**
     * AJAX: Get seminar stats
     */
    public static function ajax_get_stats() {
        check_ajax_referer('gps_seminars_nonce', 'nonce');

        $seminar_id = (int) $_POST['seminar_id'];
        $seminar = self::get_seminar($seminar_id);

        if (!$seminar) {
            wp_send_json_error(['message' => __('Seminar not found', 'gps-courses')]);
        }

        wp_send_json_success([
            'enrolled' => $seminar['enrolled_count'],
            'capacity' => $seminar['capacity'],
            'available' => self::get_available_spots($seminar_id),
            'sessions_count' => count(self::get_sessions($seminar_id)),
        ]);
    }

    /* ============================================================
     * Shared bits of the Seminars screens (GPS admin look)
     * ============================================================ */

    /** Admin pages drawn in the GPS admin look (#gps-settings.gps-sm). */
    const LOOK_PAGES = ['gps-seminars', 'gps-seminar-registrants', 'gps-seminar-waitlist', 'gps-seminar-reports'];

    /** admin-post.php action of the Registrants "Resend QR" button. */
    const ACTION_RESEND_QR = 'gps_seminar_resend_qr';

    /** Option 'yes' | 'no' (Settings › Monthly Seminars › Public visibility). */
    const OPT_PUBLIC = 'gps_seminars_public';

    /**
     * Is the Monthly Seminars program shown on the public site? 'no' pauses it
     * there (Seminar_Visibility and the public builders); data, admin screens,
     * check-in, certificates and current registrants keep working. Default 'yes'.
     */
    public static function is_public() {
        return (bool) apply_filters('gpsc_seminars_public', 'no' !== get_option(self::OPT_PUBLIC, 'yes'));
    }

    /**
     * Published programs, the current one first: a program whose sessions
     * run through today, then one marked Active, then one with sessions still
     * to come, then the rest; newest year first inside each group.
     *
     * @return array<int,array{id:int,title:string,year:string,capacity:int,enrolled:int,status:string,first:string,last:string,count:int,held:int}>
     */
    public static function programs() {
        global $wpdb;

        // Every published program, with or without a year set
        $posts = get_posts([
            'post_type'      => 'gps_seminar',
            'post_status'    => ['publish', 'future', 'draft', 'pending', 'private'],
            'posts_per_page' => -1,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ]);
        if (!$posts) {
            return [];
        }
        $ids = array_map(function ($p) { return (int) $p->ID; }, $posts);
        $today = current_time('Y-m-d');

        $ranges = [];
        foreach ((array) $wpdb->get_results($wpdb->prepare(
            "SELECT seminar_id, MIN(session_date) AS first_date, MAX(session_date) AS last_date, COUNT(*) AS n,
                    SUM(CASE WHEN session_date < %s THEN 1 ELSE 0 END) AS held
             FROM {$wpdb->prefix}gps_seminar_sessions
             WHERE seminar_id IN (" . implode(',', $ids) . ")
             GROUP BY seminar_id",
            $today
        )) as $row) {
            $ranges[(int) $row->seminar_id] = $row;
        }
        $enrolled = [];
        foreach ((array) $wpdb->get_results(
            "SELECT seminar_id, COUNT(*) AS n FROM {$wpdb->prefix}gps_seminar_registrations
             WHERE seminar_id IN (" . implode(',', $ids) . ") AND status IN ('active', 'completed')
             GROUP BY seminar_id"
        ) as $row) {
            $enrolled[(int) $row->seminar_id] = (int) $row->n;
        }

        $out = [];
        foreach ($posts as $p) {
            $id = (int) $p->ID;
            $r = isset($ranges[$id]) ? $ranges[$id] : null;
            $status = (string) get_post_meta($id, '_gps_seminar_status', true) ?: 'upcoming';
            $first = $r ? (string) $r->first_date : '';
            $last = $r ? (string) $r->last_date : '';
            $closed = in_array($status, ['completed', 'cancelled'], true);
            if ('publish' !== $p->post_status) {
                $rank = 4; // drafts and the like: pickable, never the current program
            } elseif ($first && $first <= $today && $last >= $today && !$closed) {
                $rank = 0;
            } elseif ('active' === $status) {
                $rank = 1;
            } elseif ($last && $last >= $today && !$closed) {
                $rank = 2;
            } else {
                $rank = 3;
            }
            $out[] = [
                'id'       => $id,
                'title'    => '' !== $p->post_title ? $p->post_title : __('(no title)', 'gps-courses'),
                'year'     => (string) get_post_meta($id, '_gps_seminar_year', true),
                'capacity' => (int) get_post_meta($id, '_gps_seminar_capacity', true) ?: 50,
                'enrolled' => isset($enrolled[$id]) ? $enrolled[$id] : 0,
                'status'   => $status,
                'first'    => $first,
                'last'     => $last,
                'count'    => $r ? (int) $r->n : 0,
                'held'     => $r ? (int) $r->held : 0,
                'rank'     => $rank,
                'draft'    => 'publish' !== $p->post_status,
            ];
        }
        usort($out, function ($a, $b) {
            if ($a['rank'] !== $b['rank']) {
                return $a['rank'] - $b['rank'];
            }
            if ((int) $a['year'] !== (int) $b['year']) {
                return (int) $b['year'] - (int) $a['year'];
            }
            return $b['id'] - $a['id'];
        });
        return $out;
    }

    /** ID of the program the screens open on (0 when there is none). */
    public static function current_program_id() {
        $programs = self::programs();
        return $programs ? (int) $programs[0]['id'] : 0;
    }

    /** Edit link of a WooCommerce order, HPOS or posts storage. */
    public static function order_edit_url($order_id) {
        $order_id = (int) $order_id;
        if (!$order_id) {
            return '';
        }
        if (class_exists('\Automattic\WooCommerce\Utilities\OrderUtil') && method_exists('\Automattic\WooCommerce\Utilities\OrderUtil', 'get_order_admin_edit_url')) {
            return (string) \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_edit_url($order_id);
        }
        return admin_url('post.php?post=' . $order_id . '&action=edit');
    }

    /** [tone, label] of a registration status. */
    public static function registration_pill($status) {
        $map = [
            'active'    => ['is-ok', __('Active', 'gps-courses')],
            'completed' => ['is-info', __('Completed', 'gps-courses')],
            'on_hold'   => ['is-warn', __('On hold', 'gps-courses')],
            'cancelled' => ['is-bad', __('Cancelled', 'gps-courses')],
        ];
        return isset($map[$status]) ? $map[$status] : ['', ucfirst(str_replace('_', ' ', (string) $status))];
    }

    /** [tone, label] of a program status (_gps_seminar_status). */
    public static function program_pill($status) {
        $map = [
            'upcoming'  => ['is-info', __('Upcoming', 'gps-courses')],
            'active'    => ['is-ok', __('Active', 'gps-courses')],
            'completed' => ['', __('Completed', 'gps-courses')],
            'cancelled' => ['is-bad', __('Cancelled', 'gps-courses')],
        ];
        return isset($map[$status]) ? $map[$status] : ['', ucfirst((string) $status)];
    }

    protected static function pill_html(array $pill) {
        return '<span class="gps-sm-pill ' . esc_attr($pill[0]) . '">' . esc_html($pill[1]) . '</span>';
    }

    protected static function ce_text($n) {
        return class_exists(__NAMESPACE__ . '\Credits') && method_exists(__NAMESPACE__ . '\Credits', 'format')
            ? Credits::format((float) $n)
            : rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
    }

    protected static function time_text($time) {
        $time = (string) $time;
        return '' !== $time ? date_i18n(get_option('time_format') ?: 'g:i A', strtotime('2000-01-01 ' . $time)) : '';
    }

    /** <option>s of the program select (current program first). */
    protected static function program_options(array $programs, $selected) {
        foreach ($programs as $p) {
            $label = $p['title'] . ($p['year'] && false === strpos($p['title'], $p['year']) ? ' (' . $p['year'] . ')' : '')
                . ($p['draft'] ? ' ' . __('(draft)', 'gps-courses') : '');
            echo '<option value="' . (int) $p['id'] . '"' . selected((int) $selected, (int) $p['id'], false) . '>' . esc_html($label) . '</option>';
        }
    }

    /** Opening of a screen: .wrap + #gps-settings + header. */
    protected static function open_screen($class, $title, $lead, $actions_html = '') {
        ?>
        <div class="wrap gps-sm-wrap">
            <div id="gps-settings" class="gps-sm <?php echo esc_attr($class); ?>">
                <header class="gps-sm-header">
                    <div class="gps-sm-header__text">
                        <h1 class="gps-set-h1"><?php echo esc_html($title); ?></h1>
                        <?php if ('' !== $lead) : ?><p class="gps-sm-lead"><?php echo esc_html($lead); ?></p><?php endif; ?>
                    </div>
                    <?php if ('' !== $actions_html) : ?><div class="gps-sm-header__actions"><?php echo $actions_html; // built from escaped parts ?></div><?php endif; ?>
                </header>
                <hr class="wp-header-end">
        <?php
    }

    protected static function close_screen() {
        echo '</div></div>';
    }

    /**
     * Render seminars overview page (admin.php?page=gps-seminars)
     */
    public static function render_seminars_page() {
        global $wpdb;

        $programs = self::programs();
        $add_url = admin_url('post-new.php?post_type=gps_seminar');
        $actions = '<a class="gps-set-btn gps-set-btn--primary gps-sm-btn" href="' . esc_url($add_url) . '">' . esc_html__('Add program', 'gps-courses') . '</a>';

        self::open_screen('gps-sm-overview', __('Monthly seminars', 'gps-courses'), __('GPS Dental Study Club: 10 sessions, 2 CE each.', 'gps-courses'), $actions);

        if (!$programs) {
            ?>
            <section class="gps-set-card gps-sm-card gps-sm-empty">
                <strong><?php esc_html_e('No programs yet', 'gps-courses'); ?></strong>
                <span><?php esc_html_e('Create the program, set its 10 sessions and link its WooCommerce product.', 'gps-courses'); ?></span>
                <a class="gps-set-btn gps-set-btn--primary gps-sm-btn" href="<?php echo esc_url($add_url); ?>"><?php esc_html_e('Add program', 'gps-courses'); ?></a>
            </section>
            <?php
            self::close_screen();
            return;
        }

        $cur = $programs[0];
        $id = (int) $cur['id'];
        $today = current_time('Y-m-d');
        $sessions = self::get_sessions($id, 'session_number');
        $by_number = [];
        $next = null;
        foreach ($sessions as $s) {
            $by_number[(int) $s->session_number] = $s;
        }
        foreach (self::get_sessions($id) as $s) { // by date
            if ((string) $s->session_date >= $today) {
                $next = $s;
                break;
            }
        }
        $att = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS n, COALESCE(SUM(is_makeup), 0) AS makeup, COALESCE(SUM(credits_awarded), 0) AS ce
             FROM {$wpdb->prefix}gps_seminar_attendance WHERE seminar_id = %d AND attended = 1",
            $id
        ));
        $expected = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_registrations WHERE seminar_id = %d AND status = 'active'",
            $id
        ));
        $recent = $wpdb->get_results($wpdb->prepare(
            "SELECT sr.*, u.display_name, u.user_email
             FROM {$wpdb->prefix}gps_seminar_registrations sr
             LEFT JOIN {$wpdb->users} u ON sr.user_id = u.ID
             WHERE sr.seminar_id = %d
             ORDER BY sr.registration_date DESC, sr.id DESC
             LIMIT 5",
            $id
        ));
        $fill = $cur['capacity'] > 0 ? min(100, round($cur['enrolled'] * 100 / $cur['capacity'])) : 0;
        $edit_url = get_edit_post_link($id) ?: admin_url('post.php?post=' . $id . '&action=edit');
        $reg_url = add_query_arg(['page' => 'gps-seminar-registrants', 'seminar_id' => $id], admin_url('admin.php'));
        $slots = max(10, $sessions ? max(array_keys($by_number)) : 0);
        ?>
        <section class="gps-set-card gps-sm-card gps-sm-program" aria-labelledby="gps-sm-pg-h">
            <div class="gps-sm-program__head">
                <div class="gps-sm-program__title">
                    <span class="gps-set-eyebrow"><?php esc_html_e('Current program', 'gps-courses'); ?></span>
                    <h2 id="gps-sm-pg-h"><?php echo esc_html($cur['title'] . ($cur['draft'] ? ' ' . __('(draft)', 'gps-courses') : '')); ?></h2>
                </div>
                <div class="gps-sm-program__actions">
                    <?php echo self::pill_html(self::program_pill($cur['status'])); ?>
                    <a class="gps-set-btn gps-set-btn--secondary gps-sm-btn" href="<?php echo esc_url($edit_url); ?>"><?php esc_html_e('Edit program', 'gps-courses'); ?></a>
                    <a class="gps-set-btn gps-set-btn--secondary gps-sm-btn" href="<?php echo esc_url($reg_url); ?>"><?php esc_html_e('Registrants', 'gps-courses'); ?></a>
                </div>
            </div>

            <div class="gps-sm-kpis" role="list">
                <div class="gps-sm-kpi" role="listitem">
                    <span class="gps-sm-kpi__label"><?php esc_html_e('Enrolled', 'gps-courses'); ?></span>
                    <span class="gps-sm-kpi__value"><?php echo (int) $cur['enrolled']; ?> <span class="gps-sm-kpi__of"><?php
                        /* translators: %d: seats */
                        echo esc_html(sprintf(__('of %d', 'gps-courses'), $cur['capacity']));
                    ?></span></span>
                    <span class="gps-sm-bar" aria-hidden="true"><span class="gps-sm-bar__fill" style="width:<?php echo (int) $fill; ?>%"></span></span>
                </div>
                <div class="gps-sm-kpi" role="listitem">
                    <span class="gps-sm-kpi__label"><?php esc_html_e('Sessions held', 'gps-courses'); ?></span>
                    <span class="gps-sm-kpi__value"><?php echo (int) $cur['held']; ?> <span class="gps-sm-kpi__of"><?php
                        echo esc_html(sprintf(__('of %d', 'gps-courses'), $slots));
                    ?></span></span>
                </div>
                <div class="gps-sm-kpi" role="listitem">
                    <span class="gps-sm-kpi__label"><?php esc_html_e('Check-ins', 'gps-courses'); ?></span>
                    <span class="gps-sm-kpi__value"><?php echo esc_html(number_format_i18n((int) $att->n)); ?></span>
                    <span class="gps-sm-kpi__sub"><?php
                        /* translators: %d: makeup check-ins */
                        echo esc_html(sprintf(_n('%d makeup', '%d makeup', (int) $att->makeup, 'gps-courses'), (int) $att->makeup));
                    ?></span>
                </div>
                <div class="gps-sm-kpi" role="listitem">
                    <span class="gps-sm-kpi__label"><?php esc_html_e('CE awarded', 'gps-courses'); ?></span>
                    <span class="gps-sm-kpi__value is-good"><?php echo esc_html(self::ce_text($att->ce)); ?></span>
                </div>
            </div>

            <div class="gps-sm-timeline">
                <h3 class="gps-sm-h3" id="gps-sm-tl-h"><?php esc_html_e('Sessions', 'gps-courses'); ?></h3>
                <ol class="gps-sm-timeline__list" aria-labelledby="gps-sm-tl-h">
                    <?php for ($n = 1; $n <= $slots; $n++) :
                        $s = isset($by_number[$n]) ? $by_number[$n] : null;
                        if (!$s) {
                            $state = 'is-none';
                            $state_label = __('not scheduled', 'gps-courses');
                        } elseif ($next && (int) $s->id === (int) $next->id) {
                            $state = 'is-next';
                            $state_label = (string) $s->session_date === $today ? __('today', 'gps-courses') : __('next', 'gps-courses');
                        } elseif ((string) $s->session_date < $today) {
                            $state = 'is-held';
                            $state_label = __('held', 'gps-courses');
                        } else {
                            $state = 'is-upcoming';
                            $state_label = __('upcoming', 'gps-courses');
                        }
                        $date = $s ? date_i18n('M j', strtotime($s->session_date)) : '—';
                        ?>
                        <li class="gps-sm-slot <?php echo esc_attr($state); ?>"<?php echo $s && $s->topic ? ' title="' . esc_attr($s->topic) . '"' : ''; ?>>
                            <strong><?php echo (int) $n; ?></strong>
                            <span><?php echo esc_html($date); ?></span>
                            <span class="screen-reader-text"><?php echo esc_html(($s && $s->topic ? $s->topic . ', ' : '') . $state_label); ?></span>
                        </li>
                    <?php endfor; ?>
                </ol>
                <div class="gps-sm-legend" aria-hidden="true">
                    <span class="gps-sm-legend__item is-held"><?php esc_html_e('Held', 'gps-courses'); ?></span>
                    <span class="gps-sm-legend__item is-next"><?php esc_html_e('Next', 'gps-courses'); ?></span>
                    <span class="gps-sm-legend__item is-upcoming"><?php esc_html_e('Upcoming', 'gps-courses'); ?></span>
                </div>
            </div>
        </section>

        <div class="gps-sm-row">
            <section class="gps-sm-next" aria-labelledby="gps-sm-nx-h">
                <?php if ($next) :
                    $is_today = (string) $next->session_date === $today;
                    $checkin_url = add_query_arg(['page' => 'gps-seminar-attendance', 'session_id' => (int) $next->id], admin_url('admin.php'));
                    $bits = [date_i18n('D, M j, Y', strtotime($next->session_date))];
                    if ($next->session_time_start) {
                        $bits[] = self::time_text($next->session_time_start);
                    }
                    /* translators: %d: people expected */
                    $bits[] = sprintf(_n('%d expected', '%d expected', $expected, 'gps-courses'), $expected);
                    ?>
                    <span class="gps-sm-next__eyebrow"><?php echo esc_html($is_today ? __('Today', 'gps-courses') : __('Next session', 'gps-courses')); ?></span>
                    <h2 id="gps-sm-nx-h"><?php
                        /* translators: %d: session number */
                        echo esc_html(sprintf(__('Session %d', 'gps-courses'), (int) $next->session_number) . ($next->topic ? ' · ' . $next->topic : ''));
                    ?></h2>
                    <span class="gps-sm-next__meta"><?php echo esc_html(implode(' · ', $bits)); ?></span>
                    <a class="gps-sm-next__btn" href="<?php echo esc_url($checkin_url); ?>"><?php esc_html_e('Open check-in', 'gps-courses'); ?></a>
                <?php else : ?>
                    <span class="gps-sm-next__eyebrow"><?php esc_html_e('Next session', 'gps-courses'); ?></span>
                    <h2 id="gps-sm-nx-h"><?php esc_html_e('No sessions ahead', 'gps-courses'); ?></h2>
                    <span class="gps-sm-next__meta"><?php echo esc_html($sessions ? __('Every session of this program has taken place.', 'gps-courses') : __('Add the session dates to the program.', 'gps-courses')); ?></span>
                    <a class="gps-sm-next__btn" href="<?php echo esc_url($edit_url); ?>"><?php esc_html_e('Edit program', 'gps-courses'); ?></a>
                <?php endif; ?>
            </section>

            <section class="gps-set-card gps-sm-card gps-sm-recent" aria-labelledby="gps-sm-rr-h">
                <div class="gps-sm-card__head">
                    <h2 id="gps-sm-rr-h"><?php esc_html_e('Latest registrations', 'gps-courses'); ?></h2>
                    <a class="gps-sm-link" href="<?php echo esc_url($reg_url); ?>"><?php esc_html_e('All registrants', 'gps-courses'); ?></a>
                </div>
                <?php if ($recent) : ?>
                    <ul class="gps-sm-people">
                        <?php foreach ($recent as $reg) : ?>
                            <li>
                                <span class="gps-sm-people__who">
                                    <strong><?php echo esc_html($reg->display_name ?: __('Guest', 'gps-courses')); ?></strong>
                                    <span class="gps-sm-sub"><?php echo esc_html((string) $reg->user_email); ?></span>
                                </span>
                                <span class="gps-sm-people__meta">
                                    <span class="gps-sm-sub"><?php echo esc_html($reg->registration_date ? date_i18n('M j, Y', strtotime($reg->registration_date)) : '—'); ?></span>
                                    <?php echo self::pill_html(self::registration_pill($reg->status)); ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else : ?>
                    <p class="gps-sm-muted"><?php esc_html_e('No registrations yet.', 'gps-courses'); ?></p>
                <?php endif; ?>
            </section>
        </div>

        <?php if (count($programs) > 1) : ?>
            <section class="gps-set-card gps-sm-card" aria-labelledby="gps-sm-op-h">
                <div class="gps-sm-card__head">
                    <h2 id="gps-sm-op-h"><?php esc_html_e('Other programs', 'gps-courses'); ?></h2>
                    <a class="gps-sm-link" href="<?php echo esc_url(admin_url('edit.php?post_type=gps_seminar')); ?>"><?php esc_html_e('All programs', 'gps-courses'); ?></a>
                </div>
                <div class="gps-sm-scroll" tabindex="0" role="region" aria-labelledby="gps-sm-op-h">
                    <table class="gps-sm-table gps-sm-table--compact">
                        <thead>
                            <tr>
                                <th scope="col"><?php esc_html_e('Program', 'gps-courses'); ?></th>
                                <th scope="col"><?php esc_html_e('Enrolled', 'gps-courses'); ?></th>
                                <th scope="col"><?php esc_html_e('Sessions held', 'gps-courses'); ?></th>
                                <th scope="col"><?php esc_html_e('Status', 'gps-courses'); ?></th>
                                <th scope="col" class="gps-sm-col-actions"><?php esc_html_e('Actions', 'gps-courses'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (array_slice($programs, 1) as $p) : ?>
                                <tr>
                                    <td>
                                        <span class="gps-sm-name"><?php echo esc_html($p['title'] . ($p['draft'] ? ' ' . __('(draft)', 'gps-courses') : '')); ?></span>
                                        <?php if ($p['year']) : ?><span class="gps-sm-sub"><?php echo esc_html($p['year']); ?></span><?php endif; ?>
                                    </td>
                                    <td><?php echo esc_html(sprintf(
                                        /* translators: 1: enrolled, 2: seats */
                                        __('%1$d of %2$d', 'gps-courses'), $p['enrolled'], $p['capacity'])); ?></td>
                                    <td><?php echo esc_html(sprintf(__('%1$d of %2$d', 'gps-courses'), $p['held'], $p['count'])); ?></td>
                                    <td><?php echo self::pill_html(self::program_pill($p['status'])); ?></td>
                                    <td class="gps-sm-col-actions">
                                        <div class="gps-sm-actions">
                                            <a class="gps-sm-action" href="<?php echo esc_url(get_edit_post_link($p['id']) ?: admin_url('post.php?post=' . $p['id'] . '&action=edit')); ?>"><?php esc_html_e('Edit', 'gps-courses'); ?><span class="screen-reader-text"> <?php echo esc_html($p['title']); ?></span></a>
                                            <a class="gps-sm-action" href="<?php echo esc_url(add_query_arg(['page' => 'gps-seminar-registrants', 'seminar_id' => $p['id']], admin_url('admin.php'))); ?>"><?php esc_html_e('Registrants', 'gps-courses'); ?><span class="screen-reader-text"> — <?php echo esc_html($p['title']); ?></span></a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif;

        self::close_screen();
    }

    /**
     * Render registrants page (admin.php?page=gps-seminar-registrants)
     */
    public static function render_registrants_page() {
        global $wpdb;

        $programs = self::programs();
        $selected = isset($_GET['seminar_id']) ? (int) $_GET['seminar_id'] : 0;
        $valid = array_map(function ($p) { return (int) $p['id']; }, $programs);
        if (!in_array($selected, $valid, true)) {
            $selected = $programs ? (int) $programs[0]['id'] : 0;
        }
        $statuses = [
            'active'    => __('Active', 'gps-courses'),
            'completed' => __('Completed', 'gps-courses'),
            'on_hold'   => __('On hold', 'gps-courses'),
            'cancelled' => __('Cancelled', 'gps-courses'),
        ];
        $status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
        if (!isset($statuses[$status])) {
            $status = '';
        }
        $search = isset($_GET['s']) ? trim(sanitize_text_field(wp_unslash($_GET['s']))) : '';

        $registrations = [];
        if ($selected) {
            $sql = "SELECT sr.*, u.display_name, u.user_email
                    FROM {$wpdb->prefix}gps_seminar_registrations sr
                    LEFT JOIN {$wpdb->users} u ON sr.user_id = u.ID
                    WHERE sr.seminar_id = %d";
            $args = [$selected];
            if ($status) {
                $sql .= ' AND sr.status = %s';
                $args[] = $status;
            }
            if ('' !== $search) {
                $like = '%' . $wpdb->esc_like($search) . '%';
                $sql .= ' AND (u.display_name LIKE %s OR u.user_email LIKE %s OR sr.qr_code LIKE %s)';
                array_push($args, $like, $like, $like);
            }
            $sql .= ' ORDER BY sr.registration_date DESC, sr.id DESC';
            $registrations = $wpdb->get_results($wpdb->prepare($sql, $args));
        }

        $actions = '';
        if ($selected && class_exists(__NAMESPACE__ . '\Report_Exports')) {
            // Report_Exports "seminars" dataset for this program, as a CSV download
            $actions = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="gps-sm-inline">'
                . '<input type="hidden" name="action" value="' . esc_attr(Report_Exports::ACTION) . '">'
                . wp_nonce_field(Report_Exports::NONCE, '_wpnonce', true, false)
                . '<input type="hidden" name="dataset" value="seminars">'
                . '<input type="hidden" name="scope" value="' . esc_attr('s:' . $selected) . '">'
                . '<input type="hidden" name="inactive" value="1">'
                . '<input type="hidden" name="format" value="csv">'
                . '<button type="submit" class="gps-set-btn gps-set-btn--secondary gps-sm-btn">' . esc_html__('Export CSV', 'gps-courses') . '</button>'
                . '</form>';
        }

        self::open_screen('gps-sm-registrants', __('Registrants', 'gps-courses'), __('Who is in the program, how far along they are and their check-in QR.', 'gps-courses'), $actions);

        $flash = '';
        $flash_bad = false;
        if (!empty($_GET['qr_sent'])) {
            $flash = __('Check-in QR sent again: the welcome email with the code went out.', 'gps-courses');
        } elseif (!empty($_GET['qr_failed'])) {
            $flash_bad = true;
            $flash = class_exists(__NAMESPACE__ . '\Email_Catalog') && !Email_Catalog::enabled('seminar_welcome')
                ? __('Not sent: the "Seminar welcome" email is turned off in Emails.', 'gps-courses')
                : __('The email could not be sent. Check the email settings and try again.', 'gps-courses');
        }
        if ($flash) {
            echo '<div class="gps-sm-flash' . ($flash_bad ? ' is-warn' : '') . '" role="status">' . esc_html($flash) . '</div>';
        }

        if (!$programs) {
            ?>
            <section class="gps-set-card gps-sm-card gps-sm-empty">
                <strong><?php esc_html_e('No programs yet', 'gps-courses'); ?></strong>
                <a class="gps-set-btn gps-set-btn--primary gps-sm-btn" href="<?php echo esc_url(admin_url('post-new.php?post_type=gps_seminar')); ?>"><?php esc_html_e('Add program', 'gps-courses'); ?></a>
            </section>
            <?php
            self::close_screen();
            return;
        }

        $upload = wp_upload_dir();
        $filtered = $status || '' !== $search;
        ?>
        <section class="gps-set-card gps-sm-card" aria-labelledby="gps-sm-rg-h">
            <h2 id="gps-sm-rg-h" class="screen-reader-text"><?php esc_html_e('Registrants', 'gps-courses'); ?></h2>
            <form class="gps-sm-filters" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" role="search" aria-label="<?php esc_attr_e('Filter registrants', 'gps-courses'); ?>">
                <input type="hidden" name="page" value="gps-seminar-registrants">
                <div class="gps-set-field gps-sm-filters__program">
                    <label for="seminar-filter"><?php esc_html_e('Program', 'gps-courses'); ?></label>
                    <select name="seminar_id" id="seminar-filter" data-gps-autosubmit>
                        <?php self::program_options($programs, $selected); ?>
                    </select>
                </div>
                <div class="gps-set-field">
                    <label for="gps-sm-f-status"><?php esc_html_e('Status', 'gps-courses'); ?></label>
                    <select name="status" id="gps-sm-f-status" data-gps-autosubmit>
                        <option value=""><?php esc_html_e('Any', 'gps-courses'); ?></option>
                        <?php foreach ($statuses as $key => $label) : ?>
                            <option value="<?php echo esc_attr($key); ?>"<?php selected($status, $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="gps-set-field gps-sm-filters__search">
                    <label for="gps-sm-f-search"><?php esc_html_e('Search', 'gps-courses'); ?></label>
                    <input type="search" name="s" id="gps-sm-f-search" value="<?php echo esc_attr($search); ?>" placeholder="<?php esc_attr_e('Name, email or QR code', 'gps-courses'); ?>">
                </div>
                <div class="gps-sm-filters__actions">
                    <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-sm-btn"><?php esc_html_e('Filter', 'gps-courses'); ?></button>
                    <?php if ($filtered) : ?>
                        <a class="gps-sm-link" href="<?php echo esc_url(add_query_arg(['page' => 'gps-seminar-registrants', 'seminar_id' => $selected], admin_url('admin.php'))); ?>"><?php esc_html_e('Reset', 'gps-courses'); ?></a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="gps-sm-scroll" tabindex="0" role="region" aria-labelledby="gps-sm-rg-h">
                <table class="gps-sm-table">
                    <thead>
                        <tr>
                            <th scope="col"><?php esc_html_e('Participant', 'gps-courses'); ?></th>
                            <th scope="col" class="gps-sm-col-progress"><?php esc_html_e('Progress', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('QR code', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Registered', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Status', 'gps-courses'); ?></th>
                            <th scope="col" class="gps-sm-col-actions"><?php esc_html_e('Actions', 'gps-courses'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$registrations) : ?>
                            <tr><td colspan="6" class="gps-sm-empty-row"><?php echo esc_html($filtered ? __('Nobody matches these filters.', 'gps-courses') : __('No registrations for this program yet.', 'gps-courses')); ?></td></tr>
                        <?php endif; ?>
                        <?php foreach ($registrations as $reg) :
                            $name = $reg->display_name ?: __('Guest', 'gps-courses');
                            $done = (int) $reg->sessions_completed;
                            $makeup = (int) $reg->makeup_used;
                            $progress = $makeup > 0
                                /* translators: 1: sessions done, 2: makeup sessions */
                                ? sprintf(_n('%1$d of 10 · %2$d makeup', '%1$d of 10 · %2$d makeup', $makeup, 'gps-courses'), $done, $makeup)
                                /* translators: 1: sessions done, 2: sessions remaining */
                                : sprintf(__('%1$d of 10 · %2$d remaining', 'gps-courses'), $done, (int) $reg->sessions_remaining);
                            $scans = (int) $reg->qr_scan_count;
                            $order_url = $reg->order_id ? self::order_edit_url($reg->order_id) : '';
                            ?>
                            <tr>
                                <td>
                                    <span class="gps-sm-name"><?php echo esc_html($name); ?></span>
                                    <span class="gps-sm-sub"><?php echo esc_html((string) $reg->user_email); ?></span>
                                </td>
                                <td class="gps-sm-col-progress">
                                    <span class="gps-sm-progress"><?php echo esc_html($progress); ?></span>
                                    <span class="gps-sm-bar" aria-hidden="true"><span class="gps-sm-bar__fill" style="width:<?php echo (int) min(100, $done * 10); ?>%"></span></span>
                                </td>
                                <td>
                                    <span class="gps-sm-code"><?php echo esc_html($reg->qr_code ?: '—'); ?></span>
                                    <span class="gps-sm-sub<?php echo $scans >= 10 ? ' is-bad' : ''; ?>"><?php
                                        /* translators: %d: scans */
                                        echo esc_html(sprintf(__('%d scans of 10', 'gps-courses'), $scans));
                                    ?></span>
                                </td>
                                <td>
                                    <span><?php echo esc_html($reg->registration_date ? date_i18n('M j, Y', strtotime($reg->registration_date)) : '—'); ?></span>
                                    <?php if ($order_url) : ?>
                                        <a class="gps-sm-sub gps-sm-orderlink" href="<?php echo esc_url($order_url); ?>"><?php
                                            /* translators: %d: order ID */
                                            echo esc_html(sprintf(__('Order #%d', 'gps-courses'), (int) $reg->order_id));
                                        ?></a>
                                    <?php else : ?>
                                        <span class="gps-sm-sub"><?php esc_html_e('No order', 'gps-courses'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo self::pill_html(self::registration_pill($reg->status)); ?></td>
                                <td class="gps-sm-col-actions">
                                    <div class="gps-sm-actions">
                                        <?php if ($reg->qr_code_path) : ?>
                                            <a class="gps-sm-action" href="<?php echo esc_url($upload['baseurl'] . '/' . $reg->qr_code_path); ?>" target="_blank" rel="noopener"><?php esc_html_e('View QR', 'gps-courses'); ?><span class="screen-reader-text"> — <?php echo esc_html($name); ?> <?php esc_html_e('(opens in a new tab)', 'gps-courses'); ?></span></a>
                                        <?php endif; ?>
                                        <?php if ($reg->qr_code && $reg->user_id && 'cancelled' !== $reg->status) : ?>
                                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-sm-inline" data-gps-confirm="<?php echo esc_attr(sprintf(
                                                /* translators: %s: participant */
                                                __('Email the check-in QR to %s again?', 'gps-courses'), $name)); ?>">
                                                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_RESEND_QR); ?>">
                                                <input type="hidden" name="registration_id" value="<?php echo (int) $reg->id; ?>">
                                                <input type="hidden" name="status" value="<?php echo esc_attr($status); ?>">
                                                <input type="hidden" name="s" value="<?php echo esc_attr($search); ?>">
                                                <?php wp_nonce_field(self::ACTION_RESEND_QR . '_' . (int) $reg->id, '_wpnonce', false); ?>
                                                <button type="submit" class="gps-sm-action"><?php esc_html_e('Resend QR', 'gps-courses'); ?><span class="screen-reader-text"> — <?php echo esc_html($name); ?></span></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($registrations) : ?>
                <p class="gps-sm-muted"><?php
                    /* translators: %d: registrations */
                    echo esc_html(sprintf(_n('Showing %d registration', 'Showing %d registrations', count($registrations), 'gps-courses'), count($registrations)));
                ?></p>
            <?php endif; ?>
        </section>
        <?php
        self::close_screen();
    }

    /**
     * admin-post.php?action=gps_seminar_resend_qr: send the seminar welcome
     * email again (Seminar_Notifications::send_registration_confirmation,
     * the email that carries the check-in QR), then back to Registrants.
     */
    public static function handle_resend_qr() {
        $id = isset($_POST['registration_id']) ? absint($_POST['registration_id']) : 0;
        if (!$id || !check_admin_referer(self::ACTION_RESEND_QR . '_' . $id)) {
            wp_die(esc_html__('This link has expired. Go back and try again.', 'gps-courses'), '', ['response' => 403, 'back_link' => true]);
        }
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this', 'gps-courses'), '', ['response' => 403, 'back_link' => true]);
        }
        $reg = Seminar_Registrations::get_registration($id);
        if (!$reg) {
            wp_die(esc_html__('Registration not found', 'gps-courses'), '', ['response' => 404, 'back_link' => true]);
        }
        if ('cancelled' === $reg->status || !$reg->qr_code || !$reg->user_id) {
            wp_die(esc_html__('This registration is cancelled or has no check-in QR: nothing was sent.', 'gps-courses'), '', ['response' => 400, 'back_link' => true]);
        }
        $sent = Seminar_Notifications::send_registration_confirmation((int) $reg->id, (int) $reg->user_id, (int) $reg->seminar_id, (int) $reg->order_id);

        $args = ['page' => 'gps-seminar-registrants', 'seminar_id' => (int) $reg->seminar_id];
        $status = isset($_POST['status']) ? sanitize_key(wp_unslash($_POST['status'])) : '';
        $search = isset($_POST['s']) ? sanitize_text_field(wp_unslash($_POST['s'])) : '';
        if ($status) {
            $args['status'] = $status;
        }
        if ('' !== $search) {
            $args['s'] = rawurlencode($search);
        }
        $args[$sent ? 'qr_sent' : 'qr_failed'] = $id;
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    /**
     * Render attendance page (Seminar sessions check-in)
     */
    public static function render_attendance_page() {
        global $wpdb;

        // Get all active seminars
        $seminars = get_posts([
            'post_type' => 'gps_seminar',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        // Get selected seminar and session
        $selected_seminar = isset($_GET['seminar_id']) ? (int) $_GET['seminar_id'] : 0;
        $selected_session = isset($_GET['session_id']) ? (int) $_GET['session_id'] : 0;

        // Sessions of every seminar, for the one session picker
        $by_seminar = [];
        $seminar_ids = array_map(function ($p) { return (int) $p->ID; }, $seminars);
        if ($seminar_ids) {
            $rows = $wpdb->get_results(
                "SELECT * FROM {$wpdb->prefix}gps_seminar_sessions
                 WHERE seminar_id IN (" . implode(',', $seminar_ids) . ")
                 ORDER BY session_date ASC, session_time_start ASC"
            );
            foreach ((array) $rows as $row) {
                $by_seminar[(int) $row->seminar_id][] = $row;
            }
        }

        $today = current_time('Y-m-d');
        $session_row = null;
        foreach ($by_seminar as $list) {
            foreach ($list as $row) {
                if ($selected_session && (int) $row->id === $selected_session) {
                    $session_row = $row;
                }
            }
        }
        if ($selected_session && !$session_row) {
            $selected_session = 0;
        }
        // Nothing picked: a session held today is the one being checked in
        if (!$selected_session && !$selected_seminar) {
            foreach ($by_seminar as $list) {
                foreach ($list as $row) {
                    if (substr((string) $row->session_date, 0, 10) === $today) {
                        $session_row = $row;
                        $selected_session = (int) $row->id;
                        break 2;
                    }
                }
            }
        }
        if ($session_row) {
            $selected_seminar = (int) $session_row->seminar_id;
        }

        $data = $selected_session ? Seminar_Attendance::session_attendance_data($selected_session) : null;
        $stats = $data ? $data['stats'] : null;
        $titles = [];
        foreach ($seminars as $seminar) {
            $titles[(int) $seminar->ID] = $seminar->post_title;
        }
        $session_label = function ($row) use ($today) {
            /* translators: 1: session number, 2: date */
            $label = sprintf(__('Session %1$d · %2$s', 'gps-courses'), (int) $row->session_number, date_i18n('M j, Y', strtotime($row->session_date)));
            if (!empty($row->topic)) {
                $label .= ' · ' . $row->topic;
            }
            if (substr((string) $row->session_date, 0, 10) === $today) {
                $label .= ' ' . __('(today)', 'gps-courses');
            }
            return $label;
        };
        ?>
        <div class="wrap gps-ci-wrap">
            <div id="gps-settings" class="gps-ci gps-seminar-checkin" data-session="<?php echo (int) $selected_session; ?>">
                <header class="gps-ci-header">
                    <div class="gps-ci-header__text">
                        <p class="gps-set-eyebrow gps-ci-eyebrow"><?php esc_html_e('Session check-in', 'gps-courses'); ?></p>
                        <h1 class="gps-set-h1"><?php esc_html_e('Seminar sessions', 'gps-courses'); ?></h1>
                        <?php if ($session_row) : ?>
                            <p class="gps-ci-coursename"><?php
                                /* translators: 1: seminar, 2: session number */
                                echo esc_html(sprintf(__('%1$s · Session %2$d', 'gps-courses'), isset($titles[$selected_seminar]) ? $titles[$selected_seminar] : '', (int) $session_row->session_number));
                            ?></p>
                        <?php endif; ?>
                        <p class="gps-ci-lead"><?php esc_html_e('Scan the seminar QR or session ticket, type the code, or find the person by name.', 'gps-courses'); ?></p>
                    </div>
                    <?php if ($stats) : ?>
                        <div class="gps-ci-counter">
                            <span class="gps-ci-counter__n"><span data-ci="checked">0</span><span class="gps-ci-counter__of"> / <span data-ci="total">0</span></span></span>
                            <span class="gps-ci-counter__label"><?php esc_html_e('checked in', 'gps-courses'); ?></span>
                        </div>
                    <?php endif; ?>
                    <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" id="attendance-filter-form" class="gps-ci-pickform">
                        <input type="hidden" name="page" value="gps-seminar-attendance">
                        <input type="hidden" name="seminar_id" id="seminar-filter" value="<?php echo (int) $selected_seminar; ?>">
                        <div class="gps-set-field gps-ci-picker">
                            <label for="session-filter"><?php esc_html_e('Session', 'gps-courses'); ?></label>
                            <select name="session_id" id="session-filter" data-ci-autosubmit>
                                <option value=""><?php esc_html_e('— Select session —', 'gps-courses'); ?></option>
                                <?php foreach ($seminars as $seminar) :
                                    $list = isset($by_seminar[(int) $seminar->ID]) ? $by_seminar[(int) $seminar->ID] : [];
                                    if (!$list) {
                                        continue;
                                    } ?>
                                    <optgroup label="<?php echo esc_attr($seminar->post_title); ?>">
                                        <?php foreach ($list as $row) : ?>
                                            <option value="<?php echo (int) $row->id; ?>" data-seminar="<?php echo (int) $seminar->ID; ?>"<?php selected($selected_session, (int) $row->id); ?>><?php echo esc_html($session_label($row)); ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-ci-btn gps-ci-nojs"><?php esc_html_e('Show', 'gps-courses'); ?></button>
                    </form>
                </header>
                <hr class="wp-header-end">

                <?php if ($selected_session && $stats) : ?>
                    <section class="gps-ci-kpis" aria-label="<?php esc_attr_e('Progress', 'gps-courses'); ?>">
                        <div class="gps-ci-kpi">
                            <span class="gps-ci-kpi__label"><?php esc_html_e('Checked in', 'gps-courses'); ?></span>
                            <span class="gps-ci-kpi__value is-good"><span data-ci="checked">0</span> <span class="gps-ci-kpi__of"><?php
                                /* translators: "of 24" after the checked-in count */
                                printf(esc_html__('of %s', 'gps-courses'), '<span data-ci="total">0</span>');
                            ?></span></span>
                            <span class="gps-ci-bar" aria-hidden="true"><span class="gps-ci-bar__fill" data-ci="bar"></span></span>
                        </div>
                        <div class="gps-ci-kpi">
                            <span class="gps-ci-kpi__label"><?php esc_html_e('Still to arrive', 'gps-courses'); ?></span>
                            <span class="gps-ci-kpi__value" data-ci="remaining">0</span>
                            <button type="button" class="gps-ci-kpi__link" data-ci="seewho" aria-controls="gps-ci-panel-name"><?php esc_html_e('See who', 'gps-courses'); ?></button>
                        </div>
                        <div class="gps-ci-kpi">
                            <span class="gps-ci-kpi__label"><?php esc_html_e('Last check-in', 'gps-courses'); ?></span>
                            <span class="gps-ci-kpi__value" data-ci="last">—</span>
                            <span class="gps-ci-kpi__sub"><?php esc_html_e('updates live while you scan', 'gps-courses'); ?></span>
                        </div>
                    </section>

                    <div class="gps-ci-layout">
                        <section class="gps-set-card gps-ci-main" aria-labelledby="gps-ci-h">
                            <h2 id="gps-ci-h" class="screen-reader-text"><?php esc_html_e('Check someone in', 'gps-courses'); ?></h2>

                            <div class="gps-ci-tabs" role="tablist" aria-label="<?php esc_attr_e('Method', 'gps-courses'); ?>">
                                <button type="button" role="tab" id="gps-ci-tab-qr" class="is-active" data-mode="qr" aria-selected="true" aria-controls="gps-ci-panel-qr"><?php esc_html_e('Scan QR', 'gps-courses'); ?></button>
                                <button type="button" role="tab" id="gps-ci-tab-code" data-mode="code" aria-selected="false" aria-controls="gps-ci-panel-code" tabindex="-1"><span class="gps-ci-long"><?php esc_html_e('Type code', 'gps-courses'); ?></span><span class="gps-ci-short" aria-hidden="true"><?php esc_html_e('Code', 'gps-courses'); ?></span></button>
                                <button type="button" role="tab" id="gps-ci-tab-name" data-mode="name" aria-selected="false" aria-controls="gps-ci-panel-name" tabindex="-1"><span class="gps-ci-long"><?php esc_html_e('Find by name', 'gps-courses'); ?></span><span class="gps-ci-short" aria-hidden="true"><?php esc_html_e('Name', 'gps-courses'); ?></span></button>
                            </div>

                            <div class="gps-ci-panel" role="tabpanel" id="gps-ci-panel-qr" aria-labelledby="gps-ci-tab-qr">
                                <div class="gps-ci-camera" data-ci="camera" data-state="off">
                                    <div id="gps-ci-semreader" class="gps-ci-camera__video"></div>
                                    <span class="gps-ci-camera__frame" aria-hidden="true"></span>
                                    <span class="gps-ci-camera__off"><?php esc_html_e('Camera is off', 'gps-courses'); ?></span>
                                    <span class="gps-ci-camera__hint"><?php esc_html_e('Hold the QR inside the frame', 'gps-courses'); ?></span>
                                </div>
                                <div class="gps-ci-controls">
                                    <button type="button" id="gps-ci-cam-start" class="gps-set-btn gps-set-btn--primary gps-ci-btn"><?php esc_html_e('Start camera', 'gps-courses'); ?></button>
                                    <button type="button" id="gps-ci-cam-stop" class="gps-set-btn gps-set-btn--secondary gps-ci-btn" hidden><?php esc_html_e('Stop camera', 'gps-courses'); ?></button>
                                    <button type="button" id="gps-ci-cam-switch" class="gps-set-btn gps-set-btn--secondary gps-ci-btn" hidden><?php esc_html_e('Switch camera', 'gps-courses'); ?></button>
                                    <label class="gps-ci-sound"><input type="checkbox" id="gps-ci-sound" checked> <?php esc_html_e('Sound on scan', 'gps-courses'); ?></label>
                                </div>
                                <p class="gps-ci-camstatus" id="gps-ci-camstatus" role="status" aria-live="polite"></p>
                            </div>

                            <div class="gps-ci-panel" role="tabpanel" id="gps-ci-panel-code" aria-labelledby="gps-ci-tab-code" hidden>
                                <form class="gps-ci-form" id="gps-ci-semcode-form" novalidate>
                                    <div class="gps-set-field">
                                        <label for="gps-ci-semcode"><?php esc_html_e('Seminar or session ticket code', 'gps-courses'); ?></label>
                                        <div class="gps-ci-row">
                                            <input type="text" id="gps-ci-semcode" class="gps-ci-input gps-ci-mono" placeholder="<?php esc_attr_e('GPSS-… or ST-…', 'gps-courses'); ?>" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="gps-ci-semcode-help">
                                            <button type="submit" id="gps-ci-semcode-btn" class="gps-set-btn gps-set-btn--primary gps-ci-btn"><?php esc_html_e('Check in', 'gps-courses'); ?></button>
                                        </div>
                                        <p class="gps-set-help" id="gps-ci-semcode-help"><?php esc_html_e('A USB or Bluetooth scanner can type the QR here too.', 'gps-courses'); ?></p>
                                    </div>
                                </form>
                            </div>

                            <div class="gps-ci-panel" role="tabpanel" id="gps-ci-panel-name" aria-labelledby="gps-ci-tab-name" hidden>
                                <div class="gps-set-field">
                                    <label for="gps-ci-semfind"><?php esc_html_e('Not checked in yet', 'gps-courses'); ?></label>
                                    <input type="search" id="gps-ci-semfind" class="gps-ci-input" placeholder="<?php esc_attr_e('Filter by name, email or code', 'gps-courses'); ?>" autocomplete="off">
                                </div>
                                <div id="gps-ci-pending" class="gps-ci-results" aria-live="polite"></div>
                            </div>

                            <div id="gps-ci-semresult" class="gps-ci-result-slot" aria-live="polite" aria-atomic="true"></div>
                        </section>

                        <aside class="gps-set-card gps-ci-recent" aria-labelledby="gps-ci-recent-h">
                            <h2 id="gps-ci-recent-h" class="gps-ci-h2"><?php esc_html_e('Latest check-ins', 'gps-courses'); ?></h2>
                            <ol id="gps-ci-semrecent" class="gps-ci-list"></ol>
                        </aside>
                    </div>

                    <script type="application/json" id="gps-ci-semdata"><?php echo wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?></script>

                <?php else : ?>
                    <section class="gps-set-card gps-ci-empty">
                        <strong><?php esc_html_e('Pick a session to start', 'gps-courses'); ?></strong>
                        <span><?php
                            echo $by_seminar
                                ? esc_html__('Choose the seminar session you are checking people in for. A session held today is picked for you.', 'gps-courses')
                                : esc_html__('No seminar sessions yet. Add sessions to a seminar first.', 'gps-courses');
                        ?></span>
                    </section>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /**
     * Render reports page (admin.php?page=gps-seminar-reports)
     */
    public static function render_reports_page() {
        global $wpdb;

        // Get selected seminar or show all
        $selected_seminar = isset($_GET['seminar_id']) ? (int) $_GET['seminar_id'] : 0;

        // Every program for the filter, the current one first
        $programs = self::programs();

        // Build WHERE clause for seminar filter
        $where_clause = $selected_seminar ? "WHERE sr.seminar_id = $selected_seminar" : "";
        $and_or_where = $selected_seminar ? "AND" : "WHERE";

        // Get registration statistics
        $total_registrations = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_registrations sr $where_clause"
        );

        $active_registrations = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_registrations sr $where_clause $and_or_where status = 'active'"
        );

        $completed_registrations = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_registrations sr $where_clause $and_or_where status = 'completed'"
        );

        $cancelled_registrations = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_registrations sr $where_clause $and_or_where status = 'cancelled'"
        );

        // Get attendance statistics
        $total_checkins = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_attendance sa
             INNER JOIN {$wpdb->prefix}gps_seminar_registrations sr ON sa.registration_id = sr.id
             $where_clause"
        );

        $total_credits_awarded = (int) $wpdb->get_var(
            "SELECT SUM(sa.credits_awarded) FROM {$wpdb->prefix}gps_seminar_attendance sa
             INNER JOIN {$wpdb->prefix}gps_seminar_registrations sr ON sa.registration_id = sr.id
             $where_clause"
        );

        $makeup_sessions_used = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_attendance sa
             INNER JOIN {$wpdb->prefix}gps_seminar_registrations sr ON sa.registration_id = sr.id
             $where_clause $and_or_where sa.is_makeup = 1"
        );

        // Get session attendance rates
        $session_attendance = $wpdb->get_results(
            "SELECT ss.session_number, ss.topic, ss.session_date,
                    COUNT(DISTINCT sr.id) as total_registrants,
                    COUNT(sa.id) as checked_in,
                    ROUND((COUNT(sa.id) / COUNT(DISTINCT sr.id) * 100), 1) as attendance_rate
             FROM {$wpdb->prefix}gps_seminar_sessions ss
             LEFT JOIN {$wpdb->prefix}gps_seminar_registrations sr ON ss.seminar_id = sr.seminar_id
             LEFT JOIN {$wpdb->prefix}gps_seminar_attendance sa ON ss.id = sa.session_id AND sa.registration_id = sr.id
             " . ($selected_seminar ? "WHERE ss.seminar_id = $selected_seminar" : "") . "
             GROUP BY ss.id
             ORDER BY ss.session_date DESC
             LIMIT 20"
        );

        // Get top participants
        $top_participants = $wpdb->get_results(
            "SELECT u.display_name, u.user_email,
                    sr.sessions_completed,
                    COUNT(sa.id) as total_checkins,
                    SUM(sa.credits_awarded) as total_credits
             FROM {$wpdb->prefix}gps_seminar_registrations sr
             LEFT JOIN {$wpdb->prefix}users u ON sr.user_id = u.ID
             LEFT JOIN {$wpdb->prefix}gps_seminar_attendance sa ON sr.id = sa.registration_id
             $where_clause
             GROUP BY sr.id
             ORDER BY sr.sessions_completed DESC, total_credits DESC
             LIMIT 10"
        );

        // Revenue from the real order lines (enrollments + single sessions; paid,
        // non-test orders, net of discounts and refunds), not registrations × $750
        $revenue = 0.0;
        $paid_orders = 0;
        if (class_exists(__NAMESPACE__ . '\Report_Data')) {
            foreach (Report_Data::orders() as $o) {
                if (!Report_Data::is_paid($o)) {
                    continue;
                }
                $counted = false;
                foreach ($o['lines'] as $l) {
                    if ('course' !== $l['kind'] && (!$selected_seminar || (int) $l['run'] === $selected_seminar)) {
                        $revenue += $l['total'] - $l['refunded'];
                        $counted = true;
                    }
                }
                $paid_orders += $counted ? 1 : 0;
            }
        }

        // Exports center (Reports › Exports) with the seminar datasets preselected
        $export_base = admin_url('admin.php?page=gps-reports&view=exports');
        $export_scope = $selected_seminar ? 's:' . $selected_seminar : 'all';
        $share = function ($n) use ($total_registrations) {
            return $total_registrations > 0 ? round($n / $total_registrations * 100, 1) : 0;
        };

        self::open_screen('gps-sm-reports', __('Seminar reports', 'gps-courses'), __('Registrations, attendance, CE credits and revenue of the Monthly Seminars.', 'gps-courses'));
        ?>
        <section class="gps-set-card gps-sm-card gps-sm-card--tight" aria-label="<?php esc_attr_e('Filter', 'gps-courses'); ?>">
            <form class="gps-sm-filters" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                <input type="hidden" name="page" value="gps-seminar-reports">
                <div class="gps-set-field gps-sm-filters__program">
                    <label for="seminar-filter"><?php esc_html_e('Program', 'gps-courses'); ?></label>
                    <select name="seminar_id" id="seminar-filter" data-gps-autosubmit>
                        <option value=""><?php esc_html_e('All programs', 'gps-courses'); ?></option>
                        <?php self::program_options($programs, $selected_seminar); ?>
                    </select>
                </div>
                <div class="gps-sm-filters__actions">
                    <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-sm-btn gps-sm-nojs"><?php esc_html_e('Show', 'gps-courses'); ?></button>
                </div>
            </form>
        </section>

        <section class="gps-sm-kpis gps-sm-kpis--cards" aria-label="<?php esc_attr_e('Key figures', 'gps-courses'); ?>">
            <div class="gps-sm-kpi">
                <span class="gps-sm-kpi__label"><?php esc_html_e('Registrations', 'gps-courses'); ?></span>
                <span class="gps-sm-kpi__value"><?php echo esc_html(number_format_i18n($total_registrations)); ?></span>
                <span class="gps-sm-kpi__sub"><?php
                    /* translators: 1: active, 2: completed */
                    echo esc_html(sprintf(__('%1$d active · %2$d completed', 'gps-courses'), $active_registrations, $completed_registrations));
                ?></span>
            </div>
            <div class="gps-sm-kpi">
                <span class="gps-sm-kpi__label"><?php esc_html_e('Check-ins', 'gps-courses'); ?></span>
                <span class="gps-sm-kpi__value"><?php echo esc_html(number_format_i18n($total_checkins)); ?></span>
                <span class="gps-sm-kpi__sub"><?php
                    echo esc_html(sprintf(_n('%d makeup session', '%d makeup sessions', $makeup_sessions_used, 'gps-courses'), $makeup_sessions_used));
                ?></span>
            </div>
            <div class="gps-sm-kpi">
                <span class="gps-sm-kpi__label"><?php esc_html_e('CE credits awarded', 'gps-courses'); ?></span>
                <span class="gps-sm-kpi__value is-good"><?php echo esc_html(number_format_i18n($total_credits_awarded)); ?></span>
                <span class="gps-sm-kpi__sub"><?php
                    printf(esc_html__('Avg: %.1f per participant', 'gps-courses'), $total_registrations > 0 ? $total_credits_awarded / $total_registrations : 0);
                ?></span>
            </div>
            <div class="gps-sm-kpi">
                <span class="gps-sm-kpi__label"><?php esc_html_e('Revenue', 'gps-courses'); ?></span>
                <span class="gps-sm-kpi__value"><?php echo esc_html(class_exists(__NAMESPACE__ . '\Reports_Dashboard') ? Reports_Dashboard::money($revenue) : '$' . number_format($revenue, 2)); ?></span>
                <span class="gps-sm-kpi__sub"><?php
                    /* translators: %d: number of paid orders */
                    echo esc_html(sprintf(_n('From %d paid order, net of refunds', 'From %d paid orders, net of refunds', $paid_orders, 'gps-courses'), $paid_orders));
                ?></span>
            </div>
        </section>

        <section class="gps-set-card gps-sm-card" aria-labelledby="gps-sm-sb-h">
            <div class="gps-sm-card__head"><h2 id="gps-sm-sb-h"><?php esc_html_e('Registration status', 'gps-courses'); ?></h2></div>
            <div class="gps-sm-split">
                <?php foreach ([
                    [__('Active', 'gps-courses'), $active_registrations, 'is-ok'],
                    [__('Completed programs', 'gps-courses'), $completed_registrations, 'is-info'],
                    [__('Cancelled', 'gps-courses'), $cancelled_registrations, 'is-bad'],
                ] as $part) : ?>
                    <div class="gps-sm-split__item <?php echo esc_attr($part[2]); ?>">
                        <span class="gps-sm-split__n"><?php echo esc_html(number_format_i18n($part[1])); ?></span>
                        <span class="gps-sm-split__label"><?php echo esc_html($part[0]); ?> <span class="gps-sm-sub"><?php echo esc_html($share($part[1]) . '%'); ?></span></span>
                        <span class="gps-sm-bar" aria-hidden="true"><span class="gps-sm-bar__fill" style="width:<?php echo esc_attr($share($part[1])); ?>%"></span></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <?php if (!empty($session_attendance)) : ?>
            <section class="gps-set-card gps-sm-card" aria-labelledby="gps-sm-sa-h">
                <div class="gps-sm-card__head"><h2 id="gps-sm-sa-h"><?php esc_html_e('Session attendance', 'gps-courses'); ?></h2></div>
                <div class="gps-sm-scroll" tabindex="0" role="region" aria-labelledby="gps-sm-sa-h">
                    <table class="gps-sm-table gps-sm-table--compact">
                        <thead>
                            <tr>
                                <th scope="col"><?php esc_html_e('Session', 'gps-courses'); ?></th>
                                <th scope="col"><?php esc_html_e('Date', 'gps-courses'); ?></th>
                                <th scope="col"><?php esc_html_e('Topic', 'gps-courses'); ?></th>
                                <th scope="col" class="gps-sm-num"><?php esc_html_e('Registrants', 'gps-courses'); ?></th>
                                <th scope="col" class="gps-sm-num"><?php esc_html_e('Checked in', 'gps-courses'); ?></th>
                                <th scope="col" class="gps-sm-col-progress"><?php esc_html_e('Attendance rate', 'gps-courses'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($session_attendance as $session) :
                                $rate = (float) $session->attendance_rate;
                                $tone = $rate >= 80 ? 'is-ok' : ($rate >= 60 ? 'is-warn' : 'is-bad');
                                ?>
                                <tr>
                                    <td><span class="gps-sm-name">#<?php echo (int) $session->session_number; ?></span></td>
                                    <td><?php echo esc_html(date_i18n('M j, Y', strtotime($session->session_date))); ?></td>
                                    <td><?php echo esc_html($session->topic); ?></td>
                                    <td class="gps-sm-num"><?php echo (int) $session->total_registrants; ?></td>
                                    <td class="gps-sm-num"><?php echo (int) $session->checked_in; ?></td>
                                    <td class="gps-sm-col-progress">
                                        <span class="gps-sm-progress"><strong><?php echo esc_html($rate); ?>%</strong></span>
                                        <span class="gps-sm-bar" aria-hidden="true"><span class="gps-sm-bar__fill <?php echo esc_attr($tone); ?>" style="width:<?php echo esc_attr(min(100, $rate)); ?>%"></span></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>

        <?php if (!empty($top_participants)) : ?>
            <section class="gps-set-card gps-sm-card" aria-labelledby="gps-sm-tp-h">
                <div class="gps-sm-card__head"><h2 id="gps-sm-tp-h"><?php esc_html_e('Top participants', 'gps-courses'); ?></h2></div>
                <div class="gps-sm-scroll" tabindex="0" role="region" aria-labelledby="gps-sm-tp-h">
                    <table class="gps-sm-table gps-sm-table--compact">
                        <thead>
                            <tr>
                                <th scope="col"><?php esc_html_e('Participant', 'gps-courses'); ?></th>
                                <th scope="col" class="gps-sm-num"><?php esc_html_e('Sessions completed', 'gps-courses'); ?></th>
                                <th scope="col" class="gps-sm-num"><?php esc_html_e('Check-ins', 'gps-courses'); ?></th>
                                <th scope="col" class="gps-sm-num"><?php esc_html_e('CE credits', 'gps-courses'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($top_participants as $participant) : ?>
                                <tr>
                                    <td>
                                        <span class="gps-sm-name"><?php echo esc_html($participant->display_name ?: __('Guest', 'gps-courses')); ?></span>
                                        <span class="gps-sm-sub"><?php echo esc_html((string) $participant->user_email); ?></span>
                                    </td>
                                    <td class="gps-sm-num"><?php echo esc_html((int) $participant->sessions_completed . ' / 10'); ?></td>
                                    <td class="gps-sm-num"><?php echo (int) $participant->total_checkins; ?></td>
                                    <td class="gps-sm-num"><strong><?php echo esc_html(self::ce_text($participant->total_credits) . ' CE'); ?></strong></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>

        <section class="gps-set-card gps-sm-card" aria-labelledby="gps-sm-ex-h">
            <div class="gps-sm-card__head">
                <h2 id="gps-sm-ex-h"><?php esc_html_e('Export', 'gps-courses'); ?></h2>
                <p><?php esc_html_e('Opens Reports › Exports with the seminar dataset and this program picked.', 'gps-courses'); ?></p>
            </div>
            <div class="gps-sm-actions gps-sm-actions--start">
                <a href="<?php echo esc_url(add_query_arg(['dataset' => 'seminars', 'scope' => rawurlencode($export_scope)], $export_base)); ?>" class="gps-set-btn gps-set-btn--secondary gps-sm-btn"><?php esc_html_e('Export all registrations', 'gps-courses'); ?></a>
                <a href="<?php echo esc_url(add_query_arg(['dataset' => 'seminar_attendance', 'scope' => rawurlencode($export_scope)], $export_base)); ?>" class="gps-set-btn gps-set-btn--secondary gps-sm-btn"><?php esc_html_e('Export attendance records', 'gps-courses'); ?></a>
            </div>
        </section>
        <?php
        self::close_screen();
    }

    /** [tone, label] of a waitlist entry status. */
    protected static function waitlist_pill($status) {
        $map = [
            'waiting'   => ['is-info', __('Waiting', 'gps-courses')],
            'notified'  => ['is-warn', __('Notified', 'gps-courses')],
            'converted' => ['is-ok', __('Converted', 'gps-courses')],
            'expired'   => ['is-bad', __('Expired', 'gps-courses')],
            'cancelled' => ['', __('Cancelled', 'gps-courses')],
            'removed'   => ['', __('Removed', 'gps-courses')],
        ];
        return isset($map[$status]) ? $map[$status] : ['', ucfirst((string) $status)];
    }

    /**
     * Render waitlist management page (admin.php?page=gps-seminar-waitlist).
     * Same actions as before (gps_notify_waitlist, gps_remove_from_waitlist,
     * gps_courses_nonce), now bound in admin-seminars.js.
     */
    public static function render_waitlist_page() {
        $programs = self::programs();

        // Get selected seminar (the current program when none is picked)
        $selected_seminar = isset($_GET['seminar_id']) ? (int) $_GET['seminar_id'] : 0;
        $valid = array_map(function ($p) { return (int) $p['id']; }, $programs);
        if (!in_array($selected_seminar, $valid, true)) {
            $selected_seminar = $programs ? (int) $programs[0]['id'] : 0;
        }

        // Get waitlist for selected seminar
        $waitlist_entries = [];
        if ($selected_seminar) {
            $waitlist_entries = Seminar_Waitlist::get_seminar_waitlist($selected_seminar, null); // All statuses
        }

        self::open_screen('gps-sm-waitlist', __('Waitlist', 'gps-courses'), __('People waiting for a seat when the program is full.', 'gps-courses'));

        if (!$programs) {
            ?>
            <section class="gps-set-card gps-sm-card gps-sm-empty">
                <strong><?php esc_html_e('No programs yet', 'gps-courses'); ?></strong>
            </section>
            <?php
            self::close_screen();
            return;
        }

        $capacity = (int) get_post_meta($selected_seminar, '_gps_seminar_capacity', true) ?: 50;
        $enrolled = self::get_enrollment_count($selected_seminar);
        $available = $capacity - $enrolled;
        $is_full = $available <= 0;
        $waiting = 0;
        $notified = 0;
        foreach ($waitlist_entries as $entry) {
            $waiting += 'waiting' === $entry->status ? 1 : 0;
            $notified += 'notified' === $entry->status ? 1 : 0;
        }
        $fill = $capacity > 0 ? min(100, round($enrolled * 100 / $capacity)) : 0;
        ?>
        <section class="gps-set-card gps-sm-card gps-sm-card--tight" aria-label="<?php esc_attr_e('Program', 'gps-courses'); ?>">
            <form class="gps-sm-filters" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                <input type="hidden" name="page" value="gps-seminar-waitlist">
                <div class="gps-set-field gps-sm-filters__program">
                    <label for="seminar_id"><?php esc_html_e('Program', 'gps-courses'); ?></label>
                    <select name="seminar_id" id="seminar_id" data-gps-autosubmit>
                        <?php self::program_options($programs, $selected_seminar); ?>
                    </select>
                </div>
                <div class="gps-sm-filters__actions">
                    <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-sm-btn gps-sm-nojs"><?php esc_html_e('Show', 'gps-courses'); ?></button>
                </div>
            </form>
        </section>

        <section class="gps-sm-kpis gps-sm-kpis--cards" aria-label="<?php esc_attr_e('Key figures', 'gps-courses'); ?>">
            <div class="gps-sm-kpi">
                <span class="gps-sm-kpi__label"><?php esc_html_e('Enrolled', 'gps-courses'); ?></span>
                <span class="gps-sm-kpi__value"><?php echo (int) $enrolled; ?> <span class="gps-sm-kpi__of"><?php echo esc_html(sprintf(__('of %d', 'gps-courses'), $capacity)); ?></span></span>
                <span class="gps-sm-bar" aria-hidden="true"><span class="gps-sm-bar__fill" style="width:<?php echo (int) $fill; ?>%"></span></span>
            </div>
            <div class="gps-sm-kpi">
                <span class="gps-sm-kpi__label"><?php esc_html_e('Seats left', 'gps-courses'); ?></span>
                <span class="gps-sm-kpi__value<?php echo $is_full ? ' is-bad' : ' is-good'; ?>"><?php echo $is_full ? esc_html__('Full', 'gps-courses') : (int) $available; ?></span>
            </div>
            <div class="gps-sm-kpi">
                <span class="gps-sm-kpi__label"><?php esc_html_e('Waiting', 'gps-courses'); ?></span>
                <span class="gps-sm-kpi__value"><?php echo (int) $waiting; ?></span>
            </div>
            <div class="gps-sm-kpi">
                <span class="gps-sm-kpi__label"><?php esc_html_e('Notified', 'gps-courses'); ?></span>
                <span class="gps-sm-kpi__value"><?php echo (int) $notified; ?></span>
                <span class="gps-sm-kpi__sub"><?php esc_html_e('holding a seat offer', 'gps-courses'); ?></span>
            </div>
        </section>

        <section class="gps-set-card gps-sm-card" aria-labelledby="gps-sm-wl-h">
            <div class="gps-sm-card__head">
                <h2 id="gps-sm-wl-h"><?php esc_html_e('People on the waitlist', 'gps-courses'); ?></h2>
            </div>

            <?php if ($available > 0) : ?>
                <div class="gps-sm-note">
                    <p><?php
                        /* translators: %d: seats available */
                        echo esc_html(sprintf(_n('%d seat is available. You can notify people on the waitlist below.', '%d seats are available. You can notify people on the waitlist below.', $available, 'gps-courses'), $available));
                    ?></p>
                    <?php if (!empty($waitlist_entries)) : ?>
                        <button type="button" class="gps-set-btn gps-set-btn--primary gps-sm-btn gps-notify-next-waitlist" data-seminar-id="<?php echo (int) $selected_seminar; ?>"><?php esc_html_e('Notify next person on waitlist', 'gps-courses'); ?></button>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($waitlist_entries)) : ?>
                <div class="gps-sm-scroll" tabindex="0" role="region" aria-labelledby="gps-sm-wl-h">
                    <table class="gps-sm-table">
                        <thead>
                            <tr>
                                <th scope="col"><?php esc_html_e('Position', 'gps-courses'); ?></th>
                                <th scope="col"><?php esc_html_e('Name', 'gps-courses'); ?></th>
                                <th scope="col"><?php esc_html_e('Phone', 'gps-courses'); ?></th>
                                <th scope="col"><?php esc_html_e('Joined', 'gps-courses'); ?></th>
                                <th scope="col"><?php esc_html_e('Status', 'gps-courses'); ?></th>
                                <th scope="col"><?php esc_html_e('Expires', 'gps-courses'); ?></th>
                                <th scope="col" class="gps-sm-col-actions"><?php esc_html_e('Actions', 'gps-courses'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($waitlist_entries as $entry) :
                                $who = trim($entry->first_name . ' ' . $entry->last_name);
                                $closed = !in_array($entry->status, ['waiting', 'notified'], true);
                                ?>
                                <tr class="waitlist-status-<?php echo esc_attr($entry->status); ?><?php echo $closed ? ' is-closed' : ''; ?>">
                                    <td><span class="gps-sm-name">#<?php echo (int) $entry->position; ?></span></td>
                                    <td>
                                        <span class="gps-sm-name"><?php echo esc_html($who ?: __('N/A', 'gps-courses')); ?></span>
                                        <span class="gps-sm-sub"><?php echo esc_html($entry->email); ?></span>
                                    </td>
                                    <td><?php echo esc_html($entry->phone ?: '—'); ?></td>
                                    <td><?php echo esc_html(date_i18n('M j, Y', strtotime($entry->created_at))); ?></td>
                                    <td><?php echo self::pill_html(self::waitlist_pill($entry->status)); ?></td>
                                    <td>
                                        <?php if ($entry->status === 'notified' && $entry->expires_at) :
                                            $expires = strtotime($entry->expires_at);
                                            $hours_left = round(($expires - current_time('timestamp')) / 3600);
                                            ?>
                                            <span class="<?php echo $hours_left < 12 ? 'gps-sm-urgent' : ''; ?>"><?php echo esc_html(date_i18n('M j, g:i A', $expires)); ?></span>
                                            <span class="gps-sm-sub"><?php
                                                /* translators: %d: hours */
                                                echo esc_html(sprintf(__('%dh left', 'gps-courses'), $hours_left));
                                            ?></span>
                                        <?php else : ?>
                                            <span class="gps-sm-muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="gps-sm-col-actions">
                                        <div class="gps-sm-actions">
                                            <?php if ($entry->status === 'waiting') : ?>
                                                <button type="button" class="gps-sm-action gps-notify-waitlist-entry" data-waitlist-id="<?php echo (int) $entry->id; ?>" data-seminar-id="<?php echo (int) $selected_seminar; ?>"><?php esc_html_e('Notify', 'gps-courses'); ?><span class="screen-reader-text"> <?php echo esc_html($who ?: $entry->email); ?></span></button>
                                            <?php endif; ?>
                                            <?php if (in_array($entry->status, ['waiting', 'notified'], true)) : ?>
                                                <button type="button" class="gps-sm-action is-danger gps-remove-waitlist" data-waitlist-id="<?php echo (int) $entry->id; ?>"><?php esc_html_e('Remove', 'gps-courses'); ?><span class="screen-reader-text"> <?php echo esc_html($who ?: $entry->email); ?></span></button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else : ?>
                <p class="gps-sm-empty-row"><?php esc_html_e('Nobody is on the waitlist for this program.', 'gps-courses'); ?></p>
            <?php endif; ?>
        </section>
        <?php
        self::close_screen();
    }
}
