<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Shipment;

use MelhorEnvio\Emails\AbstractShipmentEmail;

/**
 * Processa um evento de envio (postado, entregue, problema...) de um pedido: deduplica e
 * envia o e-mail ao comprador. Independe de transporte: hoje é chamado pela rota nativa
 * `POST /wc/v3/orders/{id}/actions/send_email` (ShipmentEmailController).
 */
final class ShipmentEventService {

	public const NOTIFIED_EVENTS_META = '_melhor_envio_notified_events';

	private ShipmentEventRegistry $registry;

	public function __construct( ShipmentEventRegistry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * O e-mail só sai se estiver habilitado em WooCommerce > Configurações > E-mails,
	 * porque a rota do WC não checa isso.
	 *
	 * @return bool false quando o pedido não existe, o evento é desconhecido ou já foi notificado.
	 */
	public function handle( int $orderId, string $event ): bool {
		if ( ! $this->registry->has( $event ) ) {
			return false;
		}

		$order = wc_get_order( $orderId );

		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		$notifiedEvents = $this->getNotifiedEvents( $order );

		// Backend pode reenviar o mesmo evento (retries, re-sync de rastreio): notifica uma vez só.
		if ( in_array( $event, $notifiedEvents, true ) ) {
			return false;
		}

		// Marca antes de notificar: uma falha no envio não deve gerar notificação duplicada no retry.
		$notifiedEvents[] = $event;
		$order->update_meta_data( self::NOTIFIED_EVENTS_META, $notifiedEvents );

		// save_meta_data() em vez de save(): não dispara woocommerce_update_order (webhooks order.updated).
		$order->save_meta_data();

		$this->sendEmail( $order, $event );

		return true;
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

		if ( ! $email instanceof AbstractShipmentEmail || ! $email->is_enabled() ) {
			return;
		}

		$email->trigger( $order );
	}
}
