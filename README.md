
# VisitorLens – Visitor & Page Analytics

**Contributors:** microcodes  
**Tags:** analytics, statistics, visitors, geoip, real-time  
**Requires at least:** 5.6  
**Tested up to:** 6.7  
**Requires PHP:** 7.2  
**License:** GPLv2 or later

Self-hosted, real-time visitor statistics with deep per-page / per-post analytics, GeoIP, referrers, search keywords, events, segmentation, maps, security monitoring and full report export.

## Features

- Real-time online users, visitors, visits, pageviews, bounce rate, duration.
- Deep analytics for every page / post: views, uniques, time on page, scroll depth, entries, bounce, exits, sources, keywords, previous/next pages, countries, devices, events.
- Content reports by post type, author, category and tag.
- GeoIP (ipapi.co, ipwho.is, ip-api.com) – country, region, city, coordinates, ISP, cached in the DB.
- Search engines + keywords, social networks, referrers, UTM campaigns.
- Browser, OS, device, language, screen, CPU cores, memory, connection.
- Visitors log with full visitor path, IP tags, CSV export.
- Advanced segmentation filters (saved & loadable).
- Events: downloads, outbound links, mailto/tel, custom events, internal site searches.
- Interactive visitor map (Leaflet) with plain-SVG fallback.
- Dashboard widget, admin bar counter, post list "Views" column, post edit metabox, `[vl_views]` and `[vl_online]` shortcodes.
- Export a full analytics report for any date range as CSV, Excel (`.xlsx`) or PDF.
- Security tab: crawler activity per page/post, crawler IP verification (Google, Bing, Yandex, Baidu, Apple, Yahoo, AI bots…), DDoS / request-flood detection, 404 error log with exploit-probe flagging.
- Responsive, modern admin interface.
- Unlimited retention by default, optional auto-purge.
- Privacy: IP anonymisation, cookieless mode, DNT, role / IP / path exclusions.

## Custom Events

Track custom interactions using HTML data attributes or JavaScript.

```html
<button data-vl-event="Signup" data-vl-value="header">
    Sign Up
</button>
```

Alternatively, use JavaScript:

```javascript
VisitorLens.track('Name', 'value');
```

## WooCommerce Module

Activates automatically when WooCommerce is active: **VisitorLens → WooCommerce**.

Tracks the customer journey for guests and logged-in customers:

- Product and category views.
- Product searches.
- Cart changes.
- Cart abandonment.
- Checkout activity.
- Coupons.
- Payments.
- Orders.

Reuses core sessions and page hits; uses its own database tables (`vl_woo_*`).

No names, e-mails, addresses or card data are stored.

The `vl_woo_track_allowed` filter connects consent plugins.

## Traffic Quality

**VisitorLens → Traffic Quality** separates people from automation, including:

- AI crawlers.
- AI agents.
- Headless browsers.
- Web scrapers.
- Automated browsers.
- Declared bots.

Features include:

- People vs suspected automation classification.
- AI crawler report.
- Honeypot link detection.
- Browser signal explanations.
- Optional setting to hide automation in core reports.

Browser signals are stored as yes/no flags (no fingerprints).

Traffic quality verdicts are stored in separate database tables:

- `vl_quality`
- `vl_quality_ips`

No core table is changed.

**Detection limitation:** Detection is probabilistic. An AI agent driving a person's own browser cannot be reliably distinguished from a human visitor.

## Security Monitoring

VisitorLens includes a dedicated Security tab for monitoring suspicious website activity.

Features include:

- Crawler activity per page and post.
- Crawler IP verification using reverse DNS.
- Verification of search engine crawlers such as Google, Bing, Yandex, Baidu, Apple and Yahoo.
- AI bot monitoring.
- DDoS and request-flood detection.
- 404 error logging.
- Exploit-probe flagging.

**Note:** Crawlers are logged server-side, so pages served entirely from a full-page cache or CDN are not seen.

## Analytics Report Export

Export full analytics reports for any selected date range.

Supported formats:

- CSV
- Excel (`.xlsx`)
- PDF

Reports can include raw analytics data.

## Changelog

### 1.3.0

- New: Traffic Quality module (people vs suspected automation vs automated browsers vs AI agents vs declared bots).
- New: AI crawler report.
- New: Honeypot link detection.
- New: Browser signal explanations.
- New: Optional "hide automation in core reports" setting.
- Core: New filter `vl_sess_where_sql` (no behaviour change unless a module uses it).

### 1.2.0

- New: WooCommerce module.
- New: WooCommerce overview and funnel reports.
- New: Product and category analytics.
- New: Location, device and traffic source analytics.
- New: Cart abandonment tracking.
- New: Checkout, coupon and revenue tracking.
- New: Activity log and per-customer journey.
- New: WooCommerce settings and privacy eraser.
- Core: Added hooks:
  - `vl_tracker_config`
  - `vl_nav_items`
  - `vl_maintenance`
  - `vl_truncate_all`
- No behaviour change in core unless a module uses these hooks.

### 1.1.0

- New: Security tab.
- New: Crawler monitoring and crawler IP verification with reverse-DNS checks.
- New: DDoS and request-flood detection.
- New: 404 error logging.
- New: Export reports as CSV, Excel and PDF for any date range, including raw data.
- New: Responsive, redesigned admin interface.
- Removed: E-mail report feature.
- Note: Crawlers are logged server-side, so pages served entirely from a full-page cache or CDN are not seen.

### 1.0.0

- Initial release.


![Plugin UI](screenshot.png)
