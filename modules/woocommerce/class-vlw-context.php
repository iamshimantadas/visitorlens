<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves "who is this request?" by re-using the core visitor ID and session.
 *
 * The module never creates sessions itself: it attaches commerce events to the
 * session the core tracker already created for this visitor, and applies the
 * same exclusions (bots, DNT, IP, roles) as the core collector.
 */
class VLW_Context {

	/** Maximum age of the last session activity (seconds) for server-side events to attach to it. */
	const MAX_IDLE = 21600;

	private static $allowed = null;
	private static $cache   = array();

	public static function allowed() {
		if ( null !== self::$allowed ) {
			return self::$allowed;
		}
		$ok = true;
		if ( ! VLW_Settings::get( 'enabled' ) || ! VL_Settings::get( 'enabled' ) ) {
			$ok = false;
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
		if ( $ok && VL_Settings::get( 'exclude_bots' ) && VL_UserAgent::is_bot( $ua ) ) {
			$ok = false;
		}
		if ( $ok && VL_Settings::get( 'respect_dnt' ) && isset( $_SERVER['HTTP_DNT'] ) && '1' === $_SERVER['HTTP_DNT'] ) {
			$ok = false;
		}
		if ( $ok && VL_Tracker::ip_excluded( VL_Tracker::client_ip() ) ) {
			$ok = false;
		}
		if ( $ok ) {
			$uid = get_current_user_id();
			if ( $uid && VL_Tracker::role_excluded( $uid ) ) {
				$ok = false;
			}
		}
		/**
		 * Consent / privacy gate. Return false to stop all WooCommerce tracking for this request
		 * (e.g. connect it to a consent-management plugin).
		 */
		self::$allowed = (bool) apply_filters( 'vl_woo_track_allowed', $ok );
		return self::$allowed;
	}

	/** Visitor ID of the current request, or ''. */
	public static function vid() {
		if ( VL_Settings::get( 'cookieless' ) ) {
			$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
			return md5( wp_salt( 'auth' ) . gmdate( 'Y-m-d' ) . VL_Tracker::client_ip() . $ua );
		}
		$v = isset( $_COOKIE['vl_vid'] ) ? strtolower( sanitize_text_field( wp_unslash( $_COOKIE['vl_vid'] ) ) ) : '';
		return preg_match( '/^[a-f0-9]{32}$/', $v ) ? $v : '';
	}

	/**
	 * Context for the current request: visitor + latest session + denormalised dimensions.
	 *
	 * @return array|null
	 */
	public static function current() {
		if ( ! self::allowed() ) {
			return null;
		}
		$vid = self::vid();
		if ( '' === $vid ) {
			return null;
		}
		return self::from_visitor( $vid, true );
	}

	public static function from_visitor( $vid, $check_idle = true ) {
		global $wpdb;
		$key = $vid . ( $check_idle ? '1' : '0' );
		if ( array_key_exists( $key, self::$cache ) ) {
			return self::$cache[ $key ];
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, visitor_id, user_id, country_code, device_type, referrer_type, is_new_visitor, last_seen FROM ' . VL_DB::t( 'sessions' ) . ' WHERE visitor_id = %s ORDER BY id DESC LIMIT 1', $vid ), ARRAY_A );
		$ctx = null;
		if ( $row && ( ! $check_idle || ( current_time( 'timestamp' ) - strtotime( $row['last_seen'] ) ) <= self::MAX_IDLE ) ) {
			$ctx = self::shape( $row );
		}
		self::$cache[ $key ] = $ctx;
		return $ctx;
	}

	public static function from_session( $sid ) {
		global $wpdb;
		$sid = (int) $sid;
		if ( ! $sid ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, visitor_id, user_id, country_code, device_type, referrer_type, is_new_visitor, last_seen FROM ' . VL_DB::t( 'sessions' ) . ' WHERE id = %d', $sid ), ARRAY_A );
		return $row ? self::shape( $row ) : null;
	}

	private static function shape( $row ) {
		$uid = (int) get_current_user_id();
		if ( ! $uid ) {
			$uid = (int) $row['user_id'];
		}
		return array(
			'sid'    => (int) $row['id'],
			'vid'    => $row['visitor_id'],
			'uid'    => VLW_Settings::get( 'link_users' ) ? $uid : 0,
			'cc'     => $row['country_code'],
			'device' => $row['device_type'],
			'src'    => $row['referrer_type'],
			'new'    => (int) $row['is_new_visitor'],
		);
	}
}
