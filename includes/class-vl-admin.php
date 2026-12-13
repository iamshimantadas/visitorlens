<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screens: menus, reports, settings, form handlers.
 */
class VL_Admin {

	/** @var array */
	public static $r = array();
	/** @var array */
	public static $f = array();

	public static function init() {
		VL_Admin_Security::init();
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( array( 'save_segment', 'delete_segment', 'export_csv', 'save_tag', 'delete_tag', 'purge' ) as $a ) {
			add_action( 'admin_post_vl_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( VL_FILE ), function ( $l ) {
			array_unshift( $l, '<a href="' . esc_url( admin_url( 'admin.php?page=vl-settings' ) ) . '">' . esc_html__( 'Settings', 'visitorlens' ) . '</a>' );
			return $l;
		} );
	}

	public static function register_settings() {
		register_setting( 'vl_settings', VL_Settings::OPTION, array( 'sanitize_callback' => array( 'VL_Settings', 'sanitize' ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Menu / assets                                                       */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		$cap = VL_Extras::cap();
		add_menu_page( 'VisitorLens', 'VisitorLens', $cap, 'visitorlens', array( __CLASS__, 'page_overview' ), 'dashicons-chart-area', 58 );
		foreach ( self::nav_items() as $slug => $n ) {
			add_submenu_page( 'visitorlens', $n[0] . ' – VisitorLens', $n[0], $cap, $slug, $n[2] );
		}
		add_submenu_page( 'visitorlens', __( 'Settings', 'visitorlens' ) . ' – VisitorLens', __( 'Settings', 'visitorlens' ), 'manage_options', 'vl-settings', array( __CLASS__, 'page_settings' ) );
	}

	/** slug => [label, dashicon, callback] */
	public static function nav_items() {
		$items = array(
			'visitorlens' => array( __( 'Overview', 'visitorlens' ), 'chart-area', array( __CLASS__, 'page_overview' ) ),
			'vl-realtime' => array( __( 'Real-time', 'visitorlens' ), 'clock', array( __CLASS__, 'page_realtime' ) ),
			'vl-pages'    => array( __( 'Pages & Posts', 'visitorlens' ), 'admin-page', array( __CLASS__, 'page_pages' ) ),
			'vl-sources'  => array( __( 'Traffic Sources', 'visitorlens' ), 'randomize', array( __CLASS__, 'page_sources' ) ),
			'vl-audience' => array( __( 'Audience', 'visitorlens' ), 'groups', array( __CLASS__, 'page_audience' ) ),
			'vl-visitors' => array( __( 'Visitors Log', 'visitorlens' ), 'list-view', array( __CLASS__, 'page_visitors' ) ),
			'vl-events'   => array( __( 'Events', 'visitorlens' ), 'download', array( __CLASS__, 'page_events' ) ),
			'vl-map'      => array( __( 'Map', 'visitorlens' ), 'location-alt', array( __CLASS__, 'page_map' ) ),
			'vl-security' => array( __( 'Security', 'visitorlens' ), 'shield', array( 'VL_Admin_Security', 'page' ) ),
			'vl-export'   => array( __( 'Export', 'visitorlens' ), 'media-spreadsheet', array( 'VL_Admin_Security', 'page_export' ) ),
		);
		return apply_filters( 'vl_nav_items', $items );
	}

	public static function assets( $hook ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore
		if ( 'visitorlens' !== $page && 0 !== strpos( $page, 'vl-' ) ) {
			return;
		}
		wp_enqueue_style( 'vl-admin', VL_URL . 'assets/css/admin.css', array(), VL_VERSION );
		$deps = array();
		if ( VL_Settings::get( 'leaflet' ) && in_array( $page, array( 'vl-map', 'vl-realtime' ), true ) ) {
			if ( file_exists( VL_DIR . 'assets/vendor/leaflet/leaflet.js' ) ) {
				wp_enqueue_style( 'vl-leaflet', VL_URL . 'assets/vendor/leaflet/leaflet.css', array(), '1.9.4' );
				wp_enqueue_script( 'vl-leaflet', VL_URL . 'assets/vendor/leaflet/leaflet.js', array(), '1.9.4', true );
			} else {
				wp_enqueue_style( 'vl-leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css', array(), null ); // phpcs:ignore
				wp_enqueue_script( 'vl-leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js', array(), null, true ); // phpcs:ignore
			}
			$deps[] = 'vl-leaflet';
		}
		wp_enqueue_script( 'vl-admin', VL_URL . 'assets/js/admin.js', $deps, VL_VERSION, true );
		wp_localize_script(
			'vl-admin',
			'VL_ADMIN',
			array(
				'rest'  => rest_url( 'visitorlens/v1/realtime' ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'i18n'  => array(
					'nodata' => __( 'No data', 'visitorlens' ),
					'other'  => __( 'Other', 'visitorlens' ),
					'visits' => __( 'visits', 'visitorlens' ),
					'views'  => __( 'Pageviews', 'visitorlens' ),
					'nobody' => __( 'Nobody is online right now.', 'visitorlens' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Context, URLs                                                       */
	/* ------------------------------------------------------------------ */

	public static function guard( $cap = null ) {
		if ( ! current_user_can( $cap ? $cap : VL_Extras::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'visitorlens' ) );
		}
	}

	public static function req( $key, $default = '' ) {
		return isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : $default; // phpcs:ignore
	}

	public static function ctx() {
		$key = self::req( 'vl_range', '7d' );
		if ( ! in_array( $key, array( 'today', 'yesterday', '7d', '30d', '90d', 'month', 'lastmonth', 'year', 'all', 'custom' ), true ) ) {
			$key = '7d';
		}
		self::$r = VL_Stats::range( $key, self::req( 'vl_from' ), self::req( 'vl_to' ) );

		$f = array();
		$seg_id = self::req( 'vl_segment' );
		if ( $seg_id ) {
			$segs = self::segments();
			if ( isset( $segs[ $seg_id ] ) ) {
				$f = $segs[ $seg_id ]['filters'];
			}
		} elseif ( isset( $_GET['vlf'] ) && is_array( $_GET['vlf'] ) ) { // phpcs:ignore
			$f = wp_unslash( $_GET['vlf'] ); // phpcs:ignore
		}
		self::$f = VL_Stats::clean_filters( $f );
	}

	public static function segments() {
		$s = get_user_meta( get_current_user_id(), 'vl_segments', true );
		return is_array( $s ) ? $s : array();
	}

	public static function url( $page, $extra = array(), $filters = null ) {
		$a = array( 'page' => $page );
		if ( '7d' !== self::$r['key'] ) {
			$a['vl_range'] = self::$r['key'];
			if ( 'custom' === self::$r['key'] ) {
				$a['vl_from'] = substr( self::$r['from'], 0, 10 );
				$a['vl_to']   = substr( self::$r['to'], 0, 10 );
			}
		}
		$f = null === $filters ? self::$f : $filters;
		if ( $f ) {
			$a['vlf'] = $f;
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

	public static function drill( $page, $key, $val, $extra = array() ) {
		return self::url( $page, $extra, array_merge( self::$f, array( $key => $val ) ) );
	}

	public static function type_label( $t ) {
		$m = array(
			'direct'   => __( 'Direct', 'visitorlens' ),
			'search'   => __( 'Search engines', 'visitorlens' ),
			'social'   => __( 'Social networks', 'visitorlens' ),
			'referral' => __( 'Other websites', 'visitorlens' ),
			'campaign' => __( 'Campaigns', 'visitorlens' ),
		);
		return isset( $m[ $t ] ) ? $m[ $t ] : $t;
	}

	/* ------------------------------------------------------------------ */
	/* UI building blocks                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Page header: hero, navigation, notices and (optionally) the range / filter bar.
	 *
	 * @param string      $title   Screen title.
	 * @param string[]    $keep    Extra query args to keep in the filter form.
	 * @param bool|string $filters true = range + segmentation, 'range' = date range only, false = none.
	 */
	public static function head( $title, $keep = array(), $filters = true ) {
		self::guard();
		self::ctx();
		$page = self::req( 'page' );
		echo '<div class="wrap vl-wrap"><h1 class="screen-reader-text">' . esc_html( $title ) . '</h1>';
		echo '<div class="vl-hero"><div class="vl-brand"><span class="vl-logo"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/><path d="M8 12l2-2 2 2 2-3"/></svg></span><div><b>VisitorLens</b><small>' . esc_html( $title ) . '</small></div></div>';
		echo '<span class="vl-ver">v' . esc_html( VL_VERSION ) . '</span></div>';

		echo '<nav class="vl-nav" aria-label="VisitorLens">';
		foreach ( self::nav_items() as $slug => $n ) {
			$url = in_array( $slug, array( 'vl-security', 'vl-export' ), true ) ? self::url( $slug, array(), array() ) : self::url( $slug );
			printf( '<a class="%s" href="%s"><span class="dashicons dashicons-%s"></span><em>%s</em></a>', $slug === $page ? 'on' : '', esc_url( $url ), esc_attr( $n[1] ), esc_html( $n[0] ) );
		}
		if ( current_user_can( 'manage_options' ) ) {
			printf( '<a class="%s" href="%s"><span class="dashicons dashicons-admin-generic"></span><em>%s</em></a>', 'vl-settings' === $page ? 'on' : '', esc_url( admin_url( 'admin.php?page=vl-settings' ) ), esc_html__( 'Settings', 'visitorlens' ) );
		}
		echo '</nav>';

		self::notices();

		if ( ! $filters ) {
			return;
		}

		$presets = array(
			'today' => __( 'Today', 'visitorlens' ), 'yesterday' => __( 'Yesterday', 'visitorlens' ), '7d' => __( 'Last 7 days', 'visitorlens' ),
			'30d' => __( 'Last 30 days', 'visitorlens' ), '90d' => __( 'Last 90 days', 'visitorlens' ), 'month' => __( 'This month', 'visitorlens' ),
			'lastmonth' => __( 'Last month', 'visitorlens' ), 'year' => __( 'This year', 'visitorlens' ), 'all' => __( 'All time', 'visitorlens' ), 'custom' => __( 'Custom range…', 'visitorlens' ),
		);
		echo '<form method="get" class="vl-bar"><input type="hidden" name="page" value="' . esc_attr( $page ) . '">';
		foreach ( $keep as $k ) {
			$v = self::req( $k );
			if ( '' !== $v ) {
				echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
			}
		}
		echo '<div class="vl-bar-range"><span class="dashicons dashicons-calendar-alt"></span><select id="vl-range" name="vl_range">';
		foreach ( $presets as $k => $l ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( self::$r['key'], $k, false ), esc_html( $l ) );
		}
		echo '</select><span id="vl-custom"><input type="date" name="vl_from" value="' . esc_attr( substr( self::$r['from'], 0, 10 ) ) . '"><i>→</i><input type="date" name="vl_to" value="' . esc_attr( substr( self::$r['to'], 0, 10 ) ) . '"></span>';
		echo '<button class="button button-primary">' . esc_html__( 'Apply', 'visitorlens' ) . '</button></div>';
		echo '<span class="vl-range-label">' . esc_html( substr( self::$r['from'], 0, 10 ) . ' → ' . substr( self::$r['to'], 0, 10 ) ) . '</span>';

		if ( 'range' === $filters ) {
			echo '</form>';
			return;
		}

		$labels = VL_Stats::filter_labels();
		$n      = count( array_diff_key( self::$f, array( 'bots' => 1 ) ) );
		echo '<details class="vl-filters"' . ( $n ? ' open' : '' ) . '><summary><span class="dashicons dashicons-filter"></span>' . esc_html( sprintf( /* translators: %d active filters */ __( 'Segmentation filters (%d active)', 'visitorlens' ), $n ) ) . '</summary><div class="vl-filter-grid">';
		$selects = array(
			'bounced'       => array( '' => __( 'Any', 'visitorlens' ), '1' => __( 'Bounced only', 'visitorlens' ), '0' => __( 'Not bounced', 'visitorlens' ) ),
			'visitor_type'  => array( '' => __( 'Any', 'visitorlens' ), 'new' => __( 'New visitors', 'visitorlens' ), 'returning' => __( 'Returning visitors', 'visitorlens' ) ),
			'device'        => array( '' => __( 'Any', 'visitorlens' ), 'desktop' => 'Desktop', 'mobile' => 'Mobile', 'tablet' => 'Tablet', 'tv' => 'TV' ),
			'referrer_type' => array( '' => __( 'Any', 'visitorlens' ), 'direct' => self::type_label( 'direct' ), 'search' => self::type_label( 'search' ), 'social' => self::type_label( 'social' ), 'referral' => self::type_label( 'referral' ), 'campaign' => self::type_label( 'campaign' ) ),
		);
		foreach ( $labels as $k => $l ) {
			$val = isset( self::$f[ $k ] ) ? self::$f[ $k ] : '';
			echo '<div><label>' . esc_html( $l ) . '</label>';
			if ( isset( $selects[ $k ] ) ) {
				echo '<select name="vlf[' . esc_attr( $k ) . ']">';
				foreach ( $selects[ $k ] as $ov => $ol ) {
					printf( '<option value="%s"%s>%s</option>', esc_attr( $ov ), selected( (string) $val, (string) $ov, false ), esc_html( $ol ) );
				}
				echo '</select>';
			} else {
				echo '<input type="text" name="vlf[' . esc_attr( $k ) . ']" value="' . esc_attr( $val ) . '">';
			}
			echo '</div>';
		}
		echo '</div><div class="vl-filter-foot"><label><input type="checkbox" name="vlf[bots]" value="1"' . checked( ! empty( self::$f['bots'] ), true, false ) . '> ' . esc_html__( 'Include bots', 'visitorlens' ) . '</label>';
		echo '<button class="button">' . esc_html__( 'Apply filters', 'visitorlens' ) . '</button> <a class="button-link" href="' . esc_url( self::url( $page, array(), array() ) ) . '">' . esc_html__( 'Reset filters', 'visitorlens' ) . '</a></div></details></form>';

		// Saved segments.
		$segs = self::segments();
		if ( $segs || self::$f ) {
			echo '<div class="vl-bar vl-bar-seg">';
			if ( $segs ) {
				echo '<select id="vl-segment-load"><option value="">' . esc_html__( 'Load saved segment…', 'visitorlens' ) . '</option>';
				foreach ( $segs as $id => $s ) {
					printf( '<option value="%s">%s</option>', esc_url( self::url( $page, array( 'vl_segment' => $id ), array() ) ), esc_html( $s['name'] ) );
				}
				echo '</select>';
				$active = self::req( 'vl_segment' );
				if ( $active && isset( $segs[ $active ] ) ) {
					$del = wp_nonce_url( admin_url( 'admin-post.php?action=vl_delete_segment&id=' . rawurlencode( $active ) . '&back=' . rawurlencode( $page ) ), 'vl_del_seg' );
					echo '<a class="button-link-delete" href="' . esc_url( $del ) . '" data-vl-confirm="' . esc_attr__( 'Delete this segment?', 'visitorlens' ) . '">' . esc_html( sprintf( /* translators: segment name */ __( 'Delete “%s”', 'visitorlens' ), $segs[ $active ]['name'] ) ) . '</a>';
				}
			}
			if ( self::$f ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vl-segments">';
				wp_nonce_field( 'vl_save_seg' );
				echo '<input type="hidden" name="action" value="vl_save_segment"><input type="hidden" name="back" value="' . esc_attr( $page ) . '"><input type="hidden" name="filters" value="' . esc_attr( wp_json_encode( self::$f ) ) . '">';
				echo '<input type="text" name="name" placeholder="' . esc_attr__( 'Segment name', 'visitorlens' ) . '" required> <button class="button">' . esc_html__( 'Save filters as segment', 'visitorlens' ) . '</button></form>';
			}
			echo '</div>';
		}

		if ( self::$f ) {
			echo '<div class="vl-chips">';
			foreach ( self::$f as $k => $v ) {
				$rest = self::$f;
				unset( $rest[ $k ] );
				$lbl = 'bots' === $k ? __( 'Including bots', 'visitorlens' ) : ( isset( $labels[ $k ] ) ? $labels[ $k ] : $k ) . ': ' . $v;
				printf( '<a class="vl-chip" href="%s">%s ✕</a>', esc_url( self::url( $page, array(), $rest ) ), esc_html( $lbl ) );
			}
			echo '</div>';
		}
	}

	public static function notices() {
		$notice = self::req( 'vl_notice' );
		$msgs   = array(
			'saved'    => array( 'success', __( 'Saved.', 'visitorlens' ) ),
			'purged'   => array( 'success', __( 'All statistics were deleted.', 'visitorlens' ) ),
			'verified' => array( 'success', __( 'Crawler IP verification finished.', 'visitorlens' ) ),
			'noip'     => array( 'error', __( 'That IP address is not in the crawler list.', 'visitorlens' ) ),
		);
		if ( isset( $msgs[ $notice ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $msgs[ $notice ][0] ), esc_html( $msgs[ $notice ][1] ) );
		}
	}

	public static function foot() {
		echo '<p class="vl-foot">VisitorLens ' . esc_html( VL_VERSION ) . '</p></div>';
	}

	public static function panel( $title, $inner, $class = '', $right = '' ) {
		echo '<div class="vl-panel ' . esc_attr( $class ) . '"><h3><span>' . esc_html( $title ) . '</span>' . ( $right ? '<small>' . $right . '</small>' : '' ) . '</h3>' . $inner . '</div>'; // phpcs:ignore -- $inner is pre-escaped.
	}

	public static function chart( $cfg ) {
		return '<div class="vl-chart" data-vl="' . esc_attr( wp_json_encode( $cfg ) ) . '"></div>';
	}

	public static function kpi( $label, $value, $sub = '', $tone = '' ) {
		return '<div class="vl-kpi' . ( $tone ? ' t-' . esc_attr( $tone ) : '' ) . '"><span>' . esc_html( $label ) . '</span><b>' . esc_html( $value ) . '</b>' . ( $sub ? '<small>' . esc_html( $sub ) . '</small>' : '' ) . '</div>';
	}

	/**
	 * @param string[] $heads  Column headers.
	 * @param array[]  $rows   Rows of pre-escaped HTML cells.
	 * @param int[]    $nums   Column indexes that are numeric (right aligned).
	 */
	public static function table( $heads, $rows, $nums = array() ) {
		if ( ! $rows ) {
			return '<p class="vl-empty">' . esc_html__( 'No data for this period.', 'visitorlens' ) . '</p>';
		}
		$h = '<div class="vl-tablewrap"><table class="vl-table"><thead><tr>';
		foreach ( $heads as $i => $t ) {
			$h .= '<th' . ( in_array( $i, $nums, true ) ? ' class="n"' : '' ) . '>' . esc_html( $t ) . '</th>';
		}
		$h .= '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$h .= '<tr>';
			foreach ( $r as $i => $c ) {
				$h .= '<td' . ( in_array( $i, $nums, true ) ? ' class="n"' : '' ) . '>' . $c . '</td>';
			}
			$h .= '</tr>';
		}
		return $h . '</tbody></table></div>';
	}

	/**
	 * Ranked table with percentage bars, optional drill-down links.
	 *
	 * @param array  $rows  From VL_Stats::top().
	 * @param string $head  First column header.
	 * @param array  $o     filter (key), value_key, page, flag, total, visitors (bool).
	 */
	public static function ranked( $rows, $head, $o = array() ) {
		$o     = array_merge( array( 'filter' => '', 'value_key' => 'label', 'page' => self::req( 'page' ), 'flag' => false, 'total' => 0, 'visitors' => true, 'labelfn' => null ), $o );
		$total = $o['total'] ? $o['total'] : array_sum( array_map( 'intval', array_column( $rows, 'visits' ) ) );
		$out   = array();
		foreach ( $rows as $r ) {
			$label = $o['labelfn'] ? call_user_func( $o['labelfn'], $r['label'] ) : $r['label'];
			$txt   = ( $o['flag'] ? esc_html( VL_Geo::flag( isset( $r['cc'] ) ? $r['cc'] : '' ) ) . ' ' : '' ) . esc_html( $label );
			if ( $o['filter'] ) {
				$txt = '<a href="' . esc_url( self::drill( $o['page'], $o['filter'], $r[ $o['value_key'] ] ) ) . '">' . $txt . '</a>';
			}
			$pct = $total ? round( $r['visits'] / $total * 100, 1 ) : 0;
			$row = array( $txt, number_format_i18n( $r['visits'] ) );
			if ( $o['visitors'] ) {
				$row[] = number_format_i18n( $r['visitors'] );
			}
			$row[] = '<div class="vl-barcell"><i style="width:' . esc_attr( min( 100, $pct ) ) . '%"></i><span>' . esc_html( $pct ) . '%</span></div>';
			$out[] = $row;
		}
		$heads = array( $head, __( 'Visits', 'visitorlens' ) );
		$nums  = array( 1 );
		if ( $o['visitors'] ) {
			$heads[] = __( 'Visitors', 'visitorlens' );
			$nums[]  = 2;
		}
		$heads[] = '%';
		return self::table( $heads, $out, $nums );
	}

	public static function donut_from( $rows, $labelfn = null ) {
		$items = array();
		foreach ( $rows as $r ) {
			$items[] = array( 'label' => $labelfn ? call_user_func( $labelfn, $r['label'] ) : $r['label'], 'value' => (int) $r['visits'] );
		}
		return self::chart( array( 'type' => 'donut', 'items' => $items ) );
	}

	public static function pager( $page, $total, $per, $cur, $extra = array() ) {
		$pages = (int) ceil( $total / $per );
		if ( $pages < 2 ) {
			return '';
		}
		$h = '<div class="vl-pager tablenav-pages">';
		$h .= '<span class="displaying-num">' . esc_html( sprintf( /* translators: %s number */ _n( '%s item', '%s items', $total, 'visitorlens' ), number_format_i18n( $total ) ) ) . '</span> ';
		$win = array_unique( array_filter( array_merge( array( 1, $pages ), range( max( 1, $cur - 2 ), min( $pages, $cur + 2 ) ) ) ) );
		sort( $win );
		$prev = 0;
		foreach ( $win as $p ) {
			if ( $prev && $p - $prev > 1 ) {
				$h .= ' … ';
			}
			$h   .= $p === $cur ? ' <span class="button button-primary disabled">' . (int) $p . '</span>' : ' <a class="button" href="' . esc_url( self::url( $page, array_merge( $extra, array( 'paged' => $p ) ) ) ) . '">' . (int) $p . '</a>';
			$prev = $p;
		}
		return $h . '</div>';
	}

	public static function page_link( $path, $title = '', $extra_small = '' ) {
		$name = $title ? $title : $path;
		return '<a href="' . esc_url( self::url( 'vl-pages', array( 'vl_path' => $path ) ) ) . '"><b>' . esc_html( wp_trim_words( $name, 12, '…' ) ) . '</b></a><br><small>' . esc_html( $path ) . $extra_small . '</small>';
	}

	public static function source_label( $row ) {
		if ( 'search' === $row['referrer_type'] ) {
			return ( $row['search_engine'] ? $row['search_engine'] : __( 'Search', 'visitorlens' ) ) . ( $row['search_keyword'] ? ' · “' . $row['search_keyword'] . '”' : '' );
		}
		if ( 'social' === $row['referrer_type'] ) {
			return $row['search_engine'] ? $row['search_engine'] : self::type_label( 'social' );
		}
		if ( 'campaign' === $row['referrer_type'] ) {
			return $row['utm_source'] . ( $row['utm_campaign'] ? ' / ' . $row['utm_campaign'] : '' );
		}
		return $row['referrer_domain'] ? $row['referrer_domain'] : self::type_label( 'direct' );
	}

	public static function sessions_table( $rows ) {
		$out = array();
		foreach ( $rows as $s ) {
			$loc = trim( $s['city'] . ( $s['city'] && $s['country'] ? ', ' : '' ) . $s['country'] );
			$out[] = array(
				esc_html( substr( $s['last_seen'], 0, 16 ) ),
				esc_html( VL_Geo::flag( $s['country_code'] ) ) . ' <a href="' . esc_url( self::url( 'vl-visitors', array( 'vl_session' => (int) $s['id'] ) ) ) . '"><b>' . esc_html( $s['ip'] ) . '</b></a>' . ( ! empty( $s['ip_tag'] ) ? ' <span class="vl-tag">' . esc_html( $s['ip_tag'] ) . '</span>' : '' ) . ( $s['is_new_visitor'] ? '' : ' <small>↺</small>' ) . ( $s['is_bot'] ? ' <small>🤖</small>' : '' ) . '<br><small>' . esc_html( $loc ? $loc : '—' ) . '</small>',
				esc_html( trim( $s['browser'] . ' ' . $s['browser_version'] ) ) . '<br><small>' . esc_html( trim( $s['os'] . ' ' . $s['os_version'] ) . ' · ' . $s['device_type'] ) . '</small>',
				esc_html( self::source_label( $s ) ) . '<br><small>' . esc_html( self::type_label( $s['referrer_type'] ) ) . '</small>',
				'<small>' . esc_html( wp_trim_words( $s['entry_url'], 8, '…' ) ) . '</small>',
				(int) $s['pageviews'],
				esc_html( VL_Stats::dur( $s['duration'] ) ),
				$s['is_bounce'] ? '<span title="' . esc_attr__( 'Bounced', 'visitorlens' ) . '">●</span>' : '',
			);
		}
		return self::table( array( __( 'Last seen', 'visitorlens' ), __( 'Visitor', 'visitorlens' ), __( 'Browser / OS', 'visitorlens' ), __( 'Source', 'visitorlens' ), __( 'Entry page', 'visitorlens' ), __( 'Pages', 'visitorlens' ), __( 'Duration', 'visitorlens' ), __( 'Bounce', 'visitorlens' ) ), $out, array( 5, 6 ) );
	}

	/* ------------------------------------------------------------------ */
	/* Pages                                                               */
	/* ------------------------------------------------------------------ */

	public static function page_overview() {
		self::head( __( 'VisitorLens – Overview', 'visitorlens' ) );
		$r = self::$r;
		$f = self::$f;
		$s = VL_Stats::summary( $r, $f );
		$p = VL_Stats::summary( VL_Stats::prev_range( $r ), $f );
		$ts = VL_Stats::timeseries( $r, $f );

		$delta = function ( $a, $b ) {
			return $b ? sprintf( '%s%d%% %s', $a >= $b ? '▲ ' : '▼ ', abs( round( ( $a - $b ) / $b * 100 ) ), __( 'vs previous period', 'visitorlens' ) ) : '';
		};
		echo '<div class="vl-kpis">';
		echo self::kpi( __( 'Online now', 'visitorlens' ), number_format_i18n( VL_Stats::online_count() ) ); // phpcs:ignore
		echo self::kpi( __( 'Visitors', 'visitorlens' ), number_format_i18n( $s['visitors'] ), $delta( $s['visitors'], $p['visitors'] ) ); // phpcs:ignore
		echo self::kpi( __( 'Visits', 'visitorlens' ), number_format_i18n( $s['visits'] ), $delta( $s['visits'], $p['visits'] ) ); // phpcs:ignore
		echo self::kpi( __( 'Pageviews', 'visitorlens' ), number_format_i18n( $s['pageviews'] ), $delta( $s['pageviews'], $p['pageviews'] ) ); // phpcs:ignore
		echo self::kpi( __( 'Pages / visit', 'visitorlens' ), $s['pages_per_visit'] ); // phpcs:ignore
		echo self::kpi( __( 'Bounce rate', 'visitorlens' ), round( $s['bounce'] ) . '%' ); // phpcs:ignore
		echo self::kpi( __( 'Avg. visit duration', 'visitorlens' ), VL_Stats::dur( $s['duration'] ) ); // phpcs:ignore
		echo self::kpi( __( 'New visitors', 'visitorlens' ), $s['visits'] ? round( $s['new_visits'] / $s['visits'] * 100 ) . '%' : '–' ); // phpcs:ignore
		echo '</div>';

		$labels = array_keys( $ts );
		$short  = array_map( function ( $k ) use ( $r ) {
			return 'hour' === $r['group'] ? substr( $k, 11 ) . ':00' : ( 'month' === $r['group'] ? $k : substr( $k, 5 ) );
		}, $labels );
		echo '<div class="vl-grid"><div class="vl-panel wide"><h3>' . esc_html__( 'Traffic', 'visitorlens' ) . '</h3>';
		echo self::chart( array( 'type' => 'line', 'labels' => $labels, 'short' => $short, 'height' => 260, 'series' => array(
			array( 'name' => __( 'Visitors', 'visitorlens' ), 'data' => array_column( $ts, 'visitors' ) ),
			array( 'name' => __( 'Visits', 'visitorlens' ), 'data' => array_column( $ts, 'visits' ) ),
			array( 'name' => __( 'Pageviews', 'visitorlens' ), 'data' => array_column( $ts, 'pageviews' ) ),
		) ) ); // phpcs:ignore
		echo '</div></div>';

		echo '<div class="vl-grid">';
		// Top pages.
		$pg  = VL_Stats::pages( $r, $f, array( 'limit' => 10 ) );
		$rows = array();
		foreach ( $pg['rows'] as $row ) {
			$rows[] = array( self::page_link( $row['path'], $row['title'] ), number_format_i18n( $row['views'] ), number_format_i18n( $row['visitors'] ), esc_html( VL_Stats::dur( $row['avg_time'] ) ) );
		}
		self::panel( __( 'Top pages', 'visitorlens' ), self::table( array( __( 'Page', 'visitorlens' ), __( 'Views', 'visitorlens' ), __( 'Visitors', 'visitorlens' ), __( 'Avg. time', 'visitorlens' ) ), $rows, array( 1, 2, 3 ) ), '', '<a href="' . esc_url( self::url( 'vl-pages' ) ) . '">' . esc_html__( 'All pages →', 'visitorlens' ) . '</a>' );

		$types = VL_Stats::source_types( $r, $f );
		self::panel( __( 'Traffic sources', 'visitorlens' ), self::donut_from( $types, array( __CLASS__, 'type_label' ) ), '', '<a href="' . esc_url( self::url( 'vl-sources' ) ) . '">' . esc_html__( 'Details →', 'visitorlens' ) . '</a>' );

		$total = (int) $s['visits'];
		self::panel( __( 'Top referrers', 'visitorlens' ), self::ranked( VL_Stats::top( 'referrer_domain', $r, $f, 8 ), __( 'Referrer', 'visitorlens' ), array( 'filter' => 'referrer', 'total' => $total, 'visitors' => false ) ) );
		self::panel( __( 'Search keywords', 'visitorlens' ), self::ranked( VL_Stats::top( 'search_keyword', $r, $f, 8 ), __( 'Keyword', 'visitorlens' ), array( 'filter' => 'keyword', 'total' => $total, 'visitors' => false ) ) );
		self::panel( __( 'Countries', 'visitorlens' ), self::ranked( VL_Stats::top( 'country', $r, $f, 8 ), __( 'Country', 'visitorlens' ), array( 'filter' => 'country', 'value_key' => 'cc', 'flag' => true, 'total' => $total, 'visitors' => false ) ), '', '<a href="' . esc_url( self::url( 'vl-audience' ) ) . '">' . esc_html__( 'Audience →', 'visitorlens' ) . '</a>' );
		self::panel( __( 'Browsers', 'visitorlens' ), self::donut_from( VL_Stats::top( 'browser', $r, $f, 10 ) ) );
		self::panel( __( 'Operating systems', 'visitorlens' ), self::donut_from( VL_Stats::top( 'os', $r, $f, 10 ) ) );
		self::panel( __( 'Devices', 'visitorlens' ), self::donut_from( VL_Stats::top( 'device_type', $r, $f, 5 ), 'ucfirst' ) );
		self::panel( __( 'Visits by hour of day', 'visitorlens' ), self::chart( array( 'type' => 'bar', 'labels' => array_map( function ( $h ) { return sprintf( '%02d', $h ); }, range( 0, 23 ) ), 'data' => VL_Stats::hours( $r, $f ), 'name' => __( 'Visits', 'visitorlens' ), 'height' => 170 ) ) );
		echo '</div>';

		$recent = VL_Stats::sessions( $r, $f, 10, 0 );
		echo '<div class="vl-grid">';
		self::panel( __( 'Recent visitors', 'visitorlens' ), self::sessions_table( $recent['rows'] ), 'wide', '<a href="' . esc_url( self::url( 'vl-visitors' ) ) . '">' . esc_html__( 'Visitors log →', 'visitorlens' ) . '</a>' );
		echo '</div>';
		self::foot();
	}

	public static function page_realtime() {
		self::head( __( 'Real-time', 'visitorlens' ), array(), false );
		self::ctx();
		echo '<div id="vl-rt"><div class="vl-grid"><div class="vl-panel wide"><div class="vl-rt-top"><div><div class="vl-rt-big" id="vl-rt-count">–</div><div>' . esc_html( sprintf( /* translators: minutes */ __( 'visitors online (active in the last %d min)', 'visitorlens' ), (int) VL_Settings::get( 'online_window', 5 ) ) ) . '</div></div><div><div class="vl-chart" id="vl-rt-chart" data-vl="{}"></div><small>' . esc_html__( 'Pageviews per minute, last 30 minutes', 'visitorlens' ) . '</small></div></div></div></div>';
		echo '<div class="vl-grid"><div class="vl-panel wide"><h3>' . esc_html__( 'Online visitors', 'visitorlens' ) . '</h3><table class="vl-table"><thead><tr><th>' . esc_html__( 'Visitor', 'visitorlens' ) . '</th><th>' . esc_html__( 'Browser / OS', 'visitorlens' ) . '</th><th>' . esc_html__( 'Current page', 'visitorlens' ) . '</th><th>' . esc_html__( 'Source', 'visitorlens' ) . '</th><th>' . esc_html__( 'Pages', 'visitorlens' ) . '</th><th>' . esc_html__( 'Last active', 'visitorlens' ) . '</th></tr></thead><tbody id="vl-rt-online"></tbody></table></div></div>';
		echo '<div class="vl-grid"><div class="vl-panel"><h3>' . esc_html__( 'Live map', 'visitorlens' ) . '</h3><div id="vl-map"></div></div><div class="vl-panel"><h3>' . esc_html__( 'Latest pageviews', 'visitorlens' ) . '</h3><ul id="vl-rt-feed"></ul></div></div></div>';
		self::foot();
	}

	/* ---------------- Pages & posts ---------------- */

	public static function page_pages() {
		$path = self::req( 'vl_path' );
		if ( '' !== $path ) {
			self::page_detail( $path );
			return;
		}
		self::head( __( 'Pages & Posts – deep analytics', 'visitorlens' ) );
		$r = self::$r;
		$f = self::$f;

		$q    = self::req( 'vl_q' );
		$pt   = self::req( 'vl_pt' );
		$ord  = self::req( 'vl_order', 'views' );
		$cur  = max( 1, (int) self::req( 'paged', 1 ) );
		$per  = 25;
		$data = VL_Stats::pages( $r, $f, array( 'limit' => $per, 'offset' => ( $cur - 1 ) * $per, 'q' => $q, 'post_type' => $pt, 'order' => $ord ) );

		echo '<form method="get" class="vl-bar"><input type="hidden" name="page" value="vl-pages">';
		foreach ( array( 'vl_range', 'vl_from', 'vl_to' ) as $k ) {
			if ( self::req( $k ) ) {
				echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( self::req( $k ) ) . '">';
			}
		}
		foreach ( self::$f as $k => $v ) {
			echo '<input type="hidden" name="vlf[' . esc_attr( $k ) . ']" value="' . esc_attr( $v ) . '">';
		}
		echo '<input type="search" name="vl_q" value="' . esc_attr( $q ) . '" placeholder="' . esc_attr__( 'Search URL or title…', 'visitorlens' ) . '"> <select name="vl_pt"><option value="">' . esc_html__( 'All content types', 'visitorlens' ) . '</option>';
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $o ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $o->name ), selected( $pt, $o->name, false ), esc_html( $o->labels->name ) );
		}
		echo '</select> <select name="vl_order">';
		foreach ( array( 'views' => __( 'Sort: views', 'visitorlens' ), 'visitors' => __( 'Sort: visitors', 'visitorlens' ), 'avg_time' => __( 'Sort: time on page', 'visitorlens' ), 'avg_scroll' => __( 'Sort: scroll depth', 'visitorlens' ), 'entries' => __( 'Sort: entries', 'visitorlens' ) ) as $k => $l ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $ord, $k, false ), esc_html( $l ) );
		}
		echo '</select> <button class="button">' . esc_html__( 'Filter', 'visitorlens' ) . '</button></form>';

		$rows = array();
		foreach ( $data['rows'] as $row ) {
			$rows[] = array(
				self::page_link( $row['path'], $row['title'], $row['post_type'] ? ' · ' . $row['post_type'] : '' ),
				number_format_i18n( $row['views'] ),
				number_format_i18n( $row['visitors'] ),
				esc_html( VL_Stats::dur( $row['avg_time'] ) ),
				$row['avg_scroll'] ? esc_html( round( $row['avg_scroll'] ) . '%' ) : '–',
				number_format_i18n( $row['entries'] ),
				$row['entries'] ? esc_html( round( $row['bounces'] / $row['entries'] * 100 ) . '%' ) : '–',
				$row['views'] ? esc_html( round( $row['exits'] / $row['views'] * 100 ) . '%' ) : '–',
			);
		}
		echo '<div class="vl-panel">' . self::table( array( __( 'Page', 'visitorlens' ), __( 'Views', 'visitorlens' ), __( 'Visitors', 'visitorlens' ), __( 'Avg. time', 'visitorlens' ), __( 'Avg. scroll', 'visitorlens' ), __( 'Entries', 'visitorlens' ), __( 'Bounce', 'visitorlens' ), __( 'Exit', 'visitorlens' ) ), $rows, array( 1, 2, 3, 4, 5, 6, 7 ) ) . self::pager( 'vl-pages', $data['total'], $per, $cur, array( 'vl_q' => $q, 'vl_pt' => $pt, 'vl_order' => $ord ) ) . '</div>'; // phpcs:ignore

		// Content groups.
		echo '<div class="vl-grid" style="margin-top:12px">';
		$groups = array(
			'post_type' => __( 'By content type', 'visitorlens' ),
			'author'    => __( 'By author', 'visitorlens' ),
			'category'  => __( 'By category', 'visitorlens' ),
			'post_tag'  => __( 'By tag', 'visitorlens' ),
		);
		foreach ( $groups as $by => $title ) {
			$g    = VL_Stats::content_groups( $by, $r, $f );
			$rows = array();
			foreach ( $g as $row ) {
				$rows[] = array( esc_html( $row['label'] ), number_format_i18n( $row['views'] ), null === $row['visitors'] ? '–' : number_format_i18n( $row['visitors'] ), null === $row['avg_time'] ? '–' : esc_html( VL_Stats::dur( $row['avg_time'] ) ) );
			}
			self::panel( $title, self::table( array( __( 'Name', 'visitorlens' ), __( 'Views', 'visitorlens' ), __( 'Visitors', 'visitorlens' ), __( 'Avg. time', 'visitorlens' ) ), $rows, array( 1, 2, 3 ) ) );
		}
		echo '</div>';
		self::foot();
	}

	public static function page_detail( $path ) {
		self::head( __( 'Page analytics', 'visitorlens' ), array( 'vl_path' ) );
		$r = self::$r;
		$f = self::$f;
		$s = VL_Stats::page_summary( $path, $r, $f );

		$title = ! empty( $s['title'] ) ? $s['title'] : $path;
		echo '<p><a href="' . esc_url( self::url( 'vl-pages' ) ) . '">← ' . esc_html__( 'All pages', 'visitorlens' ) . '</a></p>';
		echo '<h2 style="margin-top:0">' . esc_html( $title ) . '</h2><p><code>' . esc_html( $path ) . '</code> · <a href="' . esc_url( home_url( $path ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View page', 'visitorlens' ) . '</a>';
		if ( ! empty( $s['post_id'] ) && current_user_can( 'edit_post', (int) $s['post_id'] ) ) {
			echo ' · <a href="' . esc_url( get_edit_post_link( (int) $s['post_id'] ) ) . '">' . esc_html__( 'Edit', 'visitorlens' ) . '</a>';
		}
		echo '</p>';

		if ( empty( $s['views'] ) ) {
			echo '<div class="vl-panel"><p class="vl-empty">' . esc_html__( 'No pageviews recorded for this page in the selected period.', 'visitorlens' ) . '</p></div>';
			self::foot();
			return;
		}

		echo '<div class="vl-kpis">';
		echo self::kpi( __( 'Pageviews', 'visitorlens' ), number_format_i18n( $s['views'] ) ); // phpcs:ignore
		echo self::kpi( __( 'Unique visitors', 'visitorlens' ), number_format_i18n( $s['visitors'] ) ); // phpcs:ignore
		echo self::kpi( __( 'Avg. time on page', 'visitorlens' ), VL_Stats::dur( $s['avg_time'] ) ); // phpcs:ignore
		echo self::kpi( __( 'Avg. scroll depth', 'visitorlens' ), $s['avg_scroll'] ? round( $s['avg_scroll'] ) . '%' : '–' ); // phpcs:ignore
		echo self::kpi( __( 'Entries (landings)', 'visitorlens' ), number_format_i18n( $s['entries'] ) ); // phpcs:ignore
		echo self::kpi( __( 'Bounce rate', 'visitorlens' ), $s['entries'] ? round( $s['bounces'] / $s['entries'] * 100 ) . '%' : '–', __( 'of entries', 'visitorlens' ) ); // phpcs:ignore
		echo self::kpi( __( 'Exit rate', 'visitorlens' ), round( $s['exits'] / $s['views'] * 100 ) . '%' ); // phpcs:ignore
		echo '</div>';

		$ts     = VL_Stats::page_timeseries( $path, $r, $f );
		$labels = array_keys( $ts );
		$short  = array_map( function ( $k ) use ( $r ) {
			return 'hour' === $r['group'] ? substr( $k, 11 ) . ':00' : ( 'month' === $r['group'] ? $k : substr( $k, 5 ) );
		}, $labels );
		echo '<div class="vl-grid"><div class="vl-panel wide"><h3>' . esc_html__( 'Views over time', 'visitorlens' ) . '</h3>';
		echo self::chart( array( 'type' => 'line', 'labels' => $labels, 'short' => $short, 'height' => 240, 'series' => array(
			array( 'name' => __( 'Pageviews', 'visitorlens' ), 'data' => array_column( $ts, 'views' ) ),
			array( 'name' => __( 'Visitors', 'visitorlens' ), 'data' => array_column( $ts, 'visitors' ) ),
		) ) ); // phpcs:ignore
		echo '</div></div><div class="vl-grid">';

		$cmp = function ( $rows, $head, $o = array() ) {
			return self::ranked( $rows, $head, array_merge( array( 'visitors' => false ), $o ) );
		};

		self::panel( __( 'Where visitors came from (landing here)', 'visitorlens' ), $cmp( self::fix_direct( VL_Stats::page_dim( $path, 'referrer_domain', $r, $f, true ) ), __( 'Referrer', 'visitorlens' ) ) );
		self::panel( __( 'Search keywords to this page', 'visitorlens' ), $cmp( VL_Stats::page_dim( $path, 'search_keyword', $r, $f, true ), __( 'Keyword', 'visitorlens' ) ) );
		self::panel( __( 'Search engines', 'visitorlens' ), self::donut_from( VL_Stats::page_dim( $path, 'search_engine', $r, $f, true ) ) );

		$prev = VL_Stats::page_internal_from( $path, $r, $f );
		$rows = array();
		foreach ( $prev as $row ) {
			$rows[] = array( '<a href="' . esc_url( self::url( 'vl-pages', array( 'vl_path' => $row['label'] ) ) ) . '">' . esc_html( $row['label'] ) . '</a>', number_format_i18n( $row['visits'] ) );
		}
		self::panel( __( 'Previous pages (internal)', 'visitorlens' ), self::table( array( __( 'Page', 'visitorlens' ), __( 'Views', 'visitorlens' ) ), $rows, array( 1 ) ) );

		$next = VL_Stats::page_next( $path, $r, $f );
		$rows = array();
		foreach ( $next as $row ) {
			$rows[] = array( self::page_link( $row['label'], $row['title'] ), number_format_i18n( $row['visits'] ) );
		}
		self::panel( __( 'Next pages (visitor flow)', 'visitorlens' ), self::table( array( __( 'Page', 'visitorlens' ), __( 'Views', 'visitorlens' ) ), $rows, array( 1 ) ) );

		$sc = VL_Stats::page_scroll( $path, $r, $f );
		self::panel( __( 'Scroll depth', 'visitorlens' ), self::chart( array( 'type' => 'bar', 'labels' => array( '0–24%', '25–49%', '50–74%', '75–99%', '100%' ), 'data' => $sc, 'name' => __( 'Pageviews', 'visitorlens' ), 'height' => 170 ) ) );

		self::panel( __( 'Countries', 'visitorlens' ), $cmp( VL_Stats::page_dim( $path, 'country', $r, $f ), __( 'Country', 'visitorlens' ), array( 'flag' => true ) ) );
		self::panel( __( 'Cities', 'visitorlens' ), $cmp( VL_Stats::page_dim( $path, 'city', $r, $f ), __( 'City', 'visitorlens' ), array( 'flag' => true ) ) );
		self::panel( __( 'Browsers', 'visitorlens' ), self::donut_from( VL_Stats::page_dim( $path, 'browser', $r, $f ) ) );
		self::panel( __( 'Operating systems', 'visitorlens' ), self::donut_from( VL_Stats::page_dim( $path, 'os', $r, $f ) ) );
		self::panel( __( 'Devices', 'visitorlens' ), self::donut_from( VL_Stats::page_dim( $path, 'device_type', $r, $f ), 'ucfirst' ) );
		self::panel( __( 'Languages', 'visitorlens' ), $cmp( VL_Stats::page_dim( $path, 'language', $r, $f ), __( 'Language', 'visitorlens' ) ) );

		$ev   = VL_Stats::page_events( $path, $r, $f );
		$rows = array();
		foreach ( $ev as $row ) {
			$rows[] = array( esc_html( $row['type'] ), esc_html( wp_trim_words( $row['name'], 8, '…' ) ) . ( $row['value'] ? '<br><small>' . esc_html( mb_substr( $row['value'], 0, 80 ) ) . '</small>' : '' ), number_format_i18n( $row['c'] ), number_format_i18n( $row['visitors'] ) );
		}
		self::panel( __( 'Events & clicks on this page', 'visitorlens' ), self::table( array( __( 'Type', 'visitorlens' ), __( 'Name', 'visitorlens' ), __( 'Count', 'visitorlens' ), __( 'Visitors', 'visitorlens' ) ), $rows, array( 2, 3 ) ), 'wide' );
		echo '</div>';
		self::foot();
	}

	public static function fix_direct( $rows ) {
		return $rows; // Direct visits have an empty domain and are excluded by the query; shown on the sources page.
	}

	/* ---------------- Sources ---------------- */

	public static function page_sources() {
		self::head( __( 'Traffic Sources', 'visitorlens' ) );
		$r     = self::$r;
		$f     = self::$f;
		$total = VL_Stats::visits_total( $r, $f );
		$types = VL_Stats::source_types( $r, $f );

		echo '<div class="vl-grid">';
		self::panel( __( 'Source types', 'visitorlens' ), self::donut_from( $types, array( __CLASS__, 'type_label' ) ) );
		$rows = array();
		foreach ( $types as $t ) {
			$rows[] = array( '<a href="' . esc_url( self::drill( 'vl-sources', 'referrer_type', $t['label'] ) ) . '">' . esc_html( self::type_label( $t['label'] ) ) . '</a>', number_format_i18n( $t['visits'] ), number_format_i18n( $t['visitors'] ), $total ? esc_html( round( $t['visits'] / $total * 100, 1 ) . '%' ) : '–' );
		}
		self::panel( __( 'Summary', 'visitorlens' ), self::table( array( __( 'Type', 'visitorlens' ), __( 'Visits', 'visitorlens' ), __( 'Visitors', 'visitorlens' ), '%' ), $rows, array( 1, 2, 3 ) ) );

		self::panel( __( 'Referring websites', 'visitorlens' ), self::ranked( VL_Stats::top( 'referrer_domain', $r, array_merge( $f, array( 'referrer_type' => 'referral' ) ), 20 ), __( 'Website', 'visitorlens' ), array( 'filter' => 'referrer', 'total' => $total ) ) );

		$sf = array_merge( $f, array( 'referrer_type' => 'search' ) );
		self::panel( __( 'Search engines', 'visitorlens' ), self::ranked( VL_Stats::top( 'search_engine', $r, $sf, 15 ), __( 'Engine', 'visitorlens' ), array( 'filter' => 'search_engine', 'total' => $total ) ) );

		$kw   = VL_Stats::top( 'search_keyword', $r, $sf, 30 );
		$rows = array();
		foreach ( $kw as $k ) {
			$rows[] = array( '<a href="' . esc_url( self::drill( 'vl-visitors', 'keyword', $k['label'] ) ) . '">' . esc_html( $k['label'] ) . '</a>', esc_html( $k['engine'] ), number_format_i18n( $k['visits'] ) );
		}
		self::panel( __( 'Search keywords', 'visitorlens' ), self::table( array( __( 'Keyword', 'visitorlens' ), __( 'Engine', 'visitorlens' ), __( 'Visits', 'visitorlens' ) ), $rows, array( 2 ) ) . '<p><small>' . esc_html__( 'Note: Google and most engines hide the query for logged-in users and over HTTPS, so keywords are only captured when the engine still passes them (Bing, DuckDuckGo, Yahoo, Yandex, Baidu, Ecosia …).', 'visitorlens' ) . '</small></p>', 'wide' );

		self::panel( __( 'Social networks', 'visitorlens' ), self::ranked( VL_Stats::top( 'search_engine', $r, array_merge( $f, array( 'referrer_type' => 'social' ) ), 15 ), __( 'Network', 'visitorlens' ), array( 'filter' => 'search_engine', 'total' => $total ) ) );
		$cf = array_merge( $f, array( 'referrer_type' => 'campaign' ) );
		self::panel( __( 'Campaigns (utm_campaign)', 'visitorlens' ), self::ranked( VL_Stats::top( 'utm_campaign', $r, $f, 15 ), __( 'Campaign', 'visitorlens' ), array( 'filter' => 'utm_campaign', 'total' => $total ) ) );
		self::panel( __( 'UTM source', 'visitorlens' ), self::ranked( VL_Stats::top( 'utm_source', $r, $f, 15 ), __( 'Source', 'visitorlens' ), array( 'filter' => 'utm_source', 'total' => $total ) ) );
		self::panel( __( 'UTM medium', 'visitorlens' ), self::ranked( VL_Stats::top( 'utm_medium', $r, $f, 15 ), __( 'Medium', 'visitorlens' ), array( 'filter' => 'utm_medium', 'total' => $total ) ) );
		$lp = VL_Stats::top( 'entry_url', $r, $f, 15 );
		self::panel( __( 'Top landing pages', 'visitorlens' ), self::ranked( $lp, __( 'Landing page', 'visitorlens' ), array( 'filter' => 'entry_page', 'total' => $total ) ), 'wide' );
		echo '</div>';
		unset( $cf );
		self::foot();
	}

	/* ---------------- Audience ---------------- */

	public static function page_audience() {
		self::head( __( 'Audience – Locations & Technology', 'visitorlens' ) );
		$r     = self::$r;
		$f     = self::$f;
		$s     = VL_Stats::summary( $r, $f );
		$total = (int) $s['visits'];
		$pg    = self::req( 'page' );

		echo '<div class="vl-grid">';
		self::panel( __( 'Countries', 'visitorlens' ), self::ranked( VL_Stats::top( 'country', $r, $f, 20 ), __( 'Country', 'visitorlens' ), array( 'filter' => 'country', 'value_key' => 'cc', 'flag' => true, 'total' => $total ) ) );
		self::panel( __( 'Cities', 'visitorlens' ), self::ranked( VL_Stats::top( 'city', $r, $f, 20 ), __( 'City', 'visitorlens' ), array( 'filter' => 'city', 'flag' => true, 'total' => $total ) ) );
		self::panel( __( 'Browsers', 'visitorlens' ), self::donut_from( VL_Stats::top( 'browser', $r, $f, 10 ) ) . self::ranked( VL_Stats::top( 'browser', $r, $f, 10 ), __( 'Browser', 'visitorlens' ), array( 'filter' => 'browser', 'total' => $total ) ) );
		self::panel( __( 'Operating systems', 'visitorlens' ), self::donut_from( VL_Stats::top( 'os', $r, $f, 10 ) ) . self::ranked( VL_Stats::top( 'os', $r, $f, 10 ), __( 'OS', 'visitorlens' ), array( 'filter' => 'os', 'total' => $total ) ) );
		self::panel( __( 'Devices', 'visitorlens' ), self::donut_from( VL_Stats::top( 'device_type', $r, $f, 5 ), 'ucfirst' ) . self::ranked( VL_Stats::top( 'device_type', $r, $f, 5 ), __( 'Device', 'visitorlens' ), array( 'filter' => 'device', 'total' => $total, 'labelfn' => 'ucfirst' ) ) );
		self::panel( __( 'New vs returning', 'visitorlens' ), self::chart( array( 'type' => 'donut', 'items' => array(
			array( 'label' => __( 'New visitors', 'visitorlens' ), 'value' => (int) $s['new_visits'] ),
			array( 'label' => __( 'Returning visitors', 'visitorlens' ), 'value' => max( 0, $total - (int) $s['new_visits'] ) ),
		) ) ) );
		self::panel( __( 'Languages', 'visitorlens' ), self::ranked( VL_Stats::top( 'language', $r, $f, 15 ), __( 'Language', 'visitorlens' ), array( 'filter' => 'language', 'total' => $total ) ) );
		self::panel( __( 'Screen resolutions', 'visitorlens' ), self::ranked( VL_Stats::top( 'screen', $r, $f, 15 ), __( 'Resolution', 'visitorlens' ), array( 'filter' => 'screen', 'total' => $total ) ) );
		self::panel( __( 'CPU cores', 'visitorlens' ), self::ranked( VL_Stats::top( 'cores', $r, $f, 10 ), __( 'Logical cores', 'visitorlens' ), array( 'total' => $total ) ) );
		self::panel( __( 'Device memory (GB)', 'visitorlens' ), self::ranked( VL_Stats::top( 'memory', $r, $f, 10 ), __( 'Memory', 'visitorlens' ), array( 'total' => $total ) ) );
		self::panel( __( 'Pixel ratio', 'visitorlens' ), self::ranked( VL_Stats::top( 'pixel_ratio', $r, $f, 10 ), __( 'Ratio', 'visitorlens' ), array( 'total' => $total ) ) );
		self::panel( __( 'Connection type', 'visitorlens' ), self::ranked( VL_Stats::top( 'connection_type', $r, $f, 10 ), __( 'Type', 'visitorlens' ), array( 'total' => $total ) ) );
		self::panel( __( 'Time zones', 'visitorlens' ), self::ranked( VL_Stats::top( 'timezone', $r, $f, 15 ), __( 'Zone', 'visitorlens' ), array( 'total' => $total ) ) );
		self::panel( __( 'Network / ISP', 'visitorlens' ), self::ranked( VL_Stats::top( 'isp', $r, $f, 15 ), __( 'Provider', 'visitorlens' ), array( 'total' => $total ) ) );
		$wd = array_values( VL_Stats::weekdays( $r, $f ) );
		self::panel( __( 'Visits by weekday', 'visitorlens' ), self::chart( array( 'type' => 'bar', 'labels' => array( 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ), 'data' => $wd, 'name' => __( 'Visits', 'visitorlens' ), 'height' => 170 ) ) );
		self::panel( __( 'Visits by hour', 'visitorlens' ), self::chart( array( 'type' => 'bar', 'labels' => array_map( function ( $h ) { return sprintf( '%02d', $h ); }, range( 0, 23 ) ), 'data' => VL_Stats::hours( $r, $f ), 'name' => __( 'Visits', 'visitorlens' ), 'height' => 170 ) ) );
		echo '</div>';
		unset( $pg );
		self::foot();
	}

	/* ---------------- Visitors log ---------------- */

	public static function page_visitors() {
		$sid = (int) self::req( 'vl_session' );
		if ( $sid ) {
			self::session_detail( $sid );
			return;
		}
		self::head( __( 'Visitors Log', 'visitorlens' ) );
		$cur  = max( 1, (int) self::req( 'paged', 1 ) );
		$per  = 25;
		$data = VL_Stats::sessions( self::$r, self::$f, $per, ( $cur - 1 ) * $per );

		$export = wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'vl_export_csv', 'vl_range' => self::$r['key'], 'vl_from' => substr( self::$r['from'], 0, 10 ), 'vl_to' => substr( self::$r['to'], 0, 10 ), 'vlf' => self::$f ), array() ), admin_url( 'admin-post.php' ) ), 'vl_export' );
		echo '<p><a class="button" href="' . esc_url( $export ) . '">' . esc_html__( 'Export CSV', 'visitorlens' ) . '</a></p>';
		echo '<div class="vl-panel">' . self::sessions_table( $data['rows'] ) . self::pager( 'vl-visitors', $data['total'], $per, $cur ) . '</div>'; // phpcs:ignore
		self::foot();
	}

	public static function session_detail( $id ) {
		self::head( __( 'Visitor details', 'visitorlens' ), array( 'vl_session' ), false );
		self::ctx();
		$s = VL_Stats::session( $id );
		if ( ! $s ) {
			echo '<p>' . esc_html__( 'Visit not found.', 'visitorlens' ) . '</p>';
			self::foot();
			return;
		}
		echo '<p><a href="' . esc_url( self::url( 'vl-visitors' ) ) . '">← ' . esc_html__( 'Visitors log', 'visitorlens' ) . '</a></p>';

		$info = array(
			__( 'IP address', 'visitorlens' ) => $s['ip'],
			__( 'Location', 'visitorlens' )   => trim( VL_Geo::flag( $s['country_code'] ) . ' ' . implode( ', ', array_filter( array( $s['city'], $s['region'], $s['country'] ) ) ) ),
			__( 'Network / ISP', 'visitorlens' ) => $s['isp'],
			__( 'Time zone', 'visitorlens' )  => $s['timezone'],
			__( 'Started', 'visitorlens' )    => $s['started'],
			__( 'Last seen', 'visitorlens' )  => $s['last_seen'],
			__( 'Duration', 'visitorlens' )   => VL_Stats::dur( $s['duration'] ),
			__( 'Pages viewed', 'visitorlens' ) => $s['pageviews'] . ' · ' . $s['events'] . ' ' . __( 'events', 'visitorlens' ),
			__( 'Visitor type', 'visitorlens' ) => $s['is_new_visitor'] ? __( 'New', 'visitorlens' ) : __( 'Returning', 'visitorlens' ),
			__( 'Source', 'visitorlens' )     => self::type_label( $s['referrer_type'] ) . ' – ' . self::source_label( $s ),
			__( 'Referrer URL', 'visitorlens' ) => $s['referrer'],
			__( 'Browser', 'visitorlens' )    => trim( $s['browser'] . ' ' . $s['browser_version'] ),
			__( 'OS', 'visitorlens' )         => trim( $s['os'] . ' ' . $s['os_version'] ),
			__( 'Device', 'visitorlens' )     => $s['device_type'],
			__( 'Screen', 'visitorlens' )     => trim( $s['screen'] . ( $s['pixel_ratio'] ? ' @' . $s['pixel_ratio'] . 'x' : '' ) ),
			__( 'Hardware', 'visitorlens' )   => trim( ( $s['cores'] ? $s['cores'] . ' cores ' : '' ) . ( $s['memory'] ? $s['memory'] . ' GB ' : '' ) . $s['connection_type'] ),
			__( 'Language', 'visitorlens' )   => $s['language'],
			__( 'UTM', 'visitorlens' )        => trim( $s['utm_source'] . ' / ' . $s['utm_medium'] . ' / ' . $s['utm_campaign'], ' /' ),
			__( 'WP user', 'visitorlens' )    => $s['user_id'] ? ( ( $u = get_userdata( (int) $s['user_id'] ) ) ? $u->user_login : '#' . $s['user_id'] ) : '',
			__( 'User agent', 'visitorlens' ) => $s['user_agent'],
		);
		echo '<div class="vl-grid"><div class="vl-panel wide"><div class="vl-info">';
		foreach ( $info as $k => $v ) {
			if ( '' !== trim( (string) $v ) ) {
				echo '<div><span>' . esc_html( $k ) . '</span><b>' . esc_html( $v ) . '</b></div>';
			}
		}
		echo '</div></div>';

		// IP tag.
		echo '<div class="vl-panel"><h3>' . esc_html__( 'IP tag', 'visitorlens' ) . '</h3><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'vl_save_tag' );
		echo '<input type="hidden" name="action" value="vl_save_tag"><input type="hidden" name="ip" value="' . esc_attr( $s['ip'] ) . '"><input type="hidden" name="session" value="' . (int) $s['id'] . '">';
		echo '<p><input type="text" name="tag" class="regular-text" maxlength="100" placeholder="' . esc_attr__( 'e.g. Office, Googlebot, Competitor', 'visitorlens' ) . '" value="' . esc_attr( (string) $s['ip_tag'] ) . '"></p><p><textarea name="note" rows="3" class="large-text" placeholder="' . esc_attr__( 'Private note', 'visitorlens' ) . '">' . esc_textarea( (string) $s['ip_note'] ) . '</textarea></p><p><button class="button button-primary">' . esc_html__( 'Save tag', 'visitorlens' ) . '</button> <small>' . esc_html__( 'Leave empty to remove. Tags can be used as a segmentation filter.', 'visitorlens' ) . '</small></p></form>';
		echo '<p><a href="' . esc_url( self::drill( 'vl-visitors', 'ip', $s['ip'] ) ) . '">' . esc_html__( 'All visits from this IP →', 'visitorlens' ) . '</a></p></div>';

		// Other sessions.
		$rows = array();
		foreach ( $s['other'] as $o ) {
			$rows[] = array( '<a href="' . esc_url( self::url( 'vl-visitors', array( 'vl_session' => (int) $o['id'] ) ) ) . '">' . esc_html( substr( $o['started'], 0, 16 ) ) . '</a>', (int) $o['pageviews'], esc_html( VL_Stats::dur( $o['duration'] ) ), esc_html( $o['referrer_domain'] ? $o['referrer_domain'] : self::type_label( $o['referrer_type'] ) ) );
		}
		self::panel( __( 'Other visits of this browser', 'visitorlens' ), self::table( array( __( 'Started', 'visitorlens' ), __( 'Pages', 'visitorlens' ), __( 'Duration', 'visitorlens' ), __( 'Source', 'visitorlens' ) ), $rows, array( 1, 2 ) ) );

		// Visitor path.
		$by_hit = array();
		foreach ( $s['events'] as $e ) {
			$by_hit[ (int) $e['hit_id'] ][] = $e;
		}
		$h = '<div class="vl-path">';
		foreach ( $s['hits'] as $i => $hit ) {
			$h .= '<div class="step"><b>' . esc_html( substr( $hit['ts'], 11, 8 ) ) . '</b> – <a href="' . esc_url( self::url( 'vl-pages', array( 'vl_path' => $hit['path'] ) ) ) . '">' . esc_html( $hit['title'] ? $hit['title'] : $hit['path'] ) . '</a><br><small>' . esc_html( $hit['url'] ) . ' · ' . esc_html( sprintf( /* translators: 1: seconds on page, 2: scroll percent */ __( '%1$s on page · scrolled %2$d%%', 'visitorlens' ), VL_Stats::dur( $hit['time_on_page'] ), (int) $hit['scroll_depth'] ) ) . ( $hit['is_entry'] ? ' · ' . esc_html__( 'entry page', 'visitorlens' ) : '' ) . '</small></div>';
			if ( ! empty( $by_hit[ (int) $hit['id'] ] ) ) {
				foreach ( $by_hit[ (int) $hit['id'] ] as $e ) {
					$h .= '<div class="step ev">⚡ ' . esc_html( substr( $e['ts'], 11, 8 ) . ' · ' . $e['type'] . ' · ' . $e['name'] ) . ( $e['value'] ? ' <small>' . esc_html( mb_substr( $e['value'], 0, 120 ) ) . '</small>' : '' ) . '</div>';
				}
				unset( $by_hit[ (int) $hit['id'] ] );
			}
		}
		foreach ( $by_hit as $list ) {
			foreach ( $list as $e ) {
				$h .= '<div class="step ev">⚡ ' . esc_html( substr( $e['ts'], 11, 8 ) . ' · ' . $e['type'] . ' · ' . $e['name'] ) . '</div>';
			}
		}
		$h .= '</div>';
		self::panel( __( 'Visitor path', 'visitorlens' ), $h, 'wide' );
		echo '</div>';
		self::foot();
	}

	/* ---------------- Events ---------------- */

	public static function page_events() {
		self::head( __( 'Events, Clicks & Downloads', 'visitorlens' ) );
		$r = self::$r;
		$f = self::$f;
		$mk = function ( $rows, $with_value = true ) {
			$out = array();
			foreach ( $rows as $row ) {
				$out[] = array( esc_html( wp_trim_words( $row['name'], 10, '…' ) ) . ( $with_value && $row['value'] ? '<br><small>' . esc_html( mb_substr( $row['value'], 0, 90 ) ) . '</small>' : '' ), number_format_i18n( $row['c'] ), number_format_i18n( $row['visitors'] ) );
			}
			return self::table( array( __( 'Name', 'visitorlens' ), __( 'Count', 'visitorlens' ), __( 'Visitors', 'visitorlens' ) ), $out, array( 1, 2 ) );
		};
		echo '<div class="vl-grid">';
		$types = VL_Stats::event_types( $r, $f );
		$items = array();
		foreach ( $types as $t ) {
			$items[] = array( 'label' => $t['label'], 'value' => (int) $t['c'] );
		}
		self::panel( __( 'Event types', 'visitorlens' ), self::chart( array( 'type' => 'donut', 'items' => $items ) ) );
		self::panel( __( 'Downloads', 'visitorlens' ), $mk( VL_Stats::events( $r, $f, 'download', 20 ) ) );
		self::panel( __( 'Outbound links', 'visitorlens' ), $mk( VL_Stats::events( $r, $f, 'outbound', 20 ) ) );
		self::panel( __( 'Custom events', 'visitorlens' ), $mk( VL_Stats::events( $r, $f, 'custom', 20 ) ) );
		self::panel( __( 'Internal site searches', 'visitorlens' ), $mk( VL_Stats::events( $r, $f, 'search', 20 ), false ) );
		self::panel( __( 'E-mail & phone clicks', 'visitorlens' ), $mk( array_merge( VL_Stats::events( $r, $f, 'mailto', 10 ), VL_Stats::events( $r, $f, 'tel', 10 ) ), false ) );
		echo '</div>';
		echo '<div class="vl-panel"><h3>' . esc_html__( 'Track your own events', 'visitorlens' ) . '</h3><p>' . esc_html__( 'Add attributes to any element, or call the JavaScript API:', 'visitorlens' ) . '</p><code class="vl-code">&lt;button data-vl-event="Signup click" data-vl-value="header"&gt;Sign up&lt;/button&gt;

&lt;script&gt; VisitorLens.track(\'Video played\', \'intro.mp4\'); &lt;/script&gt;</code></div>';
		self::foot();
	}

	/* ---------------- Map ---------------- */

	public static function page_map() {
		self::head( __( 'Visitor Map', 'visitorlens' ) );
		$pts  = VL_Stats::map_points( self::$r, self::$f );
		$data = array();
		foreach ( $pts as $p ) {
			$data[] = array( 'lat' => (float) $p['lat'], 'lon' => (float) $p['lon'], 'city' => $p['city'], 'country' => $p['country'], 'visits' => (int) $p['visits'] );
		}
		echo '<div class="vl-panel"><div id="vl-map" data-points="' . esc_attr( wp_json_encode( $data ) ) . '"></div></div>';
		$rows = array();
		foreach ( $pts as $p ) {
			$rows[] = array( esc_html( VL_Geo::flag( $p['cc'] ) . ' ' . trim( $p['city'] . ', ' . $p['country'], ', ' ) ), number_format_i18n( $p['visits'] ), number_format_i18n( $p['visitors'] ), esc_html( substr( $p['last_seen'], 0, 16 ) ) );
		}
		echo '<div class="vl-grid" style="margin-top:12px">';
		self::panel( __( 'Locations', 'visitorlens' ), self::table( array( __( 'Location', 'visitorlens' ), __( 'Visits', 'visitorlens' ), __( 'Visitors', 'visitorlens' ), __( 'Last seen', 'visitorlens' ) ), array_slice( $rows, 0, 50 ), array( 1, 2 ) ), 'wide' );
		echo '</div>';
		self::foot();
	}

	/* ---------------- Settings ---------------- */

	public static function f_check( $key, $label, $desc = '' ) {
		$v = VL_Settings::get( $key );
		echo '<tr><th>' . esc_html( $label ) . '</th><td><label><input type="checkbox" name="' . esc_attr( VL_Settings::OPTION . '[' . $key . ']' ) . '" value="1"' . checked( ! empty( $v ), true, false ) . '> ' . esc_html( $desc ) . '</label></td></tr>';
	}

	public static function f_text( $key, $label, $desc = '', $type = 'text', $cls = 'regular-text' ) {
		echo '<tr><th>' . esc_html( $label ) . '</th><td><input type="' . esc_attr( $type ) . '" class="' . esc_attr( $cls ) . '" name="' . esc_attr( VL_Settings::OPTION . '[' . $key . ']' ) . '" value="' . esc_attr( VL_Settings::get( $key ) ) . '">' . ( $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' ) . '</td></tr>';
	}

	public static function f_area( $key, $label, $desc = '' ) {
		echo '<tr><th>' . esc_html( $label ) . '</th><td><textarea rows="4" class="large-text code" name="' . esc_attr( VL_Settings::OPTION . '[' . $key . ']' ) . '">' . esc_textarea( VL_Settings::get( $key ) ) . '</textarea>' . ( $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' ) . '</td></tr>';
	}

	public static function f_select( $key, $label, $opts, $desc = '' ) {
		$v = VL_Settings::get( $key );
		echo '<tr><th>' . esc_html( $label ) . '</th><td><select name="' . esc_attr( VL_Settings::OPTION . '[' . $key . ']' ) . '">';
		foreach ( $opts as $k => $l ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( (string) $v, (string) $k, false ), esc_html( $l ) );
		}
		echo '</select>' . ( $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' ) . '</td></tr>';
	}

	public static function page_settings() {
		global $wpdb;
		self::guard( 'manage_options' );
		self::head( __( 'Settings', 'visitorlens' ), array(), false );
		echo '<div class="vl-settings">';
		if ( self::req( 'settings-updated' ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'visitorlens' ) . '</p></div>';
		}
		self::notices();

		echo '<form method="post" action="options.php">';
		settings_fields( 'vl_settings' );

		echo '<h2>' . esc_html__( 'Tracking', 'visitorlens' ) . '</h2><table class="form-table">';
		self::f_check( 'enabled', __( 'Enable tracking', 'visitorlens' ), __( 'Record visits on the public site', 'visitorlens' ) );
		self::f_select( 'endpoint', __( 'Collector endpoint', 'visitorlens' ), array( 'rest' => 'REST API (recommended)', 'ajax' => 'admin-ajax.php' ), __( 'Switch to admin-ajax if your host or a security plugin blocks the REST API for visitors.', 'visitorlens' ) );
		self::f_text( 'session_timeout', __( 'Session timeout (minutes)', 'visitorlens' ), __( 'A visitor returning after this much inactivity starts a new visit.', 'visitorlens' ), 'number', 'small-text' );
		self::f_check( 'track_scroll', __( 'Scroll depth & time on page', 'visitorlens' ), __( 'Measure how far visitors scroll and how long the tab is actually visible', 'visitorlens' ) );
		self::f_check( 'track_clicks', __( 'Outbound / mailto / tel clicks', 'visitorlens' ), '' );
		self::f_check( 'track_downloads', __( 'File downloads', 'visitorlens' ), '' );
		self::f_text( 'download_exts', __( 'Download extensions', 'visitorlens' ), __( 'Comma separated.', 'visitorlens' ), 'text', 'large-text' );
		self::f_check( 'track_search', __( 'Internal site searches', 'visitorlens' ), __( 'Record what visitors search for with the WordPress search', 'visitorlens' ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Exclusions & privacy', 'visitorlens' ) . '</h2><table class="form-table">';
		self::f_check( 'exclude_bots', __( 'Ignore bots', 'visitorlens' ), __( 'Skip crawlers, monitors and headless browsers', 'visitorlens' ) );
		echo '<tr><th>' . esc_html__( 'Ignore logged-in roles', 'visitorlens' ) . '</th><td>';
		$ex = (array) VL_Settings::get( 'exclude_roles', array() );
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			printf( '<label style="margin-right:14px"><input type="checkbox" name="%s[exclude_roles][]" value="%s"%s> %s</label>', esc_attr( VL_Settings::OPTION ), esc_attr( $slug ), checked( in_array( $slug, $ex, true ), true, false ), esc_html( translate_user_role( $name ) ) );
		}
		echo '<p class="description">' . esc_html__( 'Tip: tick Administrator once you have verified tracking works, otherwise your own visits are counted.', 'visitorlens' ) . '</p></td></tr>';
		self::f_area( 'exclude_ips', __( 'Ignore IP addresses', 'visitorlens' ), __( 'One per line. Supports exact IPs, wildcards (192.168.*) and CIDR (203.0.113.0/24). Your current IP: ', 'visitorlens' ) . VL_Tracker::client_ip() );
		self::f_area( 'exclude_paths', __( 'Ignore URL paths', 'visitorlens' ), __( 'One per line, prefix match, e.g. /cart or /my-account', 'visitorlens' ) );
		self::f_check( 'anonymize_ip', __( 'Anonymize stored IP', 'visitorlens' ), __( 'Store IPv4 with last octet zeroed (IPv6 truncated to /48). GeoIP is still resolved from the full address.', 'visitorlens' ) );
		self::f_check( 'cookieless', __( 'Cookieless mode', 'visitorlens' ), __( 'No cookie is set; visitors are recognised by a daily-rotating hash of IP + browser', 'visitorlens' ) );
		self::f_check( 'respect_dnt', __( 'Respect “Do Not Track”', 'visitorlens' ), '' );
		self::f_select( 'ip_header', __( 'Visitor IP source', 'visitorlens' ), array( 'REMOTE_ADDR' => 'REMOTE_ADDR (default)', 'HTTP_CF_CONNECTING_IP' => 'Cloudflare: CF-Connecting-IP', 'HTTP_X_FORWARDED_FOR' => 'X-Forwarded-For', 'HTTP_X_REAL_IP' => 'X-Real-IP', 'HTTP_CLIENT_IP' => 'Client-IP' ), __( 'Only change this behind a trusted proxy / CDN; headers can be spoofed otherwise.', 'visitorlens' ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'GeoIP', 'visitorlens' ) . '</h2><table class="form-table">';
		self::f_check( 'geo_enabled', __( 'Resolve location', 'visitorlens' ), __( 'Country, region, city, coordinates, time zone and ISP via a free GeoIP API (results are cached in your database)', 'visitorlens' ) );
		self::f_select( 'geo_provider', __( 'Provider', 'visitorlens' ), array( 'ipapi' => 'ipapi.co (default, ~1,000 free lookups/day)', 'ipwhois' => 'ipwho.is (free)', 'ipapicom' => 'ip-api.com (free tier is HTTP only)' ), __( 'If the selected provider fails, the others are used as fallback.', 'visitorlens' ) );
		self::f_text( 'geo_key', __( 'API key (optional)', 'visitorlens' ), __( 'ipapi.co or ip-api.com pro key for higher limits.', 'visitorlens' ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Data', 'visitorlens' ) . '</h2><table class="form-table">';
		self::f_text( 'retention_days', __( 'Keep statistics for (days)', 'visitorlens' ), __( '0 = unlimited retention (default).', 'visitorlens' ), 'number', 'small-text' );
		self::f_select( 'view_cap', __( 'Who can view statistics', 'visitorlens' ), array( 'manage_options' => __( 'Administrators', 'visitorlens' ), 'edit_pages' => __( 'Editors and above', 'visitorlens' ), 'edit_posts' => __( 'Authors and above', 'visitorlens' ) ) );
		self::f_text( 'online_window', __( '“Online” window (minutes)', 'visitorlens' ), '', 'number', 'small-text' );
		self::f_check( 'admin_bar', __( 'Admin bar counter', 'visitorlens' ), __( 'Show online users and today’s visitors in the admin bar', 'visitorlens' ) );
		self::f_check( 'dash_widget', __( 'Dashboard widget', 'visitorlens' ), '' );
		self::f_check( 'leaflet', __( 'Interactive map (Leaflet)', 'visitorlens' ), __( 'Loads Leaflet + OpenStreetMap tiles in the admin. Disable for a self-contained dot map with no external requests. To self-host, place Leaflet in assets/vendor/leaflet/.', 'visitorlens' ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Security monitoring', 'visitorlens' ) . '</h2><table class="form-table">';
		self::f_check( 'sec_enabled', __( 'Enable security monitoring', 'visitorlens' ), __( 'Log crawler requests, 404 errors and detect floods / DDoS-style traffic spikes (server-side, no JavaScript needed)', 'visitorlens' ) );
		self::f_check( 'sec_log_crawlers', __( 'Log crawler requests', 'visitorlens' ), __( 'Record which pages and posts search engines, AI bots and other crawlers request', 'visitorlens' ) );
		self::f_check( 'sec_log_404', __( 'Log 404 errors', 'visitorlens' ), __( 'Record every “page not found” response, including exploit probes such as /wp-config.php.bak', 'visitorlens' ) );
		self::f_check( 'sec_flood', __( 'Detect request floods', 'visitorlens' ), __( 'Count requests per IP per minute and log an incident when the limit below is exceeded', 'visitorlens' ) );
		self::f_text( 'sec_flood_limit', __( 'Flood limit (requests / minute / IP)', 'visitorlens' ), __( 'One IP exceeding this in a minute is logged as a flood incident.', 'visitorlens' ), 'number', 'small-text' );
		self::f_text( 'sec_ddos_rpm', __( 'DDoS alert: requests / minute', 'visitorlens' ), __( 'Total site requests per minute (3-minute average) that can indicate a distributed attack.', 'visitorlens' ), 'number', 'small-text' );
		self::f_text( 'sec_ddos_ips', __( 'DDoS alert: distinct IPs', 'visitorlens' ), __( 'A spike is only reported when at least this many different IPs take part and traffic is 3x the normal level.', 'visitorlens' ), 'number', 'small-text' );
		self::f_check( 'sec_block', __( 'Temporarily block flooding IPs', 'visitorlens' ), __( 'Answer with HTTP 429 once an IP exceeds the block limit. Verified search-engine crawlers are never blocked. This is a light WordPress-level safeguard, not a replacement for a firewall / CDN.', 'visitorlens' ) );
		self::f_text( 'sec_block_limit', __( 'Block limit (requests / minute / IP)', 'visitorlens' ), '', 'number', 'small-text' );
		self::f_text( 'sec_retention', __( 'Keep security logs for (days)', 'visitorlens' ), __( '0 = keep forever. Crawler and 404 logs can grow quickly on busy sites.', 'visitorlens' ), 'number', 'small-text' );
		echo '</table>';
		submit_button();
		echo '</form>';

		// Tools.
		echo '<h2>' . esc_html__( 'Tools', 'visitorlens' ) . '</h2><p>';
		echo '<a class="button button-link-delete" data-vl-confirm="' . esc_attr__( 'Delete ALL statistics permanently? This cannot be undone.', 'visitorlens' ) . '" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=vl_purge' ), 'vl_purge' ) ) . '">' . esc_html__( 'Delete all statistics', 'visitorlens' ) . '</a></p>';

		$counts = array();
		foreach ( array( 'sessions', 'hits', 'events' ) as $t ) {
			$counts[ $t ] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . VL_DB::t( $t ) ); // phpcs:ignore
		}
		echo '<p class="description">' . esc_html( sprintf( /* translators: 1 visits, 2 pageviews, 3 events */ __( 'Stored: %1$s visits, %2$s pageviews, %3$s events.', 'visitorlens' ), number_format_i18n( $counts['sessions'] ), number_format_i18n( $counts['hits'] ), number_format_i18n( $counts['events'] ) ) ) . '</p>';

		// IP tags.
		$tags = (array) $wpdb->get_results( 'SELECT * FROM ' . VL_DB::t( 'ip_tags' ) . ' ORDER BY created DESC LIMIT 200', ARRAY_A ); // phpcs:ignore
		echo '<h2>' . esc_html__( 'IP tags', 'visitorlens' ) . '</h2>';
		$rows = array();
		foreach ( $tags as $t ) {
			$rows[] = array( esc_html( $t['ip'] ), '<span class="vl-tag">' . esc_html( $t['tag'] ) . '</span>', esc_html( (string) $t['note'] ), '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=vl_delete_tag&id=' . (int) $t['id'] ), 'vl_del_tag' ) ) . '">' . esc_html__( 'Delete', 'visitorlens' ) . '</a>' );
		}
		echo self::table( array( 'IP', __( 'Tag', 'visitorlens' ), __( 'Note', 'visitorlens' ), '' ), $rows ); // phpcs:ignore
		echo '</div>';
		self::foot();
	}

	/* ------------------------------------------------------------------ */
	/* admin-post handlers                                                 */
	/* ------------------------------------------------------------------ */

	public static function back( $page, $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_save_segment() {
		self::guard();
		check_admin_referer( 'vl_save_seg' );
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$f    = isset( $_POST['filters'] ) ? json_decode( wp_unslash( $_POST['filters'] ), true ) : array(); // phpcs:ignore
		$f    = VL_Stats::clean_filters( $f );
		$back = isset( $_POST['back'] ) ? sanitize_key( wp_unslash( $_POST['back'] ) ) : 'visitorlens';
		if ( $name && $f ) {
			$segs                         = self::segments();
			$id                           = substr( md5( $name . microtime() ), 0, 10 );
			$segs[ $id ]                  = array( 'name' => mb_substr( $name, 0, 60 ), 'filters' => $f );
			update_user_meta( get_current_user_id(), 'vl_segments', array_slice( $segs, -30, null, true ) );
			self::back( $back, array( 'vl_segment' => $id, 'vl_notice' => 'saved' ) );
		}
		self::back( $back );
	}

	public static function handle_delete_segment() {
		self::guard();
		check_admin_referer( 'vl_del_seg' );
		$id   = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : '';
		$back = isset( $_GET['back'] ) ? sanitize_key( wp_unslash( $_GET['back'] ) ) : 'visitorlens';
		$segs = self::segments();
		unset( $segs[ $id ] );
		update_user_meta( get_current_user_id(), 'vl_segments', $segs );
		self::back( $back );
	}

	public static function handle_export_csv() {
		self::guard();
		check_admin_referer( 'vl_export' );
		self::ctx();
		$data = VL_Stats::sessions( self::$r, self::$f, 50000, 0 );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=visitorlens-' . gmdate( 'Ymd-His' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'id', 'started', 'last_seen', 'ip', 'ip_tag', 'visitor_id', 'new_visitor', 'country_code', 'country', 'region', 'city', 'browser', 'os', 'device', 'language', 'screen', 'source_type', 'referrer_domain', 'search_engine', 'keyword', 'utm_source', 'utm_medium', 'utm_campaign', 'entry_url', 'exit_url', 'pageviews', 'events', 'duration_s', 'bounce' ) );
		foreach ( $data['rows'] as $s ) {
			$vals = array( $s['id'], $s['started'], $s['last_seen'], $s['ip'], $s['ip_tag'], $s['visitor_id'], $s['is_new_visitor'], $s['country_code'], $s['country'], $s['region'], $s['city'], trim( $s['browser'] . ' ' . $s['browser_version'] ), trim( $s['os'] . ' ' . $s['os_version'] ), $s['device_type'], $s['language'], $s['screen'], $s['referrer_type'], $s['referrer_domain'], $s['search_engine'], $s['search_keyword'], $s['utm_source'], $s['utm_medium'], $s['utm_campaign'], $s['entry_url'], $s['exit_url'], $s['pageviews'], $s['events'], $s['duration'], $s['is_bounce'] );
			// Neutralise spreadsheet formula injection.
			foreach ( $vals as &$v ) {
				if ( is_string( $v ) && '' !== $v && in_array( $v[0], array( '=', '+', '-', '@' ), true ) ) {
					$v = "'" . $v;
				}
			}
			unset( $v );
			fputcsv( $out, $vals );
		}
		fclose( $out ); // phpcs:ignore
		exit;
	}

	public static function handle_save_tag() {
		self::guard();
		check_admin_referer( 'vl_save_tag' );
		global $wpdb;
		$ip   = isset( $_POST['ip'] ) ? sanitize_text_field( wp_unslash( $_POST['ip'] ) ) : '';
		$tag  = isset( $_POST['tag'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['tag'] ) ), 0, 100 ) : '';
		$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$sid  = isset( $_POST['session'] ) ? absint( $_POST['session'] ) : 0;
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			if ( '' === $tag ) {
				$wpdb->delete( VL_DB::t( 'ip_tags' ), array( 'ip' => $ip ) );
			} else {
				$wpdb->replace( VL_DB::t( 'ip_tags' ), array( 'ip' => $ip, 'tag' => $tag, 'note' => $note, 'created' => current_time( 'mysql' ) ) );
			}
		}
		self::back( 'vl-visitors', array( 'vl_session' => $sid, 'vl_notice' => 'saved' ) );
	}

	public static function handle_delete_tag() {
		self::guard( 'manage_options' );
		check_admin_referer( 'vl_del_tag' );
		global $wpdb;
		$wpdb->delete( VL_DB::t( 'ip_tags' ), array( 'id' => isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0 ) );
		self::back( 'vl-settings' );
	}

	public static function handle_purge() {
		self::guard( 'manage_options' );
		check_admin_referer( 'vl_purge' );
		VL_DB::truncate_all();
		self::back( 'vl-settings', array( 'vl_notice' => 'purged' ) );
	}
}
