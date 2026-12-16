<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Order;

use MelhorEnvio\Support\BrazilianDocument;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Encontra CPF/CNPJ, número e bairro do comprador onde quer que o plugin de checkout tenha gravado.
 *
 * Ordem dos candidatos: chaves conhecidas, as chaves do nosso campo Blocks, metas do pedido
 * descobertas pelo nome e, só se nenhuma delas tiver valor, campos de checkout descobertos pelo
 * label. Só lê: nada é gravado no pedido.
 */
final class BuyerFieldsResolverService {

	public const FILTER = 'melhorenvio_buyer_field_candidates';

	public const FIELD_DOCUMENT     = 'document';
	public const FIELD_NUMBER       = 'number';
	public const FIELD_NEIGHBORHOOD = 'neighborhood';

	public const PERSON_TYPE_KEY = '_billing_persontype';

	public const PERSON_TYPE_CPF  = '1';
	public const PERSON_TYPE_CNPJ = '2';

	/**
	 * Chaves que o Melhor Integrador lê para o documento.
	 */
	public const DOCUMENT_KEYS = array(
		BrazilianDocument::TYPE_CPF  => '_billing_cpf',
		BrazilianDocument::TYPE_CNPJ => '_billing_cnpj',
	);

	/**
	 * '_wc_billing/address/document' é o campo de documento do Pagar.me no Checkout Blocks e
	 * '_rm_pagbank_customer_document' o do formulário de pagamento do PagBank Connect.
	 */
	private const KNOWN_DOCUMENT_KEYS = array(
		'_billing_cpf',
		'_billing_cnpj',
		'_wc_billing/address/document',
		'_rm_pagbank_customer_document',
	);

	private const OWN_FIELD_IDS = array(
		self::FIELD_DOCUMENT     => 'melhor-envio-cotacao/billing-document',
		self::FIELD_NUMBER       => 'melhor-envio-cotacao/address-number',
		self::FIELD_NEIGHBORHOOD => 'melhor-envio-cotacao/neighborhood',
	);

	private const NAME_TERMS = array(
		self::FIELD_DOCUMENT     => array( 'cpf', 'cnpj', 'cpf_cnpj', 'cnpj_cpf', 'document', 'documento' ),
		self::FIELD_NUMBER       => array( 'number', 'numero', 'address_number', 'house_number' ),
		self::FIELD_NEIGHBORHOOD => array( 'neighborhood', 'neighbourhood', 'bairro', 'district' ),
	);

	private const LABEL_TERMS = array(
		self::FIELD_DOCUMENT     => array( 'cpf', 'cnpj', 'document', 'documento' ),
		self::FIELD_NEIGHBORHOOD => array( 'neighborhood', 'neighbourhood', 'bairro', 'district' ),
	);

	/**
	 * Label de número só casa quando é feito apenas destas palavras ("Número", "Nº", "Número da casa",
	 * "House number"): "Número do WhatsApp" ou "Número do RG" não são número de endereço.
	 */
	private const NUMBER_LABEL_TERMS = array( 'numero', 'number', 'no', 'n', 'nro', 'num', 'nr' );

	private const NUMBER_LABEL_ADDRESS_WORDS = array( 'casa', 'residencia', 'endereco', 'imovel', 'logradouro', 'house', 'street', 'address', 'da', 'do', 'de', 'of', 'the' );

	private const EXCLUDED_TERMS = array( 'phone', 'telefone', 'celular', 'order', 'pedido', 'tracking', 'rastreio', 'card', 'cartao', 'installment', 'parcela' );

	private const DOCUMENT_GROUPS = array(
		CheckoutFieldLabelMapService::GROUP_BILLING,
		CheckoutFieldLabelMapService::GROUP_SHIPPING,
		CheckoutFieldLabelMapService::GROUP_OTHER,
	);

	private const ADDRESS_GROUPS = array(
		CheckoutFieldLabelMapService::GROUP_BILLING,
		CheckoutFieldLabelMapService::GROUP_SHIPPING,
	);

	private CheckoutFieldLabelMapService $labelMap;

	public function __construct( CheckoutFieldLabelMapService $labelMap ) {
		$this->labelMap = $labelMap;
	}

	/**
	 * Primeiro documento válido. Um documento válido nas chaves que o MI lê sempre vence, na ordem
	 * em que ele lê (`_billing_cpf ?: _billing_cnpj`), sem passar pelo filtro nem olhar
	 * '_billing_persontype'. Fora delas, com '_billing_persontype' = 2 o CNPJ é procurado antes do CPF.
	 *
	 * @return array{type: string, value: string, key: string}|null type = BrazilianDocument::TYPE_*,
	 *                                                              value sem máscara, key = meta de origem.
	 */
	public function resolveDocument( \WC_Order $order ): ?array {
		$meta  = $this->metaByKey( $order );
		$known = $this->validDocuments( array_values( self::DOCUMENT_KEYS ), $meta );

		if ( $known !== array() ) {
			return $known[0];
		}

		$personType = $this->stringValue( $meta[ self::PERSON_TYPE_KEY ] ?? null );
		$candidates = $this->filterCandidates(
			array_merge(
				self::KNOWN_DOCUMENT_KEYS,
				$this->ownFieldKeys( self::FIELD_DOCUMENT, self::ADDRESS_GROUPS ),
				$this->nameCandidates( array_keys( $meta ), self::FIELD_DOCUMENT, self::DOCUMENT_GROUPS )
			),
			self::FIELD_DOCUMENT,
			$order
		);

		return $this->pickDocument( $this->validDocuments( $candidates, $meta ), $personType )
			?? $this->pickDocument(
				$this->validDocuments( $this->labelCandidates( self::FIELD_DOCUMENT, self::DOCUMENT_GROUPS, $candidates ), $meta ),
				$personType
			);
	}

	/**
	 * Número ou bairro do grupo pedido (só candidatos do mesmo grupo). Vale qualquer texto não vazio.
	 *
	 * @param string $group CheckoutFieldLabelMapService::GROUP_BILLING ou GROUP_SHIPPING.
	 * @param string $field self::FIELD_NUMBER ou self::FIELD_NEIGHBORHOOD.
	 */
	public function resolveAddressField( \WC_Order $order, string $group, string $field ): ?string {
		if ( ! in_array( $group, self::ADDRESS_GROUPS, true ) || ! in_array( $field, array( self::FIELD_NUMBER, self::FIELD_NEIGHBORHOOD ), true ) ) {
			throw new \InvalidArgumentException( "Unsupported buyer address field {$group}/{$field}." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$meta       = $this->metaByKey( $order );
		$candidates = $this->filterCandidates(
			array_merge(
				array( '_' . $group . '_' . $field ),
				$this->ownFieldKeys( $field, array( $group ) ),
				$this->nameCandidates( array_keys( $meta ), $field, array( $group ) )
			),
			$group . '_' . $field,
			$order
		);

		return $this->firstFilled( $candidates, $meta )
			?? $this->firstFilled( $this->labelCandidates( $field, array( $group ), $candidates ), $meta );
	}

	/**
	 * @param array<int, array{type: string, value: string, key: string}> $documents
	 * @return array{type: string, value: string, key: string}|null
	 */
	private function pickDocument( array $documents, string $personType ): ?array {
		$preferredType = $personType === self::PERSON_TYPE_CNPJ ? BrazilianDocument::TYPE_CNPJ : BrazilianDocument::TYPE_CPF;

		foreach ( $documents as $document ) {
			if ( $document['type'] === $preferredType ) {
				return $document;
			}
		}

		return $documents[0] ?? null;
	}

	/**
	 * @param string[]             $keys
	 * @param array<string, mixed> $meta
	 * @return array<int, array{type: string, value: string, key: string}>
	 */
	private function validDocuments( array $keys, array $meta ): array {
		$documents = array();

		foreach ( $keys as $key ) {
			$value = $this->stringValue( $meta[ $key ] ?? null );
			$type  = $value === '' ? null : BrazilianDocument::type( $value );

			if ( $type !== null ) {
				$documents[] = array(
					'type'  => $type,
					'value' => BrazilianDocument::normalize( $value ),
					'key'   => $key,
				);
			}
		}

		return $documents;
	}

	/**
	 * @param string[]             $keys
	 * @param array<string, mixed> $meta
	 */
	private function firstFilled( array $keys, array $meta ): ?string {
		foreach ( $keys as $key ) {
			$value = $this->stringValue( $meta[ $key ] ?? null );

			if ( $value !== '' ) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * @param string[] $groups
	 * @return string[]
	 */
	private function ownFieldKeys( string $field, array $groups ): array {
		return array_map(
			static fn( string $group ): string => '_wc_' . $group . '/' . self::OWN_FIELD_IDS[ $field ],
			$groups
		);
	}

	/**
	 * Metas cujo nome é o grupo ("billing_", "_shipping_", "_wc_billing/<namespace>/") seguido
	 * exatamente de um dos termos do campo, na ordem dos grupos.
	 *
	 * @param string[] $metaKeys
	 * @param string[] $groups
	 * @return string[]
	 */
	private function nameCandidates( array $metaKeys, string $field, array $groups ): array {
		$byGroup = array_fill_keys( $groups, array() );

		foreach ( $metaKeys as $key ) {
			$normalizedKey = strtolower( (string) $key );

			if (
				! preg_match( '#^_?(billing|shipping)[_-](.+)$#', $normalizedKey, $matches )
				&& ! preg_match( '#^_wc_(billing|shipping|other)/[^/]+/(.+)$#', $normalizedKey, $matches )
			) {
				continue;
			}

			if ( isset( $byGroup[ $matches[1] ] ) && in_array( str_replace( '-', '_', $matches[2] ), self::NAME_TERMS[ $field ], true ) ) {
				$byGroup[ $matches[1] ][] = (string) $key;
			}
		}

		return array_merge( ...array_values( $byGroup ) );
	}

	/**
	 * @param string[] $groups
	 * @param string[] $alreadyTried
	 * @return string[]
	 */
	private function labelCandidates( string $field, array $groups, array $alreadyTried ): array {
		$byGroup = array_fill_keys( $groups, array() );

		foreach ( $this->labelMap->getFields() as $checkoutField ) {
			if (
				! isset( $byGroup[ $checkoutField['group'] ] )
				|| in_array( $checkoutField['key'], $alreadyTried, true )
				|| ! $this->labelMatches( $field, $checkoutField['label'] )
				|| $this->isExcluded( $field, $checkoutField['label'] )
			) {
				continue;
			}

			$byGroup[ $checkoutField['group'] ][] = $checkoutField['key'];
		}

		return array_values( array_unique( array_merge( ...array_values( $byGroup ) ) ) );
	}

	private function labelMatches( string $field, string $label ): bool {
		$words = preg_split( '/[^a-z0-9]+/', $this->normalizeText( $label ), -1, PREG_SPLIT_NO_EMPTY );
		$words = is_array( $words ) ? $words : array();

		if ( $field === self::FIELD_NUMBER ) {
			return array_intersect( $words, self::NUMBER_LABEL_TERMS ) !== array()
				&& array_diff( $words, self::NUMBER_LABEL_TERMS, self::NUMBER_LABEL_ADDRESS_WORDS ) === array();
		}

		return array_intersect( $words, self::LABEL_TERMS[ $field ] ) !== array();
	}

	/**
	 * Número e bairro também recusam termos de documento ("Número do documento").
	 */
	private function isExcluded( string $field, string $label ): bool {
		$terms = $field === self::FIELD_DOCUMENT
			? self::EXCLUDED_TERMS
			: array_merge( self::EXCLUDED_TERMS, self::LABEL_TERMS[ self::FIELD_DOCUMENT ] );

		$normalized = $this->normalizeText( $label );

		foreach ( $terms as $term ) {
			if ( strpos( $normalized, $term ) !== false ) {
				return true;
			}
		}

		return false;
	}

	private function normalizeText( string $text ): string {
		return strtolower( remove_accents( $text ) );
	}

	/**
	 * @param string[] $candidates
	 * @return string[]
	 */
	private function filterCandidates( array $candidates, string $field, \WC_Order $order ): array {
		$filtered = apply_filters( self::FILTER, array_values( array_unique( $candidates ) ), $field, $order );

		if ( ! is_array( $filtered ) ) {
			return array_values( array_unique( $candidates ) );
		}

		return array_values(
			array_unique(
				array_filter(
					$filtered,
					static fn( $key ): bool => is_string( $key ) && $key !== ''
				)
			)
		);
	}

	/**
	 * Primeiro valor de cada meta do pedido. Metas repetidas ficam com o primeiro, como o MI lê.
	 *
	 * @return array<string, mixed>
	 */
	private function metaByKey( \WC_Order $order ): array {
		$meta = array();

		foreach ( $order->get_meta_data() as $entry ) {
			$key = is_object( $entry ) ? ( $entry->key ?? null ) : null;

			if ( is_string( $key ) && ! array_key_exists( $key, $meta ) ) {
				$meta[ $key ] = $entry->value ?? null;
			}
		}

		return $meta;
	}

	/**
	 * Metas gravadas como array/objeto por alguns plugins não são candidatas.
	 *
	 * @param mixed $value
	 */
	private function stringValue( $value ): string {
		return is_string( $value ) || is_int( $value ) || is_float( $value ) ? trim( (string) $value ) : '';
	}
}
