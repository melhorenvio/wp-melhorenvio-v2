<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Settings;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Settings\IntegradorSettingsService;
use MelhorEnvio\Tests\TestCase;

final class IntegradorSettingsServiceTest extends TestCase {

	private const OPTION_KEY = 'melhor_envio_integrador_settings';

	private const CHECKOUT_DEFAULTS = array(
		'document_type'        => 'both',
		'require_number'       => true,
		'require_neighborhood' => true,
		'postcode_autofill'    => true,
	);

	private IntegradorSettingsService $service;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wc_get_dimension' )->alias(
			static function ( $value, $toUnit, $fromUnit = '' ) {
				return $value * array( 'cm' => 1.0, 'mm' => 0.1, 'in' => 2.54 )[ $fromUnit ];
			}
		);
		Functions\when( 'wc_get_weight' )->alias(
			static function ( $value, $toUnit, $fromUnit = '' ) {
				return $value * array( 'kg' => 1.0, 'g' => 0.001, 'lbs' => 0.5 )[ $fromUnit ];
			}
		);

		$this->service = new IntegradorSettingsService();
	}

	public function test_get_settings_returns_stored_settings(): void {
		$stored = array( 'calculator' => array( 'enabled' => true ) );
		$this->givenOptions( array( self::OPTION_KEY => $stored ) );

		self::assertSame( $stored, $this->service->getSettings() );
	}

	public function test_stored_settings_without_dimensions_use_legacy_dimensions(): void {
		$this->givenOptions(
			array(
				self::OPTION_KEY                        => array( 'calculator' => array( 'enabled' => true ) ),
				'melhor_envio_option_dimension_default' => array(
					'height' => '10',
					'width'  => '20',
					'length' => '30',
					'weight' => '2',
				),
			)
		);

		self::assertSame(
			array(
				'calculator'         => array( 'enabled' => true ),
				'dimensions_default' => array(
					'height' => 10.0,
					'width'  => 20.0,
					'length' => 30.0,
					'weight' => 2.0,
				),
			),
			$this->service->getSettings()
		);
	}

	public function test_stored_dimensions_win_over_legacy_dimensions(): void {
		$stored = array(
			'dimensions_default' => array(
				'height' => 5,
				'width'  => 6,
				'length' => 7,
				'weight' => 0.8,
			),
		);

		$this->givenOptions(
			array(
				self::OPTION_KEY                        => $stored,
				'melhor_envio_option_dimension_default' => array( 'width' => '20' ),
			)
		);

		self::assertSame( $stored, $this->service->getSettings() );
	}

	public function test_get_settings_returns_empty_array_when_nothing_is_stored(): void {
		$this->givenOptions( array() );

		self::assertSame( array(), $this->service->getSettings() );
	}

	/**
	 * @dataProvider unusableStoredValues
	 *
	 * @param mixed $stored
	 */
	public function test_get_settings_falls_back_to_legacy_when_stored_value_is_unusable( $stored ): void {
		$this->givenOptions(
			array(
				self::OPTION_KEY                              => $stored,
				'melhor_envio_option_where_show_calculator' => 'woocommerce_after_add_to_cart_form',
			)
		);

		self::assertSame(
			array(
				'calculator' => array(
					'enabled'  => true,
					'position' => 'woocommerce_after_add_to_cart_form',
				),
			),
			$this->service->getSettings()
		);
	}

	public function unusableStoredValues(): array {
		return array(
			'empty array' => array( array() ),
			'string'      => array( 'serialized' ),
			'empty str'   => array( '' ),
		);
	}

	/**
	 * @dataProvider hiddenCalculatorValues
	 *
	 * @param mixed $hidden
	 */
	public function test_legacy_hide_calculator_disables_calculator( $hidden ): void {
		$this->givenOptions( array( 'melhorenvio_hide_calculator_product' => $hidden ) );

		self::assertSame( array( 'calculator' => array( 'enabled' => false ) ), $this->service->getSettings() );
	}

	public function hiddenCalculatorValues(): array {
		return array(
			'string one' => array( '1' ),
			'int one'    => array( 1 ),
			'true'       => array( true ),
		);
	}

	/**
	 * @dataProvider visibleCalculatorValues
	 *
	 * @param mixed $hidden
	 */
	public function test_legacy_hide_calculator_keeps_calculator_enabled_for_other_values( $hidden ): void {
		$this->givenOptions( array( 'melhorenvio_hide_calculator_product' => $hidden ) );

		self::assertSame( array( 'calculator' => array( 'enabled' => true ) ), $this->service->getSettings() );
	}

	public function visibleCalculatorValues(): array {
		return array(
			'string zero'  => array( '0' ),
			'empty string' => array( '' ),
			'int zero'     => array( 0 ),
			'yes'          => array( 'yes' ),
		);
	}

	/**
	 * @dataProvider invalidPositions
	 *
	 * @param mixed $position
	 */
	public function test_legacy_position_is_ignored_when_not_a_non_empty_string( $position ): void {
		$this->givenOptions(
			array(
				'melhorenvio_hide_calculator_product'         => '0',
				'melhor_envio_option_where_show_calculator' => $position,
			)
		);

		self::assertSame( array( 'calculator' => array( 'enabled' => true ) ), $this->service->getSettings() );
	}

	public function invalidPositions(): array {
		return array(
			'empty string' => array( '' ),
			'array'        => array( array( 'x' ) ),
			'int'          => array( 1 ),
		);
	}

	public function test_legacy_none_position_disables_calculator_with_default_position(): void {
		$this->givenOptions(
			array(
				'melhorenvio_hide_calculator_product'         => '0',
				'melhor_envio_option_where_show_calculator' => 'none',
			)
		);

		self::assertSame(
			array(
				'calculator' => array(
					'enabled'  => false,
					'position' => 'woocommerce_before_add_to_cart_button',
				),
			),
			$this->service->getSettings()
		);
	}

	public function test_legacy_dimensions_are_cast_to_float(): void {
		$this->givenOptions(
			array(
				'melhor_envio_option_dimension_default' => array(
					'height' => '10',
					'width'  => '20.5',
					'length' => 30,
					'weight' => '1,5',
				),
			)
		);

		self::assertSame(
			array(
				'calculator'         => array( 'enabled' => true ),
				'dimensions_default' => array(
					'height' => 10.0,
					'width'  => 20.5,
					'length' => 30.0,
					'weight' => 1.0,
				),
			),
			$this->service->getSettings()
		);
	}

	public function test_legacy_dimensions_are_converted_from_store_units_to_cm_and_kg(): void {
		$this->givenOptions(
			array(
				'woocommerce_dimension_unit'            => 'in',
				'woocommerce_weight_unit'               => 'g',
				'melhor_envio_option_dimension_default' => array(
					'height' => '10',
					'width'  => '20',
					'length' => '30',
					'weight' => '800',
				),
			)
		);

		self::assertEqualsWithDelta(
			array(
				'height' => 25.4,
				'width'  => 50.8,
				'length' => 76.2,
				'weight' => 0.8,
			),
			$this->service->getSettings()['dimensions_default'],
			0.0001
		);
	}

	public function test_legacy_dimensions_keep_only_known_keys_present(): void {
		$this->givenOptions(
			array(
				'melhor_envio_option_dimension_default' => array(
					'width'   => '5',
					'unknown' => '99',
				),
			)
		);

		self::assertSame(
			array( 'width' => 5.0 ),
			$this->service->getSettings()['dimensions_default']
		);
	}

	/**
	 * @dataProvider invalidDimensions
	 *
	 * @param mixed $dimensions
	 */
	public function test_legacy_dimensions_are_ignored_when_not_a_non_empty_array( $dimensions ): void {
		$this->givenOptions( array( 'melhor_envio_option_dimension_default' => $dimensions ) );

		self::assertArrayNotHasKey( 'dimensions_default', $this->service->getSettings() );
	}

	public function invalidDimensions(): array {
		return array(
			'empty array' => array( array() ),
			'string'      => array( '10x20x30' ),
		);
	}

	public function test_save_settings_returns_true_when_option_is_updated(): void {
		$settings = array( 'checkout' => array( 'a' => 1 ) );

		Functions\expect( 'update_option' )->once()->with( self::OPTION_KEY, $settings )->andReturn( true );

		self::assertTrue( $this->service->saveSettings( $settings ) );
	}

	public function test_save_settings_returns_true_when_value_is_unchanged(): void {
		$settings = array( 'checkout' => array( 'a' => 1 ) );

		Functions\expect( 'update_option' )->once()->andReturn( false );
		$this->givenOptions( array( self::OPTION_KEY => $settings ) );

		self::assertTrue( $this->service->saveSettings( $settings ) );
	}

	public function test_save_settings_returns_false_when_update_fails(): void {
		Functions\expect( 'update_option' )->once()->andReturn( false );
		$this->givenOptions( array( self::OPTION_KEY => array( 'old' => true ) ) );

		self::assertFalse( $this->service->saveSettings( array( 'new' => true ) ) );
	}

	public function test_get_checkout_settings_returns_saved_checkout_section(): void {
		$checkout = array(
			'document_type'        => 'cnpj_only',
			'require_number'       => false,
			'require_neighborhood' => false,
			'postcode_autofill'    => false,
		);
		$this->givenOptions( array( self::OPTION_KEY => array( 'checkout' => $checkout ) ) );

		self::assertSame( $checkout, $this->service->getCheckoutSettings() );
	}

	public function test_get_checkout_settings_keeps_unknown_keys(): void {
		$this->givenOptions( array( self::OPTION_KEY => array( 'checkout' => array( 'show_delivery_time' => true ) ) ) );

		self::assertTrue( $this->service->getCheckoutSettings()['show_delivery_time'] );
	}

	/**
	 * @dataProvider optionsWithoutCheckoutSection
	 *
	 * @param array<string, mixed> $options
	 */
	public function test_get_checkout_settings_returns_defaults_when_section_missing( array $options ): void {
		$this->givenOptions( $options );

		self::assertSame( self::CHECKOUT_DEFAULTS, $this->service->getCheckoutSettings() );
	}

	public function optionsWithoutCheckoutSection(): array {
		return array(
			'nothing saved'          => array( array() ),
			'only calculator saved'  => array( array( self::OPTION_KEY => array( 'calculator' => array( 'enabled' => true ) ) ) ),
			'checkout is not array'  => array( array( self::OPTION_KEY => array( 'checkout' => 'both' ) ) ),
			'empty checkout section' => array( array( self::OPTION_KEY => array( 'checkout' => array(), 'calculator' => array() ) ) ),
		);
	}

	public function test_get_checkout_settings_fills_missing_keys_with_defaults(): void {
		$this->givenOptions( array( self::OPTION_KEY => array( 'checkout' => array( 'require_number' => false ) ) ) );

		self::assertSame(
			array(
				'document_type'        => 'both',
				'require_number'       => false,
				'require_neighborhood' => true,
				'postcode_autofill'    => true,
			),
			$this->service->getCheckoutSettings()
		);
	}

	/**
	 * @dataProvider invalidDocumentTypes
	 *
	 * @param mixed $documentType
	 */
	public function test_get_checkout_settings_falls_back_to_both_for_unknown_document_type( $documentType ): void {
		$this->givenOptions( array( self::OPTION_KEY => array( 'checkout' => array( 'document_type' => $documentType ) ) ) );

		self::assertSame( 'both', $this->service->getCheckoutSettings()['document_type'] );
	}

	public function invalidDocumentTypes(): array {
		return array(
			'unknown string' => array( 'rg_only' ),
			'null'           => array( null ),
			'integer'        => array( 1 ),
		);
	}

	public function test_get_checkout_settings_casts_require_flags_to_bool(): void {
		$this->givenOptions(
			array( self::OPTION_KEY => array( 'checkout' => array( 'require_number' => '0', 'require_neighborhood' => 1 ) ) )
		);

		$checkout = $this->service->getCheckoutSettings();

		self::assertFalse( $checkout['require_number'] );
		self::assertTrue( $checkout['require_neighborhood'] );
	}

	/**
	 * @dataProvider postcodeAutofillValues
	 *
	 * @param mixed $stored
	 */
	public function test_get_checkout_settings_converts_postcode_autofill_strictly( $stored, bool $expected ): void {
		$this->givenOptions( array( self::OPTION_KEY => array( 'checkout' => array( 'postcode_autofill' => $stored ) ) ) );

		self::assertSame( $expected, $this->service->getCheckoutSettings()['postcode_autofill'] );
		self::assertSame( $expected, $this->service->isPostcodeAutofillEnabled() );
	}

	public function postcodeAutofillValues(): array {
		return array(
			'false'               => array( false, false ),
			'string false'        => array( 'false', false ),
			'string zero'         => array( '0', false ),
			'int zero'            => array( 0, false ),
			'true'                => array( true, true ),
			'string one'          => array( '1', true ),
			'unknown string'      => array( 'talvez', true ),
			'null keeps default'  => array( null, true ),
			'array keeps default' => array( array( 'x' ), true ),
		);
	}

	/**
	 * @dataProvider optionsWithoutPostcodeAutofill
	 *
	 * @param array<string, mixed> $options
	 */
	public function test_postcode_autofill_is_enabled_when_key_is_missing( array $options ): void {
		$this->givenOptions( $options );

		self::assertTrue( $this->service->isPostcodeAutofillEnabled() );
	}

	public function optionsWithoutPostcodeAutofill(): array {
		return array(
			'legacy mode'          => array( array( 'melhor_envio_option_where_show_calculator' => 'woocommerce_after_add_to_cart_form' ) ),
			'store never saved'    => array( array() ),
			'saved before the key' => array(
				array(
					self::OPTION_KEY => array(
						'checkout' => array(
							'document_type'        => 'cpf_only',
							'require_number'       => false,
							'require_neighborhood' => false,
						),
					),
				),
			),
		);
	}

	/**
	 * @param array<string, mixed> $options
	 */
	private function givenOptions( array $options ): void {
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) use ( $options ) {
				return array_key_exists( $key, $options ) ? $options[ $key ] : $default;
			}
		);
	}
}
