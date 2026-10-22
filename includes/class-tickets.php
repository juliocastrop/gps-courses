<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Ticket management class
 * Handles ticket types (Early Bird, VIP, General) and their scheduling
 */
class Tickets {

    public static function init() {
        add_action('init', [__CLASS__, 'register_cpt']);
        add_action('admin_init', [__CLASS__, 'register_metaboxes']);
        add_action('save_post_gps_ticket', [__CLASS__, 'save_ticket_meta']);

        // Auto-schedule ticket availability
        add_action('wp', [__CLASS__, 'check_ticket_schedules']);

        // Admin columns
        add_filter('manage_gps_ticket_posts_columns', [__CLASS__, 'add_ticket_columns']);
        add_action('manage_gps_ticket_posts_custom_column', [__CLASS__, 'render_ticket_columns'], 10, 2);
        add_filter('manage_edit-gps_ticket_sortable_columns', [__CLASS__, 'sortable_ticket_columns']);
    }

    /**
     * Register Ticket CPT
     */
    public static function register_cpt() {
        register_post_type('gps_ticket', [
            'label'         => __('Ticket Types', 'gps-courses'),
            'labels'        => [
                'name'               => __('Ticket Types', 'gps-courses'),
                'singular_name'      => __('Ticket Type', 'gps-courses'),
                'menu_name'          => __('Ticket Types', 'gps-courses'),
                'all_items'          => __('Ticket Types', 'gps-courses'),
                'add_new'            => __('Add Ticket Type', 'gps-courses'),
                'add_new_item'       => __('Add Ticket Type', 'gps-courses'),
                'edit_item'          => __('Edit Ticket Type', 'gps-courses'),
                'new_item'           => __('New Ticket Type', 'gps-courses'),
                'view_item'          => __('View Ticket Type', 'gps-courses'),
                'view_items'         => __('View Ticket Types', 'gps-courses'),
                'search_items'       => __('Search Ticket Types', 'gps-courses'),
                'not_found'          => __('No ticket types found.', 'gps-courses'),
                'not_found_in_trash' => __('No ticket types found in Trash.', 'gps-courses'),
                'item_published'     => __('Ticket Type published.', 'gps-courses'),
                'item_updated'       => __('Ticket Type updated.', 'gps-courses'),
                'filter_items_list'  => __('Filter ticket types list', 'gps-courses'),
                'items_list'         => __('Ticket Types list', 'gps-courses'),
            ],
            'description'   => __('Ticket types for courses', 'gps-courses'),
            'public'        => false,
            'show_ui'       => true,
            'show_in_menu'  => 'gps-dashboard',
            'menu_icon'     => 'dashicons-tickets-alt',
            'supports'      => ['title'],
            'show_in_rest'  => true,
        ]);

        // Ticket metadata
        register_post_meta('gps_ticket', '_gps_event_id', [
            'type'          => 'integer',
            'single'        => true,
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_ticket', '_gps_ticket_type', [
            'type'          => 'string',
            'single'        => true,
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_ticket', '_gps_ticket_price', [
            'type'          => 'number',
            'single'        => true,
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_ticket', '_gps_ticket_quantity', [
            'type'          => 'integer',
            'single'        => true,
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_ticket', '_gps_ticket_start_date', [
            'type'          => 'string',
            'single'        => true,
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_ticket', '_gps_ticket_end_date', [
            'type'          => 'string',
            'single'        => true,
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_ticket', '_gps_wc_product_id', [
            'type'          => 'integer',
            'single'        => true,
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_ticket', '_gps_ticket_status', [
            'type'          => 'string',
            'single'        => true,
            'default'       => 'inactive',
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_ticket', '_gps_ticket_features', [
            'type'          => 'string',
            'single'        => true,
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_ticket', '_gps_ticket_internal_label', [
            'type'          => 'string',
            'single'        => true,
            'show_in_rest'  => false, // Not exposed to REST API - admin only
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_ticket', '_gps_manual_sold_out', [
            'type'          => 'boolean',
            'single'        => true,
            'default'       => false,
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);
    }

    /**
     * The ticket editor is printed under the title (edit_form_after_title,
     * inside form#post) rather than in a "Ticket Configuration" box: the page
     * is drawn in the GPS admin look by Ticket_Types_Admin, and a box could be
     * hidden or collapsed from Screen Options. Same fields, same nonce, same
     * save handler (save_ticket_meta).
     */
    public static function register_metaboxes() {
        add_action('edit_form_after_title', [__CLASS__, 'render_ticket_editor']);
    }

    public static function render_ticket_editor($post) {
        if ($post instanceof \WP_Post && 'gps_ticket' === $post->post_type) {
            self::render_ticket_meta($post);
        }
    }

    /**
     * Render the ticket fields: gps_event_id, gps_ticket_type,
     * gps_ticket_internal_label, gps_ticket_price, gps_ticket_quantity,
     * gps_ticket_start_date, gps_ticket_end_date, gps_wc_product_id,
     * gps_ticket_features (one per line) and gps_manual_sold_out.
     */
    public static function render_ticket_meta($post) {
        wp_nonce_field('gps_ticket_meta', 'gps_ticket_nonce');
        Ticket_Types_Admin::render_editor($post);
    }

    /**
     * Save ticket metadata
     */
    public static function save_ticket_meta($post_id) {
        if (!isset($_POST['gps_ticket_nonce']) || !wp_verify_nonce($_POST['gps_ticket_nonce'], 'gps_ticket_meta')) {
            return;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        $event_id       = (int) ($_POST['gps_event_id'] ?? 0);
        $type           = sanitize_text_field($_POST['gps_ticket_type'] ?? '');
        $price          = floatval($_POST['gps_ticket_price'] ?? 0);
        // Seats: empty = unlimited (meta removed), 0 = sales stopped, N = N seats
        // (a form that doesn't send the field leaves the stored limit alone)
        $qty_sent       = array_key_exists('gps_ticket_quantity', $_POST);
        $qty_raw        = $qty_sent ? trim((string) wp_unslash($_POST['gps_ticket_quantity'])) : '';
        $quantity       = $qty_sent ? ('' === $qty_raw ? null : max(0, (int) $qty_raw)) : self::capacity($post_id);
        $start_date     = sanitize_text_field($_POST['gps_ticket_start_date'] ?? '');
        $end_date       = sanitize_text_field($_POST['gps_ticket_end_date'] ?? '');
        $product_id     = (int) ($_POST['gps_wc_product_id'] ?? 0);
        $features       = sanitize_textarea_field($_POST['gps_ticket_features'] ?? '');
        $internal_label = sanitize_text_field($_POST['gps_ticket_internal_label'] ?? '');
        $manual_sold_out = isset($_POST['gps_manual_sold_out']) ? '1' : '0';

        update_post_meta($post_id, '_gps_event_id', $event_id);
        update_post_meta($post_id, '_gps_ticket_type', $type);
        update_post_meta($post_id, '_gps_ticket_price', $price);
        if ($qty_sent && null === $quantity) {
            delete_post_meta($post_id, '_gps_ticket_quantity');
        } elseif ($qty_sent) {
            update_post_meta($post_id, '_gps_ticket_quantity', $quantity);
        }
        update_post_meta($post_id, '_gps_ticket_start_date', $start_date);
        update_post_meta($post_id, '_gps_ticket_end_date', $end_date);
        update_post_meta($post_id, '_gps_ticket_features', $features);
        update_post_meta($post_id, '_gps_ticket_internal_label', $internal_label);
        update_post_meta($post_id, '_gps_manual_sold_out', $manual_sold_out);

        // Auto-create WooCommerce product if ID is 0 or empty
        if ($product_id === 0 && function_exists('wc_get_product')) {
            $product_id = self::create_woocommerce_product($post_id, $event_id, $type, $price, $quantity);
            update_post_meta($post_id, '_gps_wc_product_id', $product_id);
        } else {
            update_post_meta($post_id, '_gps_wc_product_id', $product_id);
        }

        // Update status based on dates
        self::update_ticket_status($post_id);
    }

    /**
     * Create WooCommerce product for ticket
     *
     * @param int|null $quantity Seats (Tickets::capacity()); null = unlimited
     */
    public static function create_woocommerce_product($ticket_id, $event_id, $type, $price, $quantity) {
        if (!function_exists('wc_get_product')) {
            return 0;
        }

        $ticket_title = get_the_title($ticket_id);
        $event_title = get_the_title($event_id);

        // Create product
        $product = new \WC_Product_Simple();
        $product->set_name($ticket_title);
        $product->set_status('publish');
        $product->set_catalog_visibility('visible');
        $product->set_description(sprintf(__('Ticket for %s', 'gps-courses'), $event_title));
        $product->set_regular_price($price);
        $product->set_price($price);

        // Set stock (unlimited / null: WooCommerce does not count stock)
        if (null !== $quantity && (int) $quantity > 0) {
            $product->set_manage_stock(true);
            $product->set_stock_quantity($quantity);
            $product->set_stock_status('instock');
        } else {
            $product->set_manage_stock(false);
            $product->set_stock_status('instock');
        }

        // Set categories
        $default_cat = get_option('gps_woo_product_category');
        if ($default_cat) {
            $product->set_category_ids([$default_cat]);
        }

        // Save product
        $product_id = $product->save();

        // Link product to event and ticket
        if ($product_id) {
            update_post_meta($product_id, '_gps_event_id', $event_id);
            update_post_meta($product_id, '_gps_ticket_id', $ticket_id);
        }

        return $product_id;
    }

    /**
     * Update ticket status based on availability dates
     */
    public static function update_ticket_status($ticket_id) {
        $start_date = get_post_meta($ticket_id, '_gps_ticket_start_date', true);
        $end_date   = get_post_meta($ticket_id, '_gps_ticket_end_date', true);

        // Convert datetime-local format to MySQL format for comparison
        if ($start_date) {
            $start_date = str_replace('T', ' ', $start_date) . ':00';
        }
        if ($end_date) {
            $end_date = str_replace('T', ' ', $end_date) . ':00';
        }

        $now = current_time('mysql');

        $status = 'inactive';

        if (empty($start_date) && empty($end_date)) {
            // No dates set, always active
            $status = 'active';
        } elseif (!empty($start_date) && empty($end_date)) {
            // Only start date set
            if ($now >= $start_date) {
                $status = 'active';
            }
        } elseif (empty($start_date) && !empty($end_date)) {
            // Only end date set
            if ($now <= $end_date) {
                $status = 'active';
            }
        } else {
            // Both dates set
            if ($now >= $start_date && $now <= $end_date) {
                $status = 'active';
            }
        }

        if (get_post_meta($ticket_id, '_gps_ticket_status', true) !== $status) {
            update_post_meta($ticket_id, '_gps_ticket_status', $status);
            Course_Catalog::bump();
            if ('active' === $status) {
                // A ticket went on sale: the course may now be open (Interest_List)
                do_action('gpsc_ticket_activated', (int) $ticket_id, (int) get_post_meta($ticket_id, '_gps_event_id', true));
            }
        }
        return $status;
    }

    /**
     * Check and update ticket schedules (run hourly)
     */
    public static function check_ticket_schedules() {
        // Only run on admin or front-end requests, not AJAX
        if (defined('DOING_AJAX') && DOING_AJAX) {
            return;
        }

        // Check if we need to run (once per hour)
        $last_check = get_transient('gps_ticket_schedule_check');
        if ($last_check) {
            return;
        }

        // Get all tickets
        $tickets = get_posts([
            'post_type'   => 'gps_ticket',
            'numberposts' => -1,
            'post_status' => 'publish',
        ]);

        foreach ($tickets as $ticket) {
            self::update_ticket_status($ticket->ID);
        }

        // Set transient to prevent running again for 1 hour
        set_transient('gps_ticket_schedule_check', true, HOUR_IN_SECONDS);
    }

    /**
     * Get active tickets for an event
     */
    public static function get_active_tickets($event_id) {
        $event_id = Editions::resolve($event_id); // a course with editions sells its current edition
        $tickets = get_posts([
            'post_type'   => 'gps_ticket',
            'numberposts' => -1,
            'post_status' => 'publish',
            'meta_query'  => [
                'relation' => 'AND',
                [
                    'key'   => '_gps_event_id',
                    'value' => $event_id,
                    'type'  => 'NUMERIC',
                ],
                [
                    'key'   => '_gps_ticket_status',
                    'value' => 'active',
                ],
            ],
            'orderby'     => 'meta_value',
            'meta_key'    => '_gps_ticket_type',
            'order'       => 'ASC',
        ]);

        return $tickets;
    }

    /**
     * Get ticket by type and event
     */
    public static function get_ticket_by_type($event_id, $type) {
        $event_id = Editions::resolve($event_id);
        $tickets = get_posts([
            'post_type'   => 'gps_ticket',
            'numberposts' => 1,
            'post_status' => 'publish',
            'meta_query'  => [
                'relation' => 'AND',
                [
                    'key'   => '_gps_event_id',
                    'value' => $event_id,
                    'type'  => 'NUMERIC',
                ],
                [
                    'key'   => '_gps_ticket_type',
                    'value' => $type,
                ],
            ],
        ]);

        return !empty($tickets) ? $tickets[0] : null;
    }

    /**
     * Add custom columns to tickets list
     */
    public static function add_ticket_columns($columns) {
        $new_columns = [];

        foreach ($columns as $key => $label) {
            $new_columns[$key] = $label;

            // Add internal label after title
            if ($key === 'title') {
                $new_columns['internal_label'] = __('Internal Label', 'gps-courses');
            }
        }

        // Add other columns before date
        $date_column = $new_columns['date'] ?? null;
        unset($new_columns['date']);

        $new_columns['event'] = __('Course', 'gps-courses');
        $new_columns['ticket_type'] = __('Type', 'gps-courses');
        $new_columns['price'] = __('Price', 'gps-courses');
        $new_columns['stock'] = __('Stock', 'gps-courses');
        $new_columns['status'] = __('Status', 'gps-courses');

        if ($date_column) {
            $new_columns['date'] = $date_column;
        }

        return $new_columns;
    }

    /**
     * Render custom column content
     */
    public static function render_ticket_columns($column, $post_id) {
        switch ($column) {
            case 'internal_label':
                $label = get_post_meta($post_id, '_gps_ticket_internal_label', true);
                if (!empty($label)) {
                    echo '<span style="background: #f0f0f1; padding: 3px 8px; border-radius: 3px; font-size: 12px; display: inline-block;">';
                    echo '<strong style="color: #d63638;">🏷</strong> ' . esc_html($label);
                    echo '</span>';
                } else {
                    echo '<span style="color: #999;">—</span>';
                }
                break;

            case 'event':
                $event_id = get_post_meta($post_id, '_gps_event_id', true);
                if ($event_id) {
                    $event = get_post($event_id);
                    if ($event) {
                        echo '<a href="' . get_edit_post_link($event_id) . '">' . esc_html($event->post_title) . '</a>';
                    }
                }
                break;

            case 'ticket_type':
                $type = get_post_meta($post_id, '_gps_ticket_type', true);
                if ($type) {
                    $badge_colors = [
                        'early_bird' => '#46b450',
                        'general'    => '#2271b1',
                        'vip'        => '#d63638',
                        'group'      => '#996800',
                    ];
                    $color = $badge_colors[$type] ?? '#646970';
                    $label = ucwords(str_replace('_', ' ', $type));
                    echo '<span style="background: ' . esc_attr($color) . '; color: #fff; padding: 3px 8px; border-radius: 3px; font-size: 11px; font-weight: 600; text-transform: uppercase;">';
                    echo esc_html($label);
                    echo '</span>';
                }
                break;

            case 'price':
                $price = get_post_meta($post_id, '_gps_ticket_price', true);
                if (function_exists('wc_price')) {
                    echo wc_price($price);
                } else {
                    echo '$' . number_format((float)$price, 2);
                }
                break;

            case 'stock':
                global $wpdb;

                // Check if manually sold out
                $manual_sold_out = get_post_meta($post_id, '_gps_manual_sold_out', true);

                // Get the actual meta value to check if it's set or empty
                $capacity = self::capacity($post_id);
                $is_unlimited = null === $capacity;
                $total_quantity = (int) $capacity;

                // Count sold tickets from COMPLETED orders only (HPOS compatible)
                $sold = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(DISTINCT t.id)
                    FROM {$wpdb->prefix}gps_tickets t
                    LEFT JOIN {$wpdb->prefix}wc_orders o ON t.order_id = o.id
                    LEFT JOIN {$wpdb->posts} p ON t.order_id = p.ID
                    WHERE t.ticket_type_id = %d AND (o.status = 'wc-completed' OR p.post_status = 'wc-completed')",
                    $post_id
                ));

                // Calculate available based on unlimited flag
                if ($is_unlimited) {
                    $available = '∞';
                    $total_display = '∞';
                } else {
                    $available = max(0, $total_quantity - $sold);
                    $total_display = $total_quantity;
                }

                // Color coding
                $color = '#46b450'; // Green
                if (!$is_unlimited) {
                    if ($available == 0) {
                        $color = '#d63638'; // Red - sold out
                    } else {
                        $percentage = ($available / $total_quantity) * 100;
                        if ($percentage <= 10) {
                            $color = '#d63638'; // Red
                        } elseif ($percentage <= 30) {
                            $color = '#f0b849'; // Orange
                        }
                    }
                }

                echo '<span style="font-weight: 600;">';
                echo '<span style="color: ' . esc_attr($color) . ';">' . esc_html($available) . '</span>';
                echo ' / ' . esc_html($total_display);
                echo '</span>';

                if ($sold > 0) {
                    echo '<br><small style="color: #646970;">(' . $sold . ' ' . __('sold', 'gps-courses') . ')</small>';
                }

                // Show manual sold out indicator
                if ($manual_sold_out) {
                    echo '<br><span style="background: #fff3cd; color: #856404; padding: 2px 8px; border-radius: 3px; font-size: 11px; display: inline-block; margin-top: 5px;">';
                    echo '<strong>⚠️ ' . __('Manual Sold Out', 'gps-courses') . '</strong>';
                    echo '</span>';
                }
                break;

            case 'status':
                $status = get_post_meta($post_id, '_gps_ticket_status', true) ?: 'inactive';
                $status_colors = [
                    'active'   => '#46b450',
                    'inactive' => '#999',
                    'expired'  => '#d63638',
                ];
                $color = $status_colors[$status] ?? '#646970';
                echo '<span style="color: ' . esc_attr($color) . '; font-weight: 600;">';
                echo '● ' . esc_html(ucfirst($status));
                echo '</span>';
                break;
        }
    }

    /**
     * Make columns sortable
     */
    public static function sortable_ticket_columns($columns) {
        $columns['event'] = 'event';
        $columns['ticket_type'] = 'ticket_type';
        $columns['price'] = 'price';
        $columns['status'] = 'status';
        return $columns;
    }

    /**
     * Seats of a ticket type, the one reader of _gps_ticket_quantity.
     * Seats left empty (or never set) = unlimited; 0 = sales stopped; N = N seats.
     * Do not read the meta with (int) get_post_meta(): that turns '' into 0.
     *
     * @return int|null null = unlimited
     */
    public static function capacity($ticket_id) {
        $q = get_post_meta((int) $ticket_id, '_gps_ticket_quantity', true);
        if (null === $q || false === $q || is_array($q) || '' === trim((string) $q)) {
            return null;
        }
        return (int) $q;
    }

    /**
     * Get stock information for a ticket type
     * Returns array with total, sold, and available counts
     */
    public static function get_ticket_stock($ticket_id) {
        global $wpdb;

        // Empty/not set = unlimited, "0" = sold out/disabled
        $capacity = self::capacity($ticket_id);
        $is_unlimited = null === $capacity;
        $total = (int) $capacity;

        // Count sold tickets from COMPLETED orders only (HPOS compatible)
        $sold = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT t.id)
            FROM {$wpdb->prefix}gps_tickets t
            LEFT JOIN {$wpdb->prefix}wc_orders o ON t.order_id = o.id
            LEFT JOIN {$wpdb->posts} p ON t.order_id = p.ID
            WHERE t.ticket_type_id = %d AND (o.status = 'wc-completed' OR p.post_status = 'wc-completed')",
            $ticket_id
        ));

        // Calculate available
        if ($is_unlimited) {
            $available = 999999; // Unlimited
        } else {
            $available = max(0, $total - (int) $sold);
        }

        return [
            'total' => $total,
            'sold' => (int) $sold,
            'available' => $available,
            'unlimited' => $is_unlimited,
        ];
    }

    /**
     * Get combined stock for all ticket types of an event
     * This is used to sync WooCommerce product stock
     */
    /**
     * Has this ticket's sale end date passed? Dates are stored as datetime-local
     * ("Y-m-d\TH:i"); a bare date counts until the end of that day.
     */
    public static function sale_ended($ticket_id, $now = null) {
        $end = str_replace(' ', 'T', (string) get_post_meta($ticket_id, '_gps_ticket_end_date', true));
        if ('' === $end) {
            return false;
        }
        if (10 === strlen($end)) {
            $end .= 'T23:59';
        }
        $now = $now ?: str_replace(' ', 'T', current_time('Y-m-d H:i'));
        return substr($end, 0, 16) < $now;
    }

    public static function get_event_total_stock($event_id) {
        global $wpdb;
        $event_id = Editions::resolve($event_id);

        // Get all ticket types for this event
        $tickets = get_posts([
            'post_type' => 'gps_ticket',
            'post_status' => 'publish',
            'numberposts' => -1,
            'meta_query' => [
                [
                    'key' => '_gps_event_id',
                    'value' => $event_id,
                    'type' => 'NUMERIC',
                ],
            ],
        ]);

        $total_available = 0;
        $has_unlimited = false;

        $now = str_replace(' ', 'T', current_time('Y-m-d H:i'));
        foreach ($tickets as $ticket) {
            // A ticket whose sale has ended (e.g. last year's edition of a reused
            // course) no longer adds seats to the product
            if (self::sale_ended($ticket->ID, $now)) {
                continue;
            }

            $stock = self::get_ticket_stock($ticket->ID);

            if ($stock['unlimited']) {
                $has_unlimited = true;
                break;
            }

            $total_available += $stock['available'];
        }

        return [
            'total_available' => $has_unlimited ? 999999 : $total_available,
            'unlimited' => $has_unlimited,
        ];
    }

    /**
     * Check if a ticket is sold out (either manually or by stock)
     *
     * @param int $ticket_id The ticket post ID
     * @return bool True if sold out, false otherwise
     */
    public static function is_sold_out($ticket_id) {
        // Check manual override first
        $manual_sold_out = get_post_meta($ticket_id, '_gps_manual_sold_out', true);
        if ($manual_sold_out) {
            return true;
        }

        // Check actual stock
        $stock = self::get_ticket_stock($ticket_id);
        return !$stock['unlimited'] && $stock['available'] == 0;
    }

    /**
     * Check if ticket is manually marked as sold out
     *
     * @param int $ticket_id The ticket post ID
     * @return bool True if manually sold out
     */
    public static function is_manually_sold_out($ticket_id) {
        return (bool) get_post_meta($ticket_id, '_gps_manual_sold_out', true);
    }
}
