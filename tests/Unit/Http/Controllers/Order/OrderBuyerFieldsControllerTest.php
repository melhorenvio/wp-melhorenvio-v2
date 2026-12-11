<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Http\Controllers\Order;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use MelhorEnvio\Core\Container;
use MelhorEnvio\Http\Controllers\Order\OrderBuyerFieldsController;
use MelhorEnvio\Services\Order\BuyerFieldsResolverService;
use MelhorEnvio\Services\Order\CheckoutFieldLabelMapService;
use MelhorEnvio\Tests\TestCase;
use MelhorEnvio\Tests\Unit\Services\Order\Fixtures\BuyerFieldsFixtures;

final class OrderBuyerFieldsControllerTest extends TestCase {

	use BuyerFieldsFixtures;

	private const VALID_CPF        = '52998224725';
	private const VALID_CNPJ       = '11222333000181';
	private const VALID_ALPHA_CNPJ = '12ABC34501DE35';

	private OrderBuyerFieldsController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->setUpBuyerFields();

		$this->controller = new OrderBuyerFieldsController(
			new BuyerFieldsResolverService( new CheckoutFieldLabelMapService() )
		);
	}

	protected function tearDown(): void {
		$this->tearDownBuyerFields();
		parent::tearDown();
	}

	public function test_register_hooks_into_rest_order_response(): void {
		$this->controller->register();

		self::assertSame(
			10,
			has_filter( 'woocommerce_rest_prepare_shop_order_object', array( $this->controller, 'fillBuyerFields' ) )
		);
	}

	public function test_container_builds_controller_without_explicit_binding(): void {
		self::assertInstanceOf( OrderBuyerFieldsController::class, ( new Container() )->get( OrderBuyerFieldsController::class ) );
	}

	/*
	 * Documento
	 */

	public function test_valid_known_document_is_left_untouched(): void {
		$meta = array( array( '_billing_cpf', '529.982.247-25' ) );

		self::assertResponseUnchanged( $meta, $this->fill( $meta ) );
	}

	public function test_fills_document_from_our_blocks_field(): void {
		$meta = array( array( '_wc_billing/melhor-envio-cotacao/billing-document', self::VALID_CPF ) );

		self::assertSame(
			array(
				array( '_wc_billing/melhor-envio-cotacao/billing-document', self::VALID_CPF ),
				array( '_billing_cpf', self::VALID_CPF ),
				array( '_billing_cnpj', '' ),
				array( '_billing_persontype', '1' ),
			),
			self::metaPairs( $this->fill( $meta ) )
		);
	}

	public function test_fills_cnpj_discovered_by_meta_name(): void {
		$meta = array( array( '_billing_documento', '11.222.333/0001-81' ) );

		self::assertSame(
			array(
				array( '_billing_documento', '11.222.333/0001-81' ),
				array( '_billing_cpf', '' ),
				array( '_billing_cnpj', self::VALID_CNPJ ),
				array( '_billing_persontype', '2' ),
			),
			self::metaPairs( $this->fill( $meta ) )
		);
	}

	/**
	 * @dataProvider blocksDocumentValues
	 */
	public function test_fills_document_discovered_by_blocks_field_label( string $value, string $expectedCpf, string $expectedCnpj ): void {
		$this->givenBlocksAdditionalFields(
			array( 'acme/doc-fiscal' => array( 'label' => 'CPF/CNPJ', 'location' => 'address' ) )
		);

		$values = self::metaValues( $this->fill( array( array( '_wc_billing/acme/doc-fiscal', $value ) ) ) );

		self::assertSame( $expectedCpf, $values['_billing_cpf'] );
		self::assertSame( $expectedCnpj, $values['_billing_cnpj'] );
	}

	public function blocksDocumentValues(): array {
		return array(
			'11 digits go to cpf'  => array( '529.982.247-25', self::VALID_CPF, '' ),
			'14 digits go to cnpj' => array( '11.222.333/0001-81', '', self::VALID_CNPJ ),
		);
	}

	public function test_fills_cpf_discovered_by_classic_field_label(): void {
		$this->givenClassicCheckoutFields(
			array( 'billing' => array( 'billing_field_123' => array( 'label' => 'CPF' ) ) )
		);

		$values = self::metaValues( $this->fill( array( array( '_billing_field_123', '529.982.247-25' ) ) ) );

		self::assertSame( self::VALID_CPF, $values['_billing_cpf'] );
		self::assertSame( '', $values['_billing_cnpj'] );
		self::assertSame( '1', $values['_billing_persontype'] );
	}

	public function test_replaces_invalid_known_document_with_next_valid_candidate(): void {
		$meta = array(
			array( '_billing_cpf', '111.111.111-11' ),
			array( '_wc_billing/address/document', self::VALID_CPF ),
		);

		self::assertSame(
			array(
				array( '_wc_billing/address/document', self::VALID_CPF ),
				array( '_billing_cpf', self::VALID_CPF ),
				array( '_billing_cnpj', '' ),
				array( '_billing_persontype', '1' ),
			),
			self::metaPairs( $this->fill( $meta ) )
		);
	}

	public function test_response_is_unchanged_when_no_candidate_is_valid(): void {
		$this->givenBlocksAdditionalFields( array( 'acme/doc' => array( 'label' => 'Documento', 'location' => 'contact' ) ) );
		$meta = array(
			array( '_billing_cpf', '111.111.111-11' ),
			array( '_billing_cnpj', '11.222.333/0001-82' ),
			array( '_wc_billing/address/document', '000.000.000-00' ),
			array( '_billing_documento', 'isento' ),
			array( '_wc_other/acme/doc', '123' ),
		);

		self::assertResponseUnchanged( $meta, $this->fill( $meta ) );
	}

	public function test_fills_alphanumeric_cnpj_uppercased_without_mask(): void {
		$values = self::metaValues( $this->fill( array( array( '_wc_billing/acme/cnpj', '12.abc.345/01de-35' ) ) ) );

		self::assertSame( self::VALID_ALPHA_CNPJ, $values['_billing_cnpj'] );
		self::assertSame( '', $values['_billing_cpf'] );
		self::assertSame( '2', $values['_billing_persontype'] );
	}

	public function test_valid_cnpj_in_known_key_keeps_its_format_and_clears_invalid_cpf(): void {
		$meta = array(
			array( '_billing_cpf', '123' ),
			array( '_billing_cnpj', '11.222.333/0001-81' ),
			array( '_billing_documento', self::VALID_CPF ),
		);

		self::assertSame(
			array(
				array( '_billing_cnpj', '11.222.333/0001-81' ),
				array( '_billing_documento', self::VALID_CPF ),
				array( '_billing_cpf', '' ),
				array( '_billing_persontype', '2' ),
			),
			self::metaPairs( $this->fill( $meta ) )
		);
	}

	public function test_valid_cpf_is_kept_even_with_company_person_type(): void {
		$meta = array(
			array( '_billing_persontype', '2' ),
			array( '_billing_cpf', self::VALID_CPF ),
			array( '_billing_cnpj', self::VALID_CNPJ ),
		);

		self::assertResponseUnchanged( $meta, $this->fill( $meta ) );
	}

	/*
	 * Número e bairro
	 */

	public function test_fills_number_and_neighborhood_from_third_party_blocks_fields(): void {
		$meta = array(
			array( '_wc_shipping/acme/numero', '120' ),
			array( '_wc_shipping/acme/bairro', 'Centro' ),
		);

		self::assertSame(
			array(
				array( '_wc_shipping/acme/numero', '120' ),
				array( '_wc_shipping/acme/bairro', 'Centro' ),
				array( '_shipping_number', '120' ),
				array( '_shipping_neighborhood', 'Centro' ),
			),
			self::metaPairs( $this->fill( $meta ) )
		);
	}

	public function test_fills_billing_address_fields_only_from_billing_candidates(): void {
		$meta = array(
			array( '_billing_numero', '7' ),
			array( 'billing_bairro', 'Savassi' ),
		);

		self::assertSame(
			array(
				array( '_billing_numero', '7' ),
				array( 'billing_bairro', 'Savassi' ),
				array( '_billing_number', '7' ),
				array( '_billing_neighborhood', 'Savassi' ),
			),
			self::metaPairs( $this->fill( $meta ) )
		);
	}

	public function test_does_not_take_number_from_phone_order_or_tracking_meta(): void {
		$meta = array(
			array( '_billing_phone_number', '11999999999' ),
			array( '_order_number', '1001' ),
			array( '_tracking_number', 'BR123456789BR' ),
		);

		self::assertResponseUnchanged( $meta, $this->fill( $meta ) );
	}

	public function test_filled_address_key_is_never_replaced(): void {
		$meta = array(
			array( '_shipping_number', '55' ),
			array( '_wc_shipping/acme/numero', '120' ),
		);

		self::assertResponseUnchanged( $meta, $this->fill( $meta ) );
	}

	public function test_blank_address_key_is_replaced_by_discovered_value(): void {
		$meta = array(
			array( '_shipping_neighborhood', '  ' ),
			array( '_wc_shipping/acme/bairro', 'Centro' ),
		);

		self::assertSame(
			array(
				array( '_wc_shipping/acme/bairro', 'Centro' ),
				array( '_shipping_neighborhood', 'Centro' ),
			),
			self::metaPairs( $this->fill( $meta ) )
		);
	}

	/*
	 * Leitura sem gravação, filtro e ambiente
	 */

	public function test_does_not_write_to_order_on_read(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_billing_documento', self::VALID_CNPJ ),
				array( '_wc_shipping/acme/numero', '120' ),
			)
		);
		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'save_meta_data' );
		$order->shouldNotReceive( 'save' );

		$result = $this->controller->fillBuyerFields( self::responseFor( $order ), $order );

		self::assertSame( self::VALID_CNPJ, self::metaValues( $result )['_billing_cnpj'] );
	}

	public function test_extension_filter_can_point_to_a_custom_meta_key(): void {
		Filters\expectApplied( BuyerFieldsResolverService::FILTER )
			->atLeast()
			->once()
			->andReturnUsing(
				static function ( array $candidates, string $field ): array {
					if ( $field === BuyerFieldsResolverService::FIELD_DOCUMENT ) {
						$candidates[] = '_minha_loja_cpf';
					}
					return $candidates;
				}
			);

		$values = self::metaValues( $this->fill( array( array( '_minha_loja_cpf', '529.982.247-25' ) ) ) );

		self::assertSame( self::VALID_CPF, $values['_billing_cpf'] );
	}

	public function test_extension_filter_cannot_replace_valid_known_document(): void {
		Filters\expectApplied( BuyerFieldsResolverService::FILTER )
			->zeroOrMoreTimes()
			->andReturnUsing(
				static function ( array $candidates, string $field ): array {
					return $field === BuyerFieldsResolverService::FIELD_DOCUMENT ? array( '_minha_loja_cpf' ) : $candidates;
				}
			);
		$meta = array(
			array( '_billing_cpf', '529.982.247-25' ),
			array( '_minha_loja_cpf', self::VALID_CNPJ ),
		);

		self::assertResponseUnchanged( $meta, $this->fill( $meta ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_works_without_checkout_blocks(): void {
		$meta = array(
			array( '_billing_cpf_cnpj', '11.222.333/0001-81' ),
			array( '_wc_shipping/acme/numero', '120' ),
		);

		$values = self::metaValues( $this->fill( $meta ) );

		self::assertFalse( class_exists( CheckoutFields::class ) );
		self::assertSame( self::VALID_CNPJ, $values['_billing_cnpj'] );
		self::assertSame( '120', $values['_shipping_number'] );
	}

	public function test_handles_array_shaped_meta_entries_from_earlier_filters(): void {
		$order    = $this->mockOrderWithMeta( array( array( '_billing_documento', self::VALID_CPF ) ) );
		$response = new \WP_REST_Response(
			array(
				'id'        => 1,
				'meta_data' => array(
					array( 'id' => 3, 'key' => '_billing_cpf', 'value' => '' ),
					array( 'id' => 0, 'key' => 'melhor_envio_snapshot', 'value' => array( 'x' => 1 ) ),
				),
			)
		);

		$result = $this->controller->fillBuyerFields( $response, $order );

		self::assertSame(
			array(
				array( 'id' => 0, 'key' => 'melhor_envio_snapshot', 'value' => array( 'x' => 1 ) ),
				array( 'id' => 0, 'key' => '_billing_cpf', 'value' => self::VALID_CPF ),
				array( 'id' => 0, 'key' => '_billing_cnpj', 'value' => '' ),
				array( 'id' => 0, 'key' => '_billing_persontype', 'value' => '1' ),
			),
			$result->get_data()['meta_data']
		);
	}

	public function test_leaves_response_without_meta_data_untouched(): void {
		$order    = $this->mockOrderWithMeta( array( array( '_billing_documento', self::VALID_CPF ) ) );
		$response = new \WP_REST_Response( array( 'id' => 1 ) );

		self::assertSame( array( 'id' => 1 ), $this->controller->fillBuyerFields( $response, $order )->get_data() );
	}

	/*
	 * Casos de borda (QA)
	 */

	public function test_order_listing_builds_label_map_once_and_keeps_each_order_document(): void {
		$this->givenBlocksAdditionalFields( array( 'acme/doc-fiscal' => array( 'label' => 'CPF/CNPJ', 'location' => 'address' ) ) );
		$this->givenClassicCheckoutFields( array( 'billing' => array( 'billing_field_123' => array( 'label' => 'CPF' ) ) ) );
		$wc           = WC();
		$classicCalls = 0;
		Functions\when( 'WC' )->alias(
			static function () use ( &$classicCalls, $wc ) {
				++$classicCalls;
				return $wc;
			}
		);
		$orders = array(
			array( array( '_wc_billing/acme/doc-fiscal', '11.222.333/0001-81' ) ),
			array( array( '_billing_field_123', '529.982.247-25' ) ),
			array( array( '_billing_cpf', '111.444.777-35' ) ),
			array( array( '_billing_phone', '31999990000' ) ),
			array( array( '_wc_billing/acme/doc-fiscal', '12.abc.345/01de-35' ) ),
		);

		$documents = array();
		foreach ( $orders as $meta ) {
			$values      = self::metaValues( $this->fill( $meta ) );
			$documents[] = ( $values['_billing_cpf'] ?? '' ) ?: ( $values['_billing_cnpj'] ?? null );
		}

		self::assertSame( array( self::VALID_CNPJ, self::VALID_CPF, '111.444.777-35', null, self::VALID_ALPHA_CNPJ ), $documents );
		self::assertSame( 1, CheckoutFields::$calls, 'mapa do Blocks montado uma vez na listagem' );
		self::assertSame( 1, $classicCalls, 'mapa do clássico montado uma vez na listagem' );
	}

	/**
	 * A listagem do MI pede `_fields=id,status,date_paid` (tray-native GetterService::LISTING_FIELDS).
	 */
	public function test_listing_without_meta_data_does_not_read_the_order(): void {
		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldNotReceive( 'get_meta_data' );
		$order->shouldNotReceive( 'get_meta' );
		$data = array( 'id' => 7, 'status' => 'processing', 'date_paid' => null );

		self::assertSame( $data, $this->controller->fillBuyerFields( new \WP_REST_Response( $data ), $order )->get_data() );
		self::assertSame( 0, CheckoutFields::$calls );
	}

	public function test_fills_response_requested_with_meta_data_field_only(): void {
		$order    = $this->mockOrderWithMeta( array( array( '_wc_billing/acme/documento', self::VALID_CPF ), array( '_wc_shipping/acme/numero', '120' ) ) );
		$response = new \WP_REST_Response( array( 'meta_data' => $order->get_meta_data() ) );

		$result = $this->controller->fillBuyerFields( $response, $order );
		$values = self::metaValues( $result );

		self::assertSame( self::VALID_CPF, $values['_billing_cpf'] );
		self::assertSame( '120', $values['_shipping_number'] );
		self::assertSame( array( 'meta_data' ), array_keys( $result->get_data() ) );
	}

	/**
	 * @dataProvider responsesWithoutUsableMetaData
	 *
	 * @param mixed $data
	 */
	public function test_leaves_responses_without_usable_meta_data_untouched( $data ): void {
		$order    = $this->mockOrderWithMeta( array( array( '_billing_documento', self::VALID_CPF ) ) );
		$response = new \WP_REST_Response( $data );

		self::assertSame( $data, $this->controller->fillBuyerFields( $response, $order )->get_data() );
	}

	public function responsesWithoutUsableMetaData(): array {
		return array(
			'_fields=id,billing'  => array( array( 'id' => 1, 'billing' => array( 'first_name' => 'Maria' ) ) ),
			'meta_data null'      => array( array( 'id' => 1, 'meta_data' => null ) ),
			'meta_data as string' => array( array( 'id' => 1, 'meta_data' => 'x' ) ),
			'data is not array'   => array( 'erro' ),
			'data is null'        => array( null ),
		);
	}

	/**
	 * @dataProvider alphanumericCnpjSpellings
	 */
	public function test_alphanumeric_cnpj_from_third_party_goes_uppercased_and_unmasked( string $value ): void {
		$this->givenBlocksAdditionalFields( array( 'acme/doc-fiscal' => array( 'label' => 'CNPJ', 'location' => 'address' ) ) );

		$values = self::metaValues( $this->fill( array( array( '_wc_billing/acme/doc-fiscal', $value ) ) ) );

		self::assertSame( self::VALID_ALPHA_CNPJ, $values['_billing_cnpj'] );
		self::assertSame( '', $values['_billing_cpf'] );
		self::assertSame( '2', $values['_billing_persontype'] );
	}

	public function alphanumericCnpjSpellings(): array {
		return array(
			'uppercase with mask' => array( '12.ABC.345/01DE-35' ),
			'lowercase with mask' => array( '12.abc.345/01de-35' ),
			'mixed case'          => array( '12AbC345/01dE-35' ),
		);
	}

	public function test_valid_alphanumeric_cnpj_in_known_key_keeps_original_spelling(): void {
		$meta = array( array( '_billing_cnpj', '12.abc.345/01de-35' ) );

		self::assertResponseUnchanged( $meta, $this->fill( $meta ) );
	}

	public function test_invalid_alphanumeric_cnpj_leaves_response_unchanged(): void {
		$meta = array( array( '_billing_documento', '12.abc.345/01de-36' ) );

		self::assertResponseUnchanged( $meta, $this->fill( $meta ) );
	}

	public function test_repeated_invalid_document_entries_are_all_replaced(): void {
		$meta = array(
			array( '_billing_cpf', '111.111.111-11' ),
			array( '_billing_persontype', '1' ),
			array( '_billing_cpf', self::VALID_CPF ),
			array( '_billing_persontype', '1' ),
			array( '_billing_documento', '11.222.333/0001-81' ),
		);

		self::assertSame(
			array(
				array( '_billing_documento', '11.222.333/0001-81' ),
				array( '_billing_cpf', '' ),
				array( '_billing_cnpj', self::VALID_CNPJ ),
				array( '_billing_persontype', '2' ),
			),
			self::metaPairs( $this->fill( $meta ) )
		);
	}

	public function test_repeated_valid_first_document_entry_is_left_untouched(): void {
		$meta = array(
			array( '_billing_cpf', '529.982.247-25' ),
			array( '_billing_cpf', '' ),
			array( '_billing_documento', self::VALID_CNPJ ),
		);

		self::assertResponseUnchanged( $meta, $this->fill( $meta ) );
	}

	public function test_repeated_blank_address_key_is_replaced_once(): void {
		$meta = array(
			array( '_shipping_number', '' ),
			array( '_shipping_number', '' ),
			array( '_wc_shipping/acme/numero', '120' ),
		);

		self::assertSame(
			array(
				array( '_wc_shipping/acme/numero', '120' ),
				array( '_shipping_number', '120' ),
			),
			self::metaPairs( $this->fill( $meta ) )
		);
	}

	public function test_discovered_cpf_clears_invalid_cnpj_and_fixes_person_type(): void {
		$meta = array(
			array( '_billing_persontype', '2' ),
			array( '_billing_cnpj', '11.222.333/0001-82' ),
			array( '_wc_billing/acme/cpf', self::VALID_CPF ),
		);

		self::assertSame(
			array(
				array( '_wc_billing/acme/cpf', self::VALID_CPF ),
				array( '_billing_cpf', self::VALID_CPF ),
				array( '_billing_cnpj', '' ),
				array( '_billing_persontype', '1' ),
			),
			self::metaPairs( $this->fill( $meta ) )
		);
	}

	public function test_fills_document_from_blocks_other_group_meta_name(): void {
		$values = self::metaValues( $this->fill( array( array( '_wc_other/acme/documento', '529.982.247-25' ) ) ) );

		self::assertSame( self::VALID_CPF, $values['_billing_cpf'] );
		self::assertSame( '1', $values['_billing_persontype'] );
	}

	public function test_blocks_other_group_never_fills_number_or_neighborhood(): void {
		$this->givenBlocksAdditionalFields( array( 'acme/bairro-contato' => array( 'label' => 'Bairro', 'location' => 'contact' ) ) );
		$meta = array(
			array( '_wc_other/acme/numero', '120' ),
			array( '_wc_other/acme/bairro', 'Centro' ),
			array( '_wc_other/acme/bairro-contato', 'Savassi' ),
		);

		self::assertResponseUnchanged( $meta, $this->fill( $meta ) );
	}

	public function test_number_and_neighborhood_values_keep_their_text(): void {
		$values = self::metaValues(
			$this->fill(
				array(
					array( '_wc_shipping/acme/numero', ' S/N ' ),
					array( '_wc_shipping/acme/bairro', 'Jardim São José' ),
				)
			)
		);

		self::assertSame( 'S/N', $values['_shipping_number'] );
		self::assertSame( 'Jardim São José', $values['_shipping_neighborhood'] );
	}

	/**
	 * S5 da spec: o PagBank Connect (5.2.1) pede o CPF/CNPJ do pagador no próprio formulário de pagamento
	 * (no Checkout Blocks, sempre: components/CustomerDocumentField.js) e grava só em
	 * '_rm_pagbank_customer_document' (src/Connect/Standalone/{Pix,Boleto,CreditCard,Redirect,CheckoutPb}.php).
	 */
	public function test_fills_document_from_pagbank_payment_form_meta(): void {
		$values = self::metaValues( $this->fill( array( array( '_rm_pagbank_customer_document', self::VALID_CPF ) ) ) );

		self::assertSame( self::VALID_CPF, $values['_billing_cpf'] ?? null );
	}

	/**
	 * N1 com o PagBank: documento válido nas chaves que o MI lê nunca muda, e o filtro nem é aplicado.
	 *
	 * @dataProvider validKnownDocumentsWithPagbank
	 *
	 * @param array<int, array{0: string, 1: string}> $meta
	 */
	public function test_pagbank_document_never_replaces_valid_known_document( array $meta ): void {
		$documentFilterCalls = 0;
		Filters\expectApplied( BuyerFieldsResolverService::FILTER )
			->zeroOrMoreTimes()
			->andReturnUsing(
				static function ( array $candidates, string $field ) use ( &$documentFilterCalls ): array {
					if ( $field === BuyerFieldsResolverService::FIELD_DOCUMENT ) {
						++$documentFilterCalls;
					}
					return $candidates;
				}
			);

		self::assertResponseUnchanged( $meta, $this->fill( $meta ) );
		self::assertSame( 0, $documentFilterCalls, 'filtro não é aplicado para document' );
	}

	public function validKnownDocumentsWithPagbank(): array {
		return array(
			'valid cpf, pagbank other cpf'            => array(
				array(
					array( '_billing_cpf', '529.982.247-25' ),
					array( '_rm_pagbank_customer_document', '11144477735' ),
				),
			),
			'valid cnpj alone, pagbank cpf'           => array(
				array(
					array( '_billing_cnpj', '11.222.333/0001-81' ),
					array( '_rm_pagbank_customer_document', self::VALID_CPF ),
				),
			),
			'company person type, pagbank cnpj'       => array(
				array(
					array( '_billing_persontype', '2' ),
					array( '_billing_cpf', self::VALID_CPF ),
					array( '_rm_pagbank_customer_document', self::VALID_CNPJ ),
				),
			),
			'copied blocks field, pagbank other cpf'  => array(
				array(
					array( '_wc_billing/melhor-envio-cotacao/billing-document', self::VALID_CPF ),
					array( '_billing_persontype', '1' ),
					array( '_billing_cpf', self::VALID_CPF ),
					array( '_billing_cnpj', '' ),
					array( '_rm_pagbank_customer_document', '11144477735' ),
				),
			),
		);
	}

	public function test_pagbank_document_replaces_invalid_known_document_once(): void {
		$meta = array(
			array( '_billing_cpf', '111.111.111-11' ),
			array( '_rm_pagbank_customer_document', self::VALID_CNPJ ),
		);

		self::assertSame(
			array(
				array( '_rm_pagbank_customer_document', self::VALID_CNPJ ),
				array( '_billing_cpf', '' ),
				array( '_billing_cnpj', self::VALID_CNPJ ),
				array( '_billing_persontype', '2' ),
			),
			self::metaPairs( $this->fill( $meta ) )
		);
	}

	public function test_invalid_pagbank_document_falls_back_to_next_candidate(): void {
		$values = self::metaValues(
			$this->fill(
				array(
					array( '_rm_pagbank_customer_document', '00000000000' ),
					array( '_billing_documento', '529.982.247-25' ),
				)
			)
		);

		self::assertSame( self::VALID_CPF, $values['_billing_cpf'] );
	}

	/*
	 * Helpers
	 */

	/**
	 * @param array<int, array{0: string, 1: mixed}> $meta
	 */
	private function fill( array $meta ): \WP_REST_Response {
		$order = $this->mockOrderWithMeta( $meta );

		return $this->controller->fillBuyerFields( self::responseFor( $order ), $order );
	}

	/**
	 * Resposta com as mesmas metas do pedido, como objetos (WC_Meta_Data no WooCommerce).
	 */
	private static function responseFor( \WC_Order $order ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'id'        => 1,
				'meta_data' => $order->get_meta_data(),
			)
		);
	}

	/**
	 * @param array<int, array{0: string, 1: mixed}> $meta
	 */
	private static function assertResponseUnchanged( array $meta, \WP_REST_Response $response ): void {
		self::assertSame( $meta, self::metaPairs( $response ) );
	}

	/**
	 * @return array<int, array{0: string, 1: mixed}>
	 */
	private static function metaPairs( \WP_REST_Response $response ): array {
		return array_map(
			static function ( $meta ): array {
				return is_array( $meta ) ? array( $meta['key'], $meta['value'] ) : array( $meta->key, $meta->value );
			},
			$response->get_data()['meta_data']
		);
	}

	/**
	 * Valor da primeira entrada de cada chave, como o MI lê.
	 *
	 * @return array<string, mixed>
	 */
	private static function metaValues( \WP_REST_Response $response ): array {
		$values = array();

		foreach ( self::metaPairs( $response ) as list( $key, $value ) ) {
			if ( ! array_key_exists( $key, $values ) ) {
				$values[ $key ] = $value;
			}
		}

		return $values;
	}
}
