// Add to Block Customer button in the Edit Order page

jQuery(document).ready(function($) {
    $('#block_customer').on('click', function(event) {
        event.preventDefault(); // Prevent default action

        var data = {
            'action': 'block_customer',
            'order_id': woocommerce_admin_meta_boxes.post_id,
            'nonce': block_ajax_object.nonce
        };

        $.post(block_ajax_object.ajax_url, data, function(response) {
            var messageHtml = '<div class="notice notice-success is-dismissible"><p>' + response + '</p></div>';
            // Append message to the top of the page or a specific section
            $('div.wrap').first().prepend(messageHtml);
            // Automatically dismiss the message after a delay
            $('div.notice').delay(5000).slideUp(300);
            $('#block_customer_container').hide(); // Hide the button container
        });
    });
});