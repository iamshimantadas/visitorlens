<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Module settings (kept in their own option so the core settings are untouched).
 */
class VLW_Settings {

	const OPTION = 'vl_woo_settings';

	public static function defaults() {
		return array(
			'enabled'         => 1,   // master switch for WooCommerce tracking.
			'abandon_minutes' => 60,  // idle time before a cart counts as abandoned.
			'retention_days'  => 365, // 0 = keep forever.
			'link_users'      => 1,   // store the WordPress user ID for logged-in customers.
			'track_search'    => 1,   // product search keywords.
			'track_coupons'   => 1,
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	public static function get( $key ) {
		$a = self::all();
		return isset( $a[ $key ] ) ? $a[ $key ] : null;
	}

	public static function sanitize( $in ) {
		$d   = self::defaults();
		$out = array();
		foreach ( array( 'enabled', 'link_users', 'track_search', 'track_coupons' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		$out['abandon_minutes'] = max( 15, min( 1440, (int) ( isset( $in['abandon_minutes'] ) ? $in['abandon_minutes'] : $d['abandon_minutes'] ) ) );
		$out['retention_days']  = max( 0, (int) ( isset( $in['retention_days'] ) ? $in['retention_days'] : $d['retention_days'] ) );
		return $out;
	}
}
