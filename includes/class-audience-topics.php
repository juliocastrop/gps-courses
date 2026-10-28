<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Audience topics and roles: the single list behind the registration form,
 * Account details, the topic sign-up, the dashboard's course suggestions,
 * Reports › Audience and course announcements.
 *
 * Options (ordered lists, edited in Settings › Topics and roles):
 *   gps_audience_topics  {id, name, page_id, tags, words, seminars, show_register,
 *                         show_account, show_reports, fcrm_tag, ghl_tag, status, merged_into}
 *   gps_audience_roles   {id, name, dentist, fcrm_tag, ghl_tag, status, merged_into, order}
 * IDs are stable slugs: renaming keeps everyone who picked a topic. Merging
 * archives the topic and points it (merged_into) at the one that replaces it.
 *
 * People store IDs (user meta gps_topics, gps_role). The old label meta
 * (gps_interests, gps_profession) is still written on every save so older
 * readers keep working; a one-time migration fills the ID meta from it.
 *
 * A course belongs to a topic by hand (post meta _gps_audience_topics on the
 * course) or automatically: a gps_event_tag slug in the topic's tags, a word
 * at the start of a word in the title or tagline, or, for monthly seminars,
 * the topic's "seminars" flag.
 *
 * Whenever a person's topics, role or consent change, FluentCRM tags are
 * synced (only when FluentCRM is active; a contact is only created with
 * marketing consent) and gps_audience_contact_changed fires, so a later
 * GoHighLevel connector can hook in.
 */
class Audience_Topics {

    const OPT_TOPICS   = 'gps_audience_topics';
    const OPT_ROLES    = 'gps_audience_roles';
    const OPT_MIGRATED = 'gps_audience_migrated';
    const OPT_GEN      = 'gps_audience_gen';
    const OPT_RESYNC   = 'gps_audience_resync';   // CRM re-sync queue after a merge
    const CRON_RESYNC  = 'gpsc_audience_resync';

    /** Bump to run the profile migration again (it only fills what is missing). */
    const MIGRATION = 1;

    const META_TOPICS = 'gps_topics';
    const META_ROLE   = 'gps_role';
    const META_COURSE = '_gps_audience_topics';

    /** Legacy label meta, kept in sync. */
    const META_INTERESTS  = 'gps_interests';
    const META_PROFESSION = 'gps_profession';
    const META_CONSENT    = 'gps_marketing_consent';
    /** Date the person turned announcements off (Account details or unsubscribe link): opt-out wins. */
    const META_OPTOUT     = 'gps_marketing_optout';

    /** 'yes' (default): account holders and past buyers can be announced to unless they opt out. */
    const OPT_ASSUME      = 'gps_audience_assume_customers';

    /** @var array|null per request */
    protected static $topics = null;
    protected static $roles  = null;
    protected static $course_memo = [];

    public static function init() {
        add_action('init', [__CLASS__, 'maybe_migrate'], 30);
        add_action(self::CRON_RESYNC, [__CLASS__, 'run_resync']);
        // Once a day: make sure the audience tables and their columns exist (cheap SHOW queries)
        add_action('admin_init', [__CLASS__, 'daily_schema_check']);
        // A course's topics may change with its tags, title or tagline
        add_action('save_post_gps_event', [__CLASS__, 'bump'], 40);
        add_action('set_object_terms', [__CLASS__, 'on_set_terms'], 10, 4);
    }

    /* ============================================================
     * Cache generation (Audience report, course index)
     * ============================================================ */

    public static function gen() {
        return max(1, (int) get_option(self::OPT_GEN, 1));
    }

    public static function daily_schema_check() {
        if (get_transient('gpsc_aud_schema_checked') || !class_exists(__NAMESPACE__ . '\\Activator')) {
            return;
        }
        set_transient('gpsc_aud_schema_checked', 1, DAY_IN_SECONDS);
        Activator::migrate_audience_tables();
    }

    /** Are account holders and past buyers treated as consenting unless they opt out (US opt-out model)? */
    public static function assume_customers() {
        return 'no' !== get_option(self::OPT_ASSUME, 'yes');
    }

    /** Did the person explicitly turn announcements off? */
    public static function has_optout($user_id) {
        return '' !== (string) get_user_meta((int) $user_id, self::META_OPTOUT, true);
    }

    /**
     * May the person receive announcements, as the Account details box shows
     * it: explicit consent, or (opt-out model) an account without an opt-out.
     */
    public static function announcements_on($user_id) {
        $user = get_userdata((int) $user_id);
        if ($user && class_exists(__NAMESPACE__ . '\\Audience_Signup') && Audience_Signup::is_unsubscribed($user->user_email)) {
            return false; // the one-click unsubscribe mark wins
        }
        return self::has_consent($user_id) || (self::assume_customers() && !self::has_optout($user_id));
    }

    /** A confirmed topic sign-up: the account with this email (if any) is no longer opted out. */
    public static function clear_optout_for_email($email) {
        $user = get_user_by('email', strtolower(trim((string) $email)));
        if ($user && self::has_optout($user->ID)) {
            delete_user_meta($user->ID, self::META_OPTOUT);
            self::bump();
        }
    }

    /** Something people or courses depend on changed: rebuild the cached aggregates. */
    public static function bump() {
        self::$course_memo = [];
        update_option(self::OPT_GEN, self::gen() + 1, false);
    }

    public static function on_set_terms($object_id, $terms, $tt_ids, $taxonomy) {
        if ('gps_event_tag' === $taxonomy) {
            self::bump();
        }
    }

    /* ============================================================
     * Topics and roles (options)
     * ============================================================ */

    protected static function topic_defaults($id) {
        return [
            'id'            => $id,
            'name'          => '',
            'page_id'       => 0,
            'page_key'      => '',      // Topic_Pages key: the page is found again when created later
            'tags'          => [],
            'words'         => [],
            'seminars'      => false,
            'show_register' => true,
            'show_account'  => true,
            'show_reports'  => true,
            'fcrm_tag'      => 'topic:' . $id,
            'ghl_tag'       => 'topic:' . $id,
            'status'        => 'active',
            'merged_into'   => '',
        ];
    }

    protected static function role_defaults($id) {
        return [
            'id'          => $id,
            'name'        => '',
            'dentist'     => false,
            'fcrm_tag'    => 'role:' . $id,
            'ghl_tag'     => 'role:' . $id,
            'status'      => 'active',
            'merged_into' => '',
            'order'       => 0,
        ];
    }

    /** Every topic (active and archived), in order, keyed by ID. */
    public static function topics() {
        if (null !== self::$topics) {
            return self::$topics;
        }
        $raw = get_option(self::OPT_TOPICS, null);
        if (null === $raw) {
            // First load only: an existing option is never overwritten, even unreadable
            $raw = self::seed_topics();
            add_option(self::OPT_TOPICS, $raw, '', 'no');
        }
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $t) {
            if (!is_array($t) || empty($t['id'])) {
                continue;
            }
            $id = sanitize_key($t['id']);
            $out[$id] = array_merge(self::topic_defaults($id), $t, ['id' => $id]);
            foreach (['tags', 'words'] as $k) {
                $out[$id][$k] = array_values(array_filter(array_map('strval', (array) $out[$id][$k]), 'strlen'));
            }
            $out[$id]['page_id']  = (int) $out[$id]['page_id'];
            $out[$id]['page_key'] = sanitize_key((string) $out[$id]['page_key']);
            if ('' !== $out[$id]['page_key'] && (!$out[$id]['page_id'] || 'page' !== get_post_type($out[$id]['page_id']))
                && class_exists(__NAMESPACE__ . '\\Topic_Pages')) {
                // The topic page did not exist when the topic was saved (or was replaced)
                $out[$id]['page_id'] = (int) Topic_Pages::any_page_id($out[$id]['page_key']);
            }
            foreach (['seminars', 'show_register', 'show_account', 'show_reports'] as $k) {
                $out[$id][$k] = (bool) $out[$id][$k];
            }
        }
        return self::$topics = $out;
    }

    /** Every role (active and archived), in order, keyed by ID. */
    public static function roles() {
        if (null !== self::$roles) {
            return self::$roles;
        }
        $raw = get_option(self::OPT_ROLES, null);
        if (null === $raw) {
            $raw = self::seed_roles();
            add_option(self::OPT_ROLES, $raw, '', 'no');
        }
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $i => $r) {
            if (!is_array($r) || empty($r['id'])) {
                continue;
            }
            $id = sanitize_key($r['id']);
            $out[$id] = array_merge(self::role_defaults($id), $r, ['id' => $id, 'order' => (int) $i]);
            $out[$id]['dentist'] = (bool) $out[$id]['dentist'];
        }
        return self::$roles = $out;
    }

    /** Save the topic list (order as given). $bump = false: the caller bumps once at the end. */
    public static function save_topics(array $topics, $bump = true) {
        $list = [];
        foreach ($topics as $t) {
            if (!empty($t['id'])) {
                $list[] = $t;
            }
        }
        update_option(self::OPT_TOPICS, $list, false);
        self::$topics = null;
        if ($bump) {
            self::bump();
        }
    }

    public static function save_roles(array $roles, $bump = true) {
        $list = [];
        foreach (array_values($roles) as $i => $r) {
            if (!empty($r['id'])) {
                $r['order'] = $i;
                $list[] = $r;
            }
        }
        update_option(self::OPT_ROLES, $list, false);
        self::$roles = null;
        if ($bump) {
            self::bump();
        }
    }

    /** First load: the 10 interests and 6 roles the registration form always had. */
    protected static function seed_topics() {
        $page = function ($key) {
            return class_exists(__NAMESPACE__ . '\\Topic_Pages') ? (int) Topic_Pages::any_page_id($key) : 0;
        };
        $words = Account_Dashboard::INTEREST_KEYWORDS;
        $seed = [
            ['treatment-planning', 'Complex Treatment Planning', 'dental-study-club', [], true],
            ['literature-review', 'Literature Review', 'dental-study-club', [], true],
            ['site-development', 'Site development and Site preservation', 'prf-course', ['prf-course'], false],
            ['implant-placement', 'Implant placement', 'dental-implant-courses', ['dental-implant-courses'], false],
            ['guided-surgery', 'Guided surgery', 'digital-dentistry-ce', [], false],
            ['digital-workflows', 'Digital workflows', 'digital-dentistry-ce', ['digital-dentistry-ce'], false],
            ['full-arch-zirconia', 'Full Arch zirconia prosthesis design', 'pink-esthetics-zirconia', ['pink-esthetics-zirconia'], false],
            ['all-on-x', 'All-on-X digital protocols', '', [], false],
            ['esthetic-zone', 'Implant restorations in the esthetic zone', 'pink-esthetics-zirconia', [], false],
            ['other', 'Other', '', [], false],
        ];
        $out = [];
        foreach ($seed as $s) {
            $t = self::topic_defaults($s[0]);
            $t['name']     = $s[1];
            $t['page_id']  = '' !== $s[2] ? $page($s[2]) : 0;
            $t['page_key'] = $s[2];
            $t['tags']     = $s[3];
            $t['words']    = isset($words[$s[1]]) ? $words[$s[1]] : [];
            $t['seminars'] = $s[4];
            if ('other' === $s[0]) {
                $t['show_reports'] = false; // forms only: no course belongs to it
            }
            $out[] = $t;
        }
        return $out;
    }

    protected static function seed_roles() {
        $seed = [
            ['surgical-restorative-dentist', 'Surgical and Restorative Dentist', true],
            ['surgical-dentist', 'Surgical Dentist', true],
            ['restorative-dentist', 'Restorative Dentist', true],
            ['dental-assistant', 'Dental Assistant', false],
            ['dental-technician', 'Dental Technician', false],
            ['office-manager', 'Office Manager', false],
        ];
        $out = [];
        foreach ($seed as $i => $s) {
            $r = self::role_defaults($s[0]);
            $r['name']    = $s[1];
            $r['dentist'] = $s[2];
            $r['order']   = $i;
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Active topics shown in a context, keyed by ID.
     *
     * @param string $context register | account | reports | any
     */
    public static function active($context = 'any') {
        $out = [];
        foreach (self::topics() as $id => $t) {
            if ('active' !== $t['status']) {
                continue;
            }
            if ('any' !== $context && empty($t['show_' . $context])) {
                continue;
            }
            $out[$id] = $t;
        }
        return $out;
    }

    /** [id => name] of the active topics shown in a context. */
    public static function names($context = 'any') {
        return wp_list_pluck(self::active($context), 'name');
    }

    /** Active roles, keyed by ID. */
    public static function active_roles() {
        return array_filter(self::roles(), function ($r) { return 'active' === $r['status']; });
    }

    public static function role_names() {
        return wp_list_pluck(self::active_roles(), 'name');
    }

    public static function topic($id) {
        $all = self::topics();
        return isset($all[$id]) ? $all[$id] : null;
    }

    public static function role($id) {
        $all = self::roles();
        return isset($all[$id]) ? $all[$id] : null;
    }

    /** A topic ID after following merges ('' when unknown). */
    public static function resolve_topic($id) {
        $all  = self::topics();
        $id   = sanitize_key((string) $id);
        $seen = [];
        while (isset($all[$id]) && '' !== $all[$id]['merged_into'] && !isset($seen[$id])) {
            $seen[$id] = true;
            $id = $all[$id]['merged_into'];
        }
        return isset($all[$id]) ? $id : '';
    }

    public static function resolve_role($id) {
        $all  = self::roles();
        $id   = sanitize_key((string) $id);
        $seen = [];
        while (isset($all[$id]) && '' !== $all[$id]['merged_into'] && !isset($seen[$id])) {
            $seen[$id] = true;
            $id = $all[$id]['merged_into'];
        }
        return isset($all[$id]) ? $id : '';
    }

    public static function topic_name($id) {
        $t = self::topic(self::resolve_topic($id));
        return $t ? $t['name'] : '';
    }

    public static function role_name($id) {
        $r = self::role(self::resolve_role($id));
        return $r ? $r['name'] : '';
    }

    public static function is_dentist_role($id) {
        $r = self::role(self::resolve_role($id));
        return $r && $r['dentist'];
    }

    /**
     * Topic IDs from posted values: IDs or legacy labels (case-insensitive),
     * merges followed, duplicates dropped.
     *
     * @param array      $values
     * @param array|null $allowed IDs accepted (null = any known topic)
     * @return string[]
     */
    public static function topic_ids_from(array $values, $allowed = null) {
        $by_name = [];
        foreach (self::topics() as $id => $t) {
            $by_name[strtolower(trim($t['name']))] = $id;
        }
        $out = [];
        foreach ($values as $v) {
            if (!is_scalar($v)) {
                continue;
            }
            $v  = trim(sanitize_text_field((string) $v));
            $id = self::resolve_topic(sanitize_key($v));
            if ('' === $id && isset($by_name[strtolower($v)])) {
                $id = self::resolve_topic($by_name[strtolower($v)]);
            }
            if ('' !== $id && (null === $allowed || in_array($id, $allowed, true)) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** Role ID from a posted ID or legacy label ('' when unknown). */
    public static function role_id_from($value) {
        if (!is_scalar($value)) {
            return '';
        }
        $v  = trim(sanitize_text_field((string) $value));
        $id = self::resolve_role(sanitize_key($v));
        if ('' !== $id) {
            return $id;
        }
        foreach (self::roles() as $rid => $r) {
            if (strtolower(trim($r['name'])) === strtolower($v) && '' !== $v) {
                return self::resolve_role($rid);
            }
        }
        return '';
    }

    /* ============================================================
     * People
     * ============================================================ */

    /** The user's topic IDs (merges followed). */
    public static function user_topics($user_id) {
        $user_id = (int) $user_id;
        if (!$user_id) {
            return [];
        }
        $ids = get_user_meta($user_id, self::META_TOPICS, true);
        if (!is_array($ids)) {
            // Not migrated yet: read the labels
            return self::topic_ids_from((array) get_user_meta($user_id, self::META_INTERESTS, true));
        }
        return self::topic_ids_from($ids);
    }

    public static function user_role($user_id) {
        $user_id = (int) $user_id;
        if (!$user_id) {
            return '';
        }
        $id = (string) get_user_meta($user_id, self::META_ROLE, true);
        if ('' !== $id) {
            return self::resolve_role($id);
        }
        return self::role_id_from((string) get_user_meta($user_id, self::META_PROFESSION, true));
    }

    /** Names of the user's topics, in list order. */
    public static function user_topic_names($user_id) {
        $mine = self::user_topics($user_id);
        $out  = [];
        foreach (self::topics() as $id => $t) {
            if (in_array($id, $mine, true)) {
                $out[] = $t['name'];
            }
        }
        return $out;
    }

    public static function user_role_name($user_id) {
        $id = self::user_role($user_id);
        return '' !== $id ? self::role_name($id) : (string) get_user_meta((int) $user_id, self::META_PROFESSION, true);
    }

    public static function has_consent($user_id) {
        return '' !== (string) get_user_meta((int) $user_id, self::META_CONSENT, true);
    }

    /**
     * Save a person's topics / role / consent (null = leave as is), keep the
     * legacy label meta in sync and report the change.
     *
     * @param int         $user_id
     * @param string[]|null $topics  topic IDs
     * @param string|null $role     role ID ('' = none)
     * @param bool|null   $consent  marketing consent (keeps its first date while on)
     * @param string      $source   registration | account | signup | merge | unsubscribe
     */
    public static function save_user_profile($user_id, $topics = null, $role = null, $consent = null, $source = 'account') {
        $user_id = (int) $user_id;
        $user    = $user_id ? get_userdata($user_id) : null;
        if (!$user) {
            return;
        }
        $old_topics  = self::user_topics($user_id);
        $old_role    = self::user_role($user_id);
        $old_consent = self::has_consent($user_id);
        $withdrew    = false; // opt-out recorded now (also for people who never ticked an explicit consent)

        if (null !== $topics) {
            $topics = self::topic_ids_from((array) $topics);
            update_user_meta($user_id, self::META_TOPICS, $topics);
            $labels = [];
            foreach ($topics as $id) {
                $labels[] = self::topic_name($id);
            }
            update_user_meta($user_id, self::META_INTERESTS, array_values(array_filter($labels)));
        }
        if (null !== $role) {
            $role = '' === $role ? '' : self::role_id_from($role);
            update_user_meta($user_id, self::META_ROLE, $role);
            update_user_meta($user_id, self::META_PROFESSION, '' === $role ? '' : self::role_name($role));
        }
        if (null !== $consent) {
            $current = (string) get_user_meta($user_id, self::META_CONSENT, true);
            if ($consent && '' === $current) {
                update_user_meta($user_id, self::META_CONSENT, current_time('mysql'));
            } elseif (!$consent && '' !== $current) {
                update_user_meta($user_id, self::META_CONSENT, '');
            }
            if ($consent && self::has_optout($user_id)) {
                delete_user_meta($user_id, self::META_OPTOUT);
                self::bump();
            } elseif (!$consent && !self::has_optout($user_id)) {
                // Explicit withdrawal: wins over the opt-out model
                update_user_meta($user_id, self::META_OPTOUT, current_time('mysql'));
                self::bump();
                $withdrew = true;
            }
            if (class_exists(__NAMESPACE__ . '\\Audience_Signup')) {
                if ($consent) {
                    Audience_Signup::clear_unsubscribe($user->user_email);
                } elseif ('unsubscribe' !== $source) {
                    // Same mark as the unsubscribe link, so every check agrees
                    Audience_Signup::mark_unsubscribed($user->user_email);
                }
            }
        }

        $new_topics  = self::user_topics($user_id);
        $new_role    = self::user_role($user_id);
        $new_consent = self::has_consent($user_id);
        sort($old_topics);
        $sorted = $new_topics;
        sort($sorted);
        if ($old_topics !== $sorted || $old_role !== $new_role || $old_consent !== $new_consent || $withdrew || 'registration' === $source) {
            self::contact_changed($user->user_email, [
                'user_id'     => $user_id,
                'first_name'  => $user->first_name,
                'last_name'   => $user->last_name,
                'topics'      => $new_topics,
                'old_topics'  => $old_topics,
                'role'        => $new_role,
                'old_role'    => $old_role,
                'consent'     => $new_consent,
                'old_consent' => $old_consent,
                'withdrawn'   => $withdrew,
                'source'      => $source,
            ]);
        }
    }

    /**
     * One-time: fill gps_topics / gps_role from the labels people picked
     * before topics had IDs. Only users without the ID meta are touched; the
     * label meta stays as it is. Safe to run again.
     */
    public static function maybe_migrate() {
        static $checked = false;
        if ($checked || (int) get_option(self::OPT_MIGRATED, 0) >= self::MIGRATION) {
            $checked = true;
            return;
        }
        $checked = true;
        if (get_transient('gps_audience_migrating')) {
            return;
        }
        set_transient('gps_audience_migrating', 1, 5 * MINUTE_IN_SECONDS);
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key IN (%s, %s, %s, %s)",
            self::META_INTERESTS, self::META_PROFESSION, self::META_TOPICS, self::META_ROLE
        ));
        $users = [];
        foreach ((array) $rows as $r) {
            $users[(int) $r->user_id][$r->meta_key] = $r->meta_value;
        }
        $done = 0;
        foreach ($users as $uid => $m) {
            if (!isset($m[self::META_TOPICS]) && isset($m[self::META_INTERESTS])) {
                $labels = maybe_unserialize($m[self::META_INTERESTS]);
                update_user_meta($uid, self::META_TOPICS, self::topic_ids_from(is_array($labels) ? $labels : [$labels]));
                $done++;
            }
            if (!isset($m[self::META_ROLE]) && isset($m[self::META_PROFESSION]) && '' !== (string) $m[self::META_PROFESSION]) {
                $role = self::role_id_from((string) $m[self::META_PROFESSION]);
                if ('' !== $role) {
                    update_user_meta($uid, self::META_ROLE, $role);
                    $done++;
                }
            }
        }
        update_option(self::OPT_MIGRATED, self::MIGRATION, true); // autoloaded: the check costs nothing
        delete_transient('gps_audience_migrating');
        if ($done) {
            error_log(sprintf('GPS Courses: audience migration filled %d topic/role values from profile labels.', $done));
        }
        self::bump();
    }

    /* ============================================================
     * Courses
     * ============================================================ */

    /** Does a word appear at the start of a word in the text? */
    protected static function word_in($word, $text) {
        $word = trim((string) $word);
        if ('' === $word) {
            return false;
        }
        return (bool) preg_match('/(?<![a-z0-9])' . preg_quote(strtolower($word), '/') . '/u', $text);
    }

    /** Topics a course gets from its tags, title and tagline (or a seminar: the seminar topics). */
    public static function auto_topics($post_id) {
        $post_id = (int) $post_id;
        $type    = get_post_type($post_id);
        $out     = [];
        if ('gps_seminar' === $type) {
            foreach (self::topics() as $id => $t) {
                if ($t['seminars'] && '' === $t['merged_into']) {
                    $out[] = $id;
                }
            }
            return $out;
        }
        if ('gps_event' !== $type) {
            return [];
        }
        $master = Editions::of($post_id) ?: $post_id;
        $terms  = get_the_terms($master, 'gps_event_tag');
        $slugs  = is_array($terms) ? wp_list_pluck($terms, 'slug') : [];
        $text   = ' ' . strtolower(html_entity_decode(wp_strip_all_tags(get_the_title($master) . ' ' . (string) get_post_meta($master, '_gps_tagline', true)), ENT_QUOTES, 'UTF-8')) . ' ';
        foreach (self::topics() as $id => $t) {
            if ('' !== $t['merged_into']) {
                continue;
            }
            $hit = (bool) array_intersect($t['tags'], $slugs);
            if (!$hit) {
                foreach ($t['words'] as $w) {
                    if (self::word_in($w, $text)) {
                        $hit = true;
                        break;
                    }
                }
            }
            if ($hit) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** Is the course's topic list set by hand? */
    public static function has_override($post_id) {
        $master = Editions::of((int) $post_id) ?: (int) $post_id;
        return 'gps_event' === get_post_type($master) && metadata_exists('post', $master, self::META_COURSE);
    }

    /**
     * Topic IDs of a course (any edition: its course's) or a seminar: the
     * topics set by hand on the course, else the automatic ones.
     *
     * @return string[]
     */
    public static function course_topics($post_id) {
        $post_id = (int) $post_id;
        if (!$post_id) {
            return [];
        }
        if (isset(self::$course_memo[$post_id])) {
            return self::$course_memo[$post_id];
        }
        $ids = null;
        if ('gps_event' === get_post_type($post_id) && self::has_override($post_id)) {
            $master = Editions::of($post_id) ?: $post_id;
            $ids = self::topic_ids_from((array) get_post_meta($master, self::META_COURSE, true));
        }
        if (null === $ids) {
            $ids = self::auto_topics($post_id);
        }
        return self::$course_memo[$post_id] = $ids;
    }

    /** Does a course belong to a topic? */
    public static function matches($topic_id, $post_id) {
        return in_array(self::resolve_topic($topic_id), self::course_topics($post_id), true);
    }

    /**
     * Published courses (no editions) => their topic IDs (cached).
     *
     * @return array<int,string[]>
     */
    public static function course_index() {
        $key = 'gpsc_aud_courses'; // one row; the generation is stored inside
        $hit = get_transient($key);
        if (is_array($hit) && isset($hit['gen'], $hit['courses']) && (int) $hit['gen'] === self::gen()) {
            return $hit['courses'];
        }
        $ids = get_posts(Editions::top_level_args([
            'post_type'     => 'gps_event',
            'post_status'   => 'publish',
            'numberposts'   => -1,
            'fields'        => 'ids',
            'no_found_rows' => true,
        ]));
        $out = [];
        foreach ((array) $ids as $id) {
            $out[(int) $id] = self::course_topics((int) $id);
        }
        set_transient($key, ['gen' => self::gen(), 'courses' => $out], 10 * MINUTE_IN_SECONDS);
        return $out;
    }

    /** How many published courses belong to each topic: [topic id => n]. */
    public static function course_counts() {
        $out = array_fill_keys(array_keys(self::topics()), 0);
        foreach (self::course_index() as $ids) {
            foreach ($ids as $id) {
                if (isset($out[$id])) {
                    $out[$id]++;
                }
            }
        }
        return $out;
    }

    /** Active topics whose topic page is this page. */
    public static function topics_for_page($page_id) {
        $page_id = (int) $page_id;
        if (!$page_id) {
            return [];
        }
        return array_filter(self::active(), function ($t) use ($page_id) {
            return (int) $t['page_id'] === $page_id;
        });
    }

    /* ============================================================
     * Merge
     * ============================================================ */

    /**
     * Merge topic $from into $into. The topic list is saved first ($from
     * archived, pointing at $into, its matching rules moved), then people,
     * sign-ups, announcement recipients and hand-set course topics move. CRM
     * tags are re-synced by a cron job, 50 people per run.
     */
    public static function merge_topic($from, $into) {
        global $wpdb;
        $all = self::topics();
        if (!isset($all[$from], $all[$into]) || $from === $into) {
            return false;
        }

        // 1. The list: rules travel, so the courses keep their topic
        $all[$into]['tags']     = array_values(array_unique(array_merge($all[$into]['tags'], $all[$from]['tags'])));
        $all[$into]['words']    = array_values(array_unique(array_merge($all[$into]['words'], $all[$from]['words'])));
        $all[$into]['seminars'] = $all[$into]['seminars'] || $all[$from]['seminars'];
        $all[$from]['status']      = 'archived';
        $all[$from]['merged_into'] = $into;
        foreach ($all as $id => $t) {
            if ($t['merged_into'] === $from) {
                $all[$id]['merged_into'] = $into; // anything merged into $from now points at $into
            }
        }
        self::save_topics(array_values($all), false);

        // 2. People
        $like = '%' . $wpdb->esc_like('"' . $from . '"') . '%';
        $uids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s",
            self::META_TOPICS, $like
        )));
        $resync = [];
        foreach ($uids as $uid) {
            $old = array_values(array_map('strval', (array) get_user_meta($uid, self::META_TOPICS, true)));
            $new = [];
            foreach ($old as $id) {
                $id = $id === $from ? $into : $id;
                if (!in_array($id, $new, true)) {
                    $new[] = $id;
                }
            }
            update_user_meta($uid, self::META_TOPICS, $new);
            $labels = [];
            foreach ($new as $id) {
                $labels[] = self::topic_name($id);
            }
            update_user_meta($uid, self::META_INTERESTS, array_values(array_filter($labels)));
            $resync[] = ['u' => $uid, 't' => $old, 'r' => self::user_role($uid)];
        }

        // 3. Sign-ups: one row per (topic, email), so drop the ones already on $into
        $signups = $wpdb->prefix . 'gps_topic_signups';
        if (self::table_exists($signups)) {
            $wpdb->query($wpdb->prepare(
                "DELETE s1 FROM $signups s1 JOIN $signups s2 ON s2.email = s1.email AND s2.topic_id = %s WHERE s1.topic_id = %s",
                $into, $from
            ));
            $wpdb->update($signups, ['topic_id' => $into], ['topic_id' => $from], ['%s'], ['%s']);
        }
        $recipients = $wpdb->prefix . 'gps_announcement_recipients';
        if (self::table_exists($recipients)) {
            $wpdb->update($recipients, ['topic_id' => $into], ['topic_id' => $from], ['%s'], ['%s']);
        }

        // 4. Courses with topics set by hand
        $posts = $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
            self::META_COURSE, $like
        ));
        foreach ((array) $posts as $pid) {
            $new = [];
            foreach ((array) get_post_meta((int) $pid, self::META_COURSE, true) as $id) {
                $id = $id === $from ? $into : $id;
                if (!in_array($id, $new, true)) {
                    $new[] = $id;
                }
            }
            update_post_meta((int) $pid, self::META_COURSE, $new);
        }

        self::queue_resync($resync);
        self::bump();
        do_action('gps_audience_topic_merged', $from, $into, $uids);
        return true;
    }

    /** Merge role $from into $into: the list first ($from archived), then people; CRM tags by cron. */
    public static function merge_role($from, $into) {
        global $wpdb;
        $all = self::roles();
        if (!isset($all[$from], $all[$into]) || $from === $into) {
            return false;
        }
        $from_name = $all[$from]['name'];
        $all[$from]['status']      = 'archived';
        $all[$from]['merged_into'] = $into;
        foreach ($all as $id => $r) {
            if ($r['merged_into'] === $from) {
                $all[$id]['merged_into'] = $into;
            }
        }
        self::save_roles(array_values($all), false);

        $uids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE (meta_key = %s AND meta_value = %s) OR (meta_key = %s AND meta_value = %s)",
            self::META_ROLE, $from, self::META_PROFESSION, $from_name
        )));
        $resync = [];
        foreach ($uids as $uid) {
            update_user_meta($uid, self::META_ROLE, $into);
            update_user_meta($uid, self::META_PROFESSION, $all[$into]['name']);
            $resync[] = ['u' => $uid, 't' => self::user_topics($uid), 'r' => $from];
        }
        $signups = $wpdb->prefix . 'gps_topic_signups';
        if (self::table_exists($signups)) {
            $wpdb->update($signups, ['role_id' => $into], ['role_id' => $from], ['%s'], ['%s']);
        }
        self::queue_resync($resync);
        self::bump();
        do_action('gps_audience_role_merged', $from, $into, $uids);
        return true;
    }

    /** Add people to the CRM re-sync queue (after a merge): [u => user id, t => old topics, r => old role]. */
    protected static function queue_resync(array $items) {
        if (!$items) {
            return;
        }
        $queue = get_option(self::OPT_RESYNC, []);
        $queue = is_array($queue) ? $queue : [];
        update_option(self::OPT_RESYNC, array_merge($queue, $items), false);
        if (!wp_next_scheduled(self::CRON_RESYNC)) {
            wp_schedule_single_event(time() + 5, self::CRON_RESYNC);
        }
    }

    /** Cron: re-sync the CRM tags of up to 50 people from the queue. */
    public static function run_resync() {
        $queue = get_option(self::OPT_RESYNC, []);
        $batch = is_array($queue) ? array_slice($queue, 0, 50) : [];
        foreach ($batch as $item) {
            $uid  = isset($item['u']) ? (int) $item['u'] : 0;
            $user = $uid ? get_userdata($uid) : null;
            if (!$user) {
                continue;
            }
            $consent = self::has_consent($uid);
            self::contact_changed($user->user_email, [
                'user_id' => $uid, 'first_name' => $user->first_name, 'last_name' => $user->last_name,
                'topics' => self::user_topics($uid), 'old_topics' => isset($item['t']) ? (array) $item['t'] : [],
                'role' => self::user_role($uid), 'old_role' => isset($item['r']) ? (string) $item['r'] : '',
                'consent' => $consent, 'old_consent' => $consent, 'source' => 'merge',
            ]);
        }
        // Re-read right before writing: a merge may have added people meanwhile (they are appended)
        wp_cache_delete(self::OPT_RESYNC, 'options');
        $fresh = get_option(self::OPT_RESYNC, []);
        $left  = is_array($fresh) ? array_slice($fresh, count($batch)) : [];
        update_option(self::OPT_RESYNC, $left, false);
        if ($left && !wp_next_scheduled(self::CRON_RESYNC)) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::CRON_RESYNC);
        }
    }

    /** @param bool $fresh ask the database again (after a migration) */
    public static function table_exists($table, $fresh = false) {
        global $wpdb;
        static $memo = [];
        if ($fresh || !isset($memo[$table])) {
            $memo[$table] = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
        }
        return $memo[$table];
    }

    /* ============================================================
     * Contact sync (FluentCRM now, GoHighLevel later)
     * ============================================================ */

    /** FluentCRM and GoHighLevel tags for topics and a role. */
    public static function tags_for(array $topic_ids, $role_id) {
        $fcrm = [];
        $ghl  = [];
        foreach ($topic_ids as $id) {
            $t = self::topic(sanitize_key($id)) ?: self::topic(self::resolve_topic($id));
            if (!$t) {
                continue;
            }
            if ('' !== $t['fcrm_tag']) {
                $fcrm[] = $t['fcrm_tag'];
            }
            if ('' !== $t['ghl_tag']) {
                $ghl[] = $t['ghl_tag'];
            }
        }
        $r = '' !== (string) $role_id ? (self::role(sanitize_key($role_id)) ?: self::role(self::resolve_role($role_id))) : null;
        if ($r) {
            if ('' !== $r['fcrm_tag']) {
                $fcrm[] = $r['fcrm_tag'];
            }
            if ('' !== $r['ghl_tag']) {
                $ghl[] = $r['ghl_tag'];
            }
        }
        return ['fluentcrm' => array_values(array_unique($fcrm)), 'ghl' => array_values(array_unique($ghl))];
    }

    /**
     * A person's topics, role or consent changed: sync FluentCRM and fire
     * gps_audience_contact_changed($email, $payload).
     *
     * @param array $data user_id, first_name, last_name, topics, old_topics, role, old_role, consent, source
     */
    public static function contact_changed($email, array $data) {
        $email = strtolower(trim((string) $email));
        if (!is_email($email)) {
            return;
        }
        $data = wp_parse_args($data, [
            'user_id' => 0, 'first_name' => '', 'last_name' => '', 'topics' => [], 'old_topics' => [],
            'role' => '', 'old_role' => '', 'consent' => false, 'old_consent' => false, 'withdrawn' => false, 'source' => '',
        ]);
        $added   = array_values(array_diff($data['topics'], $data['old_topics']));
        $removed = array_values(array_diff($data['old_topics'], $data['topics']));
        $tags    = self::tags_for($data['topics'], $data['role']);
        $old     = self::tags_for($removed, $data['old_role'] !== $data['role'] ? $data['old_role'] : '');

        $payload = [
            'user_id'        => (int) $data['user_id'],
            'topics'         => array_values($data['topics']),
            'topics_added'   => $added,
            'topics_removed' => $removed,
            'role'           => (string) $data['role'],
            'consent'        => (bool) $data['consent'],
            // Consent turned off (Account details) or the unsubscribe link
            // ('withdrawn': opted out now without ever ticking an explicit consent, the opt-out model)
            'consent_withdrawn' => ($data['old_consent'] && !$data['consent']) || !empty($data['withdrawn']) || 'unsubscribe' === $data['source'],
            // Consent given just now (registration box, Account details, confirmed sign-up)
            'consent_given'  => !$data['old_consent'] && $data['consent'] && 'unsubscribe' !== $data['source'],
            'tags'           => $tags,
            'tags_removed'   => [
                'fluentcrm' => array_values(array_diff($old['fluentcrm'], $tags['fluentcrm'])),
                'ghl'       => array_values(array_diff($old['ghl'], $tags['ghl'])),
            ],
            'source'         => (string) $data['source'],
        ];

        self::sync_fluentcrm($email, $data, $payload);
        self::bump();
        do_action('gps_audience_contact_changed', $email, $payload);
    }

    /** Fail-safe: never breaks the request that changed the profile. */
    protected static function sync_fluentcrm($email, array $data, array $payload) {
        if (!function_exists('FluentCrmApi')) {
            return;
        }
        try {
            $api     = FluentCrmApi('contacts');
            $contact = $api->getContact($email);
            if (!$contact) {
                if (empty($payload['consent'])) {
                    return; // no consent: never create a contact
                }
                $contact = $api->createOrUpdate([
                    'email'      => $email,
                    'first_name' => (string) $data['first_name'],
                    'last_name'  => (string) $data['last_name'],
                    'user_id'    => (int) $data['user_id'],
                    'status'     => 'subscribed',
                ]);
            }
            if (!$contact || !is_object($contact)) {
                return;
            }
            if (!empty($payload['consent_withdrawn']) && isset($contact->status) && 'unsubscribed' !== $contact->status) {
                $contact->status = 'unsubscribed';
                $contact->save();
            }
            // Tags only on contacts who agreed to marketing (or are subscribed in FluentCRM)
            if (empty($payload['consent']) && !(isset($contact->status) && 'subscribed' === $contact->status)) {
                return;
            }
            $attach = [];
            foreach ($payload['tags']['fluentcrm'] as $tag) {
                $id = self::fcrm_tag_id($tag, true);
                if ($id) {
                    $attach[] = $id;
                }
            }
            $detach = [];
            foreach ($payload['tags_removed']['fluentcrm'] as $tag) {
                $id = self::fcrm_tag_id($tag, false);
                if ($id) {
                    $detach[] = $id;
                }
            }
            if ($attach && method_exists($contact, 'attachTags')) {
                $contact->attachTags($attach);
            }
            if ($detach && method_exists($contact, 'detachTags')) {
                $contact->detachTags($detach);
            }
        } catch (\Throwable $e) {
            error_log('GPS Courses: FluentCRM topic sync failed for ' . $email . ': ' . $e->getMessage());
        }
    }

    /** FluentCRM tags as [slug => title], or null when FluentCRM is not available. */
    public static function fcrm_tags() {
        if (!function_exists('FluentCrmApi') || !class_exists('\FluentCrm\App\Models\Tag')) {
            return null;
        }
        try {
            $out = [];
            foreach (\FluentCrm\App\Models\Tag::orderBy('title', 'ASC')->get() as $tag) {
                $out[(string) $tag->slug] = (string) $tag->title;
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('GPS Courses: FluentCRM tags could not be read: ' . $e->getMessage());
            return null;
        }
    }

    /** ID of a FluentCRM tag by slug or title; created when missing and $create. */
    public static function fcrm_tag_id($slug_or_title, $create = false) {
        static $memo = [];
        $value = trim((string) $slug_or_title);
        if ('' === $value || !class_exists('\FluentCrm\App\Models\Tag')) {
            return 0;
        }
        if (isset($memo[$value])) {
            return $memo[$value];
        }
        try {
            $tag = \FluentCrm\App\Models\Tag::where('slug', $value)->first();
            if (!$tag) {
                $tag = \FluentCrm\App\Models\Tag::where('title', $value)->first();
            }
            if (!$tag) {
                $tag = \FluentCrm\App\Models\Tag::where('slug', sanitize_title($value))->first();
            }
            if (!$tag) {
                if (!$create) {
                    return $memo[$value] = 0;
                }
                $tag = \FluentCrm\App\Models\Tag::create(['title' => $value, 'slug' => sanitize_title($value)]);
            }
            return $memo[$value] = $tag ? (int) $tag->id : 0;
        } catch (\Throwable $e) {
            error_log('GPS Courses: FluentCRM tag "' . $value . '" failed: ' . $e->getMessage());
            return $memo[$value] = 0;
        }
    }

    /** Contacts carrying a FluentCRM tag, or null when unknown. */
    public static function fcrm_tag_count($slug_or_title) {
        $id = self::fcrm_tag_id($slug_or_title, false);
        if (!$id || !class_exists('\FluentCrm\App\Models\SubscriberPivot')) {
            return null;
        }
        try {
            return (int) \FluentCrm\App\Models\SubscriberPivot::where('object_id', $id)
                ->where('object_type', 'FluentCrm\App\Models\Tag')->count();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Is a GoHighLevel connector hooked in? (Phase 2: a connector sets the filter.) */
    public static function ghl_connected() {
        return (bool) apply_filters('gps_audience_ghl_connected', false);
    }
}
