<?php
/**
 * Output escaping helpers.
 *
 * Several parts of the plugin build a block of markup in one function and echo
 * it somewhere else - the credit dashboard panels, the redemption tool, the
 * activity timeline and the inline SVG icons. Every dynamic value inside those
 * blocks is escaped as it is assembled, but the echo itself still has to run
 * through an escaping function so the output is safe no matter how the markup
 * is built in future ("escape late").
 *
 * esc_html() is wrong for that job - it would strip the markup - so those call
 * sites use wp_kses() with the allow-list below, which covers exactly the tags
 * and attributes the plugin renders and nothing else.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Attributes allowed on every element in sscp_kses_allowed_html().
 *
 * WordPress applies its own global attribute list to the tags it allows in post
 * content, but that list predates several of the ARIA attributes the tabbed
 * credit dashboard and the gift modal rely on (aria-selected, aria-modal, the
 * aria-value* trio). Those are added here so wp_kses() does not quietly drop
 * them and leave the panels inaccessible.
 *
 * @param array $attributes Tag-specific attributes to merge on top.
 * @return array Attribute name => true map for wp_kses().
 */
function sscp_kses_global_attributes( $attributes = array() ) {
	$globals = array(
		'aria-atomic'      => true,
		'aria-controls'    => true,
		'aria-current'     => true,
		'aria-describedby' => true,
		'aria-details'     => true,
		'aria-disabled'    => true,
		'aria-expanded'    => true,
		'aria-haspopup'    => true,
		'aria-hidden'      => true,
		'aria-label'       => true,
		'aria-labelledby'  => true,
		'aria-live'        => true,
		'aria-modal'       => true,
		'aria-pressed'     => true,
		'aria-selected'    => true,
		'aria-valuemax'    => true,
		'aria-valuemin'    => true,
		'aria-valuenow'    => true,
		'class'            => true,
		'data-*'           => true,
		'dir'              => true,
		'hidden'           => true,
		'id'               => true,
		'lang'             => true,
		'role'             => true,
		'style'            => true,
		'tabindex'         => true,
		'title'            => true,
	);

	return array_merge( $globals, (array) $attributes );
}

/**
 * The HTML this plugin is allowed to output through wp_kses().
 *
 * Built on top of WordPress' post context, which covers running text but not
 * the form controls the credit dashboard and admin screens render, nor the
 * inline SVG icons, nor the <bdi> wrapper WooCommerce puts around a price.
 *
 * @return array Tag => attributes map for wp_kses().
 */
function sscp_kses_allowed_html() {
	static $allowed = null;

	if ( is_array( $allowed ) ) {
		return $allowed;
	}

	$allowed = wp_kses_allowed_html( 'post' );

	// Form controls - the claim form, the gift forms, the redemption slider and
	// the settings fields all render inputs, and none of these are in the post
	// context.
	$allowed['form'] = array(
		'action'       => true,
		'autocomplete' => true,
		'enctype'      => true,
		'method'       => true,
		'name'         => true,
		'novalidate'   => true,
		'target'       => true,
	);

	$allowed['input'] = array(
		'accept'       => true,
		'autocomplete' => true,
		'checked'      => true,
		'disabled'     => true,
		'inputmode'    => true,
		'list'         => true,
		'max'          => true,
		'maxlength'    => true,
		'min'          => true,
		'multiple'     => true,
		'name'         => true,
		'pattern'      => true,
		'placeholder'  => true,
		'readonly'     => true,
		'required'     => true,
		'size'         => true,
		'spellcheck'   => true,
		'step'         => true,
		'type'         => true,
		'value'        => true,
	);

	$allowed['select'] = array(
		'autocomplete' => true,
		'disabled'     => true,
		'multiple'     => true,
		'name'         => true,
		'required'     => true,
		'size'         => true,
	);

	$allowed['option'] = array(
		'disabled' => true,
		'label'    => true,
		'selected' => true,
		'value'    => true,
	);

	$allowed['optgroup'] = array(
		'disabled' => true,
		'label'    => true,
	);

	$allowed['textarea'] = array(
		'autocomplete' => true,
		'cols'         => true,
		'disabled'     => true,
		'maxlength'    => true,
		'name'         => true,
		'placeholder'  => true,
		'readonly'     => true,
		'required'     => true,
		'rows'         => true,
		'spellcheck'   => true,
	);

	// The post context allows <button> and <label>, but not the attributes the
	// dashboard puts on them.
	$allowed['button'] = array(
		'disabled' => true,
		'form'     => true,
		'name'     => true,
		'type'     => true,
		'value'    => true,
	);

	$allowed['label'] = array(
		'for' => true,
	);

	// wc_price() wraps the formatted amount in <bdi> so the currency symbol
	// stays on the correct side in RTL locales.
	$allowed['bdi'] = array();

	// The post context carries embed and media tags for post content. Nothing
	// this plugin renders needs them, and an allow-list is only worth having if
	// it is no wider than the markup it has to pass.
	foreach ( array( 'applet', 'area', 'audio', 'embed', 'iframe', 'map', 'object', 'param', 'source', 'track', 'video' ) as $tag ) {
		unset( $allowed[ $tag ] );
	}

	// Give every tag the shared global attributes, the ones inherited from the
	// post context included.
	foreach ( $allowed as $tag => $attributes ) {
		if ( is_array( $attributes ) ) {
			$allowed[ $tag ] = sscp_kses_global_attributes( $attributes );
		}
	}

	// Inline SVG icons, on the same allow-list sscp_get_icon() sanitises with.
	foreach ( sscp_icon_kses_allowed() as $tag => $attributes ) {
		$allowed[ $tag ] = sscp_kses_global_attributes( $attributes );
	}

	return $allowed;
}
