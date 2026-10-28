<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Styles for the small admin screens that sit in the GPS look:
 *   - the tool pages (Orders Diagnostic, Registration Guard, Error log, Debug info),
 *   - the GPS boxes on the WooCommerce order edit screen (HPOS and legacy),
 *   - the GPS taxonomies (edit-tags.php / term.php),
 * and the redirect of the old GPS Courses landing page (page=gps-dashboard).
 *
 * Every asset is enqueued only on its own screen.
 */
class Admin_Screens {

    const TOOL_PAGES = ['gps-orders-diagnostic', 'gps-registration-guard', 'gps-error-log', 'gps-404-log', 'gps-debug'];
    const TAXONOMIES = ['gps_event_category', 'gps_event_tag', 'gps_course_program'];

    public static function init() {
        add_action('admin_init', [__CLASS__, 'redirect_landing']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
        add_filter('admin_body_class', [__CLASS__, 'body_class']);
    }

    /**
     * The old landing page was a list of links; the Reports dashboard replaces
     * it. The slug stays registered (it is the parent of the menu) so
     * bookmarks keep working: they land on the dashboard.
     */
    public static function redirect_landing() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only
        if (!isset($_GET['page']) || 'gps-dashboard' !== sanitize_key(wp_unslash($_GET['page']))) {
            return;
        }
        if (wp_doing_ajax() || !current_user_can('manage_options')) {
            return;
        }
        wp_safe_redirect(admin_url('admin.php?page=gps-reports'));
        exit;
    }

    protected static function ver($rel) {
        $file = GPSC_PATH . $rel;
        return file_exists($file) ? (string) filemtime($file) : GPSC_VERSION;
    }

    /** The Inter font and the shared GPS admin look. */
    protected static function base_look() {
        wp_enqueue_style('gps-tools-font', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap', [], null);
        wp_enqueue_style('gps-settings', GPSC_URL . 'assets/css/admin-settings.css', ['gps-tools-font'], self::ver('assets/css/admin-settings.css'));
    }

    public static function is_tool_page() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only
        return isset($_GET['page']) && in_array(sanitize_key(wp_unslash($_GET['page'])), self::TOOL_PAGES, true);
    }

    /** The edit screen of one order (legacy post screen or HPOS). */
    public static function is_order_edit($screen) {
        if (!$screen) {
            return false;
        }
        if ('shop_order' === $screen->id) {
            return true; // legacy: post.php?post=N&action=edit / post-new.php
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only
        $action = isset($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : '';
        return 'woocommerce_page_wc-orders' === $screen->id && in_array($action, ['edit', 'new'], true);
    }

    public static function is_taxonomy_screen($screen) {
        return $screen
            && in_array($screen->base, ['edit-tags', 'term'], true)
            && in_array((string) $screen->taxonomy, self::TAXONOMIES, true);
    }

    public static function enqueue($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (self::is_tool_page()) {
            self::base_look();
            wp_enqueue_style('gps-admin-tools', GPSC_URL . 'assets/css/admin-tools.css', ['gps-settings'], self::ver('assets/css/admin-tools.css'));
            return;
        }

        if (self::is_order_edit($screen)) {
            wp_enqueue_style('gps-order-metaboxes', GPSC_URL . 'assets/css/admin-order-metaboxes.css', [], self::ver('assets/css/admin-order-metaboxes.css'));
            return;
        }

        if (self::is_taxonomy_screen($screen)) {
            wp_enqueue_style('gps-tools-font', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap', [], null);
            wp_enqueue_style('gps-admin-taxonomies', GPSC_URL . 'assets/css/admin-taxonomies.css', ['gps-tools-font'], self::ver('assets/css/admin-taxonomies.css'));
        }
    }

    public static function body_class($classes) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (self::is_taxonomy_screen($screen)) {
            $classes .= ' gps-tax-screen';
        }
        return $classes;
    }
}
