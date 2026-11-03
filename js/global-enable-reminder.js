/* Activation requires the explicit native POST confirmation. */
document.addEventListener('click', function (event) {
    var opener = event.target.closest('[data-global-enable-open]');
    if (opener) {
        var dialog = opener.closest('.yobm-global-enable').querySelector('dialog');
        if (dialog && typeof dialog.showModal === 'function') {
            dialog.showModal();
            dialog.querySelector('[data-global-enable-cancel]').focus();
        }
        return;
    }
    if (event.target.matches('[data-global-enable-cancel]')) event.target.closest('dialog').close();
});
