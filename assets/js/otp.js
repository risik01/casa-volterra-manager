/* Casa Volterra Manager — codice a 6 cifre in sei caselle. Il campo vero resta sotto, nascosto; si invia da solo alla sesta cifra. */
window.cvmOtp = function (input) {
	'use strict';
	var wrap = document.createElement('span'), boxes = [], other = document.createElement('button'), i;
	wrap.className = 'cvm-otp'; wrap.setAttribute('role', 'group'); wrap.setAttribute('aria-label', 'Codice a 6 cifre');
	function send() {
		input.value = boxes.map(function (b) { return b.value; }).join('');
		if (/^\d{6}$/.test(input.value)) { boxes.forEach(function (b) { b.blur(); }); if (input.form.requestSubmit) { input.form.requestSubmit(); } else { input.form.querySelector('button.button-primary').click(); } }
	}
	function fill(from, text) {
		var d = text.replace(/\D/g, '').split('');
		if (d.length >= 6) { from = 0; }
		d.slice(0, 6 - from).forEach(function (c, k) { boxes[from + k].value = c; });
		boxes[Math.min(5, from + d.length)].focus();
		send();
	}
	for (i = 0; i < 6; i++) {
		(function (n) {
			var b = document.createElement('input');
			b.type = 'text'; b.inputMode = 'numeric'; b.autocomplete = n ? 'off' : 'one-time-code'; b.setAttribute('aria-label', 'Cifra ' + (n + 1));
			b.addEventListener('focus', function () { b.select(); });
			b.addEventListener('input', function () { var v = b.value.replace(/\D/g, ''); b.value = ''; if (v) { fill(n, v); } });
			b.addEventListener('keydown', function (e) {
				if (e.key === 'Backspace' && !b.value && n) { boxes[n - 1].value = ''; boxes[n - 1].focus(); e.preventDefault(); }
				if (e.key === 'ArrowLeft' && n) { boxes[n - 1].focus(); e.preventDefault(); }
				if (e.key === 'ArrowRight' && n < 5) { boxes[n + 1].focus(); e.preventDefault(); }
			});
			b.addEventListener('paste', function (e) { e.preventDefault(); fill(n, (e.clipboardData || window.clipboardData).getData('text')); });
			boxes.push(b); wrap.append(b);
		}(i));
	}
	input.hidden = true; input.required = false; input.style.display = 'none';
	input.after(wrap);
	input.cvmReset = function () { input.value = ''; boxes.forEach(function (b) { b.value = ''; }); if (!wrap.hidden) { boxes[0].focus(); } };
	if (input.dataset.otp === 'recovery') {
		other.type = 'button'; other.className = 'button-link cvm-otp-other'; other.textContent = 'Usa un codice di recupero';
		other.addEventListener('click', function () {
			var on = !wrap.hidden; wrap.hidden = on; wrap.style.display = on ? 'none' : ''; input.hidden = !on; input.style.display = on ? '' : 'none'; input.value = '';
			other.textContent = on ? 'Usa il codice a 6 cifre' : 'Usa un codice di recupero'; (on ? input : boxes[0]).focus();
		});
		input.form.append(other);
	}
	if (/action=cvm_2fa/.test(input.form.getAttribute('action') || '')) {
		(function (form, btn, label, sent) {
			form.addEventListener('submit', function (e) { if (sent) { e.preventDefault(); return; } sent = true; btn.textContent = 'Accesso in corso…'; btn.setAttribute('aria-disabled', 'true'); });
			window.addEventListener('pageshow', function (e) { if (e.persisted) { sent = false; btn.textContent = label; btn.removeAttribute('aria-disabled'); input.cvmReset(); } });
		}(input.form, input.form.querySelector('button.button-primary'), input.form.querySelector('button.button-primary').textContent, false));
	}
	setTimeout(function () { boxes[0].focus(); }, 0);
};
document.querySelectorAll('input[data-otp]').forEach(window.cvmOtp);
