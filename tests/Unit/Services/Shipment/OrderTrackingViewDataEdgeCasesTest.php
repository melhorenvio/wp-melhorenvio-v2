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

/**
 * Casos de borda dos dados de rastreio exibidos ao comprador (Minha conta > Ver pedido).
 */
final class OrderTrackingViewDataEdgeCasesTest extends TestCase {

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

	public function test_status_meta_wins_over_dates(): void {
		$order = $this->mockOrder(
			'processing',
			$this->trackedMeta(
				array(
					ShipmentEventService::SHIPMENT_STATUS_META => 'posted',
					ShipmentOrderData::DELIVERED_AT_META      => '2026-12-05T14:00:00-03:00',
				)
			)
		);

		$shipment = $this->viewData->build( $order )['shipments'][0];

		self::assertSame( 'posted', $shipment['status'] );
		self::assertSame( 'Postado', $shipment['status_label'] );
	}

	public function test_status_meta_with_surrounding_spaces_is_recognized(): void {
		$order = $this->mockOrder( 'completed', $this->trackedMeta( array( ShipmentEventService::SHIPMENT_STATUS_META => " delivered\n" ) ) );

		self::assertSame( 'delivered', $this->viewData->build( $order )['shipments'][0]['status'] );
	}

	public function test_status_meta_is_case_sensitive_and_falls_back_to_dates(): void {
		$order = $this->mockOrder( 'processing', $this->trackedMeta( array( ShipmentEventService::SHIPMENT_STATUS_META => 'DELIVERED' ) ) );

		self::assertSame( 'posted', $this->viewData->build( $order )['shipments'][0]['status'] );
	}

	public function test_tracking_code_is_trimmed_and_url_encoded_when_rebuilt(): void {
		$order = $this->mockOrder(
			'processing',
			array(
				ShipmentOrderData::TRACKING_CODE_META => "  AA 12/3#BR \n",
				ShipmentOrderData::TRACKING_URL_META  => '',
			)
		);

		$shipment = $this->viewData->build( $order )['shipments'][0];

		self::assertSame( 'AA 12/3#BR', $shipment['tracking_code'] );
		self::assertSame( 'https://melhorrastreio.com.br/rastreio/AA%2012%2F3%23BR', $shipment['tracking_url'] );
	}

	/**
	 * @dataProvider unsafeTrackingUrls
	 */
	public function test_unsafe_tracking_url_is_rebuilt_from_code( string $url ): void {
		$order = $this->mockOrder(
			'processing',
			$this->trackedMeta( array( ShipmentOrderData::TRACKING_URL_META => $url ) )
		);

		self::assertSame( self::TRACKING_URL, $this->viewData->build( $order )['shipments'][0]['tracking_url'] );
	}

	public function unsafeTrackingUrls(): array {
		return array(
			'javascript com host do rastreio' => array( 'javascript://melhorrastreio.com.br/%0aalert(1)' ),
			'data uri'                        => array( 'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==' ),
			'dominio parecido'                => array( 'https://melhorrastreio.com.br.evil.example/rastreio/AA123456789BR' ),
			'sufixo sem ponto'                => array( 'https://fakemelhorrastreio.com.br/rastreio/AA123456789BR' ),
			'relativa'                        => array( '/rastreio/AA123456789BR' ),
		);
	}

	public function test_tracking_url_with_userinfo_points_to_tracker_host(): void {
		$url   = 'https://evil.example@melhorrastreio.com.br/rastreio/AA123456789BR';
		$order = $this->mockOrder( 'processing', $this->trackedMeta( array( ShipmentOrderData::TRACKING_URL_META => $url ) ) );

		// O host real é o do Melhor Rastreio: o navegador abre melhorrastreio.com.br.
		self::assertSame( $url, $this->viewData->build( $order )['shipments'][0]['tracking_url'] );
	}

	public function test_uppercase_tracker_url_is_kept(): void {
		$url   = 'HTTPS://WWW.MELHORRASTREIO.COM.BR/rastreio/AA123456789BR';
		$order = $this->mockOrder( 'processing', $this->trackedMeta( array( ShipmentOrderData::TRACKING_URL_META => $url ) ) );

		self::assertSame( $url, $this->viewData->build( $order )['shipments'][0]['tracking_url'] );
	}

	public function test_first_filled_carrier_wins_with_several_shipping_lines(): void {
		$order = $this->mockOrder(
			'processing',
			$this->trackedMeta(),
			array( array( 'melhor_envio', '  ' ), array( 'melhor_envio', 'Jadlog' ), array( 'melhor_envio', 'Correios' ) )
		);

		self::assertSame( 'Jadlog', $this->viewData->build( $order )['shipments'][0]['carrier'] );
	}

	/**
	 * @dataProvider sameDayDates
	 */
	public function test_date_near_midnight_keeps_store_day( string $value, string $expected ): void {
		$order = $this->mockOrder( 'processing', $this->trackedMeta( array( ShipmentOrderData::POSTED_AT_META => $value ) ) );

		self::assertSame( $expected, $this->viewData->build( $order )['shipments'][0]['posted_at'] );
	}

	public function sameDayDates(): array {
		return array(
			'sem fuso às 23:59 (fuso da loja)' => array( '2026-12-01 23:59:59', '01/12/2026' ),
			'sem fuso à 00:00 (fuso da loja)'  => array( '2026-12-01 00:00:00', '01/12/2026' ),
			'ISO -03:00 às 23:30'              => array( '2026-12-01T23:30:00-03:00', '01/12/2026' ),
			'ISO UTC 02:59 vira dia anterior'  => array( '2026-12-02T02:59:00+00:00', '01/12/2026' ),
			'ISO UTC 03:00 é o mesmo dia'      => array( '2026-12-02T03:00:00Z', '02/12/2026' ),
			'ISO com microssegundos'           => array( '2026-12-05T14:00:00.000000Z', '05/12/2026' ),
			'ISO +09:00 (vira dia anterior)'   => array( '2026-12-05T08:00:00+09:00', '04/12/2026' ),
			'espaços em volta'                 => array( "  2026-12-01 09:30:00\n", '01/12/2026' ),
		);
	}

	/**
	 * @dataProvider unparsableDates
	 */
	public function test_unparsable_date_is_empty( string $value ): void {
		$order = $this->mockOrder( 'processing', $this->trackedMeta( array( ShipmentOrderData::POSTED_AT_META => $value ) ) );

		$shipment = $this->viewData->build( $order )['shipments'][0];

		self::assertSame( '', $shipment['posted_at'] );
		self::assertSame( self::TRACKING_CODE, $shipment['tracking_code'] );
	}

	public function unparsableDates(): array {
		return array(
			'texto'          => array( 'abc' ),
			'mês inválido'   => array( '2026-13-45' ),
			'zero'           => array( '0' ),
			'"null" textual' => array( 'null' ),
			'só espaços'     => array( '   ' ),
		);
	}

	public function test_dates_only_from_metas_without_status_and_without_code_show_posted(): void {
		$order = $this->mockOrder( 'processing', array( ShipmentOrderData::POSTED_AT_META => '2026-12-01 09:30:00' ) );

		$data = $this->viewData->build( $order );

		self::assertFalse( $data['is_pending'] );
		self::assertSame( 'posted', $data['shipments'][0]['status'] );
		self::assertSame( '', $data['shipments'][0]['tracking_url'] );
		self::assertSame( '01/12/2026', $data['shipments'][0]['posted_at'] );
	}

	public function test_problem_date_without_code_and_without_status_shows_problem(): void {
		$order = $this->mockOrder( 'processing', array( ShipmentOrderData::PROBLEM_AT_META => '2026-12-03T10:00:00-03:00' ) );

		$shipment = $this->viewData->build( $order )['shipments'][0];

		self::assertSame( 'Problema na entrega', $shipment['status_label'] );
		self::assertSame( '', $shipment['tracking_url'] );
	}

	/**
	 * @dataProvider displayedOrderStatusesWithCode
	 */
	public function test_order_with_code_outside_hidden_statuses_is_displayed( string $status ): void {
		$order = $this->mockOrder( $status, $this->trackedMeta() );

		self::assertNotNull( $this->viewData->build( $order ) );
		self::assertTrue( $this->viewData->isDisplayedByDefault( $order ) );
	}

	public function displayedOrderStatusesWithCode(): array {
		return array(
			'processing'          => array( 'processing' ),
			'completed'           => array( 'completed' ),
			'pending'             => array( 'pending' ),
			'failed'              => array( 'failed' ),
			'status customizado'  => array( 'shipped' ),
		);
	}

	public function test_custom_order_status_without_code_does_not_await_posting(): void {
		self::assertNull( $this->viewData->build( $this->mockOrder( 'shipped', array() ) ) );
	}

	/**
	 * @dataProvider corruptedTrackingItems
	 *
	 * @param mixed $items
	 */
	public function test_corrupted_tracking_items_do_not_break_awaiting_posting( $items ): void {
		$order = $this->mockOrder( 'processing', array( ShipmentEventService::TRACKING_ITEMS_META => $items ) );

		self::assertTrue( $this->viewData->build( $order )['is_pending'] );
		self::assertTrue( $this->viewData->isDisplayedByDefault( $order ) );
	}

	public function corruptedTrackingItems(): array {
		return array(
			'string serializada' => array( 'a:1:{i:0;s:3:"foo";}' ),
			'lista de escalares' => array( array( 'foo', 1, null ) ),
			'array vazio'        => array( array() ),
			'false'              => array( false ),
		);
	}

	public function test_other_provider_item_mixed_with_garbage_still_blocks_awaiting_posting(): void {
		$order = $this->mockOrder(
			'processing',
			array(
				ShipmentEventService::TRACKING_ITEMS_META => array(
					'lixo',
					array(
						'tracking_provider' => 'correios',
						'tracking_number'   => 'BB987654321BR',
					),
				),
			)
		);

		self::assertNull( $this->viewData->build( $order ) );
	}

	public function test_pending_status_order_without_code_does_not_await_posting_even_with_shipping(): void {
		self::assertNull( $this->viewData->build( $this->mockOrder( 'pending', array(), array( array( 'melhor_envio', 'Correios' ) ) ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_tracking_plugin_does_not_hide_awaiting_posting(): void {
		Functions\when( 'wc_st_add_tracking_number' )->justReturn( null );
		$order = $this->mockOrder( 'processing', array() );

		self::assertTrue( $this->viewData->build( $order )['is_pending'] );
		self::assertTrue( $this->viewData->isDisplayedByDefault( $order ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_tracking_plugin_item_with_spaces_around_current_code_hides(): void {
		Functions\when( 'ast_insert_tracking_number' )->justReturn( null );
		$order = $this->mockOrder(
			'processing',
			$this->trackedMeta(
				array(
					ShipmentEventService::TRACKING_ITEMS_META => array(
						array(
							'tracking_provider' => 'correios',
							'tracking_number'   => ' ' . self::TRACKING_CODE . ' ',
						),
					),
				)
			)
		);

		self::assertFalse( $this->viewData->isDisplayedByDefault( $order ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_tracking_plugin_hidden_status_wins_even_without_item(): void {
		Functions\when( 'wc_st_add_tracking_number' )->justReturn( null );

		self::assertFalse( $this->viewData->isDisplayedByDefault( $this->mockOrder( 'refunded', $this->trackedMeta() ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_tracking_plugin_with_corrupted_items_keeps_section(): void {
		Functions\when( 'wc_st_add_tracking_number' )->justReturn( null );

		self::assertTrue(
			$this->viewData->isDisplayedByDefault(
				$this->mockOrder( 'processing', $this->trackedMeta( array( ShipmentEventService::TRACKING_ITEMS_META => array( self::TRACKING_CODE ) ) ) )
			)
		);
	}

	public function test_build_and_display_only_read_the_order(): void {
		$order = $this->mockOrder( 'processing', $this->trackedMeta() );
		$order->shouldNotReceive( 'save', 'save_meta_data', 'update_meta_data', 'add_meta_data', 'delete_meta_data', 'update_status', 'set_status' );
		Functions\expect( 'get_post_meta' )->never();
		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'wp_remote_request' )->never();

		$this->viewData->build( $order );
		$this->viewData->isDisplayedByDefault( $order );

		$this->assertMockExpectationsMet();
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
