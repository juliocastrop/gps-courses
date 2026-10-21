<?php
/**
 * My Account › CE Credits & Certificates: totals per year, certificates and
 * the credit history. Rendered by Account_Tabs::render().
 *
 * @var array         $d        Account_Tabs::credits()
 * @var WP_User|null  $view_as  set when an administrator views a customer's tab
 */
defined('ABSPATH') || exit;

use GPSC\Account_Dashboard;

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
            <h2><?php esc_html_e('CE Credits & Certificates', 'gps-courses'); ?></h2>
            <p><?php esc_html_e('Credits are added when your certificate is issued after the course.', 'gps-courses'); ?></p>
        </div>
    </header>

    <section class="gps-dash__stats gps-tab__stats" aria-label="<?php esc_attr_e('Summary', 'gps-courses'); ?>">
        <div class="gps-stat gps-stat--navy">
            <span class="gps-stat__k"><?php esc_html_e('Total on record', 'gps-courses'); ?></span>
            <span class="gps-stat__v"><?php echo esc_html(call_user_func($num, $d['total'])); ?> <small><?php esc_html_e('credits', 'gps-courses'); ?></small></span>
        </div>
        <?php foreach (array_slice($d['years'], 0, 2) as $y) : ?>
            <div class="gps-stat">
                <span class="gps-stat__k"><?php echo (int) $y['year']; ?></span>
                <span class="gps-stat__v"><?php echo esc_html(call_user_func($num, $y['credits'])); ?> <small><?php esc_html_e('credits', 'gps-courses'); ?></small></span>
            </div>
        <?php endforeach; ?>
        <div class="gps-stat">
            <span class="gps-stat__k"><?php esc_html_e('Certificates', 'gps-courses'); ?></span>
            <span class="gps-stat__v"><?php echo (int) count($d['certificates']); ?></span>
        </div>
    </section>

    <section class="gps-panel" aria-labelledby="gps-certs-h">
        <div class="gps-panel__h">
            <h3 id="gps-certs-h"><?php esc_html_e('Certificates', 'gps-courses'); ?></h3>
        </div>
        <?php if ($d['certificates']) : ?>
            <ul class="gps-tab__rows">
                <?php foreach ($d['certificates'] as $c) : ?>
                    <li class="gps-tab__row">
                        <span class="gps-tab__cert-ic"><?php echo Account_Dashboard::icon('certificate'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG ?></span>
                        <div class="gps-tab__row-main">
                            <b><?php echo esc_html($c['title'] ?: __('Certificate', 'gps-courses')); ?></b>
                            <?php if ($c['date']) : ?><span><?php
                                /* translators: %s: date */
                                printf(esc_html__('Issued %s', 'gps-courses'), esc_html($c['date']));
                            ?></span><?php endif; ?>
                        </div>
                        <a class="gps-dbtn gps-dbtn--gold gps-tab__btn-sm" href="<?php echo esc_url($c['url']); ?>"><?php esc_html_e('Download PDF', 'gps-courses'); ?></a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else : ?>
            <p class="gps-tab__empty"><?php esc_html_e('Your certificates appear here after each course you attend.', 'gps-courses'); ?></p>
        <?php endif; ?>
    </section>

    <section class="gps-panel" aria-labelledby="gps-ledger-h">
        <div class="gps-panel__h"><h3 id="gps-ledger-h"><?php esc_html_e('Credit history', 'gps-courses'); ?></h3></div>
        <?php if ($d['ledger']) : ?>
            <div class="gps-tab__table-wrap">
                <table class="gps-tab__table">
                    <thead>
                        <tr>
                            <th scope="col"><?php esc_html_e('Date', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Course', 'gps-courses'); ?></th>
                            <th scope="col"><?php esc_html_e('Type', 'gps-courses'); ?></th>
                            <th scope="col" class="is-num"><?php esc_html_e('Credits', 'gps-courses'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($d['ledger'] as $e) : ?>
                            <tr>
                                <td class="is-date"><?php echo esc_html($e['date']); ?></td>
                                <td>
                                    <?php if ($e['url']) : ?><a href="<?php echo esc_url($e['url']); ?>"><?php echo esc_html($e['title']); ?></a><?php else : ?><?php echo esc_html($e['title'] ?: '—'); ?><?php endif; ?>
                                    <?php if ('' !== $e['notes']) : ?><small><?php echo esc_html($e['notes']); ?></small><?php endif; ?>
                                </td>
                                <td><span class="gps-tab__status is-<?php echo esc_attr($e['type']); ?>"><?php echo esc_html($e['label']); ?></span></td>
                                <td class="is-num"><?php echo esc_html(($e['credits'] > 0 ? '+' : '') . call_user_func($num, $e['credits'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else : ?>
            <div class="gps-panel--empty gps-tab__empty-row">
                <p class="gps-tab__empty"><?php esc_html_e('No CE credits yet. They are added when your first certificate is issued.', 'gps-courses'); ?></p>
                <a class="gps-dbtn gps-dbtn--navy" href="<?php echo esc_url($d['courses_url']); ?>"><?php esc_html_e('Find a course', 'gps-courses'); ?></a>
            </div>
        <?php endif; ?>
    </section>
</div>
