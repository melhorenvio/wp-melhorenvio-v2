<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Concerns;

use Brain\Monkey\Functions;
use Mockery;

trait InMemoryOptions {

	protected array $options = array();

	protected array $transients = array();

	protected array $transientTtls = array();

	protected array $optionAutoload = array();

	protected array $writtenByAnotherRequest = array();

	private $originalWpdb = false;

	protected function fakeOptionsAndTransients(): void {
		if ( $this->originalWpdb === false ) {
			$this->originalWpdb = $GLOBALS['wpdb'] ?? null;
		}

		$wpdb          = Mockery::mock();
		$wpdb->options = 'wp_options';
		$wpdb->allows( 'prepare' )->andReturnUsing( static fn( string $query, string $option ): string => $option );
		$wpdb->allows( 'get_var' )->andReturnUsing(
			function ( string $option ) {
				return array_key_exists( $option, $this->writtenByAnotherRequest ) ? $this->writtenByAnotherRequest[ $option ] : ( $this->options[ $option ] ?? null );
			}
		);
		$GLOBALS['wpdb'] = $wpdb;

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

	protected function restoreWpdb(): void {
		if ( $this->originalWpdb !== false ) {
			$GLOBALS['wpdb'] = $this->originalWpdb;
		}
	}
}
