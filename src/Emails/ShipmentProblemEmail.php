<?php

declare(strict_types=1);

namespace MelhorEnvio\Emails;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Problema na entrega (ex.: destinatário ausente, endereço não localizado). Desabilitado por padrão.
 */
final class ShipmentProblemEmail extends AbstractShipmentEmail {

	public function getEvent(): string {
		return 'problem';
	}

	protected function getEmailTitle(): string {
		return __( 'Melhor Envio: problema na entrega', 'melhor-envio-cotacao' );
	}

	protected function getEmailDescription(): string {
		return __( 'Enviado ao comprador quando a transportadora registra um problema na entrega do pedido.', 'melhor-envio-cotacao' );
	}

	protected function isEnabledByDefault(): bool {
		return false;
	}

	public function get_default_subject() {
		return __( 'Atualização sobre a entrega do pedido #{order_number}', 'melhor-envio-cotacao' );
	}

	public function get_default_heading() {
		return __( 'Houve um problema na entrega', 'melhor-envio-cotacao' );
	}

	protected function getDefaultIntro(): string {
		return __( 'Olá, {customer_name}. A transportadora registrou um problema na entrega do seu pedido #{order_number}. Estamos acompanhando e, se necessário, entraremos em contato.', 'melhor-envio-cotacao' );
	}

	public function get_default_additional_content() {
		return __( 'Você pode acompanhar a situação pelo código de rastreio acima. Em caso de dúvidas, responda este e-mail.', 'melhor-envio-cotacao' );
	}
}
