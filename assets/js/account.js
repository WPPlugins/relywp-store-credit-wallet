/**
 * RelyWP Store Credit - My Account page interactions.
 *
 * Handles tab switching (Overview / Cashback / Buy / Vouchers / Gift / History),
 * "go to tab" buttons in the ways-to-earn cards, and voucher-code claiming.
 */
( function () {
	'use strict';

	function switchPanel( root, panel ) {
		var tabs = root.querySelectorAll( '.sscp-account-tab' );
		var panels = root.querySelectorAll( '.sscp-account-panel' );

		tabs.forEach( function ( tab ) {
			var active = tab.getAttribute( 'data-panel' ) === panel;
			tab.classList.toggle( 'is-active', active );
			tab.setAttribute( 'aria-selected', active ? 'true' : 'false' );
		} );

		panels.forEach( function ( el ) {
			el.classList.toggle( 'sscp-hidden', el.getAttribute( 'data-panel' ) !== panel );
		} );

		// Keep the mobile dropdown in sync.
		var select = root.querySelector( '.sscp-account-tabs-select' );
		if ( select && select.value !== panel ) {
			select.value = panel;
		}
	}

	function initTabs( root ) {
		root.querySelectorAll( '.sscp-account-tab' ).forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				switchPanel( root, tab.getAttribute( 'data-panel' ) );
			} );
		} );

		// Mobile dropdown replacement for the tab buttons.
		var select = root.querySelector( '.sscp-account-tabs-select' );
		if ( select ) {
			select.addEventListener( 'change', function () {
				if ( this.value ) {
					switchPanel( root, this.value );
				}
			} );
		}

		// "Go to tab" buttons inside the ways-to-earn cards.
		root.querySelectorAll( '[data-sscp-goto]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				switchPanel( root, btn.getAttribute( 'data-sscp-goto' ) );
				root.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			} );
		} );

		// Open the gift panel when linked to directly (e.g. after sending a gift).
		if ( window.location.hash === '#sscp-gift' && root.querySelector( '.sscp-account-panel[data-panel="gift"]' ) ) {
			switchPanel( root, 'gift' );
		}
	}

	function initSubTabs( root ) {
		root.querySelectorAll( '.sscp-subtabs' ).forEach( function ( group ) {
			var tabs = group.querySelectorAll( '.sscp-subtab' );
			var panels = group.querySelectorAll( '.sscp-subpanel' );

			tabs.forEach( function ( tab ) {
				tab.addEventListener( 'click', function () {
					var target = tab.getAttribute( 'data-subpanel' );

					tabs.forEach( function ( t ) {
						var active = t.getAttribute( 'data-subpanel' ) === target;
						t.classList.toggle( 'is-active', active );
						t.setAttribute( 'aria-selected', active ? 'true' : 'false' );
					} );

					panels.forEach( function ( p ) {
						p.classList.toggle( 'sscp-hidden', p.getAttribute( 'data-subpanel' ) !== target );
					} );
				} );
			} );
		} );
	}

	function initClaimForm( root ) {
		var form = root.querySelector( '#sscp-claim-form' );
		if ( ! form || typeof window.sscpAccount === 'undefined' ) {
			return;
		}

		var input = form.querySelector( '.sscp-claim-input' );
		var button = form.querySelector( '.sscp-claim-btn' );
		var feedback = form.querySelector( '.sscp-claim-feedback' );
		var cfg = window.sscpAccount;

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();

			var code = ( input.value || '' ).trim();
			if ( ! code ) {
				return;
			}

			feedback.textContent = cfg.i18n.claiming;
			feedback.className = 'sscp-claim-feedback';
			button.disabled = true;

			var body = new URLSearchParams();
			body.append( 'action', 'sscp_claim_voucher_code' );
			body.append( 'nonce', cfg.nonce );
			body.append( 'code', code );

			fetch( cfg.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString()
			} ).then( function ( r ) {
				return r.json();
			} ).then( function ( res ) {
				if ( res && res.success ) {
					feedback.textContent = ( res.data && res.data.message ) ? res.data.message : cfg.i18n.claimed;
					feedback.className = 'sscp-claim-feedback is-success';
					input.value = '';
					// Reload so the new voucher appears in the list and balances refresh.
					window.setTimeout( function () {
						window.location.reload();
					}, 1200 );
				} else {
					feedback.textContent = ( res && res.data && res.data.message ) ? res.data.message : cfg.i18n.error;
					feedback.className = 'sscp-claim-feedback is-error';
					button.disabled = false;
				}
			} ).catch( function () {
				feedback.textContent = cfg.i18n.error;
				feedback.className = 'sscp-claim-feedback is-error';
				button.disabled = false;
			} );
		} );
	}

	function initBalanceVoucherForm( root ) {
		var form = root.querySelector( '#sscp-balance-voucher-form' );
		if ( ! form || typeof window.sscpAccount === 'undefined' ) {
			return;
		}

		var input = form.querySelector( '.sscp-balance-voucher-input' );
		var button = form.querySelector( '.sscp-claim-btn' );
		var feedback = form.querySelector( '.sscp-claim-feedback' );
		var cfg = window.sscpAccount;

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();

			var amount = parseFloat( input.value );
			if ( ! amount || amount <= 0 ) {
				feedback.textContent = cfg.i18n.voucherAmountInvalid;
				feedback.className = 'sscp-claim-feedback is-error';
				return;
			}

			feedback.textContent = cfg.i18n.voucherCreating;
			feedback.className = 'sscp-claim-feedback';
			button.disabled = true;

			var body = new URLSearchParams();
			body.append( 'action', 'sscp_create_voucher_from_balance' );
			body.append( 'nonce', cfg.nonce );
			body.append( 'amount', amount );

			fetch( cfg.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString()
			} ).then( function ( r ) {
				return r.json();
			} ).then( function ( res ) {
				if ( res && res.success ) {
					feedback.textContent = ( res.data && res.data.message ) ? res.data.message : cfg.i18n.voucherCreated;
					feedback.className = 'sscp-claim-feedback is-success';
					// Reload so the new voucher appears and balances refresh.
					window.setTimeout( function () {
						window.location.reload();
					}, 1200 );
				} else {
					feedback.textContent = ( res && res.data && res.data.message ) ? res.data.message : cfg.i18n.error;
					feedback.className = 'sscp-claim-feedback is-error';
					button.disabled = false;
				}
			} ).catch( function () {
				feedback.textContent = cfg.i18n.error;
				feedback.className = 'sscp-claim-feedback is-error';
				button.disabled = false;
			} );
		} );
	}

	function initVoucherActions( root ) {
		if ( typeof window.sscpAccount === 'undefined' ) {
			return;
		}

		var cfg = window.sscpAccount;

		function post( params ) {
			var body = new URLSearchParams();
			Object.keys( params ).forEach( function ( key ) {
				body.append( key, params[ key ] );
			} );
			body.append( 'nonce', cfg.nonce );

			return fetch( cfg.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString()
			} ).then( function ( r ) {
				return r.json();
			} );
		}

		function setFeedback( btn, message, state ) {
			var cell = btn.closest( '.sscp-voucher-actions' );
			var fb = cell ? cell.querySelector( '.sscp-voucher-action-feedback' ) : null;
			if ( fb ) {
				fb.textContent = message || '';
				fb.className = 'sscp-voucher-action-feedback' + ( state ? ' is-' + state : '' );
			}
		}

		function disableRow( btn, disabled ) {
			var cell = btn.closest( '.sscp-voucher-actions' );
			if ( ! cell ) {
				return;
			}
			cell.querySelectorAll( '.sscp-voucher-action' ).forEach( function ( b ) {
				b.disabled = disabled;
			} );
		}

		// Apply a voucher to the cart, then send the customer to the cart page.
		root.querySelectorAll( '.sscp-voucher-apply' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var id = btn.getAttribute( 'data-voucher-id' );
				if ( ! id ) {
					return;
				}

				setFeedback( btn, cfg.i18n.applying, '' );
				disableRow( btn, true );

				post( { action: 'sscp_apply_voucher', voucher_id: id } ).then( function ( res ) {
					if ( res && res.success ) {
						setFeedback( btn, cfg.i18n.applied, 'success' );
						if ( cfg.cartUrl ) {
							window.location.href = cfg.cartUrl;
						} else {
							window.location.reload();
						}
					} else {
						setFeedback( btn, ( res && res.data && res.data.message ) ? res.data.message : cfg.i18n.error, 'error' );
						disableRow( btn, false );
					}
				} ).catch( function () {
					setFeedback( btn, cfg.i18n.error, 'error' );
					disableRow( btn, false );
				} );
			} );
		} );

		// Convert a voucher's remaining balance into account credit.
		root.querySelectorAll( '.sscp-voucher-convert' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var id = btn.getAttribute( 'data-voucher-id' );
				if ( ! id ) {
					return;
				}

				var remaining = btn.getAttribute( 'data-remaining' ) || '';
				var confirmMsg = cfg.i18n.convertConfirm.replace( '%s', remaining );
				if ( ! window.confirm( confirmMsg ) ) {
					return;
				}

				setFeedback( btn, cfg.i18n.converting, '' );
				disableRow( btn, true );

				post( { action: 'sscp_convert_voucher_to_credit', voucher_id: id } ).then( function ( res ) {
					if ( res && res.success ) {
						setFeedback( btn, ( res.data && res.data.message ) ? res.data.message : cfg.i18n.converted, 'success' );
						window.setTimeout( function () {
							window.location.reload();
						}, 1200 );
					} else {
						setFeedback( btn, ( res && res.data && res.data.message ) ? res.data.message : cfg.i18n.error, 'error' );
						disableRow( btn, false );
					}
				} ).catch( function () {
					setFeedback( btn, cfg.i18n.error, 'error' );
					disableRow( btn, false );
				} );
			} );
		} );
	}

	/**
	 * Render the gift-card image into each voucher box and wire downloads.
	 *
	 * @param {Element} root Account dashboard root.
	 */
	function initVoucherCards( root ) {
		if ( typeof window.sscpBuildVoucherCardSVG !== 'function' ) {
			return;
		}

		var card = ( window.sscpAccount && window.sscpAccount.card ) || {};

		var optsFor = function ( el ) {
			return {
				template: card.template,
				title: card.title,
				showTitle: card.showTitle,
				showStore: card.showStore,
				storeName: card.storeName,
				bgType: card.bgType,
				bgColor: card.bgColor,
				bgColor2: card.bgColor2,
				pattern: card.pattern,
				bgImage: card.bgImage,
				logo: card.logo,
				logoPos: card.logoPos,
				textColor: card.textColor,
				accentColor: card.accentColor,
				amountPos: card.amountPos,
				codePos: card.codePos,
				amountSize: card.amountSize,
				codeSize: card.codeSize,
				amount: el.getAttribute( 'data-amount' ) || '',
				code: el.getAttribute( 'data-code' ) || ''
			};
		};

		root.querySelectorAll( '.sscp-voucher-card-canvas' ).forEach( function ( el ) {
			el.innerHTML = window.sscpBuildVoucherCardSVG( optsFor( el ) );
		} );

		root.querySelectorAll( '.sscp-voucher-card-download' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				if ( typeof window.sscpVoucherCardDownload !== 'function' ) {
					return;
				}
				var code = btn.getAttribute( 'data-code' ) || 'voucher';
				window.sscpVoucherCardDownload( optsFor( btn ), 'voucher-' + code );
			} );
		} );
	}

	/**
	 * Wire the "Gift Voucher" buttons to a shared modal containing the
	 * gift-a-voucher form, pre-selecting the clicked voucher.
	 *
	 * @param {Element} root Account dashboard root.
	 */
	function initVoucherGiftModal( root ) {
		var modal = root.querySelector( '#sscp-voucher-gift-modal' );
		if ( ! modal ) {
			return;
		}

		var select = modal.querySelector( '#sscp-voucher-gift-id' );
		var lastTrigger = null;

		function openModal( voucherId ) {
			if ( select && voucherId ) {
				select.value = voucherId;
			}
			modal.hidden = false;
			document.body.classList.add( 'sscp-voucher-gift-open' );
			var focusTarget = select || modal.querySelector( 'input, button' );
			if ( focusTarget ) {
				focusTarget.focus();
			}
		}

		function closeModal() {
			modal.hidden = true;
			document.body.classList.remove( 'sscp-voucher-gift-open' );
			if ( lastTrigger ) {
				lastTrigger.focus();
			}
		}

		root.querySelectorAll( '.sscp-voucher-gift' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				lastTrigger = btn;
				openModal( btn.getAttribute( 'data-voucher-id' ) );
			} );
		} );

		modal.querySelectorAll( '[data-gift-close]' ).forEach( function ( el ) {
			el.addEventListener( 'click', closeModal );
		} );

		document.addEventListener( 'keydown', function ( e ) {
			if ( ! modal.hidden && ( e.key === 'Escape' || e.key === 'Esc' ) ) {
				closeModal();
			}
		} );
	}

	function init() {
		var root = document.querySelector( '.sscp-account-dashboard' );
		if ( ! root ) {
			return;
		}

		initTabs( root );
		initSubTabs( root );
		initClaimForm( root );
		initBalanceVoucherForm( root );
		initVoucherActions( root );
		initVoucherGiftModal( root );
		initVoucherCards( root );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
