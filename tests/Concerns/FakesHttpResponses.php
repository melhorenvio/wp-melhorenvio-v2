<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Concerns;

use Brain\Monkey\Functions;
use WP_Error;

trait FakesHttpResponses {

	protected function fakeHttpResponseFunctions(): void {
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ): bool {
				return $thing instanceof WP_Error;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response['response']['code'] ?? '';
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ): string {
				return $response['body'] ?? '';
			}
		);
		Functions\when( 'wp_remote_retrieve_header' )->alias(
			static function ( $response, $header ) {
				return $response['headers'][ $header ] ?? '';
			}
		);
	}

	protected function issued( string $token, ?string $expiresAt ): array {
		return $this->response(
			200,
			(string) json_encode(
				array(
					'data' => array(
						'quotation_token' => $token,
						'expires_at'      => $expiresAt,
					),
				)
			),
			array( 'cache-control' => 'no-store' )
		);
	}

	protected function failure( int $status, string $message, string $requestId ): array {
		return $this->response(
			$status,
			(string) json_encode(
				array(
					'error' => array(
						'message'    => $message,
						'suggestion' => 'Abra o painel.',
						'request_id' => $requestId,
					),
				)
			)
		);
	}

	protected function response( int $status, string $body, array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $status ),
			'headers'  => $headers,
			'body'     => $body,
		);
	}
}
