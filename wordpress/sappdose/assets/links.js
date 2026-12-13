/* SAPPdose: Links auf fremde Seiten und PDFs öffnen in einem neuen Tab, Links
   innerhalb der Webseite im selben. Gilt auch für Links, die später in
   Elementor oder durch die Suche dazukommen. */
(function () {
	'use strict';
	function host(h) {
		return h.replace(/^www\./, '');
	}
	function pruefen(a) {
		if (!a || !/^https?:$/.test(a.protocol) || a.closest('#wpadminbar')) {
			return;
		}
		var fremd = host(a.hostname) !== host(location.hostname);
		// PDFs der Webseite, dazu Rechnungen und Monographien der Kasse
		var pdf = /\.pdf$/i.test(a.pathname) || /\/sappdose\/v1\/(rechnung|datei)\//.test(a.pathname);
		if (fremd || pdf) {
			a.target = '_blank';
			a.relList.add('noopener');
		}
	}
	function alle() {
		document.querySelectorAll('a[href]').forEach(pruefen);
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', alle);
	} else {
		alle();
	}
	// Nachträglich eingefügte Links: beim Klick.
	document.addEventListener('click', function (e) {
		pruefen(e.target.closest ? e.target.closest('a[href]') : null);
	}, true);
})();
