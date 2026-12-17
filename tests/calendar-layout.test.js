/* Test dei calcoli del calendario: node tests/calendar-layout.test.js */
'use strict';

const assert = require('assert');
const L = require('../assets/js/calendar-layout.js');

let passed = 0;
function test(name, fn) {
	fn();
	passed++;
	console.log('ok - ' + name);
}

test('date di base', () => {
	assert.strictEqual(L.addDays('2027-02-27', 2), '2027-03-01');
	assert.strictEqual(L.addDays('2028-02-28', 1), '2028-02-29');
	assert.strictEqual(L.diffDays('2027-07-21', '2027-07-25'), 4);
	assert.strictEqual(L.daysInMonth(2027, 2), 28);
	assert.strictEqual(L.daysInMonth(2028, 2), 29);
});

test('griglia luglio 2027, settimana da lunedì', () => {
	const g = L.monthGrid(2027, 7, 1);
	// 1 luglio 2027 è giovedì: la griglia parte lunedì 28 giugno.
	assert.strictEqual(g.start, '2027-06-28');
	assert.strictEqual(g.weeks.length, 5);
	assert.strictEqual(g.end, '2027-08-02');
	g.weeks.forEach(w => assert.strictEqual(w.length, 7));
});

test('griglia con settimana da domenica', () => {
	const g = L.monthGrid(2027, 7, 0);
	assert.strictEqual(g.start, '2027-06-27');
	assert.strictEqual(L.parse(g.start).getUTCDay(), 0);
});

test('febbraio 2027 che inizia di lunedì occupa 4 settimane', () => {
	const g = L.monthGrid(2027, 2, 1);
	assert.strictEqual(g.start, '2027-02-01');
	assert.strictEqual(g.weeks.length, 4);
});

const week = ['2027-07-19', '2027-07-20', '2027-07-21', '2027-07-22', '2027-07-23', '2027-07-24', '2027-07-25'];

test('cambio ospite nello stesso giorno resta sulla stessa riga', () => {
	const r = L.weekSegments([
		{ id: 1, arrival: '2027-07-17', departure: '2027-07-21' },
		{ id: 2, arrival: '2027-07-21', departure: '2027-07-24' }
	], week);
	assert.strictEqual(r.lanes, 1);
	const a = r.segments.find(s => s.booking.id === 1);
	const b = r.segments.find(s => s.booking.id === 2);
	assert.deepStrictEqual([a.s, a.e, a.startsHere, a.endsHere], [0, 5, false, true]);
	assert.deepStrictEqual([b.s, b.e, b.startsHere, b.endsHere], [5, 11, true, true]);
});

test('sovrapposizione vera va su due righe', () => {
	const r = L.weekSegments([
		{ id: 1, arrival: '2027-07-20', departure: '2027-07-23' },
		{ id: 2, arrival: '2027-07-22', departure: '2027-07-26' }
	], week);
	assert.strictEqual(r.lanes, 2);
	assert.strictEqual(r.segments.find(s => s.booking.id === 2).lane, 1);
	assert.strictEqual(r.segments.find(s => s.booking.id === 2).e, 14);
});

test('partenza il primo giorno della settimana mostra mezza giornata', () => {
	const r = L.weekSegments([{ id: 1, arrival: '2027-07-15', departure: '2027-07-19' }], week);
	assert.strictEqual(r.segments.length, 1);
	assert.deepStrictEqual([r.segments[0].s, r.segments[0].e], [0, 1]);
});

test('arrivo l\'ultimo giorno della settimana', () => {
	const r = L.weekSegments([{ id: 1, arrival: '2027-07-25', departure: '2027-07-28' }], week);
	assert.deepStrictEqual([r.segments[0].s, r.segments[0].e, r.segments[0].endsHere], [13, 14, false]);
});

test('prenotazioni fuori dalla settimana sono escluse', () => {
	const r = L.weekSegments([
		{ id: 1, arrival: '2027-07-01', departure: '2027-07-18' },
		{ id: 2, arrival: '2027-07-26', departure: '2027-07-30' }
	], week);
	assert.strictEqual(r.segments.length, 0);
	assert.strictEqual(r.lanes, 1);
});

test('selezione in entrambi i versi', () => {
	assert.deepStrictEqual(L.selection('2027-07-25', '2027-07-21'), { first: '2027-07-21', last: '2027-07-25', departure: '2027-07-26', nights: 5 });
	assert.deepStrictEqual(L.selection('2027-07-21', '2027-07-21'), { first: '2027-07-21', last: '2027-07-21', departure: '2027-07-22', nights: 1 });
});

console.log('\n' + passed + ' test superati');
