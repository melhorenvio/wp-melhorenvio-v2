<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Shipment;

/**
 * Lê os dados de envio que o backend (tray-native) grava no pedido via REST WC.
 * Essas metas são somente leitura para o plugin.
 */
final class ShipmentOrderData {

	public const TRACKING_CODE_META = '_melhor_envio_tracking_code';
	public const TRACKING_URL_META  = '_melhor_envio_tracking_url';
	public const POSTED_AT_META     = '_melhor_envio_posted_at';
	public const DELIVERED_AT_META  = '_melhor_envio_delivered_at';

	// Gravada no item de frete pelo método de envio do integrador (MelhorEnvioShippingService).
	private const CARRIER_ITEM_META = 'me_company_name';

	public function getTrackingCode( \WC_Order $order ): string {
		return trim( (string) $order->get_meta( self::TRACKING_CODE_META, true ) );
	}

	/**
	 * @return array{tracking_code: string, tracking_url: string, carrier: string, event: string, posted_at: string, delivered_at: string}
	 */
	public function build( \WC_Order $order, string $event ): array {
		return array(
			'tracking_code' => $this->getTrackingCode( $order ),
			'tracking_url'  => (string) $order->get_meta( self::TRACKING_URL_META, true ),
			'carrier'       => $this->getCarrier( $order ),
			'event'         => $event,
			'posted_at'     => (string) $order->get_meta( self::POSTED_AT_META, true ),
			'delivered_at'  => (string) $order->get_meta( self::DELIVERED_AT_META, true ),
		);
	}

	private function getCarrier( \WC_Order $order ): string {
		foreach ( $order->get_shipping_methods() as $shippingItem ) {
			$carrier = trim( (string) $shippingItem->get_meta( self::CARRIER_ITEM_META, true ) );

			if ( $carrier !== '' ) {
				return $carrier;
			}
		}

		return '';
	}
}
