<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Auth;

use RuntimeException;

final class ApiKeyService {

	public const TRUNCATED_KEY_OPTION = 'melhor_envio_integrador_truncated_key';

	private const TRUNCATED_KEY_PATTERN = '/^[a-f0-9]{7}$/D';

	private const API_KEYS_TABLE = 'woocommerce_api_keys';

	private const LOG_SOURCE = 'melhor-envio-integrador';

	public function getTruncatedKey(): ?string {
		$truncatedKey = get_option( self::TRUNCATED_KEY_OPTION );

		return is_string( $truncatedKey ) && self::isValidTruncatedKey( $truncatedKey ) ? $truncatedKey : null;
	}

	public function setTruncatedKey( string $truncatedKey ): bool {
		if ( ! self::isValidTruncatedKey( $truncatedKey ) ) {
			return false;
		}

		if ( $this->getTruncatedKey() === $truncatedKey ) {
			return true;
		}

		return update_option( self::TRUNCATED_KEY_OPTION, $truncatedKey, false );
	}

	public function deleteTruncatedKey(): bool {
		return delete_option( self::TRUNCATED_KEY_OPTION );
	}

	public function revoke( ?string $truncatedKey ): void {
		if ( $truncatedKey === null || ! self::isValidTruncatedKey( $truncatedKey ) ) {
			$this->log( 'Chave REST do Melhor Integrador não revogada: truncated_key ausente ou inválido.' );

			return;
		}

		global $wpdb;

		$table  = $wpdb->prefix . self::API_KEYS_TABLE;
		$keyIds = $wpdb->get_col( $wpdb->prepare( "SELECT key_id FROM {$table} WHERE truncated_key = %s", $truncatedKey ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( count( $keyIds ) !== 1 ) {
			$this->log(
				sprintf(
					'Chave REST do Melhor Integrador não revogada: %d chaves com o truncated_key %s.',
					count( $keyIds ),
					$truncatedKey
				)
			);

			return;
		}

		if ( $wpdb->delete( $table, array( 'key_id' => (int) $keyIds[0] ), array( '%d' ) ) === false ) {
			throw new RuntimeException( sprintf( 'Falha ao revogar a chave REST %s.', $truncatedKey ) );
		}
	}

	public static function isValidTruncatedKey( string $truncatedKey ): bool {
		return preg_match( self::TRUNCATED_KEY_PATTERN, $truncatedKey ) === 1;
	}

	private function log( string $message ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		try {
			wc_get_logger()->warning( $message, array( 'source' => self::LOG_SOURCE ) );
		} catch ( \Throwable $ignored ) {
			return;
		}
	}
}
