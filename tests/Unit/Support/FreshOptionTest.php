<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Support;

use MelhorEnvio\Support\FreshOption;
use MelhorEnvio\Tests\Concerns\InMemoryOptions;
use MelhorEnvio\Tests\TestCase;
use Mockery;

final class FreshOptionTest extends TestCase {

	use InMemoryOptions;

	private const OPTION = 'melhor_envio_integrador_quotation_token';

	protected function setUp(): void {
		parent::setUp();
		$this->fakeOptionsAndTransients();
	}

	protected function tearDown(): void {
		$this->restoreWpdb();
		parent::tearDown();
	}

	public function test_skips_the_request_option_cache(): void {
		$this->options[ self::OPTION ]                 = 'cached-token';
		$this->writtenByAnotherRequest[ self::OPTION ] = 'fresh-token';

		self::assertSame( 'fresh-token', FreshOption::get( self::OPTION ) );
		self::assertSame( 'cached-token', get_option( self::OPTION ) );
	}

	public function test_queries_the_options_table(): void {
		$wpdb          = Mockery::mock();
		$wpdb->options = 'wp_options';
		$wpdb->expects( 'prepare' )
			->with( 'SELECT option_value FROM wp_options WHERE option_name = %s LIMIT 1', self::OPTION )
			->andReturn( 'prepared' );
		$wpdb->expects( 'get_var' )->with( 'prepared' )->andReturn( '' );
		$GLOBALS['wpdb'] = $wpdb;

		self::assertNull( FreshOption::get( self::OPTION ) );
	}
}
