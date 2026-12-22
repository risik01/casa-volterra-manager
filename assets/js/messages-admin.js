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
		var id = e.target.getAttribute && e.target.getAttribute('data-msg-template');
		if (!id || !e.target.value) { return; }
		var area = e.target.form.querySelector('textarea');
		var box = e.target.form.querySelector('.cvm-result');
		if (area.value.trim() && !window.confirm('Sostituire il testo già scritto?')) { return; }
		post('messages/render', { booking: Number(id), template: e.target.value }).then(function (d) {
			area.value = d.body;
			box.textContent = d.missing.length ? 'Da completare: ' + d.missing.join(', ') : '';
			box.className = 'cvm-result' + (d.missing.length ? ' cvm-result-error' : '');
		}).catch(function (err) { box.textContent = err.message; box.className = 'cvm-result cvm-result-error'; });
	});
}());
