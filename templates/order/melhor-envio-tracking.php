<?php
/**
 * Rastreio do envio do Melhor Envio no pedido do comprador (Minha conta > Ver pedido e Rastrear pedido).
 *
 * Para personalizar, copie este arquivo para yourtheme/woocommerce/order/melhor-envio-tracking.php.
 *
 * @var WC_Order $order
 * @var array[]  $shipments  Envios do pedido (hoje no máximo um, com o código atual). Cada envio tem:
 *                           tracking_code (pode ser ''), tracking_url (Melhor Rastreio; '' sem código),
 *                           carrier (pode ser ''), status (posted, delivered, problem), status_label,
 *                           posted_at, delivered_at, problem_at (data já formatada; '' quando ausente ou inválida).
 * @var bool     $is_pending Pedido aguardando postagem: $shipments vem vazio.
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="woocommerce-order-details melhor-envio-tracking">
	<h2 class="woocommerce-order-details__title"><?php esc_html_e( 'Rastreio do envio', 'melhor-envio-cotacao' ); ?></h2>

	<?php if ( $is_pending ) : ?>
		<p class="melhor-envio-tracking__pending"><?php esc_html_e( 'Aguardando postagem', 'melhor-envio-cotacao' ); ?></p>
	<?php endif; ?>

	<?php
	foreach ( $shipments as $melhor_envio_shipment ) :
		$melhor_envio_rows = array(
			array( __( 'Código de rastreio', 'melhor-envio-cotacao' ), $melhor_envio_shipment['tracking_code'] ),
			array( __( 'Transportadora', 'melhor-envio-cotacao' ), $melhor_envio_shipment['carrier'] ),
			array( __( 'Situação', 'melhor-envio-cotacao' ), $melhor_envio_shipment['status_label'] ),
			array( __( 'Postado em', 'melhor-envio-cotacao' ), $melhor_envio_shipment['posted_at'] ),
			array( __( 'Entregue em', 'melhor-envio-cotacao' ), 'delivered' === $melhor_envio_shipment['status'] ? $melhor_envio_shipment['delivered_at'] : '' ),
			array( __( 'Problema registrado em', 'melhor-envio-cotacao' ), 'problem' === $melhor_envio_shipment['status'] ? $melhor_envio_shipment['problem_at'] : '' ),
		);
		?>
		<table class="woocommerce-table shop_table melhor-envio-tracking__shipment">
			<tbody>
				<?php foreach ( $melhor_envio_rows as list( $melhor_envio_label, $melhor_envio_value ) ) : ?>
					<?php if ( '' !== $melhor_envio_value ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $melhor_envio_label ); ?></th>
							<td><?php echo esc_html( $melhor_envio_value ); ?></td>
						</tr>
					<?php endif; ?>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $melhor_envio_shipment['tracking_url'] ) : ?>
			<p>
				<a class="button" href="<?php echo esc_url( $melhor_envio_shipment['tracking_url'] ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Rastrear pedido', 'melhor-envio-cotacao' ); ?>
					<span class="screen-reader-text"><?php esc_html_e( '(abre em nova aba)', 'melhor-envio-cotacao' ); ?></span>
				</a>
			</p>
		<?php endif; ?>
	<?php endforeach; ?>
</section>
