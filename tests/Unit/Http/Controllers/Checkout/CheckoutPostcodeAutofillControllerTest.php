<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Http\Controllers\Checkout;

use Brain\Monkey\Functions;
use MelhorEnvio\Http\Controllers\Checkout\CheckoutPostcodeAutofillController;
use MelhorEnvio\Services\Settings\IntegradorSettingsService;
use MelhorEnvio\Tests\TestCase;

final class CheckoutPostcodeAutofillControllerTest extends TestCase {

	private CheckoutPostcodeAutofillController $controller;

	/** @var array<string, mixed> */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				return array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default;
			}
		);
		Functions\when( 'is_checkout' )->justReturn( true );
		Functions\when( 'is_wc_endpoint_url' )->justReturn( false );
		Functions\when( 'rest_url' )->alias(
			static function ( string $path ): string {
				return 'https://loja.test/wp-json/' . $path;
			}
		);
		Functions\when( 'wp_create_nonce' )->alias(
			static function ( string $action ): string {
				return 'nonce-' . $action;
			}
		);

		$this->controller = new CheckoutPostcodeAutofillController( new IntegradorSettingsService() );
	}

	public function test_register_hooks_enqueue_into_wp_enqueue_scripts(): void {
		$this->controller->register();

		self::assertNotFalse( has_action( 'wp_enqueue_scripts', array( $this->controller, 'enqueueAssets' ) ) );
	}

	public function test_enqueues_script_with_route_and_nonces_on_checkout(): void {
		$this->defineAssetConstants();

		Functions\expect( 'wp_enqueue_script' )
			->once()
			->with(
				'me-checkout-postcode',
				MELHORENVIO_URL . '/assets/js/me-checkout-postcode.js',
				array(),
				MELHORENVIO_VERSION,
				true
			);
		Functions\expect( 'wp_add_inline_script' )
			->once()
			->with(
				'me-checkout-postcode',
				'window.meCheckoutPostcode = ' . json_encode(
					array(
						'restUrl'     => 'https://loja.test/wp-json/wp-melhor-integrador/v1/postcode/',
						'nonce'       => 'nonce-me_postcode_lookup',
						'nonceHeader' => 'X-ME-Postcode-Nonce',
						'restNonce'   => 'nonce-wp_rest',
					)
				) . ';',
				'before'
			);

		$this->controller->enqueueAssets();

		$this->assertMockExpectationsMet();
	}

	public function test_skips_pages_other_than_checkout(): void {
		Functions\when( 'is_checkout' )->justReturn( false );
		$this->expectNothingEnqueued();

		$this->controller->enqueueAssets();

		$this->assertMockExpectationsMet();
	}

	public function test_skips_checkout_endpoints_such_as_order_received(): void {
		Functions\when( 'is_wc_endpoint_url' )->justReturn( true );
		$this->expectNothingEnqueued();

		$this->controller->enqueueAssets();

		$this->assertMockExpectationsMet();
	}

	public function test_skips_checkout_when_autofill_is_disabled(): void {
		$this->options['melhor_envio_integrador_settings'] = array( 'checkout' => array( 'postcode_autofill' => false ) );
		$this->expectNothingEnqueued();

		$this->controller->enqueueAssets();

		$this->assertMockExpectationsMet();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider brazilianPluginConstants
	 */
	public function test_skips_checkout_when_brazilian_checkout_plugin_is_active( string $constant ): void {
		define( $constant, '/plugins/' . $constant . '.php' );
		$this->expectNothingEnqueued();

		$this->controller->enqueueAssets();

		$this->assertMockExpectationsMet();
	}

	public function brazilianPluginConstants(): array {
		return array(
			'Link Nacional'    => array( 'WC_BETTER_SHIPPING_CALCULATOR_FOR_BRAZIL_FILE' ),
			'Brazilian Market' => array( 'CSBMW_PLUGIN_FILE' ),
		);
	}

	private function expectNothingEnqueued(): void {
		Functions\expect( 'wp_enqueue_script' )->never();
		Functions\expect( 'wp_add_inline_script' )->never();
		Functions\expect( 'wp_create_nonce' )->never();
	}

	private function defineAssetConstants(): void {
		if ( ! defined( 'MELHORENVIO_URL' ) ) {
			define( 'MELHORENVIO_URL', 'https://example.test/wp-content/plugins/melhor-envio-cotacao' );
		}

		if ( ! defined( 'MELHORENVIO_VERSION' ) ) {
			define( 'MELHORENVIO_VERSION', '9.9.9' );
		}
	}
}
