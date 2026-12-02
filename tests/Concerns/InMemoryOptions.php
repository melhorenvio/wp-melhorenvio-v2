<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Concerns;

use Brain\Monkey\Functions;

/**
 * get/update/delete_option e get/set/delete_transient sobre arrays em memória ($options, $optionAutoload, $transients, $transientTtls).
 */
trait InMemoryOptions {

	/** @var array<string, mixed> */
	protected array $options = array();

	/** @var array<string, mixed> */
	protected array $transients = array();

	/** @var array<string, int> Expiração (segundos) passada ao set_transient. */
	protected array $transientTtls = array();

	/** @var array<string, bool|null> Autoload passado ao update_option (null quando omitido). */
	protected array $optionAutoload = array();

	protected function fakeOptionsAndTransients(): void {
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value, $autoload = null ) {
				$this->options[ $name ]        = $value;
				$this->optionAutoload[ $name ] = $autoload;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->options[ $name ] );
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( $name ) {
				return $this->transients[ $name ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value, $expiration = 0 ) {
				$this->transients[ $name ]    = $value;
				$this->transientTtls[ $name ] = $expiration;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				unset( $this->transients[ $name ] );
				return true;
			}
		);
	}
}
