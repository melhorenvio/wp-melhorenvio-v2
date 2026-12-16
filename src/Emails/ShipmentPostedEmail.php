<?php

declare(strict_types=1);

namespace MelhorEnvio\Emails;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pedido postado na transportadora. Habilitado por padrão.
 */
final class ShipmentPostedEmail extends AbstractShipmentEmail {

	public function getEvent(): string {
		return 'posted';
	}

	protected function isEnabledByDefault(): bool {
		return true;
	}

	protected function getTexts(): array {
		return array(
			'title'              => __( 'Melhor Envio: pedido enviado', 'melhor-envio-cotacao' ),
			'description'        => __( 'Enviado ao comprador quando o pedido é postado na transportadora, com o código de rastreio.', 'melhor-envio-cotacao' ),
			'subject'            => __( 'Seu pedido #{order_number} foi enviado!', 'melhor-envio-cotacao' ),
			'heading'            => __( 'Seu pedido está a caminho', 'melhor-envio-cotacao' ),
			'intro'              => __( 'Olá, {customer_name}! Seu pedido #{order_number} foi postado e já está a caminho.', 'melhor-envio-cotacao' ),
			'additional_content' => __( 'Acompanhe a entrega pelo código de rastreio acima. Obrigado por comprar na {site_title}!', 'melhor-envio-cotacao' ),
		);
	}
}
