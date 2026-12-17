/* Casa Volterra Manager — Prenotazione diretta: righe ripetibili, generatore iframe, azioni sui pagamenti. */
(function () {
	'use strict';

	var C = window.CVM_ADMIN || {};

	function post(endpoint, body) {
		return fetch(C.rest + endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' },
			body: JSON.stringify(body || {})
		}).then(function (res) {
			return res.json().catch(function () { return {}; }).then(function (data) {
				if (!res.ok) { throw new Error(data.message || ('Errore HTTP ' + res.status)); }
				return data;
			});
		});
	}

	function result(from, msg, type) {
		var scope = from.closest('section') || document;
		var box = scope.querySelector('.cvm-result');
		if (!box) { window.alert(msg); return; }
		box.textContent = msg;
		box.className = 'cvm-result cvm-result-' + type;
	}

	function euro(v) { return Number(v).toLocaleString('it-IT', { style: 'currency', currency: 'EUR' }); }

	function askAmount(text, def, max) {
		var raw = window.prompt(text, String(def).replace('.', ','));
		if (raw === null) { return null; }
		var v = parseFloat(String(raw).replace(/\s/g, '').replace(',', '.'));
		if (isNaN(v) || v < 0 || (max !== undefined && v > max + 0.001)) {
			window.alert('Importo non valido' + (max !== undefined ? ' (massimo ' + euro(max) + ')' : '') + '.');
			return null;
		}
		return Math.round(v * 100) / 100;
	}

	/* ---------- Righe ripetibili (extra, codici sconto) ---------- */

	document.addEventListener('click', function (e) {
		var add = e.target.closest('[data-cvm-add-row]');
		if (add) {
			e.preventDefault();
			var rep = add.closest('.cvm-rep');
			var tpl = rep.querySelector('.cvm-rep-row.is-template');
			var rows = rep.querySelectorAll('.cvm-rep-row');
			var next = 0;
			Array.prototype.forEach.call(rows, function (r) { next = Math.max(next, (+r.getAttribute('data-index') || 0) + 1); });
			var clone = tpl.cloneNode(true);
			clone.classList.remove('is-template');
			clone.hidden = false;
			clone.setAttribute('data-index', next);
			Array.prototype.forEach.call(clone.querySelectorAll('[name]'), function (input) {
				input.name = input.name.replace(/\[\d+\](?=\[[a-z_]+\]$)/, '[' + next + ']');
				input.disabled = false;
			});
			tpl.parentNode.insertBefore(clone, tpl);
			var first = clone.querySelector('input[type=text]');
			if (first) { first.focus(); }
			return;
		}
		var rem = e.target.closest('.cvm-rep-remove');
		if (rem) {
			e.preventDefault();
			var row = rem.closest('.cvm-rep-row');
			var key = row.querySelector('.cvm-rep-key');
			if (key) { key.value = ''; }
			row.classList.add('is-removed');
			return;
		}

		/* ---------- Azioni sui pagamenti ---------- */

		var refund = e.target.closest('[data-cvm-refund]');
		if (refund) {
			var box = refund.closest('[data-booking]');
			var max = parseFloat(refund.getAttribute('data-max'));
			var amount = askAmount('Quanto rimborsare? (massimo ' + euro(max) + ')', max, max);
			if (amount === null || amount <= 0) { return; }
			refund.disabled = true;
			post('direct/bookings/' + box.getAttribute('data-booking') + '/refund', { payment_id: +refund.getAttribute('data-cvm-refund'), amount: amount })
				.then(function (d) { result(refund, d.message || 'Fatto.', 'ok'); setTimeout(function () { location.reload(); }, 1200); })
				.catch(function (err) { result(refund, err.message, 'err'); refund.disabled = false; });
			return;
		}

		var cancel = e.target.closest('[data-cvm-cancel]');
		if (cancel) {
			var id = cancel.getAttribute('data-cvm-cancel');
			var paid = parseFloat(cancel.getAttribute('data-paid'));
			var suggest = parseFloat(cancel.getAttribute('data-suggest'));
			var refundAmount = 0;
			if (paid > 0) {
				refundAmount = askAmount('Cancellare la prenotazione. Quanto rimborsare all\'ospite?\nIncassato: ' + euro(paid) + ' · secondo le tue regole: ' + euro(suggest), suggest, paid);
				if (refundAmount === null) { return; }
			} else if (!window.confirm('Liberare le date di questa prenotazione?')) {
				return;
			}
			cancel.disabled = true;
			post('direct/bookings/' + id + '/cancel', { refund: refundAmount, notify: true })
				.then(function (d) { result(cancel, d.message || 'Fatto.', 'ok'); setTimeout(function () { location.reload(); }, 1400); })
				.catch(function (err) { result(cancel, err.message, 'err'); cancel.disabled = false; });
			return;
		}

		var sec = e.target.closest('[data-cvm-security]');
		if (sec) {
			var b = sec.closest('[data-booking]');
			var smax = parseFloat(sec.getAttribute('data-max'));
			var samount = askAmount('Quanto trattenere dalla cauzione? (massimo ' + euro(smax) + ', il resto si libera)', smax, smax);
			if (samount === null || samount <= 0) { return; }
			sec.disabled = true;
			post('direct/bookings/' + b.getAttribute('data-booking') + '/security', { action: 'capture', amount: samount })
				.then(function (d) { result(sec, d.message || 'Fatto.', 'ok'); setTimeout(function () { location.reload(); }, 1200); })
				.catch(function (err) { result(sec, err.message, 'err'); sec.disabled = false; });
		}
	});

	/* ---------- Generatore del codice iframe ---------- */

	var gen = document.querySelector('.cvm-embed-gen');
	if (gen) {
		var out = document.getElementById('cvm-embed-code');
		var open = document.getElementById('cvm-embed-open');
		var update = function () {
			var url = new URL(gen.getAttribute('data-base'));
			Array.prototype.forEach.call(gen.querySelectorAll('[data-gen]'), function (s) {
				if (s.value) { url.searchParams.set(s.getAttribute('data-gen'), s.value); }
			});
			var origin = gen.getAttribute('data-origin');
			var id = 'cvm-frame-' + (url.searchParams.get('cvm_embed') || 'booking');
			var height = url.searchParams.get('cvm_embed') === 'search' ? 120 : 760;
			out.value = '<iframe id="' + id + '" src="' + url.toString() + '" title="Prenota" loading="lazy" style="width:100%;border:0;min-height:' + height + 'px" allow="payment"></iframe>\n' +
				'<script>window.addEventListener("message",function(e){if(e.origin!=="' + origin + '"||!e.data||e.data.cvm!=="height")return;' +
				'var f=document.getElementById("' + id + '");if(f)f.style.height=e.data.height+"px";});<\/script>';
			open.href = url.toString();
		};
		gen.addEventListener('change', update);
		update();
	}
})();
