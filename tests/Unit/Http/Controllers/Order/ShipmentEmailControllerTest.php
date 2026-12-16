<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Http\Controllers\Order;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use MelhorEnvio\Emails\ShipmentDeliveredEmail;
use MelhorEnvio\Emails\ShipmentPostedEmail;
use MelhorEnvio\Emails\ShipmentProblemEmail;
use MelhorEnvio\Http\Controllers\Order\ShipmentEmailController;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Services\Shipment\ShipmentEventService;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Tests\TestCase;
use Mockery;

final class ShipmentEmailControllerTest extends TestCase {

	private const OUR_KEYS = array(
		'MelhorEnvio_ShipmentPostedEmail',
		'MelhorEnvio_ShipmentDeliveredEmail',
		'MelhorEnvio_ShipmentProblemEmail',
	);

	private ShipmentEmailController $controller;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\stubTranslationFunctions();
		Functions\when( 'get_option' )->justReturn( 'integrador' );

		$registry         = new ShipmentEventRegistry();
		$orderData        = new ShipmentOrderData();
		$this->controller = new ShipmentEmailController( $registry, $orderData, new ShipmentEventService( $registry, $orderData ) );
	}

	public function test_register_hooks_accepts_two_args_from_wc(): void {
		Filters\expectAdded( 'woocommerce_rest_order_actions_email_valid_template_classes' )->once()->with( array( $this->controller, 'addValidTemplateClasses' ), 10, 2 );
		Actions\expectAdded( 'woocommerce_rest_order_actions_email_send' )->once()->with( array( $this->controller, 'sendShipmentEmail' ), 10, 2 );

		$this->controller->register();

		$this->assertMockExpectationsMet();
	}

	public function test_register_hooks(): void {
		$this->controller->register();

		self::assertSame( 10, has_filter( 'woocommerce_email_classes', array( $this->controller, 'registerEmailClasses' ) ) );
		self::assertSame( 10, has_filter( 'woocommerce_rest_order_actions_email_valid_template_classes', array( $this->controller, 'addValidTemplateClasses' ) ) );
		self::assertSame( 10, has_action( 'woocommerce_rest_order_actions_email_send', array( $this->controller, 'sendShipmentEmail' ) ) );
	}

	public function test_registers_email_instances_keyed_without_backslashes(): void {
		$emails = $this->controller->registerEmailClasses( array( 'WC_Email_Customer_Invoice' => 'existing' ) );

		self::assertSame( array_merge( array( 'WC_Email_Customer_Invoice' ), self::OUR_KEYS ), array_keys( $emails ) );
		self::assertInstanceOf( ShipmentPostedEmail::class, $emails['MelhorEnvio_ShipmentPostedEmail'] );
		self::assertInstanceOf( ShipmentDeliveredEmail::class, $emails['MelhorEnvio_ShipmentDeliveredEmail'] );
		self::assertInstanceOf( ShipmentProblemEmail::class, $emails['MelhorEnvio_ShipmentProblemEmail'] );
	}

	public function test_adds_valid_template_classes_when_order_has_tracking_code(): void {
		$this->givenMailer( array( 'posted', 'delivered', 'problem' ) );

		$classes = $this->controller->addValidTemplateClasses( array( 'WC_Email_Customer_Invoice' ), $this->mockOrder( 'AA123456789BR' ) );

		self::assertSame( array_merge( array( 'WC_Email_Customer_Invoice' ), self::OUR_KEYS ), $classes );
	}

	public function test_disabled_emails_are_not_valid_templates(): void {
		$this->givenMailer( array() );

		$classes = $this->controller->addValidTemplateClasses( array( 'WC_Email_Customer_Invoice' ), $this->mockOrder( 'AA123456789BR' ) );

		self::assertSame( array( 'WC_Email_Customer_Invoice', 'MelhorEnvio_ShipmentPostedEmail' ), $classes, 'Entregue e problema vêm desligados por padrão.' );
	}

	public function test_event_already_emailed_with_the_same_code_is_not_a_valid_template(): void {
		$this->givenMailer( array( 'posted', 'delivered' ) );

		$classes = $this->controller->addValidTemplateClasses(
			array(),
			$this->mockOrder( 'AA123456789BR', array( 'posted:AA123456789BR', 'delivered:OLD000000BR' ) )
		);

		self::assertSame( array( 'MelhorEnvio_ShipmentDeliveredEmail' ), $classes );
	}

	public function test_does_not_add_template_classes_without_tracking_code(): void {
		$classes = $this->controller->addValidTemplateClasses( array( 'WC_Email_Customer_Invoice' ), $this->mockOrder( '  ' ) );

		self::assertSame( array( 'WC_Email_Customer_Invoice' ), $classes );
	}

	public function test_does_not_add_template_classes_for_non_order(): void {
		self::assertSame( array( 'x' ), $this->controller->addValidTemplateClasses( array( 'x' ), null ) );
	}

	/**
	 * @dataProvider foreignTemplateIds
	 *
	 * @param mixed $templateId
	 */
	public function test_send_ignores_foreign_template_ids( $templateId ): void {
		Functions\expect( 'wc_get_order' )->never();
		Actions\expectDone( 'melhor_envio_shipment_event' )->never();

		$this->controller->sendShipmentEmail( 123, $templateId );

		$this->assertMockExpectationsMet();
	}

	public function foreignTemplateIds(): array {
		return array(
			'wc template'   => array( 'customer_completed_order' ),
			'unknown event' => array( 'melhor_envio_shipment_in_transit' ),
			'prefix only'   => array( 'melhor_envio_shipment_' ),
			'non string'    => array( null ),
		);
	}

	public function test_send_delegates_our_template_to_service(): void {
		Functions\expect( 'wc_get_order' )->once()->with( 123 )->andReturn( false );

		$this->controller->sendShipmentEmail( '123', 'melhor_envio_shipment_delivered' );

		$this->assertMockExpectationsMet();
	}

	public function test_register_email_classes_tolerates_non_array_input(): void {
		$emails = $this->controller->registerEmailClasses( null );

		self::assertSame( self::OUR_KEYS, array_keys( $emails ) );
	}

	/**
	 * Reproduz OrderActionsRestController::get_available_email_templates() e
	 * get_email_template_by_id() (WC 9.8+): o filtro devolve CHAVES de WC()->mailer()->emails
	 * e a rota localiza o template pelo ->id enviado em template_id.
	 *
	 * @dataProvider templateIds
	 */
	public function test_wc_route_resolves_our_template_ids_for_order_with_tracking( string $templateId, string $class ): void {
		$this->givenMailer( array( 'posted', 'delivered', 'problem' ) );

		$available = $this->availableTemplatesLikeWc( $this->mockOrder( 'AA123456789BR' ) );

		$matching = array_filter(
			$available,
			static function ( $template ) use ( $templateId ): bool {
				return is_object( $template ) && $template->id === $templateId;
			}
		);

		self::assertCount( 1, $matching, 'GET actions/email_templates deve listar ' . $templateId );
		self::assertInstanceOf( $class, reset( $matching ) );
		self::assertNotSame( '', reset( $matching )->title );
	}

	public function templateIds(): array {
		return array(
			'posted'    => array( 'melhor_envio_shipment_posted', ShipmentPostedEmail::class ),
			'delivered' => array( 'melhor_envio_shipment_delivered', ShipmentDeliveredEmail::class ),
			'problem'   => array( 'melhor_envio_shipment_problem', ShipmentProblemEmail::class ),
		);
	}

	public function test_wc_route_does_not_list_our_templates_without_tracking(): void {
		$available = $this->availableTemplatesLikeWc( $this->mockOrder( '' ) );

		self::assertSame( array( 'WC_Email_Customer_Invoice' ), array_keys( $available ) );
	}

	public function test_send_twice_same_event_sends_only_once_and_other_event_still_goes(): void {
		\WC_Email::$seed_settings['melhor_envio_shipment_delivered'] = array( 'enabled' => 'yes' );
		Functions\stubEscapeFunctions();
		Functions\when( 'wc_get_template_html' )->justReturn( '<p>conteúdo</p>' );
		Functions\when( 'wc_format_datetime' )->justReturn( '20/10/2026' );

		$meta  = array( ShipmentOrderData::TRACKING_CODE_META => 'AA123456789BR' );
		$order = $this->statefulOrder( $meta );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$emails = $this->controller->registerEmailClasses( array() );
		$mailer = Mockery::mock();
		$mailer->allows( 'get_emails' )->andReturn( $emails );
		$wc = Mockery::mock();
		$wc->allows( 'mailer' )->andReturn( $mailer );
		Functions\when( 'WC' )->justReturn( $wc );

		$this->controller->sendShipmentEmail( 123, 'melhor_envio_shipment_posted' );
		$this->controller->sendShipmentEmail( 123, 'melhor_envio_shipment_posted' );
		$this->controller->sendShipmentEmail( 123, 'customer_completed_order' );
		$this->controller->sendShipmentEmail( 123, 'melhor_envio_shipment_delivered' );
		$this->controller->sendShipmentEmail( 123, 'melhor_envio_shipment_delivered' );

		self::assertSame(
			array( 'melhor_envio_shipment_posted', 'melhor_envio_shipment_delivered' ),
			array_column( \WC_Email::$sent, 'id' )
		);
		self::assertSame( array( 'posted:AA123456789BR', 'delivered:AA123456789BR' ), $meta[ ShipmentEventService::NOTIFIED_EVENTS_META ] );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function availableTemplatesLikeWc( $order ): array {
		$all   = $this->controller->registerEmailClasses( array( 'WC_Email_Customer_Invoice' => (object) array( 'id' => 'customer_invoice' ) ) );
		$valid = $this->controller->addValidTemplateClasses( array( 'WC_Email_Customer_Invoice' ), $order );
		$valid = array_filter( array_unique( $valid ), 'is_string' );

		return array_intersect_key( $all, array_fill_keys( $valid, '' ) );
	}

	/**
	 * Pedido cujas metas gravadas via update_meta_data são lidas de volta por get_meta.
	 *
	 * @param array<string, mixed> $meta
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function statefulOrder( array &$meta ) {
		$shippingItem = Mockery::mock( 'WC_Order_Item_Shipping' );
		$shippingItem->allows( 'get_meta' )->andReturn( 'Correios' );

		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( &$meta ) {
				return $meta[ $key ] ?? '';
			}
		);
		$order->allows( 'update_meta_data' )->andReturnUsing(
			static function ( string $key, $value ) use ( &$meta ): void {
				$meta[ $key ] = $value;
			}
		);
		$order->allows( 'save_meta_data' );
		$order->shouldNotReceive( 'save' );
		$order->allows( 'get_id' )->andReturn( 123 );
		$order->allows( 'get_shipping_methods' )->andReturn( array( $shippingItem ) );
		$order->allows( 'get_billing_email' )->andReturn( 'comprador@example.com' );
		$order->allows( 'get_billing_first_name' )->andReturn( 'Maria' );
		$order->allows( 'get_order_number' )->andReturn( '1001' );
		$order->allows( 'get_date_created' )->andReturn( null );

		return $order;
	}

	/**
	 * @param string[] $enabledEvents
	 */
	private function givenMailer( array $enabledEvents ): void {
		foreach ( $enabledEvents as $event ) {
			\WC_Email::$seed_settings[ 'melhor_envio_shipment_' . $event ] = array( 'enabled' => 'yes' );
		}

		$mailer = Mockery::mock();
		$mailer->allows( 'get_emails' )->andReturn( $this->controller->registerEmailClasses( array() ) );
		$wc = Mockery::mock();
		$wc->allows( 'mailer' )->andReturn( $mailer );
		Functions\when( 'WC' )->justReturn( $wc );
	}

	/**
	 * @param string[] $notified
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function mockOrder( string $trackingCode, array $notified = array() ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( $trackingCode, $notified ) {
				if ( ShipmentOrderData::TRACKING_CODE_META === $key ) {
					return $trackingCode;
				}

				return ShipmentEventService::NOTIFIED_EVENTS_META === $key ? $notified : '';
			}
		);

		return $order;
	}
}
