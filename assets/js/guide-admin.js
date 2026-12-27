/* Casa Volterra Manager — gestione della guida ospiti. */
(function () {
	'use strict';
	var C = window.CVM_ADMIN || {}, app = document.getElementById('cvm-guide-app');
	if (!app || !window.CVM_GUIDE) { return; }
	var D = JSON.parse(window.CVM_GUIDE.json), S = D.settings, dirty = false, open = null, lang = S.source, tab = 'contenuti', busy = false;
	var EDITOR = 'cvm-guide-body';
	var WHEN = { before: 'Prima', during: 'Durante', after: 'Dopo' };
	var EXTRAS = [['show_chat', 'Chat con l\'assistente', 'Risponde da sola alle domande dell\'ospite'], ['show_checkin', 'Check-in online', 'Pulsante per i documenti, prima dell\'arrivo'], ['show_map', 'Mappa', 'Mappa in fondo alla guida, con il pulsante per le indicazioni'], ['show_weather', 'Meteo', 'Tempo e temperatura di adesso'], ['show_whatsapp', 'WhatsApp', 'Pulsante per scriverti'], ['show_review', 'Recensione', 'Dopo la partenza, serve il link qui sotto'], ['show_rebook', 'Prenota il prossimo soggiorno', 'Dopo la partenza']];

	function el(tag, props) {
		var n = document.createElement(tag);
		Object.keys(props || {}).forEach(function (k) {
			if (k === 'text') { n.textContent = props[k]; } else if (k.indexOf('on') === 0) { n.addEventListener(k.slice(2), props[k]); } else if (k in n && k !== 'list') { n[k] = props[k]; } else { n.setAttribute(k, props[k]); }
		});
		[].slice.call(arguments, 2).forEach(function (c) { if (c) { n.append(c); } });
		return n;
	}
	function touch() { dirty = true; var b = app.querySelector('.cvm-guide-dirty'); if (b) { b.hidden = false; } }
	function say(t, bad) { var b = app.querySelector('.cvm-guide-bar .cvm-result'); if (b) { b.textContent = t; b.className = 'cvm-result ' + (bad ? 'cvm-result-error' : 'cvm-result-ok'); } }
	function post(path, body) {
		return fetch(C.rest + 'guide/' + path, { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (d) { if (!r.ok) { throw new Error(d.message || 'Errore HTTP ' + r.status); } return d; });
		});
	}

	/* L'editor visuale va letto prima di ogni ridisegno. */
	function collect() {
		if (open === null || !document.getElementById(EDITOR)) { return; }
		var s = D.sections[open], body = window.wp.editor.getContent(EDITOR), title = app.querySelector('.cvm-guide-title').value;
		if (lang === S.source) {
			if (s.title !== title || s.body !== body) { s.title = title; s.body = body; if (editorReady) { touch(); } }
			return;
		}
		var t = s.tr[lang] || { title: '', body: '' };
		if (t.title !== title || t.body !== body) { s.tr[lang] = { title: title, body: body, hash: t.hash, touched: true }; if (editorReady) { touch(); } }
	}
	var editorReady = false;
	function dropEditor() { if (document.getElementById(EDITOR)) { window.wp.editor.remove(EDITOR); } editorReady = false; }
	function startEditor() {
		if (open === null || !document.getElementById(EDITOR)) { return; }
		window.wp.editor.initialize(EDITOR, { mediaButtons: true, quicktags: true, tinymce: { wpautop: false, height: 280, toolbar1: 'bold,italic,bullist,numlist,link,unlink,formatselect,undo,redo', init_instance_callback: function (ed) {
			// La prima pulizia dell'editor non è una modifica dell'utente.
			var s = D.sections[open], html = ed.getContent();
			if (lang === S.source) { if (s.body !== html && !s.normalized) { s.normalized = true; } } editorReady = true;
			ed.on('change keyup', touch);
		} } });
	}
	function redraw() { collect(); dropEditor(); draw(); }

	function pendingFor(s) { return D.pending.filter(function (p) { return p.id === s.id; }); }

	function sectionRow(s, i) {
		var on = el('input', { type: 'checkbox', checked: !!s.active, 'aria-label': 'Mostra ' + s.title, onchange: function () { s.active = on.checked; touch(); } });
		function move(d) { return function () { collect(); dropEditor(); var j = i + d, x = D.sections.splice(i, 1)[0]; D.sections.splice(j, 0, x); if (open === i) { open = j; } else if (open === j) { open = i; } touch(); draw(); }; }
		var miss = pendingFor(s).length;
		return el('div', { className: 'cvm-guide-item' + (open === i ? ' is-open' : '') },
			el('div', { className: 'cvm-guide-row' },
				el('span', { className: 'cvm-guide-move' }, el('button', { type: 'button', text: '▲', disabled: i === 0, 'aria-label': 'Sposta su ' + s.title, onclick: move(-1) }), el('button', { type: 'button', text: '▼', disabled: i === D.sections.length - 1, 'aria-label': 'Sposta giù ' + s.title, onclick: move(1) })),
				el('span', { className: 'cvm-guide-ico', text: s.icon }),
				el('strong', { text: s.title || 'Senza titolo' }),
				el('small', { text: (s.when.length === 3 ? 'Sempre' : s.when.map(function (w) { return WHEN[w]; }).join(', ') || 'Mai') + (miss ? ' · ' + miss + ' traduzioni da fare' : '') }),
				el('label', { className: 'cvm-guide-on' }, on, ' Mostra'),
				el('button', { type: 'button', className: 'button cvm-guide-edit', text: open === i ? 'Chiudi' : 'Modifica', onclick: function () { collect(); dropEditor(); open = open === i ? null : i; lang = S.source; draw(); } })),
			open === i ? editPanel(s, i) : null);
	}

	function editPanel(s, i) {
		var cur = lang === S.source ? s : (s.tr[lang] || { title: '', body: '' });
		var langs = el('div', { className: 'cvm-guide-langs' });
		[S.source].concat(S.langs).forEach(function (l) {
			langs.append(el('button', { type: 'button', className: 'button' + (l === lang ? ' button-primary' : ''), text: D.languages[l] + (l === S.source ? ' (originale)' : s.tr[l] ? '' : ' –'), onclick: function () { collect(); dropEditor(); lang = l; draw(); } }));
		});
		var icon = el('select', { 'aria-label': 'Icona', onchange: function () { s.icon = icon.value; touch(); } });
		D.icons.forEach(function (x) { icon.append(el('option', { value: x, text: x, selected: x === s.icon })); });
		var when = el('span', { className: 'cvm-guide-when' });
		Object.keys(WHEN).forEach(function (w) {
			var c = el('input', { type: 'checkbox', checked: s.when.indexOf(w) > -1, onchange: function () { s.when = Object.keys(WHEN).filter(function (k) { return k === w ? c.checked : s.when.indexOf(k) > -1; }); touch(); } });
			when.append(el('label', {}, c, ' ' + WHEN[w]));
		});
		return el('div', { className: 'cvm-guide-panel' }, langs,
			el('p', {}, el('label', {}, 'Titolo ', el('input', { type: 'text', className: 'regular-text cvm-guide-title', value: cur.title, oninput: touch })), ' ', el('label', {}, 'Icona ', icon)),
			el('p', {}, 'Quando si vede (rispetto al soggiorno): ', when),
			el('textarea', { id: EDITOR, value: cur.body, rows: 12 }),
			el('p', { className: 'description', text: 'Segnaposto: {lockbox_code} {wifi_name} {wifi_password} {name} {address} {phone} {checkin_time} {checkout_time}. Il codice della cassetta scrivilo sempre come {lockbox_code}: così si vede solo al momento giusto.' }),
			el('p', {}, el('button', { type: 'button', className: 'button-link button-link-delete', text: 'Elimina questa sezione', onclick: function () { if (window.confirm('Eliminare "' + s.title + '" e le sue traduzioni?')) { dropEditor(); D.sections.splice(i, 1); open = null; touch(); draw(); } } })));
	}

	function field(key, label, type, help) {
		var secret = key === 'lockbox_code' || key === 'wifi_password';
		var inp = el('input', { type: type || 'text', className: type === 'number' ? 'small-text' : 'regular-text', id: 'cvm-g-' + key, value: secret ? D[key] : S[key], step: 'any', autocomplete: 'off', oninput: function () { if (secret) { D[key] = inp.value; } else { S[key] = inp.value; } touch(); } });
		return el('tr', {}, el('th', { scope: 'row' }, el('label', { htmlFor: 'cvm-g-' + key, text: label })), el('td', {}, inp, help ? el('p', { className: 'description', text: help }) : null));
	}

	function contents() {
		var list = el('div', { className: 'cvm-guide-list' });
		D.sections.forEach(function (s, i) { list.append(sectionRow(s, i)); });
		var ex = el('div', { className: 'cvm-guide-extras' });
		EXTRAS.forEach(function (e) { var c = el('input', { type: 'checkbox', checked: !!S[e[0]], onchange: function () { S[e[0]] = c.checked; touch(); } }); ex.append(el('label', {}, c, ' ', el('strong', { text: e[1] }), el('small', { text: e[2] }))); });
		return el('div', {},
			el('section', { className: 'cvm-card' }, el('h2', { text: 'Sezioni' }), D.sections.length ? list : el('p', { text: 'Nessuna sezione: aggiungi la prima.' }),
				el('p', {}, el('button', { type: 'button', className: 'button', text: '+ Aggiungi sezione', onclick: function () { collect(); dropEditor(); D.sections.push({ id: '', icon: 'ℹ️', title: 'Nuova sezione', body: '', when: ['before', 'during', 'after'], active: true, tr: {} }); open = D.sections.length - 1; lang = S.source; touch(); draw(); } }))),
			el('section', { className: 'cvm-card' }, el('h2', { text: 'Aggiunte' }), ex));
	}

	function options() {
		var unlock = el('input', { type: 'checkbox', checked: !!S.require_unlock, onchange: function () { S.require_unlock = unlock.checked; touch(); } });
		var src = el('select', { onchange: function () { if (D.sections.some(function (s) { return Object.keys(s.tr).length; }) && !window.confirm('Cambiando lingua originale le traduzioni in quella lingua vengono tolte. Continuare?')) { src.value = S.source; return; } S.source = src.value; S.langs = S.langs.filter(function (l) { return l !== src.value; }); lang = S.source; touch(); draw(); } });
		var ls = el('div', { className: 'cvm-guide-when' });
		Object.keys(D.languages).forEach(function (l) {
			src.append(el('option', { value: l, text: D.languages[l], selected: l === S.source }));
			if (l === S.source) { return; }
			var c = el('input', { type: 'checkbox', checked: S.langs.indexOf(l) > -1, onchange: function () { S.langs = Object.keys(D.languages).filter(function (k) { return k === l ? c.checked : S.langs.indexOf(k) > -1; }); touch(); } });
			ls.append(el('label', {}, c, ' ' + D.languages[l]));
		});
		var hero = el('input', { type: 'url', className: 'regular-text', value: S.hero, id: 'cvm-g-hero', oninput: function () { S.hero = hero.value; touch(); } });
		function row(l, n, h) { return el('tr', {}, el('th', { scope: 'row', text: l }), el('td', {}, n, h ? el('p', { className: 'description', text: h }) : null)); }
		return el('div', {},
			el('section', { className: 'cvm-card' }, el('h2', { text: 'Accesso alla casa' }), el('table', { className: 'form-table' }, el('tbody', {},
				field('lockbox_code', 'Codice della cassetta', 'text', 'Salvato cifrato. Quando lo cambi qui, tutte le guide si aggiornano subito.'),
				field('code_hours', 'Mostralo da (ore prima del check-in)', 'number', 'Dopo il check-out il codice sparisce.'),
				field('wifi_name', 'Rete Wi-Fi'), field('wifi_password', 'Password Wi-Fi', 'text', 'Salvata cifrata.'),
				row('Sblocco', el('label', {}, unlock, ' La guida si apre solo dopo lo sblocco'), 'Per ora la sblocchi tu dalla scheda Adempimenti. Con il check-in online succederà da sola, a documenti e tassa completati.')))),
			el('section', { className: 'cvm-card' }, el('h2', { text: 'Chat nella guida' }), el('p', { text: 'Risponde da sola, con le stesse schede dei messaggi (Messaggi → Assistente). Non conosce codici e password. Quello che non sa o non può decidere lo passa a te, con email e notifica.' }), el('table', { className: 'form-table' }, el('tbody', {},
				field('chat_name', 'Nome dell\'assistente'), field('chat_max', 'Domande al giorno per prenotazione', 'number', 'Ogni domanda usa un po\' di credito Anthropic. Le urgenze ti arrivano anche oltre il limite.')))),
			el('section', { className: 'cvm-card' }, el('h2', { text: 'Lingue' }), el('table', { className: 'form-table' }, el('tbody', {}, row('Lingua in cui scrivi', src), row('Traduci in', ls, 'La lingua giusta si sceglie da sola: portale, Paese, prefisso, browser. L\'ospite può cambiarla.')))),
			el('section', { className: 'cvm-card' }, el('h2', { text: 'Pagina' }), el('table', { className: 'form-table' }, el('tbody', {},
				row('Immagine di apertura', el('span', {}, hero, ' ', el('button', { type: 'button', className: 'button', text: 'Scegli', onclick: function () { var f = window.wp.media({ title: 'Immagine di apertura', multiple: false, library: { type: 'image' } }); f.on('select', function () { var a = f.state().get('selection').first().toJSON(); S.hero = hero.value = (a.sizes && a.sizes.large ? a.sizes.large.url : a.url); touch(); }); f.open(); } }))),
				field('color', 'Colore di icone e pulsanti', 'color'), field('whatsapp', 'Numero WhatsApp', 'text', 'Con il prefisso. Vuoto = il telefono per gli ospiti delle Impostazioni.'), field('review_url', 'Link per la recensione', 'url'), field('after_days', 'Visibile dopo la partenza (giorni)', 'number'), field('lat', 'Latitudine (meteo e mappa)', 'number'), field('lng', 'Longitudine (meteo e mappa)', 'number')))));
	}

	function guests() {
		var t = el('tbody', {});
		D.guests.forEach(function (g) {
			var res = el('span', { className: 'cvm-result', 'aria-live': 'polite' });
			t.append(el('tr', {}, el('td', {}, el('strong', { text: g.name || 'Ospite' }), el('br'), g.channel), el('td', { text: g.dates }), el('td', { text: D.languages[g.lang] }), el('td', { text: g.unlocked ? '🔓 Aperta' : '🔒 Chiusa' }),
				el('td', {}, S.require_unlock ? el('button', { type: 'button', className: 'button', text: g.unlocked ? 'Blocca' : 'Sblocca', onclick: function (e) { e.target.disabled = true; post('unlock', { booking: g.id, on: !g.unlocked }).then(function () { g.unlocked = !g.unlocked; draw(); }).catch(function (x) { e.target.disabled = false; res.textContent = x.message; }); } }) : null, ' ',
					el('button', { type: 'button', className: 'button', text: 'Copia link', onclick: function () { navigator.clipboard.writeText(g.url).then(function () { res.textContent = 'Copiato'; }, function () { window.prompt('Link della guida', g.url); }); } }), ' ', el('a', { className: 'button', href: g.url, target: '_blank', rel: 'noopener', text: 'Apri' }), ' ', res)));
		});
		return el('section', { className: 'cvm-card' }, el('h2', { text: 'Prossimi ospiti' }), D.guests.length ? el('div', { className: 'cvm-table-scroll' }, el('table', { className: 'widefat striped' }, el('thead', {}, el('tr', {}, el('th', { text: 'Ospite' }), el('th', { text: 'Soggiorno' }), el('th', { text: 'Lingua' }), el('th', { text: 'Guida' }), el('th', { text: 'Azioni' }))), t)) : el('p', { text: 'Nessun arrivo in programma nel plugin. Compariranno quando le prenotazioni passeranno da Beds24.' }));
	}

	function save() {
		collect();
		D.sections.forEach(function (s) { delete s.normalized; });
		return post('save', { settings: S, sections: D.sections, lockbox_code: D.lockbox_code, wifi_password: D.wifi_password }).then(function (r) { D.settings = S = r.settings; D.sections = r.sections; D.pending = r.pending; dirty = false; if (open !== null && open >= D.sections.length) { open = null; } return r; });
	}

	function translate() {
		if (busy) { return; }
		busy = true;
		var err = '', done = 0;
		save().then(function () {
			dropEditor(); draw();
			var todo = D.pending.slice(), tot = todo.length;
			function next() {
				var p = todo.shift();
				if (!p) { return null; }
				say('Traduco ' + (tot - todo.length) + ' di ' + tot + '…');
				return post('translate', p).then(function (r) { done++; var s = D.sections.filter(function (x) { return x.id === p.id; })[0]; if (Array.isArray(s.tr)) { s.tr = {}; } s.tr[p.lang] = r.translation; D.pending = D.pending.filter(function (x) { return x !== p && !(x.id === p.id && x.lang === p.lang); }); }).catch(function (e) { err = e.message; }).then(next);
			}
			return next();
		}).then(function () { busy = false; redraw(); say(done + ' traduzioni fatte.' + (err ? ' Alcune non riuscite: ' + err : ''), !!err); }).catch(function (e) { busy = false; say(e.message, true); });
	}

	function draw() {
		D.sections.forEach(function (s) { if (Array.isArray(s.tr)) { s.tr = {}; } });
		var nav = el('nav', { className: 'nav-tab-wrapper cvm-navtabs' });
		[['contenuti', 'Contenuti'], ['opzioni', 'Impostazioni'], ['ospiti', 'Ospiti']].forEach(function (t) { nav.append(el('a', { href: '#' + t[0], className: 'nav-tab' + (tab === t[0] ? ' nav-tab-active' : ''), text: t[1], onclick: function (e) { e.preventDefault(); collect(); dropEditor(); tab = t[0]; draw(); } })); });
		var n = D.pending.length, pv = el('select', { 'aria-label': 'Lingua dell\'anteprima' });
		[S.source].concat(S.langs).forEach(function (l) { pv.append(el('option', { value: l, text: D.languages[l] })); });
		var bar = el('div', { className: 'cvm-guide-bar' },
			el('button', { type: 'button', className: 'button button-primary', text: 'Salva', onclick: function (e) { e.target.disabled = true; save().then(function (r) { dropEditor(); draw(); say(r.message); }).catch(function (x) { e.target.disabled = false; say(x.message, true); }); } }),
			el('button', { type: 'button', className: 'button', disabled: !D.ai || (!n && !dirty), title: D.ai ? '' : 'Serve la chiave Anthropic (Prezzi → Eventi e radar)', text: 'Salva e traduci' + (n ? ' (' + n + ')' : ''), onclick: translate }),
			pv, el('button', { type: 'button', className: 'button', text: 'Anteprima', onclick: function () { window.open(D.preview + '&l=' + pv.value, '_blank', 'noopener'); } }),
			el('span', { className: 'cvm-guide-dirty', hidden: !dirty, text: 'Modifiche non salvate' }), el('span', { className: 'cvm-result', 'aria-live': 'polite' }));
		app.replaceChildren(nav, bar, tab === 'opzioni' ? options() : tab === 'ospiti' ? guests() : contents());
		startEditor();
	}
	window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); } });
	draw();
}());
