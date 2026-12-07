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

	protected function getEmailTitle(): string {
		return __( 'Melhor Envio: pedido enviado', 'melhor-envio-cotacao' );
	}

	protected function getEmailDescription(): string {
		return __( 'Enviado ao comprador quando o pedido é postado na transportadora, com o código de rastreio.', 'melhor-envio-cotacao' );
	}

	protected function isEnabledByDefault(): bool {
		return true;
	}

	public function get_default_subject() {
		return __( 'Seu pedido #{order_number} foi enviado!', 'melhor-envio-cotacao' );
	}

	public function get_default_heading() {
		return __( 'Seu pedido está a caminho', 'melhor-envio-cotacao' );
	}

	protected function getDefaultIntro(): string {
		return __( 'Olá, {customer_name}! Seu pedido #{order_number} foi postado e já está a caminho.', 'melhor-envio-cotacao' );
	}

	public function get_default_additional_content() {
		return __( 'Acompanhe a entrega pelo código de rastreio acima. Obrigado por comprar na {site_title}!', 'melhor-envio-cotacao' );
	}
}
