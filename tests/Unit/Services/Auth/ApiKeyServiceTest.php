<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Auth;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Auth\ApiKeyService;
use MelhorEnvio\Tests\TestCase;

final class ApiKeyServiceTest extends TestCase {

	private const OPTION_NAME = 'melhor_envio_integrador_truncated_key';

	private ApiKeyService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->service = new ApiKeyService();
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
}
