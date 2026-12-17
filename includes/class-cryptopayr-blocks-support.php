<?php
/**
 * Cart/Checkout Blocks integration for the CryptoPayr gateway.
 *
 * @package CryptoPayr\WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Registers the CryptoPayr payment method with the block-based checkout.
 */
final class CryptoPayr_Blocks_Support extends AbstractPaymentMethodType {

	/**
	 * Payment method id (matches the gateway id).
	 *
	 * @var string
	 */
	protected $name = 'cryptopayr';

	/**
	 * Load the stored gateway settings.
	 *
	 * @return void
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_cryptopayr_settings', array() );
	}

	/**
	 * Whether the method is available in the Blocks checkout.
	 *
	 * @return bool
	 */
	public function is_active() {
		return ! empty( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled']
			&& ! empty( $this->settings['api_key'] ) && '' !== trim( $this->settings['api_key'] );
	}

	/**
	 * Register and return the front-end script handle(s).
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'cryptopayr-blocks',
			plugins_url( 'assets/blocks.js', CRYPTOPAYR_WC_FILE ),
			array( 'wc-blocks-registry', 'wp-element', 'wp-html-entities', 'wc-settings' ),
			CRYPTOPAYR_WC_VERSION,
			true
		);

		return array( 'cryptopayr-blocks' );
	}

	/**
	 * Data passed to the front-end payment method.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'       => isset( $this->settings['title'] ) ? $this->settings['title'] : __( 'Cryptocurrency', 'cryptopayr-for-woocommerce' ),
			'description' => isset( $this->settings['description'] ) ? $this->settings['description'] : __( 'Pay with Bitcoin, Ethereum, USDT, USDC and more.', 'cryptopayr-for-woocommerce' ),
			'supports'    => array( 'products' ),
		);
	}
}
