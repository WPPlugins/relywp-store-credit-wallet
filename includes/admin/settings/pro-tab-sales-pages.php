<?php
/**
 * Sales pages shown for PRO-only tabs in the free version.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The PRO promotion message, or an empty string when no promotion is running.
 *
 * The code itself is a placeholder rather than part of the translatable string,
 * so translators are never asked to translate it.
 *
 * @return string
 */
function sscp_pro_promo_text() {
	$code = 'LAUNCH50';
	if ( '' === $code ) {
		return '';
	}

	$discount = '50%';

	/* translators: %1$s: discount amount, e.g. 50%. %2$s: discount code. */
	$text = sprintf( __( 'Get %1$s off with code: %2$s', 'relywp-store-credit-wallet' ), $discount, $code );

	return (string) apply_filters( 'sscp_pro_promo_text', $text, $code, $discount );
}

/**
 * Label for an upgrade button: the current promotion, or a plain upgrade prompt.
 *
 * @return string
 */
function sscp_pro_upgrade_cta_label() {
	$promo = sscp_pro_promo_text();

	return '' !== $promo ? $promo : __( 'Upgrade to PRO', 'relywp-store-credit-wallet' );
}

/**
 * Render the common upgrade CTA footer block.
 */
function sscp_pro_sales_page_cta() {
	$upgrade_url = 'https://relywp.com/plugins/simple-store-credit-woocommerce/#pricing';
	?>
	<div class="sscp-pro-sales-cta">
		<div class="sscp-pro-sales-cta-text">
			<strong><?php esc_html_e( 'Ready to unlock this feature?', 'relywp-store-credit-wallet' ); ?></strong>
			<p>
				<?php esc_html_e( 'Upgrade to PRO and unlock every feature, with a free 7 day trial.', 'relywp-store-credit-wallet' ); ?>
				<?php echo esc_html( sscp_pro_promo_text() ); ?>
			</p>
		</div>
		<a href="<?php echo esc_url( $upgrade_url ); ?>" target="_blank" rel="noopener" class="button button-primary button-hero sscp-upgrade-btn">
			<?php esc_html_e( 'Start Free 7 Day Trial', 'relywp-store-credit-wallet' ); ?>
		</a>
	</div>
	<?php
}

/**
 * Render a single feature highlight card.
 *
 * @param string $icon  Dashicons class name without the 'dashicons-' prefix.
 * @param string $title Card heading (already escaped).
 * @param string $body  Card body text (already escaped).
 */
function sscp_pro_sales_feature_card( $icon, $title, $body ) {
	?>
	<div class="sscp-pro-sales-feature">
		<span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
		<div>
			<strong><?php echo esc_html( $title ); ?></strong>
			<p><?php echo esc_html( $body ); ?></p>
		</div>
	</div>
	<?php
}

/**
 * Render a PRO feature sales page hero banner.
 *
 * @param string $icon  Emoji shown in the hero.
 * @param string $title Feature title (already escaped).
 * @param string $intro Intro text (already escaped).
 */
function sscp_pro_sales_page_hero( $icon, $title, $intro ) {
	?>
	<div class="sscp-pro-sales-hero">
		<div class="sscp-pro-sales-hero-icon" aria-hidden="true"><?php echo esc_html( $icon ); ?></div>
		<div class="sscp-pro-sales-hero-content">
			<h2><?php echo esc_html( $title ); ?> <span class="sscp-pro-badge-inline">PRO</span></h2>
			<p><?php echo esc_html( $intro ); ?></p>
		</div>
	</div>
	<?php
}

/**
 * Conditional rules sales page.
 */
function sscp_pro_sales_page_conditional_rules() {
	?>
	<div class="sscp-pro-sales-page">

		<?php
		sscp_pro_sales_page_hero(
			'🎯',
			esc_html__( 'Conditional Rules', 'relywp-store-credit-wallet' ),
			esc_html__( 'Fine-tune exactly when and how much store credit is earned with powerful conditional rules based on what is in the cart, who the customer is, or how they shop.', 'relywp-store-credit-wallet' )
		);
		?>

		<div class="sscp-pro-sales-features">
			<?php
			sscp_pro_sales_feature_card( 'controls-repeat', esc_html__( 'Credit Multipliers', 'relywp-store-credit-wallet' ), esc_html__( 'Earn more or less cashback credit for certain users, products, categories, tags, and more.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'filter', esc_html__( 'Redemption Rules', 'relywp-store-credit-wallet' ), esc_html__( 'Control credit redemption based on users, products, categories, tags, and order conditions.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'hidden', esc_html__( 'Exclude Items', 'relywp-store-credit-wallet' ), esc_html__( 'Exclude sale items or specific products from earning cashback credit.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'editor-ul', esc_html__( 'Order Conditions', 'relywp-store-credit-wallet' ), esc_html__( 'Apply minimum and maximum order value conditions to any rule.', 'relywp-store-credit-wallet' ) );
			?>
		</div>

		<?php sscp_pro_sales_page_cta(); ?>

	</div>
	<?php
}

/**
 * Credit expiry sales page.
 */
function sscp_pro_sales_page_expiry() {
	?>
	<div class="sscp-pro-sales-page">

		<?php
		sscp_pro_sales_page_hero(
			'⏳',
			esc_html__( 'Credit Expiry', 'relywp-store-credit-wallet' ),
			esc_html__( 'Encourage customers to spend their credit by setting it to expire after a period of time, with reminder emails to nudge them along.', 'relywp-store-credit-wallet' )
		);
		?>

		<div class="sscp-pro-sales-features">
			<?php
			sscp_pro_sales_feature_card( 'clock', esc_html__( 'Automatic Expiry', 'relywp-store-credit-wallet' ), esc_html__( 'Automatically expire unused store credit after a set number of days.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'email', esc_html__( 'Reminder Emails', 'relywp-store-credit-wallet' ), esc_html__( 'Send reminder emails before a customer\'s credit is due to expire.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'tag', esc_html__( 'Per-Voucher Dates', 'relywp-store-credit-wallet' ), esc_html__( 'Set individual expiry dates on credit vouchers for precise control.', 'relywp-store-credit-wallet' ) );
			?>
		</div>

		<?php sscp_pro_sales_page_cta(); ?>

	</div>
	<?php
}

/**
 * Gifting sales page.
 */
function sscp_pro_sales_page_gifting() {
	?>
	<div class="sscp-pro-sales-page">

		<?php
		sscp_pro_sales_page_hero(
			'🎁',
			esc_html__( 'Gifting', 'relywp-store-credit-wallet' ),
			esc_html__( 'Let customers send store credit to friends and family as a thoughtful gift, complete with personalised messages and branded emails.', 'relywp-store-credit-wallet' )
		);
		?>

		<div class="sscp-pro-sales-features">
			<?php
			sscp_pro_sales_feature_card( 'cart', esc_html__( 'Gift at Checkout', 'relywp-store-credit-wallet' ), esc_html__( 'Let customers buy store credit as a gift for someone else.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'money-alt', esc_html__( 'Gift from Balance', 'relywp-store-credit-wallet' ), esc_html__( 'Gift credit straight from an existing account balance.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'tickets-alt', esc_html__( 'Send a Voucher', 'relywp-store-credit-wallet' ), esc_html__( 'Send an existing credit voucher to another person.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'email', esc_html__( 'Branded Delivery', 'relywp-store-credit-wallet' ), esc_html__( 'Personalised gift messages and branded delivery emails.', 'relywp-store-credit-wallet' ) );
			?>
		</div>

		<?php sscp_pro_sales_page_cta(); ?>

	</div>
	<?php
}

/**
 * Subscriptions sales page.
 */
function sscp_pro_sales_page_subscriptions() {
	?>
	<div class="sscp-pro-sales-page">

		<?php
		sscp_pro_sales_page_hero(
			'🔁',
			esc_html__( 'Subscriptions', 'relywp-store-credit-wallet' ),
			esc_html__( 'Connect store credit to WooCommerce Subscriptions: customers can pay for subscriptions from their balance, put credit towards renewals, and buy memberships that top up their credit every month.', 'relywp-store-credit-wallet' )
		);
		?>

		<div class="sscp-pro-sales-features">
			<?php
			sscp_pro_sales_feature_card( 'update', esc_html__( 'Pay Renewals from the Balance', 'relywp-store-credit-wallet' ), esc_html__( 'Customers choose store credit as a subscription payment method and every renewal is charged to their balance automatically.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'money-alt', esc_html__( 'Credit Towards Renewals', 'relywp-store-credit-wallet' ), esc_html__( 'Use the balance to pay part or all of each renewal, with only the remainder charged to the card.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'groups', esc_html__( 'Credit Memberships', 'relywp-store-credit-wallet' ), esc_html__( 'Sell subscriptions that add store credit to the customer\'s balance on every payment.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'email', esc_html__( 'Renewal Emails', 'relywp-store-credit-wallet' ), esc_html__( 'Low-balance reminders before a renewal, plus emails when credit pays for a renewal or a renewal fails.', 'relywp-store-credit-wallet' ) );
			?>
		</div>

		<?php sscp_pro_sales_page_cta(); ?>

	</div>
	<?php
}

/**
 * Cashback sales page.
 */
function sscp_pro_sales_page_cashback() {
	?>
	<div class="sscp-pro-sales-page">

		<?php
		sscp_pro_sales_page_hero(
			'💰',
			esc_html__( 'Cashback on Purchases', 'relywp-store-credit-wallet' ),
			esc_html__( 'Reward customers with cashback - a percentage of every order automatically returned as store credit.', 'relywp-store-credit-wallet' )
		);
		?>

		<div class="sscp-pro-sales-features">
			<?php
			sscp_pro_sales_feature_card( 'money-alt', esc_html__( 'Percentage Back', 'relywp-store-credit-wallet' ), esc_html__( 'Give a percentage of every order back as store credit.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'calculator', esc_html__( 'Flexible Basis', 'relywp-store-credit-wallet' ), esc_html__( 'Calculate cashback from the subtotal or the full order total.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'hidden', esc_html__( 'Exclude Tax & Shipping', 'relywp-store-credit-wallet' ), esc_html__( 'Exclude tax and shipping from the cashback calculation.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'chart-bar', esc_html__( 'Caps & Thresholds', 'relywp-store-credit-wallet' ), esc_html__( 'Cap cashback per order and set minimum order thresholds.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'undo', esc_html__( 'Refund Protection', 'relywp-store-credit-wallet' ), esc_html__( 'Automatically reverse cashback on refunds or cancellations.', 'relywp-store-credit-wallet' ) );
			?>
		</div>

		<?php sscp_pro_sales_page_cta(); ?>

	</div>
	<?php
}

/**
 * Bulk credit discounts sales page.
 */
function sscp_pro_sales_page_bulk_discount() {
	?>
	<div class="sscp-pro-sales-page">

		<?php
		sscp_pro_sales_page_hero(
			'🏷️',
			esc_html__( 'Credit Discounts', 'relywp-store-credit-wallet' ),
			esc_html__( 'Encourage bigger top-ups by rewarding customers with a discount when they buy more store credit at once.', 'relywp-store-credit-wallet' )
		);
		?>

		<div class="sscp-pro-sales-features">
			<?php
			sscp_pro_sales_feature_card( 'editor-ol', esc_html__( 'Discount Tiers', 'relywp-store-credit-wallet' ), esc_html__( 'Create as many spend-based discount tiers as you need.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'tag', esc_html__( 'Percentage or Fixed', 'relywp-store-credit-wallet' ), esc_html__( 'Offer a percentage or a fixed amount off the purchase price.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'money-alt', esc_html__( 'Full Credit Value', 'relywp-store-credit-wallet' ), esc_html__( 'Customers receive the full credit value while paying less.', 'relywp-store-credit-wallet' ) );
			sscp_pro_sales_feature_card( 'megaphone', esc_html__( 'Live Savings Nudge', 'relywp-store-credit-wallet' ), esc_html__( 'A live savings message nudges customers towards the next tier.', 'relywp-store-credit-wallet' ) );
			?>
		</div>

		<?php sscp_pro_sales_page_cta(); ?>

	</div>
	<?php
}


