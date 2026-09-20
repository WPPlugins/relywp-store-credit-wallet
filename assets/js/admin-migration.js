/**
 * RelyWP Store Credit - migration tool.
 *
 * Drives the three-step migration page: picks a source plugin (rendering its
 * details and a live preview), builds the options that source supports, then
 * runs the batched import and renders structured results.
 */
( function ( $ ) {
	'use strict';

	var settings = window.sscpMigration || {};

	if ( ! settings.ajaxUrl ) {
		return;
	}

	$( function () {
		var $form = $( '#sscp-migration-form' );
		if ( ! $form.length ) {
			return;
		}

		var sources = settings.sources || {};

		var $pluginSelect = $( '#sscp_migration_plugin' );
		var $details      = $( '#sscp-migration-details' );
		var $preview      = $( '#sscp-migration-preview' );
		var $optionsStep  = $( '#sscp-migration-options' );
		var $optionsBody  = $( '#sscp-migration-options-body' );
		var $runStep      = $( '#sscp-migration-run' );
		var $startButton  = $( '#sscp-migration-start' );
		var $stopButton   = $( '#sscp-migration-stop' );

		var $results      = $( '#sscp-migration-results' );
		var $resultsTitle = $( '#sscp-migration-results-title' );
		var $resultsHelp  = $( '#sscp-migration-results-help' );
		var $progressFill = $( '#sscp-migration-progress-fill' );
		var $progressText = $( '#sscp-migration-progress-status' );
		var $stats        = $( '#sscp-migration-stats' );
		var $notices      = $( '#sscp-migration-notices' );
		var $filters      = $( '#sscp-migration-filters' );
		var $rows         = $( '#sscp-migration-rows' );
		var $empty        = $( '#sscp-migration-empty' );
		var $download     = $( '#sscp-migration-download' );

		var state = {
			running: false,
			stopRequested: false,
			offset: 0,
			total: 0,
			processed: 0,
			plugin: '',
			mode: 'override',
			migrateData: [],
			entries: [],
			filter: 'all',
			counts: emptyCounts(),
			previewRequest: null
		};

		/* ------------------------------------------------------------------
		 * Helpers
		 * ---------------------------------------------------------------- */

		function string( key, fallback ) {
			return settings.strings && settings.strings[ key ] ? settings.strings[ key ] : fallback;
		}

		function format( template ) {
			var args = Array.prototype.slice.call( arguments, 1 );
			var i    = 0;
			return template.replace( /%(\d+\$)?[sd]/g, function ( match, position ) {
				var index = position ? parseInt( position, 10 ) - 1 : i++;
				return typeof args[ index ] !== 'undefined' ? args[ index ] : match;
			} );
		}

		function emptyCounts() {
			return { updated: 0, unchanged: 0, skipped: 0, errors: 0, vouchers: 0, history: 0, amount: 0 };
		}

		function el( tag, className, text ) {
			var node = document.createElement( tag );
			if ( className ) {
				node.className = className;
			}
			if ( typeof text !== 'undefined' && text !== null ) {
				node.appendChild( document.createTextNode( String( text ) ) );
			}
			return node;
		}

		function numberFormat( value ) {
			try {
				return new Intl.NumberFormat().format( value );
			} catch ( e ) {
				return String( value );
			}
		}

		function supports( source, capability ) {
			return !! ( source && source.supports && source.supports.indexOf( capability ) !== -1 );
		}

		function currentSource() {
			return sources[ state.plugin ] || null;
		}

		function itemNoun( source, count ) {
			var isCoupons = source && source.kind === 'coupons';
			if ( count === 1 ) {
				return isCoupons ? string( 'itemCoupon', 'coupon' ) : string( 'itemGiftCard', 'gift card' );
			}
			return isCoupons ? string( 'itemCoupons', 'coupons' ) : string( 'itemGiftCards', 'gift cards' );
		}

		/* ------------------------------------------------------------------
		 * Step 1: source details + preview
		 * ---------------------------------------------------------------- */

		function renderDetails( source ) {
			$details.empty();

			if ( ! source ) {
				$details.attr( 'hidden', true );
				return;
			}

			var wrap = el( 'div', 'sscp-migration-details__inner' );

			var head = el( 'div', 'sscp-migration-details__head' );
			head.appendChild( el( 'span', 'sscp-migration-kind sscp-migration-kind--' + source.kind, source.kindLabel ) );
			if ( source.link ) {
				var link = el( 'a', 'sscp-migration-details__link', string( 'viewSite', 'Plugin website' ) );
				link.href   = source.link;
				link.target = '_blank';
				link.rel    = 'noopener noreferrer';
				head.appendChild( link );
			}
			wrap.appendChild( head );

			if ( source.description ) {
				wrap.appendChild( el( 'p', 'sscp-migration-details__description', source.description ) );
			}

			// Capability chips.
			var caps = el( 'div', 'sscp-migration-caps' );
			caps.appendChild( el( 'strong', 'sscp-migration-caps__title', string( 'whatTitle', 'What will be migrated' ) ) );
			var capList = el( 'ul', 'sscp-migration-caps__list' );
			[
				{ key: 'balance', label: string( 'capBalance', 'Balances' ), icon: 'dashicons-money-alt' },
				{ key: 'vouchers', label: string( 'capVouchers', 'Codes as vouchers' ), icon: 'dashicons-tickets-alt' },
				{ key: 'history', label: string( 'capHistory', 'Transaction history' ), icon: 'dashicons-backup' }
			].forEach( function ( cap ) {
				var supported = supports( source, cap.key );
				if ( cap.key === 'vouchers' && source.kind === 'wallet' ) {
					return;
				}
				var li = el( 'li', 'sscp-migration-cap' + ( supported ? ' is-supported' : ' is-unsupported' ) );
				var icon = el( 'span', 'dashicons ' + ( supported ? 'dashicons-yes-alt' : 'dashicons-dismiss' ) );
				icon.setAttribute( 'aria-hidden', 'true' );
				li.appendChild( icon );
				li.appendChild( document.createTextNode( cap.label ) );
				capList.appendChild( li );
			} );
			caps.appendChild( capList );
			wrap.appendChild( caps );

			var columns = el( 'div', 'sscp-migration-details__columns' );

			if ( source.how && source.how.length ) {
				var how = el( 'div', 'sscp-migration-details__col' );
				how.appendChild( el( 'strong', null, string( 'howTitle', 'How it works' ) ) );
				var howList = el( 'ol', 'sscp-migration-details__how' );
				source.how.forEach( function ( line ) {
					howList.appendChild( el( 'li', null, line ) );
				} );
				how.appendChild( howList );
				columns.appendChild( how );
			}

			if ( source.notes && source.notes.length ) {
				var notes = el( 'div', 'sscp-migration-details__col' );
				notes.appendChild( el( 'strong', null, string( 'notesTitle', 'Things to know' ) ) );
				var noteList = el( 'ul', 'sscp-migration-details__notes' );
				source.notes.forEach( function ( line ) {
					noteList.appendChild( el( 'li', null, line ) );
				} );
				notes.appendChild( noteList );
				columns.appendChild( notes );
			}

			wrap.appendChild( columns );
			$details.append( wrap ).removeAttr( 'hidden' );
		}

		function renderPreviewMessage( type, message, extra ) {
			$preview.empty();
			var box = el( 'div', 'sscp-migration-preview__box is-' + type );
			var icon = el( 'span', 'dashicons ' + ( type === 'loading' ? 'dashicons-update sscp-spin' : ( type === 'ok' ? 'dashicons-search' : ( type === 'warning' ? 'dashicons-warning' : 'dashicons-dismiss' ) ) ) );
			icon.setAttribute( 'aria-hidden', 'true' );
			box.appendChild( icon );
			var body = el( 'div', 'sscp-migration-preview__body' );
			body.appendChild( el( 'p', 'sscp-migration-preview__main', message ) );
			if ( extra ) {
				body.appendChild( el( 'p', 'sscp-migration-preview__extra', extra ) );
			}
			box.appendChild( body );
			$preview.append( box ).removeAttr( 'hidden' );
		}

		function loadPreview( pluginKey ) {
			var source = sources[ pluginKey ];
			if ( ! source ) {
				$preview.attr( 'hidden', true ).empty();
				return;
			}

			if ( state.previewRequest && state.previewRequest.abort ) {
				state.previewRequest.abort();
			}

			renderPreviewMessage( 'loading', string( 'scanning', 'Scanning for data…' ) );

			state.previewRequest = $.post( settings.ajaxUrl, {
				action: 'sscp_migration_preview',
				nonce: settings.nonce || '',
				plugin: pluginKey
			} ).done( function ( response ) {
				if ( ! response || ! response.success ) {
					var msg = response && response.data && response.data.message ? response.data.message : string( 'scanFailed', 'Could not scan the source plugin.' );
					renderPreviewMessage( 'error', msg );
					return;
				}

				var data = response.data || {};
				var customers = parseInt( data.customers, 10 ) || 0;
				var items     = parseInt( data.items, 10 ) || 0;
				var unassigned = parseInt( data.unassigned, 10 ) || 0;
				var totalText = data.total_text || String( data.total || 0 );

				if ( customers === 0 && unassigned === 0 ) {
					renderPreviewMessage( 'warning', string( 'previewNone', 'No customers with a balance were found in this plugin.' ) );
					return;
				}

				var main;
				if ( source.kind === 'wallet' ) {
					main = format( string( 'previewWallet', 'Found %1$s customers holding a combined %2$s.' ), numberFormat( customers ), totalText );
				} else {
					main = format( string( 'previewItems', 'Found %1$s with remaining value across %2$s customers, worth %3$s in total.' ), numberFormat( items ) + ' ' + itemNoun( source, items ), numberFormat( customers ), totalText );
				}

				var extra = '';
				if ( unassigned > 0 ) {
					extra = format( string( 'previewUnassigned', '%s could not be matched to a customer account and will be skipped.' ), numberFormat( unassigned ) + ' ' + itemNoun( source, unassigned ) );
				}

				renderPreviewMessage( customers === 0 ? 'warning' : 'ok', main, extra );
			} ).fail( function ( jqXHR, status ) {
				if ( status === 'abort' ) {
					return;
				}
				renderPreviewMessage( 'error', string( 'scanFailed', 'Could not scan the source plugin.' ) );
			} );
		}

		/* ------------------------------------------------------------------
		 * Step 2: options
		 * ---------------------------------------------------------------- */

		function choice( type, name, value, label, help, checked, disabled ) {
			var wrap  = el( 'label', 'sscp-migration-choice' + ( disabled ? ' is-disabled' : '' ) );
			var input = document.createElement( 'input' );
			input.type  = type;
			input.name  = name;
			input.value = value;
			input.checked  = !! checked;
			input.disabled = !! disabled;
			wrap.appendChild( input );
			var text = el( 'span', 'sscp-migration-choice__text' );
			text.appendChild( el( 'span', 'sscp-migration-choice__label', label ) );
			if ( help ) {
				text.appendChild( el( 'span', 'sscp-migration-choice__help', help ) );
			}
			wrap.appendChild( text );
			return wrap;
		}

		function modeGroup() {
			var group = el( 'div', 'sscp-migration-subgroup', null );
			group.setAttribute( 'data-role', 'mode' );
			group.appendChild( el( 'span', 'sscp-migration-subgroup__title', string( 'modeTitle', 'If a customer already has store credit' ) ) );
			group.appendChild( choice( 'radio', 'sscp_migration_mode', 'override', string( 'modeOverride', 'Replace it with the migrated amount' ), string( 'modeOverrideHelp', '' ), true ) );
			group.appendChild( choice( 'radio', 'sscp_migration_mode', 'add', string( 'modeAdd', 'Add the migrated amount on top' ), string( 'modeAddHelp', '' ), false ) );
			return group;
		}

		function renderOptions( source ) {
			$optionsBody.empty();

			if ( ! source ) {
				$optionsStep.attr( 'hidden', true );
				$runStep.attr( 'hidden', true );
				return;
			}

			var vouchersOk = supports( source, 'vouchers' ) && settings.vouchersEnabled;

			if ( source.kind === 'wallet' ) {
				var balanceSection = el( 'div', 'sscp-migration-option' );
				balanceSection.appendChild( choice( 'checkbox', 'sscp_migration_data', 'balance', string( 'walletBalance', 'Account balance' ), string( 'walletBalanceHelp', '' ), true ) );
				balanceSection.appendChild( modeGroup() );
				$optionsBody.append( balanceSection );
			} else {
				var itemSection = el( 'div', 'sscp-migration-option' );
				itemSection.appendChild( el( 'span', 'sscp-migration-option__title', string( 'itemsTitle', 'Remaining value' ) ) );

				var voucherHelp = vouchersOk ? string( 'asVouchersHelp', '' ) : string( 'asVouchersOff', 'Vouchers are turned off in your settings.' );
				var voucherChoice = choice( 'radio', 'sscp_migration_target', 'vouchers', string( 'asVouchers', 'Import as vouchers (recommended)' ), voucherHelp, vouchersOk, ! supports( source, 'vouchers' ) || ! settings.vouchersEnabled );
				if ( supports( source, 'vouchers' ) && ! settings.vouchersEnabled && settings.vouchersUrl ) {
					var settingsLink = el( 'a', 'sscp-migration-choice__link', string( 'vouchersSettings', 'Open voucher settings' ) );
					settingsLink.href = settings.vouchersUrl;
					settingsLink.target = '_blank';
					voucherChoice.querySelector( '.sscp-migration-choice__text' ).appendChild( settingsLink );
				}
				itemSection.appendChild( voucherChoice );

				itemSection.appendChild( choice( 'radio', 'sscp_migration_target', 'balance', string( 'asBalance', 'Add the remaining value to the account balance' ), string( 'asBalanceHelp', '' ), ! vouchersOk ) );
				itemSection.appendChild( modeGroup() );
				$optionsBody.append( itemSection );
			}

			if ( supports( source, 'history' ) ) {
				var historySection = el( 'div', 'sscp-migration-option' );
				historySection.appendChild( choice( 'checkbox', 'sscp_migration_data', 'history', string( 'history', 'Transaction history' ), string( 'historyHelp', '' ), false ) );
				$optionsBody.append( historySection );
			}

			$optionsStep.removeAttr( 'hidden' );
			$runStep.removeAttr( 'hidden' );
			syncOptionState();
		}

		function syncOptionState() {
			$optionsBody.find( '[data-role="mode"]' ).each( function () {
				var $group   = $( this );
				var $section = $group.closest( '.sscp-migration-option' );
				var enabled;
				var $target = $section.find( 'input[name="sscp_migration_target"]' );
				if ( $target.length ) {
					enabled = $target.filter( ':checked' ).val() === 'balance';
				} else {
					enabled = $section.find( 'input[name="sscp_migration_data"][value="balance"]' ).is( ':checked' );
				}
				$group.toggleClass( 'is-hidden', ! enabled );
				$group.find( 'input' ).prop( 'disabled', ! enabled );
			} );
		}

		function collectSelection() {
			var data = [];
			$optionsBody.find( 'input[name="sscp_migration_data"]:checked' ).each( function () {
				data.push( $( this ).val() );
			} );
			var target = $optionsBody.find( 'input[name="sscp_migration_target"]:checked' ).val();
			if ( target ) {
				data.push( target );
			}
			var mode = $optionsBody.find( 'input[name="sscp_migration_mode"]:checked' ).val() || 'override';
			return { data: data, mode: mode };
		}

		/* ------------------------------------------------------------------
		 * Step 3: run + results
		 * ---------------------------------------------------------------- */

		function resetResults() {
			state.entries = [];
			state.counts  = emptyCounts();
			state.filter  = 'all';
			state.processed = 0;
			state.total = 0;
			$rows.empty();
			$notices.empty();
			$empty.attr( 'hidden', true );
			$download.attr( 'hidden', true );
			$progressFill.css( 'width', '0%' ).find( 'span' ).text( '0%' );
			$progressText.text( '' );
			$resultsTitle.text( string( 'running', 'Migration in progress…' ) );
			$resultsHelp.text( '' );
			$results.removeClass( 'is-complete is-stopped is-error' ).removeAttr( 'hidden' );
			renderStats();
			renderFilters();
		}

		function renderStats() {
			$stats.empty();
			var tiles = [
				{ key: 'updated', label: string( 'statUpdated', 'Customers updated' ), value: numberFormat( state.counts.updated ), tone: 'good' },
				{ key: 'amount', label: string( 'statAmount', 'Credit migrated' ), value: state.counts.amountText || '0', tone: 'accent' }
			];
			var source = currentSource();
			if ( state.migrateData.indexOf( 'vouchers' ) !== -1 ) {
				tiles.push( { key: 'vouchers', label: string( 'statVouchers', 'Vouchers created' ), value: numberFormat( state.counts.vouchers ), tone: 'neutral' } );
			}
			if ( state.migrateData.indexOf( 'history' ) !== -1 || ( source && supports( source, 'history' ) && state.counts.history > 0 ) ) {
				tiles.push( { key: 'history', label: string( 'statHistory', 'History entries' ), value: numberFormat( state.counts.history ), tone: 'neutral' } );
			}
			tiles.push( { key: 'skipped', label: string( 'statSkipped', 'Skipped' ), value: numberFormat( state.counts.skipped + state.counts.unchanged ), tone: 'muted' } );
			tiles.push( { key: 'errors', label: string( 'statErrors', 'Errors' ), value: numberFormat( state.counts.errors ), tone: state.counts.errors > 0 ? 'bad' : 'muted' } );

			tiles.forEach( function ( tile ) {
				var node = el( 'div', 'sscp-migration-stat sscp-migration-stat--' + tile.tone );
				node.appendChild( el( 'span', 'sscp-migration-stat__value', tile.value ) );
				node.appendChild( el( 'span', 'sscp-migration-stat__label', tile.label ) );
				$stats.append( node );
			} );
		}

		function renderFilters() {
			$filters.empty();
			var options = [
				{ key: 'all', label: string( 'filterAll', 'All' ) },
				{ key: 'updated', label: string( 'filterUpdated', 'Updated' ) },
				{ key: 'unchanged', label: string( 'filterUnchanged', 'Unchanged' ) },
				{ key: 'skipped', label: string( 'filterSkipped', 'Skipped' ) },
				{ key: 'error', label: string( 'filterErrors', 'Errors' ) }
			];
			options.forEach( function ( option ) {
				var count = option.key === 'all' ? state.entries.filter( function ( e ) { return e.status !== 'notice'; } ).length : state.entries.filter( function ( e ) { return e.status === option.key; } ).length;
				var button = el( 'button', 'sscp-migration-filter' + ( state.filter === option.key ? ' is-active' : '' ) );
				button.type = 'button';
				button.setAttribute( 'data-filter', option.key );
				button.appendChild( document.createTextNode( option.label + ' ' ) );
				button.appendChild( el( 'span', 'sscp-migration-filter__count', numberFormat( count ) ) );
				$filters.append( button );
			} );
		}

		function statusLabel( status ) {
			switch ( status ) {
				case 'updated':
					return string( 'statusUpdated', 'Updated' );
				case 'unchanged':
					return string( 'statusUnchanged', 'Unchanged' );
				case 'error':
					return string( 'statusError', 'Error' );
				case 'notice':
					return string( 'statusNotice', 'Notice' );
				default:
					return string( 'statusSkipped', 'Skipped' );
			}
		}

		function actionIcon( action ) {
			switch ( action ) {
				case 'vouchers':
					return 'dashicons-tickets-alt';
				case 'history':
					return 'dashicons-backup';
				case 'balance':
					return 'dashicons-money-alt';
				default:
					return 'dashicons-info-outline';
			}
		}

		function buildRow( entry ) {
			var tr = document.createElement( 'tr' );
			tr.className = 'sscp-migration-row sscp-migration-row--' + entry.status;
			tr.setAttribute( 'data-status', entry.status );

			var customer = el( 'td', 'sscp-migration-col-customer' );
			var nameWrap = el( 'div', 'sscp-migration-customer' );
			if ( entry.user_id ) {
				var link = el( 'a', 'sscp-migration-customer__name', entry.user || ( '#' + entry.user_id ) );
				link.href = entry.customer_url || ( 'user-edit.php?user_id=' + entry.user_id );
				link.target = '_blank';
				nameWrap.appendChild( link );
			} else {
				nameWrap.appendChild( el( 'span', 'sscp-migration-customer__name', entry.user || '' ) );
			}
			if ( entry.email ) {
				nameWrap.appendChild( el( 'span', 'sscp-migration-customer__email', entry.email ) );
			}
			customer.appendChild( nameWrap );
			tr.appendChild( customer );

			var result = el( 'td', 'sscp-migration-col-result' );
			var pill = el( 'span', 'sscp-migration-status sscp-migration-status--' + entry.status );
			var pillIcon = el( 'span', 'dashicons ' + actionIcon( entry.action ) );
			pillIcon.setAttribute( 'aria-hidden', 'true' );
			pill.appendChild( pillIcon );
			pill.appendChild( document.createTextNode( statusLabel( entry.status ) ) );
			result.appendChild( pill );
			tr.appendChild( result );

			tr.appendChild( el( 'td', 'sscp-migration-col-details', entry.message || '' ) );

			var change = el( 'td', 'sscp-migration-col-change' );
			if ( entry.amount_text ) {
				var positive = parseFloat( entry.amount ) >= 0;
				change.appendChild( el( 'span', positive ? 'sscp-amount-positive' : 'sscp-amount-negative', ( positive ? '+' : '−' ) + entry.amount_text.replace( /^-/, '' ) ) );
			} else {
				change.appendChild( el( 'span', 'sscp-migration-muted', '—' ) );
			}
			tr.appendChild( change );

			var balance = el( 'td', 'sscp-migration-col-balance' );
			if ( entry.after_text ) {
				balance.appendChild( el( 'span', null, entry.after_text ) );
			} else {
				balance.appendChild( el( 'span', 'sscp-migration-muted', '—' ) );
			}
			tr.appendChild( balance );

			return tr;
		}

		function appendEntries( entries ) {
			entries.forEach( function ( entry ) {
				if ( entry.status === 'notice' ) {
					state.entries.push( entry );
					var notice = el( 'div', 'sscp-migration-notice' );
					var icon = el( 'span', 'dashicons dashicons-warning' );
					icon.setAttribute( 'aria-hidden', 'true' );
					notice.appendChild( icon );
					notice.appendChild( el( 'span', null, entry.message || '' ) );
					$notices.append( notice );
					return;
				}

				state.entries.push( entry );
				var row = buildRow( entry );
				if ( state.filter !== 'all' && state.filter !== entry.status ) {
					row.hidden = true;
				}
				$rows.append( row );
			} );

			applyFilter();
		}

		function applyFilter() {
			var visible = 0;
			$rows.children().each( function () {
				var match = state.filter === 'all' || this.getAttribute( 'data-status' ) === state.filter;
				this.hidden = ! match;
				if ( match ) {
					visible++;
				}
			} );
			$empty.attr( 'hidden', visible > 0 || state.entries.length === 0 );
			renderFilters();
		}

		function updateProgress() {
			var percent = state.total > 0 ? Math.min( 100, Math.round( ( state.processed / state.total ) * 100 ) ) : 0;
			$progressFill.css( 'width', percent + '%' ).find( 'span' ).text( percent + '%' );
			$progressText.text( format( string( 'progress', 'Checked %1$s of %2$s customers' ), numberFormat( state.processed ), numberFormat( state.total ) ) );
		}

		function mergeCounts( counts ) {
			if ( ! counts ) {
				return;
			}
			[ 'updated', 'unchanged', 'skipped', 'errors', 'vouchers', 'history' ].forEach( function ( key ) {
				state.counts[ key ] += parseInt( counts[ key ], 10 ) || 0;
			} );
			state.counts.amount += parseFloat( counts.amount ) || 0;
		}

		function toggleRunning( running ) {
			state.running = running;
			$startButton.prop( 'disabled', running );
			$pluginSelect.prop( 'disabled', running );
			$optionsBody.find( 'input' ).prop( 'disabled', running );
			if ( running ) {
				$stopButton.removeAttr( 'hidden' ).prop( 'disabled', false ).text( string( 'stop', 'Stop' ) );
			} else {
				$stopButton.attr( 'hidden', true );
				syncOptionState();
			}
		}

		function renderNextSteps() {
			var source = currentSource();
			var label  = source ? source.label : state.plugin;

			$notices.find( '.sscp-migration-next' ).remove();

			var box = el( 'div', 'sscp-migration-next' );
			var head = el( 'div', 'sscp-migration-next__head' );
			var icon = el( 'span', 'dashicons dashicons-visibility' );
			icon.setAttribute( 'aria-hidden', 'true' );
			head.appendChild( icon );
			head.appendChild( el( 'strong', null, string( 'nextTitle', 'Before you deactivate the old plugin' ) ) );
			box.appendChild( head );

			var steps = [ format( string( 'nextCompare', '' ), label ) ];
			if ( state.migrateData.indexOf( 'vouchers' ) !== -1 ) {
				steps.push( string( 'nextVouchers', '' ) );
			}
			if ( state.migrateData.indexOf( 'history' ) !== -1 ) {
				steps.push( string( 'nextHistory', '' ) );
			}
			steps.push( string( 'nextSkipped', '' ) );
			steps.push( format( string( 'nextDeactivate', '' ), label ) );

			var list = el( 'ol', 'sscp-migration-next__list' );
			steps.forEach( function ( step ) {
				if ( step ) {
					list.appendChild( el( 'li', null, step ) );
				}
			} );
			box.appendChild( list );

			$notices.prepend( box );
		}

		function finish( kind ) {
			toggleRunning( false );
			$results.addClass( 'is-' + kind );
			$download.removeAttr( 'hidden' );

			if ( kind === 'complete' ) {
				$resultsTitle.text( string( 'completed', 'Migration complete' ) );
				$resultsHelp.text( string( 'completedHelp', '' ) );
				renderNextSteps();
			} else if ( kind === 'stopped' ) {
				$resultsTitle.text( string( 'stopped', 'Migration stopped' ) );
				$resultsHelp.text( string( 'stoppedHelp', '' ) );
			}
			renderStats();
		}

		function processBatch() {
			if ( ! state.running ) {
				return;
			}

			if ( state.stopRequested ) {
				finish( 'stopped' );
				return;
			}

			$.post( settings.ajaxUrl, {
				action: 'sscp_migration_process_batch',
				nonce: settings.nonce || '',
				plugin: state.plugin,
				mode: state.mode,
				offset: state.offset,
				migrate_data: state.migrateData,
				running_amount: state.counts.amount
			} ).done( function ( response ) {
				if ( ! response || ! response.success ) {
					var errorMessage = string( 'genericError', 'Unexpected response from the server.' );
					if ( response && response.data && response.data.message ) {
						errorMessage = response.data.message;
					}
					appendEntries( [ { status: 'notice', action: 'general', message: errorMessage } ] );
					$results.addClass( 'is-error' );
					finish( 'stopped' );
					return;
				}

				var data = response.data || {};

				state.total     = parseInt( data.total, 10 ) || state.total;
				state.processed += parseInt( data.processed, 10 ) || 0;

				mergeCounts( data.counts );
				if ( data.counts && typeof data.counts.running_amount_text !== 'undefined' ) {
					state.counts.amountText = data.counts.running_amount_text;
				}

				if ( Array.isArray( data.entries ) ) {
					appendEntries( data.entries );
				}

				updateProgress();
				renderStats();

				var nextOffset = parseInt( data.next_offset, 10 );
				if ( isNaN( nextOffset ) ) {
					nextOffset = state.offset + ( settings.batchSize || 20 );
				}
				state.offset = nextOffset;

				if ( data.complete ) {
					state.processed = state.total;
					updateProgress();
					finish( 'complete' );
					return;
				}

				window.setTimeout( processBatch, 150 );
			} ).fail( function ( jqXHR ) {
				var fallback = 'Request failed.';
				if ( jqXHR && jqXHR.responseJSON && jqXHR.responseJSON.data && jqXHR.responseJSON.data.message ) {
					fallback = jqXHR.responseJSON.data.message;
				} else if ( jqXHR && jqXHR.statusText ) {
					fallback = jqXHR.statusText;
				}
				appendEntries( [ { status: 'notice', action: 'general', message: format( string( 'failed', 'Migration request failed: %s' ), fallback ) } ] );
				$results.addClass( 'is-error' );
				finish( 'stopped' );
			} );
		}

		function downloadCsv() {
			var header = [ 'Customer', 'Email', 'User ID', 'Result', 'Type', 'Details', 'Change', 'Balance before', 'Balance after' ];
			var lines  = [ header ];

			state.entries.forEach( function ( entry ) {
				if ( entry.status === 'notice' ) {
					return;
				}
				lines.push( [
					entry.user || '',
					entry.email || '',
					entry.user_id || '',
					statusLabel( entry.status ),
					entry.action || '',
					entry.message || '',
					entry.amount_text || '',
					entry.before_text || '',
					entry.after_text || ''
				] );
			} );

			var csv = lines.map( function ( row ) {
				return row.map( function ( cell ) {
					var value = String( cell ).replace( /"/g, '""' );
					return '"' + value + '"';
				} ).join( ',' );
			} ).join( '\r\n' );

			var blob = new Blob( [ '﻿' + csv ], { type: 'text/csv;charset=utf-8;' } );
			var url  = window.URL.createObjectURL( blob );
			var a    = document.createElement( 'a' );
			a.href = url;
			a.download = 'store-credit-migration-' + ( state.plugin || 'results' ) + '.csv';
			document.body.appendChild( a );
			a.click();
			document.body.removeChild( a );
			window.setTimeout( function () {
				window.URL.revokeObjectURL( url );
			}, 1000 );
		}

		/* ------------------------------------------------------------------
		 * Events
		 * ---------------------------------------------------------------- */

		$pluginSelect.on( 'change', function () {
			if ( state.running ) {
				return;
			}
			state.plugin = $( this ).val();
			var source = currentSource();
			renderDetails( source );
			renderOptions( source );
			loadPreview( state.plugin );
		} );

		$optionsBody.on( 'change', 'input', syncOptionState );

		$filters.on( 'click', '.sscp-migration-filter', function () {
			state.filter = $( this ).attr( 'data-filter' ) || 'all';
			applyFilter();
		} );

		$stopButton.on( 'click', function () {
			if ( ! state.running ) {
				return;
			}
			state.stopRequested = true;
			$( this ).prop( 'disabled', true );
		} );

		$download.on( 'click', downloadCsv );

		$form.on( 'submit', function ( event ) {
			event.preventDefault();

			if ( state.running ) {
				return;
			}

			var plugin = $pluginSelect.val();
			if ( ! plugin ) {
				window.alert( string( 'selectPlugin', 'Please select a plugin before starting the migration.' ) );
				return;
			}

			var selection = collectSelection();
			if ( selection.data.length === 0 ) {
				window.alert( string( 'selectData', 'Please select at least one thing to migrate.' ) );
				return;
			}

			if ( ! window.confirm( string( 'confirm', 'Start the migration now?' ) ) ) {
				return;
			}

			state.plugin        = plugin;
			state.mode          = selection.mode;
			state.migrateData   = selection.data;
			state.offset        = 0;
			state.stopRequested = false;

			resetResults();
			toggleRunning( true );
			updateProgress();

			$( 'html, body' ).animate( { scrollTop: $results.offset().top - 40 }, 250 );

			processBatch();
		} );

		// Restore a previously chosen plugin if the browser kept the select value.
		if ( $pluginSelect.val() ) {
			$pluginSelect.trigger( 'change' );
		}

	} );
} )( jQuery );
