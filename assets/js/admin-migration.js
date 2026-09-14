/**
 * RelyWP Store Credit - migration tool (batched AJAX runner).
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

		var $pluginSelect   = $( '#sscp_migration_plugin' );
		var $modeSelect     = $( '#sscp_migration_mode' );
		var $dataCheckboxes = $( 'input[name="sscp_migration_data[]"]' );
		var $startButton    = $( '#sscp-migration-start' );
		var $spinner        = $form.find( '.spinner' );
		var $log            = $( '#sscp-migration-log' );
		var $entries        = $log.find( '.sscp-migration-log__entries' );

		var state = {
			running: false,
			offset: 0,
			plugin: '',
			mode: 'override',
			migrateData: []
		};

		function string( key, fallback ) {
			return settings.strings && settings.strings[ key ] ? settings.strings[ key ] : fallback;
		}

		function appendEntry( message, type ) {
			var entry = document.createElement( 'div' );
			entry.className = 'sscp-migration-log__entry';
			if ( type ) {
				entry.className += ' sscp-migration-log__entry--' + type;
			}
			entry.appendChild( document.createTextNode( message ) );
			$entries.append( entry );

			if ( $entries.length ) {
				$entries.scrollTop( $entries[ 0 ].scrollHeight );
			}
		}

		function toggleRunning( running ) {
			state.running = running;
			$startButton.prop( 'disabled', running );
			if ( $spinner.length ) {
				$spinner[ running ? 'addClass' : 'removeClass' ]( 'is-active' );
			}
		}

		function modeLabel( mode ) {
			if ( mode === 'add' ) {
				return string( 'modeAdd', 'add' );
			}
			return string( 'modeOverride', 'override' );
		}

		function processBatch() {
			if ( ! state.running ) {
				return;
			}

			$.post( settings.ajaxUrl, {
				action: 'sscp_migration_process_batch',
				nonce: settings.nonce || '',
				plugin: state.plugin,
				mode: state.mode,
				offset: state.offset,
				migrate_data: state.migrateData
			} ).done( function ( response ) {
				if ( ! response || ! response.success ) {
					var errorMessage = string( 'genericError', 'Unexpected response from the server.' );
					if ( response && response.data && response.data.message ) {
						errorMessage = response.data.message;
					}
					appendEntry( errorMessage, 'error' );
					toggleRunning( false );
					return;
				}

				var data = response.data || {};
				if ( Array.isArray( data.entries ) ) {
					data.entries.forEach( function ( message ) {
						appendEntry( message, 'log' );
					} );
				}

				var nextOffset = parseInt( data.next_offset, 10 );
				if ( isNaN( nextOffset ) ) {
					nextOffset = state.offset + ( settings.batchSize || 20 );
				}
				state.offset = nextOffset;

				if ( data.complete ) {
					appendEntry( string( 'completed', 'Migration completed. Please review and verify the amounts.' ), 'success' );
					toggleRunning( false );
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

				var message = string( 'failed', 'Migration request failed: %s' ).replace( '%s', fallback );
				appendEntry( message, 'error' );
				toggleRunning( false );
			} );
		}

		$form.on( 'submit', function ( event ) {
			event.preventDefault();

			if ( state.running ) {
				return;
			}

			var plugin = $pluginSelect.val();
			if ( ! plugin ) {
				appendEntry( string( 'selectPlugin', 'Please select a plugin before starting the migration.' ), 'warning' );
				return;
			}

			var selectedData = [];
			$dataCheckboxes.filter( ':checked' ).each( function () {
				selectedData.push( $( this ).val() );
			} );

			if ( selectedData.length === 0 ) {
				appendEntry( string( 'selectData', 'Please select at least one data field to migrate.' ), 'warning' );
				return;
			}

			state.plugin      = plugin;
			state.mode        = $modeSelect.val();
			state.offset      = 0;
			state.migrateData = selectedData;

			var pluginLabel = settings.plugins && settings.plugins[ plugin ] ? settings.plugins[ plugin ] : plugin;
			var humanMode   = modeLabel( state.mode );
			var intro       = string( 'starting', 'Starting migration from %1$s using %2$s mode.' ).replace( '%1$s', pluginLabel ).replace( '%2$s', humanMode );
			appendEntry( '\u2014 ' + intro, 'info' );

			toggleRunning( true );
			processBatch();
		} );
	} );
} )( jQuery );
