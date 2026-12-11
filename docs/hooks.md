# Eventos de envio — hooks e metas para WhatsApp/SMS

No modo Melhor Integrador, o plugin expõe os eventos de envio do pedido (postado, entregue, problema na entrega) por **hooks e metas padronizadas**, para plugins de WhatsApp/SMS e de rastreio. Os hooks são independentes do e-mail ao comprador ([E-mails de rastreio](emails-de-rastreio.md)): disparam mesmo com o e-mail desativado.

## De onde vem cada evento

| Evento | Origem | Requisitos |
|---|---|---|
| `posted` | Escrita do backend no pedido (`POST /wc/v3/orders/{id}`) que grava um `_melhor_envio_tracking_code` novo | Nenhum: funciona sem e-mail do comprador e em qualquer versão do WooCommerce |
| `delivered` | Escrita que cria ou altera `_melhor_envio_delivered_at` (dispara só `delivered`, mesmo que `posted` nunca tenha disparado) | Idem |
| `problem` | Escrita que cria ou altera `_melhor_envio_problem_at` | Idem |

O evento vem do que a escrita **mudou**, não do estado do pedido: regravar as mesmas metas (ex.: um ERP que devolve o `meta_data` inteiro) não dispara nada.

A rota `send_email` cuida só do e-mail; os hooks saem sempre da escrita das metas.

```
Escrita das metas (woocommerce_rest_insert_shop_order_object) → ShipmentEventService::notify( $order, $event )
  → ignora evento já notificado com o mesmo código (_melhor_envio_hooked_events)
  → grava _melhor_envio_hooked_events e _melhor_envio_shipment_status
  → compat _wc_shipment_tracking_items (se houver código de rastreio)
  → do_action( 'melhor_envio_shipment_event' ) / do_action( "melhor_envio_shipment_{$event}" )
```

- Cada evento dispara os hooks **uma vez por código de rastreio**. Regravar o mesmo código não dispara; um código novo (etiqueta nova, ou o código da transportadora depois do código do Melhor Envio) dispara `posted` de novo, com o código novo.
- Exceção lançada por um listener vai para o log `melhor-envio` do WooCommerce e não interrompe a escrita do backend nem o outro hook (`melhor_envio_shipment_event` e `melhor_envio_shipment_{$event}` são isolados um do outro).
- Os hooks rodam dentro da requisição REST do backend: listeners lentos atrasam essa escrita. Para chamadas externas demoradas, prefira enfileirar (Action Scheduler). O disparo do Joinotify é síncrono (o próprio Joinotify processa o fluxo na chamada).

## Hooks disparados

```php
/**
 * Qualquer evento de envio.
 *
 * @param WC_Order $order
 * @param string   $event posted | delivered | problem
 * @param array    $data  {
 *     @type string $tracking_code
 *     @type string $tracking_url
 *     @type string $carrier       Pode ser ''.
 *     @type string $event
 *     @type string $posted_at     Como gravado pelo backend (pode ser '').
 *     @type string $delivered_at  Como gravado pelo backend (pode ser '').
 * }
 */
do_action( 'melhor_envio_shipment_event', $order, $event, $data );

// Um evento específico: melhor_envio_shipment_posted, melhor_envio_shipment_delivered, melhor_envio_shipment_problem.
do_action( "melhor_envio_shipment_{$event}", $order, $data );
```

Os hooks disparam mesmo com o e-mail correspondente desabilitado — dá para usar só WhatsApp/SMS.

## Filtros

```php
/**
 * Exibe o rastreio do envio no pedido do comprador (Minha conta > Ver pedido e Rastrear pedido).
 *
 * @param bool     $show  Padrão: false com pedido on-hold/cancelled/refunded ou com WooCommerce
 *                        Shipment Tracking / Advanced Shipment Tracking ativo e o código atual em
 *                        _wc_shipment_tracking_items.
 * @param WC_Order $order
 * @param array    $data  array( 'shipments' => array[], 'is_pending' => bool )
 */
apply_filters( 'melhor_envio_order_tracking_display', $show, $order, $data );
```

Detalhes, variáveis e override do template: [rastreio-minha-conta.md](rastreio-minha-conta.md).

## Metas do pedido

Leia sempre com `$order->get_meta()` (compatível com HPOS).

| Meta                              | Dono               | Conteúdo                                                        |
|-----------------------------------|--------------------|-----------------------------------------------------------------|
| `_melhor_envio_tracking_code`     | backend (leitura)  | Código de rastreio                                              |
| `_melhor_envio_tracking_url`      | backend (leitura)  | Link de rastreio                                                |
| `_melhor_envio_posted_at`         | backend (leitura)  | Data de postagem                                                |
| `_melhor_envio_delivered_at`      | backend (leitura)  | Data de entrega                                                 |
| `_melhor_envio_problem_at`        | backend (leitura)  | Data do último problema na entrega                              |
| `_melhor_envio_notified_events`   | plugin             | `evento:código` que já passaram pelo e-mail (dedup do e-mail)   |
| `_melhor_envio_hooked_events`     | plugin             | `evento:código` que já dispararam os hooks (dedup dos hooks)    |
| `_melhor_envio_shipment_status`   | plugin             | Situação mais avançada do envio (`posted` < `problem` < `delivered`); um evento atrasado não volta a situação |
| `_wc_shipment_tracking_items`     | plugin (compat)    | Formato do WooCommerce Shipment Tracking (ver abaixo)           |

### Compatibilidade `_wc_shipment_tracking_items`

No primeiro evento com código de rastreio, o plugin adiciona um item no formato do WooCommerce Shipment Tracking, lido pelo Advanced Shipment Tracking (AST) e por plugins que leem esse formato:

```php
array(
	'tracking_provider'        => '',
	'custom_tracking_provider' => 'Melhor Envio',
	'custom_tracking_link'     => 'https://...',
	'tracking_number'          => 'AA123456789BR',
	'date_shipped'             => 1760954400, // timestamp
	'tracking_id'              => '32 caracteres hex',
)
```

Quando o código muda, o item "Melhor Envio" existente é atualizado em vez de ganhar um segundo item. Se o plugin WooCommerce Shipment Tracking estiver ativo (`wc_st_add_tracking_number()` existe), o item é criado por ele (código novo vira um item novo). Não duplica itens com o mesmo código.

## Exemplos

### WhatsApp/SMS genérico

```php
add_action( 'melhor_envio_shipment_posted', function ( WC_Order $order, array $data ) {
	$phone = $order->get_billing_phone();

	if ( ! $phone || ! $data['tracking_code'] ) {
		return;
	}

	$message = sprintf(
		'Olá, %s! Seu pedido #%s foi enviado. Rastreio: %s %s',
		$order->get_billing_first_name(),
		$order->get_order_number(),
		$data['tracking_code'],
		$data['tracking_url']
	);

	meu_plugin_enviar_whatsapp( $phone, $message ); // função do seu plugin de WhatsApp/SMS
}, 10, 2 );
```

### Joinotify

Com o Joinotify (>= 1.4.7; conferido na 2.8.0) ativo e o plugin no modo Integrador, o plugin registra os gatilhos **Melhor Envio: Postado / Entregue / Problema na entrega** no contexto WooCommerce do builder (`data_trigger` = `melhor_envio_shipment_posted`, `melhor_envio_shipment_delivered` ou `melhor_envio_shipment_problem`) e os dispara via `joinotify_dispatch_trigger()` com `order_id` no payload. Nesses fluxos ficam disponíveis os placeholders de pedido do próprio Joinotify (`{{ wc_billing_phone }}`, `{{ wc_billing_first_name }}`...) e:

- `{{ melhor_envio_tracking_code }}`
- `{{ melhor_envio_tracking_url }}`
- `{{ melhor_envio_carrier }}`
- `{{ melhor_envio_shipment_status }}`

## Opt-in / LGPD

O consentimento do comprador para receber mensagens por WhatsApp/SMS é responsabilidade do plugin de mensagens configurado pelo lojista.
