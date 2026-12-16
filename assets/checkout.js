/* ArtistLab Event Tickets: checkout page. ?hold=<token> shows the form, ?order=<id>&key=<key> the order afterwards. */
(function () {
	'use strict';
	var C = window.BFES_CHECKOUT;
	if (!C || !window.fetch) { return; }
	var t = C.i18n;
	var esc = function (s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; };
	var fmt = function (s, v) { return s.replace('%s', v).replace('%d', v); };
	var fmt2 = function (s, a, b) { return s.replace('%1$s', a).replace('%2$d', b); };

	/* Checkout questions: one field per question. n is the ticket number for every-ticket questions (0: per order). */
	function qField(q, n) {
		var id = 'bfes-q-' + q.id + '-' + n, req = q.required ? ' required' : '';
		var head = esc(q.label) + (q.required ? '' : ' <em class="bfes-co__opt">(' + esc(t.optional) + ')</em>');
		var help = q.help ? '<small>' + esc(q.help) + '</small>' : '';
		var wrap = function (inner) { return '<div class="bfes-co__q" data-q="' + esc(q.id) + '" data-qtype="' + esc(q.type) + '" data-qreq="' + (q.required ? 1 : 0) + '" data-qlabel="' + esc(q.label) + '" data-qn="' + n + '">' + inner + '</div>'; };
		if (q.type === 'check') {
			return wrap('<label class="bfes-co__check"><input type="checkbox" id="' + id + '"' + req + '> <span>' + head + help + '</span></label>');
		}
		if (q.type === 'choice' || q.type === 'multi') {
			var multi = q.type === 'multi';
			if (!multi && q.options.length > 6) {
				return wrap('<label class="bfes-co__field" for="' + id + '"><span>' + head + '</span><select id="' + id + '"' + req + '><option value="">' + esc(t.choose) + '</option>' + q.options.map(function (o) { return '<option>' + esc(o) + '</option>'; }).join('') + '</select>' + help + '</label>');
			}
			return wrap('<fieldset class="bfes-co__qset"><legend>' + head + '</legend>' + help + q.options.map(function (o, i) {
				return '<label class="bfes-co__check"><input type="' + (multi ? 'checkbox' : 'radio') + '" name="' + id + '" value="' + esc(o) + '"' + '> <span>' + esc(o) + '</span></label>';
			}).join('') + '</fieldset>');
		}
		var input = q.type === 'textarea' ? '<textarea id="' + id + '" rows="3" maxlength="2000"' + req + '></textarea>' : '<input id="' + id + '" maxlength="300" autocomplete="off"' + req + '>';
		return wrap('<label class="bfes-co__field" for="' + id + '"><span>' + head + '</span>' + input + help + '</label>');
	}
	/* { question id: answer } for the questions inside el, or { error, focus } for the first required one left empty. */
	function qRead(el) {
		var out = {}, miss = null;
		Array.prototype.forEach.call(el.querySelectorAll('[data-q]'), function (w) {
			var type = w.getAttribute('data-qtype'), v, focus;
			if (type === 'check') { focus = w.querySelector('input'); v = focus.checked; }
			else if (type === 'multi') { v = Array.prototype.map.call(w.querySelectorAll('input:checked'), function (i) { return i.value; }); focus = w.querySelector('input'); }
			else if (type === 'choice') { var c = w.querySelector('input:checked'), s = w.querySelector('select'); v = c ? c.value : (s ? s.value : ''); focus = s || w.querySelector('input'); }
			else { focus = w.querySelector('input, textarea'); v = focus.value.trim(); }
			var empty = v === false || v === '' || (Array.isArray(v) && !v.length);
			if (empty && w.getAttribute('data-qreq') === '1' && !miss) {
				var n = Number(w.getAttribute('data-qn'));
				miss = { error: n ? fmt2(t.qNeededN, w.getAttribute('data-qlabel'), n) : fmt(t.qNeeded, w.getAttribute('data-qlabel')), focus: focus };
			}
			if (!empty) { out[w.getAttribute('data-q')] = v; }
		});
		return miss || { answers: out };
	}
	var on = function (v) { return v === true || v === 1 || v === '1'; };
	var store = {
		get: function (k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } },
		set: function (k, v) { try { sessionStorage.setItem(k, v); } catch (e) {} },
		del: function (k) { try { sessionStorage.removeItem(k); } catch (e) {} }
	};
	var api = function (path, opts) {
		opts = opts || {};
		opts.headers = { 'Content-Type': 'application/json' };
		opts.credentials = 'same-origin';
		opts.cache = 'no-store';
		return fetch(C.api + path, opts).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (d) { if (!r.ok) { var e = new Error(d.message || t.error); e.data = d; e.status = r.status; throw e; } return d; });
		});
	};

	function init(root) {
		var q = new URLSearchParams(location.search);
		var hold = q.get('hold'), orderId = q.get('order'), key = q.get('key');
		var timer = null;
		var polls = 0;

		/* ---------------------------------------------------------------- paying (Stripe's Payment Element) */
		function loadStripe() {
			if (window.Stripe) { return Promise.resolve(window.Stripe); }
			return new Promise(function (ok, no) {
				var s = document.createElement('script');
				s.src = C.stripeJs; s.onload = function () { ok(window.Stripe); }; s.onerror = no;
				document.head.appendChild(s);
			});
		}
		function showPayment(o, p, note) {
			clearInterval(timer);
			var ev0 = o.event ? o.event.id : 0;
			var items = (o.items || []).map(function (i) { return '<li><span>' + esc(i.qty + ' × ' + i.name) + '</span><span>' + esc(i.subtotal) + '</span></li>'; }).join('');
			root.innerHTML = '<div class="bfes-co__card bfes-co__pay"><p class="bfes-co__eyebrow">' + esc(fmt(t.orderN, o.number)) + '</p><h2 class="bfes-co__h">' + esc(t.payTitle) + '</h2>' +
				(o.event ? '<p class="bfes-co__event"><strong>' + esc(o.event.title) + '</strong><br><span>' + esc([o.event.date, o.event.time].filter(Boolean).join(' · ')) + '</span></p>' : '') +
				'<ul class="bfes-co__items">' + items + '</ul><p class="bfes-co__sum"><span>' + esc(t.total) + '</span><strong>' + esc(o.total) + '</strong></p>' + (o.vat ? '<p class="bfes-co__vat">' + esc(o.vat) + '</p>' : '') +
				(note ? '<p class="bfes-error" role="alert">' + esc(note) + '</p>' : '') +
				'<div class="bfes-co__element" id="bfes-pay-element"><p class="bfes-muted">' + esc(t.loading) + '</p></div>' +
				'<p class="bfes-co__err bfes-error" role="alert" hidden></p>' +
				'<button type="button" class="bfes-btn bfes-co__go" data-pay disabled>' + esc(fmt(t.pay, o.total)) + '</button>' +
				(p.gateway === 'stripe' ? '<p class="bfes-co__note">' + esc(t.payNote) + '</p>' : (p.note ? '<p class="bfes-co__note">' + esc(p.note) + '</p>' : '')) + '</div>';
			var err = root.querySelector('.bfes-co__err'), btn = root.querySelector('[data-pay]');
			if (p.status === 'succeeded' || p.status === 'processing') { o.status = 'pending'; showOrder(o); return; }
			if (p.gateway !== 'stripe') { // Other providers (ArtistLab Event Tickets Pro: PayPal) bring their own buttons: window.BFES_PAY[id](payment, ui).
				btn.remove(); // Their own buttons replace ours.
				var handler = window.BFES_PAY && window.BFES_PAY[p.gateway];
				var ui = {
					element: root.querySelector('#bfes-pay-element'),
					error: function (m) { err.textContent = m || t.payFailed; err.hidden = false; },
					clear: function () { err.hidden = true; },
					done: function (order) { if (ev0) { store.del('bfes_hold_' + ev0); } history.replaceState(null, '', p.return_url); showOrder(order); window.scrollTo(0, 0); },
					i18n: t
				};
				if (!handler) { ui.element.innerHTML = ''; ui.error(t.payNoHandler); return; }
				handler(p, ui);
				return;
			}
			loadStripe().then(function (Stripe) {
				var stripe = Stripe(p.publishable_key);
				var elements = stripe.elements({ clientSecret: p.client_secret, appearance: { theme: 'stripe', variables: { colorPrimary: '#0071e3', colorText: '#1d1d1f', borderRadius: '10px', fontFamily: '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif' } } });
				var el = elements.create('payment', { layout: 'tabs' });
				root.querySelector('#bfes-pay-element').innerHTML = '';
				el.mount('#bfes-pay-element');
				el.on('ready', function () { btn.disabled = false; });
				btn.addEventListener('click', function () {
					btn.disabled = true; btn.textContent = t.working; err.hidden = true;
					stripe.confirmPayment({ elements: elements, confirmParams: { return_url: p.return_url } }).then(function (r) {
						// Only reached when the payment could not be made (otherwise Stripe opens the return address).
						if (r && r.error) { err.textContent = r.error.message || t.payFailed; err.hidden = false; btn.disabled = false; btn.textContent = fmt(t.pay, o.total); }
					});
				});
			}).catch(function () { err.textContent = t.payLoadFailed; err.hidden = false; });
		}

		function message(text, link, label) {
			clearInterval(timer);
			root.innerHTML = '<div class="bfes-co__card"><p>' + esc(text) + '</p>' + (link ? '<p><a class="bfes-btn" href="' + esc(link) + '">' + esc(label) + '</a></p>' : '') + '</div>';
		}
		function expired() {
			var ev = store.get('bfes_checkout_event');
			message(t.expired, ev || C.home, ev ? t.backToEvent : t.seeEvents);
		}

		/* ---------------------------------------------------------------- the order, afterwards */
		function showOrder(o) {
			clearInterval(timer);
			if (o.status === 'completed') { document.dispatchEvent(new CustomEvent('bfes:purchase', { detail: { id: o.id, number: o.number, event: o.event_id, total_cents: o.total_cents, currency: o.currency, count: (o.tickets || []).length, items: o.items } })); }
			if (o.status === 'pending') {
				var back = new URLSearchParams(location.search).get('redirect_status');
				if (back === 'failed' || back === 'requires_payment_method') {
					api('orders/' + orderId + '?key=' + encodeURIComponent(key) + '&pay=1').then(function (d) { if (d.payment) { showPayment(d, d.payment, t.payFailed); } else { showOrder(d); } }).catch(function () { message(t.error); });
					return;
				}
				polls++;
				root.innerHTML = '<div class="bfes-co__card bfes-co__wait"><p>' + esc(polls > 30 ? t.payLong : t.pending) + '</p></div>';
				timer = setTimeout(function () { api('orders/' + orderId + '?key=' + encodeURIComponent(key)).then(showOrder).catch(function () {}); }, polls > 30 ? 15000 : 3000);
				return;
			}
			if (o.status === 'requested') { if (o.event) { store.del('bfes_hold_' + o.event.id); } message(t.requested, o.event && o.event.url, t.backToEvent); root.querySelector('.bfes-co__card').classList.add('bfes-co__requested'); return; }
			if (o.status !== 'completed') { message(o.status === 'failed' ? t.failed : (o.status === 'declined' ? t.declined : t.cancelled), o.event && o.event.url, t.backToEvent); return; }
			var tickets = o.tickets.map(function (tk) {
				return '<li class="bfes-co__ticket"><div><strong>' + esc(tk.name) + '</strong><span>' + esc(tk.type) + ' · ' + esc(tk.code) + '</span>' + (tk.seat ? '<b class="bfes-co__seat">' + esc(tk.seat) + '</b>' : '') +
					(tk.email && tk.email !== o.email ? '<small>' + esc(fmt(t.guestGets, tk.email)) + '</small>' : '') + '</div>' +
					'<a class="bfes-btn" href="' + esc(tk.url) + '" target="_blank" rel="noopener">' + esc(t.showTicket) + '</a></li>';
			}).join('');
			var ev = o.event;
			root.innerHTML = '<div class="bfes-co__card bfes-co__done">' +
				'<p class="bfes-co__eyebrow">' + esc(fmt(t.orderN, o.number)) + '</p><h2 class="bfes-co__title">' + esc(t.thanks) + '</h2>' +
				(ev ? '<p class="bfes-co__event"><a href="' + esc(ev.url) + '">' + esc(ev.title) + '</a><br><span>' + esc([ev.date, ev.time, ev.venue].filter(Boolean).join(' · ')) + '</span></p>' : '') +
				(ev && ev.calendar && ev.calendar.google ? '<p class="bfes-co__cal"><span>' + esc(t.addCal) + '</span><a class="bfes-btn bfes-btn--quiet" href="' + esc(ev.calendar.google) + '" target="_blank" rel="noopener">Google Calendar</a><a class="bfes-btn bfes-btn--quiet" href="' + esc(ev.calendar.ics) + '">' + esc(t.icsCal) + '</a></p>' : '') +
				'<p>' + esc(fmt(t.sentTo, o.email)) + '</p><ul class="bfes-co__tickets">' + tickets + '</ul>' +
				'<p class="bfes-co__total">' + esc(t.total) + ': <strong>' + esc(o.total) + '</strong>' + (o.vat ? ' <small>' + esc(o.vat) + '</small>' : '') + '</p>' +
				((o.invoices || []).length ? '<p class="bfes-co__invoices">' + o.invoices.map(function (iv) { return '<a href="' + esc(iv.url) + '" target="_blank" rel="noopener">' + esc(fmt(iv.kind === 'credit' ? t.creditN : t.invoiceN, iv.number)) + ' (PDF)</a>'; }).join('<br>') + '</p>' : '') +
				(o.my_tickets ? '<p><a href="' + esc(o.my_tickets) + '">' + esc(t.myTickets) + '</a></p>' : '') + '</div>';
		}

		if (orderId && key) {
			api('orders/' + encodeURIComponent(orderId) + '?key=' + encodeURIComponent(key)).then(showOrder).catch(function () { message(t.notFound, C.home, t.seeEvents); });
			return;
		}
		if (!hold) { message(t.noHold, C.home, t.seeEvents); return; }

		/* ---------------------------------------------------------------- the form */
		api('holds/' + encodeURIComponent(hold)).then(function (h) {
			if (h.event) { store.set('bfes_checkout_event', h.event.url); }
			document.dispatchEvent(new CustomEvent('bfes:begin_checkout', { detail: { event: h.event ? h.event.id : 0, total_cents: h.total_cents, currency: h.currency, count: h.items.reduce(function (n, i) { return n + i.qty; }, 0), items: h.items } }));
			var free = h.total_cents === 0;
			var count0 = h.items.reduce(function (n, i) { return n + i.qty; }, 0);
			var approval = h.items.some(function (i) { return i.approval; });
			var label = approval && free ? t.sendRequest : (free ? (count0 > 1 ? t.getFree : t.getFreeOne) : t.toPayment);
			var count = h.items.reduce(function (n, i) { return n + i.qty; }, 0);
			var items = h.items.map(function (i) { return '<li><span>' + esc(i.qty + ' × ' + i.name) + (i.seats && i.seats.length ? '<small class="bfes-co__seats">' + i.seats.map(esc).join('<br>') + '</small>' : '') + '</span><span>' + esc(i.subtotal) + '</span></li>'; }).join('');
			var guests = '';
			var qs = h.questions || [];
			var qOrder = qs.filter(function (q) { return q.per !== 'guest'; }), qGuest = qs.filter(function (q) { return q.per === 'guest'; });
			var names = count > 1 && C.guests !== false && C.guests !== '' && C.guests !== '0';
			if (names || qGuest.length) {
				var n = 0;
				h.items.forEach(function (i) {
					for (var k = 0; k < i.qty; k++) {
						n++;
						guests += '<fieldset class="bfes-co__guest" data-type="' + i.ticket_type_id + '"><legend>' + esc(fmt(t.ticketN, n) + ' · ' + i.name) + '</legend>' +
							(names ? '<label><span>' + esc(t.guestName) + '</span><input name="gname" autocomplete="off" maxlength="120"></label>' +
							'<label><span>' + esc(t.guestEmail) + '</span><input name="gemail" type="email" autocomplete="off" maxlength="190"></label>' +
							(on(C.whatsapp) ? '<label><span>' + esc(t.guestPhone) + '</span><input name="gphone" type="tel" autocomplete="off" maxlength="32"></label>' : '') : '') +
							qGuest.map(function (q) { return qField(q, n); }).join('') + '</fieldset>';
					}
				});
			}
			var link = function (url, text) { return url ? '<a href="' + esc(url) + '" target="_blank" rel="noopener">' + esc(text) + '</a>' : esc(text); };
			var ev = h.event;
			root.innerHTML = '<form class="bfes-co" novalidate>' +
				'<p class="bfes-co__clock" role="timer"><strong data-clock></strong></p>' +
				'<div class="bfes-co__grid"><div class="bfes-co__main">' +
				'<section class="bfes-co__card"><h2 class="bfes-co__h">' + esc(t.yourDetails) + '</h2>' +
				'<label class="bfes-co__field"><span>' + esc(t.name) + '</span><input name="name" autocomplete="name" required maxlength="120"></label>' +
				'<label class="bfes-co__field"><span>' + esc(t.email) + '</span><input name="email" type="email" autocomplete="email" required maxlength="190"><small>' + esc(t.emailHint) + '</small></label>' +
				(C.email2 === false || C.email2 === '' || C.email2 === '0' ? '' : '<label class="bfes-co__field"><span>' + esc(t.email2) + '</span><input name="email2" type="email" autocomplete="email" required maxlength="190"></label>') +
				(on(C.askPhone) ? '<label class="bfes-co__field"><span>' + esc(t.phone) + '</span><input name="phone" type="tel" autocomplete="tel" maxlength="32" inputmode="tel"><small>' + esc(t.phoneHint) + '</small></label>' : '') +
				(on(C.whatsapp) ? '<label class="bfes-co__check bfes-co__wa"><input type="checkbox" name="whatsapp"> <span>' + esc(t.waOptin) + '</span></label>' : '') +
				(on(C.invoiceCompany) && !free ? '<label class="bfes-co__check"><input type="checkbox" name="b_on" data-billing-toggle> <span>' + esc(t.bWant) + '</span></label>' +
					'<div class="bfes-co__billing" data-billing hidden>' +
					'<label class="bfes-co__field"><span>' + esc(t.bCompany) + '</span><input name="b_company" autocomplete="organization" maxlength="190"></label>' +
					'<label class="bfes-co__field"><span>' + esc(t.bStreet) + '</span><input name="b_street" autocomplete="street-address" maxlength="190"></label>' +
					'<label class="bfes-co__field"><span>' + esc(t.bCity) + '</span><input name="b_city" autocomplete="address-level2" maxlength="120"></label>' +
					'<label class="bfes-co__field"><span>' + esc(t.bCountry) + '</span><input name="b_country" autocomplete="country-name" maxlength="80" value="' + esc(t.bCountryDefault) + '"></label>' +
					'<label class="bfes-co__field"><span>' + esc(t.bVat) + '</span><input name="b_vat" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="20"><small>' + esc(t.bVatHint) + '</small></label></div>' : '') + '</section>' +
				(qOrder.length ? '<section class="bfes-co__card bfes-co__qs" data-qs-order><h2 class="bfes-co__h">' + esc(t.questions) + '</h2>' + qOrder.map(function (q) { return qField(q, 0); }).join('') + '</section>' : '') +
				(guests ? '<section class="bfes-co__card"><h2 class="bfes-co__h">' + esc(names ? t.guests : t.perTicket) + '</h2>' + (names ? '<p class="bfes-muted">' + esc(t.guestsHint) + '</p>' : '') + guests + '</section>' : '') +
				'</div><aside class="bfes-co__side"><section class="bfes-co__card"><h2 class="bfes-co__h">' + esc(t.yourOrder) + '</h2>' +
				(ev ? '<p class="bfes-co__event"><a href="' + esc(ev.url) + '">' + esc(ev.title) + '</a><br><span>' + esc([ev.date, ev.time, ev.venue].filter(Boolean).join(' · ')) + '</span></p>' : '') +
				'<ul class="bfes-co__items">' + items + '</ul><p class="bfes-co__disc" data-disc hidden><span data-disc-label></span><strong data-disc-amount></strong></p><p class="bfes-co__sum"><span>' + esc(t.total) + '</span><strong data-total>' + esc(h.total) + '</strong></p>' +
				'<p class="bfes-co__vat" data-vat' + (h.vat ? '' : ' hidden') + '>' + esc(h.vat || '') + '</p>' +
				(free || !on(C.coupons) ? '' : '<details class="bfes-co__coupon"><summary>' + esc(t.couponQ) + '</summary><div class="bfes-co__coupon-row"><input name="coupon" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="40" aria-label="' + esc(t.couponQ) + '"><button type="button" class="bfes-btn bfes-btn--quiet" data-coupon>' + esc(t.couponApply) + '</button></div><p class="bfes-co__coupon-msg" role="status" data-coupon-msg></p></details>') +
				(C.terms ? '<label class="bfes-co__check"><input type="checkbox" name="terms" required> <span>' + fmt(esc(t.acceptTerms), link(C.terms, t.terms)) + '</span></label>' : '') +
				(h.event_terms ? '<label class="bfes-co__check"><input type="checkbox" name="event_terms" required> <span>' + esc(fmt(t.acceptEventTerms, h.organiser || t.theOrganiser)) + '</span></label>' +
					'<details class="bfes-co__terms"><summary>' + esc(t.readEventTerms) + '</summary><div class="bfes-co__terms-text">' + h.event_terms + '</div></details>' : '') +
				'<p class="bfes-co__note">' + fmt(esc(t.privacyNote), link(C.privacy, t.privacy)) + '</p>' +
				(approval && free ? '<p class="bfes-co__note bfes-co__request">' + esc(t.requestNote) + '</p>' : '') +
				(free || C.payReady ? '' : '<p class="bfes-error">' + esc(t.payLater) + '</p>') +
				(!free && (C.gateways || []).length > 1 ? '<fieldset class="bfes-co__gw"><legend>' + esc(t.payWith) + '</legend>' + C.gateways.map(function (g, i) { return '<label class="bfes-co__gw-opt"><input type="radio" name="gateway" value="' + esc(g.id) + '"' + (i === 0 ? ' checked' : '') + '> <span>' + esc(g.label) + '</span></label>'; }).join('') + '</fieldset>' : '') +
				'<button type="submit" class="bfes-btn bfes-co__go"' + (free || C.payReady ? '' : ' disabled') + '>' + esc(label) + '</button>' +
				'<p class="bfes-co__err bfes-error" role="alert" hidden></p>' +
				'<p><button type="button" class="bfes-co__cancel" data-cancel>' + esc(t.cancel) + '</button></p>' +
				'</section></aside></div></form>';

			var form = root.querySelector('form');
			var err = root.querySelector('.bfes-co__err');
			var coupon = '';
			var couponBtn = root.querySelector('[data-coupon]');
			if (couponBtn) {
				couponBtn.addEventListener('click', function () {
					var input = root.querySelector('[name=coupon]'), msg = root.querySelector('[data-coupon-msg]');
					if (coupon) { // Remove.
						coupon = ''; input.value = ''; input.disabled = false; couponBtn.textContent = t.couponApply; msg.textContent = '';
						root.querySelector('[data-disc]').hidden = true; root.querySelector('[data-total]').textContent = h.total;
						root.querySelector('[data-vat]').textContent = h.vat || ''; root.querySelector('[data-vat]').hidden = !h.vat;
						root.querySelector('.bfes-co__go').textContent = label; return;
					}
					if (!input.value.trim()) { input.focus(); return; }
					couponBtn.disabled = true;
					api('holds/' + encodeURIComponent(hold) + '/coupon', { method: 'POST', body: JSON.stringify({ code: input.value.trim(), email: (root.querySelector('[name=email]') || {}).value || '' }) }).then(function (d) {
						coupon = d.code; input.value = d.code; input.disabled = true; couponBtn.textContent = t.couponRemove; msg.textContent = '';
						root.querySelector('[data-disc]').hidden = false;
						root.querySelector('[data-disc-label]').textContent = fmt(t.couponLabel, d.code + ' (' + d.label + ')');
						root.querySelector('[data-disc-amount]').textContent = d.discount;
						root.querySelector('[data-total]').textContent = d.total;
						root.querySelector('[data-vat]').textContent = d.vat || ''; root.querySelector('[data-vat]').hidden = !d.vat;
						if (d.total_cents === 0) { root.querySelector('.bfes-co__go').textContent = count0 > 1 ? t.getFree : t.getFreeOne; root.querySelector('.bfes-co__go').disabled = false; }
					}).catch(function (e) { msg.textContent = e.message; }).then(function () { couponBtn.disabled = false; });
				});
			}
			var clock = root.querySelector('[data-clock]');
			var left = h.seconds_left;
			var tick = function () {
				if (left <= 0) { store.del('bfes_hold_' + (ev ? ev.id : '')); expired(); return; }
				clock.textContent = fmt(t.reserved, Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0'));
				left--;
			};
			tick();
			timer = setInterval(tick, 1000);

			root.querySelector('[data-cancel]').addEventListener('click', function () {
				clearInterval(timer);
				if (ev) { store.del('bfes_hold_' + ev.id); }
				api('holds/' + hold, { method: 'DELETE' }).catch(function () {}).then(function () { location.href = ev ? ev.url : C.home; });
			});

			var bToggle = root.querySelector('[data-billing-toggle]');
			if (bToggle) { bToggle.addEventListener('change', function () { root.querySelector('[data-billing]').hidden = !bToggle.checked; if (bToggle.checked) { form.elements.b_company.focus(); } }); }
			form.addEventListener('submit', function (e) {
				e.preventDefault();
				var f = form.elements;
				var fail = function (msg, el) { err.textContent = msg; err.hidden = false; if (el) { el.focus(); el.setAttribute('aria-invalid', 'true'); } };
				Array.prototype.forEach.call(form.querySelectorAll('[aria-invalid]'), function (el) { el.removeAttribute('aria-invalid'); });
				err.hidden = true;
				if (!f.name.value.trim()) { return fail(t.name, f.name); }
				if (!f.email.checkValidity() || !f.email.value) { return fail(t.email, f.email); }
				if (f.email2 && f.email.value.trim().toLowerCase() !== f.email2.value.trim().toLowerCase()) { return fail(t.emailsDiffer, f.email2); }
				if (f.terms && !f.terms.checked) { return fail(fmt(t.acceptTerms, t.terms), f.terms); }
				if (f.event_terms && !f.event_terms.checked) { return fail(t.needEventTerms, f.event_terms); }
				var qo = root.querySelector('[data-qs-order]'), answers = {};
				if (qo) { var ro = qRead(qo); if (ro.error) { return fail(ro.error, ro.focus); } answers = ro.answers; }
				var qMiss = null;
				var attendees = Array.prototype.map.call(form.querySelectorAll('.bfes-co__guest'), function (fs) {
					var gp = fs.querySelector('[name=gphone]'), gn = fs.querySelector('[name=gname]'), ge = fs.querySelector('[name=gemail]');
					var rg = qRead(fs);
					if (rg.error && !qMiss) { qMiss = rg; }
					return { ticket_type_id: Number(fs.getAttribute('data-type')), name: gn ? gn.value : '', email: ge ? ge.value.trim() : '', phone: gp ? gp.value.trim() : '', answers: rg.answers || {} };
				});
				if (qMiss) { return fail(qMiss.error, qMiss.focus); }
				var billing = null;
				if (f.b_on && f.b_on.checked) {
					if (!f.b_company.value.trim()) { return fail(t.bCompanyNeeded, f.b_company); }
					if (!f.b_street.value.trim()) { return fail(t.bStreetNeeded, f.b_street); }
					if (!f.b_city.value.trim()) { return fail(t.bCityNeeded, f.b_city); }
					billing = { company: f.b_company.value, street: f.b_street.value, city: f.b_city.value, country: f.b_country.value, vat: f.b_vat.value };
				}
				var bad = form.querySelector('.bfes-co__guest [name=gemail]:invalid');
				if (bad) { return fail(t.guestEmail, bad); }
				var go = form.querySelector('.bfes-co__go');
				go.disabled = true;
				go.textContent = t.working;
				api('orders', { method: 'POST', body: JSON.stringify({ hold: hold, name: f.name.value, email: f.email.value.trim(), phone: f.phone ? f.phone.value.trim() : '', coupon: coupon, whatsapp: f.whatsapp ? f.whatsapp.checked : false, attendees: attendees, answers: answers, terms: f.terms ? f.terms.checked : false, event_terms: f.event_terms ? f.event_terms.checked : false, billing: billing, gateway: f.gateway ? (form.querySelector('[name=gateway]:checked') || {}).value || '' : '' }) }).then(function (d) {
					clearInterval(timer);
					orderId = String(d.order.id); key = d.key;
					if (d.payment) { showPayment(d.order, d.payment); window.scrollTo(0, 0); return; } // Paid: pay first; the order page comes after.
					if (ev) { store.del('bfes_hold_' + ev.id); }
					history.replaceState(null, '', d.url);
					showOrder(d.order);
					window.scrollTo(0, 0);
				}).catch(function (e2) {
					if (e2.status === 410) { expired(); return; }
					go.disabled = !(free || C.payReady);
					go.textContent = label;
					var field = e2.data && e2.data.field && f[e2.data.field];
					fail(e2.message, field && field.focus ? field : null);
				});
			});
		}).catch(function (e) { if (e.status === 404) { expired(); } else { message(t.error); } });
	}

	var go = function () { Array.prototype.forEach.call(document.querySelectorAll('[data-bfes-checkout]'), init); };
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', go); } else { go(); }
})();
