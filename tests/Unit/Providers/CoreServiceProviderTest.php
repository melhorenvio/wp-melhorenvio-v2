<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Providers;

use MelhorEnvio\Core\Container;
use MelhorEnvio\Database\Contracts\DatabaseInterface;
use MelhorEnvio\Database\Repositories\WordPressDatabaseRepository;
use MelhorEnvio\Hooks\HookManager;
use MelhorEnvio\Http\Controllers\Admin\AdminMenuController;
use MelhorEnvio\Http\Controllers\Admin\ModeNoticeController;
use MelhorEnvio\Http\Controllers\Admin\QuotationTokenNoticeController;
use MelhorEnvio\Http\Controllers\Auth\DisconnectController;
use MelhorEnvio\Http\Controllers\Auth\QuotationTokenController;
use MelhorEnvio\Http\Controllers\Auth\SaveSecretController;
use MelhorEnvio\Http\Controllers\Checkout\CheckoutPostcodeAutofillController;
use MelhorEnvio\Http\Controllers\Checkout\PostcodeLookupController;
use MelhorEnvio\Http\Controllers\Frontend\OrderTrackingController;
use MelhorEnvio\Http\Controllers\Frontend\ProductShippingCalculatorController;
use MelhorEnvio\Http\Controllers\Order\JoinotifyShipmentController;
use MelhorEnvio\Http\Controllers\Order\NFeXmlUploadController;
use MelhorEnvio\Http\Controllers\Order\ShipmentEmailController;
use MelhorEnvio\Http\Controllers\Order\ShipmentMetaEventController;
use MelhorEnvio\Http\Controllers\Quotation\QuotationController;
use MelhorEnvio\Http\Controllers\Settings\MigrateModeController;
use MelhorEnvio\Providers\CoreServiceProvider;
use MelhorEnvio\Services\Auth\ApiKeyService;
use MelhorEnvio\Services\Auth\DisconnectService;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Services\Auth\SignatureService;
use MelhorEnvio\Services\Quotation\MelhorEnvioApiClientService;
use MelhorEnvio\Services\Quotation\PostalCodeLocationClientService;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalScheduler;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalService;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Services\Settings\IntegradorSettingsService;
use MelhorEnvio\Services\Shipment\OrderTrackingViewData;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentEventService;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Services\Shipping\CartItemsBuilderService;
use MelhorEnvio\Services\Shipping\ShippingZoneService;
use MelhorEnvio\Services\Webhook\ImmediateWebhookDeliveryService;
use MelhorEnvio\Tests\TestCase;
use Mockery;

require_once dirname( __DIR__, 2 ) . '/Stubs/Extra/WordPressDatabaseRepositoryTest.php';

final class CoreServiceProviderTest extends TestCase {

	private Container $container;

	protected function setUp(): void {
		parent::setUp();
		$this->container = new Container();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * @dataProvider singletonServices
	 */
	public function test_registers_service_as_singleton( string $abstract ): void {
		$this->registerProvider();

		$first = $this->container->get( $abstract );

		self::assertInstanceOf( $abstract, $first );
		self::assertSame( $first, $this->container->get( $abstract ) );
	}

	public function singletonServices(): array {
		$services = array(
			HookManager::class,
			AdminMenuController::class,
			IntegradorSettingsService::class,
			SecretService::class,
			ApiKeyService::class,
			SignatureService::class,
			SaveSecretController::class,
			QuotationController::class,
			CartItemsBuilderService::class,
			ProductShippingCalculatorController::class,
			MelhorEnvioApiClientService::class,
			PostalCodeLocationClientService::class,
			PostcodeLookupController::class,
			CheckoutPostcodeAutofillController::class,
			ShippingZoneService::class,
			QuotationTokenController::class,
			DisconnectService::class,
			DisconnectController::class,
			MigrateModeController::class,
			ModeNoticeController::class,
			NFeXmlUploadController::class,
			ImmediateWebhookDeliveryService::class,
			QuotationTokenStore::class,
			QuotationTokenRenewalService::class,
			QuotationTokenRenewalScheduler::class,
			QuotationTokenNoticeController::class,
			ShipmentEventRegistry::class,
			ShipmentOrderData::class,
			ShipmentEventService::class,
			ShipmentEmailController::class,
			ShipmentMetaEventController::class,
			JoinotifyShipmentController::class,
			OrderTrackingViewData::class,
			OrderTrackingController::class,
		);

		return array_combine(
			$services,
			array_map(
				static function ( string $service ): array {
					return array( $service );
				},
				$services
			)
		);
	}

	public function test_database_interface_resolves_to_repository_wrapping_global_wpdb(): void {
		$wpdb           = Mockery::mock( 'wpdb' );
		$wpdb->prefix   = 'wp_test_';
		$GLOBALS['wpdb'] = $wpdb;

		$this->registerProvider();
		$database = $this->container->get( DatabaseInterface::class );

		self::assertInstanceOf( WordPressDatabaseRepository::class, $database );
		self::assertSame( 'wp_test_orders', $database->getTableName( 'orders' ) );
		self::assertSame( $database, $this->container->get( DatabaseInterface::class ) );
	}

	public function test_quotation_token_collaborators_share_container_singletons(): void {
		$this->registerProvider();

		$store   = $this->container->get( QuotationTokenStore::class );
		$renewal = $this->container->get( QuotationTokenRenewalService::class );

		self::assertSame( $store, self::property( $this->container->get( MelhorEnvioApiClientService::class ), 'tokenStore' ) );
		self::assertSame( $renewal, self::property( $this->container->get( MelhorEnvioApiClientService::class ), 'tokenRenewal' ) );
		self::assertSame( $store, self::property( $renewal, 'tokenStore' ) );
		self::assertSame( $this->container->get( SecretService::class ), self::property( $renewal, 'secrets' ) );
		self::assertSame( $renewal, self::property( $this->container->get( QuotationTokenRenewalScheduler::class ), 'tokenRenewal' ) );
		self::assertSame( $store, self::property( $this->container->get( QuotationTokenController::class ), 'tokenStore' ) );
		self::assertSame( $store, self::property( $this->container->get( DisconnectService::class ), 'tokenStore' ) );
		self::assertSame(
			$this->container->get( QuotationTokenRenewalScheduler::class ),
			self::property( $this->container->get( DisconnectService::class ), 'tokenRenewalScheduler' )
		);
		self::assertSame(
			$this->container->get( DisconnectService::class ),
			self::property( $this->container->get( DisconnectController::class ), 'disconnectService' )
		);
		self::assertSame( $store, self::property( $this->container->get( QuotationTokenNoticeController::class ), 'tokenStore' ) );
	}

	public function test_api_client_built_outside_container_has_its_own_renewal(): void {
		$client = new MelhorEnvioApiClientService();

		self::assertInstanceOf( QuotationTokenStore::class, self::property( $client, 'tokenStore' ) );
		self::assertSame( self::property( $client, 'tokenStore' ), self::property( self::property( $client, 'tokenRenewal' ), 'tokenStore' ) );
	}

	private static function property( object $object, string $name ) {
		$property = new \ReflectionProperty( $object, $name );
		$property->setAccessible( true );

		return $property->getValue( $object );
	}

	private function registerProvider(): void {
		( new CoreServiceProvider( $this->container ) )->register();
	}
}
