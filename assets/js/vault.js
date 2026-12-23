/* Casa Volterra Manager — archivio protetto. Il codice QR si disegna qui: il segreto non va a servizi esterni. */
(function () {
	'use strict';
	var C = window.CVM_ADMIN || {}, root = document.querySelector('.cvm-vault');
	if (!root) { return; }
	var box = root.querySelector('.cvm-vault-box'), res = root.querySelector('.cvm-result');
	function post(body) {
		res.textContent = ''; res.className = 'cvm-result';
		return fetch(C.rest.replace(/\/$/, '') + '/vault', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
			.then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message); } return d; }); });
	}
	function fail(e) { res.textContent = e.message || 'Non riuscito, riprova.'; res.className = 'cvm-result cvm-result-error'; }
	function el(tag, text, cls) { var n = document.createElement(tag); if (text) { n.textContent = text; } if (cls) { n.className = cls; } return n; }
	function codes(list) {
		var done = el('button', 'Li ho salvati', 'button button-primary'), pre = el('pre', list.join('\n'), 'cvm-vault-codes'), copy = el('button', 'Copia', 'button');
		done.type = copy.type = 'button';
		done.addEventListener('click', function () { location.reload(); });
		copy.addEventListener('click', function () { navigator.clipboard.writeText(list.join('\n')).then(function () { copy.textContent = 'Copiati'; }); });
		box.replaceChildren(el('h3', 'Salva i codici di recupero'), el('p', 'Servono se perdi il telefono. Ognuno vale una volta. Tienili fuori dal sito, per esempio nel gestore di password. Non li rivedrai.'), pre, copy, document.createTextNode(' '), done);
	}
	function setup() {
		post({ 'do': 'start' }).then(function (d) {
			var qr = window.qrcode(0, 'M'), pic = el('div', '', 'cvm-vault-qr'), form = el('form', '', 'cvm-vault-form'), inp = el('input'), go = el('button', 'Conferma', 'button button-primary'), lab = el('label', '3. Scrivi il codice a 6 cifre che vedi: ');
			qr.addData(d.uri); qr.make(); pic.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 10, scalable: true });
			inp.type = 'text'; inp.inputMode = 'numeric'; inp.maxLength = 7; inp.required = true; inp.id = 'cvm-vault-new'; inp.autocomplete = 'one-time-code'; lab.htmlFor = inp.id;
			form.append(lab, inp, document.createTextNode(' '), go);
			form.addEventListener('submit', function (e) { e.preventDefault(); go.disabled = true; post({ 'do': 'confirm', code: inp.value }).then(function (r) { codes(r.recovery); }).catch(function (x) { go.disabled = false; inp.cvmReset(); fail(x); }); });
			var key = el('p', 'Se non puoi inquadrarlo, inserisci questa chiave a mano: '); key.append(el('code', d.secret));
			setTimeout(function () { window.cvmOtp(inp); }, 0);
			box.replaceChildren(el('p', '1. Apri un\'app authenticator (Google, Microsoft, 2FAS, Aegis…).'), el('p', '2. Aggiungi un account e inquadra il codice.'), pic, key, form);
		}).catch(fail);
	}
	root.addEventListener('click', function (e) {
		var b = e.target.closest('[data-vault]'); if (!b) { return; }
		if (b.dataset.vault === 'start') { setup(); }
		if (b.dataset.vault === 'login-on' && window.confirm('Dal prossimo accesso, a tutti gli amministratori elencati servirà anche il codice. Hai salvato i codici di recupero?')) { post({ 'do': 'login-on' }).then(function () { location.reload(); }).catch(fail); }
		if (b.dataset.vault === 'login-off' && window.confirm('Tornare alla sola password?')) { post({ 'do': 'login-off' }).then(function () { location.reload(); }).catch(fail); }
		if (b.dataset.vault === 'phones-forget' && window.confirm('Al prossimo accesso dai telefoni servirà di nuovo la password. Continuare?')) { post({ 'do': 'phones-forget' }).then(function () { location.reload(); }).catch(fail); }
		if (b.dataset.vault === 'key') {
			post({ 'do': 'key' }).then(function (d) {
				var pre = el('pre', d.line, 'cvm-vault-codes'), copy = el('button', 'Copia', 'button'), done = el('button', 'L\'ho salvata', 'button button-primary');
				copy.type = done.type = 'button'; pre.style.whiteSpace = 'pre-wrap'; pre.style.wordBreak = 'break-all';
				copy.addEventListener('click', function () { navigator.clipboard.writeText(d.line).then(function () { copy.textContent = 'Copiata'; }); });
				done.addEventListener('click', function () { post({ 'do': 'key-saved' }).then(function () { location.reload(); }).catch(fail); });
				box.replaceChildren(el('h3', 'La tua chiave di cifratura'), el('p', 'Incollala in una nota del tuo gestore di password, con titolo "Casa Volterra, chiave archivio". Non mandarla per email o in chat.'), pre, copy, document.createTextNode(' '), done);
			}).catch(fail);
		}
		if (b.dataset.vault === 'lock') { post({ 'do': 'lock' }).then(function () { location.reload(); }).catch(fail); }
		if (b.dataset.vault === 'recovery' && window.confirm('I codici di recupero di prima smettono di valere. Continuare?')) { post({ 'do': 'recovery' }).then(function (r) { codes(r.recovery); }).catch(fail); }
	});
	var f = root.querySelector('form');
	if (f) { f.addEventListener('submit', function (e) { e.preventDefault(); post({ 'do': 'unlock', code: f.querySelector('input').value }).then(function () { location.reload(); }).catch(function (x) { f.querySelector('input').cvmReset(); fail(x); }); }); }
}());
