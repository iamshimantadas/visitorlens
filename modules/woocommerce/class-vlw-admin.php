<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * VisitorLens → WooCommerce screens. A separate page with its own tabs and filter bar;
 * it re-uses the core look & feel (hero, KPI cards, tables, charts) but none of the core reports.
 */
class VLW_Admin {

	const PER = 25;

	/** @var array Parsed filters. */
	private static $f = array();
	/** @var array Raw filter inputs (for re-populating the form). */
	private static $raw = array();

	public static function init() {
		add_filter( 'vl_nav_items', array( __CLASS__, 'nav' ) );
		add_action( 'admin_post_vlw_save_settings', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_vlw_purge', array( __CLASS__, 'handle_purge' ) );
	}

	public static function nav( $items ) {
		$new = array();
		foreach ( $items as $slug => $v ) {
			if ( 'vl-security' === $slug ) {
				$new['vl-woo'] = array( 'WooCommerce', 'cart', array( __CLASS__, 'page' ) );
			}
			$new[ $slug ] = $v;
		}
		if ( ! isset( $new['vl-woo'] ) ) {
			$new['vl-woo'] = array( 'WooCommerce', 'cart', array( __CLASS__, 'page' ) );
		}
		return $new;
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	private static function g( $k, $d = '' ) {
		return isset( $_GET[ $k ] ) && is_scalar( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : $d; // phpcs:ignore
	}

	private static function tabs() {
		return array(
			'overview'    => array( __( 'Overview', 'visitorlens' ), 'dashboard' ),
			'visitors'    => array( __( 'Visitors & customers', 'visitorlens' ), 'groups' ),
			'products'    => array( __( 'Products', 'visitorlens' ), 'products' ),
			'categories'  => array( __( 'Categories', 'visitorlens' ), 'category' ),
			'locations'   => array( __( 'Locations', 'visitorlens' ), 'location-alt' ),
			'devices'     => array( __( 'Devices', 'visitorlens' ), 'smartphone' ),
			'sources'     => array( __( 'Traffic sources', 'visitorlens' ), 'randomize' ),
			'abandonment' => array( __( 'Cart abandonment', 'visitorlens' ), 'cart' ),
			'checkout'    => array( __( 'Checkout funnel', 'visitorlens' ), 'filter' ),
			'coupons'     => array( __( 'Coupons', 'visitorlens' ), 'tickets-alt' ),
			'revenue'     => array( __( 'Revenue', 'visitorlens' ), 'chart-bar' ),
			'activity'    => array( __( 'Activity log', 'visitorlens' ), 'list-view' ),
			'journey'     => array( __( 'Journey', 'visitorlens' ), 'admin-users' ),
			'settings'    => array( __( 'Settings', 'visitorlens' ), 'admin-generic' ),
		);
	}

	private static function n( $v, $d = 0 ) {
		return esc_html( number_format_i18n( (float) $v, $d ) );
	}

	private static function m( $v ) {
		return esc_html( VLW_Stats::money( $v ) );
	}

	private static function pc( $v ) {
		return esc_html( number_format_i18n( (float) $v, 1 ) ) . '%';
	}

	private static function badge( $text, $tone = 'gray' ) {
		return '<span class="vl-badge b-' . esc_attr( $tone ) . '">' . esc_html( $text ) . '</span>';
	}

	/** Build a URL for this page keeping range + filters. */
	private static function u( $tab, $extra = array() ) {
		$a = array( 'page' => 'vl-woo' );
		if ( 'overview' !== $tab ) {
			$a['tab'] = $tab;
		}
		foreach ( array( 'vl_range', 'vl_from', 'vl_to' ) as $k ) {
			if ( '' !== self::g( $k ) ) {
				$a[ $k ] = self::g( $k );
			}
		}
		$raw = array_filter( self::$raw, 'strlen' );
		if ( $raw ) {
			$a['wf'] = $raw;
		}
		foreach ( $extra as $k => $v ) {
			if ( null === $v ) {
				unset( $a[ $k ] );
			} else {
				$a[ $k ] = $v;
			}
		}
		return add_query_arg( $a, admin_url( 'admin.php' ) );
	}

	private static function pager( $tab, $total, $cur, $extra = array() ) {
		$pages = (int) ceil( $total / self::PER );
		if ( $pages < 2 ) {
			return '';
		}
		$h  = '<div class="vl-pager"><span class="displaying-num">' . esc_html( sprintf( /* translators: %s number */ _n( '%s item', '%s items', $total, 'visitorlens' ), number_format_i18n( $total ) ) ) . '</span> ';
		$win = array_unique( array_filter( array_merge( array( 1, $pages ), range( max( 1, $cur - 2 ), min( $pages, $cur + 2 ) ) ) ) );
		sort( $win );
		$prev = 0;
		foreach ( $win as $p ) {
			if ( $prev && $p - $prev > 1 ) {
				$h .= ' … ';
			}
			$h   .= $p === $cur ? ' <span class="button button-primary disabled">' . (int) $p . '</span>' : ' <a class="button" href="' . esc_url( self::u( $tab, array_merge( $extra, array( 'paged' => $p ) ) ) ) . '">' . (int) $p . '</a>';
			$prev = $p;
		}
		return $h . '</div>';
	}

	private static function pname( $pid, $title = '' ) {
		static $cache = array();
		if ( '' === $title ) {
			if ( ! isset( $cache[ $pid ] ) ) {
				$cache[ $pid ] = $pid ? get_the_title( $pid ) : '';
			}
			$title = $cache[ $pid ];
		}
		return '' !== $title ? $title : ( $pid ? '#' . $pid : '—' );
	}

	private static function product_link( $pid, $title = '' ) {
		$name = self::pname( $pid, $title );
		$edit = $pid ? get_edit_post_link( $pid, '' ) : '';
		return $edit ? '<a href="' . esc_url( $edit ) . '"><b>' . esc_html( wp_trim_words( $name, 10, '…' ) ) . '</b></a>' : '<b>' . esc_html( $name ) . '</b>';
	}

	private static function who( $vid, $uid ) {
		$label = esc_html__( 'Guest', 'visitorlens' );
		if ( $uid ) {
			$u = get_userdata( (int) $uid );
			if ( $u ) {
				$label = '<a href="' . esc_url( get_edit_user_link( $uid ) ) . '">' . esc_html( $u->display_name ) . '</a>';
			}
		}
		$vlink = $vid ? ' <a class="vl-muted" href="' . esc_url( self::u( 'journey', array( 'cust' => $vid, 'wf' => null ) ) ) . '"><code>' . esc_html( substr( $vid, 0, 8 ) ) . '</code></a>' : '';
		return $label . $vlink;
	}

	private static function flag( $cc ) {
		return $cc ? esc_html( VL_Geo::flag( $cc ) ) . ' ' . esc_html( $cc ) : '—';
	}

	private static function order_link( $oid ) {
		$o = function_exists( 'wc_get_order' ) ? wc_get_order( $oid ) : null;
		$url = $o ? $o->get_edit_order_url() : '';
		return $url ? '<a href="' . esc_url( $url ) . '">#' . (int) $oid . '</a>' : '#' . (int) $oid;
	}

	/* ------------------------------------------------------------------ */
	/* Filters                                                             */
	/* ------------------------------------------------------------------ */

	private static function parse_filters() {
		global $wpdb;
		$wf  = isset( $_GET['wf'] ) && is_array( $_GET['wf'] ) ? wp_unslash( $_GET['wf'] ) : array(); // phpcs:ignore
		$raw = array();
		foreach ( array( 'cc', 'device', 'src', 'category', 'product', 'cust', 'type' ) as $k ) {
			$raw[ $k ] = isset( $wf[ $k ] ) && is_scalar( $wf[ $k ] ) ? trim( sanitize_text_field( $wf[ $k ] ) ) : '';
		}
		$f = array();
		if ( preg_match( '/^[A-Za-z]{2}$/', $raw['cc'] ) ) {
			$f['cc'] = strtoupper( $raw['cc'] );
		} elseif ( '' !== $raw['cc'] ) {
			// Allow a country name: resolve through the sessions table.
			$cc = $wpdb->get_var( $wpdb->prepare( 'SELECT country_code FROM ' . VL_DB::t( 'sessions' ) . ' WHERE country LIKE %s AND country_code <> \'\' LIMIT 1', '%' . $wpdb->esc_like( $raw['cc'] ) . '%' ) );
			if ( $cc ) {
				$f['cc'] = $cc;
			}
		}
		if ( in_array( $raw['device'], array( 'desktop', 'mobile', 'tablet', 'tv' ), true ) ) {
			$f['device'] = $raw['device'];
		}
		if ( in_array( $raw['src'], array( 'direct', 'search', 'social', 'referral', 'campaign' ), true ) ) {
			$f['src'] = $raw['src'];
		}
		if ( $raw['category'] ) {
			$f['category'] = absint( $raw['category'] );
		}
		if ( array_key_exists( $raw['type'], VLW_Stats::types() ) ) {
			$f['type'] = $raw['type'];
		}
		if ( '' !== $raw['product'] ) {
			if ( ctype_digit( $raw['product'] ) ) {
				$f['product'] = array( (int) $raw['product'] );
			} else {
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_status = 'publish' AND post_title LIKE %s LIMIT 25", '%' . $wpdb->esc_like( $raw['product'] ) . '%' ) );
				$f['product'] = $ids ? array_map( 'intval', $ids ) : array( 0 => -1 ); // no match => empty result.
			}
		}
		if ( '' !== $raw['cust'] ) {
			$c = self::resolve_customer( $raw['cust'] );
			$f = array_merge( $f, $c );
		}
		self::$raw = $raw;
		self::$f   = $f;
	}

	/** Visitor ID, WordPress user ID, e-mail or login => filter parts. Never stored. */
	private static function resolve_customer( $in ) {
		$in = trim( $in );
		if ( preg_match( '/^[a-f0-9]{32}$/i', $in ) ) {
			return array( 'visitor' => strtolower( $in ) );
		}
		if ( ctype_digit( $in ) ) {
			return array( 'user' => (int) $in );
		}
		$u = is_email( $in ) ? get_user_by( 'email', $in ) : get_user_by( 'login', $in );
		if ( $u ) {
			return array( 'user' => (int) $u->ID );
		}
		return array( 'visitor' => str_repeat( '0', 32 ) ); // unknown => nothing matches.
	}

	private static function filter_bar( $tab ) {
		$r = VL_Admin::$r;
		$presets = array(
			'today' => __( 'Today', 'visitorlens' ), 'yesterday' => __( 'Yesterday', 'visitorlens' ), '7d' => __( 'Last 7 days', 'visitorlens' ),
			'30d' => __( 'Last 30 days', 'visitorlens' ), '90d' => __( 'Last 90 days', 'visitorlens' ), 'month' => __( 'This month', 'visitorlens' ),
			'lastmonth' => __( 'Last month', 'visitorlens' ), 'year' => __( 'This year', 'visitorlens' ), 'all' => __( 'All time', 'visitorlens' ), 'custom' => __( 'Custom range…', 'visitorlens' ),
		);
		echo '<form method="get" class="vl-bar"><input type="hidden" name="page" value="vl-woo">';
		if ( 'overview' !== $tab ) {
			echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		}
		echo '<div class="vl-bar-range"><span class="dashicons dashicons-calendar-alt"></span><select id="vl-range" name="vl_range">';
		foreach ( $presets as $k => $l ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $r['key'], $k, false ), esc_html( $l ) );
		}
		echo '</select><span id="vl-custom"><input type="date" name="vl_from" value="' . esc_attr( substr( $r['from'], 0, 10 ) ) . '"><i>→</i><input type="date" name="vl_to" value="' . esc_attr( substr( $r['to'], 0, 10 ) ) . '"></span>';
		echo '<button class="button button-primary">' . esc_html__( 'Apply', 'visitorlens' ) . '</button></div>';
		echo '<span class="vl-range-label">' . esc_html( substr( $r['from'], 0, 10 ) . ' → ' . substr( $r['to'], 0, 10 ) ) . '</span>';

		$n = count( array_filter( self::$raw, 'strlen' ) );
		echo '<details class="vl-filters"' . ( $n ? ' open' : '' ) . '><summary><span class="dashicons dashicons-filter"></span>' . esc_html( sprintf( /* translators: %d number */ __( 'Filters (%d active)', 'visitorlens' ), $n ) ) . '</summary><div class="vl-filter-grid">';
		$field = function ( $label, $html ) {
			echo '<div><label>' . esc_html( $label ) . '</label>' . $html . '</div>'; // phpcs:ignore
		};
		$field( __( 'Country (code or name)', 'visitorlens' ), '<input type="text" name="wf[cc]" value="' . esc_attr( self::$raw['cc'] ) . '" placeholder="US">' );
		$dev = array( '' => __( 'Any', 'visitorlens' ), 'desktop' => 'Desktop', 'mobile' => 'Mobile', 'tablet' => 'Tablet', 'tv' => 'TV' );
		$field( __( 'Device', 'visitorlens' ), self::sel( 'wf[device]', $dev, self::$raw['device'] ) );
		$src = array( '' => __( 'Any', 'visitorlens' ), 'direct' => __( 'Direct', 'visitorlens' ), 'search' => __( 'Search engines', 'visitorlens' ), 'social' => __( 'Social networks', 'visitorlens' ), 'referral' => __( 'Other websites', 'visitorlens' ), 'campaign' => __( 'Campaigns', 'visitorlens' ) );
		$field( __( 'Traffic source', 'visitorlens' ), self::sel( 'wf[src]', $src, self::$raw['src'] ) );
		$cats = array( '' => __( 'Any', 'visitorlens' ) );
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 300, 'orderby' => 'name' ) );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $t ) {
				$cats[ $t->term_id ] = $t->name;
			}
		}
		$field( __( 'Category', 'visitorlens' ), self::sel( 'wf[category]', $cats, self::$raw['category'] ) );
		$field( __( 'Product (ID or name)', 'visitorlens' ), '<input type="text" name="wf[product]" value="' . esc_attr( self::$raw['product'] ) . '">' );
		$field( __( 'Customer / visitor (ID, e-mail, visitor ID)', 'visitorlens' ), '<input type="text" name="wf[cust]" value="' . esc_attr( self::$raw['cust'] ) . '">' );
		$types = array( '' => __( 'Any', 'visitorlens' ) );
		foreach ( VLW_Stats::types() as $k => $t ) {
			$types[ $k ] = $t[0];
		}
		$field( __( 'Event type (activity log)', 'visitorlens' ), self::sel( 'wf[type]', $types, self::$raw['type'] ) );
		echo '</div><div class="vl-filter-foot"><button class="button">' . esc_html__( 'Apply filters', 'visitorlens' ) . '</button> <a class="button-link" href="' . esc_url( self::u( $tab, array( 'wf' => null ) ) ) . '">' . esc_html__( 'Reset filters', 'visitorlens' ) . '</a></div></details></form>';

		if ( $n ) {
			echo '<div class="vl-chips">';
			foreach ( array_filter( self::$raw, 'strlen' ) as $k => $v ) {
				$rest = array_filter( self::$raw, 'strlen' );
				unset( $rest[ $k ] );
				printf( '<a class="vl-chip" href="%s">%s: %s ✕</a>', esc_url( self::u( $tab, array( 'wf' => $rest ? $rest : null ) ) ), esc_html( $k ), esc_html( $v ) );
			}
			echo '</div>';
		}
	}

	private static function sel( $name, $opts, $cur ) {
		$h = '<select name="' . esc_attr( $name ) . '">';
		foreach ( $opts as $k => $l ) {
			$h .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( (string) $cur, (string) $k, false ), esc_html( $l ) );
		}
		return $h . '</select>';
	}

	/* ------------------------------------------------------------------ */
	/* Page                                                                */
	/* ------------------------------------------------------------------ */

	public static function page() {
		VL_Admin::head( 'WooCommerce', array(), false );
		if ( ! VLW_Loader::active() ) {
			echo '<div class="vl-alert warn"><span class="dashicons dashicons-warning"></span><div><b>' . esc_html__( 'WooCommerce is not active.', 'visitorlens' ) . '</b> ' . esc_html__( 'Install and activate WooCommerce to unlock customer-journey, cart, checkout, coupon and revenue analytics. Nothing is tracked until then.', 'visitorlens' ) . '</div></div>';
			VL_Admin::foot();
			return;
		}
		self::parse_filters();
		$tab = self::g( 'tab', 'overview' );
		$tabs = self::tabs();
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}

		echo '<div class="vl-tabs" role="tablist">';
		foreach ( $tabs as $k => $t ) {
			printf( '<a role="tab" class="%s" href="%s"><span class="dashicons dashicons-%s"></span>%s</a>', $k === $tab ? 'on' : '', esc_url( self::u( $k, array( 'paged' => null ) ) ), esc_attr( $t[1] ), esc_html( $t[0] ) );
		}
		echo '</div>';

		if ( ! VLW_Settings::get( 'enabled' ) && 'settings' !== $tab ) {
			echo '<div class="vl-alert warn"><span class="dashicons dashicons-warning"></span><div><b>' . esc_html__( 'WooCommerce tracking is turned off.', 'visitorlens' ) . '</b> <a href="' . esc_url( self::u( 'settings' ) ) . '">' . esc_html__( 'Enable it in the Settings tab', 'visitorlens' ) . '</a></div></div>';
		}
		if ( 'settings' !== $tab ) {
			self::filter_bar( $tab );
		}
		$m = 'tab_' . $tab;
		self::$m( VL_Admin::$r, self::$f );
		VL_Admin::foot();
	}

	/* ------------------------------------------------------------------ */
	/* Blocks                                                              */
	/* ------------------------------------------------------------------ */

	private static function funnel_html( $stages ) {
		$h = '<div class="vlw-funnel">';
		$max = max( 1, $stages ? $stages[0]['n'] : 1 );
		foreach ( $stages as $i => $s ) {
			$w   = max( 2, min( 100, $s['n'] / $max * 100 ) );
			$h  .= '<div class="vlw-stage"><div class="vlw-stage-label"><b>' . esc_html( $s['label'] ) . '</b></div>';
			$h  .= '<div class="vlw-bar"><i style="width:' . esc_attr( round( $w, 1 ) ) . '%"></i><span>' . esc_html( number_format_i18n( $s['n'] ) ) . '</span></div>';
			$h  .= '<div class="vlw-stage-meta">';
			if ( $i ) {
				$h .= '<span>' . esc_html( number_format_i18n( $s['of_prev'], 1 ) ) . '% ' . esc_html__( 'of previous', 'visitorlens' ) . '</span>' . self::badge( '−' . number_format_i18n( $s['drop'], 1 ) . '% ' . __( 'drop-off', 'visitorlens' ), $s['drop'] > 60 ? 'red' : ( $s['drop'] > 30 ? 'amber' : 'gray' ) );
			} else {
				$h .= '<span>' . esc_html__( 'Start of funnel', 'visitorlens' ) . '</span>';
			}
			$h .= '</div></div>';
		}
		return $h . '<p class="vl-muted vlw-note">' . esc_html__( 'Each stage counts distinct visits that reached it (purchase counts orders). Stages are not strictly nested: a visit can add to cart without viewing a product page, so a later stage can occasionally exceed the previous one.', 'visitorlens' ) . '</p></div>';
	}

	private static function dim_table( $rows, $head, $flag = false ) {
		$out = array();
		foreach ( $rows as $x ) {
			$label = $flag ? self::flag( $x['cc'] ) . ' ' . esc_html( $x['label'] ) : esc_html( $x['label'] );
			$out[] = array( $label, self::n( $x['visits'] ), self::n( $x['visitors'] ), self::n( $x['atc'] ), self::n( $x['orders'] ), self::m( $x['revenue'] ), self::pc( $x['conv'] ), self::n( $x['abandoned'] ) );
		}
		return VL_Admin::table( array( $head, __( 'Visits', 'visitorlens' ), __( 'Visitors', 'visitorlens' ), __( 'Added to cart', 'visitorlens' ), __( 'Orders', 'visitorlens' ), __( 'Revenue', 'visitorlens' ), __( 'Conversion', 'visitorlens' ), __( 'Abandoned', 'visitorlens' ) ), $out, array( 1, 2, 3, 4, 5, 6, 7 ) );
	}

	private static function short_labels( $keys, $r ) {
		return array_map( function ( $k ) use ( $r ) {
			return 'hour' === $r['group'] ? substr( $k, 11 ) . 'h' : ( 'month' === $r['group'] ? $k : substr( $k, 5 ) );
		}, $keys );
	}

	/* ------------------------------------------------------------------ */
	/* Tabs                                                                */
	/* ------------------------------------------------------------------ */

	private static function tab_overview( $r, $f ) {
		$o = VLW_Stats::overview( $r, $f );
		echo '<div class="vl-kpis">';
		echo VL_Admin::kpi( __( 'Revenue', 'visitorlens' ), VLW_Stats::money( $o['revenue'] ), sprintf( /* translators: %s money */ __( 'Net %s after refunds', 'visitorlens' ), VLW_Stats::money( $o['net'] ) ), 'green' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Orders', 'visitorlens' ), number_format_i18n( $o['orders'] ), sprintf( /* translators: %s number */ __( '%s items sold', 'visitorlens' ), number_format_i18n( $o['qty'] ) ), 'blue' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Conversion rate', 'visitorlens' ), number_format_i18n( $o['conversion'], 2 ) . '%', sprintf( /* translators: %s number */ __( '%s visits', 'visitorlens' ), number_format_i18n( $o['visits'] ) ), 'blue' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Average order value', 'visitorlens' ), VLW_Stats::money( $o['aov'] ), sprintf( /* translators: %s money */ __( '%s revenue / visit', 'visitorlens' ), VLW_Stats::money( $o['rpv'] ) ) ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Cart abandonment', 'visitorlens' ), number_format_i18n( $o['abandon']['rate'], 1 ) . '%', sprintf( /* translators: %s money */ __( '%s left in carts', 'visitorlens' ), VLW_Stats::money( $o['abandon']['lost'] ) ), $o['abandon']['rate'] > 70 ? 'red' : 'amber' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Repeat customers', 'visitorlens' ), number_format_i18n( $o['repeat_pct'], 1 ) . '%', __( 'Share of orders', 'visitorlens' ) ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Discounts given', 'visitorlens' ), VLW_Stats::money( $o['discount'] ), __( 'Coupons & sales', 'visitorlens' ) ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Unique visitors', 'visitorlens' ), number_format_i18n( $o['visitors'] ) ); // phpcs:ignore
		echo '</div>';

		$ser    = VLW_Stats::series( $r, $f );
		$labels = array_keys( $ser );
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Customer journey funnel', 'visitorlens' ), self::funnel_html( VLW_Stats::funnel( $r, $f ) ), 'wide' );
		VL_Admin::panel( __( 'Visits, carts and orders', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'line', 'labels' => $labels, 'short' => self::short_labels( $labels, $r ), 'height' => 240, 'series' => array(
			array( 'name' => __( 'Visits', 'visitorlens' ), 'data' => array_column( $ser, 'visits' ) ),
			array( 'name' => __( 'Added to cart', 'visitorlens' ), 'data' => array_column( $ser, 'atc' ) ),
			array( 'name' => __( 'Orders', 'visitorlens' ), 'data' => array_column( $ser, 'orders' ) ),
		) ) ) );
		VL_Admin::panel( __( 'Revenue', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'bar', 'labels' => self::short_labels( $labels, $r ), 'data' => array_map( function ( $v ) {
			return round( $v, 2 );
		}, array_column( $ser, 'revenue' ) ), 'name' => __( 'Revenue', 'visitorlens' ), 'height' => 240 ) ) );

		$p    = VLW_Stats::products( $r, $f, 'revenue', 6, 0 );
		$rows = array();
		foreach ( $p['rows'] as $x ) {
			$rows[] = array( self::product_link( $x['pid'], $x['title'] ), self::n( $x['views'] ), self::n( $x['atc'] ), self::n( $x['sold'] ), self::m( $x['revenue'] ) );
		}
		VL_Admin::panel( __( 'Top products', 'visitorlens' ), VL_Admin::table( array( __( 'Product', 'visitorlens' ), __( 'Views', 'visitorlens' ), __( 'Added', 'visitorlens' ), __( 'Sold', 'visitorlens' ), __( 'Revenue', 'visitorlens' ) ), $rows, array( 1, 2, 3, 4 ) ), '', '<a href="' . esc_url( self::u( 'products' ) ) . '">' . esc_html__( 'All products →', 'visitorlens' ) . '</a>' );
		VL_Admin::panel( __( 'Top traffic sources', 'visitorlens' ), self::dim_table( array_slice( VLW_Stats::dimension( $r, $f, 'referrer_type' ), 0, 6 ), __( 'Source', 'visitorlens' ) ), '', '<a href="' . esc_url( self::u( 'sources' ) ) . '">' . esc_html__( 'All sources →', 'visitorlens' ) . '</a>' );
		echo '</div>';
		self::privacy_note();
	}

	private static function privacy_note() {
		echo '<p class="vl-muted vlw-note">' . esc_html__( 'Product views, time on page and scroll depth come from the core VisitorLens tracker. Cart, coupon, checkout and order events are recorded on the server through WooCommerce hooks. No passwords, card data or addresses are collected.', 'visitorlens' ) . '</p>';
	}

	private static function tab_visitors( $r, $f ) {
		$mix = VLW_Stats::mix( $r, $f );
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'New vs returning shoppers', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'donut', 'items' => array( array( 'label' => __( 'New visitors', 'visitorlens' ), 'value' => $mix['new_shoppers'] ), array( 'label' => __( 'Returning visitors', 'visitorlens' ), 'value' => $mix['returning_shoppers'] ) ) ) ) . '<p class="vl-muted">' . esc_html__( 'Visits with at least one cart, checkout or order event.', 'visitorlens' ) . '</p>' );
		VL_Admin::panel( __( 'New vs repeat customers', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'donut', 'items' => array( array( 'label' => __( 'First order', 'visitorlens' ), 'value' => $mix['new_customers'] ), array( 'label' => __( 'Repeat order', 'visitorlens' ), 'value' => $mix['repeat_customers'] ) ) ) ) . '<p class="vl-muted">' . esc_html( sprintf( /* translators: 1 money 2 money */ __( 'Revenue: first orders %1$s · repeat orders %2$s', 'visitorlens' ), VLW_Stats::money( $mix['new_rev'] ), VLW_Stats::money( $mix['repeat_rev'] ) ) ) . '</p>' );

		$paged = max( 1, (int) self::g( 'paged', 1 ) );
		$d     = VLW_Stats::visitors( $r, $f, self::PER, ( $paged - 1 ) * self::PER );
		$rows  = array();
		foreach ( $d['rows'] as $x ) {
			$rows[] = array(
				self::who( $x['visitor_id'], (int) $x['uid'] ),
				self::flag( $x['cc'] ) . '<br><small>' . esc_html( $x['device'] . ( $x['src'] ? ' · ' . $x['src'] : '' ) ) . '</small>',
				self::n( $x['sessions'] ),
				self::n( $x['events'] ),
				self::n( $x['atc'] ),
				self::n( $x['orders'] ),
				self::m( $x['spent'] ),
				esc_html( substr( $x['last_ts'], 0, 16 ) ),
				'<a href="' . esc_url( self::u( 'journey', array( 'cust' => $x['visitor_id'], 'wf' => null ) ) ) . '">' . esc_html__( 'Journey →', 'visitorlens' ) . '</a>',
			);
		}
		VL_Admin::panel( __( 'Shoppers', 'visitorlens' ), VL_Admin::table( array( __( 'Visitor / customer', 'visitorlens' ), __( 'Location · device', 'visitorlens' ), __( 'Visits', 'visitorlens' ), __( 'Events', 'visitorlens' ), __( 'Added', 'visitorlens' ), __( 'Orders', 'visitorlens' ), __( 'Spent', 'visitorlens' ), __( 'Last activity', 'visitorlens' ), '' ), $rows, array( 2, 3, 4, 5, 6 ) ) . self::pager( 'visitors', $d['total'], $paged ), 'wide' );
		echo '</div>';
	}

	private static function tab_products( $r, $f ) {
		$order = self::g( 'sort', 'views' );
		if ( ! in_array( $order, array( 'views', 'atc', 'sold', 'revenue' ), true ) ) {
			$order = 'views';
		}
		$paged = max( 1, (int) self::g( 'paged', 1 ) );
		$d     = VLW_Stats::products( $r, $f, $order, self::PER, ( $paged - 1 ) * self::PER );
		$rows  = array();
		foreach ( $d['rows'] as $x ) {
			$rows[] = array( self::product_link( $x['pid'], $x['title'] ), self::n( $x['views'] ), self::n( $x['viewers'] ), esc_html( VL_Stats::dur( $x['avg_time'] ) ), self::n( $x['avg_scroll'] ) . '%', self::n( $x['atc'] ), self::n( $x['removed'] ), self::pc( $x['atc_rate'] ), self::n( $x['orders'] ), self::n( $x['sold'] ), self::m( $x['revenue'] ), self::pc( $x['buy_rate'] ) );
		}
		$sorts = array( 'views' => __( 'Most viewed', 'visitorlens' ), 'atc' => __( 'Most added to cart', 'visitorlens' ), 'sold' => __( 'Most sold', 'visitorlens' ), 'revenue' => __( 'Highest revenue', 'visitorlens' ) );
		$bar   = '<div class="vl-filterbar" style="margin-bottom:10px">';
		foreach ( $sorts as $k => $l ) {
			$bar .= '<a class="button' . ( $k === $order ? ' button-primary' : '' ) . '" href="' . esc_url( self::u( 'products', array( 'sort' => $k, 'paged' => null ) ) ) . '">' . esc_html( $l ) . '</a> ';
		}
		$bar .= '</div>';
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Product analytics', 'visitorlens' ), $bar . VL_Admin::table( array( __( 'Product', 'visitorlens' ), __( 'Views', 'visitorlens' ), __( 'Viewers', 'visitorlens' ), __( 'Avg. time', 'visitorlens' ), __( 'Scroll', 'visitorlens' ), __( 'Added', 'visitorlens' ), __( 'Removed', 'visitorlens' ), __( 'Add rate', 'visitorlens' ), __( 'Orders', 'visitorlens' ), __( 'Units', 'visitorlens' ), __( 'Revenue', 'visitorlens' ), __( 'Buy rate', 'visitorlens' ) ), $rows, array( 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11 ) ) . self::pager( 'products', $d['total'], $paged, array( 'sort' => $order ) ), 'wide', esc_html__( 'Add rate = viewers who added to cart · Buy rate = orders per viewer', 'visitorlens' ) );

		$kw   = VLW_Stats::search_terms( $r, $f );
		$rows = array();
		foreach ( $kw as $x ) {
			$rows[] = array( '<b>' . esc_html( $x['kw'] ) . '</b>', self::n( $x['searches'] ), self::n( $x['visitors'] ), self::n( $x['results'], 1 ), (int) $x['zero'] ? '<span class="vl-neg">' . self::n( $x['zero'] ) . '</span>' : '0' );
		}
		VL_Admin::panel( __( 'Product search keywords', 'visitorlens' ), VL_Admin::table( array( __( 'Keyword', 'visitorlens' ), __( 'Searches', 'visitorlens' ), __( 'Visitors', 'visitorlens' ), __( 'Avg. results', 'visitorlens' ), __( 'No results', 'visitorlens' ) ), $rows, array( 1, 2, 3, 4 ) ), 'wide', esc_html__( 'Searches with no results show demand you do not serve', 'visitorlens' ) );
		echo '</div>';
	}

	private static function tab_categories( $r, $f ) {
		$rows = VLW_Stats::categories( $r, $f );
		$out  = array();
		foreach ( $rows as $x ) {
			$out[] = array( '<b>' . esc_html( $x['name'] ) . '</b>', self::n( $x['list_views'] ), self::n( $x['views'] ), self::n( $x['atc'] ), self::n( $x['orders'] ), self::n( $x['sold'] ), self::m( $x['revenue'] ) );
		}
		$items = array();
		foreach ( array_slice( $rows, 0, 8 ) as $x ) {
			$items[] = array( 'label' => $x['name'], 'value' => (int) round( $x['revenue'] ) );
		}
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Revenue by category', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'donut', 'items' => $items ) ) . '<p class="vl-muted">' . esc_html__( 'Orders are credited to each product’s primary (first) category.', 'visitorlens' ) . '</p>' );
		VL_Admin::panel( __( 'Category analytics', 'visitorlens' ), VL_Admin::table( array( __( 'Category', 'visitorlens' ), __( 'Listing views', 'visitorlens' ), __( 'Product views', 'visitorlens' ), __( 'Added to cart', 'visitorlens' ), __( 'Orders', 'visitorlens' ), __( 'Units', 'visitorlens' ), __( 'Revenue', 'visitorlens' ) ), $out, array( 1, 2, 3, 4, 5, 6 ) ), 'wide' );
		echo '</div>';
	}

	private static function tab_locations( $r, $f ) {
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Countries', 'visitorlens' ), self::dim_table( VLW_Stats::dimension( $r, $f, 'country_code' ), __( 'Country', 'visitorlens' ), true ), 'wide' );
		VL_Admin::panel( __( 'Regions / states', 'visitorlens' ), self::dim_table( VLW_Stats::dimension( $r, $f, 'region', 25 ), __( 'Region', 'visitorlens' ), true ) );
		VL_Admin::panel( __( 'Cities', 'visitorlens' ), self::dim_table( VLW_Stats::dimension( $r, $f, 'city', 25 ), __( 'City', 'visitorlens' ), true ) );
		echo '</div><p class="vl-muted vlw-note">' . esc_html__( 'Location comes from the GeoIP data of each visit. Orders are attributed through the visit that placed them.', 'visitorlens' ) . '</p>';
	}

	private static function tab_devices( $r, $f ) {
		$dev   = VLW_Stats::dimension( $r, $f, 'device_type', 10 );
		$items = array();
		foreach ( $dev as $x ) {
			$items[] = array( 'label' => ucfirst( $x['label'] ), 'value' => $x['visits'] );
		}
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Visits by device', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'donut', 'items' => $items ) ) );
		VL_Admin::panel( __( 'Device conversion', 'visitorlens' ), self::dim_table( $dev, __( 'Device', 'visitorlens' ) ) );
		VL_Admin::panel( __( 'Browsers', 'visitorlens' ), self::dim_table( VLW_Stats::dimension( $r, $f, 'browser', 15 ), __( 'Browser', 'visitorlens' ) ), 'wide' );
		VL_Admin::panel( __( 'Operating systems', 'visitorlens' ), self::dim_table( VLW_Stats::dimension( $r, $f, 'os', 15 ), __( 'OS', 'visitorlens' ) ), 'wide' );
		echo '</div>';
	}

	private static function tab_sources( $r, $f ) {
		$types = VLW_Stats::dimension( $r, $f, 'referrer_type', 10 );
		$items = array();
		foreach ( $types as $x ) {
			$items[] = array( 'label' => ucfirst( $x['label'] ), 'value' => $x['visits'] );
		}
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Visits by source type', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'donut', 'items' => $items ) ) );
		VL_Admin::panel( __( 'Source types', 'visitorlens' ), self::dim_table( $types, __( 'Type', 'visitorlens' ) ) );
		VL_Admin::panel( __( 'Referring websites', 'visitorlens' ), self::dim_table( VLW_Stats::dimension( $r, $f, 'referrer_domain', 20 ), __( 'Website', 'visitorlens' ) ), 'wide' );
		VL_Admin::panel( __( 'Search engines', 'visitorlens' ), self::dim_table( VLW_Stats::dimension( $r, $f, 'search_engine', 10 ), __( 'Engine', 'visitorlens' ) ) );
		VL_Admin::panel( __( 'UTM sources', 'visitorlens' ), self::dim_table( VLW_Stats::dimension( $r, $f, 'utm_source', 15 ), __( 'Source', 'visitorlens' ) ) );
		VL_Admin::panel( __( 'UTM campaigns', 'visitorlens' ), self::dim_table( VLW_Stats::dimension( $r, $f, 'utm_campaign', 15 ), __( 'Campaign', 'visitorlens' ) ), 'wide' );
		echo '</div>';
	}

	private static function tab_abandonment( $r, $f ) {
		$a = VLW_Stats::abandonment( $r, $f );
		echo '<div class="vl-kpis">';
		echo VL_Admin::kpi( __( 'Abandonment rate', 'visitorlens' ), number_format_i18n( $a['rate'], 1 ) . '%', sprintf( /* translators: %s number */ __( '%s carts decided', 'visitorlens' ), number_format_i18n( $a['abandoned'] + $a['recovered'] + $a['ordered'] ) ), 'red' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Abandoned carts', 'visitorlens' ), number_format_i18n( $a['abandoned'] + $a['recovered'] ), sprintf( /* translators: %s number */ __( '%s reached checkout', 'visitorlens' ), number_format_i18n( $a['ab_checkout'] ) ), 'amber' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Lost value', 'visitorlens' ), VLW_Stats::money( $a['lost'] ), __( 'Still abandoned', 'visitorlens' ), 'red' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Recovered', 'visitorlens' ), number_format_i18n( $a['recovered'] ), sprintf( /* translators: %s money */ __( '%1$s%% of abandoned · %2$s', 'visitorlens' ), number_format_i18n( $a['recovery_rate'], 1 ), VLW_Stats::money( $a['won'] ) ), 'green' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Active carts', 'visitorlens' ), number_format_i18n( $a['active'] ), __( 'Not yet decided', 'visitorlens' ) ); // phpcs:ignore
		echo '</div>';

		$ser    = VLW_Stats::series( $r, $f );
		$labels = array_keys( $ser );
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Abandoned carts over time', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'bar', 'labels' => self::short_labels( $labels, $r ), 'data' => array_column( $ser, 'abandoned' ), 'name' => __( 'Abandoned', 'visitorlens' ), 'height' => 220, 'color' => '#e34948' ) ) );

		$rows = array();
		foreach ( VLW_Stats::abandoned_products( $r, $f ) as $pid => $x ) {
			$rows[] = array( self::product_link( $pid ), self::n( $x['carts'] ), self::n( $x['qty'] ) );
		}
		VL_Admin::panel( __( 'Most abandoned products', 'visitorlens' ), VL_Admin::table( array( __( 'Product', 'visitorlens' ), __( 'Carts', 'visitorlens' ), __( 'Units', 'visitorlens' ) ), $rows, array( 1, 2 ) ) );

		$paged = max( 1, (int) self::g( 'paged', 1 ) );
		$d     = VLW_Stats::abandoned_list( $r, $f, self::PER, ( $paged - 1 ) * self::PER );
		$rows  = array();
		foreach ( $d['rows'] as $c ) {
			$names = array();
			foreach ( array_slice( explode( ',', $c['contents'] ), 0, 3 ) as $pair ) {
				$b       = explode( ':', $pair );
				$names[] = esc_html( wp_trim_words( self::pname( (int) $b[0] ), 5, '…' ) ) . ' ×' . (int) ( isset( $b[1] ) ? $b[1] : 1 );
			}
			$rows[] = array(
				esc_html( substr( $c['abandoned_at'], 0, 16 ) ),
				self::who( $c['visitor_id'], (int) $c['user_id'] ),
				'<small>' . implode( '<br>', $names ) . ( (int) $c['items'] > 3 ? '<br>+' . ( (int) $c['items'] - 3 ) : '' ) . '</small>',
				self::m( $c['value'] ),
				$c['checkout_at'] ? self::badge( __( 'Checkout', 'visitorlens' ), 'amber' ) : self::badge( __( 'Cart', 'visitorlens' ) ),
				'recovered' === $c['status'] ? self::badge( __( 'Recovered', 'visitorlens' ), 'green' ) : self::badge( __( 'Lost', 'visitorlens' ), 'red' ),
				self::flag( $c['cc'] ),
				'<a href="' . esc_url( self::u( 'journey', array( 'cust' => $c['visitor_id'], 'wf' => null ) ) ) . '">' . esc_html__( 'Journey →', 'visitorlens' ) . '</a>',
			);
		}
		VL_Admin::panel( __( 'Abandoned carts', 'visitorlens' ), VL_Admin::table( array( __( 'Abandoned', 'visitorlens' ), __( 'Visitor / customer', 'visitorlens' ), __( 'Items', 'visitorlens' ), __( 'Value', 'visitorlens' ), __( 'Reached', 'visitorlens' ), __( 'Outcome', 'visitorlens' ), __( 'Country', 'visitorlens' ), '' ), $rows, array( 3 ) ) . self::pager( 'abandonment', $d['total'], $paged ), 'wide', sprintf( /* translators: %d minutes */ esc_html__( 'A cart is abandoned after %d idle minutes', 'visitorlens' ), (int) VLW_Settings::get( 'abandon_minutes' ) ) );
		echo '</div>';
	}

	private static function tab_checkout( $r, $f ) {
		$c   = VLW_Stats::checkout( $r, $f );
		$cnt = $c['counts'];
		$st  = array(
			array( 'key' => 'co', 'label' => __( 'Checkout started', 'visitorlens' ), 'n' => $cnt['checkout_start'], 'of_prev' => 100.0, 'drop' => 0.0 ),
			array( 'key' => 'pa', 'label' => __( 'Payment attempted', 'visitorlens' ), 'n' => $cnt['payment_attempt'], 'of_prev' => VLW_Stats::pct( $cnt['payment_attempt'], $cnt['checkout_start'] ), 'drop' => $cnt['checkout_start'] ? max( 0, round( ( 1 - $cnt['payment_attempt'] / $cnt['checkout_start'] ) * 100, 1 ) ) : 0.0 ),
			array( 'key' => 'pu', 'label' => __( 'Order completed', 'visitorlens' ), 'n' => $cnt['purchase'], 'of_prev' => VLW_Stats::pct( $cnt['purchase'], $cnt['payment_attempt'] ), 'drop' => $cnt['payment_attempt'] ? max( 0, round( ( 1 - $cnt['purchase'] / $cnt['payment_attempt'] ) * 100, 1 ) ) : 0.0 ),
		);
		echo '<div class="vl-kpis">';
		echo VL_Admin::kpi( __( 'Checkout completion', 'visitorlens' ), number_format_i18n( VLW_Stats::pct( $cnt['purchase'], $cnt['checkout_start'] ), 1 ) . '%', __( 'Orders ÷ checkouts started', 'visitorlens' ), 'green' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Validation errors', 'visitorlens' ), number_format_i18n( $cnt['checkout_error'] ), __( 'Form submissions rejected', 'visitorlens' ), 'amber' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Payment failures', 'visitorlens' ), number_format_i18n( $cnt['payment_failed'] ), __( 'Orders set to Failed', 'visitorlens' ), $cnt['payment_failed'] ? 'red' : '' ); // phpcs:ignore
		echo '</div><div class="vl-grid">';
		VL_Admin::panel( __( 'Checkout funnel', 'visitorlens' ), self::funnel_html( $st ) );

		$rows = array();
		foreach ( $c['errors'] as $code => $n ) {
			$rows[] = array( '<code>' . esc_html( $code ) . '</code>', self::n( $n ) );
		}
		VL_Admin::panel( __( 'Checkout validation errors', 'visitorlens' ), VL_Admin::table( array( __( 'Error code', 'visitorlens' ), __( 'Times', 'visitorlens' ) ), $rows, array( 1 ) ) . '<p class="vl-muted">' . esc_html__( 'Only WooCommerce error codes are stored, never the messages or what the customer typed.', 'visitorlens' ) . '</p>' );

		$rows = array();
		foreach ( $c['methods'] as $x ) {
			$rows[] = array( '<code>' . esc_html( $x['method'] ) . '</code>', self::n( $x['attempts'] ), self::n( $x['paid'] ), self::n( $x['failed'] ), self::pc( VLW_Stats::pct( $x['paid'], $x['attempts'] ) ), self::m( $x['revenue'] ) );
		}
		VL_Admin::panel( __( 'Payment methods', 'visitorlens' ), VL_Admin::table( array( __( 'Method', 'visitorlens' ), __( 'Attempts', 'visitorlens' ), __( 'Paid', 'visitorlens' ), __( 'Failed', 'visitorlens' ), __( 'Success', 'visitorlens' ), __( 'Revenue', 'visitorlens' ) ), $rows, array( 1, 2, 3, 4, 5 ) ), 'wide', esc_html__( 'Only the gateway ID is recorded – no card or account data', 'visitorlens' ) );
		echo '</div>';
	}

	private static function tab_coupons( $r, $f ) {
		$d    = VLW_Stats::coupons( $r, $f );
		$tot  = array( 'applied' => 0, 'failed' => 0, 'orders' => 0, 'discount' => 0.0 );
		$rows = array();
		foreach ( $d['rows'] as $x ) {
			foreach ( $tot as $k => $v ) {
				$tot[ $k ] += (float) $x[ $k ];
			}
			$rows[] = array( '<b>' . esc_html( $x['coupon'] ) . '</b>', self::n( $x['applied'] ), self::n( $x['failed'] ), self::n( $x['removed'] ), self::n( $x['orders'] ), self::m( $x['discount'] ), self::pc( VLW_Stats::pct( $x['failed'], $x['applied'] + $x['failed'] ) ) );
		}
		echo '<div class="vl-kpis">';
		echo VL_Admin::kpi( __( 'Coupons entered', 'visitorlens' ), number_format_i18n( $tot['applied'] + $tot['failed'] ), __( 'Applied + failed attempts', 'visitorlens' ), 'blue' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Applied', 'visitorlens' ), number_format_i18n( $tot['applied'] ), '', 'green' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Failed', 'visitorlens' ), number_format_i18n( $tot['failed'] ), '', $tot['failed'] ? 'red' : '' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Orders with a coupon', 'visitorlens' ), number_format_i18n( $tot['orders'] ) ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Discount given', 'visitorlens' ), VLW_Stats::money( $tot['discount'] ), '', 'amber' ); // phpcs:ignore
		echo '</div><div class="vl-grid">';
		VL_Admin::panel( __( 'Coupon performance', 'visitorlens' ), VL_Admin::table( array( __( 'Coupon', 'visitorlens' ), __( 'Applied', 'visitorlens' ), __( 'Failed', 'visitorlens' ), __( 'Removed', 'visitorlens' ), __( 'Orders', 'visitorlens' ), __( 'Discount', 'visitorlens' ), __( 'Failure rate', 'visitorlens' ) ), $rows, array( 1, 2, 3, 4, 5, 6 ) ), 'wide' );
		$why = array();
		foreach ( $d['reasons'] as $x ) {
			$why[] = array( esc_html( VLW_Stats::coupon_error( $x['label'] ) ), self::n( $x['c'] ) );
		}
		VL_Admin::panel( __( 'Why coupons fail', 'visitorlens' ), VL_Admin::table( array( __( 'Reason', 'visitorlens' ), __( 'Times', 'visitorlens' ) ), $why, array( 1 ) ) );
		echo '</div>';
	}

	private static function tab_revenue( $r, $f ) {
		$o      = VLW_Stats::overview( $r, $f );
		$ser    = VLW_Stats::series( $r, $f );
		$labels = array_keys( $ser );
		echo '<div class="vl-kpis">';
		echo VL_Admin::kpi( __( 'Gross revenue', 'visitorlens' ), VLW_Stats::money( $o['revenue'] ), '', 'green' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Refunds', 'visitorlens' ), VLW_Stats::money( $o['refunded'] ), '', $o['refunded'] ? 'amber' : '' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Net revenue', 'visitorlens' ), VLW_Stats::money( $o['net'] ), '', 'green' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Orders', 'visitorlens' ), number_format_i18n( $o['orders'] ), '', 'blue' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Average order value', 'visitorlens' ), VLW_Stats::money( $o['aov'] ) ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Conversion rate', 'visitorlens' ), number_format_i18n( $o['conversion'], 2 ) . '%', '', 'blue' ); // phpcs:ignore
		echo '</div><div class="vl-grid">';
		VL_Admin::panel( __( 'Revenue over time', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'bar', 'labels' => self::short_labels( $labels, $r ), 'data' => array_map( function ( $v ) {
			return round( $v, 2 );
		}, array_column( $ser, 'revenue' ) ), 'name' => __( 'Revenue', 'visitorlens' ), 'height' => 240 ) ), 'wide' );
		$rows = array();
		foreach ( VLW_Stats::by_payment( $r, $f ) as $x ) {
			$rows[] = array( '<code>' . esc_html( $x['m'] ) . '</code>', self::n( $x['orders'] ), self::m( $x['revenue'] ) );
		}
		VL_Admin::panel( __( 'By payment method', 'visitorlens' ), VL_Admin::table( array( __( 'Method', 'visitorlens' ), __( 'Orders', 'visitorlens' ), __( 'Revenue', 'visitorlens' ) ), $rows, array( 1, 2 ) ) );
		$paged = max( 1, (int) self::g( 'paged', 1 ) );
		$d     = VLW_Stats::orders_list( $r, $f, self::PER, ( $paged - 1 ) * self::PER );
		$rows  = array();
		foreach ( $d['rows'] as $x ) {
			$rows[] = array( self::order_link( $x['order_id'] ), esc_html( substr( $x['ts'], 0, 16 ) ), self::who( $x['visitor_id'], (int) $x['user_id'] ), self::m( $x['total'] ), self::n( $x['qty'] ), '<code>' . esc_html( $x['payment_method'] ) . '</code>', $x['coupons'] ? self::badge( $x['coupons'], 'green' ) : '', $x['is_repeat'] ? self::badge( __( 'Repeat', 'visitorlens' ), 'blue' ) : self::badge( __( 'New', 'visitorlens' ) ), self::flag( $x['cc'] ), esc_html( $x['src'] ) );
		}
		VL_Admin::panel( __( 'Orders', 'visitorlens' ), VL_Admin::table( array( __( 'Order', 'visitorlens' ), __( 'Date', 'visitorlens' ), __( 'Customer', 'visitorlens' ), __( 'Total', 'visitorlens' ), __( 'Items', 'visitorlens' ), __( 'Payment', 'visitorlens' ), __( 'Coupon', 'visitorlens' ), __( 'Type', 'visitorlens' ), __( 'Country', 'visitorlens' ), __( 'Source', 'visitorlens' ) ), $rows, array( 3, 4 ) ) . self::pager( 'revenue', $d['total'], $paged ), 'wide' );
		echo '</div>';
	}

	private static function tab_activity( $r, $f ) {
		$paged = max( 1, (int) self::g( 'paged', 1 ) );
		$d     = VLW_Stats::activity( $r, $f, 30, ( $paged - 1 ) * 30 );
		$types = VLW_Stats::types();
		$rows  = array();
		foreach ( $d['rows'] as $e ) {
			$t = isset( $types[ $e['type'] ] ) ? $types[ $e['type'] ] : array( $e['type'], 'gray' );
			$detail = array();
			if ( $e['product_id'] ) {
				$detail[] = self::product_link( (int) $e['product_id'] ) . ( (int) $e['qty'] > 1 ? ' ×' . (int) $e['qty'] : '' );
			}
			if ( $e['coupon'] ) {
				$detail[] = '<code>' . esc_html( $e['coupon'] ) . '</code>';
			}
			if ( $e['label'] ) {
				$detail[] = '<small>' . esc_html( 'coupon_failed' === $e['type'] ? VLW_Stats::coupon_error( $e['label'] ) : $e['label'] ) . '</small>';
			}
			if ( $e['order_id'] ) {
				$detail[] = self::order_link( (int) $e['order_id'] );
			}
			$rows[] = array( esc_html( substr( $e['ts'], 5, 14 ) ), self::badge( $t[0], $t[1] ), implode( ' · ', $detail ), (float) $e['value'] > 0 ? self::m( $e['value'] ) : '', self::who( $e['visitor_id'], (int) $e['user_id'] ), self::flag( $e['cc'] ) );
		}
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Commerce activity', 'visitorlens' ), VL_Admin::table( array( __( 'Time', 'visitorlens' ), __( 'Event', 'visitorlens' ), __( 'Details', 'visitorlens' ), __( 'Value', 'visitorlens' ), __( 'Visitor / customer', 'visitorlens' ), __( 'Country', 'visitorlens' ) ), $rows, array( 3 ) ) . self::pager( 'activity', $d['total'], $paged ), 'wide', esc_html__( 'Use the “Event type” filter to narrow this list', 'visitorlens' ) );
		echo '</div>';
	}

	/* ------------------------------------------------------------------ */
	/* Journey                                                             */
	/* ------------------------------------------------------------------ */

	private static function tab_journey( $r, $f ) {
		$in = self::g( 'cust' );
		echo '<form method="get" class="vl-bar vl-filterbar"><input type="hidden" name="page" value="vl-woo"><input type="hidden" name="tab" value="journey"><span class="dashicons dashicons-admin-users"></span><input type="text" name="cust" style="min-width:320px;flex:1" value="' . esc_attr( $in ) . '" placeholder="' . esc_attr__( 'Visitor ID, WordPress user ID, e-mail or username', 'visitorlens' ) . '"><button class="button button-primary">' . esc_html__( 'Show journey', 'visitorlens' ) . '</button></form>';
		if ( '' === $in ) {
			echo '<div class="vl-alert info"><span class="dashicons dashicons-info-outline"></span><div>' . esc_html__( 'Open a visitor from the Visitors, Abandonment or Orders tabs, or paste an ID above. Guests are followed through their anonymous visitor ID; if they later log in or buy, the same journey continues under their account.', 'visitorlens' ) . '</div></div>';
			return;
		}
		$c = self::resolve_customer( $in );
		$j = VLW_Stats::journey( isset( $c['visitor'] ) ? $c['visitor'] : '', isset( $c['user'] ) ? (int) $c['user'] : 0 );
		if ( ! $j['sessions'] && ! $j['woo'] ) {
			echo '<p class="vl-empty">' . esc_html__( 'No activity found for this visitor.', 'visitorlens' ) . '</p>';
			return;
		}

		$uid = isset( $c['user'] ) ? (int) $c['user'] : 0;
		foreach ( $j['sessions'] as $s ) {
			if ( ! $uid && (int) $s['user_id'] ) {
				$uid = (int) $s['user_id'];
			}
		}
		$spent = 0.0;
		foreach ( $j['orders'] as $o ) {
			$spent += (float) $o['total'] - (float) $o['refunded'];
		}
		$first = $j['sessions'] ? $j['sessions'][0]['started'] : '';
		$last  = $j['sessions'] ? end( $j['sessions'] )['last_seen'] : '';
		$ab    = 0;
		foreach ( $j['carts'] as $k ) {
			$ab += in_array( $k['status'], array( 'abandoned', 'recovered' ), true ) ? 1 : 0;
		}
		echo '<div class="vl-kpis">';
		echo VL_Admin::kpi( __( 'Customer', 'visitorlens' ), $uid ? ( get_userdata( $uid ) ? get_userdata( $uid )->display_name : '#' . $uid ) : __( 'Guest', 'visitorlens' ), $uid ? __( 'Logged-in account', 'visitorlens' ) : __( 'Anonymous visitor ID', 'visitorlens' ), $uid ? 'green' : '' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Visits', 'visitorlens' ), number_format_i18n( count( $j['sessions'] ) ), $first ? substr( $first, 0, 10 ) . ' → ' . substr( $last, 0, 10 ) : '', 'blue' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Orders', 'visitorlens' ), number_format_i18n( count( $j['orders'] ) ), VLW_Stats::money( $spent ), 'green' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Abandoned carts', 'visitorlens' ), number_format_i18n( $ab ), '', $ab ? 'red' : '' ); // phpcs:ignore
		echo '</div>';
		if ( count( $j['vids'] ) > 1 ) {
			echo '<p class="vl-muted">' . esc_html( sprintf( /* translators: %d number */ __( 'Merged across %d browsers / devices of the same account.', 'visitorlens' ), count( $j['vids'] ) ) ) . '</p>';
		}

		if ( $j['orders'] ) {
			$rows = array();
			foreach ( $j['orders'] as $o ) {
				$rows[] = array( self::order_link( $o['order_id'] ), esc_html( substr( $o['ts'], 0, 16 ) ), self::m( $o['total'] ), self::n( $o['qty'] ), '<code>' . esc_html( $o['payment_method'] ) . '</code>', $o['coupons'] ? self::badge( $o['coupons'], 'green' ) : '', $o['is_repeat'] ? self::badge( __( 'Repeat', 'visitorlens' ), 'blue' ) : self::badge( __( 'First', 'visitorlens' ) ) );
			}
			echo '<div class="vl-grid">';
			VL_Admin::panel( __( 'Orders', 'visitorlens' ), VL_Admin::table( array( __( 'Order', 'visitorlens' ), __( 'Date', 'visitorlens' ), __( 'Total', 'visitorlens' ), __( 'Items', 'visitorlens' ), __( 'Payment', 'visitorlens' ), __( 'Coupon', 'visitorlens' ), '' ), $rows, array( 2, 3 ) ), 'wide' );
			echo '</div>';
		}

		// Group everything by session, in time order.
		$types = VLW_Stats::types();
		$by    = array();
		foreach ( $j['sessions'] as $s ) {
			$by[ (int) $s['id'] ] = array( 's' => $s, 'items' => array() );
		}
		$orphans = array();
		foreach ( $j['hits'] as $h ) {
			$by[ (int) $h['session_id'] ]['items'][] = array( 'ts' => $h['ts'], 'kind' => 'page', 'row' => $h );
		}
		foreach ( $j['events'] as $e ) {
			if ( isset( $by[ (int) $e['session_id'] ] ) ) {
				$by[ (int) $e['session_id'] ]['items'][] = array( 'ts' => $e['ts'], 'kind' => 'core', 'row' => $e );
			}
		}
		foreach ( $j['woo'] as $e ) {
			if ( isset( $by[ (int) $e['session_id'] ] ) ) {
				$by[ (int) $e['session_id'] ]['items'][] = array( 'ts' => $e['ts'], 'kind' => 'woo', 'row' => $e );
			} else {
				$orphans[] = array( 'ts' => $e['ts'], 'kind' => 'woo', 'row' => $e );
			}
		}
		if ( $orphans ) {
			$by[0] = array( 's' => null, 'items' => $orphans );
		}

		echo '<h2 class="vlw-h">' . esc_html__( 'Timeline', 'visitorlens' ) . '</h2>';
		$i = 0;
		foreach ( $by as $blk ) {
			$i++;
			usort( $blk['items'], function ( $a, $b ) {
				return strcmp( $a['ts'], $b['ts'] );
			} );
			$s = $blk['s'];
			echo '<div class="vl-panel vlw-session" style="margin-bottom:12px">';
			if ( $s ) {
				$loc = trim( $s['city'] . ( $s['city'] && $s['country'] ? ', ' : '' ) . $s['country'] );
				echo '<h3><span>' . esc_html( sprintf( /* translators: 1 number 2 date */ __( 'Visit %1$d · %2$s', 'visitorlens' ), $i, substr( $s['started'], 0, 16 ) ) ) . '</span><small>' . esc_html( VL_Stats::dur( $s['duration'] ) ) . ' · ' . ( $s['is_new_visitor'] ? esc_html__( 'new visitor', 'visitorlens' ) : esc_html__( 'returning', 'visitorlens' ) ) . '</small></h3>';
				echo '<p class="vl-muted" style="margin-top:-6px">' . self::flag( $s['country_code'] ) . ' ' . esc_html( $loc ) . ' · ' . esc_html( trim( $s['browser'] . ' / ' . $s['os'] . ' / ' . $s['device_type'] ) ) . ' · ' . esc_html( self::source_text( $s ) ) . '</p>';
			} else {
				echo '<h3><span>' . esc_html__( 'Other activity', 'visitorlens' ) . '</span></h3>';
			}
			echo '<div class="vl-path">';
			foreach ( $blk['items'] as $it ) {
				$row = $it['row'];
				$time = esc_html( substr( $it['ts'], 11, 8 ) );
				if ( 'page' === $it['kind'] ) {
					$prod = 'product' === $row['post_type'];
					$extra = array();
					if ( (int) $row['time_on_page'] ) {
						$extra[] = VL_Stats::dur( $row['time_on_page'] );
					}
					if ( (int) $row['scroll_depth'] ) {
						$extra[] = (int) $row['scroll_depth'] . '% ' . __( 'scrolled', 'visitorlens' );
					}
					echo '<div class="step"><small>' . $time . '</small> ' . ( $prod ? self::badge( __( 'Product', 'visitorlens' ), 'blue' ) . ' ' : '' ) . '<b>' . esc_html( wp_trim_words( $row['title'] ? $row['title'] : $row['path'], 12, '…' ) ) . '</b> <small>' . esc_html( $row['path'] ) . ( $extra ? ' · ' . esc_html( implode( ' · ', $extra ) ) : '' ) . '</small></div>'; // phpcs:ignore
				} elseif ( 'core' === $it['kind'] ) {
					echo '<div class="step ev"><small>' . $time . '</small> ' . esc_html( $row['type'] . ': ' . $row['name'] ) . '</div>'; // phpcs:ignore
				} else {
					$t = isset( $types[ $row['type'] ] ) ? $types[ $row['type'] ] : array( $row['type'], 'gray' );
					$d = array();
					if ( $row['product_id'] ) {
						$d[] = self::product_link( (int) $row['product_id'] ) . ( (int) $row['qty'] > 1 ? ' ×' . (int) $row['qty'] : '' );
					}
					if ( $row['coupon'] ) {
						$d[] = '<code>' . esc_html( $row['coupon'] ) . '</code>';
					}
					if ( $row['label'] && ! in_array( $row['type'], array( 'cart_abandoned', 'checkout_abandoned' ), true ) ) {
						$d[] = esc_html( 'coupon_failed' === $row['type'] ? VLW_Stats::coupon_error( $row['label'] ) : $row['label'] );
					}
					if ( $row['order_id'] ) {
						$d[] = self::order_link( (int) $row['order_id'] );
					}
					if ( (float) $row['value'] > 0 ) {
						$d[] = '<b>' . self::m( $row['value'] ) . '</b>';
					}
					echo '<div class="step ev"><small>' . $time . '</small> ' . self::badge( $t[0], $t[1] ) . ' ' . implode( ' · ', $d ) . '</div>'; // phpcs:ignore
				}
			}
			echo '</div></div>';
		}
	}

	private static function source_text( $s ) {
		if ( 'search' === $s['referrer_type'] ) {
			return ( $s['search_engine'] ? $s['search_engine'] : __( 'Search', 'visitorlens' ) ) . ( $s['search_keyword'] ? ' “' . $s['search_keyword'] . '”' : '' );
		}
		if ( 'campaign' === $s['referrer_type'] ) {
			return trim( $s['utm_source'] . ' / ' . $s['utm_medium'] . ' / ' . $s['utm_campaign'], ' /' );
		}
		return $s['referrer_domain'] ? $s['referrer_domain'] : ucfirst( $s['referrer_type'] );
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	private static function tab_settings( $r, $f ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			echo '<p class="vl-empty">' . esc_html__( 'Only administrators can change these settings.', 'visitorlens' ) . '</p>';
			return;
		}
		$s = VLW_Settings::all();
		echo '<div class="vl-settings"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'vlw_save_settings' );
		echo '<input type="hidden" name="action" value="vlw_save_settings"><h2>' . esc_html__( 'WooCommerce tracking', 'visitorlens' ) . '</h2><table class="form-table">';
		$chk = function ( $k, $label, $desc ) use ( $s ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td><label><input type="checkbox" name="vlw[' . esc_attr( $k ) . ']" value="1"' . checked( ! empty( $s[ $k ] ), true, false ) . '> ' . esc_html( $desc ) . '</label></td></tr>';
		};
		$chk( 'enabled', __( 'Enable WooCommerce tracking', 'visitorlens' ), __( 'Cart, checkout, coupon and order events. Requires the main VisitorLens tracking to be on.', 'visitorlens' ) );
		$chk( 'link_users', __( 'Link logged-in customers', 'visitorlens' ), __( 'Store the WordPress user ID so a customer’s journey is joined across devices. Turn off to keep every visitor anonymous.', 'visitorlens' ) );
		$chk( 'track_search', __( 'Product search keywords', 'visitorlens' ), __( 'Record what visitors search for in the shop', 'visitorlens' ) );
		$chk( 'track_coupons', __( 'Coupon attempts', 'visitorlens' ), __( 'Record applied, removed and failed coupon codes', 'visitorlens' ) );
		echo '<tr><th>' . esc_html__( 'Cart abandoned after (minutes)', 'visitorlens' ) . '</th><td><input type="number" min="15" max="1440" class="small-text" name="vlw[abandon_minutes]" value="' . esc_attr( $s['abandon_minutes'] ) . '"><p class="description">' . esc_html__( 'A cart with no activity for this long, and no order, counts as abandoned (checked every 15 minutes).', 'visitorlens' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Keep detailed data (days)', 'visitorlens' ) . '</th><td><input type="number" min="0" class="small-text" name="vlw[retention_days]" value="' . esc_attr( $s['retention_days'] ) . '"><p class="description">' . esc_html__( '0 = forever. After this period events and carts are deleted and orders are unlinked from visitor IDs (order totals are kept for reporting).', 'visitorlens' ) . '</p></td></tr>';
		echo '</table>';
		submit_button();
		echo '</form>';

		echo '<h2>' . esc_html__( 'Privacy', 'visitorlens' ) . '</h2><ul style="list-style:disc;margin-left:20px">';
		foreach ( array(
			__( 'Never collected: passwords, card numbers, CVV, bank details, billing / shipping addresses, names or e-mail addresses.', 'visitorlens' ),
			__( 'Stored: visitor / session / user IDs, product IDs, amounts, coupon codes, payment gateway ID, WooCommerce error codes, search keywords.', 'visitorlens' ),
			__( 'Existing VisitorLens exclusions apply: bots, Do-Not-Track, ignored IPs and roles, cookieless mode.', 'visitorlens' ),
			__( 'Consent: use the vl_woo_track_allowed filter to connect a consent-management plugin.', 'visitorlens' ),
			__( 'Erasure: WordPress “Erase personal data” also removes the person’s WooCommerce analytics and unlinks their orders.', 'visitorlens' ),
		) as $li ) {
			echo '<li>' . esc_html( $li ) . '</li>';
		}
		echo '</ul>';

		$c = VLW_Stats::row_counts();
		echo '<h2>' . esc_html__( 'Data', 'visitorlens' ) . '</h2><p class="description">' . esc_html( sprintf( /* translators: 1-4 numbers */ __( 'Stored: %1$s events, %2$s carts, %3$s orders, %4$s order lines.', 'visitorlens' ), number_format_i18n( $c['events'] ), number_format_i18n( $c['carts'] ), number_format_i18n( $c['orders'] ), number_format_i18n( $c['items'] ) ) ) . '</p>';
		echo '<p><a class="button button-link-delete" data-vl-confirm="' . esc_attr__( 'Delete ALL WooCommerce analytics data permanently?', 'visitorlens' ) . '" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=vlw_purge' ), 'vlw_purge' ) ) . '">' . esc_html__( 'Delete WooCommerce analytics data', 'visitorlens' ) . '</a></p>';
		echo '<p class="vl-muted">' . esc_html__( 'Existing store orders are not back-filled: data is recorded from the moment the module is active.', 'visitorlens' ) . '</p>';
		echo '</div>';
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'visitorlens' ) );
		}
		check_admin_referer( 'vlw_save_settings' );
		$in = isset( $_POST['vlw'] ) && is_array( $_POST['vlw'] ) ? wp_unslash( $_POST['vlw'] ) : array(); // phpcs:ignore
		update_option( VLW_Settings::OPTION, VLW_Settings::sanitize( $in ) );
		wp_safe_redirect( add_query_arg( array( 'page' => 'vl-woo', 'tab' => 'settings', 'vl_notice' => 'saved' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_purge() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'visitorlens' ) );
		}
		check_admin_referer( 'vlw_purge' );
		VLW_DB::truncate();
		wp_safe_redirect( add_query_arg( array( 'page' => 'vl-woo', 'tab' => 'settings', 'vl_notice' => 'purged' ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
