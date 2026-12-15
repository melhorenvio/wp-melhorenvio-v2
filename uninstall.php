<?php
/**
 * Roda quando o plugin é excluído pelo painel do WordPress (não na desativação).
 *
 * Faz a mesma limpeza local do DELETE /disconnect (secret, quotation token e o estado e o
 * cron da sua renovação, método de frete, webhooks e a chave REST do MI) para o MI parar de
 * receber pedidos da loja e perder o acesso a ela. A chave só é revogada quando o
 * truncated_key dela foi guardado ao receber o secret. Roda em qualquer
 * modo, porque uma loja que voltou para o legado pode ter os webhooks do MI ativos.
 * Só limpa o site atual: em multisite, os outros sites da rede não são tocados.
 *
 * Nada aqui pode impedir a exclusão do plugin: qualquer falha é engolida.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$melhorEnvioAutoload = __DIR__ . '/vendor/autoload.php';

if ( ! file_exists( $melhorEnvioAutoload ) ) {
	return;
}

require_once $melhorEnvioAutoload;

try {
	$melhorEnvioSecrets    = new \MelhorEnvio\Services\Auth\SecretService();
	$melhorEnvioTokenStore = new \MelhorEnvio\Services\Quotation\QuotationTokenStore();

	( new \MelhorEnvio\Services\Auth\DisconnectService(
		$melhorEnvioSecrets,
		new \MelhorEnvio\Services\Shipping\ShippingZoneService(),
		new \MelhorEnvio\Services\Webhook\MelhorIntegradorWebhookService(),
		$melhorEnvioTokenStore,
		new \MelhorEnvio\Services\Quotation\QuotationTokenRenewalScheduler(
			$melhorEnvioTokenStore,
			new \MelhorEnvio\Services\Quotation\QuotationTokenRenewalService( $melhorEnvioSecrets, $melhorEnvioTokenStore ),
			$melhorEnvioSecrets
		),
		new \MelhorEnvio\Services\Auth\ApiKeyService()
	) )->disconnect();
} catch ( \Throwable $e ) {
	// A exclusão do plugin segue mesmo se a limpeza falhar.
}
