<?php
/**
 * Settings with safe defaults.
 *
 * @package SOOCH
 */

defined( 'ABSPATH' ) || exit;

class SOOCH_Settings {

	const MODE_LOW    = 'low';
	const MODE_ALL    = 'all';
	const MODE_MARKED = 'marked';

	/**
	 * Is the feature on.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === get_option( 'sooch_enabled', 'yes' );
	}

	/**
	 * Hold time in seconds (1 to 120 minutes).
	 *
	 * @return int
	 */
	public static function ttl() {
		return max( 1, min( 120, (int) get_option( 'sooch_ttl_minutes', 15 ) ) ) * 60;
	}

	/**
	 * Which products to hold: low, all, marked.
	 *
	 * @return string
	 */
	public static function mode() {
		$mode = (string) get_option( 'sooch_mode', self::MODE_LOW );
		return in_array( $mode, array( self::MODE_LOW, self::MODE_ALL, self::MODE_MARKED ), true ) ? $mode : self::MODE_LOW;
	}

	/**
	 * Stock level at or below which an item is held (mode low).
	 *
	 * @return int
	 */
	public static function threshold() {
		return max( 1, (int) get_option( 'sooch_threshold', 5 ) );
	}

	/**
	 * Most units one shopper can hold of one item. Defaults to 2; zero means no limit.
	 *
	 * @return int
	 */
	public static function max_per_shopper() {
		return max( 0, (int) get_option( 'sooch_max_per_shopper', 2 ) );
	}

	/**
	 * Use the optional poll.php file (advanced). Only when the file exists and the folder layout is standard.
	 *
	 * @return bool
	 */
	public static function use_poll_file() {
		return 'yes' === get_option( 'sooch_use_poll_file', 'no' ) && is_file( SOOCH_DIR . 'poll.php' );
	}

	/**
	 * Seconds between light checks for a shopper who waits for an item.
	 *
	 * @return int
	 */
	public static function poll_held() {
		return max( 3, min( 30, (int) get_option( 'sooch_poll_held', 5 ) ) );
	}

	/**
	 * Seconds between full checks (sync of the countdown, and holders).
	 *
	 * @return int
	 */
	public static function poll_idle() {
		return max( 20, min( 300, (int) get_option( 'sooch_poll_idle', 60 ) ) );
	}
}
