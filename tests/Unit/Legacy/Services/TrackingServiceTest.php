<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Legacy\Services;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use MelhorEnvio\Services\TrackingService;
use MelhorEnvio\Tests\TestCase;
use Mockery;

final class TrackingServiceTest extends TestCase {

	private const META_KEY = 'melhorenvio_tracking';

	private const CODE_META_KEY = '_melhor_envio_tracking_code';

	private const URL_META_KEY = '_melhor_envio_tracking_url';

	private const ORDER_ID = 10;

	public function test_does_not_save_order_when_tracking_is_unchanged(): void {
		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta' )->with( self::META_KEY )->andReturn( 'ME123BR' );
		$order->expects( 'update_meta_data' )->never();
		$order->expects( 'save' )->never();

		( new TrackingService() )->addTrackingWcOrder( $order, 'ME123BR' );

		$this->assertMockExpectationsMet();
	}

	public function test_saves_order_when_tracking_changes(): void {
		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta' )->with( self::META_KEY )->andReturn( '' );
		$order->expects( 'update_meta_data' )->with( self::META_KEY, 'ME123BR' );
		$order->expects( 'save' );

		( new TrackingService() )->addTrackingWcOrder( $order, 'ME123BR' );

		$this->assertMockExpectationsMet();
	}

	public function test_column_links_integrador_tracking_url(): void {
		$order = $this->order(
			array(
				self::CODE_META_KEY => 'ME123BR',
				self::URL_META_KEY  => 'https://melhorrastreio.com.br/rastreio/AA123456789BR',
			)
		);

		self::assertSame(
			"<a target='_blank' href='https://melhorrastreio.com.br/rastreio/AA123456789BR'>ME123BR</a>",
			$this->renderColumn( $order )
		);
	}

	public function test_column_links_melhor_rastreio_when_integrador_sends_only_the_code(): void {
		$order = $this->order( array( self::CODE_META_KEY => 'ME123BR' ) );

		self::assertSame(
			"<a target='_blank' href='https://melhorrastreio.com.br/rastreio/ME123BR'>ME123BR</a>",
			$this->renderColumn( $order )
		);
	}

	/**
	 * @dataProvider untrustedTrackingUrls
	 */
	public function test_column_ignores_tracking_url_outside_melhor_rastreio( string $url ): void {
		$order = $this->order(
			array(
				self::CODE_META_KEY => 'ME123BR',
				self::URL_META_KEY  => $url,
			)
		);

		self::assertSame(
			"<a target='_blank' href='https://melhorrastreio.com.br/rastreio/ME123BR'>ME123BR</a>",
			$this->renderColumn( $order )
		);
	}

	public function untrustedTrackingUrls(): array {
		return array(
			'label print url' => array( 'https://www.melhorenvio.com.br/imprimir/abc123' ),
			'script'          => array( 'javascript:alert(1)' ),
		);
	}

	public function test_column_keeps_legacy_tracking(): void {
		$order = $this->order( array( self::META_KEY => 'LEG123BR' ) );

		self::assertSame(
			"<a target='_blank' href='https://melhorrastreio.com.br/rastreio/LEG123BR'>LEG123BR</a>",
			$this->renderColumn( $order )
		);
	}

	public function test_column_shows_waiting_when_order_has_no_tracking(): void {
		Functions\when( 'get_option' )->justReturn( false );
		Functions\expect( 'get_post_meta' )->with( self::ORDER_ID, 'melhorenvio_status_v2', true )->andReturn( '' );

		self::assertSame( 'Aguardando postagem', $this->renderColumn( $this->order( array() ) ) );
	}

	public function test_column_shows_unavailable_for_cancelled_order(): void {
		self::assertSame( 'Não disponível', $this->renderColumn( $this->order( array(), 'cancelled' ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_saves_tracking_found_in_melhor_envio_api_on_the_order(): void {
		Functions\when( 'get_option' )->justReturn( false );
		Functions\expect( 'get_post_meta' )->with( self::ORDER_ID, 'melhorenvio_status_v2', true )->andReturn( array( 'order_id' => 'me-order' ) );
		Mockery::mock( 'overload:MelhorEnvio\Services\OrderService' )
			->allows( 'getInfoOrder' )
			->with( 'me-order' )
			->andReturn( array( (object) array( 'tracking' => 'API123BR' ) ) );
		Functions\expect( 'add_post_meta' )->once()->with( self::ORDER_ID, self::META_KEY, 'API123BR', true );

		self::assertSame( 'API123BR', ( new TrackingService() )->getTrackingOrder( $this->order( array() ) ) );
	}

	private function order( array $meta, string $status = 'processing' ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_status' )->andReturn( $status );
		$order->allows( 'get_id' )->andReturn( self::ORDER_ID );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( $meta ) {
				return $meta[ $key ] ?? '';
			}
		);

		return $order;
	}

	private function renderColumn( $order ): string {
		$column = null;
		Actions\expectAdded( 'woocommerce_my_account_my_orders_column_tracking' )->once()->whenHappen(
			static function ( $callback ) use ( &$column ) {
				$column = $callback;
			}
		);
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'esc_html' )->alias( 'htmlspecialchars' );
		Functions\when( 'esc_url' )->alias(
			static function ( string $url, $protocols = null ): string {
				$scheme = parse_url( $url, PHP_URL_SCHEME );

				return in_array( $scheme, $protocols ?? array( 'http', 'https' ), true ) ? $url : '';
			}
		);

		( new TrackingService() )->createTrackingColumnOrdersClient();

		ob_start();
		$column( $order );

		return (string) ob_get_clean();
	}
}
