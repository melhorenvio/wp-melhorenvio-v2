<?php
/**
 * E-mail ao comprador sobre um evento de envio do Melhor Envio (postado, entregue, problema...).
 *
 * Para personalizar, copie este arquivo para yourtheme/woocommerce/emails/melhor-envio-shipment.php.
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $intro
 * @var string   $additional_content
 * @var string   $event              posted, delivered, problem...
 * @var string   $shipment_status    Rótulo do evento (ex.: "Postado").
 * @var string   $tracking_code
 * @var string   $tracking_url
 * @var string   $carrier            Pode ser vazio.
 * @var bool     $sent_to_admin
 * @var bool     $plain_text
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

$melhor_envio_button_color = get_option( 'woocommerce_email_base_color', '#7f54b3' );

do_action( 'woocommerce_email_header', $email_heading, $email );

echo wp_kses_post( wpautop( wptexturize( $intro ) ) );

if ( $tracking_code ) : ?>
	<table cellspacing="0" cellpadding="0" border="0" width="100%" style="margin: 0 0 24px; border: 1px solid #e5e5e5;">
		<tr>
			<td align="center" style="padding: 20px;">
				<p style="margin: 0 0 4px;"><?php esc_html_e( 'Código de rastreio', 'melhor-envio-cotacao' ); ?></p>
				<p style="margin: 0 0 12px; font-size: 22px; font-weight: bold; letter-spacing: 1px;"><?php echo esc_html( $tracking_code ); ?></p>
				<?php if ( $carrier ) : ?>
					<p style="margin: 0 0 12px;">
						<?php
						/* translators: %s: nome da transportadora */
						echo esc_html( sprintf( __( 'Transportadora: %s', 'melhor-envio-cotacao' ), $carrier ) );
						?>
					</p>
				<?php endif; ?>
				<p style="margin: 0 0 12px;">
					<?php
					/* translators: %s: situação do envio (ex.: Postado) */
					echo esc_html( sprintf( __( 'Situação: %s', 'melhor-envio-cotacao' ), $shipment_status ) );
					?>
				</p>
				<?php if ( $tracking_url ) : ?>
					<a href="<?php echo esc_url( $tracking_url ); ?>" target="_blank" style="display: inline-block; padding: 12px 24px; border-radius: 4px; background-color: <?php echo esc_attr( $melhor_envio_button_color ); ?>; color: #ffffff; font-weight: bold; text-decoration: none;">
						<?php esc_html_e( 'Rastrear pedido', 'melhor-envio-cotacao' ); ?>
					</a>
				<?php endif; ?>
			</td>
		</tr>
	</table>
	<?php
endif;

/**
 * Exibe os detalhes do pedido (itens, totais) abaixo do rastreio. Retorne false para ocultar.
 *
 * @param bool     $show
 * @param WC_Order $order
 * @param string   $event
 */
if ( apply_filters( 'melhor_envio_shipment_email_show_order_details', true, $order, $event ) ) {
	do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );
}

if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
