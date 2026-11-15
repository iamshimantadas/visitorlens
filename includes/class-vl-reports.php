<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scheduled e-mail summary reports.
 */
class VL_Reports {

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'vl_send_report', array( __CLASS__, 'send' ) );
	}

	public static function schedules( $s ) {
		$s['vl_weekly']  = array( 'interval' => WEEK_IN_SECONDS, 'display' => __( 'Once weekly (VisitorLens)', 'visitorlens' ) );
		$s['vl_monthly'] = array( 'interval' => 30 * DAY_IN_SECONDS, 'display' => __( 'Once monthly (VisitorLens)', 'visitorlens' ) );
		return $s;
	}

	public static function reschedule() {
		wp_clear_scheduled_hook( 'vl_send_report' );
		if ( ! VL_Settings::get( 'report_enabled' ) ) {
			return;
		}
		$map  = array( 'daily' => 'daily', 'weekly' => 'vl_weekly', 'monthly' => 'vl_monthly' );
		$freq = VL_Settings::get( 'report_freq', 'weekly' );
		$rec  = isset( $map[ $freq ] ) ? $map[ $freq ] : 'vl_weekly';

		// Next 07:00 in the site's time zone.
		$local = current_time( 'timestamp' );
		$first = strtotime( 'tomorrow 07:00', $local ) - ( $local - time() );
		wp_schedule_event( $first, $rec, 'vl_send_report' );
	}

	public static function recipients() {
		$to = VL_Settings::get( 'report_email' );
		return $to ? $to : get_option( 'admin_email' );
	}

	/** Range covering the last full $days days (ending yesterday). */
	private static function period( $freq ) {
		$days = ( 'daily' === $freq ) ? 1 : ( 'monthly' === $freq ? 30 : 7 );
		$now  = VL_Stats::now_ts();
		$from = gmdate( 'Y-m-d', $now - $days * DAY_IN_SECONDS );
		$to   = gmdate( 'Y-m-d', $now - DAY_IN_SECONDS );
		return VL_Stats::range( 'custom', $from, $to );
	}

	private static function delta( $now, $prev ) {
		if ( ! $prev ) {
			return $now ? '<span style="color:#188038">new</span>' : '–';
		}
		$p = ( $now - $prev ) / $prev * 100;
		$c = $p >= 0 ? '#188038' : '#d93025';
		return '<span style="color:' . $c . '">' . ( $p >= 0 ? '▲' : '▼' ) . ' ' . abs( round( $p ) ) . '%</span>';
	}

	public static function build( $freq = null ) {
		$freq = $freq ? $freq : VL_Settings::get( 'report_freq', 'weekly' );
		$r    = self::period( $freq );
		$p    = VL_Stats::prev_range( $r );
		$f    = array();

		$cur  = VL_Stats::summary( $r, $f );
		$prev = VL_Stats::summary( $p, $f );

		$pages  = VL_Stats::pages( $r, $f, array( 'limit' => 10 ) );
		$refs   = VL_Stats::top( 'referrer_domain', $r, $f, 8 );
		$ctry   = VL_Stats::top( 'country', $r, $f, 8 );
		$kw     = VL_Stats::top( 'search_keyword', $r, $f, 8 );
		$types  = VL_Stats::source_types( $r, $f );

		$td  = 'style="padding:6px 10px;border-bottom:1px solid #eee;font-size:13px;"';
		$th  = 'style="padding:6px 10px;text-align:left;background:#f6f7f7;font-size:12px;color:#50575e;"';
		$box = function ( $label, $val, $d ) {
			return '<td style="padding:14px;background:#f6f7f7;border-radius:6px;text-align:center;width:25%"><div style="font-size:12px;color:#50575e">' . esc_html( $label ) . '</div><div style="font-size:24px;font-weight:600;color:#1d2327">' . esc_html( $val ) . '</div><div style="font-size:12px">' . $d . '</div></td><td style="width:8px"></td>';
		};

		$h  = '<div style="font-family:-apple-system,Segoe UI,Roboto,sans-serif;max-width:640px;margin:0 auto;color:#1d2327">';
		$h .= '<h2 style="margin:0 0 4px">' . esc_html( sprintf( /* translators: %s site name */ __( 'Visitor report – %s', 'visitorlens' ), get_bloginfo( 'name' ) ) ) . '</h2>';
		$h .= '<p style="margin:0 0 16px;color:#50575e">' . esc_html( substr( $r['from'], 0, 10 ) . ' → ' . substr( $r['to'], 0, 10 ) ) . '</p>';
		$h .= '<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>';
		$h .= $box( __( 'Visitors', 'visitorlens' ), number_format_i18n( $cur['visitors'] ), self::delta( $cur['visitors'], $prev['visitors'] ) );
		$h .= $box( __( 'Visits', 'visitorlens' ), number_format_i18n( $cur['visits'] ), self::delta( $cur['visits'], $prev['visits'] ) );
		$h .= $box( __( 'Pageviews', 'visitorlens' ), number_format_i18n( $cur['pageviews'] ), self::delta( $cur['pageviews'], $prev['pageviews'] ) );
		$h .= $box( __( 'Bounce rate', 'visitorlens' ), round( $cur['bounce'] ) . '%', '&nbsp;' );
		$h .= '</tr></table>';

		$h .= '<h3 style="margin:22px 0 6px">' . esc_html__( 'Top pages', 'visitorlens' ) . '</h3><table width="100%" cellspacing="0" style="border-collapse:collapse"><tr><th ' . $th . '>' . esc_html__( 'Page', 'visitorlens' ) . '</th><th ' . $th . '>' . esc_html__( 'Views', 'visitorlens' ) . '</th><th ' . $th . '>' . esc_html__( 'Avg. time', 'visitorlens' ) . '</th></tr>';
		foreach ( $pages['rows'] as $row ) {
			$h .= '<tr><td ' . $td . '>' . esc_html( $row['title'] ? $row['title'] : $row['path'] ) . '<br><span style="color:#8c8f94;font-size:11px">' . esc_html( $row['path'] ) . '</span></td><td ' . $td . '>' . (int) $row['views'] . '</td><td ' . $td . '>' . esc_html( VL_Stats::dur( $row['avg_time'] ) ) . '</td></tr>';
		}
		$h .= '</table>';

		$blocks = array(
			__( 'Traffic sources', 'visitorlens' )   => $types,
			__( 'Top referrers', 'visitorlens' )     => $refs,
			__( 'Top countries', 'visitorlens' )     => $ctry,
			__( 'Search keywords', 'visitorlens' )   => $kw,
		);
		foreach ( $blocks as $title => $rows ) {
			if ( ! $rows ) {
				continue;
			}
			$h .= '<h3 style="margin:22px 0 6px">' . esc_html( $title ) . '</h3><table width="100%" cellspacing="0" style="border-collapse:collapse">';
			foreach ( $rows as $row ) {
				$h .= '<tr><td ' . $td . '>' . esc_html( $row['label'] ) . '</td><td ' . $td . ' align="right">' . (int) $row['visits'] . '</td></tr>';
			}
			$h .= '</table>';
		}
		$h .= '<p style="margin-top:24px"><a href="' . esc_url( admin_url( 'admin.php?page=visitorlens' ) ) . '">' . esc_html__( 'Open full statistics', 'visitorlens' ) . '</a></p></div>';

		return array( 'html' => $h, 'range' => $r );
	}

	public static function send( $freq = null ) {
		$freq = is_string( $freq ) && in_array( $freq, array( 'daily', 'weekly', 'monthly' ), true ) ? $freq : VL_Settings::get( 'report_freq', 'weekly' );
		$rep  = self::build( $freq );
		$subj = sprintf( /* translators: 1: site name 2: date range */ __( '[%1$s] Visitor report %2$s', 'visitorlens' ), wp_specialchars_decode( get_bloginfo( 'name' ) ), substr( $rep['range']['from'], 0, 10 ) . ' – ' . substr( $rep['range']['to'], 0, 10 ) );
		return wp_mail( self::recipients(), $subj, $rep['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
	}
}
