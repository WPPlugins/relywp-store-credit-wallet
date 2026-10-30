<?php
/**
 * Admin: menus, asset loading, settings save flow and header rendering.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Load admin-only settings infrastructure.
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/settings-sanitize.php';

if ( is_admin() ) {
	require_once SSCP_PLUGIN_PATH . 'includes/admin/pages/settings-page.php';
	require_once SSCP_PLUGIN_PATH . 'includes/admin/pages/customer-detail-page.php';
	require_once SSCP_PLUGIN_PATH . 'includes/admin/pages/customers-page.php';
	require_once SSCP_PLUGIN_PATH . 'includes/admin/pages/vouchers-page.php';
	require_once SSCP_PLUGIN_PATH . 'includes/admin/pages/activity-page.php';
	require_once SSCP_PLUGIN_PATH . 'includes/admin/pages/reports-page.php';
	require_once SSCP_PLUGIN_PATH . 'includes/admin/user-profile.php';
	require_once SSCP_PLUGIN_PATH . 'includes/admin/setup-wizard.php';
}

/* -------------------------------------------------------------------------
 * Admin menus
 * ---------------------------------------------------------------------- */

/**
 * Register the top-level menu and submenus.
 */
function sscp_register_admin_menus() {

	add_menu_page(
		__( 'Store Credit', 'relywp-store-credit-wallet' ),
		__( 'Store Credit', 'relywp-store-credit-wallet' ),
		'manage_woocommerce',
		'sscp-settings',
		'sscp_settings_page',
		'dashicons-money-alt',
		58
	);

	add_submenu_page(
		'sscp-settings',
		__( 'Settings', 'relywp-store-credit-wallet' ),
		__( 'Settings', 'relywp-store-credit-wallet' ),
		'manage_woocommerce',
		'sscp-settings',
		'sscp_settings_page'
	);

	add_submenu_page(
		'sscp-settings',
		__( 'Customers', 'relywp-store-credit-wallet' ),
		__( 'Customers', 'relywp-store-credit-wallet' ),
		'manage_woocommerce',
		'sscp-customers',
		'sscp_customers_page'
	);

	add_submenu_page(
		null,
		__( 'Customer Overview', 'relywp-store-credit-wallet' ),
		__( 'Customer Overview', 'relywp-store-credit-wallet' ),
		'manage_woocommerce',
		'sscp-customer',
		'sscp_customer_detail_page'
	);

	// Hidden page (no parent slug): reachable via its URL and the Customers page
	// toolbar button, but kept out of the admin menu.
	add_submenu_page(
		null,
		__( 'Add or Remove Credit', 'relywp-store-credit-wallet' ),
		__( 'Add or Remove Credit', 'relywp-store-credit-wallet' ),
		'manage_woocommerce',
		'sscp-manage-credit',
		'sscp_manage_credit_page'
	);

	add_submenu_page(
		'sscp-settings',
		__( 'Vouchers', 'relywp-store-credit-wallet' ),
		__( 'Vouchers', 'relywp-store-credit-wallet' ),
		'manage_woocommerce',
		'sscp-vouchers',
		'sscp_vouchers_page'
	);

	add_submenu_page(
		'sscp-settings',
		__( 'Activity', 'relywp-store-credit-wallet' ),
		__( 'Activity', 'relywp-store-credit-wallet' ),
		'manage_woocommerce',
		'sscp-activity',
		'sscp_activity_page'
	);

	add_submenu_page(
		'sscp-settings',
		__( 'Reports & Analytics', 'relywp-store-credit-wallet' ),
		__( 'Reports', 'relywp-store-credit-wallet' ),
		'manage_woocommerce',
		'sscp-reports',
		'sscp_reports_page'
	);
}
add_action( 'admin_menu', 'sscp_register_admin_menus' );

/**
 * The set of plugin admin page slugs (used for asset gating & nav).
 *
 * @return array
 */
function sscp_get_admin_page_slugs() {
	return apply_filters( 'sscp_admin_page_slugs', array(
		'sscp-settings',
		'sscp-customers',
		'sscp-customer',
		'sscp-manage-credit',
		'sscp-vouchers',
		'sscp-activity',
		'sscp-reports',
	) );
}

/**
 * Whether the current admin screen belongs to this plugin.
 *
 * @param string $hook Current admin hook suffix.
 * @return bool
 */
function sscp_is_plugin_admin_page( $hook = '' ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page detection.
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	return in_array( $page, sscp_get_admin_page_slugs(), true );
}

/* -------------------------------------------------------------------------
 * Asset loading
 * ---------------------------------------------------------------------- */

/**
 * Enqueue admin CSS/JS on the plugin's screens only.
 *
 * @param string $hook Current admin hook suffix.
 */
function sscp_enqueue_admin_assets( $hook ) {
	if ( ! sscp_is_plugin_admin_page( $hook ) ) {
		return;
	}

	$css_url = SSCP_PLUGIN_URL . 'assets/css/';
	$js_url  = SSCP_PLUGIN_URL . 'assets/js/';

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page detection.
	$current_page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	$is_settings  = ( 'sscp-settings' === $current_page );

	wp_enqueue_style( 'sscp-admin-header', $css_url . 'admin-header.css', array(), SSCP_VERSION );
	wp_enqueue_style( 'sscp-admin-settings', $css_url . 'admin-settings.css', array( 'sscp-admin-header' ), SSCP_VERSION );

	// Reports & Analytics page specific styles.
	if ( 'sscp-reports' === $current_page ) {
		wp_enqueue_style( 'sscp-admin-reports', $css_url . 'admin-reports.css', array( 'sscp-admin-settings' ), SSCP_VERSION );
	}

	// Colour, image and rich-text fields only exist on the Settings screen, so the
	// editor, media and colour-picker assets are not loaded anywhere else.
	if ( $is_settings ) {
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style( 'sscp-admin-card-builder', $css_url . 'admin-card-builder.css', array( 'sscp-admin-settings' ), SSCP_VERSION );
		wp_enqueue_editor();
		wp_enqueue_media();
	}

	wp_enqueue_script(
		'sscp-voucher-card',
		$js_url . 'voucher-card.js',
		array(),
		SSCP_VERSION,
		true
	);

	$settings_script_deps = array( 'jquery', 'sscp-voucher-card' );
	if ( $is_settings ) {
		$settings_script_deps[] = 'wp-color-picker';
	}

	wp_enqueue_script(
		'sscp-admin-settings',
		$js_url . 'admin-settings.js',
		$settings_script_deps,
		SSCP_VERSION,
		true
	);

	wp_localize_script( 'sscp-admin-settings', 'sscpSettings', array(
		'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
		'nonce'     => wp_create_nonce( 'sscp_admin_nonce' ),
		'storeName' => get_bloginfo( 'name' ),
		'rules'     => sscp_get_conditional_rules_js_config(),
		'i18n'      => array(
			'confirmDelete'   => __( 'Are you sure you want to delete this?', 'relywp-store-credit-wallet' ),
			'genericError'    => __( 'Something went wrong. Please try again.', 'relywp-store-credit-wallet' ),
			'unsavedIn'       => __( 'Unsaved changes in:', 'relywp-store-credit-wallet' ),
			'unsavedTab'      => __( '(unsaved changes)', 'relywp-store-credit-wallet' ),
			/* translators: %s: the text typed into the settings search box. */
			'searchNoResults' => __( 'No settings match “%s”.', 'relywp-store-credit-wallet' ),
			'searchHidden'    => __( 'Hidden until a related setting is turned on', 'relywp-store-credit-wallet' ),
			'searchTab'       => __( 'Settings tab', 'relywp-store-credit-wallet' ),
		),
	) );

	// Customers list + Customer Overview specific assets.
	if ( in_array( $current_page, array( 'sscp-customers', 'sscp-customer' ), true ) ) {
		wp_enqueue_style( 'sscp-admin-customer', $css_url . 'admin-customer.css', array( 'sscp-admin-settings' ), SSCP_VERSION );

		wp_enqueue_script(
			'sscp-admin-customer',
			$js_url . 'admin-customer.js',
			array( 'jquery' ),
			SSCP_VERSION,
			true
		);

		wp_localize_script( 'sscp-admin-customer', 'sscpCustomer', array(
			'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
			// Only force a reload when a credit filter is active on the Customers
			// list, since an edit can move a row in or out of the filtered set.
			// Otherwise the AJAX response updates the figures in place (see
			// admin-customer.js) and a reload would only be jarring.
			'reloadOnSuccess' => sscp_customer_credit_requires_reload( $current_page ),
			// Amounts typed into the credit controls are in the base currency.
			'currency'        => sscp_admin_base_currency_format(),
			'strings'         => array(
				'invalidAmount'     => __( 'Please enter a valid amount.', 'relywp-store-credit-wallet' ),
				'confirmRemove'     => __( 'Are you sure you want to remove this credit?', 'relywp-store-credit-wallet' ),
				/* translators: 1: credit amount, 2: customer name. */
				'confirmAddTo'      => __( 'Add %1$s of store credit to %2$s?', 'relywp-store-credit-wallet' ),
				/* translators: 1: credit amount, 2: customer name. */
				'confirmRemoveFrom' => __( 'Remove %1$s of store credit from %2$s?', 'relywp-store-credit-wallet' ),
				'success'           => __( 'Credit updated.', 'relywp-store-credit-wallet' ),
				'error'             => __( 'Error updating credit. Please try again.', 'relywp-store-credit-wallet' ),
				'copied'            => __( 'Copied!', 'relywp-store-credit-wallet' ),
			),
		) );
	}

	// The Add/Remove Credit and Create Voucher forms (and the Activity customer
	// filter) use WooCommerce's AJAX customer search so any customer is findable -
	// a plain <select> silently capped the list at 200 users. wc-enhanced-select is
	// registered by WooCommerce on admin_init; woocommerce_admin_styles carries its
	// select2 theming.
	if ( in_array( $current_page, array( 'sscp-customers', 'sscp-manage-credit', 'sscp-vouchers', 'sscp-activity' ), true ) ) {
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_style( 'woocommerce_admin_styles' );
	}
}
add_action( 'admin_enqueue_scripts', 'sscp_enqueue_admin_assets' );

/**
 * Whether an inline credit change should trigger a full page reload.
 *
 * The Customers list and Customer Overview both update the on-screen figures
 * from the AJAX response, so a reload is only needed on the Customers list when
 * a credit filter is active - there an add/remove can move a customer in or out
 * of the filtered set, which the in-place update cannot reflect.
 *
 * @param string $current_page Current admin page slug.
 * @return bool
 */
function sscp_customer_credit_requires_reload( $current_page ) {
	if ( 'sscp-customers' !== $current_page ) {
		return false;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter detection.
	$filter = isset( $_GET['credit_filter'] ) ? sanitize_key( wp_unslash( $_GET['credit_filter'] ) ) : '';

	return in_array( $filter, array( 'has_credit', 'no_credit' ), true );
}

/**
 * The shop's base-currency price format, for formatting amounts in admin scripts.
 *
 * Manual credit amounts are entered in the base currency, so a confirmation that
 * repeats the amount back must not use a currency switcher's active currency.
 *
 * @return array symbol|position|decimals|decimalSep|thousandSep
 */
function sscp_admin_base_currency_format() {
	if ( ! function_exists( 'get_woocommerce_currency_symbol' ) ) {
		return array(
			'symbol'      => '',
			'position'    => 'left',
			'decimals'    => 2,
			'decimalSep'  => '.',
			'thousandSep' => ',',
		);
	}

	return array(
		'symbol'      => html_entity_decode( get_woocommerce_currency_symbol( get_option( 'woocommerce_currency' ) ), ENT_QUOTES, 'UTF-8' ),
		'position'    => (string) get_option( 'woocommerce_currency_pos', 'left' ),
		'decimals'    => wc_get_price_decimals(),
		'decimalSep'  => wc_get_price_decimal_separator(),
		'thousandSep' => wc_get_price_thousand_separator(),
	);
}

/**
 * Build the conditional-rules schema passed to the admin settings script.
 *
 * Returns an empty array when the PRO engine is not loaded.
 *
 * @return array
 */
function sscp_get_conditional_rules_js_config() {
	if ( ! function_exists( 'sscp_conditional_actions' ) ) {
		return array();
	}

	return array(
		'actions'   => array(
			'earn'   => sscp_conditional_actions( 'earn' ),
			'redeem' => sscp_conditional_actions( 'redeem' ),
		),
		'actionNotes' => array(
			'earn'   => sscp_conditional_action_notes( 'earn' ),
			'redeem' => sscp_conditional_action_notes( 'redeem' ),
		),
		'conditionNotes' => function_exists( 'sscp_conditional_condition_notes' ) ? sscp_conditional_condition_notes() : array(),
		'operators' => array(
			'list'      => array(
				'include' => __( 'Is one of', 'relywp-store-credit-wallet' ),
				// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Operator label key, not a query argument.
				'exclude' => __( 'Is not one of', 'relywp-store-credit-wallet' ),
			),
			'threshold' => array(
				'gte' => __( 'Is at least', 'relywp-store-credit-wallet' ),
				'lte' => __( 'Is at most', 'relywp-store-credit-wallet' ),
			),
		),
		'percentActions'   => array_values( sscp_conditional_percent_actions() ),
		'amountActions'    => array_values( sscp_conditional_amount_actions() ),
		'valuelessActions' => array_values( sscp_conditional_valueless_actions() ),
		'valueConditions'  => array_values( sscp_conditional_value_conditions() ),
		'currencySymbol'   => function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol() ) : '',
		'i18n'             => array(
			'amount'    => __( 'Amount', 'relywp-store-credit-wallet' ),
			'items'     => __( 'Items', 'relywp-store-credit-wallet' ),
			'noResults' => __( 'No matches found', 'relywp-store-credit-wallet' ),
			'searching' => __( 'Searching…', 'relywp-store-credit-wallet' ),
		),
	);
}

/* -------------------------------------------------------------------------
 * Header rendering
 * ---------------------------------------------------------------------- */

/**
 * Render the branded admin header used across plugin pages.
 *
 * @param string $page_title Current page title.
 */
function sscp_render_admin_header( $page_title = '' ) {
	include SSCP_PLUGIN_PATH . 'includes/admin/templates/header.php';
}

/**
 * Transient key for the header analytics snapshot.
 */
if ( ! defined( 'SSCP_ANALYTICS_SNAPSHOT_TRANSIENT' ) ) {
	define( 'SSCP_ANALYTICS_SNAPSHOT_TRANSIENT', 'sscp_admin_analytics_snapshot' );
}

/**
 * Snapshot of analytics for the header stats bar.
 *
 * Two aggregates (a SUM over usermeta and a join across posts + postmeta) that
 * render on every plugin admin page, so the result is cached for five minutes
 * and invalidated whenever a balance or a voucher changes.
 *
 * @return array
 */
function sscp_get_admin_analytics_snapshot() {
	global $wpdb;

	$cached = get_transient( SSCP_ANALYTICS_SNAPSHOT_TRANSIENT );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; result cached in a transient below.
	$total_account = (float) $wpdb->get_var( "SELECT SUM(meta_value) FROM {$wpdb->usermeta} WHERE meta_key = '_sscp_balance'" );

	/*
	 * Active voucher coupons: sum their remaining balance (coupon_amount).
	 *
	 * Vouchers are only trashed on an explicit status change, so a voucher that
	 * has simply passed its expiry date is still `publish` with a positive
	 * amount. Filter those out here so the header agrees with the derived status
	 * sscp_get_voucher() reports to customers - otherwise the outstanding
	 * liability includes credit that can no longer be redeemed.
	 *
	 * `date_expires` is stored by WooCommerce as a UTC timestamp, and the meta
	 * row is deleted when a coupon has no expiry - hence the LEFT JOIN and the
	 * NULL/empty allowance.
	 */
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table names; expiry bound via prepare(); result cached in a transient below.
	$voucher_rows = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT amt.meta_value
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} flag ON flag.post_id = p.ID AND flag.meta_key = '_sscp_credit_voucher' AND flag.meta_value = 'yes'
			 INNER JOIN {$wpdb->postmeta} amt ON amt.post_id = p.ID AND amt.meta_key = 'coupon_amount'
			 LEFT JOIN {$wpdb->postmeta} vexpiry ON vexpiry.post_id = p.ID AND vexpiry.meta_key = 'date_expires'
			 LEFT JOIN {$wpdb->postmeta} vstatus ON vstatus.post_id = p.ID AND vstatus.meta_key = '_sscp_status'
			 WHERE p.post_type = 'shop_coupon'
			   AND p.post_status = 'publish'
			   AND ( vstatus.meta_value IS NULL OR vstatus.meta_value != 'cancelled' )
			   AND ( vexpiry.meta_value IS NULL OR vexpiry.meta_value = '' OR vexpiry.meta_value + 0 >= %d )",
			time()
		)
	);

	$total_voucher   = 0.0;
	$active_vouchers = 0;
	foreach ( (array) $voucher_rows as $amount ) {
		if ( (float) $amount > 0 ) {
			$total_voucher += (float) $amount;
			$active_vouchers++;
		}
	}

	$snapshot = array(
		'total_outstanding' => round( $total_account + $total_voucher, 2 ),
		'total_account'     => round( $total_account, 2 ),
		'total_voucher'     => round( $total_voucher, 2 ),
		'active_vouchers'   => $active_vouchers,
	);

	set_transient( SSCP_ANALYTICS_SNAPSHOT_TRANSIENT, $snapshot, 5 * MINUTE_IN_SECONDS );

	return $snapshot;
}

/**
 * Invalidate the header analytics snapshot.
 *
 * Hooked to every event that moves a balance or a voucher amount, so the stats
 * bar reflects an adjustment immediately rather than after the TTL.
 */
function sscp_flush_admin_analytics_cache() {
	delete_transient( SSCP_ANALYTICS_SNAPSHOT_TRANSIENT );
}
add_action( 'sscp_balance_adjusted', 'sscp_flush_admin_analytics_cache' );
add_action( 'sscp_voucher_created', 'sscp_flush_admin_analytics_cache' );
// Covers voucher creation, partial redemption, status changes and deletion -
// every one of those saves or removes the underlying coupon.
add_action( 'woocommerce_new_coupon', 'sscp_flush_admin_analytics_cache' );
add_action( 'woocommerce_update_coupon', 'sscp_flush_admin_analytics_cache' );
add_action( 'woocommerce_trash_coupon', 'sscp_flush_admin_analytics_cache' );
add_action( 'woocommerce_delete_coupon', 'sscp_flush_admin_analytics_cache' );

/* -------------------------------------------------------------------------
 * Settings save flow
 * ---------------------------------------------------------------------- */

/**
 * Handle the settings form submission.
 */
function sscp_handle_settings_save() {
	if ( empty( $_POST['sscp_save_settings'] ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	if ( ! isset( $_POST['sscp_settings_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sscp_settings_nonce'] ) ), 'sscp_save_settings_action' ) ) {
		return;
	}

	$result = sscp_process_settings_save();

	$redirect = add_query_arg(
		array(
			'page'           => 'sscp-settings',
			'sscp-saved'     => $result ? '1' : '0',
			'settings-error' => $result ? false : 'save-failed',
		),
		admin_url( 'admin.php' )
	);

	// Send the user back to the tab they were on. The fragment is read by
	// admin-settings.js on load and re-validated against the tabs that exist.
	$active_tab = isset( $_POST['sscp_active_tab'] ) ? sanitize_key( wp_unslash( $_POST['sscp_active_tab'] ) ) : '';
	if ( '' !== $active_tab ) {
		$redirect .= '#tab-' . $active_tab;
	}

	wp_safe_redirect( $redirect );
	exit;
}
add_action( 'admin_init', 'sscp_handle_settings_save' );

/**
 * Recover the posted settings payload, falling back to php://input when the
 * form is large and PHP truncated $_POST.
 *
 * @return array
 */
function sscp_get_settings_post_data() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by caller.
	if ( ! empty( $_POST ) && isset( $_POST['sscp_form_end'] ) ) {
		return wp_unslash( $_POST );
	}

	// Fall back to the raw request body. This is a local PHP stream, not a remote
	// resource, so WP_Filesystem / wp_remote_get() are not applicable - it is the
	// only way to recover the payload when PHP's max_input_vars truncated $_POST.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the raw request body; no filesystem or HTTP API equivalent.
	$raw = file_get_contents( 'php://input' );
	if ( ! empty( $raw ) ) {
		$parsed = array();
		parse_str( $raw, $parsed );
		if ( isset( $parsed['sscp_save_settings'] ) ) {
			return $parsed;
		}
	}

	return ! empty( $_POST ) ? wp_unslash( $_POST ) : array();
	// phpcs:enable WordPress.Security.NonceVerification.Missing
}

/**
 * Process and persist the settings form.
 *
 * @return bool True on success.
 */
function sscp_process_settings_save() {
	$post = sscp_get_settings_post_data();

	if ( ! sscp_validate_settings_payload( $post ) ) {
		return false;
	}

	$options = get_option( 'sscp_options', array() );
	$options = is_array( $options ) ? $options : array();

	$previous = $options;

	foreach ( sscp_get_option_fields() as $group => $group_fields ) {
		foreach ( $group_fields as $key => $field ) {
			$type    = $field['type'];
			$default = isset( $field['default'] ) ? $field['default'] : '';

			if ( 'checkbox' === $type ) {
				$raw = isset( $post[ $key ] ) ? $post[ $key ] : 0;
			} elseif ( 'array' === $type ) {
				$raw = isset( $post[ $key ] ) ? $post[ $key ] : array();
			} else {
				if ( ! array_key_exists( $key, $post ) ) {
					continue;
				}
				$raw = $post[ $key ];
			}

			$options[ $key ] = sscp_sanitize_field_value( $raw, $type, $default, $key );
		}
	}

	$options = sscp_enforce_credit_system_minimum( $options, $previous );
	$options = sscp_prepare_settings_options_for_database( $options );

	$saved = sscp_save_settings_option_value( $options );

	if ( $saved ) {
		$user_id = get_current_user_id();
		if ( ! get_user_meta( $user_id, 'sscp_user_settings_first_saved', true ) ) {
			update_user_meta( $user_id, 'sscp_user_settings_first_saved', time() );
		}

		/**
		 * Fires after plugin settings are saved successfully.
		 *
		 * @param array $options The saved options array.
		 */
		do_action( 'sscp_settings_saved', $options );
	}

	return $saved;
}

/**
 * Keep at least one credit system enabled.
 *
 * A store with both Account Balance and Credit Vouchers off has nowhere to hold
 * store credit at all. The settings page enforces this live by swapping the
 * toggles; this is the backstop for saves that arrive without that script.
 *
 * Mirrors the front-end behaviour: turning off the last enabled system switches
 * the store over to the other one rather than leaving it with neither.
 *
 * @param array $options  Options about to be saved.
 * @param array $previous Options as they were before this save.
 * @return array
 */
function sscp_enforce_credit_system_minimum( $options, $previous ) {
	if ( ! empty( $options['enable_account_credit'] ) || ! empty( $options['enable_voucher_credit'] ) ) {
		return $options;
	}

	if ( ! empty( $previous['enable_account_credit'] ) && empty( $previous['enable_voucher_credit'] ) ) {
		$options['enable_voucher_credit'] = 1;
	} else {
		// Voucher-only before, or both turned off at once: fall back to account
		// balance, the system enabled by default.
		$options['enable_account_credit'] = 1;
	}

	return $options;
}

/**
 * Validate the posted payload contains our markers.
 *
 * @param array $post Posted data.
 * @return bool
 */
function sscp_validate_settings_payload( $post ) {
	return is_array( $post ) && isset( $post['sscp_save_settings'] );
}

/**
 * Determine whether the options table can store 4-byte unicode (emoji).
 *
 * @return bool
 */
function sscp_options_table_supports_emoji() {
	global $wpdb;

	$charset = $wpdb->get_col_charset( $wpdb->options, 'option_value' );
	return 'utf8mb4' === $charset;
}

/**
 * Strip data the database column cannot store (e.g. 4-byte emoji on utf8mb3).
 *
 * @param array $options Options array.
 * @return array
 */
function sscp_prepare_settings_options_for_database( $options ) {
	global $wpdb;

	if ( sscp_options_table_supports_emoji() ) {
		return $options;
	}

	array_walk_recursive( $options, function( &$value ) use ( $wpdb ) {
		if ( is_string( $value ) && '' !== $value ) {
			$stripped = $wpdb->strip_invalid_text_for_column( $wpdb->options, 'option_value', $value );
			if ( ! is_wp_error( $stripped ) ) {
				$value = $stripped;
			}
		}
	} );

	return $options;
}

/**
 * Persist the options array robustly, verifying the write actually landed.
 *
 * @param array $options Options.
 * @return bool
 */
function sscp_save_settings_option_value( $options ) {
	$updated = update_option( 'sscp_options', $options );

	if ( $updated ) {
		return true;
	}

	// update_option returns false when the value is unchanged; treat as success.
	sscp_clean_settings_option_cache();
	$stored = sscp_get_settings_option_from_database();

	if ( sscp_settings_option_values_match( $stored, $options ) ) {
		return true;
	}

	// The option row may be missing entirely.
	if ( false === $stored ) {
		$added = add_option( 'sscp_options', $options, '', false );
		if ( $added ) {
			return true;
		}
	}

	// Final verification from the database.
	sscp_clean_settings_option_cache();
	$stored = sscp_get_settings_option_from_database();

	return sscp_settings_option_values_match( $stored, $options );
}

/**
 * Clear caches for the options entry.
 */
function sscp_clean_settings_option_cache() {
	wp_cache_delete( 'sscp_options', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
}

/**
 * Read the options value directly from the database.
 *
 * @return mixed False if the row does not exist.
 */
function sscp_get_settings_option_from_database() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verification read bypassing cache.
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'sscp_options' ) );

	if ( null === $value ) {
		return false;
	}

	return maybe_unserialize( $value );
}

/**
 * Compare two option arrays for equivalence.
 *
 * @param mixed $a First.
 * @param mixed $b Second.
 * @return bool
 */
function sscp_settings_option_values_match( $a, $b ) {
	if ( ! is_array( $a ) || ! is_array( $b ) ) {
		return false;
	}
	return wp_json_encode( $a ) === wp_json_encode( $b );
}

/* -------------------------------------------------------------------------
 * AJAX: hide setup guide
 * ---------------------------------------------------------------------- */

/**
 * Persist the user's choice to hide the quick setup guide.
 */
function sscp_ajax_hide_setup_guide() {
	check_ajax_referer( 'sscp_admin_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error();
	}

	update_user_meta( get_current_user_id(), 'sscp_hide_setup_guide', 1 );
	wp_send_json_success();
}
add_action( 'wp_ajax_sscp_hide_setup_guide', 'sscp_ajax_hide_setup_guide' );

/* -------------------------------------------------------------------------
 * Input helpers
 * ---------------------------------------------------------------------- */

/**
 * Parse an admin-entered credit amount into a safe, finite, bounded float.
 *
 * (float) accepts values like "1e400" (INF), which survives round()/max() and
 * corrupts the stored meta and the %f log insert. Amounts are money: finite,
 * non-negative, and bounded.
 *
 * @param mixed $raw Raw input.
 * @return float Sanitized amount (0.0 when invalid).
 */
function sscp_sanitize_amount_input( $raw ) {
	if ( ! is_scalar( $raw ) ) {
		return 0.0;
	}

	$amount = (float) str_replace( ',', '.', (string) $raw );

	if ( ! is_finite( $amount ) || $amount < 0 ) {
		return 0.0;
	}

	return round( min( $amount, 999999999.9999 ), 4 );
}
