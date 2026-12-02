<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Quotation;

use MelhorEnvio\Services\Auth\SecretService;

final class MelhorEnvioApiClientService {

	private const API_URL_OPTION        = 'melhor_envio_integrador_me_api_url';
	private const TOKEN_RENEWAL_TIMEOUT = 5;

	private QuotationTokenStore $tokenStore;
	private QuotationTokenRenewalService $tokenRenewal;

	// Opcionais porque o WooCommerce instancia o método de frete (e este client) fora do container.
	public function __construct( ?QuotationTokenStore $tokenStore = null, ?QuotationTokenRenewalService $tokenRenewal = null ) {
		$this->tokenStore   = $tokenStore ?? new QuotationTokenStore();
		$this->tokenRenewal = $tokenRenewal ?? new QuotationTokenRenewalService( new SecretService(), $this->tokenStore );
	}

	private function getBaseUrl(): string {
		return rtrim( (string) get_option( self::API_URL_OPTION, 'https://melhorenvio.com.br' ), '/' );
	}

	/**
	 * @param array $items Each: ['weight'=>float, 'width'=>float, 'height'=>float, 'length'=>float, 'quantity'=>int, 'insurance_value'=>float]
	 */
	private function logger(): \WC_Logger {
		return wc_get_logger();
	}

	private const LOG_CONTEXT = array( 'source' => 'melhor-envio-cotacao' );

	public function getQuotations( string $fromCep, string $toCep, array $items ): array {
		$token   = (string) $this->tokenStore->getToken();
		$fromCep = preg_replace( '/\D/', '', $fromCep );
		$toCep   = preg_replace( '/\D/', '', $toCep );

		if ( ! $this->canQuote( $token, $fromCep, $toCep ) ) {
			return array();
		}

		list( $status, $body ) = $this->requestQuotations( $token, $fromCep, $toCep, $items );

		if ( $status === 401 ) {
			$body = $this->requestWithRenewedToken( $token, $fromCep, $toCep, $items );
		}

		if ( $body === null ) {
			return array();
		}

		$quotations = array_filter(
			$this->normalizeQuotations( $body ),
			static fn( $item ) => is_array( $item ) && empty( $item['error'] ) && isset( $item['price'] )
		);

		$this->logger()->debug(
			sprintf( 'Cotação concluída. from=%s to=%s serviços=%d', $fromCep, $toCep, count( $quotations ) ),
			self::LOG_CONTEXT
		);

		return $quotations;
	}

	/**
	 * A API devolve um objeto (não uma lista) quando há um único serviço na cotação;
	 * nesse caso ele é envolvido em uma lista para seguir o mesmo fluxo das demais respostas.
	 */
	private function normalizeQuotations( array $body ): array {
		if ( isset( $body['id'] ) || isset( $body['price'] ) ) {
			return array( $body );
		}

		return $body;
	}

	private function canQuote( string $token, string $fromCep, string $toCep ): bool {
		if ( empty( $token ) ) {
			$this->logger()->warning( 'Cotação abortada: token de cotação não configurado.', self::LOG_CONTEXT );
			return false;
		}

		if ( strlen( $fromCep ) !== 8 || strlen( $toCep ) !== 8 ) {
			$this->logger()->warning(
				sprintf( 'Cotação abortada: CEP inválido. from=%s to=%s', $fromCep, $toCep ),
				self::LOG_CONTEXT
			);
			return false;
		}

		return true;
	}

	/**
	 * Uma renovação e uma nova tentativa por cotação: se o token novo também for recusado, a cotação fica vazia.
	 */
	private function requestWithRenewedToken( string $rejectedToken, string $fromCep, string $toCep, array $items ): ?array {
		$this->logger()->debug( 'Token de cotação recusado (HTTP 401); pedindo um novo ao Melhor Integrador.', self::LOG_CONTEXT );

		$renewedToken = $this->tokenRenewal->renew( QuotationTokenRenewalService::TRIGGER_QUOTATION, self::TOKEN_RENEWAL_TIMEOUT );

		if ( $renewedToken === null || hash_equals( $rejectedToken, $renewedToken ) ) {
			return null;
		}

		list( , $body ) = $this->requestQuotations( $renewedToken, $fromCep, $toCep, $items );

		return $body;
	}

	/**
	 * Chama o endpoint de cotação e devolve o status HTTP (0 em erro de requisição) e o corpo
	 * decodificado, ou null no corpo quando a requisição falha, retorna status diferente de 200 ou JSON inválido.
	 *
	 * @return array{0: int, 1: array|null}
	 */
	private function requestQuotations( string $token, string $fromCep, string $toCep, array $items ): array {
		$payload = array(
			'from'     => array( 'postal_code' => $fromCep ),
			'to'       => array( 'postal_code' => $toCep ),
			'products' => $items,
			'custom_presentation' => true
		);

		$this->logger()->debug(
			sprintf( 'Cotação payload enviado. from=%s to=%s payload=%s', $fromCep, $toCep, wp_json_encode( $payload ) ),
			self::LOG_CONTEXT
		);

		$response = wp_remote_post(
			$this->getBaseUrl() . '/api/v2/me/shipment/calculate',
			array(
				'headers' => array(
					'Authorization'     => 'Bearer ' . $token,
					'Content-Type'      => 'application/json',
					'Accept'            => 'application/json',
					'version-plugin-me' => defined( 'MELHORENVIO_VERSION' ) ? MELHORENVIO_VERSION : '',
				),
				'body'    => wp_json_encode( $payload ),
				'timeout' => 15,
			)
		);

		$status  = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$rawBody = $this->successfulResponseBody( $response );

		if ( $rawBody === null ) {
			return array( $status, null );
		}

		$body = json_decode( $rawBody, true );

		if ( ! is_array( $body ) ) {
			$this->logger()->error( 'Cotação retornou JSON inválido.', self::LOG_CONTEXT );
			return array( $status, null );
		}

		return array( $status, $body );
	}

	/**
	 * @param array|\WP_Error $response
	 * @return string|null Corpo da resposta, ou null em erro de requisição ou status diferente de 200.
	 */
	private function successfulResponseBody( $response ): ?string {
		if ( is_wp_error( $response ) ) {
			$this->logger()->error(
				sprintf( 'Erro na requisição de cotação: %s', $response->get_error_message() ),
				self::LOG_CONTEXT
			);
			return null;
		}

		$statusCode = wp_remote_retrieve_response_code( $response );
		$rawBody    = wp_remote_retrieve_body( $response );

		if ( $statusCode !== 200 ) {
			$this->logger()->error( sprintf( 'Cotação retornou HTTP %d. Body: %s', $statusCode, $rawBody ), self::LOG_CONTEXT );
			return null;
		}

		$this->logger()->debug(
			sprintf( 'Cotação response recebido. HTTP=%d body=%s', $statusCode, $rawBody ),
			self::LOG_CONTEXT
		);

		return $rawBody;
	}
}
