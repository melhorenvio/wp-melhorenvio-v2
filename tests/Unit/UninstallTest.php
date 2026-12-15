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

	private const TRUNCATED_KEY_OPTION = 'melhor_envio_integrador_truncated_key';

	/** @var mixed */
	private $originalWpdb;

	/** @var string[] */
	private array $deletedOptions = array();

	protected function setUp(): void {
		parent::setUp();

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'melhor-envio-cotacao/melhor-envio-beta.php' );
		}

		$this->originalWpdb = $GLOBALS['wpdb'] ?? null;
		Functions\when( 'get_option' )->justReturn( false );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		parent::tearDown();
	}

	public function test_uninstall_disconnects_from_melhor_integrador(): void {
		Functions\expect( 'delete_option' )->once()->with( 'melhor_envio_integrador_secret' )->andReturn( true );
		Functions\expect( 'delete_option' )->once()->with( 'melhor_envio_integrador_quotation_token' )->andReturn( true );
		Functions\expect( 'delete_option' )->once()->with( self::TRUNCATED_KEY_OPTION )->andReturn( true );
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

	public function test_uninstall_revokes_the_api_key_of_the_stored_truncated_key(): void {
		$this->givenCleanupSucceeds();
		Functions\when( 'get_option' )->alias(
			static fn( string $option, $default = false ) => $option === self::TRUNCATED_KEY_OPTION ? '1a2b3c4' : $default
		);
		$wpdb = $this->fakeApiKeysTable();
		$wpdb->expects( 'get_col' )->with( '1a2b3c4' )->andReturn( array( '42' ) );
		$wpdb->expects( 'delete' )->with( 'wp_woocommerce_api_keys', array( 'key_id' => 42 ), array( '%d' ) )->andReturn( 1 );

		require self::UNINSTALL_FILE;

		self::assertContains( self::TRUNCATED_KEY_OPTION, $this->deletedOptions );
	}

	public function test_uninstall_revokes_nothing_without_a_stored_truncated_key(): void {
		$this->givenCleanupSucceeds();
		$wpdb = $this->fakeApiKeysTable();
		$wpdb->expects( 'get_col' )->never();
		$wpdb->expects( 'delete' )->never();

		require self::UNINSTALL_FILE;

		self::assertContains( self::TRUNCATED_KEY_OPTION, $this->deletedOptions );
	}

	private function givenCleanupSucceeds(): void {
		Functions\when( 'delete_option' )->alias(
			function ( string $option ): bool {
				$this->deletedOptions[] = $option;

				return true;
			}
		);
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		$this->givenWebhooks( array() );
	}

	/**
	 * @return Mockery\MockInterface
	 */
	private function fakeApiKeysTable() {
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->allows( 'prepare' )->andReturnUsing( static fn( string $query, string $value ): string => $value );
		$GLOBALS['wpdb'] = $wpdb;

		return $wpdb;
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
