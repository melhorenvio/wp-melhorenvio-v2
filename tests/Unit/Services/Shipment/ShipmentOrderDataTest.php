<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Shipment;

use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Tests\TestCase;
use Mockery;

final class ShipmentOrderDataTest extends TestCase {

	private ShipmentOrderData $data;

	protected function setUp(): void {
		parent::setUp();
		$this->data = new ShipmentOrderData();
	}

	public function test_build_reads_backend_metas(): void {
		$order = $this->mockOrder(
			array(
				ShipmentOrderData::TRACKING_CODE_META => ' AA123456789BR ',
				ShipmentOrderData::TRACKING_URL_META  => 'https://melhorrastreio.com.br/rastreio/AA123456789BR',
				ShipmentOrderData::POSTED_AT_META     => '2026-10-20 10:00:00',
				ShipmentOrderData::DELIVERED_AT_META  => '2026-10-22 15:30:00',
			),
			array( 'Jadlog' )
		);

		self::assertSame(
			array(
				'tracking_code' => 'AA123456789BR',
				'tracking_url'  => 'https://melhorrastreio.com.br/rastreio/AA123456789BR',
				'carrier'       => 'Jadlog',
				'event'         => 'delivered',
				'posted_at'     => '2026-10-20 10:00:00',
				'delivered_at'  => '2026-10-22 15:30:00',
			),
			$this->data->build( $order, 'delivered' )
		);
	}

	public function test_build_returns_empty_strings_when_metas_are_missing(): void {
		$order = $this->mockOrder( array(), array() );

		$built = $this->data->build( $order, 'posted' );

		self::assertSame( '', $built['tracking_code'] );
		self::assertSame( '', $built['tracking_url'] );
		self::assertSame( '', $built['carrier'] );
		self::assertSame( '', $built['posted_at'] );
		self::assertSame( '', $built['delivered_at'] );
	}

	/**
	 * @dataProvider blankTrackingCodes
	 *
	 * @param mixed $stored
	 */
	public function test_blank_tracking_code_is_empty( $stored ): void {
		self::assertSame( '', $this->data->getTrackingCode( $this->mockOrder( array( ShipmentOrderData::TRACKING_CODE_META => $stored ), array() ) ) );
	}

	public function blankTrackingCodes(): array {
		return array(
			'vazio'    => array( '' ),
			'espaços'  => array( "  \t\n" ),
			'null'     => array( null ),
			'false'    => array( false ),
		);
	}

	public function test_carrier_skips_shipping_items_without_company(): void {
		$order = $this->mockOrder( array(), array( '', '  ', 'Correios', 'Jadlog' ) );

		self::assertSame( 'Correios', $this->data->build( $order, 'posted' )['carrier'] );
	}

	/**
	 * @param array<string, mixed> $meta
	 * @param string[]             $carriers me_company_name de cada item de frete.
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function mockOrder( array $meta, array $carriers ) {
		$items = array_map(
			static function ( string $carrier ) {
				$item = Mockery::mock( 'WC_Order_Item_Shipping' );
				$item->allows( 'get_meta' )->with( 'me_company_name', true )->andReturn( $carrier );

				return $item;
			},
			$carriers
		);

		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( $meta ) {
				return array_key_exists( $key, $meta ) ? $meta[ $key ] : '';
			}
		);
		$order->allows( 'get_shipping_methods' )->andReturn( $items );

		return $order;
	}
}
