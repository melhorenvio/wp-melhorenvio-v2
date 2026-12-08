<?php

declare(strict_types=1);

namespace MelhorEnvio\Http\Controllers\Order;

use MelhorEnvio\Http\Controllers\Contracts\ControllerInterface;
use MelhorEnvio\Services\Admin\PluginModeService;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compatibilidade com o Joinotify (WhatsApp): expõe cada evento de envio como gatilho
 * "Melhor Envio: ..." no contexto WooCommerce do builder, com placeholders de rastreio, e
 * dispara os fluxos quando o evento acontece. Inerte sem o Joinotify: os filtros só são
 * aplicados por ele e o disparo checa joinotify_dispatch_trigger() (API pública >= 1.4.7).
 *
 * Os gatilhos ficam no contexto 'woocommerce' para herdar os placeholders de pedido do
 * próprio Joinotify ({{ wc_billing_phone }}, {{ wc_billing_first_name }}...), que resolvem
 * via payload['order_id'].
 */
final class JoinotifyShipmentController implements ControllerInterface {

	public const CONTEXT = 'woocommerce';

	// A integração WooCommerce do Joinotify sobrescreve $triggers['woocommerce'] e
	// $placeholders['woocommerce'] na prioridade 10; nós acrescentamos depois.
	private const PRIORITY = 20;

	private ShipmentEventRegistry $registry;

	private ShipmentOrderData $orderData;

	public function __construct( ShipmentEventRegistry $registry, ShipmentOrderData $orderData ) {
		$this->registry  = $registry;
		$this->orderData = $orderData;
	}

	public function register(): void {
		if ( ! PluginModeService::isIntegradorMode() ) {
			return;
		}

		add_filter( 'Joinotify/Builder/Get_All_Triggers', array( $this, 'addTriggers' ), self::PRIORITY );
		add_filter( 'Joinotify/Builder/Placeholders_List', array( $this, 'addPlaceholders' ), self::PRIORITY, 2 );
		add_action( 'melhor_envio_shipment_event', array( $this, 'dispatchTrigger' ), 10, 2 );
	}

	/**
	 * @param mixed $triggers
	 */
	public function addTriggers( $triggers ): array {
		$triggers = is_array( $triggers ) ? $triggers : array();

		if ( ! isset( $triggers[ self::CONTEXT ] ) || ! is_array( $triggers[ self::CONTEXT ] ) ) {
			$triggers[ self::CONTEXT ] = array();
		}

		foreach ( $this->registry->events() as $event ) {
			$triggers[ self::CONTEXT ][] = array(
				'data_trigger'     => $this->registry->templateId( $event ),
				/* translators: %s: situação do envio (ex.: Postado) */
				'title'            => sprintf( __( 'Melhor Envio: %s', 'melhor-envio-cotacao' ), $this->registry->statusLabel( $event ) ),
				/* translators: %s: situação do envio (ex.: Postado) */
				'description'      => sprintf( __( 'Disparado quando o Melhor Envio registra o evento de envio "%s" no pedido.', 'melhor-envio-cotacao' ), $this->registry->statusLabel( $event ) ),
				'require_settings' => false,
			);
		}

		return $triggers;
	}

	/**
	 * @param mixed $placeholders
	 * @param mixed $payload      Payload do gatilho em execução (vazio no builder).
	 */
	public function addPlaceholders( $placeholders, $payload = array() ): array {
		$placeholders = is_array( $placeholders ) ? $placeholders : array();
		$payload      = is_array( $payload ) ? $payload : array();
		$data         = $this->resolveData( $payload );
		$triggers     = $this->registry->templateIds();

		$definitions = array(
			'{{ melhor_envio_tracking_code }}'   => array( __( 'Código de rastreio do pedido', 'melhor-envio-cotacao' ), $data['tracking_code'], 'AA123456789BR' ),
			'{{ melhor_envio_tracking_url }}'    => array( __( 'Link de rastreio do pedido', 'melhor-envio-cotacao' ), $data['tracking_url'], 'https://melhorrastreio.com.br/rastreio/AA123456789BR' ),
			'{{ melhor_envio_carrier }}'         => array( __( 'Transportadora do pedido', 'melhor-envio-cotacao' ), $data['carrier'], 'Correios' ),
			'{{ melhor_envio_shipment_status }}' => array( __( 'Situação do envio (ex.: Postado)', 'melhor-envio-cotacao' ), $data['shipment_status'], $this->registry->statusLabel( 'posted' ) ),
		);

		$ours = array();

		foreach ( $definitions as $token => list( $description, $production, $sandbox ) ) {
			$ours[ $token ] = array(
				'triggers'    => $triggers,
				'description' => $description,
				'replacement' => array(
					'production' => $production,
					'sandbox'    => $sandbox,
				),
			);
		}

		$current                       = $placeholders[ self::CONTEXT ] ?? array();
		$placeholders[ self::CONTEXT ] = array_merge( is_array( $current ) ? $current : array(), $ours );

		return $placeholders;
	}

	/**
	 * @param mixed $order
	 * @param mixed $event
	 */
	public function dispatchTrigger( $order, $event ): void {
		if ( ! function_exists( 'joinotify_dispatch_trigger' ) || ! $order instanceof \WC_Order || ! is_string( $event ) || ! $this->registry->has( $event ) ) {
			return;
		}

		// Falha do Joinotify não pode impedir os demais listeners do hook genérico.
		try {
			joinotify_dispatch_trigger( $this->registry->templateId( $event ), self::CONTEXT, array( 'order_id' => $order->get_id() ) );
		} catch ( \Throwable $exception ) {
			wc_get_logger()->error(
				sprintf( 'Joinotify: falha ao disparar o gatilho do evento "%s" do pedido %d: %s', $event, $order->get_id(), $exception->getMessage() ),
				array( 'source' => 'melhor-envio' )
			);
		}
	}

	/**
	 * @return array{tracking_code: string, tracking_url: string, carrier: string, shipment_status: string}
	 */
	private function resolveData( array $payload ): array {
		$empty = array(
			'tracking_code'   => '',
			'tracking_url'    => '',
			'carrier'         => '',
			'shipment_status' => '',
		);

		$event = $this->registry->eventFromTemplateId( $payload['hook'] ?? null );

		if ( $event === null || empty( $payload['order_id'] ) ) {
			return $empty;
		}

		$order = wc_get_order( $payload['order_id'] );

		if ( ! $order instanceof \WC_Order ) {
			return $empty;
		}

		$data = $this->orderData->build( $order, $event );

		return array(
			'tracking_code'   => $data['tracking_code'],
			'tracking_url'    => $data['tracking_url'],
			'carrier'         => $data['carrier'],
			'shipment_status' => $this->registry->statusLabel( $event ),
		);
	}
}
