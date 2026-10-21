<?php
/**
 * My Account › Payment methods as cards. Replaces woocommerce/templates/
 * myaccount/payment-methods.php (same data, filters and hooks) while
 * Account_Tabs is on.
 */
defined('ABSPATH') || exit;

$saved_methods = wc_get_customer_saved_methods_list(get_current_user_id());
$has_methods   = (bool) $saved_methods;
$can_add       = WC()->payment_gateways && WC()->payment_gateways->get_available_payment_gateways();
?>
<div class="gps-dash gps-tab" id="gps-dash">
    <header class="gps-tab__head">
        <div>
            <h2><?php esc_html_e('Payment methods', 'gps-courses'); ?></h2>
            <p><?php esc_html_e('Cards saved for faster checkout. Card details are stored by our payment processor, never on this site.', 'gps-courses'); ?></p>
        </div>
        <?php if ($can_add && $has_methods) : ?>
            <a class="gps-dbtn gps-dbtn--navy" href="<?php echo esc_url(wc_get_endpoint_url('add-payment-method')); ?>"><?php esc_html_e('Add payment method', 'woocommerce'); ?></a>
        <?php endif; ?>
    </header>

    <?php do_action('woocommerce_before_account_payment_methods', $has_methods); ?>

    <?php if ($has_methods) : ?>
        <div class="gps-tab__cards woocommerce-MyAccount-paymentMethods">
            <?php foreach ($saved_methods as $type => $methods) : ?>
                <?php foreach ($methods as $method) :
                    $brand = !empty($method['method']['brand']) ? wc_get_credit_card_type_label($method['method']['brand']) : '';
                    $last4 = !empty($method['method']['last4']) ? $method['method']['last4'] : ''; ?>
                    <section class="gps-panel gps-tab__card payment-method<?php echo !empty($method['is_default']) ? ' default-payment-method is-default' : ''; ?>">
                        <div class="gps-tab__card-top">
                            <span class="gps-tab__card-ic"><?php echo \GPSC\Account_Dashboard::icon('payment-methods'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG ?></span>
                            <div class="gps-tab__row-main">
                                <b><?php
                                    foreach (wc_get_account_payment_methods_columns() as $column_id => $column_name) {
                                        if ('method' !== $column_id) {
                                            continue;
                                        }
                                        if (has_action('woocommerce_account_payment_methods_column_' . $column_id)) {
                                            do_action('woocommerce_account_payment_methods_column_' . $column_id, $method);
                                        } elseif ($last4) {
                                            /* translators: 1: card brand, 2: last 4 digits */
                                            echo esc_html(sprintf(__('%1$s ending in %2$s', 'woocommerce'), $brand, $last4));
                                        } else {
                                            echo esc_html($brand);
                                        }
                                    }
                                ?></b>
                                <?php if (!empty($method['expires'])) : ?>
                                    <span><?php
                                        /* translators: %s: expiry date */
                                        printf(esc_html__('Expires %s', 'gps-courses'), esc_html($method['expires']));
                                    ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($method['is_default'])) : ?>
                                <span class="gps-tag gps-tag--ok"><?php esc_html_e('Default', 'gps-courses'); ?></span>
                            <?php endif; ?>
                        </div>
                        <?php
                        // Other columns added by gateways or plugins
                        foreach (wc_get_account_payment_methods_columns() as $column_id => $column_name) {
                            if (in_array($column_id, ['method', 'expires', 'actions'], true)) {
                                continue;
                            }
                            if (has_action('woocommerce_account_payment_methods_column_' . $column_id)) {
                                echo '<div class="gps-tab__card-extra">';
                                do_action('woocommerce_account_payment_methods_column_' . $column_id, $method);
                                echo '</div>';
                            }
                        }
                        ?>
                        <?php if (!empty($method['actions'])) : ?>
                            <div class="gps-tab__card-acts">
                                <?php if (has_action('woocommerce_account_payment_methods_column_actions')) : ?>
                                    <?php do_action('woocommerce_account_payment_methods_column_actions', $method); ?>
                                <?php else : ?>
                                    <?php foreach ($method['actions'] as $key => $action) : ?>
                                        <a href="<?php echo esc_url($action['url']); ?>" class="gps-dbtn <?php echo 'delete' === $key ? 'gps-dbtn--line gps-tab__danger' : 'gps-dbtn--line'; ?> button <?php echo sanitize_html_class($key); ?>"><?php echo esc_html($action['name']); ?></a>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </div>
    <?php else : ?>
        <section class="gps-panel gps-panel--empty">
            <div>
                <h3><?php esc_html_e('No saved cards', 'gps-courses'); ?></h3>
                <p><?php esc_html_e('You can save a card the next time you register for a course, or add one now.', 'gps-courses'); ?></p>
            </div>
            <?php if ($can_add) : ?>
                <a class="gps-dbtn gps-dbtn--navy" href="<?php echo esc_url(wc_get_endpoint_url('add-payment-method')); ?>"><?php esc_html_e('Add payment method', 'woocommerce'); ?></a>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php do_action('woocommerce_after_account_payment_methods', $has_methods); ?>
</div>
