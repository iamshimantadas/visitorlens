<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Read-only reports for the Traffic Quality screens, plus the optional "hide automation in core reports" hook. */
class VLQ_Stats {

	public static function init() {
		add_filter( 'vl_sess_where_sql', array( __CLASS__, 'hide_in_core' ), 10, 2 );
	}

	/** Class => [ label, badge tone, colour ]. */
	public static function classes() {
		return array(
			'human'      => array( __( 'People', 'visitorlens' ), 'green', '#2e9e5b' ),
			'none'       => array( __( 'Not assessed', 'visitorlens' ), 'gray', '#a7aaad' ),
			'suspect'    => array( __( 'Suspected automation', 'visitorlens' ), 'amber', '#dba617' ),
			'automation' => array( __( 'Automated browsers / scripts', 'visitorlens' ), 'red', '#d63638' ),
			'agent'      => array( __( 'AI agents', 'visitorlens' ), 'blue', '#2271b1' ),
			'bot'        => array( __( 'Declared bots', 'visitorlens' ), 'gray', '#787c82' ),
		);
	}

	/** Core reports: drop flagged sessions when the owner turned this on. Default is off. */
	public static function hide_in_core( $sql, $alias = 's' ) {
		$mode = VLQ_Settings::get( 'hide_in_core' );
		if ( 'off' === $mode || ! VLQ_Settings::get( 'enabled' ) ) {
			return $sql;
		}
		$classes = 'strict' === $mode ? "'suspect','automation','agent','bot'" : "'automation','agent','bot'";
		$alias   = preg_replace( '/[^a-z0-9_]/i', '', $alias );
		return $sql . " AND NOT EXISTS (SELECT 1 FROM " . VL_DB::t( 'quality' ) . " hq WHERE hq.session_id = {$alias}.id AND hq.class IN ({$classes}))";
	}

	private static function q( $sql, $args ) {
		global $wpdb;
		return $args ? $wpdb->prepare( $sql, $args ) : $sql; // phpcs:ignore
	}

	private static function bucket( $col, $group ) {
		if ( 'hour' === $group ) {
			return "CONCAT(DATE({$col}), ' ', LPAD(HOUR({$col}), 2, '0'))";
		}
		if ( 'month' === $group ) {
			return "CONCAT(YEAR({$col}), '-', LPAD(MONTH({$col}), 2, '0'))";
		}
		return "DATE({$col})";
	}

	private static function cls_expr() {
		return "CASE WHEN q.class IS NOT NULL THEN q.class WHEN s.is_bot = 1 THEN 'bot' ELSE 'none' END";
	}

	/** Sessions per class + coverage. */
	public static function overview( $r ) {
		global $wpdb;
		$ce  = self::cls_expr();
		$res = (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$ce} c, COUNT(*) n, SUM(q.src = 'js') js FROM " . VL_DB::t( 'sessions' ) . ' s LEFT JOIN ' . VL_DB::t( 'quality' ) . " q ON q.session_id = s.id WHERE s.started BETWEEN %s AND %s GROUP BY c", $r['from'], $r['to'] ), ARRAY_A );
		$o   = array( 'human' => 0, 'none' => 0, 'suspect' => 0, 'automation' => 0, 'agent' => 0, 'bot' => 0 );
		$js  = 0;
		foreach ( $res as $x ) {
			if ( isset( $o[ $x['c'] ] ) ) {
				$o[ $x['c'] ] = (int) $x['n'];
			}
			$js += (int) $x['js'];
		}
		$total              = array_sum( $o );
		$flagged            = $o['suspect'] + $o['automation'] + $o['agent'] + $o['bot'];
		$o['total']         = $total;
		$o['people']        = $o['human'] + $o['none'];   // everything not flagged.
		$o['flagged']       = $flagged;
		$o['automated_pct'] = $total ? round( ( $o['automation'] + $o['agent'] + $o['bot'] ) / $total * 100, 1 ) : 0.0;
		$o['coverage']      = $total ? round( $js / $total * 100, 1 ) : 0.0;
		return $o;
	}

	/** Per bucket: people / suspect / automation / agent / bot. */
	public static function series( $r ) {
		global $wpdb;
		$keys = VL_Stats::buckets( $r );
		$out  = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = array( 'people' => 0, 'suspect' => 0, 'automation' => 0, 'agent' => 0, 'bot' => 0 );
		}
		$b  = self::bucket( 's.started', $r['group'] );
		$ce = self::cls_expr();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$b} k, {$ce} c, COUNT(*) n FROM " . VL_DB::t( 'sessions' ) . ' s LEFT JOIN ' . VL_DB::t( 'quality' ) . " q ON q.session_id = s.id WHERE s.started BETWEEN %s AND %s GROUP BY k, c", $r['from'], $r['to'] ), ARRAY_A ) as $x ) {
			$k = 'hour' === $r['group'] ? substr( $x['k'], 0, 13 ) : $x['k'];
			if ( ! isset( $out[ $k ] ) ) {
				continue;
			}
			$c = in_array( $x['c'], array( 'human', 'none' ), true ) ? 'people' : $x['c'];
			if ( isset( $out[ $k ][ $c ] ) ) {
				$out[ $k ][ $c ] += (int) $x['n'];
			}
		}
		return $out;
	}

	/** How often each signal fired among flagged sessions. */
	public static function signals( $r ) {
		global $wpdb;
		$cols = array();
		foreach ( VLQ_Scorer::labels() as $bit => $label ) {
			$cols[] = 'SUM((q.flags & ' . (int) $bit . ') > 0) f' . (int) $bit;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) n, ' . implode( ', ', $cols ) . ' FROM ' . VL_DB::t( 'quality' ) . ' q JOIN ' . VL_DB::t( 'sessions' ) . " s ON s.id = q.session_id WHERE s.started BETWEEN %s AND %s AND q.class IN ('suspect','automation','agent')", $r['from'], $r['to'] ), ARRAY_A );
		$out = array();
		if ( $row ) {
			foreach ( VLQ_Scorer::labels() as $bit => $label ) {
				$n = (int) $row[ 'f' . $bit ];
				if ( $n > 0 ) {
					$out[] = array( 'label' => $label, 'n' => $n, 'pct' => $row['n'] ? round( $n / $row['n'] * 100, 1 ) : 0.0, 'human' => in_array( $bit, array( VLQ_Scorer::F_HUMAN_TOUCH, VLQ_Scorer::F_HUMAN_MOUSE, VLQ_Scorer::F_LOGGED_IN ), true ) );
				}
			}
			usort( $out, function ( $a, $b ) {
				return $b['n'] - $a['n'];
			} );
		}
		return array( 'flagged' => $row ? (int) $row['n'] : 0, 'rows' => $out );
	}

	/** Sessions with an identified vendor (AI agents and AI/other crawlers that executed JavaScript). */
	public static function vendors( $r ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT q.vendor, q.class, COUNT(*) n, MAX(s.last_seen) last_seen, COUNT(DISTINCT s.ip) ips FROM ' . VL_DB::t( 'quality' ) . ' q JOIN ' . VL_DB::t( 'sessions' ) . " s ON s.id = q.session_id WHERE s.started BETWEEN %s AND %s AND q.vendor <> '' GROUP BY q.vendor, q.class ORDER BY n DESC LIMIT 30", $r['from'], $r['to'] ), ARRAY_A );
	}

	public static function flagged( $r, $class, $limit, $offset ) {
		global $wpdb;
		$w    = 's.started BETWEEN %s AND %s';
		$args = array( $r['from'], $r['to'] );
		if ( 'all' === $class ) {
			$w .= " AND q.class IN ('suspect','automation','agent','bot')";
		} else {
			$w    .= ' AND q.class = %s';
			$args[] = $class;
		}
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . VL_DB::t( 'quality' ) . ' q JOIN ' . VL_DB::t( 'sessions' ) . " s ON s.id = q.session_id WHERE {$w}", $args ) );
		$args[] = (int) $limit;
		$args[] = (int) $offset;
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.started, s.ip, s.country_code, s.isp, s.user_agent, s.pageviews, s.duration, s.is_bounce, q.class, q.score, q.vendor, q.flags, q.src FROM ' . VL_DB::t( 'quality' ) . ' q JOIN ' . VL_DB::t( 'sessions' ) . " s ON s.id = q.session_id WHERE {$w} ORDER BY s.started DESC LIMIT %d OFFSET %d", $args ), ARRAY_A );
		return array( 'total' => $total, 'rows' => $rows );
	}

	/** Crawler requests recorded by the Security module (these are not visitors). */
	public static function crawl_by_class( $r ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT bot_class c, SUM(hits) n, COUNT(DISTINCT bot_name) bots FROM ' . VL_DB::t( 'requests' ) . " WHERE kind = 'crawl' AND ts BETWEEN %s AND %s GROUP BY bot_class ORDER BY n DESC", $r['from'], $r['to'] ), ARRAY_A );
	}

	public static function crawl_bots( $r, $ai_only, $limit = 30 ) {
		global $wpdb;
		$w = $ai_only ? "AND bot_class = 'ai'" : '';
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT bot_name, bot_class, SUM(hits) n, COUNT(DISTINCT path) paths, COUNT(DISTINCT ip) ips, MAX(ts) last_seen FROM ' . VL_DB::t( 'requests' ) . " WHERE kind = 'crawl' AND ts BETWEEN %s AND %s {$w} GROUP BY bot_name, bot_class ORDER BY n DESC LIMIT %d", $r['from'], $r['to'], $limit ), ARRAY_A );
	}

	public static function crawl_pages( $r, $limit = 15 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT path, SUM(hits) n, COUNT(DISTINCT bot_name) bots FROM ' . VL_DB::t( 'requests' ) . " WHERE kind = 'crawl' AND bot_class = 'ai' AND ts BETWEEN %s AND %s GROUP BY path ORDER BY n DESC LIMIT %d", $r['from'], $r['to'], $limit ), ARRAY_A );
	}

	public static function ai_series( $r ) {
		global $wpdb;
		$keys = VL_Stats::buckets( $r );
		$out  = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = 0;
		}
		$b = self::bucket( 'ts', $r['group'] );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$b} k, SUM(hits) n FROM " . VL_DB::t( 'requests' ) . " WHERE kind = 'crawl' AND bot_class = 'ai' AND ts BETWEEN %s AND %s GROUP BY k", $r['from'], $r['to'] ), ARRAY_A ) as $x ) {
			$k = 'hour' === $r['group'] ? substr( $x['k'], 0, 13 ) : $x['k'];
			if ( isset( $out[ $k ] ) ) {
				$out[ $k ] = (int) $x['n'];
			}
		}
		return $out;
	}

	public static function ips( $limit = 50 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ip, reason, ua, first_seen, last_seen, hits FROM ' . VL_DB::t( 'quality_ips' ) . ' ORDER BY last_seen DESC LIMIT %d', $limit ), ARRAY_A );
	}

	public static function row_counts() {
		global $wpdb;
		return array(
			'verdicts' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . VL_DB::t( 'quality' ) ),
			'ips'      => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . VL_DB::t( 'quality_ips' ) ),
		);
	}
}
