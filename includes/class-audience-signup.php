<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Topic sign-up ("Get notified of new dates" on the topic pages) and the
 * one-click unsubscribe used by course announcements.
 *
 * {prefix}gps_topic_signups holds one row per (topic, email): status
 * pending, active or unsubscribed, plus whether the person also wants other
 * GPS news (marketing). Only active rows count anywhere.
 *
 * Double opt-in for guests: a guest sign-up is 'pending' with a random token
 * and gets a "Confirm your subscription" email (catalog key
 * topic_signup_confirm); the link (valid 7 days) makes the rows active, applies
 * the "also tell me about other GPS news" tick (pending_marketing), clears an
 * earlier unsubscribe and only then reaches FluentCRM. Logged-in people (email
 * verified by the registration code) are active at once.
 *
 * A row with topic_id '*' and status 'unsubscribed' is the person's "no more
 * announcements" mark; a confirmed sign-up, a logged-in sign-up or consent
 * turned back on in Account details removes it.
 *
 * The form posts to admin-ajax (gpsc_topic_signup). Topic pages are served
 * from the FlyingPress cache, so, like Interest_List, the script asks for a
 * fresh nonce (gpsc_form_nonce) right before sending; abuse is limited by a
 * honeypot, per-email / per-IP rate limits and one row per topic and email.
 *
 * Emails in the GIA plugin's suppression list ({prefix}wcrp_suppressions)
 * are never announced to.
 */
class Audience_Signup {

    const NONCE     = 'gpsc_topic_signup';
    const ALL       = '*';
    const UNSUB     = 'gps_unsubscribe';
    const CONFIRM   = 'gps_topic_confirm';
    const EMAIL_KEY = 'topic_signup_confirm';

    /** Days a confirmation link works. */
    const CONFIRM_DAYS = 7;

    /** Unsubscribed emails kept in an option when the sign-ups table is missing (capped). */
    const FALLBACK     = 'gps_audience_unsub_fallback';
    const FALLBACK_MAX = 5000;

    public static function init() {
        add_action('wp_ajax_gpsc_topic_signup', [__CLASS__, 'ajax_signup']);
        add_action('wp_ajax_nopriv_gpsc_topic_signup', [__CLASS__, 'ajax_signup']);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets'], 120);
        // admin-post.php is never served from the page cache
        add_action('admin_post_nopriv_' . self::UNSUB, [__CLASS__, 'handle_unsubscribe']);
        add_action('admin_post_' . self::UNSUB, [__CLASS__, 'handle_unsubscribe']);
        add_action('admin_post_nopriv_' . self::CONFIRM, [__CLASS__, 'handle_confirm']);
        add_action('admin_post_' . self::CONFIRM, [__CLASS__, 'handle_confirm']);
        // GIA cart reminders honor the site's opt-outs too (GIA 1.2.4+)
        add_filter('wcrp_is_email_suppressed', [__CLASS__, 'gia_suppressed'], 10, 2);
    }

    /**
     * GIA cart-reminder check: an address is blocked when GIA already blocks it,
     * when it carries the site's unsubscribe mark (one-click unsubscribe, GHL
     * Email DND webhook or nightly pull), or when its account has opted out.
     */
    public static function gia_suppressed($suppressed, $email) {
        if ($suppressed) {
            return true;
        }
        $email = strtolower(trim((string) $email));
        if (!is_email($email)) {
            return (bool) $suppressed;
        }
        if (self::is_unsubscribed($email)) {
            return true;
        }
        $user = get_user_by('email', $email);
        return $user && Audience_Topics::has_optout($user->ID);
    }

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'gps_topic_signups';
    }

    public static function ready() {
        return Audience_Topics::table_exists(self::table());
    }

    /** Emails unsubscribed while the table was missing: [email => true]. */
    public static function fallback_set() {
        $list = get_option(self::FALLBACK, []);
        return is_array($list) ? array_fill_keys(array_map('strval', $list), true) : [];
    }

    /* ============================================================
     * Rows
     * ============================================================ */

    /** Signed token for an email (unsubscribe links). */
    public static function token($email) {
        return substr(hash_hmac('sha256', strtolower(trim((string) $email)), wp_salt('auth') . '|gps-audience'), 0, 32);
    }

    public static function unsubscribe_url($email) {
        return add_query_arg([
            'action' => self::UNSUB,
            'e'      => rawurlencode(strtolower(trim((string) $email))),
            't'      => self::token($email),
        ], admin_url('admin-post.php'));
    }

    /**
     * Sign an email up for topics.
     *
     * status 'active' (logged-in people): rows become active at once and an
     * earlier unsubscribe is cleared. status 'pending' (guests): rows that
     * are not active yet wait for the confirmation link (token); active rows
     * are left as they are, the unsubscribe mark stays, and the marketing
     * tick is only remembered (pending_marketing).
     *
     * @param string[] $topic_ids
     * @param array    $args first_name, user_id, role_id, marketing, status, token
     * @return int rows added, re-activated or now pending
     */
    public static function add(array $topic_ids, $email, array $args = []) {
        global $wpdb;
        $email = strtolower(sanitize_email((string) $email));
        if (!self::ready() || !is_email($email) || !$topic_ids) {
            return 0;
        }
        $args = wp_parse_args($args, ['first_name' => '', 'user_id' => 0, 'role_id' => '', 'marketing' => false, 'status' => 'active', 'token' => '']);
        $table = self::table();
        $now   = current_time('mysql');
        $n     = 0;
        if ('pending' === $args['status']) {
            foreach ($topic_ids as $topic_id) {
                $topic_id = sanitize_key($topic_id);
                if ('' === $topic_id) {
                    continue;
                }
                $row = $wpdb->get_row($wpdb->prepare("SELECT id, status, first_name, role_id FROM $table WHERE topic_id = %s AND email = %s", $topic_id, $email));
                $data = [
                    'status'            => 'pending',
                    'token'             => (string) $args['token'],
                    'requested_at'      => $now,
                    'pending_marketing' => $args['marketing'] ? 1 : 0,
                    'first_name'        => '' !== (string) $args['first_name'] ? self::clip($args['first_name'], 100) : ($row ? (string) $row->first_name : ''),
                    'role_id'           => '' !== (string) $args['role_id'] ? (string) $args['role_id'] : ($row ? (string) $row->role_id : ''),
                ];
                if ($row && 'active' === $row->status) {
                    continue; // already confirmed: nothing to confirm (confirm() only takes pending rows)
                }
                if ($row) {
                    $done = $wpdb->update($table, $data, ['id' => (int) $row->id], ['%s', '%s', '%s', '%d', '%s', '%s'], ['%d']);
                } else {
                    $done = $wpdb->insert($table, $data + ['topic_id' => $topic_id, 'email' => $email, 'user_id' => 0, 'marketing' => 0, 'created_at' => $now],
                        ['%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s']);
                }
                if (false !== $done) {
                    $n++;
                } else {
                    error_log('GPS Courses: pending topic sign-up not saved: ' . $wpdb->last_error);
                }
            }
            return $n;
        }
        foreach ($topic_ids as $topic_id) {
            $topic_id = sanitize_key($topic_id);
            if ('' === $topic_id) {
                continue;
            }
            $row = $wpdb->get_row($wpdb->prepare("SELECT id, status, marketing, first_name, role_id, user_id FROM $table WHERE topic_id = %s AND email = %s", $topic_id, $email));
            if ($row) {
                $wpdb->update($table, [
                    'status'          => 'active',
                    'unsubscribed_at' => null,
                    'marketing'       => ($args['marketing'] || (int) $row->marketing) ? 1 : 0,
                    'first_name'      => '' !== (string) $args['first_name'] ? self::clip($args['first_name'], 100) : (string) $row->first_name,
                    'role_id'         => '' !== (string) $args['role_id'] ? (string) $args['role_id'] : (string) $row->role_id,
                    'user_id'         => (int) $args['user_id'] ?: (int) $row->user_id,
                ], ['id' => (int) $row->id], ['%s', '%s', '%d', '%s', '%s', '%d'], ['%d']);
                if ('active' !== $row->status) {
                    $n++;
                }
                continue;
            }
            $ok = $wpdb->insert($table, [
                'topic_id'   => $topic_id,
                'email'      => $email,
                'user_id'    => (int) $args['user_id'],
                'first_name' => self::clip($args['first_name'], 100),
                'role_id'    => (string) $args['role_id'],
                'marketing'  => $args['marketing'] ? 1 : 0,
                'status'     => 'active',
                'token'      => self::token($email),
                'created_at' => $now,
            ], ['%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s']);
            if ($ok) {
                $n++;
            } else {
                error_log('GPS Courses: topic sign-up insert failed: ' . $wpdb->last_error);
            }
        }
        self::clear_unsubscribe($email);
        Audience_Topics::clear_optout_for_email($email); // so can_send() and can_email() agree
        Audience_Topics::bump();
        return $n;
    }

    protected static function clip($text, $max) {
        $text = (string) $text;
        return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
    }

    /** Active topic sign-ups of an email: topic IDs. */
    public static function topics_of($email) {
        global $wpdb;
        if (!self::ready()) {
            return [];
        }
        return array_map('strval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT topic_id FROM " . self::table() . " WHERE email = %s AND status = 'active' AND topic_id <> %s",
            strtolower(trim((string) $email)), self::ALL
        )));
    }

    /** The token of this email's pending sign-up still within its 7 days, or ''. */
    public static function pending_token($email) {
        global $wpdb;
        if (!self::ready()) {
            return '';
        }
        return (string) $wpdb->get_var($wpdb->prepare(
            "SELECT token FROM " . self::table() . " WHERE email = %s AND status = 'pending' AND token <> '' AND requested_at >= %s ORDER BY requested_at DESC LIMIT 1",
            strtolower(trim((string) $email)), self::confirm_cutoff()
        ));
    }

    protected static function confirm_cutoff() {
        return date('Y-m-d H:i:s', current_time('timestamp') - self::CONFIRM_DAYS * DAY_IN_SECONDS);
    }

    public static function confirm_url($email, $token) {
        return add_query_arg([
            'action' => self::CONFIRM,
            'e'      => rawurlencode(strtolower(trim((string) $email))),
            't'      => rawurlencode((string) $token),
        ], admin_url('admin-post.php'));
    }

    /**
     * The confirmation link was clicked: pending rows with this token (7 days)
     * become active, the marketing tick applies, an earlier unsubscribe is
     * cleared and the contact goes to FluentCRM.
     *
     * @return int|false rows activated, or false (wrong or expired link)
     */
    public static function confirm($email, $token) {
        global $wpdb;
        $email = strtolower(trim((string) $email));
        if (!self::ready() || !is_email($email) || '' === (string) $token) {
            return false;
        }
        $table = self::table();
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT id, status, pending_marketing, first_name, role_id FROM $table WHERE email = %s AND token = %s AND requested_at >= %s AND status = 'pending'",
            $email, (string) $token, self::confirm_cutoff()
        ));
        if (!$rows) {
            return false;
        }
        $old       = self::topics_of($email);
        $marketing = false;
        $first     = '';
        $role      = '';
        foreach ($rows as $r) {
            $marketing = $marketing || (int) $r->pending_marketing;
            $first     = $first ?: (string) $r->first_name;
            $role      = $role ?: (string) $r->role_id;
            $wpdb->query($wpdb->prepare(
                "UPDATE $table SET status = 'active', unsubscribed_at = NULL, marketing = GREATEST(marketing, pending_marketing), pending_marketing = 0, token = '' WHERE id = %d",
                (int) $r->id
            ));
        }
        self::clear_unsubscribe($email);
        Audience_Topics::clear_optout_for_email($email);
        $consent = $marketing || (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM $table WHERE email = %s AND status = 'active' AND marketing = 1 LIMIT 1", $email));
        Audience_Topics::contact_changed($email, [
            'first_name' => $first,
            'topics'     => self::topics_of($email),
            'old_topics' => $old,
            'role'       => $role,
            'consent'    => $consent,
            'source'     => 'signup_confirmed',
        ]);
        Audience_Topics::bump();
        return count($rows);
    }

    /** Stop this email's active topic sign-ups (Account details: emails turned off). */
    public static function end_signups($email) {
        global $wpdb;
        if (!self::ready()) {
            return;
        }
        $wpdb->query($wpdb->prepare(
            "UPDATE " . self::table() . " SET status = 'unsubscribed', unsubscribed_at = %s, token = '', pending_marketing = 0 WHERE email = %s AND status IN ('active', 'pending') AND topic_id <> %s",
            current_time('mysql'), strtolower(trim((string) $email)), self::ALL
        ));
        Audience_Topics::bump();
    }

    /**
     * "Confirm your subscription" (catalog key topic_signup_confirm).
     *
     * @return array|null ['to','vars','blocks','opts']
     */
    public static function confirm_email_parts($email, $first_name, array $topic_ids, $token) {
        if (!is_email($email) || '' === (string) $token) {
            return null;
        }
        $names = [];
        foreach ($topic_ids as $tid) {
            $names[] = Audience_Topics::topic_name($tid);
        }
        return [
            'to'     => (string) $email,
            'vars'   => [
                'first_name' => Emails::first_name((string) $first_name),
                'topics'     => self::and_list($names),
            ],
            'blocks' => '',
            'opts'   => [
                'button_url' => self::confirm_url($email, $token),
                'after'      => Emails::paragraph(esc_html(sprintf(
                    /* translators: %d: days */
                    __('The link works for %d days. If you did not ask for these emails, ignore this message: you will not be added.', 'gps-courses'),
                    self::CONFIRM_DAYS
                )), true),
            ],
        ];
    }

    /** Preview / test from Emails › All emails (a link that confirms nothing). */
    public static function confirm_email_sample() {
        $user   = wp_get_current_user();
        $topics = array_slice(array_keys(Audience_Topics::active()), 0, 2);
        $parts  = self::confirm_email_parts($user && $user->exists() ? $user->user_email : get_option('admin_email'), $user ? $user->first_name : '', $topics, 'sample');
        if ($parts) {
            $parts['opts']['button_url'] = home_url('/#confirm-test');
        }
        return $parts;
    }

    /** The person opted back in: forget their "no more announcements" mark. */
    public static function clear_unsubscribe($email) {
        global $wpdb;
        $email = strtolower(trim((string) $email));
        $list  = get_option(self::FALLBACK, []);
        if (is_array($list) && in_array($email, $list, true)) {
            update_option(self::FALLBACK, array_values(array_diff($list, [$email])), false);
        }
        if (!self::ready()) {
            return;
        }
        $wpdb->delete(self::table(), ['topic_id' => self::ALL, 'email' => $email], ['%s', '%s']);
    }

    /** Did this email unsubscribe from announcements? (fresh read) */
    public static function is_unsubscribed($email) {
        global $wpdb;
        if (isset(self::fallback_set()[strtolower(trim((string) $email))])) {
            return true;
        }
        if (!self::ready()) {
            return false;
        }
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM " . self::table() . " WHERE topic_id = %s AND email = %s AND status = 'unsubscribed' LIMIT 1",
            self::ALL, strtolower(trim((string) $email))
        ));
    }

    /** Every unsubscribed email: [email => true]. */
    public static function unsubscribed_set() {
        global $wpdb;
        if (!self::ready()) {
            return self::fallback_set();
        }
        $rows = $wpdb->get_col($wpdb->prepare("SELECT LOWER(email) FROM " . self::table() . " WHERE topic_id = %s AND status = 'unsubscribed'", self::ALL));
        return array_fill_keys(array_map('strval', (array) $rows), true) + self::fallback_set();
    }

    /** Is the email in the GIA plugin's suppression list? (fresh read) */
    public static function is_suppressed($email) {
        global $wpdb;
        $table = $wpdb->prefix . 'wcrp_suppressions';
        if (!Audience_Topics::table_exists($table)) {
            return false;
        }
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM $table WHERE LOWER(email) = %s LIMIT 1", strtolower(trim((string) $email))));
    }

    /** Every suppressed email: [email => true]. */
    public static function suppressed_set() {
        global $wpdb;
        $table = $wpdb->prefix . 'wcrp_suppressions';
        if (!Audience_Topics::table_exists($table)) {
            return [];
        }
        $rows = $wpdb->get_col("SELECT LOWER(email) FROM $table");
        return array_fill_keys(array_map('strval', (array) $rows), true);
    }

    /**
     * May this email receive an announcement now? Unsubscribe mark, suppression
     * and test address always block. An account's opt-out (Account details or
     * the unsubscribe link) blocks topic / assumed recipients; people on the
     * course's "next dates" list ($reason 'interest') are blocked by the
     * unsubscribe mark only.
     */
    public static function can_send($email, $reason = 'topic') {
        $email = strtolower(trim((string) $email));
        if (!is_email($email) || self::is_unsubscribed($email) || self::is_suppressed($email)) {
            return false;
        }
        if (class_exists(__NAMESPACE__ . '\\Test_Orders') && Test_Orders::email_matches($email)) {
            return false;
        }
        if ('interest' !== $reason) {
            $user = get_user_by('email', $email);
            if ($user && Audience_Topics::has_optout($user->ID)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Write the "no more announcements" mark ('*' row), or, while the table is
     * missing (after one migration attempt), the fallback option list.
     *
     * @return bool stored
     */
    public static function mark_unsubscribed($email) {
        global $wpdb;
        $email = strtolower(trim((string) $email));
        if (!is_email($email)) {
            return false;
        }
        if (!self::ready() && class_exists(__NAMESPACE__ . '\\Activator') && !get_transient('gpsc_aud_unsub_migrate')) {
            set_transient('gpsc_aud_unsub_migrate', 1, HOUR_IN_SECONDS); // at most once an hour
            Activator::migrate_audience_tables();
            Audience_Topics::table_exists(self::table(), true);
        }
        if (self::ready()) {
            $now    = current_time('mysql');
            $table  = self::table();
            $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE topic_id = %s AND email = %s", self::ALL, $email));
            if ($exists) {
                $ok = false !== $wpdb->update($table, ['status' => 'unsubscribed', 'unsubscribed_at' => $now], ['id' => (int) $exists], ['%s', '%s'], ['%d']);
            } else {
                $ok = (bool) $wpdb->insert($table, [
                    'topic_id' => self::ALL, 'email' => $email, 'user_id' => 0, 'first_name' => '', 'role_id' => '',
                    'marketing' => 0, 'status' => 'unsubscribed', 'token' => '',
                    'created_at' => $now, 'unsubscribed_at' => $now,
                ], ['%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s']);
            }
            Audience_Topics::bump();
            if ($ok) {
                return true;
            }
        }
        // Fallback: an option list (lower-cased, newest kept)
        $list = get_option(self::FALLBACK, []);
        $list = is_array($list) ? $list : [];
        if (!in_array($email, $list, true)) {
            $list[] = $email;
            if (count($list) > self::FALLBACK_MAX) {
                error_log(sprintf('GPS Courses: the unsubscribe fallback list is full; %d oldest entries dropped. Create the audience tables (Repair tables).', count($list) - self::FALLBACK_MAX));
                $list = array_slice($list, -self::FALLBACK_MAX);
            }
            update_option(self::FALLBACK, $list, false);
        }
        Audience_Topics::bump();
        return in_array($email, (array) get_option(self::FALLBACK, []), true);
    }

    /**
     * No more announcements for this email: marketing consent off on its
     * account(s), topic sign-ups unsubscribed, and the '*' mark set.
     */
    public static function unsubscribe($email) {
        global $wpdb;
        $email = strtolower(trim((string) $email));
        if (!is_email($email)) {
            return false;
        }
        $now = current_time('mysql');
        if (self::ready()) {
            $table = self::table();
            $old   = self::topics_of($email);
            // Active and pending sign-ups stop; a confirmation link sent earlier no longer works
            $wpdb->query($wpdb->prepare(
                "UPDATE $table SET status = 'unsubscribed', unsubscribed_at = %s, token = '', pending_marketing = 0 WHERE email = %s AND status IN ('active', 'pending')",
                $now, $email
            ));
        } else {
            $old = [];
        }
        $stored = self::mark_unsubscribed($email); // tries the migration once, then the fallback list

        $user = get_user_by('email', $email);
        if ($user) {
            Audience_Topics::save_user_profile($user->ID, null, null, false, 'unsubscribe');
        } else {
            Audience_Topics::contact_changed($email, ['topics' => [], 'old_topics' => $old, 'consent' => false, 'source' => 'unsubscribe']);
        }
        Audience_Topics::bump();
        do_action('gps_audience_unsubscribed', $email);
        return $stored;
    }

    /**
     * admin-post: the link in every announcement. A GET only shows a confirm
     * button (mail scanners and prefetchers open links); the unsubscribe
     * happens on POST: that button, or the mail client's List-Unsubscribe-Post.
     */
    public static function handle_unsubscribe() {
        nocache_headers();
        $email = isset($_REQUEST['e']) && is_scalar($_REQUEST['e']) ? strtolower(sanitize_email(rawurldecode(wp_unslash($_REQUEST['e'])))) : '';
        $token = isset($_REQUEST['t']) && is_scalar($_REQUEST['t']) ? sanitize_text_field(wp_unslash($_REQUEST['t'])) : '';
        $ok    = $email && is_email($email) && hash_equals(self::token($email), $token);
        $post  = 'POST' === (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET');
        $stored = false;
        if ($ok && $post) {
            $stored = self::unsubscribe($email);
        }
        if ($post && !empty($_POST['List-Unsubscribe'])) {
            status_header($ok && $stored ? 200 : ($ok ? 500 : 400));
            exit;
        }
        // "You are unsubscribed" only when it was really stored
        $state = $ok ? ($post ? ($stored ? 'done' : 'failed') : 'confirm') : 'invalid';
        self::render_unsubscribe_page($state, $email, $token);
        exit;
    }

    /** admin-post GET: the link in the "Confirm your subscription" email (it only activates). */
    public static function handle_confirm() {
        nocache_headers();
        $email = isset($_GET['e']) && is_scalar($_GET['e']) ? strtolower(sanitize_email(rawurldecode(wp_unslash($_GET['e'])))) : '';
        $token = isset($_GET['t']) && is_scalar($_GET['t']) ? sanitize_text_field(rawurldecode(wp_unslash($_GET['t']))) : '';
        $done  = $email && is_email($email) ? self::confirm($email, $token) : false;
        self::render_unsubscribe_page(false === $done ? 'expired' : 'subscribed', $email);
        exit;
    }

    /** @param string $state confirm | done | failed | invalid | subscribed | expired */
    protected static function render_unsubscribe_page($state, $email, $token = '') {
        $ok = !in_array($state, ['invalid', 'expired', 'failed'], true);
        status_header($ok ? 200 : 400);
        header('Content-Type: text/html; charset=utf-8');
        $name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        if ('confirm' === $state) {
            $title = __('Unsubscribe from GPS course emails?', 'gps-courses');
            /* translators: %s: email address */
            $text  = sprintf(__('%s will stop receiving emails about new courses and seminars. You will still get the emails about courses you register for (tickets, reminders, certificates).', 'gps-courses'), $email);
        } elseif ('done' === $state) {
            $title = __('You are unsubscribed', 'gps-courses');
            /* translators: %s: email address */
            $text  = sprintf(__('%s will not receive emails about new courses and seminars any more. You still get the emails about courses you register for (tickets, reminders, certificates).', 'gps-courses'), $email);
        } elseif ('subscribed' === $state) {
            $title = __('You\'re on the list', 'gps-courses');
            /* translators: %s: email address */
            $text  = sprintf(__('Thank you! We\'ll email %s when we publish new courses on the topics you picked.', 'gps-courses'), $email);
        } elseif ('failed' === $state) {
            $contact = class_exists(__NAMESPACE__ . '\\Course_Page') && method_exists(__NAMESPACE__ . '\\Course_Page', 'contact_email') ? (string) Course_Page::contact_email() : '';
            $contact = $contact ?: (string) get_option('admin_email');
            $title = __('We could not save your request', 'gps-courses');
            /* translators: %s: contact email address */
            $text  = sprintf(__('Something went wrong and you are not unsubscribed yet. Please email us at %s and we will remove you right away.', 'gps-courses'), $contact);
            status_header(500);
        } elseif ('expired' === $state) {
            $title = __('This confirmation link has expired', 'gps-courses');
            /* translators: %d: days */
            $text  = sprintf(__('Confirmation links work for %d days. Sign up again on the topic page and we will send you a new one.', 'gps-courses'), self::CONFIRM_DAYS);
        } else {
            $title = __('This link is not valid', 'gps-courses');
            $text  = __('The unsubscribe link is incomplete or has expired. Copy the whole link from the email, or change your email preferences in My Account › Account details.', 'gps-courses');
        }
        $account = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('myaccount') : home_url('/');
        ?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html($title . ' · ' . $name); ?></title>
<style>
body{margin:0;background:#f2f3f5;font-family:Montserrat,"Segoe UI",system-ui,-apple-system,sans-serif;color:#1b2436;line-height:1.6}
main{max-width:520px;margin:48px auto;padding:0 16px}
.card{background:#fff;border-radius:14px;box-shadow:0 1px 0 #dde3ec,0 18px 40px -24px rgba(18,38,74,.45);overflow:hidden}
.head{background:#193463;color:#fff;padding:22px 24px;border-bottom:4px solid #DDC89D}
h1{margin:0;font-size:22px;line-height:1.3}
.body{padding:24px}
p{margin:0 0 16px;font-size:16px}
a.btn,button.btn{display:inline-flex;border:0;font:inherit;cursor:pointer;align-items:center;min-height:46px;padding:0 20px;border-radius:8px;background:#193463;color:#fff;font-weight:700;text-decoration:none}
a.btn:focus-visible,button.btn:focus-visible{outline:3px solid rgba(11,82,172,.45);outline-offset:2px}
.muted{font-size:14px;color:#5b6880}
</style>
</head>
<body>
<main>
    <div class="card">
        <div class="head"><h1><?php echo esc_html($title); ?></h1></div>
        <div class="body">
            <p><?php echo esc_html($text); ?></p>
            <?php if ('confirm' === $state) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::UNSUB); ?>">
                    <input type="hidden" name="e" value="<?php echo esc_attr($email); ?>">
                    <input type="hidden" name="t" value="<?php echo esc_attr($token); ?>">
                    <p><button type="submit" class="btn"><?php esc_html_e('Unsubscribe', 'gps-courses'); ?></button></p>
                </form>
            <?php elseif ('done' === $state) : ?>
                <p class="muted"><?php esc_html_e('Changed your mind? Sign up again on any topic page, or tick "Email me when there are new courses and seminars on my topics" in Account details.', 'gps-courses'); ?></p>
            <?php endif; ?>
            <?php if ('confirm' !== $state) : ?>
                <p><a class="btn" href="<?php echo esc_url($ok || 'expired' === $state ? home_url('/') : $account); ?>"><?php echo $ok || 'expired' === $state ? esc_html($name) : esc_html__('Go to My Account', 'gps-courses'); ?></a></p>
            <?php endif; ?>
        </div>
    </div>
</main>
</body>
</html><?php
    }

    /* ============================================================
     * Front-end form (topic pages)
     * ============================================================ */

    /** Topics a topic page signs people up for (the topics whose page it is). */
    public static function page_topics($page_id) {
        return Audience_Topics::topics_for_page((int) $page_id);
    }

    public static function enqueue_assets() {
        if (!class_exists(__NAMESPACE__ . '\\Topic_Pages') || '' === Topic_Pages::context() || !self::ready()) {
            return;
        }
        if (!self::page_topics((int) get_queried_object_id())) {
            return;
        }
        $js = GPSC_PATH . 'assets/js/gps-topic-signup.js';
        wp_enqueue_script('gps-topic-signup', GPSC_URL . 'assets/js/gps-topic-signup.js', [], file_exists($js) ? (string) filemtime($js) : GPSC_VERSION, true);
        wp_localize_script('gps-topic-signup', 'gpsTopicSignup', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'i18n'    => [
                'email'   => __('Enter a valid email address.', 'gps-courses'),
                'sending' => __('Sending…', 'gps-courses'),
                'error'   => __('Something went wrong. Please try again.', 'gps-courses'),
            ],
        ]);
    }

    /** "and"-joined list. */
    protected static function and_list(array $items) {
        $items = array_values(array_filter($items, 'strlen'));
        if (count($items) < 2) {
            return implode('', $items);
        }
        $last = array_pop($items);
        /* translators: 1: comma-separated items, 2: last item */
        return sprintf(__('%1$s and %2$s', 'gps-courses'), implode(', ', $items), $last);
    }

    /**
     * The sign-up section for a topic page ('' when the page has no topics).
     *
     * @param int    $page_id
     * @param string $subject what the page is about ("hands-on PRF training")
     */
    public static function render_section($page_id, $subject = '') {
        $topics = self::page_topics($page_id);
        if (!$topics || !self::ready()) {
            return '';
        }
        $names = wp_list_pluck($topics, 'name');
        $user  = is_user_logged_in() ? wp_get_current_user() : null;
        $mine  = $user ? self::topics_of($user->user_email) : [];
        $done  = $user && !array_diff(array_keys($topics), array_merge($mine, Audience_Topics::user_topics($user->ID))) && !self::is_unsubscribed($user->user_email) && ($mine || Audience_Topics::has_consent($user->ID));
        $roles = Audience_Topics::role_names();
        $uid   = 'gps-topic-notify';
        $flag  = isset($_GET['gps_notify']) ? sanitize_key(wp_unslash($_GET['gps_notify'])) : '';
        if ('ok' === $flag) {
            $done = true;
        }
        $check = 'check' === $flag; // no-JS guest sign-up: waiting for the confirmation
        $about = '' !== $subject ? $subject : self::and_list($names);

        ob_start();
        ?>
        <section class="gps-topic__notify" id="<?php echo esc_attr($uid); ?>" aria-labelledby="<?php echo esc_attr($uid); ?>-h">
            <div class="gps-topic__notify-text">
                <h2 id="<?php echo esc_attr($uid); ?>-h" class="gps-catalog__h2"><?php esc_html_e('Be the first to know', 'gps-courses'); ?></h2>
                <p><?php
                    /* translators: %s: topics, e.g. "Implant placement and Guided surgery" */
                    echo esc_html(sprintf(__('We\'ll email you when we publish new courses on %s. No other emails.', 'gps-courses'), self::and_list($names)));
                ?></p>
            </div>
            <form class="gps-tsign" method="post" action="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" novalidate>
                <input type="hidden" name="action" value="gpsc_topic_signup">
                <input type="hidden" name="page_id" value="<?php echo (int) $page_id; ?>">
                <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce(self::NONCE)); ?>">
                <div class="gps-tsign__fields"<?php echo $done || $check ? ' hidden' : ''; ?>>
                    <?php if ($user) : ?>
                        <p class="gps-tsign__who"><?php
                            /* translators: %s: email address */
                            echo esc_html(sprintf(__('We\'ll write to %s.', 'gps-courses'), $user->user_email));
                        ?></p>
                    <?php else : ?>
                        <div class="gps-tsign__field">
                            <label for="<?php echo esc_attr($uid); ?>-first"><?php esc_html_e('First name', 'gps-courses'); ?></label>
                            <input type="text" id="<?php echo esc_attr($uid); ?>-first" name="first_name" autocomplete="given-name" maxlength="100">
                        </div>
                        <div class="gps-tsign__field">
                            <label for="<?php echo esc_attr($uid); ?>-email"><?php esc_html_e('Email', 'gps-courses'); ?></label>
                            <input type="email" id="<?php echo esc_attr($uid); ?>-email" name="email" autocomplete="email" required aria-required="true" inputmode="email">
                        </div>
                        <div class="gps-tsign__field">
                            <label for="<?php echo esc_attr($uid); ?>-role"><?php esc_html_e('Your role', 'gps-courses'); ?> <span class="gps-tsign__opt"><?php esc_html_e('(optional)', 'gps-courses'); ?></span></label>
                            <select id="<?php echo esc_attr($uid); ?>-role" name="role">
                                <option value=""><?php esc_html_e('Select your role', 'gps-courses'); ?></option>
                                <?php foreach ($roles as $rid => $rname) : ?>
                                    <option value="<?php echo esc_attr($rid); ?>"><?php echo esc_html($rname); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <?php if (!$user || !Audience_Topics::has_consent($user->ID)) : ?>
                        <label class="gps-tsign__check">
                            <input type="checkbox" name="marketing" value="1">
                            <span><?php esc_html_e('Also tell me about other GPS courses and monthly seminars', 'gps-courses'); ?></span>
                        </label>
                    <?php endif; ?>
                    <div class="gps-hp" aria-hidden="true">
                        <label for="<?php echo esc_attr($uid); ?>-website"><?php esc_html_e('Leave this field empty', 'gps-courses'); ?></label>
                        <input type="text" id="<?php echo esc_attr($uid); ?>-website" name="website" value="" tabindex="-1" autocomplete="off">
                    </div>
                    <button type="submit" class="gps-tsign__btn"><?php
                        echo $user
                            /* translators: %s: what the topic page is about */
                            ? esc_html(sprintf(__('Notify me about %s', 'gps-courses'), $about))
                            : esc_html__('Notify me', 'gps-courses');
                    ?></button>
                    <p class="gps-tsign__fine"><?php esc_html_e('One click unsubscribes.', 'gps-courses'); ?>
                        <?php $privacy = get_privacy_policy_url() ?: (function_exists('wc_terms_and_conditions_page_id') && wc_terms_and_conditions_page_id() ? get_permalink(wc_terms_and_conditions_page_id()) : ''); ?>
                        <?php if ($privacy) : ?><a href="<?php echo esc_url($privacy); ?>"><?php esc_html_e('Privacy Policy', 'gps-courses'); ?></a><?php endif; ?>
                    </p>
                </div>
                <div class="gps-tsign__msg<?php echo $done || $check ? ' is-ok' : ('error' === $flag ? ' is-error' : ''); ?>" role="status" aria-live="polite"<?php echo $done || $check || 'error' === $flag ? '' : ' hidden'; ?>><?php
                    if ($check) {
                        esc_html_e('Check your inbox to confirm.', 'gps-courses');
                    } elseif ($done) {
                        esc_html_e('You\'re on the list. We\'ll email you when new dates are published.', 'gps-courses');
                    } elseif ('error' === $flag) {
                        esc_html_e('We could not sign you up. Please try again.', 'gps-courses');
                    }
                ?></div>
            </form>
        </section>
        <?php
        return ob_get_clean();
    }

    /** admin-ajax: the topic page form. */
    public static function ajax_signup() {
        nocache_headers();
        $nonce = isset($_POST['nonce']) && is_scalar($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
        if (!wp_verify_nonce($nonce, self::NONCE)) {
            self::respond(false, __('Your session expired. Please try again.', 'gps-courses'), 'bad_nonce');
        }
        $ok_message = __('Thank you! We\'ll email you when new dates are published.', 'gps-courses');
        // Honeypot: pretend it worked, store nothing
        if (!empty($_POST['website'])) {
            self::respond(true, $ok_message);
        }

        $page_id = isset($_POST['page_id']) ? absint($_POST['page_id']) : 0;
        $topics  = $page_id && 'publish' === get_post_status($page_id) ? self::page_topics($page_id) : [];
        if (!$topics || !self::ready()) {
            self::respond(false, __('This sign-up is not available. Please try again later.', 'gps-courses'), 'no_topics');
        }

        $user = is_user_logged_in() ? wp_get_current_user() : null;
        if ($user) {
            $email = strtolower($user->user_email); // never a posted address for a logged-in person
            $first = (string) $user->first_name;
        } else {
            $email = isset($_POST['email']) && is_scalar($_POST['email']) ? strtolower(sanitize_email(wp_unslash($_POST['email']))) : '';
            $first = isset($_POST['first_name']) && is_scalar($_POST['first_name']) ? sanitize_text_field(wp_unslash($_POST['first_name'])) : '';
        }
        if (!$email || !is_email($email)) {
            self::respond(false, __('Please enter a valid email address.', 'gps-courses'), 'invalid_email');
        }
        $role      = isset($_POST['role']) && is_scalar($_POST['role']) ? Audience_Topics::role_id_from(wp_unslash($_POST['role'])) : '';
        $role      = '' !== $role && isset(Audience_Topics::active_roles()[$role]) ? $role : '';
        $marketing = !empty($_POST['marketing']);

        // Abuse guard: 5 sign-ups per email and 20 per IP per hour
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $limits = [];
        foreach (['e' => [$email, 5], 'i' => [$ip, 20]] as $kind => $who) {
            if ('' === $who[0]) {
                continue;
            }
            $key  = 'gpsc_ts_' . $kind . '_' . md5($who[0] . '|' . (int) floor(time() / HOUR_IN_SECONDS));
            $hits = (int) get_transient($key);
            if ($hits >= $who[1]) {
                self::respond(false, __('Too many requests. Please try again later.', 'gps-courses'), 'rate_limited');
            }
            $limits[$key] = $hits;
        }

        $ids = array_keys($topics);
        foreach ($limits as $key => $hits) {
            set_transient($key, $hits + 1, HOUR_IN_SECONDS);
        }

        if (!$user) {
            // Double opt-in: pending until the link in the email is clicked
            $token = self::pending_token($email) ?: wp_generate_password(32, false);
            $n = self::add($ids, $email, [
                'first_name' => $first,
                'role_id'    => $role,
                'marketing'  => $marketing,
                'status'     => 'pending',
                'token'      => $token,
            ]);
            if (!$n) {
                // Nothing changed (already confirmed): same answer, no email. Never reveal who is subscribed.
                self::respond(true, __('Check your inbox to confirm.', 'gps-courses'), '', 'check');
            }
            // One confirmation email per address every 10 minutes (the token stays the same)
            $throttle = 'gpsc_ts_c_' . md5($email);
            if (!get_transient($throttle)) {
                set_transient($throttle, 1, 10 * MINUTE_IN_SECONDS);
                $parts = self::confirm_email_parts($email, $first, $ids, $token);
                $parts['opts']['force'] = true;
                Emails::send_parts(self::EMAIL_KEY, $parts);
            }
            self::respond(true, __('Check your inbox to confirm.', 'gps-courses'), '', 'check');
        }

        $old = self::topics_of($email);
        self::add($ids, $email, [
            'first_name' => $first,
            'user_id'    => (int) $user->ID,
            'role_id'    => $role ?: Audience_Topics::user_role($user->ID),
            'marketing'  => $marketing,
        ]);

        if ($user) {
            // The topics join the profile; a role only when none is on file
            Audience_Topics::save_user_profile(
                $user->ID,
                array_values(array_unique(array_merge(Audience_Topics::user_topics($user->ID), $ids))),
                ('' !== $role && '' === Audience_Topics::user_role($user->ID)) ? $role : null,
                $marketing ? true : null,
                'signup'
            );
        }
        self::respond(true, $ok_message);
    }

    /** JSON for the script; without JavaScript, back to the topic page with a flag. */
    protected static function respond($ok, $message, $code = '', $flag = '') {
        if (!empty($_POST['ajax'])) {
            if ($ok) {
                wp_send_json_success(['message' => $message]);
            }
            wp_send_json_error(['message' => $message, 'code' => $code]);
        }
        $page = isset($_POST['page_id']) ? absint($_POST['page_id']) : 0;
        $back = $page ? get_permalink($page) : '';
        $back = $back ?: (wp_get_referer() ?: home_url('/'));
        wp_safe_redirect(add_query_arg('gps_notify', $flag ?: ($ok ? 'ok' : 'error'), $back) . '#gps-topic-notify');
        exit;
    }
}
