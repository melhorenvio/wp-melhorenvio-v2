<?php

declare(strict_types=1);

namespace MelhorEnvio\Http\Controllers\Auth;

use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalScheduler;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Services\Shipping\ShippingZoneService;
use MelhorEnvio\Services\Webhook\MelhorIntegradorWebhookService;
use MelhorEnvio\Http\Controllers\Concerns\ValidatesAuthentication;
use MelhorEnvio\Http\Controllers\RestEndpointContract;
use WP_REST_Request;
use WP_REST_Response;

final class DisconnectController extends RestEndpointContract {

	use ValidatesAuthentication;

	private const ROUTE = '/disconnect';

	private ShippingZoneService $shippingZoneSetup;

	private MelhorIntegradorWebhookService $webhookService;

	private QuotationTokenStore $tokenStore;

	private QuotationTokenRenewalScheduler $tokenRenewalScheduler;

	public function __construct(
		SecretService $secretManager,
		ShippingZoneService $shippingZoneSetup,
		MelhorIntegradorWebhookService $webhookService,
		QuotationTokenStore $tokenStore,
		QuotationTokenRenewalScheduler $tokenRenewalScheduler
	) {
		$this->secretManager         = $secretManager;
		$this->shippingZoneSetup     = $shippingZoneSetup;
		$this->webhookService        = $webhookService;
		$this->tokenStore            = $tokenStore;
		$this->tokenRenewalScheduler = $tokenRenewalScheduler;
	}

	public function registerRoute(): void {
		register_rest_route(
			self::API_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'handleRequest' ),
				'permission_callback' => array( $this, 'checkSecretPermission' ),
			)
		);
	}

	public function handleRequest(): WP_REST_Response {
		$this->secretManager->deleteSecret();
		$this->tokenStore->deleteToken();
		$this->tokenStore->clearRenewalState();
		$this->tokenRenewalScheduler->unschedule();
		$this->shippingZoneSetup->removeMethod();
		$this->deleteMelhorEnvioWebhooks();

		return new WP_REST_Response(
			array( 'message' => 'Disconnected successfully.' ),
			200
		);
	}

	private function deleteMelhorEnvioWebhooks(): void {
		foreach ( $this->webhookService->getWebhooks() as $webhook ) {
			if ( $this->webhookService->isMelhorIntegradorWebhook( $webhook ) ) {
				$webhook->delete( true );
			}
		}
	}
}
