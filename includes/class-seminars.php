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
        if (strpos($hook, 'gps-seminar') === false) {
            return;
        }

        // Check if CSS file exists before enqueuing
        $css_path = GPSC_PATH . 'assets/css/admin-seminars.css';
        if (file_exists($css_path)) {
            wp_enqueue_style(
                'gps-seminars-admin',
                GPSC_URL . 'assets/css/admin-seminars.css',
                [],
                GPSC_VERSION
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
                GPSC_VERSION,
                true
            );

            wp_localize_script('gps-seminars-admin', 'gpsSeminars', [
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('gps_seminars_nonce'),
                'i18n' => [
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

    /**
     * Render seminars list page
     */
    public static function render_seminars_page() {
        global $wpdb;

        // Get all seminars
        $seminars = get_posts([
            'post_type' => 'gps_seminar',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'orderby' => 'meta_value_num',
            'meta_key' => '_gps_seminar_year',
            'order' => 'DESC',
        ]);

        // Calculate overall statistics
        $total_registrations = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_registrations WHERE status IN ('active', 'completed')"
        );

        $active_registrations = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_registrations WHERE status = 'active'"
        );

        $total_sessions = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_sessions"
        );

        $total_attendance = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_attendance"
        );

        $total_credits = (int) $wpdb->get_var(
            "SELECT SUM(credits_awarded) FROM {$wpdb->prefix}gps_seminar_attendance"
        );

        // Get upcoming sessions
        $upcoming_sessions = $wpdb->get_results(
            "SELECT ss.*, p.post_title as seminar_name
             FROM {$wpdb->prefix}gps_seminar_sessions ss
             INNER JOIN {$wpdb->prefix}posts p ON ss.seminar_id = p.ID
             WHERE ss.session_date >= CURDATE()
             ORDER BY ss.session_date ASC
             LIMIT 5"
        );

        // Get recent registrations
        $recent_registrations = $wpdb->get_results(
            "SELECT sr.*, u.display_name, u.user_email, p.post_title as seminar_name
             FROM {$wpdb->prefix}gps_seminar_registrations sr
             LEFT JOIN {$wpdb->prefix}users u ON sr.user_id = u.ID
             INNER JOIN {$wpdb->prefix}posts p ON sr.seminar_id = p.ID
             ORDER BY sr.registration_date DESC
             LIMIT 5"
        );

        ?>
        <div class="wrap gps-seminars-wrap">
            <h1><?php _e('Seminars Overview', 'gps-courses'); ?></h1>

            <!-- Quick Actions -->
            <div style="margin: 20px 0;">
                <a href="<?php echo admin_url('post-new.php?post_type=gps_seminar'); ?>" class="button button-primary">
                    <?php _e('Add Seminar', 'gps-courses'); ?>
                </a>
                <a href="<?php echo admin_url('edit.php?post_type=gps_seminar'); ?>" class="button">
                    <?php _e('Manage Seminars', 'gps-courses'); ?>
                </a>
                <a href="<?php echo admin_url('admin.php?page=gps-seminar-registrants'); ?>" class="button">
                    <?php _e('View Registrants', 'gps-courses'); ?>
                </a>
                <a href="<?php echo admin_url('admin.php?page=gps-seminar-attendance'); ?>" class="button">
                    <?php _e('Check-in Session', 'gps-courses'); ?>
                </a>
            </div>

            <!-- Statistics Cards -->
            <div class="gps-dashboard-cards">
                <div class="gps-card card-primary">
                    <h3><?php _e('Total Registrations', 'gps-courses'); ?></h3>
                    <div class="card-value"><?php echo number_format($total_registrations); ?></div>
                    <div class="card-label"><?php echo $active_registrations; ?> <?php _e('currently active', 'gps-courses'); ?></div>
                </div>

                <div class="gps-card card-success">
                    <h3><?php _e('Total Sessions', 'gps-courses'); ?></h3>
                    <div class="card-value"><?php echo number_format($total_sessions); ?></div>
                    <div class="card-label"><?php _e('across all seminars', 'gps-courses'); ?></div>
                </div>

                <div class="gps-card card-info">
                    <h3><?php _e('Total Attendance', 'gps-courses'); ?></h3>
                    <div class="card-value"><?php echo number_format($total_attendance); ?></div>
                    <div class="card-label"><?php _e('check-ins recorded', 'gps-courses'); ?></div>
                </div>

                <div class="gps-card card-warning">
                    <h3><?php _e('CE Credits Awarded', 'gps-courses'); ?></h3>
                    <div class="card-value"><?php echo number_format($total_credits); ?></div>
                    <div class="card-label"><?php _e('total credits issued', 'gps-courses'); ?></div>
                </div>
            </div>

            <!-- Seminars List -->
            <div class="gps-seminar-list">
                <h2 style="padding: 20px; margin: 0; border-bottom: 1px solid #ddd;">
                    <?php _e('Active Seminars', 'gps-courses'); ?>
                </h2>
                <?php if (!empty($seminars)): ?>
                    <table>
                        <thead>
                            <tr>
                                <th><?php _e('Seminar', 'gps-courses'); ?></th>
                                <th><?php _e('Year', 'gps-courses'); ?></th>
                                <th><?php _e('Enrollment', 'gps-courses'); ?></th>
                                <th><?php _e('Capacity', 'gps-courses'); ?></th>
                                <th><?php _e('Sessions', 'gps-courses'); ?></th>
                                <th><?php _e('Actions', 'gps-courses'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($seminars as $seminar):
                                $year = get_post_meta($seminar->ID, '_gps_seminar_year', true);
                                $capacity = (int) get_post_meta($seminar->ID, '_gps_seminar_capacity', true) ?: 50;
                                $enrolled = self::get_enrollment_count($seminar->ID);
                                $sessions = self::get_sessions($seminar->ID);
                                $percentage = $capacity > 0 ? ($enrolled / $capacity) * 100 : 0;
                                $progress_class = $percentage < 50 ? 'progress-low' : ($percentage < 80 ? 'progress-medium' : 'progress-high');
                            ?>
                                <tr>
                                    <td>
                                        <strong><?php echo esc_html($seminar->post_title); ?></strong>
                                    </td>
                                    <td><?php echo esc_html($year); ?></td>
                                    <td>
                                        <strong><?php echo $enrolled; ?></strong> / <?php echo $capacity; ?>
                                        <div class="progress-bar">
                                            <div class="progress-bar-fill <?php echo $progress_class; ?>"
                                                 style="width: <?php echo min(100, $percentage); ?>%"></div>
                                        </div>
                                    </td>
                                    <td>
                                        <?php
                                        $available = $capacity - $enrolled;
                                        echo $available > 0 ? $available : '<span style="color: #dc3232;">Full</span>';
                                        ?>
                                    </td>
                                    <td><?php echo count($sessions); ?> sessions</td>
                                    <td>
                                        <a href="<?php echo admin_url('post.php?post=' . $seminar->ID . '&action=edit'); ?>"
                                           class="button button-small"><?php _e('Edit', 'gps-courses'); ?></a>
                                        <a href="<?php echo admin_url('admin.php?page=gps-seminar-registrants&seminar_id=' . $seminar->ID); ?>"
                                           class="button button-small"><?php _e('Registrants', 'gps-courses'); ?></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div style="padding: 40px; text-align: center;">
                        <p><?php _e('No seminars found.', 'gps-courses'); ?></p>
                        <a href="<?php echo admin_url('post-new.php?post_type=gps_seminar'); ?>" class="button button-primary">
                            <?php _e('Create Your First Seminar', 'gps-courses'); ?>
                        </a>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Two Column Layout -->
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-top: 20px;">

                <!-- Upcoming Sessions -->
                <div class="gps-seminar-list">
                    <h2 style="padding: 20px; margin: 0; border-bottom: 1px solid #ddd;">
                        <?php _e('Upcoming Sessions', 'gps-courses'); ?>
                    </h2>
                    <?php if (!empty($upcoming_sessions)): ?>
                        <table>
                            <thead>
                                <tr>
                                    <th><?php _e('Session', 'gps-courses'); ?></th>
                                    <th><?php _e('Date', 'gps-courses'); ?></th>
                                    <th><?php _e('Topic', 'gps-courses'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($upcoming_sessions as $session): ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo esc_html($session->seminar_name); ?></strong><br>
                                            <small>Session <?php echo $session->session_number; ?></small>
                                        </td>
                                        <td>
                                            <?php echo date('M j, Y', strtotime($session->session_date)); ?><br>
                                            <small><?php echo date('g:i A', strtotime($session->session_time_start)); ?></small>
                                        </td>
                                        <td><?php echo esc_html($session->topic); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <div style="padding: 20px;">
                            <p><?php _e('No upcoming sessions scheduled.', 'gps-courses'); ?></p>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Recent Registrations -->
                <div class="gps-seminar-list">
                    <h2 style="padding: 20px; margin: 0; border-bottom: 1px solid #ddd;">
                        <?php _e('Recent Registrations', 'gps-courses'); ?>
                    </h2>
                    <?php if (!empty($recent_registrations)): ?>
                        <table>
                            <thead>
                                <tr>
                                    <th><?php _e('Participant', 'gps-courses'); ?></th>
                                    <th><?php _e('Seminar', 'gps-courses'); ?></th>
                                    <th><?php _e('Date', 'gps-courses'); ?></th>
                                    <th><?php _e('Status', 'gps-courses'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recent_registrations as $reg): ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo esc_html($reg->display_name ?: 'Guest'); ?></strong><br>
                                            <small><?php echo esc_html($reg->user_email); ?></small>
                                        </td>
                                        <td><?php echo esc_html($reg->seminar_name); ?></td>
                                        <td><?php echo date('M j, Y', strtotime($reg->registration_date)); ?></td>
                                        <td>
                                            <span class="registration-status status-<?php echo esc_attr($reg->status); ?>">
                                                <?php echo ucfirst($reg->status); ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <div style="padding: 20px;">
                            <p><?php _e('No recent registrations.', 'gps-courses'); ?></p>
                        </div>
                    <?php endif; ?>
                </div>

            </div>
        </div>
        <?php
    }

    /**
     * Render registrants page
     */
    public static function render_registrants_page() {
        global $wpdb;

        // Get all seminars
        $seminars = get_posts([
            'post_type' => 'gps_seminar',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        // Get selected seminar
        $selected_seminar = isset($_GET['seminar_id']) ? (int) $_GET['seminar_id'] : 0;

        // Get registrations for selected seminar
        $registrations = [];
        if ($selected_seminar) {
            $registrations = $wpdb->get_results($wpdb->prepare(
                "SELECT sr.*, u.display_name, u.user_email
                 FROM {$wpdb->prefix}gps_seminar_registrations sr
                 LEFT JOIN {$wpdb->prefix}users u ON sr.user_id = u.ID
                 WHERE sr.seminar_id = %d
                 ORDER BY sr.registration_date DESC",
                $selected_seminar
            ));
        }
        ?>
        <div class="wrap">
            <h1><?php _e('Registrants', 'gps-courses'); ?></h1>

            <div class="tablenav top">
                <div class="alignleft actions">
                    <form method="get" action="">
                        <input type="hidden" name="page" value="gps-seminar-registrants">
                        <label for="seminar-filter"><?php _e('Filter by Seminar:', 'gps-courses'); ?></label>
                        <select name="seminar_id" id="seminar-filter" onchange="this.form.submit()">
                            <option value=""><?php _e('Select a seminar...', 'gps-courses'); ?></option>
                            <?php foreach ($seminars as $seminar): ?>
                                <option value="<?php echo $seminar->ID; ?>" <?php selected($selected_seminar, $seminar->ID); ?>>
                                    <?php echo esc_html($seminar->post_title); ?>
                                    (<?php echo get_post_meta($seminar->ID, '_gps_seminar_year', true); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>
            </div>

            <?php if ($selected_seminar && !empty($registrations)): ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th><?php _e('ID', 'gps-courses'); ?></th>
                            <th><?php _e('Participant', 'gps-courses'); ?></th>
                            <th><?php _e('Email', 'gps-courses'); ?></th>
                            <th><?php _e('QR Code', 'gps-courses'); ?></th>
                            <th><?php _e('Registration Date', 'gps-courses'); ?></th>
                            <th><?php _e('Sessions', 'gps-courses'); ?></th>
                            <th><?php _e('Scans', 'gps-courses'); ?></th>
                            <th><?php _e('Status', 'gps-courses'); ?></th>
                            <th><?php _e('Order ID', 'gps-courses'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($registrations as $reg): ?>
                        <tr>
                            <td><strong>#<?php echo $reg->id; ?></strong></td>
                            <td><?php echo esc_html($reg->display_name ?: 'Guest'); ?></td>
                            <td><?php echo esc_html($reg->user_email); ?></td>
                            <td>
                                <code style="font-size: 10px;"><?php echo esc_html($reg->qr_code); ?></code>
                                <?php if ($reg->qr_code_path): ?>
                                    <?php
                                    $upload_dir = wp_upload_dir();
                                    $qr_url = $upload_dir['baseurl'] . '/' . $reg->qr_code_path;
                                    ?>
                                    <br><a href="<?php echo esc_url($qr_url); ?>" target="_blank"><?php _e('View QR', 'gps-courses'); ?></a>
                                <?php endif; ?>
                            </td>
                            <td><?php echo date('M j, Y g:i A', strtotime($reg->registration_date)); ?></td>
                            <td>
                                <strong><?php echo $reg->sessions_completed; ?></strong> / 10
                                <br><small><?php echo $reg->sessions_remaining; ?> remaining</small>
                            </td>
                            <td>
                                <span class="<?php echo $reg->qr_scan_count >= 10 ? 'error' : ''; ?>">
                                    <?php echo $reg->qr_scan_count; ?> / 10
                                </span>
                            </td>
                            <td>
                                <span class="status-<?php echo esc_attr($reg->status); ?>">
                                    <?php echo ucfirst($reg->status); ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($reg->order_id): ?>
                                    <a href="<?php echo admin_url('post.php?post=' . $reg->order_id . '&action=edit'); ?>">
                                        #<?php echo $reg->order_id; ?>
                                    </a>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <p class="description">
                    <?php printf(__('Showing %d registrations', 'gps-courses'), count($registrations)); ?>
                </p>

            <?php elseif ($selected_seminar): ?>
                <div class="notice notice-warning">
                    <p><?php _e('No registrations found for this seminar.', 'gps-courses'); ?></p>
                </div>
            <?php else: ?>
                <div class="notice notice-info">
                    <p><?php _e('Please select a seminar to view registrations.', 'gps-courses'); ?></p>
                </div>
            <?php endif; ?>

            <style>
                .status-active { color: #46b450; font-weight: 600; }
                .status-completed { color: #00a0d2; font-weight: 600; }
                .status-cancelled { color: #dc3232; font-weight: 600; }
                .tablenav { margin: 20px 0; }
                .tablenav select { margin-left: 10px; }
            </style>
        </div>
        <?php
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
     * Render reports page
     */
    public static function render_reports_page() {
        global $wpdb;

        // Get selected seminar or show all
        $selected_seminar = isset($_GET['seminar_id']) ? (int) $_GET['seminar_id'] : 0;

        // Get all seminars for filter
        $seminars = get_posts([
            'post_type' => 'gps_seminar',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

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

        ?>
        <div class="wrap gps-seminars-wrap">
            <h1><?php _e('Seminar Reports', 'gps-courses'); ?></h1>

            <!-- Filter -->
            <div class="tablenav top">
                <div class="alignleft actions">
                    <form method="get" action="">
                        <input type="hidden" name="page" value="gps-seminar-reports">
                        <label for="seminar-filter"><?php _e('Filter by Seminar:', 'gps-courses'); ?></label>
                        <select name="seminar_id" id="seminar-filter" onchange="this.form.submit()">
                            <option value=""><?php _e('All Seminars', 'gps-courses'); ?></option>
                            <?php foreach ($seminars as $seminar): ?>
                                <option value="<?php echo $seminar->ID; ?>" <?php selected($selected_seminar, $seminar->ID); ?>>
                                    <?php echo esc_html($seminar->post_title); ?>
                                    (<?php echo get_post_meta($seminar->ID, '_gps_seminar_year', true); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>
            </div>

            <!-- Overview Statistics -->
            <div class="gps-dashboard-cards">
                <div class="gps-card card-primary">
                    <h3><?php _e('Total Registrations', 'gps-courses'); ?></h3>
                    <div class="card-value"><?php echo number_format($total_registrations); ?></div>
                    <div class="card-label">
                        <?php echo $active_registrations; ?> active,
                        <?php echo $completed_registrations; ?> completed
                    </div>
                </div>

                <div class="gps-card card-success">
                    <h3><?php _e('Total Check-ins', 'gps-courses'); ?></h3>
                    <div class="card-value"><?php echo number_format($total_checkins); ?></div>
                    <div class="card-label">
                        <?php echo $makeup_sessions_used; ?> makeup sessions
                    </div>
                </div>

                <div class="gps-card card-info">
                    <h3><?php _e('CE Credits Awarded', 'gps-courses'); ?></h3>
                    <div class="card-value"><?php echo number_format($total_credits_awarded); ?></div>
                    <div class="card-label">
                        <?php printf(__('Avg: %.1f per participant', 'gps-courses'),
                                     $total_registrations > 0 ? $total_credits_awarded / $total_registrations : 0); ?>
                    </div>
                </div>

                <div class="gps-card card-warning">
                    <h3><?php _e('Total Revenue', 'gps-courses'); ?></h3>
                    <div class="card-value"><?php echo esc_html(class_exists(__NAMESPACE__ . '\Reports_Dashboard') ? Reports_Dashboard::money($revenue) : '$' . number_format($revenue, 2)); ?></div>
                    <div class="card-label">
                        <?php
                        /* translators: %d: number of paid orders */
                        echo esc_html(sprintf(_n('From %d paid order, net of refunds', 'From %d paid orders, net of refunds', $paid_orders, 'gps-courses'), $paid_orders));
                        ?>
                    </div>
                </div>
            </div>

            <!-- Registration Status Breakdown -->
            <div class="gps-seminar-list">
                <h2 style="padding: 20px; margin: 0; border-bottom: 1px solid #ddd;">
                    <?php _e('Registration Status Breakdown', 'gps-courses'); ?>
                </h2>
                <div style="padding: 30px; display: grid; grid-template-columns: repeat(3, 1fr); gap: 30px;">
                    <div style="text-align: center;">
                        <div style="font-size: 48px; font-weight: 700; color: #46b450;">
                            <?php echo $active_registrations; ?>
                        </div>
                        <div style="font-size: 14px; color: #646970; margin-top: 10px;">
                            <?php _e('Active Registrations', 'gps-courses'); ?>
                            <div class="progress-bar" style="margin-top: 10px;">
                                <div class="progress-bar-fill progress-high"
                                     style="width: <?php echo $total_registrations > 0 ? ($active_registrations / $total_registrations * 100) : 0; ?>%"></div>
                            </div>
                        </div>
                    </div>
                    <div style="text-align: center;">
                        <div style="font-size: 48px; font-weight: 700; color: #00a0d2;">
                            <?php echo $completed_registrations; ?>
                        </div>
                        <div style="font-size: 14px; color: #646970; margin-top: 10px;">
                            <?php _e('Completed Programs', 'gps-courses'); ?>
                            <div class="progress-bar" style="margin-top: 10px;">
                                <div class="progress-bar-fill progress-high"
                                     style="width: <?php echo $total_registrations > 0 ? ($completed_registrations / $total_registrations * 100) : 0; ?>%"></div>
                            </div>
                        </div>
                    </div>
                    <div style="text-align: center;">
                        <div style="font-size: 48px; font-weight: 700; color: #dc3232;">
                            <?php echo $cancelled_registrations; ?>
                        </div>
                        <div style="font-size: 14px; color: #646970; margin-top: 10px;">
                            <?php _e('Cancelled', 'gps-courses'); ?>
                            <div class="progress-bar" style="margin-top: 10px;">
                                <div class="progress-bar-fill progress-low"
                                     style="width: <?php echo $total_registrations > 0 ? ($cancelled_registrations / $total_registrations * 100) : 0; ?>%"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Session Attendance Rates -->
            <?php if (!empty($session_attendance)): ?>
                <div class="gps-seminar-list">
                    <h2 style="padding: 20px; margin: 0; border-bottom: 1px solid #ddd;">
                        <?php _e('Session Attendance Rates', 'gps-courses'); ?>
                    </h2>
                    <table>
                        <thead>
                            <tr>
                                <th><?php _e('Session', 'gps-courses'); ?></th>
                                <th><?php _e('Date', 'gps-courses'); ?></th>
                                <th><?php _e('Topic', 'gps-courses'); ?></th>
                                <th><?php _e('Registrants', 'gps-courses'); ?></th>
                                <th><?php _e('Checked In', 'gps-courses'); ?></th>
                                <th><?php _e('Attendance Rate', 'gps-courses'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($session_attendance as $session):
                                $rate = (float) $session->attendance_rate;
                                $rate_class = $rate >= 80 ? 'progress-high' : ($rate >= 60 ? 'progress-medium' : 'progress-low');
                            ?>
                                <tr>
                                    <td><strong>#<?php echo $session->session_number; ?></strong></td>
                                    <td><?php echo date('M j, Y', strtotime($session->session_date)); ?></td>
                                    <td><?php echo esc_html($session->topic); ?></td>
                                    <td><?php echo $session->total_registrants; ?></td>
                                    <td><?php echo $session->checked_in; ?></td>
                                    <td>
                                        <strong><?php echo $rate; ?>%</strong>
                                        <div class="progress-bar">
                                            <div class="progress-bar-fill <?php echo $rate_class; ?>"
                                                 style="width: <?php echo $rate; ?>%"></div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <!-- Top Participants -->
            <?php if (!empty($top_participants)): ?>
                <div class="gps-seminar-list">
                    <h2 style="padding: 20px; margin: 0; border-bottom: 1px solid #ddd;">
                        <?php _e('Top Participants', 'gps-courses'); ?>
                    </h2>
                    <table>
                        <thead>
                            <tr>
                                <th><?php _e('Participant', 'gps-courses'); ?></th>
                                <th><?php _e('Email', 'gps-courses'); ?></th>
                                <th><?php _e('Sessions Completed', 'gps-courses'); ?></th>
                                <th><?php _e('Check-ins', 'gps-courses'); ?></th>
                                <th><?php _e('CE Credits', 'gps-courses'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($top_participants as $participant): ?>
                                <tr>
                                    <td><strong><?php echo esc_html($participant->display_name ?: 'Guest'); ?></strong></td>
                                    <td><?php echo esc_html($participant->user_email); ?></td>
                                    <td><?php echo $participant->sessions_completed; ?> / 10</td>
                                    <td><?php echo $participant->total_checkins; ?></td>
                                    <td><strong><?php echo $participant->total_credits; ?> CE</strong></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <!-- Export Options -->
            <div style="margin: 20px 0; padding: 20px; background: #f6f7f7; border-radius: 8px;">
                <h3><?php _e('Export Reports', 'gps-courses'); ?></h3>
                <p><?php _e('Generate detailed reports for analysis:', 'gps-courses'); ?></p>
                <?php
                // Exports center (Reports › Exports) with the seminar datasets preselected
                $export_base = admin_url('admin.php?page=gps-reports&view=exports');
                $export_scope = $selected_seminar ? 's:' . $selected_seminar : 'all';
                ?>
                <a href="<?php echo esc_url(add_query_arg(['dataset' => 'seminars', 'scope' => rawurlencode($export_scope)], $export_base)); ?>" class="button button-secondary">
                    <?php _e('Export All Registrations', 'gps-courses'); ?>
                </a>
                <a href="<?php echo esc_url(add_query_arg(['dataset' => 'seminar_attendance', 'scope' => rawurlencode($export_scope)], $export_base)); ?>" class="button button-secondary">
                    <?php _e('Export Attendance Records', 'gps-courses'); ?>
                </a>
            </div>

        </div>
        <?php
    }

    /**
     * Render waitlist management page
     */
    public static function render_waitlist_page() {
        global $wpdb;

        // Get all seminars
        $seminars = get_posts([
            'post_type' => 'gps_seminar',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        // Get selected seminar
        $selected_seminar = isset($_GET['seminar_id']) ? (int) $_GET['seminar_id'] : 0;

        // Get waitlist for selected seminar
        $waitlist_entries = [];
        if ($selected_seminar) {
            $waitlist_entries = Seminar_Waitlist::get_seminar_waitlist($selected_seminar, null); // All statuses
        }

        ?>
        <div class="wrap">
            <h1><?php _e('Waitlist', 'gps-courses'); ?></h1>

            <!-- Seminar Filter -->
            <div class="gps-filter-bar">
                <form method="get" action="">
                    <input type="hidden" name="page" value="gps-seminar-waitlist">
                    <select name="seminar_id" id="seminar_id" onchange="this.form.submit()">
                        <option value=""><?php _e('Select a seminar...', 'gps-courses'); ?></option>
                        <?php foreach ($seminars as $seminar):
                            $year = get_post_meta($seminar->ID, '_gps_seminar_year', true);
                            $capacity = (int) get_post_meta($seminar->ID, '_gps_seminar_capacity', true) ?: 50;
                            $enrolled = self::get_enrollment_count($seminar->ID);
                            $available = $capacity - $enrolled;
                            $waitlist_count = Seminar_Waitlist::get_waitlist_count($seminar->ID);
                        ?>
                            <option value="<?php echo $seminar->ID; ?>" <?php selected($selected_seminar, $seminar->ID); ?>>
                                <?php echo esc_html($seminar->post_title . ' (' . $year . ')'); ?>
                                - <?php echo $enrolled . '/' . $capacity; ?> enrolled
                                <?php if ($waitlist_count > 0): ?>
                                    (<?php echo $waitlist_count; ?> waiting)
                                <?php endif; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <?php if ($selected_seminar): ?>
                <?php
                $seminar = get_post($selected_seminar);
                $year = get_post_meta($selected_seminar, '_gps_seminar_year', true);
                $capacity = (int) get_post_meta($selected_seminar, '_gps_seminar_capacity', true) ?: 50;
                $enrolled = self::get_enrollment_count($selected_seminar);
                $available = $capacity - $enrolled;
                $is_full = $available <= 0;
                ?>

                <div class="gps-seminar-card">
                    <div class="gps-card-header">
                        <h2><?php echo esc_html($seminar->post_title . ' (' . $year . ')'); ?></h2>
                        <div class="gps-capacity-info">
                            <span class="capacity-label"><?php _e('Capacity:', 'gps-courses'); ?></span>
                            <span class="capacity-value <?php echo $is_full ? 'full' : ''; ?>">
                                <?php echo $enrolled . ' / ' . $capacity; ?>
                            </span>
                            <?php if ($is_full): ?>
                                <span class="capacity-status full"><?php _e('FULL', 'gps-courses'); ?></span>
                            <?php else: ?>
                                <span class="capacity-status available"><?php echo sprintf(__('%d spots available', 'gps-courses'), $available); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($available > 0): ?>
                        <div class="gps-notice notice-info">
                            <p>
                                <strong><?php _e('Note:', 'gps-courses'); ?></strong>
                                <?php printf(__('This seminar has %d spots available. You can manually notify people on the waitlist below.', 'gps-courses'), $available); ?>
                            </p>
                            <?php if (!empty($waitlist_entries)): ?>
                                <button type="button" class="button button-primary gps-notify-next-waitlist" data-seminar-id="<?php echo $selected_seminar; ?>">
                                    <?php _e('Notify Next Person on Waitlist', 'gps-courses'); ?>
                                </button>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($waitlist_entries)): ?>
                        <table class="gps-table">
                            <thead>
                                <tr>
                                    <th><?php _e('Position', 'gps-courses'); ?></th>
                                    <th><?php _e('Name', 'gps-courses'); ?></th>
                                    <th><?php _e('Email', 'gps-courses'); ?></th>
                                    <th><?php _e('Phone', 'gps-courses'); ?></th>
                                    <th><?php _e('Joined', 'gps-courses'); ?></th>
                                    <th><?php _e('Status', 'gps-courses'); ?></th>
                                    <th><?php _e('Expires', 'gps-courses'); ?></th>
                                    <th><?php _e('Actions', 'gps-courses'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($waitlist_entries as $entry): ?>
                                    <tr class="waitlist-status-<?php echo esc_attr($entry->status); ?>">
                                        <td><strong>#<?php echo $entry->position; ?></strong></td>
                                        <td><?php echo esc_html(trim($entry->first_name . ' ' . $entry->last_name) ?: 'N/A'); ?></td>
                                        <td><?php echo esc_html($entry->email); ?></td>
                                        <td><?php echo esc_html($entry->phone ?: 'N/A'); ?></td>
                                        <td><?php echo date('M j, Y', strtotime($entry->created_at)); ?></td>
                                        <td>
                                            <span class="waitlist-badge status-<?php echo esc_attr($entry->status); ?>">
                                                <?php echo ucfirst($entry->status); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($entry->status === 'notified' && $entry->expires_at): ?>
                                                <?php
                                                $expires = strtotime($entry->expires_at);
                                                $now = current_time('timestamp');
                                                $hours_left = round(($expires - $now) / 3600);
                                                ?>
                                                <span class="expires-time <?php echo $hours_left < 12 ? 'urgent' : ''; ?>">
                                                    <?php echo date('M j, g:i A', $expires); ?>
                                                    <small>(<?php echo $hours_left; ?>h left)</small>
                                                </span>
                                            <?php else: ?>
                                                <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($entry->status === 'waiting'): ?>
                                                <button type="button" class="button button-small gps-notify-waitlist-entry" data-waitlist-id="<?php echo $entry->id; ?>" data-seminar-id="<?php echo $selected_seminar; ?>">
                                                    <?php _e('Notify', 'gps-courses'); ?>
                                                </button>
                                            <?php endif; ?>
                                            <?php if (in_array($entry->status, ['waiting', 'notified'])): ?>
                                                <button type="button" class="button button-small button-link-delete gps-remove-waitlist" data-waitlist-id="<?php echo $entry->id; ?>">
                                                    <?php _e('Remove', 'gps-courses'); ?>
                                                </button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>

                        <style>
                            .waitlist-status-waiting {
                                background: #f9f9f9;
                            }
                            .waitlist-status-notified {
                                background: #fff9e6;
                            }
                            .waitlist-status-converted,
                            .waitlist-status-expired,
                            .waitlist-status-removed {
                                opacity: 0.6;
                            }
                            .waitlist-badge {
                                padding: 4px 10px;
                                border-radius: 12px;
                                font-size: 11px;
                                font-weight: 600;
                                text-transform: uppercase;
                            }
                            .waitlist-badge.status-waiting {
                                background: #e5f5fa;
                                color: #00527c;
                            }
                            .waitlist-badge.status-notified {
                                background: #fff9e6;
                                color: #856404;
                            }
                            .waitlist-badge.status-converted {
                                background: #d4edda;
                                color: #155724;
                            }
                            .waitlist-badge.status-expired {
                                background: #f8d7da;
                                color: #721c24;
                            }
                            .waitlist-badge.status-removed {
                                background: #e2e3e5;
                                color: #383d41;
                            }
                            .expires-time.urgent {
                                color: #dc3232;
                                font-weight: 600;
                            }
                            .gps-capacity-info {
                                display: flex;
                                align-items: center;
                                gap: 10px;
                            }
                            .capacity-status {
                                padding: 4px 12px;
                                border-radius: 4px;
                                font-size: 12px;
                                font-weight: 600;
                                text-transform: uppercase;
                            }
                            .capacity-status.full {
                                background: #f8d7da;
                                color: #721c24;
                            }
                            .capacity-status.available {
                                background: #d4edda;
                                color: #155724;
                            }
                            .capacity-value.full {
                                color: #dc3232;
                                font-weight: 700;
                            }
                            .gps-notice {
                                padding: 15px;
                                margin: 20px 0;
                                border-left: 4px solid #007bff;
                                background: #e5f5fa;
                            }
                        </style>

                        <script>
                        jQuery(document).ready(function($) {
                            // Notify next person on waitlist
                            $('.gps-notify-next-waitlist').on('click', function() {
                                const $btn = $(this);
                                const seminarId = $btn.data('seminar-id');

                                if (!confirm('<?php _e('Notify the next person on the waitlist?', 'gps-courses'); ?>')) {
                                    return;
                                }

                                $btn.prop('disabled', true).text('<?php _e('Notifying...', 'gps-courses'); ?>');

                                $.ajax({
                                    url: ajaxurl,
                                    method: 'POST',
                                    data: {
                                        action: 'gps_notify_waitlist',
                                        seminar_id: seminarId,
                                        nonce: '<?php echo wp_create_nonce('gps_courses_nonce'); ?>'
                                    },
                                    success: function(response) {
                                        if (response.success) {
                                            alert(response.data.message);
                                            location.reload();
                                        } else {
                                            alert(response.data.message);
                                            $btn.prop('disabled', false).text('<?php _e('Notify Next Person on Waitlist', 'gps-courses'); ?>');
                                        }
                                    },
                                    error: function() {
                                        alert('<?php _e('An error occurred. Please try again.', 'gps-courses'); ?>');
                                        $btn.prop('disabled', false).text('<?php _e('Notify Next Person on Waitlist', 'gps-courses'); ?>');
                                    }
                                });
                            });

                            // Notify specific waitlist entry
                            $('.gps-notify-waitlist-entry').on('click', function() {
                                const $btn = $(this);
                                const seminarId = $btn.data('seminar-id');

                                if (!confirm('<?php _e('Notify this person?', 'gps-courses'); ?>')) {
                                    return;
                                }

                                $btn.prop('disabled', true).text('<?php _e('Notifying...', 'gps-courses'); ?>');

                                $.ajax({
                                    url: ajaxurl,
                                    method: 'POST',
                                    data: {
                                        action: 'gps_notify_waitlist',
                                        seminar_id: seminarId,
                                        nonce: '<?php echo wp_create_nonce('gps_courses_nonce'); ?>'
                                    },
                                    success: function(response) {
                                        if (response.success) {
                                            alert(response.data.message);
                                            location.reload();
                                        } else {
                                            alert(response.data.message);
                                            $btn.prop('disabled', false).text('<?php _e('Notify', 'gps-courses'); ?>');
                                        }
                                    },
                                    error: function() {
                                        alert('<?php _e('An error occurred. Please try again.', 'gps-courses'); ?>');
                                        $btn.prop('disabled', false).text('<?php _e('Notify', 'gps-courses'); ?>');
                                    }
                                });
                            });

                            // Remove from waitlist
                            $('.gps-remove-waitlist').on('click', function() {
                                const $btn = $(this);
                                const waitlistId = $btn.data('waitlist-id');

                                if (!confirm('<?php _e('Remove this person from the waitlist?', 'gps-courses'); ?>')) {
                                    return;
                                }

                                $btn.prop('disabled', true).text('<?php _e('Removing...', 'gps-courses'); ?>');

                                $.ajax({
                                    url: ajaxurl,
                                    method: 'POST',
                                    data: {
                                        action: 'gps_remove_from_waitlist',
                                        waitlist_id: waitlistId,
                                        nonce: '<?php echo wp_create_nonce('gps_courses_nonce'); ?>'
                                    },
                                    success: function(response) {
                                        if (response.success) {
                                            alert(response.data.message);
                                            location.reload();
                                        } else {
                                            alert(response.data.message);
                                            $btn.prop('disabled', false).text('<?php _e('Remove', 'gps-courses'); ?>');
                                        }
                                    },
                                    error: function() {
                                        alert('<?php _e('An error occurred. Please try again.', 'gps-courses'); ?>');
                                        $btn.prop('disabled', false).text('<?php _e('Remove', 'gps-courses'); ?>');
                                    }
                                });
                            });
                        });
                        </script>

                    <?php else: ?>
                        <div class="gps-no-data">
                            <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M9 11l3 3L22 4"></path>
                                <path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"></path>
                            </svg>
                            <h3><?php _e('No Waitlist Entries', 'gps-courses'); ?></h3>
                            <p><?php _e('There are no people on the waitlist for this seminar.', 'gps-courses'); ?></p>
                        </div>
                    <?php endif; ?>
                </div>

            <?php else: ?>
                <div class="gps-no-selection">
                    <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M16 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"></path>
                        <circle cx="8.5" cy="7" r="4"></circle>
                        <line x1="20" y1="8" x2="20" y2="14"></line>
                        <line x1="23" y1="11" x2="17" y2="11"></line>
                    </svg>
                    <h3><?php _e('Select a Seminar', 'gps-courses'); ?></h3>
                    <p><?php _e('Choose a seminar from the dropdown above to view and manage its waitlist.', 'gps-courses'); ?></p>
                </div>
            <?php endif; ?>

        </div>
        <?php
    }
}
