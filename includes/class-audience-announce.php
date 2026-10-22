<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Course editor › "Interested people": the course's topics (automatic or set
 * by hand) and "Announce these dates to interested people".
 *
 * Audience of an announcement:
 *   - everyone on the course's "next dates" list (any edition of its program),
 *     always included unless they unsubscribed;
 *   - people whose topics (Audience_Report sources) meet the course's topics
 *     and who can be emailed about that topic (consent or topic sign-up);
 *   minus the boxes ticked under "Leave out", unsubscribed and suppressed
 *   addresses and test addresses.
 *
 * Sending is queued: {prefix}gps_announcements (one row per send) and
 * {prefix}gps_announcement_recipients (one row per email), emailed in batches
 * of 40 by Action Scheduler (WooCommerce) or WP-Cron through wp_mail. Every
 * recipient is checked again (unsubscribe, suppression) right before sending.
 * The email uses the GPS layout (Emails::render, catalog key
 * "course_announcement") with a one-click unsubscribe link.
 */
class Audience_Announce {

    const NONCE       = 'gps_announce';
    const HOOK        = 'gpsc_announce_batch';
    const BATCH       = 40;
    const KEY         = 'course_announcement';
    const RECENT_DAYS = 30;
    const COURSE_NONCE = 'gps_audience_course';

    /** @var array per request */
    protected static $memo = [];

    public static function init() {
        add_action(self::HOOK, [__CLASS__, 'run_batch']);
        add_action('save_post_gps_event', [__CLASS__, 'save_course_topics'], 20);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
        foreach (['count', 'test', 'send', 'preview'] as $a) {
            add_action('wp_ajax_gps_announce_' . $a, [__CLASS__, 'ajax_' . $a]);
        }
    }

    public static function announcements_table() {
        global $wpdb;
        return $wpdb->prefix . 'gps_announcements';
    }

    public static function recipients_table() {
        global $wpdb;
        return $wpdb->prefix . 'gps_announcement_recipients';
    }

    public static function ready() {
        return Audience_Topics::table_exists(self::announcements_table()) && Audience_Topics::table_exists(self::recipients_table());
    }

    /* ============================================================
     * Course scope
     * ============================================================ */

    /** The course, its editions and every course of its program (and their editions). */
    public static function family($post_id) {
        $master = Editions::of((int) $post_id) ?: (int) $post_id;
        if (isset(self::$memo['family'][$master])) {
            return self::$memo['family'][$master];
        }
        $ids = [$master];
        $add_editions = function ($id) use (&$ids) {
            foreach (Editions::all($id, ['publish', 'draft', 'private', 'future', 'pending']) as $p) {
                $ids[] = (int) $p->ID;
            }
        };
        $add_editions($master);
        $term = Course_Stage::program($master);
        if ($term) {
            foreach (Course_Stage::program_event_ids($term->term_id) as $id) {
                $ids[] = (int) $id;
                $add_editions((int) $id);
            }
        }
        return self::$memo['family'][$master] = array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    /**
     * Dates that can be announced: upcoming editions of a course with
     * editions, else the course itself. [id => label]
     */
    public static function targets($post_id) {
        $master = Editions::of((int) $post_id) ?: (int) $post_id;
        $today  = current_time('Y-m-d');
        $out    = [];
        if (Editions::is_master($master)) {
            foreach (Editions::all($master) as $p) {
                list($start, $end) = Course_Stage::dates($p->ID);
                if ('' !== $start && ($end ?: $start) < $today) {
                    continue;
                }
                $when = Account_Dashboard::date_range($start, $end);
                $out[(int) $p->ID] = $when ?: Editions::edition_label($p->ID);
            }
        }
        if (!$out) {
            list($start, $end) = Course_Stage::dates($master);
            $out[$master] = Account_Dashboard::date_range($start, $end) ?: __('This course', 'gps-courses');
        }
        return $out;
    }

    public static function default_target($post_id) {
        $targets = self::targets($post_id);
        $current = Editions::resolve(Editions::of((int) $post_id) ?: (int) $post_id);
        return isset($targets[$current]) ? $current : (int) key($targets);
    }

    /**
     * Emails with a ticket for these courses: [email => first purchase date].
     * Paid, non-test orders (buyer and attendee) and tickets added by hand.
     */
    public static function ticket_emails(array $event_ids) {
        if (!isset(self::$memo['tickets'])) {
            $map = [];
            $add = function ($eid, $email, $date) use (&$map) {
                $email = strtolower(trim((string) $email));
                if ('' === $email || !$eid) {
                    return;
                }
                if (!isset($map[$eid][$email]) || ('' !== (string) $date && $date < $map[$eid][$email])) {
                    $map[$eid][$email] = (string) $date;
                }
            };
            foreach (Report_Data::orders() as $o) {
                if (!Report_Data::is_paid($o)) {
                    continue;
                }
                foreach ($o['lines'] as $l) {
                    if ('course' === $l['kind']) {
                        $add((int) $l['run'], $o['email'], $o['created']);
                    }
                }
            }
            foreach (Report_Data::tickets() as $t) {
                if ('cancelled' === $t->status) {
                    continue;
                }
                $o = (int) $t->order_id > 0 ? Report_Data::ticket_order($t) : null;
                if ((int) $t->order_id > 0 && (!$o || !Report_Data::is_paid($o))) {
                    continue;
                }
                $add((int) $t->event_id, $t->attendee_email, $o ? $o['created'] : (string) $t->created_at);
            }
            self::$memo['tickets'] = $map;
        }
        $out = [];
        foreach ($event_ids as $id) {
            foreach (isset(self::$memo['tickets'][(int) $id]) ? self::$memo['tickets'][(int) $id] : [] as $email => $date) {
                if (!isset($out[$email]) || $date < $out[$email]) {
                    $out[$email] = $date;
                }
            }
        }
        return $out;
    }

    /** Emails sent an announcement about these courses in the last N days: [email => true]. */
    protected static function recently_emailed(array $event_ids, $days = self::RECENT_DAYS) {
        global $wpdb;
        if (!self::ready() || !$event_ids) {
            return [];
        }
        $in   = implode(',', array_fill(0, count($event_ids), '%d'));
        $args = array_merge(array_map('intval', $event_ids), [gmdate('Y-m-d H:i:s', current_time('timestamp') - $days * DAY_IN_SECONDS)]);
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT LOWER(r.email) FROM " . self::recipients_table() . " r
             JOIN " . self::announcements_table() . " a ON a.id = r.announcement_id
             WHERE a.event_id IN ($in) AND (r.status IN ('queued', 'sending', 'unconfirmed') OR (r.status = 'sent' AND r.sent_at >= %s))",
            $args
        ));
        return array_fill_keys(array_map('strval', (array) $rows), true);
    }

    /**
     * Emails Interest_List already sent its automatic "new dates" email
     * about these dates: [email => true]. Interest_List writes the course it
     * announced into the row's notes ("next-dates email for course #<id>",
     * "covered by the email to #n for course #<id>"); only emails sent since
     * the dates were first seen open count.
     */
    public static function auto_notified($target_id) {
        global $wpdb;
        $target_id = (int) $target_id;
        if (!$target_id) {
            return [];
        }
        $sql  = "SELECT DISTINCT LOWER(email) FROM {$wpdb->prefix}gps_waitlist
                 WHERE ticket_type_id = 0 AND notified_at IS NOT NULL AND status IN ('notified', 'converted')
                   AND notes REGEXP %s";
        $args = ['for course #' . $target_id . '([^0-9]|$)'];
        $open = class_exists(__NAMESPACE__ . '\\Interest_List') ? Interest_List::open_since($target_id) : '';
        if ('' !== $open) {
            $sql   .= ' AND notified_at >= %s';
            $args[] = $open;
        }
        $rows = $wpdb->get_col($wpdb->prepare($sql, $args));
        return array_fill_keys(array_map('strval', (array) $rows), true);
    }

    /* ============================================================
     * Audience
     * ============================================================ */

    /** Leave-out options: key => label. */
    public static function leave_out_options() {
        return [
            'registered' => __('People already registered for these dates', 'gps-courses'),
            'taken'      => __('People who already took this course', 'gps-courses'),
            'recent'     => __('People emailed about this course in the last 30 days', 'gps-courses'),
            'roles'      => __('Roles other than dentists (assistants, technicians, office managers)', 'gps-courses'),
        ];
    }

    public static function default_leave_out() {
        return ['registered', 'taken', 'recent'];
    }

    /**
     * Who would receive an announcement now.
     *
     * @param bool $stale accept the cached people list even when it is out of date (page load)
     * @return array{interest:int,topics:int,excluded:array,people:array<string,array>,course_topics:string[]}
     */
    public static function audience($post_id, $target_id, array $leave_out, $stale = false) {
        global $wpdb;
        $master = Editions::of((int) $post_id) ?: (int) $post_id;
        $family = self::family($master);
        $topics = Audience_Topics::course_topics($master);
        $people = Audience_Report::people($stale);
        $unsub  = Audience_Signup::unsubscribed_set();
        $supp   = Audience_Signup::suppressed_set();
        $list   = [];

        $person_topic = function ($p) use ($topics) {
            $best = '';
            foreach ($topics as $tid) {
                $bits = isset($p['topics'][$tid]) ? (int) $p['topics'][$tid] : 0;
                if ($bits & Audience_Report::TOLD) {
                    return $tid;
                }
                if ($bits && '' === $best) {
                    $best = $tid;
                }
            }
            return $best;
        };

        // 1. The course's "next dates" list
        $in   = implode(',', array_fill(0, count($family), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT email, first_name, last_name, user_id FROM {$wpdb->prefix}gps_waitlist
             WHERE ticket_type_id = 0 AND event_id IN ($in) AND status IN ('waiting', 'notified', 'failed')",
            $family
        ));
        foreach ((array) $rows as $r) {
            $email = strtolower(trim((string) $r->email));
            if (!is_email($email) || isset($list[$email]) || isset($unsub[$email]) || isset($supp[$email]) || Test_Orders::email_matches($email)) {
                continue;
            }
            $p = isset($people[$email]) ? $people[$email] : null;
            $list[$email] = [
                'email'   => $email,
                'name'    => $p && '' !== $p['name'] ? $p['name'] : trim($r->first_name . ' ' . $r->last_name),
                'user_id' => $p ? (int) $p['user_id'] : (int) $r->user_id,
                'role'    => $p ? $p['role'] : '',
                'reason'  => 'interest',
                'topic'   => $p ? $person_topic($p) : '',
            ];
        }
        $n_interest = count($list);

        // 2. People interested in the course's topics who can be emailed about them
        if ($topics) {
            foreach ($people as $email => $p) {
                if (isset($list[$email])) {
                    continue;
                }
                $pick = '';
                foreach ($topics as $tid) {
                    if (!empty($p['topics'][$tid]) && Audience_Report::can_email($p, $tid)) {
                        $pick = ($p['topics'][$tid] & Audience_Report::TOLD) ? $tid : ($pick ?: $tid);
                        if ($p['topics'][$tid] & Audience_Report::TOLD) {
                            break;
                        }
                    }
                }
                if ('' === $pick) {
                    continue;
                }
                $list[$email] = [
                    'email'   => $email,
                    'name'    => $p['name'],
                    'user_id' => (int) $p['user_id'],
                    'role'    => $p['role'],
                    'reason'  => 'topic',
                    'topic'   => $pick,
                ];
            }
        }
        $n_topics = count($list) - $n_interest;

        // 3. Leave out
        $excluded   = ['auto' => 0] + array_fill_keys(array_keys(self::leave_out_options()), 0);
        $auto       = self::auto_notified((int) $target_id); // always on
        $registered = in_array('registered', $leave_out, true) ? self::ticket_emails([(int) $target_id]) : [];
        $taken      = in_array('taken', $leave_out, true) ? self::ticket_emails($family) : [];
        $recent     = in_array('recent', $leave_out, true) ? self::recently_emailed($family) : [];
        $roles      = in_array('roles', $leave_out, true);
        foreach ($list as $email => $r) {
            $why = '';
            if (isset($auto[$email])) {
                $why = 'auto';
            } elseif (isset($registered[$email])) {
                $why = 'registered';
            } elseif (isset($taken[$email])) {
                $why = 'taken';
            } elseif (isset($recent[$email])) {
                $why = 'recent';
            } elseif ($roles && '' !== $r['role'] && !Audience_Topics::is_dentist_role($r['role'])) {
                $why = 'roles';
            }
            if ('' !== $why) {
                $excluded[$why]++;
                unset($list[$email]);
            }
        }

        return [
            'interest'      => $n_interest,
            'topics'        => $n_topics,
            'excluded'      => $excluded,
            'people'        => $list,
            'course_topics' => $topics,
        ];
    }

    /* ============================================================
     * Email
     * ============================================================ */

    /** Why this person gets the email (first paragraph). Escaped HTML. */
    protected static function reason_html(array $r) {
        $topic = '' !== (string) $r['topic'] ? Audience_Topics::topic_name($r['topic']) : '';
        if ('interest' === $r['reason']) {
            $text = __('You asked us to let you know when this course had new dates.', 'gps-courses');
        } elseif ('' !== $topic) {
            /* translators: %s: topic name */
            $text = sprintf(__('You told us you\'re interested in %s, so we thought you\'d like to know.', 'gps-courses'), $topic);
            if (!empty($r['signup'])) {
                /* translators: %s: topic name */
                $text = sprintf(__('You asked us to tell you about new courses on %s.', 'gps-courses'), $topic);
            }
        } else {
            $text = __('You asked us to keep you posted about new GPS courses.', 'gps-courses');
        }
        return Emails::paragraph(esc_html($text));
    }

    /**
     * The announcement for one recipient about $target_id.
     *
     * @param array $r email, name, reason (interest|topic), topic
     * @return array|null ['to','vars','blocks','opts']
     */
    public static function email_parts($r, $target_id = 0) {
        $target_id = (int) $target_id;
        if (!is_array($r) || empty($r['email']) || !$target_id || !get_post($target_id)) {
            return null;
        }
        $r = wp_parse_args($r, ['name' => '', 'reason' => 'topic', 'topic' => '', 'signup' => false, 'test' => false]);
        if ('topic' === $r['reason'] && '' !== $r['topic']) {
            $people = Audience_Report::people(true, true); // never built inside a send batch
            $email  = strtolower($r['email']);
            $r['signup'] = isset($people[$email]) && !empty($people[$email]['signups'][$r['topic']])
                && !((int) (isset($people[$email]['topics'][$r['topic']]) ? $people[$email]['topics'][$r['topic']] : 0) & Audience_Report::TOLD);
        }

        $f    = Emails::course_facts($target_id);
        $card = Course_Catalog::card_data(get_post($target_id));
        $when = Emails::plain(Course_Stage::date_range($target_id));

        $rows = [];
        if ('' !== $when) {
            $rows[__('Dates', 'gps-courses')] = esc_html($when);
        }
        if ('' !== $f['location']) {
            $rows[__('Location', 'gps-courses')] = esc_html($f['location']);
        }
        if ($f['credits'] > 0) {
            $rows[__('CE credits', 'gps-courses')] = esc_html(Emails::credits_label($f['credits']));
        }
        if (null !== $card['price']) {
            $rows[__('Price', 'gps-courses')] = $card['price'] > 0
                /* translators: %s: price */
                ? esc_html(sprintf(__('From %s', 'gps-courses'), '$' . number_format_i18n($card['price'], floor($card['price']) == $card['price'] ? 0 : 2)))
                : esc_html__('Complimentary', 'gps-courses');
        }
        $stock = Tickets::get_event_total_stock($target_id);
        if (is_array($stock) && empty($stock['unlimited']) && 'open' === $card['status'] && (int) $stock['total_available'] > 0) {
            $rows[__('Seats left', 'gps-courses')] = esc_html(number_format_i18n((int) $stock['total_available']));
        }

        // Tests and previews: a dead link, so clicking it never unsubscribes the admin
        $unsub = !empty($r['test']) ? home_url('/#unsubscribe-test') : Audience_Signup::unsubscribe_url($r['email']);
        $link  = 'color:' . esc_attr(Emails::brand('button_bg')) . ';';
        return [
            'to'     => (string) $r['email'],
            'vars'   => [
                'first_name' => Emails::first_name((string) $r['name']),
                'course'     => $f['title'],
                'dates'      => $when,
                'topic'      => '' !== $r['topic'] ? Audience_Topics::topic_name($r['topic']) : '',
            ],
            'blocks' => self::reason_html($r) . Emails::panel($f['title'], $rows),
            'opts'   => [
                'button_url' => $f['url'] . '#registration',
                'after'      => Emails::paragraph(
                    esc_html__('You are receiving this email because of your interest in GPS courses on our website.', 'gps-courses')
                    . ' <a href="' . esc_url($unsub) . '" style="' . $link . '">' . esc_html__('Unsubscribe from these emails', 'gps-courses') . '</a>',
                    true
                ),
                'headers'    => [
                    'List-Unsubscribe: <' . esc_url_raw($unsub) . '>',
                    'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
                ],
            ],
        ];
    }

    /** Preview / test from Emails › All emails: the next upcoming course, to the current admin. */
    public static function email_sample() {
        $ids = get_posts(Editions::top_level_args([
            'post_type'     => 'gps_event',
            'post_status'   => 'publish',
            'numberposts'   => 1,
            'fields'        => 'ids',
            'no_found_rows' => true,
            'meta_key'      => '_gps_start_date',
            'orderby'       => 'meta_value',
            'order'         => 'ASC',
            'meta_query'    => [['key' => '_gps_start_date', 'value' => current_time('Y-m-d'), 'compare' => '>=', 'type' => 'DATE']],
        ]));
        if (!$ids) {
            return null;
        }
        $target = Editions::resolve((int) $ids[0]);
        $topics = Audience_Topics::course_topics((int) $ids[0]);
        $user   = wp_get_current_user();
        return self::email_parts([
            'email'  => $user && $user->exists() ? $user->user_email : get_option('admin_email'),
            'name'   => $user && $user->exists() ? $user->first_name : '',
            'reason' => 'topic',
            'topic'  => $topics ? $topics[0] : '',
            'test'   => true,
        ], $target);
    }

    protected static function send_parts($parts, $test = false) {
        if (!$parts) {
            return false;
        }
        $opts = $parts['opts'] + ['force' => true];
        if ($test) {
            $opts['test'] = true;
            /* translators: %s: subject */
            $opts['subject'] = sprintf(__('[Test] %s', 'gps-courses'), Emails::render(self::KEY, $parts['vars'])['subject']);
        }
        return Emails::send(self::KEY, $parts['to'], $parts['vars'], $parts['blocks'], $opts);
    }

    /* ============================================================
     * Queue
     * ============================================================ */

    /**
     * Create an announcement and queue its recipients.
     *
     * @return int|\WP_Error announcement ID
     */
    public static function queue($post_id, $target_id, array $leave_out, $expected) {
        global $wpdb;
        if (!self::ready()) {
            return new \WP_Error('no_tables', __('The announcement tables are missing. Deactivate and activate GPS Courses, or use the table repair notice.', 'gps-courses'));
        }
        // One send at a time per course dates (a reload or a second admin must not queue it twice)
        $lock = 'ann_queue_' . (int) $target_id;
        if (!self::lock($lock, 2 * MINUTE_IN_SECONDS)) {
            return new \WP_Error('busy', __('An announcement for these dates is being queued right now.', 'gps-courses'));
        }
        try {
            return self::queue_locked($post_id, $target_id, $leave_out, $expected);
        } finally {
            self::unlock($lock);
        }
    }

    /** queue() with the per-dates lock held. */
    protected static function queue_locked($post_id, $target_id, array $leave_out, $expected) {
        global $wpdb;
        $busy = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::announcements_table() . " WHERE event_id = %d AND status IN ('queued', 'sending')",
            (int) $target_id
        ));
        if ($busy) {
            return new \WP_Error('busy', __('An announcement for these dates is still being sent. Wait until it finishes.', 'gps-courses'));
        }
        $aud   = self::audience($post_id, $target_id, $leave_out);
        $count = count($aud['people']);
        if ($count !== (int) $expected) {
            return new \WP_Error('count_changed', sprintf(
                /* translators: %s: number of people */
                _n('The audience changed: it is now %s person. Check and confirm again.', 'The audience changed: it is now %s people. Check and confirm again.', $count, 'gps-courses'),
                number_format_i18n($count)
            ), ['count' => $count]);
        }
        if (!$count) {
            return new \WP_Error('nobody', __('Nobody to send to.', 'gps-courses'));
        }
        $f = Emails::course_facts($target_id);
        $mail = Emails::render(self::KEY, ['course' => $f['title'], 'dates' => Emails::plain(Course_Stage::date_range($target_id))]);
        $now  = current_time('mysql');
        $wpdb->insert(self::announcements_table(), [
            'event_id'   => (int) $target_id,
            'subject'    => function_exists('mb_substr') ? mb_substr($mail['subject'], 0, 255) : substr($mail['subject'], 0, 255),
            'created_by' => get_current_user_id(),
            'created_at' => $now,
            'recipients' => $count,
            'sent'       => 0,
            'status'     => 'queued',
        ], ['%d', '%s', '%d', '%s', '%d', '%d', '%s']);
        $id = (int) $wpdb->insert_id;
        if (!$id) {
            return new \WP_Error('insert_failed', __('The announcement could not be saved.', 'gps-courses'));
        }
        foreach (array_chunk(array_values($aud['people']), 200) as $chunk) {
            $values = [];
            $args   = [];
            foreach ($chunk as $r) {
                $values[] = '(%d, %s, %s, %d, %s, %s, %s)';
                array_push($args, $id, $r['email'], function_exists('mb_substr') ? mb_substr((string) $r['name'], 0, 190) : substr((string) $r['name'], 0, 190), (int) $r['user_id'], (string) $r['topic'], $r['reason'], 'queued');
            }
            $wpdb->query($wpdb->prepare(
                "INSERT INTO " . self::recipients_table() . " (announcement_id, email, name, user_id, topic_id, reason, status) VALUES " . implode(', ', $values),
                $args
            ));
        }
        self::schedule($id);
        do_action('gps_announcement_queued', $id, (int) $target_id, $count);
        return $id;
    }

    /**
     * Queue a batch run unless one is already pending. Only pending actions
     * count: the action running right now (Action Scheduler keeps it
     * "in-progress") must be able to queue the next batch.
     */
    /**
     * Atomic lock straight in the options table (no object cache involved):
     * INSERT IGNORE succeeds for one request only. A lock older than $ttl
     * seconds (a dead worker) is deleted conditionally, then taken once more.
     * Used by the queue lock and the batch lock.
     */
    protected static function lock($name, $ttl) {
        global $wpdb;
        $key  = 'gpsc_lock_' . $name;
        $take = function () use ($wpdb, $key) {
            $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $key, (string) time()
            ));
            return 1 === (int) $wpdb->rows_affected;
        };
        if ($take()) {
            return true;
        }
        // Stale: only removed when it is still the old value (CAST: option_value is text)
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
            $key, time() - (int) $ttl
        ));
        return $wpdb->rows_affected ? $take() : false;
    }

    protected static function unlock($name) {
        global $wpdb;
        $key = 'gpsc_lock_' . $name;
        $wpdb->delete($wpdb->options, ['option_name' => $key], ['%s']);
        wp_cache_delete($key, 'options');
    }

    protected static function schedule($id, $delay = 0) {
        $args = [(int) $id];
        if (function_exists('as_schedule_single_action')) {
            if (function_exists('as_get_scheduled_actions') && class_exists('ActionScheduler_Store')) {
                $pending = as_get_scheduled_actions([
                    'hook'     => self::HOOK,
                    'args'     => $args,
                    'group'    => 'gps-courses',
                    'status'   => \ActionScheduler_Store::STATUS_PENDING,
                    'per_page' => 1,
                ], 'ids');
                if ($pending) {
                    return;
                }
            }
            as_schedule_single_action(time() + $delay, self::HOOK, $args, 'gps-courses');
            return;
        }
        if (!wp_next_scheduled(self::HOOK, $args)) {
            wp_schedule_single_event(time() + $delay, self::HOOK, $args);
        }
    }

    /** Drop the pending runs of an announcement (before queuing the next one). */
    protected static function unschedule($id) {
        $args = [(int) $id];
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::HOOK, $args, 'gps-courses');
        }
        wp_clear_scheduled_hook(self::HOOK, $args);
    }

    /** One batch of an announcement (Action Scheduler / WP-Cron). */
    public static function run_batch($id) {
        global $wpdb;
        $id = (int) $id;
        if (!self::ready() || !$id) {
            return;
        }
        $lock = 'ann_batch_' . $id;
        if (!self::lock($lock, 5 * MINUTE_IN_SECONDS)) {
            self::schedule($id, MINUTE_IN_SECONDS);
            return;
        }
        try {
            self::run_batch_locked($id);
        } finally {
            self::unlock($lock); // always released, also on an exception
        }
    }

    /** run_batch() with the batch lock held. */
    protected static function run_batch_locked($id) {
        global $wpdb;
        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }
        $ann = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::announcements_table() . " WHERE id = %d", $id));
        if (!$ann || in_array($ann->status, ['sent', 'cancelled'], true)) {
            return;
        }
        $wpdb->update(self::announcements_table(), ['status' => 'sending'], ['id' => $id], ['%s'], ['%d']);
        $rt   = self::recipients_table();
        // A row still 'sending' 15 minutes after it was claimed: its worker died between
        // wp_mail and the status update. It may have gone out, so it is never re-sent.
        $wpdb->query($wpdb->prepare(
            "UPDATE $rt SET status = 'unconfirmed' WHERE announcement_id = %d AND status = 'sending' AND sent_at < %s",
            $id, date('Y-m-d H:i:s', current_time('timestamp') - 15 * MINUTE_IN_SECONDS)
        ));
        // Safety net: if this run dies (fatal, timeout), the next one still comes
        self::schedule($id, 6 * MINUTE_IN_SECONDS);
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $rt WHERE announcement_id = %d AND status = 'queued' ORDER BY id ASC LIMIT %d", $id, self::BATCH));
        foreach ((array) $rows as $r) {
            // Claim the row: two workers never send it twice (sent_at = claim time until it is sent)
            if (1 !== (int) $wpdb->query($wpdb->prepare("UPDATE $rt SET status = 'sending', sent_at = %s WHERE id = %d AND status = 'queued'", current_time('mysql'), (int) $r->id))) {
                continue;
            }
            if (!Audience_Signup::can_send($r->email, (string) $r->reason)) {
                $wpdb->update($rt, ['status' => 'skipped', 'sent_at' => current_time('mysql')], ['id' => (int) $r->id], ['%s', '%s'], ['%d']);
                continue;
            }
            $ok = self::send_parts(self::email_parts([
                'email'  => $r->email,
                'name'   => $r->name,
                'reason' => $r->reason,
                'topic'  => $r->topic_id,
            ], (int) $ann->event_id));
            // Recorded right after wp_mail returns, before anything else
            $wpdb->update($rt, ['status' => $ok ? 'sent' : 'failed', 'sent_at' => current_time('mysql')], ['id' => (int) $r->id], ['%s', '%s'], ['%d']);
        }
        $sent = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $rt WHERE announcement_id = %d AND status = 'sent'", $id));
        $left = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $rt WHERE announcement_id = %d AND status IN ('queued', 'sending')", $id));
        $wpdb->update(self::announcements_table(), ['sent' => $sent, 'status' => $left ? 'sending' : 'sent'], ['id' => $id], ['%d', '%s'], ['%d']);
        // Replace the safety net: next batch in a minute, or nothing when done
        self::unschedule($id);
        if ($left) {
            self::schedule($id, MINUTE_IN_SECONDS);
        }
    }

    /** Announcements about the course (any edition), newest first. */
    public static function history($post_id) {
        global $wpdb;
        if (!self::ready()) {
            return [];
        }
        $family = self::family($post_id);
        $in     = implode(',', array_fill(0, count($family), '%d'));
        $rows   = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . self::announcements_table() . " WHERE event_id IN ($in) ORDER BY id DESC LIMIT 20",
            $family
        ));
        $out = [];
        foreach ((array) $rows as $a) {
            $emails = array_fill_keys(array_map('strtolower', (array) $wpdb->get_col($wpdb->prepare(
                "SELECT email FROM " . self::recipients_table() . " WHERE announcement_id = %d AND status = 'sent'", (int) $a->id
            ))), true);
            $after = 0;
            foreach (self::ticket_emails([(int) $a->event_id]) as $email => $date) {
                if (isset($emails[$email]) && $date >= $a->created_at) {
                    $after++;
                }
            }
            $counts = [];
            foreach ((array) $wpdb->get_results($wpdb->prepare(
                "SELECT status, COUNT(*) AS n FROM " . self::recipients_table() . " WHERE announcement_id = %d GROUP BY status", (int) $a->id
            )) as $c) {
                $counts[$c->status] = (int) $c->n;
            }
            $out[] = [
                'unconfirmed' => isset($counts['unconfirmed']) ? $counts['unconfirmed'] : 0,
                'failed'      => isset($counts['failed']) ? $counts['failed'] : 0,
                'id'         => (int) $a->id,
                'event_id'   => (int) $a->event_id,
                'subject'    => (string) $a->subject,
                'created_at' => (string) $a->created_at,
                'recipients' => (int) $a->recipients,
                'sent'       => (int) $a->sent,
                'status'     => (string) $a->status,
                'after'      => $after,
            ];
        }
        return $out;
    }

    /* ============================================================
     * Course topics (saved with the course)
     * ============================================================ */

    public static function save_course_topics($post_id) {
        if (!isset($_POST[self::COURSE_NONCE]) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::COURSE_NONCE])), self::COURSE_NONCE)) {
            return;
        }
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($post_id) || !current_user_can('edit_post', $post_id) || Editions::of($post_id)) {
            return;
        }
        $mode = isset($_POST['gps_audience_mode']) ? sanitize_key(wp_unslash($_POST['gps_audience_mode'])) : 'auto';
        if ('manual' === $mode) {
            $posted = isset($_POST['gps_audience_topics']) && is_array($_POST['gps_audience_topics']) ? wp_unslash($_POST['gps_audience_topics']) : [];
            update_post_meta($post_id, Audience_Topics::META_COURSE, Audience_Topics::topic_ids_from($posted, array_keys(Audience_Topics::active())));
        } else {
            delete_post_meta($post_id, Audience_Topics::META_COURSE);
        }
        Audience_Topics::bump();
    }

    /* ============================================================
     * Course editor tab
     * ============================================================ */

    public static function enqueue($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!in_array($hook, ['post.php', 'post-new.php'], true) || !$screen || 'gps_event' !== $screen->post_type) {
            return;
        }
        $css = GPSC_PATH . 'assets/css/admin-audience.css';
        $js  = GPSC_PATH . 'assets/js/admin-audience.js';
        wp_enqueue_style('gps-admin-audience', GPSC_URL . 'assets/css/admin-audience.css', [], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
        wp_enqueue_script('gps-admin-audience', GPSC_URL . 'assets/js/admin-audience.js', [], file_exists($js) ? (string) filemtime($js) : GPSC_VERSION, true);
        wp_localize_script('gps-admin-audience', 'gpsAudience', self::js_data());
    }

    public static function js_data() {
        return [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce(self::NONCE),
            'i18n'    => [
                'counting' => __('Counting…', 'gps-courses'),
                'error'    => __('Something went wrong. Please try again.', 'gps-courses'),
                'sending'  => __('Sending…', 'gps-courses'),
                /* translators: %s: number of people */
                'seeN'     => __('See the %s people', 'gps-courses'),
                /* translators: %s: number of people */
                'sendN'    => __('Send to %s people…', 'gps-courses'),
                /* translators: %s: number of people */
                'confirm'  => __('Send this email to %s people now? This cannot be undone.', 'gps-courses'),
                'yes'      => __('Yes, send it', 'gps-courses'),
                'cancel'   => __('Cancel', 'gps-courses'),
                'nobody'   => __('Nobody to send to with these settings.', 'gps-courses'),
                'unsaved'  => __('Save the course first: the topics you changed are used once saved.', 'gps-courses'),
                'colName'  => __('Person', 'gps-courses'),
                'colWhy'   => __('Why', 'gps-courses'),
                'colRole'  => __('Role', 'gps-courses'),
                'confirmMerge'   => __('Merge? Everyone who picked this topic moves to the other one. This cannot be undone.', 'gps-courses'),
                'confirmArchive' => __('Archive? It disappears from the forms; its history stays in the reports.', 'gps-courses'),
                'moved'    => __('Order changed. Save the order to apply it.', 'gps-courses'),
                /* translators: %s: number of people */
                'leftOut'  => __('(%s left out)', 'gps-courses'),
            ],
        ];
    }

    public static function render_event_tab($post) {
        $post_id = (int) $post->ID;
        if (!$post_id || 'auto-draft' === get_post_status($post_id)) {
            echo '<p class="gps-tab-intro">' . esc_html__('Save the course first. Its topics and the people interested in them show here.', 'gps-courses') . '</p>';
            return;
        }
        $active   = Audience_Topics::active();
        $override = Audience_Topics::has_override($post_id);
        $auto     = Audience_Topics::auto_topics($post_id);
        $current  = Audience_Topics::course_topics($post_id);
        $names    = [];
        foreach ($current as $tid) {
            $names[] = Audience_Topics::topic_name($tid);
        }
        $ready    = self::ready() && Audience_Signup::ready();
        $can_send = current_user_can('manage_options'); // announcing is for admins; editors still set the topics
        $targets  = self::targets($post_id);
        $target   = self::default_target($post_id);
        $leave    = self::default_leave_out();
        $aud      = $ready && $can_send ? self::audience($post_id, $target, $leave, true) : null; // cached list: fast page load
        $count    = $aud ? count($aud['people']) : 0;
        $preview  = add_query_arg(['action' => 'gps_announce_preview', 'post_id' => $post_id, 'target' => $target, 'nonce' => wp_create_nonce(self::NONCE)], admin_url('admin-ajax.php'));
        wp_nonce_field(self::COURSE_NONCE, self::COURSE_NONCE);
        ?>
        <div class="gps-ann" data-gps-ann data-post="<?php echo (int) $post_id; ?>">
            <p class="gps-tab-intro"><?php esc_html_e('The course\'s topics decide who hears about it: people who picked these topics, bought courses on them or signed up on their topic page. Announce new dates to them from here.', 'gps-courses'); ?></p>

            <section class="gps-ann__box" aria-labelledby="gps-ann-topics-h">
                <h3 id="gps-ann-topics-h"><?php esc_html_e('Topics', 'gps-courses'); ?></h3>
                <p class="gps-ann__current">
                    <?php esc_html_e('Topics of this course:', 'gps-courses'); ?>
                    <?php if ($names) : ?>
                        <strong><?php echo esc_html(implode(' · ', $names)); ?></strong>
                    <?php else : ?>
                        <em><?php esc_html_e('none yet', 'gps-courses'); ?></em>
                    <?php endif; ?>
                    <span class="gps-ann__mode"><?php echo $override ? esc_html__('(set by hand)', 'gps-courses') : esc_html__('(automatic)', 'gps-courses'); ?></span>
                </p>
                <details class="gps-ann__change"<?php echo $override ? ' open' : ''; ?>>
                    <summary><?php esc_html_e('Change', 'gps-courses'); ?></summary>
                    <fieldset>
                        <legend class="screen-reader-text"><?php esc_html_e('How the topics are set', 'gps-courses'); ?></legend>
                        <label class="gps-ann__radio"><input type="radio" name="gps_audience_mode" value="auto"<?php checked(!$override); ?> data-gps-ann-mode> <?php esc_html_e('Automatic: from the course tags, title and tagline', 'gps-courses'); ?></label>
                        <label class="gps-ann__radio"><input type="radio" name="gps_audience_mode" value="manual"<?php checked($override); ?> data-gps-ann-mode> <?php esc_html_e('Choose by hand', 'gps-courses'); ?></label>
                    </fieldset>
                    <fieldset class="gps-ann__topics" data-gps-ann-topics>
                        <legend><?php esc_html_e('Topics', 'gps-courses'); ?></legend>
                        <?php foreach ($active as $tid => $t) : ?>
                            <label>
                                <input type="checkbox" name="gps_audience_topics[]" value="<?php echo esc_attr($tid); ?>"<?php checked(in_array($tid, $current, true)); ?><?php disabled(!$override); ?>>
                                <?php echo esc_html($t['name']); ?>
                                <?php if (in_array($tid, $auto, true)) : ?><span class="gps-ann__auto"><?php esc_html_e('detected', 'gps-courses'); ?></span><?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <p class="description"><?php esc_html_e('Saved with the course (Update). Topics, their tags and words are managed in GPS Courses › Settings › Topics and roles.', 'gps-courses'); ?> <a href="<?php echo esc_url(Settings::url('audience')); ?>"><?php esc_html_e('Open', 'gps-courses'); ?></a></p>
                </details>
            </section>

            <section class="gps-ann__box" aria-labelledby="gps-ann-h">
                <h3 id="gps-ann-h"><?php esc_html_e('Announce these dates to interested people', 'gps-courses'); ?></h3>
                <?php if (!$can_send) : ?>
                    <p class="description"><?php esc_html_e('Only administrators can announce courses.', 'gps-courses'); ?></p>
                <?php elseif (!$ready) : ?>
                    <p class="gps-ann__warn"><?php esc_html_e('The audience tables are missing. Update the plugin (or use "Repair tables") to create them.', 'gps-courses'); ?></p>
                <?php else : ?>
                    <?php if (count($targets) > 1) : ?>
                        <p><label><?php esc_html_e('Dates to announce', 'gps-courses'); ?>
                            <select data-gps-ann-target>
                                <?php foreach ($targets as $tid => $label) : ?>
                                    <option value="<?php echo (int) $tid; ?>"<?php selected($target, $tid); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label></p>
                    <?php else : ?>
                        <input type="hidden" value="<?php echo (int) $target; ?>" data-gps-ann-target>
                        <p class="description"><?php
                            /* translators: %s: dates */
                            echo esc_html(sprintf(__('Dates: %s', 'gps-courses'), (string) reset($targets)));
                        ?></p>
                    <?php endif; ?>

                    <div class="gps-ann__kpis" aria-live="polite">
                        <div class="gps-ann__kpi"><span><?php esc_html_e('Asked for dates of this course', 'gps-courses'); ?></span><strong data-gps-ann-n="interest"><?php echo esc_html(number_format_i18n($aud['interest'])); ?></strong><small><?php esc_html_e('always included', 'gps-courses'); ?></small></div>
                        <div class="gps-ann__kpi"><span><?php esc_html_e('Interested in its topics', 'gps-courses'); ?></span><strong data-gps-ann-n="topics"><?php echo esc_html(number_format_i18n($aud['topics'])); ?></strong><small><?php esc_html_e('with consent to be emailed', 'gps-courses'); ?></small></div>
                        <div class="gps-ann__kpi is-final"><span><?php esc_html_e('Will receive it', 'gps-courses'); ?></span><strong data-gps-ann-n="final"><?php echo esc_html(number_format_i18n($count)); ?></strong><small><?php esc_html_e('after removing the people below', 'gps-courses'); ?></small></div>
                    </div>

                    <fieldset class="gps-ann__leave">
                        <legend><?php esc_html_e('Leave out', 'gps-courses'); ?></legend>
                        <label><input type="checkbox" checked disabled>
                            <?php esc_html_e('People already emailed automatically about these dates', 'gps-courses'); ?>
                            <span class="gps-ann__ex" data-gps-ann-ex="auto"><?php echo $aud['excluded']['auto'] ? esc_html(sprintf(/* translators: %s: number */ __('(%s left out)', 'gps-courses'), number_format_i18n($aud['excluded']['auto']))) : ''; ?></span>
                        </label>
                        <?php foreach (self::leave_out_options() as $k => $label) : ?>
                            <label><input type="checkbox" value="<?php echo esc_attr($k); ?>" data-gps-ann-leave<?php checked(in_array($k, $leave, true)); ?>>
                                <?php echo esc_html($label); ?>
                                <span class="gps-ann__ex" data-gps-ann-ex="<?php echo esc_attr($k); ?>"><?php echo $aud['excluded'][$k] ? esc_html(sprintf(/* translators: %s: number */ __('(%s left out)', 'gps-courses'), number_format_i18n($aud['excluded'][$k]))) : ''; ?></span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>

                    <div class="gps-ann__preview">
                        <span class="gps-ann__eyebrow"><?php esc_html_e('Email preview', 'gps-courses'); ?></span>
                        <?php $sample = Emails::render(self::KEY, ['course' => Emails::course_facts($target)['title'], 'dates' => Emails::plain(Course_Stage::date_range($target))]); ?>
                        <strong data-gps-ann-subject><?php echo esc_html($sample['subject']); ?></strong>
                        <span><?php esc_html_e('The GPS email layout with the course card (dates, CE, price, seats left), a "Register" button and a one-click unsubscribe link. The greeting names the topic that matched.', 'gps-courses'); ?>
                            <a href="<?php echo esc_url($preview); ?>" target="_blank" rel="noopener" data-gps-ann-preview><?php esc_html_e('Open the preview', 'gps-courses'); ?></a> ·
                            <a href="<?php echo esc_url(admin_url('admin.php?page=gps-emails')); ?>"><?php esc_html_e('Edit the texts', 'gps-courses'); ?></a></span>
                    </div>

                    <div class="gps-ann__actions">
                        <button type="button" class="button-link" data-gps-ann-list<?php disabled(!$count); ?>><?php echo esc_html(sprintf(/* translators: %s: number */ __('See the %s people', 'gps-courses'), number_format_i18n($count))); ?></button>
                        <span class="gps-ann__buttons">
                            <button type="button" class="button" data-gps-ann-test><?php esc_html_e('Send me a test', 'gps-courses'); ?></button>
                            <button type="button" class="button button-primary" data-gps-ann-send data-count="<?php echo (int) $count; ?>"<?php disabled(!$count); ?>><?php echo esc_html(sprintf(/* translators: %s: number */ __('Send to %s people…', 'gps-courses'), number_format_i18n($count))); ?></button>
                        </span>
                    </div>
                    <div class="gps-ann__confirm" data-gps-ann-confirm hidden role="alertdialog" aria-live="assertive"></div>
                    <p class="gps-ann__status" data-gps-ann-status role="status" aria-live="polite"></p>
                    <div class="gps-ann__people" data-gps-ann-people hidden></div>
                    <p class="description"><?php esc_html_e('Sending asks for confirmation with the final count. Emails go out in batches of 40 through the site\'s mail; unsubscribed and suppressed addresses are checked again right before each email. Changed topics count once the course is saved.', 'gps-courses'); ?></p>
                <?php endif; ?>
            </section>

            <?php if ($ready && $can_send) : $history = self::history($post_id); ?>
            <section class="gps-ann__box" aria-labelledby="gps-ann-hist-h">
                <h3 id="gps-ann-hist-h"><?php esc_html_e('Announcements sent', 'gps-courses'); ?></h3>
                <?php if (!$history) : ?>
                    <p class="description"><?php esc_html_e('None yet.', 'gps-courses'); ?></p>
                <?php else : ?>
                    <ul class="gps-ann__history">
                        <?php foreach ($history as $h) : ?>
                            <li>
                                <span>
                                    <strong><?php echo esc_html(date_i18n('M j, Y g:i A', strtotime($h['created_at']))); ?></strong> ·
                                    <?php echo esc_html(sprintf(/* translators: 1: sent, 2: recipients */ __('%1$s of %2$s sent', 'gps-courses'), number_format_i18n($h['sent']), number_format_i18n($h['recipients']))); ?>
                                    <?php if ('sent' !== $h['status']) : ?><em>(<?php echo esc_html('queued' === $h['status'] || 'sending' === $h['status'] ? __('sending', 'gps-courses') : $h['status']); ?>)</em><?php endif; ?>
                                    <?php if ($h['unconfirmed']) : ?> · <?php echo esc_html(sprintf(/* translators: %s: number */ __('%s not confirmed', 'gps-courses'), number_format_i18n($h['unconfirmed']))); ?><?php endif; ?>
                                    <?php if ($h['failed']) : ?> · <?php echo esc_html(sprintf(/* translators: %s: number */ __('%s failed', 'gps-courses'), number_format_i18n($h['failed']))); ?><?php endif; ?>
                                    <br><small><?php echo esc_html($h['subject']); ?></small>
                                </span>
                                <span><?php echo esc_html(sprintf(/* translators: %s: number of people */ _n('%s registered after it', '%s registered after it', $h['after'], 'gps-courses'), number_format_i18n($h['after']))); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
            <?php endif; ?>
        </div>
        <?php
    }

    /* ============================================================
     * AJAX (course editor)
     * ============================================================ */

    /** Checks + the posted course, dates and leave-out boxes. */
    protected static function request() {
        check_ajax_referer(self::NONCE, 'nonce');
        $post_id = isset($_REQUEST['post_id']) ? absint($_REQUEST['post_id']) : 0;
        if (!current_user_can('manage_options') || !$post_id || !current_user_can('edit_post', $post_id) || 'gps_event' !== get_post_type($post_id)) {
            wp_send_json_error(['message' => __('You are not allowed to do this.', 'gps-courses')], 403);
        }
        if (!self::ready()) {
            wp_send_json_error(['message' => __('The announcement tables are missing.', 'gps-courses')]);
        }
        $targets = self::targets($post_id);
        $target  = isset($_REQUEST['target']) ? absint($_REQUEST['target']) : 0;
        $target  = isset($targets[$target]) ? $target : self::default_target($post_id);
        $leave   = [];
        if (isset($_REQUEST['leave']) && is_array($_REQUEST['leave'])) {
            foreach (wp_unslash($_REQUEST['leave']) as $k) {
                $k = sanitize_key($k);
                if (isset(self::leave_out_options()[$k])) {
                    $leave[] = $k;
                }
            }
        }
        return [$post_id, $target, $leave];
    }

    public static function ajax_count() {
        list($post_id, $target, $leave) = self::request();
        $aud  = self::audience($post_id, $target, $leave);
        $data = [
            'interest' => $aud['interest'],
            'topics'   => $aud['topics'],
            'final'    => count($aud['people']),
            'excluded' => $aud['excluded'],
            'subject'  => Emails::render(self::KEY, ['course' => Emails::course_facts($target)['title'], 'dates' => Emails::plain(Course_Stage::date_range($target))])['subject'],
        ];
        if (!empty($_POST['list'])) {
            $people = [];
            foreach (array_slice(array_values($aud['people']), 0, 1000) as $r) {
                $people[] = [
                    'name'  => $r['name'],
                    'email' => $r['email'],
                    'why'   => 'interest' === $r['reason'] ? __('Asked for dates', 'gps-courses') : Audience_Topics::topic_name($r['topic']),
                    'role'  => '' !== $r['role'] ? Audience_Topics::role_name($r['role']) : '',
                ];
            }
            $data['people'] = $people;
        }
        wp_send_json_success($data);
    }

    public static function ajax_test() {
        list($post_id, $target) = self::request();
        $user   = wp_get_current_user();
        $topics = Audience_Topics::course_topics($post_id);
        $ok = self::send_parts(self::email_parts([
            'email'  => $user->user_email,
            'name'   => $user->first_name ?: $user->display_name,
            'reason' => 'topic',
            'topic'  => $topics ? $topics[0] : '',
            'test'   => true,
        ], $target), true);
        if (!$ok) {
            wp_send_json_error(['message' => __('The test email could not be sent. Check the site email settings.', 'gps-courses')]);
        }
        /* translators: %s: email address */
        wp_send_json_success(['message' => sprintf(__('Test sent to %s.', 'gps-courses'), $user->user_email)]);
    }

    public static function ajax_send() {
        list($post_id, $target, $leave) = self::request();
        $expected = isset($_POST['expected']) ? absint($_POST['expected']) : -1;
        $id = self::queue($post_id, $target, $leave, $expected);
        if (is_wp_error($id)) {
            $data = $id->get_error_data();
            wp_send_json_error(['message' => $id->get_error_message(), 'count' => is_array($data) && isset($data['count']) ? (int) $data['count'] : null]);
        }
        wp_send_json_success([
            /* translators: %s: number of people */
            'message' => sprintf(__('Queued for %s people. The emails go out in batches over the next minutes; reload the page to see the progress.', 'gps-courses'), number_format_i18n($expected)),
        ]);
    }

    /** GET: the email as a recipient would see it (the current admin as recipient). */
    public static function ajax_preview() {
        list($post_id, $target) = self::request();
        $user   = wp_get_current_user();
        $topics = Audience_Topics::course_topics($post_id);
        $parts  = self::email_parts([
            'email'  => $user->user_email,
            'name'   => $user->first_name ?: $user->display_name,
            'reason' => 'topic',
            'topic'  => $topics ? $topics[0] : '',
            'test'   => true,
        ], $target);
        if (!$parts) {
            wp_die(esc_html__('No preview available.', 'gps-courses'));
        }
        $mail = Emails::render(self::KEY, $parts['vars'], $parts['blocks'], $parts['opts']);
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        echo $mail['html']; // full email document built from escaped parts
        exit;
    }
}
