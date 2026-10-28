<?php
/**
 * Page not found (GPSC\Not_Found_Page): search, quick links, the next upcoming
 * courses and the topic pages, inside the site header and footer.
 * Data: Not_Found_Page::data(). WordPress has already sent the 404 status.
 */
defined('ABSPATH') || exit;

use GPSC\Course_Catalog;
use GPSC\Not_Found_Page;

$gps_d = Not_Found_Page::data();

get_header();
?>
<main id="content" class="gps-catalog-main">
<div id="gps-catalog" class="gps-catalog gps-404">
    <section class="gps-catalog__hero">
        <div class="gps-catalog__wrap gps-404__hero">
            <p class="gps-catalog__eyebrow"><?php esc_html_e('Error 404 · Page not found', 'gps-courses'); ?></p>
            <h1><?php esc_html_e('We couldn’t find that page', 'gps-courses'); ?></h1>
            <p class="gps-catalog__lead"><?php esc_html_e('The link may be old or the course may have moved to a new edition. Search our courses or pick one of the options below.', 'gps-courses'); ?></p>
            <form class="gps-404__search" role="search" method="get" action="<?php echo esc_url($gps_d['search']); ?>">
                <label class="screen-reader-text" for="gps-404-s"><?php esc_html_e('Search courses', 'gps-courses'); ?></label>
                <input id="gps-404-s" type="search" name="s" autocomplete="off" placeholder="<?php esc_attr_e('Search courses, e.g. implants, PRF, zirconia', 'gps-courses'); ?>">
                <button type="submit"><?php esc_html_e('Search', 'gps-courses'); ?></button>
            </form>
            <nav class="gps-404__links" aria-label="<?php esc_attr_e('Useful pages', 'gps-courses'); ?>">
                <a href="<?php echo esc_url($gps_d['courses_url']); ?>"><?php esc_html_e('All courses', 'gps-courses'); ?></a>
                <a href="<?php echo esc_url($gps_d['home']); ?>"><?php esc_html_e('Home', 'gps-courses'); ?></a>
                <a href="<?php echo esc_url($gps_d['contact']); ?>"><?php esc_html_e('Contact us', 'gps-courses'); ?></a>
            </nav>
        </div>
    </section>

    <div class="gps-catalog__wrap gps-404__body">
        <?php if ($gps_d['courses']) : ?>
            <section aria-labelledby="gps-404-up-h">
                <h2 id="gps-404-up-h" class="gps-catalog__h2"><?php esc_html_e('Upcoming courses', 'gps-courses'); ?></h2>
                <div class="gps-catalog__grid">
                    <?php foreach ($gps_d['courses'] as $i => $c) : ?>
                        <?php try { Course_Catalog::render_card($c, $i); } catch (\Throwable $e) { /* one bad card never breaks the 404 */ } ?>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <section aria-labelledby="gps-404-tp-h" class="gps-404__more">
            <?php if ($gps_d['topics']) : ?>
                <h2 id="gps-404-tp-h" class="gps-catalog__h2"><?php esc_html_e('Explore by topic', 'gps-courses'); ?></h2>
                <ul class="gps-404__chips">
                    <?php foreach ($gps_d['topics'] as $t) : ?>
                        <li><a href="<?php echo esc_url($t['url']); ?>"><?php echo esc_html($t['label']); ?></a></li>
                    <?php endforeach; ?>
                </ul>
            <?php else : ?>
                <h2 id="gps-404-tp-h" class="screen-reader-text"><?php esc_html_e('Need help?', 'gps-courses'); ?></h2>
            <?php endif; ?>
            <p class="gps-404__help">
                <?php
                echo esc_html($gps_d['gia']
                    ? __('Still lost? Ask GIA, our assistant (chat at the bottom right), or write to', 'gps-courses')
                    : __('Still lost? Write to', 'gps-courses'));
                ?>
                <a href="mailto:<?php echo esc_attr($gps_d['email']); ?>"><?php echo esc_html($gps_d['email']); ?></a>.
            </p>
        </section>
    </div>
</div>
</main>
<?php
get_footer();
