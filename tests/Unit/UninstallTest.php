<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit;

use Brain\Monkey\Functions;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalScheduler;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Tests\TestCase;
use Mockery;
use WC_Data_Store;
use WC_Shipping_Zone;
use WC_Shipping_Zones;
use WC_Webhook;

/**
 * Executa o uninstall.php da raiz como o WordPress faz ao excluir o plugin.
 */
final class UninstallTest extends TestCase {

	private const UNINSTALL_FILE = __DIR__ . '/../../uninstall.php';

	protected function setUp(): void {
		parent::setUp();

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'melhor-envio-cotacao/melhor-envio-beta.php' );
		}
	}

	public function test_uninstall_disconnects_from_melhor_integrador(): void {
		Functions\expect( 'delete_option' )->once()->with( 'melhor_envio_integrador_secret' )->andReturn( true );
		Functions\expect( 'delete_option' )->once()->with( 'melhor_envio_integrador_quotation_token' )->andReturn( true );
		$this->expectTokenRenewalCleanup();
		WC_Shipping_Zone::$records[2] = array(
			'locations' => array( (object) array( 'type' => 'country', 'code' => 'BR' ) ),
			'methods'   => array( (object) array( 'id' => 'melhor_envio', 'instance_id' => 6 ) ),
		);
		WC_Shipping_Zones::$zones     = array( array( 'id' => 2 ) );
		$this->givenWebhooks(
			array(
				11 => 'https://webhook-wordpress-envios.melhorenvio.com.br/orders',
				12 => 'https://example.com/hooks/orders',
			)
		);

		require self::UNINSTALL_FILE;

		self::assertSame( array( 6 ), WC_Shipping_Zone::$instances[0]->deleted_method_instance_ids );
		self::assertSame( array( 11 ), WC_Webhook::$deleted );
	}

	public function test_uninstall_does_not_throw_when_cleanup_fails(): void {
		Functions\when( 'delete_option' )->alias(
			static function () {
				throw new \RuntimeException( 'db down' );
			}
		);
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->andThrow( new \RuntimeException( 'cron down' ) );
		$store = Mockery::mock();
		$store->allows( 'get_webhooks_ids' )->andThrow( new \RuntimeException( 'wc down' ) );
		WC_Data_Store::$stores['webhook'] = $store;

		require self::UNINSTALL_FILE;

		self::assertSame( array(), WC_Webhook::$deleted );
	}

	private function expectTokenRenewalCleanup(): void {
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( QuotationTokenRenewalScheduler::HOOK );
		Functions\expect( 'delete_transient' )->once()->with( QuotationTokenStore::LOCK_TRANSIENT );

		foreach (
			array(
				QuotationTokenStore::EXPIRES_AT_OPTION,
				QuotationTokenStore::REJECTED_SECRET_HASH_OPTION,
				QuotationTokenStore::BLOCKED_UNTIL_OPTION,
				QuotationTokenStore::ERROR_STATE_OPTION,
			) as $option
		) {
			Functions\expect( 'delete_option' )->once()->with( $option )->andReturn( true );
		}
	}

	/**
	 * @param array<int, string> $deliveryUrls
	 */
	private function givenWebhooks( array $deliveryUrls ): void {
		foreach ( $deliveryUrls as $id => $url ) {
			WC_Webhook::$records[ $id ] = array( 'delivery_url' => $url );
		}

		$store = Mockery::mock();
		$store->allows( 'get_webhooks_ids' )->andReturn( array_keys( $deliveryUrls ) );
		WC_Data_Store::$stores['webhook'] = $store;
	}
}
