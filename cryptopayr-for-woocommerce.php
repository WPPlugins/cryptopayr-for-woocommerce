<?php
/**
 * Plugin Name:       CryptoPayr for WooCommerce
 * Plugin URI:        https://cryptopayr.com/plugins
 * Description:       Accept cryptocurrency payments in WooCommerce via CryptoPayr — Bitcoin, Ethereum, stablecoins and 110+ coins. Hosted or on-site QR checkout, signed webhooks. Works with the classic and block-based Cart/Checkout and is HPOS-compatible.
 * Version:           1.3.0
 * Author:            CryptoPayr
 * Author URI:        https://cryptopayr.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cryptopayr-for-woocommerce
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.4
 * WC tested up to:   9.3
 *
 * @package CryptoPayr\WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CRYPTOPAYR_WC_FILE', __FILE__ );
define( 'CRYPTOPAYR_WC_VERSION', '1.3.0' );

/**
 * Declare compatibility with High-Performance Order Storage (HPOS) and the
 * Cart/Checkout Blocks. Runs before WooCommerce initialises its features.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CRYPTOPAYR_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CRYPTOPAYR_WC_FILE, true );
		}
	}
);

/**
 * Register the gateway. The gateway class serves both the classic (shortcode)
 * checkout and the block-based checkout.
 */
add_action( 'plugins_loaded', 'cryptopayr_wc_init', 11 );

/**
 * Load and register the payment gateway once WooCommerce is available.
 *
 * @return void
 */
function cryptopayr_wc_init() {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}

	require_once __DIR__ . '/includes/class-wc-gateway-cryptopayr.php';

	add_filter( 'woocommerce_payment_gateways', 'cryptopayr_wc_register_gateway' );
}

/**
 * Add the CryptoPayr gateway to WooCommerce's list of gateways.
 *
 * @param array $gateways Registered gateway class names.
 * @return array
 */
function cryptopayr_wc_register_gateway( $gateways ) {
	if ( ! in_array( 'WC_Gateway_CryptoPayr', $gateways, true ) ) {
		$gateways[] = 'WC_Gateway_CryptoPayr';
	}
	return $gateways;
}

/**
 * Register the payment method with the Cart/Checkout Blocks.
 */
add_action( 'woocommerce_blocks_loaded', 'cryptopayr_wc_blocks_support' );

/**
 * Wire up the Blocks integration when the Blocks package is present.
 *
 * @return void
 */
function cryptopayr_wc_blocks_support() {
	if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
		return;
	}

	require_once __DIR__ . '/includes/class-cryptopayr-blocks-support.php';

	add_action(
		'woocommerce_blocks_payment_method_type_registration',
		function ( $registry ) {
			$registry->register( new CryptoPayr_Blocks_Support() );
		}
	);
}

/**
 * Add a "Settings" link on the Plugins list row.
 */
add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		$url  = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=cryptopayr' );
		$link = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'cryptopayr-for-woocommerce' ) . '</a>';
		array_unshift( $links, $link );
		return $links;
	}
);

/**
 * AJAX proxy for the on-site pay panel: mint (or re-display) a deposit address
 * for the buyer's chosen coin. Runs server-side so the secret API key never
 * reaches the browser. Access is gated by the order key (which the buyer holds
 * via the order-received URL) plus a nonce; no funds move here — the address
 * endpoint only prepares the deposit, and the signed webhook still settles it.
 */
add_action( 'wp_ajax_cryptopayr_mint', 'cryptopayr_wc_ajax_mint' );
add_action( 'wp_ajax_nopriv_cryptopayr_mint', 'cryptopayr_wc_ajax_mint' );

/**
 * Handle the deposit-address mint request from the on-site pay panel.
 *
 * @return void
 */
function cryptopayr_wc_ajax_mint() {
	check_ajax_referer( 'cryptopayr_onsite', 'nonce' );

	if ( ! function_exists( 'wc_get_order' ) ) {
		wp_send_json_error( array( 'message' => __( 'WooCommerce is unavailable.', 'cryptopayr-for-woocommerce' ) ), 500 );
	}

	$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
	$order_key = isset( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( $_POST['order_key'] ) ) : '';
	$coin      = isset( $_POST['coin'] ) ? strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['coin'] ) ) ) ) : '';
	$network   = isset( $_POST['network'] ) ? strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['network'] ) ) ) ) : '';

	$order = $order_id ? wc_get_order( $order_id ) : false;
	if ( ! $order || '' === $order_key || ! hash_equals( $order->get_order_key(), $order_key ) || 'cryptopayr' !== $order->get_payment_method() ) {
		wp_send_json_error( array( 'message' => __( 'Order not found.', 'cryptopayr-for-woocommerce' ) ), 404 );
	}

	if ( $order->is_paid() ) {
		wp_send_json_success( array( 'status' => 'COMPLETED' ) );
	}

	$tid = $order->get_meta( '_cryptopayr_tid' );
	if ( ! $tid || '' === $coin ) {
		wp_send_json_error( array( 'message' => __( 'Please choose a coin.', 'cryptopayr-for-woocommerce' ) ), 422 );
	}

	$settings = get_option( 'woocommerce_cryptopayr_settings', array() );
	$api_key  = isset( $settings['api_key'] ) ? trim( $settings['api_key'] ) : '';
	$api_base = ! empty( $settings['api_base'] ) ? untrailingslashit( $settings['api_base'] ) : 'https://cryptopayr.com';
	if ( '' === $api_key ) {
		wp_send_json_error( array( 'message' => __( 'Crypto payments are not configured.', 'cryptopayr-for-woocommerce' ) ), 500 );
	}

	$response = wp_remote_post(
		$api_base . '/api/v1/payment/address',
		array(
			'timeout'    => 30,
			'user-agent' => 'CryptoPayr-WooCommerce/' . CRYPTOPAYR_WC_VERSION,
			'headers'    => array(
				'Authorization' => 'Bearer ' . $api_key,
				'Content-Type'  => 'application/json',
			),
			'body'       => wp_json_encode(
				array(
					'tid'     => $tid,
					'coin'    => $coin,
					'network' => $network,
				)
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		wp_send_json_error( array( 'message' => __( 'The payment service could not be reached. Please try again in a moment.', 'cryptopayr-for-woocommerce' ) ), 502 );
	}

	$code = wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );

	// Already paid, or the payment window closed: the panel shows that instead
	// of the coin picker.
	if ( 409 === (int) $code ) {
		$closed = isset( $data['error'] ) && false !== stripos( (string) $data['error'], 'is completed' ) ? 'COMPLETED' : 'EXPIRED';
		wp_send_json_success( array( 'status' => $closed ) );
	}

	if ( $code >= 400 || empty( $data['data']['address'] ) ) {
		$message = ! empty( $data['error'] ) ? $data['error'] : __( 'Could not prepare the deposit. Please try another coin.', 'cryptopayr-for-woocommerce' );
		wp_send_json_error( array( 'message' => $message ), 400 );
	}

	// Remember the chosen coin so a page refresh restores the same deposit view.
	$order->update_meta_data( '_cryptopayr_coin', $data['data']['coin'] );
	$order->update_meta_data( '_cryptopayr_network', $data['data']['network'] );
	$order->save();

	wp_send_json_success( $data['data'] );
}
