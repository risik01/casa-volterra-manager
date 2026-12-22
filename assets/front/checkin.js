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
	form.replaceChildren.apply(form, [el('h2', { text: T.step1 }), partyField, list, add,
		el('div', { 'class': 'check' }, ok, el('label', { 'for': 'cvm-ok', text: T.confirm })), C.privacy ? el('p', {}, el('a', { href: C.privacy, target: '_blank', rel: 'noopener', text: T.privacy })) : null, okErr, send, res].filter(Boolean));
	number();

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		var people = [].map.call(list.children, function (p) { var o = {}; p.querySelectorAll('[data-name]').forEach(function (f) { o[f.dataset.name] = f.value; }); return o; });
		form.querySelectorAll('.err').forEach(function (x) { x.textContent = ''; });
		form.querySelectorAll('[aria-invalid]').forEach(function (x) { x.removeAttribute('aria-invalid'); });
		send.disabled = true; send.textContent = T.wait;
		fetch(C.rest + 'submit', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ token: C.token, lang: C.lang, party: party.value, guests: people, confirm: ok.checked }) })
			.then(function (r) { return r.json(); })
			.then(function (d) {
				if (d.ok || d.code === 'already') { location.reload(); return; }
				send.disabled = false; send.textContent = T.send;
				var first = null;
				Object.keys(d.errors || {}).forEach(function (k) {
					var m = k.split('.'), msg = T['e_' + d.errors[k]] || T.e_required;
					if (k === 'confirm') { okErr.textContent = msg; first = first || ok; return; }
					var f = list.children[+m[0]] && list.children[+m[0]].querySelector('[data-name="' + m[1] + '"]');
					if (f) { f.setAttribute('aria-invalid', 'true'); f.parentNode.querySelector('.err').textContent = msg; if (!first || f.compareDocumentPosition(first) & 4) { first = f; } }
				});
				res.textContent = T['e_' + d.code] || T.e_generic;
				if (first) { first.focus(); }
			})
			.catch(function () { send.disabled = false; send.textContent = T.send; res.textContent = T.e_generic; });
	});
}());
