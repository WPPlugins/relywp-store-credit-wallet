/**
 * RelyWP Store Credit - gift-card product page fields.
 *
 * Shows or hides the recipient fields on a store credit product when the
 * "send as a gift" checkbox is toggled.
 */
( function () {
	'use strict';

	function init() {
		var toggle = document.getElementById( 'sscp-giftcard-is-gift' );
		var fields = document.getElementById( 'sscp-giftcard-recipient' );

		if ( ! toggle || ! fields ) {
			return;
		}

		function sync() {
			fields.classList.toggle( 'sscp-giftcard-hidden', ! toggle.checked );
		}

		toggle.addEventListener( 'change', sync );
		sync();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
