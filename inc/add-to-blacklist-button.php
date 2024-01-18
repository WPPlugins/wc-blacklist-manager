<?php
// Blacklist button in Edit Order page
if (!defined('ABSPATH')) {
    exit;
}

function wc_blacklist_enqueue_script() {
    if (current_user_can('manage_woocommerce')) {
        // Sanitize and validate the script URL
        $script_url = plugin_dir_url(__FILE__) . '../js/add-to-blacklist-button.js';
        $script_url = filter_var($script_url, FILTER_SANITIZE_URL);
        if (!filter_var($script_url, FILTER_VALIDATE_URL)) {
            wp_die('Invalid script URL');
        }

        // Escape the script URL when outputting
        $escaped_script_url = esc_url($script_url);
        wp_enqueue_script('blacklist-ajax-script', $escaped_script_url, array('jquery'), null, true);

        // Generate a nonce and escape it for output
        $nonce = wp_create_nonce('blacklist_ajax_nonce');
        $escaped_nonce = esc_attr($nonce);

        wp_localize_script('blacklist-ajax-script', 'blacklist_ajax_object', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => $escaped_nonce
        ));
    }
}
add_action('admin_enqueue_scripts', 'wc_blacklist_enqueue_script');

function wc_blacklist_add_button_to_order_edit($order) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'wc_blacklist';

    // Sanitize and escape billing phone and email
    $phone = sanitize_text_field($order->get_billing_phone());
    $email = sanitize_email($order->get_billing_email());
    $escaped_phone = esc_js($phone);
    $escaped_email = esc_js($email);

    // Initialize variables to check if phone or email is already blacklisted
    $phone_exists = 0;
    $email_exists = 0;

    // Check if the phone number is provided and if it is already in the blacklist
    if (!empty($phone)) {
        $query = $wpdb->prepare("SELECT COUNT(*) FROM {$table_name} WHERE phone_number = %s", $phone);
        $phone_exists = $wpdb->get_var($query);
    }

    // Check if the email address is provided and if it is already in the blacklist
    if (!empty($email)) {
        $query = $wpdb->prepare("SELECT COUNT(*) FROM {$table_name} WHERE email_address = %s", $email);
        $email_exists = $wpdb->get_var($query);
    }

    if ((!empty($phone) || !empty($email)) && ($phone_exists == 0 && $email_exists == 0)) {
        // Button HTML
        echo '<div style="margin-top: 12px;" id="add_to_blacklist_container">';
        echo '<button id="add_to_blacklist" class="button button-secondary">' . esc_html__('Add to Blacklist', 'wc-blacklist-manager') . '</button>';
        echo '</div>';
    }    
}
add_action('woocommerce_admin_order_data_after_billing_address', 'wc_blacklist_add_button_to_order_edit');

// Add to Blacklist button AJAX Handler
function handle_add_to_blacklist() {
    if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'blacklist_ajax_nonce')) {
        wp_die('Nonce verification failed');
    }
    
    global $wpdb;
    $table_name = $wpdb->prefix . 'wc_blacklist';

    if (!current_user_can('edit_posts')) {
        wp_die(esc_html__('You do not have sufficient permissions', 'wc-blacklist-manager'));
    }

    $order_id = isset($_POST['order_id']) ? intval($_POST['order_id']) : 0;
    if ($order_id <= 0) {
        echo esc_html__('Invalid order ID.', 'wc-blacklist-manager');
        wp_die();
    }

    $order = wc_get_order($order_id);
    $phone = sanitize_text_field($order->get_billing_phone());
    $email = sanitize_email($order->get_billing_email());

    if ($phone) {
        $phone_exists = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table_name} WHERE phone_number = %s", $phone));
    }

    if ($email) {
        $email_exists = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table_name} WHERE email_address = %s", $email));
    }

    if ($phone && $email) {
        // Scenarios for both phone and email
        if ($phone_exists && $email_exists) {
            if ($phone_exists->id === $email_exists->id) {
                echo esc_html__('Phone and Email are already in Blacklist.', 'wc-blacklist-manager');
            } else {
                $wpdb->update($table_name, ['phone_number' => $phone, 'email_address' => $email], ['id' => $phone_exists->id]);
                $wpdb->delete($table_name, ['id' => $email_exists->id]);
                echo esc_html__('Phone and Email have merged into one row in Blacklist.', 'wc-blacklist-manager');
            }
        } elseif ($phone_exists || $email_exists) {
            if (($phone_exists && $phone_exists->email_address) || ($email_exists && $email_exists->phone_number)) {
                $wpdb->insert($table_name, ['phone_number' => $phone, 'email_address' => $email]);
                echo esc_html__('Phone/Email has added into a new row in Blacklist.', 'wc-blacklist-manager');
            } else {
                $wpdb->update($table_name, ['phone_number' => $phone, 'email_address' => $email], ['id' => $phone_exists ? $phone_exists->id : $email_exists->id]);
                echo esc_html__('Phone and Email have merged into an existed row in Blacklist.', 'wc-blacklist-manager');
            }
        } else {
            $wpdb->insert($table_name, ['phone_number' => $phone, 'email_address' => $email]);
            echo esc_html__('Phone and Email have added into Blacklist.', 'wc-blacklist-manager');
        }
    } elseif ($phone || $email) {
        // Scenarios for only phone or only email
        $field = $phone ? 'phone_number' : 'email_address';
        $value = $phone ?: $email;
        $entry_exists = $phone ? $phone_exists : $email_exists;

        if (!$entry_exists) {
            $wpdb->insert($table_name, [$field => $value]);
            echo sprintf(esc_html__('%s has been added to the Blacklist.', 'wc-blacklist-manager'), ucfirst($field));
        } else {
            echo sprintf(esc_html__('%s is already exist in Blacklist.', 'wc-blacklist-manager'), ucfirst($field));
        }
    } else {
        echo esc_html__('There is nothing to add.', 'wc-blacklist-manager');
    }

    wp_die();
}
add_action('wp_ajax_add_to_blacklist', 'handle_add_to_blacklist');
?>