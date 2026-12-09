<?php

declare(strict_types=1);

namespace MelhorEnvio\Http\Controllers\Order;

use MelhorEnvio\Emails\AbstractShipmentEmail;
use MelhorEnvio\Http\Controllers\Contracts\ControllerInterface;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentEventService;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notificação de eventos de envio ao comprador. O backend do Melhor Envio chama a rota nativa
 * do WC (>= 9.8) `POST /wc/v3/orders/{id}/actions/send_email` com `template_id` igual ao id
 * de um dos nossos e-mails (melhor_envio_shipment_posted...); o WC valida o template via
 * filtro e delega o envio ao action woocommerce_rest_order_actions_email_send.
 */
final class ShipmentEmailController implements ControllerInterface {

	private ShipmentEventRegistry $registry;

	private ShipmentOrderData $orderData;

	private ShipmentEventService $events;

	public function __construct( ShipmentEventRegistry $registry, ShipmentOrderData $orderData, ShipmentEventService $events ) {
		$this->registry  = $registry;
		$this->orderData = $orderData;
		$this->events    = $events;
	}

	public function register(): void {
		add_filter( 'woocommerce_email_classes', array( $this, 'registerEmailClasses' ) );
		add_filter( 'woocommerce_rest_order_actions_email_valid_template_classes', array( $this, 'addValidTemplateClasses' ), 10, 2 );
		add_action( 'woocommerce_rest_order_actions_email_send', array( $this, 'sendShipmentEmail' ), 10, 2 );
	}

	/**
	 * Roda dentro de WC_Emails::init(), quando WC_Email já foi carregado.
	 *
	 * @param array<string, \WC_Email> $emails
	 * @return array<string, \WC_Email>
	 */
	public function registerEmailClasses( $emails ): array {
		$emails = is_array( $emails ) ? $emails : array();

		if ( ! class_exists( 'WC_Email' ) ) {
			return $emails;
		}

		foreach ( $this->registry->emailClasses() as $key => $class ) {
			$emails[ $key ] = new $class();
		}

		return $emails;
	}

	/**
	 * Só libera nosso template se o pedido tem código de rastreio, o e-mail está ligado e o evento
	 * ainda não foi enviado com esse código. Fora disso a rota responde 400: sem a nota "Email
	 * template ... sent" do WooCommerce para um e-mail que não sai, e sem marcar o evento (ligar o
	 * e-mail depois vale para os próximos eventos).
	 *
	 * @param string[] $classes
	 * @param mixed    $order
	 * @return string[]
	 */
	public function addValidTemplateClasses( $classes, $order ): array {
		$classes = is_array( $classes ) ? $classes : array();

		if ( ! $order instanceof \WC_Order || $this->orderData->getTrackingCode( $order ) === '' || ! function_exists( 'WC' ) ) {
			return $classes;
		}

		$emails = WC()->mailer()->get_emails();

		foreach ( $this->registry->events() as $event ) {
			$key   = $this->registry->emailKey( $event );
			$email = $emails[ $key ] ?? null;

			if ( $email instanceof AbstractShipmentEmail && $email->is_enabled() && ! $this->events->isNotified( $order, $event ) ) {
				$classes[] = $key;
			}
		}

		return $classes;
	}

	/**
	 * @param mixed $orderId
	 * @param mixed $templateId
	 */
	public function sendShipmentEmail( $orderId, $templateId ): void {
		$event = $this->registry->eventFromTemplateId( $templateId );

		if ( $event === null ) {
			return;
		}

		$this->events->handle( (int) $orderId, $event );
	}
}
