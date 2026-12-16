<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Support;

use MelhorEnvio\Support\BrazilianCheckoutFieldsPlugins;
use MelhorEnvio\Tests\TestCase;

final class BrazilianCheckoutFieldsPluginsTest extends TestCase {

	public function test_is_inactive_when_no_known_plugin_is_loaded(): void {
		self::assertFalse( BrazilianCheckoutFieldsPlugins::isActive() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider knownPluginConstants
	 */
	public function test_is_active_when_known_plugin_constant_is_defined( string $constant ): void {
		define( $constant, '/plugins/' . $constant . '.php' );

		self::assertTrue( BrazilianCheckoutFieldsPlugins::isActive() );
	}

	public function knownPluginConstants(): array {
		return array(
			'Link Nacional'    => array( 'WC_BETTER_SHIPPING_CALCULATOR_FOR_BRAZIL_FILE' ),
			'Brazilian Market' => array( 'CSBMW_PLUGIN_FILE' ),
		);
	}
}
