<?php
/**
 * My Account › Addresses as cards. Replaces woocommerce/templates/myaccount/
 * my-address.php (same data, filters and hooks) while Account_Tabs is on.
 */
defined('ABSPATH') || exit;

$customer_id = get_current_user_id();

if (!wc_ship_to_billing_address_only() && wc_shipping_enabled()) {
    $get_addresses = apply_filters('woocommerce_my_account_get_addresses', [
        'billing'  => __('Billing address', 'woocommerce'),
        'shipping' => __('Shipping address', 'woocommerce'),
    ], $customer_id);
} else {
    $get_addresses = apply_filters('woocommerce_my_account_get_addresses', [
        'billing' => __('Billing address', 'woocommerce'),
    ], $customer_id);
}
?>
<div class="gps-dash gps-tab" id="gps-dash">
    <header class="gps-tab__head">
        <div>
            <h2><?php esc_html_e('Addresses', 'gps-courses'); ?></h2>
            <p><?php echo wp_kses_post(apply_filters('woocommerce_my_account_my_address_description', __('Used on your receipts and to fill in checkout faster.', 'gps-courses'))); ?></p>
        </div>
    </header>

    <div class="gps-tab__addresses woocommerce-Addresses addresses">
        <?php foreach ($get_addresses as $name => $address_title) :
            $address = wc_get_account_formatted_address($name); ?>
            <section class="gps-panel gps-tab__address woocommerce-Address<?php echo $address ? ' has-address' : ''; ?>" aria-labelledby="gps-addr-<?php echo esc_attr($name); ?>">
                <div class="gps-panel__h">
                    <h3 id="gps-addr-<?php echo esc_attr($name); ?>"><?php echo esc_html($address_title); ?></h3>
                    <?php if ($address) : ?>
                        <a href="<?php echo esc_url(wc_get_endpoint_url('edit-address', $name)); ?>"><?php esc_html_e('Edit', 'gps-courses'); ?></a>
                    <?php endif; ?>
                </div>
                <?php if ($address) : ?>
                    <address><?php echo wp_kses_post($address); ?></address>
                <?php else : ?>
                    <p class="gps-tab__empty"><?php echo 'shipping' === $name ? esc_html__('Not needed for courses. Add one only if we ship you course materials.', 'gps-courses') : esc_html__('You have not set up this address yet.', 'gps-courses'); ?></p>
                    <a class="gps-dbtn gps-dbtn--line" href="<?php echo esc_url(wc_get_endpoint_url('edit-address', $name)); ?>"><?php
                        /* translators: %s: address title */
                        printf(esc_html__('Add %s', 'gps-courses'), esc_html(strtolower($address_title)));
                    ?></a>
                <?php endif; ?>
                <?php do_action('woocommerce_my_account_after_my_address', $name); ?>
            </section>
        <?php endforeach; ?>
    </div>
</div>
