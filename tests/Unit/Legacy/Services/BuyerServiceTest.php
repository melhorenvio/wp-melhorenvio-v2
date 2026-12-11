<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Legacy\Services;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use MelhorEnvio\Services\Order\BuyerFieldsResolverService;
use MelhorEnvio\Services\BuyerService;
use MelhorEnvio\Tests\TestCase;
use MelhorEnvio\Tests\Unit\Services\Order\Fixtures\BuyerFieldsFixtures;
use Mockery;

/**
 * BuyerService instancia o pedido com `new \WC_Order()`, então cada teste roda em processo
 * separado com um mock "overload:" da classe.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class BuyerServiceTest extends TestCase {

	use BuyerFieldsFixtures;

	private const ORDER_ID = 321;

	protected function setUp(): void {
		parent::setUp();
		$this->setUpBuyerFields();

		Functions\when( 'get_post_meta' )->justReturn( '' );
	}

	protected function tearDown(): void {
		$this->tearDownBuyerFields();
		parent::tearDown();
	}

	public function test_reads_document_number_and_district_from_third_party_keys(): void {
		$this->givenOrder(
			array(
				array( '_billing_documento', '529.982.247-25' ),
				array( '_wc_shipping/acme/numero', '120' ),
				array( '_wc_shipping/acme/bairro', 'Centro' ),
			)
		);

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '52998224725', $buyer->document );
		self::assertFalse( property_exists( $buyer, 'company_document' ) );
		self::assertSame( 'Maria Silva', $buyer->name );
		self::assertSame( '120', $buyer->number );
		self::assertSame( 'Centro', $buyer->district );
		self::assertSame( 'Rua A', $buyer->address );
		self::assertSame( '30140071', $buyer->postal_code );
	}

	public function test_third_party_cnpj_becomes_company_document(): void {
		$this->givenOrder(
			array(
				array( '_billing_cpf', '' ),
				array( '_wc_billing/acme/cpf-cnpj', '11.222.333/0001-81' ),
			)
		);

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '11222333000181', $buyer->company_document );
		self::assertFalse( property_exists( $buyer, 'document' ) );
		self::assertSame( 'ACME Ltda', $buyer->name );
		self::assertSame( 'N/I', $buyer->district );
		self::assertSame( '', $buyer->number );
	}

	public function test_third_party_cnpj_without_company_keeps_buyer_name(): void {
		$this->givenOrder( array( array( '_billing_cpf_cnpj', '11.222.333/0001-81' ) ), '' );

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '11222333000181', $buyer->company_document );
		self::assertSame( 'Maria Silva', $buyer->name );
	}

	public function test_known_cnpj_keeps_company_name_as_before(): void {
		$this->givenOrder(
			array(
				array( '_billing_persontype', '2' ),
				array( '_billing_cnpj', '11.222.333/0001-81' ),
			),
			''
		);

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '11222333000181', $buyer->company_document );
		self::assertSame( '', $buyer->name );
	}

	public function test_structured_document_meta_does_not_break(): void {
		$this->givenOrder(
			array(
				array( '_billing_cpf', array( 'value' => '52998224725' ) ),
				array( '_billing_documento', '529.982.247-25' ),
			)
		);

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '52998224725', $buyer->document );
	}

	public function test_resolves_shipping_number_and_district_once_per_order(): void {
		$this->givenOrder(
			array(
				array( '_billing_cpf', '529.982.247-25' ),
				array( '_wc_shipping/acme/numero', '120' ),
			)
		);
		Filters\expectApplied( BuyerFieldsResolverService::FILTER )->twice()->andReturnFirstArg();

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '120', $buyer->number );
	}

	public function test_valid_known_document_keeps_legacy_behavior(): void {
		$this->givenOrder(
			array(
				array( '_billing_cpf', '529.982.247-25' ),
				array( '_billing_documento', '11.222.333/0001-81' ),
				array( '_shipping_number', '55' ),
				array( '_shipping_neighborhood', 'Savassi' ),
				array( '_wc_shipping/acme/numero', '120' ),
			)
		);

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '52998224725', $buyer->document );
		self::assertFalse( property_exists( $buyer, 'company_document' ) );
		self::assertSame( '55', $buyer->number );
		self::assertSame( 'Savassi', $buyer->district );
	}

	public function test_pagbank_document_is_used_only_without_valid_known_document(): void {
		$this->givenOrder(
			array(
				array( '_billing_cpf', '' ),
				array( '_rm_pagbank_customer_document', '11222333000181' ),
			),
			''
		);

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '11222333000181', $buyer->company_document );
		self::assertSame( 'Maria Silva', $buyer->name );
	}

	public function test_pagbank_document_does_not_replace_valid_known_cpf(): void {
		$this->givenOrder(
			array(
				array( '_billing_cpf', '529.982.247-25' ),
				array( '_rm_pagbank_customer_document', '11222333000181' ),
			)
		);

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '52998224725', $buyer->document );
		self::assertFalse( property_exists( $buyer, 'company_document' ) );
	}

	public function test_keeps_invalid_known_document_when_nothing_better_is_found(): void {
		$this->givenOrder( array( array( '_billing_cpf', '111.111.111-11' ) ) );

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '11111111111', $buyer->document );
	}

	/*
	 * Casos de borda (QA)
	 */

	public function test_instances_share_the_label_map_within_the_request(): void {
		$this->givenBlocksAdditionalFields( array( 'acme/doc-fiscal' => array( 'label' => 'CPF/CNPJ', 'location' => 'address' ) ) );
		$this->givenOrder( array( array( '_wc_billing/acme/doc-fiscal', '529.982.247-25' ) ) );

		$first  = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );
		$second = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '52998224725', $first->document );
		self::assertSame( '52998224725', $second->document );
		self::assertSame( 1, \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::$calls );
	}

	public function test_lowercase_masked_alphanumeric_cnpj_from_third_party_is_sent_uppercased(): void {
		$this->givenOrder( array( array( '_wc_billing/acme/cnpj', '12.abc.345/01de-35' ) ) );

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '12ABC34501DE35', $buyer->company_document );
		self::assertFalse( property_exists( $buyer, 'document' ) );
	}

	public function test_document_from_blocks_other_group(): void {
		$this->givenOrder( array( array( '_wc_other/acme/cpf', '529.982.247-25' ) ) );

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '52998224725', $buyer->document );
	}

	public function test_discovered_cpf_overrides_company_person_type_of_invalid_cnpj(): void {
		$this->givenOrder(
			array(
				array( '_billing_persontype', '2' ),
				array( '_billing_cnpj', '11.222.333/0001-82' ),
				array( '_billing_documento', '529.982.247-25' ),
			)
		);

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '52998224725', $buyer->document );
		self::assertFalse( property_exists( $buyer, 'company_document' ) );
		self::assertSame( 'Maria Silva', $buyer->name );
	}

	public function test_billing_only_number_and_district_are_not_used_for_shipping(): void {
		$this->givenOrder(
			array(
				array( '_billing_cpf', '529.982.247-25' ),
				array( '_billing_number', '10' ),
				array( '_wc_billing/acme/bairro', 'Lourdes' ),
			)
		);

		$buyer = ( new BuyerService() )->getDataBuyerByOrderId( self::ORDER_ID );

		self::assertSame( '', $buyer->number );
		self::assertSame( 'N/I', $buyer->district );
	}

	/**
	 * @param array<int, array{0: string, 1: mixed}> $meta
	 */
	private function givenOrder( array $meta, string $company = 'ACME Ltda' ): void {
		$entries = array();
		$values  = array();

		foreach ( $meta as list( $key, $value ) ) {
			$entries[]      = (object) array( 'key' => $key, 'value' => $value );
			$values[ $key ] = $values[ $key ] ?? $value;
		}

		$order = Mockery::mock( 'overload:WC_Order' );
		$order->allows( 'get_meta_data' )->andReturn( $entries );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( $values ) {
				return $values[ $key ] ?? '';
			}
		);
		$order->allows(
			array(
				'get_billing_phone'       => '(31) 99999-0000',
				'get_billing_email'       => 'maria@example.com',
				'get_billing_company'     => $company,
				'get_billing_first_name'  => 'Maria',
				'get_billing_last_name'   => 'Silva',
				'get_billing_address_1'   => 'Rua A',
				'get_billing_address_2'   => '',
				'get_billing_city'        => 'Belo Horizonte',
				'get_billing_state'       => 'MG',
				'get_billing_postcode'    => '30140-071',
				'get_shipping_first_name' => 'Maria',
				'get_shipping_last_name'  => 'Silva',
				'get_shipping_address_1'  => 'Rua A',
				'get_shipping_address_2'  => '',
				'get_shipping_city'       => 'Belo Horizonte',
				'get_shipping_state'      => 'MG',
				'get_shipping_postcode'   => '30140-071',
			)
		);
	}
}
