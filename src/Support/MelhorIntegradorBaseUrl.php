<?php

declare(strict_types=1);

namespace MelhorEnvio\Support;

// URL do app do Melhor Integrador: a mesma do iframe do painel e das chamadas do plugin ao MI.
final class MelhorIntegradorBaseUrl {

	public const ENV         = 'MELHOR_INTEGRADOR_BASE_URL';
	public const OPTION      = 'melhor_integrador_base_url';
	public const DEFAULT_URL = 'https://woocommerceenvios.com';

	public static function get(): string {
		$baseUrl = getenv( self::ENV ) ?: get_option( self::OPTION, self::DEFAULT_URL );

		return rtrim( (string) $baseUrl, '/' );
	}
}
