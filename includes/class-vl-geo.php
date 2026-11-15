<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GeoIP lookups through free APIs (default ipapi.co) with a DB cache.
 */
class VL_Geo {

	public static function is_public_ip( $ip ) {
		return (bool) filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * @return array{country_code:string,country:string,region:string,city:string,lat:?float,lon:?float,timezone:string,isp:string}
	 */
	public static function lookup( $ip ) {
		global $wpdb;
		$empty = array( 'country_code' => '', 'country' => '', 'region' => '', 'city' => '', 'lat' => null, 'lon' => null, 'timezone' => '', 'isp' => '' );

		if ( ! VL_Settings::get( 'geo_enabled' ) || ! self::is_public_ip( $ip ) ) {
			return $empty;
		}

		$table = VL_DB::t( 'geo' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT data, fetched FROM {$table} WHERE ip = %s", $ip ), ARRAY_A );
		if ( $row ) {
			$data = json_decode( $row['data'], true );
			$age  = current_time( 'timestamp' ) - strtotime( $row['fetched'] );
			if ( is_array( $data ) && ! empty( $data['_fail'] ) ) {
				if ( $age < 6 * HOUR_IN_SECONDS ) {
					return array_merge( $empty, array_intersect_key( $data, $empty ) );
				}
			} elseif ( is_array( $data ) && $age < 30 * DAY_IN_SECONDS ) {
				return array_merge( $empty, array_intersect_key( $data, $empty ) );
			}
		}

		$provider = VL_Settings::get( 'geo_provider', 'ipapi' );
		$order    = array_unique( array( $provider, 'ipwhois', 'ipapi' ) );
		$result   = null;
		foreach ( $order as $p ) {
			$result = self::query( $p, $ip );
			if ( $result && '' !== $result['country_code'] ) {
				break;
			}
			$result = null;
		}

		if ( ! $result ) {
			$result = $empty;
			// Cloudflare gives us at least the country for free.
			if ( ! empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) && preg_match( '/^[A-Za-z]{2}$/', $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) {
				$result['country_code'] = strtoupper( $_SERVER['HTTP_CF_IPCOUNTRY'] );
			}
			$store = $result + array( '_fail' => 1 );
		} else {
			$store = $result;
		}

		$wpdb->replace(
			$table,
			array(
				'ip'      => $ip,
				'data'    => wp_json_encode( $store ),
				'fetched' => current_time( 'mysql' ),
			)
		);

		return $result;
	}

	private static function query( $provider, $ip ) {
		$key  = VL_Settings::get( 'geo_key' );
		$args = array( 'timeout' => 4, 'headers' => array( 'Accept' => 'application/json', 'User-Agent' => 'VisitorLens/' . VL_VERSION . '; ' . home_url() ) );

		switch ( $provider ) {
			case 'ipapi': // https://ipapi.co/
				$url = 'https://ipapi.co/' . rawurlencode( $ip ) . '/json/' . ( $key ? '?key=' . rawurlencode( $key ) : '' );
				$j   = self::get_json( $url, $args );
				if ( ! $j || ! empty( $j['error'] ) || empty( $j['country_code'] ) ) {
					return null;
				}
				return self::norm( $j['country_code'], isset( $j['country_name'] ) ? $j['country_name'] : '', isset( $j['region'] ) ? $j['region'] : '', isset( $j['city'] ) ? $j['city'] : '', isset( $j['latitude'] ) ? $j['latitude'] : null, isset( $j['longitude'] ) ? $j['longitude'] : null, isset( $j['timezone'] ) ? $j['timezone'] : '', isset( $j['org'] ) ? $j['org'] : '' );

			case 'ipwhois': // https://ipwho.is/
				$j = self::get_json( 'https://ipwho.is/' . rawurlencode( $ip ), $args );
				if ( ! $j || empty( $j['success'] ) ) {
					return null;
				}
				return self::norm( isset( $j['country_code'] ) ? $j['country_code'] : '', isset( $j['country'] ) ? $j['country'] : '', isset( $j['region'] ) ? $j['region'] : '', isset( $j['city'] ) ? $j['city'] : '', isset( $j['latitude'] ) ? $j['latitude'] : null, isset( $j['longitude'] ) ? $j['longitude'] : null, isset( $j['timezone']['id'] ) ? $j['timezone']['id'] : '', isset( $j['connection']['isp'] ) ? $j['connection']['isp'] : '' );

			case 'ipapicom': // http://ip-api.com/ (free tier is HTTP only; with key uses pro HTTPS).
				$fields = 'status,country,countryCode,regionName,city,lat,lon,timezone,isp';
				$url    = $key ? 'https://pro.ip-api.com/json/' . rawurlencode( $ip ) . '?fields=' . $fields . '&key=' . rawurlencode( $key ) : 'http://ip-api.com/json/' . rawurlencode( $ip ) . '?fields=' . $fields;
				$j      = self::get_json( $url, $args );
				if ( ! $j || ( isset( $j['status'] ) && 'success' !== $j['status'] ) ) {
					return null;
				}
				return self::norm( isset( $j['countryCode'] ) ? $j['countryCode'] : '', isset( $j['country'] ) ? $j['country'] : '', isset( $j['regionName'] ) ? $j['regionName'] : '', isset( $j['city'] ) ? $j['city'] : '', isset( $j['lat'] ) ? $j['lat'] : null, isset( $j['lon'] ) ? $j['lon'] : null, isset( $j['timezone'] ) ? $j['timezone'] : '', isset( $j['isp'] ) ? $j['isp'] : '' );
		}
		return null;
	}

	private static function get_json( $url, $args ) {
		$resp = wp_remote_get( $url, $args );
		if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
			return null;
		}
		$j = json_decode( wp_remote_retrieve_body( $resp ), true );
		return is_array( $j ) ? $j : null;
	}

	private static function norm( $cc, $country, $region, $city, $lat, $lon, $tz, $isp ) {
		return array(
			'country_code' => strtoupper( substr( sanitize_text_field( $cc ), 0, 2 ) ),
			'country'      => mb_substr( sanitize_text_field( $country ), 0, 80 ),
			'region'       => mb_substr( sanitize_text_field( $region ), 0, 100 ),
			'city'         => mb_substr( sanitize_text_field( $city ), 0, 100 ),
			'lat'          => is_numeric( $lat ) ? round( (float) $lat, 6 ) : null,
			'lon'          => is_numeric( $lon ) ? round( (float) $lon, 6 ) : null,
			'timezone'     => mb_substr( sanitize_text_field( $tz ), 0, 60 ),
			'isp'          => mb_substr( sanitize_text_field( $isp ), 0, 150 ),
		);
	}

	/** Regional-indicator flag emoji from a 2-letter code. */
	public static function flag( $cc ) {
		$cc = strtoupper( (string) $cc );
		if ( ! preg_match( '/^[A-Z]{2}$/', $cc ) ) {
			return '🌐';
		}
		$out = '';
		foreach ( str_split( $cc ) as $ch ) {
			$out .= mb_chr( 127397 + ord( $ch ), 'UTF-8' );
		}
		return $out;
	}
}
