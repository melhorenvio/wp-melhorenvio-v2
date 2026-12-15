# CPF/CNPJ, número e bairro de qualquer plugin de checkout

O Melhor Integrador (MI) lê o comprador do pedido em `GET /wc/v3/orders/{id}`:

- **Documento:** meta `_billing_cpf ?: _billing_cnpj`.
- **Número e bairro:** `shipping.number` / `shipping.neighborhood`, depois as metas `_shipping_number` / `_shipping_neighborhood`, depois `_billing_number` / `_billing_neighborhood`.

Plugins de checkout que não usam essas chaves (Checkout Field Editor, Flexible Checkout Fields, Pagar.me no Blocks, campos adicionais do Checkout Blocks de terceiros...) faziam o pedido chegar ao MI sem documento. O plugin agora procura os valores onde quer que tenham sido gravados e completa as chaves acima **só na resposta REST** (`OrderBuyerFieldsController`, filtro `woocommerce_rest_prepare_shop_order_object`). Nada é gravado no pedido: gravar durante a leitura dispararia `order.updated` e o MI releria o pedido.

O modo legado usa a mesma busca no `BuyerService` quando `_billing_cpf` / `_billing_cnpj` estão vazios ou inválidos, e para número e bairro do endereço de entrega.

## Onde a busca procura

`BuyerFieldsResolverService`, nesta ordem:

1. **Chaves conhecidas:** `_billing_cpf`, `_billing_cnpj`, `_wc_billing/address/document` (Pagar.me no Blocks), `_rm_pagbank_customer_document` (CPF/CNPJ pedido no formulário de pagamento do PagBank Connect). Para número e bairro: `_{grupo}_number` / `_{grupo}_neighborhood`.
2. **Nosso campo do Checkout Blocks:** `_wc_billing/melhor-envio-cotacao/{billing-document|address-number|neighborhood}` e depois a versão `_wc_shipping/`.
3. **Nome da meta:** `billing_` / `_billing_` / `shipping_` / `_shipping_` ou `_wc_{billing|shipping|other}/<namespace>/` seguido exatamente de um termo:
   - documento: `cpf`, `cnpj`, `cpf_cnpj`, `cnpj_cpf`, `document`, `documento`;
   - número: `number`, `numero`, `address_number`, `house_number`;
   - bairro: `neighborhood`, `neighbourhood`, `bairro`, `district`.
4. **Label do campo de checkout**, só quando nada acima tem valor. Usa os campos adicionais do Checkout Blocks e os campos do checkout clássico (`WC()->checkout()->get_checkout_fields()`), sem diferenciar maiúsculas e acentos. O mapa de labels é montado uma vez por request.
   - Documento e bairro: o label contém `CPF`, `CNPJ`, `documento` / `document` ou `bairro` / `neighborhood` / `district`. Labels com `telefone`, `celular`, `pedido`, `rastreio`, `cartão`, `parcela` (e os equivalentes em inglês) são ignorados; para bairro, labels de documento também.
   - Número: o label só pode ter `Número` / `Nº` / `N` / `Nro` / `Núm` / `Nr` / `number` e palavras de endereço (`casa`, `residência`, `endereço`, `imóvel`, `logradouro`, `house`, `street`, `address`). "Número da casa" e "Nº" casam; "Número do WhatsApp", "Número para contato" e "Número do RG" não.

Documento: procura nos campos de cobrança, depois de entrega e depois em `_wc_other/` (contato/pedido). Número e bairro: só no mesmo grupo (`_shipping_*` só com candidatos de entrega, `_billing_*` só com os de cobrança).

## Regras

- O documento só vale com dígitos verificadores corretos (CPF com 11 dígitos, CNPJ com 14 caracteres, alfanumérico aceito). Candidato inválido é pulado.
- Um documento válido em `_billing_cpf` / `_billing_cnpj` nunca é alterado e sempre vence a descoberta, na ordem em que o MI lê (`_billing_cpf` e depois `_billing_cnpj`), mesmo com `_billing_persontype = 2`. Com CPF inválido e CNPJ válido, vai o CNPJ (o CPF inválido sai da resposta).
- Só quando essas duas chaves não têm documento válido: com `_billing_persontype = 2`, o CNPJ é procurado antes do CPF; sem ele, o CPF vem antes (como o MI faz).
- Número/bairro já preenchidos nunca são trocados.
- Quando o plugin preenche o documento, ele vai sem máscara e em maiúsculas, com `_billing_persontype` do documento encontrado (`1` CPF, `2` CNPJ) e a outra chave vazia. Valor original mantido não muda de formato.
- Sem candidato válido, a resposta fica como estava.

## Filtro `melhorenvio_buyer_field_candidates`

Para lojas cujo plugin de checkout grava numa chave que a busca não encontra:

```php
add_filter(
	'melhorenvio_buyer_field_candidates',
	static function ( array $candidates, string $field, WC_Order $order ): array {
		if ( 'document' === $field ) {
			$candidates[] = '_minha_loja_cpf';
		}

		return $candidates;
	},
	10,
	3
);
```

- `$candidates`: lista ordenada de metas do pedido (chaves conhecidas, nosso campo e descoberta por nome). A descoberta por label roda depois, só se nenhuma delas tiver valor.
- `$field`: `document`, `shipping_number`, `shipping_neighborhood`, `billing_number` ou `billing_neighborhood`.
- A ordem da lista é a prioridade: use `array_unshift()` para passar uma chave na frente.
- O filtro não sobrepõe um documento válido em `_billing_cpf` / `_billing_cnpj`: nesse caso ele nem é aplicado para `document`, e remover essas chaves da lista não muda nada. Ele só decide quando nenhuma das duas tem documento válido.
