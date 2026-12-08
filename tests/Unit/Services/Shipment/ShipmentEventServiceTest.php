<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Shipment;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use MelhorEnvio\Emails\ShipmentPostedEmail;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentEventService;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Tests\TestCase;
use Mockery;
use RuntimeException;

final class ShipmentEventServiceTest extends TestCase {

	private const ORDER_ID      = 123;
	private const TRACKING_CODE = 'AA123456789BR';
	private const TRACKING_URL  = 'https://melhorrastreio.com.br/rastreio/AA123456789BR';
	private const POSTED_AT     = '2026-10-20 10:00:00';

	private ShipmentEventService $service;

	/** @var array<string, mixed> */
	private array $savedMeta = array();

	private bool $orderSaveDisabledDuringMetaSave = false;

	protected function setUp(): void {
		parent::setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'get_option' )->justReturn( 'integrador' );

		$this->service = new ShipmentEventService( new ShipmentEventRegistry(), new ShipmentOrderData() );
	}

	public function test_route_sends_email_and_fires_hooks_on_first_event(): void {
		$order = $this->givenOrder();
		$this->givenMailer();

		$expectedData = array(
			'tracking_code' => self::TRACKING_CODE,
			'tracking_url'  => self::TRACKING_URL,
			'carrier'       => 'Correios',
			'event'         => 'posted',
			'posted_at'     => self::POSTED_AT,
			'delivered_at'  => '',
		);

		Actions\expectDone( 'melhor_envio_shipment_event' )->once()->with( $order, 'posted', $expectedData );
		Actions\expectDone( 'melhor_envio_shipment_posted' )->once()->with( $order, $expectedData );

		self::assertTrue( $this->service->handle( self::ORDER_ID, 'posted' ) );

		self::assertSame( array( 'posted' ), $this->savedMeta[ ShipmentEventService::NOTIFIED_EVENTS_META ] );
		self::assertSame( array( 'posted' ), $this->savedMeta[ ShipmentEventService::HOOKED_EVENTS_META ] );
		self::assertSame( 'posted', $this->savedMeta[ ShipmentEventService::SHIPMENT_STATUS_META ] );
		self::assertTrue( $this->orderSaveDisabledDuringMetaSave, 'As marcas devem ser gravadas sem salvar o pedido (HPOS: sem order.updated).' );
		self::assertCount( 1, \WC_Email::$sent );
		self::assertSame( 'comprador@example.com', \WC_Email::$sent[0]['to'] );
		self::assertSame( 'melhor_envio_shipment_posted', \WC_Email::$sent[0]['id'] );
	}

	public function test_route_sends_email_without_refiring_hooks_already_fired_by_the_meta_write(): void {
		$this->givenOrder( array( ShipmentEventService::HOOKED_EVENTS_META => array( 'posted' ) ) );
		$this->givenMailer();

		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		self::assertTrue( $this->service->handle( self::ORDER_ID, 'posted' ) );

		self::assertSame( array( 'posted' ), $this->savedMeta[ ShipmentEventService::NOTIFIED_EVENTS_META ] );
		self::assertCount( 1, \WC_Email::$sent );
	}

	public function test_route_ignores_event_already_emailed_and_hooked(): void {
		$order = $this->givenOrder(
			array(
				ShipmentEventService::NOTIFIED_EVENTS_META => array( 'posted' ),
				ShipmentEventService::HOOKED_EVENTS_META   => array( 'posted' ),
			)
		);
		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'save_meta_data' );
		$this->givenMailer();

		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		self::assertFalse( $this->service->handle( self::ORDER_ID, 'posted' ) );
		self::assertCount( 0, \WC_Email::$sent );
	}

	public function test_notify_fires_hooks_without_billing_email_and_without_touching_the_email(): void {
		$order = $this->givenOrder( array(), '' );
		Functions\expect( 'WC' )->never();

		Actions\expectDone( 'melhor_envio_shipment_event' )->once();
		Actions\expectDone( 'melhor_envio_shipment_posted' )->once();

		self::assertTrue( $this->service->notify( $order, 'posted' ) );

		self::assertArrayNotHasKey( ShipmentEventService::NOTIFIED_EVENTS_META, $this->savedMeta );
		self::assertSame( array( 'posted' ), $this->savedMeta[ ShipmentEventService::HOOKED_EVENTS_META ] );
	}

	public function test_notify_fires_each_event_once(): void {
		$order = $this->givenOrder( array( ShipmentEventService::HOOKED_EVENTS_META => array( 'posted' ) ) );

		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		self::assertFalse( $this->service->notify( $order, 'posted' ) );
	}

	public function test_hooks_fire_when_email_is_disabled(): void {
		$this->givenOrder();
		\WC_Email::$seed_settings['melhor_envio_shipment_posted'] = array( 'enabled' => 'no' );
		$this->givenMailer();

		Actions\expectDone( 'melhor_envio_shipment_event' )->once();
		Actions\expectDone( 'melhor_envio_shipment_posted' )->once();

		self::assertTrue( $this->service->handle( self::ORDER_ID, 'posted' ) );
		self::assertCount( 0, \WC_Email::$sent );
	}

	public function test_failing_listener_is_logged_and_does_not_block_the_email(): void {
		$this->givenOrder();
		$this->givenMailer();

		Actions\expectDone( 'melhor_envio_shipment_event' )->once()->whenHappen(
			static function (): void {
				throw new RuntimeException( 'whatsapp fora do ar' );
			}
		);

		$logger = Mockery::mock( 'WC_Logger' );
		$logger->expects( 'error' )->once()->with( Mockery::pattern( '/whatsapp fora do ar/' ), array( 'source' => 'melhor-envio' ) );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );

		self::assertTrue( $this->service->handle( self::ORDER_ID, 'posted' ) );
		self::assertCount( 1, \WC_Email::$sent );
	}

	public function test_failing_generic_listener_does_not_block_the_event_hook(): void {
		$order = $this->givenOrder();

		Actions\expectDone( 'melhor_envio_shipment_event' )->once()->whenHappen(
			static function (): void {
				throw new RuntimeException( 'joinotify estourou' );
			}
		);
		Actions\expectDone( 'melhor_envio_shipment_posted' )->once();
		Functions\when( 'wc_get_logger' )->justReturn( Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing() );

		self::assertTrue( $this->service->notify( $order, 'posted' ) );
	}

	public function test_route_does_not_fire_hooks_outside_integrador_mode(): void {
		Functions\when( 'get_option' )->justReturn( 'legacy' );
		$this->givenOrder();
		$this->givenMailer();

		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		self::assertTrue( $this->service->handle( self::ORDER_ID, 'posted' ) );
		self::assertArrayNotHasKey( ShipmentEventService::HOOKED_EVENTS_META, $this->savedMeta );
		self::assertCount( 1, \WC_Email::$sent );
	}

	public function test_writes_shipment_tracking_item_for_compat(): void {
		$order = $this->givenOrder();

		$this->service->notify( $order, 'posted' );

		$items = $this->savedMeta[ ShipmentEventService::TRACKING_ITEMS_META ];
		self::assertCount( 1, $items );
		self::assertSame( 'Melhor Envio', $items[0]['custom_tracking_provider'] );
		self::assertSame( self::TRACKING_URL, $items[0]['custom_tracking_link'] );
		self::assertSame( self::TRACKING_CODE, $items[0]['tracking_number'] );
		self::assertSame( strtotime( self::POSTED_AT ), $items[0]['date_shipped'] );
		self::assertNotEmpty( $items[0]['tracking_id'] );
	}

	public function test_does_not_duplicate_existing_tracking_item(): void {
		$order = $this->givenOrder(
			array(
				ShipmentEventService::HOOKED_EVENTS_META  => array( 'posted' ),
				ShipmentEventService::TRACKING_ITEMS_META => array( array( 'tracking_number' => self::TRACKING_CODE ) ),
			)
		);

		self::assertTrue( $this->service->notify( $order, 'delivered' ) );

		self::assertArrayNotHasKey( ShipmentEventService::TRACKING_ITEMS_META, $this->savedMeta );
		self::assertSame( array( 'posted', 'delivered' ), $this->savedMeta[ ShipmentEventService::HOOKED_EVENTS_META ] );
	}

	public function test_late_posted_event_does_not_regress_delivered_status(): void {
		$order = $this->givenOrder( array( ShipmentEventService::SHIPMENT_STATUS_META => 'delivered' ) );

		self::assertTrue( $this->service->notify( $order, 'posted' ) );

		self::assertArrayNotHasKey( ShipmentEventService::SHIPMENT_STATUS_META, $this->savedMeta );
	}

	public function test_unknown_event_is_ignored(): void {
		Functions\expect( 'wc_get_order' )->never();

		self::assertFalse( $this->service->handle( self::ORDER_ID, 'in_transit' ) );
		self::assertFalse( $this->service->notify( Mockery::mock( 'WC_Order' ), 'in_transit' ) );
	}

	public function test_missing_order_is_ignored(): void {
		Functions\expect( 'wc_get_order' )->once()->with( self::ORDER_ID )->andReturn( false );
		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		self::assertFalse( $this->service->handle( self::ORDER_ID, 'posted' ) );
	}

	/**
	 * @dataProvider corruptedNotifiedEvents
	 *
	 * @param mixed $stored
	 */
	public function test_corrupted_notified_events_meta_is_sanitized( $stored, array $expected ): void {
		$this->givenOrder( array( ShipmentEventService::NOTIFIED_EVENTS_META => $stored ) );
		$this->givenMailer();

		self::assertTrue( $this->service->handle( self::ORDER_ID, 'posted' ) );
		self::assertSame( $expected, $this->savedMeta[ ShipmentEventService::NOTIFIED_EVENTS_META ] );
		self::assertCount( 1, \WC_Email::$sent );
	}

	public function corruptedNotifiedEvents(): array {
		return array(
			'string solta'        => array( 'posted', array( 'posted' ) ),
			'json em string'      => array( '["posted"]', array( 'posted' ) ),
			'valores não string'  => array( array( 1, null, 'problem', array( 'x' ) ), array( 'problem', 'posted' ) ),
			'array associativo'   => array( array( 'a' => 'problem' ), array( 'problem', 'posted' ) ),
		);
	}

	public function test_event_is_marked_before_sending_so_failed_send_is_not_retried(): void {
		$this->givenOrder();
		$this->givenMailer();
		Functions\when( 'wc_get_template_html' )->alias(
			static function (): string {
				throw new \RuntimeException( 'falha no template' );
			}
		);

		try {
			$this->service->handle( self::ORDER_ID, 'posted' );
			self::fail( 'A falha no envio deveria propagar.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'falha no template', $exception->getMessage() );
		}

		self::assertSame( array( 'posted' ), $this->savedMeta[ ShipmentEventService::NOTIFIED_EVENTS_META ] );
		self::assertCount( 0, \WC_Email::$sent );
	}

	public function test_registered_email_of_another_class_is_not_triggered(): void {
		$this->givenOrder();
		$registry = new ShipmentEventRegistry();
		$foreign  = Mockery::mock();
		$foreign->shouldNotReceive( 'trigger' );
		Functions\when( 'WC' )->justReturn( $this->mailerWith( array( $registry->emailKey( 'posted' ) => $foreign ) ) );

		self::assertTrue( $this->service->handle( self::ORDER_ID, 'posted' ) );
		self::assertCount( 0, \WC_Email::$sent );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_uses_shipment_tracking_plugin_when_available(): void {
		$order = $this->givenOrder();

		Functions\expect( 'wc_st_add_tracking_number' )
			->once()
			->with( self::ORDER_ID, self::TRACKING_CODE, 'Melhor Envio', strtotime( self::POSTED_AT ), self::TRACKING_URL );

		$this->service->notify( $order, 'posted' );

		self::assertArrayNotHasKey( ShipmentEventService::TRACKING_ITEMS_META, $this->savedMeta );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_shipment_tracking_plugin_item_is_not_duplicated_within_the_same_request(): void {
		$order       = $this->givenOrder();
		$pluginItems = array();

		Functions\expect( 'wc_st_add_tracking_number' )->once()->andReturnUsing(
			static function ( $orderId, $code ) use ( &$pluginItems ): void {
				$pluginItems[] = array( 'tracking_number' => $code );
			}
		);

		$fresh = Mockery::mock( 'WC_Order' );
		$fresh->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( &$pluginItems ) {
				return ShipmentEventService::TRACKING_ITEMS_META === $key ? $pluginItems : '';
			}
		);
		Functions\when( 'wc_get_order' )->justReturn( $fresh );

		self::assertTrue( $this->service->notify( $order, 'posted' ) );
		self::assertTrue( $this->service->notify( $order, 'delivered' ) );

		self::assertCount( 1, $pluginItems );
	}

	/**
	 * @param array<string, mixed> $meta Metas já existentes no pedido.
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function givenOrder( array $meta = array(), string $billingEmail = 'comprador@example.com' ) {
		$meta = array_merge(
			array(
				ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE,
				ShipmentOrderData::TRACKING_URL_META  => self::TRACKING_URL,
				ShipmentOrderData::POSTED_AT_META     => self::POSTED_AT,
			),
			$meta
		);

		$shippingItem = Mockery::mock( 'WC_Order_Item_Shipping' );
		$shippingItem->allows( 'get_meta' )->with( 'me_company_name', true )->andReturn( 'Correios' );

		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_id' )->andReturn( self::ORDER_ID );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( $meta ) {
				return $meta[ $key ] ?? '';
			}
		);
		$order->allows( 'get_shipping_methods' )->andReturn( array( $shippingItem ) );
		$order->allows( 'update_meta_data' )->andReturnUsing(
			function ( string $key, $value ): void {
				$this->savedMeta[ $key ] = $value;
			}
		);
		$order->allows( 'save_meta_data' )->andReturnUsing(
			function (): void {
				$this->orderSaveDisabledDuringMetaSave = false !== has_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change' );
			}
		);
		$order->shouldNotReceive( 'save' );
		$order->allows( 'get_billing_email' )->andReturn( $billingEmail );
		$order->allows( 'get_billing_first_name' )->andReturn( 'Maria' );
		$order->allows( 'get_order_number' )->andReturn( '1001' );
		$order->allows( 'get_date_created' )->andReturn( null );

		Functions\when( 'wc_get_order' )->justReturn( $order );

		return $order;
	}

	private function givenMailer(): void {
		$registry = new ShipmentEventRegistry();

		Functions\when( 'WC' )->justReturn(
			$this->mailerWith( array( $registry->emailKey( 'posted' ) => new ShipmentPostedEmail() ) )
		);
		Functions\when( 'wc_get_template_html' )->justReturn( '<p>conteúdo</p>' );
	}

	private function mailerWith( array $emails ): object {
		$mailer = Mockery::mock();
		$mailer->allows( 'get_emails' )->andReturn( $emails );

		$wc = Mockery::mock();
		$wc->allows( 'mailer' )->andReturn( $mailer );

		return $wc;
	}
}
