<?php
namespace GPSC\Widgets;

if (!defined('ABSPATH')) exit;

use Elementor\Controls_Manager;
use GPSC\Page_Faqs;

/**
 * GPS FAQ: the "Questions & answers" set for a page (GPSC\Page_Faqs). The home
 * page uses the "home" set; its FAQPage schema joins Yoast's graph.
 */
class Faq_Widget extends Base_Widget {

    public function get_name() {
        return 'gps-faq';
    }

    public function get_title() {
        return __('GPS FAQ', 'gps-courses');
    }

    public function get_icon() {
        return 'eicon-accordion';
    }

    public function get_keywords() {
        return ['gps', 'faq', 'questions', 'answers', 'home'];
    }

    public function get_style_depends() {
        return ['gps-faqs'];
    }

    protected function register_controls() {
        $this->start_controls_section('section_content', [
            'label' => __('Content', 'gps-courses'),
        ]);
        $this->add_control('set', [
            'label'   => __('Questions', 'gps-courses'),
            'type'    => Controls_Manager::SELECT,
            'default' => 'home',
            'options' => ['home' => __('Home', 'gps-courses'), 'about' => __('About', 'gps-courses'), 'contact' => __('Contact', 'gps-courses')],
            'description' => __('The answers come from the plugin (contact email, address, PACE ID update by themselves).', 'gps-courses'),
        ]);
        $this->add_control('eyebrow', [
            'label'   => __('Eyebrow', 'gps-courses'),
            'type'    => Controls_Manager::TEXT,
            'default' => __('Good to know', 'gps-courses'),
        ]);
        $this->add_control('title', [
            'label'       => __('Title', 'gps-courses'),
            'type'        => Controls_Manager::TEXT,
            'label_block' => true,
            'default'     => __('Questions & answers', 'gps-courses'),
        ]);
        $this->end_controls_section();
    }

    protected function render() {
        $s = $this->get_settings_for_display();
        echo Page_Faqs::render(isset($s['set']) ? (string) $s['set'] : 'home', [ // escaped inside
            'title'   => isset($s['title']) && '' !== trim((string) $s['title']) ? (string) $s['title'] : __('Questions & answers', 'gps-courses'),
            'eyebrow' => isset($s['eyebrow']) ? (string) $s['eyebrow'] : '',
        ]);
    }
}
