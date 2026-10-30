<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

class Activator {
    public static function activate() {
        global $wpdb;

        // 🔹 Asegurarse de que las clases necesarias estén disponibles durante la activación
        require_once GPSC_PATH . 'includes/class-posttypes.php';
        require_once GPSC_PATH . 'includes/class-certificate-validation.php';

        $charset = $wpdb->get_charset_collate();

        $enroll = "CREATE TABLE {$wpdb->prefix}gps_enrollments (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            session_id BIGINT(20) UNSIGNED NOT NULL,
            order_id BIGINT(20) UNSIGNED DEFAULT NULL,
            status VARCHAR(20) DEFAULT 'completed',
            attended TINYINT(1) DEFAULT 0,
            checked_in_at DATETIME DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY session_id (session_id)
        ) $charset;";

        $ledger = "CREATE TABLE {$wpdb->prefix}gps_ce_ledger (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            event_id BIGINT(20) UNSIGNED NOT NULL,
            credits DECIMAL(6,2) NOT NULL DEFAULT 0,
            source VARCHAR(20) DEFAULT 'auto',
            transaction_type VARCHAR(20) DEFAULT 'attendance',
            notes VARCHAR(255) DEFAULT NULL,
            awarded_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY event_id (event_id)
        ) $charset;";

        $tickets = "CREATE TABLE {$wpdb->prefix}gps_tickets (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_code VARCHAR(50) NOT NULL,
            ticket_type_id BIGINT(20) UNSIGNED NOT NULL,
            event_id BIGINT(20) UNSIGNED NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            order_id BIGINT(20) UNSIGNED DEFAULT NULL,
            order_item_id BIGINT(20) UNSIGNED DEFAULT NULL,
            attendee_name VARCHAR(255) DEFAULT NULL,
            attendee_email VARCHAR(255) DEFAULT NULL,
            designated_attendee_name VARCHAR(255) DEFAULT NULL,
            designated_attendee_email VARCHAR(255) DEFAULT NULL,
            designated_attendee_id BIGINT(20) UNSIGNED DEFAULT NULL,
            qr_code_path VARCHAR(255) DEFAULT NULL,
            status VARCHAR(20) DEFAULT 'valid',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY ticket_code (ticket_code),
            KEY event_id (event_id),
            KEY user_id (user_id),
            KEY order_id (order_id)
        ) $charset;";

        $attendance = "CREATE TABLE {$wpdb->prefix}gps_attendance (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id BIGINT(20) UNSIGNED NOT NULL,
            event_id BIGINT(20) UNSIGNED NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            checked_in_at DATETIME NOT NULL,
            checked_in_by BIGINT(20) UNSIGNED DEFAULT NULL,
            check_in_method VARCHAR(20) DEFAULT 'qr_code',
            notes TEXT DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY ticket_id (ticket_id),
            KEY event_id (event_id),
            KEY user_id (user_id)
        ) $charset;";

        $waitlist = "CREATE TABLE {$wpdb->prefix}gps_waitlist (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT(20) UNSIGNED DEFAULT NULL,
            email VARCHAR(255) NOT NULL,
            first_name VARCHAR(100) DEFAULT NULL,
            last_name VARCHAR(100) DEFAULT NULL,
            phone VARCHAR(50) DEFAULT NULL,
            ticket_type_id BIGINT(20) UNSIGNED NOT NULL,
            event_id BIGINT(20) UNSIGNED NOT NULL,
            position INT(11) DEFAULT 1,
            status VARCHAR(20) NOT NULL DEFAULT 'waiting',
            created_at DATETIME NOT NULL,
            notified_at DATETIME DEFAULT NULL,
            expires_at DATETIME DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY email (email),
            KEY ticket_type_id (ticket_type_id),
            KEY event_id (event_id),
            KEY status (status),
            KEY position (position)
        ) $charset;";

        $certificates = "CREATE TABLE {$wpdb->prefix}gps_certificates (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id BIGINT(20) UNSIGNED DEFAULT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            event_id BIGINT(20) UNSIGNED NOT NULL,
            certificate_path VARCHAR(255) DEFAULT NULL,
            certificate_url VARCHAR(255) DEFAULT NULL,
            generated_at DATETIME DEFAULT NULL,
            certificate_sent_at DATETIME DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY ticket_id (ticket_id),
            KEY user_id (user_id),
            KEY event_id (event_id)
        ) $charset;";

        // Monthly Seminars Tables
        $seminar_registrations = "CREATE TABLE {$wpdb->prefix}gps_seminar_registrations (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            seminar_id BIGINT(20) UNSIGNED NOT NULL,
            order_id BIGINT(20) UNSIGNED DEFAULT NULL,
            registration_date DATETIME DEFAULT CURRENT_TIMESTAMP,
            start_session_date DATETIME DEFAULT NULL,
            sessions_completed INT(11) DEFAULT 0,
            sessions_remaining INT(11) DEFAULT 10,
            makeup_used TINYINT(1) DEFAULT 0,
            status VARCHAR(20) DEFAULT 'active',
            qr_code VARCHAR(255) DEFAULT NULL,
            qr_code_path VARCHAR(255) DEFAULT NULL,
            qr_scan_count INT(11) DEFAULT 0,
            notes TEXT DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY seminar_id (seminar_id),
            KEY order_id (order_id),
            KEY status (status)
        ) $charset;";

        $seminar_sessions = "CREATE TABLE {$wpdb->prefix}gps_seminar_sessions (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            seminar_id BIGINT(20) UNSIGNED NOT NULL,
            session_number INT(11) NOT NULL,
            session_date DATE NOT NULL,
            session_time_start TIME DEFAULT NULL,
            session_time_end TIME DEFAULT NULL,
            topic VARCHAR(255) DEFAULT NULL,
            description TEXT DEFAULT NULL,
            capacity INT(11) DEFAULT 50,
            registered_count INT(11) DEFAULT 0,
            PRIMARY KEY  (id),
            KEY seminar_id (seminar_id),
            KEY session_date (session_date),
            KEY session_number (session_number)
        ) $charset;";

        $seminar_attendance = "CREATE TABLE {$wpdb->prefix}gps_seminar_attendance (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            registration_id BIGINT(20) UNSIGNED NOT NULL,
            session_id BIGINT(20) UNSIGNED NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            seminar_id BIGINT(20) UNSIGNED NOT NULL,
            attended TINYINT(1) DEFAULT 1,
            checked_in_at DATETIME NOT NULL,
            checked_in_by BIGINT(20) UNSIGNED DEFAULT NULL,
            is_makeup TINYINT(1) DEFAULT 0,
            credits_awarded INT(11) DEFAULT 2,
            notes TEXT DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY registration_id (registration_id),
            KEY session_id (session_id),
            KEY user_id (user_id),
            KEY seminar_id (seminar_id)
        ) $charset;";

        $seminar_waitlist = "CREATE TABLE {$wpdb->prefix}gps_seminar_waitlist (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            seminar_id BIGINT(20) UNSIGNED NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            email VARCHAR(255) NOT NULL,
            first_name VARCHAR(100) DEFAULT NULL,
            last_name VARCHAR(100) DEFAULT NULL,
            phone VARCHAR(20) DEFAULT NULL,
            position INT(11) DEFAULT 1,
            status VARCHAR(20) NOT NULL DEFAULT 'waiting',
            created_at DATETIME NOT NULL,
            notified_at DATETIME DEFAULT NULL,
            expires_at DATETIME DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY seminar_id (seminar_id),
            KEY user_id (user_id),
            KEY email (email),
            KEY status (status),
            KEY position (position)
        ) $charset;";

        // Individual Session Tickets Table
        $session_tickets = "CREATE TABLE {$wpdb->prefix}gps_session_tickets (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            session_id BIGINT(20) UNSIGNED NOT NULL,
            seminar_id BIGINT(20) UNSIGNED NOT NULL,
            user_id BIGINT(20) UNSIGNED DEFAULT 0,
            order_id BIGINT(20) UNSIGNED DEFAULT NULL,
            ticket_code VARCHAR(50) NOT NULL,
            attendee_name VARCHAR(255) DEFAULT NULL,
            attendee_email VARCHAR(255) DEFAULT NULL,
            qr_code_path VARCHAR(255) DEFAULT NULL,
            ce_credits DECIMAL(5,2) DEFAULT 2.00,
            status VARCHAR(20) DEFAULT 'valid',
            checked_in_at DATETIME DEFAULT NULL,
            checked_in_by BIGINT(20) UNSIGNED DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY ticket_code (ticket_code),
            KEY session_id (session_id),
            KEY seminar_id (seminar_id),
            KEY user_id (user_id),
            KEY order_id (order_id),
            KEY status (status)
        ) $charset;";

        // Promotional QR Codes (per event/seminar)
        $qr_codes = "CREATE TABLE {$wpdb->prefix}gps_qr_codes (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT(20) UNSIGNED NOT NULL,
            post_type VARCHAR(20) NOT NULL,
            short_code VARCHAR(16) NOT NULL,
            target_url VARCHAR(500) DEFAULT NULL,
            utm_source VARCHAR(100) DEFAULT 'qr',
            utm_medium VARCHAR(100) DEFAULT 'print',
            utm_campaign VARCHAR(200) DEFAULT NULL,
            utm_content VARCHAR(200) DEFAULT NULL,
            utm_term VARCHAR(200) DEFAULT NULL,
            custom_target_url VARCHAR(500) DEFAULT NULL,
            has_logo TINYINT(1) DEFAULT 0,
            scan_count INT(11) UNSIGNED DEFAULT 0,
            last_scanned_at DATETIME DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            deleted_at DATETIME DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY short_code (short_code),
            KEY post_id (post_id),
            KEY post_type (post_type),
            KEY deleted_at (deleted_at)
        ) $charset;";

        // Promotional QR scan log
        $qr_scans = "CREATE TABLE {$wpdb->prefix}gps_qr_scans (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            qr_id BIGINT(20) UNSIGNED NOT NULL,
            post_id BIGINT(20) UNSIGNED NOT NULL,
            scanned_at DATETIME NOT NULL,
            ip_hash VARCHAR(64) DEFAULT NULL,
            user_agent VARCHAR(500) DEFAULT NULL,
            device_type VARCHAR(20) DEFAULT NULL,
            is_bot TINYINT(1) DEFAULT 0,
            country VARCHAR(100) DEFAULT NULL,
            country_code VARCHAR(8) DEFAULT NULL,
            region VARCHAR(100) DEFAULT NULL,
            city VARCHAR(100) DEFAULT NULL,
            referrer VARCHAR(500) DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY qr_id (qr_id),
            KEY post_id (post_id),
            KEY scanned_at (scanned_at),
            KEY ip_hash (ip_hash),
            KEY device_type (device_type),
            KEY country_code (country_code),
            KEY is_bot (is_bot)
        ) $charset;";

        // Audience: topic sign-ups (status pending | active | unsubscribed; '*' + unsubscribed = no more
        // announcements; pending = guest waiting for the confirmation link), announcements and their recipients
        $topic_signups = "CREATE TABLE {$wpdb->prefix}gps_topic_signups (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            topic_id VARCHAR(64) NOT NULL,
            email VARCHAR(191) NOT NULL,
            user_id BIGINT(20) UNSIGNED DEFAULT 0,
            first_name VARCHAR(100) DEFAULT '',
            role_id VARCHAR(64) DEFAULT '',
            marketing TINYINT(1) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            token VARCHAR(64) DEFAULT '',
            pending_marketing TINYINT(1) NOT NULL DEFAULT 0,
            requested_at DATETIME DEFAULT NULL,
            created_at DATETIME DEFAULT NULL,
            unsubscribed_at DATETIME DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY topic_email (topic_id, email),
            KEY email (email),
            KEY status (status)
        ) $charset;";

        $announcements = "CREATE TABLE {$wpdb->prefix}gps_announcements (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            event_id BIGINT(20) UNSIGNED NOT NULL,
            subject VARCHAR(255) DEFAULT '',
            created_by BIGINT(20) UNSIGNED DEFAULT 0,
            created_at DATETIME DEFAULT NULL,
            recipients INT(11) UNSIGNED DEFAULT 0,
            sent INT(11) UNSIGNED DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'queued',
            PRIMARY KEY  (id),
            KEY event_id (event_id),
            KEY status (status)
        ) $charset;";

        $announcement_recipients = "CREATE TABLE {$wpdb->prefix}gps_announcement_recipients (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            announcement_id BIGINT(20) UNSIGNED NOT NULL,
            email VARCHAR(191) NOT NULL,
            name VARCHAR(191) DEFAULT '',
            user_id BIGINT(20) UNSIGNED DEFAULT 0,
            topic_id VARCHAR(64) DEFAULT '',
            reason VARCHAR(20) DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'queued',
            sent_at DATETIME DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY announcement_status (announcement_id, status),
            KEY email (email),
            KEY topic_id (topic_id)
        ) $charset;";

        // Course reviews: one review per ticket (moderated: pending | published | hidden),
        // and the review requests (recorded when the certificate is sent)
        $reviews = "CREATE TABLE {$wpdb->prefix}gps_reviews (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id BIGINT(20) UNSIGNED NOT NULL,
            user_id BIGINT(20) UNSIGNED DEFAULT 0,
            event_id BIGINT(20) UNSIGNED NOT NULL,
            course_id BIGINT(20) UNSIGNED NOT NULL,
            order_id BIGINT(20) UNSIGNED DEFAULT 0,
            overall TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
            aspects LONGTEXT NULL,
            title VARCHAR(200) DEFAULT '',
            body TEXT NULL,
            recommend TINYINT(1) DEFAULT NULL,
            display_mode VARCHAR(20) DEFAULT 'full',
            display_name VARCHAR(191) DEFAULT '',
            display_meta VARCHAR(255) DEFAULT '',
            attended_at DATE DEFAULT NULL,
            consent TINYINT(1) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            featured TINYINT(1) NOT NULL DEFAULT 0,
            reply TEXT NULL,
            reply_at DATETIME DEFAULT NULL,
            submitted_at DATETIME DEFAULT NULL,
            updated_at DATETIME DEFAULT NULL,
            published_at DATETIME DEFAULT NULL,
            notified_at DATETIME DEFAULT NULL,
            ip_hash VARCHAR(64) DEFAULT '',
            PRIMARY KEY  (id),
            UNIQUE KEY ticket_id (ticket_id),
            KEY course_status (course_id, status),
            KEY event_id (event_id),
            KEY status (status),
            KEY featured (featured)
        ) $charset;";

        $review_requests = "CREATE TABLE {$wpdb->prefix}gps_review_requests (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id BIGINT(20) UNSIGNED NOT NULL,
            user_id BIGINT(20) UNSIGNED DEFAULT 0,
            event_id BIGINT(20) UNSIGNED NOT NULL,
            course_id BIGINT(20) UNSIGNED NOT NULL,
            requested_at DATETIME DEFAULT NULL,
            expires_at DATETIME DEFAULT NULL,
            reminded_at DATETIME DEFAULT NULL,
            reviewed_at DATETIME DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY ticket_id (ticket_id),
            KEY course_id (course_id),
            KEY requested_at (requested_at)
        ) $charset;";

        // GoHighLevel direct sync: the job queue / activity log (one row per update sent
        // or waiting), and the opportunity kept per contact and course edition (scope 0:
        // the contact's general website opportunity) so the pipeline only moves forward
        $ghl_log = "CREATE TABLE {$wpdb->prefix}gps_ghl_log (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME DEFAULT NULL,
            updated_at DATETIME DEFAULT NULL,
            email VARCHAR(191) NOT NULL DEFAULT '',
            contact_id VARCHAR(64) DEFAULT '',
            event VARCHAR(40) NOT NULL DEFAULT '',
            subject VARCHAR(191) DEFAULT '',
            args TEXT NULL,
            dedupe CHAR(32) DEFAULT '',
            summary VARCHAR(500) DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'queued',
            attempts TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
            http_code SMALLINT(5) UNSIGNED DEFAULT 0,
            error VARCHAR(255) DEFAULT '',
            next_at DATETIME DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY status_next (status, next_at),
            KEY dedupe (dedupe),
            KEY email (email),
            KEY created_at (created_at)
        ) $charset;";

        $ghl_opportunities = "CREATE TABLE {$wpdb->prefix}gps_ghl_opportunities (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            email VARCHAR(191) NOT NULL DEFAULT '',
            contact_id VARCHAR(64) DEFAULT '',
            scope BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            opportunity_id VARCHAR(64) NOT NULL DEFAULT '',
            stage VARCHAR(20) DEFAULT '',
            stage_rank TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(12) NOT NULL DEFAULT 'open',
            updated_at DATETIME DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY email_scope (email, scope),
            KEY opportunity_id (opportunity_id)
        ) $charset;";

        // Tools › Not found (404): one row per address + referrer + visitor class (1.0.20)
        $not_found_log = "CREATE TABLE {$wpdb->prefix}gps_404_log (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            hash CHAR(32) NOT NULL DEFAULT '',
            path VARCHAR(300) NOT NULL DEFAULT '',
            referrer VARCHAR(300) NOT NULL DEFAULT '',
            is_bot TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            hits INT(10) UNSIGNED NOT NULL DEFAULT 1,
            first_seen DATETIME DEFAULT NULL,
            last_seen DATETIME DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY hash (hash),
            KEY path (path(191)),
            KEY last_seen (last_seen)
        ) $charset;";

        require_once ABSPATH.'wp-admin/includes/upgrade.php';

        // Create all tables silently
        dbDelta($enroll);
        dbDelta($ledger);
        dbDelta($tickets);
        dbDelta($attendance);
        dbDelta($waitlist);
        dbDelta($certificates);
        dbDelta($seminar_registrations);
        dbDelta($seminar_sessions);
        dbDelta($seminar_attendance);
        dbDelta($seminar_waitlist);
        dbDelta($session_tickets);
        dbDelta($qr_codes);
        dbDelta($qr_scans);
        dbDelta($topic_signups);
        dbDelta($announcements);
        dbDelta($announcement_recipients);
        dbDelta($reviews);
        dbDelta($review_requests);
        dbDelta($ghl_log);
        dbDelta($ghl_opportunities);
        dbDelta($not_found_log);

        // Permalinks: only when WordPress has its rewrite object. A table repair can
        // run at plugins_loaded (version check), before $wp_rewrite exists: registering
        // post types or rewrite rules there is a fatal error. Rules don't change then.
        if (isset($GLOBALS['wp_rewrite']) && $GLOBALS['wp_rewrite'] instanceof \WP_Rewrite) {
            Posttypes::register();
            Certificate_Validation::add_rewrite_rules();
            if (class_exists(__NAMESPACE__ . '\\Review_Page')) {
                Review_Page::add_rewrite_rules(); // /review/<token>/
            }
            flush_rewrite_rules();
        }

        // Changes dbDelta does not apply on existing tables
        self::migrate_ledger_decimal_credits();
        self::migrate_certificates_nullable_ticket();

        update_option('gps_courses_db_version', GPSC_VERSION);
    }

    /**
     * Check if tables exist and create them if missing
     */
    public static function maybe_create_tables() {
        global $wpdb;

        // Check if tickets table exists
        $table_name = $wpdb->prefix . 'gps_tickets';
        $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name;

        // Missing table: create what is missing. Never drop anything here: this runs on
        // a plugin update during any request, and a failed check must not wipe the data.
        if (!$table_exists) {
            error_log('GPS Courses: Database tables missing, creating the missing ones...');
            self::repair_tables();
        } else {
            // Check if transaction_type column exists in ce_ledger
            $column_exists = $wpdb->get_results(
                "SHOW COLUMNS FROM {$wpdb->prefix}gps_ce_ledger LIKE 'transaction_type'"
            );

            if (empty($column_exists)) {
                error_log('GPS Courses: Adding missing transaction_type column...');
                $wpdb->query(
                    "ALTER TABLE {$wpdb->prefix}gps_ce_ledger
                     ADD COLUMN transaction_type VARCHAR(20) DEFAULT 'attendance' AFTER source"
                );
            }

            // Migrate waitlist table if needed
            self::migrate_waitlist_table();

            // Add designated attendee columns if needed
            self::migrate_tickets_designated_attendee();

            // Add individual session sales columns if needed
            self::migrate_session_individual_sales();

            // Ensure promotional QR tables exist
            self::migrate_qr_tables();

            // Audience: topic sign-ups and announcements (1.0.15)
            self::migrate_audience_tables();

            // Course reviews and review requests (1.0.16)
            self::migrate_review_tables();

            // GoHighLevel direct sync: activity log and opportunities (1.0.18)
            self::migrate_ghl_tables();

            // Not found (404) log (1.0.20)
            self::migrate_404_table();

            // CE credits with decimals; several seminar/session certificates per user
            self::migrate_ledger_decimal_credits();
            self::migrate_certificates_nullable_ticket();
        }

        // LeadConnector keep-alive removed (1.0.22)
        self::migrate_drop_lc_keepalive();
    }

    /**
     * The LeadConnector plugin is no longer used (1.0.22): unschedule the
     * keep-alive events and delete its options.
     */
    public static function migrate_drop_lc_keepalive() {
        wp_clear_scheduled_hook('gpsc_lc_keepalive');
        wp_clear_scheduled_hook('gpsc_lc_keepalive_retry');
        delete_option('gps_lc_keepalive');
        delete_option('gps_lc_keepalive_settings');
        delete_transient('gpsc_ih_admin_id');
    }

    /**
     * gps_ce_ledger.credits was INT, so 1.5 credits were stored as 1.
     */
    public static function migrate_ledger_decimal_credits() {
        global $wpdb;
        $table  = $wpdb->prefix . 'gps_ce_ledger';
        $column = $wpdb->get_row("SHOW COLUMNS FROM $table LIKE 'credits'");
        if ($column && false === stripos((string) $column->Type, 'decimal')) {
            if (false === $wpdb->query("ALTER TABLE $table MODIFY credits DECIMAL(6,2) NOT NULL DEFAULT 0")) {
                error_log('GPS Courses: could not change gps_ce_ledger.credits to DECIMAL: ' . $wpdb->last_error);
            } else {
                error_log('GPS Courses: gps_ce_ledger.credits changed to DECIMAL(6,2)');
            }
        }
    }

    /**
     * gps_certificates.ticket_id is UNIQUE and seminar/session certificates
     * were saved with ticket_id = 0, so only the first one could be stored.
     * NULL is allowed many times under a UNIQUE key.
     */
    public static function migrate_certificates_nullable_ticket() {
        global $wpdb;
        $table  = $wpdb->prefix . 'gps_certificates';
        $column = $wpdb->get_row("SHOW COLUMNS FROM $table LIKE 'ticket_id'");
        if ($column && 'NO' === strtoupper((string) $column->Null)) {
            if (false === $wpdb->query("ALTER TABLE $table MODIFY ticket_id BIGINT(20) UNSIGNED NULL DEFAULT NULL")) {
                error_log('GPS Courses: could not make gps_certificates.ticket_id nullable: ' . $wpdb->last_error);
                return;
            }
            $wpdb->query("UPDATE $table SET ticket_id = NULL WHERE ticket_id = 0");
            error_log('GPS Courses: gps_certificates.ticket_id is now nullable');
        }
    }

    /**
     * Ensure the audience tables (topic sign-ups, announcements, recipients)
     * exist on existing installs. activate() runs dbDelta for every table,
     * which only adds what is missing.
     */
    public static function migrate_audience_tables() {
        global $wpdb;
        foreach (['gps_topic_signups', 'gps_announcements', 'gps_announcement_recipients'] as $name) {
            $table = $wpdb->prefix . $name;
            if ($wpdb->get_var("SHOW TABLES LIKE '$table'") !== $table) {
                error_log('GPS Courses: Creating audience tables...');
                self::activate();
                return;
            }
        }
        // Required columns (tables created by an early build of 1.0.15): dbDelta adds what is missing
        $required = [
            'gps_topic_signups'           => ['pending_marketing', 'requested_at', 'token'],
            'gps_announcement_recipients' => ['name', 'reason', 'sent_at'],
        ];
        foreach ($required as $name => $columns) {
            $table = $wpdb->prefix . $name;
            $have  = array_map('strtolower', (array) $wpdb->get_col("SHOW COLUMNS FROM $table"));
            if (array_diff($columns, $have)) {
                error_log('GPS Courses: Adding missing audience columns...');
                self::activate();
                return;
            }
        }
    }

    /**
     * Ensure the course review tables (reviews, review requests) exist on
     * existing installs (1.0.16). activate() runs dbDelta for every table,
     * which only adds what is missing.
     */
    public static function migrate_review_tables() {
        global $wpdb;
        foreach (['gps_reviews', 'gps_review_requests'] as $name) {
            $table = $wpdb->prefix . $name;
            if ($wpdb->get_var("SHOW TABLES LIKE '$table'") !== $table) {
                error_log('GPS Courses: Creating course review tables...');
                self::activate();
                return;
            }
        }
    }

    /**
     * Ensure the GoHighLevel sync tables (activity log, opportunities) exist on
     * existing installs (1.0.18). activate() runs dbDelta for every table,
     * which only adds what is missing.
     */
    public static function migrate_ghl_tables() {
        global $wpdb;
        foreach (['gps_ghl_log', 'gps_ghl_opportunities'] as $name) {
            $table = $wpdb->prefix . $name;
            if ($wpdb->get_var("SHOW TABLES LIKE '$table'") !== $table) {
                error_log('GPS Courses: Creating GoHighLevel sync tables...');
                self::activate();
                return;
            }
        }
    }

    /**
     * Ensure the 404 log table exists on existing installs (1.0.20).
     * activate() runs dbDelta for every table, which only adds what is missing.
     */
    public static function migrate_404_table() {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_404_log';
        if ($wpdb->get_var("SHOW TABLES LIKE '$table'") !== $table) {
            error_log('GPS Courses: Creating the 404 log table...');
            self::activate();
        }
    }

    /**
     * Ensure the promotional QR tables exist on existing installs.
     */
    public static function migrate_qr_tables() {
        global $wpdb;

        $codes = $wpdb->prefix . 'gps_qr_codes';
        $scans = $wpdb->prefix . 'gps_qr_scans';

        $codes_exists = $wpdb->get_var("SHOW TABLES LIKE '$codes'") === $codes;
        $scans_exists = $wpdb->get_var("SHOW TABLES LIKE '$scans'") === $scans;

        if (!$codes_exists || !$scans_exists) {
            error_log('GPS Courses: Creating promotional QR tables...');
            // Reuse activate() — dbDelta is idempotent for existing tables.
            self::activate();
            return;
        }

        // Add custom_target_url column for installs already at v1.0.5
        $col = $wpdb->get_results("SHOW COLUMNS FROM $codes LIKE 'custom_target_url'");
        if (empty($col)) {
            error_log('GPS Courses: Adding custom_target_url column to gps_qr_codes...');
            $wpdb->query("ALTER TABLE $codes ADD COLUMN custom_target_url VARCHAR(500) DEFAULT NULL AFTER utm_term");
        }
    }

    /**
     * Migrate waitlist table to new schema with additional fields
     */
    public static function migrate_waitlist_table() {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_waitlist';

        // Check if migration is needed (check for position column)
        $columns = $wpdb->get_results("SHOW COLUMNS FROM $table LIKE 'position'");

        if (empty($columns)) {
            error_log('GPS Courses: Migrating waitlist table to new schema...');

            // Add new columns
            $wpdb->query("ALTER TABLE $table
                ADD COLUMN user_id BIGINT(20) UNSIGNED DEFAULT NULL AFTER id,
                ADD COLUMN first_name VARCHAR(100) DEFAULT NULL AFTER email,
                ADD COLUMN last_name VARCHAR(100) DEFAULT NULL AFTER first_name,
                ADD COLUMN phone VARCHAR(50) DEFAULT NULL AFTER last_name,
                ADD COLUMN position INT(11) DEFAULT 1 AFTER event_id,
                ADD COLUMN expires_at DATETIME DEFAULT NULL AFTER notified_at,
                ADD COLUMN notes TEXT DEFAULT NULL AFTER expires_at
            ");

            // Add indexes
            $wpdb->query("ALTER TABLE $table ADD KEY user_id (user_id)");
            $wpdb->query("ALTER TABLE $table ADD KEY position (position)");

            // Update existing 'pending' status to 'waiting'
            $wpdb->query("UPDATE $table SET status = 'waiting' WHERE status = 'pending'");

            // Assign positions to existing entries (grouped by ticket_type_id and event_id)
            self::reorder_all_waitlists();

            error_log('GPS Courses: Waitlist table migration completed');
        }
    }

    /**
     * Add designated attendee columns to tickets table
     */
    public static function migrate_tickets_designated_attendee() {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_tickets';

        $columns = $wpdb->get_results("SHOW COLUMNS FROM $table LIKE 'designated_attendee_name'");

        if (empty($columns)) {
            error_log('GPS Courses: Adding designated attendee columns to tickets table...');

            $wpdb->query("ALTER TABLE $table
                ADD COLUMN designated_attendee_name VARCHAR(255) DEFAULT NULL AFTER attendee_email,
                ADD COLUMN designated_attendee_email VARCHAR(255) DEFAULT NULL AFTER designated_attendee_name,
                ADD COLUMN designated_attendee_id BIGINT(20) UNSIGNED DEFAULT NULL AFTER designated_attendee_email
            ");

            error_log('GPS Courses: Designated attendee columns added successfully');
        }
    }

    /**
     * Add individual sales columns to seminar sessions table
     */
    public static function migrate_session_individual_sales() {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_seminar_sessions';

        // Check if migration is needed
        $columns = $wpdb->get_results("SHOW COLUMNS FROM $table LIKE 'individual_price'");

        if (empty($columns)) {
            error_log('GPS Courses: Adding individual session sales columns...');

            $wpdb->query("ALTER TABLE $table
                ADD COLUMN individual_price DECIMAL(10,2) DEFAULT NULL AFTER topic,
                ADD COLUMN individual_ce_credits DECIMAL(5,2) DEFAULT 2.00 AFTER individual_price,
                ADD COLUMN individual_product_id BIGINT(20) UNSIGNED DEFAULT NULL AFTER individual_ce_credits,
                ADD COLUMN individual_sales_enabled TINYINT(1) DEFAULT 0 AFTER individual_product_id,
                ADD COLUMN individual_capacity INT(11) DEFAULT 0 AFTER individual_sales_enabled,
                ADD COLUMN individual_sold_count INT(11) DEFAULT 0 AFTER individual_capacity
            ");

            // Add index for product lookup
            $wpdb->query("ALTER TABLE $table ADD KEY individual_product_id (individual_product_id)");

            error_log('GPS Courses: Individual session sales columns added successfully');
        }

        // Also ensure the session_tickets table exists
        $tickets_table = $wpdb->prefix . 'gps_session_tickets';
        $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$tickets_table'") === $tickets_table;

        if (!$table_exists) {
            error_log('GPS Courses: Creating session_tickets table...');
            self::activate();
        }
    }

    /**
     * Reorder all waitlist positions after migration
     */
    public static function reorder_all_waitlists() {
        global $wpdb;
        $table = $wpdb->prefix . 'gps_waitlist';

        // Get all unique ticket_type_id + event_id combinations
        $combinations = $wpdb->get_results(
            "SELECT DISTINCT ticket_type_id, event_id FROM $table WHERE status = 'waiting'"
        );

        foreach ($combinations as $combo) {
            // Get entries for this combination ordered by created_at
            $entries = $wpdb->get_results($wpdb->prepare(
                "SELECT id FROM $table
                 WHERE ticket_type_id = %d AND event_id = %d AND status = 'waiting'
                 ORDER BY created_at ASC",
                $combo->ticket_type_id,
                $combo->event_id
            ));

            // Assign sequential positions
            $position = 1;
            foreach ($entries as $entry) {
                $wpdb->update(
                    $table,
                    ['position' => $position],
                    ['id' => $entry->id]
                );
                $position++;
            }
        }
    }

    /**
     * Create any missing plugin table and add missing columns (dbDelta through
     * activate()). Non-destructive: existing tables and their data are kept.
     */
    public static function repair_tables() {
        error_log('GPS Courses: Repairing tables (create missing, keep data)...');
        self::activate();
        // Columns the CREATE statements don't carry (each one checks before altering)
        self::migrate_waitlist_table();
        self::migrate_tickets_designated_attendee();
        self::migrate_session_individual_sales();
        self::migrate_qr_tables();
        self::migrate_review_tables();
        self::migrate_ghl_tables();
        self::migrate_404_table();
        return true;
    }

    /**
     * Kept for old callers: it used to DROP every plugin table first. It now only
     * repairs (creates what is missing); data is never deleted.
     *
     * @deprecated Use repair_tables().
     */
    public static function recreate_tables() {
        return self::repair_tables();
    }

    /**
     * Handle manual table recreation from admin
     */
    public static function handle_recreate_tables_request() {
        if (!isset($_POST['gps_recreate_tables']) || !isset($_POST['gps_recreate_nonce'])) {
            return;
        }

        // Verify nonce
        if (!wp_verify_nonce($_POST['gps_recreate_nonce'], 'gps_recreate_tables')) {
            wp_die(__('Security check failed', 'gps-courses'));
        }

        // Check permissions
        if (!current_user_can('activate_plugins')) {
            wp_die(__('You do not have permission to do this', 'gps-courses'));
        }

        // Create the missing tables (existing data is kept)
        self::repair_tables();

        // Redirect with success message
        $redirect_url = admin_url('admin.php?page=gps-dashboard&tables_recreated=1');
        wp_redirect($redirect_url);
        exit;
    }

    /**
     * Show admin notice for table recreation
     */
    public static function show_recreate_tables_notice() {
        // Show success message
        if (isset($_GET['tables_recreated'])) {
            echo '<div class="notice notice-success is-dismissible">';
            echo '<p><strong>' . __('GPS Courses:', 'gps-courses') . '</strong> ' . __('Missing database tables have been created. Existing data was kept.', 'gps-courses') . '</p>';
            echo '</div>';
            return;
        }

        global $wpdb;

        // Check if tables exist
        $table_name = $wpdb->prefix . 'gps_tickets';
        $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name;

        if (!$table_exists) {
            echo '<div class="notice notice-error">';
            echo '<p><strong>' . __('GPS Courses:', 'gps-courses') . '</strong> ' . __('Some database tables are missing. Create them now (existing data is kept).', 'gps-courses') . '</p>';
            echo '<form method="post" style="display: inline;">';
            echo '<input type="hidden" name="gps_recreate_tables" value="1">';
            echo wp_nonce_field('gps_recreate_tables', 'gps_recreate_nonce', true, false);
            echo '<button type="submit" class="button button-primary">';
            echo '<span class="dashicons dashicons-database-add" style="margin-top: 3px;"></span> ';
            echo __('Create Missing Tables', 'gps-courses');
            echo '</button>';
            echo '</form>';
            echo '</div>';
        }
    }

    public static function deactivate() {
        // Plugin cron events (course stages, next-dates emails, sold-out waitlist expiry, AI Search checks, reviews digest, integrations health, GHL log pruning, GHL nightly maintenance, former LeadConnector keep-alive, 404 log pruning)
        foreach (['gpsc_interest_notify_hourly', 'gpsc_interest_notify_course', 'gpsc_stage_daily', 'gps_process_expired_ticket_waitlist', 'gpsc_ais_weekly', 'gpsc_ais_batch', 'gpsc_ais_check_one', 'gpsc_reviews_digest', 'gpsc_integrations_health', 'gpsc_ghl_prune', 'gpsc_ghl_job', 'gpsc_ghl_nightly', 'gpsc_lc_keepalive', 'gpsc_lc_keepalive_retry', 'gpsc_404_prune'] as $hook) {
            if (function_exists('wp_unschedule_hook')) {
                wp_unschedule_hook($hook);
            } else {
                wp_clear_scheduled_hook($hook);
            }
        }
        // GoHighLevel sync jobs waiting in Action Scheduler: their log rows stay
        // "queued" and the hourly maintenance schedules them again after reactivation
        if (function_exists('as_unschedule_all_actions')) {
            try {
                as_unschedule_all_actions('gpsc_ghl_job');
            } catch (\Throwable $e) {
                error_log('GPS Courses: could not unschedule GoHighLevel jobs: ' . $e->getMessage());
            }
        }
        flush_rewrite_rules();
    }
}
