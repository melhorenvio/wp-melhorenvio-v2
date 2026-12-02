<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Concerns;

/**
 * JWT de fixture (header.payload.assinatura em base64url); a assinatura não é válida.
 */
trait BuildsJwt {

	protected static function jwt( array $claims ): string {
		return self::base64url( '{"alg":"RS256","typ":"JWT"}' ) . '.' . self::base64url( (string) json_encode( $claims ) ) . '.c2lnbmF0dXJl';
	}

	protected static function base64url( string $value ): string {
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
	}
}
