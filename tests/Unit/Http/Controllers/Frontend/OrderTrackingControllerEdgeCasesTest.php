<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Http\Controllers\Frontend;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use MelhorEnvio\Http\Controllers\Frontend\OrderTrackingController;
use MelhorEnvio\Services\Shipment\OrderTrackingViewData;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentEventService;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Tests\TestCase;
use Mockery;

/**
 * Casos de borda da seção "Rastreio do envio" renderizada com o template real do plugin.
 */
final class OrderTrackingControllerEdgeCasesTest extends TestCase {

	private const ORDER_ID      = 4321;
	private const TRACKING_CODE = 'AA123456789BR';
	private const TRACKING_URL  = 'https://melhorrastreio.com.br/rastreio/AA123456789BR';

	private OrderTrackingController $controller;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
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
		Functions\when( 'wc_get_template' )->alias(
			static function ( string $template, array $args, string $templatePath, string $defaultPath ): void {
				extract( $args ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
				include $defaultPath . $template;
			}
		);

		$this->controller = new OrderTrackingController( new OrderTrackingViewData( new ShipmentEventRegistry(), new ShipmentOrderData() ) );
	}

	public function test_renders_with_numeric_string_order_id(): void {
		$order = $this->mockOrder( 'processing', $this->postedMeta() );
		Functions\expect( 'wc_get_order' )->once()->with( self::ORDER_ID )->andReturn( $order );

		self::assertStringContainsString( self::TRACKING_CODE, $this->renderFor( (string) self::ORDER_ID ) );
	}

	/**
	 * @dataProvider invalidOrderIds
	 *
	 * @param mixed $orderId
	 */
	public function test_invalid_order_id_renders_nothing( $orderId ): void {
		Functions\expect( 'wc_get_order' )->never();

		self::assertSame( '', $this->renderFor( $orderId ) );
	}

	public function invalidOrderIds(): array {
		return array(
			'null'   => array( null ),
			'array'  => array( array( self::ORDER_ID ) ),
			'vazio'  => array( '' ),
			'objeto' => array( new \stdClass() ),
		);
	}

	public function test_refund_or_other_object_from_wc_get_order_renders_nothing(): void {
		Functions\expect( 'wc_get_order' )->once()->andReturn( Mockery::mock( 'WC_Order_Refund' ) );

		self::assertSame( '', $this->renderFor( self::ORDER_ID ) );
	}

	public function test_delivered_without_delivered_date_hides_only_that_row(): void {
		$this->givenOrder( 'completed', array_merge( $this->postedMeta(), array( ShipmentEventService::SHIPMENT_STATUS_META => 'delivered' ) ) );

		$html = $this->renderFor( self::ORDER_ID );

		self::assertMatchesRegularExpression( '#<th scope="row">Situação</th>\s*<td>Entregue</td>#', $html );
		self::assertStringNotContainsString( 'Entregue em', $html );
		self::assertMatchesRegularExpression( '#<th scope="row">Postado em</th>\s*<td>01/12/2026</td>#', $html );
	}

	public function test_status_posted_hides_delivered_and_problem_dates_even_if_present(): void {
		$this->givenOrder(
			'processing',
			array_merge(
				$this->postedMeta(),
				array(
					ShipmentOrderData::DELIVERED_AT_META => '2026-12-05T14:00:00-03:00',
					ShipmentOrderData::PROBLEM_AT_META   => '2026-12-03T10:00:00-03:00',
				)
			)
		);

		$html = $this->renderFor( self::ORDER_ID );

		self::assertMatchesRegularExpression( '#<th scope="row">Situação</th>\s*<td>Postado</td>#', $html );
		self::assertStringNotContainsString( 'Entregue em', $html );
		self::assertStringNotContainsString( 'Problema registrado em', $html );
	}

	public function test_delivered_hides_problem_date(): void {
		$this->givenOrder(
			'completed',
			array_merge(
				$this->postedMeta(),
				array(
					ShipmentEventService::SHIPMENT_STATUS_META => 'delivered',
					ShipmentOrderData::DELIVERED_AT_META      => '2026-12-05T14:00:00-03:00',
					ShipmentOrderData::PROBLEM_AT_META        => '2026-12-03T10:00:00-03:00',
				)
			)
		);

		$html = $this->renderFor( self::ORDER_ID );

		self::assertMatchesRegularExpression( '#<th scope="row">Entregue em</th>\s*<td>05/12/2026</td>#', $html );
		self::assertStringNotContainsString( 'Problema registrado em', $html );
	}

	public function test_delivered_without_code_renders_status_without_code_row_or_button(): void {
		$this->givenOrder(
			'completed',
			array(
				ShipmentEventService::SHIPMENT_STATUS_META => 'delivered',
				ShipmentOrderData::DELIVERED_AT_META      => '2026-12-05 14:00:00',
			)
		);

		$html = $this->renderFor( self::ORDER_ID );

		self::assertStringContainsString( 'Rastreio do envio', $html );
		self::assertMatchesRegularExpression( '#<th scope="row">Situação</th>\s*<td>Entregue</td>#', $html );
		self::assertStringNotContainsString( 'Código de rastreio', $html );
		self::assertStringNotContainsString( '<a ', $html );
		self::assertStringNotContainsString( 'Aguardando postagem', $html );
	}

	public function test_tracking_code_with_markup_is_escaped_in_cell_and_encoded_in_link(): void {
		$this->givenOrder(
			'processing',
			array(
				ShipmentOrderData::TRACKING_CODE_META => '<b>AA1</b>"x',
				ShipmentOrderData::TRACKING_URL_META  => '',
			)
		);

		$html = $this->renderFor( self::ORDER_ID );

		self::assertStringContainsString( '<td>&lt;b&gt;AA1&lt;/b&gt;&quot;x</td>', $html );
		self::assertStringContainsString( 'href="https://melhorrastreio.com.br/rastreio/%3Cb%3EAA1%3C%2Fb%3E%22x"', $html );
		self::assertStringNotContainsString( '<b>', $html );
	}

	public function test_javascript_url_with_tracker_host_is_replaced_by_built_link(): void {
		$this->givenOrder(
			'processing',
			array(
				ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE,
				ShipmentOrderData::TRACKING_URL_META  => 'javascript://melhorrastreio.com.br/%0aalert(1)',
			)
		);

		$html = $this->renderFor( self::ORDER_ID );

		self::assertStringNotContainsString( 'javascript', $html );
		self::assertStringContainsString( 'href="' . self::TRACKING_URL . '"', $html );
	}

	public function test_carrier_with_quotes_and_entities_is_escaped(): void {
		$this->givenOrder( 'processing', $this->postedMeta(), '"Jad" & <i>log</i>' );

		$html = $this->renderFor( self::ORDER_ID );

		self::assertStringContainsString( '<td>&quot;Jad&quot; &amp; &lt;i&gt;log&lt;/i&gt;</td>', $html );
	}

	public function test_awaiting_posting_passes_pending_data_to_filter(): void {
		$order = $this->givenOrder( 'processing', array() );

		Filters\expectApplied( 'melhor_envio_order_tracking_display' )
			->once()
			->with(
				true,
				$order,
				array(
					'shipments'  => array(),
					'is_pending' => true,
				)
			)
			->andReturn( true );

		self::assertStringContainsString( 'Aguardando postagem', $this->renderFor( self::ORDER_ID ) );
	}

	/**
	 * @dataProvider hiddenOrderStatuses
	 */
	public function test_filter_can_force_section_in_hidden_status( string $status ): void {
		$order = $this->givenOrder( $status, $this->postedMeta() );

		Filters\expectApplied( 'melhor_envio_order_tracking_display' )->once()->with( false, $order, Mockery::type( 'array' ) )->andReturn( true );

		self::assertStringContainsString( self::TRACKING_CODE, $this->renderFor( self::ORDER_ID ) );
	}

	public function hiddenOrderStatuses(): array {
		return array(
			'on-hold'   => array( 'on-hold' ),
			'cancelled' => array( 'cancelled' ),
			'refunded'  => array( 'refunded' ),
		);
	}

	/**
	 * @dataProvider filterReturns
	 *
	 * @param mixed $filterReturn
	 */
	public function test_filter_return_is_used_as_truthy_or_falsy( $filterReturn, bool $rendered ): void {
		$this->givenOrder( 'processing', $this->postedMeta() );
		Filters\expectApplied( 'melhor_envio_order_tracking_display' )->once()->andReturn( $filterReturn );

		$html = $this->renderFor( self::ORDER_ID );

		self::assertSame( $rendered, '' !== $html );
	}

	public function filterReturns(): array {
		return array(
			'null esconde'       => array( null, false ),
			'0 esconde'          => array( 0, false ),
			'string vazia'       => array( '', false ),
			'"1" mostra'         => array( '1', true ),
			'true mostra'        => array( true, true ),
		);
	}

	public function test_renders_only_one_section_and_one_button(): void {
		$this->givenOrder( 'processing', $this->postedMeta() );

		$html = $this->renderFor( self::ORDER_ID );

		self::assertSame( 1, substr_count( $html, '<section' ) );
		self::assertSame( 1, substr_count( $html, '<a ' ) );
		self::assertSame( 1, substr_count( $html, 'rel="noopener noreferrer"' ) );
		self::assertSame( 1, substr_count( $html, 'target="_blank"' ) );
	}

	public function test_template_has_no_inline_css_or_js(): void {
		$template = (string) file_get_contents( dirname( __DIR__, 5 ) . '/templates/' . OrderTrackingController::TEMPLATE );

		self::assertStringNotContainsString( '<style', $template );
		self::assertStringNotContainsString( '<script', $template );
		self::assertStringNotContainsString( 'style=', $template );
		self::assertDoesNotMatchRegularExpression( '/\bon[a-z]+=/', $template );
		self::assertStringStartsWith( '<?php', $template );
		self::assertStringContainsString( "defined( 'ABSPATH' ) || exit;", $template );
	}

	public function test_template_is_valid_markup(): void {
		$this->givenOrder(
			'completed',
			array_merge(
				$this->postedMeta(),
				array(
					ShipmentEventService::SHIPMENT_STATUS_META => 'delivered',
					ShipmentOrderData::DELIVERED_AT_META      => '2026-12-05T14:00:00-03:00',
				)
			),
			'Correios & Cia'
		);

		$html = $this->renderFor( self::ORDER_ID );

		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument();
		$loaded   = $document->loadXML( '<root>' . $html . '</root>' );
		$errors   = libxml_get_errors();
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		self::assertTrue( $loaded, 'HTML não é bem formado: ' . implode( ' | ', array_map( static fn( $e ) => trim( $e->message ), $errors ) ) );
		self::assertSame( 1, $document->getElementsByTagName( 'table' )->length );
		self::assertSame( 5, $document->getElementsByTagName( 'tr' )->length );
	}

	/**
	 * @return array<string, string>
	 */
	private function postedMeta(): array {
		return array(
			ShipmentOrderData::TRACKING_CODE_META     => self::TRACKING_CODE,
			ShipmentOrderData::TRACKING_URL_META      => self::TRACKING_URL,
			ShipmentEventService::SHIPMENT_STATUS_META => 'posted',
			ShipmentOrderData::POSTED_AT_META         => '2026-12-01 09:30:00',
		);
	}

	/**
	 * @param mixed $orderId
	 */
	private function renderFor( $orderId ): string {
		ob_start();
		$this->controller->render( $orderId );

		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed> $meta
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function givenOrder( string $status, array $meta, string $carrier = 'Correios' ) {
		$order = $this->mockOrder( $status, $meta, $carrier );

		Functions\when( 'wc_get_order' )->justReturn( $order );

		return $order;
	}

	/**
	 * @param array<string, mixed> $meta
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function mockOrder( string $status, array $meta, string $carrier = 'Correios' ) {
		$shippingItem = Mockery::mock( 'WC_Order_Item_Shipping' );
		$shippingItem->allows( 'get_method_id' )->andReturn( 'melhor_envio' );
		$shippingItem->allows( 'get_meta' )->with( 'me_company_name', true )->andReturn( $carrier );

		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_id' )->andReturn( self::ORDER_ID );
		$order->allows( 'get_status' )->andReturn( $status );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( $meta ) {
				return $meta[ $key ] ?? '';
			}
		);
		$order->allows( 'get_shipping_methods' )->andReturn( array( $shippingItem ) );

		return $order;
	}
}
