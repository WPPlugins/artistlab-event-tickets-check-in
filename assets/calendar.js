/* ArtistLab Event Tickets: the calendar view. The arrows load the month before or after without reloading the page (they are
   plain links without JavaScript). */
(function () {
	'use strict';
	var C = window.BFES_CAL;
	if (!C || !window.fetch) { return; }
	document.addEventListener('click', function (e) {
		var a = e.target.closest && e.target.closest('[data-cal-go]');
		var cal = a && a.closest('[data-bfes-cal]');
		if (!cal || e.metaKey || e.ctrlKey || e.shiftKey) { return; }
		e.preventDefault();
		var month = a.getAttribute('data-cal-go');
		var q = '?month=' + encodeURIComponent(month) + '&category=' + encodeURIComponent(cal.getAttribute('data-category') || '') + '&city=' + encodeURIComponent(cal.getAttribute('data-city') || '');
		cal.classList.add('is-loading');
		fetch(C.api + q, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
			if (!d || typeof d.html !== 'string') { throw new Error('calendar'); }
			cal.innerHTML = d.html;
			cal.setAttribute('data-month', month);
			try { var u = new URL(location.href); u.searchParams.set('bfes_cal', month); history.replaceState(null, '', u); } catch (x) {}
			var t = cal.querySelector('.bfes-cal__title'); if (t) { t.setAttribute('tabindex', '-1'); t.focus({ preventScroll: true }); }
		}).catch(function () { location.href = a.href; }).then(function () { cal.classList.remove('is-loading'); });
	});
})();
