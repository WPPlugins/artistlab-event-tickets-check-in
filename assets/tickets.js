/* ArtistLab Event Tickets: ticket selector. Loads live stock, lets people choose, reserves for 15 minutes. */
(function () {
	'use strict';
	if (!window.BFES || !window.fetch) { return; }
	var t = BFES.i18n;
	var esc = function (s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; };
	var fmt = function (s, v) { return s.replace('%s', v).replace('%d', v); };
	var api = function (path, opts) {
		opts = opts || {};
		opts.headers = { 'Content-Type': 'application/json' };
		opts.credentials = 'same-origin';
		opts.cache = 'no-store';
		return fetch(BFES.api + path, opts).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (d) { if (!r.ok) { var e = new Error(d.message || t.error); e.data = d; throw e; } return d; });
		});
	};
	/* Amount in the currency's own style ("1.234,50 €", "£1,234.50"); '' for 0. */
	var euro = function (cents, cur) {
		if (cents === 0) { return ''; }
		var f = (BFES.money || {})[cur || 'EUR'] || { symbol: '€', before: false, decimal: ',', thousands: '.' };
		var p = (cents / 100).toFixed(2).split('.');
		var s = p[0].replace(/\B(?=(\d{3})+(?!\d))/g, f.thousands) + f.decimal + p[1];
		return f.before ? f.symbol + (/^[A-Za-z]+$/.test(f.symbol) ? ' ' : '') + s : s + ' ' + f.symbol;
	};
	var store = {
		get: function (k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } },
		set: function (k, v) { try { sessionStorage.setItem(k, v); } catch (e) {} },
		del: function (k) { try { sessionStorage.removeItem(k); } catch (e) {} }
	};

	function init(root) {
		var body = root.querySelector('.bfes-tickets__body');
		var eventId = root.getAttribute('data-event');
		var key = 'bfes_hold_' + eventId;
		var types = [];
		var qty = {};
		var waitlist = false, waitFor = 0, waitDone = null;
		var timer = null;

		function load() {
			api('events/' + eventId + '/tickets').then(function (d) {
				types = d.ticket_types || [];
				waitlist = !!d.waitlist;
				var token = store.get(key);
				if (token) { return showHold(token); }
				// A seating plan (ArtistLab Event Tickets Pro): its seat map takes over the box; it reserves with the chosen seats.
				if (d.seating && window.BFES_SEATING) {
					return window.BFES_SEATING(root, body, d, {
						api: api, esc: esc, money: euro, i18n: t, checkoutUrl: BFES.checkoutUrl,
						held: function (h) { store.set(key, h.token); document.dispatchEvent(new CustomEvent('bfes:add_to_cart', { detail: { event: eventId, total_cents: h.total_cents, currency: h.currency, count: (h.items || []).reduce(function (n, i) { return n + i.qty; }, 0), items: h.items } })); }
					});
				}
				render();
			}).catch(function () { body.innerHTML = '<p class="bfes-error">' + esc(t.error) + '</p>'; });
		}

		function stateText(tt) {
			if (tt.state === 'sold_out') { return t.soldOut; }
			if (tt.state === 'ended') { return t.ended; }
			if (tt.state === 'not_started') { return fmt(t.notStarted, new Date(tt.sale_start).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' })); }
			return '';
		}

		function render(error) {
			if (!types.length) { body.innerHTML = '<p class="bfes-muted">' + esc(t.none) + '</p>'; return; }
			var html = '';
			types.forEach(function (tt) {
				var q = qty[tt.id] || 0;
				html += '<div class="bfes-type' + ((qty[tt.id] || 0) > 0 ? ' is-picked' : '') + '" data-id="' + tt.id + '"><div><p class="bfes-type__name">' + esc(tt.name) + '</p>' +
					(tt.description ? '<p class="bfes-type__desc">' + esc(tt.description) + '</p>' : '') +
					'<p class="bfes-type__price">' + esc(tt.price) + '</p>' +
					(tt.left !== null && tt.state === 'on_sale' ? '<p class="bfes-type__note">' + esc(fmt(t.left, tt.left)) + '</p>' : '') +
					(tt.approval && tt.state === 'on_sale' ? '<p class="bfes-type__note bfes-type__note--request">' + esc(t.onRequest) + '</p>' : '') +
					(BFES.saleEnd && tt.sale_end && tt.state === 'on_sale' ? '<p class="bfes-type__note bfes-type__note--end">' + esc(fmt(t.saleEnds, new Date(tt.sale_end).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }))) + '</p>' : '') + '</div>';
				if (tt.state === 'on_sale') {
					html += '<div class="bfes-qty"><button type="button" data-step="-1" aria-label="' + esc(t.less + ': ' + tt.name) + '"' + (q <= 0 ? ' disabled' : '') + '>−</button>' +
						'<output aria-live="polite">' + q + '</output>' +
						'<button type="button" data-step="1" aria-label="' + esc(t.more + ': ' + tt.name) + '"' + (q >= tt.max ? ' disabled' : '') + '>+</button></div>';
				} else if (tt.state === 'sold_out' && waitlist) {
					html += '<span class="bfes-type__state">' + esc(stateText(tt)) + '<button type="button" class="bfes-wl__open" data-wait="' + tt.id + '"' + (waitFor === tt.id ? ' aria-expanded="true"' : ' aria-expanded="false"') + '>' + esc(t.wlJoin) + '</button></span>';
				} else {
					html += '<span class="bfes-type__state">' + esc(stateText(tt)) + '</span>';
				}
				html += '</div>';
			});
			var count = 0, total = 0;
			types.forEach(function (tt) { count += qty[tt.id] || 0; total += (qty[tt.id] || 0) * tt.price_cents; });
			html += '<div class="bfes-summary">' + (count ? '<span class="bfes-summary__total">' + esc(t.total) + '<strong>' + esc(euro(total, types[0].currency) || t.free) + '</strong></span>' : '<span class="bfes-summary__hint">' + esc(t.pick || '') + '</span>') +
				'<button type="button" class="bfes-btn" data-go' + (count ? '' : ' disabled') + '>' + esc(count ? t.continue : t.choose) + '</button></div>';
			if (error) { html += '<p class="bfes-error" role="alert">' + esc(error) + '</p>'; }
			var wt = waitFor && types.filter(function (x) { return x.id === waitFor; })[0];
			if (waitDone) {
				html += '<div class="bfes-wl is-done" role="status"><p><strong>' + esc(waitDone.message) + '</strong></p><p>' + esc(fmt(t.wlPos, waitDone.position)) + '</p></div>';
			} else if (wt) {
				var opts = ''; for (var n = Math.max(1, wt.min); n <= Math.max(wt.min, Math.min(10, wt.max || 10)); n++) { opts += '<option>' + n + '</option>'; }
				html += '<form class="bfes-wl" data-wl novalidate><p class="bfes-wl__title">' + esc(fmt(t.wlTitle, wt.name)) + '</p><p class="bfes-wl__hint">' + esc(t.wlHint) + '</p>' +
					'<div class="bfes-wl__row"><label><span>' + esc(t.wlName) + '</span><input name="name" autocomplete="name" required></label><label><span>' + esc(t.wlEmail) + '</span><input name="email" type="email" autocomplete="email" required></label><label class="bfes-wl__qty"><span>' + esc(t.wlQty) + '</span><select name="qty">' + opts + '</select></label></div>' +
					'<p class="bfes-wl__privacy">' + esc(t.wlPrivacy) + '</p><p class="bfes-error" role="alert" hidden></p><button type="submit" class="bfes-btn">' + esc(t.wlSend) + '</button></form>';
			}
			body.innerHTML = html;
			if (wt && !waitDone) { var f = body.querySelector('[data-wl] [name=name]'); if (f) { f.focus(); } }
		}

		body.addEventListener('click', function (e) {
			var b = e.target.closest('button');
			if (!b || b.disabled) { return; }
			if (b.hasAttribute('data-wait')) {
				var wid = Number(b.getAttribute('data-wait'));
				waitFor = waitFor === wid ? 0 : wid; waitDone = null; render(); return;
			}
			if (b.hasAttribute('data-step')) {
				var id = b.closest('.bfes-type').getAttribute('data-id');
				var tt = types.filter(function (x) { return String(x.id) === id; })[0];
				var q = qty[id] || 0, step = Number(b.getAttribute('data-step'));
				// From 0 the first press jumps to the minimum; below the minimum it goes back to 0.
				q = step > 0 ? (q === 0 ? tt.min : q + 1) : (q - 1 < tt.min ? 0 : q - 1);
				qty[id] = Math.max(0, Math.min(tt.max, q));
				render();
			} else if (b.hasAttribute('data-go')) {
				b.disabled = true;
				var items = {};
				Object.keys(qty).forEach(function (id) { if (qty[id] > 0) { items[id] = qty[id]; } });
				api('holds', { method: 'POST', body: JSON.stringify({ items: items }) }).then(function (h) {
					store.set(key, h.token);
					document.dispatchEvent(new CustomEvent('bfes:add_to_cart', { detail: { event: eventId, total_cents: h.total_cents, currency: h.currency, count: (h.items || []).reduce(function (n, i) { return n + i.qty; }, 0), items: h.items } }));
					if (BFES.checkoutUrl) { var go = function () { window.location.href = BFES.checkoutUrl + (BFES.checkoutUrl.indexOf('?') < 0 ? '?' : '&') + 'hold=' + h.token; }; if (window.BFES_TRACK) { setTimeout(go, 350); } else { go(); } return; }
					showHold(h.token, h);
				}).catch(function (err) {
					return api('events/' + eventId + '/tickets').then(function (d) { types = d.ticket_types || []; render(err.message); }).catch(function () { render(err.message); });
				});
			} else if (b.hasAttribute('data-cancel')) {
				var token = store.get(key);
				store.del(key);
				clearInterval(timer);
				api('holds/' + token, { method: 'DELETE' }).catch(function () {}).then(function () { qty = {}; load(); });
			}
		});

		body.addEventListener('submit', function (e) {
			var f = e.target.closest('[data-wl]'); if (!f) { return; }
			e.preventDefault();
			var err = f.querySelector('.bfes-error'), btn = f.querySelector('[type=submit]');
			btn.disabled = true; err.hidden = true;
			api('events/' + eventId + '/waitlist', { method: 'POST', body: JSON.stringify({ ticket_type: waitFor, name: f.elements.namedItem('name').value, email: f.elements.namedItem('email').value, qty: Number(f.elements.namedItem('qty').value) }) }).then(function (r) {
				waitDone = r; render();
			}).catch(function (x) { err.textContent = x.message; err.hidden = false; btn.disabled = false; });
		});

		function showHold(token, h) {
			var p = h ? Promise.resolve(h) : api('holds/' + token);
			return p.then(function (h) {
				var left = h.seconds_left;
				var items = h.items.map(function (i) { return '<li>' + esc(i.qty + ' × ' + i.name) + ' · ' + esc(i.subtotal) + '</li>'; }).join('');
				body.innerHTML = '<div class="bfes-held"><p><strong data-clock></strong></p><ul>' + items + '</ul><p>' + esc(t.total) + ': <strong>' + esc(h.total) + '</strong></p>' +
					(BFES.checkoutUrl ? '' : '<p class="bfes-muted">' + esc(t.checkoutSoon) + '</p>') + '<div class="bfes-held__actions">' +
					(BFES.checkoutUrl ? '<a class="bfes-btn" href="' + esc(BFES.checkoutUrl + (BFES.checkoutUrl.indexOf('?') < 0 ? '?' : '&') + 'hold=' + token) + '">' + esc(t.toCheckout) + '</a>' : '') +
					'<button type="button" class="bfes-btn bfes-btn--quiet" data-cancel>' + esc(t.cancel) + '</button></div></div>';
				var clock = body.querySelector('[data-clock]');
				var tick = function () {
					if (left <= 0) { clearInterval(timer); store.del(key); qty = {}; types.length ? render(t.expired) : load(); return; }
					clock.textContent = fmt(t.reserved, Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0'));
					left--;
				};
				clearInterval(timer);
				tick();
				timer = setInterval(tick, 1000);
			}).catch(function () { store.del(key); render(t.expired); });
		}

		load();
	}

	var go = function () { Array.prototype.forEach.call(document.querySelectorAll('.bfes-tickets[data-event]'), init); };
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', go); } else { go(); }
})();

/* ArtistLab Event Tickets: event photos open large (next / previous, arrow keys, Esc); YouTube / Vimeo and the map load on click. */
(function () {
	'use strict';
	document.addEventListener('click', function (e) {
		var play = e.target.closest('.bfes-video--embed');
		if (play && !play.querySelector('iframe')) {
			var f = document.createElement('iframe');
			f.src = play.getAttribute('data-embed');
			f.allow = 'autoplay; fullscreen; picture-in-picture';
			f.allowFullscreen = true;
			f.title = play.textContent.trim();
			play.innerHTML = '';
			play.appendChild(f);
			return;
		}
		var map = e.target.closest('.bfes-map__box');
		if (map && !map.querySelector('iframe')) {
			var m = document.createElement('iframe');
			m.src = map.getAttribute('data-embed');
			m.title = map.getAttribute('data-title') || '';
			m.loading = 'lazy';
			m.referrerPolicy = 'no-referrer-when-downgrade';
			map.innerHTML = '';
			map.classList.add('is-on');
			map.appendChild(m);
			return;
		}
		var a = e.target.closest('a[data-bfes-photo]');
		if (!a || typeof HTMLDialogElement === 'undefined') { return; }
		e.preventDefault();
		var list = Array.prototype.slice.call(a.closest('ul').querySelectorAll('a[data-bfes-photo]'));
		var i = list.indexOf(a);
		var d = document.createElement('dialog');
		d.className = 'bfes-lightbox';
		d.innerHTML = '<img alt=""><div class="bfes-lightbox__bar"><button type="button" data-p aria-label="Previous">‹</button><button type="button" data-c aria-label="Close">✕</button><button type="button" data-n aria-label="Next">›</button></div>';
		var img = d.querySelector('img');
		var show = function (k) { i = (k + list.length) % list.length; img.src = list[i].href; img.alt = (list[i].querySelector('img') || {}).alt || ''; };
		d.addEventListener('click', function (ev) {
			if (ev.target === d || ev.target.hasAttribute('data-c')) { d.close(); }
			else if (ev.target.hasAttribute('data-p')) { show(i - 1); }
			else if (ev.target.hasAttribute('data-n')) { show(i + 1); }
		});
		d.addEventListener('keydown', function (ev) { if (ev.key === 'ArrowLeft') { show(i - 1); } if (ev.key === 'ArrowRight') { show(i + 1); } });
		d.addEventListener('close', function () { d.parentNode.removeChild(d); a.focus(); });
		document.body.appendChild(d);
		show(i);
		d.showModal();
	});
})();

/* Countdown block (event page designs). */
(function () {
	'use strict';
	var el = document.querySelector('[data-countdown]');
	if (!el) { return; }
	var at = parseInt(el.getAttribute('data-countdown'), 10) * 1000, out = el.querySelector('[data-countdown-text]');
	var unit = function (n, one, many) { return n + ' ' + (n === 1 ? one : many); };
	function tick() {
		var s = Math.max(0, Math.floor((at - Date.now()) / 1000));
		if (!s) { el.hidden = true; return; }
		var d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60);
		out.textContent = d ? unit(d, 'day', 'days') + ' ' + h + ' h' : (h ? h + ' h ' + m + ' min' : m + ' min ' + (s % 60) + ' s');
		setTimeout(tick, d ? 60000 : 1000);
	}
	tick();
})();

/* Repeating events: "Show all dates". */
document.addEventListener('click', function (e) {
	var b = e.target.closest && e.target.closest('[data-dates-all]');
	if (!b) { return; }
	Array.prototype.forEach.call(b.closest('.bfes-dates').querySelectorAll('[data-more]'), function (li) { li.hidden = false; });
	b.hidden = true;
});
