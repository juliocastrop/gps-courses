<?php
/**
 * Topic pages (Explore by topic): hub, course topics, study club, PACE guide,
 * training center and past-course archive. Data: GPSC\Topic_Pages::data().
 */
defined('ABSPATH') || exit;

use GPSC\Topic_Pages;
use GPSC\Course_Catalog;
use GPSC\Credits;
use GPSC\AI_Search;
use GPSC\Audience_Signup;

$gps_key   = Topic_Pages::context();
$gps_t     = Topic_Pages::topic($gps_key);
$gps_hub   = 'hub' === $gps_key;
$gps_d     = $gps_hub ? null : Topic_Pages::data($gps_key);
$gps_title = trim(get_the_title()) ?: $gps_t['title'];
$gps_intro = trim((string) get_post_field('post_content', get_queried_object_id()));
$gps_loc   = Topic_Pages::location();
$gps_pace  = AI_Search::pace_id();
// "Be the first to know": topic sign-up for the topics whose page this is ('' when none)
$gps_notify = (!$gps_hub && class_exists(Audience_Signup::class)) ? Audience_Signup::render_section((int) get_queried_object_id(), isset($gps_t['subject']) ? $gps_t['subject'] : '') : '';

$gps_faq = function (array $faqs, $question = '', $answer = '') {
    if ('' !== $answer && '' !== $question) {
        array_unshift($faqs, ['q' => $question, 'a' => $answer]);
    }
    if (!$faqs) {
        return;
    }
    ?>
    <section class="gps-topic__faq" aria-labelledby="gps-topic-faq-h" id="faq">
        <h2 id="gps-topic-faq-h" class="gps-catalog__h2"><?php esc_html_e('Questions & answers', 'gps-courses'); ?></h2>
        <?php foreach ($faqs as $i => $f) : ?>
            <details class="gps-topic__qa"<?php echo 0 === $i ? ' open' : ''; ?>>
                <summary><?php echo esc_html(Topic_Pages::plain($f['q'])); ?></summary>
                <p><?php echo esc_html(Topic_Pages::plain($f['a'])); ?></p>
            </details>
        <?php endforeach; ?>
    </section>
    <?php
};

$gps_people = function (array $people, $heading) {
    if (!$people) {
        return;
    }
    ?>
    <section aria-labelledby="gps-topic-people-h">
        <h2 id="gps-topic-people-h" class="gps-catalog__h2"><?php echo esc_html($heading); ?></h2>
        <div class="gps-topic__people">
            <?php foreach ($people as $p) : ?>
                <div class="gps-topic__person">
                    <?php if (!empty($p['photo'])) : ?>
                        <?php echo wp_get_attachment_image((int) $p['photo'], 'thumbnail', false, ['class' => 'gps-topic__avatar', 'alt' => '', 'loading' => 'lazy']); ?>
                    <?php else : ?>
                        <span class="gps-topic__avatar gps-topic__avatar--empty" aria-hidden="true"></span>
                    <?php endif; ?>
                    <div>
                        <p class="gps-topic__person-name">
                            <?php if (!empty($p['url'])) : ?><a href="<?php echo esc_url($p['url']); ?>"><?php echo esc_html($p['full']); ?></a><?php else : ?><?php echo esc_html($p['full']); ?><?php endif; ?>
                        </p>
                        <?php $gps_role = !empty($p['headline']) ? $p['headline'] : (!empty($p['title']) ? $p['title'] : ''); ?>
                        <?php if ($gps_role) : ?><p class="gps-topic__person-role"><?php echo esc_html($gps_role); ?></p><?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php
};

$gps_past = function (array $past, $heading, $lead = '') {
    if (!$past) {
        return;
    }
    ?>
    <section aria-labelledby="gps-topic-past-h">
        <h2 id="gps-topic-past-h" class="gps-catalog__h2"><?php echo esc_html($heading); ?></h2>
        <?php if ($lead) : ?><p class="gps-topic__note"><?php echo esc_html($lead); ?></p><?php endif; ?>
        <div class="gps-topic__table-wrap">
            <table class="gps-topic__table">
                <thead><tr><th scope="col"><?php esc_html_e('Course', 'gps-courses'); ?></th><th scope="col"><?php esc_html_e('Dates', 'gps-courses'); ?></th><th scope="col"><?php esc_html_e('Instructors', 'gps-courses'); ?></th><th scope="col"><?php esc_html_e('CE', 'gps-courses'); ?></th></tr></thead>
                <tbody>
                    <?php foreach ($past as $c) : ?>
                        <tr>
                            <td><a href="<?php echo esc_url($c['url']); ?>"><?php echo esc_html(Topic_Pages::plain($c['title'])); ?></a></td>
                            <td><?php echo esc_html(Topic_Pages::plain($c['when'])); ?></td>
                            <td><?php echo esc_html(implode(', ', isset($c['people']) ? (array) $c['people'] : [])); ?></td>
                            <td><?php echo $c['ce'] > 0 ? esc_html(Credits::format($c['ce'])) : '—'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php
};

get_header();
?>
<main id="content" class="gps-catalog-main">
<div id="gps-catalog" class="gps-catalog gps-topic gps-topic--<?php echo esc_attr($gps_t['kind']); ?>">
    <section class="gps-catalog__hero">
        <div class="gps-catalog__wrap gps-topic__hero">
            <div class="gps-topic__hero-main">
                <?php if (!$gps_hub && $gps_d['hub']) : ?>
                    <nav class="gps-topic__crumbs" aria-label="<?php esc_attr_e('Breadcrumb', 'gps-courses'); ?>">
                        <a href="<?php echo esc_url(home_url('/')); ?>"><?php esc_html_e('Home', 'gps-courses'); ?></a>
                        <span aria-hidden="true">›</span>
                        <a href="<?php echo esc_url($gps_d['hub']); ?>"><?php esc_html_e('Topics', 'gps-courses'); ?></a>
                        <span aria-hidden="true">›</span>
                        <span aria-current="page"><?php echo esc_html($gps_t['label']); ?></span>
                    </nav>
                <?php endif; ?>
                <p class="gps-catalog__eyebrow"><?php echo esc_html($gps_t['eyebrow']); ?></p>
                <h1><?php echo esc_html($gps_title); ?></h1>
                <p class="gps-catalog__lead"><?php echo esc_html($gps_t['lead']); ?></p>
                <?php if ('courses' === $gps_t['kind']) : ?>
                    <p class="gps-topic__actions">
                        <a class="gps-topic__btn gps-topic__btn--gold" href="<?php echo $gps_d['upcoming'] || '' === $gps_notify ? '#upcoming' : '#gps-topic-notify'; ?>"><?php echo $gps_d['upcoming'] ? esc_html__('See upcoming courses', 'gps-courses') : esc_html__('Get notified of new dates', 'gps-courses'); ?></a>
                        <a class="gps-topic__btn gps-topic__btn--ghost" href="#faq"><?php esc_html_e('Questions & answers', 'gps-courses'); ?></a>
                    </p>
                <?php elseif ('seminar' === $gps_t['kind'] && !empty($gps_d['seminar']['url'])) : ?>
                    <p class="gps-topic__actions">
                        <a class="gps-topic__btn gps-topic__btn--gold" href="<?php echo esc_url($gps_d['seminar']['url']); ?>"><?php esc_html_e('Join the Monthly Seminars', 'gps-courses'); ?></a>
                        <a class="gps-topic__btn gps-topic__btn--ghost" href="#faq"><?php esc_html_e('Questions & answers', 'gps-courses'); ?></a>
                    </p>
                <?php endif; ?>
            </div>
            <?php if ('courses' === $gps_t['kind'] || ('seminar' === $gps_t['kind'] && !empty($gps_d['seminar']))) : ?>
                <aside class="gps-topic__glance" aria-label="<?php esc_attr_e('At a glance', 'gps-courses'); ?>">
                    <p class="gps-topic__glance-title"><?php esc_html_e('At a glance', 'gps-courses'); ?></p>
                    <dl>
                        <div><dt><?php esc_html_e('Credit', 'gps-courses'); ?></dt><dd><?php echo esc_html(sprintf(__('PACE · Provider #%s', 'gps-courses'), $gps_pace)); ?></dd></div>
                        <?php if ('courses' === $gps_t['kind']) : ?>
                            <div><dt><?php esc_html_e('Next course', 'gps-courses'); ?></dt><dd><?php echo $gps_d['upcoming'] ? esc_html(Topic_Pages::plain($gps_d['upcoming'][0]['when'])) : esc_html__('Dates coming soon', 'gps-courses'); ?></dd></div>
                            <div><dt><?php esc_html_e('Format', 'gps-courses'); ?></dt><dd><?php esc_html_e('In person, hands-on', 'gps-courses'); ?></dd></div>
                        <?php else : $gps_s = $gps_d['seminar']; ?>
                            <div><dt><?php esc_html_e('Program', 'gps-courses'); ?></dt><dd><?php echo esc_html(sprintf(__('%1$d sessions · %2$s CE', 'gps-courses'), $gps_s['sessions'], $gps_s['total'])); ?></dd></div>
                            <div><dt><?php esc_html_e('Tuition', 'gps-courses'); ?></dt><dd><?php echo esc_html('$' . number_format($gps_s['tuition'], floor($gps_s['tuition']) == $gps_s['tuition'] ? 0 : 2)); ?></dd></div>
                            <?php if ($gps_s['next']) : ?><div><dt><?php esc_html_e('Next session', 'gps-courses'); ?></dt><dd><?php echo esc_html(date_i18n('M j, Y', strtotime($gps_s['next']['date']))); ?></dd></div><?php endif; ?>
                        <?php endif; ?>
                        <div><dt><?php esc_html_e('Location', 'gps-courses'); ?></dt><dd><?php echo esc_html($gps_loc['short']); ?></dd></div>
                    </dl>
                </aside>
            <?php endif; ?>
        </div>
    </section>

    <div class="gps-catalog__wrap gps-catalog__body">

        <?php if ($gps_hub) : ?>
            <?php $gps_cards = Topic_Pages::hub_cards(); ?>
            <section aria-label="<?php esc_attr_e('Topics', 'gps-courses'); ?>">
                <div class="gps-topic__cards">
                    <?php foreach ($gps_cards as $c) : ?>
                        <a class="gps-topic__card" href="<?php echo esc_url($c['url']); ?>">
                            <span class="gps-topic__card-title"><?php echo esc_html($c['label']); ?></span>
                            <?php if ($c['text']) : ?><span class="gps-topic__card-text"><?php echo esc_html($c['text']); ?></span><?php endif; ?>
                            <span class="gps-topic__card-meta"><?php echo esc_html($c['meta']); ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
            <p class="gps-topic__note"><?php echo esc_html(Topic_Pages::pace_sentence()); ?> <a href="<?php echo esc_url(get_post_type_archive_link('gps_event') ?: home_url('/courses/')); ?>"><?php esc_html_e('See all courses', 'gps-courses'); ?></a></p>

        <?php elseif ('courses' === $gps_t['kind']) : ?>
            <section class="gps-topic__answer" aria-labelledby="gps-topic-answer-h">
                <h2 id="gps-topic-answer-h"><?php echo esc_html($gps_t['question']); ?></h2>
                <p><?php echo esc_html($gps_d['answer']); ?></p>
            </section>
            <?php if ($gps_intro) : ?><div class="gps-topic__prose"><?php echo apply_filters('the_content', $gps_intro); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page content ?></div><?php endif; ?>

            <section id="upcoming" aria-labelledby="gps-topic-up-h">
                <h2 id="gps-topic-up-h" class="gps-catalog__h2"><?php esc_html_e('Upcoming courses', 'gps-courses'); ?></h2>
                <?php if ($gps_d['upcoming']) : ?>
                    <div class="gps-catalog__grid">
                        <?php foreach ($gps_d['upcoming'] as $i => $c) : ?>
                            <?php Course_Catalog::render_card($c, $i); ?>
                        <?php endforeach; ?>
                    </div>
                <?php else : ?>
                    <div class="gps-catalog__empty">
                        <p><strong><?php esc_html_e('New dates are being scheduled.', 'gps-courses'); ?></strong> <?php esc_html_e('Leave your email and we will tell you as soon as they are published.', 'gps-courses'); ?></p>
                        <p>
                            <?php if ($gps_d['notify']) : ?><a class="gps-ccard__btn gps-ccard__btn--inline" href="<?php echo esc_url($gps_d['notify']); ?>"><?php esc_html_e('Notify me', 'gps-courses'); ?></a><?php endif; ?>
                            <a class="gps-catalog__link" href="<?php echo esc_url($gps_d['courses']); ?>"><?php esc_html_e('See all courses', 'gps-courses'); ?></a>
                        </p>
                    </div>
                <?php endif; ?>
            </section>

            <?php echo $gps_notify; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped in Audience_Signup ?>

            <?php $gps_people($gps_d['people'], _n('Instructor', 'Instructors', max(1, count($gps_d['people'])), 'gps-courses')); ?>
            <?php $gps_past($gps_d['past'], __('Past courses', 'gps-courses')); ?>
            <?php $gps_faq($gps_d['faqs']); ?>

        <?php elseif ('seminar' === $gps_t['kind']) : ?>
            <?php $gps_s = $gps_d['seminar']; ?>
            <?php if ($gps_s) : ?>
                <section class="gps-topic__answer" aria-labelledby="gps-topic-answer-h">
                    <h2 id="gps-topic-answer-h"><?php echo esc_html($gps_t['question']); ?></h2>
                    <p><?php echo esc_html($gps_d['answer']); ?></p>
                </section>
                <?php if ($gps_intro) : ?><div class="gps-topic__prose"><?php echo apply_filters('the_content', $gps_intro); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page content ?></div><?php endif; ?>
                <?php if ($gps_s['topics']) : ?>
                    <section aria-labelledby="gps-topic-sem-h">
                        <h2 id="gps-topic-sem-h" class="gps-catalog__h2"><?php esc_html_e('What happens in a session', 'gps-courses'); ?></h2>
                        <div class="gps-topic__cards gps-topic__cards--static">
                            <?php foreach ($gps_s['topics'] as $tp) : ?>
                                <div class="gps-topic__card">
                                    <span class="gps-topic__card-title"><?php echo esc_html($tp['title']); ?></span>
                                    <?php if ($tp['text']) : ?><span class="gps-topic__card-text"><?php echo esc_html($tp['text']); ?></span><?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endif; ?>
                <?php if ($gps_s['upcoming']) : ?>
                    <section aria-labelledby="gps-topic-sess-h">
                        <h2 id="gps-topic-sess-h" class="gps-catalog__h2"><?php esc_html_e('Upcoming sessions', 'gps-courses'); ?></h2>
                        <ul class="gps-catalog__list">
                            <?php foreach ($gps_s['upcoming'] as $ss) : ?>
                                <li>
                                    <strong><?php echo esc_html(date_i18n('F j, Y', strtotime($ss['date']))); ?></strong>
                                    <span><?php echo esc_html(implode(' · ', array_filter([Topic_Pages::plain($ss['topic']), $ss['ce'] ? Credits::format($ss['ce']) . ' CE' : '']))); ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endif; ?>
                <section class="gps-topic__band">
                    <div>
                        <p class="gps-topic__band-title"><?php echo esc_html(sprintf(__('%1$d sessions · %2$s CE · %3$s', 'gps-courses'), $gps_s['sessions'], $gps_s['total'], '$' . number_format($gps_s['tuition'], floor($gps_s['tuition']) == $gps_s['tuition'] ? 0 : 2))); ?></p>
                        <?php if ($gps_s['moderator']) : ?><p><?php echo esc_html(sprintf(__('Moderated by %s', 'gps-courses'), $gps_s['moderator'])); ?></p><?php endif; ?>
                    </div>
                    <a class="gps-topic__btn gps-topic__btn--gold" href="<?php echo esc_url($gps_s['url']); ?>"><?php esc_html_e('Join the Monthly Seminars', 'gps-courses'); ?></a>
                </section>
                <?php echo $gps_notify; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped in Audience_Signup ?>
                <?php $gps_faq($gps_d['faqs']); ?>
            <?php else : ?>
                <div class="gps-catalog__empty">
                    <p><strong><?php esc_html_e('The next seminar cycle is being scheduled.', 'gps-courses'); ?></strong>
                        <?php
                        /* translators: %s: email */
                        printf(esc_html__('Write to %s and we will tell you when enrollment opens.', 'gps-courses'), '<a class="gps-catalog__link" href="mailto:' . esc_attr($gps_d['email']) . '">' . esc_html($gps_d['email']) . '</a>');
                        ?></p>
                </div>
            <?php endif; ?>

        <?php elseif ('pace' === $gps_t['kind']) : ?>
            <?php $gps_logo = class_exists('\GPSC\Certificate_Settings') ? (string) \GPSC\Certificate_Settings::get('pace_logo') : ''; ?>
            <section class="gps-topic__credential" aria-label="<?php esc_attr_e('PACE accreditation', 'gps-courses'); ?>">
                <?php if ($gps_logo) : ?><img class="gps-topic__credential-logo" src="<?php echo esc_url($gps_logo); ?>" alt="<?php esc_attr_e('Academy of General Dentistry PACE: Program Approval for Continuing Education', 'gps-courses'); ?>" loading="lazy"><?php endif; ?>
                <div>
                    <p class="gps-topic__credential-title"><?php esc_html_e('Nationally Approved PACE Program Provider', 'gps-courses'); ?></p>
                    <p><?php echo esc_html(sprintf(__('FAGD/MAGD credit · Provider ID #%s', 'gps-courses'), $gps_pace)); ?></p>
                    <p class="gps-topic__credential-fine"><?php esc_html_e('Approval does not imply acceptance by any regulatory authority or AGD endorsement.', 'gps-courses'); ?></p>
                </div>
            </section>
            <?php if ($gps_intro) : ?><div class="gps-topic__prose"><?php echo apply_filters('the_content', $gps_intro); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page content ?></div><?php endif; ?>
            <section class="gps-topic__prose" aria-labelledby="gps-topic-what-h">
                <h2 id="gps-topic-what-h" class="gps-catalog__h2"><?php esc_html_e('What is PACE?', 'gps-courses'); ?></h2>
                <p><?php esc_html_e("PACE (Program Approval for Continuing Education) is the Academy of General Dentistry's program for approving organizations that provide dental continuing education. PACE-approved credit counts toward the AGD Fellowship (FAGD) and Mastership (MAGD) awards and is accepted by many state dental boards.", 'gps-courses'); ?></p>
            </section>
            <?php if ($gps_d['upcoming'] || !empty($gps_d['seminar']['seminar'])) : ?>
            <section aria-labelledby="gps-topic-cr-h">
                <h2 id="gps-topic-cr-h" class="gps-catalog__h2"><?php esc_html_e('Credits you can earn at GPS', 'gps-courses'); ?></h2>
                <div class="gps-topic__table-wrap">
                    <table class="gps-topic__table">
                        <thead><tr><th scope="col"><?php esc_html_e('Program', 'gps-courses'); ?></th><th scope="col"><?php esc_html_e('Dates', 'gps-courses'); ?></th><th scope="col"><?php esc_html_e('CE credits', 'gps-courses'); ?></th></tr></thead>
                        <tbody>
                            <?php foreach ($gps_d['upcoming'] as $c) : ?>
                                <tr><td><a href="<?php echo esc_url($c['url']); ?>"><?php echo esc_html(Topic_Pages::plain($c['title'])); ?></a></td><td><?php echo esc_html(Topic_Pages::plain($c['when'])); ?></td><td><?php echo $c['ce'] > 0 ? esc_html(Credits::format($c['ce'])) : '—'; ?></td></tr>
                            <?php endforeach; ?>
                            <?php if (!empty($gps_d['seminar']['seminar'])) : $gps_s = $gps_d['seminar']['seminar']; ?>
                                <tr><td><a href="<?php echo esc_url($gps_s['url']); ?>"><?php esc_html_e('Monthly Seminars (study club)', 'gps-courses'); ?></a></td><td><?php esc_html_e('One evening a month, join anytime', 'gps-courses'); ?></td><td><?php echo esc_html(sprintf(__('%1$s per session (%2$s per program)', 'gps-courses'), $gps_s['per'], $gps_s['total'])); ?></td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <?php endif; ?>
            <section class="gps-topic__prose" aria-labelledby="gps-topic-how-h">
                <h2 id="gps-topic-how-h" class="gps-catalog__h2"><?php esc_html_e('How you receive your credits', 'gps-courses'); ?></h2>
                <ol>
                    <li><?php esc_html_e('Check in at the course with the QR code on your ticket.', 'gps-courses'); ?></li>
                    <li><?php esc_html_e('After the course, GPS issues your CE certificate with your credits, the course name and our PACE Provider ID.', 'gps-courses'); ?></li>
                    <li><?php
                        $gps_acct = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('myaccount') : '';
                        echo $gps_acct
                            ? sprintf(esc_html__('Your certificates and credit history stay in %s.', 'gps-courses'), '<a href="' . esc_url($gps_acct) . '">' . esc_html__('My Account', 'gps-courses') . '</a>')
                            : esc_html__('Your certificates and credit history stay in My Account.', 'gps-courses');
                    ?></li>
                </ol>
            </section>
            <?php $gps_faq($gps_d['faqs']); ?>

        <?php elseif ('center' === $gps_t['kind']) : ?>
            <?php $gps_a = $gps_d['about']; ?>
            <?php if (!empty($gps_a['facility'])) : ?>
                <section class="gps-topic__split" aria-labelledby="gps-topic-fac-h">
                    <div class="gps-topic__prose">
                        <h2 id="gps-topic-fac-h" class="gps-catalog__h2"><?php echo esc_html($gps_a['facility']['title']); ?></h2>
                        <?php foreach ((array) $gps_a['facility']['text'] as $p) : ?><p><?php echo esc_html($p); ?></p><?php endforeach; ?>
                    </div>
                    <?php if (!empty($gps_a['facility']['image'])) : ?>
                        <?php echo wp_get_attachment_image((int) $gps_a['facility']['image'], 'large', false, ['class' => 'gps-topic__photo', 'loading' => 'lazy']); ?>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <?php if ($gps_intro) : ?><div class="gps-topic__prose"><?php echo apply_filters('the_content', $gps_intro); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page content ?></div><?php endif; ?>
            <?php if (!empty($gps_a['programs']['items'])) : ?>
                <section aria-labelledby="gps-topic-prog-h">
                    <h2 id="gps-topic-prog-h" class="gps-catalog__h2"><?php echo esc_html($gps_a['programs']['title']); ?></h2>
                    <p class="gps-topic__note"><?php echo esc_html($gps_a['programs']['lead']); ?></p>
                    <div class="gps-topic__cards gps-topic__cards--static">
                        <?php foreach ($gps_a['programs']['items'] as $it) : ?>
                            <div class="gps-topic__card"><span class="gps-topic__card-title"><?php echo esc_html($it['title']); ?></span><span class="gps-topic__card-text"><?php echo esc_html($it['text']); ?></span></div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>
            <?php $gps_people($gps_d['team'], __('The team', 'gps-courses')); ?>
            <section class="gps-topic__band">
                <div>
                    <p class="gps-topic__band-title"><?php echo esc_html($gps_loc['venue']); ?></p>
                    <p><?php echo esc_html(implode(', ', array_filter([$gps_loc['street'], $gps_loc['city']]))); ?></p>
                </div>
                <a class="gps-topic__btn gps-topic__btn--gold" href="<?php echo esc_url(get_post_type_archive_link('gps_event') ?: home_url('/courses/')); ?>"><?php esc_html_e('See upcoming courses', 'gps-courses'); ?></a>
            </section>
            <?php $gps_faq($gps_d['faqs']); ?>

        <?php elseif ('archive' === $gps_t['kind']) : ?>
            <?php if ($gps_intro) : ?><div class="gps-topic__prose"><?php echo apply_filters('the_content', $gps_intro); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page content ?></div><?php endif; ?>
            <?php $gps_past($gps_d['past'], __('All past courses', 'gps-courses'), sprintf(_n('%d course', '%d courses', count($gps_d['past']), 'gps-courses'), count($gps_d['past'])) . ' · ' . Topic_Pages::pace_sentence()); ?>
            <?php if ($gps_d['upcoming']) : ?>
                <section aria-labelledby="gps-topic-up-h">
                    <h2 id="gps-topic-up-h" class="gps-catalog__h2"><?php esc_html_e('Upcoming courses', 'gps-courses'); ?></h2>
                    <div class="gps-catalog__grid">
                        <?php foreach ($gps_d['upcoming'] as $i => $c) : ?>
                            <?php Course_Catalog::render_card($c, $i); ?>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (!$gps_hub && $gps_d['related']) : ?>
            <nav class="gps-topic__related" aria-labelledby="gps-topic-rel-h">
                <h2 id="gps-topic-rel-h" class="gps-catalog__h2"><?php esc_html_e('Related topics', 'gps-courses'); ?></h2>
                <ul class="gps-topic__chips">
                    <?php foreach ($gps_d['related'] as $r) : ?>
                        <li><a href="<?php echo esc_url($r['url']); ?>"><?php echo esc_html($r['label']); ?></a></li>
                    <?php endforeach; ?>
                    <?php if ($gps_d['hub']) : ?><li><a href="<?php echo esc_url($gps_d['hub']); ?>"><?php esc_html_e('All topics', 'gps-courses'); ?></a></li><?php endif; ?>
                </ul>
            </nav>
        <?php endif; ?>
    </div>
</div>
</main>
<?php
get_footer();
