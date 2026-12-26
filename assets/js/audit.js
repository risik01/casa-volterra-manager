/* Casa Volterra Manager — Controllo sito: i passi uno dopo l'altro. */
document.addEventListener('click', function (e) {
	'use strict';
	var b = e.target.closest('[data-audit-run]'), C = window.CVM_ADMIN || {};
	if (!b) { return; }
	var steps = b.dataset.auditRun.split(','), n = steps.length, out = b.parentNode.querySelector('.cvm-result') || b, failed = 0;
	document.querySelectorAll('[data-audit-run]').forEach(function (x) { x.disabled = true; });
	(function next() {
		if (!steps.length) {
			if (failed) { out.textContent = failed + ' controlli non riusciti: riprova.'; out.className = 'cvm-result cvm-result-error'; setTimeout(function () { location.reload(); }, 3000); } else { location.reload(); }
			return;
		}
		out.textContent = 'Controllo ' + (n - steps.length + 1) + ' di ' + n + '…';
		fetch(C.rest.replace(/\/$/, '') + '/audit', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ 'do': steps.shift() }) })
			.then(function (r) { if (!r.ok) { failed++; } }, function () { failed++; }).then(next);
	}());
});
