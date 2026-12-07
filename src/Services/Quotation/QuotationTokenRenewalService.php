<?php

declare(strict_types=1);

namespace MelhorEnvio\Services\Quotation;

use DateTimeImmutable;
use DateTimeZone;
use MelhorEnvio\Services\Admin\PluginModeService;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Support\MelhorIntegradorBaseUrl;

final class QuotationTokenRenewalService {

	public const TRIGGER_CRON      = 'cron';
	public const TRIGGER_QUOTATION = 'quotation';
	public const MIN_RETRY_DELAY   = 360;

	private const ROUTE            = '/api/wordpress/v1/quotation-token';
	private const LOCK_TTL         = 60;
	private const LOG_CONTEXT      = array( 'source' => 'melhor-envio-cotacao' );
	private const TOKEN_PATTERN    = '/^[\x21-\x7E]+$/D';
	private const HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';
	private const NOT_LINKED_CODE  = 'E-TWQ-0088';
	private const TIMEOUTS         = array(
		self::TRIGGER_CRON      => 10,
		self::TRIGGER_QUOTATION => 5,
	);

	private SecretService $secrets;
	private QuotationTokenStore $tokenStore;

	public function __construct( SecretService $secrets, QuotationTokenStore $tokenStore ) {
		$this->secrets    = $secrets;
		$this->tokenStore = $tokenStore;
	}

	public function renew( string $trigger ): ?string {
		$secret = $this->secrets->getSecret();

		if ( ! PluginModeService::isIntegradorMode() || $secret === null || $this->tokenStore->isSecretRejected( $secret ) ) {
			return null;
		}

		$now = time();

		if ( $this->tokenStore->isBlocked( $now ) ) {
			$this->log( 'debug', 'Renovação do token de cotação adiada: bloqueio vigente.', $trigger );
			return null;
		}

		if ( ! $this->tokenStore->acquireLock( self::LOCK_TTL ) ) {
			$this->log( 'debug', 'Renovação do token de cotação ignorada: outra renovação em andamento.', $trigger );
			return null;
		}

		try {
			$token = $this->requestToken( $secret, $trigger, $now );

			if ( $trigger === self::TRIGGER_QUOTATION ) {
				$this->tokenStore->blockUntil( max( (int) $this->tokenStore->blockedUntil(), $now + self::MIN_RETRY_DELAY ) );
			}

			return $token;
		} finally {
			$this->tokenStore->releaseLock();
		}
	}

	private function requestToken( string $secret, string $trigger, int $now ): ?string {
		$response = wp_remote_post(
			MelhorIntegradorBaseUrl::get() . self::ROUTE,
			array(
				'headers'     => array(
					'X-ME-Secret'         => $secret,
					'Accept'              => 'application/json',
					'X-ME-Plugin-Version' => defined( 'MELHORENVIO_VERSION' ) ? MELHORENVIO_VERSION : '',
					'X-ME-Store-Url'      => (string) get_option( 'home' ),
				),
				'body'        => '',
				'timeout'     => self::TIMEOUTS[ $trigger ],
				'redirection' => 0,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->tokenStore->blockUntil( $now + self::MIN_RETRY_DELAY );
			$this->log( 'error', sprintf( 'Falha na renovação do token de cotação: %s.', $response->get_error_message() ), $trigger );
			return null;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : array();

		if ( $status === 200 ) {
			return $this->handleIssued( $body, $secret, $trigger, $now );
		}

		$error   = is_array( $body['error'] ?? null ) ? $body['error'] : array();
		$details = array(
			'http_status' => $status,
			'request_id'  => is_scalar( $error['request_id'] ?? null ) ? (string) $error['request_id'] : '',
			'mi_message'  => is_scalar( $error['message'] ?? null ) ? (string) $error['message'] : '',
		);

		if ( $status === 401 ) {
			$this->tokenStore->markSecretRejected( $secret );
			$this->log( 'error', 'Melhor Integrador recusou o secret da loja ao renovar o token de cotação.', $trigger, $details );
			return null;
		}

		if ( $status === 409 ) {
			$nextRun      = wp_next_scheduled( QuotationTokenRenewalScheduler::HOOK );
			$untilNextRun = is_int( $nextRun ) && $nextRun > $now ? $nextRun : $now + DAY_IN_SECONDS;
			$notLinked    = strpos( $details['mi_message'], self::NOT_LINKED_CODE ) === 0;

			if ( $notLinked ) {
				$this->tokenStore->markNotLinked();
			}

			$this->tokenStore->blockUntil( $notLinked || $trigger === self::TRIGGER_CRON ? $untilNextRun : $now + HOUR_IN_SECONDS );
			$this->log( 'error', $notLinked ? 'Loja sem conta Melhor Envio vinculada ao renovar o token de cotação.' : 'Melhor Integrador recusou a renovação do token de cotação (409).', $trigger, $details );
			return null;
		}

		if ( $status === 429 && QuotationTokenStore::readFresh( QuotationTokenStore::TOKEN_OPTION ) !== $this->tokenStore->getToken() ) {
			$this->log( 'debug', 'Renovação do token de cotação limitada logo depois de outra renovação.', $trigger, $details );
			return null;
		}

		$this->tokenStore->blockUntil( $now + $this->retryDelay( $response, $now ) );
		$this->log( 'error', 'Renovação do token de cotação indisponível.', $trigger, $details );

		return null;
	}

	private function handleIssued( array $body, string $secret, string $trigger, int $now ): ?string {
		$data      = is_array( $body['data'] ?? null ) ? $body['data'] : array();
		$token     = $data['quotation_token'] ?? null;
		$expiresAt = $data['expires_at'] ?? null;
		$details   = array( 'http_status' => 200 );

		if ( ! is_string( $token ) || ! preg_match( self::TOKEN_PATTERN, $token ) ) {
			$this->tokenStore->blockUntil( $now + self::MIN_RETRY_DELAY );
			$this->log( 'error', 'Renovação do token de cotação respondeu sem token válido.', $trigger, $details );
			return null;
		}

		if ( ! hash_equals( $secret, (string) QuotationTokenStore::readFresh( SecretService::OPTION_NAME ) ) ) {
			$this->log( 'debug', 'Token de cotação descartado: o secret mudou durante a renovação.', $trigger, $details );
			return null;
		}

		$invalidateRates = $trigger === self::TRIGGER_QUOTATION || $this->tokenStore->errorState() !== null || $this->tokenStore->blockedUntil() !== null;

		$this->tokenStore->save( $token, is_string( $expiresAt ) ? $expiresAt : null, $invalidateRates );
		$this->tokenStore->clearErrorState();
		$this->log( 'info', 'Token de cotação renovado.', $trigger, $details );

		return $token;
	}

	private function retryDelay( array $response, int $now ): int {
		$retryAfter = wp_remote_retrieve_header( $response, 'retry-after' );
		$retryAfter = trim( (string) ( is_array( $retryAfter ) ? reset( $retryAfter ) : $retryAfter ) );
		$seconds    = 0;

		if ( preg_match( '/^\d+$/', $retryAfter ) ) {
			$seconds = (int) $retryAfter;
		} elseif ( $retryAfter !== '' ) {
			$date    = DateTimeImmutable::createFromFormat( self::HTTP_DATE_FORMAT, $retryAfter, new DateTimeZone( 'UTC' ) );
			$seconds = $date !== false ? $date->getTimestamp() - $now : 0;
		}

		return min( max( $seconds, self::MIN_RETRY_DELAY ), DAY_IN_SECONDS );
	}

	private function log( string $level, string $message, string $trigger, array $details = array() ): void {
		$expiresAt = $this->tokenStore->expiresAt();
		$fields    = array(
			'trigger'     => $trigger,
			'http_status' => $details['http_status'] ?? null,
			'request_id'  => $details['request_id'] ?? null,
			'expires_at'  => $expiresAt !== null ? gmdate( 'Y-m-d\\TH:i:s\\Z', $expiresAt ) : null,
			'mi_message'  => $details['mi_message'] ?? null,
		);

		foreach ( $fields as $name => $value ) {
			if ( $value !== null && $value !== '' ) {
				$message .= sprintf( ' %s=%s', $name, $value );
			}
		}

		wc_get_logger()->log( $level, $message, self::LOG_CONTEXT );
	}
}
