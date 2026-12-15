# wp-melhorenvio-v2

Plugin WordPress/WooCommerce do Melhor Envio. Tem dois modos, guardados na option `melhor_envio_ui_mode` (`PluginModeService`):

- **Legado** (`legacy/`): cotação, compra e etiquetas feitas pelo próprio plugin. Só recebe correção.
- **Melhor Integrador** (`src/`): o plugin cota e expõe rotas REST; pedidos, etiquetas e configurações ficam no Melhor Integrador (repositório `tray-native`, tela em `melhor-integrador-app`). Código novo vai aqui.

O plugin conversa com o Melhor Integrador por rotas REST próprias (`wp-json/wp-melhor-integrador/v1/*`), autenticadas pelo segredo da loja, e pela API REST e pelos webhooks do WooCommerce.

## Compatibilidade

- **PHP 7.4 é o mínimo** (`Requires PHP: 7.4`). Typed properties e `fn` são padrão do repositório. Não use sintaxe de 8.0+: `match`, argumentos nomeados, union types, nullsafe (`?->`), promoção de propriedade no construtor. Funções novas do PHP 8 (`str_contains` e afins) só existem pelo polyfill do WordPress 5.9+.
- Todo arquivo de `src/` começa com `declare(strict_types=1);`. Indentação com tab, estilo WordPress.
- Text domain: `melhor-envio-cotacao`.
- Pedido sempre pelo CRUD do WooCommerce (`$order->update_meta_data()` + `save()`), nunca por `post_meta` direto: as lojas usam HPOS ou CPT.

## Testes

- PHPUnit 9 com Brain Monkey e Mockery. Só existe a suíte `Unit` (`tests/Unit`). O CI roda em PHP 7.4, 8.1 e 8.3; cobertura e SonarCloud só no 8.3.
- O PHP do host normalmente não tem `dom`/`mbstring`: rode em container. `make test` (com `ARGS="--filter Foo"`) roda dentro do WordPress local; fora dele:
  `docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app php:7.4-cli php vendor/bin/phpunit --colors=never`
- O PHPUnit 9 aceita **um** caminho na linha de comando; os outros são ignorados sem aviso. A suíte inteira leva poucos segundos: prefira rodá-la.
- Rode em 7.4 **e** 8.3. No 7.4, uma expectativa do Mockery que falha pode aparecer como `syntax error, unexpected 'SERIALIZATION_FORMAT_USE_UNSER'` (doctrine/instantiator): leia a falha real no 8.3.
- Função criada por `Functions\when/expect` do Brain Monkey continua existindo nos testes seguintes. Para testar "função não existe", use `@runInSeparateProcess` + `@preserveGlobalState disabled`.
- Teste que troca `$GLOBALS['wpdb']` salva e restaura o original; senão o mock vaza para as classes seguintes.
- Classe `final` não é mockável pelo Mockery: use a classe real e mocke as dependências dela (ex.: `WC_Order`).
- Warning de variável indefinida não falha a suíte (só deprecation vira exceção). Comportamento que depende disso precisa de asserção explícita.
- Não há WooCommerce no `vendor/`. Para conferir a assinatura de um hook, leia o código da versão do WooCommerce em uso (`raw.githubusercontent.com/woocommerce/woocommerce/<tag>/plugins/woocommerce/...`).

## Arquitetura de `src/`

- `Core/Container` resolve dependências por autowire. Classe não registrada vira instância nova a cada `get`: estado compartilhado no request precisa de `singleton` no `CoreServiceProvider` e de entrada em `CoreServiceProviderTest::singletonServices`.
- Todo hook é registrado no `Hooks/HookManager`. Filtro ou action novo entra em `HookManagerTest::CAPTURED_FILTERS`/`CAPTURED_ACTIONS`; controller novo, em `HookManagerTest::CONTROLLERS`.
- Rota REST nova: controller `final` com `ValidatesAuthentication` e `permission_callback` em `checkSecretPermission`, registrado no `HookManager`.
- Filtros do WooCommerce que recebem argumentos de tópicos diferentes (ex.: `woocommerce_webhook_deliver_async`) não tipam o argumento nem o retorno.

## Armadilhas do WordPress e do WooCommerce

- **Options com autoload** são lidas do cache carregado no início do request. Para ver o que outro request gravou (concorrência, retentativa), leia direto pelo `$wpdb` com `prepare`. O stub dos testes não modela esse cache: teste verde não prova a correção.
- **Configurações vindas do Melhor Integrador** (`IntegradorSettingsService`) são gravadas inteiras pelo `POST /settings`, e o `SaveSettingsController` descarta chaves que não conhece. Seção nova precisa entrar na sanitização. Para mesclar só uma parte, parta da option crua, não de `getSettings()`, que cai nas configurações do legado.
- **`method_id` do frete**: o pedido grava `melhor_envio`. Gateways com "habilitar para métodos de entrega" comparam `method_id:instance_id` na página "pagar pedido"; qualquer outro valor tira o gateway. Quem identifica o serviço do Melhor Envio no pedido é a meta `me_service_id`.
- **`PluginModeService::setMode('integrador')`** não é no-op quando o modo já é Integrador: reativa o método nas zonas e invalida caches.
- **Hash do webhook de pedido** inclui o frete e as metas do Melhor Envio: mudar o que é gravado em pedido antigo reenvia o pedido ao Melhor Integrador.

## Release

- Versão em três lugares: `Version:` em `melhor-envio-beta.php`, `legacy/Models/Version.php` e `Stable tag` + changelog do `readme.md` (não há `readme.txt`; `package.json` fica fixo).
- A release é um PR `release-X.Y.Z` para a `main` e um GitHub release, que publica no WordPress.org. **Publicar é irreversível**: confira o zip e o changelog antes.
- `legacy/assets/js/*.min.js` é gerado no build e está no `.gitignore`: texto do Vue legado muda no `.vue`.
- O `build-dev-zip.yml` troca a URL do Melhor Integrador para dev; arquivo novo com URL do MI precisa entrar nessa troca.

## Convenções

- Commits e títulos de PR em português, Conventional Commits com escopo: `fix(pedidos): ...`, `feat(admin): ...`, `chore(release): ...`.
- Hooks públicos e metas para outros plugins ficam documentados em `docs/` (ex.: `docs/hooks.md`). Ambiente local em `docs/setup-local.md`.
