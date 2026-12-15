<?php

declare(strict_types=1);

namespace MelhorEnvio\Http\Controllers\Checkout;

use MelhorEnvio\Http\Controllers\RestEndpointContract;
use MelhorEnvio\Services\Quotation\PostalCodeLocationClientService;
use MelhorEnvio\Services\Settings\IntegradorSettingsService;
use MelhorEnvio\Support\BrazilianCheckoutFieldsPlugins;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Rota pública usada pelo checkout para preencher o endereço a partir do CEP. Só existe com o
 * preenchimento ligado e sem plugin de campos brasileiros; fora disso o WordPress responde 404.
 */
final class PostcodeLookupController extends RestEndpointContract {

	public const NONCE_ACTION             = 'me_postcode_lookup';
	public const NONCE_HEADER             = 'X-ME-Postcode-Nonce';
	public const RATE_LIMIT_FILTER        = 'melhor_envio_postcode_rate_limit';
	public const RATE_LIMIT_WINDOW_FILTER = 'melhor_envio_postcode_rate_limit_window';

	private const ROUTE_BASE        = '/postcode/';
	private const RATE_LIMIT_PREFIX = 'me_postcode_rl_';
	private const RATE_LIMIT        = 30;
	private const RATE_LIMIT_WINDOW = 10 * MINUTE_IN_SECONDS;

	private IntegradorSettingsService $settingsService;
	private PostalCodeLocationClientService $locationClient;

	public function __construct(
		IntegradorSettingsService $settingsService,
		PostalCodeLocationClientService $locationClient
	) {
		$this->settingsService = $settingsService;
		$this->locationClient  = $locationClient;
	}

	/**
	 * URL da rota sem o CEP, que o front completa com os 8 dígitos.
	 */
	public static function baseUrl(): string {
		return rest_url( self::API_NAMESPACE . self::ROUTE_BASE );
	}

	public function registerRoute(): void {
		if ( ! $this->settingsService->isPostcodeAutofillEnabled() || BrazilianCheckoutFieldsPlugins::isActive() ) {
			return;
		}

		// Aceita qualquer segmento para que um CEP mal formado receba 400, e não 404 de rota inexistente.
		register_rest_route(
			self::API_NAMESPACE,
			self::ROUTE_BASE . '(?P<cep>[^/]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handleRequest' ),
				'permission_callback' => array( $this, 'checkPermission' ),
			)
		);

		add_filter( 'rest_post_dispatch', array( $this, 'preventCaching' ), 10, 3 );
	}

	/**
	 * O WordPress só manda no-cache na REST para usuário logado; sem isso, um cache de página
	 * poderia servir a todos o 403/429 de um visitante. Roda depois de os erros (inclusive os de
	 * nonce do próprio WordPress) virarem resposta.
	 *
	 * @param \WP_HTTP_Response $response
	 * @return \WP_HTTP_Response
	 */
	public function preventCaching( $response, $server, WP_REST_Request $request ) {
		if ( strpos( $request->get_route(), '/' . self::API_NAMESPACE . self::ROUTE_BASE ) === 0 ) {
			$response->header( 'Cache-Control', 'no-store' );
		}

		return $response;
	}

	/**
	 * @return true|WP_Error
	 */
	public function checkPermission( WP_REST_Request $request ) {
		$nonce = (string) $request->get_header( self::NONCE_HEADER );

		if ( $nonce === '' || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sessão expirada. Recarregue a página.', 'melhor-envio-cotacao' ),
				array( 'status' => 403 )
			);
		}

		if ( $this->exceedsRateLimit() ) {
			return new WP_Error(
				'melhor_envio_postcode_rate_limited',
				__( 'Muitas consultas de CEP. Tente novamente em alguns minutos.', 'melhor-envio-cotacao' ),
				array( 'status' => 429 )
			);
		}

		return true;
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function handleRequest( WP_REST_Request $request ) {
		$cep = PostalCodeLocationClientService::normalize( (string) $request->get_param( 'cep' ) );

		if ( $cep === null ) {
			return new WP_Error(
				'melhor_envio_postcode_invalid',
				__( 'CEP inválido. Informe 8 dígitos.', 'melhor-envio-cotacao' ),
				array( 'status' => 400 )
			);
		}

		$address = $this->locationClient->getAddress( $cep );

		if ( $address->isFound() ) {
			return new WP_REST_Response( $address->toArray(), 200 );
		}

		if ( $address->isNotFound() ) {
			return new WP_Error(
				'melhor_envio_postcode_not_found',
				__( 'CEP não encontrado.', 'melhor-envio-cotacao' ),
				array( 'status' => 404 )
			);
		}

		return new WP_Error(
			'melhor_envio_postcode_unavailable',
			__( 'Consulta de CEP indisponível no momento.', 'melhor-envio-cotacao' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * Janela fixa por REMOTE_ADDR (X-Forwarded-For pode ser forjado pelo cliente). O IP só entra
	 * no nome do transient como hash.
	 */
	private function exceedsRateLimit(): bool {
		$limit = (int) apply_filters( self::RATE_LIMIT_FILTER, self::RATE_LIMIT );

		if ( $limit <= 0 ) {
			return false;
		}

		$window = max( 1, (int) apply_filters( self::RATE_LIMIT_WINDOW_FILTER, self::RATE_LIMIT_WINDOW ) );
		$ip     = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		$key    = self::RATE_LIMIT_PREFIX . hash( 'sha256', $this->rateLimitSubject( $ip ) );
		$now    = time();
		$entry  = get_transient( $key );

		if ( ! is_array( $entry ) || (int) ( $entry['reset'] ?? 0 ) <= $now ) {
			$entry = array(
				'count' => 0,
				'reset' => $now + $window,
			);
		}

		if ( (int) $entry['count'] >= $limit ) {
			return true;
		}

		$entry['count'] = (int) $entry['count'] + 1;
		set_transient( $key, $entry, max( 1, (int) $entry['reset'] - $now ) );

		return false;
	}

	/**
	 * Em IPv6 o cliente costuma controlar um /64 inteiro, então o limite vale para o prefixo.
	 * IPv4 (inclusive mapeado em IPv6) conta pelo endereço.
	 */
	private function rateLimitSubject( string $ip ): string {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}

		$packed = inet_pton( $ip );

		if ( $packed === false || strpos( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) === 0 ) {
			return $ip;
		}

		return bin2hex( substr( $packed, 0, 8 ) ) . '/64';
	}
}
