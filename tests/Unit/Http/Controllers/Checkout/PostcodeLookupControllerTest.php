<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Http\Controllers\Checkout;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use MelhorEnvio\Http\Controllers\Checkout\PostcodeLookupController;
use MelhorEnvio\Services\Quotation\PostalCodeLocationClientService;
use MelhorEnvio\Services\Settings\IntegradorSettingsService;
use MelhorEnvio\Tests\TestCase;
use Mockery;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class PostcodeLookupControllerTest extends TestCase {

	private const ME_URL      = 'https://location.melhorenvio.com/01001000';
	private const VIACEP_URL  = 'https://viacep.com.br/ws/01001000/json';
	private const VALID_NONCE = 'valid-nonce';
	private const CLIENT_IP   = '203.0.113.10';

	private PostcodeLookupController $controller;

	/** @var array<string, mixed> */
	private array $options = array();

	/** @var array<string, mixed> Response per requested URL. */
	private array $responses = array();

	/** @var string[] */
	private array $requests = array();

	/** @var array<string, array{value: mixed, ttl: int}> */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();

		$_SERVER['REMOTE_ADDR'] = self::CLIENT_IP;

		Functions\stubTranslationFunctions();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wc_get_logger' )->justReturn( Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing() );
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				return array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default;
			}
		);
		Functions\when( 'wp_verify_nonce' )->alias(
			static function ( $nonce, $action ) {
				return $nonce === self::VALID_NONCE && $action === 'me_postcode_lookup' ? 1 : false;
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
		Functions\when( 'wp_remote_get' )->alias(
			function ( string $url ) {
				$this->requests[] = $url;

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

		$this->controller = new PostcodeLookupController( new IntegradorSettingsService(), new PostalCodeLocationClientService() );
	}

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tearDown();
	}

	/*
	 * Registro da rota
	 */

	public function test_register_hooks_route_registration_into_rest_api_init(): void {
		$this->controller->register();

		self::assertNotFalse( has_action( 'rest_api_init', array( $this->controller, 'registerRoute' ) ) );
	}

	/**
	 * @dataProvider enabledSettings
	 *
	 * @param array<string, mixed> $options
	 */
	public function test_register_route_exposes_public_get_route_when_autofill_is_enabled( array $options ): void {
		$this->options = $options;
		$captured      = array();

		Functions\expect( 'register_rest_route' )
			->once()
			->with( 'wp-melhor-integrador/v1', '/postcode/(?P<cep>[^/]+)', Mockery::type( 'array' ) )
			->andReturnUsing(
				static function ( $namespace, $route, $args ) use ( &$captured ) {
					$captured = $args;
					return true;
				}
			);

		$this->controller->registerRoute();

		self::assertNotFalse( has_filter( 'rest_post_dispatch', array( $this->controller, 'preventCaching' ) ) );
		self::assertSame( 'GET', $captured['methods'] );
		self::assertSame( array( $this->controller, 'handleRequest' ), $captured['callback'] );
		self::assertSame( array( $this->controller, 'checkPermission' ), $captured['permission_callback'] );
	}

	public function enabledSettings(): array {
		return array(
			'never saved'      => array( array() ),
			'key missing'      => array( array( 'melhor_envio_integrador_settings' => array( 'checkout' => array( 'document_type' => 'both' ) ) ) ),
			'explicitly true'  => array( array( 'melhor_envio_integrador_settings' => array( 'checkout' => array( 'postcode_autofill' => true ) ) ) ),
		);
	}

	public function test_register_route_skips_route_when_autofill_is_disabled(): void {
		$this->options['melhor_envio_integrador_settings'] = array( 'checkout' => array( 'postcode_autofill' => false ) );
		Functions\expect( 'register_rest_route' )->never();

		$this->controller->registerRoute();

		$this->assertMockExpectationsMet();
		self::assertFalse( has_filter( 'rest_post_dispatch', array( $this->controller, 'preventCaching' ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider brazilianPluginConstants
	 */
	public function test_register_route_skips_route_when_brazilian_checkout_plugin_is_active( string $constant ): void {
		define( $constant, '/plugins/' . $constant . '.php' );
		Functions\expect( 'register_rest_route' )->never();

		$this->controller->registerRoute();

		$this->assertMockExpectationsMet();
	}

	public function brazilianPluginConstants(): array {
		return array(
			'Link Nacional'    => array( 'WC_BETTER_SHIPPING_CALCULATOR_FOR_BRAZIL_FILE' ),
			'Brazilian Market' => array( 'CSBMW_PLUGIN_FILE' ),
		);
	}

	/**
	 * @dataProvider responsesOfTheRoute
	 */
	public function test_prevent_caching_marks_every_response_of_the_route_as_no_store( int $status ): void {
		$response = new WP_REST_Response( array(), $status );

		$result = $this->controller->preventCaching( $response, null, new WP_REST_Request( 'GET', '/wp-melhor-integrador/v1/postcode/01001000' ) );

		self::assertSame( $response, $result );
		self::assertSame( 'no-store', $result->get_headers()['Cache-Control'] );
	}

	public function responsesOfTheRoute(): array {
		return array(
			'found'        => array( 200 ),
			'invalid'      => array( 400 ),
			'forbidden'    => array( 403 ),
			'not found'    => array( 404 ),
			'rate limited' => array( 429 ),
			'unavailable'  => array( 503 ),
		);
	}

	/**
	 * @dataProvider otherRoutes
	 */
	public function test_prevent_caching_leaves_other_routes_untouched( string $route ): void {
		$response = new WP_REST_Response( array(), 200 );

		$this->controller->preventCaching( $response, null, new WP_REST_Request( 'GET', $route ) );

		self::assertArrayNotHasKey( 'Cache-Control', $response->get_headers() );
	}

	public function otherRoutes(): array {
		return array(
			'plugin settings' => array( '/wp-melhor-integrador/v1/settings' ),
			'store api'       => array( '/wc/store/v1/cart' ),
			'other namespace' => array( '/outro/v1/postcode/01001000' ),
		);
	}

	public function test_base_url_points_to_route_without_postcode(): void {
		Functions\expect( 'rest_url' )
			->once()
			->with( 'wp-melhor-integrador/v1/postcode/' )
			->andReturn( 'https://loja.test/wp-json/wp-melhor-integrador/v1/postcode/' );

		self::assertSame( 'https://loja.test/wp-json/wp-melhor-integrador/v1/postcode/', PostcodeLookupController::baseUrl() );
	}

	/*
	 * Permissão: nonce e rate limit
	 */

	/**
	 * @dataProvider invalidNonces
	 */
	public function test_permission_is_denied_with_403_without_valid_nonce( ?string $nonce ): void {
		$result = $this->controller->checkPermission( $this->request( '01001000', $nonce ) );

		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 'rest_forbidden', $result->get_error_code() );
		self::assertSame( array( 'status' => 403 ), $result->get_error_data() );
		self::assertSame( array(), $this->transients );
		self::assertSame( array(), $this->requests );
	}

	public function invalidNonces(): array {
		return array(
			'missing' => array( null ),
			'empty'   => array( '' ),
			'invalid' => array( 'expired-nonce' ),
		);
	}

	public function test_permission_is_granted_with_valid_nonce(): void {
		self::assertTrue( $this->controller->checkPermission( $this->request( '01001000' ) ) );
	}

	public function test_permission_is_denied_with_429_after_limit_in_window(): void {
		for ( $i = 0; $i < 30; $i++ ) {
			self::assertTrue( $this->controller->checkPermission( $this->request( '01001000' ) ) );
		}

		$result = $this->controller->checkPermission( $this->request( '01001000' ) );

		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 'melhor_envio_postcode_rate_limited', $result->get_error_code() );
		self::assertSame( array( 'status' => 429 ), $result->get_error_data() );
		self::assertSame( array(), $this->requests );
	}

	public function test_rate_limit_is_kept_per_ip_hash_for_ten_minutes(): void {
		$this->controller->checkPermission( $this->request( '01001000' ) );

		$key = 'me_postcode_rl_' . hash( 'sha256', self::CLIENT_IP );

		self::assertSame( array( $key ), array_keys( $this->transients ) );
		self::assertSame( 1, $this->transients[ $key ]['value']['count'] );
		self::assertSame( 600, $this->transients[ $key ]['ttl'] );
		self::assertStringNotContainsString( self::CLIENT_IP, (string) json_encode( $this->transients ) );
	}

	public function test_rate_limit_counts_ipv6_clients_by_64_prefix(): void {
		$_SERVER['REMOTE_ADDR'] = '2001:db8:abcd:12::1';
		$this->controller->checkPermission( $this->request( '01001000' ) );

		$_SERVER['REMOTE_ADDR'] = '2001:0db8:abcd:0012:ffff:ffff:ffff:fffe';
		$this->controller->checkPermission( $this->request( '01001000' ) );

		$key = 'me_postcode_rl_' . hash( 'sha256', '20010db8abcd0012/64' );
		self::assertSame( array( $key ), array_keys( $this->transients ) );
		self::assertSame( 2, $this->transients[ $key ]['value']['count'] );
	}

	public function test_rate_limit_keeps_other_ipv6_prefixes_apart(): void {
		$_SERVER['REMOTE_ADDR'] = '2001:db8:abcd:12::1';
		$this->controller->checkPermission( $this->request( '01001000' ) );

		$_SERVER['REMOTE_ADDR'] = '2001:db8:abcd:13::1';
		$this->controller->checkPermission( $this->request( '01001000' ) );

		self::assertCount( 2, $this->transients );
	}

	public function test_rate_limit_counts_ipv4_mapped_addresses_by_full_address(): void {
		$_SERVER['REMOTE_ADDR'] = '::ffff:203.0.113.10';
		$this->controller->checkPermission( $this->request( '01001000' ) );

		$_SERVER['REMOTE_ADDR'] = '::ffff:203.0.113.11';
		$this->controller->checkPermission( $this->request( '01001000' ) );

		self::assertSame(
			array( 'me_postcode_rl_' . hash( 'sha256', '::ffff:203.0.113.10' ), 'me_postcode_rl_' . hash( 'sha256', '::ffff:203.0.113.11' ) ),
			array_keys( $this->transients )
		);
	}

	public function test_rate_limit_ignores_forwarded_for_header(): void {
		$this->givenRateLimitReached();
		$request = $this->request( '01001000' );
		$request->set_header( 'X-Forwarded-For', '198.51.100.7' );
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';

		$result = $this->controller->checkPermission( $request );

		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 'melhor_envio_postcode_rate_limited', $result->get_error_code() );
	}

	public function test_rate_limit_window_restarts_after_expiration(): void {
		$key                      = 'me_postcode_rl_' . hash( 'sha256', self::CLIENT_IP );
		$this->transients[ $key ] = array(
			'value' => array(
				'count' => 30,
				'reset' => time() - 1,
			),
			'ttl'   => 1,
		);

		self::assertTrue( $this->controller->checkPermission( $this->request( '01001000' ) ) );
		self::assertSame( 1, $this->transients[ $key ]['value']['count'] );
	}

	public function test_rate_limit_uses_filtered_limit_and_window(): void {
		Filters\expectApplied( 'melhor_envio_postcode_rate_limit' )->with( 30 )->andReturn( 1 );
		Filters\expectApplied( 'melhor_envio_postcode_rate_limit_window' )->with( 600 )->andReturn( 60 );

		self::assertTrue( $this->controller->checkPermission( $this->request( '01001000' ) ) );
		self::assertInstanceOf( WP_Error::class, $this->controller->checkPermission( $this->request( '01001000' ) ) );
		self::assertSame( 60, $this->transients[ 'me_postcode_rl_' . hash( 'sha256', self::CLIENT_IP ) ]['ttl'] );
	}

	public function test_rate_limit_is_disabled_when_filtered_limit_is_zero(): void {
		Filters\expectApplied( 'melhor_envio_postcode_rate_limit' )->andReturn( 0 );
		$this->givenRateLimitReached();
		$before = $this->transients;

		self::assertTrue( $this->controller->checkPermission( $this->request( '01001000' ) ) );
		self::assertSame( $before, $this->transients );
	}

	/*
	 * Consulta
	 */

	public function test_handle_request_returns_melhor_envio_address(): void {
		$this->responses[ self::ME_URL ] = $this->jsonResponse(
			200,
			array(
				'cep'        => '01001000',
				'logradouro' => 'Praça da Sé',
				'tipo'       => 'Praça',
				'bairro'     => 'Sé',
				'cidade'     => 'São Paulo',
				'uf'         => 'SP',
				'ibge'       => '3550308',
			)
		);

		$response = $this->controller->handleRequest( $this->request( '01001-000' ) );

		self::assertInstanceOf( WP_REST_Response::class, $response );
		self::assertSame( 200, $response->get_status() );
		self::assertSame(
			array(
				'postcode'     => '01001000',
				'street'       => 'Praça da Sé',
				'neighborhood' => 'Sé',
				'city'         => 'São Paulo',
				'state'        => 'SP',
				'source'       => 'melhorenvio',
			),
			$response->get_data()
		);
		self::assertSame( array( self::ME_URL ), $this->requests );
	}

	public function test_handle_request_returns_viacep_address_when_melhor_envio_misses(): void {
		$this->responses[ self::ME_URL ]     = $this->jsonResponse( 404, array( 'code' => 'E-LOC-0001' ) );
		$this->responses[ self::VIACEP_URL ] = $this->jsonResponse(
			200,
			array(
				'logradouro' => 'Praça da Sé',
				'bairro'     => 'Sé',
				'localidade' => 'São Paulo',
				'uf'         => 'SP',
				'ibge'       => '3550308',
			)
		);

		$response = $this->controller->handleRequest( $this->request( '01001000' ) );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'São Paulo', $response->get_data()['city'] );
		self::assertSame( 'viacep', $response->get_data()['source'] );
		self::assertArrayNotHasKey( 'ibge', $response->get_data() );
	}

	public function test_handle_request_returns_city_wide_postcode_with_empty_street_and_neighborhood(): void {
		$this->responses[ self::ME_URL ] = $this->jsonResponse(
			200,
			array(
				'logradouro' => null,
				'bairro'     => null,
				'cidade'     => 'São Carlos',
				'uf'         => 'SP',
			)
		);

		$response = $this->controller->handleRequest( $this->request( '01001000' ) );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( '', $response->get_data()['street'] );
		self::assertSame( '', $response->get_data()['neighborhood'] );
		self::assertSame( array( self::ME_URL ), $this->requests );
	}

	/**
	 * @dataProvider invalidPostalCodes
	 */
	public function test_handle_request_returns_400_without_external_requests( string $cep ): void {
		$result = $this->controller->handleRequest( $this->request( $cep ) );

		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 'melhor_envio_postcode_invalid', $result->get_error_code() );
		self::assertSame( array( 'status' => 400 ), $result->get_error_data() );
		self::assertSame( array(), $this->requests );
	}

	public function invalidPostalCodes(): array {
		return array(
			'too short' => array( '0100' ),
			'letters'   => array( 'abc' ),
			'too long'  => array( '010010001' ),
		);
	}

	public function test_handle_request_returns_404_and_answers_from_cache_afterwards(): void {
		$this->responses[ self::ME_URL ]     = $this->jsonResponse( 404, array() );
		$this->responses[ self::VIACEP_URL ] = $this->jsonResponse( 200, array( 'erro' => 'true' ) );

		$first          = $this->controller->handleRequest( $this->request( '01001000' ) );
		$this->requests = array();
		$second         = $this->controller->handleRequest( $this->request( '01001-000' ) );

		foreach ( array( $first, $second ) as $result ) {
			self::assertInstanceOf( WP_Error::class, $result );
			self::assertSame( 'melhor_envio_postcode_not_found', $result->get_error_code() );
			self::assertSame( array( 'status' => 404 ), $result->get_error_data() );
		}
		self::assertSame( array(), $this->requests );
	}

	public function test_handle_request_answers_found_address_from_cache(): void {
		$this->responses[ self::ME_URL ] = $this->jsonResponse( 200, array( 'cidade' => 'São Paulo', 'uf' => 'SP' ) );
		$this->controller->handleRequest( $this->request( '01001000' ) );
		$this->requests = array();

		$response = $this->controller->handleRequest( $this->request( '01001-000' ) );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'SP', $response->get_data()['state'] );
		self::assertSame( array(), $this->requests );
	}

	public function test_handle_request_returns_503_without_caching_when_sources_are_down(): void {
		$this->responses[ self::ME_URL ]     = new WP_Error( 'http_request_failed', 'timeout' );
		$this->responses[ self::VIACEP_URL ] = new WP_Error( 'http_request_failed', 'timeout' );

		$result = $this->controller->handleRequest( $this->request( '01001000' ) );

		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 'melhor_envio_postcode_unavailable', $result->get_error_code() );
		self::assertSame( array( 'status' => 503 ), $result->get_error_data() );
		self::assertSame( array(), $this->transients );
	}

	/*
	 * QA INT-2857
	 */

	public function test_handle_request_from_cache_exposes_only_the_contract_fields(): void {
		$this->responses[ self::ME_URL ] = $this->jsonResponse(
			200,
			array( 'cep' => '01001000', 'logradouro' => 'Praça da Sé', 'tipo' => 'Praça', 'bairro' => 'Sé', 'cidade' => 'São Paulo', 'uf' => 'SP', 'ibge' => '3550308' )
		);

		$fresh          = $this->controller->handleRequest( $this->request( '01001000' ) );
		$this->requests = array();
		$cached         = $this->controller->handleRequest( $this->request( '01001000' ) );

		self::assertSame( array(), $this->requests );
		self::assertSame( $fresh->get_data(), $cached->get_data() );
		self::assertSame( array( 'postcode', 'street', 'neighborhood', 'city', 'state', 'source' ), array_keys( $cached->get_data() ) );
		self::assertArrayNotHasKey( 'status', $cached->get_data(), 'O status interno do cache não pode vazar na resposta.' );
	}

	/**
	 * @dataProvider maskedPostalCodes
	 */
	public function test_handle_request_normalizes_masked_postal_code_before_looking_it_up( string $cep ): void {
		$this->responses[ self::ME_URL ] = $this->jsonResponse( 200, array( 'cidade' => 'São Paulo', 'uf' => 'SP' ) );

		$response = $this->controller->handleRequest( $this->request( $cep ) );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( '01001000', $response->get_data()['postcode'] );
		self::assertSame( array( self::ME_URL ), $this->requests );
	}

	public function maskedPostalCodes(): array {
		return array(
			'hyphen'       => array( '01001-000' ),
			'url spaces'   => array( '01001 000' ),
			'dots'         => array( '01.001-000' ),
		);
	}

	/**
	 * @dataProvider limitsAroundEightDigits
	 */
	public function test_handle_request_rejects_anything_but_eight_digits_without_requests( string $cep ): void {
		$result = $this->controller->handleRequest( $this->request( $cep ) );

		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 400, $result->get_error_data()['status'] );
		self::assertSame( array(), $this->requests );
		self::assertSame( array(), $this->transients );
	}

	public function limitsAroundEightDigits(): array {
		return array(
			'seven digits'       => array( '0100100' ),
			'nine digits masked' => array( '01001-0001' ),
			'empty'              => array( '' ),
			'only mask'          => array( '-----' ),
			'unicode digits'     => array( '٠١٠٠١٠٠٠' ),
		);
	}

	public function test_rate_limit_counts_requests_answered_from_cache(): void {
		Filters\expectApplied( 'melhor_envio_postcode_rate_limit' )->andReturn( 2 );

		self::assertTrue( $this->controller->checkPermission( $this->request( '01001000' ) ) );
		self::assertTrue( $this->controller->checkPermission( $this->request( '01001000' ) ) );
		$third = $this->controller->checkPermission( $this->request( '01001000' ) );

		self::assertInstanceOf( WP_Error::class, $third );
		self::assertSame( 429, $third->get_error_data()['status'] );
	}

	public function test_rate_limit_without_remote_addr_does_not_break_permission(): void {
		unset( $_SERVER['REMOTE_ADDR'] );

		self::assertTrue( $this->controller->checkPermission( $this->request( '01001000' ) ) );
		self::assertSame( array( 'me_postcode_rl_' . hash( 'sha256', '' ) ), array_keys( $this->transients ) );
	}

	private function givenRateLimitReached(): void {
		$this->transients[ 'me_postcode_rl_' . hash( 'sha256', self::CLIENT_IP ) ] = array(
			'value' => array(
				'count' => 30,
				'reset' => time() + 300,
			),
			'ttl'   => 300,
		);
	}

	private function request( string $cep, ?string $nonce = self::VALID_NONCE ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', '/wp-melhor-integrador/v1/postcode/' . $cep );
		$request->set_param( 'cep', $cep );

		if ( $nonce !== null ) {
			$request->set_header( 'X-ME-Postcode-Nonce', $nonce );
		}

		return $request;
	}

	private function jsonResponse( int $status, array $body ): array {
		return array(
			'response' => array( 'code' => $status ),
			'body'     => (string) json_encode( $body ),
		);
	}
}
