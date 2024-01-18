// Add to Blacklist button in the Edit Order page

jQuery(document).ready(function($) {
    $('#add_to_blacklist').on('click', function(event) {
        event.preventDefault(); // Prevent default action

        var data = {
            'action': 'add_to_blacklist',
            'order_id': woocommerce_admin_meta_boxes.post_id,
            'nonce': blacklist_ajax_object.nonce
        };

        $.post(blacklist_ajax_object.ajax_url, data, function(response) {
            var messageHtml = '<div class="notice notice-success is-dismissible"><p>' + response + '</p></div>';
            // Append message to the top of the page or a specific section
            $('div.wrap').first().prepend(messageHtml);
            // Automatically dismiss the message after a delay
            $('div.notice').delay(5000).slideUp(300);
            $('#add_to_blacklist_container').hide(); // Hide the button container

            // Hide the "Add to Blacklist" button
            $('#add_to_blacklist_container').hide();            
        });
    });
});
