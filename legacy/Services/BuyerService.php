<?php

namespace MelhorEnvio\Services;

use MelhorEnvio\Helpers\FormaterHelper;
use MelhorEnvio\Services\Order\BuyerFieldsResolverService;
use MelhorEnvio\Services\Order\CheckoutFieldLabelMapService;
use MelhorEnvio\Support\BrazilianDocument;

class BuyerService {

	const PERSONAL = 1;

	const COMPANY = 2;

	/**
	 * Compartilhado entre as instâncias para o mapa de campos do checkout ser montado uma vez por request.
	 *
	 * @var BuyerFieldsResolverService|null
	 */
	private static $sharedBuyerFieldsResolver;

	/**
	 * @var BuyerFieldsResolverService
	 */
	private $buyerFieldsResolver;

	public function __construct( ?BuyerFieldsResolverService $buyerFieldsResolver = null ) {
		$this->buyerFieldsResolver = $buyerFieldsResolver ?? self::sharedBuyerFieldsResolver();
	}

	private static function sharedBuyerFieldsResolver(): BuyerFieldsResolverService {
		if ( null === self::$sharedBuyerFieldsResolver ) {
			self::$sharedBuyerFieldsResolver = new BuyerFieldsResolverService( new CheckoutFieldLabelMapService() );
		}

		return self::$sharedBuyerFieldsResolver;
	}

	/**
	 * Get data of buyer by order id
	 *
	 * @param int $orderId
	 * @return object $data
	 */
	public function getDataBuyerByOrderId( $orderId ) {

		$order = new \WC_Order( $orderId );

		$cpf = FormaterHelper::formatDocument(
			$order->get_meta('_billing_cpf')
		);

		$cnpj = FormaterHelper::formatDocument(
			$order->get_meta('_billing_cnpj')
		);

		$phone = get_post_meta( $orderId, '_billing_cellphone', true );

		if ( empty( $phone ) ) {
			$phone = $order->get_billing_phone();
		}

		$shippingAddressFields = $this->resolveShippingAddressFields( $order );

		$dataBilling  = $this->getBillingAddress( $order, $shippingAddressFields );
		$dataShipping = $this->getShippingAddress( $order, $shippingAddressFields );

		$typePerson = $order->get_meta('_billing_persontype');

		$document = $this->hasValidDocument( $cpf, $cnpj )
			? null
			: $this->buyerFieldsResolver->resolveDocument( $order );

		if ( null !== $document ) {
			$isCompany  = BrazilianDocument::TYPE_CNPJ === $document['type'];
			$cpf        = $isCompany ? '' : $document['value'];
			$cnpj       = $isCompany ? $document['value'] : '';
			$typePerson = $isCompany ? self::COMPANY : self::PERSONAL;
		}

		if ( empty( $typePerson ) ) {
			$typePerson = self::PERSONAL;
		}

		$nameBuyer = ( ! empty( $order->get_shipping_first_name() ) )
			? sprintf( '%s %s', $order->get_shipping_first_name(), $order->get_shipping_last_name() )
			: sprintf( '%s %s', $order->get_billing_first_name(), $order->get_billing_last_name() );

		$companyName = $order->get_billing_company();

		// Loja sem campo de empresa: o CNPJ achado pela busca não pode deixar o destinatário sem nome.
		$useCompanyName = $typePerson == self::COMPANY && ( null === $document || ! empty( $companyName ) );

		$district = $dataShipping->district;

		$body = (object) array(
			'name'           => $useCompanyName ? $companyName : $nameBuyer,
			'phone'          => FormaterHelper::formatPhone( $phone ),
			'phoneMasked'    => $phone,
			'email'          => $order->get_billing_email(),
			'state_register' => null,
			'address'        => $dataShipping->address,
			'complement'     => $dataShipping->complement,
			'number'         => $dataShipping->number,
			'district'       => ( ! empty( $district ) ) ? $district : 'N/I',
			'city'           => $dataShipping->city,
			'state_abbr'     => $dataShipping->state_abbr,
			'country_id'     => 'BR',
			'postal_code'    => $dataShipping->postal_code
		);

		if ( $typePerson == self::PERSONAL ) {
			$body->document = $cpf;
		}

		if ( ! empty( $cnpj ) && $typePerson == self::COMPANY ) {
			$body->company_document = $cnpj;
			unset( $body->document );
		}

		if (empty($body->document) && !empty($cnpj)) {
			$body->company_document = $cnpj;
			unset($body->company);
		}

		return $body;
	}

	private function hasValidDocument( $cpf, $cnpj ) {
		return BrazilianDocument::isValidCpf( BrazilianDocument::normalize( is_scalar( $cpf ) ? (string) $cpf : '' ) )
			|| BrazilianDocument::isValidCnpj( BrazilianDocument::normalize( is_scalar( $cnpj ) ? (string) $cnpj : '' ) );
	}

	/**
	 * Get address billing
	 *
	 * @param post  $order
	 * @param array $shippingAddressFields Número e bairro de entrega já resolvidos (resolveShippingAddressFields()).
	 * @return object $data
	 */
	public function getBillingAddress( $order, $shippingAddressFields = null ) {

		$shippingAddressFields = $shippingAddressFields ?? $this->resolveShippingAddressFields( $order );

		$district = $shippingAddressFields['district'];

		return (object) array(
			'address'     => $order->get_billing_address_1(),
			'complement'  => $order->get_billing_address_2(),
			'number'      => $shippingAddressFields['number'],
			'district'    => ( ! empty( $district ) ) ? $district : 'N/I',
			'city'        => $order->get_billing_city(),
			'state_abbr'  => $order->get_billing_state(),
			'country_id'  => 'BR',
			'postal_code' => str_replace( '-', '', $order->get_billing_postcode() ),
		);
	}

	/**
	 * Get address shipping
	 *
	 * @param post  $order
	 * @param array $shippingAddressFields Número e bairro de entrega já resolvidos (resolveShippingAddressFields()).
	 * @return object $data
	 */
	public function getShippingAddress( $order, $shippingAddressFields = null ) {

		$shippingAddressFields = $shippingAddressFields ?? $this->resolveShippingAddressFields( $order );

		return (object) array(
			'address'     => $order->get_shipping_address_1(),
			'complement'  => $order->get_shipping_address_2(),
			'number'      => $shippingAddressFields['number'],
			'district'    => $shippingAddressFields['district'],
			'city'        => $order->get_shipping_city(),
			'state_abbr'  => $order->get_shipping_state(),
			'country_id'  => 'BR',
			'postal_code' => str_replace( '-', '', $order->get_shipping_postcode() ),
		);
	}

	/**
	 * @return array{number: string, district: string}
	 */
	private function resolveShippingAddressFields( $order ) {
		return array(
			'number'   => (string) $this->buyerFieldsResolver->resolveAddressField(
				$order,
				CheckoutFieldLabelMapService::GROUP_SHIPPING,
				BuyerFieldsResolverService::FIELD_NUMBER
			),
			'district' => (string) $this->buyerFieldsResolver->resolveAddressField(
				$order,
				CheckoutFieldLabelMapService::GROUP_SHIPPING,
				BuyerFieldsResolverService::FIELD_NEIGHBORHOOD
			),
		);
	}
}
