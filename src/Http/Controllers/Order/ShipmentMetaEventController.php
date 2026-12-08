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
 * Postado vem do código de rastreio e entregue de `_melhor_envio_delivered_at`. Problema na
 * entrega não grava meta e só dispara pela rota send_email.
 */
final class ShipmentMetaEventController implements ControllerInterface {

	private const META_PREFIX = '_melhor_envio_';

	private ShipmentEventService $events;

	private ShipmentOrderData $orderData;

	public function __construct( ShipmentEventService $events, ShipmentOrderData $orderData ) {
		$this->events    = $events;
		$this->orderData = $orderData;
	}

	public function register(): void {
		if ( ! PluginModeService::isIntegradorMode() ) {
			return;
		}

		add_action( 'woocommerce_rest_insert_shop_order_object', array( $this, 'onOrderSaved' ), 10, 2 );
	}

	/**
	 * @param mixed $order
	 * @param mixed $request
	 */
	public function onOrderSaved( $order, $request ): void {
		if ( ! $order instanceof \WC_Order || ! $this->writesShipmentMeta( $request ) ) {
			return;
		}

		if ( $this->orderData->getTrackingCode( $order ) !== '' ) {
			$this->events->notify( $order, 'posted' );
		}

		if ( trim( (string) $order->get_meta( ShipmentOrderData::DELIVERED_AT_META, true ) ) !== '' ) {
			$this->events->notify( $order, 'delivered' );
		}
	}

	/**
	 * @param mixed $request
	 */
	private function writesShipmentMeta( $request ): bool {
		if ( ! $request instanceof \WP_REST_Request ) {
			return false;
		}

		$metaData = $request->get_param( 'meta_data' );

		foreach ( is_array( $metaData ) ? $metaData : array() as $meta ) {
			if ( is_array( $meta ) && strpos( (string) ( $meta['key'] ?? '' ), self::META_PREFIX ) === 0 ) {
				return true;
			}
		}

		return false;
	}
}
