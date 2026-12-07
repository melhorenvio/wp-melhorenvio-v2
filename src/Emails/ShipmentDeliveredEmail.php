<?php

declare(strict_types=1);

namespace MelhorEnvio\Emails;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pedido entregue. Desabilitado por padrão: a entrega também conclui o pedido e o WC
 * já envia o e-mail "Pedido concluído".
 */
final class ShipmentDeliveredEmail extends AbstractShipmentEmail {

	public function getEvent(): string {
		return 'delivered';
	}

	protected function getEmailTitle(): string {
		return __( 'Melhor Envio: pedido entregue', 'melhor-envio-cotacao' );
	}

	protected function getEmailDescription(): string {
		return __( 'Enviado ao comprador quando a transportadora confirma a entrega do pedido. Atenção: a entrega também conclui o pedido, que já dispara o e-mail "Pedido concluído" do WooCommerce.', 'melhor-envio-cotacao' );
	}

	protected function isEnabledByDefault(): bool {
		return false;
	}

	public function get_default_subject() {
		return __( 'Seu pedido #{order_number} foi entregue', 'melhor-envio-cotacao' );
	}

	public function get_default_heading() {
		return __( 'Pedido entregue', 'melhor-envio-cotacao' );
	}

	protected function getDefaultIntro(): string {
		return __( 'Olá, {customer_name}! A transportadora confirmou a entrega do seu pedido #{order_number}.', 'melhor-envio-cotacao' );
	}

	public function get_default_additional_content() {
		return __( 'Esperamos que goste! Obrigado por comprar na {site_title}.', 'melhor-envio-cotacao' );
	}
}
