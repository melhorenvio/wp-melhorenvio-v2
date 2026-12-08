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

	protected function isEnabledByDefault(): bool {
		return false;
	}

	protected function getTexts(): array {
		return array(
			'title'              => __( 'Melhor Envio: pedido entregue', 'melhor-envio-cotacao' ),
			'description'        => __( 'Enviado ao comprador quando a transportadora confirma a entrega do pedido. Atenção: a entrega também conclui o pedido, que já dispara o e-mail "Pedido concluído" do WooCommerce.', 'melhor-envio-cotacao' ),
			'subject'            => __( 'Seu pedido #{order_number} foi entregue', 'melhor-envio-cotacao' ),
			'heading'            => __( 'Pedido entregue', 'melhor-envio-cotacao' ),
			'intro'              => __( 'Olá, {customer_name}! A transportadora confirmou a entrega do seu pedido #{order_number}.', 'melhor-envio-cotacao' ),
			'additional_content' => __( 'Esperamos que goste! Obrigado por comprar na {site_title}.', 'melhor-envio-cotacao' ),
		);
	}
}
