<?php
/**
 * Public PHP API of GPS Courses for other plugins (GIA / WC Cart Recovery Pro).
 *
 * Stable functions so other plugins stop reading GPS Courses tables directly.
 * Contract version in gpsc_api_version(); add functions, don't change shapes.
 */

if (!defined('ABSPATH')) exit;

if (!function_exists('gpsc_api_version')) {
    function gpsc_api_version() {
        // 1.1: gpsc_catalog(); 1.2: gpsc_interest_add(), catalog 'program' + 'other_editions';
        // 1.3: catalog course details (instructors, hours, schedule, format, audience, included,
        //      prerequisites, refund_policy, past_runs), 'past_courses', 'contact', seminar policies
        // 1.4: gpsc_course_availability(), gpsc_course(), gpsc_seminar_availability(),
        //      gpsc_program_for_product(), gpsc_is_test_order() (GIA no longer reads GPS
        //      Courses tables or meta)
        return '1.4';
    }
}

if (!function_exists('gpsc_waitlist_add')) {
    /**
     * Add someone to a course waitlist.
     *
     * @param array $data event_id (required), email (required), ticket_id, first_name,
     *                    last_name, phone, user_id.
     * @return array|WP_Error ['id', 'position', 'event_id', 'event_title', 'ticket_id', 'ticket_name']
     */
    function gpsc_waitlist_add(array $data) {
        $event_id = isset($data['event_id']) ? (int) $data['event_id'] : 0;
        $email    = isset($data['email']) ? sanitize_email($data['email']) : '';

        if (!$email || !is_email($email)) {
            return new WP_Error('invalid_email', __('Please provide a valid email address.', 'gps-courses'));
        }

        $event = $event_id ? get_post($event_id) : null;
        if (!$event || 'gps_event' !== $event->post_type || 'publish' !== $event->post_status) {
            return new WP_Error('invalid_event', __('The course was not found.', 'gps-courses'));
        }

        // Upcoming courses only
        $start = (string) get_post_meta($event_id, '_gps_start_date', true);
        $end   = (string) get_post_meta($event_id, '_gps_end_date', true) ?: $start;
        if ($end && $end < current_time('Y-m-d')) {
            return new WP_Error('past_event', __('This course has already taken place.', 'gps-courses'));
        }

        // A course with editions: the waitlist row belongs to its current edition
        $edition_id = \GPSC\Editions::resolve($event_id);

        // The ticket must belong to this course; otherwise use its first active ticket
        $ticket_id = isset($data['ticket_id']) ? (int) $data['ticket_id'] : 0;
        if ($ticket_id && (int) get_post_meta($ticket_id, '_gps_event_id', true) !== $edition_id) {
            $ticket_id = 0;
        }
        if (!$ticket_id) {
            $tickets = \GPSC\Tickets::get_active_tickets($edition_id);
            if (!$tickets) {
                $tickets = get_posts([
                    'post_type'   => 'gps_ticket',
                    'numberposts' => 1,
                    'post_status' => 'publish',
                    'meta_query'  => [['key' => '_gps_event_id', 'value' => $edition_id, 'type' => 'NUMERIC']],
                ]);
            }
            $ticket_id = $tickets ? (int) (is_object($tickets[0]) ? $tickets[0]->ID : $tickets[0]) : 0;
        }
        if (!$ticket_id) {
            return new WP_Error('no_ticket', __('This course has no ticket types yet.', 'gps-courses'));
        }

        // Abuse guard: per email and per IP, per hour
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        foreach (['e' => strtolower($email), 'i' => $ip] as $kind => $who) {
            $key  = 'gpsc_wl_' . $kind . '_' . md5($who . '|' . (int) floor(time() / HOUR_IN_SECONDS));
            $hits = (int) get_transient($key);
            if ($hits >= ('e' === $kind ? 5 : 10)) {
                return new WP_Error('rate_limited', __('Too many waitlist requests. Please try again later.', 'gps-courses'));
            }
            set_transient($key, $hits + 1, HOUR_IN_SECONDS);
        }

        $result = \GPSC\Waitlist::add_to_waitlist(
            $ticket_id,
            $edition_id,
            $email,
            isset($data['first_name']) ? sanitize_text_field($data['first_name']) : '',
            isset($data['last_name']) ? sanitize_text_field($data['last_name']) : '',
            isset($data['phone']) ? sanitize_text_field($data['phone']) : '',
            isset($data['user_id']) ? (int) $data['user_id'] : 0
        );
        if (is_wp_error($result)) {
            return $result;
        }

        return [
            'id'          => (int) $result['id'],
            'position'    => (int) $result['position'],
            'event_id'    => $event_id,
            'event_title' => get_the_title($event_id),
            'ticket_id'   => $ticket_id,
            'ticket_name' => get_the_title($ticket_id),
        ];
    }
}

if (!function_exists('gpsc_waitlist_status')) {
    /**
     * Server-side only: is this email on the waitlist for this course?
     * Never expose the result through a public endpoint (it would reveal
     * which courses a person is waiting for).
     *
     * @return array|null null when not on the waitlist; otherwise ['position', 'status', 'ticket_id']
     */
    function gpsc_waitlist_status($email, $event_id) {
        global $wpdb;
        $email = sanitize_email($email);
        if (!$email || !(int) $event_id) {
            return null;
        }
        $event_id = \GPSC\Editions::resolve($event_id); // rows are stored on the course's current edition
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT position, status, ticket_type_id FROM {$wpdb->prefix}gps_waitlist
             WHERE email = %s AND event_id = %d AND status IN ('waiting', 'notified') AND ticket_type_id > 0
             ORDER BY created_at DESC LIMIT 1",
            $email,
            (int) $event_id
        ));
        return $row ? ['position' => (int) $row->position, 'status' => $row->status, 'ticket_id' => (int) $row->ticket_type_id] : null;
    }
}

if (!function_exists('gpsc_interest_add')) {
    /**
     * Add someone to a course's "next dates" interest list: they get one email
     * when the course, or a new edition of the same program, opens for
     * registration. For courses that have taken place, are in progress or
     * whose registration hasn't opened yet. An open course returns the
     * 'registration_open' error; a sold-out one 'sold_out' (use gpsc_waitlist_add()).
     *
     * @param array $data event_id (required), email (required), first_name, last_name, user_id.
     * @return array|WP_Error ['id', 'status' => 'waiting', 'already' (bool), 'event_id', 'event_title',
     *                         'stage' (open|sold_out|soon|in_progress|past)]
     */
    function gpsc_interest_add(array $data) {
        if (!class_exists('\GPSC\Interest_List')) {
            return new WP_Error('unavailable', __('The interest list is not available.', 'gps-courses'));
        }
        return \GPSC\Interest_List::add($data);
    }
}

/*
 * API 1.4: what GIA (WC Cart Recovery Pro) relies on instead of reading GPS
 * Courses tables and post meta. GIA calls each function behind function_exists()
 * and treats a missing function or a null result as "unknown". Shapes only grow:
 * keys are added, never renamed or removed.
 *
 * - gpsc_course_availability($event_id)  can the course be booked, with which tickets
 * - gpsc_course($event_id)               one course's facts (upcoming or past) + availability
 * - gpsc_seminar_availability($seminar_id) program seats, tuition, sessions (single-session sales)
 * - gpsc_program_for_product($product_id) which course / seminar / session a product sells
 * - gpsc_is_test_order($order)           test orders never count as conversions
 * - gpsc_waitlist_add(), gpsc_waitlist_status(), gpsc_interest_add() (above) for the lists
 * - gpsc_seminars_offered()              false while the Monthly Seminars are hidden from the public
 *
 * Monthly Seminars hidden (Settings › Monthly Seminars › Public visibility = Hidden):
 * gpsc_catalog() lists no seminars and adds 'seminars_offered' => false;
 * gpsc_seminar_availability() adds 'offered' => false with no seats or single
 * sessions on sale and no waitlist; gpsc_program_for_product() adds 'offered' => false
 * for a seminar or session product. While visible, every result is as before.
 */

if (!function_exists('gpsc_seminars_offered')) {
    /** Is the Monthly Seminars program offered on the public site? */
    function gpsc_seminars_offered() {
        return !class_exists('\GPSC\Seminars') || \GPSC\Seminars::is_public();
    }
}

if (!function_exists('gpsc_course_availability')) {
    /**
     * Can this course be booked right now, and with which tickets? Same rules as
     * the course page and /courses/: the active tickets of the course's current
     * edition; a ticket is sold out when marked so or out of seats.
     *
     * @param int $event_id gps_event ID (a master course or an edition).
     * @return array|null null when not a published course; otherwise:
     *   'event_id', 'edition_id' (the edition that sells), 'title', 'url' (the page to
     *   link: an edition's master), 'start', 'end' (Y-m-d), 'when',
     *   'stage'        open | sold_out | soon | in_progress | past (Course_Stage::get()),
     *   'sales_closed' (bool) every ticket's sale ended (a 'soon' course whose registration closed),
     *   'is_sold_out'  (bool) no active ticket can be bought (all sold out, or none active),
     *   'is_available' (bool) at least one active ticket can be bought,
     *   'reason'       available | sold_out | manual_override | no_tickets,
     *   'seats_left'   (int|null) seats on sale in total; null when a ticket has no seat limit,
     *   'waitlist_enabled' (bool) gpsc_waitlist_add() takes sign-ups (stage sold_out),
     *   'interest_enabled' (bool) gpsc_interest_add() takes sign-ups (past, in progress, soon),
     *   'next_open_edition' (array|null) id, title, url, start, end, when, status,
     *   'tickets' => [[ 'id', 'name', 'type', 'price' (float|null), 'sold_out', 'manual_sold_out',
     *                   'seats_left' (int|null = no limit), 'total', 'sold', 'unlimited',
     *                   'sale_starts', 'sale_ends' ("Y-m-d H:i" or '') ], ...]
     */
    function gpsc_course_availability($event_id) {
        $event_id = (int) $event_id;
        $post     = $event_id ? get_post($event_id) : null;
        if (!$post || 'gps_event' !== $post->post_type || 'publish' !== $post->post_status) {
            return null;
        }

        $tickets   = [];
        $open      = 0;
        $manual    = false;
        $seats     = 0;
        $unlimited = false;
        foreach ((array) \GPSC\Tickets::get_active_tickets($event_id) as $t) {
            $tid      = is_object($t) ? (int) $t->ID : (int) $t;
            $stock    = \GPSC\Tickets::get_ticket_stock($tid);
            $sold_out = \GPSC\Tickets::is_sold_out($tid);
            $is_man   = \GPSC\Tickets::is_manually_sold_out($tid);
            $price    = get_post_meta($tid, '_gps_ticket_price', true);
            $tickets[] = [
                'id'              => $tid,
                'name'            => html_entity_decode(get_the_title($tid), ENT_QUOTES, 'UTF-8'),
                'type'            => (string) get_post_meta($tid, '_gps_ticket_type', true),
                'price'           => '' === $price || null === $price ? null : (float) $price,
                'sold_out'        => (bool) $sold_out,
                'manual_sold_out' => $is_man,
                'seats_left'      => $stock['unlimited'] ? null : (int) $stock['available'],
                'total'           => (int) $stock['total'],
                'sold'            => (int) $stock['sold'],
                'unlimited'       => (bool) $stock['unlimited'],
                'sale_starts'     => str_replace('T', ' ', (string) get_post_meta($tid, '_gps_ticket_start_date', true)),
                'sale_ends'       => str_replace('T', ' ', (string) get_post_meta($tid, '_gps_ticket_end_date', true)),
            ];
            $manual = $manual || $is_man;
            if (!$sold_out) {
                $open++;
                if ($stock['unlimited']) {
                    $unlimited = true;
                } else {
                    $seats += (int) $stock['available'];
                }
            }
        }

        if (!$tickets) {
            $reason = 'no_tickets';
        } elseif (!$open) {
            $reason = $manual ? 'manual_override' : 'sold_out';
        } else {
            $reason = 'available';
        }

        $has_stage = class_exists('\GPSC\Course_Stage');
        $stage     = $has_stage ? (string) \GPSC\Course_Stage::get($event_id) : ($open ? 'open' : ($tickets ? 'sold_out' : 'soon'));
        list($start, $end) = $has_stage ? \GPSC\Course_Stage::dates($event_id) : ['', ''];
        $master    = (int) \GPSC\Editions::of($event_id);

        return [
            'event_id'          => $event_id,
            'edition_id'        => (int) \GPSC\Editions::resolve($event_id),
            'title'             => html_entity_decode(wp_strip_all_tags(get_the_title($event_id)), ENT_QUOTES, 'UTF-8'),
            'url'               => (string) get_permalink($master ?: $event_id),
            'start'             => $start,
            'end'               => $end,
            'when'              => $has_stage ? html_entity_decode(\GPSC\Course_Stage::format_range($start, $end), ENT_QUOTES, 'UTF-8') : '',
            'stage'             => $stage,
            'sales_closed'      => $has_stage && 'soon' === $stage && \GPSC\Course_Stage::sales_closed($event_id),
            'is_sold_out'       => !$open,
            'is_available'      => $open > 0 && (!$has_stage || 'open' === $stage), // buyable now
            'reason'            => $reason,
            'seats_left'        => $unlimited ? null : $seats,
            'waitlist_enabled'  => 'sold_out' === $stage && class_exists('\GPSC\Waitlist'),
            'interest_enabled'  => in_array($stage, ['past', 'in_progress', 'soon'], true) && class_exists('\GPSC\Interest_List'),
            'next_open_edition' => $has_stage && 'open' !== $stage ? \GPSC\Course_Stage::next_open_edition($event_id) : null,
            'tickets'           => $tickets,
        ];
    }
}

if (!function_exists('gpsc_course')) {
    /**
     * One course's facts, upcoming or past, as the course page shows them, plus its
     * availability. For a course in a visitor's cart or one the chat is about.
     *
     * @param int $event_id gps_event ID.
     * @return array|null null when not a published course; otherwise the
     *   gpsc_course_availability() keys plus 'id', 'venue', 'address' (one line), 'city',
     *   'ce' (float), 'ce_label' ("2.5"), 'price' (lowest open ticket, float|null),
     *   'summary', 'description', 'objectives' (string[]), 'instructors', 'hours',
     *   'schedule', 'format', 'audience', 'included', 'prerequisites',
     *   'refund_policy', 'refund_policy_custom', 'past_runs' (as in gpsc_catalog()).
     */
    function gpsc_course($event_id) {
        $availability = gpsc_course_availability($event_id);
        if (!$availability) {
            return null;
        }
        $event_id = (int) $event_id;
        $card     = \GPSC\Course_Catalog::card_data(get_post($event_id), true);
        $today    = current_time('Y-m-d');

        $state   = (string) get_post_meta($event_id, '_gps_state', true);
        $address = implode(', ', array_filter(array_map('trim', [
            (string) get_post_meta($event_id, '_gps_address', true),
            (string) get_post_meta($event_id, '_gps_city', true),
            trim($state . ' ' . (string) get_post_meta($event_id, '_gps_zip', true)),
        ]), 'strlen'));

        $description = (string) get_post_meta($event_id, '_gps_course_description', true)
            ?: wp_strip_all_tags((string) get_post_meta($event_id, '_gps_description', true));
        if ('' === trim($description)) {
            $description = wp_strip_all_tags(strip_shortcodes((string) get_post_field('post_content', $event_id)));
        }

        return [
            'id'          => $event_id,
            'venue'       => gpsc_catalog_text($card['venue']),
            'address'     => gpsc_catalog_text($address),
            'city'        => gpsc_catalog_text($card['city']),
            'ce'          => (float) $card['ce'],
            'ce_label'    => class_exists('\GPSC\Credits') ? \GPSC\Credits::format($card['ce']) : (string) (0 + $card['ce']),
            'price'       => $card['price'],
            'summary'     => html_entity_decode((string) $card['excerpt'], ENT_QUOTES, 'UTF-8'),
            'description' => html_entity_decode(wp_trim_words($description, 150), ENT_QUOTES, 'UTF-8'),
            'objectives'  => gpsc_catalog_lines(get_post_meta($event_id, '_gps_objectives', true)),
        ] + $availability + gpsc_catalog_course_details($event_id, $today);
    }
}

if (!function_exists('gpsc_seminar_availability')) {
    /**
     * A monthly seminar program: seats, tuition, CE and every session, with the
     * sessions sold on their own (individual session tickets).
     *
     * @param int $seminar_id gps_seminar ID.
     * @return array|null null when not a published seminar; otherwise:
     *   'id', 'title', 'url', 'year', 'tuition' (float), 'capacity', 'enrolled', 'spots_left',
     *   'is_full', 'waitlist_enabled', 'program_sessions', 'ce_per_session', 'ce_total',
     *   'ce_label' (per session, "2"), 'makeup_allowed' (per year),
     *   'next_session' (a session row or null),
     *   'sessions' => [[ 'id', 'number', 'date' (Y-m-d), 'start_time', 'end_time' ("H:i"),
     *                    'topic', 'is_past', 'single_price' (float|null: not sold alone),
     *                    'single_seats_left' (int|null: no limit / not sold alone), 'ce' ], ...]
     *   ordered by session number.
     */
    function gpsc_seminar_availability($seminar_id) {
        $seminar_id = (int) $seminar_id;
        $post       = $seminar_id ? get_post($seminar_id) : null;
        if (!$post || 'gps_seminar' !== $post->post_type || 'publish' !== $post->post_status) {
            return null;
        }

        $info     = \GPSC\Seminars::get_seminar($seminar_id);
        $today    = current_time('Y-m-d');
        $page     = class_exists('\GPSC\Seminar_Page');
        $per      = $page ? (float) \GPSC\Seminar_Page::CE_PER_SESSION : 2.0;
        $count    = (int) apply_filters('gpsc_seminar_program_sessions', $page ? \GPSC\Seminar_Page::PROGRAM_SESSIONS : 10, $seminar_id);
        $singles  = class_exists('\GPSC\Session_Tickets');
        $capacity = (int) $info['capacity'];
        $enrolled = (int) $info['enrolled_count'];

        $sessions = [];
        $next     = null;
        foreach ((array) \GPSC\Seminars::get_sessions($seminar_id, 'session_number') as $r) {
            $alone = !empty($r->individual_sales_enabled) && isset($r->individual_price) && null !== $r->individual_price;
            $left  = null;
            if ($alone && $singles) {
                $available = (int) \GPSC\Session_Tickets::get_available_count((int) $r->id);
                $left      = PHP_INT_MAX === $available ? null : $available;
            }
            $row = [
                'id'                => (int) $r->id,
                'number'            => (int) $r->session_number,
                'date'              => (string) $r->session_date,
                'start_time'        => $r->session_time_start ? substr($r->session_time_start, 0, 5) : '',
                'end_time'          => $r->session_time_end ? substr($r->session_time_end, 0, 5) : '',
                'topic'             => gpsc_catalog_text($r->topic),
                'is_past'           => (string) $r->session_date < $today,
                'single_price'      => $alone ? (float) $r->individual_price : null,
                'single_seats_left' => $left,
                'ce'                => isset($r->individual_ce_credits) && null !== $r->individual_ce_credits ? (float) $r->individual_ce_credits : $per,
            ];
            $sessions[] = $row;
            if (!$row['is_past'] && (null === $next || strcmp($row['date'] . $row['start_time'], $next['date'] . $next['start_time']) < 0)) {
                $next = $row;
            }
        }

        $spots = max(0, $capacity - $enrolled);
        $out   = [
            'id'               => $seminar_id,
            'title'            => html_entity_decode(get_the_title($seminar_id), ENT_QUOTES, 'UTF-8'),
            'url'              => (string) get_permalink($seminar_id),
            'year'             => (int) $info['year'],
            'tuition'          => (float) (get_post_meta($seminar_id, '_gps_seminar_tuition', true) ?: 750),
            'capacity'         => $capacity,
            'enrolled'         => $enrolled,
            'spots_left'       => $spots,
            'is_full'          => $spots <= 0,
            'waitlist_enabled' => $spots <= 0 && class_exists('\GPSC\Seminar_Waitlist'),
            'program_sessions' => $count,
            'ce_per_session'   => $per,
            'ce_total'         => $count * $per,
            'ce_label'         => class_exists('\GPSC\Credits') ? \GPSC\Credits::format($per) : (string) (0 + $per),
            'makeup_allowed'   => 1,
            'next_session'     => $next,
            'sessions'         => $sessions,
        ];
        if (!gpsc_seminars_offered()) {
            // Program hidden from the public: same shape, nothing on sale
            $out['offered']          = false;
            $out['spots_left']       = 0;
            $out['is_full']          = true;
            $out['waitlist_enabled'] = false;
            foreach ($out['sessions'] as &$row) {
                $row['single_price']      = null;
                $row['single_seats_left'] = null;
            }
            unset($row);
            if ($out['next_session']) {
                $out['next_session']['single_price']      = null;
                $out['next_session']['single_seats_left'] = null;
            }
        }
        return $out;
    }
}

if (!function_exists('gpsc_program_for_product')) {
    /**
     * What a WooCommerce product sells.
     *
     * @param int $product_id
     * @return array|null ['type' => 'course', 'event_id', 'ticket_id'] |
     *                    ['type' => 'seminar', 'seminar_id'] |
     *                    ['type' => 'session', 'seminar_id', 'session_id'] (one seminar session) | null
     */
    function gpsc_program_for_product($product_id) {
        static $cache = [];
        $product_id = (int) $product_id;
        if ($product_id <= 0) {
            return null;
        }
        if (array_key_exists($product_id, $cache)) {
            return gpsc_program_offered($cache[$product_id]);
        }

        $found   = null;
        $tickets = get_posts([
            'post_type'     => 'gps_ticket',
            'post_status'   => 'publish',
            'numberposts'   => 1,
            'fields'        => 'ids',
            'no_found_rows' => true,
            'meta_query'    => [['key' => '_gps_wc_product_id', 'value' => $product_id, 'type' => 'NUMERIC']],
        ]);
        $event_id = $tickets ? (int) get_post_meta((int) $tickets[0], '_gps_event_id', true) : 0;
        if ($event_id && 'gps_event' === get_post_type($event_id)) {
            $found = ['type' => 'course', 'event_id' => $event_id, 'ticket_id' => (int) $tickets[0]];
        }

        if (!$found) {
            $seminar_id = class_exists('\GPSC\Seminar_Page') ? (int) \GPSC\Seminar_Page::seminar_for_product($product_id) : 0;
            if (!$seminar_id) {
                $seminars = get_posts([
                    'post_type'     => 'gps_seminar',
                    'post_status'   => 'publish',
                    'numberposts'   => 1,
                    'fields'        => 'ids',
                    'no_found_rows' => true,
                    'meta_query'    => [['key' => '_gps_seminar_product_id', 'value' => $product_id, 'type' => 'NUMERIC']],
                ]);
                $seminar_id = $seminars ? (int) $seminars[0] : 0;
            }
            if ($seminar_id) {
                $found = ['type' => 'seminar', 'seminar_id' => $seminar_id];
            }
        }

        if (!$found && class_exists('\GPSC\Session_Tickets')) {
            $session = \GPSC\Session_Tickets::get_session_by_product($product_id);
            if ($session) {
                $found = ['type' => 'session', 'seminar_id' => (int) $session->seminar_id, 'session_id' => (int) $session->id];
            }
        }

        $cache[$product_id] = $found;
        return gpsc_program_offered($found);
    }
}

if (!function_exists('gpsc_program_offered')) {
    /** @internal gpsc_program_for_product(): 'offered' => false on a seminar / session while the seminars are hidden. */
    function gpsc_program_offered($found) {
        if (is_array($found) && 'course' !== $found['type'] && !gpsc_seminars_offered()) {
            $found['offered'] = false;
        }
        return $found;
    }
}

if (!function_exists('gpsc_is_test_order')) {
    /**
     * Is this a test order (GPS Courses > Settings > Test orders)? Test orders never
     * count in reports or conversions; $0 orders are not test orders.
     *
     * @param \WC_Order|int $order_or_id
     * @return bool
     */
    function gpsc_is_test_order($order_or_id) {
        return class_exists('\GPSC\Test_Orders') && \GPSC\Test_Orders::is_test($order_or_id);
    }
}

if (!function_exists('gpsc_catalog_text')) {
    /** Plain, single-spaced text (no tags, entities decoded). @internal for gpsc_catalog() */
    function gpsc_catalog_text($text) {
        $text = html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}

if (!function_exists('gpsc_catalog_lines')) {
    /** One trimmed, non-empty item per line. @internal for gpsc_catalog() */
    function gpsc_catalog_lines($text) {
        return array_values(array_filter(array_map('gpsc_catalog_text', preg_split('/\r\n|\r|\n/', (string) $text)), 'strlen'));
    }
}

if (!function_exists('gpsc_catalog_person')) {
    /** A speaker as the catalog lists it, or null. @internal for gpsc_catalog() */
    function gpsc_catalog_person($speaker) {
        if (!is_array($speaker) || empty($speaker['name'])) {
            return null;
        }
        return [
            'id'          => isset($speaker['id']) ? (int) $speaker['id'] : 0,
            'name'        => gpsc_catalog_text($speaker['name']),
            'credentials' => gpsc_catalog_text(isset($speaker['cred']) ? $speaker['cred'] : ''),
            'full'        => gpsc_catalog_text(isset($speaker['full']) ? $speaker['full'] : $speaker['name']), // "Name, Credentials"
            'url'         => isset($speaker['url']) ? (string) $speaker['url'] : '',
        ];
    }
}

if (!function_exists('gpsc_catalog_instructors')) {
    /** Instructors of a course (its Speaker profiles; else the free-text instructor). @internal */
    function gpsc_catalog_instructors($event_id) {
        $out = [];
        if (class_exists('\GPSC\Course_Page') && method_exists('\GPSC\Course_Page', 'speakers')) {
            foreach ((array) \GPSC\Course_Page::speakers($event_id) as $s) {
                if ($p = gpsc_catalog_person($s)) {
                    $out[] = $p;
                }
            }
        }
        if (!$out) {
            $name = gpsc_catalog_text(get_post_meta($event_id, '_gps_instructor', true));
            if ('' !== $name) {
                $out[] = ['id' => 0, 'name' => $name, 'credentials' => '', 'full' => $name, 'url' => ''];
            }
        }
        return $out;
    }
}

if (!function_exists('gpsc_catalog_course_details')) {
    /**
     * What the course page shows beyond dates and tickets: instructors, hours,
     * day-by-day schedule, format, audience, inclusions, prerequisites, refund
     * policy and earlier runs. Same sources as templates/single-gps_event.php.
     * @internal for gpsc_catalog()
     */
    function gpsc_catalog_course_details($event_id, $today) {
        $event_id = (int) $event_id;
        $has_page = class_exists('\GPSC\Course_Page');

        // Daily hours ("8:00 AM–5:00 PM"), as in the page's Dates fact
        $t_start = (string) get_post_meta($event_id, '_gps_start_time', true);
        $t_end   = (string) get_post_meta($event_id, '_gps_end_time', true);
        $hours   = class_exists('\GPSC\Hero_Slider') && method_exists('\GPSC\Hero_Slider', 'time_range')
            ? \GPSC\Hero_Slider::time_range($t_start, $t_end)
            : trim($t_start . ($t_end ? ' - ' . $t_end : ''));

        // Agenda: per day, first and last time plus the session titles
        $schedule = [];
        if ($has_page && method_exists('\GPSC\Course_Page', 'agenda')) {
            foreach ((array) \GPSC\Course_Page::agenda($event_id) as $day) {
                $rows  = isset($day['rows']) ? (array) $day['rows'] : [];
                $first = $rows ? reset($rows) : null;
                $last  = $rows ? end($rows) : null;
                $items = [];
                foreach (array_slice($rows, 0, 20) as $r) {
                    $items[] = trim((string) $r['start'] . ' ' . gpsc_catalog_text($r['title']));
                }
                $schedule[] = [
                    'label' => gpsc_catalog_text($day['label']),
                    'date'  => (string) $day['date'],
                    'from'  => $first ? (string) $first['start'] : '',
                    'to'    => $last ? (string) ($last['until'] ?: $last['start']) : '',
                    'items' => $items,
                ];
            }
        }

        // Earlier runs of the same course (editions that already ended)
        $past_runs = [];
        if (class_exists('\GPSC\Editions') && method_exists('\GPSC\Editions', 'all') && class_exists('\GPSC\Course_Stage')) {
            foreach ((array) \GPSC\Editions::all($event_id) as $p) {
                list($s, $e) = \GPSC\Course_Stage::dates($p->ID);
                if ('' !== $e && $e < $today) {
                    $past_runs[] = [
                        'id'   => (int) $p->ID,
                        'when' => html_entity_decode(\GPSC\Course_Stage::format_range($s, $e), ENT_QUOTES, 'UTF-8'),
                        'ce'   => (float) get_post_meta($p->ID, '_gps_ce_credits', true),
                    ];
                }
            }
        }

        return [
            'instructors'   => gpsc_catalog_instructors($event_id),
            'hours'         => html_entity_decode((string) $hours, ENT_QUOTES, 'UTF-8'),
            'schedule'      => $schedule, // label, date, from, to, items[] ("8:00 AM Lecture: ...")
            'format'        => gpsc_catalog_text(get_post_meta($event_id, '_gps_format', true)),        // hands-on / lecture / live surgery
            'audience'      => gpsc_catalog_text(get_post_meta($event_id, '_gps_audience', true)),      // who should attend
            'included'      => gpsc_catalog_lines(get_post_meta($event_id, '_gps_included', true)),     // what's included
            'prerequisites' => gpsc_catalog_text(get_post_meta($event_id, '_gps_prerequisites', true)),
            'refund_policy' => $has_page && method_exists('\GPSC\Course_Page', 'refund_lines')
                ? array_map('gpsc_catalog_text', (array) \GPSC\Course_Page::refund_lines($event_id))
                : [],
            // true when the course has its own refund rules (otherwise it is the site default below)
            'refund_policy_custom' => 'custom' === get_post_meta($event_id, '_gps_refund_mode', true)
                && '' !== trim((string) get_post_meta($event_id, '_gps_refund_text', true)),
            'past_runs'     => $past_runs, // id, when, ce
        ];
    }
}

if (!function_exists('gpsc_catalog_past_courses')) {
    /**
     * The most recent courses that already took place (top-level courses, newest
     * first). They can't be booked; the page offers "Notify me about the next dates".
     * @internal for gpsc_catalog()
     */
    function gpsc_catalog_past_courses($limit, $today) {
        $out = [];
        foreach (\GPSC\Course_Catalog::courses('past', $limit) as $c) {
            $next = class_exists('\GPSC\Course_Stage') ? \GPSC\Course_Stage::other_editions($c['id'], $today) : [];
            $out[] = [
                'id'          => (int) $c['id'],
                'title'       => html_entity_decode(wp_strip_all_tags($c['title']), ENT_QUOTES, 'UTF-8'),
                'url'         => $c['url'],
                'start'       => $c['start'],
                'end'         => $c['end'],
                'when'        => html_entity_decode($c['when'], ENT_QUOTES, 'UTF-8'),
                'ce'          => (float) $c['ce'],
                'instructors' => gpsc_catalog_instructors($c['id']),
                'past'        => true,
                'status'      => 'past',
                // An upcoming edition of the same program, when one is scheduled
                'next_edition' => $next ? $next[0] : null,
            ];
        }
        return $out;
    }
}

if (!function_exists('gpsc_catalog_seminar_details')) {
    /**
     * Seminar program facts from the seminar page settings (moderator, location,
     * policy FAQs) and its sessions (typical day and time). @internal for gpsc_catalog()
     *
     * @param int     $seminar_id
     * @param array[] $sessions   Upcoming sessions as gpsc_catalog() lists them.
     * @param float   $tuition
     */
    function gpsc_catalog_seminar_details($seminar_id, array $sessions, $tuition) {
        $page = class_exists('\GPSC\Seminar_Page');

        $per_session = $page ? (float) \GPSC\Seminar_Page::CE_PER_SESSION : 2.0;
        $count       = (int) apply_filters('gpsc_seminar_program_sessions', $page ? \GPSC\Seminar_Page::PROGRAM_SESSIONS : 10, $seminar_id);

        // Typical weekday and time: the most common among the upcoming sessions
        $days  = [];
        $times = [];
        foreach ($sessions as $x) {
            $ts = strtotime($x['date'] . ' 12:00:00');
            if ($ts) {
                $d = wp_date('l', $ts);
                $days[$d] = isset($days[$d]) ? $days[$d] + 1 : 1;
            }
            $range = $page
                ? \GPSC\Seminar_Page::time_range($x['start_time'], $x['end_time'])
                : trim($x['start_time'] . ($x['end_time'] ? '-' . $x['end_time'] : ''));
            if ('' !== $range) {
                $times[$range] = isset($times[$range]) ? $times[$range] + 1 : 1;
            }
        }
        arsort($days);
        arsort($times);

        $moderator = null;
        if ($page && class_exists('\GPSC\Course_Page')) {
            $mid = \GPSC\Seminar_Page::moderator_id();
            $moderator = $mid ? gpsc_catalog_person(\GPSC\Course_Page::speaker($mid)) : null;
        }

        $location = $page
            ? gpsc_catalog_lines(get_option(\GPSC\Seminar_Page::OPT_LOCATION, \GPSC\Seminar_Page::default_location()))
            : [];

        // Program policies: the seminar page's FAQ answers (Settings > Seminar page), placeholders filled
        $contact = class_exists('\GPSC\Course_Page') ? \GPSC\Course_Page::contact_email() : (string) get_option('admin_email');
        $faqs    = [];
        if ($page) {
            $money = '$' . number_format((float) $tuition, floor((float) $tuition) == (float) $tuition ? 0 : 2);
            foreach ((array) \GPSC\Seminar_Page::default_faqs() as $f) {
                $a = strtr((string) $f['a'], ['{contact_email}' => $contact, '{tuition}' => $money, '{ce_credits}' => (string) ($count * $per_session)]);
                $faqs[] = ['q' => gpsc_catalog_text($f['q']), 'a' => gpsc_catalog_text($a)];
            }
        }

        return [
            'moderator'        => $moderator, // id, name, credentials, full, url
            'program_sessions' => $count,
            'ce_per_session'   => $per_session,
            'ce_total'         => $count * $per_session,
            'typical_day'      => $days ? (string) key($days) : '',
            'typical_time'     => $times ? html_entity_decode((string) key($times), ENT_QUOTES, 'UTF-8') : '',
            'location'         => $location, // venue, street, city lines
            // Program rules (the FAQs below are the editable source; these are the standing rules)
            'policies'         => [
                /* translators: %d: sessions in the program */
                'membership'   => sprintf(__('Enroll at any time. Your membership starts at the next session after you enroll and covers your next %d sessions (it continues into the next cycle when needed).', 'gps-courses'), $count),
                'makeup'       => __('One make-up session is allowed per calendar year.', 'gps-courses'),
                /* translators: %s: CE credits per session */
                'ce'           => sprintf(__('Attendance is mandatory; CE credits are prorated at %s CE per session attended.', 'gps-courses'), 0 + $per_session),
                'certificates' => __('CE certificates are issued per semester, at the end of June and at the end of December.', 'gps-courses'),
                'refund'       => __('Tuition is not refundable or transferable.', 'gps-courses'),
            ],
            'faqs'             => $faqs, // q, a (plain text)
        ];
    }
}

if (!function_exists('gpsc_catalog')) {
    /**
     * What GPS offers right now: upcoming courses and current monthly seminars.
     * Same rules as the /courses/ page (upcoming until the end date, price from
     * tickets on sale, open / sold_out / soon). Cached; any change to courses,
     * tickets, seminars or an order refreshes it, and it expires every 15 minutes.
     *
     * @return array ['date', 'generated_at', 'courses' => [...], 'seminars' => [...],
     *                'past_courses' => [...], 'contact' => ['email', 'url']] (keys are only ever added)
     */
    function gpsc_catalog() {
        $today = current_time('Y-m-d');
        // The API version is part of the key so a new catalog shape is served right after an update
        $key   = 'gpsc_catalog_' . md5($today . '|' . (int) get_option('gpsc_catalog_ver', 0) . '|' . gpsc_api_version());
        $data  = get_transient($key);
        if (is_array($data)) {
            return gpsc_catalog_offered($data);
        }

        $courses = [];
        foreach (\GPSC\Course_Catalog::courses('upcoming', 50) as $c) {
            $tickets = [];
            foreach ((array) \GPSC\Tickets::get_active_tickets($c['id']) as $t) {
                $tid   = is_object($t) ? $t->ID : (int) $t;
                $stock = \GPSC\Tickets::get_ticket_stock($tid);
                $price = get_post_meta($tid, '_gps_ticket_price', true);
                $tickets[] = [
                    'id'        => $tid,
                    'name'      => html_entity_decode(get_the_title($tid), ENT_QUOTES, 'UTF-8'),
                    'price'     => '' === $price ? null : (float) $price,
                    'sold_out'  => \GPSC\Tickets::is_sold_out($tid),
                    'seats_left' => $stock['unlimited'] ? null : (int) $stock['available'],
                    'sale_ends' => str_replace('T', ' ', (string) get_post_meta($tid, '_gps_ticket_end_date', true)),
                ];
            }

            // No ticket on sale: "soon", or "closed" when every ticket's sale ended and
            // the course is near (an old edition's tickets don't close next year's)
            $status = $c['status'];
            if ('soon' === $status && $c['start'] && strtotime($c['start']) - strtotime($today) <= 45 * DAY_IN_SECONDS) {
                $all = get_posts([
                    'post_type'   => 'gps_ticket',
                    'post_status' => 'publish',
                    'numberposts' => -1,
                    'fields'      => 'ids',
                    'meta_query'  => [['key' => '_gps_event_id', 'value' => \GPSC\Editions::resolve($c['id']), 'type' => 'NUMERIC']],
                ]);
                $now   = str_replace(' ', 'T', current_time('Y-m-d H:i'));
                $ended = 0;
                foreach ($all as $tid) {
                    $end = (string) get_post_meta($tid, '_gps_ticket_end_date', true);
                    if ('' !== $end && $end < $now) {
                        $ended++;
                    }
                }
                if ($all && $ended === count($all)) {
                    $status = 'closed';
                }
            }

            $program = class_exists('\GPSC\Course_Stage') ? \GPSC\Course_Stage::program($c['id']) : null;
            $other   = $program ? \GPSC\Course_Stage::other_editions($c['id'], $today) : [];

            $description = (string) get_post_meta($c['id'], '_gps_course_description', true)
                ?: wp_strip_all_tags((string) get_post_meta($c['id'], '_gps_description', true));
            $courses[] = [
                'id'       => (int) $c['id'],
                'title'    => html_entity_decode(wp_strip_all_tags($c['title']), ENT_QUOTES, 'UTF-8'),
                'url'      => $c['url'],
                'start'    => $c['start'],
                'end'      => $c['end'],
                'when'     => html_entity_decode($c['when'], ENT_QUOTES, 'UTF-8'),
                'ce'       => (float) $c['ce'],
                'venue'    => $c['venue'],
                'city'     => $c['city'],
                'category' => $c['category'],
                'price'    => $c['price'],
                'status'   => $status, // open | sold_out | soon | closed
                'summary'  => html_entity_decode($c['excerpt'], ENT_QUOTES, 'UTF-8'),
                'description' => html_entity_decode(wp_trim_words($description, 150), ENT_QUOTES, 'UTF-8'),
                'objectives'  => trim((string) get_post_meta($c['id'], '_gps_objectives', true)),
                'tickets'  => $tickets,
                // Editions of the same course (gps_course_program); null / [] when not grouped
                'program'  => $program ? ['id' => (int) $program->term_id, 'name' => html_entity_decode($program->name, ENT_QUOTES, 'UTF-8'), 'slug' => $program->slug] : null,
                'other_editions' => $other, // upcoming: id, title, url, start, end, when, status (open|sold_out|soon)
            ] + gpsc_catalog_course_details($c['id'], $today); // 1.3: instructors, hours, schedule, format, ...
        }

        global $wpdb;
        $seminars = [];
        $year     = (int) current_time('Y');
        foreach (\GPSC\Seminars::get_all_seminars() as $s) {
            $sessions = $wpdb->get_results($wpdb->prepare(
                "SELECT session_number, session_date, session_time_start, session_time_end, topic,
                        individual_price, individual_ce_credits, individual_sales_enabled
                 FROM {$wpdb->prefix}gps_seminar_sessions
                 WHERE seminar_id = %d AND session_date >= %s
                 ORDER BY session_date ASC, session_time_start ASC",
                $s->ID,
                $today
            )) ?: [];
            $s_year = (int) get_post_meta($s->ID, '_gps_seminar_year', true);
            if (!$sessions && $s_year <= $year) {
                continue; // finished program (a future year may have no sessions yet)
            }
            $tuition = (float) (get_post_meta($s->ID, '_gps_seminar_tuition', true) ?: 750);
            $seminars[] = [
                'id'          => (int) $s->ID,
                'title'       => html_entity_decode(get_the_title($s), ENT_QUOTES, 'UTF-8'),
                'url'         => get_permalink($s),
                'year'        => $s_year,
                'tuition'     => $tuition,
                'spots_left'  => (int) \GPSC\Seminars::get_available_spots($s->ID),
                'sessions'    => array_map(function ($r) {
                    return [
                        'number'     => (int) $r->session_number,
                        'date'       => $r->session_date,
                        'start_time' => $r->session_time_start ? substr($r->session_time_start, 0, 5) : '',
                        'end_time'   => $r->session_time_end ? substr($r->session_time_end, 0, 5) : '',
                        'topic'      => (string) $r->topic,
                        // A single session can be bought on its own
                        'single_price' => !empty($r->individual_sales_enabled) && null !== $r->individual_price ? (float) $r->individual_price : null,
                        'ce'         => null !== $r->individual_ce_credits ? (float) $r->individual_ce_credits : 2.0,
                    ];
                }, $sessions),
            ];
            $last = count($seminars) - 1;
            // 1.3: moderator, typical day/time, program size, location, policies, FAQs
            $seminars[$last] += gpsc_catalog_seminar_details($s->ID, $seminars[$last]['sessions'], $tuition);
        }

        $contact_page = class_exists('\GPSC\Contact_Page') ? \GPSC\Contact_Page::page_id() : 0;
        $data = [
            'date'         => $today,
            'generated_at' => current_time('mysql'),
            'courses'      => $courses,
            'seminars'     => $seminars,
            // 1.3: the last courses that took place (can't be booked; "Notify me" on their page)
            'past_courses' => gpsc_catalog_past_courses(6, $today),
            // 1.3: the site-wide refund rules (courses without their own use these)
            'refund_policy_default' => class_exists('\GPSC\Course_Page') && method_exists('\GPSC\Course_Page', 'refund_lines')
                ? array_map('gpsc_catalog_text', (array) \GPSC\Course_Page::refund_lines(0))
                : [],
            // 1.3: the published contact channels (no phone number is published)
            'contact'      => [
                'email' => class_exists('\GPSC\Course_Page') ? \GPSC\Course_Page::contact_email() : (string) get_option('admin_email'),
                'url'   => $contact_page ? (string) get_permalink($contact_page) : home_url('/contact/'),
            ],
        ];
        set_transient($key, $data, 15 * MINUTE_IN_SECONDS);
        return gpsc_catalog_offered($data);
    }
}

if (!function_exists('gpsc_catalog_offered')) {
    /**
     * @internal gpsc_catalog(): no seminars (and 'seminars_offered' => false) while they are
     * hidden from the public. The cached catalog keeps them, so showing them again is instant.
     */
    function gpsc_catalog_offered(array $data) {
        if (!gpsc_seminars_offered()) {
            $data['seminars']         = [];
            $data['seminars_offered'] = false;
        }
        return $data;
    }
}
