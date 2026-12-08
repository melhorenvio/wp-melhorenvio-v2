<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Shipment;

use MelhorEnvio\Emails\AbstractShipmentEmail;
use MelhorEnvio\Services\Order\OrderMetaPersister;

/**
 * Processa um evento de envio (postado, entregue, problema...) de um pedido: deduplica e
 * envia o e-mail ao comprador. Independe de transporte: hoje é chamado pela rota nativa
 * `POST /wc/v3/orders/{id}/actions/send_email` (ShipmentEmailController).
 */
final class ShipmentEventService {

	public const NOTIFIED_EVENTS_META = '_melhor_envio_notified_events';

	private ShipmentEventRegistry $registry;

	private ShipmentOrderData $orderData;

	public function __construct( ShipmentEventRegistry $registry, ShipmentOrderData $orderData ) {
		$this->registry  = $registry;
		$this->orderData = $orderData;
	}

	/**
	 * Um e-mail por evento e código de rastreio: etiqueta nova (reenvio) com outro código avisa de novo.
	 */
	public function isNotified( \WC_Order $order, string $event ): bool {
		return in_array( $this->notificationKey( $order, $event ), $this->getNotifiedEvents( $order ), true );
	}

	/**
	 * @return bool false quando o pedido não existe, o evento é desconhecido ou já foi notificado.
	 */
	public function handle( int $orderId, string $event ): bool {
		$order = $this->findOrder( $orderId, $event );

		// Backend pode reenviar o mesmo evento (retries, re-sync de rastreio): notifica uma vez só.
		if ( $order === null || $this->isNotified( $order, $event ) ) {
			return false;
		}

		$notifiedEvents = $this->getNotifiedEvents( $order );

		// Marca antes de notificar: uma falha no envio não deve gerar notificação duplicada no retry.
		$notifiedEvents[] = $this->notificationKey( $order, $event );
		$order->update_meta_data( self::NOTIFIED_EVENTS_META, $notifiedEvents );

		OrderMetaPersister::saveWithoutTouchingOrder( $order );

		$this->sendEmail( $order, $event );

		return true;
	}

	private function findOrder( int $orderId, string $event ): ?\WC_Order {
		if ( ! $this->registry->has( $event ) ) {
			return null;
		}

		$order = wc_get_order( $orderId );

		return $order instanceof \WC_Order ? $order : null;
	}

	private function notificationKey( \WC_Order $order, string $event ): string {
		return $event . ':' . $this->orderData->getTrackingCode( $order );
	}

	/**
	 * @return string[]
	 */
	private function getNotifiedEvents( \WC_Order $order ): array {
		$events = $order->get_meta( self::NOTIFIED_EVENTS_META, true );

		return is_array( $events ) ? array_values( array_filter( $events, 'is_string' ) ) : array();
	}

	private function sendEmail( \WC_Order $order, string $event ): void {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}

		$emails = WC()->mailer()->get_emails();
		$email  = $emails[ $this->registry->emailKey( $event ) ] ?? null;

		if ( ! $email instanceof AbstractShipmentEmail ) {
			return;
		}

		$email->trigger( $order );
	}
}
