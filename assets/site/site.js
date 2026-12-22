/* Casa Volterra — sito: date della ricerca e foto a tutto schermo. */
(function () {
	'use strict';
	var from = document.querySelector('[name=cvm_from]'), to = document.querySelector('[name=cvm_to]');
	function plus(d, n) { var x = new Date(d + 'T12:00:00Z'); x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10); }
	if (from && to) {
		var q = new URLSearchParams(location.search);
		if (q.get('cvm_from')) { from.value = q.get('cvm_from'); to.value = q.get('cvm_to') || ''; document.querySelector('[name=cvm_adults]').value = q.get('cvm_adults') || '2'; }
		from.addEventListener('change', function () { if (!from.value) { return; } to.min = plus(from.value, 1); if (!to.value || to.value <= from.value) { to.value = plus(from.value, 2); } });
	}
	var box = document.querySelector('.s-photo');
	if (!box || !box.showModal) { return; }
	var img = box.querySelector('img'), cap = box.querySelector('p'), set = [], at = 0, name = '';
	function show(i) { at = (i + set.length) % set.length; img.src = set[at].dataset.photo; img.alt = name; cap.textContent = name + ', ' + (at + 1) + '/' + set.length; }
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-photo]'), room;
		if (b) { room = b.closest('[data-room]'); name = room.dataset.room; set = Array.prototype.slice.call(room.querySelectorAll('[data-photo]')); show(set.indexOf(b)); box.showModal(); return; }
		if (e.target.closest('.s-prev')) { show(at - 1); } else if (e.target.closest('.s-next')) { show(at + 1); } else if (e.target.closest('.s-x') || e.target === box) { box.close(); }
	});
	box.addEventListener('keydown', function (e) { if (e.key === 'ArrowLeft') { show(at - 1); } if (e.key === 'ArrowRight') { show(at + 1); } });
	box.addEventListener('close', function () { img.removeAttribute('src'); if (set[at] && !set[at].hidden) { set[at].focus(); } });
}());
