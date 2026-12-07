<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Quotation;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalScheduler;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalService;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Tests\Concerns\BuildsJwt;
use MelhorEnvio\Tests\Concerns\InMemoryOptions;
use MelhorEnvio\Tests\TestCase;
use Mockery;

final class QuotationTokenRenewalSchedulerTest extends TestCase {

	use BuildsJwt;
	use InMemoryOptions;

	private const HOOK   = 'melhor_envio_integrador_quotation_token_renewal';
	private const SECRET = 'base64:c2VjcmV0LWtleQ==';

	private QuotationTokenRenewalScheduler $scheduler;

	protected function setUp(): void {
		parent::setUp();

		$this->options = array(
			'melhor_envio_ui_mode'           => 'integrador',
			'melhor_envio_integrador_secret' => self::SECRET,
		);
		$this->fakeOptionsAndTransients();

		$logger = Mockery::mock( 'WC_Logger' );
		$logger->allows( 'log' );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 500 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '' );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );

		$store           = new QuotationTokenStore();
		$secrets         = new SecretService();
		$this->scheduler = new QuotationTokenRenewalScheduler( $store, new QuotationTokenRenewalService( $secrets, $store ), $secrets );
	}

	protected function tearDown(): void {
		$this->restoreWpdb();
		parent::tearDown();
	}

	public function test_register_hooks_cron_callback_and_schedule_sync(): void {
		$this->scheduler->register();

		self::assertNotFalse( has_action( self::HOOK, array( $this->scheduler, 'run' ) ) );
		self::assertNotFalse( has_action( 'init', array( $this->scheduler, 'syncSchedule' ) ) );
	}

	public function test_sync_schedules_daily_event_at_a_fixed_time_of_day_per_store(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_clear_scheduled_hook' )->never();

		$timestamps = array();
		Functions\expect( 'wp_schedule_event' )
			->times( 3 )
			->with( Mockery::type( 'int' ), 'daily', self::HOOK )
			->andReturnUsing(
				static function ( int $timestamp ) use ( &$timestamps ): bool {
					$timestamps[] = $timestamp;
					return true;
				}
			);

		foreach ( array( 'https://loja-a.example', 'https://loja-a.example', 'https://loja-b.example' ) as $home ) {
			$this->options['home'] = $home;
			$this->scheduler->syncSchedule();
		}

		$tomorrow = strtotime( 'tomorrow' );
		self::assertSame( $timestamps[0], $timestamps[1] );
		self::assertNotSame( $timestamps[0], $timestamps[2] );
		self::assertGreaterThanOrEqual( $tomorrow, min( $timestamps ) );
		self::assertLessThan( $tomorrow + DAY_IN_SECONDS, max( $timestamps ) );
	}

	public function test_sync_does_not_reschedule_existing_event(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( time() + 3600 );
		Functions\expect( 'wp_schedule_event' )->never();
		Functions\expect( 'wp_clear_scheduled_hook' )->never();

		$this->scheduler->syncSchedule();

		$this->assertMockExpectationsMet();
	}

	/**
	 * @dataProvider withoutRenewal
	 */
	public function test_sync_unschedules_when_renewal_does_not_apply( array $overrides ): void {
		$this->options = array_merge( $this->options, $overrides );
		Functions\when( 'wp_next_scheduled' )->justReturn( time() + 3600 );
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( self::HOOK );
		Functions\expect( 'wp_schedule_event' )->never();

		$this->scheduler->syncSchedule();

		$this->assertMockExpectationsMet();
	}

	/**
	 * @dataProvider withoutRenewal
	 */
	public function test_sync_does_nothing_when_renewal_does_not_apply_and_nothing_is_scheduled( array $overrides ): void {
		$this->options = array_merge( $this->options, $overrides );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_clear_scheduled_hook' )->never();
		Functions\expect( 'wp_schedule_event' )->never();

		$this->scheduler->syncSchedule();

		$this->assertMockExpectationsMet();
	}

	public function withoutRenewal(): array {
		return array(
			'legacy mode'    => array( array( 'melhor_envio_ui_mode' => 'legacy' ) ),
			'without secret' => array( array( 'melhor_envio_integrador_secret' => false ) ),
		);
	}

	public function test_run_skips_token_valid_for_more_than_seven_days(): void {
		$this->options[ QuotationTokenStore::TOKEN_OPTION ]      = 'token';
		$this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] = time() + 8 * DAY_IN_SECONDS;
		Functions\expect( 'wp_remote_post' )->never();

		$this->scheduler->run();

		$this->assertMockExpectationsMet();
	}

	/**
	 * @dataProvider tokensToRenew
	 */
	public function test_run_renews_with_ten_second_timeout( ?string $token, ?int $expiresInDays ): void {
		if ( $token !== null ) {
			$this->options[ QuotationTokenStore::TOKEN_OPTION ] = $token;
		}
		if ( $expiresInDays !== null ) {
			$this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] = time() + $expiresInDays * DAY_IN_SECONDS;
		}

		Functions\expect( 'wp_remote_post' )
			->once()
			->with( Mockery::type( 'string' ), Mockery::on( static fn( array $args ): bool => $args['timeout'] === 10 ) )
			->andReturn( array() );

		$this->scheduler->run();

		$this->assertMockExpectationsMet();
	}

	public function tokensToRenew(): array {
		return array(
			'expires in 6 days' => array( 'token', 6 ),
			'expired'           => array( 'token', -1 ),
			'unknown validity'  => array( 'opaque-token', null ),
			'without token'     => array( null, null ),
		);
	}

	public function test_run_skips_jwt_valid_for_more_than_seven_days_without_expires_at(): void {
		$this->options[ QuotationTokenStore::TOKEN_OPTION ] = self::jwt( array( 'exp' => time() + 20 * DAY_IN_SECONDS ) );
		Functions\expect( 'wp_remote_post' )->never();

		$this->scheduler->run();

		$this->assertMockExpectationsMet();
	}

	public function test_run_renews_jwt_expiring_soon_without_expires_at(): void {
		$this->options[ QuotationTokenStore::TOKEN_OPTION ] = self::jwt( array( 'exp' => time() + 2 * DAY_IN_SECONDS ) );
		Functions\expect( 'wp_remote_post' )->once()->andReturn( array() );

		$this->scheduler->run();

		$this->assertMockExpectationsMet();
	}

	/**
	 * @dataProvider withoutRenewal
	 */
	public function test_orphan_run_unschedules_without_calling_integrador( array $overrides ): void {
		$this->options = array_merge( $this->options, $overrides );
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( self::HOOK );

		$this->scheduler->run();

		$this->assertMockExpectationsMet();
	}

	public function test_unschedule_clears_hook(): void {
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( self::HOOK );

		$this->scheduler->unschedule();

		$this->assertMockExpectationsMet();
	}

	public function test_plugin_deactivation_clears_cron_and_renewal_state_but_keeps_credentials(): void {
		$this->options[ QuotationTokenStore::TOKEN_OPTION ]                = 'token';
		$this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ]           = time();
		$this->options[ QuotationTokenStore::REJECTED_SECRET_HASH_OPTION ] = 'hash';
		$this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ]        = time() + 300;
		$this->options[ QuotationTokenStore::ERROR_STATE_OPTION ]          = QuotationTokenStore::STATE_STORE_NOT_LINKED;
		$this->transients[ QuotationTokenStore::LOCK_TRANSIENT ]           = 1;
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( self::HOOK );

		QuotationTokenRenewalScheduler::onPluginDeactivation();

		self::assertSame(
			array(
				'melhor_envio_ui_mode'                => 'integrador',
				'melhor_envio_integrador_secret'      => self::SECRET,
				QuotationTokenStore::TOKEN_OPTION     => 'token',
			),
			$this->options
		);
		self::assertSame( array(), $this->transients );
	}
}
