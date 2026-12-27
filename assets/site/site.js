/* Casa Volterra — sito: slide, entrate allo scorrimento, contatori, foto a tutto schermo, menu. */
(function () {
	'use strict';
	var still = matchMedia('(prefers-reduced-motion: reduce)').matches, each = function (s, f, r) { Array.prototype.forEach.call((r || document).querySelectorAll(s), f); };
	document.documentElement.classList.add('js');

	/* Slide */
	each('[data-slides]', function (root) {
		var s = root.querySelectorAll('.s-slide'), dots = root.querySelectorAll('[data-go]'), at = 0, timer, ms = Number(root.dataset.slides), pause = root.querySelector('.s-pause'), stop = still, x0 = null;
		if (s.length < 2) { return; }
		function go(i) {
			each('.was', function (e) { e.classList.remove('was'); }, root);
			s[at].classList.remove('on'); s[at].classList.add('was'); if (dots[at]) { dots[at].removeAttribute('aria-current'); }
			at = (i + s.length) % s.length;
			s[at].classList.remove('was'); s[at].classList.add('on'); if (dots[at]) { dots[at].setAttribute('aria-current', 'true'); }
			run();
		}
		function run() { clearTimeout(timer); if (ms && !stop && !document.hidden) { timer = setTimeout(function () { go(at + 1); }, ms); } }
		root.addEventListener('click', function (e) {
			var b = e.target.closest('button'); if (!b) { return; }
			if (b.classList.contains('s-prev')) { go(at - 1); } else if (b.classList.contains('s-next')) { go(at + 1); } else if (b.dataset.go) { go(Number(b.dataset.go)); } else if (b === pause) { stop = !stop; pause.setAttribute('aria-pressed', String(stop)); run(); }
		});
		root.addEventListener('touchstart', function (e) { x0 = e.touches[0].clientX; }, { passive: true });
		root.addEventListener('touchend', function (e) { var d = e.changedTouches[0].clientX - x0; if (x0 !== null && Math.abs(d) > 50) { go(at + (d < 0 ? 1 : -1)); } x0 = null; });
		document.addEventListener('visibilitychange', run);
		if (pause) { pause.setAttribute('aria-pressed', String(stop)); }
		run();
	});

	/* Eventi e news a scorrimento */
	each('.s-strip-wrap', function (w) {
		var l = w.querySelector('[data-strip]'), a = w.querySelector('.s-prev'), b = w.querySelector('.s-next');
		function upd() { a.disabled = l.scrollLeft < 8; b.disabled = l.scrollLeft + l.clientWidth > l.scrollWidth - 8; }
		function mv(d) { l.scrollBy({ left: d * (l.firstElementChild.offsetWidth + 24), behavior: still ? 'auto' : 'smooth' }); }
		a.addEventListener('click', function () { mv(-1); }); b.addEventListener('click', function () { mv(1); });
		l.addEventListener('scroll', upd, { passive: true }); addEventListener('resize', upd); upd();
	});

	/* Entrate e contatori */
	function count(e) {
		var to = Number(e.dataset.count), t0;
		if (still) { return; }
		requestAnimationFrame(function f(t) { t0 = t0 || t; var k = Math.min(1, (t - t0) / 1400); e.textContent = Math.round(to * (1 - Math.pow(1 - k, 3))); if (k < 1) { requestAnimationFrame(f); } });
	}
	if ('IntersectionObserver' in window) {
		var io = new IntersectionObserver(function (l) { l.forEach(function (x) { if (x.isIntersecting) { io.unobserve(x.target); x.target.classList.add('in'); each('[data-count]', count, x.target); } }); }, { rootMargin: '0px 0px -8% 0px' });
		each('[data-in]', function (e) { var n = Array.prototype.indexOf.call(e.parentElement.children, e); e.style.setProperty('--n', Math.min(n, 5)); io.observe(e); });
	} else { each('[data-in]', function (e) { e.classList.add('in'); }); }

	/* Copia codice */
	each('[data-copy]', function (b) {
		var old = b.textContent;
		b.addEventListener('click', function () { navigator.clipboard.writeText(b.dataset.copy).then(function () { b.textContent = b.dataset.done; setTimeout(function () { b.textContent = old; }, 2500); }, function () {}); });
	});

	/* Menu */
	var burger = document.querySelector('.s-burger'), menu = document.getElementById('menu');
	burger.addEventListener('click', function () { burger.setAttribute('aria-expanded', String(menu.classList.toggle('open'))); });

	/* Date */
	var from = document.querySelector('[name=cvm_from]'), to = document.querySelector('[name=cvm_to]');
	function plus(d, n) { var x = new Date(d + 'T12:00:00Z'); x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10); }
	if (from && to) {
		var q = new URLSearchParams(location.search);
		if (q.get('cvm_from')) { from.value = q.get('cvm_from'); to.value = q.get('cvm_to') || ''; document.querySelector('[name=cvm_adults]').value = q.get('cvm_adults') || '2'; }
		from.addEventListener('change', function () { if (!from.value) { return; } to.min = plus(from.value, 1); if (!to.value || to.value <= from.value) { to.value = plus(from.value, 2); } });
	}

	/* Analytics: parte solo dopo il consenso. La scelta vale 6 mesi. */
	var ck = document.querySelector('.s-cookie');
	if (ck) {
		var had = (document.cookie.match(/(?:^|; )cvm_cookie=(si|no)/) || [])[1], on = false, wasOpen;
		var clean = function () { // Date, codici e link personali non escono dal sito: restano solo quelli delle campagne.
			var u = new URLSearchParams(location.search), k = new URLSearchParams(); u.forEach(function (v, n) { if (/^(utm_|gclid$|gbraid$|wbraid$)/.test(n)) { k.set(n, v); } }); return location.origin + location.pathname + (k.toString() ? '?' + k : '');
		};
		var load = function () {
			if (on) { return; } on = true;
			window.dataLayer = window.dataLayer || []; window.gtag = function () { window.dataLayer.push(arguments); };
			window.gtag('consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'granted' });
			window.gtag('js', new Date()); window.gtag('config', ck.dataset.ga, { send_page_view: had === 'si' || !ck.dataset.all, page_location: clean(), allow_google_signals: false, allow_ad_personalization_signals: false });
			var s = document.createElement('script'); s.async = true; s.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(ck.dataset.ga); document.head.appendChild(s);
		};
		var wipe = function () {
			var d = location.hostname.split('.');
			document.cookie.split('; ').forEach(function (c) { var n = c.split('=')[0]; if (!/^_ga/.test(n)) { return; } for (var i = 0; i < d.length - 1; i++) { document.cookie = n + '=; path=/; max-age=0; domain=.' + d.slice(i).join('.'); } document.cookie = n + '=; path=/; max-age=0'; });
		};
		var choose = function (v) {
			document.cookie = 'cvm_cookie=' + v + '; path=/; max-age=15552000; samesite=lax' + (location.protocol === 'https:' ? '; secure' : ''); ck.hidden = true;
			if (wasOpen) { wasOpen.focus(); }
			if (v === 'si') { load(); } else { window['ga-disable-' + ck.dataset.ga] = true; wipe(); if (on) { location.reload(); } }
		};
		/* Chi non ha accettato si conta lo stesso, dal nostro server e senza cookie. */
		window.cvmVisit = function (n, p) {
			var g = typeof window.gtag === 'function';
			if (g && n !== 'page_view') { p = p || {}; p.transport_type = 'beacon'; window.gtag('event', n, p); }
			if (!ck.dataset.all || !navigator.sendBeacon) { return; }
			navigator.sendBeacon(ck.dataset.all, new Blob([JSON.stringify({ e: n, u: clean(), t: document.title, r: document.referrer, l: navigator.language || '', g: g ? 1 : 0, p: p || {} })], { type: 'text/plain' }));
		};
		if (had === 'si') { load(); window.cvmVisit('page_view'); } else { window.cvmVisit('page_view'); if (!had) { ck.hidden = false; } }
		ck.querySelector('[data-yes]').addEventListener('click', function () { choose('si'); });
		ck.querySelector('[data-no]').addEventListener('click', function () { choose('no'); });
		each('[data-cookie]', function (b) { b.addEventListener('click', function () { wasOpen = b; ck.hidden = false; ck.querySelector('h2').focus(); }); });
	}

	/* Clic sulle pagine degli ospiti e inizio di una prenotazione: stessi nomi di prima, così lo storico in Analytics continua. */
	document.addEventListener('click', function (e) {
		var a = e.target.closest('[data-ev]'), z = a ? null : e.target.closest('[data-ev-in]'), l = a || (z && e.target.closest('a'));
		if (l && window.cvmVisit) { window.cvmVisit('guest_button_click', { button_id: a ? a.dataset.ev : z.dataset.evIn, button_label: (l.getAttribute('aria-label') || l.textContent || '').trim().slice(0, 80), destination: l.href || '' }); }
	}, true);
	var bk = document.querySelector('.cvm-bw'), begun = false;
	if (bk) { bk.addEventListener('pointerdown', function () { if (!begun && window.cvmVisit) { begun = true; window.cvmVisit('guest_smoobu_start', { component: 'cvm_booking' }); } }, true); }

	/* Foto a tutto schermo */
	var box = document.querySelector('.s-photo');
	if (!box || !box.showModal) { return; }
	var img = box.querySelector('img'), cap = box.querySelector('p'), set = [], at = 0, back;
	function show(i) { at = (i + set.length) % set.length; img.src = set[at].dataset.photo; img.alt = set[at].getAttribute('aria-label') || ''; cap.textContent = (at + 1) + ' / ' + set.length; }
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-photo]'), all = e.target.closest('[data-open-gal]');
		if (all) { b = all.closest('section').querySelector('[data-photo]'); }
		if (b) { back = all || b; set = Array.prototype.slice.call(b.closest('[data-set]').querySelectorAll('[data-photo]')); show(set.indexOf(b)); box.showModal(); }
	});
	box.addEventListener('click', function (e) { if (e.target.closest('.s-prev')) { show(at - 1); } else if (e.target.closest('.s-next')) { show(at + 1); } else if (e.target.closest('.s-x') || e.target === box) { box.close(); } });
	box.addEventListener('keydown', function (e) { if (e.key === 'ArrowLeft') { show(at - 1); } if (e.key === 'ArrowRight') { show(at + 1); } });
	box.addEventListener('close', function () { img.removeAttribute('src'); if (back) { back.focus(); } });
}());
