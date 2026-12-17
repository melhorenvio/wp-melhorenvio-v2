<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Auth;

use Brain\Monkey\Functions;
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
use RuntimeException;
use WC_Data_Store;
use WC_Shipping_Zone;
use WC_Shipping_Zones;
use WC_Webhook;

final class DisconnectServiceTest extends TestCase {

	private const SECRET_OPTION = 'melhor_envio_integrador_secret';
	private const TOKEN_OPTION  = 'melhor_envio_integrador_quotation_token';
	private const RENEWAL_HOOK  = 'melhor_envio_integrador_quotation_token_renewal';

	private const TRUNCATED_KEY_OPTION = 'melhor_envio_integrador_truncated_key';

	private const API_KEYS_TABLE = 'wp_woocommerce_api_keys';

	/** @var mixed */
	private $originalWpdb;

	/** @var string[] */
	private array $deletedOptions = array();

	private DisconnectService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->originalWpdb = $GLOBALS['wpdb'] ?? null;
		Functions\when( 'get_option' )->justReturn( false );
		$secrets       = new SecretService();
		$tokenStore    = new QuotationTokenStore();
		$this->service = new DisconnectService(
			$secrets,
			new ShippingZoneService(),
			new MelhorIntegradorWebhookService(),
			$tokenStore,
			new QuotationTokenRenewalScheduler( $tokenStore, new QuotationTokenRenewalService( $secrets, $tokenStore ), $secrets ),
			new ApiKeyService()
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		parent::tearDown();
	}

	public function test_disconnect_clears_credentials_token_renewal_shipping_method_and_only_mi_webhooks(): void {
		Functions\expect( 'delete_option' )->once()->with( self::SECRET_OPTION )->andReturn( true );
		Functions\expect( 'delete_option' )->once()->with( self::TOKEN_OPTION )->andReturn( true );
		$this->expectTokenRenewalCleanup();
		Functions\expect( 'delete_option' )->once()->with( self::TRUNCATED_KEY_OPTION )->andReturn( true );
		$this->givenBrazilZoneWithMelhorEnvioMethod( 6 );
		$this->givenWebhooks(
			array(
				11 => 'https://webhook-wordpress-envios.melhorenvio.com.br/orders',
				12 => 'https://example.com/hooks/orders',
				13 => 'https://webhook.woocommerceenvios.com/orders',
			)
		);

		self::assertSame( array(), $this->service->disconnect() );
		self::assertSame( array( 6 ), WC_Shipping_Zone::$instances[0]->deleted_method_instance_ids );
		self::assertSame( array( 11, 13 ), WC_Webhook::$deleted );
	}

	public function test_failure_deleting_secret_does_not_stop_the_other_steps(): void {
		Functions\when( 'delete_option' )->alias(
			static function ( string $option ): bool {
				if ( $option === self::SECRET_OPTION ) {
					throw new RuntimeException( 'db down' );
				}

				return true;
			}
		);
		$this->stubTokenRenewalCleanup();
		$this->expectWarningLogged( 'secret' );
		$this->givenBrazilZoneWithMelhorEnvioMethod( 6 );
		$this->givenWebhooks( array( 11 => 'https://webhook.woocommerceenvios.com/orders' ) );

		self::assertSame( array( 'secret' ), $this->service->disconnect() );
		self::assertSame( array( 6 ), WC_Shipping_Zone::$instances[0]->deleted_method_instance_ids );
		self::assertSame( array( 11 ), WC_Webhook::$deleted );
	}

	public function test_failure_listing_webhooks_still_clears_credentials_and_shipping_method(): void {
		Functions\expect( 'delete_option' )->once()->with( self::SECRET_OPTION )->andReturn( true );
		Functions\expect( 'delete_option' )->once()->with( self::TOKEN_OPTION )->andReturn( true );
		$this->expectTokenRenewalCleanup();
		Functions\expect( 'delete_option' )->once()->with( self::TRUNCATED_KEY_OPTION )->andReturn( true );
		$this->expectWarningLogged( 'webhooks' );
		$this->givenBrazilZoneWithMelhorEnvioMethod( 6 );
		$store = Mockery::mock();
		$store->allows( 'get_webhooks_ids' )->andThrow( new RuntimeException( 'wc down' ) );
		WC_Data_Store::$stores['webhook'] = $store;

		self::assertSame( array( 'webhooks' ), $this->service->disconnect() );
		self::assertSame( array( 6 ), WC_Shipping_Zone::$instances[0]->deleted_method_instance_ids );
		self::assertSame( array(), WC_Webhook::$deleted );
	}

	public function test_failure_while_logging_does_not_escape(): void {
		Functions\expect( 'delete_option' )->once()->with( self::SECRET_OPTION )->andReturn( true );
		Functions\expect( 'delete_option' )->once()->with( self::TOKEN_OPTION )->andReturn( true );
		$this->expectTokenRenewalCleanup();
		Functions\expect( 'delete_option' )->once()->with( self::TRUNCATED_KEY_OPTION )->andReturn( true );
		Functions\when( 'wc_get_logger' )->alias(
			static function () {
				throw new RuntimeException( 'logger down' );
			}
		);
		$store = Mockery::mock();
		$store->allows( 'get_webhooks_ids' )->andThrow( new RuntimeException( 'wc down' ) );
		WC_Data_Store::$stores['webhook'] = $store;

		self::assertSame( array( 'webhooks' ), $this->service->disconnect() );
	}

	public function test_failure_unscheduling_token_renewal_does_not_stop_the_other_steps(): void {
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			static function () {
				throw new RuntimeException( 'cron down' );
			}
		);
		$this->expectWarningLogged( 'token_renewal_schedule' );
		$this->givenBrazilZoneWithMelhorEnvioMethod( 6 );
		$this->givenWebhooks( array( 11 => 'https://webhook.woocommerceenvios.com/orders' ) );

		self::assertSame( array( 'token_renewal_schedule' ), $this->service->disconnect() );
		self::assertSame( array( 6 ), WC_Shipping_Zone::$instances[0]->deleted_method_instance_ids );
		self::assertSame( array( 11 ), WC_Webhook::$deleted );
	}

	public function test_disconnect_revokes_the_api_key_sent_by_the_melhor_integrador_when_none_is_stored(): void {
		$this->stubCleanupExceptApiKey();
		$wpdb = $this->fakeApiKeysTable( array( '1a2b3c4' => array( '42' ) ) );
		$wpdb->expects( 'delete' )->with( self::API_KEYS_TABLE, array( 'key_id' => 42 ), array( '%d' ) )->andReturn( 1 );

		self::assertSame( array(), $this->service->disconnect( '1a2b3c4' ) );
		self::assertContains( self::TRUNCATED_KEY_OPTION, $this->deletedOptions );
	}

	public function test_disconnect_prefers_the_stored_truncated_key_over_a_different_one_in_the_request(): void {
		$this->stubCleanupExceptApiKey();
		Functions\when( 'get_option' )->alias(
			static fn( string $option, $default = false ) => $option === self::TRUNCATED_KEY_OPTION ? 'ffffff0' : $default
		);
		$wpdb = $this->fakeApiKeysTable(
			array(
				'ffffff0' => array( '42' ),
				'1a2b3c4' => array( '99' ),
			)
		);
		$wpdb->expects( 'delete' )->once()->with( self::API_KEYS_TABLE, array( 'key_id' => 42 ), array( '%d' ) )->andReturn( 1 );

		self::assertSame( array(), $this->service->disconnect( '1a2b3c4' ) );
		self::assertContains( self::TRUNCATED_KEY_OPTION, $this->deletedOptions );
	}

	/**
	 * @dataProvider unusableRequestTruncatedKeys
	 */
	public function test_disconnect_falls_back_to_the_stored_truncated_key( ?string $requestTruncatedKey ): void {
		$this->stubCleanupExceptApiKey();
		Functions\when( 'get_option' )->alias(
			static fn( string $option, $default = false ) => $option === self::TRUNCATED_KEY_OPTION ? '1a2b3c4' : $default
		);
		$wpdb = $this->fakeApiKeysTable( array( '1a2b3c4' => array( '42' ) ) );
		$wpdb->expects( 'delete' )->with( self::API_KEYS_TABLE, array( 'key_id' => 42 ), array( '%d' ) )->andReturn( 1 );

		self::assertSame( array(), $this->service->disconnect( $requestTruncatedKey ) );
		self::assertContains( self::TRUNCATED_KEY_OPTION, $this->deletedOptions );
	}

	public function unusableRequestTruncatedKeys(): array {
		return array(
			'not sent' => array( null ),
			'invalid'  => array( 'not-a-key' ),
		);
	}

	public function test_disconnect_without_any_truncated_key_revokes_nothing_and_still_succeeds(): void {
		$this->stubCleanupExceptApiKey();
		$wpdb = $this->fakeApiKeysTable( array() );
		$wpdb->expects( 'get_col' )->never();
		$wpdb->expects( 'delete' )->never();

		self::assertSame( array(), $this->service->disconnect() );
		self::assertContains( self::TRUNCATED_KEY_OPTION, $this->deletedOptions );
	}

	public function test_failure_revoking_the_api_key_keeps_the_stored_truncated_key_and_reports_the_step(): void {
		$this->stubCleanupExceptApiKey();
		$this->expectWarningLogged( 'api_key' );
		$wpdb = $this->fakeApiKeysTable( array( '1a2b3c4' => array( '42' ) ) );
		$wpdb->allows( 'delete' )->andReturn( false );

		self::assertSame( array( 'api_key' ), $this->service->disconnect( '1a2b3c4' ) );
		self::assertNotContains( self::TRUNCATED_KEY_OPTION, $this->deletedOptions );
	}

	private function stubCleanupExceptApiKey(): void {
		Functions\when( 'delete_option' )->alias(
			function ( string $option ): bool {
				$this->deletedOptions[] = $option;

				return true;
			}
		);
		$this->stubTokenRenewalCleanup();
		$this->givenWebhooks( array() );
	}

	/**
	 * @param array<string, string[]> $keyIdsByTruncatedKey
	 * @return Mockery\MockInterface
	 */
	private function fakeApiKeysTable( array $keyIdsByTruncatedKey ) {
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->allows( 'prepare' )->andReturnUsing( static fn( string $query, string $value ): string => $value );
		$wpdb->allows( 'get_col' )->andReturnUsing(
			static fn( string $truncatedKey ): array => $keyIdsByTruncatedKey[ $truncatedKey ] ?? array()
		);
		$GLOBALS['wpdb'] = $wpdb;

		return $wpdb;
	}

	private function expectTokenRenewalCleanup(): void {
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( self::RENEWAL_HOOK );
		Functions\expect( 'delete_transient' )->once()->with( QuotationTokenStore::LOCK_TRANSIENT );

		foreach (
			array(
				QuotationTokenStore::EXPIRES_AT_OPTION,
				QuotationTokenStore::REJECTED_SECRET_HASH_OPTION,
				QuotationTokenStore::BLOCKED_UNTIL_OPTION,
				QuotationTokenStore::ERROR_STATE_OPTION,
			) as $option
		) {
			Functions\expect( 'delete_option' )->once()->with( $option )->andReturn( true );
		}
	}

	private function stubTokenRenewalCleanup(): void {
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
	}

	private function expectWarningLogged( string $step ): void {
		$logger = Mockery::mock();
		$logger->expects( 'warning' )
			->once()
			->with(
				Mockery::on( static fn( string $message ): bool => str_contains( $message, $step ) ),
				array( 'source' => 'melhor-envio-integrador' )
			);
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
	}

	private function givenBrazilZoneWithMelhorEnvioMethod( int $instanceId ): void {
		WC_Shipping_Zone::$records[2] = array(
			'locations' => array( (object) array( 'type' => 'country', 'code' => 'BR' ) ),
			'methods'   => array( (object) array( 'id' => 'melhor_envio', 'instance_id' => $instanceId ) ),
		);
		WC_Shipping_Zones::$zones     = array( array( 'id' => 2 ) );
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
}
