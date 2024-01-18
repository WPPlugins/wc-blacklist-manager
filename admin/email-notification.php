<?php
// Email Notification page in Admin menu
if (!defined('ABSPATH')) {
    exit;
}

function wc_blacklist_manager_email_content() {
    $message = ''; // Initialize message variable

    // Save settings
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Security check
        check_admin_referer('wc_blacklist_email_settings_action', 'wc_blacklist_email_settings_nonce');

        // Sanitize and save settings
        $email_notif_enabled = isset($_POST['wc_blacklist_email_notification']) ? 'yes' : 'no';
        $email_subject = isset($_POST['wc_blacklist_email_subject']) ? sanitize_text_field($_POST['wc_blacklist_email_subject']) : '';
        $email_message = isset($_POST['wc_blacklist_email_message']) ? wp_kses_post($_POST['wc_blacklist_email_message']) : '';
        $additional_emails = isset($_POST['wc_blacklist_additional_emails']) ? sanitize_text_field($_POST['wc_blacklist_additional_emails']) : '';

        update_option('wc_blacklist_email_notification', $email_notif_enabled);
        update_option('wc_blacklist_email_subject', $email_subject);
        update_option('wc_blacklist_email_message', $email_message);
        update_option('wc_blacklist_additional_emails', $additional_emails);

        $message = __('Changes saved.', 'wc-blacklist-manager'); // Set success message
    }

    // Retrieve current settings
    $email_notification_enabled = get_option('wc_blacklist_email_notification', 'no');
    $email_subject = get_option('wc_blacklist_email_subject', __('WARNING: Order #{order_id} from blacklisted customer!', 'wc-blacklist-manager'));
    $email_message = get_option('wc_blacklist_email_message', __('A customer ({first_name} {last_name}) has placed order #{order_id}. Review it carefully. Edit Order: {order_edit_url}', 'wc-blacklist-manager'));
    $additional_emails = get_option('wc_blacklist_additional_emails', '');

    ?>
    <div class="wrap">
        <h1><?php echo esc_html__( 'Email Notification Settings', 'wc-blacklist-manager' ); ?></h1>
    
        <?php if (!empty($message)): ?>
            <div id="setting-error-settings_updated" class="updated settings-error notice is-dismissible"> 
                <p><strong><?php echo esc_html($message); ?></strong></p>
            </div>
        <?php endif; ?>
    
        <h2><?php echo esc_html__( 'Blacklisted Email', 'wc-blacklist-manager' ); ?></h2>
        <form method="post">
            <?php wp_nonce_field('wc_blacklist_email_settings_action', 'wc_blacklist_email_settings_nonce'); ?>
            <table class="form-table">
                <tbody>
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'Enable:', 'wc-blacklist-manager' ); ?></th>
                        <td>
                            <input type="checkbox" id="wc_blacklist_email_notification" name="wc_blacklist_email_notification" value="yes" <?php checked($email_notification_enabled, 'yes'); ?> />
                            <label for="wc_blacklist_email_notification"><?php echo esc_html__( 'Send email notification to admin when an order is placed with a blacklisted email or phone number', 'wc-blacklist-manager' ); ?></label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="wc_blacklist_email_subject"><?php echo esc_html__( 'Subject:', 'wc-blacklist-manager' ); ?></label></th>
                        <td>
                            <input type="text" id="wc_blacklist_email_subject" name="wc_blacklist_email_subject" value="<?php echo esc_attr($email_subject); ?>" class="regular-text" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="wc_blacklist_email_message"><?php echo esc_html__( 'Message:', 'wc-blacklist-manager' ); ?></label></th>
                        <td>
                            <textarea id="wc_blacklist_email_message" name="wc_blacklist_email_message" rows="5" class="large-text"><?php echo esc_textarea($email_message); ?></textarea>
                            <p class="description"><?php echo esc_html__( 'You can use {first_name}, {last_name}, {phone}, {email}, {order_id} and {order_edit_url} in message and subject. HTML allowed.', 'wc-blacklist-manager' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="wc_blacklist_additional_emails"><?php echo esc_html__( 'Additional Email(s):', 'wc-blacklist-manager' ); ?></label></th>
                        <td>
                            <input type="text" id="wc_blacklist_additional_emails" name="wc_blacklist_additional_emails" value="<?php echo esc_attr($additional_emails); ?>" class="regular-text" />
                            <p class="description"><?php echo esc_html__( 'Enter additional email addresses separated by commas.', 'wc-blacklist-manager' ); ?></p>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p class="submit">
                <input type="submit" class="button-primary" value="<?php echo esc_attr__( 'Save Changes', 'wc-blacklist-manager' ); ?>" />
            </p>
        </form>
    </div>
    <?php    
}

function wc_blacklist_check_order($order_id) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'wc_blacklist';

    // Retrieve and sanitize order details
    $order = wc_get_order($order_id);
    $first_name = sanitize_text_field($order->get_billing_first_name());
    $last_name = sanitize_text_field($order->get_billing_last_name());
    $phone = sanitize_text_field($order->get_billing_phone());
    $email = sanitize_email($order->get_billing_email());
    $order_edit_url = admin_url('post.php?post=' . absint($order_id) . '&action=edit');

    $send_email = false;

    // Check for blacklisted phone number
    if (!empty($phone)) {
        $phone_blacklisted = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table_name} WHERE phone_number = %s AND is_blocked = 0",
            $phone
        ));
        if ($phone_blacklisted > 0) {
            $send_email = true;
        }
    }

    // Check for blacklisted email address
    if (!empty($email) && is_email($email)) {
        $email_blacklisted = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table_name} WHERE email_address = %s AND is_blocked = 0",
            $email
        ));
        if ($email_blacklisted > 0) {
            $send_email = true;
        }
    }

    if ($send_email && get_option('wc_blacklist_email_notification', 'no') === 'yes') {
        // Prepare email content with placeholders
        $subject_template = get_option('wc_blacklist_email_subject', __('WARNING: Order {order_id} from blacklisted customer!', 'wc-blacklist-manager'));
        $message_template = get_option('wc_blacklist_email_message', __('A customer ({first_name} {last_name}) has placed order {order_id}. Review it carefully. Edit Order: {order_edit_url}', 'wc-blacklist-manager'));

        $replacements = [
            '{order_id}' => esc_html($order_id),
            '{first_name}' => esc_html($first_name),
            '{last_name}' => esc_html($last_name),
            '{phone}' => esc_html($phone),
            '{email}' => esc_html($email),
            '{order_edit_url}' => esc_url($order_edit_url)
        ];
        $subject = strtr($subject_template, $replacements);
        $message = strtr($message_template, $replacements);

        // Get and validate additional email addresses
        $additional_emails = get_option('wc_blacklist_additional_emails', '');
        $emails = array_filter(array_map('trim', explode(',', $additional_emails)), 'is_email');
        $emails[] = get_option('admin_email');
        $emails = array_unique($emails);

        add_filter('wp_mail_content_type', function() { return 'text/html'; });

        foreach ($emails as $recipient_email) {
            wp_mail($recipient_email, $subject, $message); // Send HTML email
        }

        remove_filter('wp_mail_content_type', function() { return 'text/html'; });
    }
}
add_action('woocommerce_new_order', 'wc_blacklist_check_order');

?>