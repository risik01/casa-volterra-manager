/* Casa Volterra Manager — calendario prenotazioni dell'area amministrativa. */
(function () {
	'use strict';

	var L = window.CVMLayout;
	var C = window.CVM_CAL || {};
	var root = document.getElementById('cvm-calendar');
	if (!root || !L) { return; }

	var MONTHS = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
	var MONTHS_SHORT = ['gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic'];
	var DAYS = ['dom', 'lun', 'mar', 'mer', 'gio', 'ven', 'sab'];
	var DAYS_LONG = ['domenica', 'lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato'];
	var STATUS = { confirmed: 'Confermata', request: 'Richiesta', pending: 'In pagamento', cancelled: 'Cancellata', block: 'Blocco' };
	var SOURCES = { beds24: 'Beds24', ical: 'iCal', smoobu: 'Smoobu (storico)', manual: 'Inserita qui', direct: 'Sito' };
	var CURRENCY = { EUR: '€', GBP: '£', USD: '$', CHF: 'CHF' };
	var weekStart = parseInt(C.weekStart, 10) === 0 ? 0 : 1;

	var now = new Date();
	var state = {
		year: now.getFullYear(),
		month: now.getMonth() + 1,
		view: initialView(),
		showCancelled: !!C.showCancelled,
		hidden: {},
		data: null,
		today: L.iso(new Date(Date.UTC(now.getFullYear(), now.getMonth(), now.getDate()))),
		anchor: null,
		hover: null,
		dragging: false,
		moved: false,
		request: 0
	};

	function initialView() {
		var saved = null;
		try { saved = window.localStorage.getItem('cvm_cal_view'); } catch (e) { saved = null; }
		if (saved === 'month' || saved === 'agenda') { return saved; }
		if (window.innerWidth < 720) { return 'agenda'; }
		return C.defaultView === 'agenda' ? 'agenda' : 'month';
	}

	/* ---------- Utilità ---------- */

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function money(v, cur) {
		var n = Number(v);
		if (!isFinite(n)) { return ''; }
		var sym = CURRENCY[cur || C.currency] || (cur || C.currency || '€');
		var txt = n.toLocaleString('it-IT', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 });
		return sym + ' ' + txt;
	}

	function dayLabel(iso, long) {
		var d = L.parse(iso);
		var wd = (long ? DAYS_LONG : DAYS)[d.getUTCDay()];
		return wd + ' ' + d.getUTCDate() + ' ' + (long ? MONTHS : MONTHS_SHORT)[d.getUTCMonth()] + (long ? ' ' + d.getUTCFullYear() : '');
	}

	// Testo chiaro o scuro in base al colore del canale (contrasto WCAG).
	function textOn(hex) {
		var m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
		if (!m) { return '#fff'; }
		var n = parseInt(m[1], 16);
		var lin = [n >> 16 & 255, n >> 8 & 255, n & 255].map(function (v) {
			v /= 255;
			return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
		});
		var lum = 0.2126 * lin[0] + 0.7152 * lin[1] + 0.0722 * lin[2];
		return (1.05 / (lum + 0.05)) >= ((lum + 0.05) / 0.05) ? '#fff' : '#1d2327';
	}

	function cap(s) {
		return s.charAt(0).toUpperCase() + s.slice(1);
	}

	function shortDate(iso) {
		var d = L.parse(iso);
		return d.getUTCDate() + ' ' + MONTHS_SHORT[d.getUTCMonth()];
	}

	function channel(key) {
		var ch = (state.data && state.data.channels) || {};
		return ch[key] || ch.other || { label: key, color: '#777' };
	}

	function guestName(b) {
		if (b.status === 'block') {
			return b.last_name || 'Blocco';
		}
		var n = ((b.first_name || '') + ' ' + (b.last_name || '')).trim();
		return n || ('Ospite ' + channel(b.channel).label);
	}

	function guestsShort(b) {
		if (!b.adults && !b.children) { return ''; }
		return b.adults + (b.children ? '+' + b.children : '');
	}

	function guestsLong(b) {
		if (!b.adults && !b.children) { return '—'; }
		return b.adults + (b.adults === 1 ? ' adulto' : ' adulti') + (b.children ? ', ' + b.children + (b.children === 1 ? ' bambino' : ' bambini') : '');
	}

	function api(method, path, body) {
		return fetch(C.rest + path, {
			method: method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' },
			body: body ? JSON.stringify(body) : undefined
		}).then(function (res) {
			return res.text().then(function (txt) {
				var data = null;
				try { data = txt ? JSON.parse(txt) : null; } catch (e) { data = null; }
				if (!res.ok) { throw new Error((data && data.message) || ('Errore HTTP ' + res.status)); }
				return data || {};
			});
		});
	}

	/* ---------- Struttura ---------- */

	root.innerHTML =
		'<div class="cvm-cal-toolbar">' +
			'<div class="cvm-cal-nav">' +
				'<button type="button" class="button cvm-icon-btn" data-act="prev" aria-label="Mese precedente">‹</button>' +
				'<button type="button" class="button" data-act="today">Oggi</button>' +
				'<button type="button" class="button cvm-icon-btn" data-act="next" aria-label="Mese successivo">›</button>' +
				'<h2 class="cvm-cal-title" aria-live="polite"></h2>' +
			'</div>' +
			'<div class="cvm-cal-tools">' +
				'<div class="cvm-seg" role="group" aria-label="Vista">' +
					'<button type="button" data-view="month">Mese</button>' +
					'<button type="button" data-view="agenda">Agenda</button>' +
				'</div>' +
				'<label class="cvm-check"><input type="checkbox" data-act="cancelled"> Cancellate</label>' +
				(C.canManage ? '<button type="button" class="button" data-act="sync">Sincronizza</button>' : '') +
			'</div>' +
		'</div>' +
		'<div class="cvm-cal-filters" role="group" aria-label="Canali"></div>' +
		'<div class="cvm-cal-hint" hidden></div>' +
		'<div class="cvm-cal-body"></div>' +
		'<div class="cvm-cal-foot"></div>' +
		'<aside class="cvm-panel" aria-label="Dettagli prenotazione" hidden></aside>' +
		'<dialog class="cvm-dialog"></dialog>' +
		'<div class="cvm-toast" role="status" aria-live="polite"></div>';

	var el = {
		title: root.querySelector('.cvm-cal-title'),
		filters: root.querySelector('.cvm-cal-filters'),
		hint: root.querySelector('.cvm-cal-hint'),
		body: root.querySelector('.cvm-cal-body'),
		foot: root.querySelector('.cvm-cal-foot'),
		panel: root.querySelector('.cvm-panel'),
		dialog: root.querySelector('.cvm-dialog'),
		toast: root.querySelector('.cvm-toast'),
		cancelled: root.querySelector('[data-act="cancelled"]')
	};
	el.cancelled.checked = state.showCancelled;

	var toastTimer = null;
	function toast(msg, type) {
		el.toast.textContent = msg;
		el.toast.className = 'cvm-toast is-visible cvm-toast-' + (type || 'ok');
		clearTimeout(toastTimer);
		toastTimer = setTimeout(function () { el.toast.className = 'cvm-toast'; }, type === 'err' ? 7000 : 4000);
	}

	/* ---------- Dati ---------- */

	function range() {
		if (state.view === 'agenda') {
			var first = state.year + '-' + L.pad(state.month) + '-01';
			return { from: first, to: L.addDays(first, L.daysInMonth(state.year, state.month)) };
		}
		var g = L.monthGrid(state.year, state.month, weekStart);
		return { from: g.start, to: g.end };
	}

	function load() {
		var r = range();
		var id = ++state.request;
		root.classList.add('is-loading');
		api('GET', 'calendar?from=' + r.from + '&to=' + r.to + '&cancelled=' + (state.showCancelled ? 1 : 0)).then(function (data) {
			if (id !== state.request) { return; }
			state.data = data;
			if (data.today) { state.today = data.today; }
			render();
		}).catch(function (err) {
			if (id !== state.request) { return; }
			el.body.innerHTML = '<div class="cvm-empty">Non riesco a caricare il calendario: ' + esc(err.message) + ' <button type="button" class="button" data-act="retry">Riprova</button></div>';
		}).then(function () {
			if (id === state.request) { root.classList.remove('is-loading'); }
		});
	}

	function visibleBookings() {
		var list = (state.data && state.data.bookings) || [];
		return list.filter(function (b) { return !state.hidden[b.channel]; });
	}

	/* ---------- Disegno ---------- */

	function render() {
		el.title.textContent = MONTHS[state.month - 1].charAt(0).toUpperCase() + MONTHS[state.month - 1].slice(1) + ' ' + state.year;
		root.querySelectorAll('[data-view]').forEach(function (b) {
			b.setAttribute('aria-pressed', b.getAttribute('data-view') === state.view ? 'true' : 'false');
		});
		renderFilters();
		if (state.view === 'agenda') { renderAgenda(); } else { renderMonth(); }
		renderFoot();
		renderHint();
	}

	function renderFilters() {
		var data = state.data || {};
		var present = {};
		(data.bookings || []).forEach(function (b) { present[b.channel] = (present[b.channel] || 0) + 1; });
		var html = '';
		Object.keys(data.channels || {}).forEach(function (key) {
			if (!present[key] && !state.hidden[key]) { return; }
			var c = data.channels[key];
			var off = !!state.hidden[key];
			html += '<button type="button" class="cvm-chip' + (off ? ' is-off' : '') + '" data-channel="' + esc(key) + '" aria-pressed="' + (off ? 'false' : 'true') + '" style="--cvm-c:' + esc(c.color) + '">' +
				'<span class="cvm-dot" aria-hidden="true"></span>' + esc(c.label) + ' <span class="cvm-chip-n">' + (present[key] || 0) + '</span></button>';
		});
		el.filters.innerHTML = html;
	}

	function renderFoot() {
		var s = (state.data && state.data.sync) || {};
		var txt = s.simulation ? 'Dati di prova (simulazione). ' : '';
		txt += s.last_success ? 'Ultima sincronizzazione riuscita: ' + esc(s.last_success.replace(/:\d\d$/, '')) : 'Mai sincronizzato.';
		el.foot.innerHTML = txt;
	}

	function renderHint() {
		if (!C.canManage || !state.anchor) {
			el.hint.hidden = true;
			return;
		}
		el.hint.hidden = false;
		el.hint.innerHTML = 'Prima notte: <strong>' + esc(dayLabel(state.anchor, true)) + '</strong>. Tocca l\'ultima notte, oppure ' +
			'<button type="button" class="button-link" data-act="one-night">continua con una notte</button> · ' +
			'<button type="button" class="button-link" data-act="clear-sel">annulla</button>';
	}

	function selectionRange() {
		if (!state.anchor) { return null; }
		return L.selection(state.anchor, state.hover || state.anchor);
	}

	function renderMonth() {
		var g = L.monthGrid(state.year, state.month, weekStart);
		var data = state.data || {};
		var rates = data.rates || {};
		var events = data.events || [];
		var bookings = visibleBookings();
		var sel = selectionRange();
		var monthPrefix = state.year + '-' + L.pad(state.month);

		var head = '<div class="cvm-weekdays" aria-hidden="true">';
		for (var i = 0; i < 7; i++) {
			head += '<div>' + DAYS[(weekStart + i) % 7] + '</div>';
		}
		head += '</div>';

		var html = '<div class="cvm-month" role="grid" aria-label="' + esc(el.title.textContent) + '">' + head;
		g.weeks.forEach(function (days) {
			var layout = L.weekSegments(bookings, days);
			html += '<div class="cvm-week" role="row" style="--lanes:' + layout.lanes + '">';
			html += '<div class="cvm-days">';
			days.forEach(function (d) {
				var cls = ['cvm-day'];
				var dow = L.parse(d).getUTCDay();
				if (d.indexOf(monthPrefix) !== 0) { cls.push('is-other'); }
				if (d === state.today) { cls.push('is-today'); }
				if (d < state.today) { cls.push('is-past'); }
				if (dow === 0 || dow === 6) { cls.push('is-weekend'); }
				if (sel && d >= sel.first && d <= sel.last) { cls.push('is-selected'); }
				var r = rates[d] || {};
				var ev = events.filter(function (e) { return e.start_date <= d && e.end_date >= d; });
				html += '<div class="' + cls.join(' ') + '" role="gridcell" data-date="' + d + '"' + (C.canManage ? ' tabindex="-1"' : '') + ' aria-label="' + esc(dayLabel(d, true)) + '">' +
					'<span class="cvm-dnum">' + L.parse(d).getUTCDate() + '</span>' +
					(ev.length ? '<span class="cvm-event" title="' + esc(ev.map(function (e) { return e.name; }).join(', ')) + '">' + esc(ev[0].name) + '</span>' : '') +
					'<span class="cvm-dfoot">' +
						(C.showMinStay && r.min_stay ? '<span class="cvm-minstay" title="Soggiorno minimo">' + r.min_stay + 'n</span>' : '<span></span>') +
						(C.showPrices && r.price != null ? '<span class="cvm-price' + (r.locked ? ' is-locked' : '') + (hasProposal(r) ? ' has-proposal' : '') + '"' + priceTitle(r) + '>' + (r.locked ? '<span aria-hidden="true">🔒</span>' : '') + esc(money(r.price)) + '</span>' : '') +
					'</span></div>';
			});
			html += '</div><div class="cvm-bars">';
			layout.segments.forEach(function (seg) {
				var b = seg.booking;
				var c = channel(b.channel);
				var cls = ['cvm-bk', 'cvm-bk-' + b.status];
				if (seg.startsHere) { cls.push('is-start'); }
				if (seg.endsHere) { cls.push('is-end'); }
				var label = guestName(b);
				var g2 = guestsShort(b);
				var title = guestName(b) + ' · ' + c.label + ' · ' + shortDate(b.arrival) + ' → ' + shortDate(b.departure) + ' (' + b.nights + ' notti)' + (b.status !== 'confirmed' ? ' · ' + (STATUS[b.status] || b.status) : '');
				html += '<div class="' + cls.join(' ') + '" role="button" tabindex="0" data-id="' + b.id + '" title="' + esc(title) + '" aria-label="' + esc(title) + '" ' +
					'style="--cvm-c:' + esc(c.color) + ';--cvm-t:' + textOn(c.color) + ';left:' + (seg.s / 14 * 100) + '%;width:' + ((seg.e - seg.s) / 14 * 100) + '%;--lane:' + seg.lane + '">' +
					'<span class="cvm-bk-label">' + esc(label) + (g2 ? ' <span class="cvm-bk-g">· ' + esc(g2) + '</span>' : '') + '</span></div>';
			});
			html += '</div></div>';
		});
		html += '</div>';
		el.body.innerHTML = html;
	}

	function renderAgenda() {
		var bookings = visibleBookings().slice().sort(function (a, b) { return a.arrival < b.arrival ? -1 : a.arrival > b.arrival ? 1 : a.id - b.id; });
		if (!bookings.length) {
			el.body.innerHTML = '<div class="cvm-empty">Nessuna prenotazione in ' + esc(MONTHS[state.month - 1]) + '.</div>';
			return;
		}
		var html = '<ol class="cvm-agenda">';
		var lastDay = null;
		bookings.forEach(function (b) {
			var c = channel(b.channel);
			var day = b.arrival < range().from ? range().from : b.arrival;
			if (day !== lastDay) {
				html += '<li class="cvm-ag-day' + (day === state.today ? ' is-today' : '') + '">' + esc(cap(dayLabel(day, true))) + (b.arrival < day ? ' <span class="cvm-muted">(in corso)</span>' : '') + '</li>';
				lastDay = day;
			}
			html += '<li class="cvm-ag-item cvm-bk-' + b.status + '" role="button" tabindex="0" data-id="' + b.id + '" style="--cvm-c:' + esc(c.color) + '">' +
				'<span class="cvm-ag-bar" aria-hidden="true"></span>' +
				'<span class="cvm-ag-main"><strong>' + esc(guestName(b)) + '</strong> <span class="cvm-badge" style="--cvm-c:' + esc(c.color) + '">' + esc(c.label) + '</span>' +
				(b.status !== 'confirmed' && b.status !== 'block' ? ' <span class="cvm-status cvm-status-' + esc(b.status) + '">' + esc(STATUS[b.status] || b.status) + '</span>' : '') +
				(b.simulated ? ' <span class="cvm-sim-tag">prova</span>' : '') + '</span>' +
				'<span class="cvm-ag-meta">' + esc(shortDate(b.arrival)) + ' → ' + esc(shortDate(b.departure)) + ' · ' + b.nights + (b.nights === 1 ? ' notte' : ' notti') +
				(b.status !== 'block' ? ' · ' + esc(guestsLong(b)) : '') + (b.arrival_time ? ' · arrivo ' + esc(b.arrival_time) : '') + '</span>' +
				'</li>';
		});
		html += '</ol>';
		el.body.innerHTML = html;
	}

	/* ---------- Pannello dettagli ---------- */

	function findBooking(id) {
		var list = (state.data && state.data.bookings) || [];
		for (var i = 0; i < list.length; i++) {
			if (String(list[i].id) === String(id)) { return list[i]; }
		}
		return null;
	}

	function row(label, value) {
		return value === '' || value == null ? '' : '<dt>' + esc(label) + '</dt><dd>' + value + '</dd>';
	}

	function openPanel(b) {
		var c = channel(b.channel);
		var manage = !!C.canManage;
		var html = '<div class="cvm-panel-head" style="--cvm-c:' + esc(c.color) + '">' +
			'<button type="button" class="cvm-panel-close" data-act="close-panel" aria-label="Chiudi">×</button>' +
			'<div class="cvm-panel-channel">' + esc(c.label) + (b.simulated ? ' · prova' : '') + '</div>' +
			'<h3>' + esc(guestName(b)) + '</h3>' +
			'<span class="cvm-status cvm-status-' + esc(b.status) + '">' + esc(STATUS[b.status] || b.status) + '</span>' +
			'</div><div class="cvm-panel-body"><dl class="cvm-dl">' +
			row('Arrivo', esc(dayLabel(b.arrival, true)) + (b.status !== 'block' ? ' · ' + esc(b.arrival_time ? 'ore ' + b.arrival_time : 'dalle ' + C.checkin) : '')) +
			row('Partenza', esc(dayLabel(b.departure, true)) + (b.status !== 'block' ? ' · entro le ' + esc(C.checkout) : '')) +
			row('Notti', String(b.nights)) +
			(b.status !== 'block' ? row('Ospiti', esc(guestsLong(b))) : '') +
			(b.lang || b.country ? row('Lingua · paese', esc([String(b.lang || '').toUpperCase(), b.country].filter(Boolean).join(' · '))) : '');
		if (manage) {
			html += (b.email ? row('Email', '<a href="mailto:' + esc(b.email) + '">' + esc(b.email) + '</a>') : '') +
				(b.phone ? row('Telefono', '<a href="tel:' + esc(String(b.phone).replace(/[^0-9+]/g, '')) + '">' + esc(b.phone) + '</a>') : '') +
				(b.total ? row('Totale', esc(money(b.total, b.currency))) : '') +
				(b.commission ? row('Commissione', esc(money(b.commission, b.currency))) + row('Netto', '<strong>' + esc(money(b.total - b.commission, b.currency)) + '</strong>') : '') +
				row('Codice portale', esc(b.channel_ref || '')) +
				row('Sorgente', esc(SOURCES[b.source] || b.source));
		}
		html += '</dl>';
		if (b.guest_notes) {
			html += '<h4>Note dell\'ospite</h4><blockquote class="cvm-quote">' + esc(b.guest_notes).replace(/\n/g, '<br>') + '</blockquote>';
		}
		if (manage) {
			html += '<label class="cvm-label" for="cvm-panel-notes">Note interne</label>' +
				'<textarea id="cvm-panel-notes" rows="3" class="widefat" placeholder="Visibili solo a te">' + esc(b.internal_notes || '') + '</textarea>' +
				'<div class="cvm-panel-actions"><button type="button" class="button" data-act="save-notes" data-id="' + b.id + '">Salva note</button>' +
				'<a class="button-link" href="' + esc(C.bookingUrl + b.id) + '">Apri la scheda</a></div>';
			if (b.status === 'block' && (b.source === 'manual' || b.source === 'beds24')) {
				html += '<div class="cvm-panel-danger"><button type="button" class="button button-link-delete" data-act="delete-block" data-id="' + b.id + '">Elimina il blocco</button></div>';
			}
		}
		html += '</div>';
		el.panel.innerHTML = html;
		el.panel.hidden = false;
		root.classList.add('has-panel');
		var close = el.panel.querySelector('.cvm-panel-close');
		if (close) { close.focus(); }
	}

	function closePanel() {
		el.panel.hidden = true;
		root.classList.remove('has-panel');
	}

	/* ---------- Selezione e finestra di modifica ---------- */

	function paintSelection() {
		var s = selectionRange();
		el.body.querySelectorAll('.cvm-day').forEach(function (c) {
			var cd = c.getAttribute('data-date');
			c.classList.toggle('is-selected', !!s && cd >= s.first && cd <= s.last);
		});
	}

	function clearSelection() {
		state.anchor = null;
		state.hover = null;
		state.dragging = false;
		render();
	}

	function pricingInfo() {
		return (state.data && state.data.pricing) || { enabled: false };
	}

	function hasProposal(r) {
		var p = pricingInfo();
		return p.enabled && p.mode === 'suggest' && r.proposed != null && r.price != null && !r.locked && Math.abs(r.proposed - r.price) >= 1;
	}

	function priceTitle(r) {
		if (r.locked) { return ' title="Prezzo bloccato a mano: il pricing non lo cambia"'; }
		if (hasProposal(r)) { return ' title="Il pricing propone ' + esc(money(r.proposed)) + '"'; }
		return '';
	}

	// Come ChannelPricing::round_up(): i prezzi dei portali si arrotondano per eccesso.
	function roundPrice(p, mode) {
		if (mode === 'int') { return Math.ceil(p - 0.005); }
		if (mode === 'five') { return Math.ceil((p - 0.005) / 5) * 5; }
		if (mode === 'nine') { return Math.ceil((p + 1 - 0.005) / 10) * 10 - 1; }
		return Math.ceil(p * 100 - 0.001) / 100;
	}

	/** Prezzi dei portali con prezzo dedicato, calcolati dal base come fa il server. */
	function channelPrices(base) {
		var p = pricingInfo();
		var out = [];
		if (!p.enabled || !p.channels) { return out; }
		Object.keys(p.channels).forEach(function (ch) {
			var r = p.channels[ch];
			var v = base * (1 + r.markup / 100);
			if (r.compensate && r.commission > 0 && r.commission < 60) { v = v / (1 - r.commission / 100); }
			v = roundPrice(v + r.fixed, p.rounding);
			if (r.min > 0) { v = Math.max(v, r.min); }
			if (r.max > 0) { v = Math.min(v, r.max); }
			out.push(esc(r.label) + ' ' + esc(money(Math.max(1, v))));
		});
		return out;
	}

	function updateDialogChannels() {
		var box = el.dialog.querySelector('[data-channels]');
		if (!box) { return; }
		var input = el.dialog.querySelector('input[name="price"]');
		var base = parseFloat((input.value || input.placeholder || '').replace(',', '.'));
		var list = isNaN(base) ? [] : channelPrices(base);
		box.innerHTML = list.length ? 'Ai portali: ' + list.join(' · ') : '';
	}

	function openDialog(sel) {
		var nights = sel.nights;
		var r = (state.data && state.data.rates && state.data.rates[sel.first]) || {};
		var pricing = pricingInfo();
		var anyLocked = false;
		for (var d = sel.first; d <= sel.last; d = L.addDays(d, 1)) {
			if (state.data.rates && state.data.rates[d] && state.data.rates[d].locked) { anyLocked = true; }
		}
		el.dialog.innerHTML =
			'<form method="dialog" class="cvm-dialog-form">' +
				'<h3>' + esc(shortDate(sel.first)) + (nights > 1 ? ' → ' + esc(shortDate(sel.last)) : '') + '</h3>' +
				'<p class="cvm-muted">' + nights + (nights === 1 ? ' notte' : ' notti') + ' · partenza ' + esc(dayLabel(sel.departure, true)) + '</p>' +
				'<div class="cvm-seg cvm-dialog-tabs" role="tablist">' +
					'<button type="button" role="tab" aria-selected="true" data-tab="rates">Prezzo</button>' +
					'<button type="button" role="tab" aria-selected="false" data-tab="block">Blocco date</button>' +
				'</div>' +
				'<div class="cvm-tabpane" data-pane="rates">' +
					'<label>Prezzo per notte<input type="number" name="price" min="1" step="1" inputmode="decimal" placeholder="' + (r.price != null ? esc(r.price) : 'invariato') + '"></label>' +
					'<label>Soggiorno minimo (notti)<input type="number" name="min_stay" min="1" max="60" step="1" placeholder="' + (r.min_stay ? esc(r.min_stay) : 'invariato') + '"></label>' +
					(pricing.enabled ? '<p class="cvm-muted" data-channels></p>' +
						'<label class="cvm-check"><input type="checkbox" name="lock" value="1" checked> Blocca il prezzo: il pricing non lo cambia</label>' +
						(anyLocked ? '<button type="button" class="button-link" data-act="unlock">Sblocca questi giorni (decide il pricing)</button>' : '') : '') +
					'<p class="cvm-muted">Lascia vuoto un campo per non cambiarlo. Con Beds24 collegato i valori partono anche verso i portali.</p>' +
				'</div>' +
				'<div class="cvm-tabpane" data-pane="block" hidden>' +
					'<label>Motivo (facoltativo)<input type="text" name="note" maxlength="100" placeholder="Per esempio manutenzione, uso personale"></label>' +
					'<p class="cvm-muted">Le date diventano non prenotabili su tutti i portali.</p>' +
				'</div>' +
				'<div class="cvm-dialog-actions"><button type="button" class="button" data-act="dialog-cancel">Annulla</button>' +
				'<button type="submit" class="button button-primary" data-act="dialog-save">Salva</button></div>' +
			'</form>';
		el.dialog._sel = sel;
		el.dialog._tab = 'rates';
		if (typeof el.dialog.showModal === 'function') { el.dialog.showModal(); } else { el.dialog.setAttribute('open', ''); }
		var first = el.dialog.querySelector('input[name="price"]');
		if (first) {
			first.addEventListener('input', updateDialogChannels);
			updateDialogChannels();
			first.focus();
		}
	}

	function closeDialog() {
		if (el.dialog.open) {
			if (typeof el.dialog.close === 'function') { el.dialog.close(); } else { el.dialog.removeAttribute('open'); }
		}
	}

	function saveDialog() {
		var sel = el.dialog._sel;
		var form = el.dialog.querySelector('form');
		var btn = el.dialog.querySelector('[data-act="dialog-save"]');
		var req;
		if (el.dialog._tab === 'block') {
			req = api('POST', 'blocks', { arrival: sel.first, departure: sel.departure, note: form.note.value.trim() });
		} else {
			var price = form.price.value.trim();
			var min = form.min_stay.value.trim();
			if (!price && !min) {
				toast('Indica un prezzo, un soggiorno minimo o entrambi.', 'err');
				return;
			}
			var payload = { from: sel.first, to: sel.last, price: price || null, min_stay: min || null };
			if (form.lock) { payload.lock = form.lock.checked; }
			req = api('POST', 'rates', payload);
		}
		btn.disabled = true;
		req.then(function (res) {
			closeDialog();
			clearSelection();
			toast(res.warning ? res.warning : (el.dialog._tab === 'block' ? 'Date bloccate' : 'Prezzi salvati') + (res.pushed ? ' e inviati a Beds24.' : '.'), res.warning ? 'warn' : 'ok');
			load();
		}).catch(function (err) {
			toast(err.message, 'err');
		}).then(function () {
			btn.disabled = false;
		});
	}

	/* ---------- Eventi ---------- */

	function go(delta) {
		var m = state.month + delta;
		state.year += Math.floor((m - 1) / 12);
		state.month = ((m - 1) % 12 + 12) % 12 + 1;
		closePanel();
		load();
	}

	root.addEventListener('click', function (e) {
		var t = e.target;
		var act = t.closest('[data-act]');
		var a = act ? act.getAttribute('data-act') : '';
		if (a === 'prev') { go(-1); return; }
		if (a === 'next') { go(1); return; }
		if (a === 'today') {
			var d = L.parse(state.today);
			state.year = d.getUTCFullYear();
			state.month = d.getUTCMonth() + 1;
			load();
			return;
		}
		if (a === 'retry') { load(); return; }
		if (a === 'close-panel') { closePanel(); return; }
		if (a === 'clear-sel') { clearSelection(); return; }
		if (a === 'one-night' && state.anchor) { var s1 = L.selection(state.anchor, state.anchor); openDialog(s1); return; }
		if (a === 'dialog-cancel') { closeDialog(); return; }
		if (a === 'unlock') {
			var us = el.dialog._sel;
			api('POST', 'pricing/lock', { from: us.first, to: us.last, locked: false }).then(function (res) {
				closeDialog();
				clearSelection();
				toast(res.message || 'Giorni sbloccati.', 'ok');
				load();
			}).catch(function (err) { toast(err.message, 'err'); });
			return;
		}
		if (a === 'sync') {
			act.disabled = true;
			toast('Sincronizzazione in corso…', 'busy');
			api('POST', 'sync').then(function (res) {
				var s = res.summary || {};
				if (s.skipped) { toast(s.skipped, 'warn'); return; }
				var b = s.beds24 || {};
				toast(b.error ? 'Errore: ' + b.error : 'Sincronizzato: ' + (b.created || 0) + ' nuove, ' + (b.updated || 0) + ' modificate, ' + (b.cancelled || 0) + ' cancellate.', b.error ? 'err' : 'ok');
				load();
			}).catch(function (err) { toast(err.message, 'err'); }).then(function () { act.disabled = false; });
			return;
		}
		if (a === 'save-notes') {
			var ta = el.panel.querySelector('#cvm-panel-notes');
			api('POST', 'bookings/' + act.getAttribute('data-id') + '/notes', { notes: ta ? ta.value : '' }).then(function () {
				var bk = findBooking(act.getAttribute('data-id'));
				if (bk && ta) { bk.internal_notes = ta.value; }
				toast('Note salvate.', 'ok');
			}).catch(function (err) { toast(err.message, 'err'); });
			return;
		}
		if (a === 'delete-block') {
			if (!window.confirm('Eliminare il blocco? Le date tornano prenotabili.')) { return; }
			api('DELETE', 'blocks/' + act.getAttribute('data-id')).then(function () {
				closePanel();
				toast('Blocco eliminato.', 'ok');
				load();
			}).catch(function (err) { toast(err.message, 'err'); });
			return;
		}

		var view = t.closest('[data-view]');
		if (view) {
			state.view = view.getAttribute('data-view');
			try { window.localStorage.setItem('cvm_cal_view', state.view); } catch (err) { /* ignorato */ }
			state.anchor = null;
			load();
			return;
		}
		var chip = t.closest('[data-channel]');
		if (chip) {
			var key = chip.getAttribute('data-channel');
			state.hidden[key] = !state.hidden[key];
			render();
			return;
		}
		var tab = t.closest('[data-tab]');
		if (tab && el.dialog.contains(tab)) {
			el.dialog._tab = tab.getAttribute('data-tab');
			el.dialog.querySelectorAll('[data-tab]').forEach(function (x) { x.setAttribute('aria-selected', x === tab ? 'true' : 'false'); });
			el.dialog.querySelectorAll('[data-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-pane') !== el.dialog._tab; });
			var inp = el.dialog.querySelector('[data-pane="' + el.dialog._tab + '"] input');
			if (inp) { inp.focus(); }
			return;
		}
		var bk = t.closest('[data-id].cvm-bk, [data-id].cvm-ag-item');
		if (bk) {
			var found = findBooking(bk.getAttribute('data-id'));
			if (found) { openPanel(found); }
		}
	});

	el.dialog.addEventListener('submit', function (e) {
		e.preventDefault();
		saveDialog();
	});
	el.dialog.addEventListener('close', function () {
		if (state.anchor) { clearSelection(); }
	});

	el.cancelled.addEventListener('change', function () {
		state.showCancelled = el.cancelled.checked;
		load();
	});

	// Selezione di giorni: trascinamento con il mouse, oppure due tocchi.
	if (C.canManage) {
		el.body.addEventListener('pointerdown', function (e) {
			var day = e.target.closest('.cvm-day');
			if (!day || e.target.closest('.cvm-bk') || e.button > 0) { return; }
			var d = day.getAttribute('data-date');
			if (state.anchor && !state.dragging) {
				// Secondo tocco: chiude la selezione.
				state.hover = d;
				paintSelection();
				el.hint.hidden = true;
				openDialog(selectionRange());
				return;
			}
			state.anchor = d;
			state.hover = d;
			state.dragging = true;
			state.moved = false;
			el.hint.hidden = true;
			paintSelection();
		});
		el.body.addEventListener('pointerover', function (e) {
			if (!state.dragging) { return; }
			var day = e.target.closest('.cvm-day');
			if (!day) { return; }
			var d = day.getAttribute('data-date');
			if (d !== state.hover) {
				state.hover = d;
				state.moved = state.hover !== state.anchor;
				paintSelection();
			}
		});
		document.addEventListener('pointerup', function () {
			if (!state.dragging) { return; }
			state.dragging = false;
			if (state.moved) {
				el.hint.hidden = true;
				openDialog(selectionRange());
			} else {
				renderHint();
			}
		});
	}

	root.addEventListener('keydown', function (e) {
		var bk = e.target.closest && e.target.closest('[data-id].cvm-bk, [data-id].cvm-ag-item');
		if (bk && (e.key === 'Enter' || e.key === ' ')) {
			e.preventDefault();
			var found = findBooking(bk.getAttribute('data-id'));
			if (found) { openPanel(found); }
		}
	});

	document.addEventListener('keydown', function (e) {
		var tag = (e.target && e.target.tagName) || '';
		if (/INPUT|TEXTAREA|SELECT/.test(tag) || el.dialog.open) { return; }
		if (e.key === 'Escape') {
			if (!el.panel.hidden) { closePanel(); } else if (state.anchor) { clearSelection(); }
		} else if (e.key === 'ArrowLeft' && !e.altKey) {
			go(-1);
		} else if (e.key === 'ArrowRight' && !e.altKey) {
			go(1);
		} else if (e.key === 't' || e.key === 'T') {
			var d = L.parse(state.today);
			state.year = d.getUTCFullYear();
			state.month = d.getUTCMonth() + 1;
			load();
		}
	});

	load();
})();
