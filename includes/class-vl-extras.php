<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dashboard widget, post list column, post metabox, admin bar, shortcodes, realtime REST.
 */
class VL_Extras {

	public static function cap() {
		return VL_Settings::get( 'view_cap', 'manage_options' );
	}

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 90 );
		add_shortcode( 'vl_views', array( __CLASS__, 'sc_views' ) );
		add_shortcode( 'vl_online', array( __CLASS__, 'sc_online' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy' ) );

		if ( is_admin() ) {
			add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_widget' ) );
			add_action( 'admin_init', array( __CLASS__, 'post_columns' ) );
			add_action( 'add_meta_boxes', array( __CLASS__, 'metabox' ) );
		}
	}

	/* ---------------- REST: realtime ---------------- */

	public static function routes() {
		register_rest_route(
			'visitorlens/v1',
			'/realtime',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_realtime' ),
				'permission_callback' => function () {
					return current_user_can( VL_Extras::cap() );
				},
			)
		);
	}

	public static function rest_realtime() {
		$now    = VL_Stats::now_ts();
		$online = array();
		foreach ( VL_Stats::online() as $row ) {
			$online[] = array(
				'id'      => (int) $row['id'],
				'ip'      => $row['ip'],
				'tag'     => $row['ip_tag'],
				'flag'    => VL_Geo::flag( $row['country_code'] ),
				'cc'      => $row['country_code'],
				'country' => $row['country'],
				'city'    => $row['city'],
				'lat'     => null === $row['lat'] ? null : (float) $row['lat'],
				'lon'     => null === $row['lon'] ? null : (float) $row['lon'],
				'browser' => $row['browser'],
				'os'      => $row['os'],
				'device'  => $row['device_type'],
				'page'    => $row['path'],
				'title'   => $row['title'],
				'source'  => $row['referrer_domain'] ? $row['referrer_domain'] : __( 'Direct', 'visitorlens' ),
				'type'    => $row['referrer_type'],
				'pv'      => (int) $row['pageviews'],
				'ago'     => max( 0, $now - strtotime( $row['last_seen'] ) ),
				'since'   => max( 0, $now - strtotime( $row['started'] ) ),
				'url'     => admin_url( 'admin.php?page=vl-visitors&vl_session=' . (int) $row['id'] ),
			);
		}
		$hits = array();
		foreach ( VL_Stats::live_hits( 25 ) as $row ) {
			$hits[] = array(
				'ago'    => max( 0, $now - strtotime( $row['ts'] ) ),
				'path'   => $row['path'],
				'title'  => $row['title'],
				'flag'   => VL_Geo::flag( $row['country_code'] ),
				'city'   => $row['city'],
				'source' => $row['referrer_domain'] ? $row['referrer_domain'] : __( 'Direct', 'visitorlens' ),
			);
		}
		return rest_ensure_response(
			array(
				'count'   => VL_Stats::online_count(),
				'online'  => $online,
				'hits'    => $hits,
				'minutes' => VL_Stats::live_minutes( 30 ),
			)
		);
	}

	/* ---------------- Dashboard widget ---------------- */

	public static function dashboard_widget() {
		if ( ! VL_Settings::get( 'dash_widget' ) || ! current_user_can( self::cap() ) ) {
			return;
		}
		wp_add_dashboard_widget( 'vl_dashboard', __( 'VisitorLens – Visitors', 'visitorlens' ), array( __CLASS__, 'render_widget' ) );
	}

	public static function render_widget() {
		$today = VL_Stats::range( 'today' );
		$week  = VL_Stats::range( '7d' );
		$t     = VL_Stats::summary( $today, array() );
		$w     = VL_Stats::summary( $week, array() );
		$ts    = VL_Stats::timeseries( $week, array() );
		$top   = VL_Stats::pages( $today, array(), array( 'limit' => 5 ) );

		$vals = array_column( $ts, 'visitors' );
		$max  = max( 1, max( $vals ? $vals : array( 1 ) ) );
		$pts  = array();
		$n    = max( 1, count( $vals ) - 1 );
		foreach ( array_values( $vals ) as $i => $v ) {
			$pts[] = round( $i / $n * 300, 1 ) . ',' . round( 50 - ( $v / $max * 46 ), 1 );
		}

		echo '<div class="vl-widget">';
		echo '<div class="vl-w-kpis">';
		printf( '<div><b>%d</b><span>%s</span></div>', (int) VL_Stats::online_count(), esc_html__( 'Online now', 'visitorlens' ) );
		printf( '<div><b>%s</b><span>%s</span></div>', esc_html( number_format_i18n( $t['visitors'] ) ), esc_html__( 'Visitors today', 'visitorlens' ) );
		printf( '<div><b>%s</b><span>%s</span></div>', esc_html( number_format_i18n( $t['pageviews'] ) ), esc_html__( 'Views today', 'visitorlens' ) );
		printf( '<div><b>%s</b><span>%s</span></div>', esc_html( number_format_i18n( $w['visitors'] ) ), esc_html__( 'Visitors 7d', 'visitorlens' ) );
		echo '</div>';
		echo '<svg viewBox="0 0 300 54" preserveAspectRatio="none" style="width:100%;height:54px;margin:8px 0"><polyline fill="none" stroke="#2271b1" stroke-width="2" points="' . esc_attr( implode( ' ', $pts ) ) . '"/></svg>';
		if ( $top['rows'] ) {
			echo '<table class="widefat striped"><tbody>';
			foreach ( $top['rows'] as $row ) {
				printf(
					'<tr><td>%s</td><td style="text-align:right;width:50px">%d</td></tr>',
					esc_html( wp_trim_words( $row['title'] ? $row['title'] : $row['path'], 8, '…' ) ),
					(int) $row['views']
				);
			}
			echo '</tbody></table>';
		}
		printf( '<p style="margin-bottom:0"><a href="%s">%s</a> · <a href="%s">%s</a></p>', esc_url( admin_url( 'admin.php?page=visitorlens' ) ), esc_html__( 'Full statistics', 'visitorlens' ), esc_url( admin_url( 'admin.php?page=vl-realtime' ) ), esc_html__( 'Real-time', 'visitorlens' ) );
		echo '<style>.vl-w-kpis{display:flex;gap:8px}.vl-w-kpis div{flex:1;background:#f6f7f7;border-radius:4px;padding:8px;text-align:center}.vl-w-kpis b{display:block;font-size:20px}.vl-w-kpis span{font-size:11px;color:#646970}</style>';
		echo '</div>';
	}

	/* ---------------- Posts list column ---------------- */

	public static function post_columns() {
		if ( ! current_user_can( self::cap() ) ) {
			return;
		}
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		foreach ( $types as $pt ) {
			add_filter( "manage_{$pt}_posts_columns", array( __CLASS__, 'add_column' ) );
			add_action( "manage_{$pt}_posts_custom_column", array( __CLASS__, 'render_column' ), 10, 2 );
		}
	}

	public static function add_column( $cols ) {
		$cols['vl_views'] = __( 'Views', 'visitorlens' );
		return $cols;
	}

	public static function render_column( $col, $post_id ) {
		static $cache = null;
		if ( 'vl_views' !== $col ) {
			return;
		}
		if ( null === $cache ) {
			global $wp_query;
			$ids   = ( $wp_query && ! empty( $wp_query->posts ) ) ? wp_list_pluck( $wp_query->posts, 'ID' ) : array();
			$cache = VL_Stats::views_for_posts( $ids );
		}
		if ( isset( $cache[ $post_id ] ) ) {
			$url = admin_url( 'admin.php?page=vl-pages&vl_range=all&vl_path=' . rawurlencode( VL_Stats::path_for_post( $post_id ) ) );
			printf( '<a href="%s"><b>%s</b></a> <span style="color:#8c8f94">(%s)</span>', esc_url( $url ), esc_html( number_format_i18n( $cache[ $post_id ]['views'] ) ), esc_html( number_format_i18n( $cache[ $post_id ]['visitors'] ) ) );
		} else {
			echo '<span style="color:#8c8f94">0</span>';
		}
	}

	/* ---------------- Post metabox ---------------- */

	public static function metabox() {
		if ( ! current_user_can( self::cap() ) ) {
			return;
		}
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		foreach ( $types as $pt ) {
			add_meta_box( 'vl_post_stats', __( 'VisitorLens – last 30 days', 'visitorlens' ), array( __CLASS__, 'render_metabox' ), $pt, 'side', 'default' );
		}
	}

	public static function render_metabox( $post ) {
		if ( 'publish' !== $post->post_status ) {
			echo '<p>' . esc_html__( 'Statistics appear once the post is published.', 'visitorlens' ) . '</p>';
			return;
		}
		$s = VL_Stats::post_stats( $post->ID, 30 );
		echo '<table class="widefat striped"><tbody>';
		$rows = array(
			__( 'Views', 'visitorlens' )         => number_format_i18n( $s['views'] ),
			__( 'Unique visitors', 'visitorlens' ) => number_format_i18n( $s['visitors'] ),
			__( 'Avg. time on page', 'visitorlens' ) => VL_Stats::dur( $s['avg_time'] ),
			__( 'Avg. scroll depth', 'visitorlens' ) => round( $s['avg_scroll'] ) . '%',
			__( 'All-time views', 'visitorlens' ) => number_format_i18n( $s['total'] ),
		);
		foreach ( $rows as $k => $v ) {
			printf( '<tr><td>%s</td><td style="text-align:right"><b>%s</b></td></tr>', esc_html( $k ), esc_html( $v ) );
		}
		echo '</tbody></table>';
		printf( '<p><a class="button" href="%s">%s</a></p>', esc_url( admin_url( 'admin.php?page=vl-pages&vl_range=30d&vl_path=' . rawurlencode( VL_Stats::path_for_post( $post->ID ) ) ) ), esc_html__( 'Open deep analytics', 'visitorlens' ) );
	}

	/* ---------------- Admin bar ---------------- */

	public static function admin_bar( $bar ) {
		if ( ! VL_Settings::get( 'admin_bar' ) || ! is_user_logged_in() || ! current_user_can( self::cap() ) ) {
			return;
		}
		$t = VL_Stats::summary( VL_Stats::range( 'today' ), array() );
		$bar->add_node(
			array(
				'id'    => 'vl-bar',
				'title' => sprintf( '<span style="color:#46b450">●</span> %s',
					esc_html( sprintf( /* translators: 1 online, 2 today visitors */ __( '%1$d online · %2$s today', 'visitorlens' ), VL_Stats::online_count(), number_format_i18n( $t['visitors'] ) ) ) ),
				'href'  => admin_url( 'admin.php?page=vl-realtime' ),
			)
		);
		$bar->add_node( array( 'parent' => 'vl-bar', 'id' => 'vl-bar-over', 'title' => __( 'Overview', 'visitorlens' ), 'href' => admin_url( 'admin.php?page=visitorlens' ) ) );
		if ( ! is_admin() && is_singular() ) {
			$bar->add_node( array( 'parent' => 'vl-bar', 'id' => 'vl-bar-page', 'title' => __( 'Analytics for this page', 'visitorlens' ), 'href' => admin_url( 'admin.php?page=vl-pages&vl_range=30d&vl_path=' . rawurlencode( VL_Stats::path_for_post( get_queried_object_id() ) ) ) ) );
		}
	}

	/* ---------------- Shortcodes ---------------- */

	public static function sc_views( $atts ) {
		$a  = shortcode_atts( array( 'post_id' => 0, 'label' => '' ), $atts );
		$id = $a['post_id'] ? (int) $a['post_id'] : (int) get_the_ID();
		if ( ! $id ) {
			return '';
		}
		$rows = VL_Stats::views_for_posts( array( $id ) );
		$n    = isset( $rows[ $id ] ) ? (int) $rows[ $id ]['views'] : 0;
		return '<span class="vl-views">' . esc_html( ( $a['label'] ? $a['label'] . ' ' : '' ) . number_format_i18n( $n ) ) . '</span>';
	}

	public static function sc_online() {
		return '<span class="vl-online">' . esc_html( number_format_i18n( VL_Stats::online_count() ) ) . '</span>';
	}

	/* ---------------- Privacy ---------------- */

	public static function privacy_policy() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				'VisitorLens',
				wp_kses_post( '<p>' . __( 'This site uses VisitorLens, a self-hosted analytics tool. It stores visited pages, referrer, browser, device and an approximate location derived from the IP address (looked up through a third-party GeoIP API). A first-party cookie named vl_vid identifies returning browsers unless cookieless mode is enabled. Data is stored only on this website’s own database.', 'visitorlens' ) . '</p>' )
			);
		}
	}
}
