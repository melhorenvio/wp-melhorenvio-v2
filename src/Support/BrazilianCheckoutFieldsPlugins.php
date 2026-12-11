<?php

declare(strict_types=1);

namespace MelhorEnvio\Support;

// Plugins de campos de checkout brasileiros que, quando ativos, assumem os campos e o endereço do checkout.
final class BrazilianCheckoutFieldsPlugins {

	private const CONSTANTS = array(
		'WC_BETTER_SHIPPING_CALCULATOR_FOR_BRAZIL_FILE', // Calculadora de Frete e Campos Checkout para o Brasil (Link Nacional)
		'CSBMW_PLUGIN_FILE',                              // Brazilian Market on WooCommerce (claudiosanches)
	);

	public static function isActive(): bool {
		foreach ( self::CONSTANTS as $constant ) {
			if ( defined( $constant ) ) {
				return true;
			}
		}

		return false;
	}
}
