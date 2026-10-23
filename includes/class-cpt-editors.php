<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Agenda, Speaker and Sponsor edit screens in the GPS admin look
 * (post.php / post-new.php for gps_schedule, gps_speaker, gps_sponsor).
 *
 * Presentation only, same approach as the Ticket types and Monthly seminars
 * editors. The cards are printed under the title (edit_form_after_title) in
 * place of the old meta boxes and post the same fields (same names, same
 * nonces, printed first), so the existing save handlers are untouched:
 *   gps_schedule  Schedules::save_schedule_meta
 *   gps_speaker   PostTypes::save_speaker_meta + About_Page::save_meta_box
 *   gps_sponsor   Course_Page::save_sponsor_meta
 * admin-cpt-editor.js moves the real post title, Publish / Update buttons,
 * slug editor, featured image box and Order box into the cards (after
 * post.js has bound them); without it WordPress's own title, Publish box and
 * side boxes stay where they are and every field still posts.
 *
 * The agenda card (Schedules::edit_screen) uses the shared shell below.
 */
class CPT_Editors {

    const TYPES = ['gps_schedule', 'gps_speaker', 'gps_sponsor'];

    public static function init() {
        add_action('edit_form_after_title', [__CLASS__, 'screen']);
        add_action('edit_form_after_editor', [__CLASS__, 'speaker_close']);
        add_action('add_meta_boxes', [__CLASS__, 'remove_boxes'], 99);
        add_action('add_meta_boxes_gps_sponsor', [__CLASS__, 'remove_boxes'], 99);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
        // The editors draw their own two columns: one WordPress column
        add_filter('screen_layout_columns', [__CLASS__, 'layout_columns']);
        foreach (self::TYPES as $type) {
            add_filter('get_user_option_screen_layout_' . $type, [__CLASS__, 'layout_one']);
        }
    }

    public static function layout_columns($columns) {
        foreach (self::TYPES as $type) {
            $columns[$type] = 1;
        }
        return $columns;
    }

    public static function layout_one() {
        return 1;
    }

    /** The boxes the cards replace (their fields are in the cards). */
    public static function remove_boxes($post_type = '') {
        $post_type = is_string($post_type) && '' !== $post_type ? $post_type : (string) get_post_type();
        $boxes = [
            'gps_schedule' => ['gps_schedule_meta'],
            'gps_speaker'  => ['gps_speaker_meta', 'gps_speaker_profile'],
            'gps_sponsor'  => ['gps_sponsor_link', 'postexcerpt'],
        ];
        if (!isset($boxes[$post_type])) {
            return;
        }
        foreach ($boxes[$post_type] as $box) {
            foreach (['normal', 'advanced', 'side'] as $context) {
                remove_meta_box($box, $post_type, $context);
            }
        }
    }

    /* ============================================================
     * Assets (agenda has its own script on top, see Schedules)
     * ============================================================ */

    public static function is_screen($post_type = null) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || 'post' !== $screen->base) {
            return false;
        }
        return null === $post_type ? in_array($screen->post_type, self::TYPES, true) : $post_type === $screen->post_type;
    }

    public static function enqueue($hook = '') {
        if (!in_array($hook, ['post.php', 'post-new.php'], true) || !self::is_screen()) {
            return;
        }
        self::enqueue_shell(get_current_screen()->post_type);
    }

    /** Settings look + the shared editor CSS / JS (also used by the agenda screen). */
    public static function enqueue_shell($post_type) {
        Seminars::enqueue_look();
        $css = GPSC_PATH . 'assets/css/admin-cpt-editor.css';
        $js  = GPSC_PATH . 'assets/js/admin-cpt-editor.js';
        wp_enqueue_style('gps-cpt-editor', GPSC_URL . 'assets/css/admin-cpt-editor.css', ['gps-settings'], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
        // After post.js has bound the Publish box (the buttons are moved, not copied)
        wp_enqueue_script('gps-cpt-editor', GPSC_URL . 'assets/js/admin-cpt-editor.js', ['jquery', 'post'], file_exists($js) ? (string) filemtime($js) : GPSC_VERSION, true);
        $nouns = self::nouns($post_type);
        wp_localize_script('gps-cpt-editor', 'gpsCptEditor', [
            'i18n' => [
                'publish'   => $nouns['publish'],
                'save'      => $nouns['save'],
                'saveDraft' => __('Save draft', 'gps-courses'),
                'untitled'  => $nouns['new'],
            ],
        ]);
    }

    protected static function nouns($post_type) {
        switch ($post_type) {
            case 'gps_speaker':
                return [
                    'publish' => __('Publish speaker', 'gps-courses'),
                    'save'    => __('Update speaker', 'gps-courses'),
                    'new'     => __('New speaker', 'gps-courses'),
                ];
            case 'gps_sponsor':
                return [
                    'publish' => __('Publish sponsor', 'gps-courses'),
                    'save'    => __('Update sponsor', 'gps-courses'),
                    'new'     => __('New sponsor', 'gps-courses'),
                ];
            default:
                return [
                    'publish' => __('Publish agenda', 'gps-courses'),
                    'save'    => __('Update agenda', 'gps-courses'),
                    'new'     => __('New agenda', 'gps-courses'),
                ];
        }
    }

    /* ============================================================
     * Shell shared by the three screens
     * ============================================================ */

    /**
     * Wrapper, header and the opening of the cards column. $o: back_url,
     * back_label, fallback (heading when untitled), lead (escaped HTML).
     * Close it with aside().
     */
    public static function open(\WP_Post $post, array $o) {
        $type = get_post_type_object($post->post_type);
        $can_publish = $type && current_user_can($type->cap->publish_posts);
        $title = (string) $post->post_title;
        ?>
        <div id="gps-settings" class="gps-ce" data-can-publish="<?php echo $can_publish ? '1' : '0'; ?>">
            <header class="gps-ce-header">
                <div class="gps-ce-header__text">
                    <a class="gps-ce-back" href="<?php echo esc_url($o['back_url']); ?>"><span aria-hidden="true">←</span> <?php echo esc_html($o['back_label']); ?></a>
                    <h1 class="gps-set-h1" data-gps-heading><?php echo esc_html('' !== $title && 'Auto Draft' !== $title ? $title : $o['fallback']); ?></h1>
                    <?php if (!empty($o['lead'])) : ?>
                        <p class="gps-ce-lead"><?php echo $o['lead']; // already escaped ?></p>
                    <?php endif; ?>
                </div>
            </header>

            <div class="gps-ce-layout">
                <div class="gps-ce-main">
        <?php
    }

    /**
     * Closes the cards column and prints the side column (Save card) and the
     * wrapper's end. $o: save_before (escaped HTML above the buttons), help
     * (escaped HTML under them), order_slot (bool), aside_extra (escaped HTML).
     */
    public static function aside(\WP_Post $post, array $o = []) {
        $id = (int) $post->ID;
        $is_new = 'auto-draft' === $post->post_status;
        ?>
                </div>

                <aside class="gps-ce-aside" aria-label="<?php esc_attr_e('Save', 'gps-courses'); ?>">
                    <section class="gps-set-card gps-ce-card gps-ce-card--side" aria-labelledby="gps-ce-save-h">
                        <div class="gps-set-card__head"><h2 id="gps-ce-save-h"><?php esc_html_e('Save', 'gps-courses'); ?></h2></div>
                        <?php if (!empty($o['save_before'])) { echo $o['save_before']; // already escaped ?><?php } ?>
                        <?php if (!$is_new && 'publish' !== $post->post_status) : ?>
                            <p class="gps-ce-note"><?php esc_html_e('Draft: not on the site until you publish it.', 'gps-courses'); ?></p>
                        <?php endif; ?>
                        <div class="gps-ce-save" data-gps-save-slot></div>
                        <div class="gps-ce-preview" data-gps-preview-slot></div>
                        <?php if (!empty($o['help'])) : ?>
                            <p class="gps-ce-muted"><?php echo $o['help']; // already escaped ?></p>
                        <?php endif; ?>
                        <details class="gps-ce-more" data-gps-more hidden>
                            <summary><?php esc_html_e('More options', 'gps-courses'); ?></summary>
                            <div class="gps-ce-more__body" data-gps-misc-slot></div>
                        </details>
                        <div class="gps-ce-save__meta">
                            <?php if (!$is_new && current_user_can('delete_post', $id) && 'trash' !== $post->post_status) : ?>
                                <a class="gps-ce-trash" href="<?php echo esc_url(get_delete_post_link($id)); ?>"><?php esc_html_e('Move to trash', 'gps-courses'); ?></a>
                            <?php endif; ?>
                            <span class="gps-ce-muted"><?php
                            if ($is_new) {
                                esc_html_e('Not saved yet', 'gps-courses');
                            } else {
                                /* translators: %s: date and time */
                                echo esc_html(sprintf(__('Last saved %s', 'gps-courses'), date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($post->post_modified))));
                            }
                            ?></span>
                        </div>
                    </section>
                    <?php if (!empty($o['order_slot'])) : ?>
                        <div class="gps-ce-order" data-gps-order-slot></div>
                    <?php endif; ?>
                    <?php if (!empty($o['aside_extra'])) { echo $o['aside_extra']; // already escaped ?><?php } ?>
                </aside>
            </div>
        </div>
        <?php
    }

    /* ============================================================
     * Screens
     * ============================================================ */

    public static function screen($post) {
        if (!($post instanceof \WP_Post)) {
            return;
        }
        if ('gps_sponsor' === $post->post_type) {
            self::sponsor_screen($post);
        } elseif ('gps_speaker' === $post->post_type) {
            self::speaker_open($post);
        }
    }

    /* -------- Sponsor -------- */

    public static function sponsor_screen(\WP_Post $post) {
        wp_nonce_field('gps_sponsor_meta', 'gps_sponsor_nonce');
        $id = (int) $post->ID;
        $url = (string) get_post_meta($id, Course_Page::META_SPONSOR_URL, true);
        $dark = '1' === (string) get_post_meta($id, Course_Page::META_SPONSOR_DARK, true);

        self::open($post, [
            'back_url'   => admin_url('edit.php?post_type=gps_sponsor'),
            'back_label' => __('All sponsors', 'gps-courses'),
            'fallback'   => __('New sponsor', 'gps-courses'),
            'lead'       => esc_html__('Shown on the courses it sponsors and in the Home sponsors strip.', 'gps-courses'),
        ]);
        ?>
                    <section class="gps-set-card gps-ce-card gps-ce-identity" aria-labelledby="gps-ce-sp-h">
                        <h2 class="screen-reader-text" id="gps-ce-sp-h"><?php esc_html_e('Sponsor', 'gps-courses'); ?></h2>
                        <div class="gps-ce-media gps-ce-media--logo">
                            <span class="gps-set-label" id="gps-ce-logo-l"><?php esc_html_e('Logo', 'gps-courses'); ?></span>
                            <div class="gps-ce-image" data-gps-image-slot></div>
                            <p class="gps-set-help"><?php esc_html_e('Featured image: transparent PNG or SVG, about 280 × 112 px.', 'gps-courses'); ?></p>
                        </div>
                        <div class="gps-ce-stack">
                            <div class="gps-set-field gps-ce-name">
                                <label for="title"><?php esc_html_e('Name', 'gps-courses'); ?></label>
                                <div class="gps-ce-name__slot" data-gps-title-slot></div>
                            </div>
                            <div class="gps-set-field">
                                <label for="gps-sponsor-url"><?php esc_html_e('Website', 'gps-courses'); ?></label>
                                <input type="url" id="gps-sponsor-url" name="gps_sponsor_url" class="widefat" value="<?php echo esc_attr($url); ?>" placeholder="https://" aria-describedby="gps-sponsor-url-help">
                                <p class="gps-set-help" id="gps-sponsor-url-help"><?php esc_html_e('Optional link for the logo on course pages.', 'gps-courses'); ?></p>
                            </div>
                            <div class="gps-set-field">
                                <label for="excerpt"><?php esc_html_e('Short description', 'gps-courses'); ?></label>
                                <textarea rows="3" cols="40" name="excerpt" id="excerpt"><?php echo $post->post_excerpt; // textarea_escaped (edit context), as core prints it ?></textarea>
                            </div>
                            <label class="gps-ce-check">
                                <input type="checkbox" name="gps_sponsor_dark_logo" value="1" <?php checked($dark); ?>>
                                <span><?php esc_html_e('Light or white logo: show it on a navy plate', 'gps-courses'); ?></span>
                            </label>
                        </div>
                    </section>
        <?php
        self::aside($post, []);
    }

    /* -------- Speaker -------- */

    /**
     * Opens the cards: Identity, then the Profile page card, which stays open
     * around WordPress's own content editor (the biography). speaker_close()
     * (edit_form_after_editor) ends that card and prints Contact and the
     * Save column. The editor is never moved, so TinyMCE keeps working.
     */
    public static function speaker_open(\WP_Post $post) {
        wp_nonce_field('gps_speaker_meta', 'gps_speaker_nonce');
        wp_nonce_field('gps_speaker_profile', 'gps_speaker_profile_nonce');
        $id = (int) $post->ID;
        $m = function ($key) use ($id) {
            return get_post_meta($id, $key, true);
        };

        $lead = '';
        if ('publish' === $post->post_status) {
            $url = class_exists(__NAMESPACE__ . '\About_Page') ? About_Page::profile_url($id) : '';
            if ('' !== $url) {
                $path = (string) wp_parse_url($url, PHP_URL_PATH);
                $lead = esc_html__('Profile page:', 'gps-courses') . ' <a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html('' !== $path ? $path : $url) . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'gps-courses') . '</span></a>';
            } else {
                $lead = esc_html__('No profile page link yet.', 'gps-courses');
            }
            if (class_exists(__NAMESPACE__ . '\About_Page') && class_exists(__NAMESPACE__ . '\Course_Catalog')) {
                try {
                    $n = count(About_Page::courses_for($id, 50));
                    /* translators: %d: number of upcoming courses */
                    $lead .= ' · ' . esc_html(sprintf(_n('teaches %d upcoming course', 'teaches %d upcoming courses', $n, 'gps-courses'), $n));
                } catch (\Throwable $e) {
                    // The course count is a nicety: never block the editor
                }
            }
        } else {
            $lead = esc_html__('The profile page is created when the speaker is published.', 'gps-courses');
        }

        self::open($post, [
            'back_url'   => admin_url('edit.php?post_type=gps_speaker'),
            'back_label' => __('All speakers', 'gps-courses'),
            'fallback'   => __('New speaker', 'gps-courses'),
            'lead'       => $lead,
        ]);
        ?>
                    <section class="gps-set-card gps-ce-card gps-ce-identity" aria-labelledby="gps-ce-id-h">
                        <h2 class="screen-reader-text" id="gps-ce-id-h"><?php esc_html_e('Speaker', 'gps-courses'); ?></h2>
                        <div class="gps-ce-media gps-ce-media--photo">
                            <span class="gps-set-label"><?php esc_html_e('Photo', 'gps-courses'); ?></span>
                            <div class="gps-ce-image" data-gps-image-slot></div>
                            <p class="gps-set-help"><?php esc_html_e('Featured image: a portrait on a plain light background.', 'gps-courses'); ?></p>
                        </div>
                        <div class="gps-ce-grid gps-ce-grid--2">
                            <div class="gps-set-field gps-ce-span2 gps-ce-name">
                                <label for="title"><?php esc_html_e('Name', 'gps-courses'); ?></label>
                                <div class="gps-ce-name__slot" data-gps-title-slot></div>
                                <div class="gps-ce-slug" data-gps-slug-slot></div>
                            </div>
                            <div class="gps-set-field">
                                <label for="gps-sp-designation"><?php esc_html_e('Designation / Title', 'gps-courses'); ?></label>
                                <input type="text" id="gps-sp-designation" name="gps_designation" value="<?php echo esc_attr($m('_gps_designation')); ?>" class="widefat" placeholder="DDS, PhD">
                            </div>
                            <div class="gps-set-field">
                                <label for="gps-sp-company"><?php esc_html_e('Company / Institution', 'gps-courses'); ?></label>
                                <input type="text" id="gps-sp-company" name="gps_company" value="<?php echo esc_attr($m('_gps_company')); ?>" class="widefat" placeholder="GPS Dental Training">
                            </div>
                        </div>
                    </section>

                    <section class="gps-set-card gps-ce-card gps-ce-profile" aria-labelledby="gps-ce-pp-h">
                        <div class="gps-set-card__head"><h2 id="gps-ce-pp-h"><?php esc_html_e('Profile page', 'gps-courses'); ?></h2></div>
                        <div class="gps-set-field">
                            <label for="gps-sp-headline"><?php esc_html_e('Headline (gold line above the name)', 'gps-courses'); ?></label>
                            <input type="text" id="gps-sp-headline" name="gps_speaker_headline" class="widefat" value="<?php echo esc_attr($m(About_Page::META_HEADLINE)); ?>" placeholder="Diplomate of the American Board of Prosthodontics">
                        </div>
                        <div class="gps-set-field">
                            <label for="gps-sp-tagline"><?php esc_html_e('Tagline (under the name)', 'gps-courses'); ?></label>
                            <input type="text" id="gps-sp-tagline" name="gps_speaker_tagline" class="widefat" value="<?php echo esc_attr($m(About_Page::META_TAGLINE)); ?>" placeholder="Advanced Implant, Cosmetic and Reconstructive Dentistry">
                        </div>
                        <div class="gps-set-field">
                            <label for="gps-sp-facts"><?php esc_html_e('Key facts', 'gps-courses'); ?> <span class="gps-ce-hint"><?php esc_html_e('one per line: Label | value', 'gps-courses'); ?></span></label>
                            <textarea id="gps-sp-facts" name="gps_speaker_facts" class="widefat" rows="4" placeholder="Role | Founder and director, GPS"><?php echo esc_textarea($m(About_Page::META_FACTS)); ?></textarea>
                        </div>
                        <div class="gps-set-field gps-ce-bio">
                            <span class="gps-set-label" id="gps-ce-bio-l"><?php esc_html_e('Biography', 'gps-courses'); ?></span>
                            <p class="gps-set-help"><?php esc_html_e('The main text below. Headings and lists show on the profile as they are.', 'gps-courses'); ?></p>
                        </div>
                        <!-- WordPress's content editor (the biography) follows; speaker_close() ends this card -->
        <?php
    }

    /** edit_form_after_editor: ends the Profile page card, then Contact and Save. */
    public static function speaker_close($post) {
        if (!($post instanceof \WP_Post) || 'gps_speaker' !== $post->post_type) {
            return;
        }
        $id = (int) $post->ID;
        $m = function ($key) use ($id) {
            return get_post_meta($id, $key, true);
        };
        $legacy = (int) $m(About_Page::META_LEGACY);
        $pages = get_pages(['post_status' => 'publish,draft,private', 'sort_column' => 'post_title']);
        $contact = [
            ['id' => 'gps-sp-email', 'name' => 'gps_email', 'type' => 'email', 'label' => __('Email', 'gps-courses'), 'value' => $m('_gps_email'), 'ph' => 'speaker@example.com'],
            ['id' => 'gps-sp-phone', 'name' => 'gps_phone', 'type' => 'text', 'label' => __('Phone', 'gps-courses'), 'value' => $m('_gps_phone'), 'ph' => '+1 (555) 123-4567'],
            ['id' => 'gps-sp-url', 'name' => 'gps_profile_url', 'type' => 'url', 'label' => __('Website / profile URL', 'gps-courses'), 'value' => $m('_gps_profile_url'), 'ph' => 'https://gpsdentaltraining.com/about/', 'help' => __('Optional "View full profile" link on course pages.', 'gps-courses')],
            ['id' => 'gps-sp-linkedin', 'name' => 'gps_social_linkedin', 'type' => 'url', 'label' => __('LinkedIn', 'gps-courses'), 'value' => $m('_gps_social_linkedin'), 'ph' => 'https://linkedin.com/in/username'],
            ['id' => 'gps-sp-facebook', 'name' => 'gps_social_facebook', 'type' => 'url', 'label' => __('Facebook', 'gps-courses'), 'value' => $m('_gps_social_facebook'), 'ph' => 'https://facebook.com/username'],
            ['id' => 'gps-sp-twitter', 'name' => 'gps_social_twitter', 'type' => 'url', 'label' => __('X (Twitter)', 'gps-courses'), 'value' => $m('_gps_social_twitter'), 'ph' => 'https://twitter.com/username'],
        ];
        ?>
                        <details class="gps-ce-legacy"<?php echo $legacy ? ' open' : ''; ?>>
                            <summary><?php esc_html_e('Old profile page', 'gps-courses'); ?></summary>
                            <div class="gps-set-field">
                                <label for="gps-sp-legacy"><?php esc_html_e('Old profile page (redirects here)', 'gps-courses'); ?></label>
                                <select id="gps-sp-legacy" name="gps_speaker_legacy_page" class="widefat">
                                    <option value="0"><?php esc_html_e('— None —', 'gps-courses'); ?></option>
                                    <?php foreach ($pages as $p) : ?>
                                        <option value="<?php echo (int) $p->ID; ?>" <?php selected($legacy, (int) $p->ID); ?>><?php echo esc_html($p->post_title . ' (/' . $p->post_name . '/)'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </details>
                    </section>

                    <section class="gps-set-card gps-ce-card" aria-labelledby="gps-ce-ct-h">
                        <div class="gps-set-card__head">
                            <h2 id="gps-ce-ct-h"><?php esc_html_e('Contact and social', 'gps-courses'); ?></h2>
                            <p><?php esc_html_e('Not shown publicly unless filled.', 'gps-courses'); ?></p>
                        </div>
                        <div class="gps-ce-grid gps-ce-grid--2">
                            <?php foreach ($contact as $f) : ?>
                                <div class="gps-set-field">
                                    <label for="<?php echo esc_attr($f['id']); ?>"><?php echo esc_html($f['label']); ?></label>
                                    <input type="<?php echo esc_attr($f['type']); ?>" id="<?php echo esc_attr($f['id']); ?>" name="<?php echo esc_attr($f['name']); ?>" value="<?php echo esc_attr($f['value']); ?>" class="widefat" placeholder="<?php echo esc_attr($f['ph']); ?>"<?php echo !empty($f['help']) ? ' aria-describedby="' . esc_attr($f['id']) . '-help"' : ''; ?>>
                                    <?php if (!empty($f['help'])) : ?>
                                        <p class="gps-set-help" id="<?php echo esc_attr($f['id']); ?>-help"><?php echo esc_html($f['help']); ?></p>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
        <?php
        ob_start();
        ?>
                        <label class="gps-ce-check gps-ce-check--top">
                            <input type="checkbox" name="gps_speaker_team" value="1" <?php checked('1', (string) $m(About_Page::META_TEAM)); ?>>
                            <span><strong><?php esc_html_e('Show on About › Team', 'gps-courses'); ?></strong><br>
                                <span class="gps-ce-muted"><?php esc_html_e('Listed in The Team on the About page, in the Order set below.', 'gps-courses'); ?></span></span>
                        </label>
        <?php
        $team = ob_get_clean();
        self::aside($post, [
            'save_before' => $team,
            'order_slot'  => true,
        ]);
    }
}
