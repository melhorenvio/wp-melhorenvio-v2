<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Shipment;

/**
 * Dados do rastreio exibidos ao comprador no pedido (Minha conta > Ver pedido e Rastrear pedido).
 * Lê só o que já está salvo no pedido: não consulta API nem grava nada.
 */
final class OrderTrackingViewData {

	private const HIDDEN_ORDER_STATUSES = array( 'on-hold', 'cancelled', 'refunded' );

	private const PENDING_ORDER_STATUS = 'processing';

	private const PICKUP_METHOD_IDS = array( 'local_pickup', 'pickup_location' );

	// WooCommerce Shipment Tracking e Advanced Shipment Tracking exibem os itens de _wc_shipment_tracking_items.
	private const TRACKING_PLUGIN_FUNCTIONS = array( 'wc_st_add_tracking_number', 'ast_get_tracking_items', 'ast_insert_tracking_number' );

	private const TRACKING_PLUGIN_CLASSES = array( 'WC_Advanced_Shipment_Tracking_Actions' );

	private ShipmentEventRegistry $registry;

	private ShipmentOrderData $orderData;

	public function __construct( ShipmentEventRegistry $registry, ShipmentOrderData $orderData ) {
		$this->registry  = $registry;
		$this->orderData = $orderData;
	}

	/**
	 * Uma lista de envios (hoje um por pedido, com o código atual) ou "aguardando postagem".
	 *
	 * @return array{shipments: list<array{tracking_code: string, tracking_url: string, carrier: string, status: string, status_label: string, posted_at: string, delivered_at: string, problem_at: string}>, is_pending: bool}|null
	 *         null quando não há nada a mostrar.
	 */
	public function build( \WC_Order $order ): ?array {
		$trackingCode = $this->orderData->getTrackingCode( $order );
		$status       = $this->resolveStatus( $order, $trackingCode );

		if ( $trackingCode === '' && $status === '' ) {
			return $this->isAwaitingPosting( $order )
				? array(
					'shipments'  => array(),
					'is_pending' => true,
				)
				: null;
		}

		$shipment = $this->orderData->build( $order, $status );

		return array(
			'shipments'  => array(
				array(
					'tracking_code' => $shipment['tracking_code'],
					'tracking_url'  => $shipment['tracking_url'],
					'carrier'       => $shipment['carrier'],
					'status'        => $status,
					'status_label'  => $this->registry->statusLabel( $status ),
					'posted_at'     => $this->formatDate( $shipment['posted_at'] ),
					'delivered_at'  => $this->formatDate( $shipment['delivered_at'] ),
					'problem_at'    => $this->formatDate( $this->meta( $order, ShipmentOrderData::PROBLEM_AT_META ) ),
				),
			),
			'is_pending' => false,
		);
	}

	/**
	 * Decisão padrão de exibição, antes do filtro melhor_envio_order_tracking_display. Com plugin de
	 * rastreio ativo, esconde só quando ele já tem o código atual para exibir.
	 */
	public function isDisplayedByDefault( \WC_Order $order ): bool {
		if ( in_array( $order->get_status(), self::HIDDEN_ORDER_STATUSES, true ) ) {
			return false;
		}

		return ! ( $this->hasTrackingPlugin() && $this->hasTrackingItemFor( $order, $this->orderData->getTrackingCode( $order ) ) );
	}

	/**
	 * Pedidos gravados antes da meta de status (< 3.1.0) têm a situação deduzida das datas.
	 */
	private function resolveStatus( \WC_Order $order, string $trackingCode ): string {
		$status = $this->meta( $order, ShipmentEventService::SHIPMENT_STATUS_META );

		if ( $this->registry->has( $status ) ) {
			return $status;
		}

		if ( $this->meta( $order, ShipmentOrderData::DELIVERED_AT_META ) !== '' ) {
			return 'delivered';
		}

		if ( $this->meta( $order, ShipmentOrderData::PROBLEM_AT_META ) !== '' ) {
			return 'problem';
		}

		return $trackingCode !== '' || $this->meta( $order, ShipmentOrderData::POSTED_AT_META ) !== '' ? 'posted' : '';
	}

	private function isAwaitingPosting( \WC_Order $order ): bool {
		return $order->get_status() === self::PENDING_ORDER_STATUS
			&& $this->hasPhysicalShipping( $order )
			&& ! $this->hasOtherProviderTracking( $order );
	}

	private function hasPhysicalShipping( \WC_Order $order ): bool {
		foreach ( $order->get_shipping_methods() as $shippingItem ) {
			if ( ! in_array( $shippingItem->get_method_id(), self::PICKUP_METHOD_IDS, true ) ) {
				return true;
			}
		}

		return false;
	}

	private function hasOtherProviderTracking( \WC_Order $order ): bool {
		foreach ( $this->trackingItems( $order ) as $item ) {
			if ( ( $item['custom_tracking_provider'] ?? '' ) !== ShipmentEventService::TRACKING_PROVIDER ) {
				return true;
			}
		}

		return false;
	}

	private function hasTrackingItemFor( \WC_Order $order, string $trackingCode ): bool {
		if ( $trackingCode === '' ) {
			return false;
		}

		foreach ( $this->trackingItems( $order ) as $item ) {
			if ( trim( (string) ( $item['tracking_number'] ?? '' ) ) === $trackingCode ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<int|string, array<string, mixed>>
	 */
	private function trackingItems( \WC_Order $order ): array {
		$items = $order->get_meta( ShipmentEventService::TRACKING_ITEMS_META, true );

		return is_array( $items ) ? array_filter( $items, 'is_array' ) : array();
	}

	private function hasTrackingPlugin(): bool {
		foreach ( self::TRACKING_PLUGIN_FUNCTIONS as $function ) {
			if ( function_exists( $function ) ) {
				return true;
			}
		}

		foreach ( self::TRACKING_PLUGIN_CLASSES as $class ) {
			if ( class_exists( $class, false ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Só a data, no formato da loja e no fuso da loja. A meta vem em ISO 8601 com fuso ou em
	 * "Y-m-d H:i:s" (lida no fuso da loja); valor que não é data vira ''.
	 */
	private function formatDate( string $value ): string {
		$value = trim( $value );

		if ( $value === '' ) {
			return '';
		}

		$timezone = $this->storeTimezone();

		try {
			$date = new \WC_DateTime( $value, $timezone );
		} catch ( \Exception $exception ) {
			return '';
		}

		$date->setTimezone( $timezone );

		return (string) wc_format_datetime( $date );
	}

	/**
	 * wp_timezone() só existe a partir do WordPress 5.3.
	 */
	private function storeTimezone(): \DateTimeZone {
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( wc_timezone_string() );
	}

	private function meta( \WC_Order $order, string $key ): string {
		return trim( (string) $order->get_meta( $key, true ) );
	}
}
