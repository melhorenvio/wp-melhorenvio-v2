<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Quotation;

/**
 * Resultado da consulta de endereço por CEP. Só "found" traz endereço; "not_found" quer dizer
 * que as fontes responderam e não conhecem o CEP, e "unavailable" que nenhuma resposta serviu.
 */
final class PostalCodeAddress {

	public const STATUS_FOUND       = 'found';
	public const STATUS_NOT_FOUND   = 'not_found';
	public const STATUS_UNAVAILABLE = 'unavailable';

	public const SOURCE_MELHOR_ENVIO = 'melhorenvio';
	public const SOURCE_VIACEP       = 'viacep';

	private string $status;
	private string $postcode;
	private string $street;
	private string $neighborhood;
	private string $city;
	private string $state;
	private string $source;

	private function __construct(
		string $status,
		string $postcode,
		string $street = '',
		string $neighborhood = '',
		string $city = '',
		string $state = '',
		string $source = ''
	) {
		$this->status       = $status;
		$this->postcode     = $postcode;
		$this->street       = $street;
		$this->neighborhood = $neighborhood;
		$this->city         = $city;
		$this->state        = $state;
		$this->source       = $source;
	}

	/**
	 * Monta o endereço a partir do corpo da API de locations do ME ({cidade}) ou do ViaCEP
	 * ({localidade}). CEP geral de cidade vem sem logradouro e sem bairro.
	 *
	 * @param array<string, mixed> $body
	 */
	public static function fromSourceBody( string $postcode, array $body, string $source ): self {
		return new self(
			self::STATUS_FOUND,
			$postcode,
			self::text( $body['logradouro'] ?? '' ),
			self::text( $body['bairro'] ?? '' ),
			self::text( $body['cidade'] ?? $body['localidade'] ?? '' ),
			strtoupper( self::text( $body['uf'] ?? '' ) ),
			$source
		);
	}

	public static function notFound( string $postcode ): self {
		return new self( self::STATUS_NOT_FOUND, $postcode );
	}

	public static function unavailable( string $postcode ): self {
		return new self( self::STATUS_UNAVAILABLE, $postcode );
	}

	/**
	 * Reconstrói o resultado guardado por toCache(); null quando o valor não tem o formato esperado.
	 *
	 * @param mixed $cached
	 */
	public static function fromCache( string $postcode, $cached ): ?self {
		if ( ! is_array( $cached ) || ! isset( $cached['status'] ) ) {
			return null;
		}

		if ( $cached['status'] === self::STATUS_NOT_FOUND ) {
			return self::notFound( $postcode );
		}

		if ( $cached['status'] !== self::STATUS_FOUND || empty( $cached['state'] ) ) {
			return null;
		}

		return new self(
			self::STATUS_FOUND,
			$postcode,
			self::text( $cached['street'] ?? '' ),
			self::text( $cached['neighborhood'] ?? '' ),
			self::text( $cached['city'] ?? '' ),
			self::text( $cached['state'] ),
			self::text( $cached['source'] ?? '' )
		);
	}

	/**
	 * @return array<string, string>
	 */
	public function toCache(): array {
		if ( ! $this->isFound() ) {
			return array( 'status' => $this->status );
		}

		return array( 'status' => $this->status ) + $this->toArray();
	}

	/**
	 * Campos expostos pela rota de consulta.
	 *
	 * @return array<string, string>
	 */
	public function toArray(): array {
		return array(
			'postcode'     => $this->postcode,
			'street'       => $this->street,
			'neighborhood' => $this->neighborhood,
			'city'         => $this->city,
			'state'        => $this->state,
			'source'       => $this->source,
		);
	}

	public function isFound(): bool {
		return $this->status === self::STATUS_FOUND;
	}

	public function isNotFound(): bool {
		return $this->status === self::STATUS_NOT_FOUND;
	}

	public function isUnavailable(): bool {
		return $this->status === self::STATUS_UNAVAILABLE;
	}

	/**
	 * @param mixed $value
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? trim( strip_tags( (string) $value ) ) : '';
	}
}
