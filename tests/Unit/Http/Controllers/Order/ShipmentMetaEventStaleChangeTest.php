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

/**
 * Reprodução (fora da suíte): pre_insert registra a mudança, o update não chega ao
 * woocommerce_rest_insert_shop_order_object (ex.: filtro de outro plugin no pre_insert devolve
 * WP_Error, ou WC_Data_Exception no save, dentro de um POST /orders/batch) e um update seguinte
 * do mesmo pedido, sem mudança nas metas de envio, consome a mudança velha.
 */
final class ShipmentMetaEventStaleChangeTest extends TestCase {

	public function test_failed_update_does_not_leave_a_stale_change_for_the_next_save(): void {
		Functions\when( 'get_option' )->justReturn( 'integrador' );
		$controller = new ShipmentMetaEventController( new ShipmentEventService( new ShipmentEventRegistry(), new ShipmentOrderData() ) );

		$changed        = new \WC_Meta_Data( array( 'id' => 10, 'key' => ShipmentOrderData::TRACKING_CODE_META, 'value' => 'QA000000001BR' ) );
		$changed->value = 'QA000000009BR';
		$controller->captureChangedMeta( $this->order( array( $changed ) ) );

		$untouched = new \WC_Meta_Data( array( 'id' => 10, 'key' => ShipmentOrderData::TRACKING_CODE_META, 'value' => 'QA000000001BR' ) );
		$order     = $this->order( array( $untouched ) );

		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		self::assertSame( $order, $controller->captureChangedMeta( $order ) );
		$controller->onOrderSaved( $order );
	}

	private function order( array $metaData ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_id' )->andReturn( 77 );
		$order->allows( 'get_meta_data' )->andReturn( $metaData );
		$order->allows( 'get_meta' )->andReturnUsing( static fn( string $key ) => ShipmentOrderData::TRACKING_CODE_META === $key ? 'QA000000001BR' : '' );
		$order->allows( 'get_shipping_methods' )->andReturn( array() );
		$order->allows( 'update_meta_data' );
		$order->allows( 'save_meta_data' );

		return $order;
	}
}
