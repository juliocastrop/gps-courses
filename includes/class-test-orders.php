<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Test orders: WooCommerce orders placed while testing the site (staff
 * checkouts, QA aliases) that GPS reports and exports leave out.
 *
 * An order is a test order when its meta `_gps_test_order` is 'yes'. It is set
 *  - by hand: "Test order" box on the order edit screen, or the orders list
 *    bulk actions "Mark as test order" / "Unmark test order";
 *  - automatically when the order is created and its billing email matches
 *    GPS Courses › Settings › General › "Test order emails" (one pattern per
 *    line: an exact email, '@domain' or any substring such as '+gps').
 *
 * Unmarking by hand stores 'no', so the order is never auto-flagged again.
 * The order amount is never a signal: $0 orders are real complimentary
 * attendees, not tests. HPOS and legacy (posts) order screens are supported.
 */
class Test_Orders {

    const META     = '_gps_test_order';
    const OPT      = 'gps_test_order_patterns';
    const NONCE    = 'gps_test_order_nonce';
    const CACHE    = 'gpsc_test_order_ids';
    const LIST_VAR = 'gps_test';

    const DEFAULT_PATTERNS = "+gps\n+test\njuliocastrop@\n@thewebminds.agency\n@gotemv.com\n@mailinator.com\n@yopmail.com";

    /** @var int[]|null per request */
    protected static $ids = null;

    public static function init() {
        add_action('admin_init', [__CLASS__, 'register_settings']);

        // Auto-flag new orders (checkout and admin / API created)
        add_action('woocommerce_checkout_order_created', [__CLASS__, 'on_checkout_created'], 5);
        // Created / updated elsewhere (admin, API): queued here, flagged once the
        // save that fired the hook has finished (never a nested save())
        add_action('woocommerce_new_order', [__CLASS__, 'on_new_order'], 20, 2);
        add_action('woocommerce_update_order', [__CLASS__, 'on_new_order'], 20, 2);
        add_action('woocommerce_after_order_object_save', [__CLASS__, 'after_save'], 20, 1);
        // Block checkout (Store API): the email is known once the order is placed
        add_action('woocommerce_store_api_checkout_order_processed', [__CLASS__, 'on_checkout_created'], 5);

        // Order edit screen box
        add_action('add_meta_boxes', [__CLASS__, 'register_metabox']);
        add_action('woocommerce_process_shop_order_meta', [__CLASS__, 'save_metabox'], 20, 1);

        // Orders list: bulk actions, badge column, ?gps_test=1 filter (HPOS + legacy)
        add_filter('bulk_actions-woocommerce_page_wc-orders', [__CLASS__, 'bulk_actions']);
        add_filter('handle_bulk_actions-woocommerce_page_wc-orders', [__CLASS__, 'handle_bulk'], 10, 3);
        add_filter('bulk_actions-edit-shop_order', [__CLASS__, 'bulk_actions']);
        add_filter('handle_bulk_actions-edit-shop_order', [__CLASS__, 'handle_bulk'], 10, 3);
        add_action('admin_notices', [__CLASS__, 'bulk_notice']);

        add_filter('manage_woocommerce_page_wc-orders_columns', [__CLASS__, 'add_column'], 20);
        add_action('manage_woocommerce_page_wc-orders_custom_column', [__CLASS__, 'render_column_hpos'], 10, 2);
        add_filter('manage_edit-shop_order_columns', [__CLASS__, 'add_column'], 20);
        add_action('manage_shop_order_posts_custom_column', [__CLASS__, 'render_column_legacy'], 10, 2);

        add_filter('woocommerce_order_list_table_prepare_items_query_args', [__CLASS__, 'filter_hpos_list']);
        add_action('pre_get_posts', [__CLASS__, 'filter_legacy_list']);
    }

    /* ============================================================
     * Detection
     * ============================================================ */

    /**
     * Is this a test order?
     *
     * @param \WC_Order|int $order_or_id
     */
    public static function is_test($order_or_id) {
        $order = is_object($order_or_id) ? $order_or_id : (function_exists('wc_get_order') ? wc_get_order((int) $order_or_id) : null);
        if (!$order || !method_exists($order, 'get_meta')) {
            return false;
        }
        return 'yes' === $order->get_meta(self::META, true);
    }

    /**
     * IDs of every test order (cached until a flag changes).
     *
     * @return int[]
     */
    public static function ids() {
        if (null !== self::$ids) {
            return self::$ids;
        }
        $cached = get_transient(self::CACHE);
        if (is_array($cached)) {
            self::$ids = array_map('intval', $cached);
            return self::$ids;
        }
        $ids = [];
        if (function_exists('wc_get_orders')) {
            $ids = wc_get_orders([
                'limit'      => -1,
                'type'       => 'shop_order',
                'status'     => 'any',
                'return'     => 'ids',
                'meta_query' => [['key' => self::META, 'value' => 'yes']],
            ]);
        }
        self::$ids = array_values(array_unique(array_map('intval', (array) $ids)));
        set_transient(self::CACHE, self::$ids, DAY_IN_SECONDS);
        return self::$ids;
    }

    /** Forget cached ids and report aggregates (a flag changed). */
    public static function flush() {
        self::$ids = null;
        delete_transient(self::CACHE);
        if (class_exists(__NAMESPACE__ . '\\Report_Data')) {
            Report_Data::bust();
        }
    }

    /** @return string[] lower-case patterns from the setting */
    public static function patterns() {
        $raw   = (string) get_option(self::OPT, self::DEFAULT_PATTERNS);
        $lines = preg_split('/\r\n|\r|\n/', strtolower($raw));
        return array_values(array_filter(array_map('trim', (array) $lines), 'strlen'));
    }

    /**
     * Does an email match one of the patterns? An exact email matches only
     * itself, '@domain' matches the end of the address, anything else is a
     * substring ('+gps', 'juliocastrop@').
     */
    public static function email_matches($email, $patterns = null) {
        $email = strtolower(trim((string) $email));
        if ('' === $email) {
            return false;
        }
        $patterns = null === $patterns ? self::patterns() : (array) $patterns;
        foreach ($patterns as $p) {
            if ('' === $p) {
                continue;
            }
            if ('@' === $p[0]) {
                if (substr($email, -strlen($p)) === $p) {
                    return true;
                }
            } elseif (false !== strpos($p, '@') && '@' !== substr($p, -1) && is_email($p)) {
                if ($email === $p) {
                    return true;
                }
            } elseif (false !== strpos($email, $p)) {
                return true;
            }
        }
        return false;
    }

    /* ============================================================
     * Auto-flag
     * ============================================================ */

    public static function on_checkout_created($order) {
        self::maybe_auto_flag($order);
    }

    /** @var array<int,true> orders to evaluate after the current save */
    protected static $pending = [];

    /**
     * woocommerce_new_order / woocommerce_update_order run inside the order's
     * save: only remember the order (when it was never evaluated and its email
     * matches); after_save() flags it once that save has finished.
     */
    public static function on_new_order($order_id, $order = null) {
        $order = is_object($order) ? $order : (function_exists('wc_get_order') ? wc_get_order((int) $order_id) : null);
        if (!$order || !method_exists($order, 'get_billing_email') || '' !== (string) $order->get_meta(self::META, true)) {
            return; // already decided (auto or by hand: a manual 'no' is kept)
        }
        if (self::email_matches($order->get_billing_email())) {
            self::$pending[(int) $order->get_id()] = true;
        }
    }

    /** woocommerce_after_order_object_save: flag a queued order (the outer save is done). */
    public static function after_save($order) {
        $id = is_object($order) && method_exists($order, 'get_id') ? (int) $order->get_id() : 0;
        if (!$id || empty(self::$pending[$id])) {
            return;
        }
        unset(self::$pending[$id]); // before save(): this hook fires again
        self::maybe_auto_flag($order);
    }

    /** Flag a new order whose billing email matches (never by amount; never over a manual choice). */
    protected static function maybe_auto_flag($order) {
        $order = is_object($order) ? $order : (function_exists('wc_get_order') ? wc_get_order((int) $order) : null);
        if (!$order || !method_exists($order, 'get_billing_email')) {
            return;
        }
        if ('' !== (string) $order->get_meta(self::META, true)) {
            return; // already decided (auto or by hand)
        }
        if (!self::email_matches($order->get_billing_email())) {
            return;
        }
        $order->update_meta_data(self::META, 'yes');
        $order->add_order_note(__('Marked as a test order (billing email matches GPS Courses › Settings › Test order emails). It is left out of GPS reports.', 'gps-courses'));
        $order->save();
        self::flush();
    }

    /** Set or clear the flag. */
    public static function set($order, $is_test) {
        $order = is_object($order) ? $order : wc_get_order((int) $order);
        if (!$order) {
            return false;
        }
        $new = $is_test ? 'yes' : 'no';
        if ((string) $order->get_meta(self::META, true) === $new) {
            return false;
        }
        $order->update_meta_data(self::META, $new);
        $order->save();
        return true;
    }

    /* ============================================================
     * Settings
     * ============================================================ */

    public static function register_settings() {
        register_setting('gps_general_settings', self::OPT, [
            'type'              => 'string',
            'sanitize_callback' => [__CLASS__, 'sanitize_patterns'],
            'default'           => self::DEFAULT_PATTERNS,
        ]);
    }

    public static function sanitize_patterns($input) {
        $lines = preg_split('/\r\n|\r|\n/', (string) $input);
        $out   = [];
        foreach ((array) $lines as $line) {
            $line = strtolower(trim(sanitize_text_field($line)));
            if ('' !== $line && !in_array($line, $out, true)) {
                $out[] = $line;
            }
        }
        self::flush();
        return implode("\n", $out);
    }

    /** Settings › General row (called from Settings::render_general_tab()). */
    public static function settings_row() {
        ?>
        <tr>
            <th scope="row">
                <label for="<?php echo esc_attr(self::OPT); ?>"><?php esc_html_e('Test order emails', 'gps-courses'); ?></label>
            </th>
            <td>
                <textarea id="<?php echo esc_attr(self::OPT); ?>" name="<?php echo esc_attr(self::OPT); ?>" rows="6" class="large-text code"><?php echo esc_textarea(get_option(self::OPT, self::DEFAULT_PATTERNS)); ?></textarea>
                <p class="description">
                    <?php esc_html_e('New orders whose billing email matches one of these lines are marked as test orders and left out of GPS reports and exports. One per line: an exact email (name@example.com), a domain (@example.com) or any part of the address (+gps). Orders are never marked by amount: $0 orders are real complimentary seats. You can also mark or unmark orders by hand on the order screen or with the orders list bulk actions.', 'gps-courses'); ?>
                </p>
            </td>
        </tr>
        <?php
    }

    /* ============================================================
     * Order edit screen
     * ============================================================ */

    public static function register_metabox() {
        $screens = ['shop_order'];
        if (function_exists('wc_get_page_screen_id')) {
            $hpos = wc_get_page_screen_id('shop-order');
            if ($hpos && !in_array($hpos, $screens, true)) {
                $screens[] = $hpos;
            }
        }
        foreach ($screens as $screen) {
            add_meta_box('gps_test_order', __('GPS reports', 'gps-courses'), [__CLASS__, 'render_metabox'], $screen, 'side', 'default');
        }
    }

    /** @param \WP_Post|\WC_Order $post_or_order */
    public static function render_metabox($post_or_order) {
        if (is_object($post_or_order) && method_exists($post_or_order, 'get_billing_email')) {
            $order = $post_or_order; // HPOS screen: the order itself
        } else {
            $id    = is_object($post_or_order) && isset($post_or_order->ID) ? (int) $post_or_order->ID : (int) $post_or_order;
            $order = function_exists('wc_get_order') ? wc_get_order($id) : null;
        }
        $on    = $order && self::is_test($order);
        wp_nonce_field('gps_test_order_save', self::NONCE);
        ?>
        <input type="hidden" name="gps_test_order_present" value="1">
        <label style="display:flex;gap:6px;align-items:flex-start;">
            <input type="checkbox" name="gps_test_order" value="yes" <?php checked($on); ?>>
            <span><?php esc_html_e('Test order — exclude from GPS reports', 'gps-courses'); ?></span>
        </label>
        <?php
    }

    public static function save_metabox($order_id) {
        if (empty($_POST['gps_test_order_present']) || !isset($_POST[self::NONCE])) {
            return;
        }
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE])), 'gps_test_order_save') || !current_user_can('edit_shop_orders')) {
            return;
        }
        $order = wc_get_order((int) $order_id);
        if (!$order) {
            return;
        }
        $want    = isset($_POST['gps_test_order']) && 'yes' === sanitize_key(wp_unslash($_POST['gps_test_order']));
        $current = (string) $order->get_meta(self::META, true);
        // Unchanged (an order never flagged stays without the meta)
        if (($want && 'yes' === $current) || (!$want && 'yes' !== $current)) {
            return;
        }
        // WooCommerce saves the order after this hook on both screens
        $order->update_meta_data(self::META, $want ? 'yes' : 'no');
        $order->save();
        self::flush();
    }

    /* ============================================================
     * Orders list
     * ============================================================ */

    public static function bulk_actions($actions) {
        if (current_user_can('edit_shop_orders')) {
            $actions['gps_mark_test']   = __('Mark as test order', 'gps-courses');
            $actions['gps_unmark_test'] = __('Unmark test order', 'gps-courses');
        }
        return $actions;
    }

    /** WordPress / WooCommerce verified the list nonce before this filter runs. */
    public static function handle_bulk($redirect, $action, $ids) {
        if (!in_array($action, ['gps_mark_test', 'gps_unmark_test'], true) || !current_user_can('edit_shop_orders')) {
            return $redirect;
        }
        $changed = 0;
        foreach ((array) $ids as $id) {
            if (self::set((int) $id, 'gps_mark_test' === $action)) {
                $changed++;
            }
        }
        self::flush();
        return add_query_arg(['gps_test_bulk' => $action, 'gps_test_changed' => $changed], $redirect);
    }

    public static function bulk_notice() {
        if (!isset($_GET['gps_test_bulk'], $_GET['gps_test_changed'])) {
            return;
        }
        $n    = absint($_GET['gps_test_changed']);
        $mark = 'gps_mark_test' === sanitize_key(wp_unslash($_GET['gps_test_bulk']));
        $msg  = $mark
            /* translators: %d: number of orders */
            ? sprintf(_n('%d order marked as a test order.', '%d orders marked as test orders.', $n, 'gps-courses'), $n)
            /* translators: %d: number of orders */
            : sprintf(_n('%d order is no longer a test order.', '%d orders are no longer test orders.', $n, 'gps-courses'), $n);
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($msg) . '</p></div>';
    }

    public static function add_column($columns) {
        $out = [];
        foreach ((array) $columns as $key => $label) {
            $out[$key] = $label;
            if ('order_number' === $key) {
                $out['gps_test'] = '<span class="screen-reader-text">' . esc_html__('Test order', 'gps-courses') . '</span>';
            }
        }
        if (!isset($out['gps_test'])) {
            $out['gps_test'] = '<span class="screen-reader-text">' . esc_html__('Test order', 'gps-courses') . '</span>';
        }
        return $out;
    }

    public static function render_column_hpos($column, $order) {
        if ('gps_test' === $column && $order && self::is_test($order)) {
            self::badge();
        }
    }

    public static function render_column_legacy($column, $post_id) {
        if ('gps_test' === $column && self::is_test((int) $post_id)) {
            self::badge();
        }
    }

    protected static function badge() {
        echo '<span title="' . esc_attr__('Test order — excluded from GPS reports', 'gps-courses') . '" style="display:inline-block;padding:1px 8px;border-radius:999px;background:#fdf2d6;color:#7a5200;font-size:11px;font-weight:600;">' . esc_html__('Test', 'gps-courses') . '</span>';
    }

    /** Orders list URL showing only test orders. */
    public static function list_url() {
        $hpos = class_exists('\\Automattic\\WooCommerce\\Utilities\\OrderUtil')
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        return $hpos
            ? admin_url('admin.php?page=wc-orders&' . self::LIST_VAR . '=1')
            : admin_url('edit.php?post_type=shop_order&' . self::LIST_VAR . '=1');
    }

    public static function filter_hpos_list($args) {
        if (!empty($_GET[self::LIST_VAR]) && current_user_can('edit_shop_orders')) {
            $mq   = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];
            $mq[] = ['key' => self::META, 'value' => 'yes'];
            $args['meta_query'] = $mq;
        }
        return $args;
    }

    public static function filter_legacy_list($query) {
        if (!is_admin() || !$query->is_main_query() || empty($_GET[self::LIST_VAR]) || 'shop_order' !== $query->get('post_type')) {
            return;
        }
        $mq   = (array) $query->get('meta_query');
        $mq[] = ['key' => self::META, 'value' => 'yes'];
        $query->set('meta_query', $mq);
    }
}
