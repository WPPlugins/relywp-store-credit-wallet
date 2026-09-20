/**
 * RelyWP Store Credit - Bulk Credit (chunked AJAX runner with progress bar + log).
 *
 * @package RelyWP Store Credit
 */
( function ( $ ) {
	'use strict';

	var settings = window.sscpBulkCredit || {};

	if ( ! settings.ajaxUrl ) {
		return;
	}

	$( function () {
		var $form = $( '#sscp-bulk-credit-form' );
		if ( ! $form.length ) {
			return;
		}

		var $start    = $( '#sscp-bulk-credit-start' );
		var $progress = $( '#sscp-bulk-credit-progress' );
		var $bar      = $progress.find( '.sscp-bulk-progress__bar' );
		var $fill     = $progress.find( '.sscp-bulk-progress__fill' );
		var $status   = $progress.find( '.sscp-bulk-progress__status' );
		var $log      = $progress.find( '.sscp-bulk-progress__log' );

		// Keyset cursor: lastId is the highest user ID processed so far; the server
		// returns the next cursor with each chunk so deleted users can't shift the
		// window the way an offset would.
		var state = { running: false, lastId: 0, done: 0, total: 0, role: 'all', amount: 0, note: '' };

		function string( key, fallback ) {
			return settings.strings && settings.strings[ key ] ? settings.strings[ key ] : fallback;
		}

		// Single-placeholder (%s) template fill.
		function fill( tpl, value ) {
			return String( tpl ).split( '%s' ).join( value );
		}

		function appendEntry( message, type ) {
			var entry = document.createElement( 'div' );
			entry.className = 'sscp-bulk-progress__entry';
			if ( type ) {
				entry.className += ' sscp-bulk-progress__entry--' + type;
			}
			entry.appendChild( document.createTextNode( message ) );
			$log.append( entry );
			if ( $log.length ) {
				$log.scrollTop( $log[ 0 ].scrollHeight );
			}
		}

		function setProgress( done, total ) {
			var pct = total > 0 ? Math.min( 100, Math.round( ( done / total ) * 100 ) ) : 0;
			$fill.css( 'width', pct + '%' ).text( pct + '%' );
			$bar.attr( 'aria-valuenow', pct );
		}

		function setStatus( text ) {
			$status.text( text );
		}

		function toggleRunning( running ) {
			state.running = running;
			$start.prop( 'disabled', running );
		}

		function processChunk() {
			if ( ! state.running ) {
				return;
			}

			$.post( settings.ajaxUrl, {
				action: 'sscp_bulk_credit_process',
				nonce: settings.nonce || '',
				role: state.role,
				amount: state.amount,
				note: state.note,
				last_id: state.lastId
			} ).done( function ( response ) {
				if ( ! response || ! response.success ) {
					var errMsg = ( response && response.data && response.data.message ) || string( 'genericError', 'Unexpected response from the server.' );
					appendEntry( errMsg, 'error' );
					setStatus( fill( string( 'failed', 'Bulk credit failed: %s' ), errMsg ) );
					toggleRunning( false );
					return;
				}

				var data = response.data || {};

				if ( Array.isArray( data.entries ) ) {
					data.entries.forEach( function ( message ) {
						appendEntry( message, 'log' );
					} );
				}

				var lastId = parseInt( data.last_id, 10 );
				if ( ! isNaN( lastId ) ) {
					state.lastId = lastId;
				}

				var done = parseInt( data.done, 10 );
				if ( isNaN( done ) ) {
					done = state.done + ( parseInt( data.processed, 10 ) || 0 );
				}
				state.done = done;

				var total = parseInt( data.total, 10 ) || state.total;
				state.total = total;
				setProgress( Math.min( done, total ), total );

				if ( data.complete ) {
					var done = fill( string( 'completed', 'Completed - added credit to %s customers.' ), String( total ) );
					setStatus( done );
					appendEntry( done, 'success' );
					setProgress( total, total );
					toggleRunning( false );
					return;
				}

				window.setTimeout( processChunk, 100 );
			} ).fail( function ( jqXHR ) {
				var fallback = 'Request failed.';
				if ( jqXHR && jqXHR.responseJSON && jqXHR.responseJSON.data && jqXHR.responseJSON.data.message ) {
					fallback = jqXHR.responseJSON.data.message;
				} else if ( jqXHR && jqXHR.statusText ) {
					fallback = jqXHR.statusText;
				}
				var message = fill( string( 'failed', 'Bulk credit failed: %s' ), fallback );
				appendEntry( message, 'error' );
				setStatus( message );
				toggleRunning( false );
			} );
		}

		$form.on( 'submit', function ( event ) {
			event.preventDefault();

			if ( state.running ) {
				return;
			}

			var amount = parseFloat( $( '#sscp_bulk_amount' ).val() );
			if ( ! amount || amount <= 0 ) {
				window.alert( string( 'invalidAmount', 'Please enter a valid amount.' ) );
				return;
			}

			if ( ! window.confirm( string( 'confirm', 'Add this credit to the selected customers?' ) ) ) {
				return;
			}

			state.role   = $( '#sscp_bulk_role' ).val() || 'all';
			state.amount = amount;
			state.note   = $( '#sscp_bulk_note' ).val() || '';
			state.lastId = 0;
			state.done   = 0;
			state.total  = 0;

			// Reset and reveal the progress UI.
			$log.empty();
			setProgress( 0, 0 );
			$progress.prop( 'hidden', false ).show();
			setStatus( string( 'preparing', 'Preparing…' ) );
			toggleRunning( true );

			// Resolve the target count first, then run the chunks.
			$.post( settings.ajaxUrl, {
				action: 'sscp_bulk_credit_prepare',
				nonce: settings.nonce || '',
				role: state.role,
				amount: state.amount
			} ).done( function ( response ) {
				if ( ! response || ! response.success ) {
					var errMsg = ( response && response.data && response.data.message ) || string( 'genericError', 'Unexpected response from the server.' );
					appendEntry( errMsg, 'error' );
					setStatus( fill( string( 'failed', 'Bulk credit failed: %s' ), errMsg ) );
					toggleRunning( false );
					return;
				}

				var total = parseInt( response.data.total, 10 ) || 0;
				state.total = total;

				if ( 0 === total ) {
					setStatus( string( 'noUsers', 'No customers matched that role.' ) );
					appendEntry( string( 'noUsers', 'No customers matched that role.' ), 'warning' );
					toggleRunning( false );
					return;
				}

				var intro = fill( string( 'starting', 'Adding credit to %s customers…' ), String( total ) );
				setStatus( intro );
				appendEntry( '- ' + intro, 'info' );
				setProgress( 0, total );
				processChunk();
			} ).fail( function () {
				appendEntry( string( 'genericError', 'Unexpected response from the server.' ), 'error' );
				toggleRunning( false );
			} );
		} );
	} );
} )( jQuery );
