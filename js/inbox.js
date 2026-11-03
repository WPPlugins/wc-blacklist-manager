(function () {
	'use strict';
	var root = document.querySelector('.yobm-inbox');
	if (!root) { return; }
	var dialog = root.querySelector('dialog'), pending = null;
	root.addEventListener('submit', function (event) {
		var form = event.target;
		if (!form.matches('[data-inbox-confirm]')) { return; }
		if (!dialog || typeof dialog.showModal !== 'function') {
			if (!window.confirm(form.getAttribute('data-inbox-confirm'))) { event.preventDefault(); }
			return;
		}
		event.preventDefault();
		pending = form;
		dialog.querySelector('p').textContent = form.getAttribute('data-inbox-confirm');
		dialog.showModal();
	});
	if (!dialog) { return; }
	dialog.querySelector('[data-inbox-cancel]').addEventListener('click', function () { pending = null; dialog.close(); });
	dialog.addEventListener('cancel', function () { pending = null; });
	dialog.querySelector('[data-inbox-confirm-submit]').addEventListener('click', function () {
		var form = pending; pending = null; dialog.close();
		if (form) { HTMLFormElement.prototype.submit.call(form); }
	});
}());
