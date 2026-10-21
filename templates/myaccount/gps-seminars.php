<?php
/**
 * My Account › Monthly Seminars: progress, next session, every session's
 * status and single-session tickets. Rendered by Account_Tabs::render().
 *
 * @var array         $d        Account_Tabs::seminars()
 * @var WP_User|null  $view_as  set when an administrator views a customer's tab
 */
defined('ABSPATH') || exit;

use GPSC\Account_Dashboard;

$num    = [Account_Dashboard::class, 'num'];
$labels = [
    'attended' => __('Attended', 'gps-courses'),
    'makeup'   => __('Attended (make-up)', 'gps-courses'),
    'missed'   => __('Missed', 'gps-courses'),
    'closed'   => __('Not attended', 'gps-courses'),
    'next'     => __('Next', 'gps-courses'),
    'upcoming' => __('Upcoming', 'gps-courses'),
    'before'   => __('Before you joined', 'gps-courses'),
];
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
            <h2><?php esc_html_e('Monthly Seminars', 'gps-courses'); ?></h2>
            <p><?php esc_html_e('Your 10-session program: attendance, CE credits and what comes next.', 'gps-courses'); ?></p>
        </div>
    </header>

    <?php if (!$d['registrations'] && !$d['singles']) : ?>
        <section class="gps-panel gps-panel--empty">
            <div>
                <h3><?php esc_html_e('You are not enrolled in the Monthly Seminars', 'gps-courses'); ?></h3>
                <p><?php esc_html_e('Ten sessions of literature review, case discussions and treatment planning, with 2 CE credits each.', 'gps-courses'); ?></p>
            </div>
            <?php if ($d['seminar_url']) : ?>
                <a class="gps-dbtn gps-dbtn--navy" href="<?php echo esc_url($d['seminar_url']); ?>"><?php esc_html_e('See the program', 'gps-courses'); ?></a>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php foreach ($d['registrations'] as $r) : ?>
        <section class="gps-tab__progress" aria-label="<?php esc_attr_e('Your progress', 'gps-courses'); ?>">
            <div class="gps-tab__progress-main">
                <span class="gps-tab__eyebrow"><?php echo esc_html($r['title'] ?: __('Monthly Seminars', 'gps-courses')); ?><?php if ($r['enrolled']) : ?> · <?php
                    /* translators: %s: date */
                    printf(esc_html__('enrolled %s', 'gps-courses'), esc_html($r['enrolled']));
                ?><?php endif; ?></span>
                <strong><?php
                    /* translators: 1: sessions attended, 2: total sessions */
                    printf(esc_html__('%1$d of %2$d sessions', 'gps-courses'), (int) $r['completed'], (int) $r['total']);
                ?></strong>
                <span class="gps-tab__bar" role="img" aria-label="<?php echo esc_attr(sprintf(__('%1$d of %2$d sessions attended', 'gps-courses'), (int) $r['completed'], (int) $r['total'])); ?>">
                    <?php foreach ($r['dots'] as $st) : ?><i class="is-<?php echo esc_attr($st); ?>"></i><?php endforeach; ?>
                </span>
                <span class="gps-tab__legend"><i class="is-attended"></i><?php esc_html_e('Attended', 'gps-courses'); ?> <i class="is-missed"></i><?php esc_html_e('Missed', 'gps-courses'); ?> <i class="is-upcoming"></i><?php esc_html_e('Coming up', 'gps-courses'); ?></span>
            </div>
            <dl class="gps-tab__facts">
                <div><dt><?php esc_html_e('CE credits', 'gps-courses'); ?></dt><dd><?php echo esc_html(call_user_func($num, $r['credits'])); ?> <small>/ <?php echo esc_html(call_user_func($num, $r['max_credits'])); ?></small></dd></div>
                <div><dt><?php esc_html_e('Make-up session', 'gps-courses'); ?></dt><dd class="gps-tab__fact-sm"><?php echo $r['makeup_used'] ? esc_html__('Used', 'gps-courses') : esc_html__('1 available', 'gps-courses'); ?></dd></div>
                <?php if ('active' === $r['status']) : ?>
                    <div><dt><?php esc_html_e('Next certificate', 'gps-courses'); ?></dt><dd class="gps-tab__fact-sm"><?php echo esc_html($r['next_cert']); ?></dd></div>
                <?php endif; ?>
                <div><dt><?php esc_html_e('Status', 'gps-courses'); ?></dt><dd class="gps-tab__fact-sm"><?php
                    echo 'completed' === $r['status'] ? esc_html__('Completed', 'gps-courses') : ('on_hold' === $r['status'] ? esc_html__('On hold', 'gps-courses') : esc_html__('Active', 'gps-courses'));
                ?></dd></div>
            </dl>
        </section>

        <?php if ($r['missed'] > 0 && !$r['makeup_used'] && 'active' === $r['status']) : ?>
            <div class="gps-dalert gps-dalert--warn">
                <span class="gps-dalert__ic"><?php echo Account_Dashboard::icon('warning'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG ?></span>
                <span><b><?php esc_html_e('You missed a session.', 'gps-courses'); ?></b> <?php esc_html_e('You can make up one session per program. Write to us and we will schedule it.', 'gps-courses'); ?></span>
                <a href="<?php echo esc_url('mailto:' . $d['help_email'] . '?subject=' . rawurlencode(__('Monthly Seminars make-up session', 'gps-courses'))); ?>"><?php esc_html_e('Contact us', 'gps-courses'); ?></a>
            </div>
        <?php endif; ?>

        <?php if ($r['next']) :
            $n = $r['next'];
            $ts = strtotime($n['date']); ?>
            <section class="gps-panel" aria-labelledby="gps-sem-next-<?php echo (int) $r['id']; ?>">
                <div class="gps-panel__h"><h3 id="gps-sem-next-<?php echo (int) $r['id']; ?>"><?php esc_html_e('Next session', 'gps-courses'); ?></h3></div>
                <div class="gps-next">
                    <div class="gps-next__date">
                        <span class="gps-next__m"><?php echo esc_html(strtoupper(date_i18n('M', $ts))); ?></span>
                        <span class="gps-next__d"><?php echo esc_html(date_i18n('j', $ts)); ?></span>
                        <span class="gps-next__w"><?php echo esc_html(date_i18n('D', $ts)); ?></span>
                    </div>
                    <div class="gps-next__info">
                        <h3 class="gps-tab__title"><?php
                            /* translators: 1: session number, 2: topic */
                            echo esc_html(sprintf(__('Session %1$d%2$s', 'gps-courses'), $n['n'], $n['topic'] ? ' · ' . $n['topic'] : ''));
                        ?></h3>
                        <div class="gps-next__meta">
                            <span><?php echo Account_Dashboard::icon('clock'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG ?><?php echo esc_html($n['when']); ?></span>
                            <span><?php echo Account_Dashboard::icon('pin'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG ?><?php echo esc_html($n['location']); ?></span>
                        </div>
                        <div class="gps-chips gps-chips--static"><span class="gps-tag gps-tag--gold"><?php esc_html_e('2 CE credits', 'gps-courses'); ?></span></div>
                    </div>
                    <?php if ($r['qr']) : ?>
                        <div class="gps-next__qr">
                            <img src="<?php echo esc_url($r['qr']); ?>" alt="<?php esc_attr_e('Seminar check-in QR code', 'gps-courses'); ?>" width="112" height="112" loading="lazy">
                            <span><?php esc_html_e('Same code every session', 'gps-courses'); ?></span>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="gps-next__acts">
                    <a class="gps-dbtn gps-dbtn--line" href="<?php echo esc_url($n['calendar']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Add to calendar', 'gps-courses'); ?></a>
                    <?php if ($r['url']) : ?>
                        <a class="gps-tab__link" href="<?php echo esc_url($r['url']); ?>"><?php esc_html_e('Program details', 'gps-courses'); ?> <span aria-hidden="true">→</span></a>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($r['sessions']) : ?>
            <section class="gps-panel" aria-labelledby="gps-sem-list-<?php echo (int) $r['id']; ?>">
                <div class="gps-panel__h"><h3 id="gps-sem-list-<?php echo (int) $r['id']; ?>"><?php esc_html_e('Sessions', 'gps-courses'); ?></h3></div>
                <ol class="gps-tab__rows gps-tab__sessions">
                    <?php foreach ($r['sessions'] as $s) : ?>
                        <li class="gps-tab__row is-<?php echo esc_attr($s['status']); ?>">
                            <span class="gps-tab__num" aria-hidden="true"><?php echo (int) $s['n']; ?></span>
                            <div class="gps-tab__row-main">
                                <b><?php echo esc_html($s['topic'] ?: sprintf(__('Session %d', 'gps-courses'), $s['n'])); ?></b>
                                <span><?php echo esc_html($s['when']); ?></span>
                            </div>
                            <span class="gps-tab__status is-<?php echo esc_attr($s['status']); ?>"><?php
                                $label = isset($labels[$s['status']]) ? $labels[$s['status']] : '';
                                if (in_array($s['status'], ['attended', 'makeup'], true) && $s['credits'] > 0) {
                                    /* translators: 1: status, 2: credits */
                                    $label = sprintf(__('%1$s · %2$s CE', 'gps-courses'), $label, call_user_func($num, $s['credits']));
                                }
                                echo esc_html($label);
                            ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </section>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($d['singles']) : ?>
        <section class="gps-panel" aria-labelledby="gps-sem-singles">
            <div class="gps-panel__h"><h3 id="gps-sem-singles"><?php esc_html_e('Single-session tickets', 'gps-courses'); ?></h3></div>
            <ul class="gps-tab__rows">
                <?php foreach ($d['singles'] as $t) : ?>
                    <li class="gps-tab__row">
                        <div class="gps-tab__row-main">
                            <b><?php
                                /* translators: 1: session number, 2: topic */
                                echo esc_html(sprintf(__('Session %1$d%2$s', 'gps-courses'), $t['n'], $t['topic'] ? ' · ' . $t['topic'] : ''));
                            ?></b>
                            <span><?php echo esc_html(implode(' · ', array_filter([$t['when'], $t['ce'] > 0 ? sprintf(__('%s CE', 'gps-courses'), call_user_func($num, $t['ce'])) : '', sprintf(__('Ticket %s', 'gps-courses'), $t['code'])]))); ?></span>
                        </div>
                        <?php if ($t['checked']) : ?>
                            <span class="gps-tab__status is-attended"><?php esc_html_e('Attended', 'gps-courses'); ?></span>
                        <?php elseif ($t['past']) : ?>
                            <span class="gps-tab__status is-closed"><?php esc_html_e('Not attended', 'gps-courses'); ?></span>
                        <?php else : ?>
                            <span class="gps-tab__status is-next"><?php esc_html_e('Confirmed', 'gps-courses'); ?></span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
</div>
