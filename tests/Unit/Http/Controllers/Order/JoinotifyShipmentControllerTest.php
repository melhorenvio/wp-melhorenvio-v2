<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Http\Controllers\Order;

use Brain\Monkey\Functions;
use MelhorEnvio\Http\Controllers\Order\JoinotifyShipmentController;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Tests\TestCase;
use Mockery;

final class JoinotifyShipmentControllerTest extends TestCase {

	private JoinotifyShipmentController $controller;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\stubTranslationFunctions();

		$this->controller = new JoinotifyShipmentController( new ShipmentEventRegistry(), new ShipmentOrderData() );
	}

	public function test_does_not_register_outside_integrador_mode(): void {
		Functions\when( 'get_option' )->justReturn( 'legacy' );

		$this->controller->register();

		self::assertFalse( has_filter( 'Joinotify/Builder/Get_All_Triggers', array( $this->controller, 'addTriggers' ) ) );
		self::assertFalse( has_action( 'melhor_envio_shipment_event', array( $this->controller, 'dispatchTrigger' ) ) );
	}

	public function test_register_hooks_after_joinotify_woocommerce_integration(): void {
		Functions\when( 'get_option' )->justReturn( 'integrador' );

		$this->controller->register();

		self::assertSame( 20, has_filter( 'Joinotify/Builder/Get_All_Triggers', array( $this->controller, 'addTriggers' ) ) );
		self::assertSame( 20, has_filter( 'Joinotify/Builder/Placeholders_List', array( $this->controller, 'addPlaceholders' ) ) );
		self::assertSame( 10, has_action( 'melhor_envio_shipment_event', array( $this->controller, 'dispatchTrigger' ) ) );
	}

	public function test_appends_triggers_to_woocommerce_context(): void {
		$existing = array( 'data_trigger' => 'woocommerce_new_order' );

		$triggers = $this->controller->addTriggers( array( 'woocommerce' => array( $existing ) ) );

		self::assertSame( $existing, $triggers['woocommerce'][0] );
		self::assertSame(
			array( 'melhor_envio_shipment_posted', 'melhor_envio_shipment_delivered', 'melhor_envio_shipment_problem' ),
			array_column( array_slice( $triggers['woocommerce'], 1 ), 'data_trigger' )
		);
		self::assertSame( 'Melhor Envio: Postado', $triggers['woocommerce'][1]['title'] );
	}

	public function test_placeholders_resolve_from_trigger_payload(): void {
		$shippingItem = Mockery::mock( 'WC_Order_Item_Shipping' );
		$shippingItem->allows( 'get_meta' )->andReturn( 'Correios' );

		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) {
				return ShipmentOrderData::TRACKING_CODE_META === $key ? 'AA123456789BR' : '';
			}
		);
		$order->allows( 'get_shipping_methods' )->andReturn( array( $shippingItem ) );

		Functions\expect( 'wc_get_order' )->once()->with( 55 )->andReturn( $order );

		$placeholders = $this->controller->addPlaceholders(
			array( 'woocommerce' => array( '{{ wc_billing_phone }}' => array() ) ),
			array(
				'hook'     => 'melhor_envio_shipment_problem',
				'order_id' => 55,
			)
		);

		$ours = $placeholders['woocommerce'];
		self::assertArrayHasKey( '{{ wc_billing_phone }}', $ours );
		self::assertSame( 'AA123456789BR', $ours['{{ melhor_envio_tracking_code }}']['replacement']['production'] );
		self::assertSame( 'Correios', $ours['{{ melhor_envio_carrier }}']['replacement']['production'] );
		self::assertSame( 'Problema na entrega', $ours['{{ melhor_envio_shipment_status }}']['replacement']['production'] );
		self::assertContains( 'melhor_envio_shipment_posted', $ours['{{ melhor_envio_tracking_url }}']['triggers'] );
	}

	public function test_placeholders_are_empty_outside_our_triggers(): void {
		Functions\expect( 'wc_get_order' )->never();

		$placeholders = $this->controller->addPlaceholders( array(), array( 'hook' => 'woocommerce_new_order', 'order_id' => 55 ) );

		self::assertSame( '', $placeholders['woocommerce']['{{ melhor_envio_tracking_code }}']['replacement']['production'] );
	}

	public function test_dispatch_is_noop_without_joinotify(): void {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldNotReceive( 'get_id' );

		$this->controller->dispatchTrigger( $order, 'posted' );

		self::assertFalse( function_exists( 'joinotify_dispatch_trigger' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_dispatches_joinotify_trigger_with_order_id(): void {
		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_id' )->andReturn( 55 );

		Functions\expect( 'joinotify_dispatch_trigger' )
			->once()
			->with( 'melhor_envio_shipment_posted', 'woocommerce', array( 'order_id' => 55 ) );

		$this->controller->dispatchTrigger( $order, 'posted' );
		$this->controller->dispatchTrigger( $order, 'in_transit' );

		$this->assertMockExpectationsMet();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_joinotify_failure_is_logged_and_not_propagated(): void {
		Functions\expect( 'joinotify_dispatch_trigger' )->once()->andThrow( new \RuntimeException( 'api do whatsapp fora' ) );

		$logger = \Mockery::mock( 'WC_Logger' );
		$logger->expects( 'error' )->once()->with( \Mockery::pattern( '/api do whatsapp fora/' ), array( 'source' => 'melhor-envio' ) );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );

		$order = \Mockery::mock( 'WC_Order' );
		$order->allows( 'get_id' )->andReturn( 123 );

		$this->controller->dispatchTrigger( $order, 'posted' );
	}

}
