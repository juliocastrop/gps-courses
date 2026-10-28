<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Daily health check of the connections to GoHighLevel, with an email alert.
 *
 * Checks (each: ok | down | unknown):
 *   - leadconnector: the LeadConnector plugin's own connection status (its
 *     REST route GET /leadconnector_api/v1/proxy?endpoint=wp_validate_auth_state,
 *     called internally as an administrator). It once lost its OAuth
 *     connection for weeks without telling anyone;
 *   - webhooks: the WooCommerce webhooks that deliver to GoHighLevel must be
 *     "active" (WooCommerce disables a webhook after repeated failures);
 *   - ghl_api: only when GPSC_GHL_TOKEN and GPSC_GHL_LOCATION_ID are defined
 *     (the direct sync): the token can read the location;
 *   - ghl_sync (added by GHL_Sync through the filter, while sending is on):
 *     updates of the direct sync that failed in the last 24 hours.
 *
 * The last result is kept in the option gps_integrations_health. The
 * integrations_alert email goes to the notification recipients when a check
 * goes down, as a reminder every 3 days while it stays down, and once more
 * when it recovers. Tools › Orders Diagnostic shows the status and a
 * "Check now" button; GPS screens show a notice while something is down.
 */
class Integrations_Health {

    const CRON        = 'gpsc_integrations_health';
    const OPT         = 'gps_integrations_health';
    const ACTION      = 'gpsc_integrations_check';
    const DISMISS     = 'gpsc_integrations_dismiss';
    const NOTICE_META = 'gpsc_integrations_notice_dismissed';
    const ADMIN_CACHE = 'gpsc_ih_admin_id';
    const REMIND_DAYS = 3;
    const LC_ROUTE    = '/leadconnector_api/v1/proxy';

    public static function init() {
        add_action(self::CRON, [__CLASS__, 'run']);
        add_action('init', [__CLASS__, 'schedule']);
        add_action('admin_post_' . self::ACTION, [__CLASS__, 'handle_check_now']);
        add_action('admin_post_' . self::DISMISS, [__CLASS__, 'handle_dismiss']);
        add_action('admin_notices', [__CLASS__, 'admin_notice']);
    }

    public static function schedule() {
        if (!wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON);
        }
    }

    /* ============================================================
     * Checks
     * ============================================================ */

    /** Labels and how to fix each check. */
    public static function definitions() {
        return [
            'leadconnector' => [
                'label' => __('LeadConnector (GoHighLevel) connection', 'gps-courses'),
                'fix'   => __('WP Admin › LeadConnector: reconnect the plugin to the GoHighLevel location (sign in again).', 'gps-courses'),
            ],
            'webhooks' => [
                'label' => __('WooCommerce webhooks to GoHighLevel', 'gps-courses'),
                'fix'   => __('WooCommerce › Settings › Advanced › Webhooks: open each GoHighLevel webhook and set its status to Active. If none is listed, reconnect the WooCommerce integration in GoHighLevel (it creates them).', 'gps-courses'),
            ],
            'ghl_api' => [
                'label' => __('GoHighLevel API token', 'gps-courses'),
                'fix'   => __('Create a new Private Integration token in GoHighLevel and update GPSC_GHL_TOKEN in wp-config.php.', 'gps-courses'),
            ],
        ];
    }

    /**
     * Run every check now.
     *
     * @return array [key => ['status' => ok|down|unknown, 'detail' => string]]
     */
    public static function run_checks() {
        $checks = [];
        foreach (['leadconnector' => 'check_leadconnector', 'webhooks' => 'check_webhooks', 'ghl_api' => 'check_ghl_api'] as $key => $method) {
            try {
                $result = call_user_func([__CLASS__, $method]);
            } catch (\Throwable $e) {
                $result = self::result('unknown', sprintf(__('The check failed: %s', 'gps-courses'), $e->getMessage()));
            }
            if (null !== $result) {
                $checks[$key] = $result;
            }
        }
        /**
         * Filters the integration checks (add your own: ['status' => ok|down|unknown, 'detail' => '', 'label' => '', 'fix' => '']).
         */
        $checks = apply_filters('gpsc_integrations_health_checks', $checks);
        return is_array($checks) ? $checks : [];
    }

    protected static function result($status, $detail) {
        return ['status' => in_array($status, ['ok', 'down', 'unknown'], true) ? $status : 'unknown', 'detail' => (string) $detail];
    }

    /** Is the LeadConnector plugin active? */
    public static function leadconnector_active() {
        $active = (array) get_option('active_plugins', []);
        if (is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        foreach ($active as $plugin) {
            if (false !== stripos((string) $plugin, 'leadconnector')) {
                return true;
            }
        }
        return false;
    }

    public static function check_leadconnector() {
        if (!self::leadconnector_active()) {
            return self::result('unknown', __('The LeadConnector plugin is not active.', 'gps-courses'));
        }
        if (!function_exists('rest_do_request') || !class_exists('WP_REST_Request')) {
            return self::result('unknown', __('The REST API is not available.', 'gps-courses'));
        }

        $previous = get_current_user_id();
        $switched = false;
        try {
            if (!current_user_can('manage_options')) {
                $admin = self::admin_user_id();
                if (!$admin) {
                    return self::result('unknown', __('No administrator account to run the check as.', 'gps-courses'));
                }
                wp_set_current_user($admin);
                $switched = true;
            }
            // Keep-alive first (when due): a fresh token means LeadConnector does not
            // reach its own refresh-on-401 during the test call
            if (class_exists(__NAMESPACE__ . '\\LC_Keepalive')) {
                LC_Keepalive::maybe_refresh(false);
            }
            list($status, $data) = self::lc_auth_state();
            // An expired OAuth access token (it lasts about a day): LeadConnector
            // refreshes it during the call but retries with the old one and
            // answers "not active". Ask once more with the fresh token.
            if (!self::lc_is_active($data) && 401 === self::lc_fetch_code($data)) {
                list($status, $data) = self::lc_auth_state();
            }
        } finally {
            if ($switched) {
                wp_set_current_user($previous);
            }
        }

        if (is_array($data) && isset($data['code']) && 'rest_no_route' === $data['code']) {
            return self::result('unknown', __('The LeadConnector status route was not found (the plugin may have changed).', 'gps-courses'));
        }
        $active = self::find_key($data, 'is_connection_status_active');
        if (null === $active) {
            return self::result('unknown', sprintf(__('LeadConnector answered without a connection status (HTTP %d).', 'gps-courses'), (int) $status));
        }
        // Connected, but GoHighLevel did not answer (timeout, 429, 5xx): temporary, not "down"
        $code = self::lc_fetch_code($data);
        if (!self::lc_is_active($data) && filter_var(self::find_key($data, 'has_connected_auth'), FILTER_VALIDATE_BOOLEAN)
            && null !== $code && (0 === $code || 429 === $code || $code >= 500)) {
            return self::result('unknown', sprintf(__('GoHighLevel did not answer LeadConnector (HTTP %d); checked again tomorrow.', 'gps-courses'), $code));
        }
        if (filter_var($active, FILTER_VALIDATE_BOOLEAN)) {
            $location = self::find_key($data, 'authorized_location_id');
            $method   = self::find_key($data, 'connection_method');
            $bits     = [];
            if (is_scalar($location) && '' !== (string) $location) {
                $bits[] = sprintf(__('location %s', 'gps-courses'), (string) $location);
            }
            if (is_scalar($method) && '' !== (string) $method) {
                $bits[] = sprintf(__('method %s', 'gps-courses'), (string) $method);
            }
            return self::result('ok', __('Connected', 'gps-courses') . ($bits ? ' (' . implode(', ', $bits) . ')' : '') . '.');
        }
        return self::result('down', __('LeadConnector reports that its connection to GoHighLevel is not active: nothing it sends reaches GoHighLevel.', 'gps-courses'));
    }

    /** One internal GET of LeadConnector's wp_validate_auth_state: [HTTP status, data]. */
    protected static function lc_auth_state() {
        $request = new \WP_REST_Request('GET', self::LC_ROUTE);
        $request->set_query_params(['endpoint' => 'wp_validate_auth_state']);
        $response = rest_do_request($request);
        return [$response->get_status(), rest_get_server()->response_to_data($response, false)];
    }

    protected static function lc_is_active($data) {
        return filter_var(self::find_key($data, 'is_connection_status_active'), FILTER_VALIDATE_BOOLEAN);
    }

    /** HTTP code of LeadConnector's test call to GoHighLevel (0: no answer), or null. */
    protected static function lc_fetch_code($data) {
        $fetch = self::find_key($data, 'funnelFetchResponse');
        if (null === $fetch) {
            return null;
        }
        $code = self::find_key($fetch, 'http_code');
        return null === $code ? null : (int) $code;
    }

    /** A key anywhere in a nested array / object, or null. */
    protected static function find_key($data, $key, $depth = 0) {
        if ($depth > 5) {
            return null;
        }
        if (is_object($data)) {
            $data = get_object_vars($data);
        }
        if (!is_array($data)) {
            return null;
        }
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }
        foreach ($data as $value) {
            if (is_array($value) || is_object($value)) {
                $found = self::find_key($value, $key, $depth + 1);
                if (null !== $found) {
                    return $found;
                }
            }
        }
        return null;
    }

    /** First administrator (manage_options), cached for a day. */
    protected static function admin_user_id() {
        $cached = (int) get_transient(self::ADMIN_CACHE);
        if ($cached > 0 && user_can($cached, 'manage_options')) {
            return $cached;
        }
        $ids = get_users(['role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 10, 'fields' => 'ID']);
        foreach ((array) $ids as $id) {
            if (user_can((int) $id, 'manage_options')) {
                set_transient(self::ADMIN_CACHE, (int) $id, DAY_IN_SECONDS);
                return (int) $id;
            }
        }
        return 0;
    }

    /** The WooCommerce webhooks whose delivery URL is GoHighLevel's. */
    public static function ghl_webhooks() {
        if (!class_exists('WC_Data_Store') || !function_exists('wc_get_webhook')) {
            return null;
        }
        $ids = \WC_Data_Store::load('webhook')->search_webhooks(['limit' => -1]);
        $out = [];
        foreach ((array) $ids as $id) {
            $webhook = wc_get_webhook((int) $id);
            if ($webhook && GHL_Guard::is_ghl_url($webhook->get_delivery_url())) {
                $out[] = $webhook;
            }
        }
        return $out;
    }

    public static function check_webhooks() {
        $webhooks = self::ghl_webhooks();
        if (null === $webhooks) {
            return self::result('unknown', __('WooCommerce is not active.', 'gps-courses'));
        }
        if (!$webhooks) {
            return self::result('down', __('No WooCommerce webhook delivers to GoHighLevel: orders, customers and products are not syncing.', 'gps-courses'));
        }
        $bad      = [];
        $failing  = [];
        foreach ($webhooks as $webhook) {
            $name   = $webhook->get_name() ? $webhook->get_name() : $webhook->get_topic();
            $name   = sprintf('%s (#%d, %s)', $name, (int) $webhook->get_id(), $webhook->get_topic());
            $status = (string) $webhook->get_status();
            $fails  = (int) $webhook->get_failure_count();
            if ('active' !== $status) {
                $bad[] = sprintf(__('%1$s is %2$s', 'gps-courses'), $name, $status);
            } elseif ($fails > 0) {
                $failing[] = sprintf(_n('%1$s: %2$d recent failed delivery', '%1$s: %2$d recent failed deliveries', $fails, 'gps-courses'), $name, $fails);
            }
        }
        if ($bad) {
            return self::result('down', implode('; ', array_merge($bad, $failing)) . '.');
        }
        $detail = sprintf(_n('%d webhook active.', '%d webhooks active.', count($webhooks), 'gps-courses'), count($webhooks));
        if ($failing) {
            $detail .= ' ' . implode('; ', $failing) . '.';
        }
        return self::result('ok', $detail);
    }

    /** null (not listed) until GPSC_GHL_TOKEN is defined. */
    public static function check_ghl_api() {
        if (!defined('GPSC_GHL_TOKEN') || '' === (string) GPSC_GHL_TOKEN) {
            return null;
        }
        if (!defined('GPSC_GHL_LOCATION_ID') || '' === (string) GPSC_GHL_LOCATION_ID) {
            return self::result('unknown', __('GPSC_GHL_LOCATION_ID is not defined in wp-config.php.', 'gps-courses'));
        }
        $response = wp_remote_get('https://services.leadconnectorhq.com/locations/' . rawurlencode((string) GPSC_GHL_LOCATION_ID), [
            'timeout' => 15,
            'headers' => [
                'Authorization' => 'Bearer ' . (string) GPSC_GHL_TOKEN,
                'Version'       => '2021-07-28',
                'Accept'        => 'application/json',
            ],
        ]);
        if (is_wp_error($response)) {
            return self::result('unknown', sprintf(__('GoHighLevel could not be reached: %s', 'gps-courses'), $response->get_error_message()));
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if (200 === $code) {
            return self::result('ok', __('The token can read the location.', 'gps-courses'));
        }
        if (429 === $code || $code >= 500) {
            return self::result('unknown', sprintf(__('GoHighLevel answered HTTP %d (temporary).', 'gps-courses'), $code));
        }
        return self::result('down', sprintf(__('GoHighLevel rejected the token (HTTP %d).', 'gps-courses'), $code));
    }

    /* ============================================================
     * State and alerts
     * ============================================================ */

    /** The last stored result: ['checked_at' => mysql, 'checks' => [...]]. */
    public static function last() {
        $last = get_option(self::OPT, []);
        $last = is_array($last) ? $last : [];
        return [
            'checked_at' => isset($last['checked_at']) ? (string) $last['checked_at'] : '',
            'checks'     => isset($last['checks']) && is_array($last['checks']) ? $last['checks'] : [],
        ];
    }

    /** Checks that are down in the last result: [key => check]. */
    public static function down() {
        return array_filter(self::last()['checks'], function ($c) {
            return isset($c['status']) && 'down' === $c['status'];
        });
    }

    /**
     * Compare new results with the previous ones.
     *
     * @param array $checks   [key => [status, detail]]
     * @param array $previous [key => [status, detail, since, alerted_at]]
     * @param int   $now      timestamp
     * @return array{checks: array, down: string[], reminder: string[], recovered: string[]}
     */
    public static function evaluate(array $checks, array $previous, $now) {
        $now_mysql = gmdate('Y-m-d H:i:s', (int) $now);
        $out       = ['checks' => [], 'down' => [], 'reminder' => [], 'recovered' => []];
        $defs      = self::definitions();
        foreach ($checks as $key => $check) {
            $status = isset($check['status']) ? (string) $check['status'] : 'unknown';
            $prev   = isset($previous[$key]) && is_array($previous[$key]) ? $previous[$key] : [];
            $was    = isset($prev['status']) ? (string) $prev['status'] : '';
            $row    = [
                'status'     => $status,
                'detail'     => isset($check['detail']) ? (string) $check['detail'] : '',
                'label'      => isset($check['label']) ? (string) $check['label'] : (isset($defs[$key]) ? $defs[$key]['label'] : (string) $key),
                'fix'        => isset($check['fix']) ? (string) $check['fix'] : (isset($defs[$key]) ? $defs[$key]['fix'] : ''),
                'since'      => '',
                'alerted_at' => '',
            ];
            if ('down' === $status) {
                if ('down' !== $was) {
                    $row['since']      = $now_mysql;
                    $row['alerted_at'] = $now_mysql;
                    $out['down'][]     = $key;
                } else {
                    $row['since']      = !empty($prev['since']) ? (string) $prev['since'] : $now_mysql;
                    $row['alerted_at'] = !empty($prev['alerted_at']) ? (string) $prev['alerted_at'] : '';
                    $last_alert        = '' !== $row['alerted_at'] ? strtotime($row['alerted_at'] . ' UTC') : 0;
                    if (!$last_alert || ((int) $now - $last_alert) >= self::REMIND_DAYS * DAY_IN_SECONDS) {
                        $row['alerted_at'] = $now_mysql;
                        $out['reminder'][] = $key;
                    }
                }
            } elseif ('ok' === $status && 'down' === $was) {
                $row['since']       = !empty($prev['since']) ? (string) $prev['since'] : '';
                $out['recovered'][] = $key;
            }
            $out['checks'][$key] = $row;
        }
        return $out;
    }

    /** Cron (and "Check now"): run, store, alert. Returns the stored result. */
    public static function run() {
        $previous = self::last()['checks'];
        $result   = self::evaluate(self::run_checks(), $previous, time());
        $stored   = ['checked_at' => current_time('mysql'), 'checks' => $result['checks']];
        update_option(self::OPT, $stored, false);

        // Settings › GoHighLevel › "LeadConnector alerts: Notice only": state and notice stay, no email
        if (class_exists(__NAMESPACE__ . '\\LC_Keepalive') && !LC_Keepalive::alerts_by_email()) {
            foreach (['down', 'reminder', 'recovered'] as $list) {
                $result[$list] = array_values(array_diff($result[$list], ['leadconnector']));
            }
        }
        if ($result['down'] || $result['reminder'] || $result['recovered']) {
            try {
                $parts = self::email_parts($result);
                if ($parts) {
                    Emails::send_parts('integrations_alert', $parts);
                }
            } catch (\Throwable $e) {
                error_log('GPS Courses: integrations alert email failed: ' . $e->getMessage());
            }
        }
        return $stored;
    }

    /* ============================================================
     * Email
     * ============================================================ */

    /**
     * integrations_alert parts from an evaluate() result.
     *
     * @return array|null
     */
    public static function email_parts(array $result) {
        $checks = isset($result['checks']) ? (array) $result['checks'] : [];
        $new    = isset($result['down']) ? (array) $result['down'] : [];
        $remind = isset($result['reminder']) ? (array) $result['reminder'] : [];
        $back   = isset($result['recovered']) ? (array) $result['recovered'] : [];
        if (!$new && !$remind && !$back) {
            return null;
        }
        $label = function ($key) use ($checks) {
            return isset($checks[$key]['label']) ? (string) $checks[$key]['label'] : (string) $key;
        };

        $blocks  = '';
        $is_down = array_merge($new, $remind);
        foreach ($is_down as $key) {
            $c    = isset($checks[$key]) ? $checks[$key] : [];
            $rows = [__('Status', 'gps-courses') => '<strong style="color:#9c2a23;">' . esc_html__('Down', 'gps-courses') . '</strong>'];
            if (!empty($c['detail'])) {
                $rows[__('Detail', 'gps-courses')] = esc_html($c['detail']);
            }
            if (!empty($c['since'])) {
                $rows[__('Down since', 'gps-courses')] = esc_html(self::format_date($c['since'], true));
            }
            if (!empty($c['fix'])) {
                $rows[__('How to fix', 'gps-courses')] = esc_html($c['fix']);
            }
            $blocks .= Emails::panel($label($key), $rows, in_array($key, $remind, true) ? __('Still down', 'gps-courses') : __('New', 'gps-courses'));
        }
        foreach ($back as $key) {
            $c      = isset($checks[$key]) ? $checks[$key] : [];
            $blocks .= Emails::notice('<strong>' . esc_html($label($key)) . '</strong>: ' . esc_html__('working again.', 'gps-courses') . (!empty($c['detail']) ? ' ' . esc_html($c['detail']) : ''), 'ok');
        }
        if ($is_down) {
            $blocks = Emails::notice(esc_html__('While a connection is down, new orders, customers and course data do not reach GoHighLevel. They are not resent automatically once it is fixed.', 'gps-courses'), 'bad') . $blocks;
        }

        if ($is_down) {
            $names   = array_map($label, $is_down);
            $summary = 1 === count($names)
                ? sprintf(__('%s is down', 'gps-courses'), $names[0])
                : sprintf(__('%d connections are down', 'gps-courses'), count($names));
        } else {
            $names   = array_map($label, $back);
            $summary = 1 === count($names)
                ? sprintf(__('%s is working again', 'gps-courses'), $names[0])
                : sprintf(__('%d connections are working again', 'gps-courses'), count($names));
        }

        $to = class_exists(__NAMESPACE__ . '\\Settings') && method_exists(__NAMESPACE__ . '\\Settings', 'get_notification_emails')
            ? Settings::get_notification_emails()
            : [get_option('admin_email')];
        return [
            'to'     => $to,
            'vars'   => ['summary' => $summary],
            'blocks' => $blocks,
            'opts'   => [
                'button_url' => self::screen_url(),
                'after'      => Emails::paragraph(esc_html(sprintf(
                    /* translators: %d: days */
                    __('Checked once a day. While a connection stays down you get a reminder every %d days, and one more email when it works again.', 'gps-courses'),
                    self::REMIND_DAYS
                )), true),
            ],
        ];
    }

    /** Sample for Emails › All emails: the last result shown as a new alert. */
    public static function email_sample() {
        $checks = self::last()['checks'];
        if (!$checks) {
            $checks = self::evaluate(self::run_checks(), [], time())['checks'];
        }
        if (!$checks) {
            return null;
        }
        $down = array_keys(array_filter($checks, function ($c) {
            return isset($c['status']) && 'down' === $c['status'];
        }));
        if (!$down) {
            // Everything works: preview what a "down" alert looks like with the first check
            $key = array_key_first($checks);
            $defs = self::definitions();
            $checks[$key]['status'] = 'down';
            $checks[$key]['detail'] = __('(Sample) This is how an alert looks; the check is working right now.', 'gps-courses');
            $checks[$key]['fix']    = isset($defs[$key]) ? $defs[$key]['fix'] : '';
            $checks[$key]['since']  = gmdate('Y-m-d H:i:s');
            $down = [$key];
        }
        return self::email_parts(['checks' => $checks, 'down' => $down, 'reminder' => [], 'recovered' => []]);
    }

    /* ============================================================
     * Admin
     * ============================================================ */

    public static function screen_url() {
        return admin_url('admin.php?page=gps-orders-diagnostic#gps-integrations');
    }

    /** $mysql in UTC (since / alerted_at) or site time (checked_at). */
    protected static function format_date($mysql, $utc = false) {
        $ts = strtotime($mysql . ($utc ? ' UTC' : ''));
        if (!$ts) {
            return (string) $mysql;
        }
        $format = get_option('date_format') . ' ' . get_option('time_format');
        return $utc ? wp_date($format, $ts) : date_i18n($format, $ts);
    }

    public static function handle_check_now() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'gps-courses'));
        }
        check_admin_referer(self::ACTION);
        self::run();
        // Settings › GoHighLevel has its own Check now
        if (isset($_POST['gps_back']) && 'ghl' === sanitize_key(wp_unslash($_POST['gps_back'])) && class_exists(__NAMESPACE__ . '\\Settings')) {
            wp_safe_redirect(add_query_arg('gps_ih_checked', '1', Settings::url('ghl')));
            exit;
        }
        wp_safe_redirect(add_query_arg('gps_ih_checked', '1', admin_url('admin.php?page=gps-orders-diagnostic')) . '#gps-integrations');
        exit;
    }

    public static function handle_dismiss() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'gps-courses'));
        }
        check_admin_referer(self::DISMISS);
        update_user_meta(get_current_user_id(), self::NOTICE_META, current_time('Y-m-d'));
        $back = wp_get_referer();
        wp_safe_redirect($back ? $back : admin_url('admin.php?page=gps-orders-diagnostic'));
        exit;
    }

    /** On GPS Courses screens only, while a check is down (hidden for the day once dismissed). */
    public static function admin_notice() {
        if (!current_user_can('manage_options') || !class_exists(__NAMESPACE__ . '\\Admin_Menu') || !Admin_Menu::current()) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only
        if (isset($_GET['page']) && 'gps-orders-diagnostic' === sanitize_key(wp_unslash($_GET['page']))) {
            return; // the status card is on this screen
        }
        $down = self::down();
        if (!$down) {
            return;
        }
        if (current_time('Y-m-d') === (string) get_user_meta(get_current_user_id(), self::NOTICE_META, true)) {
            return;
        }
        $names   = wp_list_pluck($down, 'label');
        $dismiss = wp_nonce_url(admin_url('admin-post.php?action=' . self::DISMISS), self::DISMISS);
        echo '<div class="notice notice-error"><p><strong>' . esc_html__('GoHighLevel integration problem:', 'gps-courses') . '</strong> '
            . esc_html(implode(', ', $names)) . ' ' . esc_html(_n('is down.', 'are down.', count($names), 'gps-courses')) . ' '
            . '<a href="' . esc_url(self::screen_url()) . '">' . esc_html__('See status and how to fix it', 'gps-courses') . '</a> · '
            . '<a href="' . esc_url($dismiss) . '">' . esc_html__('Hide for today', 'gps-courses') . '</a></p></div>';
    }

    /** The status card (Tools › Orders Diagnostic). */
    public static function render_card() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $last  = self::last();
        $down  = self::down();
        $pills = [
            'ok'      => ['is-ok', __('OK', 'gps-courses')],
            'down'    => ['is-bad', __('Down', 'gps-courses')],
            'unknown' => ['is-info', __('Unknown', 'gps-courses')],
        ];
        $guard = class_exists(__NAMESPACE__ . '\\GHL_Guard') ? GHL_Guard::stats() : ['count' => 0, 'last_at' => '', 'last' => ''];
        ?>
        <section id="gps-integrations" class="gps-set-card gps-tl-card<?php echo $down ? ' is-warn' : ''; ?>" aria-labelledby="gps-ih-h">
            <div class="gps-tl-card__head">
                <h2 id="gps-ih-h"><?php esc_html_e('GoHighLevel integrations', 'gps-courses'); ?></h2>
                <p><?php esc_html_e('Checked once a day. The notification recipients get an email when a connection goes down (a reminder every 3 days while it stays down) and when it works again.', 'gps-courses'); ?></p>
            </div>
            <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
            if (isset($_GET['gps_ih_checked'])) : ?>
                <p class="gps-tl-note is-info"><?php esc_html_e('Checked just now.', 'gps-courses'); ?></p>
            <?php endif; ?>
            <?php if (!$last['checks']) : ?>
                <p class="gps-tl-note is-info"><?php esc_html_e('Not checked yet.', 'gps-courses'); ?></p>
            <?php else : ?>
                <div class="gps-tl-scroll" tabindex="0" role="region" aria-labelledby="gps-ih-h">
                    <table class="gps-tl-table">
                        <thead><tr>
                            <th scope="col"><?php esc_html_e('Check', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Status', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Detail', 'gps-courses'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($last['checks'] as $key => $c) :
                            $status = isset($c['status'], $pills[$c['status']]) ? $c['status'] : 'unknown'; ?>
                            <tr>
                                <td><span class="gps-tl-strong"><?php echo esc_html(isset($c['label']) ? $c['label'] : ''); ?></span></td>
                                <td><span class="gps-tl-pill <?php echo esc_attr($pills[$status][0]); ?>"><?php echo esc_html($pills[$status][1]); ?></span></td>
                                <td>
                                    <?php echo esc_html(isset($c['detail']) ? $c['detail'] : ''); ?>
                                    <?php if ('down' === $status && !empty($c['since'])) : ?>
                                        <div class="gps-tl-sub"><?php printf(esc_html__('Down since %s', 'gps-courses'), esc_html(self::format_date($c['since'], true))); ?></div>
                                    <?php endif; ?>
                                    <?php if ('down' === $status && !empty($c['fix'])) : ?>
                                        <div class="gps-tl-sub"><strong><?php esc_html_e('How to fix:', 'gps-courses'); ?></strong> <?php echo esc_html($c['fix']); ?></div>
                                    <?php endif; ?>
                                    <?php $keepalive = 'leadconnector' === $key && class_exists(__NAMESPACE__ . '\\LC_Keepalive') ? LC_Keepalive::status_line() : null;
                                    if ($keepalive) : ?>
                                        <div class="gps-tl-sub"><?php echo esc_html($keepalive['text']); ?></div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <p class="gps-tl-meta">
                <span><?php
                    echo '' !== $last['checked_at']
                        ? esc_html(sprintf(__('Last checked: %s', 'gps-courses'), self::format_date($last['checked_at'])))
                        : esc_html__('Last checked: never', 'gps-courses');
                ?></span>
                <span><?php
                    echo esc_html(sprintf(
                        /* translators: %d: deliveries */
                        _n('Test data held back from GoHighLevel: %d delivery', 'Test data held back from GoHighLevel: %d deliveries', $guard['count'], 'gps-courses'),
                        $guard['count']
                    ));
                    if ('' !== $guard['last']) {
                        echo ' ' . esc_html(sprintf(__('(last: %1$s, %2$s)', 'gps-courses'), $guard['last'], self::format_date($guard['last_at'])));
                    }
                ?></span>
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <?php wp_nonce_field(self::ACTION); ?>
                <button type="submit" class="gps-tl-action is-primary"><?php esc_html_e('Check now', 'gps-courses'); ?></button>
            </form>
        </section>
        <?php
    }
}
