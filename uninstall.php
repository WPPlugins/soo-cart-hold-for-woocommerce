<?php
/**
 * Remove all data when the plugin is deleted.
 *
 * @package SOOCH
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-sooch-db.php';

// Connected to SOO Cloud and the owner did not disconnect first: ask the cloud to delete the data of this shop.
if ( 'yes' === get_option( 'sooch_cloud_enabled', 'no' ) ) {
	require_once __DIR__ . '/includes/class-sooch-connector.php';
	SOOCH_Connector::disconnect();
}

SOOCH_Db::uninstall();

foreach ( array( 'sooch_enabled', 'sooch_ttl_minutes', 'sooch_mode', 'sooch_threshold', 'sooch_max_per_shopper', 'sooch_poll_held', 'sooch_poll_idle', 'sooch_use_poll_file' ) as $sooch_option ) {
	delete_option( $sooch_option );
}

wp_clear_scheduled_hook( 'sooch_cleanup' );
wp_clear_scheduled_hook( 'sooch_flush' );

global $wpdb;
// Any option or transient of ours that the list above does not name (for example the time of the last cleanup, cached plan, or queue hints).
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'sooch_' ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_sooch_' ) . '%', $wpdb->esc_like( '_transient_timeout_sooch_' ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_sooch_hold'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
