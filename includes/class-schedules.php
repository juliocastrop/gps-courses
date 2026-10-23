<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Schedule management class
 * Handles event schedules with multiple topics/sessions per day
 */
class Schedules {

    public static function init() {
        add_action('init', [__CLASS__, 'register_cpt']);
        add_action('edit_form_after_title', [__CLASS__, 'edit_screen']);
        add_action('save_post_gps_schedule', [__CLASS__, 'save_schedule_meta']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_assets']);

        // Admin columns
        add_filter('manage_gps_schedule_posts_columns', [__CLASS__, 'add_schedule_columns']);
        add_action('manage_gps_schedule_posts_custom_column', [__CLASS__, 'render_schedule_columns'], 10, 2);
    }

    /**
     * Register Schedule CPT
     */
    public static function register_cpt() {
        register_post_type('gps_schedule', [
            'label'         => __('Agendas', 'gps-courses'),
            'labels'        => [
                'name'               => __('Agendas', 'gps-courses'),
                'singular_name'      => __('Agenda', 'gps-courses'),
                'menu_name'          => __('Agendas', 'gps-courses'),
                'all_items'          => __('Agendas', 'gps-courses'),
                'add_new'            => __('Add Agenda', 'gps-courses'),
                'add_new_item'       => __('Add Agenda', 'gps-courses'),
                'edit_item'          => __('Edit Agenda', 'gps-courses'),
                'new_item'           => __('New Agenda', 'gps-courses'),
                'view_item'          => __('View Agenda', 'gps-courses'),
                'view_items'         => __('View Agendas', 'gps-courses'),
                'search_items'       => __('Search Agendas', 'gps-courses'),
                'not_found'          => __('No agendas found.', 'gps-courses'),
                'not_found_in_trash' => __('No agendas found in Trash.', 'gps-courses'),
                'item_published'     => __('Agenda published.', 'gps-courses'),
                'item_updated'       => __('Agenda updated.', 'gps-courses'),
                'filter_items_list'  => __('Filter agendas list', 'gps-courses'),
                'items_list'         => __('Agendas list', 'gps-courses'),
            ],
            'description'   => __('Course agendas with topics and time slots', 'gps-courses'),
            'public'        => false,
            'show_ui'       => true,
            'show_in_menu'  => 'gps-dashboard',
            'menu_icon'     => 'dashicons-calendar-alt',
            'supports'      => ['title'],
            'show_in_rest'  => true,
        ]);

        // Schedule metadata
        register_post_meta('gps_schedule', '_gps_event_id', [
            'type'          => 'integer',
            'single'        => true,
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_schedule', '_gps_schedule_date', [
            'type'          => 'string',
            'single'        => true,
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_schedule', '_gps_schedule_topics', [
            'type'          => 'string', // JSON encoded
            'single'        => true,
            'show_in_rest'  => false,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);

        register_post_meta('gps_schedule', '_gps_tab_label', [
            'type'          => 'string',
            'single'        => true,
            'show_in_rest'  => true,
            'auth_callback' => function() { return current_user_can('edit_posts'); },
        ]);
    }

    /**
     * Enqueue admin assets (agenda edit screen only)
     */
    public static function enqueue_admin_assets($hook) {
        if (!in_array($hook, ['post.php', 'post-new.php'], true) || !CPT_Editors::is_screen('gps_schedule')) {
            return;
        }
        CPT_Editors::enqueue_shell('gps_schedule');

        // Description editors are started on demand (wp.editor.initialize), so
        // the editor scripts are always loaded, even with no topic yet
        wp_enqueue_editor();

        $css = GPSC_PATH . 'assets/css/admin-agenda-editor.css';
        $js  = GPSC_PATH . 'assets/js/admin-agenda-editor.js';
        wp_enqueue_style('gps-agenda-editor', GPSC_URL . 'assets/css/admin-agenda-editor.css', ['gps-cpt-editor'], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
        wp_enqueue_script('gps-agenda-editor', GPSC_URL . 'assets/js/admin-agenda-editor.js', ['jquery', 'post', 'editor'], file_exists($js) ? (string) filemtime($js) : GPSC_VERSION, true);
        wp_localize_script('gps-agenda-editor', 'gpsAgenda', [
            'i18n' => [
                'topic'         => __('Topic %d', 'gps-courses'),
                'addSpeaker'    => __('+ Speaker', 'gps-courses'),
                'pickSpeaker'   => __('Add a speaker', 'gps-courses'),
                'chooseSpeaker' => __('Choose a speaker…', 'gps-courses'),
                'noSpeakers'    => __('None yet', 'gps-courses'),
                'removeSpeaker' => __('Remove %s', 'gps-courses'),
                'speakerAdded'  => __('%s added', 'gps-courses'),
                'speakerGone'   => __('%s removed', 'gps-courses'),
                'confirmDelete' => __('Are you sure you want to remove this topic?', 'gps-courses'),
                'moved'         => __('Topic moved to position %d', 'gps-courses'),
                'removed'       => __('Topic removed', 'gps-courses'),
                'added'         => __('Topic added', 'gps-courses'),
                'hasText'       => __('added', 'gps-courses'),
                'empty'         => __('No topics yet. Add the first one below.', 'gps-courses'),
            ],
        ]);
    }

    /**
     * The agenda editor, printed under the title (edit_form_after_title, inside
     * form#post) in the GPS admin look, in place of the "Schedule
     * Configuration" box. Same posted fields (gps_schedule_nonce first,
     * gps_event_id, gps_schedule_date, gps_tab_label, gps_topics[i][...]) and
     * the same save handler (save_schedule_meta). admin-cpt-editor.js moves the
     * post title and the Publish / Update buttons into the cards;
     * admin-agenda-editor.js shows speakers as chips over the real multi-select
     * and starts each description editor when its <details> is first opened.
     */
    public static function edit_screen($post) {
        if (!($post instanceof \WP_Post) || 'gps_schedule' !== $post->post_type) {
            return;
        }

        wp_nonce_field('gps_schedule_meta', 'gps_schedule_nonce');

        $id = (int) $post->ID;
        $event_id = (int) get_post_meta($id, '_gps_event_id', true);
        $schedule_date = get_post_meta($id, '_gps_schedule_date', true);
        $tab_label = get_post_meta($id, '_gps_tab_label', true);
        $topics_json = get_post_meta($id, '_gps_schedule_topics', true);
        $topics = !empty($topics_json) ? json_decode($topics_json, true) : [];
        if (!is_array($topics)) {
            $topics = [];
        }

        // All courses (any non-trashed status) plus the linked one
        $course_options = course_select_options($event_id);

        // Get all speakers
        $speakers = get_posts([
            'post_type'   => 'gps_speaker',
            'numberposts' => -1,
            'post_status' => 'publish',
            'orderby'     => 'title',
            'order'       => 'ASC'
        ]);

        // Other days of the same course
        $others = [];
        if ($event_id) {
            $others = get_posts([
                'post_type'   => 'gps_schedule',
                'numberposts' => 30,
                'post_status' => ['publish', 'draft', 'pending', 'future', 'private'],
                'post__not_in' => [$id],
                'meta_key'    => '_gps_event_id',
                'meta_value'  => $event_id,
            ]);
            usort($others, function ($a, $b) {
                return strcmp((string) get_post_meta($a->ID, '_gps_schedule_date', true), (string) get_post_meta($b->ID, '_gps_schedule_date', true));
            });
        }
        $others_html = '';
        if ($others) {
            $links = [];
            foreach ($others as $o) {
                $label = (string) get_post_meta($o->ID, '_gps_tab_label', true);
                $label = '' !== $label ? $label : get_the_title($o->ID);
                $links[] = '<a href="' . esc_url(get_edit_post_link($o->ID)) . '">' . esc_html($label) . '</a>';
            }
            $others_html = esc_html__('Other days of this course:', 'gps-courses') . ' ' . implode(', ', $links);
        }

        CPT_Editors::open($post, [
            'back_url'   => admin_url('edit.php?post_type=gps_schedule'),
            'back_label' => __('All agendas', 'gps-courses'),
            'fallback'   => __('New agenda', 'gps-courses'),
            'lead'       => esc_html__('Shown on the course page under "Agenda", one tab per day.', 'gps-courses'),
        ]);
        ?>
                    <section class="gps-set-card gps-ce-card" aria-labelledby="gps-ag-day-h">
                        <h2 class="screen-reader-text" id="gps-ag-day-h"><?php esc_html_e('Day', 'gps-courses'); ?></h2>
                        <div class="gps-ce-grid gps-ce-grid--3">
                            <div class="gps-set-field gps-ce-span3 gps-ce-name">
                                <label for="title"><?php esc_html_e('Name', 'gps-courses'); ?></label>
                                <div class="gps-ce-name__slot" data-gps-title-slot></div>
                            </div>
                            <div class="gps-set-field">
                                <label for="gps_event_id"><?php esc_html_e('Course', 'gps-courses'); ?> <span class="gps-ce-req" aria-hidden="true">*</span></label>
                                <select name="gps_event_id" id="gps_event_id" required aria-describedby="gps_event_id-help">
                                    <option value=""><?php _e('— Select Course —', 'gps-courses'); ?></option>
                                    <?php foreach ($course_options as $course_id => $course_label): ?>
                                        <option value="<?php echo (int) $course_id; ?>" <?php selected($event_id, $course_id); ?>>
                                            <?php echo esc_html($course_label); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="gps-set-help" id="gps_event_id-help"><?php esc_html_e('The course this agenda belongs to.', 'gps-courses'); ?></p>
                            </div>
                            <div class="gps-set-field">
                                <label for="gps_schedule_date"><?php esc_html_e('Date', 'gps-courses'); ?> <span class="gps-ce-req" aria-hidden="true">*</span></label>
                                <input type="date" name="gps_schedule_date" id="gps_schedule_date"
                                       value="<?php echo esc_attr($schedule_date); ?>" required>
                            </div>
                            <div class="gps-set-field">
                                <label for="gps_tab_label"><?php esc_html_e('Tab label', 'gps-courses'); ?></label>
                                <input type="text" name="gps_tab_label" id="gps_tab_label"
                                       value="<?php echo esc_attr($tab_label); ?>"
                                       placeholder="<?php esc_attr_e('e.g., Day 1', 'gps-courses'); ?>" aria-describedby="gps_tab_label-help">
                                <p class="gps-set-help" id="gps_tab_label-help"><?php esc_html_e('Short tab name. Empty uses the full name.', 'gps-courses'); ?></p>
                            </div>
                        </div>
                    </section>

                    <section class="gps-set-card gps-ce-card gps-ag-card" aria-labelledby="gps-ag-h">
                        <div class="gps-ag-card__head">
                            <h2 id="gps-ag-h"><?php esc_html_e('Schedule', 'gps-courses'); ?></h2>
                            <span class="gps-ce-muted gps-ag-hint" data-gps-js-only hidden><?php esc_html_e('Use the arrows to reorder', 'gps-courses'); ?></span>
                        </div>

                        <div id="gps-topics-container" class="gps-ag-list">
                            <?php foreach ($topics as $index => $topic) : ?>
                                <?php self::render_topic_row($index, is_array($topic) ? $topic : [], $speakers); ?>
                            <?php endforeach; ?>
                        </div>
                        <p class="gps-ag-empty" data-gps-empty<?php echo $topics ? ' hidden' : ''; ?>><?php esc_html_e('No topics yet.', 'gps-courses'); ?></p>

                        <button type="button" id="gps-add-topic" class="gps-ag-add" data-gps-js-only hidden>
                            <span aria-hidden="true">+</span> <?php esc_html_e('Add topic', 'gps-courses'); ?>
                        </button>
                        <div class="screen-reader-text" role="status" aria-live="polite" data-gps-live></div>

                        <!-- Topic template for JavaScript -->
                        <script type="text/template" id="gps-topic-template">
                            <?php self::render_topic_row('{{INDEX}}', [], $speakers, true); ?>
                        </script>
                    </section>
        <?php
        CPT_Editors::aside($post, [
            'help' => $others_html,
        ]);
    }

    /**
     * Render single topic row (compact: time, topic, speakers, location,
     * description in a <details>)
     */
    private static function render_topic_row($index, $topic = [], $speakers = [], $is_template = false) {
        $topic_name = $topic['name'] ?? '';
        $start_time = $topic['start_time'] ?? '';
        $end_time = $topic['end_time'] ?? '';
        $speaker_ids = $topic['speakers'] ?? [];
        $location = $topic['location'] ?? '';
        $description = $topic['description'] ?? '';

        if (!is_array($speaker_ids)) {
            $speaker_ids = !empty($speaker_ids) ? [$speaker_ids] : [];
        }
        $k = 'gps-ag-' . esc_attr($index);
        $editor_id = 'gps_topic_description_' . esc_attr($index);
        $editor_name = 'gps_topics[' . esc_attr($index) . '][description]';
        ?>
        <div class="gps-ag-row" role="group" aria-label="<?php esc_attr_e('Topic', 'gps-courses'); ?>" data-index="<?php echo esc_attr($index); ?>">
            <div class="gps-ag-row__main">
                <div class="gps-ag-move" data-gps-js-only hidden>
                    <button type="button" class="gps-ag-up" aria-label="<?php esc_attr_e('Move topic up', 'gps-courses'); ?>"><span aria-hidden="true">▲</span></button>
                    <button type="button" class="gps-ag-down" aria-label="<?php esc_attr_e('Move topic down', 'gps-courses'); ?>"><span aria-hidden="true">▼</span></button>
                </div>
                <div class="gps-set-field gps-ag-f-time">
                    <label for="<?php echo $k; ?>-start"><?php esc_html_e('Start', 'gps-courses'); ?></label>
                    <input type="time" id="<?php echo $k; ?>-start"
                           name="gps_topics[<?php echo esc_attr($index); ?>][start_time]"
                           value="<?php echo esc_attr($start_time); ?>">
                </div>
                <div class="gps-set-field gps-ag-f-time">
                    <label for="<?php echo $k; ?>-end"><?php esc_html_e('End', 'gps-courses'); ?></label>
                    <input type="time" id="<?php echo $k; ?>-end"
                           name="gps_topics[<?php echo esc_attr($index); ?>][end_time]"
                           value="<?php echo esc_attr($end_time); ?>">
                </div>
                <div class="gps-set-field gps-ag-f-name">
                    <label for="<?php echo $k; ?>-name"><?php esc_html_e('Topic', 'gps-courses'); ?></label>
                    <input type="text" id="<?php echo $k; ?>-name"
                           name="gps_topics[<?php echo esc_attr($index); ?>][name]"
                           value="<?php echo esc_attr($topic_name); ?>"
                           placeholder="<?php esc_attr_e('A short, clear title that attendees will understand.', 'gps-courses'); ?>"
                           class="topic-name-input">
                </div>
                <button type="button" class="gps-ag-remove" data-gps-js-only hidden aria-label="<?php esc_attr_e('Remove topic', 'gps-courses'); ?>"><span aria-hidden="true">×</span></button>
            </div>

            <div class="gps-ag-row__meta">
                <div class="gps-ag-sp" data-gps-sp>
                    <div class="gps-set-field gps-ag-sp__native" data-gps-sp-native>
                        <label for="<?php echo $k; ?>-speakers"><?php esc_html_e('Speaker(s)', 'gps-courses'); ?></label>
                        <select id="<?php echo $k; ?>-speakers" name="gps_topics[<?php echo esc_attr($index); ?>][speakers][]"
                                class="widefat" multiple size="4">
                            <option value=""><?php _e('— Select Speaker —', 'gps-courses'); ?></option>
                            <?php foreach ($speakers as $speaker): ?>
                                <option value="<?php echo (int) $speaker->ID; ?>"
                                        <?php echo in_array($speaker->ID, $speaker_ids) ? 'selected' : ''; ?>>
                                    <?php echo esc_html($speaker->post_title); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="gps-set-help"><?php esc_html_e('Hold Ctrl/Cmd to select multiple speakers', 'gps-courses'); ?></p>
                    </div>
                </div>

                <div class="gps-set-field gps-ag-loc">
                    <label for="<?php echo $k; ?>-loc"><?php esc_html_e('Location', 'gps-courses'); ?></label>
                    <input type="text" id="<?php echo $k; ?>-loc"
                           name="gps_topics[<?php echo esc_attr($index); ?>][location]"
                           value="<?php echo esc_attr($location); ?>"
                           placeholder="<?php esc_attr_e('e.g., Main Hall, Room 101', 'gps-courses'); ?>">
                </div>

                <details class="gps-ag-desc" data-gps-desc<?php echo '' !== trim((string) $description) ? ' data-has-text="1"' : ''; ?>>
                    <summary>
                        <span><?php esc_html_e('Description', 'gps-courses'); ?></span>
                        <span class="gps-ag-desc__tag" data-gps-desc-tag<?php echo '' !== trim((string) $description) ? '' : ' hidden'; ?>><?php esc_html_e('added', 'gps-courses'); ?></span>
                    </summary>
                    <div class="gps-ag-desc__body">
                        <?php
                        // A plain textarea first: the editor is started when this
                        // <details> is opened (hidden TinyMCE does not start well).
                        // Never opened: the stored text is posted as it is.
                        wp_editor(format_for_editor((string) $description), $editor_id, [
                            'textarea_name' => $editor_name,
                            'textarea_rows' => 6,
                            'media_buttons' => false,
                            'teeny'         => false,
                            'quicktags'     => false,
                            'tinymce'       => false,
                        ]);
                        ?>
                    </div>
                </details>
            </div>
        </div>
        <?php
    }

    /**
     * Save schedule metadata
     */
    public static function save_schedule_meta($post_id) {
        // Debug: Log that save function was called
        error_log("GPS Schedule: save_schedule_meta called for post_id: $post_id");

        if (!isset($_POST['gps_schedule_nonce']) || !wp_verify_nonce($_POST['gps_schedule_nonce'], 'gps_schedule_meta')) {
            error_log("GPS Schedule: Nonce verification failed");
            return;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            error_log("GPS Schedule: Skipping save - autosave");
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            error_log("GPS Schedule: User cannot edit post");
            return;
        }

        $event_id = (int) ($_POST['gps_event_id'] ?? 0);
        $schedule_date = sanitize_text_field($_POST['gps_schedule_date'] ?? '');
        $tab_label = sanitize_text_field($_POST['gps_tab_label'] ?? '');
        $topics = $_POST['gps_topics'] ?? [];

        // Debug: Log raw POST data
        error_log("GPS Schedule: Raw topics count: " . count($topics));
        error_log("GPS Schedule: Raw topics data: " . print_r($topics, true));

        // Sanitize topics
        $sanitized_topics = [];
        foreach ($topics as $index => $topic) {
            // Get description - it should be in the POST data
            $description = isset($topic['description']) ? $topic['description'] : '';

            // Debug: Log each topic's description
            error_log("GPS Schedule: Topic $index description length: " . strlen($description));
            error_log("GPS Schedule: Topic $index description raw: " . substr($description, 0, 200));

            // WordPress may add slashes, remove them
            $description = wp_unslash($description);

            // Remove literal "rn t" and "rn" text that appears between HTML tags
            $description = preg_replace('/>\s*rn\s*t\s*</i', '><', $description);
            $description = preg_replace('/>\s*rn\s*</i', '><', $description);

            // Remove empty list items with no content
            $description = preg_replace('/<li[^>]*>\s*<\/li>/i', '', $description);

            // Remove nested ul with list-style-type: none that wraps single items
            $description = preg_replace('/<ul>\s*<li style="list-style-type:\s*none;">\s*<ul>/i', '<ul>', $description);
            $description = preg_replace('/<\/ul>\s*<\/li>\s*<\/ul>/i', '</ul>', $description);

            // Clean up extra whitespace between tags
            $description = preg_replace('/>\s+</i', '><', $description);

            $description = trim($description);

            // Debug: Log sanitized description
            error_log("GPS Schedule: Topic $index after sanitization: " . substr($description, 0, 200));

            $sanitized_topics[] = [
                'name'        => sanitize_text_field($topic['name'] ?? ''),
                'start_time'  => sanitize_text_field($topic['start_time'] ?? ''),
                'end_time'    => sanitize_text_field($topic['end_time'] ?? ''),
                'speakers'    => array_map('intval', (array)($topic['speakers'] ?? [])),
                'location'    => sanitize_text_field($topic['location'] ?? ''),
                'description' => wp_kses_post($description),
            ];
        }

        // Debug: Log final sanitized topics
        error_log("GPS Schedule: Final sanitized topics: " . print_r($sanitized_topics, true));

        update_post_meta($post_id, '_gps_event_id', $event_id);
        update_post_meta($post_id, '_gps_schedule_date', $schedule_date);
        update_post_meta($post_id, '_gps_tab_label', $tab_label);
        update_post_meta($post_id, '_gps_schedule_topics', wp_json_encode($sanitized_topics, JSON_UNESCAPED_UNICODE));

        error_log("GPS Schedule: Save completed successfully");
    }

    /**
     * Add custom columns
     */
    public static function add_schedule_columns($columns) {
        $new_columns = [];

        foreach ($columns as $key => $label) {
            $new_columns[$key] = $label;
        }

        $date_column = $new_columns['date'] ?? null;
        unset($new_columns['date']);

        $new_columns['event'] = __('Course', 'gps-courses');
        $new_columns['schedule_date'] = __('Date', 'gps-courses');
        $new_columns['topics_count'] = __('Topics', 'gps-courses');

        if ($date_column) {
            $new_columns['date'] = $date_column;
        }

        return $new_columns;
    }

    /**
     * Render custom column content
     */
    public static function render_schedule_columns($column, $post_id) {
        switch ($column) {
            case 'event':
                $event_id = get_post_meta($post_id, '_gps_event_id', true);
                if ($event_id) {
                    $event = get_post($event_id);
                    if ($event) {
                        echo '<a href="' . get_edit_post_link($event_id) . '">' . esc_html($event->post_title) . '</a>';
                    }
                } else {
                    echo '<span style="color: #999;">—</span>';
                }
                break;

            case 'schedule_date':
                $date = get_post_meta($post_id, '_gps_schedule_date', true);
                if ($date) {
                    $formatted = date_i18n(get_option('date_format'), strtotime($date));
                    echo '<strong>' . esc_html($formatted) . '</strong>';
                } else {
                    echo '<span style="color: #999;">—</span>';
                }
                break;

            case 'topics_count':
                $topics_json = get_post_meta($post_id, '_gps_schedule_topics', true);
                $topics = !empty($topics_json) ? json_decode($topics_json, true) : [];
                $count = count($topics);

                if ($count > 0) {
                    echo '<span style="background: #2271b1; color: #fff; padding: 3px 10px; border-radius: 10px; font-size: 12px; font-weight: 600;">';
                    echo esc_html(sprintf(_n('%d Topic', '%d Topics', $count, 'gps-courses'), $count));
                    echo '</span>';
                } else {
                    echo '<span style="color: #999;">' . __('No topics', 'gps-courses') . '</span>';
                }
                break;
        }
    }

    /**
     * Get schedules for an event
     */
    public static function get_event_schedules($event_id) {
        $event_id = Editions::resolve($event_id); // the agenda of the course's current edition
        return get_posts([
            'post_type'   => 'gps_schedule',
            'numberposts' => -1,
            'post_status' => 'publish',
            'meta_key'    => '_gps_schedule_date',
            'orderby'     => 'meta_value',
            'order'       => 'ASC',
            'meta_query'  => [
                [
                    'key'   => '_gps_event_id',
                    'value' => $event_id,
                    'type'  => 'NUMERIC',
                ],
            ],
        ]);
    }

    /**
     * Get topics for a schedule
     */
    public static function get_schedule_topics($schedule_id) {
        $topics_json = get_post_meta($schedule_id, '_gps_schedule_topics', true);
        return !empty($topics_json) ? json_decode($topics_json, true) : [];
    }
}
