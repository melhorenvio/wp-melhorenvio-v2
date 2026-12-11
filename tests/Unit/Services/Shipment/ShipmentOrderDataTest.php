<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Shipment;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Tests\TestCase;
use Mockery;

final class ShipmentOrderDataTest extends TestCase {

	private ShipmentOrderData $data;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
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

	/**
	 * @dataProvider trackingUrls
	 */
	public function test_tracking_url_only_trusts_melhor_rastreio( string $stored, string $code, string $expected ): void {
		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( $stored, $code ) {
				return ShipmentOrderData::TRACKING_URL_META === $key ? $stored : ( ShipmentOrderData::TRACKING_CODE_META === $key ? $code : '' );
			}
		);

		self::assertSame( $expected, ( new ShipmentOrderData() )->getTrackingUrl( $order ) );
	}

	public function trackingUrls(): array {
		return array(
			'link do Melhor Rastreio'           => array( 'https://melhorrastreio.com.br/rastreio/AA1BR', 'AA1BR', 'https://melhorrastreio.com.br/rastreio/AA1BR' ),
			'subdomínio do Melhor Rastreio'     => array( 'https://app.melhorrastreio.com.br/x', 'AA1BR', 'https://app.melhorrastreio.com.br/x' ),
			'URL de impressão antiga'           => array( 'https://melhorenvio.com.br/imprimir/abc.pdf', 'AA1BR', 'https://melhorrastreio.com.br/rastreio/AA1BR' ),
			'domínio parecido não é confiável'  => array( 'https://melhorrastreio.com.br.evil.test/x', 'AA1BR', 'https://melhorrastreio.com.br/rastreio/AA1BR' ),
			'vazia com código'                  => array( '', 'AA 1/BR', 'https://melhorrastreio.com.br/rastreio/AA%201%2FBR' ),
			'sem código e sem link'             => array( '', '', '' ),
			'http do Melhor Rastreio'           => array( 'http://melhorrastreio.com.br/rastreio/AA1BR', 'AA1BR', 'http://melhorrastreio.com.br/rastreio/AA1BR' ),
			'javascript com host confiável'     => array( 'javascript://melhorrastreio.com.br/%0aalert(1)', 'AA1BR', 'https://melhorrastreio.com.br/rastreio/AA1BR' ),
			'esquema desconhecido'              => array( 'ftp://melhorrastreio.com.br/x', 'AA1BR', 'https://melhorrastreio.com.br/rastreio/AA1BR' ),
			'sem esquema'                       => array( '//melhorrastreio.com.br/rastreio/AA1BR', 'AA1BR', 'https://melhorrastreio.com.br/rastreio/AA1BR' ),
		);
	}
}
