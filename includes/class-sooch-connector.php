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

	const BATCH     = 100;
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
		add_action( 'sooch_flush', array( __CLASS__, 'cron_flush' ) );
		add_action( 'sooch_flush', array( __CLASS__, 'refresh_plan' ), 20 );
		add_action( 'shutdown', array( __CLASS__, 'shutdown_flush' ), 20 );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_stock' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_stock' ) );
		add_action( 'woocommerce_reduce_order_stock', array( __CLASS__, 'on_order_stock_reduced' ) );
		add_action( 'admin_post_sooch_cloud_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_sooch_cloud_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_sooch_cloud_browser', array( __CLASS__, 'handle_browser' ) );
		add_action( 'admin_post_sooch_cloud_queue', array( __CLASS__, 'handle_queue' ) );
		add_action( 'admin_post_sooch_cloud_trial', array( __CLASS__, 'handle_trial' ) );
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
		$deleted    = false;
		$active_sub = false;
		if ( '' !== self::site_id() && '' !== (string) get_option( 'sooch_cloud_secret', '' ) ) {
			$res     = self::request( 'POST', '/v1/sites/delete', '{}', 6 );
			$deleted = ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res );
			if ( $deleted ) {
				$body       = json_decode( wp_remote_retrieve_body( $res ), true );
				$active_sub = is_array( $body ) && ! empty( $body['active_subscription'] );
			}
		}
		foreach ( array( 'sooch_cloud_site', 'sooch_cloud_secret', 'sooch_cloud_enabled', 'sooch_cloud_last', 'sooch_cloud_browser', 'sooch_queue', 'sooch_queue_window' ) as $option ) {
			delete_option( $option );
		}
		delete_transient( 'sooch_cloud_plan' );
		delete_transient( 'sooch_cloud_plan_err' );
		delete_transient( 'sooch_cloud_report' );
		delete_transient( 'sooch_cloud_report_err' );
		delete_transient( 'sooch_q_down' );
		wp_clear_scheduled_hook( 'sooch_flush' );
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . SOOCH_Db::outbox() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return array(
			'deleted'             => $deleted,
			'active_subscription' => $active_sub,
		);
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
	 * A stock level changed. Tell SOO Cloud when a product currently has a hold or had one in the last 24 hours
	 * (including just after an order reduced stock), so cloud stock stays accurate.
	 *
	 * @param WC_Product $product Product.
	 */
	public static function on_stock( $product ) {
		if ( ! self::enabled() || ! $product instanceof WC_Product ) {
			return;
		}
		$stock_id = (int) $product->get_stock_managed_by_id();
		$recent   = false !== get_transient( 'sooch_recent_' . $stock_id );
		if ( ! $recent ) {
			global $wpdb;
			$held = $wpdb->get_var(
				$wpdb->prepare( 'SELECT 1 FROM ' . SOOCH_Db::holds() . " WHERE stock_id = %d AND status = 'active' AND expires > %d LIMIT 1", $stock_id, time() ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			);
			if ( ! $held ) {
				return;
			}
		}
		self::emit(
			'stock.updated',
			array(
				'product_ref' => (string) $stock_id,
				'stock'       => (int) $product->get_stock_quantity(),
			)
		);
	}

	/**
	 * After WooCommerce reduces stock for an order, push fresh stock levels for any recently held items.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function on_order_stock_reduced( $order ) {
		if ( ! self::enabled() || ! $order instanceof WC_Order ) {
			return;
		}
		$seen = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$prod = $item->get_product();
			if ( ! $prod ) {
				continue;
			}
			$sid = (int) $prod->get_stock_managed_by_id();
			if ( isset( $seen[ $sid ] ) ) {
				continue;
			}
			$seen[ $sid ] = true;
			$owner        = ( $sid === $prod->get_id() ) ? $prod : wc_get_product( $sid );
			if ( $owner instanceof WC_Product ) {
				self::on_stock( $owner );
			}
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
		if ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		self::flush( 1 );
	}

	/**
	 * Cron handler: drain up to 5 batches per minute during spikes.
	 */
	public static function cron_flush() {
		for ( $i = 0; $i < 5; $i++ ) {
			if ( ! self::flush( 5 ) ) {
				break;
			}
		}
	}

	/**
	 * Send queued events. Failed ones wait and try again later. Old ones are dropped.
	 * Claims selected rows before sending so concurrent PHP workers do not send duplicate batches.
	 *
	 * @param int $timeout Seconds to wait for SOO Cloud.
	 * @return bool True if a batch was sent successfully and more rows may remain.
	 */
	public static function flush( $timeout = 5 ) {
		if ( ! self::enabled() ) {
			return false;
		}
		global $wpdb;
		$table = SOOCH_Db::outbox();
		$now   = time();

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created < %d OR attempts >= %d", $now - self::MAX_AGE, self::MAX_TRIES ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, payload, attempts FROM {$table} WHERE next_try <= %d ORDER BY id ASC LIMIT %d", $now, self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( empty( $rows ) ) {
			return false;
		}

		$ids = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );
		// Claim these rows for 30 seconds so parallel PHP requests do not double-send the same batch.
		$claimed = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET next_try = %d WHERE id IN ({$ids}) AND next_try <= %d", $now + 30, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( $claimed <= 0 ) {
			return false;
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

		if ( 200 === $code ) {
			delete_transient( 'sooch_cloud_backoff' );
			$wpdb->query( "DELETE FROM {$table} WHERE id IN ({$ids})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			update_option( 'sooch_cloud_last', array( 'time' => $now, 'ok' => true, 'sent' => count( $events ) ), false );
			return count( $rows ) >= self::BATCH;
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
		return false;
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
		if ( false !== get_transient( 'sooch_cloud_report_err' ) ) {
			return new WP_Error( 'sooch_report', 'SOO Cloud did not answer recently.' );
		}
		$res = self::request( 'GET', '/v1/report?days=' . (int) $days, '', 3 );
		if ( is_wp_error( $res ) ) {
			set_transient( 'sooch_cloud_report_err', 1, MINUTE_IN_SECONDS );
			return $res;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) || ! is_array( $data ) ) {
			set_transient( 'sooch_cloud_report_err', 1, MINUTE_IN_SECONDS );
			return new WP_Error( 'sooch_report', 'SOO Cloud did not return the report.' );
		}
		set_transient( 'sooch_cloud_report', $data, 60 );
		return $data;
	}

	// ---------------------------------------------------------------- plan and fair queue (Pro plan)
	//
	// The paid feature runs at SOO Cloud. The plugin only asks "which plan, which features", shows the choices, and asks
	// SOO Cloud before it takes a hold ("is it this shopper's turn?"). Stock and holds stay in this shop, and the local
	// lock decides last, so SOO Cloud can never cause overselling. If SOO Cloud does not answer in time, the shopper is
	// let through (fail open).

	/**
	 * The plan of this shop at SOO Cloud. Cached for ten minutes; a failure is remembered for one minute so a slow
	 * SOO Cloud never slows a page more than once. Null when not connected or when SOO Cloud did not answer.
	 *
	 * @param bool $fetch Ask SOO Cloud when the answer is not cached. False on a page view or an add to cart: use the cache only.
	 * @return array|null
	 */
	public static function plan( $fetch = true ) {
		if ( ! self::enabled() ) {
			return null;
		}
		$cached = get_transient( 'sooch_cloud_plan' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( ! $fetch || false !== get_transient( 'sooch_cloud_plan_err' ) ) {
			return null;
		}
		$res = self::request( 'GET', '/v1/plan', '', 2 );
		$data = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) || ! is_array( $data ) || ! isset( $data['plan'] ) ) {
			set_transient( 'sooch_cloud_plan_err', 1, MINUTE_IN_SECONDS );
			return null;
		}
		set_transient( 'sooch_cloud_plan', $data, 10 * MINUTE_IN_SECONDS );
		return $data;
	}

	/**
	 * Does the plan include this feature, and does SOO Cloud offer it today?
	 *
	 * @param string $name  Feature name, for example fair_queue.
	 * @param bool   $fetch Ask SOO Cloud when the plan is not cached.
	 * @return bool
	 */
	public static function feature_available( $name, $fetch = true ) {
		$plan = self::plan( $fetch );
		return is_array( $plan ) && ! empty( $plan['features'][ $name ]['available'] );
	}

	/**
	 * Keep the plan cached while the fair queue is on, so a page or an add to cart never waits for SOO Cloud.
	 * Runs with the one-minute job.
	 */
	public static function refresh_plan() {
		if ( self::enabled() && 'yes' === get_option( 'sooch_queue', 'no' ) ) {
			self::plan( true );
		}
	}

	/**
	 * Is the fair queue in use? It needs the connection, the browser choice (the page of a waiting shopper talks to SOO Cloud),
	 * the owner's choice, and the Pro plan.
	 *
	 * @param bool $fetch Ask SOO Cloud when the plan is not cached. False on a page view or an add to cart.
	 * @return bool
	 */
	public static function queue_enabled( $fetch = true ) {
		return self::browser_polling() && 'yes' === get_option( 'sooch_queue', 'no' ) && self::feature_available( 'fair_queue', $fetch );
	}

	/**
	 * Length of a turn in seconds, as the owner chose it.
	 *
	 * @return int
	 */
	public static function queue_window() {
		return max( 15, min( 300, (int) get_option( 'sooch_queue_window', 60 ) ) );
	}

	/**
	 * The proof, made with the secret of this shop, that a shopper may ask SOO Cloud about its place in line.
	 *
	 * @param string   $ref    Stock owner id (the product id at SOO Cloud).
	 * @param string   $holder Shopper id.
	 * @param int|null $exp    Optional Unix expiry timestamp (15 minutes).
	 * @return string
	 */
	public static function queue_sig( $ref, $holder, $exp = null ) {
		$msg = null !== $exp ? ( 'q|' . $ref . '|' . $holder . '|' . (int) $exp ) : ( 'q|' . $ref . '|' . $holder );
		return substr( hash_hmac( 'sha256', $msg, (string) get_option( 'sooch_cloud_secret', '' ) ), 0, 32 );
	}

	/**
	 * Address that the page of a waiting shopper asks for its place in line.
	 *
	 * @return string
	 */
	public static function queue_url() {
		return self::base_url() . '/v1/queue/me';
	}

	/**
	 * Ask SOO Cloud, before a hold is taken: may this shopper add this item now? Null means "no answer": let the shopper
	 * through. After a failure the question is not asked again for 30 seconds.
	 *
	 * @param string $ref    Stock owner id.
	 * @param string $holder Shopper id.
	 * @return array|null
	 */
	public static function queue_gate( $ref, $holder ) {
		if ( false !== get_transient( 'sooch_q_down' ) ) {
			return null;
		}
		$path = '/v1/queue/gate?product=' . rawurlencode( (string) $ref ) . '&holder=' . rawurlencode( (string) $holder );
		// Enforce a real 400 ms cURL timeout (WP_Http_Curl otherwise rounds sub-second timeouts up to 1 second).
		$ms_timeout = function ( $handle ) {
			if ( defined( 'CURLOPT_TIMEOUT_MS' ) && defined( 'CURLOPT_CONNECTTIMEOUT_MS' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
				curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT_MS, 400 );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
				curl_setopt( $handle, CURLOPT_TIMEOUT_MS, 400 );
			}
		};
		add_action( 'http_api_curl', $ms_timeout, 10, 1 );
		try {
			$res = self::request( 'GET', $path, '', 1 );
		} finally {
			remove_action( 'http_api_curl', $ms_timeout, 10 );
		}
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			set_transient( 'sooch_q_down', 1, 30 );
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return ( is_array( $data ) && isset( $data['allow'] ) ) ? $data : null;
	}

	/**
	 * Tell SOO Cloud how long a turn lasts.
	 *
	 * @return bool
	 */
	public static function push_queue_window() {
		$res = self::request( 'POST', '/v1/queue/settings', wp_json_encode( array( 'window' => self::queue_window() ) ), 4 );
		return ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res );
	}

	// ---------------------------------------------------------------- admin actions

	/**
	 * Start the free trial of the Pro plan (14 days, no card, once per shop address). SOO Cloud decides.
	 */
	public static function handle_trial() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'soo-cart-hold-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'sooch_cloud_trial', 'sooch_nonce' );
		$note = 'trial_error';
		if ( self::enabled() ) {
			$res  = self::request( 'POST', '/v1/trial', '{}', 5 );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			$data = is_wp_error( $res ) ? array() : json_decode( wp_remote_retrieve_body( $res ), true );
			if ( 200 === $code ) {
				$note = 'trial_started';
			} elseif ( 409 === $code && is_array( $data ) && ( isset( $data['error'] ) && 'trial_used' === $data['error'] ) ) {
				$note = 'trial_used';
			}
		}
		delete_transient( 'sooch_cloud_plan' );
		delete_transient( 'sooch_cloud_plan_err' );
		wp_safe_redirect( add_query_arg( array( 'page' => 'sooch', 'cloud' => $note ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Save the fair queue choices.
	 */
	public static function handle_queue() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'soo-cart-hold-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'sooch_cloud_queue', 'sooch_nonce' );
		delete_transient( 'sooch_cloud_plan' );
		delete_transient( 'sooch_cloud_plan_err' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above.
		$want   = ! empty( $_POST['sooch_queue'] );
		$window = isset( $_POST['sooch_queue_window'] ) ? absint( wp_unslash( $_POST['sooch_queue_window'] ) ) : 60;
		// phpcs:enable
		update_option( 'sooch_queue_window', max( 15, min( 300, $window ) ), false );
		if ( $want && ! self::browser_polling() ) {
			$note = 'queue_needs_browser';
		} elseif ( $want && ! self::feature_available( 'fair_queue' ) ) {
			$note = 'queue_not_in_plan';
		} else {
			update_option( 'sooch_queue', $want ? 'yes' : 'no', false );
			$note = $want ? 'queue_on' : 'queue_off';
			if ( $want ) {
				self::push_queue_window();
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'sooch', 'cloud' => $note ), admin_url( 'admin.php' ) ) );
		exit;
	}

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
		$res  = self::disconnect();
		$note = ! empty( $res['deleted'] ) ? ( ! empty( $res['active_subscription'] ) ? 'disconnected_sub' : 'disconnected' ) : 'disconnected_local';
		wp_safe_redirect( add_query_arg( array( 'page' => 'sooch', 'cloud' => $note ), admin_url( 'admin.php' ) ) );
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
