<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Seminar Attendance Management
 *
 * Handles QR code scanning, session check-ins, makeup tracking,
 * and CE credits awarding for Monthly Seminars.
 */
class Seminar_Attendance {

    /**
     * Initialize
     */
    public static function init() {
        // AJAX handlers
        add_action('wp_ajax_gps_scan_seminar_qr', [__CLASS__, 'ajax_scan_qr']);
        add_action('wp_ajax_gps_manual_seminar_checkin', [__CLASS__, 'ajax_manual_checkin']);
        add_action('wp_ajax_gps_get_session_attendance', [__CLASS__, 'ajax_get_session_attendance']);
    }

    /**
     * Check in a participant via QR code scan
     *
     * @param string $qr_data JSON decoded QR data
     * @param int $session_id Session being checked into
     * @return array Result with success status and message
     */
    public static function check_in($qr_data, $session_id) {
        // Verify QR code
        if (!Seminar_Registrations::verify_qr_code($qr_data)) {
            return [
                'success' => false,
                'message' => __('Invalid QR code', 'gps-courses'),
            ];
        }

        return self::check_in_registration((int) $qr_data['registration_id'], (int) $session_id, 'qr');
    }

    /**
     * Manual check-in (admin only). Same rules and the same code path as a
     * QR scan; $is_makeup marks the session as the registration's makeup.
     */
    public static function manual_checkin($registration_id, $session_id, $is_makeup = false) {
        $result = self::check_in_registration((int) $registration_id, (int) $session_id, 'manual', (bool) $is_makeup);
        if ($result['success']) {
            // Response shape the manual check-in always had (+ the scan's data)
            $result['message'] = __('Manual check-in successful', 'gps-courses');
            $result['attendance_id'] = $result['data']['attendance_id'];
        }
        return $result;
    }

    /**
     * The one check-in path for seminar registrations (QR scan and manual):
     * checks, attendance row, counts, makeup and the 2 CE credits, all under
     * a MySQL named lock per registration + session so two scans at the same
     * moment cannot both insert (the duplicate check is repeated inside it).
     *
     * @param string $via 'qr' (counts toward qr_scan_count) or 'manual'
     */
    protected static function check_in_registration($registration_id, $session_id, $via, $force_makeup = false) {
        $lock = 'gps_sem_ci_' . (int) $registration_id; // per registration: makeup and session counts are per registration
        return Attendance::with_lock($lock, function () use ($registration_id, $session_id, $via, $force_makeup) {
            global $wpdb;

            $registration = Seminar_Registrations::get_registration($registration_id);

            if (!$registration) {
                return [
                    'success' => false,
                    'message' => __('Registration not found', 'gps-courses'),
                ];
            }

            // Already checked in to this session (first, so a repeat scan shows "Already checked in")
            $already_checked = self::get_attendance($registration_id, $session_id);
            if ($already_checked) {
                $user = get_userdata($registration->user_id);
                return [
                    'success' => false,
                    'message' => __('Already checked in to this session', 'gps-courses'),
                    'error' => 'duplicate',
                    'checked_in_at' => $already_checked->checked_in_at,
                    'attendee_name' => $user ? $user->display_name : '',
                ];
            }

            // Check registration status
            if ($registration->status !== 'active') {
                return [
                    'success' => false,
                    'message' => __('Registration is not active', 'gps-courses'),
                ];
            }

            // Check if already completed all sessions
            if ($registration->sessions_remaining <= 0) {
                return [
                    'success' => false,
                    'message' => __('All sessions completed', 'gps-courses'),
                ];
            }

            // Check QR scan count (max 10)
            if ('qr' === $via && $registration->qr_scan_count >= 10) {
                return [
                    'success' => false,
                    'message' => __('Maximum sessions (10) already attended', 'gps-courses'),
                ];
            }

            // Get session details
            $session = self::get_session($session_id);
            if (!$session) {
                return [
                    'success' => false,
                    'message' => __('Session not found', 'gps-courses'),
                ];
            }

            // Check if session belongs to the same seminar
            if ($session->seminar_id != $registration->seminar_id) {
                return [
                    'success' => false,
                    'message' => __('Session does not belong to your seminar', 'gps-courses'),
                ];
            }

            // Determine if this is a makeup session
            $is_makeup = $force_makeup || self::is_makeup_session($registration, $session);

            // If makeup, check if already used
            if ($is_makeup && $registration->makeup_used >= 1) {
                return [
                    'success' => false,
                    'message' => __('Makeup session already used this year', 'gps-courses'),
                ];
            }

            // Create attendance record
            $row = [
                'registration_id' => $registration_id,
                'session_id' => $session_id,
                'user_id' => $registration->user_id,
                'seminar_id' => $registration->seminar_id,
                'attended' => 1,
                'checked_in_at' => current_time('mysql'),
                'checked_in_by' => get_current_user_id(),
                'is_makeup' => $is_makeup ? 1 : 0,
                'credits_awarded' => 2,
            ];
            if ('manual' === $via) {
                $row['notes'] = 'Manual check-in';
            }
            $attendance_id = self::create_attendance($row);

            if (!$attendance_id) {
                return [
                    'success' => false,
                    'message' => __('Failed to create attendance record', 'gps-courses'),
                ];
            }

            // Listeners (GoHighLevel sync) must never break this
            try {
                do_action('gps_seminar_session_attended', (int) $attendance_id, (int) $registration_id, (int) $session_id, (int) $registration->user_id, (int) $registration->seminar_id);
            } catch (\Throwable $e) {
                error_log('GPS Courses: gps_seminar_session_attended listener failed for attendance ' . (int) $attendance_id . ': ' . $e->getMessage());
            }

            // Update registration counts
            Seminar_Registrations::update_session_counts($registration_id);

            // Increment QR scan count
            if ('qr' === $via) {
                $wpdb->update(
                    $wpdb->prefix . 'gps_seminar_registrations',
                    ['qr_scan_count' => $registration->qr_scan_count + 1],
                    ['id' => $registration_id],
                    ['%d'],
                    ['%d']
                );
            }

            // If makeup, mark as used
            if ($is_makeup) {
                Seminar_Registrations::use_makeup($registration_id);
            }

            // Award CE credits (2 per session)
            self::award_ce_credits($registration->user_id, $registration->seminar_id, $session_id, 2);

            // Get updated user info
            $user = get_userdata($registration->user_id);

            return [
                'success' => true,
                'message' => __('Check-in successful', 'gps-courses'),
                'data' => [
                    'attendance_id' => $attendance_id,
                    'user_name' => $user ? $user->display_name : 'Guest',
                    'sessions_completed' => $registration->sessions_completed + 1,
                    'sessions_remaining' => max(0, $registration->sessions_remaining - 1),
                    'credits_awarded' => 2,
                    'is_makeup' => $is_makeup,
                ],
            ];
        });
    }

    /**
     * Create attendance record
     */
    private static function create_attendance($data) {
        global $wpdb;

        $result = $wpdb->insert(
            $wpdb->prefix . 'gps_seminar_attendance',
            $data,
            ['%d', '%d', '%d', '%d', '%d', '%s', '%d', '%d', '%d', '%s']
        );

        return $result ? $wpdb->insert_id : false;
    }

    /**
     * Get attendance record
     */
    public static function get_attendance($registration_id, $session_id) {
        global $wpdb;

        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_seminar_attendance
             WHERE registration_id = %d AND session_id = %d",
            $registration_id,
            $session_id
        ));
    }

    /**
     * Get all attendance for a session
     */
    public static function get_session_attendance($session_id) {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare(
            "SELECT sa.*, sr.user_id, sr.qr_code, u.display_name
             FROM {$wpdb->prefix}gps_seminar_attendance sa
             INNER JOIN {$wpdb->prefix}gps_seminar_registrations sr ON sa.registration_id = sr.id
             LEFT JOIN {$wpdb->users} u ON u.ID = sa.user_id
             WHERE sa.session_id = %d
             ORDER BY sa.checked_in_at DESC",
            $session_id
        ));
    }

    /**
     * Get session details
     */
    private static function get_session($session_id) {
        global $wpdb;

        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_seminar_sessions WHERE id = %d",
            $session_id
        ));
    }

    /**
     * Check if this is a makeup session
     * (participant missed their regular session and attending another)
     */
    private static function is_makeup_session($registration, $session) {
        // For simplicity, we'll consider it a makeup if:
        // 1. Session date is after their start date
        // 2. They haven't attended 10 sessions yet
        // This is a simplified logic - you may want to add more sophisticated tracking

        return false; // Admin will manually mark makeup sessions
    }

    /**
     * Award CE credits
     */
    private static function award_ce_credits($user_id, $seminar_id, $session_id, $credits) {
        global $wpdb;

        // Get session info for notes
        $session = self::get_session($session_id);
        $notes = sprintf(
            'Seminar Session #%d - %s',
            $session->session_number ?? 0,
            $session->topic ?? 'Session'
        );

        // Insert into CE ledger
        $wpdb->insert(
            $wpdb->prefix . 'gps_ce_ledger',
            [
                'user_id' => $user_id,
                'event_id' => $seminar_id,
                'credits' => $credits,
                'source' => 'seminar',
                'transaction_type' => 'attendance',
                'notes' => $notes,
                'awarded_at' => current_time('mysql'),
            ],
            ['%d', '%d', '%d', '%s', '%s', '%s', '%s']
        );

        // Trigger action for notification
        do_action('gps_seminar_credits_awarded', $user_id, $seminar_id, $session_id, $credits);
    }

    /**
     * Get attendance statistics for a session
     */
    public static function get_session_stats($session_id) {
        global $wpdb;

        $session = self::get_session($session_id);
        if (!$session) {
            return null;
        }

        $total_registrants = Seminars::get_enrollment_count($session->seminar_id);
        $checked_in = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}gps_seminar_attendance WHERE session_id = %d",
            $session_id
        ));

        return [
            'session' => $session,
            'total_registrants' => $total_registrants,
            'checked_in' => $checked_in,
            'not_checked_in' => max(0, $total_registrants - $checked_in),
            'attendance_rate' => $total_registrants > 0 ? round(($checked_in / $total_registrants) * 100, 2) : 0,
        ];
    }

    /**
     * Get registrants not yet checked in for a session
     */
    public static function get_unchecked_registrants($session_id) {
        global $wpdb;

        $session = self::get_session($session_id);
        if (!$session) {
            return [];
        }

        return $wpdb->get_results($wpdb->prepare(
            "SELECT sr.*, u.display_name, u.user_email
             FROM {$wpdb->prefix}gps_seminar_registrations sr
             LEFT JOIN {$wpdb->prefix}users u ON sr.user_id = u.ID
             LEFT JOIN {$wpdb->prefix}gps_seminar_attendance sa
                ON sr.id = sa.registration_id AND sa.session_id = %d
             WHERE sr.seminar_id = %d
             AND sr.status = 'active'
             AND sa.id IS NULL
             ORDER BY u.display_name ASC",
            $session_id,
            $session->seminar_id
        ));
    }

    /**
     * What the scanner read -> the array check_in() / Session_Tickets expect.
     *
     * - JSON with registration_id + hash (seminar QR): as is.
     * - An individual session ticket (JSON type session_ticket, or a typed
     *   "ST-..." code): ['type' => 'session_ticket', 'ticket_code' => ...].
     * - A seminar registration code ("GPSS-...", typed or inside the QR
     *   image JSON as ticket_code / ticket_id): the registration with that
     *   qr_code, with the verification hash check_in() checks.
     *
     * @param array|string $scan
     * @return array
     */
    public static function normalize_scan($scan) {
        if (is_array($scan)) {
            if (isset($scan['registration_id'], $scan['hash'])) {
                return $scan;
            }
            if (isset($scan['type']) && 'session_ticket' === $scan['type']) {
                return $scan;
            }
            $code = isset($scan['ticket_code']) ? (string) $scan['ticket_code'] : '';
            $id   = isset($scan['ticket_id']) ? (int) $scan['ticket_id'] : 0;
        } else {
            $code = sanitize_text_field((string) $scan);
            $id   = 0;
        }
        if ('' === $code) {
            return is_array($scan) ? $scan : [];
        }
        if (0 === stripos($code, 'ST-')) {
            return ['type' => 'session_ticket', 'ticket_code' => $code];
        }

        global $wpdb;
        $registration = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_seminar_registrations WHERE qr_code = %s",
            $code
        ));
        if (!$registration || ($id && (int) $registration->id !== $id)) {
            return is_array($scan) ? $scan : ['ticket_code' => $code];
        }
        // Same hash as Seminar_Registrations::generate_verification_hash()
        return [
            'registration_id' => (int) $registration->id,
            'hash' => hash_hmac('sha256', $registration->id . $registration->user_id . $registration->seminar_id, wp_salt('auth')),
        ];
    }

    /**
     * Everything the session check-in screen shows: the same data the
     * gps_get_session_attendance action returns.
     */
    public static function session_attendance_data($session_id) {
        $stats = self::get_session_stats($session_id);
        $attendance = self::get_session_attendance($session_id);
        $unchecked = self::get_unchecked_registrants($session_id);

        // Include individual session ticket holders
        $individual_tickets = Session_Tickets::get_session_tickets($session_id);

        // Merge individual ticket stats
        $individual_checked_in = 0;
        $individual_total = count($individual_tickets);
        foreach ($individual_tickets as $t) {
            if ($t->checked_in_at) $individual_checked_in++;
        }

        if ($stats) {
            $stats['individual_total'] = $individual_total;
            $stats['individual_checked_in'] = $individual_checked_in;
        }

        return [
            'stats' => $stats,
            'attendance' => $attendance,
            'unchecked' => $unchecked,
            'individual_tickets' => $individual_tickets,
        ];
    }

    /**
     * AJAX: Scan QR code
     */
    public static function ajax_scan_qr() {
        check_ajax_referer('gps_seminars_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        // The check-in screen posts the scanned / typed text as qr_code; qr_data is the older name
        $raw = isset($_POST['qr_data']) ? $_POST['qr_data'] : (isset($_POST['qr_code']) ? $_POST['qr_code'] : '');
        $raw = trim(stripslashes((string) $raw));
        $qr_data = json_decode($raw, true);
        $qr_data = self::normalize_scan(is_array($qr_data) ? $qr_data : $raw);
        $session_id = isset($_POST['session_id']) ? (int) $_POST['session_id'] : 0;

        // Handle individual session ticket QR codes
        $is_session_ticket = (isset($qr_data['type']) && $qr_data['type'] === 'session_ticket')
            || (isset($qr_data['ticket_code']) && 0 === strpos((string) $qr_data['ticket_code'], 'ST-'));
        if ($is_session_ticket) {
            $result = Session_Tickets::check_in_by_code(
                $qr_data['ticket_code'],
                $session_id
            );
            if ($result['success']) {
                $result['ticket_type'] = 'individual';
                wp_send_json_success($result);
            } else {
                wp_send_json_error($result);
            }
            return;
        }

        // Standard monthly seminar QR code
        $result = self::check_in($qr_data, $session_id);

        if ($result['success']) {
            $result['ticket_type'] = 'package';
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }

    /**
     * AJAX: Manual check-in
     */
    public static function ajax_manual_checkin() {
        check_ajax_referer('gps_seminars_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $registration_id = (int) $_POST['registration_id'];
        $session_id = (int) $_POST['session_id'];
        $is_makeup = isset($_POST['is_makeup']) && $_POST['is_makeup'] === 'true';

        $result = self::manual_checkin($registration_id, $session_id, $is_makeup);

        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }

    /**
     * AJAX: Get session attendance
     */
    public static function ajax_get_session_attendance() {
        check_ajax_referer('gps_seminars_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'gps-courses')]);
        }

        $session_id = (int) $_POST['session_id'];

        wp_send_json_success(self::session_attendance_data($session_id));
    }
}
