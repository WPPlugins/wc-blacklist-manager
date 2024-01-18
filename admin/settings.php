<?php
// Settings page in Admin menu
if (!defined('ABSPATH')) {
    exit;
}

function wc_blacklist_manager_settings_content() {
    // Check if the form has been submitted
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && check_admin_referer('wc_blacklist_settings_action', 'wc_blacklist_settings_nonce')) {
        // Save settings
        $cancel_order = isset($_POST['cancel_order']) ? 'yes' : 'no';
        $order_delay = isset($_POST['order_delay']) ? max(0, intval($_POST['order_delay'])) : 0;

        update_option('wc_blacklist_cancel_order', $cancel_order);
        update_option('wc_blacklist_order_delay', $order_delay);

        echo '<div class="updated notice is-dismissible"><p>' . esc_html__('Settings saved.', 'wc-blacklist-manager') . '</p></div>';
    }

    // Retrieve current settings
    $cancel_order = get_option('wc_blacklist_cancel_order', 'no');
    $order_delay = max(0, get_option('wc_blacklist_order_delay', 0));

    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('Blacklist Manager Settings', 'wc-blacklist-manager'); ?></h1>

        <form method="post" action="">
            <?php wp_nonce_field('wc_blacklist_settings_action', 'wc_blacklist_settings_nonce'); ?>

            <table class="form-table">
                <tr>
                    <th scope="row"><label for="cancel_order"><?php echo esc_html__('Cancel Order on Blocked List:', 'wc-blacklist-manager'); ?></label></th>
                    <td><input type="checkbox" id="cancel_order" name="cancel_order" <?php checked($cancel_order, 'yes'); ?>></td>
                </tr>
                <tr>
                    <th scope="row"><label for="order_delay"><?php echo esc_html__('Time Delay:', 'wc-blacklist-manager'); ?></label></th>
                    <td><input type="number" id="order_delay" name="order_delay" value="<?php echo esc_attr($order_delay); ?>" class="small-text" min="0"> <?php echo esc_html__('minute(s)', 'wc-blacklist-manager'); ?></td>
                </tr>
            </table>

            <p class="submit">
                <input type="submit" class="button-primary" value="<?php echo esc_attr__('Save Settings', 'wc-blacklist-manager'); ?>" />
            </p>
        </form>
    </div>
    <?php
}

// Hook for order processing
add_action('woocommerce_checkout_order_processed', 'wc_blacklist_manager_check_order');

function wc_blacklist_manager_check_order($order_id) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'wc_blacklist';

    $order = wc_get_order($order_id);
    $billing_phone = sanitize_text_field($order->get_billing_phone());
    $billing_email = sanitize_email($order->get_billing_email());
    $cancel_order = false;

    // Check the blacklist status for phone and email
    if (!empty($billing_phone)) {
        $phone_blocked = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table_name} WHERE phone_number = %s AND is_blocked = 1",
            $billing_phone
        )) > 0;
    }

    if (!empty($billing_email) && is_email($billing_email)) {
        $email_blocked = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table_name} WHERE email_address = %s AND is_blocked = 1",
            $billing_email
        )) > 0;
    }

    // Determine if the order should be cancelled
    $cancel_order = $phone_blocked || $email_blocked;

    if ($cancel_order) {
        $auto_cancel = get_option('wc_blacklist_cancel_order', 'no');
        $order_delay = max(0, intval(get_option('wc_blacklist_order_delay', 0)));

        if ('yes' === $auto_cancel) {
            if ($order_delay > 0) {
                wp_schedule_single_event(time() + ($order_delay * 60), 'wc_blacklist_delayed_order_cancel', array($order_id));
            } else {
                $order->update_status('cancelled', __('Order cancelled due to blacklist match.', 'wc-blacklist-manager'));
            }
        }
    }
}

add_action('wc_blacklist_delayed_order_cancel', 'wc_blacklist_delayed_order_cancel');

function wc_blacklist_delayed_order_cancel($order_id) {
    $order_id = intval($order_id);  // Validate order ID
    $order = wc_get_order($order_id);
    if ($order && !$order->has_status('cancelled')) {
        $order->update_status('cancelled', __('Order cancelled due to blacklist match.', 'wc-blacklist-manager'));
    }
}