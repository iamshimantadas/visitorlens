<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Security monitoring: crawler activity, crawler IP verification, flood / DDoS detection, 404 log.
 *
 * Crawlers do not run JavaScript, so this module works server-side on every front-end request
 * that WordPress itself serves (static files delivered directly by the web server are not seen).
 */
class VL_Security {

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'vl_security_scan', array( __CLASS__, 'scan' ) );
		add_action( 'template_redirect', array( __CLASS__, 'on_request' ), 1 );
		self::schedule();
	}

	public static function schedules( $s ) {
		$s['vl_minute'] = array( 'interval' => 60, 'display' => __( 'Every minute (VisitorLens)', 'visitorlens' ) );
		return $s;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( 'vl_security_scan' ) ) {
			wp_schedule_event( time() + 60, 'vl_minute', 'vl_security_scan' );
		}
	}

	private static function t( $n ) {
		return VL_DB::t( $n );
	}

	private static function bucket( $ts = null ) {
		return (int) floor( ( $ts ? $ts : current_time( 'timestamp' ) ) / 60 );
	}

	/* ------------------------------------------------------------------ */
	/* Request hook                                                        */
	/* ------------------------------------------------------------------ */

	public static function on_request() {
		if ( ! VL_Settings::get( 'sec_enabled' ) || is_preview() || is_customize_preview() || is_user_logged_in() ) {
			return;
		}
		$ip = VL_Tracker::client_ip();
		if ( '0.0.0.0' === $ip || VL_Tracker::ip_excluded( $ip ) ) {
			return;
		}
		$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
		$bot = VL_Bots::identify( $ua );

		if ( VL_Settings::get( 'sec_flood' ) ) {
			$n = self::rate_hit( $ip );
			if ( $n >= (int) VL_Settings::get( 'sec_flood_limit', 120 ) ) {
				self::flood( $ip, $n, $bot, $ua );
			}
			if ( VL_Settings::get( 'sec_block' ) && $n >= (int) VL_Settings::get( 'sec_block_limit', 300 ) && ! self::is_trusted( $ip ) ) {
				status_header( 429 );
				nocache_headers();
				header( 'Retry-After: 60' );
				header( 'Content-Type: text/plain; charset=utf-8' );
				echo 'Too Many Requests';
				exit;
			}
		}

		$want_crawl = $bot && VL_Settings::get( 'sec_log_crawlers' );
		$want_404   = VL_Settings::get( 'sec_log_404' );
		if ( ! $want_crawl && ! $want_404 ) {
			return;
		}

		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore
		$uri  = preg_replace( '/[^\x20-\x7E]/', '', $uri );
		$path = (string) strtok( $uri, '?#' );
		$ctx  = array(
			'ip'        => $ip,
			'ua'        => $ua,
			'bot'       => $bot,
			'path'      => mb_substr( '' === $path ? '/' : $path, 0, 190 ),
			'url'       => mb_substr( $uri, 0, 500 ),
			'post_id'   => is_singular() ? (int) get_queried_object_id() : 0,
			'post_type' => is_singular() ? (string) get_post_type( get_queried_object_id() ) : '',
			'ref'       => isset( $_SERVER['HTTP_REFERER'] ) ? mb_substr( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), 0, 300 ) : '', // phpcs:ignore
			'crawl'     => (bool) $want_crawl,
			'log404'    => (bool) $want_404,
		);
		register_shutdown_function( array( __CLASS__, 'log_request' ), $ctx );
	}

	/** Runs at shutdown so the final HTTP status is known. */
	public static function log_request( $c ) {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return;
		}
		$status = (int) http_response_code();
		if ( $status < 100 ) {
			$status = 200;
		}
		$bot = $c['bot'];
		if ( $bot && $c['crawl'] ) {
			$kind = 'crawl';
		} elseif ( 404 === $status && $c['log404'] ) {
			$kind = '404';
		} else {
			return;
		}

		$now  = current_time( 'mysql' );
		$flag = self::is_probe( $c['path'] ) ? 'probe' : '';
		$wpdb->insert(
			self::t( 'requests' ),
			array(
				'ts'        => $now,
				'kind'      => $kind,
				'ip'        => $c['ip'],
				'bot_name'  => $bot ? $bot['name'] : '',
				'bot_class' => $bot ? $bot['class'] : '',
				'ua'        => $c['ua'],
				'path'      => $c['path'],
				'url'       => $c['url'],
				'post_id'   => $c['post_id'],
				'post_type' => $c['post_type'],
				'status'    => $status,
				'referrer'  => $c['ref'],
				'flag'      => $flag,
				'hits'      => 1,
			)
		);

		if ( $bot ) {
			$initial = VL_Bots::can_verify( $bot['name'] ) ? VL_Bots::V_PENDING : VL_Bots::V_UA_ONLY;
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO ' . self::t( 'bot_ips' ) . ' (ip, bot_name, bot_class, verified, first_seen, last_seen, hits) VALUES (%s, %s, %s, %d, %s, %s, 1) ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen), hits = hits + 1, bot_name = VALUES(bot_name), bot_class = VALUES(bot_class)',
					$c['ip'],
					$bot['name'],
					$bot['class'],
					$initial,
					$now,
					$now
				)
			);
		}
	}

	public static function is_probe( $path ) {
		return (bool) preg_match( '#(\.env|wp-config|xmlrpc\.php|phpmyadmin|pma/|/\.git|/\.svn|/vendor/|eval-stdin|\.\./|etc/passwd|wlwmanifest|cgi-bin|\.sql($|\.)|\.bak$|\.zip$|adminer|boaform|/actuator|/solr/|shell\.php|c99|wso\.php|\.aws|/config\.json)#i', $path );
	}

	/* ------------------------------------------------------------------ */
	/* Rate monitor / flood / DDoS                                         */
	/* ------------------------------------------------------------------ */

	/** Count one request for $ip in the current minute and return the new count. */
	private static function rate_hit( $ip ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . self::t( 'rate' ) . ' (ip, bucket, hits) VALUES (%s, %d, 1) ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(hits + 1)',
				$ip,
				self::bucket()
			)
		);
		$n = (int) $wpdb->insert_id;
		return $n > 0 ? $n : 1;
	}

	private static function is_trusted( $ip ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT verified FROM ' . self::t( 'bot_ips' ) . ' WHERE ip = %s', $ip ) ) === VL_Bots::V_OK;
	}

	private static function flood( $ip, $n, $bot, $ua ) {
		global $wpdb;
		$key = 'vl_fl_' . substr( md5( $ip ), 0, 16 );
		$id  = (int) get_transient( $key );
		if ( $id ) {
			if ( 0 === $n % 25 ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'requests' ) . ' SET hits = GREATEST(hits, %d) WHERE id = %d', $n, $id ) );
			}
			return;
		}
		if ( self::is_trusted( $ip ) ) {
			return;
		}
		$wpdb->insert(
			self::t( 'requests' ),
			array(
				'ts'        => current_time( 'mysql' ),
				'kind'      => 'flood',
				'ip'        => $ip,
				'bot_name'  => $bot ? $bot['name'] : '',
				'bot_class' => $bot ? $bot['class'] : '',
				'ua'        => $ua,
				'status'    => VL_Settings::get( 'sec_block' ) ? 429 : 200,
				'hits'      => $n,
				'note'      => sprintf( /* translators: %d requests */ __( '%d requests from one IP within a minute', 'visitorlens' ), $n ),
			)
		);
		set_transient( $key, (int) $wpdb->insert_id, 10 * MINUTE_IN_SECONDS );
	}

	/** Cron (every minute): purge, distributed-spike detection, DNS verification of crawler IPs. */
	public static function scan() {
		global $wpdb;
		if ( ! VL_Settings::get( 'sec_enabled' ) ) {
			return;
		}
		$rate = self::t( 'rate' );
		$b    = self::bucket();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$rate} WHERE bucket < %d", $b - 180 ) );

		if ( VL_Settings::get( 'sec_flood' ) ) {
			$st = self::live_status();
			if ( $st['spike'] && ! get_transient( 'vl_ddos_flag' ) ) {
				set_transient( 'vl_ddos_flag', 1, 15 * MINUTE_IN_SECONDS );
				$wpdb->insert(
					self::t( 'requests' ),
					array(
						'ts'   => current_time( 'mysql' ),
						'kind' => 'ddos',
						'hits' => (int) $st['rpm'],
						'note' => sprintf( /* translators: 1 req/min, 2 IPs, 3 baseline */ __( '~%1$d requests/min from %2$d IPs (normal: ~%3$d/min)', 'visitorlens' ), $st['rpm'], $st['ips'], $st['baseline'] ),
					)
				);
			}
		}
		self::verify_pending( 6, 20 );
	}

	/**
	 * Live traffic figures from the per-minute counters.
	 */
	public static function live_status() {
		global $wpdb;
		$rate = self::t( 'rate' );
		$b    = self::bucket();
		$cur  = $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE(SUM(hits),0) total, COUNT(DISTINCT ip) ips FROM {$rate} WHERE bucket >= %d", $b - 2 ), ARRAY_A );
		$base = $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE(SUM(hits),0) total FROM {$rate} WHERE bucket BETWEEN %d AND %d", $b - 62, $b - 3 ), ARRAY_A );
		$rpm      = (int) round( (int) $cur['total'] / 3 );
		$baseline = (int) round( (int) $base['total'] / 60 );
		$max_ip   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(hits),0) FROM {$rate} WHERE bucket >= %d", $b - 1 ) );
		$spike    = $rpm >= (int) VL_Settings::get( 'sec_ddos_rpm', 300 ) && (int) $cur['ips'] >= (int) VL_Settings::get( 'sec_ddos_ips', 30 ) && $rpm >= 3 * max( 1, $baseline );
		$recent   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t( 'requests' ) . " WHERE kind IN ('flood','ddos') AND ts >= %s", gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 15 * 60 ) ) );

		$level = 'normal';
		if ( $spike || $recent ) {
			$level = 'attack';
		} elseif ( $max_ip >= (int) VL_Settings::get( 'sec_flood_limit', 120 ) * 0.6 || $rpm >= max( 60, 4 * max( 1, $baseline ) ) ) {
			$level = 'elevated';
		}
		return array( 'rpm' => $rpm, 'ips' => (int) $cur['ips'], 'baseline' => $baseline, 'max_ip' => $max_ip, 'spike' => $spike, 'level' => $level );
	}

	public static function verify_pending( $limit = 6, $budget = 20 ) {
		global $wpdb;
		$start = time();
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ip, bot_name FROM ' . self::t( 'bot_ips' ) . ' WHERE verified = 0 ORDER BY last_seen DESC LIMIT %d', $limit ), ARRAY_A );
		$done  = 0;
		foreach ( $rows as $r ) {
			if ( time() - $start > $budget ) {
				break;
			}
			list( $st, $host ) = VL_Bots::verify( $r['ip'], $r['bot_name'] );
			$wpdb->update( self::t( 'bot_ips' ), array( 'verified' => $st, 'hostname' => mb_substr( $host, 0, 255 ), 'checked' => current_time( 'mysql' ) ), array( 'ip' => $r['ip'] ) );
			$done++;
		}
		return $done;
	}

	/** Force re-verification of one IP (used by the admin button). */
	public static function reverify( $ip ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT ip, bot_name FROM ' . self::t( 'bot_ips' ) . ' WHERE ip = %s', $ip ), ARRAY_A );
		if ( ! $row ) {
			return false;
		}
		list( $st, $host ) = VL_Bots::verify( $row['ip'], $row['bot_name'] );
		$wpdb->update( self::t( 'bot_ips' ), array( 'verified' => $st, 'hostname' => mb_substr( $host, 0, 255 ), 'checked' => current_time( 'mysql' ) ), array( 'ip' => $ip ) );
		return $st;
	}

	/* ------------------------------------------------------------------ */
	/* Reports                                                             */
	/* ------------------------------------------------------------------ */

	private static function q( $sql, $args ) {
		global $wpdb;
		return $args ? $wpdb->prepare( $sql, $args ) : $sql; // phpcs:ignore
	}

	/**
	 * Build WHERE for the request log.
	 *
	 * @param array $r Range.
	 * @param array $f Filters: kind, bot, class, ip, q, status, post_type, verified, flag.
	 */
	private static function where( $r, $f = array(), $a = 'r' ) {
		global $wpdb;
		$w    = array( "{$a}.ts BETWEEN %s AND %s" );
		$args = array( $r['from'], $r['to'] );
		if ( ! empty( $f['kind'] ) ) {
			$kinds = (array) $f['kind'];
			$w[]   = "{$a}.kind IN (" . implode( ',', array_fill( 0, count( $kinds ), '%s' ) ) . ')';
			$args  = array_merge( $args, $kinds );
		}
		foreach ( array( 'bot' => 'bot_name', 'class' => 'bot_class', 'post_type' => 'post_type', 'flag' => 'flag' ) as $k => $col ) {
			if ( isset( $f[ $k ] ) && '' !== $f[ $k ] ) {
				$w[]    = "{$a}.{$col} = %s";
				$args[] = $f[ $k ];
			}
		}
		if ( ! empty( $f['ip'] ) ) {
			if ( false !== strpos( $f['ip'], '*' ) ) {
				$w[]    = "{$a}.ip LIKE %s";
				$args[] = str_replace( '*', '%', $wpdb->esc_like( $f['ip'] ) );
			} else {
				$w[]    = "{$a}.ip = %s";
				$args[] = $f['ip'];
			}
		}
		if ( isset( $f['status'] ) && '' !== $f['status'] ) {
			$w[]    = "{$a}.status = %d";
			$args[] = (int) $f['status'];
		}
		if ( ! empty( $f['q'] ) ) {
			$w[]    = "({$a}.path LIKE %s OR {$a}.url LIKE %s)";
			$like   = '%' . $wpdb->esc_like( $f['q'] ) . '%';
			$args[] = $like;
			$args[] = $like;
		}
		if ( isset( $f['verified'] ) && '' !== $f['verified'] ) {
			$w[]    = "{$a}.ip IN (SELECT ip FROM " . self::t( 'bot_ips' ) . ' WHERE verified = %d)';
			$args[] = (int) $f['verified'];
		}
		return array( implode( ' AND ', $w ), $args );
	}

	public static function summary( $r ) {
		global $wpdb;
		$req = self::t( 'requests' );
		list( $w, $a ) = self::where( $r );
		$row = $wpdb->get_row(
			self::q( "SELECT
				COALESCE(SUM(r.kind = 'crawl'),0) crawls,
				COUNT(DISTINCT CASE WHEN r.kind = 'crawl' THEN r.ip END) crawler_ips,
				COALESCE(SUM(r.kind = 'crawl' AND r.bot_class = 'search'),0) search_crawls,
				COALESCE(SUM(r.kind = 'crawl' AND r.bot_class = 'ai'),0) ai_crawls,
				COALESCE(SUM(r.status = 404 AND r.kind IN ('crawl','404')),0) errors404,
				COUNT(DISTINCT CASE WHEN r.status = 404 AND r.kind IN ('crawl','404') THEN r.path END) paths404,
				COALESCE(SUM(r.flag = 'probe'),0) probes,
				COALESCE(SUM(r.kind = 'flood'),0) floods,
				COALESCE(SUM(r.kind = 'ddos'),0) ddos
				FROM {$req} r WHERE {$w}", $a ),
			ARRAY_A
		);
		$bi  = self::t( 'bot_ips' );
		$row = $row ? $row : array();
		$row['spoofed']  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$bi} WHERE verified = %d AND last_seen BETWEEN %s AND %s", VL_Bots::V_SPOOFED, $r['from'], $r['to'] ) );
		$row['verified'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$bi} WHERE verified = %d AND last_seen BETWEEN %s AND %s", VL_Bots::V_OK, $r['from'], $r['to'] ) );
		return $row;
	}

	/** Daily series of crawl requests per bot class (stacked chart). */
	public static function crawl_series( $r ) {
		global $wpdb;
		$keys = VL_Stats::buckets( $r );
		$out  = array();
		foreach ( array_keys( VL_Bots::class_labels() ) as $cl ) {
			$out[ $cl ] = array_fill_keys( $keys, 0 );
		}
		list( $w, $a ) = self::where( $r, array( 'kind' => 'crawl' ) );
		$b    = self::bucket_expr( 'r.ts', $r['group'] );
		$rows = $wpdb->get_results( self::q( "SELECT {$b} k, r.bot_class c, COUNT(*) n FROM " . self::t( 'requests' ) . " r WHERE {$w} GROUP BY k, r.bot_class", $a ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$k = 'hour' === $r['group'] ? substr( $row['k'], 0, 13 ) : $row['k'];
			if ( isset( $out[ $row['c'] ][ $k ] ) ) {
				$out[ $row['c'] ][ $k ] = (int) $row['n'];
			}
		}
		return $out;
	}

	public static function errors_series( $r ) {
		global $wpdb;
		$keys = VL_Stats::buckets( $r );
		$out  = array_fill_keys( $keys, array( 'human' => 0, 'bot' => 0 ) );
		list( $w, $a ) = self::where( $r, array( 'kind' => array( 'crawl', '404' ), 'status' => 404 ) );
		$b    = self::bucket_expr( 'r.ts', $r['group'] );
		$rows = $wpdb->get_results( self::q( "SELECT {$b} k, SUM(r.kind = '404') h, SUM(r.kind = 'crawl') b FROM " . self::t( 'requests' ) . " r WHERE {$w} GROUP BY k", $a ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$k = 'hour' === $r['group'] ? substr( $row['k'], 0, 13 ) : $row['k'];
			if ( isset( $out[ $k ] ) ) {
				$out[ $k ] = array( 'human' => (int) $row['h'], 'bot' => (int) $row['b'] );
			}
		}
		return $out;
	}

	private static function bucket_expr( $col, $group ) {
		if ( 'hour' === $group ) {
			return "CONCAT(DATE({$col}), ' ', LPAD(HOUR({$col}), 2, '0'))";
		}
		if ( 'month' === $group ) {
			return "CONCAT(YEAR({$col}), '-', LPAD(MONTH({$col}), 2, '0'))";
		}
		return "DATE({$col})";
	}

	/** Crawler activity grouped by bot. */
	public static function bots( $r, $f = array() ) {
		global $wpdb;
		$f['kind'] = 'crawl';
		list( $w, $a ) = self::where( $r, $f );
		return (array) $wpdb->get_results(
			self::q( 'SELECT r.bot_name, r.bot_class, COUNT(*) requests, COUNT(DISTINCT r.ip) ips, COUNT(DISTINCT r.path) pages, SUM(r.status = 404) errors, MAX(r.ts) last_seen FROM ' . self::t( 'requests' ) . " r WHERE {$w} GROUP BY r.bot_name, r.bot_class ORDER BY requests DESC LIMIT 60", $a ),
			ARRAY_A
		);
	}

	/** Which pages / posts were crawled the most. */
	public static function crawled_pages( $r, $f = array(), $limit = 25, $offset = 0 ) {
		global $wpdb;
		$f['kind'] = 'crawl';
		list( $w, $a ) = self::where( $r, $f );
		$req   = self::t( 'requests' );
		$total = (int) $wpdb->get_var( self::q( "SELECT COUNT(DISTINCT r.path) FROM {$req} r WHERE {$w}", $a ) );
		$rows  = (array) $wpdb->get_results(
			self::q( "SELECT r.path, MAX(r.post_id) post_id, MAX(r.post_type) post_type, COUNT(*) crawls, COUNT(DISTINCT r.bot_name) bots, COUNT(DISTINCT r.ip) ips, MAX(r.ts) last_seen, MAX(r.status) status, GROUP_CONCAT(DISTINCT r.bot_name ORDER BY r.bot_name SEPARATOR ', ') bot_list FROM {$req} r WHERE {$w} GROUP BY r.path ORDER BY crawls DESC, r.path ASC LIMIT %d OFFSET %d", array_merge( $a, array( (int) $limit, (int) $offset ) ) ),
			ARRAY_A
		);
		return array( 'rows' => $rows, 'total' => $total );
	}

	public static function crawl_by_type( $r, $f = array() ) {
		global $wpdb;
		$f['kind'] = 'crawl';
		list( $w, $a ) = self::where( $r, $f );
		return (array) $wpdb->get_results( self::q( "SELECT IF(r.post_type = '', '(non-post URL)', r.post_type) label, COUNT(*) visits, COUNT(DISTINCT r.path) pages FROM " . self::t( 'requests' ) . " r WHERE {$w} GROUP BY label ORDER BY visits DESC LIMIT 12", $a ), ARRAY_A );
	}

	/** Raw log rows. */
	public static function log( $r, $f = array(), $limit = 25, $offset = 0 ) {
		global $wpdb;
		list( $w, $a ) = self::where( $r, $f );
		$req   = self::t( 'requests' );
		$total = (int) $wpdb->get_var( self::q( "SELECT COUNT(*) FROM {$req} r WHERE {$w}", $a ) );
		$rows  = (array) $wpdb->get_results(
			self::q( "SELECT r.*, b.verified, b.hostname FROM {$req} r LEFT JOIN " . self::t( 'bot_ips' ) . " b ON b.ip = r.ip WHERE {$w} ORDER BY r.id DESC LIMIT %d OFFSET %d", array_merge( $a, array( (int) $limit, (int) $offset ) ) ),
			ARRAY_A
		);
		return array( 'rows' => $rows, 'total' => $total );
	}

	/** Crawler IP registry. */
	public static function bot_ips( $r, $f = array(), $limit = 25, $offset = 0 ) {
		global $wpdb;
		$bi   = self::t( 'bot_ips' );
		$w    = array( 'b.last_seen BETWEEN %s AND %s' );
		$args = array( $r['from'], $r['to'] );
		if ( isset( $f['verified'] ) && '' !== $f['verified'] ) {
			$w[]    = 'b.verified = %d';
			$args[] = (int) $f['verified'];
		}
		if ( ! empty( $f['class'] ) ) {
			$w[]    = 'b.bot_class = %s';
			$args[] = $f['class'];
		}
		if ( ! empty( $f['bot'] ) ) {
			$w[]    = 'b.bot_name = %s';
			$args[] = $f['bot'];
		}
		if ( ! empty( $f['ip'] ) ) {
			$w[]    = 'b.ip LIKE %s';
			$args[] = str_replace( '*', '%', $wpdb->esc_like( $f['ip'] ) ) . ( false === strpos( $f['ip'], '*' ) ? '%' : '' );
		}
		$where = implode( ' AND ', $w );
		$total = (int) $wpdb->get_var( self::q( "SELECT COUNT(*) FROM {$bi} b WHERE {$where}", $args ) );
		$rows  = (array) $wpdb->get_results( self::q( "SELECT b.* FROM {$bi} b WHERE {$where} ORDER BY b.verified = 2 DESC, b.last_seen DESC LIMIT %d OFFSET %d", array_merge( $args, array( (int) $limit, (int) $offset ) ) ), ARRAY_A );
		return array( 'rows' => $rows, 'total' => $total );
	}

	public static function bot_ip_counts( $r ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT verified v, COUNT(*) c FROM ' . self::t( 'bot_ips' ) . ' WHERE last_seen BETWEEN %s AND %s GROUP BY verified', $r['from'], $r['to'] ), ARRAY_A );
		$out  = array( 0 => 0, 1 => 0, 2 => 0, 3 => 0 );
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['v'] ] = (int) $row['c'];
		}
		return $out;
	}

	/** 404 pages, grouped. */
	public static function errors404( $r, $f = array(), $limit = 25, $offset = 0 ) {
		global $wpdb;
		$f['kind']   = array( 'crawl', '404' );
		$f['status'] = 404;
		list( $w, $a ) = self::where( $r, $f );
		$req   = self::t( 'requests' );
		$total = (int) $wpdb->get_var( self::q( "SELECT COUNT(DISTINCT r.path) FROM {$req} r WHERE {$w}", $a ) );
		$rows  = (array) $wpdb->get_results(
			self::q( "SELECT r.path, COUNT(*) hits, COUNT(DISTINCT r.ip) ips, SUM(r.kind = '404') human, SUM(r.kind = 'crawl') bot, MAX(r.ts) last_seen, MAX(r.flag) flag, MAX(NULLIF(r.referrer,'')) referrer FROM {$req} r WHERE {$w} GROUP BY r.path ORDER BY hits DESC, r.path ASC LIMIT %d OFFSET %d", array_merge( $a, array( (int) $limit, (int) $offset ) ) ),
			ARRAY_A
		);
		return array( 'rows' => $rows, 'total' => $total );
	}

	/** IPs that hit many different non-existing URLs (scanners). */
	public static function scanners( $r, $min = 8 ) {
		global $wpdb;
		list( $w, $a ) = self::where( $r, array( 'kind' => array( 'crawl', '404' ), 'status' => 404 ) );
		return (array) $wpdb->get_results(
			self::q( 'SELECT r.ip, COUNT(*) hits, COUNT(DISTINCT r.path) paths, SUM(r.flag = \'probe\') probes, MAX(r.bot_name) bot_name, MAX(r.ts) last_seen FROM ' . self::t( 'requests' ) . " r WHERE {$w} GROUP BY r.ip HAVING paths >= %d ORDER BY paths DESC LIMIT 25", array_merge( $a, array( (int) $min ) ) ),
			ARRAY_A
		);
	}

	public static function incidents( $r, $limit = 50 ) {
		global $wpdb;
		list( $w, $a ) = self::where( $r, array( 'kind' => array( 'flood', 'ddos' ) ) );
		return (array) $wpdb->get_results( self::q( 'SELECT r.* FROM ' . self::t( 'requests' ) . " r WHERE {$w} ORDER BY r.id DESC LIMIT %d", array_merge( $a, array( (int) $limit ) ) ), ARRAY_A );
	}

	/** Requests per minute for the last $minutes minutes. */
	public static function rate_series( $minutes = 60 ) {
		global $wpdb;
		$b    = self::bucket();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT bucket, SUM(hits) h, COUNT(DISTINCT ip) ips FROM ' . self::t( 'rate' ) . ' WHERE bucket > %d GROUP BY bucket', $b - $minutes ), ARRAY_A );
		$map  = array();
		foreach ( $rows as $row ) {
			$map[ (int) $row['bucket'] ] = $row;
		}
		$out = array();
		for ( $i = $b - $minutes + 1; $i <= $b; $i++ ) {
			$out[] = array( 'label' => gmdate( 'H:i', $i * 60 ), 'hits' => isset( $map[ $i ] ) ? (int) $map[ $i ]['h'] : 0, 'ips' => isset( $map[ $i ] ) ? (int) $map[ $i ]['ips'] : 0 );
		}
		return $out;
	}

	public static function top_ips_now( $minutes = 15, $limit = 10 ) {
		global $wpdb;
		$b = self::bucket();
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.ip, t.hits, t.peak, b.bot_name, b.verified FROM (SELECT ip, SUM(hits) hits, MAX(hits) peak FROM ' . self::t( 'rate' ) . ' WHERE bucket > %d GROUP BY ip ORDER BY hits DESC LIMIT %d) t LEFT JOIN ' . self::t( 'bot_ips' ) . ' b ON b.ip = t.ip ORDER BY t.hits DESC',
				$b - $minutes,
				$limit
			),
			ARRAY_A
		);
	}

	/** Reverse-DNS cheat sheet rows for the UI. */
	public static function bot_name_list() {
		return array_keys( VL_Bots::signatures() );
	}
}
