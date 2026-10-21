<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

use TCPDF;

/**
 * Certificate Generation and Management
 * Handles certificate generation for completed courses
 */
class Certificates {

    public static function init() {
        // Admin menu
        add_action('admin_menu', [__CLASS__, 'add_admin_menu']);

        // AJAX handlers
        add_action('wp_ajax_gps_generate_certificate', [__CLASS__, 'ajax_generate_certificate']);
        add_action('wp_ajax_gps_regenerate_certificate', [__CLASS__, 'ajax_regenerate_certificate']);
        add_action('wp_ajax_gps_send_certificate', [__CLASS__, 'ajax_send_certificate']);
        add_action('wp_ajax_gps_get_event_attendees', [__CLASS__, 'ajax_get_event_attendees']);
        add_action('wp_ajax_gps_bulk_send_certificates', [__CLASS__, 'ajax_bulk_send_certificates']);
        add_action('wp_ajax_gps_bulk_regenerate_certificates', [__CLASS__, 'ajax_bulk_regenerate_certificates']);
        add_action('wp_ajax_gps_preview_certificate', [__CLASS__, 'ajax_preview_certificate']);

        // Enqueue scripts
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_scripts']);

        // Handle certificate downloads
        add_action('template_redirect', [__CLASS__, 'handle_download']);
    }

    /**
     * Add admin menu
     */
    public static function add_admin_menu() {
        add_submenu_page(
            'gps-dashboard',
            __('Course Certificates', 'gps-courses'),
            __('Certificates', 'gps-courses'),
            'manage_options',
            'gps-certificates',
            [__CLASS__, 'render_certificates_page']
        );
    }

    /**
     * Enqueue scripts
     */
    public static function enqueue_scripts($hook) {
        if ($hook !== 'gps-courses_page_gps-certificates') {
            return;
        }

        wp_enqueue_script(
            'gps-certificates',
            GPSC_URL . 'assets/js/admin-certificates.js',
            ['jquery'],
            GPSC_VERSION,
            true
        );

        wp_enqueue_style(
            'gps-certificates',
            GPSC_URL . 'assets/css/admin-certificates.css',
            [],
            GPSC_VERSION
        );

        wp_localize_script('gps-certificates', 'gpsCertificates', [
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('gps_certificates_nonce'),
            'i18n' => [
                'generating' => __('Generating certificate...', 'gps-courses'),
                'sending' => __('Sending certificate...', 'gps-courses'),
                'success' => __('Certificate sent successfully!', 'gps-courses'),
                'error' => __('An error occurred. Please try again.', 'gps-courses'),
                'confirm_bulk' => __('Send certificates to {count} attendees?', 'gps-courses'),
                'loading' => __('Loading...', 'gps-courses'),
                'select_event' => __('Please select a course first.', 'gps-courses'),
            ],
        ]);
    }

    /**
     * Render certificates page
     */
    public static function render_certificates_page() {
        // Get all events
        $events = Editions::picker_posts(get_posts([
            'post_type' => 'gps_event',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'orderby' => 'meta_value',
            'meta_key' => '_gps_start_date',
            'order' => 'DESC',
            Editions::QUERY_VAR => true, // editions instead of a course that has them
        ]));

        ?>
        <div class="wrap" id="gps-certificates-page">
            <h1><?php _e('Course Certificates', 'gps-courses'); ?></h1>

            <!-- Event Selector Section -->
            <div class="event-selector-section">
                <label for="event-selector"><?php _e('Select Course:', 'gps-courses'); ?></label>
                <select id="event-selector">
                    <option value=""><?php _e('— Select Course —', 'gps-courses'); ?></option>
                    <?php foreach ($events as $event): ?>
                        <?php
                        $start_date = get_post_meta($event->ID, '_gps_start_date', true);
                        $date_label = $start_date ? ' - ' . date_i18n('M j, Y', strtotime($start_date)) : '';
                        ?>
                        <option value="<?php echo esc_attr($event->ID); ?>">
                            <?php echo esc_html(Editions::label($event) . $date_label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Statistics Section -->
            <div class="certificate-stats">
                <div class="stat-card total">
                    <span class="stat-value" id="stat-total">0</span>
                    <span class="stat-label"><?php _e('Total Attendees', 'gps-courses'); ?></span>
                </div>
                <div class="stat-card sent">
                    <span class="stat-value" id="stat-sent">0</span>
                    <span class="stat-label"><?php _e('Certificates Sent', 'gps-courses'); ?></span>
                </div>
                <div class="stat-card pending">
                    <span class="stat-value" id="stat-pending">0</span>
                    <span class="stat-label"><?php _e('Pending', 'gps-courses'); ?></span>
                </div>
            </div>

            <!-- Loading Indicator -->
            <div id="loading-indicator" style="display: none;">
                <?php _e('Loading attendees...', 'gps-courses'); ?>
            </div>

            <!-- Attendees Section -->
            <div class="attendees-section">
                <div class="attendees-section-header">
                    <h2><?php _e('Checked-in Attendees', 'gps-courses'); ?></h2>
                </div>

                <div id="bulk-actions" class="bulk-actions" style="display: none;">
                    <label>
                        <input type="checkbox" id="select-all-attendees">
                        <?php _e('Select All', 'gps-courses'); ?>
                    </label>
                    <button type="button" id="bulk-regenerate-certificates" class="button" disabled>
                        <?php _e('Regenerate Selected', 'gps-courses'); ?>
                    </button>
                    <button type="button" id="bulk-send-certificates" class="button button-primary" disabled>
                        <?php _e('Send Selected Certificates', 'gps-courses'); ?>
                    </button>
                </div>

                <table id="attendees-table">
                    <thead>
                        <tr>
                            <th></th>
                            <th><?php _e('Name', 'gps-courses'); ?></th>
                            <th><?php _e('Email', 'gps-courses'); ?></th>
                            <th><?php _e('Ticket Code', 'gps-courses'); ?></th>
                            <th><?php _e('Status', 'gps-courses'); ?></th>
                            <th><?php _e('Actions', 'gps-courses'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td colspan="6" class="no-attendees">
                                <?php _e('Please select a course to view attendees.', 'gps-courses'); ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
    }

    /**
     * AJAX: Get event attendees
     */
    public static function ajax_get_event_attendees() {
        check_ajax_referer('gps_certificates_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $event_id = isset($_POST['event_id']) ? (int) $_POST['event_id'] : 0;

        if (empty($event_id)) {
            wp_send_json_error(['message' => __('Invalid course', 'gps-courses')]);
        }

        global $wpdb;

        // Get all attendees who checked in to this event
        $attendees = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT
                t.id as ticket_id,
                t.ticket_code,
                COALESCE(t.designated_attendee_name, t.attendee_name) as user_name,
                COALESCE(t.designated_attendee_email, t.attendee_email) as user_email,
                COALESCE(NULLIF(t.designated_attendee_id, 0), t.user_id) as user_id,
                a.checked_in_at,
                c.certificate_path,
                c.certificate_url,
                c.certificate_sent_at
            FROM {$wpdb->prefix}gps_tickets t
            INNER JOIN {$wpdb->prefix}gps_attendance a ON t.id = a.ticket_id
            LEFT JOIN {$wpdb->prefix}gps_certificates c ON c.ticket_id = t.id
            WHERE t.event_id = %d
            ORDER BY COALESCE(t.designated_attendee_name, t.attendee_name) ASC",
            $event_id
        ));

        wp_send_json_success($attendees);
    }

    /**
     * AJAX: Generate certificate
     */
    public static function ajax_generate_certificate() {
        check_ajax_referer('gps_certificates_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $ticket_id = isset($_POST['ticket_id']) ? (int) $_POST['ticket_id'] : 0;

        if (empty($ticket_id)) {
            wp_send_json_error(['message' => __('Invalid ticket', 'gps-courses')]);
        }

        // Generate certificate
        $result = self::generate_certificate($ticket_id);

        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }

    /**
     * AJAX: Regenerate certificate
     */
    public static function ajax_regenerate_certificate() {
        check_ajax_referer('gps_certificates_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $ticket_id = isset($_POST['ticket_id']) ? (int) $_POST['ticket_id'] : 0;

        if (empty($ticket_id)) {
            wp_send_json_error(['message' => __('Invalid ticket', 'gps-courses')]);
        }

        // Regenerate certificate
        $result = self::generate_certificate($ticket_id, true);

        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }

    /**
     * AJAX: Send certificate
     */
    public static function ajax_send_certificate() {
        check_ajax_referer('gps_certificates_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $ticket_id = isset($_POST['ticket_id']) ? (int) $_POST['ticket_id'] : 0;

        if (empty($ticket_id)) {
            wp_send_json_error(['message' => __('Invalid ticket', 'gps-courses')]);
        }

        // Send certificate
        $result = self::send_certificate($ticket_id);

        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }

    /**
     * AJAX: Bulk send certificates
     */
    public static function ajax_bulk_send_certificates() {
        check_ajax_referer('gps_certificates_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $ticket_ids = isset($_POST['ticket_ids']) ? $_POST['ticket_ids'] : [];

        if (empty($ticket_ids) || !is_array($ticket_ids)) {
            wp_send_json_error(['message' => __('No tickets selected', 'gps-courses')]);
        }

        $results = [
            'success' => [],
            'errors' => [],
        ];

        foreach ($ticket_ids as $ticket_id) {
            $result = self::send_certificate((int) $ticket_id);
            if ($result['success']) {
                $results['success'][] = (int) $ticket_id;
            } else {
                $results['errors'][] = $result['message'];
            }
        }

        wp_send_json_success($results);
    }

    /**
     * AJAX: Bulk regenerate certificates
     */
    public static function ajax_bulk_regenerate_certificates() {
        check_ajax_referer('gps_certificates_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $ticket_ids = isset($_POST['ticket_ids']) ? $_POST['ticket_ids'] : [];

        if (empty($ticket_ids) || !is_array($ticket_ids)) {
            wp_send_json_error(['message' => __('No tickets selected', 'gps-courses')]);
        }

        $results = [
            'success' => [],
            'errors' => [],
        ];

        foreach ($ticket_ids as $ticket_id) {
            $result = self::generate_certificate((int) $ticket_id, true);
            if ($result['success']) {
                $results['success'][] = (int) $ticket_id;
            } else {
                $results['errors'][] = $result['message'];
            }
        }

        wp_send_json_success($results);
    }

    /**
     * Generate certificate PDF
     */
    public static function generate_certificate($ticket_id, $regenerate = false) {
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

        // Refunded / cancelled order: no certificate, and no credits back
        if ('cancelled' === $ticket->status) {
            return [
                'success' => false,
                'message' => __('Ticket is cancelled (refunded or cancelled order)', 'gps-courses'),
            ];
        }

        // Check if attended
        $attendance = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_attendance WHERE ticket_id = %d",
            $ticket_id
        ));

        if (!$attendance) {
            return [
                'success' => false,
                'message' => __('Attendee did not check in', 'gps-courses'),
            ];
        }

        // If regenerating, delete old certificate file
        if ($regenerate) {
            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}gps_certificates WHERE ticket_id = %d",
                $ticket_id
            ));

            if ($existing && !empty($existing->certificate_path) && file_exists($existing->certificate_path)) {
                @unlink($existing->certificate_path);
            }
        }

        // Get event details
        $event = get_post($ticket->event_id);
        $start_date = get_post_meta($ticket->event_id, '_gps_start_date', true);
        $end_date = get_post_meta($ticket->event_id, '_gps_end_date', true);
        $venue = get_post_meta($ticket->event_id, '_gps_venue', true);
        $instructor = get_post_meta($ticket->event_id, '_gps_instructor', true);
        $ce_credits = get_post_meta($ticket->event_id, '_gps_ce_credits', true);

        // Create certificate directory if it doesn't exist
        $upload_dir = wp_upload_dir();
        $cert_dir = $upload_dir['basedir'] . '/gps-certificates';
        if (!file_exists($cert_dir)) {
            wp_mkdir_p($cert_dir);
        }

        // Generate certificate filename
        $cert_filename = 'certificate-' . $ticket_id . '-' . time() . '.pdf';
        $cert_path = $cert_dir . '/' . $cert_filename;
        $cert_url = $upload_dir['baseurl'] . '/gps-certificates/' . $cert_filename;

        // Create PDF
        $pdf = new TCPDF('L', 'mm', 'LETTER', true, 'UTF-8', false);

        // Set document information
        $pdf->SetCreator('GPS Dental Training');
        $pdf->SetAuthor('GPS Dental Training');
        $pdf->SetTitle('Certificate of Completion');

        // Remove default header/footer
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);

        // Set margins
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);

        // Add a page
        $pdf->AddPage();

        // Resolve effective attendee (designated or buyer)
        $effective = Tickets_Admin::get_effective_attendee($ticket);

        // Render certificate content
        self::render_certificate_content($pdf, [
            'attendee_name' => ucwords(strtolower($effective->name), " \t\r\n\f\v-"),
            'event_title' => $event->post_title,
            'event_date' => self::format_event_date_range($start_date, $end_date),
            'venue' => $venue,
            'instructor' => $instructor ?: 'Carlos Castro DDS, FACP',
            'ce_credits' => $ce_credits ? floatval($ce_credits) : 0,
            'certificate_code' => $ticket->ticket_code,
        ]);

        // Output PDF to file
        $pdf->Output($cert_path, 'F');

        // Save or update certificate record
        if ($regenerate) {
            $wpdb->update(
                $wpdb->prefix . 'gps_certificates',
                [
                    'certificate_path' => $cert_path,
                    'certificate_url' => $cert_url,
                    'generated_at' => current_time('mysql'),
                ],
                ['ticket_id' => $ticket_id],
                ['%s', '%s', '%s'],
                ['%d']
            );
        } else {
            $wpdb->insert(
                $wpdb->prefix . 'gps_certificates',
                [
                    'ticket_id' => $ticket_id,
                    'user_id' => $effective->user_id,
                    'event_id' => $ticket->event_id,
                    'certificate_path' => $cert_path,
                    'certificate_url' => $cert_url,
                    'generated_at' => current_time('mysql'),
                ],
                ['%d', '%d', '%d', '%s', '%s', '%s']
            );
        }

        // Award CE credits now that the certificate exists — but only once per
        // attendee/event. A regenerated certificate must not duplicate credits.
        // The credits go to the person on the ticket: a ticket assigned to someone
        // else never credits the buyer (that silently cost the attendee the credits).
        $credits_val    = (float) $ce_credits;
        $credit_user_id = Tickets_Admin::credit_user_id($ticket);
        if ($credits_val > 0 && $credit_user_id <= 0) {
            error_log(sprintf('GPS Courses: ticket #%d credits pending: designated attendee %s has no account yet.', $ticket_id, $effective->email));
        } elseif ($credits_val > 0 && !Credits::has_award($credit_user_id, $ticket->event_id)) {
            Credits::award(
                $credit_user_id,
                $ticket->event_id,
                'certificate',
                'Awarded upon certificate generation'
            );

            // Trigger the CE credits notification email
            do_action('gps_credits_awarded', $credit_user_id, $ticket->event_id, $credits_val);
            do_action('gps_credits_awarded_notification', $credit_user_id, $ticket->event_id, $credits_val);
        }

        return [
            'success' => true,
            'certificate_url' => $cert_url,
            'certificate_path' => $cert_path,
        ];
    }

    /**
     * Public entry to the course certificate layout, for other certificate
     * types (individual seminar sessions) that share the same design.
     */
    public static function render_certificate_content_static($pdf, $data) {
        self::render_certificate_content($pdf, $data);
    }

    /**
     * Render certificate content
     */
    private static function render_certificate_content($pdf, $data) {
        $w = 279; // Letter landscape width in mm
        $h = 216; // Letter landscape height in mm

        // Get settings
        $logo = Certificate_Settings::get('logo');
        $header_title = Certificate_Settings::get('header_title');
        $header_subtitle = Certificate_Settings::get('header_subtitle');
        $header_bg = Certificate_Settings::get('header_bg_color');
        $header_text_color = Certificate_Settings::get('header_text_color');
        $main_title = Certificate_Settings::get('main_title');
        $main_subtitle = Certificate_Settings::get('main_subtitle');
        $description = Certificate_Settings::get('description_text');
        $program_provider = Certificate_Settings::get('program_provider');
        $course_title_label = Certificate_Settings::get('course_title_label');
        $code_label = Certificate_Settings::get('code_label');
        $code_bg = Certificate_Settings::get('code_bg_color');
        $primary_color = Certificate_Settings::get('primary_color');
        $secondary_color = Certificate_Settings::get('secondary_color');
        $date_color = Certificate_Settings::get('date_color');
        $instructor_label = Certificate_Settings::get('instructor_label');
        $course_method_label = Certificate_Settings::get('course_method_label');
        $course_method = Certificate_Settings::get('course_method_default');
        $location_label = Certificate_Settings::get('location_label');
        $pace_text = Certificate_Settings::get('pace_text');
        $pace_logo = Certificate_Settings::get('pace_logo');
        $show_pace = Certificate_Settings::get('show_pace');
        $signature_image = Certificate_Settings::get('signature_image');
        $enable_qr_code = Certificate_Settings::get('enable_qr_code');
        $qr_code_position = Certificate_Settings::get('qr_code_position');

        // Get font sizes
        $header_title_size = Certificate_Settings::get('header_title_size');
        $header_subtitle_size = Certificate_Settings::get('header_subtitle_size');
        $main_title_size = Certificate_Settings::get('main_title_size');
        $main_subtitle_size = Certificate_Settings::get('main_subtitle_size');
        $attendee_name_size = Certificate_Settings::get('attendee_name_size');
        $event_title_size = Certificate_Settings::get('event_title_size');
        $description_size = Certificate_Settings::get('description_size');
        $date_size = Certificate_Settings::get('date_size');
        $footer_size = Certificate_Settings::get('footer_size');
        $pace_text_size = Certificate_Settings::get('pace_text_size');

        // Convert hex colors to RGB
        $header_bg_rgb = self::hex_to_rgb($header_bg);
        $header_text_rgb = self::hex_to_rgb($header_text_color);
        $code_bg_rgb = self::hex_to_rgb($code_bg);
        $primary_rgb = self::hex_to_rgb($primary_color);
        $secondary_rgb = self::hex_to_rgb($secondary_color);
        $date_rgb = self::hex_to_rgb($date_color);

        // Background
        $pdf->SetFillColor(255, 255, 255);
        $pdf->Rect(0, 0, $w, $h, 'F');

        // Outer border
        $pdf->SetLineWidth(0.5);
        $pdf->SetDrawColor(200, 200, 200);
        $pdf->RoundedRect(10, 10, $w - 20, $h - 20, 5, '1111', 'D');

        // Header Section - Reduced height from 30 to 25mm
        $pdf->SetFillColor($header_bg_rgb[0], $header_bg_rgb[1], $header_bg_rgb[2]);
        $pdf->Rect(15, 15, $w - 30, 25, 'F');

        // Logo or Header Title
        if (!empty($logo)) {
            // Convert URL to file path
            $upload_dir = \wp_upload_dir();
            $logo_path = str_replace($upload_dir['baseurl'], $upload_dir['basedir'], $logo);

            // Display logo - reduced size
            if (file_exists($logo_path)) {
                list($img_width, $img_height) = @getimagesize($logo_path);
                if ($img_width && $img_height) {
                    $logo_height = 16;
                    $logo_width = ($img_width / $img_height) * $logo_height;
                    $logo_x = ($w - $logo_width) / 2;
                    $pdf->Image($logo_path, $logo_x, 19, $logo_width, $logo_height, '', '', '', false, 300);
                }
            }
        } else {
            // Display text header
            $pdf->SetTextColor($header_text_rgb[0], $header_text_rgb[1], $header_text_rgb[2]);
            $pdf->SetFont('helvetica', 'B', $header_title_size);
            $pdf->SetXY(20, 20);
            $pdf->Cell($w - 40, 8, $header_title, 0, 1, 'C');

            $pdf->SetTextColor($secondary_rgb[0], $secondary_rgb[1], $secondary_rgb[2]);
            $pdf->SetFont('helvetica', '', $header_subtitle_size);
            $pdf->SetXY(20, 28);
            $pdf->Cell($w - 40, 6, $header_subtitle, 0, 1, 'C');
        }

        // Main Certificate Title
        $pdf->SetFont('helvetica', 'B', $main_title_size);
        $pdf->SetTextColor($primary_rgb[0], $primary_rgb[1], $primary_rgb[2]);
        $pdf->SetXY(20, 50);
        $pdf->Cell($w - 40, 10, $main_title, 0, 1, 'C');

        // OF COMPLETION Box
        $pdf->SetFont('helvetica', '', $main_subtitle_size);
        $pdf->SetTextColor($primary_rgb[0], $primary_rgb[1], $primary_rgb[2]);
        $pdf->SetXY(20, 63);
        $pdf->Cell($w - 40, 8, $main_subtitle, 0, 1, 'C');

        // Description Text
        $pdf->SetFont('helvetica', '', $description_size);
        $pdf->SetTextColor(80, 80, 80);
        $pdf->SetXY(40, 76);
        $pdf->MultiCell($w - 80, 4, $description, 0, 'C');

        // Attendee Name (Large)
        $pdf->SetFont('helvetica', 'B', $attendee_name_size);
        $pdf->SetTextColor($primary_rgb[0], $primary_rgb[1], $primary_rgb[2]);
        $pdf->SetXY(20, 90);
        $pdf->Cell($w - 40, 8, $data['attendee_name'], 0, 1, 'C');

        // Program Provider
        $pdf->SetFont('helvetica', 'B', $description_size);
        $pdf->SetTextColor(60, 60, 60);
        $pdf->SetXY(20, 101);
        $pdf->Cell($w - 40, 4, $program_provider, 0, 1, 'C');

        // Event Date
        $pdf->SetFont('helvetica', '', $date_size);
        $pdf->SetTextColor($date_rgb[0], $date_rgb[1], $date_rgb[2]);
        $pdf->SetXY(20, 107);
        $pdf->Cell($w - 40, 5, $data['event_date'], 0, 1, 'C');

        // Course Title Label
        $pdf->SetFont('helvetica', '', $footer_size);
        $pdf->SetTextColor(100, 100, 100);
        $pdf->SetXY(20, 117);
        $pdf->Cell($w - 40, 3, $course_title_label, 0, 1, 'C');

        // Event Title (Course Name)
        $pdf->SetFont('helvetica', 'B', $event_title_size);
        $pdf->SetTextColor($primary_rgb[0], $primary_rgb[1], $primary_rgb[2]);
        $pdf->SetXY(30, 123);
        $pdf->Cell($w - 60, 7, $data['event_title'], 0, 1, 'C');

        // CE Credits awarded
        $next_y = 129;
        if (!empty($data['ce_credits']) && $data['ce_credits'] > 0) {
            $pdf->SetFont('helvetica', 'B', $footer_size + 1);
            $pdf->SetTextColor($secondary_rgb[0], $secondary_rgb[1], $secondary_rgb[2]);
            $pdf->SetXY(20, $next_y);
            $credits_val = $data['ce_credits'];
            $credits_text = Credits::format($credits_val) . ' ' . ($credits_val == 1 ? 'CE Credit Hour' : 'CE Credit Hours');
            $pdf->Cell($w - 40, 5, $credits_text, 0, 1, 'C');
            $next_y += 6;
        }

        // Certificate Code with Background
        $pdf->SetFont('helvetica', '', $footer_size);
        $pdf->SetFillColor($code_bg_rgb[0], $code_bg_rgb[1], $code_bg_rgb[2]);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->RoundedRect(($w - 70) / 2, $next_y, 70, 7, 2, '1111', 'F');
        $pdf->SetXY(($w - 70) / 2, $next_y + 1);
        $pdf->Cell(70, 5, $code_label . ' #' . $data['certificate_code'], 0, 1, 'C', false);

        // Instructor Signature
        $sig_start_y = $next_y + 8;
        $sig_height = 16;
        if (!empty($signature_image)) {
            $upload_dir = \wp_upload_dir();
            $signature_path = str_replace($upload_dir['baseurl'], $upload_dir['basedir'], $signature_image);

            if (file_exists($signature_path)) {
                list($img_width, $img_height) = @getimagesize($signature_path);
                if ($img_width && $img_height) {
                    $sig_width = ($img_width / $img_height) * $sig_height;
                    $sig_x = ($w - $sig_width) / 2;
                    $pdf->Image($signature_path, $sig_x, $sig_start_y, $sig_width, $sig_height, '', '', '', false, 300);
                }
            }
        } else {
            $pdf->SetFont('zapfdingbats', '', 20);
            $pdf->SetTextColor(100, 100, 100);
            $pdf->SetXY(20, $sig_start_y + 1);
            $pdf->Cell($w - 40, 7, chr(252), 0, 1, 'C');
        }

        // Instructor Name - right below signature
        $text_y = $sig_start_y + $sig_height + 1;
        $pdf->SetFont('helvetica', 'B', $footer_size);
        $pdf->SetTextColor($primary_rgb[0], $primary_rgb[1], $primary_rgb[2]);
        $pdf->SetXY(20, $text_y);
        $pdf->Cell($w - 40, 4, $instructor_label . ' ' . $data['instructor'], 0, 1, 'C');

        // Course Method
        $pdf->SetFont('helvetica', 'B', $footer_size);
        $pdf->SetTextColor($primary_rgb[0], $primary_rgb[1], $primary_rgb[2]);
        $pdf->SetXY(20, $text_y + 5);
        $pdf->Cell($w - 40, 4, $course_method_label . ' ' . $course_method, 0, 1, 'C');

        // Course Location
        if (!empty($data['venue'])) {
            $pdf->SetFont('helvetica', '', $footer_size);
            $pdf->SetTextColor(80, 80, 80);
            $pdf->SetXY(20, $text_y + 10);
            $pdf->Cell($w - 40, 4, $location_label . ' ' . $data['venue'], 0, 1, 'C');
        }

        // Bottom bar: PACE + QR inside one container
        $bar_y = 179;
        $bar_height = 25;
        $bar_start_x = 15;
        $bar_width = $w - 30;

        if ($show_pace) {
            $pdf->SetFillColor(240, 245, 250);
            $pdf->RoundedRect($bar_start_x, $bar_y, $bar_width, $bar_height, 3.5, '1111', 'F');

            $pace_x = $bar_start_x + 10;

            // PACE Logo - vertically centered
            if (!empty($pace_logo)) {
                $upload_dir = \wp_upload_dir();
                $pace_logo_path = str_replace($upload_dir['baseurl'], $upload_dir['basedir'], $pace_logo);

                if (file_exists($pace_logo_path) && !preg_match('/\.svg$/i', $pace_logo_path)) {
                    list($img_width, $img_height) = @getimagesize($pace_logo_path);
                    if ($img_width && $img_height) {
                        $pace_logo_height = 12;
                        $pace_logo_width = ($img_width / $img_height) * $pace_logo_height;
                        $logo_y = $bar_y + ($bar_height - $pace_logo_height) / 2;
                        $pdf->Image($pace_logo_path, $pace_x, $logo_y, $pace_logo_width, $pace_logo_height, '', '', '', false, 300);
                        $pace_x += $pace_logo_width + 6;
                    }
                }
            }

            // PACE Text - vertically centered, leave room for QR
            if (!empty($pace_text)) {
                $pdf->SetFont('helvetica', '', $pace_text_size);
                $pdf->SetTextColor(40, 40, 40);
                $pdf->SetXY($pace_x, $bar_y + 3);
                $qr_reserved = ($enable_qr_code) ? 28 : 5;
                $available_width = $bar_start_x + $bar_width - $pace_x - $qr_reserved;
                $pdf->MultiCell($available_width, 2, $pace_text, 0, 'L');
            }
        }

        // QR Code inside bar, aligned right and vertically centered
        if ($enable_qr_code && !empty($data['certificate_code'])) {
            $validation_url = home_url('/certificate-validation?code=' . $data['certificate_code']);
            $qr_size = 20;
            $qr_x = $bar_start_x + $bar_width - $qr_size - 3;
            $qr_y = $bar_y + ($bar_height - $qr_size) / 2;
            $pdf->write2DBarcode($validation_url, 'QRCODE,L', $qr_x, $qr_y, $qr_size, $qr_size, [], 'N');
        }
    }

    /**
     * Convert hex color to RGB array
     */
    public static function format_event_date_range($start_date, $end_date) {
        if (!$start_date) {
            return '';
        }
        $start_ts = strtotime($start_date);
        $formatted_start = date('F j, Y', $start_ts);

        if (!$end_date || $end_date === $start_date) {
            return $formatted_start;
        }

        $end_ts = strtotime($end_date);
        // Same month and year: "March 6-7, 2026"
        if (date('F Y', $start_ts) === date('F Y', $end_ts)) {
            return date('F j', $start_ts) . '-' . date('j, Y', $end_ts);
        }
        // Same year, different month: "March 6 - April 7, 2026"
        if (date('Y', $start_ts) === date('Y', $end_ts)) {
            return date('F j', $start_ts) . ' - ' . date('F j, Y', $end_ts);
        }
        // Different year
        return $formatted_start . ' - ' . date('F j, Y', $end_ts);
    }

    private static function hex_to_rgb($hex) {
        $hex = str_replace('#', '', $hex);
        if (strlen($hex) == 3) {
            $r = hexdec(substr($hex, 0, 1) . substr($hex, 0, 1));
            $g = hexdec(substr($hex, 1, 1) . substr($hex, 1, 1));
            $b = hexdec(substr($hex, 2, 1) . substr($hex, 2, 1));
        } else {
            $r = hexdec(substr($hex, 0, 2));
            $g = hexdec(substr($hex, 2, 2));
            $b = hexdec(substr($hex, 4, 2));
        }
        return [$r, $g, $b];
    }

    /**
     * Send certificate via email
     */
    public static function send_certificate($ticket_id) {
        global $wpdb;

        // Check if certificate already exists
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_certificates WHERE ticket_id = %d",
            $ticket_id
        ));

        if (!$existing) {
            // Generate certificate first
            $result = self::generate_certificate($ticket_id);
            if (!$result['success']) {
                return $result;
            }

            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}gps_certificates WHERE ticket_id = %d",
                $ticket_id
            ));
        }

        $parts = $existing ? self::email_parts((int) $ticket_id) : null;
        $sent  = $parts ? Emails::send_parts('certificate', $parts) : false;

        if ($sent) {
            // Update sent timestamp
            $wpdb->update(
                $wpdb->prefix . 'gps_certificates',
                ['certificate_sent_at' => current_time('mysql')],
                ['id' => $existing->id],
                ['%s'],
                ['%d']
            );

            return [
                'success' => true,
                'message' => __('Certificate sent successfully', 'gps-courses'),
            ];
        }

        return [
            'success' => false,
            'message' => __('Failed to send certificate email', 'gps-courses'),
        ];
    }

    /**
     * Certificate email (catalog key "certificate") for a ticket whose
     * certificate exists: to the effective attendee, PDF attached.
     *
     * @return array|null ['to','vars','blocks','opts']
     */
    public static function email_parts($ticket_id) {
        global $wpdb;
        $cert = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_certificates WHERE ticket_id = %d",
            (int) $ticket_id
        ));
        $ticket = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_tickets WHERE id = %d",
            (int) $ticket_id
        ));
        if (!$cert || !$ticket || !get_post((int) $ticket->event_id)) {
            return null;
        }

        // Copy without the id: building an email never writes to the ticket
        $copy = clone $ticket;
        unset($copy->id);
        $effective = Tickets_Admin::get_effective_attendee($copy);
        if (empty($effective->email)) {
            return null;
        }

        $f       = Emails::course_facts((int) $ticket->event_id);
        $name    = ucwords(strtolower((string) $effective->name), " \t\r\n\f\v-");
        $code    = (string) $ticket->ticket_code;
        $path    = (string) $cert->certificate_path;
        $file    = '' !== $path ? basename($path) : 'certificate.pdf';
        $meta    = implode(' · ', array_filter([Emails::credits_label($f['credits']), $f['dates']], 'strlen'));

        $rows = [];
        if ('' !== trim($name)) {
            $rows[__('Attendee', 'gps-courses')] = esc_html($name);
        }
        $rows[__('Course', 'gps-courses')] = esc_html($f['title']);
        if ('' !== $code) {
            $rows[__('Certificate ID', 'gps-courses')] = esc_html($code);
        }

        // Public validation page (Certificate_Validation): /certificate-validation?code=…
        $verify_url = ('' !== $code && class_exists(__NAMESPACE__ . '\\Certificate_Validation'))
            ? add_query_arg('code', rawurlencode($code), home_url('/certificate-validation'))
            : '';

        $blocks = Emails::file_row($file, $meta) . Emails::panel('', $rows);
        if ($verify_url) {
            $blocks .= Emails::paragraph(esc_html__('Anyone can confirm this certificate is genuine on our verification page, using its certificate ID.', 'gps-courses'), true);
        }

        $opts = [];
        if (!empty($cert->certificate_url)) {
            $opts['button_url'] = (string) $cert->certificate_url;
            if ($verify_url) {
                $opts['secondary'] = [__('Verify certificate', 'gps-courses'), $verify_url];
            }
        } elseif ($verify_url) {
            $opts['after'] = Emails::button(__('Verify certificate', 'gps-courses'), $verify_url);
        }
        if ('' !== $path && file_exists($path)) {
            $opts['attachments'] = [$path];
        }

        return [
            'to'     => (string) $effective->email,
            'vars'   => [
                'first_name' => Emails::first_name(Emails::person_name($effective->name)),
                'course'     => $f['title'],
                'ce_credits' => $f['credits'] > 0 ? Credits::format($f['credits']) : '',
            ],
            'blocks' => $blocks,
            'opts'   => $opts,
        ];
    }

    /** Preview / test: the latest generated course certificate. Read-only. */
    public static function email_sample() {
        global $wpdb;
        $ticket_id = (int) $wpdb->get_var(
            "SELECT c.ticket_id FROM {$wpdb->prefix}gps_certificates c
             INNER JOIN {$wpdb->prefix}gps_tickets t ON t.id = c.ticket_id
             ORDER BY c.id DESC LIMIT 1"
        );
        return $ticket_id ? self::email_parts($ticket_id) : null;
    }

    /**
     * Handle certificate downloads
     */
    public static function handle_download() {
        if (!isset($_GET['download_certificate'])) {
            return;
        }

        $cert_id = (int) $_GET['download_certificate'];

        global $wpdb;

        $certificate = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_certificates WHERE id = %d",
            $cert_id
        ));

        if (!$certificate) {
            wp_die(__('Certificate not found.', 'gps-courses'));
        }

        // Verify user owns this certificate or is admin
        if ($certificate->user_id != get_current_user_id() && !current_user_can('manage_options')) {
            wp_die(__('Unauthorized access.', 'gps-courses'));
        }

        if (file_exists($certificate->certificate_path)) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="certificate.pdf"');
            header('Content-Length: ' . filesize($certificate->certificate_path));
            readfile($certificate->certificate_path);
            exit;
        }

        wp_die(__('Certificate file not found.', 'gps-courses'));
    }

    /**
     * AJAX: Preview certificate with current settings
     */
    public static function ajax_preview_certificate() {
        check_ajax_referer('gps_preview_certificate', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        // Prevent admin notices and other output during PDF generation
        \remove_all_actions('admin_notices');
        \remove_all_actions('all_admin_notices');
        \remove_all_actions('network_admin_notices');
        \remove_all_actions('user_admin_notices');

        // Disable WordPress debug output for this request
        @ini_set('display_errors', 0);

        // Get preview settings from AJAX request
        $preview_settings = isset($_POST['settings']) ? $_POST['settings'] : [];

        // Clean ALL output buffers before starting to prevent contamination
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        try {
            // Create PDF
            $pdf = new TCPDF('L', 'mm', 'LETTER', true, 'UTF-8', false);

            // Set document information
            $pdf->SetCreator('GPS Dental Training');
            $pdf->SetAuthor('GPS Dental Training');
            $pdf->SetTitle('Certificate Preview');

            // Remove default header/footer
            $pdf->setPrintHeader(false);
            $pdf->setPrintFooter(false);

            // Set margins
            $pdf->SetMargins(0, 0, 0);
            $pdf->SetAutoPageBreak(false, 0);

            // Add a page
            $pdf->AddPage();

            // Render certificate content with preview data
            self::render_certificate_content_preview($pdf, [
                'attendee_name' => 'John Doe Sample',
                'event_title' => 'Sample Course Title - Advanced Dental Implants',
                'event_date' => date('F j', strtotime('+0 days')) . '-' . date('j, Y', strtotime('+1 day')),
                'venue' => 'GPS Dental Training Center',
                'instructor' => 'Carlos Castro DDS, FACP',
                'ce_credits' => 7,
                'certificate_code' => 'PREVIEW-' . strtoupper(substr(md5(time()), 0, 8)),
            ], $preview_settings);

            // Get PDF as string
            $pdf_content = $pdf->Output('certificate-preview.pdf', 'S');

            // Set proper headers
            header('Content-Type: application/pdf');
            header('Content-Length: ' . strlen($pdf_content));
            header('Content-Disposition: inline; filename="certificate-preview.pdf"');
            header('Cache-Control: private, max-age=0, must-revalidate');
            header('Pragma: public');

            // Output PDF
            echo $pdf_content;
            exit;
        } catch (\Exception $e) {
            \wp_send_json_error(['message' => 'PDF generation failed: ' . $e->getMessage()]);
            exit;
        }
    }

    /**
     * Render certificate content for preview with custom settings
     */
    private static function render_certificate_content_preview($pdf, $data, $settings) {
        $w = 279; // Letter landscape width in mm
        $h = 216; // Letter landscape height in mm

        // Helper to get setting value
        $get_setting = function($key, $default = '') use ($settings) {
            return isset($settings[$key]) && $settings[$key] !== '' ? $settings[$key] : $default;
        };

        // Get settings from preview
        $logo = $get_setting('logo', '');
        $header_title = $get_setting('header_title', 'GPS DENTAL');
        $header_subtitle = $get_setting('header_subtitle', 'TRAINING');
        $header_bg = $get_setting('header_bg_color', '#193463');
        $header_text_color = $get_setting('header_text_color', '#FFFFFF');
        $main_title = $get_setting('main_title', 'CERTIFICATE');
        $main_subtitle = $get_setting('main_subtitle', 'OF COMPLETION');
        $description = $get_setting('description_text', 'This letter certified the person below participated in the following course by GPS Dental Training.');
        $program_provider = $get_setting('program_provider', 'Program Provider: GPS Dental Training');
        $course_title_label = $get_setting('course_title_label', 'Course Title');
        $code_label = $get_setting('code_label', 'CODE');
        $code_bg = $get_setting('code_bg_color', '#BC9D67');
        $primary_color = $get_setting('primary_color', '#193463');
        $secondary_color = $get_setting('secondary_color', '#BC9D67');
        $date_color = $get_setting('date_color', '#3498db');
        $instructor_label = $get_setting('instructor_label', 'Instructor Name:');
        $course_method_label = $get_setting('course_method_label', 'Course Method:');
        $course_method = $get_setting('course_method_default', 'In Person');
        $location_label = $get_setting('location_label', 'Course Location:');
        $pace_text = $get_setting('pace_text', "GPS Dental Training LLC.\nNationally Approved PACE Program\nProvider for FAGD/MAGD credit.");
        $pace_logo = $get_setting('pace_logo', '');
        $show_pace = $get_setting('show_pace', true);
        $signature_image = $get_setting('signature_image', '');
        $enable_qr_code = $get_setting('enable_qr_code', true);
        $qr_code_position = $get_setting('qr_code_position', 'bottom-right');

        // Get font sizes
        $header_title_size = floatval($get_setting('header_title_size', 20));
        $header_subtitle_size = floatval($get_setting('header_subtitle_size', 14));
        $main_title_size = floatval($get_setting('main_title_size', 32));
        $main_subtitle_size = floatval($get_setting('main_subtitle_size', 14));
        $attendee_name_size = floatval($get_setting('attendee_name_size', 24));
        $event_title_size = floatval($get_setting('event_title_size', 16));
        $description_size = floatval($get_setting('description_size', 10));
        $date_size = floatval($get_setting('date_size', 11));
        $footer_size = floatval($get_setting('footer_size', 9));
        $pace_text_size = floatval($get_setting('pace_text_size', 6.5));

        // Convert hex colors to RGB
        $header_bg_rgb = self::hex_to_rgb($header_bg);
        $header_text_rgb = self::hex_to_rgb($header_text_color);
        $code_bg_rgb = self::hex_to_rgb($code_bg);
        $primary_rgb = self::hex_to_rgb($primary_color);
        $secondary_rgb = self::hex_to_rgb($secondary_color);
        $date_rgb = self::hex_to_rgb($date_color);

        // Background
        $pdf->SetFillColor(255, 255, 255);
        $pdf->Rect(0, 0, $w, $h, 'F');

        // Outer border
        $pdf->SetLineWidth(0.5);
        $pdf->SetDrawColor(200, 200, 200);
        $pdf->RoundedRect(10, 10, $w - 20, $h - 20, 5, '1111', 'D');

        // Header Section - Reduced height from 30 to 25mm
        $pdf->SetFillColor($header_bg_rgb[0], $header_bg_rgb[1], $header_bg_rgb[2]);
        $pdf->Rect(15, 15, $w - 30, 25, 'F');

        // Logo or Header Title
        if (!empty($logo)) {
            // Convert URL to file path
            $upload_dir = \wp_upload_dir();
            $logo_path = str_replace($upload_dir['baseurl'], $upload_dir['basedir'], $logo);

            // Display logo - reduced size (skip SVG files as TCPDF doesn't support them)
            if (file_exists($logo_path) && !preg_match('/\.svg$/i', $logo_path)) {
                list($img_width, $img_height) = @getimagesize($logo_path);
                if ($img_width && $img_height) {
                    $logo_height = 16;
                    $logo_width = ($img_width / $img_height) * $logo_height;
                    $logo_x = ($w - $logo_width) / 2;
                    $pdf->Image($logo_path, $logo_x, 19, $logo_width, $logo_height, '', '', '', false, 300);
                }
            } else {
                // Logo not found or is SVG - show text header instead
                $pdf->SetTextColor($header_text_rgb[0], $header_text_rgb[1], $header_text_rgb[2]);
                $pdf->SetFont('helvetica', 'B', $header_title_size);
                $pdf->SetXY(20, 20);
                $pdf->Cell($w - 40, 8, $header_title, 0, 1, 'C');

                $pdf->SetTextColor($secondary_rgb[0], $secondary_rgb[1], $secondary_rgb[2]);
                $pdf->SetFont('helvetica', '', $header_subtitle_size);
                $pdf->SetXY(20, 28);
                $pdf->Cell($w - 40, 6, $header_subtitle, 0, 1, 'C');
            }
        } else {
            $pdf->SetTextColor($header_text_rgb[0], $header_text_rgb[1], $header_text_rgb[2]);
            $pdf->SetFont('helvetica', 'B', $header_title_size);
            $pdf->SetXY(20, 20);
            $pdf->Cell($w - 40, 8, $header_title, 0, 1, 'C');

            $pdf->SetTextColor($secondary_rgb[0], $secondary_rgb[1], $secondary_rgb[2]);
            $pdf->SetFont('helvetica', '', $header_subtitle_size);
            $pdf->SetXY(20, 28);
            $pdf->Cell($w - 40, 6, $header_subtitle, 0, 1, 'C');
        }

        // Main Certificate Title
        $pdf->SetFont('helvetica', 'B', $main_title_size);
        $pdf->SetTextColor($primary_rgb[0], $primary_rgb[1], $primary_rgb[2]);
        $pdf->SetXY(20, 50);
        $pdf->Cell($w - 40, 10, $main_title, 0, 1, 'C');

        // OF COMPLETION Box
        $pdf->SetFont('helvetica', '', $main_subtitle_size);
        $pdf->SetTextColor($primary_rgb[0], $primary_rgb[1], $primary_rgb[2]);
        $pdf->SetXY(20, 63);
        $pdf->Cell($w - 40, 8, $main_subtitle, 0, 1, 'C');

        // Description Text
        $pdf->SetFont('helvetica', '', $description_size);
        $pdf->SetTextColor(80, 80, 80);
        $pdf->SetXY(40, 76);
        $pdf->MultiCell($w - 80, 4, $description, 0, 'C');

        // Attendee Name (Large)
        $pdf->SetFont('helvetica', 'B', $attendee_name_size);
        $pdf->SetTextColor($primary_rgb[0], $primary_rgb[1], $primary_rgb[2]);
        $pdf->SetXY(20, 90);
        $pdf->Cell($w - 40, 8, $data['attendee_name'], 0, 1, 'C');

        // Program Provider
        $pdf->SetFont('helvetica', 'B', $description_size);
        $pdf->SetTextColor(60, 60, 60);
        $pdf->SetXY(20, 101);
        $pdf->Cell($w - 40, 4, $program_provider, 0, 1, 'C');

        // Event Date
        $pdf->SetFont('helvetica', '', $date_size);
        $pdf->SetTextColor($date_rgb[0], $date_rgb[1], $date_rgb[2]);
        $pdf->SetXY(20, 107);
        $pdf->Cell($w - 40, 5, $data['event_date'], 0, 1, 'C');

        // Course Title Label
        $pdf->SetFont('helvetica', '', $footer_size);
        $pdf->SetTextColor(100, 100, 100);
        $pdf->SetXY(20, 117);
        $pdf->Cell($w - 40, 3, $course_title_label, 0, 1, 'C');

        // Event Title (Course Name)
        $pdf->SetFont('helvetica', 'B', $event_title_size);
        $pdf->SetTextColor($primary_rgb[0], $primary_rgb[1], $primary_rgb[2]);
        $pdf->SetXY(30, 123);
        $pdf->Cell($w - 60, 7, $data['event_title'], 0, 1, 'C');

        // CE Credits awarded
        $next_y = 129;
        if (!empty($data['ce_credits']) && $data['ce_credits'] > 0) {
            $pdf->SetFont('helvetica', 'B', $footer_size + 1);
            $pdf->SetTextColor($secondary_rgb[0], $secondary_rgb[1], $secondary_rgb[2]);
            $pdf->SetXY(20, $next_y);
            $credits_val = $data['ce_credits'];
            $credits_text = Credits::format($credits_val) . ' ' . ($credits_val == 1 ? 'CE Credit Hour' : 'CE Credit Hours');
            $pdf->Cell($w - 40, 5, $credits_text, 0, 1, 'C');
            $next_y += 6;
        }

        // Certificate Code with Background
        $pdf->SetFont('helvetica', '', $footer_size);
        $pdf->SetFillColor($code_bg_rgb[0], $code_bg_rgb[1], $code_bg_rgb[2]);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->RoundedRect(($w - 70) / 2, $next_y, 70, 7, 2, '1111', 'F');
        $pdf->SetXY(($w - 70) / 2, $next_y + 1);
        $pdf->Cell(70, 5, $code_label . ' #' . $data['certificate_code'], 0, 1, 'C', false);

        // Instructor Signature
        $sig_start_y = $next_y + 8;
        $sig_height = 16;
        if (!empty($signature_image)) {
            $upload_dir = \wp_upload_dir();
            $signature_path = str_replace($upload_dir['baseurl'], $upload_dir['basedir'], $signature_image);

            if (file_exists($signature_path) && !preg_match('/\.svg$/i', $signature_path)) {
                list($img_width, $img_height) = @getimagesize($signature_path);
                if ($img_width && $img_height) {
                    $sig_width = ($img_width / $img_height) * $sig_height;
                    $sig_x = ($w - $sig_width) / 2;
                    $pdf->Image($signature_path, $sig_x, $sig_start_y, $sig_width, $sig_height, '', '', '', false, 300);
                }
            } else {
                $pdf->SetFont('zapfdingbats', '', 20);
                $pdf->SetTextColor(100, 100, 100);
                $pdf->SetXY(20, $sig_start_y + 1);
                $pdf->Cell($w - 40, 7, chr(252), 0, 1, 'C');
            }
        } else {
            $pdf->SetFont('zapfdingbats', '', 20);
            $pdf->SetTextColor(100, 100, 100);
            $pdf->SetXY(20, $sig_start_y + 1);
            $pdf->Cell($w - 40, 7, chr(252), 0, 1, 'C');
        }

        // Instructor Name - right below signature
        $text_y = $sig_start_y + $sig_height + 1;
        $pdf->SetFont('helvetica', 'B', $footer_size);
        $pdf->SetTextColor($primary_rgb[0], $primary_rgb[1], $primary_rgb[2]);
        $pdf->SetXY(20, $text_y);
        $pdf->Cell($w - 40, 4, $instructor_label . ' ' . $data['instructor'], 0, 1, 'C');

        // Course Method
        $pdf->SetFont('helvetica', 'B', $footer_size);
        $pdf->SetTextColor($primary_rgb[0], $primary_rgb[1], $primary_rgb[2]);
        $pdf->SetXY(20, $text_y + 5);
        $pdf->Cell($w - 40, 4, $course_method_label . ' ' . $course_method, 0, 1, 'C');

        // Course Location
        if (!empty($data['venue'])) {
            $pdf->SetFont('helvetica', '', $footer_size);
            $pdf->SetTextColor(80, 80, 80);
            $pdf->SetXY(20, $text_y + 10);
            $pdf->Cell($w - 40, 4, $location_label . ' ' . $data['venue'], 0, 1, 'C');
        }

        // Bottom bar: PACE + QR inside one container
        $bar_y = 179;
        $bar_height = 25;
        $bar_start_x = 15;
        $bar_width = $w - 30;
        $enable_qr = ($enable_qr_code == 'true' || $enable_qr_code === true || $enable_qr_code == 1);

        if ($show_pace == 'true' || $show_pace === true || $show_pace == 1) {
            $pdf->SetFillColor(240, 245, 250);
            $pdf->RoundedRect($bar_start_x, $bar_y, $bar_width, $bar_height, 3.5, '1111', 'F');

            $pace_x = $bar_start_x + 10;

            // PACE Logo - vertically centered
            if (!empty($pace_logo)) {
                $upload_dir = \wp_upload_dir();
                $pace_logo_path = str_replace($upload_dir['baseurl'], $upload_dir['basedir'], $pace_logo);

                if (file_exists($pace_logo_path) && !preg_match('/\.svg$/i', $pace_logo_path)) {
                    list($img_width, $img_height) = @getimagesize($pace_logo_path);
                    if ($img_width && $img_height) {
                        $pace_logo_height = 12;
                        $pace_logo_width = ($img_width / $img_height) * $pace_logo_height;
                        $logo_y = $bar_y + ($bar_height - $pace_logo_height) / 2;
                        $pdf->Image($pace_logo_path, $pace_x, $logo_y, $pace_logo_width, $pace_logo_height, '', '', '', false, 300);
                        $pace_x += $pace_logo_width + 6;
                    }
                }
            }

            // PACE Text - vertically centered, leave room for QR
            if (!empty($pace_text)) {
                $pdf->SetFont('helvetica', '', $pace_text_size);
                $pdf->SetTextColor(40, 40, 40);
                $pdf->SetXY($pace_x, $bar_y + 3);
                $qr_reserved = $enable_qr ? 28 : 5;
                $available_width = $bar_start_x + $bar_width - $pace_x - $qr_reserved;
                $pdf->MultiCell($available_width, 2, $pace_text, 0, 'L');
            }
        }

        // QR Code inside bar, aligned right and vertically centered
        if ($enable_qr && !empty($data['certificate_code'])) {
            $validation_url = home_url('/certificate-validation?code=' . $data['certificate_code']);
            $qr_size = 20;
            $qr_x = $bar_start_x + $bar_width - $qr_size - 3;
            $qr_y = $bar_y + ($bar_height - $qr_size) / 2;
            $pdf->write2DBarcode($validation_url, 'QRCODE,L', $qr_x, $qr_y, $qr_size, $qr_size, [], 'N');
        }
    }
}
