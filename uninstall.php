<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
global $wpdb;
foreach ( array( 'sessions', 'hits', 'events', 'ip_tags', 'geo' ) as $t ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'vl_' . $t ); // phpcs:ignore
}
delete_option( 'vl_settings' );
delete_option( 'vl_db_version' );
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key = 'vl_segments'" ); // phpcs:ignore
wp_clear_scheduled_hook( 'vl_daily_maintenance' );
wp_clear_scheduled_hook( 'vl_send_report' );
