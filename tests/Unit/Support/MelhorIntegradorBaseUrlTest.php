<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Support;

use Brain\Monkey\Functions;
use MelhorEnvio\Support\MelhorIntegradorBaseUrl;
use MelhorEnvio\Tests\TestCase;

final class MelhorIntegradorBaseUrlTest extends TestCase {

	/** @var string|false */
	private $originalEnv;

	/** @var array<string, mixed> */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		$this->originalEnv = getenv( MelhorIntegradorBaseUrl::ENV );
		putenv( MelhorIntegradorBaseUrl::ENV );

		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				return array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default;
			}
		);
	}

	protected function tearDown(): void {
		putenv( $this->originalEnv === false ? MelhorIntegradorBaseUrl::ENV : MelhorIntegradorBaseUrl::ENV . '=' . $this->originalEnv );
		parent::tearDown();
	}

	public function test_defaults_to_production_url(): void {
		self::assertSame( 'https://woocommerceenvios.com', MelhorIntegradorBaseUrl::get() );
	}

	public function test_uses_option_when_env_is_missing(): void {
		$this->options['melhor_integrador_base_url'] = 'https://option.example';

		self::assertSame( 'https://option.example', MelhorIntegradorBaseUrl::get() );
	}

	public function test_prefers_env_over_option(): void {
		putenv( MelhorIntegradorBaseUrl::ENV . '=https://env.example' );
		$this->options['melhor_integrador_base_url'] = 'https://option.example';

		self::assertSame( 'https://env.example', MelhorIntegradorBaseUrl::get() );
	}

	public function test_removes_trailing_slash_from_env(): void {
		putenv( MelhorIntegradorBaseUrl::ENV . '=https://env.example/' );

		self::assertSame( 'https://env.example', MelhorIntegradorBaseUrl::get() );
	}

	public function test_empty_env_falls_back_to_option(): void {
		putenv( MelhorIntegradorBaseUrl::ENV . '=' );
		$this->options['melhor_integrador_base_url'] = 'https://option.example/';

		self::assertSame( 'https://option.example', MelhorIntegradorBaseUrl::get() );
	}

	/**
	 * @dataProvider urlsWithTrailingSlash
	 */
	public function test_removes_trailing_slashes( string $configured, string $expected ): void {
		$this->options['melhor_integrador_base_url'] = $configured;

		self::assertSame( $expected, MelhorIntegradorBaseUrl::get() );
	}

	public function urlsWithTrailingSlash(): array {
		return array(
			'one slash'      => array( 'https://option.example/', 'https://option.example' ),
			'many slashes'   => array( 'https://option.example//', 'https://option.example' ),
			'path and slash' => array( 'https://option.example/mi/', 'https://option.example/mi' ),
		);
	}
}
