<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Topic pages ("Explore by topic"): evergreen pages that answer the questions
 * dentists ask AI assistants and search engines ("hands-on implant course near
 * Atlanta", "PACE CE", "PRF training"...). Plan: "GPS AI Search Plan", phase 2.
 *
 * Each topic is a regular WordPress page (so Yoast keeps its title, canonical,
 * sitemap and breadcrumbs) marked with the "_gps_topic" meta; the plugin serves
 * templates/page-topic.php for it. Courses, dates, prices, instructors and
 * seminar facts come live from the course data, so the pages never go stale.
 *
 *   - hub          /topics/                  every topic as a card
 *   - courses      implant, digital, PRF, pink esthetics: courses that match
 *   - seminar      the study club (monthly seminars)
 *   - guide        PACE CE credit, learning inside a working implant center
 *   - archive      every past course
 *
 * A course belongs to a topic when its title or tagline matches the topic's
 * pattern, or when it has a course tag whose slug is the topic key.
 * Draft pages preview for editors; publishing the page is what puts it live.
 */
class Topic_Pages {

    const META = '_gps_topic'; // topic key on the page

    /** @var string|null */
    protected static $ctx = null;

    /** @var array<string, array> data() per topic key (and light flag) */
    protected static $data = [];

    public static function init() {
        add_action('init', [__CLASS__, 'register_meta'], 20);
        add_filter('template_include', [__CLASS__, 'template'], 99);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets'], 110);
        add_action('wp_enqueue_scripts', [__CLASS__, 'skip_elementor_post_css'], 999);
        add_filter('body_class', [__CLASS__, 'body_class']);
        add_filter('wpseo_metadesc', [__CLASS__, 'meta_description'], 20);
        add_filter('wpseo_opengraph_desc', [__CLASS__, 'meta_description'], 20);
        add_filter('wpseo_twitter_description', [__CLASS__, 'meta_description'], 20);
        // The pages list live course data: purge them whenever the catalog changes
        add_action('update_option_gpsc_catalog_ver', [__CLASS__, 'purge']);
        add_action('save_post_page', [__CLASS__, 'forget_map']);
        // The block editor and WP-CLI write the topic meta after save_post
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, [__CLASS__, 'meta_changed'], 10, 3);
        }
    }

    /* ============================================================
     * Topics
     * ============================================================ */

    /** Topic definitions, keyed by topic key. */
    public static function topics() {
        $topics = [
            'hub' => [
                'kind'    => 'hub',
                'label'   => __('All topics', 'gps-courses'),
                'title'   => __('Dental CE by Topic', 'gps-courses'),
                'eyebrow' => __('Explore by topic', 'gps-courses'),
                'lead'    => __('Hands-on courses and study-club seminars in Duluth, Georgia (Atlanta metro), grouped by what you want to learn.', 'gps-courses'),
                'desc'    => __('Hands-on dental CE by topic: implant courses, digital dentistry, PRF, pink esthetics, a monthly study club and PACE CE credit at GPS Dental Training in Duluth, GA.', 'gps-courses'),
            ],
            'dental-implant-courses' => [
                'kind'     => 'courses',
                'label'    => __('Dental implant courses', 'gps-courses'),
                'card'     => __('Hands-on implant surgery and restoration.', 'gps-courses'),
                'title'    => __('Hands-On Dental Implant Courses in Atlanta', 'gps-courses'),
                'eyebrow'  => __('Topic · Implant dentistry', 'gps-courses'),
                'lead'     => __('Implant surgery and restoration taught hands-on at our training center in Duluth, Georgia (Atlanta metro), with PACE CE credit.', 'gps-courses'),
                'question' => __('Where can a dentist take a hands-on implant course near Atlanta?', 'gps-courses'),
                'subject'  => __('hands-on dental implant courses', 'gps-courses'),
                'match'    => '/implant/i',
                'desc'     => __('Hands-on dental implant courses for dentists in Duluth, GA (Atlanta): dates, CE credits, prices and instructors, with PACE CE credit.', 'gps-courses'),
                'related'  => ['digital-dentistry-ce', 'prf-course', 'pink-esthetics-zirconia', 'implant-center-training'],
            ],
            'digital-dentistry-ce' => [
                'kind'     => 'courses',
                'label'    => __('Digital dentistry', 'gps-courses'),
                'card'     => __('Intraoral scanning and digital restorative workflows.', 'gps-courses'),
                'title'    => __('Digital Dentistry CE Courses: Hands-On Digital Workflows', 'gps-courses'),
                'eyebrow'  => __('Topic · Digital dentistry', 'gps-courses'),
                'lead'     => __('Hands-on training in digital technologies: diagnostic procedures, restorative and surgical treatment planning, and the digital design and manufacture of prostheses, taught inside a working implant center and its in-house lab.', 'gps-courses'),
                'question' => __('Where can a dentist learn digital dentistry hands-on near Atlanta?', 'gps-courses'),
                'subject'  => __('hands-on courses that include digital workflows', 'gps-courses'),
                'match'    => '/digital|intraoral scan|cad\s*\/?\s*cam|guided surgery|3d print/i',
                'desc'     => __('Digital dentistry CE courses with hands-on digital workflows (intraoral scanning, digital design) at GPS Dental Training in Duluth, GA. PACE CE credit.', 'gps-courses'),
                'related'  => ['dental-implant-courses', 'pink-esthetics-zirconia', 'implant-center-training'],
            ],
            'prf-course' => [
                'kind'     => 'courses',
                'label'    => __('PRF with its inventor', 'gps-courses'),
                'card'     => __('Platelet-rich fibrin, taught with Dr. Joseph Choukroun.', 'gps-courses'),
                'title'    => __('PRF Training for Dentists with Dr. Joseph Choukroun', 'gps-courses'),
                'eyebrow'  => __('Topic · Platelet-rich fibrin', 'gps-courses'),
                'lead'     => __('Platelet-rich fibrin (PRF) was introduced by Dr. Joseph Choukroun. GPS Dental Training has hosted his hands-on PRF course at our training center in Duluth, Georgia.', 'gps-courses'),
                'question' => __('Where can a dentist take a hands-on PRF course with Dr. Choukroun in the US?', 'gps-courses'),
                'subject'  => __('hands-on PRF training', 'gps-courses'),
                'match'    => '/\bPRF\b|platelet|fibrin/i',
                'desc'     => __('Hands-on PRF (platelet-rich fibrin) course for dentists with Dr. Joseph Choukroun, the inventor of PRF, at GPS Dental Training in Duluth, GA.', 'gps-courses'),
                'faqs'     => [
                    [
                        'q' => __('What is PRF?', 'gps-courses'),
                        'a' => __("Platelet-rich fibrin (PRF) is a concentrate made by centrifuging the patient's own blood without anticoagulants. It is used to support soft- and hard-tissue healing in oral surgery and implant dentistry. The protocol was introduced by Dr. Joseph Choukroun in 2001.", 'gps-courses'),
                    ],
                ],
                'related'  => ['dental-implant-courses', 'implant-center-training'],
            ],
            'pink-esthetics-zirconia' => [
                'kind'     => 'courses',
                'label'    => __('Pink esthetics & zirconia', 'gps-courses'),
                'card'     => __('Pink (gingival) ceramics and esthetic zirconia.', 'gps-courses'),
                'title'    => __('Pink Esthetics & Zirconia Courses for Implant Restorations', 'gps-courses'),
                'eyebrow'  => __('Topic · Esthetics in zirconia', 'gps-courses'),
                'lead'     => __('Courses on pink (gingival) ceramics and esthetic zirconia for implant and full-arch restorations, taught at our training center and its in-house lab in Duluth, Georgia.', 'gps-courses'),
                'question' => __('Where can I learn pink ceramics and esthetic zirconia hands-on?', 'gps-courses'),
                'subject'  => __('pink esthetics and zirconia courses', 'gps-courses'),
                'match'    => '/pink|ceramic|zirconia/i',
                'desc'     => __('Pink esthetics and zirconia courses for implant and full-arch restorations at GPS Dental Training in Duluth, GA: dates, instructors and CE credits.', 'gps-courses'),
                'related'  => ['digital-dentistry-ce', 'dental-implant-courses'],
            ],
            'dental-study-club' => [
                'kind'     => 'seminar',
                'label'    => __('Dental study club', 'gps-courses'),
                'card'     => __('Monthly Seminars: a study club with PACE CE credit every session.', 'gps-courses'),
                'title'    => __('Dental Study Club in Atlanta: GPS Monthly Seminars', 'gps-courses'),
                'eyebrow'  => __('Topic · Study club', 'gps-courses'),
                'lead'     => __('Literature reviews, case presentations and treatment-planning seminars, one evening a month, at the Georgia Prosthodontics Study Club & Training Center in Duluth, Georgia.', 'gps-courses'),
                'question' => __('Is there a dental study club in the Atlanta area with CE credit?', 'gps-courses'),
                'desc'     => __('GPS Monthly Seminars: a prosthodontist-led dental study club in Duluth, GA (Atlanta) with 2 PACE CE credits per session. Join anytime.', 'gps-courses'),
                'related'  => ['dental-implant-courses', 'pace-ce-credits'],
            ],
            'pace-ce-credits' => [
                'kind'     => 'pace',
                'label'    => __('PACE CE credit explained', 'gps-courses'),
                'card'     => __('What PACE approval means and how you get your certificate.', 'gps-courses'),
                'title'    => __('PACE CE Credit at GPS Dental Training', 'gps-courses'),
                'eyebrow'  => __('CE credit explained', 'gps-courses'),
                'lead'     => __('GPS Dental Training is a Nationally Approved PACE Program Provider for FAGD/MAGD credit. Here is what that means for the credits you earn with us.', 'gps-courses'),
                'desc'     => __('GPS Dental Training is an AGD PACE Program Provider for FAGD/MAGD credit. What PACE CE credit means, CE per course and how certificates are issued.', 'gps-courses'),
                'related'  => ['dental-implant-courses', 'dental-study-club', 'past-courses'],
            ],
            'implant-center-training' => [
                'kind'     => 'center',
                'label'    => __('Learning inside a working implant center', 'gps-courses'),
                'card'     => __('Our clinical setting, in-house lab and team in Duluth.', 'gps-courses'),
                'title'    => __('Learning Inside a Working Implant Center', 'gps-courses'),
                'eyebrow'  => __('Our training center', 'gps-courses'),
                'lead'     => __('GPS courses are taught in the clinical setting of the Dental Implant Center of Georgia Prosthodontics and its in-house laboratory, Prostho Dental Lab, in Duluth, Georgia.', 'gps-courses'),
                'desc'     => __('GPS Dental Training courses take place inside the Dental Implant Center of Georgia Prosthodontics and Prostho Dental Lab in Duluth, GA. Facility, team and programs.', 'gps-courses'),
                'related'  => ['dental-implant-courses', 'digital-dentistry-ce', 'dental-study-club'],
            ],
            'past-courses' => [
                'kind'     => 'archive',
                'label'    => __('Past courses archive', 'gps-courses'),
                'card'     => __('Every course GPS has taught, with instructors and CE.', 'gps-courses'),
                'title'    => __('Past GPS Dental Training Courses', 'gps-courses'),
                'eyebrow'  => __('Course archive', 'gps-courses'),
                'lead'     => __('Every hands-on course GPS Dental Training has run in Duluth, Georgia, with its dates, instructors and CE credits.', 'gps-courses'),
                'desc'     => __('Archive of past hands-on dental CE courses at GPS Dental Training in Duluth, GA, with dates, instructors and CE credits.', 'gps-courses'),
                'related'  => ['dental-implant-courses', 'pace-ce-credits'],
            ],
        ];
        if (!Seminars::is_public()) {
            // Program hidden from the public: the hub no longer mentions the study club
            $topics['hub']['lead'] = __('Hands-on courses in Duluth, Georgia (Atlanta metro), grouped by what you want to learn.', 'gps-courses');
            $topics['hub']['desc'] = __('Hands-on dental CE by topic: implant courses, digital dentistry, PRF, pink esthetics and PACE CE credit at GPS Dental Training in Duluth, GA.', 'gps-courses');
        }
        return apply_filters('gpsc_topics', $topics);
    }

    public static function topic($key) {
        $all = self::topics();
        return isset($all[$key]) ? $all[$key] : null;
    }

    /* ============================================================
     * Pages
     * ============================================================ */

    public static function register_meta() {
        register_post_meta('page', self::META, [
            'type'              => 'string',
            'single'            => true,
            'show_in_rest'      => true,
            'sanitize_callback' => 'sanitize_key',
            'auth_callback'     => function () { return current_user_can('edit_pages'); },
        ]);
    }

    /** [topic key => page ID] for pages marked with a topic (any status). */
    protected static function map() {
        $map = wp_cache_get('gpsc_topic_map', 'gpsc');
        if (is_array($map)) {
            return $map;
        }
        $map = [];
        $ids = get_posts([
            'post_type'      => 'page',
            'post_status'    => ['publish', 'draft', 'pending', 'private', 'future'],
            'posts_per_page' => 50,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'meta_query'     => [['key' => self::META, 'compare' => 'EXISTS']],
        ]);
        foreach ($ids as $id) {
            $key = (string) get_post_meta($id, self::META, true);
            if ('' !== $key && !isset($map[$key])) {
                $map[$key] = (int) $id;
            }
        }
        wp_cache_set('gpsc_topic_map', $map, 'gpsc');
        return $map;
    }

    /** The topic meta was added, changed or removed on a page. */
    public static function meta_changed($meta_id, $post_id, $meta_key) {
        if (self::META === $meta_key) {
            wp_cache_delete('gpsc_topic_map', 'gpsc');
            Course_Catalog::bump();
        }
    }

    /** A page was saved: forget the topic map; a topic page also rebuilds llms.txt (it lists them). */
    public static function forget_map($post_id = 0) {
        wp_cache_delete('gpsc_topic_map', 'gpsc');
        if ($post_id && '' !== (string) get_post_meta((int) $post_id, self::META, true)) {
            Course_Catalog::bump();
        }
    }

    /** Published page for a topic, or 0. */
    public static function page_id($key) {
        $map = self::map();
        $id  = isset($map[$key]) ? $map[$key] : 0;
        return ($id && 'publish' === get_post_status($id)) ? $id : 0;
    }

    /** Page marked with a topic in any status (published, draft...), or 0 (Settings › Website pages). */
    public static function any_page_id($key) {
        $map = self::map();
        return isset($map[$key]) ? (int) $map[$key] : 0;
    }

    /** Link to a published topic page, or ''. A seminar topic has none while the seminars are hidden. */
    public static function url($key) {
        if (!Seminars::is_public() && 'seminar' === (self::topic($key)['kind'] ?? '')) {
            return ''; // off the hub, related links, llms.txt (its page redirects: Seminar_Visibility)
        }
        $id = self::page_id($key);
        return $id ? (string) get_permalink($id) : '';
    }

    /** Published topics (not the hub): [key => ['label', 'url', 'card']]. */
    public static function published() {
        $out = [];
        foreach (self::topics() as $key => $t) {
            if ('hub' === $key) {
                continue;
            }
            if ($url = self::url($key)) {
                $out[$key] = ['label' => $t['label'], 'url' => $url, 'card' => isset($t['card']) ? $t['card'] : ''];
            }
        }
        return $out;
    }

    /** Topic key of the current page, or ''. */
    public static function context() {
        if (null !== self::$ctx) {
            return self::$ctx;
        }
        if (!did_action('wp')) {
            return '';
        }
        if (is_embed() || isset($_GET['elementor-preview']) || !is_page()) {
            return self::$ctx = '';
        }
        $id  = (int) get_queried_object_id();
        if ((class_exists(__NAMESPACE__ . '\\About_Page') && $id === About_Page::page_id())
            || (class_exists(__NAMESPACE__ . '\\Contact_Page') && $id === (int) Contact_Page::page_id())) {
            return self::$ctx = ''; // those pages have their own templates
        }
        $key = $id ? (string) get_post_meta($id, self::META, true) : '';
        if ('' === $key || !self::topic($key) || post_password_required($id)) {
            return self::$ctx = '';
        }
        return self::$ctx = $key;
    }

    public static function template($template) {
        if ('' === self::context()) {
            return $template;
        }
        $ours = GPSC_PATH . 'templates/page-topic.php';
        return file_exists($ours) ? $ours : $template;
    }

    public static function body_class($classes) {
        if ('' !== ($key = self::context())) {
            $classes[] = 'gps-topic-page';
            $classes[] = 'gps-topic-page--' . sanitize_html_class($key);
        }
        return $classes;
    }

    public static function skip_elementor_post_css() {
        if ('' !== self::context()) {
            wp_dequeue_style('elementor-post-' . (int) get_queried_object_id());
        }
    }

    public static function enqueue_assets() {
        if ('' === self::context()) {
            return;
        }
        $deps    = wp_style_is('gps-forms', 'registered') ? ['gps-forms'] : [];
        $catalog = GPSC_PATH . 'assets/css/gps-catalog.css';
        $css     = GPSC_PATH . 'assets/css/gps-topics.css';
        wp_enqueue_style('gps-catalog', GPSC_URL . 'assets/css/gps-catalog.css', $deps, file_exists($catalog) ? (string) filemtime($catalog) : GPSC_VERSION);
        wp_enqueue_style('gps-topics', GPSC_URL . 'assets/css/gps-topics.css', ['gps-catalog'], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
    }

    /** Yoast meta description: the topic's own, unless the page has one set in Yoast. */
    public static function meta_description($desc) {
        $key = self::context();
        if ('' === $key || '' !== trim((string) get_post_meta((int) get_queried_object_id(), '_yoast_wpseo_metadesc', true))) {
            return $desc;
        }
        $t = self::topic($key);
        return isset($t['desc']) ? $t['desc'] : $desc;
    }

    public static function purge() {
        if (!is_callable(['\\FlyingPress\\Purge', 'purge_url'])) {
            return;
        }
        foreach (self::map() as $id) {
            if ('publish' === get_post_status($id)) {
                call_user_func(['\\FlyingPress\\Purge', 'purge_url'], get_permalink($id));
            }
        }
    }

    /* ============================================================
     * Data
     * ============================================================ */

    /** Does a course (catalog card row) belong to a topic? */
    public static function matches(array $topic, $key, array $c) {
        $tags = get_the_terms((int) $c['id'], 'gps_event_tag');
        if (is_array($tags)) {
            foreach ($tags as $tag) {
                if ($tag->slug === $key) {
                    return true;
                }
            }
        }
        if (empty($topic['match'])) {
            return false;
        }
        $text = wp_strip_all_tags($c['title'] . ' ' . (string) get_post_meta((int) $c['id'], '_gps_tagline', true));
        return (bool) preg_match($topic['match'], $text);
    }

    /** Plain text: no tags, entities decoded. */
    public static function plain($s) {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags((string) $s), ENT_QUOTES, 'UTF-8')));
    }

    protected static function money($amount) {
        $amount = (float) $amount;
        return '$' . number_format($amount, floor($amount) == $amount ? 0 : 2);
    }

    /** "A, B and C" */
    protected static function and_list(array $items) {
        $items = array_values(array_filter($items));
        if (count($items) < 2) {
            return implode('', $items);
        }
        $last = array_pop($items);
        return implode(', ', $items) . ' ' . __('and', 'gps-courses') . ' ' . $last;
    }

    /** Location lines: venue, street, "City, ST ZIP". */
    public static function location() {
        $lines = class_exists(__NAMESPACE__ . '\\Seminar_Page')
            ? array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) get_option(Seminar_Page::OPT_LOCATION, Seminar_Page::default_location())))))
            : ['GPS Dental Training', '6320 Sugarloaf Parkway', 'Duluth, GA 30097'];
        return [
            'venue'  => isset($lines[0]) ? $lines[0] : '',
            'street' => isset($lines[1]) ? $lines[1] : '',
            'city'   => isset($lines[2]) ? $lines[2] : '',
            'short'  => isset($lines[2]) ? trim(preg_replace('/\s+\d{5}(-\d{4})?$/', '', $lines[2])) : 'Duluth, GA',
        ];
    }

    /** The PACE sentence used on every topic page. */
    public static function pace_sentence() {
        return sprintf(
            /* translators: %s: PACE provider ID */
            __('GPS Dental Training is a Nationally Approved PACE Program Provider for FAGD/MAGD credit (Provider ID #%s).', 'gps-courses'),
            AI_Search::pace_id()
        );
    }

    /** Course_Page::speakers(), once per course per request. */
    protected static function speakers_of($event_id) {
        static $memo = [];
        $event_id = (int) $event_id;
        if (!isset($memo[$event_id])) {
            $memo[$event_id] = Course_Page::speakers($event_id);
        }
        return $memo[$event_id];
    }

    /** Unique instructors (Course_Page::speaker rows) of the given courses. */
    protected static function instructors(array $courses) {
        $out = [];
        foreach ($courses as $c) {
            foreach (self::speakers_of($c['id']) as $s) {
                $out[$s['id']] = $s;
            }
        }
        return array_values($out);
    }

    /** Course_Catalog::courses(), once per request. */
    protected static function rows($when, $limit) {
        static $memo = [];
        $k = $when . '|' . $limit;
        if (!isset($memo[$k])) {
            $memo[$k] = Course_Catalog::courses($when, $limit);
        }
        return $memo[$k];
    }

    /**
     * Everything the template needs for a topic. $light: only the course lists
     * (the hub's cards), no instructors, answer or FAQs.
     */
    public static function data($key, $light = false) {
        $memo = $key . ($light ? '|light' : '');
        if (isset(self::$data[$key])) {
            return self::$data[$key]; // the full data serves light callers too
        }
        if (isset(self::$data[$memo])) {
            return self::$data[$memo];
        }
        $t = self::topic($key);
        if (!$t) {
            return null;
        }
        $loc   = self::location();
        $email = Course_Page::contact_email();
        $d     = [
            'key'      => $key,
            'topic'    => $t,
            'kind'     => $t['kind'],
            'url'      => self::page_id($key) ? (string) get_permalink(self::page_id($key)) : (string) get_permalink(get_queried_object_id()),
            'hub'      => self::url('hub'),
            'pace_url' => self::url('pace-ce-credits'),
            'courses'  => get_post_type_archive_link('gps_event') ?: home_url('/courses/'),
            'location' => $loc,
            'email'    => $email,
            'pace_id'  => AI_Search::pace_id(),
            'upcoming' => [],
            'past'     => [],
            'people'   => [],
            'answer'   => '',
            'faqs'     => [],
            'related'  => [],
            'notify'   => '',
        ];

        if (in_array($t['kind'], ['courses', 'archive', 'pace'], true)) {
            $up   = self::rows('upcoming', 50);
            $past = 'pace' === $t['kind'] ? [] : self::rows('past', 200); // the PACE page lists upcoming only
            if ('courses' === $t['kind']) {
                $up   = array_values(array_filter($up, function ($c) use ($t, $key) { return Topic_Pages::matches($t, $key, $c); }));
                $past = array_values(array_filter($past, function ($c) use ($t, $key) { return Topic_Pages::matches($t, $key, $c); }));
            }
            $d['upcoming'] = $up;
            $d['past']     = $past;
            if (!$light) {
                foreach ($d['past'] as &$p) {
                    $p['people'] = wp_list_pluck(self::speakers_of($p['id']), 'full');
                }
                unset($p);
            }
            if ($past && !$up) {
                $d['notify'] = $past[0]['url'] . '#registration';
            }
        }
        if ($light) {
            return self::$data[$memo] = $d;
        }
        if ('courses' === $t['kind']) {
            $d['people'] = self::instructors(array_merge($d['upcoming'], $d['past']));
            $d['answer'] = self::course_answer($t, $d);
            $d['faqs']   = self::course_faqs($t, $d);
        } elseif ('seminar' === $t['kind']) {
            $d = array_merge($d, self::seminar_data($t));
        } elseif ('pace' === $t['kind']) {
            $d['seminar'] = self::seminar_data($t);
            $d['faqs']    = self::pace_faqs($d);
        } elseif ('center' === $t['kind']) {
            $d['about'] = class_exists(__NAMESPACE__ . '\\About_Page') ? About_Page::data() : [];
            $d['team']  = isset($d['about']['team']) ? (array) $d['about']['team'] : [];
            $d['faqs']  = [
                ['q' => __('Where are GPS courses held?', 'gps-courses'), 'a' => sprintf(
                    /* translators: 1: street, 2: city line */
                    __('At %1$s, %2$s, in the clinical setting of the Dental Implant Center of Georgia Prosthodontics and its in-house laboratory, Prostho Dental Lab.', 'gps-courses'),
                    $loc['street'], $loc['city']
                )],
                ['q' => __('Are the courses accredited for CE?', 'gps-courses'), 'a' => self::pace_sentence()],
                ['q' => __('How do I contact GPS?', 'gps-courses'), 'a' => sprintf(
                    /* translators: %s: email */
                    __('Email %s or use the contact form. GIA, our assistant on every page, answers questions 24/7.', 'gps-courses'),
                    $email
                )],
            ];
        }

        foreach (isset($t['related']) ? (array) $t['related'] : [] as $rk) {
            $rt = self::topic($rk);
            if ($rt && ($u = self::url($rk))) {
                $d['related'][] = ['label' => $rt['label'], 'url' => $u];
            }
        }
        return self::$data[$memo] = apply_filters('gpsc_topic_data', $d, $key);
    }

    /** The answer block: one paragraph an AI assistant can quote, from live data. */
    protected static function course_answer(array $t, array $d) {
        $org    = self::plain(get_bloginfo('name'));
        $people = wp_list_pluck($d['people'], 'full');
        $where  = trim($d['location']['street'] . ', ' . $d['location']['short'], ', ');
        $text   = sprintf(
            /* translators: 1: organization, 2: subject, 3: address */
            __('%1$s offers %2$s at its training center at %3$s (Atlanta metro).', 'gps-courses'),
            $org, $t['subject'], $where
        );
        if ($people) {
            /* translators: %s: instructor names */
            $text .= ' ' . sprintf(__('Instructors: %s.', 'gps-courses'), self::and_list(array_slice($people, 0, 4)));
        }
        $text .= ' ' . __('Courses award PACE CE credit (FAGD/MAGD).', 'gps-courses');
        if ($d['upcoming']) {
            $c    = $d['upcoming'][0];
            $bits = array_filter([
                $c['ce'] > 0 ? Credits::format($c['ce']) . ' ' . __('CE credits', 'gps-courses') : '',
                null !== $c['price'] && $c['price'] > 0 ? sprintf(__('from %s', 'gps-courses'), self::money($c['price'])) : '',
            ]);
            /* translators: 1: course title, 2: dates, 3: CE and price */
            $text .= ' ' . sprintf(__('Next: %1$s, %2$s%3$s.', 'gps-courses'), self::plain($c['title']), self::plain($c['when']), $bits ? ' — ' . implode(', ', $bits) : '');
        } elseif ($d['past']) {
            $c = $d['past'][0];
            /* translators: 1: course title, 2: dates */
            $text .= ' ' . sprintf(__('New dates are being scheduled; the most recent was %1$s (%2$s).', 'gps-courses'), self::plain($c['title']), self::plain($c['when']));
        }
        return $text;
    }

    protected static function course_faqs(array $t, array $d) {
        $faqs = isset($t['faqs']) ? (array) $t['faqs'] : [];
        $pace = self::pace_sentence();
        $faqs[] = ['q' => __('Are these courses accredited for CE?', 'gps-courses'), 'a' => $pace];
        if ($d['upcoming']) {
            $list = array_map(function ($c) {
                return self::plain($c['title']) . ' (' . self::plain($c['when']) . ($c['ce'] > 0 ? ', ' . Credits::format($c['ce']) . ' CE' : '') . ')';
            }, $d['upcoming']);
            $faqs[] = ['q' => __('When is the next course?', 'gps-courses'), 'a' => self::and_list($list) . '.'];
        } else {
            $faqs[] = ['q' => __('When is the next course?', 'gps-courses'), 'a' => __('New dates are being scheduled. Use "Notify me" on this page and we will email you as soon as they are published.', 'gps-courses')];
        }
        if ($d['people']) {
            $faqs[] = ['q' => __('Who teaches these courses?', 'gps-courses'), 'a' => self::and_list(wp_list_pluck($d['people'], 'full')) . '.'];
        }
        $faqs[] = ['q' => __('Where are the courses held?', 'gps-courses'), 'a' => sprintf(
            /* translators: 1: street, 2: city line */
            __('In person at %1$s, %2$s (Atlanta metro), in the clinical setting of the Dental Implant Center of Georgia Prosthodontics.', 'gps-courses'),
            $d['location']['street'], $d['location']['city']
        )];
        $faqs[] = ['q' => __('How do I contact GPS?', 'gps-courses'), 'a' => sprintf(
            /* translators: %s: email */
            __('Email %s or use the contact form. GIA, our assistant on every page, answers questions 24/7.', 'gps-courses'),
            $d['email']
        )];
        return $faqs;
    }

    protected static function pace_faqs(array $d) {
        $faqs = [
            ['q' => __('Is GPS Dental Training an ADA CERP provider?', 'gps-courses'), 'a' => sprintf(
                /* translators: %s: PACE provider ID */
                __("No. GPS Dental Training's courses are approved through the Academy of General Dentistry's PACE program (Provider ID #%s). GPS is not an ADA CERP Recognized Provider.", 'gps-courses'),
                $d['pace_id']
            )],
            ['q' => __('Will my state board accept PACE credit?', 'gps-courses'), 'a' => __('Many state dental boards accept PACE-approved continuing education. Requirements vary by state, so please confirm with your state dental board.', 'gps-courses')],
            ['q' => __('Do the credits count toward my FAGD or MAGD?', 'gps-courses'), 'a' => __('Yes. GPS is a Nationally Approved PACE Program Provider for FAGD/MAGD credit.', 'gps-courses')],
            ['q' => __('How do I get my CE certificate?', 'gps-courses'), 'a' => __('After the course GPS issues your CE certificate with your credits, the course name and our PACE Provider ID. Your certificates and credit history stay in My Account › CE Credits, and every certificate has a public validation link.', 'gps-courses')],
            ['q' => __('I lost my certificate. How do I get a copy?', 'gps-courses'), 'a' => sprintf(
                /* translators: %s: email */
                __('Download it again from My Account › CE Credits, or email %s.', 'gps-courses'),
                $d['email']
            )],
        ];
        return $faqs;
    }

    /** Monthly Seminars facts from gpsc_catalog(). */
    protected static function seminar_data(array $t) {
        $cat = function_exists('gpsc_catalog') ? gpsc_catalog() : ['seminars' => []];
        $s   = !empty($cat['seminars']) ? $cat['seminars'][0] : null;
        if (!$s) {
            return ['seminar' => null];
        }
        $product  = (int) get_post_meta((int) $s['id'], '_gps_seminar_product_id', true);
        $wc       = $product && function_exists('wc_get_product') ? wc_get_product($product) : null;
        $tuition  = $wc && $wc->get_price() > 0 ? (float) $wc->get_price() : (float) $s['tuition'];
        $url      = $product && 'publish' === get_post_status($product) ? (string) get_permalink($product) : (string) $s['url'];
        $sessions = !empty($s['program_sessions']) ? (int) $s['program_sessions'] : 10;
        $per      = !empty($s['ce_per_session']) ? 0 + $s['ce_per_session'] : 2;
        $total    = !empty($s['ce_total']) ? 0 + $s['ce_total'] : $sessions * $per;
        $mod      = !empty($s['moderator']['full']) ? $s['moderator']['full'] : '';
        $topics   = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) get_option(Seminar_Page::OPT_TOPICS, Seminar_Page::default_topics())) as $line) {
            $parts = array_map('trim', explode('|', $line, 2));
            if ('' !== $parts[0]) {
                $topics[] = ['title' => $parts[0], 'text' => isset($parts[1]) ? $parts[1] : ''];
            }
        }
        $answer = sprintf(
            /* translators: 1: sessions, 2: moderator, 3: CE per session, 4: CE total, 5: tuition, 6: address */
            __('Yes. GPS Monthly Seminars is a %1$d-session study club, one evening a month%2$s, with %3$s PACE CE credits per session (%4$s CE in total) for a tuition of %5$s. Members join at any time; membership starts at the next session. Sessions are held at %6$s (Atlanta metro).', 'gps-courses'),
            $sessions,
            /* translators: %s: moderator */
            $mod ? ', ' . sprintf(__('moderated by %s', 'gps-courses'), $mod) : '',
            $per, $total, self::money($tuition),
            trim(self::location()['street'] . ', ' . self::location()['short'], ', ')
        );
        $next = !empty($s['sessions']) ? $s['sessions'][0] : null;
        return [
            'seminar' => [
                'title'    => self::plain($s['title']),
                'url'      => $url,
                'tuition'  => $tuition,
                'sessions' => $sessions,
                'per'      => $per,
                'total'    => $total,
                'moderator' => $mod,
                'moderator_url' => !empty($s['moderator']['url']) ? $s['moderator']['url'] : '',
                'next'     => $next,
                'upcoming' => array_slice((array) $s['sessions'], 0, 6),
                'topics'   => $topics,
            ],
            'answer'  => $answer,
            'faqs'    => isset($s['faqs']) ? array_map(function ($f) { return ['q' => $f['q'], 'a' => $f['a']]; }, (array) $s['faqs']) : [],
        ];
    }

    /** Hub cards: every topic with a published page, plus a short status line. */
    public static function hub_cards() {
        $cards = [];
        foreach (self::topics() as $key => $t) {
            if ('hub' === $key || !($url = self::url($key))) {
                continue;
            }
            $meta = '';
            if ('courses' === $t['kind']) {
                $d    = self::data($key, true);
                $last = $d['past'] && '' !== (string) $d['past'][0]['start'] ? strtotime($d['past'][0]['start']) : false;
                $meta = $d['upcoming']
                    /* translators: %d: count */
                    ? sprintf(_n('%d upcoming course', '%d upcoming courses', count($d['upcoming']), 'gps-courses'), count($d['upcoming'])) . ' · ' . self::plain($d['upcoming'][0]['when'])
                    /* translators: %s: month and year */
                    : ($last ? sprintf(__('Last held %s', 'gps-courses'), date_i18n('M Y', $last)) : __('New dates coming soon', 'gps-courses'));
            } elseif ('seminar' === $t['kind']) {
                $meta = __('Enrolling all year', 'gps-courses');
            } elseif ('archive' === $t['kind']) {
                $meta = __('Course archive', 'gps-courses');
            } else {
                $meta = __('Guide', 'gps-courses');
            }
            $cards[] = ['key' => $key, 'label' => $t['label'], 'text' => isset($t['card']) ? $t['card'] : '', 'meta' => $meta, 'url' => $url];
        }
        return $cards;
    }

    /* ============================================================
     * Schema (joins Yoast's graph through AI_Search::merge_graph)
     * ============================================================ */

    public static function schema_nodes() {
        $key = self::context();
        if ('' === $key) {
            return [];
        }
        $url   = (string) get_permalink(get_queried_object_id());
        $nodes = [];
        if ('hub' === $key) {
            $items = [];
            foreach (self::hub_cards() as $i => $c) {
                $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'url' => $c['url'], 'name' => $c['label']];
            }
            if ($items) {
                $nodes[] = ['@type' => 'ItemList', '@id' => $url . '#topics', 'name' => self::plain(get_the_title()), 'itemListElement' => $items];
            }
            return $nodes;
        }
        $d     = self::data($key);
        $items = [];
        $listed = in_array($d['kind'], ['courses', 'archive'], true) ? array_merge($d['upcoming'], $d['past']) : [];
        foreach ($listed as $i => $c) {
            $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'url' => $c['url'], 'name' => self::plain($c['title'])];
        }
        if ($items) {
            $nodes[] = ['@type' => 'ItemList', '@id' => $url . '#courses', 'name' => self::plain($d['topic']['title']), 'itemListElement' => $items];
        }
        $qa  = [];
        $faq = [];
        if ('' !== $d['answer'] && !empty($d['topic']['question'])) {
            $qa[] = ['q' => $d['topic']['question'], 'a' => $d['answer']];
        }
        foreach (array_merge($qa, $d['faqs']) as $f) {
            $q = self::plain($f['q']);
            $a = self::plain($f['a']);
            if ('' !== $q && '' !== $a) {
                $faq[] = ['@type' => 'Question', 'name' => $q, 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $a]];
            }
        }
        if ($faq) {
            $nodes[] = ['@type' => 'FAQPage', '@id' => $url . '#faq', 'isPartOf' => ['@id' => $url], 'mainEntity' => $faq];
        }
        return $nodes;
    }

    /** schema.org type for the page's WebPage node. */
    public static function webpage_type() {
        $key = self::context();
        if ('' === $key) {
            return '';
        }
        $t = self::topic($key);
        return in_array($t['kind'], ['hub', 'courses', 'archive'], true) ? 'CollectionPage' : 'WebPage';
    }
}
