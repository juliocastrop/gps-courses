<?php
/**
 * Terms & Privacy (GPSC\Legal_Page): the legal text split into its sections,
 * with a table of contents. Data: Legal_Page::data().
 */
defined('ABSPATH') || exit;

use GPSC\Legal_Page;

$gps_d     = Legal_Page::data();
$gps_parts = $gps_d['parts'];
$gps_multi = count($gps_parts) > 1;
// The text's first heading covers both documents ("Terms and Conditions & Privacy Policy"): name the parts plainly
foreach ($gps_parts as $i => $p) {
    $gps_privacy = false !== stripos($p['title'], 'privacy') && false === stripos($p['title'], 'terms');
    if ($gps_multi && 0 === $i) {
        $gps_parts[$i]['label'] = __('Terms and Conditions', 'gps-courses');
    } else {
        $gps_parts[$i]['label'] = $p['title'] ?: __('Terms and Conditions', 'gps-courses');
    }
    $gps_parts[$i]['id'] = $gps_privacy ? 'privacy' : (0 === $i ? 'terms' : 'part-' . ($i + 1));
}

get_header();
?>
<main id="content" class="gps-catalog-main">
<div id="gps-catalog" class="gps-catalog gps-legal">
    <section class="gps-catalog__hero">
        <div class="gps-catalog__wrap">
            <p class="gps-catalog__eyebrow"><?php esc_html_e('Legal', 'gps-courses'); ?></p>
            <h1><?php echo esc_html($gps_d['title']); ?></h1>
            <p class="gps-catalog__lead"><?php
                echo esc_html($gps_d['company']);
                if ($gps_d['updated']) {
                    /* translators: %s: date */
                    echo ' · ' . esc_html(sprintf(__('Last updated %s', 'gps-courses'), $gps_d['updated']));
                }
            ?> · <?php esc_html_e('Questions:', 'gps-courses'); ?> <a href="mailto:<?php echo esc_attr($gps_d['email']); ?>"><?php echo esc_html($gps_d['email']); ?></a></p>
            <?php if ($gps_multi) : ?>
                <p class="gps-legal__jump">
                    <?php foreach ($gps_parts as $i => $p) : ?>
                        <a class="gps-legal__btn<?php echo 0 === $i ? ' gps-legal__btn--gold' : ''; ?>" href="#<?php echo esc_attr($p['id']); ?>"><?php echo esc_html($p['label']); ?></a>
                    <?php endforeach; ?>
                </p>
            <?php endif; ?>
        </div>
    </section>

    <div class="gps-catalog__wrap gps-legal__layout">
        <?php if ($gps_parts) : ?>
        <nav class="gps-legal__toc" aria-label="<?php esc_attr_e('On this page', 'gps-courses'); ?>">
            <details class="gps-legal__toc-box" open data-gps-toc>
                <summary><?php esc_html_e('On this page', 'gps-courses'); ?></summary>
                <?php foreach ($gps_parts as $p) : ?>
                    <p class="gps-legal__toc-part"><?php echo esc_html($p['label']); ?></p>
                    <ul>
                        <?php foreach ($p['sections'] as $s) : ?>
                            <li><a href="#<?php echo esc_attr($s['id']); ?>"><?php echo esc_html($s['title']); ?></a><?php if (!empty($s['new'])) : ?> <span class="gps-legal__new"><?php esc_html_e('New', 'gps-courses'); ?></span><?php endif; ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endforeach; ?>
            </details>
        </nav>
        <?php endif; ?>

        <div class="gps-legal__doc">
            <?php if (!$gps_parts) : ?>
                <div class="gps-legal__card gps-legal__text"><?php echo wp_kses_post($gps_d['source']); ?></div>
            <?php endif; ?>
            <?php foreach ($gps_parts as $p) : ?>
                <h2 class="gps-legal__part" id="<?php echo esc_attr($p['id']); ?>"><?php echo esc_html($p['label']); ?></h2>
                <?php if ('' !== trim(wp_strip_all_tags($p['intro']))) : ?><div class="gps-legal__card gps-legal__text"><?php echo $p['intro']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses_post in Legal_Page ?></div><?php endif; ?>
                <?php foreach ($p['sections'] as $s) : ?>
                    <section class="gps-legal__card<?php echo !empty($s['new']) ? ' gps-legal__card--new' : ''; ?>" id="<?php echo esc_attr($s['id']); ?>" aria-labelledby="<?php echo esc_attr($s['id']); ?>-h">
                        <h3 id="<?php echo esc_attr($s['id']); ?>-h"><?php echo esc_html($s['title']); ?></h3>
                        <div class="gps-legal__text"><?php echo $s['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses_post / esc_html in Legal_Page ?></div>
                    </section>
                <?php endforeach; ?>
            <?php endforeach; ?>
            <section class="gps-legal__card gps-legal__cta">
                <p><?php esc_html_e('Questions about these terms or your data?', 'gps-courses'); ?></p>
                <a class="gps-legal__btn gps-legal__btn--blue" href="<?php echo esc_url($gps_d['contact']); ?>"><?php esc_html_e('Contact us', 'gps-courses'); ?></a>
            </section>
        </div>
    </div>
</div>
</main>
<script>
/* Phones: the contents start closed (desktop keeps them open beside the text) */
(function () {
    var toc = document.querySelector('[data-gps-toc]');
    if (toc && window.matchMedia && window.matchMedia('(max-width: 900px)').matches) { toc.removeAttribute('open'); }
})();
</script>
<?php
get_footer();
