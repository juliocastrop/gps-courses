<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Reports › Audience (gps-reports&view=audience) and the "audience" export.
 *
 * One row per lower-cased email, merging WordPress accounts, buyers and
 * attendees (paid, non-test orders), waitlists and "next dates" lists, topic
 * sign-ups and GIA chats that left an email. Emails matching the test order
 * patterns (Settings › Test orders) are left out.
 *
 * A person gets a topic from four sources (bit flags in people()):
 *   told   (1)  picked at registration / Account details (user meta gps_topics)
 *   bought (2)  topics of every course or seminar they paid for or attend
 *   asked  (4)  waitlist / "next dates" rows and topic sign-ups
 *   gia    (8)  courses and products GIA talked about in a chat with their email
 *
 * "Can email" for a topic = marketing consent (account, or "also tell me
 * about other GPS news" on a sign-up) or an active sign-up for that topic,
 * minus unsubscribes and the GIA suppression list.
 *
 * The aggregation lives in one option (gps_audience_cache, not autoloaded;
 * packed, and split over gps_audience_cache_1..n when large) with its signature inside: the audience generation (Audience_Topics::bump),
 * the report generation and the plugin version. Out of date (or older than
 * 10 minutes) = stale. The report and the AJAX calls rebuild a stale list on
 * the spot; page loads that only need a rough count (course editor,
 * Settings) take the stale list and queue a rebuild in a cron request.
 */
class Audience_Report {

    const TOLD   = 1;
    const BOUGHT = 2;
    const ASKED  = 4;
    const GIA    = 8;

    const PER_PAGE = 50;

    const CACHE = 'gps_audience_cache';
    const TTL   = 600;
    const CRON  = 'gpsc_audience_rebuild';

    /** Bump when the cached person format changes: old caches rebuild at once. */
    const CACHE_SCHEMA = 2;

    /** Staff roles: never covered by the opt-out model. */
    const STAFF_ROLES = ['administrator', 'editor', 'shop_manager', 'author'];

    public static function init() {
        add_action(self::CRON, [__CLASS__, 'rebuild_cron']);
    }

    /** @var array|null per request */
    protected static $people = null;

    public static function source_labels() {
        return [
            'told'   => [self::TOLD, __('Told us', 'gps-courses')],
            'bought' => [self::BOUGHT, __('Bought', 'gps-courses')],
            'asked'  => [self::ASKED, __('Asked for dates', 'gps-courses')],
            'gia'    => [self::GIA, __('Asked GIA', 'gps-courses')],
        ];
    }

    /* ============================================================
     * Aggregation
     * ============================================================ */

    /**
     * Everyone, keyed by lower-cased email.
     *
     * @return array<string,array{email:string,name:string,phone:string,user_id:int,role:string,topics:array<string,int>,consent:string,signups:array<string,bool>,signup_marketing:string,unsub:bool,suppressed:bool,taken:int[],last:string}>
     */
    public static function people($stale = false, $never_build = false) {
        if (null !== self::$people) {
            return self::$people;
        }
        $hit = self::read_cache();
        if ($hit) {
            if ($hit['sig'] === self::signature() && (int) $hit['built'] >= time() - self::TTL) {
                return self::$people = $hit['people'];
            }
            if ($stale || $never_build || self::save_failed()) {
                if (!wp_next_scheduled(self::CRON)) {
                    wp_schedule_single_event(time(), self::CRON);
                }
                return self::$people = $hit['people'];
            }
        } elseif ($never_build) {
            // No list yet: a send batch never builds it inline
            if (!wp_next_scheduled(self::CRON)) {
                wp_schedule_single_event(time(), self::CRON);
            }
            return [];
        }
        return self::$people = self::rebuild();
    }

    /** What the cached list depends on. */
    protected static function signature() {
        $gen = class_exists(__NAMESPACE__ . '\\Report_Data') ? (int) get_option(Report_Data::GEN_OPT, 1) : 0;
        return Audience_Topics::gen() . '|' . $gen . '|' . GPSC_VERSION . '|s' . self::CACHE_SCHEMA;
    }

    /** Build the list now and store it (compact; chunked when large). */
    public static function rebuild() {
        $sig    = self::signature();
        $people = self::build();
        if (!self::save_failed()) {
            self::write_cache($sig, $people);
        }
        return $people;
    }

    public static function rebuild_cron() {
        self::$people = null;
        $hit = self::read_cache();
        if ($hit && $hit['sig'] === self::signature() && (int) $hit['built'] >= time() - self::TTL) {
            return; // someone rebuilt it already
        }
        self::rebuild();
    }

    /* ------------------------------------------------------------
     * Cache storage: one index option (gps_audience_cache) holding the
     * signature, the build time and either the packed list or the number of
     * chunks (gps_audience_cache_1..n). Nothing is autoloaded. A person is a
     * short positional array; course names are never stored (only IDs).
     * ---------------------------------------------------------- */

    const CHUNK_BYTES = 900000;

    /** One person → [name, phone, user id, role, topics, consent, signups, signup marketing, flags, taken, last]. */
    protected static function pack(array $p) {
        return [
            $p['name'], $p['phone'], (int) $p['user_id'], $p['role'], $p['topics'], $p['consent'],
            array_keys($p['signups']), $p['signup_marketing'],
            ($p['unsub'] ? 1 : 0) | ($p['suppressed'] ? 2 : 0) | (!empty($p['optout']) ? 4 : 0) | (!empty($p['buyer']) ? 8 : 0) | (!empty($p['staff']) ? 16 : 0), $p['taken'], $p['last'],
        ];
    }

    protected static function unpack_person($email, array $c) {
        return [
            'email' => (string) $email, 'name' => (string) $c[0], 'phone' => (string) $c[1], 'user_id' => (int) $c[2],
            'role' => (string) $c[3], 'topics' => (array) $c[4], 'consent' => (string) $c[5],
            'signups' => array_fill_keys((array) $c[6], true), 'signup_marketing' => (string) $c[7],
            'unsub' => (bool) ((int) $c[8] & 1), 'suppressed' => (bool) ((int) $c[8] & 2),
            'optout' => (bool) ((int) $c[8] & 4), 'buyer' => (bool) ((int) $c[8] & 8), 'staff' => (bool) ((int) $c[8] & 16),
            'taken' => array_map('intval', (array) $c[9]), 'last' => (string) $c[10],
        ];
    }

    /** @return array{sig:string,built:int,people:array}|null */
    protected static function read_cache() {
        $index = get_option(self::CACHE, null);
        if (!is_array($index) || !isset($index['sig'], $index['built'])) {
            return null;
        }
        if (isset($index['p']) && is_array($index['p'])) {
            $packed = $index['p'];
        } else {
            $packed = [];
            for ($i = 1; $i <= (int) (isset($index['chunks']) ? $index['chunks'] : 0); $i++) {
                $chunk = get_option(self::CACHE . '_' . $i, null);
                if (!is_array($chunk)) {
                    return null; // incomplete: rebuild
                }
                $packed += $chunk;
            }
        }
        $people = [];
        foreach ($packed as $email => $c) {
            if (is_array($c) && count($c) >= 11) {
                $people[(string) $email] = self::unpack_person($email, $c);
            }
        }
        return ['sig' => (string) $index['sig'], 'built' => (int) $index['built'], 'people' => $people];
    }

    protected static function write_cache($sig, array $people) {
        $packed = [];
        foreach ($people as $email => $p) {
            $packed[$email] = self::pack($p);
        }
        $old    = get_option(self::CACHE, null);
        $old_n  = is_array($old) && isset($old['chunks']) ? (int) $old['chunks'] : 0;
        $size   = strlen(serialize($packed));
        $chunks = [];
        if ($size > self::CHUNK_BYTES) {
            $per    = max(100, (int) floor(count($packed) * self::CHUNK_BYTES / $size));
            $chunks = array_chunk($packed, $per, true);
        }
        $ok = true;
        foreach ($chunks as $i => $chunk) {
            $name = self::CACHE . '_' . ($i + 1);
            update_option($name, $chunk, false);
            $ok = $ok && is_array(get_option($name, null));
        }
        $index = ['sig' => $sig, 'built' => time()] + ($chunks ? ['chunks' => count($chunks)] : ['p' => $packed]);
        update_option(self::CACHE, $index, false);
        $stored = get_option(self::CACHE, null);
        $ok = $ok && is_array($stored) && isset($stored['sig']) && $stored['sig'] === $sig;
        for ($i = count($chunks) + 1; $i <= $old_n; $i++) {
            delete_option(self::CACHE . '_' . $i);
        }
        if (!$ok) {
            // Don't rebuild on every request because the save fails: hold for 10 minutes, log once
            set_transient('gpsc_aud_cache_failed', 1, self::TTL);
            error_log(sprintf('GPS Courses: the audience list (%d people, %d bytes) could not be stored; it is rebuilt at most every 10 minutes.', count($people), $size));
        }
    }

    protected static function save_failed() {
        return (bool) get_transient('gpsc_aud_cache_failed');
    }

    protected static function build() {
        global $wpdb;
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
        $people = [];
        $test   = function ($email) {
            return class_exists(__NAMESPACE__ . '\\Test_Orders') && Test_Orders::email_matches($email);
        };
        // Add / refresh a person; returns the key or '' (invalid or test address)
        $touch = function ($email, $name = '', $date = '') use (&$people, $test) {
            $email = strtolower(trim((string) $email));
            if ('' === $email || !is_email($email) || $test($email)) {
                return '';
            }
            if (!isset($people[$email])) {
                $people[$email] = [
                    'email' => $email, 'name' => '', 'phone' => '', 'user_id' => 0, 'role' => '',
                    'topics' => [], 'consent' => '', 'signups' => [], 'signup_marketing' => '',
                    'unsub' => false, 'suppressed' => false, 'optout' => false, 'buyer' => false, 'staff' => false, 'taken' => [], 'last' => '',
                ];
            }
            $name = trim(html_entity_decode((string) $name, ENT_QUOTES, 'UTF-8'));
            if ('' === $people[$email]['name'] && '' !== $name && false === strpos($name, '@')) {
                $people[$email]['name'] = $name;
            }
            if ('' !== (string) $date && (string) $date > $people[$email]['last']) {
                $people[$email]['last'] = (string) $date;
            }
            return $email;
        };
        $topics_of = function ($post_id) {
            static $memo = [];
            $post_id = (int) $post_id;
            if (!isset($memo[$post_id])) {
                $memo[$post_id] = $post_id ? Audience_Topics::course_topics($post_id) : [];
            }
            return $memo[$post_id];
        };
        $give = function ($key, array $tids, $bit) use (&$people) {
            if ('' === $key) {
                return;
            }
            if (self::BOUGHT === $bit) {
                $people[$key]['buyer'] = true; // paid (non-test) course or seminar, whatever its topics
            }
            foreach ($tids as $tid) {
                $people[$key]['topics'][$tid] = (isset($people[$key]['topics'][$tid]) ? $people[$key]['topics'][$tid] : 0) | $bit;
            }
        };
        $took = function ($key, $post_id) use (&$people) {
            if ('' !== $key && $post_id && !in_array((int) $post_id, $people[$key]['taken'], true)) {
                $people[$key]['taken'][] = (int) $post_id;
            }
        };

        // 1. Accounts
        $meta = [];
        $keys = [Audience_Topics::META_TOPICS, Audience_Topics::META_ROLE, Audience_Topics::META_PROFESSION, Audience_Topics::META_INTERESTS,
                 Audience_Topics::META_CONSENT, Audience_Topics::META_OPTOUT, 'billing_phone', 'first_name', 'last_name', $wpdb->prefix . 'capabilities'];
        $in   = implode(',', array_fill(0, count($keys), '%s'));
        foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key IN ($in)", $keys)) as $m) {
            $meta[(int) $m->user_id][$m->meta_key] = $m->meta_value;
        }
        $user_email = [];
        foreach ((array) $wpdb->get_results("SELECT ID, user_email, display_name, user_registered FROM {$wpdb->users}") as $u) {
            $uid = (int) $u->ID;
            $m   = isset($meta[$uid]) ? $meta[$uid] : [];
            $user_email[$uid] = strtolower((string) $u->user_email);
            $name = trim((isset($m['first_name']) ? $m['first_name'] : '') . ' ' . (isset($m['last_name']) ? $m['last_name'] : '')) ?: (string) $u->display_name;
            $key  = $touch($u->user_email, $name, (string) $u->user_registered);
            if ('' === $key) {
                continue;
            }
            $p = &$people[$key];
            $p['user_id'] = $uid;
            $p['phone']   = isset($m['billing_phone']) ? (string) $m['billing_phone'] : '';
            $p['consent'] = isset($m[Audience_Topics::META_CONSENT]) ? (string) $m[Audience_Topics::META_CONSENT] : '';
            $p['optout']  = isset($m[Audience_Topics::META_OPTOUT]) && '' !== (string) $m[Audience_Topics::META_OPTOUT];
            $caps         = isset($m[$wpdb->prefix . 'capabilities']) ? maybe_unserialize($m[$wpdb->prefix . 'capabilities']) : [];
            $p['staff']   = is_array($caps) && (bool) array_intersect(self::STAFF_ROLES, array_keys(array_filter($caps)));
            if (isset($m[Audience_Topics::META_TOPICS])) {
                $told = Audience_Topics::topic_ids_from((array) maybe_unserialize($m[Audience_Topics::META_TOPICS]));
            } else {
                $told = Audience_Topics::topic_ids_from((array) maybe_unserialize(isset($m[Audience_Topics::META_INTERESTS]) ? $m[Audience_Topics::META_INTERESTS] : []));
            }
            $role = isset($m[Audience_Topics::META_ROLE]) && '' !== (string) $m[Audience_Topics::META_ROLE]
                ? Audience_Topics::resolve_role($m[Audience_Topics::META_ROLE])
                : (isset($m[Audience_Topics::META_PROFESSION]) ? Audience_Topics::role_id_from($m[Audience_Topics::META_PROFESSION]) : '');
            $p['role'] = $role;
            unset($p);
            $give($key, $told, self::TOLD);
        }

        // 2. Buyers (paid, non-test GPS orders)
        $test_orders = [];
        if (class_exists(__NAMESPACE__ . '\\Report_Data')) {
            foreach (Report_Data::orders() as $o) {
                if (!empty($o['test'])) {
                    $test_orders[(int) $o['id']] = true;
                }
                if (!Report_Data::is_paid($o)) {
                    continue;
                }
                $key = $touch($o['email'], $o['name'], $o['date']);
                if ('' === $key) {
                    continue;
                }
                if ('' === $people[$key]['phone'] && '' !== $o['phone']) {
                    $people[$key]['phone'] = (string) $o['phone'];
                }
                foreach ($o['lines'] as $l) {
                    if ($l['refunded'] >= $l['total'] && $l['total'] > 0) {
                        continue; // refunded line
                    }
                    $post = (int) $l['master'];
                    $give($key, $topics_of($post), self::BOUGHT);
                    $took($key, $post);
                }
            }

            // 3. Attendees of course tickets (valid tickets of paid orders, or tickets added by hand)
            foreach (Report_Data::tickets() as $t) {
                if ('cancelled' === $t->status) {
                    continue;
                }
                if ((int) $t->order_id > 0) {
                    $o = Report_Data::ticket_order($t);
                    if (!$o || !Report_Data::is_paid($o)) {
                        continue;
                    }
                }
                $key  = $touch($t->attendee_email, $t->attendee_name, $t->created_at);
                $post = Editions::of((int) $t->event_id) ?: (int) $t->event_id;
                $give($key, $topics_of($post), self::BOUGHT);
                $took($key, $post);
            }
        }

        // 4. Seminar students and single-session tickets
        $tbl = $wpdb->prefix . 'gps_seminar_registrations';
        if (Audience_Topics::table_exists($tbl)) {
            // registration_date (as Report_Exports reads it); registered_at only where that column exists
            $has_date = (bool) $wpdb->get_results("SHOW COLUMNS FROM $tbl LIKE 'registration_date'");
            $has_at   = (bool) $wpdb->get_results("SHOW COLUMNS FROM $tbl LIKE 'registered_at'");
            $when     = $has_date && $has_at ? 'COALESCE(registration_date, registered_at)' : ($has_date ? 'registration_date' : ($has_at ? 'registered_at' : "''"));
            foreach ((array) $wpdb->get_results("SELECT user_id, seminar_id, order_id, $when AS reg_date FROM $tbl WHERE status <> 'cancelled'") as $r) {
                if (isset($test_orders[(int) $r->order_id]) || !isset($user_email[(int) $r->user_id])) {
                    continue;
                }
                $key = $touch($user_email[(int) $r->user_id], '', (string) $r->reg_date);
                $give($key, $topics_of((int) $r->seminar_id), self::BOUGHT);
                $took($key, (int) $r->seminar_id);
            }
        }
        $tbl = $wpdb->prefix . 'gps_session_tickets';
        if (Audience_Topics::table_exists($tbl)) {
            foreach ((array) $wpdb->get_results("SELECT user_id, seminar_id, order_id, attendee_email, attendee_name, created_at FROM $tbl WHERE status <> 'cancelled'") as $r) {
                if (isset($test_orders[(int) $r->order_id])) {
                    continue;
                }
                $email = (string) $r->attendee_email ?: (isset($user_email[(int) $r->user_id]) ? $user_email[(int) $r->user_id] : '');
                $key   = $touch($email, $r->attendee_name, $r->created_at);
                $give($key, $topics_of((int) $r->seminar_id), self::BOUGHT);
                $took($key, (int) $r->seminar_id);
            }
        }

        // 5. Waitlists and "next dates" lists
        $tbl = $wpdb->prefix . 'gps_waitlist';
        if (Audience_Topics::table_exists($tbl)) {
            foreach ((array) $wpdb->get_results("SELECT email, first_name, last_name, phone, event_id, created_at FROM $tbl WHERE status <> 'removed'") as $r) {
                $key = $touch($r->email, trim($r->first_name . ' ' . $r->last_name), $r->created_at);
                if ('' !== $key && '' === $people[$key]['phone'] && '' !== (string) $r->phone) {
                    $people[$key]['phone'] = (string) $r->phone;
                }
                $give($key, $topics_of((int) $r->event_id), self::ASKED);
            }
        }
        $tbl = $wpdb->prefix . 'gps_seminar_waitlist';
        if (Audience_Topics::table_exists($tbl)) {
            foreach ((array) $wpdb->get_results("SELECT email, first_name, last_name, phone, seminar_id, created_at FROM $tbl WHERE status <> 'cancelled'") as $r) {
                $key = $touch($r->email, trim($r->first_name . ' ' . $r->last_name), $r->created_at);
                if ('' !== $key && '' === $people[$key]['phone'] && '' !== (string) $r->phone) {
                    $people[$key]['phone'] = (string) $r->phone;
                }
                $give($key, $topics_of((int) $r->seminar_id), self::ASKED);
            }
        }

        // 6. Topic sign-ups (and the "no more announcements" marks)
        if (Audience_Signup::ready()) {
            foreach ((array) $wpdb->get_results("SELECT topic_id, email, first_name, role_id, marketing, status, created_at FROM " . Audience_Signup::table()) as $r) {
                if (Audience_Signup::ALL === $r->topic_id) {
                    $key = $touch($r->email);
                    if ('' !== $key && 'unsubscribed' === $r->status) {
                        $people[$key]['unsub'] = true;
                    }
                    continue;
                }
                if ('active' !== $r->status) {
                    continue;
                }
                $tid = Audience_Topics::resolve_topic($r->topic_id);
                $key = $touch($r->email, $r->first_name, $r->created_at);
                if ('' === $key || '' === $tid) {
                    continue;
                }
                $give($key, [$tid], self::ASKED);
                $people[$key]['signups'][$tid] = true;
                if ((int) $r->marketing && ('' === $people[$key]['signup_marketing'] || $r->created_at < $people[$key]['signup_marketing'])) {
                    $people[$key]['signup_marketing'] = (string) $r->created_at;
                }
                if ('' === $people[$key]['role'] && '' !== (string) $r->role_id) {
                    $people[$key]['role'] = Audience_Topics::resolve_role($r->role_id);
                }
            }
        }

        // 7. GIA chats with an email (read-only, gps-cart-recovery's table)
        self::add_gia($touch, $give, $topics_of);

        // Unsubscribed while the sign-ups table was missing
        foreach (Audience_Signup::fallback_set() as $email => $on) {
            if (isset($people[$email])) {
                $people[$email]['unsub'] = true;
            }
        }

        // Suppressions (GIA plugin)
        foreach (Audience_Signup::suppressed_set() as $email => $on) {
            if (isset($people[$email])) {
                $people[$email]['suppressed'] = true;
            }
        }
        return $people;
    }

    /** GIA: product IDs and course titles of each chat → courses / seminars → topics. */
    protected static function add_gia(callable $touch, callable $give, callable $topics_of) {
        global $wpdb;
        $table = $wpdb->prefix . 'wcrp_chat_sessions';
        if (!Audience_Topics::table_exists($table)) {
            return;
        }
        $has_test = (bool) $wpdb->get_results("SHOW COLUMNS FROM $table LIKE 'is_test'");
        $has_name = (bool) $wpdb->get_results("SHOW COLUMNS FROM $table LIKE 'visitor_name'");
        $rows = $wpdb->get_results(
            "SELECT email, product_ids, courses_mentioned, started_at" . ($has_name ? ', visitor_name' : '') . "
             FROM $table WHERE email IS NOT NULL AND email <> ''" . ($has_test ? ' AND is_test = 0' : '')
        );
        if (!$rows) {
            return;
        }
        // product → course / seminar
        $product_post = [];
        foreach ((array) $wpdb->get_results(
            "SELECT pm.post_id, pm.meta_key, pm.meta_value FROM {$wpdb->postmeta} pm
             JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'product'
             WHERE pm.meta_key IN ('_gps_event_id', '_gps_seminar_id') AND pm.meta_value <> ''"
        ) as $m) {
            $product_post[(int) $m->post_id] = (int) $m->meta_value;
        }
        // title → course / seminar
        $by_title = [];
        foreach ((array) $wpdb->get_results(
            "SELECT ID, post_type, post_title FROM {$wpdb->posts}
             WHERE post_type IN ('product', 'gps_event', 'gps_seminar') AND post_status = 'publish'"
        ) as $p) {
            $title = strtolower(trim(html_entity_decode((string) $p->post_title, ENT_QUOTES, 'UTF-8')));
            if ('' === $title) {
                continue;
            }
            if ('product' === $p->post_type) {
                if (isset($product_post[(int) $p->ID]) && !isset($by_title[$title])) {
                    $by_title[$title] = $product_post[(int) $p->ID];
                }
            } else {
                $by_title[$title] = (int) $p->ID;
            }
        }
        foreach ((array) $rows as $r) {
            $posts = [];
            $ids   = json_decode((string) $r->product_ids, true);
            foreach (is_array($ids) ? $ids : [] as $pid) {
                if (is_scalar($pid) && isset($product_post[(int) $pid])) {
                    $posts[] = $product_post[(int) $pid];
                }
            }
            $titles = json_decode((string) $r->courses_mentioned, true);
            foreach (is_array($titles) ? $titles : [] as $t) {
                $t = is_scalar($t) ? strtolower(trim(html_entity_decode((string) $t, ENT_QUOTES, 'UTF-8'))) : '';
                if ('' !== $t && isset($by_title[$t])) {
                    $posts[] = $by_title[$t];
                }
            }
            if (!$posts) {
                continue;
            }
            $key = $touch($r->email, $has_name ? (string) $r->visitor_name : '', (string) $r->started_at);
            foreach (array_unique($posts) as $post) {
                $post = Editions::of($post) ?: $post;
                $give($key, $topics_of($post), self::GIA);
            }
        }
    }

    /* ============================================================
     * Per-person questions
     * ============================================================ */

    /** Marketing consent date (account or sign-up "other GPS news"), '' = none. */
    public static function consent_date(array $p) {
        if ('' !== $p['consent']) {
            return $p['consent'];
        }
        return (string) $p['signup_marketing'];
    }

    /** Can this person be emailed about a topic (or about anything, $topic_id = '')? */
    public static function can_email(array $p, $topic_id = '') {
        if ($p['unsub'] || $p['suppressed']) {
            return false;
        }
        if ('' !== self::consent_date($p)) {
            return true;
        }
        if ('' === $topic_id ? (bool) $p['signups'] : !empty($p['signups'][$topic_id])) {
            return true;
        }
        return self::assumed($p);
    }

    /** Covered only by the opt-out model: an account holder or past buyer who never opted out. */
    public static function assumed(array $p) {
        return Audience_Topics::assume_customers() && empty($p['optout']) && empty($p['staff'])
            && (!empty($p['user_id']) || !empty($p['buyer']));
    }

    /** [label, tone] for the Email column. */
    public static function email_status(array $p, $topic_id = '') {
        if ($p['suppressed']) {
            return [__('Suppressed', 'gps-courses'), 'is-bad'];
        }
        if ($p['unsub']) {
            return [__('Unsubscribed', 'gps-courses'), 'is-bad'];
        }
        if ('' !== self::consent_date($p)) {
            return [__('Consent', 'gps-courses'), 'is-good'];
        }
        if ('' === $topic_id ? (bool) $p['signups'] : !empty($p['signups'][$topic_id])) {
            return [__('Topic sign-up', 'gps-courses'), 'is-good'];
        }
        if (self::assumed($p)) {
            return [__('Customer (opt-out)', 'gps-courses'), 'is-good'];
        }
        if (!empty($p['optout'])) {
            return [__('Opted out', 'gps-courses'), 'is-bad'];
        }
        return [__('No consent', 'gps-courses'), 'is-bad'];
    }

    /** Source names behind a set of bits. */
    public static function why($bits) {
        $out = [];
        foreach (self::source_labels() as $s) {
            if ((int) $bits & $s[0]) {
                $out[] = $s[1];
            }
        }
        return $out;
    }

    /* ============================================================
     * Figures
     * ============================================================ */

    public static function stats() {
        $people = self::people();
        $topics = Audience_Topics::active('reports');
        $roles  = Audience_Topics::roles();
        $dentist_roles = array_filter(Audience_Topics::active_roles(), function ($r) { return $r['dentist']; });

        $s = [
            'people'    => count($people),
            'with'      => 0,
            'can'       => 0,
            'no_role'   => 0,
            'topics'    => [],
            'roles'     => array_fill_keys(array_keys($roles), 0) + ['' => 0],
            'matrix'    => [],
        ];
        foreach ($topics as $tid => $t) {
            $s['topics'][$tid] = ['told' => 0, 'bought' => 0, 'asked' => 0, 'gia' => 0, 'people' => 0, 'can' => 0, 'picked' => 0];
            $s['matrix'][$tid] = array_fill_keys(array_keys($dentist_roles), 0);
        }
        foreach ($people as $p) {
            if ($p['topics']) {
                $s['with']++;
            }
            if (self::can_email($p)) {
                $s['can']++;
            }
            $role = isset($s['roles'][$p['role']]) ? $p['role'] : '';
            $s['roles'][$role]++;
            if ('' === $role) {
                $s['no_role']++;
            }
            foreach ($p['topics'] as $tid => $bits) {
                if (!isset($s['topics'][$tid])) {
                    continue;
                }
                $row = &$s['topics'][$tid];
                $row['people']++;
                foreach (self::source_labels() as $k => $src) {
                    if ($bits & $src[0]) {
                        $row[$k]++;
                    }
                }
                if (($bits & self::TOLD) || !empty($p['signups'][$tid])) {
                    $row['picked']++;
                }
                if (self::can_email($p, $tid)) {
                    $row['can']++;
                }
                unset($row);
                if (isset($s['matrix'][$tid][$role])) {
                    $s['matrix'][$tid][$role]++;
                }
            }
        }
        return $s;
    }

    /** People per topic who picked it (profile or sign-up): [topic id => n]. For Settings. */
    public static function picked_counts() {
        $out = [];
        foreach (self::people(true) as $p) {
            foreach ($p['topics'] as $tid => $bits) {
                if (($bits & self::TOLD) || !empty($p['signups'][$tid])) {
                    $out[$tid] = (isset($out[$tid]) ? $out[$tid] : 0) + 1;
                }
            }
        }
        return $out;
    }

    /** People per role: [role id => n]. */
    public static function role_counts() {
        $out = [];
        foreach (self::people(true) as $p) {
            if ('' !== $p['role']) {
                $out[$p['role']] = (isset($out[$p['role']]) ? $out[$p['role']] : 0) + 1;
            }
        }
        return $out;
    }

    /* ============================================================
     * Filters, list, export rows
     * ============================================================ */

    /** Audience filters from a request array (prefixed aud_*). */
    public static function filters_from(array $src) {
        $get = function ($k) use ($src) {
            return isset($src[$k]) && is_scalar($src[$k]) ? sanitize_text_field(wp_unslash($src[$k])) : '';
        };
        $topic  = sanitize_key($get('aud_topic'));
        $role   = sanitize_key($get('aud_role'));
        $source = sanitize_key($get('aud_source'));
        return [
            'topic'  => '' !== $topic && Audience_Topics::topic($topic) ? $topic : '',
            'role'   => ('none' === $role || ('' !== $role && Audience_Topics::role($role))) ? $role : '',
            'source' => isset(self::source_labels()[$source]) ? $source : '',
            'can'    => '' !== $get('aud_can'),
            'hide'   => '' !== $get('aud_hide'),
            'q'      => strtolower(trim($get('aud_q'))),
        ];
    }

    /** Filters as aud_* query arguments (empty ones dropped). */
    public static function filter_args(array $f) {
        return array_filter([
            'aud_topic'  => $f['topic'],
            'aud_role'   => $f['role'],
            'aud_source' => $f['source'],
            'aud_can'    => $f['can'] ? 1 : '',
            'aud_hide'   => $f['hide'] ? 1 : '',
            'aud_q'      => $f['q'],
        ], function ($v) { return '' !== $v && null !== $v; });
    }

    /** People matching the filters, latest activity first. */
    public static function filter(array $f) {
        $bit = '' !== $f['source'] ? self::source_labels()[$f['source']][0] : 0;
        $out = [];
        foreach (self::people() as $email => $p) {
            if ('' !== $f['topic']) {
                $bits = isset($p['topics'][$f['topic']]) ? (int) $p['topics'][$f['topic']] : 0;
                if (!$bits || ($bit && !($bits & $bit))) {
                    continue;
                }
                if ($f['hide'] && ($bits & self::BOUGHT)) {
                    continue;
                }
                if ($f['can'] && !self::can_email($p, $f['topic'])) {
                    continue;
                }
            } else {
                $all = 0;
                foreach ($p['topics'] as $b) {
                    $all |= (int) $b;
                }
                if ($bit && !($all & $bit)) {
                    continue;
                }
                if ($f['hide'] && $p['taken']) {
                    continue;
                }
                if ($f['can'] && !self::can_email($p)) {
                    continue;
                }
            }
            if ('none' === $f['role'] ? '' !== $p['role'] : ('' !== $f['role'] && $p['role'] !== $f['role'])) {
                continue;
            }
            if ('' !== $f['q'] && false === strpos($email . ' ' . strtolower($p['name']) . ' ' . $p['phone'], $f['q'])) {
                continue;
            }
            $out[] = $p;
        }
        usort($out, function ($a, $b) {
            return strcmp($b['last'], $a['last']);
        });
        return $out;
    }

    protected static function title($id) {
        return html_entity_decode(wp_strip_all_tags((string) get_the_title((int) $id)), ENT_QUOTES, 'UTF-8');
    }

    /** "Name (Told us, Bought); …" */
    public static function topics_text(array $p) {
        $parts = [];
        foreach (Audience_Topics::topics() as $tid => $t) {
            if (!empty($p['topics'][$tid])) {
                $parts[] = $t['name'] . ' (' . implode(', ', self::why($p['topics'][$tid])) . ')';
            }
        }
        return implode('; ', $parts);
    }

    /** Rows for Report_Exports (dataset "audience"). */
    public static function export_rows(array $f) {
        $rows = [];
        foreach (self::filter($f) as $p) {
            $tags = Audience_Topics::tags_for(array_keys($p['topics']), $p['role']);
            $signups = [];
            foreach (array_keys($p['signups']) as $tid) {
                $signups[] = Audience_Topics::topic_name($tid);
            }
            $taken = [];
            foreach ($p['taken'] as $id) {
                $taken[] = self::title($id);
            }
            $status = self::email_status($p, $f['topic']);
            $rows[] = [
                'name'          => $p['name'],
                'email'         => $p['email'],
                'phone'         => $p['phone'],
                'role'          => '' !== $p['role'] ? Audience_Topics::role_name($p['role']) : '',
                'topics'        => self::topics_text($p),
                'can_email'     => self::can_email($p, $f['topic']),
                'email_status'  => $status[0],
                'consent'       => self::consent_date($p),
                'signups'       => implode('; ', array_filter($signups)),
                'courses_taken' => implode('; ', $taken),
                'fcrm_tags'     => implode(', ', $tags['fluentcrm']),
                'ghl_tags'      => implode(', ', $tags['ghl']),
                'last_activity' => $p['last'],
                'account'       => $p['user_id'] > 0,
            ];
        }
        return $rows;
    }

    /** Columns of the export dataset. */
    public static function export_columns() {
        return [
            'name'          => [__('Name', 'gps-courses'), 'string', true],
            'email'         => [__('Email', 'gps-courses'), 'string', true],
            'phone'         => [__('Phone', 'gps-courses'), 'phone', true],
            'role'          => [__('Role', 'gps-courses'), 'string', true],
            'topics'        => [__('Topics (sources)', 'gps-courses'), 'string', true],
            'can_email'     => [__('Can email', 'gps-courses'), 'bool', true],
            'email_status'  => [__('Email status', 'gps-courses'), 'string', false],
            'consent'       => [__('Consent date', 'gps-courses'), 'datetime', true],
            'signups'       => [__('Topic sign-ups', 'gps-courses'), 'string', false],
            'courses_taken' => [__('Courses taken', 'gps-courses'), 'string', false],
            'fcrm_tags'     => [__('FluentCRM tags', 'gps-courses'), 'string', true],
            'ghl_tags'      => [__('GoHighLevel tags', 'gps-courses'), 'string', true],
            'last_activity' => [__('Last activity', 'gps-courses'), 'datetime', false],
            'account'       => [__('Has an account', 'gps-courses'), 'bool', false],
        ];
    }

    /** The filter fields (shared by the report and the exports form). */
    public static function filter_fields(array $f, $with_search = true) {
        $topics = Audience_Topics::active('reports');
        $roles  = Audience_Topics::active_roles();
        ?>
        <label><?php esc_html_e('Topic', 'gps-courses'); ?>
            <select name="aud_topic">
                <option value=""><?php esc_html_e('All topics', 'gps-courses'); ?></option>
                <?php foreach ($topics as $tid => $t) : ?>
                    <option value="<?php echo esc_attr($tid); ?>"<?php selected($f['topic'], $tid); ?>><?php echo esc_html($t['name']); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label><?php esc_html_e('Role', 'gps-courses'); ?>
            <select name="aud_role">
                <option value=""><?php esc_html_e('Any role', 'gps-courses'); ?></option>
                <?php foreach ($roles as $rid => $r) : ?>
                    <option value="<?php echo esc_attr($rid); ?>"<?php selected($f['role'], $rid); ?>><?php echo esc_html($r['name']); ?></option>
                <?php endforeach; ?>
                <option value="none"<?php selected($f['role'], 'none'); ?>><?php esc_html_e('Not on file', 'gps-courses'); ?></option>
            </select>
        </label>
        <label><?php esc_html_e('Source', 'gps-courses'); ?>
            <select name="aud_source">
                <option value=""><?php esc_html_e('Any source', 'gps-courses'); ?></option>
                <?php foreach (self::source_labels() as $k => $s) : ?>
                    <option value="<?php echo esc_attr($k); ?>"<?php selected($f['source'], $k); ?>><?php echo esc_html($s[1]); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="gps-rd-check"><input type="checkbox" name="aud_can" value="1"<?php checked($f['can']); ?>> <?php esc_html_e('Only people we can email', 'gps-courses'); ?></label>
        <label class="gps-rd-check"><input type="checkbox" name="aud_hide" value="1"<?php checked($f['hide']); ?>> <?php esc_html_e('Hide people who already bought this topic', 'gps-courses'); ?></label>
        <?php if ($with_search) : ?>
            <label><?php esc_html_e('Search', 'gps-courses'); ?>
                <input type="search" name="aud_q" value="<?php echo esc_attr($f['q']); ?>" placeholder="<?php esc_attr_e('Name, email or phone', 'gps-courses'); ?>">
            </label>
        <?php endif; ?>
        <?php
    }

    /* ============================================================
     * Page (Reports › Audience)
     * ============================================================ */

    protected static function kpi($label, $value_html, $sub) {
        echo '<div class="gps-rd-kpi"><span class="gps-rd-kpi__label">' . esc_html($label) . '</span>';
        echo '<span class="gps-rd-kpi__value">' . $value_html . '</span>'; // escaped by the caller
        echo '<span class="gps-rd-kpi__sub">' . esc_html($sub) . '</span></div>';
    }

    public static function render() {
        $s      = self::stats();
        $f      = self::filters_from($_GET);
        $topics = Audience_Topics::active('reports');
        $roles  = Audience_Topics::roles();
        $dentists = array_filter(Audience_Topics::active_roles(), function ($r) { return $r['dentist']; });
        $export = Reports_Dashboard::url(array_merge(['view' => 'exports', 'dataset' => 'audience'], self::filter_args($f)), false);
        $with_pct = $s['people'] ? round($s['with'] / $s['people'] * 100) : 0;
        $covers = Audience_Topics::course_counts();
        ?>
        <header class="gps-rd-header">
            <div class="gps-rd-header__title">
                <h2 class="gps-rd-h1"><?php esc_html_e('Audience by topic', 'gps-courses'); ?></h2>
                <p><?php esc_html_e('Who is interested in what: what people told us, what they bought and what they asked about. Test accounts excluded.', 'gps-courses'); ?></p>
            </div>
            <div class="gps-rd-header__tools">
                <a class="gps-rd-btn gps-rd-btn--primary" href="<?php echo esc_url(Reports_Dashboard::url(['view' => 'exports', 'dataset' => 'audience'], false)); ?>"><?php esc_html_e('Export audience', 'gps-courses'); ?></a>
            </div>
        </header>

        <section class="gps-rd-kpis" aria-label="<?php esc_attr_e('Key figures', 'gps-courses'); ?>">
            <?php
            self::kpi(__('People', 'gps-courses'), esc_html(number_format_i18n($s['people'])), __('accounts, buyers and sign-ups, one row per email', 'gps-courses'));
            self::kpi(__('With at least one topic', 'gps-courses'), esc_html(number_format_i18n($s['with'])) . ' <small>' . esc_html($with_pct . '%') . '</small>', __('told us, bought or asked', 'gps-courses'));
            self::kpi(__('Can receive announcements', 'gps-courses'), esc_html(number_format_i18n($s['can'])), Audience_Topics::assume_customers()
                ? __('consent or a topic sign-up; includes account holders and past buyers (opt-out)', 'gps-courses')
                : __('marketing consent or a topic sign-up', 'gps-courses'));
            self::kpi(__('No role on file', 'gps-courses'), esc_html(number_format_i18n($s['no_role'])), __('buyers who never created a profile', 'gps-courses'));
            ?>
        </section>

        <section class="gps-rd-card" aria-labelledby="gps-aud-topics-h">
            <div class="gps-rd-card__head">
                <h2 id="gps-aud-topics-h"><?php esc_html_e('Topics', 'gps-courses'); ?></h2>
                <span class="gps-rd-muted"><?php esc_html_e('Topics come from Settings › Topics and roles · a person counts once per topic; sources overlap', 'gps-courses'); ?> · <a href="<?php echo esc_url(Settings::url('audience')); ?>"><?php esc_html_e('Edit topics', 'gps-courses'); ?></a></span>
            </div>
            <?php if (!$topics) : ?>
                <p class="gps-rd-empty"><?php esc_html_e('No topics are shown in Reports. Turn "Reports" on for a topic in Settings › Topics and roles.', 'gps-courses'); ?></p>
            <?php else : ?>
            <div class="gps-rd-scroll">
                <table class="gps-rd-table">
                    <thead><tr>
                        <th scope="col"><?php esc_html_e('Topic', 'gps-courses'); ?></th>
                        <th scope="col" class="is-num"><?php esc_html_e('Told us', 'gps-courses'); ?></th>
                        <th scope="col" class="is-num"><?php esc_html_e('Bought', 'gps-courses'); ?></th>
                        <th scope="col" class="is-num"><?php esc_html_e('Asked for dates', 'gps-courses'); ?></th>
                        <th scope="col" class="is-num"><?php esc_html_e('Asked GIA', 'gps-courses'); ?></th>
                        <th scope="col" class="is-num"><?php esc_html_e('People', 'gps-courses'); ?></th>
                        <th scope="col" class="is-num"><?php esc_html_e('Can email', 'gps-courses'); ?></th>
                        <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Actions', 'gps-courses'); ?></span></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($topics as $tid => $t) : $r = $s['topics'][$tid]; ?>
                        <tr>
                            <td class="gps-rd-course">
                                <strong><?php echo esc_html($t['name']); ?></strong>
                                <span><?php echo esc_html(self::covers($t, isset($covers[$tid]) ? $covers[$tid] : 0)); ?></span>
                            </td>
                            <td class="is-num"><?php echo esc_html(number_format_i18n($r['told'])); ?></td>
                            <td class="is-num"><?php echo esc_html(number_format_i18n($r['bought'])); ?></td>
                            <td class="is-num"><?php echo esc_html(number_format_i18n($r['asked'])); ?></td>
                            <td class="is-num"><?php echo esc_html(number_format_i18n($r['gia'])); ?></td>
                            <td class="is-num gps-rd-strong"><?php echo esc_html(number_format_i18n($r['people'])); ?></td>
                            <td class="is-num"><?php echo esc_html(number_format_i18n($r['can'])); ?></td>
                            <td class="is-num"><a class="gps-rd-open" href="<?php echo esc_url(Reports_Dashboard::url(['view' => 'audience', 'aud_topic' => $tid], false) . '#gps-aud-people'); ?>" aria-label="<?php echo esc_attr(sprintf(/* translators: %s: topic */ __('See the people interested in %s', 'gps-courses'), $t['name'])); ?>"><?php esc_html_e('See people', 'gps-courses'); ?></a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <details class="gps-aud-how">
                <summary><?php esc_html_e('How a person gets a topic', 'gps-courses'); ?></summary>
                <ul>
                    <li><strong><?php esc_html_e('Told us:', 'gps-courses'); ?></strong> <?php esc_html_e('the topics picked at registration or in Account details.', 'gps-courses'); ?></li>
                    <li><strong><?php esc_html_e('Bought:', 'gps-courses'); ?></strong> <?php esc_html_e('the topics of every course or seminar they paid for or attend (from the course\'s topic tags, title and tagline, or the topics set on the course).', 'gps-courses'); ?></li>
                    <li><strong><?php esc_html_e('Asked for dates:', 'gps-courses'); ?></strong> <?php esc_html_e('"notify me" on a course, a waitlist, or the topic sign-up on the topic pages.', 'gps-courses'); ?></li>
                    <li><strong><?php esc_html_e('Asked GIA:', 'gps-courses'); ?></strong> <?php esc_html_e('courses GIA talked about with a visitor who left an email (test chats excluded).', 'gps-courses'); ?></li>
                    <li><strong><?php esc_html_e('Can email:', 'gps-courses'); ?></strong> <?php esc_html_e('marketing consent from registration, Account details or a sign-up, or a topic sign-up for that topic; never unsubscribed or suppressed addresses. Buyers without consent only get emails about what they bought.', 'gps-courses'); ?></li>
                </ul>
            </details>
        </section>

        <div class="gps-rd-row gps-aud-row">
            <section class="gps-rd-card gps-aud-roles" aria-labelledby="gps-aud-roles-h">
                <h2 id="gps-aud-roles-h"><?php esc_html_e('Roles', 'gps-courses'); ?></h2>
                <ul class="gps-aud-rolelist">
                    <?php foreach ($roles as $rid => $r) :
                        if ('active' !== $r['status'] && empty($s['roles'][$rid])) {
                            continue;
                        } ?>
                        <li><span><?php echo esc_html($r['name']); ?></span><strong><?php echo esc_html(number_format_i18n($s['roles'][$rid])); ?></strong></li>
                    <?php endforeach; ?>
                    <li><span><?php esc_html_e('Not on file', 'gps-courses'); ?></span><strong><?php echo esc_html(number_format_i18n($s['roles'][''])); ?></strong></li>
                </ul>
            </section>
            <section class="gps-rd-card gps-aud-matrix" aria-labelledby="gps-aud-matrix-h">
                <h2 id="gps-aud-matrix-h"><?php esc_html_e('Role × topic', 'gps-courses'); ?></h2>
                <p class="gps-rd-muted"><?php esc_html_e('Dentists only, people per cell. Helps decide who a course announcement is for.', 'gps-courses'); ?></p>
                <?php if ($dentists && $topics) : ?>
                <div class="gps-rd-scroll">
                    <table class="gps-rd-table">
                        <thead><tr>
                            <th scope="col"><?php esc_html_e('Topic', 'gps-courses'); ?></th>
                            <?php foreach ($dentists as $r) : ?><th scope="col" class="is-num"><?php echo esc_html($r['name']); ?></th><?php endforeach; ?>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($topics as $tid => $t) : ?>
                            <tr>
                                <th scope="row"><?php echo esc_html($t['name']); ?></th>
                                <?php foreach (array_keys($dentists) as $rid) : ?><td class="is-num"><?php echo esc_html(number_format_i18n($s['matrix'][$tid][$rid])); ?></td><?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else : ?>
                    <p class="gps-rd-empty"><?php esc_html_e('Mark the dentist roles in Settings › Topics and roles to see this table.', 'gps-courses'); ?></p>
                <?php endif; ?>
            </section>
        </div>

        <?php self::render_people($f, $export); ?>

        <p class="gps-rd-note">
            <?php esc_html_e('Test accounts and test orders are left out (Settings › Test orders). Figures refresh every 10 minutes.', 'gps-courses'); ?>
            <a href="<?php echo esc_url(wp_nonce_url(Reports_Dashboard::url(['view' => 'audience', 'refresh' => 1], false), Reports_Dashboard::NONCE)); ?>"><?php esc_html_e('Refresh now', 'gps-courses'); ?></a>
        </p>
        <?php
    }

    /** What a topic covers, for the topics table. */
    protected static function covers(array $t, $count) {
        $bits = [];
        if ($t['seminars']) {
            $bits[] = __('Monthly seminars', 'gps-courses');
        }
        /* translators: %s: number of courses */
        $bits[] = sprintf(_n('%s course', '%s courses', $count, 'gps-courses'), number_format_i18n($count));
        return implode(' · ', $bits);
    }

    protected static function render_people(array $f, $export) {
        $list  = self::filter($f);
        $total = count($list);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $paged = isset($_GET['paged']) ? max(1, min($pages, absint($_GET['paged']))) : 1;
        $rows  = array_slice($list, ($paged - 1) * self::PER_PAGE, self::PER_PAGE);
        ?>
        <section class="gps-rd-card" id="gps-aud-people" aria-labelledby="gps-aud-people-h">
            <div class="gps-rd-card__head">
                <h2 id="gps-aud-people-h"><?php esc_html_e('People', 'gps-courses'); ?> <span class="gps-rd-count"><?php echo esc_html(number_format_i18n($total)); ?></span></h2>
                <a href="<?php echo esc_url($export); ?>"><?php esc_html_e('Export these people', 'gps-courses'); ?></a>
            </div>
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="gps-rd-filters gps-aud-filters">
                <input type="hidden" name="page" value="<?php echo esc_attr(Reports_Dashboard::PAGE); ?>">
                <input type="hidden" name="view" value="audience">
                <?php self::filter_fields($f); ?>
                <button type="submit" class="gps-rd-btn"><?php esc_html_e('Apply', 'gps-courses'); ?></button>
            </form>
            <?php if (!$rows) : ?>
                <p class="gps-rd-empty"><?php esc_html_e('Nobody matches these filters.', 'gps-courses'); ?></p>
            <?php else : ?>
            <div class="gps-rd-scroll">
                <table class="gps-rd-table">
                    <thead><tr>
                        <th scope="col"><?php esc_html_e('Person', 'gps-courses'); ?></th>
                        <th scope="col"><?php esc_html_e('Role', 'gps-courses'); ?></th>
                        <th scope="col"><?php echo '' !== $f['topic'] ? esc_html__('Why this topic', 'gps-courses') : esc_html__('Topics', 'gps-courses'); ?></th>
                        <th scope="col"><?php esc_html_e('Courses taken', 'gps-courses'); ?></th>
                        <th scope="col"><?php esc_html_e('Email', 'gps-courses'); ?></th>
                        <th scope="col"><?php esc_html_e('Last activity', 'gps-courses'); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($rows as $p) :
                        $status = self::email_status($p, $f['topic']);
                        $taken  = [];
                        foreach (array_slice($p['taken'], 0, 3) as $id) {
                            $taken[] = self::title($id);
                        }
                        $more = count($p['taken']) - count($taken);
                        ?>
                        <tr>
                            <td class="gps-rd-course">
                                <?php $name = '' !== $p['name'] ? $p['name'] : $p['email']; ?>
                                <?php if ($p['user_id']) : ?>
                                    <a href="<?php echo esc_url(get_edit_user_link($p['user_id'])); ?>"><?php echo esc_html($name); ?></a>
                                <?php else : ?>
                                    <strong><?php echo esc_html($name); ?></strong>
                                <?php endif; ?>
                                <span><?php echo esc_html($p['email']); ?></span>
                            </td>
                            <td><?php echo '' !== $p['role'] ? esc_html(Audience_Topics::role_name($p['role'])) : '<span class="gps-rd-muted">' . esc_html__('Not on file', 'gps-courses') . '</span>'; ?></td>
                            <td>
                                <div class="gps-aud-chips">
                                <?php if ('' !== $f['topic']) :
                                    foreach (self::why(isset($p['topics'][$f['topic']]) ? $p['topics'][$f['topic']] : 0) as $w) : ?>
                                        <span class="gps-rd-chip is-muted"><?php echo esc_html($w); ?></span>
                                    <?php endforeach;
                                else :
                                    foreach ($p['topics'] as $tid => $bits) :
                                        $tn = Audience_Topics::topic_name($tid);
                                        if ('' === $tn) {
                                            continue;
                                        } ?>
                                        <span class="gps-rd-chip is-muted" title="<?php echo esc_attr(implode(', ', self::why($bits))); ?>"><?php echo esc_html($tn); ?></span>
                                    <?php endforeach;
                                endif; ?>
                                </div>
                            </td>
                            <td><?php echo $taken ? esc_html(implode(' · ', $taken) . ($more > 0 ? ' +' . $more : '')) : '<span class="gps-rd-muted">' . esc_html__('None', 'gps-courses') . '</span>'; ?></td>
                            <td><span class="gps-rd-chip <?php echo esc_attr($status[1]); ?>"><?php echo esc_html($status[0]); ?></span></td>
                            <td class="gps-rd-nowrap"><?php echo $p['last'] ? esc_html(date_i18n('M j, Y', strtotime($p['last']))) : '—'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($pages > 1) : ?>
                <nav class="gps-aud-pager" aria-label="<?php esc_attr_e('People pages', 'gps-courses'); ?>">
                    <?php $base = array_merge(['view' => 'audience'], self::filter_args($f)); ?>
                    <?php if ($paged > 1) : ?><a class="gps-rd-btn" href="<?php echo esc_url(Reports_Dashboard::url($base + ['paged' => $paged - 1], false) . '#gps-aud-people'); ?>"><?php esc_html_e('Previous', 'gps-courses'); ?></a><?php endif; ?>
                    <span class="gps-rd-muted"><?php echo esc_html(sprintf(/* translators: 1: page, 2: pages */ __('Page %1$s of %2$s', 'gps-courses'), number_format_i18n($paged), number_format_i18n($pages))); ?></span>
                    <?php if ($paged < $pages) : ?><a class="gps-rd-btn" href="<?php echo esc_url(Reports_Dashboard::url($base + ['paged' => $paged + 1], false) . '#gps-aud-people'); ?>"><?php esc_html_e('Next', 'gps-courses'); ?></a><?php endif; ?>
                </nav>
            <?php endif; ?>
            <?php endif; ?>
            <p class="gps-rd-muted"><?php esc_html_e('The export carries name, email, phone, role, topics with their sources and consent date, plus the FluentCRM / GoHighLevel tags of each person\'s topics and role, as set in Settings.', 'gps-courses'); ?></p>
        </section>
        <?php
    }
}
