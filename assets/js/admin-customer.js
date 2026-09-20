/**
 * Manage store credit from the Customers list and Customer Overview pages.
 *
 * @package RelyWP Store Credit
 */
( function ( $ ) {
	'use strict';

	if ( typeof window.sscpCustomer === 'undefined' ) {
		return;
	}

	var settings = window.sscpCustomer;
	var strings  = settings.strings || {};

	function showMessage( container, message, type ) {
		var el = container.find( '.sscp-credit-inline-message' );
		if ( ! el.length ) {
			el = $( '<div>', { 'class': 'sscp-credit-inline-message' } );
			container.append( el );
		}
		el.removeClass( 'is-success is-error' )
			.addClass( 'success' === type ? 'is-success' : 'is-error' )
			.text( message )
			.show();
	}

	function updateDisplays( userId, data ) {
		$( '.sscp-account-display[data-user-id="' + userId + '"] .sscp-account-value' ).html( data.account_html );
		$( '.sscp-total-display[data-user-id="' + userId + '"] .sscp-total-value' ).html( data.total_html );
		$( '.sscp-earned-value[data-user-id="' + userId + '"]' ).html( data.earned_html );
		$( '.sscp-redeemed-value[data-user-id="' + userId + '"]' ).html( data.redeemed_html );
	}

	function handleUpdate( button, direction ) {
		var container = button.closest( '.sscp-credit-actions' );
		var input     = container.find( '.sscp-credit-input' );
		var reason    = container.find( '.sscp-credit-reason' );
		var loading   = container.find( '.sscp-credit-loading' );
		var controls  = container.find( '.sscp-credit-controls' );
		var amount    = parseFloat( input.val() );
		var userId    = container.data( 'user-id' );
		var nonce     = container.data( 'nonce' );

		if ( ! amount || amount <= 0 ) {
			showMessage( container, strings.invalidAmount || 'Please enter a valid amount.', 'error' );
			input.trigger( 'focus' );
			return;
		}

		if ( 'remove' === direction && strings.confirmRemove && ! window.confirm( strings.confirmRemove ) ) {
			return;
		}

		controls.hide();
		loading.show();

		$.ajax( {
			url: settings.ajaxUrl,
			type: 'POST',
			data: {
				action: 'sscp_update_customer_credit',
				user_id: userId,
				amount: amount,
				direction: direction,
				reason: reason.length ? reason.val() : '',
				nonce: nonce
			},
			success: function ( response ) {
				if ( response && response.success ) {
					updateDisplays( userId, response.data );
					input.val( '' );
					reason.val( '' );
					showMessage( container, strings.success || 'Credit updated.', 'success' );
					if ( settings.reloadOnSuccess ) {
						window.setTimeout( function () {
							window.location.reload();
						}, 900 );
					}
				} else {
					showMessage( container, ( response && response.data ) ? response.data : ( strings.error || 'Error updating credit.' ), 'error' );
				}
			},
			error: function () {
				showMessage( container, strings.error || 'Error updating credit.', 'error' );
			},
			complete: function () {
				loading.hide();
				controls.show();
			}
		} );
	}

	$( document ).on( 'click', '.sscp-add-credit', function ( e ) {
		e.preventDefault();
		handleUpdate( $( this ), 'add' );
	} );

	$( document ).on( 'click', '.sscp-remove-credit', function ( e ) {
		e.preventDefault();
		handleUpdate( $( this ), 'remove' );
	} );

	$( document ).on( 'keypress', '.sscp-credit-input', function ( e ) {
		if ( 13 === e.which ) {
			e.preventDefault();
			$( this ).closest( '.sscp-credit-actions' ).find( '.sscp-add-credit' ).trigger( 'click' );
		}
	} );

	// Copy text via a hidden textarea + execCommand, for non-secure origins or
	// when the async Clipboard API is unavailable. Returns whether it worked.
	function legacyCopy( text ) {
		var textarea = document.createElement( 'textarea' );
		textarea.value = text;
		textarea.setAttribute( 'readonly', '' );
		textarea.style.position = 'absolute';
		textarea.style.left = '-9999px';
		document.body.appendChild( textarea );
		textarea.select();

		var ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( err ) {
			ok = false;
		}

		document.body.removeChild( textarea );
		return ok;
	}

	// Resolve to true only when the text was actually placed on the clipboard.
	function copyTextToClipboard( text ) {
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text ).then( function () {
				return true;
			}, function () {
				return legacyCopy( text );
			} );
		}

		return $.Deferred().resolve( legacyCopy( text ) ).promise();
	}

	// Copy-to-clipboard helper (voucher codes).
	$( document ).on( 'click', '.sscp-copy', function ( e ) {
		e.preventDefault();
		var btn  = $( this );
		var text = String( btn.data( 'copy' ) );

		copyTextToClipboard( text ).then( function ( ok ) {
			// Only confirm success when the copy actually happened - otherwise
			// the button would falsely claim "Copied!" (e.g. over plain HTTP).
			if ( ! ok || btn.data( 'sscp-copy-busy' ) ) {
				return;
			}

			var original = btn.text();
			btn.data( 'sscp-copy-busy', true ).text( strings.copied || 'Copied!' );
			window.setTimeout( function () {
				btn.text( original ).removeData( 'sscp-copy-busy' );
			}, 1500 );
		} );
	} );
} )( jQuery );

/**
 * Customer Overview section tabs (Credit Activity / Expiring / Orders / Vouchers).
 *
 * Independent of the AJAX credit tools above so it runs even if that data is
 * not localized on the page.
 */
( function () {
	'use strict';

	function initCustomerTabs() {
		var nav = document.querySelector( '.sscp-cd-tabs-nav' );
		if ( ! nav ) {
			return;
		}

		var root     = nav.closest( '.sscp-customer-main' ) || document;
		var tabs     = nav.querySelectorAll( '.sscp-cd-tab' );
		var sections = root.querySelectorAll( '.sscp-cd-section' );

		tabs.forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				var target = tab.getAttribute( 'data-cdpanel' );

				tabs.forEach( function ( t ) {
					var active = t.getAttribute( 'data-cdpanel' ) === target;
					t.classList.toggle( 'is-active', active );
					t.setAttribute( 'aria-selected', active ? 'true' : 'false' );
				} );

				sections.forEach( function ( s ) {
					s.classList.toggle( 'sscp-hidden', s.getAttribute( 'data-cdpanel' ) !== target );
				} );
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initCustomerTabs );
	} else {
		initCustomerTabs();
	}
} )();
