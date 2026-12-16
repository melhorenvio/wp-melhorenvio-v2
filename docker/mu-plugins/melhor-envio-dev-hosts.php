<?php
/**
 * Plugin Name: Melhor Envio — hosts do ambiente local
 * Description: Somente dev. O cURL leva *.localhost para 127.0.0.1; as chamadas do servidor seguem para o Caddy pelo alias *.me.test.
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'http_api_curl',
	static function ( $handle, $args, $url ) {
		$host = strtolower( (string) parse_url( (string) $url, PHP_URL_HOST ) );

		if ( substr( $host, -10 ) === '.localhost' ) {
			curl_setopt( $handle, CURLOPT_CONNECT_TO, array( $host . '::' . substr( $host, 0, -10 ) . '.me.test:' ) );
		}
	},
	10,
	3
);
