/* Casa Volterra Manager — Ospiti e offerte. */
(function () {
	'use strict';
	var C = window.CVM_ADMIN || {};
	function post(body) {
		return fetch(C.rest + 'guests', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (d) { if (!r.ok || d.ok === false) { throw new Error(d.message || 'Errore HTTP ' + r.status); } return d; });
		});
	}
	function run(btn, box, body, done) {
		btn.disabled = true; box.className = 'cvm-result'; box.textContent = 'Un momento…';
		return post(body).then(function (d) { box.textContent = d.message; box.className = 'cvm-result cvm-result-ok'; btn.disabled = false; if (done) { done(d); } }).catch(function (e) { box.textContent = e.message; box.className = 'cvm-result cvm-result-error'; btn.disabled = false; });
	}
	var out = document.querySelector('[data-guests-out]');
	document.addEventListener('click', function (e) {
		var b = e.target.closest('button');
		if (!b) { return; }
		if (b.dataset.guests) { run(b, b.nextElementSibling, { do: b.dataset.guests }, function () { setTimeout(function () { location.reload(); }, b.dataset.guests === 'mailpoet' ? 9000 : 1500); }); }
		if (b.dataset.consent) {
			var yes = b.dataset.consent === '1', how = window.prompt(yes ? 'Quando e come ti ha chiesto le offerte? (per esempio: a voce alla partenza, 12 agosto 2026)' : 'Motivo (facoltativo)', '');
			if (how !== null) { run(b, out, { do: 'consent', id: Number(b.closest('[data-guest]').dataset.guest), yes: yes, how: how }, function () { location.reload(); }); }
		}
		if (b.dataset.offerDo) {
			var f = b.closest('form');
			if (b.dataset.offerDo === 'offer_send' && !window.confirm('Inviare l\'offerta a ' + b.dataset.n + ' persone? Non si può annullare.')) { return; }
			run(b, f.querySelector('.cvm-result'), { do: b.dataset.offerDo, id: Number(f.dataset.offer) }, b.dataset.offerDo === 'offer_send' ? function () { location.reload(); } : null);
		}
	});
	document.addEventListener('change', function (e) {
		if (e.target.hasAttribute('data-score')) { run(e.target, out, { do: 'score', id: Number(e.target.closest('[data-guest]').dataset.guest), score: e.target.value }); }
	});
	document.addEventListener('submit', function (e) {
		var f = e.target;
		if (!f.hasAttribute('data-offer')) { return; }
		e.preventDefault();
		var o = { id: Number(f.dataset.offer) };
		new FormData(f).forEach(function (v, k) { o[k] = v; });
		run(f.querySelector('.button-primary'), f.querySelector('.cvm-result'), { do: 'offer', offer: o }, function (d) { location.search = '?page=cvm-guests&tab=offerte&offerta=' + d.id; });
	});
}());
