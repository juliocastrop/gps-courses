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
        return '1.3';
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
            return $data;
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
        return $data;
    }
}
