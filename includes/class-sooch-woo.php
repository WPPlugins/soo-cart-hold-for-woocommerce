<?php
/**
 * WooCommerce hooks: classic cart and checkout, and the Store API used by the cart and checkout blocks.
 *
 * Rule: a hold is taken inside the add-to-cart validation (atomic, under the product lock), so a shopper
 * who is told "added" always holds the units. At shutdown the hold is matched to the real cart.
 *
 * @package SOOCH
 */

defined( 'ABSPATH' ) || exit;

class SOOCH_Woo {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_add' ), 999, 5 );
		add_filter( 'woocommerce_update_cart_validation', array( __CLASS__, 'validate_update' ), 999, 4 );
		add_filter( 'woocommerce_store_api_cart_item_quantity_validation', array( __CLASS__, 'store_api_quantity' ), 20, 4 );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_added' ), 20, 4 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( __CLASS__, 'on_quantity' ), 20, 4 );
		add_action( 'woocommerce_cart_item_removed', array( __CLASS__, 'on_removed' ), 20, 2 );
		add_action( 'woocommerce_cart_emptied', array( __CLASS__, 'on_emptied' ), 20 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_order' ), 20 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_order' ), 20 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'check_cart' ), 20 );
		add_action( 'woocommerce_store_api_cart_errors', array( __CLASS__, 'store_api_errors' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'shutdown', array( __CLASS__, 'reconcile' ), 1 );
		add_action( 'wp_login', array( 'SOOCH_Holds', 'forget' ) );
		add_action( 'wp_logout', array( 'SOOCH_Holds', 'forget' ) );
		add_action( 'sooch_cleanup', array( 'SOOCH_Holds', 'cleanup' ) );
	}

	// ---------------------------------------------------------------- messages

	/**
	 * Text for a refused add.
	 *
	 * @param array      $res     Result of reserve().
	 * @param WC_Product $sp      Stock owner.
	 * @param int        $in_cart Units already in the cart.
	 * @return string
	 */
	private static function refusal( $res, $sp, $in_cart ) {
		if ( 'busy' === $res['reason'] ) {
			return __( 'The shop is busy. Please try again in a moment.', 'soo-cart-hold-for-woocommerce' );
		}
		if ( 'limit' === $res['reason'] ) {
			/* translators: %d: most units one shopper can hold */
			return sprintf( __( 'You can hold up to %d of this item.', 'soo-cart-hold-for-woocommerce' ), (int) $res['max'] );
		}

		$room = max( 0, (int) $res['available'] - (int) $in_cart );
		if ( $room > 0 ) {
			/* translators: %d: units still free */
			return sprintf( __( 'Only %d left. Other shoppers are holding the rest.', 'soo-cart-hold-for-woocommerce' ), $room );
		}

		$time   = ( empty( $res['wc'] ) ) ? SOOCH_Holds::next_free_in( $sp->get_id(), SOOCH_Holds::holder_id() ) : null;
		$single = (int) $sp->get_stock_quantity() <= 1;

		if ( null !== $time && $single ) {
			/* translators: %s: minutes and seconds */
			return sprintf( __( 'Another shopper is holding the last item. It may free up in %s.', 'soo-cart-hold-for-woocommerce' ), SOOCH_Holds::fmt( $time ) );
		}
		if ( null !== $time ) {
			/* translators: %s: minutes and seconds */
			return sprintf( __( 'Other shoppers are holding all remaining items. One may free up in %s.', 'soo-cart-hold-for-woocommerce' ), SOOCH_Holds::fmt( $time ) );
		}
		if ( $single ) {
			return __( 'Another shopper is holding the last item.', 'soo-cart-hold-for-woocommerce' );
		}
		return __( 'Other shoppers are holding all remaining items.', 'soo-cart-hold-for-woocommerce' );
	}

	/**
	 * Text for an add that the fair queue refused: it is the turn of another shopper.
	 *
	 * @param array $gate Answer of SOO Cloud.
	 * @return string
	 */
	private static function queue_message( $gate ) {
		$left = SOOCH_Holds::fmt( isset( $gate['wait'] ) ? (int) $gate['wait'] : 0 );
		if ( ! empty( $gate['in_line'] ) && ! empty( $gate['position'] ) ) {
			/* translators: 1: time left in the turn of another shopper, 2: place in line */
			return sprintf( __( 'It is the turn of another shopper in line (%1$s left). You are number %2$d in line.', 'soo-cart-hold-for-woocommerce' ), $left, (int) $gate['position'] );
		}
		/* translators: %s: time left in the turn of another shopper */
		return sprintf( __( 'It is the turn of another shopper in line (%s left). Please try again then.', 'soo-cart-hold-for-woocommerce' ), $left );
	}

	/**
	 * Ask SOO Cloud fair queue gate when a line may exist for this stock owner.
	 * Returns null when allowed (or fail-open), or the refusal gate array when blocked.
	 *
	 * @param int    $sid    Stock owner id.
	 * @param string $holder Shopper id.
	 * @return array|null
	 */
	private static function check_queue_gate( $sid, $holder ) {
		if ( false !== get_transient( 'sooch_qw_' . $sid ) && SOOCH_Connector::queue_enabled( false ) ) {
			$gate = SOOCH_Connector::queue_gate( (string) $sid, $holder );
			if ( is_array( $gate ) && empty( $gate['allow'] ) ) {
				return $gate;
			}
		}
		return null;
	}

	/**
	 * Keep the guest session cookie so the hold follows the shopper.
	 */
	private static function ensure_cookie() {
		if ( function_exists( 'WC' ) && WC()->session && method_exists( WC()->session, 'set_customer_session_cookie' ) ) {
			WC()->session->set_customer_session_cookie( true );
		}
	}

	// ---------------------------------------------------------------- validation

	/**
	 * Refuse an add when other shoppers hold the units. Take the hold when they do not.
	 *
	 * @param bool $passed       Current result.
	 * @param int  $product_id   Product id.
	 * @param int  $quantity     Quantity to add.
	 * @param int  $variation_id Variation id.
	 * @return bool
	 */
	public static function validate_add( $passed, $product_id, $quantity, $variation_id = 0 ) {
		if ( ! $passed || ! SOOCH_Settings::enabled() ) {
			return $passed;
		}

		$sp = SOOCH_Holds::stock_product( wc_get_product( $variation_id ? $variation_id : $product_id ) );
		if ( ! SOOCH_Holds::is_guarded( $sp ) ) {
			return $passed;
		}

		$holder = SOOCH_Holds::holder_id();
		if ( '' === $holder ) {
			return $passed;
		}

		$sid     = $sp->get_id();
		$gate    = self::check_queue_gate( $sid, $holder );
		if ( null !== $gate ) {
			wc_add_notice( self::queue_message( $gate ), 'error' );
			return false;
		}
		$groups  = SOOCH_Holds::cart_groups();
		$in_cart = isset( $groups[ $sid ] ) ? $groups[ $sid ]['qty'] : 0;

		// Fair queue (Pro): when a line may exist for this item, ask SOO Cloud whose turn it is (400 ms fail-open).
		// The local lock below still decides last, so this can never oversell.
		if ( 0 === (int) $in_cart ) {
			$gate = self::check_queue_gate( $sid, $holder );
			if ( null !== $gate ) {
				wc_add_notice( self::queue_message( $gate ), 'error' );
				return false;
			}
		}

		$res = SOOCH_Holds::reserve( $sp, $holder, $in_cart + (int) $quantity );

		if ( $res['ok'] ) {
			SOOCH_Holds::$touched[ $sid ] = true;
			self::ensure_cookie();
			return $passed;
		}

		wc_add_notice( self::refusal( $res, $sp, $in_cart ), 'error' );
		return false;
	}

	/**
	 * A quantity goes up in the cart: take the extra units, or refuse.
	 *
	 * @param bool   $passed        Current result.
	 * @param string $cart_item_key Line key.
	 * @param array  $values        Line.
	 * @param int    $quantity      New quantity.
	 * @return bool
	 */
	public static function validate_update( $passed, $cart_item_key, $values, $quantity ) {
		if ( ! $passed || ! SOOCH_Settings::enabled() || empty( $values['data'] ) ) {
			return $passed;
		}
		$old = isset( $values['quantity'] ) ? (int) $values['quantity'] : 0;
		if ( (int) $quantity <= $old ) {
			return $passed;
		}

		$sp = SOOCH_Holds::stock_product( $values['data'] );
		if ( ! SOOCH_Holds::is_guarded( $sp ) ) {
			return $passed;
		}
		$holder = SOOCH_Holds::holder_id();
		if ( '' === $holder ) {
			return $passed;
		}

		$sid     = $sp->get_id();
		$gate    = self::check_queue_gate( $sid, $holder );
		if ( null !== $gate ) {
			wc_add_notice( self::queue_message( $gate ), 'error' );
			return false;
		}
		$groups  = SOOCH_Holds::cart_groups();
		$in_cart = isset( $groups[ $sid ] ) ? $groups[ $sid ]['qty'] : 0;
		$total   = $in_cart - $old + (int) $quantity;
		$res     = SOOCH_Holds::reserve( $sp, $holder, $total );

		if ( $res['ok'] ) {
			SOOCH_Holds::$touched[ $sid ] = true;
			return $passed;
		}
		wc_add_notice( self::refusal( $res, $sp, $in_cart - $old ), 'error' );
		return false;
	}

	/**
	 * Block cart: a quantity goes up. The Store API does not use the classic filter above, so use its own.
	 * Take the extra units, or refuse with a clear message (the block cart shows it).
	 *
	 * @param bool|WP_Error $valid     Result so far.
	 * @param int|float     $quantity  New quantity of the line.
	 * @param WC_Product    $product   Product.
	 * @param array         $cart_item The line (its quantity is still the old one).
	 * @return bool|WP_Error
	 */
	public static function store_api_quantity( $valid, $quantity, $product, $cart_item ) {
		if ( ! SOOCH_Settings::enabled() || ! $product instanceof WC_Product ) {
			return $valid;
		}
		$old = isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 0;
		if ( (int) $quantity <= $old ) {
			return $valid;
		}
		$sp = SOOCH_Holds::stock_product( $product );
		if ( ! SOOCH_Holds::is_guarded( $sp ) ) {
			return $valid;
		}
		$holder = SOOCH_Holds::holder_id();
		if ( '' === $holder ) {
			return $valid;
		}

		$sid    = $sp->get_id();
		$gate   = self::check_queue_gate( $sid, $holder );
		if ( null !== $gate ) {
			return new WP_Error( 'sooch_queue', self::queue_message( $gate ) );
		}
		$groups = SOOCH_Holds::cart_groups();
		$others = ( isset( $groups[ $sid ] ) ? $groups[ $sid ]['qty'] : 0 ) - $old; // Units of this stock owner in other lines.
		$res    = SOOCH_Holds::reserve( $sp, $holder, $others + (int) $quantity );

		if ( $res['ok'] ) {
			SOOCH_Holds::$touched[ $sid ] = true;
			return $valid;
		}
		return new WP_Error( 'sooch_quantity', self::refusal( $res, $sp, $others ) );
	}

	// ---------------------------------------------------------------- keep holds equal to the cart

	/**
	 * Hold the cart quantity of a stock owner when it is not held yet (a path that skipped validation).
	 *
	 * @param WC_Product $sp     Stock owner.
	 * @param string     $holder Shopper.
	 * @param int        $qty    Units in the cart.
	 * @return array Result of reserve(), or ok when nothing changed.
	 */
	private static function ensure( $sp, $holder, $qty ) {
		$mine = SOOCH_Holds::my_hold( $sp->get_id(), $holder );
		if ( $mine && (int) $mine->qty >= $qty ) {
			if ( (int) $mine->qty > $qty ) {
				SOOCH_Holds::shrink_to( $sp->get_id(), $holder, $qty );
			}
			return array( 'ok' => true, 'available' => $qty );
		}
		if ( ! $mine && $qty > 0 ) {
			$gate = self::check_queue_gate( $sp->get_id(), $holder );
			if ( null !== $gate ) {
				return array( 'ok' => false, 'reason' => 'held', 'available' => 0, 'others' => 1, 'wc' => 0 );
			}
		}
		return SOOCH_Holds::reserve( $sp, $holder, $qty );
	}

	/**
	 * After an item was added.
	 *
	 * @param string $cart_item_key Key.
	 * @param int    $product_id    Product id.
	 * @param int    $quantity      Quantity.
	 * @param int    $variation_id  Variation id.
	 */
	public static function on_added( $cart_item_key, $product_id, $quantity, $variation_id ) {
		$sp = SOOCH_Holds::stock_product( wc_get_product( $variation_id ? $variation_id : $product_id ) );
		if ( ! SOOCH_Holds::is_guarded( $sp ) ) {
			return;
		}
		$holder = SOOCH_Holds::holder_id();
		if ( '' === $holder ) {
			return;
		}
		$groups = SOOCH_Holds::cart_groups();
		$sid    = $sp->get_id();
		if ( isset( $groups[ $sid ] ) ) {
			self::ensure( $sp, $holder, $groups[ $sid ]['qty'] );
			self::ensure_cookie();
		}
	}

	/**
	 * After a quantity change.
	 *
	 * @param string  $cart_item_key Key.
	 * @param int     $quantity      New quantity.
	 * @param int     $old_quantity  Old quantity.
	 * @param WC_Cart $cart          Cart.
	 */
	public static function on_quantity( $cart_item_key, $quantity, $old_quantity, $cart ) {
		$item = $cart->get_cart_item( $cart_item_key );
		if ( empty( $item['data'] ) ) {
			return;
		}
		$sp = SOOCH_Holds::stock_product( $item['data'] );
		if ( ! SOOCH_Holds::is_guarded( $sp ) ) {
			return;
		}
		$holder = SOOCH_Holds::holder_id();
		if ( '' === $holder ) {
			return;
		}
		$groups = SOOCH_Holds::cart_groups();
		$sid    = $sp->get_id();
		self::ensure( $sp, $holder, isset( $groups[ $sid ] ) ? $groups[ $sid ]['qty'] : 0 );
	}

	/**
	 * After an item was removed.
	 *
	 * @param string  $cart_item_key Key.
	 * @param WC_Cart $cart          Cart.
	 */
	public static function on_removed( $cart_item_key, $cart ) {
		if ( empty( $cart->removed_cart_contents[ $cart_item_key ] ) ) {
			return;
		}
		$item = $cart->removed_cart_contents[ $cart_item_key ];
		$id   = ! empty( $item['variation_id'] ) ? $item['variation_id'] : $item['product_id'];
		$sp   = SOOCH_Holds::stock_product( wc_get_product( $id ) );
		if ( ! $sp ) {
			return;
		}
		$holder = SOOCH_Holds::holder_id();
		if ( '' === $holder ) {
			return;
		}
		$groups = SOOCH_Holds::cart_groups();
		$sid    = $sp->get_id();
		SOOCH_Holds::shrink_to( $sid, $holder, isset( $groups[ $sid ] ) ? $groups[ $sid ]['qty'] : 0 );
	}

	/**
	 * After the cart was emptied.
	 */
	public static function on_emptied() {
		$holder = SOOCH_Holds::holder_id();
		if ( '' !== $holder ) {
			SOOCH_Holds::release_holder( $holder );
		}
	}

	/**
	 * An order was created. WooCommerce now takes over the units.
	 *
	 * @param int|WC_Order $order Order id (classic checkout) or order (Store API).
	 */
	public static function on_order( $order ) {
		$holder = SOOCH_Holds::holder_id();
		if ( '' === $holder ) {
			return;
		}
		$order_id = is_object( $order ) && method_exists( $order, 'get_id' ) ? (int) $order->get_id() : (int) $order;
		SOOCH_Holds::convert_holder( $holder, $order_id );
	}

	/**
	 * At shutdown: a refused or failed add must not leave a hold bigger than the cart.
	 */
	public static function reconcile() {
		if ( empty( SOOCH_Holds::$touched ) || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		$holder = SOOCH_Holds::holder_id();
		if ( '' === $holder ) {
			return;
		}
		$groups = SOOCH_Holds::cart_groups();
		foreach ( array_keys( SOOCH_Holds::$touched ) as $sid ) {
			SOOCH_Holds::shrink_to( $sid, $holder, isset( $groups[ $sid ] ) ? $groups[ $sid ]['qty'] : 0 );
		}
	}

	// ---------------------------------------------------------------- cart and checkout pages

	/**
	 * Items the shopper has in the cart but cannot hold now.
	 *
	 * @return array Each: group, available.
	 */
	private static function problems() {
		$problems = array();
		$holder   = SOOCH_Holds::holder_id();
		if ( '' === $holder ) {
			return $problems;
		}
		SOOCH_Holds::purge_expired();
		foreach ( SOOCH_Holds::cart_groups() as $group ) {
			if ( ! SOOCH_Holds::is_guarded( $group['sp'] ) ) {
				continue;
			}
			$res = self::ensure( $group['sp'], $holder, $group['qty'] );
			if ( ! $res['ok'] ) {
				$problems[] = array( 'group' => $group, 'available' => (int) $res['available'], 'reason' => $res['reason'] );
			}
		}
		return $problems;
	}

	/**
	 * Classic cart and checkout: take a lapsed hold again when the units are free. Reduce or remove the item when they are not.
	 */
	public static function check_cart() {
		// On the cart page, show first what the checkout page dropped. This runs before the page prints notices,
		// also when the cart is now empty (the empty-cart template has no earlier hook).
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			self::print_flash();
		}
		foreach ( self::problems() as $problem ) {
			$group = $problem['group'];
			$avail = $problem['available'];
			$names = implode( ', ', wp_list_pluck( $group['lines'], 'name' ) );

			if ( $avail <= 0 ) {
				$text = sprintf(
					/* translators: %s: product name */
					__( 'Your hold on "%s" ended and another shopper has it now. We removed it from your cart.', 'soo-cart-hold-for-woocommerce' ),
					$names
				);
			} else {
				$text = sprintf(
					/* translators: 1: units available, 2: product name */
					__( 'Only %1$d of "%2$s" are available now. We updated your cart.', 'soo-cart-hold-for-woocommerce' ),
					$avail,
					$names
				);
			}

			wc_add_notice( $text, 'error' );
			// The classic checkout page clears all notices and shows only a generic line. Keep ours for the cart page.
			if ( function_exists( 'is_checkout' ) && is_checkout() && ! wp_doing_ajax() && function_exists( 'WC' ) && WC()->session ) {
				$flash   = (array) WC()->session->get( 'sooch_flash', array() );
				$flash[] = $text;
				WC()->session->set( 'sooch_flash', array_slice( array_unique( $flash ), -3 ) );
			}

			$excess = $group['qty'] - $avail;
			foreach ( array_reverse( $group['lines'], true ) as $key => $line ) {
				if ( $excess <= 0 ) {
					break;
				}
				if ( $line['qty'] <= $excess ) {
					WC()->cart->remove_cart_item( $key );
					$excess -= $line['qty'];
				} else {
					WC()->cart->set_quantity( $key, $line['qty'] - $excess );
					$excess = 0;
				}
			}
		}
	}

	/**
	 * Show, on the classic cart page, the notices the checkout page dropped.
	 */
	public static function print_flash() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$flash = (array) WC()->session->get( 'sooch_flash', array() );
		if ( empty( $flash ) ) {
			return;
		}
		WC()->session->set( 'sooch_flash', array() );
		foreach ( $flash as $text ) {
			wc_add_notice( $text, 'error' );
		}
	}

	/**
	 * Block cart and checkout: add an error, so payment cannot start with units the shopper no longer holds.
	 *
	 * @param WP_Error $errors Errors.
	 * @param mixed    $cart   Cart controller or cart (not used).
	 */
	public static function store_api_errors( $errors, $cart = null ) {
		foreach ( self::problems() as $problem ) {
			$names = implode( ', ', wp_list_pluck( $problem['group']['lines'], 'name' ) );
			if ( $problem['available'] <= 0 ) {
				$errors->add(
					'sooch_hold_lost',
					sprintf(
						/* translators: %s: product name */
						__( 'Your hold on "%s" ended and another shopper has it now. Remove it from your cart to continue.', 'soo-cart-hold-for-woocommerce' ),
						$names
					)
				);
			} else {
				$errors->add(
					'sooch_hold_partial',
					sprintf(
						/* translators: 1: units available, 2: product name */
						__( 'Only %1$d of "%2$s" are available now. Lower the quantity to continue.', 'soo-cart-hold-for-woocommerce' ),
						$problem['available'],
						$names
					)
				);
			}
		}
	}

	// ---------------------------------------------------------------- browser script

	/**
	 * Load the browser script on every storefront page.
	 */
	public static function enqueue() {
		if ( is_admin() || ! SOOCH_Settings::enabled() ) {
			return;
		}

		wp_enqueue_style( 'sooch', SOOCH_URL . 'assets/sooch.css', array(), SOOCH_VERSION );
		wp_enqueue_script( 'sooch', SOOCH_URL . 'assets/sooch.js', array(), SOOCH_VERSION, true );

		$product_id  = 0;
		$product     = null;
		$add_url     = '';
		$is_variable = false;
		if ( function_exists( 'is_product' ) && is_product() ) {
			$product_id  = (int) get_the_ID();
			$product     = wc_get_product( $product_id );
			$is_variable = $product && $product->is_type( 'variable' );
			if ( $product && $product->is_type( 'simple' ) ) {
				$add_url = add_query_arg( array( 'add-to-cart' => $product_id, 'quantity' => 1 ), home_url( '/' ) );
			}
		}

		// Light status URL. Default: the early-exit answer of the main plugin file (works on every site).
		// Optional: poll.php, which skips all plugins, when the store owner turns it on and the folder layout is standard.
		$poll_url = add_query_arg( 'sooch_light', '1', home_url( '/' ) );
		if ( SOOCH_Settings::use_poll_file() && wp_normalize_path( dirname( untrailingslashit( SOOCH_DIR ), 3 ) ) === untrailingslashit( wp_normalize_path( ABSPATH ) ) ) {
			$poll_url = plugins_url( 'poll.php', SOOCH_FILE );
		}

		// Connected to SOO Cloud, and the owner turned on "browsers ask SOO Cloud directly" (off by default): waiting
		// shoppers ask SOO Cloud (it answers from the events this shop sends), so they put no load on this shop.
		// The cloud keys products by the stock owner (the parent for shared stock).
		$poll_kind = 'local';
		$owner_map = array();
		if ( SOOCH_Connector::browser_polling() ) {
			$poll_url  = SOOCH_Connector::light_url();
			$poll_kind = 'cloud';
			if ( $is_variable && $product ) {
				foreach ( $product->get_children() as $child_id ) {
					$child = wc_get_product( $child_id );
					if ( $child ) {
						$owner_map[ (string) $child_id ] = (int) $child->get_stock_managed_by_id();
					}
				}
			}
		}

		$config = array(
			'ajax'       => class_exists( 'WC_AJAX' ) ? WC_AJAX::get_endpoint( 'sooch_status' ) : '',
			'pollUrl'    => $poll_url,
			'pollKind'   => $poll_kind,
			'ownerMap'   => (object) $owner_map,
			// Fair queue (Pro): where the page of a waiting shopper asks for its place in line. Empty when the queue is off.
			// The plan comes from the cache only: a page view never waits for SOO Cloud.
			'queueUrl'   => SOOCH_Connector::queue_enabled( false ) ? SOOCH_Connector::queue_url() : '',
			'siteId'     => SOOCH_Connector::queue_enabled( false ) ? SOOCH_Connector::site_id() : '',
			'productId'  => $product_id,
			'isVariable' => $is_variable,
			'addUrl'     => $add_url,
			'pollHeld'   => SOOCH_Settings::poll_held() * 1000,
			'pollIdle'   => SOOCH_Settings::poll_idle() * 1000,
			'slowHeld'   => 15000,
			'anchors'    => array( 'form.cart', '.wp-block-add-to-cart-form', '.wp-block-woocommerce-add-to-cart-form', '.wc-block-components-product-button', '.entry-summary', 'main' ),
			'i18n'       => array(
				/* translators: %s: countdown, for example 14:32 */
				'reserved'       => __( 'Items in your cart are reserved for %s', 'soo-cart-hold-for-woocommerce' ),
				'ended'          => __( 'Your reservation has ended. Review your cart before you pay.', 'soo-cart-hold-for-woocommerce' ),
				/* translators: %s: countdown, for example 14:32 */
				'held'           => __( 'Another shopper is holding the last item. It may free up in %s.', 'soo-cart-hold-for-woocommerce' ),
				'heldNoTime'     => __( 'Another shopper is holding the last item.', 'soo-cart-hold-for-woocommerce' ),
				/* translators: %s: countdown, for example 14:32 */
				'heldMany'       => __( 'Other shoppers are holding all remaining items. One may free up in %s.', 'soo-cart-hold-for-woocommerce' ),
				'heldManyNoTime' => __( 'Other shoppers are holding all remaining items.', 'soo-cart-hold-for-woocommerce' ),
				/* translators: %d: number of units still free */
				'low'            => __( 'Only %d left right now. Other shoppers are holding the rest.', 'soo-cart-hold-for-woocommerce' ),
				'freeTitle'      => __( "It's free now!", 'soo-cart-hold-for-woocommerce' ),
				'freeText'       => __( 'The item is available. Add it to your cart before it goes.', 'soo-cart-hold-for-woocommerce' ),
				'addNow'         => __( 'Add to cart now', 'soo-cart-hold-for-woocommerce' ),
				/* translators: %d: place in line */
				'queueHeld'      => __( 'You are number %d in line.', 'soo-cart-hold-for-woocommerce' ),
				/* translators: 1: time left in the turn of another shopper, 2: place in line */
				'queueWait'      => __( 'The item is free, but it is the turn of another shopper in line (%1$s left). You are number %2$d in line.', 'soo-cart-hold-for-woocommerce' ),
				'turnTitle'      => __( 'It is your turn!', 'soo-cart-hold-for-woocommerce' ),
				/* translators: %s: time left to add the item */
				'turnText'       => __( 'Add it to your cart within %s.', 'soo-cart-hold-for-woocommerce' ),
				'soldout'        => __( 'This item is now sold out.', 'soo-cart-hold-for-woocommerce' ),
			),
		);

		wp_add_inline_script( 'sooch', 'window.SOOCH = ' . wp_json_encode( $config ) . ';', 'before' );
	}
}
