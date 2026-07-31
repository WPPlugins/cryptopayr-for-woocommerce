/* CryptoPayr — classic checkout coin/network picker (on-site mode).
 *
 * Populates the coin + network selects rendered by payment_fields() from the
 * catalogue localized as `cryptopayrCheckout`. Re-runs whenever WooCommerce
 * refreshes the checkout (the payment box is replaced on `updated_checkout`),
 * preserving the buyer's selection. The chosen coin/network post with the order
 * and are pinned on the payment; they're optional — the buyer can also pick a
 * coin on the order-received pay panel.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.cryptopayrCheckout || {};
	var methods = Array.isArray( cfg.methods ) ? cfg.methods : [];
	var i18n = cfg.i18n || {};

	// Remember the selection across checkout refreshes.
	var chosenCoin = '';
	var chosenNet = '';

	function byTicker( ticker ) {
		for ( var i = 0; i < methods.length; i++ ) {
			if ( methods[ i ].ticker === ticker ) {
				return methods[ i ];
			}
		}
		return null;
	}

	function fillNetworks( coinSel, netSel ) {
		var coin = coinSel.value;
		var m = byTicker( coin );
		var nets = m && Array.isArray( m.networks ) ? m.networks : [];

		netSel.innerHTML = '';
		nets.forEach( function ( n ) {
			var o = document.createElement( 'option' );
			o.value = n.network;
			o.textContent = n.label;
			netSel.appendChild( o );
		} );

		if ( chosenNet ) {
			netSel.value = chosenNet;
		}
		// Only show the network picker when there's a real choice to make.
		netSel.hidden = nets.length < 2;
		chosenNet = netSel.value || '';
	}

	function initPicker() {
		var coinSel = document.querySelector( '.cryptopayr-coin' );
		var netSel = document.querySelector( '.cryptopayr-network' );
		if ( ! coinSel || ! netSel || ! methods.length ) {
			return;
		}
		// Idempotent: skip if this select is already populated.
		if ( coinSel.getAttribute( 'data-cp-ready' ) === '1' ) {
			return;
		}

		// (Re)build the coin options.
		coinSel.innerHTML = '';
		var first = document.createElement( 'option' );
		first.value = '';
		first.textContent = i18n.choose || 'Select a cryptocurrency…';
		coinSel.appendChild( first );
		methods.forEach( function ( m ) {
			var o = document.createElement( 'option' );
			o.value = m.ticker;
			o.textContent = m.name + ' (' + m.ticker + ')';
			coinSel.appendChild( o );
		} );

		if ( chosenCoin ) {
			coinSel.value = chosenCoin;
		}
		fillNetworks( coinSel, netSel );

		coinSel.addEventListener( 'change', function () {
			chosenCoin = coinSel.value;
			chosenNet = '';
			fillNetworks( coinSel, netSel );
		} );
		netSel.addEventListener( 'change', function () {
			chosenNet = netSel.value;
		} );

		coinSel.setAttribute( 'data-cp-ready', '1' );
	}

	$( function () {
		initPicker();
	} );
	// WooCommerce replaces the payment box on these events — re-init the picker.
	$( document.body ).on( 'updated_checkout payment_method_selected', initPicker );
} )( jQuery );
