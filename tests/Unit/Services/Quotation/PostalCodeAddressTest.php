<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Quotation;

use MelhorEnvio\Services\Quotation\PostalCodeAddress;
use MelhorEnvio\Tests\TestCase;

/**
 * Os corpos "live" abaixo reproduzem o formato devolvido pelas APIs reais (conferido com
 * CEPs públicos de logradouro conhecido): ME usa {cidade, tipo, ibge}; ViaCEP usa {localidade,
 * complemento, estado, regiao, ibge, gia, ddd, siafi}.
 */
final class PostalCodeAddressTest extends TestCase {

	private const CONTRACT_KEYS = array( 'postcode', 'street', 'neighborhood', 'city', 'state', 'source' );

	public function test_maps_live_melhor_envio_body_to_the_contract_fields_only(): void {
		$address = PostalCodeAddress::fromSourceBody(
			'01310100',
			array(
				'cep'        => '01310100',
				'logradouro' => 'Avenida Paulista',
				'tipo'       => 'Avenida',
				'bairro'     => 'Bela Vista',
				'cidade'     => 'São Paulo',
				'uf'         => 'SP',
				'ibge'       => '3550308',
			),
			PostalCodeAddress::SOURCE_MELHOR_ENVIO
		);

		self::assertTrue( $address->isFound() );
		self::assertFalse( $address->isNotFound() );
		self::assertFalse( $address->isUnavailable() );
		self::assertSame(
			array(
				'postcode'     => '01310100',
				'street'       => 'Avenida Paulista',
				'neighborhood' => 'Bela Vista',
				'city'         => 'São Paulo',
				'state'        => 'SP',
				'source'       => 'melhorenvio',
			),
			$address->toArray()
		);
	}

	public function test_maps_live_viacep_body_using_localidade_and_ignores_complemento(): void {
		$address = PostalCodeAddress::fromSourceBody(
			'01001000',
			array(
				'cep'         => '01001-000',
				'logradouro'  => 'Praça da Sé',
				'complemento' => 'lado ímpar',
				'unidade'     => '',
				'bairro'      => 'Sé',
				'localidade'  => 'São Paulo',
				'uf'          => 'SP',
				'estado'      => 'São Paulo',
				'regiao'      => 'Sudeste',
				'ibge'        => '3550308',
				'gia'         => '1004',
				'ddd'         => '11',
				'siafi'       => '7107',
			),
			PostalCodeAddress::SOURCE_VIACEP
		);

		$data = $address->toArray();

		self::assertSame( self::CONTRACT_KEYS, array_keys( $data ) );
		self::assertSame( '01001000', $data['postcode'], 'O CEP da resposta é o normalizado, não o "01001-000" do ViaCEP.' );
		self::assertSame( 'São Paulo', $data['city'] );
		self::assertSame( 'viacep', $data['source'] );
		// RN10: complemento nunca é preenchido.
		self::assertStringNotContainsString( 'lado ímpar', (string) json_encode( $data, JSON_UNESCAPED_UNICODE ) );
	}

	public function test_city_falls_back_to_localidade_when_cidade_is_null(): void {
		$address = PostalCodeAddress::fromSourceBody( '01001000', array( 'cidade' => null, 'localidade' => 'São Paulo', 'uf' => 'SP' ), 'viacep' );

		self::assertSame( 'São Paulo', $address->toArray()['city'] );
	}

	public function test_city_wide_postcode_with_null_street_and_neighborhood_is_found_with_empty_strings(): void {
		$address = PostalCodeAddress::fromSourceBody(
			'13560970',
			array( 'cep' => '13560970', 'logradouro' => null, 'tipo' => null, 'bairro' => null, 'cidade' => 'São Carlos', 'uf' => 'SP' ),
			'melhorenvio'
		);

		self::assertTrue( $address->isFound() );
		self::assertSame( '', $address->toArray()['street'] );
		self::assertSame( '', $address->toArray()['neighborhood'] );
	}

	public function test_state_is_upper_cased(): void {
		self::assertSame( 'RJ', PostalCodeAddress::fromSourceBody( '20040002', array( 'uf' => 'rj' ), 'melhorenvio' )->toArray()['state'] );
	}

	public function test_strips_markup_and_surrounding_spaces_from_source_values(): void {
		$address = PostalCodeAddress::fromSourceBody(
			'01001000',
			array(
				'logradouro' => '  <img src=x onerror=alert(1)>Rua <b>Fictícia</b>  ',
				'bairro'     => '<script>alert(1)</script>Centro',
				'cidade'     => "São Paulo\n",
				'uf'         => ' sp ',
			),
			'melhorenvio'
		);

		$data = $address->toArray();

		self::assertSame( 'Rua Fictícia', $data['street'] );
		self::assertStringNotContainsString( '<', $data['neighborhood'] );
		self::assertSame( 'São Paulo', $data['city'] );
		self::assertSame( 'SP', $data['state'] );
	}

	/**
	 * @dataProvider nonScalarValues
	 *
	 * @param mixed $value
	 */
	public function test_non_scalar_source_values_become_empty_strings( $value ): void {
		$data = PostalCodeAddress::fromSourceBody(
			'01001000',
			array( 'logradouro' => $value, 'bairro' => $value, 'cidade' => $value, 'uf' => 'SP' ),
			'melhorenvio'
		)->toArray();

		self::assertSame( '', $data['street'] );
		self::assertSame( '', $data['neighborhood'] );
		self::assertSame( '', $data['city'] );
	}

	public function nonScalarValues(): array {
		return array(
			'array'  => array( array( 'Rua A' ) ),
			'object' => array( (object) array( 'nome' => 'Rua A' ) ),
			'null'   => array( null ),
		);
	}

	public function test_not_found_and_unavailable_expose_only_the_postcode(): void {
		foreach ( array( PostalCodeAddress::notFound( '99999999' ), PostalCodeAddress::unavailable( '99999999' ) ) as $address ) {
			self::assertFalse( $address->isFound() );
			self::assertSame(
				array( 'postcode' => '99999999', 'street' => '', 'neighborhood' => '', 'city' => '', 'state' => '', 'source' => '' ),
				$address->toArray()
			);
		}

		self::assertTrue( PostalCodeAddress::notFound( '1' )->isNotFound() );
		self::assertTrue( PostalCodeAddress::unavailable( '1' )->isUnavailable() );
	}

	public function test_found_address_round_trips_through_the_cache_without_leaking_status(): void {
		$original = PostalCodeAddress::fromSourceBody( '01001000', array( 'logradouro' => 'Praça da Sé', 'bairro' => 'Sé', 'cidade' => 'São Paulo', 'uf' => 'SP', 'ibge' => '3550308' ), 'melhorenvio' );

		$cached = $original->toCache();
		self::assertSame( 'found', $cached['status'] );
		self::assertArrayNotHasKey( 'ibge', $cached );

		$restored = PostalCodeAddress::fromCache( '01001000', $cached );

		self::assertNotNull( $restored );
		self::assertSame( $original->toArray(), $restored->toArray() );
		self::assertSame( self::CONTRACT_KEYS, array_keys( $restored->toArray() ) );
	}

	public function test_not_found_round_trips_through_the_cache(): void {
		$cached = PostalCodeAddress::notFound( '99999999' )->toCache();

		self::assertSame( array( 'status' => 'not_found' ), $cached );
		self::assertTrue( PostalCodeAddress::fromCache( '99999999', $cached )->isNotFound() );
	}

	public function test_cache_entry_uses_the_requested_postcode_and_drops_unknown_keys(): void {
		$restored = PostalCodeAddress::fromCache(
			'01001000',
			array(
				'status'   => 'found',
				'postcode' => '99999999',
				'street'   => '<b>Praça da Sé</b>',
				'city'     => 'São Paulo',
				'state'    => 'SP',
				'source'   => 'melhorenvio',
				'ibge'     => '3550308',
				'ip'       => '203.0.113.10',
			)
		);

		self::assertNotNull( $restored );
		self::assertSame( '01001000', $restored->toArray()['postcode'] );
		self::assertSame( 'Praça da Sé', $restored->toArray()['street'] );
		self::assertSame( '', $restored->toArray()['neighborhood'] );
		self::assertSame( self::CONTRACT_KEYS, array_keys( $restored->toArray() ) );
	}

	/**
	 * @dataProvider unusableCacheEntries
	 *
	 * @param mixed $entry
	 */
	public function test_unusable_cache_entries_are_ignored( $entry ): void {
		self::assertNull( PostalCodeAddress::fromCache( '01001000', $entry ) );
	}

	public function unusableCacheEntries(): array {
		return array(
			'transient miss'   => array( false ),
			'string'           => array( 'SP' ),
			'unavailable'      => array( array( 'status' => 'unavailable' ) ),
			'unknown status'   => array( array( 'status' => 'whatever', 'state' => 'SP' ) ),
			'found without uf' => array( array( 'status' => 'found', 'city' => 'São Paulo', 'state' => '' ) ),
		);
	}
}
