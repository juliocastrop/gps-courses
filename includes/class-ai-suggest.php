<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * "AI suggestions" box in the course editor (plan F5): drafts of the summary
 * (tagline), FAQs, the meta description and missing image alt texts, written
 * by GIA's Gemini connection (filter wcrp_ai_generate, GIA 1.2.0+) from the
 * course's own data only.
 *
 * Drafts never save themselves: "Accept" fills the editor's own fields
 * (tagline, FAQ rows) and they are saved with Update like any other edit.
 * Two exceptions save right away on Accept: image alt texts (they belong to
 * the media item) and the meta description (Yoast keeps it in its own box,
 * whose hidden field is filled too so Update doesn't undo it).
 *
 * Every draft is checked against the course data: a price, year, month or CE
 * number that the course doesn't have marks the draft "check" and leaves it
 * unticked.
 */
class AI_Suggest {

    const NONCE = 'gpsc_ai_suggest';

    public static function init() {
        add_action('add_meta_boxes_gps_event', [__CLASS__, 'add_box']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
        add_action('wp_ajax_gpsc_ai_suggest', [__CLASS__, 'ajax_suggest']);
        add_action('wp_ajax_gpsc_ai_save_alt', [__CLASS__, 'ajax_save_alt']);
        add_action('wp_ajax_gpsc_ai_save_meta', [__CLASS__, 'ajax_save_meta']);
    }

    /** Is GIA's AI service there? */
    public static function available() {
        return (bool) has_filter('wcrp_ai_generate');
    }

    /** This month's AI usage from GIA: ['calls' => int, 'tokens' => int] or null. */
    public static function usage() {
        $all = function_exists('wcrp_ai_usage') ? wcrp_ai_usage() : apply_filters('wcrp_ai_usage', null);
        if (!is_array($all)) {
            return null;
        }
        $month = isset($all[current_time('Y-m')]) ? $all[current_time('Y-m')] : (isset($all['calls']) ? $all : null);
        if (!is_array($month)) {
            return ['calls' => 0, 'tokens' => 0];
        }
        $tokens = isset($month['tokens']) ? (int) $month['tokens'] : (int) ($month['input_tokens'] ?? 0) + (int) ($month['output_tokens'] ?? 0);
        return ['calls' => (int) ($month['calls'] ?? 0), 'tokens' => $tokens];
    }

    public static function add_box() {
        add_meta_box('gpsc_ai_suggest', __('AI suggestions', 'gps-courses'), [__CLASS__, 'render_box'], 'gps_event', 'normal', 'default');
    }

    public static function enqueue($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!in_array($hook, ['post.php', 'post-new.php'], true) || !$screen || 'gps_event' !== $screen->post_type) {
            return;
        }
        $js  = GPSC_PATH . 'assets/js/gps-ai-suggest.js';
        $css = GPSC_PATH . 'assets/css/gps-ai-suggest.css';
        wp_enqueue_style('gps-ai-suggest', GPSC_URL . 'assets/css/gps-ai-suggest.css', [], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
        wp_enqueue_script('gps-ai-suggest', GPSC_URL . 'assets/js/gps-ai-suggest.js', [], file_exists($js) ? (string) filemtime($js) : GPSC_VERSION, true);
        wp_localize_script('gps-ai-suggest', 'gpsAiSuggest', [
            'ajax'  => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE),
            'i18n'  => [
                'working'   => __('Writing drafts…', 'gps-courses'),
                'error'     => __('The suggestions could not be created. Try again in a minute.', 'gps-courses'),
                'accept'    => __('Accept', 'gps-courses'),
                'discard'   => __('Discard', 'gps-courses'),
                'accepted'  => __('Added to the editor. Click Update to save it.', 'gps-courses'),
                'saved'     => __('Saved.', 'gps-courses'),
                'addFaqs'   => __('Add ticked questions to the course FAQs', 'gps-courses'),
                'current'   => __('Current:', 'gps-courses'),
                'none'      => __('(empty)', 'gps-courses'),
                'summary'   => __('Summary (tagline)', 'gps-courses'),
                'faqs'      => __('FAQ drafts', 'gps-courses'),
                'meta'      => __('Meta description', 'gps-courses'),
                'alt'       => __('Image alt texts', 'gps-courses'),
                'altNote'   => __('Written from the file name and the course, not from the photo: check it matches.', 'gps-courses'),
                'check'     => __('Check:', 'gps-courses'),
                'keep'      => __('Keep this question', 'gps-courses'),
                'noYoast'   => __('Yoast SEO box not found on this screen: copy the text into it by hand.', 'gps-courses'),
                'noAlt'     => __('Every image of this course already has alt text.', 'gps-courses'),
            ],
        ]);
    }

    public static function render_box($post) {
        $usage = self::usage();
        ?>
        <div class="gps-ais" data-post="<?php echo (int) $post->ID; ?>">
            <p class="gps-ais__lead"><?php esc_html_e('Drafts from the course description, objectives, agenda, dates and price. Nothing is saved until you accept it and click Update.', 'gps-courses'); ?></p>
            <?php if (!self::available()) : ?>
                <p class="gps-ais__off"><?php esc_html_e('Needs GIA (WC Cart Recovery Pro) 1.2.0 or later, which shares its Gemini connection with GPS Courses.', 'gps-courses'); ?></p>
            <?php else : ?>
                <p class="gps-ais__actions">
                    <button type="button" class="gps-ais__btn gps-ais__btn--primary" data-kind="summary_faq"><?php esc_html_e('Suggest summary & FAQ', 'gps-courses'); ?></button>
                    <button type="button" class="gps-ais__btn" data-kind="meta_alt"><?php esc_html_e('Suggest meta & alt texts', 'gps-courses'); ?></button>
                </p>
                <div class="gps-ais__status" role="status" aria-live="polite"></div>
                <div class="gps-ais__results"></div>
            <?php endif; ?>
            <?php if ($usage) : ?>
                <p class="gps-ais__usage"><?php
                    /* translators: 1: calls, 2: tokens */
                    echo esc_html(sprintf(__('AI usage this month (GIA chat and suggestions): %1$s calls · %2$s tokens', 'gps-courses'), number_format_i18n($usage['calls']), number_format_i18n($usage['tokens'])));
                ?></p>
            <?php endif; ?>
        </div>
        <?php
    }

    /* ============================================================
     * Course facts
     * ============================================================ */

    protected static function plain($s) {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags((string) $s), ENT_QUOTES, 'UTF-8')));
    }

    /** The facts the model may use, and the values the checker accepts. */
    protected static function facts($post_id) {
        $d = Course_Page::data($post_id);
        $prices = [];
        foreach ((array) $d['tickets'] as $t) {
            if (isset($t['price']) && null !== $t['price']) {
                $prices[] = (float) $t['price'];
            }
        }
        $agenda = [];
        foreach ((array) $d['agenda'] as $day) {
            foreach ((array) ($day['rows'] ?? []) as $row) {
                if ('session' === ($row['kind'] ?? 'session')) {
                    $agenda[] = self::plain(($day['short'] ?? '') . ' ' . ($row['start'] ?? '') . ' ' . ($row['title'] ?? ''));
                }
            }
        }
        $facts = array_filter([
            'Course'             => self::plain($d['title']),
            'Current summary'    => self::plain($d['tagline']),
            'Dates'              => self::plain($d['when']) . ('' !== $d['times'] ? ' (' . self::plain($d['times']) . ')' : ''),
            'Location'           => self::plain(implode(', ', array_filter([$d['venue'], $d['address'], $d['city']]))),
            'CE credits'         => '' !== $d['ce'] ? $d['ce'] . ' PACE CE credits (GPS Dental Training is a Nationally Approved PACE Program Provider for FAGD/MAGD credit, Provider ID #' . AI_Search::pace_id() . ')' : '',
            'Price'              => $prices ? implode(' / ', array_map(function ($p) { return '$' . number_format($p, floor($p) == $p ? 0 : 2); }, array_unique($prices))) : '',
            'Instructors'        => implode('; ', wp_list_pluck((array) $d['speakers'], 'full')),
            'Format'             => self::plain($d['format']),
            'Who should attend'  => self::plain($d['audience']),
            'Prerequisites'      => self::plain($d['prereq']),
            'Included'           => implode('; ', array_map([__CLASS__, 'plain'], (array) $d['included'])),
            'Learning objectives' => implode(' | ', array_map([__CLASS__, 'plain'], (array) $d['objectives'])),
            'Agenda'             => implode(' | ', array_slice(array_filter($agenda), 0, 30)),
            'Description'        => wp_trim_words(self::plain($d['overview']), 350, '…'),
            'Contact'            => Course_Page::contact_email() . ' (email only, never a phone number)',
        ]);
        $years  = array_unique(array_filter([substr((string) $d['start'], 0, 4), substr((string) $d['end'], 0, 4)]));
        $months = [];
        foreach (array_filter([$d['start'], $d['end']]) as $ymd) {
            $ts = strtotime($ymd);
            if ($ts) {
                $months[] = strtolower(date('F', $ts));
                $months[] = strtolower(date('M', $ts));
            }
        }
        return [
            'text'   => $facts,
            'data'   => $d,
            'prices' => $prices,
            'years'  => $years,
            'months' => array_unique($months),
            'ce'     => is_numeric($d['ce']) ? (float) $d['ce'] : null,
        ];
    }

    /** Problems in a draft: numbers the course doesn't have. */
    public static function check($text, array $f) {
        $issues = [];
        if (preg_match_all('/\$\s?([\d,]+(?:\.\d{1,2})?)/', $text, $m)) {
            foreach ($m[1] as $raw) {
                $v = (float) str_replace(',', '', $raw);
                $ok = false;
                foreach ($f['prices'] as $p) {
                    if (abs($p - $v) < 0.01) {
                        $ok = true;
                    }
                }
                if (!$ok) {
                    /* translators: %s: price */
                    $issues[] = sprintf(__('price %s is not a ticket price', 'gps-courses'), '$' . $raw);
                }
            }
        }
        if (preg_match_all('/\b(20\d\d)\b/', $text, $m)) {
            foreach (array_unique($m[1]) as $y) {
                if (!in_array($y, $f['years'], true)) {
                    /* translators: %s: year */
                    $issues[] = sprintf(__('year %s is not the course year', 'gps-courses'), $y);
                }
            }
        }
        // A month next to a day or a year ("May 1", "September 2027"), never "May I…"
        if (preg_match_all('/\b(January|February|March|April|May|June|July|August|September|October|November|December|Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)\.?\s+(?:\d{1,2}\b|20\d\d\b)/', $text, $m)) {
            foreach (array_unique($m[1]) as $mo) {
                $mo = strtolower('sept' === strtolower($mo) ? 'sep' : $mo);
                if (!in_array($mo, $f['months'], true)) {
                    /* translators: %s: month */
                    $issues[] = sprintf(__('month %s is not the course month', 'gps-courses'), ucfirst($mo));
                }
            }
        }
        if (null !== $f['ce'] && preg_match_all('/(\d+(?:\.\d+)?)\s*(?:PACE\s*)?CE\b/i', $text, $m)) {
            foreach ($m[1] as $n) {
                $seminar = 2.0 === (float) $n && preg_match('/seminar|session|study club/i', $text); // "2 CE per session" belongs to the seminars
                if (abs((float) $n - $f['ce']) > 0.01 && !$seminar) {
                    /* translators: %s: number */
                    $issues[] = sprintf(__('%s CE does not match the course', 'gps-courses'), $n);
                }
            }
        }
        if (preg_match('/\(?\d{3}\)?[\s.-]\d{3}[\s.-]\d{4}/', $text)) {
            $issues[] = __('contains a phone number', 'gps-courses');
        }
        if (preg_match('/\bCERP\b/i', $text)) {
            $issues[] = __('mentions ADA CERP (GPS is PACE only)', 'gps-courses');
        }
        return array_values(array_unique($issues));
    }

    /* ============================================================
     * Generation
     * ============================================================ */

    protected static function prompt($kind, array $f, array $extra) {
        $lines = [];
        foreach ($f['text'] as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        $rules = "Rules: write in English for dentists. Use ONLY the facts below; never invent prices, dates, CE numbers, equipment, live-patient work or accreditations. GPS Dental Training is a PACE provider only (never say ADA CERP). Never give a phone number. No emojis, no hype words like \"revolutionary\".";
        if ('summary_faq' === $kind) {
            $task = "Task: return JSON {\"summary\": string, \"faqs\": [{\"q\": string, \"a\": string}]}.\n"
                . "- summary: one or two sentences (max 200 characters) saying what the dentist learns and does hands-on.\n"
                . "- faqs: 3 to 5 questions a dentist would ask before registering, each answered in 1-3 sentences from the facts. Skip a question when the facts don't answer it. Do not repeat these existing questions: " . ($extra['existing'] ? implode(' | ', $extra['existing']) : 'none') . '.';
        } else {
            $task = "Task: return JSON {\"meta\": string, \"alt\": [{\"id\": number, \"alt\": string}]}.\n"
                . "- meta: a meta description of 140-155 characters with the course name, the city and the CE credits.\n"
                . "- alt: for each image below, a short factual alt text (max 120 characters) based on its file name and the course; describe what the photo most likely shows without guessing details. Images: "
                . ($extra['images'] ? wp_json_encode($extra['images']) : '[]');
        }
        return $rules . "\n\n" . $task . "\n\nFacts:\n" . implode("\n", $lines);
    }

    /** JSON object from the model's text (code fences tolerated), or null. */
    protected static function parse($text) {
        $text = trim((string) $text);
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text);
        $start = strpos($text, '{');
        $end   = strrpos($text, '}');
        if (false === $start || false === $end) {
            return null;
        }
        $data = json_decode(substr($text, $start, $end - $start + 1), true);
        return is_array($data) ? $data : null;
    }

    public static function ajax_suggest() {
        check_ajax_referer(self::NONCE, 'nonce');
        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        $kind    = isset($_POST['kind']) && 'meta_alt' === $_POST['kind'] ? 'meta_alt' : 'summary_faq';
        if (!$post_id || 'gps_event' !== get_post_type($post_id) || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => __('Not allowed.', 'gps-courses')], 403);
        }
        if (!self::available()) {
            wp_send_json_error(['message' => __('GIA 1.2.0 or later is needed.', 'gps-courses')], 400);
        }
        $f = self::facts($post_id);

        $extra = ['existing' => [], 'images' => []];
        if ('summary_faq' === $kind) {
            foreach (Course_Page::course_faqs($post_id) as $row) {
                $extra['existing'][] = self::plain($row['q']);
            }
            foreach ((array) Course_Page::default_faqs() as $row) {
                $extra['existing'][] = self::plain($row['q']);
            }
        } else {
            $ids = array_merge([(int) get_post_thumbnail_id($post_id)], (array) $f['data']['gallery']);
            foreach (array_unique(array_filter(array_map('intval', $ids))) as $aid) {
                if ('' === trim((string) get_post_meta($aid, '_wp_attachment_image_alt', true))) {
                    $extra['images'][] = ['id' => $aid, 'file' => wp_basename((string) get_attached_file($aid)), 'title' => self::plain(get_the_title($aid))];
                }
            }
            $extra['images'] = array_slice($extra['images'], 0, 12);
        }

        $res = apply_filters('wcrp_ai_generate', null, self::prompt($kind, $f, $extra), [
            'max_tokens'  => 'summary_faq' === $kind ? 1400 : 900,
            'temperature' => 0.3,
            'json'        => true,
            'source'      => 'gps-ai-suggest',
        ]);
        $text = is_array($res) ? (string) ($res['text'] ?? '') : (is_string($res) ? $res : '');
        $data = self::parse($text);
        if (!$data || (is_array($res) && !empty($res['error']) && '' === $text)) {
            wp_send_json_error(['message' => __('The suggestions could not be created. Try again in a minute.', 'gps-courses')], 502);
        }

        $out = ['kind' => $kind];
        if ('summary_faq' === $kind) {
            $summary = sanitize_text_field((string) ($data['summary'] ?? ''));
            $out['summary'] = ['text' => $summary, 'current' => (string) get_post_meta($post_id, Course_Page::META_TAGLINE, true), 'issues' => self::check($summary, $f)];
            $out['faqs'] = [];
            foreach (array_slice((array) ($data['faqs'] ?? []), 0, 6) as $row) {
                $q = sanitize_text_field((string) ($row['q'] ?? ''));
                $a = sanitize_textarea_field((string) ($row['a'] ?? ''));
                if ('' !== $q && '' !== $a) {
                    $out['faqs'][] = ['q' => $q, 'a' => $a, 'issues' => self::check($q . ' ' . $a, $f)];
                }
            }
        } else {
            $meta = sanitize_text_field((string) ($data['meta'] ?? ''));
            $out['meta'] = ['text' => $meta, 'current' => (string) get_post_meta($post_id, '_yoast_wpseo_metadesc', true), 'issues' => self::check($meta, $f)];
            $allowed = wp_list_pluck($extra['images'], 'id');
            $out['alt'] = [];
            foreach ((array) ($data['alt'] ?? []) as $row) {
                $aid = (int) ($row['id'] ?? 0);
                $alt = sanitize_text_field((string) ($row['alt'] ?? ''));
                if ($aid && '' !== $alt && in_array($aid, $allowed, true)) {
                    $out['alt'][] = ['id' => $aid, 'alt' => $alt, 'thumb' => (string) wp_get_attachment_image_url($aid, 'thumbnail'), 'issues' => self::check($alt, $f)];
                }
            }
        }
        wp_send_json_success($out);
    }

    /** Meta description: saved right away (Yoast's own field is also filled, so Update keeps it). */
    public static function ajax_save_meta() {
        check_ajax_referer(self::NONCE, 'nonce');
        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        $meta    = isset($_POST['meta']) ? sanitize_text_field(wp_unslash($_POST['meta'])) : '';
        if (!$post_id || 'gps_event' !== get_post_type($post_id) || !current_user_can('edit_post', $post_id) || '' === $meta) {
            wp_send_json_error(['message' => __('Not allowed.', 'gps-courses')], 403);
        }
        update_post_meta($post_id, '_yoast_wpseo_metadesc', $meta);
        wp_send_json_success();
    }

    /** Alt text belongs to the media item: saved right away. */
    public static function ajax_save_alt() {
        check_ajax_referer(self::NONCE, 'nonce');
        $aid = isset($_POST['attachment_id']) ? absint($_POST['attachment_id']) : 0;
        $alt = isset($_POST['alt']) ? sanitize_text_field(wp_unslash($_POST['alt'])) : '';
        if (!$aid || !wp_attachment_is_image($aid) || !current_user_can('edit_post', $aid) || '' === $alt) {
            wp_send_json_error(['message' => __('Not allowed.', 'gps-courses')], 403);
        }
        update_post_meta($aid, '_wp_attachment_image_alt', $alt);
        wp_send_json_success();
    }
}
