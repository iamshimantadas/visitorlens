<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Module settings (own option; core settings are untouched). */
class VLQ_Settings {

	const OPTION = 'vl_quality_settings';

	public static function defaults() {
		return array(
			'enabled'        => 1,        // collect browser signals + score sessions.
			'honeypot'       => 1,        // hidden trap link + robots.txt rule.
			'hide_in_core'   => 'off',    // off | confirmed | strict – remove flagged sessions from core reports.
			'ip_retention'   => 30,       // days to keep honeypot IPs.
			'custom_ua'      => '',       // extra AI user-agent tokens, one per line: "token" or "token|agent".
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
		foreach ( array( 'enabled', 'honeypot' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		$h                = isset( $in['hide_in_core'] ) ? (string) $in['hide_in_core'] : $d['hide_in_core'];
		$out['hide_in_core'] = in_array( $h, array( 'off', 'confirmed', 'strict' ), true ) ? $h : 'off';
		$out['ip_retention'] = max( 1, min( 365, (int) ( isset( $in['ip_retention'] ) ? $in['ip_retention'] : $d['ip_retention'] ) ) );
		$lines = array();
		foreach ( preg_split( '/\r\n|\r|\n/', isset( $in['custom_ua'] ) ? (string) $in['custom_ua'] : '' ) as $l ) {
			$l = trim( preg_replace( '/[^\x20-\x7E]/', '', $l ) );
			if ( '' !== $l && count( $lines ) < 50 ) {
				$lines[] = substr( $l, 0, 80 );
			}
		}
		$out['custom_ua'] = implode( "\n", $lines );
		return $out;
	}

	/** Parsed custom tokens. */
	public static function custom() {
		return VLQ_Signatures::parse_custom( self::get( 'custom_ua' ) );
	}
}
