<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

class Plugin {

    public static function init() {
        // Autocargar otras clases
        require_once GPSC_PATH . 'includes/class-activator.php';
        require_once GPSC_PATH . 'includes/class-posttypes.php';
        require_once GPSC_PATH . 'includes/class-woocommerce.php';
        require_once GPSC_PATH . 'includes/class-credits.php';
        require_once GPSC_PATH . 'includes/class-order-cancellations.php';
        require_once GPSC_PATH . 'includes/class-tickets.php';
        require_once GPSC_PATH . 'includes/class-tickets-admin.php';
        require_once GPSC_PATH . 'includes/class-schedules.php';
        require_once GPSC_PATH . 'includes/class-qrcode.php';
        require_once GPSC_PATH . 'includes/class-email-catalog.php';
        require_once GPSC_PATH . 'includes/class-emails.php';
        require_once GPSC_PATH . 'includes/class-email-hub.php';
        require_once GPSC_PATH . 'includes/class-error-log.php';
        require_once GPSC_PATH . 'includes/class-admin-screens.php';
        require_once GPSC_PATH . 'includes/class-site-cleanup.php';
        require_once GPSC_PATH . 'includes/class-waitlist.php';
        require_once GPSC_PATH . 'includes/class-elementor.php';
        require_once GPSC_PATH . 'includes/class-attendance.php';
        require_once GPSC_PATH . 'includes/class-shortcodes.php';
        require_once GPSC_PATH . 'includes/class-pdf.php';
        require_once GPSC_PATH . 'includes/class-certificate-settings.php';
        require_once GPSC_PATH . 'includes/class-certificates.php';
        require_once GPSC_PATH . 'includes/class-certificate-validation.php';
        require_once GPSC_PATH . 'includes/class-reports.php';
        require_once GPSC_PATH . 'includes/class-test-orders.php';
        // GoHighLevel: keep test data out of the WooCommerce webhooks, daily connection check
        require_once GPSC_PATH . 'includes/class-ghl-guard.php';
        require_once GPSC_PATH . 'includes/class-integrations-health.php';
        require_once GPSC_PATH . 'includes/class-lc-keepalive.php';
        // GoHighLevel direct sync: API client, event queue, Settings › GoHighLevel
        require_once GPSC_PATH . 'includes/class-ghl-client.php';
        require_once GPSC_PATH . 'includes/class-ghl-sync.php';
        require_once GPSC_PATH . 'includes/class-ghl-admin.php';
        require_once GPSC_PATH . 'includes/class-ghl-nightly.php';
        require_once GPSC_PATH . 'includes/class-report-data.php';
        require_once GPSC_PATH . 'includes/class-report-exports.php';
        require_once GPSC_PATH . 'includes/class-reports-dashboard.php';
        require_once GPSC_PATH . 'includes/class-settings.php';
        require_once GPSC_PATH . 'includes/class-api.php';
        require_once GPSC_PATH . 'includes/class-debug-helper.php';
        // require_once GPSC_PATH . 'includes/class-cart-debug.php'; // Disabled - only for troubleshooting

        // Monthly Seminars
        require_once GPSC_PATH . 'includes/class-seminars.php';
        require_once GPSC_PATH . 'includes/class-seminar-registrations.php';
        require_once GPSC_PATH . 'includes/class-seminar-attendance.php';
        require_once GPSC_PATH . 'includes/class-seminar-notifications.php';
        require_once GPSC_PATH . 'includes/class-seminar-certificates.php';
        require_once GPSC_PATH . 'includes/class-seminar-waitlist.php';
        require_once GPSC_PATH . 'includes/class-session-tickets.php';
        require_once GPSC_PATH . 'includes/class-qr-tracker.php';
        require_once GPSC_PATH . 'includes/class-qr-promotional.php';
        require_once GPSC_PATH . 'includes/class-qr-dashboard.php';
        require_once GPSC_PATH . 'includes/class-coupon-labels.php';
        require_once GPSC_PATH . 'includes/class-discount-notes.php';
        require_once GPSC_PATH . 'includes/class-receipts.php';
        require_once GPSC_PATH . 'includes/class-registration-guard.php';
        require_once GPSC_PATH . 'includes/class-fluentform-login.php';
        require_once GPSC_PATH . 'includes/class-account-auth.php';
        require_once GPSC_PATH . 'includes/class-account-dashboard.php';
        require_once GPSC_PATH . 'includes/class-course-catalog.php';
        require_once GPSC_PATH . 'includes/class-course-stage.php';
        require_once GPSC_PATH . 'includes/class-editions.php';
        require_once GPSC_PATH . 'includes/class-editions-admin.php';
        require_once GPSC_PATH . 'includes/class-event-calendar.php';
        require_once GPSC_PATH . 'includes/class-interest-list.php';
        require_once GPSC_PATH . 'includes/class-hero-slider.php';
        require_once GPSC_PATH . 'includes/class-home-sections.php';
        require_once GPSC_PATH . 'includes/class-course-page.php';
        require_once GPSC_PATH . 'includes/class-seminar-page.php';
        require_once GPSC_PATH . 'includes/class-seminar-visibility.php';
        require_once GPSC_PATH . 'includes/class-contact-page.php';
        require_once GPSC_PATH . 'includes/class-about-page.php';
        require_once GPSC_PATH . 'includes/class-topic-pages.php';
        // Audience: topics & roles, topic sign-ups, Reports › Audience, course announcements
        require_once GPSC_PATH . 'includes/class-audience-topics.php';
        require_once GPSC_PATH . 'includes/class-audience-signup.php';
        require_once GPSC_PATH . 'includes/class-audience-report.php';
        require_once GPSC_PATH . 'includes/class-audience-announce.php';
        require_once GPSC_PATH . 'includes/class-audience-admin.php';
        require_once GPSC_PATH . 'includes/class-page-faqs.php';
        require_once GPSC_PATH . 'includes/class-ai-suggest.php';
        require_once GPSC_PATH . 'includes/class-legal-page.php';
        require_once GPSC_PATH . 'includes/class-meta-descriptions.php';
        require_once GPSC_PATH . 'includes/class-not-found-page.php';
        require_once GPSC_PATH . 'includes/class-not-found-log.php';
        require_once GPSC_PATH . 'includes/class-account-tabs.php';
        // Course reviews: data, the /review/<token>/ page, admin screen and settings
        require_once GPSC_PATH . 'includes/class-reviews.php';
        require_once GPSC_PATH . 'includes/class-review-page.php';
        require_once GPSC_PATH . 'includes/class-reviews-admin.php';
        require_once GPSC_PATH . 'includes/class-admin-menu.php';
        require_once GPSC_PATH . 'includes/class-admin-lists.php';
        require_once GPSC_PATH . 'includes/class-ticket-types-admin.php';
        require_once GPSC_PATH . 'includes/class-cpt-editors.php';
        require_once GPSC_PATH . 'includes/class-ai-search.php';
        require_once GPSC_PATH . 'includes/class-ai-search-score.php';
        require_once GPSC_PATH . 'includes/class-ai-search-admin.php';
        require_once GPSC_PATH . 'includes/class-shop-cart.php';
        require_once GPSC_PATH . 'includes/class-shop-checkout.php';
        require_once GPSC_PATH . 'includes/public-api.php';

        require_once GPSC_PATH . 'includes/helpers.php';

        // Check for DB updates on plugin version change
        $stored_version = get_option('gps_courses_db_version', '0');
        if (version_compare($stored_version, GPSC_VERSION, '<')) {
            Activator::maybe_create_tables();
            update_option('gps_courses_db_version', GPSC_VERSION);
        }

        // Hooks base
        add_action('init', [__CLASS__, 'register']);
        add_action('admin_init', [Activator::class, 'handle_recreate_tables_request']);
        add_action('admin_notices', [Activator::class, 'show_recreate_tables_notice']);
        Posttypes::init();
        Tickets::init();
        Tickets_Admin::init();
        Order_Cancellations::init();
        Schedules::init();
        Emails::init();
        // Emails › All emails / Brand / Schedule replace Email Branding, Email
        // Templates and Seminar Notifications (old URLs redirect there)
        Email_Hub::init();
        Error_Log::init();
        Admin_Screens::init();
        Site_Cleanup::init();
        Waitlist::init();
        Elementor_Integration::init();
        Attendance::init();
        Shortcodes::init();
        PDF_Generator::init();
        Certificate_Settings::init();
        Certificates::init();
        Certificate_Validation::init();
        Reports::init();
        // Reports dashboard: test orders, data layer, exports center
        Test_Orders::init();
        GHL_Guard::init();           // GHL webhooks: no test orders / customers, no unpublished products
        Integrations_Health::init(); // daily LeadConnector + webhooks check, integrations_alert email
        LC_Keepalive::init();        // refreshes LeadConnector's OAuth tokens twice a day so its connection does not expire
        GHL_Sync::init();            // site events → queued GoHighLevel updates (Action Scheduler), inbound opt-out webhook
        GHL_Admin::init();           // Settings › GoHighLevel, course editor "GoHighLevel course tag"
        GHL_Nightly::init();         // daily: legacy GHL tags → current ones, Email DND in GHL → opt-out on the site
        Report_Data::init();
        Report_Exports::init();
        Reports_Dashboard::init();
        Settings::init();
        API::init();
        Debug_Helper::init();
        // Cart_Debug::init(); // Disabled - only for troubleshooting

        // Initialize Monthly Seminars
        Seminars::init();
        Seminar_Registrations::init();
        Seminar_Attendance::init();
        Seminar_Notifications::init();
        Seminar_Certificates::init();
        Seminar_Waitlist::init();
        Session_Tickets::init();
        QR_Tracker::init();
        QR_Promotional::init();
        QR_Dashboard::init();
        Coupon_Labels::init();
        Discount_Notes::init();
        Receipts::init();
        Registration_Guard::init();
        Fluentform_Login::init();
        Account_Auth::init();
        Account_Dashboard::init();
        Course_Catalog::init();
        Course_Stage::init();
        // Course editions (child gps_event posts): mirror, resolve, hide from the public site
        Editions::init();
        Editions_Admin::init(); // Editions tab, edition editor, Add edition / Resync
        Event_Calendar::init();
        Interest_List::init();
        Hero_Slider::init();
        Home_Sections::init();
        Course_Page::init();
        Seminar_Page::init();
        Seminar_Visibility::init(); // Settings › Monthly Seminars › Public visibility: pause the program on the public site
        Contact_Page::init();
        About_Page::init(); // About page + faculty profiles (/team/<name>/)
        Topic_Pages::init(); // Explore by topic: evergreen topic pages built from the course data
        // Audience: one topic/role list for the forms, sign-ups, reports and announcements
        Audience_Topics::init();
        Audience_Report::init(); // cron rebuild of the cached people list
        Audience_Signup::init();
        Audience_Announce::init();
        Audience_Admin::init();
        Page_Faqs::init(); // Questions & answers on Home (GPS FAQ widget), About and Contact
        AI_Suggest::init(); // Course editor: AI drafts of summary, FAQs, meta description, alt texts (GIA's Gemini)
        Legal_Page::init(); // Terms & Privacy page in the GPS design (+ the GIA privacy section)
        Meta_Descriptions::init(); // Yoast meta description: fallbacks for pages without one, long ones cut at 160
        Not_Found_Page::init(); // Branded 404 page inside the theme (Settings › Website pages › 404 page)
        Not_Found_Log::init();  // Tools › Not found (404): every front-end 404, for redirects
        Account_Tabs::init(); // My Account: My Courses, Monthly Seminars, CE Credits & Certificates
        Reviews::init();       // Course reviews: requests on certificate sent, course page section, schema, featured shortcode
        Review_Page::init();   // /review/<token>/: the signed review form (no login needed)
        Reviews_Admin::init(); // Courses › Reviews moderation, Settings › Course reviews, course editor box
        Admin_Menu::init();
        Admin_Lists::init();
        Ticket_Types_Admin::init(); // Ticket types: grouped list, editor in the GPS admin look, Duplicate
        CPT_Editors::init(); // Agenda, speaker and sponsor edit screens in the GPS admin look
        AI_Search::init();
        AI_Search_Admin::init();
        Shop_Cart::init();
        Shop_Checkout::init();

        Woo::hooks();

        // One shared look for every form on the site (Fluent Forms, WooCommerce
        // account forms, GPS waitlist, email verification code). Late priority
        // so it loads after the plugins' own stylesheets.
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_form_styles'], 100);
    }

    public static function register() {
        Posttypes::register();
    }

    public static function enqueue_form_styles() {
        $file = GPSC_PATH . 'assets/css/gps-forms.css';
        // Version by file time so caches pick up every CSS change.
        $ver  = file_exists($file) ? (string) filemtime($file) : GPSC_VERSION;
        wp_enqueue_style('gps-forms', GPSC_URL . 'assets/css/gps-forms.css', [], $ver);
    }
}
