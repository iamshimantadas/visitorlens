<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VL_Settings {

	const OPTION = 'vl_settings';

	public static function defaults() {
		return array(
			// Tracking.
			'enabled'          => 1,
			'endpoint'         => 'rest',        // rest | ajax
			'cookieless'       => 0,             // 1 = no cookie, daily-rotating hash of IP+UA.
			'session_timeout'  => 30,            // minutes.
			'exclude_bots'     => 1,
			'exclude_roles'    => array(),       // roles that are not tracked when logged in.
			'exclude_ips'      => '',            // one per line, supports * wildcard and CIDR.
			'exclude_paths'    => '',            // one per line, prefix match.
			'respect_dnt'      => 0,
			'anonymize_ip'     => 0,
			'ip_header'        => 'REMOTE_ADDR',
			'track_scroll'     => 1,
			'track_clicks'     => 1,             // outbound, mailto, tel.
			'track_downloads'  => 1,
			'download_exts'    => 'pdf,zip,rar,7z,gz,tar,doc,docx,xls,xlsx,ppt,pptx,csv,txt,mp3,mp4,mov,avi,exe,dmg,apk,epub',
			'track_search'     => 1,             // internal WP site search terms.
			// GeoIP.
			'geo_enabled'      => 1,
			'geo_provider'     => 'ipapi',       // ipapi | ipwhois | ipapicom
			'geo_key'          => '',
			// Data.
			'retention_days'   => 0,             // 0 = unlimited.
			// Reports.
			'report_enabled'   => 0,
			'report_freq'      => 'weekly',      // daily | weekly | monthly
			'report_email'     => '',
			// UI.
			'view_cap'         => 'manage_options',
			'online_window'    => 5,             // minutes.
			'admin_bar'        => 1,
			'dash_widget'      => 1,
			'leaflet'          => 1,
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	public static function get( $key, $default = null ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : $default;
	}

	public static function sanitize( $in ) {
		$d   = self::defaults();
		$out = array();
		$in  = is_array( $in ) ? $in : array();

		$bool = array( 'enabled', 'cookieless', 'exclude_bots', 'respect_dnt', 'anonymize_ip', 'track_scroll', 'track_clicks', 'track_downloads', 'track_search', 'geo_enabled', 'report_enabled', 'admin_bar', 'dash_widget', 'leaflet' );
		foreach ( $bool as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}

		$out['endpoint']        = ( isset( $in['endpoint'] ) && 'ajax' === $in['endpoint'] ) ? 'ajax' : 'rest';
		$out['session_timeout'] = max( 5, min( 240, (int) ( isset( $in['session_timeout'] ) ? $in['session_timeout'] : $d['session_timeout'] ) ) );
		$out['online_window']   = max( 1, min( 30, (int) ( isset( $in['online_window'] ) ? $in['online_window'] : $d['online_window'] ) ) );
		$out['retention_days']  = max( 0, (int) ( isset( $in['retention_days'] ) ? $in['retention_days'] : 0 ) );

		$roles = array();
		if ( ! empty( $in['exclude_roles'] ) && is_array( $in['exclude_roles'] ) ) {
			foreach ( $in['exclude_roles'] as $r ) {
				$roles[] = sanitize_key( $r );
			}
		}
		$out['exclude_roles'] = $roles;

		$out['exclude_ips']   = isset( $in['exclude_ips'] ) ? sanitize_textarea_field( $in['exclude_ips'] ) : '';
		$out['exclude_paths'] = isset( $in['exclude_paths'] ) ? sanitize_textarea_field( $in['exclude_paths'] ) : '';

		$headers = array( 'REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP' );
		$out['ip_header'] = ( isset( $in['ip_header'] ) && in_array( $in['ip_header'], $headers, true ) ) ? $in['ip_header'] : 'REMOTE_ADDR';

		$exts = isset( $in['download_exts'] ) ? strtolower( preg_replace( '/[^a-z0-9,]/i', '', $in['download_exts'] ) ) : $d['download_exts'];
		$out['download_exts'] = $exts ? $exts : $d['download_exts'];

		$out['geo_provider'] = ( isset( $in['geo_provider'] ) && in_array( $in['geo_provider'], array( 'ipapi', 'ipwhois', 'ipapicom' ), true ) ) ? $in['geo_provider'] : 'ipapi';
		$out['geo_key']      = isset( $in['geo_key'] ) ? sanitize_text_field( $in['geo_key'] ) : '';

		$out['report_freq']  = ( isset( $in['report_freq'] ) && in_array( $in['report_freq'], array( 'daily', 'weekly', 'monthly' ), true ) ) ? $in['report_freq'] : 'weekly';
		$out['report_email'] = isset( $in['report_email'] ) ? sanitize_text_field( $in['report_email'] ) : '';
		if ( $out['report_email'] ) {
			$emails = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', $out['report_email'] ) ) ) );
			$out['report_email'] = implode( ', ', $emails );
		}

		$out['view_cap'] = ( isset( $in['view_cap'] ) && in_array( $in['view_cap'], array( 'manage_options', 'edit_pages', 'edit_posts' ), true ) ) ? $in['view_cap'] : 'manage_options';

		// Reschedule the report after settings change.
		add_action( 'update_option_' . self::OPTION, array( 'VL_Reports', 'reschedule' ), 10, 0 );
		add_action( 'add_option_' . self::OPTION, array( 'VL_Reports', 'reschedule' ), 10, 0 );

		return $out;
	}
}
