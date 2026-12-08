# E-mails de rastreio ao comprador

No modo Melhor Integrador, o plugin avisa o comprador sobre os eventos de envio do pedido por **e-mail nativo do WooCommerce**.

## Fluxo

```
Webhook Melhor Envio → backend (tray-native)
  → POST /wp-json/wc/v3/orders/{id}                         (metas _melhor_envio_* + status)
  → POST /wp-json/wc/v3/orders/{id}/actions/send_email      {"template_id": "melhor_envio_shipment_posted"}
WooCommerce (>= 9.8, OrderActionsRestController)
  → filtro woocommerce_rest_order_actions_email_valid_template_classes  (plugin libera nossos templates se o pedido tem código de rastreio)
  → action woocommerce_rest_order_actions_email_send                    (plugin processa o evento)
Plugin (ShipmentEventService)
  → dedup por _melhor_envio_notified_events
  → e-mail ao comprador (só se habilitado)
  → hooks para WhatsApp/SMS, se ainda não dispararam na escrita das metas (ver hooks.md)
WooCommerce adiciona a nota "Email template ... sent to ..." no pedido.
```

- WC < 9.8 não tem a rota (404): o backend apenas registra a nota privada, sem e-mail.
- A rota exige e-mail de cobrança no pedido (400 sem ele).
- A rota trata o envio como manual e não respeita o liga/desliga do e-mail; o plugin respeita: e-mail desabilitado não é enviado.
- Cada evento é processado **uma única vez** por pedido. Chamadas repetidas da rota (retries, re-sync) são ignoradas pelo plugin, mas o WC ainda registra a nota "Email template ... sent".
- O WC registra a nota "Email template ... sent" sempre que a rota responde 200, mesmo quando o plugin não envia: e-mail desativado (padrão de "entregue" e "problema") ou evento já processado. Se o destinatário ficar vazio depois da validação da rota (ex.: filtro `woocommerce_email_recipient_{id}`), o e-mail não sai e o motivo fica no log `melhor-envio` do WooCommerce.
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
| `{tracking_url}`     | Link de rastreio (`_melhor_envio_tracking_url`)           |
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
| `_melhor_envio_notified_events`   | plugin             | Array de eventos já processados (dedup), ex.: `["posted"]` |

Hooks, metas de status e compatibilidade com plugins de WhatsApp/SMS e de rastreio: [hooks.md](hooks.md).

## Entregabilidade

Os e-mails saem pelo `wp_mail()` da loja. Sem SMTP configurado, muitos servidores entregam mal ou caem em spam: recomende ao lojista um plugin de SMTP (ex.: WP Mail SMTP, FluentSMTP) com o domínio da loja autenticado (SPF/DKIM).
