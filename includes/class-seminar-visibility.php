<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * "Monthly Seminars visible to the public" (Settings › Monthly Seminars,
 * option gps_seminars_public, default 'yes'; read with Seminars::is_public()).
 *
 * 'no' pauses the program on the PUBLIC site only. Every hook here returns
 * early while the setting is 'yes', so the site is unchanged then. With 'no':
 *   - the seminar product, its single-session ticket products, gps_seminar
 *     posts / archive and the dental-study-club topic page 302 to /courses/
 *     (administrators and shop managers are not redirected: they can preview)
 *   - those products are not purchasable, not visible in the shop, cross-sells,
 *     up-sells or related products; the cart drops them with a notice and the
 *     checkout refuses them
 *   - menu items pointing at them are dropped (with their sub-items)
 *   - the Seminar Promo / Seminar Registration / Seminar Schedule widgets do not
 *     render; Seminar Progress only for people with a seminar registration
 *   - the Yoast (and core) sitemaps leave them out
 *   - My Account › Monthly Seminars stays only for people with a seminar
 *     registration or a single-session ticket (their progress, QR and
 *     certificates keep working)
 * Other surfaces (catalog, home, calendar, topic pages, FAQs, About/Contact,
 * llms.txt, the GIA API) check Seminars::is_public() where they build their data.
 * Data, admin screens, check-in, certificates and registrants' emails are untouched.
 */
class Seminar_Visibility {

    const GROUP = 'gps_seminar_visibility_settings'; // Settings › Monthly Seminars › Public visibility

    /** Widgets that only sell or promote the program. */
    const PROMO_WIDGETS = ['gps-seminar-promo', 'seminar-registration', 'seminar-schedule'];

    /**
     * Stock phrases about the program inside longer copy (Elementor defaults
     * stored in widget settings): phrase => what replaces it while paused.
     */
    const PHRASES = [
        'hands-on courses and monthly seminars' => 'hands-on courses',
        'Every course and seminar awards'       => 'Every course awards',
    ];

    /** @var int[]|null */
    protected static $product_ids = null;

    /** @var string[]|null normalised paths */
    protected static $paths = null;

    /** @var array<int, bool> */
    protected static $access = [];

    public static function init() {
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('update_option_' . Seminars::OPT_PUBLIC, [__CLASS__, 'changed'], 10, 0);
        add_action('add_option_' . Seminars::OPT_PUBLIC, [__CLASS__, 'changed'], 10, 0);

        // Pages: before Site_Cleanup (3), Seminar_Page (5) and the account redirects
        add_action('template_redirect', [__CLASS__, 'redirect'], 0);
        add_action('template_redirect', [__CLASS__, 'account_endpoint'], 15);

        // WooCommerce
        add_filter('woocommerce_is_purchasable', [__CLASS__, 'purchasable'], 99, 2);
        add_filter('woocommerce_variation_is_purchasable', [__CLASS__, 'purchasable'], 99, 2);
        add_filter('woocommerce_add_to_cart_validation', [__CLASS__, 'add_to_cart_validation'], 99, 2);
        add_action('woocommerce_check_cart_items', [__CLASS__, 'remove_from_cart'], 1);
        add_action('woocommerce_after_checkout_validation', [__CLASS__, 'checkout_validation'], 10, 2);
        add_filter('woocommerce_product_is_visible', [__CLASS__, 'product_visible'], 99, 2);
        add_action('woocommerce_product_query', [__CLASS__, 'shop_query']);
        add_filter('woocommerce_cart_crosssell_ids', [__CLASS__, 'drop_ids']);
        add_filter('woocommerce_product_get_cross_sell_ids', [__CLASS__, 'drop_ids']);
        add_filter('woocommerce_product_get_upsell_ids', [__CLASS__, 'drop_ids']);
        add_filter('woocommerce_related_products', [__CLASS__, 'drop_ids']);

        // Seminar waitlist sign-up (its form lives on the hidden product page)
        add_action('wp_ajax_gps_join_seminar_waitlist', [__CLASS__, 'block_waitlist'], 1);
        add_action('wp_ajax_nopriv_gps_join_seminar_waitlist', [__CLASS__, 'block_waitlist'], 1);

        // Site search
        add_action('pre_get_posts', [__CLASS__, 'search_query']);

        // Menus (Elementor's Nav Menu widget renders through wp_nav_menu() too)
        add_filter('wp_nav_menu_objects', [__CLASS__, 'menu_items'], 20, 2);

        // Sitemaps
        add_filter('wpseo_exclude_from_sitemap_by_post_ids', [__CLASS__, 'sitemap_exclude_ids'], 20);
        add_filter('wpseo_sitemap_exclude_post_type', [__CLASS__, 'sitemap_exclude_post_type'], 20, 2);
        add_filter('wp_sitemaps_post_types', [__CLASS__, 'core_sitemap_post_types'], 20);
        add_filter('wp_sitemaps_posts_query_args', [__CLASS__, 'core_sitemap_args'], 20, 2);

        // My Account
        add_filter('woocommerce_account_menu_items', [__CLASS__, 'account_menu'], 99);

        // Elementor widgets
        add_filter('elementor/frontend/widget/should_render', [__CLASS__, 'widget_should_render'], 10, 2);
        add_filter('elementor/widget/render_content', [__CLASS__, 'widget_content'], 10, 2);
    }

    /* ============================================================
     * Setting
     * ============================================================ */

    public static function register_settings() {
        register_setting(self::GROUP, Seminars::OPT_PUBLIC, [
            'type'              => 'string',
            'default'           => 'yes',
            'sanitize_callback' => function ($v) { return 'no' === $v ? 'no' : 'yes'; },
        ]);
    }

    /** Settings › Monthly Seminars: its own card and form (the group holds this one option). */
    public static function render_settings_card() {
        $public = Seminars::is_public();
        $id     = 'gps-set-switch-seminars-public';
        Settings::card_start('seminars-public', __('Public visibility', 'gps-courses'), __('Pause or drop the Monthly Seminars program without touching its data.', 'gps-courses'));
        Settings::form_start(self::GROUP);
        ?>
        <div class="gps-set-switches">
            <div class="gps-set-switch">
                <div class="gps-set-switch__info">
                    <h3 class="gps-set-switch__title" id="<?php echo esc_attr($id); ?>-title">
                        <?php esc_html_e('Monthly Seminars visible to the public', 'gps-courses'); ?>
                        <span class="gps-set-pill<?php echo $public ? ' is-live' : ' is-warn'; ?>"><?php echo $public ? esc_html__('Visible', 'gps-courses') : esc_html__('Hidden', 'gps-courses'); ?></span>
                    </h3>
                    <p class="gps-set-help" id="<?php echo esc_attr($id); ?>-help"><?php
                        /* translators: %s: URL visitors are sent to */
                        echo esc_html(sprintf(__('Hidden: the program leaves every public page (catalog, home, calendar, menus, topic pages, FAQs, llms.txt, sitemaps, GIA) and cannot be bought; its product and study-club pages redirect to %s. Admin, data, check-in, certificates and current registrants\' My Account tab and emails keep working.', 'gps-courses'), home_url('/courses/')));
                    ?></p>
                </div>
                <fieldset class="gps-set-segmented" aria-describedby="<?php echo esc_attr($id); ?>-help">
                    <legend class="screen-reader-text"><?php esc_html_e('Monthly Seminars visible to the public', 'gps-courses'); ?></legend>
                    <?php foreach (['yes' => __('Visible', 'gps-courses'), 'no' => __('Hidden', 'gps-courses')] as $value => $label) : ?>
                        <label>
                            <input type="radio" name="<?php echo esc_attr(Seminars::OPT_PUBLIC); ?>" value="<?php echo esc_attr($value); ?>" <?php checked($public ? 'yes' : 'no', $value); ?>>
                            <span><?php echo esc_html($label); ?></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
            </div>
        </div>
        <?php
        Settings::form_end(__('Save visibility', 'gps-courses'));
        Settings::card_end();
    }

    /** The setting changed: refresh everything built from it (catalog, llms.txt, calendar, cached pages). */
    public static function changed() {
        self::$product_ids = null;
        self::$paths       = null;
        if (class_exists(__NAMESPACE__ . '\\Course_Catalog')) {
            Course_Catalog::bump(); // gpsc_catalog(), llms.txt, topic pages (they purge on the bump)
        }
        if (class_exists(__NAMESPACE__ . '\\Seminar_Page')) {
            Seminar_Page::purge_pages();
        }
        if (class_exists(__NAMESPACE__ . '\\Event_Calendar')) {
            Event_Calendar::purge_calendar_pages();
        }
        // Menus, home widgets and footers are on every page: purge the whole page cache
        if (is_callable(['\\FlyingPress\\Purge', 'purge_everything'])) {
            call_user_func(['\\FlyingPress\\Purge', 'purge_everything']);
        } elseif (is_callable(['\\FlyingPress\\Purge', 'purge_pages'])) {
            call_user_func(['\\FlyingPress\\Purge', 'purge_pages']);
        }
        if (class_exists('\\Elementor\\Plugin') && isset(\Elementor\Plugin::$instance->files_manager) && is_callable([\Elementor\Plugin::$instance->files_manager, 'clear_cache'])) {
            \Elementor\Plugin::$instance->files_manager->clear_cache();
        }
        if (is_callable(['\\WPSEO_Sitemaps_Cache', 'clear'])) {
            call_user_func(['\\WPSEO_Sitemaps_Cache', 'clear']);
        }
    }

    /* ============================================================
     * What belongs to the program
     * ============================================================ */

    /** Administrators and shop managers see the paused pages (no redirect). */
    public static function can_preview() {
        return current_user_can('manage_options') || current_user_can('manage_woocommerce');
    }

    /**
     * Every WooCommerce product that sells the program: seminar products
     * (_gps_seminar_id, or a seminar's _gps_seminar_product_id) and single-session
     * ticket products (the sessions table, or _gps_seminar_session_id).
     *
     * @return int[]
     */
    public static function product_ids() {
        if (null !== self::$product_ids) {
            return self::$product_ids;
        }
        global $wpdb;
        $ids = (array) $wpdb->get_col(
            "SELECT pm.post_id FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type IN ('product', 'product_variation')
             WHERE pm.meta_key IN ('_gps_seminar_id', '_gps_seminar_session_id') AND pm.meta_value NOT IN ('', '0')"
        );
        $ids = array_merge($ids, (array) $wpdb->get_col(
            "SELECT pm.meta_value FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'gps_seminar'
             WHERE pm.meta_key = '_gps_seminar_product_id' AND pm.meta_value NOT IN ('', '0')"
        ));
        $table = $wpdb->prefix . 'gps_seminar_sessions';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
            $suppress = $wpdb->suppress_errors(true); // older tables have no individual_product_id
            $ids      = array_merge($ids, (array) $wpdb->get_col("SELECT individual_product_id FROM {$table} WHERE individual_product_id > 0"));
            $wpdb->suppress_errors($suppress);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        return self::$product_ids = $ids;
    }

    /** Does this product (or the variation's parent) sell the program? */
    public static function is_seminar_product($product_id) {
        $product_id = (int) $product_id;
        if ($product_id <= 0) {
            return false;
        }
        $ids = self::product_ids();
        if (in_array($product_id, $ids, true)) {
            return true;
        }
        $parent = (int) wp_get_post_parent_id($product_id);
        return $parent > 0 && in_array($parent, $ids, true);
    }

    /** Pages marked with a seminar topic (the dental-study-club page), any status. */
    public static function topic_page_ids() {
        $ids = [];
        if (class_exists(__NAMESPACE__ . '\\Topic_Pages')) {
            foreach (Topic_Pages::topics() as $key => $t) {
                if ('seminar' === ($t['kind'] ?? '') && ($pid = Topic_Pages::any_page_id($key))) {
                    $ids[] = (int) $pid;
                }
            }
        }
        return $ids;
    }

    /** Normalised path of a URL on this site, or null for another host. */
    protected static function path_of($url) {
        $url = trim((string) $url);
        if ('' === $url || '#' === $url[0]) {
            return null;
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        if (!empty($parts['host']) && strtolower($parts['host']) !== strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST))) {
            return null;
        }
        return strtolower(untrailingslashit(isset($parts['path']) ? $parts['path'] : '')) ?: '/';
    }

    /** Paths of the program's public pages (the products, the seminar archive, the study-club topic page). */
    protected static function paths() {
        if (null !== self::$paths) {
            return self::$paths;
        }
        $urls = [home_url('/product/gps-monthly-seminars/'), home_url('/monthly-seminars/')];
        if ($archive = get_post_type_archive_link('gps_seminar')) {
            $urls[] = $archive;
        }
        foreach (array_merge(self::product_ids(), self::topic_page_ids()) as $id) {
            if ($url = get_permalink($id)) {
                $urls[] = $url;
            }
        }
        $paths = [];
        foreach ($urls as $url) {
            $p = self::path_of($url);
            if (null !== $p && '/' !== $p) {
                $paths[] = $p;
            }
        }
        return self::$paths = array_values(array_unique($paths));
    }

    /**
     * Does a link point at one of the program's pages? The seminar archive also
     * covers the single seminar posts under it (/monthly-seminars/<slug>/).
     */
    public static function is_seminar_url($url) {
        $path = self::path_of($url);
        if (null === $path || '/' === $path) {
            return false;
        }
        $archive = self::path_of(get_post_type_archive_link('gps_seminar') ?: home_url('/monthly-seminars/'));
        if ($archive && '/' !== $archive && 0 === strpos($path . '/', $archive . '/')) {
            return true;
        }
        return in_array($path, self::paths(), true);
    }

    /** Copy with the stock seminar phrases taken out while the program is hidden (unchanged while visible). */
    public static function copy($text) {
        if (Seminars::is_public() || !is_string($text) || '' === $text) {
            return $text;
        }
        return strtr($text, self::PHRASES);
    }

    /* ============================================================
     * Pages
     * ============================================================ */

    public static function redirect() {
        if (Seminars::is_public() || is_admin() || is_preview() || isset($_GET['elementor-preview']) || self::can_preview()) {
            return;
        }
        $id = (int) get_queried_object_id();
        $go = (is_singular('product') && self::is_seminar_product($id))
            || is_singular('gps_seminar') || is_post_type_archive('gps_seminar')
            || (is_page() && $id && in_array($id, self::topic_page_ids(), true));
        if (!$go) {
            return;
        }
        // 302: the program may come back, nothing may remember this redirect
        wp_safe_redirect((string) apply_filters('gpsc_seminars_hidden_redirect', home_url('/courses/')), 302);
        exit;
    }

    /* ============================================================
     * WooCommerce
     * ============================================================ */

    /** Sale paused: no seminar or session ticket can be bought (admin order screens excepted). */
    public static function purchasable($purchasable, $product) {
        if (!$purchasable || Seminars::is_public() || !is_object($product) || (is_admin() && !wp_doing_ajax())) {
            return $purchasable;
        }
        return self::is_seminar_product($product->get_id()) ? false : $purchasable;
    }

    protected static function paused_message() {
        return __('The Monthly Seminars program is not open for enrollment right now.', 'gps-courses');
    }

    public static function add_to_cart_validation($passed, $product_id) {
        if (!$passed || Seminars::is_public() || !self::is_seminar_product($product_id)) {
            return $passed;
        }
        if (function_exists('wc_add_notice')) {
            wc_add_notice(self::paused_message(), 'error');
        }
        return false;
    }

    /** Cart and checkout pages: drop seminar items still in the cart, with a notice. */
    public static function remove_from_cart() {
        if (Seminars::is_public() || !function_exists('WC') || !WC()->cart) {
            return;
        }
        foreach (WC()->cart->get_cart() as $key => $item) {
            $pid = !empty($item['variation_id']) ? (int) $item['variation_id'] : (int) ($item['product_id'] ?? 0);
            if (!self::is_seminar_product($pid)) {
                continue;
            }
            $name = isset($item['data']) && is_object($item['data']) ? $item['data']->get_name() : get_the_title($pid);
            WC()->cart->remove_cart_item($key);
            if (function_exists('wc_add_notice')) {
                /* translators: 1: product name, 2: reason */
                wc_add_notice(sprintf(__('%1$s was removed from your cart. %2$s', 'gps-courses'), $name, self::paused_message()), 'notice');
            }
        }
    }

    /** Checkout: refuse an order that still holds a seminar item. */
    public static function checkout_validation($data, $errors) {
        if (Seminars::is_public() || !function_exists('WC') || !WC()->cart || !is_object($errors)) {
            return;
        }
        foreach (WC()->cart->get_cart() as $item) {
            $pid = !empty($item['variation_id']) ? (int) $item['variation_id'] : (int) ($item['product_id'] ?? 0);
            if (self::is_seminar_product($pid)) {
                $errors->add('gps_seminars_hidden', self::paused_message());
                return;
            }
        }
    }

    public static function product_visible($visible, $product_id) {
        if (!$visible || Seminars::is_public()) {
            return $visible;
        }
        return self::is_seminar_product($product_id) ? false : $visible;
    }

    /** Shop and product archives. */
    public static function shop_query($query) {
        if (Seminars::is_public() || !is_object($query) || !($ids = self::product_ids())) {
            return;
        }
        $not = (array) $query->get('post__not_in');
        $query->set('post__not_in', array_values(array_unique(array_merge(array_map('intval', $not), $ids))));
    }

    /** Cross-sells, up-sells and related products without the program's products. */
    public static function drop_ids($ids) {
        if (Seminars::is_public() || !is_array($ids) || (is_admin() && !wp_doing_ajax())) {
            return $ids;
        }
        $hidden = self::product_ids();
        return array_values(array_filter($ids, function ($id) use ($hidden) { return !in_array((int) $id, $hidden, true); }));
    }

    public static function block_waitlist() {
        if (!Seminars::is_public()) {
            wp_send_json_error(['message' => self::paused_message()], 403);
        }
    }

    /** Site search: no seminar products, seminar posts or study-club page. */
    public static function search_query($query) {
        if (Seminars::is_public() || is_admin() || !is_object($query) || !$query->is_main_query() || !$query->is_search()) {
            return;
        }
        $posts = get_posts(['post_type' => 'gps_seminar', 'post_status' => 'any', 'numberposts' => 200, 'fields' => 'ids', 'no_found_rows' => true, 'suppress_filters' => true]);
        $ids   = array_merge(self::product_ids(), self::topic_page_ids(), array_map('intval', (array) $posts));
        if ($ids) {
            $not = array_map('intval', (array) $query->get('post__not_in'));
            $query->set('post__not_in', array_values(array_unique(array_merge($not, $ids))));
        }
    }

    /* ============================================================
     * Menus
     * ============================================================ */

    /** Menu items linking to the program (and their sub-items) are dropped. */
    public static function menu_items($items, $args = null) {
        if (Seminars::is_public() || !is_array($items)) {
            return $items;
        }
        $products = self::product_ids();
        $topics   = self::topic_page_ids();
        $removed  = [];
        foreach ($items as $k => $item) {
            if (!is_object($item)) {
                continue;
            }
            $object = isset($item->object) ? (string) $item->object : '';
            $oid    = isset($item->object_id) ? (int) $item->object_id : 0;
            $hide   = ('product' === $object && in_array($oid, $products, true))
                || 'gps_seminar' === $object
                || ('page' === $object && in_array($oid, $topics, true))
                || self::is_seminar_url(isset($item->url) ? $item->url : '');
            if ($hide) {
                $removed[(int) $item->ID] = true;
                unset($items[$k]);
            }
        }
        // Sub-items of a removed item would otherwise show up as orphans
        do {
            $more = false;
            foreach ($items as $k => $item) {
                if (is_object($item) && !empty($item->menu_item_parent) && isset($removed[(int) $item->menu_item_parent])) {
                    $removed[(int) $item->ID] = true;
                    unset($items[$k]);
                    $more = true;
                }
            }
        } while ($more);
        return $items;
    }

    /* ============================================================
     * Sitemaps
     * ============================================================ */

    public static function sitemap_exclude_ids($ids) {
        if (Seminars::is_public()) {
            return $ids;
        }
        $ids = is_array($ids) ? $ids : [];
        return array_values(array_unique(array_merge(array_map('intval', $ids), self::product_ids(), self::topic_page_ids())));
    }

    public static function sitemap_exclude_post_type($excluded, $post_type) {
        return !Seminars::is_public() && 'gps_seminar' === $post_type ? true : $excluded;
    }

    public static function core_sitemap_post_types($types) {
        if (!Seminars::is_public() && is_array($types)) {
            unset($types['gps_seminar']);
        }
        return $types;
    }

    public static function core_sitemap_args($args, $post_type) {
        if (Seminars::is_public() || !in_array($post_type, ['product', 'page'], true)) {
            return $args;
        }
        $hidden = 'product' === $post_type ? self::product_ids() : self::topic_page_ids();
        if ($hidden) {
            $args['post__not_in'] = array_values(array_unique(array_merge(isset($args['post__not_in']) ? (array) $args['post__not_in'] : [], $hidden)));
        }
        return $args;
    }

    /* ============================================================
     * My Account
     * ============================================================ */

    /** Has this person a seminar registration (active, completed, on hold) or a single-session ticket? */
    public static function has_access($user_id) {
        $user_id = (int) $user_id;
        if ($user_id <= 0) {
            return false;
        }
        if (isset(self::$access[$user_id])) {
            return self::$access[$user_id];
        }
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        $has = (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$wpdb->prefix}gps_seminar_registrations WHERE user_id = %d AND status IN ('active', 'completed', 'on_hold') LIMIT 1",
            $user_id
        ));
        if (!$has) {
            $has = (bool) $wpdb->get_var($wpdb->prepare(
                "SELECT 1 FROM {$wpdb->prefix}gps_session_tickets WHERE user_id = %d AND status != 'cancelled' LIMIT 1",
                $user_id
            ));
        }
        $wpdb->suppress_errors($suppress);
        return self::$access[$user_id] = $has;
    }

    /** Whose account is shown (an administrator's ?gps_view_as, else the user). */
    protected static function account_user() {
        return class_exists(__NAMESPACE__ . '\\Account_Tabs') ? (int) Account_Tabs::user_id() : get_current_user_id();
    }

    /** Is the Monthly Seminars tab (and its dashboard tile) shown to this user? */
    public static function show_account_tab($user_id = 0) {
        return Seminars::is_public() || self::has_access($user_id ?: self::account_user());
    }

    public static function account_menu($items) {
        if (Seminars::is_public() || !is_array($items) || !isset($items['gps-seminars'])) {
            return $items;
        }
        if (!self::has_access(self::account_user())) {
            unset($items['gps-seminars']);
        }
        return $items;
    }

    /** /my-account/gps-seminars/ for someone without a registration → the account dashboard. */
    public static function account_endpoint() {
        if (Seminars::is_public() || !function_exists('is_account_page') || !is_account_page() || !is_user_logged_in()) {
            return;
        }
        global $wp;
        if (!isset($wp->query_vars['gps-seminars']) || self::has_access(self::account_user()) || self::can_preview()) {
            return;
        }
        wp_safe_redirect(wc_get_page_permalink('myaccount'), 302);
        exit;
    }

    /* ============================================================
     * Elementor widgets
     * ============================================================ */

    protected static function elementor_editing() {
        if (isset($_GET['elementor-preview'])) {
            return true;
        }
        if (!class_exists('\\Elementor\\Plugin') || !isset(\Elementor\Plugin::$instance)) {
            return false;
        }
        $el = \Elementor\Plugin::$instance;
        return (isset($el->editor) && $el->editor->is_edit_mode()) || (isset($el->preview) && $el->preview->is_preview_mode());
    }

    /** Should a GPS seminar widget render on the public site? */
    protected static function widget_allowed($widget) {
        if (Seminars::is_public() || !is_object($widget) || !method_exists($widget, 'get_name') || self::elementor_editing()) {
            return true;
        }
        $name = (string) $widget->get_name();
        if (in_array($name, self::PROMO_WIDGETS, true)) {
            return false;
        }
        if ('seminar-progress' === $name) {
            return self::has_access(get_current_user_id());
        }
        return true;
    }

    public static function widget_should_render($should, $widget) {
        return $should && !self::widget_allowed($widget) ? false : $should;
    }

    /** Fallback for Elementor versions without the should_render filter. */
    public static function widget_content($content, $widget) {
        return self::widget_allowed($widget) ? $content : '';
    }
}
