<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * GPS Courses › Settings › Topics and roles (section "audience").
 *
 * Lists the topics and roles in their order (drag, or the keyboard-friendly
 * up / down buttons, then "Save order"), with the courses each topic covers,
 * its CRM tags, how many people picked it and where it shows. One topic or
 * role is edited at a time (&edit=<id> / &role=<id>, "new" to add one);
 * merge and archive / restore live in the same card.
 *
 * Every form posts to admin-post.php (gps_audience_*) with its own nonce and
 * needs manage_options. Data: Audience_Topics.
 */
class Audience_Admin {

    const NONCE = 'gps_audience_admin';

    public static function init() {
        foreach (['save', 'order', 'merge', 'archive', 'settings'] as $a) {
            add_action('admin_post_gps_audience_' . $a, [__CLASS__, 'handle_' . $a]);
        }
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
    }

    public static function url(array $args = []) {
        return add_query_arg($args, Settings::url('audience'));
    }

    public static function enqueue() {
        $page = is_admin() && isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : '';
        if (Reports_Dashboard::PAGE === $page && 'audience' === $view) {
            $css = GPSC_PATH . 'assets/css/admin-audience.css';
            wp_enqueue_style('gps-admin-audience', GPSC_URL . 'assets/css/admin-audience.css', [], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
            return;
        }
        if (Settings::PAGE !== $page || !isset($_GET['section']) || 'audience' !== $_GET['section']) {
            return;
        }
        $css = GPSC_PATH . 'assets/css/admin-audience.css';
        $js  = GPSC_PATH . 'assets/js/admin-audience.js';
        wp_enqueue_style('gps-admin-audience', GPSC_URL . 'assets/css/admin-audience.css', [], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
        wp_enqueue_script('gps-admin-audience', GPSC_URL . 'assets/js/admin-audience.js', [], file_exists($js) ? (string) filemtime($js) : GPSC_VERSION, true);
        wp_localize_script('gps-admin-audience', 'gpsAudience', Audience_Announce::js_data());
    }

    /* ============================================================
     * Screen
     * ============================================================ */

    protected static function notice() {
        $msg = isset($_GET['gps_aud_msg']) ? sanitize_key(wp_unslash($_GET['gps_aud_msg'])) : '';
        $map = [
            'saved'    => ['success', __('Saved. The forms, sign-ups and reports use it right away.', 'gps-courses')],
            'order'    => ['success', __('Order saved.', 'gps-courses')],
            'merged'   => ['success', __('Merged. Everyone moved to the other one; the old one is archived.', 'gps-courses')],
            'archived' => ['success', __('Archived. It no longer shows in the forms; its history stays in the reports.', 'gps-courses')],
            'restored' => ['success', __('Restored.', 'gps-courses')],
            'settings' => ['success', __('Announcement setting saved.', 'gps-courses')],
            'invalid'  => ['error', __('Nothing was changed: check the fields and try again.', 'gps-courses')],
            'name'     => ['error', __('Enter a name.', 'gps-courses')],
        ];
        if (isset($map[$msg])) {
            echo '<div class="notice notice-' . esc_attr($map[$msg][0]) . ' inline gps-aud-notice"><p>' . esc_html($map[$msg][1]) . '</p></div>';
        }
    }

    public static function render_settings() {
        $topics  = Audience_Topics::topics();
        $roles   = Audience_Topics::roles();
        $picked  = Audience_Report::picked_counts();
        $by_role = Audience_Report::role_counts();
        $courses = Audience_Topics::course_counts();
        $edit    = isset($_GET['edit']) ? sanitize_key(wp_unslash($_GET['edit'])) : '';
        $edit_r  = isset($_GET['role']) ? sanitize_key(wp_unslash($_GET['role'])) : '';

        self::notice();
        ?>
        <section class="gps-set-card gps-aud" aria-labelledby="gps-aud-assume-title">
            <header class="gps-set-card__head"><h2 id="gps-aud-assume-title"><?php esc_html_e('Who can receive announcements', 'gps-courses'); ?></h2></header>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-set-form">
                <input type="hidden" name="action" value="gps_audience_settings">
                <?php wp_nonce_field(self::NONCE . '_settings'); ?>
                <div class="gps-set-fields">
                    <label class="gps-aud-check"><input type="checkbox" name="assume_customers" value="1"<?php checked(Audience_Topics::assume_customers()); ?> aria-describedby="gps-aud-assume-help">
                        <?php esc_html_e('Account holders and past buyers can receive announcements unless they unsubscribe', 'gps-courses'); ?></label>
                    <p class="gps-set-help" id="gps-aud-assume-help"><?php esc_html_e('Every announcement carries a one-click unsubscribe. Unticking the box in Account details or unsubscribing always wins. FluentCRM only gets people who gave explicit consent.', 'gps-courses'); ?></p>
                </div>
                <div class="gps-set-card__foot"><button type="submit" class="gps-set-btn gps-set-btn--primary"><?php esc_html_e('Save', 'gps-courses'); ?></button></div>
            </form>
        </section>
        <section class="gps-set-card gps-aud" aria-labelledby="gps-aud-topics-title">
            <header class="gps-set-card__head gps-aud-head">
                <div>
                    <h2 id="gps-aud-topics-title"><?php esc_html_e('Topics', 'gps-courses'); ?></h2>
                    <p><?php esc_html_e('This list feeds the registration form, Account details, the topic sign-up, the account dashboard\'s course suggestions and the Audience report. Changes show everywhere right away.', 'gps-courses'); ?></p>
                </div>
                <a class="gps-set-btn gps-set-btn--primary" href="<?php echo esc_url(self::url(['edit' => 'new']) . '#gps-aud-edit'); ?>"><?php esc_html_e('Add topic', 'gps-courses'); ?></a>
            </header>
            <?php self::render_list('topic', $topics, $picked, $courses); ?>
        </section>

        <?php if ('' !== $edit && ('new' === $edit || isset($topics[$edit]))) {
            self::render_topic_form('new' === $edit ? null : $topics[$edit]);
        } ?>

        <section class="gps-set-card gps-aud" aria-labelledby="gps-aud-roles-title">
            <header class="gps-set-card__head gps-aud-head">
                <div>
                    <h2 id="gps-aud-roles-title"><?php esc_html_e('Roles', 'gps-courses'); ?></h2>
                    <p><?php esc_html_e('Roles work the same way: rename, reorder, merge or archive without losing what people chose. Each role has its own FluentCRM and GoHighLevel tag.', 'gps-courses'); ?></p>
                </div>
                <a class="gps-set-btn gps-set-btn--secondary" href="<?php echo esc_url(self::url(['role' => 'new']) . '#gps-aud-edit'); ?>"><?php esc_html_e('Add role', 'gps-courses'); ?></a>
            </header>
            <?php self::render_list('role', $roles, $by_role, []); ?>
        </section>

        <?php if ('' !== $edit_r && ('new' === $edit_r || isset($roles[$edit_r]))) {
            self::render_role_form('new' === $edit_r ? null : $roles[$edit_r]);
        } ?>

        <p class="gps-set-help"><?php esc_html_e('Merge moves every person and sign-up to the other topic or role. Archive hides it from the forms but keeps its history in the reports. Neither deletes anything.', 'gps-courses'); ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=' . Reports_Dashboard::PAGE . '&view=audience')); ?>"><?php esc_html_e('Reports › Audience', 'gps-courses'); ?></a></p>
        <?php
    }

    /** Summary of what makes a course belong to a topic. */
    protected static function match_text(array $t) {
        $bits = [];
        if ($t['seminars']) {
            $bits[] = __('Monthly seminars', 'gps-courses');
        }
        if ($t['tags']) {
            /* translators: %s: tag slugs */
            $bits[] = sprintf(_n('Tag %s', 'Tags %s', count($t['tags']), 'gps-courses'), implode(', ', $t['tags']));
        }
        if ($t['words']) {
            /* translators: %s: words */
            $bits[] = sprintf(__('words "%s"', 'gps-courses'), implode(', ', $t['words']));
        }
        return $bits ? implode(' · ', $bits) : __('No courses', 'gps-courses');
    }

    /** [label, pill class] of where a topic shows. */
    protected static function shown(array $t, $kind) {
        if ('' !== $t['merged_into']) {
            $into = 'topic' === $kind ? Audience_Topics::topic_name($t['merged_into']) : Audience_Topics::role_name($t['merged_into']);
            /* translators: %s: topic or role name */
            return [sprintf(__('Merged into %s', 'gps-courses'), $into), ''];
        }
        if ('active' !== $t['status']) {
            return [__('Archived', 'gps-courses'), ''];
        }
        if ('role' === $kind) {
            return [__('Shown', 'gps-courses'), 'is-live'];
        }
        $where = [];
        if ($t['show_register']) {
            $where[] = __('Registration', 'gps-courses');
        }
        if ($t['show_account']) {
            $where[] = __('Account', 'gps-courses');
        }
        if ($t['show_register'] && $t['show_account'] && $t['show_reports']) {
            return [__('Shown', 'gps-courses'), 'is-live'];
        }
        if (!$t['show_reports'] && $where) {
            return [__('Forms only', 'gps-courses'), 'is-warn'];
        }
        if ($t['show_reports'] && !$where) {
            return [__('Reports only', 'gps-courses'), 'is-warn'];
        }
        if (!$where) {
            return [__('Hidden', 'gps-courses'), ''];
        }
        return [implode(', ', $where) . ($t['show_reports'] ? ', ' . __('Reports', 'gps-courses') : ''), 'is-warn'];
    }

    protected static function page_label($page_id) {
        if (!$page_id || 'page' !== get_post_type($page_id)) {
            return __('No topic page', 'gps-courses');
        }
        /* translators: %s: page title */
        return sprintf(__('Topic page: %s', 'gps-courses'), html_entity_decode(get_the_title($page_id), ENT_QUOTES, 'UTF-8'));
    }

    /**
     * Ordered list (topics: a table; roles: a compact table). The rows sit
     * in one form: up / down submit without JavaScript; with it, they move
     * the row and "Save order" applies.
     */
    protected static function render_list($kind, array $items, array $people, array $courses) {
        $is_topic = 'topic' === $kind;
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-aud-orderform" data-gps-aud-order>
            <input type="hidden" name="action" value="gps_audience_order">
            <input type="hidden" name="kind" value="<?php echo esc_attr($kind); ?>">
            <?php wp_nonce_field(self::NONCE . '_order_' . $kind); ?>
            <div class="gps-set-scroll">
                <table class="gps-set-table gps-aud-table">
                    <thead><tr>
                        <th scope="col" class="gps-aud-col-order"><span class="screen-reader-text"><?php esc_html_e('Order', 'gps-courses'); ?></span></th>
                        <th scope="col"><?php echo $is_topic ? esc_html__('Topic (as people see it)', 'gps-courses') : esc_html__('Role', 'gps-courses'); ?></th>
                        <?php if ($is_topic) : ?><th scope="col"><?php esc_html_e('Courses on this topic', 'gps-courses'); ?></th><?php endif; ?>
                        <th scope="col"><?php esc_html_e('CRM tags', 'gps-courses'); ?></th>
                        <th scope="col" class="gps-aud-num"><?php esc_html_e('People', 'gps-courses'); ?></th>
                        <th scope="col"><?php echo $is_topic ? esc_html__('In the forms', 'gps-courses') : esc_html__('Status', 'gps-courses'); ?></th>
                        <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Actions', 'gps-courses'); ?></span></th>
                    </tr></thead>
                    <tbody data-gps-aud-sort>
                    <?php foreach ($items as $id => $t) :
                        $shown = self::shown($t, $kind);
                        $edit  = self::url([$is_topic ? 'edit' : 'role' => $id]) . '#gps-aud-edit';
                        ?>
                        <tr data-id="<?php echo esc_attr($id); ?>" class="<?php echo 'active' === $t['status'] ? '' : 'is-archived'; ?>">
                            <td class="gps-aud-col-order">
                                <input type="hidden" name="order[]" value="<?php echo esc_attr($id); ?>">
                                <span class="gps-aud-handle" aria-hidden="true" title="<?php esc_attr_e('Drag to change the order', 'gps-courses'); ?>"><svg width="14" height="14" viewBox="0 0 14 14"><circle cx="4" cy="3" r="1.3" fill="currentColor"/><circle cx="10" cy="3" r="1.3" fill="currentColor"/><circle cx="4" cy="7" r="1.3" fill="currentColor"/><circle cx="10" cy="7" r="1.3" fill="currentColor"/><circle cx="4" cy="11" r="1.3" fill="currentColor"/><circle cx="10" cy="11" r="1.3" fill="currentColor"/></svg></span>
                                <button type="submit" name="move" value="<?php echo esc_attr($id . '|up'); ?>" class="gps-aud-move" data-gps-aud-move="up"><span aria-hidden="true">↑</span><span class="screen-reader-text"><?php echo esc_html(sprintf(/* translators: %s: name */ __('Move %s up', 'gps-courses'), $t['name'])); ?></span></button>
                                <button type="submit" name="move" value="<?php echo esc_attr($id . '|down'); ?>" class="gps-aud-move" data-gps-aud-move="down"><span aria-hidden="true">↓</span><span class="screen-reader-text"><?php echo esc_html(sprintf(/* translators: %s: name */ __('Move %s down', 'gps-courses'), $t['name'])); ?></span></button>
                            </td>
                            <td>
                                <strong><?php echo esc_html($t['name']); ?></strong>
                                <span class="gps-set-sub"><?php echo $is_topic ? esc_html(self::page_label($t['page_id'])) : ($t['dentist'] ? esc_html__('Dentist', 'gps-courses') : esc_html__('Not a dentist', 'gps-courses')); ?> · <code><?php echo esc_html($id); ?></code></span>
                            </td>
                            <?php if ($is_topic) : ?>
                                <td>
                                    <span class="gps-aud-match"><?php echo esc_html(self::match_text($t)); ?></span>
                                    <span class="gps-set-sub"><?php echo esc_html(sprintf(/* translators: %s: number */ _n('%s course matches', '%s courses match', isset($courses[$id]) ? $courses[$id] : 0, 'gps-courses'), number_format_i18n(isset($courses[$id]) ? $courses[$id] : 0))); ?></span>
                                </td>
                            <?php endif; ?>
                            <td class="gps-aud-tags">
                                <span><span class="gps-aud-tagsrc">FluentCRM</span> <?php echo '' !== $t['fcrm_tag'] ? '<code>' . esc_html($t['fcrm_tag']) . '</code>' : '—'; ?></span>
                                <span><span class="gps-aud-tagsrc">GHL</span> <?php echo '' !== $t['ghl_tag'] ? '<code>' . esc_html($t['ghl_tag']) . '</code>' : '—'; ?></span>
                            </td>
                            <td class="gps-aud-num"><?php echo esc_html(number_format_i18n(isset($people[$id]) ? $people[$id] : 0)); ?></td>
                            <td><span class="gps-set-pill <?php echo esc_attr($shown[1]); ?>"><?php echo esc_html($shown[0]); ?></span></td>
                            <td class="gps-set-links"><a href="<?php echo esc_url($edit); ?>"><?php esc_html_e('Edit', 'gps-courses'); ?><span class="screen-reader-text"> <?php echo esc_html($t['name']); ?></span></a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="gps-aud-orderbar">
                <button type="submit" class="gps-set-btn gps-set-btn--secondary" data-gps-aud-save-order><?php esc_html_e('Save order', 'gps-courses'); ?></button>
                <span class="gps-set-help" data-gps-aud-order-status role="status" aria-live="polite"><?php echo $is_topic ? esc_html__('Drag the rows, or use the arrows, to change the order people see.', 'gps-courses') : esc_html__('The order of the role list in the forms.', 'gps-courses'); ?></span>
            </div>
        </form>
        <?php
    }

    /** Pages that can be a topic's page: the topic pages (any status) plus the current one. */
    protected static function topic_pages($current) {
        $out = [];
        if (class_exists(__NAMESPACE__ . '\\Topic_Pages')) {
            foreach (Topic_Pages::topics() as $key => $t) {
                if ('hub' === $key) {
                    continue;
                }
                $pid = Topic_Pages::any_page_id($key);
                if ($pid) {
                    $out[$pid] = html_entity_decode(get_the_title($pid), ENT_QUOTES, 'UTF-8') . ' (' . wp_make_link_relative((string) get_permalink($pid)) . ')';
                }
            }
        }
        if ($current && !isset($out[$current]) && 'page' === get_post_type($current)) {
            $out[$current] = html_entity_decode(get_the_title($current), ENT_QUOTES, 'UTF-8');
        }
        return $out;
    }

    /** The FluentCRM tag field (select of the existing tags, or a text field without FluentCRM). */
    protected static function fcrm_field($kind, $value, $default) {
        $tags = Audience_Topics::fcrm_tags();
        $id   = 'gps_aud_fcrm';
        ?>
        <div class="gps-set-field">
            <label for="<?php echo esc_attr($id); ?>"><?php esc_html_e('FluentCRM tag', 'gps-courses'); ?></label>
            <?php if (null === $tags) : ?>
                <input type="text" id="<?php echo esc_attr($id); ?>" name="fcrm_tag" value="<?php echo esc_attr($value); ?>" class="gps-set-mono" maxlength="100" aria-describedby="<?php echo esc_attr($id); ?>-help">
                <p class="gps-set-help" id="<?php echo esc_attr($id); ?>-help"><?php esc_html_e('FluentCRM is not active: the tag name is kept and used once it is.', 'gps-courses'); ?></p>
            <?php else :
                $known = function ($v) use ($tags) {
                    return isset($tags[$v]) || in_array($v, $tags, true);
                };
                $options = [];
                if ('' !== $value && '__default__' !== $value && !$known($value)) {
                    /* translators: %s: tag */
                    $options[$value] = sprintf(__('Create tag "%s" (when first used)', 'gps-courses'), $value);
                }
                if ('__default__' === $value || ($default !== $value && !$known($default))) {
                    /* translators: %s: tag */
                    $options['__default__' === $value ? '__default__' : $default] = sprintf(__('Create tag "%s" (when first used)', 'gps-courses'), '__default__' === $value ? $kind . ':' . __('<id from the name>', 'gps-courses') : $default);
                }
                foreach ($tags as $slug => $title) {
                    $options[$slug] = $title . ($slug !== $title ? ' (' . $slug . ')' : '') . ' — ' . __('existing tag', 'gps-courses');
                }
                $selected = isset($options[$value]) ? $value : (in_array($value, $tags, true) ? (string) array_search($value, $tags, true) : $value);
                $count = '' !== $value && '__default__' !== $value ? Audience_Topics::fcrm_tag_count($value) : null; ?>
                <select id="<?php echo esc_attr($id); ?>" name="fcrm_tag" aria-describedby="<?php echo esc_attr($id); ?>-help">
                    <?php foreach ($options as $v => $label) : ?>
                        <option value="<?php echo esc_attr($v); ?>"<?php selected($selected, (string) $v); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                    <option value=""<?php selected('', $value); ?>><?php esc_html_e('Do not tag', 'gps-courses'); ?></option>
                </select>
                <p class="gps-set-help" id="<?php echo esc_attr($id); ?>-help">
                    <?php echo 'topic' === $kind
                        ? esc_html__('Added or removed on the contact when the person\'s topics change. A contact is only created for people with marketing consent.', 'gps-courses')
                        : esc_html__('Added or removed on the contact when the person\'s role changes.', 'gps-courses'); ?>
                    <?php if (null !== $count) {
                        /* translators: %s: number of contacts */
                        echo esc_html(sprintf(_n('%s contact has it now.', '%s contacts have it now.', $count, 'gps-courses'), number_format_i18n($count)));
                    } ?>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    /** @param string $new_kind topic|role on a new item: empty means "<kind>:<id>" */
    protected static function ghl_field($value, $new_kind = '') {
        ?>
        <div class="gps-set-field">
            <label for="gps_aud_ghl"><?php esc_html_e('GoHighLevel tag', 'gps-courses'); ?></label>
            <input type="text" id="gps_aud_ghl" name="ghl_tag" value="<?php echo esc_attr($value); ?>" class="gps-set-mono" maxlength="100" aria-describedby="gps_aud_ghl-help"<?php echo '' !== $new_kind ? ' placeholder="' . esc_attr($new_kind . ':' . __('<id from the name>', 'gps-courses')) . '"' : ''; ?>>
            <p class="gps-set-help" id="gps_aud_ghl-help"><?php esc_html_e('Saved now, sent once GoHighLevel is connected.', 'gps-courses'); ?>
                <?php esc_html_e('Status:', 'gps-courses'); ?> <strong><?php echo Audience_Topics::ghl_connected() ? esc_html__('connected', 'gps-courses') : esc_html__('not connected', 'gps-courses'); ?></strong></p>
        </div>
        <?php
    }

    /** Merge + archive / restore buttons for the edit card footer (they post their own forms). */
    protected static function footer_tools($kind, array $item, array $others) {
        $id = $item['id'];
        ?>
        <div class="gps-aud-tools">
            <?php if ($others && '' === $item['merged_into']) : ?>
                <details class="gps-aud-merge">
                    <summary class="gps-set-btn gps-set-btn--secondary"><?php echo 'topic' === $kind ? esc_html__('Merge into another topic…', 'gps-courses') : esc_html__('Merge into another role…', 'gps-courses'); ?></summary>
                    <div class="gps-aud-merge__panel">
                        <label for="gps_aud_into"><?php esc_html_e('Move everyone to', 'gps-courses'); ?></label>
                        <select id="gps_aud_into" name="into" form="gps-aud-merge-form" required>
                            <option value=""><?php esc_html_e('Choose…', 'gps-courses'); ?></option>
                            <?php foreach ($others as $oid => $o) : ?>
                                <option value="<?php echo esc_attr($oid); ?>"><?php echo esc_html($o['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" form="gps-aud-merge-form" class="gps-set-btn gps-set-btn--secondary" data-gps-aud-confirm="merge"><?php esc_html_e('Merge', 'gps-courses'); ?></button>
                    </div>
                </details>
            <?php endif; ?>
            <?php if ('' === $item['merged_into']) : ?>
                <button type="submit" form="gps-aud-archive-form" class="gps-set-btn gps-set-btn--secondary"<?php echo 'active' === $item['status'] ? ' data-gps-aud-confirm="archive"' : ''; ?>>
                    <?php echo 'active' === $item['status'] ? esc_html__('Archive', 'gps-courses') : esc_html__('Restore', 'gps-courses'); ?>
                </button>
            <?php endif; ?>
        </div>
        <?php
    }

    /** The two small forms the footer buttons post (outside the main form: no nesting). */
    protected static function side_forms($kind, $id) {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="gps-aud-merge-form" hidden>
            <input type="hidden" name="action" value="gps_audience_merge">
            <input type="hidden" name="kind" value="<?php echo esc_attr($kind); ?>">
            <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
            <?php wp_nonce_field(self::NONCE . '_merge_' . $kind . '_' . $id); ?>
        </form>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="gps-aud-archive-form" hidden>
            <input type="hidden" name="action" value="gps_audience_archive">
            <input type="hidden" name="kind" value="<?php echo esc_attr($kind); ?>">
            <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
            <?php wp_nonce_field(self::NONCE . '_archive_' . $kind . '_' . $id); ?>
        </form>
        <?php
    }

    protected static function render_topic_form($t) {
        $is_new  = null === $t;
        $id      = $is_new ? '' : $t['id'];
        $t       = $is_new ? ['id' => '', 'name' => '', 'page_id' => 0, 'tags' => [], 'words' => [], 'seminars' => false, 'show_register' => true, 'show_account' => true, 'show_reports' => true, 'fcrm_tag' => '__default__', 'ghl_tag' => '', 'status' => 'active', 'merged_into' => ''] : $t;
        $pages   = self::topic_pages((int) $t['page_id']);
        $others  = $is_new ? [] : array_diff_key(Audience_Topics::active(), [$id => true]);
        $all_tags = get_terms(['taxonomy' => 'gps_event_tag', 'hide_empty' => false, 'fields' => 'id=>slug']);
        $title   = $is_new ? __('Add topic', 'gps-courses') : sprintf(/* translators: %s: topic */ __('Edit topic: %s', 'gps-courses'), $t['name']);
        ?>
        <section class="gps-set-card gps-aud-edit" id="gps-aud-edit" aria-labelledby="gps-aud-edit-title">
            <header class="gps-set-card__head"><h2 id="gps-aud-edit-title"><?php echo esc_html($title); ?></h2>
                <?php if (!$is_new && '' !== $t['merged_into']) : ?><p><?php echo esc_html(sprintf(/* translators: %s: topic */ __('Merged into %s. Its rules now live there.', 'gps-courses'), Audience_Topics::topic_name($t['merged_into']))); ?></p><?php endif; ?>
            </header>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-set-form">
                <input type="hidden" name="action" value="gps_audience_save">
                <input type="hidden" name="kind" value="topic">
                <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
                <?php wp_nonce_field(self::NONCE . '_save_topic_' . $id); ?>
                <div class="gps-set-fields">
                    <div class="gps-set-grid">
                        <div class="gps-set-field">
                            <label for="gps_aud_name"><?php esc_html_e('Name people see', 'gps-courses'); ?></label>
                            <input type="text" id="gps_aud_name" name="name" value="<?php echo esc_attr($t['name']); ?>" required maxlength="120" aria-describedby="gps_aud_name-help">
                            <p class="gps-set-help" id="gps_aud_name-help"><?php echo $is_new ? esc_html__('Its ID (used in tags and reports) comes from this name and never changes.', 'gps-courses') : esc_html__('Renaming keeps everyone who picked it.', 'gps-courses'); ?></p>
                        </div>
                        <div class="gps-set-field">
                            <label for="gps_aud_page"><?php esc_html_e('Topic page', 'gps-courses'); ?></label>
                            <select id="gps_aud_page" name="page_id" aria-describedby="gps_aud_page-help">
                                <option value="0"><?php esc_html_e('None', 'gps-courses'); ?></option>
                                <?php if (!(int) $t['page_id'] && !empty($t['page_key'])) : ?>
                                    <option value="key:<?php echo esc_attr($t['page_key']); ?>" selected><?php echo esc_html(sprintf(/* translators: %s: topic page key */ __('Topic page "%s" (not created yet)', 'gps-courses'), $t['page_key'])); ?></option>
                                <?php endif; ?>
                                <?php foreach ($pages as $pid => $label) : ?>
                                    <option value="<?php echo (int) $pid; ?>"<?php selected((int) $t['page_id'], (int) $pid); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="gps-set-help" id="gps_aud_page-help"><?php esc_html_e('Its "Get notified" sign-up adds this topic.', 'gps-courses'); ?></p>
                        </div>
                        <div class="gps-set-field">
                            <label for="gps_aud_tags"><?php esc_html_e('Course tags', 'gps-courses'); ?></label>
                            <input type="text" id="gps_aud_tags" name="tags" value="<?php echo esc_attr(implode(', ', $t['tags'])); ?>" class="gps-set-mono" list="gps_aud_taglist" aria-describedby="gps_aud_tags-help">
                            <?php if (is_array($all_tags) && $all_tags) : ?>
                                <datalist id="gps_aud_taglist"><?php foreach ($all_tags as $slug) : ?><option value="<?php echo esc_attr($slug); ?>"><?php endforeach; ?></datalist>
                            <?php endif; ?>
                            <p class="gps-set-help" id="gps_aud_tags-help"><?php esc_html_e('Course tag slugs, separated by commas. Courses with any of these tags belong to the topic.', 'gps-courses'); ?></p>
                        </div>
                        <div class="gps-set-field">
                            <label for="gps_aud_words"><?php esc_html_e('Words in the course title or tagline', 'gps-courses'); ?></label>
                            <input type="text" id="gps_aud_words" name="words" value="<?php echo esc_attr(implode(', ', $t['words'])); ?>" aria-describedby="gps_aud_words-help">
                            <p class="gps-set-help" id="gps_aud_words-help"><?php esc_html_e('Separated by commas; each matches the start of a word ("implant" matches "implants"). Each course editor can also set its topics by hand.', 'gps-courses'); ?></p>
                        </div>
                    </div>
                    <label class="gps-aud-check"><input type="checkbox" name="seminars" value="1"<?php checked($t['seminars']); ?>> <?php esc_html_e('Monthly seminars belong to this topic', 'gps-courses'); ?></label>
                    <div class="gps-set-grid">
                        <?php self::fcrm_field('topic', (string) $t['fcrm_tag'], 'topic:' . $id); ?>
                        <?php self::ghl_field((string) $t['ghl_tag'], $is_new ? 'topic' : ''); ?>
                    </div>
                    <fieldset class="gps-set-field gps-aud-showin">
                        <legend class="gps-set-label"><?php esc_html_e('Show in', 'gps-courses'); ?></legend>
                        <label class="gps-aud-check"><input type="checkbox" name="show_register" value="1"<?php checked($t['show_register']); ?>> <?php esc_html_e('Registration form', 'gps-courses'); ?></label>
                        <label class="gps-aud-check"><input type="checkbox" name="show_account" value="1"<?php checked($t['show_account']); ?>> <?php esc_html_e('Account details', 'gps-courses'); ?></label>
                        <label class="gps-aud-check"><input type="checkbox" name="show_reports" value="1"<?php checked($t['show_reports']); ?>> <?php esc_html_e('Reports', 'gps-courses'); ?></label>
                    </fieldset>
                </div>
                <div class="gps-set-card__foot gps-aud-foot">
                    <?php if (!$is_new) {
                        self::footer_tools('topic', $t, $others);
                    } ?>
                    <span class="gps-aud-foot__main">
                        <a href="<?php echo esc_url(self::url()); ?>" class="gps-set-link"><?php esc_html_e('Cancel', 'gps-courses'); ?></a>
                        <button type="submit" class="gps-set-btn gps-set-btn--primary"><?php esc_html_e('Save topic', 'gps-courses'); ?></button>
                    </span>
                </div>
            </form>
            <?php if (!$is_new) {
                self::side_forms('topic', $id);
            } ?>
        </section>
        <?php
    }

    protected static function render_role_form($r) {
        $is_new = null === $r;
        $id     = $is_new ? '' : $r['id'];
        $r      = $is_new ? ['id' => '', 'name' => '', 'dentist' => false, 'fcrm_tag' => '__default__', 'ghl_tag' => '', 'status' => 'active', 'merged_into' => ''] : $r;
        $others = $is_new ? [] : array_diff_key(Audience_Topics::active_roles(), [$id => true]);
        $title  = $is_new ? __('Add role', 'gps-courses') : sprintf(/* translators: %s: role */ __('Edit role: %s', 'gps-courses'), $r['name']);
        ?>
        <section class="gps-set-card gps-aud-edit" id="gps-aud-edit" aria-labelledby="gps-aud-edit-title">
            <header class="gps-set-card__head"><h2 id="gps-aud-edit-title"><?php echo esc_html($title); ?></h2></header>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="gps-set-form">
                <input type="hidden" name="action" value="gps_audience_save">
                <input type="hidden" name="kind" value="role">
                <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
                <?php wp_nonce_field(self::NONCE . '_save_role_' . $id); ?>
                <div class="gps-set-fields">
                    <div class="gps-set-field">
                        <label for="gps_aud_name"><?php esc_html_e('Name people see', 'gps-courses'); ?></label>
                        <input type="text" id="gps_aud_name" name="name" value="<?php echo esc_attr($r['name']); ?>" required maxlength="120">
                    </div>
                    <label class="gps-aud-check"><input type="checkbox" name="dentist" value="1"<?php checked($r['dentist']); ?>> <?php esc_html_e('This is a dentist role (Role × topic table; "Roles other than dentists" in announcements)', 'gps-courses'); ?></label>
                    <div class="gps-set-grid">
                        <?php self::fcrm_field('role', (string) $r['fcrm_tag'], 'role:' . $id); ?>
                        <?php self::ghl_field((string) $r['ghl_tag'], $is_new ? 'role' : ''); ?>
                    </div>
                </div>
                <div class="gps-set-card__foot gps-aud-foot">
                    <?php if (!$is_new) {
                        self::footer_tools('role', $r, $others);
                    } ?>
                    <span class="gps-aud-foot__main">
                        <a href="<?php echo esc_url(self::url()); ?>" class="gps-set-link"><?php esc_html_e('Cancel', 'gps-courses'); ?></a>
                        <button type="submit" class="gps-set-btn gps-set-btn--primary"><?php esc_html_e('Save role', 'gps-courses'); ?></button>
                    </span>
                </div>
            </form>
            <?php if (!$is_new) {
                self::side_forms('role', $id);
            } ?>
        </section>
        <?php
    }

    /* ============================================================
     * Handlers (admin-post.php)
     * ============================================================ */

    protected static function check() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to change these settings.', 'gps-courses'), 403);
        }
    }

    protected static function back(array $args) {
        $anchor = isset($args['edit']) || isset($args['role']) ? '#gps-aud-edit' : '';
        wp_safe_redirect(self::url($args) . $anchor);
        exit;
    }

    protected static function kind() {
        $kind = isset($_POST['kind']) ? sanitize_key(wp_unslash($_POST['kind'])) : '';
        return 'role' === $kind ? 'role' : 'topic';
    }

    protected static function items($kind) {
        return 'role' === $kind ? Audience_Topics::roles() : Audience_Topics::topics();
    }

    protected static function store($kind, array $items) {
        if ('role' === $kind) {
            Audience_Topics::save_roles(array_values($items));
        } else {
            Audience_Topics::save_topics(array_values($items));
        }
    }

    /** "a, b\nc" → trimmed non-empty pieces. */
    protected static function pieces($raw) {
        $parts = preg_split('/[,\r\n]+/', (string) $raw);
        return array_values(array_unique(array_filter(array_map('trim', (array) $parts), 'strlen')));
    }

    protected static function tag_text($raw) {
        return substr(trim(sanitize_text_field((string) $raw)), 0, 100);
    }

    public static function handle_save() {
        self::check();
        $kind = self::kind();
        $id   = isset($_POST['id']) ? sanitize_key(wp_unslash($_POST['id'])) : '';
        check_admin_referer(self::NONCE . '_save_' . $kind . '_' . $id);
        $items = self::items($kind);
        $name  = isset($_POST['name']) ? trim(sanitize_text_field(wp_unslash($_POST['name']))) : '';
        $back  = 'role' === $kind ? 'role' : 'edit';
        if ('' === $name) {
            self::back([$back => $id ?: 'new', 'gps_aud_msg' => 'name']);
        }
        if ('' !== $id && !isset($items[$id])) {
            self::back(['gps_aud_msg' => 'invalid']);
        }
        $is_new = '' === $id;
        if ($is_new) {
            // New: a stable ID from the name, unique among topics / roles
            $base = substr(sanitize_key(sanitize_title($name)), 0, 40) ?: $kind;
            // "new" / "none" are screen and filter values; numeric keys break strict lookups
            if (in_array($base, ['new', 'none', 'all'], true) || ctype_digit($base)) {
                $base = substr($kind, 0, 1) . '-' . $base;
            }
            $id   = $base;
            $n    = 2;
            while (isset($items[$id]) || '*' === $id) {
                $id = $base . '-' . $n++;
            }
            $items[$id] = ['id' => $id, 'status' => 'active', 'merged_into' => ''];
        }
        $item = $items[$id];
        $item['name']     = substr($name, 0, 120);
        $item['fcrm_tag'] = isset($_POST['fcrm_tag']) ? self::tag_text(wp_unslash($_POST['fcrm_tag'])) : '';
        $item['ghl_tag']  = isset($_POST['ghl_tag']) ? self::tag_text(wp_unslash($_POST['ghl_tag'])) : '';
        if ('__default__' === $item['fcrm_tag']) {
            $item['fcrm_tag'] = $kind . ':' . $id;
        }
        if ($is_new && '' === $item['ghl_tag']) {
            $item['ghl_tag'] = $kind . ':' . $id;
        }

        if ('role' === $kind) {
            $item['dentist'] = !empty($_POST['dentist']);
        } else {
            $raw_page = isset($_POST['page_id']) && is_scalar($_POST['page_id']) ? sanitize_text_field(wp_unslash($_POST['page_id'])) : '0';
            $page = absint($raw_page);
            $item['page_id']  = $page && 'page' === get_post_type($page) ? $page : 0;
            // The topic key of that page: the topic finds its page again if it is replaced
            $item['page_key'] = $item['page_id'] && class_exists(__NAMESPACE__ . '\\Topic_Pages') ? sanitize_key((string) get_post_meta($item['page_id'], Topic_Pages::META, true)) : '';
            if (!$item['page_id'] && 0 === strpos($raw_page, 'key:')) {
                $item['page_key'] = sanitize_key(substr($raw_page, 4)); // page still to be created
            }
            $item['tags']     = array_values(array_unique(array_filter(array_map('sanitize_title', self::pieces(isset($_POST['tags']) ? wp_unslash($_POST['tags']) : '')))));
            $item['words']    = array_values(array_unique(array_filter(array_map(function ($w) {
                return strtolower(substr(sanitize_text_field($w), 0, 60));
            }, self::pieces(isset($_POST['words']) ? wp_unslash($_POST['words']) : '')))));
            $item['seminars']      = !empty($_POST['seminars']);
            $item['show_register'] = !empty($_POST['show_register']);
            $item['show_account']  = !empty($_POST['show_account']);
            $item['show_reports']  = !empty($_POST['show_reports']);
        }
        $items[$id] = $item;
        self::store($kind, $items);
        self::back([$back => $id, 'gps_aud_msg' => 'saved']);
    }

    public static function handle_order() {
        self::check();
        $kind = self::kind();
        check_admin_referer(self::NONCE . '_order_' . $kind);
        $items = self::items($kind);
        $order = [];
        if (isset($_POST['order']) && is_array($_POST['order'])) {
            foreach (wp_unslash($_POST['order']) as $id) {
                $id = sanitize_key($id);
                if (isset($items[$id]) && !in_array($id, $order, true)) {
                    $order[] = $id;
                }
            }
        }
        // Anything not posted keeps its place at the end
        foreach (array_keys($items) as $id) {
            if (!in_array($id, $order, true)) {
                $order[] = $id;
            }
        }
        // Without JavaScript: one row up / down
        if (!empty($_POST['move']) && is_string($_POST['move'])) {
            $parts = explode('|', sanitize_text_field(wp_unslash($_POST['move'])));
            $pos   = array_search(sanitize_key($parts[0]), $order, true);
            $dir   = isset($parts[1]) && 'down' === $parts[1] ? 1 : -1;
            if (false !== $pos && isset($order[$pos + $dir])) {
                $tmp = $order[$pos + $dir];
                $order[$pos + $dir] = $order[$pos];
                $order[$pos] = $tmp;
            }
        }
        $sorted = [];
        foreach ($order as $id) {
            $sorted[$id] = $items[$id];
        }
        self::store($kind, $sorted);
        self::back(['gps_aud_msg' => 'order']);
    }

    public static function handle_merge() {
        self::check();
        $kind = self::kind();
        $id   = isset($_POST['id']) ? sanitize_key(wp_unslash($_POST['id'])) : '';
        check_admin_referer(self::NONCE . '_merge_' . $kind . '_' . $id);
        $into = isset($_POST['into']) ? sanitize_key(wp_unslash($_POST['into'])) : '';
        $active = 'role' === $kind ? Audience_Topics::active_roles() : Audience_Topics::active();
        if ('' === $into || !isset($active[$into]) || $into === $id) {
            self::back([('role' === $kind ? 'role' : 'edit') => $id, 'gps_aud_msg' => 'invalid']);
        }
        $ok = 'role' === $kind ? Audience_Topics::merge_role($id, $into) : Audience_Topics::merge_topic($id, $into);
        self::back($ok ? [('role' === $kind ? 'role' : 'edit') => $into, 'gps_aud_msg' => 'merged'] : ['gps_aud_msg' => 'invalid']);
    }

    public static function handle_settings() {
        self::check();
        check_admin_referer(self::NONCE . '_settings');
        $value = !empty($_POST['assume_customers']) ? 'yes' : 'no';
        if (get_option(Audience_Topics::OPT_ASSUME, 'yes') !== $value) {
            update_option(Audience_Topics::OPT_ASSUME, $value);
            Audience_Topics::bump(); // the cached counts follow the new rule
        }
        self::back(['gps_aud_msg' => 'settings']);
    }

    public static function handle_archive() {
        self::check();
        $kind = self::kind();
        $id   = isset($_POST['id']) ? sanitize_key(wp_unslash($_POST['id'])) : '';
        check_admin_referer(self::NONCE . '_archive_' . $kind . '_' . $id);
        $items = self::items($kind);
        if (!isset($items[$id]) || '' !== $items[$id]['merged_into']) {
            self::back(['gps_aud_msg' => 'invalid']);
        }
        $restore = 'active' !== $items[$id]['status'];
        $items[$id]['status'] = $restore ? 'active' : 'archived';
        self::store($kind, $items);
        self::back([('role' === $kind ? 'role' : 'edit') => $id, 'gps_aud_msg' => $restore ? 'restored' : 'archived']);
    }
}
