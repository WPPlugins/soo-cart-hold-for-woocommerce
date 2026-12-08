<?php
/**
 * Tables: holds (who holds how many units until when) and waiters (who found an item held).
 *
 * @package SOOCH
 */

defined( 'ABSPATH' ) || exit;

class SOOCH_Db {

	const DB_VERSION = '3';

	/**
	 * Holds table name.
	 *
	 * @return string
	 */
	public static function holds() {
		global $wpdb;
		return $wpdb->prefix . 'sooch_holds';
	}

	/**
	 * Outbox table name: events waiting to be sent to SOO Cloud.
	 *
	 * @return string
	 */
	public static function outbox() {
		global $wpdb;
		return $wpdb->prefix . 'sooch_outbox';
	}

	/**
	 * Create or upgrade the tables when needed.
	 */
	public static function maybe_install() {
		if ( get_option( 'sooch_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Create the tables.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$holds   = self::holds();
		$outbox  = self::outbox();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$holds} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  stock_id bigint(20) unsigned NOT NULL,
  holder varchar(40) NOT NULL,
  qty int(11) NOT NULL DEFAULT 1,
  created int(11) unsigned NOT NULL,
  expires int(11) unsigned NOT NULL,
  status varchar(12) NOT NULL DEFAULT 'active',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  value decimal(12,2) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY stock_status (stock_id,status,expires),
  KEY holder_status (holder,status),
  KEY status_created (status,created)
) {$charset};"
		);

		// Events for SOO Cloud, kept until they are sent. Used only when the shop is connected.
		dbDelta(
			"CREATE TABLE {$outbox} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  payload longtext NOT NULL,
  created int(11) unsigned NOT NULL,
  attempts int(11) unsigned NOT NULL DEFAULT 0,
  next_try int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY next_try (next_try)
) {$charset};"
		);

		// Tables of earlier versions that no longer exist.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sooch_waiters" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		update_option( 'sooch_db_version', self::DB_VERSION );
	}

	/**
	 * Remove the tables.
	 */
	public static function uninstall() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::holds() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::outbox() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sooch_waiters" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		delete_option( 'sooch_db_version' );
	}
}
