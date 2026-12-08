<?php
/**
 * Light status answer for waiting shoppers.
 *
 * It answers one question for a shopper who holds nothing: is this item held by other shoppers right now?
 * It reads a few rows and sends a few bytes. It uses no cookie and returns no personal data.
 *
 * Two ways to reach it:
 * 1. Early exit (default): the main plugin file answers while WordPress loads, before the theme, WooCommerce
 *    and later plugins start. It works on every site.
 * 2. poll.php (optional, advanced): loads WordPress with no plugins at all (SHORTINIT). Faster, but only for
 *    sites with the standard folder layout. It is not part of the WordPress.org package.
 *
 * It sees only the holds of this plugin. A unit that WooCommerce holds for an unpaid order is seen by the full
 * status call, which the page script makes when the light answer changes.
 *
 * @package SOOCH
 */

defined( 'ABSPATH' ) || exit;

class SOOCH_Light {

	/**
	 * Meta values of a post, read in one query.
	 *
	 * @param int $post_id Post id.
	 * @return array
	 */
	private static function meta( $post_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ('_manage_stock','_stock','_backorders','_sooch_hold')",
				$post_id
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['meta_key'] ] = $row['meta_value'];
		}
		return $out;
	}

	/**
	 * Compute the answer.
	 *
	 * @param int $product_id   Product on the page.
	 * @param int $variation_id Selected variation, or zero.
	 * @return array s (0 open, 1 low, 2 held), left, free_in, n (ms until the next light call), t.
	 */
	public static function compute( $product_id, $variation_id = 0 ) {
		global $wpdb;

		$out = array(
			's'       => 0,
			'left'    => null,
			'free_in' => null,
			'n'       => 5000,
			't'       => time(),
		);

		if ( 'yes' !== get_option( 'sooch_enabled', 'yes' ) || ! $product_id ) {
			return $out;
		}

		$pstatus = $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $product_id ) );
		if ( 'publish' !== $pstatus ) {
			return $out;
		}

		$owner = $product_id;
		$meta  = self::meta( $product_id );

		if ( $variation_id ) {
			$vrow = $wpdb->get_row( $wpdb->prepare( "SELECT post_parent, post_status FROM {$wpdb->posts} WHERE ID = %d", $variation_id ), ARRAY_A );
			if ( ! $vrow || 'publish' !== $vrow['post_status'] || (int) $vrow['post_parent'] !== (int) $product_id ) {
				return $out;
			}
			$vmeta = self::meta( $variation_id );
			if ( isset( $vmeta['_manage_stock'] ) && 'yes' === $vmeta['_manage_stock'] ) {
				$owner = $variation_id;
				$meta  = $vmeta;
			} else {
				$owner = $product_id;
				$meta  = self::meta( $owner );
			}
		}

		$stock    = isset( $meta['_stock'] ) ? (int) floor( (float) $meta['_stock'] ) : 0;
		$override = isset( $meta['_sooch_hold'] ) ? $meta['_sooch_hold'] : '';
		$mode     = (string) get_option( 'sooch_mode', 'low' );
		$limit    = max( 1, (int) get_option( 'sooch_threshold', 5 ) );

		$guarded = isset( $meta['_manage_stock'] ) && 'yes' === $meta['_manage_stock']
			&& ( ! isset( $meta['_backorders'] ) || 'no' === $meta['_backorders'] )
			&& $stock > 0
			&& 'no' !== $override
			&& ( 'yes' === $override || 'all' === $mode || ( 'marked' !== $mode && $stock <= $limit ) );

		if ( ! $guarded ) {
			return $out;
		}

		$holds = $wpdb->prefix . 'sooch_holds';
		$now   = time();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(qty),0) AS q, MIN(expires) AS e FROM {$holds} WHERE stock_id = %d AND status = 'active' AND expires > %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$owner,
				$now
			),
			ARRAY_A
		);
		$held = $row ? (int) $row['q'] : 0;
		if ( $held <= 0 ) {
			return $out;
		}

		$out['s']       = ( $stock - $held ) <= 0 ? 2 : 1;
		$out['left']    = max( 0, $stock - $held );
		$out['free_in'] = $row['e'] ? max( 0, (int) $row['e'] - $now ) : null;

		return $out;
	}

	/**
	 * Read the request, send the answer, stop.
	 */
	public static function answer() {
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		header( 'X-Robots-Tag: noindex' );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only, no personal data.
		$product_id   = isset( $_GET['product_id'] ) ? absint( $_GET['product_id'] ) : 0;
		$variation_id = isset( $_GET['variation_id'] ) ? absint( $_GET['variation_id'] ) : 0;
		// phpcs:enable

		echo wp_json_encode( self::compute( $product_id, $variation_id ) );
		exit;
	}
}
