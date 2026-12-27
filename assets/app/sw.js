/* Casa Volterra — riceve le notifiche e apre l'app nel punto giusto. Nessun dato degli ospiti resta salvato qui. */
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });

self.addEventListener('fetch', function (e) {
	if (e.request.mode !== 'navigate') { return; }
	e.respondWith(fetch(e.request).catch(function () {
		return new Response('<!doctype html><html lang="it"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Senza rete</title><body style="font:17px/1.5 system-ui;margin:0;min-height:100vh;display:grid;place-items:center;text-align:center;background:#F3F4F1;color:#1E2522"><div><p><strong>Non c\'è connessione.</strong></p><p>Controlla la rete e riapri l\'app.</p></div></body></html>', { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
	}));
});

self.addEventListener('push', function (e) {
	var d = {};
	try { d = e.data.json(); } catch (x) { d = {}; }
	var jobs = [self.registration.showNotification(d.title || 'Casa Volterra', {
		body: d.body || 'C\'è una novità.', icon: ICON, badge: BADGE, tag: d.tag || 'cvm', renotify: true, lang: 'it',
		requireInteraction: !!d.urgent, data: { url: d.url || HOME }
	})];
	if (self.navigator.setAppBadge && typeof d.count === 'number') {
		jobs.push((d.count ? self.navigator.setAppBadge(d.count) : self.navigator.clearAppBadge()).catch(function () {}));
	}
	if (d.n && d.d) { // Dice al sito che la notifica è arrivata davvero.
		jobs.push(fetch(ACK, { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ n: d.n, d: d.d }) }).catch(function () {}));
	}
	jobs.push(self.clients.matchAll({ type: 'window' }).then(function (all) { all.forEach(function (c) { c.postMessage({ refresh: true }); }); }));
	e.waitUntil(Promise.all(jobs));
});

self.addEventListener('notificationclick', function (e) {
	e.notification.close();
	var url = (e.notification.data && e.notification.data.url) || HOME;
	e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (all) {
		for (var i = 0; i < all.length; i++) {
			if (all[i].url.indexOf('cvm_app') > -1) {
				all[i].postMessage({ go: url.split('#')[1] || '/oggi' });
				return all[i].focus();
			}
		}
		return self.clients.openWindow(url);
	}));
});
