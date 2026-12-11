<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Order;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Brain\Monkey\Functions;
use MelhorEnvio\Services\Order\CheckoutFieldLabelMapService;
use MelhorEnvio\Tests\TestCase;
use MelhorEnvio\Tests\Unit\Services\Order\Fixtures\BuyerFieldsFixtures;

final class CheckoutFieldLabelMapServiceTest extends TestCase {

	use BuyerFieldsFixtures;

	protected function setUp(): void {
		parent::setUp();
		$this->setUpBuyerFields();
	}

	protected function tearDown(): void {
		$this->tearDownBuyerFields();
		parent::tearDown();
	}

	public function test_maps_blocks_additional_fields_to_their_order_meta_keys(): void {
		$this->givenBlocksAdditionalFields(
			array(
				'acme/doc-fiscal' => array( 'label' => 'CPF/CNPJ', 'location' => 'address' ),
				'acme/cpf'        => array( 'label' => 'CPF', 'location' => 'contact' ),
				'acme/gift'       => array( 'label' => 'Presente?', 'location' => 'order' ),
			)
		);

		self::assertSame(
			array(
				array( 'key' => '_wc_billing/acme/doc-fiscal', 'group' => 'billing', 'label' => 'CPF/CNPJ' ),
				array( 'key' => '_wc_shipping/acme/doc-fiscal', 'group' => 'shipping', 'label' => 'CPF/CNPJ' ),
				array( 'key' => '_wc_other/acme/cpf', 'group' => 'other', 'label' => 'CPF' ),
				array( 'key' => '_wc_other/acme/gift', 'group' => 'other', 'label' => 'Presente?' ),
			),
			( new CheckoutFieldLabelMapService() )->getFields()
		);
	}

	public function test_maps_classic_checkout_fields_with_and_without_leading_underscore(): void {
		$this->givenClassicCheckoutFields(
			array(
				'billing'  => array( 'billing_field_123' => array( 'label' => 'CPF' ) ),
				'shipping' => array( 'shipping_bairro' => array( 'label' => 'Bairro' ) ),
				'order'    => array( 'order_cpf' => array( 'label' => 'CPF do comprador' ) ),
				'account'  => array( 'account_password' => array( 'label' => 'Senha' ) ),
			)
		);

		self::assertSame(
			array(
				array( 'key' => '_billing_field_123', 'group' => 'billing', 'label' => 'CPF' ),
				array( 'key' => 'billing_field_123', 'group' => 'billing', 'label' => 'CPF' ),
				array( 'key' => '_shipping_bairro', 'group' => 'shipping', 'label' => 'Bairro' ),
				array( 'key' => 'shipping_bairro', 'group' => 'shipping', 'label' => 'Bairro' ),
				array( 'key' => '_order_cpf', 'group' => 'other', 'label' => 'CPF do comprador' ),
				array( 'key' => 'order_cpf', 'group' => 'other', 'label' => 'CPF do comprador' ),
			),
			( new CheckoutFieldLabelMapService() )->getFields()
		);
	}

	public function test_skips_fields_without_label_or_with_unexpected_shape(): void {
		$this->givenBlocksAdditionalFields(
			array(
				'acme/no-label' => array( 'location' => 'address' ),
				'acme/array'    => array( 'label' => array( 'CPF' ), 'location' => 'address' ),
				'acme/string'   => 'CPF',
			)
		);
		$this->givenClassicCheckoutFields(
			array(
				'billing'  => array(
					'billing_empty' => array( 'label' => '' ),
					'billing_none'  => array( 'type' => 'text' ),
					7               => array( 'label' => 'CPF' ),
				),
				'shipping' => 'not-an-array',
			)
		);

		self::assertSame( array(), ( new CheckoutFieldLabelMapService() )->getFields() );
	}

	public function test_builds_the_map_once_per_instance(): void {
		$this->givenBlocksAdditionalFields( array( 'acme/cpf' => array( 'label' => 'CPF', 'location' => 'contact' ) ) );
		$classicCalls = 0;
		Functions\when( 'WC' )->alias(
			static function () use ( &$classicCalls ) {
				++$classicCalls;
				return null;
			}
		);

		$labelMap = new CheckoutFieldLabelMapService();
		$first    = $labelMap->getFields();

		self::assertSame( $first, $labelMap->getFields() );
		self::assertSame( 1, CheckoutFields::$calls );
		self::assertSame( 1, $classicCalls );
	}

	public function test_blocks_failure_keeps_classic_fields(): void {
		$this->givenBlocksAdditionalFields( array() );
		CheckoutFields::$exception = new \RuntimeException( 'container not ready' );
		$this->givenClassicCheckoutFields( array( 'billing' => array( 'billing_cpf' => array( 'label' => 'CPF' ) ) ) );

		self::assertSame(
			array( '_billing_cpf', 'billing_cpf' ),
			array_column( ( new CheckoutFieldLabelMapService() )->getFields(), 'key' )
		);
	}

	public function test_classic_checkout_failure_outside_checkout_keeps_blocks_fields(): void {
		$this->givenBlocksAdditionalFields( array( 'acme/cpf' => array( 'label' => 'CPF', 'location' => 'contact' ) ) );
		Functions\when( 'WC' )->alias(
			static function () {
				throw new \Error( 'Call to a member function get_meta() on null' );
			}
		);

		self::assertSame(
			array( '_wc_other/acme/cpf' ),
			array_column( ( new CheckoutFieldLabelMapService() )->getFields(), 'key' )
		);
	}

	public function test_ignores_woocommerce_without_checkout(): void {
		Functions\when( 'WC' )->justReturn( new \stdClass() );

		self::assertSame( array(), ( new CheckoutFieldLabelMapService() )->getFields() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_works_without_checkout_blocks_classes(): void {
		$this->givenClassicCheckoutFields( array( 'billing' => array( 'billing_cpf' => array( 'label' => 'CPF' ) ) ) );

		self::assertFalse( class_exists( CheckoutFields::class ) );
		self::assertSame(
			array( '_billing_cpf', 'billing_cpf' ),
			array_column( ( new CheckoutFieldLabelMapService() )->getFields(), 'key' )
		);
	}
}
