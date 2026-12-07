<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Quotation;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalScheduler;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalService;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Support\MelhorIntegradorBaseUrl;
use MelhorEnvio\Tests\Concerns\BuildsJwt;
use MelhorEnvio\Tests\Concerns\InMemoryOptions;
use MelhorEnvio\Tests\TestCase;
use Mockery;
use WP_Error;

require_once dirname( __DIR__, 3 ) . '/Stubs/Extra/PluginModeServiceTest.php';

final class QuotationTokenRenewalServiceTest extends TestCase {

	use BuildsJwt;
	use InMemoryOptions;

	private const SECRET        = 'base64:c2VjcmV0LWtleQ==';
	private const CURRENT_TOKEN = 'current-token';
	private const NEW_TOKEN     = 'new-token';
	private const ROUTE_URL     = 'https://woocommerceenvios.com/api/wordpress/v1/quotation-token';
	private const LOG_CONTEXT   = array( 'source' => 'melhor-envio-cotacao' );

	private QuotationTokenRenewalService $service;

	private array $logs = array();

	private $originalEnvBaseUrl;

	protected function setUp(): void {
		parent::setUp();

		$this->originalEnvBaseUrl = getenv( MelhorIntegradorBaseUrl::ENV );
		putenv( MelhorIntegradorBaseUrl::ENV );

		$this->options = array(
			'melhor_envio_ui_mode'           => 'integrador',
			'melhor_envio_integrador_secret' => self::SECRET,
			'home'                           => 'https://loja.example/shop',
			QuotationTokenStore::TOKEN_OPTION => self::CURRENT_TOKEN,
		);
		$this->fakeOptionsAndTransients();

		$logger = Mockery::mock( 'WC_Logger' );
		$logger->allows( 'log' )->andReturnUsing(
			function ( $level, $message, $context ): void {
				self::assertSame( self::LOG_CONTEXT, $context );
				$this->logs[] = array( $level, $message );
			}
		);
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ): bool {
				return $thing instanceof WP_Error;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response['response']['code'] ?? '';
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ): string {
				return $response['body'] ?? '';
			}
		);
		Functions\when( 'wp_remote_retrieve_header' )->alias(
			static function ( $response, $header ) {
				return $response['headers'][ $header ] ?? '';
			}
		);

		$store         = new QuotationTokenStore();
		$this->service = new QuotationTokenRenewalService( new SecretService(), $store );
	}

	protected function tearDown(): void {
		putenv( $this->originalEnvBaseUrl === false ? MelhorIntegradorBaseUrl::ENV : MelhorIntegradorBaseUrl::ENV . '=' . $this->originalEnvBaseUrl );
		parent::tearDown();
	}

	public function test_sends_secret_and_store_headers_without_body_or_redirects(): void {
		Functions\expect( 'wp_remote_post' )
			->once()
			->with(
				self::ROUTE_URL,
				array(
					'headers'     => array(
						'X-ME-Secret'         => self::SECRET,
						'Accept'              => 'application/json',
						'X-ME-Plugin-Version' => defined( 'MELHORENVIO_VERSION' ) ? MELHORENVIO_VERSION : '',
						'X-ME-Store-Url'      => 'https://loja.example/shop',
					),
					'body'        => '',
					'timeout'     => 10,
					'redirection' => 0,
				)
			)
			->andReturn( $this->issued( self::NEW_TOKEN, null ) );

		self::assertSame( self::NEW_TOKEN, $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );
	}

	public function test_uses_shared_base_url_without_trailing_slash(): void {
		$this->options[ MelhorIntegradorBaseUrl::OPTION ] = 'https://mi.example/';

		Functions\expect( 'wp_remote_post' )
			->once()
			->with( 'https://mi.example/api/wordpress/v1/quotation-token', Mockery::on( static fn( $args ) => $args['timeout'] === 5 ) )
			->andReturn( $this->issued( self::NEW_TOKEN, null ) );

		$this->service->renew( QuotationTokenRenewalService::TRIGGER_QUOTATION );
	}

	public function test_success_saves_token_and_expiry_and_clears_error_state(): void {
		$this->options[ QuotationTokenStore::ERROR_STATE_OPTION ]          = QuotationTokenStore::STATE_STORE_NOT_LINKED;
		$this->options[ QuotationTokenStore::REJECTED_SECRET_HASH_OPTION ] = hash( 'sha256', 'base64:old' );
		$this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ]        = time() - 1;
		Functions\when( 'wp_remote_post' )->justReturn( $this->issued( self::NEW_TOKEN, '2027-01-31T12:00:00Z' ) );

		$token = $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON );

		self::assertSame( self::NEW_TOKEN, $token );
		self::assertSame( self::NEW_TOKEN, $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
		self::assertSame( 1801396800, $this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] );
		self::assertArrayNotHasKey( QuotationTokenStore::ERROR_STATE_OPTION, $this->options );
		self::assertArrayNotHasKey( QuotationTokenStore::REJECTED_SECRET_HASH_OPTION, $this->options );
		self::assertArrayNotHasKey( QuotationTokenStore::BLOCKED_UNTIL_OPTION, $this->options );
		self::assertSame( array(), $this->transients, 'Lock must be released.' );
		self::assertSame(
			array( array( 'info', 'Token de cotação renovado. trigger=cron http_status=200 expires_at=2027-01-31T12:00:00Z' ) ),
			$this->logs
		);
	}

	/**
	 * @dataProvider cacheInvalidationByTrigger
	 */
	public function test_success_invalidates_cached_shipping_rates_only_on_quotation( string $trigger, array $expectedCalls ): void {
		\WC_Cache_Helper::$calls = array();
		Functions\when( 'wp_remote_post' )->justReturn( $this->issued( self::NEW_TOKEN, null ) );

		$this->service->renew( $trigger );

		self::assertSame( $expectedCalls, \WC_Cache_Helper::$calls );
	}

	public function cacheInvalidationByTrigger(): array {
		return array(
			'quotation' => array( QuotationTokenRenewalService::TRIGGER_QUOTATION, array( array( 'shipping', true ) ) ),
			'cron'      => array( QuotationTokenRenewalService::TRIGGER_CRON, array() ),
		);
	}

	public function test_success_with_null_expires_at_uses_jwt_exp(): void {
		$jwt = self::jwt( array( 'exp' => 1801396800 ) );
		Functions\when( 'wp_remote_post' )->justReturn( $this->issued( $jwt, null ) );

		self::assertSame( $jwt, $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );
		self::assertSame( 1801396800, $this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] );
	}

	public function test_success_without_readable_expiry_deletes_expires_at(): void {
		$this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] = 1801396800;
		Functions\when( 'wp_remote_post' )->justReturn( $this->issued( 'opaque-token', null ) );

		self::assertSame( 'opaque-token', $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );
		self::assertArrayNotHasKey( QuotationTokenStore::EXPIRES_AT_OPTION, $this->options );
	}

	public function test_discards_issued_token_when_store_disconnects_during_renewal(): void {
		Functions\when( 'wp_remote_post' )->alias(
			function () {
				$this->writtenByAnotherRequest[ SecretService::OPTION_NAME ] = null;
				return $this->issued( self::NEW_TOKEN, null );
			}
		);

		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );

		self::assertSame( self::CURRENT_TOKEN, $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
		self::assertSame( array(), $this->transients );
		self::assertSame( 'debug', $this->logs[0][0] );
	}

	/**
	 * @dataProvider responsesWithoutToken
	 */
	public function test_success_without_token_keeps_current_token_and_backs_off( string $body ): void {
		Functions\when( 'wp_remote_post' )->justReturn( $this->response( 200, $body ) );
		$before = time();

		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );

		self::assertSame( self::CURRENT_TOKEN, $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
		$this->assertBlockedFor( QuotationTokenRenewalService::MIN_RETRY_DELAY, $before );
		self::assertSame( 'error', $this->logs[0][0] );
		self::assertStringContainsString( 'sem token válido', $this->logs[0][1] );
		self::assertSame( array(), $this->transients );
	}

	public function responsesWithoutToken(): array {
		return array(
			'invalid json'        => array( '<html>oops</html>' ),
			'without data'        => array( '{"message":"ok"}' ),
			'without token'       => array( '{"data":{"expires_at":"2027-01-31T12:00:00Z"}}' ),
			'empty token'         => array( '{"data":{"quotation_token":"","expires_at":null}}' ),
			'token not a string'  => array( '{"data":{"quotation_token":123,"expires_at":null}}' ),
			'token with newline'  => array( '{"data":{"quotation_token":"abc\ndef","expires_at":null}}' ),
			'data not an object'  => array( '{"data":"token"}' ),
		);
	}

	public function test_unauthorized_marks_secret_as_rejected_and_stops_asking(): void {
		Functions\expect( 'wp_remote_post' )->once()->andReturn( $this->failure( 401, 'E-TWQ-0087 Segredo inválido.', 'req-401' ) );

		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );
		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_QUOTATION ) );

		self::assertSame( hash( 'sha256', self::SECRET ), $this->options[ QuotationTokenStore::REJECTED_SECRET_HASH_OPTION ] );
		self::assertSame( QuotationTokenStore::STATE_SECRET_REJECTED, $this->options[ QuotationTokenStore::ERROR_STATE_OPTION ] );
		self::assertSame( self::CURRENT_TOKEN, $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
		self::assertSame( 'error', $this->logs[0][0] );
		self::assertStringContainsString( 'trigger=cron http_status=401 request_id=req-401', $this->logs[0][1] );
		self::assertStringContainsString( 'mi_message=E-TWQ-0087 Segredo inválido.', $this->logs[0][1] );
	}

	public function test_asks_again_after_secret_changes(): void {
		$this->options[ QuotationTokenStore::REJECTED_SECRET_HASH_OPTION ] = hash( 'sha256', 'base64:b2xk' );
		$this->options[ QuotationTokenStore::ERROR_STATE_OPTION ]          = QuotationTokenStore::STATE_SECRET_REJECTED;
		Functions\expect( 'wp_remote_post' )->once()->andReturn( $this->issued( self::NEW_TOKEN, null ) );

		self::assertSame( self::NEW_TOKEN, $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );
		self::assertArrayNotHasKey( QuotationTokenStore::ERROR_STATE_OPTION, $this->options );
	}

	public function test_conflict_marks_store_not_linked_until_next_cron_run(): void {
		$nextRun = time() + 3600;
		Functions\expect( 'wp_next_scheduled' )->once()->with( QuotationTokenRenewalScheduler::HOOK )->andReturn( $nextRun );
		Functions\expect( 'wp_remote_post' )->once()->andReturn( $this->failure( 409, 'E-TWQ-0088: A loja não tem conta Melhor Envio vinculada no Melhor Integrador.', 'req-409' ) );

		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );
		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );

		self::assertSame( QuotationTokenStore::STATE_STORE_NOT_LINKED, $this->options[ QuotationTokenStore::ERROR_STATE_OPTION ] );
		self::assertSame( $nextRun, $this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] );
		self::assertSame( self::CURRENT_TOKEN, $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
		self::assertStringContainsString( 'http_status=409 request_id=req-409', $this->logs[0][1] );
	}

	/**
	 * @dataProvider nextRunsThatCannotBeUsed
	 */
	public function test_conflict_blocks_for_a_day_without_future_cron_run( $nextRun ): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( $nextRun === false ? false : time() + $nextRun );
		Functions\when( 'wp_remote_post' )->justReturn( $this->failure( 409, 'E-TWQ-0089', 'req' ) );
		$before = time();

		$this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON );

		$this->assertBlockedFor( DAY_IN_SECONDS, $before );
	}

	public function nextRunsThatCannotBeUsed(): array {
		return array(
			'not scheduled'   => array( false ),
			'overdue run'     => array( -60 ),
		);
	}

	/**
	 * @dataProvider conflictsWithoutLinkLoss
	 */
	public function test_conflict_without_link_loss_keeps_notice_off( string $trigger, string $message, int $expectedDelay ): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( time() + 7200 );
		Functions\when( 'wp_remote_post' )->justReturn( $this->failure( 409, $message, 'req' ) );
		$before = time();

		self::assertNull( $this->service->renew( $trigger ) );

		self::assertArrayNotHasKey( QuotationTokenStore::ERROR_STATE_OPTION, $this->options );
		$this->assertBlockedFor( $expectedDelay, $before );
	}

	public function conflictsWithoutLinkLoss(): array {
		$rejected = 'E-TWQ-0089: O Melhor Envio recusou o vínculo da loja com a conta.';

		return array(
			'grant rejected on quotation' => array( QuotationTokenRenewalService::TRIGGER_QUOTATION, $rejected, HOUR_IN_SECONDS ),
			'unknown code on quotation'   => array( QuotationTokenRenewalService::TRIGGER_QUOTATION, 'Conflito.', HOUR_IN_SECONDS ),
			'code not at the start'       => array( QuotationTokenRenewalService::TRIGGER_QUOTATION, 'Falha E-TWQ-0088', HOUR_IN_SECONDS ),
			'grant rejected on cron'      => array( QuotationTokenRenewalService::TRIGGER_CRON, $rejected, 7200 ),
		);
	}

	/**
	 * @dataProvider transientFailures
	 */
	public function test_transient_failure_keeps_token_and_blocks_by_retry_after( int $status, array $headers, int $expectedDelay ): void {
		Functions\when( 'wp_remote_post' )->justReturn( $this->response( $status, '{"error":{"message":"Tente mais tarde.","request_id":"req-x"}}', $headers ) );
		$before = time();

		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );

		self::assertSame( self::CURRENT_TOKEN, $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
		self::assertArrayNotHasKey( QuotationTokenStore::ERROR_STATE_OPTION, $this->options );
		$this->assertBlockedFor( $expectedDelay, $before );
		self::assertStringContainsString( "http_status={$status} request_id=req-x", $this->logs[0][1] );
	}

	public function transientFailures(): array {
		$floor = QuotationTokenRenewalService::MIN_RETRY_DELAY;

		return array(
			'429 retry-after seconds'         => array( 429, array( 'retry-after' => '900' ), 900 ),
			'429 retry-after below floor'     => array( 429, array( 'retry-after' => '20' ), $floor ),
			'429 retry-after above ceiling'   => array( 429, array( 'retry-after' => '999999' ), 86400 ),
			'429 retry-after negative'        => array( 429, array( 'retry-after' => '-5' ), $floor ),
			'429 retry-after garbage'         => array( 429, array( 'retry-after' => 'soon' ), $floor ),
			'429 repeated retry-after header' => array( 429, array( 'retry-after' => array( '600', '700' ) ), 600 ),
			'503 retry-after 300'             => array( 503, array( 'retry-after' => '300' ), $floor ),
			'500 without retry-after'         => array( 500, array(), $floor ),
			'502 without retry-after'         => array( 502, array(), $floor ),
			'403 from a firewall'             => array( 403, array(), $floor ),
			'301 redirect not followed'       => array( 301, array( 'location' => 'https://elsewhere.example' ), $floor ),
		);
	}

	public function test_rate_limit_right_after_another_renewal_neither_blocks_nor_logs_error(): void {
		Functions\when( 'wp_remote_post' )->alias(
			function () {
				$this->writtenByAnotherRequest[ QuotationTokenStore::TOKEN_OPTION ] = self::NEW_TOKEN;
				return $this->response( 429, '{}', array( 'retry-after' => '3600' ) );
			}
		);

		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );

		self::assertArrayNotHasKey( QuotationTokenStore::BLOCKED_UNTIL_OPTION, $this->options );
		self::assertSame( array( 'debug' ), array_column( $this->logs, 0 ) );
	}

	public function test_retry_after_http_date_blocks_until_that_date(): void {
		$retryAt = time() + 1200;
		Functions\when( 'wp_remote_post' )->justReturn( $this->response( 429, '{}', array( 'retry-after' => self::httpDate( $retryAt ) ) ) );

		$this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON );

		self::assertSame( $retryAt, $this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] );
	}

	public function test_retry_after_past_http_date_uses_minimum_delay(): void {
		$before = time();
		Functions\when( 'wp_remote_post' )->justReturn( $this->response( 429, '{}', array( 'retry-after' => self::httpDate( $before - 1200 ) ) ) );

		$this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON );

		$this->assertBlockedFor( QuotationTokenRenewalService::MIN_RETRY_DELAY, $before );
	}

	public function test_transport_error_blocks_for_minimum_delay(): void {
		Functions\when( 'wp_remote_post' )->justReturn( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		$before = time();

		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_QUOTATION ) );

		$this->assertBlockedFor( QuotationTokenRenewalService::MIN_RETRY_DELAY, $before );
		self::assertSame( self::CURRENT_TOKEN, $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
		self::assertStringContainsString( 'cURL error 28', $this->logs[0][1] );
		self::assertStringContainsString( 'trigger=quotation', $this->logs[0][1] );
		self::assertSame( array(), $this->transients );
	}

	public function test_quotation_trigger_blocks_for_minimum_delay_even_after_success(): void {
		Functions\expect( 'wp_remote_post' )->once()->andReturn( $this->issued( self::NEW_TOKEN, null ) );
		$before = time();

		self::assertSame( self::NEW_TOKEN, $this->service->renew( QuotationTokenRenewalService::TRIGGER_QUOTATION ) );
		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_QUOTATION ) );

		$this->assertBlockedFor( QuotationTokenRenewalService::MIN_RETRY_DELAY, $before );
	}

	public function test_quotation_trigger_keeps_longer_block(): void {
		$nextRun = time() + 7200;
		Functions\when( 'wp_next_scheduled' )->justReturn( $nextRun );
		Functions\when( 'wp_remote_post' )->justReturn( $this->failure( 409, 'E-TWQ-0088', 'req' ) );

		$this->service->renew( QuotationTokenRenewalService::TRIGGER_QUOTATION );

		self::assertSame( $nextRun, $this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] );
	}

	public function test_cron_trigger_success_does_not_block(): void {
		Functions\when( 'wp_remote_post' )->justReturn( $this->issued( self::NEW_TOKEN, null ) );

		$this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON );

		self::assertArrayNotHasKey( QuotationTokenStore::BLOCKED_UNTIL_OPTION, $this->options );
	}

	public function test_skips_request_while_another_renewal_holds_the_lock(): void {
		$this->transients[ QuotationTokenStore::LOCK_TRANSIENT ] = 1;
		Functions\expect( 'wp_remote_post' )->never();

		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_QUOTATION ) );
		self::assertSame( 1, $this->transients[ QuotationTokenStore::LOCK_TRANSIENT ], 'Lock held by someone else must stay.' );
	}

	public function test_holds_lock_for_sixty_seconds_during_request(): void {
		Functions\expect( 'wp_remote_post' )->once()->andReturnUsing(
			function () {
				self::assertArrayHasKey( QuotationTokenStore::LOCK_TRANSIENT, $this->transients );
				self::assertSame( 60, $this->transientTtls[ QuotationTokenStore::LOCK_TRANSIENT ] );
				return $this->failure( 500, '', '' );
			}
		);

		$this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON );

		self::assertSame( array(), $this->transients );
	}

	public function test_skips_request_while_blocked(): void {
		$this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] = time() + 120;
		Functions\expect( 'wp_remote_post' )->never();

		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );
		self::assertSame( array(), $this->transients );
	}

	/**
	 * @dataProvider unmetPreconditions
	 */
	public function test_skips_request_when_preconditions_are_not_met( array $overrides ): void {
		$this->options = array_merge( $this->options, $overrides );
		Functions\expect( 'wp_remote_post' )->never();

		self::assertNull( $this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON ) );
		self::assertSame( array(), $this->transients );
	}

	public function unmetPreconditions(): array {
		return array(
			'legacy mode'     => array( array( 'melhor_envio_ui_mode' => 'legacy' ) ),
			'without secret'  => array( array( 'melhor_envio_integrador_secret' => '' ) ),
			'secret rejected' => array( array( QuotationTokenStore::REJECTED_SECRET_HASH_OPTION => hash( 'sha256', self::SECRET ) ) ),
		);
	}

	public function test_logs_never_contain_token_or_secret(): void {
		$issuedToken = self::jwt( array( 'exp' => 1801396800 ) );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_remote_post' )->alias(
			function () use ( $issuedToken ) {
				static $responses = null;
				$responses = $responses ?? array(
					$this->issued( $issuedToken, null ),
					$this->response( 503, '{"error":{"message":"x","request_id":"r"}}', array( 'retry-after' => '300' ) ),
					$this->failure( 409, 'y', 'r' ),
					$this->failure( 401, 'z', 'r' ),
				);
				return array_shift( $responses );
			}
		);

		for ( $attempt = 0; $attempt < 4; $attempt++ ) {
			unset( $this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] );
			$this->service->renew( QuotationTokenRenewalService::TRIGGER_CRON );
		}

		self::assertCount( 4, $this->logs );
		foreach ( $this->logs as list( , $message ) ) {
			self::assertStringNotContainsString( $issuedToken, $message );
			self::assertStringNotContainsString( self::CURRENT_TOKEN, $message );
			self::assertStringNotContainsString( self::SECRET, $message );
			self::assertStringNotContainsStringIgnoringCase( 'X-ME-Secret', $message );
		}
	}

	private static function httpDate( int $timestamp ): string {
		return gmdate( 'D, d M Y H:i:s', $timestamp ) . ' GMT';
	}

	private function assertBlockedFor( int $seconds, int $before ): void {
		$blockedUntil = $this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] ?? null;

		self::assertIsInt( $blockedUntil );
		self::assertGreaterThanOrEqual( $before + $seconds - 2, $blockedUntil );
		self::assertLessThanOrEqual( time() + $seconds + 2, $blockedUntil );
	}

	private function issued( string $token, ?string $expiresAt ): array {
		return $this->response(
			200,
			(string) json_encode(
				array(
					'data' => array(
						'quotation_token' => $token,
						'expires_at'      => $expiresAt,
					),
				)
			),
			array( 'cache-control' => 'no-store' )
		);
	}

	private function failure( int $status, string $message, string $requestId ): array {
		return $this->response(
			$status,
			(string) json_encode(
				array(
					'error' => array(
						'message'    => $message,
						'suggestion' => 'Abra o painel.',
						'request_id' => $requestId,
					),
				)
			)
		);
	}

	private function response( int $status, string $body, array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $status ),
			'headers'  => $headers,
			'body'     => $body,
		);
	}
}
