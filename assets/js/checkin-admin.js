/* Casa Volterra Manager — pagina Check-in. */
document.addEventListener('click', function (e) {
	'use strict';
	var C = window.CVM_ADMIN || {}, copy = e.target.closest('[data-ci-copy]'), act = e.target.closest('[data-ci-do]');
	if (copy) {
		var url = copy.dataset.ciCopy, old = copy.textContent;
		navigator.clipboard.writeText(url).then(function () { copy.textContent = 'Copiato'; setTimeout(function () { copy.textContent = old; }, 1500); }, function () { window.prompt('Link del check-in', url); });
	}
	if (!act || (act.dataset.ask && !window.confirm(act.dataset.ask))) { return; }
	var box = act.closest('[data-ci-booking]'), res = box.querySelector('.cvm-result');
	act.disabled = true;
	fetch(C.rest.replace(/\/$/, '') + '/checkin', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ booking: Number(box.dataset.ciBooking), 'do': act.dataset.ciDo }) })
		.then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message); } res.textContent = d.message || ''; res.className = 'cvm-result'; setTimeout(function () { location.reload(); }, d.message ? 1500 : 0); }); })
		.catch(function (x) { act.disabled = false; res.textContent = x.message || 'Non riuscito, riprova.'; res.className = 'cvm-result cvm-result-error'; });
});
