/* Casa Volterra Manager — pagina Pulizie. */
(function () {
	'use strict';
	var C = window.CVM_ADMIN || {}, pic = document.querySelector('[data-app-qr]');
	if (pic && window.qrcode) { var qr = window.qrcode(0, 'M'); qr.addData(pic.getAttribute('data-app-qr')); qr.make(); pic.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 10, scalable: true }); }

	function call(method, path, body) {
		return fetch(C.rest + 'clean/' + path, { method: method, credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined }).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (d) { if (!r.ok) { throw new Error(d.message || 'Errore ' + r.status); } return d; });
		});
	}
	function say(el, text, bad) { var b = (el.closest('section') || document).querySelector('.cvm-result:last-of-type') || document.querySelector('.cvm-result'); b.textContent = text; b.className = 'cvm-result ' + (bad ? 'cvm-result-error' : 'cvm-result-ok'); }
	function run(btn, p, reload) {
		btn.disabled = true;
		p.then(function (d) { say(btn, d.message || 'Fatto.'); btn.disabled = false; if (reload) { window.location.reload(); } }).catch(function (e) { btn.disabled = false; say(btn, e.message, true); });
	}
	document.addEventListener('click', function (e) {
		var b = e.target.closest('button'), row, d;
		if (!b) { return; }
		if (b.hasAttribute('data-open')) { d = document.querySelector('[data-detail="' + b.getAttribute('data-open') + '"]'); d.hidden = !d.hidden; b.setAttribute('aria-expanded', String(!d.hidden)); return; }
		if (b.hasAttribute('data-copy-month')) {
			call('GET', 'text?month=' + b.getAttribute('data-copy-month')).then(function (r) { return navigator.clipboard.writeText(r.text).then(function () { say(b, 'Copiato: incollalo su WhatsApp.'); }, function () { window.prompt('Copia il programma', r.text); }); }).catch(function (x) { say(b, x.message, true); });
			return;
		}
		if (b.hasAttribute('data-rate-add')) { d = document.querySelector('[data-rows]'); row = d.lastElementChild.cloneNode(true); row.querySelector('[data-from]').value = ''; d.appendChild(row); row.querySelector('[data-from]').focus(); return; }
		if (b.hasAttribute('data-rate-del')) { d = document.querySelector('[data-rows]'); if (d.children.length > 1) { b.closest('p').remove(); } return; }
		var what = b.getAttribute('data-do');
		if (!what) { return; }
		if (what === 'invoice') { row = b.closest('tr'); run(b, call('POST', 'money', { month: row.getAttribute('data-month'), amount: row.querySelector('[data-amount]').value, paid: row.querySelector('[data-paid]').checked }), true); return; }
		row = b.closest('[data-clean]');
		var o = { 'do': what, ref: row.getAttribute('data-clean') };
		if (what === 'note') { o.note = row.querySelector('[data-note]').value; }
		if (what === 'cost') { o.cost = row.querySelector('[data-cost]').value; }
		if (what === 'score') { o.score = Number(row.querySelector('[data-score]').value); o.note = row.querySelector('[data-score-note]').value; }
		if (what === 'remove' && !window.confirm('Togliere questa pulizia?')) { return; }
		run(b, call('POST', 'edit', o), what === 'skip' || what === 'remove');
	});
	document.addEventListener('submit', function (e) {
		var f = e.target;
		if (f.hasAttribute('data-extra')) { e.preventDefault(); run(f.querySelector('button'), call('POST', 'edit', { 'do': 'extra', day: f.querySelector('[type=date]').value, note: f.querySelector('[type=text]').value }), true); }
		if (f.hasAttribute('data-rates')) { e.preventDefault(); run(f.querySelector('.button-primary'), call('POST', 'money', { rates: [].map.call(f.querySelectorAll('[data-rows] > p'), function (p) { return { from: p.querySelector('[data-from]').value, cost: p.querySelector('[data-price]').value }; }) }), true); }
	});
}());
