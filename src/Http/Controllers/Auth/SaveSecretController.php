<?php

declare(strict_types=1);

namespace MelhorEnvio\Http\Controllers\Auth;

use MelhorEnvio\Services\Admin\PluginModeService;
use MelhorEnvio\Services\Auth\ApiKeyService;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Services\Auth\SignatureService;
use MelhorEnvio\Services\Shipping\ShippingZoneService;
use MelhorEnvio\Http\Controllers\Concerns\ValidatesAuthentication;
use MelhorEnvio\Http\Controllers\RestEndpointContract;
use WP_REST_Request;
use WP_REST_Response;

final class SaveSecretController extends RestEndpointContract {

	use ValidatesAuthentication;

	private ShippingZoneService $shippingZoneSetup;
	private ApiKeyService $apiKeyService;
	private const ROUTE = '/secret';

	public function __construct(
		SecretService $secretManager,
		SignatureService $signatureManager,
		ShippingZoneService $shippingZoneSetup,
		ApiKeyService $apiKeyService
	) {
		$this->secretManager     = $secretManager;
		$this->signatureManager  = $signatureManager;
		$this->shippingZoneSetup = $shippingZoneSetup;
		$this->apiKeyService     = $apiKeyService;
	}

	public function registerRoute(): void {
		register_rest_route(
			self::API_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handleRequest' ),
				'permission_callback' => array( $this, 'checkSignaturePermission' ),
				'args'                => array(
					'secret'        => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'truncated_key' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	public function handleRequest( WP_REST_Request $request ): WP_REST_Response {
		$secret = $request->get_param( 'secret' );
		$error  = $this->validateSecret( $secret );

		if ( $error === null && ! $this->secretManager->setSecret( $secret ) ) {
			$error = array( 'Failed to save secret.', 500 );
		}

		if ( $error !== null ) {
			return new WP_REST_Response(
				array( 'message' => $error[0] ),
				$error[1]
			);
		}

		$this->saveTruncatedKey( $request->get_param( 'truncated_key' ) );

		if ( PluginModeService::isIntegradorMode() ) {
			$this->shippingZoneSetup->ensureMethodInAllZones();
		} else {
			$this->shippingZoneSetup->ensureMethodRegistered();
		}

		return new WP_REST_Response(
			array( 'message' => 'Secret saved successfully.' ),
			200
		);
	}

	/**
	 * @param mixed $truncatedKey
	 */
	private function saveTruncatedKey( $truncatedKey ): void {
		if ( is_string( $truncatedKey ) && $truncatedKey !== '' ) {
			$this->apiKeyService->setTruncatedKey( $truncatedKey );
		}
	}

	/**
	 * @param mixed $secret
	 * @return array{0: string, 1: int}|null Mensagem e status HTTP do erro, ou null quando válido.
	 */
	private function validateSecret( $secret ): ?array {
		if ( empty( $secret ) ) {
			return array( 'Secret is required.', 400 );
		}

		return $this->isValidSecretFormat( $secret ) ? null : array( 'Invalid secret format.', 400 );
	}

	private function isValidSecretFormat( string $secret ): bool {
		if ( substr( $secret, 0, 7 ) !== 'base64:' ) {
			return false;
		}

		$base64Part = substr( $secret, 7 );

		if ( empty( $base64Part ) ) {
			return false;
		}

		$decoded = base64_decode( $base64Part, true );
		return $decoded !== false;
	}
}
