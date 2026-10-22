<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Tickets Administration
 * Handles ticket management admin page, resend email, and attendee assignment
 */
class Tickets_Admin {

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'add_admin_menu']);
        add_action('admin_init', [__CLASS__, 'handle_resend_email']);
        add_action('admin_init', [__CLASS__, 'handle_export_csv']);
        add_action('admin_init', [__CLASS__, 'reconcile_designated_attendees']);
        add_action('admin_notices', [__CLASS__, 'show_admin_notices']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_scripts']);
        add_action('wp_ajax_gps_assign_attendee', [__CLASS__, 'ajax_assign_attendee']);
        add_action('wp_ajax_gps_pt_search_users', [__CLASS__, 'ajax_search_users']);
    }

    /**
     * Reconcile designated attendees that have email but no user_id.
     * Creates WP accounts for them so credits/certificates link correctly.
     * Runs once via a transient check to avoid repeated processing.
     */
    public static function reconcile_designated_attendees() {
        // Only run once per day (or after cache clear)
        if (get_transient('gps_reconcile_attendees_done')) {
            return;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'gps_tickets';

        // Find tickets with designated email but no designated user_id
        $orphans = $wpdb->get_results(
            "SELECT id, designated_attendee_name, designated_attendee_email
             FROM $table
             WHERE designated_attendee_email IS NOT NULL
             AND designated_attendee_email != ''
             AND (designated_attendee_id IS NULL OR designated_attendee_id = 0)"
        );

        if (empty($orphans)) {
            set_transient('gps_reconcile_attendees_done', 1, DAY_IN_SECONDS);
            return;
        }

        foreach ($orphans as $ticket) {
            $email = $ticket->designated_attendee_email;
            $name  = $ticket->designated_attendee_name;

            // Check if user exists now
            $wp_user = get_user_by('email', $email);

            if (!$wp_user) {
                // Create account
                $name_parts = explode(' ', $name, 2);
                $first_name = $name_parts[0];
                $last_name  = isset($name_parts[1]) ? $name_parts[1] : '';

                $username = sanitize_user(strstr($email, '@', true), true);
                if (username_exists($username)) {
                    $username = $username . '_' . wp_rand(100, 999);
                }

                $new_user_id = wp_insert_user([
                    'user_login'   => $username,
                    'user_email'   => $email,
                    'user_pass'    => wp_generate_password(12, true),
                    'first_name'   => $first_name,
                    'last_name'    => $last_name,
                    'display_name' => $name,
                    'role'         => 'customer',
                ]);

                if (!is_wp_error($new_user_id)) {
                    $wp_user = get_user_by('ID', $new_user_id);
                    wp_new_user_notification($new_user_id, null, 'user');
                    error_log(sprintf('GPS Courses: Reconcile — created WP account #%d for "%s" (%s)', $new_user_id, $name, $email));
                } else {
                    error_log('GPS Courses: Reconcile — failed to create account for ' . $email . ': ' . $new_user_id->get_error_message());
                    continue;
                }
            }

            // Update the ticket with the user ID
            $wpdb->update(
                $table,
                ['designated_attendee_id' => $wp_user->ID],
                ['id' => $ticket->id],
                ['%d'],
                ['%d']
            );

            error_log(sprintf('GPS Courses: Reconcile — linked ticket #%d to WP user #%d (%s)', $ticket->id, $wp_user->ID, $email));
            self::award_pending_credits($ticket->id);
        }

        set_transient('gps_reconcile_attendees_done', 1, DAY_IN_SECONDS);
    }

    /**
     * Get the effective attendee data for a ticket (designated or buyer)
     */
    public static function get_effective_attendee($ticket) {
        $designated = self::designated_user_id($ticket);
        return (object) [
            'name'    => !empty($ticket->designated_attendee_name) ? $ticket->designated_attendee_name : $ticket->attendee_name,
            'email'   => !empty($ticket->designated_attendee_email) ? $ticket->designated_attendee_email : $ticket->attendee_email,
            'user_id' => $designated ? $designated : $ticket->user_id,
        ];
    }

    /**
     * WP user of the designated attendee: the stored id, else the account with the
     * designated email (stored on the ticket once found). 0 when there is none.
     */
    public static function designated_user_id($ticket) {
        if (!empty($ticket->designated_attendee_id)) {
            return (int) $ticket->designated_attendee_id;
        }
        if (empty($ticket->designated_attendee_email)) {
            return 0;
        }
        $user = get_user_by('email', $ticket->designated_attendee_email);
        if (!$user) {
            return 0;
        }
        if (!empty($ticket->id)) {
            global $wpdb;
            $wpdb->update($wpdb->prefix . 'gps_tickets', ['designated_attendee_id' => $user->ID], ['id' => (int) $ticket->id], ['%d'], ['%d']);
        }
        $ticket->designated_attendee_id = $user->ID;
        return (int) $user->ID;
    }

    /**
     * Who earns the CE credits of a ticket. A ticket assigned to another person
     * never falls back to the buyer: without an account for the designated
     * email it returns 0 and the credits wait (see award_pending_credits()).
     */
    public static function credit_user_id($ticket) {
        if (!empty($ticket->designated_attendee_email) || !empty($ticket->designated_attendee_id)) {
            return self::designated_user_id($ticket);
        }
        return (int) $ticket->user_id;
    }

    /**
     * Award the credits a ticket's certificate could not give yet (designated
     * attendee without an account at that time). Called when the ticket gets
     * linked to a WP user.
     */
    public static function award_pending_credits($ticket_id) {
        global $wpdb;
        $ticket = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}gps_tickets WHERE id = %d", $ticket_id));
        if (!$ticket || 'cancelled' === $ticket->status) {
            return;
        }
        $has_cert = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->prefix}gps_certificates WHERE ticket_id = %d", $ticket_id));
        $user_id  = self::credit_user_id($ticket);
        if (!$has_cert || $user_id <= 0 || Credits::has_award($user_id, $ticket->event_id)) {
            return;
        }
        if (Credits::award($user_id, $ticket->event_id, 'certificate', 'Awarded upon certificate generation (attendee account linked later)')) {
            $credits = (float) get_post_meta($ticket->event_id, '_gps_ce_credits', true);
            do_action('gps_credits_awarded', $user_id, $ticket->event_id, $credits);
            do_action('gps_credits_awarded_notification', $user_id, $ticket->event_id, $credits);
        }
    }

    /**
     * Add admin menu
     */
    public static function add_admin_menu() {
        add_submenu_page(
            'gps-dashboard',
            __('Purchased Tickets', 'gps-courses'),
            __('Purchased Tickets', 'gps-courses'),
            'manage_options',
            'gps-purchased-tickets',
            [__CLASS__, 'render_tickets_page']
        );
    }

    /**
     * Enqueue scripts for the Purchased Tickets page
     */
    public static function enqueue_scripts($hook) {
        if ($hook !== 'gps-courses_page_gps-purchased-tickets') {
            return;
        }

        $set_css = GPSC_PATH . 'assets/css/admin-settings.css';
        $css     = GPSC_PATH . 'assets/css/admin-purchased-tickets.css';
        $js      = GPSC_PATH . 'assets/js/admin-purchased-tickets.js';

        wp_enqueue_style('gps-pt-font', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap', [], null);
        wp_enqueue_style('gps-settings', GPSC_URL . 'assets/css/admin-settings.css', ['gps-pt-font'], file_exists($set_css) ? (string) filemtime($set_css) : GPSC_VERSION);
        wp_enqueue_style('gps-purchased-tickets', GPSC_URL . 'assets/css/admin-purchased-tickets.css', ['gps-settings'], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);

        wp_enqueue_script(
            'gps-tickets-admin',
            GPSC_URL . 'assets/js/admin-purchased-tickets.js',
            ['jquery'],
            file_exists($js) ? (string) filemtime($js) : GPSC_VERSION,
            true
        );

        wp_localize_script('gps-tickets-admin', 'gpsTicketsAdmin', [
            'ajaxurl'     => admin_url('admin-ajax.php'),
            'nonce'       => wp_create_nonce('gps_assign_attendee_nonce'),
            'searchNonce' => wp_create_nonce('gps_pt_search_users'),
            'i18n'        => [
                'required'     => __('Enter the attendee\'s full name and email.', 'gps-courses'),
                'badEmail'     => __('Enter a valid email address.', 'gps-courses'),
                'saving'       => __('Saving…', 'gps-courses'),
                'save'         => __('Save attendee', 'gps-courses'),
                'removing'     => __('Giving it back…', 'gps-courses'),
                'clear'        => __('Give it back to the buyer', 'gps-courses'),
                'confirmClear' => __('Give this ticket back to the buyer? The buyer becomes the attendee again.', 'gps-courses'),
                'error'        => __('Something went wrong. Please try again.', 'gps-courses'),
                'connection'   => __('Connection error. Please try again.', 'gps-courses'),
                'emailFailed'  => __('The ticket email could not be sent. Use "Resend ticket".', 'gps-courses'),
                'searching'    => __('Searching…', 'gps-courses'),
                'noResults'    => __('No account found. Enter their details below.', 'gps-courses'),
                /* translators: %d: number of accounts found */
                'results'      => __('%d accounts found. Use the arrow keys to choose one.', 'gps-courses'),
                /* translators: %s: buyer name */
                'boughtBy'     => __('Bought by %s', 'gps-courses'),
                /* translators: %s: buyer name */
                'subtitle'     => __('bought by %s', 'gps-courses'),
                /* translators: 1: attendee name, 2: email */
                'picked'       => __('Selected %1$s (%2$s).', 'gps-courses'),
            ],
        ]);
    }

    /**
     * AJAX: find WP accounts by name or email for the Change attendee dialog.
     * Only fills the dialog's name and email; the assignment itself still goes
     * through gps_assign_attendee, which resolves the account by email.
     */
    public static function ajax_search_users() {
        check_ajax_referer('gps_pt_search_users', 'nonce');

        if (!current_user_can('manage_options') || !current_user_can('list_users')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $term = isset($_POST['term']) ? trim(sanitize_text_field(wp_unslash($_POST['term']))) : '';
        if (strlen($term) < 2) {
            wp_send_json_success(['users' => []]);
        }

        $query = new \WP_User_Query([
            'search'         => '*' . $term . '*',
            'search_columns' => ['user_login', 'user_email', 'user_nicename', 'display_name'],
            'number'         => 8,
            'orderby'        => 'display_name',
            'order'          => 'ASC',
            'fields'         => ['display_name', 'user_email'],
            'count_total'    => false,
        ]);

        $users = [];
        foreach ((array) $query->get_results() as $user) {
            $users[] = [
                'name'  => (string) $user->display_name,
                'email' => (string) $user->user_email,
            ];
        }

        wp_send_json_success(['users' => $users]);
    }

    /**
     * Handle resend email request
     */
    public static function handle_resend_email() {
        if (!isset($_POST['gps_resend_email']) || !isset($_POST['gps_resend_nonce'])) {
            return;
        }

        $ticket_id = (int) $_POST['gps_resend_email'];

        if (!wp_verify_nonce($_POST['gps_resend_nonce'], 'gps_resend_email_' . $ticket_id)) {
            wp_die(__('Security check failed', 'gps-courses'));
        }

        if (!current_user_can('manage_options')) {
            wp_die(__('You do not have permission to do this', 'gps-courses'));
        }

        global $wpdb;
        $ticket = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_tickets WHERE id = %d",
            $ticket_id
        ));

        if (!$ticket) {
            wp_die(__('Ticket not found', 'gps-courses'));
        }

        $sent = Emails::send_ticket_email($ticket_id, $ticket->order_id);

        $redirect_url = admin_url('admin.php?page=gps-purchased-tickets');
        if ($sent) {
            $redirect_url = add_query_arg('email_sent', $ticket_id, $redirect_url);
        } else {
            $redirect_url = add_query_arg('email_failed', $ticket_id, $redirect_url);
        }

        wp_redirect($redirect_url);
        exit;
    }

    /**
     * AJAX handler: Assign designated attendee to a ticket
     */
    public static function ajax_assign_attendee() {
        check_ajax_referer('gps_assign_attendee_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $ticket_id = isset($_POST['ticket_id']) ? (int) $_POST['ticket_id'] : 0;
        $name      = isset($_POST['attendee_name']) ? sanitize_text_field($_POST['attendee_name']) : '';
        $email     = isset($_POST['attendee_email']) ? sanitize_email($_POST['attendee_email']) : '';
        $clear     = isset($_POST['clear_attendee']) && $_POST['clear_attendee'] === '1';
        $regen_qr  = isset($_POST['regenerate_qr']) && $_POST['regenerate_qr'] === '1';
        $send_email = isset($_POST['send_email']) && $_POST['send_email'] === '1';

        if (!$ticket_id) {
            wp_send_json_error(['message' => __('Invalid ticket ID.', 'gps-courses')]);
        }

        global $wpdb;
        $table = $wpdb->prefix . 'gps_tickets';

        $ticket = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $ticket_id));
        if (!$ticket) {
            wp_send_json_error(['message' => __('Ticket not found.', 'gps-courses')]);
        }

        // Clear designated attendee (revert to buyer)
        if ($clear) {
            $wpdb->update(
                $table,
                [
                    'designated_attendee_name'  => null,
                    'designated_attendee_email' => null,
                    'designated_attendee_id'    => null,
                ],
                ['id' => $ticket_id],
                [null, null, null],
                ['%d']
            );

            error_log(sprintf(
                'GPS Courses: Designated attendee cleared from ticket #%d by admin #%d',
                $ticket_id,
                get_current_user_id()
            ));

            wp_send_json_success([
                'message'          => __('Designated attendee removed. Buyer will be used as attendee.', 'gps-courses'),
                'ticket_id'        => $ticket_id,
                'has_designated'   => false,
                'effective_name'   => $ticket->attendee_name,
                'effective_email'  => $ticket->attendee_email,
            ]);
        }

        // Assign designated attendee
        if (empty($name) || empty($email)) {
            wp_send_json_error(['message' => __('Name and email are required.', 'gps-courses')]);
        }

        // Look up or create WP user by email
        $wp_user = get_user_by('email', $email);
        $account_created = false;

        if (!$wp_user) {
            // Auto-create WordPress account for the attendee
            $name_parts = explode(' ', $name, 2);
            $first_name = $name_parts[0];
            $last_name  = isset($name_parts[1]) ? $name_parts[1] : '';

            // Generate username from email (part before @)
            $username = sanitize_user(strstr($email, '@', true), true);
            if (username_exists($username)) {
                $username = $username . '_' . wp_rand(100, 999);
            }

            $password = wp_generate_password(12, true);
            $new_user_id = wp_insert_user([
                'user_login' => $username,
                'user_email' => $email,
                'user_pass'  => $password,
                'first_name' => $first_name,
                'last_name'  => $last_name,
                'display_name' => $name,
                'role'       => 'customer',
            ]);

            if (!is_wp_error($new_user_id)) {
                $wp_user = get_user_by('ID', $new_user_id);
                $account_created = true;

                // Send WP new account notification with password reset link
                wp_new_user_notification($new_user_id, null, 'user');

                error_log(sprintf(
                    'GPS Courses: Auto-created WP account #%d for designated attendee "%s" (%s)',
                    $new_user_id, $name, $email
                ));
            } else {
                error_log('GPS Courses: Failed to create WP account for ' . $email . ': ' . $new_user_id->get_error_message());
            }
        }

        $designated_id = $wp_user ? $wp_user->ID : null;

        $updated = $wpdb->update(
            $table,
            [
                'designated_attendee_name'  => $name,
                'designated_attendee_email' => $email,
                'designated_attendee_id'    => $designated_id,
            ],
            ['id' => $ticket_id],
            ['%s', '%s', $designated_id ? '%d' : null],
            ['%d']
        );

        if ($updated === false) {
            wp_send_json_error(['message' => __('Failed to update ticket.', 'gps-courses')]);
        }

        $warnings = [];

        // Regenerate QR code if requested
        $qr_regenerated = false;
        if ($regen_qr) {
            $new_qr = QRCodeGenerator::regenerate_qr_code($ticket_id);
            $qr_regenerated = (bool) $new_qr;
        }

        // Send ticket email to designated attendee
        $email_sent = false;
        if ($send_email) {
            $email_sent = Emails::send_ticket_email($ticket_id, $ticket->order_id);
        }

        if ($account_created) {
            $warnings[] = sprintf(
                __('WordPress account created for %s. They will receive a password setup email.', 'gps-courses'),
                $email
            );
        } elseif (!$wp_user) {
            $warnings[] = __('Could not create a WordPress account for this email. CE credits will be awarded once an account with this email exists.', 'gps-courses');
        }

        // A certificate generated before this assignment may have credits waiting
        self::award_pending_credits($ticket_id);

        error_log(sprintf(
            'GPS Courses: Designated attendee assigned to ticket #%d — Name: "%s", Email: "%s", WP User: %s — by admin #%d',
            $ticket_id,
            $name,
            $email,
            $designated_id ?: 'none',
            get_current_user_id()
        ));

        wp_send_json_success([
            'message'          => __('Attendee assigned successfully!', 'gps-courses'),
            'ticket_id'        => $ticket_id,
            'has_designated'   => true,
            'designated_name'  => $name,
            'designated_email' => $email,
            'effective_name'   => $name,
            'effective_email'  => $email,
            'qr_regenerated'   => $qr_regenerated,
            'email_sent'       => $email_sent,
            'warnings'         => $warnings,
        ]);
    }

    /**
     * Show admin notices
     */
    public static function show_admin_notices() {
        if (isset($_GET['email_sent'])) {
            echo '<div class="notice notice-success is-dismissible">';
            echo '<p>' . __('Ticket email sent successfully!', 'gps-courses') . '</p>';
            echo '</div>';
        }

        if (isset($_GET['email_failed'])) {
            echo '<div class="notice notice-error is-dismissible">';
            echo '<p>' . __('Failed to send ticket email. Check error logs for details.', 'gps-courses') . '</p>';
            echo '</div>';
        }
    }

    /**
     * Query purchased tickets, optionally filtered by event.
     * Shared by the list view and the CSV export so both stay in sync.
     */
    public static function get_tickets($event_filter = 0) {
        global $wpdb;

        $query = "SELECT t.*,
                         p.post_title as event_title,
                         tt.post_title as ticket_type,
                         u.display_name, u.user_email,
                         po.post_status as order_status
                  FROM {$wpdb->prefix}gps_tickets t
                  INNER JOIN {$wpdb->posts} p ON t.event_id = p.ID
                  LEFT JOIN {$wpdb->posts} tt ON t.ticket_type_id = tt.ID
                  LEFT JOIN {$wpdb->users} u ON t.user_id = u.ID
                  LEFT JOIN {$wpdb->posts} po ON t.order_id = po.ID";

        $where_clauses = [];

        if ($event_filter) {
            $where_clauses[] = $wpdb->prepare("t.event_id = %d", $event_filter);
        }

        if (!empty($where_clauses)) {
            $query .= " WHERE " . implode(" AND ", $where_clauses);
        }

        $query .= " ORDER BY t.created_at DESC";

        return $wpdb->get_results($query);
    }

    /**
     * Resolve the phone number of the effective attendee for a ticket.
     * Tries the attendee's WP account billing_phone, then falls back to the
     * WooCommerce order billing phone (the buyer). Returns '' if none found.
     */
    public static function get_attendee_phone($ticket) {
        $effective = self::get_effective_attendee($ticket);

        if (!empty($effective->user_id)) {
            $phone = get_user_meta($effective->user_id, 'billing_phone', true);
            if (!empty($phone)) {
                return $phone;
            }
        }

        if (!empty($ticket->order_id) && function_exists('wc_get_order')) {
            $order = wc_get_order($ticket->order_id);
            if ($order) {
                $phone = $order->get_billing_phone();
                if (!empty($phone)) {
                    return $phone;
                }
            }
        }

        return '';
    }

    /**
     * Handle CSV export of purchased tickets (respects the event filter).
     */
    public static function handle_export_csv() {
        if (!isset($_GET['gps_export_tickets'])) {
            return;
        }

        if (!current_user_can('manage_options')) {
            wp_die(__('You do not have permission to do this', 'gps-courses'));
        }

        if (!isset($_GET['gps_export_nonce']) || !wp_verify_nonce($_GET['gps_export_nonce'], 'gps_export_tickets')) {
            wp_die(__('Security check failed', 'gps-courses'));
        }

        $event_filter = isset($_GET['event_id']) ? (int) $_GET['event_id'] : 0;
        $tickets = self::get_tickets($event_filter);

        $filename = 'purchased-tickets-' . date('Y-m-d') . '.csv';

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $output = fopen('php://output', 'w');

        // UTF-8 BOM so Excel reads accents correctly
        fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

        fputcsv($output, [
            'Ticket Code',
            'Event',
            'Ticket Type',
            'Buyer Name',
            'Buyer Email',
            'Attendee Name',
            'Attendee Email',
            'Phone',
            'Order ID',
            'Purchase Date',
            'Status',
        ]);

        foreach ($tickets as $ticket) {
            $buyer_name    = $ticket->attendee_name ?: $ticket->display_name;
            $buyer_email   = $ticket->attendee_email ?: $ticket->user_email;
            $has_designated = !empty($ticket->designated_attendee_name);
            $attendee_name  = $has_designated ? $ticket->designated_attendee_name : $buyer_name;
            $attendee_email = $has_designated ? $ticket->designated_attendee_email : $buyer_email;
            $phone          = self::get_attendee_phone($ticket);

            $order = function_exists('wc_get_order') ? wc_get_order($ticket->order_id) : false;
            $order_status = $order ? $order->get_status() : 'unknown';
            $status = ($ticket->status === 'used') ? 'Used' : ucfirst($order_status);

            fputcsv($output, [
                $ticket->ticket_code,
                $ticket->event_title,
                $ticket->ticket_type ?: '',
                $buyer_name,
                $buyer_email,
                $attendee_name,
                $attendee_email,
                $phone,
                $ticket->order_id ? '#' . $ticket->order_id : '',
                date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($ticket->created_at)),
                $status,
            ]);
        }

        fclose($output);
        exit;
    }

    /** Rows per page on the Purchased Tickets list. */
    const PER_PAGE = 25;

    /**
     * SQL that is true when a ticket counts as checked in: marked used, or it
     * has a row in gps_attendance (what Attendance::check_in() writes).
     */
    protected static function checked_in_sql() {
        global $wpdb;
        return "(t.status = 'used' OR EXISTS (SELECT 1 FROM {$wpdb->prefix}gps_attendance a WHERE a.ticket_id = t.id))";
    }

    /** FROM + JOINs of the list, same tables as get_tickets(). */
    protected static function list_from_sql() {
        global $wpdb;
        return "FROM {$wpdb->prefix}gps_tickets t
                  INNER JOIN {$wpdb->posts} p ON t.event_id = p.ID
                  LEFT JOIN {$wpdb->posts} tt ON t.ticket_type_id = tt.ID
                  LEFT JOIN {$wpdb->users} u ON t.user_id = u.ID";
    }

    /**
     * WHERE clauses for the list: course, status (valid / used / cancelled)
     * and a search over attendee, buyer, phone, ticket code and order id.
     */
    protected static function list_where($event_filter, $status = '', $search = '') {
        global $wpdb;
        $where = [];

        if ($event_filter) {
            $where[] = $wpdb->prepare('t.event_id = %d', $event_filter);
        }

        $checked = self::checked_in_sql();
        if ('valid' === $status) {
            $where[] = "(t.status = 'valid' AND NOT $checked)";
        } elseif ('used' === $status) {
            $where[] = "(t.status <> 'cancelled' AND $checked)";
        } elseif ('cancelled' === $status) {
            $where[] = "t.status = 'cancelled'";
        }

        if ('' !== $search) {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $or   = [];
            foreach (['t.attendee_name', 't.attendee_email', 't.designated_attendee_name', 't.designated_attendee_email', 't.ticket_code', 'u.display_name', 'u.user_email'] as $col) {
                $or[] = $wpdb->prepare("$col LIKE %s", $like);
            }
            $or[] = $wpdb->prepare(
                "EXISTS (SELECT 1 FROM {$wpdb->usermeta} um WHERE um.meta_key = 'billing_phone' AND um.user_id IN (t.user_id, t.designated_attendee_id) AND um.user_id > 0 AND um.meta_value LIKE %s)",
                $like
            );
            // Designated attendee whose account is not linked on the ticket yet
            $or[] = $wpdb->prepare(
                "EXISTS (SELECT 1 FROM {$wpdb->users} du INNER JOIN {$wpdb->usermeta} dm ON dm.user_id = du.ID AND dm.meta_key = 'billing_phone'
                         WHERE t.designated_attendee_email IS NOT NULL AND t.designated_attendee_email <> ''
                         AND du.user_email = t.designated_attendee_email AND dm.meta_value LIKE %s)",
                $like
            );
            if (self::hpos_enabled()) {
                $or[] = $wpdb->prepare(
                    "EXISTS (SELECT 1 FROM {$wpdb->prefix}wc_order_addresses oa WHERE oa.order_id = t.order_id AND oa.address_type = 'billing' AND oa.phone LIKE %s)",
                    $like
                );
            } else {
                $or[] = $wpdb->prepare(
                    "EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = t.order_id AND pm.meta_key = '_billing_phone' AND pm.meta_value LIKE %s)",
                    $like
                );
            }
            $order_no = ltrim($search, '#');
            if ('' !== $order_no && ctype_digit($order_no)) {
                $or[] = $wpdb->prepare('t.order_id = %d', (int) $order_no);
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }

        return $where;
    }

    /** WooCommerce stores orders in its own tables (HPOS). */
    protected static function hpos_enabled() {
        return class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    }

    /**
     * One page of the list plus the total that matches the filters.
     *
     * @return array ['rows' => object[], 'total' => int]
     */
    public static function list_page($event_filter, $status, $search, $paged) {
        global $wpdb;
        $where = self::list_where($event_filter, $status, $search);
        $sql_w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $from  = self::list_from_sql();

        $total = (int) $wpdb->get_var("SELECT COUNT(*) $from $sql_w");
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT t.*,
                    p.post_title as event_title,
                    tt.post_title as ticket_type,
                    u.display_name, u.user_email,
                    " . self::checked_in_sql() . " as gps_checked_in
             $from $sql_w
             ORDER BY t.created_at DESC, t.id DESC
             LIMIT %d OFFSET %d",
            self::PER_PAGE,
            max(0, ($paged - 1) * self::PER_PAGE)
        ));

        return ['rows' => $rows ?: [], 'total' => $total];
    }

    /**
     * Key figures for a course (or every course): sold (valid + used),
     * attendee other than the buyer, checked in, cancelled.
     */
    public static function list_kpis($event_filter) {
        global $wpdb;
        $where = self::list_where($event_filter);
        $sql_w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $from  = self::list_from_sql();

        $row = $wpdb->get_row(
            "SELECT SUM(t.status IN ('valid','used')) as sold,
                    SUM(t.status <> 'cancelled' AND " . self::checked_in_sql() . ") as checked_in,
                    SUM(t.status = 'cancelled') as cancelled
             $from $sql_w"
        );

        // Only tickets with a designation can have someone else as attendee
        $designated = $wpdb->get_results(
            "SELECT t.*, u.display_name, u.user_email
             $from " . ($sql_w ? $sql_w . ' AND ' : ' WHERE ') . "t.status <> 'cancelled'
             AND ((t.designated_attendee_email IS NOT NULL AND t.designated_attendee_email <> '')
               OR (t.designated_attendee_name IS NOT NULL AND t.designated_attendee_name <> ''))"
        );
        $other = 0;
        foreach ((array) $designated as $ticket) {
            if (self::attendee_differs($ticket, self::row_attendee($ticket))) {
                $other++;
            }
        }

        return [
            'sold'       => $row ? (int) $row->sold : 0,
            'other'      => $other,
            'checked_in' => $row ? (int) $row->checked_in : 0,
            'cancelled'  => $row ? (int) $row->cancelled : 0,
        ];
    }

    /** Buyer name and email as the list has always shown them. */
    protected static function buyer_of($ticket) {
        return [
            'name'  => $ticket->attendee_name ?: (isset($ticket->display_name) ? (string) $ticket->display_name : ''),
            'email' => $ticket->attendee_email ?: (isset($ticket->user_email) ? (string) $ticket->user_email : ''),
        ];
    }

    /**
     * Effective attendee name and email from the row alone (designated, else
     * buyer), same rule as get_effective_attendee() but with no account lookup
     * and no write, so rendering the list never touches the database.
     */
    protected static function row_attendee($ticket) {
        return (object) [
            'name'  => !empty($ticket->designated_attendee_name) ? $ticket->designated_attendee_name : $ticket->attendee_name,
            'email' => !empty($ticket->designated_attendee_email) ? $ticket->designated_attendee_email : $ticket->attendee_email,
        ];
    }

    /**
     * Phone for the list, same order as get_attendee_phone() (attendee account
     * billing phone, then the order's) but read-only: the designated account is
     * looked up by email without storing its id on the ticket.
     */
    protected static function row_phone($ticket, $order) {
        $user_id = 0;
        if (!empty($ticket->designated_attendee_id)) {
            $user_id = (int) $ticket->designated_attendee_id;
        } elseif (!empty($ticket->designated_attendee_email)) {
            $user = get_user_by('email', $ticket->designated_attendee_email);
            $user_id = $user ? (int) $user->ID : 0;
        } else {
            $user_id = (int) $ticket->user_id;
        }
        if ($user_id) {
            $phone = get_user_meta($user_id, 'billing_phone', true);
            if (!empty($phone)) {
                return $phone;
            }
        }
        return $order ? (string) $order->get_billing_phone() : '';
    }

    /** The effective attendee is someone other than the buyer. */
    protected static function attendee_differs($ticket, $effective) {
        if (empty($ticket->designated_attendee_name) && empty($ticket->designated_attendee_email)) {
            return false;
        }
        $buyer = self::buyer_of($ticket);
        $a = strtolower(trim((string) $effective->email));
        $b = strtolower(trim((string) $buyer['email']));
        if ('' !== $a || '' !== $b) {
            return $a !== $b;
        }
        return 0 !== strcasecmp(trim((string) $effective->name), trim((string) $buyer['name']));
    }

    /** List URL with the given filters (empty values dropped). */
    protected static function list_url(array $args = []) {
        $args = array_filter(array_merge(['page' => 'gps-purchased-tickets'], $args), function ($v) {
            return '' !== $v && null !== $v && 0 !== $v && false !== $v;
        });
        return add_query_arg($args, admin_url('admin.php'));
    }

    /**
     * Render tickets page
     */
    public static function render_tickets_page() {
        $event_filter = isset($_GET['event_id']) ? (int) $_GET['event_id'] : 0;
        $status       = isset($_GET['ticket_status']) ? sanitize_key(wp_unslash($_GET['ticket_status'])) : '';
        if (!in_array($status, ['valid', 'used', 'cancelled'], true)) {
            $status = '';
        }
        $search = isset($_GET['search']) ? trim(sanitize_text_field(wp_unslash($_GET['search']))) : '';
        $paged  = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $page  = self::list_page($event_filter, $status, $search, $paged);
        $pages = max(1, (int) ceil($page['total'] / self::PER_PAGE));
        if ($paged > $pages) {
            $paged = $pages;
            $page  = self::list_page($event_filter, $status, $search, $paged);
        }
        $tickets = $page['rows'];
        $kpis    = self::list_kpis($event_filter);
        $filters = ['event_id' => $event_filter, 'ticket_status' => $status, 'search' => $search];
        $filtered = '' !== $status || '' !== $search;

        $events = Editions::picker_posts(get_posts([
            'post_type' => 'gps_event',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'orderby' => 'title',
            'order' => 'ASC',
            Editions::QUERY_VAR => true, // editions instead of a course that has them
        ]), $event_filter);

        $export_url = add_query_arg([
            'page'                => 'gps-purchased-tickets',
            'event_id'            => $event_filter ?: false,
            'gps_export_tickets'  => 1,
            'gps_export_nonce'    => wp_create_nonce('gps_export_tickets'),
        ], admin_url('admin.php'));

        $scope = $event_filter ? __('for this course', 'gps-courses') : __('across all courses', 'gps-courses');
        $cards = [
            ['label' => __('Tickets sold', 'gps-courses'), 'value' => $kpis['sold'], 'sub' => $scope],
            ['label' => __('Attendee assigned', 'gps-courses'), 'value' => $kpis['other'], 'sub' => __('someone other than the buyer', 'gps-courses')],
            ['label' => __('Checked in', 'gps-courses'), 'value' => $kpis['checked_in'], 'sub' => __('on the course days', 'gps-courses')],
            ['label' => __('Cancelled', 'gps-courses'), 'value' => $kpis['cancelled'], 'sub' => __('not counted as sold', 'gps-courses')],
        ];
        $statuses = [
            ''          => __('Any', 'gps-courses'),
            'valid'     => __('Valid', 'gps-courses'),
            'used'      => __('Checked in', 'gps-courses'),
            'cancelled' => __('Cancelled', 'gps-courses'),
        ];
        $order_labels = [
            'processing' => __('Processing', 'gps-courses'),
            'pending'    => __('Pending payment', 'gps-courses'),
            'on-hold'    => __('On hold', 'gps-courses'),
            'cancelled'  => __('Cancelled', 'gps-courses'),
            'refunded'   => __('Refunded', 'gps-courses'),
            'failed'     => __('Failed', 'gps-courses'),
        ];
        $first = $page['total'] ? (($paged - 1) * self::PER_PAGE) + 1 : 0;
        $last  = min($page['total'], $paged * self::PER_PAGE);
        $datetime_format = get_option('date_format') . ' ' . get_option('time_format');
        ?>
        <div class="wrap gps-pt-wrap">
            <div id="gps-settings" class="gps-pt">
                <header class="gps-pt-header">
                    <div class="gps-pt-header__text">
                        <h1 class="gps-set-h1"><?php esc_html_e('Purchased tickets', 'gps-courses'); ?></h1>
                        <p class="gps-pt-lead"><?php esc_html_e('Every seat sold. Resend a ticket, change who attends, or open the QR code.', 'gps-courses'); ?></p>
                    </div>
                    <a href="<?php echo esc_url($export_url); ?>" class="gps-set-btn gps-set-btn--secondary gps-pt-btn"><?php esc_html_e('Export CSV', 'gps-courses'); ?></a>
                </header>
                <hr class="wp-header-end">

                <div class="gps-pt-flash" role="status" aria-live="polite" hidden></div>

                <section class="gps-pt-kpis" aria-label="<?php esc_attr_e('Key figures', 'gps-courses'); ?>">
                    <?php foreach ($cards as $card) : ?>
                        <div class="gps-pt-kpi">
                            <span class="gps-pt-kpi__label"><?php echo esc_html($card['label']); ?></span>
                            <span class="gps-pt-kpi__value"><?php echo esc_html(number_format_i18n($card['value'])); ?></span>
                            <span class="gps-pt-kpi__sub"><?php echo esc_html($card['sub']); ?></span>
                        </div>
                    <?php endforeach; ?>
                </section>

                <section class="gps-set-card gps-pt-card" aria-labelledby="gps-pt-h">
                    <h2 id="gps-pt-h" class="screen-reader-text"><?php esc_html_e('Tickets', 'gps-courses'); ?></h2>

                    <form class="gps-pt-filters" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" role="search" aria-label="<?php esc_attr_e('Filter tickets', 'gps-courses'); ?>">
                        <input type="hidden" name="page" value="gps-purchased-tickets">
                        <div class="gps-set-field gps-pt-filters__course">
                            <label for="gps-pt-f-course"><?php esc_html_e('Course', 'gps-courses'); ?></label>
                            <select name="event_id" id="gps-pt-f-course" data-gps-autosubmit>
                                <option value=""><?php esc_html_e('All courses', 'gps-courses'); ?></option>
                                <?php foreach ($events as $event) : ?>
                                    <option value="<?php echo (int) $event->ID; ?>" <?php selected($event_filter, $event->ID); ?>><?php echo esc_html(Editions::label($event)); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="gps-set-field">
                            <label for="gps-pt-f-status"><?php esc_html_e('Status', 'gps-courses'); ?></label>
                            <select name="ticket_status" id="gps-pt-f-status" data-gps-autosubmit>
                                <?php foreach ($statuses as $value => $label) : ?>
                                    <option value="<?php echo esc_attr($value); ?>" <?php selected($status, $value); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="gps-set-field gps-pt-filters__search">
                            <label for="gps-pt-f-search"><?php esc_html_e('Search', 'gps-courses'); ?></label>
                            <input type="search" name="search" id="gps-pt-f-search" value="<?php echo esc_attr($search); ?>" placeholder="<?php esc_attr_e('Name, email, phone, ticket code or order #', 'gps-courses'); ?>">
                        </div>
                        <div class="gps-pt-filters__actions">
                            <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-pt-btn"><?php esc_html_e('Filter', 'gps-courses'); ?></button>
                            <?php if ($filtered) : ?>
                                <a class="gps-pt-linkbtn" href="<?php echo esc_url(self::list_url(['event_id' => $event_filter])); ?>"><?php esc_html_e('Reset', 'gps-courses'); ?></a>
                            <?php endif; ?>
                        </div>
                    </form>

                    <div class="gps-pt-scroll" tabindex="0" role="region" aria-labelledby="gps-pt-h">
                        <table class="gps-pt-table">
                            <thead>
                                <tr>
                                    <th scope="col"><?php esc_html_e('Attendee', 'gps-courses'); ?></th>
                                    <th scope="col"><?php esc_html_e('Ticket', 'gps-courses'); ?></th>
                                    <th scope="col"><?php esc_html_e('Order', 'gps-courses'); ?></th>
                                    <th scope="col"><?php esc_html_e('Status', 'gps-courses'); ?></th>
                                    <th scope="col" class="gps-pt-col-actions"><?php esc_html_e('Actions', 'gps-courses'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($tickets)) : ?>
                                <tr>
                                    <td colspan="5" class="gps-pt-empty">
                                        <strong><?php echo $filtered ? esc_html__('No tickets match these filters.', 'gps-courses') : esc_html__('No tickets found.', 'gps-courses'); ?></strong>
                                        <?php if ($filtered) : ?>
                                            <a href="<?php echo esc_url(self::list_url(['event_id' => $event_filter])); ?>"><?php esc_html_e('Clear status and search', 'gps-courses'); ?></a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php else : ?>
                                <?php foreach ($tickets as $ticket) :
                                    $buyer          = self::buyer_of($ticket);
                                    $buyer_name     = $buyer['name'];
                                    $buyer_email    = $buyer['email'];
                                    $has_designated = !empty($ticket->designated_attendee_name);
                                    $effective      = self::row_attendee($ticket);
                                    $differs        = self::attendee_differs($ticket, $effective);
                                    $order          = ($ticket->order_id && function_exists('wc_get_order')) ? wc_get_order($ticket->order_id) : false;
                                    if (!($order instanceof \WC_Order)) {
                                        $order = false;
                                    }
                                    $phone          = self::row_phone($ticket, $order);
                                    $order_url      = $order ? $order->get_edit_order_url() : '';
                                    $order_status   = $order ? $order->get_status() : '';
                                    $ticket_type    = $ticket->ticket_type ?: __('Ticket', 'gps-courses');

                                    if ('cancelled' === $ticket->status) {
                                        $pill = ['is-bad', __('Cancelled', 'gps-courses')];
                                    } elseif (!empty($ticket->gps_checked_in)) {
                                        $pill = ['is-ok', __('Checked in', 'gps-courses')];
                                    } else {
                                        $pill = ['is-info', __('Valid', 'gps-courses')];
                                    }
                                ?>
                                <tr data-ticket-id="<?php echo (int) $ticket->id; ?>">
                                    <td class="gps-pt-attendee gps-attendee-cell">
                                        <span class="gps-pt-name gps-attendee-name"><?php echo esc_html($effective->name ?: '—'); ?></span>
                                        <span class="gps-pt-sub gps-pt-contact">
                                            <span class="gps-attendee-email"><?php echo esc_html($effective->email); ?></span><?php if ($phone) : ?><span class="gps-pt-phone"> · <a href="tel:<?php echo esc_attr(preg_replace('/[^0-9+]/', '', $phone)); ?>"><?php echo esc_html($phone); ?></a></span><?php endif; ?>
                                        </span>
                                        <span class="gps-pt-boughtby"<?php echo $differs ? '' : ' hidden'; ?>><?php
                                            /* translators: %s: buyer name */
                                            echo esc_html(sprintf(__('Bought by %s', 'gps-courses'), $buyer_name ?: $buyer_email));
                                        ?></span>
                                    </td>
                                    <td>
                                        <span class="gps-pt-strong"><?php echo esc_html($ticket_type); ?></span>
                                        <span class="gps-pt-sub gps-pt-code"><?php echo esc_html($ticket->ticket_code); ?></span>
                                    </td>
                                    <td>
                                        <?php if ($ticket->order_id && $order_url) : ?>
                                            <a class="gps-pt-strong" href="<?php echo esc_url($order_url); ?>">#<?php echo (int) $ticket->order_id; ?></a>
                                        <?php elseif ($ticket->order_id) : ?>
                                            <span class="gps-pt-strong">#<?php echo (int) $ticket->order_id; ?></span>
                                        <?php else : ?>
                                            <span class="gps-pt-strong">—</span>
                                        <?php endif; ?>
                                        <span class="gps-pt-sub"><?php echo esc_html(date_i18n($datetime_format, strtotime($ticket->created_at))); ?></span>
                                    </td>
                                    <td>
                                        <span class="gps-pt-pill <?php echo esc_attr($pill[0]); ?>"><?php echo esc_html($pill[1]); ?></span>
                                        <?php if ($order_status && 'completed' !== $order_status) : ?>
                                            <span class="gps-pt-sub gps-pt-orderstatus"><?php
                                                /* translators: %s: WooCommerce order status */
                                                echo esc_html(sprintf(__('Order: %s', 'gps-courses'), isset($order_labels[$order_status]) ? $order_labels[$order_status] : ucfirst($order_status)));
                                            ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="gps-pt-col-actions">
                                        <div class="gps-pt-actions">
                                            <button type="button" class="gps-pt-action gps-assign-attendee-btn" aria-haspopup="dialog"
                                                    data-ticket-id="<?php echo (int) $ticket->id; ?>"
                                                    data-ticket-label="<?php echo esc_attr($ticket_type . ' · ' . $ticket->ticket_code); ?>"
                                                    data-buyer-name="<?php echo esc_attr($buyer_name); ?>"
                                                    data-buyer-email="<?php echo esc_attr($buyer_email); ?>"
                                                    data-designated-name="<?php echo esc_attr($ticket->designated_attendee_name ?? ''); ?>"
                                                    data-designated-email="<?php echo esc_attr($ticket->designated_attendee_email ?? ''); ?>"
                                                    data-has-designated="<?php echo $has_designated ? '1' : '0'; ?>"><?php esc_html_e('Change attendee', 'gps-courses'); ?><span class="screen-reader-text"> — <?php echo esc_html($ticket->ticket_code); ?></span></button>

                                            <form method="post" class="gps-pt-resend" data-gps-confirm="<?php esc_attr_e('Send ticket email to this customer?', 'gps-courses'); ?>">
                                                <input type="hidden" name="gps_resend_email" value="<?php echo (int) $ticket->id; ?>">
                                                <?php wp_nonce_field('gps_resend_email_' . $ticket->id, 'gps_resend_nonce'); ?>
                                                <button type="submit" class="gps-pt-action"><?php esc_html_e('Resend ticket', 'gps-courses'); ?><span class="screen-reader-text"> — <?php echo esc_html($ticket->ticket_code); ?></span></button>
                                            </form>

                                            <?php if (!empty($ticket->qr_code_path)) : ?>
                                                <a href="<?php echo esc_url(QRCodeGenerator::get_qr_code_url($ticket->qr_code_path)); ?>" target="_blank" rel="noopener" class="gps-pt-action"><?php esc_html_e('QR', 'gps-courses'); ?><span class="screen-reader-text"> <?php
                                                    /* translators: %s: ticket code */
                                                    echo esc_html(sprintf(__('code of %s (opens in a new tab)', 'gps-courses'), $ticket->ticket_code));
                                                ?></span></a>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <nav class="gps-pt-pager" aria-label="<?php esc_attr_e('Ticket pages', 'gps-courses'); ?>">
                        <span><?php
                            /* translators: 1: first row, 2: last row, 3: total rows */
                            echo esc_html(sprintf(__('Showing %1$s–%2$s of %3$s', 'gps-courses'), number_format_i18n($first), number_format_i18n($last), number_format_i18n($page['total'])));
                        ?></span>
                        <?php if ($pages > 1) : ?>
                            <span class="gps-pt-pager__links">
                                <?php if ($paged > 1) : ?>
                                    <a href="<?php echo esc_url(self::list_url($filters + ['paged' => $paged - 1])); ?>" rel="prev"><?php esc_html_e('Previous', 'gps-courses'); ?></a>
                                <?php endif; ?>
                                <span class="gps-pt-pager__of"><?php
                                    /* translators: 1: current page, 2: number of pages */
                                    echo esc_html(sprintf(__('Page %1$s of %2$s', 'gps-courses'), number_format_i18n($paged), number_format_i18n($pages)));
                                ?></span>
                                <?php if ($paged < $pages) : ?>
                                    <a href="<?php echo esc_url(self::list_url($filters + ['paged' => $paged + 1])); ?>" rel="next"><?php esc_html_e('Next', 'gps-courses'); ?></a>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                    </nav>
                </section>
            </div>

            <!-- Change attendee dialog -->
            <div id="gps-assign-modal" class="gps-pt-modal" hidden>
                <div class="gps-modal-overlay" data-gps-close></div>
                <div class="gps-pt-dialog" role="dialog" aria-modal="true" aria-labelledby="gps-pt-dlg-h" aria-describedby="gps-pt-dlg-sub">
                    <div class="gps-pt-dialog__head">
                        <div class="gps-pt-dialog__title">
                            <h2 id="gps-pt-dlg-h"><?php esc_html_e('Change attendee', 'gps-courses'); ?></h2>
                            <span id="gps-pt-dlg-sub" class="gps-pt-sub"></span>
                        </div>
                        <button type="button" class="gps-pt-dialog__close" data-gps-close aria-label="<?php esc_attr_e('Close', 'gps-courses'); ?>">&times;</button>
                    </div>

                    <input type="hidden" id="assign-ticket-id" value="">

                    <div class="gps-pt-dialog__error" id="gps-pt-dlg-error" role="alert" hidden></div>

                    <div class="gps-set-field gps-pt-find">
                        <label for="assign-user-search"><?php esc_html_e('Find an existing account', 'gps-courses'); ?></label>
                        <input type="search" id="assign-user-search" autocomplete="off" placeholder="<?php esc_attr_e('Name or email', 'gps-courses'); ?>"
                               role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="assign-user-results">
                        <ul id="assign-user-results" class="gps-pt-results" role="listbox" aria-label="<?php esc_attr_e('Accounts found', 'gps-courses'); ?>" hidden></ul>
                        <span class="gps-pt-sub" id="assign-user-status" aria-live="polite"></span>
                    </div>

                    <div class="gps-pt-or" aria-hidden="true"><span><?php esc_html_e('or enter their details', 'gps-courses'); ?></span></div>

                    <div class="gps-pt-dialog__grid">
                        <div class="gps-set-field">
                            <label for="assign-attendee-name"><?php esc_html_e('Full name', 'gps-courses'); ?></label>
                            <input type="text" id="assign-attendee-name" autocomplete="off" required aria-required="true">
                        </div>
                        <div class="gps-set-field">
                            <label for="assign-attendee-email"><?php esc_html_e('Email', 'gps-courses'); ?></label>
                            <input type="email" id="assign-attendee-email" autocomplete="off" required aria-required="true">
                        </div>
                    </div>

                    <div class="gps-pt-checks">
                        <label class="gps-pt-check"><input type="checkbox" id="assign-send-email" checked> <?php esc_html_e('Email the ticket and QR code to the new attendee', 'gps-courses'); ?></label>
                        <label class="gps-pt-check"><input type="checkbox" id="assign-regenerate-qr" checked> <?php esc_html_e('Make a new QR code image for this ticket', 'gps-courses'); ?></label>
                    </div>

                    <p class="gps-pt-note"><?php esc_html_e('CE credits and the certificate go to the attendee. The buyer keeps the receipt. An account is created for a new email.', 'gps-courses'); ?></p>

                    <div class="gps-pt-dialog__foot">
                        <button type="button" class="gps-pt-linkbtn gps-pt-linkbtn--danger" id="gps-clear-attendee" hidden><?php esc_html_e('Give it back to the buyer', 'gps-courses'); ?></button>
                        <div class="gps-pt-dialog__buttons">
                            <button type="button" class="gps-set-btn gps-set-btn--secondary gps-pt-btn" data-gps-close><?php esc_html_e('Cancel', 'gps-courses'); ?></button>
                            <button type="button" class="gps-set-btn gps-set-btn--primary gps-pt-btn" id="gps-save-attendee"><?php esc_html_e('Save attendee', 'gps-courses'); ?></button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }
}
