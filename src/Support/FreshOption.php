<?php

declare(strict_types=1);

namespace MelhorEnvio\Support;

final class FreshOption {

	public static function get( string $option ): ?string {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) );

		return is_string( $value ) && $value !== '' ? $value : null;
	}
}
