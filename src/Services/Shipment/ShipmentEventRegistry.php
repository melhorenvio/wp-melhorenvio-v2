<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Shipment;

use MelhorEnvio\Emails\ShipmentDeliveredEmail;
use MelhorEnvio\Emails\ShipmentPostedEmail;
use MelhorEnvio\Emails\ShipmentProblemEmail;

/**
 * Catálogo dos eventos de envio notificados ao comprador. Cada evento tem um e-mail WC
 * (id = template_id aceito pela rota nativa `orders/{id}/actions/send_email`) e um rótulo.
 * Novo evento (ex.: in_transit, out_for_delivery) = nova classe de e-mail + entradas aqui.
 *
 * Só referencia as classes de e-mail via ::class (sem autoload): elas estendem WC_Email,
 * que só existe depois que WC()->mailer() é inicializado.
 */
final class ShipmentEventRegistry {

	public const TEMPLATE_ID_PREFIX = 'melhor_envio_shipment_';

	private const EMAIL_CLASSES = array(
		'posted'    => ShipmentPostedEmail::class,
		'delivered' => ShipmentDeliveredEmail::class,
		'problem'   => ShipmentProblemEmail::class,
	);

	/**
	 * @return string[]
	 */
	public function events(): array {
		return array_keys( self::EMAIL_CLASSES );
	}

	public function has( string $event ): bool {
		return isset( self::EMAIL_CLASSES[ $event ] );
	}

	public function templateId( string $event ): string {
		return self::TEMPLATE_ID_PREFIX . $event;
	}

	/**
	 * @return string[]
	 */
	public function templateIds(): array {
		return array_map( array( $this, 'templateId' ), $this->events() );
	}

	/**
	 * @param mixed $templateId
	 */
	public function eventFromTemplateId( $templateId ): ?string {
		if ( ! is_string( $templateId ) || strpos( $templateId, self::TEMPLATE_ID_PREFIX ) !== 0 ) {
			return null;
		}

		$event = substr( $templateId, strlen( self::TEMPLATE_ID_PREFIX ) );

		return $this->has( $event ) ? $event : null;
	}

	public function emailClass( string $event ): string {
		return self::EMAIL_CLASSES[ $event ];
	}

	/**
	 * Chave do e-mail em WC()->mailer()->emails (e nome aceito pelo filtro
	 * woocommerce_rest_order_actions_email_valid_template_classes). Sem barras invertidas:
	 * o WC usa strtolower( chave ) como `section` da tela de configurações do e-mail.
	 */
	public function emailKey( string $event ): string {
		$class = $this->emailClass( $event );

		return 'MelhorEnvio_' . substr( $class, (int) strrpos( $class, '\\' ) + 1 );
	}

	/**
	 * @return array<string, string> Chave do e-mail => classe.
	 */
	public function emailClasses(): array {
		$classes = array();

		foreach ( $this->events() as $event ) {
			$classes[ $this->emailKey( $event ) ] = $this->emailClass( $event );
		}

		return $classes;
	}

	public function statusLabel( string $event ): string {
		switch ( $event ) {
			case 'posted':
				return __( 'Postado', 'melhor-envio-cotacao' );
			case 'delivered':
				return __( 'Entregue', 'melhor-envio-cotacao' );
			case 'problem':
				return __( 'Problema na entrega', 'melhor-envio-cotacao' );
			default:
				return '';
		}
	}
}
