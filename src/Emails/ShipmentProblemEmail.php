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

	protected function isEnabledByDefault(): bool {
		return false;
	}

	protected function getTexts(): array {
		return array(
			'title'              => __( 'Melhor Envio: problema na entrega', 'melhor-envio-cotacao' ),
			'description'        => __( 'Enviado ao comprador quando a transportadora registra um problema na entrega do pedido.', 'melhor-envio-cotacao' ),
			'subject'            => __( 'Atualização sobre a entrega do pedido #{order_number}', 'melhor-envio-cotacao' ),
			'heading'            => __( 'Houve um problema na entrega', 'melhor-envio-cotacao' ),
			'intro'              => __( 'Olá, {customer_name}. A transportadora registrou um problema na entrega do seu pedido #{order_number}. Estamos acompanhando e, se necessário, entraremos em contato.', 'melhor-envio-cotacao' ),
			'additional_content' => __( 'Você pode acompanhar a situação pelo código de rastreio acima. Em caso de dúvidas, responda este e-mail.', 'melhor-envio-cotacao' ),
		);
	}
}
