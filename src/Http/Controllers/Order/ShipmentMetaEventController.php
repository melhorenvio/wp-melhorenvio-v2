<?php

declare(strict_types=1);

namespace MelhorEnvio\Http\Controllers\Order;

use MelhorEnvio\Http\Controllers\Contracts\ControllerInterface;
use MelhorEnvio\Services\Admin\PluginModeService;
use MelhorEnvio\Services\Shipment\ShipmentEventService;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dispara os hooks de envio quando o backend grava as metas `_melhor_envio_*` no pedido pela
 * REST do WooCommerce (`POST /wc/v3/orders/{id}`). Não depende da rota send_email: funciona
 * sem e-mail do comprador e em WooCommerce anterior a 9.8.
 *
 * O evento vem do que a escrita mudou, não do estado do pedido: uma escrita de entrega dispara
 * só "entregue", e regravar as mesmas metas (ERP que devolve o meta_data inteiro) não dispara
 * nada. As mudanças são lidas no pre_insert, antes do save, e o evento sai depois do save.
 */
final class ShipmentMetaEventController implements ControllerInterface {

	/**
	 * Meta que a escrita mudou → evento, na ordem de prioridade: uma escrita de entrega também
	 * regrava o código, mas dispara só "entregue".
	 */
	private const EVENT_BY_META = array(
		ShipmentOrderData::DELIVERED_AT_META  => 'delivered',
		ShipmentOrderData::PROBLEM_AT_META    => 'problem',
		ShipmentOrderData::TRACKING_CODE_META => 'posted',
	);

	private ShipmentEventService $events;

	/** @var array<int, string[]> Metas de envio alteradas por pedido na requisição atual. */
	private array $changedMeta = array();

	public function __construct( ShipmentEventService $events ) {
		$this->events = $events;
	}

	public function register(): void {
		if ( ! PluginModeService::isIntegradorMode() ) {
			return;
		}

		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this, 'captureChangedMeta' ) );
		add_action( 'woocommerce_rest_insert_shop_order_object', array( $this, 'onOrderSaved' ) );
	}

	/**
	 * Pedido sendo criado ainda não tem id: só atualizações entram.
	 *
	 * @param mixed $order
	 * @return mixed
	 */
	public function captureChangedMeta( $order ) {
		if ( ! $order instanceof \WC_Order || ! $order->get_id() ) {
			return $order;
		}

		$changed = array();

		foreach ( $order->get_meta_data() as $meta ) {
			if ( ! $meta instanceof \WC_Meta_Data || ! isset( self::EVENT_BY_META[ $meta->key ] ) ) {
				continue;
			}

			if ( empty( $meta->id ) || $meta->get_changes() !== array() ) {
				$changed[] = $meta->key;
			}
		}

		// Sobrescreve sempre: uma escrita anterior que não chegou ao save (WP_Error, batch) não
		// pode deixar mudança pendente para a próxima escrita do mesmo pedido.
		$this->changedMeta[ $order->get_id() ] = $changed;

		return $order;
	}

	/**
	 * @param mixed $order
	 */
	public function onOrderSaved( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$changed = $this->changedMeta[ $order->get_id() ] ?? array();
		unset( $this->changedMeta[ $order->get_id() ] );

		foreach ( self::EVENT_BY_META as $metaKey => $event ) {
			if ( in_array( $metaKey, $changed, true ) && $this->hasValue( $order, $metaKey ) ) {
				$this->events->notify( $order, $event );

				return;
			}
		}
	}

	private function hasValue( \WC_Order $order, string $key ): bool {
		return trim( (string) $order->get_meta( $key, true ) ) !== '';
	}
}
