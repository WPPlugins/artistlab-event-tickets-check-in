/* ArtistLab Event Tickets: event editor, section "People": pick speakers and organisers, order them, add new ones. */
(function () {
	'use strict';
	var C = window.BFES_EVENT_PEOPLE;
	var tpl = document.getElementById('bfes-pp-row');
	if (!C || !tpl) { return; }
	var esc = function (s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; };
	var api = function (path, opts) {
		opts = opts || {};
		opts.headers = { 'Content-Type': 'application/json', 'X-WP-Nonce': C.nonce };
		opts.credentials = 'same-origin'; opts.cache = 'no-store';
		return fetch(C.api + path, opts).then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message || 'Error'); } return d; }); });
	};

	Array.prototype.forEach.call(document.querySelectorAll('[data-people]'), function (box) {
		var which = box.getAttribute('data-people'), role = box.getAttribute('data-role');
		var list = box.querySelector('[data-chosen]'), input = box.querySelector('[data-search]'), results = box.querySelector('[data-results]');
		var timer = null, found = [];

		function chosen() { return Array.prototype.map.call(list.querySelectorAll('[data-id]'), function (li) { return li.getAttribute('data-id'); }); }
		function changed() { list.dispatchEvent(new Event('input', { bubbles: true })); } // The editor's checklist and preview listen to input.
		function add(p) {
			if (chosen().indexOf(String(p.id)) >= 0) { return; }
			var li = tpl.content.firstElementChild.cloneNode(true);
			li.setAttribute('data-id', p.id);
			var hid = li.querySelector('input'); hid.name = which + '[]'; hid.value = p.id;
			li.querySelector('[data-name]').textContent = p.name;
			li.querySelector('[data-line]').textContent = p.line || '';
			var av = li.querySelector('.bfes-pp__av');
			av.innerHTML = p.photo ? '<img src="' + esc(p.photo) + '" alt="">' : esc((p.name || '?').charAt(0).toUpperCase());
			list.appendChild(li);
			input.value = ''; results.hidden = true; changed();
		}
		function show(q) {
			var mine = chosen();
			var html = found.filter(function (p) { return mine.indexOf(String(p.id)) < 0; }).map(function (p, i) {
				return '<li><button type="button" data-pick="' + i + '"><span class="bfes-pp__av">' + (p.photo ? '<img src="' + esc(p.photo) + '" alt="">' : esc(p.name.charAt(0).toUpperCase())) + '</span><span><strong>' + esc(p.name) + '</strong><small>' + esc(p.line || '') + '</small></span></button></li>';
			}).join('');
			if (q && !found.some(function (p) { return p.name.toLowerCase() === q.toLowerCase(); })) {
				html += '<li><button type="button" data-create><span class="bfes-pp__av">+</span><span><strong>' + esc(C.create.replace('%s', q)) + '</strong><small>' + esc(role === 'organiser' ? C.asOrganiser : C.asSpeaker) + '</small></span></button></li>';
			}
			results.innerHTML = html; results.hidden = !html;
		}
		function search() {
			var q = input.value.trim();
			api('people?search=' + encodeURIComponent(q)).then(function (d) { found = d; show(q); }).catch(function () {});
		}
		input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(search, 200); });
		input.addEventListener('focus', search);
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') { e.preventDefault(); var first = results.querySelector('button'); if (first) { first.click(); } }
			if (e.key === 'Escape') { results.hidden = true; }
		});
		document.addEventListener('click', function (e) { if (!box.contains(e.target)) { results.hidden = true; } });
		results.addEventListener('click', function (e) {
			var b = e.target.closest('button'); if (!b) { return; }
			if (b.hasAttribute('data-create')) {
				b.disabled = true;
				api('people', { method: 'POST', body: JSON.stringify({ name: input.value.trim(), role: role }) }).then(add).catch(function (er) { window.alert(er.message); b.disabled = false; });
				return;
			}
			var mine = chosen();
			add(found.filter(function (p) { return mine.indexOf(String(p.id)) < 0; })[parseInt(b.getAttribute('data-pick'), 10)]);
		});
		list.addEventListener('click', function (e) {
			var li = e.target.closest('li'); if (!li) { return; }
			if (e.target.closest('[data-pp-remove]')) { li.remove(); changed(); }
			if (e.target.closest('[data-pp-up]') && li.previousElementSibling) { list.insertBefore(li, li.previousElementSibling); changed(); }
			if (e.target.closest('[data-pp-down]') && li.nextElementSibling) { list.insertBefore(li.nextElementSibling, li); changed(); }
		});
	});
})();
