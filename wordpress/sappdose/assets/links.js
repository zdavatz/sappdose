/* SAPPdose: alle Links der Webseite in einem neuen Tab öffnen, auch solche,
   die später in Elementor oder durch die Suche dazukommen. Ausgenommen:
   Sprungmarken auf derselben Seite, mailto:/tel: und die Admin-Leiste. */
(function () {
	'use strict';
	function neuerTab(a) {
		if (!a || !/^https?:$/.test(a.protocol) || a.closest('#wpadminbar')) {
			return;
		}
		var roh = a.getAttribute('href') || '';
		if (roh === '' || roh.charAt(0) === '#' || (a.hash && a.href.split('#')[0] === location.href.split('#')[0])) {
			return;
		}
		a.target = '_blank';
		a.relList.add('noopener');
	}
	function alle() {
		document.querySelectorAll('a[href]').forEach(neuerTab);
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', alle);
	} else {
		alle();
	}
	// Nachträglich eingefügte Links (Suchvorschläge): beim Klick.
	document.addEventListener('click', function (e) {
		neuerTab(e.target.closest ? e.target.closest('a[href]') : null);
	}, true);
})();
