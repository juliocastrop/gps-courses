<?php
/**
 * Course page "Reviews" section (included by single-gps_event.php when
 * $d['reviews']['show']). Data: Reviews::summary() via Course_Page::data().
 * Edition chips, sort and "Show all" are enhanced by gps-reviews.js; without
 * JavaScript every review is listed.
 */
defined('ABSPATH') || exit;

use GPSC\Reviews;

$rv     = $d['reviews'];
$count  = (int) $rv['count'];
$first  = Reviews::FIRST_SHOWN;
$max    = max(1, max($rv['dist']));
$avg    = number_format_i18n((float) $rv['avg'], 1);
?>
<section class="gps-cp-card gps-rv" id="reviews" aria-labelledby="gps-rv-h" data-gps-rv data-first="<?php echo (int) $first; ?>">
    <div class="gps-rv-head">
        <p class="gps-rv-eyebrow"><?php esc_html_e('Reviews', 'gps-courses'); ?></p>
        <h2 class="gps-cp-h2" id="gps-rv-h"><?php esc_html_e('What dentists say about this course', 'gps-courses'); ?></h2>
        <p class="gps-rv-lead"><?php esc_html_e('Every review comes from a dentist who checked in and attended. We publish positive and critical reviews alike.', 'gps-courses'); ?></p>
    </div>

    <div class="gps-rv-layout">
        <aside class="gps-rv-summary" aria-label="<?php esc_attr_e('Rating summary', 'gps-courses'); ?>">
            <div class="gps-rv-score">
                <span class="gps-rv-score__num"><?php echo esc_html($avg); ?></span>
                <div class="gps-rv-score__side">
                    <?php echo Reviews::stars_html((float) $rv['avg']); // fixed markup ?>
                    <span class="gps-rv-score__count"><?php echo esc_html(sprintf(/* translators: %s: number of reviews */ _n('%s verified review', '%s verified reviews', $count, 'gps-courses'), number_format_i18n($count))); ?></span>
                </div>
            </div>
            <ul class="gps-rv-dist">
                <?php foreach ($rv['dist'] as $stars => $n) : ?>
                    <li class="gps-rv-dist__row">
                        <span class="gps-rv-dist__label"><?php echo esc_html(sprintf(/* translators: %d: stars */ __('%d ★', 'gps-courses'), $stars)); ?></span>
                        <span class="gps-rv-dist__bar" aria-hidden="true"><span style="width:<?php echo esc_attr((string) round(100 * $n / $max)); ?>%"></span></span>
                        <span class="gps-rv-dist__n"><span class="gps-sr"><?php echo esc_html(sprintf(/* translators: 1: reviews, 2: stars */ _n('%1$s review with %2$d stars', '%1$s reviews with %2$d stars', $n, 'gps-courses'), number_format_i18n($n), $stars)); ?></span><span aria-hidden="true"><?php echo esc_html(number_format_i18n($n)); ?></span></span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php
            // Averages of the active aspects this course asks about
            $shown_aspects = array_intersect_key(Reviews::course_aspects($rv['course_id']), $rv['aspects']);
            if ($shown_aspects) : ?>
                <dl class="gps-rv-aspects">
                    <?php foreach ($shown_aspects as $aid => $a) : ?>
                        <div class="gps-rv-aspects__row">
                            <dt><?php echo esc_html($a['name']); ?></dt>
                            <dd><span aria-hidden="true">★</span> <?php echo esc_html(number_format_i18n($rv['aspects'][$aid]['avg'], 1)); ?></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
            <?php endif; ?>
            <?php if ($rv['rec_n']) : ?>
                <div class="gps-rv-rec">
                    <strong><?php esc_html_e('Would recommend to a colleague', 'gps-courses'); ?></strong>
                    <span><?php echo esc_html(sprintf(
                        /* translators: 1: attendees who recommend, 2: attendees who answered, 3: percent */
                        __('%1$s of %2$s attendees (%3$s%%)', 'gps-courses'),
                        number_format_i18n($rv['rec_yes']),
                        number_format_i18n($rv['rec_n']),
                        number_format_i18n(round(100 * $rv['rec_yes'] / $rv['rec_n']))
                    )); ?></span>
                </div>
            <?php endif; ?>
            <p class="gps-rv-attended"><?php esc_html_e('Attended this course? Use the link in your certificate email or go to', 'gps-courses'); ?>
                <?php if ($rv['account']) : ?><a href="<?php echo esc_url($rv['account']); ?>"><?php esc_html_e('My Account › My Courses', 'gps-courses'); ?></a>.<?php else : ?><?php esc_html_e('My Account › My Courses', 'gps-courses'); ?>.<?php endif; ?></p>
        </aside>

        <div class="gps-rv-list">
            <div class="gps-rv-tools" data-gps-rv-tools hidden>
                <?php if ($rv['editions']) : ?>
                    <div class="gps-rv-chips" role="group" aria-label="<?php esc_attr_e('Filter by edition', 'gps-courses'); ?>">
                        <button type="button" class="gps-rv-chip" aria-pressed="true" data-edition=""><?php esc_html_e('All editions', 'gps-courses'); ?></button>
                        <?php foreach ($rv['editions'] as $key => $label) : ?>
                            <button type="button" class="gps-rv-chip" aria-pressed="false" data-edition="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <label class="gps-rv-sort"><?php esc_html_e('Sort', 'gps-courses'); ?>
                    <select data-gps-rv-sort>
                        <option value="recent"><?php esc_html_e('Most recent', 'gps-courses'); ?></option>
                        <option value="high"><?php esc_html_e('Highest rated', 'gps-courses'); ?></option>
                        <option value="low"><?php esc_html_e('Lowest rated', 'gps-courses'); ?></option>
                    </select>
                </label>
            </div>
            <p class="gps-sr" role="status" aria-live="polite" data-gps-rv-status></p>

            <div class="gps-rv-grid" data-gps-rv-grid>
                <?php foreach ($rv['items'] as $n => $it) : ?>
                    <article class="gps-rv-card<?php echo $n >= $first ? ' is-extra' : ''; ?>" data-rating="<?php echo (int) $it['overall']; ?>" data-time="<?php echo (int) $it['time']; ?>" data-edition="<?php echo esc_attr($it['edition']); ?>">
                        <div class="gps-rv-card__top">
                            <?php echo Reviews::stars_html((int) $it['overall']); // fixed markup ?>
                            <?php if ($it['date']) : ?><time class="gps-rv-card__date" datetime="<?php echo esc_attr(substr($it['date'], 0, 10)); ?>"><?php echo esc_html(date_i18n('M j, Y', strtotime($it['date']))); ?></time><?php endif; ?>
                        </div>
                        <?php if ('' !== $it['title']) : ?><h3 class="gps-rv-card__title"><?php echo esc_html($it['title']); ?></h3><?php endif; ?>
                        <p class="gps-rv-card__body"><?php echo nl2br(esc_html($it['body'])); ?></p>
                        <?php if ('' !== $it['reply']) : ?>
                            <div class="gps-rv-card__reply">
                                <strong><?php echo esc_html(sprintf(/* translators: %s: company name */ __('Reply from %s', 'gps-courses'), $it['reply_by'])); ?></strong>
                                <span><?php echo nl2br(esc_html($it['reply'])); ?></span>
                            </div>
                        <?php endif; ?>
                        <div class="gps-rv-card__who">
                            <strong><?php echo esc_html($it['name']); ?></strong>
                            <?php if ($it['anon']) : ?>
                                <span><?php esc_html_e('Chose not to show their name', 'gps-courses'); ?></span>
                            <?php elseif ('' !== $it['meta']) : ?>
                                <span><?php echo esc_html($it['meta']); ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="gps-rv-card__pills">
                            <span class="gps-rv-pill gps-rv-pill--ok"><?php esc_html_e('✓ Verified attendee', 'gps-courses'); ?></span>
                            <?php if ($it['attended']) : ?><span class="gps-rv-pill"><?php echo esc_html(sprintf(/* translators: %s: month and year */ __('Attended %s', 'gps-courses'), $it['attended'])); ?></span><?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>

                <?php if ($rv['google']) : ?>
                    <article class="gps-rv-card gps-rv-card--google" data-gps-rv-fixed>
                        <p class="gps-rv-eyebrow gps-rv-eyebrow--gold"><?php esc_html_e('Also on Google', 'gps-courses'); ?></p>
                        <p class="gps-rv-card__body"><?php esc_html_e('Read what dentists say about GPS Dental Training on Google, or leave your own review there.', 'gps-courses'); ?></p>
                        <a class="gps-rv-gbtn" href="<?php echo esc_url($rv['google']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Read reviews on Google', 'gps-courses'); ?><span class="gps-sr"> <?php esc_html_e('(opens in a new tab)', 'gps-courses'); ?></span></a>
                    </article>
                <?php endif; ?>
            </div>

            <?php if ($count > $first) : ?>
                <button type="button" class="gps-rv-more" data-gps-rv-more hidden><?php echo esc_html(sprintf(/* translators: %s: number of reviews */ __('Show all %s reviews', 'gps-courses'), number_format_i18n($count))); ?></button>
            <?php endif; ?>
        </div>
    </div>
</section>
