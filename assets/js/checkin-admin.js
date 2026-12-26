/* Casa Volterra Manager — pagina Check-in. */
document.addEventListener('click', function (e) {
	'use strict';
	var C = window.CVM_ADMIN || {}, copy = e.target.closest('[data-ci-copy]'), act = e.target.closest('[data-ci-do]');
	if (copy) {
		var url = copy.dataset.ciCopy, old = copy.textContent;
		navigator.clipboard.writeText(url).then(function () { copy.textContent = 'Copiato'; setTimeout(function () { copy.textContent = old; }, 1500); }, function () { window.prompt('Link del check-in', url); });
	}
	var go = e.target.closest('[data-ci-refund-go]'), extra = {};
	if (go) {
		// Rimborso della tassa: tutta, per persona o un importo a scelta.
		var f = go.closest('[data-ci-booking]').querySelector('[data-ci-refund]'), out = go.parentNode.querySelector('.cvm-result');
		var what = f.querySelector('[name=cvm_rf]:checked').value, sum = 0, who = [];
		if (what === 'all') { sum = +f.dataset.max; }
		if (what === 'guests') { f.querySelectorAll('[type=checkbox]:checked').forEach(function (c) { who.push(c.value); sum += +c.dataset.share; }); }
		if (what === 'amount') { sum = +f.querySelector('[inputmode=decimal]').value.trim().replace(',', '.'); }
		sum = Math.round(sum * 100) / 100;
		if (!(sum > 0) || sum > +f.dataset.max + 0.001) {
			out.textContent = sum > 0 ? 'Puoi rimborsare al massimo ' + (+f.dataset.max).toFixed(2).replace('.', ',') + ' €.' : (what === 'guests' ? 'Scegli almeno una persona.' : 'Scrivi un importo, per esempio 4,00.');
			out.className = 'cvm-result cvm-result-error';
			return;
		}
		var eur = sum.toFixed(2).replace('.', ',') + ' €';
		if (!window.confirm(f.dataset.card === '1' ? 'Rimborsare ' + eur + ' sulla carta dell\'ospite? Non si può annullare.' : 'Segnare ' + eur + ' come già restituiti all\'ospite?')) { return; }
		extra = { what: what, guests: who, amount: String(sum), expect: sum };
		act = go;
		act.dataset.ciDo = 'refund';
	}
	if (!act || (act.dataset.ask && !window.confirm(act.dataset.ask))) { return; }
	var box = act.closest('[data-ci-booking]'), res = box.querySelector('.cvm-result');
	act.disabled = true;
	fetch(C.rest.replace(/\/$/, '') + '/checkin', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify(Object.assign({ booking: Number(box.dataset.ciBooking), 'do': act.dataset.ciDo }, extra)) })
		.then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message); } res.textContent = d.message || ''; res.className = 'cvm-result'; setTimeout(function () { location.reload(); }, d.message ? 1500 : 0); }); })
		.catch(function (x) { act.disabled = false; res.textContent = x.message || 'Non riuscito, riprova.'; res.className = 'cvm-result cvm-result-error'; });
});
document.addEventListener('input', function (e) {
	var f = e.target.closest('[data-ci-refund]');
	if (!f || e.target.type === 'radio') { return; }
	f.querySelector('[value=' + (e.target.type === 'checkbox' ? 'guests' : 'amount') + ']').checked = true;
});
