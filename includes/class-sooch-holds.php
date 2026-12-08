<?php
/**
 * Hold logic.
 *
 * Holds live in our own table. The WooCommerce stock count is never edited, and no filter touches
 * get_stock_quantity() (that filter caused an endless loop in a competitor plugin).
 *
 * Every change of a hold runs inside a named database lock for that one product (GET_LOCK), so two
 * shoppers can never both take the last unit.
 *
 * @package SOOCH
 */

defined( 'ABSPATH' ) || exit;

class SOOCH_Holds {

	const LOCK_WAIT = 3;

	/**
	 * Cached id of the current shopper.
	 *
	 * @var string|null
	 */
	private static $holder = null;

	/**
	 * Stock owners changed during this request. Their holds are matched to the cart at shutdown.
	 *
	 * @var array
	 */
	public static $touched = array();

	// ---------------------------------------------------------------- identity

	/**
	 * Forget the cached shopper id (after login or logout).
	 */
	public static function forget() {
		self::$holder = null;
	}

	/**
	 * Stable pseudonymous id of the current shopper. Empty when WooCommerce has no session.
	 * Holds follow the shopper when a guest logs in.
	 *
	 * @return string
	 */
	public static function holder_id() {
		if ( null !== self::$holder ) {
			return self::$holder;
		}
		if ( ! function_exists( 'WC' ) ) {
			return '';
		}
		$wc = WC();
		if ( null === $wc->session && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		if ( ! $wc->session ) {
			return '';
		}

		$user_id = get_current_user_id();
		$raw     = $user_id ? 'u' . $user_id : 's' . $wc->session->get_customer_id();
		$id      = substr( hash_hmac( 'sha256', $raw, wp_salt( 'auth' ) ), 0, 32 );

		$prev = $wc->session->get( 'sooch_holder' );
		if ( $prev && $prev !== $id ) {
			self::migrate( $prev, $id );
		}
		if ( $prev !== $id ) {
			$wc->session->set( 'sooch_holder', $id );
		}

		self::$holder = $id;
		return $id;
	}

	/**
	 * Move the holds of a guest to the account the guest logged in to.
	 *
	 * @param string $from Old id.
	 * @param string $to   New id.
	 */
	private static function migrate( $from, $to ) {
		global $wpdb;
		$table = SOOCH_Db::holds();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE holder = %s AND status = 'active' AND expires > %d", $from, time() ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		foreach ( (array) $rows as $row ) {
			$mine = self::my_hold( (int) $row->stock_id, $to );
			if ( $mine ) {
				if ( (int) $row->qty > (int) $mine->qty ) {
					$wpdb->update( $table, array( 'qty' => (int) $row->qty ), array( 'id' => (int) $mine->id ) );
					self::emit_updated( (int) $mine->id, (int) $row->stock_id, (int) $row->qty );
				}
				$wpdb->update( $table, array( 'status' => 'released' ), array( 'id' => (int) $row->id ) );
				self::emit_ended( $row, 'released', 0 );
			} else {
				$wpdb->update( $table, array( 'holder' => $to ), array( 'id' => (int) $row->id ) );
				self::emit_updated( (int) $row->id, (int) $row->stock_id, (int) $row->qty, $to );
			}
		}
	}

	// ---------------------------------------------------------------- products

	/**
	 * The product that owns the stock (the parent for a variation that shares stock).
	 *
	 * @param WC_Product|false|null $product Product.
	 * @return WC_Product|null
	 */
	public static function stock_product( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return null;
		}
		$id = $product->get_stock_managed_by_id();
		if ( $id === $product->get_id() ) {
			return $product;
		}
		$owner = wc_get_product( $id );
		return $owner instanceof WC_Product ? $owner : null;
	}

	/**
	 * Is this stock owner held: stock is managed, backorders are off, and the store rules say yes.
	 *
	 * @param WC_Product|null $sp Stock owner.
	 * @return bool
	 */
	public static function is_guarded( $sp ) {
		if ( ! SOOCH_Settings::enabled() || ! $sp instanceof WC_Product || ! $sp->managing_stock() ) {
			return false;
		}
		if ( 'no' !== $sp->get_backorders() ) {
			return false;
		}
		$qty = $sp->get_stock_quantity();
		if ( null === $qty || $qty <= 0 ) {
			return false;
		}
		$override = (string) $sp->get_meta( '_sooch_hold', true );
		if ( 'no' === $override ) {
			return false;
		}
		if ( 'yes' === $override ) {
			return true;
		}
		switch ( SOOCH_Settings::mode() ) {
			case SOOCH_Settings::MODE_ALL:
				return true;
			case SOOCH_Settings::MODE_MARKED:
				return false;
			default:
				return $qty <= SOOCH_Settings::threshold();
		}
	}

	/**
	 * Stock read straight from the database, so a change made a moment ago by another request is seen.
	 *
	 * @param int $stock_id Stock owner id.
	 * @return int|null
	 */
	private static function fresh_stock( $stock_id ) {
		global $wpdb;
		$value = $wpdb->get_var(
			$wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock' LIMIT 1", $stock_id )
		);
		return null === $value ? null : (int) floor( (float) $value );
	}

	/**
	 * Units that WooCommerce itself holds for orders waiting for payment (not ours).
	 *
	 * @param WC_Product $sp Stock owner.
	 * @return int
	 */
	public static function wc_held( $sp ) {
		if ( ! function_exists( 'wc_get_held_stock_quantity' ) ) {
			return 0;
		}
		$exclude = 0;
		if ( function_exists( 'WC' ) && WC()->session ) {
			$exclude = absint( WC()->session->get( 'order_awaiting_payment' ) );
			if ( ! $exclude ) {
				$exclude = absint( WC()->session->get( 'store_api_draft_order', 0 ) );
			}
		}
		return (int) wc_get_held_stock_quantity( $sp, $exclude );
	}

	// ---------------------------------------------------------------- reads

	/**
	 * Units held by other shoppers.
	 *
	 * @param int    $stock_id Stock owner id.
	 * @param string $holder   Current shopper.
	 * @return int
	 */
	public static function others_qty( $stock_id, $holder ) {
		global $wpdb;
		$table = SOOCH_Db::holds();
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(qty),0) FROM {$table} WHERE stock_id = %d AND status = 'active' AND expires > %d AND holder <> %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$stock_id,
				time(),
				$holder
			)
		);
	}

	/**
	 * Seconds until the first hold of another shopper ends. Null when there is none.
	 *
	 * @param int    $stock_id Stock owner id.
	 * @param string $holder   Current shopper.
	 * @return int|null
	 */
	public static function next_free_in( $stock_id, $holder ) {
		global $wpdb;
		$table = SOOCH_Db::holds();
		$min   = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN(expires) FROM {$table} WHERE stock_id = %d AND status = 'active' AND expires > %d AND holder <> %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$stock_id,
				time(),
				$holder
			)
		);
		return $min ? max( 0, (int) $min - time() ) : null;
	}

	/**
	 * The active hold of a shopper on a stock owner.
	 *
	 * @param int    $stock_id Stock owner id.
	 * @param string $holder   Shopper.
	 * @return object|null
	 */
	public static function my_hold( $stock_id, $holder ) {
		global $wpdb;
		$table = SOOCH_Db::holds();
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE stock_id = %d AND holder = %s AND status = 'active' AND expires > %d ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$stock_id,
				$holder,
				time()
			)
		);
	}

	/**
	 * Soonest end of any active hold of a shopper.
	 *
	 * @param string $holder Shopper.
	 * @return int|null Unix time.
	 */
	public static function soonest_expiry( $holder ) {
		global $wpdb;
		$table = SOOCH_Db::holds();
		$min   = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN(expires) FROM {$table} WHERE holder = %s AND status = 'active' AND expires > %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$holder,
				time()
			)
		);
		return $min ? (int) $min : null;
	}

	// ---------------------------------------------------------------- the lock

	/**
	 * Take the lock of one product. Returns the lock name, 'none' when the database has no GET_LOCK
	 * (SQLite: writes are serialized anyway), or false when another request holds it too long.
	 *
	 * @param int $stock_id Stock owner id.
	 * @return string|false
	 */
	private static function lock( $stock_id ) {
		global $wpdb;
		$name = 'sooch_' . md5( DB_NAME . $wpdb->prefix . $stock_id );
		$wpdb->suppress_errors( true );
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_WAIT ) );
		$wpdb->suppress_errors( false );
		if ( null === $got ) {
			return 'none';
		}
		return '1' === (string) $got ? $name : false;
	}

	/**
	 * Release the lock.
	 *
	 * @param string|false $name Lock name.
	 */
	private static function unlock( $name ) {
		global $wpdb;
		if ( $name && 'none' !== $name ) {
			$wpdb->suppress_errors( true );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$wpdb->suppress_errors( false );
		}
	}

	// ---------------------------------------------------------------- writes

	/**
	 * One-way hash of the client IP address for short-lived rate-limit transients (never stored in clear).
	 *
	 * @return string
	 */
	private static function client_ip_hash() {
		$ip = '';
		if ( class_exists( 'WC_Geolocation' ) && method_exists( 'WC_Geolocation', 'get_ip_address' ) ) {
			$ip = (string) WC_Geolocation::get_ip_address();
		} elseif ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}
		return '' !== $ip ? substr( hash_hmac( 'sha256', 'ip|' . $ip, wp_salt( 'nonce' ) ), 0, 16 ) : '';
	}

	/**
	 * Limit how many new holds an anonymous IP can create per hour to stop bots locking low-stock items.
	 *
	 * @param string $holder Shopper id.
	 * @return bool
	 */
	private static function ip_hold_allowed( $holder ) {
		if ( is_user_logged_in() ) {
			return true;
		}
		$iph = self::client_ip_hash();
		if ( '' === $iph ) {
			return true;
		}
		$key   = 'sooch_iph_' . $iph;
		$state = get_transient( $key );
		if ( ! is_array( $state ) ) {
			$state = array( 'n' => 0 );
		}
		$limit = (int) apply_filters( 'sooch_max_holds_per_ip_hour', 20 );
		if ( $limit > 0 && $state['n'] >= $limit ) {
			return false;
		}
		$state['n']++;
		set_transient( $key, $state, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Limit how many distinct waiting shoppers one IP can register per product per hour.
	 *
	 * @param int    $stock_id Stock owner id.
	 * @param string $holder   Shopper id.
	 * @return bool
	 */
	private static function ip_waiter_allowed( $stock_id, $holder ) {
		$iph = self::client_ip_hash();
		if ( '' === $iph ) {
			return true;
		}
		$key  = 'sooch_ipw_' . md5( $stock_id . '|' . $iph );
		$list = get_transient( $key );
		if ( ! is_array( $list ) ) {
			$list = array();
		}
		if ( in_array( $holder, $list, true ) ) {
			return true;
		}
		if ( count( $list ) >= 5 ) {
			return false;
		}
		$list[] = $holder;
		set_transient( $key, $list, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Take or resize the hold of a shopper so it covers $want units in total, if that many are free.
	 * An existing hold keeps its end time. A new hold starts the clock.
	 *
	 * @param WC_Product $sp     Stock owner.
	 * @param string     $holder Shopper.
	 * @param int        $want   Units wanted in total.
	 * @return array ok, reason (busy, limit, held), available (units this shopper can hold in total), others, wc.
	 */
	public static function reserve( $sp, $holder, $want ) {
		$stock_id = $sp->get_id();
		$want     = max( 0, (int) $want );

		$lock = self::lock( $stock_id );
		if ( false === $lock ) {
			return array( 'ok' => false, 'reason' => 'busy', 'available' => 0, 'others' => 0, 'wc' => 0 );
		}

		try {
			$stock = self::fresh_stock( $stock_id );
			if ( null === $stock ) {
				$stock = (int) $sp->get_stock_quantity();
			}
			$others    = self::others_qty( $stock_id, $holder );
			$wc        = self::wc_held( $sp );
			$available = $stock - $others - $wc;
			$max       = SOOCH_Settings::max_per_shopper();

			if ( $max > 0 && $want > $max ) {
				return array( 'ok' => false, 'reason' => 'limit', 'available' => max( 0, min( $available, $max ) ), 'others' => $others, 'wc' => $wc, 'max' => $max );
			}
			if ( $want > $available ) {
				return array( 'ok' => false, 'reason' => 'held', 'available' => max( 0, $available ), 'others' => $others, 'wc' => $wc );
			}

			if ( ! self::my_hold( $stock_id, $holder ) && $want > 0 && ! self::ip_hold_allowed( $holder ) ) {
				return array( 'ok' => false, 'reason' => 'busy', 'available' => max( 0, $available ), 'others' => $others, 'wc' => $wc );
			}

			self::write_hold( $sp, $holder, $want );
			return array( 'ok' => true, 'reason' => '', 'available' => $available, 'others' => $others, 'wc' => $wc );
		} finally {
			self::unlock( $lock );
		}
	}

	/**
	 * Write the hold row. Runs inside the lock.
	 *
	 * @param WC_Product $sp     Stock owner.
	 * @param string     $holder Shopper.
	 * @param int        $qty    Units. Zero releases the hold.
	 */
	private static function write_hold( $sp, $holder, $qty ) {
		global $wpdb;
		$table    = SOOCH_Db::holds();
		$stock_id = $sp->get_id();

		if ( $qty <= 0 ) {
			self::release( $stock_id, $holder );
			return;
		}

		$mine = self::my_hold( $stock_id, $holder );
		if ( $mine ) {
			if ( (int) $mine->qty !== (int) $qty ) {
				$wpdb->update( $table, array( 'qty' => (int) $qty ), array( 'id' => (int) $mine->id ) );
				self::emit_updated( (int) $mine->id, $stock_id, (int) $qty );
			}
			return;
		}

		$now     = time();
		$expires = $now + SOOCH_Settings::ttl();
		$wpdb->insert(
			$table,
			array(
				'stock_id' => (int) $stock_id,
				'holder'   => $holder,
				'qty'      => (int) $qty,
				'created'  => $now,
				'expires'  => $expires,
				'status'   => 'active',
				'value'    => (float) wc_get_price_excluding_tax( $sp ) * (int) $qty,
			)
		);
		set_transient( 'sooch_recent_' . $stock_id, 1, DAY_IN_SECONDS );
		SOOCH_Connector::emit(
			'hold.created',
			array(
				'hold_ref'    => (string) $wpdb->insert_id,
				'product_ref' => (string) $stock_id,
				'holder'      => $holder,
				'qty'         => (int) $qty,
				'expires_at'  => $expires,
				'stock'       => (int) $sp->get_stock_quantity(),
			)
		);
	}

	/**
	 * Lower a hold to match the cart. Never raises it.
	 *
	 * @param int    $stock_id Stock owner id.
	 * @param string $holder   Shopper.
	 * @param int    $qty      Units now in the cart.
	 */
	public static function shrink_to( $stock_id, $holder, $qty ) {
		global $wpdb;
		$mine = self::my_hold( $stock_id, $holder );
		if ( ! $mine ) {
			return;
		}
		if ( $qty <= 0 ) {
			self::release( $stock_id, $holder );
		} elseif ( (int) $mine->qty > (int) $qty ) {
			$wpdb->update( SOOCH_Db::holds(), array( 'qty' => (int) $qty ), array( 'id' => (int) $mine->id ) );
			self::emit_updated( (int) $mine->id, (int) $stock_id, (int) $qty );
		}
	}

	/**
	 * End holds that match a condition, and tell SOO Cloud (when connected).
	 *
	 * @param string $where    SQL condition with placeholders.
	 * @param array  $args     Values of the placeholders.
	 * @param string $status   New status.
	 * @param int    $order_id Order id, for converted holds.
	 * @return int Rows changed.
	 */
	private static function end_rows( $where, $args, $status, $order_id = 0 ) {
		global $wpdb;
		$table = SOOCH_Db::holds();
		$run   = function ( $sql ) use ( $wpdb, $args ) {
			return empty( $args ) ? $sql : $wpdb->prepare( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};

		$rows = array();
		if ( SOOCH_Connector::enabled() ) {
			$rows = $wpdb->get_results( $run( "SELECT id, stock_id, value FROM {$table} WHERE {$where}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$set = 'converted' === $status
			? $wpdb->prepare( 'status = %s, order_id = %d', $status, $order_id )
			: $wpdb->prepare( 'status = %s', $status );
		$n   = (int) $wpdb->query( $run( "UPDATE {$table} SET {$set} WHERE {$where}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( (array) $rows as $row ) {
			self::emit_ended( $row, $status, $order_id );
		}
		return $n;
	}

	/**
	 * Tell SOO Cloud that a hold changed its units, or its shopper.
	 *
	 * @param int         $hold_id  Hold id.
	 * @param int         $stock_id Stock owner id.
	 * @param int         $qty      Units.
	 * @param string|null $holder   New shopper id, when it changed.
	 */
	private static function emit_updated( $hold_id, $stock_id, $qty, $holder = null ) {
		if ( ! SOOCH_Connector::enabled() ) {
			return;
		}
		$data = array(
			'hold_ref'    => (string) $hold_id,
			'product_ref' => (string) $stock_id,
			'qty'         => (int) $qty,
		);
		if ( $holder ) {
			$data['holder'] = $holder;
		}
		SOOCH_Connector::emit( 'hold.updated', $data );
	}

	/**
	 * Tell SOO Cloud that a hold ended before its time.
	 *
	 * @param object $row      Row with id, stock_id and value.
	 * @param string $status   released or converted.
	 * @param int    $order_id Order id.
	 */
	private static function emit_ended( $row, $status, $order_id ) {
		if ( ! SOOCH_Connector::enabled() ) {
			return;
		}
		$stock_id = (int) $row->stock_id;
		set_transient( 'sooch_recent_' . $stock_id, 1, DAY_IN_SECONDS );
		$product = wc_get_product( $stock_id );
		$data    = array(
			'hold_ref' => (string) $row->id,
			'status'   => $status,
		);
		if ( $product ) {
			$data['stock'] = (int) $product->get_stock_quantity();
		}
		if ( 'converted' === $status ) {
			$data['order_ref'] = (string) $order_id;
			$value             = (float) $row->value;
			$stock_reduced     = false;
			if ( $order_id && function_exists( 'wc_get_order' ) ) {
				$order = wc_get_order( $order_id );
				if ( $order instanceof WC_Order ) {
					$stock_reduced = (bool) $order->get_data_store()->get_stock_reduced( $order_id );
					$order_val     = 0.0;
					foreach ( $order->get_items() as $item ) {
						if ( ! $item instanceof WC_Order_Item_Product ) {
							continue;
						}
						$iprod = $item->get_product();
						if ( $iprod && (int) $iprod->get_stock_managed_by_id() === $stock_id ) {
							$order_val += (float) $item->get_subtotal();
						}
					}
					if ( $order_val > 0 ) {
						$value = $order_val;
					}
				}
			}
			$data['value']         = $value;
			$data['stock_reduced'] = $stock_reduced;
		}
		SOOCH_Connector::emit( 'hold.ended', $data );
	}

	/**
	 * End the hold of a shopper on one stock owner.
	 *
	 * @param int    $stock_id Stock owner id.
	 * @param string $holder   Shopper.
	 * @param string $status   New status.
	 */
	public static function release( $stock_id, $holder, $status = 'released' ) {
		self::end_rows( "stock_id = %d AND holder = %s AND status = 'active'", array( $stock_id, $holder ), $status );
	}

	/**
	 * End all holds of a shopper.
	 *
	 * @param string $holder Shopper.
	 */
	public static function release_holder( $holder ) {
		self::end_rows( "holder = %s AND status = 'active'", array( $holder ), 'released' );
	}

	/**
	 * An order was created: the holds of the shopper become sales.
	 *
	 * @param string $holder   Shopper.
	 * @param int    $order_id Order id.
	 */
	public static function convert_holder( $holder, $order_id ) {
		self::end_rows( "holder = %s AND status = 'active' AND expires > %d", array( $holder, time() ), 'converted', $order_id );
	}

	/**
	 * End every active hold (admin button).
	 *
	 * @return int Rows changed.
	 */
	public static function release_all() {
		return self::end_rows( "status = 'active'", array(), 'released' );
	}

	/**
	 * Mark expired holds. This is housekeeping for the reports only: every read already ignores a hold whose
	 * time has passed. So it runs at most once a minute (and always from cron), and a deadlock under load is harmless.
	 *
	 * @param bool $force Run now, whatever the last run was.
	 */
	public static function purge_expired( $force = false ) {
		global $wpdb;
		$now = time();
		if ( ! $force ) {
			$last = (int) get_option( 'sooch_last_purge', 0 );
			if ( $now - $last < 60 ) {
				return;
			}
			update_option( 'sooch_last_purge', $now, false );
		}
		$table = SOOCH_Db::holds();
		$wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'expired' WHERE status = 'active' AND expires <= %d", $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( false );
	}

	/**
	 * Delete rows older than the report window (cron).
	 */
	public static function cleanup() {
		global $wpdb;
		self::purge_expired( true );
		$table = SOOCH_Db::holds();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status <> 'active' AND created < %d", time() - 90 * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	// ---------------------------------------------------------------- cart helpers

	/**
	 * Cart lines grouped by stock owner.
	 *
	 * @return array stock_id => array( sp, qty, lines ( key => array( name, qty ) ) ).
	 */
	public static function cart_groups() {
		$groups = array();
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $groups;
		}
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			if ( empty( $item['data'] ) ) {
				continue;
			}
			$sp = self::stock_product( $item['data'] );
			if ( ! $sp ) {
				continue;
			}
			$sid = $sp->get_id();
			if ( ! isset( $groups[ $sid ] ) ) {
				$groups[ $sid ] = array( 'sp' => $sp, 'qty' => 0, 'lines' => array() );
			}
			$groups[ $sid ]['qty']          += (int) $item['quantity'];
			$groups[ $sid ]['lines'][ $key ] = array( 'name' => $item['data']->get_name(), 'qty' => (int) $item['quantity'] );
		}
		return $groups;
	}

	/**
	 * Tell SOO Cloud that this shopper waits for this item. At most once a minute per shopper and item.
	 *
	 * @param int    $stock_id Stock owner id.
	 * @param string $holder   Shopper.
	 */
	private static function tell_cloud_waiting( $stock_id, $holder ) {
		$key = 'sooch_w_' . md5( $stock_id . '|' . $holder );
		if ( false !== get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, 60 );
		// A hint for the fair queue: someone waited for this item a moment ago, so a line may exist. Without it, an add
		// to cart never asks SOO Cloud (no extra time for items nobody waits for).
		set_transient( 'sooch_qw_' . $stock_id, 1, 15 * MINUTE_IN_SECONDS );
		SOOCH_Connector::emit(
			'waiter.seen',
			array(
				'product_ref' => (string) $stock_id,
				'holder'      => $holder,
			)
		);
	}

	/**
	 * Format seconds as mm:ss.
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	public static function fmt( $seconds ) {
		$seconds = max( 0, (int) $seconds );
		return sprintf( '%02d:%02d', floor( $seconds / 60 ), $seconds % 60 );
	}

	// ---------------------------------------------------------------- status for the browser

	/**
	 * Status for the browser script.
	 *
	 * @param int $product_id   Product on the current page. Zero when none.
	 * @param int $variation_id Selected variation. Zero when none.
	 * @return array
	 */
	public static function status( $product_id, $variation_id = 0 ) {
		self::purge_expired();

		$out = array(
			'enabled'     => SOOCH_Settings::enabled(),
			'guarded'     => false,
			'state'       => 'open',
			'soldout'     => false,
			'bar'         => null,
			'my'          => null,
			'other'       => null,
			'left'        => null,
			'single'      => false,
			'now'         => time(),
		);

		$holder = self::holder_id();
		if ( '' === $holder || ! $out['enabled'] ) {
			return $out;
		}

		$soonest = self::soonest_expiry( $holder );
		if ( $soonest ) {
			$out['bar'] = array( 'expires_in' => max( 0, $soonest - time() ) );
		}

		if ( ! $product_id ) {
			return $out;
		}

		if ( 'publish' !== get_post_status( $product_id ) ) {
			return $out; // Deleted, in the trash, or a draft: there is nothing to hold.
		}
		if ( $variation_id ) {
			$product = wc_get_product( $variation_id );
			if ( ! $product || ! $product->is_type( 'variation' ) || (int) $product->get_parent_id() !== (int) $product_id || 'publish' !== get_post_status( $variation_id ) ) {
				return $out;
			}
		} else {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				return $out;
			}
		}
		$sp = self::stock_product( $product );
		if ( ! $sp ) {
			return $out;
		}
		// Sold-out product (stock <= 0, no backorders): tell the browser clearly so it never shows "It's free now!".
		if ( $sp->managing_stock() && 'no' === $sp->get_backorders() && null !== $sp->get_stock_quantity() && (int) $sp->get_stock_quantity() <= 0 ) {
			$out['state']   = 'soldout';
			$out['soldout'] = true;
			return $out;
		}
		if ( ! self::is_guarded( $sp ) ) {
			return $out;
		}
		$out['guarded'] = true;

		$stock_id = $sp->get_id();
		$stock    = (int) $sp->get_stock_quantity();
		$out['single'] = $stock <= 1;

		$mine = self::my_hold( $stock_id, $holder );
		if ( $mine ) {
			$out['state'] = 'mine';
			$out['my']    = array(
				'qty'        => (int) $mine->qty,
				'expires_in' => max( 0, (int) $mine->expires - time() ),
			);
			return $out;
		}

		$others    = self::others_qty( $stock_id, $holder );
		$wc        = self::wc_held( $sp );
		$available = $stock - $others - $wc;

		if ( $available <= 0 && ( $others + $wc ) > 0 ) {
			$out['state'] = 'held';
			$out['other'] = array(
				'qty'     => $others + $wc,
				'free_in' => 0 === $wc ? self::next_free_in( $stock_id, $holder ) : null,
			);
			// Connected to SOO Cloud: tell it a shopper found this item held. Require an established WooCommerce session
			// cookie before recording a waiter or issuing a queue signature, so cookie-less bots cannot flood the queue.
			if ( SOOCH_Connector::enabled() ) {
				$had_session = WC()->session && method_exists( WC()->session, 'has_session' ) && WC()->session->has_session();
				if ( ! $had_session ) {
					if ( WC()->session && method_exists( WC()->session, 'set_customer_session_cookie' ) ) {
						WC()->session->set_customer_session_cookie( true );
					}
					$out['session_init'] = true;
				} elseif ( self::ip_waiter_allowed( $stock_id, $holder ) ) {
					self::tell_cloud_waiting( $stock_id, $holder );
					// Fair queue (Pro): give the page a short-lived signed proof (15 min) to ask SOO Cloud for its place in line.
					if ( SOOCH_Connector::queue_enabled() ) {
						$exp          = time() + 900;
						$out['queue'] = array(
							'product' => (string) $stock_id,
							'holder'  => $holder,
							'exp'     => $exp,
							'sig'     => SOOCH_Connector::queue_sig( (string) $stock_id, $holder, $exp ),
						);
					}
				}
			}
			return $out;
		}

		if ( ( $others + $wc ) > 0 ) {
			$out['state'] = 'low';
			$out['left']  = $available;
			$out['other'] = array(
				'qty'     => $others + $wc,
				'free_in' => 0 === $wc ? self::next_free_in( $stock_id, $holder ) : null,
			);
		}

		return $out;
	}
}
