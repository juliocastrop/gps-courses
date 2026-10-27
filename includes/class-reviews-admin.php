<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Course reviews in the admin.
 *
 *  - GPS Courses › Courses › Reviews (admin.php?page=gps-reviews): KPIs,
 *    Pending / Published / Hidden / Requests, filters, moderation (approve,
 *    reply publicly, feature on home, hide, restore) and CSV export.
 *  - Settings › Course reviews (section "reviews"): rating aspects (stable IDs,
 *    archive / restore, never deleted), notifications, requests & display.
 *  - Course editor: "Course reviews" box to turn aspects off for one course.
 *
 * Every form posts to admin-post.php (gps_reviews_*) with its own nonce and
 * needs manage_options. Data: Reviews.
 */
class Reviews_Admin {

    const PAGE     = 'gps-reviews';
    const NONCE    = 'gps_reviews_admin';
    const PER_PAGE = 20;

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'add_menu'], 30);
        add_filter('gpsc_admin_hubs', [__CLASS__, 'hub_tab']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
        foreach (['moderate', 'export', 'renew', 'aspects', 'settings'] as $a) {
            add_action('admin_post_gps_reviews_' . $a, [__CLASS__, 'handle_' . $a]);
        }
        add_action('add_meta_boxes_gps_event', [__CLASS__, 'add_meta_box']);
        add_action('save_post_gps_event', [__CLASS__, 'save_meta_box'], 20);
    }

    public static function url(array $args = []) {
        return add_query_arg($args, admin_url('admin.php?page=' . self::PAGE));
    }

    public static function add_menu() {
        add_submenu_page(
            'gps-dashboard',
            __('Course reviews', 'gps-courses'),
            __('Course reviews', 'gps-courses'),
            'manage_options',
            self::PAGE,
            [__CLASS__, 'render_page']
        );
    }

    /** Courses hub: a "Reviews" tab after "Courses". */
    public static function hub_tab($hubs) {
        if (!isset($hubs['courses']['tabs']) || !is_array($hubs['courses']['tabs'])) {
            return $hubs;
        }
        $tab = ['label' => __('Reviews', 'gps-courses'), 'url' => 'admin.php?page=' . self::PAGE, 'cap' => 'manage_options', 'page' => self::PAGE];
        array_splice($hubs['courses']['tabs'], 1, 0, [$tab]);
        return $hubs;
    }

    protected static function is_screen() {
        $page = is_admin() && isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (self::PAGE === $page) {
            return 'list';
        }
        if (Settings::PAGE === $page && isset($_GET['section']) && 'reviews' === $_GET['section']) {
            return 'settings';
        }
        return '';
    }

    public static function enqueue() {
        $screen = self::is_screen();
        if ('' === $screen) {
            return;
        }
        $css = 'assets/css/admin-reviews.css';
        $js  = 'assets/js/admin-reviews.js';
        if ('list' === $screen) {
            $set = GPSC_PATH . 'assets/css/admin-settings.css';
            wp_enqueue_style('gps-rv-font', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap', [], null);
            wp_enqueue_style('gps-settings', GPSC_URL . 'assets/css/admin-settings.css', ['gps-rv-font'], file_exists($set) ? (string) filemtime($set) : GPSC_VERSION);
        }
        wp_enqueue_style('gps-admin-reviews', GPSC_URL . $css, ['gps-settings'], Reviews::asset_ver($css));
        wp_enqueue_script('gps-admin-reviews', GPSC_URL . $js, [], Reviews::asset_ver($js), true);
        wp_localize_script('gps-admin-reviews', 'gpsReviewsAdmin', [
            'i18n' => [
                'confirmHide'    => __('Hide this review? Hiding is only for spam, private data or abuse. A low rating alone is not a reason to hide a review.', 'gps-courses'),
                'confirmArchive' => __('Archive this aspect? It leaves the review form; past ratings and averages stay.', 'gps-courses'),
                'copied'         => __('Link copied', 'gps-courses'),
                'copyFail'       => __('Select the link and copy it', 'gps-courses'),
            ],
        ]);
    }

    /* ============================================================
     * Moderation screen
     * ============================================================ */

    protected static function counts() {
        global $wpdb;
        $out = ['pending' => 0, 'published' => 0, 'hidden' => 0, 'requests' => 0, 'avg' => 0.0, 'total' => 0];
        if (!Reviews::ready()) {
            return $out;
        }
        foreach ((array) $wpdb->get_results('SELECT status, COUNT(*) AS n FROM ' . Reviews::table() . ' GROUP BY status') as $r) {
            if (isset($out[$r->status])) {
                $out[$r->status] = (int) $r->n;
            }
            $out['total'] += (int) $r->n;
        }
        $out['avg']      = (float) $wpdb->get_var('SELECT AVG(overall) FROM ' . Reviews::table() . " WHERE status = 'published'");
        $out['requests'] = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Reviews::requests_table());
        return $out;
    }

    /** Current filters from the query string. */
    protected static function filters() {
        $status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : 'pending';
        if (!in_array($status, array_merge(Reviews::STATUSES, ['requests']), true)) {
            $status = 'pending';
        }
        $rating = isset($_GET['rating']) ? sanitize_key(wp_unslash($_GET['rating'])) : '';
        if (!in_array($rating, ['', '1', '2', '3', '4', '5', 'low'], true)) {
            $rating = '';
        }
        return [
            'status' => $status,
            'course' => isset($_GET['course']) ? absint($_GET['course']) : 0,
            'rating' => $rating,
            's'      => isset($_GET['s']) ? trim(sanitize_text_field(wp_unslash($_GET['s']))) : '',
            'paged'  => isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1,
        ];
    }

    /** WHERE (with values) of the review list for the filters (status included unless $any_status). */
    protected static function where(array $f, $any_status = false) {
        global $wpdb;
        $sql  = ['1=1'];
        $args = [];
        if (!$any_status) {
            $sql[]  = 'r.status = %s';
            $args[] = $f['status'];
        }
        if ($f['course']) {
            $sql[]  = 'r.course_id = %d';
            $args[] = $f['course'];
        }
        if ('low' === $f['rating']) {
            $sql[] = 'r.overall <= 3';
        } elseif ('' !== $f['rating']) {
            $sql[]  = 'r.overall = %d';
            $args[] = (int) $f['rating'];
        }
        if ('' !== $f['s']) {
            $like   = '%' . $wpdb->esc_like($f['s']) . '%';
            $sql[]  = '(r.title LIKE %s OR r.body LIKE %s OR r.display_name LIKE %s OR t.attendee_name LIKE %s OR t.attendee_email LIKE %s OR t.designated_attendee_name LIKE %s OR t.designated_attendee_email LIKE %s OR t.ticket_code LIKE %s)';
            $args   = array_merge($args, array_fill(0, 8, $like));
        }
        return [implode(' AND ', $sql), $args];
    }

    /** Courses that have reviews or requests (for the filter). */
    protected static function course_options() {
        global $wpdb;
        if (!Reviews::ready()) {
            return [];
        }
        $ids = array_unique(array_merge(
            array_map('intval', (array) $wpdb->get_col('SELECT DISTINCT course_id FROM ' . Reviews::table())),
            array_map('intval', (array) $wpdb->get_col('SELECT DISTINCT course_id FROM ' . Reviews::requests_table()))
        ));
        $out = [];
        foreach ($ids as $id) {
            if ($id && get_post($id)) {
                $out[$id] = html_entity_decode(get_the_title($id), ENT_QUOTES, 'UTF-8');
            }
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    protected static function notice() {
        $msg = isset($_GET['gps_rv_msg']) ? sanitize_key(wp_unslash($_GET['gps_rv_msg'])) : '';
        $map = [
            /* translators: %d: minimum number of published reviews */
            'approved'   => ['success', sprintf(__('Published. The Reviews section shows on the course page once the course has %d published reviews.', 'gps-courses'), (int) Reviews::setting('min_show'))],
            'hidden'     => ['success', __('Hidden. It no longer shows anywhere on the site.', 'gps-courses')],
            'restored'   => ['success', __('Restored.', 'gps-courses')],
            'replied'    => ['success', __('Reply saved.', 'gps-courses')],
            'featured'   => ['success', __('Featured on the home page.', 'gps-courses')],
            'unfeatured' => ['success', __('No longer featured.', 'gps-courses')],
            'renewed'    => ['success', __('New review link ready. The request hook ran again for GoHighLevel.', 'gps-courses')],
            'saved'      => ['success', __('Saved.', 'gps-courses')],
            'invalid'    => ['error', __('Nothing was changed: check the fields and try again.', 'gps-courses')],
            'name'       => ['error', __('Enter a name for the new aspect.', 'gps-courses')],
            'notable'    => ['error', __('The review tables are missing. Open Tools › Debug Info and repair the tables.', 'gps-courses')],
        ];
        if (isset($map[$msg])) {
            echo '<div class="notice notice-' . esc_attr($map[$msg][0]) . ' inline gps-rv-notice"><p>' . esc_html($map[$msg][1]) . '</p></div>';
        }
    }

    public static function render_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $f      = self::filters();
        $counts = self::counts();
        $rate   = $counts['requests'] ? round(100 * $counts['total'] / $counts['requests']) : 0;
        $cards  = [
            ['label' => __('Waiting for approval', 'gps-courses'), 'value' => number_format_i18n($counts['pending']), 'sub' => '', 'tone' => $counts['pending'] ? 'warn' : ''],
            ['label' => __('Published', 'gps-courses'), 'value' => number_format_i18n($counts['published']), 'sub' => '', 'tone' => ''],
            ['label' => __('Average rating', 'gps-courses'), 'value' => $counts['published'] ? number_format_i18n($counts['avg'], 1) : '—', 'sub' => __('published reviews', 'gps-courses'), 'tone' => '', 'star' => (bool) $counts['published']],
            ['label' => __('Response rate', 'gps-courses'), 'value' => $counts['requests'] ? $rate . '%' : '—',
                /* translators: 1: reviews, 2: requests */
                'sub' => sprintf(__('%1$s reviews / %2$s requests sent', 'gps-courses'), number_format_i18n($counts['total']), number_format_i18n($counts['requests'])), 'tone' => ''],
        ];
        $tabs = [
            'pending'   => sprintf('%s · %s', __('Pending', 'gps-courses'), number_format_i18n($counts['pending'])),
            'published' => sprintf('%s · %s', __('Published', 'gps-courses'), number_format_i18n($counts['published'])),
            'hidden'    => sprintf('%s · %s', __('Hidden', 'gps-courses'), number_format_i18n($counts['hidden'])),
            'requests'  => sprintf('%s · %s', __('Requests', 'gps-courses'), number_format_i18n($counts['requests'])),
        ];
        $export = wp_nonce_url(admin_url('admin-post.php?action=gps_reviews_export&status=' . rawurlencode($f['status']) . '&course=' . (int) $f['course'] . '&rating=' . rawurlencode($f['rating']) . '&s=' . rawurlencode($f['s'])), self::NONCE . '_export');
        $courses = self::course_options();
        ?>
        <div class="wrap gps-rv-wrap">
            <div id="gps-settings" class="gps-rv">
                <header class="gps-rv-header">
                    <div class="gps-rv-header__text">
                        <p class="gps-set-eyebrow"><?php esc_html_e('GPS Courses', 'gps-courses'); ?></p>
                        <h1 class="gps-set-h1"><?php esc_html_e('Course reviews', 'gps-courses'); ?></h1>
                    </div>
                    <div class="gps-rv-header__actions">
                        <?php if ('requests' !== $f['status']) : ?>
                            <a class="gps-set-btn gps-set-btn--secondary gps-rv-btn" href="<?php echo esc_url($export); ?>"><?php esc_html_e('Export CSV', 'gps-courses'); ?></a>
                        <?php endif; ?>
                        <a class="gps-set-btn gps-set-btn--secondary gps-rv-btn" href="<?php echo esc_url(Settings::url('reviews')); ?>"><?php esc_html_e('Review settings', 'gps-courses'); ?></a>
                    </div>
                </header>
                <hr class="wp-header-end">

                <?php self::notice(); ?>
                <?php if (!Reviews::ready()) : ?>
                    <div class="notice notice-error inline"><p><?php esc_html_e('The review tables are missing. They are created on the next plugin update check; Tools › Debug Info can repair them now.', 'gps-courses'); ?></p></div>
                <?php endif; ?>

                <section class="gps-rv-kpis" aria-label="<?php esc_attr_e('Key figures', 'gps-courses'); ?>">
                    <?php foreach ($cards as $card) : ?>
                        <div class="gps-rv-kpi">
                            <span class="gps-rv-kpi__label"><?php echo esc_html($card['label']); ?></span>
                            <span class="gps-rv-kpi__value<?php echo 'warn' === $card['tone'] ? ' is-warn' : ''; ?>"><?php echo esc_html($card['value']); ?><?php if (!empty($card['star'])) : ?> <span class="gps-rv-kpi__star" aria-hidden="true">★</span><?php endif; ?></span>
                            <?php if ('' !== $card['sub']) : ?><span class="gps-rv-kpi__sub"><?php echo esc_html($card['sub']); ?></span><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </section>

                <section class="gps-set-card gps-rv-card" aria-labelledby="gps-rv-list-h">
                    <h2 id="gps-rv-list-h" class="screen-reader-text"><?php esc_html_e('Reviews', 'gps-courses'); ?></h2>
                    <div class="gps-rv-bar">
                        <nav class="gps-rv-seg" aria-label="<?php esc_attr_e('Status', 'gps-courses'); ?>">
                            <?php foreach ($tabs as $key => $label) :
                                $on = $key === $f['status']; ?>
                                <a href="<?php echo esc_url(self::url(['status' => $key, 'course' => $f['course'] ?: null])); ?>"<?php echo $on ? ' class="is-current" aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
                            <?php endforeach; ?>
                        </nav>
                        <form class="gps-rv-filters" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" role="search" aria-label="<?php esc_attr_e('Filter reviews', 'gps-courses'); ?>">
                            <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>">
                            <input type="hidden" name="status" value="<?php echo esc_attr($f['status']); ?>">
                            <div class="gps-set-field">
                                <label for="gps-rv-f-course"><?php esc_html_e('Course', 'gps-courses'); ?></label>
                                <select id="gps-rv-f-course" name="course" data-gps-autosubmit>
                                    <option value="0"><?php esc_html_e('All courses', 'gps-courses'); ?></option>
                                    <?php foreach ($courses as $id => $title) : ?>
                                        <option value="<?php echo (int) $id; ?>"<?php selected($f['course'], $id); ?>><?php echo esc_html($title); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php if ('requests' !== $f['status']) : ?>
                                <div class="gps-set-field">
                                    <label for="gps-rv-f-rating"><?php esc_html_e('Rating', 'gps-courses'); ?></label>
                                    <select id="gps-rv-f-rating" name="rating" data-gps-autosubmit>
                                        <option value=""><?php esc_html_e('Any', 'gps-courses'); ?></option>
                                        <?php foreach ([5, 4, 3, 2, 1] as $n) : ?>
                                            <option value="<?php echo (int) $n; ?>"<?php selected($f['rating'], (string) $n); ?>><?php echo esc_html(sprintf(/* translators: %d: stars */ _n('%d star', '%d stars', $n, 'gps-courses'), $n)); ?></option>
                                        <?php endforeach; ?>
                                        <option value="low"<?php selected($f['rating'], 'low'); ?>><?php esc_html_e('3 stars or less', 'gps-courses'); ?></option>
                                    </select>
                                </div>
                            <?php endif; ?>
                            <div class="gps-set-field gps-rv-filters__search">
                                <label for="gps-rv-f-s"><?php esc_html_e('Search', 'gps-courses'); ?></label>
                                <input type="search" id="gps-rv-f-s" name="s" value="<?php echo esc_attr($f['s']); ?>" placeholder="<?php esc_attr_e('Name, email, text or ticket code', 'gps-courses'); ?>">
                            </div>
                            <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-rv-btn"><?php esc_html_e('Filter', 'gps-courses'); ?></button>
                        </form>
                    </div>

                    <?php
                    if ('requests' === $f['status']) {
                        self::render_requests($f);
                    } else {
                        self::render_reviews($f);
                    }
                    ?>
                    <p class="gps-rv-foot"><?php esc_html_e('Hiding is only for spam, private data or abuse. A low rating alone is not a reason to hide a review.', 'gps-courses'); ?></p>
                </section>
            </div>
        </div>
        <?php
    }

    protected static function pagination($total, array $f) {
        $pages = (int) ceil($total / self::PER_PAGE);
        if ($pages < 2) {
            return;
        }
        $links = paginate_links([
            'base'      => add_query_arg('paged', '%#%'),
            'format'    => '',
            'current'   => $f['paged'],
            'total'     => $pages,
            'prev_text' => __('‹ Previous', 'gps-courses'),
            'next_text' => __('Next ›', 'gps-courses'),
        ]);
        if ($links) {
            echo '<nav class="gps-rv-pages" aria-label="' . esc_attr__('Pages', 'gps-courses') . '">' . wp_kses_post($links) . '</nav>';
        }
    }

    protected static function render_reviews(array $f) {
        global $wpdb;
        if (!Reviews::ready()) {
            return;
        }
        list($where, $args) = self::where($f);
        $from   = 'FROM ' . Reviews::table() . " r LEFT JOIN {$wpdb->prefix}gps_tickets t ON t.id = r.ticket_id";
        $total  = (int) $wpdb->get_var($args ? $wpdb->prepare("SELECT COUNT(*) $from WHERE $where", $args) : "SELECT COUNT(*) $from WHERE $where");
        $order  = 'pending' === $f['status'] ? 'r.updated_at ASC, r.id ASC' : 'COALESCE(r.published_at, r.updated_at) DESC, r.id DESC';
        $q_args = array_merge($args, [self::PER_PAGE, ($f['paged'] - 1) * self::PER_PAGE]);
        $rows   = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT r.*, t.ticket_code, t.attendee_name, t.attendee_email, t.designated_attendee_name, t.designated_attendee_email $from WHERE $where ORDER BY $order LIMIT %d OFFSET %d",
            $q_args
        ));
        if (!$rows) {
            $empty = [
                'pending'   => __('No reviews waiting for approval.', 'gps-courses'),
                'published' => __('No published reviews yet.', 'gps-courses'),
                'hidden'    => __('No hidden reviews.', 'gps-courses'),
            ];
            echo '<p class="gps-rv-empty">' . esc_html('' !== $f['s'] || $f['course'] || '' !== $f['rating'] ? __('No reviews match these filters.', 'gps-courses') : $empty[$f['status']]) . '</p>';
            return;
        }
        $back = self::url(array_filter(['status' => $f['status'], 'course' => $f['course'] ?: null, 'rating' => $f['rating'] ?: null, 's' => $f['s'] ?: null, 'paged' => $f['paged'] > 1 ? $f['paged'] : null]));
        echo '<ul class="gps-rv-rows">';
        foreach ($rows as $r) {
            self::render_row($r, $back);
        }
        echo '</ul>';
        self::pagination($total, $f);
    }

    protected static function render_row($r, $back) {
        $name    = '' !== (string) $r->designated_attendee_name ? $r->designated_attendee_name : $r->attendee_name;
        $email   = '' !== (string) $r->designated_attendee_email ? $r->designated_attendee_email : $r->attendee_email;
        $course  = html_entity_decode(get_the_title((int) $r->course_id), ENT_QUOTES, 'UTF-8');
        $edition = (int) $r->event_id !== (int) $r->course_id && class_exists(__NAMESPACE__ . '\\Editions') ? Editions::edition_label((int) $r->event_id) : '';
        $when    = '' !== (string) $r->attended_at && '0000-00-00' !== (string) $r->attended_at ? date_i18n('F Y', strtotime($r->attended_at)) : '';
        $low     = (int) $r->overall <= 3;
        $bits    = [];
        foreach (Reviews::aspect_scores($r) as $id => $n) {
            $bits[] = Reviews::aspect_name($id) . ' ' . $n;
        }
        if (null !== $r->recommend) {
            $bits[] = (int) $r->recommend ? __('Recommends: yes', 'gps-courses') : __('Recommends: no', 'gps-courses');
        }
        /* translators: %s: date */
        $bits[] = sprintf(__('Submitted %s', 'gps-courses'), date_i18n('M j, Y', strtotime((string) $r->submitted_at)));
        if ((string) $r->updated_at !== (string) $r->submitted_at) {
            /* translators: %s: date */
            $bits[] = sprintf(__('edited %s', 'gps-courses'), date_i18n('M j', strtotime((string) $r->updated_at)));
        }
        $rid    = (int) $r->id;
        $course_url = 'publish' === get_post_status((int) $r->course_id) ? get_permalink((int) $r->course_id) : '';
        ?>
        <li class="gps-rv-row gps-rv-row--<?php echo esc_attr($r->status); ?>">
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-rv-row__form">
                <input type="hidden" name="action" value="gps_reviews_moderate">
                <input type="hidden" name="id" value="<?php echo (int) $rid; ?>">
                <input type="hidden" name="back" value="<?php echo esc_url($back); ?>">
                <?php wp_nonce_field(self::NONCE . '_mod_' . $rid); ?>

                <div class="gps-rv-row__who">
                    <strong><?php echo esc_html($name ?: '—'); ?></strong>
                    <span><?php echo esc_html($email); ?><?php if ($r->ticket_code) : ?> · <?php echo esc_html(sprintf(/* translators: %s: ticket code */ __('Ticket %s', 'gps-courses'), $r->ticket_code)); ?><?php endif; ?></span>
                    <span><?php echo esc_html(implode(' · ', array_filter([$course, $edition ?: $when]))); ?></span>
                    <span class="gps-rv-row__pills">
                        <span class="gps-rv-tag is-ok"><?php esc_html_e('Checked in', 'gps-courses'); ?></span>
                        <?php if ((int) $r->consent) : ?><span class="gps-rv-tag is-ok"><?php esc_html_e('Consent to publish', 'gps-courses'); ?></span><?php endif; ?>
                        <?php if ($low && '' === (string) $r->reply) : ?><span class="gps-rv-tag is-warn"><?php esc_html_e('Low rating · reply suggested', 'gps-courses'); ?></span><?php endif; ?>
                        <?php if ((int) $r->featured) : ?><span class="gps-rv-tag is-gold"><?php esc_html_e('Featured', 'gps-courses'); ?></span><?php endif; ?>
                    </span>
                </div>

                <div class="gps-rv-row__review">
                    <div class="gps-rv-row__meta"><?php echo Reviews::stars_html((int) $r->overall, 'gps-rv-stars'); // fixed markup ?><span><?php echo esc_html(implode(' · ', $bits)); ?></span></div>
                    <?php if ('' !== (string) $r->title) : ?><strong class="gps-rv-row__title"><?php echo esc_html($r->title); ?></strong><?php endif; ?>
                    <p class="gps-rv-row__body"><?php echo nl2br(esc_html((string) $r->body)); ?></p>
                    <span class="gps-rv-row__shown"><?php echo esc_html(sprintf(
                        /* translators: %s: name as shown */
                        __('Shown as: %s', 'gps-courses'),
                        Reviews::shown_name($r) . ('anon' !== $r->display_mode && '' !== (string) $r->display_meta ? ' · ' . $r->display_meta : '')
                    )); ?></span>
                    <?php if ('' !== (string) $r->reply) : ?>
                        <div class="gps-rv-row__reply"><strong><?php esc_html_e('Public reply', 'gps-courses'); ?></strong><span><?php echo nl2br(esc_html($r->reply)); ?></span></div>
                    <?php endif; ?>
                    <details class="gps-rv-row__replybox"<?php echo $low && 'pending' === $r->status && '' === (string) $r->reply ? ' open' : ''; ?>>
                        <summary class="gps-set-btn gps-set-btn--secondary gps-rv-btn"><?php echo '' !== (string) $r->reply ? esc_html__('Edit public reply', 'gps-courses') : esc_html__('Reply publicly', 'gps-courses'); ?></summary>
                        <div class="gps-rv-row__replyfield">
                            <label for="gps-rv-reply-<?php echo (int) $rid; ?>"><?php esc_html_e('Public reply (optional)', 'gps-courses'); ?></label>
                            <textarea id="gps-rv-reply-<?php echo (int) $rid; ?>" name="reply" rows="3" maxlength="2000"><?php echo esc_textarea((string) $r->reply); ?></textarea>
                            <p class="gps-set-help"><?php esc_html_e('Shown under the review on the course page. Leave it empty to remove the reply.', 'gps-courses'); ?></p>
                            <button type="submit" name="op" value="reply" class="gps-set-btn gps-set-btn--secondary gps-rv-btn"><?php esc_html_e('Save reply', 'gps-courses'); ?></button>
                        </div>
                    </details>
                </div>

                <div class="gps-rv-row__actions">
                    <?php if ('pending' === $r->status) : ?>
                        <button type="submit" name="op" value="approve" class="gps-set-btn gps-rv-btn gps-rv-btn--ok" data-gps-rv-approve data-with-reply="<?php esc_attr_e('Approve with reply', 'gps-courses'); ?>"><?php esc_html_e('Approve & publish', 'gps-courses'); ?></button>
                    <?php endif; ?>
                    <?php if ('hidden' === $r->status) : ?>
                        <button type="submit" name="op" value="restore" class="gps-set-btn gps-set-btn--primary gps-rv-btn"><?php echo $r->published_at ? esc_html__('Restore (publish again)', 'gps-courses') : esc_html__('Restore to pending', 'gps-courses'); ?></button>
                    <?php else : ?>
                        <button type="submit" name="op" value="<?php echo (int) $r->featured ? 'unfeature' : 'feature'; ?>" class="gps-set-btn gps-set-btn--secondary gps-rv-btn" aria-pressed="<?php echo (int) $r->featured ? 'true' : 'false'; ?>"><span aria-hidden="true"><?php echo (int) $r->featured ? '★' : '☆'; ?></span> <?php esc_html_e('Feature on home', 'gps-courses'); ?></button>
                    <?php endif; ?>
                    <?php if ($low && is_email($email)) : ?>
                        <a class="gps-set-btn gps-set-btn--secondary gps-rv-btn" href="<?php echo esc_url('mailto:' . $email . '?subject=' . rawurlencode(sprintf(/* translators: %s: course */ __('Your review of %s', 'gps-courses'), $course))); ?>"><?php esc_html_e('Contact privately', 'gps-courses'); ?></a>
                    <?php endif; ?>
                    <?php if ('published' === $r->status && $course_url) : ?>
                        <a class="gps-rv-link" href="<?php echo esc_url($course_url . '#reviews'); ?>" target="_blank" rel="noopener"><?php esc_html_e('View on the course page', 'gps-courses'); ?></a>
                    <?php endif; ?>
                    <?php if ('hidden' !== $r->status) : ?>
                        <button type="submit" name="op" value="hide" class="gps-set-btn gps-rv-btn gps-rv-btn--bad" data-gps-rv-confirm="hide"><?php esc_html_e('Hide (spam / private)', 'gps-courses'); ?></button>
                    <?php endif; ?>
                </div>
            </form>
        </li>
        <?php
    }

    protected static function render_requests(array $f) {
        global $wpdb;
        if (!Reviews::ready()) {
            return;
        }
        $where = ['1=1'];
        $args  = [];
        if ($f['course']) {
            $where[] = 'q.course_id = %d';
            $args[]  = $f['course'];
        }
        if ('' !== $f['s']) {
            $like    = '%' . $wpdb->esc_like($f['s']) . '%';
            $where[] = '(t.attendee_name LIKE %s OR t.attendee_email LIKE %s OR t.designated_attendee_name LIKE %s OR t.designated_attendee_email LIKE %s OR t.ticket_code LIKE %s)';
            $args    = array_merge($args, array_fill(0, 5, $like));
        }
        $where = implode(' AND ', $where);
        $from  = 'FROM ' . Reviews::requests_table() . " q LEFT JOIN {$wpdb->prefix}gps_tickets t ON t.id = q.ticket_id";
        $total = (int) $wpdb->get_var($args ? $wpdb->prepare("SELECT COUNT(*) $from WHERE $where", $args) : "SELECT COUNT(*) $from WHERE $where");
        $rows  = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT q.*, t.ticket_code, t.attendee_name, t.attendee_email, t.designated_attendee_name, t.designated_attendee_email $from WHERE $where ORDER BY q.requested_at DESC, q.id DESC LIMIT %d OFFSET %d",
            array_merge($args, [self::PER_PAGE, ($f['paged'] - 1) * self::PER_PAGE])
        ));
        if (!$rows) {
            echo '<p class="gps-rv-empty">' . esc_html__('No review requests yet. A request is recorded when a course certificate is sent.', 'gps-courses') . '</p>';
            return;
        }
        $back = self::url(array_filter(['status' => 'requests', 'course' => $f['course'] ?: null, 's' => $f['s'] ?: null, 'paged' => $f['paged'] > 1 ? $f['paged'] : null]));
        ?>
        <p class="gps-set-help"><?php esc_html_e('Requests are recorded when a course certificate is sent. WordPress does not email them: GoHighLevel sends the review email with the link below.', 'gps-courses'); ?></p>
        <div class="gps-set-scroll gps-rv-scroll" tabindex="0" role="region" aria-labelledby="gps-rv-list-h">
            <table class="gps-set-table gps-rv-table">
                <thead><tr>
                    <th scope="col"><?php esc_html_e('Attendee', 'gps-courses'); ?></th>
                    <th scope="col"><?php esc_html_e('Course', 'gps-courses'); ?></th>
                    <th scope="col"><?php esc_html_e('Requested', 'gps-courses'); ?></th>
                    <th scope="col"><?php esc_html_e('Link expires', 'gps-courses'); ?></th>
                    <th scope="col"><?php esc_html_e('Status', 'gps-courses'); ?></th>
                    <th scope="col"><?php esc_html_e('Review link', 'gps-courses'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $q) :
                    $name    = '' !== (string) $q->designated_attendee_name ? $q->designated_attendee_name : $q->attendee_name;
                    $email   = '' !== (string) $q->designated_attendee_email ? $q->designated_attendee_email : $q->attendee_email;
                    $exp_ts  = strtotime($q->expires_at . ' UTC');
                    $expired = $exp_ts < time();
                    $url     = Reviews::request_url($q);
                    if ($q->reviewed_at) {
                        $state = [__('Reviewed', 'gps-courses'), 'is-live'];
                    } elseif ($expired) {
                        $state = [__('Link expired', 'gps-courses'), ''];
                    } else {
                        $state = [__('Waiting', 'gps-courses'), 'is-warn'];
                    }
                    $title = html_entity_decode(get_the_title((int) $q->course_id), ENT_QUOTES, 'UTF-8');
                    $ed    = (int) $q->event_id !== (int) $q->course_id && class_exists(__NAMESPACE__ . '\\Editions') ? Editions::edition_label((int) $q->event_id) : '';
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html($name ?: '—'); ?></strong><span class="gps-set-sub"><?php echo esc_html($email); ?><?php echo $q->ticket_code ? ' · ' . esc_html($q->ticket_code) : ''; ?></span></td>
                        <td><?php echo esc_html($title); ?><?php if ($ed) : ?><span class="gps-set-sub"><?php echo esc_html(sprintf(/* translators: %s: edition */ __('Edition %s', 'gps-courses'), $ed)); ?></span><?php endif; ?></td>
                        <td><?php echo esc_html(date_i18n('M j, Y', strtotime((string) $q->requested_at))); ?></td>
                        <td><?php echo esc_html(wp_date('M j, Y', $exp_ts)); ?></td>
                        <td><span class="gps-set-pill <?php echo esc_attr($state[1]); ?>"><?php echo esc_html($state[0]); ?></span></td>
                        <td class="gps-rv-linkcell">
                            <?php if (!$expired && $url) : ?>
                                <label class="screen-reader-text" for="gps-rv-url-<?php echo (int) $q->id; ?>"><?php echo esc_html(sprintf(/* translators: %s: name */ __('Review link for %s', 'gps-courses'), $name)); ?></label>
                                <input type="text" readonly id="gps-rv-url-<?php echo (int) $q->id; ?>" value="<?php echo esc_attr($url); ?>" class="gps-rv-url" data-gps-rv-url>
                                <button type="button" class="gps-set-btn gps-set-btn--secondary gps-rv-btn" data-gps-rv-copy="gps-rv-url-<?php echo (int) $q->id; ?>"><?php esc_html_e('Copy', 'gps-courses'); ?></button>
                            <?php endif; ?>
                            <?php if (!$q->reviewed_at) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-rv-inline">
                                    <input type="hidden" name="action" value="gps_reviews_renew">
                                    <input type="hidden" name="ticket_id" value="<?php echo (int) $q->ticket_id; ?>">
                                    <input type="hidden" name="back" value="<?php echo esc_url($back); ?>">
                                    <?php wp_nonce_field(self::NONCE . '_renew_' . (int) $q->ticket_id); ?>
                                    <button type="submit" class="gps-rv-linkbtn"><?php esc_html_e('New link', 'gps-courses'); ?></button>
                                </form>
                            <?php endif; ?>
                            <span class="gps-rv-copied" role="status" aria-live="polite"></span>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        self::pagination($total, $f);
    }

    /* ============================================================
     * Handlers
     * ============================================================ */

    protected static function check() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage reviews.', 'gps-courses'), 403);
        }
    }

    protected static function back_to($fallback, $msg) {
        $back = isset($_POST['back']) ? esc_url_raw(wp_unslash($_POST['back'])) : '';
        $url  = $back ? $back : $fallback;
        $url  = add_query_arg('gps_rv_msg', $msg, remove_query_arg('gps_rv_msg', $url));
        wp_safe_redirect($url);
        exit;
    }

    public static function handle_moderate() {
        self::check();
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        check_admin_referer(self::NONCE . '_mod_' . $id);
        $review = Reviews::get($id);
        $op     = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
        if (!$review) {
            self::back_to(self::url(), 'invalid');
        }
        $reply = isset($_POST['reply']) ? (string) wp_unslash($_POST['reply']) : null;
        switch ($op) {
            case 'approve':
                if (null !== $reply && '' !== trim($reply)) {
                    Reviews::set_reply($id, $reply);
                }
                Reviews::set_status($id, 'published');
                $msg = 'approved';
                break;
            case 'hide':
                Reviews::set_status($id, 'hidden');
                $msg = 'hidden';
                break;
            case 'restore':
                Reviews::set_status($id, $review->published_at ? 'published' : 'pending');
                $msg = 'restored';
                break;
            case 'reply':
                Reviews::set_reply($id, (string) $reply);
                $msg = 'replied';
                break;
            case 'feature':
            case 'unfeature':
                Reviews::set_featured($id, 'feature' === $op);
                $msg = 'feature' === $op ? 'featured' : 'unfeatured';
                break;
            default:
                $msg = 'invalid';
        }
        self::back_to(self::url(), $msg);
    }

    public static function handle_renew() {
        self::check();
        $ticket_id = isset($_POST['ticket_id']) ? absint($_POST['ticket_id']) : 0;
        check_admin_referer(self::NONCE . '_renew_' . $ticket_id);
        $url = $ticket_id ? Reviews::issue_request($ticket_id, true) : '';
        self::back_to(self::url(['status' => 'requests']), $url ? 'renewed' : 'invalid');
    }

    public static function handle_export() {
        global $wpdb;
        self::check();
        check_admin_referer(self::NONCE . '_export');
        if (!Reviews::ready()) {
            wp_die(esc_html__('The review tables are missing.', 'gps-courses'));
        }
        $f = self::filters();
        list($where, $args) = self::where($f, 'requests' === $f['status']);
        $sql = 'SELECT r.*, t.ticket_code, t.attendee_name, t.attendee_email, t.designated_attendee_name, t.designated_attendee_email FROM '
             . Reviews::table() . " r LEFT JOIN {$wpdb->prefix}gps_tickets t ON t.id = r.ticket_id WHERE $where ORDER BY r.id DESC";
        $rows = (array) $wpdb->get_results($args ? $wpdb->prepare($sql, $args) : $sql);

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=gps-course-reviews-' . gmdate('Y-m-d') . '.csv');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // Excel: UTF-8
        $aspects = Reviews::aspects();
        $head = ['Review ID', 'Status', 'Course', 'Edition', 'Attended', 'Submitted', 'Published', 'Overall'];
        foreach ($aspects as $a) {
            $head[] = $a['name'];
        }
        $head = array_merge($head, ['Recommends', 'Title', 'Review', 'Shown as', 'Attendee', 'Email', 'Ticket', 'Order', 'Public reply', 'Featured']);
        fputcsv($out, $head);
        // Spreadsheet formula injection: prefix cells that start with = + - @
        $cell = function ($v) {
            $v = (string) $v;
            return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
        };
        foreach ($rows as $r) {
            $scores = Reviews::aspect_scores($r);
            $line = [
                (int) $r->id,
                $r->status,
                html_entity_decode(get_the_title((int) $r->course_id), ENT_QUOTES, 'UTF-8'),
                (int) $r->event_id !== (int) $r->course_id && class_exists(__NAMESPACE__ . '\\Editions') ? Editions::edition_label((int) $r->event_id) : '',
                (string) $r->attended_at,
                (string) $r->submitted_at,
                (string) $r->published_at,
                (int) $r->overall,
            ];
            foreach (array_keys($aspects) as $aid) {
                $line[] = isset($scores[$aid]) ? $scores[$aid] : '';
            }
            $line = array_merge($line, [
                null === $r->recommend ? '' : ((int) $r->recommend ? 'yes' : 'no'),
                $r->title,
                $r->body,
                Reviews::shown_name($r) . ('anon' !== $r->display_mode && '' !== (string) $r->display_meta ? ' · ' . $r->display_meta : ''),
                '' !== (string) $r->designated_attendee_name ? $r->designated_attendee_name : $r->attendee_name,
                '' !== (string) $r->designated_attendee_email ? $r->designated_attendee_email : $r->attendee_email,
                $r->ticket_code,
                (int) $r->order_id,
                $r->reply,
                (int) $r->featured ? 'yes' : 'no',
            ]);
            fputcsv($out, array_map($cell, $line));
        }
        fclose($out);
        exit;
    }

    /* ============================================================
     * Settings › Course reviews
     * ============================================================ */

    public static function settings_url(array $args = []) {
        return add_query_arg($args, Settings::url('reviews'));
    }

    protected static function settings_back($msg) {
        wp_safe_redirect(self::settings_url(['gps_rv_msg' => $msg]));
        exit;
    }

    public static function render_settings() {
        $s       = Reviews::settings();
        $aspects = Reviews::aspects();
        $count   = count($aspects);
        $same    = 'no' !== $s['notify_same'];
        self::notice();
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-rv-aspectform">
            <input type="hidden" name="action" value="gps_reviews_aspects">
            <?php wp_nonce_field(self::NONCE . '_aspects'); ?>
            <?php // Enter in a name field submits the first button of the form: make it "Save", not the first row's "Move down" ?>
            <button type="submit" name="op" value="save" class="screen-reader-text" tabindex="-1" aria-hidden="true"><?php esc_html_e('Save aspects', 'gps-courses'); ?></button>
            <section class="gps-set-card gps-rv-set" aria-labelledby="gps-rv-aspects-title">
                <header class="gps-set-card__head gps-rv-set__head">
                    <h2 id="gps-rv-aspects-title"><?php esc_html_e('Rating aspects', 'gps-courses'); ?></h2>
                    <p><?php esc_html_e('Shown in the review form and averaged on the course page.', 'gps-courses'); ?></p>
                </header>
                <div class="gps-set-scroll">
                    <table class="gps-set-table gps-rv-aspects">
                        <thead><tr>
                            <th scope="col" class="gps-rv-aspects__order"><?php esc_html_e('Order', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Aspect', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Applies to', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Required', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Status', 'gps-courses'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php $i = 0; foreach ($aspects as $id => $a) :
                            $archived = 'active' !== $a['status'];
                            $i++; ?>
                            <tr class="<?php echo $archived ? 'is-archived' : ''; ?>">
                                <td class="gps-rv-aspects__order">
                                    <?php if ($i > 1) : ?>
                                        <button type="submit" name="op" value="<?php echo esc_attr('up|' . $id); ?>" class="gps-rv-move"><span aria-hidden="true">▲</span><span class="screen-reader-text"><?php echo esc_html(sprintf(/* translators: %s: aspect */ __('Move %s up', 'gps-courses'), $a['name'])); ?></span></button>
                                    <?php endif; ?>
                                    <?php if ($i < $count) : ?>
                                        <button type="submit" name="op" value="<?php echo esc_attr('down|' . $id); ?>" class="gps-rv-move"><span aria-hidden="true">▼</span><span class="screen-reader-text"><?php echo esc_html(sprintf(/* translators: %s: aspect */ __('Move %s down', 'gps-courses'), $a['name'])); ?></span></button>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <label class="screen-reader-text" for="gps-rv-a-name-<?php echo esc_attr($id); ?>"><?php esc_html_e('Aspect name', 'gps-courses'); ?></label>
                                    <input type="text" id="gps-rv-a-name-<?php echo esc_attr($id); ?>" name="aspects[<?php echo esc_attr($id); ?>][name]" value="<?php echo esc_attr($a['name']); ?>" maxlength="80" required>
                                    <span class="gps-set-sub"><code><?php echo esc_html($id); ?></code></span>
                                </td>
                                <td>
                                    <label class="screen-reader-text" for="gps-rv-a-applies-<?php echo esc_attr($id); ?>"><?php esc_html_e('Applies to', 'gps-courses'); ?></label>
                                    <select id="gps-rv-a-applies-<?php echo esc_attr($id); ?>" name="aspects[<?php echo esc_attr($id); ?>][applies]">
                                        <option value="all"<?php selected($a['applies'], 'all'); ?>><?php esc_html_e('All courses', 'gps-courses'); ?></option>
                                        <option value="hands_on"<?php selected($a['applies'], 'hands_on'); ?>><?php esc_html_e('Hands-on courses', 'gps-courses'); ?></option>
                                    </select>
                                </td>
                                <td><label class="gps-rv-check"><input type="checkbox" name="aspects[<?php echo esc_attr($id); ?>][required]" value="1"<?php checked($a['required']); ?>> <?php esc_html_e('Required', 'gps-courses'); ?></label></td>
                                <td class="gps-rv-aspects__status">
                                    <span class="gps-set-pill<?php echo $archived ? '' : ' is-live'; ?>"><?php echo $archived ? esc_html__('Archived', 'gps-courses') : esc_html__('Active', 'gps-courses'); ?></span>
                                    <button type="submit" name="op" value="<?php echo esc_attr(($archived ? 'restore|' : 'archive|') . $id); ?>" class="gps-rv-linkbtn"<?php echo $archived ? '' : ' data-gps-rv-confirm="archive"'; ?>>
                                        <?php echo $archived ? esc_html__('Restore', 'gps-courses') : esc_html__('Archive', 'gps-courses'); ?><span class="screen-reader-text"> <?php echo esc_html($a['name']); ?></span>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                            <tr class="gps-rv-aspects__new">
                                <td></td>
                                <td>
                                    <label class="screen-reader-text" for="gps-rv-a-new"><?php esc_html_e('New aspect name', 'gps-courses'); ?></label>
                                    <input type="text" id="gps-rv-a-new" name="new_name" value="" maxlength="80" placeholder="<?php esc_attr_e('New aspect, e.g. Course materials', 'gps-courses'); ?>">
                                </td>
                                <td>
                                    <label class="screen-reader-text" for="gps-rv-a-new-applies"><?php esc_html_e('Applies to', 'gps-courses'); ?></label>
                                    <select id="gps-rv-a-new-applies" name="new_applies">
                                        <option value="all"><?php esc_html_e('All courses', 'gps-courses'); ?></option>
                                        <option value="hands_on"><?php esc_html_e('Hands-on courses', 'gps-courses'); ?></option>
                                    </select>
                                </td>
                                <td><label class="gps-rv-check"><input type="checkbox" name="new_required" value="1"> <?php esc_html_e('Required', 'gps-courses'); ?></label></td>
                                <td><button type="submit" name="op" value="add" class="gps-set-btn gps-set-btn--secondary gps-rv-btn"><?php esc_html_e('+ Add aspect', 'gps-courses'); ?></button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="gps-set-help"><?php esc_html_e('Aspects keep a stable ID: renaming keeps past ratings; archiving removes an aspect from the form while old reviews and averages stay intact. Each course can turn individual aspects off in its editor ("Course reviews" box). "Hands-on courses" are courses whose format mentions hands-on or hybrid, or has no format.', 'gps-courses'); ?></p>
                <div class="gps-set-card__foot"><button type="submit" name="op" value="save" class="gps-set-btn gps-set-btn--primary"><?php esc_html_e('Save aspects', 'gps-courses'); ?></button></div>
            </section>
        </form>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-rv-settingsform">
            <input type="hidden" name="action" value="gps_reviews_settings">
            <?php wp_nonce_field(self::NONCE . '_settings'); ?>
            <div class="gps-rv-setgrid">
                <section class="gps-set-card gps-rv-set" aria-labelledby="gps-rv-notify-title">
                    <header class="gps-set-card__head"><h2 id="gps-rv-notify-title"><?php esc_html_e('Notifications', 'gps-courses'); ?></h2></header>
                    <div class="gps-set-fields">
                        <label class="gps-rv-check"><input type="checkbox" name="notify_same" value="1"<?php checked($same); ?> data-gps-rv-same aria-controls="gps-rv-emails-field">
                            <?php esc_html_e('Same list as course sale notifications', 'gps-courses'); ?></label>
                        <div class="gps-set-field" id="gps-rv-emails-field" data-gps-rv-emails>
                            <label for="gps_rv_emails"><?php esc_html_e('New review waiting for approval — send to', 'gps-courses'); ?></label>
                            <textarea id="gps_rv_emails" name="notify_emails" rows="3" class="gps-set-mono" aria-describedby="gps_rv_emails-help" data-own="<?php echo esc_attr((string) $s['notify_emails']); ?>" data-shared="<?php echo esc_attr(implode("\n", Settings::get_notification_emails())); ?>"><?php echo esc_textarea($same ? implode("\n", Settings::get_notification_emails()) : (string) $s['notify_emails']); ?></textarea>
                            <p class="gps-set-help" id="gps_rv_emails-help"><?php esc_html_e('One email per line. Used when the box above is not ticked; with the box ticked the purchase notification list in Settings › Purchase notifications is used.', 'gps-courses'); ?></p>
                        </div>
                        <label class="gps-rv-check"><input type="checkbox" name="highlight_low" value="1"<?php checked('no' !== $s['highlight_low']); ?>> <?php esc_html_e('Highlight ratings of 3 stars or less', 'gps-courses'); ?></label>
                        <label class="gps-rv-check"><input type="checkbox" name="digest" value="1"<?php checked('yes' === $s['digest']); ?>> <?php esc_html_e('Daily digest instead of one email per review', 'gps-courses'); ?></label>
                        <p class="gps-set-help"><?php echo wp_kses(sprintf(
                            /* translators: %s: link to Emails › All emails */
                            __('The texts of these emails ("New course review" and "Course reviews digest") are in %s.', 'gps-courses'),
                            '<a href="' . esc_url(admin_url('admin.php?page=gps-emails')) . '">' . esc_html__('Emails › All emails', 'gps-courses') . '</a>'
                        ), ['a' => ['href' => true]]); ?></p>
                    </div>
                </section>

                <section class="gps-set-card gps-rv-set" aria-labelledby="gps-rv-display-title">
                    <header class="gps-set-card__head"><h2 id="gps-rv-display-title"><?php esc_html_e('Requests & display', 'gps-courses'); ?></h2></header>
                    <div class="gps-set-fields">
                        <div class="gps-set-field gps-set-field--static">
                            <span class="gps-set-label"><?php esc_html_e('Ask for a review', 'gps-courses'); ?></span>
                            <p class="gps-set-static"><?php esc_html_e('When the certificate is sent. GoHighLevel sends the email (hook gps_review_requested); WordPress sends nothing.', 'gps-courses'); ?></p>
                        </div>
                        <div class="gps-set-field">
                            <label for="gps_rv_days"><?php esc_html_e('Review link expires after', 'gps-courses'); ?></label>
                            <select id="gps_rv_days" name="link_days">
                                <?php foreach ([14, 30, 60, 90, 180, 365] as $days) : ?>
                                    <option value="<?php echo (int) $days; ?>"<?php selected((int) $s['link_days'], $days); ?>><?php echo esc_html(sprintf(/* translators: %d: days */ _n('%d day', '%d days', $days, 'gps-courses'), $days)); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="gps-set-field">
                            <label for="gps_rv_min"><?php esc_html_e('Show the reviews section once a course has', 'gps-courses'); ?></label>
                            <select id="gps_rv_min" name="min_show" aria-describedby="gps_rv_min-help">
                                <?php foreach ([1, 2, 3, 4, 5, 10] as $n) : ?>
                                    <option value="<?php echo (int) $n; ?>"<?php selected((int) $s['min_show'], $n); ?>><?php echo esc_html(sprintf(/* translators: %d: number */ _n('%d published review', '%d or more published reviews', $n, 'gps-courses'), $n)); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="gps-set-help" id="gps_rv_min-help"><?php esc_html_e('Reviews of every edition count on the course page. The rating in search results (schema) follows the same rule.', 'gps-courses'); ?></p>
                        </div>
                        <div class="gps-set-field">
                            <label for="gps_rv_google"><?php esc_html_e('Google review link', 'gps-courses'); ?></label>
                            <input type="url" id="gps_rv_google" name="google_url" value="<?php echo esc_attr((string) $s['google_url']); ?>" placeholder="https://g.page/r/…/review" aria-describedby="gps_rv_google-help">
                            <p class="gps-set-help" id="gps_rv_google-help"><?php esc_html_e('Add it when the Google Business Profile is live. Every reviewer then sees "Review GPS on Google" (whatever their rating: Google does not allow asking only happy customers), and course pages show an "Also on Google" card.', 'gps-courses'); ?></p>
                        </div>
                    </div>
                </section>
            </div>
            <div class="gps-rv-savebar"><button type="submit" class="gps-set-btn gps-set-btn--primary"><?php esc_html_e('Save changes', 'gps-courses'); ?></button>
                <a class="gps-rv-link" href="<?php echo esc_url(self::url()); ?>"><?php esc_html_e('Open Course reviews', 'gps-courses'); ?></a></div>
        </form>
        <?php
    }

    public static function handle_aspects() {
        self::check();
        check_admin_referer(self::NONCE . '_aspects');
        $items  = Reviews::aspects();
        $posted = isset($_POST['aspects']) && is_array($_POST['aspects']) ? wp_unslash($_POST['aspects']) : [];
        // Names, "applies to" and required of every row
        foreach ($items as $id => $a) {
            if (!isset($posted[$id]) || !is_array($posted[$id])) {
                continue;
            }
            $p    = $posted[$id];
            $name = isset($p['name']) && is_scalar($p['name']) ? trim(sanitize_text_field($p['name'])) : '';
            if ('' !== $name) {
                $items[$id]['name'] = substr($name, 0, 80);
            }
            $items[$id]['applies']  = isset($p['applies']) && 'hands_on' === $p['applies'] ? 'hands_on' : 'all';
            $items[$id]['required'] = !empty($p['required']);
        }
        $op  = isset($_POST['op']) ? sanitize_text_field(wp_unslash($_POST['op'])) : 'save';
        $msg = 'saved';
        // A new aspect: from the "Add" button, or a name typed in the new row and saved
        $new_name = isset($_POST['new_name']) ? trim(sanitize_text_field(wp_unslash($_POST['new_name']))) : '';
        if ('add' === $op && '' === $new_name) {
            self::persist_aspects($items);
            self::settings_back('name');
        }
        if ('' !== $new_name) {
            $base = substr(sanitize_key(sanitize_title($new_name)), 0, 40) ?: 'aspect';
            if (in_array($base, ['new', 'none', 'all', 'overall'], true) || ctype_digit($base)) {
                $base = 'a-' . $base;
            }
            $id = $base;
            $n  = 2;
            while (isset($items[$id])) {
                $id = $base . '-' . $n++;
            }
            $items[$id] = [
                'id'       => $id,
                'name'     => substr($new_name, 0, 80),
                'required' => !empty($_POST['new_required']),
                'applies'  => isset($_POST['new_applies']) && 'hands_on' === $_POST['new_applies'] ? 'hands_on' : 'all',
                'status'   => 'active',
            ];
        }
        // Move / archive / restore
        if (false !== strpos($op, '|')) {
            list($verb, $target) = explode('|', $op, 2);
            $target = sanitize_key($target);
            if (isset($items[$target])) {
                if ('archive' === $verb || 'restore' === $verb) {
                    $items[$target]['status'] = 'archive' === $verb ? 'archived' : 'active';
                } elseif ('up' === $verb || 'down' === $verb) {
                    $keys = array_keys($items);
                    $pos  = array_search($target, $keys, true);
                    $swap = 'down' === $verb ? $pos + 1 : $pos - 1;
                    if (false !== $pos && isset($keys[$swap])) {
                        $tmp = $keys[$swap];
                        $keys[$swap] = $keys[$pos];
                        $keys[$pos]  = $tmp;
                        $sorted = [];
                        foreach ($keys as $k) {
                            $sorted[$k] = $items[$k];
                        }
                        $items = $sorted;
                    }
                }
            }
        }
        self::persist_aspects($items);
        self::settings_back($msg);
    }

    protected static function persist_aspects(array $items) {
        Reviews::save_aspects(array_values($items));
        // The review form and the course pages' averages use them
        if (class_exists(__NAMESPACE__ . '\\Course_Page')) {
            Course_Page::purge_all_courses();
        }
    }

    public static function handle_settings() {
        self::check();
        check_admin_referer(self::NONCE . '_settings');
        $old    = Reviews::settings();
        $emails = [];
        foreach (preg_split('/[\r\n,]+/', isset($_POST['notify_emails']) ? (string) wp_unslash($_POST['notify_emails']) : '') as $line) {
            $email = sanitize_email(trim($line));
            if (is_email($email)) {
                $emails[] = $email;
            }
        }
        $google = isset($_POST['google_url']) ? esc_url_raw(trim((string) wp_unslash($_POST['google_url'])), ['https', 'http']) : '';
        $same   = !empty($_POST['notify_same']);
        $new = [
            'notify_same'   => $same ? 'yes' : 'no',
            // With "same list" ticked the box shows that list: keep the own list as it was
            'notify_emails' => $same ? (string) $old['notify_emails'] : implode("\n", array_unique($emails)),
            'highlight_low' => !empty($_POST['highlight_low']) ? 'yes' : 'no',
            'digest'        => !empty($_POST['digest']) ? 'yes' : 'no',
            'link_days'     => max(1, min(365, isset($_POST['link_days']) ? absint($_POST['link_days']) : 60)),
            'min_show'      => max(1, min(50, isset($_POST['min_show']) ? absint($_POST['min_show']) : 3)),
            'google_url'    => $google && wp_http_validate_url($google) ? $google : '',
        ];
        update_option(Reviews::OPT_SETTINGS, $new, false);
        // The section threshold and the Google card change the course pages
        if (($old['min_show'] !== $new['min_show'] || $old['google_url'] !== $new['google_url']) && class_exists(__NAMESPACE__ . '\\Course_Page')) {
            Course_Page::purge_all_courses();
        }
        self::settings_back('saved');
    }

    /* ============================================================
     * Course editor box
     * ============================================================ */

    public static function add_meta_box($post) {
        if (!$post instanceof \WP_Post || (class_exists(__NAMESPACE__ . '\\Editions') && Editions::of($post->ID))) {
            return; // editions use their course's aspects
        }
        add_meta_box('gps_course_reviews', __('Course reviews', 'gps-courses'), [__CLASS__, 'render_meta_box'], 'gps_event', 'side', 'low');
    }

    public static function render_meta_box($post) {
        $off      = Reviews::aspects_off($post->ID);
        $hands_on = Reviews::is_hands_on($post->ID);
        $summary  = Reviews::summary($post->ID);
        wp_nonce_field('gps_course_reviews_box', 'gps_course_reviews_nonce');
        echo '<input type="hidden" name="gps_rv_box" value="1">';
        echo '<p style="margin-top:0">' . esc_html__('Ask attendees to rate:', 'gps-courses') . '</p>';
        $shown = 0;
        foreach (Reviews::aspects() as $id => $a) {
            if ('active' !== $a['status']) {
                continue;
            }
            $shown++;
            $na = 'hands_on' === $a['applies'] && !$hands_on;
            echo '<p style="margin:4px 0"><label><input type="checkbox" name="gps_rv_aspects_on[]" value="' . esc_attr($id) . '"' . checked(!in_array($id, $off, true), true, false) . disabled($na, true, false) . '> ' . esc_html($a['name']) . '</label>'
                . ($na ? ' <span class="description">(' . esc_html__('hands-on courses only', 'gps-courses') . ')</span>' : '') . '</p>';
        }
        if (!$shown) {
            echo '<p class="description">' . esc_html__('No active aspects.', 'gps-courses') . '</p>';
        }
        if ($summary['count']) {
            echo '<p>' . esc_html(sprintf(
                /* translators: 1: number of reviews, 2: average */
                _n('%1$s published review · %2$s ★', '%1$s published reviews · %2$s ★', $summary['count'], 'gps-courses'),
                number_format_i18n($summary['count']),
                number_format_i18n($summary['avg'], 1)
            )) . '</p>';
        }
        echo '<p><a href="' . esc_url(self::url(['status' => 'published', 'course' => (int) $post->ID])) . '">' . esc_html__('Reviews of this course', 'gps-courses') . '</a> · <a href="' . esc_url(Settings::url('reviews')) . '">' . esc_html__('Aspects', 'gps-courses') . '</a></p>';
    }

    public static function save_meta_box($post_id) {
        if (!isset($_POST['gps_rv_box'], $_POST['gps_course_reviews_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['gps_course_reviews_nonce'])), 'gps_course_reviews_box')
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
            || wp_is_post_revision($post_id)
            || !current_user_can('edit_post', $post_id)) {
            return;
        }
        $on  = isset($_POST['gps_rv_aspects_on']) && is_array($_POST['gps_rv_aspects_on']) ? array_map('sanitize_key', wp_unslash($_POST['gps_rv_aspects_on'])) : [];
        $off = [];
        $hands_on = Reviews::is_hands_on($post_id);
        foreach (Reviews::aspects() as $id => $a) {
            if ('active' !== $a['status']) {
                continue;
            }
            if ('hands_on' === $a['applies'] && !$hands_on) {
                // Disabled checkbox (not posted): keep what was saved
                if (in_array($id, Reviews::aspects_off($post_id), true)) {
                    $off[] = $id;
                }
                continue;
            }
            if (!in_array($id, $on, true)) {
                $off[] = $id;
            }
        }
        // Archived aspects keep their per-course choice
        foreach (Reviews::aspects_off($post_id) as $id) {
            $all = Reviews::aspects();
            if (isset($all[$id]) && 'active' !== $all[$id]['status']) {
                $off[] = $id;
            }
        }
        $off = array_values(array_unique($off));
        if ($off) {
            update_post_meta($post_id, Reviews::META_OFF, $off);
        } else {
            delete_post_meta($post_id, Reviews::META_OFF);
        }
    }
}
