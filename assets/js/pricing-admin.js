/* Casa Volterra Manager — pagina Prezzi: selezione dei giorni, blocchi, anteprima dei portali, eventi, radar. */
(function () {
	'use strict';

	var C = window.CVM_ADMIN || {};

	function call(method, endpoint, body) {
		var opts = {
			method: method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': C.nonce }
		};
		if (body) {
			opts.headers['Content-Type'] = 'application/json';
			opts.body = JSON.stringify(body);
		}
		return fetch(C.rest + endpoint, opts).then(function (res) {
			return res.json().catch(function () { return {}; }).then(function (data) {
				if (!res.ok || data.ok === false) { throw new Error(data.message || ('Errore HTTP ' + res.status)); }
				return data;
			});
		});
	}

	function result(from, msg, type) {
		var scope = from.closest('section, details, form') || document;
		var box = scope.querySelector('.cvm-result');
		if (!box) { window.alert(msg); return; }
		box.textContent = msg;
		box.className = 'cvm-result cvm-result-' + type;
	}

	function euro(v) {
		return Number(v).toLocaleString('it-IT', { style: 'currency', currency: 'EUR', minimumFractionDigits: v % 1 ? 2 : 0, maximumFractionDigits: 2 });
	}

	/* ---------- Proposte: giorni selezionati e blocchi ---------- */

	var applyBtn = document.querySelector('[data-cvm-apply-selected]');
	function selectedDays() {
		return Array.prototype.map.call(document.querySelectorAll('[data-cvm-day]:checked'), function (c) { return c.value; });
	}
	function refreshApply() {
		if (!applyBtn) { return; }
		var n = selectedDays().length;
		applyBtn.disabled = n === 0;
		applyBtn.textContent = n ? 'Applica ' + n + (n === 1 ? ' giorno selezionato' : ' giorni selezionati') : 'Applica i giorni selezionati';
	}
	document.addEventListener('change', function (e) {
		if (e.target.matches('[data-cvm-check-all]')) {
			document.querySelectorAll('[data-cvm-day]').forEach(function (c) { c.checked = e.target.checked; });
		}
		if (e.target.matches('[data-cvm-day], [data-cvm-check-all]')) { refreshApply(); }
	});
	if (applyBtn) {
		applyBtn.addEventListener('click', function () {
			var days = selectedDays();
			if (!days.length) { return; }
			applyBtn.disabled = true;
			call('POST', 'pricing/apply', { dates: days })
				.then(function (d) { result(applyBtn, d.message, 'ok'); setTimeout(function () { location.reload(); }, 900); })
				.catch(function (err) { result(applyBtn, err.message, 'err'); applyBtn.disabled = false; });
		});
	}

	/* ---------- Portali: esempio calcolato mentre scrivi ---------- */

	// Come ChannelPricing::round_up(): i prezzi dei portali si arrotondano per eccesso.
	function roundPrice(p, mode) {
		if (mode === 'int') { return Math.ceil(p - 0.005); }
		if (mode === 'five') { return Math.ceil((p - 0.005) / 5) * 5; }
		if (mode === 'nine') { return Math.ceil((p + 1 - 0.005) / 10) * 10 - 1; }
		return Math.ceil(p * 100 - 0.001) / 100;
	}
	var chTable = document.querySelector('.cvm-channel-prices');
	function num(row, field) {
		var el = row.querySelector('input[name$="[' + field + ']"]:not([type=hidden])');
		if (!el) { return 0; }
		if (el.type === 'checkbox') { return el.checked ? 1 : 0; }
		var v = parseFloat(String(el.value).replace(',', '.'));
		return isNaN(v) ? 0 : v;
	}
	function channelPrice(row, base) {
		var p = base * (1 + num(row, 'markup') / 100);
		var com = parseFloat(row.getAttribute('data-commission')) || 0;
		if (num(row, 'compensate') && com > 0 && com < 60) { p = p / (1 - com / 100); }
		p += num(row, 'fixed');
		p = roundPrice(p, (C.pricing && C.pricing.rounding) || 'int');
		if (num(row, 'min_price') > 0) { p = Math.max(p, num(row, 'min_price')); }
		if (num(row, 'max_price') > 0) { p = Math.min(p, num(row, 'max_price')); }
		return Math.max(1, p);
	}
	function refreshExamples() {
		if (!chTable) { return; }
		chTable.querySelectorAll('tr[data-channel]').forEach(function (row) {
			var cell = row.querySelector('[data-example]');
			if (!cell) { return; }
			cell.innerHTML = num(row, 'own_price') ? '' : '<span class="cvm-muted">= base</span>';
			if (num(row, 'own_price')) { cell.textContent = euro(channelPrice(row, 100)); }
		});
	}
	if (chTable) {
		chTable.addEventListener('input', refreshExamples);
		chTable.addEventListener('change', refreshExamples);
	}

	/* ---------- Eventi ---------- */

	var evForm = document.querySelector('[data-cvm-event-form]');
	if (evForm) {
		evForm.addEventListener('submit', function (e) {
			e.preventDefault();
			var data = {};
			Array.prototype.forEach.call(evForm.elements, function (x) {
				if (!x.name) { return; }
				data[x.name] = x.type === 'checkbox' ? x.checked : x.value;
			});
			var btn = evForm.querySelector('[type=submit]');
			btn.disabled = true;
			call('POST', 'pricing/events', data)
				.then(function (d) { result(btn, d.message, 'ok'); setTimeout(function () { location.reload(); }, 900); })
				.catch(function (err) { result(btn, err.message, 'err'); btn.disabled = false; });
		});
		evForm.addEventListener('reset', function () {
			evForm.querySelector('[name=id]').value = '';
			evForm.closest('section').querySelector('h2').textContent = 'Aggiungi un evento';
		});
	}

	document.addEventListener('click', function (e) {
		var lock = e.target.closest('[data-cvm-lock]');
		if (lock) {
			var day = lock.getAttribute('data-cvm-lock');
			lock.disabled = true;
			call('POST', 'pricing/lock', { from: day, to: day, locked: lock.getAttribute('data-locked') === '1' })
				.then(function () { location.reload(); })
				.catch(function (err) { result(lock, err.message, 'err'); lock.disabled = false; });
			return;
		}

		var prev = e.target.closest('[data-cvm-preview]');
		if (prev) {
			var base = document.getElementById('cvm-preview-base').value;
			var out = prev.closest('section').querySelector('.cvm-preview-out');
			call('GET', 'pricing/preview?base=' + encodeURIComponent(base)).then(function (d) {
				out.innerHTML = '';
				var ul = document.createElement('ul');
				ul.className = 'cvm-inline-list';
				var add = function (label, value) {
					var li = document.createElement('li');
					var s = document.createElement('strong');
					s.textContent = label + ': ';
					li.appendChild(s);
					li.appendChild(document.createTextNode(euro(value)));
					ul.appendChild(li);
				};
				add('Base', d.base);
				(d.prices || []).forEach(function (p) { add(p.label, p.price); });
				if (d.direct) { add('Sito', d.direct); }
				out.appendChild(ul);
				if (!(d.prices || []).length) {
					var p = document.createElement('p');
					p.className = 'cvm-muted';
					p.textContent = 'Nessun portale con prezzo dedicato (salvate): tutti ricevono il prezzo base.';
					out.appendChild(p);
				}
			}).catch(function (err) { out.textContent = err.message; });
			return;
		}

		var edit = e.target.closest('[data-cvm-event-edit]');
		if (edit && evForm) {
			var ev = JSON.parse(edit.getAttribute('data-cvm-event-edit') || '{}');
			Object.keys(ev).forEach(function (k) {
				var f = evForm.elements[k];
				if (!f) { return; }
				if (f.type === 'checkbox') { f.checked = !!ev[k] && ev[k] !== '0'; } else { f.value = ev[k] === null ? '' : ev[k]; }
			});
			evForm.closest('section').querySelector('h2').textContent = 'Modifica: ' + ev.name;
			evForm.scrollIntoView({ behavior: 'smooth', block: 'start' });
			return;
		}

		var st = e.target.closest('[data-cvm-event-status]');
		if (st) {
			st.disabled = true;
			call('POST', 'pricing/events/' + st.getAttribute('data-id') + '/status', { status: st.getAttribute('data-cvm-event-status') })
				.then(function (d) { result(st, d.message, 'ok'); setTimeout(function () { location.reload(); }, 700); })
				.catch(function (err) { result(st, err.message, 'err'); st.disabled = false; });
			return;
		}

		var del = e.target.closest('[data-cvm-event-delete]');
		if (del) {
			if (!window.confirm('Eliminare questo evento?')) { return; }
			call('DELETE', 'pricing/events/' + del.getAttribute('data-cvm-event-delete'))
				.then(function () { location.reload(); })
				.catch(function (err) { result(del, err.message, 'err'); });
			return;
		}

		var run = e.target.closest('[data-cvm-radar-run]');
		if (run) {
			run.disabled = true;
			call('POST', 'pricing/radar').then(function (d) {
				result(run, d.message, 'ok');
				var tries = 0;
				var poll = function () {
					tries++;
					call('GET', 'pricing/radar').then(function (s) {
						var st = s.state || {};
						if (!st.running && !st.queued) { location.reload(); return; }
						if (tries < 60) { setTimeout(poll, 5000); } else { run.disabled = false; result(run, 'La scansione è in coda: parte al prossimo giro del cron del sito.', 'ok'); }
					});
				};
				setTimeout(poll, 4000);
			}).catch(function (err) { result(run, err.message, 'err'); run.disabled = false; });
		}
	});
})();
