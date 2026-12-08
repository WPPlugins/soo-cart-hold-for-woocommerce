<?php
/**
 * Admin: settings, live holds, results, release button, per-product override.
 *
 * @package SOOCH
 */

defined( 'ABSPATH' ) || exit;

class SOOCH_Admin {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_filter( 'option_page_capability_sooch', array( __CLASS__, 'capability' ) );
		add_action( 'admin_post_sooch_release_all', array( __CLASS__, 'release_all' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
		add_action( 'woocommerce_product_options_stock_fields', array( __CLASS__, 'product_field' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product_field' ) );
	}

	/**
	 * Capability required to save settings (matches the submenu so Shop Managers can save).
	 *
	 * @return string
	 */
	public static function capability() {
		return 'manage_woocommerce';
	}

	/**
	 * Suggested text for the privacy policy page.
	 */
	public static function privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . __( 'When a shopper adds a low-stock item to the cart, SOO Cart Hold holds the units for a short time. It stores a pseudonymous shopper id (a hash), the units held, and the times, in the store database. A shopper who finds an item held gets a WooCommerce session cookie, so the page can tell them when the item is free. No email is sent. Rows are deleted after 90 days.', 'soo-cart-hold-for-woocommerce' ) . '</p>';
		if ( SOOCH_Connector::enabled() ) {
			$text .= '<p>' . __( 'This shop is connected to SOO Cloud, a service run by Vietmoonlight Co., Ltd (PrestaSOO, Vietnam), with its server in Singapore. When a shopper holds an item or finds an item held, the shop sends SOO Cloud a pseudonymous shopper id (a one-way hash that stays the same for the same shopper in this shop), the product, the number of units, the times, the stock level and, when the hold became an order, the value of the held items. The shop does not send names, email addresses, postal addresses, phone numbers or payment data. SOO Cloud keeps this data for at most 90 days and deletes it when the shop disconnects. More information: https://cloud.prestasoo.com/privacy', 'soo-cart-hold-for-woocommerce' ) . '</p>';
			if ( SOOCH_Connector::browser_polling() ) {
				$text .= '<p>' . __( 'When a shopper waits for a held item, the browser of the shopper asks SOO Cloud whether the item is free. The request has the shop id and the product id, and no cookie. SOO Cloud and its network provider (Cloudflare) receive the IP address of the shopper, as any website does. SOO Cloud does not store it.', 'soo-cart-hold-for-woocommerce' ) . '</p>';
				if ( SOOCH_Connector::queue_enabled( false ) ) {
					$text .= '<p>' . __( 'This shop uses a fair queue: when an item that shoppers wait for becomes free, the first shopper in line has a short turn to add it. For this, the browser of a waiting shopper also sends SOO Cloud the pseudonymous shopper id and a signature, to get its place in line, and the shop asks SOO Cloud whose turn it is before it takes a hold. SOO Cloud keeps the turns for 30 days.', 'soo-cart-hold-for-woocommerce' ) . '</p>';
				}
			}
		}
		wp_add_privacy_policy_content( 'SOO Cart Hold', wp_kses_post( $text ) );
	}

	/**
	 * Add the page under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', 'SOO Cart Hold', 'Cart Hold', 'manage_woocommerce', 'sooch', array( __CLASS__, 'render' ) );
	}

	/**
	 * Register the options.
	 */
	public static function register() {
		register_setting( 'sooch', 'sooch_enabled', array( 'sanitize_callback' => array( __CLASS__, 'yes_no' ), 'default' => 'yes' ) );
		register_setting( 'sooch', 'sooch_ttl_minutes', array( 'sanitize_callback' => array( __CLASS__, 'clamp_ttl' ), 'default' => 15 ) );
		register_setting( 'sooch', 'sooch_mode', array( 'sanitize_callback' => array( __CLASS__, 'mode' ), 'default' => SOOCH_Settings::MODE_LOW ) );
		register_setting( 'sooch', 'sooch_threshold', array( 'sanitize_callback' => array( __CLASS__, 'at_least_one' ), 'default' => 5 ) );
		register_setting( 'sooch', 'sooch_max_per_shopper', array( 'sanitize_callback' => 'absint', 'default' => 2 ) );
		register_setting( 'sooch', 'sooch_use_poll_file', array( 'sanitize_callback' => array( __CLASS__, 'yes_no' ), 'default' => 'no' ) );
	}

	/**
	 * Sanitize a yes/no value.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function yes_no( $value ) {
		return 'yes' === $value ? 'yes' : 'no';
	}

	/**
	 * Hold time between 1 and 120 minutes.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	public static function clamp_ttl( $value ) {
		return max( 1, min( 120, absint( $value ) ) );
	}

	/**
	 * At least one.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	public static function at_least_one( $value ) {
		return max( 1, absint( $value ) );
	}

	/**
	 * Sanitize the mode.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function mode( $value ) {
		return in_array( $value, array( SOOCH_Settings::MODE_LOW, SOOCH_Settings::MODE_ALL, SOOCH_Settings::MODE_MARKED ), true ) ? $value : SOOCH_Settings::MODE_LOW;
	}

	/**
	 * End every active hold.
	 */
	public static function release_all() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'soo-cart-hold-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'sooch_release_all', 'sooch_nonce' );
		$count = SOOCH_Holds::release_all();
		wp_safe_redirect( add_query_arg( array( 'page' => 'sooch', 'released' => $count ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Per-product choice, in the Inventory tab.
	 */
	public static function product_field() {
		woocommerce_wp_select(
			array(
				'id'          => '_sooch_hold',
				'label'       => __( 'Cart hold', 'soo-cart-hold-for-woocommerce' ),
				'description' => __( 'SOO Cart Hold: follow the store setting, always hold this item, or never hold it.', 'soo-cart-hold-for-woocommerce' ),
				'desc_tip'    => true,
				'options'     => array(
					''    => __( 'Follow the store setting', 'soo-cart-hold-for-woocommerce' ),
					'yes' => __( 'Always hold', 'soo-cart-hold-for-woocommerce' ),
					'no'  => __( 'Never hold', 'soo-cart-hold-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Save the per-product choice.
	 *
	 * @param int $post_id Product id.
	 */
	public static function save_product_field( $post_id ) {
		if ( ! current_user_can( 'edit_product', $post_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks the nonce before this action.
		$value = isset( $_POST['_sooch_hold'] ) ? sanitize_text_field( wp_unslash( $_POST['_sooch_hold'] ) ) : '';
		$value = in_array( $value, array( 'yes', 'no' ), true ) ? $value : '';
		$product = wc_get_product( $post_id );
		if ( $product ) {
			$product->update_meta_data( '_sooch_hold', $value );
			$product->save_meta_data();
		}
	}

	/**
	 * Numbers for the results box (kept in this shop's database).
	 *
	 * @param int $days Window in days.
	 * @return array
	 */
	public static function report( $days = 30 ) {
		global $wpdb;
		$since = time() - $days * DAY_IN_SECONDS;
		$h     = SOOCH_Db::holds();

		$sum = function ( $where ) use ( $wpdb, $h, $since ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) c, COALESCE(SUM(qty),0) u, COALESCE(SUM(value),0) v FROM {$h} WHERE created >= %d AND {$where}", $since ), ARRAY_A );
			return array(
				'count' => (int) $row['c'],
				'units' => (int) $row['u'],
				'value' => (float) $row['v'],
			);
		};

		return array(
			'holds'   => $sum( '1=1' ),
			'sales'   => $sum( "status = 'converted'" ),
			'expired' => $sum( "(status = 'expired' OR (status = 'active' AND expires <= " . time() . '))' ),
		);
	}

	/**
	 * The box about SOO Cloud: connect, status, the numbers it measures, disconnect.
	 */
	private static function cloud_box() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$note = isset( $_GET['cloud'] ) ? sanitize_key( wp_unslash( $_GET['cloud'] ) ) : '';
		$messages = array(
			'connected'          => array( 'success', __( 'Connected to SOO Cloud.', 'soo-cart-hold-for-woocommerce' ) ),
			'consent'            => array( 'error', __( 'Tick the box to agree before you connect.', 'soo-cart-hold-for-woocommerce' ) ),
			'error'              => array( 'error', __( 'SOO Cloud did not accept the connection. Try again later.', 'soo-cart-hold-for-woocommerce' ) ),
			'disconnected'       => array( 'success', __( 'Disconnected. SOO Cloud deleted the data of this shop.', 'soo-cart-hold-for-woocommerce' ) ),
			'disconnected_sub'   => array( 'warning', __( 'Disconnected and deleted your shop data at SOO Cloud. Note: your Pro subscription in Paddle is still active — cancel it using the link in your Paddle receipt email or write to addons@prestasoo.com.', 'soo-cart-hold-for-woocommerce' ) ),
			'disconnected_local' => array( 'warning', __( 'Disconnected here, but SOO Cloud could not confirm the deletion. Ask addons@prestasoo.com to delete the data.', 'soo-cart-hold-for-woocommerce' ) ),
			'browser_on'         => array( 'success', __( 'Waiting shoppers now ask SOO Cloud directly. Tell your shoppers in your privacy policy (suggested text: Settings > Privacy).', 'soo-cart-hold-for-woocommerce' ) ),
			'browser_off'        => array( 'success', __( 'Waiting shoppers ask your shop again.', 'soo-cart-hold-for-woocommerce' ) ),
			'queue_on'           => array( 'success', __( 'The fair queue is on.', 'soo-cart-hold-for-woocommerce' ) ),
			'queue_off'          => array( 'success', __( 'The fair queue is off.', 'soo-cart-hold-for-woocommerce' ) ),
			'queue_needs_browser' => array( 'error', __( 'The fair queue needs the choice "Let the browsers of waiting shoppers ask SOO Cloud directly". Turn that on first.', 'soo-cart-hold-for-woocommerce' ) ),
			'queue_not_in_plan'  => array( 'error', __( 'Your plan does not include the fair queue.', 'soo-cart-hold-for-woocommerce' ) ),
			'trial_started'      => array( 'success', __( 'Your free 14-day trial of the Pro plan has started.', 'soo-cart-hold-for-woocommerce' ) ),
			'trial_used'         => array( 'error', __( 'This shop address already had its free trial.', 'soo-cart-hold-for-woocommerce' ) ),
			'trial_error'        => array( 'error', __( 'SOO Cloud could not start the trial. Try again later.', 'soo-cart-hold-for-woocommerce' ) ),
		);
		?>
		<h2><?php esc_html_e( 'SOO Cloud (optional)', 'soo-cart-hold-for-woocommerce' ); ?></h2>
		<?php if ( isset( $messages[ $note ] ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( $messages[ $note ][0] ); ?> is-dismissible"><p><?php echo esc_html( $messages[ $note ][1] ); ?></p></div>
		<?php endif; ?>

		<?php if ( ! SOOCH_Connector::enabled() ) : ?>
			<p style="max-width:760px"><?php esc_html_e( 'Holding stock works on its own, without SOO Cloud. Connect to also get the numbers that show how many sales your holds protected and how many Second Chance recovered. After you connect, you can also let waiting shoppers ask SOO Cloud instead of your shop. That choice is off until you turn it on.', 'soo-cart-hold-for-woocommerce' ); ?></p>
			<p style="max-width:760px"><strong><?php esc_html_e( 'What is sent when you connect:', 'soo-cart-hold-for-woocommerce' ); ?></strong> <?php esc_html_e( 'your site address and, from your shop server, events with a pseudonymous shopper id, product ids, units, times, stock levels, and the value of the held items when a hold became an order. The shopper id is a one-way hash made in your shop. It stays the same for the same shopper, so treat it as personal data. These events show which items are held. Never a name, email address, postal address, phone number or payment data. You can disconnect at any time, and SOO Cloud then deletes the data of your shop.', 'soo-cart-hold-for-woocommerce' ); ?></p>
			<p style="max-width:760px">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: link to the terms of use, 2: link to the privacy policy */
						esc_html__( 'Read the %1$s and the %2$s of SOO Cloud before you connect. Your connection does not replace information to your shoppers: tell them about SOO Cloud in your own privacy policy.', 'soo-cart-hold-for-woocommerce' ),
						'<a href="https://cloud.prestasoo.com/terms" target="_blank" rel="noopener">' . esc_html__( 'terms of use', 'soo-cart-hold-for-woocommerce' ) . '</a>',
						'<a href="https://cloud.prestasoo.com/privacy" target="_blank" rel="noopener">' . esc_html__( 'privacy policy', 'soo-cart-hold-for-woocommerce' ) . '</a>'
					),
					array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sooch_cloud_connect" />
				<?php wp_nonce_field( 'sooch_cloud_connect', 'sooch_nonce' ); ?>
				<p><label><input type="checkbox" name="sooch_consent" value="1" /> <?php esc_html_e( 'I agree to send this data to SOO Cloud (operated by Vietmoonlight Co., Ltd), and I have read the terms of use and the privacy policy.', 'soo-cart-hold-for-woocommerce' ); ?></label></p>
				<?php submit_button( __( 'Connect to SOO Cloud', 'soo-cart-hold-for-woocommerce' ), 'secondary', 'sooch_cloud_connect_button', false ); ?>
			</form>
		<?php else : ?>
			<?php
			$last    = (array) get_option( 'sooch_cloud_last', array() );
			$pending = SOOCH_Connector::pending();
			$report  = SOOCH_Connector::report( 30 );
			?>
			<table class="widefat striped" style="max-width:760px"><tbody>
				<tr><td><?php esc_html_e( 'Status', 'soo-cart-hold-for-woocommerce' ); ?></td><td>
					<?php
					if ( empty( $last ) ) {
						esc_html_e( 'Connected. Nothing sent yet.', 'soo-cart-hold-for-woocommerce' );
					} elseif ( ! empty( $last['ok'] ) ) {
						/* translators: %s: time since the last send */
						echo esc_html( sprintf( __( 'Connected. Last sent %s ago.', 'soo-cart-hold-for-woocommerce' ), human_time_diff( (int) $last['time'] ) ) );
					} else {
						/* translators: 1: time since the failed send, 2: the error */
						echo esc_html( sprintf( __( 'Could not send %1$s ago (%2$s). Events wait and are sent later; checkout is not affected.', 'soo-cart-hold-for-woocommerce' ), human_time_diff( (int) $last['time'] ), isset( $last['error'] ) ? $last['error'] : '' ) );
					}
					?>
				</td></tr>
				<tr><td><?php esc_html_e( 'Events waiting to be sent', 'soo-cart-hold-for-woocommerce' ); ?></td><td><?php echo esc_html( $pending ); ?></td></tr>
				<?php $plan_row = SOOCH_Connector::plan(); ?>
				<?php if ( is_array( $plan_row ) && ! empty( $plan_row['plan'] ) ) : ?>
					<tr><td><?php esc_html_e( 'Plan', 'soo-cart-hold-for-woocommerce' ); ?></td><td>
						<?php
						echo esc_html( 'pro' === $plan_row['plan'] ? 'Pro' : 'Free' );
						if ( 'pro' === $plan_row['plan'] && ! empty( $plan_row['until'] ) ) {
							/* translators: %s: date the paid period or the trial ends */
							echo esc_html( ' ' . sprintf( __( '(until %s)', 'soo-cart-hold-for-woocommerce' ), wp_date( get_option( 'date_format' ), (int) $plan_row['until'] ) ) );
						}
						?>
					</td></tr>
				<?php endif; ?>
				<?php if ( ! is_wp_error( $report ) ) : ?>
					<?php
					$prot_cnt = isset( $report['protected']['count'] ) ? (int) $report['protected']['count'] : 0;
					$prot_val = isset( $report['protected']['value'] ) ? (float) $report['protected']['value'] : 0.0;
					$sc_cnt   = isset( $report['second_chance_sales']['count'] ) ? (int) $report['second_chance_sales']['count'] : 0;
					$sc_val   = isset( $report['second_chance_sales']['value'] ) ? (float) $report['second_chance_sales']['value'] : 0.0;
					?>
					<tr><td><strong><?php esc_html_e( 'Sales while another shopper was waiting', 'soo-cart-hold-for-woocommerce' ); ?></strong></td><td><strong><?php echo esc_html( $prot_cnt ); ?></strong> &middot; <?php echo wp_kses_post( wc_price( $prot_val ) ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Shoppers who found an item held', 'soo-cart-hold-for-woocommerce' ); ?></td><td><?php echo esc_html( isset( $report['waiters'] ) ? (int) $report['waiters'] : 0 ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Told "it is free now"', 'soo-cart-hold-for-woocommerce' ); ?></td><td><?php echo esc_html( isset( $report['alerted'] ) ? (int) $report['alerted'] : 0 ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Came back and took the item', 'soo-cart-hold-for-woocommerce' ); ?></td><td><?php echo esc_html( isset( $report['recovered'] ) ? (int) $report['recovered'] : 0 ); ?></td></tr>
					<tr><td><strong><?php esc_html_e( 'Second Chance sales (orders)', 'soo-cart-hold-for-woocommerce' ); ?></strong></td><td><strong><?php echo esc_html( $sc_cnt ); ?></strong> &middot; <?php echo wp_kses_post( wc_price( $sc_val ) ); ?></td></tr>
					<?php if ( isset( $report['turns_passed'] ) && (int) $report['turns_passed'] > 0 ) : ?>
						<tr><td><?php esc_html_e( 'Fair queue turns passed without adding', 'soo-cart-hold-for-woocommerce' ); ?></td><td><?php echo esc_html( (int) $report['turns_passed'] ); ?></td></tr>
					<?php endif; ?>
				<?php else : ?>
					<tr><td><?php esc_html_e( 'Numbers', 'soo-cart-hold-for-woocommerce' ); ?></td><td><?php esc_html_e( 'SOO Cloud did not answer. Try again in a moment.', 'soo-cart-hold-for-woocommerce' ); ?></td></tr>
				<?php endif; ?>
			</tbody></table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px;max-width:760px">
				<input type="hidden" name="action" value="sooch_cloud_browser" />
				<?php wp_nonce_field( 'sooch_cloud_browser', 'sooch_nonce' ); ?>
				<p><label><input type="checkbox" name="sooch_browser" value="1" <?php checked( SOOCH_Connector::browser_polling() ); ?> /> <strong><?php esc_html_e( 'Let the browsers of waiting shoppers ask SOO Cloud directly (lightens your server)', 'soo-cart-hold-for-woocommerce' ); ?></strong></label></p>
				<p class="description"><?php esc_html_e( 'When this is on, the browser of a shopper who waits for an item sends the shop id and the product id to SOO Cloud. SOO Cloud and its network provider (Cloudflare) receive the IP address of the shopper, as any website does. SOO Cloud does not store it. No cookie is used. Your shoppers must be told: the suggested text is under Settings > Privacy. When this is off, waiting shoppers ask your own shop.', 'soo-cart-hold-for-woocommerce' ); ?></p>
				<?php submit_button( __( 'Save this choice', 'soo-cart-hold-for-woocommerce' ), 'secondary', 'sooch_cloud_browser_button', false ); ?>
			</form>
			<?php
			// Fair queue (Pro plan). Shown only when SOO Cloud has released the feature.
			$plan_data = SOOCH_Connector::plan();
			$fq        = ( is_array( $plan_data ) && isset( $plan_data['features']['fair_queue'] ) ) ? $plan_data['features']['fair_queue'] : null;
			if ( $fq && ! empty( $fq['released'] ) ) :
				?>
				<h3 style="margin-top:24px"><?php esc_html_e( 'Fair queue (Pro plan)', 'soo-cart-hold-for-woocommerce' ); ?></h3>
				<?php if ( ! empty( $fq['available'] ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:760px">
						<input type="hidden" name="action" value="sooch_cloud_queue" />
						<?php wp_nonce_field( 'sooch_cloud_queue', 'sooch_nonce' ); ?>
						<?php if ( 'yes' === get_option( 'sooch_queue', 'no' ) && ! SOOCH_Connector::browser_polling() ) : ?>
							<p style="color:#b32d2e"><strong><?php esc_html_e( 'The fair queue is paused: the choice "Let the browsers of waiting shoppers ask SOO Cloud directly" is off.', 'soo-cart-hold-for-woocommerce' ); ?></strong></p>
						<?php endif; ?>
						<p><label><input type="checkbox" name="sooch_queue" value="1" <?php checked( 'yes', get_option( 'sooch_queue', 'no' ) ); ?> /> <strong><?php esc_html_e( 'Use the fair queue for items that shoppers wait for', 'soo-cart-hold-for-woocommerce' ); ?></strong></label></p>
						<p class="description"><?php esc_html_e( 'When an item that shoppers wait for becomes free, the first shopper in line has a short turn to add it before the others can. Shoppers see their place in line. This needs the choice above (browsers of waiting shoppers ask SOO Cloud directly). If SOO Cloud does not answer in time, shoppers are let through and nothing is blocked. Stock and holds stay in your shop: the fair queue can never cause overselling.', 'soo-cart-hold-for-woocommerce' ); ?></p>
						<p><label><?php esc_html_e( 'Length of a turn, in seconds (15 to 300):', 'soo-cart-hold-for-woocommerce' ); ?> <input type="number" name="sooch_queue_window" min="15" max="300" step="1" value="<?php echo esc_attr( SOOCH_Connector::queue_window() ); ?>" style="width:80px" /></label></p>
						<?php submit_button( __( 'Save the fair queue choices', 'soo-cart-hold-for-woocommerce' ), 'secondary', 'sooch_cloud_queue_button', false ); ?>
					</form>
				<?php else : ?>
					<p style="max-width:760px"><?php esc_html_e( 'The fair queue is a feature of the Pro plan. Your plan does not include it.', 'soo-cart-hold-for-woocommerce' ); ?></p>
					<?php if ( ! empty( $plan_data['trial_available'] ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:760px">
							<input type="hidden" name="action" value="sooch_cloud_trial" />
							<?php wp_nonce_field( 'sooch_cloud_trial', 'sooch_nonce' ); ?>
							<p class="description"><?php esc_html_e( 'You can try the Pro plan free for 14 days. No card is needed. Each shop address can have one trial.', 'soo-cart-hold-for-woocommerce' ); ?></p>
							<?php submit_button( __( 'Start the free 14-day trial', 'soo-cart-hold-for-woocommerce' ), 'primary', 'sooch_cloud_trial_button', false ); ?>
						</form>
					<?php endif; ?>
					<?php if ( ! empty( $plan_data['upgrade_url'] ) ) : ?>
						<p style="max-width:760px"><a class="button" href="<?php echo esc_url( $plan_data['upgrade_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Upgrade to Pro', 'soo-cart-hold-for-woocommerce' ); ?></a></p>
					<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px;max-width:760px">
				<input type="hidden" name="action" value="sooch_cloud_disconnect" />
				<?php wp_nonce_field( 'sooch_cloud_disconnect', 'sooch_nonce' ); ?>
				<?php submit_button( __( 'Disconnect and delete my data at SOO Cloud', 'soo-cart-hold-for-woocommerce' ), 'secondary', 'sooch_cloud_disconnect_button', false ); ?>
				<p class="description"><?php esc_html_e( 'Disconnecting deletes your shop data at SOO Cloud, but does not cancel an active Pro subscription in Paddle. Cancel paid plans via your Paddle receipt email.', 'soo-cart-hold-for-woocommerce' ); ?></p>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * Draw the page.
	 */
	public static function render() {
		global $wpdb;
		$report = self::report( 30 );
		$table  = SOOCH_Db::holds();
		$live   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'active' AND expires > %d ORDER BY expires ASC LIMIT 50", time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<div class="wrap">
			<h1>SOO Cart Hold</h1>

			<?php if ( 'no' === get_option( 'sooch_has_lock', '' ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Your database did not return a MySQL GET_LOCK during activation. Cart holds may not be atomic under simultaneous add-to-cart traffic on this database.', 'soo-cart-hold-for-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET['released'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( /* translators: %d: number of holds */ _n( '%d hold ended.', '%d holds ended.', absint( $_GET['released'] ), 'soo-cart-hold-for-woocommerce' ), absint( $_GET['released'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Results, last 30 days', 'soo-cart-hold-for-woocommerce' ); ?></h2>
			<table class="widefat striped" style="max-width:760px">
				<tbody>
					<tr><td><?php esc_html_e( 'Holds taken', 'soo-cart-hold-for-woocommerce' ); ?></td><td><?php echo esc_html( $report['holds']['count'] ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Holds that became orders', 'soo-cart-hold-for-woocommerce' ); ?></td><td><?php echo esc_html( $report['sales']['count'] ); ?> (<?php echo esc_html( $report['sales']['units'] ); ?> <?php esc_html_e( 'units', 'soo-cart-hold-for-woocommerce' ); ?>) &middot; <?php echo wp_kses_post( wc_price( $report['sales']['value'] ) ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Holds that ended without an order', 'soo-cart-hold-for-woocommerce' ); ?></td><td><?php echo esc_html( $report['expired']['count'] ); ?></td></tr>
				</tbody>
			</table>

			<?php self::cloud_box(); ?>

			<h2><?php esc_html_e( 'Settings', 'soo-cart-hold-for-woocommerce' ); ?></h2>
			<form method="post" action="options.php">
				<?php settings_fields( 'sooch' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Holds', 'soo-cart-hold-for-woocommerce' ); ?></th>
						<td><label><input type="checkbox" name="sooch_enabled" value="yes" <?php checked( 'yes', get_option( 'sooch_enabled', 'yes' ) ); ?> /> <?php esc_html_e( 'Hold items when they go in the cart', 'soo-cart-hold-for-woocommerce' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="sooch_ttl_minutes"><?php esc_html_e( 'Hold time (minutes)', 'soo-cart-hold-for-woocommerce' ); ?></label></th>
						<td><input type="number" min="1" max="120" id="sooch_ttl_minutes" name="sooch_ttl_minutes" value="<?php echo esc_attr( SOOCH_Settings::ttl() / 60 ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Which items', 'soo-cart-hold-for-woocommerce' ); ?></th>
						<td>
							<select name="sooch_mode">
								<option value="low" <?php selected( SOOCH_Settings::mode(), 'low' ); ?>><?php esc_html_e( 'Items with low stock', 'soo-cart-hold-for-woocommerce' ); ?></option>
								<option value="all" <?php selected( SOOCH_Settings::mode(), 'all' ); ?>><?php esc_html_e( 'All items that manage stock', 'soo-cart-hold-for-woocommerce' ); ?></option>
								<option value="marked" <?php selected( SOOCH_Settings::mode(), 'marked' ); ?>><?php esc_html_e( 'Only items I mark (product, Inventory tab)', 'soo-cart-hold-for-woocommerce' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sooch_threshold"><?php esc_html_e( 'Low stock means', 'soo-cart-hold-for-woocommerce' ); ?></label></th>
						<td><input type="number" min="1" id="sooch_threshold" name="sooch_threshold" value="<?php echo esc_attr( SOOCH_Settings::threshold() ); ?>" /> <?php esc_html_e( 'units or fewer', 'soo-cart-hold-for-woocommerce' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="sooch_max_per_shopper"><?php esc_html_e( 'Most units one shopper can hold', 'soo-cart-hold-for-woocommerce' ); ?></label></th>
						<td><input type="number" min="0" id="sooch_max_per_shopper" name="sooch_max_per_shopper" value="<?php echo esc_attr( SOOCH_Settings::max_per_shopper() ); ?>" /> <?php esc_html_e( '0 means no limit. Use a limit for drops, so one shopper cannot hold everything.', 'soo-cart-hold-for-woocommerce' ); ?></td>
					</tr>
					<?php if ( is_file( SOOCH_DIR . 'poll.php' ) ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Advanced', 'soo-cart-hold-for-woocommerce' ); ?></th>
						<td><label><input type="checkbox" name="sooch_use_poll_file" value="yes" <?php checked( 'yes', get_option( 'sooch_use_poll_file', 'no' ) ); ?> /> <?php esc_html_e( 'Use the fastest status file (poll.php). It answers waiting shoppers without loading any plugin. Turn it on only if your site keeps the standard folder layout.', 'soo-cart-hold-for-woocommerce' ); ?></label></td>
					</tr>
					<?php endif; ?>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Holds right now', 'soo-cart-hold-for-woocommerce' ); ?></h2>
			<?php if ( empty( $live ) ) : ?>
				<p><?php esc_html_e( 'No active holds.', 'soo-cart-hold-for-woocommerce' ); ?></p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:760px">
					<thead><tr><th><?php esc_html_e( 'Item', 'soo-cart-hold-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Units', 'soo-cart-hold-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Ends in', 'soo-cart-hold-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Shopper', 'soo-cart-hold-for-woocommerce' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $live as $row ) : ?>
						<tr>
							<td><?php echo esc_html( get_the_title( (int) $row->stock_id ) ); ?></td>
							<td><?php echo esc_html( (int) $row->qty ); ?></td>
							<td><?php echo esc_html( SOOCH_Holds::fmt( (int) $row->expires - time() ) ); ?></td>
							<td><code><?php echo esc_html( substr( $row->holder, 0, 8 ) ); ?></code></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px">
				<input type="hidden" name="action" value="sooch_release_all" />
				<?php wp_nonce_field( 'sooch_release_all', 'sooch_nonce' ); ?>
				<?php submit_button( __( 'Release all holds now', 'soo-cart-hold-for-woocommerce' ), 'secondary', 'sooch_release_all_button', false ); ?>
			</form>
		</div>
		<?php
	}
}
