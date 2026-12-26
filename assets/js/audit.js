/* Casa Volterra Manager — Controllo sito: i passi uno dopo l'altro. */
document.addEventListener('click', function (e) {
	'use strict';
	var b = e.target.closest('[data-audit-run]'), C = window.CVM_ADMIN || {};
	if (!b) { return; }
	var list = b.closest('[data-audit-list]'), why = '';
	var steps = 'scelti' === b.dataset.auditRun ? Array.prototype.map.call(list.querySelectorAll('input:checked'), function (i) { return i.value; }) : b.dataset.auditRun.split(',');
	if (!steps.length) { return; }
	if ('scelti' === b.dataset.auditRun) { steps.push('updates', 'known', 'files'); }
	var n = steps.length, out = b.parentNode.querySelector('.cvm-result') || b, failed = 0;
	document.querySelectorAll('[data-audit-run]').forEach(function (x) { x.disabled = true; });
	(function next() {
		if (!steps.length) {
			if (failed) { out.textContent = failed + (1 === failed ? ' passo non riuscito. ' : ' passi non riusciti. ') + why; out.className = 'cvm-result cvm-result-error'; setTimeout(function () { location.reload(); }, 8000); } else { location.reload(); }
			return;
		}
		out.textContent = 'Passo ' + (n - steps.length + 1) + ' di ' + n + '…';
		fetch(C.rest.replace(/\/$/, '') + '/audit', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ 'do': steps.shift() }) })
			.then(function (r) { if (!r.ok) { failed++; return r.json().then(function (j) { why = j.message || why; }, function () {}); } }, function () { failed++; }).then(next);
	}());
});
