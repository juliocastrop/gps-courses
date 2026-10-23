<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Debug Helper
 * Temporary admin page to debug database issues
 */
class Debug_Helper {

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'add_admin_menu']);
        add_action('admin_init', [__CLASS__, 'handle_repair_tables']);
    }

    public static function add_admin_menu() {
        add_submenu_page(
            'gps-dashboard',
            __('Debug Info', 'gps-courses'),
            __('Debug Info', 'gps-courses'),
            'manage_options',
            'gps-debug',
            [__CLASS__, 'render_debug_page']
        );
    }

    /**
     * "Repair missing tables": creates missing tables / columns, never drops data.
     * (The old "Recreate All Database Tables" dropped every table and the old
     * "Create Missing Enrollments" marked cancelled tickets as completed; both removed.)
     */
    public static function handle_repair_tables() {
        if (!isset($_POST['gps_debug_repair_tables'])) {
            return;
        }

        check_admin_referer('gps_debug_repair_nonce');

        if (!current_user_can('activate_plugins')) {
            wp_die(__('You do not have permission to perform this action.', 'gps-courses'));
        }

        Activator::repair_tables();

        wp_redirect(add_query_arg(['page' => 'gps-debug', 'tables_repaired' => '1'], admin_url('admin.php')));
        exit;
    }

    public static function render_debug_page() {
        global $wpdb;

        if (isset($_GET['tables_repaired'])) {
            echo '<div class="notice notice-success is-dismissible"><p>';
            echo esc_html__('Missing tables and columns were created. Existing data was not touched.', 'gps-courses');
            echo '</p></div>';
        }

        ?>
        <div class="wrap gps-tools-wrap">
            <div id="gps-settings" class="gps-tools gps-dbg">
                <header class="gps-tl-header">
                    <h1 class="gps-set-h1"><?php esc_html_e('Debug Info', 'gps-courses'); ?></h1>
                    <p class="gps-tl-lead"><?php esc_html_e('Database tables and the latest tickets, enrollments and check-ins, for troubleshooting.', 'gps-courses'); ?></p>
                </header>
                <hr class="wp-header-end">

                <!-- Repair (non-destructive) -->
                <section class="gps-set-card gps-tl-card" aria-labelledby="gps-dbg-repair-h">
                    <div class="gps-tl-card__head">
                        <h2 id="gps-dbg-repair-h"><?php esc_html_e('Repair Missing Tables', 'gps-courses'); ?></h2>
                        <p><?php esc_html_e('Creates any GPS Courses table or column that is missing. Existing tables and their data are never changed or deleted.', 'gps-courses'); ?></p>
                    </div>
                    <form method="post" action="">
                        <?php wp_nonce_field('gps_debug_repair_nonce'); ?>
                        <button type="submit" name="gps_debug_repair_tables" class="gps-set-btn gps-set-btn--secondary"><?php esc_html_e('Repair Missing Tables', 'gps-courses'); ?></button>
                    </form>
                </section>

                <!-- Database Prefix -->
                <section class="gps-set-card gps-tl-card" aria-labelledby="gps-dbg-prefix-h">
                    <div class="gps-tl-card__head">
                        <h2 id="gps-dbg-prefix-h"><?php esc_html_e('Database Prefix', 'gps-courses'); ?></h2>
                        <p><?php esc_html_e('Current prefix:', 'gps-courses'); ?> <code><?php echo esc_html($wpdb->prefix); ?></code></p>
                    </div>
                </section>

                <!-- Tables Check -->
                <section class="gps-set-card gps-tl-card" aria-labelledby="gps-dbg-tables-h">
                    <div class="gps-tl-card__head">
                        <h2 id="gps-dbg-tables-h"><?php esc_html_e('Database Tables Status', 'gps-courses'); ?></h2>
                    </div>
                    <?php
                    $tables = [
                        'gps_tickets' => 'Tickets',
                        'gps_enrollments' => 'Enrollments',
                        'gps_attendance' => 'Attendance',
                        'gps_ce_ledger' => 'CE Credits Ledger',
                        'gps_waitlist' => 'Course Waitlist',
                        'gps_certificates' => 'Certificates',
                        'gps_seminar_registrations' => 'Seminar Registrations',
                        'gps_seminar_sessions' => 'Seminar Sessions',
                        'gps_seminar_attendance' => 'Seminar Attendance',
                        'gps_seminar_waitlist' => 'Seminar Waitlist',
                    ];
                    $missing_tables = [];
                    ?>
                    <div class="gps-tl-scroll" tabindex="0" role="region" aria-labelledby="gps-dbg-tables-h">
                        <table class="gps-tl-table">
                            <thead><tr>
                                <th><?php esc_html_e('Table', 'gps-courses'); ?></th>
                                <th><?php esc_html_e('Full Name', 'gps-courses'); ?></th>
                                <th><?php esc_html_e('Exists', 'gps-courses'); ?></th>
                                <th><?php esc_html_e('Row Count', 'gps-courses'); ?></th>
                            </tr></thead>
                            <tbody>
                                <?php foreach ($tables as $table => $label) :
                                    $full_table = $wpdb->prefix . $table;
                                    $exists = $wpdb->get_var("SHOW TABLES LIKE '$full_table'") === $full_table;
                                    $count = $exists ? $wpdb->get_var("SELECT COUNT(*) FROM $full_table") : null;
                                    if (!$exists) {
                                        $missing_tables[] = $label;
                                    }
                                    ?>
                                    <tr<?php echo $exists ? '' : ' class="is-missing"'; ?>>
                                        <td class="gps-tl-strong"><?php echo esc_html($label); ?></td>
                                        <td><code><?php echo esc_html($full_table); ?></code></td>
                                        <td><?php if ($exists) : ?><span class="gps-tl-pill is-ok"><?php esc_html_e('Yes', 'gps-courses'); ?></span><?php else : ?><span class="gps-tl-pill is-bad"><?php esc_html_e('Missing', 'gps-courses'); ?></span><?php endif; ?></td>
                                        <td><?php echo $exists ? '<strong>' . esc_html($count) . '</strong>' : '&mdash;'; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (!empty($missing_tables)) : ?>
                        <p class="gps-tl-note">
                            <strong><?php esc_html_e('Missing tables detected:', 'gps-courses'); ?></strong>
                            <?php echo esc_html(implode(', ', $missing_tables)); ?>.
                            <?php esc_html_e('Please use the "Repair Missing Tables" button above to fix this.', 'gps-courses'); ?>
                        </p>
                    <?php endif; ?>
                </section>

                <!-- Recent Tickets -->
                <section class="gps-set-card gps-tl-card" aria-labelledby="gps-dbg-tickets-h">
                    <div class="gps-tl-card__head">
                        <h2 id="gps-dbg-tickets-h"><?php esc_html_e('Recent Tickets (Last 10)', 'gps-courses'); ?></h2>
                    </div>
                    <?php
                    $tickets = $wpdb->get_results("
                        SELECT id, ticket_code, event_id, user_id, order_id, status, created_at
                        FROM {$wpdb->prefix}gps_tickets
                        ORDER BY id DESC
                        LIMIT 10
                    ");

                    if ($tickets) : ?>
                        <div class="gps-tl-scroll" tabindex="0" role="region" aria-labelledby="gps-dbg-tickets-h">
                            <table class="gps-tl-table">
                                <thead><tr><th>ID</th><th>Ticket Code</th><th>Event ID</th><th>User ID</th><th>Order ID</th><th>Status</th><th>Created</th></tr></thead>
                                <tbody>
                                <?php foreach ($tickets as $ticket) : ?>
                                    <tr>
                                        <td><?php echo (int) $ticket->id; ?></td>
                                        <td><code><?php echo esc_html($ticket->ticket_code); ?></code></td>
                                        <td><?php echo (int) $ticket->event_id; ?></td>
                                        <td><?php echo (int) $ticket->user_id; ?></td>
                                        <td>#<?php echo (int) $ticket->order_id; ?></td>
                                        <td><span class="gps-tl-pill <?php echo 'valid' === $ticket->status ? 'is-ok' : ('cancelled' === $ticket->status ? 'is-bad' : 'is-info'); ?>"><?php echo esc_html($ticket->status); ?></span></td>
                                        <td><?php echo esc_html($ticket->created_at); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else : ?>
                        <p class="gps-tl-note is-info"><?php esc_html_e('No tickets found.', 'gps-courses'); ?></p>
                    <?php endif; ?>
                </section>

                <!-- Recent Enrollments -->
                <section class="gps-set-card gps-tl-card" aria-labelledby="gps-dbg-enroll-h">
                    <div class="gps-tl-card__head">
                        <h2 id="gps-dbg-enroll-h"><?php esc_html_e('Recent Enrollments (Last 10)', 'gps-courses'); ?></h2>
                    </div>
                    <?php
                    $enrollments = $wpdb->get_results("
                        SELECT id, user_id, session_id, order_id, status, attended, created_at
                        FROM {$wpdb->prefix}gps_enrollments
                        ORDER BY id DESC
                        LIMIT 10
                    ");

                    if ($enrollments) : ?>
                        <div class="gps-tl-scroll" tabindex="0" role="region" aria-labelledby="gps-dbg-enroll-h">
                            <table class="gps-tl-table">
                                <thead><tr><th>ID</th><th>User ID</th><th>Session/Event ID</th><th>Order ID</th><th>Status</th><th>Attended</th><th>Created</th></tr></thead>
                                <tbody>
                                <?php foreach ($enrollments as $enroll) : ?>
                                    <tr>
                                        <td><?php echo (int) $enroll->id; ?></td>
                                        <td><?php echo (int) $enroll->user_id; ?></td>
                                        <td><?php echo (int) $enroll->session_id; ?></td>
                                        <td>#<?php echo (int) $enroll->order_id; ?></td>
                                        <td><span class="gps-tl-pill is-info"><?php echo esc_html($enroll->status); ?></span></td>
                                        <td><span class="gps-tl-pill <?php echo $enroll->attended ? 'is-ok' : ''; ?>"><?php echo $enroll->attended ? esc_html__('Yes', 'gps-courses') : esc_html__('No', 'gps-courses'); ?></span></td>
                                        <td><?php echo esc_html($enroll->created_at); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else : ?>
                        <p class="gps-tl-note"><strong><?php esc_html_e('No enrollments found!', 'gps-courses'); ?></strong> <?php esc_html_e('This is why "Total Enrollments" shows 0.', 'gps-courses'); ?></p>
                    <?php endif; ?>
                </section>

                <!-- Recent Attendance -->
                <section class="gps-set-card gps-tl-card" aria-labelledby="gps-dbg-att-h">
                    <div class="gps-tl-card__head">
                        <h2 id="gps-dbg-att-h"><?php esc_html_e('Recent Attendance (Last 10)', 'gps-courses'); ?></h2>
                    </div>
                    <?php
                    $attendance = $wpdb->get_results("
                        SELECT id, ticket_id, event_id, user_id, checked_in_at, check_in_method
                        FROM {$wpdb->prefix}gps_attendance
                        ORDER BY id DESC
                        LIMIT 10
                    ");

                    if ($attendance) : ?>
                        <div class="gps-tl-scroll" tabindex="0" role="region" aria-labelledby="gps-dbg-att-h">
                            <table class="gps-tl-table">
                                <thead><tr><th>ID</th><th>Ticket ID</th><th>Event ID</th><th>User ID</th><th>Checked In At</th><th>Method</th></tr></thead>
                                <tbody>
                                <?php foreach ($attendance as $att) : ?>
                                    <tr>
                                        <td><?php echo (int) $att->id; ?></td>
                                        <td><?php echo (int) $att->ticket_id; ?></td>
                                        <td><?php echo (int) $att->event_id; ?></td>
                                        <td><?php echo (int) $att->user_id; ?></td>
                                        <td><?php echo esc_html($att->checked_in_at); ?></td>
                                        <td><?php echo esc_html($att->check_in_method); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else : ?>
                        <p class="gps-tl-note is-info"><?php esc_html_e('No attendance records found.', 'gps-courses'); ?></p>
                    <?php endif; ?>
                </section>
            </div>
        </div>
        <?php
    }
}
