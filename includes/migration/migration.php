<?php
/**
 * Migration tools for importing balances from other wallet/points plugins.
 *
 * Mirrors the migration experience of the Simple Points and Rewards plugin,
 * but imports a money balance into a user's store credit account.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Load source-specific migration helpers.
$sscp_migration_autoload_files = array(
	SSCP_PLUGIN_PATH . 'includes/migration/terawallet.php',
);

foreach ( $sscp_migration_autoload_files as $sscp_migration_file ) {
	if ( file_exists( $sscp_migration_file ) ) {
		require_once $sscp_migration_file;
	}
}

/**
 * Return the supported migration source plugins.
 *
 * @return array
 */
function sscp_migration_get_plugin_definitions() {
	$plugins = array(
		'terawallet' => array(
			'label'              => esc_html__( 'Wallet for WooCommerce (TeraWallet)', 'relywp-store-credit-wallet' ),
			'plugin_files'       => array( 'woo-wallet/woo-wallet.php' ),
			'is_active_callback' => function () {
				return function_exists( 'woo_wallet' ) || class_exists( 'WOO_Wallet' );
			},
		),
	);

	/**
	 * Allow custom integrations or overrides for migration plugin definitions.
	 *
	 * @param array $plugins Plugin definitions.
	 */
	return apply_filters( 'sscp_migration_plugin_definitions', $plugins );
}

/**
 * Retrieve an array of supported plugins that are currently active.
 *
 * @return array
 */
function sscp_migration_get_active_plugins() {
	static $cache = null;

	if ( null !== $cache ) {
		return $cache;
	}

	$definitions = sscp_migration_get_plugin_definitions();
	$active      = array();

	if ( empty( $definitions ) || ! is_array( $definitions ) ) {
		$cache = array();
		return $cache;
	}

	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	foreach ( $definitions as $key => $data ) {
		$plugin_files = array();
		if ( ! empty( $data['plugin_files'] ) && is_array( $data['plugin_files'] ) ) {
			$plugin_files = array_filter( array_map( 'strval', $data['plugin_files'] ) );
		}

		$detection = isset( $data['is_active_callback'] ) ? $data['is_active_callback'] : null;
		$detected  = false;

		// Check plugin files first.
		if ( ! empty( $plugin_files ) ) {
			foreach ( $plugin_files as $plugin_file ) {
				if ( $plugin_file && is_plugin_active( $plugin_file ) ) {
					$detected = true;
					break;
				}
			}
		}

		// If not detected via plugin files, try the callback.
		if ( ! $detected && is_callable( $detection ) ) {
			$detected = (bool) call_user_func( $detection, $data, $key );
		}

		/**
		 * Filter detection per plugin.
		 *
		 * @param bool   $detected Whether detected.
		 * @param array  $data     Plugin definition data.
		 * @param string $key      Plugin key.
		 */
		$detected = (bool) apply_filters( 'sscp_migration_plugin_detected', $detected, $data, $key );

		if ( $detected ) {
			$active[ $key ] = $data;
		}
	}

	$cache = $active;

	return $active;
}

/**
 * Determine if any supported plugins are active.
 *
 * @return bool
 */
function sscp_migration_has_supported_plugins() {
	$active = sscp_migration_get_active_plugins();

	return ! empty( $active );
}

/**
 * Register the migration page slug so plugin admin assets load on it.
 *
 * @param array $slugs Existing admin page slugs.
 * @return array
 */
function sscp_migration_register_page_slug( $slugs ) {
	$slugs[] = 'sscp-migration';

	return $slugs;
}
add_filter( 'sscp_admin_page_slugs', 'sscp_migration_register_page_slug' );

add_action( 'admin_menu', 'sscp_register_migration_admin_menu', 60 );
/**
 * Register the migration submenu when a supported plugin is active.
 */
function sscp_register_migration_admin_menu() {
	if ( ! sscp_migration_has_supported_plugins() ) {
		return;
	}

	add_submenu_page(
		'sscp-settings',
		esc_html__( 'Migration', 'relywp-store-credit-wallet' ),
		esc_html__( 'Migration', 'relywp-store-credit-wallet' ),
		'manage_woocommerce',
		'sscp-migration',
		'sscp_render_migration_admin_page'
	);
}

add_action( 'admin_enqueue_scripts', 'sscp_migration_enqueue_assets' );
/**
 * Enqueue migration page assets.
 *
 * @param string $hook Current admin hook suffix.
 */
function sscp_migration_enqueue_assets( $hook ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page detection.
	$current_page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';

	if ( 'sscp-migration' !== $current_page ) {
		return;
	}

	$css_url = SSCP_PLUGIN_URL . 'assets/css/';
	$js_url  = SSCP_PLUGIN_URL . 'assets/js/';

	wp_enqueue_style( 'sscp-admin-migration', $css_url . 'admin-migration.css', array( 'sscp-admin-settings' ), SSCP_VERSION );
	wp_enqueue_script( 'sscp-admin-migration', $js_url . 'admin-migration.js', array( 'jquery' ), SSCP_VERSION, true );

	$active_plugins = sscp_migration_get_active_plugins();
	$plugin_labels  = array();

	foreach ( $active_plugins as $key => $data ) {
		$plugin_labels[ $key ] = isset( $data['label'] ) ? $data['label'] : $key;
	}

	/* translators: 1: source plugin name, 2: migration mode (add or override). */
	$starting_msg = esc_html__( 'Starting migration from %1$s using %2$s mode.', 'relywp-store-credit-wallet' );
	/* translators: %s: error message returned by the server. */
	$failed_msg = esc_html__( 'Migration request failed: %s', 'relywp-store-credit-wallet' );

	wp_localize_script( 'sscp-admin-migration', 'sscpMigration', array(
		'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
		'nonce'     => wp_create_nonce( 'sscp_migration_nonce' ),
		'batchSize' => sscp_migration_get_batch_size(),
		'plugins'   => $plugin_labels,
		'strings'   => array(
			'selectPlugin' => esc_html__( 'Please select a plugin before starting the migration.', 'relywp-store-credit-wallet' ),
			'selectData'   => esc_html__( 'Please select at least one data field to migrate.', 'relywp-store-credit-wallet' ),
			'starting'     => $starting_msg,
			'completed'    => esc_html__( 'Migration completed. Please review and verify the amounts.', 'relywp-store-credit-wallet' ),
			'failed'       => $failed_msg,
			'modeAdd'      => esc_html__( 'add', 'relywp-store-credit-wallet' ),
			'modeOverride' => esc_html__( 'override', 'relywp-store-credit-wallet' ),
			'genericError' => esc_html__( 'Unexpected response from the server.', 'relywp-store-credit-wallet' ),
		),
	) );
}

/**
 * Render the migration admin page.
 */
function sscp_render_migration_admin_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'relywp-store-credit-wallet' ) );
	}

	$active_plugins = sscp_migration_get_active_plugins();

	sscp_render_admin_header( esc_html__( 'Migration', 'relywp-store-credit-wallet' ) );
	?>
	<div class="wrap sscp-admin-page sscp-migration-page">
		<?php if ( empty( $active_plugins ) ) : ?>
			<div class="notice notice-warning"><p><?php esc_html_e( 'No supported plugins are currently active.', 'relywp-store-credit-wallet' ); ?></p></div>
		<?php else : ?>
			<div class="sscp-info-box">
				<h3><?php esc_html_e( 'Migrate balances into store credit', 'relywp-store-credit-wallet' ); ?></h3>
				<p><?php esc_html_e( 'Import existing wallet or points balances from another plugin into your customers’ store credit accounts. A backup is recommended before proceeding.', 'relywp-store-credit-wallet' ); ?></p>
			</div>

			<form id="sscp-migration-form" method="post">
				<?php wp_nonce_field( 'sscp_migration_nonce', 'sscp_migration_nonce_field' ); ?>

				<table class="form-table" role="presentation"><tbody>
					<tr>
						<th scope="row"><label for="sscp_migration_plugin"><?php esc_html_e( 'Source plugin', 'relywp-store-credit-wallet' ); ?></label></th>
						<td>
							<select id="sscp_migration_plugin" name="sscp_migration_plugin" class="regular-text">
								<option value=""><?php esc_html_e( 'Select a plugin…', 'relywp-store-credit-wallet' ); ?></option>
								<?php foreach ( $active_plugins as $key => $data ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( isset( $data['label'] ) ? $data['label'] : $key ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Choose the plugin you want to migrate balances from.', 'relywp-store-credit-wallet' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="sscp_migration_mode"><?php esc_html_e( 'Migration type', 'relywp-store-credit-wallet' ); ?></label></th>
						<td>
							<select id="sscp_migration_mode" name="sscp_migration_mode" class="regular-text">
								<option value="override"><?php esc_html_e( 'Override current credit with the source balance', 'relywp-store-credit-wallet' ); ?></option>
								<option value="add"><?php esc_html_e( 'Add the source balance to current credit', 'relywp-store-credit-wallet' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Choose whether to replace existing balances or add to them.', 'relywp-store-credit-wallet' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php esc_html_e( 'Data to migrate', 'relywp-store-credit-wallet' ); ?></th>
						<td>
							<fieldset>
								<label><input type="checkbox" name="sscp_migration_data[]" value="balance" checked="checked"> <?php esc_html_e( 'Current balance', 'relywp-store-credit-wallet' ); ?></label><br>
								<label><input type="checkbox" name="sscp_migration_data[]" value="history"> <?php esc_html_e( 'Transaction history (added to the activity log)', 'relywp-store-credit-wallet' ); ?></label>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Transaction history is imported as activity-log entries for reference only and does not change the credit balance.', 'relywp-store-credit-wallet' ); ?></p>
						</td>
					</tr>
				</tbody></table>

				<p>
					<?php esc_html_e( 'This will update the store credit balance for all customers based on the selected source. A backup is recommended before proceeding.', 'relywp-store-credit-wallet' ); ?>
				</p>

				<p class="submit">
					<button type="submit" id="sscp-migration-start" class="button button-primary"><?php esc_html_e( 'Start migration', 'relywp-store-credit-wallet' ); ?></button>
					<span class="spinner" style="float:none;"></span>
				</p>
			</form>

			<div id="sscp-migration-log" class="sscp-migration-log" aria-live="polite" aria-atomic="false">
				<h2><?php esc_html_e( 'Migration log', 'relywp-store-credit-wallet' ); ?></h2>
				<div class="sscp-migration-log__entries"></div>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Fetch the balance from the selected source plugin for a user.
 *
 * @param int    $user_id User ID.
 * @param string $plugin  Plugin key.
 * @return array {
 *     @type float|null $balance Current balance, or null when unavailable.
 * }
 */
function sscp_migration_get_external_data( $user_id, $plugin ) {
	$data = array(
		'balance' => null,
	);

	switch ( $plugin ) {
		case 'terawallet':
			$wallet_data = sscp_migrate_terawallet_get_user_data( $user_id );
			if ( $wallet_data && isset( $wallet_data['balance'] ) ) {
				$data['balance'] = $wallet_data['balance'];
			}
			break;
	}

	/**
	 * Filter the raw data retrieved from an external plugin before usage.
	 *
	 * @param array  $data    Raw data array.
	 * @param int    $user_id User ID.
	 * @param string $plugin  Plugin key.
	 */
	$data = apply_filters( 'sscp_migration_external_data', $data, $user_id, $plugin );

	$value = isset( $data['balance'] ) ? $data['balance'] : null;
	if ( '' === $value || null === $value ) {
		$data['balance'] = null;
	} else {
		$data['balance'] = is_numeric( $value ) ? (float) $value : null;
	}

	return $data;
}

/**
 * Fetch the transaction history from the selected source plugin for a user.
 *
 * @param int    $user_id User ID.
 * @param string $plugin  Plugin key.
 * @return array List of transactions, each with keys: id, type, amount, note, date.
 */
function sscp_migration_get_external_transactions( $user_id, $plugin ) {
	$transactions = array();

	switch ( $plugin ) {
		case 'terawallet':
			$transactions = sscp_migrate_terawallet_get_transactions( $user_id );
			break;
	}

	if ( ! is_array( $transactions ) ) {
		$transactions = array();
	}

	/**
	 * Filter the transaction history retrieved from an external plugin.
	 *
	 * @param array  $transactions List of transactions.
	 * @param int    $user_id      User ID.
	 * @param string $plugin       Plugin key.
	 */
	return apply_filters( 'sscp_migration_external_transactions', $transactions, $user_id, $plugin );
}

/**
 * Import a user's source transaction history into the store credit activity log.
 *
 * History rows are recorded for reference only and do not change the credit
 * balance. Already-imported rows are skipped so the import is repeatable.
 *
 * @param int    $user_id      User ID.
 * @param string $plugin_key   Plugin key.
 * @param string $plugin_label Human readable plugin label.
 * @param string $user_name    User display name.
 * @return string Log line for this user, or empty string when nothing happened.
 */
function sscp_migration_import_history( $user_id, $plugin_key, $plugin_label, $user_name ) {
	global $wpdb;

	$user_id      = absint( $user_id );
	$transactions = sscp_migration_get_external_transactions( $user_id, $plugin_key );

	if ( empty( $transactions ) ) {
		return '';
	}

	$table = sscp_log_table();

	// Collect references already imported for this user to avoid duplicates.
	$ref_prefix = $plugin_key . ':';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read.
	$existing_refs = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT reference FROM %i WHERE user_id = %d AND reference LIKE %s",
			$table,
			$user_id,
			$wpdb->esc_like( $ref_prefix ) . '%'
		)
	);
	$existing_refs = is_array( $existing_refs ) ? array_flip( $existing_refs ) : array();

	$imported   = 0;
	$skipped    = 0;
	$running    = 0.0;

	foreach ( $transactions as $transaction ) {
		$amount = isset( $transaction['amount'] ) ? round( (float) $transaction['amount'], 4 ) : 0.0;

		// Maintain a reconstructed running balance across the full history.
		$running   = round( $running + $amount, 4 );
		$reference = $ref_prefix . ( isset( $transaction['id'] ) ? (int) $transaction['id'] : 0 );

		if ( isset( $existing_refs[ $reference ] ) ) {
			$skipped++;
			continue;
		}

		$note = isset( $transaction['note'] ) ? sanitize_text_field( (string) $transaction['note'] ) : '';
		$date = isset( $transaction['date'] ) ? $transaction['date'] : '';
		$time = $date ? strtotime( $date ) : false;
		$created_at = $time ? gmdate( 'Y-m-d H:i:s', $time ) : current_time( 'mysql' );

		$data = array(
			'user_id'       => $user_id,
			'amount'        => $amount,
			'balance_after' => $running,
			'type'          => 'migration',
			'note'          => $note,
			'reference'     => $reference,
			'order_id'      => 0,
			'voucher_id'    => 0,
			'created_at'    => $created_at,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table insert.
		$inserted = $wpdb->insert( $table, $data, array( '%d', '%f', '%f', '%s', '%s', '%s', '%d', '%d', '%s' ) );

		if ( $inserted ) {
			$imported++;
		}
	}

	if ( 0 === $imported && $skipped > 0 ) {
		return sprintf(
			/* translators: 1: user display name, 2: user ID, 3: number of transactions. */
			esc_html__( '%1$s (#%2$d): history already imported (%3$s entries).', 'relywp-store-credit-wallet' ),
			esc_html( $user_name ),
			(int) $user_id,
			esc_html( number_format_i18n( $skipped ) )
		);
	}

	if ( 0 === $imported ) {
		return '';
	}

	if ( $skipped > 0 ) {
		return sprintf(
			/* translators: 1: user display name, 2: user ID, 3: imported count, 4: source plugin, 5: skipped count. */
			esc_html__( '%1$s (#%2$d): imported %3$s history entries from %4$s (%5$s already present).', 'relywp-store-credit-wallet' ),
			esc_html( $user_name ),
			(int) $user_id,
			esc_html( number_format_i18n( $imported ) ),
			esc_html( $plugin_label ),
			esc_html( number_format_i18n( $skipped ) )
		);
	}

	return sprintf(
		/* translators: 1: user display name, 2: user ID, 3: imported count, 4: source plugin. */
		esc_html__( '%1$s (#%2$d): imported %3$s history entries from %4$s.', 'relywp-store-credit-wallet' ),
		esc_html( $user_name ),
		(int) $user_id,
		esc_html( number_format_i18n( $imported ) ),
		esc_html( $plugin_label )
	);
}

/**
 * Return the batch size for migration requests.
 *
 * @return int
 */
function sscp_migration_get_batch_size() {
	$size = (int) apply_filters( 'sscp_migration_batch_size', 20 );

	return $size > 0 ? $size : 2;
}

add_action( 'wp_ajax_sscp_migration_process_batch', 'sscp_migration_process_batch' );
/**
 * Process a migration batch via AJAX.
 */
function sscp_migration_process_batch() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( array( 'message' => esc_html__( 'Insufficient permissions.', 'relywp-store-credit-wallet' ) ), 403 );
	}

	check_ajax_referer( 'sscp_migration_nonce', 'nonce' );

	$plugin = isset( $_POST['plugin'] ) ? sanitize_key( wp_unslash( $_POST['plugin'] ) ) : '';
	$mode   = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'override';
	$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;

	// Get selected data fields to migrate.
	$migrate_data = array();
	if ( isset( $_POST['migrate_data'] ) && is_array( $_POST['migrate_data'] ) ) {
		$allowed_fields = array( 'balance', 'history' );
		foreach ( array_map( 'sanitize_key', wp_unslash( $_POST['migrate_data'] ) ) as $field ) {
			if ( in_array( $field, $allowed_fields, true ) ) {
				$migrate_data[] = $field;
			}
		}
	}

	// Default to balance when nothing valid was selected.
	if ( empty( $migrate_data ) ) {
		$migrate_data = array( 'balance' );
	}

	$active_plugins = sscp_migration_get_active_plugins();

	if ( ! $plugin || ! isset( $active_plugins[ $plugin ] ) ) {
		wp_send_json_error( array( 'message' => esc_html__( 'Selected plugin is not available for migration.', 'relywp-store-credit-wallet' ) ), 400 );
	}

	if ( ! in_array( $mode, array( 'override', 'add' ), true ) ) {
		wp_send_json_error( array( 'message' => esc_html__( 'Invalid migration mode.', 'relywp-store-credit-wallet' ) ), 400 );
	}

	$batch_size = sscp_migration_get_batch_size();

	$args = array(
		'number'      => $batch_size,
		'offset'      => $offset,
		'fields'      => 'ids',
		'orderby'     => 'ID',
		'order'       => 'ASC',
		'count_total' => true,
	);

	$query    = new WP_User_Query( $args );
	$user_ids = $query->get_results();
	$total    = (int) $query->get_total();

	if ( empty( $user_ids ) ) {
		wp_send_json_success( array(
			'entries'     => array(),
			'complete'    => true,
			'next_offset' => $offset,
			'processed'   => 0,
			'total'       => $total,
		) );
	}

	$plugin_label = isset( $active_plugins[ $plugin ]['label'] ) ? $active_plugins[ $plugin ]['label'] : $plugin;
	$entries      = array();
	$processed    = 0;

	$do_balance = in_array( 'balance', $migrate_data, true );
	$do_history = in_array( 'history', $migrate_data, true );

	foreach ( $user_ids as $user_id ) {
		$user = get_userdata( $user_id );
		/* translators: %d: user ID. */
		$name = $user ? $user->display_name : sprintf( esc_html__( 'User #%d', 'relywp-store-credit-wallet' ), (int) $user_id );

		if ( $do_balance ) {
			$external_data  = sscp_migration_get_external_data( $user_id, $plugin );
			$source_balance = is_array( $external_data ) && array_key_exists( 'balance', $external_data ) ? $external_data['balance'] : null;

			if ( null === $source_balance ) {
				// The source plugin holds no wallet for this customer at all. Treating
				// that as a zero balance would, in override mode, wipe any store credit
				// they already hold here - so skip them instead. ("Add" mode has nothing
				// to add either way.)
				$entries[] = sprintf(
					/* translators: 1: user display name, 2: user ID, 3: source plugin. */
					esc_html__( '%1$s (#%2$d): no balance found in %3$s - skipped.', 'relywp-store-credit-wallet' ),
					esc_html( $name ),
					(int) $user_id,
					esc_html( $plugin_label )
				);
			} else {
				$result = sscp_migration_apply_balance( $user_id, $source_balance, $mode, $plugin, $plugin_label, $name );

				if ( $result ) {
					$entries[] = $result;
				}
			}
		}

		if ( $do_history ) {
			$history_result = sscp_migration_import_history( $user_id, $plugin, $plugin_label, $name );

			if ( $history_result ) {
				$entries[] = $history_result;
			}
		}

		$processed++;
	}

	$next_offset = $offset + count( $user_ids );
	$complete    = ( $next_offset >= $total );

	// Reaching completion means the source plugin is still active (its data was
	// just read above), so every migrated balance now exists in both systems.
	if ( $complete ) {
		$entries[] = sprintf(
			/* translators: %s: source plugin name. */
			esc_html__( 'Important: %s is still active - deactivate it now so customers cannot spend the same balance in both systems.', 'relywp-store-credit-wallet' ),
			esc_html( $plugin_label )
		);
	}

	wp_send_json_success( array(
		'entries'     => $entries,
		'complete'    => $complete,
		'next_offset' => $next_offset,
		'processed'   => $processed,
		'total'       => $total,
	) );
}

/**
 * Apply a migrated balance to a user's store credit account.
 *
 * @param int    $user_id        User ID.
 * @param float  $source_balance Balance from the source plugin.
 * @param string $mode           Migration mode (override|add).
 * @param string $plugin_key     Plugin key.
 * @param string $plugin_label   Human readable plugin label.
 * @param string $user_name      User display name.
 * @return string Log line for this user.
 */
function sscp_migration_apply_balance( $user_id, $source_balance, $mode, $plugin_key, $plugin_label, $user_name ) {
	$source_balance = max( 0, round( (float) $source_balance, 4 ) );

	/**
	 * Filter the normalized source balance before it is applied.
	 *
	 * @param float  $source_balance Source balance.
	 * @param int    $user_id        User ID.
	 * @param string $mode           Migration mode.
	 * @param string $plugin_key     Source plugin key.
	 */
	$source_balance = max( 0, (float) apply_filters( 'sscp_migration_normalized_balance', $source_balance, $user_id, $mode, $plugin_key ) );

	$current = sscp_get_balance( $user_id );
	$note    = sprintf(
		/* translators: %s: source plugin name. */
		esc_html__( 'Migrated from %s', 'relywp-store-credit-wallet' ),
		$plugin_label
	);

	if ( 'add' === $mode ) {
		if ( $source_balance <= 0 ) {
			return sprintf(
				/* translators: 1: user display name, 2: user ID. */
				esc_html__( '%1$s (#%2$d): no credit added (source balance is 0).', 'relywp-store-credit-wallet' ),
				esc_html( $user_name ),
				(int) $user_id
			);
		}

		// "Add" mode is not idempotent, so a lost AJAX response (the batch retries
		// the same offset) or a second run would add the source balance again.
		// Claim a one-time per-user, per-source marker under a lock so each
		// customer's balance is imported at most once.
		$marker  = '_sscp_migrated_add_' . sanitize_key( $plugin_key );
		$lock    = 'migrate_add_' . (int) $user_id . '_' . sanitize_key( $plugin_key );
		$claimed = sscp_acquire_lock( $lock );

		// If locks work but this one is held, another request is importing this user
		// right now - skip to avoid adding the balance twice. On GET_LOCK-less hosts we
		// proceed and rely on the marker below (read authoritatively next).
		if ( ! $claimed && sscp_locks_supported() ) {
			return sprintf(
				/* translators: 1: user display name, 2: user ID. */
				esc_html__( '%1$s (#%2$d): import already in progress - skipped.', 'relywp-store-credit-wallet' ),
				esc_html( $user_name ),
				(int) $user_id
			);
		}

		// Read the marker authoritatively: a persistent object cache may hold a stale
		// value another request just wrote for this user.
		wp_cache_delete( $user_id, 'user_meta' );

		if ( get_user_meta( $user_id, $marker, true ) ) {
			if ( $claimed ) {
				sscp_release_lock( $lock );
			}
			return sprintf(
				/* translators: 1: user display name, 2: user ID, 3: source plugin. */
				esc_html__( '%1$s (#%2$d): already imported from %3$s - skipped.', 'relywp-store-credit-wallet' ),
				esc_html( $user_name ),
				(int) $user_id,
				esc_html( $plugin_label )
			);
		}

		// Claim the marker BEFORE adjusting the balance. A crash between the two
		// writes now costs one missed import (visible by comparing balances with
		// the source plugin) instead of one doubled balance (invisible).
		update_user_meta( $user_id, $marker, current_time( 'mysql' ) );
		$new_balance = sscp_adjust_balance( $user_id, $source_balance, 'migration', $note, array( 'reference' => $plugin_key ) );

		if ( $claimed ) {
			sscp_release_lock( $lock );
		}

		return sprintf(
			/* translators: 1: user display name, 2: user ID, 3: amount added, 4: source plugin, 5: new balance. */
			esc_html__( '%1$s (#%2$d): added %3$s from %4$s. New balance: %5$s.', 'relywp-store-credit-wallet' ),
			esc_html( $user_name ),
			(int) $user_id,
			esc_html( sscp_format_credit_plain( $source_balance ) ),
			esc_html( $plugin_label ),
			esc_html( sscp_format_credit_plain( $new_balance ) )
		);
	}

	// Override mode: set the balance to match the source amount.
	$delta = round( $source_balance - $current, 4 );

	if ( abs( $delta ) < 0.00005 ) {
		return sprintf(
			/* translators: 1: user display name, 2: user ID, 3: current balance. */
			esc_html__( '%1$s (#%2$d): no change required (already %3$s).', 'relywp-store-credit-wallet' ),
			esc_html( $user_name ),
			(int) $user_id,
			esc_html( sscp_format_credit_plain( $current ) )
		);
	}

	$new_balance = sscp_adjust_balance( $user_id, $delta, 'migration', $note, array( 'reference' => $plugin_key ) );

	return sprintf(
		/* translators: 1: user display name, 2: user ID, 3: new balance, 4: previous balance. */
		esc_html__( '%1$s (#%2$d): set balance to %3$s (was %4$s).', 'relywp-store-credit-wallet' ),
		esc_html( $user_name ),
		(int) $user_id,
		esc_html( sscp_format_credit_plain( $new_balance ) ),
		esc_html( sscp_format_credit_plain( $current ) )
	);
}
