/* SAPPdose: Suchvorschläge während der Eingabe (ab 2 Zeichen). */
(function () {
	'use strict';
	var cfg = window.sappdose;
	var form = document.querySelector('.sappdose-suche');
	if (!cfg || !form) {
		return;
	}
	var input = form.querySelector('input[type=search]');
	var liste = form.querySelector('.sappdose-treffer');
	var timer = null;
	var anfrage = 0;
	var aktiv = -1;
	var alle = null;

	function leeren() {
		liste.innerHTML = '';
		liste.hidden = true;
		aktiv = -1;
		input.removeAttribute('aria-activedescendant');
	}

	function zeigen(treffer) {
		liste.innerHTML = '';
		aktiv = -1;
		if (!treffer.length) {
			var leer = document.createElement('li');
			leer.className = 'sappdose-leer';
			leer.textContent = 'Keine Treffer';
			liste.appendChild(leer);
		}
		treffer.forEach(function (t, i) {
			var li = document.createElement('li');
			li.id = 'sappdose-t' + i;
			li.setAttribute('role', 'option');
			var a = document.createElement('a');
			a.href = t.url;
			var name = document.createElement('strong');
			name.textContent = t.wirkstoff;
			a.appendChild(name);
			if (t.atc) {
				var atc = document.createElement('span');
				atc.className = 'sappdose-atc-code';
				atc.textContent = ' ' + t.atc;
				a.appendChild(atc);
			}
			var neben = [t.indikation, t.applikationsart].filter(Boolean).join(' · ');
			if (neben) {
				var span = document.createElement('span');
				span.className = 'sappdose-neben';
				span.textContent = ' ' + neben;
				a.appendChild(span);
			}
			li.appendChild(a);
			liste.appendChild(li);
		});
		liste.hidden = false;
	}

	function suchen() {
		var q = input.value.trim();
		if (q.length === 0) {
			alleZeigen();
			return;
		}
		if (q.length < 2) {
			leeren();
			return;
		}
		laden(q, function (treffer) { zeigen(treffer); });
	}

	function laden(q, fertig) {
		var nr = ++anfrage;
		var url = cfg.rest + (cfg.rest.indexOf('?') < 0 ? '?' : '&') +
			'q=' + encodeURIComponent(q) + '&seite=' + encodeURIComponent(cfg.seite);
		fetch(url, { headers: { Accept: 'application/json' } })
			.then(function (r) { return r.ok ? r.json() : []; })
			.then(function (treffer) {
				if (nr === anfrage) {
					fertig(Array.isArray(treffer) ? treffer : []);
				}
			})
			.catch(function () {});
	}

	/* Leeres Feld: alle Wirkstoffe (einmal geladen, dann aus dem Speicher). */
	function alleZeigen() {
		if (alle) {
			++anfrage;
			zeigen(alle);
			return;
		}
		laden('', function (liste) {
			alle = liste;
			if (input.value.trim() === '') {
				zeigen(alle);
			}
		});
	}

	input.addEventListener('focus', function () {
		if (input.value.trim() === '') {
			alleZeigen();
		}
	});
	input.addEventListener('click', function () {
		if (input.value.trim() === '' && liste.hidden) {
			alleZeigen();
		}
	});

	function markieren(i) {
		var optionen = liste.querySelectorAll('[role=option]');
		if (!optionen.length) {
			return;
		}
		aktiv = (i + optionen.length) % optionen.length;
		optionen.forEach(function (o, j) {
			o.classList.toggle('sappdose-aktiv', j === aktiv);
			o.setAttribute('aria-selected', j === aktiv ? 'true' : 'false');
		});
		input.setAttribute('aria-activedescendant', optionen[aktiv].id);
		optionen[aktiv].scrollIntoView({ block: 'nearest' });
	}

	input.addEventListener('input', function () {
		clearTimeout(timer);
		timer = setTimeout(suchen, 200);
	});

	input.addEventListener('keydown', function (e) {
		if (liste.hidden) {
			return;
		}
		if (e.key === 'ArrowDown') {
			e.preventDefault();
			markieren(aktiv + 1);
		} else if (e.key === 'ArrowUp') {
			e.preventDefault();
			markieren(aktiv - 1);
		} else if (e.key === 'Enter' && aktiv >= 0) {
			e.preventDefault();
			var a = liste.querySelectorAll('[role=option] a')[aktiv];
			if (a) {
				window.location.href = a.href;
			}
		} else if (e.key === 'Escape') {
			leeren();
		}
	});

	document.addEventListener('click', function (e) {
		if (!form.contains(e.target)) {
			leeren();
		}
	});
})();
