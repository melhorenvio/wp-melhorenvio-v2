=== Melhor Envio ===
Contributors: melhorenvio
Tags: frete, woocommerce, correios, envio, logística
Requires at least: 4.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.2.0
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Cotação, compra de etiquetas e gestão de fretes direto no seu WooCommerce, tudo centralizado num painel integrado.

== Description ==
O Melhor Envio conecta sua loja WooCommerce à maior plataforma de fretes do Brasil, com cotações simultâneas dos Correios e de diversas transportadoras privadas de forma ágil e gratuita. A plataforma possui contratos com várias empresas de logística para oferecer condições mais competitivas aos vendedores online, sem mensalidades ou contratos individuais.

A partir da versão 3.0, o plugin passa a funcionar através de um painel centralizado, embutido direto no admin do WordPress, que substitui a configuração manual por um vínculo automático entre sua loja e sua conta Melhor Envio. Não é mais necessário gerar e colar token manualmente — basta acessar o menu Melhor Envio dentro do WooCommerce e concluir a conexão em poucos cliques.

O Melhor Envio já ajudou mais de 3 milhões de lojistas a otimizar a gestão de fretes, acessando uma série de vantagens exclusivas sem precisar negociar individualmente com as transportadoras.

### Funcionalidades
- Conexão automática entre a loja WooCommerce e a conta Melhor Envio, sem necessidade de gerar e colar token manualmente.
- Cotação de fretes em tempo real no carrinho e na tela do produto, com todas as transportadoras disponíveis na sua conta Melhor Envio.
- Gestão centralizada de pedidos, etiquetas e rastreios num único painel integrado ao WordPress.
- Compra e emissão de etiquetas de postagem utilizando o saldo da conta Melhor Envio.
- Regras de frete inteligentes e configurações de cotação aplicadas automaticamente, sem necessidade de ajustar cada transportadora individualmente.

Lojas que ainda utilizam a versão anterior (legado) continuam funcionando normalmente e podem migrar para a nova versão a qualquer momento pelo próprio painel administrativo, sem perda de configurações.

### Compatibilidade
Não garantimos compatibilidade com plugins que alteram o funcionamento do WooCommerce, como os que adicionam funcionalidades de marketplace.

Para utilizar grupos de produtos ou kits, recomendamos a utilização dos plugins 
<a href="https://br.wordpress.org/plugins/woo-product-bundle/" target="_blank">WPC Product Bundles</a> ou
<a href="https://br.wordpress.org/plugins/wpc-composite-products/" target="_blank">WPC Composite Products</a> pois esses são plugins compatíveis com o Melhor Envio.

### Contribuindo com o Projeto
Caso queira contribuir com o projeto, o processo para isto é criar um branch separado, implementar o desejado, e encaminhar um pull request para o branch main, com descrição da alteração.
<a href="https://github.com/melhorenvio/wp-melhorenvio-v2" target="_blank">Repositório público do Plugin do Melhor Envio</a>

### Suporte
Acesse nossa [central de ajuda](https://centraldeajuda.melhorenvio.com.br/hc/pt-br).

== Installation ==
Acesse Plugins > Adicionar novo plugin no painel do WordPress, busque por "Melhor Envio", clique em "Instalar agora" e depois em "Ativar".

Se preferir instalar manualmente, baixe o .zip nesta página e envie pelo botão "Enviar plugin" em Plugins > Adicionar novo plugin, ou descompacte o .zip dentro de wp-content/plugins e ative o plugin em Plugins > Plugins instalados.

A partir da versão 3.0, não é mais necessário utilizar um plugin de campos de checkout adicional — os campos necessários para o funcionamento do frete já são adicionados automaticamente pelo próprio Melhor Envio. Caso já utilize o plugin <a href="https://wordpress.org/plugins/woo-better-shipping-calculator-for-brazil/" target="_blank">Calculadora de Frete e Campos Checkout para o Brasil</a> e prefira mantê-lo, a compatibilidade continua garantida.

Após ativar o plugin, acesse o menu "Melhor Envio" dentro do WooCommerce. Você será direcionado ao painel do Melhor Envio, onde basta concluir a conexão da sua conta Melhor Envio com a loja — não é necessário gerar ou colar nenhum token manualmente. Caso ainda não tenha uma conta, é possível criá-la diretamente pelo próprio painel.

Com a conta conectada, as cotações de frete já ficam disponíveis automaticamente no carrinho e na tela do produto, considerando todas as transportadoras habilitadas na sua conta Melhor Envio.

Não esqueça de cadastrar corretamente as medidas do produto na aba de entrega de cada produto cadastrado.

Pronto! O plugin do Melhor Envio está funcionando.

== Frequently Asked Questions ==

= Preciso ter uma conta no Melhor Envio? =
Sim. O plugin conecta sua loja WooCommerce à sua conta Melhor Envio. Caso ainda não tenha uma conta, é possível criá-la diretamente pelo painel do plugin, no menu "Melhor Envio" dentro do WooCommerce.

= Ainda preciso gerar e colar um token? =
Não. A partir da versão 3.0, a conexão entre a loja e a conta Melhor Envio é feita automaticamente pelo painel do plugin, em poucos cliques.

= O Melhor Envio cobra mensalidade? =
Não. Não há mensalidades nem contratos individuais com as transportadoras. Você paga apenas pelas etiquetas de postagem geradas, utilizando o saldo da sua conta Melhor Envio.

= Quais transportadoras aparecem na cotação? =
A cotação considera todas as transportadoras habilitadas na sua conta Melhor Envio, incluindo os Correios e diversas transportadoras privadas.

= Uso a versão anterior do plugin. O que acontece ao atualizar? =
Lojas que utilizam a versão anterior (legado) continuam funcionando normalmente. Ao concluir a configuração no Melhor Integrador e salvar as primeiras configurações, o plugin passa sozinho para a nova versão: os serviços da versão anterior ficam ocultos, sem perda de configurações. Também é possível migrar antes pelo próprio painel administrativo. Para voltar, use o link "Voltar para versão anterior" na lista de plugins.

= Preciso instalar um plugin de campos de checkout? =
Não. A partir da versão 3.0, os campos necessários para o funcionamento do frete são adicionados automaticamente pelo próprio Melhor Envio. Se você já usa o plugin Calculadora de Frete e Campos Checkout para o Brasil, a compatibilidade continua garantida.

= Uso outro plugin de campos de checkout. O CPF/CNPJ, o número e o bairro chegam ao Melhor Envio? =
Sim. O plugin encontra o CPF/CNPJ, o número e o bairro do comprador gravados por outros plugins de checkout (clássico ou em blocos), pelo nome do campo ou pelo rótulo (ex.: "CPF", "CPF/CNPJ", "Número", "Bairro"), e também o CPF/CNPJ pedido pelo PagBank Connect (no formulário de pagamento) e pelo Pagar.me (no checkout em blocos). Se o seu plugin grava esses dados num campo com outro nome, um desenvolvedor pode indicá-lo pelo filtro `melhorenvio_buyer_field_candidates`.

= O frete não aparece ou aparece com valor errado. O que verificar? =
Confira se as medidas e o peso estão cadastrados corretamente na aba de entrega de cada produto, e se as unidades configuradas no WooCommerce (gramas ou quilos, centímetros ou metros) correspondem aos valores informados. Medidas ausentes ou em unidade errada afetam diretamente a cotação.

= O plugin funciona com kits e produtos agrupados? =
Sim, com os plugins WPC Product Bundles e WPC Composite Products, que são compatíveis com o Melhor Envio. Plugins que alteram o WooCommerce de outras formas, como os de marketplace, podem não ser compatíveis.

= Como entro em contato com o suporte? =
Acesse nossa [central de ajuda](https://centraldeajuda.melhorenvio.com.br/hc/pt-br).

== Screenshots ==

1. Plugin Melhor Envio na loja de plugins
2. Painel do Melhor Envio no admin do WordPress
3. Seleção das transportadoras e serviços disponíveis na cotação
4. Peso e dimensões do produto usados no cálculo do frete

== Upgrade Notice ==

= 3.0.6 =
Nova versão com painel centralizado e conexão automática da conta Melhor Envio, sem necessidade de gerar token manualmente. Lojas na versão legado continuam funcionando e podem migrar pelo painel.

== Changelog ==

= 3.2.0 =
* O checkout passa a seguir as configurações de campos do painel: quais documentos pedir (CPF, CNPJ ou ambos) e se Número e Bairro são obrigatórios
* Preenche logradouro, bairro, cidade e estado a partir do CEP no checkout (clássico e Blocks), com liga/desliga no Melhor Integrador. Não vale para lojas com outro plugin de campos brasileiros
* Envia ao Melhor Envio o CPF/CNPJ, o número e o bairro do comprador gravados por qualquer plugin de checkout (clássico ou em blocos), não só pelos plugins brasileiros conhecidos; documentos com dígitos verificadores inválidos são descartados na busca
* Adiciona o filtro `melhorenvio_buyer_field_candidates` para indicar onde o plugin de checkout grava esses dados
* Modo legado: usa a mesma busca quando o pedido não tem CPF/CNPJ válido, número ou bairro nas chaves padrão
* Mostra o rastreio do envio (código, transportadora, situação, datas e link do Melhor Rastreio) em Minha conta > Ver pedido e na página Rastrear pedido no modo Melhor Integrador; o template pode ser sobrescrito pelo tema e o filtro `melhor_envio_order_tracking_display` esconde a seção
* Novos e-mails do WooCommerce ao comprador quando o pedido é enviado, entregue ou tem problema na entrega, com código e link de rastreio (WooCommerce 9.8 ou superior); personalizáveis em WooCommerce > Configurações > E-mails
* Ao excluir o plugin pelo painel, desfaz a conexão com o Melhor Integrador (token, método de envio e webhooks), como o "Desconectar"
* Pedido com o mesmo produto em mais de uma linha chega ao Melhor Integrador com um item por linha, com peso, volume e valor segurado corretos
* Cotação usa a dimensão padrão do modo legado quando a configuração do Melhor Integrador ainda não tem a dimensão padrão, e a dimensão padrão do Melhor Integrador deixa de ser convertida pela unidade da loja (sempre cm e kg)

= 3.1.0 =
* Renova sozinho o token de cotação com o Melhor Integrador antes de vencer, sem depender de o lojista abrir o painel; mostra aviso no admin quando a renovação é recusada
* Receber um token novo (no login ou na renovação) não recoloca mais o método Melhor Envio na zona "Brasil"; isso acontece só ao conectar a conta
* Adiciona o método Melhor Envio em todas as zonas de entrega que cobrem o Brasil (ex.: zonas por estado), não só na zona "Brasil"
* A loja passa para o modo Melhor Integrador ao salvar as primeiras configurações no painel, sem precisar clicar em "Migrar"
* "Não exibir calculadora" da versão legado passa a ser migrado como calculadora desligada
* Lê a chave da NF-e emitida pelo plugin WebmaniaBR e adiciona o filtro `melhorenvio_invoice_key` para outros emissores
* Ao salvar a chave ou o XML da NF-e no pedido, o Melhor Integrador é avisado na hora, sem esperar a fila do WooCommerce
* O banner de migração informa que a versão atual terá suporte até 31/01/2027
* Declara compatibilidade com WordPress 7.2
* Novos hooks `melhor_envio_shipment_event` e `melhor_envio_shipment_{evento}` e gatilhos no Joinotify para avisar o comprador por WhatsApp; o rastreio também é gravado no formato do WooCommerce Shipment Tracking, lido por plugins como o Advanced Shipment Tracking
* Mostra o código e o link de rastreio na coluna "Rastreio" de Minha Conta no modo Melhor Integrador

= 3.0.8 =
* Corrige o loop de webhooks order.updated em lojas com HPOS: ler um pedido pela API REST não salva mais o pedido, e as marcas de controle do plugin são gravadas sem disparar novas atualizações
* Modo legado: o rastreio só é salvo no pedido quando muda, sem salvar todos os pedidos ao abrir a listagem
* Segurança: o plugin não desliga mais a verificação de certificado SSL do WordPress
* Exibe o frete quando a cotação retorna um único serviço, e cotações vazias deixam de ser guardadas em cache (inclusive as gravadas por versões anteriores)
* Lojas instaladas em subdiretório (ex.: exemplo.com.br/loja) passam a conectar ao Melhor Integrador
* O logout de outros usuários não interrompe mais a conexão com o Melhor Integrador
* O Gerente de loja volta a acessar WooCommerce > Melhor Envio; conectar ou trocar a conta continua restrito ao administrador, e trocar o modo do plugin exige permissão do WooCommerce
* Notifica o Melhor Integrador quando só o XML da NF-e do pedido é enviado ou substituído
* Atualiza o banner de migração para a nova versão

= 3.0.7 =
* Adiciona sincronização sob demanda de pedidos na Melhor Envio (ação em massa e botão por pedido na lista de pedidos)
* Adiciona o link "Migrar para nova versão" na lista de plugins para lojas no modo legado
* Remove os avisos do plugin legado ao migrar para a nova versão, que deixam de ser exibidos no modo Melhor Integrador
* Pedidos feitos com os métodos de frete da versão legado passam a enviar ao Melhor Integrador o serviço, a transportadora, o preço e o prazo escolhidos
* Declara compatibilidade com WordPress 7.1 e WooCommerce 11.2

= 3.0.6 =
* Novo painel do Melhor Envio dentro do admin do WordPress (modo Melhor Integrador, em que o plugin se conecta à plataforma de integrações do Melhor Envio), com conexão automática da conta, sem gerar nem colar token
* Os campos de checkout necessários para o frete passam a ser adicionados pelo próprio plugin; o plugin Calculadora de Frete e Campos Checkout para o Brasil deixa de ser necessário
* Lojas na versão anterior seguem no modo legado e podem migrar pelo painel; também dá para voltar pelo link "Voltar para versão anterior" na lista de plugins
* O PHP mínimo passa a ser 7.4
* Adiciona suporte a frete expresso, econômico e frete personalizado na cotação
* Adiciona upload de XML NF-e no admin do pedido, com extração automática da chave de acesso
* Extrai automaticamente a chave da NF-e das notas do pedido (ex.: integração com Bling)
* Adiciona filtro de webhook para o Melhor Integrador, evitando reenvios desnecessários quando nenhum dado relevante do pedido foi alterado
* Remove notices do WordPress na página do Melhor Integrador para não interferir no iframe
* Corrige erro "Usuário não autorizado" ao finalizar pedido no modo Melhor Integrador sem token do plugin antigo configurado
* Corrige campos do checkout clássico (CPF/CNPJ, número e bairro) não salvos no pedido com HPOS ativo
* Corrige validação de CPF no checkout, que aceitava letras
* Corrige valor declarado de kits WPC Bundle/Composite, que era dividido pela quantidade
* Corrige dimensões padrão fixas convertidas indevidamente em lojas configuradas em g/mm
* Corrige erro ao reenviar o mesmo secret na conexão com o Melhor Integrador
* Corrige erro ao salvar configurações no PHP 7.4
* Corrige erro fatal ao carregar o repositório de banco de dados

= 2.16.6 =
* Adiciona card de acesso antecipado à nova versão do plugin na tela de pedidos
* Correção de crash na cotação quando serviço de carrinho retorna vazio no checkout
* Correção do prefixo de tabela SQL no wpdb->prepare

= 2.16.5 =
* Correção na cotação de pedidos

= 2.16.4 =
* Correção de vulnerabilidades

= 2.16.3 =
* Adiciona notificação de pesquisa com usuários

= 2.16.2 =
* Altera plugin de campos de checkout para recomendado ao invés de obrigatório

= 2.16.1 =
* Adiciona envio de NF para JeT e Loggi

= 2.16.0 =
* Altera plugin obrigatório para campos de checkout
* Adiciona nova transportadora (Total Express)
* Adiciona máscara para o campo de CNPJ
* Melhoria nas telas de admin

= 2.15.18 =
* Corrige os dados do produto passados para o WooCommerce

= 2.15.17 =
* Valida se o ID do produto existe

= 2.15.16 =
* Corrige cotação na página do produto

= 2.15.15 =
* Corrige formatação de valor do produto para duas casas decimais

= 2.15.14 =
* Busca agências usando latitude e longitude

= 2.15.13 =
* Altera tags de busca

= 2.15.12 =
* Adiciona nova capacidade

= 2.15.11 =
* Patch com correções importantes

= 2.15.10 =
* Patch com correções importantes

= 2.15.9 =
* Adiciona validação quando o CEP é somente zeros.
* Atualiza versão compatível do WordPress.

= 2.15.8 =
* Adiciona log no caso de falha em uma requisição.
* Corrige cotação em compras com produtos virtuais.

= 2.15.7 =
* Corrige problema na busca do CEP.

= 2.15.6 =
* Remove serviços centralizados dos Correios.

= 2.15.5 =
* Corrige reatividade na adição dos dados de NF.

= 2.15.4 =
* Adiciona plugins requeridos pelo ME.
* Adiciona tratativas para produtos excluídos.

= 2.15.3 =
* Corrige lentidão no checkout.

= 2.15.2 =
* Atualiza a versão testada do WordPress e WooCommerce.

= 2.15.1 =
* Adiciona compatibilidade com os plugins "WPC Composite Products e WPC Product Bundles".
* Ajuste na tabela de pedidos.

= 2.15.0 =
* Adiciona a transportadora JeT.
* Adiciona o serviço JeT Standard.
* Adiciona compatibilidade com WC HPOS.
* Ajuste na exibição de rastreio para os clientes.
* Ajuste na listagem de agências de coletas.

= 2.14.0 =
* Adiciona serviço de Loggi coleta.

= 2.13.1 =
* Remove validação para produtos com valor zero.

= 2.13.0 =
* Adição de validação de chave de acesso da nota fiscal para envios comerciais de Correios.

= 2.12.0 =
* Adição de serviços de Correios centralizados, Jadlog centralizado e Loggi Express.

= 2.11.35 =
* Correção para aplicar o valor do produto para produtos combos.

= 2.11.34 =
* Correção para utilizar o valor do produto com cupom de desconto aplicado no campo de valor segurado.

= 2.11.33 =
* Correção do bug para buscar o CNPJ do comprador durante a geração de pedido.

= 2.11.32 =
* Correção do bug na interferência do complemento de endereço de entrega e cobrança do cliente final.

= 2.11.31 =
* Correção do bug de listagem de pedidos em algumas lojas.
* Correção no load de Namespace do Plugin
* Ajuste no problema de quantidade de produtos na tela do produto em alguns temas.

= 2.11.29 =
* Correção do bug não enviar o CEP de origem na calculadora da tela de produto (Erro apenas em alguns temas)
* Correção na validação de nome e telefone para transportadoras

= 2.11.28 =
* Adicionando fluxo automatizado de deploy

= 2.11.25 =
* Correção para o problema de não salvar as configurações em algumas lojas.

= 2.11.24 =
* Correção para o problema de não exibir a calculadora em algumas lojas.

= 2.11.23 =
* Correção para não retornar itens indisponíveis da cotação no painel administrativo.

= 2.11.22 =
* Correção de requests com custom nonce.

= 2.11.21 =
* Ajustes de segurança.

= 2.11.13 =
* Ajuste na busca de dados dos pedidos.

= 2.11.12 =
* Ajuste para comprar pedidos de clientes com CNPJ
* Ajuste na listagem de endereços de lojas no painel administrativo.

= 2.11.11 =
* Correções de segurança.

= 2.11.9 =
* Ajuste para resolver o problema de alteração de endereços.

= 2.11.8 =
* Ajuste para permitir desconto nos métodos de envio.
* Correção de vulnerabilidade no redirect para tela de configurações

= 2.11.7 =
* Correção do problema de inserção de pedidos no carrinho de compras.

= 2.11.6 =
* Correção do problema de lentidão ao inserir um produto no carrinho de compras.
* Correção de filtro de busca de agências por estado.
* Pequenas correções na estrutura do plugin.

= 2.11.5 =
* Correção para permitir apenas token de sandbox nas configurações.
* Melhorias no desempenho.
* Ajustes no método de adição de percentual extra sobre o valor final da cotação.

= 2.11.4 =
* Correção de erro crítico ao ativar o plugin em algumas lojas.

= 2.11.3 =
* Ajustes para melhorar o desempenho na busca de dados do vendedor.
* Ajustes na opção de remover a calculadora do Melhor Envio da tela do produto.

= 2.11.1 =
* Ajustes no método de busca de agências, melhorando o desempenho da busca.

= 2.11.0 =
* Criação da configuração para embalagem padrão para casos de produtos sem dimensões cadastradas

= 2.10.1 =
* Ajuste para não exibir lojas sem endereços cadastrados
* Ajuste para exibir o nome da loja na etiqueta

= 2.10.0 =
* Reformulação da forma de selecionar origem das etiquetas com edição dos dados da etiqueta

= 2.9.24 =
* Ajuste para aceitar endereço com número 0 (zero)
* Ajuste para poder editar informações do pedido (WooCommerce)

= 2.9.23 =
* Adiciona o serviço Rodoviário de Buslog

= 2.9.22 =
* Correções para o plugin se adaptar ao plugin WooCommerce Bundle Products

= 2.9.21 =
* Remoção da obrigatoriedade de agências para Via Brasil e Jadlog.

= 2.9.20 =
* Correção do erro de produtos sem medidas

= 2.9.19 =
* Correção do erro fatal da versão 2.9.17

= 2.9.17 =
* Adição de alerta em casos de token inválidos ou expirados

= 2.9.16 =
* Correção para o problema de lentidão ao inserir um produto no carrinho de compras

= 2.9.14 =
* Ajustes validações payload para API do Melhor Envio
* Ajuste no uso de valor segurado nas cotações
* Adição de uso de CNAE para transportadoras privadas
* Validações para CEP

= 2.9.11 =
* Validação de CEP de destino para cotação

= 2.9.10 =
* Correção do aviso de erro de session_start()
* Correção do problema ocorrido em algumas lojas ao inserir produtos no carrinho de compras

= 2.9.9 =
* Criando helper para iniciar session
* Correções de warning de PHP
* Correção do problema de não exibir botões de compras da etiqueta na listagem de pedidos
* Correção no processo de finalização de compras de produtos virtuais
* Ajuste para usar valores com centavos nas taxas extras de envios
* Ajuste no aviso que o usuário não selecionou um método do Melhor Envio mesmo selecionando um método do Melhor Envio
* Correção do problema de link de rastreio na aba de pedidos dos clientes
* Ajuste erro 500 na listagem de pedidos
* Removendo listagem duplicada de rastreio
