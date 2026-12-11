<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Shipment;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Shipment\OrderTrackingViewData;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentEventService;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Tests\TestCase;
use Mockery;

final class OrderTrackingViewDataTest extends TestCase {

	private const TRACKING_CODE = 'AA123456789BR';
	private const TRACKING_URL  = 'https://melhorrastreio.com.br/rastreio/AA123456789BR';

	private OrderTrackingViewData $viewData;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\stubTranslationFunctions();
		Functions\when( 'wp_timezone' )->alias(
			static function (): \DateTimeZone {
				return new \DateTimeZone( 'America/Sao_Paulo' );
			}
		);
		Functions\when( 'wc_format_datetime' )->alias(
			static function ( $date ): string {
				return $date instanceof \WC_DateTime ? $date->date_i18n( 'd/m/Y' ) : '';
			}
		);

		$this->viewData = new OrderTrackingViewData( new ShipmentEventRegistry(), new ShipmentOrderData() );
	}

	public function test_posted_order_builds_one_shipment_with_formatted_date(): void {
		$order = $this->mockOrder(
			'processing',
			array(
				ShipmentOrderData::TRACKING_CODE_META     => self::TRACKING_CODE,
				ShipmentOrderData::TRACKING_URL_META      => self::TRACKING_URL,
				ShipmentEventService::SHIPMENT_STATUS_META => 'posted',
				ShipmentOrderData::POSTED_AT_META         => '2026-12-01 09:30:00',
			)
		);

		self::assertSame(
			array(
				'shipments'  => array(
					array(
						'tracking_code' => self::TRACKING_CODE,
						'tracking_url'  => self::TRACKING_URL,
						'carrier'       => 'Correios',
						'status'        => 'posted',
						'status_label'  => 'Postado',
						'posted_at'     => '01/12/2026',
						'delivered_at'  => '',
						'problem_at'    => '',
					),
				),
				'is_pending' => false,
			),
			$this->viewData->build( $order )
		);
		self::assertTrue( $this->viewData->isDisplayedByDefault( $order ) );
	}

	public function test_delivered_order_shows_delivered_status_even_when_completed(): void {
		$order = $this->mockOrder(
			'completed',
			$this->trackedMeta(
				array(
					ShipmentEventService::SHIPMENT_STATUS_META => 'delivered',
					ShipmentOrderData::DELIVERED_AT_META      => '2026-12-05T14:00:00-03:00',
				)
			)
		);

		$shipment = $this->viewData->build( $order )['shipments'][0];

		self::assertSame( 'delivered', $shipment['status'] );
		self::assertSame( 'Entregue', $shipment['status_label'] );
		self::assertSame( '05/12/2026', $shipment['delivered_at'] );
		self::assertTrue( $this->viewData->isDisplayedByDefault( $order ) );
	}

	public function test_problem_keeps_tracking_link(): void {
		$order = $this->mockOrder(
			'processing',
			$this->trackedMeta(
				array(
					ShipmentEventService::SHIPMENT_STATUS_META => 'problem',
					ShipmentOrderData::PROBLEM_AT_META        => '2026-12-03T10:00:00-03:00',
				)
			)
		);

		$shipment = $this->viewData->build( $order )['shipments'][0];

		self::assertSame( 'Problema na entrega', $shipment['status_label'] );
		self::assertSame( '03/12/2026', $shipment['problem_at'] );
		self::assertSame( self::TRACKING_URL, $shipment['tracking_url'] );
	}

	/**
	 * @dataProvider statusesWithoutStatusMeta
	 *
	 * @param array<string, string> $meta
	 */
	public function test_status_without_status_meta_comes_from_dates( array $meta, string $expected ): void {
		$order = $this->mockOrder( 'processing', $this->trackedMeta( $meta ) );

		self::assertSame( $expected, $this->viewData->build( $order )['shipments'][0]['status'] );
	}

	public function statusesWithoutStatusMeta(): array {
		return array(
			'entregue vence problema'      => array(
				array(
					ShipmentOrderData::DELIVERED_AT_META => '2026-12-05 14:00:00',
					ShipmentOrderData::PROBLEM_AT_META   => '2026-12-03 10:00:00',
				),
				'delivered',
			),
			'problema'                     => array( array( ShipmentOrderData::PROBLEM_AT_META => '2026-12-03 10:00:00' ), 'problem' ),
			'só o código'                  => array( array(), 'posted' ),
			'status desconhecido na meta'  => array(
				array(
					ShipmentEventService::SHIPMENT_STATUS_META => 'in_transit',
					ShipmentOrderData::PROBLEM_AT_META        => '2026-12-03 10:00:00',
				),
				'problem',
			),
		);
	}

	public function test_tracking_url_outside_melhor_rastreio_is_rebuilt_from_code(): void {
		$order = $this->mockOrder(
			'processing',
			array(
				ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE,
				ShipmentOrderData::TRACKING_URL_META  => 'https://melhorenvio.com.br/imprimir/etiqueta.pdf',
			)
		);

		self::assertSame( self::TRACKING_URL, $this->viewData->build( $order )['shipments'][0]['tracking_url'] );
	}

	public function test_processing_order_without_code_awaits_posting(): void {
		$order = $this->mockOrder(
			'processing',
			array(
				ShipmentEventService::TRACKING_ITEMS_META => array(
					array(
						'custom_tracking_provider' => ShipmentEventService::TRACKING_PROVIDER,
						'tracking_number'          => 'OLD',
					),
				),
			)
		);

		self::assertSame(
			array(
				'shipments'  => array(),
				'is_pending' => true,
			),
			$this->viewData->build( $order )
		);
	}

	/**
	 * @dataProvider orderStatusesWithoutPendingNotice
	 */
	public function test_order_without_code_outside_processing_has_nothing_to_show( string $status ): void {
		self::assertNull( $this->viewData->build( $this->mockOrder( $status, array() ) ) );
	}

	public function orderStatusesWithoutPendingNotice(): array {
		return array(
			'pending'   => array( 'pending' ),
			'on-hold'   => array( 'on-hold' ),
			'failed'    => array( 'failed' ),
			'completed' => array( 'completed' ),
			'cancelled' => array( 'cancelled' ),
			'refunded'  => array( 'refunded' ),
		);
	}

	/**
	 * @dataProvider hiddenOrderStatuses
	 */
	public function test_order_with_code_in_hidden_status_is_not_displayed_by_default( string $status ): void {
		$order = $this->mockOrder( $status, $this->trackedMeta() );

		self::assertNotNull( $this->viewData->build( $order ) );
		self::assertFalse( $this->viewData->isDisplayedByDefault( $order ) );
	}

	public function hiddenOrderStatuses(): array {
		return array(
			'on-hold'   => array( 'on-hold' ),
			'cancelled' => array( 'cancelled' ),
			'refunded'  => array( 'refunded' ),
		);
	}

	/**
	 * @dataProvider ordersWithoutShipping
	 *
	 * @param array<int, array{0: string, 1: string}> $shippingLines
	 */
	public function test_order_without_physical_shipping_has_nothing_to_show( array $shippingLines ): void {
		self::assertNull( $this->viewData->build( $this->mockOrder( 'processing', array(), $shippingLines ) ) );
	}

	public function ordersWithoutShipping(): array {
		return array(
			'sem linha de frete' => array( array() ),
			'retirada local'     => array( array( array( 'local_pickup', '' ) ) ),
			'ponto de retirada'  => array( array( array( 'pickup_location', '' ), array( 'local_pickup', '' ) ) ),
		);
	}

	public function test_pickup_plus_physical_shipping_awaits_posting(): void {
		$order = $this->mockOrder( 'processing', array(), array( array( 'local_pickup', '' ), array( 'flat_rate', '' ) ) );

		self::assertTrue( $this->viewData->build( $order )['is_pending'] );
	}

	public function test_tracking_from_another_provider_does_not_await_posting(): void {
		$order = $this->mockOrder(
			'processing',
			array(
				ShipmentEventService::TRACKING_ITEMS_META => array(
					array(
						'tracking_provider' => 'correios',
						'tracking_number'   => 'BB987654321BR',
					),
				),
			)
		);

		self::assertNull( $this->viewData->build( $order ) );
	}

	public function test_missing_carrier_and_invalid_date_are_empty(): void {
		$order = $this->mockOrder(
			'processing',
			$this->trackedMeta( array( ShipmentOrderData::POSTED_AT_META => 'abc' ) ),
			array( array( 'melhor_envio', '' ) )
		);

		$shipment = $this->viewData->build( $order )['shipments'][0];

		self::assertSame( '', $shipment['carrier'] );
		self::assertSame( '', $shipment['posted_at'] );
		self::assertSame( self::TRACKING_CODE, $shipment['tracking_code'] );
		self::assertSame( 'Postado', $shipment['status_label'] );
	}

	public function test_date_is_shown_in_store_timezone(): void {
		$order = $this->mockOrder( 'processing', $this->trackedMeta( array( ShipmentOrderData::POSTED_AT_META => '2026-12-05T01:00:00Z' ) ) );

		self::assertSame( '04/12/2026', $this->viewData->build( $order )['shipments'][0]['posted_at'] );
	}

	public function test_delivered_status_without_code_shows_status_without_link(): void {
		$order = $this->mockOrder(
			'completed',
			array(
				ShipmentEventService::SHIPMENT_STATUS_META => 'delivered',
				ShipmentOrderData::DELIVERED_AT_META      => '2026-12-05 14:00:00',
			)
		);

		$shipment = $this->viewData->build( $order )['shipments'][0];

		self::assertSame( '', $shipment['tracking_code'] );
		self::assertSame( '', $shipment['tracking_url'] );
		self::assertSame( 'Entregue', $shipment['status_label'] );
		self::assertSame( '05/12/2026', $shipment['delivered_at'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_shipment_tracking_plugin_with_current_code_hides_by_default(): void {
		Functions\when( 'wc_st_add_tracking_number' )->justReturn( null );

		self::assertFalse( $this->viewData->isDisplayedByDefault( $this->mockOrder( 'processing', $this->trackedMetaWithItem( self::TRACKING_CODE ) ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_advanced_shipment_tracking_with_current_code_hides_by_default(): void {
		Functions\when( 'ast_get_tracking_items' )->justReturn( array() );

		self::assertFalse( $this->viewData->isDisplayedByDefault( $this->mockOrder( 'processing', $this->trackedMetaWithItem( self::TRACKING_CODE ) ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_advanced_shipment_tracking_is_detected_by_class(): void {
		eval( 'class WC_Advanced_Shipment_Tracking_Actions {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged

		self::assertFalse( $this->viewData->isDisplayedByDefault( $this->mockOrder( 'processing', $this->trackedMetaWithItem( self::TRACKING_CODE ) ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_tracking_plugin_without_item_keeps_section(): void {
		Functions\when( 'wc_st_add_tracking_number' )->justReturn( null );

		self::assertTrue( $this->viewData->isDisplayedByDefault( $this->mockOrder( 'processing', $this->trackedMeta() ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_tracking_plugin_with_item_of_previous_code_keeps_section(): void {
		Functions\when( 'ast_get_tracking_items' )->justReturn( array() );

		self::assertTrue( $this->viewData->isDisplayedByDefault( $this->mockOrder( 'processing', $this->trackedMetaWithItem( 'OLD123BR' ) ) ) );
	}

	public function test_tracking_item_without_tracking_plugin_keeps_section(): void {
		self::assertFalse( function_exists( 'wc_st_add_tracking_number' ) );
		self::assertTrue( $this->viewData->isDisplayedByDefault( $this->mockOrder( 'processing', $this->trackedMetaWithItem( self::TRACKING_CODE ) ) ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function trackedMetaWithItem( string $itemCode ): array {
		return $this->trackedMeta(
			array(
				ShipmentEventService::TRACKING_ITEMS_META => array(
					array(
						'custom_tracking_provider' => ShipmentEventService::TRACKING_PROVIDER,
						'tracking_number'          => $itemCode,
					),
				),
			)
		);
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function trackedMeta( array $extra = array() ): array {
		return array_merge(
			array(
				ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE,
				ShipmentOrderData::TRACKING_URL_META  => self::TRACKING_URL,
			),
			$extra
		);
	}

	/**
	 * @param array<string, mixed>                    $meta
	 * @param array<int, array{0: string, 1: string}> $shippingLines Método e me_company_name de cada linha de frete.
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function mockOrder( string $status, array $meta, array $shippingLines = array( array( 'melhor_envio', 'Correios' ) ) ) {
		$items = array_map(
			static function ( array $line ) {
				$item = Mockery::mock( 'WC_Order_Item_Shipping' );
				$item->allows( 'get_method_id' )->andReturn( $line[0] );
				$item->allows( 'get_meta' )->with( 'me_company_name', true )->andReturn( $line[1] );

				return $item;
			},
			$shippingLines
		);

		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_status' )->andReturn( $status );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( $meta ) {
				return $meta[ $key ] ?? '';
			}
		);
		$order->allows( 'get_shipping_methods' )->andReturn( $items );

		return $order;
	}
}
