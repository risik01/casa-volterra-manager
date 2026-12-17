/* Blocco Gutenberg "Prenotazione Casa Volterra": nell'editor mostra un segnaposto, sul sito il widget vero. */
(function (wp) {
	'use strict';
	if (!wp || !wp.blocks) { return; }
	var el = wp.element.createElement;
	var be = wp.blockEditor || wp.editor;
	var C = wp.components;

	var LABELS = {
		booking: 'Modulo di prenotazione completo',
		calendar: 'Calendario disponibilità',
		search: 'Ricerca date (compatta)'
	};

	wp.blocks.registerBlockType('cvm/booking', {
		apiVersion: 2,
		title: 'Prenotazione Casa Volterra',
		description: 'Calendario, preventivo e pagamento con Stripe.',
		icon: 'calendar-alt',
		category: 'widgets',
		keywords: ['prenota', 'booking', 'calendario', 'casa volterra'],
		attributes: {
			widget: { type: 'string', default: 'booking' },
			lang: { type: 'string', default: '' },
			months: { type: 'number', default: 0 },
			layout: { type: 'string', default: '' }
		},
		supports: { html: false, align: ['wide', 'full'] },
		edit: function (props) {
			var a = props.attributes;
			var set = function (k) { return function (v) { var o = {}; o[k] = v; props.setAttributes(o); }; };
			var blockProps = be.useBlockProps ? be.useBlockProps({ className: 'cvm-block-placeholder' }) : { className: 'cvm-block-placeholder' };
			return el('div', blockProps,
				el(be.InspectorControls, null,
					el(C.PanelBody, { title: 'Impostazioni', initialOpen: true },
						el(C.SelectControl, {
							label: 'Cosa mostrare',
							value: a.widget,
							options: [
								{ label: LABELS.booking, value: 'booking' },
								{ label: LABELS.calendar, value: 'calendar' },
								{ label: LABELS.search, value: 'search' }
							],
							onChange: set('widget')
						}),
						el(C.SelectControl, {
							label: 'Lingua',
							value: a.lang,
							options: [
								{ label: 'Come il sito', value: '' },
								{ label: 'Italiano', value: 'it' },
								{ label: 'English', value: 'en' }
							],
							onChange: set('lang')
						}),
						a.widget !== 'search' ? el(C.RangeControl, {
							label: 'Mesi visibili (0 = come in impostazioni)',
							value: a.months,
							min: 0,
							max: 3,
							onChange: set('months')
						}) : null,
						a.widget === 'booking' ? el(C.SelectControl, {
							label: 'Disposizione',
							value: a.layout,
							options: [
								{ label: 'Come in impostazioni', value: '' },
								{ label: 'Calendario a sinistra, riepilogo a destra', value: 'horizontal' },
								{ label: 'Tutto in colonna', value: 'vertical' },
								{ label: 'Compatto', value: 'compact' }
							],
							onChange: set('layout')
						}) : null
					)
				),
				el('div', { style: { border: '1px dashed #c3c4c7', borderRadius: '10px', padding: '24px', textAlign: 'center', background: '#faf8f5' } },
					el('div', { style: { fontSize: '28px', lineHeight: 1 } }, '🗓️'),
					el('strong', { style: { display: 'block', marginTop: '8px' } }, 'Prenotazione Casa Volterra'),
					el('span', { style: { color: '#646970' } }, LABELS[a.widget] || LABELS.booking),
					el('p', { style: { color: '#646970', fontSize: '12px', margin: '8px 0 0' } }, 'Aspetto, testi e regole si cambiano in Casa Volterra → Prenotazione diretta.')
				)
			);
		},
		save: function () { return null; }
	});
})(window.wp);
