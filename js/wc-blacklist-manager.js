// Navagation tabs
jQuery(document).ready(function($) {
    // Function to open a specific tab
    function openTab(tabId) {
        $('.nav-tab').removeClass('nav-tab-active');
        $('a[data-tab="' + tabId + '"]').addClass('nav-tab-active');
        $('.tab-pane').hide();
        $('#' + tabId).show();
    }

    // Handle tab clicks
    $('.nav-tab').click(function(e) {
        e.preventDefault();
        openTab($(this).data('tab'));
    });

    // Check for 'current_tab' parameter in URL
    var urlParams = new URLSearchParams(window.location.search);
    var currentTab = urlParams.get('current_tab');
    if (currentTab) {
        openTab(currentTab);
    } else {
        openTab('blacklisted'); // Default to the first tab
    }
});

// WC Blacklist Manager
function removeMessage() {
    var messageElement = document.getElementById('message');
    if (messageElement) {
        setTimeout(function() { 
            messageElement.style.display = 'none'; 
        }, messageTimeout); // messageTimeout will be set via PHP
    }
}

document.addEventListener('DOMContentLoaded', removeMessage);
