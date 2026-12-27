/* Casa Volterra — app per il telefono. Gli stessi comandi dell'area admin, in schermate piccole. */
(function () {
	'use strict';
	var C = JSON.parse(document.body.getAttribute('data-cvm'));
	var $ = function (id) { return document.getElementById(id); };
	var view = $('view'), sheet = $('sheet'), turn = 0, count = 0, dirty = false, reg = null;

	/* ---------- Mattoni ---------- */
	var ICONS = {
		oggi: 'M4 11l8-7 8 7v9h-5v-6H9v6H4z', messaggi: 'M4 5h16v11H9l-5 4z', ospiti: 'M12 12a4 4 0 100-8 4 4 0 000 8zM4 21c0-4 4-6 8-6s8 2 8 6',
		calendario: 'M4 6h16v14H4zM4 10h16M8 3v4M16 3v4', back: 'M15 5l-7 7 7 7', next: 'M9 5l7 7-7 7', pulizie: 'M12 3v8M8 11h8l1 10H7zM10.5 21v-5M13.5 21v-5', mese: 'M4 6h16v14H4zM4 10h16M8 3v4M16 3v4', impostazioni: 'M6 17V11a6 6 0 0112 0v6l2 2H4zM10 21h4', altro: 'M5 12h.01M12 12h.01M19 12h.01', soldi: 'M5 20V11M11 20V4M17 20v-7M3 20h18', prezzi: 'M18 7a7 7 0 100 10M4 10.5h9M4 13.500h9', articoli: 'M5 4h14v16H5zM8 8h8M8 12h8M8 16h5', recensioni: 'M12 4l2.500 5.200 5.500.8-4 4 1 5.700-5-2.700-5 2.700 1-5.700-4-4 5.500-.8z', sito: 'M12 3 5 6v5c0 5 3 8 7 10 4-2 7-5 7-10V6zM9 12l2 2 4-4', web: 'M14 4h6v6M20 4l-9 9M18 14v6H4V6h6', gear: 'M4 7h10M18 7h2M4 17h2M10 17h10M16 4.5v5M8 14.5v5'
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
	var TABS = CLEANER ? [['pulizie', 'Pulizie'], ['mese', 'Calendario'], ['impostazioni', 'Notifiche']] : [['oggi', 'Oggi'], ['messaggi', 'Messaggi'], ['ospiti', 'Ospiti'], ['calendario', 'Calendario'], ['altro', 'Altro']];
	function badge(n) {
		if (typeof n === 'number') { count = n; }
		if (navigator.setAppBadge) { (count ? navigator.setAppBadge(count) : navigator.clearAppBadge()).catch(function () {}); }
	}
	function frame(title, tab, back) {
		var bar = $('bar'), tabs = $('tabs');
		bar.textContent = '';
		if (back) { bar.appendChild(h('button', { type: 'button', 'aria-label': 'Indietro', on: { click: function () { location.hash = back; } } }, icon('back'))); }
		bar.appendChild(h('h1', { text: title }));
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
	function person(b, to) {
		return h('a', { cls: 'row', href: to || '#/ospiti/' + b.id }, h('span', { cls: 'ch', c: b.color }), h('div', {}, h('strong', { text: b.name }), h('small', { text: b.when + ' · ' + b.dates }), h('small', { text: b.channel + (b.people ? ' · ' + b.people + (b.people === 1 ? ' persona' : ' persone') : '') })), b.step ? h('span', { cls: 'tag ' + (STEP[b.step] || ''), text: b.step_label }) : null);
	}
	function list(items) { return h('div', { cls: 'list' }, items); }

	/* ---------- Oggi ---------- */
	function today() {
		return get('app/home').then(function (d) {
			badge(d.count); frame(d.date, 'oggi');
			return [
				!d.live ? h('p', { cls: 'note', text: 'Prenotazioni e prezzi sono già collegati ai portali. Messaggi automatici e invii a Polizia e Comune partono dalla messa in servizio.' }) : null,
				nag(d.push, 'Le notifiche su questo telefono sono spente.'),
				d.todo.length ? h('h2', { text: 'Da fare' }) : null,
				d.todo.length ? list(d.todo.map(function (t) { return h('a', { cls: 'row', href: t.to || t.link, target: t.to ? null : '_blank', rel: t.to ? null : 'noopener' }, h('div', {}, h('strong', { text: t.text }), t.sub ? h('small', { text: t.sub }) : null), icon('next', 'go')); })) : null,
				(d.clean || []).length ? h('h2', { text: 'Pulizie' }) : null,
				(d.clean || []).length ? list(d.clean.map(function (j) { return h('a', { cls: 'row', href: '#/pulizie' }, h('div', {}, h('strong', { text: j.label }), h('small', { text: cleanWhen(j) })), j.status === 'done' ? h('span', { cls: 'tag ok', text: 'Fatta' }) : (j.issue ? h('span', { cls: 'tag warn', text: 'Problema' }) : icon('next', 'go'))); })) : null,
				h('h2', { text: 'In casa e di passaggio' }),
				d.today.length ? list(d.today.map(function (b) { return person(b); })) : h('p', { cls: 'empty', text: 'Oggi la casa è libera.' }),
				d.next.length ? h('h2', { text: 'Prossimi arrivi' }) : null,
				d.next.length ? list(d.next.map(function (b) { return person(b); })) : null
			];
		});
	}

	/* ---------- Messaggi ---------- */
	function threads() {
		return get('app/threads').then(function (d) {
			frame('Messaggi', 'messaggi');
			var chats = (d.chats || []).length ? [h('h2', { text: 'Chat nella guida' }), list(d.chats.map(function (t) {
				return h('a', { cls: 'row', href: '#/chat/' + t.id }, h('span', { cls: 'ch', c: t.color }), h('div', {}, h('strong', { text: t.name }), h('small', { cls: 'one', text: t.last }), h('small', { text: t.dates + ' · ' + t.at })), icon('next', 'go'));
			}))] : [];
			if (!d.threads.length) { return [h('p', { cls: 'empty', text: d.off ? 'Il modulo Messaggi è spento.' : 'Nessun messaggio. Quelli di Airbnb, Booking.com e Vrbo e le email compaiono qui appena qualcuno scrive.' }), d.off ? null : h('div', { cls: 'acts' }, btn('Controlla ora', function (b) { act(b, post('messages/pull')); }))].concat(chats); }
			return [list(d.threads.map(function (t) {
				return h('a', { cls: 'row' + (t.unread ? ' is-new' : ''), href: '#/messaggi/' + t.id }, h('span', { cls: 'ch', c: t.color }), h('div', {}, h('strong', { text: t.name }), h('small', { cls: 'one', text: t.last }), h('small', { text: t.dates + (t.at ? ' · ' + t.at : '') })), t.draft ? h('span', { cls: 'tag me', text: 'Bozza' }) : (t.unread ? h('span', { cls: 'tag warn', text: 'Nuovo' }) : null));
			})), h('div', { cls: 'acts' }, btn('Controlla ora', function (b) { act(b, post('messages/pull')); }))].concat(chats);
		});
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
			if (!d.route) { out.push(h('p', { cls: 'note', text: 'Da qui non si può scrivere a questo ospite: non arriva da un portale collegato e manca l\'email.' })); return out; }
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
			frame('Ospiti', 'ospiti');
			var old = h('div', { cls: 'acts' }, h('a', { cls: 'btn', href: '#/passati', text: 'Ospiti passati' }));
			if (!d.guests.length) { return [h('p', { cls: 'empty', text: 'Nessun arrivo in programma.' }), old]; }
			var me = d.guests.filter(function (b) { return b.step === 'review' || b.step === 'send'; }), rest = d.guests.filter(function (b) { return me.indexOf(b) < 0; });
			return [me.length ? h('h2', { text: 'Tocca a te' }) : null, me.length ? list(me.map(function (b) { return person(b); })) : null, rest.length && me.length ? h('h2', { text: 'Gli altri' }) : null, rest.length ? list(rest.map(function (b) { return person(b); })) : null, old];
		});
	}
	function guest(id) {
		return get('app/guest/' + id).then(function (d) {
			var b = d.booking, c = d.checkin, out = [], doIt = function (what) { return function (x) { act(x, post('checkin', { booking: Number(id), 'do': what })); }; };
			frame(b.name, 'ospiti', '#/ospiti');
			if (b.status === 'cancelled') { out.push(h('p', { cls: 'note bad', text: 'Prenotazione cancellata.' })); }
			if (c && c.submitted && c.review && !c.identified && c.needs_me) { out.push(photos(d, id, doIt)); }
			var rows = [['Soggiorno', b.dates], ['', b.when + ', ' + b.nights + (b.nights === 1 ? ' notte' : ' notti')], ['Persone', String(b.people)], ['Portale', b.channel], ['Totale', b.total], ['Orario di arrivo', b.arrival_time], ['Note dell\'ospite', b.notes], ['Le tue note', b.mine]], dl = h('dl');
			rows.forEach(function (r) { if (r[1]) { dl.appendChild(h('dt', { text: r[0] })); dl.appendChild(h('dd', { text: r[1] })); } });
			if (b.phone) { dl.appendChild(h('dt', { text: 'Telefono' })); dl.appendChild(h('dd', {}, h('a', { href: 'tel:' + b.phone.replace(/[^\d+]/g, ''), text: b.phone }))); }
			out.push(h('div', { cls: 'box' }, dl));
			if (d.write || d.chat) { out.push(h('div', { cls: 'acts' }, d.write ? h('a', { cls: 'btn', href: '#/messaggi/' + id, text: 'Messaggi' }) : null, d.chat ? h('a', { cls: 'btn', href: '#/chat/' + id, text: 'Chat nella guida' }) : null)); }
			if (c) {
				var li = function (ok, t) { return h('li', { cls: ok ? 'y' : '', text: t }); };
				out.push(h('h2', { text: 'Check-in online' }), h('div', { cls: 'box' }, h('ul', { cls: 'steps' }, li(c.submitted, c.submitted ? 'Dati delle persone ricevuti' : 'Dati delle persone: mancano'), li(c.submitted && !c.left, c.left ? 'Tassa da pagare: ' + c.left : (c.paid ? 'Tassa pagata: ' + c.paid : 'Tassa di soggiorno')), li(c.docs, c.docs ? 'Foto del documento ricevute' : 'Foto del documento: mancano'), c.needs_me ? li(c.identified, c.identified ? 'Accettato da te' : 'Da accettare') : null, li(!!c.info_at, c.info_at ? 'Informazioni inviate il ' + c.info_at : 'Informazioni non ancora inviate'))));
				var a = [];
				if (!c.review && d.live) { a.push(btn('Manda promemoria', function (x) { ask('Mandare all\'ospite il promemoria con il link del check-in?', 'Manda', function () { doIt('remind')(x); }); })); }
				if (c.ready) { a.push(btn(c.info_at ? 'Rimanda le informazioni' : 'Manda le informazioni', function (x) { ask('Mandare all\'ospite la guida con tutte le informazioni?', 'Manda', function () { doIt('info')(x); }); }, c.info_at ? '' : 'main')); }
				if (d.live) { a.push(btn('Copia link del check-in', function () { navigator.clipboard.writeText(c.link).then(function () { toast('Link copiato.'); }, function () { toast('Non riesco a copiare.', true); }); })); }
				a.push(h('a', { cls: 'btn', href: c.web, target: '_blank', rel: 'noopener', text: 'Scheda completa sul sito' }));
				out.push(h('div', { cls: 'acts' }, a));
				if (c.submitted && !(c.review && !c.identified && c.needs_me) && !c.open && c.vault) { out.push(unlock('Per vedere persone e documenti serve il codice.')); }
				if (c.people.length) { out.push(h('h2', { text: 'Persone' }), people(c)); }
			}
			return out;
		});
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
			frame('Calendario', 'calendario');
			var by = {}, grid = h('div', { cls: 'cal' }), x = from, lead = (new Date(from + 'T00:00:00Z').getUTCDay() + 6) % 7, i;
			d.bookings.forEach(function (b) { if (b.status !== 'cancelled') { for (var k = b.arrival < from ? from : b.arrival; k < b.departure && k < to; k = plus(k, 1)) { by[k] = b; } } });
			['L', 'M', 'M', 'G', 'V', 'S', 'D'].forEach(function (w) { grid.appendChild(h('span', { cls: 'd', text: w })); });
			for (i = 0; i < lead; i++) { grid.appendChild(h('i')); }
			for (; x < to; x = plus(x, 1)) { grid.appendChild(cell(x, by[x], d, from)); }
			while ((grid.childNodes.length) % 7) { grid.appendChild(h('i')); }
			var move = function (n) { return function () { var z = new Date(Date.UTC(month[0], month[1] + n, 1)); month = [z.getUTCFullYear(), z.getUTCMonth()]; draw(true); }; };
			var ev = (d.events || []).filter(function (e) { return e.start_date < to && e.end_date >= from; });
			return [h('div', { cls: 'month' }, h('button', { type: 'button', 'aria-label': 'Mese prima', on: { click: move(-1) } }, icon('back')), h('strong', { text: MONTHS[month[1]] + ' ' + month[0] }), h('button', { type: 'button', 'aria-label': 'Mese dopo', on: { click: move(1) } }, icon('next'))), grid,
				d.sync && d.sync.simulation ? h('p', { cls: 'empty', text: 'Beds24 è in simulazione: blocchi e prezzi non arrivano ai portali.' }) : null,
				ev.length ? h('h2', { text: 'Eventi' }) : null, ev.length ? list(ev.map(function (e) { return h('div', { cls: 'row' }, h('div', {}, h('strong', { text: e.name }), h('small', { text: short(e.start_date) + (e.end_date !== e.start_date ? ' → ' + short(e.end_date) : '') }))); })) : null];
		});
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
			frame('Pulizie', CLEANER ? 'pulizie' : 'altro', CLEANER ? '' : '#/altro');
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
	function setup() {
		if (!('serviceWorker' in navigator)) { return Promise.resolve(); }
		return navigator.serviceWorker.register(C.sw, { scope: C.scope }).then(function (r) {
			reg = { r: r, on: false, sub: null };
			return r.pushManager ? r.pushManager.getSubscription().then(function (s) { reg.on = !!s; reg.sub = s; }) : null;
		}).catch(function () { reg = null; });
	}
	/* iPhone ogni tanto cambia l'iscrizione da solo: la si riallinea in silenzio, senza richiedere niente. */
	function sync() {
		if (!reg || !reg.r.pushManager || !('Notification' in window) || memo('cvm_push_off')) { return Promise.resolve(); }
		if (!reg.sub && Notification.permission !== 'granted') { return Promise.resolve(); }
		return post('app/device', { 'do': 'key' }).then(function (d) {
			return ready(reg.r).then(function () { return reg.r.pushManager.getSubscription(); }).then(function (s) { return s || reg.r.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: bytes(d.key) }); }).then(function (s) {
				reg.sub = s; reg.on = true;
				return hash(s.endpoint).then(function (id) { return id === d.mine ? null : post('app/device', { 'do': 'add', sub: s.toJSON(), label: model() }); });
			});
		}).catch(function () {});
	}
	/* L'invito compare solo se il sito non conosce questo telefono, e "Non ora" vale un mese. */
	function nag(known, text) {
		if (known || (reg && reg.on) || memo('cvm_push_off') || Number(memo('cvm_push_later') || 0) > Date.now()) { return null; }
		return h('div', { cls: 'note warn' }, h('p', { text: text }), h('div', { cls: 'acts' }, h('a', { cls: 'btn', href: '#/impostazioni', text: 'Attivale' }), btn('Non ora', function () { memo('cvm_push_later', String(Date.now() + 30 * 864e5)); draw(); }, 'plain')));
	}
	function hash(url) {
		return crypto.subtle.digest('SHA-256', new TextEncoder().encode(url)).then(function (b) { return [].map.call(new Uint8Array(b), function (x) { return ('0' + x.toString(16)).slice(-2); }).join('').slice(0, 16); });
	}
	function activate(b) {
		b.disabled = true;
		// Il permesso va chiesto subito, dentro il tocco: iPhone altrimenti lo rifiuta.
		Notification.requestPermission().then(function (p) {
			if (p !== 'granted') { throw new Error('Permesso non dato. Si cambia nelle impostazioni del telefono, alla voce Notifiche.'); }
			return post('app/device', { 'do': 'key' });
		}).then(function (d) {
			var key = bytes(d.key), make = function () { return reg.r.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key }); };
			return navigator.serviceWorker.getRegistration(C.scope).then(function (r) { reg.r = r || reg.r; return ready(reg.r); }).then(make).catch(function (e) {
				if (e.name !== 'InvalidStateError') { throw e; }
				return reg.r.pushManager.getSubscription().then(function (s) { return s ? s.unsubscribe() : null; }).then(make); // Iscrizione vecchia, fatta con un'altra chiave.
			});
		}).then(function (s) {
			reg.sub = s; reg.on = true; memo('cvm_push_off', null);
			return post('app/device', { 'do': 'add', sub: s.toJSON(), label: model() });
		}).then(function (d) { return post('app/device', { 'do': 'test', id: d.id }); }).then(function (d) { toast(d.message); draw(); }).catch(function (e) { b.disabled = false; toast(e.message, true); });
	}
	function ready(r) {
		if (r.active) { return Promise.resolve(r); }
		return new Promise(function (ok) { var w = r.installing || r.waiting; w.addEventListener('statechange', function () { if (w.state === 'activated') { ok(r); } }); });
	}
	function settings() {
		return post('app/device', { 'do': 'key' }).then(function (d) {
			return Promise.resolve(d.mine).then(function (mine) {
				frame('Notifiche', CLEANER ? 'impostazioni' : 'altro', CLEANER ? '' : '#/altro');
				var known = d.devices.some(function (x) { return x.id === mine; }), top, ios = /iPhone|iPad/.test(navigator.userAgent);
				if (reg && reg.r.pushManager && 'Notification' in window) {
					top = known ? h('div', { cls: 'box' }, h('h3', { text: 'Questo telefono riceve le notifiche' }), h('p', { cls: 'why', text: 'Se la prova non arriva, premi Ricollega.' }), h('div', { cls: 'acts' }, btn('Manda una prova', function (b) { act(b, post('app/device', { 'do': 'test', id: mine })); }), btn('Ricollega', activate), btn('Spegni qui', function (b) { memo('cvm_push_off', '1'); (reg.sub ? reg.sub.unsubscribe() : Promise.resolve()).then(function () { reg.on = false; reg.sub = null; act(b, post('app/device', { 'do': 'remove', id: mine })); }); }, 'plain')))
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
					d.devices.length ? list(d.devices.map(function (x) { return h('div', { cls: 'row' }, h('div', {}, h('strong', { text: x.label + (x.id === mine ? ' (questo)' : '') }), h('small', { text: 'Dal ' + x.since + ' · ' + x.user })), x.id === mine ? null : btn('Togli', function (b) { act(b, post('app/device', { 'do': 'remove', id: x.id })); })); })) : null,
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
			return [list([
				item('#/incassi', 'soldi', 'Notti e incassi', d.month),
				d.prices === null ? null : item('#/prezzi', 'prezzi', 'Prezzi da approvare', many(d.prices, 'Una notte con una proposta', 'notti con una proposta', 'Nessuna proposta')),
				d.cleaning ? item('#/pulizie', 'pulizie', 'Pulizie', '') : null,
				d.articles === null ? null : item('#/articoli', 'articoli', 'Articoli da approvare', d.articles ? '' : 'Nessuna bozza', d.articles),
				d.reviews === null ? null : item('#/recensioni', 'recensioni', 'Recensioni', many(d.reviews, 'Una recensione', 'recensioni', 'Ancora nessuna')),
				d.site === null ? null : item('#/sito', 'sito', 'Controllo sito', d.site ? '' : 'Niente di urgente', d.site),
				item('#/impostazioni', 'impostazioni', 'Notifiche', '')
			].filter(Boolean)), h('h2', { text: 'Sul gestionale completo' }), list([ext('cvm-calendar', 'Calendario e prenotazioni'), ext('cvm-direct', 'Prenotazione diretta e codici sconto'), ext('cvm-guests', 'Ospiti, email e offerte'), ext('cvm-checkin', 'Check-in, Polizia e Comune')]), h('div', { cls: 'acts' }, h('a', { cls: 'btn plain', href: C.logout, text: 'Esci' })), h('p', { cls: 'empty', text: 'Versione ' + C.version })];
		});
	}
	var year = 0;
	function money() {
		return get('app/money' + (year ? '?year=' + year : '')).then(function (d) {
			year = d.year; frame('Notti e incassi', 'altro', '#/altro');
			var top = Math.max.apply(null, d.rows.map(function (r) { return r.raw; }).concat([1])), go = function (n) { return h('button', { type: 'button', 'aria-label': n < 0 ? 'Anno prima' : 'Anno dopo', disabled: n > 0 && year >= d.last, on: { click: function () { year += n; draw(true); } } }, icon(n < 0 ? 'back' : 'next')); };
			return [h('div', { cls: 'month' }, go(-1), h('strong', { text: String(d.year) }), go(1)),
				h('div', { cls: 'box sum' }, h('div', {}, h('small', { text: 'Incassi' }), h('strong', { text: d.total })), h('div', {}, h('small', { text: 'Notti' }), h('strong', { text: String(d.nights) })), h('div', {}, h('small', { text: 'Occupazione' }), h('strong', { text: d.pct + '%' }))),
				h('div', { cls: 'list bars' }, d.rows.map(function (r) { var b = h('i'); b.style.width = Math.round(100 * r.raw / top) + '%'; return h('div', { cls: 'row' + (r.now ? ' now' : '') }, h('div', {}, h('strong', { text: r.month }), h('small', { text: r.nights ? r.nights + (r.nights === 1 ? ' notte, ' : ' notti, ') + r.pct + '%' : 'Nessuna notte' }), h('span', { cls: 'bar' }, b)), h('b', { text: r.revenue })); })),
				h('p', { cls: 'empty', text: 'Totale delle prenotazioni confermate, anche future, con le commissioni dei portali comprese.' })];
		});
	}
	function prices() {
		return get('app/prices').then(function (d) {
			frame('Prezzi da approvare', 'altro', '#/altro');
			if (!d.days.length) { return [h('p', { cls: 'empty', text: d.mode === 'off' ? 'I prezzi automatici sono spenti.' : 'Nessuna proposta: i prezzi sono già quelli consigliati.' })]; }
			var out = [h('p', { cls: 'note', text: 'I prezzi che approvi vanno subito sul sito e sui portali.' })], by = {}, order = [];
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
		var page = CLEANER ? ({ mese: cleanMonth, impostazioni: settings }[p[0]] || cleaning) : { pulizie: cleaning, altro: more, incassi: money, prezzi: prices, articoli: id ? article : articles, recensioni: reviews, sito: site, passati: past, oggi: today, messaggi: id ? thread : threads, chat: id ? chat : threads, ospiti: id ? guest : guests, prenotazione: id ? guest : guests, calendario: calendar, impostazioni: settings }[p[0]] || today;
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
	if ('serviceWorker' in navigator) {
		navigator.serviceWorker.addEventListener('message', function (e) { if (e.data && e.data.go) { location.hash = '#' + e.data.go; } else if (e.data && e.data.refresh) { refresh(); } });
	}
	frame(C.name, CLEANER ? 'pulizie' : 'oggi');
	setup().then(draw).then(sync);
}());
