<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Quotation;

/**
 * Token de cotação do Melhor Envio e o estado da renovação dele junto ao Melhor Integrador.
 */
final class QuotationTokenStore {

	public const TOKEN_OPTION                = 'melhor_envio_integrador_quotation_token';
	public const EXPIRES_AT_OPTION           = 'melhor_envio_integrador_quotation_token_expires_at';
	public const REJECTED_SECRET_HASH_OPTION = 'melhor_envio_integrador_quotation_token_rejected_secret_hash';
	public const BLOCKED_UNTIL_OPTION        = 'melhor_envio_integrador_quotation_token_blocked_until';
	public const ERROR_STATE_OPTION          = 'melhor_envio_integrador_quotation_token_error';
	public const LOCK_TRANSIENT              = 'melhor_envio_integrador_quotation_token_renewing';

	public const STATE_SECRET_REJECTED  = 'secret_rejected';
	public const STATE_STORE_NOT_LINKED = 'store_not_linked';

	private const RENEWAL_WINDOW_DAYS = 7;

	private const ISO_8601_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/D';

	public function getToken(): ?string {
		$token = get_option( self::TOKEN_OPTION );

		return is_string( $token ) && $token !== '' ? $token : null;
	}

	/**
	 * Validade: a informada pelo MI, senão o `exp` do JWT; sem nenhuma das duas, fica desconhecida.
	 */
	public function save( string $token, ?string $expiresAtIso ): void {
		$previousToken = $this->getToken();

		update_option( self::TOKEN_OPTION, $token );

		$expiresAt = self::parseIso8601( $expiresAtIso ) ?? self::decodeJwtExp( $token );

		if ( $expiresAt === null ) {
			delete_option( self::EXPIRES_AT_OPTION );
		} else {
			update_option( self::EXPIRES_AT_OPTION, $expiresAt );
		}

		if ( $previousToken !== $token ) {
			self::invalidateShippingRates();
		}
	}

	public function deleteToken(): void {
		delete_option( self::TOKEN_OPTION );
	}

	/**
	 * @return int|null Timestamp Unix (UTC) gravado, ou null quando a validade é desconhecida.
	 */
	public function expiresAt(): ?int {
		$expiresAt = get_option( self::EXPIRES_AT_OPTION );

		return is_numeric( $expiresAt ) && (int) $expiresAt > 0 ? (int) $expiresAt : null;
	}

	/**
	 * Lê o `exp` do payload sem validar a assinatura: serve só para decidir quando renovar.
	 */
	public static function decodeJwtExp( string $token ): ?int {
		$parts = explode( '.', $token );

		if ( count( $parts ) !== 3 || $parts[1] === '' ) {
			return null;
		}

		$payload = strtr( $parts[1], '-_', '+/' );
		$payload = base64_decode( str_pad( $payload, strlen( $payload ) + ( 4 - strlen( $payload ) % 4 ) % 4, '=' ), true );

		if ( $payload === false ) {
			return null;
		}

		$claims = json_decode( $payload, true );
		$exp    = is_array( $claims ) ? ( $claims['exp'] ?? null ) : null;

		return ( is_int( $exp ) || is_float( $exp ) ) && $exp > 0 ? (int) $exp : null;
	}

	public function needsRenewal( int $now ): bool {
		$token = $this->getToken();

		if ( $token === null ) {
			return true;
		}

		$expiresAt = $this->expiresAt() ?? self::decodeJwtExp( $token );

		return $expiresAt === null || $expiresAt - $now < self::RENEWAL_WINDOW_DAYS * DAY_IN_SECONDS;
	}

	public function markSecretRejected( string $secret ): void {
		update_option( self::REJECTED_SECRET_HASH_OPTION, self::hashSecret( $secret ), false );
		update_option( self::ERROR_STATE_OPTION, self::STATE_SECRET_REJECTED, false );
	}

	public function isSecretRejected( string $secret ): bool {
		$rejectedHash = get_option( self::REJECTED_SECRET_HASH_OPTION );

		return is_string( $rejectedHash ) && $rejectedHash !== '' && hash_equals( $rejectedHash, self::hashSecret( $secret ) );
	}

	public function markNotLinked(): void {
		update_option( self::ERROR_STATE_OPTION, self::STATE_STORE_NOT_LINKED, false );
	}

	public function errorState(): ?string {
		$state = get_option( self::ERROR_STATE_OPTION );

		return in_array( $state, array( self::STATE_SECRET_REJECTED, self::STATE_STORE_NOT_LINKED ), true ) ? $state : null;
	}

	public function blockUntil( int $timestamp ): void {
		update_option( self::BLOCKED_UNTIL_OPTION, $timestamp, false );
	}

	public function blockedUntil(): ?int {
		$blockedUntil = get_option( self::BLOCKED_UNTIL_OPTION );

		return is_numeric( $blockedUntil ) ? (int) $blockedUntil : null;
	}

	public function isBlocked( int $now ): bool {
		$blockedUntil = $this->blockedUntil();

		return $blockedUntil !== null && $blockedUntil > $now;
	}

	public function clearErrorState(): void {
		delete_option( self::ERROR_STATE_OPTION );
		delete_option( self::BLOCKED_UNTIL_OPTION );
		delete_option( self::REJECTED_SECRET_HASH_OPTION );
	}

	public function acquireLock( int $ttl ): bool {
		if ( get_transient( self::LOCK_TRANSIENT ) !== false ) {
			return false;
		}

		return (bool) set_transient( self::LOCK_TRANSIENT, 1, $ttl );
	}

	public function releaseLock(): void {
		delete_transient( self::LOCK_TRANSIENT );
	}

	/**
	 * Apaga validade, estado de erro, bloqueio e trava; o token fica.
	 */
	public function clearRenewalState(): void {
		delete_option( self::EXPIRES_AT_OPTION );
		$this->clearErrorState();
		$this->releaseLock();
	}

	private static function parseIso8601( ?string $value ): ?int {
		if ( $value === null || ! preg_match( self::ISO_8601_PATTERN, $value ) ) {
			return null;
		}

		$timestamp = strtotime( $value );

		return $timestamp !== false && $timestamp > 0 ? $timestamp : null;
	}

	/**
	 * O WooCommerce guarda os fretes calculados na sessão do cliente, inclusive a lista vazia de quando
	 * o token foi recusado; mudar a versão do cache faz o checkout cotar de novo com o token novo.
	 */
	private static function invalidateShippingRates(): void {
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::get_transient_version( 'shipping', true );
		}
	}

	private static function hashSecret( string $secret ): string {
		return hash( 'sha256', $secret );
	}
}
