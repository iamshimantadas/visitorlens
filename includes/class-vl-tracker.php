<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-end tracking: enqueues the JS beacon and handles the collector endpoint.
 * JS based, so it keeps working behind page caches (WP Rocket, LiteSpeed, Cloudflare ...).
 */
class VL_Tracker {

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'wp_ajax_nopriv_vl_collect', array( __CLASS__, 'ajax' ) );
		add_action( 'wp_ajax_vl_collect', array( __CLASS__, 'ajax' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Front-end                                                           */
	/* ------------------------------------------------------------------ */

	public static function enqueue() {
		if ( ! VL_Settings::get( 'enabled' ) || is_preview() || is_customize_preview() ) {
			return;
		}
		$uid = get_current_user_id();
		if ( $uid && self::role_excluded( $uid ) ) {
			return;
		}

		wp_enqueue_script( 'vl-tracker', VL_URL . 'assets/js/tracker.js', array(), VL_VERSION, true );

		$ajax = ( 'ajax' === VL_Settings::get( 'endpoint' ) );
		$cfg  = array(
			'url'    => $ajax ? admin_url( 'admin-ajax.php?action=vl_collect' ) : rest_url( 'visitorlens/v1/collect' ),
			'pid'    => is_singular() ? (int) get_queried_object_id() : 0,
			'sq'     => ( is_search() && VL_Settings::get( 'track_search' ) ) ? mb_substr( get_search_query( false ), 0, 150 ) : '',
			'cookieless' => (bool) VL_Settings::get( 'cookieless' ),
			'dnt'    => (bool) VL_Settings::get( 'respect_dnt' ),
			'scroll' => (bool) VL_Settings::get( 'track_scroll' ),
			'ck'     => (bool) VL_Settings::get( 'track_clicks' ),
			'dl'     => (bool) VL_Settings::get( 'track_downloads' ),
			'ex'     => array_values( array_filter( explode( ',', VL_Settings::get( 'download_exts' ) ) ) ),
		);
		$cfg = apply_filters( 'vl_tracker_config', $cfg );
		wp_add_inline_script( 'vl-tracker', 'window.VL_CONFIG=' . wp_json_encode( $cfg ) . ';', 'before' );
	}

	public static function role_excluded( $user_id ) {
		$excluded = (array) VL_Settings::get( 'exclude_roles', array() );
		if ( ! $excluded ) {
			return false;
		}
		$user = get_userdata( $user_id );
		return $user && array_intersect( (array) $user->roles, $excluded );
	}

	/* ------------------------------------------------------------------ */
	/* Endpoints                                                           */
	/* ------------------------------------------------------------------ */

	public static function register_routes() {
		register_rest_route(
			'visitorlens/v1',
			'/collect',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_collect' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function rest_collect( $request ) {
		$data = json_decode( $request->get_body(), true );
		if ( ! is_array( $data ) ) {
			$data = $request->get_params();
		}
		$res = self::process( $data );
		nocache_headers();
		return new WP_REST_Response( $res ? $res : array( 'ok' => 0 ), 200 );
	}

	public static function ajax() {
		$raw  = file_get_contents( 'php://input' );
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			$data = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		$res = self::process( $data );
		nocache_headers();
		wp_send_json( $res ? $res : array( 'ok' => 0 ) );
	}

	/* ------------------------------------------------------------------ */
	/* Core collector                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * @param array $d Raw payload.
	 * @return array|null
	 */
	public static function process( $d ) {
		global $wpdb;

		if ( ! VL_Settings::get( 'enabled' ) ) {
			return null;
		}
		$type = isset( $d['t'] ) ? (string) $d['t'] : '';
		if ( ! in_array( $type, array( 'pv', 'pg', 'ev' ), true ) ) {
			return null;
		}

		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
		$is_bot = VL_UserAgent::is_bot( $ua );
		if ( $is_bot && VL_Settings::get( 'exclude_bots' ) ) {
			return null;
		}
		if ( VL_Settings::get( 'respect_dnt' ) && isset( $_SERVER['HTTP_DNT'] ) && '1' === $_SERVER['HTTP_DNT'] ) {
			return null;
		}

		$ip = self::client_ip();
		if ( self::ip_excluded( $ip ) ) {
			return null;
		}

		// Logged-in user detection without nonce (cookie only) so it also works for REST.
		$uid = (int) wp_validate_auth_cookie( '', 'logged_in' );
		if ( $uid && self::role_excluded( $uid ) ) {
			return null;
		}

		// Visitor ID.
		if ( VL_Settings::get( 'cookieless' ) ) {
			$vid = md5( wp_salt( 'auth' ) . gmdate( 'Y-m-d' ) . $ip . $ua );
		} else {
			$vid = isset( $d['v'] ) ? strtolower( (string) $d['v'] ) : '';
			if ( ! preg_match( '/^[a-f0-9]{32}$/', $vid ) ) {
				return null;
			}
		}

		$now_ts = current_time( 'timestamp' );
		$now    = gmdate( 'Y-m-d H:i:s', $now_ts );

		if ( 'pv' === $type || 'ev' === $type ) {
			if ( ! self::rate_ok( $ip ) ) {
				return null;
			}
		}

		switch ( $type ) {
			case 'pv':
				return self::handle_pageview( $d, $vid, $ip, $ua, $uid, $is_bot, $now, $now_ts );
			case 'pg':
				return self::handle_ping( $d, $vid, $now, $now_ts );
			case 'ev':
				return self::handle_event( $d, $vid, $now, $now_ts );
		}
		return null;
	}

	private static function handle_pageview( $d, $vid, $ip, $ua, $uid, $is_bot, $now, $now_ts ) {
		global $wpdb;
		$sessions = VL_DB::t( 'sessions' );
		$hits     = VL_DB::t( 'hits' );

		$u = isset( $d['u'] ) ? (string) $d['u'] : '';
		if ( '' === $u || '/' !== $u[0] ) {
			return null;
		}
		$u    = mb_substr( $u, 0, 500 );
		$path = mb_substr( (string) strtok( $u, '?#' ), 0, 190 );
		if ( ! $path ) {
			$path = '/';
		}
		if ( self::path_excluded( $path ) ) {
			return null;
		}
		$query = (string) wp_parse_url( $u, PHP_URL_QUERY );
		$qvars = array();
		if ( $query ) {
			parse_str( $query, $qvars );
		}

		// Post context is derived server-side from the post ID (never trust the client).
		$pid = isset( $d['pid'] ) ? absint( $d['pid'] ) : 0;
		list( $post_type, $author, $terms, $title ) = self::post_context( $pid );
		if ( '' === $title ) {
			$title = isset( $d['ti'] ) ? mb_substr( sanitize_text_field( (string) $d['ti'] ), 0, 255 ) : '';
		}
		if ( ! $post_type ) {
			$pid = 0;
		}

		$site_host = VL_Referrer::host_of( home_url() );
		$ref_raw   = isset( $d['r'] ) ? mb_substr( (string) $d['r'], 0, 500 ) : '';
		$ref_raw   = ( 0 === strpos( $ref_raw, 'android-app://' ) ) ? preg_replace( '/[^\w.\/:-]/', '', $ref_raw ) : esc_url_raw( $ref_raw );
		$ref       = VL_Referrer::classify( $ref_raw, $site_host );

		$from_path = '';
		if ( 'internal' === $ref['type'] ) {
			$from_path = mb_substr( (string) wp_parse_url( $ref_raw, PHP_URL_PATH ), 0, 190 );
			if ( '' === $from_path ) {
				$from_path = '/';
			}
		}

		// Find / create session.
		$timeout = (int) VL_Settings::get( 'session_timeout', 30 ) * 60;
		$last    = $wpdb->get_row( $wpdb->prepare( "SELECT id, started, last_seen, pageviews FROM {$sessions} WHERE visitor_id = %s ORDER BY id DESC LIMIT 1", $vid ) );
		$session_id = 0;
		$is_new_session = true;
		if ( $last && ( $now_ts - strtotime( $last->last_seen ) ) <= $timeout ) {
			$session_id     = (int) $last->id;
			$is_new_session = false;
		}

		if ( $is_new_session ) {
			$geo = VL_Geo::lookup( $ip );
			if ( '' === $geo['country_code'] && ! empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) && preg_match( '/^[A-Za-z]{2}$/', $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) {
				$geo['country_code'] = strtoupper( $_SERVER['HTTP_CF_IPCOUNTRY'] );
			}

			$parsed = VL_UserAgent::parse( $ua );

			$utm_source   = isset( $qvars['utm_source'] ) && is_string( $qvars['utm_source'] ) ? mb_substr( sanitize_text_field( $qvars['utm_source'] ), 0, 100 ) : '';
			$utm_medium   = isset( $qvars['utm_medium'] ) && is_string( $qvars['utm_medium'] ) ? mb_substr( sanitize_text_field( $qvars['utm_medium'] ), 0, 100 ) : '';
			$utm_campaign = isset( $qvars['utm_campaign'] ) && is_string( $qvars['utm_campaign'] ) ? mb_substr( sanitize_text_field( $qvars['utm_campaign'] ), 0, 100 ) : '';

			$rtype = $ref['type'];
			$rdom  = $ref['domain'];
			if ( 'internal' === $rtype ) { // Session expired while browsing the site.
				$rtype = 'direct';
				$rdom  = '';
			}
			if ( 'direct' === $rtype && ( $utm_source || $utm_medium ) ) {
				$rtype = 'campaign';
				$rdom  = $utm_source;
			}

			$lang = isset( $d['l'] ) ? sanitize_text_field( (string) $d['l'] ) : '';
			if ( '' === $lang && ! empty( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) {
				$lang = substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ), 0, 5 );
			}
			$lang = mb_substr( $lang, 0, 12 );

			$sw = isset( $d['sw'] ) ? absint( $d['sw'] ) : 0;
			$sh = isset( $d['sh'] ) ? absint( $d['sh'] ) : 0;

			$row = array(
				'visitor_id'      => $vid,
				'ip'              => self::maybe_anonymize( $ip ),
				'user_id'         => $uid,
				'started'         => $now,
				'last_seen'       => $now,
				'is_new_visitor'  => $last ? 0 : 1,
				'entry_url'       => $u,
				'exit_url'        => $u,
				'referrer'        => ( 'internal' === $ref['type'] ) ? '' : $ref_raw,
				'referrer_domain' => $rdom,
				'referrer_type'   => $rtype,
				'search_engine'   => ( 'search' === $ref['type'] || 'social' === $ref['type'] ) ? $ref['engine'] : '',
				'search_keyword'  => $ref['keyword'],
				'utm_source'      => $utm_source,
				'utm_medium'      => $utm_medium,
				'utm_campaign'    => $utm_campaign,
				'country_code'    => $geo['country_code'],
				'country'         => $geo['country'],
				'region'          => $geo['region'],
				'city'            => $geo['city'],
				'lat'             => $geo['lat'],
				'lon'             => $geo['lon'],
				'timezone'        => $geo['timezone'] ? $geo['timezone'] : ( isset( $d['tz'] ) ? mb_substr( sanitize_text_field( (string) $d['tz'] ), 0, 60 ) : '' ),
				'isp'             => $geo['isp'],
				'browser'         => $parsed['browser'],
				'browser_version' => $parsed['browser_version'],
				'os'              => $parsed['os'],
				'os_version'      => $parsed['os_version'],
				'device_type'     => $parsed['device_type'],
				'language'        => $lang,
				'screen'          => ( $sw && $sh && $sw < 20000 && $sh < 20000 ) ? $sw . 'x' . $sh : '',
				'pixel_ratio'     => isset( $d['dpr'] ) && is_numeric( $d['dpr'] ) ? (string) round( (float) $d['dpr'], 1 ) : '',
				'cores'           => isset( $d['cr'] ) ? min( 512, absint( $d['cr'] ) ) : 0,
				'memory'          => isset( $d['mem'] ) && is_numeric( $d['mem'] ) ? (string) (float) $d['mem'] : '',
				'connection_type' => isset( $d['cn'] ) ? mb_substr( sanitize_key( (string) $d['cn'] ), 0, 20 ) : '',
				'user_agent'      => $ua,
				'pageviews'       => 0,
				'events'          => 0,
				'duration'        => 0,
				'is_bounce'       => 1,
				'is_bot'          => $is_bot ? 1 : 0,
			);
			$wpdb->insert( $sessions, $row );
			$session_id = (int) $wpdb->insert_id;
			if ( ! $session_id ) {
				return null;
			}
		}

		$wpdb->insert(
			$hits,
			array(
				'session_id'   => $session_id,
				'visitor_id'   => $vid,
				'ts'           => $now,
				'path'         => $path,
				'url'          => $u,
				'title'        => $title,
				'post_id'      => $pid,
				'post_type'    => $post_type,
				'author_id'    => $author,
				'terms'        => $terms,
				'from_path'    => $from_path,
				'is_entry'     => $is_new_session ? 1 : 0,
			)
		);
		$hit_id = (int) $wpdb->insert_id;

		if ( $is_new_session ) {
			$wpdb->query(
				$wpdb->prepare( "UPDATE {$sessions} SET pageviews = 1, entry_hit_id = %d, exit_hit_id = %d WHERE id = %d", $hit_id, $hit_id, $session_id )
			);
		} else {
			$dur = max( 0, $now_ts - strtotime( $last->started ) );
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$sessions} SET pageviews = pageviews + 1, is_bounce = 0, last_seen = %s, exit_hit_id = %d, exit_url = %s, duration = %d WHERE id = %d",
					$now,
					$hit_id,
					$u,
					$dur,
					$session_id
				)
			);
		}

		// Internal site search term.
		if ( ! empty( $d['sq'] ) && VL_Settings::get( 'track_search' ) ) {
			$wpdb->insert(
				VL_DB::t( 'events' ),
				array(
					'session_id' => $session_id,
					'hit_id'     => $hit_id,
					'visitor_id' => $vid,
					'ts'         => $now,
					'type'       => 'search',
					'name'       => mb_substr( sanitize_text_field( (string) $d['sq'] ), 0, 190 ),
					'value'      => '',
					'path'       => $path,
				)
			);
		}

		return array( 'ok' => 1, 'h' => $hit_id, 's' => $session_id );
	}

	private static function handle_ping( $d, $vid, $now, $now_ts ) {
		global $wpdb;
		$hit_id = isset( $d['h'] ) ? absint( $d['h'] ) : 0;
		if ( ! $hit_id ) {
			return null;
		}
		$hits = VL_DB::t( 'hits' );
		$hit  = $wpdb->get_row( $wpdb->prepare( "SELECT id, session_id FROM {$hits} WHERE id = %d AND visitor_id = %s", $hit_id, $vid ) );
		if ( ! $hit ) {
			return null;
		}
		$top = isset( $d['top'] ) ? min( 14400, absint( $d['top'] ) ) : 0;
		$sc  = isset( $d['sc'] ) ? min( 100, absint( $d['sc'] ) ) : 0;

		$wpdb->query( $wpdb->prepare( "UPDATE {$hits} SET time_on_page = GREATEST(time_on_page, %d), scroll_depth = GREATEST(scroll_depth, %d) WHERE id = %d", $top, $sc, $hit_id ) );

		$sessions = VL_DB::t( 'sessions' );
		$started  = $wpdb->get_var( $wpdb->prepare( "SELECT started FROM {$sessions} WHERE id = %d", $hit->session_id ) );
		if ( $started ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$sessions} SET last_seen = %s, duration = %d WHERE id = %d",
					$now,
					max( 0, $now_ts - strtotime( $started ) ),
					$hit->session_id
				)
			);
		}
		return array( 'ok' => 1 );
	}

	private static function handle_event( $d, $vid, $now, $now_ts ) {
		global $wpdb;
		$sessions = VL_DB::t( 'sessions' );
		$hits     = VL_DB::t( 'hits' );

		$allowed = array( 'click', 'download', 'outbound', 'mailto', 'tel', 'custom' );
		$ety     = isset( $d['ty'] ) && in_array( $d['ty'], $allowed, true ) ? $d['ty'] : 'custom';
		$name    = isset( $d['n'] ) ? mb_substr( sanitize_text_field( (string) $d['n'] ), 0, 190 ) : '';
		$value   = isset( $d['val'] ) ? mb_substr( sanitize_text_field( (string) $d['val'] ), 0, 500 ) : '';
		if ( '' === $name ) {
			return null;
		}

		$hit_id = isset( $d['h'] ) ? absint( $d['h'] ) : 0;
		$sid    = 0;
		$path   = '';
		if ( $hit_id ) {
			$hit = $wpdb->get_row( $wpdb->prepare( "SELECT session_id, path FROM {$hits} WHERE id = %d AND visitor_id = %s", $hit_id, $vid ) );
			if ( $hit ) {
				$sid  = (int) $hit->session_id;
				$path = $hit->path;
			}
		}
		if ( ! $sid ) {
			$timeout = (int) VL_Settings::get( 'session_timeout', 30 ) * 60;
			$last    = $wpdb->get_row( $wpdb->prepare( "SELECT id, last_seen, exit_hit_id FROM {$sessions} WHERE visitor_id = %s ORDER BY id DESC LIMIT 1", $vid ) );
			if ( ! $last || ( $now_ts - strtotime( $last->last_seen ) ) > $timeout ) {
				return null;
			}
			$sid    = (int) $last->id;
			$hit_id = (int) $last->exit_hit_id;
			if ( $hit_id ) {
				$path = (string) $wpdb->get_var( $wpdb->prepare( "SELECT path FROM {$hits} WHERE id = %d", $hit_id ) );
			}
		}

		$wpdb->insert(
			VL_DB::t( 'events' ),
			array(
				'session_id' => $sid,
				'hit_id'     => $hit_id,
				'visitor_id' => $vid,
				'ts'         => $now,
				'type'       => $ety,
				'name'       => $name,
				'value'      => $value,
				'path'       => $path,
			)
		);
		$wpdb->query( $wpdb->prepare( "UPDATE {$sessions} SET events = events + 1, is_bounce = 0, last_seen = %s WHERE id = %d", $now, $sid ) );
		return array( 'ok' => 1 );
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	/** @return array [post_type, author_id, terms, title] */
	private static function post_context( $pid ) {
		if ( ! $pid ) {
			return array( '', 0, '', '' );
		}
		$post = get_post( $pid );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return array( '', 0, '', '' );
		}
		$bits = array();
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $tax ) {
			if ( empty( $tax->public ) ) {
				continue;
			}
			$list = get_the_terms( $pid, $tax->name );
			if ( is_array( $list ) ) {
				foreach ( array_slice( $list, 0, 6 ) as $term ) {
					$bits[] = $tax->name . ':' . $term->slug;
				}
			}
		}
		$terms = mb_substr( implode( '|', $bits ), 0, 255 );
		// Never leave a cut-off pair at the end.
		if ( mb_strlen( implode( '|', $bits ) ) > 255 ) {
			$terms = mb_substr( $terms, 0, (int) mb_strrpos( $terms, '|' ) );
		}
		return array( $post->post_type, (int) $post->post_author, $terms, mb_substr( wp_strip_all_tags( get_the_title( $post ) ), 0, 255 ) );
	}

	public static function client_ip() {
		$header = VL_Settings::get( 'ip_header', 'REMOTE_ADDR' );
		$cands  = array();
		if ( ! empty( $_SERVER[ $header ] ) ) {
			$cands = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) );
		}
		if ( 'REMOTE_ADDR' !== $header && empty( $cands ) && ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$cands = array( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) );
		}
		foreach ( $cands as $c ) {
			$c = trim( $c );
			if ( filter_var( $c, FILTER_VALIDATE_IP ) ) {
				return $c;
			}
		}
		return '0.0.0.0';
	}

	private static function maybe_anonymize( $ip ) {
		if ( ! VL_Settings::get( 'anonymize_ip' ) ) {
			return $ip;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return preg_replace( '/\.\d+$/', '.0', $ip );
		}
		$bin = inet_pton( $ip );
		if ( false === $bin ) {
			return $ip;
		}
		return inet_ntop( substr( $bin, 0, 6 ) . str_repeat( "\0", 10 ) );
	}

	public static function rate_ok( $ip ) {
		$key = 'vl_rl_' . substr( md5( $ip ), 0, 16 );
		$n   = (int) get_transient( $key );
		if ( $n >= 120 ) {
			return false;
		}
		set_transient( $key, $n + 1, 60 );
		return true;
	}

	private static function path_excluded( $path ) {
		$lines = preg_split( '/\r?\n/', (string) VL_Settings::get( 'exclude_paths', '' ) );
		foreach ( $lines as $l ) {
			$l = trim( $l );
			if ( '' !== $l && 0 === strpos( $path, $l ) ) {
				return true;
			}
		}
		return false;
	}

	public static function ip_excluded( $ip ) {
		$lines = preg_split( '/\r?\n/', (string) VL_Settings::get( 'exclude_ips', '' ) );
		foreach ( $lines as $l ) {
			$l = trim( $l );
			if ( '' === $l ) {
				continue;
			}
			if ( false !== strpos( $l, '/' ) ) {
				if ( self::cidr_match( $ip, $l ) ) {
					return true;
				}
			} elseif ( false !== strpos( $l, '*' ) ) {
				if ( fnmatch( $l, $ip ) ) {
					return true;
				}
			} elseif ( $l === $ip ) {
				return true;
			}
		}
		return false;
	}

	public static function cidr_match( $ip, $cidr ) {
		list( $subnet, $bits ) = array_pad( explode( '/', $cidr, 2 ), 2, null );
		$ipb = @inet_pton( $ip );
		$sb  = @inet_pton( trim( $subnet ) );
		if ( false === $ipb || false === $sb || strlen( $ipb ) !== strlen( $sb ) ) {
			return false;
		}
		$bits = ( null === $bits ) ? strlen( $ipb ) * 8 : max( 0, min( strlen( $ipb ) * 8, (int) $bits ) );
		$full = intdiv( $bits, 8 );
		if ( substr( $ipb, 0, $full ) !== substr( $sb, 0, $full ) ) {
			return false;
		}
		$rem = $bits % 8;
		if ( $rem ) {
			$mask = ( 0xFF << ( 8 - $rem ) ) & 0xFF;
			return ( ord( $ipb[ $full ] ) & $mask ) === ( ord( $sb[ $full ] ) & $mask );
		}
		return true;
	}
}
