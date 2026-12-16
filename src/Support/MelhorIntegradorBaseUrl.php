<?php

declare(strict_types=1);

namespace MelhorEnvio\Support;

final class MelhorIntegradorBaseUrl {

	public const ENV         = 'MELHOR_INTEGRADOR_BASE_URL';
	public const OPTION      = 'melhor_integrador_base_url';
	public const DEFAULT_URL = 'https://woocommerceenvios.com';

	public static function get(): string {
		$baseUrl = getenv( self::ENV ) ?: get_option( self::OPTION, self::DEFAULT_URL );

		return rtrim( (string) $baseUrl, '/' );
	}
}
