<?php

declare(strict_types=1);

namespace MelhorEnvio\Providers;

use MelhorEnvio\Core\Container;
use MelhorEnvio\Database\Contracts\DatabaseInterface;
use MelhorEnvio\Database\Repositories\WordPressDatabaseRepository;
use MelhorEnvio\Http\Controllers\Admin\AdminMenuController;
use MelhorEnvio\Http\Controllers\Admin\ModeNoticeController;
use MelhorEnvio\Http\Controllers\Admin\QuotationTokenNoticeController;
use MelhorEnvio\Services\Auth\ApiKeyService;
use MelhorEnvio\Services\Auth\DisconnectService;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Services\Auth\SignatureService;
use MelhorEnvio\Http\Controllers\Order\NFeXmlUploadController;
use MelhorEnvio\Http\Controllers\Admin\AppOriginMismatchController;
use MelhorEnvio\Http\Controllers\Order\JoinotifyShipmentController;
use MelhorEnvio\Http\Controllers\Order\ShipmentEmailController;
use MelhorEnvio\Http\Controllers\Order\ShipmentMetaEventController;
use MelhorEnvio\Http\Controllers\Quotation\QuotationController;
use MelhorEnvio\Http\Controllers\Frontend\OrderTrackingController;
use MelhorEnvio\Http\Controllers\Frontend\ProductShippingCalculatorController;
use MelhorEnvio\Http\Controllers\Checkout\CheckoutPostcodeAutofillController;
use MelhorEnvio\Http\Controllers\Checkout\PostcodeLookupController;
use MelhorEnvio\Hooks\HookManager;
use MelhorEnvio\Services\Quotation\MelhorEnvioApiClientService;
use MelhorEnvio\Services\Quotation\PostalCodeLocationClientService;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalScheduler;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalService;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Http\Controllers\Auth\DisconnectController;
use MelhorEnvio\Http\Controllers\Auth\QuotationTokenController;
use MelhorEnvio\Http\Controllers\Auth\SaveSecretController;
use MelhorEnvio\Http\Controllers\Settings\MigrateModeController;
use MelhorEnvio\Services\Settings\IntegradorSettingsService;
use MelhorEnvio\Services\Shipment\OrderTrackingViewData;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentEventService;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Services\Shipping\CartItemsBuilderService;
use MelhorEnvio\Services\Shipping\ShippingZoneService;
use MelhorEnvio\Services\Webhook\ImmediateWebhookDeliveryService;
use MelhorEnvio\Services\Webhook\MelhorIntegradorWebhookService;
use wpdb;

final class CoreServiceProvider extends AbstractServiceProvider {

	public function register(): void {
		global $wpdb;

		$this->container->singleton( HookManager::class, HookManager::class );
		$this->container->singleton(
			AdminMenuController::class,
			static fn( Container $container ) => new AdminMenuController( $container )
		);
		$this->container->singleton( IntegradorSettingsService::class, IntegradorSettingsService::class );
		$this->container->singleton( SecretService::class, SecretService::class );
		$this->container->singleton( ApiKeyService::class, ApiKeyService::class );
		$this->container->singleton( SignatureService::class, SignatureService::class );
		$this->container->singleton(
			SaveSecretController::class,
			static fn( Container $container ) => new SaveSecretController(
				$container->get( SecretService::class ),
				$container->get( SignatureService::class ),
				$container->get( ShippingZoneService::class ),
				$container->get( ApiKeyService::class )
			)
		);
		$this->container->singleton(
			QuotationController::class,
			static fn( Container $container ) => new QuotationController(
				$container->get( MelhorEnvioApiClientService::class ),
				$container->get( CartItemsBuilderService::class ),
				$container->get( PostalCodeLocationClientService::class )
			)
		);
		$this->container->singleton(
			CartItemsBuilderService::class,
			static fn( Container $container ) => new CartItemsBuilderService(
				$container->get( IntegradorSettingsService::class )
			)
		);
		$this->container->singleton( ProductShippingCalculatorController::class, ProductShippingCalculatorController::class );
		$this->container->singleton( QuotationTokenStore::class, QuotationTokenStore::class );
		$this->container->singleton(
			QuotationTokenRenewalService::class,
			static fn( Container $container ) => new QuotationTokenRenewalService(
				$container->get( SecretService::class ),
				$container->get( QuotationTokenStore::class )
			)
		);
		$this->container->singleton(
			QuotationTokenRenewalScheduler::class,
			static fn( Container $container ) => new QuotationTokenRenewalScheduler(
				$container->get( QuotationTokenStore::class ),
				$container->get( QuotationTokenRenewalService::class ),
				$container->get( SecretService::class )
			)
		);
		$this->container->singleton(
			MelhorEnvioApiClientService::class,
			static fn( Container $container ) => new MelhorEnvioApiClientService(
				$container->get( QuotationTokenStore::class ),
				$container->get( QuotationTokenRenewalService::class )
			)
		);
		$this->container->singleton( PostalCodeLocationClientService::class, PostalCodeLocationClientService::class );
		$this->container->singleton( PostcodeLookupController::class, PostcodeLookupController::class );
		$this->container->singleton( CheckoutPostcodeAutofillController::class, CheckoutPostcodeAutofillController::class );
		$this->container->singleton( ShippingZoneService::class, ShippingZoneService::class );
		$this->container->singleton( MelhorIntegradorWebhookService::class, MelhorIntegradorWebhookService::class );
		$this->container->singleton( ImmediateWebhookDeliveryService::class, ImmediateWebhookDeliveryService::class );
		$this->container->singleton(
			QuotationTokenController::class,
			static fn( Container $container ) => new QuotationTokenController(
				$container->get( SecretService::class ),
				$container->get( QuotationTokenStore::class )
			)
		);
		$this->container->singleton(
			DisconnectService::class,
			static fn( Container $container ) => new DisconnectService(
				$container->get( SecretService::class ),
				$container->get( ShippingZoneService::class ),
				$container->get( MelhorIntegradorWebhookService::class ),
				$container->get( QuotationTokenStore::class ),
				$container->get( QuotationTokenRenewalScheduler::class ),
				$container->get( ApiKeyService::class )
			)
		);
		$this->container->singleton(
			MigrateModeController::class,
			static fn( Container $container ) => new MigrateModeController(
				$container->get( SecretService::class )
			)
		);
		$this->container->singleton(
			DisconnectController::class,
			static fn( Container $container ) => new DisconnectController(
				$container->get( SecretService::class ),
				$container->get( DisconnectService::class )
			)
		);
		$this->container->singleton( ModeNoticeController::class, ModeNoticeController::class );
		$this->container->singleton(
			QuotationTokenNoticeController::class,
			static fn( Container $container ) => new QuotationTokenNoticeController(
				$container->get( QuotationTokenStore::class ),
				$container->get( SecretService::class )
			)
		);
		$this->container->singleton( NFeXmlUploadController::class, NFeXmlUploadController::class );
		$this->container->singleton( AppOriginMismatchController::class, AppOriginMismatchController::class );
		$this->container->singleton( ShipmentEventRegistry::class, ShipmentEventRegistry::class );
		$this->container->singleton( ShipmentOrderData::class, ShipmentOrderData::class );
		$this->container->singleton(
			ShipmentEventService::class,
			static fn( Container $container ) => new ShipmentEventService(
				$container->get( ShipmentEventRegistry::class ),
				$container->get( ShipmentOrderData::class )
			)
		);
		$this->container->singleton(
			ShipmentEmailController::class,
			static fn( Container $container ) => new ShipmentEmailController(
				$container->get( ShipmentEventRegistry::class ),
				$container->get( ShipmentOrderData::class ),
				$container->get( ShipmentEventService::class )
			)
		);
		$this->container->singleton(
			ShipmentMetaEventController::class,
			static fn( Container $container ) => new ShipmentMetaEventController(
				$container->get( ShipmentEventService::class )
			)
		);
		$this->container->singleton(
			JoinotifyShipmentController::class,
			static fn( Container $container ) => new JoinotifyShipmentController(
				$container->get( ShipmentEventRegistry::class ),
				$container->get( ShipmentOrderData::class )
			)
		);
		$this->container->singleton(
			OrderTrackingViewData::class,
			static fn( Container $container ) => new OrderTrackingViewData(
				$container->get( ShipmentEventRegistry::class ),
				$container->get( ShipmentOrderData::class )
			)
		);
		$this->container->singleton(
			OrderTrackingController::class,
			static fn( Container $container ) => new OrderTrackingController(
				$container->get( OrderTrackingViewData::class )
			)
		);
		$this->container->singleton(
			DatabaseInterface::class,
			static fn() => new WordPressDatabaseRepository( $wpdb )
		);
	}
}
