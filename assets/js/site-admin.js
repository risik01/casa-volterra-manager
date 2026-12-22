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
