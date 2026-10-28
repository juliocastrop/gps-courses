<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Attendance Management
 * Handles QR code scanning, check-ins, and attendance tracking
 */
class Attendance {

    /** Seconds after a check-in during which the person who made it can undo it. */
    const UNDO_WINDOW = 600;

    public static function init() {
        // Add admin menu
        add_action('admin_menu', [__CLASS__, 'add_admin_menu']);

        // AJAX handlers
        add_action('wp_ajax_gps_scan_ticket', [__CLASS__, 'ajax_scan_ticket']);
        add_action('wp_ajax_gps_manual_checkin', [__CLASS__, 'ajax_manual_checkin']);
        add_action('wp_ajax_gps_search_attendees', [__CLASS__, 'ajax_search_attendees']);
        add_action('wp_ajax_gps_get_attendance_stats', [__CLASS__, 'ajax_get_attendance_stats']);
        add_action('wp_ajax_gps_get_recent_checkins', [__CLASS__, 'ajax_get_recent_checkins']);
        add_action('wp_ajax_gps_get_event_stats', [__CLASS__, 'ajax_get_event_stats']);
        add_action('wp_ajax_gps_undo_checkin', [__CLASS__, 'ajax_undo_checkin']);

        // Enqueue scripts
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_scripts']);
    }

    /**
     * Add admin menu
     */
    public static function add_admin_menu() {
        add_submenu_page(
            'gps-dashboard',
            __('Course Scanner', 'gps-courses'),
            __('Attendance Scanner', 'gps-courses'),
            'manage_options',
            'gps-attendance',
            [__CLASS__, 'render_scanner_page']
        );

        add_submenu_page(
            'gps-dashboard',
            __('Attendance Report', 'gps-courses'),
            __('Attendance Report', 'gps-courses'),
            'manage_options',
            'gps-attendance-report',
            [__CLASS__, 'render_report_page']
        );
    }

    /**
     * Styles shared by the check-in screens (course scanner, seminar
     * sessions, attendance report): the GPS admin look (admin-settings.css,
     * #gps-settings wrapper) plus admin-attendance.css.
     */
    public static function enqueue_checkin_styles() {
        $set_css = GPSC_PATH . 'assets/css/admin-settings.css';
        $css     = GPSC_PATH . 'assets/css/admin-attendance.css';
        wp_enqueue_style('gps-ci-font', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap', [], null);
        wp_enqueue_style('gps-settings', GPSC_URL . 'assets/css/admin-settings.css', ['gps-ci-font'], file_exists($set_css) ? (string) filemtime($set_css) : GPSC_VERSION);
        wp_enqueue_style('gps-admin-attendance', GPSC_URL . 'assets/css/admin-attendance.css', ['gps-settings'], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
    }

    /**
     * Camera library + the shared scanner kit (tabs, camera, sound, result card).
     */
    public static function enqueue_checkin_kit() {
        $kit = GPSC_PATH . 'assets/js/admin-checkin-kit.js';
        wp_enqueue_script(
            'html5-qrcode',
            'https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js',
            [],
            '2.3.8',
            true
        );
        wp_enqueue_script('gps-checkin-kit', GPSC_URL . 'assets/js/admin-checkin-kit.js', ['jquery', 'html5-qrcode'], file_exists($kit) ? (string) filemtime($kit) : GPSC_VERSION, true);
        wp_localize_script('gps-checkin-kit', 'gpsCheckinKit', [
            'i18n' => [
                'camera_error'     => __('Camera access error', 'gps-courses'),
                'camera_denied'    => __('Camera permission denied. Allow camera access in your browser settings.', 'gps-courses'),
                'camera_missing'   => __('No camera found. Connect a camera or use another device.', 'gps-courses'),
                'camera_busy'      => __('The camera is in use by another application.', 'gps-courses'),
                'camera_nolib'     => __('The scanner library did not load. Reload the page.', 'gps-courses'),
                'starting'         => __('Starting…', 'gps-courses'),
                'scanner_started'  => __('Camera on. Point it at the ticket QR.', 'gps-courses'),
                'scanner_stopped'  => __('Camera off.', 'gps-courses'),
                'camera_n'         => __('Camera %1$d of %2$d', 'gps-courses'),
            ],
        ]);
    }

    /**
     * Enqueue scripts
     */
    public static function enqueue_scripts($hook) {
        if ($hook !== 'gps-courses_page_gps-attendance' && $hook !== 'gps-courses_page_gps-attendance-report') {
            return;
        }

        self::enqueue_checkin_styles();
        $js = GPSC_PATH . 'assets/js/admin-attendance.js';

        if ($hook === 'gps-courses_page_gps-attendance-report') {
            // The report is rendered on the server; the script only submits the course picker.
            wp_enqueue_script('gps-admin-attendance', GPSC_URL . 'assets/js/admin-attendance.js', ['jquery'], file_exists($js) ? (string) filemtime($js) : GPSC_VERSION, true);
            return;
        }

        // QR Scanner library + shared kit
        self::enqueue_checkin_kit();

        // Admin attendance script
        wp_enqueue_script(
            'gps-admin-attendance',
            GPSC_URL . 'assets/js/admin-attendance.js',
            ['jquery', 'html5-qrcode', 'gps-checkin-kit'],
            file_exists($js) ? (string) filemtime($js) : GPSC_VERSION,
            true
        );

        // Localize script
        wp_localize_script('gps-admin-attendance', 'gpsAttendance', [
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('gps_attendance_nonce'),
            'reportUrl' => admin_url('admin.php?page=gps-attendance-report'),
            'undoWindow' => self::UNDO_WINDOW,
            'i18n' => [
                'starting' => __('Starting...', 'gps-courses'),
                'start_scanner' => __('Start camera', 'gps-courses'),
                'scanner_started' => __('Scanner started. Point camera at QR code.', 'gps-courses'),
                'camera_error' => __('Camera access error', 'gps-courses'),
                'scanner_stopped' => __('Scanner stopped.', 'gps-courses'),
                'processing' => __('Processing...', 'gps-courses'),
                'check_in_success' => __('Check-in Successful!', 'gps-courses'),
                'attendee' => __('Attendee', 'gps-courses'),
                'event' => __('Course', 'gps-courses'),
                'ticket' => __('Ticket', 'gps-courses'),
                'time' => __('Time', 'gps-courses'),
                'credits_awarded' => __('CE Credits Awarded', 'gps-courses'),
                'enter_ticket_code' => __('Please enter a ticket code.', 'gps-courses'),
                'ajax_error' => __('An error occurred. Please try again.', 'gps-courses'),
                'searching' => __('Searching...', 'gps-courses'),
                'search_min_chars' => __('Please enter at least 3 characters to search.', 'gps-courses'),
                'no_results' => __('No attendees found.', 'gps-courses'),
                'attendees_found' => __('attendees found', 'gps-courses'),
                'status' => __('Status', 'gps-courses'),
                'action' => __('Action', 'gps-courses'),
                'checked_in' => __('Checked In', 'gps-courses'),
                'not_checked_in' => __('Not Checked In', 'gps-courses'),
                'check_in' => __('Check In', 'gps-courses'),
                'method' => __('Method', 'gps-courses'),
                'noCheckins' => __('No check-ins yet.', 'gps-courses'),
                // Redesigned scanner
                'select_course' => __('Pick a course first.', 'gps-courses'),
                'checked_in_name' => __('Checked in: %s', 'gps-courses'),
                'welcome' => __('Welcome, %s', 'gps-courses'),
                'checked_in_at' => __('checked in at %s', 'gps-courses'),
                'already' => __('Already checked in', 'gps-courses'),
                'at_time' => __('at %s', 'gps-courses'),
                'by_staff' => __('by %s', 'gps-courses'),
                'not_checked' => __('Not checked in', 'gps-courses'),
                'checked_at' => __('Checked in %s', 'gps-courses'),
                'n_found' => __('%d found', 'gps-courses'),
                'one_found' => __('1 found', 'gps-courses'),
                'undo' => __('Undo', 'gps-courses'),
                'undoing' => __('Undoing…', 'gps-courses'),
                'undone' => __('Check-in undone', 'gps-courses'),
                'undone_sub' => __('%s is not checked in any more.', 'gps-courses'),
                'how_qr' => __('QR scan', 'gps-courses'),
                'how_code' => __('Ticket code', 'gps-courses'),
                'how_search' => __('Found by name', 'gps-courses'),
                'how_admin' => __('Marked by admin', 'gps-courses'),
                'how_manual' => __('Manual', 'gps-courses'),
                'problem' => __('Not checked in', 'gps-courses'),
                'unknown' => __('Unknown attendee', 'gps-courses'),
            ],
        ]);
    }

    /**
     * Run $fn while holding a MySQL named lock, so two scans of the same
     * ticket at the same moment cannot both pass the "already checked in"
     * check. The lock is released in finally; if it can't be had within 5
     * seconds nothing is written.
     *
     * @return array the callback's result, or a "busy" error
     */
    public static function with_lock($name, callable $fn) {
        global $wpdb;
        $name = $wpdb->prefix . $name;
        if (strlen($name) > 64) {
            $name = 'gps_ci_' . md5($name);
        }
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $name));
        if ('1' !== (string) $got) {
            return [
                'success' => false,
                'error' => 'busy',
                'message' => __('Another check-in for this ticket is in progress. Try again.', 'gps-courses'),
            ];
        }
        try {
            return $fn();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    /** [start, end] (Y-m-d) of a course run. */
    protected static function course_dates($event_id) {
        if (class_exists(__NAMESPACE__ . '\\Course_Stage')) {
            return Course_Stage::dates($event_id);
        }
        $start = substr((string) get_post_meta($event_id, '_gps_start_date', true), 0, 10);
        $end   = substr((string) get_post_meta($event_id, '_gps_end_date', true), 0, 10) ?: $start;
        return [$start, $end];
    }

    /** "Sep 17–18, 2027", "Sep 30 – Oct 2, 2027" or "" */
    protected static function date_range_label($start, $end) {
        $s = $start ? strtotime($start) : false;
        if (!$s) {
            return '';
        }
        $e = $end ? strtotime($end) : false;
        if (!$e || $end <= $start) {
            return date_i18n('M j, Y', $s);
        }
        if (date('Y-m', $s) === date('Y-m', $e)) {
            return date_i18n('M j', $s) . '–' . date_i18n('j, Y', $e);
        }
        if (date('Y', $s) === date('Y', $e)) {
            return date_i18n('M j', $s) . ' – ' . date_i18n('M j, Y', $e);
        }
        return date_i18n('M j, Y', $s) . ' – ' . date_i18n('M j, Y', $e);
    }

    /**
     * Courses for the pickers: id, label, start, end, today.
     *
     * @return array<int,array{id:int,label:string,start:string,end:string,today:bool}>
     */
    protected static function course_options(array $events) {
        $today = current_time('Y-m-d');
        $out = [];
        foreach ($events as $event) {
            list($start, $end) = self::course_dates($event->ID);
            $is_today = '' !== $start && $start <= $today && $today <= ($end ?: $start);
            $range = self::date_range_label($start, $end);
            $label = Editions::label($event) . ('' !== $range ? ' · ' . $range : '');
            if ($is_today) {
                /* translators: appended to the course name in the picker */
                $label .= ' ' . __('(today)', 'gps-courses');
            }
            $out[(int) $event->ID] = [
                'id'    => (int) $event->ID,
                'label' => $label,
                'start' => $start,
                'end'   => $end,
                'today' => $is_today,
            ];
        }
        return $out;
    }

    /** Display name of a user ID ('' when unknown). */
    protected static function user_name($user_id) {
        $user_id = (int) $user_id;
        if (!$user_id) {
            return '';
        }
        $u = get_userdata($user_id);
        return $u ? (string) $u->display_name : '';
    }

    /** Ticket type title of a ticket row ('' when unknown). */
    protected static function ticket_type_title($ticket) {
        $id = isset($ticket->ticket_type_id) ? (int) $ticket->ticket_type_id : 0;
        if (!$id) {
            return '';
        }
        return html_entity_decode(wp_strip_all_tags((string) get_the_title($id)), ENT_QUOTES, 'UTF-8');
    }

    /** Readable label of a check-in method (+ notes left by the search / bulk paths). */
    protected static function method_label($method, $notes = '') {
        $method = (string) $method;
        if ('qr_code' === $method || 'qr_scan' === $method) {
            return __('QR scan', 'gps-courses');
        }
        if ('Checked in from search' === $notes || 'search' === $method) {
            return __('Found by name', 'gps-courses');
        }
        if (0 === strpos((string) $notes, 'Bulk marked')) {
            return __('Marked by admin', 'gps-courses');
        }
        if ('Checked in by ticket code' === $notes) {
            return __('Ticket code', 'gps-courses');
        }
        if ('manual' === $method) {
            // Before the notes were stored, a typed code and a search check-in looked the same
            return __('Manual', 'gps-courses');
        }
        return '' !== $method ? ucwords(str_replace('_', ' ', $method)) : '—';
    }

    /**
     * Render scanner page
     */
    public static function render_scanner_page() {
        // Get all upcoming events (editions instead of a course that has them)
        $events = Editions::picker_posts(get_posts([
            'post_type' => 'gps_event',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'meta_key' => '_gps_start_date',
            'orderby' => 'meta_value',
            'order' => 'DESC',
            Editions::QUERY_VAR => true,
        ]));

        $options  = self::course_options($events);
        $selected = isset($_GET['event_id']) ? absint($_GET['event_id']) : 0;
        if (!isset($options[$selected])) {
            $selected = 0;
            // A course running today is the one being checked in
            foreach ($options as $opt) {
                if ($opt['today']) {
                    $selected = $opt['id'];
                    break;
                }
            }
        }
        $selected_title = $selected ? Editions::label($selected) : '';
        $report_url = admin_url('admin.php?page=gps-attendance-report');
        $see_who = $selected ? add_query_arg(['event_id' => $selected, 'show' => 'noshow'], $report_url) : $report_url;
        ?>
        <div class="wrap gps-ci-wrap">
            <div id="gps-settings" class="gps-ci gps-attendance-scanner" data-event="<?php echo (int) $selected; ?>">
                <header class="gps-ci-header">
                    <div class="gps-ci-header__text">
                        <p class="gps-set-eyebrow gps-ci-eyebrow"><?php esc_html_e('Check-in', 'gps-courses'); ?></p>
                        <h1 class="gps-set-h1"><?php esc_html_e('Check-in', 'gps-courses'); ?></h1>
                        <p class="gps-ci-coursename" data-ci="coursename"><?php echo esc_html($selected_title); ?></p>
                        <p class="gps-ci-lead"><?php esc_html_e('Scan the QR on each ticket, type the code, or find the person by name.', 'gps-courses'); ?></p>
                    </div>
                    <div class="gps-ci-counter" data-ci-needs-course<?php echo $selected ? '' : ' hidden'; ?>>
                        <span class="gps-ci-counter__n"><span data-ci="checked">0</span><span class="gps-ci-counter__of"> / <span data-ci="total">0</span></span></span>
                        <span class="gps-ci-counter__label"><?php esc_html_e('checked in', 'gps-courses'); ?></span>
                    </div>
                    <div class="gps-set-field gps-ci-picker">
                        <label for="gps-select-event"><?php esc_html_e('Course', 'gps-courses'); ?></label>
                        <select id="gps-select-event" class="gps-select-event">
                            <option value=""><?php esc_html_e('— Select Course —', 'gps-courses'); ?></option>
                            <?php foreach ($options as $opt) : ?>
                                <option value="<?php echo (int) $opt['id']; ?>" data-title="<?php echo esc_attr(Editions::label($opt['id'])); ?>"<?php selected($selected, $opt['id']); ?>><?php echo esc_html($opt['label']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </header>
                <hr class="wp-header-end">

                <section class="gps-set-card gps-ci-empty" data-ci-empty<?php echo $selected ? ' hidden' : ''; ?>>
                    <strong><?php esc_html_e('Pick a course to start', 'gps-courses'); ?></strong>
                    <span><?php esc_html_e('Choose the course you are checking people in for. A course running today is picked for you.', 'gps-courses'); ?></span>
                </section>

                <section class="gps-ci-kpis" aria-label="<?php esc_attr_e('Progress', 'gps-courses'); ?>" data-ci-needs-course<?php echo $selected ? '' : ' hidden'; ?>>
                    <div class="gps-ci-kpi">
                        <span class="gps-ci-kpi__label"><?php esc_html_e('Checked in', 'gps-courses'); ?></span>
                        <span class="gps-ci-kpi__value is-good"><span id="checked-in" data-ci="checked">0</span> <span class="gps-ci-kpi__of"><?php
                            /* translators: "of 24" after the checked-in count */
                            printf(esc_html__('of %s', 'gps-courses'), '<span id="total-tickets" data-ci="total">0</span>');
                        ?></span></span>
                        <span class="gps-ci-bar" aria-hidden="true"><span class="gps-ci-bar__fill" data-ci="bar"></span></span>
                    </div>
                    <div class="gps-ci-kpi">
                        <span class="gps-ci-kpi__label"><?php esc_html_e('Still to arrive', 'gps-courses'); ?></span>
                        <span class="gps-ci-kpi__value" id="remaining" data-ci="remaining">0</span>
                        <a class="gps-ci-kpi__link" href="<?php echo esc_url($see_who); ?>" data-ci="seewho"><?php esc_html_e('See who', 'gps-courses'); ?><span class="screen-reader-text"> <?php esc_html_e('(attendance report, not checked in)', 'gps-courses'); ?></span></a>
                    </div>
                    <div class="gps-ci-kpi">
                        <span class="gps-ci-kpi__label"><?php esc_html_e('Last check-in', 'gps-courses'); ?></span>
                        <span class="gps-ci-kpi__value" data-ci="last">—</span>
                        <span class="gps-ci-kpi__sub"><?php esc_html_e('updates live while you scan', 'gps-courses'); ?></span>
                    </div>
                </section>

                <div class="gps-ci-layout gps-scanner-body" data-ci-needs-course<?php echo $selected ? '' : ' hidden'; ?>>
                    <section class="gps-set-card gps-ci-main" aria-labelledby="gps-ci-h">
                        <h2 id="gps-ci-h" class="screen-reader-text"><?php esc_html_e('Check someone in', 'gps-courses'); ?></h2>

                        <div class="gps-ci-tabs" role="tablist" aria-label="<?php esc_attr_e('Method', 'gps-courses'); ?>">
                            <button type="button" role="tab" id="gps-ci-tab-qr" class="gps-scan-mode-btn is-active" data-mode="qr" aria-selected="true" aria-controls="gps-ci-panel-qr"><?php esc_html_e('Scan QR', 'gps-courses'); ?></button>
                            <button type="button" role="tab" id="gps-ci-tab-manual" class="gps-scan-mode-btn" data-mode="manual" aria-selected="false" aria-controls="gps-ci-panel-manual" tabindex="-1"><span class="gps-ci-long"><?php esc_html_e('Ticket code', 'gps-courses'); ?></span><span class="gps-ci-short" aria-hidden="true"><?php esc_html_e('Code', 'gps-courses'); ?></span></button>
                            <button type="button" role="tab" id="gps-ci-tab-search" class="gps-scan-mode-btn" data-mode="search" aria-selected="false" aria-controls="gps-ci-panel-search" tabindex="-1"><span class="gps-ci-long"><?php esc_html_e('Find by name', 'gps-courses'); ?></span><span class="gps-ci-short" aria-hidden="true"><?php esc_html_e('Name', 'gps-courses'); ?></span></button>
                        </div>

                        <!-- QR Scanner Mode -->
                        <div class="gps-ci-panel scanner-mode scanner-mode-qr" role="tabpanel" id="gps-ci-panel-qr" aria-labelledby="gps-ci-tab-qr">
                            <div class="gps-ci-camera" data-ci="camera" data-state="off">
                                <div id="gps-qr-reader" class="gps-ci-camera__video"></div>
                                <span class="gps-ci-camera__frame" aria-hidden="true"></span>
                                <span class="gps-ci-camera__off"><?php esc_html_e('Camera is off', 'gps-courses'); ?></span>
                                <span class="gps-ci-camera__hint"><?php esc_html_e('Hold the ticket\'s QR inside the frame', 'gps-courses'); ?></span>
                            </div>
                            <div class="gps-ci-controls">
                                <button type="button" id="gps-start-scanner" class="gps-set-btn gps-set-btn--primary gps-ci-btn"><?php esc_html_e('Start camera', 'gps-courses'); ?></button>
                                <button type="button" id="gps-stop-scanner" class="gps-set-btn gps-set-btn--secondary gps-ci-btn" hidden><?php esc_html_e('Stop camera', 'gps-courses'); ?></button>
                                <button type="button" id="gps-switch-camera" class="gps-set-btn gps-set-btn--secondary gps-ci-btn" hidden><?php esc_html_e('Switch camera', 'gps-courses'); ?></button>
                                <label class="gps-ci-sound"><input type="checkbox" id="gps-ci-sound" checked> <?php esc_html_e('Sound on scan', 'gps-courses'); ?></label>
                            </div>
                            <p class="gps-ci-camstatus" id="gps-ci-camstatus" role="status" aria-live="polite"></p>
                        </div>

                        <!-- Manual Entry Mode -->
                        <div class="gps-ci-panel scanner-mode scanner-mode-manual" role="tabpanel" id="gps-ci-panel-manual" aria-labelledby="gps-ci-tab-manual" hidden>
                            <form class="gps-ci-form" id="gps-ci-code-form" novalidate>
                                <div class="gps-set-field">
                                    <label for="manual-ticket-code"><?php esc_html_e('Ticket code', 'gps-courses'); ?></label>
                                    <div class="gps-ci-row">
                                        <input type="text" id="manual-ticket-code" class="gps-ci-input gps-ci-mono" placeholder="<?php esc_attr_e('GPST-XXXX-XXXX-XXXX', 'gps-courses'); ?>" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="gps-ci-code-help">
                                        <button type="submit" id="btn-manual-checkin" class="gps-set-btn gps-set-btn--primary gps-ci-btn"><?php esc_html_e('Check in', 'gps-courses'); ?></button>
                                    </div>
                                    <p class="gps-set-help" id="gps-ci-code-help"><?php esc_html_e('The code printed under the QR on the ticket.', 'gps-courses'); ?></p>
                                </div>
                            </form>
                        </div>

                        <!-- Search Mode -->
                        <div class="gps-ci-panel scanner-mode scanner-mode-search" role="tabpanel" id="gps-ci-panel-search" aria-labelledby="gps-ci-tab-search" hidden>
                            <form class="gps-ci-form" id="gps-ci-search-form" role="search" novalidate>
                                <div class="gps-set-field">
                                    <label for="search-attendee"><?php esc_html_e('Name, email or ticket code', 'gps-courses'); ?></label>
                                    <div class="gps-ci-row">
                                        <input type="search" id="search-attendee" class="gps-ci-input" placeholder="<?php esc_attr_e('Type at least 3 characters', 'gps-courses'); ?>" autocomplete="off">
                                        <button type="submit" id="btn-search" class="gps-set-btn gps-set-btn--secondary gps-ci-btn"><?php esc_html_e('Search', 'gps-courses'); ?></button>
                                    </div>
                                </div>
                            </form>
                            <div id="search-results" class="gps-ci-results" aria-live="polite"></div>
                        </div>

                        <!-- Scan Result -->
                        <div id="gps-scan-result" class="gps-ci-result-slot" aria-live="polite" aria-atomic="true"></div>
                    </section>

                    <!-- Recent Check-ins -->
                    <aside class="gps-set-card gps-ci-recent recent-checkins" aria-labelledby="gps-ci-recent-h">
                        <h2 id="gps-ci-recent-h" class="gps-ci-h2"><?php esc_html_e('Latest check-ins', 'gps-courses'); ?></h2>
                        <ol id="gps-recent-checkins" class="gps-ci-list"></ol>
                    </aside>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Rows of the attendance report: one per valid ticket of the course,
     * with its first check-in and its certificate. Read only.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function report_rows($event_id) {
        global $wpdb;
        $p = $wpdb->prefix;

        $tickets = $wpdb->get_results($wpdb->prepare(
            "SELECT t.id, t.ticket_code, t.ticket_type_id, t.user_id, t.status,
                    t.attendee_name, t.attendee_email, t.designated_attendee_name, t.designated_attendee_email,
                    a.checked_in_at, a.check_in_method, a.checked_in_by, a.notes,
                    c.id AS cert_id, c.certificate_sent_at
             FROM {$p}gps_tickets t
             LEFT JOIN (SELECT ticket_id, MIN(id) AS first_id FROM {$p}gps_attendance GROUP BY ticket_id) fa ON fa.ticket_id = t.id
             LEFT JOIN {$p}gps_attendance a ON a.id = fa.first_id
             LEFT JOIN {$p}gps_certificates c ON c.ticket_id = t.id
             WHERE t.event_id = %d AND t.status IN ('valid', 'used')
             ORDER BY COALESCE(NULLIF(t.designated_attendee_name, ''), t.attendee_name) ASC, t.id ASC",
            $event_id
        ));

        $types = [];
        $staff = [];
        $rows = [];
        foreach ((array) $tickets as $t) {
            $tid = (int) $t->ticket_type_id;
            if (!isset($types[$tid])) {
                $types[$tid] = self::ticket_type_title($t);
            }
            $by = (int) $t->checked_in_by;
            if ($by && !isset($staff[$by])) {
                $staff[$by] = self::user_name($by);
            }
            $name  = !empty($t->designated_attendee_name) ? $t->designated_attendee_name : $t->attendee_name;
            $email = !empty($t->designated_attendee_email) ? $t->designated_attendee_email : $t->attendee_email;
            $came  = !empty($t->checked_in_at);
            $rows[] = [
                'ticket_id'     => (int) $t->id,
                'ticket_code'   => (string) $t->ticket_code,
                'ticket_type'   => $types[$tid],
                'name'          => (string) $name,
                'email'         => (string) $email,
                'came'          => $came,
                'checked_in_at' => $came ? (string) $t->checked_in_at : '',
                'how'           => $came ? self::method_label($t->check_in_method, (string) $t->notes) : '',
                'by'            => $came && $by ? ($staff[$by] ?: '#' . $by) : '',
                'cert'          => !empty($t->cert_id),
                'cert_sent_at'  => !empty($t->certificate_sent_at) ? (string) $t->certificate_sent_at : '',
            ];
        }
        return $rows;
    }

    /**
     * Render report page
     */
    public static function render_report_page() {
        // Get all events (editions instead of a course that has them)
        $events = Editions::picker_posts(get_posts([
            'post_type' => 'gps_event',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'orderby' => 'meta_value',
            'meta_key' => '_gps_start_date',
            'order' => 'DESC',
            Editions::QUERY_VAR => true,
        ]));

        $options  = self::course_options($events);
        $event_id = isset($_GET['event_id']) ? absint($_GET['event_id']) : 0;
        if (!isset($options[$event_id])) {
            $event_id = 0;
        }
        $show = isset($_GET['show']) ? sanitize_key(wp_unslash($_GET['show'])) : 'all';
        if (!in_array($show, ['all', 'came', 'noshow'], true)) {
            $show = 'all';
        }

        $rows = $event_id ? self::report_rows($event_id) : [];
        $total = count($rows);
        $came = 0;
        $sent = 0;
        foreach ($rows as $r) {
            if ($r['came']) {
                $came++;
                if ('' !== $r['cert_sent_at']) {
                    $sent++;
                }
            }
        }
        $noshow = $total - $came;
        $started = $event_id && '' !== $options[$event_id]['start'] && $options[$event_id]['start'] <= current_time('Y-m-d');
        $pct = $total ? (int) round($came / $total * 100) : 0;
        $dt_format = get_option('date_format') . ', ' . get_option('time_format');
        $base = admin_url('admin.php?page=gps-attendance-report');
        $filters = [
            'all'    => [__('Everyone', 'gps-courses'), $total],
            'came'   => [__('Came', 'gps-courses'), $came],
            'noshow' => [$started ? __('No-shows', 'gps-courses') : __('Not checked in', 'gps-courses'), $noshow],
        ];
        $visible = array_values(array_filter($rows, function ($r) use ($show) {
            return 'all' === $show || ('came' === $show ? $r['came'] : !$r['came']);
        }));
        $export_ready = $event_id && class_exists(__NAMESPACE__ . '\\Report_Exports');
        ?>
        <div class="wrap gps-ci-wrap">
            <div id="gps-settings" class="gps-ci gps-ci--report gps-attendance-report">
                <header class="gps-ci-header">
                    <div class="gps-ci-header__text">
                        <h1 class="gps-set-h1"><?php esc_html_e('Attendance report', 'gps-courses'); ?></h1>
                        <p class="gps-ci-lead"><?php esc_html_e('Who came, who didn\'t, and how they were checked in.', 'gps-courses'); ?></p>
                    </div>
                    <div class="gps-ci-header__tools">
                        <form class="gps-ci-pickform" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                            <input type="hidden" name="page" value="gps-attendance-report">
                            <div class="gps-set-field gps-ci-picker">
                                <label for="report-event-select"><?php esc_html_e('Course', 'gps-courses'); ?></label>
                                <select id="report-event-select" name="event_id" data-ci-autosubmit>
                                    <option value=""><?php esc_html_e('— Select Course —', 'gps-courses'); ?></option>
                                    <?php foreach ($options as $opt) : ?>
                                        <option value="<?php echo (int) $opt['id']; ?>"<?php selected($event_id, $opt['id']); ?>><?php echo esc_html($opt['label']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-ci-btn gps-ci-nojs"><?php esc_html_e('Show', 'gps-courses'); ?></button>
                        </form>
                        <?php if ($export_ready) : ?>
                            <form class="gps-ci-export" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="<?php echo esc_attr(Report_Exports::ACTION); ?>">
                                <?php wp_nonce_field(Report_Exports::NONCE); ?>
                                <input type="hidden" name="dataset" value="attendees">
                                <input type="hidden" name="scope" value="<?php echo esc_attr('c:' . $event_id); ?>">
                                <input type="hidden" name="format" value="csv">
                                <button type="submit" id="export-csv" class="gps-set-btn gps-set-btn--secondary gps-ci-btn"><?php esc_html_e('Export CSV', 'gps-courses'); ?></button>
                            </form>
                        <?php else : ?>
                            <button type="button" id="export-csv" class="gps-set-btn gps-set-btn--secondary gps-ci-btn" disabled><?php esc_html_e('Export CSV', 'gps-courses'); ?></button>
                        <?php endif; ?>
                    </div>
                </header>
                <hr class="wp-header-end">

                <?php if (!$event_id) : ?>
                    <section class="gps-set-card gps-ci-empty" id="attendance-report-content">
                        <strong><?php esc_html_e('Pick a course', 'gps-courses'); ?></strong>
                        <span><?php esc_html_e('Select a course to view the attendance report.', 'gps-courses'); ?></span>
                    </section>
                <?php else : ?>
                    <section class="gps-ci-kpis gps-ci-kpis--4" aria-label="<?php esc_attr_e('Summary', 'gps-courses'); ?>">
                        <div class="gps-ci-kpi">
                            <span class="gps-ci-kpi__label"><?php esc_html_e('Tickets', 'gps-courses'); ?></span>
                            <span class="gps-ci-kpi__value"><?php echo esc_html(number_format_i18n($total)); ?></span>
                            <span class="gps-ci-kpi__sub"><?php esc_html_e('valid for this course', 'gps-courses'); ?></span>
                        </div>
                        <div class="gps-ci-kpi">
                            <span class="gps-ci-kpi__label"><?php esc_html_e('Came', 'gps-courses'); ?></span>
                            <span class="gps-ci-kpi__value is-good"><?php echo esc_html(number_format_i18n($came)); ?></span>
                            <span class="gps-ci-kpi__sub"><?php
                                /* translators: %s: percentage */
                                printf(esc_html__('%s%% attendance', 'gps-courses'), esc_html(number_format_i18n($pct)));
                            ?></span>
                        </div>
                        <div class="gps-ci-kpi">
                            <span class="gps-ci-kpi__label"><?php echo esc_html($filters['noshow'][0]); ?></span>
                            <span class="gps-ci-kpi__value is-bad"><?php echo esc_html(number_format_i18n($noshow)); ?></span>
                            <span class="gps-ci-kpi__sub"><?php esc_html_e('no check-in', 'gps-courses'); ?></span>
                        </div>
                        <div class="gps-ci-kpi">
                            <span class="gps-ci-kpi__label"><?php esc_html_e('Certificates sent', 'gps-courses'); ?></span>
                            <span class="gps-ci-kpi__value"><?php echo esc_html(number_format_i18n($sent)); ?></span>
                            <span class="gps-ci-kpi__sub"><?php
                                /* translators: %s: number of people who came */
                                printf(esc_html__('of the %s who came', 'gps-courses'), esc_html(number_format_i18n($came)));
                            ?></span>
                        </div>
                    </section>

                    <section class="gps-set-card gps-ci-card" id="attendance-report-content" aria-labelledby="gps-ci-ar-h">
                        <div class="gps-ci-cardhead">
                            <h2 id="gps-ci-ar-h" class="gps-ci-h2"><?php esc_html_e('Attendees', 'gps-courses'); ?></h2>
                            <nav class="gps-ci-filter" aria-label="<?php esc_attr_e('Show', 'gps-courses'); ?>">
                                <?php foreach ($filters as $key => $f) : ?>
                                    <a href="<?php echo esc_url(add_query_arg(['event_id' => $event_id, 'show' => $key], $base)); ?>" class="<?php echo $show === $key ? 'is-active' : ''; ?>"<?php echo $show === $key ? ' aria-current="page"' : ''; ?>><?php echo esc_html($f[0]); ?> <span class="gps-ci-filter__n"><?php echo esc_html(number_format_i18n($f[1])); ?></span></a>
                                <?php endforeach; ?>
                            </nav>
                        </div>
                        <div class="gps-ci-scroll" tabindex="0" role="region" aria-labelledby="gps-ci-ar-h">
                            <table class="gps-ci-table">
                                <thead>
                                    <tr>
                                        <th scope="col"><?php esc_html_e('Attendee', 'gps-courses'); ?></th>
                                        <th scope="col"><?php esc_html_e('Ticket', 'gps-courses'); ?></th>
                                        <th scope="col"><?php esc_html_e('Checked in', 'gps-courses'); ?></th>
                                        <th scope="col"><?php esc_html_e('How', 'gps-courses'); ?></th>
                                        <th scope="col"><?php esc_html_e('By', 'gps-courses'); ?></th>
                                        <th scope="col"><?php esc_html_e('Certificate', 'gps-courses'); ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!$visible) : ?>
                                        <tr><td colspan="6" class="gps-ci-tempty"><?php
                                            echo $total ? esc_html__('Nobody in this view.', 'gps-courses') : esc_html__('No tickets for this course yet.', 'gps-courses');
                                        ?></td></tr>
                                    <?php endif; ?>
                                    <?php foreach ($visible as $r) : ?>
                                        <tr data-state="<?php echo $r['came'] ? 'came' : 'noshow'; ?>">
                                            <td>
                                                <span class="gps-ci-name"><?php echo esc_html($r['name'] ?: '—'); ?></span>
                                                <span class="gps-ci-sub"><?php echo esc_html($r['email']); ?></span>
                                            </td>
                                            <td>
                                                <span class="gps-ci-strong"><?php echo esc_html($r['ticket_type'] ?: __('Ticket', 'gps-courses')); ?></span>
                                                <span class="gps-ci-sub gps-ci-mono"><?php echo esc_html($r['ticket_code']); ?></span>
                                            </td>
                                            <td>
                                                <?php if ($r['came']) : ?>
                                                    <span class="gps-ci-pill is-ok"><?php echo esc_html(date_i18n($dt_format, strtotime($r['checked_in_at']))); ?></span>
                                                <?php else : ?>
                                                    <span class="gps-ci-pill <?php echo $started ? 'is-bad' : ''; ?>"><?php echo $started ? esc_html__('No-show', 'gps-courses') : esc_html__('Not yet', 'gps-courses'); ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo esc_html($r['how'] ?: '—'); ?></td>
                                            <td><?php echo esc_html($r['by'] ?: '—'); ?></td>
                                            <td><?php
                                                if ('' !== $r['cert_sent_at']) {
                                                    /* translators: %s: date */
                                                    printf(esc_html__('Sent %s', 'gps-courses'), esc_html(date_i18n(get_option('date_format'), strtotime($r['cert_sent_at']))));
                                                } elseif ($r['cert']) {
                                                    esc_html_e('Generated, not sent', 'gps-courses');
                                                } else {
                                                    echo '—';
                                                }
                                            ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /**
     * AJAX: Scan ticket
     */
    public static function ajax_scan_ticket() {
        check_ajax_referer('gps_attendance_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $qr_data = isset($_POST['qr_data']) ? $_POST['qr_data'] : '';
        $event_id = isset($_POST['event_id']) ? (int) $_POST['event_id'] : 0;

        if (empty($qr_data) || empty($event_id)) {
            wp_send_json_error(['message' => __('Invalid data', 'gps-courses')]);
        }

        // Decode QR data
        $qr_data = json_decode(stripslashes($qr_data), true);

        // Verify QR code
        $verification = QRCodeGenerator::verify_qr_data($qr_data);

        // A real ticket of another course says so, even when it was already used there
        if (is_array($verification) && !empty($verification['ticket']) && (int) $verification['ticket']->event_id !== $event_id) {
            wp_send_json_error(['message' => __('Ticket is not for this course', 'gps-courses')]);
        }

        if (!is_array($verification) || empty($verification['valid'])) {
            $error = [
                'message' => (is_array($verification) && !empty($verification['message'])) ? $verification['message'] : __('Invalid ticket', 'gps-courses'),
                'error' => (is_array($verification) && !empty($verification['error'])) ? $verification['error'] : 'invalid',
            ];
            // Already checked in: say when and by whom
            if ('already_checked_in' === $error['error'] && !empty($verification['attendance']) && !empty($verification['ticket'])) {
                $error = array_merge($error, self::duplicate_details($verification['attendance'], $verification['ticket']));
            }
            wp_send_json_error($error);
        }

        $ticket = $verification['ticket'];

        // Check if ticket is for this event
        if ((int) $ticket->event_id !== $event_id) {
            wp_send_json_error(['message' => __('Ticket is not for this course', 'gps-courses')]);
        }

        // Perform check-in
        $result = self::check_in_ticket($ticket->id, get_current_user_id(), 'qr_code');

        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }

    /**
     * AJAX: Manual check-in
     */
    public static function ajax_manual_checkin() {
        check_ajax_referer('gps_attendance_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $ticket_code = isset($_POST['ticket_code']) ? sanitize_text_field($_POST['ticket_code']) : '';
        $ticket_id = isset($_POST['ticket_id']) ? (int) $_POST['ticket_id'] : 0;
        $event_id = isset($_POST['event_id']) ? (int) $_POST['event_id'] : 0;
        $notes = isset($_POST['notes']) ? sanitize_text_field($_POST['notes']) : '';

        global $wpdb;
        $ticket = null;

        // Find ticket by ID (from search check-in) or by code + event (from manual entry)
        if ($ticket_id) {
            $ticket = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}gps_tickets WHERE id = %d",
                $ticket_id
            ));
        } elseif (!empty($ticket_code) && $event_id) {
            $ticket = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}gps_tickets WHERE ticket_code = %s AND event_id = %d",
                $ticket_code,
                $event_id
            ));
        } else {
            wp_send_json_error(['message' => __('Please provide a ticket code or select an attendee.', 'gps-courses')]);
        }

        if (!$ticket) {
            wp_send_json_error(['message' => __('Ticket not found', 'gps-courses')]);
        }

        // Perform check-in (the notes tell a search check-in from a typed code in the report)
        if ('' === $notes && !$ticket_id) {
            $notes = 'Checked in by ticket code';
        }
        $result = self::check_in_ticket($ticket->id, get_current_user_id(), 'manual', $notes);

        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }

    /**
     * AJAX: Undo a check-in just made (attendance id, same staff member,
     * within UNDO_WINDOW seconds, no certificate issued for the ticket yet).
     */
    public static function ajax_undo_checkin() {
        check_ajax_referer('gps_attendance_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $attendance_id = isset($_POST['attendance_id']) ? absint($_POST['attendance_id']) : 0;
        if (!$attendance_id) {
            wp_send_json_error(['message' => __('Invalid check-in', 'gps-courses')]);
        }

        $result = self::undo_check_in($attendance_id, get_current_user_id());
        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }

    /**
     * Reverse check_in_ticket(): delete the attendance row and, when no other
     * check-in of the same buyer remains for the course, clear the enrollment
     * "attended" flag it set. check_in_ticket() changes nothing else (ticket
     * status stays 'valid'; CE credits are granted when the certificate is
     * generated), so an undo is refused once a certificate exists.
     */
    public static function undo_check_in($attendance_id, $user_id) {
        global $wpdb;
        $ticket_id = (int) $wpdb->get_var($wpdb->prepare("SELECT ticket_id FROM {$wpdb->prefix}gps_attendance WHERE id = %d", $attendance_id));
        if (!$ticket_id) {
            return ['success' => false, 'message' => __('This check-in was already removed.', 'gps-courses')];
        }
        // Same lock as check_in_ticket(): an undo and a scan of that ticket never interleave
        return self::with_lock('gps_ci_ticket_' . $ticket_id, function () use ($attendance_id, $user_id) {
            return self::undo_check_in_locked($attendance_id, $user_id);
        });
    }

    /** undo_check_in() body; runs under the ticket's lock. */
    protected static function undo_check_in_locked($attendance_id, $user_id) {
        global $wpdb;
        $p = $wpdb->prefix;

        $att = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}gps_attendance WHERE id = %d", $attendance_id));
        if (!$att) {
            return ['success' => false, 'message' => __('This check-in was already removed.', 'gps-courses')];
        }
        if ((int) $att->checked_in_by !== (int) $user_id) {
            return ['success' => false, 'message' => __('Only the person who made this check-in can undo it.', 'gps-courses')];
        }
        $age = current_time('timestamp') - strtotime((string) $att->checked_in_at);
        if ($age > self::UNDO_WINDOW || $age < -self::UNDO_WINDOW) {
            return ['success' => false, 'message' => __('A check-in can only be undone within 10 minutes.', 'gps-courses')];
        }
        $cert = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}gps_certificates WHERE ticket_id = %d", $att->ticket_id));
        if ($cert) {
            return ['success' => false, 'message' => __('A certificate was already issued for this ticket, so the check-in stays.', 'gps-courses')];
        }

        $ticket = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}gps_tickets WHERE id = %d", $att->ticket_id));

        $deleted = $wpdb->delete($p . 'gps_attendance', ['id' => (int) $att->id], ['%d']);
        if (!$deleted) {
            return ['success' => false, 'message' => __('Database error', 'gps-courses')];
        }

        $enrollment_reset = false;
        // check_in_ticket() flagged the enrollment of the ticket's buyer for this course.
        // Guest tickets (user_id 0) are left alone: that update would match every guest enrollment.
        if ($ticket && (int) $ticket->user_id > 0) {
            $latest = $wpdb->get_var($wpdb->prepare(
                "SELECT MAX(a.checked_in_at) FROM {$p}gps_attendance a
                 INNER JOIN {$p}gps_tickets t ON a.ticket_id = t.id
                 WHERE t.event_id = %d AND t.user_id = %d",
                $ticket->event_id,
                $ticket->user_id
            ));
            $enrollment_reset = false !== $wpdb->update(
                $p . 'gps_enrollments',
                // Another ticket of the buyer is still checked in: keep attended, its time becomes the latest remaining one
                $latest ? ['attended' => 1, 'checked_in_at' => $latest] : ['attended' => 0, 'checked_in_at' => null],
                ['user_id' => $ticket->user_id, 'session_id' => $ticket->event_id],
                ['%d', '%s'],
                ['%d', '%d']
            );
        }

        $name = $ticket ? Tickets_Admin::get_effective_attendee($ticket)->name : '';
        return [
            'success' => true,
            'message' => __('Check-in undone', 'gps-courses'),
            'attendance_id' => (int) $att->id,
            'ticket_id' => (int) $att->ticket_id,
            'attendee_name' => $name,
            'enrollment_reset' => $enrollment_reset,
        ];
    }

    /**
     * When / by whom a ticket was already checked in (for the "Already checked in" card).
     */
    protected static function duplicate_details($attendance, $ticket) {
        $effective = Tickets_Admin::get_effective_attendee($ticket);
        return [
            'checked_in_at' => (string) $attendance->checked_in_at,
            'checked_in_by_name' => self::user_name($attendance->checked_in_by),
            'attendee_name' => (string) $effective->name,
            'ticket_code' => (string) $ticket->ticket_code,
        ];
    }

    /**
     * AJAX: Search attendees
     */
    public static function ajax_search_attendees() {
        check_ajax_referer('gps_attendance_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        // Accept both 'query' and 'search' parameters
        $search = isset($_POST['query']) ? sanitize_text_field($_POST['query']) : '';
        if (empty($search)) {
            $search = isset($_POST['search']) ? sanitize_text_field($_POST['search']) : '';
        }

        $event_id = isset($_POST['event_id']) ? (int) $_POST['event_id'] : 0;

        if (empty($search)) {
            wp_send_json_error(['message' => __('Please enter a search query', 'gps-courses')]);
        }

        if (empty($event_id)) {
            wp_send_json_error(['message' => __('Please select a course', 'gps-courses')]);
        }

        global $wpdb;

        $like = '%' . $wpdb->esc_like($search) . '%';
        $tickets = $wpdb->get_results($wpdb->prepare(
            "SELECT t.*,
                    p.post_title as event_title,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}gps_attendance a WHERE a.ticket_id = t.id) as is_checked_in,
                    (SELECT checked_in_at FROM {$wpdb->prefix}gps_attendance a WHERE a.ticket_id = t.id ORDER BY checked_in_at DESC LIMIT 1) as checked_in_at
             FROM {$wpdb->prefix}gps_tickets t
             INNER JOIN {$wpdb->posts} p ON t.event_id = p.ID
             WHERE t.event_id = %d
             AND (t.attendee_name LIKE %s OR t.attendee_email LIKE %s
                  OR t.designated_attendee_name LIKE %s OR t.designated_attendee_email LIKE %s
                  OR t.ticket_code LIKE %s)
             ORDER BY COALESCE(t.designated_attendee_name, t.attendee_name) ASC
             LIMIT 20",
            $event_id,
            $like, $like, $like, $like, $like
        ));

        // Format results for frontend using effective attendee
        $results = [];
        foreach ($tickets as $ticket) {
            $effective = Tickets_Admin::get_effective_attendee($ticket);
            $results[] = [
                'ticket_id' => $ticket->id,
                'ticket_code' => $ticket->ticket_code,
                'attendee_name' => $effective->name,
                'attendee_email' => $effective->email,
                'event_title' => $ticket->event_title,
                'checked_in' => ($ticket->is_checked_in > 0),
                'checked_in_at' => $ticket->checked_in_at ? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($ticket->checked_in_at)) : null,
            ];
        }

        wp_send_json_success($results);
    }

    /**
     * AJAX: Get attendance stats
     */
    public static function ajax_get_attendance_stats() {
        check_ajax_referer('gps_attendance_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $event_id = isset($_POST['event_id']) ? (int) $_POST['event_id'] : 0;

        if (empty($event_id)) {
            wp_send_json_error(['message' => __('Invalid course', 'gps-courses')]);
        }

        $stats = self::get_event_stats($event_id);

        wp_send_json_success($stats);
    }

    /**
     * AJAX: Get event-specific stats (for scanner page)
     */
    public static function ajax_get_event_stats() {
        check_ajax_referer('gps_attendance_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $event_id = isset($_POST['event_id']) ? (int) $_POST['event_id'] : 0;

        if (empty($event_id)) {
            wp_send_json_error(['message' => __('Invalid course', 'gps-courses')]);
        }

        global $wpdb;

        // Get total tickets for this event
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_tickets WHERE event_id = %d AND status = 'valid'",
            $event_id
        ));

        // Get checked in count
        $checked_in = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT ticket_id)
            FROM {$wpdb->prefix}gps_attendance a
            INNER JOIN {$wpdb->prefix}gps_tickets t ON a.ticket_id = t.id
            WHERE t.event_id = %d",
            $event_id
        ));

        $remaining = $total - $checked_in;

        wp_send_json_success([
            'total' => $total,
            'checked_in' => $checked_in,
            'remaining' => max(0, $remaining)
        ]);
    }

    /**
     * Check in a ticket
     */
    public static function check_in_ticket($ticket_id, $checked_in_by, $method = 'qr_code', $notes = '') {
        return self::with_lock('gps_ci_ticket_' . (int) $ticket_id, function () use ($ticket_id, $checked_in_by, $method, $notes) {
            return self::check_in_ticket_locked($ticket_id, $checked_in_by, $method, $notes);
        });
    }

    /** check_in_ticket() body; runs under the ticket's lock. */
    protected static function check_in_ticket_locked($ticket_id, $checked_in_by, $method, $notes) {
        global $wpdb;

        // Get ticket
        $ticket = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_tickets WHERE id = %d",
            $ticket_id
        ));

        if (!$ticket) {
            return [
                'success' => false,
                'message' => __('Ticket not found', 'gps-courses'),
            ];
        }

        // Check if already checked in
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_attendance WHERE ticket_id = %d",
            $ticket_id
        ));

        if ($existing) {
            return array_merge(self::duplicate_details($existing, $ticket), [
                'success' => false,
                'message' => __('Already checked in', 'gps-courses'),
                'error' => 'duplicate',
                'checked_in_at' => $existing->checked_in_at,
            ]);
        }

        // Resolve effective attendee (designated or buyer)
        $effective = Tickets_Admin::get_effective_attendee($ticket);
        $effective_user_id = $effective->user_id;

        // Insert attendance record
        $inserted = $wpdb->insert(
            $wpdb->prefix . 'gps_attendance',
            [
                'ticket_id' => $ticket_id,
                'event_id' => $ticket->event_id,
                'user_id' => $effective_user_id,
                'checked_in_at' => current_time('mysql'),
                'checked_in_by' => $checked_in_by,
                'check_in_method' => $method,
                'notes' => $notes,
            ],
            [
                '%d', // ticket_id
                '%d', // event_id
                '%d', // user_id
                '%s', // checked_in_at
                '%d', // checked_in_by
                '%s', // check_in_method
                '%s', // notes
            ]
        );

        if (!$inserted) {
            return [
                'success' => false,
                'message' => __('Database error', 'gps-courses'),
            ];
        }
        $attendance_id = (int) $wpdb->insert_id;

        // Listeners (GoHighLevel sync) must never break a check-in
        try {
            do_action('gps_ticket_checked_in', (int) $ticket_id, (int) $effective_user_id, (int) $ticket->event_id);
        } catch (\Throwable $e) {
            error_log('GPS Courses: gps_ticket_checked_in listener failed for ticket ' . (int) $ticket_id . ': ' . $e->getMessage());
        }

        // Update enrollment status
        $wpdb->update(
            $wpdb->prefix . 'gps_enrollments',
            [
                'attended' => 1,
                'checked_in_at' => current_time('mysql'),
            ],
            [
                'user_id' => $ticket->user_id,
                'session_id' => $ticket->event_id,
            ],
            ['%d', '%s'],
            ['%d', '%d']
        );

        // NOTE: CE credits are intentionally NOT awarded at check-in.
        // They are granted when the certificate is generated
        // (see Certificates::generate_certificate). This keeps attendance and
        // credit issuance as two distinct steps.

        // Get attendee info
        $event = get_post($ticket->event_id);

        return [
            'success' => true,
            'message' => __('Check-in successful!', 'gps-courses'),
            'ticket' => $ticket,
            'event' => $event,
            'credits_awarded' => 0,
            'checked_in_at' => current_time('mysql'),
            // For the scanner's result card and its Undo button
            'attendance_id' => $attendance_id,
            'attendee_name' => (string) $effective->name,
            'ticket_type' => self::ticket_type_title($ticket),
        ];
    }

    /**
     * Get event stats
     */
    public static function get_event_stats($event_id) {
        global $wpdb;

        $total_tickets = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_tickets WHERE event_id = %d",
            $event_id
        ));

        $checked_in = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT a.ticket_id)
             FROM {$wpdb->prefix}gps_attendance a
             INNER JOIN {$wpdb->prefix}gps_tickets t ON a.ticket_id = t.id
             WHERE t.event_id = %d",
            $event_id
        ));

        return [
            'total_tickets' => (int) $total_tickets,
            'checked_in' => (int) $checked_in,
            'remaining' => (int) $total_tickets - (int) $checked_in,
            'percentage' => $total_tickets > 0 ? round(($checked_in / $total_tickets) * 100, 2) : 0,
        ];
    }

    /**
     * Get event attendance report
     */
    public static function get_attendance_report($event_id) {
        global $wpdb;

        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT t.*,
                    a.checked_in_at,
                    a.check_in_method,
                    u.display_name as user_name,
                    u.user_email
             FROM {$wpdb->prefix}gps_tickets t
             LEFT JOIN {$wpdb->prefix}gps_attendance a ON t.id = a.ticket_id
             LEFT JOIN {$wpdb->users} u ON t.user_id = u.ID
             WHERE t.event_id = %d
             ORDER BY t.attendee_name ASC",
            $event_id
        ));

        return $results;
    }

    /**
     * AJAX: Get recent check-ins
     */
    public static function ajax_get_recent_checkins() {
        check_ajax_referer('gps_attendance_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Unauthorized access.', 'gps-courses')]);
        }

        global $wpdb;

        // Filter by the selected event when provided; otherwise show all recent.
        $event_id = isset($_POST['event_id']) ? (int) $_POST['event_id'] : 0;

        $sql = "SELECT a.*,
                    t.ticket_code,
                    COALESCE(t.designated_attendee_name, t.attendee_name) as attendee_name,
                    p.post_title as event_title
             FROM {$wpdb->prefix}gps_attendance a
             INNER JOIN {$wpdb->prefix}gps_tickets t ON a.ticket_id = t.id
             INNER JOIN {$wpdb->posts} p ON a.event_id = p.ID";

        if ($event_id > 0) {
            $sql .= $wpdb->prepare(" WHERE a.event_id = %d", $event_id);
        }

        $sql .= " ORDER BY a.checked_in_at DESC LIMIT 10";

        $recent = $wpdb->get_results($sql);

        $formatted = [];
        foreach ($recent as $checkin) {
            $formatted[] = [
                'attendee_name' => $checkin->attendee_name,
                'event_title' => $checkin->event_title,
                'ticket_code' => $checkin->ticket_code,
                'checked_in_at' => $checkin->checked_in_at,
                'time_ago' => human_time_diff(strtotime($checkin->checked_in_at), current_time('timestamp')) . ' ' . __('ago', 'gps-courses'),
                'method' => $checkin->check_in_method,
                'method_label' => ucwords(str_replace('_', ' ', $checkin->check_in_method)),
                // Same wording as the attendance report ("QR scan", "Found by name"...)
                'how' => self::method_label($checkin->check_in_method, isset($checkin->notes) ? (string) $checkin->notes : ''),
            ];
        }

        wp_send_json_success($formatted);
    }
}
