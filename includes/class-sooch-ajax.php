<?php
/**
 * Status endpoint. It uses the WooCommerce AJAX route (/?wc-ajax=sooch_status), which loads less than admin-ajax.php.
 * Each answer is marked no-store so cache plugins skip it.
 *
 * @package SOOCH
 */

defined( 'ABSPATH' ) || exit;

class SOOCH_Ajax {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wc_ajax_sooch_status', array( __CLASS__, 'status' ) );
	}

	/**
	 * Send the status as JSON.
	 */
	public static function status() {
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only.
		$product_id   = isset( $_GET['product_id'] ) ? absint( $_GET['product_id'] ) : 0;
		$variation_id = isset( $_GET['variation_id'] ) ? absint( $_GET['variation_id'] ) : 0;
		// phpcs:enable
		wp_send_json( SOOCH_Holds::status( $product_id, $variation_id ) );
	}
}
