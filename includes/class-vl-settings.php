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
			// Security.
			'sec_enabled'      => 1,             // master switch for the Security module.
			'sec_log_crawlers' => 1,             // log every crawler request served by WordPress.
			'sec_log_404'      => 1,             // log 404 responses.
			'sec_flood'        => 1,             // per-IP request rate monitor (flood / DDoS detection).
			'sec_flood_limit'  => 120,           // requests per minute from ONE IP that count as a flood.
			'sec_ddos_ips'     => 30,            // distinct IPs / minute for a distributed spike.
			'sec_ddos_rpm'     => 300,           // total requests / minute for a distributed spike.
			'sec_block'        => 0,             // answer 429 to flooding IPs (opt-in).
			'sec_block_limit'  => 300,           // requests per minute from one IP before 429.
			'sec_retention'    => 90,            // days to keep the security log (0 = unlimited).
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

		$bool = array( 'enabled', 'cookieless', 'exclude_bots', 'respect_dnt', 'anonymize_ip', 'track_scroll', 'track_clicks', 'track_downloads', 'track_search', 'geo_enabled', 'admin_bar', 'dash_widget', 'leaflet' );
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

		foreach ( array( 'sec_enabled', 'sec_log_crawlers', 'sec_log_404', 'sec_flood', 'sec_block' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		$out['sec_flood_limit'] = max( 20, min( 100000, (int) ( isset( $in['sec_flood_limit'] ) ? $in['sec_flood_limit'] : $d['sec_flood_limit'] ) ) );
		$out['sec_ddos_ips']    = max( 5, min( 100000, (int) ( isset( $in['sec_ddos_ips'] ) ? $in['sec_ddos_ips'] : $d['sec_ddos_ips'] ) ) );
		$out['sec_ddos_rpm']    = max( 30, min( 1000000, (int) ( isset( $in['sec_ddos_rpm'] ) ? $in['sec_ddos_rpm'] : $d['sec_ddos_rpm'] ) ) );
		$out['sec_block_limit'] = max( $out['sec_flood_limit'], min( 1000000, (int) ( isset( $in['sec_block_limit'] ) ? $in['sec_block_limit'] : $d['sec_block_limit'] ) ) );
		$out['sec_retention']   = max( 0, (int) ( isset( $in['sec_retention'] ) ? $in['sec_retention'] : $d['sec_retention'] ) );

		$out['view_cap'] = ( isset( $in['view_cap'] ) && in_array( $in['view_cap'], array( 'manage_options', 'edit_pages', 'edit_posts' ), true ) ) ? $in['view_cap'] : 'manage_options';

		return $out;
	}
}
