<?php
/**
 * Course review page (/review/<token>/), served by Review_Page::template()
 * inside the theme (site header and footer). States: form (new or edit),
 * thanks, removed, expired, ineligible, invalid. Styles: gps-reviews.css.
 */
defined('ABSPATH') || exit;

use GPSC\Review_Page;

$d = Review_Page::data();
$v = $d['values'];
$e = $d['errors'];
$err_id = function ($key) { return 'gps-rvp-err-' . sanitize_html_class($key); };

get_header();
?>
<main id="content" class="gps-rvp gps-rvp--<?php echo esc_attr($d['view']); ?>">

<?php if ('form' === $d['view']) : ?>

    <header class="gps-rvp-hero">
        <div class="gps-rvp-hero__inner">
            <p class="gps-rvp-eyebrow"><?php echo $d['editing'] ? esc_html__('Edit your review', 'gps-courses') : esc_html__('Your review', 'gps-courses'); ?></p>
            <h1 class="gps-rvp-hero__title"><?php echo esc_html($d['course']); ?></h1>
            <p class="gps-rvp-hero__line"><?php
                $bits = [];
                if ($d['attended']) {
                    /* translators: %s: month and year */
                    $bits[] = sprintf(__('%s edition', 'gps-courses'), $d['attended']);
                }
                if ($d['full_name']) {
                    /* translators: %s: name */
                    $bits[] = sprintf(__('Reviewing as %s', 'gps-courses'), $d['full_name']);
                }
                $bits[] = __('✓ Verified attendee', 'gps-courses');
                echo esc_html(implode(' · ', $bits));
            ?></p>
        </div>
    </header>

    <div class="gps-rvp-main">
        <form class="gps-rvp-form" method="post" action="<?php echo esc_url($d['action']); ?>" novalidate data-gps-rv-form>
            <input type="hidden" name="_gps_rv_nonce" value="<?php echo esc_attr($d['nonce']); ?>">
            <input type="hidden" name="gps_rv_op" value="submit">

            <?php if ($e) : ?>
                <div class="gps-rvp-alert" role="alert" tabindex="-1" data-gps-rv-alert>
                    <strong><?php esc_html_e('Please check your review:', 'gps-courses'); ?></strong>
                    <ul>
                        <?php foreach ($e as $key => $msg) : ?>
                            <li><?php if ('form' !== $key) : ?><a href="#<?php echo esc_attr('gps-rvp-f-' . $key); ?>"><?php echo esc_html($msg); ?></a><?php else : ?><?php echo esc_html($msg); ?><?php endif; ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php elseif ($d['editing'] && 'published' === $d['review']->status) : ?>
                <p class="gps-rvp-note"><?php esc_html_e('Your review is published. If you change it, our team checks it again before it shows.', 'gps-courses'); ?></p>
            <?php elseif ($d['editing'] && 'pending' === $d['review']->status) : ?>
                <p class="gps-rvp-note"><?php esc_html_e('Your review is waiting for approval. You can still change it.', 'gps-courses'); ?></p>
            <?php endif; ?>

            <fieldset class="gps-rvp-stars" id="gps-rvp-f-overall"<?php echo isset($e['overall']) ? ' aria-describedby="' . esc_attr($err_id('overall')) . '"' : ''; ?>>
                <legend class="gps-rvp-legend"><?php esc_html_e('Overall rating', 'gps-courses'); ?> <span class="gps-rvp-req" aria-hidden="true">*</span><span class="gps-sr"><?php esc_html_e('(required)', 'gps-courses'); ?></span></legend>
                <div class="gps-rvp-stars__row" data-gps-rv-stars>
                    <?php foreach ([1, 2, 3, 4, 5] as $n) :
                        $on = $n <= (int) $v['overall']; ?>
                        <input class="gps-rvp-stars__input" type="radio" name="overall" id="gps-rvp-star-<?php echo (int) $n; ?>" value="<?php echo (int) $n; ?>"<?php checked((int) $v['overall'], $n); ?> required>
                        <label class="gps-rvp-stars__star<?php echo $on ? ' is-on' : ''; ?>" for="gps-rvp-star-<?php echo (int) $n; ?>" data-label="<?php echo esc_attr($d['labels'][$n]); ?>">
                            <span aria-hidden="true">★</span>
                            <span class="gps-sr"><?php echo esc_html(sprintf(/* translators: 1: number of stars, 2: label */ _n('%1$d star, %2$s', '%1$d stars, %2$s', $n, 'gps-courses'), $n, $d['labels'][$n])); ?></span>
                        </label>
                    <?php endforeach; ?>
                    <span class="gps-rvp-stars__label" aria-hidden="true" data-gps-rv-starlabel><?php echo (int) $v['overall'] ? esc_html($d['labels'][(int) $v['overall']]) : ''; ?></span>
                </div>
                <?php if (isset($e['overall'])) : ?><p class="gps-rvp-error" id="<?php echo esc_attr($err_id('overall')); ?>"><?php echo esc_html($e['overall']); ?></p><?php endif; ?>
            </fieldset>

            <?php if ($d['aspects']) : ?>
                <div class="gps-rvp-aspects">
                    <?php foreach ($d['aspects'] as $id => $a) :
                        $fid = 'gps-rvp-f-aspect-' . $id;
                        $cur = isset($v['aspects'][$id]) ? (int) $v['aspects'][$id] : 0; ?>
                        <div class="gps-rvp-field">
                            <label for="<?php echo esc_attr($fid); ?>"><?php echo esc_html($a['name']); ?><?php if ($a['required']) : ?> <span class="gps-rvp-req" aria-hidden="true">*</span><?php else : ?> <span class="gps-rvp-opt"><?php esc_html_e('Optional', 'gps-courses'); ?></span><?php endif; ?></label>
                            <select id="<?php echo esc_attr($fid); ?>" name="aspects[<?php echo esc_attr($id); ?>]"<?php echo $a['required'] ? ' required' : ''; ?><?php echo isset($e['aspect-' . $id]) ? ' aria-invalid="true" aria-describedby="' . esc_attr($err_id('aspect-' . $id)) . '"' : ''; ?>>
                                <option value=""><?php esc_html_e('Choose…', 'gps-courses'); ?></option>
                                <?php foreach ($d['labels'] as $n => $label) : ?>
                                    <option value="<?php echo (int) $n; ?>"<?php selected($cur, $n); ?>><?php echo esc_html($n . ' · ' . $label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if (isset($e['aspect-' . $id])) : ?><p class="gps-rvp-error" id="<?php echo esc_attr($err_id('aspect-' . $id)); ?>"><?php echo esc_html($e['aspect-' . $id]); ?></p><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="gps-rvp-field gps-rvp-field--big">
                <label for="gps-rvp-f-title"><?php esc_html_e('Title of your review', 'gps-courses'); ?> <span class="gps-rvp-opt"><?php esc_html_e('Optional', 'gps-courses'); ?></span></label>
                <input type="text" id="gps-rvp-f-title" name="title" maxlength="<?php echo (int) \GPSC\Reviews::MAX_TITLE; ?>" value="<?php echo esc_attr($v['title']); ?>" placeholder="<?php esc_attr_e('e.g. Clear protocol I used the next week', 'gps-courses'); ?>">
            </div>

            <div class="gps-rvp-field gps-rvp-field--big">
                <label for="gps-rvp-f-body"><?php esc_html_e('Your review', 'gps-courses'); ?> <span class="gps-rvp-req" aria-hidden="true">*</span><span class="gps-sr"><?php esc_html_e('(required)', 'gps-courses'); ?></span></label>
                <p class="gps-rvp-help" id="gps-rvp-body-help"><?php esc_html_e('What was most useful? What did you change in your practice? Anything we should improve?', 'gps-courses'); ?></p>
                <textarea id="gps-rvp-f-body" name="body" rows="7" required minlength="<?php echo (int) \GPSC\Reviews::MIN_BODY; ?>" maxlength="<?php echo (int) \GPSC\Reviews::MAX_BODY; ?>" aria-describedby="gps-rvp-body-help gps-rvp-body-count<?php echo isset($e['body']) ? ' ' . esc_attr($err_id('body')) : ''; ?>"<?php echo isset($e['body']) ? ' aria-invalid="true"' : ''; ?> data-gps-rv-body><?php echo esc_textarea($v['body']); ?></textarea>
                <p class="gps-rvp-count" id="gps-rvp-body-count" aria-live="polite" data-gps-rv-count data-min="<?php echo (int) \GPSC\Reviews::MIN_BODY; ?>" data-max="<?php echo (int) \GPSC\Reviews::MAX_BODY; ?>"><?php
                    /* translators: 1: minimum, 2: maximum characters */
                    echo esc_html(sprintf(__('At least %1$d characters, up to %2$d.', 'gps-courses'), \GPSC\Reviews::MIN_BODY, \GPSC\Reviews::MAX_BODY));
                ?></p>
                <?php if (isset($e['body'])) : ?><p class="gps-rvp-error" id="<?php echo esc_attr($err_id('body')); ?>"><?php echo esc_html($e['body']); ?></p><?php endif; ?>
            </div>

            <fieldset class="gps-rvp-choice" id="gps-rvp-f-recommend">
                <legend class="gps-rvp-legend gps-rvp-legend--sm"><?php esc_html_e('Would you recommend this course to a colleague?', 'gps-courses'); ?></legend>
                <div class="gps-rvp-choice__row">
                    <?php foreach (['yes' => __('Yes', 'gps-courses'), 'no' => __('No', 'gps-courses')] as $val => $label) : ?>
                        <label class="gps-rvp-pillopt"><input type="radio" name="recommend" value="<?php echo esc_attr($val); ?>"<?php checked($v['recommend'], $val); ?>> <span><?php echo esc_html($label); ?></span></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <fieldset class="gps-rvp-display" id="gps-rvp-f-display"<?php echo isset($e['display']) ? ' aria-describedby="' . esc_attr($err_id('display')) . '"' : ''; ?>>
                <legend class="gps-rvp-legend gps-rvp-legend--sm"><?php esc_html_e('How your name appears', 'gps-courses'); ?></legend>
                <?php foreach ($d['options'] as $mode => $opt) :
                    if ('anon' === $mode) {
                        $text = __('"A verified attendee" (no name)', 'gps-courses');
                    } elseif ('short' === $mode) {
                        /* translators: %s: name, e.g. Dr. Maria G. */
                        $text = sprintf(__('%s only', 'gps-courses'), $opt[0]);
                    } else {
                        $text = $opt[0] . ' · ' . $opt[1];
                    } ?>
                    <label class="gps-rvp-radio"><input type="radio" name="display_mode" value="<?php echo esc_attr($mode); ?>"<?php checked($v['display_mode'], $mode); ?>> <span><?php echo esc_html($text); ?></span></label>
                <?php endforeach; ?>
                <?php if (isset($e['display'])) : ?><p class="gps-rvp-error" id="<?php echo esc_attr($err_id('display')); ?>"><?php echo esc_html($e['display']); ?></p><?php endif; ?>
            </fieldset>

            <div class="gps-rvp-consent" id="gps-rvp-f-consent">
                <label class="gps-rvp-check"><input type="checkbox" name="consent" value="1" required<?php checked(!empty($v['consent'])); ?><?php echo isset($e['consent']) ? ' aria-invalid="true" aria-describedby="' . esc_attr($err_id('consent')) . '"' : ''; ?>>
                    <span><?php echo esc_html(sprintf(
                        /* translators: %s: company name */
                        __('I allow %s to publish this review on its website and in course materials. GPS may reply publicly. I can edit or remove it from My Account.', 'gps-courses'),
                        $d['company']
                    )); ?></span></label>
                <?php if (isset($e['consent'])) : ?><p class="gps-rvp-error" id="<?php echo esc_attr($err_id('consent')); ?>"><?php echo esc_html($e['consent']); ?></p><?php endif; ?>
            </div>

            <div class="gps-rvp-foot">
                <p class="gps-rvp-help"><?php esc_html_e('Reviews are checked by our team before they appear (usually within 2 business days).', 'gps-courses'); ?></p>
                <button type="submit" class="gps-rvp-btn gps-rvp-btn--primary"><?php echo $d['editing'] ? esc_html__('Save changes', 'gps-courses') : esc_html__('Submit review', 'gps-courses'); ?></button>
            </div>
        </form>

        <?php if ($d['editing']) : ?>
            <form class="gps-rvp-remove" method="post" action="<?php echo esc_url($d['action']); ?>" data-gps-rv-remove>
                <input type="hidden" name="_gps_rv_nonce" value="<?php echo esc_attr($d['nonce']); ?>">
                <input type="hidden" name="gps_rv_op" value="remove">
                <button type="submit" class="gps-rvp-linkbtn"><?php esc_html_e('Remove my review', 'gps-courses'); ?></button>
            </form>
        <?php endif; ?>
    </div>

<?php elseif ('thanks' === $d['view']) : ?>

    <div class="gps-rvp-center">
        <div class="gps-rvp-card gps-rvp-thanks">
            <div class="gps-rvp-check-icon" aria-hidden="true">✓</div>
            <h1 class="gps-rvp-card__title"><?php echo $d['greeting']
                /* translators: %s: name, e.g. Dr. García */
                ? esc_html(sprintf(__('Thank you, %s', 'gps-courses'), $d['greeting']))
                : esc_html__('Thank you', 'gps-courses'); ?></h1>
            <p class="gps-rvp-card__text"><?php echo esc_html(sprintf(
                /* translators: %s: course title */
                __('We received your review of %s. Our team will publish it on the course page after a quick check.', 'gps-courses'),
                $d['course']
            )); ?></p>
            <?php if ($d['google']) : ?>
                <div class="gps-rvp-google">
                    <h2 class="gps-rvp-google__title"><?php esc_html_e('Would you also share it on Google?', 'gps-courses'); ?></h2>
                    <p><?php esc_html_e('It helps dentists searching for courses find GPS. You can paste the same text.', 'gps-courses'); ?></p>
                    <label class="gps-sr" for="gps-rvp-copytext"><?php esc_html_e('Your review text', 'gps-courses'); ?></label>
                    <textarea id="gps-rvp-copytext" class="gps-rvp-copytext" readonly rows="4" data-gps-rv-copytext><?php echo esc_textarea(trim(($d['review']->title ? $d['review']->title . "\n\n" : '') . $d['review']->body)); ?></textarea>
                    <button type="button" class="gps-rvp-btn gps-rvp-btn--line" data-gps-rv-copy><?php esc_html_e('Copy my review text', 'gps-courses'); ?></button>
                    <p class="gps-rvp-copied" role="status" aria-live="polite" data-gps-rv-copied></p>
                    <a class="gps-rvp-btn gps-rvp-btn--primary" href="<?php echo esc_url($d['google']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Review GPS on Google', 'gps-courses'); ?><span class="gps-sr"> <?php esc_html_e('(opens in a new tab)', 'gps-courses'); ?></span></a>
                </div>
            <?php endif; ?>
            <p class="gps-rvp-links">
                <a href="<?php echo esc_url($d['my_courses']); ?>"><?php esc_html_e('Go to My Courses', 'gps-courses'); ?></a>
                <a href="<?php echo esc_url($d['action']); ?>"><?php esc_html_e('Edit my review', 'gps-courses'); ?></a>
            </p>
        </div>
    </div>

<?php else :
    if ('removed' === $d['view']) {
        $title = __('Your review was removed', 'gps-courses');
        $text  = __('It no longer appears anywhere on our website. You can write a new one with the same link while it is valid.', 'gps-courses');
    } elseif ('expired' === $d['view']) {
        $title = __('This review link has expired', 'gps-courses');
        $text  = __('Sign in to My Account and open My Courses: the "Rate this course" button there always works for courses you attended.', 'gps-courses');
    } elseif ('ineligible' === $d['view']) {
        $title = __('This course cannot be reviewed yet', 'gps-courses');
        $text  = 'not_checked_in' === $d['reason']
            ? __('Reviews come from attendees who checked in at the course. If you attended and see this message, please contact us.', 'gps-courses')
            : __('This ticket cannot be used for a review. If you think this is a mistake, please contact us.', 'gps-courses');
    } else {
        $title = __('This review link is not valid', 'gps-courses');
        $text  = __('The link is incomplete. Copy the whole link from the email, or sign in to My Account › My Courses to rate a course you attended.', 'gps-courses');
    } ?>

    <div class="gps-rvp-center">
        <div class="gps-rvp-card">
            <h1 class="gps-rvp-card__title"><?php echo esc_html($title); ?></h1>
            <p class="gps-rvp-card__text"><?php echo esc_html($text); ?></p>
            <p class="gps-rvp-links">
                <a class="gps-rvp-btn gps-rvp-btn--primary" href="<?php echo esc_url($d['my_courses']); ?>"><?php esc_html_e('Go to My Courses', 'gps-courses'); ?></a>
                <?php if ('ineligible' === $d['view'] && $d['contact']) : ?>
                    <a href="<?php echo esc_url('mailto:' . $d['contact']); ?>"><?php echo esc_html($d['contact']); ?></a>
                <?php endif; ?>
            </p>
        </div>
    </div>

<?php endif; ?>
</main>
<?php
get_footer();
