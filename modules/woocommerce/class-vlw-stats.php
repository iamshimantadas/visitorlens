<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-side queries of the WooCommerce module.
 *
 * Filters ($f): cc, device, src, product (int[]), category (term id), visitor (32-hex), user (int), type.
 * Product views, time on page and scroll depth are read straight from the core vl_hits table
 * (post_type = 'product'), so no extra data is written for them.
 */
class VLW_Stats {

	/* ------------------------------------------------------------------ */
	/* Vocabulary                                                          */
	/* ------------------------------------------------------------------ */

	public static function types() {
		return array(
			'category_view'      => array( __( 'Category viewed', 'visitorlens' ), 'blue' ),
			'shop_view'          => array( __( 'Shop page viewed', 'visitorlens' ), 'blue' ),
			'search'             => array( __( 'Product search', 'visitorlens' ), 'blue' ),
			'add_to_cart'        => array( __( 'Added to cart', 'visitorlens' ), 'green' ),
			'remove_from_cart'   => array( __( 'Removed from cart', 'visitorlens' ), 'amber' ),
			'cart_update'        => array( __( 'Cart updated', 'visitorlens' ), 'gray' ),
			'cart_view'          => array( __( 'Cart viewed', 'visitorlens' ), 'gray' ),
			'cart_abandoned'     => array( __( 'Cart abandoned', 'visitorlens' ), 'red' ),
			'checkout_start'     => array( __( 'Checkout started', 'visitorlens' ), 'blue' ),
			'checkout_error'     => array( __( 'Checkout validation error', 'visitorlens' ), 'amber' ),
			'checkout_abandoned' => array( __( 'Checkout abandoned', 'visitorlens' ), 'red' ),
			'coupon_applied'     => array( __( 'Coupon applied', 'visitorlens' ), 'green' ),
			'coupon_failed'      => array( __( 'Coupon failed', 'visitorlens' ), 'red' ),
			'coupon_removed'     => array( __( 'Coupon removed', 'visitorlens' ), 'amber' ),
			'coupon_used'        => array( __( 'Coupon used in order', 'visitorlens' ), 'green' ),
			'payment_attempt'    => array( __( 'Payment attempt', 'visitorlens' ), 'blue' ),
			'payment_failed'     => array( __( 'Payment failed', 'visitorlens' ), 'red' ),
			'purchase'           => array( __( 'Order completed', 'visitorlens' ), 'green' ),
			'refund'             => array( __( 'Refund', 'visitorlens' ), 'amber' ),
		);
	}

	public static function coupon_error( $code ) {
		$n   = (int) preg_replace( '/\D/', '', (string) $code );
		$map = array(
			100 => __( 'Invalid code', 'visitorlens' ),
			101 => __( 'Invalid (removed)', 'visitorlens' ),
			102 => __( 'Not valid for this customer', 'visitorlens' ),
			103 => __( 'Already applied', 'visitorlens' ),
			104 => __( 'Individual use only', 'visitorlens' ),
			105 => __( 'Does not exist', 'visitorlens' ),
			106 => __( 'Usage limit reached', 'visitorlens' ),
			107 => __( 'Expired', 'visitorlens' ),
			108 => __( 'Minimum spend not met', 'visitorlens' ),
			109 => __( 'Not applicable to cart', 'visitorlens' ),
			110 => __( 'Not valid for sale items', 'visitorlens' ),
			111 => __( 'No code entered', 'visitorlens' ),
			112 => __( 'Maximum spend exceeded', 'visitorlens' ),
			113 => __( 'Excluded products', 'visitorlens' ),
			114 => __( 'Excluded categories', 'visitorlens' ),
		);
		return isset( $map[ $n ] ) ? $map[ $n ] : $code;
	}

	public static function money( $v ) {
		if ( function_exists( 'wc_price' ) ) {
			return html_entity_decode( wp_strip_all_tags( wc_price( (float) $v ) ), ENT_QUOTES, 'UTF-8' );
		}
		return number_format_i18n( (float) $v, 2 );
	}

	public static function pct( $a, $b ) {
		return $b > 0 ? round( $a / $b * 100, 1 ) : 0.0;
	}

	/* ------------------------------------------------------------------ */
	/* WHERE builders                                                      */
	/* ------------------------------------------------------------------ */

	private static function q( $sql, $args ) {
		global $wpdb;
		return $args ? $wpdb->prepare( $sql, $args ) : $sql; // phpcs:ignore
	}

	private static function ids( $arr ) {
		return array_values( array_filter( array_map( 'intval', (array) $arr ) ) );
	}

	private static function in( $ids ) {
		return implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	}

	/** Customer / visitor condition for a table with visitor_id and user_id columns. */
	private static function who( $f, $a ) {
		$parts = array();
		$args  = array();
		if ( ! empty( $f['visitor'] ) ) {
			$parts[] = "{$a}.visitor_id = %s";
			$args[]  = $f['visitor'];
		}
		if ( ! empty( $f['user'] ) ) {
			$parts[] = "{$a}.user_id = %d";
			$args[]  = (int) $f['user'];
		}
		return array( $parts ? '(' . implode( ' OR ', $parts ) . ')' : '', $args );
	}

	/** Event table WHERE. */
	public static function ev( $r, $f, $a = 'e', $with_type = true ) {
		$w    = array( "{$a}.ts BETWEEN %s AND %s" );
		$args = array( $r['from'], $r['to'] );
		foreach ( array( 'cc' => 'cc', 'device' => 'device', 'src' => 'src' ) as $k => $col ) {
			if ( ! empty( $f[ $k ] ) ) {
				$w[]    = "{$a}.{$col} = %s";
				$args[] = $f[ $k ];
			}
		}
		$p = self::ids( isset( $f['product'] ) ? $f['product'] : array() );
		if ( $p ) {
			$w[]  = "{$a}.product_id IN (" . self::in( $p ) . ')';
			$args = array_merge( $args, $p );
		}
		if ( ! empty( $f['category'] ) ) {
			$w[]    = "{$a}.term_id = %d";
			$args[] = (int) $f['category'];
		}
		if ( $with_type && ! empty( $f['type'] ) ) {
			$w[]    = "{$a}.type = %s";
			$args[] = $f['type'];
		}
		list( $cw, $ca ) = self::who( $f, $a );
		if ( $cw ) {
			$w[]  = $cw;
			$args = array_merge( $args, $ca );
		}
		return array( implode( ' AND ', $w ), $args );
	}

	/** Orders table WHERE (alias o). Product / category use EXISTS on the items table. */
	public static function ord( $r, $f, $a = 'o' ) {
		$w    = array( "{$a}.ts BETWEEN %s AND %s" );
		$args = array( $r['from'], $r['to'] );
		foreach ( array( 'cc' => 'cc', 'device' => 'device', 'src' => 'src' ) as $k => $col ) {
			if ( ! empty( $f[ $k ] ) ) {
				$w[]    = "{$a}.{$col} = %s";
				$args[] = $f[ $k ];
			}
		}
		$p   = self::ids( isset( $f['product'] ) ? $f['product'] : array() );
		$sub = array();
		if ( $p ) {
			$sub[] = 'x.product_id IN (' . self::in( $p ) . ')';
			$args  = array_merge( $args, $p );
		}
		if ( ! empty( $f['category'] ) ) {
			$sub[]  = 'x.term_id = %d';
			$args[] = (int) $f['category'];
		}
		if ( $sub ) {
			$w[] = 'EXISTS (SELECT 1 FROM ' . VLW_DB::t( 'items' ) . " x WHERE x.order_id = {$a}.order_id AND " . implode( ' AND ', $sub ) . ')';
		}
		list( $cw, $ca ) = self::who( $f, $a );
		if ( $cw ) {
			$w[]  = $cw;
			$args = array_merge( $args, $ca );
		}
		return array( implode( ' AND ', $w ), $args );
	}

	/** Core sessions WHERE (alias s), mapping the module filters onto the core segmentation. */
	public static function sess( $r, $f, $with_range = true ) {
		$sf = array();
		if ( ! empty( $f['cc'] ) ) {
			$sf['country'] = $f['cc'];
		}
		if ( ! empty( $f['device'] ) ) {
			$sf['device'] = $f['device'];
		}
		if ( ! empty( $f['src'] ) ) {
			$sf['referrer_type'] = $f['src'];
		}
		list( $w, $a ) = VL_Stats::sess_where( $with_range ? $r : null, $sf );
		list( $cw, $ca ) = self::who( $f, 's' );
		if ( $cw ) {
			$w   .= ' AND ' . $cw;
			$a    = array_merge( $a, $ca );
		}
		return array( $w, $a );
	}

	/** Extra hits conditions for product / category filters (alias h). */
	private static function hit_extra( $f ) {
		$w    = '';
		$args = array();
		$p    = self::ids( isset( $f['product'] ) ? $f['product'] : array() );
		if ( $p ) {
			$w   .= ' AND h.post_id IN (' . self::in( $p ) . ')';
			$args = array_merge( $args, $p );
		}
		if ( ! empty( $f['category'] ) ) {
			$term = get_term( (int) $f['category'], 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				global $wpdb;
				$w     .= " AND CONCAT('|', h.terms, '|') LIKE %s";
				$args[] = '%|product_cat:' . $wpdb->esc_like( $term->slug ) . '|%';
			}
		}
		return array( $w, $args );
	}

	/* ------------------------------------------------------------------ */
	/* Funnel & overview                                                   */
	/* ------------------------------------------------------------------ */

	/** Sub-query restricting cart-side events to sessions that added the filtered product / category. */
	private static function atc_scope( $r, $f ) {
		$p = self::ids( isset( $f['product'] ) ? $f['product'] : array() );
		if ( ! $p && empty( $f['category'] ) ) {
			return array( '', array() );
		}
		$sub  = array( 'a.ts BETWEEN %s AND %s', "a.type = 'add_to_cart'" );
		$args = array( $r['from'], $r['to'] );
		if ( $p ) {
			$sub[] = 'a.product_id IN (' . self::in( $p ) . ')';
			$args  = array_merge( $args, $p );
		}
		if ( ! empty( $f['category'] ) ) {
			$sub[]  = 'a.term_id = %d';
			$args[] = (int) $f['category'];
		}
		return array( ' AND e.session_id IN (SELECT a.session_id FROM ' . VLW_DB::t( 'events' ) . ' a WHERE ' . implode( ' AND ', $sub ) . ')', $args );
	}

	/**
	 * Visits -> product views -> add to cart -> cart -> checkout -> purchase.
	 * Every stage counts distinct sessions (purchase counts orders).
	 */
	public static function funnel( $r, $f ) {
		global $wpdb;
		$ev = VLW_DB::t( 'events' );

		list( $sw, $sa ) = self::sess( $r, $f );
		$visits = (int) $wpdb->get_var( self::q( 'SELECT COUNT(*) FROM ' . VL_DB::t( 'sessions' ) . " s WHERE {$sw}", $sa ) );

		list( $sn, $sna ) = self::sess( $r, $f, false );
		list( $hx, $hxa ) = self::hit_extra( $f );
		$views = (int) $wpdb->get_var( self::q( 'SELECT COUNT(DISTINCT h.session_id) FROM ' . VL_DB::t( 'hits' ) . ' h INNER JOIN ' . VL_DB::t( 'sessions' ) . " s ON s.id = h.session_id WHERE h.ts BETWEEN %s AND %s AND h.post_type = 'product' AND {$sn}{$hx}", array_merge( array( $r['from'], $r['to'] ), $sna, $hxa ) ) );

		list( $ew, $ea ) = self::ev( $r, array_diff_key( $f, array( 'product' => 1, 'category' => 1, 'type' => 1 ) ) );
		list( $scope, $scope_a ) = self::atc_scope( $r, $f );
		$out = array();
		// Add to cart honours the product / category filter itself.
		list( $aw, $aa ) = self::ev( $r, array_diff_key( $f, array( 'type' => 1 ) ) );
		$atc = (int) $wpdb->get_var( self::q( "SELECT COUNT(DISTINCT e.session_id) FROM {$ev} e WHERE {$aw} AND e.type = 'add_to_cart'", $aa ) );
		$rows = (array) $wpdb->get_results( self::q( "SELECT e.type, COUNT(DISTINCT e.session_id) n FROM {$ev} e WHERE {$ew} AND e.type IN ('cart_view','checkout_start','payment_attempt'){$scope} GROUP BY e.type", array_merge( $ea, $scope_a ) ), ARRAY_A );
		foreach ( $rows as $x ) {
			$out[ $x['type'] ] = (int) $x['n'];
		}
		list( $ow, $oa ) = self::ord( $r, $f );
		$orders = (int) $wpdb->get_var( self::q( 'SELECT COUNT(*) FROM ' . VLW_DB::t( 'orders' ) . " o WHERE {$ow}", $oa ) );

		$stages = array(
			array( 'visits', __( 'Visitors (visits)', 'visitorlens' ), $visits ),
			array( 'views', __( 'Product views', 'visitorlens' ), $views ),
			array( 'atc', __( 'Add to cart', 'visitorlens' ), $atc ),
			array( 'cart', __( 'Cart viewed', 'visitorlens' ), isset( $out['cart_view'] ) ? $out['cart_view'] : 0 ),
			array( 'checkout', __( 'Checkout started', 'visitorlens' ), isset( $out['checkout_start'] ) ? $out['checkout_start'] : 0 ),
			array( 'payment', __( 'Payment attempted', 'visitorlens' ), isset( $out['payment_attempt'] ) ? $out['payment_attempt'] : 0 ),
			array( 'purchase', __( 'Purchase', 'visitorlens' ), $orders ),
		);
		$first = $stages[0][2];
		$prev  = null;
		$res   = array();
		foreach ( $stages as $s ) {
			$res[] = array(
				'key'    => $s[0],
				'label'  => $s[1],
				'n'      => $s[2],
				'of_prev' => null === $prev ? 100.0 : self::pct( $s[2], $prev ),
				'drop'   => null === $prev ? 0.0 : ( $prev > 0 ? max( 0, round( ( 1 - $s[2] / $prev ) * 100, 1 ) ) : 0.0 ),
				'of_first' => self::pct( $s[2], $first ),
			);
			$prev = $s[2];
		}
		return $res;
	}

	public static function overview( $r, $f ) {
		global $wpdb;
		list( $sw, $sa ) = self::sess( $r, $f );
		$s = $wpdb->get_row( self::q( 'SELECT COUNT(*) visits, COUNT(DISTINCT s.visitor_id) visitors, COALESCE(AVG(s.duration),0) duration FROM ' . VL_DB::t( 'sessions' ) . " s WHERE {$sw}", $sa ), ARRAY_A );
		list( $ow, $oa ) = self::ord( $r, $f );
		$o = $wpdb->get_row( self::q( 'SELECT COUNT(*) orders, COALESCE(SUM(o.total),0) revenue, COALESCE(SUM(o.refunded),0) refunded, COALESCE(SUM(o.qty),0) qty, COALESCE(SUM(o.is_repeat),0) repeats, COALESCE(SUM(o.discount),0) discount FROM ' . VLW_DB::t( 'orders' ) . " o WHERE {$ow}", $oa ), ARRAY_A );
		$s = $s ? $s : array( 'visits' => 0, 'visitors' => 0, 'duration' => 0 );
		$o = $o ? $o : array( 'orders' => 0, 'revenue' => 0, 'refunded' => 0, 'qty' => 0, 'repeats' => 0, 'discount' => 0 );
		$ab = self::abandonment( $r, $f );
		return array(
			'visits'     => (int) $s['visits'],
			'visitors'   => (int) $s['visitors'],
			'orders'     => (int) $o['orders'],
			'revenue'    => (float) $o['revenue'],
			'refunded'   => (float) $o['refunded'],
			'net'        => (float) $o['revenue'] - (float) $o['refunded'],
			'qty'        => (int) $o['qty'],
			'discount'   => (float) $o['discount'],
			'aov'        => $o['orders'] ? (float) $o['revenue'] / (int) $o['orders'] : 0.0,
			'conversion' => self::pct( $o['orders'], $s['visits'] ),
			'rpv'        => $s['visits'] ? (float) $o['revenue'] / (int) $s['visits'] : 0.0,
			'repeat_pct' => self::pct( $o['repeats'], $o['orders'] ),
			'abandon'    => $ab,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Revenue time series                                                 */
	/* ------------------------------------------------------------------ */

	private static function bucket( $col, $group ) {
		if ( 'hour' === $group ) {
			return "CONCAT(DATE({$col}), ' ', LPAD(HOUR({$col}), 2, '0'))";
		}
		if ( 'month' === $group ) {
			return "CONCAT(YEAR({$col}), '-', LPAD(MONTH({$col}), 2, '0'))";
		}
		return "DATE({$col})";
	}

	/** key => [orders, revenue, refunded, visits, atc, abandoned] */
	public static function series( $r, $f ) {
		global $wpdb;
		$keys = VL_Stats::buckets( $r );
		$out  = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = array( 'orders' => 0, 'revenue' => 0.0, 'refunded' => 0.0, 'visits' => 0, 'atc' => 0, 'abandoned' => 0 );
		}
		$fix = function ( $k ) use ( $r ) {
			return 'hour' === $r['group'] ? substr( $k, 0, 13 ) : $k;
		};
		list( $ow, $oa ) = self::ord( $r, $f );
		$b    = self::bucket( 'o.ts', $r['group'] );
		foreach ( (array) $wpdb->get_results( self::q( "SELECT {$b} k, COUNT(*) n, SUM(o.total) rev, SUM(o.refunded) ref FROM " . VLW_DB::t( 'orders' ) . " o WHERE {$ow} GROUP BY k", $oa ), ARRAY_A ) as $x ) {
			$k = $fix( $x['k'] );
			if ( isset( $out[ $k ] ) ) {
				$out[ $k ]['orders']   = (int) $x['n'];
				$out[ $k ]['revenue']  = (float) $x['rev'];
				$out[ $k ]['refunded'] = (float) $x['ref'];
			}
		}
		list( $sw, $sa ) = self::sess( $r, $f );
		$b = self::bucket( 's.started', $r['group'] );
		foreach ( (array) $wpdb->get_results( self::q( "SELECT {$b} k, COUNT(*) n FROM " . VL_DB::t( 'sessions' ) . " s WHERE {$sw} GROUP BY k", $sa ), ARRAY_A ) as $x ) {
			$k = $fix( $x['k'] );
			if ( isset( $out[ $k ] ) ) {
				$out[ $k ]['visits'] = (int) $x['n'];
			}
		}
		list( $aw, $aa ) = self::ev( $r, array_diff_key( $f, array( 'type' => 1 ) ) );
		$b = self::bucket( 'e.ts', $r['group'] );
		foreach ( (array) $wpdb->get_results( self::q( "SELECT {$b} k, e.type t, COUNT(DISTINCT e.session_id) n FROM " . VLW_DB::t( 'events' ) . " e WHERE {$aw} AND e.type IN ('add_to_cart','cart_abandoned','checkout_abandoned') GROUP BY k, e.type", $aa ), ARRAY_A ) as $x ) {
			$k = $fix( $x['k'] );
			if ( isset( $out[ $k ] ) ) {
				if ( 'add_to_cart' === $x['t'] ) {
					$out[ $k ]['atc'] += (int) $x['n'];
				} else {
					$out[ $k ]['abandoned'] += (int) $x['n'];
				}
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Products & categories                                               */
	/* ------------------------------------------------------------------ */

	public static function products( $r, $f, $order = 'views', $limit = 25, $offset = 0 ) {
		global $wpdb;
		$rows = array();

		list( $sn, $sna ) = self::sess( $r, $f, false );
		list( $hx, $hxa ) = self::hit_extra( $f );
		$hits = (array) $wpdb->get_results( self::q( 'SELECT h.post_id pid, MAX(h.title) title, COUNT(*) views, COUNT(DISTINCT h.visitor_id) viewers, COALESCE(AVG(NULLIF(h.time_on_page,0)),0) avg_time, COALESCE(AVG(NULLIF(h.scroll_depth,0)),0) avg_scroll FROM ' . VL_DB::t( 'hits' ) . ' h INNER JOIN ' . VL_DB::t( 'sessions' ) . " s ON s.id = h.session_id WHERE h.ts BETWEEN %s AND %s AND h.post_type = 'product' AND h.post_id > 0 AND {$sn}{$hx} GROUP BY h.post_id ORDER BY views DESC LIMIT 500", array_merge( array( $r['from'], $r['to'] ), $sna, $hxa ) ), ARRAY_A );
		foreach ( $hits as $h ) {
			$rows[ (int) $h['pid'] ] = array( 'pid' => (int) $h['pid'], 'title' => $h['title'], 'views' => (int) $h['views'], 'viewers' => (int) $h['viewers'], 'avg_time' => (int) round( $h['avg_time'] ), 'avg_scroll' => (int) round( $h['avg_scroll'] ), 'atc' => 0, 'atc_sessions' => 0, 'removed' => 0, 'orders' => 0, 'sold' => 0, 'revenue' => 0.0 );
		}

		list( $ew, $ea ) = self::ev( $r, array_diff_key( $f, array( 'type' => 1 ) ) );
		$evs = (array) $wpdb->get_results( self::q( "SELECT e.product_id pid, SUM(e.type = 'add_to_cart') atc, COUNT(DISTINCT CASE WHEN e.type = 'add_to_cart' THEN e.session_id END) atc_s, SUM(e.type = 'remove_from_cart') removed FROM " . VLW_DB::t( 'events' ) . " e WHERE {$ew} AND e.type IN ('add_to_cart','remove_from_cart') AND e.product_id > 0 GROUP BY e.product_id ORDER BY atc DESC LIMIT 500", $ea ), ARRAY_A );
		foreach ( $evs as $e ) {
			$pid = (int) $e['pid'];
			if ( ! isset( $rows[ $pid ] ) ) {
				$rows[ $pid ] = array( 'pid' => $pid, 'title' => '', 'views' => 0, 'viewers' => 0, 'avg_time' => 0, 'avg_scroll' => 0, 'atc' => 0, 'atc_sessions' => 0, 'removed' => 0, 'orders' => 0, 'sold' => 0, 'revenue' => 0.0 );
			}
			$rows[ $pid ]['atc']          = (int) $e['atc'];
			$rows[ $pid ]['atc_sessions'] = (int) $e['atc_s'];
			$rows[ $pid ]['removed']      = (int) $e['removed'];
		}

		list( $ow, $oa ) = self::ord( $r, array_diff_key( $f, array( 'product' => 1, 'category' => 1 ) ) );
		$p   = self::ids( isset( $f['product'] ) ? $f['product'] : array() );
		$ix  = '';
		$ixa = array();
		if ( $p ) {
			$ix  .= ' AND i.product_id IN (' . self::in( $p ) . ')';
			$ixa  = array_merge( $ixa, $p );
		}
		if ( ! empty( $f['category'] ) ) {
			$ix   .= ' AND i.term_id = %d';
			$ixa[] = (int) $f['category'];
		}
		$items = (array) $wpdb->get_results( self::q( 'SELECT i.product_id pid, COUNT(DISTINCT i.order_id) orders, SUM(i.qty) sold, SUM(i.total) revenue FROM ' . VLW_DB::t( 'items' ) . ' i INNER JOIN ' . VLW_DB::t( 'orders' ) . " o ON o.order_id = i.order_id WHERE {$ow}{$ix} AND i.product_id > 0 GROUP BY i.product_id ORDER BY revenue DESC LIMIT 500", array_merge( $oa, $ixa ) ), ARRAY_A );
		foreach ( $items as $i ) {
			$pid = (int) $i['pid'];
			if ( ! isset( $rows[ $pid ] ) ) {
				$rows[ $pid ] = array( 'pid' => $pid, 'title' => '', 'views' => 0, 'viewers' => 0, 'avg_time' => 0, 'avg_scroll' => 0, 'atc' => 0, 'atc_sessions' => 0, 'removed' => 0, 'orders' => 0, 'sold' => 0, 'revenue' => 0.0 );
			}
			$rows[ $pid ]['orders']  = (int) $i['orders'];
			$rows[ $pid ]['sold']    = (int) $i['sold'];
			$rows[ $pid ]['revenue'] = (float) $i['revenue'];
		}
		$order = in_array( $order, array( 'views', 'atc', 'sold', 'revenue' ), true ) ? $order : 'views';
		uasort( $rows, function ( $a, $b ) use ( $order ) {
			return $b[ $order ] <=> $a[ $order ];
		} );
		$total = count( $rows );
		$rows  = array_slice( array_values( $rows ), $offset, $limit );
		foreach ( $rows as &$x ) {
			if ( '' === $x['title'] ) {
				$x['title'] = get_the_title( $x['pid'] );
			}
			$x['atc_rate']  = self::pct( $x['atc_sessions'], $x['viewers'] );
			$x['buy_rate']  = self::pct( $x['orders'], $x['viewers'] );
		}
		unset( $x );
		return array( 'rows' => $rows, 'total' => $total );
	}

	public static function categories( $r, $f ) {
		global $wpdb;
		$f = array_diff_key( $f, array( 'category' => 1 ) );
		$map = array();
		$new = function ( $tid ) {
			return array( 'term_id' => $tid, 'name' => '', 'list_views' => 0, 'views' => 0, 'atc' => 0, 'orders' => 0, 'sold' => 0, 'revenue' => 0.0 );
		};

		// Product views per category: expand the "product_cat:slug" pairs stored on every core hit.
		list( $sn, $sna ) = self::sess( $r, $f, false );
		list( $hx, $hxa ) = self::hit_extra( $f );
		$rows = (array) $wpdb->get_results( self::q( 'SELECT h.terms, COUNT(*) n FROM ' . VL_DB::t( 'hits' ) . ' h INNER JOIN ' . VL_DB::t( 'sessions' ) . " s ON s.id = h.session_id WHERE h.ts BETWEEN %s AND %s AND h.post_type = 'product' AND h.terms <> '' AND {$sn}{$hx} GROUP BY h.terms ORDER BY n DESC LIMIT 3000", array_merge( array( $r['from'], $r['to'] ), $sna, $hxa ) ), ARRAY_A );
		$by_slug = array();
		foreach ( $rows as $row ) {
			foreach ( explode( '|', $row['terms'] ) as $pair ) {
				if ( 0 !== strpos( $pair, 'product_cat:' ) ) {
					continue;
				}
				$slug             = substr( $pair, 12 );
				$by_slug[ $slug ] = ( isset( $by_slug[ $slug ] ) ? $by_slug[ $slug ] : 0 ) + (int) $row['n'];
			}
		}
		foreach ( $by_slug as $slug => $n ) {
			$t = get_term_by( 'slug', $slug, 'product_cat' );
			if ( $t ) {
				$tid = (int) $t->term_id;
				$map[ $tid ] = isset( $map[ $tid ] ) ? $map[ $tid ] : $new( $tid );
				$map[ $tid ]['name']  = $t->name;
				$map[ $tid ]['views'] = $n;
			}
		}

		list( $ew, $ea ) = self::ev( $r, array_diff_key( $f, array( 'type' => 1 ) ) );
		foreach ( (array) $wpdb->get_results( self::q( "SELECT e.term_id tid, SUM(e.type = 'category_view') lv, COUNT(DISTINCT CASE WHEN e.type = 'add_to_cart' THEN e.session_id END) atc FROM " . VLW_DB::t( 'events' ) . " e WHERE {$ew} AND e.term_id > 0 AND e.type IN ('category_view','add_to_cart') GROUP BY e.term_id", $ea ), ARRAY_A ) as $x ) {
			$tid = (int) $x['tid'];
			$map[ $tid ] = isset( $map[ $tid ] ) ? $map[ $tid ] : $new( $tid );
			$map[ $tid ]['list_views'] = (int) $x['lv'];
			$map[ $tid ]['atc']        = (int) $x['atc'];
		}
		list( $ow, $oa ) = self::ord( $r, $f );
		foreach ( (array) $wpdb->get_results( self::q( 'SELECT i.term_id tid, COUNT(DISTINCT i.order_id) orders, SUM(i.qty) sold, SUM(i.total) revenue FROM ' . VLW_DB::t( 'items' ) . ' i INNER JOIN ' . VLW_DB::t( 'orders' ) . " o ON o.order_id = i.order_id WHERE {$ow} AND i.term_id > 0 GROUP BY i.term_id", $oa ), ARRAY_A ) as $x ) {
			$tid = (int) $x['tid'];
			$map[ $tid ] = isset( $map[ $tid ] ) ? $map[ $tid ] : $new( $tid );
			$map[ $tid ]['orders']  = (int) $x['orders'];
			$map[ $tid ]['sold']    = (int) $x['sold'];
			$map[ $tid ]['revenue'] = (float) $x['revenue'];
		}
		foreach ( $map as $tid => &$m ) {
			if ( '' === $m['name'] ) {
				$t         = get_term( $tid, 'product_cat' );
				$m['name'] = ( $t && ! is_wp_error( $t ) ) ? $t->name : '#' . $tid;
			}
		}
		unset( $m );
		uasort( $map, function ( $a, $b ) {
			return array( $b['revenue'], $b['views'] ) <=> array( $a['revenue'], $a['views'] );
		} );
		return array_values( $map );
	}

	public static function search_terms( $r, $f, $limit = 20 ) {
		global $wpdb;
		list( $ew, $ea ) = self::ev( $r, array_diff_key( $f, array( 'product' => 1, 'category' => 1, 'type' => 1 ) ) );
		return (array) $wpdb->get_results( self::q( 'SELECT e.label kw, COUNT(*) searches, COUNT(DISTINCT e.visitor_id) visitors, ROUND(AVG(e.qty),1) results, SUM(e.qty = 0) zero FROM ' . VLW_DB::t( 'events' ) . " e WHERE {$ew} AND e.type = 'search' GROUP BY e.label ORDER BY searches DESC LIMIT %d", array_merge( $ea, array( (int) $limit ) ) ), ARRAY_A );
	}

	/* ------------------------------------------------------------------ */
	/* Dimension reports: location, device, source                         */
	/* ------------------------------------------------------------------ */

	/**
	 * @param string $col One of the whitelisted session columns.
	 */
	public static function dimension( $r, $f, $col, $limit = 50 ) {
		global $wpdb;
		$allowed = array( 'country_code', 'region', 'city', 'device_type', 'browser', 'os', 'referrer_type', 'referrer_domain', 'utm_source', 'utm_campaign', 'search_engine' );
		if ( ! in_array( $col, $allowed, true ) ) {
			return array();
		}
		$f = array_diff_key( $f, array( 'product' => 1, 'category' => 1, 'type' => 1 ) );
		list( $sw, $sa ) = self::sess( $r, $f );
		list( $sn, $sna ) = self::sess( $r, $f, false );
		$st = VL_DB::t( 'sessions' );

		$rows = array();
		foreach ( (array) $wpdb->get_results( self::q( "SELECT s.{$col} label, MAX(s.country_code) cc, COUNT(*) visits, COUNT(DISTINCT s.visitor_id) visitors FROM {$st} s WHERE {$sw} AND s.{$col} <> '' GROUP BY s.{$col} ORDER BY visits DESC LIMIT %d", array_merge( $sa, array( (int) $limit ) ) ), ARRAY_A ) as $x ) {
			$rows[ $x['label'] ] = array( 'label' => $x['label'], 'cc' => $x['cc'], 'visits' => (int) $x['visits'], 'visitors' => (int) $x['visitors'], 'atc' => 0, 'orders' => 0, 'revenue' => 0.0, 'abandoned' => 0 );
		}
		foreach ( (array) $wpdb->get_results( self::q( "SELECT s.{$col} label, COUNT(DISTINCT e.session_id) n FROM " . VLW_DB::t( 'events' ) . " e INNER JOIN {$st} s ON s.id = e.session_id WHERE e.ts BETWEEN %s AND %s AND e.type = 'add_to_cart' AND {$sn} AND s.{$col} <> '' GROUP BY s.{$col}", array_merge( array( $r['from'], $r['to'] ), $sna ) ), ARRAY_A ) as $x ) {
			if ( isset( $rows[ $x['label'] ] ) ) {
				$rows[ $x['label'] ]['atc'] = (int) $x['n'];
			}
		}
		foreach ( (array) $wpdb->get_results( self::q( "SELECT s.{$col} label, COUNT(*) n, SUM(o.total) rev FROM " . VLW_DB::t( 'orders' ) . " o INNER JOIN {$st} s ON s.id = o.session_id WHERE o.ts BETWEEN %s AND %s AND {$sn} AND s.{$col} <> '' GROUP BY s.{$col}", array_merge( array( $r['from'], $r['to'] ), $sna ) ), ARRAY_A ) as $x ) {
			if ( isset( $rows[ $x['label'] ] ) ) {
				$rows[ $x['label'] ]['orders']  = (int) $x['n'];
				$rows[ $x['label'] ]['revenue'] = (float) $x['rev'];
			}
		}
		foreach ( (array) $wpdb->get_results( self::q( "SELECT s.{$col} label, COUNT(*) n FROM " . VLW_DB::t( 'carts' ) . " c INNER JOIN {$st} s ON s.id = c.session_id WHERE c.status = 'abandoned' AND c.abandoned_at BETWEEN %s AND %s AND {$sn} AND s.{$col} <> '' GROUP BY s.{$col}", array_merge( array( $r['from'], $r['to'] ), $sna ) ), ARRAY_A ) as $x ) {
			if ( isset( $rows[ $x['label'] ] ) ) {
				$rows[ $x['label'] ]['abandoned'] = (int) $x['n'];
			}
		}
		foreach ( $rows as &$x ) {
			$x['conv'] = self::pct( $x['orders'], $x['visits'] );
		}
		unset( $x );
		return array_values( $rows );
	}

	/* ------------------------------------------------------------------ */
	/* Cart abandonment                                                    */
	/* ------------------------------------------------------------------ */

	private static function cart_where( $r, $f, $col = 'c.created' ) {
		$w    = array( "{$col} BETWEEN %s AND %s", "c.status <> 'emptied'" );
		$args = array( $r['from'], $r['to'] );
		foreach ( array( 'cc' => 'cc', 'device' => 'device', 'src' => 'src' ) as $k => $c ) {
			if ( ! empty( $f[ $k ] ) ) {
				$w[]    = "c.{$c} = %s";
				$args[] = $f[ $k ];
			}
		}
		list( $cw, $ca ) = self::who( $f, 'c' );
		if ( $cw ) {
			$w[]  = $cw;
			$args = array_merge( $args, $ca );
		}
		return array( implode( ' AND ', $w ), $args );
	}

	public static function abandonment( $r, $f ) {
		global $wpdb;
		list( $w, $a ) = self::cart_where( $r, $f );
		$x = $wpdb->get_row( self::q( "SELECT COUNT(*) carts,
			COALESCE(SUM(c.status = 'abandoned'),0) abandoned,
			COALESCE(SUM(c.status = 'recovered'),0) recovered,
			COALESCE(SUM(c.status = 'ordered'),0) ordered,
			COALESCE(SUM(c.status IN ('open','checkout')),0) active,
			COALESCE(SUM(IF(c.status = 'abandoned', c.value, 0)),0) lost,
			COALESCE(SUM(IF(c.status = 'recovered', c.value, 0)),0) won,
			COALESCE(SUM(c.status = 'abandoned' AND c.checkout_at IS NOT NULL),0) ab_checkout,
			COALESCE(SUM(c.checkout_at IS NOT NULL),0) reached_checkout
			FROM " . VLW_DB::t( 'carts' ) . " c WHERE {$w}", $a ), ARRAY_A );
		$x = $x ? array_map( 'floatval', $x ) : array_fill_keys( array( 'carts', 'abandoned', 'recovered', 'ordered', 'active', 'lost', 'won', 'ab_checkout', 'reached_checkout' ), 0 );
		$decided = $x['abandoned'] + $x['recovered'] + $x['ordered'];
		$x['rate']          = self::pct( $x['abandoned'] + $x['recovered'], $decided );
		$x['recovery_rate'] = self::pct( $x['recovered'], $x['abandoned'] + $x['recovered'] );
		$x['checkout_rate'] = self::pct( $x['ab_checkout'] + 0, $x['reached_checkout'] );
		return $x;
	}

	public static function abandoned_list( $r, $f, $limit = 25, $offset = 0 ) {
		global $wpdb;
		list( $w, $a ) = self::cart_where( $r, $f, 'c.abandoned_at' );
		$w    .= " AND c.status IN ('abandoned','recovered')";
		$total = (int) $wpdb->get_var( self::q( 'SELECT COUNT(*) FROM ' . VLW_DB::t( 'carts' ) . " c WHERE {$w}", $a ) );
		$rows  = (array) $wpdb->get_results( self::q( 'SELECT c.* FROM ' . VLW_DB::t( 'carts' ) . " c WHERE {$w} ORDER BY c.abandoned_at DESC LIMIT %d OFFSET %d", array_merge( $a, array( (int) $limit, (int) $offset ) ) ), ARRAY_A );
		return array( 'rows' => $rows, 'total' => $total );
	}

	/** Most frequently abandoned products, from the compact "pid:qty" cart contents. */
	public static function abandoned_products( $r, $f, $limit = 15 ) {
		global $wpdb;
		list( $w, $a ) = self::cart_where( $r, $f, 'c.abandoned_at' );
		$w   .= " AND c.status = 'abandoned'";
		$rows = (array) $wpdb->get_results( self::q( 'SELECT c.contents FROM ' . VLW_DB::t( 'carts' ) . " c WHERE {$w} ORDER BY c.abandoned_at DESC LIMIT 3000", $a ), ARRAY_A );
		$agg  = array();
		foreach ( $rows as $row ) {
			foreach ( explode( ',', $row['contents'] ) as $pair ) {
				$bits = explode( ':', $pair );
				$pid  = (int) $bits[0];
				if ( ! $pid ) {
					continue;
				}
				$agg[ $pid ] = isset( $agg[ $pid ] ) ? $agg[ $pid ] : array( 'carts' => 0, 'qty' => 0 );
				$agg[ $pid ]['carts']++;
				$agg[ $pid ]['qty'] += isset( $bits[1] ) ? (int) $bits[1] : 1;
			}
		}
		uasort( $agg, function ( $x, $y ) {
			return $y['carts'] <=> $x['carts'];
		} );
		return array_slice( $agg, 0, $limit, true );
	}

	/* ------------------------------------------------------------------ */
	/* Checkout & payments                                                 */
	/* ------------------------------------------------------------------ */

	public static function checkout( $r, $f ) {
		global $wpdb;
		$ev = VLW_DB::t( 'events' );
		list( $ew, $ea ) = self::ev( $r, array_diff_key( $f, array( 'product' => 1, 'category' => 1, 'type' => 1 ) ) );
		$out = array( 'errors' => array(), 'methods' => array(), 'counts' => array( 'checkout_start' => 0, 'payment_attempt' => 0, 'payment_failed' => 0, 'checkout_error' => 0, 'purchase' => 0 ) );
		foreach ( (array) $wpdb->get_results( self::q( "SELECT e.type, COUNT(*) c, COUNT(DISTINCT e.session_id) s FROM {$ev} e WHERE {$ew} AND e.type IN ('checkout_start','payment_attempt','payment_failed','checkout_error','purchase') GROUP BY e.type", $ea ), ARRAY_A ) as $x ) {
			$out['counts'][ $x['type'] ] = (int) ( 'payment_failed' === $x['type'] || 'checkout_error' === $x['type'] ? $x['c'] : $x['s'] );
		}
		$codes = array();
		foreach ( (array) $wpdb->get_results( self::q( "SELECT e.label, COUNT(*) c FROM {$ev} e WHERE {$ew} AND e.type = 'checkout_error' GROUP BY e.label ORDER BY c DESC LIMIT 200", $ea ), ARRAY_A ) as $x ) {
			foreach ( explode( ',', $x['label'] ) as $c ) {
				if ( '' !== $c ) {
					$codes[ $c ] = ( isset( $codes[ $c ] ) ? $codes[ $c ] : 0 ) + (int) $x['c'];
				}
			}
		}
		arsort( $codes );
		$out['errors'] = array_slice( $codes, 0, 12, true );

		$m = array();
		foreach ( (array) $wpdb->get_results( self::q( "SELECT e.label m, SUM(e.type = 'payment_attempt') attempts, SUM(e.type = 'payment_failed') failed, SUM(e.type = 'purchase') paid, SUM(IF(e.type = 'purchase', e.value, 0)) revenue FROM {$ev} e WHERE {$ew} AND e.type IN ('payment_attempt','payment_failed','purchase') AND e.label <> '' GROUP BY e.label ORDER BY attempts DESC", $ea ), ARRAY_A ) as $x ) {
			$m[] = array( 'method' => $x['m'], 'attempts' => (int) $x['attempts'], 'failed' => (int) $x['failed'], 'paid' => (int) $x['paid'], 'revenue' => (float) $x['revenue'] );
		}
		$out['methods'] = $m;
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Coupons                                                             */
	/* ------------------------------------------------------------------ */

	public static function coupons( $r, $f ) {
		global $wpdb;
		list( $ew, $ea ) = self::ev( $r, array_diff_key( $f, array( 'product' => 1, 'category' => 1, 'type' => 1 ) ) );
		$ev   = VLW_DB::t( 'events' );
		$rows = (array) $wpdb->get_results( self::q( "SELECT e.coupon, SUM(e.type = 'coupon_applied') applied, SUM(e.type = 'coupon_failed') failed, SUM(e.type = 'coupon_removed') removed, COUNT(DISTINCT CASE WHEN e.type = 'coupon_used' THEN e.order_id END) orders, COALESCE(SUM(IF(e.type = 'coupon_used', e.value, 0)),0) discount FROM {$ev} e WHERE {$ew} AND e.coupon <> '' AND e.type IN ('coupon_applied','coupon_failed','coupon_removed','coupon_used') GROUP BY e.coupon ORDER BY (applied + failed) DESC, orders DESC LIMIT 100", $ea ), ARRAY_A );
		$why  = (array) $wpdb->get_results( self::q( "SELECT e.label, COUNT(*) c FROM {$ev} e WHERE {$ew} AND e.type = 'coupon_failed' GROUP BY e.label ORDER BY c DESC LIMIT 10", $ea ), ARRAY_A );
		return array( 'rows' => $rows, 'reasons' => $why );
	}

	/* ------------------------------------------------------------------ */
	/* Visitors / customers and activity                                   */
	/* ------------------------------------------------------------------ */

	public static function visitors( $r, $f, $limit = 25, $offset = 0 ) {
		global $wpdb;
		$ev = VLW_DB::t( 'events' );
		list( $ew, $ea ) = self::ev( $r, $f );
		$ew .= " AND e.visitor_id <> ''";
		$total = (int) $wpdb->get_var( self::q( "SELECT COUNT(DISTINCT e.visitor_id) FROM {$ev} e WHERE {$ew}", $ea ) );
		$rows  = (array) $wpdb->get_results( self::q( "SELECT e.visitor_id, MAX(e.user_id) uid, COUNT(*) events, MAX(e.ts) last_ts, MIN(e.ts) first_ts, SUM(e.type = 'add_to_cart') atc, SUM(e.type = 'purchase') orders, COALESCE(SUM(IF(e.type = 'purchase', e.value, 0)),0) spent, MAX(e.cc) cc, MAX(e.device) device, MAX(e.src) src FROM {$ev} e WHERE {$ew} GROUP BY e.visitor_id ORDER BY last_ts DESC LIMIT %d OFFSET %d", array_merge( $ea, array( (int) $limit, (int) $offset ) ) ), ARRAY_A );
		if ( $rows ) {
			$vids = wp_list_pluck( $rows, 'visitor_id' );
			$ph   = implode( ',', array_fill( 0, count( $vids ), '%s' ) );
			$cnt  = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT visitor_id, COUNT(*) n, MAX(user_id) uid FROM ' . VL_DB::t( 'sessions' ) . " WHERE visitor_id IN ({$ph}) GROUP BY visitor_id", $vids ), ARRAY_A ) as $c ) { // phpcs:ignore
				$cnt[ $c['visitor_id'] ] = $c;
			}
			foreach ( $rows as &$x ) {
				$x['sessions'] = isset( $cnt[ $x['visitor_id'] ] ) ? (int) $cnt[ $x['visitor_id'] ]['n'] : 0;
				if ( ! $x['uid'] && isset( $cnt[ $x['visitor_id'] ] ) ) {
					$x['uid'] = (int) $cnt[ $x['visitor_id'] ]['uid'];
				}
			}
			unset( $x );
		}
		return array( 'rows' => $rows, 'total' => $total );
	}

	/** New vs returning: shoppers (visitors with commerce activity) and customers (orders). */
	public static function mix( $r, $f ) {
		global $wpdb;
		list( $ew, $ea ) = self::ev( $r, array_diff_key( $f, array( 'type' => 1 ) ) );
		$shoppers = (array) $wpdb->get_results( self::q( 'SELECT s.is_new_visitor n, COUNT(*) c FROM ' . VL_DB::t( 'sessions' ) . ' s WHERE s.id IN (SELECT DISTINCT e.session_id FROM ' . VLW_DB::t( 'events' ) . " e WHERE {$ew} AND e.session_id > 0) GROUP BY s.is_new_visitor", $ea ), ARRAY_A );
		list( $ow, $oa ) = self::ord( $r, $f );
		$cust = (array) $wpdb->get_results( self::q( 'SELECT o.is_repeat rp, COUNT(*) c, COALESCE(SUM(o.total),0) rev FROM ' . VLW_DB::t( 'orders' ) . " o WHERE {$ow} GROUP BY o.is_repeat", $oa ), ARRAY_A );
		$out = array( 'new_shoppers' => 0, 'returning_shoppers' => 0, 'new_customers' => 0, 'repeat_customers' => 0, 'new_rev' => 0.0, 'repeat_rev' => 0.0 );
		foreach ( $shoppers as $x ) {
			$out[ $x['n'] ? 'new_shoppers' : 'returning_shoppers' ] = (int) $x['c'];
		}
		foreach ( $cust as $x ) {
			$out[ $x['rp'] ? 'repeat_customers' : 'new_customers' ] = (int) $x['c'];
			$out[ $x['rp'] ? 'repeat_rev' : 'new_rev' ] = (float) $x['rev'];
		}
		return $out;
	}

	public static function activity( $r, $f, $limit = 30, $offset = 0 ) {
		global $wpdb;
		list( $ew, $ea ) = self::ev( $r, $f );
		$ev    = VLW_DB::t( 'events' );
		$total = (int) $wpdb->get_var( self::q( "SELECT COUNT(*) FROM {$ev} e WHERE {$ew}", $ea ) );
		$rows  = (array) $wpdb->get_results( self::q( "SELECT e.* FROM {$ev} e WHERE {$ew} ORDER BY e.id DESC LIMIT %d OFFSET %d", array_merge( $ea, array( (int) $limit, (int) $offset ) ) ), ARRAY_A );
		return array( 'rows' => $rows, 'total' => $total );
	}

	/* ------------------------------------------------------------------ */
	/* Journey                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Everything known about one visitor / customer, merged across sessions.
	 *
	 * @param string $vid  Visitor ID or ''.
	 * @param int    $uid  WordPress user ID or 0 (links every visitor ID the user ever used).
	 */
	public static function journey( $vid, $uid ) {
		global $wpdb;
		$vids = array();
		if ( $vid ) {
			$vids[] = $vid;
		}
		if ( $uid ) {
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT visitor_id FROM ' . VL_DB::t( 'sessions' ) . ' WHERE user_id = %d LIMIT 50', $uid ) ) as $v ) {
				$vids[] = $v;
			}
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT visitor_id FROM ' . VLW_DB::t( 'events' ) . " WHERE user_id = %d AND visitor_id <> '' LIMIT 50", $uid ) ) as $v ) {
				$vids[] = $v;
			}
		}
		$vids = array_values( array_unique( array_filter( $vids ) ) );
		$res  = array( 'vids' => $vids, 'sessions' => array(), 'hits' => array(), 'events' => array(), 'woo' => array(), 'orders' => array(), 'carts' => array() );
		if ( ! $vids && ! $uid ) {
			return $res;
		}
		$ph = $vids ? implode( ',', array_fill( 0, count( $vids ), '%s' ) ) : "''";

		$sess = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . VL_DB::t( 'sessions' ) . " WHERE visitor_id IN ({$ph}) ORDER BY started ASC LIMIT 200", $vids ), ARRAY_A ); // phpcs:ignore
		$res['sessions'] = $sess;
		$sids = array_map( 'intval', wp_list_pluck( $sess, 'id' ) );
		if ( $sids ) {
			$sp = implode( ',', array_fill( 0, count( $sids ), '%d' ) );
			$res['hits']   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, session_id, ts, path, title, post_id, post_type, time_on_page, scroll_depth FROM ' . VL_DB::t( 'hits' ) . " WHERE session_id IN ({$sp}) ORDER BY ts ASC LIMIT 2500", $sids ), ARRAY_A ); // phpcs:ignore
			$res['events'] = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT session_id, ts, type, name, value FROM ' . VL_DB::t( 'events' ) . " WHERE session_id IN ({$sp}) ORDER BY ts ASC LIMIT 1000", $sids ), ARRAY_A ); // phpcs:ignore
		}
		$who  = array();
		$args = array();
		if ( $vids ) {
			$who[]  = "visitor_id IN ({$ph})";
			$args   = array_merge( $args, $vids );
		}
		if ( $uid ) {
			$who[]  = 'user_id = %d';
			$args[] = $uid;
		}
		$wh = implode( ' OR ', $who );
		$res['woo']    = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . VLW_DB::t( 'events' ) . " WHERE {$wh} ORDER BY ts ASC LIMIT 2500", $args ), ARRAY_A ); // phpcs:ignore
		$res['orders'] = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . VLW_DB::t( 'orders' ) . " WHERE {$wh} ORDER BY ts ASC LIMIT 200", $args ), ARRAY_A ); // phpcs:ignore
		$res['carts']  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . VLW_DB::t( 'carts' ) . " WHERE {$wh} ORDER BY created ASC LIMIT 100", $args ), ARRAY_A ); // phpcs:ignore
		return $res;
	}

	/* ------------------------------------------------------------------ */
	/* Orders                                                              */
	/* ------------------------------------------------------------------ */

	public static function orders_list( $r, $f, $limit = 25, $offset = 0 ) {
		global $wpdb;
		list( $ow, $oa ) = self::ord( $r, $f );
		$t     = VLW_DB::t( 'orders' );
		$total = (int) $wpdb->get_var( self::q( "SELECT COUNT(*) FROM {$t} o WHERE {$ow}", $oa ) );
		$rows  = (array) $wpdb->get_results( self::q( "SELECT o.* FROM {$t} o WHERE {$ow} ORDER BY o.ts DESC LIMIT %d OFFSET %d", array_merge( $oa, array( (int) $limit, (int) $offset ) ) ), ARRAY_A );
		return array( 'rows' => $rows, 'total' => $total );
	}

	public static function by_payment( $r, $f ) {
		global $wpdb;
		list( $ow, $oa ) = self::ord( $r, $f );
		return (array) $wpdb->get_results( self::q( 'SELECT o.payment_method m, COUNT(*) orders, SUM(o.total) revenue FROM ' . VLW_DB::t( 'orders' ) . " o WHERE {$ow} AND o.payment_method <> '' GROUP BY o.payment_method ORDER BY revenue DESC", $oa ), ARRAY_A );
	}

	public static function row_counts() {
		global $wpdb;
		$out = array();
		foreach ( array( 'events', 'carts', 'orders', 'items' ) as $t ) {
			$out[ $t ] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . VLW_DB::t( $t ) ); // phpcs:ignore
		}
		return $out;
	}
}
