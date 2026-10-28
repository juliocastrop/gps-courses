<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * GoHighLevel nightly maintenance (part of the direct sync).
 *
 * Daily WP-Cron event gpsc_ghl_nightly (03:30 site time), only while
 * "Send to GoHighLevel" is on. Two jobs, each with its switch in
 * Settings › GoHighLevel › Nightly maintenance (both on by default):
 *
 *   a) Tag cleanup: legacy tags that old GHL workflows still add are
 *      replaced by the current ones (TAG_MAP, filter gpsc_ghl_tag_map): the
 *      new tag is added, the old one removed. Contacts are found with
 *      POST /contacts/search filters [{field: tags, operator: contains, value: <old>}]
 *      (verified: matches the exact tag, case-sensitive) and the tag is
 *      checked again on the contact. At most BATCH (300) contacts per run
 *      (filter gpsc_ghl_normalize_batch); the rest is done the next night.
 *      The tags of the GHL WooCommerce integration are never touched
 *      (PROTECTED_TAGS). Test mode: only test contacts, like the jobs.
 *
 *   b) DND check (GoHighLevel → site): contacts updated since the last
 *      successful check (watermark, 2 h overlap; first run 26 h) whose Email
 *      DND is active (dndSettings.Email.status = active) or whose DND is on
 *      for every channel (dnd = true) are recorded as opt-outs on the site
 *      with GHL_Sync::record_inbound_optout(), exactly like the inbound
 *      webhook (nothing is sent back). Opt-outs are always honoured.
 *
 * Each call takes from the sync's shared rate budget (GHL_Sync::rate_take);
 * a 429 waits for Retry-After (≤ 10 s) and tries again; a run stops after
 * TIME_BUDGET seconds. Results: Activity rows (event 'normalize' — one
 * summary per run — and 'inbound_optout' — one per opt-out), and the option
 * gps_ghl_nightly (last run, counts, errors, DND watermark) shown on the
 * card and in the "GoHighLevel direct sync" health line. "Run now" on the
 * card runs both jobs at once (admin-post, nonce, manage_options).
 */
class GHL_Nightly {

    const CRON           = 'gpsc_ghl_nightly';
    const ACTION         = 'gps_ghl_nightly_run';
    const OPT_STATE      = 'gps_ghl_nightly';
    const LOCK           = 'gpsc_ghl_nightly_lock';
    const BATCH          = 300;   // contacts normalized per run
    const PAGE_SIZE      = 100;   // contacts per search page
    const MAX_PAGES      = 30;    // search pages per filter and run
    const OVERLAP        = 7200;  // DND: seconds looked back before the watermark
    const FIRST_LOOKBACK = 93600; // DND: 26 h on the first run
    const TIME_BUDGET    = 150;   // seconds a run may take (filter gpsc_ghl_nightly_time_budget)

    /** Legacy tag => current tag (lower case, as GoHighLevel stores them). */
    const TAG_MAP = [
        'fb lead form paid'                          => 'source:facebook-lead-form',
        'monthly seminars'                           => 'interest:monthly-seminars',
        'prf-email-interested'                       => 'interest:prf',
        'prf intereted email 2'                      => 'interest:prf',
        'interacted_wit_ai_assistant'                => 'engagement:gia-chat',
        'immediate implants'                         => 'interest:immediate-implant',
        'immediate implant 2026'                     => 'interest:immediate-implant',
        'ig_requested_info'                          => 'source:instagram-dm',
        'pre-attendee-aaid2024'                      => 'event:aaid-2024-registered',
        'aaid 2024'                                  => 'event:aaid-2024',
        'aaid2024-qr-scanned'                        => 'event:aaid-2024-qr',
        'aaid2024-flyer-full-arch-qr-scanned'        => 'event:aaid-2024-qr',
        'aaid2024-flyer-monthly-seminars-qr-scanned' => 'event:aaid-2024-qr',
        'hinman 2025 leads on site'                  => 'event:hinman-2025',
        'augusta_feb_25_atendee'                     => 'event:augusta-2025-02',
    ];

    /** Tags of the GoHighLevel WooCommerce integration: never added or removed here. */
    const PROTECTED_TAGS = ['customer', 'new_user', 'abandoned_cart', 'subscriber', 'administrator'];

    /** @var callable seconds => void (tests replace it) */
    public static $sleep = 'sleep';

    /** @var int start of the current run (time()) */
    protected static $started = 0;

    public static function init() {
        add_action(self::CRON, [__CLASS__, 'run_cron']);
        add_action('init', [__CLASS__, 'schedule']);
        add_action('admin_post_' . self::ACTION, [__CLASS__, 'handle_run_now']);
    }

    /** Daily at 03:30 site time (scheduled once). */
    public static function schedule() {
        if (wp_next_scheduled(self::CRON)) {
            return;
        }
        $tz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
        try {
            $at = new \DateTime('today 03:30', $tz);
            if ($at->getTimestamp() <= time()) {
                $at->modify('+1 day');
            }
            $ts = $at->getTimestamp();
        } catch (\Exception $e) {
            $ts = time() + HOUR_IN_SECONDS;
        }
        wp_schedule_event($ts, 'daily', self::CRON);
    }

    /* ============================================================
     * Settings and state
     * ============================================================ */

    public static function job_on($job) {
        $s = GHL_Sync::settings();
        $k = 'nightly_' . $job;
        return isset($s[$k]) && 'yes' === $s[$k];
    }

    /** last_run (site time), last_ts, manual, normalized, optouts, checked, errors[], watermark (UTC timestamp). */
    public static function state() {
        $s = get_option(self::OPT_STATE, []);
        return array_merge([
            'last_run'   => '',
            'last_ts'    => 0,
            'manual'     => false,
            'normalized' => null,
            'optouts'    => null,
            'checked'    => 0,
            'more'       => false,
            'errors'     => [],
            'watermark'  => 0,
        ], is_array($s) ? $s : []);
    }

    /**
     * old => new, lower case; mappings that touch a protected tag, map a tag
     * to itself or are empty are dropped.
     */
    public static function tag_map() {
        $map = apply_filters('gpsc_ghl_tag_map', self::TAG_MAP);
        $out = [];
        foreach (is_array($map) ? $map : [] as $old => $new) {
            $old = strtolower(trim((string) $old));
            $new = strtolower(trim((string) $new));
            if ('' === $old || '' === $new || $old === $new || in_array($old, self::PROTECTED_TAGS, true) || in_array($new, self::PROTECTED_TAGS, true)) {
                continue;
            }
            $out[$old] = $new;
        }
        return $out;
    }

    /** "Nightly: last run …, normalized N, opt-outs N." ('' before the first run). */
    public static function status_text() {
        $st = self::state();
        if ('' === (string) $st['last_run']) {
            return '';
        }
        $when = date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($st['last_run']));
        $text = sprintf(
            /* translators: 1: date and time, 2: contacts, 3: opt-outs */
            __('Nightly: last run %1$s, normalized %2$s, opt-outs %3$s.', 'gps-courses'),
            $when,
            null === $st['normalized'] ? '—' : (string) (int) $st['normalized'],
            null === $st['optouts'] ? '—' : (string) (int) $st['optouts']
        );
        if (!empty($st['errors'])) {
            $text .= ' ' . sprintf(/* translators: %s: error */ __('Error: %s', 'gps-courses'), implode(' · ', array_map('strval', (array) $st['errors'])));
        }
        return $text;
    }

    /* ============================================================
     * Run
     * ============================================================ */

    public static function run_cron() {
        try {
            self::run(false);
        } catch (\Throwable $e) {
            error_log('GPS Courses: GoHighLevel nightly maintenance failed: ' . $e->getMessage());
        }
    }

    /**
     * Both jobs (those switched on).
     *
     * @param bool $manual "Run now"
     * @return array ran (bool), note ('off' | 'not_configured' | 'busy' | ''), normalize, dnd (job results or null)
     */
    public static function run($manual = false) {
        if (!GHL_Sync::enabled()) {
            return ['ran' => false, 'note' => 'off', 'normalize' => null, 'dnd' => null];
        }
        if (!GHL_Client::is_configured()) {
            return ['ran' => false, 'note' => 'not_configured', 'normalize' => null, 'dnd' => null];
        }
        if (get_transient(self::LOCK)) {
            return ['ran' => false, 'note' => 'busy', 'normalize' => null, 'dnd' => null];
        }
        set_transient(self::LOCK, 1, 15 * MINUTE_IN_SECONDS);
        self::$started = time();
        if (function_exists('set_time_limit')) {
            @set_time_limit(self::time_budget() + 60); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- may be disabled
        }

        $state = self::state();
        $norm  = null;
        $dnd   = null;
        try {
            if (self::job_on('normalize')) {
                $norm = self::normalize_tags();
            }
            if (self::job_on('dnd')) {
                $dnd = self::pull_dnd($state);
            }
        } finally {
            delete_transient(self::LOCK);
        }

        $errors = [];
        foreach ([$norm, $dnd] as $r) {
            if (is_array($r) && '' !== $r['error']) {
                $errors[] = $r['error'];
            }
        }
        $state = array_merge($state, [
            'last_run'   => current_time('mysql'),
            'last_ts'    => time(),
            'manual'     => (bool) $manual,
            'normalized' => is_array($norm) ? (int) $norm['count'] : null,
            'optouts'    => is_array($dnd) ? (int) $dnd['count'] : null,
            'checked'    => is_array($dnd) ? (int) $dnd['checked'] : 0,
            'more'       => is_array($norm) && !empty($norm['more']),
            'errors'     => $errors,
        ]);
        if (is_array($dnd) && !empty($dnd['watermark'])) {
            $state['watermark'] = (int) $dnd['watermark'];
        }
        update_option(self::OPT_STATE, $state, false);
        return ['ran' => true, 'note' => '', 'normalize' => $norm, 'dnd' => $dnd];
    }

    protected static function time_budget() {
        return max(20, (int) apply_filters('gpsc_ghl_nightly_time_budget', self::TIME_BUDGET));
    }

    protected static function over_budget() {
        return (time() - self::$started) >= self::time_budget();
    }

    protected static function pause($seconds) {
        call_user_func(self::$sleep, max(1, (int) $seconds));
    }

    /**
     * One API call within the shared rate budget; a 429 waits (Retry-After,
     * at most 10 s) and is tried again twice.
     */
    protected static function call($method, $path, $body = null) {
        $res = ['ok' => false, 'code' => 429, 'body' => [], 'error' => 'Rate limit', 'retry_after' => 0];
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $waits = 0;
            while (!GHL_Sync::rate_take(1)) {
                if (++$waits > 20 || self::over_budget()) {
                    return ['ok' => false, 'code' => 429, 'body' => [], 'error' => __('Request budget busy: stopped for this run', 'gps-courses'), 'retry_after' => 0];
                }
                self::pause(1);
            }
            $res = GHL_Client::request($method, $path, $body);
            if (429 !== (int) $res['code'] || $attempt >= 2 || self::over_budget()) {
                return $res;
            }
            self::pause(min(10, max(2, (int) $res['retry_after'])));
        }
        return $res;
    }

    /** POST /contacts/search (one page). @return array result + 'contacts' */
    protected static function search(array $filters, $page, array $sort = []) {
        $body = [
            'locationId' => GHL_Client::location_id(),
            'pageLimit'  => self::PAGE_SIZE,
            'page'       => (int) $page,
            'filters'    => $filters,
        ];
        if ($sort) {
            $body['sort'] = $sort;
        }
        $res = self::call('POST', '/contacts/search', $body);
        $res['contacts'] = $res['ok'] && isset($res['body']['contacts']) && is_array($res['body']['contacts'])
            ? array_values(array_filter($res['body']['contacts'], 'is_array'))
            : [];
        return $res;
    }

    /** Activity row for a run (contact column empty). */
    protected static function log_row($event, $subject, $summary, $status, $code = 0, $error = '') {
        global $wpdb;
        $now = current_time('mysql');
        $wpdb->insert(GHL_Sync::table(), [
            'created_at' => $now, 'updated_at' => $now, 'email' => '', 'event' => $event,
            'subject' => self::clip($subject, 191), 'args' => '{}', 'dedupe' => '',
            'summary' => self::clip($summary, 500), 'status' => $status, 'attempts' => 1,
            'http_code' => (int) $code, 'error' => self::clip($error, 255),
        ]);
    }

    protected static function clip($text, $max) {
        $text = (string) $text;
        return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
    }

    protected static function result($count = 0) {
        return ['ok' => true, 'count' => (int) $count, 'checked' => 0, 'error' => '', 'code' => 0, 'more' => false, 'watermark' => 0];
    }

    /* ============================================================
     * a) Tag cleanup
     * ============================================================ */

    /** @return array ok, count (contacts changed), checked, error, code, more */
    public static function normalize_tags() {
        $out   = self::result();
        $map   = self::tag_map();
        $limit = max(1, (int) apply_filters('gpsc_ghl_normalize_batch', self::BATCH));
        if (!$map) {
            return $out;
        }

        // 1. Contacts that have a legacy tag (read first: the pages stay stable)
        $queue = [];
        foreach (array_keys($map) as $old) {
            for ($page = 1; $page <= self::MAX_PAGES; $page++) {
                if (count($queue) >= $limit) {
                    $out['more'] = true;
                    break 2;
                }
                if (self::over_budget()) {
                    $out['more'] = true;
                    break 2;
                }
                $res = self::search([['field' => 'tags', 'operator' => 'contains', 'value' => $old]], $page);
                if (!$res['ok']) {
                    $out['ok']    = false;
                    $out['code']  = (int) $res['code'];
                    $out['error'] = sprintf(/* translators: %s: error */ __('Tag search: %s', 'gps-courses'), $res['error']);
                    break 2;
                }
                foreach ($res['contacts'] as $c) {
                    $id   = isset($c['id']) ? (string) $c['id'] : '';
                    $tags = GHL_Client::clean_tags(isset($c['tags']) && is_array($c['tags']) ? $c['tags'] : []);
                    if ('' === $id || isset($queue[$id]) || !in_array($old, $tags, true)) {
                        continue; // "contains" is checked again on the contact's own tags
                    }
                    if (count($queue) >= $limit) {
                        $out['more'] = true;
                        break 3;
                    }
                    $queue[$id] = ['email' => isset($c['email']) ? strtolower(trim((string) $c['email'])) : '', 'tags' => $tags];
                }
                if (count($res['contacts']) < self::PAGE_SIZE) {
                    break;
                }
            }
        }

        // 2. Add the new tags, then remove the old ones (a failed add keeps the old tag)
        $test_mode = GHL_Sync::test_mode();
        $added     = [];
        $removed   = [];
        $skipped   = 0;
        foreach ($queue as $id => $c) {
            if (self::over_budget()) {
                $out['more'] = true;
                break;
            }
            $out['checked']++;
            if (GHL_Guard::is_test_email($c['email']) !== $test_mode) {
                $skipped++;
                continue; // same rule as the jobs: test contacts held back, or only them in Test mode
            }
            $old_tags = array_values(array_intersect($c['tags'], array_keys($map)));
            if (!$old_tags) {
                continue;
            }
            $new_tags = [];
            foreach ($old_tags as $t) {
                $new_tags[$map[$t]] = $map[$t];
            }
            $to_add = array_values(array_diff(array_values($new_tags), $c['tags']));
            if ($to_add) {
                $res = self::call('POST', '/contacts/' . rawurlencode($id) . '/tags', ['tags' => $to_add]);
                if (!$res['ok']) {
                    $out['ok']    = false;
                    $out['code']  = (int) $res['code'];
                    $out['error'] = sprintf(/* translators: %s: error */ __('Adding tags: %s', 'gps-courses'), $res['error']);
                    if (GHL_Client::is_temporary($res)) {
                        $out['more'] = true;
                        break; // rate limit / GHL down: the rest waits for the next run
                    }
                    continue;
                }
            }
            $res = self::call('DELETE', '/contacts/' . rawurlencode($id) . '/tags', ['tags' => $old_tags]);
            if (!$res['ok']) {
                $out['ok']    = false;
                $out['code']  = (int) $res['code'];
                $out['error'] = sprintf(/* translators: %s: error */ __('Removing tags: %s', 'gps-courses'), $res['error']);
                if (GHL_Client::is_temporary($res)) {
                    $out['more'] = true;
                    break;
                }
                continue;
            }
            $out['count']++;
            foreach ($to_add as $t) {
                $added[$t] = isset($added[$t]) ? $added[$t] + 1 : 1;
            }
            foreach ($old_tags as $t) {
                $removed[$t] = isset($removed[$t]) ? $removed[$t] + 1 : 1;
            }
        }

        if ($out['count'] || '' !== $out['error']) {
            $parts = [sprintf(_n('%d contact', '%d contacts', $out['count'], 'gps-courses'), $out['count'])];
            foreach ($added as $t => $n) {
                $parts[] = '+' . $t . ($n > 1 ? '×' . $n : '');
            }
            foreach ($removed as $t => $n) {
                $parts[] = '−' . str_replace(' ', "\u{00A0}", $t) . ($n > 1 ? '×' . $n : '');
            }
            if ($skipped) {
                $parts[] = '· ' . sprintf(_n('%d test contact skipped', '%d test contacts skipped', $skipped, 'gps-courses'), $skipped);
            }
            if ($out['more']) {
                $parts[] = '· ' . __('more next run', 'gps-courses');
            }
            self::log_row('normalize', __('Nightly tag cleanup', 'gps-courses'), implode(' ', $parts), '' === $out['error'] ? 'sent' : 'failed', $out['code'], $out['error']);
        }
        return $out;
    }

    /* ============================================================
     * b) DND check (GoHighLevel → site)
     * ============================================================ */

    /** Email DND on, or DND on for every channel. */
    public static function is_opted_out(array $c) {
        if (isset($c['dnd']) && true === filter_var($c['dnd'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)) {
            return true;
        }
        return isset($c['dndSettings']['Email']['status']) && in_array(strtolower((string) $c['dndSettings']['Email']['status']), ['active', 'permanent'], true);
    }

    /**
     * @param array $state self::state() (watermark)
     * @return array ok, count (opt-outs recorded), checked (opted-out contacts seen), error, code, watermark (new, 0: keep)
     */
    public static function pull_dnd(array $state) {
        $out   = self::result();
        $now   = time();
        $since = !empty($state['watermark']) ? (int) $state['watermark'] - self::OVERLAP : $now - self::FIRST_LOOKBACK;
        $range = ['field' => 'dateUpdated', 'operator' => 'range', 'value' => [
            'gte' => gmdate('Y-m-d\TH:i:s\Z', $since),
            'lte' => gmdate('Y-m-d\TH:i:s\Z', $now + 300),
        ]];
        $sets = [
            [['field' => 'dndSettings.Email.status', 'operator' => 'eq', 'value' => 'active'], $range],
            [['field' => 'dndSettings.Email.status', 'operator' => 'eq', 'value' => 'permanent'], $range],
            [['field' => 'dnd', 'operator' => 'eq', 'value' => true], $range],
        ];
        $emails   = [];
        $complete = true;
        foreach ($sets as $filters) {
            for ($page = 1; ; $page++) {
                if ($page > self::MAX_PAGES || self::over_budget()) {
                    $complete = false;
                    break;
                }
                $res = self::search($filters, $page);
                if (!$res['ok']) {
                    $out['ok']    = false;
                    $out['code']  = (int) $res['code'];
                    $out['error'] = sprintf(/* translators: %s: error */ __('DND search: %s', 'gps-courses'), $res['error']);
                    $complete     = false;
                    break 2;
                }
                foreach ($res['contacts'] as $c) {
                    $email = isset($c['email']) ? strtolower(trim((string) $c['email'])) : '';
                    if ('' === $email || isset($emails[$email]) || !is_email($email)) {
                        continue;
                    }
                    if (!array_key_exists('dndSettings', $c) && empty($c['dnd']) && !empty($c['id'])) {
                        // The search answer lacks the DND settings: read the contact
                        $one = self::call('GET', '/contacts/' . rawurlencode((string) $c['id']));
                        $c   = $one['ok'] && isset($one['body']['contact']) && is_array($one['body']['contact']) ? $one['body']['contact'] : $c;
                    }
                    if (self::is_opted_out($c)) {
                        $emails[$email] = true; // the filter is checked again on the contact
                    }
                }
                if (count($res['contacts']) < self::PAGE_SIZE) {
                    break;
                }
            }
        }

        $out['checked'] = count($emails);
        foreach (array_keys($emails) as $email) {
            if (GHL_Sync::record_inbound_optout($email, __('Unsubscribed in GoHighLevel (nightly check)', 'gps-courses'))) {
                $out['count']++;
            }
        }
        if ('' !== $out['error']) {
            self::log_row('inbound_optout', __('Nightly DND check', 'gps-courses'), sprintf(_n('%d opt-out recorded before the error', '%d opt-outs recorded before the error', $out['count'], 'gps-courses'), $out['count']), 'failed', $out['code'], $out['error']);
        }
        if ($complete) {
            $out['watermark'] = $now; // the next run looks back from here (minus the overlap)
        }
        return $out;
    }

    /* ============================================================
     * Admin: card in Settings › GoHighLevel, Run now
     * ============================================================ */

    /** Card inside the settings form (switches) + Run now (button of the separate form printed by render_run_form()). */
    public static function render_card(array $s) {
        $st  = self::state();
        $map = self::tag_map();
        ?>
        <section class="gps-set-card gps-ghl-card" aria-labelledby="gps-ghl-nightly-h">
            <div class="gps-ghl-card__bar">
                <h2 id="gps-ghl-nightly-h"><?php esc_html_e('Nightly maintenance', 'gps-courses'); ?></h2>
                <span class="gps-ghl-inline">
                    <span class="gps-ghl-meta"><?php echo esc_html('' !== self::status_text() ? self::status_text() : __('Runs every night at 03:30 while sending is on · not run yet', 'gps-courses')); ?></span>
                    <button type="submit" form="gps-ghl-nightly-run" class="gps-set-btn gps-set-btn--secondary gps-ghl-btn"><?php esc_html_e('Run now', 'gps-courses'); ?></button>
                </span>
            </div>
            <label class="gps-ghl-check">
                <input type="checkbox" name="nightly_normalize" value="1"<?php checked(isset($s['nightly_normalize']) && 'yes' === $s['nightly_normalize']); ?>>
                <span><strong><?php esc_html_e('Clean up legacy tags', 'gps-courses'); ?></strong><span class="gps-ghl-check__desc"><?php
                    echo esc_html(sprintf(
                        /* translators: 1: number of legacy tags, 2: contacts per night */
                        __('Replaces %1$d old tags that GHL workflows still add with the current ones (e.g. "monthly seminars" → interest:monthly-seminars), up to %2$d contacts a night. WooCommerce integration tags are never touched.', 'gps-courses'),
                        count($map),
                        (int) apply_filters('gpsc_ghl_normalize_batch', self::BATCH)
                    ));
                ?></span></span>
            </label>
            <label class="gps-ghl-check">
                <input type="checkbox" name="nightly_dnd" value="1"<?php checked(isset($s['nightly_dnd']) && 'yes' === $s['nightly_dnd']); ?>>
                <span><strong><?php esc_html_e('Take opt-outs from GoHighLevel', 'gps-courses'); ?></strong><span class="gps-ghl-check__desc"><?php esc_html_e('Contacts with Email DND (or all DND) on in GoHighLevel, updated since the last check, are marked unsubscribed on the site. Nothing is sent back. No GHL workflow needed.', 'gps-courses'); ?></span></span>
            </label>
            <?php if (!empty($st['more'])) : ?>
                <p class="gps-set-help"><?php esc_html_e('More contacts with legacy tags are left: the next run continues.', 'gps-courses'); ?></p>
            <?php endif; ?>
        </section>
        <?php
    }

    /** The Run now form (outside the settings form; its button lives in the card). */
    public static function render_run_form() {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="gps-ghl-nightly-run" hidden>
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <?php wp_nonce_field(self::ACTION); ?>
        </form>
        <?php
    }

    public static function handle_run_now() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'gps-courses'), 403);
        }
        check_admin_referer(self::ACTION);
        $res = self::run(true);
        $msg = $res['ran'] ? (empty(self::state()['errors']) ? 'nightly_done' : 'nightly_error') : 'nightly_' . $res['note'];
        wp_safe_redirect(GHL_Admin::url(['gps_ghl_msg' => $msg]));
        exit;
    }
}
