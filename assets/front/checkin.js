/* Casa Volterra Manager — check-in online dell'ospite. I dati restano solo in questa pagina finché non si inviano. */
(function () {
	'use strict';
	var pay = document.getElementById('cvm-pay');
	if (pay) {
		pay.addEventListener('click', function () {
			var label = pay.textContent, box = pay.parentNode.querySelector('.err');
			pay.disabled = true; pay.textContent = pay.dataset.wait; box.textContent = '';
			fetch(pay.dataset.rest, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ token: pay.dataset.token, lang: pay.dataset.lang }) })
				.then(function (r) { return r.json(); })
				.then(function (d) { if (!d.ok) { throw 0; } if (d.url) { location.href = d.url; } else { location.reload(); } })
				.catch(function () { pay.disabled = false; pay.textContent = label; box.textContent = pay.dataset.error; });
		});
	}
	/* Prima la mappa dei passaggi, poi il modulo. */
	var start = document.getElementById('cvm-start'), form = document.getElementById('cvm-form');
	if (start && form) {
		form.hidden = true;
		start.addEventListener('click', function () {
			form.hidden = false; start.hidden = true;
			form.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
			form.focus({ preventScroll: true });
		});
	}
	/* Pulsanti che chiamano il server e poi vanno alla pagina indicata, o ricaricano. */
	['identity'].forEach(function (what) {
		var b = document.getElementById('cvm-' + what); if (!b) { return; }
		b.addEventListener('click', function () {
			var label = b.textContent, box = b.parentNode.querySelector('.err[role=alert]');
			b.disabled = true; b.textContent = b.dataset.wait; box.textContent = '';
			fetch(b.dataset.base + what, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ token: b.dataset.token, lang: b.dataset.lang }) })
				.then(function (r) { return r.json(); })
				.then(function (d) { if (!d.ok && d.code !== 'already') { throw 0; } if (d.url) { location.href = d.url; } else { location.reload(); } })
				.catch(function () { b.disabled = false; b.textContent = label; box.textContent = b.dataset.error; });
		});
	});
	var again = document.querySelector('[data-reload]');
	if (again) { setTimeout(function () { location.reload(); }, again.dataset.reload * 1000); }

	/* Foto del documento: controllo di nitidezza, luce e riflessi sul telefono, prima di inviare. */
	var docs = document.getElementById('cvm-docs');
	function quality(cv) {
		var w = 480, h = Math.max(1, Math.round(cv.height * w / cv.width)), c = document.createElement('canvas'), x, d, g = new Float32Array(w * h), i, sum = 0, hot = 0, lap = 0, lap2 = 0, n = 0, v;
		c.width = w; c.height = h; x = c.getContext('2d'); x.drawImage(cv, 0, 0, w, h); d = x.getImageData(0, 0, w, h).data;
		for (i = 0; i < w * h; i++) { g[i] = 0.299 * d[i * 4] + 0.587 * d[i * 4 + 1] + 0.114 * d[i * 4 + 2]; sum += g[i]; if (g[i] > 252) { hot++; } }
		for (var y = 1; y < h - 1; y++) { for (var k = 1; k < w - 1; k++) { i = y * w + k; v = 4 * g[i] - g[i - 1] - g[i + 1] - g[i - w] - g[i + w]; lap += v; lap2 += v * v; n++; } }
		if (sum / g.length < 45) { return 'dark'; }
		if (hot / g.length > 0.25) { return 'glare'; }
		return lap2 / n - Math.pow(lap / n, 2) < 35 ? 'blur' : '';
	}
	if (docs) {
		var W = JSON.parse(docs.dataset.t), shots = {}, go = docs.querySelector('[type=submit]'), all = docs.querySelectorAll('.shot'), out = go.nextElementSibling;
		all.forEach(function (box) {
			var inp = box.querySelector('input'), img = box.querySelector('img'), err = box.querySelector('.err'), lab = box.querySelector('label span');
			inp.addEventListener('change', function () {
				var f = inp.files[0], u; if (!f) { return; }
				u = URL.createObjectURL(f); err.textContent = '';
				var pic = new Image();
				pic.onerror = function () { err.textContent = W.e_photo; };
				pic.onload = function () {
					var k = Math.min(1, 1800 / Math.max(pic.naturalWidth, pic.naturalHeight)), c = document.createElement('canvas'), bad;
					c.width = Math.round(pic.naturalWidth * k); c.height = Math.round(pic.naturalHeight * k); c.getContext('2d').drawImage(pic, 0, 0, c.width, c.height);
					bad = Math.max(c.width, c.height) < 900 || Math.min(c.width, c.height) < 500 ? 'small' : quality(c);
					img.src = u; img.hidden = false; lab.textContent = '📷 ' + W.retake; inp.value = '';
					if (bad) { delete shots[box.dataset.side]; err.textContent = W['e_' + bad]; } else { shots[box.dataset.side] = c.toDataURL('image/jpeg', 0.86); }
					go.disabled = Object.keys(shots).length < all.length;
				};
				pic.src = u;
			});
		});
		docs.addEventListener('submit', function (e) {
			e.preventDefault(); go.disabled = true; go.textContent = W.wait; out.textContent = '';
			fetch(docs.dataset.base + 'document', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ token: docs.dataset.token, front: shots.front, back: shots.back }) })
				.then(function (r) { return r.json(); })
				.then(function (d) {
					if (d.ok || d.code === 'already') { location.reload(); return; }
					go.textContent = W.doc_send; go.disabled = false;
					var b = d.side && docs.querySelector('[data-side=' + d.side + '] .err');
					(b || out).textContent = W['e_' + d.code] || W.e_generic;
				})
				.catch(function () { go.textContent = W.doc_send; go.disabled = false; out.textContent = W.e_generic; });
		});
	}
	/* Contratto: prima si chiedono i codici, poi si firma. */
	var ct = document.getElementById('cvm-contract');
	if (ct) {
		var X = JSON.parse(ct.dataset.t), codes = document.getElementById('ct-codes'), more = document.getElementById('ct-again'), cb = ct.querySelector('[type=submit]'), ce = ct.querySelector('.err[role=alert]');
		var call = function (fresh) {
			var signing = codes && !codes.hidden && !fresh, val = function (id) { var x = document.getElementById(id); return x ? x.value.trim() : ''; }, label = cb.textContent;
			var body = { token: ct.dataset.token, lang: ct.dataset.lang, accept: document.getElementById('ct-ok').checked, email: val('ct-mail') };
			if (signing) { body.a = val('ct-a') || '-'; body.b = val('ct-b') || '-'; }
			cb.disabled = more.disabled = true; cb.textContent = X.wait; ce.textContent = '';
			fetch(ct.dataset.base + 'contract', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
				.then(function (r) { return r.json(); })
				.then(function (d) {
					if (d.code === 'already' || (d.ok && !d.sent)) { location.reload(); return; }
					cb.disabled = more.disabled = false; cb.textContent = label;
					if (!d.ok) { ce.textContent = X['e_' + d.code] || X.e_generic; return; }
					codes.hidden = more.hidden = false; cb.textContent = X.ct_sign;
					document.getElementById('ct-a').value = document.getElementById('ct-b').value = ''; document.getElementById('ct-a').focus();
				})
				.catch(function () { cb.disabled = more.disabled = false; cb.textContent = label; ce.textContent = X.e_generic; });
		};
		ct.addEventListener('submit', function (e) { e.preventDefault(); call(false); });
		more.addEventListener('click', function () { call(true); });
	}
	window.addEventListener('pageshow', function (e) { if (e.persisted) { location.reload(); } });
	var form = document.getElementById('cvm-checkin');
	if (!form) { return; }
	var C = JSON.parse(form.dataset.config), T = C.t, uid = 0, names = null;
	try { names = new Intl.DisplayNames([C.lang], { type: 'region' }); } catch (e) { /* vecchi browser: restano le sigle */ }
	var countries = C.countries.map(function (c) { return [c, names ? names.of(c) : c]; }).sort(function (a, b) { return a[1].localeCompare(b[1], C.lang); });

	function el(tag, p) {
		var n = document.createElement(tag);
		Object.keys(p || {}).forEach(function (k) { if (k === 'text') { n.textContent = p[k]; } else if (k.indexOf('on') === 0) { n.addEventListener(k.slice(2), p[k]); } else { n.setAttribute(k, p[k]); } });
		[].slice.call(arguments, 2).forEach(function (c) { if (c) { n.append(c); } });
		return n;
	}
	function field(name, label, input, hint) {
		var id = 'f' + (++uid);
		input.id = id; input.dataset.name = name; input.setAttribute('aria-describedby', id + 'e');
		return el('div', { 'class': 'field' }, el('label', { 'for': id, text: label }), hint ? el('small', { text: hint }) : null, input, el('p', { 'class': 'err', id: id + 'e' }));
	}
	function select(opts, val) {
		var s = el('select', {});
		s.append(el('option', { value: '', text: '—' }));
		opts.forEach(function (o) { var x = el('option', { value: o[0], text: o[1] }); if (o[0] === val) { x.selected = true; } s.append(x); });
		return s;
	}
	/* Comune e provincia servono solo se il Paese è l'Italia. */
	function place(pre, label) {
		var sel = select(countries, '');
		var town = el('div', { 'class': 'pair', hidden: '' },
			field(pre + '_town', T.town, el('input', { type: 'text', maxlength: 60, autocomplete: 'off' })),
			field(pre + '_prov', T.prov, el('input', { type: 'text', maxlength: 2, autocomplete: 'off', 'class': 'up' })));
		sel.addEventListener('change', function () { town.hidden = sel.value !== 'IT'; });
		return [field(pre + '_country', label, sel), town];
	}
	function person(main) {
		var box = el('fieldset', { 'class': 'person' }, el('legend', {}));
		var pair = el('div', { 'class': 'pair' }, field('last', T.last, el('input', { type: 'text', maxlength: 50, autocomplete: main ? 'family-name' : 'off' }), main ? T.as_doc : ''), field('first', T.first, el('input', { type: 'text', maxlength: 30, autocomplete: main ? 'given-name' : 'off' }), main ? T.as_doc : ''));
		box.append(pair, el('div', { 'class': 'pair' }, field('sex', T.sex, select([['F', T.F], ['M', T.M]])), field('birth', T.birth, el('input', { type: 'date', min: '1900-01-01', max: C.today, autocomplete: main ? 'bday' : 'off' }))));
		box.append(field('citizenship', T.citizenship, select(countries, main ? C.country : '')));
		box.append.apply(box, place('birth', T.birth_country));
		if (main) { box.append.apply(box, place('residence', T.residence)); } else { var res = el('details', { 'class': 'more' }, el('summary', { text: T.residence_oth })); res.append.apply(res, place('residence', T.residence)); box.append(res); }
		if (main) {
			box.append(el('div', { 'class': 'pair' }, field('doc', T.doc, select(C.docs.map(function (d) { return [d, T[d]]; }))), field('num', T.num, el('input', { type: 'text', maxlength: 20, autocomplete: 'off', 'class': 'up' }))));
			box.append.apply(box, place('doc', T.doc_country));
		}
		var ex = Object.keys(C.exempt);
		if (ex.length) {
			var s = select(ex.map(function (k) { return [k, C.exempt[k]]; }));
			s.options[0].textContent = T.ex_none;
			box.append(el('details', { 'class': 'more' }, el('summary', { text: T.exempt }), field('exempt', T.exempt, s, T.ex_note)));
		}
		if (!main) { box.append(el('button', { type: 'button', 'class': 'link', text: T.remove, onclick: function () { box.remove(); number(); } })); }
		return box;
	}
	var list = el('div', {}), add = el('button', { type: 'button', 'class': 'act', text: '+ ' + T.add, onclick: function () { var p = person(false); list.append(p); number(); p.querySelector('input').focus(); } });
	var party = select([['family', T.family], ['group', T.group]], 'family'), partyField = field('party', T.party, party);
	party.options[0].remove();
	function number() {
		[].forEach.call(list.children, function (p, i) { p.querySelector('legend').textContent = i ? T.guest.replace('{n}', i + 1) : T.main; });
		partyField.hidden = list.children.length < 2;
		add.hidden = list.children.length >= C.max;
	}
	for (var i = 0; i < C.count; i++) { list.append(person(i === 0)); }
	var ok = el('input', { type: 'checkbox', id: 'cvm-ok' }), okErr = el('p', { 'class': 'err' }), res = el('p', { 'class': 'err', role: 'alert' }), send = el('button', { type: 'submit', 'class': 'act main', text: T.send });
	var mail = el('input', { type: 'email', id: 'cvm-mail', maxlength: 190, autocomplete: 'email', value: C.mail.value }), mailErr = el('p', { 'class': 'err' });
	var mailField = el('div', { 'class': 'field' }, el('label', { 'for': 'cvm-mail', text: C.mail.label }), el('small', { text: C.mail.why }), mail, mailErr);
	var promo = el('input', { type: 'checkbox', id: 'cvm-promo' }), promoField = C.mail.promo ? el('div', { 'class': 'check' }, promo, el('label', { 'for': 'cvm-promo', text: C.mail.promo })) : null;
	form.replaceChildren.apply(form, [el('h2', { text: T.step1 }), partyField, list, add, mailField, promoField,
		el('div', { 'class': 'check' }, ok, el('label', { 'for': 'cvm-ok', text: T.confirm })), C.privacy ? el('p', {}, el('a', { href: C.privacy, target: '_blank', rel: 'noopener', text: T.privacy })) : null, okErr, send, res].filter(Boolean));
	number();

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		var people = [].map.call(list.children, function (p) { var o = {}; p.querySelectorAll('[data-name]').forEach(function (f) { o[f.dataset.name] = f.value; }); return o; });
		form.querySelectorAll('.err').forEach(function (x) { x.textContent = ''; });
		form.querySelectorAll('[aria-invalid]').forEach(function (x) { x.removeAttribute('aria-invalid'); });
		send.disabled = true; send.textContent = T.wait;
		fetch(C.rest + 'submit', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ token: C.token, lang: C.lang, party: party.value, guests: people, confirm: ok.checked, email: mail.value, promo: promo.checked }) })
			.then(function (r) { return r.json(); })
			.then(function (d) {
				if (d.ok || d.code === 'already') { location.reload(); return; }
				send.disabled = false; send.textContent = T.send;
				var first = null;
				Object.keys(d.errors || {}).forEach(function (k) {
					var m = k.split('.'), msg = T['e_' + d.errors[k]] || T.e_required;
					if (k === 'confirm') { okErr.textContent = msg; first = first || ok; return; }
					if (k === 'email') { mail.setAttribute('aria-invalid', 'true'); mailErr.textContent = msg; first = first && first !== ok ? first : mail; return; }
					var f = list.children[+m[0]] && list.children[+m[0]].querySelector('[data-name="' + m[1] + '"]');
					if (f) { f.setAttribute('aria-invalid', 'true'); f.parentNode.querySelector('.err').textContent = msg; if (!first || f.compareDocumentPosition(first) & 4) { first = f; } }
				});
				res.textContent = T['e_' + d.code] || T.e_generic;
				if (first) { first.focus(); }
			})
			.catch(function () { send.disabled = false; send.textContent = T.send; res.textContent = T.e_generic; });
	});
}());
