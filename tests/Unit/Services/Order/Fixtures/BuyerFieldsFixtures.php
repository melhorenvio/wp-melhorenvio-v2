<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Order\Fixtures;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Pedido com metas e campos de checkout (clássico e Blocks) para os testes de leitura do comprador.
 */
trait BuyerFieldsFixtures {

	private function setUpBuyerFields(): void {
		Functions\when( 'remove_accents' )->alias(
			static fn( string $text ): string => strtr(
				$text,
				array(
					'á' => 'a',
					'â' => 'a',
					'ã' => 'a',
					'ç' => 'c',
					'é' => 'e',
					'ê' => 'e',
					'í' => 'i',
					'ó' => 'o',
					'õ' => 'o',
					'ú' => 'u',
					'Ú' => 'U',
					'Ç' => 'C',
					'Ã' => 'A',
					'º' => 'o',
				)
			)
		);

		$this->givenClassicCheckoutFields( array() );
	}

	private function tearDownBuyerFields(): void {
		if ( class_exists( CheckoutFields::class, false ) ) {
			CheckoutFields::reset();
		}
	}

	/**
	 * Metas na ordem em que o pedido as devolve. Valores podem ser de qualquer tipo.
	 *
	 * @param array<int, array{0: string, 1: mixed}> $meta Pares [chave, valor] (permite chave repetida).
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function mockOrderWithMeta( array $meta ) {
		$entries = array();

		foreach ( $meta as $index => list( $key, $value ) ) {
			$entry        = new \stdClass();
			$entry->id    = $index + 1;
			$entry->key   = $key;
			$entry->value = $value;
			$entries[]    = $entry;
		}

		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta_data' )->andReturn( $entries );

		return $order;
	}

	/**
	 * @param array<string, array<string, array<string, mixed>>> $sections Formato de WC_Checkout::get_checkout_fields().
	 */
	private function givenClassicCheckoutFields( array $sections ): void {
		$checkout = new class( $sections ) {

			/** @var array<string, array<string, array<string, mixed>>> */
			private array $sections;

			public function __construct( array $sections ) {
				$this->sections = $sections;
			}

			public function get_checkout_fields(): array {
				return $this->sections;
			}
		};

		Functions\when( 'WC' )->justReturn(
			new class( $checkout ) {

				private object $checkout;

				public function __construct( object $checkout ) {
					$this->checkout = $checkout;
				}

				public function checkout(): object {
					return $this->checkout;
				}
			}
		);
	}

	/**
	 * @param array<string, array<string, mixed>> $fields Formato de CheckoutFields::get_additional_fields().
	 */
	private function givenBlocksAdditionalFields( array $fields ): void {
		require_once dirname( __DIR__, 4 ) . '/Stubs/Extra/CheckoutFieldLabelMapServiceTest.php';

		CheckoutFields::$additionalFields = $fields;
	}
}
