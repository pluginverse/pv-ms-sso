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
})();
