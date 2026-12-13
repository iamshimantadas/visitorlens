<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** VisitorLens → Traffic Quality screens. Re-uses the core look & feel; own tabs. */
class VLQ_Admin {

	const PER = 25;

	public static function init() {
		add_filter( 'vl_nav_items', array( __CLASS__, 'nav' ) );
		add_action( 'admin_post_vlq_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_vlq_backfill', array( __CLASS__, 'handle_backfill' ) );
		add_action( 'admin_post_vlq_purge', array( __CLASS__, 'handle_purge' ) );
	}

	public static function nav( $items ) {
		$new = array();
		foreach ( $items as $slug => $v ) {
			if ( 'vl-security' === $slug ) {
				$new['vl-quality'] = array( __( 'Traffic Quality', 'visitorlens' ), 'shield-alt', array( __CLASS__, 'page' ) );
			}
			$new[ $slug ] = $v;
		}
		if ( ! isset( $new['vl-quality'] ) ) {
			$new['vl-quality'] = array( __( 'Traffic Quality', 'visitorlens' ), 'shield-alt', array( __CLASS__, 'page' ) );
		}
		return $new;
	}

	/* ------------------------------------------------------------------ */

	private static function g( $k, $d = '' ) {
		return isset( $_GET[ $k ] ) && is_scalar( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : $d; // phpcs:ignore
	}

	private static function u( $tab, $extra = array() ) {
		return VL_Admin::url( 'vl-quality', array_merge( array( 'vl_tab' => 'overview' === $tab ? null : $tab ), $extra ), array() );
	}

	private static function badge( $text, $tone = 'gray' ) {
		return '<span class="vl-badge b-' . esc_attr( $tone ) . '">' . esc_html( $text ) . '</span>';
	}

	private static function n( $v ) {
		return esc_html( number_format_i18n( (float) $v ) );
	}

	private static function class_badge( $c ) {
		$cl = VLQ_Stats::classes();
		return isset( $cl[ $c ] ) ? self::badge( $cl[ $c ][0], $cl[ $c ][1] ) : esc_html( $c );
	}

	private static function tabs( $cur ) {
		$tabs = array(
			'overview'  => array( __( 'Overview', 'visitorlens' ), 'dashboard' ),
			'ai'        => array( __( 'AI & bots', 'visitorlens' ), 'admin-site-alt3' ),
			'sessions'  => array( __( 'Flagged visits', 'visitorlens' ), 'flag' ),
			'signals'   => array( __( 'Signals', 'visitorlens' ), 'chart-bar' ),
			'ips'       => array( __( 'Honeypot IPs', 'visitorlens' ), 'networking' ),
			'settings'  => array( __( 'Settings', 'visitorlens' ), 'admin-generic' ),
		);
		echo '<div class="vl-tabs" role="tablist">';
		foreach ( $tabs as $k => $t ) {
			printf( '<a role="tab" class="%s" href="%s"><span class="dashicons dashicons-%s"></span>%s</a>', $k === $cur ? 'on' : '', esc_url( self::u( $k ) ), esc_attr( $t[1] ), esc_html( $t[0] ) );
		}
		echo '</div>';
	}

	public static function page() {
		$tab = self::g( 'vl_tab', 'overview' );
		if ( ! in_array( $tab, array( 'overview', 'ai', 'sessions', 'signals', 'ips', 'settings' ), true ) ) {
			$tab = 'overview';
		}
		VL_Admin::head( __( 'Traffic Quality', 'visitorlens' ), array( 'vl_tab' ), in_array( $tab, array( 'ips', 'settings' ), true ) ? false : 'range' );
		self::tabs( $tab );
		if ( ! VLQ_Settings::get( 'enabled' ) && 'settings' !== $tab ) {
			echo '<div class="vl-alert warn"><span class="dashicons dashicons-warning"></span><div><b>' . esc_html__( 'Traffic Quality is turned off.', 'visitorlens' ) . '</b> <a href="' . esc_url( self::u( 'settings' ) ) . '">' . esc_html__( 'Enable it in Settings', 'visitorlens' ) . '</a></div></div>';
		}
		$m = 'tab_' . $tab;
		self::$m( VL_Admin::$r );
		VL_Admin::foot();
	}

	private static function short( $keys, $r ) {
		return array_map( function ( $k ) use ( $r ) {
			return 'hour' === $r['group'] ? substr( $k, 11 ) . 'h' : ( 'month' === $r['group'] ? $k : substr( $k, 5 ) );
		}, $keys );
	}

	/* ------------------------------------------------------------------ */

	private static function tab_overview( $r ) {
		$o  = VLQ_Stats::overview( $r );
		$cl = VLQ_Stats::classes();
		echo '<div class="vl-kpis">';
		echo VL_Admin::kpi( __( 'People (not flagged)', 'visitorlens' ), number_format_i18n( $o['people'] ), sprintf( /* translators: %s number */ __( '%s of %s visits', 'visitorlens' ), number_format_i18n( $o['people'] ), number_format_i18n( $o['total'] ) ), 'green' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Suspected automation', 'visitorlens' ), number_format_i18n( $o['suspect'] ), __( 'Uncertain: review, do not block', 'visitorlens' ), $o['suspect'] ? 'amber' : '' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Automated browsers / scripts', 'visitorlens' ), number_format_i18n( $o['automation'] ), '', $o['automation'] ? 'red' : '' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'AI agents', 'visitorlens' ), number_format_i18n( $o['agent'] ), __( 'Identified by name or signed request', 'visitorlens' ), 'blue' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Declared bots', 'visitorlens' ), number_format_i18n( $o['bot'] ), '' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Automated share', 'visitorlens' ), number_format_i18n( $o['automated_pct'], 1 ) . '%', __( 'Automation + agents + bots', 'visitorlens' ), $o['automated_pct'] > 20 ? 'amber' : '' ); // phpcs:ignore
		echo VL_Admin::kpi( __( 'Assessed by browser', 'visitorlens' ), number_format_i18n( $o['coverage'], 1 ) . '%', __( 'Visits that reported browser signals', 'visitorlens' ) ); // phpcs:ignore
		echo '</div>';

		$ser  = VLQ_Stats::series( $r );
		$keys = array_keys( $ser );
		$series = array();
		foreach ( array( 'people' => 'human', 'suspect' => 'suspect', 'automation' => 'automation', 'agent' => 'agent', 'bot' => 'bot' ) as $k => $cls ) {
			$series[] = array( 'name' => $cl[ $cls ][0], 'data' => array_column( $ser, $k ), 'color' => $cl[ $cls ][2] );
		}
		$items = array();
		foreach ( array( 'human' => $o['human'], 'none' => $o['none'], 'suspect' => $o['suspect'], 'automation' => $o['automation'], 'agent' => $o['agent'], 'bot' => $o['bot'] ) as $c => $v ) {
			$items[] = array( 'label' => $cl[ $c ][0], 'value' => $v, 'color' => $cl[ $c ][2] );
		}
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Visits by traffic quality', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'stack', 'labels' => self::short( $keys, $r ), 'height' => 260, 'series' => $series ) ), 'wide' );
		VL_Admin::panel( __( 'Share of visits', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'donut', 'items' => $items ) ) . '<p class="vl-muted">' . esc_html__( '“Not assessed” visits had no browser report (very short visits, blockers). They are counted as people unless server data says otherwise.', 'visitorlens' ) . '</p>' );

		$crawl = VLQ_Stats::crawl_by_class( $r );
		$rows  = array();
		$lab   = VL_Bots::class_labels();
		foreach ( $crawl as $x ) {
			$rows[] = array( esc_html( isset( $lab[ $x['c'] ] ) ? $lab[ $x['c'] ] : $x['c'] ), self::n( $x['n'] ), self::n( $x['bots'] ) );
		}
		VL_Admin::panel( __( 'Crawler requests (not visits)', 'visitorlens' ), VL_Admin::table( array( __( 'Type', 'visitorlens' ), __( 'Requests', 'visitorlens' ), __( 'Bots', 'visitorlens' ) ), $rows, array( 1, 2 ) ) . '<p class="vl-muted">' . esc_html__( 'Declared crawlers that do not run JavaScript are logged by the Security module and never counted as visitors.', 'visitorlens' ) . '</p>', '', '<a href="' . esc_url( VL_Admin::url( 'vl-security' ) ) . '">' . esc_html__( 'Security →', 'visitorlens' ) . '</a>' );
		echo '</div>';
		self::honesty_note();
	}

	private static function honesty_note() {
		echo '<div class="vl-alert info"><span class="dashicons dashicons-info-outline"></span><div>' . esc_html__( 'Detection is probabilistic. An AI agent that drives a person’s own, normal browser looks like that person and cannot be separated reliably; verdicts are signals, not proof. Use them to understand your traffic, not to block people.', 'visitorlens' ) . '</div></div>';
	}

	private static function tab_ai( $r ) {
		$rows = array();
		foreach ( VLQ_Stats::crawl_bots( $r, true ) as $x ) {
			$rows[] = array( '<b>' . esc_html( $x['bot_name'] ) . '</b>', self::n( $x['n'] ), self::n( $x['paths'] ), self::n( $x['ips'] ), esc_html( substr( $x['last_seen'], 0, 16 ) ) );
		}
		$ser = VLQ_Stats::ai_series( $r );
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'AI crawler requests over time', 'visitorlens' ), VL_Admin::chart( array( 'type' => 'bar', 'labels' => self::short( array_keys( $ser ), $r ), 'data' => array_values( $ser ), 'name' => __( 'Requests', 'visitorlens' ), 'height' => 220 ) ), 'wide' );
		VL_Admin::panel( __( 'AI crawlers (declared)', 'visitorlens' ), VL_Admin::table( array( __( 'Crawler', 'visitorlens' ), __( 'Requests', 'visitorlens' ), __( 'Pages', 'visitorlens' ), __( 'IPs', 'visitorlens' ), __( 'Last seen', 'visitorlens' ) ), $rows, array( 1, 2, 3 ) ) . '<p class="vl-muted">' . esc_html__( 'From the Security module’s crawler log (server side). Turn on “Log crawler visits” there.', 'visitorlens' ) . '</p>', 'wide' );

		$pages = array();
		foreach ( VLQ_Stats::crawl_pages( $r ) as $x ) {
			$pages[] = array( '<code>' . esc_html( $x['path'] ) . '</code>', self::n( $x['n'] ), self::n( $x['bots'] ) );
		}
		VL_Admin::panel( __( 'Pages AI crawlers read most', 'visitorlens' ), VL_Admin::table( array( __( 'Page', 'visitorlens' ), __( 'Requests', 'visitorlens' ), __( 'Crawlers', 'visitorlens' ) ), $pages, array( 1, 2 ) ) );

		$v = array();
		foreach ( VLQ_Stats::vendors( $r ) as $x ) {
			$v[] = array( '<b>' . esc_html( $x['vendor'] ) . '</b>', self::class_badge( $x['class'] ), self::n( $x['n'] ), self::n( $x['ips'] ), esc_html( substr( $x['last_seen'], 0, 16 ) ) );
		}
		VL_Admin::panel( __( 'Identified agents that opened pages in a browser', 'visitorlens' ), VL_Admin::table( array( __( 'Vendor', 'visitorlens' ), __( 'Class', 'visitorlens' ), __( 'Visits', 'visitorlens' ), __( 'IPs', 'visitorlens' ), __( 'Last seen', 'visitorlens' ) ), $v, array( 2, 3 ) ) . '<p class="vl-muted">' . esc_html__( 'Identified by user-agent token, or by a signed-agent request header (the header is recorded but its signature is not cryptographically verified here).', 'visitorlens' ) . '</p>', 'wide' );
		echo '</div>';
	}

	private static function tab_sessions( $r ) {
		$cls   = self::g( 'vl_class', 'all' );
		if ( ! in_array( $cls, array( 'all', 'suspect', 'automation', 'agent', 'bot' ), true ) ) {
			$cls = 'all';
		}
		$paged = max( 1, (int) self::g( 'paged', 1 ) );
		$d     = VLQ_Stats::flagged( $r, $cls, self::PER, ( $paged - 1 ) * self::PER );
		$bar   = '<div class="vl-filterbar" style="margin-bottom:10px">';
		foreach ( array( 'all' => __( 'All flagged', 'visitorlens' ), 'suspect' => __( 'Suspected', 'visitorlens' ), 'automation' => __( 'Automated', 'visitorlens' ), 'agent' => __( 'AI agents', 'visitorlens' ), 'bot' => __( 'Bots', 'visitorlens' ) ) as $k => $l ) {
			$bar .= '<a class="button' . ( $k === $cls ? ' button-primary' : '' ) . '" href="' . esc_url( self::u( 'sessions', array( 'vl_class' => 'all' === $k ? null : $k ) ) ) . '">' . esc_html( $l ) . '</a> ';
		}
		$bar .= '</div>';
		$rows = array();
		foreach ( $d['rows'] as $x ) {
			$why = array_values( VLQ_Scorer::explain( (int) $x['flags'] ) );
			$why = array_slice( array_filter( $why, function ( $l ) {
				return false === strpos( $l, 'Logged-in' ) && false === strpos( $l, 'Natural' );
			} ), 0, 4 );
			$rows[] = array(
				'<a href="' . esc_url( VL_Admin::url( 'vl-visitors', array( 'vl_session' => (int) $x['id'] ) ) ) . '">' . esc_html( substr( $x['started'], 5, 11 ) ) . '</a>',
				self::class_badge( $x['class'] ) . ( $x['vendor'] ? '<br><small>' . esc_html( $x['vendor'] ) . '</small>' : '' ),
				self::n( $x['score'] ),
				esc_html( $x['ip'] ) . '<br><small>' . esc_html( trim( $x['country_code'] . ' ' . wp_trim_words( $x['isp'], 4, '…' ) ) ) . '</small>',
				'<small>' . esc_html( mb_substr( $x['user_agent'], 0, 70 ) ) . '</small>',
				self::n( $x['pageviews'] ) . ' · ' . esc_html( VL_Stats::dur( $x['duration'] ) ),
				'<small>' . esc_html( implode( ' · ', $why ) ) . '</small>',
				'js' === $x['src'] ? '' : '<small>' . esc_html__( 'server data only', 'visitorlens' ) . '</small>',
			);
		}
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Flagged visits', 'visitorlens' ), $bar . VL_Admin::table( array( __( 'Started', 'visitorlens' ), __( 'Verdict', 'visitorlens' ), __( 'Score', 'visitorlens' ), __( 'IP / network', 'visitorlens' ), __( 'User-agent', 'visitorlens' ), __( 'Pages · time', 'visitorlens' ), __( 'Why', 'visitorlens' ), '' ), $rows, array( 2 ) ) . VL_Admin::pager( 'vl-quality', $d['total'], self::PER, $paged, array( 'vl_tab' => 'sessions', 'vl_class' => 'all' === $cls ? null : $cls ) ), 'wide' );
		echo '</div>';
	}

	private static function tab_signals( $r ) {
		$s    = VLQ_Stats::signals( $r );
		$rows = array();
		foreach ( $s['rows'] as $x ) {
			$rows[] = array( esc_html( $x['label'] ), self::n( $x['n'] ), esc_html( number_format_i18n( $x['pct'], 1 ) ) . '%', $x['human'] ? self::badge( __( 'lowers score', 'visitorlens' ), 'green' ) : '' );
		}
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'Which signals flagged visits', 'visitorlens' ), VL_Admin::table( array( __( 'Signal', 'visitorlens' ), __( 'Visits', 'visitorlens' ), __( 'Share', 'visitorlens' ), '' ), $rows, array( 1, 2 ) ) . '<p class="vl-muted">' . esc_html( sprintf( /* translators: %s number */ __( 'Among %s suspected, automated or agent visits in this period.', 'visitorlens' ), number_format_i18n( $s['flagged'] ) ) ) . '</p>', 'wide' );

		$w = array();
		foreach ( VLQ_Scorer::weights() as $bit => $x ) {
			$w[] = array( esc_html( $x[1] ), $x[0] > 0 ? '+' . (int) $x[0] : (int) $x[0] );
		}
		VL_Admin::panel( __( 'How the score works', 'visitorlens' ), VL_Admin::table( array( __( 'Signal', 'visitorlens' ), __( 'Points', 'visitorlens' ) ), $w, array( 1 ) ) . '<p class="vl-muted">' . esc_html__( '0–29 people · 30–59 suspected · 60+ automated. Named AI agents and declared bots are identified directly and override the score. No fingerprints are stored – only these yes/no signals.', 'visitorlens' ) . '</p>', 'wide' );
		echo '</div>';
	}

	private static function tab_ips( $r ) {
		$rows = array();
		foreach ( VLQ_Stats::ips() as $x ) {
			$rows[] = array( '<code>' . esc_html( $x['ip'] ) . '</code>', self::n( $x['hits'] ), esc_html( substr( $x['first_seen'], 0, 16 ) ), esc_html( substr( $x['last_seen'], 0, 16 ) ), '<small>' . esc_html( $x['ua'] ) . '</small>' );
		}
		echo '<div class="vl-grid">';
		VL_Admin::panel( __( 'IPs that followed the hidden honeypot link', 'visitorlens' ), VL_Admin::table( array( __( 'IP', 'visitorlens' ), __( 'Hits', 'visitorlens' ), __( 'First', 'visitorlens' ), __( 'Last', 'visitorlens' ), __( 'User-agent', 'visitorlens' ) ), $rows, array( 1 ) ) . '<p class="vl-muted">' . esc_html__( 'The link is invisible, unfocusable and hidden from screen readers, and disallowed in robots.txt. Only software that ignores those rules follows it. Shared IPs (offices, mobile carriers) can be affected, so this signal alone never marks a visit as automated.', 'visitorlens' ) . '</p>', 'wide' );
		echo '</div>';
	}

	/* ------------------------------------------------------------------ */

	private static function tab_settings( $r ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			echo '<p class="vl-empty">' . esc_html__( 'Only administrators can change these settings.', 'visitorlens' ) . '</p>';
			return;
		}
		$s = VLQ_Settings::all();
		echo '<div class="vl-settings"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'vlq_save' );
		echo '<input type="hidden" name="action" value="vlq_save"><h2>' . esc_html__( 'Traffic Quality', 'visitorlens' ) . '</h2><table class="form-table">';
		echo '<tr><th>' . esc_html__( 'Enable', 'visitorlens' ) . '</th><td><label><input type="checkbox" name="vlq[enabled]" value="1"' . checked( ! empty( $s['enabled'] ), true, false ) . '> ' . esc_html__( 'Collect yes/no browser signals and rate every visit', 'visitorlens' ) . '</label></td></tr>';
		echo '<tr><th>' . esc_html__( 'Honeypot link', 'visitorlens' ) . '</th><td><label><input type="checkbox" name="vlq[honeypot]" value="1"' . checked( ! empty( $s['honeypot'] ), true, false ) . '> ' . esc_html__( 'Add an invisible trap link (and a robots.txt rule) to catch scrapers', 'visitorlens' ) . '</label></td></tr>';
		echo '<tr><th>' . esc_html__( 'Core reports', 'visitorlens' ) . '</th><td><select name="vlq[hide_in_core]">';
		foreach ( array( 'off' => __( 'Show everything (default)', 'visitorlens' ), 'confirmed' => __( 'Hide automated browsers, AI agents and bots', 'visitorlens' ), 'strict' => __( 'Also hide suspected automation', 'visitorlens' ) ) as $k => $l ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $s['hide_in_core'], $k, false ), esc_html( $l ) );
		}
		echo '</select><p class="description">' . esc_html__( 'Removes flagged visits from the main VisitorLens reports so they show people only. Nothing is deleted; switch back at any time.', 'visitorlens' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Keep honeypot IPs (days)', 'visitorlens' ) . '</th><td><input type="number" min="1" max="365" class="small-text" name="vlq[ip_retention]" value="' . esc_attr( $s['ip_retention'] ) . '"></td></tr>';
		echo '<tr><th>' . esc_html__( 'Extra AI user-agent tokens', 'visitorlens' ) . '</th><td><textarea name="vlq[custom_ua]" rows="4" cols="40" class="large-text code" placeholder="MyAgent&#10;OtherTool|agent">' . esc_textarea( $s['custom_ua'] ) . '</textarea><p class="description">' . esc_html__( 'One per line. Add “|agent” for tools that act on behalf of a person; otherwise it is treated as a crawler.', 'visitorlens' ) . '</p></td></tr>';
		echo '</table>';
		submit_button();
		echo '</form>';

		$c = VLQ_Stats::row_counts();
		echo '<h2>' . esc_html__( 'Data', 'visitorlens' ) . '</h2><p class="description">' . esc_html( sprintf( /* translators: 1-2 numbers */ __( 'Stored: %1$s visit verdicts, %2$s honeypot IPs. Verdicts are written only for visits that reported browser signals or look suspicious.', 'visitorlens' ), number_format_i18n( $c['verdicts'] ), number_format_i18n( $c['ips'] ) ) ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=vlq_backfill' ), 'vlq_backfill' ) ) . '">' . esc_html__( 'Analyse the last 30 days from stored data', 'visitorlens' ) . '</a> ';
		echo '<a class="button button-link-delete" data-vl-confirm="' . esc_attr__( 'Delete all Traffic Quality verdicts?', 'visitorlens' ) . '" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=vlq_purge' ), 'vlq_purge' ) ) . '">' . esc_html__( 'Delete Traffic Quality data', 'visitorlens' ) . '</a></p>';

		echo '<h2>' . esc_html__( 'Privacy', 'visitorlens' ) . '</h2><ul style="list-style:disc;margin-left:20px">';
		foreach ( array(
			__( 'Only yes/no signals and small counters are stored (for example “reported itself as automated”). No canvas/WebGL hashes, font lists or other fingerprints are kept.', 'visitorlens' ),
			__( 'Verdicts are keyed to the core visit and are removed with it by the existing retention setting.', 'visitorlens' ),
			__( 'The existing exclusions apply: Do-Not-Track, ignored IPs and roles, cookieless mode.', 'visitorlens' ),
			__( 'Honeypot IPs are the only IP addresses this module stores itself; they expire after the number of days above.', 'visitorlens' ),
		) as $li ) {
			echo '<li>' . esc_html( $li ) . '</li>';
		}
		echo '</ul></div>';
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'visitorlens' ) );
		}
		check_admin_referer( 'vlq_save' );
		$in = isset( $_POST['vlq'] ) && is_array( $_POST['vlq'] ) ? wp_unslash( $_POST['vlq'] ) : array(); // phpcs:ignore
		update_option( VLQ_Settings::OPTION, VLQ_Settings::sanitize( $in ) );
		wp_safe_redirect( add_query_arg( array( 'page' => 'vl-quality', 'vl_tab' => 'settings', 'vl_notice' => 'saved' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_backfill() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'visitorlens' ) );
		}
		check_admin_referer( 'vlq_backfill' );
		update_option( 'vlq_backfill', 30, false );
		delete_option( 'vlq_wm' ); // the next cron run restarts from 30 days ago, 500 visits per run.
		wp_safe_redirect( add_query_arg( array( 'page' => 'vl-quality', 'vl_tab' => 'settings', 'vl_notice' => 'saved' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_purge() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'visitorlens' ) );
		}
		check_admin_referer( 'vlq_purge' );
		VLQ_DB::truncate();
		wp_safe_redirect( add_query_arg( array( 'page' => 'vl-quality', 'vl_tab' => 'settings', 'vl_notice' => 'purged' ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
