<?php

declare(strict_types=1);

namespace MelhorEnvio\Emails;

use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * E-mail ao comprador sobre um evento de envio do pedido, configurável em
 * WooCommerce > Configurações > E-mails. Só pode ser carregado depois do WC_Email
 * (instanciado no filtro woocommerce_email_classes, ver ShipmentEmailController).
 *
 * Templates em templates/emails/, sobrescrevíveis pelo tema em
 * yourtheme/woocommerce/emails/melhor-envio-shipment.php (e plain/).
 */
abstract class AbstractShipmentEmail extends \WC_Email {

	public const TEMPLATE_HTML  = 'emails/melhor-envio-shipment.php';
	public const TEMPLATE_PLAIN = 'emails/plain/melhor-envio-shipment.php';

	/** @var array<string, string> Dados do envio do pedido atual (ShipmentOrderData::build). */
	protected array $shipment = array();

	public function __construct() {
		$registry = new ShipmentEventRegistry();

		$this->id             = $registry->templateId( $this->getEvent() );
		$this->customer_email = true;
		$this->title          = $this->getText( 'title' );
		$this->description    = $this->getText( 'description' );
		$this->template_html  = self::TEMPLATE_HTML;
		$this->template_plain = self::TEMPLATE_PLAIN;
		$this->template_base  = dirname( __DIR__, 2 ) . '/templates/';
		$this->placeholders   = array(
			'{order_date}'      => '',
			'{order_number}'    => '',
			'{customer_name}'   => '',
			'{tracking_code}'   => '',
			'{tracking_url}'    => '',
			'{carrier}'         => '',
			'{shipment_status}' => $registry->statusLabel( $this->getEvent() ),
		);

		// Agrupamento da tela de e-mails (WC 9.8+); propriedade não existe em versões antigas.
		if ( property_exists( $this, 'email_group' ) ) {
			$this->email_group = 'order-updates';
		}

		parent::__construct();
	}

	/**
	 * Slug do evento (posted, delivered, problem...).
	 */
	abstract public function getEvent(): string;

	abstract protected function isEnabledByDefault(): bool;

	/**
	 * Textos padrão do e-mail: title e description (tela de configurações), subject, heading,
	 * intro (parágrafo de abertura) e additional_content. Aceitam placeholders, menos os dois
	 * primeiros.
	 *
	 * @return array{title: string, description: string, subject: string, heading: string, intro: string, additional_content: string}
	 */
	abstract protected function getTexts(): array;

	public function get_default_subject() {
		return $this->getText( 'subject' );
	}

	public function get_default_heading() {
		return $this->getText( 'heading' );
	}

	public function get_default_additional_content() {
		return $this->getText( 'additional_content' );
	}

	private function getText( string $key ): string {
		return $this->getTexts()[ $key ] ?? '';
	}

	public function init_form_fields() {
		parent::init_form_fields();

		if ( isset( $this->form_fields['enabled'] ) ) {
			$this->form_fields['enabled']['default'] = $this->isEnabledByDefault() ? 'yes' : 'no';
		}
	}

	/**
	 * @param \WC_Order|int $order
	 */
	public function trigger( $order ): void {
		$this->setup_locale();

		try {
			// A instância é reaproveitada entre pedidos: id inválido não pode enviar para o anterior.
			$this->object = null;

			if ( ! $order instanceof \WC_Order ) {
				$order = wc_get_order( $order );
			}

			if ( ! $order instanceof \WC_Order ) {
				return;
			}

			$this->prepare( $order );

			// A rota send_email do WC não respeita o liga/desliga do e-mail; a checagem é nossa.
			if ( ! $this->is_enabled() ) {
				return;
			}

			if ( $this->get_recipient() ) {
				$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			} else {
				wc_get_logger()->info(
					sprintf( 'E-mail de rastreio "%s" não enviado: pedido %d sem e-mail do comprador.', $this->id, $order->get_id() ),
					array( 'source' => 'melhor-envio' )
				);
			}
		} finally {
			$this->restore_locale();
		}
	}

	/**
	 * Carrega o pedido no e-mail e preenche os placeholders.
	 */
	public function prepare( \WC_Order $order ): void {
		$this->object    = $order;
		$this->recipient = $order->get_billing_email();
		$this->shipment  = ( new ShipmentOrderData() )->build( $order, $this->getEvent() );

		$dateCreated = $order->get_date_created();

		$this->placeholders = array_merge(
			$this->placeholders,
			array(
				'{order_date}'    => $dateCreated ? wc_format_datetime( $dateCreated ) : '',
				'{order_number}'  => (string) $order->get_order_number(),
				'{customer_name}' => (string) $order->get_billing_first_name(),
				'{tracking_code}' => $this->shipment['tracking_code'],
				'{tracking_url}'  => $this->shipment['tracking_url'],
				'{carrier}'       => $this->shipment['carrier'],
			)
		);
	}

	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->getTemplateArgs( false ), '', $this->template_base );
	}

	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->getTemplateArgs( true ), '', $this->template_base );
	}

	/**
	 * Dados do comprador (nome, transportadora...) entram em HTML que passa por wp_kses_post,
	 * que mantém links: os valores dos placeholders precisam sair escapados.
	 */
	private function withEscapedPlaceholders( callable $format ): string {
		$placeholders       = $this->placeholders;
		$this->placeholders = array_map(
			static function ( $value ): string {
				return esc_html( (string) $value );
			},
			$placeholders
		);

		try {
			return (string) $format();
		} finally {
			$this->placeholders = $placeholders;
		}
	}

	private function getTemplateArgs( bool $plainText ): array {
		return array(
			'order'              => $this->object,
			'email_heading'      => $this->get_heading(),
			'intro'              => $plainText ? $this->format_string( $this->getText( 'intro' ) ) : $this->withEscapedPlaceholders( fn() => $this->format_string( $this->getText( 'intro' ) ) ),
			'additional_content' => $plainText ? $this->get_additional_content() : $this->withEscapedPlaceholders( fn() => $this->get_additional_content() ),
			'event'              => $this->getEvent(),
			'shipment_status'    => $this->placeholders['{shipment_status}'],
			'tracking_code'      => $this->shipment['tracking_code'] ?? '',
			'tracking_url'       => $this->shipment['tracking_url'] ?? '',
			'carrier'            => $this->shipment['carrier'] ?? '',
			'sent_to_admin'      => false,
			'plain_text'         => $plainText,
			'email'              => $this,
		);
	}
}
