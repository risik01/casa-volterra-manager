/* Casa Volterra Manager — azioni delle pagine Collegamenti, Cruscotto e Strumenti. */
(function () {
	'use strict';

	var C = window.CVM_ADMIN || {};

	function call(method, endpoint, body) {
		return fetch(C.rest + endpoint, {
			method: method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' },
			body: body ? JSON.stringify(body) : undefined
		}).then(function (res) {
			return res.text().then(function (txt) {
				var data = null;
				try { data = txt ? JSON.parse(txt) : null; } catch (e) { data = null; }
				if (!res.ok) {
					throw new Error((data && data.message) || ('Errore HTTP ' + res.status));
				}
				return data || {};
			});
		});
	}

	function resultBox(btn) {
		var scope = btn.closest('.cvm-sub, .cvm-card, section, .cvm-section');
		var box = scope ? scope.querySelector('.cvm-result') : null;
		// Preferisce il riquadro subito dopo il gruppo di pulsanti.
		var next = btn.parentElement && btn.parentElement.nextElementSibling;
		if (next && next.classList && next.classList.contains('cvm-result')) {
			box = next;
		}
		return box;
	}

	function show(box, msg, type) {
		if (!box) {
			window.alert(msg);
			return;
		}
		box.textContent = msg;
		box.className = 'cvm-result cvm-result-' + type;
	}

	function collect(spec) {
		var out = {};
		spec.split(',').forEach(function (pair) {
			var parts = pair.split(':');
			var el = document.querySelector(parts[0]);
			if (!el) { return; }
			out[parts[1]] = el.type === 'checkbox' ? el.checked : el.value;
		});
		return out;
	}

	function summarize(data) {
		if (data.message) { return data.message; }
		if (data.summary) {
			if (data.summary.skipped) { return data.summary.skipped; }
			var parts = [];
			['beds24', 'ical'].forEach(function (k) {
				var s = data.summary[k];
				if (!s) { return; }
				var name = k === 'beds24' ? (s.simulated ? 'Simulazione' : 'Beds24') : 'iCal';
				parts.push(s.error ? name + ': errore — ' + s.error :
					name + ': ' + s.read + ' lette, ' + s.created + ' nuove, ' + s.updated + ' modificate, ' + s.cancelled + ' cancellate');
			});
			if (data.summary.rates && data.summary.rates.days) { parts.push('prezzi: ' + data.summary.rates.days + ' giorni'); }
			return parts.length ? parts.join(' · ') : 'Nessun collegamento attivo da sincronizzare.';
		}
		if (typeof data.created !== 'undefined') {
			return 'Lette ' + data.read + ', nuove ' + data.created + ', aggiornate ' + data.updated + ', saltate ' + data.skipped + '.';
		}
		if (typeof data.bookings !== 'undefined' && typeof data.rates !== 'undefined') {
			return 'Cancellate ' + data.bookings + ' prenotazioni e ' + data.rates + ' giorni di prezzi di prova.';
		}
		if (data.properties) { return 'Trovate ' + data.properties.length + ' strutture. Scegli la camera e salva.'; }
		if (data.token) { return 'Nuovo token generato. Aggiornalo in Home Assistant.'; }
		if (data.verify) {
			var vs = data.verify.summary || {};
			return vs.fail ? 'Verifica finita: ci sono controlli non riusciti, vedi sotto.' : (vs.warn ? 'Verifica finita: funziona, con qualche punto da sistemare.' : 'Verifica finita: tutto a posto.');
		}
		return 'Fatto.';
	}

	function renderVerify(container, r) {
		if (!container || !r) { return; }
		var icons = { ok: '\u2713', warn: '!', fail: '\u2715', skip: '\u2013' };
		var s = r.summary || {};
		var d = new Date((r.ts || 0) * 1000);
		container.innerHTML = '';
		var head = document.createElement('p');
		head.className = 'cvm-verify-head';
		head.textContent = 'Verifica delle ' + d.toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' }) +
			(r.simulated ? ' (simulazione)' : '') + ': ' + (s.ok || 0) + ' ok, ' + (s.warn || 0) + ' da sistemare, ' + (s.fail || 0) + ' non riuscite.';
		container.appendChild(head);
		var ul = document.createElement('ul');
		ul.className = 'cvm-checklist';
		(r.checks || []).forEach(function (c) {
			var li = document.createElement('li');
			li.className = 'cvm-check-' + c.status;
			var ic = document.createElement('span');
			ic.className = 'cvm-check-icon';
			ic.setAttribute('aria-hidden', 'true');
			ic.textContent = icons[c.status] || '';
			var body = document.createElement('div');
			var strong = document.createElement('strong');
			strong.textContent = c.label;
			var span = document.createElement('span');
			span.textContent = c.detail;
			body.appendChild(strong);
			body.appendChild(span);
			li.appendChild(ic);
			li.appendChild(body);
			ul.appendChild(li);
		});
		container.appendChild(ul);
	}

	function fillRooms(select, properties) {
		if (!select) { return; }
		var current = select.getAttribute('data-current') || '';
		select.innerHTML = '';
		var ph = document.createElement('option');
		ph.value = '';
		ph.textContent = '— Scegli la camera —';
		select.appendChild(ph);
		(properties || []).forEach(function (p) {
			(p.rooms || []).forEach(function (r) {
				var o = document.createElement('option');
				o.value = p.id + '|' + r.id;
				o.textContent = (p.name || ('Struttura ' + p.id)) + ' · ' + (r.name || ('Camera ' + r.id)) + ' (ID ' + r.id + ')';
				if (o.value === current) { o.selected = true; }
				select.appendChild(o);
			});
		});
		if (select.options.length === 2 && !current) {
			select.selectedIndex = 1;
		}
		select.dispatchEvent(new Event('change', { bubbles: true }));
	}

	document.addEventListener('click', function (e) {
		var copy = e.target.closest('[data-cvm-copy]');
		if (copy) {
			var field = document.querySelector(copy.getAttribute('data-cvm-copy'));
			if (field) {
				var done = function () {
					var old = copy.textContent;
					copy.textContent = 'Copiato';
					setTimeout(function () { copy.textContent = old; }, 1400);
				};
				if (navigator.clipboard && window.isSecureContext) {
					navigator.clipboard.writeText(field.value).then(done);
				} else {
					var type = field.type;
					field.type = 'text';
					field.select();
					document.execCommand('copy');
					field.type = type;
					done();
				}
			}
			return;
		}

		var toggle = e.target.closest('[data-cvm-toggle-secret]');
		if (toggle) {
			var input = document.querySelector(toggle.getAttribute('data-cvm-toggle-secret'));
			if (input) {
				input.type = input.type === 'password' ? 'text' : 'password';
				toggle.textContent = input.type === 'password' ? 'Mostra' : 'Nascondi';
			}
			return;
		}

		var remove = e.target.closest('.cvm-feed-remove');
		if (remove) {
			var row = remove.closest('.cvm-feed-row');
			var url = row && row.querySelector('.cvm-feed-url');
			if (url) { url.value = ''; }
			if (row) { row.classList.add('cvm-feed-removed'); }
			return;
		}

		var btn = e.target.closest('[data-cvm-post], [data-cvm-get]');
		if (!btn) { return; }
		e.preventDefault();
		var confirmText = btn.getAttribute('data-confirm');
		if (confirmText && !window.confirm(confirmText)) { return; }

		var isPost = btn.hasAttribute('data-cvm-post');
		var endpoint = btn.getAttribute(isPost ? 'data-cvm-post' : 'data-cvm-get');
		var box = resultBox(btn);
		var body = btn.getAttribute('data-input') ? collect(btn.getAttribute('data-input')) : null;

		btn.disabled = true;
		btn.setAttribute('aria-busy', 'true');
		show(box, 'In corso…', 'busy');

		call(isPost ? 'POST' : 'GET', endpoint, body).then(function (data) {
			if (data.properties && (btn.hasAttribute('data-fill-properties') || btn.hasAttribute('data-fill-select'))) {
				fillRooms(document.querySelector(btn.getAttribute('data-fill-select') || '#cvm-beds24-rooms'), data.properties);
			}
			var fill = btn.getAttribute('data-fill-input');
			if (fill) {
				var p = fill.split(':');
				var target = document.querySelector(p[0]);
				if (target && typeof data[p[1]] !== 'undefined') { target.value = data[p[1]]; }
			}
			if (data.verify && btn.getAttribute('data-render') === 'verify') {
				var scopeEl = btn.closest('.cvm-sub');
				renderVerify(scopeEl ? scopeEl.querySelector('[data-cvm-verify]') : null, data.verify);
			}
			show(box, summarize(data), data.verify && data.verify.summary && data.verify.summary.fail ? 'err' : 'ok');
			if (btn.getAttribute('data-reload') === '1') {
				setTimeout(function () { window.location.reload(); }, 900);
			}
		}).catch(function (err) {
			show(box, err.message, 'err');
		}).then(function () {
			btn.disabled = false;
			btn.removeAttribute('aria-busy');
		});
	});

	document.addEventListener('change', function (e) {
		if (e.target && e.target.id === 'cvm-beds24-rooms') {
			var parts = (e.target.value || '').split('|');
			var prop = document.getElementById('cvm-beds24-property');
			var room = document.getElementById('cvm-beds24-room');
			if (prop) { prop.value = parts[0] || ''; }
			if (room) { room.value = parts[1] || ''; }
		}
	});
})();
