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
 * Hosted crypto-checkout gateway. Creates a payment on CryptoPayr, redirects the
 * buyer to the hosted checkout, and completes the order from a signed webhook.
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

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'cryptopayr';
		$this->method_title       = __( 'CryptoPayr', 'cryptopayr-for-woocommerce' );
		$this->method_description = __( 'Accept crypto payments (BTC, ETH, USDT, USDC and 110+ coins) through CryptoPayr. Buyers pay on a hosted checkout; orders are confirmed by a signed webhook. Works with the classic and block-based checkout and with HPOS.', 'cryptopayr-for-woocommerce' );
		$this->icon               = plugins_url( 'assets/icon.svg', CRYPTOPAYR_WC_FILE );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->enabled     = $this->get_option( 'enabled' );
		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->api_key     = trim( $this->get_option( 'api_key' ) );
		$this->api_base    = untrailingslashit( $this->get_option( 'api_base' ) ? $this->get_option( 'api_base' ) : 'https://cryptopayr.com' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

		// Webhook endpoint: https://store/?wc-api=cryptopayr .
		add_action( 'woocommerce_api_cryptopayr', array( $this, 'handle_webhook' ) );
	}

	/**
	 * Admin settings fields.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable/Disable', 'cryptopayr-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable CryptoPayr', 'cryptopayr-for-woocommerce' ),
				'default' => 'no',
			),
			'title'       => array(
				'title'       => __( 'Title', 'cryptopayr-for-woocommerce' ),
				'type'        => 'text',
				'default'     => __( 'Cryptocurrency', 'cryptopayr-for-woocommerce' ),
				'desc_tip'    => true,
				'description' => __( 'Payment method title shown to customers at checkout.', 'cryptopayr-for-woocommerce' ),
			),
			'description' => array(
				'title'   => __( 'Description', 'cryptopayr-for-woocommerce' ),
				'type'    => 'textarea',
				'default' => __( 'Pay with Bitcoin, Ethereum, USDT, USDC and more.', 'cryptopayr-for-woocommerce' ),
			),
			'api_key'     => array(
				'title'       => __( 'API key', 'cryptopayr-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Your CryptoPayr secret API key (sk_live_…), from your CryptoPayr dashboard → Developers.', 'cryptopayr-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'api_base'    => array(
				'title'       => __( 'API base URL', 'cryptopayr-for-woocommerce' ),
				'type'        => 'text',
				'default'     => 'https://cryptopayr.com',
				'desc_tip'    => true,
				'description' => __( 'Leave as the default unless CryptoPayr support instructs otherwise.', 'cryptopayr-for-woocommerce' ),
			),
		);
	}

	/**
	 * Create the payment on CryptoPayr and hand the buyer to the hosted checkout.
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

		$payload = array(
			'amount'      => (float) $order->get_total(),
			'currency'    => $order->get_currency(),
			'metadata'    => (string) $order_id,
			'success_url' => $this->get_return_url( $order ),
			'cancel_url'  => $order->get_cancel_order_url_raw(),
			'webhook_url' => WC()->api_request_url( 'cryptopayr' ),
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
			/* translators: %s: error message returned by the HTTP client. */
			wc_add_notice( sprintf( __( 'Payment error: %s', 'cryptopayr-for-woocommerce' ), $response->get_error_message() ), 'error' );
			return array( 'result' => 'failure' );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $data['data']['checkout_url'] ) ) {
			wc_add_notice( __( 'Payment error: could not start the crypto checkout. Please try again.', 'cryptopayr-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_status( 'pending', __( 'Awaiting CryptoPayr payment.', 'cryptopayr-for-woocommerce' ) );

		return array(
			'result'   => 'success',
			'redirect' => esc_url_raw( $data['data']['checkout_url'] ),
		);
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

			if ( $amount_ok && $currency_ok ) {
				$order->payment_complete( $tid );
				/* translators: %s: CryptoPayr transaction id. */
				$order->add_order_note( sprintf( __( 'CryptoPayr payment confirmed (%s).', 'cryptopayr-for-woocommerce' ), $tid ) );
			} else {
				$order->add_order_note( __( 'CryptoPayr webhook ignored: amount/currency mismatch.', 'cryptopayr-for-woocommerce' ) );
			}
		}

		status_header( 200 );
		echo esc_html__( 'OK', 'cryptopayr-for-woocommerce' );
		exit;
	}
}
