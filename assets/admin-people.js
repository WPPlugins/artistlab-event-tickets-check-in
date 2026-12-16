/* ArtistLab Event Tickets: Speakers & organisers (list, editor with photo picker and live card). */
(function () {
	'use strict';
	var C = window.BFES_PEOPLE || {};
	var each = function (list, fn) { Array.prototype.forEach.call(list, fn); };
	var esc = function (s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; };

	/* ---------------------------------------------------------------- list */
	var all = document.querySelector('[data-all]');
	if (all) {
		all.addEventListener('change', function () { each(document.querySelectorAll('.bfes-ppl-rows input[name="ids[]"]'), function (c) { c.checked = all.checked; }); });
	}
	each(document.querySelectorAll('form[data-confirm]'), function (f) {
		f.addEventListener('submit', function (e) { if (!window.confirm(C.confirm)) { e.preventDefault(); } });
	});
	var bulk = document.querySelector('form[data-bulk]');
	if (bulk) {
		bulk.addEventListener('submit', function (e) {
			var sub = e.submitter;
			if (sub && sub.getAttribute('form')) { return; } // A row's Delete button (its own form).
			if (!bulk.querySelector('input[name="ids[]"]:checked') || !bulk.elements['do'].value) { e.preventDefault(); return; }
			if (bulk.elements['do'].value === 'delete' && !window.confirm(C.confirm)) { e.preventDefault(); }
		});
	}

	/* ---------------------------------------------------------------- editor */
	var form = document.getElementById('bfes-person-form');
	if (!form) { return; }
	var idIn = form.querySelector('[data-photo-id]'), img = form.querySelector('[data-photo-img]'), empty = form.querySelector('[data-photo-empty]'), rm = form.querySelector('[data-photo-remove]');
	var frame = null;
	form.querySelector('[data-photo-pick]').addEventListener('click', function () {
		if (!window.wp || !wp.media) { return; }
		if (!frame) {
			frame = wp.media({ title: C.choose, button: { text: C.use }, library: { type: 'image' }, multiple: false });
			frame.on('select', function () {
				var a = frame.state().get('selection').first().toJSON();
				var url = (a.sizes && (a.sizes.medium || a.sizes.thumbnail || a.sizes.full) || a).url;
				idIn.value = a.id; img.src = url; img.hidden = false; if (empty) { empty.hidden = true; } rm.hidden = false; card();
			});
		}
		frame.open();
	});
	rm.addEventListener('click', function () { idIn.value = ''; img.hidden = true; img.removeAttribute('src'); if (empty) { empty.hidden = false; } rm.hidden = true; card(); });

	var val = function (name) { var el = form.elements[name]; return el ? el.value.trim() : ''; };
	function card() {
		var name = val('name') || '…', line = [val('job_title'), val('company')].filter(Boolean).join(' · ');
		var initials = name.split(/\s+/).filter(Boolean); initials = ((initials[0] || '').charAt(0) + (initials.length > 1 ? initials[initials.length - 1].charAt(0) : '')).toUpperCase();
		var links = '';
		if (val('website')) { links += '<span>' + esc(C.website) + '</span>'; }
		Object.keys(C.social || {}).forEach(function (k) { if (val('social[' + k + ']')) { links += '<span>' + esc(C.social[k]) + '</span>'; } });
		var bio = window.tinymce && tinymce.get('bfesbio') ? tinymce.get('bfesbio').getContent({ format: 'text' }).trim() : val('bio');
		form.querySelector('[data-card]').innerHTML =
			(img && !img.hidden && img.getAttribute('src') ? '<img class="bfes-ppl-pv__photo" src="' + esc(img.getAttribute('src')) + '" alt="">' : '<span class="bfes-ppl-pv__photo is-initials">' + esc(initials) + '</span>') +
			'<p class="bfes-ppl-pv__name">' + esc(name) + '</p>' + (line ? '<p class="bfes-ppl-pv__line">' + esc(line) + '</p>' : '') +
			(val('short') ? '<p class="bfes-ppl-pv__short">' + esc(val('short')) + '</p>' : '') +
			(bio ? '<p class="bfes-ppl-pv__more">' + esc(C.more + ' ' + name.split(' ')[0]) + ' ›</p>' : '') +
			(links ? '<p class="bfes-ppl-pv__links">' + links + '</p>' : '');
	}
	form.addEventListener('input', card);
	form.addEventListener('change', card);
	setTimeout(function () {
		if (window.tinymce && tinymce.get('bfesbio')) { tinymce.get('bfesbio').on('keyup change', card); }
	}, 800);
	card();
})();
