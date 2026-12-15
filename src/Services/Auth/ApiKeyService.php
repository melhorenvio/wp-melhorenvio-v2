<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Auth;

final class ApiKeyService {

	public const TRUNCATED_KEY_OPTION = 'melhor_envio_integrador_truncated_key';

	private const TRUNCATED_KEY_PATTERN = '/^[a-f0-9]{7}$/D';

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

	public static function isValidTruncatedKey( string $truncatedKey ): bool {
		return preg_match( self::TRUNCATED_KEY_PATTERN, $truncatedKey ) === 1;
	}
}
