<?php
/**
 * Migration tools for importing balances, vouchers and history from other
 * wallet, store credit and gift card plugins.
 *
 * Each supported source plugin lives in its own adapter file under
 * includes/migration/sources/ and describes itself through a definition array
 * (see sscp_migration_get_plugin_definitions() for the shape). The framework in
 * this file handles detection, the admin UI, the preview scan, batched
 * processing and writing into store credit accounts, vouchers and the activity
 * log.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Load source adapters. Each file defines sscp_migration_source_<key>().
$sscp_migration_autoload_files = array(
	'terawallet',
	'account-funds',
	'wpswings-wallet',
	'advanced-coupons',
	'smart-coupons',
	'wt-smart-coupons',
	'wc-store-credit',
	'wc-gift-cards',
	'yith-gift-cards',
	'pw-gift-cards',
);

foreach ( $sscp_migration_autoload_files as $sscp_migration_file ) {
	$sscp_migration_path = SSCP_PLUGIN_PATH . 'includes/migration/sources/' . $sscp_migration_file . '.php';
	if ( file_exists( $sscp_migration_path ) ) {
		require_once $sscp_migration_path;
	}
}
unset( $sscp_migration_autoload_files, $sscp_migration_file, $sscp_migration_path );

/* -------------------------------------------------------------------------
 * Source definitions
 * ---------------------------------------------------------------------- */

/**
 * Return the supported migration source plugins.
 *
 * Definition shape (all keys optional unless noted):
 *
 *   'label'              (required) Human readable plugin name.
 *   'kind'               'wallet' | 'coupons' | 'giftcards'. Controls the UI copy.
 *   'plugin_files'       Plugin basenames checked with is_plugin_active().
 *   'is_active_callback' Fallback detection callback.
 *   'link'               Plugin URL shown in the details panel.
 *   'description'        One or two sentences on what the plugin stores.
 *   'supports'           Any of 'balance', 'history', 'vouchers'.
 *   'balance_callback'   fn( $user_id ) : float|null. Falls back to the sum of items.
 *   'history_callback'   fn( $user_id ) : array of { id, type, amount, note, date }.
 *   'items_callback'     fn( $user_id ) : array of { id, code, amount, initial, expires, date, note }.
 *   'preview_callback'   fn() : array { customers, total, items, unassigned }.
 *   'how'                List of strings explaining how data is read and mapped.
 *   'notes'              List of caveats shown as warnings.
 *
 * @return array
 */
function sscp_migration_get_plugin_definitions() {
	static $cache = null;

	if ( null !== $cache ) {
		return $cache;
	}

	$sources = array(
		'terawallet'       => 'sscp_migration_source_terawallet',
		'account_funds'    => 'sscp_migration_source_account_funds',
		'wpswings_wallet'  => 'sscp_migration_source_wpswings_wallet',
		'advanced_coupons' => 'sscp_migration_source_advanced_coupons',
		'smart_coupons'    => 'sscp_migration_source_smart_coupons',
		'wt_smart_coupons' => 'sscp_migration_source_wt_smart_coupons',
		'wc_store_credit'  => 'sscp_migration_source_wc_store_credit',
		'wc_gift_cards'    => 'sscp_migration_source_wc_gift_cards',
		'yith_gift_cards'  => 'sscp_migration_source_yith_gift_cards',
		'pw_gift_cards'    => 'sscp_migration_source_pw_gift_cards',
	);

	$plugins = array();

	foreach ( $sources as $key => $callback ) {
		if ( function_exists( $callback ) ) {
			$definition = call_user_func( $callback );
			if ( is_array( $definition ) && ! empty( $definition['label'] ) ) {
				$plugins[ $key ] = $definition;
			}
		}
	}

	/**
	 * Allow custom integrations or overrides for migration plugin definitions.
	 *
	 * @param array $plugins Plugin definitions.
	 */
	$plugins = apply_filters( 'sscp_migration_plugin_definitions', $plugins );

	// Normalise so downstream code can rely on every key existing.
	foreach ( $plugins as $key => $definition ) {
		$plugins[ $key ] = wp_parse_args(
			$definition,
			array(
				'label'              => $key,
				'kind'               => 'wallet',
				'plugin_files'       => array(),
				'is_active_callback' => null,
				'link'               => '',
				'description'        => '',
				'supports'           => array( 'balance' ),
				'balance_callback'   => null,
				'history_callback'   => null,
				'items_callback'     => null,
				'preview_callback'   => null,
				'how'                => array(),
				'notes'              => array(),
			)
		);

		if ( ! in_array( $plugins[ $key ]['kind'], array( 'wallet', 'coupons', 'giftcards' ), true ) ) {
			$plugins[ $key ]['kind'] = 'wallet';
		}

		$plugins[ $key ]['supports'] = array_values( array_intersect( (array) $plugins[ $key ]['supports'], array( 'balance', 'history', 'vouchers' ) ) );
	}

	$cache = $plugins;

	return $cache;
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

		foreach ( $plugin_files as $plugin_file ) {
			if ( $plugin_file && is_plugin_active( $plugin_file ) ) {
				$detected = true;
				break;
			}
		}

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
 * Whether a source supports a given capability.
 *
 * @param array  $definition Source definition.
 * @param string $capability balance|history|vouchers.
 * @return bool
 */
function sscp_migration_source_supports( $definition, $capability ) {
	return ! empty( $definition['supports'] ) && in_array( $capability, (array) $definition['supports'], true );
}

/* -------------------------------------------------------------------------
 * Shared adapter helpers
 * ---------------------------------------------------------------------- */

/**
 * Whether a database table exists (cached per request).
 *
 * @param string $table Full table name.
 * @return bool
 */
function sscp_migration_table_exists( $table ) {
	global $wpdb;
	static $cache = array();

	if ( ! $table ) {
		return false;
	}

	if ( isset( $cache[ $table ] ) ) {
		return $cache[ $table ];
	}

	// esc_like() so underscores match literally rather than as single-character wildcards.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check for an external plugin table.
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

	$cache[ $table ] = ( $exists === $table );

	return $cache[ $table ];
}

/**
 * Column names of a table, lower-cased (cached per request).
 *
 * External plugins rename columns between versions, so adapters look up the
 * column they need from a list of candidates instead of hard-coding one.
 *
 * @param string $table Full table name.
 * @return array
 */
function sscp_migration_table_columns( $table ) {
	global $wpdb;
	static $cache = array();

	if ( isset( $cache[ $table ] ) ) {
		return $cache[ $table ];
	}

	if ( ! sscp_migration_table_exists( $table ) ) {
		$cache[ $table ] = array();
		return $cache[ $table ];
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check for an external plugin table.
	$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), 0 );

	$cache[ $table ] = is_array( $columns ) ? array_map( 'strtolower', $columns ) : array();

	return $cache[ $table ];
}

/**
 * Pick the first candidate column that exists on a table.
 *
 * @param string $table      Full table name.
 * @param array  $candidates Column names in order of preference.
 * @return string Column name or empty string when none exist.
 */
function sscp_migration_pick_column( $table, $candidates ) {
	$columns = sscp_migration_table_columns( $table );

	foreach ( (array) $candidates as $candidate ) {
		if ( in_array( strtolower( $candidate ), $columns, true ) ) {
			return $candidate;
		}
	}

	return '';
}

/**
 * A user's email address, lower-cased.
 *
 * @param int $user_id User ID.
 * @return string
 */
function sscp_migration_user_email( $user_id ) {
	$user = get_userdata( absint( $user_id ) );

	return ( $user && $user->user_email ) ? strtolower( trim( $user->user_email ) ) : '';
}

/**
 * Normalise a date value (unix timestamp, MySQL datetime or Y-m-d) to a timestamp.
 *
 * @param mixed $value Raw date value.
 * @return int Timestamp or 0 when empty/invalid.
 */
function sscp_migration_to_timestamp( $value ) {
	if ( is_object( $value ) && method_exists( $value, 'getTimestamp' ) ) {
		return (int) $value->getTimestamp();
	}

	$value = is_scalar( $value ) ? trim( (string) $value ) : '';

	if ( '' === $value || '0' === $value || '0000-00-00' === $value || '0000-00-00 00:00:00' === $value ) {
		return 0;
	}

	if ( is_numeric( $value ) ) {
		return (int) $value;
	}

	$ts = strtotime( $value );

	return $ts ? (int) $ts : 0;
}

/**
 * Format a timestamp as a MySQL datetime for storage, or '' when empty.
 *
 * @param int $timestamp Timestamp.
 * @return string
 */
function sscp_migration_mysql_date( $timestamp ) {
	$timestamp = (int) $timestamp;

	return $timestamp > 0 ? gmdate( 'Y-m-d H:i:s', $timestamp ) : '';
}

/**
 * Whether an expiry timestamp is in the past (0 means never expires).
 *
 * @param int $timestamp Expiry timestamp.
 * @return bool
 */
function sscp_migration_is_expired( $timestamp ) {
	$timestamp = (int) $timestamp;

	return $timestamp > 0 && $timestamp < time();
}

/**
 * Preview totals for a balance held in a single numeric user meta key.
 *
 * @param string $meta_key User meta key.
 * @return array { customers, total }
 */
function sscp_migration_usermeta_preview( $meta_key ) {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only preview of external plugin data.
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT COUNT(DISTINCT user_id) AS customers, SUM(CAST(meta_value AS DECIMAL(20,4))) AS total
			 FROM {$wpdb->usermeta}
			 WHERE meta_key = %s AND meta_value <> '' AND CAST(meta_value AS DECIMAL(20,4)) > 0",
			$meta_key
		)
	);

	return array(
		'customers' => $row ? (int) $row->customers : 0,
		'total'     => $row ? (float) $row->total : 0.0,
	);
}

/**
 * Read a numeric balance from user meta.
 *
 * @param int    $user_id  User ID.
 * @param string $meta_key User meta key.
 * @return float|null Null when the key is absent or not numeric.
 */
function sscp_migration_usermeta_balance( $user_id, $meta_key ) {
	$meta = get_user_meta( absint( $user_id ), $meta_key, true );

	if ( '' === $meta || null === $meta || ! is_numeric( $meta ) ) {
		return null;
	}

	return (float) $meta;
}

/**
 * Normalise a coupon's customer_email meta into a list of lower-cased addresses.
 *
 * WooCommerce stores the restriction as a serialized array; some integrations
 * write a plain string. Both are accepted.
 *
 * @param mixed $raw Raw meta value.
 * @return array
 */
function sscp_migration_coupon_emails( $raw ) {
	$value = maybe_unserialize( $raw );

	if ( is_string( $value ) ) {
		$value = array( $value );
	}

	if ( ! is_array( $value ) ) {
		return array();
	}

	return array_values( array_filter( array_map( 'strtolower', array_map( 'trim', array_map( 'strval', $value ) ) ) ) );
}

/**
 * SQL fragment excluding store credit coupons that exist but are not yet usable.
 *
 * WebToffee Smart Coupons / Gift Cards create the coupon when the order is
 * placed (flagged `wt_auto_generated_store_credit_coupon` or
 * `_wt_gc_auto_generated_store_credit_coupon`) and only mark it
 * `_wt_smart_coupon_credit_activated` once the order completes. Coupons from
 * other plugins never carry these keys, so the rule is safe to apply everywhere.
 *
 * @return string WHERE fragment beginning with AND.
 */
function sscp_migration_coupon_activation_rule() {
	global $wpdb;

	return "AND NOT (
		EXISTS ( SELECT 1 FROM {$wpdb->postmeta} ag WHERE ag.post_id = p.ID AND ag.meta_key IN ( 'wt_auto_generated_store_credit_coupon', '_wt_gc_auto_generated_store_credit_coupon' ) AND ag.meta_value <> '' AND ag.meta_value <> '0' )
		AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} act WHERE act.post_id = p.ID AND act.meta_key = '_wt_smart_coupon_credit_activated' AND act.meta_value <> '' AND act.meta_value <> '0' )
	)";
}

/**
 * Store credit style coupons (Smart Coupons, WooCommerce Store Credit) that
 * belong to a user, matched on the coupon's customer email restriction.
 *
 * @param int    $user_id       User ID.
 * @param string $discount_type Coupon discount_type meta value.
 * @return array List of items: { id, code, amount, initial, expires, date, note }.
 */
function sscp_migration_get_coupon_items_by_type( $user_id, $discount_type ) {
	global $wpdb;

	$email = sscp_migration_user_email( $user_id );

	if ( ! $email ) {
		return array();
	}

	// customer_email is normally a serialized array of addresses (match the quoted
	// string), but some integrations store a plain address, so match that too.
	$like    = '%' . $wpdb->esc_like( '"' . $email . '"' ) . '%';
	$wt_rule = sscp_migration_coupon_activation_rule();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only lookup of coupon data.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT p.ID, p.post_title, p.post_date_gmt, p.post_excerpt,
			        amt.meta_value AS amount,
			        exp.meta_value AS date_expires,
			        legacy.meta_value AS expiry_date,
			        ce.meta_value AS customer_email
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} dt ON dt.post_id = p.ID AND dt.meta_key = 'discount_type' AND dt.meta_value = %s
			 INNER JOIN {$wpdb->postmeta} ce ON ce.post_id = p.ID AND ce.meta_key = 'customer_email' AND ( ce.meta_value LIKE %s OR LOWER(ce.meta_value) = %s )
			 LEFT JOIN {$wpdb->postmeta} amt ON amt.post_id = p.ID AND amt.meta_key = 'coupon_amount'
			 LEFT JOIN {$wpdb->postmeta} exp ON exp.post_id = p.ID AND exp.meta_key = 'date_expires'
			 LEFT JOIN {$wpdb->postmeta} legacy ON legacy.post_id = p.ID AND legacy.meta_key = 'expiry_date'
			 WHERE p.post_type = 'shop_coupon' AND p.post_status = 'publish'
			 {$wt_rule}
			 ORDER BY p.ID ASC",
			$discount_type,
			$like,
			$email
		)
	);

	if ( empty( $rows ) ) {
		return array();
	}

	$items = array();

	foreach ( $rows as $row ) {
		$amount = round( (float) $row->amount, 4 );

		if ( $amount <= 0 ) {
			continue;
		}

		// The LIKE match can catch "name@example.com" inside "myname@example.com";
		// confirm the exact address, as the source plugins themselves do.
		if ( ! in_array( $email, sscp_migration_coupon_emails( $row->customer_email ), true ) ) {
			continue;
		}

		$expires = sscp_migration_to_timestamp( $row->date_expires );
		if ( ! $expires ) {
			$expires = sscp_migration_to_timestamp( $row->expiry_date );
		}

		if ( sscp_migration_is_expired( $expires ) ) {
			continue;
		}

		$items[] = array(
			'id'      => (int) $row->ID,
			'code'    => (string) $row->post_title,
			'amount'  => $amount,
			'initial' => $amount,
			'expires' => sscp_migration_mysql_date( $expires ),
			'date'    => (string) $row->post_date_gmt,
			'note'    => (string) $row->post_excerpt,
		);
	}

	return $items;
}

/**
 * Preview totals for store credit style coupons of a given discount type.
 *
 * @param string $discount_type Coupon discount_type meta value.
 * @return array { customers, total, items, unassigned }
 */
function sscp_migration_coupon_preview( $discount_type ) {
	global $wpdb;

	$wt_rule = sscp_migration_coupon_activation_rule();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only preview of coupon data.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT p.ID, amt.meta_value AS amount, ce.meta_value AS customer_email,
			        exp.meta_value AS date_expires, legacy.meta_value AS expiry_date
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} dt ON dt.post_id = p.ID AND dt.meta_key = 'discount_type' AND dt.meta_value = %s
			 LEFT JOIN {$wpdb->postmeta} amt ON amt.post_id = p.ID AND amt.meta_key = 'coupon_amount'
			 LEFT JOIN {$wpdb->postmeta} ce ON ce.post_id = p.ID AND ce.meta_key = 'customer_email'
			 LEFT JOIN {$wpdb->postmeta} exp ON exp.post_id = p.ID AND exp.meta_key = 'date_expires'
			 LEFT JOIN {$wpdb->postmeta} legacy ON legacy.post_id = p.ID AND legacy.meta_key = 'expiry_date'
			 WHERE p.post_type = 'shop_coupon' AND p.post_status = 'publish'
			 {$wt_rule}",
			$discount_type
		)
	);

	$preview = array(
		'customers'  => 0,
		'total'      => 0.0,
		'items'      => 0,
		'unassigned' => 0,
	);

	if ( empty( $rows ) ) {
		return $preview;
	}

	$emails = array();

	foreach ( $rows as $row ) {
		$amount = round( (float) $row->amount, 4 );

		if ( $amount <= 0 ) {
			continue;
		}

		$expires = sscp_migration_to_timestamp( $row->date_expires );
		if ( ! $expires ) {
			$expires = sscp_migration_to_timestamp( $row->expiry_date );
		}

		if ( sscp_migration_is_expired( $expires ) ) {
			continue;
		}

		$restrictions = sscp_migration_coupon_emails( $row->customer_email );

		$owner = '';
		foreach ( $restrictions as $candidate ) {
			if ( email_exists( $candidate ) ) {
				$owner = $candidate;
				break;
			}
		}

		if ( ! $owner ) {
			$preview['unassigned']++;
			continue;
		}

		$emails[ $owner ] = true;
		$preview['items']++;
		$preview['total'] += $amount;
	}

	$preview['customers'] = count( $emails );
	$preview['total']     = round( $preview['total'], 4 );

	return $preview;
}

/**
 * Format an amount as plain text for JSON responses.
 *
 * sscp_format_credit_plain() keeps the currency symbol as an HTML entity; the
 * migration UI inserts text nodes, so decode it here.
 *
 * @param float $amount Amount.
 * @return string
 */
function sscp_migration_format_amount( $amount ) {
	return html_entity_decode( sscp_format_credit_plain( $amount ), ENT_QUOTES, 'UTF-8' );
}

/**
 * Sum of item amounts, used as the balance for coupon and gift card sources.
 *
 * @param array $items Items from an items_callback.
 * @return float|null Null when there are no items.
 */
function sscp_migration_sum_items( $items ) {
	if ( empty( $items ) || ! is_array( $items ) ) {
		return null;
	}

	$total = 0.0;

	foreach ( $items as $item ) {
		$total += isset( $item['amount'] ) ? (float) $item['amount'] : 0.0;
	}

	return round( $total, 4 );
}

/* -------------------------------------------------------------------------
 * Admin page
 * ---------------------------------------------------------------------- */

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
		__( 'Migration', 'relywp-store-credit-wallet' ),
		__( 'Migration', 'relywp-store-credit-wallet' ),
		'manage_woocommerce',
		'sscp-migration',
		'sscp_render_migration_admin_page'
	);
}

/**
 * Human readable label for a source kind.
 *
 * @param string $kind wallet|coupons|giftcards.
 * @return string
 */
function sscp_migration_kind_label( $kind ) {
	switch ( $kind ) {
		case 'coupons':
			return __( 'Store credit coupons', 'relywp-store-credit-wallet' );
		case 'giftcards':
			return __( 'Gift cards', 'relywp-store-credit-wallet' );
		default:
			return __( 'Wallet balance', 'relywp-store-credit-wallet' );
	}
}

/**
 * Source definitions in a JSON-safe shape for the admin script.
 *
 * @return array
 */
function sscp_migration_get_sources_for_script() {
	$sources = array();

	foreach ( sscp_migration_get_active_plugins() as $key => $definition ) {
		$sources[ $key ] = array(
			'label'       => (string) $definition['label'],
			'kind'        => (string) $definition['kind'],
			'kindLabel'   => sscp_migration_kind_label( $definition['kind'] ),
			'link'        => (string) $definition['link'],
			'description' => (string) $definition['description'],
			'supports'    => array_values( (array) $definition['supports'] ),
			'how'         => array_values( array_map( 'strval', (array) $definition['how'] ) ),
			'notes'       => array_values( array_map( 'strval', (array) $definition['notes'] ) ),
		);
	}

	return $sources;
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

	$credit_label = function_exists( 'sscp_credit_label' ) ? sscp_credit_label() : __( 'Store Credit', 'relywp-store-credit-wallet' );

	wp_localize_script(
		'sscp-admin-migration',
		'sscpMigration',
		array(
			'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
			'nonce'           => wp_create_nonce( 'sscp_migration_nonce' ),
			'batchSize'       => sscp_migration_get_batch_size(),
			'sources'         => sscp_migration_get_sources_for_script(),
			'vouchersEnabled' => function_exists( 'sscp_voucher_credit_enabled' ) ? (bool) sscp_voucher_credit_enabled() : false,
			'vouchersUrl'     => admin_url( 'admin.php?page=sscp-settings&tab=vouchers' ),
			'creditLabel'     => $credit_label,
			'strings'         => array(
				'selectPlugin'      => __( 'Please select a plugin before starting the migration.', 'relywp-store-credit-wallet' ),
				'selectData'        => __( 'Please select at least one thing to migrate.', 'relywp-store-credit-wallet' ),
				'confirm'           => __( 'Start the migration now? Make sure you have a recent backup. This will update customer accounts.', 'relywp-store-credit-wallet' ),
				'scanning'          => __( 'Scanning for data…', 'relywp-store-credit-wallet' ),
				'scanFailed'        => __( 'Could not scan the source plugin.', 'relywp-store-credit-wallet' ),
				'previewNone'       => __( 'No customers with a balance were found in this plugin.', 'relywp-store-credit-wallet' ),
				/* translators: 1: number of customers, 2: total amount. */
				'previewWallet'     => __( 'Found %1$s customers holding a combined %2$s.', 'relywp-store-credit-wallet' ),
				/* translators: 1: number of items, 2: number of customers, 3: total amount. */
				'previewItems'      => __( 'Found %1$s with remaining value across %2$s customers, worth %3$s in total.', 'relywp-store-credit-wallet' ),
				/* translators: %s: number of unassigned items. */
				'previewUnassigned' => __( '%s could not be matched to a customer account and will be skipped.', 'relywp-store-credit-wallet' ),
				'itemCoupon'        => __( 'coupon', 'relywp-store-credit-wallet' ),
				'itemCoupons'       => __( 'coupons', 'relywp-store-credit-wallet' ),
				'itemGiftCard'      => __( 'gift card', 'relywp-store-credit-wallet' ),
				'itemGiftCards'     => __( 'gift cards', 'relywp-store-credit-wallet' ),
				'running'           => __( 'Migration in progress…', 'relywp-store-credit-wallet' ),
				/* translators: 1: processed count, 2: total count. */
				'progress'          => __( 'Checked %1$s of %2$s customers', 'relywp-store-credit-wallet' ),
				'completed'         => __( 'Migration complete', 'relywp-store-credit-wallet' ),
				'completedHelp'     => __( 'Do not remove the old plugin yet. Work through the checks below first.', 'relywp-store-credit-wallet' ),
				'nextTitle'         => __( 'Before you deactivate the old plugin', 'relywp-store-credit-wallet' ),
				/* translators: %s: source plugin name. */
				'nextCompare'       => __( 'Open a few customers in both %s and Store Credit > Customers and confirm the balances match.', 'relywp-store-credit-wallet' ),
				'nextVouchers'      => __( 'If you imported vouchers, check a couple of codes under Store Credit > Vouchers and try one in a test cart.', 'relywp-store-credit-wallet' ),
				'nextHistory'       => __( 'If you imported history, open a customer’s activity log and confirm the entries and dates look right.', 'relywp-store-credit-wallet' ),
				'nextSkipped'       => __( 'Review any skipped or error rows below and download the CSV for your records.', 'relywp-store-credit-wallet' ),
				/* translators: %s: source plugin name. */
				'nextDeactivate'    => __( 'Only then deactivate %s. Until you do, the same credit can be spent in both systems, so do this promptly once you are satisfied.', 'relywp-store-credit-wallet' ),
				'stopped'           => __( 'Migration stopped', 'relywp-store-credit-wallet' ),
				'stoppedHelp'       => __( 'The migration was stopped before every customer was checked. Running it again is safe: customers already migrated are skipped or left unchanged.', 'relywp-store-credit-wallet' ),
				/* translators: %s: error message returned by the server. */
				'failed'            => __( 'Migration request failed: %s', 'relywp-store-credit-wallet' ),
				'genericError'      => __( 'Unexpected response from the server.', 'relywp-store-credit-wallet' ),
				'noResults'         => __( 'No results match this filter.', 'relywp-store-credit-wallet' ),
				'statUpdated'       => __( 'Customers updated', 'relywp-store-credit-wallet' ),
				'statVouchers'      => __( 'Vouchers created', 'relywp-store-credit-wallet' ),
				'statHistory'       => __( 'History entries', 'relywp-store-credit-wallet' ),
				'statSkipped'       => __( 'Skipped', 'relywp-store-credit-wallet' ),
				'statErrors'        => __( 'Errors', 'relywp-store-credit-wallet' ),
				'statAmount'        => __( 'Credit migrated', 'relywp-store-credit-wallet' ),
				'filterAll'         => __( 'All', 'relywp-store-credit-wallet' ),
				'filterUpdated'     => __( 'Updated', 'relywp-store-credit-wallet' ),
				'filterUnchanged'   => __( 'Unchanged', 'relywp-store-credit-wallet' ),
				'filterSkipped'     => __( 'Skipped', 'relywp-store-credit-wallet' ),
				'filterErrors'      => __( 'Errors', 'relywp-store-credit-wallet' ),
				'statusUpdated'     => __( 'Updated', 'relywp-store-credit-wallet' ),
				'statusUnchanged'   => __( 'Unchanged', 'relywp-store-credit-wallet' ),
				'statusSkipped'     => __( 'Skipped', 'relywp-store-credit-wallet' ),
				'statusError'       => __( 'Error', 'relywp-store-credit-wallet' ),
				'statusNotice'      => __( 'Notice', 'relywp-store-credit-wallet' ),
				'colCustomer'       => __( 'Customer', 'relywp-store-credit-wallet' ),
				'colResult'         => __( 'Result', 'relywp-store-credit-wallet' ),
				'colDetails'        => __( 'Details', 'relywp-store-credit-wallet' ),
				'colChange'         => __( 'Change', 'relywp-store-credit-wallet' ),
				'colBalance'        => __( 'New balance', 'relywp-store-credit-wallet' ),
				'download'          => __( 'Download results (CSV)', 'relywp-store-credit-wallet' ),
				'stop'              => __( 'Stop', 'relywp-store-credit-wallet' ),
				'start'             => __( 'Start migration', 'relywp-store-credit-wallet' ),
				'walletBalance'     => __( 'Account balance', 'relywp-store-credit-wallet' ),
				'walletBalanceHelp' => __( 'Copies each customer’s current balance into their store credit account.', 'relywp-store-credit-wallet' ),
				'itemsTitle'        => __( 'Remaining value', 'relywp-store-credit-wallet' ),
				'asVouchers'        => __( 'Import as vouchers (recommended)', 'relywp-store-credit-wallet' ),
				'asVouchersHelp'    => __( 'Creates a new store credit voucher for each one, assigned to the customer, with the same remaining value and expiry date. The originals are not edited or removed. The original code is reused when it is free; if it is still in use (always the case when the source is itself a WooCommerce coupon) the voucher gets a new code and the original is noted on it.', 'relywp-store-credit-wallet' ),
				'asVouchersOff'     => __( 'Vouchers are turned off in your settings. Enable them to import as vouchers.', 'relywp-store-credit-wallet' ),
				'vouchersSettings'  => __( 'Open voucher settings', 'relywp-store-credit-wallet' ),
				'asBalance'         => __( 'Add the remaining value to the account balance', 'relywp-store-credit-wallet' ),
				'asBalanceHelp'     => __( 'Totals up each customer’s remaining value and adds it to their store credit account balance. Individual codes and expiry dates are not kept, and the originals are not edited or removed.', 'relywp-store-credit-wallet' ),
				'modeTitle'         => __( 'If a customer already has store credit', 'relywp-store-credit-wallet' ),
				'modeOverride'      => __( 'Replace it with the migrated amount', 'relywp-store-credit-wallet' ),
				'modeOverrideHelp'  => __( 'Best for a fresh switch-over. The store credit balance will exactly match the source plugin afterwards.', 'relywp-store-credit-wallet' ),
				'modeAdd'           => __( 'Add the migrated amount on top', 'relywp-store-credit-wallet' ),
				'modeAddHelp'       => __( 'Best if customers already use store credit here. Each customer is only ever added once, so re-running is safe.', 'relywp-store-credit-wallet' ),
				'history'           => __( 'Transaction history', 'relywp-store-credit-wallet' ),
				'historyHelp'       => __( 'Adds past transactions to each customer’s activity log for reference. This never changes balances, and entries already imported are skipped.', 'relywp-store-credit-wallet' ),
				'whatTitle'         => __( 'What will be migrated', 'relywp-store-credit-wallet' ),
				'howTitle'          => __( 'How it works', 'relywp-store-credit-wallet' ),
				'notesTitle'        => __( 'Things to know', 'relywp-store-credit-wallet' ),
				'capBalance'        => __( 'Balances', 'relywp-store-credit-wallet' ),
				'capVouchers'       => __( 'Codes as vouchers', 'relywp-store-credit-wallet' ),
				'capHistory'        => __( 'Transaction history', 'relywp-store-credit-wallet' ),
				'viewSite'          => __( 'Plugin website', 'relywp-store-credit-wallet' ),
			),
		)
	);
}

/**
 * Render the migration admin page.
 */
function sscp_render_migration_admin_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'relywp-store-credit-wallet' ) );
	}

	$active_plugins = sscp_migration_get_active_plugins();

	sscp_render_admin_header( __( 'Migration', 'relywp-store-credit-wallet' ) );
	?>
	<div class="wrap sscp-admin-page sscp-migration-page">
		<?php if ( empty( $active_plugins ) ) : ?>
			<div class="notice notice-warning"><p><?php esc_html_e( 'No supported plugins are currently active.', 'relywp-store-credit-wallet' ); ?></p></div>
		<?php else : ?>
			<div class="sscp-admin-card sscp-migration-intro">
				<h2><?php esc_html_e( 'Migrate from another plugin', 'relywp-store-credit-wallet' ); ?></h2>
				<p><?php esc_html_e( 'Move existing wallet balances, store credit coupons or gift cards from another plugin into your customers’ store credit accounts. Pick the plugin below to see exactly what can be migrated and how it will be handled.', 'relywp-store-credit-wallet' ); ?></p>
				<p class="sscp-migration-intro__backup"><span class="dashicons dashicons-shield"></span> <?php esc_html_e( 'Take a full site backup before you begin. Migrations write to customer accounts and cannot be automatically undone.', 'relywp-store-credit-wallet' ); ?></p>
				<p class="sscp-migration-intro__verify"><span class="dashicons dashicons-visibility"></span> <?php esc_html_e( 'Keep the old plugin installed until you have verified the results. After the migration finishes, compare a sample of customers’ balances, vouchers and history against the old plugin before you deactivate or delete it. Once it is removed, its data may be gone for good.', 'relywp-store-credit-wallet' ); ?></p>
			</div>

			<form id="sscp-migration-form" method="post" novalidate>
				<?php wp_nonce_field( 'sscp_migration_nonce', 'sscp_migration_nonce_field' ); ?>

				<div class="sscp-admin-card sscp-migration-step" data-step="1">
					<div class="sscp-migration-step__header">
						<span class="sscp-migration-step__number">1</span>
						<h3><?php esc_html_e( 'Choose the plugin to migrate from', 'relywp-store-credit-wallet' ); ?></h3>
					</div>
					<p class="description"><?php esc_html_e( 'Only plugins that are currently active on this site are listed.', 'relywp-store-credit-wallet' ); ?></p>
					<select id="sscp_migration_plugin" name="sscp_migration_plugin" class="sscp-migration-plugin-select">
						<option value=""><?php esc_html_e( 'Select a plugin…', 'relywp-store-credit-wallet' ); ?></option>
						<?php foreach ( $active_plugins as $key => $data ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $data['label'] ); ?></option>
						<?php endforeach; ?>
					</select>

					<div id="sscp-migration-details" class="sscp-migration-details" hidden></div>
					<div id="sscp-migration-preview" class="sscp-migration-preview" hidden aria-live="polite"></div>
				</div>

				<div class="sscp-admin-card sscp-migration-step" data-step="2" id="sscp-migration-options" hidden>
					<div class="sscp-migration-step__header">
						<span class="sscp-migration-step__number">2</span>
						<h3><?php esc_html_e( 'Choose what to migrate', 'relywp-store-credit-wallet' ); ?></h3>
					</div>
					<div id="sscp-migration-options-body" class="sscp-migration-options"></div>
				</div>

				<div class="sscp-admin-card sscp-migration-step" data-step="3" id="sscp-migration-run" hidden>
					<div class="sscp-migration-step__header">
						<span class="sscp-migration-step__number">3</span>
						<h3><?php esc_html_e( 'Run the migration', 'relywp-store-credit-wallet' ); ?></h3>
					</div>
					<p class="description"><?php esc_html_e( 'Customers are processed in small batches so large stores migrate safely. Keep this tab open until it finishes.', 'relywp-store-credit-wallet' ); ?></p>
					<p class="submit">
						<button type="submit" id="sscp-migration-start" class="button button-primary button-hero"><?php esc_html_e( 'Start migration', 'relywp-store-credit-wallet' ); ?></button>
						<button type="button" id="sscp-migration-stop" class="button button-secondary" hidden><?php esc_html_e( 'Stop', 'relywp-store-credit-wallet' ); ?></button>
					</p>
				</div>
			</form>

			<div id="sscp-migration-results" class="sscp-admin-card sscp-migration-results" hidden aria-live="polite" aria-atomic="false">
				<div class="sscp-migration-results__header">
					<h2 id="sscp-migration-results-title"><?php esc_html_e( 'Migration in progress…', 'relywp-store-credit-wallet' ); ?></h2>
					<button type="button" id="sscp-migration-download" class="button button-secondary" hidden><?php esc_html_e( 'Download results (CSV)', 'relywp-store-credit-wallet' ); ?></button>
				</div>
				<p id="sscp-migration-results-help" class="sscp-migration-results__help"></p>

				<div class="sscp-migration-progress">
					<div class="sscp-migration-progress__bar"><div class="sscp-migration-progress__fill" id="sscp-migration-progress-fill" style="width:0%"><span>0%</span></div></div>
					<div class="sscp-migration-progress__status" id="sscp-migration-progress-status"></div>
				</div>

				<div class="sscp-migration-stats" id="sscp-migration-stats"></div>

				<div id="sscp-migration-notices" class="sscp-migration-notices"></div>

				<div class="sscp-migration-filters" id="sscp-migration-filters"></div>

				<div class="sscp-migration-table-wrap">
					<table class="widefat striped sscp-migration-table" id="sscp-migration-table">
						<thead>
							<tr>
								<th class="sscp-migration-col-customer"><?php esc_html_e( 'Customer', 'relywp-store-credit-wallet' ); ?></th>
								<th class="sscp-migration-col-result"><?php esc_html_e( 'Result', 'relywp-store-credit-wallet' ); ?></th>
								<th class="sscp-migration-col-details"><?php esc_html_e( 'Details', 'relywp-store-credit-wallet' ); ?></th>
								<th class="sscp-migration-col-change"><?php esc_html_e( 'Change', 'relywp-store-credit-wallet' ); ?></th>
								<th class="sscp-migration-col-balance"><?php esc_html_e( 'New balance', 'relywp-store-credit-wallet' ); ?></th>
							</tr>
						</thead>
						<tbody id="sscp-migration-rows"></tbody>
					</table>
					<p class="sscp-migration-table__empty" id="sscp-migration-empty" hidden><?php esc_html_e( 'No results match this filter.', 'relywp-store-credit-wallet' ); ?></p>
				</div>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

/* -------------------------------------------------------------------------
 * Reading from the source plugin
 * ---------------------------------------------------------------------- */

/**
 * Fetch the balance from the selected source plugin for a user.
 *
 * Wallet sources read a stored balance. Coupon and gift card sources fall back
 * to the sum of the customer's remaining item values.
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

	$definitions = sscp_migration_get_plugin_definitions();
	$definition  = isset( $definitions[ $plugin ] ) ? $definitions[ $plugin ] : null;

	if ( $definition ) {
		if ( is_callable( $definition['balance_callback'] ) ) {
			$data['balance'] = call_user_func( $definition['balance_callback'], $user_id );
		} elseif ( is_callable( $definition['items_callback'] ) ) {
			$data['balance'] = sscp_migration_sum_items( sscp_migration_get_external_items( $user_id, $plugin ) );
		}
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
	if ( '' === $value || null === $value || false === $value ) {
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

	$definitions = sscp_migration_get_plugin_definitions();

	if ( isset( $definitions[ $plugin ] ) && is_callable( $definitions[ $plugin ]['history_callback'] ) ) {
		$transactions = call_user_func( $definitions[ $plugin ]['history_callback'], $user_id );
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
 * Fetch the redeemable items (coupons / gift cards) a user owns in the source plugin.
 *
 * @param int    $user_id User ID.
 * @param string $plugin  Plugin key.
 * @return array List of items, each with keys: id, code, amount, initial, expires, date, note.
 */
function sscp_migration_get_external_items( $user_id, $plugin ) {
	$items = array();

	$definitions = sscp_migration_get_plugin_definitions();

	if ( isset( $definitions[ $plugin ] ) && is_callable( $definitions[ $plugin ]['items_callback'] ) ) {
		$items = call_user_func( $definitions[ $plugin ]['items_callback'], $user_id );
	}

	if ( ! is_array( $items ) ) {
		$items = array();
	}

	/**
	 * Filter the redeemable items retrieved from an external plugin.
	 *
	 * @param array  $items   List of items.
	 * @param int    $user_id User ID.
	 * @param string $plugin  Plugin key.
	 */
	return apply_filters( 'sscp_migration_external_items', $items, $user_id, $plugin );
}

/* -------------------------------------------------------------------------
 * Double-import guards
 * ---------------------------------------------------------------------- */

/**
 * Whether any of a user's items from a source were already imported as vouchers.
 *
 * Used to refuse a later "balance" import of the same source, which would give
 * the customer the same money twice.
 *
 * @param int    $user_id    User ID.
 * @param string $plugin_key Plugin key.
 * @return bool
 */
function sscp_migration_user_has_migrated_vouchers( $user_id, $plugin_key ) {
	$refs = sscp_migration_get_voucher_refs( $plugin_key );

	if ( empty( $refs ) ) {
		return false;
	}

	foreach ( sscp_migration_get_external_items( $user_id, $plugin_key ) as $item ) {
		$ref = $plugin_key . ':' . ( isset( $item['id'] ) ? sanitize_text_field( (string) $item['id'] ) : '0' );

		if ( isset( $refs[ $ref ] ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Whether a user's balance was already migrated from a source (add or replace).
 *
 * Used to refuse a later "vouchers" import of the same source.
 *
 * @param int    $user_id    User ID.
 * @param string $plugin_key Plugin key.
 * @return bool
 */
function sscp_migration_user_has_migrated_balance( $user_id, $plugin_key ) {
	global $wpdb;

	if ( get_user_meta( $user_id, '_sscp_migrated_add_' . sanitize_key( $plugin_key ), true ) ) {
		return true;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read.
	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM %i WHERE user_id = %d AND type = 'migration' AND reference = %s AND voucher_id = 0",
			sscp_log_table(),
			absint( $user_id ),
			$plugin_key
		)
	) > 0;
}

/* -------------------------------------------------------------------------
 * Result entries
 * ---------------------------------------------------------------------- */

/**
 * Build a structured result entry for the migration UI.
 *
 * @param int    $user_id User ID (0 for global notices).
 * @param string $name    Display name.
 * @param string $status  updated|unchanged|skipped|error|notice.
 * @param string $action  balance|vouchers|history|general.
 * @param string $message Human readable explanation.
 * @param array  $extra   Optional amount|before|after|count.
 * @return array
 */
function sscp_migration_entry( $user_id, $name, $status, $action, $message, $extra = array() ) {
	$user  = $user_id ? get_userdata( $user_id ) : null;
	$entry = array(
		'user_id'      => (int) $user_id,
		'user'         => (string) $name,
		'email'        => ( $user && $user->user_email ) ? $user->user_email : '',
		'customer_url' => ( $user && function_exists( 'sscp_get_customer_overview_url' ) ) ? sscp_get_customer_overview_url( $user_id ) : '',
		'status'       => (string) $status,
		'action'       => (string) $action,
		'message'      => (string) $message,
		'amount'       => null,
		'before'       => null,
		'after'        => null,
		'count'        => isset( $extra['count'] ) ? (int) $extra['count'] : 0,
	);

	foreach ( array( 'amount', 'before', 'after' ) as $field ) {
		if ( isset( $extra[ $field ] ) && is_numeric( $extra[ $field ] ) ) {
			$entry[ $field ]            = round( (float) $extra[ $field ], 4 );
			$entry[ $field . '_text' ] = sscp_migration_format_amount( $entry[ $field ] );
		} else {
			$entry[ $field . '_text' ] = '';
		}
	}

	return $entry;
}

/* -------------------------------------------------------------------------
 * Writing into store credit
 * ---------------------------------------------------------------------- */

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
 * @return array|null Result entry, or null when the user has no history.
 */
function sscp_migration_import_history( $user_id, $plugin_key, $plugin_label, $user_name ) {
	global $wpdb;

	$user_id      = absint( $user_id );
	$transactions = sscp_migration_get_external_transactions( $user_id, $plugin_key );

	if ( empty( $transactions ) ) {
		return null;
	}

	$table = sscp_log_table();

	// Collect references already imported for this user to avoid duplicates.
	$ref_prefix = $plugin_key . ':';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read.
	$existing_refs = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT reference FROM %i WHERE user_id = %d AND reference LIKE %s',
			$table,
			$user_id,
			$wpdb->esc_like( $ref_prefix ) . '%'
		)
	);
	$existing_refs = is_array( $existing_refs ) ? array_flip( $existing_refs ) : array();

	$imported = 0;
	$skipped  = 0;
	$running  = 0.0;

	foreach ( $transactions as $transaction ) {
		$amount = isset( $transaction['amount'] ) ? round( (float) $transaction['amount'], 4 ) : 0.0;

		// Maintain a reconstructed running balance across the full history.
		$running   = round( $running + $amount, 4 );
		$reference = $ref_prefix . ( isset( $transaction['id'] ) ? sanitize_text_field( (string) $transaction['id'] ) : '0' );

		if ( isset( $existing_refs[ $reference ] ) ) {
			$skipped++;
			continue;
		}

		$note       = isset( $transaction['note'] ) ? sanitize_text_field( (string) $transaction['note'] ) : '';
		$time       = isset( $transaction['date'] ) ? sscp_migration_to_timestamp( $transaction['date'] ) : 0;
		$created_at = $time ? gmdate( 'Y-m-d H:i:s', $time ) : current_time( 'mysql' );

		if ( '' === $note ) {
			/* translators: %s: source plugin name. */
			$note = sprintf( __( 'Imported from %s', 'relywp-store-credit-wallet' ), $plugin_label );
		}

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
			$existing_refs[ $reference ] = true;
		}
	}

	if ( 0 === $imported && $skipped > 0 ) {
		return sscp_migration_entry(
			$user_id,
			$user_name,
			'unchanged',
			'history',
			sprintf(
				/* translators: %s: number of transactions. */
				__( 'History already imported (%s entries).', 'relywp-store-credit-wallet' ),
				number_format_i18n( $skipped )
			),
			array( 'count' => 0 )
		);
	}

	if ( 0 === $imported ) {
		return null;
	}

	$message = sprintf(
		/* translators: 1: imported count, 2: source plugin. */
		__( 'Imported %1$s history entries from %2$s.', 'relywp-store-credit-wallet' ),
		number_format_i18n( $imported ),
		$plugin_label
	);

	if ( $skipped > 0 ) {
		$message .= ' ' . sprintf(
			/* translators: %s: skipped count. */
			__( '%s were already present.', 'relywp-store-credit-wallet' ),
			number_format_i18n( $skipped )
		);
	}

	return sscp_migration_entry( $user_id, $user_name, 'updated', 'history', $message, array( 'count' => $imported ) );
}

/**
 * Migration references already attached to vouchers for a source plugin.
 *
 * @param string $plugin_key Plugin key.
 * @return array Reference => true.
 */
function sscp_migration_get_voucher_refs( $plugin_key ) {
	return sscp_migration_voucher_refs_cache( $plugin_key );
}

/**
 * Per-request cache of imported voucher references, with a way to record new ones.
 *
 * @param string      $plugin_key Plugin key.
 * @param string|null $remember   A reference to add to the cache after creating a voucher.
 * @return array Reference => true.
 */
function sscp_migration_voucher_refs_cache( $plugin_key, $remember = null ) {
	global $wpdb;
	static $cache = array();

	if ( ! isset( $cache[ $plugin_key ] ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Idempotency lookup.
		$refs = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sscp_migration_ref' AND meta_value LIKE %s",
				$wpdb->esc_like( $plugin_key . ':' ) . '%'
			)
		);

		$cache[ $plugin_key ] = is_array( $refs ) ? array_flip( $refs ) : array();
	}

	if ( null !== $remember ) {
		$cache[ $plugin_key ][ $remember ] = true;
	}

	return $cache[ $plugin_key ];
}

/**
 * Import a user's source coupons / gift cards as store credit vouchers.
 *
 * Each item becomes one voucher, keeping its code where it is still free,
 * its remaining value and its expiry date. Items are tagged with a migration
 * reference so re-running the import never creates duplicates.
 *
 * @param int    $user_id      User ID.
 * @param string $plugin_key   Plugin key.
 * @param string $plugin_label Human readable plugin label.
 * @param string $user_name    User display name.
 * @return array|null Result entry, or null when the user owns no items.
 */
function sscp_migration_import_vouchers( $user_id, $plugin_key, $plugin_label, $user_name ) {
	$user_id = absint( $user_id );
	$items   = sscp_migration_get_external_items( $user_id, $plugin_key );

	if ( empty( $items ) ) {
		return null;
	}

	// Guard against a retried batch importing the same customer twice at once.
	$lock    = 'migrate_vouchers_' . $user_id . '_' . sanitize_key( $plugin_key );
	$claimed = sscp_acquire_lock( $lock );

	if ( ! $claimed && sscp_locks_supported() ) {
		return sscp_migration_entry( $user_id, $user_name, 'skipped', 'vouchers', __( 'Import already in progress for this customer.', 'relywp-store-credit-wallet' ) );
	}

	$existing_refs = sscp_migration_get_voucher_refs( $plugin_key );
	$created       = 0;
	$skipped       = 0;
	$failed        = 0;
	$renamed       = 0;
	$total         = 0.0;

	foreach ( $items as $item ) {
		$amount = isset( $item['amount'] ) ? round( (float) $item['amount'], 4 ) : 0.0;
		$ref    = $plugin_key . ':' . ( isset( $item['id'] ) ? sanitize_text_field( (string) $item['id'] ) : '0' );

		if ( $amount <= 0 ) {
			continue;
		}

		if ( isset( $existing_refs[ $ref ] ) ) {
			$skipped++;
			continue;
		}

		$original_code = isset( $item['code'] ) ? sanitize_text_field( (string) $item['code'] ) : '';
		$code          = strtolower( $original_code );

		// Keep the original code unless another coupon already uses it.
		if ( $code && function_exists( 'wc_get_coupon_id_by_code' ) ) {
			$existing_id = wc_get_coupon_id_by_code( $code );

			if ( $existing_id ) {
				if ( get_post_meta( $existing_id, '_sscp_migration_ref', true ) === $ref ) {
					$skipped++;
					continue;
				}

				$code = '';
				$renamed++;
			}
		}

		$note = sprintf(
			/* translators: %s: source plugin name. */
			__( 'Migrated from %s', 'relywp-store-credit-wallet' ),
			$plugin_label
		);

		if ( $original_code && ( ! $code || $code !== strtolower( $original_code ) ) ) {
			$note .= ' ' . sprintf(
				/* translators: %s: original coupon or gift card code. */
				__( '(original code: %s)', 'relywp-store-credit-wallet' ),
				$original_code
			);
		}

		$voucher_id = sscp_create_voucher(
			array(
				'code'         => $code,
				'user_id'      => $user_id,
				'amount'       => $amount,
				'source'       => 'migration',
				'note'         => $note,
				'date_expires' => ! empty( $item['expires'] ) ? $item['expires'] : null,
				'log'          => true,
			)
		);

		if ( is_wp_error( $voucher_id ) || ! $voucher_id ) {
			$failed++;
			continue;
		}

		update_post_meta( $voucher_id, '_sscp_migration_ref', $ref );
		update_post_meta( $voucher_id, '_sscp_migration_original_code', $original_code );

		if ( ! empty( $item['initial'] ) && is_numeric( $item['initial'] ) && (float) $item['initial'] > $amount ) {
			update_post_meta( $voucher_id, '_sscp_initial_amount', round( (float) $item['initial'], 4 ) );
		}

		$existing_refs = sscp_migration_voucher_refs_cache( $plugin_key, $ref );
		$created++;
		$total += $amount;
	}

	if ( $claimed ) {
		sscp_release_lock( $lock );
	}

	if ( 0 === $created && 0 === $failed ) {
		if ( $skipped > 0 ) {
			return sscp_migration_entry(
				$user_id,
				$user_name,
				'unchanged',
				'vouchers',
				sprintf(
					/* translators: %s: number of vouchers. */
					__( 'Vouchers already imported (%s).', 'relywp-store-credit-wallet' ),
					number_format_i18n( $skipped )
				)
			);
		}

		return null;
	}

	$parts = array();

	if ( $created > 0 ) {
		$parts[] = sprintf(
			/* translators: 1: number of vouchers, 2: total value, 3: source plugin. */
			__( 'Created %1$s vouchers worth %2$s from %3$s.', 'relywp-store-credit-wallet' ),
			number_format_i18n( $created ),
			sscp_migration_format_amount( $total ),
			$plugin_label
		);
	}

	if ( $renamed > 0 ) {
		$parts[] = sprintf(
			/* translators: %s: number of vouchers. */
			__( '%s received a new code because the original was already in use (the original is noted on the voucher).', 'relywp-store-credit-wallet' ),
			number_format_i18n( $renamed )
		);
	}

	if ( $skipped > 0 ) {
		$parts[] = sprintf(
			/* translators: %s: number of vouchers. */
			__( '%s were already imported.', 'relywp-store-credit-wallet' ),
			number_format_i18n( $skipped )
		);
	}

	if ( $failed > 0 ) {
		$parts[] = sprintf(
			/* translators: %s: number of vouchers. */
			__( '%s could not be created.', 'relywp-store-credit-wallet' ),
			number_format_i18n( $failed )
		);
	}

	$status = $failed > 0 ? ( $created > 0 ? 'updated' : 'error' ) : 'updated';

	return sscp_migration_entry( $user_id, $user_name, $status, 'vouchers', implode( ' ', $parts ), array( 'amount' => $total, 'count' => $created ) );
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
 * @return array Result entry.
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
		__( 'Migrated from %s', 'relywp-store-credit-wallet' ),
		$plugin_label
	);

	if ( 'add' === $mode ) {
		if ( $source_balance <= 0 ) {
			return sscp_migration_entry(
				$user_id,
				$user_name,
				'unchanged',
				'balance',
				__( 'Nothing to add: the source balance is zero.', 'relywp-store-credit-wallet' ),
				array( 'before' => $current, 'after' => $current )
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
			return sscp_migration_entry( $user_id, $user_name, 'skipped', 'balance', __( 'Import already in progress for this customer.', 'relywp-store-credit-wallet' ) );
		}

		// Read the marker authoritatively: a persistent object cache may hold a stale
		// value another request just wrote for this user.
		wp_cache_delete( $user_id, 'user_meta' );

		if ( get_user_meta( $user_id, $marker, true ) ) {
			if ( $claimed ) {
				sscp_release_lock( $lock );
			}

			return sscp_migration_entry(
				$user_id,
				$user_name,
				'skipped',
				'balance',
				sprintf(
					/* translators: %s: source plugin name. */
					__( 'Already added from %s in a previous run, so it was not added again.', 'relywp-store-credit-wallet' ),
					$plugin_label
				),
				array( 'before' => $current, 'after' => $current )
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

		return sscp_migration_entry(
			$user_id,
			$user_name,
			'updated',
			'balance',
			sprintf(
				/* translators: 1: amount added, 2: source plugin. */
				__( 'Added %1$s from %2$s.', 'relywp-store-credit-wallet' ),
				sscp_migration_format_amount( $source_balance ),
				$plugin_label
			),
			array( 'amount' => $source_balance, 'before' => $current, 'after' => $new_balance )
		);
	}

	// Override mode: set the balance to match the source amount.
	$delta = round( $source_balance - $current, 4 );

	if ( abs( $delta ) < 0.00005 ) {
		return sscp_migration_entry(
			$user_id,
			$user_name,
			'unchanged',
			'balance',
			__( 'Balance already matches the source plugin.', 'relywp-store-credit-wallet' ),
			array( 'before' => $current, 'after' => $current )
		);
	}

	$new_balance = sscp_adjust_balance( $user_id, $delta, 'migration', $note, array( 'reference' => $plugin_key ) );

	return sscp_migration_entry(
		$user_id,
		$user_name,
		'updated',
		'balance',
		sprintf(
			/* translators: 1: new balance, 2: previous balance, 3: source plugin. */
			__( 'Set balance to %1$s (was %2$s) to match %3$s.', 'relywp-store-credit-wallet' ),
			sscp_migration_format_amount( $new_balance ),
			sscp_migration_format_amount( $current ),
			$plugin_label
		),
		array( 'amount' => $delta, 'before' => $current, 'after' => $new_balance )
	);
}

/* -------------------------------------------------------------------------
 * AJAX
 * ---------------------------------------------------------------------- */

/**
 * Return the batch size for migration requests.
 *
 * @return int
 */
function sscp_migration_get_batch_size() {
	$size = (int) apply_filters( 'sscp_migration_batch_size', 20 );

	return $size > 0 ? $size : 2;
}

add_action( 'wp_ajax_sscp_migration_preview', 'sscp_migration_preview' );
/**
 * Scan the selected source plugin and report what would be migrated.
 */
function sscp_migration_preview() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'relywp-store-credit-wallet' ) ), 403 );
	}

	check_ajax_referer( 'sscp_migration_nonce', 'nonce' );

	$plugin         = isset( $_POST['plugin'] ) ? sanitize_key( wp_unslash( $_POST['plugin'] ) ) : '';
	$active_plugins = sscp_migration_get_active_plugins();

	if ( ! $plugin || ! isset( $active_plugins[ $plugin ] ) ) {
		wp_send_json_error( array( 'message' => __( 'Selected plugin is not available for migration.', 'relywp-store-credit-wallet' ) ), 400 );
	}

	$definition = $active_plugins[ $plugin ];
	$preview    = array(
		'customers'  => 0,
		'total'      => 0.0,
		'items'      => 0,
		'unassigned' => 0,
		'available'  => false,
	);

	if ( is_callable( $definition['preview_callback'] ) ) {
		$result = call_user_func( $definition['preview_callback'] );

		if ( is_array( $result ) ) {
			$preview              = array_merge( $preview, $result );
			$preview['available'] = true;
		}
	}

	/**
	 * Filter the preview totals for a source plugin.
	 *
	 * @param array  $preview Preview totals.
	 * @param string $plugin  Plugin key.
	 */
	$preview = apply_filters( 'sscp_migration_preview', $preview, $plugin );

	$preview['customers']  = (int) $preview['customers'];
	$preview['items']      = (int) $preview['items'];
	$preview['unassigned'] = (int) $preview['unassigned'];
	$preview['total']      = round( (float) $preview['total'], 4 );
	$preview['total_text'] = sscp_migration_format_amount( $preview['total'] );

	wp_send_json_success( $preview );
}

add_action( 'wp_ajax_sscp_migration_process_batch', 'sscp_migration_process_batch' );
/**
 * Process a migration batch via AJAX.
 */
function sscp_migration_process_batch() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'relywp-store-credit-wallet' ) ), 403 );
	}

	check_ajax_referer( 'sscp_migration_nonce', 'nonce' );

	$plugin  = isset( $_POST['plugin'] ) ? sanitize_key( wp_unslash( $_POST['plugin'] ) ) : '';
	$mode    = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'override';
	$offset  = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
	$running = isset( $_POST['running_amount'] ) && is_numeric( wp_unslash( $_POST['running_amount'] ) ) ? (float) wp_unslash( $_POST['running_amount'] ) : 0.0;

	$active_plugins = sscp_migration_get_active_plugins();

	if ( ! $plugin || ! isset( $active_plugins[ $plugin ] ) ) {
		wp_send_json_error( array( 'message' => __( 'Selected plugin is not available for migration.', 'relywp-store-credit-wallet' ) ), 400 );
	}

	$definition = $active_plugins[ $plugin ];

	if ( ! in_array( $mode, array( 'override', 'add' ), true ) ) {
		wp_send_json_error( array( 'message' => __( 'Invalid migration mode.', 'relywp-store-credit-wallet' ) ), 400 );
	}

	// Get selected data fields to migrate, limited to what the source supports.
	$migrate_data = array();
	if ( isset( $_POST['migrate_data'] ) && is_array( $_POST['migrate_data'] ) ) {
		foreach ( array_map( 'sanitize_key', wp_unslash( $_POST['migrate_data'] ) ) as $field ) {
			if ( sscp_migration_source_supports( $definition, $field ) ) {
				$migrate_data[] = $field;
			}
		}
	}

	$migrate_data = array_values( array_unique( $migrate_data ) );

	if ( empty( $migrate_data ) ) {
		wp_send_json_error( array( 'message' => __( 'Please select at least one thing to migrate.', 'relywp-store-credit-wallet' ) ), 400 );
	}

	$do_balance  = in_array( 'balance', $migrate_data, true );
	$do_history  = in_array( 'history', $migrate_data, true );
	$do_vouchers = in_array( 'vouchers', $migrate_data, true );

	// Importing codes as vouchers AND adding their value to the balance would
	// give customers the same money twice.
	if ( $do_balance && $do_vouchers ) {
		wp_send_json_error( array( 'message' => __( 'Choose either vouchers or account balance for the remaining value, not both.', 'relywp-store-credit-wallet' ) ), 400 );
	}

	if ( $do_vouchers && function_exists( 'sscp_voucher_credit_enabled' ) && ! sscp_voucher_credit_enabled() ) {
		wp_send_json_error( array( 'message' => __( 'Vouchers are disabled in your settings. Enable them before importing as vouchers.', 'relywp-store-credit-wallet' ) ), 400 );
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

	$counts = array(
		'updated'   => 0,
		'unchanged' => 0,
		'skipped'   => 0,
		'errors'    => 0,
		'vouchers'  => 0,
		'history'   => 0,
		'amount'    => 0.0,
	);

	if ( empty( $user_ids ) ) {
		$counts['running_amount']      = round( $running, 4 );
		$counts['running_amount_text'] = sscp_migration_format_amount( $running );

		wp_send_json_success(
			array(
				'entries'     => array(),
				'counts'      => $counts,
				'complete'    => true,
				'next_offset' => $offset,
				'processed'   => 0,
				'total'       => $total,
			)
		);
	}

	$plugin_label = $definition['label'];
	$entries      = array();
	$processed    = 0;

	foreach ( $user_ids as $user_id ) {
		$user = get_userdata( $user_id );
		/* translators: %d: user ID. */
		$name = $user ? $user->display_name : sprintf( __( 'User #%d', 'relywp-store-credit-wallet' ), (int) $user_id );

		$user_entries = array();
		$item_source  = is_callable( $definition['items_callback'] );

		if ( $do_balance ) {
			$external_data  = sscp_migration_get_external_data( $user_id, $plugin );
			$source_balance = is_array( $external_data ) && array_key_exists( 'balance', $external_data ) ? $external_data['balance'] : null;

			if ( null !== $source_balance && $item_source && sscp_migration_user_has_migrated_vouchers( $user_id, $plugin ) ) {
				// Their codes were already turned into vouchers in an earlier run;
				// adding the same value to the balance would pay them twice.
				$user_entries[] = sscp_migration_entry(
					$user_id,
					$name,
					'skipped',
					'balance',
					sprintf(
						/* translators: %s: source plugin name. */
						__( 'Already imported from %s as vouchers in a previous run, so the value was not added to the balance as well.', 'relywp-store-credit-wallet' ),
						$plugin_label
					)
				);
			} elseif ( null === $source_balance ) {
				// The source plugin holds nothing for this customer. Treating that as
				// a zero balance would, in override mode, wipe any store credit they
				// already hold here - so leave them alone instead.
				$user_entries[] = sscp_migration_entry(
					$user_id,
					$name,
					'skipped',
					'balance',
					sprintf(
						/* translators: %s: source plugin name. */
						__( 'No balance found in %s.', 'relywp-store-credit-wallet' ),
						$plugin_label
					)
				);
			} else {
				$user_entries[] = sscp_migration_apply_balance( $user_id, $source_balance, $mode, $plugin, $plugin_label, $name );
			}
		}

		if ( $do_vouchers ) {
			if ( sscp_migration_user_has_migrated_balance( $user_id, $plugin ) ) {
				// Their value already went into the account balance in an earlier
				// run; creating vouchers for the same codes would pay them twice.
				$voucher_entry = sscp_migration_entry(
					$user_id,
					$name,
					'skipped',
					'vouchers',
					sprintf(
						/* translators: %s: source plugin name. */
						__( 'Already imported from %s into the account balance in a previous run, so vouchers were not created as well.', 'relywp-store-credit-wallet' ),
						$plugin_label
					)
				);
			} else {
				$voucher_entry = sscp_migration_import_vouchers( $user_id, $plugin, $plugin_label, $name );
			}

			if ( $voucher_entry ) {
				$user_entries[] = $voucher_entry;
			} elseif ( ! $do_balance ) {
				$user_entries[] = sscp_migration_entry(
					$user_id,
					$name,
					'skipped',
					'vouchers',
					sprintf(
						/* translators: %s: source plugin name. */
						__( 'No codes with remaining value found in %s.', 'relywp-store-credit-wallet' ),
						$plugin_label
					)
				);
			}
		}

		if ( $do_history ) {
			$history_entry = sscp_migration_import_history( $user_id, $plugin, $plugin_label, $name );

			if ( $history_entry ) {
				$user_entries[] = $history_entry;
			} elseif ( ! $do_balance && ! $do_vouchers ) {
				$user_entries[] = sscp_migration_entry(
					$user_id,
					$name,
					'skipped',
					'history',
					sprintf(
						/* translators: %s: source plugin name. */
						__( 'No history found in %s.', 'relywp-store-credit-wallet' ),
						$plugin_label
					)
				);
			}
		}

		foreach ( $user_entries as $entry ) {
			switch ( $entry['status'] ) {
				case 'updated':
					$counts['updated']++;
					break;
				case 'unchanged':
					$counts['unchanged']++;
					break;
				case 'error':
					$counts['errors']++;
					break;
				default:
					$counts['skipped']++;
			}

			if ( 'vouchers' === $entry['action'] ) {
				$counts['vouchers'] += (int) $entry['count'];
			} elseif ( 'history' === $entry['action'] ) {
				$counts['history'] += (int) $entry['count'];
			}

			if ( in_array( $entry['action'], array( 'balance', 'vouchers' ), true ) && 'updated' === $entry['status'] && null !== $entry['amount'] ) {
				$counts['amount'] += (float) $entry['amount'];
			}

			$entries[] = $entry;
		}

		$processed++;
	}

	$counts['amount']              = round( $counts['amount'], 4 );
	$counts['running_amount']      = round( $running + $counts['amount'], 4 );
	$counts['running_amount_text'] = sscp_migration_format_amount( $counts['running_amount'] );

	$next_offset = $offset + count( $user_ids );
	$complete    = ( $next_offset >= $total );

	// Reaching completion means the source plugin is still active (its data was
	// just read above), so every migrated balance now exists in both systems.
	if ( $complete ) {
		$entries[] = sscp_migration_entry(
			0,
			'',
			'notice',
			'general',
			sprintf(
				/* translators: %s: source plugin name. */
				__( 'Verify before you remove %1$s: compare a sample of customers’ balances, vouchers and history in this plugin against %1$s, and only deactivate %1$s once everything matches. Until then the same credit exists in both systems, so do not leave both active for longer than needed.', 'relywp-store-credit-wallet' ),
				$plugin_label
			)
		);
	}

	wp_send_json_success(
		array(
			'entries'     => $entries,
			'counts'      => $counts,
			'complete'    => $complete,
			'next_offset' => $next_offset,
			'processed'   => $processed,
			'total'       => $total,
		)
	);
}
