/* Casa Volterra Manager — prenotazione diretta sul sito (widget, calendario, ricerca, pagina dell'ospite). */
(function () {
	'use strict';

	var COUNTRIES = ('IT,DE,FR,GB,US,ES,NL,BE,CH,AT,DK,SE,NO,FI,PL,CZ,IE,PT,LU,GR,HU,RO,SI,HR,SK,EE,LV,LT,BG,MT,CY,IS,' +
		'CA,AU,NZ,BR,AR,MX,CL,CO,PE,UY,JP,KR,CN,TW,HK,SG,IN,IL,TR,AE,SA,ZA,EG,MA,TN,RU,UA,BY,RS,BA,ME,MK,AL,MD,GE,AM,AZ,' +
		'KZ,TH,VN,MY,ID,PH,QA,KW,BH,OM,JO,LB,NG,KE,GH,ET,SN,CI,CM,DZ,LY,VE,EC,BO,PY,CR,PA,DO,CU,GT,HN,SV,NI,JM,TT,PR,' +
		'PK,BD,LK,NP,MM,KH,LA,MN,UZ,TM,KG,TJ,AF,IR,IQ,SY,YE,LI,MC,SM,VA,AD').split(',');

	/* ---------- Utilità ---------- */

	function el(tag, attrs) {
		var node = document.createElement(tag);
		if (attrs) {
			Object.keys(attrs).forEach(function (k) {
				var v = attrs[k];
				if (v === null || v === undefined || v === false) { return; }
				if (k === 'text') { node.textContent = v; }
				else if (k === 'class') { node.className = v; }
				else if (k.indexOf('on') === 0 && typeof v === 'function') { node.addEventListener(k.slice(2), v); }
				else { node.setAttribute(k, v === true ? '' : String(v)); }
			});
		}
		for (var i = 2; i < arguments.length; i++) {
			var c = arguments[i];
			if (c === null || c === undefined || c === false) { continue; }
			if (Array.isArray(c)) { c.forEach(function (x) { if (x) { node.appendChild(typeof x === 'string' ? document.createTextNode(x) : x); } }); }
			else { node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); }
		}
		return node;
	}

	function fmt(text, vars) {
		return String(text || '').replace(/\{(\w+)\}/g, function (m, k) {
			return vars && vars[k] !== undefined ? String(vars[k]) : m;
		});
	}

	function money(v, cfg) {
		var lang = cfg.lang === 'it' ? 'it-IT' : 'en-GB';
		var whole = Math.abs(v - Math.round(v)) < 0.005;
		try {
			return new Intl.NumberFormat(lang, { style: 'currency', currency: cfg.currency || 'EUR', minimumFractionDigits: whole ? 0 : 2, maximumFractionDigits: whole ? 0 : 2 }).format(v);
		} catch (e) {
			return (whole ? Math.round(v) : v.toFixed(2)) + ' ' + (cfg.currency || 'EUR');
		}
	}

	function pad(n) { return (n < 10 ? '0' : '') + n; }
	function toYmd(d) { return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()); }
	function parse(ymd) { var p = ymd.split('-'); return new Date(Date.UTC(+p[0], +p[1] - 1, +p[2])); }
	function addDays(ymd, n) { var d = parse(ymd); d.setUTCDate(d.getUTCDate() + n); return toYmd(d); }
	function diff(a, b) { return Math.round((parse(b) - parse(a)) / 86400000); }
	function monthStart(ymd) { return ymd.slice(0, 8) + '01'; }
	function addMonths(ymd, n) { var d = parse(monthStart(ymd)); d.setUTCMonth(d.getUTCMonth() + n); return toYmd(d); }
	function todayYmd() { var d = new Date(); return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }

	function dateLabel(ymd, cfg, opts) {
		try {
			return new Intl.DateTimeFormat(cfg.lang === 'it' ? 'it-IT' : 'en-GB', Object.assign({ timeZone: 'UTC' }, opts || { day: 'numeric', month: 'short' })).format(parse(ymd));
		} catch (e) { return ymd; }
	}

	function nightsLabel(n, t) { return fmt(n === 1 ? t.nights_one : t.nights_many, { n: n }); }

	function api(cfg, method, path, body) {
		var url = cfg.rest + path;
		var opts = { method: method, headers: { 'Accept': 'application/json' }, credentials: 'omit' };
		if (body) {
			opts.headers['Content-Type'] = 'application/json';
			opts.body = JSON.stringify(Object.assign({ lang: cfg.lang }, body));
		} else {
			url += (url.indexOf('?') > -1 ? '&' : '?') + 'lang=' + encodeURIComponent(cfg.lang);
		}
		return fetch(url, opts).then(function (res) {
			return res.text().then(function (txt) {
				var data = {};
				try { data = txt ? JSON.parse(txt) : {}; } catch (e) { data = {}; }
				return { ok: res.ok && data.ok !== false, status: res.status, data: data };
			});
		}).catch(function () {
			return { ok: false, status: 0, data: { message: cfg.texts.err_generic } };
		});
	}

	function goTop(url, fallbackBox, t) {
		if (typeof window.gtag === 'function' && /stripe\.com/.test(url)) { window.gtag('event', 'begin_checkout', { transport_type: 'beacon' }); }
		var inFrame = false;
		try { inFrame = window.top !== window.self; } catch (e) { inFrame = true; }
		try {
			if (inFrame) { window.top.location.href = url; } else { window.location.href = url; }
		} catch (e) { /* bloccato dal browser: resta il link qui sotto */ }
		if (fallbackBox) {
			setTimeout(function () {
				fallbackBox.innerHTML = '';
				fallbackBox.appendChild(el('a', { class: 'cvm-bw-btn', href: url, target: '_top', rel: 'noopener' }, t.go_to_payment));
			}, 1500);
		}
	}

	/* ---------- Altezza automatica dentro un iframe ---------- */

	function autoHeight() {
		var inFrame = false;
		try { inFrame = window.parent !== window; } catch (e) { inFrame = true; }
		if (!inFrame) { return; }
		var last = 0;
		var send = function () {
			var h = Math.ceil(document.documentElement.scrollHeight);
			if (Math.abs(h - last) > 2) {
				last = h;
				window.parent.postMessage({ cvm: 'height', height: h }, '*');
			}
		};
		if (window.ResizeObserver) { new ResizeObserver(send).observe(document.body); }
		window.addEventListener('load', send);
		setInterval(send, 1000);
		send();
	}

	/* ---------- Calendario ---------- */

	function Calendar(cfg, opts) {
		this.cfg = cfg;
		this.t = cfg.texts;
		this.opts = opts;
		this.days = {};
		this.loaded = {};
		this.first = null;
		this.view = monthStart(todayYmd());
		this.arrival = null;
		this.departure = null;
		this.hover = null;
		this.node = el('div', { class: 'cvm-bw-cal' });
		this.node.addEventListener('click', this.onClick.bind(this));
		this.node.addEventListener('mouseover', this.onHover.bind(this));
		this.node.addEventListener('mouseleave', (function () { this.hover = null; this.paint(); }).bind(this));
	}

	Calendar.prototype.load = function (force) {
		var self = this;
		var months = this.cfg.months;
		var need = [];
		for (var i = 0; i < months + 1; i++) {
			var m = addMonths(this.view, i);
			if (force || !this.loaded[m]) { need.push(m); }
		}
		if (!need.length) { this.render(); return Promise.resolve(); }
		var from = need[0];
		var to = addDays(addMonths(need[need.length - 1], 1), 0);
		this.node.classList.add('is-loading');
		if (!this.node.firstChild) { this.render(); }
		return api(this.cfg, 'GET', 'availability?from=' + from + '&to=' + to).then(function (r) {
			self.node.classList.remove('is-loading');
			if (!r.ok) { return; }
			Object.assign(self.days, r.data.days || {});
			self.first = r.data.firstArrival;
			self.last = r.data.lastArrival;
			need.forEach(function (m) { self.loaded[m] = true; });
			self.render();
		});
	};

	Calendar.prototype.reset = function () {
		this.days = {};
		this.loaded = {};
		return this.load(true);
	};

	/** Perché d non va bene come partenza (null se va bene). */
	Calendar.prototype.departureProblem = function (arrival, d) {
		var n = diff(arrival, d);
		if (n < 1) { return 'unavailable'; }
		for (var x = arrival; x < d; x = addDays(x, 1)) {
			var info = this.days[x];
			if (!info || !info.n) { return 'unavailable'; }
		}
		var dep = this.days[d];
		if (dep && !dep.d) { return 'departure_day'; }
		var a = this.days[arrival];
		if (a && n < a.ms) { return 'min_stay'; }
		if (n > this.cfg.maxNights) { return 'max_stay'; }
		return null;
	};

	Calendar.prototype.select = function (arrival, departure) {
		this.arrival = arrival;
		this.departure = departure;
		this.paint();
		if (this.opts.onChange) { this.opts.onChange(arrival, departure); }
	};

	Calendar.prototype.onClick = function (e) {
		var nav = e.target.closest('[data-nav]');
		if (nav) {
			e.preventDefault();
			this.view = addMonths(this.view, nav.getAttribute('data-nav') === 'next' ? 1 : -1);
			this.load();
			return;
		}
		var btn = e.target.closest('[data-date]');
		if (!btn || btn.disabled) { return; }
		var d = btn.getAttribute('data-date');
		var info = this.days[d] || {};
		if (this.arrival && !this.departure && d > this.arrival) {
			var problem = this.departureProblem(this.arrival, d);
			if (!problem) { this.select(this.arrival, d); return; }
			if (info.a) { this.select(d, null); return; }
			if (this.opts.onProblem) {
				var a = this.days[this.arrival] || {};
				this.opts.onProblem(problem, { n: problem === 'min_stay' ? a.ms : this.cfg.maxNights });
			}
			return;
		}
		if (info.a) { this.select(d, null); }
	};

	Calendar.prototype.onHover = function (e) {
		if (!this.arrival || this.departure) { return; }
		var btn = e.target.closest('[data-date]');
		var d = btn ? btn.getAttribute('data-date') : null;
		if (d !== this.hover) { this.hover = d; this.paint(); }
	};

	Calendar.prototype.render = function () {
		var cfg = this.cfg;
		var t = this.t;
		var self = this;
		this.node.innerHTML = '';
		var today = monthStart(todayYmd());
		var head = el('div', { class: 'cvm-bw-cal-nav' },
			el('button', { type: 'button', class: 'cvm-bw-nav', 'data-nav': 'prev', 'aria-label': t.prev_month, disabled: this.view <= today }, '‹'),
			el('button', { type: 'button', class: 'cvm-bw-nav', 'data-nav': 'next', 'aria-label': t.next_month }, '›')
		);
		this.node.appendChild(head);
		var wrap = el('div', { class: 'cvm-bw-months' });
		var weekStart = cfg.weekStart === 0 ? 0 : 1;
		var wd = [];
		for (var k = 0; k < 7; k++) {
			var dayIdx = (weekStart + k) % 7;
			// 2023-01-01 era domenica.
			wd.push(dateLabel(addDays('2023-01-01', dayIdx), cfg, { weekday: 'narrow' }));
		}
		for (var i = 0; i < cfg.months; i++) {
			var m = addMonths(this.view, i);
			var title = dateLabel(m, cfg, { month: 'long', year: 'numeric' });
			var grid = el('div', { class: 'cvm-bw-grid7', role: 'grid' });
			wd.forEach(function (w) { grid.appendChild(el('span', { class: 'cvm-bw-wd', 'aria-hidden': 'true' }, w)); });
			var firstDow = parse(m).getUTCDay();
			var offset = (firstDow - weekStart + 7) % 7;
			for (var o = 0; o < offset; o++) { grid.appendChild(el('span', { class: 'cvm-bw-pad' })); }
			var end = addMonths(m, 1);
			for (var d = m; d < end; d = addDays(d, 1)) {
				var info = this.days[d];
				// Nella casella del giorno basta l'euro intero; il riepilogo mostra i centesimi.
				var price = info && info.n && info.p !== null && cfg.showPrices ? el('span', { class: 'cvm-bw-price' }, money(Math.round(info.p), cfg)) : null;
				grid.appendChild(el('button', {
					type: 'button',
					class: 'cvm-bw-day',
					'data-date': d,
					'aria-label': dateLabel(d, cfg, { weekday: 'long', day: 'numeric', month: 'long' })
				}, el('span', { class: 'cvm-bw-num' }, String(+d.slice(8))), price));
			}
			wrap.appendChild(el('div', { class: 'cvm-bw-month' }, el('div', { class: 'cvm-bw-month-title' }, title.charAt(0).toUpperCase() + title.slice(1)), grid));
		}
		this.node.appendChild(wrap);
		this.node.appendChild(el('div', { class: 'cvm-bw-legend' },
			el('span', { class: 'cvm-bw-leg cvm-bw-leg-free' }, t.legend_available),
			el('span', { class: 'cvm-bw-leg cvm-bw-leg-busy' }, t.legend_unavailable)
		));
		this.paint();
		setTimeout(function () { self.node.classList.add('is-ready'); }, 0);
	};

	Calendar.prototype.paint = function () {
		var self = this;
		var today = todayYmd();
		var hoverEnd = null;
		if (this.arrival && !this.departure && this.hover && this.hover > this.arrival && !this.departureProblem(this.arrival, this.hover)) {
			hoverEnd = this.hover;
		}
		var rangeEnd = this.departure || hoverEnd;
		Array.prototype.forEach.call(this.node.querySelectorAll('[data-date]'), function (btn) {
			var d = btn.getAttribute('data-date');
			var info = self.days[d];
			var cls = ['cvm-bw-day'];
			var usableDeparture = self.arrival && !self.departure && d > self.arrival && !self.departureProblem(self.arrival, d);
			var disabled = false;
			if (!info) {
				cls.push('is-unknown');
				disabled = true;
			} else if (d < today) {
				cls.push('is-past');
				disabled = true;
			} else {
				if (!info.n) { cls.push('is-busy'); }
				if (info.a) { cls.push('is-arrival'); }
				if (usableDeparture) { cls.push('is-departure-ok'); }
				disabled = !info.a && !usableDeparture;
				if (self.arrival && !self.departure && d > self.arrival && !usableDeparture && !info.a) { disabled = true; }
			}
			if (self.arrival === d) { cls.push('is-start'); }
			if (rangeEnd && d === rangeEnd) { cls.push('is-end'); }
			if (self.arrival && rangeEnd && d > self.arrival && d < rangeEnd) { cls.push('is-range'); }
			if (hoverEnd && !self.departure) { cls.push('is-preview'); }
			btn.className = cls.join(' ');
			btn.disabled = disabled && self.arrival !== d && self.departure !== d;
			btn.setAttribute('aria-pressed', self.arrival === d || self.departure === d ? 'true' : 'false');
		});
	};

	/* ---------- Widget di prenotazione ---------- */

	function Booking(root, cfg) {
		this.root = root;
		this.cfg = cfg;
		this.t = cfg.texts;
		this.state = {
			arrival: null,
			departure: null,
			adults: Math.min(cfg.initial && cfg.initial.adults ? cfg.initial.adults : 2, cfg.maxGuests),
			children: cfg.initial && cfg.initial.children ? cfg.initial.children : 0,
			infants: 0,
			pets: 0,
			extras: {},
			promo: promoFromUrl(cfg)
		};
		this.quote = null;
		this.quoteSeq = 0;
		this.build();
	}

	/* Codice sconto nell'indirizzo, dal QR in casa o da un'email. */
	function promoFromUrl(cfg) {
		var m = /[?&]cvm_promo=([A-Za-z0-9_-]{2,40})/.exec(window.location.search);
		return cfg.promos && m ? m[1].toUpperCase() : '';
	}

	Booking.prototype.build = function () {
		var cfg = this.cfg;
		var t = this.t;
		var self = this;
		this.root.innerHTML = '';

		var header = cfg.title ? el('div', { class: 'cvm-bw-header' },
			el('h2', { class: 'cvm-bw-title' }, t.title),
			t.subtitle ? el('p', { class: 'cvm-bw-subtitle' }, t.subtitle) : null
		) : null;

		this.notice = el('div', { class: 'cvm-bw-notice', 'aria-live': 'polite' });
		this.hint = el('p', { class: 'cvm-bw-hint', 'aria-live': 'polite' }, t.select_dates);
		this.cal = new Calendar(cfg, {
			onChange: this.onDates.bind(this),
			onProblem: function (code, vars) { self.flash(fmt(t['err_' + code], vars), 'err'); }
		});
		this.clearBtn = el('button', { type: 'button', class: 'cvm-bw-link', hidden: true, onclick: function () { self.cal.select(null, null); } }, t.clear);

		var guests = el('div', { class: 'cvm-bw-section cvm-bw-guests' }, el('h3', { class: 'cvm-bw-h3' }, t.guests));
		this.steppers = {};
		guests.appendChild(this.stepper('adults', t.adults, 1));
		if (cfg.allowChildren) { guests.appendChild(this.stepper('children', t.children, 0)); }
		if (cfg.allowInfants) { guests.appendChild(this.stepper('infants', t.infants, 0)); }
		if (cfg.allowPets) { guests.appendChild(this.stepper('pets', t.pets, 0, 3)); }

		var extras = null;
		if (cfg.extras.length) {
			extras = el('div', { class: 'cvm-bw-section cvm-bw-extras' }, el('h3', { class: 'cvm-bw-h3' }, t.extras_title));
			var units = { stay: t.per_stay, night: t.per_night_unit, guest: t.per_guest, guest_night: t.per_guest_night };
			cfg.extras.forEach(function (x) {
				var input;
				if (x.max > 1 && (x.unit === 'stay' || x.unit === 'night')) {
					input = el('select', { class: 'cvm-bw-select', 'aria-label': x.name, onchange: function () { self.state.extras[x.id] = +this.value; self.requote(); } });
					for (var q = 0; q <= x.max; q++) { input.appendChild(el('option', { value: q }, String(q))); }
				} else {
					input = el('input', { type: 'checkbox', class: 'cvm-bw-check', onchange: function () { self.state.extras[x.id] = this.checked ? 1 : 0; self.requote(); } });
				}
				extras.appendChild(el('label', { class: 'cvm-bw-extra' }, input,
					el('span', { class: 'cvm-bw-extra-name' }, x.name),
					el('span', { class: 'cvm-bw-extra-price' }, money(x.price, cfg) + ' ' + units[x.unit])
				));
			});
		}

		this.summary = el('div', { class: 'cvm-bw-summary', 'aria-live': 'polite' });
		this.errorBox = el('div', { class: 'cvm-bw-msg cvm-bw-msg-err', hidden: true, role: 'alert' });

		var promo = null;
		if (cfg.promos) {
			this.promoInput = el('input', { type: 'text', class: 'cvm-bw-input', autocomplete: 'off', 'aria-label': t.promo_label, placeholder: t.promo_label });
			this.promoInput.value = this.state.promo;
			this.promoMsg = el('span', { class: 'cvm-bw-field-msg' });
			promo = el('div', { class: 'cvm-bw-promo' },
				el('div', { class: 'cvm-bw-row' }, this.promoInput, el('button', { type: 'button', class: 'cvm-bw-btn cvm-bw-btn-ghost', onclick: function () { self.state.promo = self.promoInput.value.trim().toUpperCase(); self.requote(); } }, t.promo_apply)),
				this.promoMsg
			);
		}

		this.form = this.buildForm();
		var side = el('aside', { class: 'cvm-bw-side' },
			el('div', { class: 'cvm-bw-card' }, el('h3', { class: 'cvm-bw-h3' }, t.summary_title), this.summary, promo, this.errorBox),
			this.form
		);
		var main = el('div', { class: 'cvm-bw-main' },
			el('div', { class: 'cvm-bw-section' }, el('div', { class: 'cvm-bw-hintrow' }, this.hint, this.clearBtn), this.cal.node),
			guests,
			extras
		);
		this.root.appendChild(el('div', { class: 'cvm-bw-inner' }, header, this.notice, el('div', { class: 'cvm-bw-layout' }, main, side)));
		this.renderSummary();

		var init = cfg.initial || {};
		if (init.back) { this.releaseBack(init.back); }
		this.cal.load().then(function () {
			if (init.arrival && init.departure && self.cal.days[init.arrival] && self.cal.days[init.arrival].a && !self.cal.departureProblem(init.arrival, init.departure)) {
				self.cal.view = monthStart(init.arrival);
				self.cal.load().then(function () { self.cal.select(init.arrival, init.departure); });
			} else if (init.arrival && self.cal.days[init.arrival] && self.cal.days[init.arrival].a) {
				self.cal.select(init.arrival, null);
			}
		});
	};

	Booking.prototype.releaseBack = function (token) {
		var self = this;
		api(this.cfg, 'POST', 'release', { token: token }).then(function () {
			self.flash(self.t.payment_cancelled, 'info', true);
			self.cal.reset();
			try {
				var u = new URL(window.location.href);
				u.searchParams.delete('cvm_back');
				window.history.replaceState(null, '', u.toString());
			} catch (e) { /* niente */ }
		});
	};

	Booking.prototype.flash = function (msg, type, sticky) {
		var n = this.notice;
		n.textContent = msg;
		n.className = 'cvm-bw-notice is-' + (type || 'info');
		clearTimeout(this.flashTimer);
		if (!sticky) {
			this.flashTimer = setTimeout(function () { n.textContent = ''; n.className = 'cvm-bw-notice'; }, 4500);
		}
	};

	Booking.prototype.stepper = function (key, label, min, maxOverride) {
		var self = this;
		var value = el('span', { class: 'cvm-bw-step-val', 'aria-live': 'polite' }, String(this.state[key]));
		var max = function () {
			if (maxOverride) { return maxOverride; }
			var used = self.state.adults + self.state.children + (self.cfg.infantsCount ? self.state.infants : 0);
			if (key === 'infants' && !self.cfg.infantsCount) { return 5; }
			return self.state[key] + Math.max(0, self.cfg.maxGuests - used);
		};
		var change = function (delta) {
			var next = self.state[key] + delta;
			if (next < min || next > max()) { return; }
			self.state[key] = next;
			self.refreshSteppers();
			self.requote();
		};
		var minus = el('button', { type: 'button', class: 'cvm-bw-step', 'aria-label': '−1 ' + label, onclick: function () { change(-1); } }, '−');
		var plus = el('button', { type: 'button', class: 'cvm-bw-step', 'aria-label': '+1 ' + label, onclick: function () { change(1); } }, '+');
		this.steppers[key] = { value: value, minus: minus, plus: plus, min: min, max: max };
		return el('div', { class: 'cvm-bw-stepper' }, el('span', { class: 'cvm-bw-step-label' }, label), el('div', { class: 'cvm-bw-step-ctl' }, minus, value, plus));
	};

	Booking.prototype.refreshSteppers = function () {
		var self = this;
		Object.keys(this.steppers).forEach(function (k) {
			var s = self.steppers[k];
			s.value.textContent = String(self.state[k]);
			s.minus.disabled = self.state[k] <= s.min;
			s.plus.disabled = self.state[k] >= s.max();
		});
	};

	Booking.prototype.onDates = function (arrival, departure) {
		var t = this.t;
		this.state.arrival = arrival;
		this.state.departure = departure;
		this.clearBtn.hidden = !arrival;
		if (!arrival) {
			this.hint.textContent = t.select_dates;
		} else if (!departure) {
			var info = this.cal.days[arrival] || {};
			this.hint.textContent = t.select_departure + (info.ms > 1 ? ' · ' + fmt(t.min_stay, { n: info.ms }) : '');
		} else {
			this.hint.textContent = dateLabel(arrival, this.cfg, { weekday: 'short', day: 'numeric', month: 'short' }) + ' → ' +
				dateLabel(departure, this.cfg, { weekday: 'short', day: 'numeric', month: 'short' }) + ' · ' + nightsLabel(diff(arrival, departure), t);
		}
		this.refreshSteppers();
		this.requote();
	};

	Booking.prototype.requote = function () {
		var self = this;
		clearTimeout(this.quoteTimer);
		if (!this.state.arrival || !this.state.departure) {
			this.quote = null;
			this.renderSummary();
			return;
		}
		this.summary.classList.add('is-loading');
		this.quoteTimer = setTimeout(function () {
			var seq = ++self.quoteSeq;
			api(self.cfg, 'POST', 'quote', self.stayPayload()).then(function (r) {
				if (seq !== self.quoteSeq) { return; }
				self.summary.classList.remove('is-loading');
				if (!r.ok) { self.showError(r.data.message || self.t.err_generic); return; }
				self.applyQuote(r.data.quote);
			});
		}, 200);
	};

	Booking.prototype.stayPayload = function () {
		var s = this.state;
		return {
			arrival: s.arrival,
			departure: s.departure,
			adults: s.adults,
			children: s.children,
			infants: s.infants,
			pets: s.pets,
			extras: s.extras,
			promo: s.promo
		};
	};

	Booking.prototype.applyQuote = function (q) {
		var errs = (q && q.errors) || [];
		var promoErr = errs.filter(function (e) { return e.code === 'promo' || e.code === 'promo_min'; });
		if (this.promoMsg) {
			this.promoMsg.textContent = promoErr.length ? promoErr[0].message : (q && q.promo && q.promo.ok ? '✓ ' + q.promo.code : '');
			this.promoMsg.className = 'cvm-bw-field-msg' + (promoErr.length ? ' is-err' : ' is-ok');
		}
		if (promoErr.length && promoErr.length === errs.length) {
			// Un codice sbagliato non deve bloccare la prenotazione.
			this.state.promo = '';
			this.requote();
			return;
		}
		this.quote = q;
		this.renderSummary();
	};

	Booking.prototype.showError = function (msg) {
		this.errorBox.textContent = msg;
		this.errorBox.hidden = !msg;
	};

	Booking.prototype.renderSummary = function () {
		var t = this.t;
		var cfg = this.cfg;
		var q = this.quote;
		var box = this.summary;
		box.innerHTML = '';
		this.showError('');
		if (!q) {
			box.appendChild(el('p', { class: 'cvm-bw-muted' }, t.choose_dates_first));
			this.form.hidden = true;
			return;
		}
		box.appendChild(el('p', { class: 'cvm-bw-dates' },
			dateLabel(q.arrival, cfg, { day: 'numeric', month: 'short', year: 'numeric' }) + ' → ' +
			dateLabel(q.departure, cfg, { day: 'numeric', month: 'short', year: 'numeric' })));
		var errs = (q.errors || []).filter(function (e) { return e.code !== 'promo' && e.code !== 'promo_min'; });
		if (errs.length) {
			this.showError(errs.map(function (e) { return e.message; }).join(' '));
			this.form.hidden = true;
			return;
		}
		var table = el('table', { class: 'cvm-bw-lines' });
		q.lines.forEach(function (l) {
			table.appendChild(el('tr', { class: l.amount < 0 ? 'is-discount' : '' }, el('td', null, l.label), el('td', null, (l.amount < 0 ? '−' : '') + money(Math.abs(l.amount), cfg))));
		});
		table.appendChild(el('tr', { class: 'is-total' }, el('td', null, t.total), el('td', null, money(q.total, cfg))));
		box.appendChild(table);
		var s = q.schedule;
		if (s.mode === 'deposit') {
			box.appendChild(el('div', { class: 'cvm-bw-schedule' },
				el('div', null, el('span', null, t.pay_now), el('strong', null, money(s.now, cfg))),
				el('div', null, el('span', null, fmt(t.pay_later, { date: dateLabel(s.later_date, cfg, { day: 'numeric', month: 'short', year: 'numeric' }) })), el('span', null, money(s.later, cfg)))
			));
			box.appendChild(el('p', { class: 'cvm-bw-note' }, t.pay_later_note));
		}
		if (q.security > 0) { box.appendChild(el('p', { class: 'cvm-bw-note' }, fmt(t.security_note, { amount: money(q.security, cfg) }))); }
		if (t.tax_note) { box.appendChild(el('p', { class: 'cvm-bw-note' }, t.tax_note)); }
		if (!cfg.payable) {
			this.showError(t.err_payment_setup + (cfg.contact.length ? ' ' + cfg.contact.join(' · ') : ''));
			this.form.hidden = true;
			return;
		}
		this.submit.textContent = fmt(t.book_button, { amount: money(s.now, cfg) });
		this.form.hidden = false;
	};

	Booking.prototype.field = function (name, label, type, required, attrs) {
		var id = 'cvm-bw-' + name + '-' + Math.random().toString(36).slice(2, 7);
		var input;
		if (type === 'textarea') {
			input = el('textarea', Object.assign({ id: id, name: name, rows: 3, class: 'cvm-bw-input' }, attrs || {}));
		} else if (type === 'country') {
			input = el('select', { id: id, name: name, class: 'cvm-bw-input', autocomplete: 'country' });
			input.appendChild(el('option', { value: '' }, '—'));
			var names = null;
			try { names = new Intl.DisplayNames([this.cfg.lang], { type: 'region' }); } catch (e) { names = null; }
			var lang = this.cfg.lang;
			var list = COUNTRIES.map(function (c) { var n = c; try { n = names ? names.of(c) : c; } catch (e) { n = c; } return { c: c, n: n || c }; });
			list.sort(function (a, b) { return a.n.localeCompare(b.n, lang); });
			list.forEach(function (x) { input.appendChild(el('option', { value: x.c }, x.n)); });
		} else {
			input = el('input', Object.assign({ id: id, name: name, type: type, class: 'cvm-bw-input' }, attrs || {}));
		}
		if (required) { input.required = true; }
		var lab = el('label', { for: id, class: 'cvm-bw-label' }, label, required ? null : el('span', { class: 'cvm-bw-opt' }, ' · ' + this.t.optional));
		return el('div', { class: 'cvm-bw-field', 'data-field': name }, lab, input, el('span', { class: 'cvm-bw-field-msg' }));
	};

	Booking.prototype.buildForm = function () {
		var t = this.t;
		var cfg = this.cfg;
		var self = this;
		var f = cfg.fields;
		var form = el('form', { class: 'cvm-bw-card cvm-bw-form', novalidate: true, hidden: true });
		form.appendChild(el('h3', { class: 'cvm-bw-h3' }, t.your_details));
		var grid = el('div', { class: 'cvm-bw-fields' });
		grid.appendChild(this.field('first_name', t.first_name, 'text', true, { autocomplete: 'given-name' }));
		grid.appendChild(this.field('last_name', t.last_name, 'text', true, { autocomplete: 'family-name' }));
		grid.appendChild(this.field('email', t.email, 'email', true, { autocomplete: 'email', inputmode: 'email' }));
		if (f.phone !== 'hidden') { grid.appendChild(this.field('phone', t.phone, 'tel', f.phone === 'required', { autocomplete: 'tel', inputmode: 'tel' })); }
		if (f.country !== 'hidden') { grid.appendChild(this.field('country', t.country, 'country', f.country === 'required')); }
		if (f.arrival_time !== 'hidden') { grid.appendChild(this.field('arrival_time', t.arrival_time, 'time', f.arrival_time === 'required')); }
		form.appendChild(grid);
		if (f.notes !== 'hidden') { form.appendChild(this.field('notes', t.notes, 'textarea', f.notes === 'required')); }
		if (f.invoice !== 'hidden') { form.appendChild(this.field('invoice', t.invoice, 'textarea', f.invoice === 'required')); }
		// Trappola per i bot: invisibile alle persone.
		form.appendChild(el('div', { class: 'cvm-bw-hp', 'aria-hidden': 'true' }, el('input', { type: 'text', name: 'website', tabindex: '-1', autocomplete: 'off' })));
		var links = [];
		if (cfg.termsUrl) { links.push(el('a', { href: cfg.termsUrl, target: '_blank', rel: 'noopener' }, t.terms_link)); }
		if (cfg.privacyUrl) { links.push(el('a', { href: cfg.privacyUrl, target: '_blank', rel: 'noopener' }, t.privacy_link)); }
		var linkSpan = links.length ? el('span', { class: 'cvm-bw-terms-links' }, ' (', links.reduce(function (acc, a, i) { if (i) { acc.push(' · '); } acc.push(a); return acc; }, []), ')') : null;
		form.appendChild(el('div', { class: 'cvm-bw-field', 'data-field': 'terms' },
			el('label', { class: 'cvm-bw-terms' }, el('input', { type: 'checkbox', name: 'terms', class: 'cvm-bw-check' }), el('span', null, t.accept_terms, linkSpan)),
			el('span', { class: 'cvm-bw-field-msg' })
		));
		this.submit = el('button', { type: 'submit', class: 'cvm-bw-btn cvm-bw-btn-block' }, t.continue);
		this.payBox = el('div', { class: 'cvm-bw-paybox' });
		form.appendChild(this.submit);
		form.appendChild(this.payBox);
		form.appendChild(el('p', { class: 'cvm-bw-note cvm-bw-secure' }, '🔒 ' + fmt(t.secure_payment, { minutes: cfg.holdMinutes })));
		form.addEventListener('submit', function (e) { e.preventDefault(); self.book(); });
		// Appena l'ospite corregge un campo, il suo errore sparisce.
		var clear = function (e) {
			var wrap = e.target.closest('[data-field]');
			if (!wrap || !wrap.classList.contains('is-invalid')) { return; }
			wrap.classList.remove('is-invalid');
			var m = wrap.querySelector('.cvm-bw-field-msg');
			if (m) { m.textContent = ''; }
			if (!form.querySelector('.is-invalid')) { self.showError(''); }
		};
		form.addEventListener('input', clear);
		form.addEventListener('change', clear);
		return form;
	};

	Booking.prototype.markFields = function (fields) {
		var form = this.form;
		Array.prototype.forEach.call(form.querySelectorAll('[data-field]'), function (wrap) {
			var name = wrap.getAttribute('data-field');
			var msg = fields && fields[name];
			wrap.classList.toggle('is-invalid', !!msg);
			var m = wrap.querySelector('.cvm-bw-field-msg');
			if (m) { m.textContent = msg ? (name === 'terms' ? msg : '') : ''; }
		});
		var first = form.querySelector('.is-invalid input, .is-invalid select, .is-invalid textarea');
		if (first) { first.focus(); }
	};

	Booking.prototype.book = function () {
		var t = this.t;
		var self = this;
		var form = this.form;
		var data = {};
		Array.prototype.forEach.call(form.elements, function (x) {
			if (!x.name) { return; }
			data[x.name] = x.type === 'checkbox' ? x.checked : x.value.trim();
		});
		var errors = {};
		['first_name', 'last_name'].forEach(function (k) { if (!data[k]) { errors[k] = t[k]; } });
		if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.email || '')) { errors.email = t.email; }
		Object.keys(this.cfg.fields).forEach(function (k) {
			if (self.cfg.fields[k] === 'required' && !data[k]) { errors[k] = t[k]; }
		});
		if (!data.terms) { errors.terms = t.err_terms; }
		this.markFields(errors);
		if (Object.keys(errors).length) {
			this.showError(errors.terms && Object.keys(errors).length === 1 ? t.err_terms : t.err_fields);
			return;
		}
		this.showError('');
		this.submit.disabled = true;
		this.submit.textContent = t.loading;
		var stay = this.stayPayload();
		stay.expected_total = this.quote ? this.quote.total : null;
		var returnUrl = window.location.href;
		try { if (window.top !== window.self && document.referrer) { returnUrl = document.referrer; } } catch (e) { returnUrl = document.referrer || returnUrl; }
		api(this.cfg, 'POST', 'book', { stay: stay, guest: data, return_url: returnUrl, website: data.website || '' }).then(function (r) {
			if (r.ok && r.data.url) {
				self.submit.textContent = t.redirecting;
				try { window.sessionStorage.setItem('cvm_last_token', r.data.token); } catch (e) { /* niente */ }
				goTop(r.data.url, self.payBox, t);
				return;
			}
			self.submit.disabled = false;
			var d = r.data || {};
			if (d.fields && Object.keys(d.fields).length) { self.markFields(d.fields); }
			if (d.quote) { self.quote = d.quote; self.renderSummary(); }
			self.showError(d.message || t.err_generic);
			if (d.code === 'unavailable') {
				self.cal.reset();
			}
			if (self.quote) { self.submit.textContent = fmt(t.book_button, { amount: money(self.quote.schedule.now, self.cfg) }); }
		});
	};

	/* ---------- Solo calendario ---------- */

	function CalendarOnly(root, cfg) {
		var t = cfg.texts;
		root.innerHTML = '';
		var action = el('a', { class: 'cvm-bw-btn', hidden: true, target: '_top' }, t.book_these_dates);
		var hint = el('p', { class: 'cvm-bw-hint' }, t.select_dates);
		var cal = new Calendar(cfg, {
			onChange: function (a, d) {
				if (a && d) {
					var url = new URL(cfg.bookingUrl, window.location.href);
					url.searchParams.set('cvm_from', a);
					url.searchParams.set('cvm_to', d);
					action.href = url.toString();
					action.hidden = false;
					hint.textContent = dateLabel(a, cfg) + ' → ' + dateLabel(d, cfg) + ' · ' + nightsLabel(diff(a, d), t);
				} else {
					action.hidden = true;
					hint.textContent = a ? t.select_departure : t.select_dates;
				}
			},
			onProblem: function (code, vars) { hint.textContent = fmt(t['err_' + code], vars); }
		});
		root.appendChild(el('div', { class: 'cvm-bw-inner' },
			cfg.title ? el('h2', { class: 'cvm-bw-title' }, t.title) : null,
			hint, cal.node, el('div', { class: 'cvm-bw-actions' }, action)));
		cal.load();
	}

	/* ---------- Ricerca compatta ---------- */

	function Search(root, cfg) {
		var t = cfg.texts;
		root.innerHTML = '';
		var today = todayYmd();
		var a = el('input', { type: 'date', class: 'cvm-bw-input', min: today, 'aria-label': t.arrival, required: true });
		var d = el('input', { type: 'date', class: 'cvm-bw-input', min: addDays(today, 1), 'aria-label': t.departure, required: true });
		var g = el('select', { class: 'cvm-bw-input', 'aria-label': t.guests });
		for (var i = 1; i <= cfg.maxGuests; i++) { g.appendChild(el('option', { value: i, selected: i === Math.min(2, cfg.maxGuests) }, String(i))); }
		a.addEventListener('change', function () {
			if (a.value) {
				d.min = addDays(a.value, 1);
				if (!d.value || d.value <= a.value) { d.value = addDays(a.value, 2); }
			}
		});
		var form = el('form', { class: 'cvm-bw-search', onsubmit: function (e) {
			e.preventDefault();
			var url = new URL(cfg.bookingUrl, window.location.href);
			if (a.value) { url.searchParams.set('cvm_from', a.value); }
			if (d.value) { url.searchParams.set('cvm_to', d.value); }
			url.searchParams.set('cvm_adults', g.value);
			try { (window.top || window).location.href = url.toString(); } catch (err) { window.location.href = url.toString(); }
		} },
			el('label', { class: 'cvm-bw-sfield' }, el('span', null, t.arrival), a),
			el('label', { class: 'cvm-bw-sfield' }, el('span', null, t.departure), d),
			el('label', { class: 'cvm-bw-sfield cvm-bw-sfield-small' }, el('span', null, t.guests), g),
			el('button', { type: 'submit', class: 'cvm-bw-btn' }, t.check_availability)
		);
		root.appendChild(form);
	}

	/* ---------- Pagina dell'ospite ---------- */

	function Manage(card, cfg) {
		var t = cfg.texts;
		var result = card.querySelector('.cvm-bw-result');
		var show = function (msg, type) {
			if (!result) { return; }
			result.textContent = msg;
			result.className = 'cvm-bw-result cvm-bw-msg' + (type === 'err' ? ' cvm-bw-msg-err' : '');
		};
		if (cfg.poll) {
			var tries = 0;
			var tick = function () {
				tries++;
				api(cfg, 'GET', 'booking?t=' + encodeURIComponent(cfg.token) + '&session=' + encodeURIComponent(cfg.session || '')).then(function (r) {
					if (r.ok && r.data.status && r.data.status !== 'pending') { window.location.reload(); return; }
					if (tries < 20) { setTimeout(tick, 3000); }
				});
			};
			setTimeout(tick, 2500);
		}
		card.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-cvm-action]');
			if (!btn) { return; }
			var action = btn.getAttribute('data-cvm-action');
			btn.disabled = true;
			if (action === 'pay-balance') {
				show(t.redirecting);
				api(cfg, 'POST', 'pay-balance', { token: cfg.token }).then(function (r) {
					if (r.ok && r.data.url) { goTop(r.data.url, null, t); return; }
					btn.disabled = false;
					show(r.data.message || t.err_generic, 'err');
				});
			} else if (action === 'cancel' || action === 'cancel-confirm') {
				var confirm = action === 'cancel-confirm';
				api(cfg, 'POST', 'cancel', { token: cfg.token, confirm: confirm }).then(function (r) {
					btn.disabled = false;
					if (!r.ok) { show(r.data.message || t.err_generic, 'err'); return; }
					if (!confirm) {
						show(r.data.message);
						btn.setAttribute('data-cvm-action', 'cancel-confirm');
						btn.textContent = t.cancel_button + ' ✓';
						btn.classList.add('cvm-bw-btn-danger');
						return;
					}
					show(r.data.message);
					btn.remove();
					setTimeout(function () { window.location.reload(); }, 3500);
				});
			}
		});
	}

	/* ---------- Avvio ---------- */

	function init(node) {
		if (node.__cvm) { return; }
		node.__cvm = true;
		var cfg;
		try { cfg = JSON.parse(node.getAttribute('data-config') || '{}'); } catch (e) { return; }
		var type = node.getAttribute('data-cvm-widget');
		// Lingua del visitatore: italiano se il browser è in italiano, altrimenti inglese.
		if (cfg.textsAll) {
			var nav = ((navigator.languages && navigator.languages[0]) || navigator.language || 'en').slice(0, 2).toLowerCase();
			cfg.lang = cfg.textsAll[nav] ? nav : 'en';
			cfg.texts = cfg.textsAll[cfg.lang];
			(cfg.extras || []).forEach(function (x) { if (x.names && x.names[cfg.lang]) { x.name = x.names[cfg.lang]; } });
			node.setAttribute('lang', cfg.lang);
			delete cfg.textsAll;
		}
		if (type === 'booking') { new Booking(node, cfg); }
		else if (type === 'calendar') { CalendarOnly(node, cfg); }
		else if (type === 'search') { Search(node, cfg); }
		else if (type === 'manage') { Manage(node, cfg); }
	}

	function start() {
		Array.prototype.forEach.call(document.querySelectorAll('[data-cvm-widget]'), init);
		autoHeight();
	}

	window.CVMBooking = { init: init, _test: { addDays: addDays, diff: diff, fmt: fmt, Calendar: Calendar } };
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
