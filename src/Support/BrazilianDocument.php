<?php

declare(strict_types=1);

namespace MelhorEnvio\Support;

final class BrazilianDocument {

	public const TYPE_CPF  = 'cpf';
	public const TYPE_CNPJ = 'cnpj';

	/**
	 * Tira a máscara e passa para maiúsculas (o CNPJ alfanumérico aceita letras).
	 */
	public static function normalize( string $document ): string {
		return strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $document ) );
	}

	public static function isValidCpf( string $cpf ): bool {
		if ( ! preg_match( '/^\d{11}$/', $cpf ) || preg_match( '/^(\d)\1{10}$/', $cpf ) ) {
			return false;
		}
		for ( $t = 9; $t < 11; $t++ ) {
			$sum = 0;
			for ( $i = 0; $i < $t; $i++ ) {
				$sum += (int) $cpf[ $i ] * ( $t + 1 - $i );
			}
			$d = ( ( 10 * $sum ) % 11 ) % 10;
			if ( (int) $cpf[ $t ] !== $d ) {
				return false;
			}
		}
		return true;
	}

	// CNPJ alfanumérico (Receita Federal, jul/2026): posições 1-12 = [A-Z0-9], 13-14 = [0-9]
	// Mapeamento: ord($c) - 48 (ex: '0'→0, 'A'→17, 'B'→18...)
	public static function isValidCnpj( string $cnpj ): bool {
		if ( strlen( $cnpj ) !== 14 || ! preg_match( '/^[A-Z\d]{12}\d{2}$/', $cnpj ) || preg_match( '/^(.)\1{13}$/', $cnpj ) ) {
			return false;
		}

		$val = static function ( string $c ): int {
			return ord( $c ) - 48;
		};

		$weights1 = array( 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2 );
		$weights2 = array( 6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2 );

		$check = static function ( string $cnpj, array $weights, int $len ) use ( $val ): int {
			$sum = 0;
			for ( $i = 0; $i < $len; $i++ ) {
				$sum += $val( $cnpj[ $i ] ) * $weights[ $i ];
			}
			$r = $sum % 11;
			return $r < 2 ? 0 : 11 - $r;
		};

		return (int) $cnpj[12] === $check( $cnpj, $weights1, 12 )
			&& (int) $cnpj[13] === $check( $cnpj, $weights2, 13 );
	}

	/**
	 * Tipo do documento (self::TYPE_*) já normalizado, ou null quando não é CPF nem CNPJ válido.
	 */
	public static function type( string $document ): ?string {
		$normalized = self::normalize( $document );

		if ( self::isValidCpf( $normalized ) ) {
			return self::TYPE_CPF;
		}

		return self::isValidCnpj( $normalized ) ? self::TYPE_CNPJ : null;
	}
}
