<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Crawler / bot identification and verification.
 *
 * Search engines document that a genuine crawler IP must resolve (reverse DNS) to one of their
 * domains and that this host name must resolve back (forward DNS) to the same IP. Anything that
 * claims to be e.g. Googlebot in its User-Agent but fails this check is reported as "spoofed".
 */
class VL_Bots {

	const V_PENDING = 0;
	const V_OK      = 1;
	const V_SPOOFED = 2;
	const V_UA_ONLY = 3;

	/**
	 * name => [ UA regex, class, reverse-DNS suffix regex or null ]
	 */
	public static function signatures() {
		return array(
			// ---- Search engines ----
			'Googlebot'      => array( '/Googlebot|Google-InspectionTool|GoogleOther|Storebot-Google|Google-Site-Verification|Google-Read-Aloud|FeedFetcher-Google/i', 'search', '/\.(googlebot|google)\.com$/i' ),
			'Google Ads'     => array( '/AdsBot-Google|Mediapartners-Google|APIs-Google/i', 'search', '/\.(googlebot|google)\.com$/i' ),
			'Bingbot'        => array( '/bingbot|BingPreview|msnbot|adidxbot/i', 'search', '/\.search\.msn\.com$/i' ),
			'Yahoo Slurp'    => array( '/Slurp/i', 'search', '/\.crawl\.yahoo\.net$/i' ),
			'YandexBot'      => array( '/Yandex(Bot|Images|Mobile|Video|Direct|Metrika|Accessibility)/i', 'search', '/\.yandex\.(ru|net|com)$/i' ),
			'Baiduspider'    => array( '/Baiduspider/i', 'search', '/\.(baidu\.com|baidu\.jp)$/i' ),
			'DuckDuckBot'    => array( '/DuckDuckBot|DuckDuckGo-Favicons/i', 'search', null ),
			'Applebot'       => array( '/Applebot/i', 'search', '/\.applebot\.apple\.com$/i' ),
			'Seznambot'      => array( '/SeznamBot/i', 'search', '/\.seznam\.cz$/i' ),
			'Naver Yeti'     => array( '/Yeti\//i', 'search', null ),
			'Sogou'          => array( '/Sogou/i', 'search', null ),
			'Qwant'          => array( '/Qwantify/i', 'search', null ),
			'PetalBot'       => array( '/PetalBot/i', 'search', null ),
			'Exabot'         => array( '/Exabot/i', 'search', null ),
			'Brave Search'   => array( '/Bravebot/i', 'search', null ),
			// ---- Social / link previews ----
			'Facebook'       => array( '/facebookexternalhit|facebookcatalog|meta-externalagent|meta-externalfetcher/i', 'social', null ),
			'Twitter / X'    => array( '/Twitterbot/i', 'social', null ),
			'LinkedIn'       => array( '/LinkedInBot/i', 'social', null ),
			'Pinterest'      => array( '/Pinterestbot|Pinterest\//i', 'social', null ),
			'Slack'          => array( '/Slackbot|Slack-ImgProxy/i', 'social', null ),
			'Telegram'       => array( '/TelegramBot/i', 'social', null ),
			'WhatsApp'       => array( '/WhatsApp/i', 'social', null ),
			'Discord'        => array( '/Discordbot/i', 'social', null ),
			// ---- AI crawlers ----
			'GPTBot / OpenAI' => array( '/GPTBot|ChatGPT-User|OAI-SearchBot/i', 'ai', null ),
			'ClaudeBot'      => array( '/ClaudeBot|Claude-Web|anthropic-ai|Claude-User|Claude-SearchBot/i', 'ai', null ),
			'PerplexityBot'  => array( '/PerplexityBot|Perplexity-User/i', 'ai', null ),
			'Common Crawl'   => array( '/CCBot/i', 'ai', null ),
			'Bytespider'     => array( '/Bytespider/i', 'ai', null ),
			'Amazonbot'      => array( '/Amazonbot/i', 'ai', null ),
			'Other AI bot'   => array( '/cohere-ai|Diffbot|ImagesiftBot|YouBot|Omgili|AI2Bot|Timpibot/i', 'ai', null ),
			// ---- SEO tools ----
			'AhrefsBot'      => array( '/AhrefsBot|AhrefsSiteAudit/i', 'seo', null ),
			'SemrushBot'     => array( '/SemrushBot/i', 'seo', null ),
			'MJ12bot'        => array( '/MJ12bot/i', 'seo', null ),
			'DotBot'         => array( '/DotBot/i', 'seo', null ),
			'Screaming Frog' => array( '/Screaming Frog/i', 'seo', null ),
			'Other SEO tool' => array( '/Rogerbot|BLEXBot|DataForSeoBot|serpstatbot|SEOkicks|MegaIndex|Barkrowler|SISTRIX/i', 'seo', null ),
			// ---- Monitoring / speed tests ----
			'Uptime monitor' => array( '/UptimeRobot|Pingdom|StatusCake|Site24x7|NewRelic|Datadog|Better Uptime|BetterStack/i', 'monitor', null ),
			'PageSpeed / Lighthouse' => array( '/Chrome-Lighthouse|PTST|GTmetrix|PageSpeed/i', 'monitor', null ),
			// ---- Scripts / scrapers / headless ----
			'cURL / Wget'    => array( '/^curl\/|^Wget\//i', 'tool', null ),
			'Python client'  => array( '/python-requests|python-urllib|aiohttp|httpx|Scrapy/i', 'tool', null ),
			'Go / Java / Node client' => array( '/Go-http-client|^Java\/|okhttp|node-fetch|axios\/|libwww-perl|Apache-HttpClient/i', 'tool', null ),
			'Headless browser' => array( '/HeadlessChrome|PhantomJS|Puppeteer|Playwright|Selenium/i', 'tool', null ),
		);
	}

	public static function class_labels() {
		return array(
			'search'  => __( 'Search engines', 'visitorlens' ),
			'social'  => __( 'Social / previews', 'visitorlens' ),
			'ai'      => __( 'AI crawlers', 'visitorlens' ),
			'seo'     => __( 'SEO tools', 'visitorlens' ),
			'monitor' => __( 'Monitors', 'visitorlens' ),
			'tool'    => __( 'Scripts & scrapers', 'visitorlens' ),
			'other'   => __( 'Other bots', 'visitorlens' ),
		);
	}

	/**
	 * @return array{name:string,class:string,rdns:?string}|null
	 */
	public static function identify( $ua ) {
		$ua = (string) $ua;
		if ( '' === trim( $ua ) ) {
			return array( 'name' => 'Empty user-agent', 'class' => 'tool', 'rdns' => null );
		}
		foreach ( self::signatures() as $name => $def ) {
			if ( preg_match( $def[0], $ua ) ) {
				return array( 'name' => $name, 'class' => $def[1], 'rdns' => $def[2] );
			}
		}
		if ( VL_UserAgent::is_bot( $ua ) ) {
			return array( 'name' => 'Other bot', 'class' => 'other', 'rdns' => null );
		}
		return null;
	}

	/** Does this bot have a documented verification method? */
	public static function can_verify( $name ) {
		$sig = self::signatures();
		return isset( $sig[ $name ] ) && ! empty( $sig[ $name ][2] );
	}

	/**
	 * Reverse + forward DNS verification.
	 *
	 * @return array{0:int,1:string} [ status, hostname ]
	 */
	public static function verify( $ip, $name ) {
		$sig = self::signatures();
		if ( ! isset( $sig[ $name ] ) || empty( $sig[ $name ][2] ) ) {
			return array( self::V_UA_ONLY, '' );
		}
		$host = @gethostbyaddr( $ip ); // phpcs:ignore
		if ( ! $host || $host === $ip ) {
			return array( self::V_SPOOFED, '' );
		}
		$host = strtolower( $host );
		if ( ! preg_match( $sig[ $name ][2], $host ) ) {
			return array( self::V_SPOOFED, $host );
		}
		return array( self::forward_matches( $host, $ip ) ? self::V_OK : self::V_SPOOFED, $host );
	}

	private static function forward_matches( $host, $ip ) {
		$want = @inet_pton( $ip ); // phpcs:ignore
		if ( false === $want ) {
			return false;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$list = @gethostbynamel( $host ); // phpcs:ignore
			return is_array( $list ) && in_array( $ip, $list, true );
		}
		$recs = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore
		if ( is_array( $recs ) ) {
			foreach ( $recs as $r ) {
				if ( ! empty( $r['ipv6'] ) && @inet_pton( $r['ipv6'] ) === $want ) { // phpcs:ignore
					return true;
				}
			}
		}
		return false;
	}

	public static function verified_label( $v ) {
		switch ( (int) $v ) {
			case self::V_OK:
				return __( 'Verified', 'visitorlens' );
			case self::V_SPOOFED:
				return __( 'Fake / spoofed', 'visitorlens' );
			case self::V_UA_ONLY:
				return __( 'User-agent only', 'visitorlens' );
		}
		return __( 'Pending check', 'visitorlens' );
	}

	/** Reverse-DNS suffixes shown in the UI so owners can verify manually. */
	public static function reference() {
		return array(
			'Googlebot / Google Ads' => 'googlebot.com  or  google.com',
			'Bingbot'                => 'search.msn.com',
			'Yahoo Slurp'            => 'crawl.yahoo.net',
			'YandexBot'              => 'yandex.ru, yandex.net or yandex.com',
			'Baiduspider'            => 'baidu.com or baidu.jp',
			'Applebot'               => 'applebot.apple.com',
			'Seznambot'              => 'seznam.cz',
		);
	}
}
