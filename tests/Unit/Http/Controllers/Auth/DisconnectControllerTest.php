<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Http\Controllers\Auth;

use Brain\Monkey\Functions;
use MelhorEnvio\Http\Controllers\Auth\DisconnectController;
use MelhorEnvio\Services\Auth\ApiKeyService;
use MelhorEnvio\Services\Auth\DisconnectService;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalScheduler;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalService;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Services\Shipping\ShippingZoneService;
use MelhorEnvio\Services\Webhook\MelhorIntegradorWebhookService;
use MelhorEnvio\Tests\TestCase;
use Mockery;
use WC_Data_Store;
use WC_Shipping_Zone;
use WC_Shipping_Zones;
use WC_Webhook;
use WP_REST_Request;

final class DisconnectControllerTest extends TestCase {

	private const SECRET_OPTION = 'melhor_envio_integrador_secret';
	private const TOKEN_OPTION  = 'melhor_envio_integrador_quotation_token';
	private const RENEWAL_HOOK  = 'melhor_envio_integrador_quotation_token_renewal';

	private const TRUNCATED_KEY_OPTION = 'melhor_envio_integrador_truncated_key';

	private DisconnectController $controller;

	/** @var mixed */
	private $originalWpdb;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->justReturn( false );
		$this->originalWpdb = $GLOBALS['wpdb'] ?? null;
		$secrets          = new SecretService();
		$tokenStore       = new QuotationTokenStore();
		$this->controller = new DisconnectController(
			$secrets,
			new DisconnectService(
				$secrets,
				new ShippingZoneService(),
				new MelhorIntegradorWebhookService(),
				$tokenStore,
				new QuotationTokenRenewalScheduler( $tokenStore, new QuotationTokenRenewalService( $secrets, $tokenStore ), $secrets ),
				new ApiKeyService()
			)
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		parent::tearDown();
	}

	public function test_register_hooks_route_registration_into_rest_api_init(): void {
		$this->controller->register();

		self::assertNotFalse( has_action( 'rest_api_init', array( $this->controller, 'registerRoute' ) ) );
	}

	public function test_register_route_exposes_delete_endpoint_protected_by_secret(): void {
		$args = $this->captureRouteArgs();

		self::assertSame( 'DELETE', $args['methods'] );
		self::assertSame( array( $this->controller, 'handleRequest' ), $args['callback'] );
		self::assertSame( array( $this->controller, 'checkSecretPermission' ), $args['permission_callback'] );
		self::assertSame(
			array(
				'truncated_key' => array(
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
			$args['args']
		);
	}

	public function test_permission_callback_accepts_matching_secret(): void {
		$args = $this->captureRouteArgs();
		Functions\when( 'get_option' )->justReturn( 'base64:abc' );

		self::assertTrue( call_user_func( $args['permission_callback'], $this->requestWithSecret( 'base64:abc' ) ) );
	}

	public function test_permission_callback_rejects_wrong_secret(): void {
		$args = $this->captureRouteArgs();
		Functions\when( 'get_option' )->justReturn( 'base64:abc' );

		self::assertFalse( call_user_func( $args['permission_callback'], $this->requestWithSecret( 'base64:xyz' ) ) );
	}

	public function test_handle_request_clears_credentials_shipping_method_and_webhooks(): void {
		Functions\expect( 'delete_option' )->once()->with( self::SECRET_OPTION )->andReturn( true );
		Functions\expect( 'delete_option' )->once()->with( self::TOKEN_OPTION )->andReturn( true );
		Functions\expect( 'delete_option' )->once()->with( self::TRUNCATED_KEY_OPTION )->andReturn( true );
		$this->givenTokenRenewalCleanup();

		WC_Shipping_Zone::$records[2] = array(
			'locations' => array( (object) array( 'type' => 'country', 'code' => 'BR' ) ),
			'methods'   => array(
				(object) array( 'id' => 'flat_rate', 'instance_id' => 5 ),
				(object) array( 'id' => 'melhor_envio', 'instance_id' => 6 ),
			),
		);
		WC_Shipping_Zones::$zones     = array( array( 'id' => 2 ) );

		$this->givenWebhooks(
			array(
				11 => 'https://webhook-wordpress-envios.melhorenvio.com.br/orders',
				12 => 'https://example.com/hooks/orders',
				13 => 'https://webhook.woocommerceenvios.com/orders',
			)
		);

		$response = $this->controller->handleRequest( $this->disconnectRequest() );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( array( 'message' => 'Disconnected successfully.' ), $response->get_data() );
		self::assertSame( array( 6 ), WC_Shipping_Zone::$instances[0]->deleted_method_instance_ids );
		self::assertSame( array( 11, 13 ), WC_Webhook::$deleted );
	}

	public function test_handle_request_returns_error_listing_failed_steps_and_still_runs_the_others(): void {
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'wc_get_logger' )->justReturn( Mockery::spy() );
		$store = Mockery::mock();
		$store->allows( 'get_webhooks_ids' )->andThrow( new \RuntimeException( 'wc down' ) );
		WC_Data_Store::$stores['webhook'] = $store;
		WC_Shipping_Zone::$records[2]     = array(
			'locations' => array( (object) array( 'type' => 'country', 'code' => 'BR' ) ),
			'methods'   => array( (object) array( 'id' => 'melhor_envio', 'instance_id' => 6 ) ),
		);
		WC_Shipping_Zones::$zones         = array( array( 'id' => 2 ) );

		$response = $this->controller->handleRequest( $this->disconnectRequest() );

		self::assertSame( 500, $response->get_status() );
		self::assertSame(
			array(
				'message'      => 'Disconnect incomplete.',
				'failed_steps' => array( 'webhooks' ),
			),
			$response->get_data()
		);
		self::assertSame( array( 6 ), WC_Shipping_Zone::$instances[0]->deleted_method_instance_ids );
	}

	public function test_handle_request_keeps_unrelated_webhooks(): void {
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		$this->givenWebhooks(
			array(
				21 => 'https://example.com/melhorenvio',
				22 => '',
			)
		);

		$response = $this->controller->handleRequest( $this->disconnectRequest() );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( array(), WC_Webhook::$deleted );
	}

	public function test_handle_request_succeeds_without_webhooks_or_zones(): void {
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		$this->givenWebhooks( array() );

		$response = $this->controller->handleRequest( $this->disconnectRequest() );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( array(), WC_Webhook::$deleted );
		self::assertSame( array(), WC_Shipping_Zone::$instances );
	}

	public function test_handle_request_removes_method_from_every_zone(): void {
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		WC_Shipping_Zone::$records[8] = array(
			'locations' => array( (object) array( 'type' => 'country', 'code' => 'PT' ) ),
			'methods'   => array( (object) array( 'id' => 'melhor_envio', 'instance_id' => 30 ) ),
		);
		WC_Shipping_Zones::$zones     = array( array( 'id' => 8 ) );
		$this->givenWebhooks( array() );

		$this->controller->handleRequest( $this->disconnectRequest() );

		self::assertSame( array( 30 ), WC_Shipping_Zone::$instances[0]->deleted_method_instance_ids );
	}

	public function test_handle_request_revokes_the_api_key_of_the_truncated_key_sent_by_the_melhor_integrador(): void {
		$this->givenCleanupSucceeds();
		$wpdb = $this->fakeApiKeysTable();
		$wpdb->expects( 'get_col' )->with( '1a2b3c4' )->andReturn( array( '42' ) );
		$wpdb->expects( 'delete' )->with( 'wp_woocommerce_api_keys', array( 'key_id' => 42 ), array( '%d' ) )->andReturn( 1 );

		$response = $this->controller->handleRequest( $this->disconnectRequest( '1a2b3c4' ) );

		self::assertSame( 200, $response->get_status() );
	}

	public function test_handle_request_ignores_a_truncated_key_that_is_not_a_string(): void {
		$this->givenCleanupSucceeds();
		$wpdb = $this->fakeApiKeysTable();
		$wpdb->expects( 'get_col' )->never();
		$wpdb->expects( 'delete' )->never();

		$response = $this->controller->handleRequest( $this->disconnectRequest( array( '1a2b3c4' ) ) );

		self::assertSame( 200, $response->get_status() );
	}

	private function givenCleanupSucceeds(): void {
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		$this->givenWebhooks( array() );
	}

	/**
	 * @return Mockery\MockInterface
	 */
	private function fakeApiKeysTable() {
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->allows( 'prepare' )->andReturnUsing( static fn( string $query, string $value ): string => $value );
		$GLOBALS['wpdb'] = $wpdb;

		return $wpdb;
	}

	private function givenTokenRenewalCleanup(): void {
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( self::RENEWAL_HOOK );
		Functions\expect( 'delete_transient' )->once()->with( 'melhor_envio_integrador_quotation_token_renewing' );

		foreach (
			array(
				'melhor_envio_integrador_quotation_token_expires_at',
				'melhor_envio_integrador_quotation_token_rejected_secret_hash',
				'melhor_envio_integrador_quotation_token_blocked_until',
				'melhor_envio_integrador_quotation_token_error',
			) as $option
		) {
			Functions\expect( 'delete_option' )->once()->with( $option )->andReturn( true );
		}
	}

	/**
	 * @param array<int, string> $deliveryUrls
	 */
	private function givenWebhooks( array $deliveryUrls ): void {
		foreach ( $deliveryUrls as $id => $url ) {
			WC_Webhook::$records[ $id ] = array( 'delivery_url' => $url );
		}

		$store = Mockery::mock();
		$store->allows( 'get_webhooks_ids' )->andReturn( array_keys( $deliveryUrls ) );
		WC_Data_Store::$stores['webhook'] = $store;
	}

	private function captureRouteArgs(): array {
		$captured = array();
		Functions\expect( 'register_rest_route' )
			->once()
			->with( 'wp-melhor-integrador/v1', '/disconnect', Mockery::type( 'array' ) )
			->andReturnUsing(
				function ( $namespace, $route, $args ) use ( &$captured ) {
					$captured = $args;
					return true;
				}
			);

		$this->controller->registerRoute();

		return $captured;
	}

	/**
	 * @param mixed $truncatedKey
	 */
	private function disconnectRequest( $truncatedKey = null ): WP_REST_Request {
		$request = new WP_REST_Request( 'DELETE', '/disconnect' );

		if ( $truncatedKey !== null ) {
			$request->set_param( 'truncated_key', $truncatedKey );
		}

		return $request;
	}

	private function requestWithSecret( string $secret ): WP_REST_Request {
		$request = new WP_REST_Request( 'DELETE', '/disconnect' );
		$request->set_header( 'X-ME-Secret', $secret );

		return $request;
	}
}
