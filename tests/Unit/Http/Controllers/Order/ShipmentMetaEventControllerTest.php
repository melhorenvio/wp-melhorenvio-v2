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

final class ShipmentMetaEventControllerTest extends TestCase {

	private const ORDER_ID = 123;

	private ShipmentMetaEventController $controller;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );

		$this->controller = new ShipmentMetaEventController( new ShipmentEventService( new ShipmentEventRegistry(), new ShipmentOrderData() ) );
	}

	public function test_registers_around_the_rest_order_save_in_integrador_mode(): void {
		Functions\when( 'get_option' )->justReturn( 'integrador' );

		$this->controller->register();

		self::assertSame( 10, has_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this->controller, 'captureChangedMeta' ) ) );
		self::assertSame( 10, has_action( 'woocommerce_rest_insert_shop_order_object', array( $this->controller, 'onOrderSaved' ) ) );
	}

	public function test_does_not_register_outside_integrador_mode(): void {
		Functions\when( 'get_option' )->justReturn( 'legacy' );

		$this->controller->register();

		self::assertFalse( has_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this->controller, 'captureChangedMeta' ) ) );
		self::assertFalse( has_action( 'woocommerce_rest_insert_shop_order_object', array( $this->controller, 'onOrderSaved' ) ) );
	}

	public function test_new_tracking_code_notifies_posted(): void {
		$code  = new \WC_Meta_Data( array( 'key' => ShipmentOrderData::TRACKING_CODE_META, 'value' => 'AA123456789BR' ) );
		$order = $this->mockOrder( array( $code ) );

		Actions\expectDone( 'melhor_envio_shipment_posted' )->once();
		Actions\expectDone( 'melhor_envio_shipment_delivered' )->never();

		$this->save( $order );
	}

	public function test_changed_tracking_code_notifies_posted(): void {
		$code        = new \WC_Meta_Data( array( 'id' => 10, 'key' => ShipmentOrderData::TRACKING_CODE_META, 'value' => 'OLD' ) );
		$code->value = 'AA123456789BR';
		$order       = $this->mockOrder( array( $code ) );

		Actions\expectDone( 'melhor_envio_shipment_posted' )->once();

		$this->save( $order );
	}

	public function test_delivery_write_notifies_only_delivered_even_without_posted_marker(): void {
		$code      = new \WC_Meta_Data( array( 'id' => 10, 'key' => ShipmentOrderData::TRACKING_CODE_META, 'value' => 'AA123456789BR' ) );
		$delivered = new \WC_Meta_Data( array( 'key' => ShipmentOrderData::DELIVERED_AT_META, 'value' => '2026-12-08T10:00:00-03:00' ) );
		$order     = $this->mockOrder( array( $code, $delivered ) );

		Actions\expectDone( 'melhor_envio_shipment_posted' )->never();
		Actions\expectDone( 'melhor_envio_shipment_delivered' )->once();

		$this->save( $order );
	}

	public function test_problem_write_notifies_only_problem(): void {
		$code    = new \WC_Meta_Data( array( 'id' => 10, 'key' => ShipmentOrderData::TRACKING_CODE_META, 'value' => 'AA123456789BR' ) );
		$problem = new \WC_Meta_Data( array( 'key' => ShipmentOrderData::PROBLEM_AT_META, 'value' => '2026-12-08T10:00:00-03:00' ) );
		$order   = $this->mockOrder( array( $code, $problem ) );

		Actions\expectDone( 'melhor_envio_shipment_problem' )->once();
		Actions\expectDone( 'melhor_envio_shipment_posted' )->never();

		$this->save( $order );
	}

	public function test_rewriting_the_same_shipment_meta_notifies_nothing(): void {
		$code      = new \WC_Meta_Data( array( 'id' => 10, 'key' => ShipmentOrderData::TRACKING_CODE_META, 'value' => 'AA123456789BR' ) );
		$delivered = new \WC_Meta_Data( array( 'id' => 11, 'key' => ShipmentOrderData::DELIVERED_AT_META, 'value' => '2026-10-01' ) );

		$code->value      = 'AA123456789BR';
		$delivered->value = '2026-10-01';

		$order = $this->mockOrder( array( $code, $delivered ) );

		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		$this->save( $order );
	}

	public function test_other_meta_changes_notify_nothing(): void {
		$code  = new \WC_Meta_Data( array( 'id' => 10, 'key' => ShipmentOrderData::TRACKING_CODE_META, 'value' => 'AA123456789BR' ) );
		$phone = new \WC_Meta_Data( array( 'key' => '_billing_cellphone', 'value' => '11999999999' ) );
		$order = $this->mockOrder( array( $code, $phone ) );

		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		$this->save( $order );
	}

	public function test_cleared_tracking_code_notifies_nothing(): void {
		$code        = new \WC_Meta_Data( array( 'id' => 10, 'key' => ShipmentOrderData::TRACKING_CODE_META, 'value' => 'AA123456789BR' ) );
		$code->value = '';
		$order       = $this->mockOrder( array( $code ) );

		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		$this->save( $order );
	}

	public function test_order_creation_and_non_orders_are_ignored(): void {
		$code  = new \WC_Meta_Data( array( 'key' => ShipmentOrderData::TRACKING_CODE_META, 'value' => 'AA123456789BR' ) );
		$order = $this->mockOrder( array( $code ), 0 );

		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		self::assertSame( $order, $this->controller->captureChangedMeta( $order ) );
		$this->controller->onOrderSaved( $order );

		self::assertNull( $this->controller->captureChangedMeta( null ) );
		$this->controller->onOrderSaved( null );
	}

	public function test_changes_are_consumed_by_the_save(): void {
		$code  = new \WC_Meta_Data( array( 'key' => ShipmentOrderData::TRACKING_CODE_META, 'value' => 'AA123456789BR' ) );
		$order = $this->mockOrder( array( $code ) );

		Actions\expectDone( 'melhor_envio_shipment_posted' )->once();

		$this->save( $order );
		$this->controller->onOrderSaved( $order );
	}

	private function save( \WC_Order $order ): void {
		self::assertSame( $order, $this->controller->captureChangedMeta( $order ) );
		$this->controller->onOrderSaved( $order );
	}

	/**
	 * @param \WC_Meta_Data[] $metaData
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function mockOrder( array $metaData, int $id = self::ORDER_ID ) {
		$values = array();

		foreach ( $metaData as $meta ) {
			$values[ $meta->key ] = $meta->value;
		}

		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_id' )->andReturn( $id );
		$order->allows( 'get_meta_data' )->andReturn( $metaData );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( $values ) {
				return $values[ $key ] ?? '';
			}
		);
		$order->allows( 'get_shipping_methods' )->andReturn( array() );
		$order->allows( 'update_meta_data' );
		$order->allows( 'save_meta_data' );

		return $order;
	}
}
