/* Casa Volterra Manager — Statistiche. */
(function () {
	'use strict';
	var C = window.CVM_ADMIN || {}, go = document.querySelector('[data-stats-import]');
	if (go) {
		var box = document.querySelector('#cvm-st-import .cvm-result'), total = 0, tries = 0;
		var say = function (t, bad) { box.hidden = false; box.textContent = t; box.className = 'cvm-result' + (bad ? ' cvm-result-error' : ''); };
		var step = function (s) {
			return fetch(C.rest.replace(/\/$/, '') + '/stats-import', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ step: s }) })
				.then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message || 'Non riuscito.'); } return d; }); })
				.then(function (d) {
					total = Math.max(total, d.left); tries = 0;
					if (d.left > 0) { say('Prezzi e commissioni: ' + (total - d.left) + ' prenotazioni su ' + total + '…'); return step('next'); }
					say('Finito. Aggiorno la pagina…'); location.reload();
				})
				.catch(function (e) { if (s === 'next' && ++tries < 4) { return new Promise(function (k) { setTimeout(k, 4000); }).then(function () { return step('next'); }); } say(e.message + ' Premi di nuovo: riparte da dove era.', true); go.disabled = false; });
		};
		go.addEventListener('click', function () { go.disabled = true; say('Leggo tutte le prenotazioni da Smoobu…'); step('start'); });
	}
	var find = document.getElementById('cvm-st-find');
	if (find) { find.addEventListener('input', function () { var q = find.value.trim().toLowerCase(); document.querySelectorAll('.cvm-st-stays tbody tr').forEach(function (r) { r.hidden = q && r.textContent.toLowerCase().indexOf(q) < 0; }); }); }
	var tip = document.createElement('div'); tip.className = 'cvm-st-tip'; tip.hidden = true; document.body.append(tip);
	document.querySelectorAll('.cvm-st-col').forEach(function (c) {
		c.setAttribute('role', 'img'); c.setAttribute('aria-label', c.dataset.tip.replace(/\n/g, ', '));
		var on = function () { var b = c.getBoundingClientRect(); tip.textContent = c.dataset.tip; tip.hidden = false; tip.style.left = Math.max(8, Math.min(window.innerWidth - tip.offsetWidth - 8, b.left + b.width / 2 - tip.offsetWidth / 2)) + 'px'; tip.style.top = Math.max(40, b.top - tip.offsetHeight - 4) + 'px'; };
		c.addEventListener('mouseenter', on); c.addEventListener('focus', on);
		['mouseleave', 'blur'].forEach(function (e) { c.addEventListener(e, function () { tip.hidden = true; }); });
	});
	window.addEventListener('scroll', function () { tip.hidden = true; }, { passive: true });
}());
