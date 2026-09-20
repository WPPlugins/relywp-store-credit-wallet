<?php
/**
 * Shortcodes for displaying store credit.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * [sscp_balance] - outputs the current user's available store credit.
 *
 * @param array $atts Shortcode attributes.
 * @return string
 */
function sscp_shortcode_balance( $atts ) {
	$atts = shortcode_atts( array(
		'type' => 'total', // total|account|voucher.
	), $atts, 'sscp_balance' );

	if ( ! is_user_logged_in() ) {
		return '';
	}

	$user_id = get_current_user_id();

	switch ( $atts['type'] ) {
		case 'account':
			$amount = sscp_get_balance( $user_id );
			break;
		case 'voucher':
			$amount = sscp_get_total_voucher_credit( $user_id );
			break;
		case 'total':
		default:
			$amount = sscp_get_total_available_credit( $user_id );
			break;
	}

	return '<span class="sscp-balance-shortcode">' . wp_kses_post( sscp_format_credit( $amount ) ) . '</span>';
}
add_shortcode( 'sscp_balance', 'sscp_shortcode_balance' );

/**
 * [sscp_credit_history] - outputs a simple history table for the current user.
 *
 * @param array $atts Shortcode attributes.
 * @return string
 */
function sscp_shortcode_history( $atts ) {
	$atts = shortcode_atts( array(
		'rows' => 10,
	), $atts, 'sscp_credit_history' );

	if ( ! is_user_logged_in() ) {
		return '';
	}

	$log = sscp_get_user_log( get_current_user_id(), absint( $atts['rows'] ) );
	if ( empty( $log ) ) {
		return '<p>' . esc_html__( 'No store credit activity yet.', 'relywp-store-credit-wallet' ) . '</p>';
	}

	ob_start();
	?>
	<table class="sscp-history-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Date', 'relywp-store-credit-wallet' ); ?></th>
				<th><?php esc_html_e( 'Description', 'relywp-store-credit-wallet' ); ?></th>
				<th><?php esc_html_e( 'Amount', 'relywp-store-credit-wallet' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $log as $entry ) : ?>
				<?php $amount = (float) $entry->amount; ?>
				<tr>
					<td><?php echo esc_html( mysql2date( get_option( 'date_format' ), $entry->created_at ) ); ?></td>
					<td><?php echo esc_html( $entry->note ); ?></td>
					<td><?php echo ( $amount >= 0 ? '+' : '' ) . wp_kses_post( sscp_format_credit( $amount ) ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
	return ob_get_clean();
}
add_shortcode( 'sscp_credit_history', 'sscp_shortcode_history' );

/* -------------------------------------------------------------------------
 * [sscp_balance_check] - public voucher balance lookup (no login required)
 * ---------------------------------------------------------------------- */

/**
 * The client IP used to rate-limit balance-check lookups.
 *
 * Uses REMOTE_ADDR only: forwarded headers (X-Forwarded-For) are trivially
 * spoofable, which would let an attacker sidestep the rate limit entirely.
 *
 * @return string
 */
function sscp_balance_check_client_ip() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	return $ip ? $ip : '0.0.0.0';
}

/**
 * Whether the current visitor may perform another balance-check lookup, and
 * record the attempt if so.
 *
 * Because the balance-check form is public and unauthenticated, it is a natural
 * target for scripted enumeration of voucher codes. A short per-IP transient
 * window caps how many codes a single client can probe. Both the number of
 * attempts and the window length are filterable for unusual hosting setups
 * (e.g. many legitimate users sharing one proxy IP).
 *
 * @return bool True when the lookup is allowed (and has been counted).
 */
function sscp_balance_check_rate_ok() {
	$limit  = (int) apply_filters( 'sscp_balance_check_rate_limit', 15 );
	$window = (int) apply_filters( 'sscp_balance_check_rate_window', 5 * MINUTE_IN_SECONDS );

	if ( $limit <= 0 ) {
		return true; // Rate limiting disabled via filter.
	}

	$key   = 'sscp_bc_rl_' . md5( sscp_balance_check_client_ip() );
	$count = (int) get_transient( $key );

	if ( $count >= $limit ) {
		return false;
	}

	set_transient( $key, $count + 1, $window );
	return true;
}

/**
 * Human-readable label and CSS modifier for a voucher status.
 *
 * @param string $status active|used|expired|cancelled.
 * @return array { label, modifier, message }
 */
function sscp_balance_check_status_meta( $status ) {
	switch ( $status ) {
		case 'used':
			return array(
				'label'   => __( 'Fully redeemed', 'relywp-store-credit-wallet' ),
				'modifier' => 'used',
				'message' => __( 'This voucher has been used in full and has no balance left.', 'relywp-store-credit-wallet' ),
			);
		case 'expired':
			return array(
				'label'   => __( 'Expired', 'relywp-store-credit-wallet' ),
				'modifier' => 'expired',
				'message' => __( 'This voucher has expired and can no longer be redeemed.', 'relywp-store-credit-wallet' ),
			);
		case 'cancelled':
			return array(
				'label'   => __( 'Cancelled', 'relywp-store-credit-wallet' ),
				'modifier' => 'cancelled',
				'message' => __( 'This voucher has been cancelled and can no longer be redeemed.', 'relywp-store-credit-wallet' ),
			);
		case 'active':
		default:
			return array(
				'label'   => __( 'Active', 'relywp-store-credit-wallet' ),
				'modifier' => 'active',
				'message' => __( 'This voucher is active and ready to use at checkout.', 'relywp-store-credit-wallet' ),
			);
	}
}

/**
 * [sscp_balance_check] - a public form that shows a voucher's remaining balance.
 *
 * Lets a gift recipient (who may not have an account) check the balance and
 * status of a credit voucher by entering its code. The lookup is read-only and
 * reveals only the balance, status and expiry - never the owner's identity - so
 * no nonce is needed; abuse is limited by a per-IP rate limit instead.
 *
 * @param array $atts Shortcode attributes: title|description|button|placeholder.
 * @return string
 */
function sscp_shortcode_balance_check( $atts ) {
	$atts = shortcode_atts(
		array(
			'title'       => __( 'Check your voucher balance', 'relywp-store-credit-wallet' ),
			'description' => __( 'Enter your voucher code below to see its remaining balance.', 'relywp-store-credit-wallet' ),
			'button'      => __( 'Check balance', 'relywp-store-credit-wallet' ),
			'placeholder' => __( 'Enter voucher code', 'relywp-store-credit-wallet' ),
		),
		$atts,
		'sscp_balance_check'
	);

	// Enqueue from the shortcode itself as well as from wp_enqueue_scripts: the
	// post-content scan cannot see the shortcode in a widget, a template part, a
	// synced pattern or a block-theme template. Styles enqueued this late are
	// printed in the footer, which is fine for this form.
	sscp_enqueue_balance_check_assets();

	// The submitted code. This is a read-only balance lookup that changes nothing and
	// is rate limited below, so the form deliberately carries no nonce - see the docblock.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only voucher balance lookup, rate limited; nothing is modified.
	$submitted = isset( $_POST['sscp_bc_code'] ) ? sanitize_text_field( wp_unslash( $_POST['sscp_bc_code'] ) ) : '';
	$submitted = trim( $submitted );

	$result = null; // One of: notfound|toomany|empty|WP voucher object.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Same read-only lookup as above.
	if ( isset( $_POST['sscp_bc_code'] ) ) {
		if ( '' === $submitted ) {
			$result = 'empty';
		} elseif ( ! sscp_balance_check_rate_ok() ) {
			$result = 'toomany';
		} else {
			$voucher = sscp_get_voucher( $submitted );
			$result  = $voucher ? $voucher : 'notfound';
		}
	}

	ob_start();
	?>
	<div class="sscp-balance-check">
		<?php if ( $atts['title'] ) : ?>
			<h3 class="sscp-balance-check__title"><?php echo esc_html( $atts['title'] ); ?></h3>
		<?php endif; ?>
		<?php if ( $atts['description'] ) : ?>
			<p class="sscp-balance-check__desc"><?php echo esc_html( $atts['description'] ); ?></p>
		<?php endif; ?>

		<form class="sscp-balance-check__form" method="post" action="">
			<label class="screen-reader-text" for="sscp-bc-code"><?php echo esc_html( $atts['placeholder'] ); ?></label>
			<input
				type="text"
				name="sscp_bc_code"
				id="sscp-bc-code"
				class="sscp-balance-check__input"
				value="<?php echo esc_attr( $submitted ); ?>"
				placeholder="<?php echo esc_attr( $atts['placeholder'] ); ?>"
				autocomplete="off"
				spellcheck="false"
				required
			/>
			<button type="submit" class="sscp-btn-primary sscp-balance-check__button"><?php echo esc_html( $atts['button'] ); ?></button>
		</form>

		<?php if ( null !== $result ) : ?>
			<?php if ( 'empty' === $result ) : ?>
				<div class="sscp-balance-check__result sscp-balance-check__result--error">
					<p><?php esc_html_e( 'Please enter a voucher code.', 'relywp-store-credit-wallet' ); ?></p>
				</div>
			<?php elseif ( 'toomany' === $result ) : ?>
				<div class="sscp-balance-check__result sscp-balance-check__result--error">
					<p><?php esc_html_e( 'Too many attempts. Please wait a few minutes and try again.', 'relywp-store-credit-wallet' ); ?></p>
				</div>
			<?php elseif ( 'notfound' === $result ) : ?>
				<div class="sscp-balance-check__result sscp-balance-check__result--error">
					<p>
						<?php
						printf(
							/* translators: %s: the voucher code that was entered. */
							esc_html__( 'We couldn’t find a voucher with the code “%s”. Please check the code and try again.', 'relywp-store-credit-wallet' ),
							esc_html( $submitted )
						);
						?>
					</p>
				</div>
			<?php else : ?>
				<?php
				$status_meta   = sscp_balance_check_status_meta( $result->status );
				$is_active     = 'active' === $result->status;
				$expires_text  = $result->date_expires
					? mysql2date( get_option( 'date_format' ), $result->date_expires )
					: __( 'Never', 'relywp-store-credit-wallet' );
				?>
				<div class="sscp-balance-check__result sscp-balance-check__result--<?php echo esc_attr( $status_meta['modifier'] ); ?>">
					<div class="sscp-balance-check__result-head">
						<span class="sscp-balance-check__code"><?php echo esc_html( strtoupper( $result->code ) ); ?></span>
						<span class="sscp-balance-check__status sscp-balance-check__status--<?php echo esc_attr( $status_meta['modifier'] ); ?>"><?php echo esc_html( $status_meta['label'] ); ?></span>
					</div>

					<div class="sscp-balance-check__amount-row">
						<span class="sscp-balance-check__amount-label">
							<?php echo $is_active ? esc_html__( 'Remaining balance', 'relywp-store-credit-wallet' ) : esc_html__( 'Balance', 'relywp-store-credit-wallet' ); ?>
						</span>
						<span class="sscp-balance-check__amount"><?php echo wp_kses_post( sscp_format_credit( $result->remaining_amount ) ); ?></span>
					</div>

					<p class="sscp-balance-check__message"><?php echo esc_html( $status_meta['message'] ); ?></p>

					<ul class="sscp-balance-check__meta">
						<?php if ( (float) $result->initial_amount > 0 ) : ?>
							<li>
								<span><?php esc_html_e( 'Original value', 'relywp-store-credit-wallet' ); ?></span>
								<strong><?php echo wp_kses_post( sscp_format_credit( $result->initial_amount ) ); ?></strong>
							</li>
						<?php endif; ?>
						<li>
							<span><?php esc_html_e( 'Expires', 'relywp-store-credit-wallet' ); ?></span>
							<strong><?php echo esc_html( $expires_text ); ?></strong>
						</li>
					</ul>
				</div>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<?php
	return ob_get_clean();
}
add_shortcode( 'sscp_balance_check', 'sscp_shortcode_balance_check' );

/**
 * Load the frontend stylesheet used by the balance-check form.
 *
 * The main frontend styles are only enqueued on cart/checkout/account/top-up
 * pages (see sscp_enqueue_frontend_assets()), so a balance-check shortcode
 * placed on an arbitrary page would otherwise be unstyled.
 *
 * Safe to call more than once - if the handle is already queued the accent
 * colours have been added with it, and appending them again would duplicate the
 * inline style.
 */
function sscp_enqueue_balance_check_assets() {
	if ( wp_style_is( 'sscp-store-credit', 'enqueued' ) || wp_style_is( 'sscp-store-credit', 'done' ) ) {
		return;
	}

	wp_enqueue_style( 'sscp-store-credit', SSCP_PLUGIN_URL . 'assets/css/store-credit.css', array(), SSCP_VERSION );

	// Mirror the accent colours applied to the redemption tool so the form is on-brand.
	// sanitize_hex_color() rather than esc_attr(): this is a CSS declaration, and
	// esc_attr() would leave `;` and `}` intact.
	$primary   = sanitize_hex_color( (string) sscp_get_option( 'redeem_tool_primary' ) );
	$secondary = sanitize_hex_color( (string) sscp_get_option( 'redeem_tool_secondary' ) );
	if ( $primary && $secondary ) {
		wp_add_inline_style(
			'sscp-store-credit',
			sprintf( ':root{--sscp-primary:%s;--sscp-secondary:%s;}', $primary, $secondary )
		);
	}
}

/**
 * Enqueue the balance-check styles in the head when the shortcode is in the
 * main post content.
 *
 * The shortcode calls sscp_enqueue_balance_check_assets() itself as well, which
 * covers widgets, template parts, synced patterns and block-theme templates -
 * places this content scan cannot see. That path prints the stylesheet in the
 * footer, so keep this early path for the common case.
 */
function sscp_maybe_enqueue_balance_check_assets() {
	$post = get_post();
	if ( ! $post instanceof WP_Post || ! has_shortcode( $post->post_content, 'sscp_balance_check' ) ) {
		return;
	}

	sscp_enqueue_balance_check_assets();
}
add_action( 'wp_enqueue_scripts', 'sscp_maybe_enqueue_balance_check_assets' );
