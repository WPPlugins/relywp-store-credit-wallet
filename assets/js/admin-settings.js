/**
 * RelyWP Store Credit - admin settings scripts.
 */
( function ( $ ) {
	'use strict';

	$( function () {
		initTabs();
		initSubtabs();
		initCreditSystemGuard();
		initConditionalFields();
		initCreditTypeVisibility();
		initSetupGuide();
		initSwitchTabButtons();
		initColorPickers();
		initImagePickers();
		initVoucherCardPreview();
		initFixedAmounts();
		initBulkDiscounts();
		initConditionalRules();
		initEmailAccordions();
		initEmailPreview();
		initShortcodeCopy();
		initProgressPoller();
		initGiftcardProductGenerator();
		restoreActiveTab();
		initSettingsSearch();
		// Last, so the starting values it records include anything the
		// initialisers above adjusted on load.
		initUnsavedChanges();
	} );

	/**
	 * Live progress bar for background sweeps (e.g. applying expiry to untracked
	 * credit). Generic: driven entirely by data attributes on the element, so it
	 * carries no feature-specific knowledge.
	 */
	function initProgressPoller() {
		var $el = $( '[data-sscp-progress]' ).first();
		if ( ! $el.length || typeof window.sscpSettings === 'undefined' ) {
			return;
		}

		var action = $el.data( 'action' );
		if ( ! action ) {
			return;
		}

		var cfg         = window.sscpSettings;
		var startAction = $el.data( 'start-action' );
		var $bar        = $el.find( '.sscp-progress-bar' );
		var $text       = $el.find( '.sscp-progress-text' );
		var template    = String( $el.data( 'text-template' ) || '' );
		var doneText    = String( $el.data( 'done-text' ) || '' );
		var polling     = false;
		var starting    = false;

		function render( d ) {
			$bar.css( 'width', ( d.active ? d.percent : 100 ) + '%' );

			if ( d.active ) {
				if ( template && d.total ) {
					$text.text(
						template
							.replace( '%done%', Number( d.done ).toLocaleString() )
							.replace( '%total%', Number( d.total ).toLocaleString() )
					);
				}
			} else {
				$bar.addClass( 'is-done' );
				$el.addClass( 'is-complete' );
				if ( doneText ) {
					$text.text( doneText );
				}
			}
		}

		function poll() {
			$.post( cfg.ajaxUrl, { action: action, nonce: cfg.nonce } )
				.done( function ( res ) {
					if ( ! res || ! res.success ) {
						window.setTimeout( poll, 5000 );
						return;
					}
					render( res.data );
					if ( res.data.active ) {
						// Each poll processes a batch server-side, so poll promptly to keep
						// the sync moving (requests are sequential - no overlap).
						window.setTimeout( poll, 900 );
					} else {
						polling = false;
					}
				} )
				.fail( function () {
					window.setTimeout( poll, 5000 );
				} );
		}

		function startPolling() {
			if ( ! polling ) {
				polling = true;
				poll();
			}
		}

		// A sweep is already running when the page loads - start tracking it.
		if ( ! $el.hasClass( 'sscp-hidden' ) ) {
			startPolling();
		}

		// Trigger the sweep from the button without reloading the page.
		$( document ).on( 'click', '[data-sscp-start-sync]', function ( e ) {
			if ( ! startAction ) {
				return; // No AJAX start configured - let the link fall back to a normal request.
			}

			e.preventDefault();

			if ( starting || polling ) {
				return;
			}
			starting = true;

			$.post( cfg.ajaxUrl, { action: startAction, nonce: cfg.nonce } )
				.done( function ( res ) {
					starting = false;
					if ( ! res || ! res.success ) {
						return;
					}
					$( '.sscp-sync-trigger' ).addClass( 'sscp-hidden' );
					$( '.sscp-sync-msg' ).removeClass( 'sscp-hidden' );
					$el.removeClass( 'sscp-hidden' );
					render( res.data );
					if ( res.data.active ) {
						startPolling();
					}
				} )
				.fail( function () {
					starting = false;
				} );
		} );
	}

	/**
	 * Shortcodes tab: copy a shortcode to the clipboard, with a graceful
	 * fallback for browsers/contexts without the async Clipboard API.
	 */
	function initShortcodeCopy() {
		$( document ).on( 'click', '.sscp-copy-shortcode', function ( e ) {
			e.preventDefault();

			var $button = $( this );
			var $target = $( $button.data( 'copy-target' ) );
			var $status = $button.closest( '.sscp-shortcode-field' ).find( '.sscp-copy-status' );
			var copiedText = $button.data( 'copied-text' ) || 'Copied!';
			var errorText = $button.data( 'error-text' ) || 'Copy failed.';

			if ( ! $target.length ) {
				$status.text( errorText );
				return;
			}

			var text = $target.val();

			var showStatus = function ( message ) {
				$status.text( message );
			};

			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( text ).then( function () {
					showStatus( copiedText );
				} ).catch( function () {
					showStatus( errorText );
				} );
				return;
			}

			// Fallback: select the field and use the legacy copy command.
			$target.prop( 'readonly', false );
			if ( $target[ 0 ] && $target[ 0 ].select ) {
				$target[ 0 ].select();
				if ( $target[ 0 ].setSelectionRange ) {
					$target[ 0 ].setSelectionRange( 0, text.length );
				}
			}

			var copied = false;
			try {
				copied = document.execCommand( 'copy' );
			} catch ( err ) {
				copied = false;
			}

			$target.prop( 'readonly', true );
			showStatus( copied ? copiedText : errorText );
		} );
	}

	/**
	 * Vertical tab switching.
	 */
	function initTabs() {
		$( '.sscp-vertical-tabs .nav-tab' ).on( 'click', function ( e ) {
			e.preventDefault();
			var tab = $( this ).data( 'tab' );
			switchToTab( tab );
			scrollToSettingsTop();
		} );
	}

	/**
	 * Scroll back up to the top of the settings area, so a tab opened while
	 * deep in a long page starts from its beginning. No-op when the top of
	 * the settings area is already in view.
	 */
	function scrollToSettingsTop() {
		var $container = $( '.sscp-settings-container' );
		if ( ! $container.length ) {
			return;
		}

		var top = $container.offset().top - 40;
		if ( $( window ).scrollTop() > top ) {
			$( 'html, body' ).animate( { scrollTop: top }, 200 );
		}
	}

	/**
	 * Programmatically switch to a tab.
	 *
	 * @param {string} tab Tab key.
	 */
	function switchToTab( tab ) {
		$( '.sscp-vertical-tabs .nav-tab' ).removeClass( 'nav-tab-active' );
		$( '.sscp-vertical-tabs .nav-tab[data-tab="' + tab + '"]' ).addClass( 'nav-tab-active' );

		$( '.sscp-settings-tab' ).addClass( 'sscp-hidden' );
		$( '.sscp-settings-tab[data-tab="' + tab + '"]' ).removeClass( 'sscp-hidden' );

		// Remember the tab: the hidden field lets the save redirect return
		// here, and the hash keeps the tab across reloads and deep links.
		$( '#sscp-active-tab' ).val( tab );
		if ( window.history && window.history.replaceState ) {
			window.history.replaceState( null, '', '#tab-' + tab );
		}
	}

	// Expose globally for inline callers.
	window.sscpSwitchToTab = switchToTab;

	/**
	 * Reopen the tab named in the URL hash (#tab-<key>). Both the post-save
	 * redirect and page reloads land here with the last active tab.
	 */
	function restoreActiveTab() {
		var hash = String( window.location.hash || '' );
		if ( 0 !== hash.indexOf( '#tab-' ) ) {
			return;
		}

		var tab = hash.substring( 5 ).replace( /[^a-z0-9_-]/g, '' );
		var $nav = $( '.sscp-vertical-tabs .nav-tab[data-tab="' + tab + '"]' );

		// Only restore tabs that exist and are currently available (a tab can
		// be hidden when its credit type is disabled).
		if ( $nav.length && ! $nav.hasClass( 'sscp-hidden' ) ) {
			switchToTab( tab );
		}
	}

	/**
	 * Sub-tab switching inside a tab (e.g. Dashboard Customisation).
	 */
	function initSubtabs() {
		$( '.sscp-subtabs' ).each( function () {
			var $wrap = $( this );

			$wrap.on( 'click', '.sscp-subtab', function () {
				var key = $( this ).data( 'subtab' );

				$wrap.find( '.sscp-subtab' ).removeClass( 'is-active' );
				$( this ).addClass( 'is-active' );

				$wrap.find( '.sscp-subtab-panel' ).each( function () {
					$( this ).toggleClass( 'sscp-hidden', $( this ).data( 'subtab' ) !== key );
				} );
			} );
		} );

		// A sub-tab can be hidden by the conditional engine while it is the one
		// open (its feature was just switched off), which would leave its panel
		// showing under no tab. Fall back to the first sub-tab still available.
		// Delegated, so it runs after the engine's handlers on the input itself.
		$( '#sscp-settings-form' ).on( 'change', function () {
			$( '.sscp-subtabs' ).each( function () {
				var $wrap = $( this );
				var $active = $wrap.find( '.sscp-subtab.is-active' );

				if ( $active.length && $active.hasClass( 'sscp-hidden' ) ) {
					$wrap.find( '.sscp-subtab' ).not( '.sscp-hidden' ).first().trigger( 'click' );
				}
			} );
		} );
	}

	/* ---------------------------------------------------------------------
	 * Conditional visibility
	 *
	 * Every show/hide rule on the settings page is a condition string: a
	 * space-separated list in which every term must pass for the element to be
	 * shown. Alternatives within a term are separated by "|" and any one of them
	 * passing is enough - so space is AND, pipe is OR. A condition is one of:
	 *
	 *   toggle:<key>            the named checkbox is ticked
	 *   !toggle:<key>           the named checkbox is not ticked
	 *   credit:<requirement>    account | voucher | both | any | account_only | voucher_only
	 *   select:<key>=<value>    the named select currently equals <value>
	 *   delivery:<key>=<value>  the delivery setting resolves to <value>
	 *
	 * A control that is not on the page - a PRO-only toggle in the free build -
	 * counts as off, so any condition naming it fails. This mirrors
	 * sscp_show_when_met() in PHP, which renders the same state on load.
	 *
	 * data-toggle-input, data-toggle-input-off, data-show-when-select and
	 * data-show-when-delivery are shorthands for a single condition;
	 * data-sscp-show-when takes the full form, for anything that depends on
	 * more than one setting.
	 * ------------------------------------------------------------------ */

	/**
	 * One of the master credit-type toggles.
	 *
	 * @param {string} which account|voucher.
	 * @return {jQuery}
	 */
	function creditToggle( which ) {
		return $( 'input[name="enable_' + which + '_credit"]' );
	}

	/**
	 * Whether the enabled credit types satisfy a requirement.
	 *
	 * @param {string} requires account|voucher|both|any|account_only|voucher_only.
	 * @return {boolean}
	 */
	function creditRequirementMet( requires ) {
		var accountOn = true === creditToggle( 'account' ).prop( 'checked' );
		var voucherOn = true === creditToggle( 'voucher' ).prop( 'checked' );

		switch ( requires ) {
			case 'account':
				return accountOn;
			case 'voucher':
				return voucherOn;
			case 'both':
				return accountOn && voucherOn;
			case 'any':
				return accountOn || voucherOn;
			case 'account_only':
				return accountOn && ! voucherOn;
			case 'voucher_only':
				return voucherOn && ! accountOn;
			default:
				return true;
		}
	}

	/**
	 * The credit type a delivery setting resolves to right now.
	 *
	 * The controlling select is only offered while both credit systems are on;
	 * with a single system enabled the delivery is forced to that system, which
	 * is what the runtime resolvers do. Mirrors sscp_effective_delivery_setting().
	 *
	 * @param {string} key Delivery setting key.
	 * @return {string} account|voucher.
	 */
	function effectiveDelivery( key ) {
		if ( creditRequirementMet( 'account_only' ) ) {
			return 'account';
		}
		if ( creditRequirementMet( 'voucher_only' ) ) {
			return 'voucher';
		}
		return 'voucher' === String( $( '[name="' + key + '"]' ).val() ) ? 'voucher' : 'account';
	}

	/**
	 * Split a "<key>=<value>" condition payload on its first equals sign.
	 *
	 * @param {string} payload Condition payload.
	 * @return {Array} [ key, value ]
	 */
	function conditionPair( payload ) {
		var at = payload.indexOf( '=' );
		return -1 === at
			? [ payload, '' ]
			: [ payload.substring( 0, at ), payload.substring( at + 1 ) ];
	}

	/**
	 * Whether a single condition currently passes.
	 *
	 * @param {string} condition Condition string.
	 * @return {boolean}
	 */
	function conditionMet( condition ) {
		var negate = 0 === condition.indexOf( '!' );
		var body = negate ? condition.substring( 1 ) : condition;
		var at = body.indexOf( ':' );
		var kind = -1 === at ? body : body.substring( 0, at );
		var payload = -1 === at ? '' : body.substring( at + 1 );
		var pair;
		var met;

		switch ( kind ) {
			case 'toggle':
				met = true === $( 'input[name="' + payload + '"]' ).prop( 'checked' );
				break;
			case 'credit':
				met = creditRequirementMet( payload );
				break;
			case 'select':
				pair = conditionPair( payload );
				met = String( $( '[name="' + pair[ 0 ] + '"]' ).val() ) === pair[ 1 ];
				break;
			case 'delivery':
				pair = conditionPair( payload );
				met = effectiveDelivery( pair[ 0 ] ) === pair[ 1 ];
				break;
			default:
				met = true;
		}

		return negate ? ! met : met;
	}

	/**
	 * The inputs whose changes can flip a condition.
	 *
	 * @param {string} condition Condition string.
	 * @return {jQuery}
	 */
	function conditionInputs( condition ) {
		var body = 0 === condition.indexOf( '!' ) ? condition.substring( 1 ) : condition;
		var at = body.indexOf( ':' );
		var kind = -1 === at ? body : body.substring( 0, at );
		var payload = -1 === at ? '' : body.substring( at + 1 );
		var masters = creditToggle( 'account' ).add( creditToggle( 'voucher' ) );

		switch ( kind ) {
			case 'toggle':
				return $( 'input[name="' + payload + '"]' );
			case 'credit':
				return masters;
			case 'select':
				return $( '[name="' + conditionPair( payload )[ 0 ] + '"]' );
			case 'delivery':
				// The stored preference only applies while both systems are on,
				// so the masters matter as much as the select itself.
				return $( '[name="' + conditionPair( payload )[ 0 ] + '"]' ).add( masters );
		}

		return $();
	}

	/**
	 * Parse a condition string into AND terms, each a list of OR alternatives.
	 *
	 * @param {string} value Raw attribute value.
	 * @return {Array} Array of alternative arrays.
	 */
	function parseConditions( value ) {
		var terms = [];

		$.each( String( value || '' ).split( /\s+/ ), function ( i, term ) {
			if ( '' !== term ) {
				terms.push( term.split( '|' ) );
			}
		} );

		return terms;
	}

	/**
	 * Whether at least one alternative in a term passes.
	 *
	 * @param {Array} alternatives Condition strings.
	 * @return {boolean}
	 */
	function termMet( alternatives ) {
		var met = false;

		$.each( alternatives, function ( i, condition ) {
			if ( conditionMet( condition ) ) {
				met = true;
				return false;
			}
		} );

		return met;
	}

	/**
	 * Keep an element in sync with a parsed condition string.
	 *
	 * @param {Array}    terms AND terms, as returned by parseConditions().
	 * @param {Function} apply Receives true while every term passes.
	 */
	function bindConditions( terms, apply ) {
		var $inputs = $();

		$.each( terms, function ( i, alternatives ) {
			$.each( alternatives, function ( j, condition ) {
				$inputs = $inputs.add( conditionInputs( condition ) );
			} );
		} );

		var update = function () {
			var met = true;

			$.each( terms, function ( i, alternatives ) {
				if ( ! termMet( alternatives ) ) {
					met = false;
					return false;
				}
			} );

			apply( met );
		};

		$inputs.on( 'change', update );
		update();
	}

	/**
	 * Show/hide every setting block whose visibility depends on other settings.
	 */
	function initConditionalFields() {
		var hide = function ( $el ) {
			return function ( met ) {
				$el.toggleClass( 'sscp-hidden', ! met );
			};
		};

		$( '[data-toggle-input]' ).each( function () {
			var $el = $( this );
			bindConditions( parseConditions( 'toggle:' + $el.attr( 'data-toggle-input' ) ), hide( $el ) );
		} );

		// Inverse of the above: blocks shown only while the named toggle is OFF
		// (e.g. a warning that appears when the user unchecks an enabled option).
		$( '[data-toggle-input-off]' ).each( function () {
			var $el = $( this );
			bindConditions( parseConditions( '!toggle:' + $el.attr( 'data-toggle-input-off' ) ), hide( $el ) );
		} );

		$( '[data-show-when-select]' ).each( function () {
			var $el = $( this );
			bindConditions(
				parseConditions( 'select:' + $el.attr( 'data-show-when-select' ) + '=' + $el.attr( 'data-show-when-value' ) ),
				hide( $el )
			);
		} );

		$( '[data-show-when-delivery]' ).each( function () {
			var $el = $( this );
			bindConditions(
				parseConditions( 'delivery:' + $el.attr( 'data-show-when-delivery' ) + '=' + $el.attr( 'data-show-when-delivery-value' ) ),
				hide( $el )
			);
		} );

		// Compound rules - anything depending on more than one setting.
		$( '[data-sscp-show-when]' ).each( function () {
			var $el = $( this );

			// An <option> cannot be hidden reliably across browsers, so an
			// unavailable choice is disabled instead. That also keeps a stored
			// value readable while the feature behind it is switched off.
			var apply = $el.is( 'option' )
				? function ( met ) {
					$el.prop( 'disabled', ! met );
				}
				: hide( $el );

			bindConditions( parseConditions( $el.attr( 'data-sscp-show-when' ) ), apply );
		} );
	}

	/**
	 * Keep at least one credit system enabled.
	 *
	 * A store with both Account Balance and Credit Vouchers off has nowhere to
	 * put store credit, so turning off the last enabled one switches the store
	 * over to the other instead of leaving it with neither.
	 *
	 * Bound before the other credit-type listeners so the swap lands before
	 * anything reacts to the momentary both-off state.
	 */
	function initCreditSystemGuard() {
		var $account = $( 'input[name="enable_account_credit"]' );
		var $voucher = $( 'input[name="enable_voucher_credit"]' );

		if ( ! $account.length || ! $voucher.length ) {
			return;
		}

		var guard = function ( $other ) {
			return function () {
				if ( $account.prop( 'checked' ) || $voucher.prop( 'checked' ) ) {
					return;
				}

				$other.prop( 'checked', true ).trigger( 'change' );
			};
		};

		$account.on( 'change', guard( $voucher ) );
		$voucher.on( 'change', guard( $account ) );
	}

	/**
	 * Fixed voucher purchase amounts repeater (add / remove rows).
	 */
	function initFixedAmounts() {
		var $container = $( '#sscp-fixed-amounts' );
		if ( ! $container.length ) {
			return;
		}

		var $rows = $container.find( '.sscp-fixed-amounts-rows' );
		var index = $rows.find( '.sscp-fixed-amount-row' ).length;

		$container.on( 'click', '.sscp-add-fixed-amount', function () {
			var template = $( '#sscp-fixed-amount-template' ).html();
			if ( ! template ) {
				return;
			}
			var html = template.replace( /__INDEX__/g, index );
			$rows.append( $.trim( html ) );
			index++;
		} );

		$container.on( 'click', '.sscp-remove-fixed-amount', function () {
			$( this ).closest( '.sscp-fixed-amount-row' ).remove();
		} );
	}

	/**
	 * Bulk credit discount tiers repeater (PRO).
	 *
	 * Adds/removes tier rows and toggles the currency/percentage affix on the
	 * discount value field depending on the selected discount type.
	 */
	function initBulkDiscounts() {
		var $container = $( '#sscp-bulk-tiers' );
		if ( ! $container.length ) {
			return;
		}

		var $rows = $container.find( '.sscp-bulk-tiers-rows' );
		var index = $rows.find( '.sscp-bulk-tier-row' ).length;

		var syncAffix = function ( $select ) {
			var $value = $select.closest( '.sscp-bulk-tier-row' ).find( '.sscp-bulk-tier-value' );
			var isFixed = 'fixed' === String( $select.val() );
			$value.toggleClass( 'is-fixed', isFixed ).toggleClass( 'is-percent', ! isFixed );
		};

		$container.on( 'click', '.sscp-add-bulk-tier', function () {
			var template = $( '#sscp-bulk-tier-template' ).html();
			if ( ! template ) {
				return;
			}
			var html = template.replace( /__INDEX__/g, index );
			var $row = $( $.trim( html ) );
			$rows.append( $row );
			syncAffix( $row.find( '.sscp-bulk-tier-type-select' ) );
			index++;
		} );

		$container.on( 'click', '.sscp-remove-bulk-tier', function () {
			$( this ).closest( '.sscp-bulk-tier-row' ).remove();
		} );

		$container.on( 'change', '.sscp-bulk-tier-type-select', function () {
			syncAffix( $( this ) );
		} );

		// Initialise affixes for any server-rendered rows.
		$container.find( '.sscp-bulk-tier-type-select' ).each( function () {
			syncAffix( $( this ) );
		} );
	}

	/**
	 * Show/hide tabs and sections based on which credit systems are enabled.
	 *
	 * Elements opt in with a data-requires-credit attribute whose value is one
	 * of: account, voucher, both, any, account_only, voucher_only. When the
	 * required system(s) are not enabled the element gets the sscp-hidden class.
	 *
	 * Handled separately from the generic engine because sidebar tabs, tab
	 * panels, notices and dimmed blocks each react differently to an unmet
	 * requirement.
	 */
	function initCreditTypeVisibility() {
		var $masters = creditToggle( 'account' ).add( creditToggle( 'voucher' ) );

		// Nothing to do if the master toggles are not present on the page.
		if ( ! $masters.length ) {
			return;
		}

		var update = function () {
			$( '[data-requires-credit]' ).each( function () {
				var $el = $( this );
				var met = creditRequirementMet( $el.attr( 'data-requires-credit' ) );

				// Tab content panels are shown/hidden by switchToTab based on
				// the active tab. Here we only force-hide them when their
				// required credit type is off; we never un-hide them, otherwise
				// inactive panels would appear alongside the active tab.
				if ( $el.hasClass( 'sscp-settings-tab' ) ) {
					if ( ! met ) {
						$el.addClass( 'sscp-hidden' );
					}
					return;
				}

				$el.toggleClass( 'sscp-hidden', ! met );
			} );

			// Notices that appear only when a required credit type is off.
			$( '[data-requires-credit-notice]' ).each( function () {
				var $el = $( this );
				$el.toggleClass( 'sscp-hidden', creditRequirementMet( $el.attr( 'data-requires-credit-notice' ) ) );
			} );

			// Settings blocks that get dimmed and disabled when a required
			// credit type is off, without being fully hidden.
			$( '[data-requires-credit-disable]' ).each( function () {
				var $el = $( this );
				var met = creditRequirementMet( $el.attr( 'data-requires-credit-disable' ) );

				$el.toggleClass( 'sscp-is-disabled', ! met );
				$el.find( 'input, select, textarea, button' ).prop( 'disabled', ! met );
			} );

			// If the active tab became hidden, fall back to General.
			var $activeNav = $( '.sscp-vertical-tabs .nav-tab-active' );
			if ( $activeNav.length && $activeNav.hasClass( 'sscp-hidden' ) ) {
				switchToTab( 'general' );
			}
		};

		$masters.on( 'change', update );
		update();
	}

	/**
	 * Hide the quick setup guide via AJAX.
	 */
	function initSetupGuide() {
		$( '#sscp-hide-setup-guide' ).on( 'click', function () {
			var $guide = $( '#sscp-setup-guide' );
			$.post( window.sscpSettings.ajaxUrl, {
				action: 'sscp_hide_setup_guide',
				nonce: window.sscpSettings.nonce
			} ).always( function () {
				$guide.slideUp( 200, function () {
					$guide.remove();
				} );
			} );
		} );
	}

	/**
	 * Buttons that jump to a tab.
	 */
	function initSwitchTabButtons() {
		$( document ).on( 'click', '.sscp-switch-tab', function ( e ) {
			e.preventDefault();
			var tab = $( this ).data( 'target-tab' );
			if ( tab ) {
				switchToTab( tab );
				$( 'html, body' ).animate( { scrollTop: $( '.sscp-settings-container' ).offset().top - 40 }, 300 );
			}
		} );
	}

	/**
	 * Initialise WP color pickers.
	 */
	function initColorPickers() {
		if ( $.fn.wpColorPicker ) {
			$( '.sscp-color-field' ).wpColorPicker( {
				change: function () {
					// Defer so the input value is updated before we read it.
					setTimeout( function () {
						$( document ).trigger( 'sscp:cardchange' );
					}, 30 );
				},
				clear: function () {
					setTimeout( function () {
						$( document ).trigger( 'sscp:cardchange' );
					}, 30 );
				}
			} );
		}
	}

	/**
	 * Image picker buttons (media library) for image-type settings.
	 */
	function initImagePickers() {
		$( document ).on( 'click', '.sscp-image-select', function ( e ) {
			e.preventDefault();
			var $field = $( this ).closest( '.sscp-field-image' ).find( '.sscp-image-url' );

			if ( ! window.wp || ! window.wp.media ) {
				return;
			}

			var frame = window.wp.media( {
				title: 'Select or upload an image',
				button: { text: 'Use this image' },
				multiple: false
			} );

			frame.on( 'select', function () {
				var attachment = frame.state().get( 'selection' ).first().toJSON();
				$field.val( attachment.url ).trigger( 'change' );
				$( document ).trigger( 'sscp:cardchange' );
			} );

			frame.open();
		} );

		$( document ).on( 'click', '.sscp-image-clear', function ( e ) {
			e.preventDefault();
			$( this ).closest( '.sscp-field-image' ).find( '.sscp-image-url' ).val( '' ).trigger( 'change' );
			$( document ).trigger( 'sscp:cardchange' );
		} );
	}

	/**
	 * Live preview + dependent fields for the voucher gift-card builder.
	 */
	function initVoucherCardPreview() {
		var $preview = $( '#sscp-voucher-card-preview' );
		if ( ! $preview.length || ! window.sscpBuildVoucherCardSVG ) {
			return;
		}

		var val = function ( name ) {
			var $f = $( '[name="' + name + '"]' );
			if ( $f.attr( 'type' ) === 'checkbox' ) {
				return $f.prop( 'checked' ) ? 1 : 0;
			}
			return $f.val();
		};

		var syncBgFields = function () {
			var type = val( 'voucher_card_bg_type' );
			$( '.sscp-card-bg-field' ).each( function () {
				var show = String( $( this ).data( 'bg-show' ) ).split( ' ' );
				$( this ).toggle( show.indexOf( type ) !== -1 );
			} );
		};

		var render = function () {
			syncBgFields();
			var svg = window.sscpBuildVoucherCardSVG( {
				template: val( 'voucher_card_template' ),
				title: val( 'voucher_card_title' ),
				showTitle: val( 'voucher_card_show_title' ),
				showStore: val( 'voucher_card_show_store' ),
				storeName: ( window.sscpSettings && window.sscpSettings.storeName ) || '',
				bgType: val( 'voucher_card_bg_type' ),
				bgColor: val( 'voucher_card_bg_color' ),
				bgColor2: val( 'voucher_card_bg_color2' ),
				pattern: val( 'voucher_card_pattern' ),
				bgImage: val( 'voucher_card_bg_image' ),
				logo: val( 'voucher_card_logo' ),
				logoPos: val( 'voucher_card_logo_pos' ),
				textColor: val( 'voucher_card_text_color' ),
				accentColor: val( 'voucher_card_accent_color' ),
				amountPos: val( 'voucher_card_amount_pos' ),
				codePos: val( 'voucher_card_code_pos' ),
				amountSize: val( 'voucher_card_amount_size' ),
				codeSize: val( 'voucher_card_code_size' )
			} );
			$preview.html( svg );
		};

		// Re-render on any card field change.
		$( document ).on(
			'change input',
			'[name^="voucher_card_"]',
			render
		);
		$( document ).on( 'sscp:cardchange', render );

		render();
	}

	/**
	 * Conditional rules repeater (PRO).
	 */
	function initConditionalRules() {
		var $container = $( '#sscp-conditional-rules' );
		if ( ! $container.length ) {
			return;
		}

		var index = $container.find( '.sscp-rule-row' ).length;

		$( '#sscp-add-rule' ).on( 'click', function () {
			var template = $( '#sscp-rule-template' ).html();
			if ( ! template ) {
				return;
			}
			var html = template.replace( /__INDEX__/g, index );
			var $row = $( html );
			$container.append( $row );
			syncRuleRow( $row );
			index++;
		} );

		$container.on( 'click', '.sscp-remove-rule', function () {
			$( this ).closest( '.sscp-rule-row' ).remove();
		} );

		// Context changes which actions are available.
		$container.on( 'change', '.sscp-rule-context', function () {
			rebuildActionOptions( $( this ).closest( '.sscp-rule-row' ) );
			syncActionValue( $( this ).closest( '.sscp-rule-row' ) );
			syncActionNote( $( this ).closest( '.sscp-rule-row' ) );
		} );

		// Condition changes which value control + operators are shown.
		$container.on( 'change', '.sscp-rule-condition', function () {
			syncConditionFields( $( this ).closest( '.sscp-rule-row' ) );
			syncConditionNote( $( this ).closest( '.sscp-rule-row' ) );
		} );

		// Action changes the value control (percent / amount / hidden).
		$container.on( 'change', '.sscp-rule-action', function () {
			syncActionValue( $( this ).closest( '.sscp-rule-row' ) );
			syncActionNote( $( this ).closest( '.sscp-rule-row' ) );
		} );

		// Searchable value picker.
		bindRuleValuePicker( $container );

		// Initialise any server-rendered rows (placeholders + suffixes).
		$container.find( '.sscp-rule-row' ).each( function () {
			syncConditionFields( $( this ) );
			syncActionValue( $( this ) );
			syncActionNote( $( this ) );
			syncConditionNote( $( this ) );
		} );
	}

	/**
	 * Rule schema config localised from PHP.
	 *
	 * @return {Object}
	 */
	function ruleConfig() {
		return ( window.sscpSettings && window.sscpSettings.rules ) || {};
	}

	/**
	 * Initialise a freshly added rule row.
	 *
	 * @param {jQuery} $row Row element.
	 */
	function syncRuleRow( $row ) {
		rebuildActionOptions( $row );
		syncConditionFields( $row );
		syncActionValue( $row );
		syncActionNote( $row );
		syncConditionNote( $row );
	}

	/**
	 * Rebuild the action <select> options based on the selected context.
	 *
	 * @param {jQuery} $row Row element.
	 */
	function rebuildActionOptions( $row ) {
		var cfg = ruleConfig();
		if ( ! cfg.actions ) {
			return;
		}

		var context = $row.find( '.sscp-rule-context' ).val();
		var actions = cfg.actions[ context ] || {};
		var $action = $row.find( '.sscp-rule-action' );
		var current = $action.val();
		var html = '';
		var first = '';

		$.each( actions, function ( value, label ) {
			if ( ! first ) {
				first = value;
			}
			html += '<option value="' + value + '">' + label + '</option>';
		} );

		$action.html( html );

		// Keep the selection if still valid, otherwise fall back to the first.
		if ( actions[ current ] ) {
			$action.val( current );
		} else {
			$action.val( first );
		}
	}

	/**
	 * Show/hide the operator, value picker and threshold based on the condition.
	 *
	 * @param {jQuery} $row Row element.
	 */
	function syncConditionFields( $row ) {
		var cfg = ruleConfig();
		var condition = $row.find( '.sscp-rule-condition' ).val();
		var valueConds = cfg.valueConditions || [ 'product', 'category', 'role', 'customer', 'payment' ];
		var isValue = $.inArray( condition, valueConds ) !== -1;
		var isThreshold = condition === 'subtotal' || condition === 'quantity';

		var $operatorWrap = $row.find( '.sscp-rule-operator-wrap' );
		var $valuesWrap = $row.find( '.sscp-rule-values-wrap' );
		var $thresholdWrap = $row.find( '.sscp-rule-threshold-wrap' );

		$operatorWrap.toggle( isValue || isThreshold );
		$valuesWrap.toggle( isValue );
		$thresholdWrap.toggle( isThreshold );

		// Rebuild operator options to match the condition family.
		var ops = ( cfg.operators && ( isThreshold ? cfg.operators.threshold : cfg.operators.list ) ) || {};
		if ( isValue || isThreshold ) {
			var $operator = $row.find( '.sscp-rule-operator' );
			var current = $operator.val();
			var html = '';
			var first = '';
			$.each( ops, function ( value, label ) {
				if ( ! first ) {
					first = value;
				}
				html += '<option value="' + value + '">' + label + '</option>';
			} );
			$operator.html( html );
			$operator.val( ops[ current ] ? current : first );
		}

		// Re-target the picker to the new condition type and clear stale chips.
		if ( isValue ) {
			var $picker = $valuesWrap.find( '.sscp-rule-picker' );
			if ( $picker.data( 'type' ) !== condition ) {
				$picker.data( 'type', condition );
				$picker.attr( 'data-type', condition );
				$picker.find( '.sscp-picker-chips' ).empty();
				var $search = $picker.find( '.sscp-picker-search' );
				var ph = $search.data( 'placeholder-' + condition );
				if ( ph ) {
					$search.attr( 'placeholder', ph );
				}
				$picker.find( '.sscp-picker-results' ).empty().attr( 'hidden', true );
			}
		}

		// Threshold label.
		if ( isThreshold ) {
			var labels = cfg.i18n || {};
			var text = condition === 'quantity' ? ( labels.items || 'Items' ) : ( labels.amount || 'Amount' );
			$thresholdWrap.find( '.sscp-rule-threshold-label' ).text( text );
		}
	}

	/**
	 * Show/hide and re-label the action value field based on the action.
	 *
	 * @param {jQuery} $row Row element.
	 */
	function syncActionValue( $row ) {
		var cfg = ruleConfig();
		var action = $row.find( '.sscp-rule-action' ).val();
		var valueless = cfg.valuelessActions || [ 'no_earn', 'block' ];
		var percent = cfg.percentActions || [ 'set_rate', 'max_percent' ];

		var $wrap = $row.find( '.sscp-rule-action-value-wrap' );
		var isValueless = $.inArray( action, valueless ) !== -1;

		$wrap.toggle( ! isValueless );

		if ( isValueless ) {
			return;
		}

		var suffix;
		if ( $.inArray( action, percent ) !== -1 ) {
			suffix = '%';
		} else if ( action === 'multiply' ) {
			suffix = '\u00d7';
		} else {
			suffix = cfg.currencySymbol || '';
		}
		$wrap.find( '.sscp-rule-action-suffix' ).text( suffix );
	}

	/**
	 * Update the explanatory note describing what the selected action affects.
	 *
	 * @param {jQuery} $row Row element.
	 */
	function syncActionNote( $row ) {
		var cfg = ruleConfig();
		var notes = cfg.actionNotes || {};
		var context = $row.find( '.sscp-rule-context' ).val();
		var action = $row.find( '.sscp-rule-action' ).val();
		var contextNotes = notes[ context ] || {};
		var text = contextNotes[ action ] || '';
		$row.find( '.sscp-rule-action-note-text' ).text( text );
		$row.find( '.sscp-rule-action-note' ).toggle( !! text );
	}

	/**
	 * Update the explanatory note describing what the selected condition matches.
	 *
	 * @param {jQuery} $row Row element.
	 */
	function syncConditionNote( $row ) {
		var cfg = ruleConfig();
		var notes = cfg.conditionNotes || {};
		var condition = $row.find( '.sscp-rule-condition' ).val();
		var text = notes[ condition ] || '';
		$row.find( '.sscp-rule-condition-note-text' ).text( text );
		$row.find( '.sscp-rule-condition-note' ).toggle( !! text );
	}

	/**
	 * Bind the searchable value picker behaviour to the rules container.
	 *
	 * @param {jQuery} $container Rules container.
	 */
	function bindRuleValuePicker( $container ) {
		var searchTimer = null;

		// Remove a chip.
		$container.on( 'click', '.sscp-picker-remove', function () {
			$( this ).closest( '.sscp-picker-chip' ).remove();
		} );

		// Type to search (debounced).
		$container.on( 'input', '.sscp-picker-search', function () {
			var $search = $( this );
			var $picker = $search.closest( '.sscp-rule-picker' );
			var term = $.trim( $search.val() );

			window.clearTimeout( searchTimer );

			if ( term.length < 1 ) {
				$picker.find( '.sscp-picker-results' ).empty().attr( 'hidden', true );
				return;
			}

			searchTimer = window.setTimeout( function () {
				runPickerSearch( $picker, term );
			}, 250 );
		} );

		// Choose a result.
		$container.on( 'click', '.sscp-picker-result', function () {
			var $result = $( this );
			var $picker = $result.closest( '.sscp-rule-picker' );
			addPickerChip( $picker, String( $result.data( 'id' ) ), $result.text() );
			$picker.find( '.sscp-picker-search' ).val( '' ).trigger( 'focus' );
			$picker.find( '.sscp-picker-results' ).empty().attr( 'hidden', true );
		} );

		// Close results when clicking away.
		$( document ).on( 'click.sscpPicker', function ( e ) {
			if ( ! $( e.target ).closest( '.sscp-rule-picker' ).length ) {
				$container.find( '.sscp-picker-results' ).empty().attr( 'hidden', true );
			}
		} );
	}

	/**
	 * Run the AJAX search for a picker and render the results.
	 *
	 * @param {jQuery} $picker Picker element.
	 * @param {string} term    Search term.
	 */
	function runPickerSearch( $picker, term ) {
		var cfg = ruleConfig();
		var i18n = cfg.i18n || {};
		var type = $picker.attr( 'data-type' );
		var $results = $picker.find( '.sscp-picker-results' );

		$results.html( '<div class="sscp-picker-note">' + ( i18n.searching || 'Searching…' ) + '</div>' ).removeAttr( 'hidden' );

		$.post( window.sscpSettings.ajaxUrl, {
			action: 'sscp_search_rule_values',
			nonce: window.sscpSettings.nonce,
			type: type,
			term: term
		} ).done( function ( response ) {
			if ( ! response || ! response.success || ! response.data.results.length ) {
				$results.html( '<div class="sscp-picker-note">' + ( i18n.noResults || 'No matches found' ) + '</div>' );
				return;
			}

			var selected = pickerSelectedIds( $picker );
			var html = '';
			$.each( response.data.results, function ( i, item ) {
				if ( $.inArray( String( item.id ), selected ) !== -1 ) {
					return;
				}
				html += '<button type="button" class="sscp-picker-result" data-id="' + escapeHtml( item.id ) + '">' + escapeHtml( item.text ) + '</button>';
			} );

			$results.html( html || '<div class="sscp-picker-note">' + ( i18n.noResults || 'No matches found' ) + '</div>' );
		} ).fail( function () {
			$results.html( '<div class="sscp-picker-note">' + ( i18n.noResults || 'No matches found' ) + '</div>' );
		} );
	}

	/**
	 * The IDs currently selected in a picker.
	 *
	 * @param {jQuery} $picker Picker element.
	 * @return {Array}
	 */
	function pickerSelectedIds( $picker ) {
		var ids = [];
		$picker.find( '.sscp-picker-chip' ).each( function () {
			ids.push( String( $( this ).data( 'id' ) ) );
		} );
		return ids;
	}

	/**
	 * Add a chip (and its hidden input) to a picker.
	 *
	 * @param {jQuery} $picker Picker element.
	 * @param {string} id      Value identifier.
	 * @param {string} text    Display label.
	 */
	function addPickerChip( $picker, id, text ) {
		if ( $.inArray( id, pickerSelectedIds( $picker ) ) !== -1 ) {
			return;
		}

		var name = $picker.attr( 'data-name' );
		var $chip = $(
			'<span class="sscp-picker-chip">' +
				'<span class="sscp-picker-chip-text"></span>' +
				'<button type="button" class="sscp-picker-remove" aria-label="Remove">\u00d7</button>' +
				'<input type="hidden" />' +
			'</span>'
		);

		$chip.attr( 'data-id', id );
		$chip.find( '.sscp-picker-chip-text' ).text( text );
		$chip.find( 'input' ).attr( 'name', name ).val( id );

		$picker.find( '.sscp-picker-chips' ).append( $chip );
	}

	/**
	 * Escape a string for safe insertion as HTML.
	 *
	 * @param {string} str Raw string.
	 * @return {string}
	 */
	function escapeHtml( str ) {
		return String( str ).replace( /[&<>"']/g, function ( c ) {
			return {
				'&': '&amp;',
				'<': '&lt;',
				'>': '&gt;',
				'"': '&quot;',
				"'": '&#39;'
			}[ c ];
		} );
	}

	/**
	 * Email notification accordions.
	 *
	 * Each email is a collapsed card; clicking the header expands it. The
	 * TinyMCE editor for an email is initialised only on first open, so the
	 * tab does not start nine editor instances on page load.
	 */
	function initEmailAccordions() {
		if ( ! $( '.sscp-email-accordion' ).length ) {
			return;
		}

		function initLazyEditors( $body ) {
			$body.find( 'textarea.sscp-lazy-editor' ).each( function () {
				var id = this.id;
				if ( ! id || ! window.wp || ! window.wp.editor || ! window.wp.editor.initialize ) {
					return;
				}
				window.wp.editor.initialize( id, {
					tinymce: {
						wpautop: true,
						menubar: false,
						toolbar1: 'bold,italic,underline,bullist,numlist,link,unlink,undo,redo'
					},
					quicktags: true,
					mediaButtons: false
				} );
			} );
		}

		function toggleAccordion( $accordion ) {
			var open = ! $accordion.hasClass( 'is-open' );
			var $body = $accordion.find( '.sscp-email-accordion-body' ).first();

			$accordion.toggleClass( 'is-open', open );
			$body.toggleClass( 'sscp-hidden', ! open );
			$accordion.find( '.sscp-email-accordion-header' ).attr( 'aria-expanded', open ? 'true' : 'false' );

			if ( open && ! $accordion.data( 'editorsReady' ) ) {
				$accordion.data( 'editorsReady', true );
				initLazyEditors( $body );
			}
		}

		$( document ).on( 'click', '.sscp-email-accordion-header', function ( e ) {
			// The enable switch sits inside the header: let it toggle the
			// email without expanding or collapsing the card.
			if ( $( e.target ).closest( '.sscp-email-accordion-switch' ).length ) {
				return;
			}
			toggleAccordion( $( this ).closest( '.sscp-email-accordion' ) );
		} );

		$( document ).on( 'keydown', '.sscp-email-accordion-header', function ( e ) {
			if ( ( 13 === e.which || 32 === e.which ) && ! $( e.target ).closest( '.sscp-email-accordion-switch' ).length ) {
				e.preventDefault();
				toggleAccordion( $( this ).closest( '.sscp-email-accordion' ) );
			}
		} );

		// Editors write their content back to the underlying textareas before
		// the settings form submits.
		$( '#sscp-settings-form' ).on( 'submit', function () {
			if ( window.tinyMCE ) {
				window.tinyMCE.triggerSave();
			}
		} );
	}

	/**
	 * Send a preview/test email for the clicked email block.
	 */
	function initEmailPreview() {
		$( document ).on( 'click', '.sscp-preview-email', function () {
			var $button = $( this );
			var $status = $button.siblings( '.sscp-preview-email-status' );
			var emailId = $button.data( 'email-id' );
			var subjectField = $button.data( 'subject-field' );
			var bodyField = $button.data( 'body-field' );

			var subject = $( 'input[name="' + subjectField + '"]' ).val() || '';
			var body = '';

			if ( window.tinyMCE && window.tinyMCE.get( bodyField ) && ! window.tinyMCE.get( bodyField ).isHidden() ) {
				body = window.tinyMCE.get( bodyField ).getContent();
			} else {
				body = $( '#' + bodyField ).val() || '';
			}

			$button.prop( 'disabled', true );
			$status.removeClass( 'sscp-error sscp-success' ).text( '\u2026' );

			$.post( window.sscpSettings.ajaxUrl, {
				action: 'sscp_preview_email',
				nonce: window.sscpSettings.nonce,
				email_id: emailId,
				subject: subject,
				body: body
			} ).done( function ( response ) {
				if ( response && response.success ) {
					$status.addClass( 'sscp-success' ).text( response.data.message );
				} else {
					$status.addClass( 'sscp-error' ).text( ( response && response.data && response.data.message ) || 'Error' );
				}
			} ).fail( function () {
				$status.addClass( 'sscp-error' ).text( 'Error' );
			} ).always( function () {
				$button.prop( 'disabled', false );
			} );
		} );
	}

	/**
	 * Store credit product quick generator: toggle the form, reveal the fields
	 * relevant to the chosen amount mode, and create a draft product via AJAX.
	 */
	function initGiftcardProductGenerator() {
		var $gen = $( '#sscp-giftcard-generator' );
		if ( ! $gen.length || typeof window.sscpSettings === 'undefined' ) {
			return;
		}

		var $toggle   = $gen.find( '.sscp-giftcard-generator-toggle' );
		var $form     = $gen.find( '#sscp-giftcard-generator-form' );
		var $mode     = $gen.find( '#sscp-gen-mode' );
		var $generate = $gen.find( '.sscp-giftcard-generate' );
		var $spinner  = $gen.find( '.sscp-gen-spinner' );
		var $result   = $gen.find( '.sscp-gen-result' );

		// Show only the amount fields that apply to the selected mode.
		function syncFields() {
			var mode = $mode.val();
			$gen.find( '.sscp-gen-field-price' ).toggleClass( 'sscp-hidden', 'price' !== mode && 'fixed' !== mode );
			$gen.find( '.sscp-gen-field-fixed' ).toggleClass( 'sscp-hidden', 'fixed' !== mode );
			$gen.find( '.sscp-gen-field-custom' ).toggleClass( 'sscp-hidden', 'custom' !== mode );
			$gen.find( '.sscp-gen-field-preset' ).toggleClass( 'sscp-hidden', 'preset' !== mode );
		}

		$toggle.on( 'click', function () {
			var willOpen = $form.hasClass( 'sscp-hidden' );
			$form.toggleClass( 'sscp-hidden', ! willOpen );
			$toggle.attr( 'aria-expanded', willOpen ? 'true' : 'false' );
			if ( willOpen ) {
				syncFields();
				$gen.find( '#sscp-gen-name' ).trigger( 'focus' );
			}
		} );

		$mode.on( 'change', syncFields );

		// Enter inside a generator field should create the product, not submit
		// (and save) the whole settings form.
		$form.on( 'keydown', 'input', function ( e ) {
			if ( 13 === e.which ) {
				e.preventDefault();
				$generate.trigger( 'click' );
			}
		} );

		$generate.on( 'click', function () {
			$result.removeClass( 'sscp-gen-error sscp-gen-success' ).addClass( 'sscp-hidden' ).empty();
			$generate.prop( 'disabled', true );
			$spinner.addClass( 'is-active' );

			$.post( window.sscpSettings.ajaxUrl, {
				action:   'sscp_create_giftcard_product',
				nonce:    window.sscpSettings.nonce,
				name:     $.trim( $gen.find( '#sscp-gen-name' ).val() ),
				mode:     $mode.val(),
				price:    $gen.find( '#sscp-gen-price' ).val(),
				amount:   $gen.find( '#sscp-gen-amount' ).val(),
				min:      $gen.find( '#sscp-gen-min' ).val(),
				max:      $gen.find( '#sscp-gen-max' ).val(),
				presets:  $gen.find( '#sscp-gen-presets' ).val(),
				image:    $gen.find( '#sscp-gen-image' ).is( ':checked' ) ? 1 : 0,
				delivery: $gen.find( '#sscp-gen-delivery' ).val()
			} ).done( function ( response ) {
				if ( response && response.success && response.data && response.data.editUrl ) {
					var d = response.data;
					var $msg = $( '<p class="sscp-gen-result-msg"></p>' )
						.append( '<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' )
						.append( document.createTextNode( d.message || '' ) );
					var $actions = $( '<p class="sscp-gen-result-actions"></p>' );
					$( '<a class="button button-primary"></a>' )
						.attr( 'href', d.editUrl )
						.text( d.editLabel || 'Edit product' )
						.appendTo( $actions );
					$result.addClass( 'sscp-gen-success' ).empty().append( $msg ).append( $actions );
				} else {
					var msg = ( response && response.data && response.data.message ) || window.sscpSettings.i18n.genericError;
					$result.addClass( 'sscp-gen-error' ).text( msg );
				}
			} ).fail( function () {
				$result.addClass( 'sscp-gen-error' ).text( window.sscpSettings.i18n.genericError );
			} ).always( function () {
				$generate.prop( 'disabled', false );
				$spinner.removeClass( 'is-active' );
				$result.removeClass( 'sscp-hidden' );
			} );
		} );

		syncFields();
	}

	/**
	 * A settings tab's sidebar label, without the PRO badge or status markers.
	 *
	 * @param {jQuery} $nav Sidebar tab link.
	 * @return {string}
	 */
	function navTabLabel( $nav ) {
		return $.trim( $nav.clone().children().remove().end().text() );
	}

	/* ---------------------------------------------------------------------
	 * Unsaved changes
	 *
	 * Every settings tab lives in one form behind one save button, so an edit
	 * made on one tab is easy to forget after moving to another, and leaving
	 * the page used to drop it silently. Each tab's values are recorded once
	 * the page has settled; a tab that no longer matches is marked in the
	 * sidebar and listed in the save bar, and leaving the page asks first.
	 * ------------------------------------------------------------------ */

	/**
	 * A tab's current values, one "name=value" entry per field.
	 *
	 * Unlike $.fn.serializeArray() this keeps disabled fields - some are
	 * disabled while a credit type is off, which is not an edit on their tab -
	 * and records unticked checkboxes, so ticking then unticking reads as
	 * unchanged rather than as a field appearing and disappearing.
	 *
	 * @param {jQuery} $tab Settings tab panel.
	 * @return {string[]}
	 */
	function tabFieldValues( $tab ) {
		var values = [];

		$tab.find( 'input[name], select[name], textarea[name]' ).each( function () {
			var type = String( this.type || '' ).toLowerCase();
			var value;

			if ( 'submit' === type || 'button' === type || 'image' === type || 'file' === type ) {
				return;
			}

			if ( 'checkbox' === type || 'radio' === type ) {
				value = this.checked ? this.value : '';
			} else if ( this.multiple ) {
				value = ( $( this ).val() || [] ).join( ',' );
			} else {
				value = this.value;
			}

			values.push( this.name + '=' + value );
		} );

		return values;
	}

	/**
	 * Copy every initialised rich-text editor's content into its textarea.
	 */
	function syncEditors() {
		if ( window.tinymce && window.tinymce.triggerSave ) {
			window.tinymce.triggerSave();
		}
	}

	function initUnsavedChanges() {
		var $form = $( '#sscp-settings-form' );
		if ( ! $form.length ) {
			return;
		}

		var i18n       = ( window.sscpSettings && window.sscpSettings.i18n ) || {};
		var $tabs      = $form.find( '.sscp-settings-tab' );
		var $navs      = $( '.sscp-vertical-tabs .nav-tab' );
		var $bar       = $form.find( '.sscp-save-actions' );
		var $status    = $bar.find( '.sscp-unsaved-status' );
		var separator  = '\u0001';
		var baseline   = {};
		var dirty      = [];
		var rendered   = '';
		var submitting = false;
		var timer      = null;

		// A marker on each sidebar tab, shown while that tab has unsaved changes.
		$navs.each( function () {
			$( '<span class="sscp-tab-unsaved"></span>' )
				.append( $( '<span class="screen-reader-text"></span>' ).text( ' ' + ( i18n.unsavedTab || '(unsaved changes)' ) ) )
				.appendTo( this );
		} );

		syncEditors();
		$tabs.each( function () {
			baseline[ $( this ).data( 'tab' ) ] = tabFieldValues( $( this ) );
		} );

		function render() {
			var signature = dirty.join( ',' );
			if ( signature === rendered ) {
				return;
			}
			rendered = signature;

			$navs.each( function () {
				$( this ).toggleClass( 'sscp-tab-dirty', -1 !== dirty.indexOf( String( $( this ).data( 'tab' ) ) ) );
			} );

			$bar.toggleClass( 'has-unsaved', dirty.length > 0 );
			$status.empty();

			if ( ! dirty.length ) {
				$status.attr( 'hidden', 'hidden' );
				return;
			}

			$status.append( $( '<span class="sscp-unsaved-label"></span>' ).text( i18n.unsavedIn || 'Unsaved changes in:' ) );

			// Listed in sidebar order; each name jumps to its tab.
			$navs.each( function () {
				var key = String( $( this ).data( 'tab' ) );
				if ( -1 === dirty.indexOf( key ) ) {
					return;
				}

				$status.append( ' ' ).append(
					$( '<button type="button" class="button-link sscp-switch-tab sscp-unsaved-tab"></button>' )
						.attr( 'data-target-tab', key )
						.text( navTabLabel( $( this ) ) )
				);
			} );

			$status.removeAttr( 'hidden' );
		}

		function check() {
			window.clearTimeout( timer );
			timer = null;
			syncEditors();

			dirty = [];
			$tabs.each( function () {
				var key = $( this ).data( 'tab' );
				if ( baseline[ key ] && tabFieldValues( $( this ) ).join( separator ) !== baseline[ key ].join( separator ) ) {
					dirty.push( String( key ) );
				}
			} );

			render();
		}

		function schedule() {
			window.clearTimeout( timer );
			timer = window.setTimeout( check, 200 );
		}

		/*
		 * A rich-text editor that starts after the values above were recorded
		 * writes its content back in its own normalised form (paragraphs,
		 * entities) on the next sync. While the field is untouched, take that
		 * form as its starting value, so simply opening an email to read it
		 * does not count as an edit.
		 */
		function adoptEditor( editor ) {
			var el = editor.getElement ? editor.getElement() : null;
			if ( ! el || ! el.name ) {
				return;
			}

			var values = baseline[ $( el ).closest( '.sscp-settings-tab' ).data( 'tab' ) ];
			var prefix = el.name + '=';

			if ( ! values ) {
				return;
			}

			for ( var i = 0; i < values.length; i++ ) {
				if ( 0 === values[ i ].indexOf( prefix ) ) {
					if ( values[ i ] === prefix + el.value ) {
						editor.save();
						values[ i ] = prefix + el.value;
					}
					return;
				}
			}
		}

		function watchEditor( editor ) {
			var adopted = false;
			var adopt   = function () {
				if ( ! adopted ) {
					adopted = true;
					adoptEditor( editor );
				}
			};

			if ( editor.initialized ) {
				adopt();
			} else {
				editor.on( 'init', adopt );
			}

			editor.on( 'input change keyup undo redo ExecCommand', schedule );
		}

		if ( window.tinymce ) {
			$.each( window.tinymce.get ? window.tinymce.get() : [], function ( i, editor ) {
				watchEditor( editor );
			} );

			// Email editors are created on demand when their card is first opened.
			if ( window.tinymce.on ) {
				window.tinymce.on( 'AddEditor', function ( e ) {
					watchEditor( e.editor );
				} );
			}
		}

		// Clicks cover changes that fire no input event: repeater rows added or
		// removed, colour picker drags, rule value chips.
		$form.on( 'input change keyup click', schedule );
		$( document ).on( 'sscp:cardchange', schedule );

		$form.on( 'submit', function () {
			submitting = true;
		} );

		// Back to this page from the bfcache after a save: track again.
		window.addEventListener( 'pageshow', function ( event ) {
			if ( event.persisted ) {
				submitting = false;
			}
		} );

		window.addEventListener( 'beforeunload', function ( event ) {
			if ( submitting ) {
				return;
			}

			check();

			if ( dirty.length ) {
				event.preventDefault();
				// Older browsers only prompt when returnValue is set.
				event.returnValue = '';
			}
		} );
	}

	/* ---------------------------------------------------------------------
	 * Settings search
	 *
	 * Finds a setting by what it is called, without knowing which tab it is
	 * on. Every tab is already in the page, so the index is built from the
	 * rendered labels and descriptions - there is nothing to keep in step on
	 * the server.
	 * ------------------------------------------------------------------ */

	function initSettingsSearch() {
		var $wrap    = $( '.sscp-settings-search' );
		var $input   = $wrap.find( '.sscp-settings-search-input' );
		var $results = $wrap.find( '.sscp-settings-search-results' );

		if ( ! $input.length ) {
			return;
		}

		var i18n    = ( window.sscpSettings && window.sscpSettings.i18n ) || {};
		var index   = null;
		var matches = [];
		var active  = -1;

		function clean( text ) {
			return $.trim( String( text || '' ).replace( /\s+/g, ' ' ) );
		}

		/**
		 * A field label's own words: the text before its control, or after it
		 * for a toggle (whose switch comes first) - never a unit suffix such
		 * as "days" or the options of a select inside it.
		 */
		function labelText( label ) {
			var before  = '';
			var after   = '';
			var crossed = false;

			$.each( label ? label.childNodes : [], function ( i, node ) {
				var $node = 1 === node.nodeType ? $( node ) : null;

				if ( $node && ( $node.is( 'input, select, textarea' ) || $node.find( 'input, select, textarea' ).length ) ) {
					crossed = true;
					return;
				}

				if ( crossed ) {
					after += node.textContent;
				} else {
					before += node.textContent;
				}
			} );

			return ( clean( before ) || clean( after ) ).replace( /\s*:$/, '' );
		}

		function subtabButton( $panel ) {
			return $panel.closest( '.sscp-subtabs' ).find( '.sscp-subtab[data-subtab="' + $panel.data( 'subtab' ) + '"]' );
		}

		/**
		 * Where an element sits: tab › sub-tab › section (or email).
		 */
		function contextFor( $el, tabLabel ) {
			var parts    = [ tabLabel ];
			var $panel   = $el.closest( '.sscp-subtab-panel' );
			var $email   = $el.closest( '.sscp-email-accordion' );
			var $section = $el.closest( '.sscp-settings-section' );

			if ( $panel.length ) {
				var $button = subtabButton( $panel );
				parts.push( clean( $button.find( '.sscp-subtab-text' ).text() || $button.text() ) );
			}

			if ( $email.length ) {
				parts.push( clean( $email.find( '.sscp-email-accordion-titles strong' ).first().text() ) );
			} else if ( $section.length ) {
				parts.push( clean( $section.children( '.sscp-settings-section-header' ).find( 'h4' ).first().text() ) );
			}

			return $.grep( parts, function ( part ) {
				return !! part;
			} ).join( ' › ' );
		}

		function buildIndex() {
			var entries = [];

			$( '.sscp-vertical-tabs .nav-tab' ).each( function () {
				var $nav     = $( this );
				var key      = String( $nav.data( 'tab' ) );
				var $tab     = $( '.sscp-settings-tab[data-tab="' + key + '"]' );
				var tabLabel = navTabLabel( $nav );
				var seen     = [];

				var add = function ( entry ) {
					entry.tab  = key;
					entry.$tab = $tab;
					entries.push( entry );
				};

				add( {
					kind: 'tab',
					$el: $tab,
					title: tabLabel,
					desc: clean( $tab.children( 'p' ).first().text() ),
					context: clean( $nav.prevAll( '.sscp-tabs-group-label' ).first().text() ) || i18n.searchTab || ''
				} );

				$tab.find( '.sscp-subtab' ).each( function () {
					add( {
						kind: 'subtab',
						$el: $( this ),
						title: clean( $( this ).find( '.sscp-subtab-text' ).text() || $( this ).text() ),
						desc: '',
						context: tabLabel
					} );
				} );

				$tab.find( '.sscp-settings-section' ).each( function () {
					var $header = $( this ).children( '.sscp-settings-section-header' );
					var title   = clean( $header.find( 'h4' ).first().text() );

					if ( title ) {
						add( {
							kind: 'section',
							$el: $( this ),
							title: title,
							desc: clean( $header.children( 'p' ).first().text() ),
							context: contextFor( $( this ).parent(), tabLabel )
						} );
					}
				} );

				$tab.find( '.sscp-email-accordion' ).each( function () {
					add( {
						kind: 'section',
						$el: $( this ),
						title: clean( $( this ).find( '.sscp-email-accordion-titles strong' ).first().text() ),
						desc: clean( $( this ).find( '.sscp-email-accordion-desc' ).first().text() ),
						context: contextFor( $( this ).parent(), tabLabel )
					} );
				} );

				$tab.find( 'input[name], select[name], textarea[name]' ).each( function () {
					var $control = $( this );

					// An email's on/off switch is found through the email itself.
					if ( 'hidden' === this.type || $control.closest( '.sscp-email-accordion-header' ).length ) {
						return;
					}

					var $row = $control.closest( '.sscp-field-editor, p, li' );
					if ( ! $row.length || ! $.contains( $tab[ 0 ], $row[ 0 ] ) || -1 !== seen.indexOf( $row[ 0 ] ) ) {
						return;
					}
					seen.push( $row[ 0 ] );

					var title = labelText( $row.find( 'label' ).get( 0 ) );
					if ( ! title ) {
						return;
					}

					add( {
						kind: 'field',
						$el: $row,
						$control: $control,
						title: title,
						desc: clean( $row.find( '.description' ).first().text() ),
						context: contextFor( $row, tabLabel )
					} );
				} );
			} );

			$.each( entries, function ( i, entry ) {
				entry.order   = i;
				entry.titleLc = entry.title.toLowerCase();
				entry.hay     = ( entry.title + ' ' + entry.desc + ' ' + entry.context ).toLowerCase();
			} );

			return entries;
		}

		/**
		 * Whether a result can be shown as it stands, or is hidden because a
		 * setting it depends on is off. Sub-tabs and collapsed emails do not
		 * count as hidden - opening them is part of going to the result.
		 */
		function isAvailable( entry ) {
			var $nav = $( '.sscp-vertical-tabs .nav-tab[data-tab="' + entry.tab + '"]' );
			if ( ! $nav.length || $nav.hasClass( 'sscp-hidden' ) ) {
				return false;
			}

			if ( 'tab' === entry.kind ) {
				return true;
			}

			var available = true;

			entry.$el.parentsUntil( entry.$tab ).addBack().each( function () {
				var $node = $( this );

				if ( $node.hasClass( 'sscp-subtab-panel' ) ) {
					if ( subtabButton( $node ).hasClass( 'sscp-hidden' ) ) {
						available = false;
						return false;
					}
					return;
				}

				if ( $node.hasClass( 'sscp-email-accordion-body' ) ) {
					return;
				}

				if ( $node.hasClass( 'sscp-hidden' ) || 'none' === this.style.display ) {
					available = false;
					return false;
				}
			} );

			return available;
		}

		function search( query ) {
			var phrase = query.toLowerCase();
			var words  = $.grep( phrase.split( /\s+/ ), function ( word ) {
				return !! word;
			} );
			var found  = [];

			index = index || buildIndex();

			$.each( index, function ( i, entry ) {
				for ( var w = 0; w < words.length; w++ ) {
					if ( -1 === entry.hay.indexOf( words[ w ] ) ) {
						return;
					}
				}

				var score     = 0;
				var at        = entry.titleLc.indexOf( phrase );
				var available = isAvailable( entry );

				if ( 0 === at ) {
					score += 8;
				} else if ( at > 0 ) {
					score += 5;
				}

				if ( words.every( function ( word ) {
					return -1 !== entry.titleLc.indexOf( word );
				} ) ) {
					score += 3;
				}

				if ( 'tab' === entry.kind ) {
					score += 2;
				} else if ( 'field' !== entry.kind ) {
					score += 1;
				}

				if ( ! available ) {
					score -= 10;
				}

				found.push( { entry: entry, score: score, available: available } );
			} );

			found.sort( function ( a, b ) {
				return ( b.score - a.score ) || ( a.entry.order - b.entry.order );
			} );

			return found.slice( 0, 12 );
		}

		/**
		 * Text with each searched word wrapped in <mark>, built as DOM nodes so
		 * nothing in a label is ever parsed as HTML.
		 */
		function highlight( text, words ) {
			var fragment = document.createDocumentFragment();
			var pattern  = $.map( words, function ( word ) {
				return word.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
			} ).join( '|' );
			var last     = 0;
			var match;

			if ( pattern ) {
				var re = new RegExp( pattern, 'gi' );

				while ( null !== ( match = re.exec( text ) ) ) {
					var mark = document.createElement( 'mark' );

					fragment.appendChild( document.createTextNode( text.slice( last, match.index ) ) );
					mark.textContent = match[ 0 ];
					fragment.appendChild( mark );
					last = match.index + match[ 0 ].length;
				}
			}

			fragment.appendChild( document.createTextNode( text.slice( last ) ) );

			return fragment;
		}

		function close() {
			$results.attr( 'hidden', 'hidden' );
			$input.attr( 'aria-expanded', 'false' ).removeAttr( 'aria-activedescendant' );
			active = -1;
		}

		function render() {
			var query = $.trim( $input.val() );
			var words = $.grep( query.toLowerCase().split( /\s+/ ), function ( word ) {
				return !! word;
			} );

			$results.empty();
			active = -1;
			$input.removeAttr( 'aria-activedescendant' );

			if ( query.length < 2 ) {
				matches = [];
				close();
				return;
			}

			matches = search( query );

			if ( ! matches.length ) {
				$( '<div class="sscp-search-empty"></div>' )
					.text( ( i18n.searchNoResults || 'No settings match “%s”.' ).replace( '%s', function () {
						return query;
					} ) )
					.appendTo( $results );
			}

			$.each( matches, function ( i, match ) {
				var $option = $( '<div class="sscp-search-result" role="option" aria-selected="false"></div>' )
					.attr( 'id', 'sscp-search-option-' + i )
					.attr( 'data-index', i )
					.toggleClass( 'is-unavailable', ! match.available );

				$( '<span class="sscp-search-result-title"></span>' ).append( highlight( match.entry.title, words ) ).appendTo( $option );
				$( '<span class="sscp-search-result-context"></span>' ).text( match.entry.context ).appendTo( $option );

				if ( ! match.available ) {
					$( '<span class="sscp-search-result-hint"></span>' ).text( i18n.searchHidden || '' ).appendTo( $option );
				}

				$results.append( $option );
			} );

			$results.removeAttr( 'hidden' );
			$input.attr( 'aria-expanded', 'true' );
		}

		function setActive( i ) {
			var $options = $results.find( '.sscp-search-result' );
			if ( ! $options.length ) {
				return;
			}

			active = ( i + $options.length ) % $options.length;
			$options.removeClass( 'is-active' ).attr( 'aria-selected', 'false' );

			var $option = $options.eq( active ).addClass( 'is-active' ).attr( 'aria-selected', 'true' );
			$input.attr( 'aria-activedescendant', $option.attr( 'id' ) );
			$option[ 0 ].scrollIntoView( { block: 'nearest' } );
		}

		/**
		 * Go to a result: open its tab, sub-tab or email, scroll it into view
		 * and flash it. A setting that is hidden by another one points at the
		 * nearest thing on screen - usually the switch that reveals it.
		 */
		function reveal( entry ) {
			var $el = entry.$el;

			switchToTab( entry.tab );

			if ( 'subtab' === entry.kind ) {
				if ( ! $el.hasClass( 'sscp-hidden' ) ) {
					$el.trigger( 'click' );
				}
			} else {
				var $panel = $el.closest( '.sscp-subtab-panel' );
				var $email = $el.closest( '.sscp-email-accordion' );

				if ( $panel.length ) {
					var $button = subtabButton( $panel );
					if ( $button.length && ! $button.hasClass( 'sscp-hidden' ) && ! $button.hasClass( 'is-active' ) ) {
						$button.trigger( 'click' );
					}
				}

				if ( $email.length && ! $email.hasClass( 'is-open' ) && ! $email.hasClass( 'sscp-hidden' ) ) {
					$email.children( '.sscp-email-accordion-header' ).trigger( 'click' );
				}
			}

			if ( 'tab' === entry.kind ) {
				scrollToSettingsTop();
				return;
			}

			var $target = $el;
			while ( $target.length && ! $target.is( entry.$tab ) && ! $target.is( ':visible' ) ) {
				$target = $target.parent();
			}

			if ( ! $target.length || $target.is( entry.$tab ) ) {
				scrollToSettingsTop();
				return;
			}

			$( 'html, body' ).stop().animate( { scrollTop: Math.max( 0, $target.offset().top - 120 ) }, 250 );

			$target.removeClass( 'sscp-search-flash' );
			window.setTimeout( function () {
				$target.addClass( 'sscp-search-flash' );
			}, 20 );
			window.setTimeout( function () {
				$target.removeClass( 'sscp-search-flash' );
			}, 2200 );

			var control = entry.$control && entry.$control.get( 0 );
			if ( control && $target.is( $el ) && $( control ).is( ':visible' ) && ! control.disabled ) {
				try {
					control.focus( { preventScroll: true } );
				} catch ( err ) {
					control.focus();
				}
			}
		}

		function choose( i ) {
			var match = matches[ i ];
			if ( ! match ) {
				return;
			}

			close();
			reveal( match.entry );
		}

		$input.on( 'input', render );

		$input.on( 'focus', function () {
			if ( $.trim( $input.val() ).length >= 2 ) {
				render();
			}
		} );

		$input.on( 'keydown', function ( e ) {
			var isOpen = ! $results.is( '[hidden]' );

			switch ( e.which ) {
				case 40: // Down.
					e.preventDefault();
					if ( ! isOpen ) {
						render();
					}
					setActive( active + 1 );
					break;
				case 38: // Up.
					e.preventDefault();
					setActive( active - 1 );
					break;
				case 13: // Enter.
					e.preventDefault();
					if ( isOpen ) {
						choose( active >= 0 ? active : 0 );
					}
					break;
				case 27: // Escape.
					if ( isOpen ) {
						e.preventDefault();
						close();
					}
					break;
			}
		} );

		// Keep focus in the box while a result is clicked.
		$results.on( 'mousedown', '.sscp-search-result', function ( e ) {
			e.preventDefault();
		} );

		$results.on( 'click', '.sscp-search-result', function () {
			choose( parseInt( $( this ).attr( 'data-index' ), 10 ) );
		} );

		$( document ).on( 'mousedown', function ( e ) {
			if ( ! $( e.target ).closest( '.sscp-settings-search' ).length ) {
				close();
			}
		} );
	}

} )( jQuery );
