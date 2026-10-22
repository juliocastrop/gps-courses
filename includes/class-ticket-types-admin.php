<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Ticket types in the GPS admin look: the Add / Edit ticket type screen
 * (post.php / post-new.php for gps_ticket) and the Ticket types list
 * (admin.php?page=gps-ticket-types, grouped by course).
 *
 * Presentation only. The edit screen keeps WordPress's own form (post.php):
 * the posted field names, the gps_ticket_nonce nonce and the save handler
 * (Tickets::save_ticket_meta, WooCommerce sync / auto-create) are unchanged.
 * The script moves the post title input and the Publish / Update buttons
 * into the cards; without it, WordPress's title and Publish box stay visible.
 *
 * The list replaces the WP_List_Table view: plain visits of
 * edit.php?post_type=gps_ticket are redirected here, while the Trash view,
 * the classic list (…&gps_view=classic, for Quick Edit / Bulk Edit) and every
 * bulk / row action request still reach edit.php. Bulk "Move to Trash" here
 * posts to edit.php with WordPress's own bulk-posts nonce.
 */
class Ticket_Types_Admin {

    const PAGE             = 'gps-ticket-types';
    const ACTION_DUPLICATE = 'gps_duplicate_ticket';

    /** Hook suffix of the list page */
    protected static $hook = '';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'register_page']);
        add_action('load-edit.php', [__CLASS__, 'redirect_list']);
        add_action('admin_post_' . self::ACTION_DUPLICATE, [__CLASS__, 'handle_duplicate']);
        // After WooCommerce registers wc-enhanced-select / its admin styles (priority 10)
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue'], 20);
        add_action('admin_notices', [__CLASS__, 'duplicated_notice']);
        // The editor draws its own two columns: one WordPress column, full width
        add_filter('screen_layout_columns', [__CLASS__, 'layout_columns']);
        add_filter('get_user_option_screen_layout_gps_ticket', [__CLASS__, 'layout_one']);
    }

    public static function layout_columns($columns) {
        $columns['gps_ticket'] = 1;
        return $columns;
    }

    public static function layout_one() {
        return 1;
    }

    /* ============================================================
     * Shared bits
     * ============================================================ */

    public static function list_url(array $args = []) {
        return add_query_arg(array_merge(['page' => self::PAGE], $args), admin_url('admin.php'));
    }

    public static function duplicate_url($ticket_id) {
        return wp_nonce_url(
            add_query_arg(['action' => self::ACTION_DUPLICATE, 'post' => (int) $ticket_id], admin_url('admin-post.php')),
            self::ACTION_DUPLICATE . '_' . (int) $ticket_id
        );
    }

    protected static function is_editor_screen() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        return $screen && 'post' === $screen->base && 'gps_ticket' === $screen->post_type;
    }

    protected static function is_list_screen($hook = '') {
        return (self::$hook && self::$hook === $hook)
            || (is_admin() && isset($_GET['page']) && self::PAGE === $_GET['page']);
    }

    /** Status pill of a ticket type: [key, label, tone]. Same logic as the old list (Admin_Lists::ticket_state). */
    public static function state($post) {
        $post = get_post($post);
        if (!$post || 'auto-draft' === $post->post_status) {
            return ['new', __('New', 'gps-courses'), 'neutral'];
        }
        if ('publish' !== $post->post_status) {
            $obj = get_post_status_object($post->post_status);
            return ['draft', ('draft' === $post->post_status || !$obj) ? __('Draft', 'gps-courses') : $obj->label, 'warn'];
        }
        $key = Admin_Lists::ticket_state($post->ID);
        $map = [
            'on_sale'   => [__('On sale', 'gps-courses'), 'ok'],
            'scheduled' => [__('Scheduled', 'gps-courses'), 'info'],
            'sold_out'  => [__('Sold out', 'gps-courses'), 'bad'],
            'ended'     => [__('Ended', 'gps-courses'), 'neutral'],
            'inactive'  => [__('Not on sale', 'gps-courses'), 'warn'],
        ];
        $m = isset($map[$key]) ? $map[$key] : $map['inactive'];
        return [$key, $m[0], $m[1]];
    }

    protected static function pill(array $state) {
        return '<span class="gps-tt-pill is-' . esc_attr($state[2]) . '"><span class="gps-tt-pill__dot" aria-hidden="true"></span>' . esc_html($state[1]) . '</span>';
    }

    /** "$2,500" (no decimals for whole amounts), plain text. */
    public static function money_text($amount) {
        if (null === $amount || '' === $amount) {
            return '';
        }
        $amount = (float) $amount;
        $dec    = floor($amount) == $amount ? 0 : 2;
        return self::currency_symbol() . number_format_i18n($amount, $dec);
    }

    protected static function currency_symbol() {
        $symbol = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$';
        return html_entity_decode((string) $symbol, ENT_QUOTES, 'UTF-8');
    }

    /** "Oct 1" this year, "Oct 1, 2027" otherwise. */
    protected static function short_date($value) {
        $value = str_replace('T', ' ', (string) $value);
        $ts    = '' !== $value ? strtotime($value) : false;
        if (!$ts) {
            return '';
        }
        return date_i18n(gmdate('Y', $ts) === current_time('Y') ? 'M j' : 'M j, Y', $ts);
    }

    protected static function sale_window($ticket_id) {
        $from  = self::short_date(get_post_meta($ticket_id, '_gps_ticket_start_date', true));
        $until = self::short_date(get_post_meta($ticket_id, '_gps_ticket_end_date', true));
        if ($from && $until) {
            return $from . ' – ' . $until;
        }
        if ($from) {
            /* translators: %s: date */
            return sprintf(__('From %s', 'gps-courses'), $from);
        }
        if ($until) {
            /* translators: %s: date */
            return sprintf(__('Until %s', 'gps-courses'), $until);
        }
        return __('No dates set', 'gps-courses');
    }

    /** Course title (+ edition) and its date range. */
    protected static function course_info($event_id) {
        $event_id = (int) $event_id;
        $event    = $event_id ? get_post($event_id) : null;
        if (!$event || 'gps_event' !== $event->post_type) {
            return null;
        }
        $start = (string) get_post_meta($event_id, '_gps_start_date', true);
        $end   = (string) get_post_meta($event_id, '_gps_end_date', true) ?: $start;
        $when  = $start ? (format_date_range($start, $end) ?: date_i18n(get_option('date_format'), strtotime($start))) : '';
        $page  = Editions::of($event_id) ?: $event_id; // an edition is shown on its course's page
        return [
            'id'    => $event_id,
            'title' => ('' !== $event->post_title ? $event->post_title : __('(no title)', 'gps-courses')) . Editions::title_suffix($event_id),
            'start' => $start,
            'end'   => $end,
            'when'  => $when,
            'past'  => '' !== $end && $end < current_time('Y-m-d'),
            'url'   => 'publish' === get_post_status($page) ? (string) get_permalink($page) : '',
        ];
    }

    /* ============================================================
     * Assets
     * ============================================================ */

    public static function enqueue($hook) {
        $editor = in_array($hook, ['post.php', 'post-new.php'], true) && self::is_editor_screen();
        $list   = self::is_list_screen($hook);
        if (!$editor && !$list) {
            return;
        }
        $set_css = GPSC_PATH . 'assets/css/admin-settings.css';
        $css     = GPSC_PATH . 'assets/css/admin-ticket-types.css';
        $js      = GPSC_PATH . 'assets/js/admin-ticket-types.js';

        wp_enqueue_style('gps-tt-font', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Montserrat:wght@700;800&display=swap', [], null);
        wp_enqueue_style('gps-settings', GPSC_URL . 'assets/css/admin-settings.css', ['gps-tt-font'], file_exists($set_css) ? (string) filemtime($set_css) : GPSC_VERSION);
        wp_enqueue_style('gps-ticket-types', GPSC_URL . 'assets/css/admin-ticket-types.css', ['gps-settings'], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);

        $deps = ['jquery'];
        if ($editor) {
            // Run after post.js has bound the Publish box (the buttons are moved, not copied)
            $deps[] = 'post';
            if (wp_script_is('wc-enhanced-select', 'registered')) {
                wp_enqueue_script('wc-enhanced-select');
                $deps[] = 'wc-enhanced-select';
            }
            if (wp_style_is('woocommerce_admin_styles', 'registered')) {
                wp_enqueue_style('woocommerce_admin_styles'); // select2 look of the product search
            }
        }
        wp_enqueue_script('gps-ticket-types', GPSC_URL . 'assets/js/admin-ticket-types.js', $deps, file_exists($js) ? (string) filemtime($js) : GPSC_VERSION, true);
        wp_localize_script('gps-ticket-types', 'gpsTicketTypes', [
            'currency' => self::currency_symbol(),
            'i18n'     => [
                'publish'      => __('Publish ticket type', 'gps-courses'),
                'save'         => __('Save ticket type', 'gps-courses'),
                'saveDraft'    => __('Save draft', 'gps-courses'),
                'newTicket'    => __('New ticket type', 'gps-courses'),
                'untitled'     => __('Ticket name', 'gps-courses'),
                /* translators: %d: item number */
                'item'         => __('Included item %d', 'gps-courses'),
                /* translators: 1: item number, 2: item text */
                'removeItem'   => __('Remove item %1$d: %2$s', 'gps-courses'),
                /* translators: %d: seats left */
                'seatsLeft'    => __('%d seats left', 'gps-courses'),
                'soldOut'      => __('Sold out', 'gps-courses'),
                /* translators: 1: seats, 2: seats left */
                'ofSeats'      => __('of %1$d · %2$d left', 'gps-courses'),
                'noSeats'      => __('of — · set the seats', 'gps-courses'),
                'linkOnSave'   => __('Linked when you save', 'gps-courses'),
                'newProduct'   => __('A new product will be created', 'gps-courses'),
                'newProductHelp' => __('Created when you save, with this name, price and stock.', 'gps-courses'),
                'today'        => __('Today', 'gps-courses'),
                /* translators: %s: date */
                'courseStarts' => __('Course starts %s', 'gps-courses'),
                /* translators: %s: date */
                'saleEnds'     => __('Sale ends %s', 'gps-courses'),
                /* translators: %d: number of selected ticket types */
                'selected'     => __('%d selected', 'gps-courses'),
            ],
        ]);
    }

    /* ============================================================
     * Edit screen
     * ============================================================ */

    /**
     * The whole editor, printed under the title (edit_form_after_title, inside
     * form#post). Tickets::render_ticket_meta() prints the nonce first.
     */
    public static function render_editor($post) {
        $id         = (int) $post->ID;
        $event_id   = (int) get_post_meta($id, '_gps_event_id', true);
        $type       = (string) get_post_meta($id, '_gps_ticket_type', true);
        $price      = get_post_meta($id, '_gps_ticket_price', true);
        $qty_meta   = get_post_meta($id, '_gps_ticket_quantity', true);
        $start_date = (string) get_post_meta($id, '_gps_ticket_start_date', true);
        $end_date   = (string) get_post_meta($id, '_gps_ticket_end_date', true);
        $product_id = (int) get_post_meta($id, '_gps_wc_product_id', true);
        $features   = (string) get_post_meta($id, '_gps_ticket_features', true);
        $internal   = (string) get_post_meta($id, '_gps_ticket_internal_label', true);
        $sold_out   = get_post_meta($id, '_gps_manual_sold_out', true);
        $is_new     = 'auto-draft' === $post->post_status;

        $course  = self::course_info($event_id);
        $state   = self::state($post);
        $stock   = $is_new ? ['total' => 0, 'sold' => 0, 'available' => 0, 'unlimited' => false] : Tickets::get_ticket_stock($id);
        $sold    = (int) $stock['sold'];
        $no_limit = '' === $qty_meta || false === $qty_meta;
        $seats   = $no_limit ? '' : (int) $qty_meta;
        $title   = '' !== $post->post_title ? $post->post_title : '';
        $lines   = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $features))));

        $types = [
            'early_bird' => __('Early Bird', 'gps-courses'),
            'general'    => __('General Admission', 'gps-courses'),
            'vip'        => __('VIP', 'gps-courses'),
            'group'      => __('Group', 'gps-courses'),
        ];

        $now_local = current_time('Y-m-d\TH:i');
        ?>
        <div id="gps-settings" class="gps-tt gps-tt-editor"
             data-sold="<?php echo (int) $sold; ?>"
             data-now="<?php echo esc_attr($now_local); ?>"
             data-course-start="<?php echo esc_attr($course ? $course['start'] : ''); ?>"
             data-course-start-label="<?php echo esc_attr($course && $course['start'] ? date_i18n('M j, Y', strtotime($course['start'])) : ''); ?>"
             data-course="<?php echo (int) $event_id; ?>"
             data-can-publish="<?php echo current_user_can(get_post_type_object('gps_ticket')->cap->publish_posts) ? '1' : '0'; ?>">

            <header class="gps-tt-header">
                <div class="gps-tt-header__text">
                    <a class="gps-tt-back" href="<?php echo esc_url(self::list_url()); ?>"><span aria-hidden="true">←</span> <?php esc_html_e('All ticket types', 'gps-courses'); ?></a>
                    <h1 class="gps-set-h1" data-gps-heading><?php echo esc_html('' !== $title ? $title : __('New ticket type', 'gps-courses')); ?></h1>
                    <?php if ($course) : ?>
                        <p class="gps-tt-lead"><?php echo esc_html($course['title'] . ($course['when'] ? ' · ' . $course['when'] : '')); ?></p>
                    <?php endif; ?>
                </div>
                <div class="gps-tt-header__actions">
                    <?php echo self::pill($state); ?>
                    <?php if ($course && $course['url']) : ?>
                        <a class="gps-set-btn gps-set-btn--secondary gps-tt-btn" href="<?php echo esc_url($course['url']); ?>" target="_blank" rel="noopener"><?php esc_html_e('View on course page', 'gps-courses'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'gps-courses'); ?></span></a>
                    <?php endif; ?>
                </div>
            </header>

            <div class="gps-tt-layout">
                <div class="gps-tt-main">

                    <section class="gps-set-card gps-tt-card" aria-labelledby="gps-tt-basics">
                        <div class="gps-set-card__head"><h2 id="gps-tt-basics"><?php esc_html_e('Ticket', 'gps-courses'); ?></h2></div>
                        <div class="gps-tt-grid">
                            <div class="gps-set-field gps-tt-span gps-tt-name">
                                <label for="title"><?php esc_html_e('Name customers see', 'gps-courses'); ?></label>
                                <div class="gps-tt-name__slot" data-gps-title-slot></div>
                            </div>
                            <div class="gps-set-field">
                                <label for="gps_event_id"><?php esc_html_e('Course', 'gps-courses'); ?> <span class="gps-tt-req" aria-hidden="true">*</span></label>
                                <select name="gps_event_id" id="gps_event_id" required>
                                    <option value=""><?php esc_html_e('— Select course —', 'gps-courses'); ?></option>
                                    <?php foreach (course_select_options($event_id) as $course_id => $course_label) : ?>
                                        <option value="<?php echo (int) $course_id; ?>" <?php selected($event_id, $course_id); ?>><?php echo esc_html($course_label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="gps-set-field">
                                <label for="gps_ticket_type"><?php esc_html_e('Type', 'gps-courses'); ?> <span class="gps-tt-req" aria-hidden="true">*</span></label>
                                <select name="gps_ticket_type" id="gps_ticket_type" required>
                                    <option value=""><?php esc_html_e('— Select type —', 'gps-courses'); ?></option>
                                    <?php foreach ($types as $value => $label) : ?>
                                        <option value="<?php echo esc_attr($value); ?>" <?php selected($type, $value); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="gps-set-field gps-tt-span">
                                <label for="gps_ticket_internal_label"><?php esc_html_e('Internal note', 'gps-courses'); ?></label>
                                <input type="text" name="gps_ticket_internal_label" id="gps_ticket_internal_label" value="<?php echo esc_attr($internal); ?>" placeholder="<?php esc_attr_e('Optional', 'gps-courses'); ?>" aria-describedby="gps-tt-internal-help">
                                <p class="gps-set-help" id="gps-tt-internal-help"><?php esc_html_e('Only admins see this, e.g. "Promo code AAID". It is never shown to customers.', 'gps-courses'); ?></p>
                            </div>
                        </div>
                    </section>

                    <section class="gps-set-card gps-tt-card" aria-labelledby="gps-tt-price">
                        <div class="gps-set-card__head"><h2 id="gps-tt-price"><?php esc_html_e('Price and seats', 'gps-courses'); ?></h2></div>
                        <div class="gps-tt-grid gps-tt-grid--3">
                            <div class="gps-set-field">
                                <label for="gps_ticket_price"><?php echo esc_html(sprintf(
                                    /* translators: %s: currency code */
                                    __('Price (%s)', 'gps-courses'),
                                    function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD'
                                )); ?> <span class="gps-tt-req" aria-hidden="true">*</span></label>
                                <span class="gps-tt-money">
                                    <span class="gps-tt-money__symbol" aria-hidden="true"><?php echo esc_html(self::currency_symbol()); ?></span>
                                    <input type="number" name="gps_ticket_price" id="gps_ticket_price" value="<?php echo esc_attr($price); ?>" min="0" step="0.01" required placeholder="200.00">
                                </span>
                            </div>
                            <div class="gps-set-field">
                                <label for="gps_ticket_quantity"><?php esc_html_e('Seats', 'gps-courses'); ?> <span class="gps-tt-req" aria-hidden="true">*</span></label>
                                <input type="number" name="gps_ticket_quantity" id="gps_ticket_quantity" value="<?php echo esc_attr($seats); ?>" min="0" step="1" required placeholder="<?php esc_attr_e('e.g. 40', 'gps-courses'); ?>" aria-describedby="gps-tt-seats-help">
                            </div>
                            <div class="gps-tt-sold" data-gps-sold>
                                <span class="gps-tt-sold__label"><?php esc_html_e('Sold', 'gps-courses'); ?></span>
                                <span class="gps-tt-sold__value"><?php echo (int) $sold; ?>
                                    <span class="gps-tt-sold__of" data-gps-sold-of><?php
                                    if ('' === $seats) {
                                        esc_html_e('of — · set the seats', 'gps-courses');
                                    } else {
                                        /* translators: 1: seats, 2: seats left */
                                        echo esc_html(sprintf(__('of %1$d · %2$d left', 'gps-courses'), $seats, max(0, $seats - $sold)));
                                    }
                                    ?></span>
                                </span>
                                <span class="gps-tt-bar" aria-hidden="true"><span class="gps-tt-bar__fill" data-gps-sold-bar style="width:<?php echo (int) ($seats ? min(100, round($sold * 100 / $seats)) : 0); ?>%"></span></span>
                            </div>
                        </div>
                        <p class="gps-set-help" id="gps-tt-seats-help"><?php esc_html_e('How many seats this ticket type sells; 0 stops sales. Sold counts completed orders. Stock stays in sync with the WooCommerce product.', 'gps-courses'); ?></p>
                        <?php if ($no_limit && !$is_new) : ?>
                            <p class="gps-tt-note"><?php esc_html_e('This ticket type has no seat limit yet. Enter the number of seats: saving stores it as the limit.', 'gps-courses'); ?></p>
                        <?php endif; ?>
                    </section>

                    <section class="gps-set-card gps-tt-card" aria-labelledby="gps-tt-window">
                        <div class="gps-set-card__head">
                            <h2 id="gps-tt-window"><?php esc_html_e("When it's on sale", 'gps-courses'); ?></h2>
                            <p><?php esc_html_e('The status updates by itself from these dates. Leave both empty to sell until the course takes place.', 'gps-courses'); ?></p>
                        </div>
                        <div class="gps-tt-grid">
                            <div class="gps-set-field">
                                <label for="gps_ticket_start_date"><?php esc_html_e('From', 'gps-courses'); ?></label>
                                <input type="datetime-local" name="gps_ticket_start_date" id="gps_ticket_start_date" value="<?php echo esc_attr($start_date); ?>">
                            </div>
                            <div class="gps-set-field">
                                <label for="gps_ticket_end_date"><?php esc_html_e('Until', 'gps-courses'); ?></label>
                                <input type="datetime-local" name="gps_ticket_end_date" id="gps_ticket_end_date" value="<?php echo esc_attr($end_date); ?>">
                            </div>
                        </div>
                        <div class="gps-tt-timeline" data-gps-timeline hidden>
                            <div class="gps-tt-timeline__track" aria-hidden="true">
                                <span class="gps-tt-timeline__window" data-gps-tl-window></span>
                                <span class="gps-tt-timeline__now" data-gps-tl-now></span>
                            </div>
                            <div class="gps-tt-timeline__labels">
                                <span data-gps-tl-left><?php echo esc_html(__('Today', 'gps-courses') . ' · ' . $state[1]); ?></span>
                                <span data-gps-tl-right></span>
                            </div>
                        </div>
                    </section>

                    <section class="gps-set-card gps-tt-card" aria-labelledby="gps-tt-incl">
                        <div class="gps-set-card__head">
                            <h2 id="gps-tt-incl"><?php esc_html_e("What's included", 'gps-courses'); ?></h2>
                            <p><?php esc_html_e('Shown as a checklist on the ticket card.', 'gps-courses'); ?></p>
                        </div>
                        <div class="gps-set-field" data-gps-features-plain>
                            <label for="gps_ticket_features"><?php esc_html_e('One item per line', 'gps-courses'); ?></label>
                            <textarea name="gps_ticket_features" id="gps_ticket_features" rows="5"><?php echo esc_textarea($features); ?></textarea>
                        </div>
                        <div class="gps-tt-features" data-gps-features hidden>
                            <div class="gps-tt-features__list" data-gps-features-list></div>
                            <button type="button" class="gps-tt-add" data-gps-feature-add><span aria-hidden="true">+</span> <?php esc_html_e('Add item', 'gps-courses'); ?></button>
                        </div>
                    </section>

                    <?php self::render_product_card($product_id); ?>

                </div>

                <aside class="gps-tt-aside" aria-label="<?php esc_attr_e('Sales and preview', 'gps-courses'); ?>">
                    <section class="gps-set-card gps-tt-card gps-tt-card--side" aria-labelledby="gps-tt-sales">
                        <div class="gps-set-card__head"><h2 id="gps-tt-sales"><?php esc_html_e('Sales', 'gps-courses'); ?></h2></div>
                        <label class="gps-tt-toggle" for="gps_manual_sold_out">
                            <input type="checkbox" name="gps_manual_sold_out" id="gps_manual_sold_out" value="1" <?php checked($sold_out, '1'); ?>>
                            <span><strong><?php esc_html_e('Mark as sold out', 'gps-courses'); ?></strong>
                                <span class="gps-tt-toggle__help"><?php esc_html_e('Stops sales now, whatever the stock. Visitors can join the waitlist.', 'gps-courses'); ?></span></span>
                        </label>
                        <?php if (!$is_new && 'publish' !== $post->post_status) : ?>
                            <p class="gps-tt-note"><?php esc_html_e('Draft: not on sale until you publish it.', 'gps-courses'); ?></p>
                        <?php endif; ?>
                        <div class="gps-tt-save" data-gps-save-slot></div>
                        <div class="gps-tt-save__meta">
                            <?php if (!$is_new && current_user_can('delete_post', $id) && 'trash' !== $post->post_status) : ?>
                                <a class="gps-tt-trash" href="<?php echo esc_url(get_delete_post_link($id)); ?>"><?php esc_html_e('Move to trash', 'gps-courses'); ?></a>
                            <?php endif; ?>
                            <span class="gps-tt-muted"><?php
                            if ($is_new) {
                                esc_html_e('Not saved yet', 'gps-courses');
                            } else {
                                /* translators: %s: date and time */
                                echo esc_html(sprintf(__('Last saved %s', 'gps-courses'), date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($post->post_modified))));
                            }
                            ?></span>
                        </div>
                    </section>

                    <section class="gps-set-card gps-tt-card gps-tt-card--side" aria-labelledby="gps-tt-prev">
                        <div class="gps-set-card__head"><h2 id="gps-tt-prev"><?php esc_html_e('On the course page', 'gps-courses'); ?></h2></div>
                        <div class="gps-tt-preview">
                            <div class="gps-tt-preview__top">
                                <span class="gps-tt-preview__name" data-gps-pv-name><?php echo esc_html('' !== $title ? $title : __('Ticket name', 'gps-courses')); ?></span>
                                <span class="gps-tt-preview__price" data-gps-pv-price><?php echo esc_html(self::money_text($price) ?: '—'); ?></span>
                            </div>
                            <ul class="gps-tt-preview__list" data-gps-pv-list>
                                <?php foreach ($lines as $line) : ?>
                                    <li><?php echo self::check_icon(); ?><span><?php echo esc_html($line); ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                            <span class="gps-tt-preview__seats" data-gps-pv-seats><?php
                            if ($sold_out || ('' !== $seats && $seats - $sold <= 0)) {
                                esc_html_e('Sold out', 'gps-courses');
                            } elseif ('' !== $seats) {
                                /* translators: %d: seats left */
                                echo esc_html(sprintf(__('%d seats left', 'gps-courses'), $seats - $sold));
                            }
                            ?></span>
                            <span class="gps-tt-preview__cta" aria-hidden="true"><?php esc_html_e('Register', 'gps-courses'); ?></span>
                        </div>
                    </section>
                </aside>
            </div>
        </div>
        <?php
    }

    public static function check_icon() {
        return '<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M3 8.5l3 3 7-7" fill="none" stroke="#b08d4f" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    }

    /**
     * WooCommerce product card. The posted field stays gps_wc_product_id (a
     * number input, the no-JS fallback); "Link another…" uses WooCommerce's
     * product search and only copies the chosen ID into that input.
     */
    protected static function render_product_card($product_id) {
        $product = ($product_id && function_exists('wc_get_product')) ? wc_get_product($product_id) : null;
        $has_wc  = function_exists('wc_get_product');
        ?>
        <section class="gps-set-card gps-tt-card" aria-labelledby="gps-tt-wc">
            <div class="gps-set-card__head"><h2 id="gps-tt-wc"><?php esc_html_e('WooCommerce product', 'gps-courses'); ?></h2></div>
            <div class="gps-tt-product" data-gps-product>
                <div class="gps-tt-product__info" aria-live="polite">
                    <?php if ($product) :
                        $bits = [
                            /* translators: %d: product ID */
                            sprintf(__('Product #%d', 'gps-courses'), $product_id),
                            self::money_text($product->get_price()) ?: __('no price', 'gps-courses'),
                        ];
                        if ($product->managing_stock()) {
                            /* translators: %d: stock quantity */
                            $bits[] = sprintf(__('stock %d', 'gps-courses'), (int) $product->get_stock_quantity());
                        } else {
                            $statuses = function_exists('wc_get_product_stock_status_options') ? wc_get_product_stock_status_options() : [];
                            $s = $product->get_stock_status();
                            $bits[] = isset($statuses[$s]) ? strtolower($statuses[$s]) : $s;
                        }
                        if ('publish' !== $product->get_status()) {
                            $obj = get_post_status_object($product->get_status());
                            $bits[] = $obj ? strtolower($obj->label) : $product->get_status();
                        }
                        $bits[] = __('kept in sync on save', 'gps-courses');
                        ?>
                        <span class="gps-tt-product__name" data-gps-product-name><?php echo esc_html($product->get_name()); ?></span>
                        <span class="gps-tt-product__meta" data-gps-product-meta><?php echo esc_html(implode(' · ', $bits)); ?></span>
                    <?php elseif (!$has_wc) : ?>
                        <span class="gps-tt-product__name" data-gps-product-name><?php echo esc_html($product_id ? sprintf(
                            /* translators: %d: product ID */
                            __('Product #%d', 'gps-courses'), $product_id) : __('No product linked', 'gps-courses')); ?></span>
                        <span class="gps-tt-product__meta" data-gps-product-meta><?php esc_html_e('WooCommerce is not active: products are not created or synced.', 'gps-courses'); ?></span>
                    <?php elseif ($product_id) : ?>
                        <span class="gps-tt-product__name" data-gps-product-name><?php
                        /* translators: %d: product ID */
                        echo esc_html(sprintf(__('Product #%d not found', 'gps-courses'), $product_id)); ?></span>
                        <span class="gps-tt-product__meta" data-gps-product-meta><?php esc_html_e('It may have been deleted. Link another product, or create a new one on save.', 'gps-courses'); ?></span>
                    <?php else : ?>
                        <span class="gps-tt-product__name" data-gps-product-name><?php esc_html_e('No product linked yet', 'gps-courses'); ?></span>
                        <span class="gps-tt-product__meta" data-gps-product-meta><?php esc_html_e('One is created automatically when you save.', 'gps-courses'); ?></span>
                    <?php endif; ?>
                </div>
                <div class="gps-tt-product__actions">
                    <?php if ($product) : ?>
                        <a class="gps-set-btn gps-set-btn--secondary gps-tt-btn" href="<?php echo esc_url(get_edit_post_link($product_id)); ?>"><?php esc_html_e('Open product', 'gps-courses'); ?></a>
                    <?php endif; ?>
                    <?php if ($has_wc) : ?>
                        <button type="button" class="gps-set-btn gps-set-btn--secondary gps-tt-btn" data-gps-product-link hidden aria-expanded="false" aria-controls="gps-tt-product-pick"><?php echo esc_html($product_id ? __('Link another…', 'gps-courses') : __('Link an existing product…', 'gps-courses')); ?></button>
                        <?php if ($product_id) : ?>
                            <button type="button" class="gps-tt-linkbtn" data-gps-product-new hidden><?php esc_html_e('Create a new one on save', 'gps-courses'); ?></button>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($has_wc) : ?>
                <div class="gps-set-field gps-tt-product__pick" id="gps-tt-product-pick" data-gps-product-pick hidden>
                    <label for="gps-tt-product-search"><?php esc_html_e('Find a product', 'gps-courses'); ?></label>
                    <select id="gps-tt-product-search" class="wc-product-search" style="width:100%" data-action="woocommerce_json_search_products" data-placeholder="<?php esc_attr_e('Search products by name…', 'gps-courses'); ?>" data-allow_clear="false"></select>
                    <div><button type="button" class="gps-tt-linkbtn" data-gps-product-cancel><?php esc_html_e('Keep the current product', 'gps-courses'); ?></button></div>
                </div>
            <?php endif; ?>
            <div class="gps-set-field gps-tt-product__plain" data-gps-product-plain>
                <label for="gps_wc_product_id"><?php esc_html_e('WooCommerce product ID', 'gps-courses'); ?></label>
                <input type="number" name="gps_wc_product_id" id="gps_wc_product_id" value="<?php echo esc_attr($product_id); ?>" min="0" step="1" class="gps-set-input--short" data-original="<?php echo esc_attr($product_id); ?>">
                <p class="gps-set-help"><?php esc_html_e('Link an existing product by its ID, or leave 0 to create one on save.', 'gps-courses'); ?></p>
            </div>
            <p class="gps-set-help"><?php esc_html_e('New ticket types create their product automatically on save; "Link another…" searches products by name.', 'gps-courses'); ?></p>
        </section>
        <?php
    }

    /** After Duplicate: say where the copy came from. */
    public static function duplicated_notice() {
        if (empty($_GET['gps_duplicated']) || !self::is_editor_screen()) {
            return;
        }
        $src = get_post(absint($_GET['gps_duplicated']));
        if (!$src || 'gps_ticket' !== $src->post_type) {
            return;
        }
        echo '<div class="notice notice-success is-dismissible"><p>';
        /* translators: %s: ticket type name */
        echo esc_html(sprintf(__('Copied from “%s”. Check the name, sale dates and seats, then save: its WooCommerce product is created on save.', 'gps-courses'), $src->post_title));
        echo '</p></div>';
    }

    /* ============================================================
     * Duplicate (admin-post.php?action=gps_duplicate_ticket)
     * ============================================================ */

    public static function handle_duplicate() {
        $id    = isset($_REQUEST['post']) ? absint($_REQUEST['post']) : 0;
        $nonce = isset($_REQUEST['_wpnonce']) ? sanitize_text_field(wp_unslash($_REQUEST['_wpnonce'])) : '';
        if (!$id || !wp_verify_nonce($nonce, self::ACTION_DUPLICATE . '_' . $id)) {
            wp_die(esc_html__('This link has expired. Go back to the ticket types and try again.', 'gps-courses'), '', ['response' => 403, 'back_link' => true]);
        }
        $src = get_post($id);
        if (!$src || 'gps_ticket' !== $src->post_type) {
            wp_die(esc_html__('Ticket type not found.', 'gps-courses'), '', ['response' => 404, 'back_link' => true]);
        }
        if (!current_user_can('edit_posts') || !current_user_can('edit_post', $id)) {
            wp_die(esc_html__('You are not allowed to copy this ticket type.', 'gps-courses'), '', ['response' => 403, 'back_link' => true]);
        }

        $new = wp_insert_post(wp_slash([
            'post_type'   => 'gps_ticket',
            'post_status' => 'draft',
            /* translators: %s: ticket type name */
            'post_title'  => sprintf(__('%s (copy)', 'gps-courses'), $src->post_title),
            'post_author' => get_current_user_id(),
            'menu_order'  => (int) $src->menu_order,
        ]), true);
        if (is_wp_error($new) || !$new) {
            wp_die(esc_html__('The copy could not be created.', 'gps-courses'), '', ['response' => 500, 'back_link' => true]);
        }
        $new = (int) $new;

        // Every _gps_* setting, except the product link (a new product is
        // created when the copy is saved) and the sold / on-sale state
        $skip = ['_gps_wc_product_id', '_gps_manual_sold_out', '_gps_ticket_status', Editions_Admin::META_HELD_PRODUCT];
        foreach ((array) get_post_meta($id) as $key => $values) {
            if (0 !== strpos($key, '_gps_') || in_array($key, $skip, true)) {
                continue;
            }
            foreach ((array) $values as $value) {
                add_post_meta($new, $key, wp_slash(maybe_unserialize($value)));
            }
        }
        update_post_meta($new, '_gps_manual_sold_out', '0');
        update_post_meta($new, '_gps_ticket_status', 'inactive');

        $edit = get_edit_post_link($new, 'raw');
        wp_safe_redirect($edit ? add_query_arg('gps_duplicated', $id, $edit) : self::list_url()); // never back to this URL
        exit;
    }

    /* ============================================================
     * List: admin.php?page=gps-ticket-types
     * ============================================================ */

    public static function register_page() {
        self::$hook = (string) add_submenu_page(
            Admin_Menu::PARENT,
            __('Ticket Types', 'gps-courses'),
            __('Ticket Types', 'gps-courses'),
            'edit_posts',
            self::PAGE,
            [__CLASS__, 'render_list']
        );
    }

    /**
     * Plain visits of the WordPress list go to the grouped list. Anything
     * else (Trash and other status views, the classic list, sorting, paging,
     * bulk / row actions) stays on edit.php.
     */
    public static function redirect_list() {
        if (!isset($_GET['post_type']) || 'gps_ticket' !== $_GET['post_type'] || 'GET' !== strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'))) {
            return;
        }
        $allowed = ['post_type', 'gps_course', 'gps_sale', 's', 'trashed', 'untrashed', 'deleted', 'locked', 'ids'];
        foreach (array_keys($_GET) as $key) {
            if (!in_array($key, $allowed, true)) {
                return;
            }
        }
        if (!current_user_can('edit_posts')) {
            return;
        }
        $args = [];
        if (!empty($_GET['gps_course'])) {
            $args['course'] = absint($_GET['gps_course']);
        }
        if (!empty($_GET['gps_sale'])) {
            $args['status'] = sanitize_key(wp_unslash($_GET['gps_sale']));
        }
        if (isset($_GET['s']) && '' !== $_GET['s']) {
            $args['search'] = sanitize_text_field(wp_unslash($_GET['s']));
        }
        foreach (['trashed', 'untrashed', 'deleted', 'locked'] as $key) {
            if (isset($_GET[$key])) {
                $args[$key] = absint($_GET[$key]);
            }
        }
        if (!empty($_GET['ids'])) {
            $args['ids'] = preg_replace('/[^0-9,]/', '', (string) wp_unslash($_GET['ids']));
        }
        wp_safe_redirect(self::list_url($args));
        exit;
    }

    /** Messages after Trash / Restore / Delete (from edit.php and post.php). */
    protected static function list_notices() {
        $out = [];
        $n   = isset($_GET['trashed']) ? absint($_GET['trashed']) : 0;
        if ($n) {
            /* translators: %d: number of ticket types */
            $msg = sprintf(_n('%d ticket type moved to the Trash.', '%d ticket types moved to the Trash.', $n, 'gps-courses'), $n);
            $ids = isset($_GET['ids']) ? preg_replace('/[^0-9,]/', '', (string) wp_unslash($_GET['ids'])) : '';
            $undo = $ids ? ' <a href="' . esc_url(wp_nonce_url(admin_url('edit.php?post_type=gps_ticket&doaction=undo&action=untrash&ids=' . $ids), 'bulk-posts')) . '">' . esc_html__('Undo', 'gps-courses') . '</a>' : '';
            $out[] = esc_html($msg) . $undo;
        }
        $n = isset($_GET['untrashed']) ? absint($_GET['untrashed']) : 0;
        if ($n) {
            /* translators: %d: number of ticket types */
            $out[] = esc_html(sprintf(_n('%d ticket type restored from the Trash (as a draft).', '%d ticket types restored from the Trash (as drafts).', $n, 'gps-courses'), $n));
        }
        $n = isset($_GET['deleted']) ? absint($_GET['deleted']) : 0;
        if ($n) {
            /* translators: %d: number of ticket types */
            $out[] = esc_html(sprintf(_n('%d ticket type permanently deleted.', '%d ticket types permanently deleted.', $n, 'gps-courses'), $n));
        }
        $n = isset($_GET['locked']) ? absint($_GET['locked']) : 0;
        if ($n) {
            /* translators: %d: number of ticket types */
            $out[] = esc_html(sprintf(_n('%d ticket type was not moved: someone else is editing it.', '%d ticket types were not moved: someone else is editing them.', $n, 'gps-courses'), $n));
        }
        foreach ($out as $html) {
            echo '<div class="notice notice-success is-dismissible"><p>' . $html . '</p></div>'; // escaped above
        }
    }

    /** The rows of the list, grouped by course and filtered. */
    protected static function list_groups($course, $status, $search) {
        $tickets = get_posts([
            'post_type'      => 'gps_ticket',
            'post_status'    => ['publish', 'draft', 'pending', 'future', 'private'],
            'posts_per_page' => -1,
            'no_found_rows'  => true,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ]);

        // A course with editions: its own tickets and its editions'
        $course_ids = [];
        if (is_numeric($course) && (int) $course > 0) {
            $course_ids = [(int) $course];
            if (Editions::is_master((int) $course)) {
                $course_ids = array_merge($course_ids, array_map('intval', wp_list_pluck(Editions::all((int) $course, 'any'), 'ID')));
            }
        }
        $needle = function_exists('mb_strtolower') ? mb_strtolower($search) : strtolower($search);
        $lower  = function ($s) {
            return function_exists('mb_strtolower') ? mb_strtolower((string) $s) : strtolower((string) $s);
        };

        $groups  = [];
        $courses = [];
        foreach ($tickets as $t) {
            $event_id = (int) get_post_meta($t->ID, '_gps_event_id', true);
            if (!array_key_exists($event_id, $courses)) {
                $courses[$event_id] = self::course_info($event_id);
            }
            $info = $courses[$event_id];

            if ($course_ids) {
                if (!in_array($event_id, $course_ids, true)) {
                    continue;
                }
            } elseif ('past' === $course) {
                if (!$info || !$info['past']) {
                    continue;
                }
            } elseif ('all' !== $course) { // upcoming (default): not past, or no course
                if ($info && $info['past']) {
                    continue;
                }
            }

            if ('' !== $needle) {
                $hay = $lower($t->post_title . ' ' . get_post_meta($t->ID, '_gps_ticket_internal_label', true) . ' ' . ($info ? $info['title'] : ''));
                if (false === strpos($hay, $needle)) {
                    continue;
                }
            }

            $state = self::state($t);
            if ('' !== $status && $state[0] !== $status) {
                continue;
            }

            $key = $info ? $event_id : 0;
            if (!isset($groups[$key])) {
                $groups[$key] = ['course' => $info, 'rows' => []];
            }
            $groups[$key]['rows'][] = ['post' => $t, 'state' => $state];
        }

        // Newest course first (by start date), tickets without a course last
        uasort($groups, function ($a, $b) {
            if (!$a['course'] || !$b['course']) {
                return $a['course'] ? -1 : ($b['course'] ? 1 : 0);
            }
            $cmp = strcmp((string) $b['course']['start'], (string) $a['course']['start']);
            return $cmp ?: strnatcasecmp($a['course']['title'], $b['course']['title']);
        });
        // Rows: by sale start, then name
        foreach ($groups as &$g) {
            usort($g['rows'], function ($a, $b) {
                $sa = (string) get_post_meta($a['post']->ID, '_gps_ticket_start_date', true);
                $sb = (string) get_post_meta($b['post']->ID, '_gps_ticket_start_date', true);
                return strcmp($sa, $sb) ?: strnatcasecmp($a['post']->post_title, $b['post']->post_title);
            });
        }
        unset($g);
        return $groups;
    }

    public static function render_list() {
        if (!current_user_can('edit_posts')) {
            wp_die(esc_html__('You are not allowed to see ticket types.', 'gps-courses'));
        }
        $course = isset($_GET['course']) ? sanitize_key(wp_unslash($_GET['course'])) : '';
        $course = '' === $course ? 'upcoming' : $course;
        $status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
        $search = isset($_GET['search']) ? trim(sanitize_text_field(wp_unslash($_GET['search']))) : '';

        $groups   = self::list_groups($course, $status, $search);
        $count    = wp_count_posts('gps_ticket');
        $trash    = isset($count->trash) ? (int) $count->trash : 0;
        $statuses = [
            ''          => __('Any status', 'gps-courses'),
            'on_sale'   => __('On sale', 'gps-courses'),
            'scheduled' => __('Scheduled', 'gps-courses'),
            'sold_out'  => __('Sold out', 'gps-courses'),
            'ended'     => __('Ended', 'gps-courses'),
            'inactive'  => __('Not on sale', 'gps-courses'),
            'draft'     => __('Draft', 'gps-courses'),
        ];
        $filtered = 'upcoming' !== $course || '' !== $status || '' !== $search;
        ?>
        <div class="wrap gps-tt-wrap">
            <div id="gps-settings" class="gps-tt gps-tt-list">
                <header class="gps-tt-header">
                    <div class="gps-tt-header__text">
                        <h1 class="gps-set-h1"><?php esc_html_e('Ticket types', 'gps-courses'); ?></h1>
                        <p class="gps-tt-lead"><?php esc_html_e('Grouped by course. Status follows the sale dates and stock.', 'gps-courses'); ?></p>
                    </div>
                    <a class="gps-set-btn gps-set-btn--primary gps-tt-btn" href="<?php echo esc_url(admin_url('post-new.php?post_type=gps_ticket')); ?>"><?php esc_html_e('Add ticket type', 'gps-courses'); ?></a>
                </header>
                <hr class="wp-header-end">
                <?php self::list_notices(); ?>

                <form class="gps-tt-filters" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" role="search" aria-label="<?php esc_attr_e('Filter ticket types', 'gps-courses'); ?>">
                    <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>">
                    <div class="gps-set-field">
                        <label for="gps-tt-f-course"><?php esc_html_e('Course', 'gps-courses'); ?></label>
                        <select name="course" id="gps-tt-f-course">
                            <option value="upcoming" <?php selected($course, 'upcoming'); ?>><?php esc_html_e('All upcoming courses', 'gps-courses'); ?></option>
                            <option value="past" <?php selected($course, 'past'); ?>><?php esc_html_e('Past courses', 'gps-courses'); ?></option>
                            <option value="all" <?php selected($course, 'all'); ?>><?php esc_html_e('All courses', 'gps-courses'); ?></option>
                            <optgroup label="<?php esc_attr_e('One course', 'gps-courses'); ?>">
                                <?php foreach (Admin_Lists::course_filter_options(is_numeric($course) ? (int) $course : 0) as $cid => $ctitle) : ?>
                                    <option value="<?php echo (int) $cid; ?>" <?php selected($course, (string) $cid); ?>><?php echo esc_html($ctitle); ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        </select>
                    </div>
                    <div class="gps-set-field">
                        <label for="gps-tt-f-status"><?php esc_html_e('Status', 'gps-courses'); ?></label>
                        <select name="status" id="gps-tt-f-status">
                            <?php foreach ($statuses as $value => $label) : ?>
                                <option value="<?php echo esc_attr($value); ?>" <?php selected($status, $value); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="gps-set-field gps-tt-filters__search">
                        <label for="gps-tt-f-search"><?php esc_html_e('Search', 'gps-courses'); ?></label>
                        <input type="search" name="search" id="gps-tt-f-search" value="<?php echo esc_attr($search); ?>" placeholder="<?php esc_attr_e('Ticket or course name', 'gps-courses'); ?>">
                    </div>
                    <div class="gps-tt-filters__actions">
                        <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-tt-btn"><?php esc_html_e('Filter', 'gps-courses'); ?></button>
                        <?php if ($filtered) : ?>
                            <a class="gps-tt-linkbtn" href="<?php echo esc_url(self::list_url()); ?>"><?php esc_html_e('Reset', 'gps-courses'); ?></a>
                        <?php endif; ?>
                    </div>
                </form>

                <form class="gps-tt-bulk" method="get" action="<?php echo esc_url(admin_url('edit.php')); ?>" data-gps-bulk>
                    <input type="hidden" name="post_type" value="gps_ticket">
                    <?php wp_nonce_field('bulk-posts'); ?>

                    <?php if (!$groups) : ?>
                        <div class="gps-set-card gps-tt-empty">
                            <p><strong><?php esc_html_e('No ticket types match these filters.', 'gps-courses'); ?></strong></p>
                            <p><?php if ($filtered) : ?><a href="<?php echo esc_url(self::list_url()); ?>"><?php esc_html_e('Show all upcoming courses', 'gps-courses'); ?></a> · <?php endif; ?><a href="<?php echo esc_url(admin_url('post-new.php?post_type=gps_ticket')); ?>"><?php esc_html_e('Add ticket type', 'gps-courses'); ?></a></p>
                        </div>
                    <?php else : ?>
                        <div class="gps-tt-bulkbar">
                            <span class="gps-tt-muted" data-gps-bulk-count aria-live="polite"></span>
                            <button type="submit" name="action" value="trash" class="gps-set-btn gps-set-btn--secondary gps-tt-btn gps-tt-btn--danger"><?php esc_html_e('Move selected to Trash', 'gps-courses'); ?></button>
                        </div>
                        <?php $n = 0; foreach ($groups as $group) : $n++; self::render_group($group, $n); endforeach; ?>
                    <?php endif; ?>
                </form>

                <p class="gps-tt-foot">
                    <a href="<?php echo esc_url(admin_url('edit.php?post_type=gps_ticket&post_status=trash')); ?>"><?php
                    /* translators: %d: number of ticket types in the trash */
                    echo esc_html(sprintf(__('Trash (%d)', 'gps-courses'), $trash)); ?></a>
                    <span aria-hidden="true">·</span>
                    <a href="<?php echo esc_url(admin_url('edit.php?post_type=gps_ticket&gps_view=classic')); ?>"><?php esc_html_e('Classic list (Quick Edit, Bulk Edit)', 'gps-courses'); ?></a>
                </p>
            </div>
        </div>
        <?php
    }

    protected static function render_group(array $group, $n) {
        $info = $group['course'];
        $hid  = 'gps-tt-g' . (int) $n;
        $add  = $info ? add_query_arg(['post_type' => 'gps_ticket', 'gps_event_id' => $info['id']], admin_url('post-new.php')) : admin_url('post-new.php?post_type=gps_ticket');
        ?>
        <section class="gps-set-card gps-tt-group" aria-labelledby="<?php echo esc_attr($hid); ?>">
            <div class="gps-tt-group__head">
                <h2 id="<?php echo esc_attr($hid); ?>"><?php
                if ($info) {
                    echo current_user_can('edit_post', $info['id'])
                        ? '<a href="' . esc_url(get_edit_post_link($info['id'])) . '">' . esc_html($info['title']) . '</a>'
                        : esc_html($info['title']);
                } else {
                    esc_html_e('No course linked', 'gps-courses');
                }
                ?></h2>
                <span class="gps-tt-group__meta"><?php echo $info && $info['when'] ? esc_html($info['when']) . ' · ' : ''; ?><a href="<?php echo esc_url($add); ?>"><?php esc_html_e('Add ticket type', 'gps-courses'); ?><?php if ($info) : ?><span class="screen-reader-text"> <?php echo esc_html(sprintf(
                    /* translators: %s: course title */
                    __('to %s', 'gps-courses'), $info['title'])); ?></span><?php endif; ?></a></span>
            </div>
            <div class="gps-tt-scroll">
                <table class="gps-tt-table">
                    <thead>
                        <tr>
                            <th scope="col" class="gps-tt-col-cb"><input type="checkbox" data-gps-select-all id="<?php echo esc_attr($hid); ?>-all"><label for="<?php echo esc_attr($hid); ?>-all" class="screen-reader-text"><?php esc_html_e('Select all ticket types of this course', 'gps-courses'); ?></label></th>
                            <th scope="col"><?php esc_html_e('Ticket', 'gps-courses'); ?></th>
                            <th scope="col" class="gps-tt-num"><?php esc_html_e('Price', 'gps-courses'); ?></th>
                            <th scope="col" class="gps-tt-col-sold"><?php esc_html_e('Sold', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('On sale', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Status', 'gps-courses'); ?></th>
                            <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Actions', 'gps-courses'); ?></span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($group['rows'] as $row) : self::render_row($row['post'], $row['state']); endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php
    }

    protected static function render_row($post, array $state) {
        $id       = (int) $post->ID;
        $title    = '' !== $post->post_title ? $post->post_title : __('(no title)', 'gps-courses');
        $note     = (string) get_post_meta($id, '_gps_ticket_internal_label', true);
        $stock    = Tickets::get_ticket_stock($id);
        $can_edit = current_user_can('edit_post', $id);
        $edit     = get_edit_post_link($id);
        $cb_id    = 'gps-tt-cb-' . $id;
        ?>
        <tr>
            <td class="gps-tt-col-cb">
                <?php if (current_user_can('delete_post', $id)) : ?>
                    <input type="checkbox" name="post[]" value="<?php echo $id; ?>" id="<?php echo esc_attr($cb_id); ?>"><label for="<?php echo esc_attr($cb_id); ?>" class="screen-reader-text"><?php echo esc_html(sprintf(
                        /* translators: %s: ticket type name */
                        __('Select %s', 'gps-courses'), $title)); ?></label>
                <?php endif; ?>
            </td>
            <td>
                <div class="gps-tt-cell-name">
                    <?php if ($can_edit) : ?>
                        <a class="gps-tt-rowtitle" href="<?php echo esc_url($edit); ?>"><?php echo esc_html($title); ?></a>
                    <?php else : ?>
                        <span class="gps-tt-rowtitle"><?php echo esc_html($title); ?></span>
                    <?php endif; ?>
                    <?php if ('' !== $note) : ?>
                        <span class="gps-tt-sub"><?php echo esc_html(sprintf(
                            /* translators: %s: internal note */
                            __('Internal: %s', 'gps-courses'), $note)); ?></span>
                    <?php endif; ?>
                </div>
            </td>
            <td class="gps-tt-num gps-tt-price"><?php echo esc_html(self::money_text(get_post_meta($id, '_gps_ticket_price', true)) ?: '—'); ?></td>
            <td class="gps-tt-col-sold">
                <?php if ($stock['unlimited']) : ?>
                    <span class="gps-tt-sub--strong"><?php echo esc_html(sprintf(
                        /* translators: %d: tickets sold */
                        __('%d sold · no limit', 'gps-courses'), $stock['sold'])); ?></span>
                <?php else :
                    $total = (int) $stock['total'];
                    $pct   = $total > 0 ? min(100, max($stock['sold'] > 0 ? 2 : 0, round($stock['sold'] * 100 / $total))) : 0;
                    ?>
                    <span class="gps-tt-sub--strong"><?php echo esc_html(sprintf(
                        /* translators: 1: sold, 2: seats */
                        __('%1$d of %2$d', 'gps-courses'), $stock['sold'], $total)); ?></span>
                    <span class="gps-tt-bar" aria-hidden="true"><span class="gps-tt-bar__fill<?php echo 'on_sale' === $state[0] ? '' : ' is-muted'; ?>" style="width:<?php echo (int) $pct; ?>%"></span></span>
                <?php endif; ?>
            </td>
            <td class="gps-tt-window"><?php echo esc_html(self::sale_window($id)); ?></td>
            <td><?php echo self::pill($state); ?></td>
            <td class="gps-tt-actions">
                <?php if ($can_edit) : ?>
                    <a href="<?php echo esc_url($edit); ?>"><?php esc_html_e('Edit', 'gps-courses'); ?><span class="screen-reader-text"> <?php echo esc_html($title); ?></span></a>
                    <span aria-hidden="true">·</span>
                    <a href="<?php echo esc_url(self::duplicate_url($id)); ?>"><?php esc_html_e('Duplicate', 'gps-courses'); ?><span class="screen-reader-text"> <?php echo esc_html($title); ?></span></a>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }
}
