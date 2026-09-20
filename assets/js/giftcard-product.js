/**
 * RelyWP Store Credit - store credit / gift card products (front end).
 *
 * - Draws the dynamic gift-card product images (shop loops, product page,
 *   cart) with the shared card renderer and keeps the product-page image in
 *   step with the amount the customer chooses.
 * - Shows or hides the recipient fields when "send as a gift" is toggled.
 */
( function () {
	'use strict';

	var cfg = window.sscpGiftcardProduct || {};

	function formatAmount( n ) {
		return window.sscpFormatCardAmount ? window.sscpFormatCardAmount( n, cfg.currency ) : String( n );
	}

	/* ------------------------------------------------------------------
	 * Dynamic images
	 * --------------------------------------------------------------- */

	/**
	 * Draw (or redraw) one card container.
	 *
	 * @param {Element}      el         Container carrying data-sscp-card / data-sscp-amount.
	 * @param {string|null}  amountText Amount to print; null keeps the container's own.
	 */
	function renderCard( el, amountText ) {
		if ( ! window.sscpBuildVoucherCardSVG ) {
			return;
		}

		var card;
		try {
			card = JSON.parse( el.getAttribute( 'data-sscp-card' ) || '{}' );
		} catch ( e ) {
			card = {};
		}

		card.amount   = amountText != null ? amountText : ( el.getAttribute( 'data-sscp-amount' ) || '' );
		card.showCode = 0;
		if ( ! card.uid ) {
			card.uid = 'p' + ( el.getAttribute( 'data-sscp-product' ) || '' );
		}

		el.innerHTML = window.sscpBuildVoucherCardSVG( card );

		var svg = el.firstElementChild;
		if ( svg ) {
			svg.style.display = 'block';
			svg.style.width   = '100%';
			svg.style.height  = 'auto';
			svg.setAttribute( 'aria-label', ( card.title || '' ) + ( card.amount ? ' - ' + card.amount : '' ) );
		}

		el.classList.add( 'sscp-giftcard-dynamic-image--rendered' );
	}

	function renderAll() {
		var nodes = document.querySelectorAll( '.sscp-giftcard-dynamic-image:not(.sscp-giftcard-dynamic-image--rendered)' );
		Array.prototype.forEach.call( nodes, function ( el ) {
			renderCard( el, null );
		} );
	}

	/**
	 * The amount the customer currently has selected on the product page.
	 *
	 * @return {string} Formatted amount.
	 */
	function liveAmountText() {
		var p = cfg.product;
		var n = NaN;

		if ( 'custom' === p.mode ) {
			var input = document.getElementById( 'sscp-giftcard-amount' );
			if ( input ) {
				n = parseFloat( input.value );
			}
		} else if ( 'preset' === p.mode ) {
			var checked = document.querySelector( 'input[name="sscp_giftcard_amount"]:checked' );
			if ( checked ) {
				n = parseFloat( checked.value );
			}
		} else {
			return p.amountText || '';
		}

		return n > 0 ? formatAmount( n ) : ( p.amountText || '' );
	}

	function updateLive() {
		var p = cfg.product;
		if ( ! p ) {
			return;
		}

		var text  = liveAmountText();
		var nodes = document.querySelectorAll( '.sscp-giftcard-dynamic-image[data-sscp-product="' + p.id + '"]' );
		Array.prototype.forEach.call( nodes, function ( el ) {
			renderCard( el, text );
		} );
	}

	/**
	 * Block themes using the interactive Product Gallery block render their own
	 * image markup with no server-side hook, so adopt its large image here.
	 */
	function adoptBlockGallery() {
		var p = cfg.product;
		if ( ! p || ! p.card ) {
			return;
		}
		if ( document.querySelector( '.sscp-giftcard-dynamic-image[data-sscp-product="' + p.id + '"]' ) ) {
			return;
		}

		var img = document.querySelector( '.wc-block-product-gallery-large-image img, .woocommerce-product-gallery__image img' );
		if ( ! img ) {
			return;
		}

		var holder = document.createElement( 'span' );
		holder.className = 'sscp-giftcard-dynamic-image';
		holder.setAttribute( 'data-sscp-product', p.id );
		holder.setAttribute( 'data-sscp-card', JSON.stringify( p.card ) );
		holder.setAttribute( 'data-sscp-amount', p.amountText || '' );
		holder.style.display    = 'block';
		holder.style.width      = '100%';
		holder.style.lineHeight = '0';

		// Replace the linked image (not just the img) so a lightbox link goes too.
		var target = img.parentNode && 'A' === img.parentNode.tagName ? img.parentNode : img;
		target.parentNode.replaceChild( holder, target );
	}

	function initLive() {
		if ( ! cfg.product ) {
			return;
		}

		adoptBlockGallery();

		document.addEventListener( 'input', function ( e ) {
			if ( e.target && 'sscp-giftcard-amount' === e.target.id ) {
				updateLive();
			}
		} );
		document.addEventListener( 'change', function ( e ) {
			if ( e.target && 'sscp_giftcard_amount' === e.target.name ) {
				updateLive();
			}
		} );

		updateLive();
	}

	/* ------------------------------------------------------------------
	 * Gift recipient fields
	 * --------------------------------------------------------------- */

	function initGiftToggle() {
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

	function init() {
		renderAll();
		initLive();
		initGiftToggle();

		// Cart / mini-cart fragments are re-rendered by AJAX; draw any new cards.
		if ( window.jQuery ) {
			window.jQuery( document.body ).on(
				'wc_fragments_refreshed wc_fragments_loaded updated_wc_div updated_cart_totals',
				renderAll
			);
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
