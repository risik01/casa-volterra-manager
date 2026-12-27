/* Casa Volterra Manager — Adempimenti. */
(function () {
	'use strict';
	var C = window.CVM_ADMIN || {};
	function post(body) {
		return fetch(C.rest.replace(/\/$/, '') + '/police', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
			.then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message); } return d; }); });
	}
	function say(n, t, bad) { n.textContent = t; n.className = 'cvm-result' + (bad ? ' cvm-result-error' : ''); }
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-police]'); if (!b || (b.dataset.ask && !window.confirm(b.dataset.ask))) { return; }
		var box = b.closest('[data-police-booking]'), res = box.querySelector('.cvm-result'), body = { 'do': b.dataset.police, booking: Number(box.dataset.policeBooking) };
		b.disabled = true; say(res, 'Un momento…');
		var stop = function (x) { b.disabled = false; say(res, x.message || 'Non riuscito, riprova.', true); };
		box.querySelectorAll('[data-send]').forEach(function (f) { body[f.dataset.send] = f.value; });
		if (body['do'] === 'fix') { body.fix = {}; box.querySelectorAll('[data-fix]').forEach(function (f) { body.fix[f.dataset.fix] = f.value; }); }
		if (body['do'] === 'receipts') {
			var got = 0;
			(function next(from) {
				post({ 'do': 'receipts', from: from }).then(function (d) {
					got += d.saved;
					if (d.next) { say(res, 'Controllo gli ultimi 30 giorni… nuove ricevute: ' + got); next(d.next); return; }
					say(res, got ? 'Nuove ricevute salvate: ' + got : 'Nessuna ricevuta nuova.'); b.disabled = false; if (got) { setTimeout(function () { location.reload(); }, 1200); }
				}).catch(stop);
			}(1));
			return;
		}
		post(body).then(function (d) { say(res, d.message); setTimeout(function () { location.reload(); }, 1200); }).catch(stop);
	});
	document.querySelectorAll('.cvm-police-keys').forEach(function (f) {
		f.addEventListener('submit', function (e) {
			e.preventDefault(); var res = f.querySelector('.cvm-result'), body = { 'do': f.dataset['do'] || 'keys' };
			f.querySelectorAll('input').forEach(function (i) { body[i.name] = i.value; });
			say(res, 'Un momento…');
			post(body).then(function (d) { f.reset(); say(res, d.message); setTimeout(function () { location.reload(); }, 1000); }).catch(function (x) { say(res, x.message, true); });
		});
	});
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-prova]'); if (!b) { return; }
		var res = b.closest('.cvm-prove').querySelector('.cvm-result'); b.disabled = true; res.className = 'cvm-result'; res.textContent = 'Invio…';
		fetch(C.rest.replace(/\/$/, '') + '/motourist-prove', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ step: b.dataset.prova }) })
			.then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message); } location.reload(); }); })
			.catch(function (x) { b.disabled = false; res.textContent = x.message; res.className = 'cvm-result cvm-result-error'; });
	});
}());
