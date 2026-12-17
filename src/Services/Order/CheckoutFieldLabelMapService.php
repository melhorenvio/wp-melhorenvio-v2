<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Order;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Campos de checkout registrados na loja (Blocks e clássico), com a meta do pedido onde cada um é
 * gravado. Montado uma vez por request: a listagem de pedidos da API reaproveita o mesmo mapa.
 */
final class CheckoutFieldLabelMapService {

	public const GROUP_BILLING  = 'billing';
	public const GROUP_SHIPPING = 'shipping';
	public const GROUP_OTHER    = 'other';

	/** @var array<int, array{key: string, group: string, label: string}>|null */
	private ?array $fields = null;

	/**
	 * @return array<int, array{key: string, group: string, label: string}>
	 */
	public function getFields(): array {
		if ( $this->fields === null ) {
			$this->fields = array_merge( $this->blocksFields(), $this->classicFields() );
		}

		return $this->fields;
	}

	/**
	 * Campos adicionais do Checkout Blocks: os de endereço vão para _wc_billing/ e _wc_shipping/,
	 * os de contato e de pedido para _wc_other/.
	 *
	 * @return array<int, array{key: string, group: string, label: string}>
	 */
	private function blocksFields(): array {
		if ( ! class_exists( Package::class ) || ! class_exists( CheckoutFields::class ) ) {
			return array();
		}

		try {
			$additionalFields = Package::container()->get( CheckoutFields::class )->get_additional_fields();
		} catch ( \Throwable $e ) {
			return array();
		}

		$fields = array();

		foreach ( is_array( $additionalFields ) ? $additionalFields : array() as $id => $field ) {
			$label = is_array( $field ) && is_string( $field['label'] ?? null ) ? $field['label'] : '';

			if ( ! is_string( $id ) || $label === '' ) {
				continue;
			}

			$groups = ( $field['location'] ?? '' ) === 'address'
				? array( self::GROUP_BILLING, self::GROUP_SHIPPING )
				: array( self::GROUP_OTHER );

			foreach ( $groups as $group ) {
				$fields[] = array(
					'key'   => '_wc_' . $group . '/' . $id,
					'group' => $group,
					'label' => $label,
				);
			}
		}

		return $fields;
	}

	/**
	 * Campos do checkout clássico. O WooCommerce grava os campos extras de billing/shipping como
	 * "_{nome}"; editores de campos às vezes gravam com o nome puro, então as duas chaves entram.
	 *
	 * @return array<int, array{key: string, group: string, label: string}>
	 */
	private function classicFields(): array {
		if ( ! function_exists( 'WC' ) ) {
			return array();
		}

		try {
			$woocommerce = WC();
			$checkout    = is_object( $woocommerce ) && is_callable( array( $woocommerce, 'checkout' ) ) ? $woocommerce->checkout() : null;
			$sections    = is_object( $checkout ) && is_callable( array( $checkout, 'get_checkout_fields' ) ) ? $checkout->get_checkout_fields() : array();
		} catch ( \Throwable $e ) {
			return array();
		}

		$fields = array();

		foreach ( array( 'billing' => self::GROUP_BILLING, 'shipping' => self::GROUP_SHIPPING, 'order' => self::GROUP_OTHER ) as $section => $group ) {
			$sectionFields = is_array( $sections ) && is_array( $sections[ $section ] ?? null ) ? $sections[ $section ] : array();

			foreach ( $sectionFields as $name => $field ) {
				$label = is_array( $field ) && is_string( $field['label'] ?? null ) ? $field['label'] : '';

				if ( ! is_string( $name ) || $name === '' || $label === '' ) {
					continue;
				}

				foreach ( array_unique( array( '_' . ltrim( $name, '_' ), $name ) ) as $key ) {
					$fields[] = array(
						'key'   => $key,
						'group' => $group,
						'label' => $label,
					);
				}
			}
		}

		return $fields;
	}
}
