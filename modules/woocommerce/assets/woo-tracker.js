/*! VisitorLens WooCommerce beacon: category / shop views only (product views, scroll and time come from the core tracker). */
(function (w, d) {
	'use strict';
	var C = w.VL_CONFIG, W = C && C.woo;
	if (!W || !W.u || w.__vlwLoaded) { return; }
	w.__vlwLoaded = true;
	var tries = 0;

	function send() {
		var body = JSON.stringify({ k: W.k, c: W.c || 0 });
		if (!w.fetch) { return; }
		w.fetch(W.u, { method: 'POST', body: body, keepalive: true, credentials: 'same-origin', headers: { 'Content-Type': 'text/plain;charset=UTF-8' } })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				// The core page-view beacon may still be creating the session: retry once.
				if (j && j.retry && tries++ < 2) { setTimeout(send, 2500); }
			})
			.catch(function () { /* analytics must never break the shop */ });
	}
	// Let the core tracker register the visit first, and do not compete with page rendering.
	setTimeout(send, 1500);
})(window, document);
