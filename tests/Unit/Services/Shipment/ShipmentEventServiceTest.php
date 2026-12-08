<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Shipment;

use Brain\Monkey\Functions;
use MelhorEnvio\Emails\ShipmentPostedEmail;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentEventService;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Tests\TestCase;
use Mockery;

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
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();

		$this->service = new ShipmentEventService( new ShipmentEventRegistry(), new ShipmentOrderData() );
	}

	public function test_first_event_marks_order_and_sends_email(): void {
		$this->givenOrder();
		$this->givenMailer();

		self::assertTrue( $this->service->handle( self::ORDER_ID, 'posted' ) );

		self::assertSame( array( 'posted:' . self::TRACKING_CODE ), $this->savedMeta[ ShipmentEventService::NOTIFIED_EVENTS_META ] );
		self::assertTrue( $this->orderSaveDisabledDuringMetaSave, 'A marca deve ser gravada sem salvar o pedido (HPOS: sem order.updated).' );
		self::assertCount( 1, \WC_Email::$sent );
		self::assertSame( 'comprador@example.com', \WC_Email::$sent[0]['to'] );
		self::assertSame( 'melhor_envio_shipment_posted', \WC_Email::$sent[0]['id'] );
	}

	public function test_new_event_is_appended_to_notified_events(): void {
		$this->givenOrder( array( ShipmentEventService::NOTIFIED_EVENTS_META => array( 'posted:' . self::TRACKING_CODE ) ) );
		$this->givenMailer();

		self::assertTrue( $this->service->handle( self::ORDER_ID, 'problem' ) );

		self::assertSame( array( 'posted:' . self::TRACKING_CODE, 'problem:' . self::TRACKING_CODE ), $this->savedMeta[ ShipmentEventService::NOTIFIED_EVENTS_META ] );
	}

	public function test_already_notified_event_is_ignored(): void {
		$order = $this->givenOrder( array( ShipmentEventService::NOTIFIED_EVENTS_META => array( 'posted:' . self::TRACKING_CODE ) ) );
		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'save_meta_data' );
		$this->givenMailer();

		self::assertFalse( $this->service->handle( self::ORDER_ID, 'posted' ) );
		self::assertCount( 0, \WC_Email::$sent );
	}

	public function test_email_is_not_sent_when_disabled(): void {
		$this->givenOrder();
		\WC_Email::$seed_settings['melhor_envio_shipment_posted'] = array( 'enabled' => 'no' );
		$this->givenMailer();

		self::assertTrue( $this->service->handle( self::ORDER_ID, 'posted' ) );
		self::assertSame( array( 'posted:' . self::TRACKING_CODE ), $this->savedMeta[ ShipmentEventService::NOTIFIED_EVENTS_META ] );
		self::assertCount( 0, \WC_Email::$sent );
	}

	public function test_event_is_marked_when_email_is_not_registered(): void {
		$this->givenOrder();
		Functions\when( 'WC' )->justReturn( $this->mailerWith( array() ) );

		self::assertTrue( $this->service->handle( self::ORDER_ID, 'posted' ) );
		self::assertSame( array( 'posted:' . self::TRACKING_CODE ), $this->savedMeta[ ShipmentEventService::NOTIFIED_EVENTS_META ] );
	}

	public function test_unknown_event_is_ignored(): void {
		Functions\expect( 'wc_get_order' )->never();

		self::assertFalse( $this->service->handle( self::ORDER_ID, 'in_transit' ) );
	}

	public function test_missing_order_is_ignored(): void {
		Functions\expect( 'wc_get_order' )->once()->with( self::ORDER_ID )->andReturn( false );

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
			'string solta'        => array( 'posted', array( 'posted:' . self::TRACKING_CODE ) ),
			'json em string'      => array( '["posted"]', array( 'posted:' . self::TRACKING_CODE ) ),
			'valores não string'  => array( array( 1, null, 'problem', array( 'x' ) ), array( 'problem', 'posted:' . self::TRACKING_CODE ) ),
			'array associativo'   => array( array( 'a' => 'problem' ), array( 'problem', 'posted:' . self::TRACKING_CODE ) ),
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

		self::assertSame( array( 'posted:' . self::TRACKING_CODE ), $this->savedMeta[ ShipmentEventService::NOTIFIED_EVENTS_META ] );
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
	 * @param array<string, mixed> $meta Metas já existentes no pedido.
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function givenOrder( array $meta = array() ) {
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
		$order->allows( 'get_billing_email' )->andReturn( 'comprador@example.com' );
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

	public function test_new_tracking_code_notifies_the_same_event_again(): void {
		$this->givenOrder( array( ShipmentEventService::NOTIFIED_EVENTS_META => array( 'posted:OLD000000BR' ) ) );
		$this->givenMailer();

		self::assertTrue( $this->service->handle( self::ORDER_ID, 'posted' ) );
		self::assertSame( array( 'posted:OLD000000BR', 'posted:' . self::TRACKING_CODE ), $this->savedMeta[ ShipmentEventService::NOTIFIED_EVENTS_META ] );
		self::assertCount( 1, \WC_Email::$sent );
	}
}
