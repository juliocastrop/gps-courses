<?php
/**
 * My Account › My Courses: upcoming tickets (QR, calendar, directions) and
 * past courses (check-in, certificate). Rendered by Account_Tabs::render().
 *
 * @var array         $d        Account_Tabs::courses()
 * @var WP_User|null  $view_as  set when an administrator views a customer's tab
 */
defined('ABSPATH') || exit;

use GPSC\Account_Dashboard;
use GPSC\Account_Tabs;

$num = [Account_Dashboard::class, 'num'];
?>
<div class="gps-dash gps-tab" id="gps-dash">
    <?php if (!empty($view_as)) : ?>
        <p class="gps-tab__viewas"><?php
            /* translators: 1: name, 2: email */
            printf(esc_html__('Viewing as %1$s (%2$s). Read-only preview for administrators.', 'gps-courses'), esc_html($view_as->display_name), esc_html($view_as->user_email));
        ?></p>
    <?php endif; ?>

    <header class="gps-tab__head">
        <div>
            <h2><?php esc_html_e('My Courses', 'gps-courses'); ?></h2>
            <p><?php esc_html_e('Your tickets, check-ins and certificates, course by course.', 'gps-courses'); ?></p>
        </div>
        <?php if ($d['upcoming'] && $d['past']) : ?>
            <nav class="gps-tab__switch" aria-label="<?php esc_attr_e('Jump to', 'gps-courses'); ?>">
                <a href="#gps-upcoming"><?php
                    /* translators: %d: number of courses */
                    printf(esc_html__('Upcoming · %d', 'gps-courses'), count($d['upcoming']));
                ?></a>
                <a href="#gps-past"><?php
                    /* translators: %d: number of courses */
                    printf(esc_html__('Past · %d', 'gps-courses'), count($d['past']));
                ?></a>
            </nav>
        <?php endif; ?>
    </header>

    <?php if (!$d['upcoming'] && !$d['past']) : ?>
        <section class="gps-panel gps-panel--empty">
            <div>
                <h3><?php esc_html_e('No courses yet', 'gps-courses'); ?></h3>
                <p><?php esc_html_e('When you register for a course, your ticket, schedule and directions show up here.', 'gps-courses'); ?></p>
            </div>
            <a class="gps-dbtn gps-dbtn--navy" href="<?php echo esc_url($d['courses_url']); ?>"><?php esc_html_e('Find a course', 'gps-courses'); ?></a>
        </section>
    <?php endif; ?>

    <?php if ($d['upcoming']) : ?>
        <div id="gps-upcoming" class="gps-tab__stack">
            <?php foreach ($d['upcoming'] as $c) :
                $s = $c['start'] ? strtotime($c['start']) : 0;
                $e = $c['end'] ? strtotime($c['end']) : $s;
                $multi = $s && $e > $s; ?>
                <section class="gps-panel gps-tab__ticket" aria-label="<?php echo esc_attr($c['title']); ?>">
                    <div class="gps-next<?php echo $s ? '' : ' gps-next--nodate'; ?>">
                        <?php if ($s) : ?>
                            <div class="gps-next__date">
                                <span class="gps-next__m"><?php echo esc_html(strtoupper(date_i18n('M', $s))); ?></span>
                                <span class="gps-next__d<?php echo $multi && date('m', $s) !== date('m', $e) ? ' is-long' : ''; ?>"><?php echo esc_html(date_i18n('j', $s) . ($multi ? '–' . date_i18n(date('m', $s) === date('m', $e) ? 'j' : 'M j', $e) : '')); ?></span>
                                <span class="gps-next__w"><?php echo esc_html(date_i18n('Y', $s)); ?></span>
                            </div>
                        <?php endif; ?>
                        <div class="gps-next__info">
                            <h3 class="gps-tab__title"><?php if ($c['url']) : ?><a href="<?php echo esc_url($c['url']); ?>"><?php echo esc_html($c['title']); ?></a><?php else : ?><?php echo esc_html($c['title']); ?><?php endif; ?></h3>
                            <div class="gps-next__meta">
                                <?php if ($c['start_time'] && $s) : ?>
                                    <span><?php echo Account_Dashboard::icon('clock'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG ?>
                                        <?php
                                        $t1 = date_i18n(get_option('time_format'), strtotime($c['start'] . ' ' . $c['start_time']));
                                        $t2 = $c['end_time'] ? date_i18n(get_option('time_format'), strtotime($c['start'] . ' ' . $c['end_time'])) : '';
                                        echo esc_html($t1 . ($t2 ? ' – ' . $t2 : '') . ($multi ? ' ' . __('each day', 'gps-courses') : ''));
                                        ?>
                                    </span>
                                <?php endif; ?>
                                <?php if ($c['location']) : ?>
                                    <span><?php echo Account_Dashboard::icon('pin'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG ?><?php echo esc_html($c['location']); ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="gps-chips gps-chips--static">
                                <span class="gps-tag gps-tag--ok"><?php echo $c['checked_in'] ? esc_html__('Checked in', 'gps-courses') : esc_html__('Ticket confirmed', 'gps-courses'); ?></span>
                                <?php if ($c['ce'] > 0) : ?>
                                    <span class="gps-tag gps-tag--gold"><?php
                                        /* translators: %s: credits */
                                        printf(esc_html__('%s CE credits', 'gps-courses'), esc_html(call_user_func($num, $c['ce'])));
                                    ?></span>
                                <?php endif; ?>
                                <?php if (null !== $c['days'] && $c['days'] > 1) : ?>
                                    <span class="gps-tab__soon"><?php
                                        /* translators: %d: days */
                                        printf(esc_html__('In %d days', 'gps-courses'), (int) $c['days']);
                                    ?></span>
                                <?php elseif (null !== $c['days'] && 1 === $c['days']) : ?>
                                    <span class="gps-tab__soon"><?php esc_html_e('Tomorrow', 'gps-courses'); ?></span>
                                <?php elseif (null !== $c['days'] && $c['days'] <= 0) : ?>
                                    <span class="gps-tab__soon"><?php esc_html_e('Today', 'gps-courses'); ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if ($c['attendee']) : ?>
                                <p class="gps-tab__attendee"><?php
                                    /* translators: %s: attendee name */
                                    printf($c['for_other'] ? esc_html__('Bought for %s', 'gps-courses') : esc_html__('Attendee: %s', 'gps-courses'), esc_html($c['attendee']));
                                ?></p>
                            <?php endif; ?>
                        </div>
                        <?php if ($c['qr']) : ?>
                            <a class="gps-next__qr" href="<?php echo esc_url($c['ticket_url']); ?>">
                                <img src="<?php echo esc_url($c['qr']); ?>" alt="<?php esc_attr_e('Ticket QR code', 'gps-courses'); ?>" width="112" height="112" loading="lazy">
                                <span><?php echo esc_html($c['code']); ?></span>
                            </a>
                        <?php endif; ?>
                    </div>
                    <div class="gps-next__acts">
                        <a class="gps-dbtn gps-dbtn--navy" href="<?php echo esc_url($c['ticket_url']); ?>"><?php esc_html_e('Download ticket (PDF)', 'gps-courses'); ?></a>
                        <?php if ($c['calendar']) : ?>
                            <a class="gps-dbtn gps-dbtn--line" href="<?php echo esc_url($c['calendar']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Add to calendar', 'gps-courses'); ?></a>
                        <?php endif; ?>
                        <?php if ($c['directions']) : ?>
                            <a class="gps-dbtn gps-dbtn--line" href="<?php echo esc_url($c['directions']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Get directions', 'gps-courses'); ?></a>
                        <?php endif; ?>
                        <?php if ($c['url']) : ?>
                            <a class="gps-tab__link" href="<?php echo esc_url($c['url']); ?>"><?php esc_html_e('Course page', 'gps-courses'); ?> <span aria-hidden="true">→</span></a>
                        <?php endif; ?>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($d['past']) : ?>
        <section class="gps-panel" id="gps-past" aria-labelledby="gps-past-h">
            <div class="gps-panel__h"><h3 id="gps-past-h"><?php esc_html_e('Past courses', 'gps-courses'); ?></h3></div>
            <ul class="gps-tab__rows">
                <?php foreach ($d['past'] as $c) : ?>
                    <li class="gps-tab__row">
                        <div class="gps-tab__row-main">
                            <b><?php if ($c['url']) : ?><a href="<?php echo esc_url($c['url']); ?>"><?php echo esc_html($c['title']); ?></a><?php else : ?><?php echo esc_html($c['title']); ?><?php endif; ?></b>
                            <span><?php
                                $bits = [$c['when']];
                                if ($c['checked_in']) {
                                    /* translators: %s: date and time */
                                    $bits[] = sprintf(__('Checked in %s', 'gps-courses'), date_i18n('M j, ' . get_option('time_format'), strtotime($c['checked_in'])));
                                } else {
                                    $bits[] = __('No check-in recorded', 'gps-courses');
                                }
                                if ($c['for_other'] && $c['attendee']) {
                                    /* translators: %s: attendee name */
                                    $bits[] = sprintf(__('Attendee: %s', 'gps-courses'), $c['attendee']);
                                }
                                echo esc_html(implode(' · ', array_filter($bits)));
                            ?></span>
                        </div>
                        <?php if ($c['checked_in']) : ?>
                            <span class="gps-tag gps-tag--ok"><?php
                                echo $c['ce'] > 0
                                    /* translators: %s: credits */
                                    ? esc_html(sprintf(__('Attended · %s CE', 'gps-courses'), call_user_func($num, $c['ce'])))
                                    : esc_html__('Attended', 'gps-courses');
                            ?></span>
                            <?php if ($c['cert_url']) : ?>
                                <a class="gps-dbtn gps-dbtn--gold gps-tab__btn-sm" href="<?php echo esc_url($c['cert_url']); ?>"><?php esc_html_e('Download certificate', 'gps-courses'); ?></a>
                            <?php elseif ($c['cert_other']) : ?>
                                <span class="gps-tab__muted-pill"><?php esc_html_e('Certificate sent to the attendee', 'gps-courses'); ?></span>
                            <?php else : ?>
                                <span class="gps-tab__muted-pill"><?php esc_html_e('Certificate in preparation', 'gps-courses'); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($c['review'])) : // Course reviews (Reviews::account_item) ?>
                                <?php if ('rate' === $c['review']['state']) : ?>
                                    <a class="gps-dbtn gps-dbtn--line gps-tab__btn-sm gps-tab__rate" href="<?php echo esc_url($c['review']['url']); ?>"><span aria-hidden="true">★</span> <?php esc_html_e('Rate this course', 'gps-courses'); ?><span class="screen-reader-text">: <?php echo esc_html($c['title']); ?></span></a>
                                <?php else : ?>
                                    <span class="gps-tab__review">
                                        <span class="gps-tab__stars" role="img" aria-label="<?php echo esc_attr(sprintf(/* translators: %d: stars */ __('%d out of 5 stars', 'gps-courses'), $c['review']['overall'])); ?>"><span aria-hidden="true"><?php echo esc_html(str_repeat('★', $c['review']['overall'])); ?></span><span class="gps-tab__stars-off" aria-hidden="true"><?php echo esc_html(str_repeat('★', 5 - $c['review']['overall'])); ?></span></span>
                                        <?php esc_html_e('Your review', 'gps-courses'); ?> ·
                                        <span class="gps-tag <?php echo 'published' === $c['review']['status'] ? 'gps-tag--ok' : ('pending' === $c['review']['status'] ? 'gps-tag--warn' : ''); ?>"><?php echo esc_html(\GPSC\Reviews::status_label($c['review']['status'])); ?></span>
                                    </span>
                                    <a class="gps-tab__link" href="<?php echo esc_url($c['review']['url']); ?>"><?php esc_html_e('Edit review', 'gps-courses'); ?><span class="screen-reader-text">: <?php echo esc_html($c['title']); ?></span></a>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php else : ?>
                            <span class="gps-tag gps-tag--warn"><?php esc_html_e('Not attended', 'gps-courses'); ?></span>
                            <a class="gps-tab__link" href="<?php echo esc_url('mailto:' . $d['help_email'] . '?subject=' . rawurlencode($c['title'])); ?>"><?php esc_html_e('Contact us', 'gps-courses'); ?></a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <section class="gps-tab__note">
        <div>
            <b><?php esc_html_e('Bought a ticket for someone else?', 'gps-courses'); ?></b>
            <span><?php esc_html_e('The CE credits and the certificate are issued in the attendee\'s name. Your order keeps the purchase details.', 'gps-courses'); ?></span>
        </div>
        <a class="gps-tab__link" href="<?php echo esc_url($d['orders_url']); ?>"><?php esc_html_e('View orders', 'gps-courses'); ?> <span aria-hidden="true">→</span></a>
    </section>
</div>
