<?php

declare(strict_types=1);

namespace MelhorEnvio\Http\Controllers\Checkout;

use MelhorEnvio\Http\Controllers\Contracts\ControllerInterface;
use MelhorEnvio\Services\Settings\IntegradorSettingsService;
use MelhorEnvio\Support\BrazilianCheckoutFieldsPlugins;

final class CheckoutPostcodeAutofillController implements ControllerInterface {

	public const SCRIPT_HANDLE = 'me-checkout-postcode';

	private IntegradorSettingsService $settingsService;

	public function __construct( IntegradorSettingsService $settingsService ) {
		$this->settingsService = $settingsService;
	}

	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueueAssets' ) );
	}

	/**
	 * Um só script para o checkout clássico e o Blocks: ele descobre no navegador qual formulário
	 * está na página.
	 */
	public function enqueueAssets(): void {
		if ( ! is_checkout() || is_wc_endpoint_url() ) {
			return;
		}

		if ( ! $this->settingsService->isPostcodeAutofillEnabled() || BrazilianCheckoutFieldsPlugins::isActive() ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			MELHORENVIO_URL . '/assets/js/me-checkout-postcode.js',
			array(),
			MELHORENVIO_VERSION,
			true
		);

		// O wp_rest mantém o comprador logado na requisição REST; sem ele o WordPress zera o usuário
		// e o nonce próprio, gerado para o usuário logado, deixa de valer.
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.meCheckoutPostcode = ' . wp_json_encode(
				array(
					'restUrl'     => PostcodeLookupController::baseUrl(),
					'nonce'       => wp_create_nonce( PostcodeLookupController::NONCE_ACTION ),
					'nonceHeader' => PostcodeLookupController::NONCE_HEADER,
					'restNonce'   => wp_create_nonce( 'wp_rest' ),
				)
			) . ';',
			'before'
		);
	}
}
