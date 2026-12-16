/* ArtistLab Event Tickets: the event editor (live preview, checklist, sections, poster, tickets, programme, place). */
(function () {
	'use strict';
	var form = document.getElementById('bfes-event-form');
	if (!form) { return; }
	var A = window.BFES_ADMIN || {};
	var $ = function (s, el) { return (el || form).querySelector(s); };
	var $$ = function (s, el) { return Array.prototype.slice.call((el || form).querySelectorAll(s)); };
	var dirty = false;
	var val = function (sel) { var el = $(sel); return el ? el.value.trim() : ''; };

	/* ---------------------------------------------------------------- live preview and checklist */
	var euro = function (cents) { return (cents / 100).toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ' €'; };
	var cents = function (s) { s = String(s || '').replace(/[^\d,.]/g, ''); if (s.indexOf(',') >= 0) { s = s.replace(/\./g, '').replace(',', '.'); } return Math.round(parseFloat(s || '0') * 100) || 0; };
	function when() {
		var d = val('#bfes-sd'), st = val('#bfes-st'), et = val('#bfes-et');
		if (!d) { return A.noDate || ''; }
		var day = new Date(d + 'T12:00:00');
		var txt = day.toLocaleDateString(A.locale || undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
		return txt + (st ? ' · ' + st + (et ? '–' + et : '') : '');
	}
	function where() {
		var m = ($('input[name=mode]:checked') || {}).value || 'venue';
		var place = [val('#bfes-venue'), val('#bfes-city')].filter(Boolean).join(', ');
		if (m === 'online') { return A.online || 'Online'; }
		if (m === 'hybrid') { return (place || A.noPlace) + ' + ' + (A.online || 'Online'); }
		return place || A.noPlace || '';
	}
	function tickets() {
		return $$('[data-ticket]', list).map(function (c) {
			return { name: c.querySelector('input[name$="[name]"]').value.trim(), price: cents(c.querySelector('input[name$="[price]"]').value) };
		}).filter(function (t) { return t.name; });
	}
	function render() {
		var title = val('#bfes-title') || A.untitled;
		$$('[data-pv-title], [data-live-title]', document).forEach(function (el) { el.textContent = title; });
		$$('[data-pv-when]', document).forEach(function (el) { el.textContent = when(); });
		$$('[data-pv-where]', document).forEach(function (el) { el.textContent = where(); });
		var t = tickets(), price = document.querySelector('[data-pv-price]'), type = document.querySelector('[data-pv-type]');
		if (!t.length) { price.textContent = A.noTickets; }
		else {
			var low = Math.min.apply(null, t.map(function (x) { return x.price; }));
			price.textContent = low === 0 ? (t.every(function (x) { return x.price === 0; }) ? A.free : (A.from || '').replace('%s', A.free)) : (A.from || '').replace('%s', euro(low));
		}
		type.textContent = t.length ? t[0].name : '—';
		var m = ($('input[name=mode]:checked') || {}).value || 'venue';
		var checks = {
			title: !!val('#bfes-title'),
			date: !!val('#bfes-sd') && !!val('#bfes-st'),
			place: m === 'online' ? !!val('#bfes-url') : !!val('#bfes-venue'),
			tickets: t.length > 0
		};
		Object.keys(checks).forEach(function (k) { var li = document.querySelector('[data-check="' + k + '"]'); if (li) { li.classList.toggle('is-done', checks[k]); } });
	}
	form.addEventListener('input', function () { dirty = true; render(); });
	form.addEventListener('change', render);

	/* ---------------------------------------------------------------- sections: highlight the one in view */
	var navs = $$('[data-nav]', document);
	if ('IntersectionObserver' in window) {
		var io = new IntersectionObserver(function (entries) {
			entries.forEach(function (e) {
				if (e.isIntersecting) { navs.forEach(function (a) { a.classList.toggle('is-here', a.getAttribute('data-nav') === e.target.getAttribute('data-sec')); }); }
			});
		}, { rootMargin: '-30% 0px -60% 0px' });
		$$('[data-sec]').forEach(function (s) { io.observe(s); });
	}

	// Everything uploaded from this screen is marked, so the plugin makes it smaller (see BFES_Media).
	if (window.wp && wp.Uploader && wp.Uploader.defaults) {
		wp.Uploader.defaults.multipart_params = wp.Uploader.defaults.multipart_params || {};
		wp.Uploader.defaults.multipart_params.bfes_media = 1;
	}
	function upload(f) {
		return fetch(A.mediaUrl, { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': A.restNonce, 'Content-Disposition': 'attachment; filename="' + encodeURIComponent(f.name) + '"', 'Content-Type': f.type }, body: f })
			.then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message || 'upload'); } return d; }); });
	}
	var fill = function (s, a, b) { return s.replace('%1$s', a).replace('%2$s', b); };

	/* ---------------------------------------------------------------- photo lists (gallery, venue photos) */
	$$('[data-gallery]').forEach(function (g) {
		var input = g.querySelector('input[type=hidden]'), ul = g.querySelector('ul'), add = g.querySelector('[data-gallery-add]'), busy = g.querySelector('.bfes-gal__busy'), frame, dragged;
		function sync() { input.value = $$('li', ul).map(function (li) { return li.getAttribute('data-id'); }).join(','); dirty = true; }
		function addItem(id, thumb, note) {
			if (ul.querySelector('li[data-id="' + id + '"]')) { return; }
			var li = document.createElement('li');
			li.className = 'bfes-gal__item'; li.setAttribute('data-id', id); li.draggable = true; if (note) { li.title = note; }
			var im = document.createElement('img'); im.alt = ''; im.src = thumb; li.appendChild(im);
			if (note) { var sm = document.createElement('small'); sm.textContent = note; li.appendChild(sm); }
			var b = document.createElement('button'); b.type = 'button'; b.setAttribute('data-gallery-remove', ''); b.textContent = '×'; b.setAttribute('aria-label', A.removePhoto); li.appendChild(b);
			ul.appendChild(li);
		}
		function pick() {
			if (!window.wp || !wp.media) { return; }
			frame = frame || wp.media({ title: A.choosePhotos, button: { text: A.usePhotos }, library: { type: 'image' }, multiple: 'add' });
			frame.off('select').on('select', function () {
				frame.state().get('selection').each(function (m) { var a = m.toJSON(); addItem(a.id, (a.sizes && (a.sizes.thumbnail || a.sizes.medium || a.sizes.full) || a).url, a.bfesNote || ''); });
				sync();
			});
			frame.open();
		}
		add.addEventListener('click', pick);
		add.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); } });
		['dragenter', 'dragover'].forEach(function (t) { add.addEventListener(t, function (e) { e.preventDefault(); add.classList.add('is-over'); }); });
		['dragleave', 'drop'].forEach(function (t) { add.addEventListener(t, function () { add.classList.toggle('is-over', false); }); });
		add.addEventListener('drop', function (e) {
			e.preventDefault();
			var files = Array.prototype.filter.call(e.dataTransfer.files || [], function (f) { return /^image\//.test(f.type); });
			if (!files.length) { window.alert(A.notImage); return; }
			busy.hidden = false;
			var n = 0;
			files.reduce(function (p, f) {
				return p.then(function () {
					busy.textContent = fill(A.uploading, ++n, files.length);
					return upload(f).then(function (d) { var s = d.media_details && d.media_details.sizes; addItem(d.id, (s && (s.thumbnail || s.medium || s.full) || {}).source_url || d.source_url, ''); sync(); });
				});
			}, Promise.resolve()).catch(function (err) { window.alert(A.uploadFailed + ' ' + err.message); }).then(function () { busy.hidden = true; });
		});
		ul.addEventListener('click', function (e) { var b = e.target.closest('[data-gallery-remove]'); if (b) { ul.removeChild(b.closest('li')); sync(); } });
		// Reorder by dragging.
		ul.addEventListener('dragstart', function (e) { dragged = e.target.closest('li'); if (dragged) { e.dataTransfer.effectAllowed = 'move'; dragged.classList.add('is-dragging'); } });
		ul.addEventListener('dragend', function () { if (dragged) { dragged.classList.toggle('is-dragging', false); dragged = null; sync(); } });
		ul.addEventListener('dragover', function (e) {
			if (!dragged) { return; }
			e.preventDefault();
			var over = e.target.closest('li');
			if (over && over !== dragged) { var r = over.getBoundingClientRect(); ul.insertBefore(dragged, (e.clientX - r.left) > r.width / 2 ? over.nextSibling : over); }
		});
	});

	/* ---------------------------------------------------------------- video: upload or link */
	(function () {
		var v = $('[data-video]');
		if (!v) { return; }
		var input = v.querySelector('input[name=video]'), box = v.querySelector('.bfes-vid__file'), player = box.querySelector('video'), note = box.querySelector('[data-video-note]'), add = v.querySelector('[data-video-add]'), busy = v.querySelector('.bfes-gal__busy'), frame;
		function set(id, url, n) { input.value = id || 0; player.src = url || ''; note.textContent = n || ''; box.hidden = !id; add.hidden = !!id; dirty = true; }
		function pick() {
			if (!window.wp || !wp.media) { return; }
			frame = frame || wp.media({ title: A.chooseVideo, button: { text: A.useVideo }, library: { type: 'video' }, multiple: false });
			frame.off('select').on('select', function () { var a = frame.state().get('selection').first().toJSON(); set(a.id, a.url, a.bfesNote || ''); });
			frame.open();
		}
		add.addEventListener('click', pick);
		add.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); } });
		['dragenter', 'dragover'].forEach(function (t) { add.addEventListener(t, function (e) { e.preventDefault(); add.classList.add('is-over'); }); });
		['dragleave', 'drop'].forEach(function (t) { add.addEventListener(t, function () { add.classList.toggle('is-over', false); }); });
		add.addEventListener('drop', function (e) {
			e.preventDefault();
			var f = e.dataTransfer && e.dataTransfer.files[0];
			if (!f || !/^video\//.test(f.type)) { window.alert(A.notVideo); return; }
			busy.hidden = false; busy.textContent = A.uploadingOne;
			upload(f).then(function (d) { set(d.id, d.source_url, ''); }).catch(function (err) { window.alert(A.uploadFailed + ' ' + err.message); }).then(function () { busy.hidden = true; });
		});
		v.querySelector('[data-video-remove]').addEventListener('click', function () { set(0); });
	})();

	/* ---------------------------------------------------------------- poster: choose or drop */
	var box = $('[data-poster]');
	var poster = $('input[name=thumbnail]'), img = $('.bfes-drop__img'), del = $('[data-poster-remove]'), busy = $('.bfes-drop__busy'), pv = document.querySelector('[data-pv-poster]'), frame;
	function setPoster(id, url) {
		poster.value = id || 0;
		img.innerHTML = '';
		if (id) { var el = document.createElement('img'); el.src = url; el.alt = ''; img.appendChild(el); }
		pv.style.backgroundImage = id ? 'url("' + url + '")' : '';
		box.classList.toggle('has-image', !!id);
		del.hidden = !id;
		dirty = true;
	}
	function pick() {
		if (!window.wp || !wp.media) { return; }
		frame = frame || wp.media({ title: A.choosePoster, button: { text: A.usePoster }, library: { type: 'image' }, multiple: false });
		frame.off('select').on('select', function () {
			var a = frame.state().get('selection').first().toJSON();
			setPoster(a.id, (a.sizes && (a.sizes.medium_large || a.sizes.large || a.sizes.full) || a).url);
		});
		frame.open();
	}
	box.addEventListener('click', pick);
	box.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); } });
	del.addEventListener('click', function () { setPoster(0); });
	['dragenter', 'dragover'].forEach(function (t) { box.addEventListener(t, function (e) { e.preventDefault(); box.classList.add('is-over'); }); });
	['dragleave', 'drop'].forEach(function (t) { box.addEventListener(t, function () { box.classList.remove('is-over'); }); });
	box.addEventListener('drop', function (e) {
		e.preventDefault();
		var f = e.dataTransfer && e.dataTransfer.files[0];
		if (!f || !/^image\//.test(f.type)) { window.alert(A.notImage); return; }
		busy.hidden = false;
		upload(f)
			.then(function (d) { var s = d.media_details && d.media_details.sizes; setPoster(d.id, (s && (s.medium_large || s.large || s.full) || {}).source_url || d.source_url); })
			.catch(function (err) { window.alert(A.uploadFailed + ' ' + err.message); })
			.then(function () { busy.hidden = true; });
	});

	/* ---------------------------------------------------------------- tickets */
	var list = $('[data-tickets]'), tpl = document.getElementById('bfes-ticket-template'), empty = $('[data-ticket-empty]');
	var next = $$('[data-ticket]', list).length + 100;
	function refreshTickets() { empty.hidden = $$('[data-ticket]', list).length > 0; render(); }
	$$('[data-ticket-add]').forEach(function (b) {
		b.addEventListener('click', function () {
			list.insertAdjacentHTML('beforeend', tpl.innerHTML.replace(/__i__/g, String(next++)));
			var card = list.lastElementChild;
			if (b.getAttribute('data-ticket-add') === 'free') {
				card.querySelector('input[name$="[name]"]').value = A.freeName;
				card.querySelector('input[name$="[price]"]').value = '0';
			}
			refreshTickets();
			card.querySelector('input[name$="[name]"]').focus();
			dirty = true;
		});
	});
	list.addEventListener('click', function (e) {
		var b = e.target.closest('[data-ticket-remove]');
		if (!b) { return; }
		var card = b.closest('[data-ticket]');
		if (card.hasAttribute('data-has-sales') && !window.confirm(A.removeTicket)) { return; }
		card.remove();
		refreshTickets();
		dirty = true;
	});

	/* ---------------------------------------------------------------- programme */
	var prog = $('[data-prog]'), ptpl = document.getElementById('bfes-prog-template'), pempty = $('[data-prog-empty]');
	var pn = $$('[data-prog-row]', prog).length + 100;
	function refreshProg() { pempty.hidden = $$('[data-prog-row]', prog).length > 0; }
	$('[data-prog-add]').addEventListener('click', function () {
		prog.insertAdjacentHTML('beforeend', ptpl.innerHTML.replace(/__i__/g, String(pn++)));
		refreshProg();
		prog.lastElementChild.querySelector('input').focus();
		dirty = true;
	});
	prog.addEventListener('click', function (e) {
		var b = e.target.closest('[data-prog-remove]');
		if (b) { b.closest('[data-prog-row]').remove(); refreshProg(); dirty = true; }
	});

	/* ---------------------------------------------------------------- repeats */
	var rep = $('[data-repeat]');
	if (rep) {
		var freq = $('[data-rep-freq]', rep);
		var repShow = function () {
			var f = freq.value;
			$('[data-rep-on]', rep).hidden = !f;
			$$('[data-rep-unit]', rep).forEach(function (el) { el.hidden = el.getAttribute('data-rep-unit') !== f; });
			$$('[data-rep-show]', rep).forEach(function (el) { el.hidden = el.getAttribute('data-rep-show') !== f; });
		};
		freq.addEventListener('change', repShow);
		repShow();
		rep.addEventListener('change', function (e) { // Typing an end date or a number picks that way of ending.
			var n = e.target.name;
			if (n === 'repeat[until]' || n === 'repeat[count]') { $('input[name="repeat[ends]"][value=' + (n === 'repeat[until]' ? 'until' : 'count') + ']', rep).checked = true; }
		});
	}

	/* ---------------------------------------------------------------- FAQ */
	var faqs = $('[data-faqs]'), ftpl = document.getElementById('bfes-faq-template'), fempty = $('[data-faq-empty]');
	if (faqs && ftpl) {
		var fn = $$('[data-faq-row]', faqs).length + 100;
		var refreshFaq = function () { fempty.hidden = $$('[data-faq-row]', faqs).length > 0; };
		$('[data-faq-add]').addEventListener('click', function () {
			faqs.insertAdjacentHTML('beforeend', ftpl.innerHTML.replace(/__i__/g, String(fn++)));
			refreshFaq();
			faqs.lastElementChild.querySelector('input').focus();
			dirty = true;
		});
		faqs.addEventListener('click', function (e) {
			var row = e.target.closest('[data-faq-row]');
			if (!row) { return; }
			if (e.target.closest('[data-faq-remove]')) { faqs.removeChild(row); refreshFaq(); dirty = true; }
			if (e.target.closest('[data-faq-up]') && row.previousElementSibling) { faqs.insertBefore(row, row.previousElementSibling); dirty = true; }
		});
	}

	/* ---------------------------------------------------------------- checkout questions */
	var qs = $('[data-qs]'), qtpl = document.getElementById('bfes-q-template'), qempty = $('[data-qs-empty]');
	if (qs && qtpl) {
		var qn = $$('[data-q-row]', qs).length + 100;
		var refreshQs = function () { qempty.hidden = $$('[data-q-row]', qs).length > 0; };
		$('[data-q-add]').addEventListener('click', function () {
			qs.insertAdjacentHTML('beforeend', qtpl.innerHTML.replace(/__i__/g, String(qn++)));
			refreshQs();
			qs.lastElementChild.querySelector('input:not([type=hidden])').focus();
			dirty = true;
		});
		qs.addEventListener('click', function (e) {
			var row = e.target.closest('[data-q-row]');
			if (!row) { return; }
			if (e.target.closest('[data-q-remove]')) { qs.removeChild(row); refreshQs(); dirty = true; }
			if (e.target.closest('[data-q-up]') && row.previousElementSibling) { qs.insertBefore(row, row.previousElementSibling); dirty = true; }
		});
		qs.addEventListener('change', function (e) {
			if (e.target.matches('[data-q-type]')) {
				var opts = e.target.closest('[data-q-row]').querySelector('[data-q-options]');
				opts.hidden = ['choice', 'multi'].indexOf(e.target.value) < 0;
				if (!opts.hidden) { opts.querySelector('textarea').focus(); }
			}
		});
	}

	/* ---------------------------------------------------------------- at a venue / online / both */
	function mode() {
		var m = ($('input[name=mode]:checked') || {}).value || 'venue';
		$$('[data-show]').forEach(function (el) { el.hidden = el.getAttribute('data-show').split(' ').indexOf(m) < 0; });
	}
	$$('input[name=mode]').forEach(function (r) { r.addEventListener('change', mode); });
	mode();
	render();

	/* ---------------------------------------------------------------- unsaved changes */
	form.addEventListener('submit', function () { dirty = false; });
	window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
})();
