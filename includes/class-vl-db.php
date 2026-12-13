<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VL_DB {

	const DB_VERSION = '1.1.0';

	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'vl_' . $name;
	}

	public static function activate() {
		self::create_tables();
		if ( ! wp_next_scheduled( 'vl_daily_maintenance' ) ) {
			wp_schedule_event( time() + 600, 'daily', 'vl_daily_maintenance' );
		}
		VL_Security::schedule();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'vl_daily_maintenance' );
		wp_clear_scheduled_hook( 'vl_send_report' );
		wp_clear_scheduled_hook( 'vl_security_scan' );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'vl_db_version' ) !== self::DB_VERSION ) {
			self::create_tables();
			// 1.1.0: the e-mail report feature was removed.
			wp_clear_scheduled_hook( 'vl_send_report' );
			$opt = get_option( 'vl_settings' );
			if ( is_array( $opt ) ) {
				unset( $opt['report_enabled'], $opt['report_freq'], $opt['report_email'] );
				update_option( 'vl_settings', $opt );
			}
		}
		if ( ! wp_next_scheduled( 'vl_daily_maintenance' ) ) {
			wp_schedule_event( time() + 600, 'daily', 'vl_daily_maintenance' );
		}
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		$sessions = self::t( 'sessions' );
		$hits     = self::t( 'hits' );
		$events   = self::t( 'events' );
		$tags     = self::t( 'ip_tags' );
		$geo      = self::t( 'geo' );

		dbDelta( "CREATE TABLE {$sessions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  visitor_id char(32) NOT NULL,
  ip varchar(45) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  started datetime NOT NULL,
  last_seen datetime NOT NULL,
  is_new_visitor tinyint(1) NOT NULL DEFAULT 1,
  entry_hit_id bigint(20) unsigned NOT NULL DEFAULT 0,
  exit_hit_id bigint(20) unsigned NOT NULL DEFAULT 0,
  entry_url varchar(500) NOT NULL DEFAULT '',
  exit_url varchar(500) NOT NULL DEFAULT '',
  referrer varchar(500) NOT NULL DEFAULT '',
  referrer_domain varchar(190) NOT NULL DEFAULT '',
  referrer_type varchar(20) NOT NULL DEFAULT 'direct',
  search_engine varchar(40) NOT NULL DEFAULT '',
  search_keyword varchar(255) NOT NULL DEFAULT '',
  utm_source varchar(100) NOT NULL DEFAULT '',
  utm_medium varchar(100) NOT NULL DEFAULT '',
  utm_campaign varchar(100) NOT NULL DEFAULT '',
  country_code char(2) NOT NULL DEFAULT '',
  country varchar(80) NOT NULL DEFAULT '',
  region varchar(100) NOT NULL DEFAULT '',
  city varchar(100) NOT NULL DEFAULT '',
  lat decimal(9,6) DEFAULT NULL,
  lon decimal(9,6) DEFAULT NULL,
  timezone varchar(60) NOT NULL DEFAULT '',
  isp varchar(150) NOT NULL DEFAULT '',
  browser varchar(40) NOT NULL DEFAULT '',
  browser_version varchar(20) NOT NULL DEFAULT '',
  os varchar(40) NOT NULL DEFAULT '',
  os_version varchar(20) NOT NULL DEFAULT '',
  device_type varchar(20) NOT NULL DEFAULT 'desktop',
  language varchar(12) NOT NULL DEFAULT '',
  screen varchar(20) NOT NULL DEFAULT '',
  pixel_ratio varchar(6) NOT NULL DEFAULT '',
  cores smallint(5) unsigned NOT NULL DEFAULT 0,
  memory varchar(8) NOT NULL DEFAULT '',
  connection_type varchar(20) NOT NULL DEFAULT '',
  user_agent varchar(255) NOT NULL DEFAULT '',
  pageviews int(10) unsigned NOT NULL DEFAULT 0,
  events int(10) unsigned NOT NULL DEFAULT 0,
  duration int(10) unsigned NOT NULL DEFAULT 0,
  is_bounce tinyint(1) NOT NULL DEFAULT 1,
  is_bot tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY visitor_id (visitor_id),
  KEY started (started),
  KEY last_seen (last_seen),
  KEY ip (ip),
  KEY country_code (country_code),
  KEY referrer_domain (referrer_domain),
  KEY referrer_type (referrer_type)
) {$c};" );

		dbDelta( "CREATE TABLE {$hits} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  session_id bigint(20) unsigned NOT NULL,
  visitor_id char(32) NOT NULL,
  ts datetime NOT NULL,
  path varchar(190) NOT NULL DEFAULT '',
  url varchar(500) NOT NULL DEFAULT '',
  title varchar(255) NOT NULL DEFAULT '',
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  post_type varchar(40) NOT NULL DEFAULT '',
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  terms varchar(255) NOT NULL DEFAULT '',
  from_path varchar(190) NOT NULL DEFAULT '',
  is_entry tinyint(1) NOT NULL DEFAULT 0,
  time_on_page int(10) unsigned NOT NULL DEFAULT 0,
  scroll_depth tinyint(3) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY session_id (session_id),
  KEY ts (ts),
  KEY path_ts (path,ts),
  KEY post_id (post_id),
  KEY from_path (from_path)
) {$c};" );

		dbDelta( "CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  session_id bigint(20) unsigned NOT NULL,
  hit_id bigint(20) unsigned NOT NULL DEFAULT 0,
  visitor_id char(32) NOT NULL,
  ts datetime NOT NULL,
  type varchar(30) NOT NULL DEFAULT 'custom',
  name varchar(190) NOT NULL DEFAULT '',
  value varchar(500) NOT NULL DEFAULT '',
  path varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY session_id (session_id),
  KEY ts (ts),
  KEY type_ts (type,ts),
  KEY path (path)
) {$c};" );

		dbDelta( "CREATE TABLE {$tags} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ip varchar(45) NOT NULL,
  tag varchar(100) NOT NULL DEFAULT '',
  note text,
  created datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY ip (ip),
  KEY tag (tag)
) {$c};" );

		dbDelta( "CREATE TABLE {$geo} (
  ip varchar(45) NOT NULL,
  data text,
  fetched datetime NOT NULL,
  PRIMARY KEY  (ip)
) {$c};" );

		$requests = self::t( 'requests' );
		$bot_ips  = self::t( 'bot_ips' );
		$rate     = self::t( 'rate' );

		// Security log: crawler requests, 404s, flood and DDoS incidents.
		dbDelta( "CREATE TABLE {$requests} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ts datetime NOT NULL,
  kind varchar(10) NOT NULL DEFAULT 'crawl',
  ip varchar(45) NOT NULL DEFAULT '',
  bot_name varchar(60) NOT NULL DEFAULT '',
  bot_class varchar(12) NOT NULL DEFAULT '',
  ua varchar(255) NOT NULL DEFAULT '',
  path varchar(190) NOT NULL DEFAULT '',
  url varchar(500) NOT NULL DEFAULT '',
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  post_type varchar(40) NOT NULL DEFAULT '',
  status smallint(5) unsigned NOT NULL DEFAULT 200,
  referrer varchar(300) NOT NULL DEFAULT '',
  flag varchar(12) NOT NULL DEFAULT '',
  hits int(10) unsigned NOT NULL DEFAULT 1,
  note varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY ts (ts),
  KEY kind_ts (kind,ts),
  KEY ip (ip),
  KEY bot_name (bot_name),
  KEY path (path),
  KEY status_ts (status,ts)
) {$c};" );

		// One row per crawler IP, verified with reverse + forward DNS.
		dbDelta( "CREATE TABLE {$bot_ips} (
  ip varchar(45) NOT NULL,
  bot_name varchar(60) NOT NULL DEFAULT '',
  bot_class varchar(12) NOT NULL DEFAULT '',
  verified tinyint(1) NOT NULL DEFAULT 0,
  hostname varchar(255) NOT NULL DEFAULT '',
  first_seen datetime NOT NULL,
  last_seen datetime NOT NULL,
  hits int(10) unsigned NOT NULL DEFAULT 0,
  checked datetime DEFAULT NULL,
  PRIMARY KEY  (ip),
  KEY verified (verified),
  KEY bot_name (bot_name),
  KEY last_seen (last_seen)
) {$c};" );

		// Requests per IP per minute (flood detection).
		dbDelta( "CREATE TABLE {$rate} (
  ip varchar(45) NOT NULL,
  bucket int(10) unsigned NOT NULL,
  hits int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (ip,bucket),
  KEY bucket (bucket)
) {$c};" );

		update_option( 'vl_db_version', self::DB_VERSION );
	}

	/** Daily: retention purge + geo cache trim. */
	public static function maintenance() {
		global $wpdb;
		$days = (int) VL_Settings::get( 'retention_days', 0 );
		if ( $days > 0 ) {
			$cut = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - $days * DAY_IN_SECONDS );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'hits' ) . ' WHERE ts < %s', $cut ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'events' ) . ' WHERE ts < %s', $cut ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'sessions' ) . ' WHERE started < %s', $cut ) );
		}
		$sec_days = (int) VL_Settings::get( 'sec_retention', 90 );
		if ( $sec_days > 0 ) {
			$cut = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - $sec_days * DAY_IN_SECONDS );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'requests' ) . ' WHERE ts < %s', $cut ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'bot_ips' ) . ' WHERE last_seen < %s', $cut ) );
		}
		do_action( 'vl_maintenance' );
		$old = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 90 * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'geo' ) . ' WHERE fetched < %s', $old ) );
	}

	public static function truncate_all() {
		global $wpdb;
		foreach ( array( 'sessions', 'hits', 'events', 'geo', 'requests', 'bot_ips', 'rate' ) as $t ) {
			$wpdb->query( 'TRUNCATE TABLE ' . self::t( $t ) );
		}
		do_action( 'vl_truncate_all' );
	}
}

add_action( 'vl_daily_maintenance', array( 'VL_DB', 'maintenance' ) );
