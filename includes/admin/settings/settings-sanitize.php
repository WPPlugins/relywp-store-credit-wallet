<?php

/**
 * Settings sanitization.
 *
 * @package RelyWP Store Credit for WooCommerce
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Sanitize a single field value based on its declared type.
 *
 * @param mixed  $value     Raw value.
 * @param string $type      Field type.
 * @param mixed  $default   Default value (used as a fallback for selects).
 * @param string $field_key Setting key (used for select allow-lists & arrays).
 * @return mixed
 */
function sscp_sanitize_field_value(
    $value,
    $type,
    $default = '',
    $field_key = ''
) {
    // A crafted post can send an array (field[]=x) where a scalar is expected;
    // the string sanitizers below would fatal on it or store it as-is. Checkbox,
    // number and float coerce any shape safely, and 'array' expects one.
    if ( !is_scalar( $value ) && in_array( $type, array(
        'select',
        'color',
        'text',
        'textarea',
        'editor',
        'url'
    ), true ) ) {
        return ( in_array( $type, array('select', 'color'), true ) ? $default : '' );
    }
    switch ( $type ) {
        case 'checkbox':
            return ( empty( $value ) ? 0 : 1 );
        case 'number':
            return absint( $value );
        case 'float':
            $value = ( is_string( $value ) ? str_replace( ',', '.', $value ) : $value );
            return round( (float) $value, 4 );
        case 'textarea':
            return sanitize_textarea_field( $value );
        case 'editor':
            return wp_kses_post( $value );
        case 'color':
            $value = sanitize_text_field( $value );
            if ( preg_match( '/^#([A-Fa-f0-9]{6})$/', $value ) ) {
                return $value;
            }
            return $default;
        case 'url':
            return esc_url_raw( trim( (string) $value ) );
        case 'select':
            $allowed = sscp_get_select_options( $field_key );
            if ( !empty( $allowed ) && !array_key_exists( $value, $allowed ) ) {
                return $default;
            }
            return sanitize_text_field( $value );
        case 'array':
            return sscp_sanitize_array_field( $value, $field_key );
        case 'text':
        default:
            return sanitize_text_field( $value );
    }
}

/**
 * Sanitize an array-type setting (currently conditional rules).
 *
 * @param mixed  $value     Raw value.
 * @param string $field_key Setting key.
 * @return array
 */
function sscp_sanitize_array_field(  $value, $field_key = ''  ) {
    if ( !is_array( $value ) ) {
        return array();
    }
    if ( 'conditional_rules' === $field_key ) {
        return sscp_sanitize_conditional_rules( $value );
    }
    if ( 'voucher_fixed_amounts' === $field_key ) {
        return sscp_sanitize_voucher_fixed_amounts( $value );
    }
    if ( 'bulk_topup_discounts' === $field_key ) {
        return sscp_sanitize_bulk_topup_discounts( $value );
    }
    if ( 'credit_expiry_category_days' === $field_key ) {
        // Map of credit source => expiry days (0 = never expires). Only keep keys
        // that are recognised credit categories.
        $clean = array();
        $categories = ( function_exists( 'sscp_fifo_credit_categories' ) ? sscp_fifo_credit_categories() : array() );
        foreach ( $value as $source => $days ) {
            $source = sanitize_key( $source );
            if ( isset( $categories[$source] ) ) {
                $clean[$source] = absint( $days );
            }
        }
        return $clean;
    }
    // Generic recursive sanitize.
    $clean = array();
    foreach ( $value as $k => $v ) {
        $k = sanitize_text_field( $k );
        if ( is_array( $v ) ) {
            $clean[$k] = sscp_sanitize_array_field( $v );
        } else {
            $clean[$k] = sanitize_text_field( $v );
        }
    }
    return $clean;
}

/**
 * Sanitize the fixed voucher purchase amounts repeater.
 *
 * Each row is { value, price }. The credit value must be positive; the sale
 * price is optional (0 = charge full value) and is clamped so it can never
 * exceed the voucher value.
 *
 * @param mixed $value Raw rows.
 * @return array
 */
function sscp_sanitize_voucher_fixed_amounts(  $value  ) {
    $clean = array();
    if ( !is_array( $value ) ) {
        return $clean;
    }
    foreach ( $value as $row ) {
        if ( !is_array( $row ) ) {
            continue;
        }
        $raw_value = ( isset( $row['value'] ) ? str_replace( ',', '.', (string) $row['value'] ) : '' );
        $voucher_value = round( (float) $raw_value, 2 );
        if ( $voucher_value <= 0 ) {
            continue;
        }
        // Per-amount sale pricing is a PRO feature; the free version always
        // charges the full voucher value.
        $sale_price = 0;
        $clean[] = array(
            'value' => $voucher_value,
            'price' => $sale_price,
        );
    }
    return $clean;
}

/**
 * Sanitize the bulk credit discount tiers repeater (PRO).
 *
 * Each row is { threshold, type, value }. The threshold is the minimum credit
 * amount that unlocks the tier; the discount type is either a percentage off
 * the price or a fixed amount off; the value must be positive. Rows are sorted
 * by threshold ascending so tier comparisons are predictable.
 *
 * @param mixed $value Raw rows.
 * @return array
 */
function sscp_sanitize_bulk_topup_discounts(  $value  ) {
    $clean = array();
    if ( !is_array( $value ) ) {
        return $clean;
    }
    foreach ( $value as $row ) {
        if ( !is_array( $row ) ) {
            continue;
        }
        $raw_threshold = ( isset( $row['threshold'] ) ? str_replace( ',', '.', (string) $row['threshold'] ) : '' );
        $raw_value = ( isset( $row['value'] ) ? str_replace( ',', '.', (string) $row['value'] ) : '' );
        $threshold = round( (float) $raw_threshold, 2 );
        if ( $threshold <= 0 ) {
            continue;
        }
        $type = ( isset( $row['type'] ) && 'fixed' === $row['type'] ? 'fixed' : 'percent' );
        $discount = round( (float) $raw_value, 2 );
        if ( $discount <= 0 ) {
            continue;
        }
        // A percentage discount can never exceed 100%.
        if ( 'percent' === $type && $discount > 100 ) {
            $discount = 100;
        }
        $clean[] = array(
            'threshold' => $threshold,
            'type'      => $type,
            'value'     => $discount,
        );
    }
    // Keep tiers ordered from the lowest threshold upward.
    usort( $clean, static function ( $a, $b ) {
        if ( $a['threshold'] === $b['threshold'] ) {
            return 0;
        }
        return ( $a['threshold'] < $b['threshold'] ? -1 : 1 );
    } );
    return $clean;
}

/**
 * Sanitize the conditional rules repeater (PRO).
 *
 * @param array $rules Raw rules.
 * @return array
 */
function sscp_sanitize_conditional_rules(  $rules  ) {
    $clean = array();
    $allowed_contexts = array('earn', 'redeem');
    $allowed_conditions = array(
        'all',
        'product',
        'category',
        'role',
        'customer',
        'subtotal',
        'quantity',
        'payment'
    );
    $allowed_operators = array(
        'include',
        'exclude',
        'gte',
        'lte'
    );
    $allowed_actions = array(
        'set_rate',
        'multiply',
        'bonus',
        'no_earn',
        'block',
        'max_percent',
        'max_amount'
    );
    foreach ( $rules as $rule ) {
        if ( !is_array( $rule ) ) {
            continue;
        }
        $context = ( isset( $rule['context'] ) ? sanitize_key( $rule['context'] ) : 'earn' );
        $condition = ( isset( $rule['condition'] ) ? sanitize_key( $rule['condition'] ) : 'all' );
        $operator = ( isset( $rule['operator'] ) ? sanitize_key( $rule['operator'] ) : 'include' );
        $action = ( isset( $rule['action'] ) ? sanitize_key( $rule['action'] ) : 'set_rate' );
        $values = array();
        if ( isset( $rule['values'] ) ) {
            $values = array_values( array_filter( array_map( 'sanitize_text_field', (array) $rule['values'] ), 'strlen' ) );
        }
        $clean[] = array(
            'label'        => ( isset( $rule['label'] ) ? sanitize_text_field( $rule['label'] ) : '' ),
            'context'      => ( in_array( $context, $allowed_contexts, true ) ? $context : 'earn' ),
            'condition'    => ( in_array( $condition, $allowed_conditions, true ) ? $condition : 'all' ),
            'operator'     => ( in_array( $operator, $allowed_operators, true ) ? $operator : 'include' ),
            'values'       => $values,
            'threshold'    => ( isset( $rule['threshold'] ) ? round( (float) $rule['threshold'], 4 ) : 0 ),
            'action'       => ( in_array( $action, $allowed_actions, true ) ? $action : 'set_rate' ),
            'action_value' => ( isset( $rule['action_value'] ) ? round( (float) $rule['action_value'], 4 ) : 0 ),
        );
    }
    return $clean;
}
