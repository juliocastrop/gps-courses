<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Meta description fallbacks and length cap (Yoast SEO).
 *
 * Runs last on wpseo_metadesc (priority 99), after Yoast and the plugin's
 * own page filters (Course_Page, Seminar_Page, Topic_Pages, Shop_Cart):
 *
 *   - A description that is already set (Yoast field, Yoast template or a
 *     GPS filter) is kept; when it is longer than gpsc_metadesc_max (160)
 *     it is cut at a word boundary with "…" (Yoast recommends ≤ ~155-160).
 *   - When there is none, one is built:
 *       faculty profile (/team/<slug>/)  name, credential — tagline/headline. First bio sentence.
 *       Terms & Privacy page             a fixed summary (filter gpsc_legal_metadesc)
 *       course catalog (/courses/)       a fixed summary
 *       any other singular page / post   its manual excerpt, else the first paragraph
 *                                        of 50+ characters of its text (Elementor text
 *                                        widgets or post content, shortcodes stripped)
 *     Built descriptions are at most FALLBACK_MAX (155) characters.
 *
 * og:description is only filled in when Yoast has none either; a set one is
 * never changed. Filter gpsc_metadesc_fallback ($text, $context) changes or
 * disables (return '') a built description.
 */
class Meta_Descriptions {

    const MAX          = 160; // longer descriptions are cut (filter gpsc_metadesc_max)
    const FALLBACK_MAX = 155; // built descriptions
    const MIN_PARAGRAPH = 50; // shorter paragraphs are not a description

    /** @var string|null built description for this request (cached) */
    protected static $built = null;

    public static function init() {
        add_filter('wpseo_metadesc', [__CLASS__, 'metadesc'], 99);
        add_filter('wpseo_opengraph_desc', [__CLASS__, 'og_desc'], 99);
        // Hello Elementor prints its own <meta name="description"> from the excerpt: with Yoast active that is a duplicate tag.
        add_action('after_setup_theme', function () {
            if (defined('WPSEO_VERSION')) {
                add_filter('hello_elementor_description_meta_tag', '__return_false');
            }
        }, 20);
    }

    /**
     * Fixed descriptions for pages with no usable text of their own (form-only pages),
     * by page slug. Filter gpsc_metadesc_pages.
     */
    protected static function page_descriptions() {
        return (array) apply_filters('gpsc_metadesc_pages', [
            'referrals' => __('Referral form for dentists: refer a patient to Dr. Carlos Castro and the Georgia Prosthodontics team in Duluth, Georgia.', 'gps-courses'),
        ]);
    }

    /* ============================================================
     * Filters
     * ============================================================ */

    /** wpseo_metadesc: keep (capped) or fill in. */
    public static function metadesc($desc) {
        $desc = is_string($desc) ? $desc : (is_scalar($desc) ? (string) $desc : '');
        if ('' !== trim($desc)) {
            return self::cap($desc);
        }
        $built = self::fallback();
        return '' !== $built ? $built : $desc;
    }

    /** wpseo_opengraph_desc: only when Yoast has none. */
    public static function og_desc($desc) {
        $desc = is_string($desc) ? $desc : (is_scalar($desc) ? (string) $desc : '');
        if ('' !== trim($desc)) {
            return $desc;
        }
        $built = self::fallback();
        return '' !== $built ? $built : $desc;
    }

    /** Cut a description longer than gpsc_metadesc_max at a word boundary ("…" included). */
    public static function cap($desc) {
        $max   = max(50, (int) apply_filters('gpsc_metadesc_max', self::MAX));
        $plain = self::plain($desc);
        if (self::len($plain) <= $max) {
            return $desc;
        }
        return self::fit($plain, $max - 1);
    }

    /* ============================================================
     * Fallbacks
     * ============================================================ */

    /** The description built for the current request, or ''. */
    public static function fallback() {
        if (null !== self::$built) {
            return self::$built;
        }
        $context = '';
        $text    = '';
        try {
            if (is_singular('gps_speaker')) {
                $context = 'speaker';
                $text    = self::speaker_description((int) get_queried_object_id());
            } elseif (class_exists(__NAMESPACE__ . '\\Legal_Page') && ($lid = Legal_Page::page_id()) && is_page($lid)) {
                $context = 'legal';
                $text    = self::legal_description();
            } elseif (is_post_type_archive('gps_event')) {
                $context = 'catalog';
                $text    = self::catalog_description();
            } elseif (is_singular()) {
                $context = 'content';
                $obj     = get_queried_object();
                $pages   = self::page_descriptions();
                if (is_page() && $obj && isset($obj->post_name, $pages[$obj->post_name])) {
                    $text = (string) $pages[$obj->post_name];
                } else {
                    $text = self::content_description((int) get_queried_object_id());
                }
            }
        } catch (\Throwable $e) {
            error_log('GPS Courses: meta description fallback failed: ' . $e->getMessage());
            $text = '';
        }
        $text = '' !== $context ? (string) apply_filters('gpsc_metadesc_fallback', $text, $context) : '';
        $text = self::plain($text);
        if (self::has_phone($text)) {
            $text = ''; // GPS publishes no phone number: a built description never shows one
        }
        return self::$built = ('' !== $text ? self::fit($text, self::FALLBACK_MAX) : '');
    }

    /** Forget the cached result (tests, or a second main query). */
    public static function reset() {
        self::$built = null;
    }

    /** "Name, DDS — tagline. First sentence of the bio." */
    public static function speaker_description($sid) {
        if (!$sid || !class_exists(__NAMESPACE__ . '\\Course_Page')) {
            return '';
        }
        $s = class_exists(__NAMESPACE__ . '\\About_Page') ? About_Page::speaker($sid) : Course_Page::speaker($sid);
        if (!$s) {
            return '';
        }
        $name = self::plain($s['full']);
        $role = '';
        foreach (['tagline', 'headline', 'title'] as $k) {
            if (isset($s[$k]) && '' !== self::plain($s[$k])) {
                $role = self::plain($s[$k]);
                break;
            }
        }
        $bio      = self::plain(strip_shortcodes((string) get_post_field('post_content', $sid)));
        $sentence = self::first_sentence($bio);

        $head = $name;
        if ('' !== $role && false === stripos($name, $role)) {
            $head .= ' — ' . $role;
        }
        $head = rtrim($head, " \t.,;:") . '.';
        if ('' === $sentence) {
            return '' !== $name ? $head : '';
        }
        // The head alone when the sentence would have to be cut too short to read
        $out = $head . ' ' . $sentence;
        if (self::len($out) > self::FALLBACK_MAX && self::len($head) > self::FALLBACK_MAX - 40) {
            return $head;
        }
        return $out;
    }

    public static function legal_description() {
        $text = __('Terms & Conditions and Privacy Policy of GPS Dental Training LLC: course registration, payments, cancellations, CE credits and your personal data.', 'gps-courses');
        return (string) apply_filters('gpsc_legal_metadesc', $text);
    }

    public static function catalog_description() {
        return __('Upcoming hands-on dental CE courses at GPS Dental Training in Duluth, GA: implant, restorative and digital dentistry, with dates, instructors and CE credits.', 'gps-courses');
    }

    /** Manual excerpt, else the first paragraph of 50+ characters of the page text. */
    public static function content_description($post_id) {
        $post = $post_id ? get_post($post_id) : null;
        if (!$post || post_password_required($post)) {
            return '';
        }
        if (has_excerpt($post)) {
            $excerpt = self::plain(strip_shortcodes((string) $post->post_excerpt));
            if (self::len($excerpt) >= self::MIN_PARAGRAPH && !self::has_phone($excerpt)) {
                return $excerpt;
            }
        }
        foreach ([self::elementor_html($post->ID), (string) $post->post_content] as $html) {
            $p = self::first_paragraph($html);
            if ('' !== $p) {
                return $p;
            }
        }
        return '';
    }

    /** HTML of the text widgets of an Elementor page, in order ('' when it is not built with Elementor). */
    public static function elementor_html($post_id) {
        if ('builder' !== get_post_meta($post_id, '_elementor_edit_mode', true)) {
            return '';
        }
        $raw  = get_post_meta($post_id, '_elementor_data', true);
        $data = is_array($raw) ? $raw : (is_string($raw) && '' !== $raw ? json_decode($raw, true) : null);
        if (!is_array($data)) {
            return '';
        }
        $keys = [
            'text-editor' => ['editor'],
            'icon-box'    => ['description_text'],
            'image-box'   => ['description_text'],
            'testimonial' => ['testimonial_content'],
        ];
        $html = '';
        $walk = function ($nodes) use (&$walk, &$html, $keys) {
            foreach ((array) $nodes as $n) {
                if (!is_array($n)) {
                    continue;
                }
                $type = isset($n['widgetType']) ? (string) $n['widgetType'] : '';
                if (isset($keys[$type])) {
                    foreach ($keys[$type] as $k) {
                        if (!empty($n['settings'][$k]) && is_string($n['settings'][$k])) {
                            $html .= "\n<p>" . $n['settings'][$k] . "</p>\n";
                        }
                    }
                }
                if (!empty($n['elements'])) {
                    $walk($n['elements']);
                }
            }
        };
        $walk($data);
        return $html;
    }

    /** First paragraph of at least MIN_PARAGRAPH characters, as plain text ('' none). */
    public static function first_paragraph($html) {
        $html = (string) $html;
        if ('' === trim($html)) {
            return '';
        }
        $html = strip_shortcodes($html);
        $html = preg_replace('/\[\/?[a-z0-9_-]+[^\]]*\]/i', ' ', $html); // shortcodes not registered here
        $html = preg_replace('/<!--.*?-->/s', ' ', $html);                 // block comments
        $html = preg_replace('#<(script|style|noscript|iframe|svg|form|figure|figcaption|table|nav|button)\b.*?</\1>#is', ' ', $html);
        $html = preg_replace('#<h[1-6]\b.*?</h[1-6]>#is', "\n\n", $html);  // headings are titles, not descriptions
        $chunks = preg_split('#</p>|<br\s*/?>\s*<br\s*/?>|</li>|</div>|</blockquote>|\R\s*\R#i', $html);
        foreach ((array) $chunks as $chunk) {
            $text = self::plain($chunk);
            if (self::len($text) >= self::MIN_PARAGRAPH && preg_match('/\p{L}{3,}/u', $text) && !self::has_phone($text)) {
                return $text;
            }
        }
        return '';
    }

    /* ============================================================
     * Text helpers
     * ============================================================ */

    /** Tags, entities and extra whitespace out. */
    public static function plain($text) {
        $text = html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xC2\xA0", ' ', $text);
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /** A phone number such as 770-381-9333, (770) 381 9333 or +1 770.381.9333. */
    public static function has_phone($text) {
        return (bool) preg_match('/(?<!\d)(?:\+?1[\s.\-]?)?\(?\d{3}\)?[\s.\-]?\d{3}[\s.\-]\d{4}(?!\d)/', (string) $text);
    }

    public static function len($text) {
        return function_exists('mb_strlen') ? mb_strlen((string) $text, 'UTF-8') : strlen((string) $text);
    }

    protected static function sub($text, $start, $length) {
        return function_exists('mb_substr') ? mb_substr((string) $text, $start, $length, 'UTF-8') : substr((string) $text, $start, $length);
    }

    /**
     * At most $limit characters, cut at a word boundary with "…" (the ellipsis
     * counts). Dangling punctuation before the ellipsis goes.
     */
    public static function fit($text, $limit) {
        $text  = self::plain($text);
        $limit = max(10, (int) $limit);
        if (self::len($text) <= $limit) {
            return $text;
        }
        $cut   = self::sub($text, 0, $limit); // one more than kept: shows whether the cut falls on a space
        $space = function_exists('mb_strrpos') ? mb_strrpos($cut, ' ', 0, 'UTF-8') : strrpos($cut, ' ');
        $cut   = (false !== $space && $space >= (int) ($limit * 0.6)) ? self::sub($cut, 0, $space) : self::sub($cut, 0, $limit - 1);
        $cut   = preg_replace('/[\s,;:.\-–—(\/&]+$/u', '', $cut);
        return $cut . '…';
    }

    /** The first sentence of a text (abbreviations such as "Dr." or "A." do not end it). */
    public static function first_sentence($text) {
        $text = self::plain($text);
        if ('' === $text) {
            return '';
        }
        $abbr = ['dr', 'mr', 'mrs', 'ms', 'prof', 'st', 'jr', 'sr', 'inc', 'ltd', 'co', 'vs', 'no', 'dds', 'dmd', 'phd', 'msc', 'ms', 'e.g', 'i.e', 'etc', 'u.s', 'univ', 'dept'];
        $offset = 0;
        while (preg_match('/([.!?])(["”’)]?)\s+(?=["“(]?\p{Lu}|\d)/u', $text, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $end    = $m[0][1] + strlen($m[1][0]) + strlen($m[2][0]);
            $before = substr($text, 0, $m[1][1]);
            $word   = preg_match('/([\p{L}.]+)$/u', $before, $w) ? strtolower($w[1]) : '';
            $offset = $m[0][1] + strlen($m[0][0]);
            if ('.' === $m[1][0] && ('' !== $word && (in_array($word, $abbr, true) || 1 === self::len($word) || false !== strpos($word, '.')))) {
                continue; // "Dr." · "A." · "D.D.S."
            }
            return trim(substr($text, 0, $end));
        }
        return $text;
    }
}
