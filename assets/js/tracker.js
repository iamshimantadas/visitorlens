/*! VisitorLens tracker – lightweight, cache-friendly, no dependencies. */
(function (w, d) {
	'use strict';
	var C = w.VL_CONFIG;
	if (!C || w.__vlLoaded) { return; }
	w.__vlLoaded = true;

	var n = w.navigator || {};
	if (C.dnt && (n.doNotTrack === '1' || w.doNotTrack === '1' || n.msDoNotTrack === '1')) { return; }

	var vid = '';
	var hid = 0;
	var spent = 0;
	var shownAt = Date.now();
	var maxScroll = 0;
	var pings = 0;
	var timer = null;
	var curUrl = '';

	function rnd() {
		var a = new Uint8Array(16), s = '', i;
		var cr = w.crypto || w.msCrypto;
		if (cr && cr.getRandomValues) { cr.getRandomValues(a); }
		else { for (i = 0; i < 16; i++) { a[i] = Math.floor(Math.random() * 256); } }
		for (i = 0; i < 16; i++) { s += ('0' + a[i].toString(16)).slice(-2); }
		return s;
	}
	function getCookie(name) {
		var m = d.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
		return m ? decodeURIComponent(m[1]) : '';
	}
	function setCookie(name, val, days) {
		var e = new Date(Date.now() + days * 864e5).toUTCString();
		d.cookie = name + '=' + encodeURIComponent(val) + '; expires=' + e + '; path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
	}

	if (!C.cookieless) {
		vid = getCookie('vl_vid');
		if (!/^[a-f0-9]{32}$/.test(vid)) { vid = rnd(); setCookie('vl_vid', vid, 730); }
	}

	function send(p, beacon) {
		p.v = vid;
		var body = JSON.stringify(p);
		if (beacon && n.sendBeacon) {
			try {
				if (n.sendBeacon(C.url, new Blob([body], { type: 'text/plain;charset=UTF-8' }))) { return null; }
			} catch (e) { /* fall through */ }
		}
		if (w.fetch) {
			return w.fetch(C.url, {
				method: 'POST', body: body, keepalive: true, credentials: 'same-origin',
				headers: { 'Content-Type': 'text/plain;charset=UTF-8' }
			}).then(function (r) { return r.json(); }).catch(function () { return null; });
		}
		var x = new XMLHttpRequest();
		x.open('POST', C.url, true);
		x.setRequestHeader('Content-Type', 'text/plain;charset=UTF-8');
		x.send(body);
		return null;
	}

	function visibleSeconds() {
		return Math.round((spent + (d.hidden ? 0 : Date.now() - shownAt)) / 1000);
	}
	function scrollPct() {
		var de = d.documentElement, b = d.body;
		var h = Math.max(de.scrollHeight, b ? b.scrollHeight : 0);
		var y = (w.pageYOffset || de.scrollTop || 0) + (w.innerHeight || de.clientHeight || 0);
		return h > 0 ? Math.min(100, Math.round(y / h * 100)) : 0;
	}
	function onScroll() {
		var p = scrollPct();
		if (p > maxScroll) { maxScroll = p; }
	}

	function flush(beacon) {
		if (!hid) { return; }
		send({ t: 'pg', h: hid, top: visibleSeconds(), sc: maxScroll }, beacon);
	}

	function schedulePing() {
		clearTimeout(timer);
		timer = setTimeout(function () {
			if (!d.hidden) { flush(false); pings++; }
			schedulePing();
		}, pings < 40 ? 15000 : 60000);
	}

	function pageview() {
		var c = n.connection || {};
		var tz = '';
		try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { /* ignore */ }
		curUrl = location.pathname + location.search;
		hid = 0; spent = 0; shownAt = Date.now(); maxScroll = 0; pings = 0;
		var p = {
			t: 'pv', u: curUrl, ti: d.title, r: d.referrer, pid: C.pid || 0, sq: C.sq || '',
			sw: w.screen ? w.screen.width : 0, sh: w.screen ? w.screen.height : 0,
			dpr: w.devicePixelRatio || 1, l: n.language || '', cr: n.hardwareConcurrency || 0,
			mem: n.deviceMemory || '', cn: c.effectiveType || '', tz: tz
		};
		var r = send(p, false);
		if (r && r.then) {
			r.then(function (j) { if (j && j.h) { hid = j.h; } });
		}
		if (C.scroll) { onScroll(); }
		schedulePing();
	}

	function track(name, value, type) {
		if (!name) { return; }
		send({ t: 'ev', h: hid, n: String(name), val: value == null ? '' : String(value), ty: type || 'custom' }, true);
	}

	// Visibility handling => accurate "time on page".
	d.addEventListener('visibilitychange', function () {
		if (d.hidden) { spent += Date.now() - shownAt; flush(true); }
		else { shownAt = Date.now(); }
	});
	w.addEventListener('pagehide', function () { flush(true); });

	if (C.scroll) {
		var ticking = false;
		w.addEventListener('scroll', function () {
			if (!ticking) { ticking = true; (w.requestAnimationFrame || setTimeout)(function () { onScroll(); ticking = false; }); }
		}, { passive: true });
	}

	// Click, download, outbound, mailto, tel and data-vl-event tracking.
	d.addEventListener('click', function (e) {
		var el = e.target, a = null, custom = null, guard = 0;
		while (el && el !== d && guard++ < 12) {
			if (el.getAttribute) {
				if (!custom && el.getAttribute('data-vl-event')) { custom = el; }
				if (!a && el.tagName === 'A' && el.href) { a = el; }
			}
			el = el.parentNode;
		}
		if (custom) {
			track(custom.getAttribute('data-vl-event'), custom.getAttribute('data-vl-value') || '', 'custom');
			return;
		}
		if (!a) { return; }
		var proto = a.protocol;
		if (proto === 'mailto:') { if (C.ck) { track('mailto', a.href.replace('mailto:', '').split('?')[0], 'mailto'); } return; }
		if (proto === 'tel:') { if (C.ck) { track('tel', a.href.replace('tel:', ''), 'tel'); } return; }
		if (proto !== 'http:' && proto !== 'https:') { return; }
		var file = (a.pathname || '').split('/').pop();
		var ext = file.indexOf('.') > -1 ? file.split('.').pop().toLowerCase() : '';
		if (C.dl && ext && C.ex && C.ex.indexOf(ext) > -1) { track(file, a.href, 'download'); return; }
		var host = a.hostname.replace(/^www\./, '');
		if (C.ck && host !== location.hostname.replace(/^www\./, '')) { track(host, a.href, 'outbound'); }
	}, true);

	// SPA / AJAX navigation support.
	if (w.history && w.history.pushState) {
		var orig = w.history.pushState;
		w.history.pushState = function () {
			var r = orig.apply(this, arguments);
			setTimeout(function () {
				if (location.pathname + location.search !== curUrl) { flush(true); pageview(); }
			}, 80);
			return r;
		};
	}

	w.VisitorLens = { track: function (name, value) { track(name, value, 'custom'); }, pageview: pageview };

	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', pageview); } else { pageview(); }
})(window, document);
