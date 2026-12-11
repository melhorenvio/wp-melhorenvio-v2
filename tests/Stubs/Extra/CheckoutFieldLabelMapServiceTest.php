<?php
// phpcs:ignoreFile
/**
 * Extra fakes for the checkout field label map (Checkout Blocks additional fields).
 *
 * Loaded on demand (BuyerFieldsFixtures::givenBlocksAdditionalFields()) so tests can also run
 * without these classes, like a WooCommerce without Checkout Blocks.
 *
 * Seed: CheckoutFields::$additionalFields = array( 'acme/doc' => array( 'label' => 'CPF', 'location' => 'address' ) );
 *       CheckoutFields::$exception = new RuntimeException(); makes get_additional_fields() throw.
 * Each get_additional_fields() call is counted in CheckoutFields::$calls.
 */

namespace Automattic\WooCommerce\Blocks\Domain\Services {

	if ( ! class_exists( CheckoutFields::class ) ) {
		class CheckoutFields {

			const BILLING_FIELDS_PREFIX  = '_wc_billing/';
			const SHIPPING_FIELDS_PREFIX = '_wc_shipping/';
			const OTHER_FIELDS_PREFIX    = '_wc_other/';

			/** @var array<string, array<string, mixed>> */
			public static $additionalFields = array();

			/** @var \Throwable|null */
			public static $exception;

			/** @var int */
			public static $calls = 0;

			public function get_additional_fields(): array {
				self::$calls++;

				if ( self::$exception !== null ) {
					throw self::$exception;
				}

				return self::$additionalFields;
			}

			public static function reset(): void {
				self::$additionalFields = array();
				self::$exception        = null;
				self::$calls            = 0;
			}
		}
	}
}

namespace Automattic\WooCommerce\Blocks {

	if ( ! class_exists( Package::class ) ) {
		class Package {

			public static function container(): object {
				return new class() {
					public function get( string $id ): object {
						return new $id();
					}
				};
			}
		}
	}
}
