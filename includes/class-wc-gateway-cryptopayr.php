<?php
/**
 * CryptoPayr payment gateway.
 *
 * @package CryptoPayr\WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Crypto-checkout gateway. Two flows, selectable in the settings:
 *
 *  - Hosted (default): create a payment on CryptoPayr and redirect the buyer to
 *    the hosted checkout to pick a coin and pay.
 *  - On-site: keep the buyer on the store. They pick a coin + network at
 *    checkout and, on the order-received page, get a QR code, deposit address,
 *    the exact crypto amount and a countdown — no redirect off-site.
 *
 * Either way the order is completed only by the signed processor webhook; the
 * browser is never trusted to declare payment.
 */
class WC_Gateway_CryptoPayr extends WC_Payment_Gateway {

	/**
	 * Merchant secret API key.
	 *
	 * @var string
	 */
	public $api_key = '';

	/**
	 * CryptoPayr API base URL.
	 *
	 * @var string
	 */
	public $api_base = '';
	/** @var bool Complete underpaid orders instead of holding them. */
	public $complete_underpaid = false;

	/**
	 * Checkout flow: 'redirect' (hosted) or 'onsite' (embedded).
	 *
	 * @var string
	 */
	public $checkout_mode = 'redirect';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'cryptopayr';
		$this->method_title       = __( 'CryptoPayr', 'cryptopayr-for-woocommerce' );
		$this->method_description = __( 'Accept crypto payments (BTC, ETH, USDT, USDC and 110+ coins) through CryptoPayr. Choose a hosted checkout or keep buyers on your store with an on-site QR checkout. Orders are confirmed by a signed webhook. Works with the classic and block-based checkout and with HPOS.', 'cryptopayr-for-woocommerce' );
		$this->icon               = plugins_url( 'assets/icon.svg', CRYPTOPAYR_WC_FILE );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->enabled       = $this->get_option( 'enabled' );
		$this->title         = $this->get_option( 'title' );
		$this->description   = $this->get_option( 'description' );
		$this->api_key       = trim( $this->get_option( 'api_key' ) );
		$this->api_base      = untrailingslashit( $this->get_option( 'api_base' ) ? $this->get_option( 'api_base' ) : 'https://cryptopayr.com' );
		$this->complete_underpaid = 'yes' === $this->get_option( 'complete_underpaid', 'no' );
		$this->checkout_mode = 'onsite' === $this->get_option( 'checkout_mode' ) ? 'onsite' : 'redirect';

		// On-site mode renders its own coin picker on the classic checkout form.
		$this->has_fields = ( 'onsite' === $this->checkout_mode );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

		// Webhook endpoint: https://store/?wc-api=cryptopayr .
		add_action( 'woocommerce_api_cryptopayr', array( $this, 'handle_webhook' ) );

		if ( 'onsite' === $this->checkout_mode ) {
			// Embedded pay panel on the order-received page (only for our gateway).
			add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
			// Coin picker assets on the classic checkout form.
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_assets' ) );
		}
	}

	/**
	 * Admin settings fields.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'       => array(
				'title'   => __( 'Enable/Disable', 'cryptopayr-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable CryptoPayr', 'cryptopayr-for-woocommerce' ),
				'default' => 'no',
			),
			'title'         => array(
				'title'       => __( 'Title', 'cryptopayr-for-woocommerce' ),
				'type'        => 'text',
				'default'     => __( 'Cryptocurrency', 'cryptopayr-for-woocommerce' ),
				'desc_tip'    => true,
				'description' => __( 'Payment method title shown to customers at checkout.', 'cryptopayr-for-woocommerce' ),
			),
			'description'   => array(
				'title'   => __( 'Description', 'cryptopayr-for-woocommerce' ),
				'type'    => 'textarea',
				'default' => __( 'Pay with Bitcoin, Ethereum, USDT, USDC and more.', 'cryptopayr-for-woocommerce' ),
			),
			'checkout_mode' => array(
				'title'       => __( 'Checkout flow', 'cryptopayr-for-woocommerce' ),
				'type'        => 'select',
				'default'     => 'redirect',
				'options'     => array(
					'redirect' => __( 'Hosted checkout (redirect to CryptoPayr)', 'cryptopayr-for-woocommerce' ),
					'onsite'   => __( 'On-site checkout (pick a coin & pay on your store)', 'cryptopayr-for-woocommerce' ),
				),
				'desc_tip'    => true,
				'description' => __( 'On-site keeps buyers on your store: they choose a coin & network at checkout, then see a QR code, address, exact amount and countdown on the order-received page. Payment still confirms automatically by signed webhook.', 'cryptopayr-for-woocommerce' ),
			),
			'api_key'       => array(
				'title'       => __( 'API key', 'cryptopayr-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Your CryptoPayr secret API key (sk_live_…), from your CryptoPayr dashboard → Developers.', 'cryptopayr-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'api_base'      => array(
				'title'       => __( 'API base URL', 'cryptopayr-for-woocommerce' ),
				'type'        => 'text',
				'default'     => 'https://cryptopayr.com',
				'desc_tip'    => true,
				'description' => __( 'Leave as the default unless CryptoPayr support instructs otherwise.', 'cryptopayr-for-woocommerce' ),
			),
			'complete_underpaid' => array(
				'title'       => __( 'Underpaid orders', 'cryptopayr-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Complete orders paid short (within your CryptoPayr underpayment tolerance)', 'cryptopayr-for-woocommerce' ),
				'default'     => 'no',
				'description' => __( 'Off: a short payment puts the order on hold with the amount received in a note, so nothing ships until you decide. On: the order completes as if paid in full.', 'cryptopayr-for-woocommerce' ),
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * Classic-checkout payment fields. In on-site mode this renders the coin +
	 * network picker (populated by checkout.js from /api/v1/payment/methods); in
	 * hosted mode it shows the description only.
	 *
	 * @return void
	 */
	public function payment_fields() {
		if ( $this->description ) {
			echo wpautop( wptexturize( wp_kses_post( $this->description ) ) );
		}

		if ( 'onsite' !== $this->checkout_mode ) {
			return;
		}
		?>
		<div class="cryptopayr-fields">
			<p class="cryptopayr-fields-label"><?php esc_html_e( 'Pay with', 'cryptopayr-for-woocommerce' ); ?></p>
			<select name="cryptopayr_coin" class="cryptopayr-coin">
				<option value=""><?php esc_html_e( 'Select a cryptocurrency…', 'cryptopayr-for-woocommerce' ); ?></option>
			</select>
			<select name="cryptopayr_network" class="cryptopayr-network" hidden></select>
			<p class="cryptopayr-fields-note"><?php esc_html_e( "You'll get a QR code, address and the exact amount on the next step. You can also pick a coin there.", 'cryptopayr-for-woocommerce' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Enqueue the classic-checkout coin picker (on-site mode only).
	 *
	 * @return void
	 */
	public function enqueue_checkout_assets() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		// The order-received page loads its own panel assets in thankyou_page().
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		wp_enqueue_style(
			'cryptopayr-onsite',
			plugins_url( 'assets/onsite.css', CRYPTOPAYR_WC_FILE ),
			array(),
			CRYPTOPAYR_WC_VERSION
		);
		wp_enqueue_script(
			'cryptopayr-checkout',
			plugins_url( 'assets/checkout.js', CRYPTOPAYR_WC_FILE ),
			array( 'jquery' ),
			CRYPTOPAYR_WC_VERSION,
			true
		);
		wp_localize_script(
			'cryptopayr-checkout',
			'cryptopayrCheckout',
			array(
				'methods' => $this->get_methods(),
				'i18n'    => array(
					'choose'  => __( 'Select a cryptocurrency…', 'cryptopayr-for-woocommerce' ),
					'network' => __( 'Network', 'cryptopayr-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * The coin/network catalogue from CryptoPayr, cached for 12h. Returns an
	 * array of { ticker, name, networks:[ { network, label }, … ] } (empty on
	 * failure — the picker then degrades to the on-site panel's own picker).
	 *
	 * @return array
	 */
	public function get_methods() {
		$key    = 'cryptopayr_methods_' . md5( $this->api_base );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$coins    = array();
		$response = wp_remote_get(
			$this->api_base . '/api/v1/payment/methods',
			array( 'timeout' => 15 )
		);
		if ( ! is_wp_error( $response ) ) {
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! empty( $data['data']['coins'] ) && is_array( $data['data']['coins'] ) ) {
				$coins = $data['data']['coins'];
			}
		}

		// Cache successes for 12h; cache an empty result briefly so a transient
		// outage doesn't hammer the API on every checkout view.
		set_transient( $key, $coins, $coins ? 12 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		return $coins;
	}

	/**
	 * Create a payment on CryptoPayr for an order. Returns the response `data`
	 * array (tid, checkout_url, …) or a WP_Error.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param array    $extra Extra body fields (e.g. pay_currency/pay_network).
	 * @return array|WP_Error
	 */
	protected function create_payment( $order, $extra = array() ) {
		$payload = array_merge(
			array(
				'amount'      => (float) $order->get_total(),
				'currency'    => $order->get_currency(),
				'metadata'    => (string) $order->get_id(),
				'success_url' => $this->get_return_url( $order ),
				'cancel_url'  => $order->get_cancel_order_url_raw(),
				'webhook_url' => WC()->api_request_url( 'cryptopayr' ),
			),
			$extra
		);

		$response = wp_remote_post(
			$this->api_base . '/api/v1/payment/create',
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $this->api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $data['data']['tid'] ) ) {
			return new WP_Error( 'cryptopayr', __( 'Could not start the crypto checkout. Please try again.', 'cryptopayr-for-woocommerce' ) );
		}
		return $data['data'];
	}

	/**
	 * Create the payment and either redirect to the hosted checkout (hosted
	 * mode) or send the buyer to the on-site pay panel on the order-received
	 * page (on-site mode).
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return array( 'result' => 'failure' );
		}

		if ( '' === $this->api_key ) {
			wc_add_notice( __( 'Crypto payments are not configured yet. Please choose another method or contact the store.', 'cryptopayr-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// On-site: pin the coin the buyer picked at checkout (optional — they can
		// also pick it on the pay panel). WooCommerce has already verified the
		// checkout nonce before this runs.
		$extra = array();
		if ( 'onsite' === $this->checkout_mode ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before process_payment().
			$coin = isset( $_POST['cryptopayr_coin'] ) ? strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['cryptopayr_coin'] ) ) ) ) : '';
			$net  = isset( $_POST['cryptopayr_network'] ) ? strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['cryptopayr_network'] ) ) ) ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			if ( '' !== $coin ) {
				$extra['pay_currency'] = $coin;
				if ( '' !== $net ) {
					$extra['pay_network'] = $net;
				}
			}
		}

		$data = $this->create_payment( $order, $extra );

		if ( is_wp_error( $data ) ) {
			/* translators: %s: error message returned by the HTTP client. */
			wc_add_notice( sprintf( __( 'Payment error: %s', 'cryptopayr-for-woocommerce' ), $data->get_error_message() ), 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_status( 'pending', __( 'Awaiting CryptoPayr payment.', 'cryptopayr-for-woocommerce' ) );

		if ( 'onsite' === $this->checkout_mode ) {
			$order->update_meta_data( '_cryptopayr_tid', $data['tid'] );
			$order->update_meta_data( '_cryptopayr_mode', 'onsite' );
			if ( ! empty( $extra['pay_currency'] ) ) {
				$order->update_meta_data( '_cryptopayr_coin', $extra['pay_currency'] );
			}
			if ( ! empty( $extra['pay_network'] ) ) {
				$order->update_meta_data( '_cryptopayr_network', $extra['pay_network'] );
			}
			$order->save();

			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		// Hosted mode → redirect to the CryptoPayr checkout.
		if ( empty( $data['checkout_url'] ) ) {
			wc_add_notice( __( 'Payment error: could not start the crypto checkout. Please try again.', 'cryptopayr-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		return array(
			'result'   => 'success',
			'redirect' => esc_url_raw( $data['checkout_url'] ),
		);
	}

	/**
	 * Render the on-site pay panel on the order-received page. Loads a coin
	 * picker (if the buyer hasn't chosen one) then a QR code + address + exact
	 * amount + countdown, auto-confirming via the public status lookup.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return void
	 */
	public function thankyou_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || 'cryptopayr' !== $order->get_payment_method() ) {
			return;
		}
		if ( 'onsite' !== $order->get_meta( '_cryptopayr_mode' ) ) {
			return;
		}
		$tid = $order->get_meta( '_cryptopayr_tid' );
		if ( ! $tid ) {
			return;
		}

		if ( $order->is_paid() ) {
			echo '<div class="cryptopayr-pay cryptopayr-pay--done"><div class="cryptopayr-state-icon ok">&#10004;</div><p>' . esc_html__( 'Payment received — thank you!', 'cryptopayr-for-woocommerce' ) . '</p></div>';
			return;
		}

		wp_enqueue_style(
			'cryptopayr-onsite',
			plugins_url( 'assets/onsite.css', CRYPTOPAYR_WC_FILE ),
			array(),
			CRYPTOPAYR_WC_VERSION
		);
		wp_enqueue_script(
			'cryptopayr-qrcode',
			plugins_url( 'assets/qrcode.min.js', CRYPTOPAYR_WC_FILE ),
			array(),
			CRYPTOPAYR_WC_VERSION,
			true
		);
		wp_enqueue_script(
			'cryptopayr-onsite',
			plugins_url( 'assets/onsite.js', CRYPTOPAYR_WC_FILE ),
			array( 'cryptopayr-qrcode' ),
			CRYPTOPAYR_WC_VERSION,
			true
		);
		wp_localize_script(
			'cryptopayr-onsite',
			'cryptopayrOnsite',
			array(
				'tid'        => (string) $tid,
				'apiBase'    => $this->api_base,
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'cryptopayr_onsite' ),
				'orderId'    => $order->get_id(),
				'orderKey'   => $order->get_order_key(),
				'coin'       => (string) $order->get_meta( '_cryptopayr_coin' ),
				'network'    => (string) $order->get_meta( '_cryptopayr_network' ),
				'amountText' => html_entity_decode( wp_strip_all_tags( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ),
				'methods'    => $this->get_methods(),
				'pollMs'     => 5000,
				'i18n'       => array(
					'heading'      => __( 'Complete your crypto payment', 'cryptopayr-for-woocommerce' ),
					'choose'       => __( 'Select a cryptocurrency…', 'cryptopayr-for-woocommerce' ),
					'network'      => __( 'Network', 'cryptopayr-for-woocommerce' ),
					'continue'     => __( 'Continue', 'cryptopayr-for-woocommerce' ),
					'send'         => __( 'Send exactly this amount', 'cryptopayr-for-woocommerce' ),
					'to'           => __( 'to this address', 'cryptopayr-for-woocommerce' ),
					'copy'         => __( 'Copy', 'cryptopayr-for-woocommerce' ),
					'copied'       => __( 'Copied', 'cryptopayr-for-woocommerce' ),
					'expires'      => __( 'Expires in', 'cryptopayr-for-woocommerce' ),
					'waiting'      => __( 'Waiting for payment…', 'cryptopayr-for-woocommerce' ),
					'checking'     => __( 'Checking…', 'cryptopayr-for-woocommerce' ),
					'check'        => __( 'Check for payment', 'cryptopayr-for-woocommerce' ),
					'confirmed'    => __( 'Payment confirmed!', 'cryptopayr-for-woocommerce' ),
					'expired'      => __( 'This payment window has closed. Please contact the store.', 'cryptopayr-for-woocommerce' ),
					'different'    => __( 'Pay with a different coin', 'cryptopayr-for-woocommerce' ),
					'onlySend'     => __( 'Send only %1$s on the %2$s network.', 'cryptopayr-for-woocommerce' ),
					'partial'      => __( 'Received %1$s of %2$s %3$s. Please send the remaining %4$s %3$s to the same address.', 'cryptopayr-for-woocommerce' ),
					'error'        => __( 'Something went wrong. Please try another coin.', 'cryptopayr-for-woocommerce' ),
					'noneDetected' => __( 'No payment detected yet.', 'cryptopayr-for-woocommerce' ),
				),
			)
		);

		echo '<div id="cryptopayr-pay" class="cryptopayr-pay"><noscript>' . esc_html__( 'Please enable JavaScript to complete your crypto payment.', 'cryptopayr-for-woocommerce' ) . '</noscript></div>';
	}

	/**
	 * Signed webhook receiver.
	 *
	 * CryptoPayr posts a JSON body signed with HMAC-SHA256 using the store's API
	 * key. The HMAC authenticates the request in place of a WordPress nonce,
	 * which cannot be used for a server-to-server callback.
	 *
	 * @return void
	 */
	public function handle_webhook() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the raw request body to verify its HMAC signature.
		$raw = file_get_contents( 'php://input' );
		$sig = isset( $_SERVER['HTTP_X_CRYPTOPAYR_SIGNATURE'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_CRYPTOPAYR_SIGNATURE'] ) )
			: '';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- authenticated by the HMAC signature below, not a nonce.
		if ( '' === $sig || '' === $this->api_key || ! hash_equals( hash_hmac( 'sha256', $raw, $this->api_key ), $sig ) ) {
			status_header( 400 );
			echo esc_html__( 'bad signature', 'cryptopayr-for-woocommerce' );
			exit;
		}

		$event    = json_decode( $raw, true );
		$order_id = isset( $event['metadata'] ) ? absint( $event['metadata'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;

		if ( $order && 'COMPLETED' === strtoupper( (string) ( $event['status'] ?? '' ) ) && ! $order->is_paid() ) {
			// Only complete the order when the paid amount + currency match it.
			$amount_ok   = isset( $event['amount'] ) && abs( (float) $event['amount'] - (float) $order->get_total() ) < 0.01;
			$currency_ok = isset( $event['currency'] ) && strtoupper( (string) $event['currency'] ) === strtoupper( $order->get_currency() );
			$tid         = isset( $event['tid'] ) ? sanitize_text_field( $event['tid'] ) : '';

			// A payment CryptoPayr accepted under the merchant's underpayment
			// tolerance still arrives as COMPLETED, with `amount` = the order
			// total. `underpaid` / `amount_paid` say what really arrived.
			$underpaid = ! empty( $event['underpaid'] ) && filter_var( $event['underpaid'], FILTER_VALIDATE_BOOLEAN );
			$paid      = isset( $event['amount_paid'] ) ? (float) $event['amount_paid'] : (float) $order->get_total();

			if ( $amount_ok && $currency_ok && $underpaid && ! $this->complete_underpaid ) {
				// Hold it once; a re-sent webhook adds nothing.
				if ( $order->get_meta( '_cryptopayr_underpaid_tid' ) !== $tid ) {
					$order->update_meta_data( '_cryptopayr_underpaid_tid', $tid );
					$order->update_meta_data( '_cryptopayr_amount_paid', wc_format_decimal( $paid, 2 ) );
					$order->save();
					$order->update_status(
						'on-hold',
						/* translators: 1: amount received, 2: order total, 3: currency, 4: CryptoPayr transaction id. */
						sprintf( __( 'CryptoPayr: paid short. Received %1$s of %2$s %3$s (%4$s). Not completed: collect the rest or refund, then complete the order yourself.', 'cryptopayr-for-woocommerce' ), wc_format_decimal( $paid, 2 ), wc_format_decimal( $order->get_total(), 2 ), $order->get_currency(), $tid )
					);
				}
			} elseif ( $amount_ok && $currency_ok ) {
				$order->payment_complete( $tid );
				if ( $underpaid ) {
					$order->update_meta_data( '_cryptopayr_amount_paid', wc_format_decimal( $paid, 2 ) );
					$order->save();
					/* translators: 1: amount received, 2: order total, 3: currency, 4: CryptoPayr transaction id. */
					$order->add_order_note( sprintf( __( 'CryptoPayr payment confirmed, paid short: received %1$s of %2$s %3$s (%4$s).', 'cryptopayr-for-woocommerce' ), wc_format_decimal( $paid, 2 ), wc_format_decimal( $order->get_total(), 2 ), $order->get_currency(), $tid ) );
				} else {
					/* translators: %s: CryptoPayr transaction id. */
					$order->add_order_note( sprintf( __( 'CryptoPayr payment confirmed (%s).', 'cryptopayr-for-woocommerce' ), $tid ) );
				}
			} else {
				$order->add_order_note( __( 'CryptoPayr webhook ignored: amount/currency mismatch.', 'cryptopayr-for-woocommerce' ) );
			}
		}

		status_header( 200 );
		echo esc_html__( 'OK', 'cryptopayr-for-woocommerce' );
		exit;
	}
}
