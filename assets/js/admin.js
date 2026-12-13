/*! VisitorLens admin: SVG charts, map, real-time. No dependencies. */
(function (w, d) {
	'use strict';
	var A = w.VL_ADMIN || {};
	// Validated categorical order (fixed, never cycled).
	var PAL = ['#2a78d6', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#6250d6', '#e34948'];
	var NS = 'http://www.w3.org/2000/svg';

	function el(tag, attrs, parent) {
		var n = d.createElementNS(NS, tag);
		for (var k in attrs) { if (attrs.hasOwnProperty(k)) { n.setAttribute(k, attrs[k]); } }
		if (parent) { parent.appendChild(n); }
		return n;
	}
	function h(tag, cls, html) { var n = d.createElement(tag); if (cls) { n.className = cls; } if (html != null) { n.innerHTML = html; } return n; }
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function num(n) { return Number(n).toLocaleString(); }
	function nice(max) {
		if (max <= 4) { return 4; }
		var p = Math.pow(10, Math.floor(Math.log(max) / Math.LN10)), m = max / p;
		var s = m <= 1 ? 1 : m <= 2 ? 2 : m <= 2.5 ? 2.5 : m <= 5 ? 5 : 10;
		return s * p;
	}

	var tip = h('div', 'vl-tip'); tip.style.display = 'none';
	function showTip(html, x, y) {
		if (!tip.parentNode) { d.body.appendChild(tip); }
		tip.innerHTML = html; tip.style.display = 'block';
		var tw = tip.offsetWidth, nx = x + 14;
		if (nx + tw > w.innerWidth - 8) { nx = x - tw - 14; }
		tip.style.left = nx + 'px'; tip.style.top = (y + 14) + 'px';
	}
	function hideTip() { tip.style.display = 'none'; }

	function legend(box, items) {
		if (items.length < 2) { return; }
		var lg = h('div', 'vl-legend');
		items.forEach(function (it) { lg.appendChild(h('span', '', '<i style="background:' + it.color + '"></i>' + esc(it.name))); });
		box.appendChild(lg);
	}

	/* ---------- line / area ---------- */
	function lineChart(box, cfg) {
		var W = box.clientWidth || 600, H = cfg.height || 240;
		var m = { l: 40, r: 10, t: 10, b: 24 };
		var series = cfg.series || [], labels = cfg.labels || [];
		var max = 0;
		series.forEach(function (s, i) { s.color = s.color || PAL[i % PAL.length]; s.data.forEach(function (v) { if (v > max) { max = v; } }); });
		max = nice(max || 1);
		var svg = el('svg', { width: W, height: H, viewBox: '0 0 ' + W + ' ' + H, role: 'img' });
		var iw = W - m.l - m.r, ih = H - m.t - m.b, n = Math.max(1, labels.length - 1);
		function X(i) { return m.l + (labels.length < 2 ? iw / 2 : i / n * iw); }
		function Y(v) { return m.t + ih - v / max * ih; }
		for (var g = 0; g <= 4; g++) {
			var gy = m.t + ih - g / 4 * ih;
			el('line', { x1: m.l, x2: W - m.r, y1: gy, y2: gy, stroke: '#e1e0d9', 'stroke-width': 1 }, svg);
			var t = el('text', { x: m.l - 6, y: gy + 4, 'text-anchor': 'end', 'font-size': 11, fill: '#646970' }, svg); t.textContent = num(max / 4 * g);
		}
		var step = Math.ceil(labels.length / Math.max(2, Math.floor(iw / 70)));
		labels.forEach(function (lb, i) {
			if (i % step) { return; }
			var tx = el('text', { x: X(i), y: H - 6, 'text-anchor': 'middle', 'font-size': 11, fill: '#646970' }, svg); tx.textContent = (cfg.short ? cfg.short[i] : lb);
		});
		series.forEach(function (s, si) {
			var pts = s.data.map(function (v, i) { return X(i) + ',' + Y(v); });
			if (si === 0 && cfg.area !== false) {
				el('polygon', { points: m.l + ',' + (m.t + ih) + ' ' + pts.join(' ') + ' ' + X(s.data.length - 1) + ',' + (m.t + ih), fill: s.color, 'fill-opacity': 0.1 }, svg);
			}
			el('polyline', { points: pts.join(' '), fill: 'none', stroke: s.color, 'stroke-width': 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }, svg);
			if (s.data.length <= 31) { s.data.forEach(function (v, i) { el('circle', { cx: X(i), cy: Y(v), r: 2.5, fill: s.color }, svg); }); }
		});
		var cross = el('line', { y1: m.t, y2: m.t + ih, stroke: '#8c8f94', 'stroke-width': 1, 'stroke-dasharray': '3 3', visibility: 'hidden' }, svg);
		var hit = el('rect', { x: m.l, y: m.t, width: iw, height: ih, fill: 'transparent' }, svg);
		hit.addEventListener('mousemove', function (e) {
			var r = svg.getBoundingClientRect(), px = e.clientX - r.left;
			var i = Math.max(0, Math.min(labels.length - 1, Math.round((px - m.l) / iw * n)));
			cross.setAttribute('x1', X(i)); cross.setAttribute('x2', X(i)); cross.setAttribute('visibility', 'visible');
			var html = '<b>' + esc(labels[i]) + '</b>';
			series.forEach(function (s) { html += '<div><i style="background:' + s.color + '"></i>' + esc(s.name) + ': <b>' + num(s.data[i]) + (cfg.unit || '') + '</b></div>'; });
			showTip(html, e.clientX, e.clientY);
		});
		hit.addEventListener('mouseleave', function () { cross.setAttribute('visibility', 'hidden'); hideTip(); });
		box.appendChild(svg);
		legend(box, series);
	}

	/* ---------- bars ---------- */
	function barChart(box, cfg) {
		var W = box.clientWidth || 400, H = cfg.height || 180;
		var m = { l: 34, r: 6, t: 8, b: 22 };
		var labels = cfg.labels || [], data = cfg.data || [];
		var max = nice(Math.max.apply(null, data.concat([1])));
		var svg = el('svg', { width: W, height: H, viewBox: '0 0 ' + W + ' ' + H, role: 'img' });
		var iw = W - m.l - m.r, ih = H - m.t - m.b, bw = iw / Math.max(1, data.length);
		for (var g = 0; g <= 4; g += 2) {
			var gy = m.t + ih - g / 4 * ih;
			el('line', { x1: m.l, x2: W - m.r, y1: gy, y2: gy, stroke: '#e1e0d9' }, svg);
			var t = el('text', { x: m.l - 5, y: gy + 4, 'text-anchor': 'end', 'font-size': 11, fill: '#646970' }, svg); t.textContent = num(max / 4 * g);
		}
		var step = Math.ceil(labels.length / Math.max(2, Math.floor(iw / 34)));
		var color = cfg.color || PAL[0];
		data.forEach(function (v, i) {
			var bh = v / max * ih, x = m.l + i * bw + 1.5, y = m.t + ih - bh, ww = Math.max(2, bw - 3);
			if (bh > 0) {
				el('path', { d: 'M' + x + ',' + (m.t + ih) + 'V' + (y + Math.min(4, bh)) + 'Q' + x + ',' + y + ' ' + (x + Math.min(4, ww / 2)) + ',' + y + 'H' + (x + ww - Math.min(4, ww / 2)) + 'Q' + (x + ww) + ',' + y + ' ' + (x + ww) + ',' + (y + Math.min(4, bh)) + 'V' + (m.t + ih) + 'Z', fill: color }, svg);
			}
			var r = el('rect', { x: m.l + i * bw, y: m.t, width: bw, height: ih, fill: 'transparent' }, svg);
			r.addEventListener('mousemove', function (e) { showTip('<b>' + esc(labels[i]) + '</b><div>' + esc(cfg.name || '') + ': <b>' + num(v) + '</b></div>', e.clientX, e.clientY); });
			r.addEventListener('mouseleave', hideTip);
			if (i % step === 0) { var tx = el('text', { x: m.l + i * bw + bw / 2, y: H - 6, 'text-anchor': 'middle', 'font-size': 11, fill: '#646970' }, svg); tx.textContent = labels[i]; }
		});
		box.appendChild(svg);
	}

	/* ---------- stacked bars ---------- */
	function stackChart(box, cfg) {
		var W = box.clientWidth || 600, H = cfg.height || 240;
		var m = { l: 40, r: 10, t: 10, b: 24 };
		var labels = cfg.labels || [], series = cfg.series || [];
		var totals = labels.map(function (_, i) { return series.reduce(function (a, s) { return a + (s.data[i] || 0); }, 0); });
		var max = nice(Math.max.apply(null, totals.concat([1])));
		series.forEach(function (s, i) { s.color = s.color || PAL[i % PAL.length]; });
		var svg = el('svg', { width: W, height: H, viewBox: '0 0 ' + W + ' ' + H, role: 'img' });
		var iw = W - m.l - m.r, ih = H - m.t - m.b, bw = iw / Math.max(1, labels.length);
		for (var g = 0; g <= 4; g++) {
			var gy = m.t + ih - g / 4 * ih;
			el('line', { x1: m.l, x2: W - m.r, y1: gy, y2: gy, stroke: '#e1e0d9' }, svg);
			var t = el('text', { x: m.l - 6, y: gy + 4, 'text-anchor': 'end', 'font-size': 11, fill: '#646970' }, svg); t.textContent = num(max / 4 * g);
		}
		var step = Math.ceil(labels.length / Math.max(2, Math.floor(iw / 50)));
		labels.forEach(function (lb, i) {
			var x = m.l + i * bw + Math.min(2, bw * 0.12), ww = Math.max(2, bw - Math.min(4, bw * 0.24)), base = m.t + ih;
			series.forEach(function (s) {
				var v = s.data[i] || 0;
				if (!v) { return; }
				var bh = v / max * ih;
				// 2px surface gap between stacked segments.
				el('rect', { x: x, y: base - bh, width: ww, height: Math.max(1, bh - 1), fill: s.color, rx: bh > 6 ? 2 : 0 }, svg);
				base -= bh;
			});
			var r = el('rect', { x: m.l + i * bw, y: m.t, width: bw, height: ih, fill: 'transparent' }, svg);
			r.addEventListener('mousemove', function (e) {
				var html = '<b>' + esc(lb) + '</b>';
				series.forEach(function (s) { html += '<div><i style="background:' + s.color + '"></i>' + esc(s.name) + ': <b>' + num(s.data[i] || 0) + '</b></div>'; });
				showTip(html, e.clientX, e.clientY);
			});
			r.addEventListener('mouseleave', hideTip);
			if (i % step === 0) { var tx = el('text', { x: m.l + i * bw + bw / 2, y: H - 6, 'text-anchor': 'middle', 'font-size': 11, fill: '#646970' }, svg); tx.textContent = cfg.short ? cfg.short[i] : lb; }
		});
		box.appendChild(svg);
		legend(box, series);
	}

	/* ---------- donut ---------- */
	function donut(box, cfg) {
		var items = (cfg.items || []).filter(function (i) { return i.value > 0; });
		var total = items.reduce(function (a, b) { return a + b.value; }, 0);
		var wrap = h('div', 'vl-donut');
		if (!total) { wrap.appendChild(h('p', 'vl-empty', A.i18n ? A.i18n.nodata : 'No data')); box.appendChild(wrap); return; }
		// Fold the tail into "Other" beyond 8 slices.
		if (items.length > 8) {
			var rest = items.slice(7).reduce(function (a, b) { return a + b.value; }, 0);
			items = items.slice(0, 7); items.push({ label: A.i18n ? A.i18n.other : 'Other', value: rest, color: '#8c8f94' });
		}
		var S = 130, R = 60, r = 38, c = S / 2, a0 = -Math.PI / 2;
		var svg = el('svg', { width: S, height: S, viewBox: '0 0 ' + S + ' ' + S, role: 'img' });
		items.forEach(function (it, i) {
			it.color = it.color || PAL[i % PAL.length];
			var frac = it.value / total, a1 = a0 + frac * Math.PI * 2;
			if (frac > 0.9999) { a1 = a0 + Math.PI * 2 - 0.0001; }
			var large = frac > 0.5 ? 1 : 0;
			var p = 'M' + (c + R * Math.cos(a0)) + ',' + (c + R * Math.sin(a0)) + 'A' + R + ',' + R + ' 0 ' + large + ' 1 ' + (c + R * Math.cos(a1)) + ',' + (c + R * Math.sin(a1)) + 'L' + (c + r * Math.cos(a1)) + ',' + (c + r * Math.sin(a1)) + 'A' + r + ',' + r + ' 0 ' + large + ' 0 ' + (c + r * Math.cos(a0)) + ',' + (c + r * Math.sin(a0)) + 'Z';
			var path = el('path', { d: p, fill: it.color, stroke: '#fff', 'stroke-width': 2 }, svg);
			path.addEventListener('mousemove', function (e) { showTip('<i style="background:' + it.color + '"></i>' + esc(it.label) + ': <b>' + num(it.value) + '</b> (' + Math.round(frac * 100) + '%)', e.clientX, e.clientY); });
			path.addEventListener('mouseleave', hideTip);
			a0 = a1;
		});
		wrap.appendChild(svg);
		var ul = h('ul', 'vl-donut-legend');
		items.forEach(function (it) { ul.appendChild(h('li', '', '<i style="background:' + it.color + '"></i><span>' + esc(it.label) + '</span><b>' + Math.round(it.value / total * 100) + '%</b>')); });
		wrap.appendChild(ul);
		box.appendChild(wrap);
	}

	function renderCharts(root) {
		var nodes = (root || d).querySelectorAll('.vl-chart[data-vl]');
		Array.prototype.forEach.call(nodes, function (box) {
			var cfg;
			try { cfg = JSON.parse(box.getAttribute('data-vl')); } catch (e) { return; }
			box.innerHTML = '';
			if (cfg.type === 'line') { lineChart(box, cfg); }
			else if (cfg.type === 'bar') { barChart(box, cfg); }
			else if (cfg.type === 'donut') { donut(box, cfg); }
			else if (cfg.type === 'stack') { stackChart(box, cfg); }
		});
	}

	/* ---------- map ---------- */
	var maps = {};
	function drawMap(box, points) {
		var id = box.id;
		if (w.L && !box.getAttribute('data-plain')) {
			if (!maps[id]) {
				maps[id] = { map: w.L.map(box, { worldCopyJump: true, scrollWheelZoom: false }).setView([20, 10], 2), layer: null };
				w.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 18, attribution: '&copy; OpenStreetMap contributors' }).addTo(maps[id].map);
			}
			var M = maps[id];
			if (M.layer) { M.map.removeLayer(M.layer); }
			M.layer = w.L.layerGroup().addTo(M.map);
			var b = [];
			points.forEach(function (p) {
				var rad = Math.min(18, 5 + Math.sqrt(p.visits || 1) * 2);
				w.L.circleMarker([p.lat, p.lon], { radius: rad, color: '#fff', weight: 2, fillColor: '#2a78d6', fillOpacity: 0.75 }).bindPopup('<b>' + esc(p.city || p.country || '') + '</b><br>' + esc(p.country || '') + '<br>' + num(p.visits || 1) + ' ' + (A.i18n ? A.i18n.visits : 'visits')).addTo(M.layer);
				b.push([p.lat, p.lon]);
			});
			if (b.length && !M.fitted) { M.map.fitBounds(b, { maxZoom: 5, padding: [30, 30] }); M.fitted = true; }
			return;
		}
		// Fallback: plain equirectangular dot map (no external resources).
		box.innerHTML = '';
		var W = box.clientWidth || 700, H = Math.round(W / 2);
		var svg = el('svg', { width: W, height: H, viewBox: '0 0 ' + W + ' ' + H }, box);
		el('rect', { width: W, height: H, fill: '#f0f6fc' }, svg);
		for (var lo = -180; lo <= 180; lo += 30) { el('line', { x1: (lo + 180) / 360 * W, x2: (lo + 180) / 360 * W, y1: 0, y2: H, stroke: '#dcdcde' }, svg); }
		for (var la = -90; la <= 90; la += 30) { el('line', { y1: (90 - la) / 180 * H, y2: (90 - la) / 180 * H, x1: 0, x2: W, stroke: '#dcdcde' }, svg); }
		points.forEach(function (p) {
			var x = (p.lon + 180) / 360 * W, y = (90 - p.lat) / 180 * H;
			var c = el('circle', { cx: x, cy: y, r: Math.min(14, 4 + Math.sqrt(p.visits || 1) * 1.6), fill: '#2a78d6', 'fill-opacity': 0.7, stroke: '#fff', 'stroke-width': 2 }, svg);
			c.addEventListener('mousemove', function (e) { showTip('<b>' + esc(p.city || p.country || '') + '</b><div>' + esc(p.country || '') + ' – ' + num(p.visits || 1) + '</div>', e.clientX, e.clientY); });
			c.addEventListener('mouseleave', hideTip);
		});
	}

	function renderMaps() {
		var m = d.getElementById('vl-map');
		if (m && m.getAttribute('data-points')) {
			var pts = []; try { pts = JSON.parse(m.getAttribute('data-points')); } catch (e) { /* ignore */ }
			drawMap(m, pts);
		}
	}

	/* ---------- real-time ---------- */
	function ago(s) { return s < 60 ? s + 's' : Math.floor(s / 60) + 'm ' + (s % 60) + 's'; }
	function realtime() {
		var root = d.getElementById('vl-rt');
		if (!root || !A.rest) { return; }
		function tick() {
			w.fetch(A.rest, { credentials: 'same-origin', headers: { 'X-WP-Nonce': A.nonce } })
				.then(function (r) { return r.json(); })
				.then(function (j) {
					d.getElementById('vl-rt-count').textContent = j.count;
					var tb = d.getElementById('vl-rt-online'); tb.innerHTML = '';
					if (!j.online.length) { tb.innerHTML = '<tr><td colspan="6" class="vl-empty">' + esc(A.i18n.nobody) + '</td></tr>'; }
					j.online.forEach(function (o) {
						var tr = h('tr', '', '<td>' + esc(o.flag) + ' <a href="' + esc(o.url) + '">' + esc(o.ip) + '</a>' + (o.tag ? ' <span class="vl-tag">' + esc(o.tag) + '</span>' : '') + '<br><small>' + esc([o.city, o.country].filter(Boolean).join(', ')) + '</small></td>' +
							'<td>' + esc(o.browser) + ' / ' + esc(o.os) + '<br><small>' + esc(o.device) + '</small></td>' +
							'<td><b>' + esc(o.title || o.page || '') + '</b><br><small>' + esc(o.page || '') + '</small></td>' +
							'<td>' + esc(o.source) + '</td><td>' + o.pv + '</td><td>' + ago(o.ago) + '</td>');
						tb.appendChild(tr);
					});
					var fd = d.getElementById('vl-rt-feed'); fd.innerHTML = '';
					j.hits.forEach(function (x) { fd.appendChild(h('li', '', '<span>' + ago(x.ago) + '</span> ' + esc(x.flag) + ' ' + esc(x.title || x.path) + ' <small>← ' + esc(x.source) + '</small>')); });
					var ch = d.getElementById('vl-rt-chart');
					ch.setAttribute('data-vl', JSON.stringify({ type: 'bar', labels: j.minutes.map(function (m) { return m.label; }), data: j.minutes.map(function (m) { return m.v; }), name: A.i18n.views, height: 120 }));
					renderCharts(ch.parentNode);
					var pts = j.online.filter(function (o) { return o.lat !== null && o.lon !== null; }).map(function (o) { return { lat: o.lat, lon: o.lon, city: o.city, country: o.country, visits: 1 }; });
					var mp = d.getElementById('vl-map'); if (mp) { drawMap(mp, pts); }
				}).catch(function () { /* keep polling */ });
		}
		tick();
		setInterval(function () { if (!d.hidden) { tick(); } }, 8000);
	}

	/* ---------- misc UI ---------- */
	function ui() {
		var sel = d.getElementById('vl-range');
		var cust = d.getElementById('vl-custom');
		if (sel && cust) {
			var toggle = function () { cust.style.display = sel.value === 'custom' ? 'inline-flex' : 'none'; };
			sel.addEventListener('change', toggle); toggle();
		}
		Array.prototype.forEach.call(d.querySelectorAll('[data-vl-confirm]'), function (n) {
			n.addEventListener('click', function (e) { if (!w.confirm(n.getAttribute('data-vl-confirm'))) { e.preventDefault(); } });
		});
		Array.prototype.forEach.call(d.querySelectorAll('.vl-all,.vl-none'), function (a) {
			a.addEventListener('click', function (e) {
				e.preventDefault();
				var on = a.className.indexOf('vl-all') > -1;
				Array.prototype.forEach.call(d.querySelectorAll('.vl-checks input'), function (c) { c.checked = on; });
			});
		});
		var seg = d.getElementById('vl-segment-load');
		if (seg) { seg.addEventListener('change', function () { if (seg.value) { w.location = seg.value; } }); }
	}

	function init() { ui(); renderCharts(); renderMaps(); realtime(); }
	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', init); } else { init(); }
	var rt; w.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(function () { renderCharts(); }, 200); });
})(window, document);
