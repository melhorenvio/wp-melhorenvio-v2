<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Settings;

use MelhorEnvio\Support\UnitConverter;

final class IntegradorSettingsService {

	private const OPTION_KEY                  = 'melhor_envio_integrador_settings';
	private const LEGACY_HIDE_CALCULATOR      = 'melhorenvio_hide_calculator_product';
	private const LEGACY_CALCULATOR_POSITION  = 'melhor_envio_option_where_show_calculator';
	private const LEGACY_DIMENSION_DEFAULT    = 'melhor_envio_option_dimension_default';
	private const LEGACY_HIDDEN_POSITION      = 'none';
	private const DEFAULT_CALCULATOR_POSITION = 'woocommerce_before_add_to_cart_button';

	public const DOCUMENT_TYPE_BOTH      = 'both';
	public const DOCUMENT_TYPE_CPF_ONLY  = 'cpf_only';
	public const DOCUMENT_TYPE_CNPJ_ONLY = 'cnpj_only';

	private const DOCUMENT_TYPES = [
		self::DOCUMENT_TYPE_BOTH,
		self::DOCUMENT_TYPE_CPF_ONLY,
		self::DOCUMENT_TYPE_CNPJ_ONLY,
	];

	private const CHECKOUT_DEFAULTS = [
		'document_type'        => self::DOCUMENT_TYPE_BOTH,
		'require_number'       => true,
		'require_neighborhood' => true,
		'postcode_autofill'    => true,
	];

	public function getSettings(): array {
		$stored = get_option( self::OPTION_KEY );

		if ( is_array( $stored ) && ! empty( $stored ) ) {
			if ( empty( $stored['dimensions_default'] ) ) {
				$legacy = $this->getLegacySettings();

				if ( ! empty( $legacy['dimensions_default'] ) ) {
					$stored['dimensions_default'] = $legacy['dimensions_default'];
				}
			}

			return $stored;
		}

		return $this->getLegacySettings();
	}

	public function saveSettings( array $settings ): bool {
		$updated = update_option( self::OPTION_KEY, $settings );

		// update_option returns false both on failure and when value is unchanged.
		// If unchanged, consider it a success.
		if ( ! $updated && get_option( self::OPTION_KEY ) === $settings ) {
			return true;
		}

		return (bool) $updated;
	}

	/**
	 * Lojas que salvaram a tela do MI antes do contrato de checkout (ou só com {calculator})
	 * não têm 'checkout' na option: completa com os padrões (both/true/true), que são o
	 * comportamento de antes das configurações existirem. O preenchimento pelo CEP também
	 * nasce ligado.
	 */
	public function getCheckoutSettings(): array {
		$settings = $this->getSettings();
		$checkout = isset( $settings['checkout'] ) && is_array( $settings['checkout'] ) ? $settings['checkout'] : array();

		$checkout = array_merge( self::CHECKOUT_DEFAULTS, $checkout );

		if ( ! in_array( $checkout['document_type'], self::DOCUMENT_TYPES, true ) ) {
			$checkout['document_type'] = self::CHECKOUT_DEFAULTS['document_type'];
		}

		$checkout['require_number']       = (bool) $checkout['require_number'];
		$checkout['require_neighborhood'] = (bool) $checkout['require_neighborhood'];
		$checkout['postcode_autofill']    = $this->toBool( $checkout['postcode_autofill'] ) ?? self::CHECKOUT_DEFAULTS['postcode_autofill'];

		return $checkout;
	}

	public function isPostcodeAutofillEnabled(): bool {
		return $this->getCheckoutSettings()['postcode_autofill'];
	}

	/**
	 * "false", "0" e 0 viram false; null e valores irreconhecíveis viram null.
	 *
	 * @param mixed $value
	 */
	private function toBool( $value ): ?bool {
		return $value === null ? null : filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
	}

	private function getLegacySettings(): array {
		$hideCalculator = get_option( self::LEGACY_HIDE_CALCULATOR );
		$position       = get_option( self::LEGACY_CALCULATOR_POSITION );
		$dimensions     = get_option( self::LEGACY_DIMENSION_DEFAULT );

		if ( $hideCalculator === false && $position === false && $dimensions === false ) {
			return array();
		}

		$settings = array();

		$settings['calculator'] = array(
			'enabled' => ! ( $hideCalculator === '1' || $hideCalculator === 1 || $hideCalculator === true || $position === self::LEGACY_HIDDEN_POSITION ),
		);

		if ( is_string( $position ) && ! empty( $position ) ) {
			$settings['calculator']['position'] = $position === self::LEGACY_HIDDEN_POSITION ? self::DEFAULT_CALCULATOR_POSITION : $position;
		}

		if ( is_array( $dimensions ) && ! empty( $dimensions ) ) {
			$dim = array();

			if ( isset( $dimensions['height'] ) ) {
				$dim['height'] = UnitConverter::toCm( (float) $dimensions['height'] );
			}

			if ( isset( $dimensions['width'] ) ) {
				$dim['width'] = UnitConverter::toCm( (float) $dimensions['width'] );
			}

			if ( isset( $dimensions['length'] ) ) {
				$dim['length'] = UnitConverter::toCm( (float) $dimensions['length'] );
			}

			if ( isset( $dimensions['weight'] ) ) {
				$dim['weight'] = UnitConverter::toKg( (float) $dimensions['weight'] );
			}

			$settings['dimensions_default'] = $dim;
		}

		return $settings;
	}
}
