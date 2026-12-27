/* Casa Volterra — app per il telefono. Gli stessi comandi dell'area admin, in schermate piccole. */
(function () {
	'use strict';
	var C = JSON.parse(document.body.getAttribute('data-cvm'));
	var $ = function (id) { return document.getElementById(id); };
	var view = $('view'), sheet = $('sheet'), turn = 0, count = 0, dirty = false, reg = null;

	/* ---------- Mattoni ---------- */
	var ICONS = {
		oggi: 'M4 11l8-7 8 7v9h-5v-6H9v6H4z', messaggi: 'M4 5h16v11H9l-5 4z', ospiti: 'M12 12a4 4 0 100-8 4 4 0 000 8zM4 21c0-4 4-6 8-6s8 2 8 6',
		calendario: 'M4 6h16v14H4zM4 10h16M8 3v4M16 3v4', back: 'M15 5l-7 7 7 7', next: 'M9 5l7 7-7 7', pulizie: 'M12 3v8M8 11h8l1 10H7zM10.5 21v-5M13.5 21v-5', mese: 'M4 6h16v14H4zM4 10h16M8 3v4M16 3v4', impostazioni: 'M6 17V11a6 6 0 0112 0v6l2 2H4zM10 21h4', altro: 'M5 12h.01M12 12h.01M19 12h.01', soldi: 'M5 20V11M11 20V4M17 20v-7M3 20h18', prezzi: 'M18 7a7 7 0 100 10M4 10.5h9M4 13.500h9', articoli: 'M5 4h14v16H5zM8 8h8M8 12h8M8 16h5', recensioni: 'M12 4l2.500 5.200 5.500.8-4 4 1 5.700-5-2.700-5 2.700 1-5.700-4-4 5.500-.8z', sito: 'M12 3 5 6v5c0 5 3 8 7 10 4-2 7-5 7-10V6zM9 12l2 2 4-4', web: 'M14 4h6v6M20 4l-9 9M18 14v6H4V6h6', statistiche: 'M12 3v9h9A9 9 0 1112 3zM15 3.500A9 9 0 0120.500 9H15z', avvisi: 'M6 17V11a6 6 0 0112 0v6l2 2H4zM10 21h4', vista: 'M4 5h7v6H4zM13 5h7v6h-7zM4 13h7v6H4zM13 13h7v6h-7z', invia: 'M4 12l16-8-6 16-3-7z', gear: 'M4 7h10M18 7h2M4 17h2M10 17h10M16 4.5v5M8 14.5v5'
	};
	function icon(n, cls) {
		var s = document.createElementNS('http://www.w3.org/2000/svg', 'svg'), p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
		s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('class', cls || 'i'); s.setAttribute('aria-hidden', 'true'); p.setAttribute('d', ICONS[n]);
		if (cls) { s.setAttribute('class', 'i ' + cls); }
		s.appendChild(p); return s;
	}
	function h(tag, a) {
		var e = document.createElement(tag), i;
		Object.keys(a || {}).forEach(function (k) {
			var v = a[k];
			if (v === null || v === undefined || v === false) { return; }
			if (k === 'on') { Object.keys(v).forEach(function (n) { e.addEventListener(n, v[n]); }); }
			else if (k === 'c') { e.style.setProperty('--c', v); }
			else if (k === 'text') { e.textContent = v; }
			else if (k === 'cls') { e.className = v; }
			else if (k === 'value') { e.value = v; }
			else { e.setAttribute(k, v === true ? '' : v); }
		});
		for (i = 2; i < arguments.length; i++) {
			[].concat(arguments[i]).forEach(function (x) { if (x !== null && x !== undefined && x !== false && x !== '') { e.appendChild(typeof x === 'object' ? x : document.createTextNode(x)); } });
		}
		return e;
	}
	function toast(t, bad) {
		var b = $('toast'); b.textContent = t; b.className = 'on' + (bad ? ' bad' : '');
		clearTimeout(toast.t); toast.t = setTimeout(function () { b.className = ''; }, bad ? 6000 : 3200);
	}
	function btn(label, fn, cls) {
		return h('button', { type: 'button', cls: 'btn ' + (cls || ''), text: label, on: { click: function (e) { fn(e.currentTarget); } } });
	}

	/* ---------- Server ---------- */
	function call(method, path, body, again) {
		return fetch(C.rest + path, {
			method: method, credentials: 'same-origin', cache: 'no-store',
			headers: Object.assign({ 'X-WP-Nonce': C.nonce }, body ? { 'Content-Type': 'application/json' } : {}),
			body: body ? JSON.stringify(body) : undefined
		}).catch(function () { throw new Error('Non c\'è connessione. Riprova.'); }).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (d) {
				if (r.ok && d.ok !== false) { return d; }
				if (!again && (r.status === 403 || r.status === 401) && /nonce|forbidden|not_logged/.test(d.code || '')) {
					// L'app può restare aperta per giorni: si rinnova il lasciapassare, oppure si torna all'accesso.
					return fetch(C.renew, { credentials: 'same-origin', cache: 'no-store' }).then(function (x) { return x.ok ? x.text() : ''; }).then(function (n) {
						if (!/^[a-f0-9]{6,20}$/.test(n)) { location.href = C.app; throw new Error('Accesso scaduto.'); }
						C.nonce = n; return call(method, path, body, true);
					});
				}
				throw new Error(d.message || 'Qualcosa non ha funzionato (' + r.status + ').');
			});
		});
	}
	var get = function (p) { return call('GET', p); }, post = function (p, b) { return call('POST', p, b || {}); };
	function act(b, promise, done) {
		b.disabled = true;
		return promise.then(function (d) { dirty = false; if (sheet.open && sheet.contains(b)) { sheet.close(); } if (d.message || d.warning) { toast(d.warning || d.message, !!d.warning); } (done || draw)(d); })
			.catch(function (e) { b.disabled = false; toast(e.message, true); });
	}

	/* ---------- Cornice ---------- */
	var CLEANER = C.role === 'clean';
	var TABS = CLEANER ? [['pulizie', 'Pulizie'], ['mese', 'Calendario'], ['impostazioni', 'Notifiche']] : null;
	var NAMES = { calendario: 'Calendario', messaggi: 'Messaggi', statistiche: 'Statistiche', ospiti: 'Ospiti', pulizie: 'Pulizie', prezzi: 'Prezzi' }, news = 0;
	function dock() { TABS = [['oggi', 'Oggi']].concat((C.tabs || []).map(function (t) { return [t, NAMES[t]]; }), [['altro', 'Altro']]); }
	if (!CLEANER) { dock(); }
	/* La pagina si apre da Altro solo se non ha un pulsante suo. */
	function home(t) { return (C.tabs || []).indexOf(t) > -1 ? t : 'altro'; }
	function up(t) { return home(t) === 'altro' ? '#/altro' : ''; }
	function badge(n) {
		if (typeof n === 'number') { count = n; }
		if (navigator.setAppBadge) { (count ? navigator.setAppBadge(count) : navigator.clearAppBadge()).catch(function () {}); }
	}
	function frame(title, tab, back) {
		var bar = $('bar'), tabs = $('tabs');
		bar.textContent = '';
		if (back) { bar.appendChild(h('button', { type: 'button', 'aria-label': 'Indietro', on: { click: function () { location.hash = back; } } }, icon('back'))); }
		bar.appendChild(h('h1', { text: title }));
		if (!CLEANER) { bar.appendChild(h('button', { type: 'button', cls: 'bell', 'aria-label': news ? news + ' avvisi nuovi' : 'Avvisi', on: { click: function () { location.hash = '#/avvisi'; } } }, icon('avvisi'), news ? h('span', { cls: 'dot', text: news > 99 ? '99' : String(news) }) : null)); }
		tabs.textContent = '';
		TABS.forEach(function (t) {
			tabs.appendChild(h('a', { href: '#/' + t[0], 'aria-current': t[0] === tab ? 'page' : null }, icon(t[0]), h('span', { text: t[1] }), t[0] === 'oggi' && count ? h('span', { cls: 'dot', 'aria-label': count + ' cose da fare', text: count > 99 ? '99' : String(count) }) : null));
		});
	}
	function fill() { view.textContent = ''; [].concat.apply([], arguments).forEach(function (x) { if (x) { view.appendChild(x); } }); }
	function openSheet() { // Se è già aperto (scheda dal calendario) si sostituisce il contenuto.
		sheet.textContent = '';
		[].slice.call(arguments).forEach(function (x) { if (x) { sheet.appendChild(x); } });
		sheet.appendChild(btn('Annulla', function () { sheet.close(); }, 'plain wide'));
		if (!sheet.open) { sheet.showModal(); }
		var head = sheet.querySelector('h2'); // Senza questo si apre subito la tastiera o il calendario del telefono.
		if (head) { head.setAttribute('tabindex', '-1'); head.focus(); }
	}
	sheet.addEventListener('click', function (e) { if (e.target === sheet) { sheet.close(); } });
	function ask(question, label, fn) { openSheet(h('h2', { text: question }), btn(label, function (b) { sheet.close(); fn(b); }, 'main wide')); }

	var STEP = { review: 'me', send: 'me', partial: 'warn', todo: '', done: 'ok' };
	/* Prezzo pagato e tipo di prenotazione: si leggono in ogni elenco. */
	function deal(b) {
		if (!b.paid && !b.refund && !b.genius) { return null; }
		return h('small', { cls: 'deal' }, b.paid ? h('b', { text: b.paid }) : null, b.refund ? h('span', { cls: 'pay ' + b.kind, text: b.refund }) : null, b.genius ? h('span', { cls: 'pay g', text: b.genius }) : null);
	}
	function person(b, to) {
		return h('a', { cls: 'row', href: to || '#/ospiti/' + b.id }, h('span', { cls: 'ch', c: b.color }), h('div', {}, h('strong', { text: b.name }), h('small', { text: b.when + ' · ' + b.dates }), h('small', { text: b.channel + (b.people ? ' · ' + b.people + (b.people === 1 ? ' persona' : ' persone') : '') }), deal(b)), b.steps && b.done < b.steps ? h('span', { cls: 'tag ' + (STEP[b.step] || ''), text: b.done + ' di ' + b.steps }) : (b.step ? h('span', { cls: 'tag ' + (STEP[b.step] || ''), text: b.step_label }) : null));
	}
	function list(items) { return h('div', { cls: 'list' }, items); }

	/* ---------- Oggi ---------- */
	function today() {
		return get('app/home').then(function (d) {
			news = d.notices || 0; badge(d.count); frame(d.date, 'oggi');
			var on = function (k) { return d.show.indexOf(k) > -1; }, m = d.month, auto = d.prices.mode === 'auto';
			return [
				!d.live ? h('p', { cls: 'note', text: 'Prenotazioni e prezzi sono già collegati ai portali. Messaggi automatici e invii a Polizia e Comune partono dalla messa in servizio.' }) : null,
				nag(d.push, d.quiet),
				on('todo') && d.todo.length ? h('h2', { text: 'Da fare' }) : null,
				on('todo') && d.todo.length ? list(d.todo.map(function (t) { return h('a', { cls: 'row', href: t.to || t.link, target: t.to ? null : '_blank', rel: t.to ? null : 'noopener' }, h('div', {}, h('strong', { text: t.text }), t.sub ? h('small', { text: t.sub }) : null), icon('next', 'go')); })) : null,
				on('house') ? h('h2', { text: 'In casa e di passaggio' }) : null,
				on('house') ? (d.today.length ? list(d.today.map(function (b) { return person(b); })) : h('p', { cls: 'empty', text: 'Oggi la casa è libera.' })) : null,
				on('next') && d.next.length ? h('h2', { text: 'Prossimi arrivi' }) : null,
				on('next') && d.next.length ? list(d.next.map(function (b) { return person(b); })) : null,
				on('clean') && d.clean.length ? h('h2', { text: 'Pulizie' }) : null,
				on('clean') && d.clean.length ? list(d.clean.map(function (j) { return h('a', { cls: 'row', href: '#/pulizie' }, h('div', {}, h('strong', { text: j.label }), h('small', { text: cleanWhen(j) })), j.status === 'done' ? h('span', { cls: 'tag ok', text: 'Fatta' }) : (j.issue ? h('span', { cls: 'tag warn', text: 'Problema' }) : icon('next', 'go'))); })) : null,
				on('month') ? h('h2', { text: m.label }) : null,
				on('month') ? h('a', { cls: 'box sum link', href: '#/statistiche' }, h('div', {}, h('small', { text: 'Incassato' }), h('strong', { text: m.gross })), h('div', {}, h('small', { text: 'Notti' }), h('strong', { text: String(m.nights) })), h('div', {}, h('small', { text: 'Occupazione' }), h('strong', { text: m.pct + '%' }))) : null,
				on('prices') && d.prices.mode !== 'off' ? h('h2', { text: 'Prezzi' }) : null,
				on('prices') && d.prices.mode !== 'off' ? list([h('a', { cls: 'row', href: '#/prezzi' }, h('div', {}, h('strong', { text: many(d.prices.wait, 'Una notte aspetta il tuo sì', 'notti aspettano il tuo sì', 'Nessun prezzo da approvare') }), h('small', { text: auto ? 'I prezzi cambiano da soli' : 'Ti chiedo prima di cambiarli' })), icon('next', 'go'))]) : null
			];
		});
	}

	/* ---------- Messaggi ---------- */
	function threads() {
		return get('app/threads').then(function (d) {
			frame('Messaggi', home('messaggi'), up('messaggi'));
			var start = btn('Scrivi a un ospite', pickGuest, 'main');
			var chats = (d.chats || []).length ? [h('h2', { text: 'Chat nella guida' }), list(d.chats.map(function (t) {
				return h('a', { cls: 'row', href: '#/chat/' + t.id }, h('span', { cls: 'ch', c: t.color }), h('div', {}, h('strong', { text: t.name }), h('small', { cls: 'one', text: t.last }), h('small', { text: t.dates + ' · ' + t.at })), icon('next', 'go'));
			}))] : [];
			if (!d.threads.length) { return [h('p', { cls: 'empty', text: d.off ? 'Il modulo Messaggi è spento.' : 'Nessun messaggio. Quelli di Airbnb, Booking.com e Vrbo e le email compaiono qui appena qualcuno scrive.' }), d.off ? null : h('div', { cls: 'acts' }, start, btn('Controlla ora', function (b) { act(b, post('messages/pull')); }))].concat(chats); }
			return [list(d.threads.map(function (t) {
				return h('a', { cls: 'row' + (t.unread ? ' is-new' : ''), href: '#/messaggi/' + t.id }, h('span', { cls: 'ch', c: t.color }), h('div', {}, h('strong', { text: t.name }), h('small', { cls: 'one', text: t.last }), h('small', { text: t.dates + (t.at ? ' · ' + t.at : '') })), t.draft ? h('span', { cls: 'tag me', text: 'Bozza' }) : (t.unread ? h('span', { cls: 'tag warn', text: 'Nuovo' }) : null));
			})), h('div', { cls: 'acts' }, start, btn('Controlla ora', function (b) { act(b, post('messages/pull')); }))].concat(chats);
		});
	}
	function pickGuest() {
		get('app/guests').then(function (d) {
			openSheet(h('h2', { text: 'A chi vuoi scrivere?' }), d.guests.length ? list(d.guests.slice(0, 40).map(function (b) { return person(b, '#/messaggi/' + b.id); })) : h('p', { cls: 'empty', text: 'Nessun ospite in arrivo.' }));
		}).catch(function (e) { toast(e.message, true); });
	}
	function chat(id) {
		return get('app/chat/' + id).then(function (d) {
			frame(d.booking.name, 'messaggi', '#/messaggi');
			var tel = (d.phone || '').replace(/\D/g, '');
			return [h('a', { cls: 'row box', href: '#/ospiti/' + id }, h('span', { cls: 'ch', c: d.booking.color }), h('div', {}, h('strong', { text: 'Chat nella guida' }), h('small', { text: d.booking.dates + ' · ' + d.booking.when })), icon('next', 'go')),
				d.flow.length ? h('div', { cls: 'flow' }, d.flow.map(function (m) { return h('div', { cls: 'msg ' + m.from }, m.body, h('small', { text: [m.at, m.label].filter(Boolean).join(' · ') })); })) : h('p', { cls: 'empty', text: 'Nessuna domanda.' }),
				h('p', { cls: 'note', text: 'Qui risponde l\'assistente. Per parlare tu con l\'ospite usa i messaggi, WhatsApp o il telefono.' }),
				h('div', { cls: 'acts' }, d.write ? h('a', { cls: 'btn main', href: '#/messaggi/' + id, text: 'Scrivi un messaggio' }) : null, tel ? h('a', { cls: 'btn', href: 'https://wa.me/' + tel, target: '_blank', rel: 'noopener', text: 'WhatsApp' }) : null, tel ? h('a', { cls: 'btn', href: 'tel:+' + tel, text: 'Chiama' }) : null)];
		});
	}
	function area(label, value) { return h('textarea', { 'aria-label': label, maxlength: 5000, rows: 5, value: value || '', on: { input: function () { dirty = true; } } }); }
	function mail(id) {
		return get('app/mail/' + id.slice(1)).then(function (d) {
			badge(d.count); frame(d.name, 'messaggi', '#/messaggi');
			var out = [h('p', { cls: 'note', text: d.other + (d.box ? ' · scrive a ' + d.box : '') }), h('div', { cls: 'flow' }, d.flow.map(function (m) { return h('div', { cls: 'msg ' + m.from }, m.body, h('small', { text: m.at })); }))];
			if (d.booking) { out.push(h('div', { cls: 'acts' }, h('a', { cls: 'btn', href: '#/ospiti/' + d.booking, text: 'Prenotazione' }))); }
			if (d.box) {
				var mine = area('La tua risposta'); mine.maxLength = 20000;
				out.push(h('div', { cls: 'box' }, h('h3', { text: 'Rispondi' }), mine, h('div', { cls: 'acts' }, btn('Invia da ' + d.box, function (b) {
					if (!mine.value.trim()) { toast('Scrivi prima la risposta.', true); return; }
					act(b, post('mail/' + id.slice(1), { body: mine.value }));
				}, 'main'))));
			}
			return out;
		});
	}
	function thread(id) {
		if (/^m\d+$/.test(id)) { return mail(id); }
		return get('app/thread/' + id).then(function (d) {
			badge(d.count); frame(d.booking.name, 'messaggi', '#/messaggi');
			var out = [h('a', { cls: 'row box', href: '#/ospiti/' + id }, h('span', { cls: 'ch', c: d.booking.color }), h('div', {}, h('strong', { text: d.booking.dates }), h('small', { text: d.booking.channel + ' · ' + d.booking.when })), icon('next', 'go'))];
			out.push(d.flow.length ? h('div', { cls: 'flow' }, d.flow.map(function (m) {
				return h('div', { cls: 'msg ' + m.from }, m.body, h('small', { cls: m.bad ? 'bad' : '', text: [m.at, m.label, m.bad].filter(Boolean).join(' · ') }));
			})) : h('p', { cls: 'empty', text: 'Ancora nessun messaggio.' }));
			d.drafts.forEach(function (x) {
				var t = area(x.label, x.body);
				out.push(h('div', { cls: 'box draft' }, h('h3', { text: x.label }), x.note ? h('p', { cls: 'why', text: x.note }) : null, t, h('div', { cls: 'acts' }, btn('Scarta', function (b) { act(b, post('messages/' + x.id + '/skip')); }), btn('Approva e invia', function (b) { act(b, post('messages/' + x.id + '/send', { body: t.value })); }, 'main'))));
			});
			if (!d.route) { out.push(h('p', { cls: 'note', text: d.why || 'Da qui non si può scrivere a questo ospite: non arriva da un portale collegato e manca l\'email.' })); return out; }
			var last = d.flow[d.flow.length - 1];
			if (d.ai && !d.drafts.length && last && last.from === 'guest') {
				out.push(h('div', { cls: 'acts' }, btn('Prepara una risposta', function (b) { b.textContent = 'Ci penso…'; act(b, post('messages/booking/' + id + '/suggest')); })));
			}
			var mine = area('La tua risposta'), pick = h('select', { 'aria-label': 'Parti da un modello' }, h('option', { value: '', text: 'Parti da un modello…' }), Object.keys(d.templates).map(function (k) { return h('option', { value: k, text: d.templates[k] }); }));
			pick.addEventListener('change', function () {
				if (!pick.value) { return; }
				post('messages/render', { booking: Number(id), template: pick.value }).then(function (r) { mine.value = r.body; dirty = true; if (r.missing.length) { toast('Da completare: ' + r.missing.join(', '), true); } }).catch(function (e) { toast(e.message, true); });
			});
			out.push(h('div', { cls: 'box' }, h('h3', { text: 'Scrivi tu' }), h('label', { cls: 'f' }, pick), mine, h('div', { cls: 'acts' }, btn(d.route === 'email' ? 'Invia per email' : 'Invia su ' + d.route, function (b) {
				if (!mine.value.trim()) { toast('Scrivi prima il messaggio.', true); return; }
				act(b, post('messages/booking/' + id, { body: mine.value }));
			}, 'main'))));
			return out;
		});
	}

	/* ---------- Ospiti ---------- */
	function past() {
		return get('app/guests?past=1').then(function (d) {
			frame('Ospiti passati', 'ospiti', '#/ospiti');
			return [d.guests.length ? list(d.guests.map(function (b) { return person(b); })) : h('p', { cls: 'empty', text: 'Nessun soggiorno negli ultimi sei mesi.' })];
		});
	}
	function guests() {
		return get('app/guests').then(function (d) {
			frame('Ospiti', home('ospiti'), up('ospiti'));
			var old = h('div', { cls: 'acts' }, h('a', { cls: 'btn', href: '#/passati', text: 'Ospiti passati' }));
			if (!d.guests.length) { return [h('p', { cls: 'empty', text: 'Nessun arrivo in programma.' }), old]; }
			var me = d.guests.filter(function (b) { return b.step === 'review' || b.step === 'send'; }), rest = d.guests.filter(function (b) { return me.indexOf(b) < 0; });
			return [me.length ? h('h2', { text: 'Tocca a te' }) : null, me.length ? list(me.map(function (b) { return person(b); })) : null, rest.length && me.length ? h('h2', { text: 'Gli altri' }) : null, rest.length ? list(rest.map(function (b) { return person(b); })) : null, old];
		});
	}
	function pairs(rows) {
		var dl = h('dl'), n = 0;
		rows.forEach(function (r) { if (r[1]) { n++; dl.appendChild(h('dt', { text: r[0] })); dl.appendChild(h('dd', {}, r[1])); } });
		return n ? dl : null;
	}
	var WHO = { ospite: 'Tocca all\'ospite', tu: 'Tocca a te', automatico: 'Parte da solo', dopo: 'Più avanti' };
	function guest(id) {
		return get('app/guest/' + id).then(function (d) {
			var b = d.booking, c = d.checkin, out = [], on = function (k) { return d.show.indexOf(k) > -1; }, doIt = function (what) { return function (x) { act(x, post('checkin', { booking: Number(id), 'do': what })); }; };
			frame(b.name, home('ospiti') === 'ospiti' ? 'ospiti' : '', '#/ospiti');
			if (b.status === 'cancelled') { out.push(h('p', { cls: 'note bad', text: 'Prenotazione cancellata.' })); }
			var tel = (b.phone || '').replace(/\D/g, ''), miss = d.steps.filter(function (s) { return !s.done; }), mine = miss.filter(function (s) { return s.who === 'tu'; });
			out.push(h('div', { cls: 'box top' }, h('div', { cls: 'head' }, h('div', {}, h('strong', { cls: 'big', text: b.when }), h('small', { text: b.dates + ', ' + b.nights + (b.nights === 1 ? ' notte' : ' notti') + (b.people ? ', ' + b.people + (b.people === 1 ? ' persona' : ' persone') : '') })), h('span', { cls: 'tag', text: b.channel })),
				h('div', { cls: 'paid' }, h('div', {}, h('small', { text: 'Ha pagato' }), h('strong', { text: b.paid || 'Non arrivato da ' + b.channel })), d.money && d.money.net && b.paid ? h('div', {}, h('small', { text: 'Ti resta' }), h('strong', { text: d.money.net })) : null),
				h('p', { cls: 'deal big2' }, b.refund ? h('span', { cls: 'pay ' + b.kind, text: b.refund }) : h('span', { cls: 'pay', text: 'Rimborso: regole di ' + b.channel }), b.genius ? h('span', { cls: 'pay g', text: b.genius }) : null),
				h('div', { cls: 'quick' }, d.write ? h('a', { href: '#/messaggi/' + id }, icon('messaggi'), 'Messaggi') : null, tel ? h('a', { href: 'https://wa.me/' + tel, target: '_blank', rel: 'noopener' }, icon('invia'), 'WhatsApp') : null, tel ? h('a', { href: 'tel:+' + tel }, icon('ospiti'), 'Chiama') : null, d.chat ? h('a', { href: '#/chat/' + id }, icon('messaggi'), 'Chat guida') : null)));
			if (c && c.submitted && c.review && !c.identified && c.needs_me) { out.push(photos(d, id, doIt)); }
			if (d.last) { out.push(h('a', { cls: 'row box', href: '#/messaggi/' + id }, h('div', {}, h('strong', { text: d.last.from === 'guest' ? 'Ha scritto l\'ospite' : 'Ultimo messaggio tuo' }), h('small', { text: d.last.body }), h('small', { text: d.last.at })), icon('next', 'go'))); }
			if (on('steps') && d.steps.length) {
				out.push(h('h2', { text: miss.length ? (mine.length ? 'Tocca a te' : 'Che cosa manca') : 'Tutto fatto' }));
				out.push(h('div', { cls: 'box' }, h('div', { cls: 'gauge' }, d.steps.map(function (s) { return h('i', { cls: s.done ? 'y' : (s.bad ? 'b' : '') }); })), h('ul', { cls: 'steps' }, d.steps.map(function (s) {
					return h('li', { cls: s.done ? 'y' : (s.bad ? 'b' : '') }, h('div', {}, h('strong', { text: s.text }), s.sub ? h('small', { text: s.sub }) : null), !s.done && WHO[s.who] ? h('small', { cls: 'whose', text: WHO[s.who] }) : null);
				}))));
			}
			if (c) {
				(c.offices || []).forEach(function (o) { if (o.bad && o.note) { out.push(h('p', { cls: 'note bad', text: o.name + ': ' + o.note })); } });
				var a = [];
				if (!c.review && d.live) { a.push(btn('Manda promemoria', function (x) { ask('Mandare all\'ospite il promemoria con il link del check-in?', 'Manda', function () { doIt('remind')(x); }); })); }
				if (c.ready) { a.push(btn(c.info_at ? 'Rimanda le informazioni' : 'Manda le informazioni', function (x) { ask('Mandare all\'ospite la guida con tutte le informazioni?', 'Manda', function () { doIt('info')(x); }); }, c.info_at ? '' : 'main')); }
				if (d.live) { a.push(btn('Copia link del check-in', function () { copy(c.link, 'Link copiato.'); })); }
				if (d.guide) { a.push(btn('Copia link della guida', function () { copy(d.guide, 'Link copiato.'); })); }
				var can = (c.offices || []).filter(function (o) { return o.can && o.on; });
				if (can.length && c.open) { a.push(btn('Invia adesso', function (x) { ask('Inviare adesso ' + can.map(function (o) { return o.name.charAt(0).toLowerCase() + o.name.slice(1); }).join(' e ') + ' per ' + b.name + '?', 'Invia', function () { act(x, post('police', { booking: Number(id), 'do': 'send' })); }); }, 'main')); }
				else if (can.some(function (o) { return o.bad; })) { a.push(h('a', { cls: 'btn main', href: c.web + '#invio', target: '_blank', rel: 'noopener', text: 'Controlla l\'invio' })); }
				a.push(h('a', { cls: 'btn', href: c.web, target: '_blank', rel: 'noopener', text: 'Scheda completa sul sito' }));
				out.push(h('div', { cls: 'acts' }, a));
			}
			if (on('stay')) {
				out.push(h('h2', { text: 'Soggiorno' }), h('div', { cls: 'box' }, pairs([['Arrivo', d.times[0]], ['Partenza', d.times[1]], ['Persone', d.split || (b.people ? String(b.people) : 'da confermare')], ['Orario di arrivo', b.arrival_time], ['Lingua', d.lang], ['Telefono', b.phone ? h('a', { href: 'tel:' + b.phone.replace(/[^\d+]/g, ''), text: b.phone }) : ''], ['Email', b.email ? h('a', { href: 'mailto:' + b.email, text: b.email }) : ''], ['Prenotazione', d.ref], ['Prenotata il', d.booked], ['Pulizia', d.clean ? d.clean.label + (d.clean.status === 'done' ? ', fatta' : '') + (d.clean.same ? ', entro le ' + d.clean.by : '') : '']])));
			}
			if (on('money') && d.money) {
				out.push(h('h2', { text: 'Importi' }), h('div', { cls: 'box' }, pairs([['Ha pagato', d.money.gross || 'Non si sa'], ['Commissione', d.money.commission], ['Ti resta', d.money.net], ['di cui pulizie', d.money.cleaning], ['A notte', d.money.night], ['Tassa di soggiorno', c ? (c.left ? 'mancano ' + c.left : (c.paid ? c.paid + ' pagata' : '')) : '']].concat(d.money.payments.map(function (p) { return [p.label, p.amount + ', ' + p.status.toLowerCase()]; })))));
			}
			if (on('who') && d.who) {
				var w = d.who;
				out.push(h('h2', { text: 'Chi è' }), h('div', { cls: 'box' }, pairs([['Già stato qui', w.before.length ? w.before.length + (w.before.length === 1 ? ' volta, il ' : ' volte, l\'ultima il ') + w.before[w.before.length - 1] : 'No'], ['Sconto Genius', w.booking ? (w.genius === null ? 'Non si sa' : (w.genius ? (w.pct ? w.pct + '%' : 'Sì') : 'No')) : ''], ['Cancellazione', w.booking ? (b.refund || 'Non si sa') : '']]),
					w.profile.length ? h('ul', { cls: 'plain' }, w.profile.map(function (p) { p = p.replace(/^L'ospite /, ''); return h('li', { text: p.charAt(0).toUpperCase() + p.slice(1) }); })) : null, w.profile.length ? h('p', { cls: 'why', text: 'Da Booking, visibile fino al ' + w.until + '.' }) : null));
			}
			if (c && on('people')) {
				if (c.submitted && !(c.review && !c.identified && c.needs_me) && !c.open && c.vault) { out.push(h('h2', { text: 'Persone e documenti' }), unlock('Per vederli serve il codice.')); }
				if (c.people.length) { out.push(h('h2', { text: 'Persone' }), people(c)); }
			}
			if (on('notes')) {
				var t = area('Le tue note', b.mine); t.rows = 3; t.placeholder = 'Le vedi solo tu';
				out.push(h('h2', { text: 'Note' }), b.notes ? h('div', { cls: 'box' }, h('h3', { text: 'Dall\'ospite' }), h('p', { cls: 'pre', text: b.notes })) : null, h('div', { cls: 'box' }, h('h3', { text: 'Le tue' }), t, h('div', { cls: 'acts' }, btn('Salva nota', function (x) { act(x, post('app/note', { id: Number(id), text: t.value })); }))));
			}
			return out;
		});
	}
	function copy(text, done) {
		var old = function () { var t = h('textarea', { cls: 'off', value: text }); document.body.appendChild(t); t.select(); var ok = false; try { ok = document.execCommand('copy'); } catch (e) { ok = false; } t.remove(); toast(ok ? done : 'Non riesco a copiare.', !ok); };
		if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(text).then(function () { toast(done); }, old); } else { old(); }
	}
	function people(c) {
		return list(c.people.map(function (p) { return h('div', { cls: 'row' }, h('div', {}, h('strong', { text: p.name }), h('small', { text: p.birth + ' · ' + p.citizen }), p.doc ? h('small', { text: p.doc }) : null, p.exempt ? h('small', { text: 'Esenzione da verificare: ' + p.exempt }) : null)); }));
	}
	function unlock(text) {
		var i = h('input', { type: 'text', cls: 'code', inputmode: 'numeric', autocomplete: 'one-time-code', maxlength: 6, 'aria-label': 'Codice a 6 cifre' });
		var b = btn('Apri', function (x) { act(x, post('vault', { 'do': 'unlock', code: i.value })); }, 'main wide');
		i.addEventListener('input', function () { i.value = i.value.replace(/\D/g, ''); if (i.value.length === 6 && !b.disabled) { b.click(); } });
		return h('div', { cls: 'box' }, h('h3', { text: 'Archivio protetto' }), h('p', { cls: 'why', text: text + ' Lo trovi in Microsoft Authenticator.' }), h('label', { cls: 'f' }, i), b);
	}
	function photos(d, id, doIt) {
		var c = d.checkin;
		if (!c.open) { return c.vault ? unlock('Per vedere le foto e accettare serve il codice.') : h('p', { cls: 'note warn', text: 'Attiva prima l\'archivio protetto sul sito, in Adempimenti → Ricevute.' }); }
		return h('div', { cls: 'box draft' }, h('h3', { text: 'Controlla il documento' }), c.flags.map(function (f) { return h('p', { cls: 'note warn', text: f }); }),
			c.photos.length ? h('div', { cls: 'pics' }, c.photos.map(function (p) { return h('figure', {}, h('figcaption', { text: p.label }), h('a', { href: p.src, target: '_blank', rel: 'noopener' }, h('img', { src: p.src, alt: p.label + ' del documento' }))); })) : h('p', { cls: 'why', text: 'Nessuna foto salvata.' }),
			h('div', { cls: 'acts' }, btn('Falle rifare', function (x) { ask('Le foto di adesso si cancellano e l\'ospite dovrà rifarle. Continuare?', 'Falle rifare', function () { doIt('doc-redo')(x); }); }), btn('Accetta e manda tutto', doIt('identify'), 'main')));
	}

	/* ---------- Calendario ---------- */
	var month = null, MONTHS = ['Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno', 'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre'];
	function iso(y, m, d) { var x = new Date(Date.UTC(y, m, d)); return x.toISOString().slice(0, 10); }
	function plus(day, n) { var p = day.split('-'); return iso(+p[0], +p[1] - 1, +p[2] + n); }
	function calendar() {
		if (!month) { var n = new Date(); month = [n.getFullYear(), n.getMonth()]; }
		var from = iso(month[0], month[1], 1), to = iso(month[0], month[1] + 1, 1);
		return get('calendar?from=' + from + '&to=' + to).then(function (d) {
			frame('Calendario', home('calendario'), up('calendario'));
			var by = {}, grid = h('div', { cls: 'cal' }), x = from, lead = (new Date(from + 'T00:00:00Z').getUTCDay() + 6) % 7, i;
			d.bookings.forEach(function (b) { if (b.status !== 'cancelled') { for (var k = b.arrival < from ? from : b.arrival; k < b.departure && k < to; k = plus(k, 1)) { by[k] = b; } } });
			['L', 'M', 'M', 'G', 'V', 'S', 'D'].forEach(function (w) { grid.appendChild(h('span', { cls: 'd', text: w })); });
			for (i = 0; i < lead; i++) { grid.appendChild(h('i')); }
			for (; x < to; x = plus(x, 1)) { grid.appendChild(cell(x, by[x], d, from)); }
			while ((grid.childNodes.length) % 7) { grid.appendChild(h('i')); }
			var move = function (n) { return function () { var z = new Date(Date.UTC(month[0], month[1] + n, 1)); month = [z.getUTCFullYear(), z.getUTCMonth()]; draw(true); }; };
			var ev = (d.events || []).filter(function (e) { return e.start_date < to && e.end_date >= from; });
			return [h('div', { cls: 'month' }, h('button', { type: 'button', 'aria-label': 'Mese prima', on: { click: move(-1) } }, icon('back')), h('strong', { text: MONTHS[month[1]] + ' ' + month[0] }), h('button', { type: 'button', 'aria-label': 'Mese dopo', on: { click: move(1) } }, icon('next'))), grid,
				h('div', { cls: 'acts' }, btn('Manda a chi pulisce', shareClean, 'main'), h('a', { cls: 'btn', href: '#/ospiti', text: 'Elenco ospiti' }), h('a', { cls: 'btn', href: '#/prezzi', text: 'Prezzi' })),
				h('p', { cls: 'why3', text: 'Tocca una notte libera per cambiare il prezzo o chiuderla, una prenotazione per aprirla.' }),
				stays(d, from, to),
				d.sync && d.sync.simulation ? h('p', { cls: 'empty', text: 'Beds24 è in simulazione: blocchi e prezzi non arrivano ai portali.' }) : null,
				ev.length ? h('h2', { text: 'Eventi' }) : null, ev.length ? list(ev.map(function (e) { return h('div', { cls: 'row' }, h('div', {}, h('strong', { text: e.name }), h('small', { text: short(e.start_date) + (e.end_date !== e.start_date ? ' → ' + short(e.end_date) : '') }))); })) : null];
		});
	}
	/* Le prenotazioni del mese in elenco: sul telefono le strisce sono corte. */
	function stays(d, from, to) {
		var l = d.bookings.filter(function (b) { return b.status !== 'cancelled' && b.status !== 'block' && b.arrival < to && b.departure > from; }).sort(function (a, b) { return a.arrival < b.arrival ? -1 : 1; });
		return h('div', {}, l.length ? h('h2', { text: 'Prenotazioni del mese' }) : null, l.length ? list(l.map(function (b) {
			var p = Number(b.adults || 0) + Number(b.children || 0);
			return h('a', { cls: 'row' + (b.departure < d.today ? ' old' : ''), href: '#/ospiti/' + b.id }, h('span', { cls: 'ch', c: (d.channels[b.channel] || {}).color || '#7A6F8F' }), h('div', {}, h('strong', { text: short(b.arrival) + ' → ' + short(b.departure) }), h('small', { text: who(b) + (p ? ', ' + p + (p === 1 ? ' persona' : ' persone') : '') }), deal(b)), icon('next', 'go'));
		})) : null);
	}
	/* Il messaggio per la signora delle pulizie: si vede, si ritocca, si manda. */
	function shareClean() {
		var now = new Date(), y0 = now.getFullYear(), m0 = now.getMonth(), at = month ? (month[0] - y0) * 12 + month[1] - m0 : 0, pick = {}, turnNo = 0;
		var names = h('input', { type: 'checkbox' }), t = h('textarea', { 'aria-label': 'Messaggio', rows: 12, cls: 'letter' });
		names.checked = memo('cvm_clean_names') === '1';
		var load = function () {
			var l = Object.keys(pick).filter(function (k) { return pick[k]; }).sort(), me = ++turnNo;
			memo('cvm_clean_names', names.checked ? '1' : null);
			if (!l.length) { t.value = 'Scegli almeno un mese.'; return; }
			t.value = 'Un attimo…';
			get('app/cleantext?months=' + l.join(',') + (names.checked ? '&names=1' : '')).then(function (d) { if (me === turnNo) { t.value = d.text; } }).catch(function (e) { t.value = ''; toast(e.message, true); });
		};
		var chips = h('div', { cls: 'chips', role: 'group', 'aria-label': 'Mesi' }), i;
		for (i = 0; i < 12; i++) { (function (n) {
			var z = new Date(Date.UTC(y0, m0 + n, 1)), key = z.toISOString().slice(0, 7), yy = z.getUTCFullYear();
			pick[key] = n === Math.max(0, Math.min(11, at));
			chips.appendChild(h('button', { type: 'button', 'aria-pressed': pick[key] ? 'true' : 'false', 'aria-label': MONTHS[z.getUTCMonth()] + ' ' + yy, text: MONTHS[z.getUTCMonth()], on: { click: function (e) { pick[key] = !pick[key]; e.currentTarget.setAttribute('aria-pressed', pick[key] ? 'true' : 'false'); load(); } } }));
		}(i)); }
		names.addEventListener('change', load); load();
		openSheet(h('h2', { text: 'Messaggio per le pulizie' }), h('p', { cls: 'why3', text: 'Tocca i mesi da mandare, uno o più.' }), chips, h('label', { cls: 'check bare' }, names, h('span', { text: 'Con i nomi degli ospiti' })), h('label', { cls: 'f' }, 'Niente prezzi. Puoi ritoccarlo prima di mandarlo.', t),
			btn(navigator.share ? 'Manda' : 'Apri WhatsApp', function () {
				if (navigator.share) { navigator.share({ text: t.value }).catch(function (e) { if (e.name !== 'AbortError') { copy(t.value, 'Copiato: incollalo dove vuoi.'); } }); } else { window.open('https://wa.me/?text=' + encodeURIComponent(t.value), '_blank', 'noopener'); }
			}, 'main wide'), btn('Copia', function () { copy(t.value, 'Copiato: incollalo su WhatsApp.'); }, 'wide'));
	}
	function short(s) { var p = s.split('-'); return Number(p[2]) + ' ' + MONTHS[p[1] - 1].toLowerCase(); }
	function who(b) { return b.status === 'block' ? (b.last_name || 'Blocco') : ((b.first_name + ' ' + b.last_name).trim() || 'Ospite'); }
	function cell(day, b, d, from) {
		var r = d.rates[day] || {}, n = Number(day.slice(8)), a = b && b.arrival === day, z = false, col = b ? ((d.channels[b.channel] || {}).color || '#7A6F8F') : null;
		// Una striscia sola per settimana, così il nome si legge per intero.
		var dow = (new Date(day + 'T00:00:00Z').getUTCDay() + 6) % 7, head = b && (a || day === from || dow === 0), k = 1, bar = null;
		if (head) {
			while (dow + k < 7 && plus(day, k) < b.departure && plus(day, k).slice(0, 7) === day.slice(0, 7)) { k++; }
			z = plus(day, k) === b.departure;
			bar = h('u', { cls: (a ? 'a ' : '') + (z ? 'z' : ''), c: col, text: who(b) });
			bar.style.setProperty('--n', k - 1);
		}
		return h('button', { type: 'button', cls: (day === d.today ? 'now ' : '') + (day < d.today ? 'past' : ''), 'aria-label': short(day) + (b ? ', ' + who(b) : ', libero') + (r.price ? ', ' + r.price + ' euro' : ''), on: { click: function () { dayTap(day, b, r, d); } } },
			h('b', { text: String(n) }), !b && r.price ? h('em', { text: Math.round(r.price) + ' €' }) : null, head ? bar : null);
	}
	function dayTap(day, b, r, d) {
		if (b && b.status !== 'block') { location.hash = '#/ospiti/' + b.id; return; }
		if (b) {
			openSheet(h('h2', { text: who(b) }), h('p', { cls: 'why', text: short(b.arrival) + ' → ' + short(b.departure) }), btn('Togli il blocco', function (x) { act(x, call('DELETE', 'blocks/' + b.id), function () { sheet.close(); toast('Date di nuovo libere.'); draw(); }); }, 'main wide'));
			return;
		}
		if (day < d.today) { return; }
		var f = h('input', { type: 'date', value: day, min: d.today }), t = h('input', { type: 'date', value: day, min: d.today }), p = h('input', { type: 'number', inputmode: 'decimal', min: 1, step: 1, value: r.price ? Math.round(r.price) : '' }), m = h('input', { type: 'number', inputmode: 'numeric', min: 1, max: 60, value: r.min_stay || '' }), note = h('input', { type: 'text', maxlength: 80, placeholder: 'Per esempio: lavori' });
		var old = [p.value, m.value];
		f.addEventListener('change', function () { if (t.value < f.value) { t.value = f.value; } });
		openSheet(h('h2', { text: short(day) }), h('div', { cls: 'two' }, h('label', { cls: 'f' }, 'Dalla notte del', f), h('label', { cls: 'f' }, 'Alla notte del', t)),
			h('div', { cls: 'two' }, h('label', { cls: 'f' }, 'Prezzo a notte (€)', p), h('label', { cls: 'f' }, 'Notti minime', m)),
			btn('Salva prezzo', function (x) {
				var o = { from: f.value, to: t.value };
				if (p.value && (p.value !== old[0] || f.value !== t.value)) { o.price = Number(p.value); }
				if (m.value && (m.value !== old[1] || f.value !== t.value)) { o.min_stay = Number(m.value); }
				if (!o.price && !o.min_stay) { toast('Cambia il prezzo o le notti minime.', true); return; }
				act(x, post('rates', o), function (z) { sheet.close(); if (!z.warning) { toast('Salvato.'); } draw(); });
			}, 'main wide'), h('h2', { text: 'Oppure chiudi queste notti' }), h('label', { cls: 'f' }, 'Nota', note), btn('Blocca le date', function (x) {
				act(x, post('blocks', { arrival: f.value, departure: plus(t.value, 1), note: note.value }), function (z) { sheet.close(); if (!z.warning) { toast('Date bloccate.'); } draw(); });
			}, 'wide'));
	}

	/* ---------- Pulizie ---------- */
	function cleanWhen(j) {
		if (j.same) { return 'Dalle ' + j.from + ' alle ' + j.by + ', poi arrivano ' + (j.next.people || 'nuovi ospiti'); }
		return (j.from ? 'Dalle ' + j.from + '. ' : '') + (j.next ? 'Prossimo arrivo ' + j.next.label + (j.next.people ? ': ' + j.next.people : '') : 'Nessun arrivo in programma');
	}
	function cleanCard(j, d) {
		var today = j.day === d.today, late = j.day < d.today && !j.status, box = h('div', { cls: 'box' + (today && !j.status ? ' draft' : '') });
		box.appendChild(h('h3', { text: (today ? 'Oggi, ' : '') + j.label }));
		box.appendChild(h('p', { text: cleanWhen(j) }));
		box.appendChild(h('p', { cls: 'why2', text: j.extra ? 'Pulizia in più' : 'Parte ' + j.leaves.name + (j.leaves.people ? ', ' + j.leaves.people : '') + (j.same ? ' · Arriva ' + j.next.name : '') }));
		if (j.note) { box.appendChild(h('p', { cls: 'note', text: j.note })); }
		if (j.issue) { box.appendChild(h('p', { cls: 'note warn', text: 'Problema segnalato: ' + j.issue })); }
		var a = [];
		if (j.status === 'done') { box.appendChild(h('p', { cls: 'tag ok', text: '✓ Fatta il ' + j.done })); a.push(btn('Annulla', function (b) { act(b, post('clean/mark', { ref: j.ref, 'do': 'undo' })); }, 'plain')); }
		else if (j.status === 'skipped') { box.appendChild(h('p', { cls: 'tag', text: 'Non serve' })); }
		else if (j.day <= d.today) { a.push(btn('Fatta', function (b) { act(b, post('clean/mark', { ref: j.ref, 'do': 'done' })); }, today || late ? 'main' : '')); }
		if (j.status !== 'skipped' && j.day <= d.today) { a.push(btn(j.issue ? 'Cambia segnalazione' : 'Segnala un problema', function () { cleanText(j, 'issue', 'Che cosa non va?', j.issue, 'Per esempio: lampadina bruciata, manca il detersivo'); })); }
		if (d.manage) {
			a.push(btn('Nota', function () { cleanText(j, 'note', 'Nota per chi pulisce', j.note, 'Per esempio: preparare la culla'); }));
			if (j.extra) { a.push(btn('Togli', function (b) { ask('Togliere questa pulizia?', 'Togli', function () { act(b, post('clean/edit', { ref: j.ref, 'do': 'remove' })); }); })); }
			else if (j.status !== 'done') { a.push(btn(j.status === 'skipped' ? 'Rimetti' : 'Non serve', function (b) { act(b, post('clean/edit', { ref: j.ref, 'do': 'skip' })); })); }
		}
		if (a.length) { box.appendChild(h('div', { cls: 'acts' }, a)); }
		return box;
	}
	function cleanText(j, what, title, old, hint) {
		var t = h('textarea', { 'aria-label': title, maxlength: 400, placeholder: hint, value: old || '' }), o = { ref: j.ref, 'do': what };
		openSheet(h('h2', { text: title }), h('label', { cls: 'f' }, t), btn('Salva', function (b) { o[what] = t.value; act(b, post(what === 'note' ? 'clean/edit' : 'clean/mark', o), function (r) { sheet.close(); toast(r.message); draw(); }); }, 'main wide'));
	}
	function cleaning() {
		return get('clean/list').then(function (d) {
			frame('Pulizie', CLEANER ? 'pulizie' : home('pulizie'), CLEANER ? '' : up('pulizie'));
			var past = d.jobs.filter(function (j) { return j.day < d.today; }), open = past.filter(function (j) { return !j.status; }), next = d.jobs.filter(function (j) { return j.day >= d.today; }), out = [];
			if (CLEANER) { out.push(nag(d.push, 'Accendi le notifiche: saprai subito se una pulizia cambia.')); }
			next.slice(0, 12).forEach(function (j) { out.push(cleanCard(j, d)); });
			if (!next.length) { out.push(h('p', { cls: 'empty', text: 'Nessuna pulizia in programma.' })); }
			if (past.length) { out.push(h('h2', { text: open.length ? 'Ultimi 7 giorni, da segnare' : 'Ultimi 7 giorni' })); past.reverse().forEach(function (j) { out.push(cleanCard(j, d)); }); }
			if (d.manage) {
				out.push(h('div', { cls: 'acts' }, btn('Aggiungi una pulizia', function () {
					var day = h('input', { type: 'date', min: d.today, value: d.today }), note = h('input', { type: 'text', maxlength: 400, placeholder: 'Per esempio: pulizia a fondo' });
					openSheet(h('h2', { text: 'Pulizia in più' }), h('label', { cls: 'f' }, 'Giorno', day), h('label', { cls: 'f' }, 'Nota', note), btn('Aggiungi', function (b) { act(b, post('clean/edit', { 'do': 'extra', day: day.value, note: note.value }), function (r) { sheet.close(); toast(r.message); draw(); }); }, 'main wide'));
				}), h('a', { cls: 'btn', href: C.admin + 'cvm-cleaning', target: '_blank', rel: 'noopener', text: 'Conti e voti sul sito' })));
			}
			return out;
		});
	}
	function cleanMonth() {
		if (!month) { var n = new Date(); month = [n.getFullYear(), n.getMonth()]; }
		var from = iso(month[0], month[1], 1), to = iso(month[0], month[1] + 1, 1);
		return get('clean/list?month=' + from.slice(0, 7)).then(function (d) {
			frame('Calendario', 'mese');
			var by = {}, grid = h('div', { cls: 'cal' }), x = from, lead = (new Date(from + 'T00:00:00Z').getUTCDay() + 6) % 7, i;
			d.jobs.forEach(function (j) { if (j.status !== 'skipped') { by[j.day] = j; } });
			['L', 'M', 'M', 'G', 'V', 'S', 'D'].forEach(function (w) { grid.appendChild(h('span', { cls: 'd', text: w })); });
			for (i = 0; i < lead; i++) { grid.appendChild(h('i')); }
			for (; x < to; x = plus(x, 1)) { (function (day, j) {
				grid.appendChild(h('button', { type: 'button', cls: (day === d.today ? 'now ' : '') + (day < d.today ? 'past ' : '') + (j ? 'job' : ''), 'aria-label': short(day) + (j ? ', pulizia' : ''), on: { click: function () { if (j) { openSheet(cleanCard(j, d)); } } } }, h('b', { text: String(Number(day.slice(8))) }), j ? h('em', { text: j.status === 'done' ? '✓' : (j.same ? 'entro ' + j.by : 'pulizia') }) : null));
			}(x, by[x])); }
			while (grid.childNodes.length % 7) { grid.appendChild(h('i')); }
			var move = function (n) { return function () { var z = new Date(Date.UTC(month[0], month[1] + n, 1)); month = [z.getUTCFullYear(), z.getUTCMonth()]; draw(true); }; };
			return [h('div', { cls: 'month' }, h('button', { type: 'button', 'aria-label': 'Mese prima', on: { click: move(-1) } }, icon('back')), h('strong', { text: MONTHS[month[1]] + ' ' + month[0] }), h('button', { type: 'button', 'aria-label': 'Mese dopo', on: { click: move(1) } }, icon('next'))), grid, h('p', { cls: 'empty', text: d.jobs.length === 1 ? 'Una pulizia in questo mese.' : d.jobs.length + ' pulizie in questo mese.' })];
		});
	}

	/* ---------- Notifiche e impostazioni ---------- */
	function bytes(s) { var b = atob(s.replace(/-/g, '+').replace(/_/g, '/')), o = new Uint8Array(b.length), i; for (i = 0; i < b.length; i++) { o[i] = b.charCodeAt(i); } return o; }
	function model() {
		var u = navigator.userAgent, m;
		if (/iPhone/.test(u)) { return 'iPhone'; } if (/iPad/.test(u)) { return 'iPad'; }
		m = u.match(/Android [^;]*; ([^;)]+?)(?: Build|\))/); if (m) { return m[1] === 'K' ? 'Telefono Android' : m[1]; }
		return /Mac/.test(u) ? 'Mac' : (/Windows/.test(u) ? 'PC Windows' : 'Dispositivo');
	}
	function standalone() { return navigator.standalone === true || matchMedia('(display-mode: standalone)').matches; }
	function memo(k, v) { try { if (v === undefined) { return localStorage.getItem(k); } if (v === null) { localStorage.removeItem(k); } else { localStorage.setItem(k, v); } } catch (e) { return null; } return null; }
	/* Dove il telefono sa mostrare le notifiche da solo (iPhone da iOS 18.4) ci si iscrive al telefono stesso e non all'app:
	   così la notifica non dipende dal fatto che il telefono riesca a svegliare l'app, che è dove si perdevano. */
	function selfShown() { return 'pushManager' in window; }
	function pm() { return selfShown() ? window.pushManager : (reg && reg.r ? reg.r.pushManager : null); }
	function setup() {
		if (!('serviceWorker' in navigator)) { return Promise.resolve(); }
		return navigator.serviceWorker.register(C.sw, { scope: C.scope }).then(function (r) {
			reg = { r: r, on: false, sub: null };
			return pm() ? pm().getSubscription().then(function (s) { reg.on = !!s; reg.sub = s; }) : null;
		}).catch(function () { reg = null; });
	}
	/* iPhone a volte cancella l'iscrizione da solo e non avvisa: il sito continua a spedire a vuoto. Qui ce ne accorgiamo. */
	var lost = false;
	/* iPhone da iOS 18.4 mostra le notifiche da solo, senza passare dall'app: non manda la conferma di ricezione, e va bene così. */
	var declarative = selfShown();
	function sync() {
		if (!reg || !pm() || !('Notification' in window) || memo('cvm_push_off')) { return Promise.resolve(); }
		if (Notification.permission !== 'granted') { return Promise.resolve(); }
		return post('app/device', { 'do': 'key', ack: declarative ? 0 : 1 }).then(function (d) {
			return ready(reg.r).then(function () { return pm().getSubscription(); }).then(function (s) {
				reg.sub = s; reg.on = !!s; reg.key = d.key;
				if (s && d.health !== 'quiet') {
					return hash(s.endpoint).then(function (id) { return id === d.mine ? null : post('app/device', { 'do': 'add', sub: s.toJSON(), label: model() }); });
				}
				if (!s && !d.mine && !memo('cvm_push_was')) { return null; }
				lost = true; draw(true);
				document.addEventListener('click', heal, true); // iPhone permette di riattivarle solo dentro un tocco: va bene il primo, ovunque.
				return null;
			});
		}).catch(function () {});
	}
	function heal() {
		document.removeEventListener('click', heal, true);
		if (!lost || !reg.key) { return; }
		lost = false;
		connect(reg.key, true).then(function () { toast('Notifiche ricollegate.'); draw(true); }).catch(function () { lost = true; draw(true); });
	}
	/* Iscrizione nuova di zecca, poi si dice al sito qual è. */
	function connect(key, fresh) {
		var opt = { userVisibleOnly: true, applicationServerKey: bytes(key) };
		// Se l'iscrizione al telefono non riesce si torna a quella dell'app: meglio di restare senza.
		var make = function () { return pm().subscribe(opt).catch(function (e) { if (!selfShown() || e.name === 'InvalidStateError') { throw e; } return reg.r.pushManager.subscribe(opt); }); };
		var one = function (p) { return p ? p.getSubscription().then(function (s) { return s ? s.unsubscribe() : null; }).catch(function () {}) : Promise.resolve(); };
		// Via anche l'iscrizione vecchia fatta dall'app: ne resta una sola, quella buona.
		var drop = function () { return one(reg.r.pushManager).then(function () { return selfShown() ? one(window.pushManager) : null; }); };
		return (fresh ? drop().then(make) : make()).catch(function (e) { if (e.name !== 'InvalidStateError') { throw e; } return drop().then(make); }).then(function (s) {
			reg.sub = s; reg.on = true; memo('cvm_push_off', null); memo('cvm_push_was', '1');
			return post('app/device', { 'do': 'add', sub: s.toJSON(), label: model() });
		});
	}
	function nag(known, quiet) {
		if (memo('cvm_push_off') || !('Notification' in window) && known) { return null; }
		var off = 'Notification' in window && Notification.permission === 'denied' && memo('cvm_push_was');
		if (off) { return h('div', { cls: 'note bad' }, h('p', { text: 'Le notifiche sono bloccate dal telefono. Riaccendile in Impostazioni → Notifiche → ' + C.name + '.' })); }
		if (lost || (quiet && reg && reg.on)) { return h('div', { cls: 'note bad' }, h('p', { text: 'Le notifiche si erano staccate da questo telefono.' }), h('div', { cls: 'acts' }, btn('Ricollegale', activate, 'main'))); }
		if ((reg && reg.on) || Number(memo('cvm_push_later') || 0) > Date.now()) { return null; }
		return h('div', { cls: 'note warn' }, h('p', { text: 'Le notifiche su questo telefono sono spente.' }), h('div', { cls: 'acts' }, h('a', { cls: 'btn', href: '#/impostazioni', text: 'Attivale' }), btn('Non ora', function () { memo('cvm_push_later', String(Date.now() + 30 * 864e5)); draw(); }, 'plain')));
	}
	function hash(url) {
		return crypto.subtle.digest('SHA-256', new TextEncoder().encode(url)).then(function (b) { return [].map.call(new Uint8Array(b), function (x) { return ('0' + x.toString(16)).slice(-2); }).join('').slice(0, 16); });
	}
	function activate(b) {
		b.disabled = true; lost = false;
		// Il permesso va chiesto subito, dentro il tocco: iPhone altrimenti lo rifiuta.
		Notification.requestPermission().then(function (p) {
			if (p !== 'granted') { throw new Error('Permesso non dato. Si cambia nelle impostazioni del telefono, alla voce Notifiche.'); }
			return post('app/device', { 'do': 'key' });
		}).then(function (d) {
			return navigator.serviceWorker.getRegistration(C.scope).then(function (r) { reg.r = r || reg.r; return ready(reg.r); }).then(function () { return connect(d.key, true); });
		}).then(function (d) { return tryIt(b, d.id); }).catch(function (e) { b.disabled = false; toast(e.message, true); });
	}
	/* Manda una prova e aspetta che il telefono dica di averla ricevuta. */
	function tryIt(b, id) {
		b.disabled = true; var word = b.textContent; b.textContent = 'Aspetto il telefono…';
		return post('app/device', { 'do': 'status', id: id }).then(function (s) {
			return post('app/device', { 'do': 'test', id: id }).then(function () {
				var n = 0;
				return new Promise(function (ok) {
					(function look2() {
						post('app/device', { 'do': 'status', id: id }).then(function (x) { if (x.seen >= s.now) { ok(true); } else if (++n > (declarative ? 3 : 9)) { ok(false); } else { setTimeout(look2, 1500); } }).catch(function () { ok(false); });
					}());
				});
			});
		}).then(function (yes) {
			b.disabled = false; b.textContent = word;
			if (yes) { toast('Arrivata: le notifiche funzionano.'); draw(); return; }
			// Nessuna conferma dal telefono: può averla mostrata lo stesso. Lo sa solo chi ce l'ha in mano.
			openSheet(h('h2', { text: 'Hai visto la notifica?' }),
				h('p', { cls: 'why', text: 'Ho spedito una notifica di prova con il titolo "Le notifiche funzionano". È comparsa sul telefono, anche solo per un attimo in alto?' }),
				h('div', { cls: 'acts' }, btn('No, niente', function () { explain(id); }), btn('Sì, è comparsa', function () {
					sheet.close();
					post('app/device', { 'do': 'diag', id: id, info: { push: 'vista', ios: iosVersion(), via: declarative ? 'telefono' : 'app' } }).then(function () { toast('Bene: le notifiche arrivano.'); draw(true); }).catch(function () {});
				}, 'main')));
		});
	}
	/* La prova non è arrivata: si guarda dove si ferma. Una notifica fatta comparire dal telefono stesso, senza passare dal sito,
	   dice se è il telefono a non mostrarle o la consegna a non arrivare. I dati della prova vanno al sito, per chi deve capire. */
	function iosVersion() { var v = navigator.userAgent.match(/OS (\d+(?:_\d+)*) like Mac/); return v ? v[1].replace(/_/g, '.') : ''; }
	function explain(id) {
		var info = {
			perm: 'Notification' in window ? Notification.permission : 'assente',
			home: standalone() ? 'sì' : 'no',
			sw: reg && reg.r && reg.r.active ? reg.r.active.state : 'assente',
			sub: reg && reg.sub ? (reg.sub.endpoint.split('/')[2] || '?') : 'assente',
			ios: iosVersion(), via: declarative ? 'telefono' : 'app', push: 'non vista',
			local: '', vista: ''
		};
		var tell = function () { post('app/device', { 'do': 'diag', id: id, info: info }).catch(function () {}); };
		var show = reg && reg.r && reg.r.showNotification && info.perm === 'granted'
			? reg.r.showNotification('Prova dal telefono', { body: 'Questa parte dal telefono, senza passare dal sito.', tag: 'cvm-local', lang: 'it' }).then(function () { return 'mostrata'; }, function (e) { return 'errore ' + (e && e.name || ''); })
			: Promise.resolve('non possibile');
		show.then(function (res) {
			info.local = res; tell();
			var again = btn('Ricollega e riprova', function (x) { sheet.close(); activate(x); }, 'main wide');
			var verdict = function (saw) {
				info.vista = saw ? 'sì' : 'no'; tell();
				openSheet(h('h2', { text: saw ? 'Il telefono le mostra, ma dal sito non arrivano' : 'È il telefono che non le mostra' }),
					saw ? h('p', { cls: 'why', text: 'Il sito ha consegnato la prova al servizio di notifiche, che l\'ha accettata, ma al telefono non è arrivata. Prova in quest\'ordine:' })
						: h('p', { cls: 'why', text: 'Nemmeno una notifica partita dal telefono stesso è comparsa: il blocco è nelle impostazioni del telefono. Controlla:' }),
					saw ? h('ol', { cls: 'plain' }, h('li', { text: 'Spegni e riaccendi il telefono, riapri l\'app e ripeti la prova.' }), h('li', { text: 'Se non basta: togli l\'app dalla schermata Home, riaprila dal browser e aggiungila di nuovo.' }))
						: h('ol', { cls: 'plain' }, h('li', { text: 'Impostazioni → Notifiche → ' + C.name + ': Consenti notifiche acceso, con Blocco schermo, Centro notifiche e Banner.' }), h('li', { text: 'Nessuna Full immersion o Non disturbare attiva.' }), h('li', { text: C.name + ' non deve essere nel Riepilogo programmato.' })),
					h('p', { cls: 'why', text: 'I dati di questa prova sono stati salvati sul sito.' }), again);
			};
			if (res !== 'mostrata') { verdict(false); return; }
			openSheet(h('h2', { text: 'La prova non è arrivata' }),
				h('p', { cls: 'why', text: 'Il sito l\'ha spedita, ma il telefono non ha risposto. Per capire dove si ferma ho appena fatto comparire una notifica direttamente dal telefono, senza passare dal sito.' }),
				h('p', { text: 'L\'hai vista comparire?' }),
				h('div', { cls: 'acts' }, btn('No, niente', function () { verdict(false); }), btn('Sì, l\'ho vista', function () { verdict(true); }, 'main')));
		});
	}
	function ready(r) {
		if (r.active) { return Promise.resolve(r); }
		return new Promise(function (ok) { var w = r.installing || r.waiting; w.addEventListener('statechange', function () { if (w.state === 'activated') { ok(r); } }); });
	}
	function settings() {
		return post('app/device', { 'do': 'key' }).then(function (d) {
			return Promise.resolve(d.mine).then(function (mine) {
				frame('Notifiche', CLEANER ? 'impostazioni' : 'altro', CLEANER ? '' : '#/altro');
				var known = d.devices.some(function (x) { return x.id === mine; }) && reg && reg.on, top, ios = /iPhone|iPad/.test(navigator.userAgent);
				if (reg && pm() && 'Notification' in window) {
					top = known ? h('div', { cls: 'box' }, h('h3', { text: 'Questo telefono riceve le notifiche' }), h('p', { cls: 'why', text: (function () { var x = d.devices.filter(function (y) { return y.id === mine; })[0]; return x && x.seen ? 'Ultima ricevuta: ' + x.seen + '.' : 'Premi "Manda una prova" per controllare.'; }()) }), h('div', { cls: 'acts' }, btn('Manda una prova', function (b) { tryIt(b, mine).catch(function (e) { b.disabled = false; toast(e.message, true); }); }, 'main'), btn('Ricollega', activate), btn('Spegni qui', function (b) { memo('cvm_push_off', '1'); (reg.sub ? reg.sub.unsubscribe() : Promise.resolve()).then(function () { reg.on = false; reg.sub = null; act(b, post('app/device', { 'do': 'remove', id: mine })); }); }, 'plain')))
						: h('div', { cls: 'box draft' }, h('h3', { text: 'Attiva le notifiche su questo telefono' }), h('p', { cls: 'why', text: Notification.permission === 'denied' ? 'Le hai rifiutate in passato: riaccendile nelle impostazioni del telefono, poi torna qui.' : 'Il telefono ti chiederà il permesso, poi arriva subito una prova.' }), btn('Attiva le notifiche', activate, 'main wide'));
				} else {
					top = h('div', { cls: 'box draft' }, h('h3', { text: ios && !standalone() ? 'Prima metti l\'app sulla schermata Home' : 'Questo browser non riceve notifiche' }), h('p', { cls: 'why', text: ios ? 'Apri questa pagina con Safari, premi il tasto Condividi e scegli "Aggiungi alla schermata Home". Poi apri l\'app dalla nuova icona e torna qui. Serve iOS 16.4 o successivo.' : 'Apri questa pagina con Chrome.' }));
				}
				var boxes = [], priv = h('input', { type: 'checkbox' }), save = function () {
					post('app/prefs', { events: boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; }), 'private': priv.checked }).then(function () { toast('Salvato.'); }).catch(function (e) { toast(e.message, true); });
				};
				priv.checked = d['private']; priv.addEventListener('change', save);
				var evs = d.events.map(function (e) { var i = h('input', { type: 'checkbox', value: e.id }); i.checked = e.on; i.addEventListener('change', save); boxes.push(i); return h('label', { cls: 'check' }, i, h('span', { text: e.label })); });
				if (CLEANER) { return [top, h('p', { cls: 'empty', text: 'Ti avviso di pulizie nuove, spostate o annullate, e la mattina di quelle di oggi e domani.' }), h('div', { cls: 'acts' }, h('a', { cls: 'btn plain', href: C.logout, text: 'Esci' }))]; }
				return [top, h('h2', { text: 'Avvisami per' }), list(evs), h('p', { cls: 'empty', text: 'Le urgenze, come un ospite che non riesce a entrare, arrivano sempre.' }), h('h2', { text: 'Riservatezza' }), list([h('label', { cls: 'check' }, priv, h('span', { text: 'Nascondi nomi e testi sulla schermata bloccata' }))]),
					d.devices.length ? h('h2', { text: 'Dispositivi collegati' }) : null,
					d.devices.length ? list(d.devices.map(function (x) { return h('div', { cls: 'row' }, h('div', {}, h('strong', { text: x.label + (x.id === mine ? ' (questo)' : '') }), h('small', { text: 'Dal ' + x.since + ' · ' + x.user }), h('small', { text: x.health === 'quiet' ? 'Non riceve più: apri l\'app su quel telefono' : (x.seen ? 'Ultima ricevuta ' + x.seen : '') })), x.id === mine ? null : btn('Togli', function (b) { act(b, post('app/device', { 'do': 'remove', id: x.id })); })); })) : null,
					h('div', { cls: 'acts' }, h('a', { cls: 'btn', href: C.admin + 'cvm-dashboard', target: '_blank', rel: 'noopener', text: 'Apri il gestionale completo' }), h('a', { cls: 'btn plain', href: C.logout, text: 'Esci' })), h('p', { cls: 'empty', text: 'Versione ' + C.version })];
			});
		});
	}

	/* ---------- Altro ---------- */
	function item(to, ic, title, sub, n) {
		return h('a', { cls: 'row', href: to }, icon(ic, 'lead'), h('div', {}, h('strong', { text: title }), sub ? h('small', { text: sub }) : null), n ? h('span', { cls: 'tag me', text: String(n) }) : null, icon('next', 'go'));
	}
	function many(n, one, more, none) { return n ? (n === 1 ? one : n + ' ' + more) : none; }
	function more() {
		return get('app/more').then(function (d) {
			frame('Altro', 'altro');
			var ext = function (page, title) { return h('a', { cls: 'row', href: C.admin + page, target: '_blank', rel: 'noopener' }, icon('web', 'lead'), h('div', {}, h('strong', { text: title }))); };
			var own = function (t) { return home(t) !== 'altro'; };
			return [list([
				own('calendario') ? null : item('#/calendario', 'calendario', 'Calendario', ''),
				own('messaggi') ? null : item('#/messaggi', 'messaggi', 'Messaggi', ''),
				own('ospiti') ? null : item('#/ospiti', 'ospiti', 'Ospiti', 'Check-in, schedine, documenti'),
				own('statistiche') ? null : item('#/statistiche', 'statistiche', 'Statistiche', d.month),
				d.prices === null || own('prezzi') ? null : item('#/prezzi', 'prezzi', 'Prezzi', d.prices ? many(d.prices, 'Una notte aspetta il tuo sì', 'notti aspettano il tuo sì', '') : (d.soon ? many(d.soon, 'Una notte da aggiornare: lo faccio da solo', 'notti da aggiornare: lo faccio da solo', '') : (d.pmode === 'auto' ? 'Cambiano da soli' : 'Niente da approvare'))),
				d.cleaning && !own('pulizie') ? item('#/pulizie', 'pulizie', 'Pulizie', '') : null,
				d.reviews === null ? null : item('#/recensioni', 'recensioni', 'Recensioni', many(d.reviews, 'Una recensione', 'recensioni', 'Ancora nessuna')),
				d.articles === null ? null : item('#/articoli', 'articoli', 'Articoli da approvare', d.articles ? '' : 'Nessuna bozza', d.articles),
				d.site === null ? null : item('#/sito', 'sito', 'Controllo sito', d.site ? '' : 'Niente di urgente', d.site)
			].filter(Boolean)), h('h2', { text: 'Impostazioni dell\'app' }), list([item('#/vista', 'vista', 'Che cosa vedere', 'Pulsanti in basso e sezioni'), item('#/impostazioni', 'impostazioni', 'Notifiche', 'Quali ricevere, prova, telefoni')]),
				h('h2', { text: 'Sul gestionale completo' }), list([ext('cvm-calendar', 'Calendario e prenotazioni'), ext('cvm-direct', 'Prenotazione diretta e codici sconto'), ext('cvm-guests', 'Ospiti, email e offerte'), ext('cvm-checkin', 'Adempimenti')]), h('div', { cls: 'acts' }, h('a', { cls: 'btn plain', href: C.logout, text: 'Esci' })), h('p', { cls: 'empty', text: 'Versione ' + C.version })];
		});
	}
	/* ---------- Che cosa vedere ---------- */
	function look() {
		return post('app/view').then(function (d) {
			frame('Che cosa vedere', 'altro', '#/altro');
			var order = d.order.slice(), send = function (k, v) { var o = {}; o[k] = v; return post('app/view', o).then(function (r) { C.tabs = r.order; dock(); toast('Salvato.'); draw(); }).catch(function (e) { toast(e.message, true); draw(); }); };
			var group = function (k, all, note) { return [h('h2', { text: note }), list(all.map(function (x) {
				var i = h('input', { type: 'checkbox', value: x.id }); i.checked = x.on;
				i.addEventListener('change', function () { send(k, all.map(function (y) { return y.id === x.id ? (i.checked ? y.id : '') : (y.on ? y.id : ''); }).filter(Boolean)); });
				return h('label', { cls: 'check' }, i, h('span', { text: x.label }));
			}))]; };
			return [h('h2', { text: 'Pulsanti in basso' }), h('p', { cls: 'why3', text: 'Oggi e Altro ci sono sempre. Scegline tre: gli altri restano in Altro.' }), list(d.tabs.map(function (x) {
				var at = order.indexOf(x.id), i = h('input', { type: 'checkbox', value: x.id }); i.checked = at > -1;
				i.addEventListener('change', function () {
					if (i.checked && order.length >= 3) { i.checked = false; toast('Sono già tre: togline prima uno.', true); return; }
					send('tabs', i.checked ? order.concat(x.id) : order.filter(function (y) { return y !== x.id; }));
				});
				return h('label', { cls: 'check' }, icon(x.id, 'lead'), h('span', { text: x.label }), at > 0 ? h('button', { type: 'button', cls: 'mini', 'aria-label': 'Sposta prima: ' + x.label, on: { click: function (e) { e.preventDefault(); var o = order.slice(); o.splice(at, 1); o.splice(at - 1, 0, x.id); send('tabs', o); } } }, String(at + 1), icon('back')) : (at === 0 ? h('span', { cls: 'mini', text: '1' }) : null), i);
			}))].concat(group('home', d.home, 'Nella schermata Oggi'), group('guest', d.guest, 'Nella scheda dell\'ospite'));
		});
	}
	/* ---------- Avvisi ---------- */
	function notices() {
		return get('app/notices').then(function (d) {
			news = 0; frame('Avvisi', '', '#/oggi');
			return [nag(!!d.mine, d.health === 'quiet'), d.list.length ? list(d.list.map(function (n) {
				return h('a', { cls: 'row' + (n['new'] ? ' is-new' : ''), href: '#' + (n.to || '/oggi') }, h('div', {}, h('strong', { text: n.title }), h('small', { cls: 'pre2', text: n.body }), h('small', { text: n.at + (n.got ? ' · ricevuta dal telefono' : (n.sent ? ' · spedita' : ' · non spedita')) })), icon('next', 'go'));
			})) : h('p', { cls: 'empty', text: 'Ancora nessun avviso. Qui resta tutto quello che ti mando, anche se il telefono era spento.' }), h('div', { cls: 'acts' }, h('a', { cls: 'btn', href: '#/impostazioni', text: 'Impostazioni delle notifiche' }))];
		});
	}
	var year = '', cut = 'gross';
	function svg(tag, a) { var e = document.createElementNS('http://www.w3.org/2000/svg', tag); Object.keys(a).forEach(function (k) { e.setAttribute(k, a[k]); }); return e; }
	/* Torta: ogni fetta è un arco di cerchio, con un filo di spazio tra una e l'altra. */
	function pie(rows, key, mid, sub) {
		var sum = rows.reduce(function (a, r) { return a + r[key]; }, 0) || 1, R = 70, L = 2 * Math.PI * R, at = 0, s = svg('svg', { viewBox: '0 0 200 200', role: 'img', 'aria-label': rows.map(function (r) { return r.label + ' ' + Math.round(100 * r[key] / sum) + '%'; }).join(', ') });
		rows.forEach(function (r) {
			var part = L * r[key] / sum, gap = rows.filter(function (x) { return x[key] > 0; }).length > 1 ? 2 : 0;
			if (r[key] > 0) { s.appendChild(svg('circle', { cx: 100, cy: 100, r: R, fill: 'none', stroke: r.color, 'stroke-width': 42, 'stroke-dasharray': Math.max(.5, part - gap) + ' ' + L, 'stroke-dashoffset': -at, transform: 'rotate(-90 100 100)' })); }
			at += part;
		});
		return h('div', { cls: 'pie' }, s, h('div', {}, h('strong', { text: mid }), h('small', { text: sub })));
	}
	function stats() {
		return get('app/stats' + (year ? '?year=' + year : '')).then(function (d) {
			year = d.year; frame('Statistiche', home('statistiche'), up('statistiche'));
			var pick = h('select', { 'aria-label': 'Anno' }, d.years.map(function (y) { return h('option', { value: String(y), text: String(y) }); }), h('option', { value: 'tutto', text: 'Tutti gli anni' }));
			pick.value = d.year; pick.addEventListener('change', function () { year = pick.value; draw(true); });
			if (!d.n) { return [h('label', { cls: 'f' }, pick), h('p', { cls: 'empty', text: 'Nessuna prenotazione in questo periodo.' })]; }
			var MODES = { gross: ['Incassato', d.gross, 'incassato'], net: ['Ti resta', d.net, 'ti resta'], n: ['Prenotazioni', String(d.n), 'prenotazioni'], nights: ['Notti', String(d.nights), 'notti'] };
			var top = Math.max.apply(null, d.cols.map(function (r) { return r.gross; }).concat([1])), sum = d.by.reduce(function (a, r) { return a + r[cut]; }, 0) || 1;
			var tile = function (l, v, n) { return h('div', {}, h('small', { text: l }), h('strong', { text: v }), n ? h('small', { text: n }) : null); };
			var share = function (x, yes, no) { return x ? h('div', { cls: 'box' }, h('div', { cls: 'split' }, h('i', { cls: 'y' }), h('i')), h('p', { text: yes + ': ' + x.yes + ' su ' + x.all + (no ? '. ' + no + ': ' + (x.all - x.yes) : '') })) : null; };
			var gen = share(d.genius, 'Con sconto Genius'), ref = share(d.refund, 'Cancellazione gratuita', 'Non rimborsabile');
			[[gen, d.genius], [ref, d.refund]].forEach(function (x) { if (x[0]) { x[0].querySelector('.y').style.width = 100 * x[1].yes / x[1].all + '%'; } });
			return [h('label', { cls: 'f' }, pick),
				h('div', { cls: 'box' }, h('div', { cls: 'hero' }, h('small', { text: 'Incassato dagli ospiti' }), h('strong', { text: d.gross }), d.up !== null ? h('small', { cls: d.up >= 0 ? 'up' : 'down', text: (d.up >= 0 ? '▲ +' : '▼ −') + Math.abs(d.up) + '% sul ' + d.before }) : null, d.next ? h('small', { text: 'di cui ' + d.next.gross + ' da ' + d.next.n + (d.next.n === 1 ? ' arrivo futuro' : ' arrivi futuri') }) : null),
					h('div', { cls: 'tiles' }, tile('Commissioni', d.commission), tile('Ti resta', d.net, d.cost ? 'tolte pulizie per ' + d.cost : ''), tile('Prenotazioni', String(d.n), d.cancelled ? d.cancelled + ' cancellate' : ''), tile('Notti', String(d.nights), 'media ' + d.stay), tile('A notte', d.adr), tile('Ospiti', String(d.guests)), tile('Tassa di soggiorno', d.tax), tile('Pulizie pagate', d.cleaning))),
				h('h2', { text: 'Da dove arrivano' }),
				h('div', { cls: 'box' }, h('div', { cls: 'seg', role: 'group', 'aria-label': 'Che cosa mostra la torta' }, Object.keys(MODES).map(function (k) { return h('button', { type: 'button', 'aria-pressed': k === cut ? 'true' : 'false', text: MODES[k][0], on: { click: function () { cut = k; draw(true); } } }); })),
					pie(d.by, cut, MODES[cut][1], MODES[cut][2]),
					h('div', { cls: 'keys' }, d.by.map(function (r) { return h('div', {}, h('i', { c: r.color }), h('span', { text: r.label }), h('b', { text: cut === 'gross' ? r.gross_label : (cut === 'net' ? r.net_label : String(r[cut])) }), h('small', { text: Math.round(100 * r[cut] / sum) + '%' })); }))),
				h('h2', { text: d.year === 'tutto' ? 'Anno per anno' : 'Mese per mese' }),
				h('div', { cls: 'list bars' }, d.cols.map(function (r) { var b = h('i'); b.style.width = Math.round(100 * r.gross / top) + '%'; return h('div', { cls: 'row' + (r.now ? ' now' : '') }, h('div', {}, h('strong', { text: r.label }), h('small', { text: r.n ? r.n + (r.n === 1 ? ' prenotazione' : ' prenotazioni') + (r.pct !== null ? ', casa piena al ' + r.pct + '%' : '') : 'Nessun arrivo' }), h('span', { cls: 'bar' }, b)), h('b', { text: r.text })); })),
				gen || ref ? h('h2', { text: 'Booking' }) : null, gen, ref,
				h('p', { cls: 'empty', text: 'Ogni prenotazione conta nel mese di arrivo. Le cancellate non entrano negli importi.' }), h('div', { cls: 'acts' }, h('a', { cls: 'btn', href: d.web, target: '_blank', rel: 'noopener', text: 'Tutto il dettaglio sul sito' }))];
		});
	}
	/* Da soli o con il tuo sì: si decide qui. */
	function priceMode(d) {
		var OPT = [['suggest', 'Chiedimi prima', 'Calcolo i prezzi, ma cambiano solo quando li approvi.'], ['auto', 'Cambiali da solo', 'Ogni notte e dopo ogni prenotazione, senza chiedere.'], ['off', 'Prezzi fermi', 'Nessun calcolo: li decidi tu dal calendario.']];
		var ask1 = h('select', { 'aria-label': 'Quando chiedere comunque' }, h('option', { value: '0', text: 'Mai, fai sempre da solo' }), [5, 10, 15, 20].map(function (n) { return h('option', { value: String(n), text: 'Se cambia più del ' + n + '%' }); }));
		if (d.ask && ![].some.call(ask1.options, function (o) { return Number(o.value) === d.ask; })) { ask1.appendChild(h('option', { value: String(d.ask), text: 'Se cambia più del ' + d.ask + '%' })); }
		ask1.value = String(d.ask);
		var save = function (b, m) { act(b, post('app/mode', { mode: m, ask: Number(ask1.value) })); };
		ask1.addEventListener('change', function () { save(ask1, 'auto'); });
		return h('div', { cls: 'box' }, h('h3', { text: 'Come cambiano i prezzi' }), h('div', { cls: 'opts', role: 'radiogroup', 'aria-label': 'Come cambiano i prezzi' }, OPT.map(function (o) {
			return h('button', { type: 'button', role: 'radio', 'aria-checked': d.mode === o[0] ? 'true' : 'false', on: { click: function (e) {
				var b = e.currentTarget; if (d.mode === o[0]) { return; }
				if (o[0] === 'auto') { ask('I prezzi cambieranno da soli sul sito e sui portali. Mai sotto ' + d.min + (d.step ? ' e al massimo del ' + d.step + '% per volta' : '') + '. Le notti con un prezzo messo da te non si toccano.', 'Va bene, fai da solo', function () { save(b, 'auto'); }); } else { save(b, o[0]); }
			} } }, h('strong', { text: o[1] }), h('small', { text: o[2] }));
		})), d.mode === 'auto' ? h('label', { cls: 'f gap' }, 'Chiedimi comunque', ask1) : null);
	}
	function prices() {
		return get('app/prices').then(function (d) {
			frame('Prezzi', home('prezzi'), up('prezzi'));
			var how = priceMode(d);
			if (!d.days.length) { return [how, h('p', { cls: 'empty', text: d.mode === 'off' ? 'I prezzi dinamici sono spenti: li decidi tu dal calendario.' : (d.soon ? many(d.soon, 'Una notte ha', 'notti hanno', '') + ' un prezzo consigliato diverso da quello di adesso: lo aggiorno da solo entro un\'ora, non serve il tuo sì.' : 'Nessuna proposta in attesa: i prezzi sono già quelli consigliati.') }), h('div', { cls: 'acts' }, h('a', { cls: 'btn', href: '#/calendario', text: 'Cambia un prezzo a mano' }))]; }
			var out = [how, h('h2', { text: many(d.days.length, 'Una notte da approvare', 'notti da approvare', '') }), h('p', { cls: 'note', text: 'I prezzi che approvi vanno subito sul sito e sui portali.' })], by = {}, order = [];
			d.days.forEach(function (x) { if (!by[x.month]) { by[x.month] = []; order.push(x.month); } by[x.month].push(x); });
			order.forEach(function (m, i) {
				var days = by[m], boxes = [], b = h('details', { cls: 'fold', open: i === 0 }, h('summary', {}, h('strong', { text: m }), h('span', { cls: 'tag', text: String(days.length) })));
				b.appendChild(h('div', { cls: 'list' }, days.map(function (x) {
					var c = h('input', { type: 'checkbox', value: x.day }); c.checked = true; boxes.push(c);
					return h('label', { cls: 'check price' }, c, h('span', {}, x.label, x.min !== x.min_now ? h('small', { text: 'minimo ' + x.min + (x.min === 1 ? ' notte' : ' notti') }) : null), x.now ? h('small', { text: x.now + ' →' }) : null, h('b', { cls: x.up > 0 ? 'up' : (x.up < 0 ? 'down' : ''), text: x.price }));
				})));
				b.appendChild(h('div', { cls: 'acts' }, btn('Applica le notti scelte', function () {
					var pick = boxes.filter(function (c) { return c.checked; }).map(function (c) { return c.value; });
					if (!pick.length) { toast('Scegli almeno una notte.', true); return; }
					ask('Cambiare il prezzo di ' + (pick.length === 1 ? 'una notte' : pick.length + ' notti') + ' sul sito e sui portali?', 'Applica', function (x) { act(x, post('pricing/apply', { dates: pick })); });
				}, 'main wide')));
				out.push(b);
			});
			return out;
		});
	}
	function articles() {
		return get('app/articles').then(function (d) {
			frame('Articoli da approvare', 'altro', '#/altro');
			return [d.drafts.length ? list(d.drafts.map(function (a) { return h('a', { cls: 'row', href: '#/articoli/' + a.id }, h('div', {}, h('strong', { text: a.title }), h('small', { text: a.at + ' · ' + a.words + ' parole' })), icon('next', 'go')); })) : h('p', { cls: 'empty', text: 'Nessuna bozza da leggere.' })];
		});
	}
	function article(id) {
		return get('app/article/' + id).then(function (d) {
			frame('Bozza', 'altro', '#/articoli');
			var send = function (what) { return function (x) { act(x, post('articles', { 'do': what, id: String(id) }), function () { location.hash = '#/articoli'; }); }; };
			return [h('article', { cls: 'box read' }, d.image ? h('img', { src: d.image, alt: '' }) : null, h('h3', { text: d.title }), d.body.map(function (x) { return h({ h2: 'h4', h3: 'h4', h4: 'h4', figcaption: 'small' }[x[0]] || 'p', { text: (x[0] === 'li' ? '• ' : '') + x[1] }); })),
				h('div', { cls: 'acts' }, btn('Scarta', function () { ask('Spostare questa bozza nel cestino?', 'Scarta', send('discard')); }), h('a', { cls: 'btn', href: d.edit, target: '_blank', rel: 'noopener', text: 'Modifica' }), btn('Pubblica', function () { ask('Pubblicare questo articolo sul sito?', 'Pubblica', send('publish')); }, 'main'))];
		});
	}
	function reviews() {
		return get('app/reviews').then(function (d) {
			frame('Recensioni', 'altro', '#/altro');
			return d.reviews.length ? d.reviews.map(function (r) {
				return h('div', { cls: 'box rev' }, h('div', { cls: 'head' }, h('div', {}, h('strong', { text: r.who }), h('small', { text: [r.channel, r.at].filter(Boolean).join(' · ') })), r.score ? h('span', { cls: 'tag ' + (r.low ? 'warn' : 'ok'), text: r.score }) : null), r.title ? h('p', {}, h('strong', { text: r.title })) : null, r.good ? h('p', { text: r.good }) : null, r.bad ? h('p', { cls: 'note warn', text: r.bad }) : null);
			}) : [h('p', { cls: 'empty', text: 'Ancora nessuna recensione.' })];
		});
	}
	function site() {
		return get('app/site').then(function (d) {
			frame('Controllo sito', 'altro', '#/altro');
			var card = function (x, cls) { return h('div', { cls: 'box' }, h('p', {}, h('span', { cls: 'tag ' + cls, text: cls === 'warn' ? 'Avviso' : 'Da sistemare' })), h('h3', { text: x.title }), x.text ? h('p', { cls: 'pre', text: x.text }) : null); };
			return [h('p', { cls: 'note' + (d.bad.length ? ' bad' : ''), text: many(d.bad.length, 'Una cosa da sistemare', 'cose da sistemare', 'Niente di urgente') + '. ' + d.ok + ' controlli a posto' + (d.at ? ', ultimo il ' + d.at : '') + '.' }),
				h('div', { cls: 'acts' }, btn('Controlla adesso', function (b) {
					var s = d.steps.slice(), n = s.length; b.disabled = true;
					(function next() { if (!s.length) { draw(); return; } b.textContent = 'Controllo ' + (n - s.length + 1) + ' di ' + n + '…'; post('audit', { 'do': s.shift() }).catch(function () {}).then(next); }());
				}))].concat(d.bad.map(function (x) { return card(x, 'me'); }), d.warn.map(function (x) { return card(x, 'warn'); }));
		});
	}

	/* ---------- Percorsi ---------- */
	var shown = '';
	function draw(keep) {
		var p = (location.hash.replace(/^#\/?/, '') || (CLEANER ? 'pulizie' : 'oggi')).split('/'), me = ++turn, id = (p[0] === 'messaggi' ? /^m?\d+$/ : /^\d+$/).test(p[1] || '') ? p[1] : '', key = p.join('/');
		var page = CLEANER ? ({ mese: cleanMonth, impostazioni: settings }[p[0]] || cleaning) : { pulizie: cleaning, altro: more, incassi: stats, statistiche: stats, vista: look, avvisi: notices, prezzi: prices, articoli: id ? article : articles, recensioni: reviews, sito: site, passati: past, oggi: today, messaggi: id ? thread : threads, chat: id ? chat : threads, ospiti: id ? guest : guests, prenotazione: id ? guest : guests, calendario: calendar, impostazioni: settings }[p[0]] || today;
		if (key !== shown) { if (keep !== true) { fill(h('p', { cls: 'wait', text: 'Un attimo…' })); } scrollTo(0, 0); }
		return page(id).then(function (nodes) {
			if (me !== turn) { return; }
			var first = key !== shown;
			shown = key; dirty = false; fill(nodes);
			if ((p[0] === 'messaggi' || p[0] === 'chat') && id && first) { var box = view.querySelector('.draft') || view.querySelector('.msg:last-child'); if (box) { box.scrollIntoView({ block: 'center' }); } }
		}).catch(function (e) {
			if (me !== turn) { return; }
			frame(C.name, p[0], id ? '#/' + (p[0] === 'chat' ? 'messaggi' : p[0]) : '');
			fill(h('div', { cls: 'note bad' }, h('p', { text: e.message }), btn('Riprova', function () { draw(); })));
		});
	}
	window.addEventListener('hashchange', function () { if (sheet.open) { sheet.close(); } draw(); });
	// Tornando sull'app si rinfresca, ma mai mentre stai scrivendo.
	function refresh() { if (document.visibilityState === 'visible' && !dirty && !sheet.open && !(document.activeElement && /INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName))) { draw(); } }
	document.addEventListener('visibilitychange', refresh);
	setInterval(refresh, 120000);
	setInterval(function () { if (/^#\/messaggi\/\d+$/.test(location.hash)) { refresh(); } }, 25000); // Con la conversazione aperta le risposte compaiono presto.
	if ('serviceWorker' in navigator) {
		navigator.serviceWorker.addEventListener('message', function (e) { if (e.data && e.data.go) { location.hash = '#' + e.data.go; } else if (e.data && e.data.refresh) { refresh(); } });
	}
	frame(C.name, CLEANER ? 'pulizie' : 'oggi');
	setup().then(draw).then(sync);
}());
