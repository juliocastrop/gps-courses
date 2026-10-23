<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

class Posttypes {

    /* ============================================================
     * Bootstrap
     * ============================================================ */
    /**
     * Inicializa hooks de registro (frontend) y menús (admin).
     */
    public static function init() {
        add_action('init',            [__CLASS__, 'register_cpts']);
        add_action('admin_menu',      [__CLASS__, 'register_menus']);
        add_action('admin_init',      [__CLASS__, 'register_metaboxes']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'admin_enqueue_scripts']);
        add_action('edit_form_after_title', [__CLASS__, 'custom_event_edit_screen']);
        add_action('edit_form_after_title', [__CLASS__, 'seminar_edit_screen']);
        add_filter('get_user_option_screen_layout_gps_seminar', [__CLASS__, 'seminar_screen_layout']);
        add_filter('screen_layout_columns', [__CLASS__, 'event_screen_layout_columns']);
        add_filter('get_user_option_screen_layout_gps_event', [__CLASS__, 'event_screen_layout']);
        // Before AI Search (add_meta_boxes, 30) so the sidebar reads Publish, Course image, AI Search
        add_action('add_meta_boxes', [__CLASS__, 'event_meta_boxes'], 20);
        add_filter('get_user_option_closedpostboxes_gps_event', [__CLASS__, 'event_closed_boxes']);

        // Disable block editor for classic editor post types
        add_filter('use_block_editor_for_post_type', [__CLASS__, 'disable_block_editor'], 10, 2);

        // AJAX handlers for adding categories and tags
        add_action('wp_ajax_gps_add_category', [__CLASS__, 'ajax_add_category']);
        add_action('wp_ajax_gps_add_tag', [__CLASS__, 'ajax_add_tag']);

        // AJAX handlers for thumbnail operations
        add_action('wp_ajax_gps_set_course_thumbnail', [__CLASS__, 'ajax_set_course_thumbnail']);
        add_action('wp_ajax_gps_remove_course_thumbnail', [__CLASS__, 'ajax_remove_course_thumbnail']);

        // Clear calendar cache when events are saved/updated
        add_action('save_post_gps_event', [__CLASS__, 'clear_calendar_cache']);
        add_action('delete_post', [__CLASS__, 'clear_calendar_cache']);

        // One-time migration for old meta keys
        add_action('admin_init', [__CLASS__, 'migrate_old_meta_keys']);
    }

    /**
     * Compat: usado por el Activator durante la activación para poder hacer flush.
     * No registra menús (sólo CPTs) para correr en contexto de activación.
     */
    public static function register() {
        self::register_cpts();
    }

    /* ============================================================
     * CPTs
     * ============================================================ */
    public static function register_cpts() {
        $slug = get_option('gps_courses_slug', 'courses');
        $slug = sanitize_title($slug ?: 'courses');

        // Register taxonomies first
        register_taxonomy('gps_event_category', 'gps_event', [
            'labels'             => [
                'name'                       => __('Categories', 'gps-courses'),
                'singular_name'              => __('Category', 'gps-courses'),
                'menu_name'                  => __('Categories', 'gps-courses'),
                'all_items'                  => __('All Categories', 'gps-courses'),
                'edit_item'                  => __('Edit Category', 'gps-courses'),
                'view_item'                  => __('View Category', 'gps-courses'),
                'update_item'                => __('Update Category', 'gps-courses'),
                'add_new_item'               => __('Add Category', 'gps-courses'),
                'new_item_name'              => __('New Category Name', 'gps-courses'),
                'search_items'               => __('Search Categories', 'gps-courses'),
                'popular_items'              => __('Popular Categories', 'gps-courses'),
                'not_found'                  => __('No categories found.', 'gps-courses'),
                'back_to_items'              => __('&larr; Go to Categories', 'gps-courses'),
                'separate_items_with_commas' => __('Separate categories with commas', 'gps-courses'),
                'add_or_remove_items'        => __('Add or remove categories', 'gps-courses'),
                'choose_from_most_used'      => __('Choose from the most used categories', 'gps-courses'),
                'parent_item'                => __('Parent Category', 'gps-courses'),
                'parent_item_colon'          => __('Parent Category:', 'gps-courses'),
            ],
            'public'             => true,
            'hierarchical'       => true,
            'show_ui'            => true,
            'show_admin_column'  => true,
            'show_in_nav_menus'  => true,
            'show_in_rest'       => true,
            'rewrite'            => ['slug' => 'course-category'],
        ]);

        register_taxonomy('gps_event_tag', 'gps_event', [
            'labels'             => [
                'name'                       => __('Tags', 'gps-courses'),
                'singular_name'              => __('Tag', 'gps-courses'),
                'menu_name'                  => __('Tags', 'gps-courses'),
                'all_items'                  => __('All Tags', 'gps-courses'),
                'edit_item'                  => __('Edit Tag', 'gps-courses'),
                'view_item'                  => __('View Tag', 'gps-courses'),
                'update_item'                => __('Update Tag', 'gps-courses'),
                'add_new_item'               => __('Add Tag', 'gps-courses'),
                'new_item_name'              => __('New Tag Name', 'gps-courses'),
                'search_items'               => __('Search Tags', 'gps-courses'),
                'popular_items'              => __('Popular Tags', 'gps-courses'),
                'not_found'                  => __('No tags found.', 'gps-courses'),
                'back_to_items'              => __('&larr; Go to Tags', 'gps-courses'),
                'separate_items_with_commas' => __('Separate tags with commas', 'gps-courses'),
                'add_or_remove_items'        => __('Add or remove tags', 'gps-courses'),
                'choose_from_most_used'      => __('Choose from the most used tags', 'gps-courses'),
                'parent_item'                => __('Parent Tag', 'gps-courses'),
                'parent_item_colon'          => __('Parent Tag:', 'gps-courses'),
            ],
            'public'             => true,
            'hierarchical'       => false,
            'show_ui'            => true,
            'show_admin_column'  => true,
            'show_in_nav_menus'  => true,
            'show_in_rest'       => true,
            'rewrite'            => ['slug' => 'course-tag'],
        ]);

        // CPT: Courses (antes 'Events')
        register_post_type('gps_event', [
            'label'         => __('Courses', 'gps-courses'),
            'labels'        => [
                'name'               => __('Courses', 'gps-courses'),
                'singular_name'      => __('Course', 'gps-courses'),
                'add_new'            => __('Add Course', 'gps-courses'),
                'add_new_item'       => __('Add Course', 'gps-courses'),
                'edit_item'          => __('Edit Course', 'gps-courses'),
                'new_item'           => __('New Course', 'gps-courses'),
                'view_item'          => __('View Course', 'gps-courses'),
                'search_items'       => __('Search Courses', 'gps-courses'),
                'not_found'          => __('No courses found', 'gps-courses'),
                'not_found_in_trash' => __('No courses found in trash', 'gps-courses'),
                'all_items'          => __('All Courses', 'gps-courses'),
                'view_items'         => __('View Courses', 'gps-courses'),
                'menu_name'          => __('Courses', 'gps-courses'),
            ],
            'description'   => __('GPS Dental Training courses', 'gps-courses'),
            'public'        => true,
            'show_in_menu'  => 'gps-dashboard',
            'menu_icon'     => 'dashicons-welcome-learn-more',
            'supports'      => ['title', 'thumbnail'],
            'has_archive'   => true,
            'rewrite'       => ['slug' => $slug, 'with_front' => false],
            'show_in_rest'  => false,
        ]);

        // CPT: Sessions
        register_post_type('gps_session', [
            'label'         => __('Sessions', 'gps-courses'),
            'public'        => false,
            'show_ui'       => false, // 0 items, orphaned: registered so nothing breaks, no admin screen
            'show_in_menu'  => false,
            'menu_icon'     => 'dashicons-clock',
            'supports'      => ['title'],
            'show_in_rest'  => true,
        ]);

        // CPT: Organizers
        register_post_type('gps_organizer', [
            'label'         => __('Organizers', 'gps-courses'),
            'public'        => false,
            'show_ui'       => false, // 0 items, orphaned: registered so nothing breaks, no admin screen
            'show_in_menu'  => false,
            'menu_icon'     => 'dashicons-groups',
            'supports'      => ['title','editor','thumbnail'],
            'show_in_rest'  => true,
        ]);

        // CPT: Sponsors
        register_post_type('gps_sponsor', [
            'label'         => __('Sponsors', 'gps-courses'),
            'labels'        => [
                'name'               => __('Sponsors', 'gps-courses'),
                'singular_name'      => __('Sponsor', 'gps-courses'),
                'menu_name'          => __('Sponsors', 'gps-courses'),
                'all_items'          => __('Sponsors', 'gps-courses'),
                'add_new'            => __('Add Sponsor', 'gps-courses'),
                'add_new_item'       => __('Add Sponsor', 'gps-courses'),
                'edit_item'          => __('Edit Sponsor', 'gps-courses'),
                'new_item'           => __('New Sponsor', 'gps-courses'),
                'view_item'          => __('View Sponsor', 'gps-courses'),
                'view_items'         => __('View Sponsors', 'gps-courses'),
                'search_items'       => __('Search Sponsors', 'gps-courses'),
                'not_found'          => __('No sponsors found.', 'gps-courses'),
                'not_found_in_trash' => __('No sponsors found in Trash.', 'gps-courses'),
                'item_published'     => __('Sponsor published.', 'gps-courses'),
                'item_updated'       => __('Sponsor updated.', 'gps-courses'),
                'filter_items_list'  => __('Filter sponsors list', 'gps-courses'),
                'items_list'         => __('Sponsors list', 'gps-courses'),
            ],
            'public'        => false,
            'show_ui'       => true,
            'show_in_menu'  => 'gps-dashboard',
            'menu_icon'     => 'dashicons-megaphone',
            'supports'      => ['title','thumbnail','excerpt'],
            'show_in_rest'  => true,
        ]);

        // CPT: Speakers
        register_post_type('gps_speaker', [
            'label'         => __('Speakers', 'gps-courses'),
            'labels'        => [
                'name'               => __('Speakers', 'gps-courses'),
                'singular_name'      => __('Speaker', 'gps-courses'),
                'menu_name'          => __('Speakers', 'gps-courses'),
                'all_items'          => __('Speakers', 'gps-courses'),
                'add_new'            => __('Add Speaker', 'gps-courses'),
                'add_new_item'       => __('Add Speaker', 'gps-courses'),
                'edit_item'          => __('Edit Speaker', 'gps-courses'),
                'new_item'           => __('New Speaker', 'gps-courses'),
                'view_item'          => __('View Speaker', 'gps-courses'),
                'view_items'         => __('View Speakers', 'gps-courses'),
                'search_items'       => __('Search Speakers', 'gps-courses'),
                'not_found'          => __('No speakers found.', 'gps-courses'),
                'not_found_in_trash' => __('No speakers found in Trash.', 'gps-courses'),
                'item_published'     => __('Speaker published.', 'gps-courses'),
                'item_updated'       => __('Speaker updated.', 'gps-courses'),
                'filter_items_list'  => __('Filter speakers list', 'gps-courses'),
                'items_list'         => __('Speakers list', 'gps-courses'),
            ],
            'description'   => __('Speakers and instructors for courses', 'gps-courses'),
            // Public profiles at /team/<name>/ (About_Page serves them, or sends
            // visitors to the About page while its GPS templates are off)
            'public'              => true,
            'exclude_from_search' => true,
            'show_in_nav_menus'   => false,
            'has_archive'         => false,
            'rewrite'             => ['slug' => 'team', 'with_front' => false],
            'show_ui'       => true,
            'show_in_menu'  => 'gps-dashboard',
            'menu_icon'     => 'dashicons-businessman',
            'supports'      => ['title','editor','thumbnail','page-attributes'],
            'show_in_rest'  => true,
        ]);

        // CPT: Monthly Seminars
        register_post_type('gps_seminar', [
            'label'         => __('Seminars', 'gps-courses'),
            'labels'        => [
                // Public name: the /monthly-seminars/ archive title and Yoast breadcrumb use it
                'name'               => __('Monthly Seminars', 'gps-courses'),
                'singular_name'      => __('Seminar', 'gps-courses'),
                'add_new'            => __('Add Seminar', 'gps-courses'),
                'add_new_item'       => __('Add Seminar', 'gps-courses'),
                'edit_item'          => __('Edit Seminar', 'gps-courses'),
                'new_item'           => __('New Seminar', 'gps-courses'),
                'view_item'          => __('View Seminar', 'gps-courses'),
                'search_items'       => __('Search Seminars', 'gps-courses'),
                'not_found'          => __('No seminars found', 'gps-courses'),
                'not_found_in_trash' => __('No seminars found in trash', 'gps-courses'),
                'all_items'          => __('Monthly Seminars', 'gps-courses'),
                'menu_name'          => __('Monthly Seminars', 'gps-courses'),
                'view_items'         => __('View Monthly Seminars', 'gps-courses'),
            ],
            'description'   => __('GPS Monthly Seminars - 10-session program', 'gps-courses'),
            'public'        => true,
            'show_ui'       => true,
            'show_in_menu'  => 'gps-dashboard',
            'menu_icon'     => 'dashicons-calendar-alt',
            'supports'      => ['title', 'editor', 'thumbnail'],
            'has_archive'   => true,
            'rewrite'       => ['slug' => 'monthly-seminars', 'with_front' => false],
            'show_in_rest'  => false,
        ]);

        // ====== Metadatos (REST + sanitización server-side) ======
        // Event/Course
        register_post_meta('gps_event','_gps_ce_credits',[
            'type'         => 'number',
            'single'       => true,
            'default'      => 0,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_event','_gps_start_date',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_event','_gps_end_date',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_event','_gps_start_time',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_event','_gps_end_time',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_event','_gps_venue',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_event','_gps_objectives',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);

        // Session
        register_post_meta('gps_session','_gps_event_id',[
            'type'         => 'integer',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_session','_gps_start',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_session','_gps_end',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_session','_gps_wc_product_id',[
            'type'         => 'integer',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);

        // WooCommerce Product - bidirectional link to session
        register_post_meta('product','_gps_session_id',[
            'type'         => 'integer',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);

        // Monthly Seminar
        register_post_meta('gps_seminar','_gps_seminar_year',[
            'type'         => 'integer',
            'single'       => true,
            'default'      => date('Y'),
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_seminar','_gps_seminar_capacity',[
            'type'         => 'integer',
            'single'       => true,
            'default'      => 50,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_seminar','_gps_seminar_product_id',[
            'type'         => 'integer',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_seminar','_gps_seminar_status',[
            'type'         => 'string',
            'single'       => true,
            'default'      => 'upcoming',
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_seminar','_gps_seminar_tuition',[
            'type'         => 'number',
            'single'       => true,
            'default'      => 750,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);

        // Speaker
        register_post_meta('gps_speaker','_gps_designation',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_speaker','_gps_company',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_speaker','_gps_email',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_speaker','_gps_phone',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_speaker','_gps_social_twitter',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_speaker','_gps_social_linkedin',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
        register_post_meta('gps_speaker','_gps_social_facebook',[
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);

        // Event-Speaker relationship (many-to-many via serialized array)
        register_post_meta('gps_event','_gps_speaker_ids',[
            'type'         => 'array',
            'single'       => true,
            'show_in_rest' => [
                'schema' => [
                    'type'  => 'array',
                    'items' => ['type' => 'integer'],
                ],
            ],
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);

        // Session-Speaker relationship
        register_post_meta('gps_session','_gps_speaker_ids',[
            'type'         => 'array',
            'single'       => true,
            'show_in_rest' => [
                'schema' => [
                    'type'  => 'array',
                    'items' => ['type' => 'integer'],
                ],
            ],
            'auth_callback'=> function() { return current_user_can('edit_posts'); },
        ]);
    }

    /* ============================================================
     * Menú principal (admin)
     * ============================================================ */
    public static function register_menus() {
        // Menú principal
        add_menu_page(
            __('GPS Courses', 'gps-courses'),
            __('GPS Courses', 'gps-courses'),
            'manage_options',
            'gps-dashboard',
            [__CLASS__, 'render_dashboard_page'],
            'dashicons-welcome-learn-more',
            6
        );

        // Add submenu for Categories
        add_submenu_page(
            'gps-dashboard',
            __('Categories', 'gps-courses'),
            __('Categories', 'gps-courses'),
            'manage_categories',
            'edit-tags.php?taxonomy=gps_event_category&post_type=gps_event'
        );

        // Add submenu for Tags
        add_submenu_page(
            'gps-dashboard',
            __('Tags', 'gps-courses'),
            __('Tags', 'gps-courses'),
            'manage_categories',
            'edit-tags.php?taxonomy=gps_event_tag&post_type=gps_event'
        );
    }

    public static function render_dashboard_page() {
        echo '<div class="wrap gps-dashboard">';
        echo '<h1>📘 GPS Courses</h1>';
        echo '<p>'.esc_html__('Welcome to GPS Dental Training Course Management.', 'gps-courses').'</p>';
        echo '<style>
            .gps-links{margin-top:18px}
            .gps-links ul{margin:0;padding:0;list-style:none;display:grid;gap:8px;max-width:560px}
            .gps-links li a{display:block;padding:10px 12px;border-radius:6px;background:#f3f4f6;text-decoration:none}
            .gps-links li a:hover{background:#e6eefc}
        </style>';
        echo '<div class="gps-links"><ul>';
        echo '<li>📅 <a href="'.admin_url('edit.php?post_type=gps_event').'">'.esc_html__('Manage Courses','gps-courses').'</a></li>';
        echo '<li>🎫 <a href="'.admin_url('edit.php?post_type=gps_ticket').'">'.esc_html__('Manage Tickets','gps-courses').'</a></li>';
        echo '<li>🎟️ <a href="'.admin_url('admin.php?page=gps-purchased-tickets').'">'.esc_html__('Purchased Tickets','gps-courses').'</a></li>';
        echo '<li>📱 <a href="'.admin_url('admin.php?page=gps-attendance').'">'.esc_html__('Course Scanner','gps-courses').'</a></li>';
        echo '<li>📊 <a href="'.admin_url('admin.php?page=gps-attendance-report').'">'.esc_html__('Attendance Report','gps-courses').'</a></li>';
        echo '<li>🎤 <a href="'.admin_url('edit.php?post_type=gps_speaker').'">'.esc_html__('Manage Speakers','gps-courses').'</a></li>';
        echo '<li>💼 <a href="'.admin_url('edit.php?post_type=gps_sponsor').'">'.esc_html__('Manage Sponsors','gps-courses').'</a></li>';
        echo '<li>⚙️ <a href="'.admin_url('admin.php?page=gps-settings').'">'.esc_html__('Settings','gps-courses').'</a></li>';
        echo '</ul></div>';
        echo '</div>';
    }

    /* ============================================================
     * Metaboxes (admin) y guardado
     * ============================================================ */
    public static function register_metaboxes() {
        // NOTE: Event metaboxes are NOT registered here anymore
        // Events use the custom tabbed edit screen (custom_event_edit_screen)
        // Only register metaboxes for other post types

        add_meta_box(
            'gps_session_meta',
            __('Session Details','gps-courses'),
            [__CLASS__, 'render_session_meta'],
            'gps_session', 'side', 'default'
        );

        add_meta_box(
            'gps_speaker_meta',
            __('Speaker Details','gps-courses'),
            [__CLASS__, 'render_speaker_meta'],
            'gps_speaker', 'side', 'default'
        );

        // Monthly Seminars: the program editor is printed under the title
        // (seminar_edit_screen), not in "Seminar Configuration" / "Session
        // Schedule (10 Sessions)" boxes. Same fields, nonce and save_seminar_meta.

        add_action('save_post_gps_event',   [__CLASS__, 'save_event_meta']);
        add_action('save_post_gps_session', [__CLASS__, 'save_session_meta']);
        add_action('save_post_gps_speaker', [__CLASS__, 'save_speaker_meta']);
        add_action('save_post_gps_seminar', [__CLASS__, 'save_seminar_meta']);
    }

    /* -------- Event/Course Metabox -------- */
    public static function render_event_meta($post) {
        wp_nonce_field('gps_event_meta', 'gps_event_nonce');

        $start = get_post_meta($post->ID, '_gps_date_start', true);
        $end   = get_post_meta($post->ID, '_gps_date_end',   true);
        $ce    = (float) get_post_meta($post->ID, '_gps_ce_credits', true);
        $venue = get_post_meta($post->ID, '_gps_venue',      true);
        ?>
        <p><label><strong><?php _e('Start (YYYY-MM-DD HH:MM)','gps-courses'); ?></strong></label>
        <input type="text" name="gps_date_start" value="<?php echo esc_attr($start); ?>" class="widefat" placeholder="2025-11-21 08:00"></p>

        <p><label><strong><?php _e('End (YYYY-MM-DD HH:MM)','gps-courses'); ?></strong></label>
        <input type="text" name="gps_date_end" value="<?php echo esc_attr($end); ?>" class="widefat" placeholder="2025-11-22 17:00"></p>

        <p><label><strong><?php _e('CE Credits','gps-courses'); ?></strong></label>
        <input type="number" min="0" step="0.5" name="gps_ce_credits" value="<?php echo esc_attr($ce); ?>" class="widefat"></p>

        <p><label><strong><?php _e('Venue / Address','gps-courses'); ?></strong></label>
        <input type="text" name="gps_venue" value="<?php echo esc_attr($venue); ?>" class="widefat" placeholder="6320 Sugarloaf Pkwy, Duluth, GA"></p>
        <?php
    }

    public static function save_event_meta($post_id) {
        if (!isset($_POST['gps_event_meta_nonce']) || !wp_verify_nonce($_POST['gps_event_meta_nonce'], 'gps_event_meta_nonce')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!current_user_can('edit_post', $post_id)) return;

        // An edition saves only its own fields (dates, venue, CE, label, speakers)
        if (Editions::of($post_id)) {
            Editions_Admin::save_child_meta($post_id);
            return;
        }
        // A course with editions: dates, venue and CE come from its current
        // edition (Editions::sync), the form shows them read-only
        // Same rule as the form: a course fed by a published edition skips the edition fields
        $has_editions = Editions::is_master($post_id) && Editions::current($post_id) > 0;

        // Migrate old meta keys to new ones (one-time migration)
        $old_start = $has_editions ? '' : get_post_meta($post_id, '_gps_date_start', true);
        $old_end = $has_editions ? '' : get_post_meta($post_id, '_gps_date_end', true);
        if (!empty($old_start) && empty(get_post_meta($post_id, '_gps_start_date', true))) {
            update_post_meta($post_id, '_gps_start_date', $old_start);
        }
        if (!empty($old_end) && empty(get_post_meta($post_id, '_gps_end_date', true))) {
            update_post_meta($post_id, '_gps_end_date', $old_end);
        }

        // Date and time fields
        $start_date = sanitize_text_field($_POST['gps_start_date'] ?? '');
        $end_date   = sanitize_text_field($_POST['gps_end_date'] ?? '');
        $start_time = sanitize_text_field($_POST['gps_start_time'] ?? '');
        $end_time   = sanitize_text_field($_POST['gps_end_time'] ?? '');

        // Location fields
        $venue   = sanitize_text_field($_POST['gps_venue'] ?? 'GPS Dental Training Center');
        $address = sanitize_text_field($_POST['gps_address'] ?? '');
        $city    = sanitize_text_field($_POST['gps_city'] ?? '');
        $state   = sanitize_text_field($_POST['gps_state'] ?? '');
        $zip     = sanitize_text_field($_POST['gps_zip'] ?? '');
        $country = sanitize_text_field($_POST['gps_country'] ?? '');

        // Other fields
        $ce_credits = floatval($_POST['gps_ce_credits'] ?? 0);
        $instructor = sanitize_text_field($_POST['gps_instructor'] ?? '');
        $description = wp_kses_post($_POST['gps_description'] ?? '');
        $course_description = sanitize_textarea_field($_POST['gps_course_description'] ?? '');
        $objectives = sanitize_textarea_field($_POST['gps_objectives'] ?? '');

        // Update all metadata (the edition fields only for a course without editions)
        if (!$has_editions) {
            update_post_meta($post_id, '_gps_start_date', $start_date);
            update_post_meta($post_id, '_gps_end_date', $end_date);
            update_post_meta($post_id, '_gps_start_time', $start_time);
            update_post_meta($post_id, '_gps_end_time', $end_time);
            update_post_meta($post_id, '_gps_venue', $venue);
            update_post_meta($post_id, '_gps_address', $address);
            update_post_meta($post_id, '_gps_city', $city);
            update_post_meta($post_id, '_gps_state', $state);
            update_post_meta($post_id, '_gps_zip', $zip);
            update_post_meta($post_id, '_gps_country', $country);
            update_post_meta($post_id, '_gps_ce_credits', $ce_credits);
        }
        update_post_meta($post_id, '_gps_instructor', $instructor);
        update_post_meta($post_id, '_gps_description', $description);
        update_post_meta($post_id, '_gps_course_description', $course_description);
        update_post_meta($post_id, '_gps_objectives', $objectives);

        // Handle category
        if (isset($_POST['gps_category']) && !empty($_POST['gps_category'])) {
            wp_set_post_terms($post_id, [(int)$_POST['gps_category']], 'gps_event_category');
        } else {
            wp_set_post_terms($post_id, [], 'gps_event_category');
        }

        // Handle tags
        if (isset($_POST['gps_tags']) && is_array($_POST['gps_tags'])) {
            $tag_ids = array_map('intval', $_POST['gps_tags']);
            wp_set_post_terms($post_id, $tag_ids, 'gps_event_tag');
        } else {
            wp_set_post_terms($post_id, [], 'gps_event_tag');
        }
    }

    /* -------- Course Objectives Metabox -------- */
    public static function render_objectives_meta($post) {
        $objectives = get_post_meta($post->ID, '_gps_objectives', true);
        ?>
        <div class="gps-objectives-editor">
            <p>
                <label><strong><?php _e('Course Objectives','gps-courses'); ?></strong></label>
                <small style="display: block; margin-top: 5px; color: #646970;">
                    <?php _e('Enter one objective per line. These will be displayed with custom icons on the frontend.', 'gps-courses'); ?>
                </small>
            </p>
            <textarea name="gps_objectives" id="gps_objectives" rows="10" class="large-text code" style="width: 100%; font-family: inherit;"><?php echo esc_textarea($objectives); ?></textarea>
            <p class="description">
                <?php _e('Example:', 'gps-courses'); ?><br>
                <?php _e('Learn how to integrate a digital workflow into any type of dental practice', 'gps-courses'); ?><br>
                <?php _e('Gain detailed hands-on experience in the entire digital process', 'gps-courses'); ?>
            </p>
        </div>
        <?php
    }

    /* -------- Session Metabox -------- */
    public static function render_session_meta($post) {
        wp_nonce_field('gps_session_meta', 'gps_session_nonce');

        $event_id   = (int) get_post_meta($post->ID, '_gps_event_id', true);
        $start      = get_post_meta($post->ID, '_gps_start', true);
        $end        = get_post_meta($post->ID, '_gps_end',   true);
        $product_id = (int) get_post_meta($post->ID, '_gps_wc_product_id', true);

        $events = get_posts([
            'post_type'   => 'gps_event',
            'numberposts' => -1,
            'post_status' => 'any',
            'orderby'     => 'title',
            'order'       => 'ASC'
        ]);
        ?>
        <p><label><strong><?php _e('Course','gps-courses'); ?></strong></label>
        <select name="gps_event_id" class="widefat">
            <option value="0"><?php _e('— Select —','gps-courses'); ?></option>
            <?php foreach($events as $e): ?>
                <option value="<?php echo (int) $e->ID; ?>" <?php selected($event_id, $e->ID); ?>>
                    <?php echo esc_html($e->post_title); ?>
                </option>
            <?php endforeach; ?>
        </select></p>

        <p><label><strong><?php _e('Start (YYYY-MM-DD HH:MM)','gps-courses'); ?></strong></label>
        <input type="text" name="gps_session_start" value="<?php echo esc_attr($start); ?>" class="widefat" placeholder="2025-11-21 08:00"></p>

        <p><label><strong><?php _e('End (YYYY-MM-DD HH:MM)','gps-courses'); ?></strong></label>
        <input type="text" name="gps_session_end" value="<?php echo esc_attr($end); ?>" class="widefat" placeholder="2025-11-21 17:00"></p>

        <p><label><strong><?php _e('Woo Product ID (optional)','gps-courses'); ?></strong></label>
        <input type="number" min="0" step="1" name="gps_wc_product_id" value="<?php echo esc_attr($product_id); ?>" class="widefat"></p>
        <?php
    }

    public static function save_session_meta($post_id) {
        if (!isset($_POST['gps_session_nonce']) || !wp_verify_nonce($_POST['gps_session_nonce'], 'gps_session_meta')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!current_user_can('edit_post', $post_id)) return;

        $event_id  = (int) ($_POST['gps_event_id'] ?? 0);
        $start     = sanitize_text_field($_POST['gps_session_start'] ?? '');
        $end       = sanitize_text_field($_POST['gps_session_end']   ?? '');
        $productId = (int) ($_POST['gps_wc_product_id'] ?? 0);

        update_post_meta($post_id, '_gps_event_id',      $event_id);
        update_post_meta($post_id, '_gps_start',         $start);
        update_post_meta($post_id, '_gps_end',           $end);
        update_post_meta($post_id, '_gps_wc_product_id', $productId);

        // Bidirectional link: update product with session ID
        if ($productId > 0 && get_post_type($productId) === 'product') {
            update_post_meta($productId, '_gps_session_id', $post_id);
        }
    }

    /* -------- Speaker Metabox -------- */
    public static function render_speaker_meta($post) {
        wp_nonce_field('gps_speaker_meta', 'gps_speaker_nonce');

        $designation = get_post_meta($post->ID, '_gps_designation', true);
        $company     = get_post_meta($post->ID, '_gps_company',     true);
        $email       = get_post_meta($post->ID, '_gps_email',       true);
        $phone       = get_post_meta($post->ID, '_gps_phone',       true);
        $twitter     = get_post_meta($post->ID, '_gps_social_twitter',  true);
        $linkedin    = get_post_meta($post->ID, '_gps_social_linkedin', true);
        $facebook    = get_post_meta($post->ID, '_gps_social_facebook', true);
        ?>
        <p><label><strong><?php _e('Designation / Title','gps-courses'); ?></strong></label>
        <input type="text" name="gps_designation" value="<?php echo esc_attr($designation); ?>" class="widefat" placeholder="DDS, PhD"></p>

        <p><label><strong><?php _e('Company / Institution','gps-courses'); ?></strong></label>
        <input type="text" name="gps_company" value="<?php echo esc_attr($company); ?>" class="widefat" placeholder="GPS Dental Training"></p>

        <p><label><strong><?php _e('Email','gps-courses'); ?></strong></label>
        <input type="email" name="gps_email" value="<?php echo esc_attr($email); ?>" class="widefat" placeholder="speaker@example.com"></p>

        <p><label><strong><?php _e('Phone','gps-courses'); ?></strong></label>
        <input type="text" name="gps_phone" value="<?php echo esc_attr($phone); ?>" class="widefat" placeholder="+1 (555) 123-4567"></p>

        <hr>
        <h4><?php _e('Social Media','gps-courses'); ?></h4>

        <p><label><strong><?php _e('Twitter','gps-courses'); ?></strong></label>
        <input type="url" name="gps_social_twitter" value="<?php echo esc_attr($twitter); ?>" class="widefat" placeholder="https://twitter.com/username"></p>

        <p><label><strong><?php _e('LinkedIn','gps-courses'); ?></strong></label>
        <input type="url" name="gps_social_linkedin" value="<?php echo esc_attr($linkedin); ?>" class="widefat" placeholder="https://linkedin.com/in/username"></p>

        <p><label><strong><?php _e('Facebook','gps-courses'); ?></strong></label>
        <input type="url" name="gps_social_facebook" value="<?php echo esc_attr($facebook); ?>" class="widefat" placeholder="https://facebook.com/username"></p>

        <hr>
        <p><label><strong><?php _e('Profile page (optional)','gps-courses'); ?></strong></label>
        <input type="url" name="gps_profile_url" value="<?php echo esc_attr(get_post_meta($post->ID, '_gps_profile_url', true)); ?>" class="widefat" placeholder="https://gpsdentaltraining.com/about/">
        <small><?php _e('"View full profile" link on course pages. Photo = featured image, bio = the main text.','gps-courses'); ?></small></p>
        <?php
    }

    public static function save_speaker_meta($post_id) {
        if (!isset($_POST['gps_speaker_nonce']) || !wp_verify_nonce($_POST['gps_speaker_nonce'], 'gps_speaker_meta')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!current_user_can('edit_post', $post_id)) return;

        $designation = sanitize_text_field($_POST['gps_designation'] ?? '');
        $company     = sanitize_text_field($_POST['gps_company']     ?? '');
        $email       = sanitize_email($_POST['gps_email']            ?? '');
        $phone       = sanitize_text_field($_POST['gps_phone']       ?? '');
        $twitter     = esc_url_raw($_POST['gps_social_twitter']      ?? '');
        $linkedin    = esc_url_raw($_POST['gps_social_linkedin']     ?? '');
        $facebook    = esc_url_raw($_POST['gps_social_facebook']     ?? '');

        update_post_meta($post_id, '_gps_designation',      $designation);
        update_post_meta($post_id, '_gps_company',          $company);
        update_post_meta($post_id, '_gps_email',            $email);
        update_post_meta($post_id, '_gps_phone',            $phone);
        update_post_meta($post_id, '_gps_social_twitter',   $twitter);
        update_post_meta($post_id, '_gps_social_linkedin',  $linkedin);
        update_post_meta($post_id, '_gps_social_facebook',  $facebook);

        $profile = esc_url_raw($_POST['gps_profile_url'] ?? '');
        if ($profile) {
            update_post_meta($post_id, '_gps_profile_url', $profile);
        } else {
            delete_post_meta($post_id, '_gps_profile_url');
        }
    }

    /* -------- Monthly Seminar editor -------- */

    /**
     * The program editor, printed under the title (edit_form_after_title,
     * inside form#post) in the GPS admin look, instead of the "Seminar
     * Configuration" and "Session Schedule (10 Sessions)" boxes. Same posted
     * fields (gps_seminar_nonce first, gps_seminar_*, gps_sessions[n][…]),
     * same save handler (save_seminar_meta). admin-seminar-editor.js moves
     * the post title and the Publish / Update buttons into the cards and the
     * Promotional QR box into the side column; without it they stay where
     * WordPress puts them.
     */
    public static function seminar_edit_screen($post) {
        if (!($post instanceof \WP_Post) || 'gps_seminar' !== $post->post_type) {
            return;
        }
        global $wpdb;

        wp_nonce_field('gps_seminar_meta', 'gps_seminar_nonce');

        $id = (int) $post->ID;
        $year = get_post_meta($id, '_gps_seminar_year', true) ?: date('Y');
        $capacity = get_post_meta($id, '_gps_seminar_capacity', true) ?: 50;
        $product_id = get_post_meta($id, '_gps_seminar_product_id', true) ?: '';
        $status = get_post_meta($id, '_gps_seminar_status', true) ?: 'upcoming';
        $tuition = get_post_meta($id, '_gps_seminar_tuition', true) ?: 750;
        $is_new = 'auto-draft' === $post->post_status;

        $has_wc = function_exists('wc_get_products');
        $products = $has_wc ? wc_get_products(['limit' => -1, 'status' => 'publish', 'orderby' => 'title', 'order' => 'ASC']) : [];
        $product = ($product_id && function_exists('wc_get_product')) ? wc_get_product((int) $product_id) : null;

        // Sessions saved for this program, by number
        $sessions_data = [];
        foreach ((array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_seminar_sessions WHERE seminar_id = %d ORDER BY session_number ASC",
            $id
        )) as $session) {
            $sessions_data[$session->session_number] = $session;
        }
        $today = current_time('Y-m-d');
        $next_id = 0;
        $by_date = array_values($sessions_data);
        usort($by_date, function ($a, $b) { return strcmp((string) $a->session_date, (string) $b->session_date); });
        foreach ($by_date as $s) {
            if ((string) $s->session_date >= $today) {
                $next_id = (int) $s->id;
                break;
            }
        }

        $enrolled = $is_new ? 0 : Seminars::get_enrollment_count($id);
        $pill = Seminars::program_pill($status);
        $title = '' !== $post->post_title ? $post->post_title : '';
        $view_url = 'publish' === $post->post_status ? get_permalink($id) : '';
        $money = function ($n) {
            return class_exists(__NAMESPACE__ . '\Ticket_Types_Admin') ? Ticket_Types_Admin::money_text($n) : '$' . $n;
        };
        $statuses = [
            'upcoming'  => __('Upcoming', 'gps-courses'),
            'active'    => __('Active', 'gps-courses'),
            'completed' => __('Completed', 'gps-courses'),
            'cancelled' => __('Cancelled', 'gps-courses'),
        ];
        ?>
        <div id="gps-settings" class="gps-se" data-can-publish="<?php echo current_user_can(get_post_type_object('gps_seminar')->cap->publish_posts) ? '1' : '0'; ?>">
            <header class="gps-se-header">
                <div class="gps-se-header__text">
                    <a class="gps-se-back" href="<?php echo esc_url(admin_url('admin.php?page=gps-seminars')); ?>"><span aria-hidden="true">←</span> <?php esc_html_e('Monthly seminars', 'gps-courses'); ?></a>
                    <h1 class="gps-set-h1" data-gps-heading><?php echo esc_html('' !== $title ? $title : __('New program', 'gps-courses')); ?></h1>
                    <p class="gps-se-lead"><?php
                        /* translators: 1: sessions scheduled, 2: people enrolled */
                        echo esc_html(sprintf(__('%1$d sessions · %2$d enrolled', 'gps-courses'), count($sessions_data), $enrolled));
                        if ($view_url) {
                            echo ' · <a href="' . esc_url($view_url) . '" target="_blank" rel="noopener">' . esc_html__('View on the site', 'gps-courses') . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'gps-courses') . '</span></a>';
                        }
                    ?></p>
                </div>
                <span class="gps-se-pill <?php echo esc_attr($pill[0]); ?>"><?php echo esc_html($pill[1]); ?></span>
            </header>

            <div class="gps-se-layout">
                <div class="gps-se-main">

                    <section class="gps-set-card gps-se-card" aria-labelledby="gps-se-prog">
                        <div class="gps-set-card__head"><h2 id="gps-se-prog"><?php esc_html_e('Program', 'gps-courses'); ?></h2></div>
                        <div class="gps-se-grid">
                            <div class="gps-set-field gps-se-span2 gps-se-name">
                                <label for="title"><?php esc_html_e('Name', 'gps-courses'); ?></label>
                                <div class="gps-se-name__slot" data-gps-title-slot></div>
                                <div class="gps-se-slug" data-gps-slug-slot></div>
                            </div>
                            <div class="gps-set-field">
                                <label for="gps_seminar_year"><?php esc_html_e('Year', 'gps-courses'); ?></label>
                                <input type="number" name="gps_seminar_year" id="gps_seminar_year" value="<?php echo esc_attr($year); ?>" min="2020" max="2050" step="1" required>
                            </div>
                            <div class="gps-set-field">
                                <label for="gps_seminar_status"><?php esc_html_e('Status', 'gps-courses'); ?></label>
                                <select name="gps_seminar_status" id="gps_seminar_status">
                                    <?php foreach ($statuses as $value => $label) : ?>
                                        <option value="<?php echo esc_attr($value); ?>" <?php selected($status, $value); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="gps-set-field">
                                <label for="gps_seminar_capacity"><?php esc_html_e('Seats', 'gps-courses'); ?></label>
                                <input type="number" name="gps_seminar_capacity" id="gps_seminar_capacity" value="<?php echo esc_attr($capacity); ?>" min="1" max="100" step="1" required aria-describedby="gps-se-seats-help">
                                <p class="gps-set-help" id="gps-se-seats-help"><?php esc_html_e('Default: 50 participants', 'gps-courses'); ?></p>
                            </div>
                            <div class="gps-set-field">
                                <label for="gps_seminar_tuition"><?php esc_html_e('Tuition (USD)', 'gps-courses'); ?></label>
                                <input type="number" name="gps_seminar_tuition" id="gps_seminar_tuition" value="<?php echo esc_attr($tuition); ?>" min="0" step="0.01" required aria-describedby="gps-se-tuition-help">
                                <p class="gps-set-help" id="gps-se-tuition-help"><?php esc_html_e('Default: $750', 'gps-courses'); ?></p>
                            </div>
                            <div class="gps-set-field gps-se-span2">
                                <span class="gps-set-label" id="gps-se-wc-label"><?php esc_html_e('WooCommerce product', 'gps-courses'); ?></span>
                                <div class="gps-se-product" aria-labelledby="gps-se-wc-label">
                                    <span class="gps-se-product__info"><?php
                                    if ($product) {
                                        /* translators: 1: product name, 2: product ID, 3: price */
                                        echo esc_html(sprintf(__('%1$s · #%2$d · %3$s', 'gps-courses'), $product->get_name(), (int) $product_id, $money($product->get_price()) ?: __('no price', 'gps-courses')));
                                    } elseif ($product_id) {
                                        /* translators: %d: product ID */
                                        echo esc_html(sprintf(__('Product #%d not found', 'gps-courses'), (int) $product_id));
                                    } else {
                                        esc_html_e('No product linked', 'gps-courses');
                                    }
                                    ?></span>
                                    <?php if ($product) : ?>
                                        <a class="gps-se-link" href="<?php echo esc_url(get_edit_post_link((int) $product_id)); ?>"><?php esc_html_e('Open product', 'gps-courses'); ?></a>
                                    <?php endif; ?>
                                </div>
                                <details class="gps-se-change"<?php echo $product ? '' : ' open'; ?>>
                                    <summary><?php echo esc_html($product ? __('Change product', 'gps-courses') : __('Link a product', 'gps-courses')); ?></summary>
                                    <div class="gps-set-field">
                                        <label for="gps_seminar_product_id"><?php esc_html_e('Product people buy to enroll', 'gps-courses'); ?></label>
                                        <select name="gps_seminar_product_id" id="gps_seminar_product_id">
                                            <option value=""><?php _e('Select Product...','gps-courses'); ?></option>
                                            <?php foreach ($products as $p) : ?>
                                                <option value="<?php echo esc_attr($p->get_id()); ?>" <?php selected($product_id, $p->get_id()); ?>><?php echo esc_html($p->get_name()); ?> (ID: <?php echo (int) $p->get_id(); ?>)</option>
                                            <?php endforeach; ?>
                                        </select>
                                        <p class="gps-set-help"><?php esc_html_e('Saved with the program. Registration runs through this product.', 'gps-courses'); ?></p>
                                    </div>
                                </details>
                            </div>
                        </div>
                    </section>

                    <section class="gps-set-card gps-se-card" aria-labelledby="gps-se-ses">
                        <div class="gps-set-card__head">
                            <h2 id="gps-se-ses"><?php esc_html_e('Sessions', 'gps-courses'); ?></h2>
                            <p><?php esc_html_e('Each session earns 2 CE at check-in. A session can also be sold on its own as an individual ticket.', 'gps-courses'); ?></p>
                        </div>
                        <div class="gps-se-sessions">
                            <?php for ($i = 1; $i <= 10; $i++) :
                                $session = $sessions_data[$i] ?? null;
                                $ind_enabled = $session ? (int) ($session->individual_sales_enabled ?? 0) : 0;
                                $ind_price = $session ? ($session->individual_price ?? '') : '';
                                $ind_ce = $session ? ($session->individual_ce_credits ?? 2) : 2;
                                $ind_product = $session ? ($session->individual_product_id ?? '') : '';
                                $ind_sold = $session ? (int) ($session->individual_sold_count ?? 0) : 0;
                                $f = 'gps_sessions[' . $i . ']';
                                $k = 'gps-se-' . $i;
                                if (!$session) {
                                    $state = 'is-empty';
                                } elseif ((int) $session->id === $next_id) {
                                    $state = 'is-next';
                                } elseif ((string) $session->session_date < $today) {
                                    $state = 'is-held';
                                } else {
                                    $state = 'is-upcoming';
                                }
                                $ind_text = $ind_enabled
                                    ? trim(($money($ind_price) ?: __('no price', 'gps-courses')) . ' · ' . rtrim(rtrim(number_format((float) $ind_ce, 2, '.', ''), '0'), '.') . ' CE')
                                    : __('Off', 'gps-courses');
                                ?>
                                <div class="gps-se-session <?php echo esc_attr($state); ?>" role="group" aria-labelledby="<?php echo esc_attr($k); ?>-h">
                                    <span class="gps-se-session__n" id="<?php echo esc_attr($k); ?>-h"><span class="screen-reader-text"><?php esc_html_e('Session', 'gps-courses'); ?> </span><?php echo (int) $i; ?></span>
                                    <div class="gps-set-field gps-se-f-date">
                                        <label for="<?php echo esc_attr($k); ?>-date"><?php esc_html_e('Date', 'gps-courses'); ?></label>
                                        <input type="date" id="<?php echo esc_attr($k); ?>-date" name="<?php echo esc_attr($f); ?>[date]" value="<?php echo $session ? esc_attr($session->session_date) : ''; ?>" required>
                                    </div>
                                    <div class="gps-se-f-times">
                                        <div class="gps-set-field">
                                            <label for="<?php echo esc_attr($k); ?>-start"><?php esc_html_e('Start', 'gps-courses'); ?></label>
                                            <input type="time" id="<?php echo esc_attr($k); ?>-start" name="<?php echo esc_attr($f); ?>[time_start]" value="<?php echo $session ? esc_attr($session->session_time_start) : '18:00'; ?>">
                                        </div>
                                        <div class="gps-set-field">
                                            <label for="<?php echo esc_attr($k); ?>-end"><?php esc_html_e('End', 'gps-courses'); ?></label>
                                            <input type="time" id="<?php echo esc_attr($k); ?>-end" name="<?php echo esc_attr($f); ?>[time_end]" value="<?php echo $session ? esc_attr($session->session_time_end) : '20:00'; ?>">
                                        </div>
                                    </div>
                                    <div class="gps-set-field gps-se-f-topic">
                                        <label for="<?php echo esc_attr($k); ?>-topic"><?php esc_html_e('Topic', 'gps-courses'); ?></label>
                                        <input type="text" id="<?php echo esc_attr($k); ?>-topic" name="<?php echo esc_attr($f); ?>[topic]" value="<?php echo $session ? esc_attr($session->topic) : ''; ?>" placeholder="<?php esc_attr_e('Session topic...', 'gps-courses'); ?>">
                                        <input type="hidden" name="<?php echo esc_attr($f); ?>[id]" value="<?php echo $session ? esc_attr($session->id) : ''; ?>">
                                    </div>
                                    <div class="gps-set-field gps-se-f-ind">
                                        <span class="gps-set-label" id="<?php echo esc_attr($k); ?>-indl"><?php esc_html_e('Individual ticket', 'gps-courses'); ?></span>
                                        <label class="gps-se-toggle">
                                            <input type="checkbox" name="<?php echo esc_attr($f); ?>[individual_enabled]" value="1" <?php checked($ind_enabled, 1); ?> data-gps-ind aria-controls="<?php echo esc_attr($k); ?>-ind" aria-describedby="<?php echo esc_attr($k); ?>-indl">
                                            <span data-gps-ind-text><?php echo esc_html($ind_text); ?></span>
                                            <span class="screen-reader-text"><?php
                                                /* translators: %d: session number */
                                                echo esc_html(sprintf(__('Sell session %d on its own', 'gps-courses'), $i));
                                            ?></span>
                                        </label>
                                    </div>
                                    <div class="gps-se-ind" id="<?php echo esc_attr($k); ?>-ind" data-gps-ind-fields<?php echo $ind_enabled ? '' : ' hidden'; ?>>
                                        <div class="gps-set-field">
                                            <label for="<?php echo esc_attr($k); ?>-price"><?php esc_html_e('Ticket price', 'gps-courses'); ?></label>
                                            <input type="number" step="0.01" min="0" id="<?php echo esc_attr($k); ?>-price" name="<?php echo esc_attr($f); ?>[individual_price]" value="<?php echo esc_attr($ind_price); ?>" placeholder="$" data-gps-ind-price>
                                        </div>
                                        <div class="gps-set-field">
                                            <label for="<?php echo esc_attr($k); ?>-ce"><?php esc_html_e('CE credits', 'gps-courses'); ?></label>
                                            <input type="number" step="0.5" min="0" id="<?php echo esc_attr($k); ?>-ce" name="<?php echo esc_attr($f); ?>[individual_ce_credits]" value="<?php echo esc_attr($ind_ce); ?>" data-gps-ind-ce>
                                        </div>
                                        <div class="gps-set-field gps-se-ind__product">
                                            <label for="<?php echo esc_attr($k); ?>-product"><?php esc_html_e('Ticket product', 'gps-courses'); ?></label>
                                            <select id="<?php echo esc_attr($k); ?>-product" name="<?php echo esc_attr($f); ?>[individual_product_id]">
                                                <option value=""><?php _e('— None —','gps-courses'); ?></option>
                                                <?php foreach ($products as $p) : ?>
                                                    <option value="<?php echo esc_attr($p->get_id()); ?>" <?php selected($ind_product, $p->get_id()); ?>><?php echo esc_html($p->get_name()); ?> (#<?php echo (int) $p->get_id(); ?>)</option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="gps-se-ind__sold<?php echo $ind_sold > 0 ? ' has-sales' : ''; ?>">
                                            <span class="gps-set-label"><?php esc_html_e('Sold', 'gps-courses'); ?></span>
                                            <span class="gps-se-ind__soldn"><?php echo (int) $ind_sold; ?></span>
                                        </div>
                                    </div>
                                </div>
                            <?php endfor; ?>
                        </div>
                        <p class="gps-set-help"><?php esc_html_e('Every date is required. Sessions run 6:00 PM – 8:00 PM at the GPS Dental Training Center; certificates are issued on June 30 and December 31.', 'gps-courses'); ?></p>
                    </section>
                </div>

                <aside class="gps-se-aside" aria-label="<?php esc_attr_e('Save and promotion', 'gps-courses'); ?>">
                    <section class="gps-set-card gps-se-card gps-se-card--side" aria-labelledby="gps-se-save-h">
                        <div class="gps-set-card__head"><h2 id="gps-se-save-h"><?php esc_html_e('Save', 'gps-courses'); ?></h2></div>
                        <?php if (!$is_new && 'publish' !== $post->post_status) : ?>
                            <p class="gps-se-note"><?php esc_html_e('Draft: not on the site until you publish it.', 'gps-courses'); ?></p>
                        <?php endif; ?>
                        <div class="gps-se-save" data-gps-save-slot></div>
                        <div class="gps-se-preview" data-gps-preview-slot></div>
                        <p class="gps-se-muted"><?php esc_html_e('Changing a date moves that session for everyone enrolled.', 'gps-courses'); ?></p>
                        <details class="gps-se-more" data-gps-more hidden>
                            <summary><?php esc_html_e('More options', 'gps-courses'); ?></summary>
                            <div class="gps-se-more__body" data-gps-misc-slot></div>
                        </details>
                        <div class="gps-se-save__meta">
                            <?php if (!$is_new && current_user_can('delete_post', $id) && 'trash' !== $post->post_status) : ?>
                                <a class="gps-se-trash" href="<?php echo esc_url(get_delete_post_link($id)); ?>"><?php esc_html_e('Move to trash', 'gps-courses'); ?></a>
                            <?php endif; ?>
                            <span class="gps-se-muted"><?php
                            if ($is_new) {
                                esc_html_e('Not saved yet', 'gps-courses');
                            } else {
                                /* translators: %s: date and time */
                                echo esc_html(sprintf(__('Last saved %s', 'gps-courses'), date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($post->post_modified))));
                            }
                            ?></span>
                        </div>
                    </section>
                    <div class="gps-se-qr" data-gps-qr-slot></div>
                </aside>
            </div>
        </div>
        <?php
    }

    /** The program editor draws its own two columns: one WordPress column. */
    public static function seminar_screen_layout() {
        return 1;
    }

    public static function save_seminar_meta($post_id) {
        if (!isset($_POST['gps_seminar_nonce']) || !wp_verify_nonce($_POST['gps_seminar_nonce'], 'gps_seminar_meta')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!current_user_can('edit_post', $post_id)) return;

        global $wpdb;

        // Save seminar configuration
        $year = (int) ($_POST['gps_seminar_year'] ?? date('Y'));
        $capacity = (int) ($_POST['gps_seminar_capacity'] ?? 50);
        $product_id = (int) ($_POST['gps_seminar_product_id'] ?? 0);
        $status = sanitize_text_field($_POST['gps_seminar_status'] ?? 'upcoming');
        $tuition = floatval($_POST['gps_seminar_tuition'] ?? 750);

        update_post_meta($post_id, '_gps_seminar_year', $year);
        update_post_meta($post_id, '_gps_seminar_capacity', $capacity);
        update_post_meta($post_id, '_gps_seminar_product_id', $product_id);
        update_post_meta($post_id, '_gps_seminar_status', $status);
        update_post_meta($post_id, '_gps_seminar_tuition', $tuition);

        // Update product meta to link back to seminar
        if ($product_id) {
            update_post_meta($product_id, '_gps_seminar_id', $post_id);
        }

        // Save sessions
        if (isset($_POST['gps_sessions']) && is_array($_POST['gps_sessions'])) {
            foreach ($_POST['gps_sessions'] as $session_number => $session_data) {
                $session_number = (int) $session_number;
                $session_id = (int) ($session_data['id'] ?? 0);
                $date = sanitize_text_field($session_data['date'] ?? '');
                $time_start = sanitize_text_field($session_data['time_start'] ?? '18:00');
                $time_end = sanitize_text_field($session_data['time_end'] ?? '20:00');
                $topic = sanitize_text_field($session_data['topic'] ?? '');

                // Skip if no date provided
                if (empty($date)) {
                    continue;
                }

                $data = [
                    'seminar_id' => $post_id,
                    'session_number' => $session_number,
                    'session_date' => $date,
                    'session_time_start' => $time_start,
                    'session_time_end' => $time_end,
                    'topic' => $topic,
                    'capacity' => $capacity,
                    'individual_sales_enabled' => isset($session_data['individual_enabled']) ? 1 : 0,
                    'individual_price' => !empty($session_data['individual_price']) ? floatval($session_data['individual_price']) : null,
                    'individual_ce_credits' => !empty($session_data['individual_ce_credits']) ? floatval($session_data['individual_ce_credits']) : 2,
                    'individual_product_id' => !empty($session_data['individual_product_id']) ? (int)$session_data['individual_product_id'] : null,
                ];

                // Update product meta to link back to session for individual sales
                $ind_product_id = $data['individual_product_id'];
                if ($ind_product_id && $data['individual_sales_enabled']) {
                    update_post_meta($ind_product_id, '_gps_session_individual_id', $session_id ?: 0);
                    update_post_meta($ind_product_id, '_gps_seminar_session_id', $session_id ?: 0);
                }

                if ($session_id > 0) {
                    // Update existing session
                    $wpdb->update(
                        $wpdb->prefix . 'gps_seminar_sessions',
                        $data,
                        ['id' => $session_id],
                        ['%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%f', '%f', '%d'],
                        ['%d']
                    );
                } else {
                    // Insert new session
                    $wpdb->insert(
                        $wpdb->prefix . 'gps_seminar_sessions',
                        $data,
                        ['%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%f', '%f', '%d']
                    );
                }
            }
        }
    }

    /**
     * Enqueue admin styles and scripts
     */
    public static function admin_enqueue_scripts($hook) {
        $screen = get_current_screen();

        // Load general admin styles for all GPS pages
        if ($screen && (
            strpos($screen->id, 'gps') !== false ||
            in_array($screen->post_type, ['gps_event', 'gps_session', 'gps_organizer', 'gps_sponsor', 'gps_speaker', 'gps_seminar'])
        )) {
            wp_enqueue_style(
                'gps-courses-admin',
                plugin_dir_url(dirname(__FILE__)) . 'assets/css/admin.css',
                [],
                (string) filemtime(GPSC_PATH . 'assets/css/admin.css')
            );
        }

        // Only load event-specific scripts on event post type pages
        if ($screen && $screen->post_type === 'gps_event') {
            wp_enqueue_script(
                'gps-event-admin',
                plugin_dir_url(dirname(__FILE__)) . 'assets/js/event-admin.js',
                ['jquery', 'jquery-ui-tabs', 'wp-color-picker', 'media-upload', 'thickbox'],
                (string) filemtime(GPSC_PATH . 'assets/js/event-admin.js'),
                true
            );

            // Localize script with thumbnail nonce
            // For new posts, use global post ID, for existing posts use $_GET['post']
            global $post;
            $post_id = isset($_GET['post']) ? intval($_GET['post']) : (isset($post->ID) ? $post->ID : 0);

            // If still no post ID, we need to save the post first before setting thumbnail
            wp_localize_script('gps-event-admin', 'gpsEventAdmin', [
                'thumbnailNonce' => $post_id ? wp_create_nonce('gps_course_thumbnail_' . $post_id) : '',
                'postId' => $post_id,
                'layoutTitle' => __('Page layout', 'gps-courses'),
                'layoutText'  => __('The course page body is built with Elementor. The fields above feed its widgets.', 'gps-courses'),
            ]);

            wp_enqueue_style('wp-color-picker');
            wp_enqueue_style('thickbox');
            wp_enqueue_media();
        }
    }

    /**
     * Course editor: form on the left, Publish / Course image / AI Search on
     * the right, Yoast and tracking boxes under the form.
     */
    public static function event_screen_layout_columns($columns) {
        $columns['gps_event'] = 2;
        $columns['gps_seminar'] = 1;
        return $columns;
    }

    public static function event_screen_layout() {
        return 2;
    }

    /**
     * Sidebar boxes of the course editor. The Categories / Tags / Featured
     * image boxes are removed: the form sets the same things (Basic info tab,
     * Course image box), and the hidden boxes still posted their old values,
     * so a featured image changed from the form came back on Update.
     */
    public static function event_meta_boxes($post_type = '') {
        if ('gps_event' !== $post_type) {
            return;
        }
        remove_meta_box('postimagediv', 'gps_event', 'side');
        remove_meta_box('gps_event_categorydiv', 'gps_event', 'side');
        remove_meta_box('tagsdiv-gps_event_tag', 'gps_event', 'side');
        add_meta_box('gps_course_image', __('Course image', 'gps-courses'), [__CLASS__, 'render_course_image_box'], 'gps_event', 'side', 'default');
    }

    /** Yoast, revisions and tracking boxes start collapsed (until the user opens one). */
    public static function event_closed_boxes($closed) {
        if (false !== $closed) {
            return $closed;
        }
        return ['wpseo_meta', 'yoast_internal_linking', 'revisionsdiv', 'wpcode-metabox-snippets', 'pys-head-footer'];
    }

    public static function render_course_image_box($post) {
        $thumbnail_id = get_post_thumbnail_id($post->ID);
        ?>
        <div class="gps-form-field gps-course-image-box">
            <div id="gps-featured-image-container">
                <?php
                if ($thumbnail_id) {
                    echo wp_get_attachment_image($thumbnail_id, 'medium', false, ['id' => 'gps-featured-image-preview']);
                } else {
                    echo '<div id="gps-featured-image-placeholder" class="gps-image-placeholder">';
                    echo '<span class="dashicons dashicons-format-image" aria-hidden="true"></span>';
                    echo '<p>' . esc_html__('No image selected', 'gps-courses') . '</p>';
                    echo '</div>';
                }
                ?>
            </div>
            <p class="gps-course-image-actions">
                <button type="button" class="button" id="gps-set-featured-image">
                    <?php echo $thumbnail_id ? esc_html__('Change Image', 'gps-courses') : esc_html__('Set Course Image', 'gps-courses'); ?>
                </button>
                <?php if ($thumbnail_id): ?>
                <button type="button" class="button" id="gps-remove-featured-image"><?php esc_html_e('Remove Image', 'gps-courses'); ?></button>
                <?php endif; ?>
            </p>
            <p class="description"><?php esc_html_e('Recommended size: 1600 × 720 px. Shown in the course header, catalog and social shares.', 'gps-courses'); ?></p>
        </div>
        <?php
    }

    /**
     * A course form input. $locked (a course with editions): a disabled copy
     * WITHOUT a name, so the value is shown but never posted. $attrs is a
     * literal attribute string from this class.
     */
    protected static function edition_input($type, $name, $value, $locked, $attrs = '') {
        if ($locked) {
            $class = 'gps-edition-locked-input';
            if (preg_match('/class="([^"]*)"/', $attrs, $m)) {
                $class .= ' ' . $m[1];
                $attrs  = str_replace($m[0], '', $attrs);
            }
            $attrs = trim(str_replace('required', '', $attrs));
            echo '<input type="' . esc_attr($type) . '" id="' . esc_attr($name) . '" value="' . esc_attr($value) . '" disabled class="' . esc_attr($class) . '" ' . $attrs . ' />';
            return;
        }
        echo '<input type="' . esc_attr($type) . '" id="' . esc_attr($name) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" ' . $attrs . ' />';
    }

    /**
     * Custom event edit screen with tabbed interface
     */
    public static function custom_event_edit_screen($post) {
        if ($post->post_type !== 'gps_event') {
            return;
        }

        // An edition: only its own fields (dates, venue, CE, label, speakers)
        if (Editions::of($post->ID)) {
            Editions_Admin::render_child_screen($post);
            return;
        }

        // Get current values with GPS Dental Training defaults for new events
        $is_new_post = ($post->post_status === 'auto-draft');

        // A course with editions shows its current edition's dates, venue and
        // CE read-only (inputs without a name: never posted)
        // Locked only when a published edition feeds the course (drafts only: still editable)
        $locked       = !$is_new_post && Editions::is_master($post->ID) && Editions::current($post->ID) > 0;
        $editions_tab = !$is_new_post;

        $start_date = get_post_meta($post->ID, '_gps_start_date', true);
        $end_date = get_post_meta($post->ID, '_gps_end_date', true);
        $start_time = get_post_meta($post->ID, '_gps_start_time', true);
        $end_time = get_post_meta($post->ID, '_gps_end_time', true);
        $venue = get_post_meta($post->ID, '_gps_venue', true) ?: 'GPS Dental Training Center';
        $address = get_post_meta($post->ID, '_gps_address', true) ?: ($is_new_post ? '6320 Sugarloaf Parkway' : '');
        $city = get_post_meta($post->ID, '_gps_city', true) ?: ($is_new_post ? 'Duluth' : '');
        $state = get_post_meta($post->ID, '_gps_state', true) ?: ($is_new_post ? 'GA' : '');
        $zip = get_post_meta($post->ID, '_gps_zip', true) ?: ($is_new_post ? '30097' : '');
        $country = get_post_meta($post->ID, '_gps_country', true) ?: ($is_new_post ? 'USA' : '');
        $description = get_post_meta($post->ID, '_gps_description', true);
        $course_description = get_post_meta($post->ID, '_gps_course_description', true);
        $ce_credits = get_post_meta($post->ID, '_gps_ce_credits', true);
        $instructor = get_post_meta($post->ID, '_gps_instructor', true);
        $objectives = get_post_meta($post->ID, '_gps_objectives', true);

        // Get taxonomies - handle new posts and errors
        $category_id = '';
        $tag_ids = [];
        if ($post->ID) {
            $category = wp_get_post_terms($post->ID, 'gps_event_category', ['fields' => 'ids']);
            if (!is_wp_error($category) && !empty($category)) {
                $category_id = $category[0];
            }

            $tags = wp_get_post_terms($post->ID, 'gps_event_tag', ['fields' => 'ids']);
            if (!is_wp_error($tags) && !empty($tags)) {
                $tag_ids = $tags;
            }
        }

        wp_nonce_field('gps_event_meta_nonce', 'gps_event_meta_nonce');
        ?>
        <div class="gps-event-edit-container">
            <div class="gps-event-tabs-wrapper">
                <ul class="gps-event-tabs">
                    <li><a href="#gps-tab-basic"><span class="dashicons dashicons-admin-generic"></span> <?php _e('Basic Info', 'gps-courses'); ?></a></li>
                    <?php if ($editions_tab): ?>
                    <li><a href="#gps-tab-editions"><span class="dashicons dashicons-calendar-alt"></span> <?php esc_html_e('Editions', 'gps-courses'); ?> <span class="gps-tab-count"><?php echo (int) Editions_Admin::count($post->ID); ?></span></a></li>
                    <?php endif; ?>
                    <li><a href="#gps-tab-details"><span class="dashicons dashicons-info"></span> <?php _e('Details', 'gps-courses'); ?></a></li>
                    <li><a href="#gps-tab-location"><span class="dashicons dashicons-location"></span> <?php _e('Location', 'gps-courses'); ?></a></li>
                    <li><a href="#gps-tab-content"><span class="dashicons dashicons-edit"></span> <?php _e('Description', 'gps-courses'); ?></a></li>
                    <li><a href="#gps-tab-page"><span class="dashicons dashicons-layout"></span> <?php _e('Page content', 'gps-courses'); ?></a></li>
                    <li><a href="#gps-tab-qr"><span class="dashicons dashicons-share-alt2"></span> <?php _e('Promotional QR', 'gps-courses'); ?></a></li>
                    <li><a href="#gps-tab-hero"><span class="dashicons dashicons-slides"></span> <?php _e('Home hero', 'gps-courses'); ?></a></li>
                    <li><a href="#gps-tab-interest"><span class="dashicons dashicons-groups"></span> <?php _e('Interest list', 'gps-courses'); ?></a></li>
                    <li><a href="#gps-tab-audience"><span class="dashicons dashicons-megaphone"></span> <?php esc_html_e('Interested people', 'gps-courses'); ?></a></li>
                </ul>

                <!-- Basic Info Tab -->
                <div id="gps-tab-basic" class="gps-tab-content">
                    <p class="gps-tab-intro"><?php esc_html_e('Dates, times and category appear in the course header, calendar and listings. The course image is in the sidebar.', 'gps-courses'); ?></p>
                    <?php if ($locked) { echo Editions_Admin::locked_note($post->ID); } ?>

                    <div class="gps-form-grid">
                        <div class="gps-form-field gps-form-field-half">
                            <label for="gps_start_date">
                                <?php _e('Start Date', 'gps-courses'); ?> <span class="required">*</span>
                            </label>
                            <?php self::edition_input('date', 'gps_start_date', $start_date, $locked, 'required'); ?>
                        </div>

                        <div class="gps-form-field gps-form-field-half">
                            <label for="gps_end_date">
                                <?php _e('End Date', 'gps-courses'); ?> <span class="required">*</span>
                            </label>
                            <?php self::edition_input('date', 'gps_end_date', $end_date, $locked, 'required'); ?>
                        </div>

                        <div class="gps-form-field gps-form-field-half">
                            <label for="gps_start_time">
                                <?php _e('Start Time', 'gps-courses'); ?> <span class="required">*</span>
                            </label>
                            <?php self::edition_input('time', 'gps_start_time', $start_time, $locked, 'required'); ?>
                        </div>

                        <div class="gps-form-field gps-form-field-half">
                            <label for="gps_end_time">
                                <?php _e('End Time', 'gps-courses'); ?> <span class="required">*</span>
                            </label>
                            <?php self::edition_input('time', 'gps_end_time', $end_time, $locked, 'required'); ?>
                        </div>

                        <div class="gps-form-field gps-form-field-half">
                            <label for="gps_category">
                                <?php _e('Category', 'gps-courses'); ?>
                            </label>
                            <?php
                            wp_dropdown_categories([
                                'taxonomy' => 'gps_event_category',
                                'name' => 'gps_category',
                                'id' => 'gps_category',
                                'selected' => $category_id,
                                'show_option_none' => __('Select Category', 'gps-courses'),
                                'option_none_value' => '',
                                'hide_empty' => false,
                                'class' => 'widefat',
                            ]);
                            ?>
                            <p class="description">
                                <a href="#" id="gps-add-new-category" class="gps-add-new-term">
                                    <span class="dashicons dashicons-plus-alt"></span> <?php _e('Add New Category', 'gps-courses'); ?>
                                </a>
                            </p>
                            <div id="gps-new-category-form" style="display: none; margin-top: 10px; padding: 10px; background: #f9f9f9; border: 1px solid #dcdcde; border-radius: 4px;">
                                <input type="text" id="gps_new_category_name" placeholder="<?php esc_attr_e('Category Name', 'gps-courses'); ?>" class="widefat" style="margin-bottom: 8px;" />
                                <button type="button" class="button" id="gps-save-new-category">
                                    <?php _e('Add Category', 'gps-courses'); ?>
                                </button>
                                <button type="button" class="button" id="gps-cancel-new-category">
                                    <?php _e('Cancel', 'gps-courses'); ?>
                                </button>
                                <span class="spinner" style="float: none; margin: 0 0 0 10px;"></span>
                            </div>
                        </div>

                        <div class="gps-form-field gps-form-field-half">
                            <label for="gps_tags">
                                <?php _e('Tags', 'gps-courses'); ?>
                            </label>
                            <?php
                            $all_tags = get_terms([
                                'taxonomy' => 'gps_event_tag',
                                'hide_empty' => false,
                            ]);
                            ?>
                            <select name="gps_tags[]" id="gps_tags" multiple class="widefat" style="height: 100px;">
                                <?php
                                if (!empty($all_tags) && !is_wp_error($all_tags)) {
                                    foreach ($all_tags as $tag) {
                                        $selected = in_array($tag->term_id, $tag_ids) ? 'selected' : '';
                                        echo '<option value="' . esc_attr($tag->term_id) . '" ' . $selected . '>' . esc_html($tag->name) . '</option>';
                                    }
                                }
                                ?>
                            </select>
                            <p class="description">
                                <?php _e('Hold Ctrl/Cmd to select multiple tags', 'gps-courses'); ?><br>
                                <a href="#" id="gps-add-new-tag" class="gps-add-new-term">
                                    <span class="dashicons dashicons-plus-alt"></span> <?php _e('Add New Tag', 'gps-courses'); ?>
                                </a>
                            </p>
                            <div id="gps-new-tag-form" style="display: none; margin-top: 10px; padding: 10px; background: #f9f9f9; border: 1px solid #dcdcde; border-radius: 4px;">
                                <input type="text" id="gps_new_tag_name" placeholder="<?php esc_attr_e('Tag Name', 'gps-courses'); ?>" class="widefat" style="margin-bottom: 8px;" />
                                <button type="button" class="button" id="gps-save-new-tag">
                                    <?php _e('Add Tag', 'gps-courses'); ?>
                                </button>
                                <button type="button" class="button" id="gps-cancel-new-tag">
                                    <?php _e('Cancel', 'gps-courses'); ?>
                                </button>
                                <span class="spinner" style="float: none; margin: 0 0 0 10px;"></span>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if ($editions_tab): ?>
                <!-- Editions Tab -->
                <div id="gps-tab-editions" class="gps-tab-content">
                    <?php Editions_Admin::render_tab($post); ?>
                </div>
                <?php endif; ?>

                <!-- Details Tab -->
                <div id="gps-tab-details" class="gps-tab-content">
                    <div class="gps-form-field">
                        <label for="gps_ce_credits">
                            <?php _e('CE Credits', 'gps-courses'); ?>
                        </label>
                        <?php self::edition_input('number', 'gps_ce_credits', $ce_credits, $locked, 'min="0" step="0.5" class="widefat"'); ?>
                        <p class="description"><?php echo $locked ? esc_html__('Set per edition (Editions tab).', 'gps-courses') : esc_html__('Number of CE credits offered', 'gps-courses'); ?></p>
                    </div>

                    <div class="gps-form-field">
                        <label for="gps_instructor">
                            <?php _e('Instructor', 'gps-courses'); ?>
                        </label>
                        <input type="text" id="gps_instructor" name="gps_instructor"
                               value="<?php echo esc_attr($instructor); ?>" class="widefat"
                               placeholder="Carlos Castro DDS, FACP" />
                        <p class="description"><?php _e('Instructor name for certificates. Leave blank to use default.', 'gps-courses'); ?></p>
                    </div>

                    <div class="gps-form-field">
                        <label for="gps_course_description">
                            <?php _e('Course Description', 'gps-courses'); ?>
                        </label>
                        <textarea id="gps_course_description" name="gps_course_description" rows="6"
                                  class="large-text"><?php echo esc_textarea($course_description); ?></textarea>
                        <p class="description"><?php _e('Short course description (can be displayed via widget)', 'gps-courses'); ?></p>
                    </div>

                    <div class="gps-form-field">
                        <label for="gps_objectives">
                            <?php _e('Course Objectives', 'gps-courses'); ?>
                        </label>
                        <textarea id="gps_objectives" name="gps_objectives" rows="8"
                                  class="large-text"><?php echo esc_textarea($objectives); ?></textarea>
                        <p class="description"><?php _e('Enter one objective per line', 'gps-courses'); ?></p>
                    </div>
                </div>

                <!-- Location Tab -->
                <div id="gps-tab-location" class="gps-tab-content">
                    <?php if ($locked) { echo Editions_Admin::locked_note($post->ID); } ?>
                    <div class="gps-form-field">
                        <label for="gps_venue">
                            <?php _e('Venue Name', 'gps-courses'); ?>
                        </label>
                        <?php self::edition_input('text', 'gps_venue', $venue, $locked, 'class="widefat"'); ?>
                    </div>

                    <div class="gps-form-field">
                        <label for="gps_address">
                            <?php _e('Address', 'gps-courses'); ?>
                        </label>
                        <?php self::edition_input('text', 'gps_address', $address, $locked, 'class="widefat"'); ?>
                    </div>

                    <div class="gps-form-grid">
                        <div class="gps-form-field gps-form-field-half">
                            <label for="gps_city">
                                <?php _e('City', 'gps-courses'); ?>
                            </label>
                            <?php self::edition_input('text', 'gps_city', $city, $locked); ?>
                        </div>

                        <div class="gps-form-field gps-form-field-half">
                            <label for="gps_state">
                                <?php _e('State/Province', 'gps-courses'); ?>
                            </label>
                            <?php self::edition_input('text', 'gps_state', $state, $locked); ?>
                        </div>

                        <div class="gps-form-field gps-form-field-half">
                            <label for="gps_zip">
                                <?php _e('ZIP/Postal Code', 'gps-courses'); ?>
                            </label>
                            <?php self::edition_input('text', 'gps_zip', $zip, $locked); ?>
                        </div>

                        <div class="gps-form-field gps-form-field-half">
                            <label for="gps_country">
                                <?php _e('Country', 'gps-courses'); ?>
                            </label>
                            <?php self::edition_input('text', 'gps_country', $country, $locked); ?>
                        </div>
                    </div>
                </div>

                <!-- Description Tab -->
                <div id="gps-tab-content" class="gps-tab-content">
                    <div class="gps-form-field">
                        <label for="gps_description">
                            <?php _e('Event Description', 'gps-courses'); ?>
                        </label>
                        <?php
                        wp_editor($description, 'gps_description', [
                            'textarea_name' => 'gps_description',
                            'textarea_rows' => 15,
                            'media_buttons' => true,
                            'teeny' => false,
                            'tinymce' => true,
                        ]);
                        ?>
                        <p class="description"><?php _e('Full event description and details', 'gps-courses'); ?></p>
                    </div>
                </div>

                <!-- Page content Tab (GPS course page template) -->
                <div id="gps-tab-page" class="gps-tab-content">
                    <?php
                    if (class_exists('\GPSC\Course_Page')) {
                        \GPSC\Course_Page::render_event_tab($post);
                    }
                    ?>
                </div>

                <div id="gps-tab-qr" class="gps-tab-content">
                    <?php
                    if (class_exists('\\GPSC\\QR_Promotional')) {
                        \GPSC\QR_Promotional::render_event_tab($post);
                    } else {
                        echo '<p>' . esc_html__('QR module not loaded.', 'gps-courses') . '</p>';
                    }
                    ?>
                </div>

                <!-- Home hero Tab (GPS Hero Slider widget) -->
                <div id="gps-tab-hero" class="gps-tab-content">
                    <?php
                    if (class_exists('\GPSC\Hero_Slider')) {
                        \GPSC\Hero_Slider::render_event_tab($post);
                    }
                    ?>
                </div>

                <!-- Interest list Tab (course program + "next dates" list) -->
                <div id="gps-tab-interest" class="gps-tab-content">
                    <?php
                    if (class_exists('\GPSC\Interest_List')) {
                        \GPSC\Interest_List::render_event_tab($post);
                    }
                    ?>
                </div>

                <!-- Interested people Tab (course topics + announce new dates) -->
                <div id="gps-tab-audience" class="gps-tab-content">
                    <?php
                    if (class_exists('\GPSC\Audience_Announce')) {
                        \GPSC\Audience_Announce::render_event_tab($post);
                    }
                    ?>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * AJAX handler for adding a new category
     */
    public static function ajax_add_category() {
        // Verify nonce
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'gps_event_meta_nonce')) {
            wp_send_json_error('Invalid nonce');
            return;
        }

        // Check permissions
        if (!current_user_can('manage_categories')) {
            wp_send_json_error('Insufficient permissions');
            return;
        }

        // Get category name
        $name = sanitize_text_field($_POST['name'] ?? '');
        if (empty($name)) {
            wp_send_json_error('Category name is required');
            return;
        }

        // Create the category
        $result = wp_insert_term($name, 'gps_event_category');

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
            return;
        }

        // Get the term object
        $term = get_term($result['term_id'], 'gps_event_category');

        wp_send_json_success([
            'term_id' => $term->term_id,
            'name' => $term->name,
            'slug' => $term->slug,
        ]);
    }

    /**
     * AJAX handler for adding a new tag
     */
    public static function ajax_add_tag() {
        // Verify nonce
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'gps_event_meta_nonce')) {
            wp_send_json_error('Invalid nonce');
            return;
        }

        // Check permissions
        if (!current_user_can('manage_categories')) {
            wp_send_json_error('Insufficient permissions');
            return;
        }

        // Get tag name
        $name = sanitize_text_field($_POST['name'] ?? '');
        if (empty($name)) {
            wp_send_json_error('Tag name is required');
            return;
        }

        // Create the tag
        $result = wp_insert_term($name, 'gps_event_tag');

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
            return;
        }

        // Get the term object
        $term = get_term($result['term_id'], 'gps_event_tag');

        wp_send_json_success([
            'term_id' => $term->term_id,
            'name' => $term->name,
            'slug' => $term->slug,
        ]);
    }

    /**
     * AJAX handler for setting course thumbnail
     */
    public static function ajax_set_course_thumbnail() {
        try {
            // Verify nonce
            $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
            $nonce = isset($_POST['nonce']) ? $_POST['nonce'] : '';

            if (!$post_id || !wp_verify_nonce($nonce, 'gps_course_thumbnail_' . $post_id)) {
                wp_send_json_error('Invalid security token');
                return;
            }

            // Check permissions
            if (!current_user_can('edit_post', $post_id)) {
                wp_send_json_error('You do not have permission to edit this course');
                return;
            }

            // Get thumbnail ID
            $thumbnail_id = isset($_POST['thumbnail_id']) ? intval($_POST['thumbnail_id']) : 0;
            if (!$thumbnail_id) {
                wp_send_json_error('No image selected');
                return;
            }

            // Verify the attachment exists
            if (!wp_attachment_is_image($thumbnail_id)) {
                wp_send_json_error('Invalid image');
                return;
            }

            // Set the thumbnail
            $result = set_post_thumbnail($post_id, $thumbnail_id);

            if ($result) {
                wp_send_json_success([
                    'message' => 'Course image set successfully',
                    'thumbnail_id' => $thumbnail_id
                ]);
            } else {
                wp_send_json_error('Failed to set course image');
            }
        } catch (Exception $e) {
            error_log('GPS Courses - Set Thumbnail Error: ' . $e->getMessage());
            wp_send_json_error('An unexpected error occurred: ' . $e->getMessage());
        }
    }

    /**
     * AJAX handler for removing course thumbnail
     */
    public static function ajax_remove_course_thumbnail() {
        try {
            // Verify nonce
            $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
            $nonce = isset($_POST['nonce']) ? $_POST['nonce'] : '';

            if (!$post_id || !wp_verify_nonce($nonce, 'gps_course_thumbnail_' . $post_id)) {
                wp_send_json_error('Invalid security token');
                return;
            }

            // Check permissions
            if (!current_user_can('edit_post', $post_id)) {
                wp_send_json_error('You do not have permission to edit this course');
                return;
            }

            // Remove the thumbnail
            $result = delete_post_thumbnail($post_id);

            if ($result) {
                wp_send_json_success([
                    'message' => 'Course image removed successfully'
                ]);
            } else {
                wp_send_json_error('Failed to remove course image');
            }
        } catch (Exception $e) {
            error_log('GPS Courses - Remove Thumbnail Error: ' . $e->getMessage());
            wp_send_json_error('An unexpected error occurred: ' . $e->getMessage());
        }
    }

    /**
     * One-time migration from old meta keys to new standardized keys
     */
    public static function migrate_old_meta_keys() {
        // Check if migration already completed
        if (get_option('gps_date_meta_migrated')) {
            return;
        }

        // Get all event posts
        $events = get_posts([
            'post_type' => 'gps_event',
            'posts_per_page' => -1,
            'post_status' => 'any',
        ]);

        foreach ($events as $event) {
            // Migrate start date
            $old_start = get_post_meta($event->ID, '_gps_date_start', true);
            if (!empty($old_start) && empty(get_post_meta($event->ID, '_gps_start_date', true))) {
                update_post_meta($event->ID, '_gps_start_date', $old_start);
            }

            // Migrate end date
            $old_end = get_post_meta($event->ID, '_gps_date_end', true);
            if (!empty($old_end) && empty(get_post_meta($event->ID, '_gps_end_date', true))) {
                update_post_meta($event->ID, '_gps_end_date', $old_end);
            }
        }

        // Mark migration as complete
        update_option('gps_date_meta_migrated', true);
    }

    /**
     * Clear all calendar transient caches
     * Called when events are saved, updated, or deleted
     */
    public static function clear_calendar_cache($post_id = 0) {
        global $wpdb;

        // Delete all calendar transients
        $wpdb->query(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE '_transient_gps_calendar_%'
             OR option_name LIKE '_transient_timeout_gps_calendar_%'"
        );

        // Clear object cache if using persistent caching
        if (function_exists('wp_cache_flush_group')) {
            wp_cache_flush_group('gps_calendar');
        }
    }

    /**
     * Disable block editor for GPS post types that use classic editor
     */
    public static function disable_block_editor($use_block_editor, $post_type) {
        // Force classic editor for GPS post types
        if (in_array($post_type, ['gps_event', 'gps_seminar', 'gps_speaker', 'gps_sponsor', 'gps_ticket', 'gps_schedule'], true)) {
            return false;
        }
        return $use_block_editor;
    }
}
