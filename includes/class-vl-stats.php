<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Query layer. Every report takes a $range (see range()) and a $filters array
 * (segmentation, see sess_where()).
 */
class VL_Stats {

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	private static function t( $n ) {
		return VL_DB::t( $n );
	}

	private static function q( $sql, $args ) {
		global $wpdb;
		return $args ? $wpdb->prepare( $sql, $args ) : $sql; // phpcs:ignore
	}

	public static function now_ts() {
		return current_time( 'timestamp' );
	}

	public static function dur( $s ) {
		$s = (int) round( $s );
		if ( $s < 60 ) {
			return $s . 's';
		}
		if ( $s < 3600 ) {
			return floor( $s / 60 ) . 'm ' . ( $s % 60 ) . 's';
		}
		return floor( $s / 3600 ) . 'h ' . floor( ( $s % 3600 ) / 60 ) . 'm';
	}

	/**
	 * Build a date range from a preset key or custom dates.
	 *
	 * @return array{from:string,to:string,group:string,key:string,label:string}
	 */
	public static function range( $key = '7d', $from = '', $to = '' ) {
		$now   = self::now_ts();
		$today = gmdate( 'Y-m-d', $now );
		$end   = $today . ' 23:59:59';
		$label = '';

		switch ( $key ) {
			case 'today':
				$f = $today . ' 00:00:00';
				$label = __( 'Today', 'visitorlens' );
				break;
			case 'yesterday':
				$y     = gmdate( 'Y-m-d', $now - DAY_IN_SECONDS );
				$f     = $y . ' 00:00:00';
				$end   = $y . ' 23:59:59';
				$label = __( 'Yesterday', 'visitorlens' );
				break;
			case '30d':
				$f = gmdate( 'Y-m-d', $now - 29 * DAY_IN_SECONDS ) . ' 00:00:00';
				$label = __( 'Last 30 days', 'visitorlens' );
				break;
			case '90d':
				$f = gmdate( 'Y-m-d', $now - 89 * DAY_IN_SECONDS ) . ' 00:00:00';
				$label = __( 'Last 90 days', 'visitorlens' );
				break;
			case 'month':
				$f = gmdate( 'Y-m-01', $now ) . ' 00:00:00';
				$label = __( 'This month', 'visitorlens' );
				break;
			case 'lastmonth':
				$first = strtotime( gmdate( 'Y-m-01', $now ) . ' UTC' );
				$f     = gmdate( 'Y-m-01', strtotime( '-1 month', $first ) ) . ' 00:00:00';
				$end   = gmdate( 'Y-m-d', $first - DAY_IN_SECONDS ) . ' 23:59:59';
				$label = __( 'Last month', 'visitorlens' );
				break;
			case 'year':
				$f = gmdate( 'Y-01-01', $now ) . ' 00:00:00';
				$label = __( 'This year', 'visitorlens' );
				break;
			case 'all':
				global $wpdb;
				$min = $wpdb->get_var( 'SELECT MIN(started) FROM ' . self::t( 'sessions' ) );
				$f   = $min ? substr( $min, 0, 10 ) . ' 00:00:00' : gmdate( 'Y-m-d', $now - 29 * DAY_IN_SECONDS ) . ' 00:00:00';
				$label = __( 'All time', 'visitorlens' );
				break;
			case 'custom':
				$okf = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from );
				$okt = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to );
				if ( $okf && $okt && $from <= $to ) {
					$f     = $from . ' 00:00:00';
					$end   = $to . ' 23:59:59';
					$label = $from . ' → ' . $to;
					break;
				}
				// fall through to 7d.
			case '7d':
			default:
				$key   = '7d';
				$f     = gmdate( 'Y-m-d', $now - 6 * DAY_IN_SECONDS ) . ' 00:00:00';
				$label = __( 'Last 7 days', 'visitorlens' );
		}

		$span = max( 1, (int) ceil( ( strtotime( $end . ' UTC' ) - strtotime( $f . ' UTC' ) ) / DAY_IN_SECONDS ) );
		$group = $span <= 2 ? 'hour' : ( $span <= 120 ? 'day' : 'month' );

		return array( 'from' => $f, 'to' => $end, 'group' => $group, 'key' => $key, 'label' => $label, 'days' => $span );
	}

	/** Same length period immediately before $r. */
	public static function prev_range( $r ) {
		$len = strtotime( $r['to'] . ' UTC' ) - strtotime( $r['from'] . ' UTC' ) + 1;
		$to  = strtotime( $r['from'] . ' UTC' ) - 1;
		return array_merge( $r, array( 'from' => gmdate( 'Y-m-d H:i:s', $to - $len + 1 ), 'to' => gmdate( 'Y-m-d H:i:s', $to ) ) );
	}

	/** Segmentation filter definitions (key => label). */
	public static function filter_labels() {
		return array(
			'ip'            => __( 'IP address (* wildcard)', 'visitorlens' ),
			'country'       => __( 'Country (code or name)', 'visitorlens' ),
			'city'          => __( 'City', 'visitorlens' ),
			'referrer'      => __( 'Referrer domain', 'visitorlens' ),
			'referrer_type' => __( 'Source type', 'visitorlens' ),
			'search_engine' => __( 'Search engine / network', 'visitorlens' ),
			'keyword'       => __( 'Search keyword contains', 'visitorlens' ),
			'entry_page'    => __( 'Entry page contains', 'visitorlens' ),
			'visited_page'  => __( 'Visited page contains', 'visitorlens' ),
			'bounced'       => __( 'Bounce', 'visitorlens' ),
			'visitor_type'  => __( 'Visitor type', 'visitorlens' ),
			'device'        => __( 'Device', 'visitorlens' ),
			'browser'       => __( 'Browser', 'visitorlens' ),
			'os'            => __( 'Operating system', 'visitorlens' ),
			'language'      => __( 'Language', 'visitorlens' ),
			'screen'        => __( 'Screen (e.g. 1920x1080)', 'visitorlens' ),
			'utm_source'    => __( 'UTM source', 'visitorlens' ),
			'utm_medium'    => __( 'UTM medium', 'visitorlens' ),
			'utm_campaign'  => __( 'UTM campaign', 'visitorlens' ),
			'tag'           => __( 'IP tag', 'visitorlens' ),
		);
	}

	public static function clean_filters( $in ) {
		$out = array();
		if ( ! is_array( $in ) ) {
			return $out;
		}
		foreach ( array_keys( self::filter_labels() ) as $k ) {
			if ( isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) && '' !== trim( (string) $in[ $k ] ) ) {
				$out[ $k ] = mb_substr( sanitize_text_field( (string) $in[ $k ] ), 0, 190 );
			}
		}
		if ( ! empty( $in['bots'] ) ) {
			$out['bots'] = 1;
		}
		return $out;
	}

	/**
	 * @return array [ string $where_sql, array $args ]
	 */
	public static function sess_where( $range, $f, $a = 's' ) {
		global $wpdb;
		$w    = array();
		$args = array();
		$f    = is_array( $f ) ? $f : array();

		if ( $range ) {
			$w[]    = "{$a}.started BETWEEN %s AND %s";
			$args[] = $range['from'];
			$args[] = $range['to'];
		}
		if ( empty( $f['bots'] ) ) {
			$w[] = "{$a}.is_bot = 0";
		}

		$eq = array(
			'city' => 'city', 'device' => 'device_type', 'browser' => 'browser', 'os' => 'os', 'language' => 'language',
			'search_engine' => 'search_engine', 'referrer' => 'referrer_domain', 'referrer_type' => 'referrer_type',
			'utm_source' => 'utm_source', 'utm_medium' => 'utm_medium', 'utm_campaign' => 'utm_campaign', 'screen' => 'screen',
		);
		foreach ( $eq as $k => $col ) {
			if ( isset( $f[ $k ] ) && '' !== $f[ $k ] ) {
				$w[]    = "{$a}.{$col} = %s";
				$args[] = $f[ $k ];
			}
		}
		if ( ! empty( $f['country'] ) ) {
			if ( 2 === strlen( $f['country'] ) ) {
				$w[]    = "{$a}.country_code = %s";
				$args[] = strtoupper( $f['country'] );
			} else {
				$w[]    = "{$a}.country LIKE %s";
				$args[] = '%' . $wpdb->esc_like( $f['country'] ) . '%';
			}
		}
		if ( ! empty( $f['ip'] ) ) {
			if ( false !== strpos( $f['ip'], '*' ) ) {
				$w[]    = "{$a}.ip LIKE %s";
				$args[] = str_replace( '*', '%', $wpdb->esc_like( $f['ip'] ) );
			} else {
				$w[]    = "{$a}.ip = %s";
				$args[] = $f['ip'];
			}
		}
		if ( ! empty( $f['keyword'] ) ) {
			$w[]    = "{$a}.search_keyword LIKE %s";
			$args[] = '%' . $wpdb->esc_like( $f['keyword'] ) . '%';
		}
		if ( ! empty( $f['entry_page'] ) ) {
			$w[]    = "{$a}.entry_url LIKE %s";
			$args[] = '%' . $wpdb->esc_like( $f['entry_page'] ) . '%';
		}
		if ( ! empty( $f['visited_page'] ) ) {
			$w[]    = "EXISTS (SELECT 1 FROM " . self::t( 'hits' ) . " fh WHERE fh.session_id = {$a}.id AND fh.path LIKE %s)";
			$args[] = '%' . $wpdb->esc_like( $f['visited_page'] ) . '%';
		}
		if ( isset( $f['bounced'] ) && in_array( (string) $f['bounced'], array( '0', '1' ), true ) ) {
			$w[]    = "{$a}.is_bounce = %d";
			$args[] = (int) $f['bounced'];
		}
		if ( ! empty( $f['visitor_type'] ) ) {
			$w[]    = "{$a}.is_new_visitor = %d";
			$args[] = ( 'new' === $f['visitor_type'] ) ? 1 : 0;
		}
		if ( ! empty( $f['tag'] ) ) {
			$w[]    = "{$a}.ip IN (SELECT ip FROM " . self::t( 'ip_tags' ) . ' WHERE tag = %s)';
			$args[] = $f['tag'];
		}

		// Lets modules (e.g. Traffic Quality) narrow every session report; unchanged unless a module opts in.
		$sql = apply_filters( 'vl_sess_where_sql', $w ? implode( ' AND ', $w ) : '1=1', $a );

		return array( $sql, $args );
	}

	private static function bucket_expr( $col, $group ) {
		if ( 'hour' === $group ) {
			return "CONCAT(DATE({$col}), ' ', LPAD(HOUR({$col}), 2, '0'))";
		}
		if ( 'month' === $group ) {
			return "CONCAT(YEAR({$col}), '-', LPAD(MONTH({$col}), 2, '0'))";
		}
		return "DATE({$col})";
	}

	/** Ordered list of bucket keys covering the range. */
	public static function buckets( $r ) {
		$out = array();
		$t   = strtotime( $r['from'] . ' UTC' );
		$end = strtotime( $r['to'] . ' UTC' );
		if ( 'hour' === $r['group'] ) {
			for ( ; $t <= $end; $t += HOUR_IN_SECONDS ) {
				$out[] = gmdate( 'Y-m-d H', $t );
			}
		} elseif ( 'day' === $r['group'] ) {
			for ( ; $t <= $end; $t += DAY_IN_SECONDS ) {
				$out[] = gmdate( 'Y-m-d', $t );
			}
		} else {
			$t = strtotime( gmdate( 'Y-m-01', $t ) . ' UTC' );
			while ( $t <= $end ) {
				$out[] = gmdate( 'Y-m', $t );
				$t     = strtotime( '+1 month', $t );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Core reports                                                        */
	/* ------------------------------------------------------------------ */

	public static function summary( $r, $f ) {
		global $wpdb;
		list( $w, $a ) = self::sess_where( $r, $f );
		$row = $wpdb->get_row(
			self::q( 'SELECT COUNT(DISTINCT s.visitor_id) visitors, COUNT(*) visits, COALESCE(SUM(s.pageviews),0) pageviews, COALESCE(AVG(s.is_bounce)*100,0) bounce, COALESCE(AVG(s.duration),0) duration, COALESCE(SUM(s.is_new_visitor),0) new_visits, COALESCE(SUM(s.events),0) events FROM ' . self::t( 'sessions' ) . " s WHERE {$w}", $a ),
			ARRAY_A
		);
		$row = $row ? $row : array( 'visitors' => 0, 'visits' => 0, 'pageviews' => 0, 'bounce' => 0, 'duration' => 0, 'new_visits' => 0, 'events' => 0 );
		$row['pages_per_visit'] = $row['visits'] ? round( $row['pageviews'] / $row['visits'], 2 ) : 0;
		return $row;
	}

	public static function timeseries( $r, $f ) {
		global $wpdb;
		$keys = self::buckets( $r );
		$out  = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = array( 'visitors' => 0, 'visits' => 0, 'pageviews' => 0 );
		}

		list( $w, $a ) = self::sess_where( $r, $f );
		$b             = self::bucket_expr( 's.started', $r['group'] );
		$rows          = $wpdb->get_results( self::q( "SELECT {$b} k, COUNT(*) visits, COUNT(DISTINCT s.visitor_id) visitors FROM " . self::t( 'sessions' ) . " s WHERE {$w} GROUP BY k", $a ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$k = ( 'hour' === $r['group'] ) ? $row['k'] : $row['k'];
			$k = ( 'hour' === $r['group'] ) ? substr( $k, 0, 13 ) : $k;
			if ( isset( $out[ $k ] ) ) {
				$out[ $k ]['visits']   = (int) $row['visits'];
				$out[ $k ]['visitors'] = (int) $row['visitors'];
			}
		}

		list( $w2, $a2 ) = self::sess_where( null, $f );
		$b2   = self::bucket_expr( 'h.ts', $r['group'] );
		$rows = $wpdb->get_results(
			self::q( "SELECT {$b2} k, COUNT(*) pv FROM " . self::t( 'hits' ) . ' h INNER JOIN ' . self::t( 'sessions' ) . " s ON s.id = h.session_id WHERE h.ts BETWEEN %s AND %s AND {$w2} GROUP BY k", array_merge( array( $r['from'], $r['to'] ), $a2 ) ),
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$k = ( 'hour' === $r['group'] ) ? substr( $row['k'], 0, 13 ) : $row['k'];
			if ( isset( $out[ $k ] ) ) {
				$out[ $k ]['pageviews'] = (int) $row['pv'];
			}
		}
		return $out;
	}

	/**
	 * Top values of a session column.
	 */
	public static function top( $col, $r, $f, $limit = 10, $offset = 0 ) {
		global $wpdb;
		$allowed = array( 'country_code', 'country', 'city', 'region', 'browser', 'os', 'device_type', 'language', 'referrer_domain', 'search_engine', 'search_keyword', 'screen', 'referrer_type', 'utm_campaign', 'utm_source', 'utm_medium', 'cores', 'connection_type', 'memory', 'timezone', 'pixel_ratio', 'isp', 'entry_url' );
		if ( ! in_array( $col, $allowed, true ) ) {
			return array();
		}
		list( $w, $a ) = self::sess_where( $r, $f );
		$extra = '';
		if ( 'search_keyword' === $col ) {
			$extra = ", MAX(s.search_engine) engine";
		}
		$sql = "SELECT s.{$col} label, COUNT(*) visits, COUNT(DISTINCT s.visitor_id) visitors, MAX(s.country_code) cc{$extra} FROM " . self::t( 'sessions' ) . " s WHERE {$w} AND s.{$col} <> '' GROUP BY s.{$col} ORDER BY visits DESC, label ASC LIMIT %d OFFSET %d";
		return (array) $wpdb->get_results( self::q( $sql, array_merge( $a, array( (int) $limit, (int) $offset ) ) ), ARRAY_A );
	}

	/** Count for percentage bars. */
	public static function visits_total( $r, $f ) {
		global $wpdb;
		list( $w, $a ) = self::sess_where( $r, $f );
		return (int) $wpdb->get_var( self::q( 'SELECT COUNT(*) FROM ' . self::t( 'sessions' ) . " s WHERE {$w}", $a ) );
	}

	public static function source_types( $r, $f ) {
		global $wpdb;
		list( $w, $a ) = self::sess_where( $r, $f );
		return (array) $wpdb->get_results( self::q( 'SELECT s.referrer_type label, COUNT(*) visits, COUNT(DISTINCT s.visitor_id) visitors FROM ' . self::t( 'sessions' ) . " s WHERE {$w} GROUP BY s.referrer_type ORDER BY visits DESC", $a ), ARRAY_A );
	}

	public static function hours( $r, $f ) {
		global $wpdb;
		list( $w, $a ) = self::sess_where( $r, $f );
		$rows = $wpdb->get_results( self::q( 'SELECT HOUR(s.started) k, COUNT(*) c FROM ' . self::t( 'sessions' ) . " s WHERE {$w} GROUP BY k", $a ), ARRAY_A );
		$out  = array_fill( 0, 24, 0 );
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['k'] ] = (int) $row['c'];
		}
		return $out;
	}

	public static function weekdays( $r, $f ) {
		global $wpdb;
		list( $w, $a ) = self::sess_where( $r, $f );
		$rows = $wpdb->get_results( self::q( 'SELECT DAYOFWEEK(s.started) k, COUNT(*) c FROM ' . self::t( 'sessions' ) . " s WHERE {$w} GROUP BY k", $a ), ARRAY_A );
		$out  = array_fill( 1, 7, 0 );
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['k'] ] = (int) $row['c'];
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Pages / posts                                                       */
	/* ------------------------------------------------------------------ */

	private static function hit_base( $r, $f, $extra_sql = '', $extra_args = array() ) {
		list( $w, $a ) = self::sess_where( null, $f );
		$sql  = ' FROM ' . self::t( 'hits' ) . ' h INNER JOIN ' . self::t( 'sessions' ) . ' s ON s.id = h.session_id WHERE h.ts BETWEEN %s AND %s AND ' . $w . $extra_sql;
		$args = array_merge( array( $r['from'], $r['to'] ), $a, $extra_args );
		return array( $sql, $args );
	}

	public static function pages( $r, $f, $opts = array() ) {
		global $wpdb;
		$opts = array_merge( array( 'limit' => 25, 'offset' => 0, 'q' => '', 'post_type' => '', 'order' => 'views' ), $opts );

		$extra = '';
		$ea    = array();
		if ( '' !== $opts['q'] ) {
			$like  = '%' . $wpdb->esc_like( $opts['q'] ) . '%';
			$extra .= ' AND (h.path LIKE %s OR h.title LIKE %s)';
			$ea[]  = $like;
			$ea[]  = $like;
		}
		if ( '' !== $opts['post_type'] ) {
			$extra .= ' AND h.post_type = %s';
			$ea[]   = $opts['post_type'];
		}
		list( $base, $args ) = self::hit_base( $r, $f, $extra, $ea );

		$order = in_array( $opts['order'], array( 'views', 'visitors', 'avg_time', 'avg_scroll', 'entries' ), true ) ? $opts['order'] : 'views';

		$total = (int) $wpdb->get_var( self::q( 'SELECT COUNT(DISTINCT h.path)' . $base, $args ) );

		$sql  = 'SELECT h.path, MAX(h.title) title, MAX(h.post_id) post_id, MAX(h.post_type) post_type, COUNT(*) views, COUNT(DISTINCT h.visitor_id) visitors,
			COALESCE(AVG(NULLIF(h.time_on_page,0)),0) avg_time, COALESCE(AVG(NULLIF(h.scroll_depth,0)),0) avg_scroll,
			COALESCE(SUM(h.is_entry),0) entries,
			COALESCE(SUM(CASE WHEN h.is_entry = 1 AND s.pageviews = 1 THEN 1 ELSE 0 END),0) bounces,
			COALESCE(SUM(CASE WHEN s.exit_hit_id = h.id THEN 1 ELSE 0 END),0) exits' . $base . ' GROUP BY h.path ORDER BY ' . $order . ' DESC, h.path ASC LIMIT %d OFFSET %d';
		$rows = (array) $wpdb->get_results( self::q( $sql, array_merge( $args, array( (int) $opts['limit'], (int) $opts['offset'] ) ) ), ARRAY_A );

		return array( 'rows' => $rows, 'total' => $total );
	}

	public static function page_summary( $path, $r, $f ) {
		global $wpdb;
		list( $base, $args ) = self::hit_base( $r, $f, ' AND h.path = %s', array( $path ) );
		$row = $wpdb->get_row(
			self::q( 'SELECT MAX(h.title) title, MAX(h.post_id) post_id, MAX(h.post_type) post_type, COUNT(*) views, COUNT(DISTINCT h.visitor_id) visitors, COALESCE(AVG(NULLIF(h.time_on_page,0)),0) avg_time, COALESCE(AVG(NULLIF(h.scroll_depth,0)),0) avg_scroll, COALESCE(SUM(h.is_entry),0) entries, COALESCE(SUM(CASE WHEN h.is_entry = 1 AND s.pageviews = 1 THEN 1 ELSE 0 END),0) bounces, COALESCE(SUM(CASE WHEN s.exit_hit_id = h.id THEN 1 ELSE 0 END),0) exits' . $base, $args ),
			ARRAY_A
		);
		return $row ? $row : array();
	}

	public static function page_timeseries( $path, $r, $f ) {
		global $wpdb;
		$keys = self::buckets( $r );
		$out  = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = array( 'views' => 0, 'visitors' => 0 );
		}
		list( $base, $args ) = self::hit_base( $r, $f, ' AND h.path = %s', array( $path ) );
		$b    = self::bucket_expr( 'h.ts', $r['group'] );
		$rows = $wpdb->get_results( self::q( "SELECT {$b} k, COUNT(*) views, COUNT(DISTINCT h.visitor_id) visitors" . $base . ' GROUP BY k', $args ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$k = ( 'hour' === $r['group'] ) ? substr( $row['k'], 0, 13 ) : $row['k'];
			if ( isset( $out[ $k ] ) ) {
				$out[ $k ] = array( 'views' => (int) $row['views'], 'visitors' => (int) $row['visitors'] );
			}
		}
		return $out;
	}

	/** Dimension breakdown of a single page; $entry_only limits to sessions that landed on the page. */
	public static function page_dim( $path, $col, $r, $f, $entry_only = false, $limit = 10 ) {
		global $wpdb;
		$allowed = array( 'country_code', 'country', 'city', 'browser', 'os', 'device_type', 'language', 'referrer_domain', 'search_engine', 'search_keyword', 'referrer_type', 'screen' );
		if ( ! in_array( $col, $allowed, true ) ) {
			return array();
		}
		$extra = ' AND h.path = %s' . ( $entry_only ? ' AND h.is_entry = 1' : '' ) . " AND s.{$col} <> ''";
		list( $base, $args ) = self::hit_base( $r, $f, $extra, array( $path ) );
		return (array) $wpdb->get_results( self::q( "SELECT s.{$col} label, COUNT(*) visits, COUNT(DISTINCT h.visitor_id) visitors, MAX(s.country_code) cc" . $base . " GROUP BY s.{$col} ORDER BY visits DESC LIMIT %d", array_merge( $args, array( (int) $limit ) ) ), ARRAY_A );
	}

	public static function page_internal_from( $path, $r, $f, $limit = 10 ) {
		global $wpdb;
		list( $base, $args ) = self::hit_base( $r, $f, " AND h.path = %s AND h.from_path <> ''", array( $path ) );
		return (array) $wpdb->get_results( self::q( 'SELECT h.from_path label, COUNT(*) visits' . $base . ' GROUP BY h.from_path ORDER BY visits DESC LIMIT %d', array_merge( $args, array( (int) $limit ) ) ), ARRAY_A );
	}

	public static function page_next( $path, $r, $f, $limit = 10 ) {
		global $wpdb;
		list( $base, $args ) = self::hit_base( $r, $f, ' AND h.from_path = %s', array( $path ) );
		return (array) $wpdb->get_results( self::q( 'SELECT h.path label, MAX(h.title) title, COUNT(*) visits' . $base . ' GROUP BY h.path ORDER BY visits DESC LIMIT %d', array_merge( $args, array( (int) $limit ) ) ), ARRAY_A );
	}

	public static function page_scroll( $path, $r, $f ) {
		global $wpdb;
		list( $base, $args ) = self::hit_base( $r, $f, ' AND h.path = %s AND h.scroll_depth > 0', array( $path ) );
		$rows = $wpdb->get_results(
			self::q( "SELECT CASE WHEN h.scroll_depth < 25 THEN 0 WHEN h.scroll_depth < 50 THEN 1 WHEN h.scroll_depth < 75 THEN 2 WHEN h.scroll_depth < 100 THEN 3 ELSE 4 END b, COUNT(*) c" . $base . ' GROUP BY b', $args ),
			ARRAY_A
		);
		$out = array( 0, 0, 0, 0, 0 );
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['b'] ] = (int) $row['c'];
		}
		return $out;
	}

	public static function page_events( $path, $r, $f ) {
		global $wpdb;
		list( $w, $a ) = self::sess_where( null, $f );
		return (array) $wpdb->get_results(
			self::q( 'SELECT e.type, e.name, COUNT(*) c, COUNT(DISTINCT e.visitor_id) visitors, MAX(e.value) value FROM ' . self::t( 'events' ) . ' e INNER JOIN ' . self::t( 'sessions' ) . " s ON s.id = e.session_id WHERE e.ts BETWEEN %s AND %s AND e.path = %s AND {$w} GROUP BY e.type, e.name ORDER BY c DESC LIMIT 20", array_merge( array( $r['from'], $r['to'], $path ), $a ) ),
			ARRAY_A
		);
	}

	/** Content grouped by post type / author / taxonomy term. */
	public static function content_groups( $by, $r, $f ) {
		global $wpdb;
		if ( 'post_type' === $by ) {
			list( $base, $args ) = self::hit_base( $r, $f, " AND h.post_type <> ''" );
			return (array) $wpdb->get_results( self::q( 'SELECT h.post_type label, COUNT(*) views, COUNT(DISTINCT h.visitor_id) visitors, COALESCE(AVG(NULLIF(h.time_on_page,0)),0) avg_time' . $base . ' GROUP BY h.post_type ORDER BY views DESC LIMIT 20', $args ), ARRAY_A );
		}
		if ( 'author' === $by ) {
			list( $base, $args ) = self::hit_base( $r, $f, ' AND h.author_id > 0' );
			$rows = (array) $wpdb->get_results( self::q( 'SELECT h.author_id label, COUNT(*) views, COUNT(DISTINCT h.visitor_id) visitors, COALESCE(AVG(NULLIF(h.time_on_page,0)),0) avg_time' . $base . ' GROUP BY h.author_id ORDER BY views DESC LIMIT 20', $args ), ARRAY_A );
			foreach ( $rows as &$row ) {
				$u            = get_userdata( (int) $row['label'] );
				$row['label'] = $u ? $u->display_name : '#' . $row['label'];
			}
			return $rows;
		}
		// Terms: expand "tax:slug|tax:slug" strings.
		list( $base, $args ) = self::hit_base( $r, $f, " AND h.terms <> ''" );
		$rows = (array) $wpdb->get_results( self::q( 'SELECT h.terms, COUNT(*) views' . $base . ' GROUP BY h.terms ORDER BY views DESC LIMIT 3000', $args ), ARRAY_A );
		$agg  = array();
		foreach ( $rows as $row ) {
			foreach ( explode( '|', $row['terms'] ) as $pair ) {
				if ( false === strpos( $pair, ':' ) ) {
					continue;
				}
				list( $tax, $slug ) = explode( ':', $pair, 2 );
				if ( $by !== $tax ) {
					continue;
				}
				$agg[ $slug ] = ( isset( $agg[ $slug ] ) ? $agg[ $slug ] : 0 ) + (int) $row['views'];
			}
		}
		arsort( $agg );
		$out = array();
		foreach ( array_slice( $agg, 0, 20, true ) as $slug => $views ) {
			$term = get_term_by( 'slug', $slug, $by );
			$out[] = array( 'label' => $term ? $term->name : $slug, 'views' => $views, 'visitors' => null, 'avg_time' => null );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Visitors, sessions, live                                            */
	/* ------------------------------------------------------------------ */

	public static function sessions( $r, $f, $limit = 25, $offset = 0 ) {
		global $wpdb;
		list( $w, $a ) = self::sess_where( $r, $f );
		$total = (int) $wpdb->get_var( self::q( 'SELECT COUNT(*) FROM ' . self::t( 'sessions' ) . " s WHERE {$w}", $a ) );
		$rows  = (array) $wpdb->get_results(
			self::q( 'SELECT s.*, t.tag ip_tag FROM ' . self::t( 'sessions' ) . ' s LEFT JOIN ' . self::t( 'ip_tags' ) . " t ON t.ip = s.ip WHERE {$w} ORDER BY s.last_seen DESC, s.id DESC LIMIT %d OFFSET %d", array_merge( $a, array( (int) $limit, (int) $offset ) ) ),
			ARRAY_A
		);
		return array( 'rows' => $rows, 'total' => $total );
	}

	public static function session( $id ) {
		global $wpdb;
		$s = $wpdb->get_row( $wpdb->prepare( 'SELECT s.*, t.tag ip_tag, t.note ip_note FROM ' . self::t( 'sessions' ) . ' s LEFT JOIN ' . self::t( 'ip_tags' ) . ' t ON t.ip = s.ip WHERE s.id = %d', $id ), ARRAY_A );
		if ( ! $s ) {
			return null;
		}
		$s['hits']   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'hits' ) . ' WHERE session_id = %d ORDER BY id ASC', $id ), ARRAY_A );
		$s['events'] = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'events' ) . ' WHERE session_id = %d ORDER BY id ASC', $id ), ARRAY_A );
		$s['other']  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, started, pageviews, duration, referrer_type, referrer_domain FROM ' . self::t( 'sessions' ) . ' WHERE visitor_id = %s AND id <> %d ORDER BY id DESC LIMIT 20', $s['visitor_id'], $id ), ARRAY_A );
		return $s;
	}

	public static function online( $minutes = null ) {
		global $wpdb;
		$minutes = $minutes ? (int) $minutes : (int) VL_Settings::get( 'online_window', 5 );
		$cut     = gmdate( 'Y-m-d H:i:s', self::now_ts() - $minutes * 60 );
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.id, s.ip, s.visitor_id, s.country_code, s.country, s.city, s.lat, s.lon, s.browser, s.os, s.device_type, s.referrer_type, s.referrer_domain, s.search_engine, s.pageviews, s.started, s.last_seen, h.path, h.title, t.tag ip_tag FROM ' . self::t( 'sessions' ) . ' s LEFT JOIN ' . self::t( 'hits' ) . ' h ON h.id = s.exit_hit_id LEFT JOIN ' . self::t( 'ip_tags' ) . ' t ON t.ip = s.ip WHERE s.last_seen >= %s AND s.is_bot = 0 ORDER BY s.last_seen DESC LIMIT 200',
				$cut
			),
			ARRAY_A
		);
	}

	public static function online_count() {
		global $wpdb;
		$cut = gmdate( 'Y-m-d H:i:s', self::now_ts() - (int) VL_Settings::get( 'online_window', 5 ) * 60 );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT visitor_id) FROM ' . self::t( 'sessions' ) . ' WHERE last_seen >= %s AND is_bot = 0', $cut ) );
	}

	public static function live_hits( $limit = 25 ) {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT h.ts, h.path, h.title, h.session_id, s.country_code, s.city, s.referrer_type, s.referrer_domain FROM ' . self::t( 'hits' ) . ' h INNER JOIN ' . self::t( 'sessions' ) . ' s ON s.id = h.session_id WHERE s.is_bot = 0 ORDER BY h.id DESC LIMIT %d', $limit ),
			ARRAY_A
		);
	}

	public static function live_minutes( $mins = 30 ) {
		global $wpdb;
		$cut  = gmdate( 'Y-m-d H:i:00', self::now_ts() - $mins * 60 );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT CONCAT(DATE(h.ts), ' ', LPAD(HOUR(h.ts),2,'0'), ':', LPAD(MINUTE(h.ts),2,'0')) k, COUNT(*) c FROM " . self::t( 'hits' ) . ' h WHERE h.ts >= %s GROUP BY k', $cut ), ARRAY_A );
		$map  = array();
		foreach ( $rows as $row ) {
			$map[ $row['k'] ] = (int) $row['c'];
		}
		$out = array();
		$t   = self::now_ts() - ( $mins - 1 ) * 60;
		for ( $i = 0; $i < $mins; $i++ ) {
			$k     = gmdate( 'Y-m-d H:i', $t + $i * 60 );
			$out[] = array( 'label' => gmdate( 'H:i', $t + $i * 60 ), 'v' => isset( $map[ $k ] ) ? $map[ $k ] : 0 );
		}
		return $out;
	}

	public static function map_points( $r, $f, $limit = 400 ) {
		global $wpdb;
		list( $w, $a ) = self::sess_where( $r, $f );
		return (array) $wpdb->get_results(
			self::q( 'SELECT s.lat, s.lon, COUNT(*) visits, COUNT(DISTINCT s.visitor_id) visitors, MAX(s.city) city, MAX(s.country) country, MAX(s.country_code) cc, MAX(s.last_seen) last_seen FROM ' . self::t( 'sessions' ) . " s WHERE {$w} AND s.lat IS NOT NULL AND s.lon IS NOT NULL GROUP BY s.lat, s.lon ORDER BY last_seen DESC LIMIT %d", array_merge( $a, array( (int) $limit ) ) ),
			ARRAY_A
		);
	}

	/* ------------------------------------------------------------------ */
	/* Events                                                              */
	/* ------------------------------------------------------------------ */

	public static function events( $r, $f, $type = '', $limit = 25, $group_by_name = true ) {
		global $wpdb;
		list( $w, $a ) = self::sess_where( null, $f );
		$extra = '';
		$ea    = array();
		if ( '' !== $type ) {
			$extra = ' AND e.type = %s';
			$ea[]  = $type;
		}
		return (array) $wpdb->get_results(
			self::q( 'SELECT e.type, e.name, COUNT(*) c, COUNT(DISTINCT e.visitor_id) visitors, MAX(e.value) value FROM ' . self::t( 'events' ) . ' e INNER JOIN ' . self::t( 'sessions' ) . " s ON s.id = e.session_id WHERE e.ts BETWEEN %s AND %s AND {$w}{$extra} GROUP BY e.type, e.name ORDER BY c DESC LIMIT %d", array_merge( array( $r['from'], $r['to'] ), $a, $ea, array( (int) $limit ) ) ),
			ARRAY_A
		);
	}

	public static function event_types( $r, $f ) {
		global $wpdb;
		list( $w, $a ) = self::sess_where( null, $f );
		return (array) $wpdb->get_results(
			self::q( 'SELECT e.type label, COUNT(*) c FROM ' . self::t( 'events' ) . ' e INNER JOIN ' . self::t( 'sessions' ) . " s ON s.id = e.session_id WHERE e.ts BETWEEN %s AND %s AND {$w} GROUP BY e.type ORDER BY c DESC", array_merge( array( $r['from'], $r['to'] ), $a ) ),
			ARRAY_A
		);
	}

	/* ------------------------------------------------------------------ */
	/* Per-post helpers (list column, metabox)                             */
	/* ------------------------------------------------------------------ */

	public static function views_for_posts( $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', (array) $ids ) );
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', $ids );
		$rows = $wpdb->get_results( 'SELECT post_id, COUNT(*) views, COUNT(DISTINCT visitor_id) visitors FROM ' . self::t( 'hits' ) . " WHERE post_id IN ({$in}) GROUP BY post_id", ARRAY_A ); // phpcs:ignore
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['post_id'] ] = $row;
		}
		return $out;
	}

	public static function post_stats( $post_id, $days = 30 ) {
		global $wpdb;
		$from = gmdate( 'Y-m-d H:i:s', self::now_ts() - $days * DAY_IN_SECONDS );
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) views, COUNT(DISTINCT visitor_id) visitors, COALESCE(AVG(NULLIF(time_on_page,0)),0) avg_time, COALESCE(AVG(NULLIF(scroll_depth,0)),0) avg_scroll FROM ' . self::t( 'hits' ) . ' WHERE post_id = %d AND ts >= %s', $post_id, $from ), ARRAY_A );
		$tot  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t( 'hits' ) . ' WHERE post_id = %d', $post_id ) );
		$row  = $row ? $row : array( 'views' => 0, 'visitors' => 0, 'avg_time' => 0, 'avg_scroll' => 0 );
		$row['total'] = $tot;
		return $row;
	}

	public static function path_for_post( $post_id ) {
		$url  = get_permalink( $post_id );
		$path = $url ? wp_parse_url( $url, PHP_URL_PATH ) : '';
		return $path ? $path : '/';
	}
}
