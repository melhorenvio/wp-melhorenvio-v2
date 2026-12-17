<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Order;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use MelhorEnvio\Services\Order\BuyerFieldsResolverService;
use MelhorEnvio\Services\Order\CheckoutFieldLabelMapService;
use MelhorEnvio\Support\BrazilianDocument;
use MelhorEnvio\Tests\TestCase;
use MelhorEnvio\Tests\Unit\Services\Order\Fixtures\BuyerFieldsFixtures;

final class BuyerFieldsResolverServiceTest extends TestCase {

	use BuyerFieldsFixtures;

	private const VALID_CPF        = '52998224725';
	private const OTHER_VALID_CPF  = '11144477735';
	private const VALID_CNPJ       = '11222333000181';
	private const VALID_ALPHA_CNPJ = '12ABC34501DE35';
	private const INVALID_CPF      = '111.111.111-11';

	private BuyerFieldsResolverService $resolver;

	protected function setUp(): void {
		parent::setUp();
		$this->setUpBuyerFields();

		$this->resolver = new BuyerFieldsResolverService( new CheckoutFieldLabelMapService() );
	}

	protected function tearDown(): void {
		$this->tearDownBuyerFields();
		parent::tearDown();
	}

	/*
	 * resolveDocument
	 */

	public function test_returns_null_when_order_has_no_document(): void {
		self::assertNull( $this->resolver->resolveDocument( $this->mockOrderWithMeta( array( array( '_billing_phone_number', '11999999999' ) ) ) ) );
	}

	public function test_known_key_returns_normalized_value_and_source_key(): void {
		$order = $this->mockOrderWithMeta( array( array( '_billing_cpf', '529.982.247-25' ) ) );

		self::assertSame(
			array( 'type' => BrazilianDocument::TYPE_CPF, 'value' => self::VALID_CPF, 'key' => '_billing_cpf' ),
			$this->resolver->resolveDocument( $order )
		);
	}

	/**
	 * @dataProvider candidatePriority
	 *
	 * @param array<int, array{0: string, 1: string}> $meta
	 */
	public function test_follows_candidate_priority( array $meta, string $expectedKey ): void {
		$document = $this->resolver->resolveDocument( $this->mockOrderWithMeta( $meta ) );

		self::assertSame( $expectedKey, $document['key'] );
		self::assertSame( self::VALID_CPF, $document['value'] );
	}

	public function candidatePriority(): array {
		return array(
			'pagar.me blocks before our field'   => array(
				array(
					array( '_wc_billing/melhor-envio-cotacao/billing-document', self::OTHER_VALID_CPF ),
					array( '_wc_billing/address/document', self::VALID_CPF ),
				),
				'_wc_billing/address/document',
			),
			'our billing field before shipping'  => array(
				array(
					array( '_wc_shipping/melhor-envio-cotacao/billing-document', self::OTHER_VALID_CPF ),
					array( '_wc_billing/melhor-envio-cotacao/billing-document', self::VALID_CPF ),
				),
				'_wc_billing/melhor-envio-cotacao/billing-document',
			),
			'our field before name discovery'    => array(
				array(
					array( '_billing_documento', self::OTHER_VALID_CPF ),
					array( '_wc_shipping/melhor-envio-cotacao/billing-document', self::VALID_CPF ),
				),
				'_wc_shipping/melhor-envio-cotacao/billing-document',
			),
			'billing names before shipping'      => array(
				array(
					array( '_shipping_cpf', self::OTHER_VALID_CPF ),
					array( 'billing_cpf_cnpj', self::VALID_CPF ),
				),
				'billing_cpf_cnpj',
			),
			'shipping names before other'        => array(
				array(
					array( '_wc_other/acme/cpf', self::OTHER_VALID_CPF ),
					array( '_wc_shipping/acme/documento', self::VALID_CPF ),
				),
				'_wc_shipping/acme/documento',
			),
			'other group as last name candidate' => array(
				array( array( '_wc_other/acme/cpf', self::VALID_CPF ) ),
				'_wc_other/acme/cpf',
			),
		);
	}

	public function test_skips_invalid_candidates_and_unsupported_values(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_billing_cpf', self::INVALID_CPF ),
				array( '_billing_cnpj', '11.111.111/1111-11' ),
				array( '_wc_billing/address/document', array( 'number' => self::OTHER_VALID_CPF ) ),
				array( '_billing_documento', (object) array( 'cpf' => self::OTHER_VALID_CPF ) ),
				array( '_billing_document', '000.000.000-00' ),
				array( '_shipping_cpf', ' 529.982.247-25 ' ),
			)
		);

		self::assertSame(
			array( 'type' => BrazilianDocument::TYPE_CPF, 'value' => self::VALID_CPF, 'key' => '_shipping_cpf' ),
			$this->resolver->resolveDocument( $order )
		);
	}

	public function test_returns_null_when_every_candidate_is_invalid(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_billing_cpf', self::INVALID_CPF ),
				array( '_wc_billing/address/document', '123' ),
			)
		);

		self::assertNull( $this->resolver->resolveDocument( $order ) );
	}

	public function test_first_meta_wins_when_key_is_repeated(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_billing_documento', self::INVALID_CPF ),
				array( '_billing_documento', self::VALID_CPF ),
			)
		);

		self::assertNull( $this->resolver->resolveDocument( $order ) );
	}

	public function test_prefers_cpf_without_person_type(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_wc_billing/address/document', self::VALID_CNPJ ),
				array( '_billing_documento', self::VALID_CPF ),
			)
		);

		self::assertSame( '_billing_documento', $this->resolver->resolveDocument( $order )['key'] );
	}

	public function test_prefers_cnpj_when_person_type_is_company(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_billing_persontype', '2' ),
				array( '_wc_billing/address/document', self::VALID_CPF ),
				array( '_billing_documento', '12.abc.345/01de-35' ),
			)
		);

		self::assertSame(
			array( 'type' => BrazilianDocument::TYPE_CNPJ, 'value' => self::VALID_ALPHA_CNPJ, 'key' => '_billing_documento' ),
			$this->resolver->resolveDocument( $order )
		);
	}

	public function test_valid_document_in_keys_read_by_integrador_always_wins(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_billing_cnpj', self::VALID_CNPJ ),
				array( '_wc_billing/address/document', self::VALID_CPF ),
			)
		);

		self::assertSame( '_billing_cnpj', $this->resolver->resolveDocument( $order )['key'] );
	}

	public function test_person_type_does_not_change_valid_cpf_read_by_integrador(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_billing_persontype', '2' ),
				array( '_billing_cpf', self::VALID_CPF ),
				array( '_billing_cnpj', self::VALID_CNPJ ),
			)
		);

		self::assertSame( '_billing_cpf', $this->resolver->resolveDocument( $order )['key'] );
	}

	/**
	 * @dataProvider filtersThatDropKnownKeys
	 */
	public function test_filter_cannot_override_valid_document_in_keys_read_by_integrador( callable $filter ): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_billing_cnpj', self::VALID_CNPJ ),
				array( '_billing_cpf', self::VALID_CPF ),
				array( '_minha_loja_cpf', self::OTHER_VALID_CPF ),
			)
		);

		Filters\expectApplied( BuyerFieldsResolverService::FILTER )->zeroOrMoreTimes()->andReturnUsing( $filter );

		self::assertSame(
			array( 'type' => BrazilianDocument::TYPE_CPF, 'value' => self::VALID_CPF, 'key' => '_billing_cpf' ),
			$this->resolver->resolveDocument( $order )
		);
	}

	public function filtersThatDropKnownKeys(): array {
		return array(
			'replaces the list' => array(
				static function (): array {
					return array( '_minha_loja_cpf' );
				},
			),
			'reverses the list' => array(
				static function ( array $candidates ): array {
					return array_reverse( $candidates );
				},
			),
		);
	}

	public function test_valid_cnpj_read_by_integrador_wins_over_invalid_cpf(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_billing_cpf', self::INVALID_CPF ),
				array( '_billing_cnpj', self::VALID_CNPJ ),
				array( '_billing_documento', self::VALID_CPF ),
			)
		);

		self::assertSame( '_billing_cnpj', $this->resolver->resolveDocument( $order )['key'] );
	}

	/**
	 * @dataProvider metaKeysNotDiscoveredByName
	 */
	public function test_name_discovery_only_accepts_keys_anchored_on_a_group( string $key ): void {
		self::assertNull( $this->resolver->resolveDocument( $this->mockOrderWithMeta( array( array( $key, self::VALID_CPF ) ) ) ) );
	}

	public function metaKeysNotDiscoveredByName(): array {
		return array(
			'no group'                   => array( '_cpf' ),
			'other prefix'               => array( '_customer_document' ),
			'order meta'                 => array( '_order_cpf' ),
			'term is not the whole name' => array( '_billing_cpf_do_titular' ),
			'blocks without namespace'   => array( '_wc_billing/cpf' ),
		);
	}

	public function test_label_discovery_is_not_consulted_when_a_candidate_is_valid(): void {
		$this->givenBlocksAdditionalFields( array( 'acme/doc' => array( 'label' => 'CPF', 'location' => 'address' ) ) );
		$classicCalls = 0;
		Functions\when( 'WC' )->alias(
			static function () use ( &$classicCalls ) {
				++$classicCalls;
				return null;
			}
		);

		$this->resolver->resolveDocument( $this->mockOrderWithMeta( array( array( '_billing_cpf', self::VALID_CPF ) ) ) );

		self::assertSame( 0, CheckoutFields::$calls );
		self::assertSame( 0, $classicCalls );
	}

	public function test_discovers_document_by_blocks_field_label(): void {
		$this->givenBlocksAdditionalFields(
			array(
				'acme/doc-fiscal' => array( 'label' => 'CPF/CNPJ', 'location' => 'address' ),
			)
		);
		$order = $this->mockOrderWithMeta( array( array( '_wc_shipping/acme/doc-fiscal', '11.222.333/0001-81' ) ) );

		self::assertSame(
			array( 'type' => BrazilianDocument::TYPE_CNPJ, 'value' => self::VALID_CNPJ, 'key' => '_wc_shipping/acme/doc-fiscal' ),
			$this->resolver->resolveDocument( $order )
		);
	}

	public function test_discovers_document_by_classic_field_label_ignoring_case_and_accents(): void {
		$this->givenClassicCheckoutFields(
			array( 'order' => array( 'campo_7' => array( 'label' => 'Nº do DOCUMENTO (CPF)' ) ) )
		);
		$order = $this->mockOrderWithMeta( array( array( 'campo_7', self::VALID_CPF ) ) );

		self::assertSame( 'campo_7', $this->resolver->resolveDocument( $order )['key'] );
	}

	/**
	 * @dataProvider excludedDocumentLabels
	 */
	public function test_label_discovery_ignores_excluded_terms( string $label ): void {
		$this->givenClassicCheckoutFields( array( 'billing' => array( 'billing_field_9' => array( 'label' => $label ) ) ) );
		$order = $this->mockOrderWithMeta( array( array( '_billing_field_9', self::VALID_CPF ) ) );

		self::assertNull( $this->resolver->resolveDocument( $order ) );
	}

	public function excludedDocumentLabels(): array {
		return array(
			'card holder' => array( 'CPF do titular do cartão' ),
			'phone'       => array( 'Telefone (CPF)' ),
			'not a doc'   => array( 'Apelido' ),
		);
	}

	/*
	 * resolveAddressField
	 */

	public function test_address_field_uses_known_key_first(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_wc_shipping/acme/numero', '999' ),
				array( '_shipping_number', ' 120 ' ),
			)
		);

		self::assertSame( '120', $this->resolver->resolveAddressField( $order, 'shipping', 'number' ) );
	}

	/**
	 * @dataProvider addressCandidates
	 *
	 * @param array<int, array{0: string, 1: mixed}> $meta
	 */
	public function test_address_field_falls_back_through_candidates( array $meta, string $group, string $field, ?string $expected ): void {
		self::assertSame( $expected, $this->resolver->resolveAddressField( $this->mockOrderWithMeta( $meta ), $group, $field ) );
	}

	public function addressCandidates(): array {
		return array(
			'our blocks field'                      => array(
				array(
					array( '_shipping_number', '   ' ),
					array( '_wc_shipping/melhor-envio-cotacao/address-number', 'S/N' ),
				),
				'shipping',
				'number',
				'S/N',
			),
			'third party blocks field by name'      => array(
				array( array( '_wc_shipping/acme/bairro', 'Centro' ) ),
				'shipping',
				'neighborhood',
				'Centro',
			),
			'classic name without underscore'       => array(
				array( array( 'billing_house_number', '123A' ) ),
				'billing',
				'number',
				'123A',
			),
			'district alias'                        => array(
				array( array( '_billing_district', 'Savassi' ) ),
				'billing',
				'neighborhood',
				'Savassi',
			),
			'billing value never fills shipping'    => array(
				array(
					array( '_billing_number', '10' ),
					array( '_wc_billing/acme/numero', '10' ),
				),
				'shipping',
				'number',
				null,
			),
			'phone, order and tracking numbers'     => array(
				array(
					array( '_billing_phone_number', '11999999999' ),
					array( '_order_number', '1001' ),
					array( '_tracking_number', 'BR123' ),
					array( '_shipping_tracking_number', 'BR123' ),
				),
				'shipping',
				'number',
				null,
			),
			'structured value is ignored'           => array(
				array( array( '_shipping_number', array( '12' ) ) ),
				'shipping',
				'number',
				null,
			),
		);
	}

	public function test_address_field_discovered_by_label_only_in_its_group(): void {
		$this->givenBlocksAdditionalFields( array( 'acme/n' => array( 'label' => 'Número', 'location' => 'address' ) ) );
		$this->givenClassicCheckoutFields( array( 'shipping' => array( 'shipping_field_2' => array( 'label' => 'Bairro' ) ) ) );
		$order = $this->mockOrderWithMeta(
			array(
				array( '_wc_billing/acme/n', '77' ),
				array( '_shipping_field_2', 'Centro' ),
			)
		);

		self::assertNull( $this->resolver->resolveAddressField( $order, 'shipping', 'number' ) );
		self::assertSame( '77', $this->resolver->resolveAddressField( $order, 'billing', 'number' ) );
		self::assertSame( 'Centro', $this->resolver->resolveAddressField( $order, 'shipping', 'neighborhood' ) );
	}

	/**
	 * @dataProvider excludedNumberLabels
	 */
	public function test_number_label_discovery_ignores_excluded_terms( string $label ): void {
		$this->givenClassicCheckoutFields( array( 'shipping' => array( 'shipping_field_3' => array( 'label' => $label ) ) ) );
		$order = $this->mockOrderWithMeta( array( array( '_shipping_field_3', '12345' ) ) );

		self::assertNull( $this->resolver->resolveAddressField( $order, 'shipping', 'number' ) );
	}

	public function excludedNumberLabels(): array {
		return array(
			'phone'       => array( 'Número de telefone' ),
			'cell phone'  => array( 'Número do celular' ),
			'whatsapp'    => array( 'Número do WhatsApp' ),
			'contact'     => array( 'Número para contato' ),
			'id card'     => array( 'Número do RG' ),
			'order'       => array( 'Número do pedido' ),
			'card'        => array( 'Número do cartão' ),
			'installment' => array( 'Número de parcelas' ),
			'tracking'    => array( 'Número de rastreio' ),
			'document'    => array( 'Número do documento' ),
			'no number'   => array( 'Endereço' ),
			'complement'  => array( 'Número / Complemento' ),
		);
	}

	/**
	 * @dataProvider addressNumberLabels
	 */
	public function test_number_label_discovery_accepts_address_number_labels( string $label ): void {
		$this->givenClassicCheckoutFields( array( 'shipping' => array( 'shipping_field_3' => array( 'label' => $label ) ) ) );
		$order = $this->mockOrderWithMeta( array( array( '_shipping_field_3', '120' ) ) );

		self::assertSame( '120', $this->resolver->resolveAddressField( $order, 'shipping', 'number' ) );
	}

	public function addressNumberLabels(): array {
		return array(
			'numero'       => array( 'Número' ),
			'ordinal'      => array( 'Nº' ),
			'abbreviation' => array( 'N.' ),
			'house'        => array( 'Número da casa' ),
			'address'      => array( 'Número do endereço' ),
			'english'      => array( 'House number' ),
			'nro'          => array( 'Nro' ),
			'num'          => array( 'Núm.' ),
			'degree sign'  => array( 'N°' ),
			'nr'           => array( 'Nr.' ),
			'nr uppercase' => array( 'NR' ),
			'nr of house'  => array( 'Nr. da casa' ),
		);
	}

	public function test_address_field_rejects_unknown_group_or_field(): void {
		$this->expectException( \InvalidArgumentException::class );

		$this->resolver->resolveAddressField( $this->mockOrderWithMeta( array() ), 'other', 'number' );
	}

	/*
	 * Filtro melhorenvio_buyer_field_candidates
	 */

	public function test_filter_receives_candidates_and_can_add_keys(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_billing_documento', self::INVALID_CPF ),
				array( '_minha_loja_cpf', self::VALID_CPF ),
			)
		);

		Filters\expectApplied( BuyerFieldsResolverService::FILTER )
			->once()
			->with(
				array(
					'_billing_cpf',
					'_billing_cnpj',
					'_wc_billing/address/document',
					'_rm_pagbank_customer_document',
					'_wc_billing/melhor-envio-cotacao/billing-document',
					'_wc_shipping/melhor-envio-cotacao/billing-document',
					'_billing_documento',
				),
				'document',
				$order
			)
			->andReturnUsing(
				static function ( array $candidates ): array {
					$candidates[] = '_minha_loja_cpf';
					return $candidates;
				}
			);

		self::assertSame( '_minha_loja_cpf', $this->resolver->resolveDocument( $order )['key'] );
	}

	public function test_filter_receives_group_and_field_for_address(): void {
		$order = $this->mockOrderWithMeta( array( array( '_endereco_numero', '42' ) ) );

		Filters\expectApplied( BuyerFieldsResolverService::FILTER )
			->once()
			->with(
				array( '_shipping_number', '_wc_shipping/melhor-envio-cotacao/address-number' ),
				'shipping_number',
				$order
			)
			->andReturnUsing(
				static function ( array $candidates ): array {
					return array_merge( array( '_endereco_numero' ), $candidates );
				}
			);

		self::assertSame( '42', $this->resolver->resolveAddressField( $order, 'shipping', 'number' ) );
	}

	public function test_filter_returning_garbage_keeps_default_candidates(): void {
		$order = $this->mockOrderWithMeta( array( array( '_billing_documento', self::VALID_CPF ) ) );

		Filters\expectApplied( BuyerFieldsResolverService::FILTER )->once()->andReturn( 'nope' );

		self::assertSame( '_billing_documento', $this->resolver->resolveDocument( $order )['key'] );
	}

	/*
	 * Casos de borda (QA)
	 */

	/**
	 * @dataProvider alphanumericCnpjSpellings
	 */
	public function test_alphanumeric_cnpj_is_normalized_whatever_the_case_and_mask( string $value ): void {
		$order = $this->mockOrderWithMeta( array( array( '_billing_documento', $value ) ) );

		self::assertSame(
			array( 'type' => BrazilianDocument::TYPE_CNPJ, 'value' => self::VALID_ALPHA_CNPJ, 'key' => '_billing_documento' ),
			$this->resolver->resolveDocument( $order )
		);
	}

	public function alphanumericCnpjSpellings(): array {
		return array(
			'uppercase with mask'      => array( '12.ABC.345/01DE-35' ),
			'lowercase with mask'      => array( '12.abc.345/01de-35' ),
			'mixed case without mask'  => array( '12AbC34501dE35' ),
			'spaces around and inside' => array( ' 12 abc 345 01de 35 ' ),
		);
	}

	/**
	 * @dataProvider invalidAlphanumericCnpjs
	 */
	public function test_invalid_alphanumeric_cnpj_is_skipped( string $value ): void {
		self::assertNull( $this->resolver->resolveDocument( $this->mockOrderWithMeta( array( array( '_billing_documento', $value ) ) ) ) );
	}

	public function invalidAlphanumericCnpjs(): array {
		return array(
			'wrong check digit'          => array( '12.abc.345/01de-36' ),
			'letter in check digits'     => array( '12ABC34501DE3A' ),
			'repeated letter'            => array( 'AAAAAAAAAAAAAA' ),
			'13 characters'              => array( '12ABC34501DE3' ),
			'15 characters'              => array( '12ABC34501DE355' ),
		);
	}

	public function test_first_valid_entry_wins_when_known_key_is_repeated(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_billing_cpf', '529.982.247-25' ),
				array( '_billing_cpf', self::INVALID_CPF ),
			)
		);

		self::assertSame(
			array( 'type' => BrazilianDocument::TYPE_CPF, 'value' => self::VALID_CPF, 'key' => '_billing_cpf' ),
			$this->resolver->resolveDocument( $order )
		);
	}

	public function test_repeated_invalid_known_key_falls_back_to_next_candidate(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_billing_cpf', self::INVALID_CPF ),
				array( '_billing_cpf', self::OTHER_VALID_CPF ),
				array( '_wc_billing/address/document', self::VALID_CPF ),
			)
		);

		self::assertSame( '_wc_billing/address/document', $this->resolver->resolveDocument( $order )['key'] );
	}

	public function test_other_group_document_is_discovered_by_name_after_billing_and_shipping(): void {
		$order = $this->mockOrderWithMeta( array( array( '_wc_other/acme/cpf_cnpj', '11.222.333/0001-81' ) ) );

		self::assertSame(
			array( 'type' => BrazilianDocument::TYPE_CNPJ, 'value' => self::VALID_CNPJ, 'key' => '_wc_other/acme/cpf_cnpj' ),
			$this->resolver->resolveDocument( $order )
		);
	}

	/**
	 * @dataProvider addressGroups
	 */
	public function test_other_group_never_fills_address_fields( string $group ): void {
		$this->givenBlocksAdditionalFields(
			array(
				'acme/n'      => array( 'label' => 'Número', 'location' => 'contact' ),
				'acme/bairro' => array( 'label' => 'Bairro', 'location' => 'order' ),
			)
		);
		$order = $this->mockOrderWithMeta(
			array(
				array( '_wc_other/acme/numero', '120' ),
				array( '_wc_other/acme/n', '121' ),
				array( '_wc_other/acme/bairro', 'Centro' ),
			)
		);

		self::assertNull( $this->resolver->resolveAddressField( $order, $group, 'number' ) );
		self::assertNull( $this->resolver->resolveAddressField( $order, $group, 'neighborhood' ) );
	}

	public function addressGroups(): array {
		return array(
			'billing'  => array( 'billing' ),
			'shipping' => array( 'shipping' ),
		);
	}

	public function test_blocks_contact_field_label_finds_document_in_other_group(): void {
		$this->givenBlocksAdditionalFields( array( 'acme/doc' => array( 'label' => 'CPF ou CNPJ', 'location' => 'contact' ) ) );
		$order = $this->mockOrderWithMeta( array( array( '_wc_other/acme/doc', '529.982.247-25' ) ) );

		self::assertSame(
			array( 'type' => BrazilianDocument::TYPE_CPF, 'value' => self::VALID_CPF, 'key' => '_wc_other/acme/doc' ),
			$this->resolver->resolveDocument( $order )
		);
	}

	public function test_label_map_is_built_once_for_many_orders(): void {
		$this->givenBlocksAdditionalFields( array( 'acme/doc' => array( 'label' => 'CPF', 'location' => 'address' ) ) );
		$classicCalls = 0;
		$this->givenClassicCheckoutFields( array( 'billing' => array( 'billing_field_1' => array( 'label' => 'CNPJ' ) ) ) );
		$wc = WC();
		Functions\when( 'WC' )->alias(
			static function () use ( &$classicCalls, $wc ) {
				++$classicCalls;
				return $wc;
			}
		);

		$found = array();
		foreach ( array( self::VALID_CPF, self::OTHER_VALID_CPF, '' ) as $index => $cpf ) {
			$meta = $cpf === ''
				? array( array( '_billing_field_1', self::VALID_CNPJ ) )
				: array( array( '_wc_billing/acme/doc', $cpf ) );

			$order   = $this->mockOrderWithMeta( $meta );
			$found[] = $this->resolver->resolveDocument( $order )['value'];
			$this->resolver->resolveAddressField( $order, 'shipping', 'number' );
		}

		self::assertSame( array( self::VALID_CPF, self::OTHER_VALID_CPF, self::VALID_CNPJ ), $found, 'cada pedido recebe o próprio documento' );
		self::assertSame( 1, CheckoutFields::$calls );
		self::assertSame( 1, $classicCalls );
	}

	/*
	 * PagBank como chave conhecida (QA rodada 2): caracteriza a prioridade nova.
	 */

	/**
	 * @dataProvider pagbankPriority
	 *
	 * @param array<int, array{0: string, 1: string}> $meta
	 */
	public function test_pagbank_priority_against_other_candidates( array $meta, string $expectedKey, string $expectedValue ): void {
		$document = $this->resolver->resolveDocument( $this->mockOrderWithMeta( $meta ) );

		self::assertSame( $expectedKey, $document['key'] );
		self::assertSame( $expectedValue, $document['value'] );
	}

	public function pagbankPriority(): array {
		return array(
			'valid _billing_cpf beats pagbank'                       => array(
				array(
					array( '_rm_pagbank_customer_document', self::OTHER_VALID_CPF ),
					array( '_billing_cpf', self::VALID_CPF ),
				),
				'_billing_cpf',
				self::VALID_CPF,
			),
			'pagar.me blocks beats pagbank'                          => array(
				array(
					array( '_rm_pagbank_customer_document', self::OTHER_VALID_CPF ),
					array( '_wc_billing/address/document', self::VALID_CPF ),
				),
				'_wc_billing/address/document',
				self::VALID_CPF,
			),
			'pagbank beats our blocks field not copied'              => array(
				array(
					array( '_wc_billing/melhor-envio-cotacao/billing-document', self::OTHER_VALID_CPF ),
					array( '_rm_pagbank_customer_document', self::VALID_CPF ),
				),
				'_rm_pagbank_customer_document',
				self::VALID_CPF,
			),
			'pagbank beats name discovery of same type'              => array(
				array(
					array( '_billing_documento', self::OTHER_VALID_CPF ),
					array( '_rm_pagbank_customer_document', self::VALID_CPF ),
				),
				'_rm_pagbank_customer_document',
				self::VALID_CPF,
			),
			'company person type: discovered cnpj beats pagbank cpf' => array(
				array(
					array( '_billing_persontype', '2' ),
					array( '_rm_pagbank_customer_document', self::VALID_CPF ),
					array( '_wc_billing/melhor-envio-cotacao/billing-document', '11.222.333/0001-81' ),
				),
				'_wc_billing/melhor-envio-cotacao/billing-document',
				self::VALID_CNPJ,
			),
			'no person type: discovered cpf beats pagbank cnpj'      => array(
				array(
					array( '_rm_pagbank_customer_document', self::VALID_CNPJ ),
					array( '_billing_documento', '529.982.247-25' ),
				),
				'_billing_documento',
				self::VALID_CPF,
			),
			'invalid pagbank is skipped'                             => array(
				array(
					array( '_rm_pagbank_customer_document', '52998224726' ),
					array( '_wc_shipping/melhor-envio-cotacao/billing-document', self::VALID_CPF ),
				),
				'_wc_shipping/melhor-envio-cotacao/billing-document',
				self::VALID_CPF,
			),
			'alphanumeric cnpj from pagbank'                         => array(
				array( array( '_rm_pagbank_customer_document', '12abc34501de35' ) ),
				'_rm_pagbank_customer_document',
				self::VALID_ALPHA_CNPJ,
			),
		);
	}

	public function test_filter_can_drop_pagbank_key(): void {
		$order = $this->mockOrderWithMeta(
			array(
				array( '_rm_pagbank_customer_document', self::OTHER_VALID_CPF ),
				array( '_billing_documento', self::VALID_CPF ),
			)
		);

		Filters\expectApplied( BuyerFieldsResolverService::FILTER )
			->once()
			->andReturnUsing(
				static function ( array $candidates ): array {
					return array_values( array_diff( $candidates, array( '_rm_pagbank_customer_document' ) ) );
				}
			);

		self::assertSame( '_billing_documento', $this->resolver->resolveDocument( $order )['key'] );
	}
}
