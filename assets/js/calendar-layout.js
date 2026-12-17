/*
 * Casa Volterra Manager — calcoli del calendario (senza DOM, testabili con Node).
 *
 * Convenzione: le barre partono a metà del giorno di arrivo e finiscono a metà
 * del giorno di partenza. Ogni settimana è divisa in 14 mezze giornate, così un
 * cambio ospite nello stesso giorno sta sulla stessa riga senza sovrapporsi.
 */
(function (root, factory) {
	var api = factory();
	if (typeof module === 'object' && module.exports) {
		module.exports = api;
	} else {
		root.CVMLayout = api;
	}
})(typeof self !== 'undefined' ? self : this, function () {
	'use strict';

	function pad(n) { return (n < 10 ? '0' : '') + n; }

	function parse(s) {
		var p = s.split('-');
		return new Date(Date.UTC(+p[0], +p[1] - 1, +p[2]));
	}

	function iso(d) {
		return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate());
	}

	function addDays(s, n) {
		var d = parse(s);
		d.setUTCDate(d.getUTCDate() + n);
		return iso(d);
	}

	function diffDays(a, b) {
		return Math.round((parse(b) - parse(a)) / 86400000);
	}

	function daysInMonth(year, month) {
		return new Date(Date.UTC(year, month, 0)).getUTCDate();
	}

	/**
	 * Griglia del mese: settimane intere, dalla settimana del primo giorno
	 * a quella dell'ultimo. month va da 1 a 12; weekStart 1 = lunedì, 0 = domenica.
	 */
	function monthGrid(year, month, weekStart) {
		var first = year + '-' + pad(month) + '-01';
		var dow = parse(first).getUTCDay();
		var offset = (dow - weekStart + 7) % 7;
		var start = addDays(first, -offset);
		var count = Math.ceil((offset + daysInMonth(year, month)) / 7);
		var weeks = [];
		for (var w = 0; w < count; w++) {
			var days = [];
			for (var d = 0; d < 7; d++) {
				days.push(addDays(start, w * 7 + d));
			}
			weeks.push(days);
		}
		return { start: start, end: addDays(start, count * 7), weeks: weeks };
	}

	/**
	 * Segmenti delle prenotazioni in una settimana, con la riga (lane) assegnata.
	 * s ed e sono in mezze giornate (0..14).
	 */
	function weekSegments(bookings, weekDays) {
		var ws = weekDays[0];
		var we = addDays(weekDays[weekDays.length - 1], 1);
		var segs = [];
		bookings.forEach(function (b) {
			if (b.departure < ws || b.arrival >= we) { return; }
			var startsHere = b.arrival >= ws;
			var endsHere = b.departure < we;
			var s = startsHere ? 2 * diffDays(ws, b.arrival) + 1 : 0;
			var e = endsHere ? 2 * diffDays(ws, b.departure) + 1 : 14;
			if (e <= s) { return; }
			segs.push({ booking: b, s: s, e: e, startsHere: startsHere, endsHere: endsHere, lane: 0 });
		});
		segs.sort(function (a, b) { return a.s - b.s || (b.e - b.s) - (a.e - a.s); });
		var laneEnds = [];
		segs.forEach(function (seg) {
			var lane = 0;
			while (lane < laneEnds.length && laneEnds[lane] > seg.s) { lane++; }
			laneEnds[lane] = seg.e;
			seg.lane = lane;
		});
		return { segments: segs, lanes: Math.max(1, laneEnds.length) };
	}

	/**
	 * Intervallo selezionato (giorni inclusi) da due clic, in qualsiasi ordine.
	 */
	function selection(a, b) {
		var first = a <= b ? a : b;
		var last = a <= b ? b : a;
		return { first: first, last: last, departure: addDays(last, 1), nights: diffDays(first, last) + 1 };
	}

	return {
		pad: pad,
		parse: parse,
		iso: iso,
		addDays: addDays,
		diffDays: diffDays,
		daysInMonth: daysInMonth,
		monthGrid: monthGrid,
		weekSegments: weekSegments,
		selection: selection
	};
});
