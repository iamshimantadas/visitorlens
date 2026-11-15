<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lightweight, dependency-free user-agent parser.
 */
class VL_UserAgent {

	public static function is_bot( $ua ) {
		if ( '' === trim( $ua ) ) {
			return true;
		}
		return (bool) preg_match( '/bot|crawl|spider|slurp|facebookexternalhit|bingpreview|headless|phantomjs|lighthouse|pingdom|uptime|gtmetrix|pagespeed|curl\/|wget|python-requests|python-urllib|libwww|java\/|go-http-client|okhttp\/[0-9.]+$|monitor|scrapy|httpclient|archive\.org|semrush|ahrefs|mj12|dotbot|petalbot|bytespider|yandex(?!browser)|baiduspider|duckduckbot|applebot|whatsapp\/|telegrambot|discordbot|preview|validator/i', $ua );
	}

	public static function parse( $ua ) {
		$ua  = (string) $ua;
		$out = array(
			'browser'         => 'Other',
			'browser_version' => '',
			'os'              => 'Other',
			'os_version'      => '',
			'device_type'     => 'desktop',
		);

		// ---- Browser (order matters). ----
		$browsers = array(
			'Edge'              => '/(?:Edg|EdgA|EdgiOS|Edge)\/([0-9.]+)/',
			'Opera'             => '/(?:OPR|Opera)\/([0-9.]+)/',
			'Samsung Internet'  => '/SamsungBrowser\/([0-9.]+)/',
			'UC Browser'        => '/UCBrowser\/([0-9.]+)/',
			'Vivaldi'           => '/Vivaldi\/([0-9.]+)/',
			'Yandex Browser'    => '/YaBrowser\/([0-9.]+)/',
			'Facebook App'      => '/FB_IAB|FBAN|FBAV\/([0-9.]+)/',
			'Instagram App'     => '/Instagram ([0-9.]+)/',
			'Firefox'           => '/(?:Firefox|FxiOS)\/([0-9.]+)/',
			'Chrome'            => '/(?:Chrome|CriOS)\/([0-9.]+)/',
			'Safari'            => '/Version\/([0-9.]+).*Safari\//',
			'Internet Explorer' => '/(?:MSIE |rv:)([0-9.]+).*(?:Trident|MSIE)|MSIE ([0-9.]+)/',
		);
		foreach ( $browsers as $name => $re ) {
			if ( preg_match( $re, $ua, $m ) ) {
				$out['browser'] = $name;
				$ver            = '';
				foreach ( array_slice( $m, 1 ) as $g ) {
					if ( '' !== $g ) {
						$ver = $g;
						break;
					}
				}
				$out['browser_version'] = $ver ? implode( '.', array_slice( explode( '.', $ver ), 0, 1 ) ) : '';
				break;
			}
		}
		if ( 'Other' === $out['browser'] && false !== stripos( $ua, 'Trident/' ) ) {
			$out['browser'] = 'Internet Explorer';
		}

		// ---- OS. ----
		if ( preg_match( '/Windows NT ([0-9.]+)/', $ua, $m ) ) {
			$map = array( '10.0' => '10/11', '6.3' => '8.1', '6.2' => '8', '6.1' => '7', '6.0' => 'Vista', '5.1' => 'XP' );
			$out['os']         = 'Windows';
			$out['os_version'] = isset( $map[ $m[1] ] ) ? $map[ $m[1] ] : $m[1];
		} elseif ( preg_match( '/(iPhone|iPad|iPod).*OS ([0-9_]+)/', $ua, $m ) ) {
			$out['os']         = 'iOS';
			$out['os_version'] = (string) strtok( str_replace( '_', '.', $m[2] ), '.' );
		} elseif ( preg_match( '/Android ([0-9.]+)/', $ua, $m ) ) {
			$out['os']         = 'Android';
			$out['os_version'] = (string) strtok( $m[1], '.' );
		} elseif ( false !== stripos( $ua, 'Android' ) ) {
			$out['os'] = 'Android';
		} elseif ( preg_match( '/Mac OS X ([0-9_.]+)/', $ua, $m ) ) {
			$out['os']         = 'macOS';
			$out['os_version'] = implode( '.', array_slice( explode( '.', str_replace( '_', '.', $m[1] ) ), 0, 2 ) );
		} elseif ( false !== strpos( $ua, 'CrOS' ) ) {
			$out['os'] = 'ChromeOS';
		} elseif ( false !== stripos( $ua, 'Ubuntu' ) ) {
			$out['os'] = 'Ubuntu';
		} elseif ( false !== stripos( $ua, 'Linux' ) || false !== stripos( $ua, 'X11' ) ) {
			$out['os'] = 'Linux';
		}

		// ---- Device. ----
		if ( preg_match( '/iPad|Tablet|PlayBook|Silk|Kindle|(?:Android(?!.*Mobile))/i', $ua ) ) {
			$out['device_type'] = 'tablet';
		} elseif ( preg_match( '/Mobi|iPhone|iPod|Android|BlackBerry|IEMobile|Opera Mini|Windows Phone/i', $ua ) ) {
			$out['device_type'] = 'mobile';
		} elseif ( preg_match( '/SmartTV|SMART-TV|AppleTV|HbbTV|CrKey|Roku|BRAVIA/i', $ua ) ) {
			$out['device_type'] = 'tv';
		}

		return $out;
	}
}
