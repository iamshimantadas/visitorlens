<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gathers signals and writes verdicts.
 *
 * Write budget: the browser script sends at most two small reports per page view (and stops after
 * three per tab); the server merges them into ONE row per session and skips the UPDATE when nothing changed.
 * Sessions that never reported are judged once by the cron job from data the core already stored.
 */
class VLQ_Collector {

	const MAX_IDLE = 21600;

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'vl_q_cron', array( __CLASS__, 'finalize' ) );

		add_action( 'init', array( __CLASS__, 'maybe_trap' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'note_signed_request' ), 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 30 );
		add_action( 'wp_footer', array( __CLASS__, 'trap_link' ), 99 );
		add_filter( 'robots_txt', array( __CLASS__, 'robots' ), 20 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_ajax_nopriv_vl_quality', array( __CLASS__, 'ajax' ) );
		add_action( 'wp_ajax_vl_quality', array( __CLASS__, 'ajax' ) );
	}

	public static function schedules( $s ) {
		$s['vl_q_quarter'] = array( 'interval' => 900, 'display' => 'Every 15 minutes (VisitorLens)' );
		return $s;
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	private static function ua() {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
	}

	private static function on() {
		return VL_Settings::get( 'enabled' ) && VLQ_Settings::get( 'enabled' );
	}

	private static function trap_token() {
		return substr( wp_hash( 'vlq-trap' ), 0, 12 );
	}

	private static function pkey( $ip, $ua ) {
		return 'vlq_p_' . substr( md5( $ip . '|' . $ua ), 0, 20 );
	}

	/* ------------------------------------------------------------------ */
	/* Honeypot + signed-request notes (page requests)                    */
	/* ------------------------------------------------------------------ */

	public static function robots( $out ) {
		if ( self::on() && VLQ_Settings::get( 'honeypot' ) ) {
			$out .= "\n# VisitorLens honeypot: well-behaved crawlers must not follow this.\nUser-agent: *\nDisallow: /*?vl-trap=\n";
		}
		return $out;
	}

	public static function trap_link() {
		if ( ! self::on() || ! VLQ_Settings::get( 'honeypot' ) || is_user_logged_in() || is_feed() || is_embed() ) {
			return;
		}
		// Off-screen, not focusable and hidden from assistive technology: people never meet it.
		echo '<a href="' . esc_url( add_query_arg( 'vl-trap', self::trap_token(), home_url( '/' ) ) ) . '" rel="nofollow noindex" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden">&nbsp;</a>';
	}

	public static function maybe_trap() {
		if ( ! isset( $_GET['vl-trap'] ) || is_admin() ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$tok = sanitize_text_field( wp_unslash( $_GET['vl-trap'] ) ); // phpcs:ignore
		if ( ! self::on() || ! VLQ_Settings::get( 'honeypot' ) || ! hash_equals( self::trap_token(), $tok ) ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			$ip = VL_Tracker::client_ip();
			if ( '0.0.0.0' !== $ip && ! VL_Tracker::ip_excluded( $ip ) ) {
				global $wpdb;
				$now = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) );
				$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . VLQ_DB::t( 'quality_ips' ) . ' (ip, reason, ua, first_seen, last_seen, hits) VALUES (%s, %s, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen), hits = hits + 1, ua = VALUES(ua)', $ip, 'trap', mb_substr( self::ua(), 0, 120 ), $now, $now ) );
			}
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'OK';
		exit;
	}

	/** Requests that carry signed-agent headers are noted briefly so the later browser report can use them. */
	public static function note_signed_request() {
		if ( ! self::on() || is_user_logged_in() || empty( $_SERVER['HTTP_SIGNATURE_AGENT'] ) ) {
			return;
		}
		$ip = VL_Tracker::client_ip();
		$v  = VLQ_Signatures::vendor_from_signature_agent( sanitize_text_field( wp_unslash( $_SERVER['HTTP_SIGNATURE_AGENT'] ) ) );
		set_transient( self::pkey( $ip, self::ua() ), array( 'vendor' => $v ), HOUR_IN_SECONDS );
	}

	/* ------------------------------------------------------------------ */
	/* Browser script                                                      */
	/* ------------------------------------------------------------------ */

	public static function enqueue() {
		if ( ! self::on() || is_preview() || is_customize_preview() || ! wp_script_is( 'vl-tracker', 'enqueued' ) ) {
			return;
		}
		$ajax = ( 'ajax' === VL_Settings::get( 'endpoint' ) );
		wp_enqueue_script( 'vl-quality', VLQ_Loader::url() . 'assets/quality.js', array( 'vl-tracker' ), VLQ_Loader::VERSION, true );
		wp_add_inline_script( 'vl-quality', 'window.VL_Q=' . wp_json_encode( array(
			'url' => $ajax ? admin_url( 'admin-ajax.php?action=vl_quality' ) : rest_url( 'visitorlens/v1/quality' ),
		) ) . ';', 'before' );
	}

	public static function routes() {
		register_rest_route( 'visitorlens/v1', '/quality', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest' ),
			'permission_callback' => '__return_true',
		) );
	}

	public static function rest( $request ) {
		$d = json_decode( $request->get_body(), true );
		nocache_headers();
		return new WP_REST_Response( self::collect( is_array( $d ) ? $d : array() ), 200 );
	}

	public static function ajax() {
		$d = json_decode( file_get_contents( 'php://input' ), true );
		nocache_headers();
		wp_send_json( self::collect( is_array( $d ) ? $d : array() ) );
	}

	/** Allowed client measurements (all integers, clamped). */
	private static function clean_client( $d ) {
		$keys = array( 'w', 'lg', 'gl', 'sw', 'sh', 'ch', 'pl', 'tp', 'ev', 'ix', 'mv', 'tc', 'ck', 'cm', 'ln', 'tf', 'vs' );
		$c    = array();
		foreach ( $keys as $k ) {
			if ( isset( $d[ $k ] ) && is_numeric( $d[ $k ] ) ) {
				$c[ $k ] = max( -1, min( 1000000, (int) $d[ $k ] ) );
			}
		}
		return $c;
	}

	private static function collect( $d ) {
		global $wpdb;
		if ( ! self::on() ) {
			return array( 'ok' => 0 );
		}
		if ( VL_Settings::get( 'respect_dnt' ) && isset( $_SERVER['HTTP_DNT'] ) && '1' === $_SERVER['HTTP_DNT'] ) {
			return array( 'ok' => 0 );
		}
		$ip = VL_Tracker::client_ip();
		if ( VL_Tracker::ip_excluded( $ip ) || ! VL_Tracker::rate_ok( $ip ) ) {
			return array( 'ok' => 0 );
		}
		$uid = (int) wp_validate_auth_cookie( '', 'logged_in' );
		if ( $uid && VL_Tracker::role_excluded( $uid ) ) {
			return array( 'ok' => 0 );
		}
		$ua = self::ua();

		if ( VL_Settings::get( 'cookieless' ) ) {
			$vid = md5( wp_salt( 'auth' ) . gmdate( 'Y-m-d' ) . $ip . $ua );
		} else {
			$vid = isset( $d['v'] ) ? strtolower( (string) $d['v'] ) : '';
			if ( ! preg_match( '/^[a-f0-9]{32}$/', $vid ) ) {
				return array( 'ok' => 0 );
			}
		}
		$sess = $wpdb->get_row( $wpdb->prepare( 'SELECT id, isp, last_seen FROM ' . VLQ_DB::t( 'sessions' ) . ' WHERE visitor_id = %s ORDER BY id DESC LIMIT 1', $vid ), ARRAY_A );
		if ( ! $sess || ( current_time( 'timestamp' ) - strtotime( $sess['last_seen'] ) ) > self::MAX_IDLE ) {
			return array( 'ok' => 0, 'retry' => 1 ); // core pageview not stored yet.
		}
		$sid = (int) $sess['id'];

		$c     = self::clean_client( $d );
		$flags = VLQ_Scorer::derive( $c, array(
			'ua'          => $ua,
			'accept_lang' => ! empty( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ),
			'sec_fetch'   => ! empty( $_SERVER['HTTP_SEC_FETCH_SITE'] ),
			'isp'         => $sess['isp'],
			'logged_in'   => (bool) $uid,
		) );

		list( $hf, $hard, $vendor ) = self::identity_flags( $ua, $ip );
		$flags |= $hf;

		return self::store( $sid, $flags, $hard, $vendor, isset( $c['ix'] ) ? (int) $c['ix'] : 0, isset( $c['tf'] ) && $c['tf'] >= 0 ? (int) $c['tf'] : 0, 'js', false );
	}

	/**
	 * Identification signals that do not depend on browser measurements.
	 *
	 * @return array{0:int,1:array,2:string} flags, hard class hints, vendor
	 */
	private static function identity_flags( $ua, $ip ) {
		global $wpdb;
		$flags  = 0;
		$hard   = array();
		$vendor = '';

		$ai = VLQ_Signatures::match_ai( $ua, VLQ_Settings::custom() );
		if ( $ai ) {
			$flags |= VLQ_Scorer::F_AI_UA;
			$vendor = $ai['vendor'];
			$hard[ 'agent' === $ai['type'] ? 'agent' : 'bot' ] = true;
		}
		$bot = VL_Bots::identify( $ua );
		if ( $bot && ! $ai ) {
			$flags |= VLQ_Scorer::F_DECLARED_BOT;
			$vendor = $bot['name'];
			$hard['bot'] = true;
		}
		$sig = get_transient( self::pkey( $ip, $ua ) );
		if ( is_array( $sig ) ) {
			$flags |= VLQ_Scorer::F_SIGNED_AGENT;
			if ( '' === $vendor && ! empty( $sig['vendor'] ) ) {
				$vendor = $sig['vendor'];
			}
		}
		$trap = $wpdb->get_var( $wpdb->prepare( 'SELECT last_seen FROM ' . VLQ_DB::t( 'quality_ips' ) . " WHERE ip = %s AND reason = 'trap'", $ip ) );
		if ( $trap && ( current_time( 'timestamp' ) - strtotime( $trap ) ) < DAY_IN_SECONDS ) {
			$flags |= VLQ_Scorer::F_TRAP;
		}
		return array( $flags, $hard, mb_substr( $vendor, 0, 40 ) );
	}

	/**
	 * Merge into the single row of the session. Suspicious flags are sticky; "no interaction" is
	 * dropped as soon as any report of the session saw interaction.
	 */
	private static function store( $sid, $flags, $hard, $vendor, $ix, $tfi, $src, $fin ) {
		global $wpdb;
		$t   = VLQ_DB::t( 'quality' );
		$now = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) );
		$old = $wpdb->get_row( $wpdb->prepare( "SELECT class, score, vendor, flags, src, fin, ix, tfi FROM {$t} WHERE session_id = %d", $sid ), ARRAY_A );

		if ( $old ) {
			$flags  |= (int) $old['flags'];
			$ix      = max( $ix, (int) $old['ix'] );
			$tfi     = $tfi ? ( (int) $old['tfi'] ? min( $tfi, (int) $old['tfi'] ) : $tfi ) : (int) $old['tfi'];
			$vendor  = '' !== $vendor ? $vendor : (string) $old['vendor'];
			$src     = ( 'js' === $old['src'] ) ? 'js' : $src;
			$fin     = $fin || (int) $old['fin'];
			if ( empty( $hard ) && in_array( $old['class'], array( 'agent', 'bot' ), true ) ) {
				$hard[ $old['class'] ] = true; // identification stays sticky across reports.
			}
		}
		if ( $ix > 0 ) {
			$flags &= ~VLQ_Scorer::F_NO_INTERACT;
		}
		$e = VLQ_Scorer::evaluate( $flags, $hard );

		if ( $old && $old['class'] === $e['class'] && (int) $old['score'] === $e['score'] && (int) $old['flags'] === (int) $flags && $old['vendor'] === $vendor && $old['src'] === $src && (int) $old['fin'] === (int) $fin && (int) $old['ix'] === $ix ) {
			return array( 'ok' => 1 ); // nothing changed: no write.
		}
		if ( $old ) {
			$wpdb->update( $t, array( 'upd' => $now, 'class' => $e['class'], 'score' => $e['score'], 'vendor' => $vendor, 'flags' => $flags, 'src' => $src, 'fin' => $fin ? 1 : 0, 'ix' => min( 65535, $ix ), 'tfi' => $tfi ), array( 'session_id' => $sid ) );
		} else {
			$wpdb->insert( $t, array( 'session_id' => $sid, 'ts' => $now, 'upd' => $now, 'class' => $e['class'], 'score' => $e['score'], 'vendor' => $vendor, 'flags' => $flags, 'src' => $src, 'fin' => $fin ? 1 : 0, 'ix' => min( 65535, $ix ), 'tfi' => $tfi ) );
		}
		return array( 'ok' => 1 );
	}

	/* ------------------------------------------------------------------ */
	/* Cron: judge sessions from stored data                               */
	/* ------------------------------------------------------------------ */

	public static function finalize() {
		global $wpdb;
		if ( ! self::on() ) {
			return;
		}
		$s    = VLQ_DB::t( 'sessions' );
		$q    = VLQ_DB::t( 'quality' );
		$h    = VLQ_DB::t( 'hits' );
		$now  = current_time( 'timestamp' );
		$idle = gmdate( 'Y-m-d H:i:s', $now - 30 * MINUTE_IN_SECONDS );

		// (a) sessions with no verdict yet – judged once, a row is written only when something is suspicious.
		$wm = get_option( 'vlq_wm', null );
		if ( null === $wm ) {
			$days = (int) get_option( 'vlq_backfill', 3 );
			$wm   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MIN(id) - 1, 0) FROM {$s} WHERE started >= %s", gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS ) ) );
			update_option( 'vlq_wm', $wm, false );
		}
		$new = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, user_agent, isp, is_bot, user_id, ip FROM {$s} WHERE id > %d AND last_seen < %s ORDER BY id ASC LIMIT 500", $wm, $idle ), ARRAY_A );
		if ( $new ) {
			$ids    = wp_list_pluck( $new, 'id' );
			$timing = self::timing( $ids );
			$max    = $wm;
			foreach ( $new as $r ) {
				$max = max( $max, (int) $r['id'] );
				$f   = self::server_flags( $r, $timing );
				$e   = VLQ_Scorer::evaluate( $f[0], $f[1] );
				if ( 'human' !== $e['class'] ) {
					self::store( (int) $r['id'], $f[0], $f[1], $f[2], 0, 0, 'srv', true );
				}
			}
			update_option( 'vlq_wm', $max, false );
		} elseif ( (int) get_option( 'vlq_backfill', 3 ) > 3 ) {
			update_option( 'vlq_backfill', 3, false ); // backfill finished.
		}

		// (b) browser-reported verdicts: add behavioural evidence once the session has ended.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT q.session_id id, q.flags, q.vendor, q.ix, s.user_agent, s.isp, s.is_bot, s.user_id, s.ip FROM {$q} q JOIN {$s} s ON s.id = q.session_id WHERE q.fin = 0 AND q.upd < %s ORDER BY q.session_id ASC LIMIT 500", $idle ), ARRAY_A );
		if ( $rows ) {
			$timing = self::timing( wp_list_pluck( $rows, 'id' ) );
			foreach ( $rows as $r ) {
				$f = self::server_flags( $r, $timing );
				self::store( (int) $r['id'], (int) $r['flags'] | $f[0], $f[1], $f[2] ? $f[2] : (string) $r['vendor'], (int) $r['ix'], 0, 'js', true );
			}
		}
	}

	/** @return array<int,array{n:int,span:int}> */
	private static function timing( $ids ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return array();
		}
		$out = array();
		$res = $wpdb->get_results( 'SELECT session_id, COUNT(*) n, TIMESTAMPDIFF(SECOND, MIN(ts), MAX(ts)) span FROM ' . VLQ_DB::t( 'hits' ) . ' WHERE session_id IN (' . implode( ',', $ids ) . ') GROUP BY session_id', ARRAY_A );
		foreach ( (array) $res as $x ) {
			$out[ (int) $x['session_id'] ] = array( 'n' => (int) $x['n'], 'span' => (int) $x['span'] );
		}
		return $out;
	}

	/** Flags derivable from what the core stored about the session. */
	private static function server_flags( $r, $timing ) {
		$ua     = (string) $r['user_agent'];
		$flags  = 0;
		$hard   = array();
		$vendor = '';
		$ai     = VLQ_Signatures::match_ai( $ua, VLQ_Settings::custom() );
		if ( $ai ) {
			$flags |= VLQ_Scorer::F_AI_UA;
			$vendor = $ai['vendor'];
			$hard[ 'agent' === $ai['type'] ? 'agent' : 'bot' ] = true;
		} else {
			$bot = VL_Bots::identify( $ua );
			if ( $bot || ! empty( $r['is_bot'] ) ) {
				$flags |= VLQ_Scorer::F_DECLARED_BOT;
				$vendor = $bot ? $bot['name'] : 'Other bot';
				$hard['bot'] = true;
			}
		}
		if ( preg_match( '/HeadlessChrome|PhantomJS|Puppeteer|Playwright|Selenium/i', $ua ) ) {
			$flags |= VLQ_Scorer::F_HEADLESS_UA;
		}
		if ( VLQ_Signatures::is_hosting( $r['isp'] ) ) {
			$flags |= VLQ_Scorer::F_DATACENTER;
		}
		if ( ! empty( $r['user_id'] ) ) {
			$flags |= VLQ_Scorer::F_LOGGED_IN;
		}
		$sid = (int) $r['id'];
		if ( isset( $timing[ $sid ] ) && VLQ_Scorer::rapid( $timing[ $sid ]['n'], $timing[ $sid ]['span'] ) ) {
			$flags |= VLQ_Scorer::F_RAPID;
		}
		return array( $flags, $hard, mb_substr( $vendor, 0, 40 ) );
	}
}
