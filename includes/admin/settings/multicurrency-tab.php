<?php
/**
 * Multi-Currency status & information settings tab.
 *
 * This tab is informational: store credit is always stored in the shop's base
 * currency, and converted on the fly when a supported currency switcher is
 * active. It mirrors the status overview shown by similar wallet plugins.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the Multi-Currency settings tab.
 */
function sscp_settings_tab_multicurrency() {
	$provider     = sscp_mc_get_provider();
	$has_provider = ( 'none' !== $provider );
	$base         = sscp_mc_get_base_currency();
	?>
	<h3><?php esc_html_e( 'Multi-Currency', 'relywp-store-credit-wallet' ); ?></h3>
	<p>
		<?php esc_html_e( 'Store credit balances are always stored in your shop\'s base currency. When a supported currency switcher is active, balances, redemption amounts and cashback are automatically converted through the switcher\'s live exchange rates so customers always see correct values.', 'relywp-store-credit-wallet' ); ?>
	</p>

	<?php sscp_section_open( esc_html__( 'Detected currency switcher', 'relywp-store-credit-wallet' ), '', 'sscp-settings-section--master' ); ?>

		<?php if ( $has_provider && 'generic' !== $provider ) : ?>
			<p class="sscp-integration-status sscp-integration-status--active">
				<span class="dashicons dashicons-yes-alt"></span>
				<?php
				printf(
					/* translators: %s: currency switcher plugin name. */
					esc_html__( '%s detected and connected.', 'relywp-store-credit-wallet' ),
					'<strong>' . esc_html( sscp_mc_get_provider_label( $provider ) ) . '</strong>'
				);
				?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Live exchange rates from this plugin are used to convert store credit for your customers.', 'relywp-store-credit-wallet' ); ?>
			</p>
		<?php elseif ( 'generic' === $provider ) : ?>
			<p class="sscp-integration-status sscp-integration-status--warning">
				<span class="dashicons dashicons-warning"></span>
				<?php esc_html_e( 'A generic currency switcher was detected.', 'relywp-store-credit-wallet' ); ?>
			</p>
			<p class="description">
				<?php esc_html_e( 'The active currency is detected, but no live exchange rate could be read from this plugin. Store credit amounts will be shown using the stored value without conversion. For automatic conversion, use one of the supported switchers listed below.', 'relywp-store-credit-wallet' ); ?>
			</p>
		<?php else : ?>
			<p class="sscp-integration-status sscp-integration-status--inactive">
				<span class="dashicons dashicons-marker"></span>
				<?php esc_html_e( 'No currency switcher detected.', 'relywp-store-credit-wallet' ); ?>
			</p>
			<p class="description">
				<?php
				printf(
					/* translators: %s: base currency code. */
					esc_html__( 'Your store is running in a single currency (%s). Multi-currency conversion will activate automatically when a supported currency switcher is installed.', 'relywp-store-credit-wallet' ),
					'<strong>' . esc_html( $base ) . '</strong>'
				);
				?>
			</p>
		<?php endif; ?>

	<?php sscp_section_close(); ?>

	<?php if ( $has_provider ) : ?>
		<?php
		$active = sscp_mc_get_active_currency();
		$rows   = sscp_mc_get_currency_table();
		?>
		<?php sscp_section_open( esc_html__( 'Currencies & exchange rates', 'relywp-store-credit-wallet' ), esc_html__( 'Rates are shown relative to the base currency (1 base unit = rate).', 'relywp-store-credit-wallet' ) ); ?>

			<div class="sscp-mc-summary">
				<div class="sscp-mc-summary-item">
					<span class="sscp-mc-summary-label"><?php esc_html_e( 'Base currency', 'relywp-store-credit-wallet' ); ?></span>
					<span class="sscp-mc-summary-value"><?php echo esc_html( $base ); ?></span>
				</div>
				<div class="sscp-mc-summary-item">
					<span class="sscp-mc-summary-label"><?php esc_html_e( 'Customer is viewing', 'relywp-store-credit-wallet' ); ?></span>
					<span class="sscp-mc-summary-value"><?php echo esc_html( $active ); ?></span>
				</div>
				<div class="sscp-mc-summary-item">
					<span class="sscp-mc-summary-label"><?php esc_html_e( 'Provider', 'relywp-store-credit-wallet' ); ?></span>
					<span class="sscp-mc-summary-value"><?php echo esc_html( sscp_mc_get_provider_label( $provider ) ); ?></span>
				</div>
			</div>

			<?php if ( ! empty( $rows ) ) : ?>
				<table class="widefat striped sscp-mc-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Currency', 'relywp-store-credit-wallet' ); ?></th>
							<th><?php esc_html_e( 'Symbol', 'relywp-store-credit-wallet' ); ?></th>
							<th><?php esc_html_e( 'Rate (per 1 base)', 'relywp-store-credit-wallet' ); ?></th>
							<th><?php esc_html_e( 'Example: 100 credit', 'relywp-store-credit-wallet' ); ?></th>
							<th><?php esc_html_e( 'Status', 'relywp-store-credit-wallet' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<?php $example = wc_price( 100 * (float) $row['rate'], array( 'currency' => $row['code'] ) ); ?>
							<tr class="<?php echo esc_attr( $row['is_active'] ? 'sscp-mc-row-active' : '' ); ?>">
								<td><strong><?php echo esc_html( $row['code'] ); ?></strong></td>
								<td><?php echo esc_html( $row['symbol'] ); ?></td>
								<td><?php echo esc_html( rtrim( rtrim( number_format( (float) $row['rate'], 4 ), '0' ), '.' ) ); ?></td>
								<td><?php echo wp_kses_post( $example ); ?></td>
								<td>
									<?php if ( $row['is_base'] ) : ?>
										<span class="sscp-mc-badge sscp-mc-badge--base"><?php esc_html_e( 'Base', 'relywp-store-credit-wallet' ); ?></span>
									<?php endif; ?>
									<?php if ( $row['is_active'] ) : ?>
										<span class="sscp-mc-badge sscp-mc-badge--active"><?php esc_html_e( 'Active', 'relywp-store-credit-wallet' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

		<?php sscp_section_close(); ?>
	<?php endif; ?>

	<?php sscp_section_open( esc_html__( 'Supported currency switchers', 'relywp-store-credit-wallet' ), esc_html__( 'First-class conversion is provided for these plugins. Any other plugin that changes the active WooCommerce currency is supported via a generic fallback.', 'relywp-store-credit-wallet' ) ); ?>
		<ul class="sscp-feature-list">
			<li><span class="dashicons dashicons-<?php echo esc_attr( 'yay' === $provider ? 'yes-alt' : 'yes' ); ?>"></span> <?php esc_html_e( 'YayCurrency – Multi-Currency Switcher', 'relywp-store-credit-wallet' ); ?></li>
			<li><span class="dashicons dashicons-<?php echo esc_attr( 'woocs' === $provider ? 'yes-alt' : 'yes' ); ?>"></span> <?php esc_html_e( 'WOOCS – WooCommerce Currency Switcher (FOX)', 'relywp-store-credit-wallet' ); ?></li>
			<li><span class="dashicons dashicons-<?php echo esc_attr( 'wcml' === $provider ? 'yes-alt' : 'yes' ); ?>"></span> <?php esc_html_e( 'WPML – WooCommerce Multilingual & Multi-Currency (WCML)', 'relywp-store-credit-wallet' ); ?></li>
			<li><span class="dashicons dashicons-<?php echo esc_attr( 'curcy' === $provider ? 'yes-alt' : 'yes' ); ?>"></span> <?php esc_html_e( 'CURCY – Multi Currency for WooCommerce (VillaTheme)', 'relywp-store-credit-wallet' ); ?></li>
			<li><span class="dashicons dashicons-<?php echo esc_attr( 'aelia' === $provider ? 'yes-alt' : 'yes' ); ?>"></span> <?php esc_html_e( 'Aelia Currency Switcher', 'relywp-store-credit-wallet' ); ?></li>
			<li><span class="dashicons dashicons-<?php echo esc_attr( 'generic' === $provider ? 'yes-alt' : 'yes' ); ?>"></span> <?php esc_html_e( 'Generic fallback for any other currency switcher', 'relywp-store-credit-wallet' ); ?></li>
		</ul>
	<?php sscp_section_close(); ?>
	<?php
}
