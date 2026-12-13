<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tables of the WooCommerce module.
 *
 * vl_woo_events  – commerce events (one row per action, dimensions denormalised for fast filtering)
 * vl_woo_carts   – one row per cart episode (aggregate that powers abandonment)
 * vl_woo_orders  – one row per paid order
 * vl_woo_items   – order lines
 */
class VLW_DB {

	const DB_VERSION = '1.0.0';

	public static function t( $name ) {
		return VL_DB::t( 'woo_' . $name );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'vl_woo_db_version' ) !== self::DB_VERSION ) {
			self::create_tables();
			update_option( 'vl_woo_db_version', self::DB_VERSION );
		}
		if ( ! wp_next_scheduled( 'vl_woo_cron' ) ) {
			wp_schedule_event( time() + 300, 'vl_woo_quarter', 'vl_woo_cron' );
		}
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		$e = self::t( 'events' );
		dbDelta( "CREATE TABLE {$e} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ts datetime NOT NULL,
  session_id bigint(20) unsigned NOT NULL DEFAULT 0,
  visitor_id char(32) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  type varchar(24) NOT NULL,
  product_id bigint(20) unsigned NOT NULL DEFAULT 0,
  variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
  term_id bigint(20) unsigned NOT NULL DEFAULT 0,
  qty int(10) unsigned NOT NULL DEFAULT 0,
  value decimal(14,2) NOT NULL DEFAULT 0,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  coupon varchar(60) NOT NULL DEFAULT '',
  label varchar(190) NOT NULL DEFAULT '',
  path varchar(190) NOT NULL DEFAULT '',
  cc char(2) NOT NULL DEFAULT '',
  device varchar(20) NOT NULL DEFAULT '',
  src varchar(20) NOT NULL DEFAULT '',
  dedupe varchar(40) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY sess_dedupe (session_id,dedupe),
  KEY type_ts (type,ts),
  KEY ts (ts),
  KEY product_ts (product_id,ts),
  KEY term_ts (term_id,ts),
  KEY visitor_id (visitor_id),
  KEY user_id (user_id),
  KEY order_id (order_id)
) {$c};" );

		$k = self::t( 'carts' );
		dbDelta( "CREATE TABLE {$k} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  visitor_id char(32) NOT NULL,
  session_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(12) NOT NULL DEFAULT 'open',
  items smallint(5) unsigned NOT NULL DEFAULT 0,
  qty int(10) unsigned NOT NULL DEFAULT 0,
  value decimal(14,2) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT '',
  coupons varchar(120) NOT NULL DEFAULT '',
  contents varchar(255) NOT NULL DEFAULT '',
  created datetime NOT NULL,
  updated datetime NOT NULL,
  checkout_at datetime DEFAULT NULL,
  abandoned_at datetime DEFAULT NULL,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  cc char(2) NOT NULL DEFAULT '',
  device varchar(20) NOT NULL DEFAULT '',
  src varchar(20) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY visitor_status (visitor_id,status),
  KEY status_updated (status,updated),
  KEY created (created),
  KEY user_id (user_id)
) {$c};" );

		$o = self::t( 'orders' );
		dbDelta( "CREATE TABLE {$o} (
  order_id bigint(20) unsigned NOT NULL,
  ts datetime NOT NULL,
  session_id bigint(20) unsigned NOT NULL DEFAULT 0,
  visitor_id char(32) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT '',
  total decimal(14,2) NOT NULL DEFAULT 0,
  subtotal decimal(14,2) NOT NULL DEFAULT 0,
  tax decimal(14,2) NOT NULL DEFAULT 0,
  shipping decimal(14,2) NOT NULL DEFAULT 0,
  discount decimal(14,2) NOT NULL DEFAULT 0,
  refunded decimal(14,2) NOT NULL DEFAULT 0,
  qty int(10) unsigned NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT '',
  coupons varchar(120) NOT NULL DEFAULT '',
  payment_method varchar(40) NOT NULL DEFAULT '',
  is_repeat tinyint(1) NOT NULL DEFAULT 0,
  cc char(2) NOT NULL DEFAULT '',
  device varchar(20) NOT NULL DEFAULT '',
  src varchar(20) NOT NULL DEFAULT '',
  PRIMARY KEY  (order_id),
  KEY ts (ts),
  KEY visitor_id (visitor_id),
  KEY user_id (user_id),
  KEY session_id (session_id)
) {$c};" );

		$i = self::t( 'items' );
		dbDelta( "CREATE TABLE {$i} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  ts datetime NOT NULL,
  product_id bigint(20) unsigned NOT NULL DEFAULT 0,
  variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
  term_id bigint(20) unsigned NOT NULL DEFAULT 0,
  qty int(10) unsigned NOT NULL DEFAULT 0,
  total decimal(14,2) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY order_id (order_id),
  KEY product_ts (product_id,ts),
  KEY term_ts (term_id,ts)
) {$c};" );
	}

	/** Retention (hooked to the core daily maintenance). */
	public static function maintenance() {
		global $wpdb;
		$days = (int) VLW_Settings::get( 'retention_days' );
		if ( $days < 1 ) {
			return;
		}
		$cut = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - $days * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'events' ) . ' WHERE ts < %s', $cut ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'carts' ) . ' WHERE updated < %s', $cut ) );
		// Orders are financial history – keep the revenue rows, drop only the visitor link after retention.
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'orders' ) . " SET visitor_id = '', session_id = 0, user_id = 0 WHERE ts < %s AND visitor_id <> ''", $cut ) );
	}

	public static function truncate() {
		global $wpdb;
		foreach ( array( 'events', 'carts', 'orders', 'items' ) as $t ) {
			$wpdb->query( 'TRUNCATE TABLE ' . self::t( $t ) );
		}
	}
}
add_action( 'vl_maintenance', array( 'VLW_DB', 'maintenance' ) );
add_action( 'vl_truncate_all', array( 'VLW_DB', 'truncate' ) );
