(function () {
	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (!form || !form.dataset || !form.dataset.pvMsSsoConfirm) {
			return;
		}
		if (!window.confirm(form.dataset.pvMsSsoConfirm)) {
			event.preventDefault();
		}
	});

	// Group-to-role table. Without this script it still works: one empty row per save.
	var table = document.getElementById('pv-ms-sso-role-map');
	var template = document.getElementById('pv-ms-sso-role-map-row');
	var addButton = document.getElementById('pv-ms-sso-role-map-add');
	if (!table || !template || !addButton) {
		return;
	}

	var body = table.tBodies[0];
	var nextRow = body.rows.length;

	function showRemoveButtons() {
		body.querySelectorAll('[data-pv-ms-sso-remove-row]').forEach(function (button) {
			button.hidden = false;
		});
	}

	addButton.hidden = false;
	showRemoveButtons();

	addButton.addEventListener('click', function () {
		body.insertAdjacentHTML('beforeend', template.innerHTML.replace(/__ROW__/g, String(nextRow)));
		nextRow += 1;
		showRemoveButtons();
		body.rows[body.rows.length - 1].querySelector('input[type="text"]').focus();
	});

	body.addEventListener('click', function (event) {
		if (event.target.closest('[data-pv-ms-sso-remove-row]')) {
			event.target.closest('tr').remove();
			addButton.focus();
		}
	});
})();
