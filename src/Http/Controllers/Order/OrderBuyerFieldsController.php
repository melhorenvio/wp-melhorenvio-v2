<?php

declare(strict_types=1);

namespace MelhorEnvio\Http\Controllers\Order;

use MelhorEnvio\Http\Controllers\Contracts\ControllerInterface;
use MelhorEnvio\Services\Order\BuyerFieldsResolverService;
use MelhorEnvio\Services\Order\CheckoutFieldLabelMapService;
use MelhorEnvio\Support\BrazilianDocument;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Completa no meta_data da resposta REST do pedido o documento, o número e o bairro do comprador
 * nas chaves que o Melhor Integrador lê, quando o plugin de checkout gravou em outro lugar.
 */
final class OrderBuyerFieldsController implements ControllerInterface {

	private const ADDRESS_FIELDS = array(
		array( CheckoutFieldLabelMapService::GROUP_SHIPPING, BuyerFieldsResolverService::FIELD_NUMBER ),
		array( CheckoutFieldLabelMapService::GROUP_SHIPPING, BuyerFieldsResolverService::FIELD_NEIGHBORHOOD ),
		array( CheckoutFieldLabelMapService::GROUP_BILLING, BuyerFieldsResolverService::FIELD_NUMBER ),
		array( CheckoutFieldLabelMapService::GROUP_BILLING, BuyerFieldsResolverService::FIELD_NEIGHBORHOOD ),
	);

	private BuyerFieldsResolverService $resolver;

	public function __construct( BuyerFieldsResolverService $resolver ) {
		$this->resolver = $resolver;
	}

	public function register(): void {
		add_filter( 'woocommerce_rest_prepare_shop_order_object', array( $this, 'fillBuyerFields' ), 10, 2 );
	}

	/**
	 * Só em memória, como o OrderMetaBackfillController: gravar no pedido durante a leitura
	 * dispararia order.updated e o MI releria o pedido.
	 */
	public function fillBuyerFields( \WP_REST_Response $response, \WC_Order $order ): \WP_REST_Response {
		$data = $response->get_data();

		if ( ! is_array( $data ) || ! is_array( $data['meta_data'] ?? null ) ) {
			return $response;
		}

		$metaData     = $data['meta_data'];
		$replacements = array_merge(
			$this->documentReplacements( $metaData, $order ),
			$this->addressReplacements( $metaData, $order )
		);

		if ( $replacements === array() ) {
			return $response;
		}

		$data['meta_data'] = $this->replaceMeta( $metaData, $replacements );
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Nada muda quando o MI já lê o documento encontrado (`_billing_cpf ?: _billing_cnpj`).
	 * Se o documento veio da própria chave de destino, o valor original fica como está.
	 *
	 * @param array<int, mixed> $metaData
	 * @return array<string, string>
	 */
	private function documentReplacements( array $metaData, \WC_Order $order ): array {
		$document = $this->resolver->resolveDocument( $order );

		if ( $document === null ) {
			return array();
		}

		$cpfKey  = BuyerFieldsResolverService::DOCUMENT_KEYS[ BrazilianDocument::TYPE_CPF ];
		$cnpjKey = BuyerFieldsResolverService::DOCUMENT_KEYS[ BrazilianDocument::TYPE_CNPJ ];

		$keyReadByIntegrador = $this->metaValue( $metaData, $cpfKey ) !== '' ? $cpfKey : $cnpjKey;

		if ( $document['key'] === $keyReadByIntegrador ) {
			return array();
		}

		$isCnpj       = $document['type'] === BrazilianDocument::TYPE_CNPJ;
		$replacements = array(
			$cpfKey                                     => $isCnpj ? '' : $document['value'],
			$cnpjKey                                    => $isCnpj ? $document['value'] : '',
			BuyerFieldsResolverService::PERSON_TYPE_KEY => $isCnpj ? BuyerFieldsResolverService::PERSON_TYPE_CNPJ : BuyerFieldsResolverService::PERSON_TYPE_CPF,
		);

		unset( $replacements[ $document['key'] ] );

		return $replacements;
	}

	/**
	 * Chave de destino já preenchida nunca é trocada.
	 *
	 * @param array<int, mixed> $metaData
	 * @return array<string, string>
	 */
	private function addressReplacements( array $metaData, \WC_Order $order ): array {
		$replacements = array();

		foreach ( self::ADDRESS_FIELDS as list( $group, $field ) ) {
			$key = '_' . $group . '_' . $field;

			if ( trim( $this->metaValue( $metaData, $key ) ) !== '' ) {
				continue;
			}

			$value = $this->resolver->resolveAddressField( $order, $group, $field );

			if ( $value !== null ) {
				$replacements[ $key ] = $value;
			}
		}

		return $replacements;
	}

	/**
	 * Valor da primeira entrada com a chave, como o MI lê; '' quando não existe ou não é texto.
	 *
	 * @param array<int, mixed> $metaData
	 */
	private function metaValue( array $metaData, string $key ): string {
		foreach ( $metaData as $meta ) {
			if ( $this->metaKey( $meta ) === $key ) {
				$value = is_array( $meta ) ? ( $meta['value'] ?? null ) : ( $meta->value ?? null );

				return is_string( $value ) || is_int( $value ) || is_float( $value ) ? (string) $value : '';
			}
		}

		return '';
	}

	/**
	 * Tira as entradas existentes das chaves trocadas para o MI não ler a antiga (ele usa a primeira).
	 *
	 * @param array<int, mixed>     $metaData
	 * @param array<string, string> $replacements
	 * @return array<int, mixed>
	 */
	private function replaceMeta( array $metaData, array $replacements ): array {
		$kept = array_values(
			array_filter(
				$metaData,
				fn( $meta ): bool => ! array_key_exists( (string) $this->metaKey( $meta ), $replacements )
			)
		);

		foreach ( $replacements as $key => $value ) {
			$kept[] = array(
				'id'    => 0,
				'key'   => $key,
				'value' => $value,
			);
		}

		return $kept;
	}

	/**
	 * Entradas chegam como WC_Meta_Data ou, depois de outros filtros, como array.
	 *
	 * @param mixed $meta
	 */
	private function metaKey( $meta ): ?string {
		$key = is_array( $meta ) ? ( $meta['key'] ?? null ) : ( is_object( $meta ) ? ( $meta->key ?? null ) : null );

		return is_string( $key ) ? $key : null;
	}
}
