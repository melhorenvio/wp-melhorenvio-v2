<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Http\Controllers\Order;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use MelhorEnvio\Http\Controllers\Order\ShipmentMetaEventController;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentEventService;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Tests\TestCase;
use Mockery;
use RuntimeException;

/**
 * Fluxo de ponta a ponta da escrita do backend (`POST /wc/v3/orders/{id}`) com a mesma
 * semântica de metas do WooCommerce (WC_Data::update_meta_data / save_meta_data e
 * WC_Meta_Data::get_changes): cada requisição carrega o pedido do "banco", aplica o
 * meta_data do corpo, passa pelo woocommerce_rest_pre_insert_shop_order_object, salva e
 * entrega um pedido recarregado ao woocommerce_rest_insert_shop_order_object, como o
 * WC_REST_Orders_Controller (Version3) faz.
 */
final class ShipmentMetaEventRestFlowTest extends TestCase {

	private const ORDER_ID      = 4321;
	private const TRACKING_CODE = 'QA000000001BR';
	private const TRACKING_URL  = 'https://melhorrastreio.com.br/rastreio/QA000000001BR';
	private const POSTED_AT     = '2026-12-01 09:30:00';

	private ShipmentMetaEventController $controller;

	private ShipmentEventService $service;

	/** @var array<int, array{key: string, value: mixed}> Linhas de meta persistidas, por meta_id. */
	private array $rows = array();

	private int $nextMetaId = 100;

	/** @var array<int, array{event: string, data: array}> */
	private array $fired = array();

	/** @var array<string, int> */
	private array $specificFired = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_option' )->justReturn( 'integrador' );
		Functions\when( 'wc_get_order' )->alias(
			function ( $orderId ) {
				return (int) $orderId === self::ORDER_ID ? $this->loadOrder() : false;
			}
		);

		$this->service    = new ShipmentEventService( new ShipmentEventRegistry(), new ShipmentOrderData() );
		$this->controller = new ShipmentMetaEventController( $this->service );

		$this->recordHooks();
	}

	public function test_posted_write_on_order_without_billing_email_fires_hooks_once_and_persists_markers(): void {
		$this->restUpdate( $this->postedBody() );

		self::assertSame( array( 'posted' ), array_column( $this->fired, 'event' ) );
		self::assertSame( 1, $this->specificFired['posted'] ?? 0 );
		self::assertSame( self::TRACKING_CODE, $this->fired[0]['data']['tracking_code'] );
		self::assertSame( self::TRACKING_URL, $this->fired[0]['data']['tracking_url'] );
		self::assertSame( 'Correios', $this->fired[0]['data']['carrier'] );
		self::assertSame( self::POSTED_AT, $this->fired[0]['data']['posted_at'] );

		self::assertSame( array( 'posted:' . self::TRACKING_CODE ), $this->stored( ShipmentEventService::HOOKED_EVENTS_META ) );
		self::assertSame( 'posted', $this->stored( ShipmentEventService::SHIPMENT_STATUS_META ) );
		self::assertNull( $this->stored( ShipmentEventService::NOTIFIED_EVENTS_META ), 'A escrita das metas não pode marcar o e-mail como enviado.' );

		$items = $this->stored( ShipmentEventService::TRACKING_ITEMS_META );
		self::assertCount( 1, $items );
		self::assertSame( '', $items[0]['tracking_provider'] );
		self::assertSame( 'Melhor Envio', $items[0]['custom_tracking_provider'] );
		self::assertSame( self::TRACKING_URL, $items[0]['custom_tracking_link'] );
		self::assertSame( self::TRACKING_CODE, $items[0]['tracking_number'] );
		self::assertSame( strtotime( self::POSTED_AT ), $items[0]['date_shipped'] );
	}

	public function test_repeating_the_same_write_fires_nothing(): void {
		$this->restUpdate( $this->postedBody() );
		$this->fired = array();

		// Retry do backend com os mesmos valores.
		$this->restUpdate( $this->postedBody() );
		// ERP que devolve o meta_data inteiro do GET, com ids e as metas do próprio plugin.
		$this->restUpdate( $this->echoOfStoredMeta() );

		self::assertSame( array(), $this->fired );
		self::assertCount( 1, $this->stored( ShipmentEventService::TRACKING_ITEMS_META ) );
	}

	public function test_erp_echo_on_order_shipped_before_the_plugin_update_fires_nothing(): void {
		// Pedido postado e entregue antes da atualização: metas do backend, sem marcadores.
		$this->seed(
			array(
				ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE,
				ShipmentOrderData::TRACKING_URL_META  => self::TRACKING_URL,
				ShipmentOrderData::POSTED_AT_META     => self::POSTED_AT,
				ShipmentOrderData::DELIVERED_AT_META  => '2026-11-20T10:00:00-03:00',
				'_billing_cellphone'                  => '11900000000',
			)
		);

		$this->restUpdate( $this->echoOfStoredMeta() );
		$this->restUpdate( $this->deliveryBody( '2026-11-20T10:00:00-03:00' ) );
		$this->restUpdate(
			array(
				array(
					'key'   => '_billing_cellphone',
					'value' => '11911111111',
				),
			)
		);

		self::assertSame( array(), $this->fired );
		self::assertNull( $this->stored( ShipmentEventService::HOOKED_EVENTS_META ) );
		self::assertNull( $this->stored( ShipmentEventService::TRACKING_ITEMS_META ) );
	}

	public function test_delivery_write_fires_only_delivered_and_its_retry_with_a_new_timestamp_does_not_refire(): void {
		$this->restUpdate( $this->postedBody() );
		$this->fired = array();

		// Mesmo corpo do UpdaterService::shipmentDelivery do tray-native (delivered_at = now()).
		$this->restUpdate( $this->deliveryBody( '2026-12-05T14:00:00-03:00' ) );
		$this->restUpdate( $this->deliveryBody( '2026-12-05T14:07:31-03:00' ) );

		self::assertSame( array( 'delivered' ), array_column( $this->fired, 'event' ) );
		self::assertSame( '2026-12-05T14:00:00-03:00', $this->fired[0]['data']['delivered_at'] );
		self::assertSame( array( 'posted:' . self::TRACKING_CODE, 'delivered:' . self::TRACKING_CODE ), $this->stored( ShipmentEventService::HOOKED_EVENTS_META ) );
		self::assertSame( 'delivered', $this->stored( ShipmentEventService::SHIPMENT_STATUS_META ) );
		self::assertCount( 1, $this->stored( ShipmentEventService::TRACKING_ITEMS_META ), 'Postado + entregue não podem duplicar o item de rastreio.' );
	}

	public function test_delivery_write_on_order_posted_before_the_plugin_update_fires_only_delivered_and_adds_the_item(): void {
		$this->seed(
			array(
				ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE,
				ShipmentOrderData::TRACKING_URL_META  => self::TRACKING_URL,
				ShipmentOrderData::POSTED_AT_META     => self::POSTED_AT,
			)
		);

		$this->restUpdate( $this->deliveryBody( '2026-12-05T14:00:00-03:00' ) );

		self::assertSame( array( 'delivered' ), array_column( $this->fired, 'event' ) );
		self::assertSame( array( 'delivered:' . self::TRACKING_CODE ), $this->stored( ShipmentEventService::HOOKED_EVENTS_META ) );
		self::assertCount( 1, $this->stored( ShipmentEventService::TRACKING_ITEMS_META ) );
	}

	public function test_tracking_items_from_other_providers_are_preserved(): void {
		$manual = array(
			'tracking_provider'        => 'correios',
			'custom_tracking_provider' => '',
			'custom_tracking_link'     => '',
			'tracking_number'          => 'QA999999999BR',
			'date_shipped'             => 1764000000,
			'tracking_id'              => 'manual-item',
		);
		$this->seed( array( ShipmentEventService::TRACKING_ITEMS_META => array( $manual ) ) );

		$this->restUpdate( $this->postedBody() );

		$items = $this->stored( ShipmentEventService::TRACKING_ITEMS_META );
		self::assertCount( 2, $items );
		self::assertSame( $manual, $items[0] );
		self::assertSame( self::TRACKING_CODE, $items[1]['tracking_number'] );
	}

	public function test_existing_item_with_the_same_code_is_not_duplicated(): void {
		$this->seed(
			array(
				ShipmentEventService::TRACKING_ITEMS_META => array(
					array(
						'tracking_provider' => 'correios',
						'tracking_number'   => self::TRACKING_CODE,
					),
				),
			)
		);

		$this->restUpdate( $this->postedBody() );

		self::assertSame( array( 'posted' ), array_column( $this->fired, 'event' ) );
		self::assertCount( 1, $this->stored( ShipmentEventService::TRACKING_ITEMS_META ) );
	}

	public function test_posted_and_delivered_on_the_same_instance_do_not_duplicate_the_item(): void {
		$this->seed(
			array(
				ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE,
				ShipmentOrderData::TRACKING_URL_META  => self::TRACKING_URL,
			)
		);
		$order = $this->loadOrder();

		self::assertTrue( $this->service->notify( $order, 'posted' ) );
		self::assertTrue( $this->service->notify( $order, 'delivered' ) );
		self::assertFalse( $this->service->notify( $order, 'posted' ) );

		self::assertSame( array( 'posted', 'delivered' ), array_column( $this->fired, 'event' ) );
		self::assertCount( 1, $this->stored( ShipmentEventService::TRACKING_ITEMS_META ) );
		self::assertSame( array( 'posted:' . self::TRACKING_CODE, 'delivered:' . self::TRACKING_CODE ), $this->stored( ShipmentEventService::HOOKED_EVENTS_META ) );
	}

	public function test_route_only_emails_and_problem_comes_from_its_meta_write(): void {
		Functions\when( 'WC' )->justReturn( $this->mailerWithoutOurEmails() );

		$this->restUpdate( $this->postedBody() );

		// send_email do backend depois da escrita (DispatchesShipmentEmail no tray-native): só e-mail.
		$this->service->handle( self::ORDER_ID, 'posted' );

		$this->restUpdate( $this->problemBody( '2026-12-03T10:00:00-03:00' ) );
		$this->restUpdate( $this->problemBody( '2026-12-03T10:00:00-03:00' ) );

		self::assertSame( array( 'posted', 'problem' ), array_column( $this->fired, 'event' ) );
		self::assertSame( 'problem', $this->stored( ShipmentEventService::SHIPMENT_STATUS_META ) );
		self::assertSame( array( 'posted:' . self::TRACKING_CODE ), $this->stored( ShipmentEventService::NOTIFIED_EVENTS_META ) );

		$this->restUpdate( $this->deliveryBody( '2026-12-05T14:00:00-03:00' ) );

		self::assertSame( array( 'posted', 'problem', 'delivered' ), array_column( $this->fired, 'event' ) );
		self::assertSame( 'delivered', $this->stored( ShipmentEventService::SHIPMENT_STATUS_META ) );
	}

	public function test_late_problem_does_not_regress_delivered_status(): void {
		$this->restUpdate( $this->deliveryBody( '2026-12-05T14:00:00-03:00' ) );
		$this->restUpdate( $this->problemBody( '2026-12-03T10:00:00-03:00' ) );

		self::assertSame( array( 'delivered', 'problem' ), array_column( $this->fired, 'event' ) );
		self::assertSame( 'delivered', $this->stored( ShipmentEventService::SHIPMENT_STATUS_META ) );
	}

	public function test_failing_listener_does_not_break_the_rest_write_nor_cause_a_refire(): void {
		Actions\expectDone( 'melhor_envio_shipment_posted' )->zeroOrMoreTimes()->whenHappen(
			static function (): void {
				throw new RuntimeException( 'gateway de sms fora do ar' );
			}
		);
		$logger = Mockery::mock( 'WC_Logger' );
		$logger->expects( 'error' )->once()->with( Mockery::pattern( '/gateway de sms fora do ar/' ), array( 'source' => 'melhor-envio' ) );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );

		$this->restUpdate( $this->postedBody() );
		$this->restUpdate( $this->postedBody() );

		self::assertSame( array( 'posted' ), array_column( $this->fired, 'event' ) );
		self::assertSame( array( 'posted:' . self::TRACKING_CODE ), $this->stored( ShipmentEventService::HOOKED_EVENTS_META ) );
		self::assertCount( 1, $this->stored( ShipmentEventService::TRACKING_ITEMS_META ) );
	}

	public function test_new_tracking_code_after_posted_fires_posted_again_and_replaces_the_item(): void {
		$this->restUpdate( $this->postedBody() );

		$this->restUpdate(
			array(
				array(
					'key'   => ShipmentOrderData::TRACKING_CODE_META,
					'value' => 'QA000000002BR',
				),
			)
		);

		self::assertSame( array( 'posted', 'posted' ), array_column( $this->fired, 'event' ) );
		self::assertSame( 'QA000000002BR', $this->fired[1]['data']['tracking_code'] );
		self::assertSame( array( 'posted:' . self::TRACKING_CODE, 'posted:QA000000002BR' ), $this->stored( ShipmentEventService::HOOKED_EVENTS_META ) );

		$items = $this->stored( ShipmentEventService::TRACKING_ITEMS_META );
		self::assertCount( 1, $items );
		self::assertSame( 'QA000000002BR', $items[0]['tracking_number'] );
	}

	public function test_blank_tracking_code_fires_nothing_until_a_real_code_arrives(): void {
		$this->restUpdate(
			array(
				array(
					'key'   => ShipmentOrderData::TRACKING_CODE_META,
					'value' => '   ',
				),
			)
		);

		self::assertSame( array(), $this->fired );
		self::assertNull( $this->stored( ShipmentEventService::HOOKED_EVENTS_META ) );

		$this->restUpdate( $this->postedBody() );

		self::assertSame( array( 'posted' ), array_column( $this->fired, 'event' ) );
	}

	public function test_meta_removed_with_null_value_fires_nothing(): void {
		$this->restUpdate( $this->postedBody() );
		$this->fired = array();

		// WooCommerce 10.8+ (MetaDataUtil::normalize): entrada sem value vira null = remoção.
		$this->restUpdate(
			array(
				array(
					'key'   => ShipmentOrderData::TRACKING_CODE_META,
					'value' => null,
				),
				array(
					'key'   => ShipmentOrderData::DELIVERED_AT_META,
					'value' => null,
				),
			)
		);

		self::assertSame( array(), $this->fired );
		self::assertNull( $this->stored( ShipmentOrderData::TRACKING_CODE_META ) );
	}

	public function test_empty_delivered_at_with_new_tracking_code_fires_posted(): void {
		$this->restUpdate(
			array_merge(
				$this->postedBody(),
				array(
					array(
						'key'   => ShipmentOrderData::DELIVERED_AT_META,
						'value' => '',
					),
				)
			)
		);

		self::assertSame( array( 'posted' ), array_column( $this->fired, 'event' ) );
	}

	public function test_write_on_another_order_does_not_consume_the_pending_change(): void {
		$order = $this->loadOrder();
		$order->update_meta_data( ShipmentOrderData::TRACKING_CODE_META, self::TRACKING_CODE );
		$this->controller->captureChangedMeta( $order );
		$order->save_meta_data();

		$other = Mockery::mock( 'WC_Order' );
		$other->allows( 'get_id' )->andReturn( 9999 );
		$other->allows( 'get_meta' )->andReturn( '' );
		$this->controller->onOrderSaved( $other );

		$this->controller->onOrderSaved( $this->loadOrder() );

		self::assertSame( array( 'posted' ), array_column( $this->fired, 'event' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_shipment_tracking_plugin_item_is_written_once_and_markers_survive_its_save(): void {
		$calls = $this->givenShipmentTrackingPlugin();

		$this->restUpdate( $this->postedBody() );
		$this->restUpdate( $this->deliveryBody( '2026-12-05T14:00:00-03:00' ) );

		self::assertSame( 1, $calls->count );
		self::assertCount( 1, $this->stored( ShipmentEventService::TRACKING_ITEMS_META ) );
		self::assertSame( array( 'posted:' . self::TRACKING_CODE, 'delivered:' . self::TRACKING_CODE ), $this->stored( ShipmentEventService::HOOKED_EVENTS_META ) );
		self::assertSame( 'delivered', $this->stored( ShipmentEventService::SHIPMENT_STATUS_META ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_shipment_tracking_plugin_item_is_not_duplicated_by_two_events_on_the_same_instance(): void {
		$this->givenShipmentTrackingPlugin();
		$this->seed(
			array(
				ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE,
				ShipmentOrderData::TRACKING_URL_META  => self::TRACKING_URL,
			)
		);
		$order = $this->loadOrder();

		self::assertTrue( $this->service->notify( $order, 'posted' ) );
		self::assertTrue( $this->service->notify( $order, 'delivered' ) );

		self::assertCount( 1, $this->stored( ShipmentEventService::TRACKING_ITEMS_META ) );
		self::assertSame( array( 'posted:' . self::TRACKING_CODE, 'delivered:' . self::TRACKING_CODE ), $this->stored( ShipmentEventService::HOOKED_EVENTS_META ) );
	}

	/**
	 * O stub de WC_Meta_Data precisa reproduzir o controle de mudanças do WooCommerce
	 * (includes/class-wc-meta-data.php): a detecção do evento depende dele.
	 */
	public function test_meta_data_stub_tracks_changes_like_woocommerce(): void {
		$stored = new \WC_Meta_Data(
			array(
				'id'    => 7,
				'key'   => 'k',
				'value' => '123',
			)
		);
		self::assertSame( array(), $stored->get_changes() );

		$stored->key   = 'k';
		$stored->value = '123';
		self::assertSame( array(), $stored->get_changes(), 'Mesmo valor não é mudança.' );

		$stored->value = 123;
		self::assertSame( array( 'value' => 123 ), $stored->get_changes(), 'Comparação estrita, como no WC.' );

		$new = new \WC_Meta_Data(
			array(
				'key'   => 'k',
				'value' => 'v',
			)
		);
		self::assertTrue( empty( $new->id ) );
		self::assertSame( array(), $new->get_changes(), 'Meta nova não tem changes: o controller depende do id vazio.' );
	}

	/**
	 * wc_st_add_tracking_number() fake com o comportamento do WooCommerce Shipment Tracking:
	 * carrega outra instância do pedido, acrescenta o item e salva.
	 */
	private function givenShipmentTrackingPlugin(): \stdClass {
		$calls        = new \stdClass();
		$calls->count = 0;

		Functions\when( 'wc_st_add_tracking_number' )->alias(
			function ( $orderId, $code, $provider, $dateShipped, $url ) use ( $calls ): void {
				++$calls->count;
				// Como o WooCommerce Shipment Tracking: outra instância do pedido, lê, acrescenta e salva.
				$order   = $this->loadOrder();
				$items   = $order->get_meta( ShipmentEventService::TRACKING_ITEMS_META, true );
				$items   = is_array( $items ) ? $items : array();
				$items[] = array(
					'tracking_provider'        => '',
					'custom_tracking_provider' => $provider,
					'custom_tracking_link'     => $url,
					'tracking_number'          => $code,
					'date_shipped'             => $dateShipped,
				);
				$order->update_meta_data( ShipmentEventService::TRACKING_ITEMS_META, $items );
				$order->save_meta_data();
			}
		);

		return $calls;
	}

	/**
	 * Simula WC_REST_Orders_Controller::update_item (Version3).
	 *
	 * @param array<int, array{key: string, value: mixed, id?: int}> $metaData
	 */
	private function restUpdate( array $metaData ): void {
		$order = $this->loadOrder();

		foreach ( $metaData as $meta ) {
			$order->update_meta_data( $meta['key'], $meta['value'] ?? null, $meta['id'] ?? '' );
		}

		$filtered = apply_filters( 'woocommerce_rest_pre_insert_shop_order_object', $order, null, false );
		self::assertSame( $order, $this->controller->captureChangedMeta( $filtered ) );

		$order->save_meta_data();

		$this->controller->onOrderSaved( $this->loadOrder(), null, false );
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private function seed( array $meta ): void {
		foreach ( $meta as $key => $value ) {
			$this->rows[ $this->nextMetaId++ ] = array(
				'key'   => $key,
				'value' => $value,
			);
		}
	}

	/**
	 * @return mixed
	 */
	private function stored( string $key ) {
		foreach ( $this->rows as $row ) {
			if ( $row['key'] === $key ) {
				return $row['value'];
			}
		}

		return null;
	}

	private function postedBody(): array {
		return array(
			array(
				'key'   => ShipmentOrderData::TRACKING_CODE_META,
				'value' => self::TRACKING_CODE,
			),
			array(
				'key'   => ShipmentOrderData::TRACKING_URL_META,
				'value' => self::TRACKING_URL,
			),
			array(
				'key'   => ShipmentOrderData::POSTED_AT_META,
				'value' => self::POSTED_AT,
			),
		);
	}

	private function problemBody( string $problemAt ): array {
		return array_merge(
			$this->postedBody(),
			array(
				array(
					'key'   => ShipmentOrderData::PROBLEM_AT_META,
					'value' => $problemAt,
				),
			)
		);
	}

	private function deliveryBody( string $deliveredAt ): array {
		return array_merge(
			$this->postedBody(),
			array(
				array(
					'key'   => ShipmentOrderData::DELIVERED_AT_META,
					'value' => $deliveredAt,
				),
			)
		);
	}

	private function echoOfStoredMeta(): array {
		$body = array();

		foreach ( $this->rows as $id => $row ) {
			$body[] = array(
				'id'    => $id,
				'key'   => $row['key'],
				'value' => $row['value'],
			);
		}

		return $body;
	}

	private function recordHooks(): void {
		Actions\expectDone( 'melhor_envio_shipment_event' )->zeroOrMoreTimes()->whenHappen(
			function ( $order, string $event, array $data ): void {
				self::assertInstanceOf( \WC_Order::class, $order );
				self::assertSame( $event, $data['event'] );
				$this->fired[] = array(
					'event' => $event,
					'data'  => $data,
				);
			}
		);

		foreach ( array( 'delivered', 'problem' ) as $event ) {
			Actions\expectDone( "melhor_envio_shipment_{$event}" )->zeroOrMoreTimes()->whenHappen(
				function () use ( $event ): void {
					$this->specificFired[ $event ] = ( $this->specificFired[ $event ] ?? 0 ) + 1;
				}
			);
		}

		if ( 'test_failing_listener_does_not_break_the_rest_write_nor_cause_a_refire' !== $this->getName( false ) ) {
			Actions\expectDone( 'melhor_envio_shipment_posted' )->zeroOrMoreTimes()->whenHappen(
				function (): void {
					$this->specificFired['posted'] = ( $this->specificFired['posted'] ?? 0 ) + 1;
				}
			);
		}
	}

	private function mailerWithoutOurEmails(): object {
		$mailer = Mockery::mock();
		$mailer->allows( 'get_emails' )->andReturn( array() );

		$wc = Mockery::mock();
		$wc->allows( 'mailer' )->andReturn( $mailer );

		return $wc;
	}

	/**
	 * Instância nova do pedido lida do "banco", com a semântica de metas do WC_Data.
	 *
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function loadOrder() {
		$state       = new \stdClass();
		$state->meta = array();

		foreach ( $this->rows as $id => $row ) {
			$state->meta[] = new \WC_Meta_Data(
				array(
					'id'    => $id,
					'key'   => $row['key'],
					'value' => $row['value'],
				)
			);
		}

		$shippingItem = Mockery::mock( 'WC_Order_Item_Shipping' );
		$shippingItem->allows( 'get_meta' )->andReturn( 'Correios' );

		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_id' )->andReturn( self::ORDER_ID );
		$order->allows( 'get_shipping_methods' )->andReturn( array( $shippingItem ) );
		$order->allows( 'get_billing_email' )->andReturn( '' );
		$order->shouldNotReceive( 'save' );

		$order->allows( 'get_meta_data' )->andReturnUsing(
			static function () use ( $state ): array {
				return array_values(
					array_filter(
						$state->meta,
						static function ( \WC_Meta_Data $meta ): bool {
							return null !== $meta->value;
						}
					)
				);
			}
		);

		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key = '', bool $single = true ) use ( $state ) {
				foreach ( $state->meta as $meta ) {
					if ( null !== $meta->value && $meta->key === $key ) {
						return $meta->value;
					}
				}

				return '';
			}
		);

		// WC_Data::update_meta_data.
		$order->allows( 'update_meta_data' )->andReturnUsing(
			static function ( string $key, $value, $metaId = 0 ) use ( $state ): void {
				$target = null;

				if ( $metaId ) {
					foreach ( $state->meta as $index => $meta ) {
						if ( $meta->id === $metaId ) {
							$target = $index;
							break;
						}
					}
				} else {
					$matches = array();
					foreach ( $state->meta as $index => $meta ) {
						if ( $meta->key === $key ) {
							$matches[] = $index;
						}
					}
					if ( $matches !== array() ) {
						$target = array_shift( $matches );
						foreach ( $matches as $index ) {
							$state->meta[ $index ]->value = null;
						}
					}
				}

				if ( null !== $target ) {
					$state->meta[ $target ]->key   = $key;
					$state->meta[ $target ]->value = $value;

					return;
				}

				foreach ( $state->meta as $meta ) {
					if ( $meta->key === $key ) {
						$meta->value = null;
					}
				}

				$state->meta[] = new \WC_Meta_Data(
					array(
						'key'   => $key,
						'value' => $value,
					)
				);
			}
		);

		// WC_Data::save_meta_data: grava só o que mudou e aplica as mudanças.
		$order->allows( 'save_meta_data' )->andReturnUsing(
			function () use ( $state ): void {
				$saved = array();

				foreach ( $state->meta as $meta ) {
					if ( null === $meta->value ) {
						if ( ! empty( $meta->id ) ) {
							unset( $this->rows[ $meta->id ] );
						}
						continue;
					}

					if ( empty( $meta->id ) ) {
						$id                = $this->nextMetaId++;
						$this->rows[ $id ] = array(
							'key'   => $meta->key,
							'value' => $meta->value,
						);
					} else {
						$id = $meta->id;

						if ( $meta->get_changes() !== array() ) {
							$this->rows[ $id ] = array(
								'key'   => $meta->key,
								'value' => $meta->value,
							);
						}
					}

					$saved[] = new \WC_Meta_Data(
						array(
							'id'    => $id,
							'key'   => $meta->key,
							'value' => $meta->value,
						)
					);
				}

				$state->meta = $saved;
			}
		);

		return $order;
	}
}
