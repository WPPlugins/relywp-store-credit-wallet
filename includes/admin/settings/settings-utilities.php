<?php

/**
 * Settings schema, defaults and admin settings utilities.
 *
 * @package RelyWP Store Credit for WooCommerce
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/* -------------------------------------------------------------------------
 * Field render helpers (output the exact admin markup used across tabs)
 * ---------------------------------------------------------------------- */
/**
 * Render a toggle switch row.
 *
 * @param string $key   Setting key.
 * @param string $label Label text.
 * @param string $when  Optional condition string deciding whether this option is
 *                     relevant at all - see sscp_show_when_met().
 */
function sscp_field_toggle(  $key, $label, $when = ''  ) {
    $checked = sscp_option_enabled( $key );
    ?>
	<p<?php 
    sscp_print_show_when_attrs( $when );
    ?>>
		<label>
			<span class="sscp-toggle-switch">
				<input type="checkbox" name="<?php 
    echo esc_attr( $key );
    ?>" <?php 
    checked( $checked );
    ?> />
				<span class="sscp-toggle-slider"></span>
			</span>
			<?php 
    echo esc_html( $label );
    ?>
		</label>
	</p>
	<?php 
}

/**
 * Open a dependent settings block tied to a toggle.
 *
 * @param string $toggle_key The controlling checkbox key.
 */
function sscp_toggle_extra_open(  $toggle_key  ) {
    $visible = sscp_option_enabled( $toggle_key );
    echo '<div class="sscp-toggle-extra-settings' . esc_attr( ( $visible ? '' : ' sscp-hidden' ) ) . '" data-toggle-input="' . esc_attr( $toggle_key ) . '">';
}

/**
 * Close a dependent settings block.
 */
function sscp_toggle_extra_close() {
    echo '</div>';
}

/**
 * Open a dependent settings block tied to a select value.
 *
 * The block is shown by JavaScript only while the named select equals the
 * given value, and is rendered hidden on the server when it does not match so
 * the page is correct before scripts load.
 *
 * @param string $select_key The controlling select key.
 * @param string $value      The value that reveals this block.
 */
function sscp_select_extra_open(  $select_key, $value  ) {
    $visible = (string) sscp_get_option( $select_key ) === (string) $value;
    echo '<div class="sscp-toggle-extra-settings' . esc_attr( ( $visible ? '' : ' sscp-hidden' ) ) . '" data-show-when-select="' . esc_attr( $select_key ) . '" data-show-when-value="' . esc_attr( $value ) . '">';
}

/**
 * Close a select-dependent settings block.
 */
function sscp_select_extra_close() {
    echo '</div>';
}

/**
 * Whether a setting key is part of this build's schema.
 *
 * A PRO-only toggle can still be present in the saved options of a store that
 * has downgraded, but its checkbox is not rendered, so treating it as off keeps
 * the server-rendered page and the browser in agreement.
 *
 * @param string $key Setting key.
 * @return bool
 */
function sscp_setting_available(  $key  ) {
    return array_key_exists( $key, sscp_settings_default() );
}

/**
 * Expand the bare credit-requirement shorthand into a full condition string.
 *
 * A value with no condition prefix - "both", "voucher" - is a credit-type
 * requirement, which keeps the older $requires arguments working unchanged.
 *
 * @param string $conditions Condition string or bare credit requirement.
 * @return string
 */
function sscp_normalize_conditions(  $conditions  ) {
    $conditions = trim( (string) $conditions );
    if ( '' === $conditions || false !== strpos( $conditions, ':' ) ) {
        return $conditions;
    }
    return 'credit:' . $conditions;
}

/**
 * Whether a single condition currently passes.
 *
 * @param string $condition Condition string, optionally negated with "!".
 * @return bool
 */
function sscp_condition_met(  $condition  ) {
    $negate = 0 === strpos( $condition, '!' );
    $body = ( $negate ? substr( $condition, 1 ) : $condition );
    $parts = explode( ':', $body, 2 );
    $kind = $parts[0];
    $payload = ( isset( $parts[1] ) ? $parts[1] : '' );
    $pair = explode( '=', $payload, 2 );
    $pair_key = $pair[0];
    $pair_want = ( isset( $pair[1] ) ? $pair[1] : '' );
    switch ( $kind ) {
        case 'toggle':
            $met = sscp_setting_available( $payload ) && sscp_option_enabled( $payload );
            break;
        case 'credit':
            $met = sscp_credit_types_requirement_met( $payload );
            break;
        case 'select':
            $met = sscp_setting_available( $pair_key ) && (string) sscp_get_option( $pair_key ) === $pair_want;
            break;
        case 'delivery':
            $met = sscp_effective_delivery_setting( $pair_key ) === $pair_want;
            break;
        default:
            $met = true;
    }
    return ( $negate ? !$met : $met );
}

/**
 * Whether every term in a condition string currently passes.
 *
 * A condition string is a space-separated list of terms, all of which must pass.
 * Alternatives within a term are separated by "|" and any one of them passing is
 * enough - so space is AND, pipe is OR. Each condition is one of:
 *
 *   toggle:<key>            the named checkbox setting is enabled
 *   !toggle:<key>           the named checkbox setting is disabled
 *   credit:<requirement>    account|voucher|both|any|account_only|voucher_only
 *   select:<key>=<value>    the named select equals <value>
 *   delivery:<key>=<value>  the delivery setting resolves to <value>
 *
 * A setting that does not exist in this build counts as off. Mirrored by the
 * conditional engine in admin-settings.js, which keeps the same blocks in sync
 * as the merchant changes settings without reloading.
 *
 * @param string $conditions Condition string.
 * @return bool
 */
function sscp_show_when_met(  $conditions  ) {
    foreach ( preg_split( '/\\s+/', trim( (string) $conditions ) ) as $term ) {
        if ( '' === $term ) {
            continue;
        }
        $met = false;
        foreach ( explode( '|', $term ) as $condition ) {
            if ( sscp_condition_met( $condition ) ) {
                $met = true;
                break;
            }
        }
        if ( !$met ) {
            return false;
        }
    }
    return true;
}

/**
 * The class and data attributes that tie a single element to a condition string.
 *
 * Preferred over wrapping one field in sscp_show_when_open(): the settings CSS
 * spaces fields with direct-child rules (".sscp-toggle-extra-settings > p"), so a
 * wrapper would drop a field out of those rules and leave it with the browser's
 * default paragraph margins instead.
 *
 * Printed rather than returned so each attribute is escaped as it is output -
 * a returned attribute string could only be echoed raw, which is exactly what
 * "escape late" is there to avoid.
 *
 * @param string $conditions Condition string - see sscp_show_when_met(). Empty
 *                          for an element with no conditions.
 * @param string $classes    Classes the element should carry regardless.
 */
function sscp_print_show_when_attrs(  $conditions, $classes = ''  ) {
    $conditions = sscp_normalize_conditions( $conditions );
    if ( '' !== $conditions && !sscp_show_when_met( $conditions ) ) {
        $classes = trim( $classes . ' sscp-hidden' );
    }
    if ( '' !== $classes ) {
        echo ' class="' . esc_attr( $classes ) . '"';
    }
    if ( '' !== $conditions ) {
        echo ' data-sscp-show-when="' . esc_attr( $conditions ) . '"';
    }
}

/**
 * The attributes that tie a single <option> to a condition string.
 *
 * A choice whose conditions are not met is disabled rather than removed, so a
 * stored value stays readable while the feature behind it is switched off. Like
 * sscp_print_show_when_attrs(), this prints so each attribute is escaped as it
 * is output.
 *
 * @param string $conditions Condition string - see sscp_show_when_met(). Empty
 *                          for a choice with no conditions.
 */
function sscp_print_option_when_attrs(  $conditions  ) {
    if ( '' === $conditions ) {
        return;
    }
    echo ' data-sscp-show-when="' . esc_attr( $conditions ) . '"';
    disabled( sscp_show_when_met( $conditions ), false );
}

/**
 * Open a settings block that is only relevant while other settings are enabled.
 *
 * For a group of elements - use sscp_print_show_when_attrs() for a single field. The
 * single-condition helpers above (sscp_toggle_extra_open(), sscp_requires_open(),
 * ...) cover the common cases. The block is rendered hidden when its conditions
 * are not met, so the page is correct before scripts load, and admin-settings.js
 * then keeps it in sync live.
 *
 * @param string $conditions Condition string - see sscp_show_when_met().
 * @param string $classes    Extra CSS classes for the wrapper.
 */
function sscp_show_when_open(  $conditions, $classes = 'sscp-toggle-extra-settings'  ) {
    $classes = trim( $classes . (( sscp_show_when_met( $conditions ) ? '' : ' sscp-hidden' )) );
    echo '<div class="' . esc_attr( $classes ) . '" data-sscp-show-when="' . esc_attr( $conditions ) . '">';
}

/**
 * Close a conditional settings block.
 */
function sscp_show_when_close() {
    echo '</div>';
}

/**
 * Open a block that is only relevant for certain enabled credit types.
 *
 * The block is shown/hidden live by JavaScript based on the master credit-type
 * toggles (enable_account_credit / enable_voucher_credit). It also renders
 * hidden on the server when the requirement is not met, so the page is correct
 * before scripts load.
 *
 * @param string $requires One of: account, voucher, both, any.
 */
function sscp_requires_open(  $requires  ) {
    $visible = sscp_credit_types_requirement_met( $requires );
    echo '<div class="sscp-requires-credit' . esc_attr( ( $visible ? '' : ' sscp-hidden' ) ) . '" data-requires-credit="' . esc_attr( $requires ) . '">';
}

/**
 * Close a credit-type requirement block.
 */
function sscp_requires_close() {
    echo '</div>';
}

/**
 * Whether the current saved credit-type settings satisfy a requirement.
 *
 * @param string $requires One of: account, voucher, both, any, account_only,
 *                        voucher_only.
 * @return bool
 */
function sscp_credit_types_requirement_met(  $requires  ) {
    $account = sscp_account_credit_enabled();
    $voucher = sscp_voucher_credit_enabled();
    switch ( $requires ) {
        case 'account':
            return $account;
        case 'voucher':
            return $voucher;
        case 'both':
            return $account && $voucher;
        case 'any':
            return $account || $voucher;
        case 'account_only':
            return $account && !$voucher;
        case 'voucher_only':
            return $voucher && !$account;
    }
    return true;
}

/**
 * The credit type a delivery setting resolves to right now.
 *
 * With a single credit system enabled the stored preference cannot apply, so
 * everything is delivered as that system - which is what the runtime resolvers
 * (sscp_giftcard_resolve_delivery(), sscp_get_credit_delivery_method(), ...)
 * already do. Settings that depend on the delivery type follow this rather than
 * the raw option so they stay correct while the select is hidden.
 *
 * @param string $key Delivery setting key.
 * @return string account|voucher
 */
function sscp_effective_delivery_setting(  $key  ) {
    $account = sscp_account_credit_enabled();
    $voucher = sscp_voucher_credit_enabled();
    if ( $account && !$voucher ) {
        return 'account';
    }
    if ( $voucher && !$account ) {
        return 'voucher';
    }
    return ( 'voucher' === sscp_get_option( $key ) ? 'voucher' : 'account' );
}

/**
 * Render a "which credit type" select, but only while there is a choice to make.
 *
 * When only one credit system is enabled the select is hidden and replaced by a
 * line stating what credit will be delivered as, because the other option would
 * silently do nothing. The select itself stays in the form and keeps submitting
 * its stored value, so the merchant's preference survives turning the second
 * credit system back on.
 *
 * @param string $key   Setting key.
 * @param string $label Label.
 * @param string $desc  Optional description.
 */
function sscp_field_credit_delivery(  $key, $label, $desc = ''  ) {
    sscp_requires_open( 'both' );
    sscp_field_select( $key, $label, $desc );
    sscp_requires_close();
    sscp_requires_open( 'account_only' );
    echo '<p class="description">' . esc_html__( 'Only Account Balance is enabled, so credit is always added to the customer’s account balance.', 'relywp-store-credit-wallet' ) . '</p>';
    sscp_requires_close();
    sscp_requires_open( 'voucher_only' );
    echo '<p class="description">' . esc_html__( 'Only Credit Vouchers are enabled, so credit is always issued as a credit voucher.', 'relywp-store-credit-wallet' ) . '</p>';
    sscp_requires_close();
}

/**
 * Open a settings block tied to the effective value of a delivery setting.
 *
 * Like sscp_select_extra_open(), but it follows sscp_effective_delivery_setting()
 * so the block still appears when the delivery is forced by the only enabled
 * credit system rather than chosen in the (hidden) select.
 *
 * @param string $select_key The delivery setting key.
 * @param string $value      The credit type that reveals this block.
 */
function sscp_delivery_extra_open(  $select_key, $value  ) {
    $visible = sscp_effective_delivery_setting( $select_key ) === (string) $value;
    echo '<div class="sscp-toggle-extra-settings' . esc_attr( ( $visible ? '' : ' sscp-hidden' ) ) . '" data-show-when-delivery="' . esc_attr( $select_key ) . '" data-show-when-delivery-value="' . esc_attr( $value ) . '">';
}

/**
 * Close a delivery-dependent settings block.
 */
function sscp_delivery_extra_close() {
    echo '</div>';
}

/**
 * Render a text input row.
 *
 * @param string $key   Setting key.
 * @param string $label Label.
 * @param string $desc  Optional description.
 * @param string $when  Optional condition string - see sscp_show_when_met().
 */
function sscp_field_text(
    $key,
    $label,
    $desc = '',
    $when = ''
) {
    ?>
	<p<?php 
    sscp_print_show_when_attrs( $when );
    ?>>
		<label><?php 
    echo esc_html( $label );
    ?>
			<input type="text" name="<?php 
    echo esc_attr( $key );
    ?>" value="<?php 
    echo esc_attr( sscp_get_option( $key ) );
    ?>" class="regular-text" />
		</label>
		<?php 
    if ( $desc ) {
        ?><small class="description" style="margin-top: -5px;"><?php 
        echo esc_html( $desc );
        ?></small><?php 
    }
    ?>
	</p>
	<?php 
}

/**
 * Render a textarea row.
 *
 * @param string $key   Setting key.
 * @param string $label Label.
 * @param string $desc  Optional description.
 */
function sscp_field_textarea(  $key, $label, $desc = ''  ) {
    ?>
	<p>
		<label for="<?php 
    echo esc_attr( $key );
    ?>"><?php 
    echo esc_html( $label );
    ?></label>
		<textarea name="<?php 
    echo esc_attr( $key );
    ?>" id="<?php 
    echo esc_attr( $key );
    ?>" rows="3" class="large-text"><?php 
    echo esc_textarea( sscp_get_option( $key ) );
    ?></textarea>
		<?php 
    if ( $desc ) {
        ?><small class="description" style="margin-top: -10px;"><?php 
        echo esc_html( $desc );
        ?></small><?php 
    }
    ?>
	</p>
	<?php 
}

/**
 * Render a rich-text (TinyMCE) editor row for email/HTML content.
 *
 * @param string $key   Setting key.
 * @param string $label Label.
 * @param string $desc  Optional description.
 */
function sscp_field_editor(  $key, $label, $desc = ''  ) {
    $value = sscp_get_option( $key );
    ?>
	<div class="sscp-field-editor">
		<label for="<?php 
    echo esc_attr( $key );
    ?>"><strong><?php 
    echo esc_html( $label );
    ?></strong></label>
		<?php 
    if ( $desc ) {
        ?><small class="description"><?php 
        echo esc_html( $desc );
        ?></small><?php 
    }
    ?>
		<?php 
    wp_editor( (string) $value, $key, array(
        'textarea_name' => $key,
        'textarea_rows' => 8,
        'media_buttons' => false,
        'teeny'         => true,
        'tinymce'       => array(
            'toolbar1' => 'bold,italic,underline,bullist,numlist,link,unlink,undo,redo',
        ),
        'quicktags'     => true,
    ) );
    ?>
	</div>
	<?php 
}

/**
 * Render a rich-text editor row whose TinyMCE instance is initialised lazily
 * by admin-settings.js (via wp.editor.initialize) the first time it becomes
 * visible. Until then it is a plain textarea, so a page full of editors does
 * not pay the TinyMCE start-up cost for every one of them on load.
 *
 * @param string $key   Setting key.
 * @param string $label Label.
 * @param string $desc  Optional description.
 */
function sscp_field_editor_lazy(  $key, $label, $desc = ''  ) {
    $value = sscp_get_option( $key );
    ?>
	<div class="sscp-field-editor sscp-field-editor--lazy">
		<label for="<?php 
    echo esc_attr( $key );
    ?>"><strong><?php 
    echo esc_html( $label );
    ?></strong></label>
		<?php 
    if ( $desc ) {
        ?><small class="description"><?php 
        echo esc_html( $desc );
        ?></small><?php 
    }
    ?>
		<textarea name="<?php 
    echo esc_attr( $key );
    ?>" id="<?php 
    echo esc_attr( $key );
    ?>" rows="8" class="large-text sscp-lazy-editor"><?php 
    echo esc_textarea( (string) $value );
    ?></textarea>
	</div>
	<?php 
}

/**
 * Render a number input row.
 *
 * @param string $key   Setting key.
 * @param string $label Label.
 * @param array  $args  step|min|max|suffix|desc|when. "when" is a condition
 *                     string - see sscp_show_when_met().
 */
function sscp_field_number(  $key, $label, $args = array()  ) {
    $args = wp_parse_args( $args, array(
        'step'   => '1',
        'min'    => '0',
        'max'    => '',
        'suffix' => '',
        'desc'   => '',
        'when'   => '',
    ) );
    ?>
	<p<?php 
    sscp_print_show_when_attrs( $args['when'] );
    ?>>
		<label><?php 
    echo esc_html( $label );
    ?>
			<input type="number" name="<?php 
    echo esc_attr( $key );
    ?>" value="<?php 
    echo esc_attr( sscp_get_option( $key ) );
    ?>"
				step="<?php 
    echo esc_attr( $args['step'] );
    ?>" min="<?php 
    echo esc_attr( $args['min'] );
    ?>"
				<?php 
    echo ( '' !== $args['max'] ? 'max="' . esc_attr( $args['max'] ) . '"' : '' );
    ?>
				class="small-text" />
			<?php 
    echo ( $args['suffix'] ? ' ' . esc_html( $args['suffix'] ) : '' );
    ?>
		</label>
		<?php 
    if ( $args['desc'] ) {
        ?><small class="description"><?php 
        echo esc_html( $args['desc'] );
        ?></small><?php 
    }
    ?>
	</p>
	<?php 
}

/**
 * Render a select dropdown row.
 *
 * Individual choices can be tied to other settings with $args['option_when'] - a
 * map of option value => condition string. A choice whose conditions are not met
 * is disabled rather than removed, so a stored value stays readable while the
 * feature behind it is switched off.
 *
 * @param string $key   Setting key.
 * @param string $label Label.
 * @param string $desc  Optional description.
 * @param array  $args  when|option_when. "when" is a condition string for the
 *                     whole row; "option_when" maps option value => condition
 *                     string. See sscp_show_when_met().
 */
function sscp_field_select(
    $key,
    $label,
    $desc = '',
    $args = array()
) {
    $args = wp_parse_args( $args, array(
        'when'        => '',
        'option_when' => array(),
    ) );
    $current = sscp_get_option( $key );
    $choices = sscp_get_select_options( $key );
    ?>
	<p<?php 
    sscp_print_show_when_attrs( $args['when'] );
    ?>>
		<label for="<?php 
    echo esc_attr( $key );
    ?>"><?php 
    echo esc_html( $label );
    ?></label>
		<select name="<?php 
    echo esc_attr( $key );
    ?>" id="<?php 
    echo esc_attr( $key );
    ?>">
			<?php 
    foreach ( $choices as $value => $text ) {
        $conditions = ( isset( $args['option_when'][$value] ) ? sscp_normalize_conditions( $args['option_when'][$value] ) : '' );
        ?>
				<option value="<?php 
        echo esc_attr( $value );
        ?>" <?php 
        selected( $current, $value );
        sscp_print_option_when_attrs( $conditions );
        ?>><?php 
        echo esc_html( $text );
        ?></option>
			<?php 
    }
    ?>
		</select>
		<?php 
    if ( $desc ) {
        ?><small class="description"><?php 
        echo esc_html( $desc );
        ?></small><?php 
    }
    ?>
	</p>
	<?php 
}

/**
 * Render a color picker row.
 *
 * @param string $key   Setting key.
 * @param string $label Label.
 * @param string $desc  Optional description.
 */
function sscp_field_color(  $key, $label, $desc = ''  ) {
    $default = sscp_get_field_default( $key );
    ?>
	<p>
		<label for="<?php 
    echo esc_attr( $key );
    ?>"><?php 
    echo esc_html( $label );
    ?></label>
		<input type="text" name="<?php 
    echo esc_attr( $key );
    ?>" id="<?php 
    echo esc_attr( $key );
    ?>"
			value="<?php 
    echo esc_attr( sscp_get_option( $key ) );
    ?>"
			data-default-color="<?php 
    echo esc_attr( $default );
    ?>" class="sscp-color-field" />
		<?php 
    if ( $desc ) {
        ?><br /><small class="description"><?php 
        echo esc_html( $desc );
        ?></small><?php 
    }
    ?>
	</p>
	<?php 
}

/**
 * Render an image picker row (URL field + media library button).
 *
 * @param string $key   Setting key.
 * @param string $label Label.
 * @param string $desc  Optional description.
 */
function sscp_field_image(  $key, $label, $desc = ''  ) {
    $value = sscp_get_option( $key );
    ?>
	<p class="sscp-field-image">
		<label for="<?php 
    echo esc_attr( $key );
    ?>"><?php 
    echo esc_html( $label );
    ?></label><br />
		<span class="sscp-image-controls">
			<input type="text" name="<?php 
    echo esc_attr( $key );
    ?>" id="<?php 
    echo esc_attr( $key );
    ?>"
				value="<?php 
    echo esc_attr( $value );
    ?>" class="regular-text sscp-image-url" placeholder="https://…" />
			<button type="button" class="button sscp-image-select"><?php 
    esc_html_e( 'Select image', 'relywp-store-credit-wallet' );
    ?></button>
			<button type="button" class="button-link sscp-image-clear"><?php 
    esc_html_e( 'Clear', 'relywp-store-credit-wallet' );
    ?></button>
		</span>
		<?php 
    if ( $desc ) {
        ?><small class="description"><?php 
        echo esc_html( $desc );
        ?></small><?php 
    }
    ?>
	</p>
	<?php 
}

/**
 * Render a settings section opener.
 *
 * @param string $title    Section title.
 * @param string $desc     Section description.
 * @param string $extra    Extra CSS classes.
 * @param string $requires Optional condition string deciding whether the whole
 *                        section is relevant. A bare credit requirement
 *                        (account|voucher|both|any) is accepted as shorthand -
 *                        see sscp_show_when_met() for the full syntax.
 */
function sscp_section_open(
    $title,
    $desc = '',
    $extra = '',
    $requires = ''
) {
    $classes = 'sscp-settings-section ' . $extra;
    $requires = sscp_normalize_conditions( $requires );
    if ( $requires ) {
        $classes .= ' sscp-requires-credit';
        if ( !sscp_show_when_met( $requires ) ) {
            $classes .= ' sscp-hidden';
        }
    }
    echo '<div class="' . esc_attr( $classes ) . '"';
    if ( $requires ) {
        echo ' data-sscp-show-when="' . esc_attr( $requires ) . '"';
    }
    echo '>';
    echo '<div class="sscp-settings-section-header">';
    echo '<h4>' . esc_html( $title ) . '</h4>';
    if ( $desc ) {
        echo '<p>' . esc_html( $desc ) . '</p>';
    }
    echo '</div>';
}

/**
 * Close a settings section.
 */
function sscp_section_close() {
    echo '</div>';
}

/**
 * The full settings schema, grouped by tab.
 *
 * Each field is an array of: type, default. Allowed select values are enforced
 * in the sanitizer. PRO-only fields are added inside the premium guard.
 *
 * @return array
 */
function sscp_get_option_fields() {
    // The schema is invariant within a request but is read on every one of the
    // (many) sscp_get_option() calls, so building it - ~100 gettext lookups, the
    // email templates and two filter passes - once per request is a large saving.
    static $cached = null;
    if ( null !== $cached ) {
        return $cached;
    }
    $tpl = sscp_email_default_templates();
    $dt = function ( $id, $part ) use($tpl) {
        return ( isset( $tpl[$id][$part] ) ? $tpl[$id][$part] : '' );
    };
    $fields = array(
        'general'           => array(
            'enable_account_credit' => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'enable_voucher_credit' => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'credit_label'          => array(
                'type'    => 'text',
                'default' => __( 'Store Credit', 'relywp-store-credit-wallet' ),
            ),
        ),
        'account_balance'   => array(
            'show_compact_widget'               => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'compact_widget_label'              => array(
                'type'    => 'text',
                'default' => __( 'Apply store credit', 'relywp-store-credit-wallet' ),
            ),
            'voucher_allow_create_from_balance' => array(
                'type'    => 'checkbox',
                'default' => 0,
            ),
        ),
        'vouchers'          => array(
            'voucher_code_prefix'       => array(
                'type'    => 'text',
                'default' => 'credit',
            ),
            'voucher_template_coupon'   => array(
                'type'    => 'number',
                'default' => 0,
            ),
            'allow_voucher_code_entry'  => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'voucher_entry_label'       => array(
                'type'    => 'text',
                'default' => __( 'Have a credit voucher code to redeem?', 'relywp-store-credit-wallet' ),
            ),
            'voucher_combine_account'   => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'voucher_allow_convert'     => array(
                'type'    => 'checkbox',
                'default' => 0,
            ),
            'voucher_amount_type'       => array(
                'type'    => 'select',
                'default' => 'custom',
            ),
            'voucher_fixed_amounts'     => array(
                'type'    => 'array',
                'default' => array(),
            ),
            'voucher_card_enabled'      => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'voucher_card_template'     => array(
                'type'    => 'select',
                'default' => 'classic',
            ),
            'voucher_card_title'        => array(
                'type'    => 'text',
                'default' => __( 'Gift Voucher', 'relywp-store-credit-wallet' ),
            ),
            'voucher_card_bg_type'      => array(
                'type'    => 'select',
                'default' => 'gradient',
            ),
            'voucher_card_bg_color'     => array(
                'type'    => 'color',
                'default' => '#b8860b',
            ),
            'voucher_card_bg_color2'    => array(
                'type'    => 'color',
                'default' => '#8a6209',
            ),
            'voucher_card_pattern'      => array(
                'type'    => 'select',
                'default' => 'dots',
            ),
            'voucher_card_bg_image'     => array(
                'type'    => 'url',
                'default' => '',
            ),
            'voucher_card_text_color'   => array(
                'type'    => 'color',
                'default' => '#ffffff',
            ),
            'voucher_card_accent_color' => array(
                'type'    => 'color',
                'default' => '#ffe9a8',
            ),
            'voucher_card_show_title'   => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'voucher_card_show_store'   => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'voucher_card_logo'         => array(
                'type'    => 'url',
                'default' => '',
            ),
            'voucher_card_logo_pos'     => array(
                'type'    => 'select',
                'default' => 'top-right',
            ),
            'voucher_card_amount_pos'   => array(
                'type'    => 'select',
                'default' => 'bottom-right',
            ),
            'voucher_card_code_pos'     => array(
                'type'    => 'select',
                'default' => 'center',
            ),
            'voucher_card_amount_size'  => array(
                'type'    => 'number',
                'default' => 14,
            ),
            'voucher_card_code_size'    => array(
                'type'    => 'number',
                'default' => 7,
            ),
        ),
        'earn'              => array(
            'credit_delivery_method' => array(
                'type'    => 'select',
                'default' => 'account',
            ),
            'enable_credit_topup'    => array(
                'type'    => 'checkbox',
                'default' => 0,
            ),
            'topup_product_name'     => array(
                'type'    => 'text',
                'default' => __( 'Store Credit Top-up', 'relywp-store-credit-wallet' ),
            ),
            'topup_min_amount'       => array(
                'type'    => 'float',
                'default' => 5,
            ),
            'topup_max_amount'       => array(
                'type'    => 'float',
                'default' => 0,
            ),
        ),
        'redemption'        => array(
            'show_redeem_on_cart'        => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'show_redeem_on_checkout'    => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'enable_credit_gateway'      => array(
                'type'    => 'checkbox',
                'default' => 0,
            ),
            'credit_gateway_title'       => array(
                'type'    => 'text',
                'default' => __( 'Store Credit', 'relywp-store-credit-wallet' ),
            ),
            'credit_gateway_description' => array(
                'type'    => 'textarea',
                'default' => __( 'Pay using your available store credit balance.', 'relywp-store-credit-wallet' ),
            ),
            'allow_partial_redemption'   => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'min_redemption_amount'      => array(
                'type'    => 'float',
                'default' => 0,
            ),
            'max_redemption_percent'     => array(
                'type'    => 'float',
                'default' => 100,
            ),
            'redeem_tool_title'          => array(
                'type'    => 'text',
                'default' => __( 'Apply Store Credit', 'relywp-store-credit-wallet' ),
            ),
            'redeem_tool_description'    => array(
                'type'    => 'textarea',
                'default' => __( 'You have store credit available. Choose how much to apply to this order.', 'relywp-store-credit-wallet' ),
            ),
            'redeem_toggle_text'         => array(
                'type'    => 'text',
                'default' => __( 'Apply Credit', 'relywp-store-credit-wallet' ),
            ),
            'redeem_button_text'         => array(
                'type'    => 'text',
                'default' => __( 'Apply Credit', 'relywp-store-credit-wallet' ),
            ),
            'redeem_remove_text'         => array(
                'type'    => 'text',
                'default' => __( 'Remove', 'relywp-store-credit-wallet' ),
            ),
            'redeem_tool_theme'          => array(
                'type'    => 'select',
                'default' => 'default',
            ),
            'redeem_tool_style'          => array(
                'type'    => 'select',
                'default' => 'light',
            ),
            'redeem_tool_primary'        => array(
                'type'    => 'color',
                'default' => '#b8860b',
            ),
            'redeem_tool_secondary'      => array(
                'type'    => 'color',
                'default' => '#8a6209',
            ),
            'redeem_tool_icon'           => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
        ),
        'refund'            => array(
            'enable_refund_to_credit'    => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'refund_credit_button_label' => array(
                'type'    => 'text',
                'default' => __( 'Refund {amount} as {label}', 'relywp-store-credit-wallet' ),
            ),
            'refund_credit_delivery'     => array(
                'type'    => 'select',
                'default' => 'account',
            ),
            'refund_credit_note'         => array(
                'type'    => 'text',
                'default' => __( 'Refund for order #{order}', 'relywp-store-credit-wallet' ),
            ),
        ),
        'account'           => array(
            'show_myaccount_credit'       => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'myaccount_menu_label'        => array(
                'type'    => 'text',
                'default' => __( 'Store Credit', 'relywp-store-credit-wallet' ),
            ),
            'show_credit_history'         => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'history_rows'                => array(
                'type'    => 'number',
                'default' => 20,
            ),
            'account_primary_color'       => array(
                'type'    => 'color',
                'default' => '#b8860b',
            ),
            'account_secondary_color'     => array(
                'type'    => 'color',
                'default' => '#8a6209',
            ),
            'dash_show_header_title'      => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_header_title'           => array(
                'type'    => 'text',
                'default' => '',
            ),
            'dash_show_header_subtitle'   => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_header_subtitle'        => array(
                'type'    => 'text',
                'default' => '',
            ),
            'dash_default_tab'            => array(
                'type'    => 'select',
                'default' => 'overview',
            ),
            'dash_show_stats'             => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_show_stat_balance'      => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_show_stat_vouchers'     => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_show_stat_total'        => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_tab_label_overview'     => array(
                'type'    => 'text',
                'default' => __( 'Overview', 'relywp-store-credit-wallet' ),
            ),
            'dash_show_overview_intro'    => array(
                'type'    => 'checkbox',
                'default' => 0,
            ),
            'dash_overview_intro'         => array(
                'type'    => 'editor',
                'default' => '',
            ),
            'dash_show_ways_receive'      => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_ways_receive_title'     => array(
                'type'    => 'text',
                'default' => __( 'Ways to Receive', 'relywp-store-credit-wallet' ),
            ),
            'dash_show_ways_redeem'       => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_ways_redeem_title'      => array(
                'type'    => 'text',
                'default' => __( 'Ways to Redeem', 'relywp-store-credit-wallet' ),
            ),
            'dash_show_cashback'          => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_tab_label_cashback'     => array(
                'type'    => 'text',
                'default' => __( 'Cashback', 'relywp-store-credit-wallet' ),
            ),
            'dash_cashback_show_hero'     => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_cashback_hero_eyebrow'  => array(
                'type'    => 'text',
                'default' => '',
            ),
            'dash_cashback_hero_title'    => array(
                'type'    => 'text',
                'default' => '',
            ),
            'dash_cashback_hero_desc'     => array(
                'type'    => 'textarea',
                'default' => '',
            ),
            'dash_cashback_show_cta'      => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_cashback_hero_cta'      => array(
                'type'    => 'text',
                'default' => '',
            ),
            'dash_cashback_show_stats'    => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_cashback_show_benefits' => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_cashback_show_how'      => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_show_buy'               => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_tab_label_buy'          => array(
                'type'    => 'text',
                'default' => '',
            ),
            'dash_show_vouchers'          => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_tab_label_vouchers'     => array(
                'type'    => 'text',
                'default' => __( 'My Vouchers', 'relywp-store-credit-wallet' ),
            ),
            'dash_show_gift'              => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'dash_tab_label_gift'         => array(
                'type'    => 'text',
                'default' => __( 'Gift Credit', 'relywp-store-credit-wallet' ),
            ),
            'dash_tab_label_history'      => array(
                'type'    => 'text',
                'default' => __( 'History', 'relywp-store-credit-wallet' ),
            ),
        ),
        'emails'            => array(
            'email_on_credit_added'         => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'email_credit_added_subject'    => array(
                'type'    => 'text',
                'default' => $dt( 'credit_added', 'subject' ),
            ),
            'email_credit_added_body'       => array(
                'type'    => 'editor',
                'default' => $dt( 'credit_added', 'body' ),
            ),
            'email_credit_earn_enabled'     => array(
                'type'    => 'checkbox',
                'default' => 0,
            ),
            'email_credit_earn_subject'     => array(
                'type'    => 'text',
                'default' => $dt( 'credit_earn', 'subject' ),
            ),
            'email_credit_earn_body'        => array(
                'type'    => 'editor',
                'default' => $dt( 'credit_earn', 'body' ),
            ),
            'email_credit_topup_enabled'    => array(
                'type'    => 'checkbox',
                'default' => 0,
            ),
            'email_credit_topup_subject'    => array(
                'type'    => 'text',
                'default' => $dt( 'credit_topup', 'subject' ),
            ),
            'email_credit_topup_body'       => array(
                'type'    => 'editor',
                'default' => $dt( 'credit_topup', 'body' ),
            ),
            'email_credit_giftcard_enabled' => array(
                'type'    => 'checkbox',
                'default' => 0,
            ),
            'email_credit_giftcard_subject' => array(
                'type'    => 'text',
                'default' => $dt( 'credit_giftcard', 'subject' ),
            ),
            'email_credit_giftcard_body'    => array(
                'type'    => 'editor',
                'default' => $dt( 'credit_giftcard', 'body' ),
            ),
            'email_credit_refund_enabled'   => array(
                'type'    => 'checkbox',
                'default' => 0,
            ),
            'email_credit_refund_subject'   => array(
                'type'    => 'text',
                'default' => $dt( 'credit_refund', 'subject' ),
            ),
            'email_credit_refund_body'      => array(
                'type'    => 'editor',
                'default' => $dt( 'credit_refund', 'body' ),
            ),
            'email_on_voucher_created'      => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'email_voucher_created_subject' => array(
                'type'    => 'text',
                'default' => $dt( 'voucher_created', 'subject' ),
            ),
            'email_voucher_created_body'    => array(
                'type'    => 'editor',
                'default' => $dt( 'voucher_created', 'body' ),
            ),
            'email_gift_enabled'            => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'email_gift_subject'            => array(
                'type'    => 'text',
                'default' => $dt( 'gift', 'subject' ),
            ),
            'email_gift_body'               => array(
                'type'    => 'editor',
                'default' => $dt( 'gift', 'body' ),
            ),
            'email_gift_balance_enabled'    => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'email_gift_balance_subject'    => array(
                'type'    => 'text',
                'default' => $dt( 'gift_balance', 'subject' ),
            ),
            'email_gift_balance_body'       => array(
                'type'    => 'editor',
                'default' => $dt( 'gift_balance', 'body' ),
            ),
        ),
        'giftcard_products' => array(
            'enable_giftcard_products'     => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'giftcard_default_delivery'    => array(
                'type'    => 'select',
                'default' => 'account',
            ),
            'giftcard_default_expiry_days' => array(
                'type'    => 'number',
                'default' => 0,
            ),
            'giftcard_allow_recipient'     => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'giftcard_allow_message'       => array(
                'type'    => 'checkbox',
                'default' => 1,
            ),
            'giftcard_gift_toggle_label'   => array(
                'type'    => 'text',
                'default' => __( 'Send as a gift to someone else', 'relywp-store-credit-wallet' ),
            ),
            'giftcard_recipient_heading'   => array(
                'type'    => 'text',
                'default' => __( 'Gift details', 'relywp-store-credit-wallet' ),
            ),
        ),
    );
    /**
     * Filter the settings schema.
     *
     * @param array $fields Schema grouped by tab.
     */
    $cached = apply_filters( 'sscp_option_fields', $fields );
    return $cached;
}

/**
 * Build a flat key => default map from the schema.
 *
 * @return array
 */
function sscp_settings_default() {
    // Flat key => default map. Derived purely from the (memoized, request-stable)
    // schema, so this too is cached to keep the many sscp_get_option() reads cheap.
    static $defaults = null;
    if ( null !== $defaults ) {
        return $defaults;
    }
    $defaults = array();
    foreach ( sscp_get_option_fields() as $group => $group_fields ) {
        foreach ( $group_fields as $key => $field ) {
            $defaults[$key] = ( isset( $field['default'] ) ? $field['default'] : '' );
        }
    }
    return $defaults;
}

/**
 * Get the field type for a given setting key from the schema.
 *
 * @param string $key Setting key.
 * @return string
 */
function sscp_get_field_type(  $key  ) {
    foreach ( sscp_get_option_fields() as $group_fields ) {
        if ( isset( $group_fields[$key] ) ) {
            return $group_fields[$key]['type'];
        }
    }
    return 'text';
}

/**
 * Get the default value for a setting key.
 *
 * @param string $key Setting key.
 * @return mixed
 */
function sscp_get_field_default(  $key  ) {
    $defaults = sscp_settings_default();
    return ( isset( $defaults[$key] ) ? $defaults[$key] : '' );
}

/**
 * Allowed select option values, keyed by setting key. Used by the sanitizer
 * and to render dropdowns consistently.
 *
 * @param string $key Setting key.
 * @return array
 */
function sscp_get_select_options(  $key  ) {
    $options = array(
        'credit_delivery_method'    => array(
            'account' => __( 'Account balance', 'relywp-store-credit-wallet' ),
            'voucher' => __( 'Credit voucher', 'relywp-store-credit-wallet' ),
        ),
        'dash_default_tab'          => array(
            'overview' => __( 'Overview', 'relywp-store-credit-wallet' ),
            'cashback' => __( 'Cashback', 'relywp-store-credit-wallet' ),
            'buy'      => __( 'Buy Credit', 'relywp-store-credit-wallet' ),
            'vouchers' => __( 'My Vouchers', 'relywp-store-credit-wallet' ),
            'gift'     => __( 'Gift Credit', 'relywp-store-credit-wallet' ),
            'history'  => __( 'History', 'relywp-store-credit-wallet' ),
        ),
        'earn_purchase_delivery'    => array(
            'account' => __( 'Account balance', 'relywp-store-credit-wallet' ),
            'voucher' => __( 'Credit voucher', 'relywp-store-credit-wallet' ),
        ),
        'earn_purchase_basis'       => array(
            'total'    => __( 'Order total', 'relywp-store-credit-wallet' ),
            'subtotal' => __( 'Order subtotal', 'relywp-store-credit-wallet' ),
        ),
        'earn_purchase_status'      => array(
            'completed'  => __( 'Order completed', 'relywp-store-credit-wallet' ),
            'processing' => __( 'Order processing', 'relywp-store-credit-wallet' ),
        ),
        'voucher_amount_type'       => array(
            'custom' => __( 'Let customers enter their own amount', 'relywp-store-credit-wallet' ),
            'fixed'  => __( 'Offer fixed voucher amounts', 'relywp-store-credit-wallet' ),
        ),
        'refund_credit_delivery'    => array(
            'account' => __( 'Account balance', 'relywp-store-credit-wallet' ),
            'voucher' => __( 'Credit voucher', 'relywp-store-credit-wallet' ),
        ),
        'giftcard_default_delivery' => array(
            'account' => __( 'Account balance', 'relywp-store-credit-wallet' ),
            'voucher' => __( 'Credit voucher', 'relywp-store-credit-wallet' ),
        ),
        'redeem_tool_theme'         => array(
            'default'      => __( 'Default', 'relywp-store-credit-wallet' ),
            'compact'      => __( 'Compact', 'relywp-store-credit-wallet' ),
            'very-compact' => __( 'Very compact', 'relywp-store-credit-wallet' ),
        ),
        'redeem_tool_style'         => array(
            'light' => __( 'Light', 'relywp-store-credit-wallet' ),
            'dark'  => __( 'Dark', 'relywp-store-credit-wallet' ),
        ),
        'voucher_card_template'     => array(
            'classic' => __( 'Classic', 'relywp-store-credit-wallet' ),
            'modern'  => __( 'Modern', 'relywp-store-credit-wallet' ),
            'minimal' => __( 'Minimal', 'relywp-store-credit-wallet' ),
            'festive' => __( 'Festive', 'relywp-store-credit-wallet' ),
            'ticket'  => __( 'Ticket', 'relywp-store-credit-wallet' ),
        ),
        'voucher_card_bg_type'      => array(
            'solid'    => __( 'Solid color', 'relywp-store-credit-wallet' ),
            'gradient' => __( 'Gradient', 'relywp-store-credit-wallet' ),
            'pattern'  => __( 'Pattern', 'relywp-store-credit-wallet' ),
            'image'    => __( 'Custom image', 'relywp-store-credit-wallet' ),
        ),
        'voucher_card_pattern'      => array(
            'dots'     => __( 'Dots', 'relywp-store-credit-wallet' ),
            'grid'     => __( 'Grid', 'relywp-store-credit-wallet' ),
            'lines'    => __( 'Diagonal lines', 'relywp-store-credit-wallet' ),
            'chevron'  => __( 'Chevron', 'relywp-store-credit-wallet' ),
            'confetti' => __( 'Confetti', 'relywp-store-credit-wallet' ),
        ),
        'voucher_card_amount_pos'   => array(
            'top-left'     => __( 'Top left', 'relywp-store-credit-wallet' ),
            'top-right'    => __( 'Top right', 'relywp-store-credit-wallet' ),
            'center'       => __( 'Center', 'relywp-store-credit-wallet' ),
            'bottom-left'  => __( 'Bottom left', 'relywp-store-credit-wallet' ),
            'bottom-right' => __( 'Bottom right', 'relywp-store-credit-wallet' ),
        ),
        'voucher_card_code_pos'     => array(
            'top-left'     => __( 'Top left', 'relywp-store-credit-wallet' ),
            'top-right'    => __( 'Top right', 'relywp-store-credit-wallet' ),
            'center'       => __( 'Center', 'relywp-store-credit-wallet' ),
            'bottom-left'  => __( 'Bottom left', 'relywp-store-credit-wallet' ),
            'bottom-right' => __( 'Bottom right', 'relywp-store-credit-wallet' ),
        ),
        'voucher_card_logo_pos'     => array(
            'top-left'     => __( 'Top left', 'relywp-store-credit-wallet' ),
            'top-right'    => __( 'Top right', 'relywp-store-credit-wallet' ),
            'center'       => __( 'Center', 'relywp-store-credit-wallet' ),
            'bottom-left'  => __( 'Bottom left', 'relywp-store-credit-wallet' ),
            'bottom-right' => __( 'Bottom right', 'relywp-store-credit-wallet' ),
        ),
    );
    return ( isset( $options[$key] ) ? $options[$key] : array() );
}

/**
 * Enqueue WP color picker + media on the settings screen (helper).
 */
function sscp_enqueue_admin_settings_scripts() {
    wp_enqueue_style( 'wp-color-picker' );
    wp_enqueue_script( 'wp-color-picker' );
}
