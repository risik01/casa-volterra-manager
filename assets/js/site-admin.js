/* Casa Volterra Manager — pagina Sito nuovo: scelta delle foto. */
document.addEventListener('click', function (e) {
	'use strict';
	var b = e.target.closest('[data-pick]'), box, field, frame;
	if (!b || !window.wp || !window.wp.media) { return; }
	box = b.closest('[data-photos]'); field = box.querySelector('input');
	frame = window.wp.media({ title: 'Scegli le foto', multiple: b.hasAttribute('data-many') ? 'add' : false, library: { type: 'image' } });
	frame.on('open', function () {
		field.value.split(',').filter(Boolean).forEach(function (id) { var a = window.wp.media.attachment(Number(id)); a.fetch(); frame.state().get('selection').add(a); });
	});
	frame.on('select', function () {
		var pics = box.querySelector('[data-pics]'), ids = [];
		pics.replaceChildren();
		frame.state().get('selection').each(function (m) {
			var a = m.toJSON(), i = document.createElement('img');
			ids.push(a.id); i.alt = ''; i.src = a.sizes && a.sizes.thumbnail ? a.sizes.thumbnail.url : a.url; i.style.cssText = 'width:90px;height:64px;object-fit:cover;margin-right:4px'; pics.appendChild(i);
		});
		field.value = ids.join(',');
	});
	frame.open();
});

/* Copia delle traduzioni inglesi, poche per volta. */
document.addEventListener('click', function (e) {
	'use strict';
	var b = e.target.closest('[data-site-en]'), C = window.CVM_ADMIN || {}, msg, last = -1;
	if (!b) { return; }
	msg = document.querySelector('[data-en-msg]'); b.disabled = true;
	(function next() {
		fetch(C.rest.replace(/\/$/, '') + '/site-english', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce } })
			.then(function (r) { if (!r.ok) { throw new Error(); } return r.json(); })
			.then(function (d) {
				document.querySelector('[data-en-count]').textContent = d.have + ' su ' + d.total;
				if (d.left > 0 && !(d.done === 0 && d.left === last)) { last = d.left; msg.textContent = 'Ne mancano ' + d.left + '…'; next(); return; }
				msg.textContent = d.have === d.total ? 'Fatto.' : (d.total - d.have) + ' non ancora tradotti: riprovo domani.'; b.disabled = false;
			})
			.catch(function () { msg.textContent = 'Non riuscito, riprova.'; b.disabled = false; });
	}());
});
