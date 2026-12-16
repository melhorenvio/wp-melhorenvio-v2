<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Http\Controllers\Admin;

use Brain\Monkey\Functions;
use MelhorEnvio\Http\Controllers\Admin\QuotationTokenNoticeController;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Tests\Concerns\InMemoryOptions;
use MelhorEnvio\Tests\TestCase;

final class QuotationTokenNoticeControllerTest extends TestCase {

	use InMemoryOptions;

	private const SECRET = 'base64:c2VjcmV0LWtleQ==';

	private const SECRET_REJECTED_TEXT = 'O Melhor Envio não conseguiu renovar a autorização de cotação de frete desta loja. Abra o painel Melhor Envio para reconectar; até lá o frete pode não aparecer no checkout.';

	private const NOT_LINKED_TEXT = 'Esta loja não está vinculada a uma conta Melhor Envio. Abra o painel Melhor Envio e entre com a sua conta para voltar a cotar fretes.';

	private QuotationTokenNoticeController $controller;

	private array $capabilities = array( 'manage_woocommerce' );

	protected function setUp(): void {
		parent::setUp();

		$this->options = array(
			'melhor_envio_ui_mode'           => 'integrador',
			'melhor_envio_integrador_secret' => self::SECRET,
		);
		$this->fakeOptionsAndTransients();

		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		Functions\when( 'current_user_can' )->alias(
			function ( $capability ): bool {
				return in_array( $capability, $this->capabilities, true );
			}
		);
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ): string {
				return 'https://loja.example/wp-admin/' . $path;
			}
		);

		$this->controller = new QuotationTokenNoticeController( new QuotationTokenStore(), new SecretService() );
	}

	protected function tearDown(): void {
		$this->restoreWpdb();
		parent::tearDown();
	}

	public function test_register_hooks_admin_notice(): void {
		$this->controller->register();

		self::assertNotFalse( has_action( 'admin_notices', array( $this->controller, 'renderNotice' ) ) );
	}

	public function test_shows_secret_rejected_warning_with_link_to_panel(): void {
		$this->givenSecretRejected( self::SECRET );

		$output = $this->render();

		self::assertStringContainsString( '<div class="notice notice-warning">', $output );
		self::assertStringContainsString( self::SECRET_REJECTED_TEXT, $output );
		self::assertStringContainsString( 'href="https://loja.example/wp-admin/admin.php?page=melhor-integrador"', $output );
		self::assertStringNotContainsString( self::SECRET, $output );
	}

	public function test_shows_not_linked_warning(): void {
		$this->options[ QuotationTokenStore::ERROR_STATE_OPTION ] = QuotationTokenStore::STATE_STORE_NOT_LINKED;

		$output = $this->render();

		self::assertStringContainsString( 'notice-warning', $output );
		self::assertStringContainsString( self::NOT_LINKED_TEXT, $output );
		self::assertStringContainsString( 'admin.php?page=melhor-integrador', $output );
	}

	public function test_shows_warning_to_administrator_without_woocommerce_capability(): void {
		$this->capabilities = array( 'manage_options' );
		$this->options[ QuotationTokenStore::ERROR_STATE_OPTION ] = QuotationTokenStore::STATE_STORE_NOT_LINKED;

		self::assertStringContainsString( self::NOT_LINKED_TEXT, $this->render() );
	}

	public function test_hides_warning_without_error_state(): void {
		self::assertSame( '', $this->render() );
	}

	public function test_hides_warning_after_secret_changes(): void {
		$this->givenSecretRejected( 'base64:b2xk' );

		self::assertSame( '', $this->render() );
	}

	public function test_hides_warning_without_capability(): void {
		$this->capabilities = array( 'edit_posts' );
		$this->options[ QuotationTokenStore::ERROR_STATE_OPTION ] = QuotationTokenStore::STATE_STORE_NOT_LINKED;

		self::assertSame( '', $this->render() );
	}

	public function test_hides_warning_in_legacy_mode(): void {
		$this->options['melhor_envio_ui_mode'] = 'legacy';
		$this->options[ QuotationTokenStore::ERROR_STATE_OPTION ] = QuotationTokenStore::STATE_STORE_NOT_LINKED;

		self::assertSame( '', $this->render() );
	}

	public function test_hides_warning_without_secret(): void {
		unset( $this->options['melhor_envio_integrador_secret'] );
		$this->options[ QuotationTokenStore::ERROR_STATE_OPTION ] = QuotationTokenStore::STATE_STORE_NOT_LINKED;

		self::assertSame( '', $this->render() );
	}

	private function givenSecretRejected( string $secret ): void {
		$this->options[ QuotationTokenStore::ERROR_STATE_OPTION ]          = QuotationTokenStore::STATE_SECRET_REJECTED;
		$this->options[ QuotationTokenStore::REJECTED_SECRET_HASH_OPTION ] = hash( 'sha256', $secret );
	}

	private function render(): string {
		ob_start();
		try {
			$this->controller->renderNotice();
		} finally {
			$output = (string) ob_get_clean();
		}

		return $output;
	}
}
