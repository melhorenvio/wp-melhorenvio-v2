<?php

declare(strict_types=1);

namespace MelhorEnvio\Http\Controllers\Auth;

use MelhorEnvio\Services\Auth\DisconnectService;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Http\Controllers\Concerns\ValidatesAuthentication;
use MelhorEnvio\Http\Controllers\RestEndpointContract;
use WP_REST_Request;
use WP_REST_Response;

final class DisconnectController extends RestEndpointContract {

	use ValidatesAuthentication;

	private const ROUTE = '/disconnect';

	private DisconnectService $disconnectService;

	public function __construct( SecretService $secretManager, DisconnectService $disconnectService ) {
		$this->secretManager     = $secretManager;
		$this->disconnectService = $disconnectService;
	}

	public function registerRoute(): void {
		register_rest_route(
			self::API_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'handleRequest' ),
				'permission_callback' => array( $this, 'checkSecretPermission' ),
				'args'                => array(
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
		$truncatedKey = $request->get_param( 'truncated_key' );
		$failedSteps  = $this->disconnectService->disconnect( is_string( $truncatedKey ) ? $truncatedKey : null );

		if ( $failedSteps !== array() ) {
			return new WP_REST_Response(
				array(
					'message'      => 'Disconnect incomplete.',
					'failed_steps' => $failedSteps,
				),
				500
			);
		}

		return new WP_REST_Response(
			array( 'message' => 'Disconnected successfully.' ),
			200
		);
	}
}
