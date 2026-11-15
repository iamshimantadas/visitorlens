<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Classifies a referrer URL: direct / internal / search / social / referral / campaign
 * and extracts the search keyword when the engine still exposes it.
 */
class VL_Referrer {

	/** name => [ host regex, query params ]. */
	public static function engines() {
		return array(
			'Google'      => array( '/(^|\.)google\.[a-z.]+$/', array( 'q' ) ),
			'Bing'        => array( '/(^|\.)bing\.com$/', array( 'q' ) ),
			'Yahoo'       => array( '/(^|\.)search\.yahoo\.[a-z.]+$|(^|\.)yahoo\.[a-z.]+$/', array( 'p', 'q' ) ),
			'DuckDuckGo'  => array( '/(^|\.)duckduckgo\.com$/', array( 'q' ) ),
			'Yandex'      => array( '/(^|\.)yandex\.[a-z.]+$|(^|\.)ya\.ru$/', array( 'text' ) ),
			'Baidu'       => array( '/(^|\.)baidu\.com$/', array( 'wd', 'word' ) ),
			'Ecosia'      => array( '/(^|\.)ecosia\.org$/', array( 'q' ) ),
			'Brave'       => array( '/(^|\.)search\.brave\.com$/', array( 'q' ) ),
			'Startpage'   => array( '/(^|\.)startpage\.com$/', array( 'query', 'q' ) ),
			'Qwant'       => array( '/(^|\.)qwant\.com$/', array( 'q' ) ),
			'Naver'       => array( '/(^|\.)search\.naver\.com$|(^|\.)naver\.com$/', array( 'query' ) ),
			'Seznam'      => array( '/(^|\.)seznam\.cz$/', array( 'q' ) ),
			'AOL'         => array( '/(^|\.)aol\.[a-z.]+$/', array( 'q', 'query' ) ),
			'Ask'         => array( '/(^|\.)ask\.com$/', array( 'q' ) ),
			'Sogou'       => array( '/(^|\.)sogou\.com$/', array( 'query' ) ),
		);
	}

	public static function social() {
		return array(
			'Facebook'  => '/(^|\.)(facebook\.com|fb\.com|fb\.me|fbcdn\.net)$/',
			'Instagram' => '/(^|\.)instagram\.com$/',
			'X (Twitter)' => '/(^|\.)(twitter\.com|t\.co|x\.com)$/',
			'LinkedIn'  => '/(^|\.)(linkedin\.com|lnkd\.in)$/',
			'Pinterest' => '/(^|\.)pinterest\.[a-z.]+$|(^|\.)pin\.it$/',
			'Reddit'    => '/(^|\.)reddit\.com$|(^|\.)redd\.it$/',
			'YouTube'   => '/(^|\.)(youtube\.com|youtu\.be)$/',
			'TikTok'    => '/(^|\.)tiktok\.com$/',
			'WhatsApp'  => '/(^|\.)(whatsapp\.com|wa\.me)$/',
			'Telegram'  => '/(^|\.)(t\.me|telegram\.org)$/',
			'Snapchat'  => '/(^|\.)snapchat\.com$/',
			'Tumblr'    => '/(^|\.)tumblr\.com$/',
			'Quora'     => '/(^|\.)quora\.com$/',
			'VK'        => '/(^|\.)vk\.com$/',
			'Hacker News' => '/(^|\.)news\.ycombinator\.com$/',
			'Medium'    => '/(^|\.)medium\.com$/',
			'Threads'   => '/(^|\.)threads\.net$/',
			'Mastodon'  => '/(^|\.)(mastodon\.social|mastodon\.online)$/',
		);
	}

	public static function host_of( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $host ) {
			return '';
		}
		$host = strtolower( $host );
		return preg_replace( '/^www\./', '', $host );
	}

	/**
	 * @return array{type:string,domain:string,engine:string,keyword:string}
	 */
	public static function classify( $referrer, $site_host = '' ) {
		$res = array( 'type' => 'direct', 'domain' => '', 'engine' => '', 'keyword' => '' );
		$referrer = trim( (string) $referrer );
		if ( '' === $referrer ) {
			return $res;
		}
		if ( 0 === strpos( $referrer, 'android-app://' ) ) {
			$pkg = substr( $referrer, 14 );
			$res['domain'] = $pkg;
			if ( false !== strpos( $pkg, 'googlequicksearchbox' ) ) {
				$res['type']   = 'search';
				$res['engine'] = 'Google';
			} else {
				$res['type'] = 'referral';
			}
			return $res;
		}
		$host = self::host_of( $referrer );
		if ( '' === $host ) {
			return $res;
		}
		$site_host = preg_replace( '/^www\./', '', strtolower( $site_host ) );
		$res['domain'] = $host;

		if ( $site_host && ( $host === $site_host || substr( $host, -strlen( '.' . $site_host ) ) === '.' . $site_host ) ) {
			$res['type'] = 'internal';
			return $res;
		}

		$query = array();
		$qs    = wp_parse_url( $referrer, PHP_URL_QUERY );
		if ( $qs ) {
			parse_str( $qs, $query );
		}

		foreach ( self::engines() as $name => $def ) {
			if ( preg_match( $def[0], $host ) ) {
				$res['type']   = 'search';
				$res['engine'] = $name;
				foreach ( $def[1] as $p ) {
					if ( ! empty( $query[ $p ] ) && is_string( $query[ $p ] ) ) {
						$res['keyword'] = mb_substr( sanitize_text_field( $query[ $p ] ), 0, 250 );
						break;
					}
				}
				return $res;
			}
		}
		foreach ( self::social() as $name => $re ) {
			if ( preg_match( $re, $host ) ) {
				$res['type']   = 'social';
				$res['engine'] = $name; // network name.
				return $res;
			}
		}
		$res['type'] = 'referral';
		return $res;
	}
}
