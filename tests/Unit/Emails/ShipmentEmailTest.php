<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Emails;

use Brain\Monkey\Functions;
use MelhorEnvio\Emails\AbstractShipmentEmail;
use MelhorEnvio\Emails\ShipmentDeliveredEmail;
use MelhorEnvio\Emails\ShipmentPostedEmail;
use MelhorEnvio\Emails\ShipmentProblemEmail;
use MelhorEnvio\Services\Shipment\ShipmentOrderData;
use MelhorEnvio\Tests\TestCase;
use Mockery;

final class ShipmentEmailTest extends TestCase {

	private const TRACKING_CODE = 'AA123456789BR';
	private const TRACKING_URL  = 'https://melhorrastreio.com.br/rastreio/AA123456789BR';

	protected function setUp(): void {
		parent::setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wc_format_datetime' )->justReturn( '20/10/2026' );
	}

	/**
	 * @dataProvider emails
	 */
	public function test_email_contract( string $class, string $id, string $enabledByDefault ): void {
		/** @var AbstractShipmentEmail $email */
		$email = new $class();

		self::assertSame( $id, $email->id );
		self::assertTrue( $email->customer_email );
		self::assertSame( $enabledByDefault, $email->enabled );
		self::assertSame( 'emails/melhor-envio-shipment.php', $email->template_html );
		self::assertSame( 'emails/plain/melhor-envio-shipment.php', $email->template_plain );
		self::assertFileExists( $email->template_base . $email->template_html );
		self::assertFileExists( $email->template_base . $email->template_plain );
	}

	public function emails(): array {
		return array(
			'posted'    => array( ShipmentPostedEmail::class, 'melhor_envio_shipment_posted', 'yes' ),
			'delivered' => array( ShipmentDeliveredEmail::class, 'melhor_envio_shipment_delivered', 'no' ),
			'problem'   => array( ShipmentProblemEmail::class, 'melhor_envio_shipment_problem', 'no' ),
		);
	}

	public function test_placeholders_are_replaced_with_order_data(): void {
		$email = new ShipmentPostedEmail();
		$email->prepare( $this->mockOrder( 'Jadlog' ) );

		self::assertSame(
			'AA123456789BR|' . self::TRACKING_URL . '|Jadlog|Postado|Maria|1001|20/10/2026|Loja Teste',
			$email->format_string( '{tracking_code}|{tracking_url}|{carrier}|{shipment_status}|{customer_name}|{order_number}|{order_date}|{site_title}' )
		);
		self::assertSame( 'Seu pedido #1001 foi enviado!', $email->get_subject() );
		self::assertSame( 'comprador@example.com', $email->get_recipient() );
	}

	public function test_problem_email_uses_its_own_status_label(): void {
		$email = new ShipmentProblemEmail();
		$email->prepare( $this->mockOrder( '' ) );

		self::assertSame( 'Problema na entrega|', $email->format_string( '{shipment_status}|{carrier}' ) );
	}

	public function test_trigger_does_not_send_when_disabled(): void {
		$email = new ShipmentDeliveredEmail();
		$email->trigger( $this->mockOrder( '' ) );

		self::assertCount( 0, \WC_Email::$sent );
	}

	public function test_trigger_sends_rendered_html_template(): void {
		$this->stubTemplateRendering();

		$email = new ShipmentPostedEmail();
		$email->trigger( $this->mockOrder( 'Jadlog' ) );

		self::assertCount( 1, \WC_Email::$sent );
		$content = \WC_Email::$sent[0]['content'];

		self::assertStringContainsString( 'Olá, Maria! Seu pedido #1001 foi postado', $content );
		self::assertStringContainsString( self::TRACKING_CODE, $content );
		self::assertStringContainsString( 'href="' . self::TRACKING_URL . '"', $content );
		self::assertStringContainsString( 'Transportadora: Jadlog', $content );
		self::assertStringContainsString( 'Obrigado por comprar na Loja Teste!', $content );
	}

	public function test_html_intro_escapes_customer_data(): void {
		$this->stubTemplateRendering();

		$email = new ShipmentPostedEmail();
		$email->trigger( $this->mockOrder( '', '<a href="https://evil.test">Rastreie aqui</a>' ) );

		$content = \WC_Email::$sent[0]['content'];

		self::assertStringNotContainsString( '<a href="https://evil.test">', $content );
		self::assertStringContainsString( '&lt;a href=&quot;https://evil.test&quot;&gt;', $content );
		self::assertSame( '<a href="https://evil.test">Rastreie aqui</a>', $email->format_string( '{customer_name}' ), 'Os placeholders voltam ao valor original depois do HTML.' );
	}

	public function test_trigger_logs_and_does_not_send_without_billing_email(): void {
		$logger = Mockery::mock( 'WC_Logger' );
		$logger->expects( 'info' )->once()->with( Mockery::pattern( '/melhor_envio_shipment_posted.*pedido 123/' ), array( 'source' => 'melhor-envio' ) );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );

		$email = new ShipmentPostedEmail();
		$email->trigger( $this->mockOrder( '', 'Maria', '' ) );

		self::assertCount( 0, \WC_Email::$sent );
	}

	public function test_plain_template_renders_tracking(): void {
		$this->stubTemplateRendering();

		$email = new ShipmentPostedEmail();
		$email->prepare( $this->mockOrder( '' ) );
		$content = $email->get_content_plain();

		self::assertStringContainsString( 'Código de rastreio: ' . self::TRACKING_CODE, $content );
		self::assertStringContainsString( 'Rastrear pedido: ' . self::TRACKING_URL, $content );
		self::assertStringNotContainsString( 'Transportadora', $content );
	}

	/**
	 * Renderiza os templates reais do plugin (wc_get_template_html com template_base).
	 */
	private function stubTemplateRendering(): void {
		Functions\when( 'wc_get_template_html' )->alias(
			static function ( string $template, array $args, string $templatePath, string $defaultPath ): string {
				extract( $args ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
				ob_start();
				include $defaultPath . $template;
				return (string) ob_get_clean();
			}
		);
		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( 'wpautop' )->returnArg();
		Functions\when( 'wptexturize' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
	}

	/**
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function mockOrder( string $carrier, string $firstName = 'Maria', string $billingEmail = 'comprador@example.com' ) {
		$meta = array(
			ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE,
			ShipmentOrderData::TRACKING_URL_META  => self::TRACKING_URL,
		);

		$shippingItem = Mockery::mock( 'WC_Order_Item_Shipping' );
		$shippingItem->allows( 'get_meta' )->andReturn( $carrier );

		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( $meta ) {
				return $meta[ $key ] ?? '';
			}
		);
		$order->allows( 'get_shipping_methods' )->andReturn( array( $shippingItem ) );
		$order->allows( 'get_billing_email' )->andReturn( $billingEmail );
		$order->allows( 'get_billing_first_name' )->andReturn( $firstName );
		$order->allows( 'get_id' )->andReturn( 123 );
		$order->allows( 'get_order_number' )->andReturn( '1001' );
		$order->allows( 'get_date_created' )->andReturn( new \DateTimeImmutable( '2026-10-20' ) );

		return $order;
	}
}
