/* ArtistLab Event Tickets: ticket scanner (Event Tickets → Check-in). Camera + QR reading in the browser, no app. */
(function () {
	'use strict';
	var root = document.getElementById('bfes-scan');
	if (!root || !window.BFES_SCAN || !window.fetch) { return; }
	var C = BFES_SCAN, t = C.i18n;
	var $ = function (s) { return root.querySelector(s); };
	var esc = function (s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; };
	var fmt = function (s) { var a = arguments, i = 0; return s.replace(/%(\d\$)?[sd]/g, function (m, n) { i++; return a[n ? parseInt(n, 10) : i]; }); };
	var video = $('[data-video]'), cam = $('[data-cam]'), resultBox = $('[data-result]'), select = $('[data-event]');
	var stream = null, detector = null, jsQR = null, canvas = document.createElement('canvas'), ctx = canvas.getContext('2d', { willReadFrequently: true });
	var busy = false, last = '', lastAt = 0, loop = null, resetTimer = null;

	function api(path, opts) {
		opts = opts || {};
		opts.headers = { 'Content-Type': 'application/json', 'X-WP-Nonce': C.nonce };
		opts.credentials = 'same-origin';
		opts.cache = 'no-store';
		return fetch(C.api + path, opts).then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message || t.error); } return d; }); });
	}
	var eventId = function () { return parseInt(select.value, 10) || 0; };

	/* ---------------------------------------------------------------- feedback */
	var audio = null;
	function beep(kind) {
		try {
			audio = audio || new (window.AudioContext || window.webkitAudioContext)();
			var o = audio.createOscillator(), g = audio.createGain();
			o.connect(g); g.connect(audio.destination);
			o.frequency.value = kind === 'ok' ? 880 : 220; o.type = kind === 'ok' ? 'sine' : 'square';
			g.gain.setValueAtTime(0.18, audio.currentTime);
			g.gain.exponentialRampToValueAtTime(0.001, audio.currentTime + (kind === 'ok' ? 0.18 : 0.45));
			o.start(); o.stop(audio.currentTime + 0.5);
		} catch (e) {}
		if (navigator.vibrate) { navigator.vibrate(kind === 'ok' ? 80 : [200, 80, 200]); }
	}

	function stats(s) {
		if (!s) { return; }
		$('[data-checked]').textContent = s.checked;
		$('[data-total]').textContent = s.total;
		$('[data-bar]').style.width = (s.total ? Math.min(100, Math.round(s.checked / s.total * 100)) : 0) + '%';
		$('[data-of]').textContent = fmt(t.of, s.checked, s.total);
		if (s.recent) {
			$('[data-recent]').innerHTML = s.recent.length ? s.recent.map(function (k) {
				return '<li><span class="bfes-scan-recent__time">' + esc(k.checked_at) + '</span><span><strong>' + esc(k.name) + '</strong> · ' + esc(k.type) + (eventId() ? '' : ' · ' + esc(k.event)) + '<small>' + esc(k.code) + (k.by ? ' · ' + esc(fmt(t.by, k.by)) : '') + '</small></span></li>';
			}).join('') : '<li class="bfes-scan-recent__none">' + esc(t.none) + '</li>';
		}
	}
	function refresh() { api('check-in/stats?event=' + eventId()).then(stats).catch(function () {}); }

	function show(d) {
		var kind = d.result === 'ok' ? 'ok' : (d.result === 'already' ? 'warn' : 'bad');
		var k = d.ticket;
		resultBox.className = 'bfes-scan-result is-' + kind;
		resultBox.innerHTML = '<p class="bfes-scan-result__title">' + esc(t.titles[d.result] || d.result) + '</p>' +
			'<p class="bfes-scan-result__msg">' + esc(d.message) + '</p>' +
			(k ? '<div class="bfes-scan-result__ticket"><p class="bfes-scan-result__name">' + esc(k.name) + '</p><p>' + esc(k.type) + ' · <code>' + esc(k.code) + '</code></p>' + (k.seat ? '<p class="bfes-scan-result__seat">' + esc(k.seat) + '</p>' : '') + (d.result !== 'ok' && d.result !== 'wrong_event' ? '' : '<p>' + esc(k.event) + '</p>') + '</div>' : '') +
			(d.result === 'ok' && k ? '<button type="button" class="bfes-btn-line" data-undo="' + k.id + '">' + esc(t.undo) + '</button>' : '');
		beep(kind === 'ok' ? 'ok' : 'bad');
		cam.classList.remove('is-ok', 'is-warn', 'is-bad'); cam.classList.add('is-' + kind);
		clearTimeout(resetTimer);
		resetTimer = setTimeout(function () { cam.classList.remove('is-ok', 'is-warn', 'is-bad'); }, 1500);
		if (d.stats) { refresh(); }
		// Phones: the result must be seen at the door without scrolling.
		var r = resultBox.getBoundingClientRect();
		if (r.bottom > window.innerHeight || r.top < 0) { resultBox.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
	}

	function check(code) {
		code = String(code || '').trim();
		if (!code || busy) { return; }
		var now = Date.now();
		// The same ticket held in front of the camera: checked once (until it has been away for 4 seconds).
		if (code === last && now - lastAt < 4000) { lastAt = now; return; }
		last = code; lastAt = now; busy = true;
		resultBox.className = 'bfes-scan-result is-idle';
		resultBox.innerHTML = '<p class="bfes-scan-result__title">' + esc(t.checking) + '</p>';
		api('check-in', { method: 'POST', body: JSON.stringify({ code: code, event: eventId() }) }).then(show).catch(function (e) {
			resultBox.className = 'bfes-scan-result is-bad';
			resultBox.innerHTML = '<p class="bfes-scan-result__title">' + esc(t.error) + '</p><p class="bfes-scan-result__msg">' + esc(e.message) + '</p>';
			last = ''; beep('bad');
		}).then(function () { busy = false; });
	}

	/* ---------------------------------------------------------------- camera */
	function loadJsQR() {
		if (jsQR) { return Promise.resolve(); }
		return new Promise(function (ok, fail) {
			var s = document.createElement('script'); s.src = C.jsqr;
			s.onload = function () { jsQR = window.jsQR; ok(); }; s.onerror = fail;
			document.head.appendChild(s);
		});
	}
	function reader() {
		if ('BarcodeDetector' in window) {
			return window.BarcodeDetector.getSupportedFormats().then(function (f) {
				if (f.indexOf('qr_code') >= 0) { detector = new window.BarcodeDetector({ formats: ['qr_code'] }); return; }
				return loadJsQR();
			}).catch(loadJsQR);
		}
		return loadJsQR();
	}
	function tick() {
		if (!stream) { return; }
		if (video.readyState >= 2 && !busy) {
			if (detector) {
				detector.detect(video).then(function (codes) { if (codes.length) { check(codes[0].rawValue); } }).catch(function () {});
			} else if (jsQR) {
				var w = video.videoWidth, h = video.videoHeight, side = Math.min(w, h), size = Math.min(side, 720);
				canvas.width = size; canvas.height = size;
				ctx.drawImage(video, (w - side) / 2, (h - side) / 2, side, side, 0, 0, size, size);
				var img = ctx.getImageData(0, 0, size, size);
				var code = jsQR(img.data, size, size, { inversionAttempts: 'dontInvert' });
				if (code && code.data) { check(code.data); }
			}
		}
		loop = setTimeout(tick, 120);
	}
	function start() {
		var note = $('[data-camnote]');
		note.textContent = '';
		if (!window.isSecureContext) { note.textContent = t.needHttps; return; }
		if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { note.textContent = t.noCamera; return; }
		navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false }).then(function (s) {
			stream = s; video.srcObject = s;
			return video.play().then(reader);
		}).then(function () {
			cam.classList.add('is-on'); $('[data-idle]').hidden = true; $('[data-tools]').hidden = false;
			resultBox.className = 'bfes-scan-result is-idle';
			resultBox.innerHTML = '<p class="bfes-scan-result__title">' + esc(t.aim) + '</p>';
			var track = stream.getVideoTracks()[0], caps = track.getCapabilities ? track.getCapabilities() : {};
			if (caps.torch) { $('[data-torch]').hidden = false; }
			try { localStorage.setItem('bfes_scan_cam', '1'); } catch (e) {}
			tick();
		}).catch(function () { stop(); note.textContent = t.noCamera; });
	}
	function stop() {
		clearTimeout(loop);
		if (stream) { stream.getTracks().forEach(function (k) { k.stop(); }); }
		stream = null; video.srcObject = null;
		cam.classList.remove('is-on'); $('[data-idle]').hidden = false; $('[data-tools]').hidden = true;
		try { localStorage.removeItem('bfes_scan_cam'); } catch (e) {}
	}
	var torchOn = false;

	/* ---------------------------------------------------------------- wiring */
	$('[data-start]').addEventListener('click', start);
	$('[data-stop]').addEventListener('click', stop);
	$('[data-torch]').addEventListener('click', function () {
		if (!stream) { return; }
		torchOn = !torchOn;
		stream.getVideoTracks()[0].applyConstraints({ advanced: [{ torch: torchOn }] }).catch(function () {});
	});
	$('[data-type]').addEventListener('submit', function (e) {
		e.preventDefault();
		var i = $('#bfes-scan-code'); last = ''; check(i.value); i.value = '';
	});
	resultBox.addEventListener('click', function (e) {
		var b = e.target.closest('[data-undo]'); if (!b) { return; }
		b.disabled = true;
		api('check-in/undo', { method: 'POST', body: JSON.stringify({ ticket: parseInt(b.getAttribute('data-undo'), 10) }) }).then(function () {
			resultBox.className = 'bfes-scan-result is-idle';
			resultBox.innerHTML = '<p class="bfes-scan-result__title">' + esc(t.undone) + '</p>';
			last = ''; refresh();
		}).catch(function () { b.disabled = false; });
	});
	/* Find a name: guest list entries and people without their ticket, checked in with a tap. */
	var names = $('[data-names]'), nameIn = $('#bfes-scan-name'), findTimer = null;
	function find() {
		var q = nameIn.value.trim();
		if (q.length < 2) { names.innerHTML = ''; return; }
		api('check-in/search?event=' + eventId() + '&q=' + encodeURIComponent(q)).then(function (rows) {
			if (q !== nameIn.value.trim()) { return; }
			names.innerHTML = rows.length ? rows.map(function (k) {
				var state = k.can ? '<button type="button" class="bfes-btn-ink" data-in="' + esc(k.code) + '">' + esc(t.checkIn) + '</button>'
					: '<span class="bfes-scan-names__state' + (k.status === 'valid' ? ' is-in' : ' is-bad') + '">' + esc(k.status === 'valid' ? fmt(t.inAt, k.checked_at) : t.notValid) + '</span>';
				return '<li><div><strong>' + esc(k.name) + '</strong><small>' + esc([k.type, k.list, k.code].filter(Boolean).join(' · ')) + (eventId() ? '' : '<br>' + esc(k.event)) + '</small></div>' + state + '</li>';
			}).join('') : '<li class="is-empty">' + esc(t.nobody) + '</li>';
		}).catch(function () {});
	}
	nameIn.addEventListener('input', function () { clearTimeout(findTimer); findTimer = setTimeout(find, 250); });
	$('[data-find]').addEventListener('submit', function (e) { e.preventDefault(); find(); });
	names.addEventListener('click', function (e) {
		var b = e.target.closest('[data-in]'); if (!b) { return; }
		b.disabled = true; last = ''; check(b.getAttribute('data-in'));
		setTimeout(find, 600);
	});

	select.addEventListener('change', function () {
		try { localStorage.setItem('bfes_scan_event', select.value); } catch (e) {}
		last = ''; refresh(); find();
	});
	$('[data-full]').addEventListener('click', function () {
		if (document.fullscreenElement) { document.exitFullscreen(); return; }
		if (root.requestFullscreen) { root.requestFullscreen().catch(function () {}); }
		root.classList.toggle('is-full', !root.requestFullscreen);
	});
	document.addEventListener('visibilitychange', function () { if (document.hidden && stream) { stop(); } });
	try {
		var saved = localStorage.getItem('bfes_scan_event');
		if (saved !== null && select.querySelector('option[value="' + saved + '"]')) { select.value = saved; }
	} catch (e) {}
	refresh();
	setInterval(refresh, 20000); // Other doors check people in too.
})();
