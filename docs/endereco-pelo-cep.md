# Endereço preenchido pelo CEP no checkout

Quando o comprador informa o CEP no checkout (clássico ou Blocks), o plugin preenche logradouro, bairro, cidade e UF. Número e complemento nunca são preenchidos.

## Quando fica ativo

- `checkout.postcode_autofill` verdadeiro na option `melhor_envio_integrador_settings`. O padrão é `true`: lojas que nunca salvaram a tela do MI, que salvaram antes da chave existir ou que estão no modo legado ficam com o recurso ligado.
- Nenhum plugin de campos brasileiros ativo (Brazilian Market on WooCommerce ou Calculadora de Frete e Campos Checkout para o Brasil, da Link Nacional). A detecção fica em `BrazilianCheckoutFieldsPlugins` e é a mesma do `CheckoutFieldsController`.

Fora disso, o script não é carregado, o nonce não é gerado e a rota não é registrada (o WordPress responde 404 `rest_no_route`). Desligar o recurso não muda documento, número, bairro e telefone do checkout.

A chave chega pelo `POST /wp-json/wp-melhor-integrador/v1/settings` do MI. `"false"`, `"0"` e `0` valem como falso; valor irreconhecível é descartado e o padrão continua valendo.

## Fluxo

```
Checkout (me-checkout-postcode.js)
  → comprador altera o CEP (8 dígitos, diferente do último consultado naquele formulário, país BR),
    ou a página carrega com CEP e o endereço vazio
  → GET /wp-json/wp-melhor-integrador/v1/postcode/{cep}     headers X-ME-Postcode-Nonce + X-WP-Nonce
PostcodeLookupController
  → nonce me_postcode_lookup (403) → rate limit por REMOTE_ADDR (429) → CEP com 8 dígitos (400)
PostalCodeLocationClientService::getAddress()
  → transient me_postcode_{cep}
  → API de locations do ME → ViaCEP (só se o ME falhar ou não encontrar)
```

- O navegador nunca chama a API do ME nem o ViaCEP.
- Clássico: os campos `{billing|shipping}_address_1`, `_neighborhood`, `_city` e `_state` recebem o valor e um `change`. O formulário de entrega só é consultado com "Enviar para outro endereço" marcado.
- Blocks: o endereço é atualizado pelo store `wc/store/cart` (`setShippingAddress`/`setBillingAddress`), incluindo o campo adicional `melhor-envio-cotacao/neighborhood`. Com "Usar o mesmo endereço para cobrança", a cobrança recebe o mesmo trecho. Sem campos adicionais (WooCommerce < 8.9), o bairro é ignorado.
- Ao carregar o checkout, o CEP que já vem preenchido só é consultado quando tem 8 dígitos, o país é BR e logradouro, bairro e cidade daquele formulário estão vazios (ex.: visitante que calculou o frete no carrinho ou no produto). A UF não entra nessa checagem, porque o WooCommerce costuma pré-preenchê-la pela localização padrão do cliente: se vier preenchida, é trocada pela UF do CEP. Basta logradouro, bairro ou cidade com valor (ex.: endereço salvo do comprador logado) para nada ser consultado; nesse caso a consulta só acontece quando o comprador altera o CEP.
  - É uma avaliação por formulário. No clássico, a entrega só é avaliada com "Enviar para outro endereço" marcado (na carga ou na primeira vez que o comprador marca). No Blocks, a entrega e a cobrança são avaliadas, exceto com "Usar o mesmo endereço para cobrança" (só a entrega, que já espelha na cobrança) ou carrinho sem entrega (só a cobrança).
  - No Blocks, a avaliação espera o `getCartData` do store `wc/store/cart` ser resolvido (`hasFinishedResolution( 'getCartData' )`), porque o primeiro estado do store pode vir do `localStorage` de uma sessão anterior. Ela acontece no primeiro estado resolvido em que o endereço já tem CEP (via `wp.data.subscribe`), e a inscrição é desfeita depois. O recálculo de frete e o `update_checkout` não disparam nova avaliação.
  - Quando a resposta da consulta da carga chega, logradouro, bairro e cidade são conferidos de novo (no DOM no clássico, no store no Blocks). Se algum deles ganhou um valor que não veio do script (digitado pelo comprador ou o endereço salvo trazido pelo servidor), a resposta é descartada sem preencher nada, e o mesmo CEP não é consultado de novo.
  - Se o comprador digitar outro CEP antes da resposta, vale o digitado.
- Valor vazio da fonte (CEP geral de cidade) só limpa o campo que o próprio script preencheu e que o comprador não editou. Valor preenchido da fonte substitui o do campo, inclusive a UF pré-preenchida na carga.
- UF fora da lista de estados do WooCommerce não é preenchida.
- Resposta de um CEP antigo é descartada. Qualquer falha (400, 403, 404, 429, 503, timeout de 8s) deixa os campos como estão, sem mensagem de erro.

## Rota

`GET /wp-json/wp-melhor-integrador/v1/postcode/{cep}`

| Status | Quando | Corpo |
|---|---|---|
| 200 | Endereço encontrado | `{postcode, street, neighborhood, city, state, source}` (`source`: `melhorenvio` ou `viacep`). CEP geral vem com `street` e `neighborhood` vazios |
| 400 | CEP sem 8 dígitos depois de normalizado | `code: melhor_envio_postcode_invalid` |
| 403 | `X-WP-Nonce` inválido (ex.: página em cache), barrado pelo próprio WordPress | `code: rest_cookie_invalid_nonce` |
| 403 | Nonce `me_postcode_lookup` ausente ou inválido | `code: rest_forbidden` |
| 404 | As duas fontes não conhecem o CEP | `code: melhor_envio_postcode_not_found` |
| 429 | Limite de consultas do IP na janela | `code: melhor_envio_postcode_rate_limited` |
| 503 | Nenhuma fonte respondeu de forma utilizável | `code: melhor_envio_postcode_unavailable` |

- Todas as respostas da rota, inclusive as de erro, saem com `Cache-Control: no-store` (o WordPress só manda no-cache para usuário logado), para um cache de página não servir a todos o 403 ou o 429 de um visitante.
- "Não encontrado" exige as duas fontes dizendo isso. Se uma não encontra e a outra falha, a resposta é 503 e nada vai para o cache.
- O front recebe a URL do `rest_url()` sem o CEP e coloca os 8 dígitos no fim da rota, antes de uma query string acrescentada por plugins (ex.: `.../postcode/?lang=pt` do WPML). Com permalink simples, o CEP vai no fim do parâmetro `?rest_route=`.
- O `X-WP-Nonce` mantém o comprador logado na requisição REST; sem ele o WordPress zera o usuário e o nonce `me_postcode_lookup`, gerado para o usuário logado, não confere.
- O rate limit usa só `REMOTE_ADDR` (não confia em `X-Forwarded-For`) e guarda o IP como hash no nome do transient. Em IPv6 a contagem é pelo prefixo /64; IPv4, inclusive mapeado em IPv6, conta pelo endereço. Atrás de CDN ou proxy com `REMOTE_ADDR` compartilhado o limite pode estourar: ajuste pelo filtro.
- Falhas das fontes vão para o log `melhor-envio-cotacao` do WooCommerce, sem IP.
- WooCommerce 4.0 a 5.2: o filtro `nonce_user_logged_out` do WooCommerce valia para qualquer ação, então o nonce de um visitante com sessão é gerado com o id do cliente e não confere na requisição REST. Nessas versões o visitante com sessão recebe sempre 403 e o checkout segue manual. A partir do 5.3 o filtro só afeta ações `woocommerce*`.

## Filtros

| Filtro | Padrão | Efeito |
|---|---|---|
| `melhor_envio_postcode_cache_ttl` | `30 * DAY_IN_SECONDS` | TTL do endereço encontrado. `0` desliga o cache |
| `melhor_envio_postcode_not_found_cache_ttl` | `DAY_IN_SECONDS` | TTL do "não encontrado". `0` desliga o cache |
| `melhor_envio_postcode_lookup_timeout` | `3` | Timeout, em segundos, de cada fonte |
| `melhor_envio_postcode_rate_limit` | `30` | Consultas por IP na janela. `0` desliga o limite |
| `melhor_envio_postcode_rate_limit_window` | `10 * MINUTE_IN_SECONDS` | Duração da janela, em segundos |

```php
// Ex.: loja atrás de um proxy que não repassa o IP do comprador.
add_filter( 'melhor_envio_postcode_rate_limit', fn() => 300 );
```
