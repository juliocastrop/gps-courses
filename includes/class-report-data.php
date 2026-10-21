<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Report data layer for GPS Courses › Reports and the Exports center.
 *
 * Pure reads returning arrays; nothing here prints. Every date is a site-local
 * Y-m-d (ticket, ledger and certificate dates are stored site-local; order
 * dates come from WooCommerce in the site timezone).
 *
 * Definitions (the dashboard shows these numbers, keep them in sync with the UI):
 *
 *  - GPS line: an order line that is a course ticket, a Monthly Seminar
 *    enrollment or a single seminar session (Receipts::describe_item(), plus
 *    any line that issued GPS tickets).
 *  - Paid GPS order: status completed or processing, at least one GPS line,
 *    not a test order (Test_Orders). $0 orders are paid (complimentary seats).
 *  - Order date: date paid, falling back to date created.
 *  - Revenue: sum of the GPS line totals (after discounts, before tax) of paid
 *    GPS orders whose order date is in the range, minus what was refunded on
 *    those lines (line-level refunds; an amount-only refund is spread over the
 *    order's lines by their share of the order total). Editions roll up into
 *    their course (Editions::of()).
 *  - Seats sold: valid tickets (status 'valid') of paid GPS orders, by ticket
 *    created_at in the range. Complimentary seats: those whose line total is 0.
 *  - Attendance rate (past courses only): for course runs (an edition, or a
 *    course without editions) whose end date (fallback start) is before today
 *    and inside the range, checked-in counted tickets / counted tickets.
 *    Never above 100%.
 *  - CE credits: ledger rows by awarded_at in the range; earned = sum of the
 *    positive rows, revoked = absolute sum of the negative rows, net = earned −
 *    revoked. Seminar credits: source seminar / session_individual, or a row
 *    whose event is a gps_seminar.
 *  - Certificates issued: generated_at in the range; sent: certificate_sent_at set.
 *  - Refunds & cancellations: non-test GPS orders with a refund dated in the
 *    range, or cancelled with their last change in the range; amount = GPS
 *    share of the refunds dated in the range.
 *  - Waitlist / interest list: rows waiting right now (ticket_type_id 0 =
 *    interest list "notify me about the next dates").
 *
 * Heavy pieces (the order summaries, the overview) are cached in transients
 * for 10 minutes under a generation number that bust() bumps on order,
 * refund and test-flag changes ("Refresh" on the dashboard bumps it too).
 */
class Report_Data {

    const GEN_OPT         = 'gpsc_report_gen';
    const TTL             = 600;
    const PAID            = ['completed', 'processing'];
    const SEMINAR_SOURCES = ['seminar', 'session_individual'];
    const PRESETS         = ['30d', 'quarter', '12m', 'ytd', 'custom'];

    /** @var array per-request memo */
    protected static $memo = [];

    public static function init() {
        foreach (['woocommerce_new_order', 'woocommerce_order_status_changed', 'woocommerce_order_refunded',
                  'woocommerce_refund_deleted', 'woocommerce_trash_order', 'woocommerce_delete_order', 'woocommerce_untrash_order'] as $hook) {
            add_action($hook, [__CLASS__, 'bust'], 99, 0);
        }
    }

    /* ============================================================
     * Cache
     * ============================================================ */

    /** Invalidate every cached report (next read rebuilds). */
    public static function bust() {
        self::$memo = [];
        update_option(self::GEN_OPT, self::gen() + 1, false);
    }

    protected static function gen() {
        return max(1, (int) get_option(self::GEN_OPT, 1));
    }

    protected static function cache_key($key) {
        return 'gpsc_rd_' . md5(self::gen() . '|' . GPSC_VERSION . '|' . $key);
    }

    protected static function cached($key, $build) {
        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }
        $tkey = self::cache_key($key);
        $hit  = get_transient($tkey);
        if (is_array($hit)) {
            return self::$memo[$key] = $hit;
        }
        $value = call_user_func($build);
        set_transient($tkey, $value, self::TTL);
        return self::$memo[$key] = $value;
    }

    /* ============================================================
     * Range
     * ============================================================ */

    /** @return array<string,string> preset => label */
    public static function preset_labels() {
        return [
            '30d'     => __('30 days', 'gps-courses'),
            'quarter' => __('Quarter', 'gps-courses'),
            '12m'     => __('12 months', 'gps-courses'),
            'ytd'     => __('Year to date', 'gps-courses'),
            'custom'  => __('Custom', 'gps-courses'),
        ];
    }

    /**
     * A reporting range and the matching previous period.
     *
     *  - 30d: the last 30 days (today included), previous: the 30 days before;
     *  - quarter: this calendar quarter to today, previous: the last quarter to the same day;
     *  - 12m: the 1st of the month 11 months ago to today, previous: the same days a year earlier;
     *  - ytd: Jan 1 to today, previous: the same days last year;
     *  - custom: $from..$to (swapped when reversed), previous: as many days just before.
     *
     * @return array{preset:string,start:string,end:string,prev_start:string,prev_end:string,days:int,label:string,prev_label:string,daily:bool}
     */
    public static function range($preset = '12m', $from = '', $to = '', $today = null) {
        $today  = $today ?: current_time('Y-m-d');
        $preset = in_array($preset, self::PRESETS, true) ? $preset : '12m';
        $t      = new \DateTimeImmutable($today);

        if ('custom' === $preset) {
            $from = self::clean_date($from);
            $to   = self::clean_date($to);
            if ('' === $from || '' === $to) {
                $preset = '12m';
            } else {
                if ($from > $to) {
                    list($from, $to) = [$to, $from];
                }
                $s    = new \DateTimeImmutable($from);
                $e    = new \DateTimeImmutable($to);
                $days = (int) $s->diff($e)->days + 1;
                $pe   = $s->modify('-1 day');
                $ps   = $pe->modify('-' . ($days - 1) . ' days');
                return self::range_out($preset, $s, $e, $ps, $pe);
            }
        }

        switch ($preset) {
            case '30d':
                $s  = $t->modify('-29 days');
                $ps = $s->modify('-30 days');
                $pe = $s->modify('-1 day');
                break;
            case 'quarter':
                $q  = (int) floor(((int) $t->format('n') - 1) / 3);
                $s  = new \DateTimeImmutable($t->format('Y') . '-' . sprintf('%02d', $q * 3 + 1) . '-01');
                $ps = $s->modify('-3 months');
                $pe = self::same_offset($ps, $s, $t, $s->modify('-1 day'));
                break;
            case 'ytd':
                $s  = new \DateTimeImmutable($t->format('Y') . '-01-01');
                $ps = $s->modify('-1 year');
                $pe = self::minus_year($t);
                break;
            case '12m':
            default:
                $s  = new \DateTimeImmutable($t->format('Y-m') . '-01');
                $s  = $s->modify('-11 months');
                $ps = $s->modify('-1 year');
                $pe = self::minus_year($t);
                break;
        }
        return self::range_out($preset, $s, $t, $ps, $pe);
    }

    /** The day as far into the previous period as $today is into the current one (capped). */
    protected static function same_offset($prev_start, $start, $today, $cap) {
        $offset = (int) $start->diff($today)->days;
        $d = $prev_start->modify('+' . $offset . ' days');
        return $d > $cap ? $cap : $d;
    }

    protected static function minus_year($d) {
        // Feb 29 → Feb 28
        $y = (int) $d->format('Y') - 1;
        $m = (int) $d->format('n');
        $day = min((int) $d->format('j'), (int) date('t', mktime(0, 0, 0, $m, 1, $y)));
        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $m, $day));
    }

    protected static function range_out($preset, $s, $e, $ps, $pe) {
        $days = (int) $s->diff($e)->days + 1;
        return [
            'preset'     => $preset,
            'start'      => $s->format('Y-m-d'),
            'end'        => $e->format('Y-m-d'),
            'prev_start' => $ps->format('Y-m-d'),
            'prev_end'   => $pe->format('Y-m-d'),
            'days'       => $days,
            'daily'      => $days <= 31,
            'label'      => Account_Dashboard::date_range($s->format('Y-m-d'), $e->format('Y-m-d')),
            'prev_label' => Account_Dashboard::date_range($ps->format('Y-m-d'), $pe->format('Y-m-d')),
        ];
    }

    /** Range from the request (?range=, &from=, &to=). */
    public static function range_from_request() {
        $preset = isset($_GET['range']) ? sanitize_key(wp_unslash($_GET['range'])) : '12m';
        $from   = isset($_GET['from']) ? sanitize_text_field(wp_unslash($_GET['from'])) : '';
        $to     = isset($_GET['to']) ? sanitize_text_field(wp_unslash($_GET['to'])) : '';
        return self::range($preset, $from, $to);
    }

    public static function clean_date($value) {
        $value = substr(trim((string) $value), 0, 10);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return '';
        }
        return $value;
    }

    protected static function in($date, $start, $end) {
        $d = substr((string) $date, 0, 10);
        return '' !== $d && $d >= $start && $d <= $end;
    }

    /* ============================================================
     * Orders
     * ============================================================ */

    /**
     * Every order with at least one GPS line, summarized (cached).
     *
     * @return array<int,array> order id => summary {
     *     id, number, status, test, created, paid, date, modified, email, name, phone,
     *     total, payment, coupons, edit_url, gps_total, net,
     *     lines: item id => {kind, run, master, name, qty, total, refunded, ticket_type},
     *     refunds: list of {date, amount, lines: item id => amount}
     * }
     */
    public static function orders() {
        return self::cached('orders', function () {
            $out = [];
            if (!function_exists('wc_get_orders')) {
                return $out;
            }
            $ticket_lines = self::ticket_lines();
            $statuses = function_exists('wc_get_order_statuses') ? array_keys(wc_get_order_statuses()) : ['wc-completed', 'wc-processing', 'wc-refunded', 'wc-cancelled', 'wc-on-hold', 'wc-pending', 'wc-failed'];
            $statuses = array_values(array_diff($statuses, ['wc-checkout-draft', 'checkout-draft']));
            $page = 1;
            do {
                $batch = wc_get_orders([
                    'limit'   => 100,
                    'page'    => $page,
                    'type'    => 'shop_order',
                    'status'  => $statuses,
                    'orderby' => 'ID',
                    'order'   => 'ASC',
                ]);
                foreach ((array) $batch as $order) {
                    $sum = self::summarize_order($order, $ticket_lines);
                    if ($sum) {
                        $out[$sum['id']] = $sum;
                    }
                }
                $page++;
            } while (is_array($batch) && count($batch) === 100 && $page < 500);
            return $out;
        });
    }

    /** order item id => [event id, ticket type id] of the GPS tickets (one query). */
    protected static function ticket_lines() {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT order_item_id, MAX(event_id) AS event_id, MAX(ticket_type_id) AS ticket_type_id FROM {$wpdb->prefix}gps_tickets WHERE order_item_id > 0 GROUP BY order_item_id");
        $map = [];
        foreach ((array) $rows as $r) {
            $map[(int) $r->order_item_id] = [(int) $r->event_id, (int) $r->ticket_type_id];
        }
        return $map;
    }

    /**
     * One order's GPS summary, or null when it has no GPS line.
     *
     * @param \WC_Order $order
     * @param array     $ticket_lines from ticket_lines()
     */
    public static function summarize_order($order, array $ticket_lines = []) {
        if (!is_object($order) || !method_exists($order, 'get_items') || (method_exists($order, 'get_type') && 'shop_order' !== $order->get_type())) {
            return null;
        }
        $lines = [];
        foreach ($order->get_items('line_item') as $item_id => $item) {
            $line = self::classify_line($item, (int) $item_id, $ticket_lines);
            if ($line) {
                $lines[(int) $item_id] = $line;
            }
        }
        if (!$lines) {
            return null;
        }

        $created = $order->get_date_created();
        $paid    = $order->get_date_paid();
        $mod     = $order->get_date_modified();
        $total   = (float) $order->get_total();
        $gps_total = 0.0;
        foreach ($lines as $l) {
            $gps_total += $l['total'];
        }

        // Refunds on the GPS lines
        $refunds = [];
        foreach ((array) $order->get_refunds() as $refund) {
            $by_line = [];
            $on_items = 0.0; // what the refund puts on its own items (lines, fees, shipping, tax)
            foreach ($refund->get_items(['line_item', 'fee', 'shipping']) as $ritem) {
                $on_items += abs((float) $ritem->get_total()) + (method_exists($ritem, 'get_total_tax') ? abs((float) $ritem->get_total_tax()) : 0);
                $orig = (int) $ritem->get_meta('_refunded_item_id');
                if (isset($lines[$orig])) {
                    $by_line[$orig] = (isset($by_line[$orig]) ? $by_line[$orig] : 0) + abs((float) $ritem->get_total());
                }
            }
            // The rest of the amount (amount-only refunds, or items with a quantity
            // but no totals): spread over the GPS lines by their share of the order total
            $rest = abs((float) $refund->get_amount()) - $on_items;
            if ($rest > 0.005 && $total > 0) {
                foreach ($lines as $lid => $l) {
                    if ($l['total'] > 0) {
                        $by_line[$lid] = (isset($by_line[$lid]) ? $by_line[$lid] : 0) + $rest * ($l['total'] / $total);
                    }
                }
            }
            if (!$by_line) {
                continue;
            }
            $rdate = $refund->get_date_created();
            $refunds[] = [
                'date'   => $rdate ? $rdate->date('Y-m-d') : ($created ? $created->date('Y-m-d') : ''),
                'amount' => round(array_sum($by_line), 2),
                'lines'  => $by_line,
            ];
            foreach ($by_line as $lid => $amt) {
                $lines[$lid]['refunded'] = min($lines[$lid]['total'], round($lines[$lid]['refunded'] + $amt, 2));
            }
        }

        $net = 0.0;
        foreach ($lines as $l) {
            $net += $l['total'] - $l['refunded'];
        }

        $id = (int) $order->get_id();
        return [
            'id'       => $id,
            'number'   => (string) $order->get_order_number(),
            'status'   => (string) $order->get_status(),
            'test'     => 'yes' === $order->get_meta(Test_Orders::META, true),
            'created'  => $created ? $created->date('Y-m-d H:i:s') : '',
            'paid'     => $paid ? $paid->date('Y-m-d H:i:s') : '',
            'date'     => $paid ? $paid->date('Y-m-d') : ($created ? $created->date('Y-m-d') : ''),
            'modified' => $mod ? $mod->date('Y-m-d') : ($created ? $created->date('Y-m-d') : ''),
            'email'    => (string) $order->get_billing_email(),
            'name'     => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'phone'    => (string) $order->get_billing_phone(),
            'total'    => round($total, 2),
            'payment'  => (string) $order->get_payment_method_title(),
            'coupons'  => implode(', ', (array) $order->get_coupon_codes()),
            'edit_url' => method_exists($order, 'get_edit_order_url') ? (string) $order->get_edit_order_url() : admin_url('post.php?post=' . $id . '&action=edit'),
            'customer' => (int) $order->get_customer_id(),
            'gps_total' => round($gps_total, 2),
            'net'      => round($net, 2),
            'lines'    => $lines,
            'refunds'  => $refunds,
        ];
    }

    /**
     * What a line is for the reports, or null for a non-GPS line.
     *
     * @return array{kind:string,run:int,master:int,name:string,qty:int,total:float,refunded:float,ticket_type:int}|null
     */
    protected static function classify_line($item, $item_id, array $ticket_lines) {
        $kind = '';
        $run  = 0;
        $tt   = (int) $item->get_meta('_gps_ticket_type_id');
        if (isset($ticket_lines[$item_id])) {
            $kind = 'course';
            $run  = $ticket_lines[$item_id][0];
            $tt   = $tt ?: $ticket_lines[$item_id][1];
        } else {
            $info = Receipts::describe_item($item);
            if (in_array($info['type'], ['course', 'seminar', 'session'], true)) {
                $kind = $info['type'];
                $run  = (int) $info['id'];
            } elseif ((int) $item->get_meta('_gps_event_id') > 0) {
                $kind = 'course'; // course since deleted
                $run  = (int) $item->get_meta('_gps_event_id');
            } else {
                // Single seminar session whose individual sales were switched off later
                // (describe_item() only finds sessions still on sale)
                $seminar = self::session_seminar_for_product((int) $item->get_product_id());
                if ($seminar) {
                    $kind = 'session';
                    $run  = $seminar;
                }
            }
            if ('course' === $kind && $tt) {
                $tt_event = (int) get_post_meta($tt, '_gps_event_id', true);
                if ($tt_event) {
                    $run = $tt_event; // the edition the ticket type sells
                }
            }
        }
        if ('' === $kind) {
            return null;
        }
        $master = 'course' === $kind ? (Editions::of($run) ?: $run) : $run;
        return [
            'kind'        => $kind,
            'run'         => $run,
            'master'      => $master,
            'name'        => (string) $item->get_name(),
            'qty'         => max(1, (int) $item->get_quantity()),
            'total'       => round((float) $item->get_total(), 2),
            'refunded'    => 0.0,
            'ticket_type' => $tt,
        ];
    }

    /**
     * Seminar of a single-session product, whether or not its individual sales
     * are still enabled: the session's individual_product_id, else the
     * product's _gps_session_individual_id / _gps_seminar_session_id meta.
     */
    public static function session_seminar_for_product($product_id) {
        if (!$product_id) {
            return 0;
        }
        if (!isset(self::$memo['sessions'])) {
            global $wpdb;
            $map = ['product' => [], 'session' => []];
            foreach ((array) $wpdb->get_results("SELECT id, seminar_id, individual_product_id FROM {$wpdb->prefix}gps_seminar_sessions") as $r) {
                $map['session'][(int) $r->id] = (int) $r->seminar_id;
                if (!empty($r->individual_product_id)) {
                    $map['product'][(int) $r->individual_product_id] = (int) $r->seminar_id;
                }
            }
            self::$memo['sessions'] = $map;
        }
        $map = self::$memo['sessions'];
        if (isset($map['product'][$product_id])) {
            return $map['product'][$product_id];
        }
        foreach (['_gps_session_individual_id', '_gps_seminar_session_id'] as $key) {
            $sid = (int) get_post_meta($product_id, $key, true);
            if ($sid && isset($map['session'][$sid])) {
                return $map['session'][$sid];
            }
        }
        return 0;
    }

    public static function is_paid(array $order) {
        return in_array($order['status'], self::PAID, true) && empty($order['test']);
    }

    /* ============================================================
     * Tickets
     * ============================================================ */

    /**
     * Every course ticket with its first check-in and its certificate (one query).
     *
     * @return object[] gps_tickets rows + checked_in_at, check_in_method, cert_id, cert_generated_at, cert_sent_at
     */
    public static function tickets() {
        if (isset(self::$memo['tickets'])) {
            return self::$memo['tickets'];
        }
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT t.*, a.checked_in_at, a.check_in_method,
                    c.id AS cert_id, c.generated_at AS cert_generated_at, c.certificate_sent_at AS cert_sent_at
             FROM {$wpdb->prefix}gps_tickets t
             LEFT JOIN (SELECT ticket_id, MIN(checked_in_at) AS checked_in_at, MIN(check_in_method) AS check_in_method
                        FROM {$wpdb->prefix}gps_attendance GROUP BY ticket_id) a ON a.ticket_id = t.id
             LEFT JOIN {$wpdb->prefix}gps_certificates c ON c.ticket_id = t.id
             ORDER BY t.created_at ASC, t.id ASC"
        );
        return self::$memo['tickets'] = (array) $rows;
    }

    /** The order summary of a ticket, or null. */
    public static function ticket_order($ticket) {
        $orders = self::orders();
        $oid = (int) $ticket->order_id;
        return isset($orders[$oid]) ? $orders[$oid] : null;
    }

    /** Valid ticket of a paid, non-test GPS order: what "seats sold" counts. */
    public static function ticket_counts($ticket) {
        if ('valid' !== $ticket->status) {
            return false;
        }
        $o = self::ticket_order($ticket);
        return $o && self::is_paid($o);
    }

    /** Price of one seat (line total / quantity, before refunds), null when unknown. */
    public static function ticket_price($ticket) {
        $o = self::ticket_order($ticket);
        $iid = (int) $ticket->order_item_id;
        if (!$o || !isset($o['lines'][$iid])) {
            return null;
        }
        $l = $o['lines'][$iid];
        return round($l['total'] / max(1, $l['qty']), 2);
    }

    public static function ticket_is_comp($ticket) {
        $p = self::ticket_price($ticket);
        return null !== $p && abs($p) < 0.005;
    }

    /* ============================================================
     * Course runs
     * ============================================================ */

    /**
     * Every course run: an edition, a course without editions, and for a course
     * with editions the tickets attached to the course itself ("earlier dates").
     * Undated courses are included (they were missing from the old report).
     *
     * @return array<string,array> key => {key, id, master, legacy, title, edition, start, end, state, status, ids}
     */
    public static function runs($today = null) {
        $today = $today ?: current_time('Y-m-d');
        $memo  = 'runs|' . $today;
        if (isset(self::$memo[$memo])) {
            return self::$memo[$memo];
        }
        $posts = get_posts([
            'post_type'              => 'gps_event',
            'post_status'            => ['publish', 'future', 'draft', 'pending', 'private'],
            'numberposts'            => -1,
            'orderby'                => 'ID',
            'order'                  => 'ASC',
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
            Editions::QUERY_VAR      => true,
        ]);
        $with_tickets = [];
        foreach (self::tickets() as $t) {
            $with_tickets[(int) $t->event_id] = true;
        }
        $runs = [];
        foreach ((array) $posts as $p) {
            $id = (int) $p->ID;
            $is_master = Editions::is_master($id);
            if ($is_master && empty($with_tickets[$id])) {
                continue;
            }
            if (!$is_master && empty($with_tickets[$id]) && !in_array($p->post_status, ['publish', 'future', 'private'], true)) {
                continue; // drafts with nothing sold
            }
            $master = Editions::of($id) ?: $id;
            list($start, $end) = Course_Stage::dates($id);
            $title = $master !== $id ? get_the_title($master) : $p->post_title;
            $run = [
                'key'     => $is_master ? $id . '-legacy' : (string) $id,
                'id'      => $id,
                'master'  => $master,
                'legacy'  => $is_master,
                'title'   => html_entity_decode(wp_strip_all_tags((string) $title), ENT_QUOTES, 'UTF-8'),
                'edition' => Editions::of($id) ? Editions::edition_label($id) : '',
                'start'   => $is_master ? '' : $start,
                'end'     => $is_master ? '' : $end,
                'status'  => $p->post_status,
                'ids'     => [$id],
            ];
            $run['state'] = $is_master ? 'past' : self::run_state($run['start'], $run['end'], $today);
            $runs[$run['key']] = $run;
        }
        return self::$memo[$memo] = $runs;
    }

    /** past | current | upcoming | undated */
    public static function run_state($start, $end, $today) {
        if ('' === $start) {
            return 'undated';
        }
        $end = $end ?: $start;
        if ($end < $today) {
            return 'past';
        }
        return $start > $today ? 'upcoming' : 'current';
    }

    /** ticket type id => [event id, title, quantity|null], every ticket type (one query + meta cache). */
    public static function ticket_types() {
        if (isset(self::$memo['tt'])) {
            return self::$memo['tt'];
        }
        $posts = get_posts([
            'post_type'              => 'gps_ticket',
            'post_status'            => ['publish', 'draft', 'private', 'future', 'pending'],
            'numberposts'            => -1,
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
        ]);
        $out = [];
        foreach ((array) $posts as $p) {
            $q = get_post_meta($p->ID, '_gps_ticket_quantity', true);
            $out[(int) $p->ID] = [
                'event'   => (int) get_post_meta($p->ID, '_gps_event_id', true),
                'title'   => html_entity_decode((string) $p->post_title, ENT_QUOTES, 'UTF-8'),
                'qty'     => ('' === $q || false === $q) ? null : (int) $q,
                'publish' => 'publish' === $p->post_status,
            ];
        }
        return self::$memo['tt'] = $out;
    }

    /**
     * Seats on sale for a run: sum of its published ticket types' quantities
     * (same rule as Tickets::get_ticket_stock(): an empty quantity = unlimited).
     *
     * @return int|null null = unlimited / no ticket types
     */
    public static function capacity($event_id) {
        $total = 0;
        $any   = false;
        foreach (self::ticket_types() as $tt) {
            if ($tt['event'] !== (int) $event_id || !$tt['publish']) {
                continue;
            }
            $any = true;
            if (null === $tt['qty']) {
                return null;
            }
            $total += $tt['qty'];
        }
        return $any ? $total : null;
    }

    /** event id => waiting rows on its sold-out waitlist. */
    protected static function waitlist_by_event() {
        if (isset(self::$memo['wl'])) {
            return self::$memo['wl'];
        }
        global $wpdb;
        $rows = $wpdb->get_results("SELECT event_id, COUNT(*) AS n FROM {$wpdb->prefix}gps_waitlist WHERE status = 'waiting' AND ticket_type_id > 0 GROUP BY event_id");
        $out = [];
        foreach ((array) $rows as $r) {
            $out[(int) $r->event_id] = (int) $r->n;
        }
        return self::$memo['wl'] = $out;
    }

    /**
     * Lifetime figures of every run (all sales of the run, whatever the range).
     *
     * @return array<string,array> run key => run + {seats, comp, revenue, checked, rate, capacity, certs, waitlist, sales_in_range}
     */
    public static function run_stats($today = null, $range = null) {
        $today = $today ?: current_time('Y-m-d');
        $runs  = self::runs($today);
        $by_event = [];
        foreach ($runs as $key => $r) {
            $by_event[$r['id']] = $key;
            $runs[$key] += ['seats' => 0, 'comp' => 0, 'revenue' => 0.0, 'checked' => 0, 'certs' => 0, 'sales_in_range' => false];
        }
        foreach (self::tickets() as $t) {
            $eid = (int) $t->event_id;
            if (!isset($by_event[$eid]) || !self::ticket_counts($t)) {
                continue;
            }
            $k = $by_event[$eid];
            $runs[$k]['seats']++;
            if (self::ticket_is_comp($t)) {
                $runs[$k]['comp']++;
            }
            if (!empty($t->checked_in_at)) {
                $runs[$k]['checked']++;
            }
            if (!empty($t->cert_id)) {
                $runs[$k]['certs']++;
            }
            if ($range && self::in($t->created_at, $range['start'], $range['end'])) {
                $runs[$k]['sales_in_range'] = true;
            }
        }
        foreach (self::orders() as $o) {
            if (!self::is_paid($o)) {
                continue;
            }
            foreach ($o['lines'] as $l) {
                if ('course' === $l['kind'] && isset($by_event[$l['run']])) {
                    $runs[$by_event[$l['run']]]['revenue'] += $l['total'] - $l['refunded'];
                }
            }
        }
        $wl = self::waitlist_by_event();
        foreach ($runs as $k => $r) {
            $runs[$k]['revenue']  = round($r['revenue'], 2);
            $runs[$k]['capacity'] = $r['legacy'] ? null : self::capacity($r['id']);
            $runs[$k]['waitlist'] = isset($wl[$r['id']]) ? $wl[$r['id']] : 0;
            // No rate before the course, nor for an undated course nobody checked in to yet
            $runs[$k]['rate']     = ('upcoming' === $r['state'] || $r['seats'] < 1 || ('undated' === $r['state'] && !$r['checked'])) ? null : min(1, $r['checked'] / $r['seats']);
        }
        return $runs;
    }

    /* ============================================================
     * Overview
     * ============================================================ */

    /** Everything the overview shows, for a range (cached). */
    public static function overview(array $range, $today = null) {
        $today = $today ?: current_time('Y-m-d');
        return self::cached('overview|' . $range['start'] . '|' . $range['end'] . '|' . $today, function () use ($range, $today) {
            $cur  = self::revenue($range['start'], $range['end']);
            $prev = self::revenue($range['prev_start'], $range['prev_end']);
            $seats      = self::seats($range['start'], $range['end']);
            $seats_prev = self::seats($range['prev_start'], $range['prev_end']);
            $credits      = self::credits($range['start'], $range['end']);
            $credits_prev = self::credits($range['prev_start'], $range['prev_end']);
            $refunds      = self::refunds($range['start'], $range['end']);
            $refunds_prev = self::refunds($range['prev_start'], $range['prev_end']);
            $runs = self::run_stats($today, $range);

            // Attendance: past runs that ended inside the range
            $att = ['checked' => 0, 'seats' => 0, 'runs' => 0];
            foreach ($runs as $r) {
                if ($r['legacy'] || 'past' !== $r['state'] || !self::in($r['end'] ?: $r['start'], $range['start'], $range['end']) || $r['seats'] < 1) {
                    continue;
                }
                $att['checked'] += $r['checked'];
                $att['seats']   += $r['seats'];
                $att['runs']++;
            }
            $att['rate'] = $att['seats'] > 0 ? min(1, $att['checked'] / $att['seats']) : null;

            // Course table: runs taking place in the range, still to come, undated, or sold in the range
            $rows = [];
            foreach ($runs as $r) {
                $overlap = '' !== $r['start'] && $r['start'] <= $range['end'] && ($r['end'] ?: $r['start']) >= $range['start'];
                if ($overlap || in_array($r['state'], ['upcoming', 'current', 'undated'], true) || $r['sales_in_range']) {
                    if ('undated' === $r['state'] && !$r['seats'] && 'publish' !== $r['status']) {
                        continue;
                    }
                    $rows[] = $r;
                }
            }
            usort($rows, function ($a, $b) {
                $da = $a['start'] ?: '9999';
                $db = $b['start'] ?: '9999';
                return $da === $db ? strcmp($a['title'], $b['title']) : strcmp($db, $da);
            });

            return [
                'revenue'      => $cur,
                'revenue_prev' => $prev,
                'seats'        => $seats,
                'seats_prev'   => $seats_prev,
                'attendance'   => $att,
                'credits'      => $credits,
                'credits_prev' => $credits_prev,
                'certificates' => self::certificates($range['start'], $range['end']),
                'refunds'      => $refunds,
                'refunds_prev' => $refunds_prev,
                'series'       => self::series($range),
                'mix'          => self::mix($cur),
                'courses'      => $rows,
                'seminars'     => self::seminars($range, $today),
                'demand'       => self::demand(),
                'qr'           => self::qr($range),
                'excluded'     => self::excluded($range),
            ];
        });
    }

    /**
     * Revenue of paid GPS orders dated in [start, end].
     *
     * @return array{total:float,courses:float,seminars:float,orders:int,by_course:array<int,float>}
     */
    public static function revenue($start, $end) {
        $out = ['total' => 0.0, 'courses' => 0.0, 'seminars' => 0.0, 'orders' => 0, 'by_course' => []];
        foreach (self::orders() as $o) {
            if (!self::is_paid($o) || !self::in($o['date'], $start, $end)) {
                continue;
            }
            $out['orders']++;
            foreach ($o['lines'] as $l) {
                $net = $l['total'] - $l['refunded'];
                $out['total'] += $net;
                if ('course' === $l['kind']) {
                    $out['courses'] += $net;
                    $m = (int) $l['master'];
                    $out['by_course'][$m] = (isset($out['by_course'][$m]) ? $out['by_course'][$m] : 0) + $net;
                } else {
                    $out['seminars'] += $net;
                }
            }
        }
        $out['total']    = round($out['total'], 2);
        $out['courses']  = round($out['courses'], 2);
        $out['seminars'] = round($out['seminars'], 2);
        arsort($out['by_course']);
        return $out;
    }

    /** Seats sold (and complimentary seats) by ticket created_at in [start, end]. */
    public static function seats($start, $end) {
        $out = ['sold' => 0, 'comp' => 0];
        foreach (self::tickets() as $t) {
            if (!self::in($t->created_at, $start, $end) || !self::ticket_counts($t)) {
                continue;
            }
            $out['sold']++;
            if (self::ticket_is_comp($t)) {
                $out['comp']++;
            }
        }
        return $out;
    }

    /**
     * Who got a course / seminar only through test orders: "user|event" keys
     * whose tickets, registrations and session tickets all come from test
     * orders. Ledger rows and seminar certificates of these pairs are left out.
     *
     * @return array<string,true>
     */
    public static function test_pairs() {
        if (isset(self::$memo['test_pairs'])) {
            return self::$memo['test_pairs'];
        }
        global $wpdb;
        $test = array_flip(self::test_order_ids());
        $real = [];
        $only = [];
        $add = function ($uid, $eid, $oid) use (&$real, &$only, $test) {
            if (!$uid || !$eid) {
                return;
            }
            $key = (int) $uid . '|' . (int) $eid;
            if ($oid && isset($test[(int) $oid])) {
                $only[$key] = true;
            } else {
                $real[$key] = true;
            }
        };
        foreach (self::tickets() as $t) {
            $uid = !empty($t->designated_attendee_id) ? (int) $t->designated_attendee_id : (int) $t->user_id;
            $add($uid, (int) $t->event_id, (int) $t->order_id);
            if ((int) $t->user_id !== $uid) {
                $add((int) $t->user_id, (int) $t->event_id, (int) $t->order_id);
            }
        }
        if ($test) {
            foreach ((array) $wpdb->get_results("SELECT user_id, seminar_id, order_id FROM {$wpdb->prefix}gps_seminar_registrations") as $r) {
                $add((int) $r->user_id, (int) $r->seminar_id, (int) $r->order_id);
            }
            foreach ((array) $wpdb->get_results("SELECT user_id, seminar_id, order_id FROM {$wpdb->prefix}gps_session_tickets") as $r) {
                $add((int) $r->user_id, (int) $r->seminar_id, (int) $r->order_id);
            }
        }
        return self::$memo['test_pairs'] = array_diff_key($only, $real);
    }

    /** Is a ledger row / seminar certificate only there because of a test order? */
    public static function is_test_pair($user_id, $event_id) {
        $pairs = self::test_pairs();
        return isset($pairs[(int) $user_id . '|' . (int) $event_id]);
    }

    /** Is a course certificate's ticket from a test order? */
    public static function is_test_ticket($ticket_id) {
        if (!isset(self::$memo['ticket_ix'])) {
            $ix = [];
            foreach (self::tickets() as $t) {
                $ix[(int) $t->id] = $t;
            }
            self::$memo['ticket_ix'] = $ix;
        }
        $ix = self::$memo['ticket_ix'];
        if (!isset($ix[(int) $ticket_id])) {
            return false;
        }
        $o = self::ticket_order($ix[(int) $ticket_id]);
        return $o && !empty($o['test']);
    }

    /** Is a certificate row from a test order? (course: its ticket; seminar: the user's registration) */
    public static function is_test_certificate($row) {
        if (!empty($row->ticket_id)) {
            return self::is_test_ticket((int) $row->ticket_id);
        }
        return self::is_test_pair((int) $row->user_id, (int) $row->event_id);
    }

    /** CE credits by awarded_at in [start, end]: earned, revoked, net; courses vs seminars. Test-order credits left out. */
    public static function credits($start, $end) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT l.user_id, l.event_id, l.source, p.post_type,
                    SUM(CASE WHEN l.credits > 0 THEN l.credits ELSE 0 END) AS earned,
                    SUM(CASE WHEN l.credits < 0 THEN -l.credits ELSE 0 END) AS revoked
             FROM {$wpdb->prefix}gps_ce_ledger l
             LEFT JOIN {$wpdb->posts} p ON p.ID = l.event_id
             WHERE l.awarded_at >= %s AND l.awarded_at <= %s
             GROUP BY l.user_id, l.event_id, l.source, p.post_type",
            $start . ' 00:00:00',
            $end . ' 23:59:59'
        ));
        $out = ['earned' => 0.0, 'revoked' => 0.0, 'net' => 0.0, 'courses' => 0.0, 'seminars' => 0.0];
        foreach ((array) $rows as $r) {
            if (self::is_test_pair($r->user_id, $r->event_id)) {
                continue;
            }
            $earned  = (float) $r->earned;
            $revoked = (float) $r->revoked;
            $out['earned']  += $earned;
            $out['revoked'] += $revoked;
            $seminar = in_array((string) $r->source, self::SEMINAR_SOURCES, true) || 'gps_seminar' === (string) $r->post_type;
            $out[$seminar ? 'seminars' : 'courses'] += $earned - $revoked;
        }
        $out['net'] = $out['earned'] - $out['revoked'];
        foreach ($out as $k => $v) {
            $out[$k] = round($v, 2);
        }
        return $out;
    }

    /** Certificates generated in [start, end] (courses = with a ticket, seminars = without), test orders left out. */
    public static function certificates($start, $end) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ticket_id, user_id, event_id, certificate_sent_at
             FROM {$wpdb->prefix}gps_certificates
             WHERE generated_at >= %s AND generated_at <= %s",
            $start . ' 00:00:00',
            $end . ' 23:59:59'
        ));
        $out = ['issued' => 0, 'sent' => 0, 'seminars' => 0];
        foreach ((array) $rows as $r) {
            if (self::is_test_certificate($r)) {
                continue;
            }
            $out['issued']++;
            $out['sent']     += empty($r->certificate_sent_at) ? 0 : 1;
            $out['seminars'] += empty($r->ticket_id) ? 1 : 0;
        }
        return $out;
    }

    /** Refunded / cancelled non-test GPS orders in [start, end]. */
    public static function refunds($start, $end) {
        $out = ['orders' => 0, 'refunded' => 0, 'cancelled' => 0, 'amount' => 0.0];
        foreach (self::orders() as $o) {
            if (!empty($o['test'])) {
                continue;
            }
            $hit = false;
            $amount = 0.0;
            foreach ($o['refunds'] as $r) {
                if (self::in($r['date'], $start, $end)) {
                    $amount += $r['amount'];
                    $hit = true;
                }
            }
            if ($hit) {
                $out['refunded']++;
                $out['amount'] += $amount;
            } elseif ('cancelled' === $o['status'] && self::in($o['modified'], $start, $end)) {
                $out['cancelled']++;
                $hit = true;
            }
            if ($hit) {
                $out['orders']++;
            }
        }
        $out['amount'] = round($out['amount'], 2);
        return $out;
    }

    /**
     * Revenue buckets for the chart: days when the range is 31 days or less, months otherwise.
     *
     * @return array<int,array{key:string,label:string,courses:float,seminars:float,total:float}>
     */
    public static function series(array $range) {
        $buckets = [];
        $s = new \DateTimeImmutable($range['start']);
        $e = new \DateTimeImmutable($range['end']);
        if ($range['daily']) {
            for ($d = $s; $d <= $e; $d = $d->modify('+1 day')) {
                $buckets[$d->format('Y-m-d')] = ['key' => $d->format('Y-m-d'), 'label' => date_i18n('M j', $d->getTimestamp() + 43200), 'courses' => 0.0, 'seminars' => 0.0, 'total' => 0.0];
            }
        } else {
            for ($d = $s->modify('first day of this month'); $d <= $e; $d = $d->modify('+1 month')) {
                $buckets[$d->format('Y-m')] = ['key' => $d->format('Y-m'), 'label' => date_i18n('M Y', $d->getTimestamp() + 43200), 'courses' => 0.0, 'seminars' => 0.0, 'total' => 0.0];
            }
        }
        foreach (self::orders() as $o) {
            if (!self::is_paid($o) || !self::in($o['date'], $range['start'], $range['end'])) {
                continue;
            }
            $k = $range['daily'] ? $o['date'] : substr($o['date'], 0, 7);
            if (!isset($buckets[$k])) {
                continue;
            }
            foreach ($o['lines'] as $l) {
                $net = $l['total'] - $l['refunded'];
                $buckets[$k]['course' === $l['kind'] ? 'courses' : 'seminars'] += $net;
                $buckets[$k]['total'] += $net;
            }
        }
        foreach ($buckets as $k => $b) {
            $buckets[$k]['courses']  = round($b['courses'], 2);
            $buckets[$k]['seminars'] = round($b['seminars'], 2);
            $buckets[$k]['total']    = round($b['total'], 2);
        }
        return array_values($buckets);
    }

    /** "Where revenue comes from": courses (editions rolled up) + Monthly Seminars, top 6 + Other. */
    public static function mix(array $revenue) {
        $items = [];
        foreach ($revenue['by_course'] as $master => $amount) {
            if (abs($amount) < 0.005) {
                continue;
            }
            $title = $master ? get_the_title($master) : '';
            $items[] = [
                'name'   => '' !== $title ? html_entity_decode(wp_strip_all_tags($title), ENT_QUOTES, 'UTF-8') : __('(deleted course)', 'gps-courses'),
                'amount' => round($amount, 2),
                'kind'   => 'course',
                'id'     => (int) $master,
            ];
        }
        $top = array_slice($items, 0, 6);
        $rest = array_slice($items, 6);
        if ($rest) {
            $sum = 0.0;
            foreach ($rest as $r) {
                $sum += $r['amount'];
            }
            /* translators: %d: number of courses */
            $top[] = ['name' => sprintf(_n('%d other course', '%d other courses', count($rest), 'gps-courses'), count($rest)), 'amount' => round($sum, 2), 'kind' => 'course', 'id' => 0];
        }
        if (abs($revenue['seminars']) >= 0.005) {
            $top[] = ['name' => __('Monthly Seminars', 'gps-courses'), 'amount' => $revenue['seminars'], 'kind' => 'seminar', 'id' => 0];
        }
        return $top;
    }

    /** Monthly Seminars card: active members, revenue in range, last / next session. */
    public static function seminars(array $range, $today = null) {
        global $wpdb;
        $today = $today ?: current_time('Y-m-d');
        $test  = array_flip(self::test_order_ids());
        $regs  = $wpdb->get_results("SELECT id, seminar_id, order_id, status FROM {$wpdb->prefix}gps_seminar_registrations");
        $active = 0;
        $by_seminar = [];
        foreach ((array) $regs as $r) {
            if ('active' !== $r->status || ($r->order_id && isset($test[(int) $r->order_id]))) {
                continue;
            }
            $active++;
            $sid = (int) $r->seminar_id;
            $by_seminar[$sid] = (isset($by_seminar[$sid]) ? $by_seminar[$sid] : 0) + 1;
        }
        $rev = self::revenue($range['start'], $range['end']);

        $last = $wpdb->get_row($wpdb->prepare(
            "SELECT id, seminar_id, session_number, session_date FROM {$wpdb->prefix}gps_seminar_sessions WHERE session_date <= %s ORDER BY session_date DESC, id DESC LIMIT 1",
            $today
        ));
        $next = $wpdb->get_row($wpdb->prepare(
            "SELECT id, seminar_id, session_number, session_date FROM {$wpdb->prefix}gps_seminar_sessions WHERE session_date > %s ORDER BY session_date ASC, id ASC LIMIT 1",
            $today
        ));
        $last_out = null;
        if ($last) {
            $reg_order = [];
            foreach ((array) $regs as $r) {
                $reg_order[(int) $r->id] = (int) $r->order_id;
            }
            $members = 0;
            foreach ((array) $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT registration_id FROM {$wpdb->prefix}gps_seminar_attendance WHERE session_id = %d AND attended = 1",
                (int) $last->id
            )) as $reg_id) {
                $oid = isset($reg_order[(int) $reg_id]) ? $reg_order[(int) $reg_id] : 0;
                if (!$oid || !isset($test[$oid])) {
                    $members++;
                }
            }
            $singles = 0;
            foreach ((array) $wpdb->get_col($wpdb->prepare(
                "SELECT order_id FROM {$wpdb->prefix}gps_session_tickets WHERE session_id = %d AND checked_in_at IS NOT NULL AND status <> 'cancelled'",
                (int) $last->id
            )) as $oid) {
                if (!$oid || !isset($test[(int) $oid])) {
                    $singles++;
                }
            }
            $base = isset($by_seminar[(int) $last->seminar_id]) ? $by_seminar[(int) $last->seminar_id] : 0;
            $last_out = [
                'date'     => (string) $last->session_date,
                'number'   => (int) $last->session_number,
                'members'  => $members,
                'singles'  => $singles,
                'rate'     => $base > 0 ? min(1, $members / $base) : null,
            ];
        }
        return [
            'active'  => $active,
            'revenue' => $rev['seminars'],
            'last'    => $last_out,
            'next'    => $next ? ['date' => (string) $next->session_date, 'number' => (int) $next->session_number] : null,
        ];
    }

    /** Waiting now on sold-out waitlists, course interest lists and the seminar waitlist. */
    public static function demand() {
        global $wpdb;
        return [
            'waitlist' => Waitlist::get_waitlist_count(0, 0, 'waiting', 'waitlist'),
            'interest' => Waitlist::get_waitlist_count(0, 0, 'waiting', 'interest'),
            'seminar'  => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_waitlist WHERE status = 'waiting'"),
        ];
    }

    /** Promotional QR: all-time and in-range human scans, top QR in the range. */
    public static function qr(array $range) {
        global $wpdb;
        $all = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gps_qr_scans WHERE is_bot = 0");
        $period = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_qr_scans WHERE is_bot = 0 AND scanned_at >= %s AND scanned_at <= %s",
            $range['start'] . ' 00:00:00',
            $range['end'] . ' 23:59:59'
        ));
        $top = $wpdb->get_row($wpdb->prepare(
            "SELECT post_id, COUNT(*) AS n FROM {$wpdb->prefix}gps_qr_scans WHERE is_bot = 0 AND scanned_at >= %s AND scanned_at <= %s GROUP BY post_id ORDER BY n DESC LIMIT 1",
            $range['start'] . ' 00:00:00',
            $range['end'] . ' 23:59:59'
        ));
        return [
            'all'    => $all,
            'period' => $period,
            'top'    => $top ? ['title' => html_entity_decode((string) get_the_title((int) $top->post_id), ENT_QUOTES, 'UTF-8'), 'n' => (int) $top->n] : null,
        ];
    }

    /** Test orders left out in the range and complimentary seats counted. */
    public static function excluded(array $range) {
        $tests = 0;
        foreach (self::orders() as $o) {
            if (!empty($o['test']) && self::in($o['date'], $range['start'], $range['end'])) {
                $tests++;
            }
        }
        $seats = self::seats($range['start'], $range['end']);
        return ['test_orders' => $tests, 'comp_seats' => $seats['comp']];
    }

    /** IDs of test orders among the GPS orders (no extra query). */
    public static function test_order_ids() {
        $ids = [];
        foreach (self::orders() as $o) {
            if (!empty($o['test'])) {
                $ids[] = (int) $o['id'];
            }
        }
        return $ids;
    }

    /**
     * Trend of a figure vs the previous period.
     *
     * @return array{dir:string,pct:float|null}
     */
    public static function trend($cur, $prev) {
        $cur = (float) $cur;
        $prev = (float) $prev;
        if (abs($prev) < 0.005) {
            return ['dir' => 'flat', 'pct' => null];
        }
        $pct = ($cur - $prev) / abs($prev) * 100;
        return ['dir' => $pct > 0.05 ? 'up' : ($pct < -0.05 ? 'down' : 'flat'), 'pct' => round($pct, 1)];
    }

    /* ============================================================
     * Course detail
     * ============================================================ */

    /**
     * One course run (or a course with editions: all of them, or only the
     * tickets on the course itself with $scope = 'legacy').
     *
     * @return array|null
     */
    public static function course($id, $scope = 'all', $today = null) {
        $id    = (int) $id;
        $today = $today ?: current_time('Y-m-d');
        if (!$id || 'gps_event' !== get_post_type($id)) {
            return null;
        }
        $master    = Editions::of($id) ?: $id;
        $is_master = Editions::is_master($id);
        $editions  = $is_master || Editions::of($id) ? Editions::all($master, ['publish', 'future', 'draft', 'private', 'pending']) : [];
        if ($is_master) {
            $ids = 'legacy' === $scope ? [$id] : array_merge([$id], array_map(function ($p) { return (int) $p->ID; }, $editions));
        } else {
            $ids = [$id];
            $scope = 'run';
        }
        $ids_map = array_flip($ids);

        list($start, $end) = Course_Stage::dates($id);
        if ($is_master && 'all' === $scope) {
            $start = $end = '';
        }
        $state = $is_master ? ('all' === $scope ? 'mixed' : 'past') : self::run_state($start, $end, $today);

        // Tickets
        $tickets = [];
        foreach (self::tickets() as $t) {
            if (isset($ids_map[(int) $t->event_id])) {
                $tickets[] = $t;
            }
        }
        $tt = self::ticket_types();
        $kpi = ['seats' => 0, 'comp' => 0, 'checked' => 0, 'certs' => 0, 'certs_sent' => 0, 'revenue' => 0.0, 'refunded' => 0.0, 'cancelled' => 0];
        $by_type = [];
        $daily = [];
        $past = ['seats' => 0, 'checked' => 0];
        $run_states = [];
        foreach ($tickets as $t) {
            if ('valid' !== $t->status) {
                $kpi['cancelled']++;
            }
            if (!self::ticket_counts($t)) {
                continue;
            }
            $kpi['seats']++;
            if (self::ticket_is_comp($t)) {
                $kpi['comp']++;
            }
            if (!empty($t->checked_in_at)) {
                $kpi['checked']++;
            }
            $eid = (int) $t->event_id;
            if (!isset($run_states[$eid])) {
                list($rs, $re) = Course_Stage::dates($eid);
                $run_states[$eid] = Editions::is_master($eid) ? 'past' : self::run_state($rs, $re, $today);
            }
            if ('past' === $run_states[$eid]) {
                $past['seats']++;
                $past['checked'] += empty($t->checked_in_at) ? 0 : 1;
            }
            if (!empty($t->cert_id)) {
                $kpi['certs']++;
                if (!empty($t->cert_sent_at)) {
                    $kpi['certs_sent']++;
                }
            }
            $tid = (int) $t->ticket_type_id;
            $name = isset($tt[$tid]) ? $tt[$tid]['title'] : __('(deleted ticket type)', 'gps-courses');
            $by_type[$name] = (isset($by_type[$name]) ? $by_type[$name] : 0) + 1;
            $day = substr((string) $t->created_at, 0, 10);
            $daily[$day] = (isset($daily[$day]) ? $daily[$day] : 0) + 1;
        }
        foreach (self::orders() as $o) {
            if (!self::is_paid($o)) {
                continue;
            }
            foreach ($o['lines'] as $l) {
                if ('course' === $l['kind'] && isset($ids_map[$l['run']])) {
                    $kpi['revenue']  += $l['total'] - $l['refunded'];
                    $kpi['refunded'] += $l['refunded'];
                }
            }
        }
        $kpi['revenue']  = round($kpi['revenue'], 2);
        $kpi['refunded'] = round($kpi['refunded'], 2);
        if ('mixed' === $state) {
            // All editions: only editions that already took place (no future seats in the base)
            $kpi['rate'] = $past['seats'] > 0 ? min(1, $past['checked'] / $past['seats']) : null;
        } elseif ('upcoming' === $state || $kpi['seats'] < 1 || ('undated' === $state && !$kpi['checked'])) {
            $kpi['rate'] = null;
        } else {
            $kpi['rate'] = min(1, $kpi['checked'] / $kpi['seats']);
        }
        $cap = null;
        if (!$is_master) {
            $cap = self::capacity($id);
        } elseif ('all' === $scope) {
            $cap = 0;
            foreach ($editions as $p) {
                $c = self::capacity($p->ID);
                if (null === $c) {
                    $cap = null;
                    break;
                }
                $cap += $c;
            }
            $cap = $cap ?: null;
        }
        $kpi['capacity'] = $cap;
        $kpi['credits'] = self::credits_for_events($ids);
        arsort($by_type);

        // Cumulative seats by day
        ksort($daily);
        $cum = [];
        $n = 0;
        foreach ($daily as $day => $c) {
            $n += $c;
            $cum[] = ['date' => $day, 'seats' => $n];
        }

        return [
            'id'        => $id,
            'master'    => $master,
            'is_master' => $is_master,
            'scope'     => $scope,
            'title'     => html_entity_decode(wp_strip_all_tags((string) get_the_title($master)), ENT_QUOTES, 'UTF-8'),
            'edition'   => Editions::of($id) ? Editions::edition_label($id) : '',
            'editions'  => array_map(function ($p) {
                list($s, $e) = Course_Stage::dates($p->ID);
                return ['id' => (int) $p->ID, 'label' => Editions::edition_label($p->ID), 'dates' => Account_Dashboard::date_range($s, $e)];
            }, $editions),
            'start'     => $start,
            'end'       => $end,
            'state'     => $state,
            'venue'     => trim((string) get_post_meta($id, '_gps_venue', true)),
            'city'      => trim((string) get_post_meta($id, '_gps_city', true)),
            'ce'        => (float) get_post_meta($id, '_gps_ce_credits', true),
            'kpi'       => $kpi,
            'by_type'   => $by_type,
            'sales'     => $cum,
            'attendees' => self::attendee_rows($tickets, $today),
        ];
    }

    /** Net CE credits recorded for these events. */
    protected static function credits_for_events(array $ids) {
        global $wpdb;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return 0.0;
        }
        $in = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, event_id, SUM(credits) AS credits FROM {$wpdb->prefix}gps_ce_ledger WHERE event_id IN ($in) GROUP BY user_id, event_id",
            $ids
        ));
        $sum = 0.0;
        foreach ((array) $rows as $r) {
            if (!self::is_test_pair($r->user_id, $r->event_id)) {
                $sum += (float) $r->credits;
            }
        }
        return round($sum, 2);
    }

    /**
     * Attendee rows for tickets: who attends (designated attendee first), the
     * buyer, the phone (Tickets_Admin::get_attendee_phone(): billing phone of the
     * designated attendee's account, else of the ticket's user account, else the
     * order billing phone), order, check-in, certificate.
     *
     * @param object[] $tickets rows from tickets()
     * @return array[]
     */
    public static function attendee_rows(array $tickets, $today = null) {
        $today = $today ?: current_time('Y-m-d');
        $tt    = self::ticket_types();

        // Effective attendee accounts (designated id, designated email, buyer)
        $by_email = [];
        $uids = [];
        foreach ($tickets as $t) {
            if (empty($t->designated_attendee_id) && !empty($t->designated_attendee_email)) {
                $by_email[strtolower((string) $t->designated_attendee_email)] = 0;
            }
        }
        foreach (array_keys($by_email) as $email) {
            $u = get_user_by('email', $email);
            $by_email[$email] = $u ? (int) $u->ID : 0;
        }
        $effective = [];
        foreach ($tickets as $t) {
            if (!empty($t->designated_attendee_id)) {
                $uid = (int) $t->designated_attendee_id;
            } elseif (!empty($t->designated_attendee_email)) {
                $uid = $by_email[strtolower((string) $t->designated_attendee_email)];
            } else {
                $uid = 0;
            }
            // Same as Tickets_Admin::get_effective_attendee(): a designated attendee
            // without an account falls back to the buyer's account
            $uid = $uid ?: (int) $t->user_id;
            $effective[(int) $t->id] = $uid;
            if ($uid) {
                $uids[$uid] = $uid;
            }
        }
        if ($uids) {
            update_meta_cache('user', array_values($uids));
        }

        $rows = [];
        foreach ($tickets as $t) {
            $o   = self::ticket_order($t);
            $eid = (int) $t->event_id;
            list($s, $e) = Course_Stage::dates($eid);
            $run_state = Editions::is_master($eid) ? 'past' : self::run_state($s, $e, $today);
            $uid = $effective[(int) $t->id];
            $phone = $uid ? (string) get_user_meta($uid, 'billing_phone', true) : '';
            if ('' === $phone && $o) {
                $phone = $o['phone'];
            }
            $designated = !empty($t->designated_attendee_name) || !empty($t->designated_attendee_email);
            $paid = $o && self::is_paid($o);

            if ('valid' !== $t->status) {
                $state = 'cancelled';
            } elseif (!$o || !in_array($o['status'], self::PAID, true)) {
                $state = 'unpaid';
            } elseif (!empty($t->checked_in_at)) {
                $state = 'checked_in';
            } elseif ('past' === $run_state) {
                $state = 'no_show';
            } else {
                $state = 'upcoming';
            }
            $tid = (int) $t->ticket_type_id;
            $master = Editions::of($eid) ?: $eid;
            $rows[] = [
                'ticket_id'      => (int) $t->id,
                'ticket_code'    => (string) $t->ticket_code,
                'name'           => (string) ($designated && !empty($t->designated_attendee_name) ? $t->designated_attendee_name : $t->attendee_name),
                'email'          => (string) ($designated && !empty($t->designated_attendee_email) ? $t->designated_attendee_email : $t->attendee_email),
                'phone'          => $phone,
                'buyer_name'     => $o && '' !== $o['name'] ? $o['name'] : (string) $t->attendee_name,
                'buyer_email'    => $o && '' !== $o['email'] ? $o['email'] : (string) $t->attendee_email,
                'event_id'       => $eid,
                'course'         => html_entity_decode(wp_strip_all_tags((string) get_the_title($master)), ENT_QUOTES, 'UTF-8'),
                'edition'        => Editions::of($eid) ? Editions::edition_label($eid) : '',
                'course_start'   => $s,
                'course_end'     => $e,
                'ticket_type'    => isset($tt[$tid]) ? $tt[$tid]['title'] : '',
                'price'          => self::ticket_price($t),
                'order_id'       => (int) $t->order_id,
                'order_number'   => $o ? $o['number'] : ((int) $t->order_id ? (string) (int) $t->order_id : ''),
                'order_status'   => $o ? $o['status'] : '',
                'order_date'     => $o ? $o['date'] : '',
                'order_url'      => $o ? $o['edit_url'] : '',
                'test'           => $o ? !empty($o['test']) : false,
                'paid'           => $paid,
                'ticket_status'  => (string) $t->status,
                'created_at'     => (string) $t->created_at,
                'checked_in_at'  => (string) $t->checked_in_at,
                'check_in_method' => (string) $t->check_in_method,
                'cert'           => !empty($t->cert_id),
                'cert_generated' => (string) $t->cert_generated_at,
                'cert_sent'      => (string) $t->cert_sent_at,
                'state'          => $state,
            ];
        }
        return $rows;
    }
}

