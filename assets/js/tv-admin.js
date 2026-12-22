/* Casa Volterra Manager — pagina ScreenTV. */
(function () {
	'use strict';
	var C = window.CVM_ADMIN || {}, box = document.querySelector('.cvm-tv .cvm-result');
	if (!box) { return; }
	function say(t, k) { box.textContent = t; box.className = 'cvm-result cvm-result-' + k; }
	function post(body) {
		return fetch(C.rest + 'tv', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (d) { if (!r.ok) { throw new Error(d.message || 'Errore ' + r.status); } return d; });
		});
	}
	function reload() { window.setTimeout(function () { window.location.reload(); }, 900); }
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-tv]'), all, what, p;
		if (!b || (b.dataset.ask && !window.confirm(b.dataset.ask))) { return; }
		what = b.dataset.tv;
		all = document.querySelectorAll('[data-tv]');
		all.forEach(function (x) { x.disabled = true; });
		say('Un momento: può servire mezzo minuto. Non chiudere la pagina.', 'busy');
		if (what === 'new') {
			p = post({ 'do': 'photo' }).then(function () { say('Fotografia fatta, passo al nuovo…', 'busy'); return post({ 'do': 'new', force: true }); }).then(function () { say('Passaggio fatto, confronto…', 'busy'); return post({ 'do': 'check' }); });
		} else {
			p = post({ 'do': what });
		}
		p.then(function (d) { say(d.message, d.same === false ? 'err' : 'ok'); reload(); }).catch(function (x) { say(x.message, 'err'); all.forEach(function (y) { y.disabled = false; }); });
	});
}());
