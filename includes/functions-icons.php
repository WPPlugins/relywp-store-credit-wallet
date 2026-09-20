<?php
/**
 * Inline SVG icons for front-end output.
 *
 * Custom icons bundled with the plugin (assets/icons/*.svg) are used instead
 * of emoji so the credit dashboard renders consistently on sites and devices
 * where emoji are disabled or unavailable.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Allowed SVG elements/attributes for inline icon output.
 *
 * @return array
 */
function sscp_icon_kses_allowed() {
	$shape_attrs = array(
		'fill'            => true,
		'stroke'          => true,
		'stroke-width'    => true,
		'stroke-linecap'  => true,
		'stroke-linejoin' => true,
	);

	return array(
		'svg'      => array_merge(
			$shape_attrs,
			array(
				'class'       => true,
				'xmlns'       => true,
				'viewbox'     => true,
				'width'       => true,
				'height'      => true,
				'aria-hidden' => true,
				'focusable'   => true,
				'role'        => true,
			)
		),
		'path'     => array_merge( $shape_attrs, array( 'd' => true ) ),
		'circle'   => array_merge(
			$shape_attrs,
			array(
				'cx' => true,
				'cy' => true,
				'r'  => true,
			)
		),
		'rect'     => array_merge(
			$shape_attrs,
			array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
				'ry'     => true,
			)
		),
		'line'     => array_merge(
			$shape_attrs,
			array(
				'x1' => true,
				'y1' => true,
				'x2' => true,
				'y2' => true,
			)
		),
		'polyline' => array_merge( $shape_attrs, array( 'points' => true ) ),
		'polygon'  => array_merge( $shape_attrs, array( 'points' => true ) ),
	);
}

/**
 * Return the sanitized inline markup for a bundled SVG icon.
 *
 * @param string $name Icon file name without extension, e.g. 'bag'.
 * @return string Sanitized <svg> markup, or '' when the icon does not exist.
 */
function sscp_get_icon( $name ) {
	static $cache = array();

	$name = (string) $name;

	if ( isset( $cache[ $name ] ) ) {
		return $cache[ $name ];
	}

	if ( ! preg_match( '/^[a-z0-9-]+$/', $name ) ) {
		return '';
	}

	$file = SSCP_PLUGIN_PATH . 'assets/icons/' . $name . '.svg';
	if ( ! file_exists( $file ) ) {
		$cache[ $name ] = '';
		return '';
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local bundled file.
	$svg = (string) file_get_contents( $file );
	$svg = preg_replace( '/\s+/', ' ', trim( $svg ) );
	$svg = str_replace(
		'<svg ',
		'<svg class="sscp-icon sscp-icon-' . esc_attr( $name ) . '" aria-hidden="true" focusable="false" ',
		$svg
	);

	$cache[ $name ] = wp_kses( $svg, sscp_icon_kses_allowed() );

	return $cache[ $name ];
}

/**
 * Icon markup for a value that may be an icon slug or plain text.
 *
 * Slugs matching a bundled icon render as inline SVG; anything else (e.g. an
 * emoji supplied through a filter) is escaped and returned as-is so existing
 * customisations keep working.
 *
 * @param string $icon Icon slug or literal text.
 * @return string Safe markup ready to echo.
 */
function sscp_icon_html( $icon ) {
	$svg = sscp_get_icon( $icon );

	return '' !== $svg ? $svg : esc_html( $icon );
}
