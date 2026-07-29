<?php
/**
 * Plugin Name:       CryptoPayr for WooCommerce
 * Plugin URI:        https://cryptopayr.com/plugins
 * Description:       Accept cryptocurrency payments in WooCommerce via CryptoPayr — Bitcoin, Ethereum, stablecoins and 110+ coins. Hosted checkout, signed webhooks. Works with the classic and block-based Cart/Checkout and is HPOS-compatible.
 * Version:           1.0.1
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
define( 'CRYPTOPAYR_WC_VERSION', '1.0.1' );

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
