<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * The review page: /review/<token>/ (Reviews::token()), served inside the
 * theme (site header and footer) by templates/page-review.php.
 *
 * GET shows the form (or the "thank you" screen with ?thanks=1), POST to the
 * same URL saves it. The page is never cached (nocache headers +
 * DONOTCACHEPAGE) and noindex, so the nonce in the form is always fresh.
 * The ticket comes from the signed token only, never from the form. ?rating=N
 * preselects the overall stars (the stars in the request email).
 *
 * Submissions are limited per token (RATE_MAX per hour).
 */
class Review_Page {

    const QUERY_VAR  = 'gps_review';
    const OPT_FLUSH  = 'gps_review_rewrite_flushed';
    const NONCE      = 'gps_review_form_';
    const RATE_MAX   = 8;

    /** @var array|null state of the current request (see resolve()) */
    protected static $state = null;

    public static function init() {
        add_action('init', [__CLASS__, 'add_rewrite_rules']);
        add_action('wp_loaded', [__CLASS__, 'maybe_flush_rewrite_rules']);
        add_filter('query_vars', [__CLASS__, 'query_vars']);
        add_action('template_redirect', [__CLASS__, 'handle'], 2);
        add_filter('template_include', [__CLASS__, 'template'], 99);
        add_filter('pre_get_document_title', [__CLASS__, 'document_title'], 99);
        add_filter('body_class', [__CLASS__, 'body_class']);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets'], 110);
        add_filter('wp_robots', [__CLASS__, 'robots'], 99);
        add_filter('redirect_canonical', [__CLASS__, 'no_value_on_page']);
        // Yoast: no canonical / meta of the home page on this virtual page
        add_filter('wpseo_canonical', [__CLASS__, 'no_value_on_page']);
        add_filter('wpseo_robots', [__CLASS__, 'yoast_robots']);
        add_filter('wpseo_opengraph_url', [__CLASS__, 'no_value_on_page']);
        add_filter('wpseo_json_ld_output', [__CLASS__, 'no_value_on_page']);
    }

    /* ============================================================
     * Routing
     * ============================================================ */

    public static function add_rewrite_rules() {
        add_rewrite_rule('^review/([A-Za-z0-9_-]+\.[a-f0-9]{32})/?$', 'index.php?' . self::QUERY_VAR . '=$matches[1]', 'top');
        add_rewrite_tag('%' . self::QUERY_VAR . '%', '([^&]+)');
    }

    /** Once per plugin version (like Certificate_Validation): register the /review/ rule. */
    public static function maybe_flush_rewrite_rules() {
        if (get_option(self::OPT_FLUSH) !== GPSC_VERSION) {
            self::add_rewrite_rules();
            flush_rewrite_rules(false);
            update_option(self::OPT_FLUSH, GPSC_VERSION, true);
        }
    }

    public static function query_vars($vars) {
        $vars[] = self::QUERY_VAR;
        return $vars;
    }

    public static function is_page() {
        return '' !== (string) get_query_var(self::QUERY_VAR);
    }

    /** URL of the page for a token. */
    protected static function self_url($token, array $args = []) {
        return add_query_arg($args, Reviews::url_for_token($token));
    }

    /* ============================================================
     * Request
     * ============================================================ */

    /**
     * Work out what to show. view: invalid | expired | ineligible | form | thanks | removed
     */
    protected static function resolve($token) {
        $v = Reviews::verify($token);
        $s = [
            'view'    => 'invalid',
            'token'   => $token,
            'ticket'  => null,
            'review'  => null,
            'person'  => null,
            'course'  => 0,
            'event'   => 0,
            'errors'  => [],
            'values'  => [],
            'reason'  => '',
        ];
        if (!$v || !Reviews::ready()) {
            return $s;
        }
        $ticket = Reviews::ticket($v['ticket_id']);
        if (!$ticket) {
            return $s;
        }
        $s['ticket'] = $ticket;
        $s['event']  = (int) $ticket->event_id;
        $s['course'] = Reviews::course_of((int) $ticket->event_id);
        $s['person'] = Reviews::person($ticket);
        $s['review'] = Reviews::for_ticket((int) $ticket->id);
        if ($v['expired']) {
            $s['view'] = 'expired';
            return $s;
        }
        $reason = Reviews::ineligible_reason($ticket);
        if ('' !== $reason) {
            $s['view']   = 'ineligible';
            $s['reason'] = $reason;
            return $s;
        }
        $s['view'] = 'form';
        if (isset($_GET['thanks']) && $s['review']) {
            $s['view'] = 'thanks';
        } elseif (isset($_GET['removed']) && !$s['review']) {
            $s['view'] = 'removed';
        }
        return $s;
    }

    public static function handle() {
        if (!self::is_page()) {
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow', true);
        }
        // A virtual page: not the blog home, not a 404
        global $wp_query;
        if ($wp_query instanceof \WP_Query) {
            $wp_query->is_404  = false;
            $wp_query->is_home = false;
        }
        status_header(200);

        $token = sanitize_text_field((string) get_query_var(self::QUERY_VAR));
        self::$state = self::resolve($token);

        if ('POST' === (isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : '') && 'form' === self::$state['view']) {
            self::handle_post();
        }
        if ('invalid' === self::$state['view']) {
            status_header(404);
        }
    }

    protected static function rate_limited($token) {
        $key = 'gps_rv_rl_' . substr(md5($token), 0, 24);
        $n   = (int) get_transient($key);
        if ($n >= self::RATE_MAX) {
            return true;
        }
        set_transient($key, $n + 1, HOUR_IN_SECONDS);
        return false;
    }

    protected static function handle_post() {
        $s      = &self::$state;
        $ticket = $s['ticket'];
        $nonce  = isset($_POST['_gps_rv_nonce']) ? sanitize_text_field(wp_unslash($_POST['_gps_rv_nonce'])) : '';
        if (!wp_verify_nonce($nonce, self::NONCE . (int) $ticket->id)) {
            $s['errors']['form'] = __('This form expired. Please send it again.', 'gps-courses');
            $s['values'] = self::posted_values();
            return;
        }
        if (self::rate_limited($s['token'])) {
            $s['errors']['form'] = __('Too many attempts. Please wait a few minutes and try again.', 'gps-courses');
            $s['values'] = self::posted_values();
            return;
        }

        $op = isset($_POST['gps_rv_op']) ? sanitize_key(wp_unslash($_POST['gps_rv_op'])) : 'submit';
        if ('remove' === $op) {
            if ($s['review']) {
                Reviews::remove_review((int) $ticket->id);
            }
            wp_safe_redirect(self::self_url($s['token'], ['removed' => 1]), 303);
            exit;
        }

        $values = self::posted_values();
        $s['values'] = $values;
        $aspects = Reviews::course_aspects($s['course']);
        $options = Reviews::display_options($s['person']);
        $errors  = [];

        if ($values['overall'] < 1 || $values['overall'] > 5) {
            $errors['overall'] = __('Choose an overall rating from 1 to 5 stars.', 'gps-courses');
        }
        $scores = [];
        foreach ($aspects as $id => $a) {
            $n = isset($values['aspects'][$id]) ? (int) $values['aspects'][$id] : 0;
            if ($n >= 1 && $n <= 5) {
                $scores[$id] = $n;
            } elseif ($a['required']) {
                /* translators: %s: aspect name */
                $errors['aspect-' . $id] = sprintf(__('Rate "%s".', 'gps-courses'), $a['name']);
            }
        }
        // Ratings of archived / turned-off aspects already on the review are kept
        if ($s['review']) {
            foreach (Reviews::aspect_scores($s['review']) as $id => $n) {
                if (!isset($aspects[$id])) {
                    $scores[$id] = $n;
                }
            }
        }
        $len = function_exists('mb_strlen') ? mb_strlen($values['body'], 'UTF-8') : strlen($values['body']);
        if ($len < Reviews::MIN_BODY) {
            /* translators: %d: minimum characters */
            $errors['body'] = sprintf(__('Write at least %d characters.', 'gps-courses'), Reviews::MIN_BODY);
        } elseif ($len > Reviews::MAX_BODY) {
            /* translators: %d: maximum characters */
            $errors['body'] = sprintf(__('Keep your review under %d characters.', 'gps-courses'), Reviews::MAX_BODY);
        }
        if (!isset($options[$values['display_mode']])) {
            $errors['display'] = __('Choose how your name appears.', 'gps-courses');
        }
        if (!$values['consent']) {
            $errors['consent'] = __('Tick the box to allow us to publish your review.', 'gps-courses');
        }
        if ($errors) {
            $s['errors'] = $errors;
            return;
        }

        $display = $options[$values['display_mode']];
        $id = Reviews::save_review($ticket, [
            'overall'      => $values['overall'],
            'aspects'      => $scores,
            'title'        => $values['title'],
            'body'         => $values['body'],
            'recommend'    => '' === $values['recommend'] ? null : ('yes' === $values['recommend'] ? 1 : 0),
            'display_mode' => $values['display_mode'],
            'display_name' => $display[0],
            'display_meta' => $display[1],
        ]);
        if (!$id) {
            $s['errors']['form'] = __('We could not save your review. Please try again in a moment.', 'gps-courses');
            return;
        }
        wp_safe_redirect(self::self_url($s['token'], ['thanks' => 1]), 303);
        exit;
    }

    /** Sanitized form values. */
    protected static function posted_values() {
        $p = wp_unslash($_POST);
        $clip = function ($s, $max) {
            return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
        };
        $aspects = [];
        if (isset($p['aspects']) && is_array($p['aspects'])) {
            foreach ($p['aspects'] as $id => $n) {
                if (is_scalar($n)) {
                    $aspects[sanitize_key($id)] = (int) $n;
                }
            }
        }
        $rec  = isset($p['recommend']) && is_scalar($p['recommend']) ? sanitize_key($p['recommend']) : '';
        $mode = isset($p['display_mode']) && is_scalar($p['display_mode']) ? sanitize_key($p['display_mode']) : '';
        $overall = isset($p['overall']) && is_scalar($p['overall']) ? (int) $p['overall'] : 0;
        return [
            'overall'      => $overall >= 1 && $overall <= 5 ? $overall : 0, // the form re-renders labels[overall]
            'aspects'      => $aspects,
            'title'        => $clip(trim(sanitize_text_field(isset($p['title']) && is_scalar($p['title']) ? $p['title'] : '')), Reviews::MAX_TITLE),
            'body'         => $clip(trim(sanitize_textarea_field(isset($p['body']) && is_scalar($p['body']) ? $p['body'] : '')), Reviews::MAX_BODY + 200),
            'recommend'    => in_array($rec, ['yes', 'no'], true) ? $rec : '',
            'display_mode' => in_array($mode, ['full', 'short', 'anon'], true) ? $mode : '',
            'consent'      => !empty($p['consent']),
        ];
    }

    /* ============================================================
     * Rendering
     * ============================================================ */

    /**
     * Everything the template needs.
     */
    public static function data() {
        $s = self::$state ?: self::resolve('');
        $course_title = $s['course'] ? html_entity_decode(get_the_title($s['course']), ENT_QUOTES, 'UTF-8') : '';
        $review = $s['review'];

        // Form values: what was posted, else the saved review, else defaults
        if ($s['values']) {
            $v = $s['values'];
        } elseif ($review) {
            $v = [
                'overall'      => (int) $review->overall,
                'aspects'      => Reviews::aspect_scores($review),
                'title'        => (string) $review->title,
                'body'         => (string) $review->body,
                'recommend'    => null === $review->recommend ? '' : ((int) $review->recommend ? 'yes' : 'no'),
                'display_mode' => (string) $review->display_mode,
                'consent'      => (bool) $review->consent,
            ];
        } else {
            $v = ['overall' => 0, 'aspects' => [], 'title' => '', 'body' => '', 'recommend' => '', 'display_mode' => '', 'consent' => false];
        }
        if (!$s['values'] && isset($_GET['rating'])) {
            $r = absint($_GET['rating']);
            if ($r >= 1 && $r <= 5) {
                $v['overall'] = $r;
            }
        }
        $options = $s['person'] ? Reviews::display_options($s['person']) : [];
        if (!isset($options[$v['display_mode']])) {
            $v['display_mode'] = $options ? (string) key($options) : 'anon';
        }

        $attended = '';
        if ($s['ticket']) {
            $day = substr(Reviews::checked_in_at((int) $s['ticket']->id), 0, 10);
            if ('' !== $day) {
                $attended = date_i18n('F Y', strtotime($day));
            }
        }
        $my_courses = function_exists('wc_get_account_endpoint_url') ? wc_get_account_endpoint_url('gps-courses') : home_url('/');

        return [
            'view'       => $s['view'],
            'reason'     => $s['reason'],
            'token'      => $s['token'],
            'action'     => $s['token'] ? Reviews::url_for_token($s['token']) : '',
            'nonce'      => $s['ticket'] ? wp_create_nonce(self::NONCE . (int) $s['ticket']->id) : '',
            'course'     => $course_title,
            'course_url' => $s['course'] && 'publish' === get_post_status($s['course']) ? get_permalink($s['course']) : '',
            'attended'   => $attended,
            'person'     => $s['person'],
            'full_name'  => $s['person'] ? trim(($s['person']['dentist'] ? __('Dr.', 'gps-courses') . ' ' : '') . trim($s['person']['first'] . ' ' . $s['person']['last'])) : '',
            'greeting'   => $s['person'] ? Reviews::greeting_name($s['person']) : '',
            'review'     => $review,
            'editing'    => (bool) $review,
            'aspects'    => $s['course'] ? Reviews::course_aspects($s['course']) : [],
            'labels'     => Reviews::score_labels(),
            'options'    => $options,
            'values'     => $v,
            'errors'     => $s['errors'],
            'google'     => Reviews::google_url(),
            'my_courses' => $my_courses,
            'account'    => function_exists('wc_get_page_permalink') ? wc_get_page_permalink('myaccount') : home_url('/'),
            'company'    => (string) get_option('gps_company_name', 'GPS Dental Training'),
            'contact'    => class_exists(__NAMESPACE__ . '\\Course_Page') ? Course_Page::contact_email() : (string) get_option('admin_email'),
        ];
    }

    public static function template($template) {
        if (!self::is_page() || null === self::$state) {
            return $template;
        }
        $ours = GPSC_PATH . 'templates/page-review.php';
        return file_exists($ours) ? $ours : $template;
    }

    public static function document_title($title) {
        if (!self::is_page()) {
            return $title;
        }
        return __('Your course review', 'gps-courses') . ' · ' . wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
    }

    public static function body_class($classes) {
        if (self::is_page()) {
            $classes[] = 'gps-review-page';
            $classes   = array_values(array_diff($classes, ['home', 'blog']));
        }
        return $classes;
    }

    public static function robots($robots) {
        if (self::is_page()) {
            return ['noindex' => true, 'nofollow' => true];
        }
        return $robots;
    }

    public static function yoast_robots($robots) {
        return self::is_page() ? 'noindex, nofollow' : $robots;
    }

    public static function no_value_on_page($value) {
        return self::is_page() ? false : $value;
    }

    public static function enqueue_assets() {
        if (!self::is_page()) {
            return;
        }
        Reviews::register_assets();
        wp_enqueue_style('gps-reviews');
        wp_enqueue_script('gps-reviews');
    }
}
