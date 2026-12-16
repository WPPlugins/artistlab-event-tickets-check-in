/* ArtistLab Event Tickets blocks for the block editor (no build step). Each block's settings sit in the sidebar; the canvas shows
   the real output (server-side render), so it looks exactly like the published page. */
(function (wp) {
	'use strict';
	if (!wp || !wp.blocks || !wp.element) { return; }
	var el = wp.element.createElement, useState = wp.element.useState, useEffect = wp.element.useEffect;
	var be = wp.blockEditor || wp.editor, C = wp.components, T = window.BFES_BLOCKS || {};
	var SSR = wp.serverSideRender;
	var ICON = el('svg', { viewBox: '0 0 24 24', width: 24, height: 24 }, el('path', { d: 'M4 7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4V7z', fill: 'none', stroke: 'currentColor', strokeWidth: 1.6 }), el('path', { d: 'M14 5v12', stroke: 'currentColor', strokeWidth: 1.6, strokeDasharray: '2 2' }));

	/* events and categories for the pickers (loaded once) */
	var cache = {};
	function useList(path, map) {
		var s = useState(cache[path] || null), list = s[0], set = s[1];
		useEffect(function () {
			if (cache[path]) { return; }
			wp.apiFetch({ path: path }).then(function (r) { cache[path] = map(r); set(cache[path]); }).catch(function () { cache[path] = []; set([]); });
		}, []);
		return list || [];
	}
	function useEvents() {
		return useList('/wp/v2/bfes_event?per_page=100&context=edit&status=publish,future,draft&_fields=id,title', function (r) { return r.map(function (e) { return { value: String(e.id), label: (e.title && (e.title.raw || e.title.rendered)) || '#' + e.id }; }); });
	}
	function useCats() {
		return useList('/wp/v2/bfes_category?per_page=100&_fields=slug,name', function (r) { return r.map(function (c) { return { value: c.slug, label: c.name }; }); });
	}
	function eventSelect(props, key, first) {
		var events = useEvents();
		return el(C.SelectControl, { label: T.event, value: String(props.attributes[key] || 0), options: [{ value: '0', label: first }].concat(events), onChange: function (v) { var o = {}; o[key] = Number(v); props.setAttributes(o); } });
	}

	function preview(name, props) {
		return el('div', be.useBlockProps ? be.useBlockProps({ className: 'bfes-block-preview' }) : { className: 'bfes-block-preview' },
			el(SSR, { block: 'event-suite/' + name, attributes: props.attributes, urlQueryArgs: { post_id: (wp.data && wp.data.select('core/editor') && wp.data.select('core/editor').getCurrentPostId()) || 0 } }));
	}

	function block(name, title, desc, settings) {
		wp.blocks.registerBlockType('event-suite/' + name, {
			apiVersion: 2, title: title, description: desc, category: 'event-suite', icon: ICON, keywords: ['event', 'tickets', 'artistlab'],
			supports: { html: false, align: ['wide', 'full'] },
			edit: function (props) {
				return el(wp.element.Fragment, null,
					el(be.InspectorControls, null, el(C.PanelBody, { title: title, initialOpen: true }, settings(props))),
					preview(name, props));
			},
			save: function () { return null; }
		});
	}

	block('events', T.events, T.eventsDesc, function (p) {
		var a = p.attributes, cats = useCats();
		return [
			el(C.SelectControl, { key: 'w', label: T.when, value: a.when, options: [{ value: 'upcoming', label: T.upcoming }, { value: 'past', label: T.past }], onChange: function (v) { p.setAttributes({ when: v }); } }),
			el(C.TextControl, { key: 'c', label: T.city, value: a.city, onChange: function (v) { p.setAttributes({ city: v }); } }),
			el(C.SelectControl, { key: 'k', label: T.category, value: a.category, options: [{ value: '', label: T.all }].concat(cats), onChange: function (v) { p.setAttributes({ category: v }); } }),
			el(C.RangeControl, { key: 'l', label: T.limit, value: a.limit, min: 1, max: 48, onChange: function (v) { p.setAttributes({ limit: v || 12 }); } })
		];
	});
	block('tickets', T.tickets, T.ticketsDesc, function (p) { return eventSelect(p, 'id', T.thisEvent); });
	block('button', T.button, T.buttonDesc, function (p) {
		var a = p.attributes;
		return [
			el('div', { key: 'e' }, eventSelect(p, 'id', T.thisEvent)),
			el(C.TextControl, { key: 'l', label: T.label, placeholder: T.labelPh, value: a.label, onChange: function (v) { p.setAttributes({ label: v }); } }),
			el(C.SelectControl, { key: 'a', label: T.align, value: a.align, options: [{ value: '', label: '—' }, { value: 'left', label: T.left }, { value: 'center', label: T.center }, { value: 'right', label: T.right }], onChange: function (v) { p.setAttributes({ align: v }); } })
		];
	});
	block('speakers', T.speakers, T.speakersDesc, function (p) {
		var a = p.attributes;
		return [
			el('div', { key: 'e' }, eventSelect(p, 'event', T.allPeople)),
			el(C.SelectControl, { key: 'r', label: T.role, value: a.role, options: [{ value: 'speaker', label: T.speaker }, { value: 'organiser', label: T.organiser }], onChange: function (v) { p.setAttributes({ role: v }); } })
		];
	});
	block('calendar', T.calendar, T.calendarDesc, function (p) {
		var a = p.attributes, cats = useCats();
		return [
			el(C.SelectControl, { key: 'k', label: T.category, value: a.category, options: [{ value: '', label: T.all }].concat(cats), onChange: function (v) { p.setAttributes({ category: v }); } }),
			el(C.TextControl, { key: 'c', label: T.city, value: a.city, onChange: function (v) { p.setAttributes({ city: v }); } })
		];
	});
})(window.wp);
