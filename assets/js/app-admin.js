/* Casa Volterra Manager — pagina "App per il telefono". */
(function () {
	'use strict';
	var C = window.CVM_ADMIN || {}, pic = document.querySelector('[data-app-qr]');
	if (pic && window.qrcode) {
		var qr = window.qrcode(0, 'M');
		qr.addData(pic.getAttribute('data-app-qr')); qr.make();
		pic.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 10, scalable: true });
	}
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-app-do]'), box = document.querySelector('.cvm-result');
		if (!b) { return; }
		var what = b.getAttribute('data-app-do');
		if (what === 'remove' && !window.confirm('Questo telefono non riceverà più notifiche. Continuare?')) { return; }
		b.disabled = true;
		fetch(C.rest + 'app/device', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ 'do': what, id: b.getAttribute('data-id') }) }).then(function (r) {
			return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message); } return d; });
		}).then(function (d) {
			if (what === 'remove') { window.location.reload(); return; }
			box.textContent = d.message; box.className = 'cvm-result cvm-result-ok'; b.disabled = false;
		}).catch(function (x) { box.textContent = x.message; box.className = 'cvm-result cvm-result-error'; b.disabled = false; });
	});
}());
