<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Shipment;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Shipment\OrderTrackingViewData;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Tests\TestCase;
use Mockery;

/**
 * WordPress anterior à 5.3, sem wp_timezone().
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class OrderTrackingViewDataWithoutWpTimezoneTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\stubTranslationFunctions();
		Functions\when( 'wc_format_datetime' )->alias(
			static function ( $date ): string {
				return $date instanceof \WC_DateTime ? $date->date_i18n( 'd/m/Y' ) : '';
			}
		);
	}

	/**
	 * @dataProvider storeTimezones
	 */
	public function test_date_uses_woocommerce_timezone_string( string $timezone ): void {
		self::assertFalse( function_exists( 'wp_timezone' ) );
		Functions\when( 'wc_timezone_string' )->justReturn( $timezone );

		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) {
				$meta = array(
					ShipmentOrderData::TRACKING_CODE_META => 'AA123456789BR',
					ShipmentOrderData::POSTED_AT_META     => '2026-12-05T01:00:00Z',
				);

				return $meta[ $key ] ?? '';
			}
		);
		$order->allows( 'get_shipping_methods' )->andReturn( array() );

		$viewData = new OrderTrackingViewData( new ShipmentEventRegistry(), new ShipmentOrderData() );

		self::assertSame( '04/12/2026', $viewData->build( $order )['shipments'][0]['posted_at'] );
	}

	public function storeTimezones(): array {
		return array(
			'identificador' => array( 'America/Sao_Paulo' ),
			'offset'        => array( '-03:00' ),
		);
	}
}
