<?php

declare(strict_types=1);

namespace MelhorEnvio\Http\Controllers\Frontend;

use MelhorEnvio\Http\Controllers\Contracts\ControllerInterface;
use MelhorEnvio\Services\Admin\PluginModeService;
use MelhorEnvio\Services\Shipment\OrderTrackingViewData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rastreio do envio no pedido do comprador: Minha conta > Ver pedido e a página "Rastrear pedido"
 * ([woocommerce_order_tracking]), que disparam woocommerce_view_order depois de o WC validar o
 * acesso ao pedido. Sai antes da tabela de detalhes do pedido (woocommerce_order_details_table, 10).
 *
 * Template em templates/order/, sobrescrevível pelo tema em
 * yourtheme/woocommerce/order/melhor-envio-tracking.php.
 */
final class OrderTrackingController implements ControllerInterface {

	public const TEMPLATE = 'order/melhor-envio-tracking.php';

	private OrderTrackingViewData $viewData;

	public function __construct( OrderTrackingViewData $viewData ) {
		$this->viewData = $viewData;
	}

	public function register(): void {
		if ( ! PluginModeService::isIntegradorMode() ) {
			return;
		}

		add_action( 'woocommerce_view_order', array( $this, 'render' ), 5 );
	}

	/**
	 * @param mixed $orderId
	 */
	public function render( $orderId ): void {
		$order = is_numeric( $orderId ) ? wc_get_order( (int) $orderId ) : null;

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$data = $this->viewData->build( $order );

		if ( $data === null ) {
			return;
		}

		/**
		 * Exibe o rastreio do envio no pedido do comprador.
		 *
		 * @param bool     $show  Padrão: false com pedido em on-hold, cancelled ou refunded, ou com o
		 *                        WooCommerce Shipment Tracking / Advanced Shipment Tracking ativo e o
		 *                        código atual em _wc_shipment_tracking_items.
		 * @param WC_Order $order
		 * @param array    $data  { @type array[] $shipments, @type bool $is_pending }
		 */
		if ( ! apply_filters( 'melhor_envio_order_tracking_display', $this->viewData->isDisplayedByDefault( $order ), $order, $data ) ) {
			return;
		}

		wc_get_template(
			self::TEMPLATE,
			array(
				'order'      => $order,
				'shipments'  => $data['shipments'],
				'is_pending' => $data['is_pending'],
			),
			'',
			dirname( __DIR__, 4 ) . '/templates/'
		);
	}
}
