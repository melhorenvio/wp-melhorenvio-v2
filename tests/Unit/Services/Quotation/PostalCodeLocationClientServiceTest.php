<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Quotation;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use MelhorEnvio\Services\Quotation\PostalCodeLocationClientService;
use MelhorEnvio\Tests\TestCase;
use Mockery;
use WP_Error;

final class PostalCodeLocationClientServiceTest extends TestCase {

	private const ME_URL     = 'https://location.melhorenvio.com/01001000';
	private const VIACEP_URL = 'https://viacep.com.br/ws/01001000/json';

	private PostalCodeLocationClientService $service;

	/** @var \Mockery\MockInterface */
	private $logger;

	/** @var array<string, mixed> Response per requested URL. */
	private array $responses = array();

	/** @var array<int, array{0: string, 1: array}> */
	private array $requests = array();

	/** @var array<string, array{value: mixed, ttl: int}> */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();

		$this->service = new PostalCodeLocationClientService();
		$this->logger  = Mockery::mock( 'WC_Logger' );

		Functions\when( 'wc_get_logger' )->justReturn( $this->logger );
		Functions\when( 'wp_remote_get' )->alias(
			function ( string $url, array $args = array() ) {
				$this->requests[] = array( $url, $args );

				if ( ! array_key_exists( $url, $this->responses ) ) {
					throw new \LogicException( "Unexpected request to {$url}." );
				}

				return $this->responses[ $url ];
			}
		);
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ): bool {
				return $thing instanceof WP_Error;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response['response']['code'] ?? '';
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ): string {
				return $response['body'] ?? '';
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( string $key ) {
				return $this->transients[ $key ]['value'] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value, int $ttl ): bool {
				$this->transients[ $key ] = array(
					'value' => $value,
					'ttl'   => $ttl,
				);
				return true;
			}
		);
	}

	/**
	 * @dataProvider invalidPostalCodes
	 */
	public function test_returns_null_without_requests_for_invalid_postal_code( string $cep ): void {
		self::assertNull( $this->service->getState( $cep ) );
		self::assertSame( array(), $this->requests );
	}

	public function invalidPostalCodes(): array {
		return array(
			'empty'     => array( '' ),
			'too short' => array( '0100100' ),
			'too long'  => array( '010010001' ),
			'letters'   => array( 'abcdefgh' ),
		);
	}

	public function test_returns_state_from_melhor_envio_location_api(): void {
		$this->responses[ self::ME_URL ] = $this->jsonResponse( 200, array( 'uf' => 'SP' ) );

		self::assertSame( 'SP', $this->service->getState( '01001-000' ) );
		self::assertCount( 1, $this->requests );

		list( $url, $args ) = $this->requests[0];
		self::assertSame( self::ME_URL, $url );
		self::assertSame( 5, $args['timeout'] );
		self::assertSame(
			array( 'version-plugin-me' => defined( 'MELHORENVIO_VERSION' ) ? MELHORENVIO_VERSION : '' ),
			$args['headers']
		);
	}

	public function test_falls_back_to_viacep_when_melhor_envio_reports_error(): void {
		$this->responses[ self::ME_URL ]     = $this->jsonResponse(
			200,
			array(
				'message' => 'CEP não encontrado',
				'uf'      => 'XX',
			)
		);
		$this->responses[ self::VIACEP_URL ] = $this->jsonResponse( 200, array( 'uf' => 'SP' ) );

		self::assertSame( 'SP', $this->service->getState( '01001000' ) );
		self::assertSame( array( self::ME_URL, self::VIACEP_URL ), array_column( $this->requests, 0 ) );
	}

	public function test_falls_back_to_viacep_and_logs_warning_on_transport_error(): void {
		$this->responses[ self::ME_URL ]     = new WP_Error( 'http_request_failed', 'timeout' );
		$this->responses[ self::VIACEP_URL ] = $this->jsonResponse( 200, array( 'uf' => 'RJ' ) );

		$this->logger->expects( 'warning' )
			->with( 'Falha ao consultar ' . self::ME_URL . ': timeout', array( 'source' => 'melhor-envio-cotacao' ) );

		self::assertSame( 'RJ', $this->service->getState( '01001000' ) );
	}

	/**
	 * @dataProvider unusableMelhorEnvioResponses
	 *
	 * @param array<string, mixed> $response
	 */
	public function test_falls_back_to_viacep_when_melhor_envio_response_is_unusable( array $response ): void {
		$this->responses[ self::ME_URL ]     = $response;
		$this->responses[ self::VIACEP_URL ] = $this->jsonResponse( 200, array( 'uf' => 'MG' ) );

		self::assertSame( 'MG', $this->service->getState( '01001000' ) );
	}

	public function unusableMelhorEnvioResponses(): array {
		return array(
			'non 200 status' => array( $this->jsonResponse( 500, array( 'uf' => 'SP' ) ) ),
			'invalid json'   => array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '<html>',
				),
			),
			'missing uf'     => array( $this->jsonResponse( 200, array( 'city' => 'São Paulo' ) ) ),
			'empty uf'       => array( $this->jsonResponse( 200, array( 'uf' => '' ) ) ),
		);
	}

	public function test_returns_null_when_viacep_reports_error(): void {
		$this->responses[ self::ME_URL ]     = $this->jsonResponse( 404, array() );
		$this->responses[ self::VIACEP_URL ] = $this->jsonResponse( 200, array( 'erro' => true ) );

		self::assertNull( $this->service->getState( '01001000' ) );
	}

	public function test_returns_null_when_both_sources_fail(): void {
		$this->responses[ self::ME_URL ]     = new WP_Error( 'http_request_failed', 'down' );
		$this->responses[ self::VIACEP_URL ] = new WP_Error( 'http_request_failed', 'down' );

		$this->logger->expects( 'warning' )->twice();

		self::assertNull( $this->service->getState( '01001000' ) );
	}

	/*
	 * getAddress
	 */

	public function test_get_address_returns_melhor_envio_address_without_calling_viacep(): void {
		$this->responses[ self::ME_URL ] = $this->jsonResponse( 200, $this->melhorEnvioBody() );

		$address = $this->service->getAddress( '01001-000' );

		self::assertTrue( $address->isFound() );
		self::assertSame(
			array(
				'postcode'     => '01001000',
				'street'       => 'Praça da Sé',
				'neighborhood' => 'Sé',
				'city'         => 'São Paulo',
				'state'        => 'SP',
				'source'       => 'melhorenvio',
			),
			$address->toArray()
		);
		self::assertSame( array( self::ME_URL ), array_column( $this->requests, 0 ) );
		self::assertSame( 3, $this->requests[0][1]['timeout'] );
	}

	public function test_get_address_caches_found_address_for_thirty_days(): void {
		$this->responses[ self::ME_URL ] = $this->jsonResponse( 200, $this->melhorEnvioBody() );

		$this->service->getAddress( '01001000' );

		self::assertSame( 30 * DAY_IN_SECONDS, $this->transients['me_postcode_01001000']['ttl'] );
		self::assertSame( 'found', $this->transients['me_postcode_01001000']['value']['status'] );
		self::assertArrayNotHasKey( 'ibge', $this->transients['me_postcode_01001000']['value'] );
	}

	public function test_get_address_keeps_city_wide_postcode_without_fallback(): void {
		$this->responses[ self::ME_URL ] = $this->jsonResponse(
			200,
			array(
				'cep'        => '13560970',
				'logradouro' => null,
				'bairro'     => null,
				'cidade'     => 'São Carlos',
				'uf'         => 'SP',
			)
		);

		$address = $this->service->getAddress( '01001000' );

		self::assertTrue( $address->isFound() );
		self::assertSame( '', $address->toArray()['street'] );
		self::assertSame( '', $address->toArray()['neighborhood'] );
		self::assertSame( 'São Carlos', $address->toArray()['city'] );
		self::assertSame( array( self::ME_URL ), array_column( $this->requests, 0 ) );
	}

	/**
	 * @dataProvider melhorEnvioMisses
	 *
	 * @param mixed $response
	 */
	public function test_get_address_falls_back_to_viacep( $response ): void {
		$this->logger->allows( 'warning' );
		$this->responses[ self::ME_URL ]     = $response;
		$this->responses[ self::VIACEP_URL ] = $this->jsonResponse(
			200,
			array(
				'cep'        => '01001-000',
				'logradouro' => 'Praça da Sé',
				'bairro'     => 'Sé',
				'localidade' => 'São Paulo',
				'uf'         => 'SP',
				'ibge'       => '3550308',
			)
		);

		$address = $this->service->getAddress( '01001000' );

		self::assertSame(
			array(
				'postcode'     => '01001000',
				'street'       => 'Praça da Sé',
				'neighborhood' => 'Sé',
				'city'         => 'São Paulo',
				'state'        => 'SP',
				'source'       => 'viacep',
			),
			$address->toArray()
		);
		self::assertSame( array( self::ME_URL, self::VIACEP_URL ), array_column( $this->requests, 0 ) );
		self::assertSame( 3, $this->requests[1][1]['timeout'] );
	}

	public function melhorEnvioMisses(): array {
		return array(
			'not found'        => array( $this->jsonResponse( 404, array( 'code' => 'E-LOC-0001' ) ) ),
			'transport error'  => array( new WP_Error( 'http_request_failed', 'cURL error 28: timeout' ) ),
			'server error'     => array( $this->jsonResponse( 503, array() ) ),
			'body without uf'  => array( $this->jsonResponse( 200, array( 'cidade' => 'São Paulo' ) ) ),
			'invalid uf'       => array( $this->jsonResponse( 200, array( 'uf' => 'São Paulo' ) ) ),
			'invalid json'     => array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '<html>',
				),
			),
			'error message'    => array( $this->jsonResponse( 200, array( 'message' => 'CEP não encontrado' ) ) ),
		);
	}

	public function test_get_address_returns_not_found_and_caches_it_for_one_day_when_both_sources_miss(): void {
		$this->responses[ self::ME_URL ]     = $this->jsonResponse( 404, array( 'code' => 'E-LOC-0001' ) );
		$this->responses[ self::VIACEP_URL ] = $this->jsonResponse( 200, array( 'erro' => 'true' ) );

		$address = $this->service->getAddress( '01001000' );

		self::assertTrue( $address->isNotFound() );
		self::assertSame(
			array(
				'value' => array( 'status' => 'not_found' ),
				'ttl'   => DAY_IN_SECONDS,
			),
			$this->transients['me_postcode_01001000']
		);
	}

	public function test_get_address_is_unavailable_and_not_cached_when_both_sources_fail(): void {
		$this->responses[ self::ME_URL ]     = new WP_Error( 'http_request_failed', 'down' );
		$this->responses[ self::VIACEP_URL ] = $this->jsonResponse( 500, array() );

		$this->logger->expects( 'warning' )
			->with( 'Falha ao consultar ' . self::ME_URL . ': down', array( 'source' => 'melhor-envio-cotacao' ) );
		$this->logger->expects( 'warning' )
			->with( 'Resposta inesperada ao consultar ' . self::VIACEP_URL . ' (HTTP 500).', array( 'source' => 'melhor-envio-cotacao' ) );

		$address = $this->service->getAddress( '01001000' );

		self::assertTrue( $address->isUnavailable() );
		self::assertSame( array(), $this->transients );
	}

	public function test_get_address_is_unavailable_when_only_one_source_answers_not_found(): void {
		$this->responses[ self::ME_URL ]     = $this->jsonResponse( 404, array() );
		$this->responses[ self::VIACEP_URL ] = new WP_Error( 'http_request_failed', 'down' );
		$this->logger->allows( 'warning' );

		self::assertTrue( $this->service->getAddress( '01001000' )->isUnavailable() );
		self::assertSame( array(), $this->transients );
	}

	public function test_get_address_reads_found_address_from_cache_without_requests(): void {
		$this->responses[ self::ME_URL ] = $this->jsonResponse( 200, $this->melhorEnvioBody() );
		$first                           = $this->service->getAddress( '01001000' );
		$this->requests                  = array();

		$cached = $this->service->getAddress( '01001-000' );

		self::assertSame( $first->toArray(), $cached->toArray() );
		self::assertSame( array(), $this->requests );
	}

	public function test_get_address_reads_not_found_from_cache_without_requests(): void {
		$this->transients['me_postcode_01001000'] = array(
			'value' => array( 'status' => 'not_found' ),
			'ttl'   => DAY_IN_SECONDS,
		);

		self::assertTrue( $this->service->getAddress( '01001000' )->isNotFound() );
		self::assertSame( array(), $this->requests );
	}

	/**
	 * @dataProvider unusableCacheValues
	 *
	 * @param mixed $value
	 */
	public function test_get_address_ignores_unusable_cache_value( $value ): void {
		$this->transients['me_postcode_01001000'] = array(
			'value' => $value,
			'ttl'   => DAY_IN_SECONDS,
		);
		$this->responses[ self::ME_URL ]           = $this->jsonResponse( 200, $this->melhorEnvioBody() );

		self::assertTrue( $this->service->getAddress( '01001000' )->isFound() );
		self::assertCount( 1, $this->requests );
	}

	public function unusableCacheValues(): array {
		return array(
			'string'             => array( 'SP' ),
			'without status'     => array( array( 'state' => 'SP' ) ),
			'found without uf'   => array( array( 'status' => 'found', 'city' => 'São Paulo' ) ),
			'unavailable status' => array( array( 'status' => 'unavailable' ) ),
		);
	}

	/**
	 * @dataProvider invalidPostalCodes
	 */
	public function test_get_address_returns_not_found_without_requests_for_invalid_postal_code( string $cep ): void {
		self::assertTrue( $this->service->getAddress( $cep )->isNotFound() );
		self::assertSame( array(), $this->requests );
		self::assertSame( array(), $this->transients );
	}

	public function test_get_address_does_not_cache_when_ttl_filter_returns_zero(): void {
		Filters\expectApplied( 'melhor_envio_postcode_cache_ttl' )->once()->andReturn( 0 );
		$this->responses[ self::ME_URL ] = $this->jsonResponse( 200, $this->melhorEnvioBody() );

		self::assertTrue( $this->service->getAddress( '01001000' )->isFound() );
		self::assertSame( array(), $this->transients );
	}

	public function test_get_address_uses_filtered_ttls_and_timeout(): void {
		Filters\expectApplied( 'melhor_envio_postcode_not_found_cache_ttl' )->once()->with( DAY_IN_SECONDS )->andReturn( 120 );
		Filters\expectApplied( 'melhor_envio_postcode_lookup_timeout' )->twice()->with( 3 )->andReturn( 7 );
		$this->responses[ self::ME_URL ]     = $this->jsonResponse( 404, array() );
		$this->responses[ self::VIACEP_URL ] = $this->jsonResponse( 400, array() );

		self::assertTrue( $this->service->getAddress( '01001000' )->isNotFound() );
		self::assertSame( 120, $this->transients['me_postcode_01001000']['ttl'] );
		self::assertSame( array( 7, 7 ), array_column( array_column( $this->requests, 1 ), 'timeout' ) );
	}

	/**
	 * @dataProvider postalCodesToNormalize
	 */
	public function test_normalize_keeps_only_eight_digits( string $cep, ?string $expected ): void {
		self::assertSame( $expected, PostalCodeLocationClientService::normalize( $cep ) );
	}

	public function postalCodesToNormalize(): array {
		return array(
			'masked'      => array( '01001-000', '01001000' ),
			'with spaces' => array( ' 01001 000 ', '01001000' ),
			'digits'      => array( '01001000', '01001000' ),
			'too short'   => array( '0100', null ),
			'letters'     => array( 'abc', null ),
			'too long'    => array( '010010001', null ),
		);
	}

	public function test_get_state_does_not_use_address_cache(): void {
		$this->transients['me_postcode_01001000'] = array(
			'value' => array( 'status' => 'found', 'state' => 'RJ' ),
			'ttl'   => DAY_IN_SECONDS,
		);
		$this->responses[ self::ME_URL ]           = $this->jsonResponse( 200, array( 'uf' => 'SP' ) );

		self::assertSame( 'SP', $this->service->getState( '01001000' ) );
		self::assertSame( 5, $this->requests[0][1]['timeout'] );
	}

	/*
	 * QA INT-2857: formatos reais das fontes (conferidos ao vivo) e limites dos filtros.
	 */

	/**
	 * @dataProvider viaCepNotFoundResponses
	 */
	public function test_get_address_is_not_found_with_live_melhor_envio_404_body_and_viacep_miss( array $viaCepResponse ): void {
		// Corpo real do ME para CEP inexistente: o "message" fica aninhado em "content".
		$this->responses[ self::ME_URL ]     = $this->jsonResponse(
			404,
			array(
				'statusCode' => 404,
				'path'       => '/01001000',
				'content'    => array(
					'message'    => 'E-LOC-0001: Localização não encontrada',
					'error'      => 'Not Found',
					'statusCode' => 404,
				),
			)
		);
		$this->responses[ self::VIACEP_URL ] = $viaCepResponse;

		$address = $this->service->getAddress( '01001000' );

		self::assertTrue( $address->isNotFound() );
		self::assertSame( array( 'status' => 'not_found' ), $this->transients['me_postcode_01001000']['value'] );
		self::assertSame( DAY_IN_SECONDS, $this->transients['me_postcode_01001000']['ttl'] );
	}

	public function viaCepNotFoundResponses(): array {
		return array(
			'erro as string (formato atual)'   => array( $this->jsonResponse( 200, array( 'erro' => 'true' ) ) ),
			'erro as boolean (formato antigo)' => array( $this->jsonResponse( 200, array( 'erro' => true ) ) ),
			'HTTP 400 html'                    => array(
				array(
					'response' => array( 'code' => 400 ),
					'body'     => '<!DOCTYPE HTML><html><h1>Http 400</h1></html>',
				),
			),
		);
	}

	public function test_get_address_falls_back_to_viacep_when_melhor_envio_rate_limits(): void {
		$this->responses[ self::ME_URL ]     = $this->jsonResponse( 429, array( 'message' => 'Too Many Requests' ) );
		$this->responses[ self::VIACEP_URL ] = $this->jsonResponse( 200, array( 'logradouro' => 'Praça da Sé', 'bairro' => 'Sé', 'localidade' => 'São Paulo', 'uf' => 'SP' ) );
		$this->logger->expects( 'warning' )
			->once()
			->with( 'Resposta inesperada ao consultar ' . self::ME_URL . ' (HTTP 429).', array( 'source' => 'melhor-envio-cotacao' ) );

		$address = $this->service->getAddress( '01001000' );

		self::assertSame( 'viacep', $address->toArray()['source'] );
		self::assertSame( 'found', $this->transients['me_postcode_01001000']['value']['status'] );
		self::assertSame( 'viacep', $this->transients['me_postcode_01001000']['value']['source'] );
	}

	public function test_get_address_accepts_lower_case_uf_from_melhor_envio_without_fallback(): void {
		$this->responses[ self::ME_URL ] = $this->jsonResponse( 200, array( 'logradouro' => 'Praça da Sé', 'bairro' => 'Sé', 'cidade' => 'São Paulo', 'uf' => 'sp' ) );

		self::assertSame( 'SP', $this->service->getAddress( '01001000' )->toArray()['state'] );
		self::assertSame( array( self::ME_URL ), array_column( $this->requests, 0 ) );
	}

	/**
	 * @dataProvider maskedPostalCodes
	 */
	public function test_get_address_uses_one_cache_key_per_normalized_postal_code( string $cep ): void {
		$this->responses[ self::ME_URL ] = $this->jsonResponse( 200, $this->melhorEnvioBody() );

		$this->service->getAddress( $cep );
		$this->service->getAddress( '01001000' );

		self::assertSame( array( 'me_postcode_01001000' ), array_keys( $this->transients ) );
		self::assertSame( array( self::ME_URL ), array_column( $this->requests, 0 ) );
	}

	public function maskedPostalCodes(): array {
		return array(
			'hyphen'         => array( '01001-000' ),
			'dot and hyphen' => array( '01.001-000' ),
			'spaces'         => array( ' 01001 000 ' ),
		);
	}

	public function test_get_address_negative_caches_repeated_digit_postal_code(): void {
		$this->responses['https://location.melhorenvio.com/00000000'] = $this->jsonResponse( 404, array() );
		$this->responses['https://viacep.com.br/ws/00000000/json']    = $this->jsonResponse( 200, array( 'erro' => 'true' ) );

		self::assertTrue( $this->service->getAddress( '00000000' )->isNotFound() );
		self::assertTrue( $this->service->getAddress( '00000-000' )->isNotFound() );
		self::assertCount( 2, $this->requests, 'A segunda consulta vem do cache negativo.' );
	}

	/**
	 * @dataProvider nonPositiveTimeouts
	 *
	 * @param mixed $filtered
	 */
	public function test_get_address_never_uses_timeout_below_one_second( $filtered ): void {
		Filters\expectApplied( 'melhor_envio_postcode_lookup_timeout' )->andReturn( $filtered );
		$this->responses[ self::ME_URL ] = $this->jsonResponse( 200, $this->melhorEnvioBody() );

		$this->service->getAddress( '01001000' );

		self::assertSame( 1, $this->requests[0][1]['timeout'] );
	}

	public function nonPositiveTimeouts(): array {
		return array(
			'zero'     => array( 0 ),
			'negative' => array( -5 ),
			'string'   => array( 'abc' ),
		);
	}

	public function test_get_address_does_not_cache_when_ttl_filters_return_negative_values(): void {
		Filters\expectApplied( 'melhor_envio_postcode_cache_ttl' )->andReturn( -1 );
		Filters\expectApplied( 'melhor_envio_postcode_not_found_cache_ttl' )->andReturn( -1 );
		$this->responses[ self::ME_URL ]                               = $this->jsonResponse( 200, $this->melhorEnvioBody() );
		$this->responses['https://location.melhorenvio.com/99999999'] = $this->jsonResponse( 404, array() );
		$this->responses['https://viacep.com.br/ws/99999999/json']    = $this->jsonResponse( 200, array( 'erro' => 'true' ) );

		self::assertTrue( $this->service->getAddress( '01001000' )->isFound() );
		self::assertTrue( $this->service->getAddress( '99999999' )->isNotFound() );
		self::assertSame( array(), $this->transients );
	}

	public function test_get_address_does_not_send_client_data_to_the_sources(): void {
		$_SERVER['REMOTE_ADDR']          = '203.0.113.10';
		$this->responses[ self::ME_URL ] = $this->jsonResponse( 200, $this->melhorEnvioBody() );

		$this->service->getAddress( '01001000' );
		unset( $_SERVER['REMOTE_ADDR'] );

		self::assertSame( array( 'version-plugin-me' ), array_keys( $this->requests[0][1]['headers'] ) );
		self::assertStringNotContainsString( '203.0.113.10', (string) json_encode( $this->requests ) );
	}

	private function melhorEnvioBody(): array {
		return array(
			'cep'        => '01001000',
			'logradouro' => 'Praça da Sé',
			'tipo'       => 'Praça',
			'bairro'     => 'Sé',
			'cidade'     => 'São Paulo',
			'uf'         => 'SP',
			'ibge'       => '3550308',
		);
	}

	private function jsonResponse( int $status, array $body ): array {
		return array(
			'response' => array( 'code' => $status ),
			'body'     => (string) json_encode( $body ),
		);
	}
}
