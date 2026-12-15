<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Order;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Order\OrderItemsBuilderService;
use MelhorEnvio\Services\Order\OrderShippingSnapshotBuilderService;
use MelhorEnvio\Services\Settings\IntegradorSettingsService;
use MelhorEnvio\Services\Shipping\CartItemsBuilderService;
use MelhorEnvio\Tests\TestCase;
use Mockery;

/**
 * OrderItemsBuilderService (and its own deps) are final, so the real chain is used and the
 * products are fed through mocked order line items.
 */
final class OrderShippingSnapshotBuilderServiceTest extends TestCase {

	private const NOW = '2026-10-08 12:00:00';

	private OrderShippingSnapshotBuilderService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->service = new OrderShippingSnapshotBuilderService(
			new OrderItemsBuilderService( new CartItemsBuilderService( new IntegradorSettingsService() ) )
		);

		Functions\when( 'get_option' )->alias(
			static function ( $name, $default = false ) {
				$options = array(
					'melhor_envio_integrador_settings' => array(
						'dimensions_default' => array(
							'width'  => 10,
							'height' => 5,
							'length' => 20,
							'weight' => 1,
						),
					),
				);

				return $options[ $name ] ?? $default;
			}
		);
		Functions\when( 'wc_get_weight' )->returnArg( 1 );
		Functions\when( 'wc_get_dimension' )->returnArg( 1 );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'current_time' )->justReturn( self::NOW );
	}

	public function test_builds_complete_snapshot(): void {
		$lineItem = $this->mockLineItem( 501, 'Camiseta', $this->mockProduct( 10, array( '15.4', '4.6', '25.5', '0.8' ) ), 2, 100.0 );
		$order    = $this->mockOrder(
			array( $lineItem ),
			array( $this->mockShippingItem( 'melhor_envio', $this->serviceMeta(), '23.90' ) ),
			array(
				'_me_invoice_key'       => '35240612345678000190550010000001231234567890',
				'_me_invoice_xml_danfe' => '<nfe/>',
				'melhorenvio_status_v2' => array(
					'order_id'    => 'abc-123',
					'purchase_id' => 'pur-1',
					'protocol'    => 'ORD-2026',
					'status'      => 'paid',
				),
			)
		);

		self::assertSame(
			array(
				'service_id'        => 2,
				'service_name'      => 'SEDEX',
				'company_id'        => 1,
				'company_name'      => 'Correios',
				'price'             => '23.90',
				'delivery_time'     => 3,
				'me_purchase'       => array(
					'order_id'    => 'abc-123',
					'purchase_id' => 'pur-1',
					'protocol'    => 'ORD-2026',
					'status'      => 'paid',
				),
				'date_quotation'    => self::NOW,
				'invoice_key'       => '35240612345678000190550010000001231234567890',
				'invoice_xml_danfe' => '<nfe/>',
				'products'          => array(
					array(
						'id'              => 501,
						'product_id'      => 10,
						'name'            => 'Camiseta',
						'quantity'        => 2,
						'price'           => 50.0,
						'weight'          => 0.8,
						'height'          => 5,
						'width'           => 15,
						'length'          => 26,
						'insurance_value' => 50.0,
					),
				),
			),
			$this->service->buildSnapshot( $order )
		);
	}

	public function test_service_data_is_empty_without_shipping_items(): void {
		$snapshot = $this->service->buildSnapshot( $this->mockOrder( array(), array(), array() ) );

		self::assertSame( $this->emptyServiceData(), $this->serviceData( $snapshot ) );
	}

	public function test_service_data_is_empty_for_other_shipping_methods(): void {
		$order = $this->mockOrder( array(), array( $this->mockShippingItem( 'flat_rate', $this->serviceMeta(), '10.00' ) ), array() );

		self::assertSame( $this->emptyServiceData(), $this->serviceData( $this->service->buildSnapshot( $order ) ) );
	}

	public function test_service_data_is_empty_when_service_id_is_missing(): void {
		$order = $this->mockOrder( array(), array( $this->mockShippingItem( 'melhor_envio', array(), '10.00' ) ), array() );

		self::assertSame( $this->emptyServiceData(), $this->serviceData( $this->service->buildSnapshot( $order ) ) );
	}

	public function test_service_data_is_resolved_from_legacy_shipping_method(): void {
		$order = $this->mockOrder(
			array(),
			array(
				$this->mockShippingItem(
					'melhorenvio_correios_pac',
					array(
						'delivery_time' => '(13 a 15 dias úteis)',
						'price'         => 'R$33,01',
						'company'       => 'Correios',
					),
					'33.01'
				),
			),
			array()
		);

		self::assertSame(
			array(
				'service_id'    => 1,
				'service_name'  => 'PAC',
				'company_id'    => 1,
				'company_name'  => 'Correios',
				'price'         => '33.01',
				'delivery_time' => 15,
			),
			$this->serviceData( $this->service->buildSnapshot( $order ) )
		);
	}

	/**
	 * @dataProvider legacyDeliveryTimeLabels
	 */
	public function test_legacy_delivery_time_uses_largest_day_count( string $label, int $expected ): void {
		$order = $this->mockOrder(
			array(),
			array( $this->mockShippingItem( 'melhorenvio_jadlog_package', array( 'delivery_time' => $label ), '20.00' ) ),
			array()
		);

		self::assertSame( $expected, $this->service->buildSnapshot( $order )['delivery_time'] );
	}

	public function legacyDeliveryTimeLabels(): array {
		return array(
			'range'      => array( ' (5 a 8 dias úteis)', 8 ),
			'single day' => array( ' (1 dia útil)', 1 ),
			'same days'  => array( ' (4 dias úteis)', 4 ),
			'unknown'    => array( ' (*)', 0 ),
			'missing'    => array( '', 0 ),
		);
	}

	public function test_legacy_company_uses_api_naming_regardless_of_item_meta(): void {
		$order = $this->mockOrder(
			array(),
			array( $this->mockShippingItem( 'melhorenvio_totalexpress_standard', array( 'company' => 'TotalExpress' ), '20.00' ) ),
			array()
		);

		$snapshot = $this->service->buildSnapshot( $order );

		self::assertSame( 35, $snapshot['service_id'] );
		self::assertSame( 'Standard', $snapshot['service_name'] );
		self::assertSame( 8, $snapshot['company_id'] );
		self::assertSame( 'Total Express', $snapshot['company_name'] );
	}

	/**
	 * @dataProvider unmappedLegacyMethods
	 */
	public function test_service_data_is_empty_for_unmapped_legacy_method( string $methodId ): void {
		$order = $this->mockOrder( array(), array( $this->mockShippingItem( $methodId, array(), '10.00' ) ), array() );

		self::assertSame( $this->emptyServiceData(), $this->serviceData( $this->service->buildSnapshot( $order ) ) );
	}

	public function unmappedLegacyMethods(): array {
		return array(
			'discontinued' => array( 'melhorenvio_via_brasil_aereo' ),
			'unknown'      => array( 'melhorenvio_unknown' ),
		);
	}

	public function test_only_first_shipping_item_is_considered(): void {
		$order = $this->mockOrder(
			array(),
			array(
				7 => $this->mockShippingItem( 'local_pickup', array(), '0' ),
				8 => $this->mockShippingItem( 'melhor_envio', $this->serviceMeta(), '23.90' ),
			),
			array()
		);

		self::assertSame( $this->emptyServiceData(), $this->serviceData( $this->service->buildSnapshot( $order ) ) );
	}

	/**
	 * @dataProvider statusWithoutPurchase
	 *
	 * @param mixed $status
	 */
	public function test_me_purchase_is_null_without_purchased_order( $status ): void {
		$snapshot = $this->service->buildSnapshot( $this->mockOrder( array(), array(), array( 'melhorenvio_status_v2' => $status ) ) );

		self::assertNull( $snapshot['me_purchase'] );
	}

	public function statusWithoutPurchase(): array {
		return array(
			'meta missing'     => array( '' ),
			'not an array'     => array( 'paid' ),
			'without order id' => array( array( 'status' => 'pending' ) ),
			'empty order id'   => array( array( 'order_id' => '' ) ),
		);
	}

	public function test_me_purchase_fills_missing_fields_with_null(): void {
		$snapshot = $this->service->buildSnapshot(
			$this->mockOrder( array(), array(), array( 'melhorenvio_status_v2' => array( 'order_id' => 'abc' ) ) )
		);

		self::assertSame(
			array(
				'order_id'    => 'abc',
				'purchase_id' => null,
				'protocol'    => null,
				'status'      => null,
			),
			$snapshot['me_purchase']
		);
	}

	public function test_invoice_fields_default_to_empty_strings(): void {
		$snapshot = $this->service->buildSnapshot( $this->mockOrder( array(), array(), array() ) );

		self::assertSame( '', $snapshot['invoice_key'] );
		self::assertSame( '', $snapshot['invoice_xml_danfe'] );
		self::assertSame( array(), $snapshot['products'] );
	}

	public function test_variation_line_items_are_matched_by_variation_id(): void {
		$lineItem = $this->mockLineItem( 601, 'Camiseta - Azul', $this->mockProduct( 55 ), 1, 30.0, 10, 55 );
		$order    = $this->mockOrder( array( $lineItem ), array(), array() );

		$product = $this->service->buildSnapshot( $order )['products'][0];

		self::assertSame( 601, $product['id'] );
		self::assertSame( 55, $product['product_id'] );
		self::assertSame( 'Camiseta - Azul', $product['name'] );
	}

	public function test_products_without_matching_line_item_fall_back_to_product_id(): void {
		// Product id differs from the ids stored on the line item (e.g. product was replaced).
		$lineItem = $this->mockLineItem( 701, 'Antigo', $this->mockProduct( 99 ), 1, 30.0, 10, 0 );
		$order    = $this->mockOrder( array( $lineItem ), array(), array() );

		$product = $this->service->buildSnapshot( $order )['products'][0];

		self::assertSame( 99, $product['id'] );
		self::assertSame( 99, $product['product_id'] );
		self::assertSame( '', $product['name'] );
	}

	public function test_repeated_product_lines_keep_their_own_ids(): void {
		$product = $this->mockProduct( 10 );
		$order   = $this->mockOrder(
			array(
				$this->mockLineItem( 801, 'Camiseta P', $product, 1, 10.0 ),
				$this->mockLineItem( 802, 'Camiseta M', $product, 2, 20.0 ),
				$this->mockLineItem( 803, 'Camiseta G', $product, 3, 30.0 ),
			),
			array(),
			array()
		);

		self::assertSame(
			array(
				array( 801, 10, 'Camiseta P', 1 ),
				array( 802, 10, 'Camiseta M', 2 ),
				array( 803, 10, 'Camiseta G', 3 ),
			),
			$this->productSummaries( $this->service->buildSnapshot( $order ) )
		);
	}

	public function test_repeated_variation_lines_keep_their_own_ids(): void {
		$variation = $this->mockProduct( 55 );
		$order     = $this->mockOrder(
			array(
				$this->mockLineItem( 901, 'Camiseta - Azul', $variation, 1, 30.0, 10, 55 ),
				$this->mockLineItem( 902, 'Camiseta - Azul', $variation, 4, 120.0, 10, 55 ),
			),
			array(),
			array()
		);

		self::assertSame(
			array(
				array( 901, 55, 'Camiseta - Azul', 1 ),
				array( 902, 55, 'Camiseta - Azul', 4 ),
			),
			$this->productSummaries( $this->service->buildSnapshot( $order ) )
		);
	}

	public function test_standalone_product_after_whole_kit_keeps_its_own_line(): void {
		$component = $this->mockProduct( 11 );
		$order     = $this->mockOrder(
			array(
				$this->mockLineItem( 1, 'Kit', $this->mockProduct( 100, array( '1', '1', '1', '1' ), 'woosb' ), 1, 50.0 ),
				$this->mockLineItem( 2, 'Meia', $component, 1, 0.0, null, 0, array( '_woosb_parent_id' => '100' ) ),
				$this->mockLineItem( 3, 'Meia', $component, 2, 20.0 ),
			),
			array(),
			array()
		);

		self::assertSame(
			array(
				array( 1, 100, 'Kit', 1 ),
				array( 3, 11, 'Meia', 2 ),
			),
			$this->productSummaries( $this->service->buildSnapshot( $order ) )
		);
	}

	public function test_components_of_repeated_kits_shipped_each_keep_their_own_lines(): void {
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) {
				return $id === 100 && $key === 'woosb_shipping_fee' ? 'each' : '';
			}
		);

		$kit   = $this->mockProduct( 100, array( '1', '1', '1', '1' ), 'woosb' );
		$sock  = $this->mockProduct( 11 );
		$cap   = $this->mockProduct( 12 );
		$child = array( '_woosb_parent_id' => '100' );
		$order = $this->mockOrder(
			array(
				$this->mockLineItem( 1, 'Kit', $kit, 1, 0.0 ),
				$this->mockLineItem( 2, 'Meia', $sock, 1, 10.0, null, 0, $child ),
				$this->mockLineItem( 3, 'Bone', $cap, 1, 20.0, null, 0, $child ),
				$this->mockLineItem( 4, 'Kit', $kit, 1, 0.0 ),
				$this->mockLineItem( 5, 'Meia', $sock, 2, 20.0, null, 0, $child ),
				$this->mockLineItem( 6, 'Bone', $cap, 2, 40.0, null, 0, $child ),
			),
			array(),
			array()
		);

		self::assertSame(
			array(
				array( 2, 11, 'Meia', 1 ),
				array( 3, 12, 'Bone', 1 ),
				array( 5, 11, 'Meia', 2 ),
				array( 6, 12, 'Bone', 2 ),
			),
			$this->productSummaries( $this->service->buildSnapshot( $order ) )
		);
	}

	private function productSummaries( array $snapshot ): array {
		return array_map(
			static function ( array $product ): array {
				return array( $product['id'], $product['product_id'], $product['name'], $product['quantity'] );
			},
			$snapshot['products']
		);
	}

	private function serviceMeta(): array {
		return array(
			'me_service_id'    => '2',
			'me_service_name'  => 'SEDEX',
			'me_company_id'    => '1',
			'me_company_name'  => 'Correios',
			'me_delivery_time' => '3',
		);
	}

	private function emptyServiceData(): array {
		return array(
			'service_id'    => null,
			'service_name'  => '',
			'company_id'    => 0,
			'company_name'  => '',
			'price'         => '',
			'delivery_time' => 0,
		);
	}

	private function serviceData( array $snapshot ): array {
		return array_intersect_key( $snapshot, $this->emptyServiceData() );
	}

	private function mockOrder( array $lineItems, array $shippingItems, array $meta ): \WC_Order {
		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_items' )->andReturnUsing(
			static function ( $type = 'line_item' ) use ( $lineItems, $shippingItems ) {
				return $type === 'shipping' ? $shippingItems : $lineItems;
			}
		);
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( $key ) use ( $meta ) {
				return $meta[ $key ] ?? '';
			}
		);

		return $order;
	}

	private function mockShippingItem( string $methodId, array $meta, string $total ): \WC_Order_Item_Shipping {
		$item = Mockery::mock( 'WC_Order_Item_Shipping' );
		$item->allows( 'get_method_id' )->andReturn( $methodId );
		$item->allows( 'get_total' )->andReturn( $total );
		$item->allows( 'get_meta' )->andReturnUsing(
			static function ( $key ) use ( $meta ) {
				return $meta[ $key ] ?? '';
			}
		);

		return $item;
	}

	private function mockLineItem(
		int $id,
		string $name,
		\WC_Product $product,
		int $quantity,
		float $total,
		?int $productId = null,
		int $variationId = 0,
		array $meta = array()
	): \WC_Order_Item_Product {
		$item = Mockery::mock( 'WC_Order_Item_Product' );
		$item->allows( 'get_id' )->andReturn( $id );
		$item->allows( 'get_name' )->andReturn( $name );
		$item->allows( 'get_product' )->andReturn( $product );
		$item->allows( 'get_product_id' )->andReturn( $productId ?? $product->get_id() );
		$item->allows( 'get_variation_id' )->andReturn( $variationId );
		$item->allows( 'get_quantity' )->andReturn( $quantity );
		$item->allows( 'get_total' )->andReturn( (string) $total );
		$item->allows( 'get_meta' )->andReturnUsing(
			static function ( $key ) use ( $meta ) {
				return $meta[ $key ] ?? '';
			}
		);

		return $item;
	}

	private function mockProduct( int $id, array $dimensions = array( '1', '1', '1', '1' ), string $type = 'simple' ): \WC_Product {
		$product = Mockery::mock( 'WC_Product' );
		$product->allows( 'get_id' )->andReturn( $id );
		$product->allows( 'get_type' )->andReturn( $type );
		$product->allows( 'get_width' )->andReturn( $dimensions[0] );
		$product->allows( 'get_height' )->andReturn( $dimensions[1] );
		$product->allows( 'get_length' )->andReturn( $dimensions[2] );
		$product->allows( 'get_weight' )->andReturn( $dimensions[3] );

		return $product;
	}
}
