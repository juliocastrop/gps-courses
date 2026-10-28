<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Settings › GoHighLevel (admin.php?page=gps-settings&section=ghl) and the
 * "GoHighLevel course tag" box of the course editor.
 *
 * The screen: master switch and Test mode, the connections (Integrations_Health
 * results + Check now), what GPS sends (one switch per category), the
 * pipeline mapping (live pipelines and stages from GoHighLevel, cached), the
 * Activity list (last 50 jobs, Retry now / Retry all failed) and the inbound
 * webhook URL for opt-outs made in GoHighLevel. Saved with admin-post forms
 * into the option gps_ghl_settings (GHL_Sync::settings()).
 */
class GHL_Admin {

    const NONCE   = 'gps_ghl_admin';
    const SECTION = 'ghl';

    public static function init() {
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
        foreach (['save', 'retry', 'retry_failed'] as $a) {
            add_action('admin_post_gps_ghl_' . $a, [__CLASS__, 'handle_' . $a]);
        }
        add_action('add_meta_boxes_gps_event', [__CLASS__, 'add_meta_box']);
        add_action('save_post_gps_event', [__CLASS__, 'save_meta_box'], 20);
    }

    public static function url(array $args = []) {
        return add_query_arg($args, Settings::url(self::SECTION));
    }

    protected static function is_screen() {
        return is_admin() && isset($_GET['page'], $_GET['section'])
            && Settings::PAGE === sanitize_key(wp_unslash($_GET['page'])) && self::SECTION === sanitize_key(wp_unslash($_GET['section']));
    }

    public static function enqueue() {
        if (!self::is_screen()) {
            return;
        }
        $css = 'assets/css/admin-ghl.css';
        $js  = 'assets/js/admin-ghl.js';
        wp_enqueue_style('gps-admin-ghl', GPSC_URL . $css, ['gps-settings'], file_exists(GPSC_PATH . $css) ? (string) filemtime(GPSC_PATH . $css) : GPSC_VERSION);
        wp_enqueue_script('gps-admin-ghl', GPSC_URL . $js, [], file_exists(GPSC_PATH . $js) ? (string) filemtime(GPSC_PATH . $js) : GPSC_VERSION, true);
        wp_localize_script('gps-admin-ghl', 'gpsGhlAdmin', [
            'i18n' => [
                'copied'   => __('Copied', 'gps-courses'),
                'copyFail' => __('Select the address and copy it', 'gps-courses'),
            ],
        ]);
    }

    /* ============================================================
     * Screen
     * ============================================================ */

    protected static function notice() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
        $msg = isset($_GET['gps_ghl_msg']) ? sanitize_key(wp_unslash($_GET['gps_ghl_msg'])) : '';
        $map = [
            'saved'   => ['success', __('GoHighLevel settings saved.', 'gps-courses')],
            'retry'   => ['success', __('The update was queued again.', 'gps-courses')],
            'retried' => ['success', __('Failed updates were queued again.', 'gps-courses')],
            'none'    => ['info', __('Nothing to retry.', 'gps-courses')],
            'nightly_done'           => ['success', __('Nightly maintenance ran: see the result on its card and in Activity.', 'gps-courses')],
            'nightly_error'          => ['warning', __('Nightly maintenance ran with an error: see its card and Activity.', 'gps-courses')],
            'nightly_off'            => ['info', __('Nightly maintenance only runs while "Send to GoHighLevel" is on.', 'gps-courses')],
            'nightly_not_configured' => ['error', __('GPSC_GHL_TOKEN / GPSC_GHL_LOCATION_ID missing in wp-config.php.', 'gps-courses')],
            'nightly_busy'           => ['info', __('Nightly maintenance is already running. Try again in a few minutes.', 'gps-courses')],
        ];
        if (isset($map[$msg])) {
            echo '<div class="notice notice-' . esc_attr($map[$msg][0]) . ' inline gps-ghl-notice"><p>' . esc_html($map[$msg][1]) . '</p></div>';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
        if (isset($_GET['gps_ih_checked'])) {
            echo '<div class="notice notice-info inline gps-ghl-notice"><p>' . esc_html__('Connections checked just now.', 'gps-courses') . '</p></div>';
        }
    }

    public static function render_settings() {
        $s         = GHL_Sync::settings();
        $on        = 'yes' === $s['enabled'];
        $test      = 'yes' === $s['test_mode'];
        $ready     = GHL_Client::is_configured();
        $pipelines = $ready ? GHL_Client::pipelines() : null;
        self::notice();
        ?>
        <div class="gps-ghl">
            <header class="gps-ghl-head">
                <div class="gps-ghl-head__text">
                    <h2 class="gps-ghl-h1"><?php esc_html_e('GoHighLevel', 'gps-courses'); ?></h2>
                    <p><?php esc_html_e('What the site sends to the GPS Dental Training account in GoHighLevel, besides the WooCommerce sync.', 'gps-courses'); ?></p>
                </div>
                <div class="gps-ghl-head__switches">
                    <label class="gps-ghl-switch<?php echo $on ? ' is-on' : ''; ?>"><input type="checkbox" name="enabled" value="1" form="gps-ghl-form"<?php checked($on); ?>> <?php esc_html_e('Send to GoHighLevel', 'gps-courses'); ?></label>
                    <label class="gps-ghl-switch<?php echo $test ? ' is-test' : ''; ?>"><input type="checkbox" name="test_mode" value="1" form="gps-ghl-form"<?php checked($test); ?>> <?php esc_html_e('Test mode (test emails only)', 'gps-courses'); ?></label>
                </div>
            </header>
            <?php if (!$on) : ?>
                <p class="gps-ghl-banner"><?php esc_html_e('Sending is off: nothing is queued or sent to GoHighLevel. Tick "Send to GoHighLevel" and save to start.', 'gps-courses'); ?></p>
            <?php elseif ($test) : ?>
                <p class="gps-ghl-banner is-test"><?php
                    /* translators: %s: link to Settings › Test orders */
                    echo wp_kses(sprintf(__('Test mode: only contacts whose email matches %s (and test orders) are sent. Everyone else is left out.', 'gps-courses'), '<a href="' . esc_url(Settings::url('test-orders')) . '">' . esc_html__('the test order emails', 'gps-courses') . '</a>'), ['a' => ['href' => true]]);
                ?></p>
            <?php endif; ?>

            <?php self::render_connections($ready); ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="gps-ghl-form" class="gps-ghl-form">
                <input type="hidden" name="action" value="gps_ghl_save">
                <?php wp_nonce_field(self::NONCE . '_save'); ?>
                <div class="gps-ghl-row">
                    <?php self::render_sends($s); ?>
                    <?php self::render_pipeline($s, $pipelines, $ready); ?>
                </div>
                <?php self::render_webhook($s); ?>
                <?php if (class_exists(__NAMESPACE__ . '\\GHL_Nightly')) {
                    GHL_Nightly::render_card($s);
                } ?>
                <div class="gps-ghl-savebar"><button type="submit" class="gps-set-btn gps-set-btn--primary"><?php esc_html_e('Save changes', 'gps-courses'); ?></button></div>
            </form>
            <?php if (class_exists(__NAMESPACE__ . '\\GHL_Nightly')) {
                GHL_Nightly::render_run_form();
            } ?>

            <?php self::render_activity(); ?>
        </div>
        <?php
    }

    protected static function render_connections($ready) {
        $last   = class_exists(__NAMESPACE__ . '\\Integrations_Health') ? Integrations_Health::last() : ['checked_at' => '', 'checks' => []];
        $checks = $last['checks'];
        $items  = [
            'leadconnector' => [__('LeadConnector plugin', 'gps-courses'), __('OAuth connection of the LeadConnector plugin. Chat widget and the plugin’s own features.', 'gps-courses')],
            'webhooks'      => [__('WooCommerce → GHL webhooks', 'gps-courses'), __('Customers, orders and products. Test orders and test emails are held back.', 'gps-courses')],
            'ghl_api'       => [__('GPS direct sync', 'gps-courses'), __('Private Integration token (in wp-config.php) for this location. Does not expire.', 'gps-courses')],
        ];
        $pills = ['ok' => 'is-ok', 'down' => 'is-bad', 'unknown' => 'is-info'];
        ?>
        <section class="gps-set-card gps-ghl-card" aria-labelledby="gps-ghl-conn-h">
            <div class="gps-ghl-card__bar">
                <h2 id="gps-ghl-conn-h"><?php esc_html_e('Connections', 'gps-courses'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-ghl-inline">
                    <span class="gps-ghl-meta"><?php
                        echo '' !== $last['checked_at']
                            ? esc_html(sprintf(/* translators: %s: date and time */ __('Checked daily · last check %s', 'gps-courses'), date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($last['checked_at']))))
                            : esc_html__('Checked daily · not checked yet', 'gps-courses');
                    ?></span>
                    <?php if (class_exists(__NAMESPACE__ . '\\Integrations_Health')) : ?>
                        <input type="hidden" name="action" value="<?php echo esc_attr(Integrations_Health::ACTION); ?>">
                        <input type="hidden" name="gps_back" value="ghl">
                        <?php wp_nonce_field(Integrations_Health::ACTION); ?>
                        <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-ghl-btn"><?php esc_html_e('Check now', 'gps-courses'); ?></button>
                    <?php endif; ?>
                </form>
            </div>
            <div class="gps-ghl-conns">
                <?php foreach ($items as $key => $item) :
                    $c = isset($checks[$key]) ? $checks[$key] : null;
                    if ('ghl_api' === $key && !$ready) {
                        $pill = ['is-bad', __('Not set up', 'gps-courses')];
                        $detail = __('Add GPSC_GHL_TOKEN and GPSC_GHL_LOCATION_ID to wp-config.php.', 'gps-courses');
                    } elseif ($c) {
                        $st     = isset($c['status'], $pills[$c['status']]) ? $c['status'] : 'unknown';
                        $label  = ['ok' => __('Connected', 'gps-courses'), 'down' => __('Down', 'gps-courses'), 'unknown' => __('Unknown', 'gps-courses')][$st];
                        if ('webhooks' === $key && 'ok' === $st && class_exists(__NAMESPACE__ . '\\Integrations_Health')) {
                            $hooks = Integrations_Health::ghl_webhooks();
                            $label = is_array($hooks) ? sprintf(/* translators: %d: webhooks */ __('%d active', 'gps-courses'), count($hooks)) : $label;
                        }
                        $pill   = [$pills[$st], $label];
                        $detail = isset($c['detail']) && '' !== $c['detail'] && 'ok' !== $st ? $c['detail'] : $item[1];
                    } else {
                        $pill   = ['is-info', __('Not checked', 'gps-courses')];
                        $detail = $item[1];
                    } ?>
                    <div class="gps-ghl-conn">
                        <span class="gps-ghl-conn__top"><strong><?php echo esc_html($item[0]); ?></strong><span class="gps-ghl-pill <?php echo esc_attr($pill[0]); ?>"><?php echo esc_html($pill[1]); ?></span></span>
                        <span class="gps-ghl-conn__detail"><?php echo esc_html($detail); ?></span>
                        <?php $keepalive = 'leadconnector' === $key && class_exists(__NAMESPACE__ . '\\LC_Keepalive') ? LC_Keepalive::status_line() : null;
                        if ($keepalive) : ?>
                            <span class="gps-ghl-conn__detail gps-ghl-conn__keepalive is-<?php echo esc_attr($keepalive['type']); ?>"><?php echo esc_html($keepalive['text']); ?></span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if (class_exists(__NAMESPACE__ . '\\LC_Keepalive')) {
                LC_Keepalive::render_controls();
            } ?>
            <p class="gps-set-help"><?php esc_html_e('If a connection fails, the notification recipients get an email the same day, and again every 3 days until it is fixed. Failed sync updates count as a failed connection while sending is on.', 'gps-courses'); ?></p>
        </section>
        <?php
    }

    /** Category => [title, description]. */
    public static function categories() {
        return [
            'profile'    => [__('Profile & interests', 'gps-courses'), __('Name, phone, role, state, topics of interest; "notify me of new dates" and sold-out waitlists', 'gps-courses')],
            'purchases'  => [__('Purchases', 'gps-courses'), __('Course and edition bought, complimentary seats, refunds', 'gps-courses')],
            'attendance' => [__('Attendance, certificates & CE', 'gps-courses'), __('Check-in, certificate sent, CE credits total', 'gps-courses')],
            'reviews'    => [__('Course reviews', 'gps-courses'), __('Review requested (with the personal link for the email) and review received', 'gps-courses')],
            'carts'      => [__('Abandoned carts (GIA)', 'gps-courses'), __('Only with consent. GIA keeps sending the recovery email.', 'gps-courses')],
            'seminars'   => [__('Monthly Seminars', 'gps-courses'), __('Registration, sessions attended, waitlist', 'gps-courses')],
            'consent'    => [__('Consent, both ways', 'gps-courses'), __('Unsubscribe on the site sets Email DND in GHL; unsubscribe in GHL marks opt-out on the site (webhook below)', 'gps-courses')],
        ];
    }

    protected static function render_sends(array $s) {
        ?>
        <section class="gps-set-card gps-ghl-card gps-ghl-sends" aria-labelledby="gps-ghl-sends-h">
            <h2 id="gps-ghl-sends-h"><?php esc_html_e('What GPS sends', 'gps-courses'); ?></h2>
            <?php foreach (self::categories() as $key => $c) : ?>
                <label class="gps-ghl-check">
                    <input type="checkbox" name="cats[<?php echo esc_attr($key); ?>]" value="1"<?php checked(isset($s['cats'][$key]) && 'yes' === $s['cats'][$key]); ?>>
                    <span><strong><?php echo esc_html($c[0]); ?></strong><span class="gps-ghl-check__desc"><?php echo esc_html($c[1]); ?></span></span>
                </label>
            <?php endforeach; ?>
            <p class="gps-set-help"><?php
                esc_html_e('Every update finds the contact by email. Course tags use the "GoHighLevel course tag" of each course (course editor, side box).', 'gps-courses');
            ?></p>
        </section>
        <?php
    }

    /** Pipeline step => what happens on the site. */
    protected static function steps() {
        return [
            'registered' => __('Account created, no purchase yet', 'gps-courses'),
            'abandoned'  => __('Cart abandoned (with consent)', 'gps-courses'),
            'purchased'  => __('Course purchased (value = the seat’s price)', 'gps-courses'),
            'attended'   => __('Checked in at the course', 'gps-courses'),
            'review'     => __('Certificate sent (review requested)', 'gps-courses'),
        ];
    }

    protected static function render_pipeline(array $s, $pipelines, $ready) {
        $current = null;
        if (is_array($pipelines)) {
            foreach ($pipelines as $p) {
                if ($p['id'] === $s['pipeline_id']) {
                    $current = $p;
                }
            }
        }
        ?>
        <section class="gps-set-card gps-ghl-card gps-ghl-pipeline" aria-labelledby="gps-ghl-pipe-h">
            <div class="gps-ghl-card__bar">
                <h2 id="gps-ghl-pipe-h"><?php esc_html_e('Pipeline', 'gps-courses'); ?></h2>
                <?php if (is_array($pipelines) && $pipelines) : ?>
                    <label class="gps-ghl-inline-label" for="gps-ghl-pipeline"><?php esc_html_e('Pipeline', 'gps-courses'); ?>
                        <select id="gps-ghl-pipeline" name="pipeline_id" data-gps-ghl-pipeline data-pipelines="<?php echo esc_attr(wp_json_encode($pipelines)); ?>">
                            <?php if (!$current) : ?><option value="<?php echo esc_attr($s['pipeline_id']); ?>" selected><?php echo esc_html(sprintf(/* translators: %s: ID */ __('Unknown (%s)', 'gps-courses'), $s['pipeline_id'])); ?></option><?php endif; ?>
                            <?php foreach ($pipelines as $p) : ?>
                                <option value="<?php echo esc_attr($p['id']); ?>"<?php selected($p['id'], $s['pipeline_id']); ?>><?php echo esc_html($p['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php else : ?>
                    <input type="hidden" name="pipeline_id" value="<?php echo esc_attr($s['pipeline_id']); ?>">
                <?php endif; ?>
            </div>
            <?php if (!is_array($pipelines)) : ?>
                <p class="gps-ghl-banner"><?php echo esc_html($ready ? __('The pipelines could not be read from GoHighLevel right now; the saved stages are kept.', 'gps-courses') : __('Connect the direct sync (wp-config.php) to choose the pipeline and stages.', 'gps-courses')); ?></p>
            <?php endif; ?>
            <div class="gps-set-scroll">
                <table class="gps-set-table gps-ghl-table">
                    <thead><tr>
                        <th scope="col"><?php esc_html_e('When this happens on the site', 'gps-courses'); ?></th>
                        <th scope="col"><?php esc_html_e('Opportunity moves to', 'gps-courses'); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach (self::steps() as $key => $label) :
                        $sel = isset($s['stages'][$key]) ? (string) $s['stages'][$key] : ''; ?>
                        <tr>
                            <td><label for="gps-ghl-stage-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></td>
                            <td>
                                <?php if ($current) : ?>
                                    <select id="gps-ghl-stage-<?php echo esc_attr($key); ?>" name="stages[<?php echo esc_attr($key); ?>]" data-gps-ghl-stage>
                                        <option value=""<?php selected('', $sel); ?>><?php esc_html_e('— Do not move —', 'gps-courses'); ?></option>
                                        <?php foreach ($current['stages'] as $st) : ?>
                                            <option value="<?php echo esc_attr($st['id']); ?>"<?php selected($st['id'], $sel); ?>><?php echo esc_html($st['name']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else : ?>
                                    <input type="hidden" name="stages[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($sel); ?>">
                                    <code id="gps-ghl-stage-<?php echo esc_attr($key); ?>"><?php echo esc_html('' !== $sel ? $sel : '—'); ?></code>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="gps-set-help"><?php esc_html_e('One opportunity per contact and course edition. It only moves forward; a refund marks it lost. The account-created and abandoned-cart opportunity becomes the course opportunity at the first purchase.', 'gps-courses'); ?></p>
        </section>
        <?php
    }

    protected static function render_webhook(array $s) {
        $url = GHL_Sync::webhook_url();
        ?>
        <section class="gps-set-card gps-ghl-card" aria-labelledby="gps-ghl-hook-h">
            <h2 id="gps-ghl-hook-h"><?php esc_html_e('Opt-outs made in GoHighLevel', 'gps-courses'); ?></h2>
            <?php if ('' === $url) : ?>
                <p class="gps-set-help"><?php esc_html_e('Save once to create the private webhook address.', 'gps-courses'); ?></p>
            <?php else : ?>
                <div class="gps-ghl-copy">
                    <label class="screen-reader-text" for="gps-ghl-hook-url"><?php esc_html_e('Webhook address', 'gps-courses'); ?></label>
                    <input type="text" id="gps-ghl-hook-url" value="<?php echo esc_attr($url); ?>" readonly class="gps-set-mono" data-gps-ghl-copy-src>
                    <button type="button" class="gps-set-btn gps-set-btn--secondary gps-ghl-btn" data-gps-ghl-copy><?php esc_html_e('Copy', 'gps-courses'); ?></button>
                    <span class="gps-ghl-copy__status" role="status" aria-live="polite" data-gps-ghl-copy-status></span>
                </div>
                <ol class="gps-ghl-steps">
                    <li><?php esc_html_e('In GoHighLevel › Automation, create a workflow with the trigger "Contact DND" (DND turned on for Email) — add "Contact Unsubscribed" too if offered.', 'gps-courses'); ?></li>
                    <li><?php esc_html_e('Add the action "Webhook" (POST) to this address, with the custom data email = {{contact.email}} and dnd = true.', 'gps-courses'); ?></li>
                    <li><?php esc_html_e('Publish the workflow. The site then records the opt-out (no more topic emails or announcements) and does not send it back.', 'gps-courses'); ?></li>
                </ol>
                <label class="gps-ghl-check gps-ghl-check--plain"><input type="checkbox" name="new_secret" value="1"> <span><?php esc_html_e('Create a new address when saving (the old one stops working)', 'gps-courses'); ?></span></label>
            <?php endif; ?>
            <p class="gps-set-help"><?php esc_html_e('Only opt-outs are taken from GoHighLevel, and they are recorded even while sending is off. Consent is given on the site only. Without this workflow, the nightly DND check (Nightly maintenance, below) records them within a day.', 'gps-courses'); ?></p>
        </section>
        <?php
    }

    /** Event key => label for the Activity list. */
    public static function event_labels() {
        return [
            'account'            => __('Account created', 'gps-courses'),
            'profile'            => __('Topics updated', 'gps-courses'),
            'interest'           => __('Interest list', 'gps-courses'),
            'waitlist'           => __('Waitlist', 'gps-courses'),
            'full'               => __('Full sync', 'gps-courses'),
            'purchase'           => __('Course purchased', 'gps-courses'),
            'purchase_buyer'     => __('Course purchased (buyer)', 'gps-courses'),
            'refund'             => __('Refund / cancellation', 'gps-courses'),
            'checkin'            => __('Checked in', 'gps-courses'),
            'certificate'        => __('Certificate sent', 'gps-courses'),
            'review_request'     => __('Review requested', 'gps-courses'),
            'review'             => __('Review received', 'gps-courses'),
            'cart_abandoned'     => __('Cart abandoned', 'gps-courses'),
            'cart_closed'        => __('Cart completed', 'gps-courses'),
            'seminar_registered' => __('Monthly Seminars registration', 'gps-courses'),
            'seminar_session'    => __('Monthly Seminars session', 'gps-courses'),
            'seminar_waitlist'   => __('Monthly Seminars waitlist', 'gps-courses'),
            'consent'            => __('Consent', 'gps-courses'),
            'inbound_optout'     => __('From GoHighLevel', 'gps-courses'),
            'normalize'          => __('Tag cleanup', 'gps-courses'),
        ];
    }

    protected static function render_activity() {
        global $wpdb;
        $table    = GHL_Sync::table();
        $statuses = ['' => __('All', 'gps-courses'), 'queued' => __('Waiting', 'gps-courses'), 'sent' => __('Sent', 'gps-courses'), 'failed' => __('Failed', 'gps-courses'), 'skipped' => __('Skipped', 'gps-courses')];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filter only
        $status   = isset($_GET['gps_ghl_status']) ? sanitize_key(wp_unslash($_GET['gps_ghl_status'])) : '';
        $status   = isset($statuses[$status]) ? $status : '';
        $exists   = $wpdb->get_var("SHOW TABLES LIKE '$table'") === $table;
        $rows     = [];
        $counts   = ['queued' => 0, 'sent' => 0, 'failed' => 0];
        if ($exists) {
            $rows   = '' !== $status
                ? (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE status = %s ORDER BY id DESC LIMIT 50", $status))
                : (array) $wpdb->get_results("SELECT * FROM $table ORDER BY id DESC LIMIT 50");
            $counts = GHL_Sync::counts();
        }
        $labels = self::event_labels();
        $format = get_option('date_format') . ' ' . get_option('time_format');
        ?>
        <section class="gps-set-card gps-ghl-card gps-ghl-activity" aria-labelledby="gps-ghl-act-h">
            <div class="gps-ghl-card__bar">
                <h2 id="gps-ghl-act-h"><?php esc_html_e('Activity', 'gps-courses'); ?></h2>
                <div class="gps-ghl-counts">
                    <span class="gps-ghl-pill"><?php echo esc_html(sprintf(/* translators: %d: jobs */ __('Waiting · %d', 'gps-courses'), $counts['queued'])); ?></span>
                    <span class="gps-ghl-pill is-ok"><?php echo esc_html(sprintf(/* translators: %d: jobs */ __('Sent today · %d', 'gps-courses'), $counts['sent'])); ?></span>
                    <span class="gps-ghl-pill is-bad"><?php echo esc_html(sprintf(/* translators: %d: jobs */ __('Failed · %d', 'gps-courses'), $counts['failed'])); ?></span>
                </div>
            </div>
            <div class="gps-ghl-tools">
                <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="gps-ghl-inline">
                    <input type="hidden" name="page" value="<?php echo esc_attr(Settings::PAGE); ?>">
                    <input type="hidden" name="section" value="<?php echo esc_attr(self::SECTION); ?>">
                    <label for="gps-ghl-status" class="gps-ghl-inline-label"><?php esc_html_e('Status', 'gps-courses'); ?>
                        <select id="gps-ghl-status" name="gps_ghl_status">
                            <?php foreach ($statuses as $k => $l) : ?>
                                <option value="<?php echo esc_attr($k); ?>"<?php selected($k, $status); ?>><?php echo esc_html($l); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-ghl-btn"><?php esc_html_e('Filter', 'gps-courses'); ?></button>
                </form>
                <?php if ($counts['failed']) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-ghl-inline">
                        <input type="hidden" name="action" value="gps_ghl_retry_failed">
                        <?php wp_nonce_field(self::NONCE . '_retry_failed'); ?>
                        <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-ghl-btn"><?php esc_html_e('Retry all failed', 'gps-courses'); ?></button>
                    </form>
                <?php endif; ?>
            </div>
            <?php if (!$rows) : ?>
                <p class="gps-ghl-empty"><?php esc_html_e('Nothing sent yet.', 'gps-courses'); ?></p>
            <?php else : ?>
                <div class="gps-set-scroll" tabindex="0" role="region" aria-labelledby="gps-ghl-act-h">
                    <table class="gps-set-table gps-ghl-table gps-ghl-log">
                        <thead><tr>
                            <th scope="col"><?php esc_html_e('Time', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Contact', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Event', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Sent', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Status', 'gps-courses'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($rows as $r) : ?>
                            <tr>
                                <td class="gps-ghl-nowrap"><?php echo esc_html($r->created_at ? date_i18n($format, strtotime($r->created_at)) : ''); ?></td>
                                <td><?php echo esc_html($r->email); ?></td>
                                <td><?php
                                    echo esc_html(isset($labels[$r->event]) ? $labels[$r->event] : $r->event);
                                    if ('' !== (string) $r->subject && (!isset($labels[$r->event]) || $r->subject !== $labels[$r->event])) {
                                        echo ' · ' . esc_html($r->subject);
                                    }
                                ?></td>
                                <td class="gps-ghl-sent"><?php echo self::summary_html((string) $r->summary); // escaped inside ?></td>
                                <td><?php self::render_status($r); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <p class="gps-set-help"><?php esc_html_e('The last 50 updates. Temporary errors (rate limit, GoHighLevel down) are retried after 1, 5, 30 and 120 minutes; after 5 attempts the update is marked failed. Activity is kept for 60 days.', 'gps-courses'); ?></p>
        </section>
        <?php
    }

    /** Tags in <code>, the rest as text. */
    protected static function summary_html($summary) {
        if ('' === $summary) {
            return '<span class="gps-ghl-muted">—</span>';
        }
        $out = [];
        foreach (preg_split('/\s+(?=[+−]|·)/u', $summary) as $part) {
            $part = trim($part);
            if ('' === $part) {
                continue;
            }
            $out[] = preg_match('/^[+−]\S+$/u', $part) ? '<code>' . esc_html($part) . '</code>' : esc_html($part);
        }
        return implode(' ', $out);
    }

    protected static function render_status($r) {
        $status = (string) $r->status;
        $next   = $r->next_at ? strtotime($r->next_at) : 0;
        $now    = (int) current_time('timestamp');
        if ('sent' === $status) {
            echo '<span class="gps-ghl-st is-ok">' . esc_html__('Sent', 'gps-courses') . '</span>';
            return;
        }
        if ('skipped' === $status) {
            echo '<span class="gps-ghl-st">' . esc_html__('Skipped', 'gps-courses') . '</span>';
            return;
        }
        echo '<span class="gps-ghl-st-wrap">';
        if ('queued' === $status && (int) $r->attempts > 0) {
            $mins = $next > $now ? max(1, (int) ceil(($next - $now) / 60)) : 0;
            $why  = (int) $r->http_code ? sprintf('GHL %d', (int) $r->http_code) : __('no answer', 'gps-courses');
            echo '<span class="gps-ghl-st is-bad" title="' . esc_attr((string) $r->error) . '">'
                . esc_html($mins
                    ? sprintf(/* translators: 1: reason, 2: minutes */ _n('Failed (%1$s) · retry in %2$d min', 'Failed (%1$s) · retry in %2$d min', $mins, 'gps-courses'), $why, $mins)
                    : sprintf(/* translators: %s: reason */ __('Failed (%s) · retrying', 'gps-courses'), $why))
                . '</span>';
        } elseif ('queued' === $status) {
            echo '<span class="gps-ghl-st">' . esc_html__('Waiting', 'gps-courses') . '</span>';
        } else {
            $why = (int) $r->http_code ? sprintf('GHL %d', (int) $r->http_code) : '';
            echo '<span class="gps-ghl-st is-bad">' . esc_html('' !== $why ? sprintf(/* translators: %s: reason */ __('Failed (%s)', 'gps-courses'), $why) : __('Failed', 'gps-courses')) . '</span>';
            if ('' !== (string) $r->error) {
                echo '<span class="gps-ghl-err">' . esc_html((string) $r->error) . '</span>';
            }
        }
        // Nightly report rows (tag cleanup, opt-outs) are not jobs: no "Retry now"
        if (!GHL_Sync::is_job_event((string) $r->event)) {
            echo '</span>';
            return;
        }
        // A waiting job gets "Retry now" once it failed or its run is late (lost)
        if ('queued' === $status && 0 === (int) $r->attempts && (!$next || $next >= $now - GHL_Sync::STALE_MINUTES * MINUTE_IN_SECONDS)) {
            echo '</span>';
            return;
        }
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-ghl-inline">
            <input type="hidden" name="action" value="gps_ghl_retry">
            <input type="hidden" name="id" value="<?php echo (int) $r->id; ?>">
            <?php wp_nonce_field(self::NONCE . '_retry_' . (int) $r->id); ?>
            <button type="submit" class="gps-set-btn gps-set-btn--secondary gps-ghl-btn gps-ghl-btn--sm"><?php esc_html_e('Retry now', 'gps-courses'); ?><span class="screen-reader-text"> <?php echo esc_html($r->email); ?></span></button>
        </form>
        <?php
        echo '</span>';
    }

    /* ============================================================
     * Handlers
     * ============================================================ */

    protected static function check() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'gps-courses'), 403);
        }
    }

    protected static function back($msg) {
        wp_safe_redirect(self::url(['gps_ghl_msg' => $msg]));
        exit;
    }

    public static function handle_save() {
        self::check();
        check_admin_referer(self::NONCE . '_save');
        $old  = GHL_Sync::settings();
        $cats = isset($_POST['cats']) && is_array($_POST['cats']) ? wp_unslash($_POST['cats']) : [];
        $new  = [
            'enabled'     => !empty($_POST['enabled']) ? 'yes' : 'no',
            'test_mode'   => !empty($_POST['test_mode']) ? 'yes' : 'no',
            'cats'        => [],
            'pipeline_id' => isset($_POST['pipeline_id']) ? sanitize_text_field(wp_unslash($_POST['pipeline_id'])) : $old['pipeline_id'],
            'stages'      => [],
            'secret'      => (string) $old['secret'],
            'nightly_normalize' => !empty($_POST['nightly_normalize']) ? 'yes' : 'no',
            'nightly_dnd'       => !empty($_POST['nightly_dnd']) ? 'yes' : 'no',
        ];
        foreach (GHL_Sync::CATEGORIES as $cat) {
            $new['cats'][$cat] = !empty($cats[$cat]) ? 'yes' : 'no';
        }
        $posted = isset($_POST['stages']) && is_array($_POST['stages']) ? wp_unslash($_POST['stages']) : [];
        // Stages must belong to the chosen pipeline (when the list can be read)
        $valid = null;
        $pipelines = GHL_Client::is_configured() ? GHL_Client::pipelines() : null;
        if (is_array($pipelines)) {
            foreach ($pipelines as $p) {
                if ($p['id'] === $new['pipeline_id']) {
                    $valid = wp_list_pluck($p['stages'], 'id');
                }
            }
        }
        foreach (array_keys(GHL_Sync::STAGES) as $key) {
            $v = isset($posted[$key]) && is_scalar($posted[$key]) ? sanitize_text_field($posted[$key]) : (isset($old['stages'][$key]) ? $old['stages'][$key] : '');
            if (is_array($valid) && '' !== $v && !in_array($v, $valid, true)) {
                $v = ''; // pipeline changed without JavaScript: choose the stages again
            }
            $new['stages'][$key] = $v;
        }
        if ('' === $new['secret'] || !empty($_POST['new_secret'])) {
            $new['secret'] = wp_generate_password(40, false, false);
        }
        update_option(GHL_Sync::OPT, $new, false);
        self::back('saved');
    }

    public static function handle_retry() {
        self::check();
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        check_admin_referer(self::NONCE . '_retry_' . $id);
        self::back(GHL_Sync::retry($id) ? 'retry' : 'none');
    }

    public static function handle_retry_failed() {
        self::check();
        check_admin_referer(self::NONCE . '_retry_failed');
        self::back(GHL_Sync::retry_failed() ? 'retried' : 'none');
    }

    /* ============================================================
     * Course editor: GoHighLevel course tag
     * ============================================================ */

    public static function add_meta_box($post) {
        if (!$post instanceof \WP_Post || (class_exists(__NAMESPACE__ . '\\Editions') && Editions::of($post->ID))) {
            return; // editions use their course's tag
        }
        add_meta_box('gps_ghl_slug', __('GoHighLevel course tag', 'gps-courses'), [__CLASS__, 'render_meta_box'], 'gps_event', 'side', 'low');
    }

    public static function render_meta_box($post) {
        $saved   = (string) get_post_meta($post->ID, GHL_Sync::META_SLUG, true);
        $default = GHL_Sync::default_slug(GHL_Sync::plain_title($post->ID));
        $slug    = '' !== $saved ? $saved : $default;
        wp_nonce_field('gps_ghl_slug_box', 'gps_ghl_slug_nonce');
        echo '<input type="hidden" name="gps_ghl_box" value="1">';
        echo '<p><label for="gps-ghl-slug" class="screen-reader-text">' . esc_html__('Course tag', 'gps-courses') . '</label>';
        echo '<input type="text" id="gps-ghl-slug" name="gps_ghl_slug" value="' . esc_attr($saved) . '" placeholder="' . esc_attr($default) . '" class="widefat code" maxlength="60" spellcheck="false" aria-describedby="gps-ghl-slug-help"></p>';
        echo '<p class="description" id="gps-ghl-slug-help">' . esc_html(sprintf(
            /* translators: 1: tag, 2: tag, 3: tag */
            __('Tags in GoHighLevel: %1$s, %2$s, %3$s… Keep it the same across editions so filters keep working. Empty: from the title.', 'gps-courses'),
            'course:' . $slug, 'attended:' . $slug, 'edition:' . $slug . '-yyyy-mm'
        )) . '</p>';
    }

    public static function save_meta_box($post_id) {
        if (!isset($_POST['gps_ghl_box'], $_POST['gps_ghl_slug_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['gps_ghl_slug_nonce'])), 'gps_ghl_slug_box')
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
            || wp_is_post_revision($post_id)
            || !current_user_can('edit_post', $post_id)) {
            return;
        }
        $slug = isset($_POST['gps_ghl_slug']) ? substr(sanitize_title(wp_unslash($_POST['gps_ghl_slug'])), 0, 60) : '';
        if ('' === $slug) {
            // Empty: keep a stored tag from the title, so later title edits don't change the tag
            $slug = GHL_Sync::default_slug(GHL_Sync::plain_title($post_id));
        }
        if ('' !== $slug) {
            update_post_meta($post_id, GHL_Sync::META_SLUG, $slug);
        }
    }
}
