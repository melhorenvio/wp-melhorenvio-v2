<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Quotation;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Tests\Concerns\BuildsJwt;
use MelhorEnvio\Tests\Concerns\InMemoryOptions;
use MelhorEnvio\Tests\TestCase;
use Mockery;

require_once dirname( __DIR__, 3 ) . '/Stubs/Extra/PluginModeServiceTest.php';

final class QuotationTokenStoreTest extends TestCase {

	use BuildsJwt;
	use InMemoryOptions;

	private const NOW = 1767225600;

	private QuotationTokenStore $store;

	protected function setUp(): void {
		parent::setUp();
		$this->store = new QuotationTokenStore();
		$this->fakeOptionsAndTransients();
		\WC_Cache_Helper::$calls = array();
	}

	protected function tearDown(): void {
		\WC_Cache_Helper::$calls = array();
		$this->restoreWpdb();
		parent::tearDown();
	}

	public function test_decode_jwt_exp_reads_numeric_exp(): void {
		self::assertSame( self::NOW, QuotationTokenStore::decodeJwtExp( self::jwt( array( 'exp' => self::NOW ) ) ) );
	}

	public function test_decode_jwt_exp_handles_base64url_payload_without_padding(): void {
		$token = self::jwt(
			array(
				'exp' => self::NOW,
				'sub' => '??>>',
			)
		);

		self::assertStringNotContainsString( '=', $token );
		self::assertSame( self::NOW, QuotationTokenStore::decodeJwtExp( $token ) );
	}

	/**
	 * @dataProvider unreadableTokens
	 */
	public function test_decode_jwt_exp_returns_null_for_unreadable_token( string $token ): void {
		self::assertNull( QuotationTokenStore::decodeJwtExp( $token ) );
	}

	public function unreadableTokens(): array {
		return array(
			'without exp'         => array( self::jwt( array( 'sub' => 'store' ) ) ),
			'exp as string'       => array( self::jwt( array( 'exp' => (string) self::NOW ) ) ),
			'exp zero'            => array( self::jwt( array( 'exp' => 0 ) ) ),
			'not a jwt'           => array( 'opaque-token' ),
			'two segments'        => array( 'aGVhZGVy.cGF5bG9hZA' ),
			'empty payload'       => array( 'aGVhZGVy..c2ln' ),
			'invalid base64'      => array( 'aGVhZGVy.***.c2ln' ),
			'payload not json'    => array( 'aGVhZGVy.' . self::base64url( 'not-json' ) . '.c2ln' ),
			'payload json scalar' => array( 'aGVhZGVy.' . self::base64url( '123' ) . '.c2ln' ),
			'empty token'         => array( '' ),
		);
	}

	public function test_save_prefers_expires_at_from_integrador(): void {
		$this->store->save( self::jwt( array( 'exp' => self::NOW ) ), '2027-01-31T12:00:00Z' );

		self::assertSame( self::jwt( array( 'exp' => self::NOW ) ), $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
		self::assertSame( 1801396800, $this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] );
	}

	public function test_save_converts_offset_to_utc(): void {
		$this->store->save( 'opaque-token', '2027-01-31T09:00:00-03:00' );

		self::assertSame( 1801396800, $this->store->expiresAt() );
	}

	/**
	 * @dataProvider missingOrInvalidIsoDates
	 */
	public function test_save_falls_back_to_jwt_exp( ?string $expiresAtIso ): void {
		$this->store->save( self::jwt( array( 'exp' => self::NOW ) ), $expiresAtIso );

		self::assertSame( self::NOW, $this->store->expiresAt() );
	}

	public function missingOrInvalidIsoDates(): array {
		return array(
			'null'          => array( null ),
			'empty'         => array( '' ),
			'relative date' => array( 'tomorrow' ),
			'date only'     => array( '2027-01-31' ),
		);
	}

	/**
	 * @dataProvider previousTokens
	 */
	public function test_save_of_new_token_invalidates_cached_shipping_rates( ?string $previousToken ): void {
		if ( $previousToken !== null ) {
			$this->options[ QuotationTokenStore::TOKEN_OPTION ] = $previousToken;
		}

		$this->store->save( 'new-token', null );

		self::assertSame( array( array( 'shipping', true ) ), \WC_Cache_Helper::$calls );
	}

	public function previousTokens(): array {
		return array(
			'different token' => array( 'old-token' ),
			'no token'        => array( null ),
			'empty token'     => array( '' ),
		);
	}

	public function test_save_of_same_token_keeps_cached_shipping_rates(): void {
		$this->options[ QuotationTokenStore::TOKEN_OPTION ] = 'same-token';

		$this->store->save( 'same-token', '2027-01-31T12:00:00Z' );

		self::assertSame( array(), \WC_Cache_Helper::$calls );
		self::assertSame( 1801396800, $this->store->expiresAt() );
	}

	public function test_save_without_rate_invalidation_keeps_cached_shipping_rates(): void {
		$this->options[ QuotationTokenStore::TOKEN_OPTION ] = 'old-token';

		$this->store->save( 'new-token', null, false );

		self::assertSame( array(), \WC_Cache_Helper::$calls );
		self::assertSame( 'new-token', $this->store->getToken() );
	}

	public function test_error_state_options_are_not_autoloaded(): void {
		$this->store->markSecretRejected( 'base64:secret' );
		$this->store->markNotLinked();
		$this->store->blockUntil( self::NOW );

		self::assertSame(
			array(
				QuotationTokenStore::REJECTED_SECRET_HASH_OPTION => false,
				QuotationTokenStore::ERROR_STATE_OPTION          => false,
				QuotationTokenStore::BLOCKED_UNTIL_OPTION        => false,
			),
			$this->optionAutoload
		);
	}

	public function test_save_deletes_expires_at_when_validity_is_unknown(): void {
		$this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] = self::NOW;

		$this->store->save( 'opaque-token', null );

		self::assertArrayNotHasKey( QuotationTokenStore::EXPIRES_AT_OPTION, $this->options );
		self::assertNull( $this->store->expiresAt() );
	}

	/**
	 * @dataProvider renewalCases
	 */
	public function test_needs_renewal( ?string $token, $expiresAt, bool $expected ): void {
		if ( $token !== null ) {
			$this->options[ QuotationTokenStore::TOKEN_OPTION ] = $token;
		}

		if ( $expiresAt !== null ) {
			$this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] = $expiresAt;
		}

		self::assertSame( $expected, $this->store->needsRenewal( self::NOW ) );
	}

	public function renewalCases(): array {
		$day = 86400;

		return array(
			'no token'                       => array( null, null, true ),
			'empty token'                    => array( '', self::NOW + 30 * $day, true ),
			'expires in 8 days'              => array( 'token', self::NOW + 8 * $day, false ),
			'expires in exactly 7 days'      => array( 'token', self::NOW + 7 * $day, false ),
			'expires in 6 days'              => array( 'token', self::NOW + 6 * $day, true ),
			'expired'                        => array( 'token', self::NOW - $day, true ),
			'unknown validity'               => array( 'opaque-token', null, true ),
			'jwt exp in 20 days, no option'  => array( self::jwt( array( 'exp' => self::NOW + 20 * $day ) ), null, false ),
			'jwt exp in 2 days, no option'   => array( self::jwt( array( 'exp' => self::NOW + 2 * $day ) ), null, true ),
			'option wins over jwt exp'       => array( self::jwt( array( 'exp' => self::NOW + 2 * $day ) ), self::NOW + 20 * $day, false ),
			'expires_at stored as string'    => array( 'token', (string) ( self::NOW + 8 * $day ), false ),
			'garbage expires_at, jwt exp ok' => array( self::jwt( array( 'exp' => self::NOW + 20 * $day ) ), 'garbage', false ),
		);
	}

	public function test_secret_rejection_is_stored_as_hash_of_the_secret(): void {
		$this->store->markSecretRejected( 'base64:secret' );

		self::assertSame( hash( 'sha256', 'base64:secret' ), $this->options[ QuotationTokenStore::REJECTED_SECRET_HASH_OPTION ] );
		self::assertNotContains( 'base64:secret', $this->options );
		self::assertSame( QuotationTokenStore::STATE_SECRET_REJECTED, $this->store->errorState() );
		self::assertTrue( $this->store->isSecretRejected( 'base64:secret' ) );
		self::assertFalse( $this->store->isSecretRejected( 'base64:other' ) );
	}

	public function test_secret_is_not_rejected_without_stored_hash(): void {
		self::assertFalse( $this->store->isSecretRejected( 'base64:secret' ) );
	}

	public function test_not_linked_state(): void {
		$this->store->markNotLinked();

		self::assertSame( QuotationTokenStore::STATE_STORE_NOT_LINKED, $this->store->errorState() );
	}

	public function test_unknown_error_state_is_ignored(): void {
		$this->options[ QuotationTokenStore::ERROR_STATE_OPTION ] = 'something_else';

		self::assertNull( $this->store->errorState() );
	}

	public function test_block_until(): void {
		self::assertFalse( $this->store->isBlocked( self::NOW ) );

		$this->store->blockUntil( self::NOW + 300 );

		self::assertSame( self::NOW + 300, $this->store->blockedUntil() );
		self::assertTrue( $this->store->isBlocked( self::NOW ) );
		self::assertTrue( $this->store->isBlocked( self::NOW + 299 ) );
		self::assertFalse( $this->store->isBlocked( self::NOW + 300 ) );
	}

	public function test_clear_error_state_removes_state_block_and_rejected_hash(): void {
		$this->store->markSecretRejected( 'base64:secret' );
		$this->store->blockUntil( self::NOW + 300 );

		$this->store->clearErrorState();

		self::assertNull( $this->store->errorState() );
		self::assertNull( $this->store->blockedUntil() );
		self::assertFalse( $this->store->isSecretRejected( 'base64:secret' ) );
	}

	public function test_lock_is_exclusive_until_released(): void {
		self::assertTrue( $this->store->acquireLock( 60 ) );
		self::assertSame( 60, $this->transientTtls[ QuotationTokenStore::LOCK_TRANSIENT ] );
		self::assertFalse( $this->store->acquireLock( 60 ) );

		$this->store->releaseLock();

		self::assertArrayNotHasKey( QuotationTokenStore::LOCK_TRANSIENT, $this->transients );
		self::assertTrue( $this->store->acquireLock( 60 ) );
	}

	public function test_clear_renewal_state_keeps_token(): void {
		$this->options[ QuotationTokenStore::TOKEN_OPTION ] = 'token';
		$this->options['melhor_envio_integrador_secret']    = 'base64:secret';
		$this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] = self::NOW;
		$this->store->markSecretRejected( 'base64:secret' );
		$this->store->blockUntil( self::NOW + 300 );
		$this->transients[ QuotationTokenStore::LOCK_TRANSIENT ] = 1;

		$this->store->clearRenewalState();

		self::assertSame(
			array(
				QuotationTokenStore::TOKEN_OPTION => 'token',
				'melhor_envio_integrador_secret'  => 'base64:secret',
			),
			$this->options
		);
		self::assertSame( array(), $this->transients );
	}

	public function test_read_fresh_skips_the_request_option_cache(): void {
		$this->options[ QuotationTokenStore::TOKEN_OPTION ]                 = 'cached-token';
		$this->writtenByAnotherRequest[ QuotationTokenStore::TOKEN_OPTION ] = 'fresh-token';

		self::assertSame( 'fresh-token', QuotationTokenStore::readFresh( QuotationTokenStore::TOKEN_OPTION ) );
		self::assertSame( 'cached-token', $this->store->getToken() );
	}

	public function test_read_fresh_queries_the_options_table(): void {
		$wpdb          = Mockery::mock();
		$wpdb->options = 'wp_options';
		$wpdb->expects( 'prepare' )
			->with( 'SELECT option_value FROM wp_options WHERE option_name = %s LIMIT 1', QuotationTokenStore::TOKEN_OPTION )
			->andReturn( 'prepared' );
		$wpdb->expects( 'get_var' )->with( 'prepared' )->andReturn( '' );
		$GLOBALS['wpdb'] = $wpdb;

		self::assertNull( QuotationTokenStore::readFresh( QuotationTokenStore::TOKEN_OPTION ) );
	}

	public function test_delete_token(): void {
		$this->options[ QuotationTokenStore::TOKEN_OPTION ] = 'token';

		$this->store->deleteToken();

		self::assertNull( $this->store->getToken() );
	}
}
