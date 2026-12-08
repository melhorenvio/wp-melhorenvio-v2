<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Auth;

use MelhorEnvio\Services\Quotation\QuotationTokenRenewalScheduler;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Services\Shipping\ShippingZoneService;
use MelhorEnvio\Services\Webhook\MelhorIntegradorWebhookService;

/**
 * Desfaz localmente a conexão com o Melhor Integrador: secret, quotation token e o estado
 * da sua renovação, método de frete e webhooks do MI. Usado pelo DELETE /disconnect e pelo uninstall.php.
 */
final class DisconnectService {

	private const LOG_SOURCE = 'melhor-envio-integrador';

	private SecretService $secretManager;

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

	/**
	 * Cada etapa roda isolada: a falha de uma é logada e não impede as seguintes.
	 * Quem chama decide o que fazer com as falhas: o endpoint responde erro, o uninstall ignora.
	 *
	 * @return string[] Etapas que falharam; vazio quando tudo foi removido.
	 */
	public function disconnect(): array {
		$steps = array(
			'secret'                 => fn() => $this->secretManager->deleteSecret(),
			'quotation_token'        => fn() => $this->tokenStore->deleteToken(),
			'token_renewal_state'    => fn() => $this->tokenStore->clearRenewalState(),
			'token_renewal_schedule' => fn() => $this->tokenRenewalScheduler->unschedule(),
			'shipping_method'        => fn() => $this->shippingZoneSetup->removeMethod(),
			'webhooks'               => fn() => $this->deleteMelhorIntegradorWebhooks(),
		);

		$failed = array();

		foreach ( $steps as $step => $action ) {
			if ( ! $this->runStep( $step, $action ) ) {
				$failed[] = $step;
			}
		}

		return $failed;
	}

	private function deleteMelhorIntegradorWebhooks(): void {
		foreach ( $this->webhookService->getWebhooks() as $webhook ) {
			if ( $this->webhookService->isMelhorIntegradorWebhook( $webhook ) ) {
				$webhook->delete( true );
			}
		}
	}

	private function runStep( string $step, callable $action ): bool {
		try {
			$action();

			return true;
		} catch ( \Throwable $e ) {
			$this->logFailure( $step, $e );

			return false;
		}
	}

	private function logFailure( string $step, \Throwable $e ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		try {
			wc_get_logger()->warning(
				sprintf( 'Disconnect: falha ao remover %s: %s', $step, $e->getMessage() ),
				array( 'source' => self::LOG_SOURCE )
			);
		} catch ( \Throwable $ignored ) {
			// Log é melhor esforço: não pode derrubar o disconnect nem o uninstall.
		}
	}
}
