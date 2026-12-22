/* Casa Volterra Manager — chat nella guida dell'ospite. */
(function () {
	'use strict';
	var box = document.querySelector('[data-chat]');
	if (!box) { return; }
	var C = JSON.parse(box.getAttribute('data-chat')), log = box.querySelector('.chat-log'), form = box.querySelector('form'), area = form.querySelector('textarea'), go = form.querySelector('button'), chips = box.querySelector('.chips'), busy = false;

	function bubble(from, text, cls) {
		var d = document.createElement('div');
		d.className = 'b ' + from + (cls ? ' ' + cls : '');
		d.textContent = text;
		log.appendChild(d);
		log.scrollTop = log.scrollHeight;
		return d;
	}
	function size() { area.style.height = 'auto'; area.style.height = Math.min(area.scrollHeight + 2, 160) + 'px'; }

	C.log.forEach(function (m) { bubble(m.from, m.text); });
	chips.hidden = C.log.length > 0;

	function ask(text) {
		text = text.trim();
		if (busy || !text) { return; }
		busy = true; go.disabled = true; chips.hidden = true;
		bubble('guest', text); area.value = ''; size();
		var wait = bubble('assistant', C.t.wait, 'wait'), past = C.log.slice(-10), headers = { 'Content-Type': 'application/json' };
		if (C.nonce) { headers['X-WP-Nonce'] = C.nonce; }
		fetch(C.url, { method: 'POST', credentials: C.nonce ? 'same-origin' : 'omit', headers: headers, body: JSON.stringify({ token: C.token, text: text, lang: C.lang, fase: C.fase, log: C.nonce ? past : undefined }) })
			.then(function (r) { return r.json(); })
			.catch(function () { return { ok: false, code: 'fail', note: 'write', retry: true }; })
			.then(function (d) {
				wait.remove();
				C.log.push({ from: 'guest', text: text });
				if (d.ok && d.reply) { bubble('assistant', d.reply); C.log.push({ from: 'assistant', text: d.reply }); }
				if (!d.ok) { bubble('assistant', C.t[d.code] || C.t.fail); if (d.retry) { area.value = text; size(); } }
				if (d.note || !d.ok) { bubble('note', C.t[d.note] || C.t.write); }
				busy = false; go.disabled = false;
			});
	}
	form.addEventListener('submit', function (e) { e.preventDefault(); ask(area.value); });
	area.addEventListener('input', size);
	area.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); ask(area.value); } });
	chips.addEventListener('click', function (e) { if (e.target.tagName === 'BUTTON') { ask(e.target.textContent); } });
}());
