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
	public const PROBLEM_AT_META    = '_melhor_envio_problem_at';

	// Gravada no item de frete pelo método de envio do integrador (MelhorEnvioShippingService).
	private const CARRIER_ITEM_META = 'me_company_name';

	private const TRACKER_HOST = 'melhorrastreio.com.br';
	private const TRACKER_URL  = 'https://melhorrastreio.com.br/rastreio/';

	public function getTrackingCode( \WC_Order $order ): string {
		return trim( (string) $order->get_meta( self::TRACKING_CODE_META, true ) );
	}

	/**
	 * Link do Melhor Rastreio. Pedidos atualizados antes da correção do backend podem ter na meta a
	 * URL de impressão da etiqueta: qualquer link que não seja http(s) do Melhor Rastreio é trocado
	 * pelo montado a partir do código.
	 */
	public function getTrackingUrl( \WC_Order $order ): string {
		$url    = trim( (string) $order->get_meta( self::TRACKING_URL_META, true ) );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$isHttp = in_array( $scheme, array( 'https', 'http' ), true );

		if ( $isHttp && ( $host === self::TRACKER_HOST || substr( $host, -strlen( '.' . self::TRACKER_HOST ) ) === '.' . self::TRACKER_HOST ) ) {
			return $url;
		}

		$code = $this->getTrackingCode( $order );

		return $code !== '' ? self::TRACKER_URL . rawurlencode( $code ) : '';
	}

	/**
	 * @return array{tracking_code: string, tracking_url: string, carrier: string, event: string, posted_at: string, delivered_at: string}
	 */
	public function build( \WC_Order $order, string $event ): array {
		return array(
			'tracking_code' => $this->getTrackingCode( $order ),
			'tracking_url'  => $this->getTrackingUrl( $order ),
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
