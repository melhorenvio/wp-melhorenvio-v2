# Rastreio no pedido do comprador (Minha conta)

No modo Melhor Integrador, o plugin mostra o rastreio do envio na página do pedido do comprador:

- **Minha conta > Pedidos > Ver** (`myaccount/view-order.php`);
- **Rastrear pedido**, a página com o shortcode `[woocommerce_order_tracking]`, usada por quem comprou sem conta (número do pedido + e-mail de cobrança).

As duas páginas disparam `woocommerce_view_order` depois que o WooCommerce valida o acesso ao pedido. A seção "Rastreio do envio" sai na prioridade 5, antes da tabela "Detalhes do pedido" (`woocommerce_order_details_table`, prioridade 10). A página de pedido recebido (thank-you) não muda.

Tema ou page builder que sobrescreve `myaccount/view-order.php` ou `order/tracking.php` sem disparar `woocommerce_view_order` não mostra a seção.

## O que aparece

Só dados já salvos no pedido: nada de consulta à API, e o pedido não é alterado.

| Linha | Origem |
|---|---|
| Código de rastreio | `_melhor_envio_tracking_code` (só o código atual; um envio por pedido) |
| Transportadora | `me_company_name` da primeira linha de frete que tiver (vem da cotação no checkout, como no e-mail) |
| Situação | `_melhor_envio_shipment_status` (rótulos Postado / Entregue / Problema na entrega). Pedidos sem essa meta (anteriores à 3.1.0): `_melhor_envio_delivered_at` → Entregue, `_melhor_envio_problem_at` → Problema na entrega, senão Postado |
| Postado em | `_melhor_envio_posted_at` |
| Entregue em | `_melhor_envio_delivered_at`, com a situação Entregue |
| Problema registrado em | `_melhor_envio_problem_at`, com a situação Problema na entrega |
| Botão "Rastrear pedido" | `_melhor_envio_tracking_url` se for link http(s) do Melhor Rastreio, senão o link montado pelo código (mesma regra do e-mail). Abre em nova aba com `rel="noopener noreferrer"` |

Datas aparecem só como data, no formato e no fuso da loja. A meta pode vir em ISO 8601 com fuso ou em `Y-m-d H:i:s` (lida no fuso da loja). Linha sem valor, ou com data que não dá para interpretar, não aparece.

## Quando aparece

| Pedido | Resultado |
|---|---|
| Com código (ou com situação salva) | Seção com os dados acima |
| `processing`, sem código, com frete que não é retirada (`local_pickup`/`pickup_location`) e sem rastreio de outro provedor em `_wc_shipment_tracking_items` | Seção só com "Aguardando postagem" |
| Sem código em qualquer outro caso (outro status, sem frete, só retirada, rastreio de outro provedor) | Nada |
| `on-hold`, `cancelled` ou `refunded` | Nada (padrão) |
| WooCommerce Shipment Tracking ou Advanced Shipment Tracking ativo, com item do código atual em `_wc_shipment_tracking_items` | Nada (padrão): esses plugins já mostram o item "Melhor Envio" que o plugin grava ([hooks.md](hooks.md#compatibilidade-_wc_shipment_tracking_items)). Sem esse item (ex.: código gravado antes da 3.1.0), a seção aparece |
| Modo legado | Nada; a coluna "Rastreio" da lista de pedidos continua como antes |

## Filtro de exibição

```php
/**
 * @param bool     $show  Padrão: false com pedido on-hold/cancelled/refunded ou com plugin de rastreio
 *                        ativo que já tem o código atual em _wc_shipment_tracking_items.
 * @param WC_Order $order
 * @param array    $data  array( 'shipments' => array[], 'is_pending' => bool ), as variáveis do template.
 */
apply_filters( 'melhor_envio_order_tracking_display', $show, $order, $data );
```

O filtro só roda quando há algo a mostrar (envio ou "Aguardando postagem"). Exemplos:

```php
// Nunca mostrar.
add_filter( 'melhor_envio_order_tracking_display', '__return_false' );

// Mostrar mesmo com o Advanced Shipment Tracking ativo.
add_filter( 'melhor_envio_order_tracking_display', '__return_true' );
```

## Template

`templates/order/melhor-envio-tracking.php`, sobrescrevível em `seutema/woocommerce/order/melhor-envio-tracking.php`. Usa as classes do WooCommerce (`woocommerce-order-details`, `woocommerce-table`, `shop_table`, `button`), sem CSS nem JS próprios.

Variáveis:

| Variável | Conteúdo |
|---|---|
| `$order` | `WC_Order` |
| `$shipments` | Lista de envios (hoje no máximo um). Cada item: `tracking_code`, `tracking_url` (`''` sem código), `carrier` (pode ser `''`), `status` (`posted`, `delivered`, `problem`), `status_label`, `posted_at`, `delivered_at`, `problem_at` (datas já formatadas; `''` quando ausentes ou inválidas) |
| `$is_pending` | `true` quando o pedido aguarda postagem (`$shipments` vem vazio) |

`$shipments` é uma lista para aceitar vários volumes no futuro sem quebrar templates sobrescritos.

## Limitações

- Um código por pedido: o backend sobrescreve `_melhor_envio_tracking_code` a cada etiqueta. Códigos anteriores não aparecem.
- A situação não volta de "Problema na entrega" para "Postado": um reenvio com código novo depois de um problema aparece como "Problema na entrega".
- A transportadora vem da cotação; se a etiqueta foi comprada com outro serviço, pode divergir.
- Datas gravadas sem fuso são lidas no fuso da loja; se o backend gravou em outro fuso, o dia pode mudar.
