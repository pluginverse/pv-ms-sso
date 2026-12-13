(function () {
	var button = document.getElementById('pv-ms-sso-button');
	if (!button || !button.dataset.probeUrl || !window.fetch) {
		return;
	}
	fetch(button.dataset.probeUrl, { credentials: 'include', cache: 'no-store' })
		.then(function (response) {
			return response.ok ? response.json() : null;
		})
		.then(function (session) {
			if (!session || !session.authenticated) {
				return;
			}
			var label = button.querySelector('.pv-ms-sso-label');
			if (label) {
				label.textContent = button.dataset.signedInLabel.replace('%s', session.display_name || '');
			}
			if (session.avatar_url) {
				var avatar = document.createElement('img');
				avatar.src = session.avatar_url;
				avatar.alt = '';
				avatar.className = 'pv-ms-sso-avatar';
				button.prepend(avatar);
			}
			button.classList.add('pv-ms-sso-authenticated');
		})
		.catch(function () {
			/* stay on the default label */
		});
})();
