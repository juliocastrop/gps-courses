<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * GoHighLevel direct sync.
 *
 * Site events become jobs (one row of {prefix}gps_ghl_log, run by Action
 * Scheduler in the group 'gps-ghl'): nothing is sent during checkout,
 * check-in or registration. A job only stores IDs; the contact data, tags,
 * fields and pipeline stage are built from WordPress when it runs, so a
 * retry always sends fresh data. Each job: upsert the contact by email
 * (no tags in the upsert), remove tags, add tags, Email DND, pipeline.
 *
 *   event               from                               category     sends
 *   account             gps_account_registered             profile      source:website lifecycle:registered role: topic: · profile fields · stage "registered" (only if the contact has no opportunity yet)
 *   profile             gps_audience_contact_changed       profile      +/- topic: role: (the payload's GHL tags) · profile fields
 *   interest            gps_interest_list_joined           profile      interest:<course>
 *   waitlist            gps_waitlist_joined                profile      waitlist:<course>
 *   purchase            gps_ticket_created (attendee)      purchases    lifecycle:customer course: edition:<course>-<yyyy-mm> (comp:seat) −cart:abandoned · last course, date, courses bought, customer since · stage "purchased" (value = the seat's share of the line total)
 *   purchase_buyer      gps_ticket_created (buyer ≠ attendee) purchases  lifecycle:customer course: −cart:abandoned · courses bought, customer since (no opportunity: it is the student's)
 *   refund              gps_ticket_cancelled               purchases    refunded:<course> −course:<course> (kept while another valid ticket of the course exists) · opportunity lost (unless another seat of the edition stays)
 *   checkin             gps_ticket_checked_in              attendance   lifecycle:attendee attended:<course> · courses attended · stage "attended"
 *   certificate         gps_certificate_sent               attendance   certified:<course> · CE credits total
 *   review_request      gps_review_requested               reviews      review:requested · review link · stage "review"
 *   review              gps_review_submitted               reviews      review:submitted −review:requested · last review rating
 *   cart_abandoned      wcrp_cart_abandoned (consent only) carts        cart:abandoned interest:<course> · stage "abandoned" (general opportunity)
 *   cart_closed         wcrp_cart_converted / _recovered   carts        −cart:abandoned (only for emails sent as abandoned before)
 *   seminar_registered  gps_seminar_registered             seminars     seminar:registered seminar:<program>-<year> −seminar:waitlist −cart:abandoned
 *   seminar_session     gps_seminar_session_attended       seminars     lifecycle:attendee attended:monthly-seminars
 *   seminar_waitlist    gps_seminar_waitlisted             seminars     seminar:waitlist
 *   consent             contact_changed / unsubscribed     consent      out: consent:opted-out, Email DND on, marketing consent "opted-out"
 *                                                                       in (fresh explicit consent on the site): −consent:opted-out, "yes", Email DND off
 *   full                enqueue_full_sync() (backfill)     profile      profile + course / attendance tags and fields, no pipeline
 *
 * Pipeline (one pipeline, a stage per step, Settings › GoHighLevel): one
 * opportunity per contact and course edition, kept in {prefix}gps_ghl_opportunities
 * with its stage rank; it only moves forward and a refund marks it lost.
 * Account-created and abandoned-cart opportunities have no edition: they
 * are the contact's "general" opportunity (scope 0), which the first
 * purchase takes over (moved to Purchases and renamed) instead of opening
 * a second one. Opportunities already in GoHighLevel are adopted (by name
 * for an edition, any untracked open one for the general) before one is created.
 *
 * Guard: nothing is queued while "Send to GoHighLevel" is off. Test contacts
 * (GHL_Guard test emails, test orders) are held back (logged as skipped);
 * in Test mode ONLY test contacts are sent.
 *
 * Retries: 429 / 5xx / no answer → again after 1, 5, 30, 120 min (or the
 * Retry-After), failed after 5 attempts; any other 4xx fails at once.
 * Hourly maintenance (gpsc_ghl_prune) prunes 60-day-old activity and
 * schedules again waiting jobs whose run was lost.
 *
 * Inbound: POST /wp-json/gps-courses/v1/ghl/webhook?key=<secret> with
 * {email, dnd} records an opt-out on the site (Audience_Signup::unsubscribe)
 * without echoing it back to GoHighLevel (record_inbound_optout(), shared
 * with the nightly DND check of GHL_Nightly).
 *
 * Nightly (GHL_Nightly, cron gpsc_ghl_nightly): legacy tag cleanup and the
 * Email DND → site opt-out check; report rows 'normalize' / 'inbound_optout'
 * in the same log, never retried as jobs (is_job_event()).
 */
class GHL_Sync {

    const OPT          = 'gps_ghl_settings';
    const HOOK         = 'gpsc_ghl_job';
    const GROUP        = 'gps-ghl';
    const CRON_PRUNE   = 'gpsc_ghl_prune';
    const KEEP_DAYS    = 60;
    const MAX_ATTEMPTS = 5;
    const RATE_KEY     = 'gpsc_ghl_rate';
    const RATE_MAX     = 80;  // requests per 10 s window (GHL allows ~100)
    const JOB_COST     = 8;   // requests a job may make
    const META_SLUG    = '_gps_ghl_slug';
    const OPT_SLUGS    = 'gps_ghl_slugs_v1';
    const REST_NS      = 'gps-courses/v1';
    const REST_ROUTE   = '/ghl/webhook';
    const SEMINAR_SLUG = 'monthly-seminars';
    const STALE_MINUTES = 15;  // a waiting job this late lost its run: scheduled again

    /** Seconds before attempt 2, 3, 4, 5. */
    const BACKOFF = [60, 300, 1800, 7200];

    /** Pipeline steps in order (rank = position). */
    const STAGES = ['registered' => 1, 'abandoned' => 2, 'purchased' => 3, 'attended' => 4, 'review' => 5];

    /** "Qualified Leads" pipeline of the GPS Dental Training location. */
    const DEFAULT_PIPELINE = 'sdpllCF3HXpNEJ19i0jF';
    const DEFAULT_STAGES   = [
        'registered' => '634d5a22-0b07-46ed-aa7a-bdfec83a452f', // Registered without course yet
        'abandoned'  => '22bdd8da-ce03-4584-afe5-c15986f8c431', // Abandoned cart
        'purchased'  => 'a04bdd64-ceaa-4917-87f3-5aa1d27ac366', // Purchases
        'attended'   => 'c6e88f7d-9f1c-43d4-b2a8-f3485a4e252f', // Attendees
        'review'     => '5d2380c6-acc2-40cc-80cd-8893e3052219', // Review after course
    ];

    const CATEGORIES = ['profile', 'purchases', 'attendance', 'reviews', 'carts', 'seminars', 'consent'];

    /** event => category */
    const EVENTS = [
        'account'            => 'profile',
        'profile'            => 'profile',
        'interest'           => 'profile',
        'waitlist'           => 'profile',
        'full'               => 'profile',
        'purchase'           => 'purchases',
        'purchase_buyer'     => 'purchases',
        'refund'             => 'purchases',
        'checkin'            => 'attendance',
        'certificate'        => 'attendance',
        'review_request'     => 'reviews',
        'review'             => 'reviews',
        'cart_abandoned'     => 'carts',
        'cart_closed'        => 'carts',
        'seminar_registered' => 'seminars',
        'seminar_session'    => 'seminars',
        'seminar_waitlist'   => 'seminars',
        'consent'            => 'consent',
    ];

    /** True while an opt-out that came from GoHighLevel is recorded: nothing is sent back. */
    public static $inbound = false;

    public static function init() {
        add_action(self::HOOK, [__CLASS__, 'run_job'], 10, 1);
        add_action(self::CRON_PRUNE, [__CLASS__, 'prune']);
        add_action('init', [__CLASS__, 'schedule_prune']);
        add_action('admin_init', [__CLASS__, 'maybe_prefill_slugs']);
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
        add_filter('gpsc_integrations_health_checks', [__CLASS__, 'health_check']);

        // Site events: each listener only queues a job, and runs through safe() so it never throws
        foreach (self::listeners() as $hook => $l) {
            add_action($hook, function (...$args) use ($l) {
                self::safe($l[0], $args);
            }, 20, $l[1]);
        }
    }

    /** hook => [listener method, accepted args]. */
    public static function listeners() {
        return [
            'gps_account_registered'       => ['on_account_registered', 2],
            'gps_audience_contact_changed' => ['on_contact_changed', 2],
            'gps_audience_unsubscribed'    => ['on_unsubscribed', 1],
            'gps_interest_list_joined'     => ['on_interest_joined', 4],
            'gps_waitlist_joined'          => ['on_waitlist_joined', 5],
            'gps_ticket_created'           => ['on_ticket_created', 2],
            'gps_ticket_cancelled'         => ['on_ticket_cancelled', 2],
            'gps_ticket_checked_in'        => ['on_checked_in', 3],
            'gps_certificate_sent'         => ['on_certificate_sent', 1],
            'gps_review_requested'         => ['on_review_requested', 2],
            'gps_review_submitted'         => ['on_review_submitted', 2],
            'gps_seminar_registered'       => ['on_seminar_registered', 4],
            'gps_seminar_session_attended' => ['on_seminar_session', 5],
            'gps_seminar_waitlisted'       => ['on_seminar_waitlisted', 4],
            'wcrp_cart_abandoned'          => ['on_cart_abandoned', 1],
            'wcrp_cart_converted'          => ['on_cart_closed', 2],
            'wcrp_cart_recovered'          => ['on_cart_closed', 2],
        ];
    }

    /** Run a listener; an error is logged, never thrown into the flow that fired the hook. */
    public static function safe($method, array $args) {
        try {
            if (self::$inbound || !self::enabled()) {
                return; // cheap exit: nothing is queued while sending is off
            }
            call_user_func_array([__CLASS__, $method], $args);
        } catch (\Throwable $e) {
            error_log('GPS Courses: GoHighLevel listener ' . $method . ' failed: ' . $e->getMessage());
        }
    }

    /* ============================================================
     * Settings
     * ============================================================ */

    public static function defaults() {
        return [
            'enabled'     => 'no', // nothing is sent until an admin turns it on
            'test_mode'   => 'no',
            'cats'        => array_fill_keys(self::CATEGORIES, 'yes'),
            'pipeline_id' => self::DEFAULT_PIPELINE,
            'stages'      => self::DEFAULT_STAGES,
            'secret'      => '',
            // Nightly maintenance (GHL_Nightly)
            'nightly_normalize' => 'yes',
            'nightly_dnd'       => 'yes',
        ];
    }

    public static function settings() {
        $saved = get_option(self::OPT, []);
        $saved = is_array($saved) ? $saved : [];
        $s     = array_merge(self::defaults(), $saved);
        $s['cats']   = array_merge(self::defaults()['cats'], isset($saved['cats']) && is_array($saved['cats']) ? $saved['cats'] : []);
        $s['stages'] = array_merge(self::DEFAULT_STAGES, isset($saved['stages']) && is_array($saved['stages']) ? $saved['stages'] : []);
        return $s;
    }

    public static function enabled() {
        return 'yes' === self::settings()['enabled'];
    }

    public static function test_mode() {
        return 'yes' === self::settings()['test_mode'];
    }

    public static function category_on($cat) {
        $cats = self::settings()['cats'];
        return isset($cats[$cat]) && 'yes' === $cats[$cat];
    }

    /* ============================================================
     * Queue
     * ============================================================ */

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'gps_ghl_log';
    }

    public static function opp_table() {
        global $wpdb;
        return $wpdb->prefix . 'gps_ghl_opportunities';
    }

    /**
     * Queue a job.
     *
     * @param string $event   key of EVENTS
     * @param string $email   the contact
     * @param array  $args    IDs the runner reads (never the data itself)
     * @param string $subject short label for the Activity list (course title…)
     * @param int    $order_id order to check against the test orders (0: none)
     * @return int log row ID (0: not queued)
     */
    public static function enqueue($event, $email, array $args = [], $subject = '', $order_id = 0) {
        try {
            if (self::$inbound || !isset(self::EVENTS[$event]) || !self::enabled() || !self::category_on(self::EVENTS[$event])) {
                return 0;
            }
            $email = strtolower(trim((string) $email));
            if (!is_email($email)) {
                return 0;
            }
            $test = self::is_test_contact($email, $order_id);
            if (self::test_mode() && !$test) {
                return 0; // Test mode: only test contacts go out
            }
            ksort($args);
            $args   = array_merge($args, $order_id ? ['order_id' => (int) $order_id] : []);
            $json   = wp_json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $dedupe = md5($event . '|' . $email . '|' . $json);

            global $wpdb;
            $table = self::table();
            $now   = current_time('mysql');
            if (!self::test_mode() && $test) {
                $wpdb->insert($table, [
                    'created_at' => $now, 'updated_at' => $now, 'email' => $email, 'event' => $event,
                    'subject' => self::clip($subject, 191), 'args' => $json, 'dedupe' => $dedupe,
                    'summary' => __('Test contact: held back', 'gps-courses'), 'status' => 'skipped',
                ]);
                return 0;
            }
            // The same update already waiting: one job is enough
            $existing = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $table WHERE dedupe = %s AND status = 'queued' AND next_at >= %s LIMIT 1",
                $dedupe,
                self::stale_before()
            ));
            if ($existing) {
                return $existing;
            }
            $ok = $wpdb->insert($table, [
                'created_at' => $now, 'updated_at' => $now, 'email' => $email, 'event' => $event,
                'subject' => self::clip($subject, 191), 'args' => $json, 'dedupe' => $dedupe,
                'status' => 'queued', 'attempts' => 0, 'next_at' => $now,
            ]);
            if (!$ok) {
                return 0;
            }
            $id = (int) $wpdb->insert_id;
            self::schedule($id, 0);
            return $id;
        } catch (\Throwable $e) {
            error_log('GPS Courses: GoHighLevel job not queued (' . $event . '): ' . $e->getMessage());
            return 0;
        }
    }

    /** Test email, or the job's order is a test order. */
    public static function is_test_contact($email, $order_id = 0) {
        if (GHL_Guard::is_test_email($email)) {
            return true;
        }
        return $order_id > 0 && GHL_Guard::should_skip('order', (int) $order_id);
    }

    /** Run a job in $delay seconds (Action Scheduler, else WP-Cron). */
    public static function schedule($id, $delay = 0) {
        $args = [(int) $id];
        if (function_exists('as_schedule_single_action')) {
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions(self::HOOK, $args, self::GROUP); // "Retry now" replaces a later run
            }
            if (0 === (int) $delay && function_exists('as_enqueue_async_action')) {
                as_enqueue_async_action(self::HOOK, $args, self::GROUP);
            } else {
                as_schedule_single_action(time() + (int) $delay, self::HOOK, $args, self::GROUP);
            }
            return;
        }
        wp_clear_scheduled_hook(self::HOOK, $args);
        wp_schedule_single_event(time() + (int) $delay, self::HOOK, $args);
    }

    /** Backfill entry (h-09): queue a full sync of one account. */
    public static function enqueue_full_sync($user_id) {
        $user = get_userdata((int) $user_id);
        return $user ? self::enqueue('full', $user->user_email, ['user_id' => (int) $user_id], __('Full sync', 'gps-courses')) : 0;
    }

    /** Admin: run a waiting or failed job again now. */
    public static function retry($id) {
        global $wpdb;
        $table = self::table();
        $row   = $wpdb->get_row($wpdb->prepare("SELECT id, status, event FROM $table WHERE id = %d", (int) $id));
        if (!$row || !in_array($row->status, ['queued', 'failed'], true) || !self::is_job_event((string) $row->event)) {
            return false; // nightly maintenance rows are a report, not a job: the next run does it again
        }
        $data = ['status' => 'queued', 'next_at' => current_time('mysql'), 'updated_at' => current_time('mysql')];
        if ('failed' === $row->status) {
            $data['attempts'] = 0; // a failed job gets its 5 attempts again; a waiting one keeps its count
            $data['error']    = '';
        }
        $wpdb->update($table, $data, ['id' => (int) $id]);
        self::schedule((int) $id, 0);
        return true;
    }

    /** Admin: every failed job again. @return int jobs queued */
    public static function retry_failed() {
        global $wpdb;
        $table = self::table();
        $ids   = array_map('intval', (array) $wpdb->get_col("SELECT id FROM $table WHERE status = 'failed' ORDER BY id ASC LIMIT 500"));
        $n     = 0;
        foreach ($ids as $id) {
            $n += self::retry($id) ? 1 : 0;
        }
        return $n;
    }

    /** A queued update (EVENTS) rather than a report row (inbound_optout, normalize). */
    public static function is_job_event($event) {
        return isset(self::EVENTS[(string) $event]);
    }

    /** [queued, sent today, failed] for the Activity header. */
    public static function counts() {
        global $wpdb;
        $table = self::table();
        $today = current_time('Y-m-d') . ' 00:00:00';
        return [
            'queued' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE status = 'queued'"),
            'sent'   => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE status = 'sent' AND updated_at >= %s", $today)),
            'failed' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE status = 'failed'"),
        ];
    }

    public static function schedule_prune() {
        if (!wp_next_scheduled(self::CRON_PRUNE)) {
            wp_schedule_event(time() + 10 * MINUTE_IN_SECONDS, 'hourly', self::CRON_PRUNE);
        }
    }

    /** next_at older than this: the job's run was lost (PHP timeout, cleared scheduler). */
    public static function stale_before() {
        return gmdate('Y-m-d H:i:s', (int) current_time('timestamp') - self::STALE_MINUTES * MINUTE_IN_SECONDS);
    }

    /**
     * Hourly: activity older than 60 days goes (waiting jobs stay), and waiting
     * jobs whose run was lost are scheduled again.
     */
    public static function prune() {
        global $wpdb;
        $table  = self::table();
        $cutoff = gmdate('Y-m-d H:i:s', (int) current_time('timestamp') - self::KEEP_DAYS * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE created_at < %s AND status <> 'queued'", $cutoff));
        if (!self::enabled()) {
            return;
        }
        $stale = (array) $wpdb->get_col($wpdb->prepare("SELECT id FROM $table WHERE status = 'queued' AND next_at < %s ORDER BY id ASC LIMIT 200", self::stale_before()));
        foreach ($stale as $id) {
            $wpdb->update($table, ['next_at' => current_time('mysql'), 'updated_at' => current_time('mysql')], ['id' => (int) $id]);
            self::schedule((int) $id, 0);
        }
    }

    /* ============================================================
     * Listeners
     * ============================================================ */

    public static function on_account_registered($customer_id, $data = []) {
        $user = get_userdata((int) $customer_id);
        if ($user) {
            self::enqueue('account', $user->user_email, ['user_id' => (int) $customer_id], __('Account created', 'gps-courses'));
        }
    }

    /**
     * Topics, role or consent changed (gps_audience_contact_changed).
     * Registration is covered by the account job; the tag delta comes from the payload.
     */
    public static function on_contact_changed($email, $payload = []) {
        if (self::$inbound || !is_array($payload)) {
            return;
        }
        $source = isset($payload['source']) ? (string) $payload['source'] : '';
        $add    = isset($payload['tags']['ghl']) ? array_values((array) $payload['tags']['ghl']) : [];
        $remove = isset($payload['tags_removed']['ghl']) ? array_values((array) $payload['tags_removed']['ghl']) : [];
        if ('registration' !== $source && 'unsubscribe' !== $source && ($add || $remove)) {
            sort($add);
            sort($remove);
            self::enqueue('profile', $email, [
                'user_id' => isset($payload['user_id']) ? (int) $payload['user_id'] : 0,
                'add'     => $add,
                'remove'  => $remove,
            ], __('Topics updated', 'gps-courses'));
        }
        if (!empty($payload['consent_withdrawn'])) {
            self::enqueue('consent', $email, ['state' => 'out'], __('Unsubscribed', 'gps-courses'));
        } elseif (!empty($payload['consent_given'])) {
            self::enqueue('consent', $email, ['state' => 'in'], __('Marketing consent given', 'gps-courses'));
        }
    }

    public static function on_unsubscribed($email) {
        self::enqueue('consent', $email, ['state' => 'out'], __('Unsubscribed', 'gps-courses')); // same job as above: deduplicated
    }

    public static function on_interest_joined($id, $event_id, $email, $user_id = 0) {
        self::enqueue('interest', $email, ['event_id' => (int) $event_id], self::course_title($event_id));
    }

    public static function on_waitlist_joined($id, $event_id, $email, $ticket_type_id = 0, $user_id = 0) {
        self::enqueue('waitlist', $email, ['event_id' => (int) $event_id], self::course_title($event_id));
    }

    public static function on_ticket_created($ticket_id, $order_id = 0) {
        $ticket = self::ticket($ticket_id);
        if (!$ticket) {
            return;
        }
        $order_id = (int) $ticket->order_id;
        $attendee = Tickets_Admin::get_effective_attendee($ticket);
        $subject  = self::course_title($ticket->event_id);
        self::enqueue('purchase', (string) $attendee->email, ['ticket_id' => (int) $ticket_id], $subject, $order_id);
        $buyer = self::buyer_email($ticket);
        if ('' !== $buyer && strtolower($buyer) !== strtolower(trim((string) $attendee->email))) {
            self::enqueue('purchase_buyer', $buyer, ['ticket_id' => (int) $ticket_id], $subject, $order_id);
        }
    }

    public static function on_ticket_cancelled($ticket_id, $order_id = 0) {
        $ticket = self::ticket($ticket_id);
        if ($ticket) {
            self::enqueue('refund', (string) Tickets_Admin::get_effective_attendee($ticket)->email, ['ticket_id' => (int) $ticket_id], self::course_title($ticket->event_id), (int) $ticket->order_id);
        }
    }

    public static function on_checked_in($ticket_id, $user_id = 0, $event_id = 0) {
        $ticket = self::ticket($ticket_id);
        if ($ticket) {
            self::enqueue('checkin', (string) Tickets_Admin::get_effective_attendee($ticket)->email, ['ticket_id' => (int) $ticket_id], self::course_title($ticket->event_id), (int) $ticket->order_id);
        }
    }

    public static function on_certificate_sent($ticket_id) {
        $ticket = self::ticket($ticket_id);
        if ($ticket) {
            self::enqueue('certificate', (string) Tickets_Admin::get_effective_attendee($ticket)->email, ['ticket_id' => (int) $ticket_id], self::course_title($ticket->event_id), (int) $ticket->order_id);
        }
    }

    public static function on_review_requested($ticket_id, $url = '') {
        $ticket = self::ticket($ticket_id);
        if ($ticket) {
            self::enqueue('review_request', (string) Tickets_Admin::get_effective_attendee($ticket)->email, ['ticket_id' => (int) $ticket_id, 'url' => esc_url_raw((string) $url)], self::course_title($ticket->event_id), (int) $ticket->order_id);
        }
    }

    public static function on_review_submitted($review_id, $review = null) {
        $review = is_object($review) ? $review : (class_exists(__NAMESPACE__ . '\\Reviews') ? Reviews::get((int) $review_id) : null);
        $ticket = $review && !empty($review->ticket_id) ? self::ticket($review->ticket_id) : null;
        if ($ticket) {
            self::enqueue('review', (string) Tickets_Admin::get_effective_attendee($ticket)->email, ['review_id' => (int) $review_id], self::course_title($ticket->event_id), (int) $ticket->order_id);
        }
    }

    public static function on_seminar_registered($registration_id, $user_id = 0, $seminar_id = 0, $order_id = 0) {
        $email = self::user_or_order_email($user_id, $order_id);
        self::enqueue('seminar_registered', $email, ['registration_id' => (int) $registration_id], self::plain_title($seminar_id), (int) $order_id);
    }

    public static function on_seminar_session($attendance_id, $registration_id = 0, $session_id = 0, $user_id = 0, $seminar_id = 0) {
        global $wpdb;
        $order_id = (int) $wpdb->get_var($wpdb->prepare("SELECT order_id FROM {$wpdb->prefix}gps_seminar_registrations WHERE id = %d", (int) $registration_id));
        $email    = self::user_or_order_email($user_id, $order_id);
        self::enqueue('seminar_session', $email, ['seminar_id' => (int) $seminar_id], self::plain_title($seminar_id), $order_id);
    }

    public static function on_seminar_waitlisted($waitlist_id, $seminar_id = 0, $email = '', $user_id = 0) {
        self::enqueue('seminar_waitlist', $email, ['seminar_id' => (int) $seminar_id], self::plain_title($seminar_id));
    }

    /**
     * GIA: a cart was abandoned. Only carts with marketing consent; the cart
     * data is captured now (GIA may delete the cart later).
     *
     * @param object $cart WCRP_Cart_Model
     */
    public static function on_cart_abandoned($cart) {
        if (!is_object($cart) || empty($cart->gdpr_consent) || empty($cart->email)) {
            return;
        }
        if (class_exists(__NAMESPACE__ . '\\Audience_Signup') && Audience_Signup::is_unsubscribed((string) $cart->email)) {
            return;
        }
        $items = method_exists($cart, 'get_cart_items') ? $cart->get_cart_items() : json_decode(isset($cart->cart_contents) ? (string) $cart->cart_contents : '', true);
        $events = [];
        foreach (is_array($items) ? $items : [] as $item) {
            $pid = is_array($item) && isset($item['product_id']) ? (int) $item['product_id'] : 0;
            $key = $pid ? self::product_course_key($pid) : '';
            if ('' !== $key) {
                $events[$key] = $key;
            }
        }
        $events = array_values($events);
        sort($events);
        $subject = $events ? implode(', ', array_map([__CLASS__, 'key_title'], $events)) : __('Cart', 'gps-courses');
        self::enqueue('cart_abandoned', (string) $cart->email, [
            'cart_id' => isset($cart->id) ? (int) $cart->id : 0,
            'courses' => $events,
            'total'   => isset($cart->cart_total) ? round((float) $cart->cart_total, 2) : 0,
            'first'   => isset($cart->first_name) ? sanitize_text_field((string) $cart->first_name) : '',
            'last'    => isset($cart->last_name) ? sanitize_text_field((string) $cart->last_name) : '',
        ], $subject);
    }

    /** GIA: the cart became an order: drop cart:abandoned where it was set. */
    public static function on_cart_closed($cart_id, $order_id = 0) {
        $order = function_exists('wc_get_order') && $order_id ? wc_get_order((int) $order_id) : null;
        $email = $order && method_exists($order, 'get_billing_email') ? strtolower(trim((string) $order->get_billing_email())) : '';
        if ('' === $email) {
            return;
        }
        global $wpdb;
        $table = self::table();
        $sent  = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE email = %s AND event = 'cart_abandoned' AND status IN ('sent', 'queued')", $email));
        if ($sent) {
            self::enqueue('cart_closed', $email, ['cart_id' => (int) $cart_id], __('Cart completed', 'gps-courses'), (int) $order_id);
        }
    }

    /* ============================================================
     * Runner
     * ============================================================ */

    /** Action Scheduler: run one job. */
    public static function run_job($id) {
        global $wpdb;
        $table = self::table();
        $row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", (int) $id));
        if (!$row || 'queued' !== $row->status) {
            return;
        }
        $args = json_decode((string) $row->args, true);
        $args = is_array($args) ? $args : [];

        if (!self::enabled()) {
            self::finish($row, 'skipped', '', __('Sending to GoHighLevel is off', 'gps-courses'));
            return;
        }
        $test = self::is_test_contact($row->email, isset($args['order_id']) ? (int) $args['order_id'] : 0);
        if ($test !== self::test_mode()) {
            self::finish($row, 'skipped', '', $test ? __('Test contact: held back', 'gps-courses') : __('Test mode: only test contacts are sent', 'gps-courses'));
            return;
        }
        if (!GHL_Client::is_configured()) {
            self::finish($row, 'failed', '', '', 0, __('GPSC_GHL_TOKEN / GPSC_GHL_LOCATION_ID missing in wp-config.php', 'gps-courses'));
            return;
        }
        if (!self::rate_take(self::JOB_COST)) {
            $wpdb->update($table, ['next_at' => gmdate('Y-m-d H:i:s', (int) current_time('timestamp') + 15), 'updated_at' => current_time('mysql')], ['id' => (int) $row->id]);
            self::schedule((int) $row->id, 15); // not an attempt: just waits for the rate window
            return;
        }

        try {
            $plan = self::build_plan((string) $row->event, (string) $row->email, $args);
        } catch (\Throwable $e) {
            self::finish($row, 'failed', '', '', 0, self::clip('Build: ' . $e->getMessage(), 255));
            return;
        }
        if (!is_array($plan)) {
            self::finish($row, 'skipped', '', is_string($plan) && '' !== $plan ? $plan : __('Nothing to send', 'gps-courses'));
            return;
        }

        try {
            $res = self::execute($plan);
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'code' => 0, 'error' => self::clip($e->getMessage(), 240), 'retry_after' => 0, 'contact_id' => '', 'summary' => '', 'temporary' => false];
        }
        if ($res['ok']) {
            self::finish($row, 'sent', $res['contact_id'], $res['summary'], (int) $res['code']);
            return;
        }

        $attempts = (int) $row->attempts + 1;
        if ($res['temporary'] && $attempts < self::MAX_ATTEMPTS) {
            $delay = max(self::BACKOFF[min($attempts - 1, count(self::BACKOFF) - 1)], (int) $res['retry_after']);
            $wpdb->update($table, [
                'status' => 'queued', 'attempts' => $attempts, 'http_code' => (int) $res['code'],
                'error' => self::clip($res['error'], 255), 'contact_id' => (string) $res['contact_id'],
                'summary' => self::clip($res['summary'], 500),
                'next_at' => gmdate('Y-m-d H:i:s', (int) current_time('timestamp') + $delay), 'updated_at' => current_time('mysql'),
            ], ['id' => (int) $row->id]);
            self::schedule((int) $row->id, $delay);
            return;
        }
        $wpdb->update($table, ['attempts' => $attempts], ['id' => (int) $row->id]);
        $row->attempts = $attempts;
        self::finish($row, 'failed', $res['contact_id'], $res['summary'], (int) $res['code'], $res['error']);
    }

    protected static function finish($row, $status, $contact_id, $summary, $code = 0, $error = '') {
        global $wpdb;
        $data = [
            'status' => $status, 'summary' => self::clip((string) $summary, 500), 'http_code' => (int) $code,
            'error' => self::clip((string) $error, 255), 'next_at' => null, 'updated_at' => current_time('mysql'),
        ];
        if ('' !== (string) $contact_id) {
            $data['contact_id'] = (string) $contact_id;
        }
        if ('sent' === $status) {
            $data['attempts'] = (int) $row->attempts + 1;
        }
        $wpdb->update(self::table(), $data, ['id' => (int) $row->id]);
    }

    /** Shared request budget: $n requests in the current 10 s window (jobs and GHL_Nightly). */
    public static function rate_take($n) {
        $now    = time();
        $window = get_transient(self::RATE_KEY);
        $window = is_array($window) && isset($window['t'], $window['n']) && ($now - (int) $window['t']) < 10 ? $window : ['t' => $now, 'n' => 0];
        if ((int) $window['n'] + $n > self::RATE_MAX) {
            return false;
        }
        $window['n'] = (int) $window['n'] + $n;
        set_transient(self::RATE_KEY, $window, 30);
        return true;
    }

    /**
     * Send a plan: upsert, tags, DND, opportunity.
     *
     * @param array $plan see build_plan()
     * @return array ok, code, error, retry_after, temporary, contact_id, summary
     */
    public static function execute(array $plan) {
        $add     = GHL_Client::clean_tags(isset($plan['add']) ? (array) $plan['add'] : []);
        $remove  = array_values(array_diff(GHL_Client::clean_tags(isset($plan['remove']) ? (array) $plan['remove'] : []), $add));
        $summary = [];
        foreach ($add as $t) {
            $summary[] = '+' . $t;
        }
        foreach ($remove as $t) {
            $summary[] = '−' . $t;
        }
        // null = unknown (not sent); '' / [] = empty on the site, so the GHL value is cleared
        $fields = isset($plan['fields']) ? array_filter((array) $plan['fields'], function ($v) {
            return null !== $v;
        }) : [];
        if ($fields) {
            $summary[] = sprintf(_n('%d field', '%d fields', count($fields), 'gps-courses'), count($fields));
        }
        $out = function ($res, $contact_id) use (&$summary) {
            return [
                'ok'          => (bool) $res['ok'],
                'code'        => (int) $res['code'],
                'error'       => (string) $res['error'],
                'retry_after' => isset($res['retry_after']) ? (int) $res['retry_after'] : 0,
                'temporary'   => !$res['ok'] && GHL_Client::is_temporary($res),
                'contact_id'  => (string) $contact_id,
                'summary'     => implode(' ', $summary),
            ];
        };

        $contact = isset($plan['contact']) ? (array) $plan['contact'] : [];
        $contact['email'] = $plan['email'];
        $res = GHL_Client::upsert_contact($contact, $fields);
        if (!$res['ok']) {
            return $out($res, '');
        }
        $cid = $res['contact_id'];

        if ($remove) {
            $res = GHL_Client::remove_tags($cid, $remove);
            if (!$res['ok']) {
                return $out($res, $cid);
            }
        }
        if ($add) {
            $res = GHL_Client::add_tags($cid, $add);
            if (!$res['ok']) {
                return $out($res, $cid);
            }
        }
        if (isset($plan['dnd']) && null !== $plan['dnd']) {
            $res = GHL_Client::set_dnd_email($cid, (bool) $plan['dnd']);
            if (!$res['ok']) {
                return $out($res, $cid);
            }
            $summary[] = $plan['dnd'] ? __('Email DND on', 'gps-courses') : __('Email DND off', 'gps-courses');
        }
        if (!empty($plan['opp']) && is_array($plan['opp'])) {
            $res = self::apply_opportunity($cid, (string) $plan['email'], $plan['opp']);
            if ('' !== $res['note']) {
                $summary[] = '· ' . $res['note'];
            }
            if (!$res['ok']) {
                return $out($res, $cid);
            }
        }
        return $out(['ok' => true, 'code' => 200, 'error' => ''], $cid);
    }

    /* ============================================================
     * Pipeline
     * ============================================================ */

    /** Stage label for the summary ("stage Purchases"). */
    protected static function stage_name($key) {
        $labels = [
            'registered' => __('Registered without course yet', 'gps-courses'),
            'abandoned'  => __('Abandoned cart', 'gps-courses'),
            'purchased'  => __('Purchases', 'gps-courses'),
            'attended'   => __('Attendees', 'gps-courses'),
            'review'     => __('Review after course', 'gps-courses'),
        ];
        $s  = self::settings();
        $id = isset($s['stages'][$key]) ? (string) $s['stages'][$key] : '';
        $pipelines = get_transient(GHL_Client::T_PIPELINES); // names from the cached list only (no API call here)
        if (is_array($pipelines)) {
            foreach ($pipelines as $p) {
                foreach ($p['stages'] as $st) {
                    if ($st['id'] === $id) {
                        return $st['name'];
                    }
                }
            }
        }
        return isset($labels[$key]) ? $labels[$key] : $key;
    }

    /** Rank of a GHL stage ID by the configured mapping (0: a stage the site does not use). */
    protected static function rank_of_stage_id($stage_id) {
        foreach (self::settings()['stages'] as $key => $id) {
            if ((string) $id === (string) $stage_id && isset(self::STAGES[$key])) {
                return self::STAGES[$key];
            }
        }
        return 0;
    }

    protected static function opp_row($email, $scope) {
        global $wpdb;
        $table = self::opp_table();
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE email = %s AND scope = %d", $email, (int) $scope));
    }

    protected static function opp_save($email, $scope, array $data, $id = 0) {
        global $wpdb;
        $data['updated_at'] = current_time('mysql');
        if ($id) {
            $wpdb->update(self::opp_table(), $data, ['id' => (int) $id]);
            return (int) $id;
        }
        $wpdb->insert(self::opp_table(), array_merge(['email' => $email, 'scope' => (int) $scope], $data));
        return (int) $wpdb->insert_id;
    }

    /**
     * Create / move / lose the contact's opportunity (forward only).
     *
     * @param array $opp scope (edition ID, 0 general), stage (STAGES key), name, value, status (open|lost), only_if_none
     * @return array ok, code, error, retry_after, note
     */
    public static function apply_opportunity($contact_id, $email, array $opp) {
        global $wpdb;
        $email = strtolower(trim($email));
        $scope = isset($opp['scope']) ? (int) $opp['scope'] : 0;
        // Two jobs of the same contact (2 seats) must not both create an opportunity
        $lock = substr($wpdb->prefix . 'gps_ghl_' . md5($email . '|' . $scope), 0, 64);
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lock))) {
            return ['ok' => false, 'code' => 0, 'error' => 'Opportunity busy (another job of this contact)', 'retry_after' => 0, 'note' => ''];
        }
        try {
            return self::apply_opportunity_locked($contact_id, $email, $opp, true);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /** A tracked opportunity that GHL no longer has (deleted / merged): 404 or 400 on update. */
    protected static function gone(array $res) {
        return in_array((int) $res['code'], [400, 404], true);
    }

    protected static function opp_forget($id) {
        global $wpdb;
        $wpdb->delete(self::opp_table(), ['id' => (int) $id]);
    }

    protected static function apply_opportunity_locked($contact_id, $email, array $opp, $again) {
        $done = function ($note, $res = null) {
            return [
                'ok'          => null === $res ? true : (bool) $res['ok'],
                'code'        => null === $res ? 200 : (int) $res['code'],
                'error'       => null === $res ? '' : (string) $res['error'],
                'retry_after' => null === $res || !isset($res['retry_after']) ? 0 : (int) $res['retry_after'],
                'note'        => (string) $note,
            ];
        };
        $s        = self::settings();
        $pipeline = (string) $s['pipeline_id'];
        $scope    = isset($opp['scope']) ? (int) $opp['scope'] : 0;
        $status   = isset($opp['status']) ? (string) $opp['status'] : 'open';
        $row      = self::opp_row($email, $scope);

        if ('lost' === $status) {
            if (!$row) {
                return $done(__('no opportunity to mark lost', 'gps-courses'));
            }
            if ('lost' === $row->status) {
                return $done(__('opportunity already lost', 'gps-courses'));
            }
            $res = GHL_Client::update_opportunity($row->opportunity_id, ['status' => 'lost']);
            if (!$res['ok'] && self::gone($res)) {
                self::opp_forget((int) $row->id);
                return $done(__('opportunity no longer in GoHighLevel', 'gps-courses'));
            }
            if (!$res['ok']) {
                return $done('', $res);
            }
            self::opp_save($email, $scope, ['status' => 'lost', 'contact_id' => $contact_id], (int) $row->id);
            return $done(__('opportunity marked lost', 'gps-courses'));
        }

        $key = isset($opp['stage']) ? (string) $opp['stage'] : '';
        if ('' === $pipeline || !isset(self::STAGES[$key]) || empty($s['stages'][$key])) {
            return $done(__('no pipeline stage set', 'gps-courses'));
        }
        $stage_id = (string) $s['stages'][$key];
        $rank     = self::STAGES[$key];
        $name     = isset($opp['name']) && '' !== (string) $opp['name'] ? (string) $opp['name'] : $email;
        $value    = isset($opp['value']) && null !== $opp['value'] ? round((float) $opp['value'], 2) : null;
        $label    = sprintf(__('stage %s', 'gps-courses'), self::stage_name($key));

        if (!empty($opp['only_if_none'])) {
            global $wpdb;
            $table = self::opp_table();
            if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE email = %s", $email))) {
                return $done(__('already in the pipeline', 'gps-courses'));
            }
        }

        // A first purchase takes over the general (account / cart) opportunity
        if (!$row && $scope > 0 && $rank >= self::STAGES['purchased']) {
            $general = self::opp_row($email, 0);
            if ($general && 'open' === $general->status && (int) $general->stage_rank < $rank) {
                self::opp_save($email, $scope, ['scope' => $scope], (int) $general->id);
                $row = self::opp_row($email, $scope);
            }
        }

        if (!$row) {
            // Already in GoHighLevel (created by hand, or a lost local record)? Adopt it.
            $found = GHL_Client::find_opportunities($contact_id, $pipeline);
            if (!$found['ok']) {
                return $done('', $found);
            }
            global $wpdb;
            $tracked = array_map('strval', (array) $wpdb->get_col($wpdb->prepare("SELECT opportunity_id FROM " . self::opp_table() . " WHERE email = %s", $email)));
            $adopt   = null;
            foreach ($found['opportunities'] as $o) {
                if (in_array($o['id'], $tracked, true)) {
                    continue;
                }
                if ($scope > 0 ? (strtolower($o['name']) === strtolower($name)) : ('open' === $o['status'])) {
                    $adopt = $o;
                    break;
                }
            }
            if (!empty($opp['only_if_none']) && $found['opportunities']) {
                return $done(__('already in the pipeline', 'gps-courses'));
            }
            if ($adopt) {
                $id  = self::opp_save($email, $scope, [
                    'contact_id' => $contact_id, 'opportunity_id' => $adopt['id'], 'stage' => '',
                    'stage_rank' => self::rank_of_stage_id($adopt['pipelineStageId']), 'status' => '' !== $adopt['status'] ? $adopt['status'] : 'open',
                ]);
                $row = self::opp_row($email, $scope);
                if (!$row) {
                    return $done('', ['ok' => false, 'code' => 0, 'error' => 'Opportunity record not saved (#' . (int) $id . ')']);
                }
            } else {
                $data = ['pipelineId' => $pipeline, 'pipelineStageId' => $stage_id, 'status' => 'open', 'name' => $name, 'contactId' => $contact_id];
                if (null !== $value) {
                    $data['monetaryValue'] = $value;
                }
                $res = GHL_Client::create_opportunity($data);
                if (!$res['ok']) {
                    return $done('', $res);
                }
                self::opp_save($email, $scope, [
                    'contact_id' => $contact_id, 'opportunity_id' => $res['opportunity_id'], 'stage' => $key, 'stage_rank' => $rank, 'status' => 'open',
                ]);
                return $done($label);
            }
        }

        // Forward only; a new purchase reopens an edition opportunity that was lost
        $reopen = 'purchased' === $key && 'open' !== (string) $row->status;
        if ($rank <= (int) $row->stage_rank && !$reopen) {
            return $done(sprintf(__('stage kept (%s or later)', 'gps-courses'), '' !== (string) $row->stage ? self::stage_name((string) $row->stage) : __('further', 'gps-courses')));
        }
        $data = ['pipelineId' => $pipeline, 'pipelineStageId' => $stage_id, 'status' => 'open'];
        if ($scope > 0 && 'purchased' === $key) {
            $data['name'] = $name; // a general opportunity taken over gets the edition name
        }
        if (null !== $value && in_array($key, ['purchased', 'abandoned'], true)) {
            $data['monetaryValue'] = $value;
        }
        $res = GHL_Client::update_opportunity($row->opportunity_id, $data);
        if (!$res['ok'] && $again && self::gone($res)) {
            // Deleted or merged in GoHighLevel: forget it and adopt / create once
            self::opp_forget((int) $row->id);
            return self::apply_opportunity_locked($contact_id, $email, $opp, false);
        }
        if (!$res['ok']) {
            return $done('', $res);
        }
        self::opp_save($email, $scope, [
            'contact_id' => $contact_id, 'stage' => $key, 'stage_rank' => $rank, 'status' => 'open',
        ], (int) $row->id);
        return $done($label);
    }

    /* ============================================================
     * Plans (what each event sends, read fresh from WordPress)
     * ============================================================ */

    /**
     * @return array|string plan, or a reason (string) to skip:
     *   email, contact [firstName, lastName, phone, state, source], fields [fieldKey => value],
     *   add [], remove [], dnd (null|bool), opp (null|array)
     */
    public static function build_plan($event, $email, array $args) {
        $email = strtolower(trim($email));
        $user  = get_user_by('email', $email);
        $uid   = $user ? (int) $user->ID : 0;
        $plan  = ['email' => $email, 'contact' => self::contact_base($email, $user), 'fields' => [], 'add' => [], 'remove' => [], 'dnd' => null, 'opp' => null];

        switch ($event) {
            case 'account':
            case 'full':
                if (!$user) {
                    return __('No account with this email', 'gps-courses');
                }
                $plan['fields'] = self::profile_fields($user);
                $plan['add']    = array_merge(['lifecycle:registered'], self::audience_tags($uid));
                if ('account' === $event) {
                    $plan['contact']['source'] = 'gpsdentaltraining.com';
                    $plan['add'][] = 'source:website';
                    $plan['opp']   = ['scope' => 0, 'stage' => 'registered', 'name' => self::opp_general_name($plan), 'only_if_none' => true];
                } else {
                    $tickets = self::contact_tickets($email, $uid, false);
                    $attended = self::attended_tickets($email, $uid);
                    foreach ($tickets as $t) {
                        $plan['add'][] = 'course:' . self::course_slug($t->event_id);
                    }
                    foreach ($attended as $t) {
                        $plan['add'][] = 'attended:' . self::course_slug($t->event_id);
                    }
                    if ($tickets) {
                        $plan['add'][] = 'lifecycle:customer';
                    }
                    if ($attended) {
                        $plan['add'][] = 'lifecycle:attendee';
                    }
                    $plan['fields'] += self::purchase_fields($email, $uid) + self::attendance_fields($email, $uid);
                    if (class_exists(__NAMESPACE__ . '\\Credits')) {
                        $plan['fields']['contact.ce_credits_total'] = round((float) Credits::user_total($uid), 2);
                    }
                }
                return $plan;

            case 'profile':
                $plan['add']    = isset($args['add']) ? (array) $args['add'] : [];
                $plan['remove'] = isset($args['remove']) ? (array) $args['remove'] : [];
                if ($user) {
                    $plan['fields'] = self::profile_fields($user);
                }
                return $plan;

            case 'interest':
            case 'waitlist':
                $event_id = isset($args['event_id']) ? (int) $args['event_id'] : 0;
                if (!$event_id) {
                    return __('Course not found', 'gps-courses');
                }
                $plan['add'] = [$event . ':' . self::course_slug($event_id)];
                return $plan;

            case 'purchase':
            case 'purchase_buyer':
            case 'refund':
            case 'checkin':
            case 'certificate':
            case 'review_request':
                $ticket = self::ticket(isset($args['ticket_id']) ? $args['ticket_id'] : 0);
                if (!$ticket) {
                    return __('Ticket not found', 'gps-courses');
                }
                return self::ticket_plan($event, $plan, $ticket, $args, $uid);

            case 'review':
                $review = class_exists(__NAMESPACE__ . '\\Reviews') ? Reviews::get(isset($args['review_id']) ? (int) $args['review_id'] : 0) : null;
                if (!$review) {
                    return __('Review not found', 'gps-courses');
                }
                $plan['add']    = ['review:submitted'];
                $plan['remove'] = ['review:requested'];
                $plan['fields'] = ['contact.last_review_rating' => (int) $review->overall];
                return $plan;

            case 'cart_abandoned':
                if ('' === $plan['contact']['firstName'] && !empty($args['first'])) {
                    $plan['contact']['firstName'] = (string) $args['first'];
                    $plan['contact']['lastName']  = isset($args['last']) ? (string) $args['last'] : '';
                }
                $plan['add'] = ['cart:abandoned'];
                foreach (isset($args['courses']) ? (array) $args['courses'] : [] as $key) {
                    $plan['add'][] = 'interest:' . self::key_slug($key);
                }
                $plan['opp'] = ['scope' => 0, 'stage' => 'abandoned', 'name' => self::opp_general_name($plan), 'value' => isset($args['total']) ? (float) $args['total'] : null];
                return $plan;

            case 'cart_closed':
                $plan['remove'] = ['cart:abandoned'];
                return $plan;

            case 'seminar_registered':
                global $wpdb;
                $reg = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}gps_seminar_registrations WHERE id = %d", isset($args['registration_id']) ? (int) $args['registration_id'] : 0));
                if (!$reg) {
                    return __('Registration not found', 'gps-courses');
                }
                $slug = self::seminar_slug($reg->seminar_id);
                $year = (int) get_post_meta((int) $reg->seminar_id, '_gps_seminar_year', true);
                $plan['add']    = array_merge(['seminar:registered'], $year ? ['seminar:' . $slug . '-' . $year] : []);
                $plan['remove'] = ['seminar:waitlist', 'cart:abandoned'];
                return $plan;

            case 'seminar_session':
                $plan['add'] = ['lifecycle:attendee', 'attended:' . self::seminar_slug(isset($args['seminar_id']) ? (int) $args['seminar_id'] : 0)];
                return $plan;

            case 'seminar_waitlist':
                $plan['add'] = ['seminar:waitlist'];
                return $plan;

            case 'consent':
                $out = isset($args['state']) && 'out' === $args['state'];
                // Jobs can run out of order (retries): send only what is still true on the site
                if (self::opted_out_now($email, $uid) !== $out) {
                    return $out ? __('Consent given again since', 'gps-courses') : __('Opted out again since', 'gps-courses');
                }
                if ($out) {
                    $plan['add']    = ['consent:opted-out'];
                    $plan['fields'] = ['contact.marketing_consent' => 'opted-out'];
                    $plan['dnd']    = true;
                } else {
                    // Only a fresh, explicit consent recorded on the site reaches here (consent_given)
                    $plan['remove'] = ['consent:opted-out'];
                    $plan['fields'] = ['contact.marketing_consent' => 'yes'];
                    $plan['dnd']    = false;
                }
                return $plan;
        }
        return __('Unknown event', 'gps-courses');
    }

    /** Ticket-based events. */
    protected static function ticket_plan($event, array $plan, $ticket, array $args, $uid) {
        $slug     = self::course_slug($ticket->event_id);
        $title    = self::course_title($ticket->event_id);
        $ym       = self::edition_month($ticket->event_id);
        $scope    = (int) $ticket->event_id;
        $opp_name = trim($title . ' ' . $ym);
        $email    = $plan['email'];
        $attendee = Tickets_Admin::get_effective_attendee($ticket);
        if ('' === $plan['contact']['firstName'] && 'purchase_buyer' !== $event) {
            list($plan['contact']['firstName'], $plan['contact']['lastName']) = self::split_name((string) $attendee->name);
        }

        switch ($event) {
            case 'purchase':
                if ('cancelled' === (string) $ticket->status) {
                    return __('Ticket cancelled before it was sent', 'gps-courses');
                }
                $line = self::line_share($ticket);
                $plan['add']    = array_merge(['lifecycle:customer', 'course:' . $slug], '' !== $ym ? ['edition:' . $slug . '-' . $ym] : [], null !== $line['total'] && $line['total'] <= 0 ? ['comp:seat'] : []);
                $plan['remove'] = ['cart:abandoned'];
                $plan['fields'] = [
                    'contact.last_course'      => $title,
                    'contact.last_course_date' => '' !== self::start_date($ticket->event_id) ? self::start_date($ticket->event_id) : null,
                ] + self::purchase_fields($email, $uid);
                $plan['opp'] = ['scope' => $scope, 'stage' => 'purchased', 'name' => $opp_name, 'value' => $line['share']];
                return $plan;

            case 'purchase_buyer':
                if ('cancelled' === (string) $ticket->status) {
                    return __('Ticket cancelled before it was sent', 'gps-courses');
                }
                $plan['add']    = ['lifecycle:customer', 'course:' . $slug];
                $plan['remove'] = ['cart:abandoned'];
                $plan['fields'] = self::purchase_fields($email, $uid);
                return $plan;

            case 'refund':
                $plan['add'] = ['refunded:' . $slug];
                if (!self::has_other_course_ticket($email, $uid, $ticket)) {
                    $plan['remove'] = ['course:' . $slug];
                }
                $plan['fields'] = self::purchase_fields($email, $uid);
                if (!self::has_other_course_ticket($email, $uid, $ticket, true)) {
                    $plan['opp'] = ['scope' => $scope, 'status' => 'lost'];
                }
                return $plan;

            case 'checkin':
                $line = self::line_share($ticket);
                $plan['add']    = ['lifecycle:attendee', 'attended:' . $slug];
                $plan['fields'] = self::attendance_fields($email, $uid);
                $plan['opp']    = ['scope' => $scope, 'stage' => 'attended', 'name' => $opp_name, 'value' => $line['share']];
                return $plan;

            case 'certificate':
                $plan['add'] = ['certified:' . $slug];
                $credit_uid  = (int) $attendee->user_id ?: $uid;
                if ($credit_uid && class_exists(__NAMESPACE__ . '\\Credits')) {
                    $plan['fields']['contact.ce_credits_total'] = round((float) Credits::user_total($credit_uid), 2);
                }
                return $plan;

            case 'review_request':
                $line = self::line_share($ticket);
                $plan['add']    = ['review:requested'];
                $plan['fields'] = ['contact.review_link' => !empty($args['url']) ? (string) $args['url'] : null];
                $plan['opp']    = ['scope' => $scope, 'stage' => 'review', 'name' => $opp_name, 'value' => $line['share']];
                return $plan;
        }
        return __('Unknown event', 'gps-courses');
    }

    /* ============================================================
     * Data helpers
     * ============================================================ */

    public static function ticket($ticket_id) {
        global $wpdb;
        $id = (int) $ticket_id;
        return $id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}gps_tickets WHERE id = %d", $id)) : null;
    }

    /** The buyer of a ticket: the order's billing email, else the ticket's own attendee email. */
    protected static function buyer_email($ticket) {
        $order = function_exists('wc_get_order') && !empty($ticket->order_id) ? wc_get_order((int) $ticket->order_id) : null;
        if ($order && method_exists($order, 'get_billing_email') && '' !== (string) $order->get_billing_email()) {
            return trim((string) $order->get_billing_email());
        }
        return trim((string) $ticket->attendee_email);
    }

    protected static function user_or_order_email($user_id, $order_id) {
        $user = $user_id ? get_userdata((int) $user_id) : null;
        if ($user) {
            return (string) $user->user_email;
        }
        $order = function_exists('wc_get_order') && $order_id ? wc_get_order((int) $order_id) : null;
        return $order && method_exists($order, 'get_billing_email') ? (string) $order->get_billing_email() : '';
    }

    /** Is this email opted out on the site right now (unsubscribe mark, or an account without consent that opted out)? */
    protected static function opted_out_now($email, $uid) {
        if (class_exists(__NAMESPACE__ . '\\Audience_Signup') && Audience_Signup::is_unsubscribed($email)) {
            return true;
        }
        return $uid > 0 && class_exists(__NAMESPACE__ . '\\Audience_Topics')
            && !Audience_Topics::has_consent($uid) && Audience_Topics::has_optout($uid);
    }

    /** Name, phone and state (the standard contact fields). */
    protected static function contact_base($email, $user) {
        $c = ['firstName' => '', 'lastName' => ''];
        if ($user) {
            $c['firstName'] = (string) $user->first_name;
            $c['lastName']  = (string) $user->last_name;
            if (self::category_on('profile')) {
                $c['phone'] = (string) get_user_meta($user->ID, 'billing_phone', true);
                $c['state'] = (string) get_user_meta($user->ID, 'billing_state', true);
            }
        }
        return $c;
    }

    /** Role, topics, WP user ID (+ speciality / practice when a site field provides them). */
    protected static function profile_fields($user) {
        $uid    = (int) $user->ID;
        $fields = ['contact.wp_user_id' => (string) $uid];
        if (class_exists(__NAMESPACE__ . '\\Audience_Topics')) {
            $fields['contact.role']               = (string) Audience_Topics::user_role_name($uid);
            $fields['contact.topics_of_interest'] = array_values(array_filter(array_map('strval', (array) Audience_Topics::user_topic_names($uid))));
        }
        /**
         * Filters the profile fields sent to GoHighLevel (fieldKey => value).
         * The site has no speciality / practice field today: add them here
         * ('contact.speciality', 'contact.practice') once it does.
         */
        return (array) apply_filters('gpsc_ghl_profile_fields', $fields, $user);
    }

    /** GHL tags of the account's topics and role (Settings › Topics and roles). */
    protected static function audience_tags($uid) {
        if (!class_exists(__NAMESPACE__ . '\\Audience_Topics')) {
            return [];
        }
        $tags = Audience_Topics::tags_for(Audience_Topics::user_topics($uid), Audience_Topics::user_role($uid));
        return isset($tags['ghl']) ? (array) $tags['ghl'] : [];
    }

    protected static function opp_general_name(array $plan) {
        $name = trim($plan['contact']['firstName'] . ' ' . $plan['contact']['lastName']);
        return ('' !== $name ? $name : $plan['email']) . ' (website)';
    }

    /**
     * Tickets of a contact (attendee, or buyer when $as_buyer), not cancelled.
     *
     * @return object[]
     */
    protected static function contact_tickets($email, $uid, $as_buyer = true) {
        global $wpdb;
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_tickets
             WHERE status <> 'cancelled' AND (attendee_email = %s OR designated_attendee_email = %s" . ($uid ? ' OR user_id = %d OR designated_attendee_id = %d' : '') . ")
             ORDER BY created_at ASC",
            ...($uid ? [$email, $email, $uid, $uid] : [$email, $email])
        ));
        return array_values(array_filter($rows, function ($t) use ($email, $as_buyer) {
            $att = strtolower(trim((string) Tickets_Admin::get_effective_attendee($t)->email));
            return $att === $email || ($as_buyer && strtolower(trim((string) $t->attendee_email)) === $email);
        }));
    }

    protected static function attended_tickets($email, $uid) {
        global $wpdb;
        $attended = array_map('intval', (array) $wpdb->get_col("SELECT DISTINCT ticket_id FROM {$wpdb->prefix}gps_attendance"));
        if (!$attended) {
            return [];
        }
        return array_values(array_filter(self::contact_tickets($email, $uid, false), function ($t) use ($attended) {
            return in_array((int) $t->id, $attended, true);
        }));
    }

    /** Courses bought, customer since. */
    protected static function purchase_fields($email, $uid) {
        $tickets = self::contact_tickets($email, $uid, true);
        $titles  = [];
        foreach ($tickets as $t) {
            $titles[self::master_id($t->event_id)] = self::course_title($t->event_id);
        }
        return [
            'contact.courses_bought' => implode(', ', array_values($titles)),
            'contact.customer_since' => $tickets ? substr((string) $tickets[0]->created_at, 0, 10) : null,
        ];
    }

    protected static function attendance_fields($email, $uid) {
        $titles = [];
        foreach (self::attended_tickets($email, $uid) as $t) {
            $titles[self::master_id($t->event_id)] = self::course_title($t->event_id);
        }
        return ['contact.courses_attended' => implode(', ', array_values($titles))];
    }

    /**
     * Another valid ticket of the same course for this contact (then course:<slug> stays),
     * or of the same edition when $same_edition (then the opportunity stays open).
     */
    protected static function has_other_course_ticket($email, $uid, $ticket, $same_edition = false) {
        $master = self::master_id($ticket->event_id);
        foreach (self::contact_tickets($email, $uid, false) as $t) {
            if ((int) $t->id === (int) $ticket->id) {
                continue;
            }
            if ($same_edition ? (int) $t->event_id === (int) $ticket->event_id : self::master_id($t->event_id) === $master) {
                return true;
            }
        }
        return false;
    }

    /** ['total' => line total or null, 'share' => this seat's part] of the ticket's order line. */
    protected static function line_share($ticket) {
        $order = function_exists('wc_get_order') && !empty($ticket->order_id) ? wc_get_order((int) $ticket->order_id) : null;
        $item  = $order && !empty($ticket->order_item_id) && method_exists($order, 'get_item') ? $order->get_item((int) $ticket->order_item_id) : null;
        if (!$item || !method_exists($item, 'get_total')) {
            return ['total' => null, 'share' => null];
        }
        $total = (float) $item->get_total();
        $qty   = method_exists($item, 'get_quantity') ? max(1, (int) $item->get_quantity()) : 1;
        return ['total' => $total, 'share' => round($total / $qty, 2)];
    }

    protected static function split_name($name) {
        $parts = preg_split('/\s+/', trim((string) $name), 2);
        return [isset($parts[0]) ? $parts[0] : '', isset($parts[1]) ? $parts[1] : ''];
    }

    /* ============================================================
     * Courses and slugs
     * ============================================================ */

    /** The course (master) of an edition, or the ID itself. */
    public static function master_id($event_id) {
        $id = (int) $event_id;
        return class_exists(__NAMESPACE__ . '\\Editions') ? (Editions::of($id) ?: $id) : $id;
    }

    public static function plain_title($post_id) {
        return $post_id ? html_entity_decode(wp_strip_all_tags((string) get_the_title((int) $post_id)), ENT_QUOTES, 'UTF-8') : '';
    }

    public static function course_title($event_id) {
        return self::plain_title(self::master_id($event_id));
    }

    /** yyyy-mm of the edition's start date ('' unknown). */
    public static function edition_month($event_id) {
        $date = self::start_date($event_id);
        return '' !== $date ? substr($date, 0, 7) : '';
    }

    public static function start_date($event_id) {
        $date = (string) get_post_meta((int) $event_id, '_gps_start_date', true);
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $date) ? substr($date, 0, 10) : '';
    }

    /** The course tag slug: "GoHighLevel course tag" on the course (editions inherit), else derived from the title. */
    public static function course_slug($event_id) {
        $master = self::master_id($event_id);
        $slug   = sanitize_title((string) get_post_meta($master, self::META_SLUG, true));
        $slug   = '' !== $slug ? $slug : self::default_slug(self::plain_title($master));
        return '' !== $slug ? $slug : 'course-' . (int) $master; // no title (deleted course): never a bare "course:" tag
    }

    public static function seminar_slug($seminar_id) {
        $slug = $seminar_id ? sanitize_title((string) get_post_meta((int) $seminar_id, self::META_SLUG, true)) : '';
        return '' !== $slug ? $slug : (string) apply_filters('gpsc_ghl_seminar_slug', self::SEMINAR_SLUG, (int) $seminar_id);
    }

    /** Fixed slugs of the current courses (tag convention h-04); others: the title. */
    public static function default_slug($title) {
        $t = strtolower(html_entity_decode((string) $title, ENT_QUOTES, 'UTF-8'));
        $rules = [
            'immediate-implant'  => '/immediate\s+implant/',
            'prf'                => '/\bprf\b/',
            'pink-ceramics'      => '/pink\s+ceramic/',
            'full-mouth-ceramic' => '/full[\s-]+mouth/',
            'minimally-invasive' => '/minimally[\s-]+invasive/',
            'digital-technology' => '/digital\s+technology/',
            'monthly-seminars'   => '/monthly\s+seminar/',
        ];
        foreach ($rules as $slug => $re) {
            if (preg_match($re, $t)) {
                return $slug;
            }
        }
        return trim(substr(sanitize_title(trim($t)), 0, 50), '-');
    }

    /** One time: give every existing course its tag slug (editions inherit from the course). */
    public static function maybe_prefill_slugs() {
        if (get_option(self::OPT_SLUGS) || !current_user_can('manage_options')) {
            return;
        }
        $ids = get_posts([
            'post_type' => 'gps_event', 'post_status' => ['publish', 'draft', 'pending', 'private', 'future'],
            'post_parent' => 0, 'numberposts' => -1, 'fields' => 'ids', 'no_found_rows' => true,
        ]);
        foreach ((array) $ids as $id) {
            if ('' === (string) get_post_meta((int) $id, self::META_SLUG, true)) {
                $slug = self::default_slug(self::plain_title((int) $id));
                if ('' !== $slug) {
                    update_post_meta((int) $id, self::META_SLUG, $slug);
                }
            }
        }
        update_option(self::OPT_SLUGS, current_time('mysql'), false);
    }

    /** "e:<event ID>" or "s:<seminar ID>" for a WooCommerce product ('' none). */
    protected static function product_course_key($product_id) {
        $seminar = (int) get_post_meta((int) $product_id, '_gps_seminar_id', true);
        if ($seminar) {
            return 's:' . $seminar;
        }
        $type = (int) get_post_meta((int) $product_id, '_gps_ticket_type_id', true);
        if (!$type) {
            $found = get_posts(['post_type' => 'gps_ticket', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids', 'no_found_rows' => true, 'meta_key' => '_gps_wc_product_id', 'meta_value' => (int) $product_id]);
            $type  = $found ? (int) $found[0] : 0;
        }
        $event = $type ? (int) get_post_meta($type, '_gps_event_id', true) : 0;
        return $event ? 'e:' . self::master_id($event) : '';
    }

    protected static function key_slug($key) {
        $id = (int) substr((string) $key, 2);
        return 0 === strpos((string) $key, 's:') ? self::seminar_slug($id) : self::course_slug($id);
    }

    protected static function key_title($key) {
        return self::plain_title((int) substr((string) $key, 2));
    }

    protected static function clip($text, $max) {
        $text = (string) $text;
        return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
    }

    /* ============================================================
     * Integrations health: failed jobs
     * ============================================================ */

    /** gpsc_integrations_health_checks: a "GoHighLevel sync" line while sending is on. */
    public static function health_check($checks) {
        if (!is_array($checks) || !self::enabled()) {
            return $checks;
        }
        global $wpdb;
        $table  = self::table();
        $since  = gmdate('Y-m-d H:i:s', (int) current_time('timestamp') - DAY_IN_SECONDS);
        $failed = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE status = 'failed' AND updated_at >= %s", $since));
        $sent   = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE status = 'sent' AND updated_at >= %s", $since));
        $detail = $failed
            ? sprintf(_n('%d update to GoHighLevel failed in the last 24 hours.', '%d updates to GoHighLevel failed in the last 24 hours.', $failed, 'gps-courses'), $failed)
            : sprintf(_n('%d update sent in the last 24 hours, none failed.', '%d updates sent in the last 24 hours, none failed.', $sent, 'gps-courses'), $sent);
        $nightly = class_exists(__NAMESPACE__ . '\\GHL_Nightly') ? GHL_Nightly::status_text() : '';
        if ('' !== $nightly) {
            $detail .= ' ' . $nightly; // "Nightly: last run …, normalized N, opt-outs N."
        }
        $checks['ghl_sync'] = [
            'status' => $failed ? 'down' : 'ok',
            'detail' => $detail,
            'label'  => __('GoHighLevel direct sync', 'gps-courses'),
            'fix'    => __('GPS Courses › Settings › GoHighLevel › Activity: read the error of the failed rows, fix the cause, then "Retry all failed".', 'gps-courses'),
        ];
        return $checks;
    }

    /* ============================================================
     * Inbound webhook (consent from GoHighLevel)
     * ============================================================ */

    public static function register_routes() {
        register_rest_route(self::REST_NS, self::REST_ROUTE, [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_webhook'],
            'permission_callback' => '__return_true', // authenticated by the secret key in the callback
        ]);
    }

    public static function webhook_url() {
        $secret = (string) self::settings()['secret'];
        return '' !== $secret ? add_query_arg('key', $secret, rest_url(self::REST_NS . self::REST_ROUTE)) : '';
    }

    /**
     * POST ?key=<secret> {email, dnd}: an opt-out in GoHighLevel (Email DND on or
     * unsubscribed) is recorded on the site. Opt-ins are never taken from GHL.
     *
     * @param \WP_REST_Request $request
     */
    public static function rest_webhook($request) {
        $secret = (string) self::settings()['secret'];
        $key    = (string) $request->get_param('key');
        if ('' === $key) {
            $key = (string) $request->get_header('x_gps_key');
        }
        if ('' === $secret || '' === $key || !hash_equals($secret, $key)) {
            return new \WP_REST_Response(['ok' => false], 401);
        }
        if (!self::inbound_rate_ok()) {
            return new \WP_REST_Response(['ok' => false], 429);
        }

        $p     = $request->get_json_params();
        $p     = is_array($p) && $p ? $p : (array) $request->get_body_params();
        $email = '';
        foreach ([['email'], ['contact', 'email'], ['customData', 'email'], ['contact_email']] as $path) {
            $v = $p;
            foreach ($path as $k) {
                $v = is_array($v) && isset($v[$k]) ? $v[$k] : null;
            }
            if (is_scalar($v) && is_email(trim((string) $v))) {
                $email = strtolower(trim((string) $v));
                break;
            }
        }
        $optout = self::truthy(isset($p['dnd']) ? $p['dnd'] : null)
            || self::truthy(isset($p['unsubscribed']) ? $p['unsubscribed'] : null)
            || (isset($p['dndSettings']['Email']['status']) && 'active' === $p['dndSettings']['Email']['status'])
            || (isset($p['customData']['dnd']) && self::truthy($p['customData']['dnd']));

        if ('' !== $email && $optout) {
            self::record_inbound_optout($email);
        }
        return new \WP_REST_Response(['ok' => true], 200);
    }

    /**
     * Record an opt-out made in GoHighLevel on the site (webhook and the nightly
     * DND check): Audience_Signup::unsubscribe() with $inbound on, so nothing is
     * queued back to GoHighLevel, and an 'inbound_optout' Activity row.
     *
     * @param string $email
     * @param string $subject Activity label ('': "Unsubscribed in GoHighLevel")
     * @return bool true when recorded now; false when invalid or already unsubscribed
     */
    public static function record_inbound_optout($email, $subject = '') {
        $email = strtolower(trim((string) $email));
        if (!is_email($email) || !class_exists(__NAMESPACE__ . '\\Audience_Signup') || Audience_Signup::is_unsubscribed($email)) {
            return false;
        }
        self::$inbound = true;
        try {
            Audience_Signup::unsubscribe($email);
        } finally {
            self::$inbound = false;
        }
        global $wpdb;
        $now = current_time('mysql');
        $wpdb->insert(self::table(), [
            'created_at' => $now, 'updated_at' => $now, 'email' => $email, 'event' => 'inbound_optout',
            'subject' => self::clip('' !== (string) $subject ? (string) $subject : __('Unsubscribed in GoHighLevel', 'gps-courses'), 191), 'args' => '{}', 'dedupe' => '',
            'summary' => __('Opt-out recorded on the site', 'gps-courses'), 'status' => 'sent', 'attempts' => 1,
        ]);
        return true;
    }

    protected static function truthy($v) {
        if (is_bool($v)) {
            return $v;
        }
        return is_scalar($v) && in_array(strtolower(trim((string) $v)), ['1', 'true', 'yes', 'on', 'active'], true);
    }

    /** 60 calls a minute per IP. */
    protected static function inbound_rate_ok() {
        $ip  = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $key = 'gpsc_ghl_in_' . md5($ip);
        $n   = (int) get_transient($key);
        if ($n >= 60) {
            return false;
        }
        set_transient($key, $n + 1, MINUTE_IN_SECONDS);
        return true;
    }
}
