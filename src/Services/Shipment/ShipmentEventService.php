<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Shipment;

use MelhorEnvio\Emails\AbstractShipmentEmail;
use MelhorEnvio\Services\Order\OrderMetaPersister;

/**
 * Processa os eventos de envio (postado, entregue, problema) de um pedido por dois caminhos,
 * cada um com o seu marcador de dedup por evento + código de rastreio:
 *
 * - notify(): hooks públicos, meta de status e compatibilidade com plugins de rastreio. Chamado
 *   quando o backend grava as metas `_melhor_envio_*` no pedido (ShipmentMetaEventController).
 * - handle(): e-mail ao comprador, pela rota nativa `POST /wc/v3/orders/{id}/actions/send_email`
 *   (ShipmentEmailController).
 */
final class ShipmentEventService {

	public const NOTIFIED_EVENTS_META = '_melhor_envio_notified_events';
	public const HOOKED_EVENTS_META   = '_melhor_envio_hooked_events';
	public const SHIPMENT_STATUS_META = '_melhor_envio_shipment_status';

	// Formato do WooCommerce Shipment Tracking, lido por plugins de rastreio (AST...).
	public const TRACKING_ITEMS_META = '_wc_shipment_tracking_items';
	public const TRACKING_PROVIDER   = 'Melhor Envio';

	// Evento "entregue" não volta para "postado" quando um evento atrasado chega depois.
	private const STATUS_RANK = array(
		'posted'    => 1,
		'problem'   => 2,
		'delivered' => 3,
	);

	private ShipmentEventRegistry $registry;

	private ShipmentOrderData $orderData;

	public function __construct( ShipmentEventRegistry $registry, ShipmentOrderData $orderData ) {
		$this->registry  = $registry;
		$this->orderData = $orderData;
	}

	/**
	 * Um e-mail por evento e código de rastreio: etiqueta nova (reenvio) com outro código avisa de novo.
	 */
	public function isNotified( \WC_Order $order, string $event ): bool {
		return in_array( $this->eventKey( $order, $event ), $this->getEvents( $order, self::NOTIFIED_EVENTS_META ), true );
	}

	/**
	 * @return bool false quando o pedido não existe, o evento é desconhecido ou já foi enviado.
	 */
	public function handle( int $orderId, string $event ): bool {
		$order = $this->findOrder( $orderId, $event );

		// Backend pode reenviar o mesmo evento (retries, re-sync de rastreio): envia uma vez só.
		if ( $order === null || $this->isNotified( $order, $event ) ) {
			return false;
		}

		// Marca antes de enviar: uma falha no envio não deve gerar e-mail duplicado no retry.
		$this->mark( $order, self::NOTIFIED_EVENTS_META, $event );
		OrderMetaPersister::saveWithoutTouchingOrder( $order );

		$this->sendEmail( $order, $event );

		return true;
	}

	/**
	 * Dispara os hooks do evento uma vez por código de rastreio, independente do e-mail.
	 *
	 * @return bool false quando o evento é desconhecido ou já foi notificado com esse código.
	 */
	public function notify( \WC_Order $order, string $event ): bool {
		if ( ! $this->registry->has( $event ) || in_array( $this->eventKey( $order, $event ), $this->getEvents( $order, self::HOOKED_EVENTS_META ), true ) ) {
			return false;
		}

		$data = $this->orderData->build( $order, $event );

		$this->mark( $order, self::HOOKED_EVENTS_META, $event );

		if ( $this->advancesStatus( $order, $event ) ) {
			$order->update_meta_data( self::SHIPMENT_STATUS_META, $event );
		}

		$useShipmentTrackingPlugin = function_exists( 'wc_st_add_tracking_number' );
		$needsTrackingItem         = $data['tracking_code'] !== '' && ! $this->hasTrackingItem( $useShipmentTrackingPlugin ? $this->freshOrder( $order ) : $order, $data['tracking_code'] );

		if ( $needsTrackingItem && ! $useShipmentTrackingPlugin ) {
			$this->saveTrackingItem( $order, $data );
		}

		OrderMetaPersister::saveWithoutTouchingOrder( $order );

		if ( $needsTrackingItem && $useShipmentTrackingPlugin ) {
			$this->runIsolated(
				static function () use ( $order, $data ): void {
					wc_st_add_tracking_number( $order->get_id(), $data['tracking_code'], self::TRACKING_PROVIDER, self::shippedTimestamp( $data ), $data['tracking_url'] );
				},
				$order,
				$event
			);
		}

		// Um listener do hook genérico que falha não pode impedir o hook do evento.
		$this->runIsolated(
			static function () use ( $order, $event, $data ): void {
				do_action( 'melhor_envio_shipment_event', $order, $event, $data );
			},
			$order,
			$event
		);
		$this->runIsolated(
			static function () use ( $order, $event, $data ): void {
				do_action( "melhor_envio_shipment_{$event}", $order, $data );
			},
			$order,
			$event
		);

		return true;
	}

	private function findOrder( int $orderId, string $event ): ?\WC_Order {
		if ( ! $this->registry->has( $event ) ) {
			return null;
		}

		$order = wc_get_order( $orderId );

		return $order instanceof \WC_Order ? $order : null;
	}

	private function eventKey( \WC_Order $order, string $event ): string {
		return $event . ':' . $this->orderData->getTrackingCode( $order );
	}

	private function mark( \WC_Order $order, string $metaKey, string $event ): void {
		$events   = $this->getEvents( $order, $metaKey );
		$events[] = $this->eventKey( $order, $event );

		$order->update_meta_data( $metaKey, $events );
	}

	/**
	 * Código de terceiros (plugins de WhatsApp, rastreio) não pode derrubar a escrita do
	 * backend: a exceção vira log.
	 */
	private function runIsolated( callable $callback, \WC_Order $order, string $event ): void {
		try {
			$callback();
		} catch ( \Throwable $exception ) {
			wc_get_logger()->error(
				sprintf( 'Evento de envio "%s" do pedido %d: um listener falhou: %s', $event, $order->get_id(), $exception->getMessage() ),
				array( 'source' => 'melhor-envio' )
			);
		}
	}

	private function advancesStatus( \WC_Order $order, string $event ): bool {
		$current = (string) $order->get_meta( self::SHIPMENT_STATUS_META, true );

		return ( self::STATUS_RANK[ $event ] ?? 0 ) >= ( self::STATUS_RANK[ $current ] ?? 0 );
	}

	/**
	 * @return string[]
	 */
	private function getEvents( \WC_Order $order, string $metaKey ): array {
		$events = $order->get_meta( $metaKey, true );

		return is_array( $events ) ? array_values( array_filter( $events, 'is_string' ) ) : array();
	}

	/**
	 * wc_st_add_tracking_number() grava o item em outra instância do pedido: a em memória fica
	 * sem ele, e um segundo evento na mesma requisição duplicaria o item.
	 */
	private function freshOrder( \WC_Order $order ): \WC_Order {
		$fresh = wc_get_order( $order->get_id() );

		return $fresh instanceof \WC_Order ? $fresh : $order;
	}

	private function hasTrackingItem( \WC_Order $order, string $trackingCode ): bool {
		foreach ( $this->getTrackingItems( $order ) as $item ) {
			if ( is_array( $item ) && (string) ( $item['tracking_number'] ?? '' ) === $trackingCode ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Código novo (ex.: o da transportadora depois do código do Melhor Envio) atualiza o item
	 * "Melhor Envio" que já existe, em vez de deixar um segundo item com o código antigo.
	 */
	private function saveTrackingItem( \WC_Order $order, array $data ): void {
		$items = $this->getTrackingItems( $order );
		$item  = array(
			'tracking_provider'        => '',
			'custom_tracking_provider' => self::TRACKING_PROVIDER,
			'custom_tracking_link'     => $data['tracking_url'],
			'tracking_number'          => $data['tracking_code'],
			'date_shipped'             => self::shippedTimestamp( $data ),
			// Identificador opaco do item (o AST só compara por igualdade); 32 caracteres como o md5 dele.
			'tracking_id'              => substr( hash( 'sha256', self::TRACKING_PROVIDER . '-' . $data['tracking_code'] ), 0, 32 ),
		);

		$index = $this->ownTrackingItemIndex( $items );

		if ( $index === null ) {
			$items[] = $item;
		} else {
			$items[ $index ] = $item;
		}

		$order->update_meta_data( self::TRACKING_ITEMS_META, $items );
	}

	/**
	 * @return int|string|null
	 */
	private function ownTrackingItemIndex( array $items ) {
		foreach ( $items as $index => $item ) {
			if ( is_array( $item ) && ( $item['custom_tracking_provider'] ?? '' ) === self::TRACKING_PROVIDER ) {
				return $index;
			}
		}

		return null;
	}

	private function getTrackingItems( \WC_Order $order ): array {
		$items = $order->get_meta( self::TRACKING_ITEMS_META, true );

		return is_array( $items ) ? $items : array();
	}

	private static function shippedTimestamp( array $data ): int {
		$timestamp = $data['posted_at'] !== '' ? strtotime( $data['posted_at'] ) : false;

		return $timestamp !== false ? $timestamp : time();
	}

	private function sendEmail( \WC_Order $order, string $event ): void {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}

		$emails = WC()->mailer()->get_emails();
		$email  = $emails[ $this->registry->emailKey( $event ) ] ?? null;

		if ( ! $email instanceof AbstractShipmentEmail ) {
			return;
		}

		$email->trigger( $order );
	}
}
