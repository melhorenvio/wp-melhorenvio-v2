<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Auth;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Auth\ApiKeyService;
use MelhorEnvio\Tests\TestCase;
use Mockery;
use RuntimeException;

final class ApiKeyServiceTest extends TestCase {

	private const OPTION_NAME = 'melhor_envio_integrador_truncated_key';

	private const API_KEYS_TABLE = 'wp_woocommerce_api_keys';

	private ApiKeyService $service;

	/** @var mixed */
	private $originalWpdb;

	/** @var Mockery\MockInterface */
	private $wpdb;

	/** @var string[] */
	private array $logged = array();

	protected function setUp(): void {
		parent::setUp();
		$this->service = new ApiKeyService();

		$this->originalWpdb = $GLOBALS['wpdb'] ?? null;
		$this->wpdb         = Mockery::mock();
		$this->wpdb->prefix = 'wp_';
		$this->wpdb->allows( 'prepare' )->andReturnUsing(
			static fn( string $query, string $value ): string => str_replace( '%s', "'{$value}'", $query )
		);
		$GLOBALS['wpdb'] = $this->wpdb;

		$logger = Mockery::mock( 'WC_Logger' );
		$logger->allows( 'warning' )->andReturnUsing(
			function ( string $message, array $context ): void {
				$this->logged[] = $message;
			}
		);
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		parent::tearDown();
	}

	public function test_get_truncated_key_returns_stored_value(): void {
		Functions\expect( 'get_option' )->once()->with( self::OPTION_NAME )->andReturn( '1a2b3c4' );

		self::assertSame( '1a2b3c4', $this->service->getTruncatedKey() );
	}

	/**
	 * @dataProvider invalidStoredValues
	 *
	 * @param mixed $stored
	 */
	public function test_get_truncated_key_returns_null_when_option_is_missing_or_invalid( $stored ): void {
		Functions\when( 'get_option' )->justReturn( $stored );

		self::assertNull( $this->service->getTruncatedKey() );
	}

	public function invalidStoredValues(): array {
		return array(
			'missing'      => array( false ),
			'empty'        => array( '' ),
			'not a string' => array( 1234567 ),
			'wrong length' => array( '1a2b3c' ),
			'not hex'      => array( '1a2b3cz' ),
		);
	}

	public function test_set_truncated_key_stores_a_valid_value_without_autoload(): void {
		Functions\when( 'get_option' )->justReturn( false );
		Functions\expect( 'update_option' )->once()->with( self::OPTION_NAME, '1a2b3c4', false )->andReturn( true );

		self::assertTrue( $this->service->setTruncatedKey( '1a2b3c4' ) );
	}

	public function test_set_truncated_key_does_not_write_when_the_value_is_unchanged(): void {
		Functions\when( 'get_option' )->justReturn( '1a2b3c4' );
		Functions\expect( 'update_option' )->never();

		self::assertTrue( $this->service->setTruncatedKey( '1a2b3c4' ) );
	}

	/**
	 * @dataProvider invalidTruncatedKeys
	 */
	public function test_set_truncated_key_rejects_an_invalid_value( string $truncatedKey ): void {
		Functions\expect( 'update_option' )->never();

		self::assertFalse( $this->service->setTruncatedKey( $truncatedKey ) );
	}

	public function invalidTruncatedKeys(): array {
		return array(
			'empty'         => array( '' ),
			'too short'     => array( '1a2b3c' ),
			'too long'      => array( '1a2b3c4d' ),
			'uppercase'     => array( '1A2B3C4' ),
			'not hex'       => array( 'ck_1234' ),
			'trailing line' => array( "1a2b3c4\n" ),
		);
	}

	public function test_delete_truncated_key_removes_the_option(): void {
		Functions\expect( 'delete_option' )->once()->with( self::OPTION_NAME )->andReturn( true );

		self::assertTrue( $this->service->deleteTruncatedKey() );
	}

	public function test_revoke_deletes_the_only_key_with_the_truncated_key(): void {
		$this->wpdb->expects( 'get_col' )
			->with( 'SELECT key_id FROM ' . self::API_KEYS_TABLE . " WHERE truncated_key = '1a2b3c4'" )
			->andReturn( array( '42' ) );
		$this->wpdb->expects( 'delete' )
			->with( self::API_KEYS_TABLE, array( 'key_id' => 42 ), array( '%d' ) )
			->andReturn( 1 );

		$this->service->revoke( '1a2b3c4' );

		self::assertSame( array(), $this->logged );
	}

	/**
	 * @dataProvider unusableTruncatedKeys
	 */
	public function test_revoke_does_not_touch_the_database_and_logs_without_a_usable_truncated_key( ?string $truncatedKey ): void {
		$this->wpdb->expects( 'get_col' )->never();
		$this->wpdb->expects( 'delete' )->never();

		$this->service->revoke( $truncatedKey );

		self::assertCount( 1, $this->logged );
		self::assertStringContainsString( 'truncated_key ausente ou inválido', $this->logged[0] );
	}

	public function unusableTruncatedKeys(): array {
		return array(
			'null'    => array( null ),
			'empty'   => array( '' ),
			'invalid' => array( "1a2b3c4' OR 1=1 -- " ),
		);
	}

	public function test_revoke_does_nothing_but_log_when_no_key_has_the_truncated_key(): void {
		$this->wpdb->allows( 'get_col' )->andReturn( array() );
		$this->wpdb->expects( 'delete' )->never();

		$this->service->revoke( '1a2b3c4' );

		self::assertCount( 1, $this->logged );
		self::assertStringContainsString( '0 chaves', $this->logged[0] );
	}

	public function test_revoke_does_not_delete_any_key_when_more_than_one_has_the_truncated_key(): void {
		$this->wpdb->allows( 'get_col' )->andReturn( array( '42', '43' ) );
		$this->wpdb->expects( 'delete' )->never();

		$this->service->revoke( '1a2b3c4' );

		self::assertCount( 1, $this->logged );
		self::assertStringContainsString( '2 chaves', $this->logged[0] );
	}

	public function test_revoke_throws_when_the_database_refuses_the_delete(): void {
		$this->wpdb->allows( 'get_col' )->andReturn( array( '42' ) );
		$this->wpdb->allows( 'delete' )->andReturn( false );

		$this->expectException( RuntimeException::class );

		$this->service->revoke( '1a2b3c4' );
	}
}
