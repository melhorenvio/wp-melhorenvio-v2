<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Unit\Services\Shipment;

use Brain\Monkey\Functions;
use MelhorEnvio\Emails\ShipmentDeliveredEmail;
use MelhorEnvio\Emails\ShipmentPostedEmail;
use MelhorEnvio\Emails\ShipmentProblemEmail;
use MelhorEnvio\Services\Shipment\ShipmentEventRegistry;
use MelhorEnvio\Tests\TestCase;

final class ShipmentEventRegistryTest extends TestCase {

	private ShipmentEventRegistry $registry;

	protected function setUp(): void {
		parent::setUp();
		Functions\stubTranslationFunctions();
		$this->registry = new ShipmentEventRegistry();
	}

	public function test_events_and_template_ids(): void {
		self::assertSame( array( 'posted', 'delivered', 'problem' ), $this->registry->events() );
		self::assertSame(
			array( 'melhor_envio_shipment_posted', 'melhor_envio_shipment_delivered', 'melhor_envio_shipment_problem' ),
			$this->registry->templateIds()
		);
	}

	public function test_email_classes_are_keyed_without_backslashes(): void {
		$classes = $this->registry->emailClasses();

		self::assertSame(
			array(
				'MelhorEnvio_ShipmentPostedEmail'    => ShipmentPostedEmail::class,
				'MelhorEnvio_ShipmentDeliveredEmail' => ShipmentDeliveredEmail::class,
				'MelhorEnvio_ShipmentProblemEmail'   => ShipmentProblemEmail::class,
			),
			$classes
		);

		foreach ( array_keys( $classes ) as $key ) {
			self::assertStringNotContainsString( '\\', $key );
			// O WC usa strtolower( chave ) como `section` da URL da tela do e-mail.
			self::assertMatchesRegularExpression( '/^[a-z_]+$/', strtolower( $key ) );
		}
	}

	/**
	 * @dataProvider templateIdRoundTrip
	 */
	public function test_template_id_round_trip( string $event ): void {
		self::assertTrue( $this->registry->has( $event ) );
		self::assertSame( $event, $this->registry->eventFromTemplateId( $this->registry->templateId( $event ) ) );
	}

	public function templateIdRoundTrip(): array {
		return array(
			'posted'    => array( 'posted' ),
			'delivered' => array( 'delivered' ),
			'problem'   => array( 'problem' ),
		);
	}

	/**
	 * @dataProvider invalidTemplateIds
	 *
	 * @param mixed $templateId
	 */
	public function test_invalid_template_ids_map_to_null( $templateId ): void {
		self::assertNull( $this->registry->eventFromTemplateId( $templateId ) );
	}

	public function invalidTemplateIds(): array {
		return array(
			'maiúsculas'           => array( 'MELHOR_ENVIO_SHIPMENT_POSTED' ),
			'espaço no fim'        => array( 'melhor_envio_shipment_posted ' ),
			'prefixo no meio'      => array( 'x_melhor_envio_shipment_posted' ),
			'evento sufixado'      => array( 'melhor_envio_shipment_posted_extra' ),
			'inteiro'              => array( 1 ),
			'array'                => array( array( 'melhor_envio_shipment_posted' ) ),
			'string vazia'         => array( '' ),
		);
	}

	public function test_has_rejects_unknown_and_empty_event(): void {
		self::assertFalse( $this->registry->has( '' ) );
		self::assertFalse( $this->registry->has( 'in_transit' ) );
	}

	public function test_status_labels(): void {
		self::assertSame( 'Postado', $this->registry->statusLabel( 'posted' ) );
		self::assertSame( 'Entregue', $this->registry->statusLabel( 'delivered' ) );
		self::assertSame( 'Problema na entrega', $this->registry->statusLabel( 'problem' ) );
		self::assertSame( '', $this->registry->statusLabel( 'in_transit' ) );
	}
}
