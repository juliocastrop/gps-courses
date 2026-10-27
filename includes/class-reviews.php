<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Course reviews (written reviews, part 1).
 *
 * Only verified attendees review: the ticket is not cancelled, it was checked
 * in (a row in gps_attendance) and its order is not a test order. One review
 * per ticket; the reviewer is the ticket's effective attendee (designated
 * attendee first, else the buyer). Reviews are moderated before they show:
 * status pending | published | hidden (hidden is only for spam, private data
 * or abuse).
 *
 * Tables
 *   {prefix}gps_reviews          one row per ticket (event_id = the ticket's
 *                                course or edition, course_id = the master
 *                                course: reviews aggregate there)
 *   {prefix}gps_review_requests  one row per ticket asked for a review
 *                                (created when its certificate is sent)
 *
 * Options
 *   gps_review_aspects   [{id, name, required, applies (all|hands_on), status, order}]
 *                        stable slug IDs like Audience_Topics; ratings store the IDs
 *   gps_review_settings  notification and display settings (see defaults())
 * Course meta
 *   _gps_review_aspects_off  aspect IDs this course does not ask about
 *
 * Review link: /review/<token>/ (Review_Page), token = base64url(ticket_id.expiry)
 * + '.' + HMAC. No login needed; no email is sent by WordPress for the request
 * (GoHighLevel sends it, hooking gps_review_requested).
 *
 * Hooks fired
 *   gps_review_requested       ($ticket_id, $url)
 *   gps_review_submitted       ($review_id, $review)        new or edited review
 *   gps_review_status_changed  ($review_id, $new, $old, $review)  'removed' when the attendee deletes it
 */
class Reviews {

    const OPT_ASPECTS  = 'gps_review_aspects';
    const OPT_SETTINGS = 'gps_review_settings';
    const META_OFF     = '_gps_review_aspects_off';
    const CRON_DIGEST  = 'gpsc_reviews_digest';

    const STATUSES  = ['pending', 'published', 'hidden'];
    const MIN_BODY  = 40;
    const MAX_BODY  = 3000;
    const MAX_TITLE = 120;

    /** Reviews shown on the course page before "Show all". */
    const FIRST_SHOWN = 6;

    /** Review nodes in the course schema. */
    const SCHEMA_REVIEWS = 10;

    /** @var array|null per request */
    protected static $aspects = null;
    protected static $summary = [];

    public static function init() {
        add_action('gps_certificate_sent', [__CLASS__, 'on_certificate_sent']);
        add_action(self::CRON_DIGEST, [__CLASS__, 'run_digest']);
        add_action('init', [__CLASS__, 'schedule_digest']);
        add_filter('gpsc_course_page_data', [__CLASS__, 'course_page_data'], 10, 2);
        add_filter('gpsc_course_json_ld', [__CLASS__, 'course_json_ld'], 10, 2);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_course_assets'], 111);
        add_shortcode('gps_featured_reviews', [__CLASS__, 'shortcode_featured']);
        // Once a day: make sure the review tables exist (cheap SHOW queries)
        add_action('admin_init', [__CLASS__, 'daily_schema_check']);
    }

    /* ============================================================
     * Tables
     * ============================================================ */

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'gps_reviews';
    }

    public static function requests_table() {
        global $wpdb;
        return $wpdb->prefix . 'gps_review_requests';
    }

    /** Do both tables exist? (memoized per request) */
    public static function ready($fresh = false) {
        global $wpdb;
        static $ok = null;
        if (null === $ok || $fresh) {
            $a  = self::table();
            $b  = self::requests_table();
            $ok = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $a)) === $a
                && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $b)) === $b;
        }
        return $ok;
    }

    public static function daily_schema_check() {
        if (get_transient('gpsc_rv_schema_checked') || !class_exists(__NAMESPACE__ . '\\Activator')) {
            return;
        }
        set_transient('gpsc_rv_schema_checked', 1, DAY_IN_SECONDS);
        Activator::migrate_review_tables();
    }

    /* ============================================================
     * Settings
     * ============================================================ */

    public static function defaults() {
        return [
            'notify_same'    => 'yes',  // same list as the purchase notifications
            'notify_emails'  => '',     // own list (one per line) when notify_same is off
            'highlight_low'  => 'yes',  // flag ratings of 3 or less in the email
            'digest'         => 'no',   // one daily email instead of one per review
            'link_days'      => 60,     // review links work this many days
            'min_show'       => 3,      // published reviews before the course page shows the section
            'google_url'     => '',     // "Review GPS on Google" (shown to every reviewer, no gating)
        ];
    }

    public static function settings() {
        $saved = get_option(self::OPT_SETTINGS, []);
        $s     = array_merge(self::defaults(), is_array($saved) ? $saved : []);
        $s['link_days'] = max(1, min(365, (int) $s['link_days']));
        $s['min_show']  = max(1, min(50, (int) $s['min_show']));
        return $s;
    }

    public static function setting($key) {
        $s = self::settings();
        return isset($s[$key]) ? $s[$key] : null;
    }

    public static function google_url() {
        $url = trim((string) self::setting('google_url'));
        return '' !== $url && wp_http_validate_url($url) ? $url : '';
    }

    /** Who is emailed about new reviews. */
    public static function recipients() {
        $s = self::settings();
        if ('no' !== $s['notify_same']) {
            return Settings::get_notification_emails();
        }
        $out = [];
        foreach (preg_split('/[\r\n,]+/', (string) $s['notify_emails']) as $line) {
            $email = sanitize_email(trim($line));
            if (is_email($email)) {
                $out[] = $email;
            }
        }
        return $out ? array_values(array_unique($out)) : Settings::get_notification_emails();
    }

    /* ============================================================
     * Rating aspects (stable IDs, like Audience_Topics)
     * ============================================================ */

    protected static function aspect_defaults($id) {
        return [
            'id'       => $id,
            'name'     => '',
            'required' => false,
            'applies'  => 'all',      // all | hands_on
            'status'   => 'active',   // active | archived (never deleted: old ratings keep their name)
            'order'    => 0,
        ];
    }

    protected static function seed_aspects() {
        $seed = [
            ['hands-on', __('Hands-on practice', 'gps-courses'), true, 'hands_on'],
            ['instructor', __('Instructor', 'gps-courses'), true, 'all'],
            ['venue', __('Venue & organization', 'gps-courses'), false, 'all'],
        ];
        $out = [];
        foreach ($seed as $i => $s) {
            $a = self::aspect_defaults($s[0]);
            $a['name']     = $s[1];
            $a['required'] = $s[2];
            $a['applies']  = $s[3];
            $a['order']    = $i;
            $out[] = $a;
        }
        return $out;
    }

    /** Every aspect (active and archived), in order, keyed by ID. */
    public static function aspects() {
        if (null !== self::$aspects) {
            return self::$aspects;
        }
        $raw = get_option(self::OPT_ASPECTS, null);
        if (null === $raw) {
            // First load only: an existing option is never overwritten
            $raw = self::seed_aspects();
            add_option(self::OPT_ASPECTS, $raw, '', 'no');
        }
        $out = [];
        foreach (is_array($raw) ? array_values($raw) : [] as $i => $a) {
            if (!is_array($a) || empty($a['id'])) {
                continue;
            }
            $id = sanitize_key($a['id']);
            if ('' === $id || isset($out[$id])) {
                continue;
            }
            $a = array_merge(self::aspect_defaults($id), $a, ['id' => $id, 'order' => (int) $i]);
            $a['name']     = (string) $a['name'];
            $a['required'] = (bool) $a['required'];
            $a['applies']  = 'hands_on' === $a['applies'] ? 'hands_on' : 'all';
            $a['status']   = 'archived' === $a['status'] ? 'archived' : 'active';
            $out[$id] = $a;
        }
        return self::$aspects = $out;
    }

    public static function save_aspects(array $list) {
        $clean = [];
        foreach (array_values($list) as $i => $a) {
            if (!is_array($a) || empty($a['id'])) {
                continue;
            }
            $a = array_merge(self::aspect_defaults(sanitize_key($a['id'])), $a);
            $clean[] = [
                'id'       => sanitize_key($a['id']),
                'name'     => substr(sanitize_text_field((string) $a['name']), 0, 80),
                'required' => (bool) $a['required'],
                'applies'  => 'hands_on' === $a['applies'] ? 'hands_on' : 'all',
                'status'   => 'archived' === $a['status'] ? 'archived' : 'active',
                'order'    => $i,
            ];
        }
        update_option(self::OPT_ASPECTS, $clean, false);
        self::$aspects = null;
    }

    public static function aspect_name($id) {
        $all = self::aspects();
        return isset($all[$id]) ? $all[$id]['name'] : (string) $id;
    }

    /** Hands-on course? An empty format counts as hands-on (the course page shows "Hands-on course" then). */
    public static function is_hands_on($course_id) {
        $format = strtolower(trim((string) get_post_meta((int) $course_id, '_gps_format', true)));
        if ('' === $format) {
            return true;
        }
        return false !== strpos($format, 'hands') || false !== strpos($format, 'hybrid');
    }

    /** Aspect IDs the course turned off in its editor. */
    public static function aspects_off($course_id) {
        $off = get_post_meta((int) $course_id, self::META_OFF, true);
        return is_array($off) ? array_values(array_filter(array_map('sanitize_key', $off))) : [];
    }

    /** Active aspects the review form of this course asks about, keyed by ID. */
    public static function course_aspects($course_id) {
        $off      = self::aspects_off($course_id);
        $hands_on = self::is_hands_on($course_id);
        $out      = [];
        foreach (self::aspects() as $id => $a) {
            if ('active' !== $a['status'] || in_array($id, $off, true)) {
                continue;
            }
            if ('hands_on' === $a['applies'] && !$hands_on) {
                continue;
            }
            $out[$id] = $a;
        }
        return $out;
    }

    /** 5 => Excellent … 1 => Poor */
    public static function score_labels() {
        return [
            5 => __('Excellent', 'gps-courses'),
            4 => __('Very good', 'gps-courses'),
            3 => __('Good', 'gps-courses'),
            2 => __('Fair', 'gps-courses'),
            1 => __('Poor', 'gps-courses'),
        ];
    }

    /* ============================================================
     * Signed review links
     * ============================================================ */

    protected static function b64url_encode($s) {
        return rtrim(strtr(base64_encode((string) $s), '+/', '-_'), '=');
    }

    protected static function b64url_decode($s) {
        $s = strtr((string) $s, '-_', '+/');
        $pad = strlen($s) % 4;
        if ($pad) {
            $s .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode($s, true);
        return false === $out ? '' : $out;
    }

    protected static function sign($payload) {
        return substr(hash_hmac('sha256', (string) $payload, wp_salt('auth') . '|gps-review'), 0, 32);
    }

    /** Token for a ticket valid until $expires (unix time). */
    public static function token($ticket_id, $expires) {
        $payload = self::b64url_encode((int) $ticket_id . '.' . (int) $expires);
        return $payload . '.' . self::sign($payload);
    }

    /**
     * Read a token. Null when it was not issued by this site; otherwise
     * ['ticket_id', 'expires', 'expired'].
     */
    public static function verify($token) {
        $token = (string) $token;
        if (strlen($token) > 200 || !preg_match('/^([A-Za-z0-9_-]+)\.([a-f0-9]{32})$/', $token, $m)) {
            return null;
        }
        if (!hash_equals(self::sign($m[1]), $m[2])) {
            return null;
        }
        if (!preg_match('/^(\d{1,20})\.(\d{1,12})$/', self::b64url_decode($m[1]), $p)) {
            return null;
        }
        return [
            'ticket_id' => (int) $p[1],
            'expires'   => (int) $p[2],
            'expired'   => (int) $p[2] < time(),
        ];
    }

    /** Public URL of a token. */
    public static function url_for_token($token) {
        $base = get_option('permalink_structure') ? home_url('/review/' . $token . '/') : add_query_arg('gps_review', $token, home_url('/'));
        return $base;
    }

    /** A fresh review link for a ticket (expires after the "link expires" days). */
    public static function fresh_url($ticket_id) {
        return self::url_for_token(self::token($ticket_id, time() + DAY_IN_SECONDS * (int) self::setting('link_days')));
    }

    /** The link of a stored request (same token as when it was issued), or ''. */
    public static function request_url($request) {
        if (!$request || empty($request->expires_at)) {
            return '';
        }
        $ts = strtotime($request->expires_at . ' UTC');
        return $ts ? self::url_for_token(self::token((int) $request->ticket_id, $ts)) : '';
    }

    /* ============================================================
     * Tickets and attendees
     * ============================================================ */

    public static function ticket($ticket_id) {
        global $wpdb;
        $ticket_id = (int) $ticket_id;
        if (!$ticket_id) {
            return null;
        }
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}gps_tickets WHERE id = %d", $ticket_id)) ?: null;
    }

    /** First check-in of a ticket (mysql datetime) or ''. */
    public static function checked_in_at($ticket_id) {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare(
            "SELECT MIN(checked_in_at) FROM {$wpdb->prefix}gps_attendance WHERE ticket_id = %d",
            (int) $ticket_id
        ));
    }

    /**
     * Can this ticket be reviewed? '' when it can, else the reason:
     * missing | cancelled | not_checked_in | test
     */
    public static function ineligible_reason($ticket) {
        if (!$ticket || empty($ticket->id) || !get_post((int) $ticket->event_id)) {
            return 'missing';
        }
        if ('cancelled' === (string) $ticket->status) {
            return 'cancelled';
        }
        if ('' === self::checked_in_at((int) $ticket->id)) {
            return 'not_checked_in';
        }
        if (!empty($ticket->order_id) && class_exists(__NAMESPACE__ . '\\Test_Orders') && Test_Orders::is_test((int) $ticket->order_id)) {
            return 'test';
        }
        return '';
    }

    /** The master course of a ticket's course or edition. */
    public static function course_of($event_id) {
        $event_id = (int) $event_id;
        $master   = class_exists(__NAMESPACE__ . '\\Editions') ? Editions::of($event_id) : 0;
        return $master ?: $event_id;
    }

    /** The attendee who reviews: effective attendee (designated first, else the buyer). */
    public static function attendee($ticket) {
        return Tickets_Admin::get_effective_attendee($ticket);
    }

    /**
     * Name pieces for the review: first, last, dentist (gets "Dr."), role, place.
     */
    public static function person($ticket) {
        $att   = self::attendee($ticket);
        $uid   = (int) $att->user_id;
        $first = '';
        $last  = '';
        if ($uid) {
            $first = trim((string) get_user_meta($uid, 'first_name', true));
            $last  = trim((string) get_user_meta($uid, 'last_name', true));
        }
        if ('' === $first) {
            $name  = trim(preg_replace('/^(dr\.?|doctor)\s+/i', '', trim((string) $att->name)));
            $parts = preg_split('/\s+/', $name);
            $first = (string) array_shift($parts);
            $last  = $parts ? (string) end($parts) : $last;
        }
        $first = trim(preg_replace('/^(dr\.?|doctor)\s+/i', '', $first));

        // Role: "Dr." unless the person's role says they are not a dentist
        $role    = '';
        $dentist = true;
        if ($uid && class_exists(__NAMESPACE__ . '\\Audience_Topics')) {
            $role_id = Audience_Topics::user_role($uid);
            $roles   = Audience_Topics::roles();
            if ('' !== $role_id && isset($roles[$role_id])) {
                $dentist = (bool) $roles[$role_id]['dentist'];
            }
            $role = (string) Audience_Topics::user_role_name($uid);
        }

        // Place: account billing city/state, else the order's
        $city  = $uid ? trim((string) get_user_meta($uid, 'billing_city', true)) : '';
        $state = $uid ? trim((string) get_user_meta($uid, 'billing_state', true)) : '';
        if ('' === $city && !empty($ticket->order_id) && function_exists('wc_get_order')) {
            $order = wc_get_order((int) $ticket->order_id);
            if ($order) {
                $city  = trim((string) $order->get_billing_city());
                $state = trim((string) $order->get_billing_state());
            }
        }
        $place = implode(', ', array_filter([$city, $state], 'strlen'));

        return [
            'first'   => $first,
            'last'    => $last,
            'dentist' => $dentist,
            'role'    => $role,
            'place'   => $place,
            'user_id' => $uid,
            'email'   => (string) $att->email,
            'full'    => trim((string) $att->name),
        ];
    }

    protected static function initial($s) {
        $s = trim((string) $s);
        if ('' === $s) {
            return '';
        }
        return (function_exists('mb_substr') ? mb_strtoupper(mb_substr($s, 0, 1, 'UTF-8'), 'UTF-8') : strtoupper(substr($s, 0, 1))) . '.';
    }

    /** "Dr. Maria G." */
    public static function short_name(array $p) {
        $name = trim($p['first'] . ' ' . self::initial($p['last']));
        if ('' === $name) {
            return '';
        }
        return $p['dentist'] ? sprintf(/* translators: %s: name */ __('Dr. %s', 'gps-courses'), $name) : $name;
    }

    /** The display choices the form offers: mode => [name, meta]. */
    public static function display_options(array $p) {
        $short = self::short_name($p);
        $meta  = implode(' · ', array_filter([$p['role'], $p['place']], 'strlen'));
        $out   = [];
        if ('' !== $short && '' !== $meta) {
            $out['full'] = [$short, $meta];
        }
        if ('' !== $short) {
            $out['short'] = [$short, ''];
        }
        $out['anon'] = ['', ''];
        return $out;
    }

    /** "Dr. García" / "Maria" for the thank-you line. */
    public static function greeting_name(array $p) {
        if ($p['dentist'] && '' !== $p['last']) {
            return sprintf(/* translators: %s: last name */ __('Dr. %s', 'gps-courses'), $p['last']);
        }
        return $p['first'];
    }

    /* ============================================================
     * Reviews
     * ============================================================ */

    /** Decoded aspect ratings: [aspect_id => 1..5]. */
    public static function aspect_scores($review) {
        $raw = is_object($review) ? (string) $review->aspects : (string) $review;
        $arr = json_decode($raw, true);
        $out = [];
        foreach (is_array($arr) ? $arr : [] as $id => $n) {
            $n = (int) $n;
            if ($n >= 1 && $n <= 5) {
                $out[sanitize_key($id)] = $n;
            }
        }
        return $out;
    }

    public static function get($review_id) {
        global $wpdb;
        if (!self::ready()) {
            return null;
        }
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $review_id)) ?: null;
    }

    public static function for_ticket($ticket_id) {
        global $wpdb;
        if (!self::ready()) {
            return null;
        }
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE ticket_id = %d', (int) $ticket_id)) ?: null;
    }

    public static function request_for_ticket($ticket_id) {
        global $wpdb;
        if (!self::ready()) {
            return null;
        }
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::requests_table() . ' WHERE ticket_id = %d', (int) $ticket_id)) ?: null;
    }

    /** Name shown on the review ("A verified attendee" when anonymous). */
    public static function shown_name($review) {
        return 'anon' === $review->display_mode || '' === (string) $review->display_name
            ? __('A verified attendee', 'gps-courses')
            : (string) $review->display_name;
    }

    /**
     * Save the attendee's review (new or edited). Every save goes (back) to
     * pending: the team checks it before it shows.
     *
     * @param object $ticket
     * @param array  $data overall, aspects, title, body, recommend (null|0|1),
     *                     display_mode, display_name, display_meta
     * @return int review id (0 on failure)
     */
    public static function save_review($ticket, array $data) {
        global $wpdb;
        if (!self::ready() || !$ticket) {
            return 0;
        }
        $existing = self::for_ticket((int) $ticket->id);
        $att      = self::attendee($ticket);
        $now      = current_time('mysql');
        $ip       = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $row = [
            'user_id'      => (int) $att->user_id,
            'event_id'     => (int) $ticket->event_id,
            'course_id'    => self::course_of((int) $ticket->event_id),
            'order_id'     => (int) $ticket->order_id,
            'overall'      => max(1, min(5, (int) $data['overall'])),
            'aspects'      => wp_json_encode((object) $data['aspects']),
            'title'        => (string) $data['title'],
            'body'         => (string) $data['body'],
            'recommend'    => null === $data['recommend'] ? null : ((int) $data['recommend'] ? 1 : 0),
            'display_mode' => (string) $data['display_mode'],
            'display_name' => (string) $data['display_name'],
            'display_meta' => (string) $data['display_meta'],
            'attended_at'  => substr(self::checked_in_at((int) $ticket->id), 0, 10) ?: null,
            'consent'      => 1,
            'status'       => 'pending',
            'updated_at'   => $now,
            'notified_at'  => null,
            'ip_hash'      => '' !== $ip ? substr(hash_hmac('sha256', $ip, wp_salt('auth')), 0, 32) : '',
        ];
        $old_status = $existing ? (string) $existing->status : '';
        if ($existing) {
            $ok = false !== $wpdb->update(self::table(), $row, ['id' => (int) $existing->id]);
            $id = (int) $existing->id;
        } else {
            $row['ticket_id']    = (int) $ticket->id;
            $row['submitted_at'] = $now;
            $ok = (bool) $wpdb->insert(self::table(), $row);
            $id = $ok ? (int) $wpdb->insert_id : 0;
        }
        if (!$ok || !$id) {
            error_log('GPS Courses: could not save review for ticket ' . (int) $ticket->id . ': ' . $wpdb->last_error);
            return 0;
        }
        // The request is answered
        $wpdb->update(self::requests_table(), ['reviewed_at' => $now], ['ticket_id' => (int) $ticket->id]);

        $review = self::get($id);
        do_action('gps_review_submitted', $id, $review);
        if ($old_status && 'pending' !== $old_status) {
            do_action('gps_review_status_changed', $id, 'pending', $old_status, $review);
        }
        if ('published' === $old_status) {
            self::purge((int) $review->course_id, (bool) $review->featured);
        }
        if ('no' === self::setting('digest')) {
            self::notify($id);
        }
        return $id;
    }

    /** The attendee removes their review (it is deleted). */
    public static function remove_review($ticket_id) {
        global $wpdb;
        $review = self::for_ticket($ticket_id);
        if (!$review) {
            return false;
        }
        $wpdb->delete(self::table(), ['id' => (int) $review->id], ['%d']);
        $wpdb->update(self::requests_table(), ['reviewed_at' => null], ['ticket_id' => (int) $ticket_id]);
        do_action('gps_review_status_changed', (int) $review->id, 'removed', (string) $review->status, $review);
        if ('published' === $review->status) {
            self::purge((int) $review->course_id, (bool) $review->featured);
        }
        return true;
    }

    /** Moderation: pending | published | hidden. */
    public static function set_status($review_id, $status) {
        global $wpdb;
        $review = self::get($review_id);
        if (!$review || !in_array($status, self::STATUSES, true) || $status === $review->status) {
            return false;
        }
        $data = ['status' => $status];
        if ('published' === $status) {
            $data['published_at'] = current_time('mysql');
        }
        $wpdb->update(self::table(), $data, ['id' => (int) $review->id]);
        $fresh = self::get($review_id);
        do_action('gps_review_status_changed', (int) $review->id, $status, (string) $review->status, $fresh);
        self::purge((int) $review->course_id, (bool) $review->featured);
        return true;
    }

    /** Public reply ('' removes it). */
    public static function set_reply($review_id, $reply) {
        global $wpdb;
        $review = self::get($review_id);
        if (!$review) {
            return false;
        }
        $reply = trim(sanitize_textarea_field((string) $reply));
        $reply = function_exists('mb_substr') ? mb_substr($reply, 0, 2000, 'UTF-8') : substr($reply, 0, 2000);
        if ($reply === (string) $review->reply) {
            return true;
        }
        $wpdb->update(self::table(), ['reply' => $reply, 'reply_at' => '' !== $reply ? current_time('mysql') : null], ['id' => (int) $review->id]);
        if ('published' === $review->status) {
            self::purge((int) $review->course_id, (bool) $review->featured);
        }
        return true;
    }

    public static function set_featured($review_id, $on) {
        global $wpdb;
        $review = self::get($review_id);
        if (!$review) {
            return false;
        }
        $wpdb->update(self::table(), ['featured' => $on ? 1 : 0], ['id' => (int) $review->id]);
        if ('published' === $review->status) {
            self::purge((int) $review->course_id, true);
        }
        return true;
    }

    /** Clear the cached copies of the course page (and the home page for featured reviews). */
    public static function purge($course_id, $home = false) {
        unset(self::$summary[(int) $course_id]);
        if ($course_id && class_exists(__NAMESPACE__ . '\\Course_Stage')) {
            Course_Stage::purge_program_pages((int) $course_id);
        }
        if ($home) {
            $url = home_url('/');
            if (is_callable(['\\FlyingPress\\Purge', 'purge_url'])) {
                call_user_func(['\\FlyingPress\\Purge', 'purge_url'], $url);
            }
            do_action('gpsc_purge_course_urls', [$url], 0);
        }
    }

    /* ============================================================
     * Requests (issued when the certificate is sent)
     * ============================================================ */

    /**
     * Record the review request of a ticket and fire gps_review_requested
     * (GoHighLevel sends the email). A ticket already asked keeps its request
     * unless its link expired and it is not reviewed yet.
     *
     * @return string the review URL, or '' when the ticket cannot be reviewed
     */
    public static function issue_request($ticket_id, $force = false) {
        global $wpdb;
        if (!self::ready()) {
            return '';
        }
        $ticket = self::ticket($ticket_id);
        if (!$ticket || '' !== self::ineligible_reason($ticket)) {
            return '';
        }
        $existing = self::request_for_ticket($ticket_id);
        if ($existing && !$force) {
            $expired = strtotime($existing->expires_at . ' UTC') < time();
            if (!$expired || !empty($existing->reviewed_at)) {
                return self::request_url($existing);
            }
        }
        $expires = time() + DAY_IN_SECONDS * (int) self::setting('link_days');
        $att     = self::attendee($ticket);
        $row     = [
            'user_id'      => (int) $att->user_id,
            'event_id'     => (int) $ticket->event_id,
            'course_id'    => self::course_of((int) $ticket->event_id),
            'requested_at' => current_time('mysql'),
            'expires_at'   => gmdate('Y-m-d H:i:s', $expires),
        ];
        if ($existing) {
            $wpdb->update(self::requests_table(), $row, ['id' => (int) $existing->id]);
        } else {
            $row['ticket_id'] = (int) $ticket_id;
            if (self::for_ticket($ticket_id)) {
                $row['reviewed_at'] = current_time('mysql');
            }
            $wpdb->insert(self::requests_table(), $row);
        }
        $url = self::url_for_token(self::token((int) $ticket_id, $expires));
        do_action('gps_review_requested', (int) $ticket_id, $url);
        return $url;
    }

    public static function on_certificate_sent($ticket_id) {
        self::issue_request((int) $ticket_id);
    }

    /* ============================================================
     * Notifications (catalog keys review_submitted / review_digest)
     * ============================================================ */

    protected static function stars_text($n) {
        $n = max(0, min(5, (int) $n));
        return str_repeat('★', $n) . str_repeat('☆', 5 - $n);
    }

    /** Admin screen URL. */
    public static function admin_url(array $args = []) {
        return add_query_arg($args, admin_url('admin.php?page=' . Reviews_Admin::PAGE));
    }

    /** One review as an email panel (escaped). */
    protected static function email_review_block($review) {
        $ticket = self::ticket((int) $review->ticket_id);
        $person = $ticket ? self::person($ticket) : null;
        $rows   = [];
        $rows[__('Course', 'gps-courses')] = esc_html(html_entity_decode(get_the_title((int) $review->event_id), ENT_QUOTES, 'UTF-8'));
        $rows[__('Rating', 'gps-courses')] = '<span style="color:#8a6d38;letter-spacing:2px;">' . esc_html(self::stars_text($review->overall)) . '</span> ' . esc_html((int) $review->overall . '/5');
        $scores = self::aspect_scores($review);
        if ($scores) {
            $bits = [];
            foreach ($scores as $id => $n) {
                $bits[] = esc_html(self::aspect_name($id) . ' ' . $n);
            }
            $rows[__('Aspects', 'gps-courses')] = implode(' &middot; ', $bits);
        }
        if (null !== $review->recommend) {
            $rows[__('Recommends', 'gps-courses')] = (int) $review->recommend ? esc_html__('Yes', 'gps-courses') : esc_html__('No', 'gps-courses');
        }
        if ($person) {
            $rows[__('Attendee', 'gps-courses')] = esc_html($person['full'])
                . ('' !== $person['email'] ? ' &middot; <a href="mailto:' . esc_attr($person['email']) . '" style="color:#0B52AC;">' . esc_html($person['email']) . '</a>' : '');
        }
        $rows[__('Shown as', 'gps-courses')] = esc_html(self::shown_name($review) . ('' !== (string) $review->display_meta ? ' · ' . $review->display_meta : ''));

        $html = Emails::panel('' !== (string) $review->title ? (string) $review->title : __('(no title)', 'gps-courses'), $rows);
        $html .= Emails::paragraph(nl2br(esc_html((string) $review->body)));
        return $html;
    }

    /**
     * review_submitted parts for a review.
     *
     * @return array|null ['to','vars','blocks','opts']
     */
    public static function email_parts($review_id) {
        $review = is_object($review_id) ? $review_id : self::get((int) $review_id);
        if (!$review) {
            return null;
        }
        $blocks = '';
        if ((int) $review->overall <= 3 && 'no' !== self::setting('highlight_low')) {
            $blocks .= Emails::notice(esc_html__('Low rating: consider a public reply, or contacting the attendee privately before you publish it. A low rating alone is not a reason to hide a review.', 'gps-courses'), 'warn');
        }
        if ((string) $review->updated_at !== (string) $review->submitted_at && '' !== (string) $review->submitted_at) {
            $blocks .= Emails::paragraph(esc_html__('The attendee edited a review they had already sent; it is waiting for approval again.', 'gps-courses'), true);
        }
        $blocks .= self::email_review_block($review);
        return [
            'to'     => self::recipients(),
            'vars'   => [
                'course' => html_entity_decode(get_the_title((int) $review->course_id), ENT_QUOTES, 'UTF-8'),
                'rating' => (string) (int) $review->overall,
                'name'   => self::shown_name($review),
            ],
            'blocks' => $blocks,
            'opts'   => [
                'button_url' => self::admin_url(['status' => 'pending']),
                'after'      => Emails::paragraph(esc_html__('Sent to the review notification recipients set in GPS Courses › Settings › Course reviews.', 'gps-courses'), true),
            ],
        ];
    }

    public static function email_sample() {
        global $wpdb;
        if (!self::ready()) {
            return null;
        }
        $id = (int) $wpdb->get_var('SELECT id FROM ' . self::table() . ' ORDER BY id DESC LIMIT 1');
        return $id ? self::email_parts($id) : null;
    }

    /** Email the recipients about one review (one email per review mode). */
    public static function notify($review_id) {
        global $wpdb;
        $parts = self::email_parts($review_id);
        if ($parts && Emails::send_parts('review_submitted', $parts)) {
            $wpdb->update(self::table(), ['notified_at' => current_time('mysql')], ['id' => (int) $review_id]);
        }
    }

    /**
     * review_digest parts: every pending review not emailed yet.
     *
     * @param int[]|null $ids reviews to include (null: those not emailed yet)
     */
    public static function digest_parts($ids = null) {
        global $wpdb;
        if (!self::ready()) {
            return null;
        }
        if (null === $ids) {
            $ids = array_map('intval', (array) $wpdb->get_col("SELECT id FROM " . self::table() . " WHERE status = 'pending' AND notified_at IS NULL ORDER BY id ASC LIMIT 50"));
        }
        if (!$ids) {
            return null;
        }
        $blocks = '';
        $low    = 0;
        foreach ($ids as $id) {
            $review = self::get($id);
            if (!$review) {
                continue;
            }
            if ((int) $review->overall <= 3) {
                $low++;
            }
            $blocks .= self::email_review_block($review);
        }
        if ('' === $blocks) {
            return null;
        }
        if ($low && 'no' !== self::setting('highlight_low')) {
            $blocks = Emails::notice(esc_html(sprintf(
                /* translators: %d: number of reviews */
                _n('%d review has a rating of 3 stars or less: consider a public reply.', '%d reviews have a rating of 3 stars or less: consider a public reply.', $low, 'gps-courses'),
                $low
            )), 'warn') . $blocks;
        }
        return [
            'to'     => self::recipients(),
            'vars'   => ['count' => (string) count($ids)],
            'blocks' => $blocks,
            'opts'   => [
                'button_url' => self::admin_url(['status' => 'pending']),
                'after'      => Emails::paragraph(esc_html__('Daily digest of the reviews waiting for approval. Change it in GPS Courses › Settings › Course reviews.', 'gps-courses'), true),
            ],
            'ids'    => $ids,
        ];
    }

    public static function digest_sample() {
        global $wpdb;
        if (!self::ready()) {
            return null;
        }
        $ids = array_map('intval', (array) $wpdb->get_col('SELECT id FROM ' . self::table() . ' ORDER BY id DESC LIMIT 3'));
        return $ids ? self::digest_parts($ids) : null;
    }

    public static function schedule_digest() {
        if (!wp_next_scheduled(self::CRON_DIGEST)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_DIGEST);
        }
    }

    public static function run_digest() {
        global $wpdb;
        if ('yes' !== self::setting('digest')) {
            return;
        }
        $parts = self::digest_parts();
        if (!$parts) {
            return;
        }
        if (Emails::send_parts('review_digest', $parts)) {
            $ids = array_map('intval', $parts['ids']);
            $wpdb->query("UPDATE " . self::table() . " SET notified_at = '" . esc_sql(current_time('mysql')) . "' WHERE id IN (" . implode(',', $ids) . ")");
        }
    }

    /* ============================================================
     * Aggregation (course page, schema, admin)
     * ============================================================ */

    /**
     * Summary of rows (objects with overall, aspects, recommend):
     * count, avg (1 decimal), dist [5..1], recommend yes / answered, aspects [id => [avg, n]].
     */
    public static function aggregate(array $rows) {
        $dist  = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        $sum   = 0;
        $count = 0;
        $yes   = 0;
        $ans   = 0;
        $asp   = [];
        foreach ($rows as $r) {
            $n = (int) $r->overall;
            if ($n < 1 || $n > 5) {
                continue;
            }
            $dist[$n]++;
            $sum += $n;
            $count++;
            if (null !== $r->recommend && '' !== (string) $r->recommend) {
                $ans++;
                $yes += (int) $r->recommend ? 1 : 0;
            }
            foreach (self::aspect_scores($r) as $id => $v) {
                if (!isset($asp[$id])) {
                    $asp[$id] = [0, 0];
                }
                $asp[$id][0] += $v;
                $asp[$id][1]++;
            }
        }
        $aspects = [];
        foreach ($asp as $id => $a) {
            $aspects[$id] = ['avg' => round($a[0] / $a[1], 1), 'n' => $a[1]];
        }
        return [
            'count'   => $count,
            'avg'     => $count ? round($sum / $count, 1) : 0.0,
            'dist'    => $dist,
            'rec_yes' => $yes,
            'rec_n'   => $ans,
            'aspects' => $aspects,
        ];
    }

    /** "Attended March 2026" key and label of a review: the edition, else the month attended. */
    protected static function edition_of($review) {
        $event  = (int) $review->event_id;
        $course = (int) $review->course_id;
        if ($event !== $course && class_exists(__NAMESPACE__ . '\\Editions')) {
            $label = (string) Editions::edition_label($event);
            // Keyed by label so an edition labelled "2026" and a 2026 ticket on the master share one chip.
            return ['' !== $label ? 'l' . sanitize_title($label) : 'e' . $event, $label];
        }
        $day = (string) $review->attended_at;
        if ('' !== $day && '0000-00-00' !== $day) {
            $year = substr($day, 0, 4);
            return ['l' . sanitize_title($year), $year];
        }
        return ['', ''];
    }

    /**
     * Published reviews of a course (the master: editions aggregate there).
     * 'show' is true once there are at least "min_show" of them.
     */
    public static function summary($course_id) {
        global $wpdb;
        $course_id = self::course_of((int) $course_id);
        if (isset(self::$summary[$course_id])) {
            return self::$summary[$course_id];
        }
        $empty = ['show' => false, 'count' => 0, 'avg' => 0.0, 'dist' => [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0], 'rec_yes' => 0, 'rec_n' => 0, 'aspects' => [], 'items' => [], 'editions' => [], 'course_id' => $course_id];
        if (!$course_id || !self::ready()) {
            return self::$summary[$course_id] = $empty;
        }
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::table() . " WHERE course_id = %d AND status = 'published' ORDER BY COALESCE(published_at, submitted_at) DESC, id DESC LIMIT 500",
            $course_id
        ));
        $agg = self::aggregate($rows);
        $min = (int) self::setting('min_show');

        $items    = [];
        $editions = [];
        $company  = (string) get_option('gps_company_name', 'GPS Dental Training');
        foreach ($rows as $r) {
            list($ekey, $elabel) = self::edition_of($r);
            if ('' !== $ekey) {
                $editions[$ekey] = $elabel;
            }
            $date = (string) ($r->published_at ?: $r->submitted_at);
            $att  = (string) $r->attended_at;
            $items[] = [
                'id'       => (int) $r->id,
                'overall'  => (int) $r->overall,
                'title'    => (string) $r->title,
                'body'     => (string) $r->body,
                'reply'    => (string) $r->reply,
                'reply_by' => $company,
                'name'     => self::shown_name($r),
                'meta'     => 'anon' === $r->display_mode ? '' : (string) $r->display_meta,
                'anon'     => 'anon' === $r->display_mode || '' === (string) $r->display_name,
                'date'     => $date,
                'time'     => $date ? (int) strtotime($date) : 0,
                'attended' => '' !== $att && '0000-00-00' !== $att ? date_i18n('F Y', strtotime($att)) : '',
                'edition'  => $ekey,
            ];
        }
        // Newest edition first
        uksort($editions, function ($a, $b) use ($editions) {
            return strcmp($editions[$b], $editions[$a]);
        });

        return self::$summary[$course_id] = array_merge($agg, [
            'show'      => $agg['count'] >= $min,
            'items'     => $items,
            'editions'  => count($editions) > 1 ? $editions : [],
            'course_id' => $course_id,
        ]);
    }

    /** Course_Page::data() → $d['reviews']. */
    public static function course_page_data($d, $event_id) {
        $d['reviews'] = self::summary((int) $event_id);
        $d['reviews']['google'] = self::google_url();
        $d['reviews']['account'] = function_exists('wc_get_account_endpoint_url') ? wc_get_account_endpoint_url('gps-courses') : '';
        return $d;
    }

    /** Course schema: aggregateRating + up to 10 Review nodes (only when the section shows). */
    public static function course_json_ld($course, $d) {
        if (empty($d['reviews']['show']) || !is_array($course)) {
            return $course;
        }
        $r = $d['reviews'];
        $course['aggregateRating'] = [
            '@type'       => 'AggregateRating',
            'ratingValue' => round((float) $r['avg'], 1),
            'reviewCount' => (int) $r['count'],
            'bestRating'  => 5,
            'worstRating' => 1,
        ];
        $nodes = [];
        foreach (array_slice($r['items'], 0, self::SCHEMA_REVIEWS) as $item) {
            $node = [
                '@type'        => 'Review',
                'author'       => ['@type' => 'Person', 'name' => $item['anon'] ? 'Verified attendee' : $item['name']],
                'reviewRating' => ['@type' => 'Rating', 'ratingValue' => (int) $item['overall'], 'bestRating' => 5, 'worstRating' => 1],
                'reviewBody'   => $item['body'],
            ];
            if ($item['date']) {
                $node['datePublished'] = substr($item['date'], 0, 10);
            }
            if ('' !== $item['title']) {
                $node['name'] = $item['title'];
            }
            $nodes[] = $node;
        }
        if ($nodes) {
            $course['review'] = $nodes;
        }
        return $course;
    }

    /* ============================================================
     * Front end
     * ============================================================ */

    public static function asset_ver($rel) {
        $file = GPSC_PATH . $rel;
        return file_exists($file) ? (string) filemtime($file) : GPSC_VERSION;
    }

    public static function register_assets() {
        if (!wp_style_is('gps-reviews', 'registered')) {
            wp_register_style('gps-reviews', GPSC_URL . 'assets/css/gps-reviews.css', [], self::asset_ver('assets/css/gps-reviews.css'));
        }
        if (!wp_script_is('gps-reviews', 'registered')) {
            wp_register_script('gps-reviews', GPSC_URL . 'assets/js/gps-reviews.js', [], self::asset_ver('assets/js/gps-reviews.js'), ['in_footer' => true, 'strategy' => 'defer']);
            wp_localize_script('gps-reviews', 'gpsReviews', [
                'i18n' => [
                    'copied'   => __('Copied. Paste it in your Google review.', 'gps-courses'),
                    'copyFail' => __('Select the text and copy it.', 'gps-courses'),
                    /* translators: %d: number of reviews */
                    'showAll'  => __('Show all %d reviews', 'gps-courses'),
                    /* translators: 1: characters typed, 2: maximum */
                    'chars'    => __('%1$d / %2$d characters', 'gps-courses'),
                    /* translators: %d: characters still needed */
                    'needMore' => __('%d more characters needed', 'gps-courses'),
                    'confirmRemove' => __('Remove your review? This cannot be undone.', 'gps-courses'),
                    /* translators: %d: number of reviews */
                    'shown'    => __('%d reviews shown', 'gps-courses'),
                ],
            ]);
        }
    }

    public static function enqueue_course_assets() {
        if (!class_exists(__NAMESPACE__ . '\\Course_Page') || !Course_Page::is_active()) {
            return;
        }
        $s = self::summary((int) get_queried_object_id());
        if (!$s['show']) {
            return;
        }
        self::register_assets();
        wp_enqueue_style('gps-reviews');
        wp_enqueue_script('gps-reviews');
    }

    /** Inline stars "★★★★☆" with an accessible label (fixed markup). */
    public static function stars_html($value, $class = 'gps-rv-stars') {
        $value = (float) $value;
        $full  = (int) round($value);
        /* translators: %s: rating */
        $label = sprintf(__('%s out of 5 stars', 'gps-courses'), number_format_i18n($value, floor($value) == $value ? 0 : 1));
        $html  = '<span class="' . esc_attr($class) . '" role="img" aria-label="' . esc_attr($label) . '">';
        $html .= '<span aria-hidden="true">' . str_repeat('★', max(0, min(5, $full))) . '</span>';
        if ($full < 5) {
            $html .= '<span class="' . esc_attr($class) . '__off" aria-hidden="true">' . str_repeat('★', 5 - max(0, $full)) . '</span>';
        }
        return $html . '</span>';
    }

    /** [gps_featured_reviews limit="3"] */
    public static function shortcode_featured($atts) {
        $atts = shortcode_atts(['limit' => 3, 'course' => 0], (array) $atts, 'gps_featured_reviews');
        return self::render_featured((int) $atts['limit'], (int) $atts['course']);
    }

    /** Featured published reviews as cards (home, topic pages). '' when there are none. */
    public static function render_featured($limit = 3, $course_id = 0) {
        global $wpdb;
        if (!self::ready()) {
            return '';
        }
        $limit = max(1, min(12, (int) $limit));
        $where = "status = 'published' AND featured = 1";
        $args  = [];
        if ($course_id) {
            $where .= ' AND course_id = %d';
            $args[] = self::course_of($course_id);
        }
        $args[] = $limit;
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::table() . " WHERE $where ORDER BY COALESCE(published_at, submitted_at) DESC LIMIT %d",
            $args
        ));
        if (!$rows) {
            return '';
        }
        self::register_assets();
        wp_enqueue_style('gps-reviews');
        ob_start();
        ?>
        <div class="gps-rv-featured">
            <?php foreach ($rows as $r) :
                $course = (int) $r->course_id;
                $url    = 'publish' === get_post_status($course) ? get_permalink($course) : '';
                $title  = html_entity_decode(get_the_title($course), ENT_QUOTES, 'UTF-8');
                ?>
                <article class="gps-rv-card gps-rv-card--featured">
                    <div class="gps-rv-card__top"><?php echo self::stars_html((int) $r->overall); // fixed markup ?></div>
                    <?php if ('' !== (string) $r->title) : ?><h3 class="gps-rv-card__title"><?php echo esc_html($r->title); ?></h3><?php endif; ?>
                    <p class="gps-rv-card__body"><?php echo esc_html(wp_trim_words((string) $r->body, 60, '…')); ?></p>
                    <div class="gps-rv-card__who">
                        <strong><?php echo esc_html(self::shown_name($r)); ?></strong>
                        <?php if ('anon' !== $r->display_mode && '' !== (string) $r->display_meta) : ?><span><?php echo esc_html($r->display_meta); ?></span><?php endif; ?>
                    </div>
                    <div class="gps-rv-card__pills">
                        <span class="gps-rv-pill gps-rv-pill--ok"><?php esc_html_e('✓ Verified attendee', 'gps-courses'); ?></span>
                        <?php if ($url) : ?>
                            <a class="gps-rv-pill gps-rv-pill--link" href="<?php echo esc_url($url . '#reviews'); ?>"><?php echo esc_html($title); ?></a>
                        <?php else : ?>
                            <span class="gps-rv-pill"><?php echo esc_html($title); ?></span>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /* ============================================================
     * My Account › My Courses
     * ============================================================ */

    /**
     * Review state of a past ticket for the account owner $uid, or null when
     * the "Rate this course" row does not apply (not the attendee, not checked
     * in, cancelled, test order).
     *
     * @return array|null ['state' => rate|reviewed, 'url', 'overall', 'status']
     */
    public static function account_item($ticket_id, $uid) {
        if (!self::ready()) {
            return null;
        }
        $ticket = self::ticket($ticket_id);
        if (!$ticket || '' !== self::ineligible_reason($ticket)) {
            return null;
        }
        if ((int) self::attendee($ticket)->user_id !== (int) $uid) {
            return null;
        }
        $review = self::for_ticket($ticket_id);
        $url    = self::fresh_url($ticket_id);
        if (!$review) {
            return ['state' => 'rate', 'url' => $url, 'overall' => 0, 'status' => ''];
        }
        return ['state' => 'reviewed', 'url' => $url, 'overall' => (int) $review->overall, 'status' => (string) $review->status];
    }

    /** Label of a status for the attendee. */
    public static function status_label($status) {
        $map = [
            'pending'   => __('Waiting for approval', 'gps-courses'),
            'published' => __('Published', 'gps-courses'),
            'hidden'    => __('Not published', 'gps-courses'),
        ];
        return isset($map[$status]) ? $map[$status] : $status;
    }
}
