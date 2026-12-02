<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Quotation;

use MelhorEnvio\Services\Admin\PluginModeService;
use MelhorEnvio\Services\Auth\SecretService;

/**
 * WP-Cron diário que renova o token de cotação antes de ele vencer.
 */
final class QuotationTokenRenewalScheduler {

	public const HOOK = 'melhor_envio_integrador_quotation_token_renewal';

	private const RENEWAL_TIMEOUT = 10;

	private QuotationTokenStore $tokenStore;
	private QuotationTokenRenewalService $tokenRenewal;
	private SecretService $secrets;

	public function __construct(
		QuotationTokenStore $tokenStore,
		QuotationTokenRenewalService $tokenRenewal,
		SecretService $secrets
	) {
		$this->tokenStore   = $tokenStore;
		$this->tokenRenewal = $tokenRenewal;
		$this->secrets      = $secrets;
	}

	/**
	 * A ativação não roda em atualização do plugin: o evento é agendado no boot de quem ainda não tem.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'syncSchedule' ) );
	}

	public function syncSchedule(): void {
		$isScheduled = wp_next_scheduled( self::HOOK ) !== false;

		if ( ! $this->canRenew() ) {
			if ( $isScheduled ) {
				$this->unschedule();
			}
			return;
		}

		if ( ! $isScheduled ) {
			// Espalha o disparo diário das lojas ao longo do dia.
			wp_schedule_event( time() + random_int( 0, DAY_IN_SECONDS - 1 ), 'daily', self::HOOK );
		}
	}

	public function run(): void {
		if ( ! $this->canRenew() ) {
			$this->unschedule();
			return;
		}

		if ( ! $this->tokenStore->needsRenewal( time() ) ) {
			return;
		}

		$this->tokenRenewal->renew( QuotationTokenRenewalService::TRIGGER_CRON, self::RENEWAL_TIMEOUT );
	}

	public function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Chamado no register_deactivation_hook, fora do container. Token e secret ficam.
	 */
	public static function onPluginDeactivation(): void {
		wp_clear_scheduled_hook( self::HOOK );
		( new QuotationTokenStore() )->clearRenewalState();
	}

	// O plugin pode seguir ativo com o WooCommerce desativado; sem ele não há cotação nem logger.
	private function canRenew(): bool {
		return function_exists( 'wc_get_logger' ) && PluginModeService::isIntegradorMode() && $this->secrets->getSecret() !== null;
	}
}
