<?php
/**
 * E-mail ao comprador sobre um evento de envio do Melhor Envio (texto puro).
 *
 * Para personalizar, copie este arquivo para yourtheme/woocommerce/emails/plain/melhor-envio-shipment.php.
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $intro
 * @var string   $additional_content
 * @var string   $event
 * @var string   $shipment_status
 * @var string   $tracking_code
 * @var string   $tracking_url
 * @var string   $carrier
 * @var bool     $sent_to_admin
 * @var bool     $plain_text
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

echo "=====================================================================\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=====================================================================\n\n";

echo esc_html( wp_strip_all_tags( wptexturize( $intro ) ) ) . "\n\n";

if ( $tracking_code ) {
	/* translators: %s: código de rastreio */
	echo esc_html( sprintf( __( 'Código de rastreio: %s', 'melhor-envio-cotacao' ), $tracking_code ) ) . "\n";

	if ( $carrier ) {
		/* translators: %s: nome da transportadora */
		echo esc_html( sprintf( __( 'Transportadora: %s', 'melhor-envio-cotacao' ), $carrier ) ) . "\n";
	}

	/* translators: %s: situação do envio (ex.: Postado) */
	echo esc_html( sprintf( __( 'Situação: %s', 'melhor-envio-cotacao' ), $shipment_status ) ) . "\n";

	if ( $tracking_url ) {
		/* translators: %s: link de rastreio */
		echo esc_html( sprintf( __( 'Rastrear pedido: %s', 'melhor-envio-cotacao' ), esc_url_raw( $tracking_url ) ) ) . "\n";
	}

	echo "\n----------------------------------------\n\n";
}

/** This filter is documented in templates/emails/melhor-envio-shipment.php */
if ( apply_filters( 'melhor_envio_shipment_email_show_order_details', true, $order, $event ) ) {
	do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );

	echo "\n----------------------------------------\n\n";
}

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
