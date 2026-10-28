<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Enhanced Waitlist Management for Course Tickets
 * Handles waitlist signups, notifications, and admin management
 *
 * Rows with ticket_type_id = 0 are the "next dates" interest list
 * (Interest_List): never treated as sold-out waitlist entries here.
 */
class Waitlist {

    public static function init() {
        // Frontend AJAX handlers
        add_action('wp_ajax_gps_join_waitlist', [__CLASS__, 'ajax_join_waitlist']);
        add_action('wp_ajax_nopriv_gps_join_waitlist', [__CLASS__, 'ajax_join_waitlist']);

        // Admin AJAX handlers
        add_action('wp_ajax_gps_admin_remove_waitlist', [__CLASS__, 'ajax_admin_remove']);
        add_action('wp_ajax_gps_admin_notify_waitlist', [__CLASS__, 'ajax_admin_notify']);
        add_action('wp_ajax_gps_admin_mark_converted', [__CLASS__, 'ajax_admin_mark_converted']);
        add_action('wp_ajax_gps_waitlist_bulk_action', [__CLASS__, 'ajax_bulk_action']);
        add_action('wp_ajax_gps_waitlist_test_email', [__CLASS__, 'ajax_test_email']);

        // Admin menu
        add_action('admin_menu', [__CLASS__, 'add_admin_menu']);

        // Enqueue admin scripts
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_scripts']);

        // WooCommerce hooks for auto-notification
        add_action('woocommerce_order_status_cancelled', [__CLASS__, 'on_order_cancelled']);
        add_action('woocommerce_order_status_refunded', [__CLASS__, 'on_order_refunded']);

        // Cron job for expired notifications
        add_action('gps_process_expired_ticket_waitlist', [__CLASS__, 'process_expired_notifications']);
        if (!wp_next_scheduled('gps_process_expired_ticket_waitlist')) {
            wp_schedule_event(time(), 'hourly', 'gps_process_expired_ticket_waitlist');
        }
    }

    /**
     * Add admin menu page
     */
    public static function add_admin_menu() {
        add_submenu_page(
            'gps-dashboard',
            __('Waitlist & Interest', 'gps-courses'),
            __('Waitlist', 'gps-courses'),
            'manage_options',
            'gps-waitlist',
            [__CLASS__, 'render_admin_page']
        );
    }

    /**
     * Enqueue admin scripts
     */
    public static function enqueue_admin_scripts($hook) {
        if ($hook !== 'gps-courses_page_gps-waitlist') {
            return;
        }

        $set_css = GPSC_PATH . 'assets/css/admin-settings.css';
        $wl_css  = GPSC_PATH . 'assets/css/admin-waitlist.css';
        wp_enqueue_style('gps-pt-font', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap', [], null);
        wp_enqueue_style('gps-settings', GPSC_URL . 'assets/css/admin-settings.css', ['gps-pt-font'], file_exists($set_css) ? (string) filemtime($set_css) : GPSC_VERSION);
        wp_enqueue_style(
            'gps-admin-waitlist',
            GPSC_URL . 'assets/css/admin-waitlist.css',
            ['gps-settings'],
            file_exists($wl_css) ? (string) filemtime($wl_css) : GPSC_VERSION
        );

        wp_enqueue_script(
            'gps-admin-waitlist',
            GPSC_URL . 'assets/js/admin-waitlist.js',
            ['jquery'],
            GPSC_VERSION,
            true
        );

        wp_localize_script('gps-admin-waitlist', 'gpsWaitlistAdmin', [
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('gps_waitlist_admin'),
            'i18n' => [
                'confirmRemove' => __('Are you sure you want to remove this entry from the waitlist?', 'gps-courses'),
                'confirmNotify' => __('Send notification email to this person?', 'gps-courses'),
                'confirmBulkRemove' => __('Are you sure you want to remove all selected entries?', 'gps-courses'),
                'sending' => __('Sending...', 'gps-courses'),
                'removing' => __('Removing...', 'gps-courses'),
            ],
        ]);
    }

    /**
     * AJAX handler for joining waitlist (frontend)
     */
    public static function ajax_join_waitlist() {
        // Verify nonce
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'gps_waitlist')) {
            wp_send_json_error(['message' => __('Security check failed. Please reload the page and try again.', 'gps-courses')]);
        }

        // Abuse guard: 20 stored sign-ups per IP per hour (counted after a successful add)
        $ip     = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $rl_key = '' !== $ip ? 'gpsc_wlf_' . md5($ip . '|' . (int) floor(time() / HOUR_IN_SECONDS)) : '';
        $hits   = $rl_key ? (int) get_transient($rl_key) : 0;
        if ($rl_key && $hits >= 20) {
            wp_send_json_error(['message' => __('Too many waitlist requests. Please try again later.', 'gps-courses')]);
        }

        $email = sanitize_email($_POST['email'] ?? '');
        $first_name = sanitize_text_field($_POST['first_name'] ?? '');
        $last_name = sanitize_text_field($_POST['last_name'] ?? '');
        $phone = sanitize_text_field($_POST['phone'] ?? '');
        $ticket_id = absint($_POST['ticket_id'] ?? 0);
        $event_id = (int) ($_POST['event_id'] ?? 0);
        $user_id = get_current_user_id();

        // Validate
        if (empty($email) || !is_email($email)) {
            wp_send_json_error(['message' => __('Please enter a valid email address.', 'gps-courses')]);
        }

        // A course with editions: the ticket belongs to its current edition (stored on the row)
        $event_id = Editions::resolve($event_id);
        if (empty($ticket_id) || empty($event_id) || (int) get_post_meta($ticket_id, '_gps_event_id', true) !== (int) $event_id) {
            wp_send_json_error(['message' => __('Invalid ticket or event.', 'gps-courses')]);
        }

        // Add to waitlist
        $result = self::add_to_waitlist($ticket_id, $event_id, $email, $first_name, $last_name, $phone, $user_id);

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        if ($rl_key) {
            set_transient($rl_key, $hits + 1, HOUR_IN_SECONDS);
        }

        wp_send_json_success([
            'message' => __('Success! You\'ve been added to the waitlist. We\'ll notify you when spots become available.', 'gps-courses'),
            'position' => $result['position'],
        ]);
    }

    /**
     * Add user to waitlist
     */
    public static function add_to_waitlist($ticket_id, $event_id, $email, $first_name = '', $last_name = '', $phone = '', $user_id = 0) {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_waitlist';

        // ticket_type_id 0 is the "next dates" list (Interest_List::add)
        if ((int) $ticket_id <= 0) {
            return new \WP_Error('invalid_ticket', __('Invalid ticket or event.', 'gps-courses'));
        }

        // Ensure table has required columns (run migration if needed)
        self::ensure_table_schema();

        // Check if already on waitlist
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $table
            WHERE email = %s AND ticket_type_id = %d AND event_id = %d AND status IN ('waiting', 'notified')",
            $email,
            $ticket_id,
            $event_id
        ));

        if ($exists) {
            return new \WP_Error('already_on_waitlist', __('You\'re already on the waitlist for this ticket!', 'gps-courses'));
        }

        // Get next position
        $position = self::get_next_position($ticket_id, $event_id);

        // Build data array - handle user_id null case properly
        $data = [
            'email' => $email,
            'first_name' => $first_name,
            'last_name' => $last_name,
            'phone' => $phone,
            'ticket_type_id' => $ticket_id,
            'event_id' => $event_id,
            'position' => $position,
            'status' => 'waiting',
            'created_at' => current_time('mysql'),
        ];
        $format = ['%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s'];

        // Only include user_id if it's a valid ID
        if ($user_id > 0) {
            $data['user_id'] = $user_id;
            $format[] = '%d';
        }

        // Debug: Log the data being inserted
        error_log('GPS Courses Waitlist: Attempting insert with data: ' . print_r($data, true));

        // Insert
        $inserted = $wpdb->insert($table, $data, $format);

        if (!$inserted) {
            error_log('GPS Courses: Failed to insert waitlist entry. Error: ' . $wpdb->last_error);
            error_log('GPS Courses: Last query: ' . $wpdb->last_query);
            return new \WP_Error('insert_failed', __('Error adding to waitlist. Please try again.', 'gps-courses'));
        }

        $waitlist_id = $wpdb->insert_id;

        // Listeners (GoHighLevel sync) must never break this
        try {
            do_action('gps_waitlist_joined', (int) $waitlist_id, (int) $event_id, (string) $email, (int) $ticket_id, (int) $user_id);
        } catch (\Throwable $e) {
            error_log('GPS Courses: gps_waitlist_joined listener failed for waitlist entry ' . (int) $waitlist_id . ': ' . $e->getMessage());
        }

        // Send confirmation email
        self::send_waitlist_confirmation($waitlist_id);

        return [
            'id' => $waitlist_id,
            'position' => $position,
        ];
    }

    /**
     * Ensure table has required schema (add missing columns if needed)
     */
    private static function ensure_table_schema() {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_waitlist';

        // Check if position column exists (indicates new schema)
        $column_exists = $wpdb->get_results("SHOW COLUMNS FROM $table LIKE 'position'");

        if (empty($column_exists)) {
            error_log('GPS Courses: Waitlist table missing new columns, running migration...');

            // Add new columns
            $wpdb->query("ALTER TABLE $table
                ADD COLUMN user_id BIGINT(20) UNSIGNED DEFAULT NULL AFTER id,
                ADD COLUMN first_name VARCHAR(100) DEFAULT NULL AFTER email,
                ADD COLUMN last_name VARCHAR(100) DEFAULT NULL AFTER first_name,
                ADD COLUMN phone VARCHAR(50) DEFAULT NULL AFTER last_name,
                ADD COLUMN position INT(11) DEFAULT 1 AFTER event_id,
                ADD COLUMN expires_at DATETIME DEFAULT NULL AFTER notified_at,
                ADD COLUMN notes TEXT DEFAULT NULL AFTER expires_at
            ");

            // Add indexes (suppress errors if they already exist)
            $wpdb->suppress_errors(true);
            $wpdb->query("ALTER TABLE $table ADD KEY user_id (user_id)");
            $wpdb->query("ALTER TABLE $table ADD KEY position (position)");
            $wpdb->suppress_errors(false);

            // Update existing 'pending' status to 'waiting'
            $wpdb->query("UPDATE $table SET status = 'waiting' WHERE status = 'pending'");

            error_log('GPS Courses: Waitlist table migration completed');
        }
    }

    /**
     * Get next position in waitlist
     */
    public static function get_next_position($ticket_id, $event_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_waitlist';

        $max_position = $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(position) FROM $table
            WHERE ticket_type_id = %d AND event_id = %d AND status = 'waiting'",
            $ticket_id,
            $event_id
        ));

        return ($max_position ?: 0) + 1;
    }

    /**
     * Remove from waitlist
     */
    public static function remove_from_waitlist($waitlist_id, $new_status = 'removed') {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_waitlist';

        // Get entry info before removing
        $entry = self::get_waitlist_entry($waitlist_id);
        if (!$entry) {
            return false;
        }

        // Update status
        $updated = $wpdb->update(
            $table,
            ['status' => $new_status],
            ['id' => $waitlist_id],
            ['%s'],
            ['%d']
        );

        if ($updated !== false) {
            // Reorder remaining entries
            self::reorder_waitlist($entry->ticket_type_id, $entry->event_id);
            return true;
        }

        return false;
    }

    /**
     * Reorder waitlist positions
     */
    public static function reorder_waitlist($ticket_id, $event_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_waitlist';

        if ((int) $ticket_id <= 0) {
            return; // "next dates" rows are not a queue
        }

        // Get all waiting entries ordered by creation date
        $entries = $wpdb->get_results($wpdb->prepare(
            "SELECT id FROM $table
            WHERE ticket_type_id = %d AND event_id = %d AND status = 'waiting'
            ORDER BY created_at ASC",
            $ticket_id,
            $event_id
        ));

        // Reassign positions
        $position = 1;
        foreach ($entries as $entry) {
            $wpdb->update(
                $table,
                ['position' => $position],
                ['id' => $entry->id],
                ['%d'],
                ['%d']
            );
            $position++;
        }
    }

    /**
     * Notify next person on waitlist
     */
    public static function notify_next_on_waitlist($ticket_id, $event_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_waitlist';

        if ((int) $ticket_id <= 0) {
            return false; // ticket 0 = "next dates" list (Interest_List)
        }

        // Get next waiting entry
        $entry = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table
            WHERE ticket_type_id = %d AND event_id = %d AND status = 'waiting'
            ORDER BY position ASC
            LIMIT 1",
            $ticket_id,
            $event_id
        ));

        if (!$entry) {
            return false;
        }

        return self::send_spot_available_notification($entry->id);
    }

    /**
     * Send spot available notification
     */
    public static function send_spot_available_notification($waitlist_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_waitlist';

        $entry = self::get_waitlist_entry($waitlist_id);
        if (!$entry || $entry->status !== 'waiting' || (int) $entry->ticket_type_id <= 0) {
            return false;
        }

        if (!get_post($entry->ticket_type_id) || !get_post($entry->event_id)) {
            return false;
        }

        // Switched off in Emails › All emails: don't start a 48-hour hold nobody hears about
        if (!Email_Catalog::enabled('waitlist_spot')) {
            return false;
        }

        // Set expiration (48 hours)
        $expires_at = date('Y-m-d H:i:s', strtotime('+48 hours'));

        // Update status
        $wpdb->update(
            $table,
            [
                'status' => 'notified',
                'notified_at' => current_time('mysql'),
                'expires_at' => $expires_at,
            ],
            ['id' => $waitlist_id],
            ['%s', '%s', '%s'],
            ['%d']
        );

        $entry->status     = 'notified';
        $entry->expires_at = $expires_at;
        $sent = Emails::send_parts('waitlist_spot', self::email_spot_parts($entry));

        if ($sent) {
            error_log('GPS Courses: Spot available notification sent to ' . $entry->email . ' for waitlist #' . $waitlist_id);
        }

        return $sent;
    }

    /**
     * Send waitlist confirmation email
     */
    private static function send_waitlist_confirmation($waitlist_id) {
        return Emails::send_parts('waitlist_joined', self::email_joined_parts($waitlist_id));
    }

    /* ============================================================
     * Email parts (Emails › All emails: waitlist_joined, waitlist_spot)
     * ============================================================ */

    /** Waitlist row (id or row) with its ticket type and course, or null. */
    protected static function email_entry($entry) {
        if (!is_object($entry)) {
            $entry = self::get_waitlist_entry((int) $entry);
        }
        if (!$entry || (int) $entry->ticket_type_id <= 0 || empty($entry->email)) {
            return null;
        }
        $ticket = get_post((int) $entry->ticket_type_id);
        $event  = get_post((int) $entry->event_id);
        return ($ticket && $event) ? [$entry, $ticket] : null;
    }

    /**
     * "You're on the waitlist" (catalog key "waitlist_joined").
     *
     * @param int|object $entry Waitlist id or row.
     * @return array|null ['to','vars','blocks','opts']
     */
    public static function email_joined_parts($entry) {
        $found = self::email_entry($entry);
        if (!$found) {
            return null;
        }
        list($entry, $ticket) = $found;
        $f = Emails::course_facts((int) $entry->event_id);

        $rows = [];
        if ('' !== $f['dates']) {
            $rows[__('Dates', 'gps-courses')] = esc_html($f['dates']);
        }
        if ('' !== $f['location']) {
            $rows[__('Location', 'gps-courses')] = esc_html($f['location']);
        }
        $rows[__('Ticket type', 'gps-courses')] = esc_html(Emails::plain($ticket->post_title));
        if (!empty($entry->position)) {
            $rows[__('Your place', 'gps-courses')] = esc_html('#' . (int) $entry->position);
        }

        $blocks = Emails::panel($f['title'], $rows)
                . Emails::paragraph(esc_html__('When a seat opens, you will have 48 hours to complete your registration before it is offered to the next person.', 'gps-courses'), true);

        return [
            'to'     => (string) $entry->email,
            'vars'   => [
                'first_name' => Emails::first_name(Emails::person_name($entry->first_name)),
                'course'     => $f['title'],
                'position'   => !empty($entry->position) ? (string) (int) $entry->position : '',
            ],
            'blocks' => $blocks,
            'opts'   => ['button_url' => $f['url']],
        ];
    }

    /**
     * "A spot just opened" (catalog key "waitlist_spot").
     *
     * @param int|object $entry Waitlist id or row (expires_at set when notified).
     * @return array|null ['to','vars','blocks','opts']
     */
    public static function email_spot_parts($entry) {
        $found = self::email_entry($entry);
        if (!$found) {
            return null;
        }
        list($entry, $ticket) = $found;
        $f = Emails::course_facts((int) $entry->event_id);

        $expires_ts = !empty($entry->expires_at) ? strtotime($entry->expires_at) : strtotime('+48 hours');
        $expires    = date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $expires_ts);

        $rows = [];
        if ('' !== $f['dates']) {
            $rows[__('Dates', 'gps-courses')] = esc_html($f['dates']);
        }
        if ('' !== $f['location']) {
            $rows[__('Location', 'gps-courses')] = esc_html($f['location']);
        }
        $rows[__('Ticket type', 'gps-courses')] = esc_html(Emails::plain($ticket->post_title));
        $price = get_post_meta((int) $ticket->ID, '_gps_ticket_price', true);
        if ('' !== (string) $price && is_numeric($price) && (float) $price > 0) {
            $rows[__('Price', 'gps-courses')] = function_exists('wc_price') ? wp_kses_post(wc_price((float) $price)) : esc_html('$' . number_format_i18n((float) $price, 2));
        }

        $blocks = Emails::panel($f['title'], $rows)
                . Emails::notice(
                    '<strong>' . esc_html(sprintf(
                        /* translators: %s: date and time */
                        __('Held for you until %s.', 'gps-courses'),
                        $expires
                    )) . '</strong> ' . esc_html__('After that, the seat is offered to the next person on the waitlist.', 'gps-courses')
                );

        return [
            'to'     => (string) $entry->email,
            'vars'   => [
                'first_name' => Emails::first_name(Emails::person_name($entry->first_name)),
                'course'     => $f['title'],
                'expires'    => $expires,
            ],
            'blocks' => $blocks,
            'opts'   => ['button_url' => $f['url'] ? $f['url'] . '#registration' : home_url('/courses/')],
        ];
    }

    /** Preview / test: the latest course waitlist row. Read-only. */
    public static function email_joined_sample() {
        global $wpdb;
        $entry = $wpdb->get_row("SELECT * FROM {$wpdb->prefix}gps_waitlist WHERE ticket_type_id > 0 ORDER BY id DESC LIMIT 1");
        return $entry ? self::email_joined_parts($entry) : null;
    }

    /** Preview / test: the latest notified course waitlist row (else the latest row). Read-only. */
    public static function email_spot_sample() {
        global $wpdb;
        $entry = $wpdb->get_row(
            "SELECT * FROM {$wpdb->prefix}gps_waitlist WHERE ticket_type_id > 0
             ORDER BY (status = 'notified') DESC, id DESC LIMIT 1"
        );
        return $entry ? self::email_spot_parts($entry) : null;
    }

    /**
     * Process expired notifications (cron job)
     */
    public static function process_expired_notifications() {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_waitlist';

        // Find expired notifications
        $expired = $wpdb->get_results(
            "SELECT * FROM $table
            WHERE status = 'notified' AND ticket_type_id > 0 AND expires_at IS NOT NULL AND expires_at < NOW()"
        );

        foreach ($expired as $entry) {
            // Mark as expired
            $wpdb->update(
                $table,
                ['status' => 'expired'],
                ['id' => $entry->id],
                ['%s'],
                ['%d']
            );

            error_log('GPS Courses: Waitlist notification expired for #' . $entry->id . ' (' . $entry->email . ')');

            // Notify next person
            self::notify_next_on_waitlist($entry->ticket_type_id, $entry->event_id);
        }
    }

    /**
     * Get waitlist entry by ID
     */
    public static function get_waitlist_entry($waitlist_id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_waitlist WHERE id = %d",
            $waitlist_id
        ));
    }

    /**
     * Get waitlist entries with filters
     */
    public static function get_waitlist_entries($args = []) {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_waitlist';

        $defaults = [
            'ticket_id' => 0,
            'event_id' => 0,
            'event_ids' => [],   // several courses (a program)
            'list' => '',        // '' all | 'waitlist' (sold-out) | 'interest' (next dates, ticket 0)
            'status' => '',
            'orderby' => 'position',
            'order' => 'ASC',
            'limit' => 50,
            'offset' => 0,
        ];

        $args = wp_parse_args($args, $defaults);

        $where = ['1=1'];
        $values = [];

        if ($args['ticket_id']) {
            $where[] = 'ticket_type_id = %d';
            $values[] = $args['ticket_id'];
        }

        if ($args['event_id']) {
            $where[] = 'event_id = %d';
            $values[] = $args['event_id'];
        }

        self::list_where($where, $values, $args['list'], $args['event_ids']);

        if ($args['status']) {
            $where[] = 'status = %s';
            $values[] = $args['status'];
        }

        $where_clause = implode(' AND ', $where);
        $orderby = sanitize_sql_orderby($args['orderby'] . ' ' . $args['order']) ?: 'position ASC';

        $sql = "SELECT * FROM $table WHERE $where_clause ORDER BY $orderby LIMIT %d OFFSET %d";
        $values[] = $args['limit'];
        $values[] = $args['offset'];

        return $wpdb->get_results($wpdb->prepare($sql, $values));
    }

    /**
     * Get waitlist count
     */
    public static function get_waitlist_count($ticket_id = 0, $event_id = 0, $status = '', $list = '', $event_ids = []) {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_waitlist';

        $where = ['1=1'];
        $values = [];

        if ($ticket_id) {
            $where[] = 'ticket_type_id = %d';
            $values[] = $ticket_id;
        }

        if ($event_id) {
            $where[] = 'event_id = %d';
            $values[] = $event_id;
        }

        self::list_where($where, $values, $list, $event_ids);

        if ($status) {
            $where[] = 'status = %s';
            $values[] = $status;
        }

        $where_clause = implode(' AND ', $where);

        if (empty($values)) {
            return (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $where_clause");
        }

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table WHERE $where_clause",
            $values
        ));
    }

    /**
     * WHERE parts for the list type (sold-out waitlist vs "next dates") and a set of courses.
     */
    private static function list_where(array &$where, array &$values, $list, $event_ids) {
        if ('waitlist' === $list) {
            $where[] = 'ticket_type_id > 0';
        } elseif ('interest' === $list) {
            $where[] = 'ticket_type_id = 0';
        }
        $event_ids = array_filter(array_map('intval', (array) $event_ids));
        if ($event_ids) {
            $where[] = 'event_id IN (' . implode(',', array_fill(0, count($event_ids), '%d')) . ')';
            $values = array_merge($values, array_values($event_ids));
        }
    }

    /**
     * Handle order cancelled - notify waitlist
     */
    public static function on_order_cancelled($order_id) {
        self::check_and_notify_waitlist_for_order($order_id);
    }

    /**
     * Handle order refunded - notify waitlist
     */
    public static function on_order_refunded($order_id) {
        self::check_and_notify_waitlist_for_order($order_id);
    }

    /**
     * Check order and notify waitlist if tickets available
     */
    private static function check_and_notify_waitlist_for_order($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        foreach ($order->get_items() as $item) {
            $product_id = $item->get_product_id();

            // Get ticket ID from product
            $ticket_id = get_post_meta($product_id, '_gps_ticket_id', true);
            if (!$ticket_id) {
                continue;
            }

            // Get event ID from ticket
            $event_id = get_post_meta($ticket_id, '_gps_event_id', true);
            if (!$event_id) {
                continue;
            }

            // Check if ticket is no longer sold out
            if (!Tickets::is_sold_out($ticket_id)) {
                // Notify next person on waitlist
                self::notify_next_on_waitlist($ticket_id, $event_id);
                error_log('GPS Courses: Order #' . $order_id . ' cancelled/refunded - notifying waitlist for ticket #' . $ticket_id);
            }
        }
    }

    /**
     * Admin AJAX - Remove from waitlist
     */
    public static function ajax_admin_remove() {
        check_ajax_referer('gps_waitlist_admin', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'gps-courses')]);
        }

        $waitlist_id = (int) ($_POST['waitlist_id'] ?? 0);

        if (self::remove_from_waitlist($waitlist_id, 'removed')) {
            wp_send_json_success(['message' => __('Entry removed from waitlist.', 'gps-courses')]);
        } else {
            wp_send_json_error(['message' => __('Failed to remove entry.', 'gps-courses')]);
        }
    }

    /**
     * Admin AJAX - Notify waitlist entry
     */
    public static function ajax_admin_notify() {
        check_ajax_referer('gps_waitlist_admin', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'gps-courses')]);
        }

        $waitlist_id = (int) ($_POST['waitlist_id'] ?? 0);

        $entry = self::get_waitlist_entry($waitlist_id);
        if ($entry && (int) $entry->ticket_type_id === 0 && class_exists(__NAMESPACE__ . '\\Interest_List')) {
            $sent = Interest_List::admin_send($waitlist_id);
            if (is_wp_error($sent)) {
                wp_send_json_error(['message' => $sent->get_error_message()]);
            }
            wp_send_json_success(['message' => __('New-dates email sent.', 'gps-courses')]);
        }

        if (self::send_spot_available_notification($waitlist_id)) {
            wp_send_json_success(['message' => __('Notification sent successfully.', 'gps-courses')]);
        } else {
            wp_send_json_error(['message' => __('Failed to send notification.', 'gps-courses')]);
        }
    }

    /**
     * Admin AJAX - Mark as converted
     */
    public static function ajax_admin_mark_converted() {
        check_ajax_referer('gps_waitlist_admin', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'gps-courses')]);
        }

        $waitlist_id = (int) ($_POST['waitlist_id'] ?? 0);

        if (self::remove_from_waitlist($waitlist_id, 'converted')) {
            wp_send_json_success(['message' => __('Entry marked as converted.', 'gps-courses')]);
        } else {
            wp_send_json_error(['message' => __('Failed to update entry.', 'gps-courses')]);
        }
    }

    /**
     * Admin AJAX - Bulk action
     */
    public static function ajax_bulk_action() {
        check_ajax_referer('gps_waitlist_admin', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'gps-courses')]);
        }

        $action = sanitize_text_field($_POST['bulk_action'] ?? '');
        $ids = array_map('intval', $_POST['ids'] ?? []);

        if (empty($ids)) {
            wp_send_json_error(['message' => __('No entries selected.', 'gps-courses')]);
        }

        $count = 0;

        switch ($action) {
            case 'remove':
                foreach ($ids as $id) {
                    if (self::remove_from_waitlist($id, 'removed')) {
                        $count++;
                    }
                }
                break;

            case 'notify':
                foreach ($ids as $id) {
                    $entry = self::get_waitlist_entry($id);
                    if ($entry && (int) $entry->ticket_type_id === 0) {
                        // Bulk never re-sends to people already emailed
                        if (class_exists(__NAMESPACE__ . '\\Interest_List') && true === Interest_List::admin_send($id, false)) {
                            $count++;
                        }
                    } elseif (self::send_spot_available_notification($id)) {
                        $count++;
                    }
                }
                break;
        }

        wp_send_json_success([
            'message' => sprintf(__('%d entries processed.', 'gps-courses'), $count),
            'count' => $count,
        ]);
    }

    /**
     * Admin AJAX - Send test email: the real email (same parts as the live
     * one) for the latest waitlist row, or for a recent course when the
     * waitlist is empty.
     */
    public static function ajax_test_email() {
        check_ajax_referer('gps_waitlist_admin', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'gps-courses')]);
        }

        $email = sanitize_email($_POST['email'] ?? '');
        $type = sanitize_text_field($_POST['email_type'] ?? 'confirmation');

        if (empty($email) || !is_email($email)) {
            wp_send_json_error(['message' => __('Please enter a valid email address.', 'gps-courses')]);
        }

        $key   = $type === 'confirmation' ? 'waitlist_joined' : 'waitlist_spot';
        $parts = $key === 'waitlist_joined' ? self::email_joined_sample() : self::email_spot_sample();

        if (!$parts) {
            // Empty waitlist: an in-memory row on a recent course with a ticket type
            $mock = (object) [
                'id' => 0,
                'first_name' => 'Test',
                'last_name' => 'User',
                'email' => $email,
                'ticket_type_id' => 0,
                'event_id' => 0,
                'position' => 1,
                'status' => 'waiting',
                'expires_at' => date('Y-m-d H:i:s', strtotime('+48 hours')),
            ];
            $events = get_posts([
                'post_type' => 'gps_event',
                'posts_per_page' => 5,
                'post_status' => 'publish',
            ]);
            foreach ($events as $event) {
                $tickets = get_posts([
                    'post_type' => 'gps_ticket',
                    'posts_per_page' => 1,
                    'post_status' => 'any',
                    'meta_query' => [
                        ['key' => '_gps_event_id', 'value' => Editions::resolve($event->ID)],
                    ],
                ]);
                if ($tickets) {
                    $mock->event_id = Editions::resolve($event->ID);
                    $mock->ticket_type_id = $tickets[0]->ID;
                    break;
                }
            }
            $parts = $key === 'waitlist_joined' ? self::email_joined_parts($mock) : self::email_spot_parts($mock);
        }

        if (!$parts) {
            wp_send_json_error(['message' => __('There is no course with a ticket type to build a test email from yet.', 'gps-courses')]);
        }

        $parts['to'] = $email;
        $parts['opts'] = array_merge((array) $parts['opts'], ['force' => true, 'test' => true]);
        $sent = Emails::send_parts($key, $parts);

        if ($sent) {
            wp_send_json_success([
                'message' => sprintf(__('Test email sent successfully to %s', 'gps-courses'), $email),
            ]);
        } else {
            wp_send_json_error([
                'message' => __('Failed to send test email. Please check your email configuration.', 'gps-courses'),
            ]);
        }
    }

    /**
     * Render admin page
     */
    public static function render_admin_page() {
        global $wpdb;

        // Get filter values
        $filter_event = (int) ($_GET['event_id'] ?? 0);
        $filter_status = sanitize_text_field($_GET['status'] ?? '');
        $filter_list = sanitize_key($_GET['list'] ?? '');
        if (!in_array($filter_list, ['', 'waitlist', 'interest'], true)) {
            $filter_list = '';
        }
        $filter_program = (int) ($_GET['program'] ?? 0);
        $program_ids = [];
        $programs = [];
        if (class_exists(__NAMESPACE__ . '\\Course_Stage')) {
            $programs = get_terms(['taxonomy' => Course_Stage::TAXONOMY, 'hide_empty' => false, 'orderby' => 'name']);
            $programs = is_wp_error($programs) ? [] : (array) $programs;
            if ($filter_program) {
                $program_ids = Course_Stage::program_event_ids($filter_program) ?: [-1];
            }
        }

        // Get all events that have waitlist entries
        $events_with_waitlist = $wpdb->get_results(
            "SELECT DISTINCT e.ID, e.post_title
            FROM {$wpdb->posts} e
            INNER JOIN {$wpdb->prefix}gps_waitlist w ON e.ID = w.event_id
            WHERE e.post_type = 'gps_event'
            ORDER BY e.post_title ASC"
        );

        // Statistics (the course / program filters apply; the first two always split by list type)
        $total_waiting_wl = self::get_waitlist_count(0, $filter_event, 'waiting', 'waitlist', $program_ids);
        $total_waiting_nd = self::get_waitlist_count(0, $filter_event, 'waiting', 'interest', $program_ids);
        $total_notified = self::get_waitlist_count(0, $filter_event, 'notified', $filter_list, $program_ids);
        $total_converted = self::get_waitlist_count(0, $filter_event, 'converted', $filter_list, $program_ids);

        // Build query args
        $query_args = [
            'event_id' => $filter_event,
            'event_ids' => $program_ids,
            'list' => $filter_list,
            'status' => $filter_status,
            'orderby' => 'created_at',
            'order' => 'DESC',
            'limit' => 100,
        ];

        $entries = self::get_waitlist_entries($query_args);

        $kpis = [
            [__('Waiting on waitlist', 'gps-courses'), $total_waiting_wl, __('Sold-out courses', 'gps-courses')],
            [__('Waiting for new dates', 'gps-courses'), $total_waiting_nd, __('Asked to be told of new dates', 'gps-courses')],
            [
                'interest' === $filter_list ? __('Notified', 'gps-courses') : __('Notified (48h)', 'gps-courses'),
                $total_notified,
                'interest' === $filter_list ? __('Emailed the open dates', 'gps-courses') : __('Offered a spot, 48 hours to buy', 'gps-courses'),
            ],
            [__('Converted', 'gps-courses'), $total_converted, __('Bought or enrolled', 'gps-courses')],
        ];

        $segments = [
            '' => __('All', 'gps-courses'),
            'waitlist' => __('Sold-out waitlist', 'gps-courses'),
            'interest' => __('New-dates interest', 'gps-courses'),
        ];
        $seg_args = ['page' => 'gps-waitlist'];
        if ($filter_event) {
            $seg_args['event_id'] = $filter_event;
        }
        if ($filter_program) {
            $seg_args['program'] = $filter_program;
        }
        if ($filter_status) {
            $seg_args['status'] = $filter_status;
        }
        $filtered = $filter_event || $filter_program || $filter_status;

        $pill_for = [
            'waiting' => 'is-info',
            'notified' => 'is-warn',
            'converted' => 'is-ok',
            'failed' => 'is-bad',
        ];
        $datetime_format = get_option('date_format') . ' ' . get_option('time_format');

        ?>
        <div class="wrap gps-waitlist-page gps-wl-wrap">
            <div id="gps-settings" class="gps-wl">
                <header class="gps-wl-header">
                    <h1 class="gps-set-h1"><?php esc_html_e('Waitlist & Interest', 'gps-courses'); ?></h1>
                    <p class="gps-wl-lead"><?php esc_html_e('People waiting for a seat in a sold-out course, and people who asked to hear about new dates. Offer a spot, send the open dates, or close an entry.', 'gps-courses'); ?></p>
                </header>
                <hr class="wp-header-end">

                <div id="gps-wl-notices" role="status" aria-live="polite"></div>

                <section class="gps-wl-kpis" aria-label="<?php esc_attr_e('Key figures', 'gps-courses'); ?>">
                    <?php foreach ($kpis as $kpi): ?>
                        <div class="gps-wl-kpi">
                            <span class="gps-wl-kpi__label"><?php echo esc_html($kpi[0]); ?></span>
                            <span class="gps-wl-kpi__value"><?php echo esc_html(number_format_i18n($kpi[1])); ?></span>
                            <span class="gps-wl-kpi__sub"><?php echo esc_html($kpi[2]); ?></span>
                        </div>
                    <?php endforeach; ?>
                </section>

                <section class="gps-set-card gps-wl-card" aria-labelledby="gps-wl-h">
                    <h2 id="gps-wl-h" class="screen-reader-text"><?php esc_html_e('Entries', 'gps-courses'); ?></h2>

                    <div class="gps-wl-seg" role="group" aria-label="<?php esc_attr_e('List type', 'gps-courses'); ?>">
                        <?php foreach ($segments as $key => $label):
                            $url = admin_url('admin.php?' . http_build_query($key ? array_merge($seg_args, ['list' => $key]) : $seg_args));
                            $on = $key === $filter_list; ?>
                            <a href="<?php echo esc_url($url); ?>"<?php echo $on ? ' class="is-current" aria-current="true"' : ''; ?>><?php echo esc_html($label); ?></a>
                        <?php endforeach; ?>
                    </div>

                    <form class="gps-wl-filters" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" role="search" aria-label="<?php esc_attr_e('Filter entries', 'gps-courses'); ?>">
                        <input type="hidden" name="page" value="gps-waitlist">
                        <input type="hidden" name="list" value="<?php echo esc_attr($filter_list); ?>">

                        <?php if ($programs): ?>
                        <div class="gps-set-field">
                            <label for="gps-waitlist-program-filter"><?php esc_html_e('Program', 'gps-courses'); ?></label>
                            <select name="program" id="gps-waitlist-program-filter">
                                <option value=""><?php _e('All programs', 'gps-courses'); ?></option>
                                <?php foreach ($programs as $program): ?>
                                    <option value="<?php echo (int) $program->term_id; ?>" <?php selected($filter_program, (int) $program->term_id); ?>>
                                        <?php echo esc_html($program->name); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>

                        <div class="gps-set-field gps-wl-filters__course">
                            <label for="gps-waitlist-event-filter"><?php esc_html_e('Course', 'gps-courses'); ?></label>
                            <select name="event_id" id="gps-waitlist-event-filter">
                                <option value=""><?php _e('All Events', 'gps-courses'); ?></option>
                                <?php foreach ($events_with_waitlist as $event): ?>
                                    <option value="<?php echo (int) $event->ID; ?>" <?php selected($filter_event, $event->ID); ?>>
                                        <?php echo esc_html(Editions::of($event->ID) ? Editions::label((int) $event->ID) : $event->post_title); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="gps-set-field">
                            <label for="gps-waitlist-status-filter"><?php esc_html_e('Status', 'gps-courses'); ?></label>
                            <select name="status" id="gps-waitlist-status-filter">
                                <option value=""><?php _e('All Statuses', 'gps-courses'); ?></option>
                                <option value="waiting" <?php selected($filter_status, 'waiting'); ?>><?php _e('Waiting', 'gps-courses'); ?></option>
                                <option value="notified" <?php selected($filter_status, 'notified'); ?>><?php _e('Notified', 'gps-courses'); ?></option>
                                <option value="converted" <?php selected($filter_status, 'converted'); ?>><?php _e('Converted', 'gps-courses'); ?></option>
                                <option value="expired" <?php selected($filter_status, 'expired'); ?>><?php _e('Expired', 'gps-courses'); ?></option>
                                <option value="removed" <?php selected($filter_status, 'removed'); ?>><?php _e('Removed', 'gps-courses'); ?></option>
                                <option value="failed" <?php selected($filter_status, 'failed'); ?>><?php _e('Email failed', 'gps-courses'); ?></option>
                            </select>
                        </div>

                        <div class="gps-wl-filters__actions">
                            <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-wl-btn"><?php _e('Filter', 'gps-courses'); ?></button>
                            <?php if ($filtered): ?>
                                <a class="gps-wl-linkbtn" href="<?php echo esc_url(admin_url('admin.php?' . http_build_query(array_filter(['page' => 'gps-waitlist', 'list' => $filter_list])))); ?>"><?php esc_html_e('Reset', 'gps-courses'); ?></a>
                            <?php endif; ?>
                        </div>
                    </form>

                    <!-- Bulk Actions -->
                    <div class="gps-waitlist-bulk-actions gps-wl-bulk">
                        <label class="screen-reader-text" for="gps-waitlist-bulk-action"><?php esc_html_e('Bulk action', 'gps-courses'); ?></label>
                        <select id="gps-waitlist-bulk-action">
                            <option value=""><?php _e('Bulk Actions', 'gps-courses'); ?></option>
                            <option value="remove"><?php _e('Remove Selected', 'gps-courses'); ?></option>
                            <option value="notify"><?php _e('Notify Selected', 'gps-courses'); ?></option>
                        </select>
                        <button type="button" id="gps-waitlist-bulk-apply" class="gps-set-btn gps-set-btn--secondary gps-wl-btn"><?php _e('Apply', 'gps-courses'); ?></button>
                    </div>

                    <!-- Waitlist Table -->
                    <div class="gps-wl-scroll" tabindex="0" role="region" aria-labelledby="gps-wl-h">
                        <table class="gps-wl-table gps-waitlist-table">
                            <thead>
                                <tr>
                                    <th scope="col" class="gps-wl-check">
                                        <input type="checkbox" id="gps-waitlist-select-all" aria-label="<?php esc_attr_e('Select all', 'gps-courses'); ?>">
                                    </th>
                                    <th scope="col"><?php esc_html_e('Person', 'gps-courses'); ?></th>
                                    <th scope="col"><?php esc_html_e('Course', 'gps-courses'); ?></th>
                                    <th scope="col"><?php esc_html_e('List', 'gps-courses'); ?></th>
                                    <th scope="col"><?php esc_html_e('Joined', 'gps-courses'); ?></th>
                                    <th scope="col"><?php esc_html_e('Status', 'gps-courses'); ?></th>
                                    <th scope="col" class="gps-wl-col-actions"><?php esc_html_e('Actions', 'gps-courses'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($entries)): ?>
                                <tr class="gps-wl-emptyrow">
                                    <td colspan="7" class="gps-wl-empty">
                                        <strong><?php _e('No waitlist entries found.', 'gps-courses'); ?></strong>
                                        <?php if ($filter_list || $filtered): ?>
                                            <a href="<?php echo esc_url(admin_url('admin.php?page=gps-waitlist')); ?>"><?php esc_html_e('Clear filters', 'gps-courses'); ?></a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($entries as $entry):
                                    // ticket 0 = "next dates" list; get_post(0) would return the global post
                                    $is_interest = (int) $entry->ticket_type_id === 0;
                                    $ticket = $is_interest ? null : get_post($entry->ticket_type_id);
                                    $event = $entry->event_id ? get_post($entry->event_id) : null;
                                    $status_class = 'gps-status-' . $entry->status;
                                    $full_name = trim($entry->first_name . ' ' . $entry->last_name) ?: '—';
                                    $pill = isset($pill_for[$entry->status]) ? $pill_for[$entry->status] : '';
                                ?>
                                <tr data-id="<?php echo (int) $entry->id; ?>">
                                    <td class="gps-wl-check">
                                        <input type="checkbox" class="gps-waitlist-checkbox" value="<?php echo (int) $entry->id; ?>" aria-label="<?php echo esc_attr(sprintf(__('Select %s', 'gps-courses'), $full_name)); ?>">
                                    </td>
                                    <td>
                                        <span class="gps-wl-name"><?php echo esc_html($full_name); ?></span>
                                        <a class="gps-wl-sub" href="mailto:<?php echo esc_attr($entry->email); ?>"><?php echo esc_html($entry->email); ?></a>
                                        <?php if (!empty($entry->phone)): ?>
                                            <span class="gps-wl-sub"><?php echo esc_html($entry->phone); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($event): ?>
                                            <a class="gps-wl-strong" href="<?php echo esc_url(get_edit_post_link($event->ID)); ?>"><?php echo esc_html($event->post_title); ?></a>
                                        <?php else: ?>
                                            <span class="gps-wl-sub"><?php _e('Deleted', 'gps-courses'); ?></span>
                                        <?php endif; ?>
                                        <?php if (!$is_interest): ?>
                                            <span class="gps-wl-sub">
                                                <?php echo $ticket ? esc_html($ticket->post_title) : esc_html__('Deleted', 'gps-courses'); ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($is_interest): ?>
                                            <span class="gps-wl-pill is-gold gps-list-next-dates"><?php _e('Next dates', 'gps-courses'); ?></span>
                                        <?php else: ?>
                                            <span class="gps-wl-pill"><?php esc_html_e('Sold-out waitlist', 'gps-courses'); ?></span>
                                            <?php if ($entry->status === 'waiting'): ?>
                                                <span class="gps-wl-sub gps-position-badge-wrap"><?php echo esc_html(sprintf(__('Position %d', 'gps-courses'), (int) $entry->position)); ?></span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="gps-wl-nowrap">
                                        <?php echo esc_html(date_i18n($datetime_format, strtotime($entry->created_at))); ?>
                                    </td>
                                    <td>
                                        <span class="gps-wl-pill <?php echo esc_attr(trim($pill . ' ' . $status_class)); ?>" <?php echo !empty($entry->notes) ? 'title="' . esc_attr($entry->notes) . '"' : ''; ?>>
                                            <?php echo esc_html('failed' === $entry->status ? __('Email failed', 'gps-courses') : ucfirst($entry->status)); ?>
                                        </span>
                                        <?php if ($is_interest && $entry->status === 'notified' && $entry->notified_at): ?>
                                            <span class="gps-wl-sub"><?php echo esc_html(date_i18n(get_option('date_format'), strtotime($entry->notified_at))); ?></span>
                                        <?php endif; ?>
                                        <?php if ($entry->status === 'notified' && $entry->expires_at): ?>
                                            <span class="gps-wl-sub is-warn">
                                                <?php
                                                $remaining = strtotime($entry->expires_at) - time();
                                                if ($remaining > 0) {
                                                    $hours = floor($remaining / 3600);
                                                    $minutes = floor(($remaining % 3600) / 60);
                                                    printf(__('%dh %dm left', 'gps-courses'), $hours, $minutes);
                                                } else {
                                                    _e('Expiring...', 'gps-courses');
                                                }
                                                ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="gps-wl-col-actions">
                                        <div class="gps-wl-actions">
                                            <?php if ($is_interest && in_array($entry->status, ['waiting', 'notified', 'failed', 'expired'], true)): ?>
                                                <button type="button" class="gps-wl-action gps-waitlist-notify" data-id="<?php echo (int) $entry->id; ?>" title="<?php esc_attr_e('Email the open dates of this course (or of the next edition in its program)', 'gps-courses'); ?>">
                                                    <?php echo 'waiting' === $entry->status ? esc_html__('Send dates', 'gps-courses') : esc_html__('Resend', 'gps-courses'); ?>
                                                </button>
                                            <?php elseif ($entry->status === 'waiting'): ?>
                                                <button type="button" class="gps-wl-action gps-waitlist-notify" data-id="<?php echo (int) $entry->id; ?>">
                                                    <?php _e('Notify', 'gps-courses'); ?>
                                                </button>
                                            <?php endif; ?>
                                            <?php if ($entry->status === 'notified'): ?>
                                                <button type="button" class="gps-wl-action gps-waitlist-converted" data-id="<?php echo (int) $entry->id; ?>">
                                                    <?php _e('Converted', 'gps-courses'); ?>
                                                </button>
                                            <?php endif; ?>
                                            <?php if (in_array($entry->status, ['waiting', 'notified'])): ?>
                                                <button type="button" class="gps-wl-action is-danger gps-waitlist-remove" data-id="<?php echo (int) $entry->id; ?>">
                                                    <?php _e('Remove', 'gps-courses'); ?>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- Test Email Section -->
                <details class="gps-set-card gps-wl-test gps-test-email-section">
                    <summary><?php _e('Send Test Email', 'gps-courses'); ?></summary>
                    <p class="gps-wl-lead"><?php _e('Test how waitlist emails look by sending a sample to your email address.', 'gps-courses'); ?></p>
                    <div class="gps-wl-test__row">
                        <div class="gps-set-field">
                            <label for="gps-test-email-address"><?php esc_html_e('Send to', 'gps-courses'); ?></label>
                            <input type="email"
                                   id="gps-test-email-address"
                                   placeholder="<?php esc_attr_e('Enter email address', 'gps-courses'); ?>"
                                   value="<?php echo esc_attr(wp_get_current_user()->user_email); ?>">
                        </div>
                        <div class="gps-set-field">
                            <label for="gps-test-email-type"><?php esc_html_e('Email', 'gps-courses'); ?></label>
                            <select id="gps-test-email-type">
                                <option value="confirmation"><?php _e('Waitlist Confirmation', 'gps-courses'); ?></option>
                                <option value="spot_available"><?php _e('Spot Available Notification', 'gps-courses'); ?></option>
                            </select>
                        </div>
                        <button type="button" id="gps-send-test-email" class="gps-set-btn gps-set-btn--primary gps-wl-btn">
                            <?php _e('Send Test Email', 'gps-courses'); ?>
                        </button>
                    </div>
                    <span id="gps-test-email-status" class="gps-wl-test__status" role="status" style="display: none;"></span>
                </details>
            </div>
        </div>
        <?php
    }

    /**
     * Legacy method for backwards compatibility
     * @deprecated Use notify_next_on_waitlist instead
     */
    public static function notify_waitlist($ticket_type_id, $event_id, $quantity = 1) {
        for ($i = 0; $i < $quantity; $i++) {
            self::notify_next_on_waitlist($ticket_type_id, $event_id);
        }
    }

    /**
     * Create waitlist table on activation
     * @deprecated Table is now created in class-activator.php
     */
    public static function create_table() {
        // Kept for backwards compatibility
        // Table creation is now handled by Activator::activate()
    }
}
