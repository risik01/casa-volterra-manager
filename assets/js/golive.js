/* Casa Volterra Manager — messa in servizio. */
(function () {
	'use strict';
	var C = window.CVM_ADMIN || {}, res = document.querySelector('.cvm-golive .cvm-result');
	if (!res) { return; }
	function post(body) {
		return fetch(C.rest.replace(/\/$/, '') + '/golive', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
			.then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message); } location.reload(); }); })
			.catch(function (e) { res.textContent = e.message; res.className = 'cvm-result cvm-result-error'; });
	}
	document.addEventListener('change', function (e) { var t = e.target.dataset.goliveTick; if (t) { post({ 'do': 'tick', id: t, on: e.target.checked }); } });
	document.addEventListener('click', function (e) { var b = e.target.closest('[data-golive]'); if (!b) { return; }
		if (!b.dataset.sure) { b.dataset.sure = '1'; res.textContent = b.dataset.ask + ' Premi di nuovo per confermare.'; res.className = 'cvm-result'; b.textContent = 'Sì, ' + (b.dataset.golive === 'on' ? 'metti in servizio' : 'ferma tutto'); return; }
		b.disabled = true; post({ 'do': b.dataset.golive }); });
}());
