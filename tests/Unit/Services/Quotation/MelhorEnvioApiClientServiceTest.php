<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Quotation;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Quotation\MelhorEnvioApiClientService;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Tests\Concerns\InMemoryOptions;
use MelhorEnvio\Tests\TestCase;
use Mockery;
use WP_Error;

final class MelhorEnvioApiClientServiceTest extends TestCase {

	use InMemoryOptions;

	private const TOKEN_OPTION   = 'melhor_envio_integrador_quotation_token';
	private const API_URL_OPTION = 'melhor_envio_integrador_me_api_url';
	private const LOG_CONTEXT    = array( 'source' => 'melhor-envio-cotacao' );
	private const QUOTATION_URL  = 'https://melhorenvio.com.br/api/v2/me/shipment/calculate';
	private const RENEWAL_URL    = 'https://woocommerceenvios.com/api/wordpress/v1/quotation-token';

	private MelhorEnvioApiClientService $service;

	/** @var \Mockery\MockInterface */
	private $logger;

	private array $requests = array();

	protected function setUp(): void {
		parent::setUp();

		$this->service = new MelhorEnvioApiClientService();
		$this->logger  = Mockery::mock( 'WC_Logger' );
		$this->logger->allows( 'debug' );

		$this->options = array( self::TOKEN_OPTION => 'token-123' );
		$this->fakeOptionsAndTransients();

		Functions\when( 'wc_get_logger' )->justReturn( $this->logger );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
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
		Functions\when( 'wp_remote_retrieve_header' )->alias(
			static function ( $response, $header ) {
				return $response['headers'][ $header ] ?? '';
			}
		);
	}

	public function test_returns_empty_and_warns_when_token_is_missing(): void {
		$this->options = array();

		$this->logger->expects( 'warning' )->with( Mockery::pattern( '/token/' ), self::LOG_CONTEXT );
		Functions\expect( 'wp_remote_post' )->never();

		self::assertSame( array(), $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
	}

	/**
	 * @dataProvider invalidPostalCodes
	 */
	public function test_returns_empty_and_warns_when_postal_code_is_invalid( string $from, string $to ): void {
		$this->logger->expects( 'warning' )->with( Mockery::pattern( '/CEP inválido/' ), self::LOG_CONTEXT );
		Functions\expect( 'wp_remote_post' )->never();

		self::assertSame( array(), $this->service->getQuotations( $from, $to, $this->items() ) );
	}

	public function invalidPostalCodes(): array {
		return array(
			'short origin'      => array( '0100100', '20040002' ),
			'long destination'  => array( '01001000', '200400021' ),
			'empty destination' => array( '01001000', '' ),
			'letters only'      => array( 'abcdefgh', '20040002' ),
		);
	}

	public function test_sends_quotation_request_to_configured_api(): void {
		$this->options[ self::API_URL_OPTION ] = 'https://sandbox.melhorenvio.com.br/';

		$captured = array();
		Functions\expect( 'wp_remote_post' )
			->once()
			->andReturnUsing(
				static function ( string $url, array $args ) use ( &$captured ): array {
					$captured = array( $url, $args );
					return array(
						'response' => array( 'code' => 200 ),
						'body'     => '[]',
					);
				}
			);

		$this->service->getQuotations( '01001-000', '20040-002', $this->items() );

		list( $url, $args ) = $captured;

		self::assertSame( 'https://sandbox.melhorenvio.com.br/api/v2/me/shipment/calculate', $url );
		self::assertSame(
			array(
				'Authorization'     => 'Bearer token-123',
				'Content-Type'      => 'application/json',
				'Accept'            => 'application/json',
				'version-plugin-me' => defined( 'MELHORENVIO_VERSION' ) ? MELHORENVIO_VERSION : '',
			),
			$args['headers']
		);
		self::assertSame( 15, $args['timeout'] );
		// Sem sslverify: vale o padrão do WordPress (verificação ligada).
		self::assertArrayNotHasKey( 'sslverify', $args );
		self::assertSame(
			array(
				'from'                => array( 'postal_code' => '01001000' ),
				'to'                  => array( 'postal_code' => '20040002' ),
				'products'            => $this->items(),
				'custom_presentation' => true,
			),
			json_decode( $args['body'], true )
		);
	}

	public function test_uses_production_api_url_by_default(): void {
		Functions\expect( 'wp_remote_post' )
			->once()
			->with( 'https://melhorenvio.com.br/api/v2/me/shipment/calculate', Mockery::type( 'array' ) )
			->andReturn(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '[]',
				)
			);

		self::assertSame( array(), $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
	}

	public function test_returns_only_services_with_price_and_without_error(): void {
		$body = array(
			array(
				'id'    => 1,
				'name'  => 'PAC',
				'price' => '20.50',
			),
			array(
				'id'    => 2,
				'name'  => 'SEDEX',
				'error' => 'Transportadora não atende este trecho.',
			),
			array(
				'id'   => 3,
				'name' => 'Sem preço',
			),
			'not-an-array',
			array(
				'id'    => 4,
				'name'  => 'Jadlog',
				'price' => '31.00',
				'error' => '',
			),
		);

		$this->givenResponse( 200, (string) json_encode( $body ) );

		$quotations = $this->service->getQuotations( '01001000', '20040002', $this->items() );

		self::assertSame( array( $body[0], $body[4] ), array_values( $quotations ) );
	}

	public function test_returns_single_service_when_api_responds_with_object(): void {
		$service = array(
			'id'            => 1,
			'name'          => 'PAC',
			'price'         => '20.50',
			'delivery_time' => 5,
			'company'       => array(
				'id'   => 1,
				'name' => 'Correios',
			),
		);

		$this->givenResponse( 200, (string) json_encode( $service ) );

		self::assertSame( array( $service ), array_values( $this->service->getQuotations( '01001000', '20040002', $this->items() ) ) );
	}

	public function test_returns_empty_when_api_responds_with_single_object_with_error(): void {
		$service = array(
			'id'    => 2,
			'name'  => 'SEDEX',
			'error' => 'Transportadora não atende este trecho.',
		);

		$this->givenResponse( 200, (string) json_encode( $service ) );

		self::assertSame( array(), $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
	}

	public function test_returns_empty_when_api_responds_with_empty_list(): void {
		$this->givenResponse( 200, '[]' );

		self::assertSame( array(), $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
	}

	public function test_returns_empty_and_logs_error_on_transport_failure(): void {
		Functions\when( 'wp_remote_post' )->justReturn( new WP_Error( 'http_request_failed', 'cURL error 28' ) );

		$this->logger->expects( 'error' )->with( Mockery::pattern( '/cURL error 28/' ), self::LOG_CONTEXT );

		self::assertSame( array(), $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
	}

	/**
	 * @dataProvider nonSuccessStatusCodes
	 */
	public function test_returns_empty_and_logs_error_on_non_200_status( int $status ): void {
		$this->givenResponse( $status, '{"message":"Unauthenticated."}' );

		$this->logger->expects( 'error' )->with( Mockery::pattern( "/HTTP {$status}.*Unauthenticated/" ), self::LOG_CONTEXT );

		self::assertSame( array(), $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
	}

	public function nonSuccessStatusCodes(): array {
		return array(
			'created'       => array( 201 ),
			'unauthorized'  => array( 401 ),
			'unprocessable' => array( 422 ),
			'server error'  => array( 500 ),
		);
	}

	/**
	 * @dataProvider invalidJsonBodies
	 */
	public function test_returns_empty_and_logs_error_on_invalid_json( string $body ): void {
		$this->givenResponse( 200, $body );

		$this->logger->expects( 'error' )->with( 'Cotação retornou JSON inválido.', self::LOG_CONTEXT );

		self::assertSame( array(), $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
	}

	public function invalidJsonBodies(): array {
		return array(
			'malformed' => array( '{"price":' ),
			'html'      => array( '<html>Bad gateway</html>' ),
			'scalar'    => array( '"ok"' ),
			'empty'     => array( '' ),
		);
	}

	public function test_renews_rejected_token_and_retries_quotation_once(): void {
		$this->givenIntegradorConnected();
		$service = array(
			'id'    => 1,
			'name'  => 'PAC',
			'price' => '20.50',
		);
		$this->givenResponses(
			$this->quotationResponse( 401, '{"message":"Unauthenticated."}' ),
			$this->renewalResponse( 200, array( 'data' => array( 'quotation_token' => 'token-456', 'expires_at' => null ) ) ),
			$this->quotationResponse( 200, (string) json_encode( array( $service ) ) )
		);

		$quotations = $this->service->getQuotations( '01001000', '20040002', $this->items() );

		self::assertSame( array( $service ), array_values( $quotations ) );
		self::assertSame( array( self::QUOTATION_URL, self::RENEWAL_URL, self::QUOTATION_URL ), array_column( $this->requests, 'url' ) );
		self::assertSame( 'Bearer token-123', $this->requests[0]['args']['headers']['Authorization'] );
		self::assertSame( 5, $this->requests[1]['args']['timeout'] );
		self::assertSame( 'Bearer token-456', $this->requests[2]['args']['headers']['Authorization'] );
		self::assertSame( $this->requests[0]['args']['body'], $this->requests[2]['args']['body'] );
		self::assertSame( 'token-456', $this->options[ self::TOKEN_OPTION ] );
	}

	public function test_returns_empty_without_second_renewal_when_renewed_token_is_also_rejected(): void {
		$this->givenIntegradorConnected();
		$this->givenResponses(
			$this->quotationResponse( 401, '{"message":"Unauthenticated."}' ),
			$this->renewalResponse( 200, array( 'data' => array( 'quotation_token' => 'token-456', 'expires_at' => null ) ) ),
			$this->quotationResponse( 401, '{"message":"Unauthenticated."}' )
		);

		self::assertSame( array(), $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
		self::assertSame( array( self::QUOTATION_URL, self::RENEWAL_URL, self::QUOTATION_URL ), array_column( $this->requests, 'url' ) );
	}

	/**
	 * @dataProvider failedRenewals
	 */
	public function test_returns_empty_without_retry_when_renewal_fails( $renewal ): void {
		$this->givenIntegradorConnected();
		$this->givenResponses( $this->quotationResponse( 401, '{"message":"Unauthenticated."}' ), $renewal );

		self::assertSame( array(), $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
		self::assertSame( array( self::QUOTATION_URL, self::RENEWAL_URL ), array_column( $this->requests, 'url' ) );
	}

	public function failedRenewals(): array {
		return array(
			'integrador unavailable'    => array( $this->renewalResponse( 503, array( 'error' => array( 'message' => 'E-TWQ-0090' ) ) ) ),
			'secret rejected'           => array( $this->renewalResponse( 401, array( 'error' => array( 'message' => 'E-TWQ-0087' ) ) ) ),
			'same token as rejected'    => array( $this->renewalResponse( 200, array( 'data' => array( 'quotation_token' => 'token-123', 'expires_at' => null ) ) ) ),
			'transport error'           => array( new WP_Error( 'http_request_failed', 'cURL error 28' ) ),
		);
	}

	public function test_returns_empty_without_calling_integrador_while_another_renewal_runs(): void {
		$this->givenIntegradorConnected();
		$this->transients[ QuotationTokenStore::LOCK_TRANSIENT ] = 1;
		$this->givenResponses( $this->quotationResponse( 401, '{"message":"Unauthenticated."}' ) );

		self::assertSame( array(), $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
		self::assertSame( array( self::QUOTATION_URL ), array_column( $this->requests, 'url' ) );
	}

	public function test_retries_with_token_saved_by_another_request_while_renewal_is_blocked(): void {
		$this->givenIntegradorConnected();
		$this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] = time() + 300;
		$this->writtenByAnotherRequest[ self::TOKEN_OPTION ]        = 'token-789';
		$this->givenResponses(
			$this->quotationResponse( 401, '{"message":"Unauthenticated."}' ),
			$this->quotationResponse( 200, '[{"id":1,"name":"PAC","price":"20.50"}]' )
		);

		self::assertCount( 1, $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
		self::assertSame( array( self::QUOTATION_URL, self::QUOTATION_URL ), array_column( $this->requests, 'url' ) );
		self::assertSame( 'Bearer token-789', $this->requests[1]['args']['headers']['Authorization'] );
	}

	public function test_does_not_renew_on_other_errors(): void {
		$this->givenIntegradorConnected();
		$this->givenResponses( $this->quotationResponse( 500, '{"message":"Server Error"}' ) );

		self::assertSame( array(), $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
		self::assertSame( array( self::QUOTATION_URL ), array_column( $this->requests, 'url' ) );
	}

	public function test_does_not_renew_in_legacy_mode(): void {
		$this->givenIntegradorConnected();
		$this->options['melhor_envio_ui_mode'] = 'legacy';
		$this->givenResponses( $this->quotationResponse( 401, '{"message":"Unauthenticated."}' ) );

		self::assertSame( array(), $this->service->getQuotations( '01001000', '20040002', $this->items() ) );
		self::assertSame( array( self::QUOTATION_URL ), array_column( $this->requests, 'url' ) );
	}

	private function givenIntegradorConnected(): void {
		$this->options['melhor_envio_ui_mode']           = 'integrador';
		$this->options['melhor_envio_integrador_secret'] = 'base64:c2VjcmV0';
		$this->logger->allows( 'error' );
		$this->logger->allows( 'log' );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
	}

	private function givenResponses( ...$responses ): void {
		Functions\when( 'wp_remote_post' )->alias(
			function ( string $url, array $args ) use ( &$responses ) {
				$this->requests[] = array(
					'url'  => $url,
					'args' => $args,
				);

				return array_shift( $responses );
			}
		);
	}

	private function quotationResponse( int $status, string $body ): array {
		return array(
			'response' => array( 'code' => $status ),
			'body'     => $body,
		);
	}

	private function renewalResponse( int $status, array $body ): array {
		return array(
			'response' => array( 'code' => $status ),
			'headers'  => array(),
			'body'     => (string) json_encode( $body ),
		);
	}

	private function givenResponse( int $status, string $body ): void {
		Functions\when( 'wp_remote_post' )->justReturn(
			array(
				'response' => array( 'code' => $status ),
				'body'     => $body,
			)
		);
	}

	private function items(): array {
		return array(
			array(
				'id'              => 10,
				'weight'          => 0.5,
				'width'           => 11.5,
				'height'          => 2.5,
				'length'          => 16.5,
				'quantity'        => 1,
				'insurance_value' => 49.9,
			),
		);
	}
}
