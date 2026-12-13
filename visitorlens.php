<?php
/**
 * Plugin Name:       VisitorLens – Visitor & Page Analytics
 * Description:       Self-hosted, real-time visitor statistics with deep per-page / per-post analytics, GeoIP, search keywords, referrers, visitor paths, events, segmentation, maps, charts, security monitoring (crawlers, flood/DDoS, 404s) and CSV / Excel / PDF report export.
 * Version:           1.3.0
 * Requires at least: 5.6
 * Requires PHP:      7.2
 * Author:            microcodes
 * License:           GPL-2.0-or-later
 * Text Domain:       visitorlens
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'VL_VERSION', '1.3.0' );
define( 'VL_FILE', __FILE__ );
define( 'VL_DIR', plugin_dir_path( __FILE__ ) );
define( 'VL_URL', plugin_dir_url( __FILE__ ) );

require_once VL_DIR . 'includes/class-vl-settings.php';
require_once VL_DIR . 'includes/class-vl-db.php';
require_once VL_DIR . 'includes/class-vl-useragent.php';
require_once VL_DIR . 'includes/class-vl-referrer.php';
require_once VL_DIR . 'includes/class-vl-geo.php';
require_once VL_DIR . 'includes/class-vl-tracker.php';
require_once VL_DIR . 'includes/class-vl-stats.php';
require_once VL_DIR . 'includes/class-vl-bots.php';
require_once VL_DIR . 'includes/class-vl-security.php';
require_once VL_DIR . 'includes/class-vl-xlsx.php';
require_once VL_DIR . 'includes/class-vl-pdf.php';
require_once VL_DIR . 'includes/class-vl-export.php';
require_once VL_DIR . 'includes/class-vl-extras.php';
require_once VL_DIR . 'includes/class-vl-admin-security.php';
require_once VL_DIR . 'includes/class-vl-admin.php';
require_once VL_DIR . 'modules/traffic/loader.php';
require_once VL_DIR . 'modules/woocommerce/loader.php';

register_activation_hook( __FILE__, array( 'VL_DB', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'VL_DB', 'deactivate' ) );

add_action( 'plugins_loaded', function () {
	VL_DB::maybe_upgrade();
	VL_Tracker::init();
	VL_Security::init();
	VL_Export::init();
	VL_Extras::init();
	if ( is_admin() ) {
		VL_Admin::init();
	}
	VLQ_Loader::init();
	VLW_Loader::init();
} );
