/* Casa Volterra Manager — guida dell'ospite: un riquadro si apre a tutta pagina, "Indietro" torna ai riquadri. */
(function () {
	'use strict';
	var home = document.getElementById('guida'), views = document.querySelector('.views'), map = document.getElementById('mappa'), hero = document.querySelector('.hero'), at = 0;
	if (!home) { return; }
	document.documentElement.classList.add('js');

	function show() {
		var id = decodeURIComponent(location.hash.slice(1)), on = id && views.querySelector('[id="' + id.replace(/["\\]/g, '') + '"]');
		if (document.documentElement.classList.contains('all')) { if (on) { on.scrollIntoView(); } return; }
		[].forEach.call(views.children, function (v) { v.classList.toggle('on', v === on); });
		[home, map, hero].forEach(function (e) { if (e) { e.hidden = !!on; } });
		if (on) { window.scrollTo(0, 0); on.focus({ preventScroll: true }); } else if (id === 'mappa' && map) { map.scrollIntoView(); } else if (id === 'guida') { window.scrollTo(0, at); }
	}
	document.addEventListener('click', function (e) {
		var copy = e.target.closest('[data-copy]'), all = e.target.closest('[data-all]'), tile = e.target.closest('.tile');
		if (tile) { at = window.scrollY; }
		if (copy && navigator.clipboard) { navigator.clipboard.writeText(copy.dataset.copy).then(function () { copy.textContent = copy.dataset.done; }); }
		if (all) { all.setAttribute('aria-pressed', String(document.documentElement.classList.toggle('all'))); }
		var l = document.querySelector('details.langs[open]');
		if (l && !l.contains(e.target)) { l.open = false; }
	});
	// La mappa si muove solo dopo un tocco: altrimenti cattura lo scorrimento della pagina.
	if (map) { map.addEventListener('click', function () { map.classList.add('live'); }); }
	var box = home.querySelector('input'), plain = function (s) { return s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
	box.addEventListener('input', function () {
		var q = plain(box.value.trim()), n = 0;
		[].forEach.call(home.querySelectorAll('.tile'), function (t) { t.hidden = q !== '' && plain(t.dataset.find).indexOf(q) < 0; n += t.hidden ? 0 : 1; });
		home.querySelector('.none').hidden = n > 0;
	});
	window.addEventListener('hashchange', show);
	show();
}());
