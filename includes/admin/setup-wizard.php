<?php

/**
 * Setup wizard.
 *
 * A guided walkthrough of the settings every store needs to decide on, explained
 * in plain language with live previews. It runs inside the normal admin screen,
 * opens once after the plugin is first activated, and can be relaunched any time
 * from the Settings page.
 *
 * Each step saves through the same schema, sanitizer and `sscp_settings_saved`
 * hooks as the Settings page, so leaving part-way keeps everything chosen so
 * far, and the result is identical to configuring the same options by hand.
 *
 * @package RelyWP Store Credit for WooCommerce
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Transient asking for a one-off redirect into the wizard after activation.
 */
if ( !defined( 'SSCP_SETUP_WIZARD_REDIRECT' ) ) {
    define( 'SSCP_SETUP_WIZARD_REDIRECT', 'sscp_setup_wizard_redirect' );
}
/* -------------------------------------------------------------------------
 * Steps & state
 * ---------------------------------------------------------------------- */
/**
 * The wizard steps, in order.
 *
 * The first and last steps are the welcome and finish screens; everything in
 * between saves settings.
 *
 * @return array Step key => label|hint.
 */
function sscp_setup_wizard_steps() {
    return array(
        'welcome'    => array(
            'label' => __( 'Welcome', 'relywp-store-credit-wallet' ),
            'hint'  => __( 'How store credit works', 'relywp-store-credit-wallet' ),
        ),
        'credit'     => array(
            'label' => __( 'Credit types', 'relywp-store-credit-wallet' ),
            'hint'  => __( 'Balance, vouchers or both', 'relywp-store-credit-wallet' ),
        ),
        'earn'       => array(
            'label' => __( 'Getting credit', 'relywp-store-credit-wallet' ),
            'hint'  => __( 'Refunds, top-ups, gift cards', 'relywp-store-credit-wallet' ),
        ),
        'spend'      => array(
            'label' => __( 'Spending credit', 'relywp-store-credit-wallet' ),
            'hint'  => __( 'Cart, checkout and limits', 'relywp-store-credit-wallet' ),
        ),
        'experience' => array(
            'label' => __( 'Look & feel', 'relywp-store-credit-wallet' ),
            'hint'  => __( 'Colors and customer dashboard', 'relywp-store-credit-wallet' ),
        ),
        'notify'     => array(
            'label' => __( 'Emails & extras', 'relywp-store-credit-wallet' ),
            'hint'  => __( 'Notifications and power-ups', 'relywp-store-credit-wallet' ),
        ),
        'ready'      => array(
            'label' => __( 'Ready!', 'relywp-store-credit-wallet' ),
            'hint'  => __( 'Try it and next steps', 'relywp-store-credit-wallet' ),
        ),
    );
}

/**
 * The settings each step saves.
 *
 * Only keys that exist in this build's schema are kept, so a PRO setting is
 * never written (or reset) by the free version. Every key listed here must be
 * rendered by its step: an unticked checkbox is not submitted, so a listed
 * checkbox that is missing from the page would be saved as off.
 *
 * @return array Step key => setting keys.
 */
function sscp_setup_wizard_step_fields() {
    $fields = array(
        'credit'     => array(
            'enable_account_credit',
            'enable_voucher_credit',
            'credit_delivery_method',
            'credit_label'
        ),
        'earn'       => array(
            'enable_refund_to_credit',
            'refund_credit_delivery',
            'enable_credit_topup',
            'topup_min_amount',
            'topup_max_amount',
            'enable_giftcard_products',
            'enable_earn_purchase',
            'earn_purchase_rate'
        ),
        'spend'      => array(
            'show_redeem_on_cart',
            'show_redeem_on_checkout',
            'show_compact_widget',
            'enable_credit_gateway',
            'allow_partial_redemption',
            'allow_voucher_code_entry',
            'voucher_combine_account',
            'min_redemption_amount',
            'max_redemption_percent'
        ),
        'experience' => array(
            'redeem_tool_primary',
            'redeem_tool_secondary',
            'redeem_tool_style',
            'redeem_tool_theme',
            'show_myaccount_credit',
            'myaccount_menu_label',
            'show_credit_history'
        ),
        'notify'     => array(
            'email_on_credit_added',
            'email_on_voucher_created',
            'enable_credit_expiry',
            'credit_expiry_days',
            'enable_voucher_expiry',
            'voucher_expiry_days',
            'enable_gifting'
        ),
    );
    foreach ( $fields as $step => $keys ) {
        $fields[$step] = array_values( array_filter( $keys, 'sscp_setting_available' ) );
    }
    return $fields;
}

/**
 * The wizard's saved progress.
 *
 * @return array status|furthest|topup_page_id|completed_at. Status is '' (never
 *               opened), 'started', 'completed' or 'skipped'.
 */
function sscp_setup_wizard_get_state() {
    $state = get_option( 'sscp_setup_wizard', array() );
    return wp_parse_args( ( is_array( $state ) ? $state : array() ), array(
        'status'        => '',
        'furthest'      => 0,
        'topup_page_id' => 0,
        'completed_at'  => 0,
    ) );
}

/**
 * Merge changes into the wizard's saved progress.
 *
 * @param array $changes Keys to update.
 */
function sscp_setup_wizard_update_state(  $changes  ) {
    update_option( 'sscp_setup_wizard', array_merge( sscp_setup_wizard_get_state(), $changes ), false );
}

/**
 * URL of the wizard, optionally opened at a step.
 *
 * @param string $step Step key.
 * @return string
 */
function sscp_setup_wizard_url(  $step = ''  ) {
    $args = array(
        'page' => 'sscp-setup',
    );
    if ( '' !== $step ) {
        $args['step'] = $step;
    }
    return add_query_arg( $args, admin_url( 'admin.php' ) );
}

/**
 * The step to open: the one requested in the URL, as long as it has been
 * reached before, otherwise the welcome screen.
 *
 * @return string
 */
function sscp_setup_wizard_current_step() {
    $keys = array_keys( sscp_setup_wizard_steps() );
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation parameter.
    $requested = ( isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '' );
    $index = array_search( $requested, $keys, true );
    if ( false === $index || $index > (int) sscp_setup_wizard_get_state()['furthest'] ) {
        return $keys[0];
    }
    return $requested;
}

/**
 * Whether the current admin request is the wizard screen.
 *
 * @return bool
 */
function sscp_is_setup_wizard_screen() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page detection.
    return is_admin() && isset( $_GET['page'] ) && 'sscp-setup' === sanitize_key( wp_unslash( $_GET['page'] ) );
}

/* -------------------------------------------------------------------------
 * Launching after activation
 * ---------------------------------------------------------------------- */
/**
 * Queue the one-off redirect into the wizard. Called from the activation hook.
 *
 * Only a genuinely new install is sent there: a store that already has saved
 * settings (an update, or a reactivation) or that has already seen the wizard
 * is left alone, and can still open it from the Settings page.
 */
function sscp_setup_wizard_queue_redirect() {
    if ( is_network_admin() ) {
        return;
    }
    if ( '' !== sscp_setup_wizard_get_state()['status'] || false !== get_option( 'sscp_options', false ) ) {
        return;
    }
    set_transient( SSCP_SETUP_WIZARD_REDIRECT, 1, DAY_IN_SECONDS );
}

/**
 * Send the admin into the wizard on the first admin page load after activation.
 *
 * Runs after the Freemius SDK's own activation redirect (admin_init priority 10).
 * While the SDK still needs the opt-in or licence screen, the redirect waits:
 * once that is done the SDK forwards to the Settings page, and the wizard takes
 * over from there.
 */
function sscp_setup_wizard_maybe_redirect() {
    if ( !get_transient( SSCP_SETUP_WIZARD_REDIRECT ) ) {
        return;
    }
    if ( wp_doing_ajax() || wp_doing_cron() || is_network_admin() || !current_user_can( 'manage_woocommerce' ) ) {
        return;
    }
    // Bulk activation: WordPress convention is to never redirect away from it.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag set by WordPress on bulk activation.
    if ( isset( $_GET['activate-multi'] ) || sscp_is_setup_wizard_screen() ) {
        delete_transient( SSCP_SETUP_WIZARD_REDIRECT );
        return;
    }
    if ( function_exists( 'sscp_fs' ) && method_exists( sscp_fs(), 'is_activation_mode' ) && sscp_fs()->is_activation_mode() ) {
        return;
    }
    // Only take over a plain page view, never a form submission or admin-post action.
    $method = ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET' );
    if ( 'GET' !== $method || 'admin-post.php' === $GLOBALS['pagenow'] ) {
        return;
    }
    delete_transient( SSCP_SETUP_WIZARD_REDIRECT );
    $status = sscp_setup_wizard_get_state()['status'];
    if ( in_array( $status, array('completed', 'skipped'), true ) ) {
        return;
    }
    // Record that the wizard has been shown, so leaving it through another admin
    // link and later reactivating the plugin does not redirect again.
    if ( '' === $status ) {
        sscp_setup_wizard_update_state( array(
            'status' => 'started',
        ) );
    }
    wp_safe_redirect( sscp_setup_wizard_url() );
    exit;
}

add_action( 'admin_init', 'sscp_setup_wizard_maybe_redirect', 20 );
/* -------------------------------------------------------------------------
 * Screen
 * ---------------------------------------------------------------------- */
/**
 * Register the wizard under the Store Credit menu.
 *
 * It is a real submenu page, so WordPress knows its parent and keeps the Store
 * Credit menu open while it is on screen, but its entry is removed again before
 * the menu is drawn (see sscp_setup_wizard_hide_menu_entry()) - it is reached
 * from the Settings page and after activation, not from the menu. Registered
 * after the plugin's own pages so it never becomes the menu's first item.
 */
function sscp_setup_wizard_register_page() {
    add_submenu_page(
        'sscp-settings',
        __( 'Store Credit Setup', 'relywp-store-credit-wallet' ),
        __( 'Setup Wizard', 'relywp-store-credit-wallet' ),
        'manage_woocommerce',
        'sscp-setup',
        'sscp_setup_wizard_page'
    );
}

add_action( 'admin_menu', 'sscp_setup_wizard_register_page', 20 );
/**
 * Keep the wizard out of the admin menu.
 *
 * Runs on admin_head: after WordPress has resolved the current page's parent
 * and access, and before the menu is output.
 */
function sscp_setup_wizard_hide_menu_entry() {
    remove_submenu_page( 'sscp-settings', 'sscp-setup' );
}

add_action( 'admin_head', 'sscp_setup_wizard_hide_menu_entry' );
/**
 * Flag the body so the stylesheet can scope screen-level rules to the wizard.
 *
 * @param string $classes Space-separated body classes.
 * @return string
 */
function sscp_setup_wizard_body_class(  $classes  ) {
    return ( sscp_is_setup_wizard_screen() ? $classes . ' sscp-wz-screen' : $classes );
}

add_filter( 'admin_body_class', 'sscp_setup_wizard_body_class' );
/**
 * Highlight Store Credit → Settings in the admin menu while the wizard is open.
 *
 * The wizard has no menu entry of its own, so without this the menu shows no
 * current item at all.
 *
 * @param string $file Current parent menu or submenu slug.
 * @return string
 */
function sscp_setup_wizard_menu_highlight(  $file  ) {
    return ( sscp_is_setup_wizard_screen() ? 'sscp-settings' : $file );
}

add_filter( 'parent_file', 'sscp_setup_wizard_menu_highlight' );
add_filter( 'submenu_file', 'sscp_setup_wizard_menu_highlight' );
/**
 * Keep other plugins' admin notices out of the wizard, so each step stays focused.
 */
function sscp_setup_wizard_strip_notices() {
    if ( !sscp_is_setup_wizard_screen() ) {
        return;
    }
    remove_all_actions( 'admin_notices' );
    remove_all_actions( 'all_admin_notices' );
    remove_all_actions( 'user_admin_notices' );
    remove_all_actions( 'network_admin_notices' );
}

add_action( 'in_admin_header', 'sscp_setup_wizard_strip_notices', 1000 );
/**
 * Enqueue the wizard's assets on its own screen only.
 */
function sscp_setup_wizard_enqueue_assets() {
    if ( !sscp_is_setup_wizard_screen() ) {
        return;
    }
    // The plugin's branded header, shared with the other Store Credit screens.
    wp_enqueue_style(
        'sscp-admin-header',
        SSCP_PLUGIN_URL . 'assets/css/admin-header.css',
        array(),
        SSCP_VERSION
    );
    wp_enqueue_style(
        'sscp-setup-wizard',
        SSCP_PLUGIN_URL . 'assets/css/admin-setup-wizard.css',
        array('dashicons', 'sscp-admin-header'),
        SSCP_VERSION
    );
    wp_enqueue_script(
        'sscp-setup-wizard',
        SSCP_PLUGIN_URL . 'assets/js/admin-setup-wizard.js',
        array('jquery'),
        SSCP_VERSION,
        true
    );
    $keys = array_keys( sscp_setup_wizard_steps() );
    wp_localize_script( 'sscp-setup-wizard', 'sscpWizard', array(
        'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
        'nonce'      => wp_create_nonce( 'sscp_setup_wizard' ),
        'adminNonce' => wp_create_nonce( 'sscp_admin_nonce' ),
        'baseUrl'    => sscp_setup_wizard_url(),
        'steps'      => $keys,
        'current'    => sscp_setup_wizard_current_step(),
        'furthest'   => min( (int) sscp_setup_wizard_get_state()['furthest'], count( $keys ) - 1 ),
        'currency'   => sscp_admin_base_currency_format(),
        'i18n'       => array(
            'saving'        => __( 'Saving…', 'relywp-store-credit-wallet' ),
            'working'       => __( 'Working…', 'relywp-store-credit-wallet' ),
            'saveError'     => __( 'Your settings could not be saved. Please try again.', 'relywp-store-credit-wallet' ),
            'needOneType'   => __( 'Choose at least one: store credit needs somewhere to live.', 'relywp-store-credit-wallet' ),
            'topupRange'    => __( 'The minimum top-up cannot be more than the maximum.', 'relywp-store-credit-wallet' ),
            'cashbackRate'  => __( 'Enter a cashback rate above 0%.', 'relywp-store-credit-wallet' ),
            'expiryDays'    => __( 'Enter how many days credit lasts (at least 1).', 'relywp-store-credit-wallet' ),
            'leaveConfirm'  => __( 'You have unsaved changes on this step. Leave setup anyway?', 'relywp-store-credit-wallet' ),
            'stepOf'        => __( 'Step %1$s of %2$s', 'relywp-store-credit-wallet' ),
            'labelFallback' => __( 'Store Credit', 'relywp-store-credit-wallet' ),
            'menuFallback'  => __( 'Store Credit', 'relywp-store-credit-wallet' ),
        ),
    ) );
}

add_action( 'admin_enqueue_scripts', 'sscp_setup_wizard_enqueue_assets' );
/* -------------------------------------------------------------------------
 * Render helpers
 * ---------------------------------------------------------------------- */
/**
 * A plain-text amount in the shop's base currency, e.g. "$40.00".
 *
 * @param float $amount Amount.
 * @return string
 */
function sscp_setup_wizard_money(  $amount  ) {
    if ( !function_exists( 'wc_price' ) ) {
        return number_format_i18n( (float) $amount, 2 );
    }
    return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array(
        'currency' => get_option( 'woocommerce_currency' ),
    ) ) ), ENT_QUOTES, 'UTF-8' );
}

/**
 * Markup for a sample amount that the script keeps formatted, e.g. in examples.
 *
 * @param float  $amount Amount.
 * @param string $calc   Optional live calculation (cashback|coverage) instead of a fixed amount.
 * @return string Safe markup.
 */
function sscp_setup_wizard_amount_html(  $amount, $calc = ''  ) {
    return sprintf(
        '<strong class="sscp-wz-amount" data-wz-amount="%1$s"%2$s>%3$s</strong>',
        esc_attr( $amount ),
        ( $calc ? ' data-wz-calc="' . esc_attr( $calc ) . '"' : '' ),
        esc_html( sscp_setup_wizard_money( $amount ) )
    );
}

/**
 * Markup that shows the store credit label and follows the label field live.
 *
 * @return string Safe markup.
 */
function sscp_setup_wizard_label_html() {
    return '<span class="sscp-wz-label-text">' . esc_html( sscp_credit_label() ) . '</span>';
}

/**
 * Print the class and data attributes that tie an element to a condition.
 *
 * Uses the Settings page's condition syntax (see sscp_show_when_met()), so the
 * element renders correctly before the script runs, and the script then keeps it
 * in sync as the wizard's own fields change.
 *
 * @param string $conditions Condition string, or '' for none.
 * @param string $classes    Classes the element always carries.
 */
function sscp_setup_wizard_when_attrs(  $conditions, $classes = ''  ) {
    $conditions = sscp_normalize_conditions( $conditions );
    if ( '' !== $conditions && !sscp_show_when_met( $conditions ) ) {
        $classes = trim( $classes . ' is-hidden' );
    }
    if ( '' !== $classes ) {
        echo ' class="' . esc_attr( $classes ) . '"';
    }
    if ( '' !== $conditions ) {
        echo ' data-wz-when="' . esc_attr( $conditions ) . '"';
    }
}

/**
 * Print an on/off switch for a checkbox setting.
 *
 * @param string $key   Setting key.
 * @param string $label Accessible label.
 */
function sscp_setup_wizard_switch(  $key, $label  ) {
    ?>
	<span class="sscp-wz-switch">
		<input type="checkbox" name="<?php 
    echo esc_attr( $key );
    ?>" id="sscp-wz-<?php 
    echo esc_attr( $key );
    ?>" value="1" <?php 
    checked( sscp_option_enabled( $key ) );
    ?> />
		<span class="sscp-wz-switch-track" aria-hidden="true"></span>
		<span class="screen-reader-text"><?php 
    echo esc_html( $label );
    ?></span>
	</span>
	<?php 
}

/**
 * Open a feature card: an icon, a title, a plain-language description and a
 * switch, with a body that is revealed while the switch is on.
 *
 * @param array $args key|icon|title|desc|tag|when|body.
 */
function sscp_setup_wizard_feature_open(  $args  ) {
    $args = wp_parse_args( $args, array(
        'key'   => '',
        'icon'  => 'gear',
        'title' => '',
        'desc'  => '',
        'tag'   => '',
        'when'  => '',
        'body'  => true,
    ) );
    $classes = 'sscp-wz-feature' . (( $args['key'] && sscp_option_enabled( $args['key'] ) ? ' is-on' : '' ));
    ?>
	<div<?php 
    sscp_setup_wizard_when_attrs( $args['when'], $classes );
    ?> data-wz-feature="<?php 
    echo esc_attr( $args['key'] );
    ?>">
		<label class="sscp-wz-feature-head" for="sscp-wz-<?php 
    echo esc_attr( $args['key'] );
    ?>">
			<span class="sscp-wz-feature-icon"><?php 
    echo sscp_icon_html( $args['icon'] );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
    ?></span>
			<span class="sscp-wz-feature-text">
				<span class="sscp-wz-feature-title">
					<?php 
    echo esc_html( $args['title'] );
    ?>
					<?php 
    if ( $args['tag'] ) {
        ?><span class="sscp-wz-tag"><?php 
        echo esc_html( $args['tag'] );
        ?></span><?php 
    }
    ?>
				</span>
				<span class="sscp-wz-feature-desc"><?php 
    echo wp_kses_post( $args['desc'] );
    ?></span>
			</span>
			<?php 
    sscp_setup_wizard_switch( $args['key'], $args['title'] );
    ?>
		</label>
	<?php 
    if ( $args['body'] ) {
        echo '<div';
        sscp_setup_wizard_when_attrs( 'toggle:' . $args['key'], 'sscp-wz-feature-body' );
        echo '>';
    }
}

/**
 * Close a feature card.
 *
 * @param bool $body Whether the card was opened with a body.
 */
function sscp_setup_wizard_feature_close(  $body = true  ) {
    echo ( $body ? '</div></div>' : '</div>' );
}

/**
 * Print a locked PRO feature card for the free version.
 *
 * @param string $icon  Icon slug.
 * @param string $title Feature name.
 * @param string $desc  What it does.
 */
function sscp_setup_wizard_pro_teaser(  $icon, $title, $desc  ) {
    ?>
	<div class="sscp-wz-feature is-locked">
		<div class="sscp-wz-feature-head">
			<span class="sscp-wz-feature-icon"><?php 
    echo sscp_icon_html( $icon );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
    ?></span>
			<span class="sscp-wz-feature-text">
				<span class="sscp-wz-feature-title"><?php 
    echo esc_html( $title );
    ?> <span class="sscp-wz-tag sscp-wz-tag--pro"><?php 
    esc_html_e( 'PRO', 'relywp-store-credit-wallet' );
    ?></span></span>
				<span class="sscp-wz-feature-desc"><?php 
    echo esc_html( $desc );
    ?></span>
			</span>
			<a class="sscp-wz-unlock" href="<?php 
    echo esc_url( sscp_setup_wizard_upgrade_url() );
    ?>" target="_blank" rel="noopener noreferrer">
				<?php 
    esc_html_e( 'Unlock', 'relywp-store-credit-wallet' );
    ?>
			</a>
		</div>
	</div>
	<?php 
}

/**
 * Print a money input for a setting.
 *
 * @param string $key   Setting key.
 * @param string $label Label.
 * @param string $desc  Optional help text.
 */
function sscp_setup_wizard_money_field(  $key, $label, $desc = ''  ) {
    $symbol = ( function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol( get_option( 'woocommerce_currency' ) ), ENT_QUOTES, 'UTF-8' ) : '' );
    // Show the amount at the store's own precision: a fixed 2 dp would round a
    // 3-decimal currency's amount, and every Continue would save it rounded.
    if ( function_exists( 'wc_get_price_decimals' ) ) {
        $decimals = wc_get_price_decimals();
        $value = wc_format_decimal( sscp_get_option( $key ), $decimals, false );
        $step = ( $decimals > 0 ? '0.' . str_repeat( '0', $decimals - 1 ) . '1' : '1' );
    } else {
        $value = sscp_format_amount_input( sscp_get_option( $key ) );
        $step = '0.01';
    }
    ?>
	<div class="sscp-wz-field">
		<label for="sscp-wz-<?php 
    echo esc_attr( $key );
    ?>"><?php 
    echo esc_html( $label );
    ?></label>
		<span class="sscp-wz-input-affix">
			<?php 
    if ( '' !== $symbol ) {
        ?><span class="sscp-wz-affix" aria-hidden="true"><?php 
        echo esc_html( $symbol );
        ?></span><?php 
    }
    ?>
			<input type="number" name="<?php 
    echo esc_attr( $key );
    ?>" id="sscp-wz-<?php 
    echo esc_attr( $key );
    ?>" value="<?php 
    echo esc_attr( $value );
    ?>" min="0" step="<?php 
    echo esc_attr( $step );
    ?>" inputmode="decimal" />
		</span>
		<?php 
    if ( $desc ) {
        ?><span class="sscp-wz-help"><?php 
        echo esc_html( $desc );
        ?></span><?php 
    }
    ?>
	</div>
	<?php 
}

/**
 * Print a segmented (pill) control for a select setting.
 *
 * @param string $key     Setting key.
 * @param array  $choices Value => label. Defaults to the setting's own choices.
 * @param string $label   Accessible group label.
 */
function sscp_setup_wizard_segmented(  $key, $choices, $label  ) {
    $current = (string) sscp_get_option( $key );
    $choices = ( $choices ? $choices : sscp_get_select_options( $key ) );
    ?>
	<div class="sscp-wz-segmented" role="radiogroup" aria-label="<?php 
    echo esc_attr( $label );
    ?>">
		<?php 
    foreach ( $choices as $value => $text ) {
        ?>
			<label class="sscp-wz-segment">
				<input type="radio" name="<?php 
        echo esc_attr( $key );
        ?>" value="<?php 
        echo esc_attr( $value );
        ?>" <?php 
        checked( $current, (string) $value );
        ?> />
				<span><?php 
        echo esc_html( $text );
        ?></span>
			</label>
		<?php 
    }
    ?>
	</div>
	<?php 
}

/**
 * Print a "plain English" explainer.
 *
 * @param string $text  Explanation (may contain inline markup).
 * @param string $title Optional heading.
 */
function sscp_setup_wizard_tip(  $text, $title = ''  ) {
    ?>
	<div class="sscp-wz-tip">
		<p>
			<?php 
    if ( $title ) {
        ?><strong><?php 
        echo esc_html( $title );
        ?></strong> <?php 
    }
    ?>
			<?php 
    echo wp_kses_post( $text );
    ?>
		</p>
	</div>
	<?php 
}

/**
 * Print the "life of a store credit" strip, highlighting where a step fits.
 *
 * @param string $active in|held|spent|seen.
 */
function sscp_setup_wizard_journey(  $active  ) {
    $stages = array(
        'in'    => __( 'Comes in', 'relywp-store-credit-wallet' ),
        'held'  => __( 'Is kept', 'relywp-store-credit-wallet' ),
        'spent' => __( 'Gets spent', 'relywp-store-credit-wallet' ),
        'seen'  => __( 'Customers see it', 'relywp-store-credit-wallet' ),
    );
    ?>
	<ol class="sscp-wz-journey" aria-label="<?php 
    esc_attr_e( 'Where this step fits in the life of a store credit', 'relywp-store-credit-wallet' );
    ?>">
		<?php 
    foreach ( $stages as $key => $stage ) {
        ?>
			<li class="<?php 
        echo esc_attr( ( $key === $active ? 'is-active' : '' ) );
        ?>"<?php 
        echo ( $key === $active ? ' aria-current="step"' : '' );
        ?>>
				<span class="sscp-wz-journey-text"><?php 
        echo esc_html( $stage );
        ?></span>
			</li>
		<?php 
    }
    ?>
	</ol>
	<?php 
}

/**
 * Print a step heading.
 *
 * @param string $step    Step key.
 * @param string $eyebrow Small label above the title.
 * @param string $title   Title.
 * @param string $lede    Introduction.
 */
function sscp_setup_wizard_head(
    $step,
    $eyebrow,
    $title,
    $lede
) {
    ?>
	<header class="sscp-wz-head">
		<span class="sscp-wz-eyebrow"><?php 
    echo esc_html( $eyebrow );
    ?></span>
		<h1 id="sscp-wz-title-<?php 
    echo esc_attr( $step );
    ?>" tabindex="-1"><?php 
    echo esc_html( $title );
    ?></h1>
		<p class="sscp-wz-lede"><?php 
    echo wp_kses_post( $lede );
    ?></p>
	</header>
	<?php 
}

/**
 * The eyebrow for a settings step, e.g. "Step 2 of 5 · Getting credit".
 *
 * @param string $step  Step key.
 * @param string $topic Topic name.
 * @return string
 */
function sscp_setup_wizard_eyebrow(  $step, $topic  ) {
    $keys = array_keys( sscp_setup_wizard_steps() );
    $index = (int) array_search( $step, $keys, true );
    /* translators: 1: step number, 2: number of steps, 3: step topic. */
    return sprintf(
        __( 'Step %1$d of %2$d · %3$s', 'relywp-store-credit-wallet' ),
        $index,
        count( $keys ) - 2,
        $topic
    );
}

/**
 * Where "Unlock" and the PRO prompts point.
 *
 * @return string
 */
function sscp_setup_wizard_upgrade_url() {
    return 'https://relywp.com/plugins/simple-store-credit-woocommerce/#pricing';
}

/**
 * Print the mock redemption tool used by the checkout previews.
 */
function sscp_setup_wizard_mock_tool() {
    $toggle = __( 'Apply', 'relywp-store-credit-wallet' );
    ?>
	<div class="sscp-wz-mock-tool" data-wz-mock-tool>
		<div class="sscp-wz-mock-tool-head">
			<div class="sscp-wz-mock-tool-title-section">
				<span class="sscp-wz-mock-tool-title">
					<span class="dashicons dashicons-money-alt" aria-hidden="true"></span>
					<span><?php 
    echo esc_html( sscp_get_option( 'redeem_tool_title' ) );
    ?></span>
				</span>
				<span class="sscp-wz-mock-tool-desc"><?php 
    esc_html_e( 'You have store credit available.', 'relywp-store-credit-wallet' );
    ?></span>
			</div>
			<div class="sscp-wz-mock-tool-actions">
				<span class="sscp-wz-mock-pill">
					<?php 
    echo sscp_setup_wizard_amount_html( 35 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?>
					<span class="sscp-wz-mock-pill-label"><?php 
    esc_html_e( 'available', 'relywp-store-credit-wallet' );
    ?></span>
				</span>
				<button type="button" class="sscp-wz-mock-btn" data-wz-mock-toggle aria-expanded="false" data-label-open="<?php 
    echo esc_attr( $toggle );
    ?>" data-label-close="<?php 
    esc_attr_e( 'Close', 'relywp-store-credit-wallet' );
    ?>"><?php 
    echo esc_html( $toggle );
    ?></button>
			</div>
		</div>
		<div class="sscp-wz-mock-tool-dropdown is-hidden" data-wz-mock-dropdown>
			<div class="sscp-wz-mock-tool-tabs">
				<span class="is-active"><?php 
    esc_html_e( 'Your credit', 'relywp-store-credit-wallet' );
    ?></span>
				<span<?php 
    sscp_setup_wizard_when_attrs( 'credit:voucher toggle:allow_voucher_code_entry' );
    ?>><?php 
    esc_html_e( 'Enter code', 'relywp-store-credit-wallet' );
    ?></span>
			</div>
			<div class="sscp-wz-mock-tool-body">
				<div<?php 
    sscp_setup_wizard_when_attrs( 'credit:account', 'sscp-wz-mock-account-col' );
    ?>>
					<div class="sscp-wz-mock-section-head">
						<span class="sscp-wz-mock-section-label"><?php 
    esc_html_e( 'Account credit:', 'relywp-store-credit-wallet' );
    ?></span>
						<span class="sscp-wz-mock-chip"><?php 
    echo sscp_setup_wizard_amount_html( 25 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?></span>
					</div>
					<div<?php 
    sscp_setup_wizard_when_attrs( 'toggle:allow_partial_redemption', 'sscp-wz-mock-partial-wrap' );
    ?>>
						<div class="sscp-wz-mock-slider-row">
							<input type="range" class="sscp-wz-mock-slider" min="0" max="25" step="1" value="20" data-wz-mock-slider aria-label="<?php 
    esc_attr_e( 'Credit amount to apply', 'relywp-store-credit-wallet' );
    ?>" />
							<div class="sscp-wz-mock-slider-input-wrap">
								<span class="sscp-wz-mock-input" data-wz-mock-slider-val><?php 
    echo sscp_setup_wizard_amount_html( 20 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?></span>
							</div>
						</div>
						<div class="sscp-wz-mock-actions">
							<div class="sscp-wz-mock-discount-box">
								<span class="sscp-wz-mock-discount-label"><?php 
    esc_html_e( 'Credit to be applied:', 'relywp-store-credit-wallet' );
    ?></span>
								<span class="sscp-wz-mock-discount-val" data-wz-mock-discount-val><?php 
    echo sscp_setup_wizard_amount_html( 20 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?></span>
							</div>
							<button type="button" class="sscp-wz-mock-apply-btn"><?php 
    esc_html_e( 'Apply', 'relywp-store-credit-wallet' );
    ?></button>
						</div>
					</div>
					<div<?php 
    sscp_setup_wizard_when_attrs( '!toggle:allow_partial_redemption', 'sscp-wz-mock-full-wrap' );
    ?>>
						<div class="sscp-wz-mock-actions">
							<div class="sscp-wz-mock-discount-box">
								<span class="sscp-wz-mock-discount-label"><?php 
    esc_html_e( 'Full balance applied:', 'relywp-store-credit-wallet' );
    ?></span>
								<span class="sscp-wz-mock-discount-val"><?php 
    echo sscp_setup_wizard_amount_html( 25 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?></span>
							</div>
							<button type="button" class="sscp-wz-mock-apply-btn"><?php 
    esc_html_e( 'Apply All', 'relywp-store-credit-wallet' );
    ?></button>
						</div>
					</div>
				</div>

				<div<?php 
    sscp_setup_wizard_when_attrs( 'credit:voucher', 'sscp-wz-mock-voucher-col' );
    ?>>
					<div class="sscp-wz-mock-section-head">
						<span><?php 
    esc_html_e( 'Voucher', 'relywp-store-credit-wallet' );
    ?> <code>CREDIT-7K2P</code></span>
						<span class="sscp-wz-mock-chip"><?php 
    echo sscp_setup_wizard_amount_html( 10 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?></span>
					</div>
					<div class="sscp-wz-mock-actions sscp-wz-mock-voucher-actions">
						<button type="button" class="sscp-wz-mock-apply-btn sscp-wz-mock-apply-btn--secondary"><?php 
    esc_html_e( 'Apply Voucher', 'relywp-store-credit-wallet' );
    ?></button>
					</div>
				</div>
			</div>
		</div>
	</div>
	<?php 
}

/**
 * Print a browser-window frame around a preview.
 *
 * @param string $path  Path shown in the address bar.
 * @param array  $attrs Optional data attributes for the URL element.
 */
function sscp_setup_wizard_browser_open(  $path, $attrs = array()  ) {
    $host = wp_parse_url( home_url(), PHP_URL_HOST );
    $attr_html = '';
    if ( !empty( $attrs ) && is_array( $attrs ) ) {
        foreach ( $attrs as $k => $v ) {
            $attr_html .= ' data-' . esc_attr( $k ) . '="' . esc_attr( $v ) . '"';
        }
    }
    ?>
	<div class="sscp-wz-browser">
		<div class="sscp-wz-browser-bar" aria-hidden="true">
			<i></i><i></i><i></i>
			<span class="sscp-wz-browser-url"<?php 
    echo $attr_html;
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    ?>><?php 
    echo esc_html( $host . $path );
    ?></span>
		</div>
		<div class="sscp-wz-browser-body">
	<?php 
}

/**
 * Close a browser-window frame.
 */
function sscp_setup_wizard_browser_close() {
    echo '</div></div>';
}

/* -------------------------------------------------------------------------
 * Page
 * ---------------------------------------------------------------------- */
/**
 * Render the wizard.
 */
function sscp_setup_wizard_page() {
    if ( !current_user_can( 'manage_woocommerce' ) ) {
        return;
    }
    $steps = sscp_setup_wizard_steps();
    $keys = array_keys( $steps );
    $current = sscp_setup_wizard_current_step();
    $state = sscp_setup_wizard_get_state();
    $furthest = min( (int) $state['furthest'], count( $keys ) - 1 );
    $cur_idx = (int) array_search( $current, $keys, true );
    $exit_url = wp_nonce_url( admin_url( 'admin-post.php?action=sscp_setup_wizard_exit' ), 'sscp_setup_wizard_exit' );
    ?>
	<?php 
    sscp_render_admin_header( esc_html__( 'Setup Wizard', 'relywp-store-credit-wallet' ) );
    ?>

	<div class="sscp-wz" data-step="<?php 
    echo esc_attr( $current );
    ?>">

		<div class="sscp-wz-stepper">
			<nav aria-label="<?php 
    esc_attr_e( 'Setup steps', 'relywp-store-credit-wallet' );
    ?>">
				<ol class="sscp-wz-steps">
					<?php 
    foreach ( $keys as $index => $key ) {
        ?>
						<?php 
        $item_class = 'sscp-wz-steps-item';
        if ( $index < $cur_idx ) {
            $item_class .= ' is-done';
        } elseif ( $index === $cur_idx ) {
            $item_class .= ' is-active';
        }
        ?>
						<li class="<?php 
        echo esc_attr( $item_class );
        ?>" data-step="<?php 
        echo esc_attr( $key );
        ?>">
							<button type="button" class="sscp-wz-steps-btn" data-wz-goto="<?php 
        echo esc_attr( $key );
        ?>" <?php 
        disabled( $index > $furthest );
        echo ( $index === $cur_idx ? ' aria-current="step"' : '' );
        ?>>
								<span class="sscp-wz-steps-dot" aria-hidden="true">
									<span class="sscp-wz-steps-num"><?php 
        echo esc_html( number_format_i18n( $index + 1 ) );
        ?></span>
									<svg class="sscp-wz-steps-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
								</span>
								<span class="sscp-wz-steps-text">
									<strong><?php 
        echo esc_html( $steps[$key]['label'] );
        ?></strong>
									<small><?php 
        echo esc_html( $steps[$key]['hint'] );
        ?></small>
								</span>
							</button>
						</li>
					<?php 
    }
    ?>
				</ol>
			</nav>
			<?php 
    // Narrow screens show the dots only, with the current step named underneath.
    ?>
			<p class="sscp-wz-stepper-current" data-wz-current-label aria-hidden="true"><?php 
    echo esc_html( $steps[$current]['label'] );
    ?></p>
		</div>

		<div class="sscp-wz-content">
			<form id="sscp-wz-form" class="sscp-wz-form" novalidate>
				<?php 
    foreach ( $keys as $key ) {
        $function = 'sscp_setup_wizard_step_' . $key;
        $wide = in_array( $key, array('spend', 'experience', 'ready'), true );
        ?>
					<section class="sscp-wz-step<?php 
        echo esc_attr( ( $wide ? ' sscp-wz-step--wide' : '' ) );
        echo esc_attr( ( $key === $current ? '' : ' is-hidden' ) );
        ?>"
						data-step="<?php 
        echo esc_attr( $key );
        ?>"
						aria-labelledby="sscp-wz-title-<?php 
        echo esc_attr( $key );
        ?>">
						<div class="sscp-wz-step-inner">
							<?php 
        call_user_func( $function, $state );
        ?>
						</div>
					</section>
					<?php 
    }
    ?>
			</form>
		</div>

		<footer class="sscp-wz-footer<?php 
    echo esc_attr( ( 'ready' === $current ? ' is-hidden' : '' ) );
    ?>">
			<div class="sscp-wz-footer-start">
				<button type="button" class="sscp-wz-btn sscp-wz-btn--ghost sscp-wz-back<?php 
    echo esc_attr( ( 'welcome' === $current ? ' is-hidden' : '' ) );
    ?>">
					<span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
					<?php 
    esc_html_e( 'Back', 'relywp-store-credit-wallet' );
    ?>
				</button>
				<a class="sscp-wz-skip sscp-wz-exit<?php 
    echo esc_attr( ( 'welcome' === $current ? '' : ' is-hidden' ) );
    ?>" href="<?php 
    echo esc_url( $exit_url );
    ?>"><?php 
    esc_html_e( 'Skip setup, I’ll configure it myself', 'relywp-store-credit-wallet' );
    ?></a>
				<a class="sscp-wz-quit sscp-wz-exit<?php 
    echo esc_attr( ( 'welcome' === $current ? ' is-hidden' : '' ) );
    ?>" href="<?php 
    echo esc_url( $exit_url );
    ?>">
					<?php 
    esc_html_e( 'Exit setup', 'relywp-store-credit-wallet' );
    ?>
				</a>
			</div>
			<div class="sscp-wz-footer-status" role="status" aria-live="polite"></div>
			<div class="sscp-wz-footer-end">
				<span class="sscp-wz-counter"></span>
				<button type="button" class="sscp-wz-btn sscp-wz-btn--primary sscp-wz-next">
					<span class="sscp-wz-next-label"><?php 
    esc_html_e( 'Continue', 'relywp-store-credit-wallet' );
    ?></span>
					<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
				</button>
			</div>
		</footer>
	</div>
	<?php 
}

/* -------------------------------------------------------------------------
 * Steps
 * ---------------------------------------------------------------------- */
/**
 * Step: welcome.
 *
 * @param array $state Wizard state.
 */
function sscp_setup_wizard_step_welcome(  $state  ) {
    ?>
	<div class="sscp-wz-step-meta" data-next-label="<?php 
    esc_attr_e( 'Let’s get started', 'relywp-store-credit-wallet' );
    ?>"></div>

	<div class="sscp-wz-hero">
		<span class="sscp-wz-hero-badge"><?php 
    echo sscp_icon_html( 'money-bag' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
    ?></span>
		<?php 
    sscp_setup_wizard_head(
        'welcome',
        __( 'Welcome', 'relywp-store-credit-wallet' ),
        __( 'Let’s launch your store credit program', 'relywp-store-credit-wallet' ),
        __( 'Store credit is money your customers keep with your store and spend on a future order. Over the next few minutes you’ll decide how it works, and by the end it will be live at your checkout.', 'relywp-store-credit-wallet' )
    );
    ?>
		<ul class="sscp-wz-hero-meta">
			<li><?php 
    esc_html_e( 'About 3 minutes', 'relywp-store-credit-wallet' );
    ?></li>
			<li><?php 
    esc_html_e( 'Saved as you go', 'relywp-store-credit-wallet' );
    ?></li>
			<li><?php 
    esc_html_e( 'Change anything later', 'relywp-store-credit-wallet' );
    ?></li>
		</ul>
	</div>

	<?php 
    if ( 'completed' === $state['status'] ) {
        ?>
		<?php 
        sscp_setup_wizard_tip( __( 'Every step is filled in with your current settings, so you can simply review them and tweak anything you like.', 'relywp-store-credit-wallet' ), __( 'Welcome back.', 'relywp-store-credit-wallet' ) );
        ?>
	<?php 
    }
    ?>

	<h2 class="sscp-wz-subhead"><?php 
    esc_html_e( 'The life of a store credit', 'relywp-store-credit-wallet' );
    ?></h2>
	<div class="sscp-wz-lifecycle">
		<div class="sscp-wz-lifecycle-stage">
			<span class="sscp-wz-lifecycle-num">1</span>
			<span class="sscp-wz-lifecycle-icon"><?php 
    echo sscp_icon_html( 'undo' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
    ?></span>
			<h3><?php 
    esc_html_e( 'Credit comes in', 'relywp-store-credit-wallet' );
    ?></h3>
			<p><?php 
    esc_html_e( 'From a refund, a top-up, a gift card, cashback, or straight from you.', 'relywp-store-credit-wallet' );
    ?></p>
		</div>
		<span class="sscp-wz-lifecycle-arrow" aria-hidden="true"></span>
		<div class="sscp-wz-lifecycle-stage">
			<span class="sscp-wz-lifecycle-num">2</span>
			<span class="sscp-wz-lifecycle-icon"><?php 
    echo sscp_icon_html( 'money-bag' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
    ?></span>
			<h3><?php 
    esc_html_e( 'The customer keeps it', 'relywp-store-credit-wallet' );
    ?></h3>
			<p><?php 
    esc_html_e( 'In an account balance, as voucher codes, or both. They can see it any time in My Account.', 'relywp-store-credit-wallet' );
    ?></p>
		</div>
		<span class="sscp-wz-lifecycle-arrow" aria-hidden="true"></span>
		<div class="sscp-wz-lifecycle-stage">
			<span class="sscp-wz-lifecycle-num">3</span>
			<span class="sscp-wz-lifecycle-icon"><?php 
    echo sscp_icon_html( 'cart' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
    ?></span>
			<h3><?php 
    esc_html_e( 'They spend it with you', 'relywp-store-credit-wallet' );
    ?></h3>
			<p><?php 
    esc_html_e( 'Applied to an order at the cart or checkout in a click, which brings them back to your store.', 'relywp-store-credit-wallet' );
    ?></p>
		</div>
	</div>
	<p class="sscp-wz-note"><?php 
    esc_html_e( 'Each of the next steps covers one part of that journey. Sensible defaults are already selected, so if you are unsure about anything, just continue.', 'relywp-store-credit-wallet' );
    ?></p>

	<?php 
    $sources = ( function_exists( 'sscp_migration_get_active_plugins' ) ? sscp_migration_get_active_plugins() : array() );
    if ( $sources ) {
        $names = wp_list_pluck( $sources, 'label' );
        sscp_setup_wizard_tip( sprintf( 
            /* translators: %s: names of other store credit / gift card plugins found on the site. */
            esc_html__( 'We spotted %s on your site. Once setup is done, the Migration tool can bring your existing balances and codes across, so no customer loses their credit.', 'relywp-store-credit-wallet' ),
            '<strong>' . esc_html( wp_sprintf( '%l', $names ) ) . '</strong>'
         ), __( 'Switching plugins?', 'relywp-store-credit-wallet' ) );
    }
}

/**
 * Step: credit types.
 */
function sscp_setup_wizard_step_credit() {
    $account = sscp_account_credit_enabled();
    $voucher = sscp_voucher_credit_enabled();
    sscp_setup_wizard_journey( 'held' );
    sscp_setup_wizard_head(
        'credit',
        sscp_setup_wizard_eyebrow( 'credit', __( 'Keeping credit', 'relywp-store-credit-wallet' ) ),
        __( 'Where should customers keep their credit?', 'relywp-store-credit-wallet' ),
        __( 'There are two ways to hold store credit. Most stores use an account balance, while vouchers shine when credit needs to be shared or gifted. Pick one, or both.', 'relywp-store-credit-wallet' )
    );
    ?>
	<div class="sscp-wz-choices" data-wz-credit-types>
		<label class="sscp-wz-choice">
			<input type="checkbox" name="enable_account_credit" id="sscp-wz-enable_account_credit" value="1" <?php 
    checked( $account );
    ?> />
			<span class="sscp-wz-choice-card">
				<span class="sscp-wz-choice-check" aria-hidden="true"></span>
				<span class="sscp-wz-choice-icon"><?php 
    echo sscp_icon_html( 'money-bag' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
    ?></span>
				<span class="sscp-wz-choice-title"><?php 
    esc_html_e( 'Account balance', 'relywp-store-credit-wallet' );
    ?> <span class="sscp-wz-tag"><?php 
    esc_html_e( 'Most popular', 'relywp-store-credit-wallet' );
    ?></span></span>
				<span class="sscp-wz-choice-desc"><?php 
    esc_html_e( 'A running balance on each customer’s account, like a wallet. It’s there whenever they are logged in, and they apply it at checkout in one click.', 'relywp-store-credit-wallet' );
    ?></span>
				<span class="sscp-wz-demo-wallet" aria-hidden="true">
					<span class="sscp-wz-demo-wallet-label"><?php 
    echo sscp_setup_wizard_label_html();
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_label_html().
    ?></span>
					<span class="sscp-wz-demo-wallet-amount"><?php 
    echo esc_html( sscp_setup_wizard_money( 25 ) );
    ?></span>
				</span>
				<span class="sscp-wz-choice-good"><?php 
    esc_html_e( 'Great for refunds, loyalty rewards and prepaid wallets.', 'relywp-store-credit-wallet' );
    ?></span>
			</span>
		</label>

		<label class="sscp-wz-choice">
			<input type="checkbox" name="enable_voucher_credit" id="sscp-wz-enable_voucher_credit" value="1" <?php 
    checked( $voucher );
    ?> />
			<span class="sscp-wz-choice-card">
				<span class="sscp-wz-choice-check" aria-hidden="true"></span>
				<span class="sscp-wz-choice-icon"><?php 
    echo sscp_icon_html( 'ticket' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
    ?></span>
				<span class="sscp-wz-choice-title"><?php 
    esc_html_e( 'Credit vouchers', 'relywp-store-credit-wallet' );
    ?></span>
				<span class="sscp-wz-choice-desc"><?php 
    esc_html_e( 'Codes that carry a balance, like a gift card. They can be shared, printed or gifted, and spent bit by bit, with the rest kept for next time.', 'relywp-store-credit-wallet' );
    ?></span>
				<span class="sscp-wz-demo-ticket" aria-hidden="true">
					<code><?php 
    echo esc_html( strtoupper( sscp_get_option( 'voucher_code_prefix' ) ) );
    ?>-7K2P9</code>
					<span>
						<?php 
    /* translators: %s: remaining voucher amount. */
    echo esc_html( sprintf( __( '%s left', 'relywp-store-credit-wallet' ), sscp_setup_wizard_money( 25 ) ) );
    ?>
					</span>
				</span>
				<span class="sscp-wz-choice-good"><?php 
    esc_html_e( 'Great for gift cards, giveaways and credit you hand out in person.', 'relywp-store-credit-wallet' );
    ?></span>
			</span>
		</label>
	</div>
	<p class="sscp-wz-inline-error is-hidden" data-wz-error="types" role="alert"></p>

	<div<?php 
    sscp_setup_wizard_when_attrs( 'credit:both', 'sscp-wz-panel' );
    ?>>
		<h2 class="sscp-wz-panel-title"><?php 
    esc_html_e( 'Using both? Choose where new credit goes by default', 'relywp-store-credit-wallet' );
    ?></h2>
		<p class="sscp-wz-panel-desc"><?php 
    esc_html_e( 'When credit is added automatically (a top-up, cashback and so on) it lands here unless that feature says otherwise. Customers can still hold both kinds.', 'relywp-store-credit-wallet' );
    ?></p>
		<?php 
    sscp_setup_wizard_segmented( 'credit_delivery_method', array(
        'account' => __( 'Account balance', 'relywp-store-credit-wallet' ),
        'voucher' => __( 'A new voucher', 'relywp-store-credit-wallet' ),
    ), __( 'Default credit type', 'relywp-store-credit-wallet' ) );
    ?>
	</div>

	<div class="sscp-wz-panel">
		<h2 class="sscp-wz-panel-title"><label for="sscp-wz-credit_label"><?php 
    esc_html_e( 'What would you like to call it?', 'relywp-store-credit-wallet' );
    ?></label></h2>
		<p class="sscp-wz-panel-desc"><?php 
    esc_html_e( 'This name is shown to customers everywhere: at checkout, in emails and in their account.', 'relywp-store-credit-wallet' );
    ?></p>
		<div class="sscp-wz-label-row">
			<input type="text" class="sscp-wz-text" name="credit_label" id="sscp-wz-credit_label" value="<?php 
    echo esc_attr( sscp_get_option( 'credit_label' ) );
    ?>" maxlength="40" placeholder="<?php 
    esc_attr_e( 'Store Credit', 'relywp-store-credit-wallet' );
    ?>" />
			<div class="sscp-wz-chips" aria-label="<?php 
    esc_attr_e( 'Suggestions', 'relywp-store-credit-wallet' );
    ?>">
				<?php 
    $suggestions = array(
        __( 'Store Credit', 'relywp-store-credit-wallet' ),
        __( 'Wallet', 'relywp-store-credit-wallet' ),
        __( 'Gift Balance', 'relywp-store-credit-wallet' ),
        __( 'Reward Credit', 'relywp-store-credit-wallet' )
    );
    foreach ( $suggestions as $suggestion ) {
        ?>
					<button type="button" class="sscp-wz-chip" data-wz-label="<?php 
        echo esc_attr( $suggestion );
        ?>"><?php 
        echo esc_html( $suggestion );
        ?></button>
				<?php 
    }
    ?>
			</div>
		</div>
		<div class="sscp-wz-label-preview" aria-hidden="true">
			<span class="sscp-wz-label-preview-item">
				<small><?php 
    esc_html_e( 'In My Account', 'relywp-store-credit-wallet' );
    ?></small>
				<?php 
    /* translators: %s: the store credit label, e.g. "Store Credit". */
    echo wp_kses_post( sprintf( esc_html__( 'Your %s', 'relywp-store-credit-wallet' ), sscp_setup_wizard_label_html() ) );
    ?>
			</span>
			<span class="sscp-wz-label-preview-item">
				<small><?php 
    esc_html_e( 'On the order screen', 'relywp-store-credit-wallet' );
    ?></small>
				<?php 
    /* translators: 1: an amount, 2: the store credit label. */
    echo wp_kses_post( sprintf( esc_html__( 'Refund %1$s as %2$s', 'relywp-store-credit-wallet' ), esc_html( sscp_setup_wizard_money( 40 ) ), sscp_setup_wizard_label_html() ) );
    ?>
			</span>
		</div>
	</div>

	<?php 
    sscp_setup_wizard_tip( __( 'You can change this whenever you like. Switching a credit type off later never deletes credit your customers already have.', 'relywp-store-credit-wallet' ), __( 'Not sure?', 'relywp-store-credit-wallet' ) );
}

/**
 * Step: getting credit.
 *
 * @param array $state Wizard state.
 */
function sscp_setup_wizard_step_earn(  $state  ) {
    $is_pro = false;
    sscp_setup_wizard_journey( 'in' );
    sscp_setup_wizard_head(
        'earn',
        sscp_setup_wizard_eyebrow( 'earn', __( 'Getting credit', 'relywp-store-credit-wallet' ) ),
        __( 'How will customers get credit?', 'relywp-store-credit-wallet' ),
        __( 'Credit has to come from somewhere. Switch on the ways that suit your store. You can add more at any time.', 'relywp-store-credit-wallet' )
    );
    ?>
	<div class="sscp-wz-features">

		<?php 
    sscp_setup_wizard_feature_open( array(
        'key'   => 'enable_refund_to_credit',
        'icon'  => 'undo',
        'title' => __( 'Refunds as store credit', 'relywp-store-credit-wallet' ),
        'tag'   => __( 'Recommended', 'relywp-store-credit-wallet' ),
        'desc'  => sprintf( esc_html__( 'Adds a “Refund as %s” button to the order screen, so a return becomes credit to spend with you instead of money back to a card.', 'relywp-store-credit-wallet' ), sscp_setup_wizard_label_html() ),
    ) );
    ?>
			<p class="sscp-wz-example">
				<span class="sscp-wz-example-tag"><?php 
    esc_html_e( 'Example', 'relywp-store-credit-wallet' );
    ?></span>
				<?php 
    echo wp_kses_post( sprintf(
        /* translators: 1: an amount, 2: the same amount, 3: the store credit label. */
        esc_html__( 'A customer returns a %1$s jacket. You click “Refund %2$s as %3$s” and it is in their account straight away, ready for their next order.', 'relywp-store-credit-wallet' ),
        sscp_setup_wizard_amount_html( 40 ),
        sscp_setup_wizard_amount_html( 40 ),
        sscp_setup_wizard_label_html()
    ) );
    ?>
			</p>
			<div<?php 
    sscp_setup_wizard_when_attrs( 'credit:both', 'sscp-wz-field' );
    ?>>
				<span class="sscp-wz-field-label"><?php 
    esc_html_e( 'Refunded credit goes to', 'relywp-store-credit-wallet' );
    ?></span>
				<?php 
    sscp_setup_wizard_segmented( 'refund_credit_delivery', array(
        'account' => __( 'Account balance', 'relywp-store-credit-wallet' ),
        'voucher' => __( 'A new voucher', 'relywp-store-credit-wallet' ),
    ), __( 'Refunded credit goes to', 'relywp-store-credit-wallet' ) );
    ?>
			</div>
		<?php 
    sscp_setup_wizard_feature_close();
    ?>

		<?php 
    sscp_setup_wizard_feature_open( array(
        'key'   => 'enable_credit_topup',
        'icon'  => 'card',
        'title' => __( 'Customers can top up', 'relywp-store-credit-wallet' ),
        'desc'  => esc_html__( 'Customers buy credit for themselves and load it into their account. Great for prepaid wallets, regulars and business buyers.', 'relywp-store-credit-wallet' ),
    ) );
    ?>
			<div class="sscp-wz-field-row">
				<?php 
    sscp_setup_wizard_money_field( 'topup_min_amount', __( 'Smallest top-up', 'relywp-store-credit-wallet' ) );
    ?>
				<?php 
    sscp_setup_wizard_money_field( 'topup_max_amount', __( 'Largest top-up', 'relywp-store-credit-wallet' ), __( '0 means no limit.', 'relywp-store-credit-wallet' ) );
    ?>
			</div>
			<p class="sscp-wz-inline-error is-hidden" data-wz-error="topup" role="alert"></p>
			<?php 
    $page_id = sscp_setup_wizard_topup_page_id( $state );
    $page = ( $page_id ? get_post( $page_id ) : null );
    ?>
			<?php 
    if ( $page && 'publish' !== $page->post_status ) {
        ?>
				<p class="sscp-wz-help sscp-wz-page-made">
					<?php 
        esc_html_e( 'You already have a top-up page, but customers cannot see it until it is published:', 'relywp-store-credit-wallet' );
        ?>
					<a href="<?php 
        echo esc_url( (string) get_edit_post_link( $page->ID ) );
        ?>" target="_blank" rel="noopener noreferrer"><?php 
        echo esc_html( ( get_the_title( $page ) ? get_the_title( $page ) : __( '(no title)', 'relywp-store-credit-wallet' ) ) );
        ?></a>
				</p>
			<?php 
    } elseif ( $page ) {
        ?>
				<p class="sscp-wz-help sscp-wz-page-made">
					<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
					<?php 
        esc_html_e( 'Your top-up page is ready:', 'relywp-store-credit-wallet' );
        ?>
					<a href="<?php 
        echo esc_url( get_permalink( $page ) );
        ?>" target="_blank" rel="noopener noreferrer"><?php 
        echo esc_html( get_the_title( $page ) );
        ?></a>
				</p>
			<?php 
    } else {
        ?>
				<label class="sscp-wz-check">
					<input type="checkbox" name="sscp_wz_topup_page" value="1" checked="checked" />
					<span>
						<?php 
        /* translators: %s: the [sscp_credit_topup] shortcode. */
        echo wp_kses_post( sprintf( esc_html__( 'Create a “Buy Store Credit” page with the top-up form (%s) for me', 'relywp-store-credit-wallet' ), '<code>[sscp_credit_topup]</code>' ) );
        ?>
					</span>
				</label>
				<p class="sscp-wz-help sscp-wz-page-made is-hidden" data-wz-topup-page></p>
			<?php 
    }
    ?>
			<p class="sscp-wz-help"><?php 
    esc_html_e( 'The top-up form also appears on each customer’s Store Credit page in My Account.', 'relywp-store-credit-wallet' );
    ?></p>
		<?php 
    sscp_setup_wizard_feature_close();
    ?>

		<?php 
    sscp_setup_wizard_feature_open( array(
        'key'   => 'enable_giftcard_products',
        'icon'  => 'gift',
        'title' => __( 'Sell gift cards', 'relywp-store-credit-wallet' ),
        'desc'  => esc_html__( 'Sell store credit as ordinary products in your catalog. Shoppers choose an amount, and can send it to someone else as a gift.', 'relywp-store-credit-wallet' ),
    ) );
    ?>
			<?php 
    if ( current_user_can( 'edit_products' ) ) {
        ?>
				<div class="sscp-wz-giftcard" data-wz-giftcard>
					<p class="sscp-wz-field-label"><?php 
        esc_html_e( 'Create your first gift card product now (optional)', 'relywp-store-credit-wallet' );
        ?></p>
					<div class="sscp-wz-field-row">
						<div class="sscp-wz-field">
							<label for="sscp-wz-gc-name"><?php 
        esc_html_e( 'Product name', 'relywp-store-credit-wallet' );
        ?></label>
							<input type="text" class="sscp-wz-text" id="sscp-wz-gc-name" value="<?php 
        esc_attr_e( 'Gift Card', 'relywp-store-credit-wallet' );
        ?>" data-wz-local />
						</div>
						<div class="sscp-wz-field">
							<span class="sscp-wz-field-label"><?php 
        esc_html_e( 'Amounts', 'relywp-store-credit-wallet' );
        ?></span>
							<div class="sscp-wz-segmented" role="radiogroup" aria-label="<?php 
        esc_attr_e( 'Amounts', 'relywp-store-credit-wallet' );
        ?>">
								<label class="sscp-wz-segment"><input type="radio" name="sscp_wz_gc_mode" value="preset" checked="checked" data-wz-local /><span><?php 
        esc_html_e( 'Set amounts', 'relywp-store-credit-wallet' );
        ?></span></label>
								<label class="sscp-wz-segment"><input type="radio" name="sscp_wz_gc_mode" value="custom" data-wz-local /><span><?php 
        esc_html_e( 'Customer chooses', 'relywp-store-credit-wallet' );
        ?></span></label>
							</div>
						</div>
					</div>
					<div class="sscp-wz-field" data-wz-gc-presets>
						<label for="sscp-wz-gc-presets"><?php 
        esc_html_e( 'Amounts to offer', 'relywp-store-credit-wallet' );
        ?></label>
						<input type="text" class="sscp-wz-text" id="sscp-wz-gc-presets" value="25, 50, 100" data-wz-local />
						<span class="sscp-wz-help"><?php 
        esc_html_e( 'Separate amounts with commas. The customer pays the amount they pick.', 'relywp-store-credit-wallet' );
        ?></span>
					</div>
					<div class="sscp-wz-inline-actions">
						<button type="button" class="sscp-wz-btn sscp-wz-btn--soft" data-wz-gc-create>
							<?php 
        esc_html_e( 'Create gift card product', 'relywp-store-credit-wallet' );
        ?>
						</button>
						<span class="sscp-wz-inline-status" data-wz-gc-status role="status" aria-live="polite"></span>
					</div>
					<p class="sscp-wz-help"><?php 
        esc_html_e( 'It’s saved as a draft with a gift card image showing the amount, so you can add a description and publish it when you’re ready.', 'relywp-store-credit-wallet' );
        ?></p>
				</div>
			<?php 
    } else {
        ?>
				<p class="sscp-wz-help"><?php 
        esc_html_e( 'Add a product and set its type to “Store credit / gift card” to start selling credit.', 'relywp-store-credit-wallet' );
        ?></p>
			<?php 
    }
    ?>
		<?php 
    sscp_setup_wizard_feature_close();
    ?>

		<?php 
    if ( $is_pro ) {
        ?>
			<?php 
        sscp_setup_wizard_feature_open( array(
            'key'   => 'enable_earn_purchase',
            'icon'  => 'trophy',
            'title' => __( 'Cashback on every order', 'relywp-store-credit-wallet' ),
            'desc'  => esc_html__( 'Automatically give back a percentage of each order as store credit: the loyalty loop that keeps customers coming back.', 'relywp-store-credit-wallet' ),
        ) );
        ?>
				<div class="sscp-wz-field sscp-wz-field--inline">
					<label for="sscp-wz-earn_purchase_rate"><?php 
        esc_html_e( 'Cashback rate', 'relywp-store-credit-wallet' );
        ?></label>
					<span class="sscp-wz-input-affix sscp-wz-input-affix--end">
						<input type="number" name="earn_purchase_rate" id="sscp-wz-earn_purchase_rate" value="<?php 
        echo esc_attr( (float) sscp_get_option( 'earn_purchase_rate' ) );
        ?>" min="0" max="100" step="0.1" inputmode="decimal" />
						<span class="sscp-wz-affix" aria-hidden="true">%</span>
					</span>
				</div>
				<p class="sscp-wz-inline-error is-hidden" data-wz-error="cashback" role="alert"></p>
				<p class="sscp-wz-example">
					<span class="sscp-wz-example-tag"><?php 
        esc_html_e( 'Example', 'relywp-store-credit-wallet' );
        ?></span>
					<?php 
        echo wp_kses_post( sprintf( 
            /* translators: 1: an order total, 2: the cashback earned on it. */
            esc_html__( 'A %1$s order earns %2$s back, added once the order is completed (and taken back if it’s refunded).', 'relywp-store-credit-wallet' ),
            sscp_setup_wizard_amount_html( 100 ),
            sscp_setup_wizard_amount_html( (float) sscp_get_option( 'earn_purchase_rate' ), 'cashback' )
         ) );
        ?>
				</p>
			<?php 
        sscp_setup_wizard_feature_close();
        ?>
		<?php 
    } else {
        ?>
			<?php 
        sscp_setup_wizard_pro_teaser( 'trophy', __( 'Cashback on every order', 'relywp-store-credit-wallet' ), __( 'Automatically give back a percentage of each order as store credit, with conditional rules by product, category or customer role.', 'relywp-store-credit-wallet' ) );
        ?>
		<?php 
    }
    ?>

		<div class="sscp-wz-feature is-static">
			<div class="sscp-wz-feature-head">
				<span class="sscp-wz-feature-icon"><?php 
    echo sscp_icon_html( 'gear' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
    ?></span>
				<span class="sscp-wz-feature-text">
					<span class="sscp-wz-feature-title"><?php 
    esc_html_e( 'Credit from you', 'relywp-store-credit-wallet' );
    ?> <span class="sscp-wz-tag sscp-wz-tag--muted"><?php 
    esc_html_e( 'Always on', 'relywp-store-credit-wallet' );
    ?></span></span>
					<span class="sscp-wz-feature-desc"><?php 
    esc_html_e( 'Add or remove credit for any customer by hand from Store Credit → Customers: a goodwill gesture, a competition prize or a correction.', 'relywp-store-credit-wallet' );
    ?></span>
				</span>
			</div>
		</div>
	</div>
	<?php 
}

/**
 * Step: spending credit.
 */
function sscp_setup_wizard_step_spend() {
    sscp_setup_wizard_journey( 'spent' );
    sscp_setup_wizard_head(
        'spend',
        sscp_setup_wizard_eyebrow( 'spend', __( 'Spending credit', 'relywp-store-credit-wallet' ) ),
        __( 'How will customers spend it?', 'relywp-store-credit-wallet' ),
        __( 'Credit only builds loyalty when it’s effortless to use. These options only appear for customers who actually have credit, so everyone else sees your normal checkout.', 'relywp-store-credit-wallet' )
    );
    ?>
	<div class="sscp-wz-split">
		<div class="sscp-wz-split-main">
			<div class="sscp-wz-features">

				<div class="sscp-wz-feature is-group">
					<div class="sscp-wz-feature-head">
						<span class="sscp-wz-feature-icon"><?php 
    echo sscp_icon_html( 'cart' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
    ?></span>
						<span class="sscp-wz-feature-text">
							<span class="sscp-wz-feature-title"><?php 
    esc_html_e( 'The redemption tool', 'relywp-store-credit-wallet' );
    ?> <span class="sscp-wz-tag"><?php 
    esc_html_e( 'Recommended', 'relywp-store-credit-wallet' );
    ?></span></span>
							<span class="sscp-wz-feature-desc"><?php 
    esc_html_e( 'A neat panel showing the customer’s credit, where they apply their balance or pick a voucher without leaving the page.', 'relywp-store-credit-wallet' );
    ?></span>
						</span>
					</div>
					<div class="sscp-wz-feature-body">
						<label class="sscp-wz-toggle-row" for="sscp-wz-show_redeem_on_cart">
							<span><?php 
    esc_html_e( 'Show it on the cart page', 'relywp-store-credit-wallet' );
    ?></span>
							<?php 
    sscp_setup_wizard_switch( 'show_redeem_on_cart', __( 'Show it on the cart page', 'relywp-store-credit-wallet' ) );
    ?>
						</label>
						<label class="sscp-wz-toggle-row" for="sscp-wz-show_redeem_on_checkout">
							<span><?php 
    esc_html_e( 'Show it on the checkout page', 'relywp-store-credit-wallet' );
    ?></span>
							<?php 
    sscp_setup_wizard_switch( 'show_redeem_on_checkout', __( 'Show it on the checkout page', 'relywp-store-credit-wallet' ) );
    ?>
						</label>
						<label<?php 
    sscp_setup_wizard_when_attrs( 'credit:account toggle:show_redeem_on_cart|toggle:show_redeem_on_checkout', 'sscp-wz-toggle-row' );
    ?> for="sscp-wz-allow_partial_redemption">
							<span>
								<?php 
    esc_html_e( 'Let customers choose how much to use', 'relywp-store-credit-wallet' );
    ?>
								<small><?php 
    esc_html_e( 'Otherwise as much as possible is applied in one go.', 'relywp-store-credit-wallet' );
    ?></small>
							</span>
							<?php 
    sscp_setup_wizard_switch( 'allow_partial_redemption', __( 'Let customers choose how much to use', 'relywp-store-credit-wallet' ) );
    ?>
						</label>
					</div>
				</div>

				<?php 
    sscp_setup_wizard_feature_open( array(
        'key'   => 'show_compact_widget',
        'icon'  => 'bolt',
        'title' => __( 'A quick-apply row in the totals', 'relywp-store-credit-wallet' ),
        'desc'  => esc_html__( 'Adds a line to the cart and checkout totals showing the balance, with a small link that opens a slider to apply it — no need to open the full panel above.', 'relywp-store-credit-wallet' ),
        'when'  => 'credit:account',
        'body'  => false,
    ) );
    sscp_setup_wizard_feature_close( false );
    sscp_setup_wizard_feature_open( array(
        'key'   => 'enable_credit_gateway',
        'icon'  => 'money-out',
        'title' => __( 'Store credit as a payment method', 'relywp-store-credit-wallet' ),
        'desc'  => sprintf( esc_html__( 'Adds “%s” to the payment options whenever the balance covers the whole order, so customers can check out without a card.', 'relywp-store-credit-wallet' ), esc_html( sscp_get_option( 'credit_gateway_title' ) ) ),
        'when'  => 'credit:account',
        'body'  => false,
    ) );
    sscp_setup_wizard_feature_close( false );
    sscp_setup_wizard_feature_open( array(
        'key'   => 'allow_voucher_code_entry',
        'icon'  => 'ticket',
        'title' => __( 'Claim a voucher by its code', 'relywp-store-credit-wallet' ),
        'desc'  => esc_html__( 'Customers type in a code they were given (in an email, on a printed card, in a giveaway) to add it to their account and use it.', 'relywp-store-credit-wallet' ),
        'when'  => 'credit:voucher',
        'body'  => false,
    ) );
    sscp_setup_wizard_feature_close( false );
    sscp_setup_wizard_feature_open( array(
        'key'   => 'voucher_combine_account',
        'icon'  => 'convert',
        'title' => __( 'Use a balance and a voucher together', 'relywp-store-credit-wallet' ),
        'desc'  => esc_html__( 'Lets customers stack their account balance and a voucher on the same order.', 'relywp-store-credit-wallet' ),
        'when'  => 'credit:both',
        'body'  => false,
    ) );
    sscp_setup_wizard_feature_close( false );
    ?>

				<div class="sscp-wz-feature is-group">
					<div class="sscp-wz-feature-head">
						<span class="sscp-wz-feature-icon"><?php 
    echo sscp_icon_html( 'lock' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
    ?></span>
						<span class="sscp-wz-feature-text">
							<span class="sscp-wz-feature-title"><?php 
    esc_html_e( 'Spending limits', 'relywp-store-credit-wallet' );
    ?></span>
							<span class="sscp-wz-feature-desc"><?php 
    esc_html_e( 'Optional guard rails. Most stores let credit pay for the whole order.', 'relywp-store-credit-wallet' );
    ?></span>
						</span>
					</div>
					<div class="sscp-wz-feature-body">
						<?php 
    $coverage = (float) sscp_get_option( 'max_redemption_percent' );
    ?>
						<div class="sscp-wz-field">
							<label for="sscp-wz-max_redemption_percent"><?php 
    esc_html_e( 'Credit can pay for up to', 'relywp-store-credit-wallet' );
    ?></label>
							<div class="sscp-wz-range">
								<input type="range" min="1" max="100" step="1" value="<?php 
    echo esc_attr( max( 1, min( 100, round( $coverage ) ) ) );
    ?>" data-wz-range-for="max_redemption_percent" aria-label="<?php 
    esc_attr_e( 'Maximum share of an order that credit can pay for', 'relywp-store-credit-wallet' );
    ?>" />
								<span class="sscp-wz-input-affix sscp-wz-input-affix--end">
									<input type="number" name="max_redemption_percent" id="sscp-wz-max_redemption_percent" value="<?php 
    echo esc_attr( $coverage );
    ?>" min="1" max="100" step="0.01" inputmode="decimal" />
									<span class="sscp-wz-affix" aria-hidden="true"><?php 
    esc_html_e( '% of an order', 'relywp-store-credit-wallet' );
    ?></span>
								</span>
							</div>
							<p class="sscp-wz-example sscp-wz-example--flat">
								<span data-wz-coverage="all"<?php 
    echo ( $coverage >= 100 ? '' : ' class="is-hidden"' );
    ?>>
									<?php 
    /* translators: %s: an order total. */
    echo wp_kses_post( sprintf( esc_html__( 'On an %s order, customers can pay for the whole thing with credit.', 'relywp-store-credit-wallet' ), sscp_setup_wizard_amount_html( 80 ) ) );
    ?>
								</span>
								<span data-wz-coverage="part"<?php 
    echo ( $coverage >= 100 ? ' class="is-hidden"' : '' );
    ?>>
									<?php 
    echo wp_kses_post( sprintf( 
        /* translators: 1: an order total, 2: the most credit that can be used on it. */
        esc_html__( 'On an %1$s order, customers can use up to %2$s of credit and pay the rest another way.', 'relywp-store-credit-wallet' ),
        sscp_setup_wizard_amount_html( 80 ),
        sscp_setup_wizard_amount_html( 80 * $coverage / 100, 'coverage' )
     ) );
    ?>
								</span>
							</p>
						</div>
						<?php 
    sscp_setup_wizard_money_field( 'min_redemption_amount', __( 'Smallest amount of credit per order', 'relywp-store-credit-wallet' ), __( '0 means no minimum.', 'relywp-store-credit-wallet' ) );
    ?>
					</div>
				</div>
			</div>
		</div>

		<aside class="sscp-wz-split-side">
			<div class="sscp-wz-preview" data-wz-preview="checkout" data-wz-page="checkout">
				<div class="sscp-wz-preview-head">
					<span class="sscp-wz-preview-label"><?php 
    esc_html_e( 'Example preview', 'relywp-store-credit-wallet' );
    ?></span>
					<div class="sscp-wz-preview-tabs" role="group" aria-label="<?php 
    esc_attr_e( 'Preview page', 'relywp-store-credit-wallet' );
    ?>">
						<button type="button" data-wz-preview-page="cart" aria-pressed="false"><?php 
    esc_html_e( 'Cart', 'relywp-store-credit-wallet' );
    ?></button>
						<button type="button" data-wz-preview-page="checkout" aria-pressed="true" class="is-active"><?php 
    esc_html_e( 'Checkout', 'relywp-store-credit-wallet' );
    ?></button>
					</div>
				</div>
				<?php 
    sscp_setup_wizard_browser_open( '/checkout' );
    ?>
					<div class="sscp-wz-mock-page-title" data-wz-page-title data-cart="<?php 
    esc_attr_e( 'Your cart', 'relywp-store-credit-wallet' );
    ?>" data-checkout="<?php 
    esc_attr_e( 'Checkout', 'relywp-store-credit-wallet' );
    ?>"><?php 
    esc_html_e( 'Checkout', 'relywp-store-credit-wallet' );
    ?></div>
					<?php 
    sscp_setup_wizard_mock_tool();
    ?>
					<div class="sscp-wz-mock-off is-hidden" data-wz-tool-off><?php 
    esc_html_e( 'The redemption tool is switched off on this page.', 'relywp-store-credit-wallet' );
    ?></div>
					<div class="sscp-wz-mock-totals">
						<div class="sscp-wz-mock-row"><span><?php 
    esc_html_e( 'Subtotal', 'relywp-store-credit-wallet' );
    ?></span><span><?php 
    echo sscp_setup_wizard_amount_html( 80 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?></span></div>
						<div<?php 
    sscp_setup_wizard_when_attrs( 'credit:account toggle:show_compact_widget', 'sscp-wz-mock-row sscp-wz-mock-compact' );
    ?>>
							<span>
								<?php 
    echo wp_kses_post( 
        /* translators: %s: available store credit balance. */
        sprintf( esc_html__( 'You have %s store credit', 'relywp-store-credit-wallet' ), sscp_setup_wizard_amount_html( 25 ) )
     );
    ?>
							</span>
							<span class="sscp-wz-mock-compact-btn"><?php 
    echo esc_html( sscp_get_option( 'compact_widget_label' ) );
    ?><span class="sscp-wz-mock-caret" aria-hidden="true"></span></span>
						</div>
						<div class="sscp-wz-mock-row sscp-wz-mock-row--total"><span><?php 
    esc_html_e( 'Total', 'relywp-store-credit-wallet' );
    ?></span><span><?php 
    echo sscp_setup_wizard_amount_html( 80 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?></span></div>
					</div>
					<div class="sscp-wz-mock-pay" data-wz-checkout-only>
						<span class="sscp-wz-mock-pay-title"><?php 
    esc_html_e( 'Payment', 'relywp-store-credit-wallet' );
    ?></span>
						<div class="sscp-wz-mock-pay-opt"><i aria-hidden="true"></i><?php 
    esc_html_e( 'Credit / debit card', 'relywp-store-credit-wallet' );
    ?></div>
						<div<?php 
    sscp_setup_wizard_when_attrs( 'credit:account toggle:enable_credit_gateway', 'sscp-wz-mock-pay-opt is-selected' );
    ?>><i aria-hidden="true"></i><?php 
    echo esc_html( sscp_get_option( 'credit_gateway_title' ) );
    ?></div>
					</div>
					<div class="sscp-wz-mock-cta" data-cart="<?php 
    esc_attr_e( 'Proceed to checkout', 'relywp-store-credit-wallet' );
    ?>" data-checkout="<?php 
    esc_attr_e( 'Place order', 'relywp-store-credit-wallet' );
    ?>"><?php 
    esc_html_e( 'Place order', 'relywp-store-credit-wallet' );
    ?></div>
				<?php 
    sscp_setup_wizard_browser_close();
    ?>
				<p class="sscp-wz-preview-note"><?php 
    esc_html_e( 'A rough visual example of what a logged-in customer with credit sees. Colors come from the next step.', 'relywp-store-credit-wallet' );
    ?></p>
			</div>
		</aside>
	</div>
	<?php 
}

/**
 * Step: look & feel.
 */
function sscp_setup_wizard_step_experience() {
    sscp_setup_wizard_journey( 'seen' );
    sscp_setup_wizard_head(
        'experience',
        sscp_setup_wizard_eyebrow( 'experience', __( 'Look & feel', 'relywp-store-credit-wallet' ) ),
        __( 'Make it feel like part of your store', 'relywp-store-credit-wallet' ),
        __( 'Choose your colors and how the store credit area looks. Everything updates in the preview as you go.', 'relywp-store-credit-wallet' )
    );
    $presets = array(
        'gold'    => array(__( 'Gold', 'relywp-store-credit-wallet' ), '#b8860b', '#8a6209'),
        'ocean'   => array(__( 'Ocean', 'relywp-store-credit-wallet' ), '#2563eb', '#1e3a8a'),
        'emerald' => array(__( 'Emerald', 'relywp-store-credit-wallet' ), '#059669', '#065f46'),
        'violet'  => array(__( 'Violet', 'relywp-store-credit-wallet' ), '#7c3aed', '#4c1d95'),
        'rose'    => array(__( 'Rose', 'relywp-store-credit-wallet' ), '#e11d48', '#9f1239'),
        'ink'     => array(__( 'Charcoal', 'relywp-store-credit-wallet' ), '#374151', '#111827'),
    );
    ?>
	<div class="sscp-wz-split">
		<div class="sscp-wz-split-main">
			<div class="sscp-wz-panel">
				<h2 class="sscp-wz-panel-title"><?php 
    esc_html_e( 'Brand colors', 'relywp-store-credit-wallet' );
    ?></h2>
				<p class="sscp-wz-panel-desc"><?php 
    esc_html_e( 'Used on the checkout tool and on the customer’s Store Credit page.', 'relywp-store-credit-wallet' );
    ?></p>
				<div class="sscp-wz-swatches" role="group" aria-label="<?php 
    esc_attr_e( 'Color presets', 'relywp-store-credit-wallet' );
    ?>">
					<?php 
    foreach ( $presets as $slug => $preset ) {
        ?>
						<button type="button" class="sscp-wz-swatch" data-wz-swatch="<?php 
        echo esc_attr( $slug );
        ?>" data-primary="<?php 
        echo esc_attr( $preset[1] );
        ?>" data-secondary="<?php 
        echo esc_attr( $preset[2] );
        ?>" style="--sw-1: <?php 
        echo esc_attr( $preset[1] );
        ?>; --sw-2: <?php 
        echo esc_attr( $preset[2] );
        ?>;" aria-pressed="false">
							<span class="sscp-wz-swatch-dot" aria-hidden="true"></span>
							<span class="sscp-wz-swatch-name"><?php 
        echo esc_html( $preset[0] );
        ?></span>
						</button>
					<?php 
    }
    ?>
				</div>
				<div class="sscp-wz-field-row">
					<div class="sscp-wz-field sscp-wz-color">
						<label for="sscp-wz-redeem_tool_primary"><?php 
    esc_html_e( 'Main color', 'relywp-store-credit-wallet' );
    ?></label>
						<span class="sscp-wz-color-input">
							<input type="color" name="redeem_tool_primary" id="sscp-wz-redeem_tool_primary" value="<?php 
    echo esc_attr( strtolower( (string) sscp_get_option( 'redeem_tool_primary' ) ) );
    ?>" />
							<code data-wz-hex="redeem_tool_primary"><?php 
    echo esc_html( strtoupper( (string) sscp_get_option( 'redeem_tool_primary' ) ) );
    ?></code>
						</span>
					</div>
					<div class="sscp-wz-field sscp-wz-color">
						<label for="sscp-wz-redeem_tool_secondary"><?php 
    esc_html_e( 'Accent color', 'relywp-store-credit-wallet' );
    ?></label>
						<span class="sscp-wz-color-input">
							<input type="color" name="redeem_tool_secondary" id="sscp-wz-redeem_tool_secondary" value="<?php 
    echo esc_attr( strtolower( (string) sscp_get_option( 'redeem_tool_secondary' ) ) );
    ?>" />
							<code data-wz-hex="redeem_tool_secondary"><?php 
    echo esc_html( strtoupper( (string) sscp_get_option( 'redeem_tool_secondary' ) ) );
    ?></code>
						</span>
					</div>
				</div>
			</div>

			<div class="sscp-wz-panel">
				<h2 class="sscp-wz-panel-title"><?php 
    esc_html_e( 'Checkout tool style', 'relywp-store-credit-wallet' );
    ?></h2>
				<div class="sscp-wz-field-row">
					<div class="sscp-wz-field">
						<span class="sscp-wz-field-label"><?php 
    esc_html_e( 'Color scheme', 'relywp-store-credit-wallet' );
    ?></span>
						<?php 
    sscp_setup_wizard_segmented( 'redeem_tool_style', array(), __( 'Color scheme', 'relywp-store-credit-wallet' ) );
    ?>
					</div>
					<div class="sscp-wz-field">
						<span class="sscp-wz-field-label"><?php 
    esc_html_e( 'Size', 'relywp-store-credit-wallet' );
    ?></span>
						<?php 
    sscp_setup_wizard_segmented( 'redeem_tool_theme', array(
        'default'      => __( 'Standard', 'relywp-store-credit-wallet' ),
        'compact'      => __( 'Compact', 'relywp-store-credit-wallet' ),
        'very-compact' => __( 'Slim', 'relywp-store-credit-wallet' ),
    ), __( 'Size', 'relywp-store-credit-wallet' ) );
    ?>
					</div>
				</div>
			</div>

			<div class="sscp-wz-features">
				<?php 
    sscp_setup_wizard_feature_open( array(
        'key'   => 'show_myaccount_credit',
        'icon'  => 'inbox',
        'title' => __( 'A Store Credit page in My Account', 'relywp-store-credit-wallet' ),
        'tag'   => __( 'Recommended', 'relywp-store-credit-wallet' ),
        'desc'  => esc_html__( 'Customers see their balance, vouchers, top-up form and every transaction in one place, which is also where they check what they have before shopping.', 'relywp-store-credit-wallet' ),
    ) );
    ?>
					<div class="sscp-wz-field">
						<label for="sscp-wz-myaccount_menu_label"><?php 
    esc_html_e( 'Menu label', 'relywp-store-credit-wallet' );
    ?></label>
						<input type="text" class="sscp-wz-text" name="myaccount_menu_label" id="sscp-wz-myaccount_menu_label" value="<?php 
    echo esc_attr( sscp_get_option( 'myaccount_menu_label' ) );
    ?>" maxlength="40" />
					</div>
					<label class="sscp-wz-toggle-row" for="sscp-wz-show_credit_history">
						<span>
							<?php 
    esc_html_e( 'Show the full credit history', 'relywp-store-credit-wallet' );
    ?>
							<small><?php 
    esc_html_e( 'Every credit added or spent, with dates and reasons. Builds trust.', 'relywp-store-credit-wallet' );
    ?></small>
						</span>
						<?php 
    sscp_setup_wizard_switch( 'show_credit_history', __( 'Show the full credit history', 'relywp-store-credit-wallet' ) );
    ?>
					</label>
				<?php 
    sscp_setup_wizard_feature_close();
    ?>
			</div>
		</div>

		<aside class="sscp-wz-split-side">
			<div class="sscp-wz-preview" data-wz-preview="experience" data-wz-page="account">
				<div class="sscp-wz-preview-head">
					<span class="sscp-wz-preview-label"><?php 
    esc_html_e( 'Example preview', 'relywp-store-credit-wallet' );
    ?></span>
					<div class="sscp-wz-preview-tabs" role="group" aria-label="<?php 
    esc_attr_e( 'Preview section', 'relywp-store-credit-wallet' );
    ?>">
						<button type="button" data-wz-preview-page="account" aria-pressed="true" class="is-active"><?php 
    esc_html_e( 'My Account', 'relywp-store-credit-wallet' );
    ?></button>
						<button type="button" data-wz-preview-page="checkout" aria-pressed="false"><?php 
    esc_html_e( 'Checkout', 'relywp-store-credit-wallet' );
    ?></button>
					</div>
				</div>
				<?php 
    $host = wp_parse_url( home_url(), PHP_URL_HOST );
    $account_path = '/my-account/' . sscp_account_endpoint();
    $checkout_path = '/checkout';
    sscp_setup_wizard_browser_open( $account_path, array(
        'account'  => $host . $account_path,
        'checkout' => $host . $checkout_path,
    ) );
    ?>
					<div data-wz-view="account" class="sscp-wz-mock-account-view">
						<div<?php 
    sscp_setup_wizard_when_attrs( 'toggle:show_myaccount_credit', 'sscp-wz-mock-account' );
    ?>>
							<div class="sscp-wz-mock-account-nav" aria-hidden="true">
								<span><?php 
    esc_html_e( 'Dashboard', 'relywp-store-credit-wallet' );
    ?></span>
								<span><?php 
    esc_html_e( 'Orders', 'relywp-store-credit-wallet' );
    ?></span>
								<span class="is-active" data-wz-menu-label><?php 
    echo esc_html( sscp_get_option( 'myaccount_menu_label' ) );
    ?></span>
								<span><?php 
    esc_html_e( 'Account details', 'relywp-store-credit-wallet' );
    ?></span>
							</div>
							<div class="sscp-wz-mock-hero">
								<strong>
									<?php 
    /* translators: %s: the store credit label. */
    echo wp_kses_post( sprintf( esc_html__( 'Your %s', 'relywp-store-credit-wallet' ), sscp_setup_wizard_label_html() ) );
    ?>
								</strong>
								<small><?php 
    esc_html_e( 'Track your balance, vouchers, and credit activity.', 'relywp-store-credit-wallet' );
    ?></small>
								<div class="sscp-wz-mock-stats">
									<span<?php 
    sscp_setup_wizard_when_attrs( 'credit:account' );
    ?>><?php 
    echo sscp_setup_wizard_amount_html( 25 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?><em><?php 
    esc_html_e( 'Balance', 'relywp-store-credit-wallet' );
    ?></em></span>
									<span<?php 
    sscp_setup_wizard_when_attrs( 'credit:voucher' );
    ?>><?php 
    echo sscp_setup_wizard_amount_html( 10 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?><em><?php 
    esc_html_e( 'Voucher credit', 'relywp-store-credit-wallet' );
    ?></em></span>
									<span<?php 
    sscp_setup_wizard_when_attrs( 'credit:both' );
    ?>><?php 
    echo sscp_setup_wizard_amount_html( 35 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?><em><?php 
    esc_html_e( 'Total available', 'relywp-store-credit-wallet' );
    ?></em></span>
								</div>
							</div>
							<div class="sscp-wz-mock-account-tabs" aria-hidden="true">
								<span class="is-active"><?php 
    esc_html_e( 'Overview', 'relywp-store-credit-wallet' );
    ?></span>
								<span<?php 
    sscp_setup_wizard_when_attrs( 'toggle:enable_credit_topup' );
    ?>><?php 
    esc_html_e( 'Buy Credit', 'relywp-store-credit-wallet' );
    ?></span>
								<span<?php 
    sscp_setup_wizard_when_attrs( 'credit:voucher' );
    ?>><?php 
    esc_html_e( 'My Vouchers', 'relywp-store-credit-wallet' );
    ?></span>
								<span<?php 
    sscp_setup_wizard_when_attrs( 'toggle:show_credit_history' );
    ?>><?php 
    esc_html_e( 'History', 'relywp-store-credit-wallet' );
    ?></span>
							</div>
							<div class="sscp-wz-mock-overview">
								<div class="sscp-wz-mock-overview-section">
									<div class="sscp-wz-mock-section-title-wrap">
										<span class="sscp-wz-mock-section-title"><?php 
    esc_html_e( 'Ways to Receive', 'relywp-store-credit-wallet' );
    ?></span>
										<span class="sscp-wz-mock-section-intro"><?php 
    esc_html_e( 'Here are all the ways you can build up your balance.', 'relywp-store-credit-wallet' );
    ?></span>
									</div>
									<div class="sscp-wz-mock-overview-actions">
										<div class="sscp-wz-mock-overview-card"<?php 
    sscp_setup_wizard_when_attrs( 'toggle:enable_credit_topup' );
    ?>>
											<span class="sscp-wz-mock-overview-icon" aria-hidden="true"><?php 
    echo sscp_icon_html( 'card' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_icon_html().
    ?></span>
											<div class="sscp-wz-mock-overview-body">
												<strong><?php 
    esc_html_e( 'Top up balance', 'relywp-store-credit-wallet' );
    ?></strong>
												<span><?php 
    esc_html_e( 'Add credit to your wallet anytime', 'relywp-store-credit-wallet' );
    ?></span>
											</div>
											<span class="sscp-wz-mock-overview-arrow" aria-hidden="true"><?php 
    esc_html_e( 'Top up', 'relywp-store-credit-wallet' );
    ?> &rarr;</span>
										</div>
										<div class="sscp-wz-mock-overview-card"<?php 
    sscp_setup_wizard_when_attrs( 'credit:voucher' );
    ?>>
											<span class="sscp-wz-mock-overview-icon" aria-hidden="true"><?php 
    echo sscp_icon_html( 'ticket' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_icon_html().
    ?></span>
											<div class="sscp-wz-mock-overview-body">
												<strong><?php 
    esc_html_e( 'Redeem voucher', 'relywp-store-credit-wallet' );
    ?></strong>
												<span><?php 
    esc_html_e( 'Claim voucher code into balance', 'relywp-store-credit-wallet' );
    ?></span>
											</div>
											<span class="sscp-wz-mock-overview-arrow" aria-hidden="true"><?php 
    esc_html_e( 'Redeem', 'relywp-store-credit-wallet' );
    ?> &rarr;</span>
										</div>
									</div>
								</div>
								<div<?php 
    sscp_setup_wizard_when_attrs( 'toggle:show_credit_history', 'sscp-wz-mock-overview-section sscp-wz-mock-overview-activity' );
    ?>>
									<div class="sscp-wz-mock-section-title-wrap">
										<span class="sscp-wz-mock-section-title"><?php 
    esc_html_e( 'Recent activity', 'relywp-store-credit-wallet' );
    ?></span>
										<span class="sscp-wz-mock-section-intro"><?php 
    esc_html_e( 'Your latest store credit transactions.', 'relywp-store-credit-wallet' );
    ?></span>
									</div>
									<div class="sscp-wz-mock-overview-timeline">
										<div class="sscp-wz-mock-tx">
											<span class="sscp-wz-mock-tx-dot sscp-tl-green" aria-hidden="true"><?php 
    echo sscp_icon_html( 'card' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_icon_html().
    ?></span>
											<div class="sscp-wz-mock-tx-body">
												<span class="sscp-wz-mock-tx-name"><?php 
    esc_html_e( 'Balance top-up', 'relywp-store-credit-wallet' );
    ?></span>
												<span class="sscp-wz-mock-tx-date"><?php 
    esc_html_e( '2 days ago', 'relywp-store-credit-wallet' );
    ?></span>
											</div>
											<span class="sscp-wz-mock-tx-amount is-positive">+<?php 
    echo sscp_setup_wizard_amount_html( 25 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?></span>
										</div>
										<div class="sscp-wz-mock-tx">
											<span class="sscp-wz-mock-tx-dot sscp-tl-indigo" aria-hidden="true"><?php 
    echo sscp_icon_html( 'cart' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_icon_html().
    ?></span>
											<div class="sscp-wz-mock-tx-body">
												<span class="sscp-wz-mock-tx-name"><?php 
    esc_html_e( 'Applied at checkout #1042', 'relywp-store-credit-wallet' );
    ?></span>
												<span class="sscp-wz-mock-tx-date"><?php 
    esc_html_e( '1 week ago', 'relywp-store-credit-wallet' );
    ?></span>
											</div>
											<span class="sscp-wz-mock-tx-amount is-negative">-<?php 
    echo sscp_setup_wizard_amount_html( 15 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?></span>
										</div>
									</div>
								</div>
							</div>
						</div>
						<div<?php 
    sscp_setup_wizard_when_attrs( '!toggle:show_myaccount_credit', 'sscp-wz-mock-off' );
    ?>><?php 
    esc_html_e( 'The Store Credit page is switched off, so customers will not see their balance in My Account.', 'relywp-store-credit-wallet' );
    ?></div>
					</div>

					<div data-wz-view="checkout" class="is-hidden sscp-wz-mock-checkout-view">
						<div class="sscp-wz-mock-page-title"><?php 
    esc_html_e( 'Checkout', 'relywp-store-credit-wallet' );
    ?></div>
						<?php 
    sscp_setup_wizard_mock_tool();
    ?>
						<div class="sscp-wz-mock-totals">
							<div class="sscp-wz-mock-row">
								<span><?php 
    esc_html_e( 'Subtotal', 'relywp-store-credit-wallet' );
    ?></span>
								<span><?php 
    echo sscp_setup_wizard_amount_html( 65 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?></span>
							</div>
							<div class="sscp-wz-mock-row sscp-wz-mock-row--credit">
								<span><?php 
    esc_html_e( 'Store credit applied', 'relywp-store-credit-wallet' );
    ?></span>
								<span class="sscp-wz-mock-discount">-<?php 
    echo sscp_setup_wizard_amount_html( 20 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?></span>
							</div>
							<div class="sscp-wz-mock-row sscp-wz-mock-row--total">
								<span><?php 
    esc_html_e( 'Total', 'relywp-store-credit-wallet' );
    ?></span>
								<span><?php 
    echo sscp_setup_wizard_amount_html( 45 );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sscp_setup_wizard_amount_html().
    ?></span>
							</div>
						</div>
					</div>
				<?php 
    sscp_setup_wizard_browser_close();
    ?>
				<p class="sscp-wz-preview-note" data-account="<?php 
    esc_attr_e( 'How the dedicated Store Credit area looks in the customer My Account page.', 'relywp-store-credit-wallet' );
    ?>" data-checkout="<?php 
    esc_attr_e( 'How the redemption tool looks to customers during checkout.', 'relywp-store-credit-wallet' );
    ?>"><?php 
    esc_html_e( 'How the dedicated Store Credit area looks in the customer My Account page.', 'relywp-store-credit-wallet' );
    ?></p>
			</div>
		</aside>
	</div>
	<?php 
}

/**
 * Step: emails & extras.
 */
function sscp_setup_wizard_step_notify() {
    $is_pro = false;
    ?>
	<div class="sscp-wz-step-meta" data-next-label="<?php 
    esc_attr_e( 'Finish setup', 'relywp-store-credit-wallet' );
    ?>"></div>
	<?php 
    sscp_setup_wizard_journey( 'seen' );
    sscp_setup_wizard_head(
        'notify',
        sscp_setup_wizard_eyebrow( 'notify', __( 'Emails & extras', 'relywp-store-credit-wallet' ) ),
        __( 'Keep customers in the loop', 'relywp-store-credit-wallet' ),
        __( 'A quick email when credit arrives reminds customers it’s there, and that is often what brings them back to spend it.', 'relywp-store-credit-wallet' )
    );
    ?>
	<div class="sscp-wz-features">
		<?php 
    sscp_setup_wizard_feature_open( array(
        'key'   => 'email_on_credit_added',
        'icon'  => 'inbox',
        'title' => __( '“You’ve got credit” email', 'relywp-store-credit-wallet' ),
        'tag'   => __( 'Recommended', 'relywp-store-credit-wallet' ),
        'desc'  => esc_html__( 'Sent whenever credit lands in a customer’s balance: a refund, a top-up, a reward or credit from you. It shows the amount and their new balance.', 'relywp-store-credit-wallet' ),
        'when'  => 'credit:account',
    ) );
    ?>
			<div class="sscp-wz-inline-actions">
				<button type="button" class="sscp-wz-btn sscp-wz-btn--soft" data-wz-email-sample="credit_added">
					<?php 
    esc_html_e( 'Send me a sample', 'relywp-store-credit-wallet' );
    ?>
				</button>
				<span class="sscp-wz-inline-status" role="status" aria-live="polite"></span>
			</div>
		<?php 
    sscp_setup_wizard_feature_close();
    ?>

		<?php 
    sscp_setup_wizard_feature_open( array(
        'key'   => 'email_on_voucher_created',
        'icon'  => 'ticket',
        'title' => __( '“Here’s your voucher” email', 'relywp-store-credit-wallet' ),
        'desc'  => esc_html__( 'Sent with the code and its value whenever a new credit voucher is created for a customer.', 'relywp-store-credit-wallet' ),
        'when'  => 'credit:voucher',
    ) );
    ?>
			<div class="sscp-wz-inline-actions">
				<button type="button" class="sscp-wz-btn sscp-wz-btn--soft" data-wz-email-sample="voucher_created">
					<?php 
    esc_html_e( 'Send me a sample', 'relywp-store-credit-wallet' );
    ?>
				</button>
				<span class="sscp-wz-inline-status" role="status" aria-live="polite"></span>
			</div>
		<?php 
    sscp_setup_wizard_feature_close();
    ?>
	</div>

	<?php 
    sscp_setup_wizard_tip( __( 'You can reword every email, and switch on extra ones for specific situations, under Settings → Email Notifications.', 'relywp-store-credit-wallet' ), __( 'Make them yours.', 'relywp-store-credit-wallet' ) );
    ?>

	<h2 class="sscp-wz-subhead">
		<?php 
    esc_html_e( 'Power-ups', 'relywp-store-credit-wallet' );
    ?>
		<?php 
    if ( !$is_pro ) {
        ?><span class="sscp-wz-tag sscp-wz-tag--pro"><?php 
        esc_html_e( 'PRO', 'relywp-store-credit-wallet' );
        ?></span><?php 
    }
    ?>
	</h2>
	<div class="sscp-wz-features">
		<?php 
    if ( $is_pro ) {
        ?>
			<div class="sscp-wz-feature is-group">
				<div class="sscp-wz-feature-head">
					<span class="sscp-wz-feature-icon"><?php 
        echo sscp_icon_html( 'hourglass' );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
        ?></span>
					<span class="sscp-wz-feature-text">
						<span class="sscp-wz-feature-title"><?php 
        esc_html_e( 'Credit expiry', 'relywp-store-credit-wallet' );
        ?> <span class="sscp-wz-tag sscp-wz-tag--muted"><?php 
        esc_html_e( 'Optional', 'relywp-store-credit-wallet' );
        ?></span></span>
						<span class="sscp-wz-feature-desc"><?php 
        esc_html_e( 'Give credit a use-by date to nudge customers to spend it. A reminder email goes out before anything expires, and the oldest credit is always used first.', 'relywp-store-credit-wallet' );
        ?></span>
					</span>
				</div>
				<div class="sscp-wz-feature-body">
					<div<?php 
        sscp_setup_wizard_when_attrs( 'credit:account', 'sscp-wz-expiry-row' );
        ?>>
						<label class="sscp-wz-toggle-row" for="sscp-wz-enable_credit_expiry">
							<span><?php 
        esc_html_e( 'Account balance credit expires', 'relywp-store-credit-wallet' );
        ?></span>
							<?php 
        sscp_setup_wizard_switch( 'enable_credit_expiry', __( 'Account balance credit expires', 'relywp-store-credit-wallet' ) );
        ?>
						</label>
						<div<?php 
        sscp_setup_wizard_when_attrs( 'toggle:enable_credit_expiry', 'sscp-wz-field sscp-wz-field--inline' );
        ?>>
							<label for="sscp-wz-credit_expiry_days"><?php 
        esc_html_e( 'after', 'relywp-store-credit-wallet' );
        ?></label>
							<span class="sscp-wz-input-affix sscp-wz-input-affix--end">
								<input type="number" name="credit_expiry_days" id="sscp-wz-credit_expiry_days" value="<?php 
        echo esc_attr( absint( sscp_get_option( 'credit_expiry_days' ) ) );
        ?>" min="1" step="1" />
								<span class="sscp-wz-affix" aria-hidden="true"><?php 
        esc_html_e( 'days', 'relywp-store-credit-wallet' );
        ?></span>
							</span>
						</div>
					</div>
					<div<?php 
        sscp_setup_wizard_when_attrs( 'credit:voucher', 'sscp-wz-expiry-row' );
        ?>>
						<label class="sscp-wz-toggle-row" for="sscp-wz-enable_voucher_expiry">
							<span><?php 
        esc_html_e( 'New vouchers expire', 'relywp-store-credit-wallet' );
        ?></span>
							<?php 
        sscp_setup_wizard_switch( 'enable_voucher_expiry', __( 'New vouchers expire', 'relywp-store-credit-wallet' ) );
        ?>
						</label>
						<div<?php 
        sscp_setup_wizard_when_attrs( 'toggle:enable_voucher_expiry', 'sscp-wz-field sscp-wz-field--inline' );
        ?>>
							<label for="sscp-wz-voucher_expiry_days"><?php 
        esc_html_e( 'after', 'relywp-store-credit-wallet' );
        ?></label>
							<span class="sscp-wz-input-affix sscp-wz-input-affix--end">
								<input type="number" name="voucher_expiry_days" id="sscp-wz-voucher_expiry_days" value="<?php 
        echo esc_attr( absint( sscp_get_option( 'voucher_expiry_days' ) ) );
        ?>" min="1" step="1" />
								<span class="sscp-wz-affix" aria-hidden="true"><?php 
        esc_html_e( 'days', 'relywp-store-credit-wallet' );
        ?></span>
							</span>
						</div>
					</div>
					<p class="sscp-wz-inline-error is-hidden" data-wz-error="expiry" role="alert"></p>
				</div>
			</div>

			<?php 
        sscp_setup_wizard_feature_open( array(
            'key'   => 'enable_gifting',
            'icon'  => 'ribbon',
            'title' => __( 'Gifting between customers', 'relywp-store-credit-wallet' ),
            'desc'  => esc_html__( 'Customers can send credit to friends and family: from their own balance, by passing on a voucher, or by buying a gift.', 'relywp-store-credit-wallet' ),
            'body'  => false,
        ) );
        sscp_setup_wizard_feature_close( false );
        ?>
		<?php 
    } else {
        ?>
			<?php 
        sscp_setup_wizard_pro_teaser( 'hourglass', __( 'Credit expiry', 'relywp-store-credit-wallet' ), __( 'Give credit a use-by date with automatic reminder emails, to nudge customers to come back and spend it.', 'relywp-store-credit-wallet' ) );
        ?>
			<?php 
        sscp_setup_wizard_pro_teaser( 'ribbon', __( 'Gifting between customers', 'relywp-store-credit-wallet' ), __( 'Let customers send credit to friends and family from their balance, a voucher, or a gift purchase.', 'relywp-store-credit-wallet' ) );
        ?>
			<?php 
        sscp_setup_wizard_pro_teaser( 'package', __( 'Bulk credit & subscriptions', 'relywp-store-credit-wallet' ), __( 'Credit many customers at once, offer top-up discounts, and let customers pay for WooCommerce Subscriptions with credit.', 'relywp-store-credit-wallet' ) );
        ?>
			<p class="sscp-wz-pro-cta">
				<a class="sscp-wz-btn sscp-wz-btn--dark" href="<?php 
        echo esc_url( sscp_setup_wizard_upgrade_url() );
        ?>" target="_blank" rel="noopener noreferrer"><?php 
        esc_html_e( 'Try PRO free for 7 days', 'relywp-store-credit-wallet' );
        ?></a>
				<?php 
        $promo = ( function_exists( 'sscp_pro_promo_text' ) ? sscp_pro_promo_text() : '' );
        ?>
				<?php 
        if ( '' !== $promo ) {
            ?><span class="sscp-wz-pro-promo"><?php 
            echo esc_html( $promo );
            ?></span><?php 
        }
        ?>
			</p>
		<?php 
    }
    ?>
	</div>
	<?php 
}

/**
 * Step: finished.
 */
function sscp_setup_wizard_step_ready() {
    ?>
	<header class="sscp-wz-head sscp-wz-head--center">
		<span class="sscp-wz-done-badge" aria-hidden="true">
			<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
		</span>
		<span class="sscp-wz-eyebrow"><?php 
    esc_html_e( 'All done', 'relywp-store-credit-wallet' );
    ?></span>
		<h1 id="sscp-wz-title-ready" tabindex="-1"><?php 
    esc_html_e( 'Your store credit program is live!', 'relywp-store-credit-wallet' );
    ?></h1>
		<p class="sscp-wz-lede"><?php 
    esc_html_e( 'Here’s what you set up. Give it a try as a customer would, then pick a next step.', 'relywp-store-credit-wallet' );
    ?></p>
	</header>
	<div data-wz-ready>
		<?php 
    // Rendered from the saved settings: on page load when the wizard is
    // reopened here, and again by the save that finishes the last step.
    if ( 'completed' === sscp_setup_wizard_get_state()['status'] ) {
        echo sscp_setup_wizard_ready_html();
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while built.
    }
    ?>
	</div>
	<?php 
}

/* -------------------------------------------------------------------------
 * Finish screen content
 * ---------------------------------------------------------------------- */
/**
 * The finish screen's summary, test-drive and next steps, from saved settings.
 *
 * @return string Safe markup.
 */
function sscp_setup_wizard_ready_html() {
    $account = sscp_account_credit_enabled();
    $voucher = sscp_voucher_credit_enabled();
    $label = sscp_credit_label();
    $state = sscp_setup_wizard_get_state();
    /* --- Receipt lines: label, value, step to edit. --- */
    if ( $account && $voucher ) {
        $held = __( 'Account balance + vouchers', 'relywp-store-credit-wallet' );
    } elseif ( $voucher ) {
        $held = __( 'Credit vouchers', 'relywp-store-credit-wallet' );
    } else {
        $held = __( 'Account balance', 'relywp-store-credit-wallet' );
    }
    $sources = array();
    if ( sscp_option_enabled( 'enable_refund_to_credit' ) ) {
        $sources[] = __( 'Refunds', 'relywp-store-credit-wallet' );
    }
    if ( sscp_option_enabled( 'enable_credit_topup' ) ) {
        $sources[] = __( 'Top-ups', 'relywp-store-credit-wallet' );
    }
    if ( sscp_option_enabled( 'enable_giftcard_products' ) ) {
        $sources[] = __( 'Gift cards', 'relywp-store-credit-wallet' );
    }
    if ( sscp_setting_available( 'enable_earn_purchase' ) && sscp_option_enabled( 'enable_earn_purchase' ) ) {
        /* translators: %s: cashback percentage. */
        $sources[] = sprintf( __( '%s%% cashback', 'relywp-store-credit-wallet' ), wc_format_localized_decimal( (float) sscp_get_option( 'earn_purchase_rate' ) ) );
    }
    $sources[] = __( 'Credit from you', 'relywp-store-credit-wallet' );
    $ways = array();
    if ( sscp_option_enabled( 'show_redeem_on_cart' ) && sscp_option_enabled( 'show_redeem_on_checkout' ) ) {
        $ways[] = __( 'Cart & checkout tool', 'relywp-store-credit-wallet' );
    } elseif ( sscp_option_enabled( 'show_redeem_on_cart' ) ) {
        $ways[] = __( 'Cart tool', 'relywp-store-credit-wallet' );
    } elseif ( sscp_option_enabled( 'show_redeem_on_checkout' ) ) {
        $ways[] = __( 'Checkout tool', 'relywp-store-credit-wallet' );
    }
    if ( $account && sscp_option_enabled( 'show_compact_widget' ) ) {
        $ways[] = __( 'One-click totals switch', 'relywp-store-credit-wallet' );
    }
    if ( $account && sscp_option_enabled( 'enable_credit_gateway' ) ) {
        $ways[] = __( 'Payment method', 'relywp-store-credit-wallet' );
    }
    if ( $voucher && sscp_option_enabled( 'allow_voucher_code_entry' ) ) {
        $ways[] = __( 'Voucher codes', 'relywp-store-credit-wallet' );
    }
    if ( !$ways ) {
        $ways[] = __( 'Coupon field only', 'relywp-store-credit-wallet' );
    }
    $coverage = (float) sscp_get_option( 'max_redemption_percent' );
    $limit = ( $coverage >= 100 || $coverage <= 0 ? __( 'The whole order', 'relywp-store-credit-wallet' ) : sprintf( __( '%s%% of an order', 'relywp-store-credit-wallet' ), wc_format_localized_decimal( $coverage ) ) );
    $page = ( sscp_option_enabled( 'show_myaccount_credit' ) ? sprintf( __( 'My Account → %s', 'relywp-store-credit-wallet' ), ( sscp_get_option( 'myaccount_menu_label' ) ? sscp_get_option( 'myaccount_menu_label' ) : $label ) ) : __( 'Off', 'relywp-store-credit-wallet' ) );
    $emails = array();
    if ( $account && sscp_option_enabled( 'email_on_credit_added' ) ) {
        $emails[] = __( 'Credit added', 'relywp-store-credit-wallet' );
    }
    if ( $voucher && sscp_option_enabled( 'email_on_voucher_created' ) ) {
        $emails[] = __( 'Voucher issued', 'relywp-store-credit-wallet' );
    }
    $lines = array(
        array(__( 'Kept as', 'relywp-store-credit-wallet' ), $held, 'credit'),
        array(__( 'Called', 'relywp-store-credit-wallet' ), $label, 'credit'),
        array(__( 'Comes from', 'relywp-store-credit-wallet' ), implode( ', ', $sources ), 'earn'),
        array(__( 'Spent with', 'relywp-store-credit-wallet' ), implode( ', ', $ways ), 'spend'),
        array(__( 'Can pay for', 'relywp-store-credit-wallet' ), $limit, 'spend'),
        array(__( 'Customer page', 'relywp-store-credit-wallet' ), $page, 'experience'),
        array(__( 'Emails', 'relywp-store-credit-wallet' ), ( $emails ? implode( ', ', $emails ) : __( 'Off', 'relywp-store-credit-wallet' ) ), 'notify')
    );
    if ( sscp_setting_available( 'enable_credit_expiry' ) ) {
        $expiry = array();
        if ( $account && sscp_option_enabled( 'enable_credit_expiry' ) ) {
            /* translators: %s: number of days. */
            $expiry[] = sprintf( __( 'Balance after %s days', 'relywp-store-credit-wallet' ), number_format_i18n( absint( sscp_get_option( 'credit_expiry_days' ) ) ) );
        }
        if ( $voucher && sscp_option_enabled( 'enable_voucher_expiry' ) ) {
            /* translators: %s: number of days. */
            $expiry[] = sprintf( __( 'Vouchers after %s days', 'relywp-store-credit-wallet' ), number_format_i18n( absint( sscp_get_option( 'voucher_expiry_days' ) ) ) );
        }
        $lines[] = array(__( 'Expiry', 'relywp-store-credit-wallet' ), ( $expiry ? implode( ', ', $expiry ) : __( 'Never expires', 'relywp-store-credit-wallet' ) ), 'notify');
        $lines[] = array(__( 'Gifting', 'relywp-store-credit-wallet' ), ( sscp_option_enabled( 'enable_gifting' ) ? __( 'On', 'relywp-store-credit-wallet' ) : __( 'Off', 'relywp-store-credit-wallet' ) ), 'notify');
    }
    /* --- Next steps. --- */
    $settings_url = admin_url( 'admin.php?page=sscp-settings' );
    $next = array(array(
        'icon'  => 'money-bag',
        'title' => __( 'Give a customer credit', 'relywp-store-credit-wallet' ),
        'desc'  => __( 'Reward a loyal customer or say sorry for a delay.', 'relywp-store-credit-wallet' ),
        'url'   => admin_url( 'admin.php?page=sscp-manage-credit' ),
    ));
    if ( sscp_option_enabled( 'enable_refund_to_credit' ) ) {
        $next[] = array(
            'icon'  => 'undo',
            'title' => __( 'Refund an order as credit', 'relywp-store-credit-wallet' ),
            'desc'  => sprintf( __( 'Open any paid order and use the “Refund as %s” button.', 'relywp-store-credit-wallet' ), $label ),
            'url'   => sscp_setup_wizard_orders_url(),
        );
    }
    if ( sscp_option_enabled( 'enable_giftcard_products' ) ) {
        $next[] = array(
            'icon'  => 'gift',
            'title' => __( 'Sell gift cards', 'relywp-store-credit-wallet' ),
            'desc'  => __( 'Create a store credit product with a gift card image.', 'relywp-store-credit-wallet' ),
            'url'   => $settings_url . '#tab-giftcard-products',
        );
    }
    $migration_sources = ( function_exists( 'sscp_migration_get_active_plugins' ) ? sscp_migration_get_active_plugins() : array() );
    if ( $migration_sources ) {
        $next[] = array(
            'icon'  => 'convert',
            'title' => __( 'Import existing balances', 'relywp-store-credit-wallet' ),
            'desc'  => sprintf( __( 'Bring customers’ credit across from %s.', 'relywp-store-credit-wallet' ), wp_sprintf( '%l', wp_list_pluck( $migration_sources, 'label' ) ) ),
            'url'   => admin_url( 'admin.php?page=sscp-migration' ),
        );
    }
    $next[] = array(
        'icon'  => 'inbox',
        'title' => __( 'Polish your emails', 'relywp-store-credit-wallet' ),
        'desc'  => __( 'Reword each notification and send yourself a test.', 'relywp-store-credit-wallet' ),
        'url'   => $settings_url . '#tab-emails',
    );
    $next[] = array(
        'icon'  => 'gear',
        'title' => __( 'Explore every setting', 'relywp-store-credit-wallet' ),
        'desc'  => __( 'Labels, limits, voucher designs and much more.', 'relywp-store-credit-wallet' ),
        'url'   => $settings_url,
    );
    $next[] = array(
        'icon'     => 'bulb',
        'title'    => __( 'Read the guides', 'relywp-store-credit-wallet' ),
        'desc'     => __( 'Step-by-step docs for every feature.', 'relywp-store-credit-wallet' ),
        'url'      => 'https://relywp.com/docs/simple-store-credit/',
        'external' => true,
    );
    $is_pro = false;
    if ( !$is_pro ) {
        $next[] = array(
            'icon'     => 'trophy',
            'title'    => __( 'Go further with PRO', 'relywp-store-credit-wallet' ),
            'desc'     => __( 'Cashback, expiry, gifting and bulk tools. Free for 7 days.', 'relywp-store-credit-wallet' ),
            'url'      => sscp_setup_wizard_upgrade_url(),
            'external' => true,
            'pro'      => true,
        );
    }
    /* --- Test drive links. --- */
    $account_url = ( sscp_option_enabled( 'show_myaccount_credit' ) && function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( sscp_account_endpoint() ) : '' );
    $shop_url = ( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ) );
    $topup_page = ( (int) $state['topup_page_id'] ? get_post( (int) $state['topup_page_id'] ) : null );
    ob_start();
    ?>
	<div class="sscp-wz-ready-grid">
		<div class="sscp-wz-receipt">
			<div class="sscp-wz-receipt-head">
				<strong><?php 
    echo esc_html( get_bloginfo( 'name' ) );
    ?></strong>
				<span><?php 
    esc_html_e( 'Store credit program', 'relywp-store-credit-wallet' );
    ?></span>
				<small><?php 
    echo esc_html( date_i18n( get_option( 'date_format' ) ) );
    ?></small>
			</div>
			<dl class="sscp-wz-receipt-lines">
				<?php 
    foreach ( $lines as $line ) {
        ?>
					<div class="sscp-wz-receipt-line">
						<dt><?php 
        echo esc_html( $line[0] );
        ?></dt>
						<dd>
							<span><?php 
        echo esc_html( $line[1] );
        ?></span>
							<button type="button" class="sscp-wz-receipt-edit" data-wz-goto="<?php 
        echo esc_attr( $line[2] );
        ?>">
								<?php 
        esc_html_e( 'Edit', 'relywp-store-credit-wallet' );
        ?>
								<span class="screen-reader-text"><?php 
        echo esc_html( $line[0] );
        ?></span>
							</button>
						</dd>
					</div>
				<?php 
    }
    ?>
			</dl>
			<div class="sscp-wz-receipt-total">
				<span><?php 
    esc_html_e( 'Status', 'relywp-store-credit-wallet' );
    ?></span>
				<span class="sscp-wz-receipt-live"><?php 
    esc_html_e( 'Live', 'relywp-store-credit-wallet' );
    ?></span>
			</div>
		</div>

		<div class="sscp-wz-trial">
			<span class="sscp-wz-trial-icon"><?php 
    echo sscp_icon_html( 'bolt' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
    ?></span>
			<h2><?php 
    esc_html_e( 'See it working', 'relywp-store-credit-wallet' );
    ?></h2>
			<p><?php 
    esc_html_e( 'Give yourself some test credit, then add something to your cart. You’ll see exactly what your customers see.', 'relywp-store-credit-wallet' );
    ?></p>
			<div class="sscp-wz-trial-form">
				<?php 
    sscp_setup_wizard_trial_amount_field();
    ?>
				<button type="button" class="sscp-wz-btn sscp-wz-btn--primary" data-wz-test-credit>
					<?php 
    esc_html_e( 'Add test credit to my account', 'relywp-store-credit-wallet' );
    ?>
				</button>
			</div>
			<p class="sscp-wz-trial-status" data-wz-test-status role="status" aria-live="polite"></p>
			<div class="sscp-wz-trial-links">
				<a class="sscp-wz-btn sscp-wz-btn--ghost" href="<?php 
    echo esc_url( $shop_url );
    ?>" target="_blank" rel="noopener noreferrer"><?php 
    esc_html_e( 'Visit your shop', 'relywp-store-credit-wallet' );
    ?></a>
				<?php 
    if ( $account_url ) {
        ?>
					<a class="sscp-wz-btn sscp-wz-btn--ghost" href="<?php 
        echo esc_url( $account_url );
        ?>" target="_blank" rel="noopener noreferrer"><?php 
        esc_html_e( 'Your Store Credit page', 'relywp-store-credit-wallet' );
        ?></a>
				<?php 
    }
    ?>
				<?php 
    if ( $topup_page && 'publish' === $topup_page->post_status && sscp_option_enabled( 'enable_credit_topup' ) ) {
        ?>
					<a class="sscp-wz-btn sscp-wz-btn--ghost" href="<?php 
        echo esc_url( get_permalink( $topup_page ) );
        ?>" target="_blank" rel="noopener noreferrer"><?php 
        echo esc_html( get_the_title( $topup_page ) );
        ?></a>
				<?php 
    }
    ?>
			</div>
			<p class="sscp-wz-help"><?php 
    esc_html_e( 'Test credit is logged in Activity like any other. Remove it whenever you like from Store Credit → Customers.', 'relywp-store-credit-wallet' );
    ?></p>
		</div>
	</div>

	<h2 class="sscp-wz-subhead"><?php 
    esc_html_e( 'What’s next?', 'relywp-store-credit-wallet' );
    ?></h2>
	<div class="sscp-wz-next-grid">
		<?php 
    foreach ( $next as $card ) {
        ?>
			<a class="sscp-wz-next-card<?php 
        echo esc_attr( ( !empty( $card['pro'] ) ? ' is-pro' : '' ) );
        ?>" href="<?php 
        echo esc_url( $card['url'] );
        ?>"<?php 
        echo ( !empty( $card['external'] ) ? ' target="_blank" rel="noopener noreferrer"' : '' );
        ?>>
				<span class="sscp-wz-next-icon"><?php 
        echo sscp_icon_html( $card['icon'] );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized SVG from sscp_get_icon().
        ?></span>
				<strong><?php 
        echo esc_html( $card['title'] );
        ?></strong>
				<span><?php 
        echo esc_html( $card['desc'] );
        ?></span>
				<span class="sscp-wz-next-arrow dashicons dashicons-arrow-right-alt" aria-hidden="true"></span>
			</a>
		<?php 
    }
    ?>
	</div>

	<div class="sscp-wz-finish">
		<a class="sscp-wz-btn sscp-wz-btn--primary sscp-wz-btn--lg" href="<?php 
    echo esc_url( add_query_arg( 'sscp-wizard', 'done', $settings_url ) );
    ?>">
			<?php 
    esc_html_e( 'Go to Store Credit settings', 'relywp-store-credit-wallet' );
    ?>
			<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
		</a>
		<a class="sscp-wz-btn sscp-wz-btn--ghost sscp-wz-btn--lg" href="<?php 
    echo esc_url( admin_url( 'admin.php?page=sscp-customers' ) );
    ?>"><?php 
    esc_html_e( 'View customers', 'relywp-store-credit-wallet' );
    ?></a>
	</div>
	<?php 
    return (string) ob_get_clean();
}

/**
 * Print the amount field of the test-credit form.
 */
function sscp_setup_wizard_trial_amount_field() {
    $symbol = ( function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol( get_option( 'woocommerce_currency' ) ), ENT_QUOTES, 'UTF-8' ) : '' );
    ?>
	<span class="sscp-wz-input-affix">
		<?php 
    if ( '' !== $symbol ) {
        ?><span class="sscp-wz-affix" aria-hidden="true"><?php 
        echo esc_html( $symbol );
        ?></span><?php 
    }
    ?>
		<input type="number" id="sscp-wz-test-amount" value="25.00" min="0.01" step="0.01" inputmode="decimal" aria-label="<?php 
    esc_attr_e( 'Test credit amount', 'relywp-store-credit-wallet' );
    ?>" />
	</span>
	<?php 
}

/**
 * The WooCommerce orders screen, on either order storage.
 *
 * @return string
 */
function sscp_setup_wizard_orders_url() {
    if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
        return admin_url( 'admin.php?page=wc-orders' );
    }
    return admin_url( 'edit.php?post_type=shop_order' );
}

/* -------------------------------------------------------------------------
 * Saving
 * ---------------------------------------------------------------------- */
/**
 * Save a set of settings the way the Settings page does.
 *
 * Starts from the stored options (or the defaults on a fresh install), applies
 * the posted values for the given keys through the schema's sanitizer, keeps at
 * least one credit system enabled, and fires `sscp_settings_saved` so the
 * gateway, top-up product and PRO modules sync exactly as after a normal save.
 *
 * @param array $keys    Setting keys to read from $data.
 * @param array $data    Posted values (unslashed).
 * @param array $mirrors Optional source key => target key copies applied after sanitizing.
 * @return bool True on success.
 */
function sscp_setup_wizard_save_options(  $keys, $data, $mirrors = array()  ) {
    $stored = get_option( 'sscp_options', false );
    $options = ( is_array( $stored ) ? $stored : sscp_settings_default() );
    $previous = $options;
    foreach ( $keys as $key ) {
        $type = sscp_get_field_type( $key );
        if ( 'checkbox' === $type ) {
            $raw = ( isset( $data[$key] ) ? $data[$key] : 0 );
        } elseif ( array_key_exists( $key, $data ) ) {
            $raw = $data[$key];
        } else {
            continue;
        }
        $options[$key] = sscp_sanitize_field_value(
            $raw,
            $type,
            sscp_get_field_default( $key ),
            $key
        );
    }
    foreach ( $mirrors as $from => $to ) {
        if ( in_array( $from, $keys, true ) && sscp_setting_available( $to ) ) {
            $options[$to] = $options[$from];
        }
    }
    $options = sscp_enforce_credit_system_minimum( $options, $previous );
    $options = sscp_prepare_settings_options_for_database( $options );
    if ( !sscp_save_settings_option_value( $options ) ) {
        return false;
    }
    $user_id = get_current_user_id();
    if ( !get_user_meta( $user_id, 'sscp_user_settings_first_saved', true ) ) {
        update_user_meta( $user_id, 'sscp_user_settings_first_saved', time() );
    }
    /** This action is documented in includes/functions-admin.php */
    do_action( 'sscp_settings_saved', $options );
    return true;
}

/**
 * Which brand colors to copy from the checkout tool to the My Account page.
 *
 * The wizard offers a single pair of brand colors, while the Settings page lets
 * the two areas differ. The pair is copied across when the two areas already
 * matched, or when the colors were changed in the wizard; a store that styled
 * its My Account page differently on purpose keeps those colors otherwise.
 *
 * @param array $data Posted values (unslashed).
 * @return array Source key => target key.
 */
function sscp_setup_wizard_color_mirrors(  $data  ) {
    $pairs = array(
        'redeem_tool_primary'   => 'account_primary_color',
        'redeem_tool_secondary' => 'account_secondary_color',
    );
    $in_sync = true;
    $changed = false;
    foreach ( $pairs as $tool => $account ) {
        $stored = strtolower( (string) sscp_get_option( $tool ) );
        $in_sync = $in_sync && strtolower( (string) sscp_get_option( $account ) ) === $stored;
        $changed = $changed || isset( $data[$tool] ) && is_scalar( $data[$tool] ) && strtolower( (string) $data[$tool] ) !== $stored;
    }
    return ( $in_sync || $changed ? $pairs : array() );
}

/**
 * The page that already holds the top-up form, if there is one.
 *
 * The page the wizard made comes first. Otherwise any page with the
 * [sscp_credit_topup] shortcode counts, published or not, so a store that set
 * one up before the wizard existed is not given a second one. Callers check the
 * page's status before calling it ready.
 *
 * @param array|null $state Wizard state, when the caller already has it.
 * @return int Page ID, or 0 when there is none.
 */
function sscp_setup_wizard_topup_page_id(  $state = null  ) {
    $state = ( is_array( $state ) ? $state : sscp_setup_wizard_get_state() );
    $page_id = ( isset( $state['topup_page_id'] ) ? (int) $state['topup_page_id'] : 0 );
    $page = ( $page_id ? get_post( $page_id ) : null );
    if ( $page && 'trash' !== $page->post_status ) {
        return $page_id;
    }
    $pages = get_posts( array(
        'post_type'      => 'page',
        'post_status'    => array(
            'publish',
            'private',
            'draft',
            'pending',
            'future'
        ),
        's'              => '[sscp_credit_topup',
        'posts_per_page' => 20,
    ) );
    foreach ( $pages as $candidate ) {
        if ( has_shortcode( $candidate->post_content, 'sscp_credit_topup' ) ) {
            return (int) $candidate->ID;
        }
    }
    return 0;
}

/**
 * Create the "Buy Store Credit" page holding the top-up form, once.
 *
 * @return int Page ID, or 0 on failure.
 */
function sscp_setup_wizard_maybe_create_topup_page() {
    $page_id = sscp_setup_wizard_topup_page_id();
    if ( $page_id ) {
        return $page_id;
    }
    if ( !current_user_can( 'publish_pages' ) ) {
        return 0;
    }
    $page_id = wp_insert_post( array(
        'post_type'    => 'page',
        'post_status'  => 'publish',
        'post_title'   => __( 'Buy Store Credit', 'relywp-store-credit-wallet' ),
        'post_content' => "<!-- wp:shortcode -->\n[sscp_credit_topup]\n<!-- /wp:shortcode -->",
    ), true );
    if ( is_wp_error( $page_id ) || !$page_id ) {
        return 0;
    }
    sscp_setup_wizard_update_state( array(
        'topup_page_id' => (int) $page_id,
    ) );
    return (int) $page_id;
}

/**
 * AJAX: save a step and move the wizard on.
 */
function sscp_ajax_setup_wizard_save() {
    check_ajax_referer( 'sscp_setup_wizard', 'nonce' );
    if ( !current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array(
            'message' => __( 'You do not have permission to change these settings.', 'relywp-store-credit-wallet' ),
        ), 403 );
    }
    $keys = array_keys( sscp_setup_wizard_steps() );
    $step = ( isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '' );
    $index = array_search( $step, $keys, true );
    if ( false === $index ) {
        wp_send_json_error( array(
            'message' => __( 'Unknown setup step.', 'relywp-store-credit-wallet' ),
        ) );
    }
    // Each value is sanitized by its own field type in sscp_setup_wizard_save_options().
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    $data = ( isset( $_POST['fields'] ) && is_array( $_POST['fields'] ) ? wp_unslash( $_POST['fields'] ) : array() );
    $fields = sscp_setup_wizard_step_fields();
    if ( !empty( $fields[$step] ) ) {
        $mirrors = ( 'experience' === $step ? sscp_setup_wizard_color_mirrors( $data ) : array() );
        if ( !sscp_setup_wizard_save_options( $fields[$step], $data, $mirrors ) ) {
            wp_send_json_error( array(
                'message' => __( 'Your settings could not be saved. Please try again.', 'relywp-store-credit-wallet' ),
            ) );
        }
    }
    $response = array();
    if ( 'earn' === $step && !empty( $data['sscp_wz_topup_page'] ) && sscp_option_enabled( 'enable_credit_topup' ) ) {
        $page_id = sscp_setup_wizard_maybe_create_topup_page();
        if ( $page_id ) {
            $response['topupPage'] = array(
                'url'   => get_permalink( $page_id ),
                'title' => get_the_title( $page_id ),
            );
        }
    }
    $next_index = min( $index + 1, count( $keys ) - 1 );
    $next = $keys[$next_index];
    $state = sscp_setup_wizard_get_state();
    $changes = array();
    // Saving a step's changes on the way back must not unlock the next step, or
    // complete the wizard from its last settings step.
    // A missing flag means a copy of the wizard script from before the flag
    // existed (cached by the browser), which only ever saved to move forward.
    $advance = !isset( $_POST['advance'] ) || !empty( $_POST['advance'] );
    if ( $advance ) {
        $changes['furthest'] = max( (int) $state['furthest'], $next_index );
    }
    if ( $advance && 'ready' === $next ) {
        $changes['status'] = 'completed';
        $changes['completed_at'] = time();
    } elseif ( 'completed' !== $state['status'] ) {
        $changes['status'] = 'started';
    }
    sscp_setup_wizard_update_state( $changes );
    $response['next'] = ( $advance ? $next : $step );
    // Once the wizard has been completed the summary can be opened from any step,
    // so every save refreshes it - not only the save that leads to it.
    if ( $advance && 'ready' === $next || 'completed' === $state['status'] ) {
        $response['ready'] = sscp_setup_wizard_ready_html();
    }
    wp_send_json_success( $response );
}

add_action( 'wp_ajax_sscp_setup_wizard_save', 'sscp_ajax_setup_wizard_save' );
/**
 * AJAX: give the current admin some test credit, so they can try the checkout.
 */
function sscp_ajax_setup_wizard_test_credit() {
    check_ajax_referer( 'sscp_setup_wizard', 'nonce' );
    if ( !current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array(
            'message' => __( 'You do not have permission to add credit.', 'relywp-store-credit-wallet' ),
        ), 403 );
    }
    $amount = ( isset( $_POST['amount'] ) ? sscp_sanitize_amount_input( sanitize_text_field( wp_unslash( $_POST['amount'] ) ) ) : 0 );
    if ( $amount <= 0 ) {
        wp_send_json_error( array(
            'message' => __( 'Please enter an amount above zero.', 'relywp-store-credit-wallet' ),
        ) );
    }
    $user_id = get_current_user_id();
    $result = sscp_award_credit( $user_id, $amount, array(
        'note'   => __( 'Test credit from the setup wizard', 'relywp-store-credit-wallet' ),
        'source' => 'admin',
    ) );
    if ( empty( $result['awarded'] ) ) {
        wp_send_json_error( array(
            'message' => __( 'The test credit could not be added. Please try again.', 'relywp-store-credit-wallet' ),
        ) );
    }
    $voucher = ( 'voucher' === $result['delivery'] ? sscp_get_voucher( $result['voucher_id'] ) : null );
    if ( $voucher ) {
        $message = sprintf( 
            /* translators: 1: amount, 2: voucher code. */
            __( 'Done! A %1$s voucher (%2$s) is now in your account. Add something to your cart to try it.', 'relywp-store-credit-wallet' ),
            sscp_setup_wizard_money( $amount ),
            strtoupper( $voucher->code )
         );
    } else {
        $message = sprintf(
            /* translators: 1: amount added, 2: the store credit label, 3: new balance. */
            __( 'Done! %1$s of %2$s was added, so your balance is now %3$s. Add something to your cart to try it.', 'relywp-store-credit-wallet' ),
            sscp_setup_wizard_money( $amount ),
            sscp_credit_label(),
            sscp_setup_wizard_money( sscp_get_balance( $user_id ) )
        );
    }
    wp_send_json_success( array(
        'message' => $message,
    ) );
}

add_action( 'wp_ajax_sscp_setup_wizard_test_credit', 'sscp_ajax_setup_wizard_test_credit' );
/**
 * Leave the wizard for the Settings page, remembering it was skipped.
 */
function sscp_setup_wizard_handle_exit() {
    check_admin_referer( 'sscp_setup_wizard_exit' );
    if ( !current_user_can( 'manage_woocommerce' ) ) {
        wp_die( esc_html__( 'You do not have permission to do this.', 'relywp-store-credit-wallet' ) );
    }
    if ( 'completed' !== sscp_setup_wizard_get_state()['status'] ) {
        sscp_setup_wizard_update_state( array(
            'status' => 'skipped',
        ) );
    }
    delete_transient( SSCP_SETUP_WIZARD_REDIRECT );
    wp_safe_redirect( admin_url( 'admin.php?page=sscp-settings' ) );
    exit;
}

add_action( 'admin_post_sscp_setup_wizard_exit', 'sscp_setup_wizard_handle_exit' );