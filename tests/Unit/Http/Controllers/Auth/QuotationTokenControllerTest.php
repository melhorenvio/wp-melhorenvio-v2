<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Http\Controllers\Auth;

use Brain\Monkey\Functions;
use MelhorEnvio\Http\Controllers\Auth\QuotationTokenController;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Tests\Concerns\BuildsJwt;
use MelhorEnvio\Tests\Concerns\InMemoryOptions;
use MelhorEnvio\Tests\TestCase;
use Mockery;
use WC_Shipping_Zone;
use WC_Shipping_Zones;
use WP_REST_Request;

require_once dirname( __DIR__, 4 ) . '/Stubs/Extra/PluginModeServiceTest.php';

final class QuotationTokenControllerTest extends TestCase {

	use BuildsJwt;
	use InMemoryOptions;

	private const TOKEN_OPTION  = 'melhor_envio_integrador_quotation_token';
	private const SECRET_OPTION = 'melhor_envio_integrador_secret';

	private QuotationTokenController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->controller = new QuotationTokenController( new SecretService(), new QuotationTokenStore() );
	}

	protected function tearDown(): void {
		$this->restoreWpdb();
		parent::tearDown();
	}

	public function test_register_hooks_route_registration_into_rest_api_init(): void {
		$this->controller->register();

		self::assertNotFalse( has_action( 'rest_api_init', array( $this->controller, 'registerRoute' ) ) );
	}

	public function test_register_route_exposes_post_endpoint_with_required_token_arg(): void {
		$args = $this->captureRouteArgs();

		self::assertSame( 'POST', $args['methods'] );
		self::assertSame( array( $this->controller, 'handleRequest' ), $args['callback'] );
		self::assertSame( array( $this->controller, 'checkSecretPermission' ), $args['permission_callback'] );
		self::assertSame(
			array(
				'quotation_token' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
			$args['args']
		);
	}

	public function test_permission_callback_accepts_matching_secret(): void {
		$args = $this->captureRouteArgs();
		Functions\expect( 'get_option' )->with( self::SECRET_OPTION )->andReturn( 'base64:abc' );

		self::assertTrue( call_user_func( $args['permission_callback'], $this->requestWithSecret( 'base64:abc' ) ) );
	}

	public function test_permission_callback_rejects_wrong_secret(): void {
		$args = $this->captureRouteArgs();
		Functions\when( 'get_option' )->justReturn( 'base64:abc' );

		self::assertFalse( call_user_func( $args['permission_callback'], $this->requestWithSecret( 'base64:xyz' ) ) );
	}

	public function test_permission_callback_rejects_when_no_secret_is_stored(): void {
		$args = $this->captureRouteArgs();
		Functions\when( 'get_option' )->justReturn( false );

		self::assertFalse( call_user_func( $args['permission_callback'], $this->requestWithSecret( 'base64:abc' ) ) );
	}

	public function test_handle_request_saves_token_with_expiry_from_jwt_and_clears_error_state(): void {
		$this->fakeOptionsAndTransients();
		$token         = self::jwt( array( 'exp' => 1801396800 ) );
		$this->options = array(
			QuotationTokenStore::TOKEN_OPTION                => 'old-token',
			QuotationTokenStore::ERROR_STATE_OPTION          => QuotationTokenStore::STATE_SECRET_REJECTED,
			QuotationTokenStore::REJECTED_SECRET_HASH_OPTION => 'hash',
			QuotationTokenStore::BLOCKED_UNTIL_OPTION        => time() + 300,
		);

		$response = $this->controller->handleRequest( $this->requestWithToken( $token ) );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( array( 'message' => 'Quotation token saved successfully.' ), $response->get_data() );
		self::assertSame(
			array(
				QuotationTokenStore::TOKEN_OPTION      => $token,
				QuotationTokenStore::EXPIRES_AT_OPTION => 1801396800,
			),
			$this->options
		);
	}

	public function test_handle_request_with_new_token_invalidates_cached_shipping_rates(): void {
		$this->fakeOptionsAndTransients();
		$this->options[ QuotationTokenStore::TOKEN_OPTION ] = 'old-token';
		\WC_Cache_Helper::$calls = array();

		$this->controller->handleRequest( $this->requestWithToken( 'new-token' ) );

		self::assertSame( array( array( 'shipping', true ) ), \WC_Cache_Helper::$calls );
	}

	public function test_handle_request_with_same_token_keeps_cached_shipping_rates(): void {
		$this->fakeOptionsAndTransients();
		$this->options[ QuotationTokenStore::TOKEN_OPTION ] = 'same-token';
		\WC_Cache_Helper::$calls = array();

		$this->controller->handleRequest( $this->requestWithToken( 'same-token' ) );

		self::assertSame( array(), \WC_Cache_Helper::$calls );
	}

	public function test_handle_request_deletes_expiry_of_token_without_exp(): void {
		$this->fakeOptionsAndTransients();
		$this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] = 1801396800;

		$this->controller->handleRequest( $this->requestWithToken( 'opaque-token' ) );

		self::assertSame( array( QuotationTokenStore::TOKEN_OPTION => 'opaque-token' ), $this->options );
	}

	public function test_handle_request_does_not_create_brazil_zone(): void {
		$this->fakeOptionsAndTransients();

		$this->controller->handleRequest( $this->requestWithToken( 'token-123' ) );

		self::assertSame( array(), WC_Shipping_Zone::$instances );
	}

	public function test_handle_request_does_not_touch_existing_brazil_zone(): void {
		$this->fakeOptionsAndTransients();
		WC_Shipping_Zone::$records[4] = array(
			'locations' => array( (object) array( 'type' => 'country', 'code' => 'BR' ) ),
			'methods'   => array( (object) array( 'id' => 'flat_rate', 'instance_id' => 1 ) ),
		);
		WC_Shipping_Zones::$zones     = array( array( 'id' => 4 ) );

		$this->controller->handleRequest( $this->requestWithToken( 'token-123' ) );

		self::assertSame( array(), WC_Shipping_Zone::$instances );
	}

	private function captureRouteArgs(): array {
		$captured = array();
		Functions\expect( 'register_rest_route' )
			->once()
			->with( 'wp-melhor-integrador/v1', '/quotation-token', Mockery::type( 'array' ) )
			->andReturnUsing(
				function ( $namespace, $route, $args ) use ( &$captured ) {
					$captured = $args;
					return true;
				}
			);

		$this->controller->registerRoute();

		return $captured;
	}

	private function requestWithSecret( string $secret ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/quotation-token' );
		$request->set_header( 'X-ME-Secret', $secret );

		return $request;
	}

	private function requestWithToken( string $token ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/quotation-token' );
		$request->set_param( 'quotation_token', $token );

		return $request;
	}
}
