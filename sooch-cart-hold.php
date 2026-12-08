<?php
/**
 * Plugin Name: SOO Cart Hold for WooCommerce
 * Description: Real cart holds with a live countdown, and a Second Chance alert for shoppers who find the item held. Never edits the stock count.
 * Version: 0.4.1
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: PrestaSOO
 * License: GPLv2 or later
 * Text Domain: soo-cart-hold-for-woocommerce
 * WC requires at least: 8.0
 *
 * @package SOOCH
 */

defined( 'ABSPATH' ) || exit;

define( 'SOOCH_VERSION', '0.4.1' );
define( 'SOOCH_FILE', __FILE__ );
define( 'SOOCH_DIR', plugin_dir_path( __FILE__ ) );
define( 'SOOCH_URL', plugin_dir_url( __FILE__ ) );

require_once SOOCH_DIR . 'includes/class-sooch-light.php';

// Light status check: answer now, before WordPress loads the theme, WooCommerce and the plugins after this one.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, no personal data.
if ( isset( $_GET['sooch_light'] ) && ! is_admin() ) {
	SOOCH_Light::answer();
}

require_once SOOCH_DIR . 'includes/class-sooch-db.php';
require_once SOOCH_DIR . 'includes/class-sooch-settings.php';
require_once SOOCH_DIR . 'includes/class-sooch-connector.php';
require_once SOOCH_DIR . 'includes/class-sooch-holds.php';
require_once SOOCH_DIR . 'includes/class-sooch-woo.php';
require_once SOOCH_DIR . 'includes/class-sooch-ajax.php';
require_once SOOCH_DIR . 'includes/class-sooch-admin.php';

register_activation_hook(
	__FILE__,
	function () {
		global $wpdb;
		SOOCH_Db::install();
		if ( false === get_option( 'sooch_max_per_shopper', false ) ) {
			add_option( 'sooch_max_per_shopper', 2, '', false );
		}
		// Check whether this database supports MySQL GET_LOCK for atomic holds.
		$probe = 'sooch_probe_' . md5( DB_NAME . $wpdb->prefix );
		$wpdb->suppress_errors( true );
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 1)', $probe ) );
		if ( '1' === (string) $got ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $probe ) );
			update_option( 'sooch_has_lock', 'yes', false );
		} else {
			update_option( 'sooch_has_lock', 'no', false );
		}
		$wpdb->suppress_errors( false );
		if ( ! wp_next_scheduled( 'sooch_cleanup' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'sooch_cleanup' );
		}
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'sooch_cleanup' );
		wp_clear_scheduled_hook( 'sooch_flush' );
	}
);

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SOOCH_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', SOOCH_FILE, true );
		}
	}
);

// Translation files bundled with the plugin: only the direct package has them (see build.sh). The WordPress.org package has
// no such file and no languages folder; there, translations come from translate.wordpress.org.
if ( file_exists( SOOCH_DIR . 'includes/bundled-translations.php' ) ) {
	require_once SOOCH_DIR . 'includes/bundled-translations.php';
}

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		SOOCH_Db::maybe_install();
		if ( ! wp_next_scheduled( 'sooch_cleanup' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'sooch_cleanup' );
		}
		SOOCH_Connector::init();
		SOOCH_Woo::init();
		SOOCH_Ajax::init();
		SOOCH_Admin::init();
	}
);
