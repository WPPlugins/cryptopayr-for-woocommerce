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

		// Links the transaction id on the order screen to the payment.
		$this->view_transaction_url = $this->api_base . '/portal/transaction/%s';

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
	 * Without an API key no payment can be started, so the method isn't offered.
	 *
	 * @return bool
	 */
	public function is_available() {
		return '' !== $this->api_key && parent::is_available();
	}

	/**
	 * Tells WooCommerce's payments list that the API key is still missing.
	 *
	 * @return bool
	 */
	public function needs_setup() {
		return '' === $this->api_key;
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
	 * The coin/network catalogue from CryptoPayr, cached for 1h. Returns an
	 * array of { ticker, name, networks:[ { network, label }, … ] } (empty on
	 * failure — the picker then degrades to the on-site panel's own picker).
	 *
	 * @return array
	 */
	public function get_methods() {
		$key    = 'cryptopayr_methods_' . md5( $this->api_base . '|' . $this->api_key );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$coins    = array();
		$response = wp_remote_get(
			$this->api_base . '/api/v1/payment/methods',
			array(
				'timeout'    => 10,
				'user-agent' => self::user_agent(),
				// With the key the list is the store's own "Coins at checkout".
				'headers'    => '' !== $this->api_key ? array( 'Authorization' => 'Bearer ' . $this->api_key ) : array(),
			)
		);
		if ( ! is_wp_error( $response ) ) {
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! empty( $data['data']['coins'] ) && is_array( $data['data']['coins'] ) ) {
				$coins = $data['data']['coins'];
			}
		}

		// Cache successes for 1h; cache an empty result briefly so a transient
		// outage doesn't hammer the API on every checkout view.
		set_transient( $key, $coins, $coins ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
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

		// The same order, amount and coin inside one ~50 minute window get the
		// same payment, so a double click never opens two. A payment lasts an
		// hour, so a buyer who comes back later gets a fresh one.
		$idem = 'woo-' . $order->get_id() . '-' . md5(
			implode(
				'|',
				array(
					$payload['webhook_url'],
					$order->get_order_key(),
					$order->get_total(),
					$order->get_currency(),
					isset( $extra['pay_currency'] ) ? $extra['pay_currency'] : '',
					isset( $extra['pay_network'] ) ? $extra['pay_network'] : '',
				)
			)
		) . '-' . (int) floor( time() / 3000 );

		$args = array(
			'timeout'    => 30,
			'user-agent' => self::user_agent(),
			'headers'    => array(
				'Authorization'   => 'Bearer ' . $this->api_key,
				'Content-Type'    => 'application/json',
				'Idempotency-Key' => $idem,
			),
			'body'       => wp_json_encode( $payload ),
		);

		$response = wp_remote_post( $this->api_base . '/api/v1/payment/create', $args );
		if ( 409 === (int) wp_remote_retrieve_response_code( $response ) ) {
			// The first click is still being handled: ask for its result.
			sleep( 1 );
			$response = wp_remote_post( $this->api_base . '/api/v1/payment/create', $args );
		}

		$error = new WP_Error( 'cryptopayr', __( 'Could not start the crypto checkout. Please try again.', 'cryptopayr-for-woocommerce' ) );
		if ( is_wp_error( $response ) ) {
			self::log( 'payment/create failed for order ' . $order->get_id() . ': ' . $response->get_error_message() );
			return $error;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $data['data']['tid'] ) ) {
			self::log( 'payment/create failed for order ' . $order->get_id() . ': HTTP ' . wp_remote_retrieve_response_code( $response ) . ' ' . ( isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : '' ) );
			return $error;
		}
		return $data['data'];
	}

	/**
	 * The payment as CryptoPayr has it (GET /api/v1/payment/lookup).
	 *
	 * @param string $tid CryptoPayr payment id.
	 * @return array|null The payment, an empty array when unknown, null when there was no answer.
	 */
	public function lookup_payment( $tid ) {
		$response = wp_remote_get(
			$this->api_base . '/api/v1/payment/lookup?tid=' . rawurlencode( $tid ),
			array(
				'timeout'    => 10,
				'user-agent' => self::user_agent(),
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $code ) {
			return array();
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return 200 === $code && isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : null;
	}

	/**
	 * User-Agent sent with every API call.
	 *
	 * @return string
	 */
	public static function user_agent() {
		return 'CryptoPayr-WooCommerce/' . CRYPTOPAYR_WC_VERSION;
	}

	/**
	 * Write to WooCommerce → Status → Logs (source "cryptopayr").
	 *
	 * @param string $message Message; never contains the API key.
	 * @return void
	 */
	protected static function log( $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'cryptopayr' ) );
		}
	}

	/**
	 * A payment id as a link to the payment in the merchant's dashboard, for
	 * order notes.
	 *
	 * @param string $tid CryptoPayr payment id.
	 * @return string
	 */
	protected function payment_link( $tid ) {
		return '<a href="' . esc_url( $this->api_base . '/portal/transaction/' . $tid ) . '" target="_blank">' . esc_html( $tid ) . '</a>';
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

		// Hosted mode needs somewhere to send the buyer.
		if ( 'onsite' !== $this->checkout_mode && empty( $data['checkout_url'] ) ) {
			wc_add_notice( __( 'Payment error: could not start the crypto checkout. Please try again.', 'cryptopayr-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$tid    = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $data['tid'] );
		$is_new = (string) $order->get_meta( '_cryptopayr_tid' ) !== $tid;
		$order->update_meta_data( '_cryptopayr_tid', $tid );
		$order->update_meta_data( '_cryptopayr_mode', $this->checkout_mode );
		$order->update_status( 'pending', __( 'Awaiting CryptoPayr payment.', 'cryptopayr-for-woocommerce' ) );
		if ( $is_new ) {
			/* translators: %s: CryptoPayr payment id. */
			$order->add_order_note( sprintf( __( 'CryptoPayr payment created: %s', 'cryptopayr-for-woocommerce' ), $this->payment_link( $tid ) ) );
		}

		if ( 'onsite' === $this->checkout_mode ) {
			// Also clears the coin of an earlier attempt when none was picked now.
			$order->update_meta_data( '_cryptopayr_coin', isset( $extra['pay_currency'] ) ? $extra['pay_currency'] : '' );
			$order->update_meta_data( '_cryptopayr_network', isset( $extra['pay_network'] ) ? $extra['pay_network'] : '' );
			$order->save();

			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		// Hosted mode → redirect to the CryptoPayr checkout.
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

		// Paid short and held: the payment is closed, so there is nothing to pay here.
		if ( $tid === $order->get_meta( '_cryptopayr_underpaid_tid' ) ) {
			echo '<div class="cryptopayr-pay"><p>' . esc_html__( 'Your payment arrived, but it was less than the order total. The store will contact you about the rest.', 'cryptopayr-for-woocommerce' ) . '</p></div>';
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
				// Where an unpaid order can start a new payment once this one closed.
				'retryUrl'   => $order->needs_payment() ? $order->get_checkout_payment_url() : '',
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
					'retry'        => __( 'Start a new payment', 'cryptopayr-for-woocommerce' ),
					'closed'       => __( 'This payment window has closed.', 'cryptopayr-for-woocommerce' ),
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
		if ( '' === $this->api_key ) {
			$this->respond( 503, 'not configured' );
		}
		if ( '' === $sig || ! hash_equals( hash_hmac( 'sha256', (string) $raw, $this->api_key ), $sig ) ) {
			$this->respond( 400, 'bad signature' );
		}

		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) ) {
			$this->respond( 400, 'bad payload' );
		}

		// Only these two change an order. EXPIRED, CANCELLED and PENDING never do.
		$type = strtoupper( isset( $event['status'] ) && is_string( $event['status'] ) ? $event['status'] : '' );
		$meta = isset( $event['metadata'] ) && is_scalar( $event['metadata'] ) ? trim( (string) $event['metadata'] ) : '';
		$tid  = isset( $event['tid'] ) && is_string( $event['tid'] ) ? $event['tid'] : '';
		if ( ! in_array( $type, array( 'COMPLETED', 'REFUNDED' ), true ) || ! ctype_digit( $meta ) || ! preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', $tid ) ) {
			$this->respond( 200, 'OK' );
		}

		// One webhook per order at a time: a repeat that arrives while the
		// first is still being handled waits, then sees what it did.
		if ( ! $this->lock_order( (int) $meta ) ) {
			$this->respond( 503, 'busy, retry' );
		}

		$order = wc_get_order( (int) $meta );
		if ( ! $order instanceof WC_Order ) {
			$this->respond( 200, 'unknown order' );
		}

		if ( 'REFUNDED' === $type ) {
			$this->webhook_refunded( $order, $tid, $event );
		} else {
			$this->webhook_completed( $order, $tid, $event );
		}
		$this->respond( 200, 'OK' );
	}

	/**
	 * A COMPLETED webhook: confirm the payment with CryptoPayr and complete the
	 * order, or hold it when it was paid short. Repeats change nothing.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $tid   CryptoPayr payment id.
	 * @param array    $event Signed webhook body.
	 * @return void
	 */
	protected function webhook_completed( $order, $tid, $event ) {
		if ( $tid === $order->get_meta( '_cryptopayr_paid_tid' )
			|| $tid === $order->get_meta( '_cryptopayr_refunded_tid' )
			|| ( $order->is_paid() && $tid === $order->get_transaction_id() )
			|| ( ! $this->complete_underpaid && $tid === $order->get_meta( '_cryptopayr_underpaid_tid' ) ) ) {
			return;
		}

		$pay = $this->lookup_payment( $tid );
		if ( null === $pay ) {
			self::log( 'Payment ' . $tid . ' could not be confirmed with CryptoPayr yet (order ' . $order->get_id() . ').' );
			$this->respond( 503, 'lookup failed, retry' );
		}
		$state = isset( $pay['status'] ) ? strtoupper( (string) $pay['status'] ) : '';
		if ( ! isset( $pay['tid'] ) || $tid !== (string) $pay['tid'] || in_array( $state, array( 'EXPIRED', 'CANCELLED' ), true ) ) {
			self::log( 'Payment ' . $tid . ' is not a completed payment according to CryptoPayr (order ' . $order->get_id() . ').' );
			return;
		}
		if ( 'COMPLETED' !== $state ) {
			$this->respond( 409, 'not completed yet' );
		}

		$link     = $this->payment_link( $tid );
		$total    = (float) $order->get_total();
		$amount   = isset( $pay['amount'] ) ? (float) $pay['amount'] : 0.0;
		$currency = isset( $pay['currency'] ) ? strtoupper( sanitize_text_field( (string) $pay['currency'] ) ) : '';

		// Paid already (another payment, or by hand), refunded, or this payment
		// belongs to another order: say so once and leave the order alone.
		$used = array_values(
			array_diff(
				array_map(
					'absint',
					(array) wc_get_orders(
						array(
							'type'           => 'shop_order',
							'transaction_id' => $tid,
							'limit'          => 2,
							'return'         => 'ids',
						)
					)
				),
				array( $order->get_id() )
			)
		);
		$problem = '';
		if ( ! empty( $used ) ) {
			/* translators: %s: order id. */
			$problem = sprintf( __( 'this payment already paid order %s', 'cryptopayr-for-woocommerce' ), (int) $used[0] );
		} elseif ( $order->is_paid() || $order->has_status( 'refunded' ) ) {
			$problem = __( 'the order was already paid. Refund this payment if the customer paid twice', 'cryptopayr-for-woocommerce' );
		} elseif ( strtoupper( $order->get_currency() ) !== $currency || $amount < $total - 0.01 ) {
			/* translators: 1: payment amount, 2: payment currency, 3: order total, 4: order currency. */
			$problem = sprintf( __( 'amount/currency mismatch. The payment is for %1$s %2$s, the order is %3$s %4$s', 'cryptopayr-for-woocommerce' ), wc_format_decimal( $amount, 2 ), $currency, wc_format_decimal( $total, 2 ), $order->get_currency() );
		}
		if ( '' !== $problem ) {
			if ( $tid !== $order->get_meta( '_cryptopayr_ignored_tid' ) ) {
				$order->update_meta_data( '_cryptopayr_ignored_tid', $tid );
				$order->save();
				/* translators: 1: CryptoPayr payment id, 2: reason. */
				$order->add_order_note( sprintf( __( 'CryptoPayr payment %1$s was not applied: %2$s.', 'cryptopayr-for-woocommerce' ), $link, $problem ) );
			}
			return;
		}

		// A payment CryptoPayr accepted under the merchant's underpayment
		// tolerance still arrives as COMPLETED, with `amount` = the order
		// total. `underpaid` / `amount_paid` say what really arrived. The
		// lookup wins over the body.
		$src       = ( array_key_exists( 'underpaid', $pay ) || array_key_exists( 'amount_paid', $pay ) ) ? $pay : $event;
		$underpaid = isset( $src['underpaid'] ) && filter_var( $src['underpaid'], FILTER_VALIDATE_BOOLEAN );
		$paid      = isset( $src['amount_paid'] ) && is_numeric( $src['amount_paid'] ) ? (float) $src['amount_paid'] : ( $underpaid ? 0.0 : $total );

		if ( $underpaid && ! $this->complete_underpaid ) {
			$order->update_meta_data( '_cryptopayr_underpaid_tid', $tid );
			$order->update_meta_data( '_cryptopayr_amount_paid', wc_format_decimal( $paid, 2 ) );
			$order->set_transaction_id( $tid );
			$held = $order->update_status(
				'on-hold',
				/* translators: 1: amount received, 2: order total, 3: currency, 4: CryptoPayr transaction id. */
				sprintf( __( 'CryptoPayr: paid short. Received %1$s of %2$s %3$s (%4$s). Not completed: collect the rest or refund, then complete the order yourself.', 'cryptopayr-for-woocommerce' ), wc_format_decimal( $paid, 2 ), wc_format_decimal( $total, 2 ), $order->get_currency(), $link )
			);
			if ( ! $held ) {
				$this->respond( 500, 'could not update the order, retry' );
			}
			return;
		}

		if ( ! $order->payment_complete( $tid ) ) {
			$this->respond( 500, 'could not complete the order, retry' );
		}
		$order->update_meta_data( '_cryptopayr_paid_tid', $tid );
		if ( $underpaid ) {
			$order->update_meta_data( '_cryptopayr_amount_paid', wc_format_decimal( $paid, 2 ) );
			/* translators: 1: amount received, 2: order total, 3: currency, 4: CryptoPayr transaction id. */
			$note = sprintf( __( 'CryptoPayr payment confirmed, paid short: received %1$s of %2$s %3$s (%4$s).', 'cryptopayr-for-woocommerce' ), wc_format_decimal( $paid, 2 ), wc_format_decimal( $total, 2 ), $order->get_currency(), $link );
		} else {
			/* translators: %s: CryptoPayr transaction id. */
			$note = sprintf( __( 'CryptoPayr payment confirmed (%s).', 'cryptopayr-for-woocommerce' ), $link );
		}
		$order->save();
		$order->add_order_note( $note . $this->conversion_note( $pay, $event ) );
	}

	/**
	 * A REFUNDED webhook: note it on the order, once per refund. The order
	 * status stays the merchant's call (a refund can be partial).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $tid   CryptoPayr payment id.
	 * @param array    $event Signed webhook body.
	 * @return void
	 */
	protected function webhook_refunded( $order, $tid, $event ) {
		$ref  = isset( $event['refund_id'] ) && is_scalar( $event['refund_id'] ) && '' !== (string) $event['refund_id'] ? sanitize_text_field( (string) $event['refund_id'] ) : $tid;
		$seen = $order->get_meta( '_cryptopayr_refunds' );
		$seen = is_array( $seen ) ? $seen : array();
		if ( isset( $seen[ $ref ] ) ) {
			return;
		}

		// What was paid, in USD (refunds are stated in USD), tells a partial
		// refund from a full one.
		$pay = $this->lookup_payment( $tid );
		if ( null === $pay ) {
			$this->respond( 503, 'lookup failed, retry' );
		}
		$usd = isset( $event['refund_amount'] ) && is_numeric( $event['refund_amount'] ) ? (float) $event['refund_amount'] : 0.0;

		$seen[ $ref ] = array( $tid, $usd );
		$refunded     = 0.0;
		foreach ( $seen as $row ) {
			$refunded += $tid === $row[0] ? (float) $row[1] : 0.0;
		}
		$worth = isset( $pay['amount_usd'] ) ? (float) $pay['amount_usd'] : 0.0;
		if ( ! empty( $pay['underpaid'] ) && ! empty( $pay['amount'] ) && isset( $pay['amount_paid'] ) ) {
			$worth = $worth * (float) $pay['amount_paid'] / (float) $pay['amount'];
		}
		$full = $usd <= 0 || $worth <= 0 || $refunded >= $worth - 0.02;

		$order->update_meta_data( '_cryptopayr_refunds', $seen );
		if ( $full ) {
			// A late or repeated COMPLETED for this payment must not pay the order.
			$order->update_meta_data( '_cryptopayr_refunded_tid', $tid );
		}
		$order->save();
		$order->add_order_note(
			$full
				/* translators: 1: refunded amount in USD, 2: CryptoPayr payment id. */
				? sprintf( __( 'CryptoPayr: this payment was refunded (%1$s USD, %2$s). The order status was not changed.', 'cryptopayr-for-woocommerce' ), wc_format_decimal( $usd, 2 ), $this->payment_link( $tid ) )
				/* translators: 1: refunded amount in USD, 2: CryptoPayr payment id. */
				: sprintf( __( 'CryptoPayr: part of this payment was refunded (%1$s USD, %2$s). The order status was not changed.', 'cryptopayr-for-woocommerce' ), wc_format_decimal( $usd, 2 ), $this->payment_link( $tid ) )
		);
	}

	/**
	 * Order-note text for a payment that was converted automatically: the coin
	 * paid and the exchange's tracking link.
	 *
	 * @param array $pay   Lookup answer.
	 * @param array $event Signed webhook body.
	 * @return string
	 */
	protected function conversion_note( $pay, $event ) {
		$c = isset( $pay['conversion'] ) ? $pay['conversion'] : ( isset( $event['conversion'] ) ? $event['conversion'] : null );
		if ( ! is_array( $c ) || empty( $c['pay_coin'] ) || empty( $c['to_coin'] ) ) {
			return '';
		}
		/* translators: 1: coin the customer paid, 2: coin received, 3: exchange name. */
		$note = ' ' . sprintf( __( 'Paid in %1$s, converted to %2$s by %3$s.', 'cryptopayr-for-woocommerce' ), esc_html( $c['pay_coin'] ), esc_html( $c['to_coin'] ), esc_html( isset( $c['provider_name'] ) ? $c['provider_name'] : '' ) );
		if ( ! empty( $c['tracking_url'] ) && preg_match( '#^https://#i', $c['tracking_url'] ) ) {
			$note .= ' <a href="' . esc_url( $c['tracking_url'] ) . '" target="_blank">' . esc_html__( 'Track the conversion', 'cryptopayr-for-woocommerce' ) . '</a>';
		}
		return $note;
	}

	/**
	 * Take a database lock for one order. It is freed when the request ends.
	 *
	 * @param int $order_id Order id.
	 * @return bool False only when another request holds it for 10 seconds.
	 */
	protected function lock_order( $order_id ) {
		global $wpdb;
		$name = 'cryptopayr_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . $order_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an advisory lock, nothing to cache.
		return '0' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $name ) );
	}

	/**
	 * Answer the webhook and stop. Anything but 2xx is sent again later.
	 *
	 * @param int    $code HTTP status.
	 * @param string $text Body.
	 * @return void
	 */
	protected function respond( $code, $text ) {
		status_header( $code );
		echo esc_html( $text );
		exit;
	}
}
