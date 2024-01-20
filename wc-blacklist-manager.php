<?php
/**
 * Plugin Name: WooCommerce Blacklist Manager
 * Plugin URI: https://wordpress.org/plugins/wc-blacklist-manager
 * Description: A Blacklist management for WooCommerce. Simply phone & email on Blacklist Manager.
 * Version: 1.0.1
 * Author: Yo Ohw
 * Author URI: https://yoohw.co
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Requires at least: 5.2
 * Requires PHP: 7.2
 * Text Domain: wc-blacklist-manager
 */

if (!defined('ABSPATH')) {
    exit;
}

// Translation
add_action('plugins_loaded', 'load_blacklist_manager_textdomain');
function load_blacklist_manager_textdomain() {
    load_plugin_textdomain('wc-blacklist-manager', false, basename(dirname(__FILE__)) . '/languages/');
}

// Enqueue Assets
function wc_blacklist_enqueue_assets($hook_suffix) {
    // Always enqueue the CSS file for all admin pages
    wp_enqueue_style('wc-blacklist-style', plugin_dir_url(__FILE__) . 'css/style.css');

    // List of plugin page slugs where the JavaScript should be loaded
    $plugin_pages = [
        'toplevel_page_wc-blacklist-manager',
        'wc-blacklist-manager_page_wc-blacklist-manager-email',
        'wc-blacklist-manager_page_wc-blacklist-manager-settings'
    ];

    // Only enqueue the JavaScript file on the specific admin pages of your plugin
    if (in_array($hook_suffix, $plugin_pages)) {
        wp_enqueue_script('wc-blacklist-script', plugin_dir_url(__FILE__) . 'js/wc-blacklist-manager.js', array('jquery'), null, true);

        // Inline script to pass the timeout duration from PHP to JS
        $inline_script = 'var messageTimeout = 3000;';
        wp_add_inline_script('wc-blacklist-script', $inline_script);
    }
}

add_action('admin_enqueue_scripts', 'wc_blacklist_enqueue_assets');



// Check if WooCommerce is active
if (!in_array('woocommerce/woocommerce.php', apply_filters('active_plugins', get_option('active_plugins')))) {
    add_action('admin_notices', 'wc_blacklist_missing_wc_notice');
    return;
}

function wc_blacklist_missing_wc_notice() {
    ?>
    <div class="notice notice-warning is-dismissible">
        <p><?php echo esc_html__('WooCommerce Blacklist Manager requires WooCommerce to be installed and activated.', 'wc-blacklist-manager'); ?></p>
    </div>
    <?php
}

// Include plugin files
include_once plugin_dir_path(__FILE__) . 'inc/add-to-blacklist-button.php';
include_once plugin_dir_path(__FILE__) . 'inc/block-button.php';
include_once plugin_dir_path(__FILE__) . 'admin/email-notification.php';
include_once plugin_dir_path(__FILE__) . 'admin/settings.php';

// Blacklist Management Page (Menu added)
function wc_blacklist_manager_menu() {
    if (current_user_can('manage_woocommerce')) {
        add_menu_page(
            __( 'Blacklist Management', 'wc-blacklist-manager' ),
            __( 'Blacklist Manager', 'wc-blacklist-manager' ),
            'manage_options',
            'wc-blacklist-manager',
            'wc_blacklist_manager_page_content',
            'dashicons-table-col-delete',
            999
        );

        // Submenu - Blacklist (duplicate link to main menu)
        add_submenu_page(
            'wc-blacklist-manager',
            __( 'Blacklist', 'wc-blacklist-manager' ),
            __( 'Blacklist', 'wc-blacklist-manager' ),
            'manage_options',
            'wc-blacklist-manager',
            'wc_blacklist_manager_page_content'
        );

        // Submenu - Email Notification
        add_submenu_page(
            'wc-blacklist-manager',
            __( 'Email Notification', 'wc-blacklist-manager' ),
            __( 'Email Notification', 'wc-blacklist-manager' ),
            'manage_options',
            'wc-blacklist-manager-email',
            'wc_blacklist_manager_email_content'
        );

        // Submenu - Settings
        add_submenu_page(
            'wc-blacklist-manager',
            __( 'Settings', 'wc-blacklist-manager' ),
            __( 'Settings', 'wc-blacklist-manager' ),
            'manage_options',
            'wc-blacklist-manager-settings',
            'wc_blacklist_manager_settings_content'
        );
    }
}
add_action('admin_menu', 'wc_blacklist_manager_menu');

// Database storing the Blacklist
function wc_blacklist_manager_activate() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'wc_blacklist';
    $charset_collate = $wpdb->get_charset_collate();

    // Check if the table already exists
    if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table_name)) != $table_name) {
        $sql = "CREATE TABLE $table_name (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            phone_number varchar(255) DEFAULT '' NOT NULL,
            email_address varchar(255) DEFAULT '' NOT NULL,
            date_added datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
            is_blocked boolean NOT NULL DEFAULT FALSE,
            PRIMARY KEY  (id)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    } else {
        // If the table exists, check if the is_blocked column exists
        $column_exists = $wpdb->get_col($wpdb->prepare("DESCRIBE $table_name is_blocked"));
        if (empty($column_exists)) {
            $wpdb->query("ALTER TABLE $table_name ADD COLUMN is_blocked BOOLEAN NOT NULL DEFAULT FALSE AFTER date_added");
        }
    }
}
register_activation_hook(__FILE__, 'wc_blacklist_manager_activate');

// Blacklist Management Page Functions & Display
function wc_blacklist_manager_page_content() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'wc_blacklist';

    // Retrieve WordPress date and time format settings
    $date_format = get_option('date_format');
    $time_format = get_option('time_format');

    // Search logic
    $search_query = isset($_GET['blacklist_search']) ? trim(sanitize_text_field($_GET['blacklist_search'])) : '';
    $search_words = array_map('sanitize_text_field', explode(' ', $search_query));

    $message = '';

    // Handle form submission
    if (isset($_POST['submit'])) {
        if (check_admin_referer('my_nonce_action', 'my_nonce_field')) {
            // Sanitize input data
            $new_phone_number = isset($_POST['new_phone_number']) ? sanitize_text_field($_POST['new_phone_number']) : '';
            $new_email_address = isset($_POST['new_email_address']) ? sanitize_email($_POST['new_email_address']) : '';

            // Both phone number and email address are provided
            if (!empty($new_phone_number) && !empty($new_email_address)) {
                // Prepare and execute the query
                $phone_exists = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table_name} WHERE phone_number = %s", $new_phone_number));
                $email_exists = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table_name} WHERE email_address = %s", $new_email_address));

                if ($phone_exists && $email_exists) {
                    // Both exist in the same row
                    if ($phone_exists->id === $email_exists->id) {
                        $message = __("Phone and Email are already in Blacklist.", "wc-blacklist-manager");
                    } else {
                        // Merge into one row
                        $wpdb->update($table_name, ['phone_number' => $new_phone_number, 'email_address' => $new_email_address], ['id' => $phone_exists->id]);
                        $wpdb->delete($table_name, ['id' => $email_exists->id]);
                        $message = __("Phone and Email have merged into one row in Blacklist.", "wc-blacklist-manager");
                    }
                } elseif ($phone_exists || $email_exists) {
                    // One of them exists in a row that has both fields
                    if (($phone_exists && isset($phone_exists->email_address)) || ($email_exists && isset($email_exists->phone_number))) {
                        $wpdb->insert($table_name, ['phone_number' => $new_phone_number, 'email_address' => $new_email_address, 'date_added' => current_time('mysql')]);
                        $message = __("Phone/Email has added into a new row in Blacklist.", "wc-blacklist-manager");
                    } else {
                        // Merge into existing row
                        $wpdb->update($table_name, ['phone_number' => $new_phone_number, 'email_address' => $new_email_address], ['id' => $phone_exists ? $phone_exists->id : $email_exists->id]);
                        $message = __("Phone and Email have merged into an existed row in Blacklist.", "wc-blacklist-manager");
                    }
                } else {
                    // Both are new
                    $wpdb->insert($table_name, ['phone_number' => $new_phone_number, 'email_address' => $new_email_address, 'date_added' => current_time('mysql')]);
                    $message = __("Phone and Email have added into Blacklist.", "wc-blacklist-manager");
                }
            } elseif (!empty($new_phone_number) || !empty($new_email_address)) {
                // Only one field (phone or email) is provided
                $field = !empty($new_phone_number) ? 'phone_number' : 'email_address';
                $value = !empty($new_phone_number) ? $new_phone_number : $new_email_address;
                $entry_exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table_name} WHERE {$field} = %s", $value));

                if (!$entry_exists) {
                    // New entry
                    $data_to_insert = [$field => $value, 'date_added' => current_time('mysql')];
                    $wpdb->insert($table_name, $data_to_insert);        
                    $message = sprintf( __(" %s has added into Blacklist.", 'wc-blacklist-manager' ), ucfirst($field) );
                } else {
                    // Already exists
                    $message = sprintf( __(" %s is already exist in Blacklist.", 'wc-blacklist-manager' ), ucfirst($field) );
                }
            } else {
                // Both fields are empty
                $message = __("There is nothing to add.", "wc-blacklist-manager");
                $message = esc_html($message);
            }

            // Ensure the message is properly escaped
            $message = esc_html($message);
        }
    }

    // Check for block action
    if (isset($_GET['action'], $_GET['id']) && $_GET['action'] === 'block') {
        // Verify nonce for security
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'block_action')) {
            $message = __('Security check failed. Please try again.', 'wc-blacklist-manager');
        } else {
            $id_to_block = intval($_GET['id']);
            $wpdb->update($table_name, ['is_blocked' => true], ['id' => $id_to_block]);
            $message = __("Entry moved to blocked list successfully.", "wc-blacklist-manager");
        }
    }

    // Check for delete action
    if (isset($_GET['action'], $_GET['id']) && $_GET['action'] === 'delete') {
        // Verify nonce for security
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'delete_action')) {
            $message = __('Security check failed. Please try again.', 'wc-blacklist-manager');
        } else {
            $id_to_delete = intval($_GET['id']);
            $wpdb->delete($table_name, ['id' => $id_to_delete]);
            $message = __("Entry removed successfully.", "wc-blacklist-manager");
        }
    }

    // Display the message
    if (!empty($message)) {
        echo '<div id="message" class="notice notice-success is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }

    // Common query base for both lists
    $base_query = "SELECT * FROM $table_name";
    $where_parts = [];

    // Append search conditions to the query if there are search keywords
    if (!empty($search_words)) {
        foreach ($search_words as $word) {
            $word_like = '%' . $wpdb->esc_like($word) . '%';
            $where_parts[] = $wpdb->prepare("(phone_number LIKE %s OR email_address LIKE %s)", $word_like, $word_like);
        }
    }

    // Pagination variables and logic
    $items_per_page = 20; // Assuming same items per page for both lists

    // Pagination for Blacklisted Entries
    $current_page_blacklisted = isset($_GET['paged_blacklisted']) ? max(1, intval($_GET['paged_blacklisted'])) : 1;
    $blacklisted_where_clause = "is_blocked = FALSE" . (empty($where_parts) ? '' : ' AND (' . implode(' OR ', $where_parts) . ')');
    $blacklisted_count_query = $wpdb->prepare("SELECT COUNT(*) FROM {$table_name} WHERE {$blacklisted_where_clause}");
    $total_items_blacklisted = $wpdb->get_var($blacklisted_count_query);
    $total_pages_blacklisted = ceil($total_items_blacklisted / $items_per_page);
    $offset_blacklisted = ($current_page_blacklisted - 1) * $items_per_page;
    $blacklisted_entries_query = $wpdb->prepare("SELECT * FROM {$table_name} WHERE {$blacklisted_where_clause} ORDER BY date_added DESC LIMIT %d OFFSET %d", $items_per_page, $offset_blacklisted);
    $blacklisted_entries = $wpdb->get_results($blacklisted_entries_query);

    // Pagination for Blocked Entries
    $current_page_blocked = isset($_GET['paged_blocked']) ? max(1, intval($_GET['paged_blocked'])) : 1;
    $blocked_where_clause = "is_blocked = TRUE" . (empty($where_parts) ? '' : ' AND (' . implode(' OR ', $where_parts) . ')');
    $blocked_count_query = $wpdb->prepare("SELECT COUNT(*) FROM {$table_name} WHERE {$blocked_where_clause}");
    $total_items_blocked = $wpdb->get_var($blocked_count_query);
    $total_pages_blocked = ceil($total_items_blocked / $items_per_page);
    $offset_blocked = ($current_page_blocked - 1) * $items_per_page;
    $blocked_entries_query = $wpdb->prepare("SELECT * FROM {$table_name} WHERE {$blocked_where_clause} ORDER BY date_added DESC LIMIT %d OFFSET %d", $items_per_page, $offset_blocked);
    $blocked_entries = $wpdb->get_results($blocked_entries_query);

    // HTML for the page
    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('Blacklist Management', 'wc-blacklist-manager'); ?></h1>

        <h2><?php echo esc_html__('Add New to Blacklist', 'wc-blacklist-manager'); ?></h2>
        <p class="description"><?php echo esc_html__('You can add only a phone number or an email address or neither both.', 'wc-blacklist-manager'); ?></p>
        <form method="post" action="">
            <table class="form-table">
                <tbody>
                    <tr>
                        <th scope="row"><label for="new_phone_number"><?php echo esc_html__('Phone Number:', 'wc-blacklist-manager'); ?></label></th>
                        <td><input type="tel" id="new_phone_number" name="new_phone_number" placeholder="<?php echo esc_attr__('Enter phone number', 'wc-blacklist-manager'); ?>" class="regular-text" pattern="[0-9]{3}[0-9]{3}[0-9]{4}" title="<?php echo esc_attr__('Phone number format: 0123456789', 'wc-blacklist-manager'); ?>" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="new_email_address"><?php echo esc_html__('Email Address:', 'wc-blacklist-manager'); ?></label></th>
                        <td><input type="email" id="new_email_address" name="new_email_address" placeholder="<?php echo esc_attr__('Enter email address', 'wc-blacklist-manager'); ?>" class="regular-text" /></td>
                    </tr>
                    <?php wp_nonce_field('my_nonce_action', 'my_nonce_field'); ?>
                    <tr>
                        <td colspan="2"><input type="submit" name="submit" value="<?php echo esc_attr__('Add to Blacklist', 'wc-blacklist-manager'); ?>" class="button button-primary" /></td>
                    </tr>
                </tbody>
            </table>
        </form>

        <!-- Search Form -->
        <form method="get" action="<?php echo esc_url(admin_url('admin.php?page=wc-blacklist-manager')); ?>">
            <p class="search-box">
                <label class="screen-reader-text" for="blacklist_search"><?php echo esc_html__('Search Blacklist', 'wc-blacklist-manager'); ?></label>
                <input type="search" id="blacklist_search" name="blacklist_search" placeholder="<?php echo esc_attr__('Enter phone or email', 'wc-blacklist-manager'); ?>" value="<?php echo esc_attr($search_query); ?>"/>
                <input type="submit" id="search-submit" class="button" value="<?php echo esc_attr__('Search', 'wc-blacklist-manager'); ?>"/>
                <input type="hidden" name="page" value="wc-blacklist-manager" />
            </p>
        </form>

        <!-- Tab Links -->
        <nav class="nav-tab-wrapper">
            <a href="#blacklisted" class="nav-tab nav-tab-active" data-tab="blacklisted"><?php echo esc_html__('Blacklisted Entries', 'wc-blacklist-manager'); ?></a>
            <a href="#blocked" class="nav-tab" data-tab="blocked"><?php echo esc_html__('Blocked Entries', 'wc-blacklist-manager'); ?></a>
        </nav>

        <!-- Tab Content -->
        <div class="tab-content">
            <div id="blacklisted" class="tab-pane active">
                <!-- Display Blacklisted Entries -->
                <h2><?php echo esc_html__('Blacklisted Entries', 'wc-blacklist-manager'); ?></h2>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width: 30%;"><?php echo esc_html__('Phone Number', 'wc-blacklist-manager'); ?></th>
                            <th style="width: 30%;"><?php echo esc_html__('Email Address', 'wc-blacklist-manager'); ?></th>
                            <th style="width: 30%;"><?php echo esc_html__('Date Added', 'wc-blacklist-manager'); ?></th>
                            <th style="width: 10%;"><?php echo esc_html__('Actions', 'wc-blacklist-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($blacklisted_entries) > 0): ?>
                            <?php foreach ($blacklisted_entries as $entry): ?>
                                <tr>
                                    <td><?php echo esc_html($entry->phone_number); ?></td>
                                    <td><?php echo esc_html($entry->email_address); ?></td>
                                    <td><?php echo date_i18n("$date_format $time_format", strtotime($entry->date_added)); ?></td>
                                    <td>
                                        <a href="<?php echo esc_url(wp_nonce_url(add_query_arg(['action' => 'block', 'id' => $entry->id]), 'block_action')); ?>" class="button red-button"><?php echo esc_html__('Block', 'wc-blacklist-manager'); ?></a>
                                        <a href="<?php echo esc_url(wp_nonce_url(add_query_arg(['action' => 'delete', 'id' => $entry->id]), 'delete_action')); ?>" class="button button-secondary"><?php echo esc_html__('Remove', 'wc-blacklist-manager'); ?></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="3"><?php echo esc_html__('No matching results found.', 'wc-blacklist-manager'); ?></td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                </table>
                <div class="tablenav">
                    <div class="tablenav-pages">
                        <span class="displaying-num"><?php echo esc_html($total_items_blacklisted . ' items'); ?></span>
                        <span class="pagination-links">
                            <a class="button" href="<?php echo esc_url(add_query_arg(['paged_blacklisted' => 1])); ?>" title="<?php echo esc_attr__('Go to the first page', 'wc-blacklist-manager'); ?>">&laquo;</a>
                            <a class="button" href="<?php echo esc_url(add_query_arg(['paged_blacklisted' => max(1, $current_page_blacklisted - 1)])); ?>" title="<?php echo esc_attr__('Go to the previous page', 'wc-blacklist-manager'); ?>">&lsaquo;</a>
                            <span class="paging-input"><?php echo esc_html($current_page_blacklisted . ' of ' . $total_pages_blacklisted); ?></span>
                            <a class="button" href="<?php echo esc_url(add_query_arg(['paged_blacklisted' => min($total_pages_blacklisted, $current_page_blacklisted + 1)])); ?>" title="<?php echo esc_attr__('Go to the next page', 'wc-blacklist-manager'); ?>">&rsaquo;</a>
                            <a class="button" href="<?php echo esc_url(add_query_arg(['paged_blacklisted' => $total_pages_blacklisted])); ?>" title="<?php echo esc_attr__('Go to the last page', 'wc-blacklist-manager'); ?>">&raquo;</a>
                        </span>
                    </div>
                </div>
            </div>

            <div id="blocked" class="tab-pane" style="display: none;">
                <!-- Display Blocked Entries -->
                <h2><?php echo esc_html__('Blocked Entries', 'wc-blacklist-manager'); ?></h2>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width: 30%;"><?php echo esc_html__('Phone Number', 'wc-blacklist-manager'); ?></th>
                            <th style="width: 30%;"><?php echo esc_html__('Email Address', 'wc-blacklist-manager'); ?></th>
                            <th style="width: 30%;"><?php echo esc_html__('Date Added', 'wc-blacklist-manager'); ?></th>
                            <th style="width: 10%;"><?php echo esc_html__('Actions', 'wc-blacklist-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($blocked_entries) > 0): ?>
                            <?php foreach ($blocked_entries as $entry): ?>
                                <tr>
                                    <td><?php echo esc_html($entry->phone_number); ?></td>
                                    <td><?php echo esc_html($entry->email_address); ?></td>
                                    <td><?php echo date_i18n("$date_format $time_format", strtotime($entry->date_added)); ?></td>
                                    <td>
                                        <a href="<?php echo esc_url(wp_nonce_url(add_query_arg(['action' => 'delete', 'id' => $entry->id]), 'delete_action', '_wpnonce')); ?>" class="button button-secondary"><?php echo esc_html__('Remove', 'wc-blacklist-manager'); ?></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="4"><?php echo esc_html__('No matching results found.', 'wc-blacklist-manager'); ?></td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>

                <div class="tablenav">
                    <div class="tablenav-pages">
                        <span class="displaying-num"><?php echo esc_html($total_items_blocked . ' items'); ?></span>
                        <span class="pagination-links">
                            <a class="button" href="<?php echo esc_url(add_query_arg(['paged_blocked' => 1, 'current_tab' => 'blocked'])); ?>" title="<?php echo esc_attr__('Go to the first page', 'wc-blacklist-manager'); ?>">&laquo;</a>
                            <a class="button" href="<?php echo esc_url(add_query_arg(['paged_blocked' => max(1, $current_page_blocked - 1), 'current_tab' => 'blocked'])); ?>" title="<?php echo esc_attr__('Go to the previous page', 'wc-blacklist-manager'); ?>">&lsaquo;</a>
                            <span class="paging-input"><?php echo esc_html($current_page_blocked . ' of ' . $total_pages_blocked); ?></span>
                            <a class="button" href="<?php echo esc_url(add_query_arg(['paged_blocked' => min($total_pages_blocked, $current_page_blocked + 1), 'current_tab' => 'blocked'])); ?>" title="<?php echo esc_attr__('Go to the next page', 'wc-blacklist-manager'); ?>">&rsaquo;</a>
                            <a class="button" href="<?php echo esc_url(add_query_arg(['paged_blocked' => $total_pages_blocked, 'current_tab' => 'blocked'])); ?>" title="<?php echo esc_attr__('Go to the last page', 'wc-blacklist-manager'); ?>">&raquo;</a>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
}