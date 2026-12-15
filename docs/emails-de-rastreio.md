# E-mails de rastreio ao comprador

No modo Melhor Integrador, o plugin avisa o comprador sobre os eventos de envio do pedido por **e-mail nativo do WooCommerce**.

## Fluxo

```
Webhook Melhor Envio → backend (tray-native)
  → POST /wp-json/wc/v3/orders/{id}                         (metas _melhor_envio_* + status)
  → POST /wp-json/wc/v3/orders/{id}/actions/send_email      {"template_id": "melhor_envio_shipment_posted"}
WooCommerce (>= 9.8, OrderActionsRestController)
  → filtro woocommerce_rest_order_actions_email_valid_template_classes  (plugin libera o template se o pedido tem código de rastreio,
                                                                          o e-mail está ligado e o evento ainda não foi enviado com esse código;
                                                                          senão a rota responde 400)
  → action woocommerce_rest_order_actions_email_send                    (plugin processa o evento)
Plugin (ShipmentEventService)
  → dedup por evento + código de rastreio (_melhor_envio_notified_events)
  → e-mail ao comprador (só se habilitado)
WooCommerce adiciona a nota "Email template ... sent to ..." no pedido.
```

- WC < 9.8 não tem a rota (404): o backend apenas registra a nota privada, sem e-mail.
- A rota exige e-mail de cobrança no pedido (400 sem ele).
- A rota não respeita o liga/desliga do e-mail; o plugin respeita no filtro: e-mail desligado (padrão de "entregue" e "problema") ou evento já enviado com o mesmo código não é template válido, a rota responde 400 e o WC não grava a nota "Email template ... sent". O backend trata esse 400 como aviso, sem retry. Ligar o e-mail depois vale para os próximos eventos.
- Cada evento é enviado **uma vez por código de rastreio**: retries e re-syncs não reenviam, e uma etiqueta nova (reenvio do pedido) com outro código avisa de novo.
- Se o destinatário ficar vazio depois da validação da rota (ex.: filtro `woocommerce_email_recipient_{id}`), o e-mail não sai e o motivo fica no log `melhor-envio` do WooCommerce.
- O link do e-mail (`{tracking_url}`) só usa `_melhor_envio_tracking_url` se for link http(s) do Melhor Rastreio; qualquer outro valor (ex.: a URL de impressão da etiqueta gravada por versões antigas do backend) é trocado pelo link montado a partir do código.
- A marca `_melhor_envio_notified_events` é gravada sem salvar o pedido (`OrderMetaPersister`), para não disparar `order.updated` nos webhooks com HPOS.
- A deduplicação lê e grava a marca sem lock: duas chamadas simultâneas do mesmo evento podem enviar dois e-mails. O backend envia cada evento uma vez por etiqueta, então isso só acontece em reentrega concorrente.

## Eventos e templates

| Evento (`$event`) | `template_id` / id do `WC_Email`      | Padrão       | Título em WooCommerce > Configurações > E-mails |
|-------------------|----------------------------------------|--------------|--------------------------------------------------|
| `posted`          | `melhor_envio_shipment_posted`         | habilitado   | Melhor Envio: pedido enviado                     |
| `delivered`       | `melhor_envio_shipment_delivered`      | desabilitado | Melhor Envio: pedido entregue                    |
| `problem`         | `melhor_envio_shipment_problem`        | desabilitado | Melhor Envio: problema na entrega                |

"Entregue" vem desabilitado porque a entrega também conclui o pedido, e o WC já envia o e-mail "Pedido concluído". Habilite um dos dois.

Novos eventos (ex.: `in_transit`, `out_for_delivery`): criar a classe em `src/Emails/` estendendo `AbstractShipmentEmail` e registrá-la em `ShipmentEventRegistry` (classe + rótulo). O `template_id` passa a ser `melhor_envio_shipment_{evento}`.

## Personalização do e-mail

Assunto, título, conteúdo adicional, tipo (HTML/texto) e liga/desliga: **WooCommerce > Configurações > E-mails**.

Placeholders disponíveis em assunto, título e conteúdo adicional:

| Placeholder          | Valor                                                     |
|----------------------|-----------------------------------------------------------|
| `{tracking_code}`    | Código de rastreio (`_melhor_envio_tracking_code`)        |
| `{tracking_url}`     | Link do Melhor Rastreio (`_melhor_envio_tracking_url` ou montado pelo código)      |
| `{carrier}`          | Transportadora do frete do pedido (pode ser vazio)        |
| `{shipment_status}`  | Rótulo do evento: Postado, Entregue, Problema na entrega  |
| `{customer_name}`    | Primeiro nome de cobrança                                 |
| `{order_number}`     | Número do pedido                                          |
| `{order_date}`       | Data do pedido                                            |
| `{site_title}`       | Nome da loja (e demais placeholders padrão do WC)         |

Templates (sobrescrevíveis pelo tema):

- HTML: `templates/emails/melhor-envio-shipment.php` → `seutema/woocommerce/emails/melhor-envio-shipment.php`
- Texto: `templates/emails/plain/melhor-envio-shipment.php` → `seutema/woocommerce/emails/plain/melhor-envio-shipment.php`

Variáveis nos templates: `$order`, `$email_heading`, `$intro`, `$additional_content`, `$event`, `$shipment_status`, `$tracking_code`, `$tracking_url`, `$carrier`, `$sent_to_admin`, `$plain_text`, `$email`.

Para ocultar os detalhes do pedido (itens/totais) no e-mail:

```php
add_filter( 'melhor_envio_shipment_email_show_order_details', '__return_false' );
```

## Metas do pedido

| Meta                              | Dono               | Conteúdo                                                   |
|-----------------------------------|--------------------|------------------------------------------------------------|
| `_melhor_envio_tracking_code`     | backend (leitura)  | Código de rastreio                                         |
| `_melhor_envio_tracking_url`      | backend (leitura)  | Link de rastreio                                           |
| `_melhor_envio_posted_at`         | backend (leitura)  | Data de postagem                                           |
| `_melhor_envio_delivered_at`      | backend (leitura)  | Data de entrega                                            |
| `_melhor_envio_notified_events`   | plugin             | Envios já feitos (dedup), `evento:código`, ex.: `["posted:AA123456789BR"]` |

Hooks, metas de status e compatibilidade com plugins de WhatsApp/SMS e de rastreio, que saem da escrita das metas e não desta rota: [hooks.md](hooks.md).

O mesmo rastreio aparece para o comprador em Minha conta > Ver pedido e na página "Rastrear pedido": [rastreio-minha-conta.md](rastreio-minha-conta.md).

## Entregabilidade

Os e-mails saem pelo `wp_mail()` da loja. Sem SMTP configurado, muitos servidores entregam mal ou caem em spam: recomende ao lojista um plugin de SMTP (ex.: WP Mail SMTP, FluentSMTP) com o domínio da loja autenticado (SPF/DKIM).
