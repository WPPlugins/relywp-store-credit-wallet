<?php
/**
 * Multi-currency support.
 *
 * Store credit balances are always stored in the shop's base currency. When a
 * WooCommerce currency-switcher plugin is active and the customer is browsing
 * in a different currency, balances, redemption amounts and cashback are
 * converted through that provider's live exchange rates.
 *
 * First-class integrations are provided for the most-used currency switchers,
 * plus a generic fallback for any plugin that filters `woocommerce_currency`:
 *
 *  - WOOCS / FOX – WooCommerce Currency Switcher  (woocommerce-currency-switcher)
 *  - WPML – WooCommerce Multilingual & Multi-Currency (WCML)
 *  - Aelia Currency Switcher
 *  - CURCY – Multi Currency for WooCommerce (VillaTheme / woo-multi-currency)
 *  - YayCurrency – Multi-Currency Switcher
 *  - Generic fallback: active-currency detection still works, conversion falls
 *    open to the stored amount with an audit-log warning.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether multi-currency conversion is enabled.
 *
 * Conversion is applied automatically whenever a supported switcher is active.
 * Use the filter to force it off.
 *
 * @return bool
 */
function sscp_mc_enabled() {
	return (bool) apply_filters( 'sscp_mc_enabled', true );
}

/**
 * Detect the active currency-switcher provider.
 *
 * @return string One of: woocs|wcml|aelia|curcy|yay|generic|none.
 */
function sscp_mc_get_provider() {
	static $provider = null;

	if ( null !== $provider ) {
		return $provider;
	}

	if ( ! sscp_mc_enabled() ) {
		$provider = 'none';
		return $provider;
	}

	if ( class_exists( 'WOOCS' ) || isset( $GLOBALS['WOOCS'] ) ) {
		$provider = 'woocs';
	} elseif (
		( class_exists( 'woocommerce_wpml' ) || isset( $GLOBALS['woocommerce_wpml'] ) )
		&& isset( $GLOBALS['woocommerce_wpml'] )
		&& ! empty( $GLOBALS['woocommerce_wpml']->multi_currency )
	) {
		$provider = 'wcml';
	} elseif ( class_exists( '\Aelia\WC\CurrencySwitcher\WC_Aelia_CurrencySwitcher' ) || class_exists( 'WC_Aelia_CurrencySwitcher' ) ) {
		$provider = 'aelia';
	} elseif ( class_exists( 'WOOMULTI_CURRENCY_F' ) || class_exists( 'WOOMULTI_CURRENCY' ) || function_exists( 'wmc_get_price' ) ) {
		$provider = 'curcy';
	} elseif ( defined( 'YAY_CURRENCY_VERSION' ) || class_exists( '\Yay_Currency\Helpers\Helper' ) || function_exists( 'yay_get_current_currency' ) ) {
		$provider = 'yay';
	} elseif (
		function_exists( 'get_woocommerce_currency' )
		&& get_option( 'woocommerce_currency' ) !== get_woocommerce_currency()
	) {
		// Some other plugin is filtering the active currency.
		$provider = 'generic';
	} else {
		$provider = 'none';
	}

	$provider = apply_filters( 'sscp_mc_provider', $provider );

	return $provider;
}

/**
 * The shop's base currency. All store credit balances are stored in this.
 *
 * @return string Currency code.
 */
function sscp_mc_get_base_currency() {
	$provider = sscp_mc_get_provider();
	$base     = '';

	switch ( $provider ) {
		case 'woocs':
			// Read the currency WOOCS flags as its base ("etalon") rather than its
			// default_currency property: WOOCS overwrites that property with an
			// order's currency whenever an order is completed or its completed email
			// is sent, so for the rest of that request (a cron batch of renewals, a
			// completed order awarding cashback) it no longer names the base and
			// every conversion from that currency would silently run at 1:1.
			if ( isset( $GLOBALS['WOOCS'] ) && method_exists( $GLOBALS['WOOCS'], 'get_currencies' ) ) {
				foreach ( (array) $GLOBALS['WOOCS']->get_currencies() as $code => $data ) {
					if ( ! empty( $data['is_etalon'] ) ) {
						$base = (string) $code;
						break;
					}
				}
			}
			// The free edition's get_currencies() returns only the first two
			// currencies, which need not include the base; the saved list has all.
			if ( ! $base ) {
				foreach ( (array) get_option( 'woocs', array() ) as $code => $data ) {
					if ( is_array( $data ) && ! empty( $data['is_etalon'] ) ) {
						$base = (string) $code;
						break;
					}
				}
			}
			if ( ! $base && isset( $GLOBALS['WOOCS'] ) && ! empty( $GLOBALS['WOOCS']->default_currency ) ) {
				$base = $GLOBALS['WOOCS']->default_currency;
			}
			break;

		case 'wcml':
			if ( isset( $GLOBALS['woocommerce_wpml']->settings['default_currency'] ) ) {
				$base = $GLOBALS['woocommerce_wpml']->settings['default_currency'];
			}
			break;
	}

	if ( ! $base ) {
		// The raw option is the true base; switchers only filter the runtime value.
		$base = get_option( 'woocommerce_currency' );
	}

	return (string) apply_filters( 'sscp_mc_base_currency', $base );
}

/**
 * The currency the customer is currently viewing.
 *
 * @return string Currency code.
 */
function sscp_mc_get_active_currency() {
	$base = sscp_mc_get_base_currency();

	// The admin area always works in the base currency.
	if ( is_admin() && ! wp_doing_ajax() ) {
		return $base;
	}

	$provider = sscp_mc_get_provider();
	$active   = $base;

	switch ( $provider ) {
		case 'woocs':
			if ( isset( $GLOBALS['WOOCS'] ) && ! empty( $GLOBALS['WOOCS']->current_currency ) ) {
				$active = $GLOBALS['WOOCS']->current_currency;
			}
			break;

		case 'wcml':
			$wpml = isset( $GLOBALS['woocommerce_wpml'] ) ? $GLOBALS['woocommerce_wpml'] : null;
			if ( $wpml && ! empty( $wpml->multi_currency ) && method_exists( $wpml->multi_currency, 'get_client_currency' ) ) {
				$active = $wpml->multi_currency->get_client_currency();
			}
			break;

		case 'curcy':
			if ( sscp_mc_curcy_data() ) {
				$data = sscp_mc_curcy_data();
				if ( $data && method_exists( $data, 'get_current_currency' ) ) {
					$active = $data->get_current_currency();
				}
			}
			break;

		case 'yay':
			$active = sscp_mc_yay_active_currency();
			break;

		case 'aelia':
		case 'generic':
		default:
			if ( function_exists( 'get_woocommerce_currency' ) ) {
				$active = get_woocommerce_currency();
			}
			break;
	}

	return $active ? (string) $active : $base;
}

/**
 * Whether conversion is currently active (a non-base currency is in use).
 *
 * @return bool
 */
function sscp_mc_is_active() {
	if ( ! sscp_mc_enabled() ) {
		return false;
	}

	if ( is_admin() && ! wp_doing_ajax() ) {
		return false;
	}

	if ( 'none' === sscp_mc_get_provider() ) {
		return false;
	}

	$base   = sscp_mc_get_base_currency();
	$active = sscp_mc_get_active_currency();

	if ( ! ( $active && $base && $active !== $base ) ) {
		return false;
	}

	// Only treat conversion as active when a usable rate exists for the active
	// currency. If it cannot be determined we fail closed: balances stay in, and
	// are shown/redeemed in, the base currency rather than being mis-valued 1:1.
	return sscp_mc_get_rate( $active ) > 0;
}

/**
 * Exchange rate: how many units of $currency equal 1 unit of the base currency.
 *
 * @param string|null $currency Target currency. Defaults to the active currency.
 * @return float
 */
function sscp_mc_get_rate( $currency = null ) {
	$base = sscp_mc_get_base_currency();

	if ( null === $currency ) {
		$currency = sscp_mc_get_active_currency();
	}

	if ( ! $currency || $currency === $base ) {
		return 1.0;
	}

	$provider = sscp_mc_get_provider();
	$rate     = 0.0;

	switch ( $provider ) {
		case 'woocs':
			if ( isset( $GLOBALS['WOOCS'] ) && method_exists( $GLOBALS['WOOCS'], 'get_currencies' ) ) {
				$currencies = $GLOBALS['WOOCS']->get_currencies();
				if ( isset( $currencies[ $currency ]['rate'] ) ) {
					$rate = (float) $currencies[ $currency ]['rate'];
				}
			}
			break;

		case 'wcml':
			$wpml = isset( $GLOBALS['woocommerce_wpml'] ) ? $GLOBALS['woocommerce_wpml'] : null;
			if ( $wpml && ! empty( $wpml->multi_currency ) && method_exists( $wpml->multi_currency, 'get_exchange_rates' ) ) {
				$rates = $wpml->multi_currency->get_exchange_rates();
				if ( isset( $rates[ $currency ] ) ) {
					$rate = (float) $rates[ $currency ];
				}
			}
			break;

		case 'aelia':
			// Aelia exposes a conversion filter; convert 1 base unit to get the rate.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party (Aelia Currency Switcher) filter hook.
			$rate = (float) apply_filters( 'wc_aelia_cs_convert', 1.0, $base, $currency );
			break;

		case 'curcy':
			$rate = sscp_mc_curcy_rate( $currency );
			break;

		case 'yay':
			$rate = sscp_mc_yay_rate( $currency );
			break;

		case 'generic':
		default:
			$rate = 0.0;
			break;
	}

	/**
	 * Filter the resolved exchange rate. Integrations can supply a rate for the
	 * generic provider, or override a detected one, here.
	 *
	 * @param float  $rate     Rate (0 when none could be determined).
	 * @param string $currency Target currency.
	 * @param string $base     Base currency.
	 * @param string $provider Detected provider.
	 */
	$rate = (float) apply_filters( 'sscp_mc_rate', $rate, $currency, $base, $provider );

	if ( $rate <= 0 ) {
		// No reliable rate. Return 0 to signal "cannot convert" so callers keep
		// the amount in the base currency instead of silently applying a 1:1
		// rate, which would badly mis-value credit between currencies.
		sscp_mc_log_fallback( $currency, $provider );
		return 0.0;
	}

	return $rate;
}

/**
 * Convert a base-currency amount into another currency (default: active).
 *
 * @param float       $amount   Amount in the base currency.
 * @param string|null $currency Target currency. Defaults to the active currency.
 * @return float
 */
function sscp_mc_convert( $amount, $currency = null ) {
	$amount = (float) $amount;

	if ( ! sscp_mc_enabled() || 0.0 === $amount ) {
		return $amount;
	}

	$rate = sscp_mc_get_rate( $currency );
	if ( $rate <= 0 ) {
		// No reliable rate - do not convert; keep the base-currency amount.
		return round( $amount, 4 );
	}

	return round( $amount * $rate, 4 );
}

/**
 * Convert an amount in another currency (default: active) back to base.
 *
 * @param float       $amount   Amount in $currency.
 * @param string|null $currency Source currency. Defaults to the active currency.
 * @return float
 */
function sscp_mc_convert_to_base( $amount, $currency = null ) {
	$amount = (float) $amount;

	if ( ! sscp_mc_enabled() || 0.0 === $amount ) {
		return $amount;
	}

	$rate = sscp_mc_get_rate( $currency );
	if ( $rate <= 0 ) {
		// No reliable rate. Return the amount unchanged (treat it as already base)
		// rather than zeroing it: when conversion is unavailable sscp_mc_is_active()
		// is false, so amounts are handled in the base currency to begin with and
		// this is only reached for the rare mismatch of a stored non-base amount
		// with a now-missing rate, where preserving the nominal value is safest.
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic for a rare misconfiguration; gated on WP_DEBUG.
			error_log( sprintf( 'SSCP: no exchange rate for currency "%s"; amount %s left unconverted to base.', (string) $currency, (string) $amount ) );
		}
		return $amount;
	}

	return round( $amount / $rate, 4 );
}

/* -------------------------------------------------------------------------
 * Provider-specific helpers
 * ---------------------------------------------------------------------- */

/**
 * Resolve CURCY's data singleton across the free and premium builds.
 *
 * The premium plugin exposes WOOMULTI_CURRENCY_Data while the free plugin
 * (woo-multi-currency) names the same class WOOMULTI_CURRENCY_F_Data. Both
 * provide get_ins(), get_current_currency() and get_list_currencies().
 *
 * @return object|null The data instance, or null when unavailable.
 */
function sscp_mc_curcy_data() {
	foreach ( array( 'WOOMULTI_CURRENCY_Data', 'WOOMULTI_CURRENCY_F_Data' ) as $class ) {
		if ( class_exists( $class ) && method_exists( $class, 'get_ins' ) ) {
			$data = call_user_func( array( $class, 'get_ins' ) );
			if ( $data ) {
				return $data;
			}
		}
	}

	return null;
}

/**
 * Active currency for CURCY (VillaTheme Multi Currency).
 *
 * @param string $currency Target currency.
 * @return float Rate, or 0 when unknown.
 */
function sscp_mc_curcy_rate( $currency ) {
	if ( sscp_mc_curcy_data() ) {
		$data = sscp_mc_curcy_data();

		if ( $data && method_exists( $data, 'get_list_currencies' ) ) {
			$list = $data->get_list_currencies();
			if ( isset( $list[ $currency ]['rate'] ) && (float) $list[ $currency ]['rate'] > 0 ) {
				return (float) $list[ $currency ]['rate'];
			}
		}
	}

	// Fallback to the live filter for the active currency only.
	if ( function_exists( 'wmc_get_price' ) && $currency === sscp_mc_get_active_currency() ) {
		$rate = (float) wmc_get_price( 1 );
		if ( $rate > 0 ) {
			return $rate;
		}
	}

	return 0.0;
}

/**
 * Active currency code for YayCurrency.
 *
 * @return string
 */
function sscp_mc_yay_active_currency() {
	if ( class_exists( '\Yay_Currency\Helpers\Helper' ) && method_exists( '\Yay_Currency\Helpers\Helper', 'getCurrentCurrency' ) ) {
		$current = \Yay_Currency\Helpers\Helper::getCurrentCurrency();
		$code    = sscp_mc_yay_value( $current, 'currency' );
		if ( $code ) {
			return $code;
		}
	}

	if ( function_exists( 'yay_get_current_currency' ) ) {
		return (string) yay_get_current_currency();
	}

	return function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
}

/**
 * Exchange rate for YayCurrency.
 *
 * @param string $currency Target currency.
 * @return float
 */
function sscp_mc_yay_rate( $currency ) {
	if ( class_exists( '\Yay_Currency\Helpers\Helper' ) && method_exists( '\Yay_Currency\Helpers\Helper', 'getCurrentCurrency' ) ) {
		$current = \Yay_Currency\Helpers\Helper::getCurrentCurrency();
		$code    = sscp_mc_yay_value( $current, 'currency' );
		$rate    = (float) sscp_mc_yay_value( $current, 'rate' );

		if ( $code === $currency && $rate > 0 ) {
			return $rate;
		}
	}

	// Not the active currency: Yay's currencies list carries a per-currency
	// rate, so look the code up there. Stays fail-closed (0.0) when the list
	// does not know the code either.
	if ( class_exists( '\Yay_Currency\Helpers\Helper' ) && method_exists( '\Yay_Currency\Helpers\Helper', 'getCurrencies' ) ) {
		$list = \Yay_Currency\Helpers\Helper::getCurrencies();
		if ( is_array( $list ) ) {
			foreach ( $list as $item ) {
				if ( sscp_mc_yay_value( $item, 'currency' ) !== $currency ) {
					continue;
				}

				$rate = (float) sscp_mc_yay_value( $item, 'rate' );
				if ( $rate > 0 ) {
					return $rate;
				}
				break;
			}
		}
	}

	return 0.0;
}

/**
 * Read a value from a YayCurrency currency object or array.
 *
 * @param mixed  $currency Currency object/array.
 * @param string $key      Property/key name.
 * @return mixed
 */
function sscp_mc_yay_value( $currency, $key ) {
	if ( is_object( $currency ) && isset( $currency->$key ) ) {
		return $currency->$key;
	}

	if ( is_array( $currency ) && isset( $currency[ $key ] ) ) {
		return $currency[ $key ];
	}

	return null;
}

/**
 * Log a conversion fallback for auditing.
 *
 * @param string $currency Target currency that could not be converted.
 * @param string $provider Detected provider.
 */
function sscp_mc_log_fallback( $currency, $provider ) {
	// De-duplicate per request: the rate is now consulted on every is_active()
	// check, so without this a single page load could log the same fallback
	// dozens of times.
	static $logged = array();
	$dedupe_key    = $provider . ':' . $currency;
	if ( isset( $logged[ $dedupe_key ] ) ) {
		return;
	}
	$logged[ $dedupe_key ] = true;

	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log(
			sprintf(
				'[RelyWP Store Credit] Multi-currency: no conversion rate for "%s" via provider "%s"; using the stored amount unchanged.',
				$currency,
				$provider
			)
		);
	}

	/**
	 * Fires when a currency conversion cannot be performed and falls open.
	 *
	 * @param string $currency Target currency.
	 * @param string $provider Detected provider.
	 */
	do_action( 'sscp_mc_conversion_fallback', $currency, $provider );
}

/* -------------------------------------------------------------------------
 * Display / status helpers (used by the admin Multi-Currency tab)
 * ---------------------------------------------------------------------- */

/**
 * Human-readable name for a provider key.
 *
 * @param string|null $provider Provider key. Defaults to the detected provider.
 * @return string
 */
function sscp_mc_get_provider_label( $provider = null ) {
	if ( null === $provider ) {
		$provider = sscp_mc_get_provider();
	}

	$labels = array(
		'woocs'   => __( 'WOOCS – WooCommerce Currency Switcher (FOX)', 'relywp-store-credit-wallet' ),
		'wcml'    => __( 'WPML – WooCommerce Multilingual & Multi-Currency', 'relywp-store-credit-wallet' ),
		'aelia'   => __( 'Aelia Currency Switcher', 'relywp-store-credit-wallet' ),
		'curcy'   => __( 'CURCY – Multi Currency for WooCommerce (VillaTheme)', 'relywp-store-credit-wallet' ),
		'yay'     => __( 'YayCurrency – Multi-Currency Switcher', 'relywp-store-credit-wallet' ),
		'generic' => __( 'Generic currency switcher', 'relywp-store-credit-wallet' ),
		'none'    => __( 'No currency switcher detected', 'relywp-store-credit-wallet' ),
	);

	return isset( $labels[ $provider ] ) ? $labels[ $provider ] : $provider;
}

/**
 * The list of currency codes the active provider exposes.
 *
 * @return string[] Currency codes. Always includes the base currency.
 */
function sscp_mc_get_currency_codes() {
	$provider = sscp_mc_get_provider();
	$codes    = array();

	switch ( $provider ) {
		case 'woocs':
			if ( isset( $GLOBALS['WOOCS'] ) && method_exists( $GLOBALS['WOOCS'], 'get_currencies' ) ) {
				$codes = array_keys( (array) $GLOBALS['WOOCS']->get_currencies() );
			}
			break;

		case 'wcml':
			$wpml = isset( $GLOBALS['woocommerce_wpml'] ) ? $GLOBALS['woocommerce_wpml'] : null;
			if ( $wpml && ! empty( $wpml->multi_currency ) && method_exists( $wpml->multi_currency, 'get_currency_codes' ) ) {
				$codes = (array) $wpml->multi_currency->get_currency_codes();
			} elseif ( $wpml && ! empty( $wpml->multi_currency ) && method_exists( $wpml->multi_currency, 'get_currencies' ) ) {
				$codes = array_keys( (array) $wpml->multi_currency->get_currencies() );
			}
			break;

		case 'curcy':
			if ( sscp_mc_curcy_data() ) {
				$data = sscp_mc_curcy_data();
				if ( $data && method_exists( $data, 'get_list_currencies' ) ) {
					$codes = array_keys( (array) $data->get_list_currencies() );
				}
			}
			break;

		case 'aelia':
			$settings = get_option( 'wc_aelia_currency_switcher', array() );
			if ( is_array( $settings ) && ! empty( $settings['enabled_currencies'] ) ) {
				$codes = (array) $settings['enabled_currencies'];
			}
			break;

		case 'yay':
			if ( class_exists( '\Yay_Currency\Helpers\Helper' ) && method_exists( '\Yay_Currency\Helpers\Helper', 'getCurrencies' ) ) {
				$list = \Yay_Currency\Helpers\Helper::getCurrencies();
				if ( is_array( $list ) ) {
					foreach ( $list as $item ) {
						$code = sscp_mc_yay_value( $item, 'currency' );
						if ( $code ) {
							$codes[] = $code;
						}
					}
				}
			}
			break;
	}

	$base = sscp_mc_get_base_currency();
	if ( $base ) {
		$codes[] = $base;
	}

	$active = sscp_mc_get_active_currency();
	if ( $active ) {
		$codes[] = $active;
	}

	$codes = array_values( array_unique( array_filter( $codes ) ) );

	return apply_filters( 'sscp_mc_currency_codes', $codes );
}

/**
 * A table-ready list of currencies with their rate relative to the base.
 *
 * @return array[] Each row: code, rate, symbol, is_base, is_active.
 */
function sscp_mc_get_currency_table() {
	$base   = sscp_mc_get_base_currency();
	$active = sscp_mc_get_active_currency();
	$rows   = array();

	foreach ( sscp_mc_get_currency_codes() as $code ) {
		$rows[] = array(
			'code'      => $code,
			'rate'      => ( $code === $base ) ? 1.0 : sscp_mc_get_rate( $code ),
			'symbol'    => function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol( $code ) ) : '',
			'is_base'   => ( $code === $base ),
			'is_active' => ( $code === $active ),
		);
	}

	return $rows;
}

