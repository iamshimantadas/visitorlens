<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Full analytics report export: CSV, Excel (.xlsx) and PDF.
 */
class VL_Export {

	const RAW_LIMIT_CSV  = 100000;
	const RAW_LIMIT_XLSX = 50000;

	public static function init() {
		add_action( 'admin_post_vl_export_report', array( __CLASS__, 'handle' ) );
	}

	public static function sections() {
		return array(
			'summary'      => __( 'Summary & KPIs', 'visitorlens' ),
			'daily'        => __( 'Traffic over time', 'visitorlens' ),
			'pages'        => __( 'Pages & posts (deep analytics)', 'visitorlens' ),
			'content'      => __( 'Content by type / author / category / tag', 'visitorlens' ),
			'sources'      => __( 'Traffic sources, referrers, keywords, campaigns', 'visitorlens' ),
			'locations'    => __( 'Countries & cities', 'visitorlens' ),
			'technology'   => __( 'Browsers, OS, devices, languages, screens', 'visitorlens' ),
			'events'       => __( 'Events, downloads & outbound clicks', 'visitorlens' ),
			'security'     => __( 'Security: crawlers, 404s, flood / DDoS', 'visitorlens' ),
			'raw_visits'   => __( 'Raw data: every visit (CSV / Excel only)', 'visitorlens' ),
			'raw_hits'     => __( 'Raw data: every pageview (CSV / Excel only)', 'visitorlens' ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Dataset builders                                                    */
	/* ------------------------------------------------------------------ */

	private static function i( $v ) {
		return (int) $v;
	}

	private static function f1( $v ) {
		return round( (float) $v, 1 );
	}

	private static function pct( $a, $b ) {
		return $b ? round( $a / $b * 100, 1 ) : 0.0;
	}

	private static function ds( $title, $heads, $rows, $o = array() ) {
		return array_merge( array( 'title' => $title, 'heads' => $heads, 'rows' => $rows, 'pdf' => true, 'bars' => false, 'align' => array(), 'ratios' => array() ), $o );
	}

	private static function top_ds( $title, $label_head, $col, $r, $f, $limit = 100, $extra_f = array(), $o = array() ) {
		$rows  = VL_Stats::top( $col, $r, array_merge( $f, $extra_f ), $limit );
		$total = array_sum( array_map( 'intval', array_column( $rows, 'visits' ) ) );
		$out   = array();
		foreach ( $rows as $x ) {
			$out[] = array( $x['label'], self::i( $x['visits'] ), self::i( $x['visitors'] ), self::pct( $x['visits'], $total ) );
		}
		return self::ds( $title, array( $label_head, 'Visits', 'Visitors', '% of listed' ), $out, array_merge( array( 'bars' => true, 'align' => array( 'L', 'R', 'R', 'R' ), 'ratios' => array( 4, 1, 1, 1 ) ), $o ) );
	}

	/** @return array[] datasets */
	public static function build( $r, $f, $sel, $for = 'csv' ) {
		$out = array();
		$raw_ok = ( 'pdf' !== $for );
		foreach ( array_keys( self::sections() ) as $id ) {
			if ( ! in_array( $id, $sel, true ) ) {
				continue;
			}
			if ( 0 === strpos( $id, 'raw_' ) && ! $raw_ok ) {
				continue;
			}
			$fn  = 'ds_' . $id;
			$res = self::$fn( $r, $f, $for );
			foreach ( $res as $d ) {
				$out[] = $d;
			}
		}
		return $out;
	}

	private static function ds_summary( $r, $f ) {
		$s = VL_Stats::summary( $r, $f );
		$p = VL_Stats::summary( VL_Stats::prev_range( $r ), $f );
		$m = array(
			array( 'Visitors (unique)', self::i( $s['visitors'] ), self::i( $p['visitors'] ) ),
			array( 'Visits', self::i( $s['visits'] ), self::i( $p['visits'] ) ),
			array( 'Pageviews', self::i( $s['pageviews'] ), self::i( $p['pageviews'] ) ),
			array( 'Pages per visit', self::f1( $s['pages_per_visit'] ), self::f1( $p['pages_per_visit'] ) ),
			array( 'Bounce rate (%)', self::f1( $s['bounce'] ), self::f1( $p['bounce'] ) ),
			array( 'Avg. visit duration (seconds)', self::i( $s['duration'] ), self::i( $p['duration'] ) ),
			array( 'New visits', self::i( $s['new_visits'] ), self::i( $p['new_visits'] ) ),
			array( 'Events', self::i( $s['events'] ), self::i( $p['events'] ) ),
		);
		$rows = array();
		foreach ( $m as $x ) {
			$rows[] = array( $x[0], $x[1], $x[2], $x[2] ? round( ( $x[1] - $x[2] ) / $x[2] * 100, 1 ) : 0.0 );
		}
		return array( self::ds( 'Summary', array( 'Metric', 'This period', 'Previous period', 'Change (%)' ), $rows, array( 'pdf' => false, 'meta' => array( 'summary' => $s, 'previous' => $p ) ) ) );
	}

	private static function ds_daily( $r, $f ) {
		$ts   = VL_Stats::timeseries( $r, $f );
		$head = 'hour' === $r['group'] ? 'Hour' : ( 'month' === $r['group'] ? 'Month' : 'Date' );
		$rows = array();
		foreach ( $ts as $k => $v ) {
			$rows[] = array( $k, self::i( $v['visitors'] ), self::i( $v['visits'] ), self::i( $v['pageviews'] ) );
		}
		return array( self::ds( 'Traffic over time', array( $head, 'Visitors', 'Visits', 'Pageviews' ), $rows, array( 'pdf' => false, 'chart' => $ts ) ) );
	}

	private static function ds_pages( $r, $f, $for ) {
		$limit = 'pdf' === $for ? 25 : 1000;
		$d     = VL_Stats::pages( $r, $f, array( 'limit' => $limit ) );
		$rows  = array();
		foreach ( $d['rows'] as $x ) {
			$rows[] = array( $x['path'], $x['title'], $x['post_type'], self::i( $x['views'] ), self::i( $x['visitors'] ), self::i( $x['avg_time'] ), self::i( $x['avg_scroll'] ), self::i( $x['entries'] ), self::pct( $x['bounces'], $x['entries'] ), self::pct( $x['exits'], $x['views'] ) );
		}
		return array( self::ds( 'Pages & posts', array( 'Path', 'Title', 'Type', 'Views', 'Unique visitors', 'Avg. time (s)', 'Avg. scroll (%)', 'Entries', 'Bounce (%)', 'Exit (%)' ), $rows, array( 'align' => array( 'L', 'L', 'L', 'R', 'R', 'R', 'R', 'R', 'R', 'R' ), 'ratios' => array( 4, 4, 1.4, 1.2, 1.4, 1.3, 1.4, 1.2, 1.2, 1.1 ), 'pdf_cols' => array( 0, 1, 3, 4, 5, 6 ) ) ) );
	}

	private static function ds_content( $r, $f ) {
		$rows = array();
		foreach ( array( 'post_type' => 'Content type', 'author' => 'Author', 'category' => 'Category', 'post_tag' => 'Tag' ) as $by => $lbl ) {
			foreach ( VL_Stats::content_groups( $by, $r, $f ) as $x ) {
				$rows[] = array( $lbl, $x['label'], self::i( $x['views'] ), null === $x['visitors'] ? '' : self::i( $x['visitors'] ), null === $x['avg_time'] ? '' : self::i( $x['avg_time'] ) );
			}
		}
		return array( self::ds( 'Content groups', array( 'Group', 'Name', 'Views', 'Visitors', 'Avg. time (s)' ), $rows, array( 'align' => array( 'L', 'L', 'R', 'R', 'R' ), 'ratios' => array( 2, 4, 1, 1, 1 ) ) ) );
	}

	private static function ds_sources( $r, $f, $for ) {
		$n   = 'pdf' === $for ? 12 : 200;
		$out = array();
		$types = VL_Stats::source_types( $r, $f );
		$tot   = array_sum( array_map( 'intval', array_column( $types, 'visits' ) ) );
		$rows  = array();
		foreach ( $types as $t ) {
			$rows[] = array( ucfirst( $t['label'] ), self::i( $t['visits'] ), self::i( $t['visitors'] ), self::pct( $t['visits'], $tot ) );
		}
		$out[] = self::ds( 'Traffic source types', array( 'Type', 'Visits', 'Visitors', '%' ), $rows, array( 'bars' => true, 'align' => array( 'L', 'R', 'R', 'R' ), 'ratios' => array( 4, 1, 1, 1 ) ) );
		$out[] = self::top_ds( 'Top referring websites', 'Website', 'referrer_domain', $r, $f, $n, array( 'referrer_type' => 'referral' ) );
		$out[] = self::top_ds( 'Search engines', 'Engine', 'search_engine', $r, $f, $n, array( 'referrer_type' => 'search' ) );

		$kw   = VL_Stats::top( 'search_keyword', $r, array_merge( $f, array( 'referrer_type' => 'search' ) ), $n );
		$rows = array();
		foreach ( $kw as $x ) {
			$rows[] = array( $x['label'], $x['engine'], self::i( $x['visits'] ) );
		}
		$out[] = self::ds( 'Search keywords', array( 'Keyword', 'Engine', 'Visits' ), $rows, array( 'align' => array( 'L', 'L', 'R' ), 'ratios' => array( 5, 2, 1 ) ) );

		$out[] = self::top_ds( 'Social networks', 'Network', 'search_engine', $r, $f, $n, array( 'referrer_type' => 'social' ) );
		$out[] = self::top_ds( 'UTM campaigns', 'Campaign', 'utm_campaign', $r, $f, $n, array(), array( 'pdf' => false ) );
		$out[] = self::top_ds( 'UTM sources', 'Source', 'utm_source', $r, $f, $n, array(), array( 'pdf' => false ) );
		$out[] = self::top_ds( 'UTM mediums', 'Medium', 'utm_medium', $r, $f, $n, array(), array( 'pdf' => false ) );
		$out[] = self::top_ds( 'Top landing pages', 'Entry URL', 'entry_url', $r, $f, 'pdf' === $for ? 10 : 200 );
		return $out;
	}

	private static function ds_locations( $r, $f, $for ) {
		$out  = array();
		$rows = VL_Stats::top( 'country', $r, $f, 'pdf' === $for ? 15 : 250 );
		$tot  = array_sum( array_map( 'intval', array_column( $rows, 'visits' ) ) );
		$d    = array();
		foreach ( $rows as $x ) {
			$d[] = array( $x['label'], $x['cc'], self::i( $x['visits'] ), self::i( $x['visitors'] ), self::pct( $x['visits'], $tot ) );
		}
		$out[] = self::ds( 'Countries', array( 'Country', 'Code', 'Visits', 'Visitors', '% of listed' ), $d, array( 'bars' => true, 'bar_col' => 2, 'align' => array( 'L', 'L', 'R', 'R', 'R' ), 'ratios' => array( 4, 1, 1, 1, 1 ) ) );

		$rows = VL_Stats::top( 'city', $r, $f, 'pdf' === $for ? 15 : 500 );
		$d    = array();
		foreach ( $rows as $x ) {
			$d[] = array( $x['label'], $x['cc'], self::i( $x['visits'] ), self::i( $x['visitors'] ) );
		}
		$out[] = self::ds( 'Cities', array( 'City', 'Country code', 'Visits', 'Visitors' ), $d, array( 'align' => array( 'L', 'L', 'R', 'R' ), 'ratios' => array( 4, 1.5, 1, 1 ) ) );
		return $out;
	}

	private static function ds_technology( $r, $f, $for ) {
		$n = 'pdf' === $for ? 8 : 100;
		return array(
			self::top_ds( 'Browsers', 'Browser', 'browser', $r, $f, $n ),
			self::top_ds( 'Operating systems', 'OS', 'os', $r, $f, $n ),
			self::top_ds( 'Devices', 'Device', 'device_type', $r, $f, 10 ),
			self::top_ds( 'Languages', 'Language', 'language', $r, $f, $n ),
			self::top_ds( 'Screen resolutions', 'Resolution', 'screen', $r, $f, $n ),
			self::top_ds( 'CPU cores', 'Logical cores', 'cores', $r, $f, 12, array(), array( 'pdf' => false ) ),
			self::top_ds( 'Device memory (GB)', 'Memory', 'memory', $r, $f, 12, array(), array( 'pdf' => false ) ),
			self::top_ds( 'Time zones', 'Zone', 'timezone', $r, $f, $n, array(), array( 'pdf' => false ) ),
			self::top_ds( 'Network / ISP', 'Provider', 'isp', $r, $f, $n, array(), array( 'pdf' => false ) ),
		);
	}

	private static function ds_events( $r, $f, $for ) {
		$rows = array();
		foreach ( VL_Stats::events( $r, $f, '', 'pdf' === $for ? 20 : 1000 ) as $x ) {
			$rows[] = array( $x['type'], $x['name'], $x['value'], self::i( $x['c'] ), self::i( $x['visitors'] ) );
		}
		return array( self::ds( 'Events', array( 'Type', 'Name', 'Value / URL', 'Count', 'Visitors' ), $rows, array( 'align' => array( 'L', 'L', 'L', 'R', 'R' ), 'ratios' => array( 1.3, 3, 4, 1, 1 ) ) ) );
	}

	private static function ds_security( $r, $f, $for ) {
		global $wpdb;
		$n   = 'pdf' === $for ? 15 : 500;
		$s   = VL_Security::summary( $r );
		$out = array();
		$out[] = self::ds( 'Security summary', array( 'Metric', 'Value' ), array(
			array( 'Crawler requests', self::i( $s['crawls'] ) ),
			array( 'Distinct crawler IPs', self::i( $s['crawler_ips'] ) ),
			array( 'Search-engine crawler requests', self::i( $s['search_crawls'] ) ),
			array( 'AI crawler requests', self::i( $s['ai_crawls'] ) ),
			array( 'Verified crawler IPs', self::i( $s['verified'] ) ),
			array( 'Fake / spoofed crawler IPs', self::i( $s['spoofed'] ) ),
			array( '404 errors', self::i( $s['errors404'] ) ),
			array( 'Distinct 404 URLs', self::i( $s['paths404'] ) ),
			array( 'Probe / exploit-scan requests', self::i( $s['probes'] ) ),
			array( 'Flood incidents (one IP)', self::i( $s['floods'] ) ),
			array( 'DDoS-style spikes', self::i( $s['ddos'] ) ),
		), array( 'align' => array( 'L', 'R' ), 'ratios' => array( 4, 1 ) ) );

		$rows = array();
		foreach ( VL_Security::bots( $r ) as $x ) {
			$rows[] = array( $x['bot_name'], $x['bot_class'], self::i( $x['requests'] ), self::i( $x['ips'] ), self::i( $x['pages'] ), self::i( $x['errors'] ), $x['last_seen'] );
		}
		$out[] = self::ds( 'Crawlers by bot', array( 'Bot', 'Class', 'Requests', 'IPs', 'Pages', '404s', 'Last seen' ), $rows, array( 'align' => array( 'L', 'L', 'R', 'R', 'R', 'R', 'L' ), 'ratios' => array( 3, 1.4, 1.2, 1, 1, 1, 2.4 ) ) );

		$cp   = VL_Security::crawled_pages( $r, array(), $n, 0 );
		$rows = array();
		foreach ( $cp['rows'] as $x ) {
			$title = $x['post_id'] ? get_the_title( (int) $x['post_id'] ) : '';
			$rows[] = array( $x['path'], $title, $x['post_type'], self::i( $x['crawls'] ), self::i( $x['bots'] ), self::i( $x['ips'] ), $x['bot_list'], $x['last_seen'] );
		}
		$out[] = self::ds( 'Most crawled pages & posts', array( 'Path', 'Title', 'Type', 'Crawls', 'Bots', 'IPs', 'Crawled by', 'Last crawl' ), $rows, array( 'align' => array( 'L', 'L', 'L', 'R', 'R', 'R', 'L', 'L' ), 'ratios' => array( 4, 3, 1.3, 1, 0.8, 0.8, 3, 2.2 ), 'pdf_cols' => array( 0, 3, 4, 6 ) ) );

		$ips  = VL_Security::bot_ips( $r, array(), $n, 0 );
		$rows = array();
		foreach ( $ips['rows'] as $x ) {
			$rows[] = array( $x['ip'], $x['bot_name'], $x['bot_class'], VL_Bots::verified_label( $x['verified'] ), $x['hostname'], self::i( $x['hits'] ), $x['first_seen'], $x['last_seen'] );
		}
		$out[] = self::ds( 'Crawler IP addresses', array( 'IP', 'Bot', 'Class', 'Verification', 'Host name', 'Requests', 'First seen', 'Last seen' ), $rows, array( 'align' => array( 'L', 'L', 'L', 'L', 'L', 'R', 'L', 'L' ), 'ratios' => array( 2.4, 2.2, 1.2, 2, 3.4, 1, 2.4, 2.4 ), 'pdf_cols' => array( 0, 1, 3, 5 ) ) );

		$e    = VL_Security::errors404( $r, array(), $n, 0 );
		$rows = array();
		foreach ( $e['rows'] as $x ) {
			$rows[] = array( $x['path'], self::i( $x['hits'] ), self::i( $x['ips'] ), self::i( $x['human'] ), self::i( $x['bot'] ), $x['flag'] ? 'probe' : '', $x['referrer'], $x['last_seen'] );
		}
		$out[] = self::ds( '404 errors by URL', array( 'URL', 'Hits', 'IPs', 'Visitors', 'Bots', 'Flag', 'Referrer', 'Last seen' ), $rows, array( 'align' => array( 'L', 'R', 'R', 'R', 'R', 'L', 'L', 'L' ), 'ratios' => array( 5, 1, 1, 1, 1, 1, 3, 2.4 ), 'pdf_cols' => array( 0, 1, 2, 5 ) ) );

		$rows = array();
		foreach ( VL_Security::scanners( $r ) as $x ) {
			$rows[] = array( $x['ip'], self::i( $x['hits'] ), self::i( $x['paths'] ), self::i( $x['probes'] ), $x['bot_name'], $x['last_seen'] );
		}
		$out[] = self::ds( 'Scanner IPs (many distinct 404 URLs)', array( 'IP', '404 hits', 'Distinct URLs', 'Probe hits', 'Bot', 'Last seen' ), $rows, array( 'align' => array( 'L', 'R', 'R', 'R', 'L', 'L' ), 'ratios' => array( 2.5, 1, 1.4, 1.2, 2, 2.4 ) ) );

		$rows = array();
		foreach ( VL_Security::incidents( $r, $n ) as $x ) {
			$rows[] = array( $x['ts'], 'ddos' === $x['kind'] ? 'DDoS-style spike' : 'Flood (single IP)', $x['ip'], self::i( $x['hits'] ), $x['note'] );
		}
		$out[] = self::ds( 'Flood / DDoS incidents', array( 'Time', 'Type', 'IP', 'Requests / min', 'Details' ), $rows, array( 'align' => array( 'L', 'L', 'L', 'R', 'L' ), 'ratios' => array( 2.4, 2.4, 2.2, 1.4, 5 ) ) );
		return $out;
	}

	/** Generator streaming raw visits. */
	private static function ds_raw_visits( $r, $f, $for ) {
		return array( self::ds( 'Raw visits', array( 'ID', 'Started', 'Last seen', 'IP', 'IP tag', 'Visitor ID', 'New visitor', 'Country code', 'Country', 'Region', 'City', 'Browser', 'OS', 'Device', 'Language', 'Screen', 'Source type', 'Referrer domain', 'Search engine / network', 'Keyword', 'UTM source', 'UTM medium', 'UTM campaign', 'Entry URL', 'Exit URL', 'Pageviews', 'Events', 'Duration (s)', 'Bounce' ), self::raw_visits( $r, $f, 'csv' === $for ? self::RAW_LIMIT_CSV : self::RAW_LIMIT_XLSX ), array( 'pdf' => false ) ) );
	}

	private static function raw_visits( $r, $f, $limit ) {
		global $wpdb;
		list( $w, $a ) = VL_Stats::sess_where( $r, $f );
		$last = 0;
		$done = 0;
		while ( $done < $limit ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT s.*, t.tag ip_tag FROM ' . VL_DB::t( 'sessions' ) . ' s LEFT JOIN ' . VL_DB::t( 'ip_tags' ) . " t ON t.ip = s.ip WHERE {$w} AND s.id > %d ORDER BY s.id ASC LIMIT 2000", array_merge( $a, array( $last ) ) ),
				ARRAY_A
			);
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $s ) {
				$last = (int) $s['id'];
				$done++;
				yield array( (int) $s['id'], $s['started'], $s['last_seen'], $s['ip'], (string) $s['ip_tag'], $s['visitor_id'], (int) $s['is_new_visitor'], $s['country_code'], $s['country'], $s['region'], $s['city'], trim( $s['browser'] . ' ' . $s['browser_version'] ), trim( $s['os'] . ' ' . $s['os_version'] ), $s['device_type'], $s['language'], $s['screen'], $s['referrer_type'], $s['referrer_domain'], $s['search_engine'], $s['search_keyword'], $s['utm_source'], $s['utm_medium'], $s['utm_campaign'], $s['entry_url'], $s['exit_url'], (int) $s['pageviews'], (int) $s['events'], (int) $s['duration'], (int) $s['is_bounce'] );
				if ( $done >= $limit ) {
					return;
				}
			}
		}
	}

	private static function ds_raw_hits( $r, $f, $for ) {
		return array( self::ds( 'Raw pageviews', array( 'ID', 'Time', 'Visit ID', 'Path', 'Full URL', 'Title', 'Post ID', 'Post type', 'Came from (internal)', 'Entry page', 'Time on page (s)', 'Scroll depth (%)' ), self::raw_hits( $r, $f, 'csv' === $for ? self::RAW_LIMIT_CSV : self::RAW_LIMIT_XLSX ), array( 'pdf' => false ) ) );
	}

	private static function raw_hits( $r, $f, $limit ) {
		global $wpdb;
		list( $w, $a ) = VL_Stats::sess_where( null, $f );
		$last = 0;
		$done = 0;
		while ( $done < $limit ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT h.* FROM ' . VL_DB::t( 'hits' ) . ' h INNER JOIN ' . VL_DB::t( 'sessions' ) . " s ON s.id = h.session_id WHERE h.ts BETWEEN %s AND %s AND {$w} AND h.id > %d ORDER BY h.id ASC LIMIT 2000", array_merge( array( $r['from'], $r['to'] ), $a, array( $last ) ) ),
				ARRAY_A
			);
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $h ) {
				$last = (int) $h['id'];
				$done++;
				yield array( (int) $h['id'], $h['ts'], (int) $h['session_id'], $h['path'], $h['url'], $h['title'], (int) $h['post_id'], $h['post_type'], $h['from_path'], (int) $h['is_entry'], (int) $h['time_on_page'], (int) $h['scroll_depth'] );
				if ( $done >= $limit ) {
					return;
				}
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Writers                                                             */
	/* ------------------------------------------------------------------ */

	private static function neutralise( $v ) {
		if ( is_string( $v ) && '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $v;
		}
		return $v;
	}

	public static function csv( $datasets, $meta ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $meta['file'] . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'VisitorLens analytics report' ) );
		fputcsv( $out, array( 'Site', $meta['site'] ) );
		fputcsv( $out, array( 'Period', $meta['from'] . ' to ' . $meta['to'] ) );
		fputcsv( $out, array( 'Generated', $meta['generated'] ) );
		if ( $meta['filters'] ) {
			fputcsv( $out, array( 'Filters', $meta['filters'] ) );
		}
		foreach ( $datasets as $d ) {
			fputcsv( $out, array() );
			fputcsv( $out, array( '## ' . $d['title'] ) );
			fputcsv( $out, $d['heads'] );
			foreach ( $d['rows'] as $row ) {
				fputcsv( $out, array_map( array( __CLASS__, 'neutralise' ), $row ) );
			}
		}
		fclose( $out ); // phpcs:ignore
	}

	public static function xlsx( $datasets, $meta ) {
		$x     = new VL_XLSX();
		$intro = array( 'VisitorLens analytics report', $meta['site'], 'Period: ' . $meta['from'] . ' to ' . $meta['to'], 'Generated: ' . $meta['generated'] );
		if ( $meta['filters'] ) {
			$intro[] = 'Filters: ' . $meta['filters'];
		}
		$first = true;
		foreach ( $datasets as $d ) {
			$lines = $first ? $intro : array( $d['title'], 'Period: ' . $meta['from'] . ' to ' . $meta['to'] );
			if ( $first ) {
				$lines[] = '';
				$lines[] = $d['title'];
			}
			$first = false;
			$x->sheet( $d['title'], $d['heads'], $d['rows'], $lines );
		}
		if ( ! $datasets ) {
			$x->sheet( 'Report', array( 'Info' ), array( array( 'No sections selected.' ) ), $intro );
		}
		$x->output( $meta['file'] . '.xlsx' );
	}

	public static function pdf( $datasets, $meta, $r, $f ) {
		$brand = 'VisitorLens';
		$pdf   = new VL_PDF( $brand . ' - ' . $meta['site'], $brand . '  |  ' . $meta['site'] . '  |  ' . $meta['from'] . ' to ' . $meta['to'] );
		$pdf->banner( 'Visitor Analytics Report', $meta['site'], 'Period: ' . $meta['from'] . ' to ' . $meta['to'] . '    Generated: ' . $meta['generated'] . ( $meta['filters'] ? '    Filters: ' . $meta['filters'] : '' ) );

		foreach ( $datasets as $d ) {
			if ( 'Summary' === $d['title'] && ! empty( $d['meta'] ) ) {
				$s = $d['meta']['summary'];
				$p = $d['meta']['previous'];
				$ch = function ( $a, $b ) {
					return $b ? ( ( $a >= $b ? '+' : '-' ) . abs( round( ( $a - $b ) / $b * 100 ) ) . '% vs previous' ) : '';
				};
				$pdf->kpis( array(
					array( 'Visitors', number_format( $s['visitors'] ), $ch( $s['visitors'], $p['visitors'] ) ),
					array( 'Visits', number_format( $s['visits'] ), $ch( $s['visits'], $p['visits'] ) ),
					array( 'Pageviews', number_format( $s['pageviews'] ), $ch( $s['pageviews'], $p['pageviews'] ) ),
					array( 'Bounce rate', round( $s['bounce'] ) . '%', '' ),
					array( 'Avg. visit duration', VL_Stats::dur( $s['duration'] ), '' ),
					array( 'Pages / visit', (string) $s['pages_per_visit'], '' ),
					array( 'New visits', $s['visits'] ? round( $s['new_visits'] / $s['visits'] * 100 ) . '%' : '-', '' ),
					array( 'Events', number_format( $s['events'] ), '' ),
				) );
			} elseif ( ! empty( $d['chart'] ) ) {
				$labels = array();
				foreach ( array_keys( $d['chart'] ) as $k ) {
					$labels[] = 'hour' === $r['group'] ? substr( $k, 11 ) . 'h' : ( 'month' === $r['group'] ? $k : substr( $k, 5 ) );
				}
				$pdf->heading( 'Traffic over time' );
				$pdf->line_chart( $labels, array(
					array( 'name' => 'Visitors', 'data' => array_column( $d['chart'], 'visitors' ), 'color' => '#2a78d6' ),
					array( 'name' => 'Visits', 'data' => array_column( $d['chart'], 'visits' ), 'color' => '#1baf7a' ),
					array( 'name' => 'Pageviews', 'data' => array_column( $d['chart'], 'pageviews' ), 'color' => '#eb6834' ),
				) );
			}
			if ( empty( $d['pdf'] ) ) {
				continue;
			}
			$pdf->heading( $d['title'], 2 );
			$rows = array_slice( is_array( $d['rows'] ) ? $d['rows'] : iterator_to_array( $d['rows'], false ), 0, 25 );
			if ( $d['bars'] && $rows ) {
				$items = array();
				foreach ( array_slice( $rows, 0, 8 ) as $row ) {
					$items[] = array( $row[0], (int) $row[ isset( $d['bar_col'] ) ? $d['bar_col'] : 1 ] );
				}
				$pdf->bars( $items );
			}
			$heads  = $d['heads'];
			$ratios = $d['ratios'];
			$align  = $d['align'];
			if ( ! empty( $d['pdf_cols'] ) ) {
				$keep   = $d['pdf_cols'];
				$heads  = array_values( array_intersect_key( $heads, array_flip( $keep ) ) );
				$ratios = $ratios ? array_values( array_intersect_key( $ratios, array_flip( $keep ) ) ) : array();
				$align  = $align ? array_values( array_intersect_key( $align, array_flip( $keep ) ) ) : array();
				$rows   = array_map( function ( $row ) use ( $keep ) {
					return array_values( array_intersect_key( $row, array_flip( $keep ) ) );
				}, $rows );
			}
			$pdf->table( $heads, $rows, $ratios, $align );
		}
		$pdf->output( $meta['file'] . '.pdf' );
	}

	/* ------------------------------------------------------------------ */
	/* Request handler                                                     */
	/* ------------------------------------------------------------------ */

	public static function handle() {
		if ( ! current_user_can( VL_Extras::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to export reports.', 'visitorlens' ) );
		}
		check_admin_referer( 'vl_export_report' );
		@set_time_limit( 300 ); // phpcs:ignore
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		$key  = isset( $_POST['vl_range'] ) ? sanitize_key( wp_unslash( $_POST['vl_range'] ) ) : '30d';
		$from = isset( $_POST['vl_from'] ) ? sanitize_text_field( wp_unslash( $_POST['vl_from'] ) ) : '';
		$to   = isset( $_POST['vl_to'] ) ? sanitize_text_field( wp_unslash( $_POST['vl_to'] ) ) : '';
		$r    = VL_Stats::range( $key, $from, $to );
		$f    = array();
		if ( ! empty( $_POST['filters'] ) ) {
			$decoded = json_decode( wp_unslash( $_POST['filters'] ), true ); // phpcs:ignore
			$f       = VL_Stats::clean_filters( $decoded );
		}
		$all = array_keys( self::sections() );
		$sel = isset( $_POST['sections'] ) && is_array( $_POST['sections'] ) ? array_values( array_intersect( $all, array_map( 'sanitize_key', wp_unslash( $_POST['sections'] ) ) ) ) : array();
		if ( ! $sel ) {
			$sel = array( 'summary', 'daily', 'pages' );
		}
		$fmt = isset( $_POST['format'] ) ? sanitize_key( wp_unslash( $_POST['format'] ) ) : 'xlsx';
		if ( ! in_array( $fmt, array( 'csv', 'xlsx', 'pdf' ), true ) ) {
			$fmt = 'xlsx';
		}

		$labels = VL_Stats::filter_labels();
		$fl     = array();
		foreach ( $f as $k => $v ) {
			$fl[] = ( isset( $labels[ $k ] ) ? $labels[ $k ] : $k ) . '=' . $v;
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$meta = array(
			'site'      => wp_specialchars_decode( get_bloginfo( 'name' ) ) . ' (' . $host . ')',
			'from'      => substr( $r['from'], 0, 10 ),
			'to'        => substr( $r['to'], 0, 10 ),
			'generated' => current_time( 'Y-m-d H:i' ),
			'filters'   => implode( '; ', $fl ),
			'file'      => 'visitorlens-report-' . substr( $r['from'], 0, 10 ) . '_to_' . substr( $r['to'], 0, 10 ),
		);

		$datasets = self::build( $r, $f, $sel, $fmt );
		if ( ob_get_length() ) {
			ob_end_clean();
		}
		if ( 'csv' === $fmt ) {
			self::csv( $datasets, $meta );
		} elseif ( 'pdf' === $fmt ) {
			self::pdf( $datasets, $meta, $r, $f );
		} else {
			self::xlsx( $datasets, $meta );
		}
		exit;
	}
}
