<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
global $wpdb;
foreach ( array( 'sessions', 'hits', 'events', 'ip_tags', 'geo', 'requests', 'bot_ips', 'rate' ) as $t ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'vl_' . $t ); // phpcs:ignore
}
foreach ( array( 'woo_events', 'woo_carts', 'woo_orders', 'woo_items' ) as $t ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'vl_' . $t ); // phpcs:ignore
}
foreach ( array( 'quality', 'quality_ips' ) as $t ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'vl_' . $t ); // phpcs:ignore
}
foreach ( array( 'vl_quality_settings', 'vl_quality_db_version', 'vlq_wm', 'vlq_backfill' ) as $o ) {
	delete_option( $o );
}
wp_clear_scheduled_hook( 'vl_q_cron' );
delete_option( 'vl_woo_settings' );
delete_option( 'vl_woo_db_version' );
wp_clear_scheduled_hook( 'vl_woo_cron' );
delete_option( 'vl_settings' );
delete_option( 'vl_db_version' );
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key = 'vl_segments'" ); // phpcs:ignore
wp_clear_scheduled_hook( 'vl_daily_maintenance' );
wp_clear_scheduled_hook( 'vl_send_report' );
wp_clear_scheduled_hook( 'vl_security_scan' );
