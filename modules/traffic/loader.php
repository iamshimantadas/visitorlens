<?php
/**
 * VisitorLens – Traffic Quality module loader.
 *
 * Separates real people from automation (scrapers, headless browsers, AI crawlers and AI agents).
 * It never alters a core table: verdicts live in their own tables (vl_quality, vl_quality_ips)
 * keyed by the core session ID, and it talks to the core only through hooks.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VLQ_Loader {

	const VERSION = '1.0.0';

	public static function dir() {
		return trailingslashit( dirname( __FILE__ ) );
	}

	public static function url() {
		return VL_URL . 'modules/traffic/';
	}

	public static function init() {
		add_action( 'plugins_loaded', array( __CLASS__, 'boot' ), 20 );
	}

	public static function boot() {
		$d = self::dir();
		require_once $d . 'class-vlq-settings.php';
		require_once $d . 'class-vlq-signatures.php';
		require_once $d . 'class-vlq-scorer.php';
		require_once $d . 'class-vlq-db.php';
		require_once $d . 'class-vlq-collector.php';
		require_once $d . 'class-vlq-stats.php';

		VLQ_DB::maybe_upgrade();
		VLQ_Collector::init();
		VLQ_Stats::init();

		if ( is_admin() ) {
			require_once $d . 'class-vlq-admin.php';
			VLQ_Admin::init();
		}
	}
}
