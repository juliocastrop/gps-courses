<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Exports center: GPS Courses › Reports › Exports (gps-reports&view=exports).
 *
 * Each dataset defines its columns (key, label, type, on by default) and the
 * filters it supports (scope = course run / seminar / QR page, a date range,
 * "include inactive" and "include test orders"). Files are streamed from
 * admin-post.php (action gps_report_export) as Excel (.xlsx, written with
 * ZipArchive), CSV (UTF-8 BOM, comma, RFC 4180 quoting) or JSON (array of
 * objects keyed by column key, typed values). The live row count and preview
 * come from admin-ajax.php (gps_report_export_count). Both need manage_options
 * and the gps_report_exports nonce.
 *
 * CSV formula guard: a text cell starting with = + - @ tab or CR gets a
 * leading apostrophe, unless it is a number ("-2.00") or a phone number
 * ("+1 555 123 4567"). Number columns are written as plain numbers.
 */
class Report_Exports {

    const NONCE  = 'gps_report_exports';
    const ACTION = 'gps_report_export';
    const LOG    = 'gpsc_report_exports_log';

    public static function init() {
        add_action('admin_post_' . self::ACTION, [__CLASS__, 'handle_download']);
        add_action('wp_ajax_gps_report_export_count', [__CLASS__, 'ajax_count']);
    }

    /* ============================================================
     * Datasets
     * ============================================================ */

    /**
     * @return array<string,array{label:string,desc:string,scope:string,date:string,inactive:string,test:bool,columns:array}>
     *   scope: course | seminar | any | qr | none; date: label of the date filter ('' = none);
     *   inactive: label of the toggle ('' = none);
     *   columns: key => [label, type (string|phone|int|money|decimal|date|datetime|bool), default on]
     */
    public static function datasets() {
        return [
            'attendees' => [
                'label'    => __('Attendees', 'gps-courses'),
                'desc'     => __('One row per course ticket: who attends, who bought it, check-in and certificate.', 'gps-courses'),
                'scope'    => 'course',
                'date'     => __('Purchase date', 'gps-courses'),
                'inactive' => __('Also cancelled tickets and unpaid / refunded orders', 'gps-courses'),
                'test'     => true,
                'columns'  => [
                    'ticket_code'     => [__('Ticket code', 'gps-courses'), 'string', true],
                    'attendee_name'   => [__('Attendee', 'gps-courses'), 'string', true],
                    'attendee_email'  => [__('Attendee email', 'gps-courses'), 'string', true],
                    'attendee_phone'  => [__('Phone', 'gps-courses'), 'phone', true],
                    'buyer_name'      => [__('Bought by', 'gps-courses'), 'string', true],
                    'buyer_email'     => [__('Buyer email', 'gps-courses'), 'string', false],
                    'course'          => [__('Course', 'gps-courses'), 'string', true],
                    'edition'         => [__('Edition', 'gps-courses'), 'string', true],
                    'course_start'    => [__('Course date', 'gps-courses'), 'date', true],
                    'ticket_type'     => [__('Ticket type', 'gps-courses'), 'string', true],
                    'price'           => [__('Price paid', 'gps-courses'), 'money', false],
                    'order_number'    => [__('Order', 'gps-courses'), 'string', true],
                    'order_status'    => [__('Order status', 'gps-courses'), 'string', false],
                    'order_date'      => [__('Order date', 'gps-courses'), 'date', false],
                    'ticket_status'   => [__('Ticket status', 'gps-courses'), 'string', true],
                    'checked_in_at'   => [__('Checked in', 'gps-courses'), 'datetime', true],
                    'check_in_method' => [__('Check-in method', 'gps-courses'), 'string', false],
                    'certificate'     => [__('Certificate', 'gps-courses'), 'string', true],
                    'cert_sent'       => [__('Certificate sent', 'gps-courses'), 'datetime', false],
                    'test_order'      => [__('Test order', 'gps-courses'), 'bool', false],
                ],
            ],
            'orders' => [
                'label'    => __('Orders & revenue', 'gps-courses'),
                'desc'     => __('One row per GPS order line: amounts after discounts, refunds and net.', 'gps-courses'),
                'scope'    => 'any',
                'date'     => __('Order date', 'gps-courses'),
                'inactive' => __('Also cancelled, refunded, failed and pending orders', 'gps-courses'),
                'test'     => true,
                'columns'  => [
                    'order_number'   => [__('Order', 'gps-courses'), 'string', true],
                    'order_date'     => [__('Order date', 'gps-courses'), 'date', true],
                    'paid_at'        => [__('Paid', 'gps-courses'), 'datetime', false],
                    'status'         => [__('Status', 'gps-courses'), 'string', true],
                    'buyer_name'     => [__('Buyer', 'gps-courses'), 'string', true],
                    'buyer_email'    => [__('Email', 'gps-courses'), 'string', true],
                    'buyer_phone'    => [__('Phone', 'gps-courses'), 'phone', false],
                    'item'           => [__('Item', 'gps-courses'), 'string', true],
                    'kind'           => [__('Type', 'gps-courses'), 'string', true],
                    'course'         => [__('Course / seminar', 'gps-courses'), 'string', true],
                    'edition'        => [__('Edition', 'gps-courses'), 'string', false],
                    'quantity'       => [__('Quantity', 'gps-courses'), 'int', true],
                    'line_total'     => [__('Line total', 'gps-courses'), 'money', true],
                    'refunded'       => [__('Refunded', 'gps-courses'), 'money', true],
                    'net'            => [__('Net', 'gps-courses'), 'money', true],
                    'coupons'        => [__('Coupons', 'gps-courses'), 'string', false],
                    'payment_method' => [__('Payment method', 'gps-courses'), 'string', false],
                    'test_order'     => [__('Test order', 'gps-courses'), 'bool', false],
                ],
            ],
            'credits' => [
                'label'    => __('CE credits', 'gps-courses'),
                'desc'     => __('The CE credit ledger: credits earned and revoked (negative), courses and seminars.', 'gps-courses'),
                'scope'    => 'any',
                'date'     => __('Awarded', 'gps-courses'),
                'inactive' => '',
                'test'     => true,
                'columns'  => [
                    'name'       => [__('Name', 'gps-courses'), 'string', true],
                    'email'      => [__('Email', 'gps-courses'), 'string', true],
                    'course'     => [__('Course / seminar', 'gps-courses'), 'string', true],
                    'kind'       => [__('Type', 'gps-courses'), 'string', true],
                    'credits'    => [__('Credits', 'gps-courses'), 'decimal', true],
                    'type'       => [__('Transaction', 'gps-courses'), 'string', true],
                    'source'     => [__('Source', 'gps-courses'), 'string', false],
                    'awarded_at' => [__('Date', 'gps-courses'), 'datetime', true],
                    'notes'      => [__('Notes', 'gps-courses'), 'string', false],
                    'user_id'    => [__('User ID', 'gps-courses'), 'int', false],
                ],
            ],
            'certificates' => [
                'label'    => __('Certificates', 'gps-courses'),
                'desc'     => __('Course and seminar certificates generated, and when they were emailed.', 'gps-courses'),
                'scope'    => 'any',
                'date'     => __('Generated', 'gps-courses'),
                'inactive' => '',
                'test'     => true,
                'columns'  => [
                    'name'         => [__('Name', 'gps-courses'), 'string', true],
                    'email'        => [__('Email', 'gps-courses'), 'string', true],
                    'course'       => [__('Course / seminar', 'gps-courses'), 'string', true],
                    'kind'         => [__('Type', 'gps-courses'), 'string', true],
                    'edition'      => [__('Edition', 'gps-courses'), 'string', false],
                    'ticket_code'  => [__('Ticket code', 'gps-courses'), 'string', false],
                    'generated_at' => [__('Generated', 'gps-courses'), 'datetime', true],
                    'sent_at'      => [__('Sent', 'gps-courses'), 'datetime', true],
                    'url'          => [__('Certificate URL', 'gps-courses'), 'string', false],
                ],
            ],
            'seminars' => [
                'label'    => __('Monthly Seminars', 'gps-courses'),
                'desc'     => __('One row per seminar registration with sessions attended and CE credits.', 'gps-courses'),
                'scope'    => 'seminar',
                'date'     => __('Registered', 'gps-courses'),
                'inactive' => __('Also cancelled registrations', 'gps-courses'),
                'test'     => true,
                'columns'  => [
                    'name'               => [__('Name', 'gps-courses'), 'string', true],
                    'email'              => [__('Email', 'gps-courses'), 'string', true],
                    'phone'              => [__('Phone', 'gps-courses'), 'phone', true],
                    'seminar'            => [__('Seminar', 'gps-courses'), 'string', true],
                    'year'               => [__('Year', 'gps-courses'), 'int', false],
                    'registered_at'      => [__('Registered', 'gps-courses'), 'date', true],
                    'status'             => [__('Status', 'gps-courses'), 'string', true],
                    'sessions_attended'  => [__('Sessions attended', 'gps-courses'), 'int', true],
                    'makeup_sessions'    => [__('Makeup sessions', 'gps-courses'), 'int', false],
                    'sessions_remaining' => [__('Sessions remaining', 'gps-courses'), 'int', false],
                    'credits'            => [__('CE credits', 'gps-courses'), 'decimal', true],
                    'order_number'       => [__('Order', 'gps-courses'), 'string', true],
                    'order_status'       => [__('Order status', 'gps-courses'), 'string', false],
                    'test_order'         => [__('Test order', 'gps-courses'), 'bool', false],
                ],
            ],
            'seminar_attendance' => [
                'label'    => __('Seminar check-ins', 'gps-courses'),
                'desc'     => __('One row per Monthly Seminar session attended: program members and single-session tickets.', 'gps-courses'),
                'scope'    => 'seminar',
                'date'     => __('Checked in', 'gps-courses'),
                'inactive' => '',
                'test'     => true,
                'columns'  => [
                    'name'           => [__('Name', 'gps-courses'), 'string', true],
                    'email'          => [__('Email', 'gps-courses'), 'string', true],
                    'seminar'        => [__('Seminar', 'gps-courses'), 'string', true],
                    'session_number' => [__('Session', 'gps-courses'), 'int', true],
                    'session_date'   => [__('Session date', 'gps-courses'), 'date', true],
                    'topic'          => [__('Topic', 'gps-courses'), 'string', false],
                    'checked_in_at'  => [__('Checked in', 'gps-courses'), 'datetime', true],
                    'attendee_type'  => [__('Attended as', 'gps-courses'), 'string', true],
                    'makeup'         => [__('Makeup', 'gps-courses'), 'bool', true],
                    'credits'        => [__('CE credits', 'gps-courses'), 'decimal', true],
                ],
            ],
            'waitlist' => [
                'label'    => __('Waitlist & interest lists', 'gps-courses'),
                'desc'     => __('People waiting for a seat, for the next dates of a course, or for a seminar spot.', 'gps-courses'),
                'scope'    => 'any',
                'date'     => __('Joined', 'gps-courses'),
                'inactive' => __('Also removed, expired, converted and failed rows', 'gps-courses'),
                'test'     => false,
                'columns'  => [
                    'list'        => [__('List', 'gps-courses'), 'string', true],
                    'course'      => [__('Course / seminar', 'gps-courses'), 'string', true],
                    'edition'     => [__('Edition', 'gps-courses'), 'string', false],
                    'ticket_type' => [__('Ticket type', 'gps-courses'), 'string', false],
                    'first_name'  => [__('First name', 'gps-courses'), 'string', true],
                    'last_name'   => [__('Last name', 'gps-courses'), 'string', true],
                    'email'       => [__('Email', 'gps-courses'), 'string', true],
                    'phone'       => [__('Phone', 'gps-courses'), 'phone', true],
                    'status'      => [__('Status', 'gps-courses'), 'string', true],
                    'position'    => [__('Position', 'gps-courses'), 'int', false],
                    'joined_at'   => [__('Joined', 'gps-courses'), 'datetime', true],
                    'notified_at' => [__('Notified', 'gps-courses'), 'datetime', false],
                    'expires_at'  => [__('Expires', 'gps-courses'), 'datetime', false],
                ],
            ],
            'audience' => [
                'label'    => __('Audience (people by topic)', 'gps-courses'),
                'desc'     => __('One row per person (email): role, topics with their sources, consent and the CRM tags of their topics and role. Test accounts excluded.', 'gps-courses'),
                'scope'    => 'none',
                'date'     => '',
                'inactive' => '',
                'test'     => false,
                'columns'  => class_exists(__NAMESPACE__ . '\\Audience_Report') ? Audience_Report::export_columns() : [],
            ],
            'qr' => [
                'label'    => __('QR scans', 'gps-courses'),
                'desc'     => __('Every promotional QR scan: when, which code, device and place.', 'gps-courses'),
                'scope'    => 'qr',
                'date'     => __('Scanned', 'gps-courses'),
                'inactive' => __('Also bot traffic', 'gps-courses'),
                'test'     => false,
                'columns'  => [
                    'scanned_at' => [__('Scanned', 'gps-courses'), 'datetime', true],
                    'short_code' => [__('QR code', 'gps-courses'), 'string', true],
                    'page'       => [__('Page', 'gps-courses'), 'string', true],
                    'page_type'  => [__('Type', 'gps-courses'), 'string', false],
                    'device'     => [__('Device', 'gps-courses'), 'string', true],
                    'country'    => [__('Country', 'gps-courses'), 'string', true],
                    'region'     => [__('Region', 'gps-courses'), 'string', false],
                    'city'       => [__('City', 'gps-courses'), 'string', true],
                    'referrer'   => [__('Referrer', 'gps-courses'), 'string', false],
                    'bot'        => [__('Bot', 'gps-courses'), 'bool', false],
                ],
            ],
        ];
    }

    /* ============================================================
     * Filters
     * ============================================================ */

    /** Filters from a request array ($_GET / $_POST), normalized. */
    public static function filters_from(array $src) {
        $sets = self::datasets();
        $ds   = isset($src['dataset']) ? sanitize_key(wp_unslash($src['dataset'])) : 'attendees';
        if (!isset($sets[$ds])) {
            $ds = 'attendees';
        }
        $cols = [];
        if (isset($src['cols']) && is_array($src['cols'])) {
            foreach (wp_unslash($src['cols']) as $c) {
                $c = sanitize_key($c);
                if (isset($sets[$ds]['columns'][$c])) {
                    $cols[] = $c;
                }
            }
        }
        $from = isset($src['from']) ? Report_Data::clean_date(sanitize_text_field(wp_unslash($src['from']))) : '';
        $to   = isset($src['to']) ? Report_Data::clean_date(sanitize_text_field(wp_unslash($src['to']))) : '';
        if ($from && $to && $from > $to) {
            list($from, $to) = [$to, $from];
        }
        $scope = isset($src['scope']) ? sanitize_text_field(wp_unslash($src['scope'])) : 'all';
        if (!preg_match('/^(all|[clsp]:\d+)$/', $scope)) {
            $scope = 'all';
        }
        return [
            'dataset'  => $ds,
            'scope'    => $scope,
            'from'     => $from,
            'to'       => $to,
            'inactive' => !empty($src['inactive']) && '' !== $sets[$ds]['inactive'],
            'test'     => !empty($src['test']) && $sets[$ds]['test'],
            'cols'     => $cols,
            // Audience dataset: topic / role / source / can email / hide bought / search (aud_*)
            'aud'      => 'audience' === $ds && class_exists(__NAMESPACE__ . '\\Audience_Report') ? Audience_Report::filters_from($src) : [],
        ];
    }

    /**
     * Post IDs a scope covers, or null for all. c:<id> is a course run, or for a
     * course with editions all of them plus its own tickets; l:<id> only the
     * tickets on the course itself; s:<id> a seminar; p:<id> a QR page.
     *
     * @return int[]|null
     */
    public static function scope_ids($scope) {
        if ('all' === $scope || !preg_match('/^([clsp]):(\d+)$/', (string) $scope, $m)) {
            return null;
        }
        $id = (int) $m[2];
        if ('c' === $m[1] && Editions::is_master($id)) {
            $ids = [$id];
            foreach (Editions::map() as $child => $parent) {
                if ($parent === $id) {
                    $ids[] = (int) $child;
                }
            }
            return $ids;
        }
        return [$id];
    }

    /** Human label of a scope. */
    public static function scope_label($scope) {
        if ('all' === $scope || !preg_match('/^([clsp]):(\d+)$/', (string) $scope, $m)) {
            return __('all', 'gps-courses');
        }
        $id = (int) $m[2];
        $title = html_entity_decode(wp_strip_all_tags((string) get_the_title($id)), ENT_QUOTES, 'UTF-8');
        if ('c' === $m[1] && Editions::of($id)) {
            $title = html_entity_decode(wp_strip_all_tags((string) get_the_title(Editions::of($id))), ENT_QUOTES, 'UTF-8') . ' ' . Editions::edition_label($id);
        } elseif ('c' === $m[1] && Editions::is_master($id)) {
            $title .= ' ' . __('all editions', 'gps-courses');
        } elseif ('l' === $m[1]) {
            $title .= ' ' . __('earlier dates', 'gps-courses');
        }
        return '' !== trim($title) ? $title : '#' . $id;
    }

    /** <option>s for the scope select of a dataset. */
    protected static function scope_options($type, $current) {
        $out = '';
        $opt = function ($value, $label) use ($current) {
            return '<option value="' . esc_attr($value) . '"' . selected($current, $value, false) . '>' . esc_html($label) . '</option>';
        };
        $all = [
            'course'  => __('All courses', 'gps-courses'),
            'seminar' => __('All seminars', 'gps-courses'),
            'any'     => __('All courses and seminars', 'gps-courses'),
            'qr'      => __('All QR codes', 'gps-courses'),
        ];
        $out .= $opt('all', $all[$type]);

        if (in_array($type, ['course', 'any'], true)) {
            $runs = Report_Data::runs();
            $groups = [];
            foreach ($runs as $r) {
                $groups[$r['master']][] = $r;
            }
            $out .= '<optgroup label="' . esc_attr__('Courses', 'gps-courses') . '">';
            uasort($groups, function ($a, $b) { return strcasecmp($a[0]['title'], $b[0]['title']); });
            foreach ($groups as $master => $list) {
                $has_editions = Editions::is_master($master);
                if ($has_editions) {
                    $out .= $opt('c:' . $master, $list[0]['title'] . ' — ' . __('all editions', 'gps-courses'));
                }
                usort($list, function ($a, $b) { return strcmp($a['start'], $b['start']); });
                foreach ($list as $r) {
                    if ($r['legacy']) {
                        $out .= $opt('l:' . $r['id'], ($has_editions ? '— ' : '') . $r['title'] . ' ' . __('(earlier dates)', 'gps-courses'));
                        continue;
                    }
                    $when = Account_Dashboard::date_range($r['start'], $r['end']);
                    $label = ($has_editions ? '— ' : '') . $r['title'] . ($when ? ' · ' . $when : ('' !== $r['edition'] ? ' · ' . $r['edition'] : ''));
                    $out .= $opt('c:' . $r['id'], $label);
                }
            }
            $out .= '</optgroup>';
        }
        if (in_array($type, ['seminar', 'any'], true)) {
            $seminars = get_posts(['post_type' => 'gps_seminar', 'post_status' => ['publish', 'draft', 'private'], 'numberposts' => -1, 'orderby' => 'date', 'order' => 'DESC', 'no_found_rows' => true]);
            $out .= '<optgroup label="' . esc_attr__('Monthly Seminars', 'gps-courses') . '">';
            foreach ((array) $seminars as $s) {
                $out .= $opt('s:' . $s->ID, html_entity_decode($s->post_title, ENT_QUOTES, 'UTF-8'));
            }
            $out .= '</optgroup>';
        }
        if ('qr' === $type) {
            global $wpdb;
            $posts = $wpdb->get_results("SELECT DISTINCT post_id FROM {$wpdb->prefix}gps_qr_codes WHERE deleted_at IS NULL");
            foreach ((array) $posts as $p) {
                $out .= $opt('p:' . (int) $p->post_id, html_entity_decode((string) get_the_title((int) $p->post_id), ENT_QUOTES, 'UTF-8') ?: '#' . (int) $p->post_id);
            }
        }
        return $out;
    }

    /* ============================================================
     * Rows
     * ============================================================ */

    /**
     * Every column of the dataset's rows for these filters.
     *
     * @return array[] rows keyed by column key
     */
    public static function rows(array $f) {
        $method = 'rows_' . $f['dataset'];
        return method_exists(__CLASS__, $method) ? (array) call_user_func([__CLASS__, $method], $f) : [];
    }

    protected static function date_ok($date, array $f) {
        $d = substr((string) $date, 0, 10);
        if ($f['from'] && ('' === $d || $d < $f['from'])) {
            return false;
        }
        if ($f['to'] && ('' === $d || $d > $f['to'])) {
            return false;
        }
        return true;
    }

    protected static function date_sql($column, array $f, array &$args) {
        $sql = '';
        if ($f['from']) {
            $sql   .= " AND $column >= %s";
            $args[] = $f['from'] . ' 00:00:00';
        }
        if ($f['to']) {
            $sql   .= " AND $column <= %s";
            $args[] = $f['to'] . ' 23:59:59';
        }
        return $sql;
    }

    protected static function in_sql($column, $ids, array &$args) {
        if (null === $ids) {
            return '';
        }
        $ids = array_values(array_map('intval', $ids)) ?: [0];
        $args = array_merge($args, $ids);
        return " AND $column IN (" . implode(',', array_fill(0, count($ids), '%d')) . ')';
    }

    protected static function query($sql, array $args) {
        global $wpdb;
        return (array) $wpdb->get_results($args ? $wpdb->prepare($sql, $args) : $sql);
    }

    protected static function title($id) {
        return html_entity_decode(wp_strip_all_tags((string) get_the_title((int) $id)), ENT_QUOTES, 'UTF-8');
    }

    protected static function rows_attendees(array $f) {
        $ids = self::scope_ids($f['scope']);
        $map = null === $ids ? null : array_flip($ids);
        $tickets = [];
        foreach (Report_Data::tickets() as $t) {
            if ((null !== $map && !isset($map[(int) $t->event_id])) || !self::date_ok($t->created_at, $f)) {
                continue;
            }
            $tickets[] = $t;
        }
        $out = [];
        foreach (Report_Data::attendee_rows($tickets) as $r) {
            if ($r['test'] && !$f['test']) {
                continue;
            }
            if (!$f['inactive'] && ('valid' !== $r['ticket_status'] || !in_array($r['order_status'], Report_Data::PAID, true))) {
                continue;
            }
            $out[] = [
                'ticket_code'     => $r['ticket_code'],
                'attendee_name'   => $r['name'],
                'attendee_email'  => $r['email'],
                'attendee_phone'  => $r['phone'],
                'buyer_name'      => $r['buyer_name'],
                'buyer_email'     => $r['buyer_email'],
                'course'          => $r['course'],
                'edition'         => $r['edition'],
                'course_start'    => $r['course_start'],
                'ticket_type'     => $r['ticket_type'],
                'price'           => $r['price'],
                'order_number'    => $r['order_number'],
                'order_status'    => $r['order_status'],
                'order_date'      => $r['order_date'],
                'ticket_status'   => $r['ticket_status'],
                'checked_in_at'   => $r['checked_in_at'],
                'check_in_method' => $r['check_in_method'],
                'certificate'     => $r['cert_sent'] ? __('Sent', 'gps-courses') : ($r['cert'] ? __('Generated', 'gps-courses') : ''),
                'cert_sent'       => $r['cert_sent'],
                'test_order'      => $r['test'],
            ];
        }
        return $out;
    }

    protected static function rows_orders(array $f) {
        $ids = self::scope_ids($f['scope']);
        $map = null === $ids ? null : array_flip($ids);
        $kinds = ['course' => __('Course', 'gps-courses'), 'seminar' => __('Monthly Seminar', 'gps-courses'), 'session' => __('Seminar session', 'gps-courses')];
        $out = [];
        foreach (Report_Data::orders() as $o) {
            if ((!empty($o['test']) && !$f['test']) || !self::date_ok($o['date'], $f)) {
                continue;
            }
            if (!$f['inactive'] && !in_array($o['status'], Report_Data::PAID, true)) {
                continue;
            }
            foreach ($o['lines'] as $l) {
                // scope_ids() already lists every edition of a course for c:<course>;
                // l:<course> must only match lines sold on the course itself
                if (null !== $map && !isset($map[$l['run']])) {
                    continue;
                }
                $out[] = [
                    'order_number'   => $o['number'],
                    'order_date'     => $o['date'],
                    'paid_at'        => $o['paid'],
                    'status'         => $o['status'],
                    'buyer_name'     => $o['name'],
                    'buyer_email'    => $o['email'],
                    'buyer_phone'    => $o['phone'],
                    'item'           => html_entity_decode($l['name'], ENT_QUOTES, 'UTF-8'),
                    'kind'           => isset($kinds[$l['kind']]) ? $kinds[$l['kind']] : $l['kind'],
                    'course'         => self::title($l['master']),
                    'edition'        => 'course' === $l['kind'] && Editions::of($l['run']) ? Editions::edition_label($l['run']) : '',
                    'quantity'       => $l['qty'],
                    'line_total'     => $l['total'],
                    'refunded'       => $l['refunded'],
                    'net'            => round($l['total'] - $l['refunded'], 2),
                    'coupons'        => $o['coupons'],
                    'payment_method' => $o['payment'],
                    'test_order'     => !empty($o['test']),
                ];
            }
        }
        return $out;
    }

    protected static function rows_credits(array $f) {
        global $wpdb;
        $args = [];
        $sql = "SELECT l.*, u.display_name, u.user_email, p.post_title, p.post_type
                FROM {$wpdb->prefix}gps_ce_ledger l
                LEFT JOIN {$wpdb->users} u ON u.ID = l.user_id
                LEFT JOIN {$wpdb->posts} p ON p.ID = l.event_id
                WHERE 1=1";
        $sql .= self::in_sql('l.event_id', self::scope_ids($f['scope']), $args);
        $sql .= self::date_sql('l.awarded_at', $f, $args);
        $sql .= ' ORDER BY l.awarded_at DESC, l.id DESC';
        $out = [];
        foreach (self::query($sql, $args) as $r) {
            if (!$f['test'] && Report_Data::is_test_pair($r->user_id, $r->event_id)) {
                continue; // credits only earned through a test order
            }
            $seminar = in_array((string) $r->source, Report_Data::SEMINAR_SOURCES, true) || 'gps_seminar' === $r->post_type;
            $eid = (int) $r->event_id;
            $course = $seminar ? self::title($eid) : self::title(Editions::of($eid) ?: $eid);
            if (!$seminar && Editions::of($eid)) {
                $course .= ' ' . Editions::edition_label($eid);
            }
            $out[] = [
                'name'       => (string) $r->display_name,
                'email'      => (string) $r->user_email,
                'course'     => $course,
                'kind'       => $seminar ? __('Seminar', 'gps-courses') : __('Course', 'gps-courses'),
                'credits'    => (float) $r->credits,
                'type'       => (string) $r->transaction_type,
                'source'     => (string) $r->source,
                'awarded_at' => (string) $r->awarded_at,
                'notes'      => (string) $r->notes,
                'user_id'    => (int) $r->user_id,
            ];
        }
        return $out;
    }

    protected static function rows_certificates(array $f) {
        global $wpdb;
        $args = [];
        $sql = "SELECT c.*, u.display_name, u.user_email, p.post_type, t.ticket_code,
                       t.attendee_name, t.attendee_email, t.designated_attendee_name, t.designated_attendee_email
                FROM {$wpdb->prefix}gps_certificates c
                LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
                LEFT JOIN {$wpdb->posts} p ON p.ID = c.event_id
                LEFT JOIN {$wpdb->prefix}gps_tickets t ON t.id = c.ticket_id
                WHERE 1=1";
        $sql .= self::in_sql('c.event_id', self::scope_ids($f['scope']), $args);
        $sql .= self::date_sql('c.generated_at', $f, $args);
        $sql .= ' ORDER BY c.generated_at DESC, c.id DESC';
        $out = [];
        foreach (self::query($sql, $args) as $r) {
            if (!$f['test'] && Report_Data::is_test_certificate($r)) {
                continue;
            }
            $seminar = empty($r->ticket_id) || 'gps_seminar' === $r->post_type;
            $eid = (int) $r->event_id;
            $name  = !empty($r->designated_attendee_name) ? $r->designated_attendee_name : (!empty($r->display_name) ? $r->display_name : $r->attendee_name);
            $email = !empty($r->designated_attendee_email) ? $r->designated_attendee_email : (!empty($r->user_email) ? $r->user_email : $r->attendee_email);
            $out[] = [
                'name'         => (string) $name,
                'email'        => (string) $email,
                'course'       => $seminar ? self::title($eid) : self::title(Editions::of($eid) ?: $eid),
                'kind'         => $seminar ? __('Seminar', 'gps-courses') : __('Course', 'gps-courses'),
                'edition'      => !$seminar && Editions::of($eid) ? Editions::edition_label($eid) : '',
                'ticket_code'  => (string) $r->ticket_code,
                'generated_at' => (string) $r->generated_at,
                'sent_at'      => (string) $r->certificate_sent_at,
                'url'          => (string) $r->certificate_url,
            ];
        }
        return $out;
    }

    protected static function rows_seminars(array $f) {
        global $wpdb;
        $args = [];
        $sql = "SELECT r.*, u.display_name, u.user_email, p.post_title
                FROM {$wpdb->prefix}gps_seminar_registrations r
                LEFT JOIN {$wpdb->users} u ON u.ID = r.user_id
                LEFT JOIN {$wpdb->posts} p ON p.ID = r.seminar_id
                WHERE 1=1";
        $sql .= self::in_sql('r.seminar_id', self::scope_ids($f['scope']), $args);
        $sql .= self::date_sql('r.registration_date', $f, $args);
        if (!$f['inactive']) {
            $sql .= " AND r.status <> 'cancelled'";
        }
        $sql .= ' ORDER BY r.registration_date DESC, r.id DESC';
        $regs = self::query($sql, $args);

        $att = [];
        foreach ((array) $wpdb->get_results(
            "SELECT registration_id, COUNT(*) AS attended, SUM(is_makeup) AS makeup, SUM(credits_awarded) AS credits
             FROM {$wpdb->prefix}gps_seminar_attendance WHERE attended = 1 GROUP BY registration_id"
        ) as $a) {
            $att[(int) $a->registration_id] = $a;
        }
        $orders = Report_Data::orders();
        $uids = [];
        foreach ($regs as $r) {
            if ($r->user_id) {
                $uids[] = (int) $r->user_id;
            }
        }
        if ($uids) {
            update_meta_cache('user', array_values(array_unique($uids)));
        }
        $out = [];
        foreach ($regs as $r) {
            $o = $r->order_id && isset($orders[(int) $r->order_id]) ? $orders[(int) $r->order_id] : null;
            $test = $o ? !empty($o['test']) : (!empty($r->order_id) && Test_Orders::is_test((int) $r->order_id));
            if ($test && !$f['test']) {
                continue;
            }
            $a = isset($att[(int) $r->id]) ? $att[(int) $r->id] : null;
            $phone = $r->user_id ? (string) get_user_meta((int) $r->user_id, 'billing_phone', true) : '';
            if ('' === $phone && $o) {
                $phone = $o['phone'];
            }
            $year = (int) get_post_meta((int) $r->seminar_id, '_gps_seminar_year', true);
            $out[] = [
                'name'               => (string) ($r->display_name ?: ($o ? $o['name'] : '')),
                'email'              => (string) ($r->user_email ?: ($o ? $o['email'] : '')),
                'phone'              => $phone,
                'seminar'            => html_entity_decode((string) $r->post_title, ENT_QUOTES, 'UTF-8'),
                'year'               => $year ?: null,
                'registered_at'      => substr((string) $r->registration_date, 0, 10),
                'status'             => (string) $r->status,
                'sessions_attended'  => $a ? (int) $a->attended : 0,
                'makeup_sessions'    => $a ? (int) $a->makeup : 0,
                'sessions_remaining' => (int) $r->sessions_remaining,
                'credits'            => $a ? (float) $a->credits : 0.0,
                'order_number'       => $o ? $o['number'] : ($r->order_id ? (string) (int) $r->order_id : ''),
                'order_status'       => $o ? $o['status'] : '',
                'test_order'         => $test,
            ];
        }
        return $out;
    }

    protected static function rows_seminar_attendance(array $f) {
        global $wpdb;
        $args = [];
        $sql = "SELECT a.*, u.display_name, u.user_email, p.post_title, s.session_number, s.session_date, s.topic, r.order_id
                FROM {$wpdb->prefix}gps_seminar_attendance a
                LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id
                LEFT JOIN {$wpdb->posts} p ON p.ID = a.seminar_id
                LEFT JOIN {$wpdb->prefix}gps_seminar_sessions s ON s.id = a.session_id
                LEFT JOIN {$wpdb->prefix}gps_seminar_registrations r ON r.id = a.registration_id
                WHERE a.attended = 1";
        $sql .= self::in_sql('a.seminar_id', self::scope_ids($f['scope']), $args);
        $sql .= self::date_sql('a.checked_in_at', $f, $args);
        $sql .= ' ORDER BY a.checked_in_at DESC, a.id DESC';
        $test = array_flip(Report_Data::test_order_ids());
        $out = [];
        foreach (self::query($sql, $args) as $r) {
            if (!$f['test'] && $r->order_id && isset($test[(int) $r->order_id])) {
                continue;
            }
            $out[] = [
                'name'           => (string) $r->display_name,
                'email'          => (string) $r->user_email,
                'seminar'        => html_entity_decode((string) $r->post_title, ENT_QUOTES, 'UTF-8'),
                'session_number' => null !== $r->session_number ? (int) $r->session_number : null,
                'session_date'   => (string) $r->session_date,
                'topic'          => (string) $r->topic,
                'checked_in_at'  => (string) $r->checked_in_at,
                'attendee_type'  => __('Program member', 'gps-courses'),
                'makeup'         => !empty($r->is_makeup),
                'credits'        => (float) $r->credits_awarded,
            ];
        }

        // Single-session tickets checked in
        $args = [];
        $sql = "SELECT st.*, p.post_title, s.session_number, s.session_date, s.topic
                FROM {$wpdb->prefix}gps_session_tickets st
                LEFT JOIN {$wpdb->posts} p ON p.ID = st.seminar_id
                LEFT JOIN {$wpdb->prefix}gps_seminar_sessions s ON s.id = st.session_id
                WHERE st.checked_in_at IS NOT NULL AND st.status <> 'cancelled'";
        $sql .= self::in_sql('st.seminar_id', self::scope_ids($f['scope']), $args);
        $sql .= self::date_sql('st.checked_in_at', $f, $args);
        foreach (self::query($sql, $args) as $r) {
            if (!$f['test'] && $r->order_id && isset($test[(int) $r->order_id])) {
                continue;
            }
            $out[] = [
                'name'           => (string) $r->attendee_name,
                'email'          => (string) $r->attendee_email,
                'seminar'        => html_entity_decode((string) $r->post_title, ENT_QUOTES, 'UTF-8'),
                'session_number' => null !== $r->session_number ? (int) $r->session_number : null,
                'session_date'   => (string) $r->session_date,
                'topic'          => (string) $r->topic,
                'checked_in_at'  => (string) $r->checked_in_at,
                'attendee_type'  => __('Single session', 'gps-courses'),
                'makeup'         => false,
                'credits'        => (float) $r->ce_credits,
            ];
        }
        usort($out, function ($a, $b) { return strcmp($b['checked_in_at'], $a['checked_in_at']); });
        return $out;
    }

    protected static function rows_waitlist(array $f) {
        global $wpdb;
        $ids = self::scope_ids($f['scope']);
        $active = ['waiting', 'notified'];
        $out = [];
        $tt = Report_Data::ticket_types();

        $args = [];
        $sql = "SELECT * FROM {$wpdb->prefix}gps_waitlist WHERE 1=1";
        $sql .= self::in_sql('event_id', $ids, $args);
        $sql .= self::date_sql('created_at', $f, $args);
        $sql .= ' ORDER BY created_at DESC, id DESC';
        foreach (self::query($sql, $args) as $r) {
            if (!$f['inactive'] && !in_array($r->status, $active, true)) {
                continue;
            }
            $eid = (int) $r->event_id;
            $tid = (int) $r->ticket_type_id;
            $out[] = [
                'list'        => $tid > 0 ? __('Sold-out waitlist', 'gps-courses') : __('Interest list (next dates)', 'gps-courses'),
                'course'      => self::title(Editions::of($eid) ?: $eid),
                'edition'     => Editions::of($eid) ? Editions::edition_label($eid) : '',
                'ticket_type' => $tid > 0 && isset($tt[$tid]) ? $tt[$tid]['title'] : '',
                'first_name'  => (string) $r->first_name,
                'last_name'   => (string) $r->last_name,
                'email'       => (string) $r->email,
                'phone'       => (string) $r->phone,
                'status'      => (string) $r->status,
                'position'    => null !== $r->position ? (int) $r->position : null,
                'joined_at'   => (string) $r->created_at,
                'notified_at' => (string) $r->notified_at,
                'expires_at'  => (string) $r->expires_at,
            ];
        }

        $args = [];
        $sql = "SELECT * FROM {$wpdb->prefix}gps_seminar_waitlist WHERE 1=1";
        $sql .= self::in_sql('seminar_id', $ids, $args);
        $sql .= self::date_sql('created_at', $f, $args);
        $sql .= ' ORDER BY created_at DESC, id DESC';
        foreach (self::query($sql, $args) as $r) {
            if (!$f['inactive'] && !in_array($r->status, $active, true)) {
                continue;
            }
            $out[] = [
                'list'        => __('Seminar waitlist', 'gps-courses'),
                'course'      => self::title((int) $r->seminar_id),
                'edition'     => '',
                'ticket_type' => '',
                'first_name'  => (string) $r->first_name,
                'last_name'   => (string) $r->last_name,
                'email'       => (string) $r->email,
                'phone'       => (string) $r->phone,
                'status'      => (string) $r->status,
                'position'    => null !== $r->position ? (int) $r->position : null,
                'joined_at'   => (string) $r->created_at,
                'notified_at' => (string) $r->notified_at,
                'expires_at'  => (string) $r->expires_at,
            ];
        }
        return $out;
    }

    protected static function rows_audience(array $f) {
        return class_exists(__NAMESPACE__ . '\\Audience_Report') ? Audience_Report::export_rows($f['aud']) : [];
    }

    protected static function rows_qr(array $f) {
        global $wpdb;
        $args = [];
        $sql = "SELECT s.*, c.short_code, c.post_type AS qr_post_type
                FROM {$wpdb->prefix}gps_qr_scans s
                LEFT JOIN {$wpdb->prefix}gps_qr_codes c ON c.id = s.qr_id
                WHERE 1=1";
        if (!$f['inactive']) {
            $sql .= ' AND s.is_bot = 0';
        }
        $sql .= self::in_sql('s.post_id', self::scope_ids($f['scope']), $args);
        $sql .= self::date_sql('s.scanned_at', $f, $args);
        $sql .= ' ORDER BY s.scanned_at DESC, s.id DESC';
        $types = ['gps_event' => __('Course', 'gps-courses'), 'gps_seminar' => __('Seminar', 'gps-courses')];
        $out = [];
        foreach (self::query($sql, $args) as $r) {
            $out[] = [
                'scanned_at' => (string) $r->scanned_at,
                'short_code' => (string) $r->short_code,
                'page'       => self::title((int) $r->post_id),
                'page_type'  => isset($types[$r->qr_post_type]) ? $types[$r->qr_post_type] : (string) $r->qr_post_type,
                'device'     => (string) $r->device_type,
                'country'    => (string) $r->country,
                'region'     => (string) $r->region,
                'city'       => (string) $r->city,
                'referrer'   => (string) $r->referrer,
                'bot'        => !empty($r->is_bot),
            ];
        }
        return $out;
    }

    /* ============================================================
     * Cells
     * ============================================================ */

    /** Columns to write: the chosen ones in dataset order, else the defaults. */
    public static function columns(array $f) {
        $all = self::datasets()[$f['dataset']]['columns'];
        $out = [];
        foreach ($all as $key => $c) {
            if ($f['cols'] ? in_array($key, $f['cols'], true) : $c[2]) {
                $out[$key] = ['label' => $c[0], 'type' => $c[1]];
            }
        }
        return $out;
    }

    /** Does a phone-typed value look like a phone number (kept as is in CSV)? */
    public static function is_phone($value) {
        $v = trim((string) $value);
        return (bool) preg_match('/^\+?[\d\s().\-\/]+(?:\s*(?:x|ext\.?)\s*\d+)?$/i', $v)
            && preg_match_all('/\d/', $v) >= 6;
    }

    /** A cell as shown in the on-screen preview (no formula guard: it is never run). */
    public static function display_cell($value, $type) {
        if (null === $value || '' === $value) {
            return '';
        }
        switch ($type) {
            case 'int':
                return (string) (int) $value;
            case 'money':
                return number_format((float) $value, 2, '.', '');
            case 'decimal':
                return self::decimal_string($value);
            case 'bool':
                return $value ? 'Yes' : 'No';
        }
        return (string) $value;
    }

    /**
     * A CSV cell. Numbers are plain; text that a spreadsheet would run as a
     * formula gets a leading apostrophe (not numbers, not phone numbers).
     */
    public static function csv_cell($value, $type) {
        if (null === $value || '' === $value) {
            return '';
        }
        switch ($type) {
            case 'int':
                return (string) (int) $value;
            case 'money':
                return number_format((float) $value, 2, '.', '');
            case 'decimal':
                return self::decimal_string($value);
            case 'bool':
                return $value ? 'Yes' : 'No';
        }
        $s = (string) $value;
        if (in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            if (is_numeric($s) || ('phone' === $type && self::is_phone($s))) {
                return $s;
            }
            return "'" . $s;
        }
        return $s;
    }

    protected static function decimal_string($value) {
        $s = number_format((float) $value, 2, '.', '');
        return false !== strpos($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }

    /** One CSV line (comma, RFC 4180 quoting, CRLF). */
    public static function csv_line(array $cells) {
        $out = [];
        foreach ($cells as $c) {
            $c = (string) $c;
            if ('' !== $c && preg_match('/[",\r\n]|^\s|\s$/', $c)) {
                $c = '"' . str_replace('"', '""', $c) . '"';
            }
            $out[] = $c;
        }
        return implode(',', $out) . "\r\n";
    }

    /** A JSON value with its type. */
    public static function json_value($value, $type) {
        if (null === $value || ('' === $value && 'bool' !== $type)) {
            return null;
        }
        switch ($type) {
            case 'int':
                return (int) $value;
            case 'money':
                return round((float) $value, 2);
            case 'decimal':
                return round((float) $value, 2);
            case 'bool':
                return (bool) $value;
        }
        return (string) $value;
    }

    /* ============================================================
     * Writers
     * ============================================================ */

    public static function write_csv($handle, array $columns, array $rows) {
        fwrite($handle, "\xEF\xBB\xBF");
        $head = [];
        foreach ($columns as $c) {
            $head[] = self::csv_cell($c['label'], 'string');
        }
        fwrite($handle, self::csv_line($head));
        foreach ($rows as $row) {
            $cells = [];
            foreach ($columns as $key => $c) {
                $cells[] = self::csv_cell(isset($row[$key]) ? $row[$key] : null, $c['type']);
            }
            fwrite($handle, self::csv_line($cells));
        }
    }

    public static function json(array $columns, array $rows) {
        $out = [];
        foreach ($rows as $row) {
            $obj = [];
            foreach ($columns as $key => $c) {
                $obj[$key] = self::json_value(isset($row[$key]) ? $row[$key] : null, $c['type']);
            }
            $out[] = $obj;
        }
        return wp_json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function xlsx_available() {
        return class_exists('\\ZipArchive');
    }

    /** Valid UTF-8 without the characters XML 1.0 does not allow, escaped. */
    protected static function xml($s) {
        $s = (string) $s;
        // Invalid UTF-8 would make htmlspecialchars() return '' (an empty cell)
        if (function_exists('mb_check_encoding') && function_exists('mb_convert_encoding') && !mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252'); // legacy Latin text
        } elseif (function_exists('wp_check_invalid_utf8') && '' !== $s && '' === wp_check_invalid_utf8($s)) {
            $s = wp_check_invalid_utf8($s, true); // strips the invalid bytes
        }
        $clean = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s);
        if (null === $clean) {
            $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
        }
        return htmlspecialchars((string) $clean, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    protected static function col_letter($n) {
        $s = '';
        $n++;
        while ($n > 0) {
            $m = ($n - 1) % 26;
            $s = chr(65 + $m) . $s;
            $n = (int) (($n - $m) / 26);
        }
        return $s;
    }

    /**
     * Write a minimal SpreadsheetML workbook (one sheet, bold header, frozen
     * first row, inline strings, numeric cells) to $path.
     *
     * @return bool
     */
    public static function write_xlsx($path, $sheet_name, array $columns, array $rows) {
        if (!self::xlsx_available()) {
            return false;
        }
        $zip = new \ZipArchive();
        if (true !== $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
            return false;
        }
        $sheet_name = preg_replace('/[\[\]\*\?\/\\\\:]/', ' ', (string) $sheet_name);
        $sheet_name = function_exists('mb_substr') ? mb_substr($sheet_name, 0, 31, 'UTF-8') : substr($sheet_name, 0, 31);
        $sheet_name = '' !== trim((string) $sheet_name) ? $sheet_name : 'Sheet1';

        $zip->addFromString('[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . self::xml($sheet_name) . '" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        // Styles: 0 default, 1 bold header, 2 money (#,##0.00)
        $zip->addFromString('xl/styles.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/><family val="2"/></font><font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>');

        // Sheet
        $keys = array_keys($columns);
        $widths = [];
        foreach ($keys as $i => $key) {
            $widths[$i] = max(8, min(60, (int) (function_exists('mb_strlen') ? mb_strlen($columns[$key]['label']) : strlen($columns[$key]['label'])) + 2));
        }
        $xml_rows = '';
        $cells = '';
        foreach ($keys as $i => $key) {
            $cells .= '<c r="' . self::col_letter($i) . '1" t="inlineStr" s="1"><is><t xml:space="preserve">' . self::xml($columns[$key]['label']) . '</t></is></c>';
        }
        $xml_rows .= '<row r="1">' . $cells . '</row>';
        $r = 1;
        foreach ($rows as $row) {
            $r++;
            $cells = '';
            foreach ($keys as $i => $key) {
                $type = $columns[$key]['type'];
                $v = isset($row[$key]) ? $row[$key] : null;
                $ref = self::col_letter($i) . $r;
                if (null === $v || ('' === $v && 'bool' !== $type)) {
                    continue;
                }
                if (in_array($type, ['int', 'money', 'decimal'], true) && is_numeric($v)) {
                    $num = 'int' === $type ? (string) (int) $v : self::decimal_string($v);
                    $cells .= '<c r="' . $ref . '"' . ('money' === $type ? ' s="2"' : '') . '><v>' . $num . '</v></c>';
                    continue;
                }
                $s = 'bool' === $type ? ($v ? 'Yes' : 'No') : (string) $v;
                $len = function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
                $widths[$i] = max($widths[$i], min(60, $len + 2));
                $cells .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . self::xml($s) . '</t></is></c>';
            }
            $xml_rows .= '<row r="' . $r . '">' . $cells . '</row>';
        }
        $cols = '';
        foreach ($widths as $i => $w) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (int) $w . '" customWidth="1"/>';
        }
        $last = self::col_letter(max(0, count($keys) - 1)) . max(1, $r);
        $zip->addFromString('xl/worksheets/sheet1.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="A1:' . $last . '"/>'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . ($cols ? '<cols>' . $cols . '</cols>' : '')
            . '<sheetData>' . $xml_rows . '</sheetData>'
            . '</worksheet>');
        return $zip->close();
    }

    /** gps-<dataset>-<scope>-<Y-m-d>.<ext> */
    public static function filename(array $f, $ext) {
        $scope = 'all' === $f['scope'] ? 'all' : sanitize_title(self::scope_label($f['scope']));
        $scope = substr($scope ?: 'all', 0, 40);
        return 'gps-' . str_replace('_', '-', $f['dataset']) . '-' . trim($scope, '-') . '-' . current_time('Y-m-d') . '.' . $ext;
    }

    /* ============================================================
     * Endpoints
     * ============================================================ */

    /** Rows for the live count, cached 60 s per filter set (columns do not change the rows). */
    protected static function cached_rows(array $f) {
        $sig = $f;
        unset($sig['cols']);
        $key = 'gpsc_rx_' . md5(wp_json_encode($sig) . '|' . get_current_user_id() . '|' . get_option(Report_Data::GEN_OPT, 1));
        $rows = get_transient($key);
        if (!is_array($rows)) {
            $rows = self::rows($f);
            set_transient($key, $rows, 60);
        }
        return $rows;
    }

    public static function ajax_count() {
        check_ajax_referer(self::NONCE, 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('You do not have permission to export reports.', 'gps-courses')], 403);
        }
        $f = self::filters_from($_POST);
        $rows = self::cached_rows($f);
        $cols = self::columns($f);
        $preview = [];
        foreach (array_slice($rows, 0, 5) as $row) {
            $line = [];
            foreach ($cols as $key => $c) {
                $line[] = self::display_cell(isset($row[$key]) ? $row[$key] : null, $c['type']);
            }
            $preview[] = $line;
        }
        wp_send_json_success([
            'count'    => count($rows),
            'columns'  => array_values(wp_list_pluck($cols, 'label')),
            'preview'  => $preview,
            'filename' => self::filename($f, 'xlsx'),
        ]);
    }

    public static function handle_download() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to export reports.', 'gps-courses'), 403);
        }
        check_admin_referer(self::NONCE);
        $f = self::filters_from($_POST);
        $format = isset($_POST['format']) ? sanitize_key(wp_unslash($_POST['format'])) : 'csv';
        if (!in_array($format, ['xlsx', 'csv', 'json'], true) || ('xlsx' === $format && !self::xlsx_available())) {
            $format = 'csv';
        }
        $columns = self::columns($f);
        if (!$columns) {
            wp_die(esc_html__('Pick at least one column.', 'gps-courses'));
        }
        $rows = self::rows($f);
        self::log($f, count($rows), $format);
        $name = self::filename($f, $format);

        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . $name . '"');

        if ('json' === $format) {
            header('Content-Type: application/json; charset=utf-8');
            echo self::json($columns, $rows); // JSON body
            exit;
        }
        if ('xlsx' === $format) {
            if (!function_exists('wp_tempnam')) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }
            $tmp = wp_tempnam($name);
            $sets = self::datasets();
            if ($tmp && self::write_xlsx($tmp, $sets[$f['dataset']]['label'], $columns, $rows)) {
                header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
                header('Content-Length: ' . filesize($tmp));
                readfile($tmp);
                @unlink($tmp);
                exit;
            }
            if ($tmp) {
                @unlink($tmp);
            }
            header('Content-Disposition: attachment; filename="' . self::filename($f, 'csv') . '"');
        }
        header('Content-Type: text/csv; charset=utf-8');
        $out = fopen('php://output', 'w');
        self::write_csv($out, $columns, $rows);
        fclose($out);
        exit;
    }

    /** Remember the last 10 exports. */
    protected static function log(array $f, $rows, $format) {
        $user = wp_get_current_user();
        $sets = self::datasets();
        $parts = [self::scope_label($f['scope'])];
        if ($f['from'] || $f['to']) {
            $parts[] = trim(($f['from'] ?: '…') . ' – ' . ($f['to'] ?: '…'));
        }
        if ($f['inactive']) {
            $parts[] = __('incl. inactive', 'gps-courses');
        }
        if ($f['test']) {
            $parts[] = __('incl. test orders', 'gps-courses');
        }
        $log = get_option(self::LOG, []);
        $log = is_array($log) ? $log : [];
        array_unshift($log, [
            'user'    => $user && $user->exists() ? $user->display_name : '',
            'dataset' => $sets[$f['dataset']]['label'],
            'summary' => implode(' · ', $parts),
            'rows'    => (int) $rows,
            'format'  => $format,
            'time'    => current_time('mysql'),
        ]);
        update_option(self::LOG, array_slice($log, 0, 10), false);
    }

    /* ============================================================
     * Page
     * ============================================================ */

    public static function render_page() {
        $f    = self::filters_from($_GET);
        // Defaults when nothing was picked yet: no date limit, default columns
        $sets = self::datasets();
        $ds   = $sets[$f['dataset']];
        $base = admin_url('admin.php?page=' . Reports_Dashboard::PAGE . '&view=exports');
        $xlsx = self::xlsx_available();
        ?>
        <nav class="gps-rd-crumbs" aria-label="<?php esc_attr_e('Breadcrumb', 'gps-courses'); ?>"><a href="<?php echo esc_url(admin_url('admin.php?page=' . Reports_Dashboard::PAGE)); ?>"><?php esc_html_e('Reports', 'gps-courses'); ?></a> <span aria-hidden="true">›</span> <span aria-current="page"><?php esc_html_e('Exports', 'gps-courses'); ?></span></nav>
        <header class="gps-rd-header">
            <div class="gps-rd-header__title">
                <h2 class="gps-rd-h1"><?php esc_html_e('Exports', 'gps-courses'); ?></h2>
                <p><?php esc_html_e('Pick a dataset, filter it, choose the columns. Files open cleanly in Excel and Google Sheets.', 'gps-courses'); ?></p>
            </div>
        </header>

        <div class="gps-rd-exports">
            <nav class="gps-rd-datasets" aria-label="<?php esc_attr_e('Datasets', 'gps-courses'); ?>">
                <?php foreach ($sets as $key => $s):
                    $on = $key === $f['dataset']; ?>
                    <a href="<?php echo esc_url(add_query_arg(['dataset' => $key, 'from' => $f['from'], 'to' => $f['to']], $base)); ?>"<?php echo $on ? ' class="is-current" aria-current="page"' : ''; ?>>
                        <strong><?php echo esc_html($s['label']); ?></strong>
                        <span><?php echo esc_html($s['desc']); ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <section class="gps-rd-card gps-rd-export" aria-labelledby="gps-rd-cfg-h">
                <h2 id="gps-rd-cfg-h"><?php echo esc_html($ds['label']); ?></h2>
                <p class="gps-rd-muted"><?php echo esc_html($ds['desc']); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-gps-rd-export>
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                    <input type="hidden" name="dataset" value="<?php echo esc_attr($f['dataset']); ?>">
                    <?php wp_nonce_field(self::NONCE); ?>
                    <?php if ('audience' === $f['dataset'] && class_exists(__NAMESPACE__ . '\\Audience_Report')): ?>
                    <div class="gps-rd-fields">
                        <?php Audience_Report::filter_fields($f['aud']); ?>
                    </div>
                    <?php endif; ?>
                    <?php if ('none' !== $ds['scope']): ?>
                    <div class="gps-rd-fields">
                        <label><?php echo esc_html('qr' === $ds['scope'] ? __('QR page', 'gps-courses') : ('seminar' === $ds['scope'] ? __('Seminar', 'gps-courses') : __('Course', 'gps-courses'))); ?>
                            <select name="scope"><?php echo self::scope_options($ds['scope'], $f['scope']); // escaped in scope_options() ?></select>
                        </label>
                        <label><?php
                            /* translators: %s: date field, e.g. Purchase date */
                            echo esc_html(sprintf(__('%s from', 'gps-courses'), $ds['date'])); ?>
                            <input type="date" name="from" value="<?php echo esc_attr($f['from']); ?>">
                        </label>
                        <label><?php esc_html_e('to', 'gps-courses'); ?>
                            <input type="date" name="to" value="<?php echo esc_attr($f['to']); ?>">
                        </label>
                    </div>
                    <?php endif; ?>
                    <div class="gps-rd-fields">
                        <?php if ('' !== $ds['inactive']): ?>
                            <label class="gps-rd-check"><input type="checkbox" name="inactive" value="1" <?php checked($f['inactive']); ?>> <?php echo esc_html($ds['inactive']); ?></label>
                        <?php endif; ?>
                        <?php if ($ds['test']): ?>
                            <label class="gps-rd-check"><input type="checkbox" name="test" value="1" <?php checked($f['test']); ?>> <?php esc_html_e('Include test orders', 'gps-courses'); ?></label>
                        <?php endif; ?>
                    </div>
                    <fieldset class="gps-rd-cols">
                        <legend><?php esc_html_e('Columns', 'gps-courses'); ?></legend>
                        <div>
                            <?php foreach ($ds['columns'] as $key => $c):
                                $on = $f['cols'] ? in_array($key, $f['cols'], true) : $c[2]; ?>
                                <label class="gps-rd-check"><input type="checkbox" name="cols[]" value="<?php echo esc_attr($key); ?>" <?php checked($on); ?>> <?php echo esc_html($c[0]); ?></label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <p class="gps-rd-count-line" aria-live="polite"><strong data-gps-rd-rows><?php esc_html_e('Counting rows…', 'gps-courses'); ?></strong></p>
                    <div class="gps-rd-preview" data-gps-rd-preview hidden></div>
                    <div class="gps-rd-actions">
                        <?php if ($xlsx): ?>
                            <button type="submit" name="format" value="xlsx" class="gps-rd-btn gps-rd-btn--primary"><?php esc_html_e('Download Excel (.xlsx)', 'gps-courses'); ?></button>
                        <?php endif; ?>
                        <button type="submit" name="format" value="csv" class="gps-rd-btn<?php echo $xlsx ? '' : ' gps-rd-btn--primary'; ?>"><?php esc_html_e('Download CSV', 'gps-courses'); ?></button>
                        <button type="submit" name="format" value="json" class="gps-rd-btn"><?php esc_html_e('Download JSON', 'gps-courses'); ?></button>
                        <span class="gps-rd-muted"><?php esc_html_e('File name:', 'gps-courses'); ?> <code data-gps-rd-filename><?php echo esc_html(self::filename($f, $xlsx ? 'xlsx' : 'csv')); ?></code></span>
                    </div>
                    <?php if (!$xlsx): ?>
                        <p class="gps-rd-notice"><?php esc_html_e('Excel downloads need the PHP Zip extension (ZipArchive), which this server does not have. CSV files open in Excel too.', 'gps-courses'); ?></p>
                    <?php endif; ?>
                </form>
            </section>
        </div>

        <section class="gps-rd-card" aria-labelledby="gps-rd-recent-h">
            <h2 id="gps-rd-recent-h"><?php esc_html_e('Recent exports', 'gps-courses'); ?></h2>
            <?php $log = get_option(self::LOG, []);
            if (!is_array($log) || !$log): ?>
                <p class="gps-rd-empty"><?php esc_html_e('No exports yet.', 'gps-courses'); ?></p>
            <?php else: ?>
                <ul class="gps-rd-recent">
                    <?php foreach ($log as $e): ?>
                        <li>
                            <span><strong><?php echo esc_html($e['dataset']); ?></strong> · <?php echo esc_html($e['summary']); ?> · <?php
                                /* translators: %s: number of rows */
                                echo esc_html(sprintf(_n('%s row', '%s rows', (int) $e['rows'], 'gps-courses'), number_format_i18n((int) $e['rows']))); ?> · <?php echo esc_html(strtoupper($e['format'])); ?></span>
                            <span class="gps-rd-muted"><?php echo esc_html(trim($e['user'] . ' · ' . Reports_Dashboard::when($e['time']), ' ·')); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        <?php
    }
}
