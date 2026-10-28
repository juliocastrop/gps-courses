<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Branded "page not found" page (templates/page-404.php), rendered inside the
 * theme (site header and footer) for every front-end 404: search, the next
 * upcoming courses from the live catalog (gpsc_catalog()), the published topic
 * pages and the public contact email.
 *
 * WordPress keeps sending the real 404 status (handle_404) and Yoast keeps its
 * noindex: this class only swaps the template. Nothing is added to the cache
 * rules (FlyingPress does not cache 404 responses).
 *
 * Reversible: Settings › Website pages › "404 page" = GPS design (default) |
 * Theme; administrators preview any missing address with ?gps_404_template=1 / =0.
 */
class Not_Found_Page {

    const QUERY_ARG    = 'gps_404_template';
    const OPT_TEMPLATE = 'gps_404_template'; // gps | theme
    const MAX_COURSES  = 3;

    /** @var bool|null */
    protected static $use = null;

    public static function init() {
        add_filter('template_include', [__CLASS__, 'template'], 99);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets'], 110);
        add_filter('body_class', [__CLASS__, 'body_class']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
    }

    /* ============================================================
     * Routing
     * ============================================================ */

    public static function site_mode() {
        return 'theme' === get_option(self::OPT_TEMPLATE, 'gps') ? 'theme' : 'gps';
    }

    /** ?gps_404_template=1 / =0 for administrators, else null. */
    public static function preview_flag() {
        if (!isset($_GET[self::QUERY_ARG]) || !current_user_can('manage_options')) {
            return null;
        }
        return '0' !== sanitize_key(wp_unslash($_GET[self::QUERY_ARG]));
    }

    public static function is_active() {
        if (null !== self::$use) {
            return self::$use;
        }
        if (!did_action('wp')) {
            return false;
        }
        if (!is_404() || is_embed() || is_admin()) {
            return self::$use = false;
        }
        if (isset($_GET['elementor-preview'])) {
            return self::$use = false;
        }
        $preview = self::preview_flag();
        $use     = null !== $preview ? $preview : 'gps' === self::site_mode();
        return self::$use = (bool) apply_filters('gpsc_404_page_template', $use);
    }

    public static function template($template) {
        if (!self::is_active()) {
            return $template;
        }
        $ours = GPSC_PATH . 'templates/page-404.php';
        return file_exists($ours) ? $ours : $template;
    }

    public static function body_class($classes) {
        if (self::is_active()) {
            $classes[] = 'gps-404-page';
        }
        return $classes;
    }

    public static function enqueue_assets() {
        if (!self::is_active()) {
            return;
        }
        $deps    = wp_style_is('gps-forms', 'registered') ? ['gps-forms'] : [];
        $catalog = GPSC_PATH . 'assets/css/gps-catalog.css';
        $css     = GPSC_PATH . 'assets/css/gps-404.css';
        wp_enqueue_style('gps-catalog', GPSC_URL . 'assets/css/gps-catalog.css', $deps, file_exists($catalog) ? (string) filemtime($catalog) : GPSC_VERSION);
        wp_enqueue_style('gps-404', GPSC_URL . 'assets/css/gps-404.css', ['gps-catalog'], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
    }

    public static function register_settings() {
        register_setting('gps_site_pages_settings', self::OPT_TEMPLATE, [
            'type' => 'string', 'default' => 'gps',
            'sanitize_callback' => function ($v) { return 'theme' === $v ? 'theme' : 'gps'; },
        ]);
    }

    /** A missing address that previews the GPS design (Settings › Website pages). */
    public static function preview_url() {
        return add_query_arg(self::QUERY_ARG, '1', home_url('/gps-page-not-found-preview/'));
    }

    /* ============================================================
     * Content
     * ============================================================ */

    /**
     * The next upcoming courses as Course_Catalog::render_card() rows: from the
     * cached live catalog, soonest first, not yet started, registration not closed.
     *
     * @param array|null $catalog gpsc_catalog() result (tests pass their own)
     */
    public static function courses($catalog = null) {
        if (null === $catalog) {
            $catalog = function_exists('gpsc_catalog') ? gpsc_catalog() : [];
        }
        $today = current_time('Y-m-d');
        $out   = [];
        foreach ((array) ($catalog['courses'] ?? []) as $c) {
            if (!is_array($c) || empty($c['id']) || empty($c['url'])) {
                continue;
            }
            $status = (string) ($c['status'] ?? '');
            if (!in_array($status, ['open', 'sold_out', 'soon'], true)) {
                continue; // 'closed': every ticket's sale ended
            }
            if (!empty($c['start']) && (string) $c['start'] < $today) {
                continue; // already running
            }
            $out[] = [
                'id'       => (int) $c['id'],
                'title'    => (string) ($c['title'] ?? ''),
                'url'      => (string) $c['url'],
                'image'    => (string) get_the_post_thumbnail_url((int) $c['id'], 'medium_large'),
                'excerpt'  => '', // compact cards
                'category' => (string) ($c['category'] ?? ''),
                'ce'       => (float) ($c['ce'] ?? 0),
                'start'    => (string) ($c['start'] ?? ''),
                'end'      => (string) ($c['end'] ?? ''),
                'when'     => (string) ($c['when'] ?? ''),
                'venue'    => (string) ($c['venue'] ?? ''),
                'city'     => (string) ($c['city'] ?? ''),
                'price'    => isset($c['price']) && null !== $c['price'] ? (float) $c['price'] : null,
                'status'   => $status,
            ];
            if (count($out) >= self::MAX_COURSES) {
                break;
            }
        }
        return $out;
    }

    /** Published topic pages (the seminar topic is left out while the program is hidden), then the hub. */
    public static function topics() {
        if (!class_exists(__NAMESPACE__ . '\\Topic_Pages')) {
            return [];
        }
        $out = [];
        foreach (Topic_Pages::published() as $key => $t) {
            $out[] = ['label' => (string) $t['label'], 'url' => (string) $t['url']];
        }
        if ($out && ($hub = Topic_Pages::url('hub'))) {
            $out[] = ['label' => __('All topics', 'gps-courses'), 'url' => $hub];
        }
        return $out;
    }

    /** A content block that can never white-screen a 404: any error gives an empty list. */
    protected static function safe($method) {
        try {
            $r = self::$method();
            return is_array($r) ? $r : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Everything the template needs. */
    public static function data() {
        $contact = class_exists(__NAMESPACE__ . '\\Contact_Page') && Contact_Page::page_id() ? get_permalink(Contact_Page::page_id()) : home_url('/contact/');
        return apply_filters('gpsc_404_page_data', [
            'search'  => home_url('/'),
            'courses_url' => get_post_type_archive_link('gps_event') ?: home_url('/courses/'),
            'home'    => home_url('/'),
            'contact' => $contact,
            'email'   => class_exists(__NAMESPACE__ . '\\Course_Page') ? Course_Page::contact_email() : (string) get_option('admin_email'),
            'gia'     => defined('WCRP_VERSION'), // GIA (the site assistant) is active
            'courses' => self::safe('courses'),
            'topics'  => self::safe('topics'),
        ]);
    }
}
