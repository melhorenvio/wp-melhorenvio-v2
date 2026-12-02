<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Quotation;

use Brain\Monkey\Functions;
use MelhorEnvio\Http\Controllers\Admin\QuotationTokenNoticeController;
use MelhorEnvio\Http\Controllers\Auth\QuotationTokenController;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Services\Quotation\MelhorEnvioApiClientService;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalScheduler;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalService;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Support\MelhorIntegradorBaseUrl;
use MelhorEnvio\Tests\Concerns\BuildsJwt;
use MelhorEnvio\Tests\Concerns\InMemoryOptions;
use MelhorEnvio\Tests\TestCase;
use Mockery;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__, 3 ) . '/Stubs/Extra/PluginModeServiceTest.php';

/**
 * Fluxos ponta a ponta da renovação do token de cotação: checkout (cliente do Melhor Envio),
 * Melhor Integrador, cron, push, aviso no admin e logs, com options e transients em memória.
 */
final class QuotationTokenRenewalFlowTest extends TestCase {

	use BuildsJwt;
	use InMemoryOptions;

	private const SECRET        = 'base64:c2VncmVkby1kYS1sb2phLWZpY3RpY2lh';
	private const OLD_TOKEN     = 'old-quotation-token-fixture';
	private const QUOTATION_URL = 'https://melhorenvio.com.br/api/v2/me/shipment/calculate';
	private const RENEWAL_URL   = 'https://woocommerceenvios.com/api/wordpress/v1/quotation-token';

	private QuotationTokenStore $store;
	private QuotationTokenRenewalService $renewal;
	private MelhorEnvioApiClientService $client;

	/** @var array<int, array{url: string, args: array}> */
	private array $requests = array();

	/** @var array<int, array{0: string, 1: string}> */
	private array $logs = array();

	/** @var array<int, array|WP_Error> */
	private array $responses = array();

	/** @var callable|null Executado na primeira chamada ao Melhor Integrador (simula outra requisição concorrente). */
	private $duringRenewal;

	/** @var string|false */
	private $originalEnvBaseUrl;

	protected function setUp(): void {
		parent::setUp();

		$this->originalEnvBaseUrl = getenv( MelhorIntegradorBaseUrl::ENV );
		putenv( MelhorIntegradorBaseUrl::ENV );
		\WC_Cache_Helper::$calls = array();

		$this->options = array(
			'melhor_envio_ui_mode'            => 'integrador',
			'melhor_envio_integrador_secret'  => self::SECRET,
			'home'                            => 'https://loja-ficticia.example',
			QuotationTokenStore::TOKEN_OPTION => self::OLD_TOKEN,
		);
		$this->fakeOptionsAndTransients();

		$logger = Mockery::mock( 'WC_Logger' );
		foreach ( array( 'debug', 'info', 'warning', 'error' ) as $level ) {
			$logger->allows( $level )->andReturnUsing(
				function ( $message ) use ( $level ): void {
					$this->logs[] = array( $level, (string) $message );
				}
			);
		}
		$logger->allows( 'log' )->andReturnUsing(
			function ( $level, $message ): void {
				$this->logs[] = array( (string) $level, (string) $message );
			}
		);
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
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
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_remote_post' )->alias(
			function ( string $url, array $args ) {
				$this->requests[] = array(
					'url'  => $url,
					'args' => $args,
				);

				if ( $url === self::RENEWAL_URL && $this->duringRenewal !== null ) {
					$concurrent          = $this->duringRenewal;
					$this->duringRenewal = null;
					$concurrent();
				}

				if ( $this->responses === array() ) {
					self::fail( 'Chamada HTTP inesperada para ' . $url );
				}

				return array_shift( $this->responses );
			}
		);

		$this->store   = new QuotationTokenStore();
		$this->renewal = new QuotationTokenRenewalService( new SecretService(), $this->store );
		$this->client  = new MelhorEnvioApiClientService( $this->store, $this->renewal );
	}

	protected function tearDown(): void {
		putenv( $this->originalEnvBaseUrl === false ? MelhorIntegradorBaseUrl::ENV : MelhorIntegradorBaseUrl::ENV . '=' . $this->originalEnvBaseUrl );
		parent::tearDown();
	}

	// CA9 + extra (cache): ME 401 -> MI 200 -> ME 200, Bearer novo na segunda cotação.
	public function test_checkout_renews_rejected_token_and_quotes_again_with_new_bearer(): void {
		$expiresAt = time() + 30 * DAY_IN_SECONDS;
		$newToken  = self::jwt( array( 'exp' => $expiresAt ) );
		$service   = array(
			'id'    => 2,
			'name'  => 'SEDEX',
			'price' => '31.90',
		);
		$this->givenResponses(
			$this->meResponse( 401, '{"message":"Unauthenticated."}' ),
			$this->issued( $newToken, null ),
			$this->meResponse( 200, (string) json_encode( array( $service ) ) )
		);
		$before = time();

		$quotations = $this->client->getQuotations( '01001-000', '20040-002', $this->items() );

		self::assertSame( array( $service ), array_values( $quotations ) );
		self::assertSame( array( self::QUOTATION_URL, self::RENEWAL_URL, self::QUOTATION_URL ), array_column( $this->requests, 'url' ) );
		self::assertSame( 'Bearer ' . self::OLD_TOKEN, $this->requests[0]['args']['headers']['Authorization'] );
		self::assertSame( 'Bearer ' . $newToken, $this->requests[2]['args']['headers']['Authorization'] );

		$renewalArgs = $this->requests[1]['args'];
		self::assertSame( self::SECRET, $renewalArgs['headers']['X-ME-Secret'] );
		self::assertSame( 'application/json', $renewalArgs['headers']['Accept'] );
		self::assertSame( 'https://loja-ficticia.example', $renewalArgs['headers']['X-ME-Store-Url'] );
		self::assertArrayHasKey( 'X-ME-Plugin-Version', $renewalArgs['headers'] );
		self::assertSame( '', $renewalArgs['body'] );
		self::assertSame( 5, $renewalArgs['timeout'] );
		self::assertSame( 0, $renewalArgs['redirection'] );

		self::assertSame( $newToken, $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
		self::assertSame( $expiresAt, $this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] );
		self::assertSame( array( array( 'shipping', true ) ), \WC_Cache_Helper::$calls, 'Cache de fretes deve ser invalidado uma única vez.' );
		self::assertArrayNotHasKey( QuotationTokenStore::LOCK_TRANSIENT, $this->transients, 'Trava deve ser liberada.' );
		self::assertGreaterThanOrEqual( $before + 300, $this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] );
		self::assertLessThanOrEqual( time() + 300, $this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] );
		self::assertFalse( $this->optionAutoload[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] );
	}

	// RN piso de 300 s: outro 401 logo depois de uma renovação vinda da cotação não chama o MI.
	public function test_second_rejection_within_floor_does_not_call_integrador_again(): void {
		$this->givenResponses(
			$this->meResponse( 401, '{"message":"Unauthenticated."}' ),
			$this->issued( 'renewed-token-fixture', null ),
			$this->meResponse( 200, '[{"id":1,"name":"PAC","price":"20.00"}]' ),
			$this->meResponse( 401, '{"message":"Unauthenticated."}' )
		);

		self::assertCount( 1, $this->client->getQuotations( '01001000', '20040002', $this->items() ) );
		self::assertSame( array(), $this->client->getQuotations( '01001000', '20040002', $this->items() ) );

		self::assertSame(
			array( self::QUOTATION_URL, self::RENEWAL_URL, self::QUOTATION_URL, self::QUOTATION_URL ),
			array_column( $this->requests, 'url' )
		);
		self::assertSame( 'renewed-token-fixture', $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
	}

	// CA9: 1 renovação + 1 repetição; repetição com erro != 401 também não renova de novo.
	public function test_retry_failing_with_server_error_returns_empty_without_second_renewal(): void {
		$this->givenResponses(
			$this->meResponse( 401, '{"message":"Unauthenticated."}' ),
			$this->issued( 'renewed-token-fixture', null ),
			$this->meResponse( 500, '{"message":"Server Error"}' )
		);

		self::assertSame( array(), $this->client->getQuotations( '01001000', '20040002', $this->items() ) );
		self::assertSame( array( self::QUOTATION_URL, self::RENEWAL_URL, self::QUOTATION_URL ), array_column( $this->requests, 'url' ) );
		self::assertSame( 'renewed-token-fixture', $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
	}

	// CA9b: duas cotações concorrentes; a segunda encontra a trava ocupada e não chama o MI.
	public function test_concurrent_checkout_with_lock_taken_returns_empty_without_calling_integrador(): void {
		$concurrentResult    = null;
		$this->duringRenewal = function () use ( &$concurrentResult ): void {
			$other            = new MelhorEnvioApiClientService();
			$concurrentResult = $other->getQuotations( '01001000', '20040002', $this->items() );
		};
		$this->givenResponses(
			$this->meResponse( 401, '{"message":"Unauthenticated."}' ),
			// Respostas da cotação concorrente, servidas durante a chamada ao MI da primeira.
			$this->meResponse( 401, '{"message":"Unauthenticated."}' ),
			$this->issued( 'renewed-token-fixture', null ),
			$this->meResponse( 200, '[{"id":1,"name":"PAC","price":"20.00"}]' )
		);

		$quotations = $this->client->getQuotations( '01001000', '20040002', $this->items() );

		self::assertSame( array(), $concurrentResult );
		self::assertCount( 1, $quotations );
		self::assertSame(
			array( self::QUOTATION_URL, self::RENEWAL_URL, self::QUOTATION_URL, self::QUOTATION_URL ),
			array_column( $this->requests, 'url' ),
			'Só uma chamada ao MI entre as duas cotações.'
		);
		self::assertArrayNotHasKey( QuotationTokenStore::LOCK_TRANSIENT, $this->transients );
	}

	// CA12: 429 do MI por excesso de recusas do IP é transitório (não marca o secret como recusado).
	public function test_integrador_rate_limit_by_ip_is_transient(): void {
		$this->givenAdminCanUseConnection();
		$this->givenResponses(
			$this->meResponse( 401, '{"message":"Unauthenticated."}' ),
			$this->response(
				429,
				'{"error":{"message":"rate_limit.quotation_token.ip_minute","suggestion":"Aguarde.","request_id":"req-ip-429"}}',
				array( 'retry-after' => '45' )
			)
		);
		$before = time();

		self::assertSame( array(), $this->client->getQuotations( '01001000', '20040002', $this->items() ) );

		self::assertSame( self::OLD_TOKEN, $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
		self::assertArrayNotHasKey( QuotationTokenStore::REJECTED_SECRET_HASH_OPTION, $this->options );
		self::assertArrayNotHasKey( QuotationTokenStore::ERROR_STATE_OPTION, $this->options );
		self::assertGreaterThanOrEqual( $before + 300, $this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] );
		self::assertLessThanOrEqual( time() + 300, $this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] );
		self::assertSame( '', $this->renderNotice() );
	}

	/**
	 * CA12: Retry-After fora do padrão cai no piso de 300 s ou no teto de 1 dia.
	 *
	 * @dataProvider oddRetryAfterValues
	 */
	public function test_odd_retry_after_values_are_clamped( string $retryAfter, int $expectedDelay ): void {
		$this->givenResponses( $this->response( 429, '{}', array( 'retry-after' => $retryAfter ) ) );
		$before = time();

		self::assertNull( $this->renewal->renew( QuotationTokenRenewalService::TRIGGER_CRON, 10 ) );

		$blockedUntil = $this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ];
		self::assertGreaterThanOrEqual( $before + $expectedDelay, $blockedUntil );
		self::assertLessThanOrEqual( time() + $expectedDelay, $blockedUntil );
	}

	public function oddRetryAfterValues(): array {
		return array(
			'zero'                     => array( '0', 300 ),
			'empty'                    => array( '', 300 ),
			'with spaces'              => array( '  600  ', 600 ),
			'decimal'                  => array( '1.5', 300 ),
			'plus sign'                => array( '+600', 300 ),
			'overflowing integer'      => array( '99999999999999999999999', DAY_IN_SECONDS ),
			'exactly one day'          => array( '86400', DAY_IN_SECONDS ),
			'rfc 850 date unsupported' => array( 'Sunday, 06-Nov-94 08:49:37 GMT', 300 ),
		);
	}

	// CA12: HTTP-date mais de 1 dia à frente é limitada ao teto.
	public function test_retry_after_http_date_beyond_a_day_is_capped(): void {
		$before = time();
		$this->givenResponses( $this->response( 503, '{}', array( 'retry-after' => gmdate( 'D, d M Y H:i:s', $before + 3 * DAY_IN_SECONDS ) . ' GMT' ) ) );

		$this->renewal->renew( QuotationTokenRenewalService::TRIGGER_CRON, 10 );

		self::assertGreaterThanOrEqual( $before + DAY_IN_SECONDS, $this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] );
		self::assertLessThanOrEqual( time() + DAY_IN_SECONDS, $this->options[ QuotationTokenStore::BLOCKED_UNTIL_OPTION ] );
	}

	// CA10 + CA13: secret recusado mostra aviso; mesmo secret não insiste; secret novo renova e o aviso some.
	public function test_rejected_secret_shows_notice_until_new_secret_renews(): void {
		$this->givenAdminCanUseConnection();
		$this->givenResponses(
			$this->response( 401, '{"error":{"message":"E-TWQ-0087","request_id":"req-401"}}' ),
			$this->issued( 'renewed-token-fixture', null )
		);

		self::assertNull( $this->renewal->renew( QuotationTokenRenewalService::TRIGGER_CRON, 10 ) );
		self::assertStringContainsString( 'notice-warning', $this->renderNotice() );
		self::assertFalse( $this->optionAutoload[ QuotationTokenStore::REJECTED_SECRET_HASH_OPTION ] );
		self::assertFalse( $this->optionAutoload[ QuotationTokenStore::ERROR_STATE_OPTION ] );

		self::assertNull( $this->renewal->renew( QuotationTokenRenewalService::TRIGGER_CRON, 10 ) );
		self::assertCount( 1, $this->requests, 'Mesmo secret recusado não volta ao MI.' );

		$this->options['melhor_envio_integrador_secret'] = 'base64:bm92by1zZWdyZWRvLWZpY3RpY2lv';
		self::assertSame( 'renewed-token-fixture', $this->renewal->renew( QuotationTokenRenewalService::TRIGGER_CRON, 10 ) );

		self::assertSame( 'base64:bm92by1zZWdyZWRvLWZpY3RpY2lv', $this->requests[1]['args']['headers']['X-ME-Secret'] );
		self::assertArrayNotHasKey( QuotationTokenStore::REJECTED_SECRET_HASH_OPTION, $this->options );
		self::assertArrayNotHasKey( QuotationTokenStore::ERROR_STATE_OPTION, $this->options );
		self::assertSame( '', $this->renderNotice() );
	}

	// CA11 + CA13 + CA14: 409 bloqueia e mostra aviso; o push do token limpa bloqueio e aviso, e o cron volta a poder pedir.
	public function test_push_after_store_not_linked_clears_block_and_notice(): void {
		$this->givenAdminCanUseConnection();
		$this->givenResponses(
			$this->response( 409, '{"error":{"message":"E-TWQ-0088","request_id":"req-409"}}' ),
			$this->issued( 'cron-token-fixture', null )
		);

		self::assertNull( $this->renewal->renew( QuotationTokenRenewalService::TRIGGER_CRON, 10 ) );
		self::assertTrue( $this->store->isBlocked( time() ) );
		self::assertStringContainsString( 'não está vinculada', $this->renderNotice() );

		$pushedExp = time() + 30 * DAY_IN_SECONDS;
		$request   = new WP_REST_Request( 'POST', '/quotation-token' );
		$request->set_param( 'quotation_token', self::jwt( array( 'exp' => $pushedExp ) ) );
		$response = ( new QuotationTokenController( new SecretService(), $this->store ) )->handleRequest( $request );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( $pushedExp, $this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] );
		self::assertFalse( $this->store->isBlocked( time() ) );
		self::assertSame( '', $this->renderNotice() );
		self::assertSame( array(), \WC_Shipping_Zone::$instances, 'Push não mexe em zona.' );

		self::assertSame( 'cron-token-fixture', $this->renewal->renew( QuotationTokenRenewalService::TRIGGER_CRON, 10 ) );
	}

	// Extra: renovação do cron que devolve o mesmo token não invalida o cache de fretes.
	public function test_cron_renewal_returning_current_token_keeps_cached_rates(): void {
		$this->givenResponses( $this->issued( self::OLD_TOKEN, null ) );

		self::assertSame( self::OLD_TOKEN, $this->renewal->renew( QuotationTokenRenewalService::TRIGGER_CRON, 10 ) );
		self::assertSame( array(), \WC_Cache_Helper::$calls );
	}

	// CA3/CA4 via cron com o token vencendo: renova com timeout 10 e sem piso de bloqueio.
	public function test_cron_renews_token_close_to_expiry(): void {
		$this->options[ QuotationTokenStore::EXPIRES_AT_OPTION ] = time() + 6 * DAY_IN_SECONDS;
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		$this->givenResponses( $this->issued( 'cron-token-fixture', null ) );
		$scheduler = new QuotationTokenRenewalScheduler( $this->store, $this->renewal, new SecretService() );

		$scheduler->run();

		self::assertSame( array( self::RENEWAL_URL ), array_column( $this->requests, 'url' ) );
		self::assertSame( 10, $this->requests[0]['args']['timeout'] );
		self::assertSame( 'cron-token-fixture', $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
		self::assertArrayNotHasKey( QuotationTokenStore::BLOCKED_UNTIL_OPTION, $this->options );
	}

	// CA8: token com quebra de linha no fim não pode ser aceito (iria para o header Authorization).
	public function test_rejects_issued_token_with_trailing_newline(): void {
		$this->givenResponses( $this->issued( "token-fixture\n", null ) );

		self::assertNull( $this->renewal->renew( QuotationTokenRenewalService::TRIGGER_CRON, 10 ) );
		self::assertSame( self::OLD_TOKEN, $this->options[ QuotationTokenStore::TOKEN_OPTION ] );
	}

	// CA18: nenhum log, em nenhum caminho do checkout, leva token ou secret.
	public function test_logs_never_contain_token_or_secret_on_any_checkout_path(): void {
		$issuedToken = self::jwt( array( 'exp' => time() + 30 * DAY_IN_SECONDS ) );
		$paths       = array(
			array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5000 milliseconds' ) ),
			array( $this->response( 401, '{"error":{"message":"E-TWQ-0087","request_id":"r1"}}' ) ),
			array( $this->response( 409, '{"error":{"message":"E-TWQ-0088","request_id":"r2"}}' ) ),
			array( $this->response( 429, '{"error":{"message":"limite","request_id":"r3"}}', array( 'retry-after' => '60' ) ) ),
			array( $this->response( 503, '{"error":{"message":"E-TWQ-0090","request_id":"r4"}}', array( 'retry-after' => '300' ) ) ),
			array( $this->response( 200, '{"data":{"quotation_token":"","expires_at":null}}' ) ),
			array( $this->issued( $issuedToken, null ), $this->meResponse( 401, '{"message":"Unauthenticated."}' ) ),
			array( $this->issued( 'opaque-renewed-token', null ), $this->meResponse( 200, '[{"id":1,"name":"PAC","price":"20.00"}]' ) ),
		);

		foreach ( $paths as $responses ) {
			$this->options[ QuotationTokenStore::TOKEN_OPTION ] = self::OLD_TOKEN;
			$this->store->clearErrorState();
			$this->givenResponses( $this->meResponse( 401, '{"message":"Unauthenticated."}' ), ...$responses );

			$this->client->getQuotations( '01001000', '20040002', $this->items() );
		}

		self::assertSame( array(), $this->responses, 'Todas as respostas programadas devem ter sido consumidas.' );
		self::assertNotEmpty( $this->logs );
		foreach ( $this->logs as list( , $message ) ) {
			foreach ( array( self::OLD_TOKEN, $issuedToken, 'opaque-renewed-token', self::SECRET, 'c2VncmVkby1kYS1sb2phLWZpY3RpY2lh' ) as $secretValue ) {
				self::assertStringNotContainsString( $secretValue, $message );
			}
			self::assertStringNotContainsStringIgnoringCase( 'X-ME-Secret', $message );
			self::assertStringNotContainsStringIgnoringCase( 'Bearer', $message );
		}
	}

	/**
	 * @param array|WP_Error ...$responses
	 */
	private function givenResponses( ...$responses ): void {
		$this->responses = $responses;
	}

	private function givenAdminCanUseConnection(): void {
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ): string {
				return 'https://loja-ficticia.example/wp-admin/' . $path;
			}
		);
	}

	private function renderNotice(): string {
		ob_start();
		( new QuotationTokenNoticeController( $this->store, new SecretService() ) )->renderNotice();

		return (string) ob_get_clean();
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

	private function meResponse( int $status, string $body ): array {
		return $this->response( $status, $body );
	}

	private function response( int $status, string $body, array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $status ),
			'headers'  => $headers,
			'body'     => $body,
		);
	}

	private function items(): array {
		return array(
			array(
				'weight'          => 0.3,
				'width'           => 11,
				'height'          => 2,
				'length'          => 16,
				'quantity'        => 1,
				'insurance_value' => 10.0,
			),
		);
	}
}
