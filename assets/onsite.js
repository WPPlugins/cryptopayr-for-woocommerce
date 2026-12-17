/* CryptoPayr — on-site pay panel (order-received page).
 *
 * Renders, without leaving the store: a coin/network picker (skipped when the
 * buyer already chose one at checkout), then a QR code + deposit address + the
 * exact crypto amount + a countdown. Auto-confirms by polling the public
 * payment lookup. Minting the deposit address is proxied through the store
 * (wp_ajax_cryptopayr_mint) so the secret key stays server-side; settlement is
 * still the signed processor webhook — this panel never declares payment.
 */
( function () {
	'use strict';

	var cfg = window.cryptopayrOnsite || {};
	var root = document.getElementById( 'cryptopayr-pay' );
	if ( ! root || ! cfg.tid ) {
		return;
	}

	var i18n = cfg.i18n || {};
	var methods = Array.isArray( cfg.methods ) ? cfg.methods : [];
	var apiBase = ( cfg.apiBase || '' ).replace( /\/+$/, '' );
	var pollTimer = null;
	var clockTimer = null;
	var stopped = false;
	var current = null;

	function el( tag, cls, text ) {
		var e = document.createElement( tag );
		if ( cls ) {
			e.className = cls;
		}
		if ( null !== text && undefined !== text ) {
			e.textContent = text;
		}
		return e;
	}

	function clearTimers() {
		if ( pollTimer ) {
			clearInterval( pollTimer );
			pollTimer = null;
		}
		if ( clockTimer ) {
			clearInterval( clockTimer );
			clockTimer = null;
		}
	}

	function pad( n ) {
		n = String( n );
		return n.length < 2 ? '0' + n : n;
	}

	function fmtCoin( n ) {
		n = +n || 0;
		return n.toFixed( 8 ).replace( /0+$/, '' ).replace( /\.$/, '' );
	}

	function card() {
		var c = el( 'div', 'cryptopayr-card' );
		root.innerHTML = '';
		root.appendChild( c );
		return c;
	}

	// ── Loading ──────────────────────────────────────────────────────────────
	function renderLoading() {
		var c = card();
		c.appendChild( el( 'h3', 'cryptopayr-title', i18n.heading || 'Complete your crypto payment' ) );
		var s = el( 'div', 'cryptopayr-status' );
		s.appendChild( el( 'span', 'cryptopayr-spinner' ) );
		s.appendChild( document.createTextNode( ' ' + ( i18n.checking || 'Checking…' ) ) );
		c.appendChild( s );
	}

	// ── Coin picker ──────────────────────────────────────────────────────────
	function renderPicker( errMsg ) {
		stopped = true;
		clearTimers();
		var c = card();
		c.appendChild( el( 'h3', 'cryptopayr-title', i18n.heading || 'Complete your crypto payment' ) );
		if ( errMsg ) {
			c.appendChild( el( 'p', 'cryptopayr-error', errMsg ) );
		}
		if ( ! methods.length ) {
			c.appendChild( el( 'p', 'cryptopayr-error', i18n.error || 'Something went wrong. Please contact the store.' ) );
			return;
		}

		c.appendChild( el( 'label', 'cryptopayr-label', i18n.choose || 'Select a cryptocurrency…' ) );

		var coinSel = el( 'select', 'cryptopayr-coin' );
		var first = el( 'option', null, i18n.choose || 'Select a cryptocurrency…' );
		first.value = '';
		coinSel.appendChild( first );
		methods.forEach( function ( m ) {
			var o = el( 'option', null, m.name + ' (' + m.ticker + ')' );
			o.value = m.ticker;
			coinSel.appendChild( o );
		} );
		c.appendChild( coinSel );

		var netWrap = el( 'div', 'cryptopayr-netwrap' );
		netWrap.hidden = true;
		netWrap.appendChild( el( 'label', 'cryptopayr-label', i18n.network || 'Network' ) );
		var netSel = el( 'select', 'cryptopayr-network' );
		netWrap.appendChild( netSel );
		c.appendChild( netWrap );

		var btn = el( 'button', 'cryptopayr-btn', i18n.continue || 'Continue' );
		btn.type = 'button';
		btn.disabled = true;
		c.appendChild( btn );

		function fillNets() {
			var m = null;
			for ( var i = 0; i < methods.length; i++ ) {
				if ( methods[ i ].ticker === coinSel.value ) {
					m = methods[ i ];
					break;
				}
			}
			var nets = m && m.networks ? m.networks : [];
			netSel.innerHTML = '';
			nets.forEach( function ( n ) {
				var o = el( 'option', null, n.label );
				o.value = n.network;
				netSel.appendChild( o );
			} );
			netWrap.hidden = nets.length < 2;
			btn.disabled = ! coinSel.value;
		}

		coinSel.addEventListener( 'change', fillNets );
		btn.addEventListener( 'click', function () {
			if ( ! coinSel.value ) {
				return;
			}
			btn.disabled = true;
			btn.textContent = i18n.checking || 'Checking…';
			mint( coinSel.value, netWrap.hidden ? '' : netSel.value );
		} );
	}

	// ── Mint the deposit address (proxied through the store) ─────────────────
	function mint( coin, network ) {
		var body = 'action=cryptopayr_mint'
			+ '&nonce=' + encodeURIComponent( cfg.nonce )
			+ '&order_id=' + encodeURIComponent( cfg.orderId )
			+ '&order_key=' + encodeURIComponent( cfg.orderKey )
			+ '&coin=' + encodeURIComponent( coin )
			+ '&network=' + encodeURIComponent( network || '' );

		fetch( cfg.ajaxUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			credentials: 'same-origin',
			body: body,
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				if ( j && j.success && j.data && 'COMPLETED' === j.data.status ) {
					renderDone();
					return;
				}
				if ( j && j.success && j.data && 'EXPIRED' === j.data.status ) {
					renderExpired();
					return;
				}
				if ( j && j.success && j.data && j.data.address ) {
					renderDeposit( j.data );
					return;
				}
				var msg = ( j && j.data && j.data.message ) ? j.data.message : ( i18n.error || 'Something went wrong.' );
				renderPicker( msg );
			} )
			.catch( function () {
				renderPicker( i18n.error || 'Something went wrong.' );
			} );
	}

	// ── Deposit view (QR + address + amount + timer) ─────────────────────────
	function renderDeposit( d ) {
		stopped = false;
		clearTimers();
		current = d;

		var c = card();
		c.appendChild( el( 'h3', 'cryptopayr-title', i18n.heading || 'Complete your crypto payment' ) );
		if ( cfg.amountText ) {
			c.appendChild( el( 'p', 'cryptopayr-sub', cfg.amountText ) );
		}

		var timer = el( 'div', 'cryptopayr-timer' );
		timer.appendChild( document.createTextNode( ( i18n.expires || 'Expires in' ) + ' ' ) );
		var clock = el( 'span', 'cryptopayr-clock', '--:--' );
		timer.appendChild( clock );
		c.appendChild( timer );

		var qrBox = el( 'div', 'cryptopayr-qr' );
		c.appendChild( qrBox );
		try {
			var qr = qrcode( 0, 'M' );
			qr.addData( d.qr );
			qr.make();
			qrBox.innerHTML = qr.createSvgTag( { cellSize: 5, margin: 1, scalable: true } );
		} catch ( e ) {
			qrBox.style.display = 'none';
		}

		c.appendChild( field( ( i18n.send || 'Send exactly' ) + ' (' + d.coin + ')', d.amount ) );
		c.appendChild( field( ( d.network_label || d.network ) + ' ' + ( i18n.to || 'address' ), d.address ) );

		var status = el( 'div', 'cryptopayr-status' );
		status.appendChild( el( 'span', 'cryptopayr-spinner' ) );
		status.appendChild( document.createTextNode( ' ' + ( i18n.waiting || 'Waiting for payment…' ) ) );
		c.appendChild( status );

		var partial = el( 'div', 'cryptopayr-partial' );
		partial.hidden = true;
		c.appendChild( partial );

		var check = el( 'button', 'cryptopayr-btn cryptopayr-btn-alt', i18n.check || 'Check for payment' );
		check.type = 'button';
		check.addEventListener( 'click', function () { manualCheck( check ); } );
		c.appendChild( check );

		var change = el( 'a', 'cryptopayr-link', i18n.different || 'Pay with a different coin' );
		change.href = '#';
		change.addEventListener( 'click', function ( ev ) {
			ev.preventDefault();
			renderPicker();
		} );
		c.appendChild( change );

		var note = el( 'p', 'cryptopayr-note',
			( i18n.onlySend || 'Send only %1$s on the %2$s network.' )
				.replace( '%1$s', d.coin )
				.replace( '%2$s', d.network_label || d.network )
		);
		c.appendChild( note );

		current._status = status;
		current._partial = partial;

		var left = parseInt( d.expires_in, 10 ) || 0;
		renderClock( clock, left );
		clockTimer = setInterval( function () {
			left--;
			if ( left < 0 ) {
				left = 0;
			}
			renderClock( clock, left );
			if ( left <= 0 ) {
				clearInterval( clockTimer );
				clockTimer = null;
			}
		}, 1000 );

		startPoll();
	}

	function field( label, value ) {
		var f = el( 'div', 'cryptopayr-field' );
		f.appendChild( el( 'span', 'cryptopayr-field-label', label ) );
		var row = el( 'div', 'cryptopayr-copyrow' );
		row.appendChild( el( 'code', 'cryptopayr-code', value ) );
		var btn = el( 'button', 'cryptopayr-copy', i18n.copy || 'Copy' );
		btn.type = 'button';
		btn.addEventListener( 'click', function () {
			copy( value );
			var o = btn.textContent;
			btn.textContent = i18n.copied || 'Copied';
			setTimeout( function () { btn.textContent = o; }, 1400 );
		} );
		row.appendChild( btn );
		f.appendChild( row );
		return f;
	}

	function copy( text ) {
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).catch( function () { fallbackCopy( text ); } );
		} else {
			fallbackCopy( text );
		}
	}

	function fallbackCopy( text ) {
		var t = document.createElement( 'textarea' );
		t.value = text;
		t.setAttribute( 'readonly', '' );
		t.style.position = 'absolute';
		t.style.left = '-9999px';
		document.body.appendChild( t );
		t.select();
		try {
			document.execCommand( 'copy' );
		} catch ( e ) {}
		document.body.removeChild( t );
	}

	function renderClock( clock, left ) {
		clock.textContent = pad( Math.floor( left / 60 ) ) + ':' + pad( left % 60 );
	}

	function renderPartial( d ) {
		if ( ! current || ! current._partial ) {
			return false;
		}
		var p = current._partial;
		if ( d && d.partial && +d.remaining > 0 && +d.received > 0 ) {
			var coin = d.coin || current.coin || '';
			var due = +d.crypto_amount ? +d.crypto_amount : ( +d.received + +d.remaining );
			var pct = due > 0 ? Math.max( 2, Math.min( 100, Math.round( ( +d.received / due ) * 100 ) ) ) : 0;

			p.hidden = false;
			p.innerHTML = '';
			var bar = el( 'div', 'cryptopayr-progress' );
			var fill = el( 'div', 'cryptopayr-progress-bar' );
			fill.style.width = pct + '%';
			bar.appendChild( fill );
			p.appendChild( bar );
			p.appendChild( el( 'p', 'cryptopayr-partial-text',
				( i18n.partial || 'Received %1$s of %2$s %3$s. Please send the remaining %4$s %3$s to the same address.' )
					.replace( '%1$s', fmtCoin( d.received ) )
					.replace( '%2$s', fmtCoin( due ) )
					.replace( /%3\$s/g, coin )
					.replace( '%4$s', fmtCoin( d.remaining ) )
			) );
			return true;
		}
		p.hidden = true;
		return false;
	}

	// ── Auto-confirm: poll the public status lookup ──────────────────────────
	function startPoll() {
		if ( pollTimer ) {
			return;
		}
		pollTimer = setInterval( function () {
			if ( stopped ) {
				return;
			}
			fetch( apiBase + '/api/v1/payment/lookup?tid=' + encodeURIComponent( cfg.tid ) )
				.then( function ( r ) { return r.json(); } )
				.then( function ( j ) {
					var d = ( j && j.data ) || {};
					if ( 'COMPLETED' === d.status ) {
						renderDone();
						return;
					}
					if ( 'EXPIRED' === d.status || 'CANCELLED' === d.status ) {
						renderExpired();
						return;
					}
					if ( 'number' === typeof d.expires_in && d.expires_in <= 0 ) {
						renderExpired();
						return;
					}
					renderPartial( d );
				} )
				.catch( function () {} );
		}, cfg.pollMs || 5000 );
	}

	// ── Manual "Check for payment": force a processor re-check ────────────────
	function manualCheck( btn ) {
		if ( stopped ) {
			return;
		}
		var orig = btn.textContent;
		btn.disabled = true;
		btn.textContent = i18n.checking || 'Checking…';
		fetch( apiBase + '/api/v1/payment/recheck', {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: 'tid=' + encodeURIComponent( cfg.tid ),
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				var d = ( j && j.data ) || {};
				if ( 'COMPLETED' === d.status || d.settled ) {
					renderDone();
					return;
				}
				if ( d.partial && +d.remaining > 0 ) {
					renderPartial( d );
				}
				btn.disabled = false;
				btn.textContent = orig;
			} )
			.catch( function () {
				btn.disabled = false;
				btn.textContent = orig;
			} );
	}

	// ── Terminal states ──────────────────────────────────────────────────────
	function renderDone() {
		stopped = true;
		clearTimers();
		var c = card();
		c.className = 'cryptopayr-card cryptopayr-pay--done';
		c.appendChild( el( 'div', 'cryptopayr-state-icon ok', '✔' ) );
		c.appendChild( el( 'h3', 'cryptopayr-title', i18n.confirmed || 'Payment confirmed!' ) );

		// Reload once so WooCommerce shows the paid order-received state. Guard
		// against a reload loop when the webhook lags the buyer's confirmation.
		var reloaded = false;
		try {
			reloaded = '1' === sessionStorage.getItem( 'cryptopayr_done_' + cfg.tid );
			if ( ! reloaded ) {
				sessionStorage.setItem( 'cryptopayr_done_' + cfg.tid, '1' );
			}
		} catch ( e ) {
			reloaded = true; // can't track → don't risk a loop.
		}
		if ( ! reloaded ) {
			setTimeout( function () { window.location.reload(); }, 2500 );
		}
	}

	function renderExpired() {
		stopped = true;
		clearTimers();
		var c = card();
		c.appendChild( el( 'div', 'cryptopayr-state-icon warn', '!' ) );
		if ( cfg.retryUrl ) {
			c.appendChild( el( 'p', 'cryptopayr-sub', i18n.closed || 'This payment window has closed.' ) );
			var again = el( 'a', 'cryptopayr-btn', i18n.retry || 'Start a new payment' );
			again.href = cfg.retryUrl;
			c.appendChild( again );
			return;
		}
		c.appendChild( el( 'p', 'cryptopayr-sub', i18n.expired || 'This payment window has closed. Please contact the store.' ) );
	}

	// ── Boot ─────────────────────────────────────────────────────────────────
	if ( cfg.coin ) {
		renderLoading();
		mint( cfg.coin, cfg.network || '' );
	} else {
		renderPicker();
	}
} )();
