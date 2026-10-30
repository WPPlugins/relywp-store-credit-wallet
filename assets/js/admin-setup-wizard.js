/**
 * RelyWP Store Credit - setup wizard.
 *
 * Every step is on the page at once. Continue saves the current step's fields
 * over AJAX, then slides to the next one. Show/hide rules (data-wz-when) use the
 * Settings page's condition syntax and are re-checked against the wizard's own
 * fields on every change, which also keeps the live previews in step.
 */
( function ( $ ) {
	'use strict';

	var cfg  = window.sscpWizard || {};
	var i18n = cfg.i18n || {};

	var steps    = cfg.steps || [];
	var current  = cfg.current || steps[ 0 ];
	var furthest = parseInt( cfg.furthest, 10 ) || 0;
	var busy     = false;

	// Steps with edits that have not been saved yet.
	var dirtySteps = {};

	var $wz, $form, $footer, $next, $back, $status, nextLabel;

	$( function () {
		$wz = $( '.sscp-wz' );
		if ( ! $wz.length ) {
			return;
		}

		$form     = $( '#sscp-wz-form' );
		$footer   = $wz.find( '.sscp-wz-footer' );
		$next     = $footer.find( '.sscp-wz-next' );
		$back     = $footer.find( '.sscp-wz-back' );
		$status   = $footer.find( '.sscp-wz-footer-status' );
		nextLabel = $next.find( '.sscp-wz-next-label' ).text();

		bindNavigation();
		bindCreditTypes();
		bindLabelChips();
		bindCoverage();
		bindColors();
		bindPreviewTabs();
		bindGiftcard();
		bindEmailSamples();
		bindTestCredit();

		$form.on( 'input change', function ( e ) {
			var $target = $( e.target );

			if ( $target.is( '[name]' ) && ! $target.is( '[data-wz-local]' ) ) {
				var step = $target.closest( '.sscp-wz-step' ).attr( 'data-step' );
				if ( step ) {
					dirtySteps[ step ] = true;
				}
			}

			refresh();
		} );

		refresh();
		show( current, 0 );
	} );

	/* ---------------------------------------------------------------------
	 * Navigation
	 * ------------------------------------------------------------------- */

	function indexOf( step ) {
		return steps.indexOf( step );
	}

	function $stepEl( step ) {
		return $form.find( '.sscp-wz-step[data-step="' + step + '"]' );
	}

	/**
	 * Display a step.
	 *
	 * @param {string} step      Step key.
	 * @param {number} direction 1 forward, -1 back, 0 initial load.
	 */
	function show( step, direction ) {
		var idx = indexOf( step );
		if ( idx < 0 ) {
			return;
		}

		current = step;

		var $target = $stepEl( step );
		$form.find( '.sscp-wz-step' ).not( $target ).addClass( 'is-hidden' );
		$target.toggleClass( 'is-back', direction < 0 ).removeClass( 'is-hidden' );
		$wz.attr( 'data-step', step );

		// Stepper.
		$wz.find( '.sscp-wz-steps-item' ).each( function ( i ) {
			var $item = $( this );
			$item.toggleClass( 'is-done', i < idx ).toggleClass( 'is-active', i === idx );
			$item.find( '.sscp-wz-steps-btn' )
				.prop( 'disabled', i > furthest )
				.attr( 'aria-current', i === idx ? 'step' : null );
		} );
		$wz.find( '[data-wz-current-label]' ).text(
			$wz.find( '.sscp-wz-steps-item.is-active .sscp-wz-steps-text strong' ).text()
		);

		// Footer.
		var isFirst     = 0 === idx;
		var isLast      = steps.length - 1 === idx;
		var configSteps = steps.length - 2;
		var label       = $target.find( '.sscp-wz-step-meta' ).attr( 'data-next-label' ) || nextLabel;

		$footer.toggleClass( 'is-hidden', isLast );
		$back.toggleClass( 'is-hidden', isFirst );
		$footer.find( '.sscp-wz-skip' ).toggleClass( 'is-hidden', ! isFirst );
		$footer.find( '.sscp-wz-quit' ).toggleClass( 'is-hidden', isFirst );
		$next.find( '.sscp-wz-next-label' ).text( label );
		$footer.find( '.sscp-wz-counter' ).text(
			idx > 0 && idx <= configSteps ? format( i18n.stepOf, idx, configSteps ) : ''
		);
		setStatus( '' );

		if ( window.history && window.history.replaceState && cfg.baseUrl ) {
			window.history.replaceState( null, '', cfg.baseUrl + ( isFirst ? '' : '&step=' + step ) );
		}

		if ( 0 !== direction ) {
			scrollToTop();

			// The page is already on its way to the top of the wizard, so moving
			// focus must not scroll it again.
			var heading = $target.find( 'h1' ).get( 0 );
			if ( heading ) {
				heading.focus( { preventScroll: true } );
			}
		}
	}

	/**
	 * Bring the top of the wizard back into view, just below the admin bar.
	 */
	function scrollToTop() {
		var bar    = document.getElementById( 'wpadminbar' );
		var offset = bar && 'fixed' === window.getComputedStyle( bar ).position ? bar.offsetHeight : 0;
		var top    = Math.max( 0, $wz.offset().top - offset - 20 );
		var calm   = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

		if ( $( window ).scrollTop() > top ) {
			window.scrollTo( { top: top, behavior: calm ? 'auto' : 'smooth' } );
		}
	}

	function bindNavigation() {
		$next.on( 'click', goNext );

		$back.on( 'click', function () {
			var idx = indexOf( current );
			if ( idx > 0 && ! busy ) {
				leaveTo( steps[ idx - 1 ], -1 );
			}
		} );

		// Rail steps and the "Edit" links on the finish screen.
		$wz.on( 'click', '[data-wz-goto]', function () {
			var target = String( $( this ).attr( 'data-wz-goto' ) );
			var tIdx   = indexOf( target );
			var cIdx   = indexOf( current );

			if ( busy || tIdx < 0 || tIdx === cIdx || tIdx > furthest ) {
				return;
			}

			leaveTo( target, tIdx > cIdx ? 1 : -1 );
		} );

		// Enter in a field moves on, as it would submit an ordinary form.
		$form.on( 'keydown', 'input', function ( e ) {
			if ( 13 !== e.which ) {
				return;
			}
			e.preventDefault();
			if ( ! $( this ).is( '[data-wz-local], #sscp-wz-test-amount' ) ) {
				goNext();
			}
		} );

		$form.on( 'submit', function ( e ) {
			e.preventDefault();
		} );

		$wz.on( 'click', '.sscp-wz-exit', function ( e ) {
			if ( Object.keys( dirtySteps ).length && ! window.confirm( i18n.leaveConfirm ) ) {
				e.preventDefault();
			}
		} );
	}

	/**
	 * Move to another step, saving the current one first when it is needed.
	 *
	 * Moving forward always saves, exactly as Continue would. Moving back saves
	 * only a step with unsaved changes, so nothing chosen on it is lost.
	 *
	 * @param {string} target    Step key to show.
	 * @param {number} direction 1 forward, -1 back.
	 */
	function leaveTo( target, direction ) {
		if ( direction < 0 && ! dirtySteps[ current ] ) {
			show( target, direction );
			return;
		}

		if ( ! validate( current ) ) {
			return;
		}

		save( current, direction > 0 ).done( function () {
			show( target, direction );
		} );
	}

	function goNext() {
		var idx = indexOf( current );

		if ( busy || idx >= steps.length - 1 || ! validate( current ) ) {
			return;
		}

		save( current, true ).done( function ( data ) {
			show( data.next, 1 );
		} );
	}

	/**
	 * Save a step's fields. Resolves with the server's response data.
	 *
	 * @param {string}  step    Step key.
	 * @param {boolean} advance Whether the save moves the wizard forward. A save
	 *                          on the way back must not unlock later steps.
	 * @return {Promise}
	 */
	function save( step, advance ) {
		var deferred = $.Deferred();
		var payload  = {
			action: 'sscp_setup_wizard_save',
			nonce: cfg.nonce,
			step: step,
			advance: advance ? 1 : 0
		};

		// Unticked checkboxes are not sent; the server reads them as off.
		$stepEl( step ).find( ':input[name]' ).not( '[data-wz-local]' ).serializeArray().forEach( function ( field ) {
			payload[ 'fields[' + field.name + ']' ] = field.value;
		} );

		setBusy( true );
		setStatus( '' );

		$.post( cfg.ajaxUrl, payload )
			.done( function ( res ) {
				if ( res && res.success ) {
					delete dirtySteps[ step ];
					afterSave( res.data || {} );
					deferred.resolve( res.data || {} );
					return;
				}
				setStatus( ( res && res.data && res.data.message ) || i18n.saveError, true );
				deferred.reject();
			} )
			.fail( function ( xhr ) {
				var message = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
				setStatus( message || i18n.saveError, true );
				deferred.reject();
			} )
			.always( function () {
				setBusy( false );
			} );

		return deferred.promise();
	}

	function afterSave( data ) {
		var nextIdx = indexOf( data.next );
		if ( nextIdx > furthest ) {
			furthest = nextIdx;
		}

		if ( data.topupPage && data.topupPage.url ) {
			var $made = $wz.find( '[data-wz-topup-page]' );
			$made.closest( '.sscp-wz-feature-body' ).find( '.sscp-wz-check' ).remove();
			$made.empty()
				.append( '<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>' )
				.append( $( '<a target="_blank" rel="noopener noreferrer"></a>' ).attr( 'href', data.topupPage.url ).text( data.topupPage.title ) )
				.removeClass( 'is-hidden' );
		}

		if ( data.ready ) {
			$wz.find( '[data-wz-ready]' ).html( data.ready );
		}
	}

	function setBusy( on ) {
		busy = on;
		$next.toggleClass( 'is-busy', on ).prop( 'disabled', on ).attr( 'aria-busy', on ? 'true' : null );
		$next.find( '.sscp-wz-next-label' ).text(
			on ? i18n.saving : ( $stepEl( current ).find( '.sscp-wz-step-meta' ).attr( 'data-next-label' ) || nextLabel )
		);
	}

	function setStatus( message, isError ) {
		$status.text( message || '' ).toggleClass( 'is-error', !! isError );
	}

	/* ---------------------------------------------------------------------
	 * Validation
	 * ------------------------------------------------------------------- */

	function num( key ) {
		var value = parseFloat( String( $form.find( '[name="' + key + '"]' ).val() || '' ).replace( ',', '.' ) );
		return isNaN( value ) ? 0 : value;
	}

	function validate( step ) {
		$stepEl( step ).find( '[data-wz-error]' ).not( '[data-wz-error="types"]' ).addClass( 'is-hidden' );

		if ( 'earn' === step ) {
			if ( fieldOn( 'enable_credit_topup' ) && num( 'topup_max_amount' ) > 0 && num( 'topup_min_amount' ) > num( 'topup_max_amount' ) ) {
				return fail( 'topup', i18n.topupRange );
			}
			if ( fieldOn( 'enable_earn_purchase' ) && num( 'earn_purchase_rate' ) <= 0 ) {
				return fail( 'cashback', i18n.cashbackRate );
			}
		}

		if ( 'spend' === step ) {
			var $coverage = $form.find( '[name="max_redemption_percent"]' );
			var coverage  = num( 'max_redemption_percent' );
			if ( coverage <= 0 || coverage > 100 ) {
				$coverage.val( 100 ).trigger( 'change' );
			}
		}

		if ( 'notify' === step ) {
			var badBalance = creditMet( 'account' ) && fieldOn( 'enable_credit_expiry' ) && num( 'credit_expiry_days' ) < 1;
			var badVoucher = creditMet( 'voucher' ) && fieldOn( 'enable_voucher_expiry' ) && num( 'voucher_expiry_days' ) < 1;
			if ( badBalance || badVoucher ) {
				return fail( 'expiry', i18n.expiryDays );
			}
		}

		return true;
	}

	function fail( key, message ) {
		var $error = $wz.find( '[data-wz-error="' + key + '"]' );

		$error.text( message ).removeClass( 'is-hidden' );
		if ( $error[ 0 ] && $error[ 0 ].scrollIntoView ) {
			$error[ 0 ].scrollIntoView( { behavior: 'smooth', block: 'center' } );
		}
		setStatus( message, true );

		return false;
	}

	/* ---------------------------------------------------------------------
	 * Conditions (mirrors sscp_show_when_met())
	 * ------------------------------------------------------------------- */

	function $field( key ) {
		return $form.find( '[name="' + key + '"]' );
	}

	function fieldOn( key ) {
		var $f = $field( key );
		if ( ! $f.length ) {
			return false;
		}
		if ( $f.is( ':checkbox' ) ) {
			return $f.is( ':checked' );
		}
		return '' !== fieldValue( key );
	}

	function fieldValue( key ) {
		var $f = $field( key );
		if ( $f.is( ':radio' ) ) {
			return String( $f.filter( ':checked' ).val() || '' );
		}
		return String( $f.val() || '' );
	}

	function creditMet( requirement ) {
		var account = fieldOn( 'enable_account_credit' );
		var voucher = fieldOn( 'enable_voucher_credit' );

		switch ( requirement ) {
			case 'account':
				return account;
			case 'voucher':
				return voucher;
			case 'both':
				return account && voucher;
			case 'any':
				return account || voucher;
			case 'account_only':
				return account && ! voucher;
			case 'voucher_only':
				return voucher && ! account;
		}

		return true;
	}

	function conditionMet( condition ) {
		var negate  = '!' === condition.charAt( 0 );
		var body    = negate ? condition.slice( 1 ) : condition;
		var split   = body.indexOf( ':' );
		var kind    = body.slice( 0, split );
		var payload = body.slice( split + 1 );
		var met;

		switch ( kind ) {
			case 'toggle':
				met = fieldOn( payload );
				break;
			case 'credit':
				met = creditMet( payload );
				break;
			case 'select':
				var pair = payload.split( '=' );
				met = fieldValue( pair[ 0 ] ) === ( pair[ 1 ] || '' );
				break;
			default:
				met = true;
		}

		return negate ? ! met : met;
	}

	function conditionsMet( conditions ) {
		return String( conditions ).trim().split( /\s+/ ).every( function ( term ) {
			return '' === term || term.split( '|' ).some( conditionMet );
		} );
	}

	/**
	 * Re-apply every condition and refresh the previews.
	 */
	function refresh() {
		$wz.find( '[data-wz-when]' ).each( function () {
			var $el = $( this );
			$el.toggleClass( 'is-hidden', ! conditionsMet( $el.attr( 'data-wz-when' ) ) );
		} );

		$wz.find( '[data-wz-feature]' ).each( function () {
			var key = $( this ).attr( 'data-wz-feature' );
			if ( key ) {
				$( this ).toggleClass( 'is-on', fieldOn( key ) );
			}
		} );

		updatePreviews();
	}

	/* ---------------------------------------------------------------------
	 * Live previews
	 * ------------------------------------------------------------------- */

	function updatePreviews() {
		// Credit label, wherever it is quoted.
		var label = fieldValue( 'credit_label' ).trim() || i18n.labelFallback;
		$wz.find( '.sscp-wz-label-text' ).text( label );
		$wz.find( '[data-wz-label]' ).each( function () {
			$( this ).toggleClass( 'is-active', $( this ).attr( 'data-wz-label' ) === label );
		} );

		$wz.find( '[data-wz-menu-label]' ).text( fieldValue( 'myaccount_menu_label' ).trim() || i18n.menuFallback );

		// Worked examples.
		$wz.find( '[data-wz-calc="cashback"]' ).text( formatMoney( 100 * num( 'earn_purchase_rate' ) / 100 ) );

		var coverage = Math.max( 0, Math.min( 100, num( 'max_redemption_percent' ) || 100 ) );
		$wz.find( '[data-wz-calc="coverage"]' ).text( formatMoney( 80 * coverage / 100 ) );
		$wz.find( '[data-wz-coverage="all"]' ).toggleClass( 'is-hidden', coverage < 100 );
		$wz.find( '[data-wz-coverage="part"]' ).toggleClass( 'is-hidden', coverage >= 100 );

		// Brand colors.
		var primary   = fieldValue( 'redeem_tool_primary' ) || '#b8860b';
		var secondary = fieldValue( 'redeem_tool_secondary' ) || '#8a6209';
		$wz[ 0 ].style.setProperty( '--wz-p', primary );
		$wz[ 0 ].style.setProperty( '--wz-s', secondary );
		$wz.find( '[data-wz-hex="redeem_tool_primary"]' ).text( primary.toUpperCase() );
		$wz.find( '[data-wz-hex="redeem_tool_secondary"]' ).text( secondary.toUpperCase() );
		$wz.find( '[data-wz-swatch]' ).each( function () {
			var on = String( $( this ).attr( 'data-primary' ) ).toLowerCase() === primary.toLowerCase() &&
				String( $( this ).attr( 'data-secondary' ) ).toLowerCase() === secondary.toLowerCase();
			$( this ).attr( 'aria-pressed', on ? 'true' : 'false' );
		} );

		// Redemption tool style.
		var size = fieldValue( 'redeem_tool_theme' );
		$wz.find( '[data-wz-mock-tool]' )
			.toggleClass( 'is-dark', 'dark' === fieldValue( 'redeem_tool_style' ) )
			.toggleClass( 'is-compact', 'compact' === size )
			.toggleClass( 'is-very-compact', 'very-compact' === size );

		// Cart / checkout preview.
		var $preview = $wz.find( '[data-wz-preview="checkout"]' );
		if ( $preview.length ) {
			var page   = 'cart' === $preview.attr( 'data-wz-page' ) ? 'cart' : 'checkout';
			var toolOn = fieldOn( 'cart' === page ? 'show_redeem_on_cart' : 'show_redeem_on_checkout' );

			$preview.find( '[data-wz-mock-tool]' ).toggleClass( 'is-hidden', ! toolOn );
			$preview.find( '[data-wz-tool-off]' ).toggleClass( 'is-hidden', toolOn );
			$preview.find( '[data-wz-checkout-only]' ).toggleClass( 'is-hidden', 'checkout' !== page );
			$preview.find( '[data-wz-page-title], .sscp-wz-mock-cta' ).each( function () {
				$( this ).text( $( this ).attr( 'data-' + page ) );
			} );

			var $url = $preview.find( '.sscp-wz-browser-url' );
			$url.text( $url.text().replace( /\/[^/]*$/, '/' + page ) );
		}

		// Experience (look & feel) preview.
		var $expPreview = $wz.find( '[data-wz-preview="experience"]' );
		if ( $expPreview.length ) {
			var expPage = 'checkout' === $expPreview.attr( 'data-wz-page' ) ? 'checkout' : 'account';

			$expPreview.find( '[data-wz-view="account"]' ).toggleClass( 'is-hidden', 'account' !== expPage );
			$expPreview.find( '[data-wz-view="checkout"]' ).toggleClass( 'is-hidden', 'checkout' !== expPage );

			var $urlEl = $expPreview.find( '.sscp-wz-browser-url' );
			if ( $urlEl.length && $urlEl.attr( 'data-' + expPage ) ) {
				$urlEl.text( $urlEl.attr( 'data-' + expPage ) );
			}

			var $noteEl = $expPreview.find( '.sscp-wz-preview-note' );
			if ( $noteEl.length && $noteEl.attr( 'data-' + expPage ) ) {
				$noteEl.text( $noteEl.attr( 'data-' + expPage ) );
			}
		}
	}

	function bindPreviewTabs() {
		function setPage( $preview, page ) {
			$preview.attr( 'data-wz-page', page );
			$preview.find( '[data-wz-preview-page]' ).each( function () {
				var on = $( this ).attr( 'data-wz-preview-page' ) === page;
				$( this ).toggleClass( 'is-active', on ).attr( 'aria-pressed', on ? 'true' : 'false' );
			} );
			updatePreviews();
		}

		$wz.on( 'click', '[data-wz-preview-page]', function () {
			setPage( $( this ).closest( '[data-wz-preview]' ), $( this ).attr( 'data-wz-preview-page' ) );
		} );

		// Flipping a page's switch shows that page in the preview.
		$form.on( 'change', '[name="show_redeem_on_cart"], [name="show_redeem_on_checkout"]', function () {
			setPage( $wz.find( '[data-wz-preview="checkout"]' ), 'show_redeem_on_cart' === this.name ? 'cart' : 'checkout' );
		} );

		// Adjusting checkout style switches preview to checkout.
		$form.on( 'change', '[name="redeem_tool_style"], [name="redeem_tool_theme"]', function () {
			setPage( $wz.find( '[data-wz-preview="experience"]' ), 'checkout' );
		} );

		// Adjusting My Account settings switches preview to My Account.
		$form.on( 'change', '[name="show_myaccount_credit"], [name="show_credit_history"]', function () {
			setPage( $wz.find( '[data-wz-preview="experience"]' ), 'account' );
		} );
		$form.on( 'input', '[name="myaccount_menu_label"]', function () {
			setPage( $wz.find( '[data-wz-preview="experience"]' ), 'account' );
		} );

		// Live interaction with the mock redemption tool slider.
		$wz.on( 'input change', '[data-wz-mock-slider]', function () {
			var val = parseFloat( $( this ).val() ) || 0;
			var formatted = formatMoney( val );
			var $tool = $( this ).closest( '[data-wz-mock-tool]' );
			$tool.find( '[data-wz-mock-slider-val] .sscp-wz-amount, [data-wz-mock-discount-val] .sscp-wz-amount' ).text( formatted );
		} );

		// Toggle mock redemption tool dropdown on checkout preview.
		$wz.on( 'click', '[data-wz-mock-toggle]', function ( e ) {
			e.preventDefault();
			var $btn      = $( this );
			var $tool     = $btn.closest( '[data-wz-mock-tool]' );
			var $dropdown = $tool.find( '[data-wz-mock-dropdown]' );
			var isOpen    = $btn.hasClass( 'is-open' );

			if ( isOpen ) {
				$btn.removeClass( 'is-open' )
					.attr( 'aria-expanded', 'false' )
					.text( $btn.attr( 'data-label-open' ) || 'Apply' );
				$dropdown.stop( true, true ).slideUp( 200, function () {
					$dropdown.addClass( 'is-hidden' ).css( 'display', '' );
				} );
			} else {
				$btn.addClass( 'is-open' )
					.attr( 'aria-expanded', 'true' )
					.text( $btn.attr( 'data-label-close' ) || 'Close' );
				$dropdown.removeClass( 'is-hidden' )
					.hide()
					.stop( true, true )
					.slideDown( 200 );
			}
		} );
	}

	/* ---------------------------------------------------------------------
	 * Step controls
	 * ------------------------------------------------------------------- */

	/**
	 * Keep at least one credit type switched on.
	 */
	function bindCreditTypes() {
		var $types = $form.find( '[name="enable_account_credit"], [name="enable_voucher_credit"]' );
		var $error = $wz.find( '[data-wz-error="types"]' );

		$types.on( 'change', function () {
			if ( $types.filter( ':checked' ).length ) {
				$error.addClass( 'is-hidden' );
				return;
			}

			$( this ).prop( 'checked', true );
			$error.text( i18n.needOneType ).removeClass( 'is-hidden' );

			var $card = $( this ).closest( '.sscp-wz-choice' );
			$card.removeClass( 'wz-shake' );
			void $card[ 0 ].offsetWidth; // Restart the animation.
			$card.addClass( 'wz-shake' );
		} );
	}

	function bindLabelChips() {
		$wz.on( 'click', '[data-wz-label]', function () {
			$field( 'credit_label' ).val( $( this ).attr( 'data-wz-label' ) ).trigger( 'input' );
		} );
	}

	/**
	 * The coverage slider drives the number field, which is what is saved.
	 */
	function bindCoverage() {
		var $range = $wz.find( '[data-wz-range-for]' );
		if ( ! $range.length ) {
			return;
		}

		var $number = $field( $range.attr( 'data-wz-range-for' ) );

		function paint() {
			var value = parseFloat( $range.val() ) || 1;
			$range[ 0 ].style.setProperty( '--fill', ( ( value - 1 ) / 99 * 100 ) + '%' );
		}

		$range.on( 'input change', function () {
			$number.val( $range.val() ).trigger( 'change' );
			paint();
		} );

		$number.on( 'input change', function () {
			var value = parseFloat( $number.val() );
			if ( ! isNaN( value ) ) {
				$range.val( Math.max( 1, Math.min( 100, Math.round( value ) ) ) );
				paint();
			}
		} );

		paint();
	}

	function bindColors() {
		$wz.on( 'click', '[data-wz-swatch]', function () {
			$field( 'redeem_tool_primary' ).val( $( this ).attr( 'data-primary' ) );
			$field( 'redeem_tool_secondary' ).val( $( this ).attr( 'data-secondary' ) ).trigger( 'change' );
		} );
	}

	/**
	 * Quick-create a gift card product through the Settings page's handler.
	 */
	function bindGiftcard() {
		var $gc = $wz.find( '[data-wz-giftcard]' );
		if ( ! $gc.length ) {
			return;
		}

		function mode() {
			return String( $gc.find( '[name="sscp_wz_gc_mode"]:checked' ).val() || 'preset' );
		}

		$gc.on( 'change', '[name="sscp_wz_gc_mode"]', function () {
			$gc.find( '[data-wz-gc-presets]' ).toggleClass( 'is-hidden', 'preset' !== mode() );
		} );

		$gc.on( 'click', '[data-wz-gc-create]', function () {
			var $button = $( this );
			var $state  = $gc.find( '[data-wz-gc-status]' );

			if ( $button.hasClass( 'is-busy' ) ) {
				return;
			}

			$button.addClass( 'is-busy' ).prop( 'disabled', true );
			$state.removeClass( 'is-error is-success' ).text( i18n.working );

			$.post( cfg.ajaxUrl, {
				action: 'sscp_create_giftcard_product',
				nonce: cfg.adminNonce,
				name: $( '#sscp-wz-gc-name' ).val(),
				mode: mode(),
				presets: $( '#sscp-wz-gc-presets' ).val(),
				image: 1,
				delivery: 'default'
			} )
				.done( function ( res ) {
					if ( res && res.success && res.data ) {
						// One product is enough: the button stays disabled so a
						// second click cannot create a duplicate.
						$button.removeClass( 'is-busy' );
						$state.addClass( 'is-success' ).text( res.data.message + ' ' );
						if ( res.data.editUrl ) {
							$state.append( $( '<a target="_blank" rel="noopener noreferrer"></a>' ).attr( 'href', res.data.editUrl ).text( res.data.editLabel ) );
						}
						return;
					}
					$button.removeClass( 'is-busy' ).prop( 'disabled', false );
					$state.addClass( 'is-error' ).text( ( res && res.data && res.data.message ) || i18n.saveError );
				} )
				.fail( function () {
					$button.removeClass( 'is-busy' ).prop( 'disabled', false );
					$state.addClass( 'is-error' ).text( i18n.saveError );
				} );
		} );
	}

	/**
	 * Send a sample of an email through the Settings page's preview handler.
	 */
	function bindEmailSamples() {
		$wz.on( 'click', '[data-wz-email-sample]', function () {
			var $button = $( this );
			var $state  = $button.siblings( '.sscp-wz-inline-status' );

			if ( $button.hasClass( 'is-busy' ) ) {
				return;
			}

			$button.addClass( 'is-busy' ).prop( 'disabled', true );
			$state.removeClass( 'is-error is-success' ).text( i18n.working );

			$.post( cfg.ajaxUrl, {
				action: 'sscp_preview_email',
				nonce: cfg.adminNonce,
				email_id: $button.attr( 'data-wz-email-sample' )
			} )
				.done( function ( res ) {
					var message = res && res.data && res.data.message;
					$state.addClass( res && res.success ? 'is-success' : 'is-error' ).text( message || i18n.saveError );
				} )
				.fail( function () {
					$state.addClass( 'is-error' ).text( i18n.saveError );
				} )
				.always( function () {
					$button.removeClass( 'is-busy' ).prop( 'disabled', false );
				} );
		} );
	}

	/**
	 * Finish screen: add test credit to the admin's own account.
	 */
	function bindTestCredit() {
		$wz.on( 'click', '[data-wz-test-credit]', function () {
			var $button = $( this );
			var $state  = $wz.find( '[data-wz-test-status]' );

			if ( $button.hasClass( 'is-busy' ) ) {
				return;
			}

			$button.addClass( 'is-busy' ).prop( 'disabled', true );
			$state.removeClass( 'is-error' ).text( i18n.working );

			$.post( cfg.ajaxUrl, {
				action: 'sscp_setup_wizard_test_credit',
				nonce: cfg.nonce,
				amount: $( '#sscp-wz-test-amount' ).val()
			} )
				.done( function ( res ) {
					var message = res && res.data && res.data.message;
					$state.toggleClass( 'is-error', ! ( res && res.success ) ).text( message || i18n.saveError );
				} )
				.fail( function ( xhr ) {
					var message = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
					$state.addClass( 'is-error' ).text( message || i18n.saveError );
				} )
				.always( function () {
					$button.removeClass( 'is-busy' ).prop( 'disabled', false );
				} );
		} );
	}

	/* ---------------------------------------------------------------------
	 * Formatting
	 * ------------------------------------------------------------------- */

	function format( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return String( template || '' ).replace( /%(\d+)\$s/g, function ( match, n ) {
			return undefined === args[ n - 1 ] ? match : args[ n - 1 ];
		} );
	}

	/**
	 * Format an amount like wc_price() does for the base currency.
	 *
	 * @param {number} amount Amount.
	 * @return {string}
	 */
	function formatMoney( amount ) {
		var cur      = cfg.currency || {};
		var decimals = parseInt( cur.decimals, 10 );
		decimals     = isNaN( decimals ) ? 2 : decimals;

		var parts = Math.abs( amount ).toFixed( decimals ).split( '.' );
		parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, cur.thousandSep || '' );

		var number = parts.join( cur.decimalSep || '.' );
		var symbol = cur.symbol || '';

		switch ( cur.position ) {
			case 'right':
				return number + symbol;
			case 'left_space':
				return symbol + ' ' + number;
			case 'right_space':
				return number + ' ' + symbol;
			default:
				return symbol + number;
		}
	}
}( jQuery ) );
