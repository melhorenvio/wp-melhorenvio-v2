<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Auth;

use Brain\Monkey\Functions;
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

	private DisconnectService $service;

	protected function setUp(): void {
		parent::setUp();
		$secrets       = new SecretService();
		$tokenStore    = new QuotationTokenStore();
		$this->service = new DisconnectService(
			$secrets,
			new ShippingZoneService(),
			new MelhorIntegradorWebhookService(),
			$tokenStore,
			new QuotationTokenRenewalScheduler( $tokenStore, new QuotationTokenRenewalService( $secrets, $tokenStore ), $secrets )
		);
	}

	public function test_disconnect_clears_credentials_token_renewal_shipping_method_and_only_mi_webhooks(): void {
		Functions\expect( 'delete_option' )->once()->with( self::SECRET_OPTION )->andReturn( true );
		Functions\expect( 'delete_option' )->once()->with( self::TOKEN_OPTION )->andReturn( true );
		$this->expectTokenRenewalCleanup();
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
