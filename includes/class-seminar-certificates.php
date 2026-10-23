<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Seminar Certificates
 *
 * Handles bi-annual certificate generation and delivery (June 30 & December 31)
 * for GPS Monthly Seminars participants.
 */
class Seminar_Certificates {

    /**
     * Initialize
     */
    public static function init() {
        // Admin menu
        add_action('admin_menu', [__CLASS__, 'add_admin_menu']);

        // Schedule certificate generation cron
        add_action('gps_generate_seminar_certificates', [__CLASS__, 'generate_biannual_certificates']);

        // Register cron schedules
        self::schedule_certificate_generation();

        // AJAX handlers
        add_action('wp_ajax_gps_generate_seminar_certificate', [__CLASS__, 'ajax_generate_certificate']);
        add_action('wp_ajax_gps_regenerate_seminar_certificate', [__CLASS__, 'ajax_regenerate_certificate']);
        add_action('wp_ajax_gps_send_seminar_certificate', [__CLASS__, 'ajax_send_certificate']);
        add_action('wp_ajax_gps_get_seminar_registrations', [__CLASS__, 'ajax_get_seminar_registrations']);
        add_action('wp_ajax_gps_bulk_send_seminar_certificates', [__CLASS__, 'ajax_bulk_send_certificates']);
        add_action('wp_ajax_gps_bulk_regenerate_seminar_certificates', [__CLASS__, 'ajax_bulk_regenerate_certificates']);
        add_action('wp_ajax_gps_download_certificate', [__CLASS__, 'ajax_download_certificate']);
        add_action('wp_ajax_gps_preview_seminar_certificate', [__CLASS__, 'ajax_preview_certificate']);

        // Enqueue scripts
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_scripts']);
    }

    /**
     * Add admin menu
     */
    public static function add_admin_menu() {
        add_submenu_page(
            'gps-dashboard',
            __('Seminar Certificates', 'gps-courses'),
            __('Seminar Certificates', 'gps-courses'),
            'manage_options',
            'gps-seminar-certificates',
            [__CLASS__, 'render_certificates_page']
        );
    }

    /**
     * Enqueue scripts
     */
    public static function enqueue_scripts($hook) {
        if ($hook !== 'gps-courses_page_gps-seminar-certificates') {
            return;
        }

        // Same list look as Course certificates, plus the seminar extras
        Certificates::enqueue_list_styles();

        $css = GPSC_PATH . 'assets/css/admin-seminar-certificates.css';
        $js  = GPSC_PATH . 'assets/js/admin-seminar-certificates.js';

        wp_enqueue_script(
            'gps-seminar-certificates',
            GPSC_URL . 'assets/js/admin-seminar-certificates.js',
            ['jquery'],
            file_exists($js) ? (string) filemtime($js) : GPSC_VERSION,
            true
        );

        wp_enqueue_style(
            'gps-seminar-certificates',
            GPSC_URL . 'assets/css/admin-seminar-certificates.css',
            ['gps-certificates'],
            file_exists($css) ? (string) filemtime($css) : GPSC_VERSION
        );

        wp_localize_script('gps-seminar-certificates', 'gpsSeminarCertificates', [
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('gps_seminar_certificates_nonce'),
            'i18n' => [
                'generating' => __('Generating certificate...', 'gps-courses'),
                'sending' => __('Sending certificate...', 'gps-courses'),
                'success' => __('Certificate sent successfully!', 'gps-courses'),
                'error' => __('An error occurred. Please try again.', 'gps-courses'),
                'confirm_bulk' => __('Send certificates to {count} participants?', 'gps-courses'),
                'loading' => __('Loading...', 'gps-courses'),
                'select_seminar' => __('Please select a seminar first.', 'gps-courses'),
            ],
        ]);
    }

    /**
     * Render certificates admin page
     */
    public static function render_certificates_page() {
        // Get all seminars
        $seminars = get_posts([
            'post_type' => 'gps_seminar',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'orderby' => 'meta_value',
            'meta_key' => '_gps_seminar_year',
            'order' => 'DESC',
        ]);

        // The half we are in is the one usually being issued
        $current_period = ((int) current_time('n')) <= 6 ? 'first_half' : 'second_half';
        $periods = [
            'first_half'  => __('Jan – Jun', 'gps-courses'),
            'second_half' => __('Jul – Dec', 'gps-courses'),
        ];
        $kpis = [
            'stat-total'     => [__('Participants', 'gps-courses'), __('active this half', 'gps-courses'), ''],
            'stat-eligible'  => [__('Eligible', 'gps-courses'), __('attended at least one session', 'gps-courses'), ''],
            'stat-generated' => [__('Generated', 'gps-courses'), __('PDF ready', 'gps-courses'), ''],
            'stat-sent'      => [__('Sent', 'gps-courses'), __('emailed', 'gps-courses'), ' is-ok'],
        ];
        ?>
        <div class="wrap gps-cl-wrap" id="gps-seminar-certificates-page">
            <div id="gps-settings" class="gps-cl gps-cl--seminar">
                <header class="gps-cl-header">
                    <div class="gps-cl-header__text">
                        <h1 class="gps-set-h1"><?php esc_html_e('Seminar certificates', 'gps-courses'); ?></h1>
                        <p class="gps-cl-lead"><?php esc_html_e('Issued twice a year (June 30 and December 31) for the sessions attended in that half.', 'gps-courses'); ?></p>
                    </div>
                    <div class="gps-cl-controls">
                        <div class="gps-set-field gps-cl-select">
                            <label for="seminar-selector"><?php esc_html_e('Program', 'gps-courses'); ?></label>
                            <select id="seminar-selector">
                                <option value=""><?php esc_html_e('Choose a program', 'gps-courses'); ?></option>
                                <?php foreach ($seminars as $seminar) : ?>
                                    <?php
                                    $year = get_post_meta($seminar->ID, '_gps_seminar_year', true);
                                    $label = $seminar->post_title;
                                    if ($year && false === strpos($label, (string) $year)) {
                                        $label .= ' ' . $year;
                                    }
                                    ?>
                                    <option value="<?php echo esc_attr($seminar->ID); ?>"><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <fieldset class="gps-set-field gps-cl-period">
                            <legend class="gps-cl-legend"><?php esc_html_e('Period', 'gps-courses'); ?></legend>
                            <div class="gps-set-segmented">
                                <?php foreach ($periods as $value => $label) : ?>
                                    <label>
                                        <input type="radio" name="gps-cl-period" value="<?php echo esc_attr($value); ?>"<?php checked($current_period, $value); ?>>
                                        <span><?php echo esc_html($label); ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                    </div>
                </header>
                <hr class="wp-header-end">

                <div class="gps-cl-flash" role="status" aria-live="polite" hidden></div>

                <section class="gps-cl-kpis" aria-label="<?php esc_attr_e('Summary', 'gps-courses'); ?>">
                    <?php foreach ($kpis as $id => $kpi) : ?>
                        <div class="gps-cl-kpi">
                            <span class="gps-cl-kpi__label"><?php echo esc_html($kpi[0]); ?></span>
                            <span class="gps-cl-kpi__value<?php echo esc_attr($kpi[2]); ?>" id="<?php echo esc_attr($id); ?>">0</span>
                            <span class="gps-cl-kpi__sub"><?php echo esc_html($kpi[1]); ?></span>
                        </div>
                    <?php endforeach; ?>
                </section>

                <section class="gps-set-card gps-cl-card" aria-labelledby="gps-cl-h">
                    <div class="gps-cl-cardhead">
                        <h2 id="gps-cl-h" class="gps-cl-h2"><?php esc_html_e('Participants', 'gps-courses'); ?></h2>
                        <div class="gps-cl-bulk" id="bulk-actions">
                            <span class="gps-cl-selected" data-gps-cl-selected aria-live="polite">0 <?php esc_html_e('selected', 'gps-courses'); ?></span>
                            <button type="button" id="bulk-regenerate-certificates" class="gps-set-btn gps-set-btn--secondary gps-cl-btn" disabled><?php esc_html_e('Regenerate selected', 'gps-courses'); ?></button>
                            <button type="button" id="gps-cl-send-pending" class="gps-set-btn gps-set-btn--primary gps-cl-btn" disabled><?php esc_html_e('Generate & send to the eligible', 'gps-courses'); ?></button>
                        </div>
                    </div>

                    <div class="gps-cl-progress" data-gps-cl-progress role="status" aria-live="polite" hidden>
                        <span class="gps-cl-progress__text"></span>
                        <span class="gps-cl-progress__bar" aria-hidden="true"><span></span></span>
                    </div>

                    <div class="gps-cl-scroll" tabindex="0" role="region" aria-labelledby="gps-cl-h">
                        <table class="gps-cl-table gps-cl-table--seminar" id="registrations-table">
                            <thead>
                                <tr>
                                    <th scope="col" class="gps-cl-col-check"><input type="checkbox" id="select-all-header" aria-label="<?php esc_attr_e('Select all eligible participants', 'gps-courses'); ?>" disabled></th>
                                    <th scope="col"><?php esc_html_e('Participant', 'gps-courses'); ?></th>
                                    <th scope="col" class="gps-cl-col-sessions"><?php esc_html_e('Sessions this half', 'gps-courses'); ?></th>
                                    <th scope="col" class="gps-cl-col-num"><?php esc_html_e('CE', 'gps-courses'); ?></th>
                                    <th scope="col"><?php esc_html_e('Certificate', 'gps-courses'); ?></th>
                                    <th scope="col" class="gps-cl-col-actions"><?php esc_html_e('Actions', 'gps-courses'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr><td colspan="6" class="gps-cl-empty"><?php esc_html_e('Choose a program to see its participants.', 'gps-courses'); ?></td></tr>
                            </tbody>
                        </table>
                    </div>

                    <p class="gps-cl-foot">
                        <?php esc_html_e('The PDF uses the design set in', 'gps-courses'); ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=gps-certificate-settings&tab=seminar')); ?>"><?php esc_html_e('Certificates › Design › Monthly seminar certificate', 'gps-courses'); ?></a>.
                    </p>
                </section>
            </div>
        </div>
        <?php
    }

    /**
     * Schedule certificate generation for June 30 and December 31
     */
    private static function schedule_certificate_generation() {
        // Check if already scheduled
        if (!wp_next_scheduled('gps_generate_seminar_certificates')) {
            // Schedule for June 30 and December 31 at 11:00 PM
            $june_30 = strtotime('June 30 ' . date('Y') . ' 23:00:00');
            $dec_31 = strtotime('December 31 ' . date('Y') . ' 23:00:00');

            $now = time();

            if ($june_30 > $now) {
                wp_schedule_single_event($june_30, 'gps_generate_seminar_certificates', ['period' => 'first_half']);
            }

            if ($dec_31 > $now) {
                wp_schedule_single_event($dec_31, 'gps_generate_seminar_certificates', ['period' => 'second_half']);
            }
        }
    }

    /**
     * Generate certificates for all active participants (bi-annual)
     */
    public static function generate_biannual_certificates($period = 'second_half') {
        global $wpdb;

        $current_year = date('Y');

        // Define date ranges
        if ($period === 'first_half') {
            $start_date = $current_year . '-01-01';
            $end_date = $current_year . '-06-30';
            $certificate_period = 'January - June ' . $current_year;
        } else {
            $start_date = $current_year . '-07-01';
            $end_date = $current_year . '-12-31';
            $certificate_period = 'July - December ' . $current_year;
        }

        // Get all active registrations
        $registrations = $wpdb->get_results(
            "SELECT DISTINCT registration_id
             FROM {$wpdb->prefix}gps_seminar_attendance
             WHERE checked_in_at BETWEEN '{$start_date} 00:00:00' AND '{$end_date} 23:59:59'"
        );

        $generated_count = 0;

        foreach ($registrations as $reg) {
            $certificate_path = self::generate_certificate($reg->registration_id, $period, $certificate_period);

            if ($certificate_path) {
                // Send certificate email
                self::send_certificate_email($reg->registration_id, $certificate_path, $certificate_period);
                $generated_count++;
            }
        }

        error_log("GPS Seminars: Generated {$generated_count} certificates for {$certificate_period}");

        // Reschedule for next year
        self::schedule_certificate_generation();

        return $generated_count;
    }

    /**
     * Generate certificate PDF for a registration
     */
    public static function generate_certificate($registration_id, $period = 'second_half', $certificate_period = null) {
        $registration = Seminar_Registrations::get_registration($registration_id);
        if (!$registration) {
            return false;
        }

        $user = get_userdata($registration->user_id);
        if (!$user) {
            return false;
        }

        // Calculate credits earned in period
        $credits = self::get_credits_for_period($registration_id, $period);

        if ($credits <= 0) {
            return false; // No sessions attended in this period
        }

        // Generate certificate period text if not provided
        if (!$certificate_period) {
            $current_year = date('Y');
            $certificate_period = $period === 'first_half'
                ? 'January - June ' . $current_year
                : 'July - December ' . $current_year;
        }

        // Create certificate using existing certificate system
        $seminar_post = get_post($registration->seminar_id);
        $certificate_data = [
            'user_name' => $user->display_name,
            'credits' => $credits,
            'period' => $certificate_period,
            'issue_date' => date('F j, Y'),
            'registration_id' => $registration_id,
            'seminar_title' => $seminar_post ? $seminar_post->post_title : '',
            'sessions' => self::get_sessions_for_period($registration_id, $period),
        ];

        $certificate_path = self::create_pdf_certificate($certificate_data);

        // Save certificate record
        if ($certificate_path) {
            self::save_certificate_record($registration_id, $certificate_path, $period);
        }

        return $certificate_path;
    }

    /**
     * Get credits earned during a specific period
     */
    private static function get_credits_for_period($registration_id, $period) {
        global $wpdb;

        $current_year = date('Y');

        if ($period === 'first_half') {
            $start_date = $current_year . '-01-01';
            $end_date = $current_year . '-06-30';
        } else {
            $start_date = $current_year . '-07-01';
            $end_date = $current_year . '-12-31';
        }

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(credits_awarded)
             FROM {$wpdb->prefix}gps_seminar_attendance
             WHERE registration_id = %d
             AND checked_in_at BETWEEN %s AND %s",
            $registration_id,
            $start_date . ' 00:00:00',
            $end_date . ' 23:59:59'
        ));
    }

    /**
     * Create PDF certificate using TCPDF
     */
    private static function create_pdf_certificate($data) {
        $upload_dir = wp_upload_dir();
        $cert_dir = $upload_dir['basedir'] . '/gps-certificates/seminar/';

        if (!file_exists($cert_dir)) {
            wp_mkdir_p($cert_dir);
        }

        $filename = 'seminar-cert-' . $data['registration_id'] . '-' . time() . '.pdf';
        $filepath = $cert_dir . $filename;

        // Same page as the course certificate: Letter, landscape
        $pdf = self::new_pdf('CE Credit Certificate - Monthly Seminars');

        // Render certificate content
        self::render_seminar_certificate_content($pdf, $data);

        // Output PDF to file
        $pdf->Output($filepath, 'F');

        return $filepath;
    }

    /**
     * A blank Letter landscape page, no header/footer or margins.
     */
    private static function new_pdf($title) {
        $pdf = new \TCPDF('L', 'mm', 'LETTER', true, 'UTF-8', false);

        $pdf->SetCreator('GPS Dental Training');
        $pdf->SetAuthor('GPS Dental Training');
        $pdf->SetTitle($title);

        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);

        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);

        $pdf->AddPage();

        return $pdf;
    }

    /**
     * Render seminar certificate content: the course certificate layout
     * (Certificates::render_layout) with the Monthly seminar design settings
     * (Certificates › Design › Monthly seminar certificate).
     *
     * @param array $data user_name, credits, period, registration_id; optional
     *                    seminar_title, sessions.
     * @param callable|null $get Settings source; default the saved seminar settings.
     */
    private static function render_seminar_certificate_content($pdf, $data, $get = null) {
        if (null === $get) {
            $get = [Certificate_Settings::class, 'get_seminar'];
        }

        Certificates::render_layout($pdf, self::layout_data($data), $get);
    }

    /**
     * Seminar facts in the shared layout's slots: the period where a course
     * has its dates, the program where it has its title, sessions attended
     * and the CE total where it has its credits.
     */
    private static function layout_data($data) {
        $credits  = isset($data['credits']) ? (float) $data['credits'] : 0;
        $sessions = isset($data['sessions']) ? (int) $data['sessions'] : 0;
        $title    = !empty($data['seminar_title']) ? $data['seminar_title'] : __('GPS Monthly Seminars', 'gps-courses');

        $lines = [];
        if ($sessions > 0) {
            $lines[] = sprintf(_n('%d session attended', '%d sessions attended', $sessions, 'gps-courses'), $sessions);
        }
        if ($credits > 0) {
            $lines[] = Credits::format($credits) . ' ' . ($credits == 1 ? 'CE Credit Hour' : 'CE Credit Hours');
        }

        return [
            'attendee_name'    => (string) $data['user_name'],
            'event_title'      => $title,
            // "January - June 2026" (stored/emailed label) printed as "January – June 2026"
            'event_date'       => str_replace(' - ', " \u{2013} ", (string) $data['period']),
            'issued_text'      => !empty($data['issue_date']) ? __('Issued:', 'gps-courses') . ' ' . $data['issue_date'] : '',
            'title_label'      => __('Program', 'gps-courses'),
            'credits_text'     => implode(" \u{00B7} ", $lines),
            'venue'            => '',
            'show_method'      => false,
            'instructor'       => !empty($data['instructor']) ? $data['instructor'] : 'Carlos Castro DDS, FACP',
            'ce_credits'       => $credits,
            // Same identifier the seminar PDF always carried (registration ID).
            'certificate_code' => (string) $data['registration_id'],
            // The public validation page only knows course ticket codes and ST-
            // session ticket codes, so a bi-annual certificate gets no QR.
            'validation_code'  => isset($data['validation_code']) ? (string) $data['validation_code'] : '',
        ];
    }

    /**
     * Save certificate record to database
     */
    private static function save_certificate_record($registration_id, $certificate_path, $period) {
        global $wpdb;

        $registration = Seminar_Registrations::get_registration($registration_id);

        // Use existing certificates table
        return $wpdb->insert(
            $wpdb->prefix . 'gps_certificates',
            [
                // ticket_id stays NULL: it only links course tickets (unique)
                'user_id' => $registration->user_id,
                'event_id' => $registration->seminar_id,
                'certificate_path' => $certificate_path,
                'certificate_url' => self::get_certificate_url($certificate_path),
                'generated_at' => current_time('mysql'),
            ],
            ['%d', '%d', '%s', '%s', '%s']
        );
    }

    /**
     * Get certificate URL
     */
    private static function get_certificate_url($certificate_path) {
        $upload_dir = wp_upload_dir();
        return str_replace($upload_dir['basedir'], $upload_dir['baseurl'], $certificate_path);
    }

    /**
     * Send certificate email (PDF attached), then record when it was sent.
     */
    private static function send_certificate_email($registration_id, $certificate_path, $period) {
        $sent = Emails::send_parts('seminar_certificate', self::email_parts($registration_id, $certificate_path, $period));

        if ($sent) {
            global $wpdb;
            $wpdb->update(
                $wpdb->prefix . 'gps_certificates',
                ['certificate_sent_at' => current_time('mysql')],
                ['certificate_path' => $certificate_path],
                ['%s'],
                ['%s']
            );
        }

        return $sent;
    }

    /**
     * Email parts for seminar_certificate (catalog "parts").
     *
     * @param int    $registration_id
     * @param string $certificate_path PDF path on disk.
     * @param string $period           Label, e.g. "January - June 2026".
     */
    public static function email_parts($registration_id, $certificate_path, $period) {
        $registration = Seminar_Registrations::get_registration($registration_id);
        if (!$registration) {
            return null;
        }
        $user = get_userdata($registration->user_id);
        if (!$user) {
            return null;
        }

        $period_key = strpos($period, 'January') !== false ? 'first_half' : 'second_half';
        $credits = self::get_credits_for_period($registration_id, $period_key);
        $sessions = self::get_sessions_for_period($registration_id, $period_key);
        $seminar = Seminars::get_seminar($registration->seminar_id);
        $title = ($seminar && !empty($seminar['title'])) ? $seminar['title'] : __('GPS Monthly Seminars', 'gps-courses');
        $credits_label = Credits::format($credits) . ' ' . __('CE credits', 'gps-courses');

        $blocks = Emails::file_row(
            $certificate_path ? basename($certificate_path) : __('Certificate.pdf', 'gps-courses'),
            $credits_label . ' · ' . $period
        );
        $blocks .= Emails::panel($title, [
            __('Period', 'gps-courses')            => esc_html($period),
            __('Sessions attended', 'gps-courses') => esc_html((string) $sessions),
            __('CE credits', 'gps-courses')        => '<strong>' . esc_html($credits_label) . '</strong>',
        ]);

        $opts = [
            'button_url'  => function_exists('wc_get_account_endpoint_url') ? wc_get_account_endpoint_url('gps-seminars') : home_url('/my-account/gps-seminars/'),
            'attachments' => ($certificate_path && file_exists($certificate_path)) ? [$certificate_path] : [],
        ];
        if ($certificate_path) {
            $opts['secondary'] = [__('Download certificate', 'gps-courses'), self::get_certificate_url($certificate_path)];
        }

        return [
            'to'     => $user->user_email,
            'vars'   => [
                'first_name' => Emails::first_name($user),
                'seminar'    => $title,
                'period'     => $period,
                'credits'    => Credits::format($credits),
            ],
            'blocks' => $blocks,
            'opts'   => $opts,
        ];
    }

    /**
     * Sample for seminar_certificate (catalog "sample"): the latest seminar
     * certificate on file. Read-only.
     */
    public static function email_sample() {
        global $wpdb;
        $row = $wpdb->get_row(
            "SELECT c.certificate_path, c.generated_at, r.id AS registration_id
             FROM {$wpdb->prefix}gps_certificates c
             INNER JOIN {$wpdb->prefix}gps_seminar_registrations r ON r.user_id = c.user_id AND r.seminar_id = c.event_id
             WHERE c.ticket_id IS NULL
             ORDER BY c.generated_at DESC, r.id DESC LIMIT 1"
        );
        if (!$row) {
            return null;
        }
        $year = date('Y');
        $month = $row->generated_at ? (int) date('n', strtotime($row->generated_at)) : 12;
        $period = $month <= 6 ? 'January - June ' . $year : 'July - December ' . $year;
        return self::email_parts($row->registration_id, $row->certificate_path, $period);
    }

    /**
     * Sessions attended during a period (same window as the credits).
     */
    private static function get_sessions_for_period($registration_id, $period) {
        global $wpdb;

        $current_year = date('Y');
        if ($period === 'first_half') {
            $start_date = $current_year . '-01-01';
            $end_date = $current_year . '-06-30';
        } else {
            $start_date = $current_year . '-07-01';
            $end_date = $current_year . '-12-31';
        }

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*)
             FROM {$wpdb->prefix}gps_seminar_attendance
             WHERE registration_id = %d
             AND checked_in_at BETWEEN %s AND %s",
            $registration_id,
            $start_date . ' 00:00:00',
            $end_date . ' 23:59:59'
        ));
    }

    /**
     * The bi-annual certificate of a registration for one half of the current
     * year: the latest seminar-cert-… file generated within that half (session
     * certificates share the table but not the file name). Null if none.
     */
    private static function period_certificate($registration, $period) {
        global $wpdb;

        $year  = date('Y');
        $start = $period === 'first_half' ? $year . '-01-01' : $year . '-07-01';
        $end   = $period === 'first_half' ? $year . '-06-30' : $year . '-12-31';

        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_certificates
             WHERE user_id = %d AND event_id = %d
             AND ticket_id IS NULL
             AND certificate_path LIKE %s
             AND generated_at BETWEEN %s AND %s
             ORDER BY generated_at DESC, id DESC LIMIT 1",
            $registration->user_id,
            $registration->seminar_id,
            '%' . $wpdb->esc_like('seminar-cert-') . '%',
            $start . ' 00:00:00',
            $end . ' 23:59:59'
        ));
    }

    /**
     * AJAX: Generate certificate manually
     */
    public static function ajax_generate_certificate() {
        check_ajax_referer('gps_seminars_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $registration_id = (int) $_POST['registration_id'];
        $period = sanitize_text_field($_POST['period'] ?? 'second_half');

        $certificate_path = self::generate_certificate($registration_id, $period);

        if ($certificate_path) {
            wp_send_json_success([
                'certificate_url' => self::get_certificate_url($certificate_path),
            ]);
        } else {
            wp_send_json_error(['message' => __('Failed to generate certificate', 'gps-courses')]);
        }
    }

    /**
     * AJAX: Download certificate
     */
    public static function ajax_download_certificate() {
        check_ajax_referer('gps_seminars_nonce', 'nonce');

        $registration_id = (int) $_GET['registration_id'];
        $registration = Seminar_Registrations::get_registration($registration_id);

        if (!$registration) {
            wp_die(__('Registration not found', 'gps-courses'));
        }

        // Verify user owns this registration or is admin
        if ($registration->user_id != get_current_user_id() && !current_user_can('manage_options')) {
            wp_die(__('Permission denied', 'gps-courses'));
        }

        // Find latest certificate
        global $wpdb;
        $certificate = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_certificates
             WHERE user_id = %d AND event_id = %d
             ORDER BY generated_at DESC LIMIT 1",
            $registration->user_id,
            $registration->seminar_id
        ));

        if (!$certificate || !file_exists($certificate->certificate_path)) {
            wp_die(__('Certificate not found', 'gps-courses'));
        }

        // Serve file
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="gps-seminar-certificate.pdf"');
        readfile($certificate->certificate_path);
        exit;
    }

    /**
     * AJAX: Get seminar registrations with certificate status
     */
    public static function ajax_get_seminar_registrations() {
        check_ajax_referer('gps_seminar_certificates_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $seminar_id = isset($_POST['seminar_id']) ? (int) $_POST['seminar_id'] : 0;
        $period = isset($_POST['period']) ? sanitize_text_field($_POST['period']) : 'second_half';

        if (empty($seminar_id)) {
            wp_send_json_error(['message' => __('Invalid seminar', 'gps-courses')]);
        }

        global $wpdb;

        // Determine date range
        $current_year = date('Y');
        if ($period === 'first_half') {
            $start_date = $current_year . '-01-01';
            $end_date = $current_year . '-06-30';
            $period_label = 'January - June ' . $current_year;
        } else {
            $start_date = $current_year . '-07-01';
            $end_date = $current_year . '-12-31';
            $period_label = 'July - December ' . $current_year;
        }

        // Get all registrations for this seminar with attendance data
        $registrations = $wpdb->get_results($wpdb->prepare(
            "SELECT
                r.id as registration_id,
                r.user_id,
                r.qr_code,
                u.display_name as user_name,
                u.user_email,
                (SELECT COUNT(*)
                 FROM {$wpdb->prefix}gps_seminar_attendance sa
                 WHERE sa.registration_id = r.id
                 AND sa.checked_in_at BETWEEN %s AND %s) as sessions_attended,
                (SELECT SUM(credits_awarded)
                 FROM {$wpdb->prefix}gps_seminar_attendance sa
                 WHERE sa.registration_id = r.id
                 AND sa.checked_in_at BETWEEN %s AND %s) as credits_earned,
                c.certificate_path,
                c.certificate_url,
                c.generated_at as certificate_generated_at,
                c.certificate_sent_at
            FROM {$wpdb->prefix}gps_seminar_registrations r
            INNER JOIN {$wpdb->users} u ON r.user_id = u.ID
            LEFT JOIN (
                SELECT user_id, event_id, MAX(id) AS last_id
                FROM {$wpdb->prefix}gps_certificates
                WHERE ticket_id IS NULL
                AND certificate_path LIKE %s
                AND generated_at BETWEEN %s AND %s
                GROUP BY user_id, event_id
            ) lc ON lc.user_id = r.user_id AND lc.event_id = r.seminar_id
            LEFT JOIN {$wpdb->prefix}gps_certificates c ON c.id = lc.last_id
            WHERE r.seminar_id = %d
            AND r.status = 'active'
            ORDER BY u.display_name ASC",
            $start_date . ' 00:00:00',
            $end_date . ' 23:59:59',
            $start_date . ' 00:00:00',
            $end_date . ' 23:59:59',
            // Certificate of this half: a bi-annual file generated within it
            '%' . $wpdb->esc_like('seminar-cert-') . '%',
            $start_date . ' 00:00:00',
            $end_date . ' 23:59:59',
            $seminar_id
        ));

        // Format the data
        foreach ($registrations as &$reg) {
            $reg->sessions_attended = (int) $reg->sessions_attended;
            $reg->credits_earned = (float) $reg->credits_earned;
            $reg->has_certificate = !empty($reg->certificate_path);
            $reg->eligible_for_certificate = $reg->credits_earned > 0;
        }

        // Sessions of this program held so far in the half (progress bars)
        $today = current_time('Y-m-d');
        $sessions_held = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*)
             FROM {$wpdb->prefix}gps_seminar_sessions
             WHERE seminar_id = %d
             AND session_date BETWEEN %s AND %s",
            $seminar_id,
            $start_date,
            min($end_date, $today)
        ));

        wp_send_json_success([
            'registrations' => $registrations,
            'period_label' => $period_label,
            'sessions_held' => $sessions_held,
        ]);
    }

    /**
     * AJAX: Regenerate certificate
     */
    public static function ajax_regenerate_certificate() {
        check_ajax_referer('gps_seminar_certificates_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $registration_id = isset($_POST['registration_id']) ? (int) $_POST['registration_id'] : 0;
        $period = isset($_POST['period']) ? sanitize_text_field($_POST['period']) : 'second_half';

        if (empty($registration_id)) {
            wp_send_json_error(['message' => __('Invalid registration', 'gps-courses')]);
        }

        $certificate_path = self::generate_certificate($registration_id, $period);

        if ($certificate_path) {
            wp_send_json_success([
                'message' => __('Certificate regenerated successfully', 'gps-courses'),
                'certificate_url' => self::get_certificate_url($certificate_path),
            ]);
        } else {
            wp_send_json_error(['message' => __('Failed to regenerate certificate', 'gps-courses')]);
        }
    }

    /**
     * AJAX: Send certificate
     */
    public static function ajax_send_certificate() {
        check_ajax_referer('gps_seminar_certificates_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $registration_id = isset($_POST['registration_id']) ? (int) $_POST['registration_id'] : 0;
        $period = isset($_POST['period']) ? sanitize_text_field($_POST['period']) : 'second_half';

        if (empty($registration_id)) {
            wp_send_json_error(['message' => __('Invalid registration', 'gps-courses')]);
        }

        $registration = Seminar_Registrations::get_registration($registration_id);
        if (!$registration) {
            wp_send_json_error(['message' => __('Registration not found', 'gps-courses')]);
        }

        // Check if certificate exists: the one of the requested half when the
        // request names a period, else (older callers) the latest one
        global $wpdb;
        if (isset($_POST['period'])) {
            $certificate = self::period_certificate($registration, $period);
        } else {
            $certificate = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}gps_certificates
                 WHERE user_id = %d AND event_id = %d
                 ORDER BY generated_at DESC LIMIT 1",
                $registration->user_id,
                $registration->seminar_id
            ));
        }

        if (!$certificate) {
            // Generate certificate if it doesn't exist
            $certificate_path = self::generate_certificate($registration_id, $period);
            if (!$certificate_path) {
                wp_send_json_error(['message' => __('Failed to generate certificate', 'gps-courses')]);
            }
        } else {
            $certificate_path = $certificate->certificate_path;
        }

        // Determine period label
        $current_year = date('Y');
        $period_label = $period === 'first_half'
            ? 'January - June ' . $current_year
            : 'July - December ' . $current_year;

        // Send certificate email
        $result = self::send_certificate_email($registration_id, $certificate_path, $period_label);

        if ($result) {
            wp_send_json_success([
                'message' => __('Certificate sent successfully', 'gps-courses'),
            ]);
        } else {
            wp_send_json_error(['message' => __('Failed to send certificate', 'gps-courses')]);
        }
    }

    /**
     * AJAX: Bulk send certificates
     */
    public static function ajax_bulk_send_certificates() {
        check_ajax_referer('gps_seminar_certificates_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $registration_ids = isset($_POST['registration_ids']) ? array_map('intval', $_POST['registration_ids']) : [];
        $period = isset($_POST['period']) ? sanitize_text_field($_POST['period']) : 'second_half';

        if (empty($registration_ids)) {
            wp_send_json_error(['message' => __('No registrations selected', 'gps-courses')]);
        }

        $current_year = date('Y');
        $period_label = $period === 'first_half'
            ? 'January - June ' . $current_year
            : 'July - December ' . $current_year;

        $sent_count = 0;
        $failed_count = 0;

        foreach ($registration_ids as $registration_id) {
            $registration = Seminar_Registrations::get_registration($registration_id);
            if (!$registration) {
                $failed_count++;
                continue;
            }

            // Check if certificate exists (of the requested half, as above)
            global $wpdb;
            if (isset($_POST['period'])) {
                $certificate = self::period_certificate($registration, $period);
            } else {
                $certificate = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}gps_certificates
                     WHERE user_id = %d AND event_id = %d
                     ORDER BY generated_at DESC LIMIT 1",
                    $registration->user_id,
                    $registration->seminar_id
                ));
            }

            if (!$certificate) {
                // Generate certificate
                $certificate_path = self::generate_certificate($registration_id, $period);
                if (!$certificate_path) {
                    $failed_count++;
                    continue;
                }
            } else {
                $certificate_path = $certificate->certificate_path;
            }

            // Send email
            if (self::send_certificate_email($registration_id, $certificate_path, $period_label)) {
                $sent_count++;
            } else {
                $failed_count++;
            }
        }

        wp_send_json_success([
            'message' => sprintf(__('Sent %d certificates. %d failed.', 'gps-courses'), $sent_count, $failed_count),
            'sent_count' => $sent_count,
            'failed_count' => $failed_count,
        ]);
    }

    /**
     * AJAX: Bulk regenerate certificates
     */
    public static function ajax_bulk_regenerate_certificates() {
        check_ajax_referer('gps_seminar_certificates_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $registration_ids = isset($_POST['registration_ids']) ? array_map('intval', $_POST['registration_ids']) : [];
        $period = isset($_POST['period']) ? sanitize_text_field($_POST['period']) : 'second_half';

        if (empty($registration_ids)) {
            wp_send_json_error(['message' => __('No registrations selected', 'gps-courses')]);
        }

        $generated_count = 0;
        $failed_count = 0;

        foreach ($registration_ids as $registration_id) {
            if (self::generate_certificate($registration_id, $period)) {
                $generated_count++;
            } else {
                $failed_count++;
            }
        }

        wp_send_json_success([
            'message' => sprintf(__('Generated %d certificates. %d failed.', 'gps-courses'), $generated_count, $failed_count),
            'generated_count' => $generated_count,
            'failed_count' => $failed_count,
        ]);
    }

    /**
     * AJAX: Preview certificate
     */
    public static function ajax_preview_certificate() {
        check_ajax_referer('gps_preview_seminar_certificate', 'nonce');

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
        $preview_settings = isset($_POST['settings']) && is_array($_POST['settings']) ? wp_unslash($_POST['settings']) : [];

        // Clean ALL output buffers before starting to prevent contamination
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        try {
            $pdf = self::new_pdf('Seminar Certificate Preview');

            // The unsaved form values, else what is saved (same renderer as the real PDF)
            $get = function ($key, $default = '') use ($preview_settings) {
                // A cleared size box falls back to the saved size, never 0 pt
                if (array_key_exists($key, $preview_settings) && !is_array($preview_settings[$key])
                    && !('' === $preview_settings[$key] && '_size' === substr($key, -5))) {
                    return $preview_settings[$key];
                }
                return Certificate_Settings::get_seminar($key, $default);
            };

            $year = date('Y');
            self::render_seminar_certificate_content($pdf, [
                'user_name'       => 'John Doe Sample',
                'seminar_title'   => __('GPS Monthly Seminars', 'gps-courses') . ' ' . $year,
                'period'          => 'January - June ' . $year,
                'sessions'        => 5,
                'credits'         => 10,
                'registration_id' => 'PREVIEW-SEM-' . strtoupper(substr(md5(time()), 0, 8)),
                'issue_date'      => date('F j, Y'),
            ], $get);

            // Get PDF as string
            $pdf_content = $pdf->Output('seminar-certificate-preview.pdf', 'S');

            // Set proper headers
            header('Content-Type: application/pdf');
            header('Content-Length: ' . strlen($pdf_content));
            header('Content-Disposition: inline; filename="seminar-certificate-preview.pdf"');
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
}
