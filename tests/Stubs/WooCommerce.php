<?php
// phpcs:ignoreFile
/**
 * In-memory fakes for WooCommerce classes that src/ instantiates with `new`, calls statically,
 * or extends. State lives in static properties and is reset by WooCommerceFakes::reset()
 * (called from MelhorEnvio\Tests\TestCase::tearDown()).
 *
 * Classes that are only type-hinted or received as arguments (WC_Order, WC_Product,
 * WC_Order_Item_Product...) should be mocked with Mockery instead.
 */

if ( ! class_exists( 'WC_Webhook' ) ) {
	/**
	 * Seed: WC_Webhook::$records[ $id ] = array( 'delivery_url' => '...', 'topic' => 'order.updated', 'status' => 'active' );
	 * Any get_<prop>() reads from the seeded record. delete() pushes the id into WC_Webhook::$deleted;
	 * process( $arg ) pushes array( $id, $arg ) into WC_Webhook::$processed.
	 */
	class WC_Webhook {

		/** @var array<int, array<string, mixed>> */
		public static $records = array();

		/** @var int[] */
		public static $deleted = array();

		/** @var array<int, array{0: int, 1: mixed}> */
		public static $processed = array();

		/** @var int */
		private $id;

		public function __construct( $id = 0 ) {
			$this->id = (int) $id;
		}

		public function get_id(): int {
			return $this->id;
		}

		public function delete( bool $force = false ): bool {
			self::$deleted[] = $this->id;
			return true;
		}

		/**
		 * @param mixed $arg
		 * @return mixed
		 */
		public function process( $arg ) {
			self::$processed[] = array( $this->id, $arg );
			return $arg;
		}

		/** @return mixed */
		public function __call( string $name, array $args ) {
			if ( strpos( $name, 'get_' ) === 0 ) {
				return self::$records[ $this->id ][ substr( $name, 4 ) ] ?? '';
			}

			throw new BadMethodCallException( "WC_Webhook fake does not implement {$name}()." );
		}
	}
}

if ( ! class_exists( 'WC_Data_Store' ) ) {
	/**
	 * Seed: WC_Data_Store::$stores['webhook'] = Mockery::mock(); (or any object).
	 */
	class WC_Data_Store {

		/** @var array<string, object> */
		public static $stores = array();

		public static function load( string $object_type ): object {
			if ( $object_type === 'shipping-zone' && ! isset( self::$stores[ $object_type ] ) ) {
				return new WC_Shipping_Zone_Data_Store_Fake();
			}

			if ( ! isset( self::$stores[ $object_type ] ) ) {
				throw new RuntimeException( "No fake data store seeded for '{$object_type}'." );
			}

			return self::$stores[ $object_type ];
		}
	}
}

if ( ! class_exists( 'WC_Shipping_Zone_Data_Store_Fake' ) ) {
	/**
	 * Data store padrão de 'shipping-zone': devolve as linhas cruas da tabela de métodos a partir de
	 * WC_Shipping_Zone::$records[ $id ]['methods'] e ['unregistered_methods']. Os 'unregistered_methods'
	 * simulam métodos sem classe registrada, que só aparecem aqui e não em get_shipping_methods().
	 */
	class WC_Shipping_Zone_Data_Store_Fake {

		public function get_methods( $zone_id, $enabled_only ): array {
			$record = WC_Shipping_Zone::$records[ (int) $zone_id ] ?? array();
			$rows   = array();

			foreach ( array_merge( $record['methods'] ?? array(), $record['unregistered_methods'] ?? array() ) as $method ) {
				$rows[] = (object) array(
					'method_id'   => $method->id,
					'instance_id' => (string) $method->instance_id,
				);
			}

			return $rows;
		}
	}
}

if ( ! class_exists( 'WC_Shipping_Zone' ) ) {
	/**
	 * Seed an existing zone: WC_Shipping_Zone::$records[ $id ] = array(
	 *     'locations' => array( (object) array( 'type' => 'country', 'code' => 'BR' ) ),
	 *     'methods'   => array( (object) array( 'id' => 'melhor_envio', 'instance_id' => 7 ) ),
	 * );
	 * Every instance (seeded or new) is pushed into WC_Shipping_Zone::$instances for assertions.
	 */
	class WC_Shipping_Zone {

		/** @var array<int, array<string, mixed>> */
		public static $records = array();

		/** @var WC_Shipping_Zone[] */
		public static $instances = array();

		public $id;

		public $zone_name = '';

		public $locations = array();

		public $methods = array();

		public $added_methods = array();

		public $deleted_method_instance_ids = array();

		public $saved = false;

		public function __construct( $zone = null ) {
			$this->id = $zone === null ? null : (int) $zone;

			if ( $this->id !== null && isset( self::$records[ $this->id ] ) ) {
				$this->locations = self::$records[ $this->id ]['locations'] ?? array();
				$this->methods   = self::$records[ $this->id ]['methods'] ?? array();
				$this->zone_name = self::$records[ $this->id ]['zone_name'] ?? '';
			}

			self::$instances[] = $this;
		}

		public function get_id() {
			return $this->id;
		}

		public function get_zone_name(): string {
			return $this->zone_name;
		}

		public function set_zone_name( string $name ): void {
			$this->zone_name = $name;
		}

		public function get_zone_locations(): array {
			return $this->locations;
		}

		public function add_location( string $code, string $type ): void {
			$this->locations[] = (object) array( 'code' => $code, 'type' => $type );
		}

		public function get_shipping_methods( bool $enabled_only = false, string $context = 'admin' ): array {
			if ( ! $enabled_only ) {
				return $this->methods;
			}

			return array_values(
				array_filter(
					$this->methods,
					static function ( $method ): bool {
						return ( $method->enabled ?? 'yes' ) === 'yes';
					}
				)
			);
		}

		public function add_shipping_method( string $type ): int {
			$this->added_methods[] = $type;
			$method                = (object) array( 'id' => $type, 'instance_id' => 1000 + count( $this->added_methods ) );
			$this->methods[]       = $method;

			if ( $this->id !== null && isset( self::$records[ $this->id ] ) ) {
				self::$records[ $this->id ]['methods'][] = $method;
			}

			return count( $this->added_methods );
		}

		public function delete_shipping_method( $instance_id ): bool {
			$this->deleted_method_instance_ids[] = (int) $instance_id;
			return true;
		}

		public function save(): int {
			$this->saved = true;
			return (int) $this->id;
		}
	}
}

if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
	/**
	 * Seed: WC_Shipping_Zones::$zones = array( array( 'id' => 1 ) );
	 *       WC_Shipping_Zones::$matching_zone = new WC_Shipping_Zone( 1 );
	 */
	class WC_Shipping_Zones {

		/** @var array<int, array<string, mixed>> */
		public static $zones = array();

		/** @var WC_Shipping_Zone|null */
		public static $matching_zone;

		public static function get_zones( string $context = 'admin' ): array {
			return self::$zones;
		}

		public static function get_zone_matching_package( $package ): WC_Shipping_Zone {
			return self::$matching_zone ?? new WC_Shipping_Zone( 0 );
		}
	}
}

if ( ! class_exists( 'WC_Shipping_Method' ) ) {
	/**
	 * Base class for MelhorEnvioShippingService. get_option() reads $instance_settings / $settings
	 * (seed via WC_Shipping_Method::$seed_settings before instantiation); add_rate() records into $rates.
	 */
	abstract class WC_Shipping_Method {

		/** @var array<string, mixed> Settings applied to the next instance created. */
		public static $seed_settings = array();

		public $id = '';

		public $instance_id = 0;

		public $method_title = '';

		public $method_description = '';

		public $title = '';

		public $enabled = 'yes';

		public $supports = array( 'products' );

		public $form_fields = array();

		public $instance_form_fields = array();

		public $settings = array();

		public $instance_settings = array();

		public $rates = array();

		public function __construct( $instance_id = 0 ) {
			$this->instance_id       = (int) $instance_id;
			$this->instance_settings = self::$seed_settings;
		}

		public function init_settings(): void {
			$this->settings = self::$seed_settings;
		}

		/** @return mixed */
		public function get_option( string $key, $empty_value = null ) {
			if ( array_key_exists( $key, $this->instance_settings ) ) {
				return $this->instance_settings[ $key ];
			}

			return $this->settings[ $key ] ?? $empty_value;
		}

		public function add_rate( array $args = array() ): void {
			$this->rates[] = $args;
		}

		public function process_admin_options(): bool {
			return true;
		}
	}
}

if ( ! class_exists( 'WC_Meta_Data' ) ) {
	/**
	 * Minimal WC_Meta_Data: same change tracking as WooCommerce (data x current_data, strict compare).
	 * new WC_Meta_Data( array( 'id' => 10, 'key' => 'k', 'value' => 'v' ) ); $meta->value = 'x';
	 */
	class WC_Meta_Data {

		private array $current_data;

		private array $data;

		public function __construct( array $meta = array() ) {
			$this->current_data = $meta;
			$this->data         = $meta;
		}

		public function __set( $key, $value ) {
			$this->current_data[ $key ] = $value;
		}

		public function __isset( $key ) {
			return array_key_exists( $key, $this->current_data );
		}

		public function __get( $key ) {
			return $this->current_data[ $key ] ?? null;
		}

		public function get_changes() {
			$changes = array();
			foreach ( $this->current_data as $id => $value ) {
				if ( ! array_key_exists( $id, $this->data ) || $value !== $this->data[ $id ] ) {
					$changes[ $id ] = $value;
				}
			}
			return $changes;
		}
	}
}

if ( ! class_exists( 'WC_Email' ) ) {
	/**
	 * Base class for src/Emails. Seed settings per email id before instantiation:
	 * WC_Email::$seed_settings['melhor_envio_shipment_posted'] = array( 'enabled' => 'no' );
	 * send() records array( id, to, subject, content ) into WC_Email::$sent.
	 */
	class WC_Email {

		/** @var array<string, array<string, mixed>> */
		public static $seed_settings = array();

		/** @var array<int, array{id: string, to: string, subject: string, content: string}> */
		public static $sent = array();

		public $id = '';

		public $title = '';

		public $description = '';

		public $customer_email = false;

		public $email_group = '';

		public $template_html = '';

		public $template_plain = '';

		public $template_base;

		public $placeholders = array();

		public $object;

		public $recipient = '';

		public $enabled = 'yes';

		public $form_fields = array();

		public $settings = array();

		public function __construct() {
			$this->placeholders = array_merge( array( '{site_title}' => 'Loja Teste' ), $this->placeholders );

			$this->init_form_fields();
			$this->init_settings();

			$this->enabled = $this->get_option( 'enabled' );
		}

		public function init_form_fields() {
			$this->form_fields = array(
				'enabled'            => array( 'default' => 'yes' ),
				'subject'            => array( 'default' => '' ),
				'heading'            => array( 'default' => '' ),
				'additional_content' => array( 'default' => $this->get_default_additional_content() ),
			);
		}

		public function init_settings(): void {
			$defaults = array_map(
				static function ( array $field ) {
					return $field['default'] ?? '';
				},
				$this->form_fields
			);

			$this->settings = array_merge( $defaults, self::$seed_settings[ $this->id ] ?? array() );
		}

		/** @return mixed */
		public function get_option( $key, $empty_value = null ) {
			return $this->settings[ $key ] ?? $empty_value;
		}

		/** Igual ao WC: o filtro recebe o objeto já carregado no e-mail. */
		public function is_enabled() {
			return apply_filters( 'woocommerce_email_enabled_' . $this->id, 'yes' === $this->enabled, $this->object, $this );
		}

		public function format_string( $string ) {
			return str_replace( array_keys( $this->placeholders ), array_values( $this->placeholders ), (string) $string );
		}

		public function get_default_subject() {
			return '';
		}

		public function get_default_heading() {
			return '';
		}

		public function get_default_additional_content() {
			return '';
		}

		public function get_subject() {
			return $this->format_string( $this->get_option( 'subject' ) ?: $this->get_default_subject() );
		}

		public function get_heading() {
			return $this->format_string( $this->get_option( 'heading' ) ?: $this->get_default_heading() );
		}

		public function get_additional_content() {
			return $this->format_string( $this->get_option( 'additional_content' ) );
		}

		/** Igual ao WC: o filtro pode trocar ou esvaziar o destinatário. */
		public function get_recipient() {
			return (string) apply_filters( 'woocommerce_email_recipient_' . $this->id, $this->recipient, $this->object, $this );
		}

		public function get_content() {
			return $this->get_content_html();
		}

		public function get_content_html() {
			return '';
		}

		public function get_content_plain() {
			return '';
		}

		public function get_headers() {
			return '';
		}

		public function get_attachments() {
			return array();
		}

		public function setup_locale() {}

		public function restore_locale() {}

		public function send( $to, $subject, $message, $headers, $attachments ) {
			self::$sent[] = array(
				'id'      => $this->id,
				'to'      => $to,
				'subject' => $subject,
				'content' => $message,
			);

			return true;
		}
	}
}

if ( ! class_exists( 'WC_DateTime' ) ) {
	/**
	 * Same base as WooCommerce (extends DateTime); date_i18n() formats without translating.
	 */
	class WC_DateTime extends DateTime {

		public function date_i18n( $format = 'Y-m-d' ) {
			return $this->format( $format );
		}
	}
}

final class WooCommerceFakes {

	public static function reset(): void {
		WC_Webhook::$records             = array();
		WC_Webhook::$deleted             = array();
		WC_Webhook::$processed           = array();
		WC_Data_Store::$stores           = array();
		WC_Shipping_Zone::$records       = array();
		WC_Shipping_Zone::$instances     = array();
		WC_Shipping_Zones::$zones        = array();
		WC_Shipping_Zones::$matching_zone = null;
		WC_Shipping_Method::$seed_settings = array();
		WC_Email::$seed_settings           = array();
		WC_Email::$sent                    = array();
	}
}
