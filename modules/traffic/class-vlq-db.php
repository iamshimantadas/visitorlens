<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * vl_quality     – one verdict per core session (written only when there is something to say)
 * vl_quality_ips – IPs that followed the honeypot link
 */
class VLQ_DB {

	const DB_VERSION = '1.0.0';

	public static function t( $name ) {
		return VL_DB::t( $name );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'vl_quality_db_version' ) !== self::DB_VERSION ) {
			self::create_tables();
			update_option( 'vl_quality_db_version', self::DB_VERSION );
		}
		if ( ! wp_next_scheduled( 'vl_q_cron' ) ) {
			wp_schedule_event( time() + 420, 'vl_q_quarter', 'vl_q_cron' );
		}
		add_action( 'vl_maintenance', array( __CLASS__, 'maintenance' ) );
		add_action( 'vl_truncate_all', array( __CLASS__, 'truncate' ) );
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$q = self::t( 'quality' );
		dbDelta( "CREATE TABLE {$q} (
  session_id bigint(20) unsigned NOT NULL,
  ts datetime NOT NULL,
  upd datetime NOT NULL,
  class varchar(10) NOT NULL DEFAULT 'human',
  score tinyint(3) unsigned NOT NULL DEFAULT 0,
  vendor varchar(40) NOT NULL DEFAULT '',
  flags int(10) unsigned NOT NULL DEFAULT 0,
  src varchar(3) NOT NULL DEFAULT 'js',
  fin tinyint(1) NOT NULL DEFAULT 0,
  ix smallint(5) unsigned NOT NULL DEFAULT 0,
  tfi int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (session_id),
  KEY ts (ts),
  KEY class_ts (class,ts),
  KEY vendor (vendor),
  KEY fin_upd (fin,upd)
) {$c};" );

		$i = self::t( 'quality_ips' );
		dbDelta( "CREATE TABLE {$i} (
  ip varchar(45) NOT NULL,
  reason varchar(12) NOT NULL DEFAULT 'trap',
  ua varchar(120) NOT NULL DEFAULT '',
  first_seen datetime NOT NULL,
  last_seen datetime NOT NULL,
  hits int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (ip),
  KEY last_seen (last_seen)
) {$c};" );
	}

	/** Called from the core maintenance routine. */
	public static function maintenance() {
		global $wpdb;
		$days = (int) VLQ_Settings::get( 'ip_retention' );
		$cut  = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - $days * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'quality_ips' ) . ' WHERE last_seen < %s', $cut ) );
		// Verdicts whose session was removed by the core retention policy.
		$wpdb->query( 'DELETE q FROM ' . self::t( 'quality' ) . ' q LEFT JOIN ' . self::t( 'sessions' ) . ' s ON s.id = q.session_id WHERE s.id IS NULL' );
	}

	public static function truncate() {
		global $wpdb;
		foreach ( array( 'quality', 'quality_ips' ) as $t ) {
			$wpdb->query( 'TRUNCATE TABLE ' . self::t( $t ) );
		}
		delete_option( 'vlq_wm' );
	}
}
