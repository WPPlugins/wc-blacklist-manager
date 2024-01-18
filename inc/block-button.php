<?php
// Block button in Edit Order page
if (!defined('ABSPATH')) {
    exit;
}

function wc_block_enqueue_script() {
    if (current_user_can('manage_woocommerce')) {
        // Sanitize and validate the script URL
        $script_url = plugin_dir_url(__FILE__) . '../js/block-button.js';
        $script_url = filter_var($script_url, FILTER_SANITIZE_URL);
        if (!filter_var($script_url, FILTER_VALIDATE_URL)) {
            wp_die('Invalid script URL');
        }

        // Escape the script URL when outputting
        $escaped_script_url = esc_url($script_url);
        wp_enqueue_script('block-ajax-script', $escaped_script_url, array('jquery'), null, true);

        // Generate a nonce and escape it for output
        $nonce = wp_create_nonce('block_ajax_nonce');
        $escaped_nonce = esc_attr($nonce);

        wp_localize_script('block-ajax-script', 'block_ajax_object', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => $escaped_nonce
        ));
    }
}
add_action('admin_enqueue_scripts', 'wc_block_enqueue_script');

function wc_block_add_button_to_order_edit($order) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'wc_blacklist';

    // Sanitize and escape billing phone and email
    $phone = sanitize_text_field($order->get_billing_phone());
    $email = sanitize_email($order->get_billing_email());
    $escaped_phone = esc_js($phone);
    $escaped_email = esc_js($email);

    // Determine whether to show the block button
    $show_block_button = false;

    // Check if the phone number is provided
    if (!empty($phone)) {
        // Check if the phone number is in the blacklist and not blocked
        $phone_blacklisted_not_blocked = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table_name} WHERE phone_number = %s AND is_blocked = 0", 
            $phone
        ));

        if ($phone_blacklisted_not_blocked > 0) {
            $show_block_button = true;
        }
    }

    // Check if the email address is provided and phone is not provided or not in blacklist
    if (!empty($email) && (empty($phone) || !$show_block_button)) {
        // Check if the email address is in the blacklist and not blocked
        $email_blacklisted_not_blocked = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table_name} WHERE email_address = %s AND is_blocked = 0",
            $email
        ));

        if ($email_blacklisted_not_blocked > 0) {
            $show_block_button = true;
        }
    }

    if ($show_block_button) {
        // Button HTML
        echo '<div style="margin-top: 12px;" id="block_customer_container">';
        echo '<button id="block_customer" class="button red-button">' . esc_html__('Block Customer', 'wc-blacklist-manager') . '</button>';
        echo '</div>';
    }
}
add_action('woocommerce_admin_order_data_after_billing_address', 'wc_block_add_button_to_order_edit');

// Block Customer button AJAX Handler
add_action('wp_ajax_block_customer', 'handle_block_customer');
function handle_block_customer() {

    if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'block_ajax_nonce')) {
        wp_die('Nonce verification failed');
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'wc_blacklist';

    if (!current_user_can('edit_posts')) {
        wp_die(esc_html__('You do not have sufficient permissions', 'wc-blacklist-manager'));
    }

    // Validate and sanitize order ID
    $order_id = isset($_POST['order_id']) ? intval($_POST['order_id']) : 0;
    if ($order_id <= 0) {
        echo esc_html__('Invalid order ID.', 'wc-blacklist-manager');
        wp_die();
    }

    $order = wc_get_order($order_id);
    $phone = sanitize_text_field($order->get_billing_phone());
    $email = sanitize_email($order->get_billing_email());

    // Use separate queries for phone and email
    if (!empty($phone)) {
        $entry_exists = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table_name} WHERE phone_number = %s AND is_blocked = 0", $phone));
    } elseif (!empty($email)) {
        $entry_exists = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table_name} WHERE email_address = %s AND is_blocked = 0", $email));
    } else {
        echo esc_html__('No customer information provided.', 'wc-blacklist-manager');
        wp_die();
    }

    if ($entry_exists) {
        // Update the 'is_blocked' status
        $wpdb->update($table_name, ['is_blocked' => 1], ['id' => $entry_exists->id]);
        echo esc_html__('Customer has been moved to the blocked list.', 'wc-blacklist-manager');
    } else {
        echo esc_html__('Customer is not in the blacklist.', 'wc-blacklist-manager');
    }

    wp_die();
}
?>