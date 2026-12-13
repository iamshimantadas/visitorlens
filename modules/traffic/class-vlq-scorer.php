<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure scoring logic (no database, no WordPress calls) – turns signals into a flag bitmask,
 * a 0-100 automation score and a class.
 *
 * Classes: human | suspect | automation | agent | bot
 *  - agent / bot are decided by identification (user-agent, signed headers) and override the score.
 *  - the score is a probability-style indicator, never proof: weights are deliberately conservative.
 */
class VLQ_Scorer {

	const F_WEBDRIVER     = 1;
	const F_HEADLESS_UA   = 2;
	const F_NO_LANG       = 4;
	const F_SOFT_GPU      = 8;
	const F_ZERO_SCREEN   = 16;
	const F_NO_CHROME_OBJ = 32;
	const F_NO_PLUGINS    = 64;
	const F_SYNTHETIC     = 128;
	const F_NO_SEC_FETCH  = 256;
	const F_DATACENTER    = 512;
	const F_CLICK_NO_MOVE = 1024;
	const F_LINEAR_PATH   = 2048;
	const F_INSTANT       = 4096;
	const F_NO_INTERACT   = 8192;
	const F_RAPID         = 16384;
	const F_TRAP          = 32768;
	const F_SIGNED_AGENT  = 65536;
	const F_TOUCH_MISMATCH = 131072;
	const F_AI_UA         = 262144;
	const F_DECLARED_BOT  = 524288;
	// Human-looking evidence (lowers the score).
	const F_HUMAN_TOUCH   = 1048576;
	const F_HUMAN_MOUSE   = 2097152;
	const F_LOGGED_IN     = 4194304;

	/** flag => [ points, label ] */
	public static function weights() {
		return array(
			self::F_WEBDRIVER      => array( 60, 'Browser reports it is automated (webdriver)' ),
			self::F_HEADLESS_UA    => array( 60, 'Headless browser in user-agent' ),
			self::F_SYNTHETIC      => array( 45, 'Script-generated (untrusted) input events' ),
			self::F_TRAP           => array( 45, 'Followed a hidden honeypot link' ),
			self::F_NO_SEC_FETCH   => array( 30, 'Modern browser user-agent without browser security headers' ),
			self::F_ZERO_SCREEN    => array( 25, 'Zero-size screen or window' ),
			self::F_CLICK_NO_MOVE  => array( 25, 'Clicks without any pointer movement' ),
			self::F_TOUCH_MISMATCH => array( 20, 'Mobile user-agent without touch support' ),
			self::F_LINEAR_PATH    => array( 20, 'Perfectly straight mouse paths' ),
			self::F_SOFT_GPU       => array( 12, 'Software-rendered graphics (typical for headless servers)' ),
			self::F_NO_CHROME_OBJ  => array( 15, 'Chrome user-agent without Chrome runtime' ),
			self::F_NO_LANG        => array( 15, 'No browser language' ),
			self::F_INSTANT        => array( 15, 'Input within milliseconds of loading' ),
			self::F_DATACENTER     => array( 15, 'Network belongs to a hosting / cloud provider' ),
			self::F_RAPID          => array( 35, 'Very fast page-to-page navigation' ),
			self::F_NO_INTERACT    => array( 10, 'Stayed visible without any scroll, move, key or touch' ),
			self::F_NO_PLUGINS     => array( 8, 'Desktop browser without any plugin entries' ),
			self::F_HUMAN_TOUCH    => array( -15, 'Natural touch interaction' ),
			self::F_HUMAN_MOUSE    => array( -15, 'Natural, curved mouse movement' ),
			self::F_LOGGED_IN      => array( -15, 'Logged-in account' ),
		);
	}

	public static function labels() {
		$o = array();
		foreach ( self::weights() as $f => $w ) {
			$o[ $f ] = $w[1];
		}
		$o[ self::F_SIGNED_AGENT ] = 'Request carries a signed-agent header (claimed, not verified)';
		$o[ self::F_AI_UA ]        = 'AI user-agent token';
		$o[ self::F_DECLARED_BOT ] = 'Declared bot user-agent';
		return $o;
	}

	/**
	 * Turn raw client measurements + server facts into a flag bitmask.
	 *
	 * @param array $c Client measurements (see assets/quality.js).
	 * @param array $s Server facts: ua, accept_lang (bool), sec_fetch (bool), isp, logged_in (bool).
	 */
	public static function derive( $c, $s ) {
		$ua     = isset( $s['ua'] ) ? (string) $s['ua'] : '';
		$mobile = (bool) preg_match( '/Mobi|Android|iPhone|iPad|iPod/i', $ua );
		$chrome = (bool) preg_match( '/Chrome\/\d/', $ua ) && ! preg_match( '/CriOS|EdgiOS|FxiOS/', $ua );
		$int    = function ( $k, $d = 0 ) use ( $c ) {
			return isset( $c[ $k ] ) && is_numeric( $c[ $k ] ) ? (int) $c[ $k ] : $d;
		};
		$f = 0;

		if ( $int( 'w' ) ) {
			$f |= self::F_WEBDRIVER;
		}
		if ( preg_match( '/HeadlessChrome|PhantomJS|Puppeteer|Playwright|Selenium/i', $ua ) ) {
			$f |= self::F_HEADLESS_UA;
		}
		if ( ( isset( $c['lg'] ) && 0 === $int( 'lg', -1 ) ) || ( isset( $s['accept_lang'] ) && ! $s['accept_lang'] ) ) {
			$f |= self::F_NO_LANG;
		}
		if ( $int( 'gl' ) ) {
			$f |= self::F_SOFT_GPU;
		}
		if ( isset( $c['sw'] ) && ( $int( 'sw' ) <= 0 || $int( 'sh' ) <= 0 ) ) {
			$f |= self::F_ZERO_SCREEN;
		}
		if ( $chrome && isset( $c['ch'] ) && ! $int( 'ch' ) ) {
			$f |= self::F_NO_CHROME_OBJ;
		}
		if ( $chrome && ! $mobile && isset( $c['pl'] ) && 0 === $int( 'pl', -1 ) ) {
			$f |= self::F_NO_PLUGINS;
		}
		if ( $int( 'ev' ) > 0 ) {
			$f |= self::F_SYNTHETIC;
		}
		if ( isset( $s['sec_fetch'] ) && ! $s['sec_fetch'] && self::modern_browser( $ua ) ) {
			$f |= self::F_NO_SEC_FETCH;
		}
		if ( ! empty( $s['isp'] ) && VLQ_Signatures::is_hosting( $s['isp'] ) ) {
			$f |= self::F_DATACENTER;
		}
		$tc = $int( 'tc' );
		if ( $int( 'ck' ) >= 1 && $int( 'cm' ) >= $int( 'ck' ) && 0 === $tc ) {
			$f |= self::F_CLICK_NO_MOVE;
		}
		$mv = $int( 'mv' );
		$ln = $int( 'ln', -1 );
		if ( $mv >= 8 && $ln >= 98 ) {
			$f |= self::F_LINEAR_PATH;
		}
		$tf = $int( 'tf', -1 );
		if ( $tf >= 0 && $tf < 60 ) {
			$f |= self::F_INSTANT;
		}
		if ( 0 === $int( 'ix' ) && $int( 'vs' ) >= 8 ) {
			$f |= self::F_NO_INTERACT;
		}
		if ( $mobile && isset( $c['tp'] ) && 0 === $int( 'tp', -1 ) ) {
			$f |= self::F_TOUCH_MISMATCH;
		}
		if ( $tc >= 3 && ! ( $f & ( self::F_SYNTHETIC | self::F_WEBDRIVER ) ) ) {
			$f |= self::F_HUMAN_TOUCH;
		}
		if ( $mv >= 15 && $ln >= 0 && $ln <= 92 && ! ( $f & ( self::F_SYNTHETIC | self::F_WEBDRIVER ) ) ) {
			$f |= self::F_HUMAN_MOUSE;
		}
		if ( ! empty( $s['logged_in'] ) ) {
			$f |= self::F_LOGGED_IN;
		}
		return $f;
	}

	/** Browsers that always send Sec-Fetch-* on same-origin fetches. */
	public static function modern_browser( $ua ) {
		if ( preg_match( '/(?:Chrome|CriOS|Edg|EdgA|OPR)\/(\d+)/', $ua, $m ) ) {
			return (int) $m[1] >= 80;
		}
		if ( preg_match( '/Firefox\/(\d+)/', $ua, $m ) ) {
			return (int) $m[1] >= 90;
		}
		return false; // Safari / unknown: do not judge.
	}

	/**
	 * @param int   $flags Flag bitmask.
	 * @param array $hard  Optional identification: [ 'bot' => bool, 'agent' => bool ].
	 * @return array{score:int,class:string}
	 */
	public static function evaluate( $flags, $hard = array() ) {
		$score = 0;
		foreach ( self::weights() as $bit => $w ) {
			if ( $flags & $bit ) {
				$score += $w[0];
			}
		}
		$score = max( 0, min( 100, $score ) );
		if ( ! empty( $hard['agent'] ) || ( $flags & self::F_SIGNED_AGENT ) ) {
			return array( 'score' => max( 80, $score ), 'class' => 'agent' );
		}
		if ( ! empty( $hard['bot'] ) || ( $flags & self::F_DECLARED_BOT ) ) {
			return array( 'score' => 100, 'class' => 'bot' );
		}
		return array( 'score' => $score, 'class' => $score >= 60 ? 'automation' : ( $score >= 30 ? 'suspect' : 'human' ) );
	}

	/** Names of the flags set in a bitmask. */
	public static function explain( $flags ) {
		$out = array();
		foreach ( self::labels() as $bit => $label ) {
			if ( $flags & $bit ) {
				$out[ $bit ] = $label;
			}
		}
		return $out;
	}

	/** Behavioural flag from page timing: n pages in span seconds. */
	public static function rapid( $pages, $span_seconds ) {
		return $pages >= 4 && ( $span_seconds / max( 1, $pages - 1 ) ) < 1.5;
	}
}
