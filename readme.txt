# WooCommerce Blacklist Manager
Contributors: yoohw, baonguyen0310
Tags: blacklist, blocklist, blocked phone, blocked email, fraud prevention, woocommerce anti fraud, blacklist customers, blacklist fraud customers
Requires at least: 6.3
Tested up to: 6.3
WC tested up to: 8.4.0
Requires PHP: 5.6
Stable tag: 1.1.0
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

## Description

The WooCommerce Blacklist Manager plugin is an essential tool for WooCommerce store owners, providing the ability to blacklist specific phone numbers and email addresses. This plugin helps in preventing orders or cancellations from unwanted or problematic sources. With an easy-to-use interface integrated into the WordPress dashboard, managing your blacklist is both straightforward and efficient.

## Features

- **Blacklist Management**: Add phone numbers and email addresses to your blacklist directly from the WordPress admin panel and Edit Order page.
- **Blocklist Management**: Move phone numbers and email address to your blocklist directly from the WordPress admin panel and Edit Order page.
- **Search Functionality**: Easily search through your blacklist to find specific entries.
- **Pagination**: View your blacklist entries in an organized, paginated table.
- **Date Tracking**: Each entry records the date and time it was added for better tracking.
- **Email Notifications**: Sending notifications via email when the Customer in Blacklist has placed an order.
- **Action on Blocked List**: Cancels the order when the Customer in the Blocked List has placed an order with a delay of time. Or Prevents to place an order with an alert message to the Customer while checking out.

## Installation

1. **Upload Plugin**: Download the plugin and upload it to your WordPress site under `wp-content/plugins`.
2. **Activate**: Navigate to the WordPress admin area, go to the 'Plugins' section, and activate the 'WooCommerce Blacklist Manager' plugin.
3. **Database Setup**: Upon activation, the plugin automatically creates the necessary database tables.

## Usage

- **Accessing the Blacklist Manager**: After activation, find the 'Blacklist Manager' option in your WordPress admin menu.
- **Adding to Blacklist**: Use the provided form to add phone numbers or email addresses. You can add either or both.
- **Searching the Blacklist**: Utilize the search feature above the blacklist table to filter entries.
- **Navigating the List**: The pagination controls allow you to navigate through multiple pages if your blacklist grows.
- **Blocklist Management**: Have the same functions with the Blacklist, but more further as auto cancelled order.
- **Settings**: Selects the options to cancel or prevent an order.

## Frequently Asked Questions

**Q: Do I need to configure any settings after installation?**  
A: No additional configuration is needed. Once installed and activated, the plugin is ready to use.

**Q: Is there a limit to the number of entries I can add to the blacklist?**  
A: There is no set limit within the plugin, but practical limitations depend on your server and database performance.

## Changelog

### 1.1.0
- Settings: Prevent Order selection added.
- Language updated.

### 1.0.1
- JavaScript file is specifically enqueued only on the plugin.
- Small bugs fixed.

### 1.0.0
- Initial release.

## Additional Notes

- This plugin requires WooCommerce to be installed and activated.
- Always back up your WordPress site before installing new plugins.
- The plugin is developed and tested with WordPress version 6.4.1 and WooCommerce version 8.3.1.

## Support

For support, please contact dev@yoohw.co.