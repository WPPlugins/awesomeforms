(function () {
	'use strict';

	window.addEventListener('message', function (event) {
		var data = event.data;
		if (!data || data.type !== 'awesomeforms:resize' || typeof data.height !== 'number') {
			return;
		}
		var frames = document.querySelectorAll('iframe.awesomeforms-embed');
		for (var i = 0; i < frames.length; i++) {
			if (frames[i].contentWindow === event.source) {
				frames[i].style.height = Math.ceil(data.height) + 'px';
			}
		}
	});

	document.addEventListener('click', function (event) {
		var button = event.target.closest ? event.target.closest('[data-awesomeforms-popup]') : null;
		if (!button || !window.AwesomeForms) {
			return;
		}
		window.AwesomeForms.open(button.getAttribute('data-awesomeforms-popup'), {
			title: button.getAttribute('data-awesomeforms-title') || ''
		});
	});
})();
