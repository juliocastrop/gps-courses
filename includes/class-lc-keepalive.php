<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * LeadConnector keep-alive: refreshes the LeadConnector plugin's OAuth tokens
 * before they expire, so the plugin never reaches its own (broken) refresh.
 *
 * Why: GoHighLevel access tokens last about a day and refresh tokens are
 * single-use. LeadConnector 4.0.x refreshes from its own cron
 * (leadconnector_twicedaily_refresh_req_v2) and on a 401, but (a) the 401 path
 * retries with the old token, (b) a failed refresh is reported as success and
 * (c) new tokens are saved only when the answer says userType "Location" —
 * otherwise the old refresh token is already spent and nothing is saved, so the
 * connection is dead until someone signs in again in WP Admin › LeadConnector.
 * Both refreshers run side by side; our diagnostics (answer key names and
 * userType) show which of these cases kills the connection.
 *
 * What it does (cron gpsc_lc_keepalive, twice a day; "Refresh now" on
 * Settings › GoHighLevel): when our last successful refresh is older than
 * MIN_AGE, it calls the same refresh endpoint LeadConnector uses, under a
 * MySQL named lock, and writes back ONLY the two token keys of LeadConnector's
 * own option, encrypted with LeadConnector's own encryption class. Nothing is
 * saved unless GoHighLevel answered 200/201 with both tokens, and never over a
 * refresh token LeadConnector changed in the meantime. Tokens are never logged
 * or stored anywhere else; the diagnostics (option gps_lc_keepalive) hold only
 * times, HTTP codes, short error messages and the answer's key names.
 *
 * It does nothing unless LeadConnector is loaded, connected with OAuth and its
 * encryption is ready, and the setting "Keep LeadConnector connected" is on.
 * The setting "LeadConnector alerts" (email | notice) lets Integrations_Health
 * keep the leadconnector check out of the integrations_alert email.
 */
class LC_Keepalive {

    const CRON       = 'gpsc_lc_keepalive';
    const RETRY      = 'gpsc_lc_keepalive_retry';
    const OPT        = 'gps_lc_keepalive';          // diagnostics (autoload off)
    const SETTINGS   = 'gps_lc_keepalive_settings'; // ['enabled' => yes|no, 'alerts' => email|notice]
    const LOCK       = 'gpsc_lc_refresh';
    const MIN_AGE    = 36000;                       // 10 hours
    const RETRY_IN   = 3600;                        // after a temporary failure
    const ACT_SAVE   = 'gpsc_lc_keepalive_save';
    const ACT_NOW    = 'gpsc_lc_keepalive_refresh';

    /** Keys of LeadConnector's option (lead_connector_constants, includes/class-leadconnector-constants.php). */
    const K_ACCESS   = 'oauth_access_token';
    const K_REFRESH  = 'oauth_refresh_token';
    const K_LOCATION = 'location_id';

    public static function init() {
        add_action('init', [__CLASS__, 'schedule']);
        add_action(self::CRON, [__CLASS__, 'run']);
        add_action(self::RETRY, [__CLASS__, 'run']);
        add_action('admin_post_' . self::ACT_SAVE, [__CLASS__, 'handle_save']);
        add_action('admin_post_' . self::ACT_NOW, [__CLASS__, 'handle_refresh_now']);
    }

    public static function schedule() {
        if (!wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + 10 * MINUTE_IN_SECONDS, 'twicedaily', self::CRON);
        }
    }

    /* ============================================================
     * Settings and state
     * ============================================================ */

    /** ['enabled' => 'yes'|'no', 'alerts' => 'email'|'notice'] (defaults: on, email). */
    public static function settings() {
        $s = get_option(self::SETTINGS, []);
        $s = is_array($s) ? $s : [];
        return [
            'enabled' => isset($s['enabled']) && 'no' === $s['enabled'] ? 'no' : 'yes',
            'alerts'  => isset($s['alerts']) && 'notice' === $s['alerts'] ? 'notice' : 'email',
        ];
    }

    public static function enabled() {
        return 'yes' === self::settings()['enabled'];
    }

    /** False when the leadconnector check must stay out of the integrations_alert email. */
    public static function alerts_by_email() {
        return 'email' === self::settings()['alerts'];
    }

    /** Diagnostics, with defaults. */
    public static function state() {
        $d = get_option(self::OPT, []);
        $d = is_array($d) ? $d : [];
        return array_merge([
            'last_attempt'         => 0,
            'last_success'         => 0,
            'last_result'          => '',
            'last_http_code'       => 0,
            'last_error'           => '',
            'last_user_type'       => '',
            'last_body_keys'       => [],
            'last_temporary'       => false,
            'consecutive_failures' => 0,
            'refreshed_count'      => 0,
        ], $d);
    }

    protected static function save_state(array $state) {
        update_option(self::OPT, $state, false);
    }

    /** LeadConnector loaded (its constants exist)? */
    public static function lc_loaded() {
        return defined('LEAD_CONNECTOR_OPTION_NAME') && defined('LEAD_CONNECTOR_SERVICES_BASE_URL') && defined('LEAD_CONNECTOR_VERSION');
    }

    /** LeadConnector's encryption object when usable, or null. */
    protected static function encryption() {
        if (!class_exists('LeadConnector_Data_Encryption', false)) {
            $file = self::encryption_file();
            if ('' !== $file) {
                require_once $file;
            }
        }
        if (!class_exists('LeadConnector_Data_Encryption', false)) {
            return null;
        }
        $enc = new \LeadConnector_Data_Encryption();
        if (!method_exists($enc, 'is_ready') || !method_exists($enc, 'encrypt') || !method_exists($enc, 'decrypt') || !$enc->is_ready()) {
            return null;
        }
        return $enc;
    }

    /** admin/class-leadconnector-data-encryption.php of the active LeadConnector plugin, or ''. */
    protected static function encryption_file() {
        if (!defined('WP_PLUGIN_DIR')) {
            return '';
        }
        foreach ((array) get_option('active_plugins', []) as $plugin) {
            $plugin = (string) $plugin;
            if (false === stripos($plugin, 'leadconnector') || false === strpos($plugin, '/')) {
                continue;
            }
            $file = WP_PLUGIN_DIR . '/' . dirname($plugin) . '/admin/class-leadconnector-data-encryption.php';
            if (is_readable($file)) {
                return $file;
            }
        }
        return '';
    }

    /**
     * LeadConnector's option read straight from the database (not the object
     * cache, which can be stale in a long cron run), or null.
     */
    protected static function read_lc_options() {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", LEAD_CONNECTOR_OPTION_NAME));
        if (null === $raw) {
            return null;
        }
        $value = maybe_unserialize($raw);
        return is_array($value) ? $value : null;
    }

    /** Connected with OAuth: a refresh token and a location. */
    protected static function lc_connected($opts) {
        return is_array($opts)
            && isset($opts[self::K_REFRESH], $opts[self::K_LOCATION])
            && is_string($opts[self::K_REFRESH]) && '' !== $opts[self::K_REFRESH]
            && is_scalar($opts[self::K_LOCATION]) && '' !== (string) $opts[self::K_LOCATION];
    }

    /**
     * Why the keep-alive cannot run right now ('' when it can).
     *
     * @return string off|lc_inactive|not_connected|encryption|''
     */
    public static function unavailable_reason() {
        if (!self::enabled()) {
            return 'off';
        }
        if (!self::lc_loaded()) {
            return 'lc_inactive';
        }
        if (!self::lc_connected(self::read_lc_options())) {
            return 'not_connected';
        }
        if (!self::encryption()) {
            return 'encryption';
        }
        return '';
    }

    /* ============================================================
     * Refresh
     * ============================================================ */

    /** Cron (and the 1-hour retry). */
    public static function run() {
        self::maybe_refresh(false);
    }

    /**
     * Refresh if due (or always when $force). Never throws.
     *
     * @return string refreshed|recent|off|lc_inactive|not_connected|encryption|locked|conflict|failed|not_saved|error
     */
    public static function maybe_refresh($force = false) {
        try {
            return self::refresh((bool) $force);
        } catch (\Throwable $e) {
            error_log('GPS Courses: LeadConnector keep-alive error: ' . $e->getMessage());
            return 'error';
        }
    }

    protected static function refresh($force) {
        $reason = self::unavailable_reason();
        if ('' !== $reason) {
            return $reason;
        }
        $state = self::state();
        if (!$force && (int) $state['last_success'] > 0 && (time() - (int) $state['last_success']) < self::MIN_AGE) {
            return 'recent';
        }

        global $wpdb;
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::LOCK));
        if ('1' !== (string) $got) {
            return 'locked';
        }
        try {
            return self::refresh_locked($state);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::LOCK));
        }
    }

    /** read → refresh → save, under the lock. */
    protected static function refresh_locked(array $state) {
        $opts = self::read_lc_options();
        $enc  = self::encryption();
        if (!self::lc_connected($opts) || !$enc) {
            return !$enc ? 'encryption' : 'not_connected';
        }
        $raw_refresh = (string) $opts[self::K_REFRESH];
        $location    = (string) $opts[self::K_LOCATION];

        $state['last_attempt']   = time();
        $state['last_http_code'] = 0;
        $state['last_user_type'] = '';
        $state['last_body_keys'] = [];
        $state['last_error']     = '';

        $refresh_token = $enc->decrypt($raw_refresh);
        if (!is_string($refresh_token) || '' === $refresh_token) {
            return self::fail($state, 'failed', __('The stored LeadConnector token could not be decrypted (were the WordPress salts changed?).', 'gps-courses'), false);
        }

        // Same request as LeadConnector_Admin::leadconnector_perform_oauth_request('refresh', ...)
        $url = LEAD_CONNECTOR_SERVICES_BASE_URL . 'wordpress/lc-plugin/oauth/location/:locationId/refresh?locationId=' . rawurlencode($location) . '&lcVersion=' . LEAD_CONNECTOR_VERSION;
        $response = wp_remote_post($url, [
            'timeout' => 60,
            'body'    => ['refresh_token' => $refresh_token],
            'headers' => ['X-LC-Version' => LEAD_CONNECTOR_VERSION],
        ]);
        unset($refresh_token);

        if (is_wp_error($response)) {
            return self::fail($state, 'failed', sprintf(__('GoHighLevel could not be reached: %s', 'gps-courses'), self::clean($response->get_error_message())), true);
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        $state['last_http_code'] = $code;
        if (is_array($body)) {
            $state['last_body_keys'] = array_slice(array_map('strval', array_keys($body)), 0, 20);
            if (isset($body['userType']) && is_scalar($body['userType'])) {
                $state['last_user_type'] = substr(sanitize_text_field((string) $body['userType']), 0, 40);
            }
        }

        if (200 !== $code && 201 !== $code) {
            $msg = self::error_message($body);
            $msg = '' !== $msg ? sprintf('HTTP %d: %s', $code, $msg) : sprintf('HTTP %d', $code);
            return self::fail($state, 'failed', $msg, 0 === $code || 408 === $code || 429 === $code || $code >= 500);
        }
        $access  = is_array($body) && isset($body['access_token']) && is_string($body['access_token']) ? $body['access_token'] : '';
        $refresh = is_array($body) && isset($body['refresh_token']) && is_string($body['refresh_token']) ? $body['refresh_token'] : '';
        if ('' === $access || '' === $refresh) {
            return self::fail($state, 'not_saved', __('GoHighLevel answered without new tokens; nothing was saved.', 'gps-courses'), false);
        }
        if ('' !== $state['last_user_type'] && 'Location' !== $state['last_user_type']) {
            return self::fail($state, 'not_saved', sprintf(__('GoHighLevel answered for a "%s" instead of a location; nothing was saved.', 'gps-courses'), $state['last_user_type']), false);
        }
        if (isset($body['locationId']) && is_scalar($body['locationId']) && '' !== (string) $body['locationId'] && (string) $body['locationId'] !== $location) {
            return self::fail($state, 'not_saved', __('GoHighLevel answered for a different location; nothing was saved.', 'gps-courses'), false);
        }

        $new_access  = $enc->encrypt($access);
        $new_refresh = $enc->encrypt($refresh);
        unset($access, $refresh, $body);
        if (!is_string($new_access) || '' === $new_access || !is_string($new_refresh) || '' === $new_refresh) {
            return self::fail($state, 'not_saved', __('The new tokens could not be encrypted; nothing was saved.', 'gps-courses'), false);
        }

        // Re-read right before saving: never overwrite a token LeadConnector changed meanwhile
        $current = self::read_lc_options();
        if (!self::lc_connected($current) || !hash_equals($raw_refresh, (string) $current[self::K_REFRESH]) || (string) $current[self::K_LOCATION] !== $location) {
            $state['last_result'] = 'conflict';
            $state['last_error']  = __('LeadConnector changed its connection during the refresh; its newer tokens were kept.', 'gps-courses');
            self::save_state($state);
            return 'conflict';
        }
        $current[self::K_ACCESS]  = $new_access;
        $current[self::K_REFRESH] = $new_refresh;
        self::write_lc_options($current);

        $check = self::read_lc_options();
        if (!is_array($check) || !isset($check[self::K_REFRESH]) || !hash_equals($new_refresh, (string) $check[self::K_REFRESH])) {
            return self::fail($state, 'not_saved', __('The new tokens could not be saved in the LeadConnector settings.', 'gps-courses'), false);
        }

        $state['last_success']         = time();
        $state['last_result']          = 'refreshed';
        $state['last_error']           = '';
        $state['last_temporary']       = false;
        $state['consecutive_failures'] = 0;
        $state['refreshed_count']      = (int) $state['refreshed_count'] + 1;
        self::save_state($state);
        return 'refreshed';
    }

    /**
     * Save LeadConnector's option without its register_setting() sanitizer
     * (hooked on admin_init): in admin requests it would re-encrypt the
     * already-encrypted SMTP password and drop keys it does not list.
     */
    protected static function write_lc_options(array $opts) {
        global $wp_filter;
        $tag   = 'sanitize_option_' . LEAD_CONNECTOR_OPTION_NAME;
        $saved = isset($wp_filter[$tag]) ? $wp_filter[$tag] : null;
        unset($wp_filter[$tag]);
        try {
            update_option(LEAD_CONNECTOR_OPTION_NAME, $opts);
        } finally {
            if (null !== $saved) {
                $wp_filter[$tag] = $saved;
            }
        }
    }

    protected static function fail(array $state, $result, $message, $temporary) {
        $state['last_result']          = (string) $result;
        $state['last_error']           = self::clean($message);
        $state['consecutive_failures'] = (int) $state['consecutive_failures'] + 1;
        $state['last_temporary']       = (bool) $temporary;
        self::save_state($state);
        if ($temporary && !wp_next_scheduled(self::RETRY)) {
            wp_schedule_single_event(time() + self::RETRY_IN, self::RETRY);
        }
        return (string) $result;
    }

    /** Short message from GoHighLevel's error body (error_description / message / error). */
    protected static function error_message($body) {
        if (!is_array($body)) {
            return '';
        }
        $parts = [];
        foreach (['error', 'error_description', 'message', 'msg'] as $key) {
            if (!isset($body[$key])) {
                continue;
            }
            $v = $body[$key];
            if (is_array($v)) {
                $v = implode('; ', array_filter(array_map(function ($x) { return is_scalar($x) ? (string) $x : ''; }, $v)));
            }
            if (is_bool($v) || !is_scalar($v) || '' === (string) $v) {
                continue;
            }
            if (!in_array((string) $v, $parts, true)) {
                $parts[] = (string) $v;
            }
        }
        return self::clean(implode(' — ', $parts));
    }

    /** Plain, short, and with anything token-like masked. */
    protected static function clean($text) {
        $text = trim(wp_strip_all_tags((string) $text));
        $text = (string) preg_replace('/[A-Za-z0-9_\-\.\+\/=]{32,}/', '[…]', $text);
        return function_exists('mb_substr') ? mb_substr($text, 0, 200) : substr($text, 0, 200);
    }

    /* ============================================================
     * Admin
     * ============================================================ */

    /**
     * One line for the status cards, or null when there is nothing to say.
     *
     * @return array|null ['type' => ok|bad|info, 'text' => string]
     */
    public static function status_line() {
        try {
            $reason = self::unavailable_reason();
        } catch (\Throwable $e) {
            return null;
        }
        if ('off' === $reason) {
            return ['type' => 'info', 'text' => __('Keep-alive off.', 'gps-courses')];
        }
        if ('lc_inactive' === $reason) {
            return null;
        }
        if ('not_connected' === $reason) {
            return ['type' => 'info', 'text' => __('Keep-alive waiting: LeadConnector is not connected with OAuth.', 'gps-courses')];
        }
        if ('encryption' === $reason) {
            return ['type' => 'bad', 'text' => __('Keep-alive cannot run: LeadConnector encryption is not available.', 'gps-courses')];
        }
        $s = self::state();
        if ((int) $s['consecutive_failures'] > 0 && in_array($s['last_result'], ['failed', 'not_saved'], true)) {
            $why = '' !== $s['last_error'] ? $s['last_error'] : __('unknown error', 'gps-courses');
            if (!empty($s['last_temporary'])) {
                return ['type' => 'bad', 'text' => sprintf(__('Keep-alive failed: %s (temporary; retrying in an hour).', 'gps-courses'), $why)];
            }
            return ['type' => 'bad', 'text' => sprintf(__('Keep-alive failed: %s — reconnect LeadConnector.', 'gps-courses'), $why)];
        }
        if ((int) $s['last_success'] > 0) {
            return ['type' => 'ok', 'text' => sprintf(__('Kept alive: last refresh %s ago.', 'gps-courses'), human_time_diff((int) $s['last_success'], time()))];
        }
        return ['type' => 'info', 'text' => __('Keep-alive on: first refresh pending.', 'gps-courses')];
    }

    /** Settings and Refresh now, inside the Connections card of Settings › GoHighLevel. */
    public static function render_controls() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $s = self::settings();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
        $msg = isset($_GET['gps_lc_msg']) ? sanitize_key(wp_unslash($_GET['gps_lc_msg'])) : '';
        $map = [
            'saved'         => __('Keep-alive settings saved.', 'gps-courses'),
            'refreshed'     => __('LeadConnector tokens refreshed.', 'gps-courses'),
            'off'           => __('Keep-alive is off.', 'gps-courses'),
            'lc_inactive'   => __('The LeadConnector plugin is not active.', 'gps-courses'),
            'not_connected' => __('LeadConnector is not connected with OAuth: reconnect it in WP Admin › LeadConnector first.', 'gps-courses'),
            'encryption'    => __('LeadConnector encryption is not available.', 'gps-courses'),
            'locked'        => __('A refresh is already running; try again in a minute.', 'gps-courses'),
            'conflict'      => __('LeadConnector changed its connection meanwhile; its newer tokens were kept.', 'gps-courses'),
            'failed'        => __('The refresh failed (see the detail above).', 'gps-courses'),
            'not_saved'     => __('The refresh did not return usable tokens (see the detail above).', 'gps-courses'),
            'error'         => __('The refresh stopped with an error (see the PHP error log).', 'gps-courses'),
        ];
        ?>
        <div class="gps-ghl-lc">
            <?php if (isset($map[$msg])) : ?>
                <p class="gps-ghl-lc__msg" role="status"><?php echo esc_html($map[$msg]); ?></p>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-ghl-inline">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACT_SAVE); ?>">
                <?php wp_nonce_field(self::ACT_SAVE); ?>
                <label class="gps-ghl-inline-label"><input type="checkbox" name="enabled" value="1"<?php checked('yes' === $s['enabled']); ?>> <?php esc_html_e('Keep LeadConnector connected (refresh its token every 12 hours)', 'gps-courses'); ?></label>
                <label class="gps-ghl-inline-label" for="gps-lc-alerts"><?php esc_html_e('LeadConnector alerts', 'gps-courses'); ?>
                    <select id="gps-lc-alerts" name="alerts">
                        <option value="email"<?php selected('email', $s['alerts']); ?>><?php esc_html_e('Email + notice', 'gps-courses'); ?></option>
                        <option value="notice"<?php selected('notice', $s['alerts']); ?>><?php esc_html_e('Notice only', 'gps-courses'); ?></option>
                    </select>
                </label>
                <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-ghl-btn"><?php esc_html_e('Save', 'gps-courses'); ?></button>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-ghl-inline">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACT_NOW); ?>">
                <?php wp_nonce_field(self::ACT_NOW); ?>
                <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-ghl-btn"><?php esc_html_e('Refresh LeadConnector now', 'gps-courses'); ?></button>
            </form>
            <?php $st = self::state(); if (!empty($st['last_attempt'])) : // Technical detail of the last answer (never tokens) ?>
                <details class="gps-ghl-lc__detail">
                    <summary><?php esc_html_e('Technical detail of the last refresh', 'gps-courses'); ?></summary>
                    <ul>
                        <li><?php echo esc_html(sprintf(/* translators: %s: date and time */ __('Last attempt: %s', 'gps-courses'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $st['last_attempt']))); ?></li>
                        <li><?php echo esc_html(sprintf(/* translators: %s: HTTP status code */ __('HTTP status: %s', 'gps-courses'), '' !== (string) $st['last_http_code'] ? (string) $st['last_http_code'] : '—')); ?></li>
                        <li><?php echo esc_html(sprintf(/* translators: %s: userType value returned by GoHighLevel */ __('userType in the answer: %s', 'gps-courses'), '' !== (string) $st['last_user_type'] ? (string) $st['last_user_type'] : __('(not sent)', 'gps-courses'))); ?></li>
                        <li><?php echo esc_html(sprintf(/* translators: %s: comma-separated field names */ __('Fields in the answer: %s', 'gps-courses'), $st['last_body_keys'] ? implode(', ', (array) $st['last_body_keys']) : '—')); ?></li>
                        <li><?php echo esc_html(sprintf(/* translators: 1: successful refreshes, 2: failures in a row */ __('Refreshes: %1$d · failures in a row: %2$d', 'gps-courses'), (int) $st['refreshed_count'], (int) $st['consecutive_failures'])); ?></li>
                    </ul>
                </details>
            <?php endif; ?>
        </div>
        <?php
    }

    protected static function back($msg) {
        $url = class_exists(__NAMESPACE__ . '\\Settings') ? Settings::url('ghl') : admin_url('admin.php');
        wp_safe_redirect(add_query_arg('gps_lc_msg', $msg, $url));
        exit;
    }

    public static function handle_save() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'gps-courses'));
        }
        check_admin_referer(self::ACT_SAVE);
        $alerts = isset($_POST['alerts']) ? sanitize_key(wp_unslash($_POST['alerts'])) : 'email';
        update_option(self::SETTINGS, [
            'enabled' => !empty($_POST['enabled']) ? 'yes' : 'no',
            'alerts'  => 'notice' === $alerts ? 'notice' : 'email',
        ], false);
        self::back('saved');
    }

    public static function handle_refresh_now() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'gps-courses'));
        }
        check_admin_referer(self::ACT_NOW);
        self::back(self::maybe_refresh(true));
    }
}
