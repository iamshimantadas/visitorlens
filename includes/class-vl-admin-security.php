<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Security screen (crawlers, crawler IPs, DDoS, 404s) and the Export screen.
 */
class VL_Admin_Security {

	const PER = 25;

	public static function init() {
		add_action( 'admin_post_vl_verify_ips', array( __CLASS__, 'handle_verify' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	private static function u( $tab, $extra = array() ) {
		return VL_Admin::url( 'vl-security', array_merge( array( 'vl_tab' => 'overview' === $tab ? null : $tab ), $extra ), array() );
	}

	private static function tabs( $cur ) {
		$tabs = array(
			'overview' => array( __( 'Overview', 'visitorlens' ), 'dashboard' ),
			'crawlers' => array( __( 'Crawlers', 'visitorlens' ), 'admin-site-alt3' ),
			'ips'      => array( __( 'Crawler IPs', 'visitorlens' ), 'networking' ),
			'ddos'     => array( __( 'DDoS & floods', 'visitorlens' ), 'warning' ),
			'errors'   => array( __( '404 errors', 'visitorlens' ), 'dismiss' ),
		);
		echo '<div class="vl-tabs" role="tablist">';
		foreach ( $tabs as $k => $t ) {
			printf( '<a role="tab" class="%s" href="%s"><span class="dashicons dashicons-%s"></span>%s</a>', $k === $cur ? 'on' : '', esc_url( self::u( $k ) ), esc_attr( $t[1] ), esc_html( $t[0] ) );
		}
		echo '</div>';
	}

	private static function badge( $text, $tone = 'gray' ) {
		return '<span class="vl-badge b-' . esc_attr( $tone ) . '">' . esc_html( $text ) . '</span>';
	}

	private static function ver_badge( $v ) {
		$tone = array( 0 => 'gray', 1 => 'green', 2 => 'red', 3 => 'amber' );
		return self::badge( VL_Bots::verified_label( $v ), isset( $tone[ (int) $v ] ) ? $tone[ (int) $v ] : 'gray' );
	}

	private static function class_badge( $c ) {
		$l = VL_Bots::class_labels();
		return self::badge( isset( $l[ $c ] ) ? $l[ $c ] : $c, 'search' === $c ? 'blue' : ( 'ai' === $c ? 'purple' : 'gray' ) );
	}

	private static function g( $k, $default = '' ) {
		return isset( $_GET[ $k ] ) && is_scalar( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : $default; // phpcs:ignore
	}

	private static function select( $name, $opts, $cur ) {
		$h = '<select name="' . esc_attr( $name ) . '">';
		foreach ( $opts as $k => $l ) {
			$h .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( (string) $cur, (string) $k, false ), esc_html( $l ) );
		}
		return $h . '</select>';
	}

	private static function page_cell( $row ) {
		$title = ! empty( $row['post_id'] ) ? get_the_title( (int) $row['post_id'] ) : '';
		$html  = '<b>' . esc_html( $title ? wp_trim_words( $title, 12, '…' ) : $row['path'] ) . '</b>';
		if ( $title ) {
			$html .= '<br><small>' . esc_html( $row['path'] ) . '</small>';
		}
		if ( ! empty( $row['post_type'] ) ) {
			$html .= ' ' . self::badge( $row['post_type'] );
		}
		return $html;
	}

	private static function not_enabled() {
		if ( VL_Settings::get( 'sec_enabled' ) ) {
			return;
		}
		echo '<div class="vl-alert warn"><span class="dashicons dashicons-warning"></span><div><b>' . esc_html__( 'Security monitoring is turned off.', 'visitorlens' ) . '</b> ' . esc_html__( 'Nothing is being recorded.', 'visitorlens' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=vl-settings' ) ) . '">' . esc_html__( 'Enable it in Settings', 'visitorlens' ) . '</a></div></div>';
	}

	/* ------------------------------------------------------------------ */
	/* Security screen                                                     */
	/* ------------------------------------------------------------------ */

	public static function page() {
		$tab = self::g( 'vl_tab', 'overview' );
		if ( ! in_array( $tab, array( 'overview', 'crawlers', 'ips', 'ddos', 'errors' ), true ) ) {
			$tab = 'overview';
		}
		VL_Admin::head( __( 'Security', 'visitorlens' ), array( 'vl_tab' ), 'ddos' === $tab ? false : 'range' );
		self::tabs( $tab );
		self::not_enabled();
		$m = 'tab_' . $tab;
		self::$m( VL_Admin::$r );
		VL_Admin::foot();
	}

	private static function tab_overview( $r ) {
		$s    = VL_Security::summary( $r );
		$live = VL_Security::live_status();
		self::live_banner( $live );

		echo '<div class="vl-kpis">';
		echo VL_Admin::kpi( __( 'Crawler requests', 'visitorlens' ), number_format_i18n( $s['crawls'] ), sprintf( /* translators: %s number */ __( '%s from search engines', 'visitorlens' ), number_format_i18n( $s['search_crawls'] ) ), 'blue' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Crawler IPs', 'visitorlens' ), number_format_i18n( $s['crawler_ips'] ), sprintf( /* translators: %s number */ __( '%s verified', 'visitorlens' ), number_format_i18n( $s['verified'] ) ), 'green' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Fake crawlers', 'visitorlens' ), number_format_i18n( $s['spoofed'] ), __( 'Claim to be a search engine, fail DNS check', 'visitorlens' ), $s['spoofed'] ? 'red' : '' ); // phpcs:ignore
		echo VL_Admin::kpi( __( '404 errors', 'visitorlens' ), number_format_i18n( $s['errors404'] ), sprintf( /* translators: %s number */ __( '%s distinct URLs', 'visitorlens' ), number_format_i18n( $s['paths404'] ) ), 'amber' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Probe requests', 'visitorlens' ), number_format_i18n( $s['probes'] ), __( 'wp-config, .env, xmlrpc, shells…', 'visitorlens' ), $s['probes'] ? 'red' : '' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Flood / DDoS incidents', 'visitorlens' ), number_format_i18n( $s['floods'] + $s['ddos'] ), sprintf( /* translators: 1 floods 2 spikes */ __( '%1$s flood · %2$s spike', 'visitorlens' ), (int) $s['floods'], (int) $s['ddos'] ), ( $s['floods'] + $s['ddos'] ) ? 'red' : '' ); // phpcs:ignore
		echo '</div>';

		$series = array();
		$cls    = VL_Bots::class_labels();
		$pal    = array( 'search' => '#2a78d6', 'social' => '#eb6834', 'ai' => '#1baf7a', 'seo' => '#eda100', 'monitor' => '#e87ba4', 'tool' => '#008300', 'other' => '#6250d6' );
		$cs     = VL_Security::crawl_series( $r );
		foreach ( $cs as $c => $data ) {
			if ( array_sum( $data ) ) {
				$series[] = array( 'name' => $cls[ $c ], 'data' => array_values( $data ), 'color' => $pal[ $c ] );
			}
		}
		$labels = array_keys( reset( $cs ) );
		$short  = array_map( function ( $k ) use ( $r ) {
			return 'hour' === $r['group'] ? substr( $k, 11 ) . 'h' : ( 'month' === $r['group'] ? $k : substr( $k, 5 ) );
		}, $labels );

		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Crawler activity over time', 'visitorlens' ), $series ? VL_Admin::chart( array( 'type' => 'stack', 'labels' => $labels, 'short' => $short, 'series' => $series, 'height' => 250 ) ) : '<p class="vl-empty">' . esc_html__( 'No crawler requests recorded yet.', 'visitorlens' ) . '</p>', 'wide' );

		$bots = array_slice( VL_Security::bots( $r ), 0, 8 );
		$rows = array();
		foreach ( $bots as $b ) {
			$rows[] = array( '<b>' . esc_html( $b['bot_name'] ) . '</b> ' . self::class_badge( $b['bot_class'] ), number_format_i18n( $b['requests'] ), number_format_i18n( $b['ips'] ), number_format_i18n( $b['pages'] ), esc_html( substr( $b['last_seen'], 0, 16 ) ) );
		}
		VL_Admin::panel( __( 'Most active crawlers', 'visitorlens' ), VL_Admin::table( array( __( 'Bot', 'visitorlens' ), __( 'Requests', 'visitorlens' ), 'IPs', __( 'Pages', 'visitorlens' ), __( 'Last seen', 'visitorlens' ) ), $rows, array( 1, 2, 3 ) ), '', '<a href="' . esc_url( self::u( 'crawlers' ) ) . '">' . esc_html__( 'All crawlers →', 'visitorlens' ) . '</a>' );

		$types = VL_Security::crawl_by_type( $r );
		$items = array();
		foreach ( $types as $t ) {
			$items[] = array( 'label' => $t['label'], 'value' => (int) $t['visits'] );
		}
		VL_Admin::panel( __( 'What crawlers request', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'donut', 'items' => $items ) ) );

		$cp   = VL_Security::crawled_pages( $r, array(), 8, 0 );
		$rows = array();
		foreach ( $cp['rows'] as $x ) {
			$rows[] = array( self::page_cell( $x ), number_format_i18n( $x['crawls'] ), '<small>' . esc_html( wp_trim_words( $x['bot_list'], 6, '…' ) ) . '</small>' );
		}
		VL_Admin::panel( __( 'Most crawled pages & posts', 'visitorlens' ), VL_Admin::table( array( __( 'Page', 'visitorlens' ), __( 'Crawls', 'visitorlens' ), __( 'Crawled by', 'visitorlens' ) ), $rows, array( 1 ) ), '', '<a href="' . esc_url( self::u( 'crawlers' ) ) . '">' . esc_html__( 'See all →', 'visitorlens' ) . '</a>' );

		$e    = VL_Security::errors404( $r, array(), 8, 0 );
		$rows = array();
		foreach ( $e['rows'] as $x ) {
			$rows[] = array( '<code>' . esc_html( $x['path'] ) . '</code>' . ( $x['flag'] ? ' ' . self::badge( 'probe', 'red' ) : '' ), number_format_i18n( $x['hits'] ), number_format_i18n( $x['ips'] ) );
		}
		VL_Admin::panel( __( 'Top 404 URLs', 'visitorlens' ), VL_Admin::table( array( 'URL', __( 'Hits', 'visitorlens' ), 'IPs' ), $rows, array( 1, 2 ) ), '', '<a href="' . esc_url( self::u( 'errors' ) ) . '">' . esc_html__( 'All 404s →', 'visitorlens' ) . '</a>' );
		echo '</div>';

		self::limits_note();
	}

	private static function limits_note() {
		echo '<div class="vl-alert info"><span class="dashicons dashicons-info-outline"></span><div><b>' . esc_html__( 'How detection works', 'visitorlens' ) . '</b><br>' . esc_html__( 'Crawlers do not run JavaScript, so they are detected on the server while WordPress builds the page. Pages served entirely from a full-page cache (CDN, host cache, caching plugin) or static files never reach WordPress and will not be logged. Behind Cloudflare or another proxy, set “Visitor IP source” in Settings so real IPs are recorded. DDoS detection reports traffic patterns; it cannot stop a large attack – use your host or a CDN firewall for that.', 'visitorlens' ) . '</div></div>';
	}

	private static function live_banner( $live ) {
		$map = array(
			'normal'   => array( 'ok', __( 'Traffic looks normal', 'visitorlens' ), 'yes-alt' ),
			'elevated' => array( 'warn', __( 'Traffic is elevated', 'visitorlens' ), 'warning' ),
			'attack'   => array( 'bad', __( 'Possible attack in progress', 'visitorlens' ), 'shield-alt' ),
		);
		$l = $map[ $live['level'] ];
		printf(
			'<div class="vl-alert %1$s"><span class="dashicons dashicons-%2$s"></span><div><b>%3$s</b> &nbsp; %4$s</div></div>',
			esc_attr( $l[0] ),
			esc_attr( $l[2] ),
			esc_html( $l[1] ),
			esc_html( sprintf( /* translators: 1 rpm 2 ips 3 baseline 4 max */ __( '%1$s req/min now · %2$s IPs · normal %3$s req/min · busiest IP %4$s req/min', 'visitorlens' ), number_format_i18n( $live['rpm'] ), number_format_i18n( $live['ips'] ), number_format_i18n( $live['baseline'] ), number_format_i18n( $live['max_ip'] ) ) )
		);
	}

	private static function tab_crawlers( $r ) {
		$f = array(
			'bot'   => self::g( 'bot' ),
			'class' => self::g( 'cls' ),
			'q'     => self::g( 'q' ),
		);
		$bots = array( '' => __( 'All bots', 'visitorlens' ) );
		foreach ( VL_Security::bot_name_list() as $n ) {
			$bots[ $n ] = $n;
		}
		$cls = array( '' => __( 'All classes', 'visitorlens' ) ) + VL_Bots::class_labels();
		echo '<form method="get" class="vl-bar vl-filterbar"><input type="hidden" name="page" value="vl-security"><input type="hidden" name="vl_tab" value="crawlers">';
		self::keep_range();
		echo self::select( 'bot', $bots, $f['bot'] ) . self::select( 'cls', $cls, $f['class'] ); // phpcs:ignore
		echo '<input type="search" name="q" placeholder="' . esc_attr__( 'Filter by URL path…', 'visitorlens' ) . '" value="' . esc_attr( $f['q'] ) . '"><button class="button">' . esc_html__( 'Filter', 'visitorlens' ) . '</button></form>';

		$extra = array( 'vl_tab' => 'crawlers', 'bot' => $f['bot'] ? $f['bot'] : null, 'cls' => $f['class'] ? $f['class'] : null, 'q' => $f['q'] ? $f['q'] : null );

		$rows = array();
		foreach ( VL_Security::bots( $r, $f ) as $b ) {
			$rows[] = array( '<b>' . esc_html( $b['bot_name'] ) . '</b>', self::class_badge( $b['bot_class'] ), number_format_i18n( $b['requests'] ), number_format_i18n( $b['ips'] ), number_format_i18n( $b['pages'] ), (int) $b['errors'] ? '<span class="vl-neg">' . number_format_i18n( $b['errors'] ) . '</span>' : '0', esc_html( substr( $b['last_seen'], 0, 16 ) ) );
		}
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Crawlers detected', 'visitorlens' ), VL_Admin::table( array( __( 'Bot', 'visitorlens' ), __( 'Class', 'visitorlens' ), __( 'Requests', 'visitorlens' ), 'IPs', __( 'Pages', 'visitorlens' ), '404', __( 'Last seen', 'visitorlens' ) ), $rows, array( 2, 3, 4, 5 ) ), 'wide' );

		$paged = max( 1, (int) self::g( 'paged', 1 ) );
		$cp    = VL_Security::crawled_pages( $r, $f, self::PER, ( $paged - 1 ) * self::PER );
		$rows  = array();
		foreach ( $cp['rows'] as $x ) {
			$rows[] = array( self::page_cell( $x ), number_format_i18n( $x['crawls'] ), number_format_i18n( $x['bots'] ), number_format_i18n( $x['ips'] ), '<small>' . esc_html( $x['bot_list'] ) . '</small>', esc_html( substr( $x['last_seen'], 0, 16 ) ) );
		}
		VL_Admin::panel( __( 'Which pages & posts were crawled', 'visitorlens' ), VL_Admin::table( array( __( 'Page / post', 'visitorlens' ), __( 'Crawls', 'visitorlens' ), __( 'Bots', 'visitorlens' ), 'IPs', __( 'Crawled by', 'visitorlens' ), __( 'Last crawl', 'visitorlens' ) ), $rows, array( 1, 2, 3 ) ) . VL_Admin::pager( 'vl-security', $cp['total'], self::PER, $paged, $extra ), 'wide' );

		$log  = VL_Security::log( $r, array_merge( $f, array( 'kind' => 'crawl' ) ), 20, 0 );
		$rows = array();
		foreach ( $log['rows'] as $x ) {
			$rows[] = array( esc_html( substr( $x['ts'], 5, 11 ) ), '<b>' . esc_html( $x['bot_name'] ) . '</b>', '<code>' . esc_html( $x['ip'] ) . '</code> ' . self::ver_badge( $x['verified'] ), '<small>' . esc_html( $x['path'] ) . '</small>', self::status_badge( $x['status'] ) );
		}
		VL_Admin::panel( __( 'Latest crawler requests', 'visitorlens' ), VL_Admin::table( array( __( 'Time', 'visitorlens' ), 'Bot', 'IP', 'URL', __( 'Status', 'visitorlens' ) ), $rows ), 'wide' );
		echo '</div>';
		self::limits_note();
	}

	private static function status_badge( $s ) {
		$s = (int) $s;
		return self::badge( (string) $s, $s >= 500 ? 'red' : ( $s >= 400 ? 'amber' : ( $s >= 300 ? 'gray' : 'green' ) ) );
	}

	private static function keep_range() {
		foreach ( array( 'vl_range', 'vl_from', 'vl_to' ) as $k ) {
			$v = self::g( $k );
			if ( '' !== $v ) {
				echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
			}
		}
	}

	private static function tab_ips( $r ) {
		$counts = VL_Security::bot_ip_counts( $r );
		echo '<div class="vl-kpis">';
		echo VL_Admin::kpi( __( 'Verified', 'visitorlens' ), number_format_i18n( $counts[1] ), __( 'Reverse + forward DNS match', 'visitorlens' ), 'green' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Fake / spoofed', 'visitorlens' ), number_format_i18n( $counts[2] ), __( 'Claimed bot, DNS says no', 'visitorlens' ), $counts[2] ? 'red' : '' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'User-agent only', 'visitorlens' ), number_format_i18n( $counts[3] ), __( 'Bot publishes no DNS check', 'visitorlens' ), 'amber' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Pending', 'visitorlens' ), number_format_i18n( $counts[0] ), __( 'Checked automatically every minute', 'visitorlens' ) ); // phpcs:ignore
		echo '</div>';

		$f    = array( 'verified' => self::g( 'ver' ), 'class' => self::g( 'cls' ), 'bot' => self::g( 'bot' ), 'ip' => self::g( 'ip' ) );
		$bots = array( '' => __( 'All bots', 'visitorlens' ) );
		foreach ( VL_Security::bot_name_list() as $n ) {
			$bots[ $n ] = $n;
		}
		$ver = array( '' => __( 'Any status', 'visitorlens' ), '1' => __( 'Verified', 'visitorlens' ), '2' => __( 'Fake / spoofed', 'visitorlens' ), '3' => __( 'User-agent only', 'visitorlens' ), '0' => __( 'Pending', 'visitorlens' ) );
		$cls = array( '' => __( 'All classes', 'visitorlens' ) ) + VL_Bots::class_labels();
		echo '<form method="get" class="vl-bar vl-filterbar"><input type="hidden" name="page" value="vl-security"><input type="hidden" name="vl_tab" value="ips">';
		self::keep_range();
		echo self::select( 'ver', $ver, $f['verified'] ) . self::select( 'cls', $cls, $f['class'] ) . self::select( 'bot', $bots, $f['bot'] ); // phpcs:ignore
		echo '<input type="search" name="ip" placeholder="' . esc_attr__( 'IP (66.249.*)', 'visitorlens' ) . '" value="' . esc_attr( $f['ip'] ) . '"><button class="button">' . esc_html__( 'Filter', 'visitorlens' ) . '</button>';
		$verify = wp_nonce_url( admin_url( 'admin-post.php?action=vl_verify_ips' ), 'vl_verify_ips' );
		echo '<a class="button vl-right" href="' . esc_url( $verify ) . '"><span class="dashicons dashicons-update"></span> ' . esc_html__( 'Verify pending now', 'visitorlens' ) . '</a></form>';

		$paged = max( 1, (int) self::g( 'paged', 1 ) );
		$d     = VL_Security::bot_ips( $r, $f, self::PER, ( $paged - 1 ) * self::PER );
		$rows  = array();
		foreach ( $d['rows'] as $x ) {
			$again = wp_nonce_url( admin_url( 'admin-post.php?action=vl_verify_ips&ip=' . rawurlencode( $x['ip'] ) ), 'vl_verify_ips' );
			$rows[] = array(
				'<code>' . esc_html( $x['ip'] ) . '</code>',
				'<b>' . esc_html( $x['bot_name'] ) . '</b> ' . self::class_badge( $x['bot_class'] ),
				self::ver_badge( $x['verified'] ),
				'<small>' . esc_html( $x['hostname'] ? $x['hostname'] : '—' ) . '</small>',
				number_format_i18n( $x['hits'] ),
				esc_html( substr( $x['first_seen'], 0, 10 ) ),
				esc_html( substr( $x['last_seen'], 0, 16 ) ),
				'<a href="' . esc_url( $again ) . '">' . esc_html__( 'Re-check', 'visitorlens' ) . '</a>',
			);
		}
		$extra = array( 'vl_tab' => 'ips', 'ver' => '' !== $f['verified'] ? $f['verified'] : null, 'cls' => $f['class'] ? $f['class'] : null, 'bot' => $f['bot'] ? $f['bot'] : null, 'ip' => $f['ip'] ? $f['ip'] : null );
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'IP addresses of crawlers', 'visitorlens' ), VL_Admin::table( array( 'IP', 'Bot', __( 'Verification', 'visitorlens' ), __( 'Reverse DNS host', 'visitorlens' ), __( 'Requests', 'visitorlens' ), __( 'First seen', 'visitorlens' ), __( 'Last seen', 'visitorlens' ), '' ), $rows, array( 4 ) ) . VL_Admin::pager( 'vl-security', $d['total'], self::PER, $paged, $extra ), 'wide' );

		$ref  = VL_Bots::reference();
		$rows = array();
		foreach ( $ref as $name => $suffix ) {
			$rows[] = array( '<b>' . esc_html( $name ) . '</b>', '<code>' . esc_html( $suffix ) . '</code>' );
		}
		VL_Admin::panel( __( 'How verification works', 'visitorlens' ), '<p class="vl-muted">' . esc_html__( 'A crawler IP is Verified when its reverse DNS name ends with the search engine’s official domain and that name resolves back to the same IP. Bots that only identify by user-agent (and could be faked by anyone) are marked “User-agent only”. An IP that claims to be a search engine but fails the check is flagged Fake / spoofed.', 'visitorlens' ) . '</p>' . VL_Admin::table( array( __( 'Search engine', 'visitorlens' ), __( 'Official host name ends with', 'visitorlens' ) ), $rows ), 'wide' );
		echo '</div>';
	}

	private static function tab_ddos( $r ) {
		$live  = VL_Security::live_status();
		self::live_banner( $live );

		echo '<div class="vl-kpis">';
		echo VL_Admin::kpi( __( 'Requests / minute', 'visitorlens' ), number_format_i18n( $live['rpm'] ), __( '3-minute average', 'visitorlens' ), 'blue' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Active IPs', 'visitorlens' ), number_format_i18n( $live['ips'] ), __( 'Last 3 minutes', 'visitorlens' ) ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Normal level', 'visitorlens' ), number_format_i18n( $live['baseline'] ), __( 'Requests / minute, last hour', 'visitorlens' ) ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Busiest IP', 'visitorlens' ), number_format_i18n( $live['max_ip'] ), sprintf( /* translators: %s limit */ __( 'Flood limit: %s / min', 'visitorlens' ), (int) VL_Settings::get( 'sec_flood_limit', 120 ) ), $live['max_ip'] >= (int) VL_Settings::get( 'sec_flood_limit', 120 ) ? 'red' : '' ); // phpcs:ignore
		echo '</div>';

		$rs = VL_Security::rate_series( 60 );
		echo '<div class="vl-grid">';
		VL_Admin::panel(
			__( 'Requests per minute – last 60 minutes', 'visitorlens' ),
			VL_Admin::chart( array( 'type' => 'line', 'labels' => array_column( $rs, 'label' ), 'series' => array( array( 'name' => __( 'Requests', 'visitorlens' ), 'data' => array_column( $rs, 'hits' ) ), array( 'name' => __( 'Distinct IPs', 'visitorlens' ), 'data' => array_column( $rs, 'ips' ) ) ), 'height' => 240 ) ),
			'wide',
			esc_html__( 'Times are UTC', 'visitorlens' )
		);

		$rows = array();
		foreach ( VL_Security::top_ips_now( 15, 10 ) as $x ) {
			$rows[] = array( '<code>' . esc_html( $x['ip'] ) . '</code>', $x['bot_name'] ? esc_html( $x['bot_name'] ) . ' ' . self::ver_badge( $x['verified'] ) : '—', number_format_i18n( $x['hits'] ), number_format_i18n( $x['peak'] ) );
		}
		VL_Admin::panel( __( 'Busiest IPs – last 15 minutes', 'visitorlens' ), VL_Admin::table( array( 'IP', __( 'Identified as', 'visitorlens' ), __( 'Requests', 'visitorlens' ), __( 'Peak / min', 'visitorlens' ) ), $rows, array( 2, 3 ) ) );

		$rows = array();
		foreach ( VL_Security::incidents( $r, 50 ) as $x ) {
			$ddos = 'ddos' === $x['kind'];
			$rows[] = array( esc_html( substr( $x['ts'], 0, 16 ) ), $ddos ? self::badge( __( 'DDoS-style spike', 'visitorlens' ), 'red' ) : self::badge( __( 'IP flood', 'visitorlens' ), 'amber' ), $ddos ? '—' : '<code>' . esc_html( $x['ip'] ) . '</code>', number_format_i18n( $x['hits'] ), '<small>' . esc_html( $x['note'] ) . '</small>' );
		}
		echo '</div>';
		// Incidents follow the range chosen by the user; show the range form here.
		echo '<form method="get" class="vl-bar vl-filterbar"><input type="hidden" name="page" value="vl-security"><input type="hidden" name="vl_tab" value="ddos"><span class="dashicons dashicons-calendar-alt"></span>';
		$cur = VL_Admin::$r['key'];
		$opt = array( 'today' => __( 'Today', 'visitorlens' ), '7d' => __( 'Last 7 days', 'visitorlens' ), '30d' => __( 'Last 30 days', 'visitorlens' ), '90d' => __( 'Last 90 days', 'visitorlens' ), 'all' => __( 'All time', 'visitorlens' ) );
		echo self::select( 'vl_range', $opt, $cur ) . '<button class="button">' . esc_html__( 'Show incidents', 'visitorlens' ) . '</button></form>'; // phpcs:ignore
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Incident log', 'visitorlens' ), VL_Admin::table( array( __( 'Time', 'visitorlens' ), __( 'Type', 'visitorlens' ), 'IP', __( 'Requests / min', 'visitorlens' ), __( 'Details', 'visitorlens' ) ), $rows, array( 3 ) ), 'wide' );
		echo '</div>';
		self::limits_note();
	}

	private static function tab_errors( $r ) {
		$s = VL_Security::summary( $r );
		echo '<div class="vl-kpis">';
		echo VL_Admin::kpi( __( '404 responses', 'visitorlens' ), number_format_i18n( $s['errors404'] ), '', 'amber' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Distinct broken URLs', 'visitorlens' ), number_format_i18n( $s['paths404'] ) ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Exploit probes', 'visitorlens' ), number_format_i18n( $s['probes'] ), __( 'Scans for sensitive files', 'visitorlens' ), $s['probes'] ? 'red' : '' ); // phpcs:ignore
		echo '</div>';

		$es     = VL_Security::errors_series( $r );
		$labels = array_keys( $es );
		$short  = array_map( function ( $k ) use ( $r ) {
			return 'hour' === $r['group'] ? substr( $k, 11 ) . 'h' : ( 'month' === $r['group'] ? $k : substr( $k, 5 ) );
		}, $labels );
		$q      = self::g( 'q' );
		$flag   = self::g( 'flag' );

		echo '<div class="vl-grid">';
		VL_Admin::panel( __( '404 errors over time', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'stack', 'labels' => $labels, 'short' => $short, 'series' => array( array( 'name' => __( 'Visitors', 'visitorlens' ), 'data' => array_column( $es, 'human' ), 'color' => '#2a78d6' ), array( 'name' => __( 'Bots / crawlers', 'visitorlens' ), 'data' => array_column( $es, 'bot' ), 'color' => '#eb6834' ) ), 'height' => 230 ) ), 'wide' );
		echo '</div>';

		echo '<form method="get" class="vl-bar vl-filterbar"><input type="hidden" name="page" value="vl-security"><input type="hidden" name="vl_tab" value="errors">';
		self::keep_range();
		echo self::select( 'flag', array( '' => __( 'All 404s', 'visitorlens' ), 'probe' => __( 'Exploit probes only', 'visitorlens' ) ), $flag ); // phpcs:ignore
		echo '<input type="search" name="q" placeholder="' . esc_attr__( 'Filter by URL…', 'visitorlens' ) . '" value="' . esc_attr( $q ) . '"><button class="button">' . esc_html__( 'Filter', 'visitorlens' ) . '</button></form>';

		$f     = array( 'q' => $q, 'flag' => $flag );
		$paged = max( 1, (int) self::g( 'paged', 1 ) );
		$e     = VL_Security::errors404( $r, $f, self::PER, ( $paged - 1 ) * self::PER );
		$rows  = array();
		foreach ( $e['rows'] as $x ) {
			$rows[] = array( '<code>' . esc_html( $x['path'] ) . '</code>' . ( $x['flag'] ? ' ' . self::badge( 'probe', 'red' ) : '' ), number_format_i18n( $x['hits'] ), number_format_i18n( $x['ips'] ), number_format_i18n( $x['human'] ), number_format_i18n( $x['bot'] ), '<small>' . esc_html( $x['referrer'] ? wp_trim_words( $x['referrer'], 6, '…' ) : '—' ) . '</small>', esc_html( substr( $x['last_seen'], 0, 16 ) ) );
		}
		$extra = array( 'vl_tab' => 'errors', 'q' => $q ? $q : null, 'flag' => $flag ? $flag : null );
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Pages returning 404', 'visitorlens' ), VL_Admin::table( array( 'URL', __( 'Hits', 'visitorlens' ), 'IPs', __( 'Visitors', 'visitorlens' ), __( 'Bots', 'visitorlens' ), __( 'Referrer', 'visitorlens' ), __( 'Last hit', 'visitorlens' ) ), $rows, array( 1, 2, 3, 4 ) ) . VL_Admin::pager( 'vl-security', $e['total'], self::PER, $paged, $extra ), 'wide', esc_html__( 'Tip: broken URLs with many hits and a referrer are worth redirecting', 'visitorlens' ) );

		$rows = array();
		foreach ( VL_Security::scanners( $r ) as $x ) {
			$rows[] = array( '<code>' . esc_html( $x['ip'] ) . '</code>', number_format_i18n( $x['hits'] ), number_format_i18n( $x['paths'] ), number_format_i18n( $x['probes'] ), esc_html( $x['bot_name'] ? $x['bot_name'] : '—' ), esc_html( substr( $x['last_seen'], 0, 16 ) ) );
		}
		VL_Admin::panel( __( 'Scanner IPs (requesting many missing URLs)', 'visitorlens' ), VL_Admin::table( array( 'IP', '404', __( 'Distinct URLs', 'visitorlens' ), __( 'Probe hits', 'visitorlens' ), __( 'Bot', 'visitorlens' ), __( 'Last seen', 'visitorlens' ) ), $rows, array( 1, 2, 3 ) ), 'wide' );
		echo '</div>';
	}

	/* ------------------------------------------------------------------ */
	/* Verify handler                                                      */
	/* ------------------------------------------------------------------ */

	public static function handle_verify() {
		if ( ! current_user_can( VL_Extras::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'visitorlens' ) );
		}
		check_admin_referer( 'vl_verify_ips' );
		@set_time_limit( 60 ); // phpcs:ignore
		$notice = 'verified';
		if ( ! empty( $_GET['ip'] ) ) {
			$ip = sanitize_text_field( wp_unslash( $_GET['ip'] ) );
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) || false === VL_Security::reverify( $ip ) ) {
				$notice = 'noip';
			}
		} else {
			VL_Security::verify_pending( 25, 40 );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'vl-security', 'vl_tab' => 'ips', 'vl_notice' => $notice ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Export screen                                                       */
	/* ------------------------------------------------------------------ */

	public static function page_export() {
		VL_Admin::head( __( 'Export report', 'visitorlens' ), array(), true );
		$r = VL_Admin::$r;
		$f = VL_Admin::$f;

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vl-export">';
		wp_nonce_field( 'vl_export_report' );
		echo '<input type="hidden" name="action" value="vl_export_report"><input type="hidden" name="vl_range" value="' . esc_attr( $r['key'] ) . '"><input type="hidden" name="vl_from" value="' . esc_attr( substr( $r['from'], 0, 10 ) ) . '"><input type="hidden" name="vl_to" value="' . esc_attr( substr( $r['to'], 0, 10 ) ) . '"><input type="hidden" name="filters" value="' . esc_attr( wp_json_encode( $f ) ) . '">';

		echo '<div class="vl-grid">';
		$info  = '<p class="vl-big-range"><span class="dashicons dashicons-calendar-alt"></span> <b>' . esc_html( substr( $r['from'], 0, 10 ) ) . '</b> → <b>' . esc_html( substr( $r['to'], 0, 10 ) ) . '</b></p>';
		$info .= '<p class="vl-muted">' . esc_html__( 'Change the date range or segmentation filters with the bar above, then export. Active filters are applied to the whole report and printed in its header.', 'visitorlens' ) . '</p>';
		VL_Admin::panel( __( '1. Date range', 'visitorlens' ), $info );

		$fm  = '<div class="vl-formats">';
		$fmt = array(
			'xlsx' => array( 'Excel', '.xlsx', __( 'One sheet per section. Best for analysis.', 'visitorlens' ), 'media-spreadsheet' ),
			'csv'  => array( 'CSV', '.csv', __( 'Plain text, opens everywhere.', 'visitorlens' ), 'media-text' ),
			'pdf'  => array( 'PDF', '.pdf', __( 'Formatted report with charts, for sharing.', 'visitorlens' ), 'pdf' ),
		);
		foreach ( $fmt as $k => $x ) {
			$fm .= '<label class="vl-format"><input type="radio" name="format" value="' . esc_attr( $k ) . '"' . checked( 'xlsx' === $k, true, false ) . '><span><span class="dashicons dashicons-' . esc_attr( $x[3] ) . '"></span><b>' . esc_html( $x[0] ) . '</b><em>' . esc_html( $x[1] ) . '</em><small>' . esc_html( $x[2] ) . '</small></span></label>';
		}
		$fm .= '</div>';
		VL_Admin::panel( __( '2. Format', 'visitorlens' ), $fm );

		$sec = '<div class="vl-checks">';
		$def = array( 'summary', 'daily', 'pages', 'content', 'sources', 'locations', 'technology', 'events', 'security' );
		foreach ( VL_Export::sections() as $k => $l ) {
			$sec .= '<label><input type="checkbox" name="sections[]" value="' . esc_attr( $k ) . '"' . checked( in_array( $k, $def, true ), true, false ) . '> ' . esc_html( $l ) . '</label>';
		}
		$sec .= '</div><p class="vl-muted"><a href="#" class="vl-all">' . esc_html__( 'Select all', 'visitorlens' ) . '</a> · <a href="#" class="vl-none">' . esc_html__( 'None', 'visitorlens' ) . '</a></p>';
		$sec .= '<p class="vl-muted">' . esc_html( sprintf( /* translators: 1 CSV rows 2 XLSX rows */ __( 'Raw data exports are capped at %1$s rows (CSV) and %2$s rows (Excel) per section; narrow the date range for more. PDF reports contain the summarised sections only.', 'visitorlens' ), number_format_i18n( VL_Export::RAW_LIMIT_CSV ), number_format_i18n( VL_Export::RAW_LIMIT_XLSX ) ) ) . '</p>';
		VL_Admin::panel( __( '3. What to include', 'visitorlens' ), $sec, 'wide' );
		echo '</div>';

		echo '<p><button class="button button-primary button-hero"><span class="dashicons dashicons-download"></span> ' . esc_html__( 'Download report', 'visitorlens' ) . '</button></p>';
		echo '</form>';
		VL_Admin::foot();
	}
}
