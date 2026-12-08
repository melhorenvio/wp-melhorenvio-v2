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

	private ShipmentMetaEventController $controller;

	protected function setUp(): void {
		parent::setUp();

		$orderData        = new ShipmentOrderData();
		$this->controller = new ShipmentMetaEventController( new ShipmentEventService( new ShipmentEventRegistry(), $orderData ), $orderData );
	}

	public function test_registers_on_rest_order_save_in_integrador_mode(): void {
		Functions\when( 'get_option' )->justReturn( 'integrador' );

		$this->controller->register();

		self::assertSame( 10, has_action( 'woocommerce_rest_insert_shop_order_object', array( $this->controller, 'onOrderSaved' ) ) );
	}

	public function test_does_not_register_outside_integrador_mode(): void {
		Functions\when( 'get_option' )->justReturn( 'legacy' );

		$this->controller->register();

		self::assertFalse( has_action( 'woocommerce_rest_insert_shop_order_object', array( $this->controller, 'onOrderSaved' ) ) );
	}

	public function test_posted_meta_write_notifies_posted(): void {
		$order = $this->mockOrder( array( ShipmentOrderData::TRACKING_CODE_META => 'AA123456789BR' ) );

		Actions\expectDone( 'melhor_envio_shipment_posted' )->once();
		Actions\expectDone( 'melhor_envio_shipment_delivered' )->never();

		$this->controller->onOrderSaved( $order, $this->requestWithMeta( '_melhor_envio_tracking_code' ) );
	}

	public function test_delivered_meta_write_notifies_delivered_once_posted_was_notified(): void {
		$order = $this->mockOrder(
			array(
				ShipmentOrderData::TRACKING_CODE_META => 'AA123456789BR',
				ShipmentOrderData::DELIVERED_AT_META  => '2026-12-08T10:00:00-03:00',
				ShipmentEventService::HOOKED_EVENTS_META => array( 'posted' ),
			)
		);

		Actions\expectDone( 'melhor_envio_shipment_posted' )->never();
		Actions\expectDone( 'melhor_envio_shipment_delivered' )->once();

		$this->controller->onOrderSaved( $order, $this->requestWithMeta( '_melhor_envio_delivered_at' ) );
	}

	public function test_ignores_writes_that_do_not_touch_shipment_meta(): void {
		$order = $this->mockOrder( array( ShipmentOrderData::TRACKING_CODE_META => 'AA123456789BR' ) );

		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		$this->controller->onOrderSaved( $order, $this->requestWithMeta( '_billing_cellphone' ) );
		$this->controller->onOrderSaved( $order, new \WP_REST_Request( 'POST', '/wc/v3/orders/123' ) );
	}

	public function test_ignores_shipment_meta_write_without_tracking_code(): void {
		$order = $this->mockOrder( array() );

		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		$this->controller->onOrderSaved( $order, $this->requestWithMeta( '_melhor_envio_posted_at' ) );
	}

	public function test_ignores_non_order_objects(): void {
		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		$this->controller->onOrderSaved( null, $this->requestWithMeta( '_melhor_envio_tracking_code' ) );
		$this->controller->onOrderSaved( $this->mockOrder( array( ShipmentOrderData::TRACKING_CODE_META => 'X' ) ), null );
	}

	private function requestWithMeta( string $key ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/wc/v3/orders/123' );
		$request->set_param( 'meta_data', array( array( 'key' => $key, 'value' => 'x' ) ) );

		return $request;
	}

	/**
	 * @param array<string, mixed> $meta
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function mockOrder( array $meta ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_id' )->andReturn( 123 );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( $meta ) {
				return $meta[ $key ] ?? '';
			}
		);
		$order->allows( 'get_shipping_methods' )->andReturn( array() );
		$order->allows( 'update_meta_data' );
		$order->allows( 'save_meta_data' );

		return $order;
	}
}
