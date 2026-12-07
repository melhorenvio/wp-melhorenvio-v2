<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Http\Controllers\Order;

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
		Functions\stubTranslationFunctions();

		$registry         = new ShipmentEventRegistry();
		$orderData        = new ShipmentOrderData();
		$this->controller = new ShipmentEmailController( $registry, $orderData, new ShipmentEventService( $registry ) );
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
		$classes = $this->controller->addValidTemplateClasses( array( 'WC_Email_Customer_Invoice' ), $this->mockOrder( 'AA123456789BR' ) );

		self::assertSame( array_merge( array( 'WC_Email_Customer_Invoice' ), self::OUR_KEYS ), $classes );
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

	/**
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function mockOrder( string $trackingCode ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta' )->with( ShipmentOrderData::TRACKING_CODE_META, true )->andReturn( $trackingCode );

		return $order;
	}
}
