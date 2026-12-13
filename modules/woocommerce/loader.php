<?php
/**
 * VisitorLens – WooCommerce module loader.
 *
 * The module is fully self-contained: it only loads when WooCommerce is active,
 * owns its tables / options / cron event, and talks to the core plugin through
 * public helpers and filters only.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VLW_Loader {

	const VERSION = '1.0.0';

	public static function dir() {
		return trailingslashit( dirname( __FILE__ ) );
	}

	public static function url() {
		return VL_URL . 'modules/woocommerce/';
	}

	public static function active() {
		return class_exists( 'WooCommerce' );
	}

	/** Called on plugins_loaded (WooCommerce loads earlier alphabetically is not guaranteed, so wait for it). */
	public static function init() {
		add_action( 'plugins_loaded', array( __CLASS__, 'boot' ), 30 );
	}

	public static function boot() {
		if ( ! self::active() ) {
			// Show a helpful placeholder page in the VisitorLens menu.
			if ( is_admin() ) {
				require_once self::dir() . 'class-vlw-settings.php';
				require_once self::dir() . 'class-vlw-admin.php';
				add_filter( 'vl_nav_items', array( 'VLW_Admin', 'nav' ) );
			}
			return;
		}
		$d = self::dir();
		require_once $d . 'class-vlw-settings.php';
		require_once $d . 'class-vlw-db.php';
		require_once $d . 'class-vlw-context.php';
		require_once $d . 'class-vlw-tracker.php';
		require_once $d . 'class-vlw-stats.php';

		VLW_DB::maybe_upgrade();
		VLW_Tracker::init();

		if ( is_admin() ) {
			require_once $d . 'class-vlw-admin.php';
			VLW_Admin::init();
		}
	}
}
