<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Certificate Settings Management
 * Handles certificate customization options
 */
class Certificate_Settings {

    /**
     * Initialize the class
     */
    public static function init() {
        add_action('admin_menu', [__CLASS__, 'add_settings_page']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_scripts']);
    }

    /**
     * Add settings page to admin menu
     */
    public static function add_settings_page() {
        add_submenu_page(
            'gps-dashboard',
            __('Certificate Design', 'gps-courses'),
            __('Certificate Settings', 'gps-courses'),
            'manage_options',
            'gps-certificate-settings',
            [__CLASS__, 'render_settings_page']
        );
    }

    /**
     * Register settings
     */
    public static function register_settings() {
        // Register regular course certificate settings
        register_setting('gps_certificate_settings', 'gps_certificate_settings', [
            'sanitize_callback' => [__CLASS__, 'sanitize_settings'],
        ]);

        // Register seminar certificate settings
        register_setting('gps_seminar_certificate_settings', 'gps_seminar_certificate_settings', [
            'sanitize_callback' => [__CLASS__, 'sanitize_settings'],
        ]);

        // Design Section
        add_settings_section(
            'gps_cert_design',
            __('Certificate Design', 'gps-courses'),
            [__CLASS__, 'design_section_callback'],
            'gps-certificate-settings'
        );

        // Logo
        add_settings_field(
            'logo',
            __('Certificate Logo', 'gps-courses'),
            [__CLASS__, 'logo_field_callback'],
            'gps-certificate-settings',
            'gps_cert_design'
        );

        // Header Section
        add_settings_section(
            'gps_cert_header',
            __('Header Settings', 'gps-courses'),
            [__CLASS__, 'header_section_callback'],
            'gps-certificate-settings'
        );

        // Header Title
        add_settings_field(
            'header_title',
            __('Header Title', 'gps-courses'),
            [__CLASS__, 'text_field_callback'],
            'gps-certificate-settings',
            'gps_cert_header',
            ['id' => 'header_title', 'default' => 'GPS DENTAL']
        );

        // Header Subtitle
        add_settings_field(
            'header_subtitle',
            __('Header Subtitle', 'gps-courses'),
            [__CLASS__, 'text_field_callback'],
            'gps-certificate-settings',
            'gps_cert_header',
            ['id' => 'header_subtitle', 'default' => 'TRAINING']
        );

        // Header Background Color
        add_settings_field(
            'header_bg_color',
            __('Header Background Color', 'gps-courses'),
            [__CLASS__, 'color_field_callback'],
            'gps-certificate-settings',
            'gps_cert_header',
            ['id' => 'header_bg_color', 'default' => '#193463']
        );

        // Header Text Color
        add_settings_field(
            'header_text_color',
            __('Header Text Color', 'gps-courses'),
            [__CLASS__, 'color_field_callback'],
            'gps-certificate-settings',
            'gps_cert_header',
            ['id' => 'header_text_color', 'default' => '#FFFFFF']
        );

        // Certificate Title Section
        add_settings_section(
            'gps_cert_title',
            __('Certificate Title Settings', 'gps-courses'),
            [__CLASS__, 'title_section_callback'],
            'gps-certificate-settings'
        );

        // Main Title
        add_settings_field(
            'main_title',
            __('Main Title', 'gps-courses'),
            [__CLASS__, 'text_field_callback'],
            'gps-certificate-settings',
            'gps_cert_title',
            ['id' => 'main_title', 'default' => 'CERTIFICATE']
        );

        // Subtitle
        add_settings_field(
            'main_subtitle',
            __('Subtitle', 'gps-courses'),
            [__CLASS__, 'text_field_callback'],
            'gps-certificate-settings',
            'gps_cert_title',
            ['id' => 'main_subtitle', 'default' => 'OF COMPLETION']
        );

        // Description Text
        add_settings_field(
            'description_text',
            __('Description Text', 'gps-courses'),
            [__CLASS__, 'textarea_field_callback'],
            'gps-certificate-settings',
            'gps_cert_title',
            ['id' => 'description_text', 'default' => 'This letter certified the person below participated in the following course by GPS Dental Training.']
        );

        // Content Section
        add_settings_section(
            'gps_cert_content',
            __('Content Settings', 'gps-courses'),
            [__CLASS__, 'content_section_callback'],
            'gps-certificate-settings'
        );

        // Program Provider Text
        add_settings_field(
            'program_provider',
            __('Program Provider Text', 'gps-courses'),
            [__CLASS__, 'text_field_callback'],
            'gps-certificate-settings',
            'gps_cert_content',
            ['id' => 'program_provider', 'default' => 'Program Provider: GPS Dental Training']
        );

        // Course Title Label
        add_settings_field(
            'course_title_label',
            __('Course Title Label', 'gps-courses'),
            [__CLASS__, 'text_field_callback'],
            'gps-certificate-settings',
            'gps_cert_content',
            ['id' => 'course_title_label', 'default' => 'Course Title']
        );

        // Certificate Code Label
        add_settings_field(
            'code_label',
            __('Certificate Code Label', 'gps-courses'),
            [__CLASS__, 'text_field_callback'],
            'gps-certificate-settings',
            'gps_cert_content',
            ['id' => 'code_label', 'default' => 'CODE']
        );

        // Code Background Color
        add_settings_field(
            'code_bg_color',
            __('Code Background Color', 'gps-courses'),
            [__CLASS__, 'color_field_callback'],
            'gps-certificate-settings',
            'gps_cert_content',
            ['id' => 'code_bg_color', 'default' => '#BC9D67']
        );

        // Colors Section
        add_settings_section(
            'gps_cert_colors',
            __('Color Settings', 'gps-courses'),
            [__CLASS__, 'colors_section_callback'],
            'gps-certificate-settings'
        );

        // Primary Color (Dark Blue)
        add_settings_field(
            'primary_color',
            __('Primary Color (Titles)', 'gps-courses'),
            [__CLASS__, 'color_field_callback'],
            'gps-certificate-settings',
            'gps_cert_colors',
            ['id' => 'primary_color', 'default' => '#193463']
        );

        // Secondary Color (Gold)
        add_settings_field(
            'secondary_color',
            __('Secondary Color (Accents)', 'gps-courses'),
            [__CLASS__, 'color_field_callback'],
            'gps-certificate-settings',
            'gps_cert_colors',
            ['id' => 'secondary_color', 'default' => '#BC9D67']
        );

        // Date Color
        add_settings_field(
            'date_color',
            __('Date Color', 'gps-courses'),
            [__CLASS__, 'color_field_callback'],
            'gps-certificate-settings',
            'gps_cert_colors',
            ['id' => 'date_color', 'default' => '#3498db']
        );

        // Footer Section
        add_settings_section(
            'gps_cert_footer',
            __('Footer Settings', 'gps-courses'),
            [__CLASS__, 'footer_section_callback'],
            'gps-certificate-settings'
        );

        // Instructor Label
        add_settings_field(
            'instructor_label',
            __('Instructor Label', 'gps-courses'),
            [__CLASS__, 'text_field_callback'],
            'gps-certificate-settings',
            'gps_cert_footer',
            ['id' => 'instructor_label', 'default' => 'Instructor Name:']
        );

        // Course Method Label
        add_settings_field(
            'course_method_label',
            __('Course Method Label', 'gps-courses'),
            [__CLASS__, 'text_field_callback'],
            'gps-certificate-settings',
            'gps_cert_footer',
            ['id' => 'course_method_label', 'default' => 'Course Method:']
        );

        // Course Method Default
        add_settings_field(
            'course_method_default',
            __('Default Course Method', 'gps-courses'),
            [__CLASS__, 'text_field_callback'],
            'gps-certificate-settings',
            'gps_cert_footer',
            ['id' => 'course_method_default', 'default' => 'In Person']
        );

        // Location Label
        add_settings_field(
            'location_label',
            __('Location Label', 'gps-courses'),
            [__CLASS__, 'text_field_callback'],
            'gps-certificate-settings',
            'gps_cert_footer',
            ['id' => 'location_label', 'default' => 'Course Location:']
        );

        // Instructor Signature
        add_settings_field(
            'signature_image',
            __('Instructor Signature', 'gps-courses'),
            [__CLASS__, 'logo_field_callback'],
            'gps-certificate-settings',
            'gps_cert_footer',
            ['id' => 'signature_image', 'description' => __('Upload instructor signature (PNG with transparent background recommended)', 'gps-courses')]
        );

        // Font Sizes Section
        add_settings_section(
            'gps_cert_font_sizes',
            __('Font Size Settings', 'gps-courses'),
            [__CLASS__, 'font_sizes_section_callback'],
            'gps-certificate-settings'
        );

        // Header Title Font Size
        add_settings_field(
            'header_title_size',
            __('Header Title Font Size', 'gps-courses'),
            [__CLASS__, 'number_field_callback'],
            'gps-certificate-settings',
            'gps_cert_font_sizes',
            ['id' => 'header_title_size', 'default' => 20, 'min' => 8, 'max' => 40]
        );

        // Header Subtitle Font Size
        add_settings_field(
            'header_subtitle_size',
            __('Header Subtitle Font Size', 'gps-courses'),
            [__CLASS__, 'number_field_callback'],
            'gps-certificate-settings',
            'gps_cert_font_sizes',
            ['id' => 'header_subtitle_size', 'default' => 14, 'min' => 8, 'max' => 24]
        );

        // Main Title Font Size
        add_settings_field(
            'main_title_size',
            __('Main Title Font Size', 'gps-courses'),
            [__CLASS__, 'number_field_callback'],
            'gps-certificate-settings',
            'gps_cert_font_sizes',
            ['id' => 'main_title_size', 'default' => 32, 'min' => 16, 'max' => 48]
        );

        // Subtitle Font Size
        add_settings_field(
            'main_subtitle_size',
            __('Subtitle Font Size', 'gps-courses'),
            [__CLASS__, 'number_field_callback'],
            'gps-certificate-settings',
            'gps_cert_font_sizes',
            ['id' => 'main_subtitle_size', 'default' => 14, 'min' => 8, 'max' => 24]
        );

        // Attendee Name Font Size
        add_settings_field(
            'attendee_name_size',
            __('Attendee Name Font Size', 'gps-courses'),
            [__CLASS__, 'number_field_callback'],
            'gps-certificate-settings',
            'gps_cert_font_sizes',
            ['id' => 'attendee_name_size', 'default' => 24, 'min' => 12, 'max' => 36]
        );

        // Event Title Font Size
        add_settings_field(
            'event_title_size',
            __('Event Title Font Size', 'gps-courses'),
            [__CLASS__, 'number_field_callback'],
            'gps-certificate-settings',
            'gps_cert_font_sizes',
            ['id' => 'event_title_size', 'default' => 16, 'min' => 10, 'max' => 28]
        );

        // Description Font Size
        add_settings_field(
            'description_size',
            __('Description Font Size', 'gps-courses'),
            [__CLASS__, 'number_field_callback'],
            'gps-certificate-settings',
            'gps_cert_font_sizes',
            ['id' => 'description_size', 'default' => 10, 'min' => 6, 'max' => 16]
        );

        // Date Font Size
        add_settings_field(
            'date_size',
            __('Date Font Size', 'gps-courses'),
            [__CLASS__, 'number_field_callback'],
            'gps-certificate-settings',
            'gps_cert_font_sizes',
            ['id' => 'date_size', 'default' => 11, 'min' => 7, 'max' => 18]
        );

        // Footer Font Size
        add_settings_field(
            'footer_size',
            __('Footer Info Font Size', 'gps-courses'),
            [__CLASS__, 'number_field_callback'],
            'gps-certificate-settings',
            'gps_cert_font_sizes',
            ['id' => 'footer_size', 'default' => 9, 'min' => 6, 'max' => 14]
        );

        // PACE Font Size
        add_settings_field(
            'pace_text_size',
            __('PACE Text Font Size', 'gps-courses'),
            [__CLASS__, 'number_field_callback'],
            'gps-certificate-settings',
            'gps_cert_font_sizes',
            ['id' => 'pace_text_size', 'default' => 6.5, 'min' => 4, 'max' => 12, 'step' => 0.5]
        );

        // PACE Section
        add_settings_section(
            'gps_cert_pace',
            __('PACE Accreditation Settings', 'gps-courses'),
            [__CLASS__, 'pace_section_callback'],
            'gps-certificate-settings'
        );

        // PACE Logo
        add_settings_field(
            'pace_logo',
            __('PACE Logo', 'gps-courses'),
            [__CLASS__, 'logo_field_callback'],
            'gps-certificate-settings',
            'gps_cert_pace',
            ['id' => 'pace_logo']
        );

        // PACE Text
        add_settings_field(
            'pace_text',
            __('PACE Accreditation Text', 'gps-courses'),
            [__CLASS__, 'textarea_field_callback'],
            'gps-certificate-settings',
            'gps_cert_pace',
            [
                'id' => 'pace_text',
                'default' => "GPS Dental Training LLC.\nNationally Approved PACE Program\nProvider for FAGD/MAGD credit.\nApproval does not imply acceptance by any\nregulatory authority or AGD endorsement.\n1/1/2024 to 12/31/2025.\nProvider ID# 421027."
            ]
        );

        // Show PACE Section
        add_settings_field(
            'show_pace',
            __('Show PACE Section', 'gps-courses'),
            [__CLASS__, 'checkbox_field_callback'],
            'gps-certificate-settings',
            'gps_cert_pace',
            ['id' => 'show_pace', 'default' => true]
        );

        // Advanced Section
        add_settings_section(
            'gps_cert_advanced',
            __('Advanced Settings', 'gps-courses'),
            [__CLASS__, 'advanced_section_callback'],
            'gps-certificate-settings'
        );

        // Enable QR Code
        add_settings_field(
            'enable_qr_code',
            __('Enable QR Code', 'gps-courses'),
            [__CLASS__, 'checkbox_field_callback'],
            'gps-certificate-settings',
            'gps_cert_advanced',
            ['id' => 'enable_qr_code', 'default' => true, 'description' => __('Display validation QR code on certificate', 'gps-courses')]
        );

        // QR Code Position
        add_settings_field(
            'qr_code_position',
            __('QR Code Position', 'gps-courses'),
            [__CLASS__, 'select_field_callback'],
            'gps-certificate-settings',
            'gps_cert_advanced',
            [
                'id' => 'qr_code_position',
                'default' => 'bottom-right',
                'options' => [
                    'bottom-right' => __('Bottom Right', 'gps-courses'),
                    'bottom-left' => __('Bottom Left', 'gps-courses'),
                ]
            ]
        );

        // ============================================
        // SEMINAR CERTIFICATE SETTINGS
        // ============================================

        // Seminar Design Section
        add_settings_section(
            'gps_sem_cert_design',
            __('Certificate Design', 'gps-courses'),
            [__CLASS__, 'design_section_callback'],
            'gps-seminar-certificate-settings'
        );

        add_settings_field(
            'logo',
            __('Certificate Logo', 'gps-courses'),
            [__CLASS__, 'logo_field_callback'],
            'gps-seminar-certificate-settings',
            'gps_sem_cert_design',
            ['settings_group' => 'seminar']
        );

        // Seminar Header Section
        add_settings_section(
            'gps_sem_cert_header',
            __('Header Settings', 'gps-courses'),
            [__CLASS__, 'header_section_callback'],
            'gps-seminar-certificate-settings'
        );

        add_settings_field('header_title', __('Header Title', 'gps-courses'), [__CLASS__, 'text_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_header', ['id' => 'header_title', 'default' => 'GPS DENTAL', 'settings_group' => 'seminar']);
        add_settings_field('header_subtitle', __('Header Subtitle', 'gps-courses'), [__CLASS__, 'text_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_header', ['id' => 'header_subtitle', 'default' => 'TRAINING', 'settings_group' => 'seminar']);
        add_settings_field('header_bg_color', __('Header Background Color', 'gps-courses'), [__CLASS__, 'color_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_header', ['id' => 'header_bg_color', 'default' => '#193463', 'settings_group' => 'seminar']);
        add_settings_field('header_text_color', __('Header Text Color', 'gps-courses'), [__CLASS__, 'color_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_header', ['id' => 'header_text_color', 'default' => '#FFFFFF', 'settings_group' => 'seminar']);

        // Seminar Title Section
        add_settings_section(
            'gps_sem_cert_title',
            __('Certificate Title Settings', 'gps-courses'),
            [__CLASS__, 'title_section_callback'],
            'gps-seminar-certificate-settings'
        );

        add_settings_field('main_title', __('Main Title', 'gps-courses'), [__CLASS__, 'text_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_title', ['id' => 'main_title', 'default' => 'CERTIFICATE', 'settings_group' => 'seminar']);
        add_settings_field('main_subtitle', __('Subtitle', 'gps-courses'), [__CLASS__, 'text_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_title', ['id' => 'main_subtitle', 'default' => 'OF COMPLETION', 'settings_group' => 'seminar']);
        add_settings_field('description_text', __('Description Text', 'gps-courses'), [__CLASS__, 'textarea_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_title', ['id' => 'description_text', 'default' => 'This letter certifies that the person below has successfully completed the GPS Monthly Seminars continuing education program.', 'settings_group' => 'seminar']);

        // Seminar Content Section
        add_settings_section(
            'gps_sem_cert_content',
            __('Content Settings', 'gps-courses'),
            [__CLASS__, 'content_section_callback'],
            'gps-seminar-certificate-settings'
        );

        add_settings_field('program_provider', __('Program Provider Text', 'gps-courses'), [__CLASS__, 'text_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_content', ['id' => 'program_provider', 'default' => 'Program Provider: GPS Dental Training', 'settings_group' => 'seminar']);
        add_settings_field('code_label', __('Certificate Code Label', 'gps-courses'), [__CLASS__, 'text_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_content', ['id' => 'code_label', 'default' => 'CODE', 'settings_group' => 'seminar']);
        add_settings_field('code_bg_color', __('Code Background Color', 'gps-courses'), [__CLASS__, 'color_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_content', ['id' => 'code_bg_color', 'default' => '#BC9D67', 'settings_group' => 'seminar']);

        // Seminar Colors Section
        add_settings_section(
            'gps_sem_cert_colors',
            __('Color Settings', 'gps-courses'),
            [__CLASS__, 'colors_section_callback'],
            'gps-seminar-certificate-settings'
        );

        add_settings_field('primary_color', __('Primary Color (Titles)', 'gps-courses'), [__CLASS__, 'color_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_colors', ['id' => 'primary_color', 'default' => '#193463', 'settings_group' => 'seminar']);
        add_settings_field('secondary_color', __('Secondary Color (Accents)', 'gps-courses'), [__CLASS__, 'color_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_colors', ['id' => 'secondary_color', 'default' => '#BC9D67', 'settings_group' => 'seminar']);
        add_settings_field('date_color', __('Date Color', 'gps-courses'), [__CLASS__, 'color_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_colors', ['id' => 'date_color', 'default' => '#3498db', 'settings_group' => 'seminar']);

        // Seminar Footer Section
        add_settings_section(
            'gps_sem_cert_footer',
            __('Footer Settings', 'gps-courses'),
            [__CLASS__, 'footer_section_callback'],
            'gps-seminar-certificate-settings'
        );

        add_settings_field('instructor_label', __('Instructor Label', 'gps-courses'), [__CLASS__, 'text_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_footer', ['id' => 'instructor_label', 'default' => 'Instructor Name:', 'settings_group' => 'seminar']);
        add_settings_field('signature_image', __('Instructor Signature', 'gps-courses'), [__CLASS__, 'logo_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_footer', ['id' => 'signature_image', 'description' => __('Upload instructor signature (PNG with transparent background recommended)', 'gps-courses'), 'settings_group' => 'seminar']);

        // Seminar Font Sizes Section
        add_settings_section(
            'gps_sem_cert_font_sizes',
            __('Font Size Settings', 'gps-courses'),
            [__CLASS__, 'font_sizes_section_callback'],
            'gps-seminar-certificate-settings'
        );

        add_settings_field('header_title_size', __('Header Title Font Size', 'gps-courses'), [__CLASS__, 'number_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_font_sizes', ['id' => 'header_title_size', 'default' => 20, 'min' => 8, 'max' => 40, 'settings_group' => 'seminar']);
        add_settings_field('header_subtitle_size', __('Header Subtitle Font Size', 'gps-courses'), [__CLASS__, 'number_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_font_sizes', ['id' => 'header_subtitle_size', 'default' => 14, 'min' => 8, 'max' => 24, 'settings_group' => 'seminar']);
        add_settings_field('main_title_size', __('Main Title Font Size', 'gps-courses'), [__CLASS__, 'number_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_font_sizes', ['id' => 'main_title_size', 'default' => 32, 'min' => 16, 'max' => 48, 'settings_group' => 'seminar']);
        add_settings_field('main_subtitle_size', __('Subtitle Font Size', 'gps-courses'), [__CLASS__, 'number_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_font_sizes', ['id' => 'main_subtitle_size', 'default' => 14, 'min' => 8, 'max' => 24, 'settings_group' => 'seminar']);
        add_settings_field('attendee_name_size', __('Attendee Name Font Size', 'gps-courses'), [__CLASS__, 'number_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_font_sizes', ['id' => 'attendee_name_size', 'default' => 24, 'min' => 12, 'max' => 36, 'settings_group' => 'seminar']);
        add_settings_field('description_size', __('Description Font Size', 'gps-courses'), [__CLASS__, 'number_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_font_sizes', ['id' => 'description_size', 'default' => 10, 'min' => 6, 'max' => 16, 'settings_group' => 'seminar']);
        add_settings_field('date_size', __('Date Font Size', 'gps-courses'), [__CLASS__, 'number_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_font_sizes', ['id' => 'date_size', 'default' => 11, 'min' => 7, 'max' => 18, 'settings_group' => 'seminar']);
        add_settings_field('footer_size', __('Footer Info Font Size', 'gps-courses'), [__CLASS__, 'number_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_font_sizes', ['id' => 'footer_size', 'default' => 9, 'min' => 6, 'max' => 14, 'settings_group' => 'seminar']);
        add_settings_field('pace_text_size', __('PACE Text Font Size', 'gps-courses'), [__CLASS__, 'number_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_font_sizes', ['id' => 'pace_text_size', 'default' => 6.5, 'min' => 4, 'max' => 12, 'step' => 0.5, 'settings_group' => 'seminar']);

        // Seminar PACE Section
        add_settings_section(
            'gps_sem_cert_pace',
            __('PACE Accreditation Settings', 'gps-courses'),
            [__CLASS__, 'pace_section_callback'],
            'gps-seminar-certificate-settings'
        );

        add_settings_field('pace_logo', __('PACE Logo', 'gps-courses'), [__CLASS__, 'logo_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_pace', ['id' => 'pace_logo', 'settings_group' => 'seminar']);
        add_settings_field('pace_text', __('PACE Accreditation Text', 'gps-courses'), [__CLASS__, 'textarea_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_pace', ['id' => 'pace_text', 'default' => "GPS Dental Training LLC.\nNationally Approved PACE Program\nProvider for FAGD/MAGD credit.\nApproval does not imply acceptance by any\nregulatory authority or AGD endorsement.\n1/1/2024 to 12/31/2025.\nProvider ID# 421027.", 'settings_group' => 'seminar']);
        add_settings_field('show_pace', __('Show PACE Section', 'gps-courses'), [__CLASS__, 'checkbox_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_pace', ['id' => 'show_pace', 'default' => true, 'settings_group' => 'seminar']);

        // Seminar Advanced Section
        add_settings_section(
            'gps_sem_cert_advanced',
            __('Advanced Settings', 'gps-courses'),
            [__CLASS__, 'advanced_section_callback'],
            'gps-seminar-certificate-settings'
        );

        add_settings_field('enable_qr_code', __('Enable QR Code', 'gps-courses'), [__CLASS__, 'checkbox_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_advanced', ['id' => 'enable_qr_code', 'default' => true, 'description' => __('Display validation QR code on certificate', 'gps-courses'), 'settings_group' => 'seminar']);
        add_settings_field('qr_code_position', __('QR Code Position', 'gps-courses'), [__CLASS__, 'select_field_callback'], 'gps-seminar-certificate-settings', 'gps_sem_cert_advanced', ['id' => 'qr_code_position', 'default' => 'bottom-right', 'options' => ['bottom-right' => __('Bottom Right', 'gps-courses'), 'bottom-left' => __('Bottom Left', 'gps-courses')], 'settings_group' => 'seminar']);
    }

    /**
     * Sanitize settings
     */
    public static function sanitize_settings($input) {
        $sanitized = [];

        // Text fields
        $text_fields = [
            'header_title', 'header_subtitle', 'main_title', 'main_subtitle',
            'program_provider', 'course_title_label', 'code_label',
            'instructor_label', 'course_method_label', 'course_method_default',
            'location_label', 'qr_code_position'
        ];

        foreach ($text_fields as $field) {
            if (isset($input[$field])) {
                $sanitized[$field] = sanitize_text_field($input[$field]);
            }
        }

        // Textarea fields
        $textarea_fields = ['description_text', 'pace_text'];
        foreach ($textarea_fields as $field) {
            if (isset($input[$field])) {
                $sanitized[$field] = sanitize_textarea_field($input[$field]);
            }
        }

        // Color fields
        $color_fields = [
            'header_bg_color', 'header_text_color', 'code_bg_color',
            'primary_color', 'secondary_color', 'date_color'
        ];

        foreach ($color_fields as $field) {
            if (isset($input[$field])) {
                $sanitized[$field] = sanitize_hex_color($input[$field]);
            }
        }

        // Number fields (font sizes)
        $number_fields = [
            'header_title_size', 'header_subtitle_size', 'main_title_size', 'main_subtitle_size',
            'attendee_name_size', 'event_title_size', 'description_size', 'date_size',
            'footer_size', 'pace_text_size'
        ];

        foreach ($number_fields as $field) {
            if (isset($input[$field])) {
                $sanitized[$field] = floatval($input[$field]);
            }
        }

        // URLs (logos and signature)
        if (isset($input['logo'])) {
            $sanitized['logo'] = esc_url_raw($input['logo']);
        }
        if (isset($input['pace_logo'])) {
            $sanitized['pace_logo'] = esc_url_raw($input['pace_logo']);
        }
        if (isset($input['signature_image'])) {
            $sanitized['signature_image'] = esc_url_raw($input['signature_image']);
        }

        // Checkboxes
        $sanitized['show_pace'] = isset($input['show_pace']) ? true : false;
        $sanitized['enable_qr_code'] = isset($input['enable_qr_code']) ? true : false;

        return $sanitized;
    }

    /**
     * Get a setting value for seminar certificates
     */
    public static function get_seminar($key, $default = '') {
        $settings = get_option('gps_seminar_certificate_settings', []);

        // Default values for seminar certificates
        $defaults = [
            'header_title' => 'GPS DENTAL',
            'header_subtitle' => 'TRAINING',
            'header_bg_color' => '#193463',
            'header_text_color' => '#FFFFFF',
            'main_title' => 'CERTIFICATE',
            'main_subtitle' => 'OF COMPLETION',
            'description_text' => 'This letter certifies that the person below has successfully completed the GPS Monthly Seminars continuing education program.',
            'program_provider' => 'Program Provider: GPS Dental Training',
            'code_label' => 'CODE',
            'code_bg_color' => '#BC9D67',
            'primary_color' => '#193463',
            'secondary_color' => '#BC9D67',
            'date_color' => '#3498db',
            'instructor_label' => 'Instructor Name:',
            'pace_text' => "GPS Dental Training LLC.\nNationally Approved PACE Program\nProvider for FAGD/MAGD credit.\nApproval does not imply acceptance by any\nregulatory authority or AGD endorsement.\n1/1/2024 to 12/31/2025.\nProvider ID# 421027.",
            'show_pace' => true,
            'logo' => '',
            'pace_logo' => '',
            'signature_image' => '',
            // Font sizes
            'header_title_size' => 20,
            'header_subtitle_size' => 14,
            'main_title_size' => 32,
            'main_subtitle_size' => 14,
            'attendee_name_size' => 24,
            'description_size' => 10,
            'date_size' => 11,
            'footer_size' => 9,
            'pace_text_size' => 6.5,
            // Advanced
            'enable_qr_code' => true,
            'qr_code_position' => 'bottom-right',
        ];

        if (isset($settings[$key])) {
            return $settings[$key];
        }

        return isset($defaults[$key]) ? $defaults[$key] : $default;
    }

    /**
     * Get a setting value (for regular course certificates)
     */
    public static function get($key, $default = '') {
        $settings = get_option('gps_certificate_settings', []);

        // Default values
        $defaults = [
            'header_title' => 'GPS DENTAL',
            'header_subtitle' => 'TRAINING',
            'header_bg_color' => '#193463',
            'header_text_color' => '#FFFFFF',
            'main_title' => 'CERTIFICATE',
            'main_subtitle' => 'OF COMPLETION',
            'description_text' => 'This letter certified the person below participated in the following course by GPS Dental Training.',
            'program_provider' => 'Program Provider: GPS Dental Training',
            'course_title_label' => 'Course Title',
            'code_label' => 'CODE',
            'code_bg_color' => '#BC9D67',
            'primary_color' => '#193463',
            'secondary_color' => '#BC9D67',
            'date_color' => '#3498db',
            'instructor_label' => 'Instructor Name:',
            'course_method_label' => 'Course Method:',
            'course_method_default' => 'In Person',
            'location_label' => 'Course Location:',
            'pace_text' => "GPS Dental Training LLC.\nNationally Approved PACE Program\nProvider for FAGD/MAGD credit.\nApproval does not imply acceptance by any\nregulatory authority or AGD endorsement.\n1/1/2024 to 12/31/2025.\nProvider ID# 421027.",
            'show_pace' => true,
            'logo' => '',
            'pace_logo' => '',
            'signature_image' => '',
            // Font sizes
            'header_title_size' => 20,
            'header_subtitle_size' => 14,
            'main_title_size' => 32,
            'main_subtitle_size' => 14,
            'attendee_name_size' => 24,
            'event_title_size' => 16,
            'description_size' => 10,
            'date_size' => 11,
            'footer_size' => 9,
            'pace_text_size' => 6.5,
            // Advanced
            'enable_qr_code' => true,
            'qr_code_position' => 'bottom-right',
        ];

        if (isset($settings[$key])) {
            return $settings[$key];
        }

        return isset($defaults[$key]) ? $defaults[$key] : $default;
    }

    /**
     * Admin page slug.
     */
    const PAGE = 'gps-certificate-settings';

    /** Fields placed on the screen while rendering (see render_leftovers()). */
    protected static $placed = [];

    /**
     * Whether the current admin screen is Certificates › Design.
     */
    protected static function is_screen($hook) {
        return 'gps-courses_page_' . self::PAGE === $hook
            || (is_admin() && isset($_GET['page']) && self::PAGE === $_GET['page']);
    }

    /**
     * Enqueue scripts
     */
    public static function enqueue_scripts($hook) {
        if (!self::is_screen($hook)) {
            return;
        }

        wp_enqueue_media();
        wp_enqueue_style('wp-color-picker');
        wp_enqueue_script('wp-color-picker');

        // Same visual line as GPS Courses › Settings (cards, fields, buttons)
        $set_css = GPSC_PATH . 'assets/css/admin-settings.css';
        $css     = GPSC_PATH . 'assets/css/admin-certificate-design.css';
        $js      = GPSC_PATH . 'assets/js/admin-certificate-design.js';
        wp_enqueue_style('gps-settings-font', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap', [], null);
        wp_enqueue_style('gps-settings', GPSC_URL . 'assets/css/admin-settings.css', ['gps-settings-font'], file_exists($set_css) ? (string) filemtime($set_css) : GPSC_VERSION);
        wp_enqueue_style('gps-certificate-design', GPSC_URL . 'assets/css/admin-certificate-design.css', ['gps-settings', 'wp-color-picker'], file_exists($css) ? (string) filemtime($css) : GPSC_VERSION);
        wp_enqueue_script('gps-certificate-design', GPSC_URL . 'assets/js/admin-certificate-design.js', ['jquery', 'wp-color-picker'], file_exists($js) ? (string) filemtime($js) : GPSC_VERSION, true);

        wp_localize_script('gps-certificate-design', 'gpsCertDesign', [
            'activeTab' => self::active_tab(),
            'nonces'    => [
                'course'  => wp_create_nonce('gps_preview_certificate'),
                'seminar' => wp_create_nonce('gps_preview_seminar_certificate'),
            ],
            'i18n'      => [
                'generating'   => __('Generating PDF...', 'gps-courses'),
                'pdfError'     => __('Error generating PDF. Please try again.', 'gps-courses'),
                'selectImage'  => __('Select image', 'gps-courses'),
                'useImage'     => __('Use this image', 'gps-courses'),
                'change'       => __('Change', 'gps-courses'),
                'choose'       => __('Choose image', 'gps-courses'),
                'clean'        => __('No unsaved changes', 'gps-courses'),
                'dirty'        => __('Unsaved changes', 'gps-courses'),
                'brandApplied' => __('GPS brand colors filled in. Save to apply them.', 'gps-courses'),
                'discarded'    => __('Changes discarded.', 'gps-courses'),
            ],
        ]);
    }

    /**
     * Certificate type shown first: ?tab=seminar opens the seminar certificate.
     */
    protected static function active_tab() {
        return (isset($_GET['tab']) && 'seminar' === $_GET['tab']) ? 'seminar' : 'course';
    }

    /**
     * Render settings page
     */
    public static function render_settings_page() {
        $active_tab = self::active_tab();
        $types      = [
            'course'  => __('Course certificate', 'gps-courses'),
            'seminar' => __('Monthly seminar certificate', 'gps-courses'),
        ];
        ?>
        <div class="wrap gps-cd" id="gps-settings">
            <header class="gps-set-header gps-cd-header">
                <div class="gps-cd-header__text">
                    <p class="gps-set-eyebrow"><?php esc_html_e('GPS Courses · Certificates', 'gps-courses'); ?></p>
                    <h1 class="gps-set-h1"><?php esc_html_e('Certificate design', 'gps-courses'); ?></h1>
                    <p class="gps-cd-lead"><?php esc_html_e('What every certificate looks like and says. Changes show in the preview as you type; certificates already issued keep their PDF until they are regenerated.', 'gps-courses'); ?></p>
                </div>
                <div class="gps-cd-switch" role="tablist" aria-label="<?php esc_attr_e('Certificate type', 'gps-courses'); ?>">
                    <?php foreach ($types as $type => $label) : $on = $type === $active_tab; ?>
                        <button type="button" role="tab" class="gps-cert-tab<?php echo $on ? ' is-active' : ''; ?>"
                                id="gps-cd-tab-<?php echo esc_attr($type); ?>"
                                aria-controls="gps-cd-panel-<?php echo esc_attr($type); ?>"
                                aria-selected="<?php echo $on ? 'true' : 'false'; ?>"
                                tabindex="<?php echo $on ? '0' : '-1'; ?>"
                                data-tab="<?php echo esc_attr($type); ?>"><?php echo esc_html($label); ?></button>
                    <?php endforeach; ?>
                </div>
            </header>
            <hr class="wp-header-end">

            <?php settings_errors(); ?>

            <?php
            foreach ($types as $type => $label) {
                self::render_panel($type, $label, $type === $active_tab);
            }
            ?>
        </div>
        <?php
    }

    /**
     * One certificate type: its own form (option group), cards and live preview.
     */
    protected static function render_panel($type, $label, $active) {
        $is_seminar = 'seminar' === $type;
        $group      = $is_seminar ? 'gps_seminar_certificate_settings' : 'gps_certificate_settings';
        $page       = $is_seminar ? 'gps-seminar-certificate-settings' : self::PAGE;
        $fields     = self::registered_fields($page);
        $p          = 'gps-cd-' . $type;
        self::$placed = [];
        ?>
        <div class="gps-cert-tab-content gps-cd-panel" id="gps-cd-panel-<?php echo esc_attr($type); ?>" role="tabpanel"
             aria-labelledby="gps-cd-tab-<?php echo esc_attr($type); ?>" data-tab-content="<?php echo esc_attr($type); ?>"<?php echo $active ? '' : ' hidden'; ?>>
            <form method="post" action="options.php" id="<?php echo esc_attr($type); ?>-certificate-form" class="gps-cd-form" data-type="<?php echo esc_attr($type); ?>">
                <?php settings_fields($group); ?>

                <div class="gps-cd-layout">
                    <aside class="gps-set-card gps-cd-preview" aria-labelledby="<?php echo esc_attr($p); ?>-preview-title">
                        <div class="gps-cd-preview__head">
                            <h2 id="<?php echo esc_attr($p); ?>-preview-title"><?php esc_html_e('Preview', 'gps-courses'); ?> <span><?php esc_html_e('· sample attendee', 'gps-courses'); ?></span></h2>
                            <button type="button" class="gps-set-btn gps-set-btn--secondary gps-cd-pdf" data-type="<?php echo esc_attr($type); ?>">
                                <span class="dashicons dashicons-download" aria-hidden="true"></span>
                                <span class="gps-cd-pdf__label"><?php esc_html_e('Download PDF preview', 'gps-courses'); ?></span>
                            </button>
                        </div>
                        <div class="gps-cd-stage gps-cd-stage--letter">
                            <div id="<?php echo esc_attr($type); ?>-certificate-preview" class="certificate-preview" role="img" aria-label="<?php echo esc_attr(sprintf(/* translators: %s: certificate type */ __('%s preview', 'gps-courses'), $label)); ?>"></div>
                        </div>
                        <p class="gps-set-help">
                            <?php
                            echo esc_html($is_seminar
                                ? __('Letter, landscape, same layout as the course certificate. The preview updates as you type; "Download PDF preview" renders the real PDF with these settings before you save.', 'gps-courses')
                                : __('Letter, landscape. The preview updates as you type; "Download PDF preview" renders the real PDF with these settings before you save.', 'gps-courses'));
                            ?>
                        </p>
                    </aside>

                    <div class="gps-cd-cards">
                        <?php
                        // 1. Logos and signature
                        self::card_open($p . '-images', __('Logos and signature', 'gps-courses'), __('PNG with a transparent background works best.', 'gps-courses'));
                        echo '<div class="gps-cd-images">';
                        self::field($fields, 'logo', ['title' => __('Certificate logo', 'gps-courses'), 'description' => __('Top band · about 400×100 px', 'gps-courses'), 'on_header' => true]);
                        self::field($fields, 'signature_image', ['title' => __('Instructor signature', 'gps-courses'), 'description' => __('Above the instructor line', 'gps-courses')]);
                        self::field($fields, 'pace_logo', ['title' => __('PACE logo', 'gps-courses'), 'description' => __('Next to the PACE statement', 'gps-courses')]);
                        echo '</div>';
                        self::card_close();

                        // 2. Texts
                        self::card_open($p . '-texts', __('Texts', 'gps-courses'));
                        echo '<div class="gps-cd-grid">';
                        self::field($fields, 'main_title', ['title' => __('Main title', 'gps-courses')]);
                        self::field($fields, 'main_subtitle', ['title' => __('Subtitle', 'gps-courses')]);
                        self::field($fields, 'description_text', ['title' => __('Description', 'gps-courses'), 'span' => true, 'rows' => 3]);
                        self::field($fields, 'program_provider', ['title' => __('Program provider', 'gps-courses')]);
                        self::field($fields, 'course_title_label', ['title' => __('Course title label', 'gps-courses')]);
                        self::field($fields, 'code_label', ['title' => __('Certificate code label', 'gps-courses')]);
                        self::field($fields, 'header_title', ['title' => __('Header title (if no logo)', 'gps-courses')]);
                        self::field($fields, 'header_subtitle', ['title' => __('Header subtitle (if no logo)', 'gps-courses')]);
                        echo '</div>';
                        self::card_close();

                        // 3. Instructor, method and location (seminars: instructor only)
                        if ($is_seminar) {
                            self::card_open($p . '-people', __('Instructor', 'gps-courses'), __('Label printed before the instructor name.', 'gps-courses'));
                        } else {
                            self::card_open($p . '-people', __('Instructor, method and location', 'gps-courses'), __('Labels printed before each course\'s values; the default method is used when a course has none.', 'gps-courses'));
                        }
                        echo '<div class="gps-cd-grid">';
                        self::field($fields, 'instructor_label', ['title' => __('Instructor label', 'gps-courses')]);
                        self::field($fields, 'location_label', ['title' => __('Location label', 'gps-courses')]);
                        self::field($fields, 'course_method_label', ['title' => __('Course method label', 'gps-courses')]);
                        self::field($fields, 'course_method_default', ['title' => __('Default course method', 'gps-courses')]);
                        echo '</div>';
                        self::card_close();

                        // 4. PACE and validation
                        self::card_open($p . '-pace', __('PACE and validation', 'gps-courses'), __('Provider #421027 · the PACE logo is set above.', 'gps-courses'));
                        echo '<div class="gps-set-fields">';
                        self::field($fields, 'pace_text', ['title' => __('PACE statement', 'gps-courses'), 'rows' => 8]);
                        echo '<div class="gps-cd-inline">';
                        self::field($fields, 'show_pace', ['label' => __('Show the PACE section', 'gps-courses')]);
                        if ($is_seminar) {
                            // The validation page only knows course and session ticket codes:
                            // no QR on bi-annual seminar certificates. Saved values are kept.
                            self::keep_hidden($fields, $group, ['enable_qr_code', 'qr_code_position']);
                        } else {
                            self::field($fields, 'enable_qr_code', ['label' => __('Validation QR code', 'gps-courses'), 'description' => null]);
                            self::field($fields, 'qr_code_position', ['title' => __('QR position', 'gps-courses'), 'inline' => true]);
                        }
                        echo '</div>';
                        if ($is_seminar) {
                            echo '<p class="gps-set-help">' . esc_html__('Seminar certificates show the registration code; QR validation applies to course certificates.', 'gps-courses') . '</p>';
                        }
                        echo '</div>';
                        self::card_close();

                        // 5. Colors
                        self::card_open($p . '-colors', __('Colors', 'gps-courses'), '', '<button type="button" class="gps-cd-linkbtn" data-gps-cd-brand>' . esc_html__('Use GPS brand colors', 'gps-courses') . '</button>');
                        echo '<div class="gps-cd-swatches">';
                        self::field($fields, 'header_bg_color', ['title' => __('Header background', 'gps-courses')]);
                        self::field($fields, 'header_text_color', ['title' => __('Header text', 'gps-courses')]);
                        self::field($fields, 'primary_color', ['title' => __('Titles', 'gps-courses')]);
                        self::field($fields, 'secondary_color', ['title' => __('Accents (CE credits)', 'gps-courses')]);
                        self::field($fields, 'date_color', ['title' => __('Dates', 'gps-courses')]);
                        self::field($fields, 'code_bg_color', ['title' => __('Code background', 'gps-courses')]);
                        echo '</div>';
                        self::card_close();

                        // 6. Text sizes (collapsed)
                        $sizes = [
                            'header_title_size'    => __('Header title', 'gps-courses'),
                            'header_subtitle_size' => __('Header subtitle', 'gps-courses'),
                            'main_title_size'      => __('Main title', 'gps-courses'),
                            'main_subtitle_size'   => __('Subtitle', 'gps-courses'),
                            'attendee_name_size'   => __('Attendee name', 'gps-courses'),
                            'event_title_size'     => __('Course title', 'gps-courses'),
                            'description_size'     => __('Description', 'gps-courses'),
                            'date_size'            => __('Date', 'gps-courses'),
                            'footer_size'          => __('Footer info', 'gps-courses'),
                            'pace_text_size'       => __('PACE text', 'gps-courses'),
                        ];
                        $count = count(array_intersect_key($sizes, $fields));
                        ?>
                        <details class="gps-set-card gps-cd-sizes">
                            <summary>
                                <span class="gps-cd-sizes__title"><?php esc_html_e('Text sizes', 'gps-courses'); ?></span>
                                <span class="gps-cd-sizes__hint"><?php echo esc_html(sprintf(/* translators: %d: number of sizes */ __('%d sizes in pt · only if a long name or title doesn\'t fit', 'gps-courses'), $count)); ?></span>
                            </summary>
                            <div class="gps-cd-sizes__grid">
                                <?php
                                foreach ($sizes as $id => $title) {
                                    self::field($fields, $id, ['title' => $title]);
                                }
                                ?>
                            </div>
                        </details>
                        <?php
                        self::render_leftovers($fields, $p);
                        ?>
                    </div>
                </div>

                <div class="gps-cd-savebar" data-gps-cd-savebar>
                    <p class="gps-cd-savebar__status" aria-live="polite">
                        <strong><?php echo esc_html($label); ?></strong>
                        <span aria-hidden="true">·</span>
                        <span data-gps-cd-status><?php esc_html_e('No unsaved changes', 'gps-courses'); ?></span>
                    </p>
                    <div class="gps-cd-savebar__actions">
                        <button type="button" class="gps-set-btn gps-cd-btn-discard" data-gps-cd-discard disabled><?php esc_html_e('Discard', 'gps-courses'); ?></button>
                        <button type="submit" name="submit" class="gps-set-btn gps-cd-btn-save"><?php esc_html_e('Save changes', 'gps-courses'); ?></button>
                    </div>
                </div>
            </form>
        </div>
        <?php
    }

    /**
     * Fields registered for a settings page, keyed by id (WordPress keeps them per section).
     */
    protected static function registered_fields($page) {
        global $wp_settings_fields;
        $out = [];
        if (empty($wp_settings_fields[$page]) || !is_array($wp_settings_fields[$page])) {
            return $out;
        }
        foreach ($wp_settings_fields[$page] as $section) {
            foreach ((array) $section as $id => $field) {
                $out[$id] = $field;
            }
        }
        return $out;
    }

    /**
     * Render one registered field with its own callback; $extra overrides its args (label, layout).
     */
    protected static function field(array $fields, $id, array $extra = []) {
        if (!isset($fields[$id]) || isset(self::$placed[$id])) {
            return;
        }
        self::$placed[$id] = true;
        $field = $fields[$id];
        $args  = array_merge(is_array($field['args']) ? $field['args'] : [], $extra);
        if (!isset($args['id'])) {
            $args['id'] = $id;
        }
        if (!array_key_exists('title', $args)) {
            $args['title'] = $field['title'];
        }
        call_user_func($field['callback'], $args);
    }

    /**
     * Fields not shown for this certificate type: posted as hidden inputs with
     * their saved values, so saving the form leaves them as they were.
     */
    protected static function keep_hidden(array $fields, $group, array $ids) {
        foreach ($ids as $id) {
            if (!isset($fields[$id]) || isset(self::$placed[$id])) {
                continue;
            }
            self::$placed[$id] = true;
            $value = 'gps_seminar_certificate_settings' === $group ? self::get_seminar($id) : self::get($id);
            if (is_bool($value)) {
                if (!$value) {
                    continue; // an unchecked checkbox posts nothing
                }
                $value = '1';
            }
            echo '<input type="hidden" name="' . esc_attr($group . '[' . $id . ']') . '" value="' . esc_attr((string) $value) . '">';
        }
    }

    /**
     * Safety net: any registered field not placed in a card still posts with the form,
     * so saving never drops an option.
     */
    protected static function render_leftovers(array $fields, $prefix) {
        $left = array_diff_key($fields, self::$placed);
        if (!$left) {
            return;
        }
        self::card_open($prefix . '-more', __('More', 'gps-courses'));
        echo '<div class="gps-cd-grid">';
        foreach (array_keys($left) as $id) {
            self::field($fields, $id);
        }
        echo '</div>';
        self::card_close();
    }

    /** Opens a section card (Settings card classes). $action is trusted HTML shown next to the title. */
    protected static function card_open($id, $title, $lead = '', $action = '') {
        echo '<section class="gps-set-card gps-cd-card" id="' . esc_attr($id) . '" aria-labelledby="' . esc_attr($id) . '-title">';
        echo '<header class="gps-set-card__head' . ('' !== $action ? ' gps-cd-card__head--action' : '') . '"><div class="gps-cd-card__titles">';
        echo '<h2 id="' . esc_attr($id) . '-title">' . esc_html($title) . '</h2>';
        if ('' !== $lead) {
            echo '<p>' . esc_html($lead) . '</p>';
        }
        echo '</div>' . $action . '</header>'; // $action built by the caller with escaped parts
    }

    protected static function card_close() {
        echo '</section>';
    }

    // Section Callbacks
    public static function design_section_callback() {
        echo '<p>' . __('Upload your logo to display on the certificate.', 'gps-courses') . '</p>';
    }

    public static function header_section_callback() {
        echo '<p>' . __('Customize the header section at the top of the certificate.', 'gps-courses') . '</p>';
    }

    public static function title_section_callback() {
        echo '<p>' . __('Customize the main certificate title and description.', 'gps-courses') . '</p>';
    }

    public static function content_section_callback() {
        echo '<p>' . __('Customize the content labels and text.', 'gps-courses') . '</p>';
    }

    public static function colors_section_callback() {
        echo '<p>' . __('Choose colors for different certificate elements.', 'gps-courses') . '</p>';
    }

    public static function footer_section_callback() {
        echo '<p>' . __('Customize the footer section with instructor and location information.', 'gps-courses') . '</p>';
    }

    public static function pace_section_callback() {
        echo '<p>' . __('Configure PACE accreditation information displayed at the bottom of the certificate.', 'gps-courses') . '</p>';
    }

    // Field Callbacks
    // Each one prints a complete field (label above the control) in the GPS admin style.
    // Names and ids stay "<option>[<key>]" and "<option>_<key>" for both certificate types.

    /** Option name, field key, input id and current value of a field. */
    protected static function field_context($args, $default = '') {
        $id            = isset($args['id']) ? $args['id'] : '';
        $is_seminar    = isset($args['settings_group']) && $args['settings_group'] === 'seminar';
        $settings_name = $is_seminar ? 'gps_seminar_certificate_settings' : 'gps_certificate_settings';
        $default       = array_key_exists('default', $args) ? $args['default'] : $default;
        $value         = $is_seminar ? self::get_seminar($id, $default) : self::get($id, $default);
        return [$settings_name, $id, $settings_name . '_' . $id, $value];
    }

    /** Help text under a field; returns the aria-describedby attribute (or ''). */
    protected static function field_help($args, $input_id) {
        if (!isset($args['description']) || '' === $args['description']) {
            return '';
        }
        return ' aria-describedby="' . esc_attr($input_id . '-help') . '"';
    }

    protected static function print_field_help($args, $input_id) {
        if (isset($args['description']) && '' !== $args['description']) {
            echo '<p class="gps-set-help" id="' . esc_attr($input_id . '-help') . '">' . esc_html($args['description']) . '</p>';
        }
    }

    protected static function field_title($args) {
        return isset($args['title']) ? $args['title'] : '';
    }

    public static function text_field_callback($args) {
        list($settings_name, $id, $input_id, $value) = self::field_context($args, '');
        ?>
        <div class="gps-set-field<?php echo !empty($args['span']) ? ' gps-cd-span' : ''; ?>">
            <label for="<?php echo esc_attr($input_id); ?>"><?php echo esc_html(self::field_title($args)); ?></label>
            <input type="text"
                   id="<?php echo esc_attr($input_id); ?>"
                   name="<?php echo esc_attr($settings_name); ?>[<?php echo esc_attr($id); ?>]"
                   value="<?php echo esc_attr($value); ?>"<?php echo self::field_help($args, $input_id); ?>>
            <?php self::print_field_help($args, $input_id); ?>
        </div>
        <?php
    }

    public static function textarea_field_callback($args) {
        list($settings_name, $id, $input_id, $value) = self::field_context($args, '');
        $rows = isset($args['rows']) ? (int) $args['rows'] : 5;
        ?>
        <div class="gps-set-field<?php echo !empty($args['span']) ? ' gps-cd-span' : ''; ?>">
            <label for="<?php echo esc_attr($input_id); ?>"><?php echo esc_html(self::field_title($args)); ?></label>
            <textarea id="<?php echo esc_attr($input_id); ?>"
                      name="<?php echo esc_attr($settings_name); ?>[<?php echo esc_attr($id); ?>]"
                      rows="<?php echo esc_attr($rows); ?>"<?php echo self::field_help($args, $input_id); ?>><?php echo esc_textarea($value); ?></textarea>
            <?php self::print_field_help($args, $input_id); ?>
        </div>
        <?php
    }

    public static function color_field_callback($args) {
        list($settings_name, $id, $input_id, $value) = self::field_context($args, '#000000');
        ?>
        <div class="gps-set-field gps-cd-swatch">
            <label class="gps-set-label" id="<?php echo esc_attr($input_id); ?>-label" for="<?php echo esc_attr($input_id); ?>"><?php echo esc_html(self::field_title($args)); ?></label>
            <input type="text"
                   id="<?php echo esc_attr($input_id); ?>"
                   name="<?php echo esc_attr($settings_name); ?>[<?php echo esc_attr($id); ?>]"
                   value="<?php echo esc_attr($value); ?>"
                   class="gps-color-picker"
                   data-gps-cd-key="<?php echo esc_attr($id); ?>">
        </div>
        <?php
    }

    public static function checkbox_field_callback($args) {
        list($settings_name, $id, $input_id, $value) = self::field_context($args, false);
        $label = isset($args['label']) ? $args['label'] : (isset($args['title']) ? $args['title'] : __('Enable', 'gps-courses'));
        ?>
        <div class="gps-cd-check">
            <input type="checkbox"
                   id="<?php echo esc_attr($input_id); ?>"
                   name="<?php echo esc_attr($settings_name); ?>[<?php echo esc_attr($id); ?>]"
                   value="1"
                   <?php checked($value, true); ?><?php echo self::field_help($args, $input_id); ?>>
            <label for="<?php echo esc_attr($input_id); ?>"><?php echo esc_html($label); ?></label>
            <?php self::print_field_help($args, $input_id); ?>
        </div>
        <?php
    }

    public static function logo_field_callback($args) {
        $args['id'] = isset($args['id']) ? $args['id'] : 'logo';
        $args['default'] = '';
        list($settings_name, $id, $input_id, $value) = self::field_context($args, '');
        $title = self::field_title($args);
        $hint  = isset($args['description']) && '' !== $args['description']
            ? $args['description']
            : __('Recommended size: 400x100px (PNG format with transparency for best results)', 'gps-courses');
        ?>
        <div class="gps-cd-image" data-gps-cd-image>
            <span class="gps-cd-image__title" id="<?php echo esc_attr($input_id); ?>-title"><?php echo esc_html($title); ?></span>
            <div class="gps-cd-image__box<?php echo !empty($args['on_header']) ? ' is-on-header' : ''; ?>">
                <img src="<?php echo esc_url($value); ?>" alt="" class="gps-logo-preview"<?php echo $value ? '' : ' hidden'; ?>>
                <span class="gps-cd-image__empty"<?php echo $value ? ' hidden' : ''; ?>><?php esc_html_e('No image', 'gps-courses'); ?></span>
            </div>
            <input type="hidden"
                   id="<?php echo esc_attr($input_id); ?>"
                   name="<?php echo esc_attr($settings_name); ?>[<?php echo esc_attr($id); ?>]"
                   value="<?php echo esc_url($value); ?>"
                   class="gps-logo-input">
            <div class="gps-cd-image__actions">
                <button type="button" class="gps-set-btn gps-set-btn--secondary gps-upload-button"
                        aria-describedby="<?php echo esc_attr($input_id); ?>-title"><?php echo $value ? esc_html__('Change', 'gps-courses') : esc_html__('Choose image', 'gps-courses'); ?></button>
                <button type="button" class="gps-set-btn gps-cd-btn-remove gps-remove-button"
                        aria-label="<?php echo esc_attr(sprintf(/* translators: %s: image name */ __('Remove %s', 'gps-courses'), $title)); ?>"<?php echo $value ? '' : ' hidden'; ?>><?php esc_html_e('Remove', 'gps-courses'); ?></button>
            </div>
            <p class="gps-set-help"><?php echo esc_html($hint); ?></p>
        </div>
        <?php
    }

    public static function number_field_callback($args) {
        list($settings_name, $id, $input_id, $value) = self::field_context($args, 0);
        $min  = $args['min'] ?? 1;
        $max  = $args['max'] ?? 100;
        $step = $args['step'] ?? 1;
        ?>
        <div class="gps-set-field gps-cd-size">
            <label for="<?php echo esc_attr($input_id); ?>"><?php echo esc_html(self::field_title($args)); ?><span class="screen-reader-text"> (<?php esc_html_e('pt', 'gps-courses'); ?>)</span></label>
            <span class="gps-cd-unit">
                <input type="number"
                       id="<?php echo esc_attr($input_id); ?>"
                       name="<?php echo esc_attr($settings_name); ?>[<?php echo esc_attr($id); ?>]"
                       value="<?php echo esc_attr($value); ?>"
                       min="<?php echo esc_attr($min); ?>"
                       max="<?php echo esc_attr($max); ?>"
                       step="<?php echo esc_attr($step); ?>"<?php echo self::field_help($args, $input_id); ?>>
                <span aria-hidden="true"><?php esc_html_e('pt', 'gps-courses'); ?></span>
            </span>
            <?php self::print_field_help($args, $input_id); ?>
        </div>
        <?php
    }

    public static function select_field_callback($args) {
        list($settings_name, $id, $input_id, $value) = self::field_context($args, '');
        $options = $args['options'] ?? [];
        ?>
        <div class="gps-set-field<?php echo !empty($args['inline']) ? ' gps-cd-field-inline' : ''; ?>">
            <label for="<?php echo esc_attr($input_id); ?>"><?php echo esc_html(self::field_title($args)); ?></label>
            <select id="<?php echo esc_attr($input_id); ?>"
                    name="<?php echo esc_attr($settings_name); ?>[<?php echo esc_attr($id); ?>]"<?php echo self::field_help($args, $input_id); ?>>
                <?php foreach ($options as $key => $label): ?>
                    <option value="<?php echo esc_attr($key); ?>" <?php selected($value, $key); ?>>
                        <?php echo esc_html($label); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php self::print_field_help($args, $input_id); ?>
        </div>
        <?php
    }

    public static function font_sizes_section_callback() {
        echo '<p>' . __('Control the font sizes for different elements on the certificate. Adjust these to fit your content properly.', 'gps-courses') . '</p>';
    }

    public static function advanced_section_callback() {
        echo '<p>' . __('Advanced certificate features including QR code validation and preview.', 'gps-courses') . '</p>';
    }
}
