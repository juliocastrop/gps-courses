<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Settings
 * GPS Courses › Settings (admin.php?page=gps-settings): one card per section,
 * navigated with &section=<slug>. Every card is its own form posting to
 * options.php with its own settings group, and every option registered in a
 * group is rendered in that group's form: options.php updates ALL options of
 * the posted group, so an option left out of its form would be blanked.
 *
 *   section          group                       options (registered by)
 *   business         gps_general_settings        name, legal name, maps key (here),
 *                                                contact email (Course_Page), address (Seminar_Page)
 *   notifications    gps_notification_settings   gps_notification_emails (here)
 *   test-orders      gps_test_order_settings     gps_test_order_patterns (Test_Orders)
 *   pages            gps_site_pages_settings     template switches (Course_Page, Seminar_Page,
 *                                                About_Page, Contact_Page, Legal_Page,
 *                                                Not_Found_Page, Account_Tabs)
 *   course-defaults  gps_course_page_settings    refund policy, FAQs, sponsors (Course_Page)
 *   seminars         gps_seminar_visibility_settings  gps_seminars_public (Seminar_Visibility)
 *                    gps_seminar_page_settings   moderator, topics, FAQs (Seminar_Page)
 *   tickets          gps_ticket_settings         ticket prefix, product category (here)
 *   audience         (admin-post forms)          topics and roles (Audience_Admin)
 *   reviews          (admin-post forms)          rating aspects, notifications, requests & display (Reviews_Admin)
 *   ghl              (admin-post forms)          GoHighLevel direct sync: switches, pipeline, activity (GHL_Admin)
 */
class Settings {

    const PAGE        = 'gps-settings';
    const OPT_CLEANUP = 'gps_settings_cleanup_v1';

    /** Options no code reads any more (removed from the screen, deleted once). */
    const RETIRED = [
        'gps_ticket_logo', 'gps_ticket_header_text', 'gps_ticket_footer_text', 'gps_qr_code_size', 'gps_ticket_include_qr',
        'gps_credits_enabled', 'gps_credits_require_attendance', 'gps_credits_certificate_template',
        'gps_woo_enable_sync', 'gps_stripe_publishable_key', 'gps_stripe_secret_key',
        'gps_company_phone',
    ];

    const DEFAULT_LEGAL_NAME = 'GPS Dental Training LLC';

    public static function init() {
        // Add admin menu
        add_action('admin_menu', [__CLASS__, 'add_admin_menu']);

        // Register settings
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('admin_init', [__CLASS__, 'cleanup_retired_options']);

        // Enqueue scripts
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_scripts']);
    }

    /**
     * Add admin menu
     */
    public static function add_admin_menu() {
        add_submenu_page(
            'gps-dashboard',
            __('Settings', 'gps-courses'),
            __('Settings', 'gps-courses'),
            'manage_options',
            self::PAGE,
            [__CLASS__, 'render_settings_page']
        );
    }

    /**
     * Register settings
     */
    public static function register_settings() {
        // Business details (Course_Page adds the contact email, Seminar_Page the address)
        register_setting('gps_general_settings', 'gps_company_name', [
            'type' => 'string', 'default' => 'GPS Dental Training',
            'sanitize_callback' => 'sanitize_text_field',
        ]);
        register_setting('gps_general_settings', 'gps_company_legal_name', [
            'type' => 'string', 'default' => self::DEFAULT_LEGAL_NAME,
            'sanitize_callback' => 'sanitize_text_field',
        ]);
        register_setting('gps_general_settings', 'gps_google_maps_api_key', [
            'type' => 'string', 'default' => '',
            'sanitize_callback' => function ($v) { return trim(sanitize_text_field((string) $v)); },
        ]);

        // Purchase notifications
        register_setting('gps_notification_settings', 'gps_notification_emails', [
            'sanitize_callback' => [__CLASS__, 'sanitize_notification_emails'],
        ]);
        // Technical alerts (integrations health, AI Search): the developer only, not the team
        register_setting('gps_notification_settings', 'gps_tech_alert_emails', [
            'sanitize_callback' => [__CLASS__, 'sanitize_notification_emails'],
        ]);

        // Email settings live in Emails › Brand (Email_Hub)

        // Tickets & QR
        register_setting('gps_ticket_settings', 'gps_ticket_prefix', [
            'type' => 'string', 'default' => 'GPST',
            'sanitize_callback' => [__CLASS__, 'sanitize_ticket_prefix'],
        ]);
        register_setting('gps_ticket_settings', 'gps_woo_product_category', [
            'sanitize_callback' => function ($v) { $v = absint($v); return $v ? $v : ''; },
        ]);
    }

    /** One time: delete the options of the removed settings (the Stripe keys among them). */
    public static function cleanup_retired_options() {
        if (get_option(self::OPT_CLEANUP) || !current_user_can('manage_options')) {
            return;
        }
        foreach (self::RETIRED as $opt) {
            delete_option($opt);
        }
        update_option(self::OPT_CLEANUP, '1', false);
    }

    /** Is this request the Settings screen? (By slug: the hook name follows the translated menu title.) */
    protected static function is_screen($hook) {
        return 'gps-courses_page_' . self::PAGE === $hook
            || (is_admin() && isset($_GET['page']) && self::PAGE === $_GET['page']);
    }

    /**
     * Enqueue scripts
     */
    public static function enqueue_scripts($hook) {
        if (!self::is_screen($hook)) {
            return;
        }
        $css = GPSC_PATH . 'assets/css/admin-settings.css';
        $js  = GPSC_PATH . 'assets/js/admin-settings.js';

        wp_enqueue_style('gps-settings-font', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap', [], null);
        wp_enqueue_style('gps-settings', GPSC_URL . 'assets/css/admin-settings.css', ['gps-settings-font'], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
        wp_enqueue_script('gps-settings', GPSC_URL . 'assets/js/admin-settings.js', [], file_exists($js) ? (string) filemtime($js) : GPSC_VERSION, true);

        wp_localize_script('gps-settings', 'gpsSettings', [
            'i18n' => [
                'addEmail'      => __('Add email', 'gps-courses'),
                'addPattern'    => __('Add', 'gps-courses'),
                /* translators: %s: email address or pattern */
                'remove'        => __('Remove %s', 'gps-courses'),
                /* translators: %s: email address or pattern */
                'removed'       => __('%s removed. Save to apply.', 'gps-courses'),
                /* translators: %s: email address or pattern */
                'added'         => __('%s added. Save to apply.', 'gps-courses'),
                /* translators: %s: what was typed */
                'invalidEmail'  => __('"%s" is not a valid email address.', 'gps-courses'),
                /* translators: %s: email address or pattern */
                'duplicate'     => __('%s is already in the list.', 'gps-courses'),
                'noEmails'      => __('No recipients: notifications go to the site admin email.', 'gps-courses'),
                'noPatterns'    => __('No test patterns: no order is marked automatically.', 'gps-courses'),
                'groupContains' => __('Contains', 'gps-courses'),
                'groupDomain'   => __('Whole domain', 'gps-courses'),
                'groupExact'    => __('Exact address', 'gps-courses'),
            ],
        ]);
    }

    /* ============================================================
     * Sections
     * ============================================================ */

    /** slug => [label, short description] in navigation order. */
    public static function sections() {
        return [
            'business'        => [__('Business details', 'gps-courses'), __('Name, email, address, maps', 'gps-courses')],
            'notifications'   => [__('Purchase notifications', 'gps-courses'), __('Who is emailed about orders', 'gps-courses')],
            'test-orders'     => [__('Test orders', 'gps-courses'), __('Kept out of reports', 'gps-courses')],
            'pages'           => [__('Website pages', 'gps-courses'), __('GPS design switches, topic pages', 'gps-courses')],
            'course-defaults' => [__('Course defaults', 'gps-courses'), __('Refund policy, FAQs, sponsors', 'gps-courses')],
            'seminars'        => [__('Monthly Seminars', 'gps-courses'), __('Visibility, moderator, topics, policies', 'gps-courses')],
            'tickets'         => [__('Tickets & QR', 'gps-courses'), __('Code prefix, product category', 'gps-courses')],
            'audience'        => [__('Topics and roles', 'gps-courses'), __('Forms, sign-ups, reports, CRM tags', 'gps-courses')],
            'reviews'         => [__('Course reviews', 'gps-courses'), __('Rating aspects, notifications, display', 'gps-courses')],
            'ghl'             => [__('GoHighLevel', 'gps-courses'), __('Direct sync, pipeline, activity', 'gps-courses')],
        ];
    }

    /** Settings URL for a section. */
    public static function url($section = 'business') {
        return admin_url('admin.php?page=' . self::PAGE . '&section=' . $section);
    }

    /** The section asked for: ?section=, or an old ?tab= link, else Business details. */
    protected static function current_section() {
        $sections = self::sections();
        if (isset($_GET['section'])) {
            $slug = sanitize_key(wp_unslash($_GET['section']));
            if (isset($sections[$slug])) {
                return $slug;
            }
        }
        if (isset($_GET['tab'])) {
            $old = [
                'general'      => 'business',
                'email'        => 'business',
                'tickets'      => 'tickets',
                'credits'      => 'business',
                'woocommerce'  => 'tickets',
                'course_page'  => 'pages',
                'seminar_page' => 'seminars',
            ];
            $tab = sanitize_key(wp_unslash($_GET['tab']));
            if (isset($old[$tab])) {
                return $old[$tab];
            }
        }
        return 'business';
    }

    /**
     * Render settings page
     */
    public static function render_settings_page() {
        $current  = self::current_section();
        $sections = self::sections();
        ?>
        <div class="wrap" id="gps-settings">
            <header class="gps-set-header">
                <p class="gps-set-eyebrow"><?php esc_html_e('GPS Courses', 'gps-courses'); ?></p>
                <h1 class="gps-set-h1"><?php esc_html_e('Settings', 'gps-courses'); ?></h1>
            </header>
            <hr class="wp-header-end">

            <?php settings_errors(); ?>

            <?php if (isset($_GET['tab']) && 'email' === $_GET['tab']) : // Moved to GPS Courses › Emails › Brand ?>
                <div class="notice notice-info inline"><p><?php esc_html_e('Email settings moved to Emails › Brand.', 'gps-courses'); ?> <a href="<?php echo esc_url(admin_url('admin.php?page=gps-email-brand')); ?>"><?php esc_html_e('Open Brand', 'gps-courses'); ?></a></p></div>
            <?php endif; ?>

            <div class="gps-set-layout">
                <div class="gps-set-aside">
                    <nav class="gps-set-nav" aria-label="<?php esc_attr_e('Settings sections', 'gps-courses'); ?>">
                        <ul>
                            <?php foreach ($sections as $slug => $s) : $on = $slug === $current; ?>
                                <li>
                                    <a href="<?php echo esc_url(self::url($slug)); ?>"<?php echo $on ? ' class="is-current" aria-current="page"' : ''; ?>>
                                        <span class="gps-set-nav__label"><?php echo esc_html($s[0]); ?></span>
                                        <span class="gps-set-nav__desc"><?php echo esc_html($s[1]); ?></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </nav>
                    <nav class="gps-set-elsewhere" aria-labelledby="gps-set-elsewhere-title">
                        <p class="gps-set-eyebrow" id="gps-set-elsewhere-title"><?php esc_html_e('Elsewhere', 'gps-courses'); ?></p>
                        <ul>
                            <li><a href="<?php echo esc_url(admin_url('admin.php?page=gps-certificate-settings')); ?>"><?php esc_html_e('Certificates settings', 'gps-courses'); ?></a></li>
                            <li><a href="<?php echo esc_url(admin_url('admin.php?page=gps-email-brand')); ?>"><?php esc_html_e('Emails › Brand', 'gps-courses'); ?></a></li>
                            <li><a href="<?php echo esc_url(admin_url('admin.php?page=gps-ai-search')); ?>"><?php esc_html_e('AI search', 'gps-courses'); ?></a></li>
                        </ul>
                    </nav>
                </div>

                <div class="gps-set-main">
                    <?php
                    switch ($current) {
                        case 'notifications':
                            self::render_notifications();
                            break;
                        case 'test-orders':
                            self::render_test_orders();
                            break;
                        case 'pages':
                            self::render_pages();
                            break;
                        case 'course-defaults':
                            if (class_exists(__NAMESPACE__ . '\\Course_Page')) {
                                Course_Page::render_settings_tab();
                            }
                            break;
                        case 'seminars':
                            if (class_exists(__NAMESPACE__ . '\\Seminar_Visibility')) {
                                Seminar_Visibility::render_settings_card();
                            }
                            if (class_exists(__NAMESPACE__ . '\\Seminar_Page')) {
                                Seminar_Page::render_settings_tab();
                            }
                            break;
                        case 'tickets':
                            self::render_tickets();
                            break;
                        case 'audience':
                            if (class_exists(__NAMESPACE__ . '\\Audience_Admin')) {
                                Audience_Admin::render_settings();
                            }
                            break;
                        case 'reviews':
                            if (class_exists(__NAMESPACE__ . '\\Reviews_Admin')) {
                                Reviews_Admin::render_settings();
                            }
                            break;
                        case 'ghl':
                            if (class_exists(__NAMESPACE__ . '\\GHL_Admin')) {
                                GHL_Admin::render_settings();
                            }
                            break;
                        default:
                            self::render_business();
                    }
                    ?>
                </div>
            </div>
        </div>
        <?php
    }

    /* ============================================================
     * Card helpers (also used by Course_Page and Seminar_Page)
     * ============================================================ */

    public static function card_start($slug, $title, $lead = '') {
        $id = 'gps-set-' . sanitize_html_class($slug);
        echo '<section class="gps-set-card" id="' . esc_attr($id) . '" aria-labelledby="' . esc_attr($id) . '-title">';
        echo '<header class="gps-set-card__head"><h2 id="' . esc_attr($id) . '-title">' . esc_html($title) . '</h2>';
        if ('' !== $lead) {
            echo '<p>' . esc_html($lead) . '</p>';
        }
        echo '</header>';
    }

    public static function card_end() {
        echo '</section>';
    }

    /** Opens a form for one settings group (every option of the group must be in it). */
    public static function form_start($group) {
        echo '<form method="post" action="options.php" class="gps-set-form">';
        settings_fields($group);
        echo '<div class="gps-set-fields">';
    }

    /** Closes the form with its Save button; $extra is trusted HTML shown next to it. */
    public static function form_end($label, $extra = '') {
        echo '</div><div class="gps-set-card__foot">';
        echo '<button type="submit" class="gps-set-btn gps-set-btn--primary">' . esc_html($label) . '</button>';
        echo $extra; // built by the caller with escaped parts
        echo '</div></form>';
    }

    /* ============================================================
     * Business details
     * ============================================================ */

    protected static function render_business() {
        $name     = (string) get_option('gps_company_name', 'GPS Dental Training');
        $legal    = (string) get_option('gps_company_legal_name', self::DEFAULT_LEGAL_NAME);
        $maps_key = (string) get_option('gps_google_maps_api_key', '');
        $pace     = class_exists(__NAMESPACE__ . '\\AI_Search') ? AI_Search::pace_id() : '';

        self::card_start('business', __('Business details', 'gps-courses'), __('Who GPS is on receipts, emails, the website and in AI answers. Each detail is entered once and used everywhere.', 'gps-courses'));
        self::form_start('gps_general_settings');
        ?>
        <div class="gps-set-grid">
            <div class="gps-set-field">
                <label for="gps_company_name"><?php esc_html_e('Public name', 'gps-courses'); ?></label>
                <input type="text" id="gps_company_name" name="gps_company_name" value="<?php echo esc_attr($name); ?>" aria-describedby="gps_company_name-help">
                <p class="gps-set-help" id="gps_company_name-help"><?php esc_html_e('Printed on receipts (the legal name heads their footer). Emails use the sender name in Emails › Brand.', 'gps-courses'); ?></p>
            </div>
            <div class="gps-set-field">
                <label for="gps_company_legal_name"><?php esc_html_e('Legal name', 'gps-courses'); ?></label>
                <input type="text" id="gps_company_legal_name" name="gps_company_legal_name" value="<?php echo esc_attr($legal); ?>" aria-describedby="gps_company_legal_name-help">
                <p class="gps-set-help" id="gps_company_legal_name-help"><?php esc_html_e('The registered company: receipt footer and the organization data search engines and AI assistants read.', 'gps-courses'); ?></p>
            </div>
        </div>

        <?php if (class_exists(__NAMESPACE__ . '\\Course_Page')) : ?>
            <div class="gps-set-field">
                <label for="gps-contact-email"><?php esc_html_e('Public contact email', 'gps-courses'); ?></label>
                <input type="email" id="gps-contact-email" name="<?php echo esc_attr(Course_Page::OPT_CONTACT); ?>" value="<?php echo esc_attr(Course_Page::contact_email()); ?>" autocomplete="off" aria-describedby="gps-contact-email-help">
                <p class="gps-set-help" id="gps-contact-email-help"><?php esc_html_e('The one address published everywhere: course, seminar, contact and About pages, receipts, llms.txt and GIA.', 'gps-courses'); ?></p>
            </div>
        <?php endif; ?>

        <div class="gps-set-field gps-set-field--static">
            <span class="gps-set-label"><?php esc_html_e('Phone', 'gps-courses'); ?></span>
            <p class="gps-set-static"><?php esc_html_e('Not published (email and GIA 24/7 only)', 'gps-courses'); ?></p>
        </div>

        <?php if (class_exists(__NAMESPACE__ . '\\Seminar_Page')) : ?>
            <div class="gps-set-field">
                <label for="gps-seminar-location"><?php esc_html_e('Address', 'gps-courses'); ?></label>
                <textarea id="gps-seminar-location" name="<?php echo esc_attr(Seminar_Page::OPT_LOCATION); ?>" rows="3" aria-describedby="gps-seminar-location-help"><?php echo esc_textarea((string) get_option(Seminar_Page::OPT_LOCATION, Seminar_Page::default_location())); ?></textarea>
                <p class="gps-set-help" id="gps-seminar-location-help"><?php esc_html_e('Three lines: venue name, street address, city / state / ZIP. Also the Monthly Seminars location and the map pin.', 'gps-courses'); ?></p>
            </div>
        <?php endif; ?>

        <div class="gps-set-field">
            <label for="gps_google_maps_api_key"><?php esc_html_e('Google Maps API key', 'gps-courses'); ?></label>
            <input type="text" id="gps_google_maps_api_key" name="gps_google_maps_api_key" value="<?php echo esc_attr($maps_key); ?>" autocomplete="off" spellcheck="false" class="gps-set-mono" aria-describedby="gps_google_maps_api_key-help">
            <p class="gps-set-help" id="gps_google_maps_api_key-help">
                <?php esc_html_e('With a key, course pages show an embedded map (the key needs the "Maps Embed API" enabled) and the Google Maps widget works. Without one, course pages show a "View on Google Maps" card.', 'gps-courses'); ?>
                <a href="https://developers.google.com/maps/documentation/javascript/get-api-key" target="_blank" rel="noopener"><?php esc_html_e('Get an API key', 'gps-courses'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'gps-courses'); ?></span></a>
            </p>
        </div>

        <?php if ('' !== $pace) : ?>
            <div class="gps-set-field gps-set-field--static">
                <span class="gps-set-label"><?php esc_html_e('Accreditation', 'gps-courses'); ?></span>
                <p class="gps-set-static">
                    <?php /* translators: %s: PACE provider ID */ echo esc_html(sprintf(__('PACE Provider ID #%s · FAGD/MAGD credit', 'gps-courses'), $pace)); ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=gps-certificate-settings')); ?>"><?php esc_html_e('Edit in Certificates', 'gps-courses'); ?></a>
                </p>
            </div>
        <?php endif; ?>
        <?php
        self::form_end(__('Save business details', 'gps-courses'));
        self::card_end();
    }

    /* ============================================================
     * Purchase notifications
     * ============================================================ */

    protected static function render_notifications() {
        $test = '';
        if (class_exists(__NAMESPACE__ . '\\Woo') && method_exists(__NAMESPACE__ . '\\Woo', 'send_order_status_test')) {
            $test = '<a class="gps-set-btn gps-set-btn--secondary" href="' . esc_url(wp_nonce_url(admin_url('admin.php?gps_test_email=1&gps_return=settings'), 'gps_test_email')) . '">' . esc_html__('Send a test notification', 'gps-courses') . '</a>';
        }

        self::card_start('notifications', __('Purchase notifications', 'gps-courses'), __('Who is emailed when a course, seminar or session ticket is bought and when a GPS order changes status.', 'gps-courses'));
        self::form_start('gps_notification_settings');
        ?>
        <div class="gps-set-field" data-gps-chips="email">
            <label for="gps_notification_emails"><?php esc_html_e('Recipients', 'gps-courses'); ?></label>
            <textarea id="gps_notification_emails" name="gps_notification_emails" rows="4" class="gps-set-mono" placeholder="info@gpsdentaltraining.com&#10;admin@example.com" aria-describedby="gps_notification_emails-help"><?php echo esc_textarea((string) get_option('gps_notification_emails', '')); ?></textarea>
            <p class="gps-set-help" id="gps_notification_emails-help">
                <?php /* translators: %s: site admin email */ echo esc_html(sprintf(__('One email per line. With none, notifications go to the site admin email (%s).', 'gps-courses'), get_option('admin_email'))); ?>
                <?php if ($test) : ?>
                    <?php esc_html_e('The test sends the order status email of the latest GPS order to the saved recipients: save first if you changed the list.', 'gps-courses'); ?>
                <?php endif; ?>
            </p>
        </div>
        <div class="gps-set-field" data-gps-chips="email" data-gps-chips-empty="<?php /* translators: %s: default developer email */ echo esc_attr(sprintf(__('No recipients: technical alerts go to %s.', 'gps-courses'), self::TECH_ALERT_DEFAULT)); ?>">
            <label for="gps_tech_alert_emails"><?php esc_html_e('Technical alerts', 'gps-courses'); ?></label>
            <textarea id="gps_tech_alert_emails" name="gps_tech_alert_emails" rows="2" class="gps-set-mono" placeholder="<?php echo esc_attr(self::TECH_ALERT_DEFAULT); ?>" aria-describedby="gps_tech_alert_emails-help"><?php echo esc_textarea((string) get_option('gps_tech_alert_emails', '')); ?></textarea>
            <p class="gps-set-help" id="gps_tech_alert_emails-help">
                <?php /* translators: %s: default developer email */ echo esc_html(sprintf(__('GoHighLevel integration alerts and AI Search reports. One email per line. With none, they go to %s. They are never sent to the purchase recipients above.', 'gps-courses'), self::TECH_ALERT_DEFAULT)); ?>
            </p>
        </div>
        <?php
        self::form_end(__('Save recipients', 'gps-courses'), $test);
        self::card_end();
    }

    /* ============================================================
     * Test orders
     * ============================================================ */

    protected static function render_test_orders() {
        if (!class_exists(__NAMESPACE__ . '\\Test_Orders')) {
            return;
        }
        $marked = count(Test_Orders::ids());

        self::card_start('test-orders', __('Test orders', 'gps-courses'), __('Orders placed with these emails are marked as test orders and left out of GPS reports and exports.', 'gps-courses'));
        self::form_start('gps_test_order_settings');
        ?>
        <div class="gps-set-field" data-gps-chips="pattern">
            <label for="<?php echo esc_attr(Test_Orders::OPT); ?>"><?php esc_html_e('Test order emails', 'gps-courses'); ?></label>
            <textarea id="<?php echo esc_attr(Test_Orders::OPT); ?>" name="<?php echo esc_attr(Test_Orders::OPT); ?>" rows="6" class="gps-set-mono" aria-describedby="<?php echo esc_attr(Test_Orders::OPT); ?>-help"><?php echo esc_textarea((string) get_option(Test_Orders::OPT, Test_Orders::DEFAULT_PATTERNS)); ?></textarea>
            <p class="gps-set-help" id="<?php echo esc_attr(Test_Orders::OPT); ?>-help">
                <?php esc_html_e('New orders whose billing email matches one of these are marked as test orders. One per line: an exact email (name@example.com), a whole domain (@example.com) or any part of the address (+gps, juliocastrop@). Orders are never marked by amount: $0 orders are real complimentary seats. You can also mark or unmark orders by hand on the order screen or with the orders list bulk actions.', 'gps-courses'); ?>
            </p>
        </div>
        <div class="gps-set-field gps-set-field--static">
            <span class="gps-set-label"><?php esc_html_e('Marked now', 'gps-courses'); ?></span>
            <p class="gps-set-static">
                <?php /* translators: %s: number of orders */ echo esc_html(sprintf(_n('%s order is marked as a test order.', '%s orders are marked as test orders.', $marked, 'gps-courses'), number_format_i18n($marked))); ?>
                <?php if ($marked) : ?>
                    <a href="<?php echo esc_url(Test_Orders::list_url()); ?>"><?php esc_html_e('View them', 'gps-courses'); ?></a>
                <?php endif; ?>
            </p>
        </div>
        <?php
        self::form_end(__('Save test order emails', 'gps-courses'));
        self::card_end();
    }

    /* ============================================================
     * Website pages
     * ============================================================ */

    /** First published WooCommerce product linked to a monthly seminar, or 0. */
    protected static function seminar_product_id() {
        global $wpdb;
        foreach ((array) $wpdb->get_col("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_gps_seminar_id' AND meta_value <> ''") as $pid) {
            if ('product' === get_post_type((int) $pid) && 'publish' === get_post_status((int) $pid)) {
                return (int) $pid;
            }
        }
        return 0;
    }

    /**
     * The design switches of the site pages, all in the gps_site_pages_settings
     * group: option, saved value, the two choices, a preview link and extras.
     */
    protected static function page_switches() {
        $gps  = __('GPS design', 'gps-courses');
        $rows = [];
        if (class_exists(__NAMESPACE__ . '\\Course_Page')) {
            $course = get_posts(['post_type' => 'gps_event', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'no_found_rows' => true]);
            $rows['course'] = [
                'option'  => Course_Page::OPT_TEMPLATE,
                'value'   => Course_Page::site_mode(),
                'label'   => __('Course pages', 'gps-courses'),
                'desc'    => __('Every course page, built from the course data. A course can override this in its "Page content" tab; ?gps_course_template=1 on any course previews the GPS design (=0 the Elementor page).', 'gps-courses'),
                'choices' => ['elementor' => __('Elementor', 'gps-courses'), 'gps' => $gps],
                'preview' => $course ? add_query_arg(Course_Page::QUERY_ARG, '1', get_permalink($course[0])) : '',
            ];
        }
        if (class_exists(__NAMESPACE__ . '\\Seminar_Page')) {
            $product = self::seminar_product_id();
            $rows['seminar'] = [
                'option'  => Seminar_Page::OPT_TEMPLATE,
                'value'   => Seminar_Page::site_mode(),
                'label'   => __('Monthly Seminars page', 'gps-courses'),
                'desc'    => __('The WooCommerce products linked to a monthly seminar. ?gps_seminar_template=1 on the product address previews the GPS design (=0 the Elementor page).', 'gps-courses'),
                'choices' => ['elementor' => __('Elementor', 'gps-courses'), 'gps' => $gps],
                'preview' => $product ? add_query_arg(Seminar_Page::QUERY_ARG, '1', get_permalink($product)) : '',
            ];
        }
        if (class_exists(__NAMESPACE__ . '\\About_Page')) {
            $about = About_Page::page_id();
            $rows['about'] = [
                'option'  => About_Page::OPT_TEMPLATE,
                'value'   => About_Page::site_mode(),
                'label'   => __('About & faculty profiles', 'gps-courses'),
                'desc'    => __('The About page plus one profile per published Speaker at /team/<name>/. Old profile pages chosen in each speaker redirect to it.', 'gps-courses'),
                'choices' => ['elementor' => __('Elementor', 'gps-courses'), 'gps' => $gps],
                'preview' => $about ? add_query_arg(About_Page::QUERY_ARG, '1', get_permalink($about)) : '',
                'extra'   => 'about',
            ];
        }
        if (class_exists(__NAMESPACE__ . '\\Contact_Page')) {
            $contact = Contact_Page::page_id();
            $rows['contact'] = [
                'option'  => Contact_Page::OPT_TEMPLATE,
                'value'   => Contact_Page::site_mode(),
                'label'   => __('Contact page', 'gps-courses'),
                'desc'    => __('The contact page with the Fluent Forms contact form. Email and address come from Business details.', 'gps-courses'),
                'choices' => ['elementor' => __('Elementor', 'gps-courses'), 'gps' => $gps],
                'preview' => $contact ? add_query_arg(Contact_Page::QUERY_ARG, '1', get_permalink($contact)) : '',
                'extra'   => 'contact',
            ];
        }
        if (class_exists(__NAMESPACE__ . '\\Legal_Page')) {
            $legal = Legal_Page::page_id();
            $rows['legal'] = [
                'option'  => Legal_Page::OPT_TEMPLATE,
                'value'   => Legal_Page::site_mode(),
                'label'   => __('Terms & Privacy', 'gps-courses'),
                'desc'    => __('The privacy policy page (WordPress Settings › Privacy). Its legal text stays editable where it is today; the GPS design splits it into sections with a table of contents and adds the "Our AI assistant (GIA)" section from the GIA settings.', 'gps-courses'),
                'choices' => ['elementor' => __('Elementor', 'gps-courses'), 'gps' => $gps],
                'preview' => $legal ? add_query_arg(Legal_Page::QUERY_ARG, '1', get_permalink($legal)) : '',
            ];
        }
        if (class_exists(__NAMESPACE__ . '\\Not_Found_Page')) {
            $rows['not_found'] = [
                'option'  => Not_Found_Page::OPT_TEMPLATE,
                'value'   => Not_Found_Page::site_mode(),
                'label'   => __('404 page', 'gps-courses'),
                'desc'    => __('Every address that does not exist ("page not found"), inside the site header and footer: search, the next upcoming courses, the topic pages and the contact email. It keeps the real 404 status, so search engines do not index it. Missing addresses are listed in Tools › Not found (404).', 'gps-courses'),
                'choices' => ['theme' => __('Theme', 'gps-courses'), 'gps' => $gps],
                'preview' => Not_Found_Page::preview_url(),
            ];
        }
        if (class_exists(__NAMESPACE__ . '\\Account_Tabs')) {
            $rows['account'] = [
                'option'  => Account_Tabs::OPT,
                'value'   => Account_Tabs::site_mode(),
                'label'   => __('My Account', 'gps-courses'),
                'desc'    => __('GPS design: My Courses, Monthly Seminars and CE Credits & Certificates; My Tickets and Attendance History move into My Courses (their links redirect there). Classic: the 5 table tabs. Administrators can add ?gps_view_as=<user ID> to see a customer\'s tabs.', 'gps-courses'),
                'choices' => ['classic' => __('Classic', 'gps-courses'), 'gps' => $gps],
                'preview' => function_exists('wc_get_account_endpoint_url') ? add_query_arg(Account_Tabs::QUERY_ARG, '1', wc_get_account_endpoint_url('gps-courses')) : '',
            ];
        }
        return $rows;
    }

    protected static function render_pages() {
        $rows = self::page_switches();

        self::card_start('pages', __('Website pages', 'gps-courses'), __('Switch each part of the site between its current page and the GPS design. Changes go live when you save; previews work before that.', 'gps-courses'));
        self::form_start('gps_site_pages_settings');
        echo '<div class="gps-set-switches">';
        foreach ($rows as $key => $row) {
            $id      = 'gps-set-switch-' . $key;
            $live    = 'gps' === $row['value'];
            $choices = $row['choices'];
            $other   = $choices[array_keys($choices)[0]];
            ?>
            <div class="gps-set-switch">
                <div class="gps-set-switch__info">
                    <h3 class="gps-set-switch__title" id="<?php echo esc_attr($id); ?>-title">
                        <?php echo esc_html($row['label']); ?>
                        <span class="gps-set-pill<?php echo $live ? ' is-live' : ''; ?>"><?php echo esc_html($live ? __('GPS design · live', 'gps-courses') : $other); ?></span>
                    </h3>
                    <p class="gps-set-help"><?php echo esc_html($row['desc']); ?></p>
                    <?php if ($row['preview']) : ?>
                        <a class="gps-set-link" href="<?php echo esc_url($row['preview']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Preview the GPS design', 'gps-courses'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'gps-courses'); ?></span></a>
                    <?php endif; ?>
                </div>
                <fieldset class="gps-set-segmented">
                    <legend class="screen-reader-text"><?php /* translators: %s: page name */ echo esc_html(sprintf(__('%s: design', 'gps-courses'), $row['label'])); ?></legend>
                    <?php foreach ($choices as $value => $label) : ?>
                        <label>
                            <input type="radio" name="<?php echo esc_attr($row['option']); ?>" value="<?php echo esc_attr($value); ?>" <?php checked($row['value'], $value); ?>>
                            <span><?php echo esc_html($label); ?></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <?php
                if (!empty($row['extra'])) {
                    self::render_switch_extra($row['extra']);
                }
                ?>
            </div>
            <?php
        }
        echo '</div>';
        self::form_end(__('Save website pages', 'gps-courses'));
        self::card_end();

        self::render_topic_pages();
    }

    /** Extra fields of a switch row (same group as the switches). */
    protected static function render_switch_extra($which) {
        if ('about' === $which) {
            $photos = [
                About_Page::OPT_FACILITY => __('Facility photo (attachment ID)', 'gps-courses'),
                About_Page::OPT_WIDE     => __('Wide photo under the programs (attachment ID)', 'gps-courses'),
            ];
            echo '<div class="gps-set-switch__extra">';
            foreach ($photos as $opt => $label) {
                $val = (int) get_option($opt, 0);
                $fid = 'gps-set-' . str_replace('_', '-', $opt);
                echo '<div class="gps-set-field gps-set-field--inline">';
                echo '<label for="' . esc_attr($fid) . '">' . esc_html($label) . '</label>';
                echo '<span class="gps-set-photo">';
                echo '<input type="number" min="0" id="' . esc_attr($fid) . '" name="' . esc_attr($opt) . '" value="' . (int) $val . '" class="gps-set-input--short">';
                if ($val && wp_attachment_is_image($val)) {
                    echo wp_get_attachment_image($val, [44, 44], false, ['alt' => '', 'class' => 'gps-set-thumb']);
                }
                echo '</span></div>';
            }
            echo '<p class="gps-set-help">' . esc_html__('Hero photo = the About page featured image. The Team = speakers with "Show in The Team" ticked, by their Order. Email and address come from Business details. Attachment IDs are in Media › Library (the item\'s address shows ?item=ID).', 'gps-courses') . '</p>';
            echo '</div>';
        } elseif ('contact' === $which) {
            echo '<div class="gps-set-switch__extra">';
            echo '<div class="gps-set-field gps-set-field--inline">';
            echo '<label for="gps-set-contact-form">' . esc_html__('Fluent Forms form ID', 'gps-courses') . '</label>';
            echo '<input type="number" min="1" id="gps-set-contact-form" name="' . esc_attr(Contact_Page::OPT_FORM) . '" value="' . (int) get_option(Contact_Page::OPT_FORM, Contact_Page::DEFAULT_FORM) . '" class="gps-set-input--short">';
            echo '</div></div>';
        }
    }

    /** Topic pages: which exist and their status (read only). */
    protected static function render_topic_pages() {
        if (!class_exists(__NAMESPACE__ . '\\Topic_Pages')) {
            return;
        }
        self::card_start('topic-pages', __('Topic pages', 'gps-courses'), __('Evergreen pages built from the live course data. Publishing the page is what puts a topic live.', 'gps-courses'));
        ?>
        <div class="gps-set-scroll">
            <table class="gps-set-table">
                <thead>
                    <tr>
                        <th scope="col"><?php esc_html_e('Page', 'gps-courses'); ?></th>
                        <th scope="col"><?php esc_html_e('Status', 'gps-courses'); ?></th>
                        <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Links', 'gps-courses'); ?></span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (Topic_Pages::topics() as $key => $t) :
                        $pid    = Topic_Pages::any_page_id($key);
                        $status = $pid ? get_post_status($pid) : '';
                        if ('publish' === $status) {
                            $pill = ['is-live', __('Published', 'gps-courses')];
                        } elseif ($status) {
                            $obj  = get_post_status_object($status);
                            $pill = ['is-warn', 'draft' === $status || !$obj ? __('Draft', 'gps-courses') : $obj->label];
                        } else {
                            $pill = ['', __('Not created', 'gps-courses')];
                        }
                        ?>
                        <tr>
                            <td>
                                <strong><?php echo esc_html($pid ? get_the_title($pid) : $t['label']); ?></strong>
                                <span class="gps-set-sub"><?php echo esc_html($t['label']); ?> · <code><?php echo esc_html($key); ?></code></span>
                            </td>
                            <td><span class="gps-set-pill <?php echo esc_attr($pill[0]); ?>"><?php echo esc_html($pill[1]); ?></span></td>
                            <td class="gps-set-links">
                                <?php if ('publish' === $status) : ?>
                                    <a href="<?php echo esc_url(get_permalink($pid)); ?>" target="_blank" rel="noopener"><?php esc_html_e('View', 'gps-courses'); ?><span class="screen-reader-text"> <?php echo esc_html($t['label']); ?></span></a>
                                <?php elseif ($pid) : ?>
                                    <a href="<?php echo esc_url(get_preview_post_link($pid)); ?>" target="_blank" rel="noopener"><?php esc_html_e('Preview', 'gps-courses'); ?><span class="screen-reader-text"> <?php echo esc_html($t['label']); ?></span></a>
                                <?php endif; ?>
                                <?php if ($pid && ($edit = get_edit_post_link($pid))) : ?>
                                    <a href="<?php echo esc_url($edit); ?>"><?php esc_html_e('Edit', 'gps-courses'); ?><span class="screen-reader-text"> <?php echo esc_html($t['label']); ?></span></a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="gps-set-help">
            <?php esc_html_e('A course joins a topic by its title, or by a course tag whose slug is the topic key.', 'gps-courses'); ?>
            <?php /* translators: %s: meta key */ echo esc_html(sprintf(__('A page becomes a topic page with the custom field %s set to the topic key.', 'gps-courses'), Topic_Pages::META)); ?>
        </p>
        <?php
        self::card_end();
    }

    /* ============================================================
     * Tickets & QR
     * ============================================================ */

    protected static function render_tickets() {
        $prefix     = (string) get_option('gps_ticket_prefix', 'GPST');
        $categories = taxonomy_exists('product_cat') ? get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]) : [];
        $current    = (int) get_option('gps_woo_product_category', 0);

        self::card_start('tickets', __('Tickets & QR', 'gps-courses'), __('How ticket codes look and where new ticket products go in WooCommerce.', 'gps-courses'));
        self::form_start('gps_ticket_settings');
        ?>
        <div class="gps-set-field">
            <label for="gps_ticket_prefix"><?php esc_html_e('Ticket code prefix', 'gps-courses'); ?></label>
            <input type="text" id="gps_ticket_prefix" name="gps_ticket_prefix" value="<?php echo esc_attr($prefix); ?>" maxlength="12" class="gps-set-input--short gps-set-mono" autocomplete="off" spellcheck="false" data-gps-prefix aria-describedby="gps_ticket_prefix-help">
            <p class="gps-set-help" id="gps_ticket_prefix-help">
                <?php esc_html_e('Starts every new ticket code (the code inside the QR). Letters and numbers only; existing tickets keep their codes.', 'gps-courses'); ?>
                <?php esc_html_e('Example:', 'gps-courses'); ?> <code class="gps-set-example"><span data-gps-prefix-example><?php echo esc_html($prefix); ?></span>-4821-17-0533-9F2C1A</code>
            </p>
        </div>
        <div class="gps-set-field">
            <label for="gps_woo_product_category"><?php esc_html_e('WooCommerce product category', 'gps-courses'); ?></label>
            <select id="gps_woo_product_category" name="gps_woo_product_category" aria-describedby="gps_woo_product_category-help">
                <option value=""><?php esc_html_e('None', 'gps-courses'); ?></option>
                <?php if (is_array($categories)) : foreach ($categories as $category) : ?>
                    <option value="<?php echo (int) $category->term_id; ?>" <?php selected($current, (int) $category->term_id); ?>><?php echo esc_html($category->name); ?></option>
                <?php endforeach; endif; ?>
            </select>
            <p class="gps-set-help" id="gps_woo_product_category-help"><?php esc_html_e('Category given to the WooCommerce product created with each new ticket type.', 'gps-courses'); ?></p>
        </div>
        <?php
        self::form_end(__('Save tickets & QR', 'gps-courses'));
        self::card_end();
    }

    /* ============================================================
     * Sanitizers / getters
     * ============================================================ */

    /** Letters and numbers (max 12); the default when empty. */
    public static function sanitize_ticket_prefix($input) {
        $prefix = substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $input), 0, 12);
        return '' !== $prefix ? $prefix : 'GPST';
    }

    /**
     * Sanitize notification emails textarea input
     * Validates each line as an email, removes invalid ones
     */
    public static function sanitize_notification_emails($input) {
        if (empty($input)) {
            return '';
        }

        $lines = array_map('trim', explode("\n", $input));
        $valid = [];

        foreach ($lines as $line) {
            $email = sanitize_email($line);
            if (is_email($email)) {
                $valid[] = $email;
            }
        }

        return implode("\n", $valid);
    }

    /** Developer who receives technical alerts when no list is saved. */
    const TECH_ALERT_DEFAULT = 'juliocastro@thewebminds.agency';

    /** Recipients of technical alerts (integrations health, AI Search). Never the purchase list. */
    public static function get_tech_alert_emails() {
        $raw    = (string) get_option('gps_tech_alert_emails', '');
        $emails = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $raw)), 'is_email'));
        return $emails ? $emails : [self::TECH_ALERT_DEFAULT];
    }

    /**
     * Get the list of notification email addresses
     * Used by WooCommerce, Session_Tickets, and any other class that sends purchase notifications.
     *
     * @return array List of email addresses
     */
    public static function get_notification_emails() {
        $raw = get_option('gps_notification_emails', '');

        if (empty($raw)) {
            // Fallback to admin email if nothing configured
            return [get_option('admin_email')];
        }

        $emails = array_filter(array_map('trim', explode("\n", $raw)));
        return !empty($emails) ? $emails : [get_option('admin_email')];
    }
}
