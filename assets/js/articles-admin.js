/* Casa Volterra Manager — pagina Articoli. */
(function () {
	'use strict';
	var C = window.CVM_ADMIN || {}, box = document.querySelector('.cvm-articles .cvm-result');
	if (!box) { return; }
	function say(t, k) { box.textContent = t; box.className = 'cvm-result cvm-result-' + k; box.scrollIntoView({ block: 'nearest' }); }
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-art]'), pic = e.target.closest('[data-art-pic]'), wrap, body, frame;
		if (pic && window.wp && window.wp.media) {
			wrap = pic.closest('td');
			frame = window.wp.media({ title: 'Scegli una foto', multiple: false, library: { type: 'image' } });
			frame.on('select', function () {
				var a = frame.state().get('selection').first().toJSON(), i = document.createElement('img');
				wrap.querySelector('[data-f]').value = a.id;
				i.src = (a.sizes && a.sizes.thumbnail ? a.sizes.thumbnail.url : a.url); i.width = 90; i.alt = '';
				wrap.querySelector('[data-pic]').replaceChildren(i);
			});
			frame.open();
			return;
		}
		if (!b || (b.dataset.ask && !window.confirm(b.dataset.ask))) { return; }
		wrap = b.closest('[data-article],[data-topic]');
		body = { 'do': b.dataset.art, id: wrap.dataset.article || wrap.dataset.topic };
		if (b.dataset.art === 'save') {
			body.topic = { category: Number(wrap.querySelector('.cvm-art-cat').value) };
			wrap.querySelectorAll('[data-f]').forEach(function (f) { body.topic[f.dataset.f] = f.type === 'checkbox' ? f.checked : f.value; });
		}
		b.disabled = true;
		fetch(C.rest + 'articles', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
			.then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message); } return d; }); })
			.then(function (d) { say(d.message, 'ok'); window.setTimeout(function () { window.location.reload(); }, 1200); })
			.catch(function (x) { b.disabled = false; say(x.message, 'err'); });
	});
}());
