<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Keeps test data out of GoHighLevel.
 *
 * The GHL WooCommerce integration syncs through WooCommerce's own webhooks
 * (product / customer / order created + updated, delivery URL on
 * leadconnectorhq.com). This class vetoes the delivery of those webhooks when
 * the resource is test data:
 *   - orders: flagged as test orders, or the billing / account email matches
 *     GPS Courses › Settings › Test orders (the flag is set after the order is
 *     saved, so the email is always checked too);
 *   - customers: the account or billing email matches the test patterns;
 *   - products: not published (draft, pending, private).
 *
 * Webhooks to any other host are never touched, and an error here never
 * blocks a delivery: the original decision is returned.
 *
 * Other code (the future direct GHL sync) reuses GHL_Guard::should_skip().
 */
class GHL_Guard {

    /** [count, last_at, last] of deliveries held back (autoload off). */
    const OPT_STATS = 'gps_ghl_guard_stats';

    public static function init() {
        add_filter('woocommerce_webhook_should_deliver', [__CLASS__, 'filter_should_deliver'], 20, 3);
    }

    /** Hosts of GoHighLevel webhook URLs (a URL matches when its host contains one). */
    public static function hosts() {
        $hosts = apply_filters('gpsc_ghl_webhook_hosts', ['leadconnectorhq.com', 'msgsndr.com']);
        return array_values(array_filter(array_map('strtolower', array_map('trim', (array) $hosts)), 'strlen'));
    }

    /** Does a delivery URL point to GoHighLevel? */
    public static function is_ghl_url($url) {
        $host = strtolower((string) wp_parse_url((string) $url, PHP_URL_HOST));
        if ('' === $host) {
            return false;
        }
        foreach (self::hosts() as $h) {
            if (false !== strpos($host, $h)) {
                return true;
            }
        }
        return false;
    }

    /**
     * woocommerce_webhook_should_deliver: false for GHL webhooks carrying test data.
     *
     * @param bool        $should_deliver
     * @param \WC_Webhook $webhook
     * @param mixed       $arg  the resource ID for order / customer / product topics
     * @return bool
     */
    public static function filter_should_deliver($should_deliver, $webhook = null, $arg = null) {
        if (!$should_deliver || !is_object($webhook)) {
            return $should_deliver;
        }
        try {
            if (!method_exists($webhook, 'get_delivery_url') || !method_exists($webhook, 'get_topic')) {
                return $should_deliver;
            }
            if (!self::is_ghl_url($webhook->get_delivery_url())) {
                return $should_deliver;
            }
            $topic = (string) $webhook->get_topic();
            $id    = is_object($arg) && method_exists($arg, 'get_id') ? (int) $arg->get_id() : (is_numeric($arg) ? (int) $arg : 0);
            if (self::should_skip($topic, $id)) {
                self::record_skip($topic, $id);
                return false;
            }
        } catch (\Throwable $e) {
            return $should_deliver;
        }
        return $should_deliver;
    }

    /**
     * Is this resource test data that must not reach GoHighLevel?
     *
     * @param string $topic        'order.created', 'customer.updated', 'product.created'… or just 'order'
     * @param int    $resource_id  order / customer (user) / product ID
     * @return bool
     */
    public static function should_skip($topic, $resource_id) {
        $parts    = explode('.', (string) $topic);
        $resource = strtolower(trim($parts[0]));
        $event    = isset($parts[1]) ? strtolower(trim($parts[1])) : '';
        $id       = (int) $resource_id;
        $skip     = false;

        if ($id > 0) {
            switch ($resource) {
                case 'order':
                    $skip = self::is_test_order($id);
                    break;
                case 'customer':
                    $skip = self::is_test_customer($id);
                    break;
                case 'product':
                    $skip = self::is_unpublished_product($id);
                    break;
            }
        }

        /**
         * Filters whether a resource is kept out of GoHighLevel.
         *
         * @param bool   $skip
         * @param string $resource    order | customer | product | …
         * @param int    $resource_id
         * @param string $topic       full topic ('order.updated')
         * @param string $event       created | updated | deleted | …
         */
        return (bool) apply_filters('gpsc_ghl_skip_resource', $skip, $resource, $id, (string) $topic, $event);
    }

    /** A test email (GPS Courses › Settings › Test orders patterns). */
    public static function is_test_email($email) {
        return class_exists(__NAMESPACE__ . '\\Test_Orders') && Test_Orders::email_matches($email);
    }

    protected static function is_test_order($order_id) {
        $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
        if (!$order || !method_exists($order, 'get_billing_email')) {
            return false; // refunds and unknown objects: not ours to judge
        }
        if (class_exists(__NAMESPACE__ . '\\Test_Orders') && Test_Orders::is_test($order)) {
            return true;
        }
        if ('no' === $order->get_meta(Test_Orders::META, true)) {
            return false; // unmarked by hand: a real order even if the email matches
        }
        if (self::is_test_email($order->get_billing_email())) {
            return true;
        }
        $user_id = (int) $order->get_customer_id();
        if ($user_id > 0) {
            $user = get_userdata($user_id);
            if ($user && self::is_test_email($user->user_email)) {
                return true;
            }
        }
        return false;
    }

    protected static function is_test_customer($user_id) {
        $user = get_userdata($user_id);
        if ($user && self::is_test_email($user->user_email)) {
            return true;
        }
        return self::is_test_email(get_user_meta($user_id, 'billing_email', true));
    }

    protected static function is_unpublished_product($product_id) {
        $post = get_post($product_id);
        if (!$post) {
            return false;
        }
        // A variation follows its parent product
        if ('product_variation' === $post->post_type && $post->post_parent) {
            $parent = get_post((int) $post->post_parent);
            $post   = $parent ? $parent : $post;
        }
        // Published (and trashed: GHL must hear about a published product being deleted) go through
        return !in_array($post->post_status, ['publish', 'trash'], true);
    }

    /** Count of held-back deliveries, shown on Tools › Orders Diagnostic. */
    protected static function record_skip($topic, $id) {
        $stats = get_option(self::OPT_STATS, []);
        $stats = is_array($stats) ? $stats : [];
        $stats['count']   = (isset($stats['count']) ? (int) $stats['count'] : 0) + 1;
        $stats['last_at'] = current_time('mysql');
        $stats['last']    = sanitize_text_field($topic) . ' #' . (int) $id;
        update_option(self::OPT_STATS, $stats, false);
        do_action('gpsc_ghl_delivery_skipped', (string) $topic, (int) $id);
    }

    /** @return array{count:int, last_at:string, last:string} */
    public static function stats() {
        $stats = get_option(self::OPT_STATS, []);
        $stats = is_array($stats) ? $stats : [];
        return [
            'count'   => isset($stats['count']) ? (int) $stats['count'] : 0,
            'last_at' => isset($stats['last_at']) ? (string) $stats['last_at'] : '',
            'last'    => isset($stats['last']) ? (string) $stats['last'] : '',
        ];
    }
}
