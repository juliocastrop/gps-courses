<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * "Questions & answers" for the Home, About and Contact pages: short answers
 * that AI assistants and search engines can quote, plus their FAQPage schema
 * in Yoast's graph (AI_Search::merge_graph).
 *
 *   - About and Contact: printed by their GPS templates (page-about.php,
 *     page-contact.php) while those templates are on;
 *   - Home: the "GPS FAQ" Elementor widget (widgets/faq.php), set "home".
 *
 * Answers use the live facts: contact email, address, PACE provider ID and
 * the Monthly Seminars program. Filter the sets with gpsc_page_faqs.
 */
class Page_Faqs {

    public static function init() {
        add_action('wp_enqueue_scripts', [__CLASS__, 'register_assets'], 5);
        add_action('elementor/frontend/after_register_styles', [__CLASS__, 'register_assets']);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets'], 120);
    }

    public static function register_assets() {
        $css = GPSC_PATH . 'assets/css/gps-faqs.css';
        wp_register_style('gps-faqs', GPSC_URL . 'assets/css/gps-faqs.css', [], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
    }

    /** About and Contact templates print their set: load the stylesheet there. */
    public static function enqueue_assets() {
        if ('' !== self::current_set()) {
            wp_enqueue_style('gps-faqs');
        }
    }

    /** Placeholder values used in the answers. */
    protected static function facts() {
        $loc = class_exists(__NAMESPACE__ . '\\Topic_Pages') ? Topic_Pages::location() : ['street' => '6320 Sugarloaf Parkway', 'city' => 'Duluth, GA 30097'];
        return [
            '{email}'    => Course_Page::contact_email(),
            '{pace_id}'  => AI_Search::pace_id(),
            '{address}'  => trim($loc['street'] . ', ' . $loc['city'], ', '),
            '{sessions}' => (string) (class_exists(__NAMESPACE__ . '\\Seminar_Page') ? (int) apply_filters('gpsc_seminar_program_sessions', Seminar_Page::PROGRAM_SESSIONS, 0) : 10),
            '{per}'      => (string) (class_exists(__NAMESPACE__ . '\\Seminar_Page') ? Seminar_Page::CE_PER_SESSION : 2),
        ];
    }

    /** Question sets: [set => [[q, a], …]] with placeholders filled. */
    public static function sets() {
        $sets = [
            'home' => [
                ['q' => __('What is GPS Dental Training?', 'gps-courses'), 'a' => __('A training center in Duluth, Georgia (Atlanta metro) offering hands-on continuing education courses and a monthly study club for dentists in surgical, restorative and digital dentistry. It was founded by Dr. Carlos A. Castro, DDS, FACP, a board-certified prosthodontist.', 'gps-courses'),
                    'a_no_seminars' => __('A training center in Duluth, Georgia (Atlanta metro) offering hands-on continuing education courses for dentists in surgical, restorative and digital dentistry. It was founded by Dr. Carlos A. Castro, DDS, FACP, a board-certified prosthodontist.', 'gps-courses')],
                ['q' => __('Are the courses accredited for CE?', 'gps-courses'), 'a' => __('Yes. GPS Dental Training is a Nationally Approved PACE Program Provider for FAGD/MAGD credit (Provider ID #{pace_id}).', 'gps-courses')],
                ['q' => __('Who are the courses for?', 'gps-courses'), 'a' => __('Dentists, dental technicians and dental assistants, depending on the course. Each course page lists who should attend and any prerequisites.', 'gps-courses')],
                ['q' => __('How do I register?', 'gps-courses'), 'a' => __('Choose a course and register online. Your ticket with its QR code arrives by email right after payment and is also saved in My Account.', 'gps-courses')],
                ['q' => __('How can I contact GPS?', 'gps-courses'), 'a' => __('Email {email} or use the contact form. GIA, our assistant on every page, answers questions 24/7.', 'gps-courses')],
            ],
            'about' => [
                ['q' => __('Who founded GPS Dental Training?', 'gps-courses'), 'a' => __('Dr. Carlos A. Castro, DDS, FACP, a board-certified prosthodontist and Fellow of the American College of Prosthodontists.', 'gps-courses')],
                ['q' => __('Where do the courses take place?', 'gps-courses'), 'a' => __('In the clinical setting of the Dental Implant Center of Georgia Prosthodontics and its in-house laboratory, Prostho Dental Lab, at {address}.', 'gps-courses')],
                ['q' => __('What is the Georgia Prosthodontics Study Club?', 'gps-courses'), 'a' => __('The GPS Monthly Seminars: {sessions} sessions, one evening a month, with literature reviews, case presentations and treatment planning. Each session awards {per} PACE CE credits.', 'gps-courses'), 'seminars' => true],
            ],
            'contact' => [
                ['q' => __('What is the fastest way to reach GPS?', 'gps-courses'), 'a' => __('For course questions, ask GIA (bottom right) at any time. For anything else, use this form or email {email}.', 'gps-courses')],
                ['q' => __('How do I get a copy of my CE certificate?', 'gps-courses'), 'a' => __("Download it from My Account › CE Credits, or write to us and we'll send it.", 'gps-courses')],
                ['q' => __("Can I get a refund if I can't attend?", 'gps-courses'), 'a' => __('It depends on how far ahead you cancel; each course page shows its refund policy. Monthly Seminars tuition is not refundable or transferable.', 'gps-courses'),
                    'a_no_seminars' => __('It depends on how far ahead you cancel; each course page shows its refund policy.', 'gps-courses')],
            ],
        ];
        // Monthly Seminars hidden from the public (Settings › Monthly Seminars): an entry
        // flagged 'seminars' => true (only about the program) is dropped, and an entry with
        // 'a_no_seminars' answers with that text instead. Both keys are removed either way.
        $public = Seminars::is_public();
        foreach ($sets as $key => $faqs) {
            foreach ($faqs as $i => $f) {
                if (!$public && !empty($f['seminars'])) {
                    unset($sets[$key][$i]);
                    continue;
                }
                if (!$public && isset($f['a_no_seminars'])) {
                    $sets[$key][$i]['a'] = $f['a_no_seminars'];
                }
                unset($sets[$key][$i]['seminars'], $sets[$key][$i]['a_no_seminars']);
            }
            $sets[$key] = array_values($sets[$key]);
        }
        $facts = self::facts();
        foreach ($sets as $key => $faqs) {
            foreach ($faqs as $i => $f) {
                $sets[$key][$i]['a'] = strtr($f['a'], $facts);
            }
        }
        return apply_filters('gpsc_page_faqs', $sets);
    }

    public static function get($set) {
        $sets = self::sets();
        return isset($sets[$set]) ? $sets[$set] : [];
    }

    /** Set shown on the current page, or '' (front page = home; About / Contact while their GPS templates are on). */
    public static function current_set() {
        static $set = null;
        if (null !== $set) {
            return $set;
        }
        if (!did_action('wp')) {
            return '';
        }
        $id = (int) get_queried_object_id();
        if (class_exists(__NAMESPACE__ . '\\About_Page') && 'about' === About_Page::context()) {
            $set = 'about';
        } elseif (class_exists(__NAMESPACE__ . '\\Contact_Page') && $id && $id === (int) Contact_Page::page_id() && Contact_Page::is_active()) {
            $set = 'contact';
        } elseif (is_front_page() && self::front_page_has_widget() && apply_filters('gpsc_home_faqs_schema', true)) {
            $set = 'home'; // the GPS FAQ widget on the home page shows this set
        } else {
            $set = '';
        }
        return $set;
    }

    /** Does the front page's Elementor layout hold the GPS FAQ widget? (Schema only for questions people can see.) */
    protected static function front_page_has_widget() {
        $id = (int) get_option('page_on_front');
        if (!$id) {
            return false;
        }
        $data = (string) get_post_meta($id, '_elementor_data', true);
        return false !== strpos($data, '"widgetType":"gps-faq"');
    }

    /** The section's HTML. $args: title, eyebrow, open (index of the open item, -1 = none), class. */
    public static function render($set, array $args = []) {
        $faqs = self::get($set);
        if (!$faqs) {
            return '';
        }
        $args = array_merge([
            'title'   => __('Questions & answers', 'gps-courses'),
            'eyebrow' => '',
            'open'    => 0,
            'class'   => '',
        ], $args);
        $hid = 'gps-faqs-h-' . sanitize_html_class($set);
        ob_start();
        ?>
        <section class="gps-faqs<?php echo $args['class'] ? ' ' . esc_attr($args['class']) : ''; ?>" aria-labelledby="<?php echo esc_attr($hid); ?>">
            <?php if ('' !== $args['eyebrow']) : ?><p class="gps-faqs__eyebrow"><?php echo esc_html($args['eyebrow']); ?></p><?php endif; ?>
            <h2 class="gps-faqs__title" id="<?php echo esc_attr($hid); ?>"><?php echo esc_html($args['title']); ?></h2>
            <div class="gps-faqs__list">
                <?php foreach ($faqs as $i => $f) : ?>
                    <details class="gps-faqs__item"<?php echo (int) $args['open'] === $i ? ' open' : ''; ?>>
                        <summary><?php echo esc_html($f['q']); ?></summary>
                        <p><?php echo esc_html($f['a']); ?></p>
                    </details>
                <?php endforeach; ?>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    /** FAQPage node for the current page, or []. */
    public static function schema_nodes() {
        $set = self::current_set();
        $faqs = '' !== $set ? self::get($set) : [];
        if (!$faqs) {
            return [];
        }
        $url = is_front_page() ? home_url('/') : (string) get_permalink(get_queried_object_id());
        return [[
            '@type'      => 'FAQPage',
            '@id'        => $url . '#faq',
            'isPartOf'   => ['@id' => $url],
            'mainEntity' => array_map(function ($f) {
                return ['@type' => 'Question', 'name' => $f['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f['a']]];
            }, $faqs),
        ]];
    }
}
