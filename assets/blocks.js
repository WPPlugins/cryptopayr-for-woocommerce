/* CryptoPayr — WooCommerce Cart/Checkout Blocks payment method. */
( function () {
	var settings = ( window.wc && window.wc.wcSettings )
		? window.wc.wcSettings.getSetting( 'cryptopayr_data', {} )
		: {};

	var label = ( window.wp && window.wp.htmlEntities )
		? window.wp.htmlEntities.decodeEntities( settings.title || 'Cryptocurrency' )
		: ( settings.title || 'Cryptocurrency' );

	var Content = function () {
		return ( window.wp.element.createElement )( 'div', null, settings.description || '' );
	};

	var method = {
		name: 'cryptopayr',
		label: label,
		ariaLabel: label,
		content: ( window.wp.element.createElement )( Content, null ),
		edit: ( window.wp.element.createElement )( Content, null ),
		canMakePayment: function () {
			return true;
		},
		supports: {
			features: ( settings.supports || [ 'products' ] )
		}
	};

	if ( window.wc && window.wc.wcBlocksRegistry ) {
		window.wc.wcBlocksRegistry.registerPaymentMethod( method );
	}
} )();
