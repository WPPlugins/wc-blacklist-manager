<?php
// Settings page in Admin menu
if (!defined('ABSPATH')) {
    exit;
}

function wc_blacklist_manager_settings_content() {
    // Check if the form has been submitted
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && check_admin_referer('wc_blacklist_settings_action', 'wc_blacklist_settings_nonce')) {
        // Save settings
        $blacklist_action = isset($_POST['blacklist_action']) ? $_POST['blacklist_action'] : 'none';
        $order_delay = isset($_POST['order_delay']) ? max(0, intval($_POST['order_delay'])) : 0;

        update_option('wc_blacklist_action', $blacklist_action);
        update_option('wc_blacklist_order_delay', $order_delay);

        echo '<div class="updated notice is-dismissible"><p>' . esc_html__('Settings saved.', 'wc-blacklist-manager') . '</p></div>';
    }

    // Retrieve current settings
    $blacklist_action = get_option('wc_blacklist_action', 'none');
    $order_delay = max(0, get_option('wc_blacklist_order_delay', 0));

    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('Blacklist Manager Settings', 'wc-blacklist-manager'); ?></h1>

        <form method="post" action="">
            <?php wp_nonce_field('wc_blacklist_settings_action', 'wc_blacklist_settings_nonce'); ?>

            <table class="form-table">
                <tr>
                    <th scope="row"><label for="blacklist_action"><?php echo esc_html__('Action on Blocked List:', 'wc-blacklist-manager'); ?></label></th>
                    <td>
                        <select id="blacklist_action" name="blacklist_action">
                            <option value="none" <?php selected($blacklist_action, 'none'); ?>><?php echo esc_html__('None', 'wc-blacklist-manager'); ?></option>
                            <option value="cancel" <?php selected($blacklist_action, 'cancel'); ?>><?php echo esc_html__('Cancel Order', 'wc-blacklist-manager'); ?></option>
                            <option value="prevent" <?php selected($blacklist_action, 'prevent'); ?>><?php echo esc_html__('Prevent Order', 'wc-blacklist-manager'); ?></option>
                        </select>
                    </td>
                </tr>
                <tr id="time_delay_row" style="<?php echo ($blacklist_action === 'cancel') ? '' : 'display: none;'; ?>">
                    <th scope="row"><label for="order_delay"><?php echo esc_html__('Time Delay:', 'wc-blacklist-manager'); ?></label></th>
                    <td><input type="number" id="order_delay" name="order_delay" value="<?php echo esc_attr($order_delay); ?>" class="small-text" min="0"> <?php echo esc_html__('minute(s)', 'wc-blacklist-manager'); ?></td>
                </tr>
            </table>

            <script type="text/javascript">
                document.addEventListener('DOMContentLoaded', function () {
                    var blacklistActionSelect = document.getElementById('blacklist_action');
                    var timeDelayRow = document.getElementById('time_delay_row');

                    function toggleTimeDelayVisibility() {
                        if (blacklistActionSelect.value === 'cancel') {
                            timeDelayRow.style.display = '';
                        } else {
                            timeDelayRow.style.display = 'none';
                        }
                    }

                    toggleTimeDelayVisibility();
                    blacklistActionSelect.addEventListener('change', toggleTimeDelayVisibility);
                });
            </script>

            <p class="submit">
                <input type="submit" class="button-primary" value="<?php echo esc_attr__('Save Settings', 'wc-blacklist-manager'); ?>" />
            </p>
        </form>
    </div>
    <?php
}

// Preventing order at checkout if the customer is blacklisted
add_action('woocommerce_checkout_process', 'wc_blacklist_manager_prevent_order');
function wc_blacklist_manager_prevent_order() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'wc_blacklist';

    // Accessing billing information directly from the POST request since the order hasn't been created yet
    $billing_phone = isset($_POST['billing_phone']) ? sanitize_text_field(wp_unslash($_POST['billing_phone'])) : '';
    $billing_email = isset($_POST['billing_email']) ? sanitize_email(wp_unslash($_POST['billing_email'])) : '';

    $blacklist_action = get_option('wc_blacklist_action', 'none');

    // Check the blacklist status for phone and email
    $is_blocked = false;
    if (!empty($billing_phone)) {
        $is_blocked |= $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table_name} WHERE phone_number = %s AND is_blocked = 1",
            $billing_phone
        )) > 0;
    }
    if (!empty($billing_email) && is_email($billing_email)) {
        $is_blocked |= $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table_name} WHERE email_address = %s AND is_blocked = 1",
            $billing_email
        )) > 0;
    }

    // Block the checkout process if necessary
    if ($is_blocked && $blacklist_action === 'prevent') {
        wc_add_notice(__('Sorry! You are no longer allowed to shop with us. If you think it\'s a mistake, please contact support.', 'wc-blacklist-manager'), 'error');
    }
}

// Scheduling order cancellation after order has been processed
add_action('woocommerce_checkout_order_processed', 'wc_blacklist_manager_schedule_order_cancellation');
function wc_blacklist_manager_schedule_order_cancellation($order_id) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'wc_blacklist';
    $blacklist_action = get_option('wc_blacklist_action', 'none');

    // Don't proceed if the blacklist action is not set to cancel
    if ($blacklist_action !== 'cancel') {
        return;
    }

    $order = wc_get_order($order_id);
    $billing_phone = sanitize_text_field($order->get_billing_phone());
    $billing_email = sanitize_email($order->get_billing_email());

    // Check the blacklist status for phone and email
    $is_blocked = false;
    if (!empty($billing_phone)) {
        $is_blocked |= $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_name WHERE phone_number = %s AND is_blocked = 1",
            $billing_phone
        )) > 0;
    }
    if (!empty($billing_email)) {
        $is_blocked |= $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_name WHERE email_address = %s AND is_blocked = 1",
            $billing_email
        )) > 0;
    }

    // Schedule order cancellation if the customer is blacklisted
    if ($is_blocked) {
        $order_delay = max(0, intval(get_option('wc_blacklist_order_delay', 0)));
        if ($order_delay > 0) {
            wp_schedule_single_event(time() + ($order_delay * 60), 'wc_blacklist_delayed_order_cancel', array($order_id));
        } else {
            // Immediately cancel the order if no delay is set
            $order->update_status('cancelled', __('Order cancelled due to blacklist match.', 'wc-blacklist-manager'));
        }
    }
}

// Function to handle delayed order cancellation
add_action('wc_blacklist_delayed_order_cancel', 'wc_blacklist_delayed_order_cancel');
function wc_blacklist_delayed_order_cancel($order_id) {
    $order = wc_get_order($order_id);
    if ($order && !$order->has_status('cancelled')) {
        $order->update_status('cancelled', __('Order cancelled due to blacklist match.', 'wc-blacklist-manager'));
    }
}