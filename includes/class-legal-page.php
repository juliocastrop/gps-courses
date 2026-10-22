<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Terms & Privacy page (the site's privacy policy page) served by the plugin
 * (templates/page-legal.php) in the GPS design: one H1, a table of contents,
 * one card per section.
 *
 * The legal text itself stays where it is edited today (the page's Elementor
 * text, or its content): the template reads it and splits it at its headings,
 * so nothing is copied. Section "Our AI assistant (GIA)" is added from the
 * live GIA settings (storage times, retention, IP shortening) while GIA is
 * active.
 *
 * Reversible: Settings › Website pages › "Terms & Privacy" = Elementor
 * (default) | GPS design; editors preview with ?gps_legal_template=1 / =0.
 */
class Legal_Page {

    const QUERY_ARG    = 'gps_legal_template';
    const OPT_TEMPLATE = 'gps_legal_template'; // elementor | gps

    /** @var bool|null */
    protected static $use = null;

    public static function init() {
        add_filter('template_include', [__CLASS__, 'template'], 99);
        add_action('template_redirect', [__CLASS__, 'no_cache_preview'], 1);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets'], 110);
        add_action('wp_enqueue_scripts', [__CLASS__, 'skip_elementor_post_css'], 999);
        add_filter('body_class', [__CLASS__, 'body_class']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        foreach ([self::OPT_TEMPLATE, 'gps_contact_email', 'wcrp_gia_retention_months', 'wcrp_gia_truncate_ip'] as $opt) {
            add_action('update_option_' . $opt, [__CLASS__, 'purge']);
            add_action('add_option_' . $opt, [__CLASS__, 'purge']);
        }
        // The GIA section's facts changed: the page's "Last updated" date moves too
        foreach (['wcrp_gia_retention_months', 'wcrp_gia_truncate_ip'] as $opt) {
            add_action('update_option_' . $opt, [__CLASS__, 'stamp']);
        }
        add_action('update_option_' . self::OPT_TEMPLATE, [__CLASS__, 'stamp']);
        add_action('add_option_' . self::OPT_TEMPLATE, [__CLASS__, 'stamp']);
    }

    /* ============================================================
     * Routing
     * ============================================================ */

    /** The privacy policy page (Settings › Privacy in WordPress), or 0. */
    public static function page_id() {
        $id = (int) get_option('wp_page_for_privacy_policy', 0);
        if ($id && 'page' === get_post_type($id) && 'publish' === get_post_status($id)) {
            return $id;
        }
        $page = get_page_by_path('privacy-policy-terms-and-conditions', OBJECT, 'page');
        return ($page && 'publish' === $page->post_status) ? (int) $page->ID : 0;
    }

    public static function site_mode() {
        return 'gps' === get_option(self::OPT_TEMPLATE, 'elementor') ? 'gps' : 'elementor';
    }

    public static function preview_flag() {
        if (!isset($_GET[self::QUERY_ARG])) {
            return null;
        }
        $id = self::page_id();
        if (!$id || !current_user_can('edit_post', $id)) {
            return null;
        }
        return '0' !== sanitize_key(wp_unslash($_GET[self::QUERY_ARG]));
    }

    public static function is_active() {
        if (null !== self::$use) {
            return self::$use;
        }
        if (!did_action('wp')) {
            return false;
        }
        $id = self::page_id();
        if (!$id || !is_page($id) || is_embed() || post_password_required($id)) {
            return self::$use = false;
        }
        if (isset($_GET['elementor-preview']) || (class_exists('\\Elementor\\Plugin') && isset(\Elementor\Plugin::$instance->preview) && \Elementor\Plugin::$instance->preview->is_preview_mode())) {
            return self::$use = false;
        }
        $preview = self::preview_flag();
        $use     = null !== $preview ? $preview : 'gps' === self::site_mode();
        return self::$use = (bool) apply_filters('gpsc_legal_page_template', $use, $id);
    }

    public static function template($template) {
        if (!self::is_active()) {
            return $template;
        }
        $ours = GPSC_PATH . 'templates/page-legal.php';
        return file_exists($ours) ? $ours : $template;
    }

    public static function no_cache_preview() {
        $id = self::page_id();
        if (null === self::preview_flag() || !$id || !is_page($id)) {
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow', true);
        }
    }

    public static function body_class($classes) {
        if (self::is_active()) {
            $classes[] = 'gps-legal-page';
        }
        return $classes;
    }

    public static function skip_elementor_post_css() {
        if (self::is_active()) {
            wp_dequeue_style('elementor-post-' . self::page_id());
        }
    }

    public static function enqueue_assets() {
        if (!self::is_active()) {
            return;
        }
        $deps    = wp_style_is('gps-forms', 'registered') ? ['gps-forms'] : [];
        $catalog = GPSC_PATH . 'assets/css/gps-catalog.css';
        $css     = GPSC_PATH . 'assets/css/gps-legal.css';
        wp_enqueue_style('gps-catalog', GPSC_URL . 'assets/css/gps-catalog.css', $deps, file_exists($catalog) ? (string) filemtime($catalog) : GPSC_VERSION);
        wp_enqueue_style('gps-legal', GPSC_URL . 'assets/css/gps-legal.css', ['gps-catalog'], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
    }

    public static function purge() {
        $id = self::page_id();
        if ($id && is_callable(['\\FlyingPress\\Purge', 'purge_url'])) {
            call_user_func(['\\FlyingPress\\Purge', 'purge_url'], get_permalink($id));
        }
    }

    const OPT_UPDATED = 'gps_legal_updated'; // timestamp of the last change to the generated part

    public static function stamp() {
        update_option(self::OPT_UPDATED, time(), false);
    }

    public static function register_settings() {
        register_setting('gps_site_pages_settings', self::OPT_TEMPLATE, [
            'type' => 'string', 'default' => 'elementor',
            'sanitize_callback' => function ($v) { return 'gps' === $v ? 'gps' : 'elementor'; },
        ]);
    }

    /* ============================================================
     * Content
     * ============================================================ */

    /** The legal text as edited today: the page's Elementor text widgets, else its content. */
    protected static function source_html($id) {
        $html = '';
        $raw  = (string) get_post_meta($id, '_elementor_data', true);
        $data = '' !== $raw ? json_decode($raw, true) : null;
        if (is_array($data)) {
            $walk = function ($nodes) use (&$walk, &$html) {
                foreach ((array) $nodes as $n) {
                    if (isset($n['widgetType']) && 'text-editor' === $n['widgetType'] && !empty($n['settings']['editor'])) {
                        $html .= "\n" . $n['settings']['editor'];
                    }
                    if (!empty($n['elements'])) {
                        $walk($n['elements']);
                    }
                }
            };
            $walk($data);
        }
        if ('' === trim($html)) {
            $html = (string) get_post_field('post_content', $id);
        }
        return $html;
    }

    /**
     * Parts (Terms, Privacy) with their sections, split at the text's headings:
     * h1 = a part, h2 = a section; everything else goes into the current section.
     *
     * @return array{parts: array, intro: string}
     */
    public static function document($id) {
        $html  = self::source_html($id);
        $parts = [];
        $intro = '';
        if ('' === trim($html) || !class_exists('\\DOMDocument')) {
            return ['parts' => [], 'intro' => ''];
        }
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="gps-legal-src">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        $root = $doc->getElementById('gps-legal-src');
        if (!$root) {
            return ['parts' => [], 'intro' => ''];
        }
        $part = null;
        $sec  = null;
        $used = [];
        $uid  = function ($base) use (&$used) {
            $base = '' !== $base ? $base : 'section-' . (count($used) + 1);
            $id   = $base;
            for ($n = 2; isset($used[$id]); $n++) {
                $id = $base . '-' . $n;
            }
            $used[$id] = true;
            return $id;
        };
        $flush_sec = function () use (&$part, &$sec, &$parts) {
            if ($sec) {
                if (null === $part) {
                    $part = ['title' => '', 'id' => '', 'intro' => '', 'sections' => []];
                }
                $part['sections'][] = $sec;
                $sec = null;
            }
        };
        $flush_part = function () use (&$part, &$parts, $flush_sec) {
            $flush_sec();
            if ($part && $part['sections']) {
                $parts[] = $part;
            }
            $part = null;
        };
        foreach (iterator_to_array($root->childNodes) as $node) {
            $name = $node instanceof \DOMElement ? strtolower($node->nodeName) : '';
            if ('hr' === $name || ($node instanceof \DOMText && '' === trim($node->textContent))) {
                continue;
            }
            $text = trim(preg_replace('/\s+/u', ' ', $node->textContent));
            if ('h1' === $name) {
                $flush_part();
                $part = ['title' => $text, 'id' => sanitize_title($text), 'intro' => '', 'sections' => []];
                continue;
            }
            if ('h2' === $name) {
                $flush_sec();
                $slug = sanitize_title(preg_replace('/^\d+\.\s*/', '', $text));
                $sec  = ['title' => $text, 'id' => $uid('' !== $slug ? 'section-' . $slug : ''), 'html' => ''];
                continue;
            }
            $chunk = $doc->saveHTML($node);
            if ($sec) {
                $sec['html'] .= $chunk;
            } elseif ($part) {
                $part['intro'] .= $chunk; // text between a part's title and its first section: shown under the title
            } else {
                $intro .= $chunk; // above the first title: company line and old effective date (the hero shows both)
            }
        }
        $flush_part();
        foreach ($parts as &$p) {
            $p['intro'] = wp_kses_post(self::strip_attrs($p['intro']));
            foreach ($p['sections'] as &$s) {
                $s['html'] = wp_kses_post(self::strip_attrs($s['html']));
            }
        }
        unset($p, $s);
        return ['parts' => $parts, 'intro' => wp_kses_post(self::strip_attrs($intro))];
    }

    /** Drop the editor's leftovers (data-start / data-end) from the markup. */
    protected static function strip_attrs($html) {
        return preg_replace('/\s(?:data-[a-z0-9-]+|style|class|id)="[^"]*"/i', '', (string) $html);
    }

    /** "Our AI assistant (GIA)" from the live GIA settings, or null when GIA isn't active. */
    public static function gia_section() {
        if (!defined('WCRP_VERSION')) {
            return null;
        }
        $email  = class_exists(__NAMESPACE__ . '\\Course_Page') ? Course_Page::contact_email() : get_option('admin_email');
        $months = class_exists('WCRP_GIA_Privacy') && is_callable(['WCRP_GIA_Privacy', 'retention_months'])
            ? (int) \WCRP_GIA_Privacy::retention_months()
            : (int) get_option('wcrp_gia_retention_months', 12);
        $short  = class_exists('WCRP_GIA_Insights') && is_callable(['WCRP_GIA_Insights', 'truncate_ip_enabled'])
            ? (bool) \WCRP_GIA_Insights::truncate_ip_enabled()
            : 'no' !== get_option('wcrp_gia_truncate_ip', 'yes');
        $keep   = $months > 0
            /* translators: %d: months */
            ? sprintf(_n('We delete conversations %d month after they start; a chat with an open request to our team is kept until we answer it.', 'We delete conversations %d months after they start; a chat with an open request to our team is kept until we answer it.', $months, 'gps-courses'), $months)
            : __('We keep conversations until you ask us to delete them.', 'gps-courses');
        $paras = [
            __('Our website assistant, GIA, answers questions about our courses using Google Gemini. When you chat with GIA we store the conversation on our servers to answer you, to follow up when you ask our team to contact you, and to improve our answers.', 'gps-courses'),
            __('Your browser keeps your recent chat messages for 24 hours so the conversation continues across pages. A first-party cookie (wcrp_ai_sid) remembers the chat session for 7 days, so we can tell when a registration follows a chat, and a cookie (wcrp_visitor_id) recognizes returning visitors for up to one year.', 'gps-courses'),
            trim(($short ? __('We shorten IP addresses.', 'gps-courses') . ' ' : '') . $keep),
            sprintf(
                /* translators: %s: email address */
                __('Please do not share health information or payment details in the chat. To see or delete your conversations, write to %s.', 'gps-courses'),
                $email
            ),
        ];
        return [
            'title' => __('Our AI assistant (GIA)', 'gps-courses'),
            'id'    => 'section-ai-assistant',
            'html'  => implode('', array_map(function ($p) { return '<p>' . esc_html($p) . '</p>'; }, $paras)),
        ];
    }

    /** Everything the template needs. */
    public static function data() {
        $id  = self::page_id();
        $doc = self::document($id);
        $parts = $doc['parts'];
        // GIA section: last section of the privacy part, numbered after the others
        $gia  = self::gia_section();
        $last = count($parts) - 1;
        if ($gia && $parts && false !== stripos($parts[$last]['title'], 'privacy')) {
            $tail = end($parts[$last]['sections']);
            if ($tail && preg_match('/^(\d+)\./', $tail['title'], $m)) {
                $gia['title'] = ((int) $m[1] + 1) . '. ' . $gia['title']; // numbered like the text's own sections
            }
            $gia['new'] = true;
            $parts[$last]['sections'][] = $gia;
        }
        // "Last updated": the page's own edit, or a later change to the generated GIA section
        $stamp   = max((int) get_post_modified_time('U', true, $id), (int) get_option(self::OPT_UPDATED, 0));
        $contact = class_exists(__NAMESPACE__ . '\\Contact_Page') && Contact_Page::page_id() ? get_permalink(Contact_Page::page_id()) : home_url('/contact/');
        return apply_filters('gpsc_legal_page_data', [
            'id'       => $id,
            'title'    => __('Terms & Privacy', 'gps-courses'),
            'company'  => 'GPS Dental Training LLC',
            'updated'  => $stamp ? wp_date(get_option('date_format'), $stamp) : '',
            'source'   => $parts ? '' : self::source_html($id),
            'email'    => class_exists(__NAMESPACE__ . '\\Course_Page') ? Course_Page::contact_email() : get_option('admin_email'),
            'parts'    => $parts,
            'contact'  => $contact,
        ]);
    }
}
