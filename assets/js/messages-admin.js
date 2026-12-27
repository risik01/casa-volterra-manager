/* Casa Volterra Manager — pagina Messaggi. */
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
			return res.json().catch(function () { return {}; }).then(function (d) {
				if (!res.ok || d.ok === false) { throw new Error(d.message || ('Errore HTTP ' + res.status)); }
				return d;
			});
		});
	}

	function run(btn, promise, box) {
		btn.disabled = true;
		return promise.then(function (d) {
			if (box) { box.textContent = d.message || ''; box.className = 'cvm-result cvm-result-ok'; }
			window.location.reload();
		}).catch(function (e) {
			btn.disabled = false;
			if (box) { box.textContent = e.message; box.className = 'cvm-result cvm-result-error'; }
		});
	}

	var flow = document.querySelector('.cvm-msg-flow');
	if (flow) { flow.scrollTop = flow.scrollHeight; }

	var giro = document.querySelector('[data-giro]');
	if (giro) {
		giro.addEventListener('click', function () {
			var box = giro.parentNode.querySelector('.cvm-result'), out = document.querySelector('[data-giro-out]');
			var say = function (to, cls, text, note) {
				var d = document.createElement('div'), t = document.createElement('div'), s = document.createElement('small');
				d.className = 'cvm-msg cvm-msg-' + cls; t.textContent = text; t.style.whiteSpace = 'pre-line'; s.textContent = note || '';
				d.appendChild(t); if (note) { d.appendChild(s); } to.appendChild(d);
			};
			var go = function (ch, n, last) {
				var to = out.querySelector('[data-ch="' + ch + '"]');
				if (!n) { to.textContent = ''; }
				box.textContent = 'Passo ' + (n + 1) + ', ' + (ch === 'booking' ? 'Booking.com' : 'Airbnb') + '…';
				return post('messages/giro', { channel: ch, step: n }).then(function (d) {
					if (d.label && d.label !== last) { var h = document.createElement('p'); h.className = 'cvm-muted'; h.textContent = d.label; to.appendChild(h); }
					d.items.forEach(function (i) { say(to, i.from, i.text, i.note); });
					return d.done ? null : go(ch, n + 1, d.label);
				});
			};
			giro.disabled = true; out.hidden = false; box.className = 'cvm-result';
			go('booking', 0, '').then(function () { return go('airbnb', 0, ''); }).then(function () {
				box.textContent = 'Giro finito.'; box.className = 'cvm-result cvm-result-ok';
			}).catch(function (x) { box.textContent = x.message; box.className = 'cvm-result cvm-result-error'; }).then(function () { giro.disabled = false; });
		});
	}

	document.addEventListener('submit', function (e) {
		var f = e.target;
		if (f.hasAttribute('data-ai-test')) {
			e.preventDefault();
			var b = f.querySelector('button'), box = f.querySelector('.cvm-result'), out = f.querySelector('.cvm-ai-out');
			b.disabled = true; out.hidden = true; box.className = 'cvm-result'; box.textContent = 'Ci penso…';
			post('messages/ai-test', { body: f.querySelector('textarea').value, phase: f.querySelector('select').value }).then(function (d) {
				box.textContent = ''; out.hidden = false;
				out.querySelector('strong').textContent = d.label + (d.urgent ? ', urgente' : '') + '.';
				out.querySelector('span').textContent = d.reason + (d.missing ? ' Non sapeva: ' + d.missing + '.' : '');
				out.querySelector('blockquote').textContent = d.reply; out.querySelector('blockquote').hidden = !d.reply;
			}).catch(function (x) { box.textContent = x.message; box.className = 'cvm-result cvm-result-error'; }).then(function () { b.disabled = false; });
			return;
		}
		if (f.hasAttribute('data-ai-cards')) {
			e.preventDefault();
			var cards = [].map.call(f.querySelectorAll('[data-group] [data-card]'), function (c) {
				var v = function (k) { return c.querySelector('[data-f="' + k + '"]'); };
				return { id: c.getAttribute('data-card'), group: c.parentNode.getAttribute('data-group'), title: v('title').value, body: v('body').value, active: v('active').checked };
			});
			unsaved = false;
			run(f.querySelector('button.button-primary'), post('messages/ai-cards', { cards: cards }), f.querySelector('.submit .cvm-result'));
			return;
		}
		var reply = f.getAttribute('data-msg-reply');
		var send = f.getAttribute('data-msg-send');
		var mail = f.getAttribute('data-mail-reply');
		if (mail || f.hasAttribute('data-mail-new')) {
			e.preventDefault();
			run(f.querySelector('button.button-primary'), post('mail/' + (mail || 'new'), mail ? { body: f.querySelector('textarea').value } : { box: f.box.value, to: f.to.value, subject: f.subject.value, body: f.querySelector('textarea').value }).then(function (d) {
				if (!mail) { location.href = 'admin.php?page=cvm-messages&mail=' + d.id; }
				return d;
			}), f.querySelector('.cvm-result'));
			return;
		}
		if (!reply && !send) { return; }
		e.preventDefault();
		if (send && f.getAttribute('data-status') === 'unknown' && !window.confirm('Forse questo messaggio è già arrivato. Hai controllato sul portale e vuoi rimandarlo?')) { return; }
		run(f.querySelector('button.button-primary'), post(reply ? 'messages/booking/' + reply : 'messages/' + send + '/send', { body: f.querySelector('textarea').value }), f.querySelector('.cvm-result'));
	});

	var unsaved = false;
	window.addEventListener('beforeunload', function (e) { if (unsaved) { e.preventDefault(); } });
	document.addEventListener('input', function (e) {
		var c = e.target.closest('[data-card]');
		if (!c) { return; }
		unsaved = true;
		if (e.target.getAttribute('data-f') === 'title') { c.querySelector('summary strong').textContent = e.target.value || 'Nuova scheda'; }
	});

	document.addEventListener('click', function (e) {
		var add = e.target.closest('[data-card-add]'), del = e.target.closest('[data-card-del]'), gaps = e.target.closest('[data-gaps-clear]');
		if (add) {
			var tpl = document.querySelector('[data-ai-cards] template').content.firstElementChild.cloneNode(true);
			document.querySelector('[data-group="' + add.getAttribute('data-card-add') + '"]').appendChild(tpl);
			tpl.querySelector('input').focus(); unsaved = true;
		}
		if (del && window.confirm('Eliminare questa scheda? Sparisce quando salvi.')) { del.closest('[data-card]').remove(); unsaved = true; }
		if (gaps) { run(gaps, post('messages/ai-cards', { clear_gaps: true }), gaps.parentNode.querySelector('.cvm-result')); }
		var pull = e.target.closest('[data-msg-pull]');
		var skip = e.target.closest('[data-msg-skip]');
		var sug = e.target.closest('[data-msg-suggest]');
		if (sug) { run(sug, post('messages/booking/' + sug.getAttribute('data-msg-suggest') + '/suggest'), sug.parentNode.querySelector('.cvm-result')); }
		if (pull) { run(pull, post('messages/pull'), pull.parentNode.querySelector('.cvm-result')); }
		if (skip) { run(skip, post('messages/' + skip.getAttribute('data-msg-skip') + '/skip'), skip.parentNode.querySelector('.cvm-result')); }
	});

	document.addEventListener('change', function (e) {
		if (!e.target.matches || !e.target.matches('[data-msg-template],[data-msg-lang]')) { return; }
		var pick = e.target.form.querySelector('[data-msg-template]');
		var id = pick.getAttribute('data-msg-template');
		if (!pick.value) { return; }
		var area = e.target.form.querySelector('textarea');
		var box = e.target.form.querySelector('.cvm-result');
		if (area.value.trim() && !window.confirm('Sostituire il testo già scritto?')) { return; }
		post('messages/render', { booking: Number(id), template: pick.value, lang: e.target.form.querySelector('[data-msg-lang]').value }).then(function (d) {
			area.value = d.body;
			box.textContent = d.missing.length ? 'Da completare: ' + d.missing.join(', ') : '';
			box.className = 'cvm-result' + (d.missing.length ? ' cvm-result-error' : '');
		}).catch(function (err) { box.textContent = err.message; box.className = 'cvm-result cvm-result-error'; });
	});

	/* Messaggi automatici: lingue, anteprima, orari, prova. */
	var tpls = document.querySelector('.cvm-tpls');
	if (tpls) {
		var sample = JSON.parse(tpls.getAttribute('data-sample'));
		var area = function (d) { return d.querySelector('textarea:not([hidden])'); };
		var draw = function (d) {
			var a = area(d), v = sample[a.dataset.l], out = d.querySelector('.cvm-tpl-bubble');
			out.textContent = '';
			a.value.trim().split(/(\{[a-z_]+\})/).forEach(function (part) {
				var m = /^\{([a-z_]+)\}$/.exec(part), n;
				if (!m) { out.append(part); return; }
				n = document.createElement(v[m[1]] ? 'span' : 'mark');
				if (/_link$/.test(m[1])) { n.className = 'is-link'; }
				n.textContent = v[m[1]] || part;
				out.append(n);
			});
		};
		tpls.addEventListener('toggle', function (e) { if (e.target.open && e.target.hasAttribute('data-tpl')) { draw(e.target); } }, true);
		tpls.addEventListener('input', function (e) {
			var d = e.target.closest('[data-tpl]'), r = e.target.closest('[data-days]');
			if (r) { r.querySelector('input[type=hidden]').value = Number(r.querySelector('input[type=number]').value || 0) * Number(r.querySelector('select').value); }
			if (e.target.tagName === 'TEXTAREA') { draw(d); }
		});
		tpls.addEventListener('click', function (e) {
			var b = e.target.closest('button'), d = b && b.closest('[data-tpl]'), a = d && area(d), box = d && d.querySelector('.cvm-result');
			if (!d) { return; }
			if (b.dataset.l) {
				[].forEach.call(d.querySelectorAll('[role=tab]'), function (x) { x.setAttribute('aria-selected', String(x === b)); });
				[].forEach.call(d.querySelectorAll('textarea'), function (x) { x.hidden = x.dataset.l !== b.dataset.l; });
				draw(d);
			}
			if (b.dataset.var) { a.setRangeText(b.dataset.var, a.selectionStart, a.selectionEnd, 'end'); a.focus(); draw(d); }
			if (b.hasAttribute('data-tpl-reset') && (a.value === a.dataset.default || window.confirm('Rimettere il testo di partenza in questa lingua? Vale quando salvi.'))) { a.value = a.dataset.default; draw(d); }
			if (b.hasAttribute('data-tpl-test')) {
				b.disabled = true; box.className = 'cvm-result'; box.textContent = 'Invio…';
				post('messages/template-test', { lang: a.dataset.l, body: a.value }).then(function (r) { box.textContent = r.message; box.className = 'cvm-result cvm-result-ok'; }).catch(function (x) { box.textContent = x.message; box.className = 'cvm-result cvm-result-error'; }).then(function () { b.disabled = false; });
			}
		});
	}
}());
