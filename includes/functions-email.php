<?php

/**
 * Email notifications for store credit changes.
 *
 * @package RelyWP Store Credit for WooCommerce
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Wrap message content in the WooCommerce email template when available.
 *
 * @param string $heading Email heading.
 * @param string $body    HTML body content.
 * @return string
 */
function sscp_wrap_email(  $heading, $body  ) {
    if ( function_exists( 'WC' ) && WC()->mailer() ) {
        $mailer = WC()->mailer();
        return $mailer->wrap_message( $heading, $body );
    }
    return '<h2>' . esc_html( $heading ) . '</h2>' . $body;
}

/**
 * Default email headers (HTML).
 *
 * @return array
 */
function sscp_email_headers() {
    return array('Content-Type: text/html; charset=UTF-8');
}

/**
 * Send a templated customer email through the WooCommerce wrapper.
 *
 * @param string $to        Recipient email address.
 * @param string $subject   Rendered subject (plain text).
 * @param string $body_html Rendered HTML body (already tag-replaced).
 * @param string $heading   Optional heading; defaults to the subject.
 * @return bool
 */
function sscp_send_customer_email(
    $to,
    $subject,
    $body_html,
    $heading = ''
) {
    if ( !is_email( $to ) ) {
        return false;
    }
    $heading = ( '' !== $heading ? $heading : $subject );
    $message = sscp_wrap_email( $heading, wpautop( $body_html ) );
    /**
     * Filter the final wrapped HTML message before it is sent.
     *
     * @param string $message   Wrapped HTML.
     * @param string $subject   Email subject.
     * @param string $heading   Email heading.
     * @param string $body_html Raw (unwrapped) body HTML.
     * @param string $to        Recipient.
     */
    $message = apply_filters(
        'sscp_email_wrapped_message',
        $message,
        $subject,
        $heading,
        $body_html,
        $to
    );
    // WooCommerce's sender inlines its email CSS and uses the store's "From" name and address.
    if ( function_exists( 'WC' ) && WC()->mailer() ) {
        return WC()->mailer()->send(
            $to,
            $subject,
            $message,
            sscp_email_headers()
        );
    }
    return wp_mail(
        $to,
        $subject,
        $message,
        sscp_email_headers()
    );
}

/* -------------------------------------------------------------------------
 * Voucher gift-card (email-safe HTML)
 * ---------------------------------------------------------------------- */
/**
 * Build an email-safe HTML version of the voucher gift card.
 *
 * Email clients cannot run JavaScript or reliably render SVG, so the card is
 * rebuilt here as an inline-styled table using the same `voucher_card_*`
 * settings the on-site SVG card uses (colors, title, store name, logo, amount
 * and code). Returns an empty string when the card is disabled or there is no
 * voucher code in the current context.
 *
 * @param string $code       Voucher code.
 * @param mixed  $amount_raw Raw credit amount.
 * @return string HTML, or empty string.
 */
function sscp_voucher_card_email_html(  $code, $amount_raw  ) {
    $code = trim( (string) $code );
    if ( '' === $code || !sscp_option_enabled( 'voucher_card_enabled' ) ) {
        return '';
    }
    $c = sscp_get_voucher_card_settings();
    $amount = wp_strip_all_tags( sscp_format_credit( $amount_raw ) );
    $text_color = $c['textColor'];
    $accent = $c['accentColor'];
    // Sizes are stored as a percentage of the card height; the email card uses
    // the same 300px reference height as the on-site SVG card.
    $amount_pct = ( (float) $c['amountSize'] > 0 ? (float) $c['amountSize'] : 14 );
    $code_pct = ( (float) $c['codeSize'] > 0 ? (float) $c['codeSize'] : 7 );
    $amount_pct = max( 4, min( 30, $amount_pct ) );
    $code_pct = max( 3, min( 16, $code_pct ) );
    $amount_size = (int) round( $amount_pct / 100 * 300 );
    $code_size = (int) round( $code_pct / 100 * 300 );
    // Background: solid or gradient. Patterns fall back to the solid color;
    // a custom image is layered over the color for clients that support it. Each
    // part is escaped where it is printed in the template below.
    $bg_gradient = 'gradient' === $c['bgType'];
    $bg_image = 'image' === $c['bgType'] && !empty( $c['bgImage'] );
    $show_title = !empty( $c['showTitle'] ) && '' !== trim( (string) $c['title'] );
    $show_store = !empty( $c['showStore'] ) && '' !== trim( (string) $c['storeName'] );
    $has_logo = !empty( $c['logo'] );
    ob_start();
    ?>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:18px 0;">
		<tr>
			<td align="center">
				<table role="presentation" width="480" cellpadding="0" cellspacing="0" border="0" style="width:480px;max-width:480px;border-radius:16px;overflow:hidden;background-color:<?php 
    echo esc_attr( $c['bgColor'] );
    ?>;<?php 
    if ( $bg_gradient ) {
        ?>background-image:linear-gradient(135deg,<?php 
        echo esc_attr( $c['bgColor'] );
        ?>,<?php 
        echo esc_attr( $c['bgColor2'] );
        ?>);<?php 
    } elseif ( $bg_image ) {
        ?>background-image:url(<?php 
        echo esc_url( $c['bgImage'] );
        ?>);background-size:cover;background-position:center center;<?php 
    }
    ?>">
					<tr>
						<td style="padding:24px 26px;">
							<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
								<tr>
									<td align="left" valign="middle"><?php 
    if ( $show_title ) {
        ?><span style="font-family:Arial,Helvetica,sans-serif;font-size:20px;font-weight:bold;color:<?php 
        echo esc_attr( $text_color );
        ?>;"><?php 
        echo esc_html( $c['title'] );
        ?></span><?php 
    } else {
        ?>&nbsp;<?php 
    }
    ?></td>
									<td align="right" valign="middle"><?php 
    if ( $has_logo ) {
        ?><img src="<?php 
        echo esc_url( $c['logo'] );
        ?>" alt="<?php 
        echo esc_attr( $c['storeName'] );
        ?>" height="40" style="display:inline-block;max-height:40px;width:auto;border:0;" /><?php 
    } elseif ( $show_store ) {
        ?><span style="font-family:Arial,Helvetica,sans-serif;font-size:13px;font-weight:bold;color:<?php 
        echo esc_attr( $text_color );
        ?>;opacity:0.9;"><?php 
        echo esc_html( $c['storeName'] );
        ?></span><?php 
    }
    ?></td>
								</tr>
							</table>
							<div style="height:36px;line-height:36px;font-size:0;">&nbsp;</div>
							<div style="font-family:Arial,Helvetica,sans-serif;font-size:<?php 
    echo esc_attr( $amount_size );
    ?>px;font-weight:bold;line-height:1;color:<?php 
    echo esc_attr( $accent );
    ?>;"><?php 
    echo esc_html( $amount );
    ?></div>
							<div style="height:16px;line-height:16px;font-size:0;">&nbsp;</div>
							<span style="display:inline-block;background-color:rgba(0,0,0,0.28);color:<?php 
    echo esc_attr( $text_color );
    ?>;font-family:'Courier New',Courier,monospace;font-size:<?php 
    echo esc_attr( $code_size );
    ?>px;font-weight:bold;letter-spacing:1.5px;padding:9px 18px;border-radius:999px;"><?php 
    echo esc_html( $code );
    ?></span>
						</td>
					</tr>
				</table>
			</td>
		</tr>
	</table>
	<?php 
    $html = (string) ob_get_clean();
    // Collapse the template's newlines/indentation so wpautop() (applied when
    // the email is sent) cannot inject stray <br> tags inside the table.
    $html = preg_replace( '/>\\s+</', '><', $html );
    return trim( (string) $html );
}

/* -------------------------------------------------------------------------
 * Merge tags
 * ---------------------------------------------------------------------- */
/**
 * The merge tags available in email templates, mapped to a description.
 *
 * @return array
 */
function sscp_email_merge_tags() {
    $tags = array(
        '{customer_name}'  => __( "The customer's display name", 'relywp-store-credit-wallet' ),
        '{customer_email}' => __( "The customer's email address", 'relywp-store-credit-wallet' ),
        '{amount}'         => __( 'The credit amount for this email', 'relywp-store-credit-wallet' ),
        '{credit_label}'   => __( 'Your store credit label', 'relywp-store-credit-wallet' ),
        '{balance}'        => __( "The customer's current available balance", 'relywp-store-credit-wallet' ),
        '{note}'           => __( 'The note / reason attached to the credit', 'relywp-store-credit-wallet' ),
        '{voucher_code}'   => __( 'The voucher code (voucher & gift emails)', 'relywp-store-credit-wallet' ),
        '{voucher_card}'   => __( 'The voucher gift-card image (voucher & gift emails)', 'relywp-store-credit-wallet' ),
        '{expiry_date}'    => __( 'The expiry date, when one applies', 'relywp-store-credit-wallet' ),
        '{sender_name}'    => __( 'The gift sender (gift email)', 'relywp-store-credit-wallet' ),
        '{gift_message}'   => __( 'The personal gift message (gift email)', 'relywp-store-credit-wallet' ),
        '{account_link}'   => __( 'A ready-made link to the store credit page', 'relywp-store-credit-wallet' ),
        '{account_url}'    => __( 'The store credit account page URL', 'relywp-store-credit-wallet' ),
        '{shop_link}'      => __( 'A ready-made "start shopping" link', 'relywp-store-credit-wallet' ),
        '{shop_url}'       => __( 'The shop page URL', 'relywp-store-credit-wallet' ),
        '{site_name}'      => __( 'Your site name', 'relywp-store-credit-wallet' ),
        '{site_url}'       => __( 'Your site URL', 'relywp-store-credit-wallet' ),
    );
    /**
     * Filter the list of available email merge tags.
     *
     * @param array $tags Tag => description map.
     */
    return apply_filters( 'sscp_email_merge_tags', $tags );
}

/**
 * Build the search/replace map for a given context.
 *
 * @param array $context Any of: customer_name, customer_email, amount, balance,
 *                       note, voucher_code, expiry, sender_name, gift_message.
 * @return array Tag => replacement string.
 */
function sscp_email_build_replacements(  $context = array()  ) {
    $context = wp_parse_args( $context, array(
        'customer_name'  => '',
        'customer_email' => '',
        'amount'         => null,
        'balance'        => null,
        'note'           => '',
        'voucher_code'   => '',
        'expiry'         => '',
        'sender_name'    => '',
        'gift_message'   => '',
    ) );
    $account_url = ( function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( sscp_account_endpoint() ) : home_url( '/' ) );
    $shop_url = ( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ) );
    $expiry_date = '';
    if ( !empty( $context['expiry'] ) ) {
        if ( is_numeric( $context['expiry'] ) ) {
            $expiry_date = date_i18n( get_option( 'date_format' ), (int) $context['expiry'] );
        } elseif ( '0000-00-00 00:00:00' !== $context['expiry'] ) {
            $expiry_date = mysql2date( get_option( 'date_format' ), $context['expiry'] );
        }
    }
    $amount = ( null === $context['amount'] ? '' : sscp_format_credit( $context['amount'] ) );
    $balance = ( null === $context['balance'] ? '' : sscp_format_credit( $context['balance'] ) );
    $account_link = '<a href="' . esc_url( $account_url ) . '">' . esc_html__( 'View your store credit', 'relywp-store-credit-wallet' ) . '</a>';
    $shop_link = '<a href="' . esc_url( $shop_url ) . '">' . esc_html__( 'Start shopping', 'relywp-store-credit-wallet' ) . '</a>';
    $replacements = array(
        '{customer_name}'  => esc_html( $context['customer_name'] ),
        '{customer_email}' => esc_html( $context['customer_email'] ),
        '{amount}'         => wp_kses_post( $amount ),
        '{credit_label}'   => esc_html( sscp_credit_label() ),
        '{balance}'        => wp_kses_post( $balance ),
        '{note}'           => esc_html( $context['note'] ),
        '{voucher_code}'   => esc_html( $context['voucher_code'] ),
        '{voucher_card}'   => sscp_voucher_card_email_html( $context['voucher_code'], $context['amount'] ),
        '{expiry_date}'    => esc_html( $expiry_date ),
        '{sender_name}'    => esc_html( $context['sender_name'] ),
        '{gift_message}'   => esc_html( $context['gift_message'] ),
        '{account_link}'   => $account_link,
        '{account_url}'    => esc_url( $account_url ),
        '{shop_link}'      => $shop_link,
        '{shop_url}'       => esc_url( $shop_url ),
        '{site_name}'      => esc_html( get_bloginfo( 'name' ) ),
        '{site_url}'       => esc_url( home_url( '/' ) ),
    );
    /**
     * Filter the merge-tag replacements for an email.
     *
     * @param array $replacements Tag => value.
     * @param array $context      The source context.
     */
    return apply_filters( 'sscp_email_replacements', $replacements, $context );
}

/**
 * Replace merge tags within a template string.
 *
 * @param string $template     Raw template (subject or body).
 * @param array  $replacements Tag => value map.
 * @param bool   $is_subject   Strip HTML from values (used for subjects).
 * @return string
 */
function sscp_email_render(  $template, $replacements, $is_subject = false  ) {
    $values = array_values( $replacements );
    if ( $is_subject ) {
        // The shared map holds HTML-escaped values (esc_html()/wc_price()); a
        // subject is plain text, so after stripping tags the entities must be
        // decoded or it reads "O&#039;Brien" / "&#36;10.00". Bodies keep the
        // escaped values.
        $values = array_map( function ( $value ) {
            return html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' );
        }, $values );
    }
    return str_replace( array_keys( $replacements ), $values, (string) $template );
}

/* -------------------------------------------------------------------------
 * Email registry & default templates
 * ---------------------------------------------------------------------- */
/**
 * Default subject + body templates for every email, keyed by email id.
 *
 * Also used as schema defaults (see sscp_get_option_fields()).
 *
 * @return array
 */
function sscp_email_default_templates() {
    $account = '<p>{account_link}</p>';
    $templates = array(
        'credit_added'        => array(
            'subject' => __( "You've received {credit_label}", 'relywp-store-credit-wallet' ),
            'body'    => __( "<p>Hi {customer_name},</p>\n<p>Great news! <strong>{amount}</strong> of {credit_label} has been added to your account.</p>\n<p>Your available balance is now <strong>{balance}</strong>.</p>\n", 'relywp-store-credit-wallet' ) . $account,
        ),
        'credit_earn'         => array(
            'subject' => __( 'You earned {credit_label} on your order', 'relywp-store-credit-wallet' ),
            'body'    => __( "<p>Hi {customer_name},</p>\n<p>Thanks for your order! You've earned <strong>{amount}</strong> of {credit_label}.</p>\n<p>Your available balance is now <strong>{balance}</strong>.</p>\n", 'relywp-store-credit-wallet' ) . $account,
        ),
        'credit_topup'        => array(
            'subject' => __( 'Your {credit_label} top-up is ready', 'relywp-store-credit-wallet' ),
            'body'    => __( "<p>Hi {customer_name},</p>\n<p>Your top-up of <strong>{amount}</strong> in {credit_label} has been added to your account.</p>\n<p>Your available balance is now <strong>{balance}</strong>.</p>\n", 'relywp-store-credit-wallet' ) . $account,
        ),
        'credit_giftcard'     => array(
            'subject' => __( 'Your gift card was added as {credit_label}', 'relywp-store-credit-wallet' ),
            'body'    => __( "<p>Hi {customer_name},</p>\n<p>Your gift card worth <strong>{amount}</strong> has been added to your account as {credit_label}.</p>\n<p>Your available balance is now <strong>{balance}</strong>.</p>\n", 'relywp-store-credit-wallet' ) . $account,
        ),
        'credit_refund'       => array(
            'subject' => __( '{credit_label} has been refunded to you', 'relywp-store-credit-wallet' ),
            'body'    => __( "<p>Hi {customer_name},</p>\n<p>We've refunded <strong>{amount}</strong> of {credit_label} to your account.</p>\n<p>Your available balance is now <strong>{balance}</strong>.</p>\n", 'relywp-store-credit-wallet' ) . $account,
        ),
        'voucher_created'     => array(
            'subject' => __( "You've received a {credit_label} voucher", 'relywp-store-credit-wallet' ),
            'body'    => __( "<p>Hi {customer_name},</p>\n<p>You have received a {credit_label} voucher worth <strong>{amount}</strong>.</p>\n{voucher_card}\n<p>Voucher code: <strong>{voucher_code}</strong></p>\n<p>Apply it using the store credit tool at checkout.</p>\n", 'relywp-store-credit-wallet' ) . $account,
        ),
        'gift'                => array(
            'subject' => __( '{sender_name} sent you {credit_label}', 'relywp-store-credit-wallet' ),
            'body'    => __( "<p>Good news! <strong>{sender_name}</strong> has sent you <strong>{amount}</strong> in {credit_label}.</p>\n<blockquote>{gift_message}</blockquote>\n{voucher_card}\n<p>Your voucher code: <strong>{voucher_code}</strong></p>\n<p>Enter the code in the store credit tool at checkout to spend it.</p>\n<p>{shop_link}</p>", 'relywp-store-credit-wallet' ),
        ),
        'gift_balance'        => array(
            'subject' => __( '{sender_name} sent you {credit_label}', 'relywp-store-credit-wallet' ),
            'body'    => __( "<p>Hi {customer_name},</p>\n<p>Good news! <strong>{sender_name}</strong> has sent you <strong>{amount}</strong> in {credit_label}, added straight to your account.</p>\n<blockquote>{gift_message}</blockquote>\n<p>Your available balance is now <strong>{balance}</strong>.</p>\n", 'relywp-store-credit-wallet' ) . $account,
        ),
        'expiry'              => array(
            'subject' => __( 'Your {credit_label} is expiring soon', 'relywp-store-credit-wallet' ),
            'body'    => __( "<p>Hi {customer_name},</p>\n<p>You have <strong>{balance}</strong> of {credit_label} that will expire on <strong>{expiry_date}</strong>.</p>\n<p>Make sure you use it before then!</p>\n", 'relywp-store-credit-wallet' ) . $account,
        ),
        'subs_renewal_credit' => array(
            'subject' => __( '{credit_label} was used for your subscription renewal', 'relywp-store-credit-wallet' ),
            'body'    => __( "<p>Hi {customer_name},</p>\n<p>We used <strong>{amount}</strong> of your {credit_label} to pay for your subscription renewal (order #{order_number}).</p>\n<p>Your available balance is now <strong>{balance}</strong>.</p>\n", 'relywp-store-credit-wallet' ) . $account,
        ),
        'subs_renewal_failed' => array(
            'subject' => __( "We couldn't renew your subscription", 'relywp-store-credit-wallet' ),
            'body'    => __( "<p>Hi {customer_name},</p>\n<p>Your subscription #{subscription_number} was due to renew using your {credit_label}, but your balance of <strong>{balance}</strong> does not cover the renewal total of <strong>{renewal_total}</strong>.</p>\n<p>Top up your balance or pay for the renewal another way to keep your subscription active: <a href=\"{subscription_url}\">view your subscription</a>.</p>\n", 'relywp-store-credit-wallet' ) . $account,
        ),
        'subs_low_balance'    => array(
            'subject' => __( 'Top up your {credit_label} before your subscription renews', 'relywp-store-credit-wallet' ),
            'body'    => __( "<p>Hi {customer_name},</p>\n<p>Your subscription #{subscription_number} renews on <strong>{renewal_date}</strong> and will be paid from your {credit_label}.</p>\n<p>The renewal total is <strong>{renewal_total}</strong>, but your balance is <strong>{balance}</strong>. Please add at least <strong>{shortfall}</strong> before then so the renewal goes through.</p>\n", 'relywp-store-credit-wallet' ) . $account,
        ),
    );
    /**
     * Filter the default email templates.
     *
     * @param array $templates Email id => array( subject, body ).
     */
    return apply_filters( 'sscp_email_default_templates', $templates );
}

/**
 * Registry mapping each email id to its option keys and metadata.
 *
 * Per-source credit emails carry a `source` (matching the credit log type)
 * and a `parent` (the fallback email id). PRO emails are added when premium.
 *
 * @return array
 */
function sscp_email_registry() {
    $emails = array(
        'credit_added'    => array(
            'label'   => __( 'Credit added (default)', 'relywp-store-credit-wallet' ),
            'desc'    => __( 'Sent whenever store credit is added to an account, unless a more specific email below is enabled.', 'relywp-store-credit-wallet' ),
            'toggle'  => 'email_on_credit_added',
            'subject' => 'email_credit_added_subject',
            'body'    => 'email_credit_added_body',
        ),
        'credit_earn'     => array(
            'label'   => __( 'Earned from a purchase', 'relywp-store-credit-wallet' ),
            'desc'    => __( 'Overrides the default email when credit is earned from an order.', 'relywp-store-credit-wallet' ),
            'toggle'  => 'email_credit_earn_enabled',
            'subject' => 'email_credit_earn_subject',
            'body'    => 'email_credit_earn_body',
            'parent'  => 'credit_added',
            'source'  => 'earn',
        ),
        'credit_topup'    => array(
            'label'   => __( 'Credit top-up purchased', 'relywp-store-credit-wallet' ),
            'desc'    => __( 'Overrides the default email when a customer buys credit.', 'relywp-store-credit-wallet' ),
            'toggle'  => 'email_credit_topup_enabled',
            'subject' => 'email_credit_topup_subject',
            'body'    => 'email_credit_topup_body',
            'parent'  => 'credit_added',
            'source'  => 'topup',
        ),
        'credit_giftcard' => array(
            'label'   => __( 'Gift card converted to credit', 'relywp-store-credit-wallet' ),
            'desc'    => __( 'Overrides the default email when a gift card becomes store credit.', 'relywp-store-credit-wallet' ),
            'toggle'  => 'email_credit_giftcard_enabled',
            'subject' => 'email_credit_giftcard_subject',
            'body'    => 'email_credit_giftcard_body',
            'parent'  => 'credit_added',
            'source'  => 'giftcard',
        ),
        'credit_refund'   => array(
            'label'   => __( 'Credit refunded', 'relywp-store-credit-wallet' ),
            'desc'    => __( 'Overrides the default email when credit is refunded to a customer.', 'relywp-store-credit-wallet' ),
            'toggle'  => 'email_credit_refund_enabled',
            'subject' => 'email_credit_refund_subject',
            'body'    => 'email_credit_refund_body',
            'parent'  => 'credit_added',
            'source'  => 'refund',
        ),
        'voucher_created' => array(
            'label'   => __( 'Voucher issued', 'relywp-store-credit-wallet' ),
            'desc'    => __( 'Sent when a credit voucher is issued directly to a customer.', 'relywp-store-credit-wallet' ),
            'toggle'  => 'email_on_voucher_created',
            'subject' => 'email_voucher_created_subject',
            'body'    => 'email_voucher_created_body',
        ),
        'gift'            => array(
            'label'   => __( 'Gift received (voucher)', 'relywp-store-credit-wallet' ),
            'desc'    => __( 'Sent to the recipient when a customer gifts store credit as a voucher (bought, transferred, or sent to someone without an account).', 'relywp-store-credit-wallet' ),
            'toggle'  => 'email_gift_enabled',
            'subject' => 'email_gift_subject',
            'body'    => 'email_gift_body',
            'heading' => 'gift_email_heading',
        ),
        'gift_balance'    => array(
            'label'   => __( 'Gift received (added to balance)', 'relywp-store-credit-wallet' ),
            'desc'    => __( 'Sent to the recipient when a customer gifts credit straight from their balance to another account.', 'relywp-store-credit-wallet' ),
            'toggle'  => 'email_gift_balance_enabled',
            'subject' => 'email_gift_balance_subject',
            'body'    => 'email_gift_balance_body',
            'heading' => 'gift_email_heading',
        ),
    );
    /**
     * Filter the email registry.
     *
     * @param array $emails Email id => config.
     */
    return apply_filters( 'sscp_email_registry', $emails );
}

/**
 * Resolve the subject + body + heading templates for an email id.
 *
 * Falls back to the built-in default when an option is empty.
 *
 * @param string $email_id Registry key.
 * @return array { subject, body, heading } raw strings (tags not yet replaced).
 */
function sscp_email_get_templates(  $email_id  ) {
    $registry = sscp_email_registry();
    $defaults = sscp_email_default_templates();
    $cfg = ( isset( $registry[$email_id] ) ? $registry[$email_id] : array() );
    $def = ( isset( $defaults[$email_id] ) ? $defaults[$email_id] : array(
        'subject' => '',
        'body'    => '',
    ) );
    $subject = ( isset( $cfg['subject'] ) ? sscp_get_option( $cfg['subject'] ) : '' );
    $body = ( isset( $cfg['body'] ) ? sscp_get_option( $cfg['body'] ) : '' );
    $heading = ( isset( $cfg['heading'] ) ? sscp_get_option( $cfg['heading'] ) : '' );
    $subject = ( '' !== trim( (string) $subject ) ? $subject : $def['subject'] );
    $body = ( '' !== trim( (string) $body ) ? $body : $def['body'] );
    return array(
        'subject' => $subject,
        'body'    => $body,
        'heading' => $heading,
    );
}

/**
 * Render and send one of the registered templated emails.
 *
 * @param string $email_id     Registry key.
 * @param string $to           Recipient email.
 * @param array  $replacements Pre-built tag => value map.
 * @return bool
 */
function sscp_email_send_template(  $email_id, $to, $replacements  ) {
    $tpl = sscp_email_get_templates( $email_id );
    $subject = sscp_email_render( $tpl['subject'], $replacements, true );
    $body = sscp_email_render( $tpl['body'], $replacements, false );
    $heading = ( '' !== trim( (string) $tpl['heading'] ) ? sscp_email_render( $tpl['heading'], $replacements, true ) : $subject );
    return sscp_send_customer_email(
        $to,
        $subject,
        $body,
        $heading
    );
}

/* -------------------------------------------------------------------------
 * Senders
 * ---------------------------------------------------------------------- */
/**
 * Temporarily silence the "credit added" email.
 *
 * For credit movements that are bookkeeping rather than news - such as credit
 * held by an unpaid order going back to the wallet so it can be re-applied.
 * Calls nest: pass true before the credit call and false after it.
 *
 * @param bool|null $set True to start suppressing, false to stop, null to read.
 * @return bool Whether emails are currently suppressed.
 */
function sscp_credit_emails_suppressed(  $set = null  ) {
    static $depth = 0;
    if ( true === $set ) {
        ++$depth;
    } elseif ( false === $set ) {
        $depth = max( 0, $depth - 1 );
    }
    return $depth > 0;
}

/**
 * Notify a customer that store credit was added to their account.
 *
 * @param int    $user_id User ID.
 * @param float  $amount  Amount added.
 * @param string $type    Source type.
 * @param string $note    Note.
 */
function sscp_email_credit_added(
    $user_id,
    $amount,
    $type,
    $note = ''
) {
    if ( sscp_credit_emails_suppressed() ) {
        return;
    }
    /**
     * Filter the credit types that never trigger a "credit added" email.
     *
     * These are either messaged elsewhere or are not something a customer should be
     * congratulated on receiving: gifts send their own dedicated email, and the rest
     * are bookkeeping - a reversal, a voucher that failed to mint and had its amount
     * returned, an imported balance, or the plugin reconciling untracked credit.
     *
     * @param string[] $types   Log types to stay silent for.
     * @param int      $user_id User ID.
     */
    $silent = (array) apply_filters( 'sscp_email_silent_credit_types', array(
        'reverse',
        'gift',
        'voucher_create',
        'migration',
        'reconcile'
    ), $user_id );
    if ( in_array( $type, $silent, true ) ) {
        return;
    }
    $user = get_userdata( $user_id );
    if ( !$user || !is_email( $user->user_email ) ) {
        return;
    }
    // Decide which email applies: a source-specific override or the default.
    $email_id = 'credit_added';
    foreach ( sscp_email_registry() as $id => $cfg ) {
        if ( isset( $cfg['source'], $cfg['parent'] ) && $cfg['source'] === $type && 'credit_added' === $cfg['parent'] ) {
            if ( sscp_option_enabled( $cfg['toggle'] ) ) {
                $email_id = $id;
            }
            break;
        }
    }
    // The default email only fires when its own toggle is on.
    if ( 'credit_added' === $email_id && !sscp_option_enabled( 'email_on_credit_added' ) ) {
        return;
    }
    $replacements = sscp_email_build_replacements( array(
        'customer_name'  => $user->display_name,
        'customer_email' => $user->user_email,
        'amount'         => $amount,
        'balance'        => sscp_get_balance( $user_id ),
        'note'           => $note,
    ) );
    sscp_email_send_template( $email_id, $user->user_email, $replacements );
}

add_action(
    'sscp_credit_added',
    'sscp_email_credit_added',
    10,
    4
);
/**
 * Notify a customer that a credit voucher was issued to them.
 *
 * @param int   $voucher_id Voucher ID.
 * @param array $data       Voucher data.
 */
function sscp_email_voucher_created(  $voucher_id, $data  ) {
    if ( !sscp_option_enabled( 'email_on_voucher_created' ) ) {
        return;
    }
    $user_id = ( isset( $data['user_id'] ) ? absint( $data['user_id'] ) : 0 );
    if ( !$user_id ) {
        return;
    }
    $user = get_userdata( $user_id );
    if ( !$user || !is_email( $user->user_email ) ) {
        return;
    }
    $voucher = sscp_get_voucher( $voucher_id );
    if ( !$voucher ) {
        return;
    }
    // Gift vouchers send their own dedicated email to the recipient.
    if ( 'gift' === $voucher->source ) {
        return;
    }
    $replacements = sscp_email_build_replacements( array(
        'customer_name'  => $user->display_name,
        'customer_email' => $user->user_email,
        'amount'         => $voucher->initial_amount,
        'balance'        => sscp_get_balance( $user_id ),
        'voucher_code'   => $voucher->code,
        'expiry'         => $voucher->date_expires,
    ) );
    sscp_email_send_template( 'voucher_created', $user->user_email, $replacements );
}

add_action(
    'sscp_voucher_created',
    'sscp_email_voucher_created',
    10,
    2
);
/* -------------------------------------------------------------------------
 * Preview / test email (admin only)
 * ---------------------------------------------------------------------- */
/**
 * Sample replacement context used for preview emails.
 *
 * @return array
 */
function sscp_email_sample_replacements() {
    $user = wp_get_current_user();
    return sscp_email_build_replacements( array(
        'customer_name'  => ( $user && $user->display_name ? $user->display_name : __( 'Jane Customer', 'relywp-store-credit-wallet' ) ),
        'customer_email' => ( $user ? $user->user_email : get_bloginfo( 'admin_email' ) ),
        'amount'         => 10,
        'balance'        => 35,
        'note'           => __( 'Sample note', 'relywp-store-credit-wallet' ),
        'voucher_code'   => 'CREDIT-SAMPLE-1234',
        'expiry'         => time() + 30 * DAY_IN_SECONDS,
        'sender_name'    => __( 'A friend', 'relywp-store-credit-wallet' ),
        'gift_message'   => __( 'Enjoy this little treat from me!', 'relywp-store-credit-wallet' ),
    ) );
}

/**
 * AJAX: send a preview of a chosen email to the current admin.
 */
function sscp_preview_email_ajax() {
    if ( !current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array(
            'message' => __( 'You do not have permission to do this.', 'relywp-store-credit-wallet' ),
        ) );
    }
    check_ajax_referer( 'sscp_admin_nonce', 'nonce' );
    $email_id = ( isset( $_POST['email_id'] ) ? sanitize_key( wp_unslash( $_POST['email_id'] ) ) : '' );
    $registry = sscp_email_registry();
    if ( !isset( $registry[$email_id] ) ) {
        wp_send_json_error( array(
            'message' => __( 'Unknown email.', 'relywp-store-credit-wallet' ),
        ) );
    }
    $user = wp_get_current_user();
    if ( !$user || !is_email( $user->user_email ) ) {
        wp_send_json_error( array(
            'message' => __( 'Your account has no valid email address.', 'relywp-store-credit-wallet' ),
        ) );
    }
    $replacements = sscp_email_sample_replacements();
    // Use the (possibly unsaved) values from the editor when supplied so the
    // preview reflects what the admin is currently working on.
    $subject_tpl = ( isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : '' );
    $body_tpl = ( isset( $_POST['body'] ) ? wp_kses_post( wp_unslash( $_POST['body'] ) ) : '' );
    $tpl = sscp_email_get_templates( $email_id );
    $subject_tpl = ( '' !== trim( $subject_tpl ) ? $subject_tpl : $tpl['subject'] );
    $body_tpl = ( '' !== trim( $body_tpl ) ? $body_tpl : $tpl['body'] );
    $subject = sscp_email_render( $subject_tpl, $replacements, true );
    $body = sscp_email_render( $body_tpl, $replacements, false );
    /* translators: %s: email subject */
    $subject = sprintf( __( '[Preview] %s', 'relywp-store-credit-wallet' ), $subject );
    $sent = sscp_send_customer_email( $user->user_email, $subject, $body );
    if ( $sent ) {
        /* translators: %s: email address */
        $sent_message = sprintf( __( 'Preview sent to %s.', 'relywp-store-credit-wallet' ), $user->user_email );
        wp_send_json_success( array(
            'message' => $sent_message,
        ) );
    }
    wp_send_json_error( array(
        'message' => __( 'The preview could not be sent. Check your site mail configuration.', 'relywp-store-credit-wallet' ),
    ) );
}

add_action( 'wp_ajax_sscp_preview_email', 'sscp_preview_email_ajax' );