<?php

/**
 * My Account: store credit endpoint, balance display and history.
 *
 * @package RelyWP Store Credit for WooCommerce
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * The My Account endpoint slug.
 *
 * @return string
 */
function sscp_account_endpoint() {
    return apply_filters( 'sscp_account_endpoint', 'store-credit' );
}

/**
 * Register the rewrite endpoint.
 */
function sscp_register_account_endpoint() {
    add_rewrite_endpoint( sscp_account_endpoint(), EP_ROOT | EP_PAGES );
}

add_action( 'init', 'sscp_register_account_endpoint' );
/**
 * Bind the renderer for the store credit endpoint.
 *
 * The hook name embeds the endpoint slug, and `sscp_account_endpoint` is
 * filterable. Resolving it while this file is being included would bind the
 * callback to the default slug before any theme or plugin has had the chance to
 * filter it - a site that changed the slug would get the menu item and the
 * rewrite rule for the new slug but a blank page, because the content callback
 * was still listening on the old one. Deferring to `init` (just after
 * sscp_register_account_endpoint()) keeps the rule and the renderer in
 * agreement on whatever slug the filter returns.
 *
 * Note: changing the slug also requires re-saving Settings > Permalinks so the
 * new rewrite rule is written to the cached rules.
 */
function sscp_register_account_endpoint_content() {
    add_action( 'woocommerce_account_' . sscp_account_endpoint() . '_endpoint', 'sscp_account_endpoint_content' );
}

add_action( 'init', 'sscp_register_account_endpoint_content', 11 );
/**
 * Add the menu item to the My Account navigation.
 *
 * @param array $items Menu items.
 * @return array
 */
function sscp_account_menu_items(  $items  ) {
    if ( !sscp_option_enabled( 'show_myaccount_credit' ) ) {
        return $items;
    }
    $label = sscp_get_option( 'myaccount_menu_label' );
    $label = ( $label ? $label : __( 'Store Credit', 'relywp-store-credit-wallet' ) );
    // Insert before logout.
    $new = array();
    foreach ( $items as $key => $value ) {
        if ( 'customer-logout' === $key ) {
            $new[sscp_account_endpoint()] = $label;
        }
        $new[$key] = $value;
    }
    if ( !isset( $new[sscp_account_endpoint()] ) ) {
        $new[sscp_account_endpoint()] = $label;
    }
    return $new;
}

add_filter( 'woocommerce_account_menu_items', 'sscp_account_menu_items' );
/**
 * Return an icon + colour class for a credit history entry type.
 *
 * @param string $type   Log entry type/source.
 * @param float  $amount Signed amount.
 * @return array { icon: string, color_class: string }
 */
function sscp_get_history_icon(  $type, $amount  ) {
    $map = array(
        'earn'            => array(
            'icon'        => 'bag',
            'color_class' => 'sscp-tl-green',
        ),
        'topup'           => array(
            'icon'        => 'card',
            'color_class' => 'sscp-tl-green',
        ),
        'gift'            => array(
            'icon'        => 'ribbon',
            'color_class' => 'sscp-tl-red',
        ),
        'admin'           => array(
            'icon'        => 'gear',
            'color_class' => 'sscp-tl-gray',
        ),
        'spend'           => array(
            'icon'        => 'cart',
            'color_class' => 'sscp-tl-indigo',
        ),
        'voucher_spend'   => array(
            'icon'        => 'gift',
            'color_class' => 'sscp-tl-indigo',
        ),
        'voucher_convert' => array(
            'icon'        => 'convert',
            'color_class' => 'sscp-tl-green',
        ),
        'voucher_create'  => array(
            'icon'        => 'ticket',
            'color_class' => 'sscp-tl-indigo',
        ),
        'refund'          => array(
            'icon'        => 'undo',
            'color_class' => 'sscp-tl-amber',
        ),
        'reverse'         => array(
            'icon'        => 'cross',
            'color_class' => 'sscp-tl-red',
        ),
        'expire'          => array(
            'icon'        => 'hourglass',
            'color_class' => 'sscp-tl-gray',
        ),
    );
    if ( isset( $map[$type] ) ) {
        return $map[$type];
    }
    if ( $amount >= 0 ) {
        return array(
            'icon'        => 'money-bag',
            'color_class' => 'sscp-tl-green',
        );
    }
    return array(
        'icon'        => 'money-out',
        'color_class' => 'sscp-tl-red',
    );
}

/**
 * Render the credit history activity timeline.
 *
 * @param array $log Log entries from sscp_get_user_log().
 * @return string HTML.
 */
function sscp_render_credit_history_timeline(  $log  ) {
    if ( empty( $log ) ) {
        return '<div class="sscp-tl-empty">' . '<span class="sscp-tl-empty-icon">' . sscp_get_icon( 'inbox' ) . '</span>' . '<span class="sscp-tl-empty-text">' . esc_html__( 'No store credit activity yet.', 'relywp-store-credit-wallet' ) . '</span>' . '</div>';
    }
    ob_start();
    ?>
	<div class="sscp-timeline">
		<?php 
    foreach ( $log as $entry ) {
        $amount = (float) $entry->amount;
        $icon_data = sscp_get_history_icon( $entry->type, $amount );
        $is_add = $amount >= 0;
        $badge_cls = ( $is_add ? 'sscp-tl-badge sscp-tl-badge--add' : 'sscp-tl-badge sscp-tl-badge--remove' );
        $note = ( $entry->note ? $entry->note : ucfirst( str_replace( '_', ' ', $entry->type ) ) );
        ?>
			<div class="sscp-tl-item">
				<div class="sscp-tl-dot <?php 
        echo esc_attr( $icon_data['color_class'] );
        ?>">
					<span class="sscp-tl-icon"><?php 
        echo wp_kses( sscp_icon_html( $icon_data['icon'] ), sscp_icon_kses_allowed() );
        ?></span>
				</div>
				<div class="sscp-tl-card">
					<div class="sscp-tl-card-left">
						<span class="sscp-tl-title"><?php 
        echo esc_html( $note );
        ?></span>
						<span class="sscp-tl-time">
							<?php 
        echo esc_html( mysql2date( get_option( 'date_format' ), $entry->created_at ) );
        ?>
							&middot;
							<?php 
        /* translators: %s: formatted credit balance */
        printf( esc_html__( 'Balance: %s', 'relywp-store-credit-wallet' ), wp_kses_post( sscp_format_credit_plain( $entry->balance_after ) ) );
        ?>
						</span>
					</div>
					<span class="<?php 
        echo esc_attr( $badge_cls );
        ?>"><?php 
        echo (( $is_add ? '+' : '−' )) . wp_kses_post( sscp_format_credit_plain( abs( $amount ) ) );
        ?></span>
				</div>
			</div>
		<?php 
    }
    ?>
	</div>
	<?php 
    return ob_get_clean();
}

/**
 * Format a percentage rate for display (trims trailing zeros).
 *
 * @param float $rate Rate.
 * @return string
 */
function sscp_format_rate(  $rate  ) {
    return rtrim( rtrim( number_format( (float) $rate, 2 ), '0' ), '.' );
}

/**
 * Build the list of currently-enabled ways a customer can get store credit.
 *
 * Each entry: icon, title, value (badge, may be empty), desc, goto (panel key
 * to switch to, may be empty), goto_label.
 *
 * @return array
 */
function sscp_get_ways_to_get_credit() {
    $label = sscp_credit_label();
    $ways = array();
    // Buy credit (top-up).
    if ( sscp_topup_enabled() ) {
        $voucher_only = !sscp_account_credit_enabled() && sscp_voucher_credit_enabled();
        if ( $voucher_only ) {
            $ways[] = array(
                'icon'       => 'ticket',
                'title'      => __( 'Buy a Credit Voucher', 'relywp-store-credit-wallet' ),
                'value'      => '',
                'desc'       => sprintf( 
                    /* translators: %s: credit label */
                    __( 'Purchase a %s voucher to use at checkout or share with someone else.', 'relywp-store-credit-wallet' ),
                    $label
                 ),
                'goto'       => 'buy',
                'goto_label' => __( 'Buy a voucher', 'relywp-store-credit-wallet' ),
            );
        } else {
            $ways[] = array(
                'icon'       => 'card',
                'title'      => __( 'Buy Store Credit', 'relywp-store-credit-wallet' ),
                'value'      => '',
                'desc'       => sprintf( 
                    /* translators: %s: credit label */
                    __( 'Top up your balance any time and spend your %s whenever you like.', 'relywp-store-credit-wallet' ),
                    $label
                 ),
                'goto'       => 'buy',
                'goto_label' => __( 'Buy now', 'relywp-store-credit-wallet' ),
            );
        }
    }
    // Gifting.
    if ( function_exists( 'sscp_gifting_enabled' ) && sscp_gifting_enabled() ) {
        $ways[] = array(
            'icon'       => 'ribbon',
            'title'      => __( 'Gift Credit', 'relywp-store-credit-wallet' ),
            'value'      => '',
            'desc'       => sprintf( 
                /* translators: %s: credit label */
                __( 'Send %s to friends and family - or receive a gift from someone else.', 'relywp-store-credit-wallet' ),
                $label
             ),
            'goto'       => 'gift',
            'goto_label' => __( 'Send a gift', 'relywp-store-credit-wallet' ),
        );
    }
    // Redeem a voucher code.
    if ( sscp_voucher_credit_enabled() && sscp_option_enabled( 'allow_voucher_code_entry' ) ) {
        $ways[] = array(
            'icon'       => 'ticket',
            'title'      => __( 'Redeem a Voucher', 'relywp-store-credit-wallet' ),
            'value'      => '',
            'desc'       => sprintf( 
                /* translators: %s: credit label */
                __( 'Have a %s voucher code? Add it to your account in seconds.', 'relywp-store-credit-wallet' ),
                $label
             ),
            'goto'       => 'vouchers',
            'goto_label' => __( 'Add a code', 'relywp-store-credit-wallet' ),
        );
    }
    /**
     * Filter the list of ways to get store credit shown on the account page.
     *
     * @param array $ways Ways list.
     */
    return apply_filters( 'sscp_ways_to_get_credit', $ways );
}

/**
 * Build the list of currently-enabled ways a customer can redeem/spend store
 * credit. Mirrors sscp_get_ways_to_get_credit() in structure.
 *
 * @return array
 */
function sscp_get_ways_to_redeem_credit() {
    $label = sscp_credit_label();
    $account_on = sscp_account_credit_enabled();
    $voucher_on = sscp_voucher_credit_enabled();
    $ways = array();
    // Apply account balance at checkout.
    if ( $account_on ) {
        $ways[] = array(
            'icon'       => 'cart',
            'title'      => __( 'Spend at Checkout', 'relywp-store-credit-wallet' ),
            'value'      => '',
            'desc'       => sprintf( 
                /* translators: %s: credit label */
                __( 'Apply your %s balance on the cart or checkout page for an instant discount on your order.', 'relywp-store-credit-wallet' ),
                $label
             ),
            'link'       => ( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : '' ),
            'link_label' => __( 'Shop now', 'relywp-store-credit-wallet' ),
        );
    }
    // Spend vouchers at checkout.
    if ( $voucher_on ) {
        $ways[] = array(
            'icon'       => 'ticket',
            'title'      => __( 'Use Your Vouchers', 'relywp-store-credit-wallet' ),
            'value'      => '',
            'desc'       => sprintf( 
                /* translators: %s: credit label */
                __( 'Apply a credit voucher to your order at checkout and spend it down across as many purchases as you like.', 'relywp-store-credit-wallet' ),
                $label
             ),
            'goto'       => 'vouchers',
            'goto_label' => __( 'View vouchers', 'relywp-store-credit-wallet' ),
        );
    }
    // Convert a voucher into account balance.
    if ( $account_on && $voucher_on && sscp_option_enabled( 'voucher_allow_convert' ) ) {
        $ways[] = array(
            'icon'       => 'convert',
            'title'      => __( 'Convert Vouchers to Balance', 'relywp-store-credit-wallet' ),
            'value'      => '',
            'desc'       => sprintf( 
                /* translators: %s: credit label */
                __( 'Move a voucher’s remaining value into your account %s balance so it is ready to spend anywhere.', 'relywp-store-credit-wallet' ),
                $label
             ),
            'goto'       => 'vouchers',
            'goto_label' => __( 'Convert now', 'relywp-store-credit-wallet' ),
        );
    }
    // Convert account balance into a shareable voucher.
    if ( $account_on && $voucher_on && sscp_option_enabled( 'voucher_allow_create_from_balance' ) ) {
        $ways[] = array(
            'icon'       => 'ticket',
            'title'      => __( 'Create a Voucher', 'relywp-store-credit-wallet' ),
            'value'      => '',
            'desc'       => sprintf( 
                /* translators: %s: credit label */
                __( 'Turn part of your %s balance into a credit voucher you can keep for later or share with someone else.', 'relywp-store-credit-wallet' ),
                $label
             ),
            'goto'       => 'vouchers',
            'goto_label' => __( 'Make a voucher', 'relywp-store-credit-wallet' ),
        );
    }
    // Gift credit to others.
    if ( function_exists( 'sscp_gifting_enabled' ) && sscp_gifting_enabled() ) {
        $ways[] = array(
            'icon'       => 'ribbon',
            'title'      => __( 'Gift to Friends &amp; Family', 'relywp-store-credit-wallet' ),
            'value'      => '',
            'desc'       => sprintf( 
                /* translators: %s: credit label */
                __( 'Send some of your %s to someone else as a gift - they will receive it straight to their account.', 'relywp-store-credit-wallet' ),
                $label
             ),
            'goto'       => 'gift',
            'goto_label' => __( 'Send a gift', 'relywp-store-credit-wallet' ),
        );
    }
    /**
     * Filter the list of ways to redeem store credit shown on the account page.
     *
     * @param array $ways Ways list.
     */
    return apply_filters( 'sscp_ways_to_redeem_credit', $ways );
}

/**
 * Render the "ways to get credit" grid.
 *
 * @param array $ways Ways list from sscp_get_ways_to_get_credit().
 * @return string
 */
function sscp_render_ways_to_get_credit(  $ways  ) {
    if ( empty( $ways ) ) {
        return '<div class="sscp-tl-empty"><span class="sscp-tl-empty-icon">' . sscp_get_icon( 'bulb' ) . '</span><span class="sscp-tl-empty-text">' . esc_html__( 'No ways to earn are active right now. Check back soon!', 'relywp-store-credit-wallet' ) . '</span></div>';
    }
    ob_start();
    ?>
	<div class="sscp-ways-grid">
		<?php 
    foreach ( $ways as $way ) {
        ?>
			<div class="sscp-way-card">
				<span class="sscp-way-icon" aria-hidden="true"><?php 
        echo wp_kses( sscp_icon_html( $way['icon'] ), sscp_icon_kses_allowed() );
        ?></span>
				<div class="sscp-way-body">
					<div class="sscp-way-head">
						<span class="sscp-way-title"><?php 
        echo wp_kses_post( $way['title'] );
        ?></span>
						<?php 
        if ( !empty( $way['value'] ) ) {
            ?>
							<span class="sscp-way-value"><?php 
            echo wp_kses_post( $way['value'] );
            ?></span>
						<?php 
        }
        ?>
					</div>
					<p class="sscp-way-desc"><?php 
        echo wp_kses_post( $way['desc'] );
        ?></p>
					<?php 
        if ( !empty( $way['goto'] ) ) {
            ?>
						<button type="button" class="sscp-way-goto" data-sscp-goto="<?php 
            echo esc_attr( $way['goto'] );
            ?>">
							<?php 
            echo esc_html( $way['goto_label'] );
            ?> &rarr;
						</button>
					<?php 
        } elseif ( !empty( $way['link'] ) ) {
            ?>
						<a class="sscp-way-goto" href="<?php 
            echo esc_url( $way['link'] );
            ?>">
							<?php 
            echo esc_html( ( !empty( $way['link_label'] ) ? $way['link_label'] : __( 'Learn more', 'relywp-store-credit-wallet' ) ) );
            ?> &rarr;
						</a>
					<?php 
        }
        ?>
				</div>
			</div>
		<?php 
    }
    ?>
	</div>
	<?php 
    return ob_get_clean();
}

/**
 * Render the voucher-code claim form for the account page.
 *
 * @return string
 */
function sscp_render_voucher_claim_form() {
    $label = sscp_get_option( 'voucher_entry_label' );
    $label = ( $label ? $label : __( 'Have a credit voucher code to redeem?', 'relywp-store-credit-wallet' ) );
    // Build the placeholder from the resolved prefix (which applies the 'credit'
    // fallback and strips invalid characters), not the raw option - otherwise a blank
    // setting advertised "CODE" while real codes still read "credit-…".
    $placeholder = strtoupper( rtrim( sscp_get_voucher_code_prefix(), '-' ) );
    ob_start();
    ?>
	<form class="sscp-claim-form" id="sscp-claim-form">
		<label class="sscp-claim-label" for="sscp-claim-code"><?php 
    echo esc_html( $label );
    ?></label>
		<div class="sscp-claim-row">
			<input type="text" id="sscp-claim-code" class="sscp-claim-input" name="sscp_claim_code" autocomplete="off" placeholder="<?php 
    echo esc_attr( ( $placeholder ? $placeholder . '-XXXXXX' : 'CODE' ) );
    ?>" />
			<button type="submit" class="sscp-claim-btn"><?php 
    esc_html_e( 'Add to account', 'relywp-store-credit-wallet' );
    ?></button>
		</div>
		<p class="sscp-claim-feedback" role="status" aria-live="polite"></p>
	</form>
	<?php 
    return ob_get_clean();
}

/**
 * Render the "convert balance to a voucher" form for the account page.
 *
 * @param float $balance Current account balance.
 * @return string
 */
function sscp_render_balance_to_voucher_form(  $balance  ) {
    $symbol = ( function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '' );
    // The amount is entered in the customer's active (display) currency - the AJAX
    // handler converts it back to base before deducting - so the field's bounds must
    // be in that currency too. Truncate rather than round the maximum, so the
    // pre-filled value can never land a fraction above the real balance and be
    // rejected on submit.
    $balance_active = (float) sscp_mc_convert( $balance );
    $balance_max = floor( round( $balance_active * 100, 4 ) ) / 100;
    $balance_input = sscp_format_amount_input( $balance_max );
    ob_start();
    ?>
	<form class="sscp-claim-form sscp-balance-voucher-form" id="sscp-balance-voucher-form" data-balance="<?php 
    echo esc_attr( $balance_input );
    ?>">
		<label class="sscp-claim-label" for="sscp-balance-voucher-amount">
			<?php 
    echo esc_html( sprintf( 
        /* translators: %s: formatted available balance. */
        __( 'Amount to convert (you have %s available)', 'relywp-store-credit-wallet' ),
        wp_strip_all_tags( sscp_format_credit( $balance ) )
     ) );
    ?>
		</label>
		<div class="sscp-claim-row">
			<div class="sscp-topup-amount-wrap">
				<?php 
    if ( $symbol ) {
        ?><span class="sscp-topup-symbol"><?php 
        echo esc_html( $symbol );
        ?></span><?php 
    }
    ?>
				<input type="number" id="sscp-balance-voucher-amount" class="sscp-balance-voucher-input" name="sscp_balance_voucher_amount" autocomplete="off"
					step="0.01" min="0.01" max="<?php 
    echo esc_attr( $balance_input );
    ?>"
					value="<?php 
    echo esc_attr( $balance_input );
    ?>" />
			</div>
			<button type="submit" class="sscp-claim-btn"><?php 
    esc_html_e( 'Create voucher', 'relywp-store-credit-wallet' );
    ?></button>
		</div>
		<p class="sscp-claim-feedback" role="status" aria-live="polite"></p>
	</form>
	<?php 
    return ob_get_clean();
}

/**
 * Render the store credit endpoint content.
 */
function sscp_account_endpoint_content() {
    $user_id = get_current_user_id();
    $balance = sscp_get_balance( $user_id );
    $account_on = sscp_account_credit_enabled();
    $voucher_on = sscp_voucher_credit_enabled();
    $vouchers = ( $voucher_on ? sscp_get_redeemable_vouchers( $user_id ) : array() );
    $voucher_total = ( $voucher_on ? sscp_get_total_voucher_credit( $user_id ) : 0 );
    $total_available = sscp_get_total_available_credit( $user_id );
    $credit_label = sscp_credit_label();
    $header_title = sscp_get_option( 'dash_header_title' );
    $header_title = ( '' !== trim( (string) $header_title ) ? $header_title : sprintf( 
        /* translators: %s: credit label */
        __( 'Your %s', 'relywp-store-credit-wallet' ),
        $credit_label
     ) );
    $header_subtitle = sscp_get_option( 'dash_header_subtitle' );
    $header_subtitle = ( '' !== trim( (string) $header_subtitle ) ? $header_subtitle : __( 'Track your balance, vouchers, and credit activity.', 'relywp-store-credit-wallet' ) );
    $show_title = sscp_option_enabled( 'dash_show_header_title' );
    $show_subtitle = sscp_option_enabled( 'dash_show_header_subtitle' );
    $show_stats = sscp_option_enabled( 'dash_show_stats' );
    $stat_balance_on = sscp_option_enabled( 'dash_show_stat_balance' );
    $stat_voucher_on = sscp_option_enabled( 'dash_show_stat_vouchers' );
    $stat_total_on = sscp_option_enabled( 'dash_show_stat_total' );
    // With a single stat card, place it beside the header instead of full-width below.
    $stat_count = 0;
    if ( $account_on && $stat_balance_on ) {
        $stat_count++;
    }
    if ( $voucher_on && $stat_voucher_on ) {
        $stat_count++;
    }
    if ( $account_on && $voucher_on && $stat_total_on ) {
        $stat_count++;
    }
    $overview_class = 'sscp-account-overview';
    if ( $show_stats && 1 === $stat_count && ($show_title || $show_subtitle) ) {
        $overview_class .= ' sscp-account-overview--single-stat';
    }
    ?>
	<div class="sscp-account-dashboard">

		<div class="<?php 
    echo esc_attr( $overview_class );
    ?>">
			<?php 
    if ( $show_title ) {
        ?>
				<h2><?php 
        echo esc_html( $header_title );
        ?></h2>
			<?php 
    }
    ?>
			<?php 
    if ( $show_subtitle ) {
        ?>
				<p class="sscp-account-subtitle"><?php 
        echo esc_html( $header_subtitle );
        ?></p>
			<?php 
    }
    ?>

			<?php 
    if ( $show_stats ) {
        ?>
			<div class="sscp-account-stats">
				<?php 
        if ( $account_on && $stat_balance_on ) {
            ?>
					<div class="sscp-account-stat">
						<span class="sscp-account-stat-number"><?php 
            echo wp_kses_post( sscp_format_credit( $balance ) );
            ?></span>
						<span class="sscp-account-stat-label"><?php 
            esc_html_e( 'Account Balance', 'relywp-store-credit-wallet' );
            ?></span>
						<span class="sscp-account-stat-sublabel"><?php 
            esc_html_e( 'Ready to spend', 'relywp-store-credit-wallet' );
            ?></span>
						<?php 
            if ( $balance > 0 && function_exists( 'sscp_fifo_enabled' ) && sscp_fifo_enabled() ) {
                $next_expiry = sscp_fifo_get_next_expiry( $user_id );
                if ( $next_expiry && !empty( $next_expiry['timestamp'] ) ) {
                    printf( '<span class="sscp-account-stat-sublabel sscp-account-stat-expiry">%s</span>', sprintf( 
                        /* translators: 1: formatted credit amount, 2: expiry date */
                        esc_html__( '%1$s expires %2$s', 'relywp-store-credit-wallet' ),
                        esc_html( wp_strip_all_tags( sscp_format_credit( $next_expiry['amount'] ) ) ),
                        esc_html( wp_date( get_option( 'date_format' ), $next_expiry['timestamp'] ) )
                     ) );
                }
            }
            ?>
					</div>
				<?php 
        }
        ?>

				<?php 
        if ( $voucher_on && $stat_voucher_on ) {
            ?>
					<div class="sscp-account-stat">
						<span class="sscp-account-stat-number"><?php 
            echo wp_kses_post( sscp_format_credit( $voucher_total ) );
            ?></span>
						<span class="sscp-account-stat-label"><?php 
            esc_html_e( 'Voucher Credit', 'relywp-store-credit-wallet' );
            ?></span>
						<span class="sscp-account-stat-sublabel">
							<?php 
            printf( 
                /* translators: %d: number of vouchers */
                esc_html( _n(
                    '%d active voucher',
                    '%d active vouchers',
                    count( $vouchers ),
                    'relywp-store-credit-wallet'
                ) ),
                (int) count( $vouchers )
             );
            ?>
						</span>
					</div>
				<?php 
        }
        ?>

				<?php 
        if ( $account_on && $voucher_on && $stat_total_on ) {
            ?>
					<div class="sscp-account-stat">
						<span class="sscp-account-stat-number"><?php 
            echo wp_kses_post( sscp_format_credit( $total_available ) );
            ?></span>
						<span class="sscp-account-stat-label"><?php 
            esc_html_e( 'Total Available', 'relywp-store-credit-wallet' );
            ?></span>
						<span class="sscp-account-stat-sublabel"><?php 
            esc_html_e( 'Across all credit', 'relywp-store-credit-wallet' );
            ?></span>
					</div>
				<?php 
        }
        ?>
			</div>
			<?php 
    }
    ?>
		</div>

		<?php 
    $topup_on = sscp_topup_enabled() && sscp_option_enabled( 'dash_show_buy' );
    $gift_on = function_exists( 'sscp_gifting_enabled' ) && sscp_gifting_enabled() && sscp_option_enabled( 'dash_show_gift' );
    $cashback_on = function_exists( 'sscp_cashback_active' ) && sscp_cashback_active() && sscp_option_enabled( 'dash_show_cashback' );
    $claim_on = $voucher_on && sscp_option_enabled( 'allow_voucher_code_entry' );
    $make_voucher = $account_on && $voucher_on && sscp_option_enabled( 'voucher_allow_create_from_balance' ) && $balance > 0;
    $vouchers_tab = $voucher_on && sscp_option_enabled( 'dash_show_vouchers' ) && (!empty( $vouchers ) || $claim_on || $make_voucher);
    $history_on = sscp_option_enabled( 'show_credit_history' );
    $ways = sscp_get_ways_to_get_credit();
    $redeem_ways = sscp_get_ways_to_redeem_credit();
    $receive_on = sscp_option_enabled( 'dash_show_ways_receive' );
    $redeem_on = sscp_option_enabled( 'dash_show_ways_redeem' );
    $receive_title = sscp_get_option( 'dash_ways_receive_title' );
    $receive_title = ( '' !== trim( (string) $receive_title ) ? $receive_title : __( 'Ways to Receive', 'relywp-store-credit-wallet' ) );
    $redeem_title = sscp_get_option( 'dash_ways_redeem_title' );
    $redeem_title = ( '' !== trim( (string) $redeem_title ) ? $redeem_title : __( 'Ways to Redeem', 'relywp-store-credit-wallet' ) );
    $voucher_only = !$account_on && $voucher_on;
    $label_overview = sscp_get_option( 'dash_tab_label_overview' );
    $label_cashback = sscp_get_option( 'dash_tab_label_cashback' );
    $label_buy = sscp_get_option( 'dash_tab_label_buy' );
    $label_vouchers = sscp_get_option( 'dash_tab_label_vouchers' );
    $label_gift = sscp_get_option( 'dash_tab_label_gift' );
    $label_history = sscp_get_option( 'dash_tab_label_history' );
    $tabs = array(
        'overview' => ( '' !== trim( (string) $label_overview ) ? $label_overview : __( 'Overview', 'relywp-store-credit-wallet' ) ),
    );
    if ( $cashback_on ) {
        $tabs['cashback'] = ( '' !== trim( (string) $label_cashback ) ? $label_cashback : __( 'Cashback', 'relywp-store-credit-wallet' ) );
    }
    if ( $topup_on ) {
        if ( '' !== trim( (string) $label_buy ) ) {
            $tabs['buy'] = $label_buy;
        } else {
            $tabs['buy'] = ( $voucher_only ? __( 'Buy Voucher', 'relywp-store-credit-wallet' ) : __( 'Buy Credit', 'relywp-store-credit-wallet' ) );
        }
    }
    if ( $vouchers_tab ) {
        $tabs['vouchers'] = ( '' !== trim( (string) $label_vouchers ) ? $label_vouchers : __( 'My Vouchers', 'relywp-store-credit-wallet' ) );
    }
    if ( $gift_on ) {
        $tabs['gift'] = ( '' !== trim( (string) $label_gift ) ? $label_gift : __( 'Gift Credit', 'relywp-store-credit-wallet' ) );
    }
    if ( $history_on ) {
        $tabs['history'] = ( '' !== trim( (string) $label_history ) ? $label_history : __( 'History', 'relywp-store-credit-wallet' ) );
    }
    // Which tab opens first. Fall back to overview when unavailable.
    $default_tab = sscp_get_option( 'dash_default_tab' );
    if ( !$default_tab || !isset( $tabs[$default_tab] ) ) {
        $default_tab = 'overview';
    }
    ?>

		<?php 
    $has_tabs = count( $tabs ) > 1;
    ?>
		<?php 
    if ( $has_tabs ) {
        ?>
			<div class="sscp-account-tabs">
				<div class="sscp-account-tabs-nav" role="tablist" aria-label="<?php 
        esc_attr_e( 'Store Credit sections', 'relywp-store-credit-wallet' );
        ?>">
					<?php 
        foreach ( $tabs as $panel_key => $tab_label ) {
            ?>
						<button type="button" class="sscp-account-tab<?php 
            echo esc_attr( ( $panel_key === $default_tab ? ' is-active' : '' ) );
            ?>" data-panel="<?php 
            echo esc_attr( $panel_key );
            ?>" role="tab" aria-selected="<?php 
            echo esc_attr( ( $panel_key === $default_tab ? 'true' : 'false' ) );
            ?>"<?php 
            if ( 'gift' === $panel_key ) {
                ?> id="sscp-gift"<?php 
            }
            ?>><?php 
            echo esc_html( $tab_label );
            ?></button>
					<?php 
        }
        ?>
				</div>
				<div class="sscp-account-tabs-mobile">
					<label class="screen-reader-text" for="sscp-account-tabs-select"><?php 
        esc_html_e( 'Select Store Credit section', 'relywp-store-credit-wallet' );
        ?></label>
					<select id="sscp-account-tabs-select" class="sscp-account-tabs-select" aria-label="<?php 
        esc_attr_e( 'Store Credit sections', 'relywp-store-credit-wallet' );
        ?>">
						<?php 
        foreach ( $tabs as $panel_key => $tab_label ) {
            ?>
							<option value="<?php 
            echo esc_attr( $panel_key );
            ?>"<?php 
            echo esc_attr( ( $panel_key === $default_tab ? ' selected' : '' ) );
            ?>><?php 
            echo esc_html( $tab_label );
            ?></option>
						<?php 
        }
        ?>
					</select>
				</div>
			</div>
		<?php 
    }
    ?>

		<div class="sscp-account-tabs-content<?php 
    echo esc_attr( ( $has_tabs ? '' : ' sscp-account-tabs-content--flush' ) );
    ?>">

		<?php 
    $overview_intro_on = sscp_option_enabled( 'dash_show_overview_intro' );
    $overview_intro = (string) sscp_get_option( 'dash_overview_intro' );
    ?>
		<?php 
    /* Overview - ways to get credit. */
    ?>
		<div class="sscp-account-panel<?php 
    echo esc_attr( ( 'overview' === $default_tab ? '' : ' sscp-hidden' ) );
    ?>" data-panel="overview">
			<?php 
    if ( $overview_intro_on && '' !== trim( $overview_intro ) ) {
        ?>
			<div class="sscp-account-section sscp-account-overview-intro">
				<?php 
        echo wp_kses_post( wpautop( $overview_intro ) );
        ?>
			</div>
			<?php 
    }
    ?>
			<?php 
    if ( $receive_on ) {
        ?>
			<div class="sscp-account-section">
				<h3><?php 
        echo esc_html( $receive_title );
        ?></h3>
				<p class="sscp-section-intro"><?php 
        esc_html_e( 'Here are all the ways you can build up your balance.', 'relywp-store-credit-wallet' );
        ?></p>
				<?php 
        echo wp_kses( sscp_render_ways_to_get_credit( $ways ), sscp_kses_allowed_html() );
        ?>
			</div>
			<?php 
    }
    ?>

			<?php 
    if ( $redeem_on && !empty( $redeem_ways ) ) {
        ?>
				<div class="sscp-account-section">
					<h3><?php 
        echo esc_html( $redeem_title );
        ?></h3>
					<p class="sscp-section-intro"><?php 
        esc_html_e( 'Here are all the ways you can put your credit to use.', 'relywp-store-credit-wallet' );
        ?></p>
					<?php 
        echo wp_kses( sscp_render_ways_to_get_credit( $redeem_ways ), sscp_kses_allowed_html() );
        ?>
				</div>
			<?php 
    }
    ?>
		</div>

		<?php 
    if ( $cashback_on ) {
        ?>
			<div class="sscp-account-panel<?php 
        echo esc_attr( ( 'cashback' === $default_tab ? '' : ' sscp-hidden' ) );
        ?>" data-panel="cashback">
				<div class="sscp-account-section">
					<?php 
        echo wp_kses( sscp_render_account_cashback_panel( $user_id ), sscp_kses_allowed_html() );
        ?>
				</div>
			</div>
		<?php 
    }
    ?>

		<?php 
    if ( $topup_on ) {
        ?>
			<div class="sscp-account-panel<?php 
        echo esc_attr( ( 'buy' === $default_tab ? '' : ' sscp-hidden' ) );
        ?>" data-panel="buy">
				<div class="sscp-account-section">
					<?php 
        if ( $voucher_only ) {
            ?>
						<h3><?php 
            esc_html_e( 'Buy a Credit Voucher', 'relywp-store-credit-wallet' );
            ?></h3>
						<p class="sscp-topup-intro"><?php 
            esc_html_e( 'Choose an amount and check out - your credit voucher will be issued straight away, ready to use at checkout or share with someone else.', 'relywp-store-credit-wallet' );
            ?></p>
					<?php 
        } else {
            ?>
						<h3><?php 
            esc_html_e( 'Buy Store Credit', 'relywp-store-credit-wallet' );
            ?></h3>
						<p class="sscp-topup-intro"><?php 
            esc_html_e( 'Top up your balance instantly. Choose an amount, check out, and the credit is added to your account.', 'relywp-store-credit-wallet' );
            ?></p>
					<?php 
        }
        ?>
					<?php 
        echo wp_kses( do_shortcode( '[sscp_credit_topup]' ), sscp_kses_allowed_html() );
        ?>
				</div>
			</div>
		<?php 
    }
    ?>

		<?php 
    if ( $vouchers_tab ) {
        ?>
			<div class="sscp-account-panel<?php 
        echo esc_attr( ( 'vouchers' === $default_tab ? '' : ' sscp-hidden' ) );
        ?>" data-panel="vouchers">
				<?php 
        if ( $claim_on || $make_voucher ) {
            ?>
					<div class="sscp-account-section sscp-voucher-tools">
						<div class="sscp-voucher-tools-row<?php 
            echo esc_attr( ( $claim_on && $make_voucher ? '' : ' is-single' ) );
            ?>">
							<?php 
            if ( $claim_on ) {
                ?>
								<div class="sscp-voucher-tool">
									<?php 
                echo wp_kses( sscp_render_voucher_claim_form(), sscp_kses_allowed_html() );
                ?>
								</div>
							<?php 
            }
            ?>

							<?php 
            if ( $make_voucher ) {
                ?>
								<div class="sscp-voucher-tool">
									<?php 
                echo wp_kses( sscp_render_balance_to_voucher_form( $balance ), sscp_kses_allowed_html() );
                ?>
								</div>
							<?php 
            }
            ?>
						</div>
					</div>
				<?php 
        }
        ?>

				<div class="sscp-account-section">
					<h3><?php 
        esc_html_e( 'Your Credit Vouchers', 'relywp-store-credit-wallet' );
        ?></h3>
					<?php 
        $convert_on = $account_on && sscp_option_enabled( 'voucher_allow_convert' );
        $card_on = sscp_option_enabled( 'voucher_card_enabled' );
        $gift_voucher_on = function_exists( 'sscp_gifting_enabled' ) && sscp_gifting_enabled() && function_exists( 'sscp_gift_methods' ) && array_key_exists( 'voucher', sscp_gift_methods() );
        ?>
					<?php 
        if ( !empty( $vouchers ) ) {
            ?>
						<div class="sscp-voucher-grid">
							<?php 
            foreach ( $vouchers as $voucher ) {
                ?>
								<?php 
                $remaining_html = sscp_format_credit( $voucher->remaining_amount );
                $remaining_text = wp_strip_all_tags( $remaining_html );
                $expires_text = ( $voucher->date_expires ? mysql2date( get_option( 'date_format' ), $voucher->date_expires ) : __( 'Never', 'relywp-store-credit-wallet' ) );
                ?>
								<div class="sscp-voucher-box">
									<?php 
                if ( $card_on ) {
                    ?>
										<div class="sscp-voucher-card">
											<div class="sscp-voucher-card-canvas"
												data-code="<?php 
                    echo esc_attr( $voucher->code );
                    ?>"
												data-amount="<?php 
                    echo esc_attr( $remaining_text );
                    ?>"></div>
											<button type="button" class="sscp-voucher-card-download"
												data-code="<?php 
                    echo esc_attr( $voucher->code );
                    ?>"
												data-amount="<?php 
                    echo esc_attr( $remaining_text );
                    ?>">
												<?php 
                    echo wp_kses( sscp_get_icon( 'download' ), sscp_icon_kses_allowed() );
                    ?>
												<?php 
                    esc_html_e( 'Save card', 'relywp-store-credit-wallet' );
                    ?>
											</button>
										</div>
									<?php 
                }
                ?>

									<div class="sscp-voucher-box-body">
										<div class="sscp-voucher-box-row">
											<span class="sscp-voucher-box-label"><?php 
                esc_html_e( 'Code', 'relywp-store-credit-wallet' );
                ?></span>
											<code class="sscp-voucher-code"><?php 
                echo esc_html( $voucher->code );
                ?></code>
										</div>
										<div class="sscp-voucher-box-row">
											<span class="sscp-voucher-box-label"><?php 
                esc_html_e( 'Remaining', 'relywp-store-credit-wallet' );
                ?></span>
											<span class="sscp-voucher-box-amount"><?php 
                echo wp_kses_post( $remaining_html );
                ?></span>
										</div>
										<div class="sscp-voucher-box-row">
											<span class="sscp-voucher-box-label"><?php 
                esc_html_e( 'Expires', 'relywp-store-credit-wallet' );
                ?></span>
											<span><?php 
                echo esc_html( $expires_text );
                ?></span>
										</div>
									</div>

									<div class="sscp-voucher-actions">
										<div class="sscp-voucher-actions-primary">
											<button type="button" class="sscp-voucher-action sscp-voucher-apply" data-voucher-id="<?php 
                echo esc_attr( $voucher->id );
                ?>"><?php 
                esc_html_e( 'Apply to cart', 'relywp-store-credit-wallet' );
                ?></button>
											<?php 
                if ( $convert_on ) {
                    ?>
												<button type="button" class="sscp-voucher-action sscp-voucher-action--alt sscp-voucher-convert" data-voucher-id="<?php 
                    echo esc_attr( $voucher->id );
                    ?>" data-remaining="<?php 
                    echo esc_attr( $remaining_text );
                    ?>"><?php 
                    esc_html_e( 'Convert to credit', 'relywp-store-credit-wallet' );
                    ?></button>
											<?php 
                }
                ?>
										</div>
										<?php 
                if ( $gift_voucher_on ) {
                    ?>
											<button type="button" class="sscp-voucher-action sscp-voucher-action--gift sscp-voucher-gift" data-voucher-id="<?php 
                    echo esc_attr( $voucher->id );
                    ?>"><?php 
                    echo wp_kses( sscp_get_icon( 'gift' ), sscp_icon_kses_allowed() );
                    ?> <?php 
                    esc_html_e( 'Gift Voucher', 'relywp-store-credit-wallet' );
                    ?></button>
										<?php 
                }
                ?>
										<span class="sscp-voucher-action-feedback" role="status" aria-live="polite"></span>
									</div>
								</div>
							<?php 
            }
            ?>
						</div>
					<?php 
        } else {
            ?>
						<div class="sscp-tl-empty">
							<span class="sscp-tl-empty-icon"><?php 
            echo wp_kses( sscp_get_icon( 'ticket' ), sscp_icon_kses_allowed() );
            ?></span>
							<span class="sscp-tl-empty-text"><?php 
            esc_html_e( 'You have no active credit vouchers yet.', 'relywp-store-credit-wallet' );
            ?></span>
						</div>
					<?php 
        }
        ?>
				</div>

				<?php 
        if ( $gift_voucher_on && !empty( $vouchers ) ) {
            ?>
					<div class="sscp-voucher-gift-modal" id="sscp-voucher-gift-modal" role="dialog" aria-modal="true" aria-labelledby="sscp-voucher-gift-modal-title" hidden>
						<div class="sscp-voucher-gift-modal-backdrop" data-gift-close></div>
						<div class="sscp-voucher-gift-modal-dialog" role="document">
							<button type="button" class="sscp-voucher-gift-modal-close" data-gift-close aria-label="<?php 
            esc_attr_e( 'Close', 'relywp-store-credit-wallet' );
            ?>">&times;</button>
							<h3 id="sscp-voucher-gift-modal-title"><span class="sscp-gift-emoji"><?php 
            echo wp_kses( sscp_get_icon( 'ticket' ), sscp_icon_kses_allowed() );
            ?></span> <?php 
            esc_html_e( 'Gift a Voucher', 'relywp-store-credit-wallet' );
            ?></h3>
							<p class="sscp-gift-card-desc"><?php 
            esc_html_e( 'Give your active vouchers to someone else. The voucher will be transferred to them.', 'relywp-store-credit-wallet' );
            ?></p>
							<form class="sscp-gift-form" method="post" action="">
								<?php 
            wp_nonce_field( 'sscp_gift', 'sscp_gift_nonce' );
            ?>
								<input type="hidden" name="sscp_gift_submit" value="1" />
								<input type="hidden" name="sscp_gift_action" value="voucher" />
								<div class="sscp-gift-field">
									<label for="sscp-voucher-gift-id"><?php 
            esc_html_e( 'Choose a voucher', 'relywp-store-credit-wallet' );
            ?></label>
									<select id="sscp-voucher-gift-id" name="sscp_gift_voucher_id" required>
										<?php 
            foreach ( $vouchers as $voucher ) {
                ?>
											<option value="<?php 
                echo esc_attr( $voucher->id );
                ?>">
												<?php 
                printf( 
                    /* translators: 1: voucher code, 2: remaining amount */
                    esc_html__( '%1$s - %2$s remaining', 'relywp-store-credit-wallet' ),
                    esc_html( $voucher->code ),
                    esc_html( wp_strip_all_tags( sscp_format_credit( $voucher->remaining_amount ) ) )
                 );
                ?>
											</option>
										<?php 
            }
            ?>
									</select>
								</div>
								<?php 
            sscp_gift_render_recipient_fields( sscp_option_enabled( 'gift_allow_message' ) );
            ?>
								<button type="submit" class="sscp-gift-submit button"><?php 
            esc_html_e( 'Gift voucher', 'relywp-store-credit-wallet' );
            ?></button>
							</form>
						</div>
					</div>
				<?php 
        }
        ?>
			</div>
		<?php 
    }
    ?>

		<?php 
    if ( $gift_on ) {
        ?>
			<div class="sscp-account-panel<?php 
        echo esc_attr( ( 'gift' === $default_tab ? '' : ' sscp-hidden' ) );
        ?>" data-panel="gift">
				<div class="sscp-account-section">
					<h3><?php 
        esc_html_e( 'Gift Store Credit', 'relywp-store-credit-wallet' );
        ?></h3>
					<p class="sscp-gift-intro"><?php 
        esc_html_e( 'Share store credit with someone else. Choose how you would like to send your gift below.', 'relywp-store-credit-wallet' );
        ?></p>
					<?php 
        echo wp_kses( sscp_render_account_gift_panel(), sscp_kses_allowed_html() );
        ?>
				</div>
			</div>
		<?php 
    }
    ?>

		<?php 
    if ( $history_on ) {
        ?>
			<?php 
        $limit = absint( sscp_get_option( 'history_rows' ) );
        $limit = ( $limit ? $limit : 20 );
        $log = sscp_get_user_log( $user_id, $limit );
        $expiring_on = $account_on && function_exists( 'sscp_render_expiring_credits' ) && function_exists( 'sscp_fifo_enabled' ) && sscp_fifo_enabled();
        $expiring_html = ( $expiring_on ? sscp_render_expiring_credits( $user_id, 'account' ) : '' );
        ?>
			<div class="sscp-account-panel<?php 
        echo esc_attr( ( 'history' === $default_tab ? '' : ' sscp-hidden' ) );
        ?>" data-panel="history">
				<?php 
        if ( $expiring_on ) {
            ?>
					<div class="sscp-subtabs">
						<div class="sscp-subtabs-nav" role="tablist" aria-label="<?php 
            esc_attr_e( 'Credit history sections', 'relywp-store-credit-wallet' );
            ?>">
							<button type="button" class="sscp-subtab is-active" data-subpanel="history-log" role="tab" aria-selected="true"><?php 
            esc_html_e( 'Credit History', 'relywp-store-credit-wallet' );
            ?></button>
							<button type="button" class="sscp-subtab" data-subpanel="expiring" role="tab" aria-selected="false"><?php 
            esc_html_e( 'Expiring Credits', 'relywp-store-credit-wallet' );
            ?></button>
						</div>
						<div class="sscp-subpanel" data-subpanel="history-log" role="tabpanel">
							<div class="sscp-account-section">
								<?php 
            echo wp_kses( sscp_render_credit_history_timeline( $log ), sscp_kses_allowed_html() );
            ?>
							</div>
						</div>
						<div class="sscp-subpanel sscp-hidden" data-subpanel="expiring" role="tabpanel">
							<div class="sscp-account-section">
								<p class="sscp-section-intro"><?php 
            esc_html_e( 'Your credit is spent oldest-first, so the amounts closest to expiring are always used before the rest.', 'relywp-store-credit-wallet' );
            ?></p>
								<?php 
            echo wp_kses( $expiring_html, sscp_kses_allowed_html() );
            ?>
							</div>
						</div>
					</div>
				<?php 
        } else {
            ?>
					<div class="sscp-account-section">
						<h3><?php 
            esc_html_e( 'Credit History', 'relywp-store-credit-wallet' );
            ?></h3>
						<?php 
            echo wp_kses( sscp_render_credit_history_timeline( $log ), sscp_kses_allowed_html() );
            ?>
					</div>
				<?php 
        }
        ?>
			</div>
		<?php 
    }
    ?>
		</div><!-- .sscp-account-tabs-content -->
	</div>
	<?php 
}
