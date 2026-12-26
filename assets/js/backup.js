/* Casa Volterra Manager — Copia di sicurezza: chiama un pezzo di lavoro dopo l'altro. */
(function () {
	'use strict';
	var b = document.querySelector('[data-backup]'), C = window.CVM_ADMIN || {}, bad = 0;
	if (!b) { return; }
	var out = b.parentNode.querySelector('.cvm-result');
	function go(what) {
		b.disabled = true;
		fetch(C.rest.replace(/\/$/, '') + '/backup', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ 'do': what }) }).then(function (r) {
			return r.json().then(function (d) {
				if (!r.ok) { out.textContent = d.message; out.className = 'cvm-result cvm-result-error'; b.disabled = false; return; }
				bad = 0; out.textContent = d.text;
				if (d.done) { location.reload(); } else { setTimeout(function () { go('go'); }, 400); }
			});
		}).catch(function () { if (++bad < 6) { setTimeout(function () { go('go'); }, 5000); } else { out.textContent = 'Il server non risponde: la copia continua da sola nei prossimi minuti.'; } });
	}
	b.addEventListener('click', function () { out.textContent = 'Comincio…'; go('start'); });
	if (b.hasAttribute('data-running')) { go('go'); }
}());
