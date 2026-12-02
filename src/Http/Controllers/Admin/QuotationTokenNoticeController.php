<?php

declare(strict_types=1);

namespace MelhorEnvio\Http\Controllers\Admin;

use MelhorEnvio\Services\Admin\PluginModeService;
use MelhorEnvio\Services\Auth\SecretService;
use MelhorEnvio\Services\Quotation\QuotationTokenStore;
use MelhorEnvio\Support\Capabilities;

/**
 * Aviso no admin quando o Melhor Integrador recusa renovar o token de cotação. Na página do
 * plugin ele não aparece: AdminMenuController remove os admin_notices dela.
 */
final class QuotationTokenNoticeController {

	private QuotationTokenStore $tokenStore;
	private SecretService $secrets;

	public function __construct( QuotationTokenStore $tokenStore, SecretService $secrets ) {
		$this->tokenStore = $tokenStore;
		$this->secrets    = $secrets;
	}

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'renderNotice' ) );
	}

	public function renderNotice(): void {
		if ( ! PluginModeService::isIntegradorMode() || ! Capabilities::canUseConnection() ) {
			return;
		}

		$message = $this->message();

		if ( $message === null ) {
			return;
		}

		?>
		<div class="notice notice-warning">
			<p>
				<?php echo esc_html( $message ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=melhor-integrador' ) ); ?>"><?php esc_html_e( 'Abrir o painel Melhor Envio', 'melhor-envio-cotacao' ); ?></a>
			</p>
		</div>
		<?php
	}

	private function message(): ?string {
		$secret = $this->secrets->getSecret();

		if ( $secret === null ) {
			return null;
		}

		switch ( $this->tokenStore->errorState() ) {
			case QuotationTokenStore::STATE_SECRET_REJECTED:
				return $this->tokenStore->isSecretRejected( $secret )
					? __( 'O Melhor Envio não conseguiu renovar a autorização de cotação de frete desta loja. Abra o painel Melhor Envio para reconectar; até lá o frete pode não aparecer no checkout.', 'melhor-envio-cotacao' )
					: null;

			case QuotationTokenStore::STATE_STORE_NOT_LINKED:
				return __( 'Esta loja não está vinculada a uma conta Melhor Envio. Abra o painel Melhor Envio e entre com a sua conta para voltar a cotar fretes.', 'melhor-envio-cotacao' );

			default:
				return null;
		}
	}
}
