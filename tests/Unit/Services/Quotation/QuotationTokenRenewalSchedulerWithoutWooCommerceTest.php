<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Quotation;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalScheduler;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalService;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Tests\Concerns\InMemoryOptions;
use MelhorEnvio\Tests\TestCase;

/**
 * Processo isolado: o Brain Monkey declara wc_get_logger() quando outro teste o stuba, e a função
 * continua existindo até o fim do processo.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class QuotationTokenRenewalSchedulerWithoutWooCommerceTest extends TestCase {

	use InMemoryOptions;

	private const HOOK = 'melhor_envio_integrador_quotation_token_renewal';

	private QuotationTokenRenewalScheduler $scheduler;

	protected function setUp(): void {
		parent::setUp();

		$this->options = array(
			'melhor_envio_ui_mode'           => 'integrador',
			'melhor_envio_integrador_secret' => 'base64:c2VjcmV0LWtleQ==',
		);
		$this->fakeOptionsAndTransients();

		$store           = new QuotationTokenStore();
		$secrets         = new SecretService();
		$this->scheduler = new QuotationTokenRenewalScheduler( $store, new QuotationTokenRenewalService( $secrets, $store ), $secrets );
	}

	public function test_run_unschedules_without_calling_integrador(): void {
		self::assertFalse( function_exists( 'wc_get_logger' ) );
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( self::HOOK );

		$this->scheduler->run();

		$this->assertMockExpectationsMet();
	}

	public function test_sync_does_not_schedule(): void {
		self::assertFalse( function_exists( 'wc_get_logger' ) );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_event' )->never();

		$this->scheduler->syncSchedule();

		$this->assertMockExpectationsMet();
	}
}
