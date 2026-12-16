<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Quotation;

/**
 * Resolves the Brazilian state (UF) for a postal code, so a shipping $package
 * built from just a CEP (e.g. the product-page calculator) can be matched
 * against WooCommerce shipping zones scoped by state. Tries the Melhor Envio
 * location API first, falling back to ViaCEP — same sources the legacy
 * plugin's LocationService used.
 *
 * getAddress() resolves the full address (street, neighborhood, city and UF) for
 * the checkout autofill, with the same sources and a transient cache per CEP.
 */
final class PostalCodeLocationClientService {

	public const CACHE_TTL_FILTER           = 'melhor_envio_postcode_cache_ttl';
	public const NOT_FOUND_CACHE_TTL_FILTER = 'melhor_envio_postcode_not_found_cache_ttl';
	public const TIMEOUT_FILTER             = 'melhor_envio_postcode_lookup_timeout';

	private const LOG_CONTEXT      = array( 'source' => 'melhor-envio-cotacao' );
	private const CACHE_PREFIX     = 'me_postcode_';
	private const DEFAULT_TIMEOUT  = 3;
	private const MELHOR_ENVIO_URL = 'https://location.melhorenvio.com/%s';
	private const VIACEP_URL       = 'https://viacep.com.br/ws/%s/json';

	private function logger(): \WC_Logger {
		return wc_get_logger();
	}

	public function getState( string $cep ): ?string {
		$cep = (string) preg_replace( '/\D/', '', $cep );

		if ( strlen( $cep ) !== 8 ) {
			return null;
		}

		$state = $this->fetchState( "https://location.melhorenvio.com/{$cep}", 'message' );

		if ( ! empty( $state ) ) {
			return $state;
		}

		return $this->fetchState( "https://viacep.com.br/ws/{$cep}/json", 'erro' );
	}

	/**
	 * CEP só com os 8 dígitos, ou null quando não tem 8 dígitos depois de tirar a máscara.
	 */
	public static function normalize( string $cep ): ?string {
		$cep = (string) preg_replace( '/\D/', '', $cep );

		return strlen( $cep ) === 8 ? $cep : null;
	}

	/**
	 * O ViaCEP só é consultado quando a API do ME não encontra ou falha. "Não encontrado" exige
	 * as duas fontes dizendo isso; qualquer outra combinação sem endereço é "indisponível" e não
	 * vai para o cache.
	 */
	public function getAddress( string $cep ): PostalCodeAddress {
		$normalized = self::normalize( $cep );

		if ( $normalized === null ) {
			return PostalCodeAddress::notFound( (string) preg_replace( '/\D/', '', $cep ) );
		}

		$cacheKey = self::CACHE_PREFIX . $normalized;
		$cached   = PostalCodeAddress::fromCache( $normalized, get_transient( $cacheKey ) );

		if ( $cached !== null ) {
			return $cached;
		}

		$address = $this->lookup( $normalized, self::MELHOR_ENVIO_URL, 'message', PostalCodeAddress::SOURCE_MELHOR_ENVIO );

		if ( ! $address->isFound() ) {
			$fromViaCep = $this->lookup( $normalized, self::VIACEP_URL, 'erro', PostalCodeAddress::SOURCE_VIACEP );

			$address = $fromViaCep->isFound() || ( $address->isNotFound() && $fromViaCep->isNotFound() )
				? $fromViaCep
				: PostalCodeAddress::unavailable( $normalized );
		}

		$this->remember( $cacheKey, $address );

		return $address;
	}

	/**
	 * @param string $errorField Response field that signals a "not found" error for this source.
	 */
	private function lookup( string $cep, string $urlPattern, string $errorField, string $source ): PostalCodeAddress {
		$url      = sprintf( $urlPattern, $cep );
		$response = $this->request( $url, $this->timeout() );

		if ( is_wp_error( $response ) ) {
			$this->logger()->warning(
				sprintf( 'Falha ao consultar %s: %s', $url, $response->get_error_message() ),
				self::LOG_CONTEXT
			);
			return PostalCodeAddress::unavailable( $cep );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( $status === 400 || $status === 404 ) {
			return PostalCodeAddress::notFound( $cep );
		}

		$body = $status === 200 ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;

		if ( is_array( $body ) && ! empty( $body[ $errorField ] ) ) {
			return PostalCodeAddress::notFound( $cep );
		}

		if ( ! is_array( $body ) || ! is_string( $body['uf'] ?? null ) || ! preg_match( '/^[A-Za-z]{2}$/', $body['uf'] ) ) {
			$this->logger()->warning( sprintf( 'Resposta inesperada ao consultar %s (HTTP %d).', $url, $status ), self::LOG_CONTEXT );
			return PostalCodeAddress::unavailable( $cep );
		}

		return PostalCodeAddress::fromSourceBody( $cep, $body, $source );
	}

	private function remember( string $cacheKey, PostalCodeAddress $address ): void {
		if ( $address->isUnavailable() ) {
			return;
		}

		$ttl = $address->isFound()
			? (int) apply_filters( self::CACHE_TTL_FILTER, 30 * DAY_IN_SECONDS )
			: (int) apply_filters( self::NOT_FOUND_CACHE_TTL_FILTER, DAY_IN_SECONDS );

		// Transient com expiração 0 nunca expira: TTL zerado pelo filtro desliga o cache.
		if ( $ttl > 0 ) {
			set_transient( $cacheKey, $address->toCache(), $ttl );
		}
	}

	private function timeout(): int {
		return max( 1, (int) apply_filters( self::TIMEOUT_FILTER, self::DEFAULT_TIMEOUT ) );
	}

	/**
	 * @return array|\WP_Error
	 */
	private function request( string $url, int $timeout ) {
		return wp_remote_get( $url, [
			'timeout' => $timeout,
			'headers' => [
				'version-plugin-me' => defined( 'MELHORENVIO_VERSION' ) ? MELHORENVIO_VERSION : '',
			],
		] );
	}

	/**
	 * @param string $errorField Response field that signals a "not found" error for this source.
	 */
	private function fetchState( string $url, string $errorField ): ?string {
		$response = $this->request( $url, 5 );

		if ( is_wp_error( $response ) ) {
			$this->logger()->warning(
				sprintf( 'Falha ao consultar %s: %s', $url, $response->get_error_message() ),
				self::LOG_CONTEXT
			);
			return null;
		}

		$body = wp_remote_retrieve_response_code( $response ) === 200
			? json_decode( wp_remote_retrieve_body( $response ), true )
			: null;

		if ( ! is_array( $body ) || ! empty( $body[ $errorField ] ) || empty( $body['uf'] ) ) {
			return null;
		}

		return (string) $body['uf'];
	}
}
