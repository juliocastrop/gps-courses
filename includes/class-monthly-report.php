<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Monthly report data (read only).
 *
 * GET /wp-json/gps-courses/v1/monthly-report?month=YYYY-MM (manage_options;
 * Application Password). One JSON with the site's own figures for a calendar
 * month, for the monthly client report: course sales (same numbers as
 * Reports, test orders excluded, $0 = complimentary), leads and new contacts,
 * GIA activity, AI Search Standard scores and a software snapshot (to list
 * updates by comparing two months). Reads only (Report_Data::overview() keeps
 * its usual transient cache). Test emails (Test_Orders patterns) are left out.
 */
class Monthly_Report {

    public static function init() {
        add_action('rest_api_init', [__CLASS__, 'routes']);
    }

    public static function routes() {
        register_rest_route('gps-courses/v1', '/monthly-report', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest'],
            'permission_callback' => function () {
                return current_user_can('manage_options');
            },
            'args'                => [
                'month' => ['type' => 'string', 'required' => true, 'pattern' => '^\d{4}-(0[1-9]|1[0-2])$'],
            ],
        ]);
    }

    public static function rest(\WP_REST_Request $req) {
        $month = (string) $req->get_param('month');
        $start = $month . '-01';
        $end   = gmdate('Y-m-t', strtotime($start . ' 12:00:00'));
        nocache_headers();
        return rest_ensure_response(self::build($start, $end));
    }

    /** Everything for [start, end] (Y-m-d, site time). */
    public static function build($start, $end) {
        $part = function ($fn) {
            try {
                return call_user_func($fn);
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
        };
        return [
            'period'       => ['start' => $start, 'end' => $end, 'generated_at' => current_time('c'), 'timezone' => wp_timezone_string()],
            'sales'        => $part(function () use ($start, $end) { return self::sales($start, $end); }),
            'leads'        => $part(function () use ($start, $end) { return self::leads($start, $end); }),
            'gia'          => $part(function () use ($start, $end) { return self::gia($start, $end); }),
            'ai_search'    => $part(function () { return self::ai_search(); }),
            'software'     => $part(function () { return self::software(); }),
        ];
    }

    /** Course sales, seats, attendance, CE credits, certificates (Report_Data). */
    public static function sales($start, $end) {
        $range = Report_Data::range('custom', $start, $end);
        $o     = Report_Data::overview($range);
        $keep  = ['id', 'title', 'start', 'end', 'state', 'seats', 'comp', 'checked', 'revenue', 'capacity', 'waitlist', 'rate', 'sales_in_range'];
        $courses = [];
        foreach ((array) $o['courses'] as $r) {
            $courses[] = array_intersect_key((array) $r, array_flip($keep));
        }
        $by_course = [];
        foreach ((array) $o['revenue']['by_course'] as $id => $amount) {
            $by_course[] = ['id' => (int) $id, 'title' => html_entity_decode(get_the_title((int) $id), ENT_QUOTES, 'UTF-8'), 'revenue' => round((float) $amount, 2)];
        }
        $rev = $o['revenue'];
        unset($rev['by_course']);
        $prev = $o['revenue_prev'];
        unset($prev['by_course']);
        return [
            'range'        => ['start' => $range['start'], 'end' => $range['end'], 'prev_start' => $range['prev_start'], 'prev_end' => $range['prev_end']],
            'currency'     => get_woocommerce_currency(),
            'revenue'      => $rev,
            'revenue_prev' => $prev,
            'by_course'    => $by_course,
            'seats'        => $o['seats'],
            'seats_prev'   => $o['seats_prev'],
            'attendance'   => $o['attendance'],
            'credits'      => $o['credits'],
            'credits_prev' => $o['credits_prev'],
            'certificates' => $o['certificates'],
            'refunds'      => $o['refunds'],
            'refunds_prev' => $o['refunds_prev'],
            'courses'      => $courses, // per-run figures are lifetime totals of each run, not the month's
            'courses_note' => 'seats, comp, checked, revenue and rate per course are lifetime totals of that course run; monthly figures are revenue, by_course and seats',
            'seminars'     => $o['seminars'],
            'excluded'     => $o['excluded'],
        ];
    }

    /** New accounts, topic sign-ups, interest/waitlist entries, contact form, seminar registrations. */
    public static function leads($start, $end) {
        global $wpdb;
        $from = $start . ' 00:00:00';
        $to   = $end . ' 23:59:59';
        $out  = [];

        // WordPress stores user_registered in UTC
        $ufrom = get_gmt_from_date($from);
        $uto   = get_gmt_from_date($to);
        $staff = ['administrator', 'editor', 'author', 'shop_manager'];
        $new = 0;
        foreach (get_users(['date_query' => [['after' => $ufrom, 'before' => $uto, 'inclusive' => true, 'column' => 'user_registered']], 'fields' => ['ID', 'user_email']]) as $u) {
            $roles = (array) get_userdata($u->ID)->roles;
            if (array_intersect($roles, $staff) || (class_exists(__NAMESPACE__ . '\\Test_Orders') && Test_Orders::email_matches($u->user_email))) {
                continue;
            }
            $new++;
        }
        $out['new_accounts'] = $new;

        $t = $wpdb->prefix . 'gps_topic_signups';
        if (self::has_table($t)) {
            // People (distinct emails) with a confirmed (active) topic sign-up made in the month; pending = unconfirmed guests
            $out['topic_signups']         = self::count_emails($wpdb->prepare("SELECT DISTINCT email FROM $t WHERE topic_id <> '*' AND status = 'active' AND created_at BETWEEN %s AND %s", $from, $to));
            $out['topic_signups_pending'] = self::count_emails($wpdb->prepare("SELECT DISTINCT email FROM $t WHERE topic_id <> '*' AND status = 'pending' AND created_at BETWEEN %s AND %s", $from, $to));
            $out['unsubscribes']          = self::count_emails($wpdb->prepare("SELECT DISTINCT email FROM $t WHERE status = 'unsubscribed' AND unsubscribed_at BETWEEN %s AND %s", $from, $to));
        }
        $t = $wpdb->prefix . 'gps_waitlist';
        if (self::has_table($t)) {
            $out['waitlist_and_interest'] = self::count_emails($wpdb->prepare("SELECT email FROM $t WHERE created_at BETWEEN %s AND %s", $from, $to));
        }
        $t = $wpdb->prefix . 'gps_seminar_waitlist';
        if (self::has_table($t)) {
            $out['seminar_waitlist'] = self::count_emails($wpdb->prepare("SELECT email FROM $t WHERE created_at BETWEEN %s AND %s", $from, $to));
        }
        $t = $wpdb->prefix . 'gps_seminar_registrations';
        if (self::has_table($t)) {
            $out['seminar_registrations'] = self::count_emails($wpdb->prepare("SELECT u.user_email FROM $t r LEFT JOIN {$wpdb->users} u ON u.ID = r.user_id WHERE r.status <> 'cancelled' AND r.registration_date BETWEEN %s AND %s", $from, $to));
        }
        // Fluent Forms submissions per published form (contact form)
        $t = $wpdb->prefix . 'fluentform_submissions';
        $f = $wpdb->prefix . 'fluentform_forms';
        if (self::has_table($t) && self::has_table($f)) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT s.form_id, f.title, COUNT(*) AS n FROM $t s JOIN $f f ON f.id = s.form_id WHERE s.created_at BETWEEN %s AND %s AND s.status NOT IN ('trashed','spam') GROUP BY s.form_id, f.title",
                $from, $to
            ));
            $out['form_submissions'] = array_map(function ($r) {
                return ['form_id' => (int) $r->form_id, 'title' => $r->title, 'count' => (int) $r->n];
            }, (array) $rows);
        }
        return $out;
    }

    /** GIA: chats, abandoned-cart recovery, AI usage. */
    public static function gia($start, $end) {
        global $wpdb;
        $from = $start . ' 00:00:00';
        $to   = $end . ' 23:59:59';
        $out  = ['installed' => defined('WCRP_VERSION'), 'version' => defined('WCRP_VERSION') ? WCRP_VERSION : null];

        $s = $wpdb->prefix . 'wcrp_chat_sessions';
        if (self::has_table($s)) {
            // Same "conversation" as GIA's dashboard: a visitor message or a request for the team
            $ho   = $wpdb->prefix . 'wcrp_chat_handoffs';
            $conv = 'is_test = 0 AND (user_message_count > 0' . (self::has_table($ho) ? " OR EXISTS (SELECT 1 FROM $ho ch WHERE ch.session_id = $s.session_id)" : '') . ')';
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT COUNT(*) AS sessions, COALESCE(SUM(user_message_count),0) AS questions, COALESCE(SUM(unanswered_count),0) AS unanswered
                 FROM $s WHERE {$conv} AND started_at BETWEEN %s AND %s",
                $from, $to
            ));
            // Orders GIA attributes to a chat (reg_order_id), each order once, as on GIA's dashboard
            $reg = $wpdb->get_row($wpdb->prepare(
                "SELECT COUNT(*) AS orders, COALESCE(SUM(total),0) AS order_total FROM (
                    SELECT reg_order_id, MAX(reg_total) AS total FROM $s
                    WHERE {$conv} AND reg_order_id IS NOT NULL AND reg_order_id > 0 AND started_at BETWEEN %s AND %s
                    GROUP BY reg_order_id) x",
                $from, $to
            ));
            $out['chat'] = [
                'conversations'        => (int) $row->sessions,
                'visitor_messages'     => (int) $row->questions,
                'unanswered_questions' => (int) $row->unanswered,
                'orders_after_chat'    => (int) $reg->orders,
                'order_value'          => round((float) $reg->order_total, 2),
                'counted_by'           => 'chats started in the month with a visitor message or a request for the team (as on GIA dashboard); test chats excluded',
            ];
            $out['chat']['top_pages'] = array_map(function ($r) {
                return ['page' => $r->page_title, 'conversations' => (int) $r->n];
            }, (array) $wpdb->get_results($wpdb->prepare(
                "SELECT page_title, COUNT(*) AS n FROM $s WHERE {$conv} AND started_at BETWEEN %s AND %s GROUP BY page_title ORDER BY n DESC LIMIT 5",
                $from, $to
            )));
        }
        // Chat replies that failed (GIA logs them as assistant messages flagged is_error)
        $mt = $wpdb->prefix . 'wcrp_chat_messages';
        if (self::has_table($mt) && self::has_table($s)) {
            $errs = $wpdb->get_results($wpdb->prepare(
                "SELECT m.created_at, LEFT(m.content, 160) AS msg FROM $mt m JOIN $s cs ON cs.session_id = m.session_id
                 WHERE m.role = 'assistant' AND m.is_error = 1 AND cs.is_test = 0 AND m.created_at BETWEEN %s AND %s ORDER BY m.created_at DESC LIMIT 10",
                $from, $to
            ));
            $out['chat_errors'] = [
                'count'  => (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM $mt m JOIN $s cs ON cs.session_id = m.session_id WHERE m.role = 'assistant' AND m.is_error = 1 AND cs.is_test = 0 AND m.created_at BETWEEN %s AND %s",
                    $from, $to
                )),
                'latest' => array_map(function ($r) {
                    return ['at' => $r->created_at, 'message' => wp_strip_all_tags($r->msg)];
                }, (array) $errs),
            ];
        }
        $c = $wpdb->prefix . 'wcrp_abandoned_carts';
        if (self::has_table($c)) {
            $out['carts'] = [
                'abandoned'       => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $c WHERE abandoned_at BETWEEN %s AND %s", $from, $to)),
                'abandoned_value' => round((float) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(cart_total),0) FROM $c WHERE abandoned_at BETWEEN %s AND %s", $from, $to)), 2),
                'recovered'       => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $c WHERE status = 'recovered' AND order_id > 0 AND recovered_at BETWEEN %s AND %s", $from, $to)),
                'recovered_value' => round((float) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(cart_total),0) FROM $c WHERE status = 'recovered' AND order_id > 0 AND recovered_at BETWEEN %s AND %s", $from, $to)), 2),
            ];
        }
        $h = $wpdb->prefix . 'wcrp_email_history';
        if (self::has_table($h)) {
            $out['reminder_emails'] = [
                'sent'    => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $h WHERE status IN ('sent','opened','clicked') AND sent_at BETWEEN %s AND %s", $from, $to)),
                'opened'  => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $h WHERE status IN ('opened','clicked') AND sent_at BETWEEN %s AND %s", $from, $to)),
                'clicked' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $h WHERE status = 'clicked' AND sent_at BETWEEN %s AND %s", $from, $to)),
            ];
        }
        $usage = function_exists('wcrp_ai_usage') ? wcrp_ai_usage() : null;
        $key   = substr($start, 0, 7);
        if (is_array($usage) && isset($usage[$key]) && is_array($usage[$key])) {
            $m = $usage[$key];
            $out['ai_usage'] = [
                'calls'         => (int) ($m['calls'] ?? 0),
                'errors'        => (int) ($m['errors'] ?? 0),
                'input_tokens'  => (int) ($m['input_tokens'] ?? 0),
                'output_tokens' => (int) ($m['output_tokens'] ?? 0),
                'by_source'     => isset($m['sources']) && is_array($m['sources']) ? array_map('intval', $m['sources']) : [],
            ];
        }
        return $out;
    }

    /** AI Search Standard: current scores of every checked page/course. */
    public static function ai_search() {
        $ids = AI_Search_Score::targets();
        $scores = [];
        foreach ($ids as $id) {
            $v = get_post_meta($id, AI_Search_Score::META_SCORE, true);
            if ('' !== (string) $v) {
                $scores[] = (int) $v;
            }
        }
        $th = AI_Search_Score::threshold();
        return [
            'pages'         => count($ids),
            'scored'        => count($scores),
            'average'       => $scores ? round(array_sum($scores) / count($scores), 1) : null,
            'at_or_above'   => count(array_filter($scores, function ($s) use ($th) { return $s >= $th; })),
            'threshold'     => $th,
            'last_weekly'   => ($t = (int) get_option('gpsc_ais_last_run', 0)) ? wp_date('c', $t) : null,
        ];
    }

    /** Versions now (compare two months to list updates). */
    public static function software() {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $active  = (array) get_option('active_plugins', []);
        $plugins = [];
        foreach (get_plugins() as $file => $p) {
            $plugins[] = ['file' => $file, 'name' => $p['Name'], 'version' => $p['Version'], 'active' => in_array($file, $active, true)];
        }
        $theme = wp_get_theme();
        return [
            'wordpress' => get_bloginfo('version'),
            'php'       => PHP_VERSION,
            'theme'     => ['name' => $theme->get('Name'), 'version' => $theme->get('Version')],
            'plugins'   => $plugins,
        ];
    }

    /** Count the emails a query returns, leaving out test addresses (Test_Orders patterns). */
    private static function count_emails($sql) {
        global $wpdb;
        $n = 0;
        foreach ((array) $wpdb->get_col($sql) as $email) {
            if (class_exists(__NAMESPACE__ . '\\Test_Orders') && '' !== (string) $email && Test_Orders::email_matches($email)) {
                continue;
            }
            $n++;
        }
        return $n;
    }

    private static function has_table($table) {
        global $wpdb;
        return $table === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    }
}
