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
			post('messages/ai-test', { body: f.querySelector('textarea').value }).then(function (d) {
				box.textContent = ''; out.hidden = false;
				out.querySelector('strong').textContent = d.label + '.';
				out.querySelector('span').textContent = d.reason;
				out.querySelector('blockquote').textContent = d.reply; out.querySelector('blockquote').hidden = !d.reply;
			}).catch(function (x) { box.textContent = x.message; box.className = 'cvm-result cvm-result-error'; }).then(function () { b.disabled = false; });
			return;
		}
		var reply = f.getAttribute('data-msg-reply');
		var send = f.getAttribute('data-msg-send');
		if (!reply && !send) { return; }
		e.preventDefault();
		if (send && f.getAttribute('data-status') === 'unknown' && !window.confirm('Forse questo messaggio è già arrivato. Hai controllato sul portale e vuoi rimandarlo?')) { return; }
		run(f.querySelector('button.button-primary'), post(reply ? 'messages/booking/' + reply : 'messages/' + send + '/send', { body: f.querySelector('textarea').value }), f.querySelector('.cvm-result'));
	});

	document.addEventListener('click', function (e) {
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
