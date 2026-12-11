<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Support;

use MelhorEnvio\Support\BrazilianDocument;
use MelhorEnvio\Tests\TestCase;

final class BrazilianDocumentTest extends TestCase {

	/**
	 * @dataProvider normalizedDocuments
	 */
	public function test_normalize_strips_mask_and_uppercases( string $document, string $expected ): void {
		self::assertSame( $expected, BrazilianDocument::normalize( $document ) );
	}

	public function normalizedDocuments(): array {
		return array(
			'masked cpf'             => array( '529.982.247-25', '52998224725' ),
			'cpf with spaces'        => array( ' 529 982 247 25 ', '52998224725' ),
			'masked cnpj'            => array( '11.222.333/0001-81', '11222333000181' ),
			'lowercase alphanumeric' => array( '12.abc.345/01de-35', '12ABC34501DE35' ),
			'empty'                  => array( '', '' ),
		);
	}

	/**
	 * @dataProvider validCpfs
	 */
	public function test_is_valid_cpf_accepts_valid_cpf( string $cpf ): void {
		self::assertTrue( BrazilianDocument::isValidCpf( $cpf ) );
	}

	public function validCpfs(): array {
		return array(
			'raw'         => array( '52998224725' ),
			'other valid' => array( '11144477735' ),
		);
	}

	/**
	 * @dataProvider invalidCpfs
	 */
	public function test_is_valid_cpf_rejects_invalid_cpf( string $cpf ): void {
		self::assertFalse( BrazilianDocument::isValidCpf( $cpf ) );
	}

	public function invalidCpfs(): array {
		return array(
			'empty'                   => array( '' ),
			'wrong check digits'      => array( '52998224724' ),
			'repeated digits'         => array( '00000000000' ),
			'repeated ones'           => array( '11111111111' ),
			'too short'               => array( '5299822472' ),
			'too long'                => array( '529982247250' ),
			'masked (not normalized)' => array( '529.982.247-25' ),
			'letters'                 => array( '5299822472A' ),
		);
	}

	/**
	 * @dataProvider validCnpjs
	 */
	public function test_is_valid_cnpj_accepts_valid_cnpj( string $cnpj ): void {
		self::assertTrue( BrazilianDocument::isValidCnpj( $cnpj ) );
	}

	public function validCnpjs(): array {
		return array(
			'numeric'      => array( '11222333000181' ),
			'alphanumeric' => array( '12ABC34501DE35' ),
		);
	}

	/**
	 * @dataProvider invalidCnpjs
	 */
	public function test_is_valid_cnpj_rejects_invalid_cnpj( string $cnpj ): void {
		self::assertFalse( BrazilianDocument::isValidCnpj( $cnpj ) );
	}

	public function invalidCnpjs(): array {
		return array(
			'empty'                       => array( '' ),
			'wrong check digits'          => array( '11222333000182' ),
			'repeated digits'             => array( '11111111111111' ),
			'repeated zeros'              => array( '00000000000000' ),
			'too short'                   => array( '1122233300018' ),
			'letters in check digits'     => array( '12ABC34501DE3A' ),
			'alphanumeric wrong checksum' => array( '12ABC34501DE36' ),
			'lowercase (not normalized)'  => array( '12abc34501de35' ),
		);
	}

	/**
	 * @dataProvider documentTypes
	 */
	public function test_type_normalizes_and_identifies_document( string $document, ?string $expected ): void {
		self::assertSame( $expected, BrazilianDocument::type( $document ) );
	}

	public function documentTypes(): array {
		return array(
			'masked cpf'             => array( '529.982.247-25', BrazilianDocument::TYPE_CPF ),
			'masked cnpj'            => array( '11.222.333/0001-81', BrazilianDocument::TYPE_CNPJ ),
			'lowercase alphanumeric' => array( '12.abc.345/01de-35', BrazilianDocument::TYPE_CNPJ ),
			'invalid cpf'            => array( '111.111.111-11', null ),
			'invalid cnpj'           => array( '11.222.333/0001-82', null ),
			'neither length'         => array( '123456', null ),
			'empty'                  => array( '', null ),
		);
	}
}
