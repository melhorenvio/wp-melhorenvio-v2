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

final class OrderTrackingControllerTest extends TestCase {

	private const ORDER_ID      = 123;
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

		$this->controller = new OrderTrackingController( new OrderTrackingViewData( new ShipmentEventRegistry(), new ShipmentOrderData() ) );
	}

	public function test_registers_before_order_details_table_in_integrador_mode(): void {
		Functions\when( 'get_option' )->justReturn( 'integrador' );

		$this->controller->register();

		self::assertSame( 5, has_action( 'woocommerce_view_order', array( $this->controller, 'render' ) ) );
	}

	public function test_does_not_touch_order_received_page(): void {
		Functions\when( 'get_option' )->justReturn( 'integrador' );

		$this->controller->register();

		self::assertFalse( has_action( 'woocommerce_thankyou' ) );
		self::assertFalse( has_action( 'woocommerce_order_details_after_order_table' ) );
	}

	public function test_does_not_register_outside_integrador_mode(): void {
		Functions\when( 'get_option' )->justReturn( 'legacy' );

		$this->controller->register();

		self::assertFalse( has_action( 'woocommerce_view_order', array( $this->controller, 'render' ) ) );
	}

	public function test_renders_posted_shipment(): void {
		$this->stubTemplateRendering();
		$this->givenOrder( 'processing', $this->postedMeta() );

		$html = $this->render();

		self::assertStringContainsString( '<h2 class="woocommerce-order-details__title">Rastreio do envio</h2>', $html );
		self::assertMatchesRegularExpression( '#<th scope="row">Código de rastreio</th>\s*<td>AA123456789BR</td>#', $html );
		self::assertMatchesRegularExpression( '#<th scope="row">Transportadora</th>\s*<td>Correios</td>#', $html );
		self::assertMatchesRegularExpression( '#<th scope="row">Situação</th>\s*<td>Postado</td>#', $html );
		self::assertMatchesRegularExpression( '#<th scope="row">Postado em</th>\s*<td>01/12/2026</td>#', $html );
		self::assertStringContainsString( '<a class="button" href="' . self::TRACKING_URL . '" target="_blank" rel="noopener noreferrer">', $html );
		self::assertStringContainsString( 'Rastrear pedido', $html );
		self::assertStringContainsString( '<span class="screen-reader-text">(abre em nova aba)</span>', $html );
		self::assertStringNotContainsString( 'Entregue em', $html );
		self::assertStringNotContainsString( 'Aguardando postagem', $html );
	}

	public function test_renders_delivered_date_for_completed_order(): void {
		$this->stubTemplateRendering();
		$this->givenOrder(
			'completed',
			array_merge(
				$this->postedMeta(),
				array(
					ShipmentEventService::SHIPMENT_STATUS_META => 'delivered',
					ShipmentOrderData::DELIVERED_AT_META      => '2026-12-05T14:00:00-03:00',
				)
			)
		);

		$html = $this->render();

		self::assertMatchesRegularExpression( '#<th scope="row">Situação</th>\s*<td>Entregue</td>#', $html );
		self::assertMatchesRegularExpression( '#<th scope="row">Entregue em</th>\s*<td>05/12/2026</td>#', $html );
	}

	public function test_renders_problem_with_date_and_link(): void {
		$this->stubTemplateRendering();
		$this->givenOrder(
			'processing',
			array_merge(
				$this->postedMeta(),
				array(
					ShipmentEventService::SHIPMENT_STATUS_META => 'problem',
					ShipmentOrderData::PROBLEM_AT_META        => '2026-12-03T10:00:00-03:00',
				)
			)
		);

		$html = $this->render();

		self::assertMatchesRegularExpression( '#<th scope="row">Situação</th>\s*<td>Problema na entrega</td>#', $html );
		self::assertMatchesRegularExpression( '#<th scope="row">Problema registrado em</th>\s*<td>03/12/2026</td>#', $html );
		self::assertStringContainsString( 'href="' . self::TRACKING_URL . '"', $html );
	}

	public function test_renders_awaiting_posting_without_code_or_link(): void {
		$this->stubTemplateRendering();
		$this->givenOrder( 'processing', array() );

		$html = $this->render();

		self::assertStringContainsString( 'Rastreio do envio', $html );
		self::assertStringContainsString( '<p class="melhor-envio-tracking__pending">Aguardando postagem</p>', $html );
		self::assertStringNotContainsString( '<table', $html );
		self::assertStringNotContainsString( 'href=', $html );
	}

	public function test_hides_rows_without_value(): void {
		$this->stubTemplateRendering();
		$this->givenOrder(
			'processing',
			array(
				ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE,
				ShipmentOrderData::POSTED_AT_META     => 'abc',
			),
			''
		);

		$html = $this->render();

		self::assertStringNotContainsString( 'Transportadora', $html );
		self::assertStringNotContainsString( 'Postado em', $html );
		self::assertStringContainsString( '<td>' . self::TRACKING_CODE . '</td>', $html );
		self::assertMatchesRegularExpression( '#<th scope="row">Situação</th>\s*<td>Postado</td>#', $html );
		self::assertStringContainsString( 'href="' . self::TRACKING_URL . '"', $html );
	}

	public function test_escapes_carrier_and_never_links_to_unsafe_url(): void {
		$this->stubTemplateRendering();
		$this->givenOrder(
			'processing',
			array(
				ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE,
				ShipmentOrderData::TRACKING_URL_META  => 'javascript:alert(1)',
			),
			'<script>alert(1)</script>'
		);

		$html = $this->render();

		self::assertStringContainsString( '<td>&lt;script&gt;alert(1)&lt;/script&gt;</td>', $html );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( 'javascript:', $html );
		self::assertStringContainsString( 'href="' . self::TRACKING_URL . '"', $html );
	}

	public function test_passes_documented_variables_to_overridable_template(): void {
		$order = $this->givenOrder( 'processing', $this->postedMeta() );

		Functions\expect( 'wc_get_template' )
			->once()
			->with(
				'order/melhor-envio-tracking.php',
				Mockery::on(
					static function ( array $args ) use ( $order ): bool {
						return array( 'order', 'shipments', 'is_pending' ) === array_keys( $args )
							&& $args['order'] === $order
							&& false === $args['is_pending']
							&& 1 === count( $args['shipments'] )
							&& self::TRACKING_CODE === $args['shipments'][0]['tracking_code'];
					}
				),
				'',
				Mockery::on(
					static function ( string $defaultPath ): bool {
						return is_file( $defaultPath . OrderTrackingController::TEMPLATE );
					}
				)
			);

		$this->controller->render( self::ORDER_ID );

		$this->assertMockExpectationsMet();
	}

	public function test_filter_can_hide_the_section(): void {
		$order = $this->givenOrder( 'processing', $this->postedMeta() );

		Filters\expectApplied( 'melhor_envio_order_tracking_display' )
			->once()
			->with( true, $order, Mockery::on( static fn( array $data ): bool => isset( $data['shipments'], $data['is_pending'] ) ) )
			->andReturn( false );
		Functions\expect( 'wc_get_template' )->never();

		$this->controller->render( self::ORDER_ID );

		$this->assertMockExpectationsMet();
	}

	/**
	 * @dataProvider hiddenOrderStatuses
	 */
	public function test_hidden_order_status_is_not_rendered_by_default( string $status ): void {
		$this->givenOrder( $status, $this->postedMeta() );

		Functions\expect( 'wc_get_template' )->never();

		$this->controller->render( self::ORDER_ID );

		$this->assertMockExpectationsMet();
	}

	public function hiddenOrderStatuses(): array {
		return array(
			'on-hold'   => array( 'on-hold' ),
			'cancelled' => array( 'cancelled' ),
			'refunded'  => array( 'refunded' ),
		);
	}

	public function test_nothing_to_show_skips_filter_and_template(): void {
		$this->givenOrder( 'completed', array() );

		Filters\expectApplied( 'melhor_envio_order_tracking_display' )->never();
		Functions\expect( 'wc_get_template' )->never();

		$this->controller->render( self::ORDER_ID );

		$this->assertMockExpectationsMet();
	}

	public function test_missing_order_renders_nothing(): void {
		Functions\expect( 'wc_get_order' )->once()->with( self::ORDER_ID )->andReturn( false );
		Functions\expect( 'wc_get_template' )->never();

		$this->controller->render( self::ORDER_ID );

		$this->assertMockExpectationsMet();
	}

	public function test_non_numeric_order_id_is_ignored(): void {
		Functions\expect( 'wc_get_order' )->never();
		Functions\expect( 'wc_get_template' )->never();

		$this->controller->render( 'abc' );

		$this->assertMockExpectationsMet();
	}

	public function test_render_has_no_side_effects(): void {
		$this->stubTemplateRendering();
		$order = $this->givenOrder( 'processing', $this->postedMeta() );
		$order->shouldNotReceive( 'save', 'save_meta_data', 'update_meta_data', 'add_meta_data', 'delete_meta_data' );

		foreach ( array( 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'wp_safe_remote_get', 'wp_safe_remote_post', 'wp_safe_remote_request', 'get_post_meta', 'update_post_meta' ) as $function ) {
			Functions\expect( $function )->never();
		}

		self::assertStringContainsString( self::TRACKING_CODE, $this->render() );
		$this->assertMockExpectationsMet();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_tracking_plugin_hides_by_default_but_filter_can_show(): void {
		$this->stubTemplateRendering();
		Functions\when( 'wc_st_add_tracking_number' )->justReturn( null );
		$order = $this->givenOrder(
			'processing',
			array_merge(
				$this->postedMeta(),
				array(
					ShipmentEventService::TRACKING_ITEMS_META => array(
						array(
							'custom_tracking_provider' => ShipmentEventService::TRACKING_PROVIDER,
							'tracking_number'          => self::TRACKING_CODE,
						),
					),
				)
			)
		);

		Filters\expectApplied( 'melhor_envio_order_tracking_display' )
			->once()
			->with( false, $order, Mockery::type( 'array' ) )
			->andReturn( true );

		self::assertStringContainsString( self::TRACKING_CODE, $this->render() );
	}

	public function test_template_texts_use_plugin_text_domain(): void {
		$template = (string) file_get_contents( dirname( __DIR__, 5 ) . '/templates/' . OrderTrackingController::TEMPLATE );

		$calls      = preg_match_all( '/\b(?:__|_e|_x|_n|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\(/', $template );
		$withDomain = preg_match_all( '/\b(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\(\s*\'[^\']+\',\s*\'melhor-envio-cotacao\'\s*\)/', $template );

		self::assertGreaterThan( 0, $calls );
		self::assertSame( $calls, $withDomain );
		self::assertSame( substr_count( $template, '%s' ), substr_count( $template, 'translators:' ) );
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
	 * Renderiza o template real do plugin, como o wc_get_template do WC (extract + include).
	 */
	private function stubTemplateRendering(): void {
		Functions\when( 'wc_get_template' )->alias(
			static function ( string $template, array $args, string $templatePath, string $defaultPath ): void {
				extract( $args ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
				include $defaultPath . $template;
			}
		);
	}

	private function render(): string {
		ob_start();
		$this->controller->render( self::ORDER_ID );

		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed> $meta
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function givenOrder( string $status, array $meta, string $carrier = 'Correios' ) {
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

		Functions\when( 'wc_get_order' )->justReturn( $order );

		return $order;
	}
}
