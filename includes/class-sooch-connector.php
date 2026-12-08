<?php
/**
 * Connection to SOO Cloud (optional, off by default).
 *
 * What stays in this plugin (open code): holding stock, the countdown, the "held" notice. Checkout never waits for
 * SOO Cloud. When the shop is connected, this class only reports what happened (a hold started, changed or ended,
 * a shopper found an item held, the stock changed) and SOO Cloud answers the browsers of waiting shoppers and
 * measures Second Chance. If SOO Cloud is down, events wait in a local table and are sent later.
 *
 * Data sent: a hashed shopper id, product ids, units, times, stock level, and the value of the held items when a hold became an order.
 * No name, email, address or cart content. The shop owner connects on purpose (consent), and can disconnect and delete the data.
 *
 * @package SOOCH
 */

defined( 'ABSPATH' ) || exit;

class SOOCH_Connector {

	const BATCH     = 50;
	const MAX_AGE   = DAY_IN_SECONDS;
	const MAX_TRIES = 20;

	/**
	 * Set when this request queued an event, so the shutdown step knows to try sending.
	 *
	 * @var bool
	 */
	private static $dirty = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
		add_action( 'sooch_flush', array( __CLASS__, 'flush' ) );
		add_action( 'shutdown', array( __CLASS__, 'shutdown_flush' ), 20 );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_stock' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_stock' ) );
		add_action( 'admin_post_sooch_cloud_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_sooch_cloud_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_sooch_cloud_browser', array( __CLASS__, 'handle_browser' ) );
		if ( self::enabled() && ! wp_next_scheduled( 'sooch_flush' ) ) {
			wp_schedule_event( time() + 60, 'sooch_minute', 'sooch_flush' );
		}
	}

	/**
	 * A one-minute schedule for resending.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function schedules( $schedules ) {
		$schedules['sooch_minute'] = array(
			'interval' => 60,
			'display'  => 'Every minute (SOO Cart Hold)',
		);
		return $schedules;
	}

	// ---------------------------------------------------------------- settings

	/**
	 * Is the shop connected and allowed to send?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === get_option( 'sooch_cloud_enabled', 'no' ) && '' !== (string) get_option( 'sooch_cloud_site', '' ) && '' !== (string) get_option( 'sooch_cloud_secret', '' );
	}

	/**
	 * Do the browsers of waiting shoppers ask SOO Cloud directly?
	 *
	 * Off until the owner turns it on, on top of connecting. When it is on, the browser of a shopper sends the shop id and
	 * the product id to SOO Cloud, which also sees the IP address of the shopper. The owner must tell shoppers about it.
	 *
	 * @return bool
	 */
	public static function browser_polling() {
		return self::enabled() && 'yes' === get_option( 'sooch_cloud_browser', 'no' );
	}

	/**
	 * Address of SOO Cloud, without a trailing slash.
	 *
	 * @return string
	 */
	public static function base_url() {
		$default = defined( 'SOOCH_CLOUD_URL' ) ? SOOCH_CLOUD_URL : 'https://cloud.prestasoo.com';
		return untrailingslashit( (string) apply_filters( 'sooch_cloud_url', get_option( 'sooch_cloud_url', $default ) ) );
	}

	/**
	 * The shop id at SOO Cloud (public, goes in the page).
	 *
	 * @return string
	 */
	public static function site_id() {
		return (string) get_option( 'sooch_cloud_site', '' );
	}

	/**
	 * Address that browsers ask for the light status. Empty when not connected.
	 *
	 * @return string
	 */
	public static function light_url() {
		return self::enabled() ? add_query_arg( 'site', rawurlencode( self::site_id() ), self::base_url() . '/v1/light' ) : '';
	}

	// ---------------------------------------------------------------- talking to SOO Cloud

	/**
	 * Signed request to SOO Cloud.
	 *
	 * @param string $method  GET or POST.
	 * @param string $path    Path, with the query for a GET.
	 * @param string $body    JSON body (empty for GET).
	 * @param int    $timeout Seconds.
	 * @return array|WP_Error
	 */
	private static function request( $method, $path, $body = '', $timeout = 3 ) {
		$time = time();
		$sig  = hash_hmac( 'sha256', $time . '.' . $method . '.' . $path . '.' . $body, (string) get_option( 'sooch_cloud_secret', '' ) );
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'X-Soo-Site'           => self::site_id(),
				'X-Soo-Time'           => (string) $time,
				'X-Soo-Sig'            => $sig,
				'X-Soo-Plugin-Version' => defined( 'SOOCH_VERSION' ) ? SOOCH_VERSION : '',
				'Content-Type'         => 'application/json',
			),
		);
		if ( '' !== $body ) {
			$args['body'] = $body;
		}
		return wp_remote_request( self::base_url() . $path, $args );
	}

	/**
	 * Register this shop. Needs the owner's consent.
	 *
	 * @return true|WP_Error
	 */
	public static function register() {
		$res = wp_remote_post(
			self::base_url() . '/v1/sites',
			array(
				'timeout' => 8,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'url'            => home_url(),
						'platform'       => 'woocommerce',
						'plugin_version' => defined( 'SOOCH_VERSION' ) ? SOOCH_VERSION : '',
						'consent'        => true,
					)
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 201 !== (int) wp_remote_retrieve_response_code( $res ) || empty( $data['site_id'] ) || empty( $data['secret'] ) ) {
			return new WP_Error( 'sooch_register', 'SOO Cloud did not accept the registration.' );
		}
		update_option( 'sooch_cloud_site', sanitize_text_field( $data['site_id'] ), false );
		update_option( 'sooch_cloud_secret', sanitize_text_field( $data['secret'] ), false );
		update_option( 'sooch_cloud_enabled', 'yes', false );
		if ( ! wp_next_scheduled( 'sooch_flush' ) ) {
			wp_schedule_event( time() + 60, 'sooch_minute', 'sooch_flush' );
		}
		return true;
	}

	/**
	 * Disconnect: ask SOO Cloud to delete the data of this shop, then forget the keys.
	 *
	 * @return bool Did SOO Cloud confirm the deletion.
	 */
	public static function disconnect() {
		$deleted = false;
		if ( '' !== self::site_id() && '' !== (string) get_option( 'sooch_cloud_secret', '' ) ) {
			$res     = self::request( 'POST', '/v1/sites/delete', '{}', 6 );
			$deleted = ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res );
		}
		foreach ( array( 'sooch_cloud_site', 'sooch_cloud_secret', 'sooch_cloud_enabled', 'sooch_cloud_last', 'sooch_cloud_browser' ) as $option ) {
			delete_option( $option );
		}
		wp_clear_scheduled_hook( 'sooch_flush' );
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . SOOCH_Db::outbox() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return $deleted;
	}

	// ---------------------------------------------------------------- events

	/**
	 * Queue an event. Cheap: one insert. Does nothing when the shop is not connected.
	 *
	 * @param string $type Event type.
	 * @param array  $data Fields of the event.
	 */
	public static function emit( $type, $data ) {
		if ( ! self::enabled() ) {
			return;
		}
		global $wpdb;
		$event = array_merge(
			array(
				'event_id' => wp_generate_uuid4(),
				'type'     => $type,
				'ts'       => time(),
			),
			$data
		);
		$wpdb->insert(
			SOOCH_Db::outbox(),
			array(
				'payload' => wp_json_encode( $event ),
				'created' => time(),
			)
		);
		self::$dirty = true;
	}

	/**
	 * A stock level changed. Tell SOO Cloud when some shopper holds that product, so it knows how many are free.
	 *
	 * @param WC_Product $product Product.
	 */
	public static function on_stock( $product ) {
		if ( ! self::enabled() || ! $product instanceof WC_Product ) {
			return;
		}
		$stock_id = $product->get_stock_managed_by_id();
		global $wpdb;
		$held = $wpdb->get_var(
			$wpdb->prepare( 'SELECT 1 FROM ' . SOOCH_Db::holds() . " WHERE stock_id = %d AND status = 'active' AND expires > %d LIMIT 1", $stock_id, time() ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		);
		if ( $held ) {
			self::emit(
				'stock.updated',
				array(
					'product_ref' => (string) $stock_id,
					'stock'       => (int) $product->get_stock_quantity(),
				)
			);
		}
	}

	/**
	 * At the end of the request: try to send, without making the shopper wait where possible.
	 */
	public static function shutdown_flush() {
		if ( ! self::$dirty || ! self::enabled() ) {
			return;
		}
		// SOO Cloud did not answer a moment ago: do not make this shopper's request wait for it again.
		// The events stay in the outbox, and the one-minute cron sends them.
		if ( false !== get_transient( 'sooch_cloud_backoff' ) ) {
			return;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		self::flush( 1 );
	}

	/**
	 * Send queued events. Failed ones wait and try again later. Old ones are dropped.
	 *
	 * @param int $timeout Seconds to wait for SOO Cloud.
	 */
	public static function flush( $timeout = 5 ) {
		if ( ! self::enabled() ) {
			return;
		}
		global $wpdb;
		$table = SOOCH_Db::outbox();
		$now   = time();

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created < %d OR attempts >= %d", $now - self::MAX_AGE, self::MAX_TRIES ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, payload, attempts FROM {$table} WHERE next_try <= %d ORDER BY id ASC LIMIT %d", $now, self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( empty( $rows ) ) {
			return;
		}

		$events = array();
		foreach ( $rows as $row ) {
			$decoded = json_decode( $row->payload, true );
			if ( is_array( $decoded ) ) {
				$events[] = $decoded;
			}
		}

		$res  = self::request( 'POST', '/v1/events', wp_json_encode( array( 'events' => $events ) ), $timeout );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		$ids  = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );

		if ( 200 === $code ) {
			delete_transient( 'sooch_cloud_backoff' );
			$wpdb->query( "DELETE FROM {$table} WHERE id IN ({$ids})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			update_option( 'sooch_cloud_last', array( 'time' => $now, 'ok' => true, 'sent' => count( $events ) ), false );
			return;
		}

		// Not accepted (down, slow, error). Keep the events and try again later, a little slower each time.
		// Web requests stop trying for a minute (the cron still does).
		set_transient( 'sooch_cloud_backoff', 1, 60 );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET attempts = attempts + 1, next_try = %d + LEAST(300, 5 * POW(2, LEAST(attempts, 6))) WHERE id IN ({$ids})", $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		update_option(
			'sooch_cloud_last',
			array(
				'time'  => $now,
				'ok'    => false,
				'error' => is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . $code,
			),
			false
		);
		// A rejected key means the shop was disconnected on the other side: stop sending.
		if ( 401 === $code ) {
			$body = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( isset( $body['error'] ) && 'unknown_site' === $body['error'] ) {
				update_option( 'sooch_cloud_enabled', 'no', false );
			}
		}
	}

	/**
	 * Number of events waiting to be sent.
	 *
	 * @return int
	 */
	public static function pending() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . SOOCH_Db::outbox() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	// ---------------------------------------------------------------- report

	/**
	 * Numbers measured by SOO Cloud for the last days. Cached for a minute.
	 *
	 * @param int $days Days.
	 * @return array|WP_Error
	 */
	public static function report( $days = 30 ) {
		if ( ! self::enabled() ) {
			return new WP_Error( 'sooch_not_connected', 'Not connected.' );
		}
		$cached = get_transient( 'sooch_cloud_report' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$res = self::request( 'GET', '/v1/report?days=' . (int) $days, '', 5 );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) || ! is_array( $data ) ) {
			return new WP_Error( 'sooch_report', 'SOO Cloud did not return the report.' );
		}
		set_transient( 'sooch_cloud_report', $data, 60 );
		return $data;
	}

	// ---------------------------------------------------------------- admin actions

	/**
	 * Connect button.
	 */
	public static function handle_connect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'soo-cart-hold-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'sooch_cloud_connect', 'sooch_nonce' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		if ( empty( $_POST['sooch_consent'] ) ) {
			wp_safe_redirect( add_query_arg( array( 'page' => 'sooch', 'cloud' => 'consent' ), admin_url( 'admin.php' ) ) );
			exit;
		}
		$result = self::register();
		wp_safe_redirect( add_query_arg( array( 'page' => 'sooch', 'cloud' => is_wp_error( $result ) ? 'error' : 'connected' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Disconnect button.
	 */
	public static function handle_disconnect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'soo-cart-hold-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'sooch_cloud_disconnect', 'sooch_nonce' );
		$deleted = self::disconnect();
		wp_safe_redirect( add_query_arg( array( 'page' => 'sooch', 'cloud' => $deleted ? 'disconnected' : 'disconnected_local' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Save the choice "browsers of waiting shoppers ask SOO Cloud directly".
	 */
	public static function handle_browser() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'soo-cart-hold-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'sooch_cloud_browser', 'sooch_nonce' );
		$on = self::enabled() && ! empty( $_POST['sooch_browser'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		update_option( 'sooch_cloud_browser', $on ? 'yes' : 'no', false );
		wp_safe_redirect( add_query_arg( array( 'page' => 'sooch', 'cloud' => $on ? 'browser_on' : 'browser_off' ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
