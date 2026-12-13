/*! VisitorLens Traffic Quality – coarse, privacy-friendly browser signals (no fingerprints are stored). */
(function (w, d) {
	'use strict';
	var Q = w.VL_Q, C = w.VL_CONFIG;
	if (!Q || !C || w.__vlqLoaded) { return; }
	w.__vlqLoaded = true;
	var n = w.navigator || {};
	if (C.dnt && (n.doNotTrack === '1' || w.doNotTrack === '1' || n.msDoNotTrack === '1')) { return; }

	var t0 = Date.now(), tf = -1, ix = 0, mv = 0, tc = 0, ck = 0, cm = 0, ev = 0, kd = 0;
	var lastMove = 0, pts = [], vis = 0, shown = Date.now(), sent = 0, cap = 0;
	try { cap = parseInt(w.sessionStorage.getItem('vlq') || '0', 10) || 0; } catch (e) { cap = 0; }
	if (cap >= 3) { return; }

	function first() { if (tf < 0) { tf = Date.now() - t0; } }
	function trusted(e) { if (e && e.isTrusted === false) { ev++; return false; } return true; }

	d.addEventListener('pointermove', function (e) {
		if (!trusted(e) || e.pointerType === 'touch') { return; }
		first(); ix++; mv++; lastMove = Date.now();
		if (pts.length < 60 && (mv % 2 === 0)) { pts.push([e.clientX, e.clientY]); }
	}, { passive: true, capture: true });
	d.addEventListener('touchstart', function (e) { if (trusted(e)) { first(); ix++; tc++; } }, { passive: true, capture: true });
	d.addEventListener('keydown', function (e) { if (trusted(e)) { first(); ix++; kd++; } }, { passive: true, capture: true });
	d.addEventListener('scroll', function () { first(); ix++; }, { passive: true, capture: true });
	d.addEventListener('click', function (e) {
		if (!trusted(e)) { return; }
		first(); ix++;
		if (e.pointerType === 'touch' || tc > 0) { return; }
		ck++;
		if (!lastMove || Date.now() - lastMove > 2000) { cm++; }
	}, { passive: true, capture: true });

	// Straightness of the sampled pointer path: 100 = perfectly straight, lower = natural curvature/jitter.
	function linearity() {
		if (pts.length < 8) { return -1; }
		var len = 0, i, dx, dy;
		for (i = 1; i < pts.length; i++) { dx = pts[i][0] - pts[i - 1][0]; dy = pts[i][1] - pts[i - 1][1]; len += Math.sqrt(dx * dx + dy * dy); }
		dx = pts[pts.length - 1][0] - pts[0][0]; dy = pts[pts.length - 1][1] - pts[0][1];
		return len > 0 ? Math.min(100, Math.round(Math.sqrt(dx * dx + dy * dy) / len * 100)) : -1;
	}
	function softGpu() {
		try {
			var c = d.createElement('canvas'), g = c.getContext('webgl') || c.getContext('experimental-webgl');
			if (!g) { return 0; }
			var x = g.getExtension('WEBGL_debug_renderer_info');
			var r = x ? String(g.getParameter(x.UNMASKED_RENDERER_WEBGL) || '') : '';
			return /swiftshader|llvmpipe|software|softpipe/i.test(r) ? 1 : 0;
		} catch (e) { return 0; }
	}
	function visible() { return vis + (d.hidden ? 0 : Date.now() - shown); }
	d.addEventListener('visibilitychange', function () {
		if (d.hidden) { vis += Date.now() - shown; report(true); } else { shown = Date.now(); }
	});

	function report(beacon) {
		if (sent >= 2 || cap >= 3) { return; }
		sent++; cap++;
		try { w.sessionStorage.setItem('vlq', String(cap)); } catch (e) { /* ignore */ }
		var p = {
			v: (C.cookieless ? '' : (function () { var m = d.cookie.match(/(?:^|; )vl_vid=([a-f0-9]{32})/); return m ? m[1] : ''; })()),
			w: n.webdriver ? 1 : 0, lg: (n.languages && n.languages.length) || (n.language ? 1 : 0),
			gl: softGpu(), sw: w.screen ? w.screen.width : 0, sh: w.screen ? w.screen.height : 0,
			ch: w.chrome ? 1 : 0, pl: n.plugins ? n.plugins.length : -1, tp: n.maxTouchPoints || 0,
			ev: ev, ix: ix, mv: mv, tc: tc, ck: ck, cm: cm, ln: linearity(), tf: tf, vs: Math.round(visible() / 1000)
		};
		var body = JSON.stringify(p);
		if (beacon && n.sendBeacon) {
			try { if (n.sendBeacon(Q.url, new Blob([body], { type: 'text/plain;charset=UTF-8' }))) { return; } } catch (e) { /* fall through */ }
		}
		if (w.fetch) {
			w.fetch(Q.url, { method: 'POST', body: body, keepalive: true, credentials: 'same-origin', headers: { 'Content-Type': 'text/plain;charset=UTF-8' } })
				.then(function (r) { return r.json(); })
				.then(function (j) { if (j && j.retry) { setTimeout(function () { sent--; cap--; report(false); }, 2500); } })
				.catch(function () { /* ignore */ });
		}
	}

	// One early report (page stayed open), one when the page is hidden/left. Nothing per interaction.
	setTimeout(function () { report(false); }, 12000);
	w.addEventListener('pagehide', function () { report(true); });
})(window, document);
