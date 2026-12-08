<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Emails;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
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
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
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

	public function test_reused_instance_with_missing_order_does_not_resend_previous(): void {
		$this->stubTemplateRendering();

		$email = new ShipmentPostedEmail();
		$email->trigger( $this->mockOrder( 'Jadlog' ) );

		Functions\expect( 'wc_get_order' )->once()->with( 999 )->andReturn( false );
		$email->trigger( 999 );

		self::assertCount( 1, \WC_Email::$sent );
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
	 * @dataProvider emails
	 */
	public function test_email_settings_metadata( string $class ): void {
		/** @var AbstractShipmentEmail $email */
		$email = new $class();

		self::assertStringStartsWith( 'Melhor Envio:', $email->title );
		self::assertNotSame( '', $email->description );
		self::assertSame( 'order-updates', $email->email_group );
		self::assertStringContainsString( '{order_number}', $email->get_default_subject() );
		self::assertNotSame( '', $email->get_default_heading() );
	}

	public function test_saved_settings_override_default_toggle(): void {
		\WC_Email::$seed_settings['melhor_envio_shipment_delivered'] = array( 'enabled' => 'yes' );
		\WC_Email::$seed_settings['melhor_envio_shipment_posted']    = array( 'enabled' => 'no' );

		self::assertTrue( ( new ShipmentDeliveredEmail() )->is_enabled() );
		self::assertFalse( ( new ShipmentPostedEmail() )->is_enabled() );
	}

	public function test_trigger_sends_disabled_by_default_email_when_merchant_enables_it(): void {
		$this->stubTemplateRendering();
		\WC_Email::$seed_settings['melhor_envio_shipment_delivered'] = array( 'enabled' => 'yes' );

		$email = new ShipmentDeliveredEmail();
		$email->trigger( $this->mockOrder( 'Jadlog' ) );

		self::assertCount( 1, \WC_Email::$sent );
		self::assertSame( 'melhor_envio_shipment_delivered', \WC_Email::$sent[0]['id'] );
		self::assertSame( 'Seu pedido #1001 foi entregue', \WC_Email::$sent[0]['subject'] );
		self::assertStringContainsString( 'Situação: Entregue', \WC_Email::$sent[0]['content'] );
	}

	public function test_enabled_check_runs_after_prepare_and_honors_wc_filter(): void {
		$order = $this->mockOrder( '' );

		Filters\expectApplied( 'woocommerce_email_enabled_melhor_envio_shipment_posted' )
			->once()
			->with( true, $order, Mockery::type( ShipmentPostedEmail::class ) )
			->andReturn( false );

		( new ShipmentPostedEmail() )->trigger( $order );

		self::assertCount( 0, \WC_Email::$sent );
	}

	public function test_trigger_accepts_order_id(): void {
		$this->stubTemplateRendering();
		Functions\expect( 'wc_get_order' )->once()->with( 123 )->andReturn( $this->mockOrder( '' ) );

		( new ShipmentPostedEmail() )->trigger( 123 );

		self::assertCount( 1, \WC_Email::$sent );
		self::assertSame( 'comprador@example.com', \WC_Email::$sent[0]['to'] );
	}

	public function test_trigger_with_missing_order_does_nothing(): void {
		Functions\expect( 'wc_get_order' )->once()->with( 999 )->andReturn( false );
		Functions\expect( 'wc_get_logger' )->never();

		( new ShipmentPostedEmail() )->trigger( 999 );

		self::assertCount( 0, \WC_Email::$sent );
	}

	public function test_trigger_logs_when_recipient_filter_empties_recipient(): void {
		Filters\expectApplied( 'woocommerce_email_recipient_melhor_envio_shipment_posted' )->andReturn( '' );
		$logger = Mockery::mock( 'WC_Logger' );
		$logger->expects( 'info' )->once();
		Functions\when( 'wc_get_logger' )->justReturn( $logger );

		( new ShipmentPostedEmail() )->trigger( $this->mockOrder( '' ) );

		self::assertCount( 0, \WC_Email::$sent );
	}

	public function test_disabled_email_without_billing_email_does_not_log(): void {
		Functions\expect( 'wc_get_logger' )->never();

		( new ShipmentDeliveredEmail() )->trigger( $this->mockOrder( '', 'Maria', '' ) );

		self::assertCount( 0, \WC_Email::$sent );
	}

	public function test_reused_instance_does_not_leak_previous_order_data(): void {
		$this->stubTemplateRendering();
		$email = new ShipmentPostedEmail();

		$email->trigger( $this->mockOrder( 'Jadlog', 'Maria', 'maria@example.com' ) );
		$email->trigger(
			$this->mockOrder(
				'',
				'Joana',
				'joana@example.com',
				array(
					ShipmentOrderData::TRACKING_CODE_META => 'BB987654321BR',
					ShipmentOrderData::TRACKING_URL_META  => 'https://melhorrastreio.com.br/rastreio/BB987654321BR',
				),
				'1002'
			)
		);

		self::assertCount( 2, \WC_Email::$sent );
		$second = \WC_Email::$sent[1];

		self::assertSame( 'joana@example.com', $second['to'] );
		self::assertSame( 'Seu pedido #1002 foi enviado!', $second['subject'] );
		self::assertStringContainsString( 'BB987654321BR', $second['content'] );
		self::assertStringContainsString( 'Olá, Joana!', $second['content'] );
		self::assertStringNotContainsString( self::TRACKING_CODE, $second['content'] );
		self::assertStringNotContainsString( 'Jadlog', $second['content'] );
	}

	public function test_html_additional_content_escapes_placeholders_but_keeps_merchant_html(): void {
		$this->stubTemplateRendering();
		\WC_Email::$seed_settings['melhor_envio_shipment_posted'] = array(
			'additional_content' => '<strong>Envio por {carrier}</strong> para {customer_name}',
		);

		$email = new ShipmentPostedEmail();
		$email->trigger( $this->mockOrder( '<img src=x onerror=alert(1)>', '<script>alert(1)</script>' ) );

		$content = \WC_Email::$sent[0]['content'];

		self::assertStringContainsString( '<strong>Envio por &lt;img src=x onerror=alert(1)&gt;</strong>', $content );
		self::assertStringContainsString( 'para &lt;script&gt;alert(1)&lt;/script&gt;', $content );
		self::assertStringNotContainsString( '<script>', $content );
		self::assertStringNotContainsString( '<img src=x', $content );
	}

	public function test_html_tracking_box_escapes_shipment_data(): void {
		$this->stubTemplateRendering();

		$email = new ShipmentPostedEmail();
		$email->trigger(
			$this->mockOrder(
				'<b>Transp</b>',
				'Maria',
				'comprador@example.com',
				array(
					ShipmentOrderData::TRACKING_CODE_META => '<i>AA1</i>',
					ShipmentOrderData::TRACKING_URL_META  => self::TRACKING_URL,
				)
			)
		);

		$content = \WC_Email::$sent[0]['content'];

		self::assertStringContainsString( '&lt;i&gt;AA1&lt;/i&gt;', $content );
		self::assertStringContainsString( 'Transportadora: &lt;b&gt;Transp&lt;/b&gt;', $content );
		self::assertStringNotContainsString( '<i>AA1</i>', $content );
		self::assertStringNotContainsString( '<b>Transp</b>', $content );
	}

	public function test_subject_keeps_raw_placeholder_values(): void {
		$this->stubTemplateRendering();
		\WC_Email::$seed_settings['melhor_envio_shipment_posted'] = array( 'subject' => '{customer_name}, seu pedido saiu' );

		$email = new ShipmentPostedEmail();
		$email->trigger( $this->mockOrder( '', 'Ana & Bia' ) );

		self::assertSame( 'Ana & Bia, seu pedido saiu', \WC_Email::$sent[0]['subject'] );
	}

	public function test_html_without_tracking_url_links_to_melhor_rastreio_by_code(): void {
		$this->stubTemplateRendering();

		$email = new ShipmentPostedEmail();
		$email->prepare(
			$this->mockOrder( '', 'Maria', 'comprador@example.com', array( ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE ) )
		);
		$content = $email->get_content_html();

		self::assertStringContainsString( 'href="https://melhorrastreio.com.br/rastreio/' . self::TRACKING_CODE . '"', $content );
	}

	public function test_html_never_links_to_the_label_print_url(): void {
		$this->stubTemplateRendering();

		$email = new ShipmentPostedEmail();
		$email->prepare(
			$this->mockOrder(
				'',
				'Maria',
				'comprador@example.com',
				array(
					ShipmentOrderData::TRACKING_CODE_META => self::TRACKING_CODE,
					ShipmentOrderData::TRACKING_URL_META  => 'https://melhorenvio.com.br/imprimir/etiqueta.pdf',
				)
			)
		);
		$content = $email->get_content_html();

		self::assertStringNotContainsString( 'imprimir', $content );
		self::assertStringContainsString( 'https://melhorrastreio.com.br/rastreio/' . self::TRACKING_CODE, $content );
	}

	public function test_order_details_can_be_hidden_by_filter(): void {
		$this->stubTemplateRendering();
		Filters\expectApplied( 'melhor_envio_shipment_email_show_order_details' )->once()->andReturn( false );
		Actions\expectDone( 'woocommerce_email_order_details' )->never();

		$email = new ShipmentPostedEmail();
		$email->prepare( $this->mockOrder( '' ) );
		$email->get_content_html();

		$this->assertMockExpectationsMet();
	}

	public function test_order_details_are_rendered_by_default(): void {
		$this->stubTemplateRendering();
		Actions\expectDone( 'woocommerce_email_order_details' )->once()->with( Mockery::type( 'WC_Order' ), false, false, Mockery::type( ShipmentPostedEmail::class ) );

		$email = new ShipmentPostedEmail();
		$email->prepare( $this->mockOrder( '' ) );
		$email->get_content_html();

		$this->assertMockExpectationsMet();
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
	private function mockOrder( string $carrier, string $firstName = 'Maria', string $billingEmail = 'comprador@example.com', ?array $meta = null, string $orderNumber = '1001' ) {
		$meta = $meta ?? array(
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
		$order->allows( 'get_order_number' )->andReturn( $orderNumber );
		$order->allows( 'get_date_created' )->andReturn( new \DateTimeImmutable( '2026-10-20' ) );

		return $order;
	}
}
