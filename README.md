# Obsyrium Store — Documentação Técnica

## 1. Visão geral

Aplicação web desenvolvida em PHP, com arquitetura MVC, banco de dados relacional e interface responsiva em HTML, CSS e JavaScript.

Este repositório contém o código-fonte da aplicação, scripts de banco de dados, testes e documentação técnica.

### 1.1 Estado atual (28/11/2026)

A loja está funcional de ponta a ponta: vitrine com hero gerenciável, catálogo com filtros e busca, página de produto, páginas institucionais, cadastro/login/redefinição de senha, área do cliente com endereços e LGPD, carrinho, checkout, pedidos com estoque e histórico, painel administrativo completo, frete pelo Melhor Envio com a tabela por estado como plano B e avisos por e-mail. A suíte automatizada tem 247 testes e 2.320 asserções (seção 41). A camada de endurecimento da Fase 8 está aplicada: cabeçalhos de segurança, sessão com modo estrito e expiração, cadastro sem confirmar e-mail ou CPF e cifra amarrada ao contexto (seção 9).

O que falta está no roadmap de desenvolvimento, mantido fora do repositório: pagamento (Fase 6), domínio próprio para o e-mail da marca (Fase 6) e endurecimento e retenção de dados (Fase 8).

## 2. Stack tecnológica

| Camada | Tecnologia |
|---|---|
| Backend | PHP 8.2+ |
| Arquitetura | MVC |
| Banco de dados | MySQL 8+ ou MariaDB compatível |
| Acesso a dados | PDO |
| Frontend | HTML5, CSS3 e JavaScript |
| Servidor web | Nginx ou Apache |
| Controle de versão | Git |
| Dependências PHP | Composer, quando necessário |

As versões efetivamente instaladas no ambiente de desenvolvimento atual estão registradas na seção [2.1](#21-versões-instaladas-no-ambiente-de-desenvolvimento). A produção usa a mesma pilha, com o `.env` de produção; o que muda entre os dois está na seção [2.2](#22-pilha-de-produção-e-diferenças-do-ambiente-de-desenvolvimento).

### 2.1 Versões instaladas no ambiente de desenvolvimento

Ambiente verificado em 15/11/2026 e revisto em 28/11/2026 na VM de desenvolvimento, com o projeto em `/var/www/html/obsyrium-store`.

| Componente | Versão instalada |
|---|---|
| Sistema operacional | Debian GNU/Linux 12 (bookworm), kernel 6.1.0-54-amd64 |
| PHP (CLI e `libapache2-mod-php8.2`) | 8.2.36 |
| Apache HTTP Server | 2.4.71-1~deb12u1 |
| MariaDB Server / Client | 10.11.19-MariaDB-0+deb12u1 |
| Composer | 2.5.5 |
| PHPUnit (dependência de desenvolvimento) | 11.5.58 |

Extensões PHP disponíveis e usadas pela aplicação: `pdo_mysql`, `mysqli`, `mbstring`, `intl`, `fileinfo`, `json` e `openssl`. Driver PDO ativo: `mysql`.

O `intl` e as bibliotecas `php-symfony-*` foram instalados como dependências do pacote Debian `composer`, não como requisito direto da aplicação.

### 2.2 Pilha de produção e diferenças do ambiente de desenvolvimento

A produção roda a mesma pilha da seção 2.1 — Debian 12, Apache 2.4 com PHP como módulo (`mod_php` 8.2), MariaDB 10.11 e o código em `/var/www/html/obsyrium-store` —, sem Nginx e sem PHP-FPM. Não há duas pilhas para manter: o que separa os ambientes é o `.env`.

| Ponto | Desenvolvimento | Produção |
|---|---|---|
| `.env` | cópia de `.env.example`: `APP_ENV=local`, `APP_DEBUG=true`, `APP_URL=http://localhost` | cópia de `.env.production.example` com `APP_ENV=production`, `APP_DEBUG=false` e `APP_URL` em HTTPS; `php bin/check-env.php` precisa terminar com “Ambiente pronto para produção” |
| Erros | com `APP_DEBUG` ligado, o log leva o trace completo | `APP_ENV=production` ignora um `APP_DEBUG` esquecido: o trace fica sem argumentos e o cliente recebe só a página 500 |
| Banco | um usuário só; `DB_MIGRATION_*` e `DB_BACKUP_*` podem ficar vazios | três usuários por papel, e o `check-env` recusa migrador vazio ou igual ao da aplicação (seção 5.2) |
| Sessão | cookie `obsyrium_session` sob HTTP | cookie `__Host-obsyrium_session` com `Secure`, porque o site só serve HTTPS |
| E-mail | SMTP de teste local nas suítes; no dia a dia, o SMTP do `.env` | SMTP do Gmail com senha de app, remetente `@obsyrium` ainda pendente do domínio próprio |
| Testes | `composer test` no banco `obsyrium_store_test` | as suítes não tocam o banco da loja: o nome do banco de teste tem de terminar em `_test` |
| Servidor | o mesmo Apache da VM, para o dia a dia | o virtual host da seção 5.1, com `AllowOverride` restrito ao `public/` |

Fora dessas diferenças o código é o mesmo: nenhuma condição de ambiente escolhe rota, template ou regra de negócio — só o que está no `.env` muda o comportamento.


## 3. Requisitos

- PHP 8.2 ou superior.
- Extensões PHP: `pdo`, `pdo_mysql`, `mbstring`, `openssl`, `fileinfo` e `json`.
- MySQL 8+ ou versão compatível do MariaDB.
- Nginx ou Apache.
- Composer.
- Git.

Extensões adicionais devem ser documentadas quando forem introduzidas pelo projeto.

## 4. Estrutura de diretórios

```text
.
├── app/
│   ├── Controllers/
│   ├── Database/
│   ├── Middleware/
│   ├── Models/
│   ├── Repositories/
│   ├── Routing/
│   ├── Services/
│   ├── Support/
│   └── Helpers/
├── bin/
│   └── check-env.php
├── config/
├── database/
│   ├── migrations/
│   ├── backup.php
│   ├── migrate.php
│   ├── restore.php
│   └── seed.php
├── deploy/
│   └── logrotate.d/
├── public/
│   ├── assets/
│   │   ├── css/
│   │   ├── images/
│   │   └── js/
│   └── index.php
├── resources/
│   └── views/
│       ├── layouts/
│       ├── home/
│       ├── product/
│       ├── cart/
│       ├── checkout/
│       ├── admin/
│       └── errors/
├── routes/
├── storage/
│   ├── backups/
│   ├── logs/
│   └── uploads/
├── tests/
├── .env.example
├── .env.production.example
├── .gitignore
├── composer.json
├── AGENTS.md
└── README.md
```

A estrutura pode evoluir conforme a implementação. Alterações estruturais devem manter a separação entre regras de negócio, acesso a dados, apresentação e configuração.

## 5. Configuração do ambiente

1. Clone o repositório.
2. Instale as dependências PHP, quando houver.
3. Copie `.env.example` para `.env`.
4. Preencha as variáveis de ambiente.
5. Crie o banco de dados e um usuário com permissões restritas.
6. Execute as migrations disponíveis.
7. Configure o servidor web para utilizar `public/` como document root.
8. Garanta permissões de escrita somente nos diretórios que realmente precisam, como `storage/` e diretórios de upload.

Exemplo:

```bash
git clone <URL_DO_REPOSITORIO>
cd <DIRETORIO_DO_PROJETO>

cp .env.example .env
composer install
```

Os comandos de migration e inicialização devem ser adicionados aqui quando a ferramenta correspondente estiver implementada.

### 5.1 Servidor web neste ambiente

O document root aponta para `public/`, nunca para a raiz do repositório, conforme a seção 13. Configuração atual da VM:

- Virtual host: `/etc/apache2/sites-available/obsyrium-store.conf`, habilitado como `/etc/apache2/sites-enabled/obsyrium-store.conf`.
- `DocumentRoot /var/www/html/obsyrium-store/public`.
- `ServerName obsyrium-store.local` e `ServerAlias obsyrium.local` — nomes provisórios, sem DNS configurado; o acesso atual é pelo IP interno da VM, fora deste documento.
- `<Directory>` do document root com `Options +FollowSymLinks -Indexes` e `AllowOverride All`, permitindo `.htaccess` para o roteamento por front controller.
- Logs próprios em `/var/log/apache2/obsyrium-store-access.log` e `/var/log/apache2/obsyrium-store-error.log`.
- O site padrão `000-default` (`DocumentRoot /var/www/html`) está desabilitado, para que a porta 80 sirva somente o projeto.
- `mod_rewrite` habilitado. PHP executa como módulo do Apache (`libapache2-mod-php8.2`); PHP-FPM não é utilizado.
- `public/.htaccess` reescreve para `index.php` as requisições que não correspondem a arquivos ou diretórios existentes, entregando tudo ao front controller.
- `storage/logs/` é o diretório de escrita da aplicação (dono `www-data`, permissão `750`); o log fica em `storage/logs/app.log`, criado em tempo de execução e não versionado.
- Composer instalado via pacote Debian. Ao ser executado como `root`, ele avisa sobre uso de superusuário e desabilita plugins; para permitir plugins, definir `COMPOSER_ALLOW_SUPERUSER=1`.
- A raiz é atendida pelo front controller `public/index.php` e responde **200**. Caminhos sem rota registrada respondem **404** pela view `resources/views/errors/404.php`; caminho que existe só para outro método responde **405** com o cabeçalho `Allow` (`Router::allowedMethods()`), e **HEAD** é atendido pelas rotas de leitura.

Comandos executados na preparação:

```bash
apt-get install -y php8.2-mysql php8.2-mbstring composer mariadb-server
a2enmod rewrite
a2ensite obsyrium-store
a2dissite 000-default
apache2ctl configtest && systemctl reload apache2
systemctl enable --now mariadb
```

Rollback do virtual host: `a2dissite obsyrium-store && a2ensite 000-default && a2dismod rewrite && systemctl reload apache2`.

### 5.2 Banco de dados neste ambiente

- MariaDB 10.11.19 ativo e habilitado no boot (`systemctl enable --now mariadb`).
- Escuta somente em `127.0.0.1:3306` (`bind-address = 127.0.0.1`), sem exposição na rede.
- `datadir` em `/var/lib/mysql/`.
- Autenticação do usuário `root` do SGBD via soquete Unix (`unix_socket`), sem senha em texto plano.
- Banco `obsyrium_store` criado com `utf8mb4` / `utf8mb4_unicode_ci` com **três usuários, um papel cada**, todos com senha só no `.env` da VM (permissão `640`, dono do processo web) e nunca versionada:
  - `obsyrium` — aplicação: apenas `SELECT`, `INSERT`, `UPDATE`, `DELETE` e `LOCK TABLES`. Não cria, altera nem apaga tabela: uma falha de código não consegue derrubar o schema.
  - `obsyrium_migrator` — migrations, testes e restore: `ALL` no schema, porque precisa de `CREATE`, `ALTER` e `DROP`. Usado por `database/migrate.php`, `tests/Support/Database.php` e `database/restore.php`.
  - `obsyrium_backup` — `mysqldump`: `SELECT`, `SHOW VIEW`, `TRIGGER`, `EVENT` e `LOCK TABLES`, sem escrita. Usado por `database/backup.php`.
  - As credenciais de migration e de backup são opcionais no `.env` (`DB_MIGRATION_*` e `DB_BACKUP_*`); sem elas, cada script cai no usuário da aplicação, o que serve para desenvolvimento local. Em produção, `bin/check-env.php` exige os três distintos.
- A conexão usa PDO com `utf8mb4`, `ERRMODE_EXCEPTION`, `FETCH_ASSOC` e `EMULATE_PREPARES` desligado, montada por `config/Database.php` e entregue por `app/Database/Connection.php`.

### 5.3 Proxy

Esta VM **não possui proxy** configurado: nenhum módulo `proxy_*` do Apache habilitado, nenhuma diretiva `ProxyPass`/`ProxyPassMatch` nos sites habilitados, nenhuma variável de ambiente `*_proxy` e nenhuma configuração de proxy em `apt`, `git`, `curl` ou `wget`. O virtual host da aplicação não deve receber configuração de proxy; esse ajuste será feito manualmente em outro momento.

## 6. Variáveis de ambiente

Não armazene credenciais no código-fonte. Utilize `.env` localmente e variáveis de ambiente no servidor.

Exemplo de `.env.example`:

```dotenv
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost

# Chave de cifra dos dados sensíveis: 32 bytes em base64.
APP_KEY=
APP_KEY_VERSION=1
APP_KEY_PREVIOUS=
APP_INDEX_KEY=

DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=
# Aplicação: só leitura e escrita de dados.
DB_USERNAME=
DB_PASSWORD=
# Migrations: único com DDL (CREATE, ALTER, DROP).
DB_MIGRATION_USERNAME=
DB_MIGRATION_PASSWORD=
# mysqldump: só leitura.
DB_BACKUP_USERNAME=
DB_BACKUP_PASSWORD=
# Cópia de cada backup para fora do servidor; {file} vira o caminho do arquivo.
BACKUP_REMOTE_COMMAND=

# Integrações externas — preencher somente quando implementadas
PAYMENT_PROVIDER=
PAYMENT_ACCESS_TOKEN=
PAYMENT_WEBHOOK_SECRET=

MAIL_HOST=
MAIL_PORT=
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=
```

`.env` não deve ser versionado. O arquivo `.env.example` deve conter apenas nomes de variáveis e valores fictícios ou vazios. Para produção existe um modelo próprio, o `.env.production.example`, com `APP_ENV=production`, `APP_DEBUG=false`, HTTPS e os três usuários do banco separados.

Antes de publicar, `php bin/check-env.php` confere o arquivo e sai com código 1 se algo obrigatório estiver errado (ambiente diferente de `production`, debug ligado, URL sem HTTPS, chave inválida, usuário de migrations igual ao da aplicação). Avisos — como a cópia do backup ainda não configurada — não derrubam o comando.

### 6.1 Leitura do `.env`

O `.env` é lido por `Config\Env::load()`, chamado no bootstrap de `public/index.php`: leitura única por requisição, linhas em branco e comentários com `#` ignorados, valores entre aspas e comentário no fim da linha suportados. O arquivo não é obrigatório — chaves ausentes caem nos valores padrão de `config/`. Valores do `.env` nunca são enviados ao navegador nem gravados em log.

### 6.2 Chave de cifra (APP_KEY)

`App\Support\Crypto` exige `APP_KEY` **e** `APP_INDEX_KEY`, cada uma com 32 bytes em base64. O índice cego não é derivado da `APP_KEY`: sem `APP_INDEX_KEY`, cifrar continua funcionando, mas gerar ou consultar índices falha. Para gerar uma chave:

```bash
php -r 'echo "base64:", base64_encode(random_bytes(32)), PHP_EOL;'
```

Sempre que possível, faça backup da chave junto do backup do banco: sem ela os dados cifrados ficam irrecuperáveis.

### 6.3 Rotação de chave

O payload cifrado carrega a versão da chave (`v1:`, `v2:`...), então a `APP_KEY` pode ser trocada sem perder o que já está gravado.

| Variável | Para que serve |
|---|---|
| `APP_KEY` | Chave atual, 32 bytes em base64. |
| `APP_KEY_VERSION` | Versão da chave atual (padrão `1`). |
| `APP_KEY_PREVIOUS` | Chaves antigas, apenas para decifrar: `1:base64:...,2:base64:...`. |
| `APP_INDEX_KEY` | Chave do índice cego (CPF). Obrigatória; independente da rotação para não invalidar buscas. |

Para rotacionar:

1. Gere uma chave nova e coloque em `APP_KEY`.
2. Suba `APP_KEY_VERSION`.
3. Mova a chave antiga para `APP_KEY_PREVIOUS` com a versão dela (`1:base64:...`).
4. As leituras antigas continuam funcionando; as gravações novas saem com a versão nova.
5. Quando nenhum registro antigo restar, remova a entrada de `APP_KEY_PREVIOUS`.

Sem `APP_KEY` válida, qualquer gravação de dado sensível falha em vez de gravar em texto puro.

Chaves ausentes no `.env` — ou presentes com valor vazio — são buscadas nas variáveis de ambiente reais do processo, nesta ordem: `getenv()`, `$_ENV` e `$_SERVER`. Isso permite definir credenciais e parâmetros direto no servidor, sem `.env`, como previsto na seção 6. **O `.env` tem precedência** sobre a variável de ambiente de mesmo nome. Os mesmos nomes valem para `Env::int()` e `Env::bool()`.

## 7. Arquitetura e responsabilidades

- **Controllers:** recebem requisições, validam a entrada básica e coordenam a resposta.
- **Models / Repositories:** concentram o acesso e a persistência de dados.
- **Services:** implementam regras de negócio e integrações externas.
- **Middleware:** executa verificações transversais, como autenticação e autorização.
- **Views:** renderizam a interface; não devem conter regras de negócio ou consultas SQL.
- **Routes:** definem os caminhos HTTP e seus respectivos handlers.
- **Routing:** `routes/web.php` registra as rotas e `App\Routing\Router` casa método e caminho, instancia o controller e executa a ação; o despacho parte de `public/index.php`.
- **Config:** centraliza configurações não secretas e leitura das variáveis de ambiente (`Config\Env`, `Config\Database`).
- **Env:** `Config\Env` expõe os valores do `.env` de forma tipada (`get`, `int`, `bool`); `Config\Database` monta DSN e opções de conexão.
- **Database:** `App\Database\Connection` fornece a conexão PDO (`mysql`, `utf8mb4`) sob demanda, reaproveitada na mesma requisição.
- **Repositories:** `App\Repositories\ProductRepository` concentra as consultas da vitrine (produto, categoria, estoque somado e imagem principal).
- **Support:** `App\Support\Price` converte centavos em reais e monta o texto de parcela e do valor no Pix.

Controllers devem permanecer pequenos. Regras de negócio não devem ser duplicadas entre controllers.

## 8. Diretrizes de desenvolvimento

- Utilizar `declare(strict_types=1);` nos arquivos PHP quando aplicável.
- Seguir PSR-12 para estilo de código PHP.
- Utilizar autoload PSR-4 via Composer.
- Utilizar PDO com prepared statements.
- Validar dados no servidor, mesmo quando houver validação no frontend.
- Escapar conteúdo ao renderizar HTML.
- Utilizar transações em operações que alterem múltiplos registros dependentes.
- Armazenar datas em formato consistente no banco e definir explicitamente o fuso de apresentação.
- Não misturar SQL, regras de negócio e HTML na mesma camada.
- Preferir alterações pequenas e testáveis.

## 9. Segurança

- Senhas devem ser armazenadas com `password_hash()` e verificadas com `password_verify()`.
- Dados pessoais sensíveis (CPF, telefone e endereço) ficam cifrados em repouso com AES-256-GCM em `App\Support\Crypto`. A chave vive em `APP_KEY`, nunca no repositório.
- O CPF é conferido (11 dígitos e dígitos verificadores) em `App\Support\Cpf` **antes** de ser cifrado: como o banco só guarda o texto cifrado, não existe validação de formato por `CHECK` na coluna.
- Formulários de escrita usam token CSRF por sessão (`App\Support\Csrf`), comparado com `hash_equals`; envio sem token recebe 403.
- A sessão usa cookie `HttpOnly` e `SameSite=Lax` (`Secure` sob HTTPS) e o identificador é regenerado no login com `session_regenerate_id(true)`. `session.use_strict_mode` está ligado: identificador que o servidor não emitiu é descartado, então um id inventado no cookie não abre sessão.
- A sessão expira por inatividade (2 h) e por vida máxima (12 h). Passado o prazo, o conteúdo é descartado e o identificador é trocado — nada da sessão vencida sobrevive. O relógio reinicia no login.
- Sob HTTPS o cookie se chama `__Host-obsyrium_session`: o prefixo `__Host-` só é aceito pelo navegador com `Secure`, `Path=/` e sem `Domain`, o que impede um subdomínio de escrever o cookie da loja.
- Toda resposta sai com `Content-Security-Policy`, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy` e `Cross-Origin-Opener-Policy`, inclusive as páginas de erro; `Strict-Transport-Security` só vai quando a requisição já é HTTPS. A política de conteúdo não permite script embutido — os dois scripts que viviam no HTML foram para `public/assets/js/boot.js` e `checkout.js` — e libera em `connect-src` apenas a BrasilAPI, usada pelo autopreenchimento de CEP do formulário de endereço.
- A cifra amarra cada campo ao seu contexto (`users.cpf`, `users.phone`, `addresses.street`, `orders.address.recipient`, `settings.secret`) por AAD: o texto cifrado de um campo não abre em outro. Gravações anteriores à mudança continuam legíveis pela leitura sem contexto.
- CPF e telefone só são decifrados onde aparecem: a leitura de sessão e a do login não os abrem; a tela "Meus dados" e a exportação da LGPD pedem a ficha completa.
- Campos cifrados que precisam de unicidade ou busca (o CPF) recebem um índice cego (HMAC-SHA256) no lugar do valor em texto puro.
- Hash de senha não é cifra: uma vez gravado, não existe caminho de volta para a senha original.
- Proteger formulários e operações de alteração com tokens CSRF.
- Aplicar autorização no servidor em todas as rotas restritas.
- Não confiar em valores enviados pelo navegador, incluindo preço, desconto, estoque ou status de pagamento.
- Validar tipo, tamanho e conteúdo de arquivos enviados; não utilizar o nome original como caminho.
- Impedir execução de arquivos enviados.
- Configurar cookies de sessão com `HttpOnly`, `Secure` em HTTPS e `SameSite` apropriado.
- Utilizar HTTPS em produção.
- Não registrar senhas, tokens ou dados sensíveis nos logs.
- Nenhum erro pode expor stack trace, caminho interno, SQL ou credencial ao usuário: `display_errors` fica desligado e exceções e erros fatais são registrados em `storage/logs/app.log`, com resposta apenas das páginas genéricas de `resources/views/errors/`.
- Validar a autenticidade de notificações recebidas de serviços externos.
- O login tem bloqueio temporário por par conta + origem: 5 falhas do mesmo e-mail no mesmo IP em 15 minutos travam novas tentativas até a falha mais antiga da janela expirar. O IP acumula 20 falhas de qualquer conta e a conta sozinha só bloqueia em 30 — um limite por conta seria um ataque barato, porque qualquer pessoa travaria o login de outra errando a senha cinco vezes. O recorte de tempo usa `NOW()` do banco, não o relógio do PHP — os dois podem estar em fusos diferentes. Um login bem-sucedido limpa as falhas da conta.
- E-mail inexistente e senha errada gastam o mesmo tempo: quando a conta não existe, o login confere a senha contra um hash Argon2id falso (`Password::DUMMY_HASH`) antes de responder. Sem isso, a resposta rápida denunciaria quem tem conta.
- O cadastro responde a mesma frase quando o e-mail ou o CPF já pertencem a uma conta ("Não foi possível criar a conta com estes dados. Se você já tem conta, entre ou recupere a senha."), sem dizer qual dos dois repetiu. Dez cadastros válidos por IP em uma hora são o limite; tentativa com campo inválido não gasta cota.
- Em produção, `APP_DEBUG` fica desligado e `zend.exception_ignore_args` entra ligado: argumentos de função (senha, token em memória) não aparecem no trace do log. Com `APP_DEBUG=true` o trace completo é gravado, o que serve só ao ambiente local.
- `.htaccess` na raiz do repositório nega todo acesso: o document root é `public/`, e se alguém apontar o site para a raiz por engano o Apache não serve `.env`, código, log nem upload.

### 9.1 Retenção de dados

O que a loja guarda, para quê e por quanto tempo. Tudo abaixo é o comportamento atual do código; prazos legais e a redação da política de privacidade ficam com a loja.

| Dado | Onde | Por quê | Saída |
|---|---|---|---|
| Nome, e-mail, CPF e telefone | `users` | Cadastro, login, nota e atendimento | CPF e telefone cifrados; excluir a conta anonimiza na hora |
| Endereços de entrega | `addresses` | Reuso no checkout | Apagados na exclusão da conta; cifrados |
| Pedidos, itens e histórico | `orders`, `order_items`, `order_events` | Registro comercial e fiscal | Mantidos; na exclusão da conta o cliente e o endereço são anonimizados, itens e valores permanecem |
| Senha | `users.password` | Login | Só o hash Argon2id; apagado na anonimização |
| Falhas de login | `login_attempts` | Bloqueio por tentativas | Apagadas automaticamente após 24 h |
| Cadastros por IP | `registration_attempts` | Limite do cadastro | Apagados automaticamente após 24 h |
| Links de redefinição | `password_resets` | Recuperação de senha | Token de uso único, vence em `PASSWORD_RESET_TTL_MINUTES` |
| Mensagens de contato e ideias | `contact_messages` | Atendimento | Ficam até a lixeira/exclusão manual no painel |
| Tokens do Melhor Envio | `settings` | Cotação de frete | Cifrados; desconectar apaga |
| Logs | `storage/logs/app.log` | Diagnóstico | Sem senha, token ou dado de cartão; rotação ainda pendente |
| Backups | `storage/backups/` | Recuperação do banco | Contêm os mesmos dados pessoais; retenção de 14 dias pelo script. Guardar fora do servidor ainda está pendente |

A exportação da LGPD entrega conta, endereços e pedidos em JSON, e a exclusão não apaga a linha do cliente: ela anonimiza, porque o pedido precisa continuar existindo como registro comercial.

## 10. Pagamentos e operações assíncronas

A integração de pagamento deve ser encapsulada em um serviço, sem acoplar regras do provedor aos controllers.

Regras mínimas:

- O estado do pedido deve ser controlado no backend.
- O retorno do navegador não comprova pagamento.
- A confirmação deve ocorrer por notificação validada do provedor ou consulta autenticada à API.
- Webhooks devem ser idempotentes.
- Registrar identificadores externos e eventos relevantes sem armazenar credenciais.
- Não duplicar pedidos ou baixas de estoque ao receber notificações repetidas.

### 10.1 Provedor e condições comerciais (Etapa 02)

O provedor escolhido é o **Mercado Pago**, por cobrir Pix e cartão de crédito na mesma conta e ter ambiente de testes (sandbox) com credenciais separadas. A integração planejada usa a Orders API: uma cobrança por pedido, cartão tokenizado no navegador do cliente (o número do cartão nunca chega ao servidor da loja), Pix com QR Code e validade de 30 minutos, webhooks autenticados (`x-signature` conferida com o segredo do aplicativo) e chave de idempotência em cada chamada, para que uma repetição de rede não crie duas cobranças. Homologação acontece no sandbox, com os mesmos testes antes da produção.

Nesta etapa nada disso está ligado: não há credenciais, chamadas HTTP, cobranças, novos estados de pedido, reserva de estoque nem desconto por modalidade gravado no pedido. O que existe é a configuração comercial que a vitrine anuncia, editável em `/admin/pagamentos` (capacidade `pagamentos.gerir`, só administrador).

As chaves ficam em `settings`, com padrão centralizado em `PaymentSettingsService::DEFAULTS` — instalação nova não precisa de migration nem de seed:

| Chave | Padrão | Efeito |
| --- | --- | --- |
| `payment_pix_enabled` | ligado | Anuncia (ou esconde) o desconto no Pix |
| `payment_pix_discount_percent` | `5` | Percentual do desconto, inteiro de 0 a 100 |
| `payment_card_enabled` | ligado | Anuncia (ou esconde) o parcelamento |
| `payment_max_installments` | `3` | Máximo de parcelas sem juros, de 1 a 12 |
| `payment_min_installment_cents` | `3000` | Parcela mínima em centavos |
| `payment_stack_pix_coupon` | ligado | Se o Pix pode acumular com cupom |

Provedor (Mercado Pago), moeda (BRL), validade do Pix (30 minutos) e ausência de boleto são fixos nesta etapa: aparecem na tela como leitura, sem edição.

Regras comerciais que valem agora e depois da integração:

- O desconto do Pix incide **só sobre os produtos**, em centavos inteiros, com arredondamento para o centavo mais próximo (`Price::discounted`).
- Com a acumulação ligada, o Pix incide **depois** do cupom; desligada, o checkout aplica um ou outro, nunca os dois.
- **Frete não recebe desconto**, nem do Pix nem do cupom.
- Mudar a configuração **não altera pedidos nem cobranças existentes**: o pedido guarda o que foi praticado no fechamento.
- O checkout financeiro futuro prende as condições ao retrato que o cliente confirmou (os mesmos valores de Pix/parcelas que ele viu).
- As condições autorizadas pelo Mercado Pago (parcelas e valor mínimo aceitos na conta) prevalecem como **limite operacional**: a loja não anuncia o que o provedor recusaria.

`Price` continua só matemática, sem banco: `CommercialTerms` resolve o que anunciar a partir de `PaymentSettingsService::current()`, cuja leitura é guardada em memória por requisição. Uma página com trinta produtos consulta `settings` uma vez, e uma modalidade desligada some da vitrine em vez de aparecer zerada. O parcelamento anunciado é o menor entre o máximo configurado e o que a parcela mínima permite; com uma parcela só, o anúncio some — pagar à vista continua valendo abaixo da parcela mínima, porque o limite é do anúncio, não da compra.

A gravação é atômica: o formulário é validado inteiro (percentual 0–100, parcelas 1–12, parcela mínima positiva até R$ 1.000.000,00, booleanos estritamente `0`/`1`, pelo menos uma modalidade ligada, arrays recusados) e as seis chaves entram numa única instrução dentro de uma transação. A leitura anterior acontece na mesma transação e com as linhas de `settings` bloqueadas (`SELECT ... FOR UPDATE`): as chaves ausentes são criadas com os padrões antes do bloqueio, então até a primeira configuração fica serializada — duas telas abertas numa instalação nova não gravam em paralelo. A auditoria `pagamentos.config` (autor, data e a descrição “Percentual do Pix: 5% → 10%” para cada campo alterado) é gravada **na mesma transação**, a partir dos valores que ela própria escreveu, sem releitura depois do commit; se a auditoria falhar, o rollback desfaz configuração e registro juntos. Mudanças que não cabem nos 255 caracteres da coluna viram registros separados, sem truncamento. O desconto do Pix é calculado em centavos inteiros, meio para cima, e a leitura do valor digitado também é inteira: mais de doze dígitos na parte em reais é recusado em vez de estourar a conversão. Salvar invalida a leitura da requisição, então a vitrine renova as condições na chamada seguinte e volta a uma leitura só por requisição.

### 10.2 Modelo financeiro e estados (Etapa 02)

A cobrança deixou de ser um rascunho: agora existe o domínio que as próximas etapas vão usar, sem gateway, sem webhook e sem alterar checkout, pedido, estoque ou cupom. Quatro tabelas novas e uma evolução incremental de `payments` (migrations `000041` a `000045`; nenhuma migration histórica foi alterada):

| Tabela | Papel | Ligações e chaves |
| --- | --- | --- |
| `payments` | A cobrança do pedido: provedor, modalidade, moeda, valor em centavos, parcelas, situação, identificador externo, vencimento, aprovação (`paid_at`) e o retrato comercial imutável em JSON | FK para `orders` com `ON DELETE RESTRICT`; única por `(provider, external_id)`; `approved_order_id` com índice único garante no máximo uma cobrança aprovada por pedido e continua preenchido depois do reembolso integral |
| `payment_attempts` | Cada tentativa da cobrança: situação, chave de idempotência, identificador do provedor, resultado sanitizado e erro | FK para `payments` com `RESTRICT`; chave de idempotência única; `(provider, provider_attempt_id)` único; valor positivo |
| `payment_transactions` | Histórico só de acréscimo: criação, transições, tentativas, aprovação e reembolsos, com valor, moeda, origem, autor e identificador externo | FKs para cobrança, tentativa e reembolso, todas `RESTRICT`; sem `updated_at` |
| `payment_refunds` | Reembolso total ou parcial: valor, situação, motivo, identificador externo e idempotência | FK para `payments` com `RESTRICT`; idempotência única; `(provider, external_id)` único; valor positivo |
| `payment_inconsistencies` | Divergências para conciliação: pagamento externo sem cobrança, valor/moeda diferentes, cobrança duplicada e aprovação após fechamento | FKs opcionais para pedido e cobrança, `RESTRICT`; única por `(provider, kind, external_id)` |

A FK de `payments` para `orders` deixou de ser `CASCADE`: apagar um pedido não apaga mais o histórico financeiro. Pagamentos legados são preservados na atualização — as colunas novas entram com padrão (`BRL`, uma parcela) e o retrato fica nulo até a primeira cobrança criada pelo domínio. Nenhuma cobrança, aprovação ou identificador é inventado retroativamente. Cobrança legada aprovada sem `approved_order_id` continua bloqueando nova cobrança pela situação; a coluna só é preenchida em aprovações feitas pelo domínio. Nenhuma migration adicional foi necessária: a proteção vem da situação (`aprovado`/`reembolsado`) e do índice único já criado.

**Responsabilidades.** `PaymentService` abre cobranças, inicia processamento, cria tentativas, aprova, recusa, expira e cancela; `PaymentRefundService` solicita, inicia processamento, confirma e recusa reembolsos; `PaymentRepository` e `PaymentRefundRepository` só fazem SQL; `PaymentState` centraliza a matriz de transições; `PaymentSnapshot` monta o retrato financeiro com `Price`, `CommercialTerms` e `PaymentSettingsService`; `PaymentMetadata` sanitiza resultado, notas e demais metadados. `OrderService` e `AdminController` não foram ampliados. Nada fala com o provedor e nenhum método altera o pedido.

**Situações da cobrança.** `pendente → processando → aprovado | incerto | recusado | expirado | cancelado`; `incerto → aprovado | recusado` (cancelamento ou expiração só local não libera cobrança incerta); `aprovado → reembolsado` (só no reembolso total). `recusado`, `expirado`, `cancelado` e `reembolsado` são finais. Reembolso parcial mantém a cobrança aprovada, e o reembolso integral mantém `approved_order_id` preenchido: o pedido não volta a aceitar cobrança automaticamente.

**Situações da tentativa.** `pendente → processando → aprovada | recusada | incerta | cancelada | expirada`; `incerta → aprovada | recusada`. Uma tentativa aberta (`pendente`, `processando` ou `incerta`) impede nova tentativa na mesma cobrança. Recusa de tentativa não cancela o pedido e, fora do caso incerto, deixa a cobrança pendente para nova tentativa; recusa que resolve incerteza fecha a cobrança como recusada.

**Situações do reembolso.** `pendente → processando → confirmado | recusado | cancelado`. A soma de pendentes, em processamento e confirmados nunca passa do valor aprovado; a cobrança só vira `reembolsado` quando o total confirmado alcança o valor aprovado. A confirmação exige valor, moeda e identificador externo informados pelo provedor: o valor local não substitui o externo, e valor ou moeda diferentes do solicitado são recusados e registrados com os dois números, inclusive em replay. A ocorrência usa o identificador externo recebido, então o mesmo evento repetido não abre outra. Confirmar de novo com o mesmo identificador e os mesmos valores é replay sem novo evento; identificador diferente numa confirmação já feita vira inconsistência e é recusado. O saldo aprovado é conferido antes da gravação, e a leitura do total confirmado usa `FOR UPDATE`, então duas confirmações parciais concorrentes que somam o valor aprovado produzem exatamente uma transição para `reembolsado`. Replay legítimo de aprovação depois do reembolso integral devolve o mesmo estado, sem evento novo e sem inconsistência; valor, moeda ou identificador divergentes continuam recusados e registrados.

**Compatibilidade com o pedido.** Nesta etapa a matriz é só de leitura: nenhuma transição financeira muda `orders`. Aprovar não marca o pedido como pago, não baixa estoque e não consome cupom; recusar não cancela o pedido; cancelar a cobrança não devolve estoque. Só pedido em `aguardando_pagamento` aceita cobrança nova ou tentativa nova; pedido pago, enviado, entregue ou cancelado é recusado. Aprovação tardia (cobrança já cancelada, expirada, recusada ou reembolsada), aprovação de pedido cancelado, cobrança duplicada, identificador já vinculado a outra cobrança, identificador diferente numa cobrança aprovada e valor ou moeda divergentes viram `payment_inconsistencies` para conciliação, sem apagar o registro externo, sem sobrescrever identificador e sem confirmar o pedido automaticamente. A ligação automática pedido ↔ cobrança, a reserva de estoque, o ciclo de cupom e a expiração agendada entram nas Etapas 03, 04 e 05.

**Integridade monetária.** O retrato guarda subtotal, desconto de cupom, desconto da modalidade, frete, total, modalidade, parcelas, moeda e as condições contratadas (Pix, cartão, máximo e mínimo de parcelas, acumulação, provedor e validade), todo em centavos inteiros. O Pix incide só sobre os produtos depois do cupom e nunca sobre o frete; com a acumulação desligada, cupom e Pix não se somam — o cupom prevalece e o desconto da modalidade fica zero, decisão comercial ainda em aberto. O total do retrato tem de ser exatamente o total do pedido: como o checkout atual não aplica desconto por modalidade, uma cobrança Pix com desconto sobre pedido sem esse desconto é recusada em vez de cobrar valor diferente. O retrato nunca é reescrito: mudar `/admin/pagamentos` afeta só cobranças novas.

**Concorrência e idempotência.** Toda escrita roda em transação e segue a mesma ordem de bloqueios: pedido → cobrança → tentativa/reembolso. Abrir cobrança trava o pedido e recusa pedido incompatível ou que já tenha cobrança pendente, processando, incerta, aprovada ou reembolsada. Abrir tentativa relê a situação do pedido, das outras cobranças e o vencimento. Iniciar processamento relê, sob bloqueio, a situação do pedido, o vencimento, as outras cobranças e a tentativa aberta; sem tentativa válida nada começa, cobrança incerta não é resolvida e uma tentativa pendente mais nova, numa cobrança que já processa, é promovida com evento próprio em vez de virar replay da anterior. Aprovar, recusar, expirar, cancelar, processar e reembolsar seguem a mesma ordem, então duas operações do mesmo pedido não leem estado parcial. As somas de reembolso usam leitura travada nas decisões. O índice único de aprovação e as chaves de idempotência fecham as corridas no banco. Repetir uma chamada idempotente devolve o registro existente sem novo evento; chave reutilizada com outros dados é recusada. Cobrança com resultado incerto bloqueia novas tentativas e novas cobranças do mesmo pedido até ser aprovada ou recusada de forma comprovada. O histórico entra na mesma transação: se a linha de `payment_transactions` falhar, cobrança, tentativa ou reembolso desfazem juntos.

**Metadados e segurança.** `PaymentMetadata` valida cada campo do `result` pela sua própria regra, não só pelo nome: código conhecido em `status`, `status_detail` e afins, inteiro em centavos, moeda de três letras, parcelas de 1 a 36, exatamente quatro dígitos em `last4`, data normalizada e identificador restrito. Valor fora da regra fica de fora; tipo inesperado é recusado. Identificadores externos vêm de campos específicos normalizados pelo futuro adaptador do gateway — `external_id`, `amount_cents`, `currency` e código da lista —, nunca do payload bruto. Mensagens do provedor não são gravadas nem usadas como nota administrativa: `reason`, `message` e `detail` só aceitam código, e o texto exibido é gerado internamente a partir dele (`messageFromCode`). Código do provedor só entra se estiver na lista explícita de códigos conhecidos; o resto vira `unknown`, e o valor recebido não aparece em `error_message`, no `result` nem no histórico. Motivo administrativo continua em campo separado (`adminNote`), com credenciais apagadas e PAN mascarado. Sequências de 13 a 19 dígitos não entram nem em campo permitido, nem como código, identificador ou valor. Chaves desconhecidas ou com nome sensível ficam fora do JSON. Valores de inconsistência fora do limite de `INT UNSIGNED` ou negativos são recusados antes da gravação, sem exceção de schema.

**Limites atuais.** Não há Mercado Pago, chamadas HTTP, credenciais, SDK, endpoints, webhooks, cron, expiração automática, reserva de estoque, alteração de cupom ou tela financeira. `PaymentService::expire()` e `startProcessing()` existem para ser chamados explicitamente; o agendamento fica para a Etapa 04. Pagamentos legados continuam apenas legíveis pelo domínio: não são convertidos, aprovados nem apagados.

## 11. Banco de dados

- Alterações de schema devem ser versionadas em migrations.
- Seeds devem conter apenas dados de desenvolvimento ou demonstração.
- Utilizar chaves estrangeiras e índices conforme as consultas e relações.
- Definir restrições para campos obrigatórios e valores únicos.
- Evitar exclusão física de registros que precisem permanecer para histórico ou auditoria.
- Não executar alterações manuais em produção sem registrar a migration correspondente.
- O diretório `database/migrations/` guarda um arquivo por mudança de schema, nomeado `AAAA_MM_DD_NNNNNN_descricao.php`. Cada arquivo devolve um `callable(PDO)` que executa o DDL.
- `php database/migrate.php` aplica as pendentes e registra o nome na tabela `migrations`; `php database/migrate.php --status` mostra o estado de cada arquivo. Atalhos: `composer db:migrate` e `composer db:seed`.
- `php database/seed.php` popula dados de demonstração (2 categorias, 8 estampas, 5 tamanhos por peça, estoque e imagem). Ele limpa as tabelas da vitrine antes de inserir e só roda com `APP_ENV=local` ou `development` — sem `APP_ENV` declarado, para. Não usa DDL: apaga e insere com o usuário da aplicação. `--database=NOME` aponta para outro banco (os testes usam `obsyrium_store_test`), com a mesma trava do restore: o nome precisa terminar em `_test`/`_restore`, salvo `--force`. Se houver pedidos apontando para o catálogo, o seed para com mensagem clara em vez de estourar uma chave estrangeira.
- `php database/backup.php` (ou `composer db:backup`) gera `storage/backups/<banco>_<data>.sql.gz` com `mysqldump`, usando o usuário de backup e entregando a senha por um arquivo temporário de permissão 600 (ela não passa pela linha de comando) e mantendo os 7 arquivos mais novos (`--keep=N` muda o limite, `--output=DIR` muda o destino). O arquivo de credenciais só leva `ssl=0` quando `DB_HOST` é `localhost`, `127.0.0.1` ou `::1`; para host remoto o cliente MariaDB negocia TLS normalmente. Se `BACKUP_REMOTE_COMMAND` estiver definida, roda o comando com `{file}` trocado pelo caminho do arquivo e sai com código 1 quando o envio falha — o backup local permanece.
- `php database/restore.php ARQUIVO.sql[.gz] [--database=NOME] [--force]` restaura um backup com o usuário de migrations e recusa o banco da loja — ou um nome que não termine em `_test`/`_restore` — sem `--force`, porque restaurar apaga as tabelas existentes. Ao final confere que o banco abre e conta as tabelas.
- **Rotina na VM**: o cron do `root` roda `php database/backup.php --keep=14` todos os dias às 3h15 e registra a saída em `storage/logs/backup.log`. Antes de uma migration, gere um backup à mão (`php database/backup.php`) e ensaie o restore num banco de ensaio.
- Tabelas atuais: `categories`, `products`, `product_variants`, `stock`, `stock_movements`, `product_images`, `users`, `addresses`, `carts`, `cart_items`, `login_attempts`, `admins`, `admin_audit_logs` e `migrations`.
- `admins.role` guarda o papel (`admin` ou `operador`); contas anteriores à migration `000035` ficaram como `admin`. `admin_audit_logs` é só de acréscimo: autor (id e e-mail copiado), ação, alvo, descrição, IP e horário.
- `carts` guarda um carrinho aberto por cliente (chave única em `user_id`) e `cart_items` um item por variação, com a quantidade. O preço não é copiado para o carrinho: o total é sempre lido de `products.price_cents`, e é o pedido que guarda o preço praticado no fechamento.
- `login_attempts` guarda só as falhas de login: o e-mail entra como índice cego (HMAC) e o IP em texto puro, porque é a chave do bloqueio por origem. Registros com mais de 24 horas são apagados a cada nova falha.
- `registration_attempts` guarda só o IP e o momento dos cadastros que passaram da validação dos campos — nenhum dado do formulário —, para o limite de dez por hora. Linhas com mais de 24 horas são apagadas a cada novo cadastro.
- Em `users`, o CPF e o telefone são gravados cifrados (`cpf_encrypted`, `phone_encrypted`) e o CPF tem um índice cego único (`cpf_index`) para a regra de unicidade e para busca. A conferência dos dígitos verificadores é feita em `App\Support\Cpf`, antes de cifrar — o banco não tem como validar o formato. `password` guarda apenas o hash de `password_hash()` com Argon2id. O e-mail é único e comparado sem diferenciar maiúsculas.
- `addresses` guarda os endereços de entrega do cliente para reuso: rua, número, complemento, bairro, cidade e destinatário cifrados; CEP e UF em texto puro porque alimentam o cálculo de frete; `is_default` marca o endereço preferido e `deleted_at` permite remover sem perder histórico.
- Preços ficam em centavos (`price_cents`, `compare_price_cents`) para não depender de arredondamento de `float`. O estoque é por variação de tamanho e `stock.reserved` guarda unidades presas em carrinho/checkout.

## 12. Testes e validação

Antes de concluir uma alteração:

1. Executar verificações de sintaxe PHP nos arquivos modificados.
2. Executar os testes automatizados com `composer test`.
3. Validar os fluxos afetados manualmente.
4. Verificar logs e erros de console do navegador.
5. Confirmar que nenhuma credencial ou arquivo local foi incluído no commit.

A suíte cobre autenticação, autorização, cálculo de valores, estoque, pedidos, e-mails transacionais, catálogo, painel e conteúdo; o detalhe está na seção 41.

## 13. Deploy

- O document root do servidor web deve apontar exclusivamente para `public/`.
- Arquivos `.env`, código-fonte, logs e diretórios internos não devem ser acessíveis diretamente pela web.
- Utilizar usuário de sistema dedicado para a aplicação.
- Conceder permissões mínimas necessárias — o banco segue a mesma ideia, com um usuário por papel (§5.2).
- Manter `APP_DEBUG` desligado em produção: com ele desligado, o trace do log não carrega argumentos de função (`zend.exception_ignore_args`). Com `APP_ENV=production`, um `APP_DEBUG=true` esquecido é ignorado pelo front controller.
- As fotos enviadas pelo painel ficam em `public/uploads/` e **não estão no Git** (o `.gitignore` da pasta ignora tudo). O banco guarda só o caminho: se o arquivo sumir, a linha continua e a loja responde 404 na imagem, sem nenhum erro no PHP. Nunca rode `git clean -fdx`, `rsync --delete` nem apague `public/uploads` durante uma atualização. O diretório precisa pertencer ao usuário do Apache (`www-data`, permissão `775`), senão o envio de foto falha em silêncio no painel.
- Manter `AllowOverride` restrito ao `public/`: o `.htaccess` de roteamento só é necessário ali; nas demais pastas, `AllowOverride None` evita que um arquivo enviado passe a valer como configuração.
- Não executar migrations destrutivas sem backup e plano de reversão.

### 13.1 Passo a passo do deploy

```bash
cd /var/www/html/obsyrium-store

# 1. Backup antes de tudo: é o ponto de volta se a migration der errado.
php database/backup.php --keep=14

# 2. Código na versão publicada.
git fetch --tags
git checkout <tag-ou-commit>
composer install --no-dev --optimize-autoloader

# 3. Ambiente (primeira vez ou quando o modelo mudar). Precisa terminar
#    com "Ambiente pronto para produção".
php bin/check-env.php

# 4. Schema, com o usuário de migrations (DB_MIGRATION_USERNAME).
php database/migrate.php --status
php database/migrate.php

# 5. Recarregar o PHP: com mod_php, o processo guarda o código antigo em cache.
systemctl reload apache2

# 6. Fumaça: home 200, login do cliente, painel e um pedido de teste.
```

A VM atual não tem `curl`: use o navegador ou `php -r 'echo file_get_contents("http://127.0.0.1/");'` para a fumaça. O deploy do código nesta VM é feito por `tar` por SSH; o CI do GitHub (`.github/workflows/ci.yml`) só verifica o código, não publica. O procedimento acima é o mesmo, com o passo 2 trocado por `git pull`/`checkout` no servidor.

### 13.2 Rollback

**Só código** (a migration aplicada não atrapalha a versão anterior):

```bash
git checkout <commit-anterior>
composer install --no-dev --optimize-autoloader
systemctl reload apache2
```

As migrations não têm `down`. Reverter schema é restaurar dados, então trate como último recurso:

```bash
# 1. Ensaie num banco descartável, criado para isso:
mysql -e 'CREATE DATABASE IF NOT EXISTS obsyrium_store_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
mysql -e "GRANT ALL ON obsyrium_store_restore.* TO 'obsyrium_migrator'@'localhost'"
php database/restore.php storage/backups/obsyrium_store_<data>.sql.gz --database=obsyrium_store_restore

# 2. Conferido o ensaio, restaure o banco da loja (o --force é a confirmação):
php database/restore.php storage/backups/obsyrium_store_<data>.sql.gz --force
```

Restaurar perde tudo o que entrou depois do backup (pedidos, cadastros): prefira voltar o código e deixar o schema como está quando a versão antiga ainda funciona com ele.

### 13.3 Rotação de logs

O arquivo `deploy/logrotate.d/obsyrium` roda diariamente, guarda 14 rotações e comprime, usando `copytruncate` porque o PHP mantém o descritor aberto:

```bash
install -m 644 deploy/logrotate.d/obsyrium /etc/logrotate.d/obsyrium
logrotate -d /etc/logrotate.d/obsyrium   # simulação
logrotate -f /etc/logrotate.d/obsyrium   # força uma rotação, para conferir
```

### 13.4 Backup fora do servidor

O backup local não protege contra a perda da VM. `database/backup.php` chama `BACKUP_REMOTE_COMMAND` depois de gravar, com `{file}` trocado pelo caminho do arquivo:

```dotenv
# rclone com um remoto S3 já configurado em /root/.config/rclone/rclone.conf
BACKUP_REMOTE_COMMAND=rclone copy {file} obsyrium-backup:obsyrium-store/backups/
```

O envio roda no mesmo cron das 3h15. Falha de envio sai com código 1 e aparece no `storage/logs/backup.log`; o arquivo local continua onde estava. Enquanto `BACKUP_REMOTE_COMMAND` estiver vazia, `bin/check-env.php` mostra um aviso — não uma falha.

## 14. Integrações

Cada integração tem configuração própria, tratamento de falhas, logs sem dados sensíveis e testes isolados.

| Integração | Estado | Como funciona hoje |
|---|---|---|
| Frete (Melhor Envio) | Implementada | OAuth pelo painel, cotação por CEP com peso e medidas e desconexão. Sem conta conectada ou sem resposta da API, a loja cai na tabela por estado (`ShippingService`). |
| E-mail (SMTP) | Implementada | PHPMailer com a conta do `.env`; seis avisos transacionais (conta criada, pedido recebido, pago, enviado, cancelado e entregue) e o link de redefinição de senha, enviados depois da resposta (`AfterResponse`). |
| Pagamento | Domínio pronto, gateway pendente (Etapas 03/04) | O pedido nasce `aguardando_pagamento` e o modelo de cobranças, tentativas, transações, reembolsos e inconsistências existe (seção 10.2), sem chamadas ao provedor. Nenhuma cobrança é feita pelo site hoje. |

## 15. Documentação complementar

- [`AGENTS.md`](./AGENTS.md): instruções para agentes de desenvolvimento.
- `roadmap.md` (fora do repositório): planejamento por fases, com o que está concluído e o que falta.
- Seção [2.1](#21-versões-instaladas-no-ambiente-de-desenvolvimento): versões instaladas no ambiente de desenvolvimento.
- Seções [5.1](#51-servidor-web-neste-ambiente), [5.2](#52-banco-de-dados-neste-ambiente) e [5.3](#53-proxy): configuração atual da VM (servidor web, banco e ausência de proxy).

## 16. Identidade visual e componentes base

Estilos em `public/assets/css/`, carregados nesta ordem: `tokens.css` (variáveis), `base.css` (reset, tipografia e utilitários) e `components.css` (componentes). Nenhum framework CSS é utilizado.

### 16.1 Emblema e paleta

A identidade parte do emblema da marca: disco escuro com textura de mármore e uma estrela facetada em dourado bronze. A paleta foi extraída do próprio arquivo do logo.

- Acento único: `--color-accent: #c9a063`, com `--color-accent-hover` (#e3bc84), `--color-accent-active` (#a8844c) e `--color-accent-strong` (#8a6a3a) tirados dos realces e sombras do emblema. Gradiente opcional em `--gradient-accent`.
- O acento é reservado para ação, preço em destaque, foco e estado selecionado — nunca para grandes áreas de fundo.
- Pretos quentes: `--color-bg` (#080707), `--color-bg-alt` (#0e0c0b), `--color-surface` (#141110), `--color-surface-raised` (#1d1917); bordas `--color-border` e `--color-border-strong`.
- Textos: `--color-text` (#f2ece3), `--color-text-muted` (#a89b8b) e `--color-text-subtle` (#7a6f63).
- Semânticas: `--color-danger`, `--color-success`, `--color-warning`.

Arquivos do logo em `public/assets/images/`: `logo-512.png` e `logo-128.png`, ambos derivados do arquivo original de 1254×1254, que permanece fora do repositório. Cabeçalho usa a versão de 128px; o emblema grande usa a de 512px.

O favicon saiu do mesmo emblema: `public/favicon.ico` (16, 32 e 48px embutidos), `public/assets/images/favicon-16.png`, `favicon-32.png`, `favicon-48.png` e `apple-touch-icon.png` (180px, com fundo `--color-bg` para o iOS não pintar a transparência de preto). As tags `icon` e `apple-touch-icon` entram no `<head>` dos layouts do site e do painel.

### 16.2 Tipografia

- `--font-display`: display lapidada em caixa alta com tracking largo — `Cinzel`, `Trajan Pro`, `Cormorant Garamond`, `Playfair Display`, `Bodoni MT`, `Georgia`. Usada em títulos e no seletor de tamanho.
- `--font-display-condensed`: `Oswald`, `Archivo Narrow`, `Roboto Condensed`, `Arial Narrow`, `Impact` — reservada para manchetes de impacto (drop, campanha).
- `--font-body`: sans neutra — `Inter`, `Segoe UI`, `system-ui`. Usada em texto corrido, preço e nome do produto.
- Escala de `--font-size-xs` a `--font-size-3xl`, com `clamp()` nos tamanhos maiores.
- **Nenhuma fonte web é carregada ainda**: vale a primeira fonte instalada na pilha do sistema. Para fixar a display lapidada em qualquer dispositivo, o arquivo da fonte precisa ser hospedado e declarado com `@font-face`.

### 16.3 Espaçamento, raios e movimento

- Escala de espaçamento com base 4px: `--space-1` (0.25rem) a `--space-10` (5rem).
- Raios: `--radius-xs`, `--radius-sm`, `--radius-md`, `--radius-lg`, `--radius-pill`.
- Movimento: `--duration-fast`, `--duration-base` e `--ease-standard`; `prefers-reduced-motion` desativa transições.
- Acessibilidade: `--target-min: 44px` para alvos de toque e anel de foco em `--focus-ring-width`, `--focus-ring-offset` e `--focus-ring-color`.

### 16.4 Componentes

- **Seletor de tamanho** (`.size-picker`): `fieldset` + `legend` + `input[type="radio"]` visualmente oculto com `label.size-option` associado. Selecionado usa fundo de acento, esgotado usa `input:disabled` com texto riscado, e o foco aparece em `:focus-visible`. Não usar `<select>` para tamanho.
- **Card de produto** (`.product-card`, dentro de `.product-grid`): mídia com proporção 3:4, selos em `.product-card__badges`, título, metadados, preço com valor antigo/atual e notas de Pix/parcelas. Variante `.product-card--sold-out`.
- **Faixa de confiança** (`.trust-bar`): grade responsiva de itens com ícone SVG inline herdando `currentColor`, rótulo e texto de apoio.

## 17. Layout da home

A estrutura da página inicial segue a da referência Crown Training — a referência é de **layout** (seções, ordem e hierarquia), não de design. Cores, tipografia e ornamentos continuam os da identidade descrita na seção 16.

### 17.1 Ordem das seções

1. **Cabeçalho** (`.site-header`): barra em largura total (sem `.container`), com margem lateral de `--gutter`, em três colunas — emblema e nome "Obsyrium" à esquerda, menu (Lançamentos, Catálogo, Sobre e Contato) centralizado e busca, conta e carrinho à direita.
2. **Hero** (`.hero`): faixa horizontal alta, com `scroll-snap` e marcadores (`.hero__dot`) que ancoram em cada slide. Cada slide é uma foto enviada no painel (**Página inicial**), com texto opcional sobre um véu escuro; sem nenhuma foto publicada, a loja mostra os dois destaques de texto padrão. Sem JavaScript.
3. **Vitrine "Lançamentos"** (`.section` + `.product-grid`): oito cards com selo, cor, preço, valor no Pix e parcelamento, seguidos da `.pagination`.
4. **Bloco de conteúdo** (`.section--alt` + `.content-block`): H2 e dois parágrafos institucionais.
5. **Tem alguma ideia?** (`.idea`): título, texto de apoio e formulário (nome, telefone, e-mail opcional e a estampa desejada) que grava a ideia na caixa de mensagens do painel, marcada como "Ideia de estampa".
6. **Rodapé** (`.site-footer`): colunas de políticas, atendimento, redes sociais e formas de pagamento, mais a linha legal.

### 17.2 Arquivos

- `resources/views/layouts/site.php`: documento HTML e `<head>` com os quatro CSS na ordem `tokens` → `base` → `components` → `layout`; inclui o cabeçalho, o `<main id="conteudo">` com a view de conteúdo e o rodapé.
- `resources/views/partials/header.php`: cabeçalho com marca, menu e ações. Links de categoria e botões de ação ainda apontam para `#`.
- `resources/views/partials/footer.php`: colunas do rodapé e linha legal.
- `resources/views/home/index.php`: hero, vitrine, bloco de conteúdo e o formulário "Tem alguma ideia?". A vitrine recebe do `HomeController` os cards já formatados; os produtos saem do banco por `App\Repositories\ProductRepository` (o seed cria 8 de demonstração). O hero recebe de `App\Services\HomeHeroService` as fotos e os textos salvos no painel.
- `public/assets/css/layout.css`: cabeçalho, navegação, hero, seções, paginação, ideia de estampa, rodapé e `.skip-link`.
- `public/assets/css/animations.css`: camada de movimento (entradas ao rolar, hover e transições).
- `public/assets/js/site.js`: menu do celular, sombra do cabeçalho, entradas ao rolar e o comportamento do catálogo, sem dependências.
- **Cache**: os dois layouts (`site.php` e `admin.php`) montam cada `<link>` e `<script>` com `?v=<filemtime>`. Mudou o arquivo, muda a URL e o navegador busca a versão nova na hora — sem isso, CSS e JS ficavam presos no cache heurístico do Apache por vários minutos.

Cabeçalho e rodapé são reaproveitados por qualquer página renderizada pelo layout `site`.

### 17.3 Regras de manutenção

- O JavaScript do site é `public/assets/js/site.js`: menu do celular, sombra do cabeçalho e revelação dos blocos. Hero e estados continuam resolvidos em CSS; sem JavaScript o menu aparece em duas linhas e nada é escondido.
- Toda classe nova parte de `tokens.css`; cor e espaçamento fixos não entram nos componentes.
- `HomeController::index()` define `$title`, `$content` e inclui `layouts/site.php`. Novas páginas repetem esse contrato em vez de duplicar o HTML do documento.
- O formulário "Tem alguma ideia?" posta em `/ideia` (`HomeController::requestIdea()`), que valida CSRF, chama `ContactService::send()` com a origem `ideia` e volta para `/#ideia` com 303. Com erro, a home é renderizada de novo (422) preenchida.
- Um único `<h1>` por página (o do primeiro slide do hero); as seções usam `<h2>`.

### 17.4 Telas pequenas

O ajuste responsivo vive em `layout.css` e `components.css`, em duas faixas — `max-width: 60em` (tablet e celular) e `max-width: 40em` (celular) — mais um refinamento em `max-width: 26em` para telas estreitas.

- **Cabeçalho**: uma linha com marca, ações e o menu recolhido no hamburger (`.nav-toggle`, 44px, com `aria-expanded` e `aria-controls`). O painel abre logo abaixo do cabeçalho, em lista vertical com 44px por item, e fecha com Escape, clique fora ou escolha de um item — o ícone vira X. Sem JavaScript, o menu volta ao formato de duas linhas em faixa rolável (`justify-content: safe center`). `--header-height` no celular é 4rem e `html { scroll-padding-block-start }` usa o token, então âncoras como `#lancamentos` não ficam sob o cabeçalho fixo.
- **Hero**: os slides de texto ficam sem altura mínima no celular (as fotos do topo mantêm `clamp(22rem, 58vw, 42rem)`), título em `clamp(1.75rem, 7vw, 2.25rem)`, botões empilhados com 100% de largura e marcadores com área de toque de 44px — o ponto visual é desenhado em `.hero__dot::after`. A faixa usa `scroll-behavior: smooth` (desligado por `prefers-reduced-motion`) e `overscroll-behavior-x: contain`. No desktop, a foto do topo ocupa `clamp(22rem, 58vw, 42rem)` na vertical e o slide de texto, `clamp(22rem, 52vw, 34rem)`.
- **Vitrine**: duas colunas com card compacto (título 0.875rem, preço em coluna, selos menores). O card inteiro é área de toque: o link do título se estende por `::after` com `inset: 0`.
- **Tem alguma ideia?**: o formulário vira uma coluna única com 100% de largura, campos com 3rem de altura mínima e botão de largura total.
- **Rodapé**: duas colunas de links no celular, com marca e formas de pagamento ocupando a linha inteira; cada link tem 44px de altura.
- **Toque e rolagem**: todo alvo usa `--target-min` (44px); `body` recebe `overflow-x: clip` para nenhum elemento gerar rolagem horizontal; `-webkit-tap-highlight-color: transparent` remove o realce azul do toque; o efeito de zoom do card só existe em `@media (hover: hover)`.

### 17.5 Movimento

A camada de animação fica em `public/assets/css/animations.css`, carregada por último, e em `public/assets/js/site.js`.

- **Entrada ao rolar**: blocos com `data-reveal` sobem 1.25rem e aparecem em 600ms; `data-reveal-stagger` aplica o mesmo aos filhos em cascata de 70ms. A vitrine escalona por linha (`4n+2`, `4n+3`, `4n+4`). Quem dispara é um `IntersectionObserver` que adiciona `.is-visible` uma única vez e para de observar o elemento.
- **Sem JavaScript nada fica escondido**: os estados iniciais dependem de `html.js`, marcado por script inline no `<head>`. Se `site.js` não carregar, um fallback no evento `load` remove a classe e o conteúdo aparece estático.
- **Cabeçalho**: ganha sombra e fundo mais opaco ao sair do topo (`.is-scrolled`). No celular o painel do menu entra com `menu-panel-in` e os itens em cascata de 40ms.
- **Microinterações**: sublinhado que cresce no menu (desktop), botões com elevação no hover e afundamento no toque, cards com `translateY(-4px)` e sombra (só em `hover: hover`), imagem com zoom de 500ms, foco dos campos do formulário de ideia com halo dourado e brilho do hero pulsando em 9s.
- **Rolagem suave**: `html { scroll-behavior: smooth }` para as âncoras internas.
- Tudo respeita `prefers-reduced-motion`: o bloco em `base.css` zera as durações e desliga a pulsação do hero.

## 18. Página do produto

Rota `GET /produto/{slug}`, atendida por `App\Controllers\ProductController::show`. Slug inexistente ou produto com `is_active = 0` devolve 404.

- O `Router` entende segmentos entre chaves: o caminho é convertido em regex ancorada e os valores capturados chegam ao handler como array nomeado (`['slug' => '...']`).
- Os dados vêm de `App\Repositories\ProductRepository`: `findBySlug()` (produto + categoria), `images()` (galeria na ordem de `position`) e `variantsWithStock()` (tamanhos com a quantidade de cada um, de PP a XG).
- A view `resources/views/product/show.php` apenas apresenta: o controller resolve preço, valor no Pix, parcelas, desconto e o estado do estoque (`in`, `low`, `out`).
- Tamanho sem estoque é renderizado com `disabled`, e a folha de estilo risca a opção por `.size-option__input:disabled + .size-option`. É o mesmo componente `.size-picker` usado na home.
- A galeria mostra a primeira foto de `position` e, quando há mais de uma, uma lista de miniaturas. Cada miniatura é um `<button>` com `data-gallery-src`/`data-gallery-alt`; o `site.js` troca a foto grande (e o `alt`) no clique ou pelo teclado, marcando a escolhida com `aria-pressed="true"`. Sem JavaScript a galeria fica na primeira foto.
- **Zoom**: o botão da lupa (ou o clique na própria foto) abre a imagem ampliada num `<dialog>` com fundo escuro, fechado pelo ×, pelo Esc ou por um clique no fundo, e o foco volta para o botão ao terminar. O `<dialog>` só é usado quando `showModal` existe.
- **Arrastar no celular**: `touchstart`/`touchend` na foto grande trocam para a anterior ou a seguinte quando o movimento passa de 45 px e é mais horizontal que vertical, para não atrapalhar a rolagem da página. A troca não dá a volta na lista e é anunciada por uma região `role="status"` (`.visually-hidden`): "Foto 2 de 4".
- O estilo fica em `public/assets/css/product.css`, carregado junto das demais folhas no layout.
- O botão de compra segue desabilitado até o carrinho existir; a dica abaixo dele informa isso ao visitante.
- **Sugestões no fim da página**: `ProductRepository::related()` monta até quatro cards para o produto aberto. Primeiro as **outras cores da mesma estampa** — como não existe tabela de estampa, a convenção é o mesmo `name` com `color` diferente — e depois os lançamentos da mesma categoria, para completar as vagas, sem repetir o produto aberto nem o que já apareceu. A view desenha "Outras cores desta estampa" e "Você também pode gostar" reusando o partial `partials/product-card.php`; seção sem item não aparece.
- **Guia de medidas**: abaixo do seletor de tamanho, o link "Guia de medidas" abre uma janela com a tabela de tamanhos (largura e comprimento em cm). Os dados vêm de `size_guides`, pelo `SizeGuideService::visible()`, e a janela só é renderizada quando pelo menos um tamanho tem medida — guia vazio não aparece na loja. Fecha pelo ×, pelo Esc e pelo clique no fundo, devolvendo o foco ao link.
- **Consultar frete**: abaixo dos tamanhos, o `<details>` de "Consultar frete" abre um campo de CEP; o formulário volta para `/produto/{slug}?cep=...` e o controller cota uma peça com a embalagem padrão de **26 × 8 × 36 cm e 1 kg** (`ProductController::PACKAGE_*`), listando transportadora, prazo e preço. O bloco fica aberto quando há CEP na URL, o CEP inválido mostra aviso e, sem cotação, cai na tabela por estado — o mesmo `ShippingService::optionsForCep()` do carrinho. As medidas por peça entram em `MelhorEnvioService::productLine()` quando o item traz `width`/`height`/`length`.
- Os cards da vitrine (`HomeController::toCard`) apontam para `/produto/{slug}`.

## 19. Cadastro e login

| Rota | Método | Ação |
|---|---|---|
| `/cadastro` | GET | Formulário de cadastro |
| `/cadastro` | POST | Cria a conta e já abre a sessão |
| `/login` | GET | Formulário de login |
| `/login` | POST | Autentica e abre a sessão |
| `/logout` | POST | Encerra a sessão |

- `App\Controllers\AuthController` é fino: valida CSRF, chama `App\Services\AuthService` e renderiza. A regra fica no serviço, o acesso ao banco em `App\Repositories\UserRepository`.
- Cadastro exige nome, CPF válido, telefone com DDD, e-mail, senha de 8+ caracteres, confirmação e aceite dos termos. O aceite é gravado em `terms_accepted_at`. E-mail ou CPF já cadastrado recebem a mesma frase genérica, sem dizer qual dos dois repetiu, e cada IP tem dez cadastros válidos por hora (`RegistrationThrottle`).
- CPF e telefone são normalizados (só dígitos) e cifrados antes de ir para o banco; o CPF ganha um índice cego para a regra de unicidade.
- No formulário, os dois campos têm máscara aplicada por `site.js` enquanto a pessoa digita: `data-cpf-mask` mostra `000.000.000-00` e `data-phone-mask` monta `(11) 99999-9999`. Os separadores são só enfeite — o valor formatado vai no POST e o servidor fica com os dígitos.
- Login compara a senha com `password_verify` e reaproveita `password_needs_rehash` para atualizar o hash Argon2id quando necessário. Mensagem de erro é sempre "E-mail ou senha inválidos." — não revela se o e-mail existe. Quando ele não existe, a senha é conferida contra `Password::DUMMY_HASH` para a resposta gastar o mesmo tempo.
- `App\Support\Session` cuida do cookie (`HttpOnly`, `SameSite=Lax`, `Secure` sob HTTPS, prefixo `__Host-` sob HTTPS), liga `session.use_strict_mode` e regenera o identificador no login. A sessão morre depois de 2 h sem uso ou 12 h de vida, e o relógio reinicia no login. Contas com `is_active = 0` ou `deleted_at` preenchido não entram.
- **Middleware central de autenticação**: `App\Middleware\AuthenticationMiddleware` roda no front controller (`public/index.php`), depois de `Session::start()` e antes do router. Ele lê `user_id` e `admin_id` da sessão, relê as duas contas no banco e encerra a sessão do lado que não vale mais — cliente inexistente, `is_active = 0` ou `deleted_at` preenchido, administrador inexistente ou inativo. O resultado fica em `App\Support\Auth`, e é de lá que `AuthService::currentUser()`, `AdminAuthService::currentAdmin()` e as guardas de `AccountController` e `AdminController` leem, sem consultar o banco de novo. Sem sessão aberta, o middleware não abre conexão nem faz consulta. Assim, desativar uma conta ou excluí-la no painel derruba o acesso na requisição seguinte, mesmo com o cookie antigo.
- O token CSRF é trocado no login (`Csrf::rotate()` dentro de `Session::login`): um token obtido no formulário de login não vale para o logout depois de autenticado.
- `App\Services\LoginThrottle` aplica o bloqueio: 5 falhas por par conta + IP, 20 por IP e 30 por conta, janela de 15 minutos, chaveada pelo índice cego do e-mail e pelo IP de origem.
- `App\Services\RegistrationThrottle` limita o cadastro a dez tentativas válidas por IP em uma hora; a resposta não distingue e-mail ou CPF já existentes.
- O cabeçalho mostra "entrar" para visitante e um botão de sair (POST com CSRF) para quem está conectado. Mensagens de retorno usam flash e aparecem no topo do conteúdo.
- Estilo em `public/assets/css/auth.css` (card, campos, erros) e a mensagem flash em `layout.css`.
- **Porta do checkout**: `/login?compra=1` renderiza `resources/views/auth/checkout-gate.php` — o título "Para prosseguir com a compra você deve fazer o login ou cadastrar-se" e dois cards lado a lado (login e cadastro), sem aviso de erro. Os dois formulários postam em `/login?compra=1` e `/cadastro?compra=1`; `AuthController::compraPedida()` lê a flag e, depois de autenticar ou criar a conta, manda direto para `/checkout`.
- **Layout da porta**: os dois cards seguem o padrão de `/login` e `/cadastro`, inclusive o botão do Google (o partial `partials/social-login.php` aceita `$socialSuffix` para não repetir ids e `$socialCompact`, usado aqui, que encurta o rótulo para “Google” e troca a frase “Login social em breve” por um selo “Em breve” no botão). O cabeçalho tem o rótulo pequeno "Finalizar compra" (sans, caixa alta) e, abaixo, o convite em serifada na caixa mista, com 24px de respiro no topo e 24px até os cards. O cadastro abre recolhido, mostrando só o nome, os termos e o botão: ao focar o nome os demais campos entram com transição de `max-height` (`.auth-gate__more`, controlado por `site.js`, com `inert` enquanto estão escondidos) e um clique fora do card volta a recolher se esses campos estiverem vazios. Recolhido, o card de cadastro fica com a mesma altura do card de entrar. O container fica em `max-width: 64rem`, com 32px entre os cards e 32px de padding interno; o card de entrar fica na própria altura (`align-self: start`), sem área vazia sobrando, e o de cadastro mantém a altura do conteúdo. Em telas largas os dois cards têm a mesma largura (duas colunas iguais) e os campos do cadastro se dividem em duas colunas — nome, e-mail, termos e o botão ocupam a linha inteira; CPF/telefone e senha/confirmação ficam lado a lado. Todos os inputs têm 44px de altura, o cadastro tem borda dourada sutil e, abaixo de 900px, os cards empilham centrados com `max-width: 30rem`.

- As telas de login e cadastro mostram o botão “Continuar com Google” (`resources/views/partials/social-login.php`). Ele vira link de verdade quando `GOOGLE_CLIENT_ID` e `GOOGLE_CLIENT_SECRET` estão configurados (seção 47); sem eles fica desabilitado com o aviso “Login social em breve”. O Google é o único provedor social — o botão da Apple foi retirado por não ter integração. As três telas (`/login`, `/cadastro` e a porta do checkout) usam o mesmo padrão de 44px nos botões sociais, nos inputs e no foco dourado, além dos mesmos placeholders (`.auth .field__input` e `.auth .auth__social-button` em `auth.css`).

## 20. Carrinho

O login só é exigido na hora da compra: o visitante monta o carrinho sem conta. Para ele o carrinho fica na sessão do navegador (`$_SESSION['guest_cart']`, `SessionCartStorage`); para o cliente autenticado fica no banco (`carts`, chave única em `user_id`, e um item por variação em `cart_items`, `DatabaseCartStorage`). As duas implementações seguem a interface `App\Services\CartStorage`; as regras ficam em `CartService` e valem para as duas.

| Rota | Ação |
| --- | --- |
| `GET /carrinho` | página do carrinho com os itens, quantidade editável e remoção |
| `POST /carrinho/adicionar` | soma a quantidade ao item (`variant_id`, `quantity`, com `slug` opcional) |
| `POST /carrinho/atualizar` | define a quantidade absoluta do item |
| `POST /carrinho/remover` | apaga o item |
| `GET /checkout` | inicia a finalização da compra (visitante vai para `/login`) |

- Toda escrita exige token CSRF, responde `303` e volta para `/produto/{slug}` quando o formulário manda o slug (sem slug, vai para `/carrinho`). O cabeçalho `Referer` não é usado.
- Regras em `App\Services\CartService`: no máximo **5 unidades** do mesmo item e nunca acima do estoque disponível (`stock.quantity - stock.reserved`).
- A conferência do estoque roda dentro de uma transação, com a linha do estoque travada por `SELECT ... FOR UPDATE`, para que dois envios simultâneos não passem os dois pela mesma validação.
- O preço não é guardado no carrinho: cada item mostra o preço atual de `products.price_cents` e o total é somado nas views (preço × quantidade de cada linha). Frete e checkout também são itens futuros.
- `resources/views/cart/index.php` monta a página com imagem, tamanho, preço, campo de quantidade (máximo `CartService::MAX_PER_ITEM`) e botão de remover — cada ação tem o próprio formulário e token CSRF. A quantidade não tem botão de enviar: o `site.js` manda o formulário sozinho no evento `change` do campo e atualiza contador, lista, totais e a própria página com a resposta, sem recarregar. Sem itens, mostra o estado vazio com link para a vitrine. O estilo fica em `public/assets/css/cart.css`.
- O ícone do carrinho no cabeçalho mostra a soma das quantidades de quem está navegando, vinda de `CartService::itemsForDisplay()` (sessão para visitante, banco para cliente). No computador ele abre a gaveta lateral (`resources/views/partials/cart-drawer.php`, estilo em `cart.css`, comportamento em `site.js`); no celular o mesmo link navega para `/carrinho`. A gaveta lista os itens, permite remover (o formulário manda `voltar` com o caminho atual, aceito só se for `/`, `/carrinho` ou `/produto/{slug}`) e traz “Finalizar compra” e “Ver carrinho completo”. Sem JavaScript a gaveta não aparece e o link continua funcionando.
- Ao entrar ou se cadastrar, `CartService::mergeGuestCart()` soma o carrinho da sessão ao do banco (respeitando o limite de 5 e o estoque disponível) e esvazia a sessão; quem já tinha itens no banco recebe a soma. O logout limpa a sessão e preserva o carrinho do banco.
- Produto inativo, variação inexistente, quantidade zero, item fora do carrinho e estoque insuficiente são recusados com mensagem, sem gravar nada.
- Adicionar ao carrinho devolve o cliente à página em que ele estava antes de abrir o produto, para seguir comprando: `App\Support\Navegacao` guarda na sessão a última página visitada (`/`, `/carrinho` ou `/produto/{slug}`) e o formulário do produto manda o campo `voltar`. Sem histórico, a volta é a home, e o controller só aceita os caminhos dessa lista.
- A confirmação de item adicionado é um pop-up (`.cart-toast`, em `cart.css`) ancorado no ícone do carrinho, não uma faixa no topo: traz ícone de confirmado, o texto e o atalho “Ver carrinho”, e fecha sozinho em 6 segundos ou pelo botão (comportamento em `site.js`). O layout deixa de desenhar a faixa quando o tipo da mensagem é `cart`. Remover um item na página `/carrinho` usa o mesmo pop-up (`Session::flash('cart', 'Item removido do carrinho :/', 'removido')`), só no cabeçalho: ali a gaveta não abre. Erros de estoque, de limite e de remoção continuam na faixa do topo.
- Remover pela gaveta não recarrega a página: o `site.js` envia o formulário com `fetch`, o próprio item vira uma faixa dourada (`--color-accent`, texto escuro) com “Item removido do carrinho :/”, fica 0,5 s, encolhe e os itens de baixo sobem. O contador do cabeçalho, o total do rodapé e o estado vazio vêm do HTML da própria resposta (o flash é consumido ali, então não sobra aviso para a próxima página). Na `/carrinho` o caminho é o mesmo: depois da resposta, a seção `.cart-page` é trocada pela que veio no HTML, então a lista da página acompanha a gaveta sem recarregar. Navegador sem `fetch`, `FormData` ou `DOMParser` continua no envio tradicional.
- Na gaveta a quantidade é ajustada por um contador `−` / `+` (`.cart-drawer__quantity`, 1,75 rem por botão), com o número entre os dois e os extremos desativados: `−` no 1 e `+` no limite de `CartService::MAX_PER_ITEM`. Cada toque envia o formulário por `fetch` como o campo da página, então valor, total e contagem acompanham sem recarregar. Se o servidor recusar (estoque), o envio tradicional assume e a página volta com a mensagem — por isso a gaveta não recarrega no caso normal e mostra o motivo no caso recusado.
- A gaveta e a página `/carrinho` fecham com o total do carrinho, somando preço unitário × quantidade de cada linha. `CartService::itemsForDisplay()` expõe `price_cents` para isso, e as duas views calculam com `Price::format()` (`cart-page__total` e `cart-drawer__total`). Depois da remoção por `fetch`, o rodapé da gaveta é trocado pelo que veio na resposta, então total e contagem acompanham sem recarregar.
- No computador (≥ 64rem) o item adicionado também abre a gaveta do carrinho automaticamente: `site.js` move o pop-up para dentro do painel e remove o atalho “Ver carrinho”, já que a lista fica à vista. No celular o comportamento continua o mesmo: o pop-up fica no cabeçalho, com o atalho, e a gaveta não abre. Na própria `/carrinho` a gaveta também não abre (a lista já está à vista): o `site.js` confere o caminho antes de mover o aviso e abrir a lateral, então ali o pop-up fica no cabeçalho, sem o atalho.
- Essa abertura automática se recolhe sozinha depois de 3 segundos: a gaveta encolhe na direção do ícone do carrinho (`cart-drawer-collapse`, com origem no canto superior direito) e o ícone dá um pulso dourado no fim, deixando claro onde clicar para abrir de novo. O fechamento por clique, Escape ou fundo usa a mesma animação. Se o cliente interage com a gaveta (mouse, clique ou teclado), o fechamento automático é cancelado; uma rede de segurança em `fecharComAnimacao` fecha mesmo sem `animationend` (movimento reduzido ou aba em segundo plano). A abertura automática não rouba o foco do teclado; a aberta pelo ícone foca o botão de fechar.
- A gaveta aberta não esconde a barra de rolagem nem trava a página: o `body` continua rolando, nada pula de largura e o cliente pode rolar o fundo com a gaveta à vista (o `overflow: hidden` saiu de `cart.css`). Rolar a página com ela aberta é o gesto que recolhe a gaveta: o `site.js` escuta `scroll` na janela e chama `fecharComAnimacao()`, ignorando os 300ms seguintes à abertura para não confundir com a posição restaurada pelo navegador. A rolagem do painel não conta, porque fica presa nele (`overscroll-behavior: contain`). Ao fechar, o foco volta para quem abriu com `focus({preventScroll: true})`: o ícone do carrinho fica no topo do documento e o foco sem essa opção puxava a página para lá, o que aparecia como um pulo para cima no fim da animação. A barra do site é fina (6px no Chromium, `thin` no Firefox), com o polegar no mármore da borda e dourado no hover (`base.css`).
- A página `/carrinho` e a gaveta têm o botão “Finalizar compra”, que aponta para `GET /checkout`: carrinho vazio volta para `/carrinho` com aviso e visitante vai para `/login` com a mensagem “Entre na sua conta para finalizar a compra.”. A página em si está descrita na seção 22.

Quem entra carregando peças do carrinho de visitante **não volta para a home**: login, cadastro e login com Google juntam o carrinho à conta (`CartService::mergeGuestCart`) e seguem direto para `/checkout`, com o aviso “Os itens do seu carrinho continuam aqui.”. O gatilho é o item mesclado ou o `?compra=1` da porta do checkout; sem carrinho e sem esse parâmetro, o destino continua sendo a home. Assim ninguém precisa reabrir o carrinho depois de criar a conta no meio da compra.
- O carrinho de visitante dura o tempo da sessão do navegador; o do banco fica gravado.
## 21. Área do cliente

O ícone de pessoa no cabeçalho aponta para `/conta` quando há sessão aberta; sem sessão ele continua levando ao login, e o botão de sair ganhou ícone próprio.

- Rotas: `GET /conta` (meus dados), `POST /conta` (salvar nome e telefone), `POST /conta/email` (trocar o e-mail de acesso), `POST /conta/senha` (trocar a senha), `POST /conta/dados` (baixar os próprios dados) e `POST /conta/excluir` (encerrar a conta), `GET /conta/enderecos`, `POST /conta/enderecos/salvar` (cria ou atualiza), `POST /conta/enderecos/remover`, `POST /conta/enderecos/padrao`, `GET /conta/enderecos/{id}` (formulário de edição) e `GET /conta/compras`. Todas exigem sessão: sem cliente logado a resposta é 303 para `/login` com aviso.
- `App\Controllers\AccountController` monta as três telas sobre um menu único (`resources/views/partials/account-nav.php`). Cada aba é uma rota própria, então o item atual fica marcado com `aria-current` e o botão voltar do navegador funciona.
- Layout (`public/assets/css/account.css`): no computador o menu é uma coluna de 15 rem à esquerda e o painel de conteúdo fica à direita; abaixo de 64 rem a mesma lista vira uma faixa de abas que rola na horizontal. É o padrão das lojas grandes — todas as seções à vista no desktop e troca por abas no celular — e deixa o lugar pronto para uma quarta entrada quando as avaliações entrarem.
- "Meus dados" reúne três formulários independentes, cada um com o próprio token CSRF: nome e telefone; e-mail de acesso; e senha. O CPF chega mascarado do controller (`AccountService::cpfLabel()`), no formato `***.***.***-25`, e só é exibido.
- **Trocar o e-mail** exige a senha atual (`AccountService::changeEmail()`): o endereço é normalizado para minúsculas, validado com `FILTER_VALIDATE_EMAIL`, recusado quando é igual ao atual ou já pertence a outra conta, e a senha é conferida com `password_verify`. O índice único da tabela é a última barreira: se a gravação bater em `23000`, a mensagem é "Este e-mail já está cadastrado." (`UserRepository::updateEmail()`).
- **Trocar a senha** (`AccountService::changePassword()`) pede a atual, exige 8 caracteres ou mais e recusa a repetição da senha vigente; a nova vai para o banco com Argon2id e `password_changed_at` (`UserRepository::updatePasswordHash()`). Ao terminar, o controller regenera o identificador da sessão e o token CSRF (`Session::login()`), como no login. Os campos de senha nunca voltam preenchidos, nem quando a validação falha.
- "Endereços" lista cartões com nome do endereço, destinatário, rua/número/complemento, bairro, cidade/UF e CEP, marca o principal e oferece editar, remover e tornar principal. O formulário serve para cadastrar e editar; o `address_id` que vem do formulário é conferido contra o dono antes de qualquer gravação.
- `App\Repositories\AddressRepository` cifra destinatário, rua, número, complemento, bairro e cidade (AES-256-GCM, o mesmo `Crypto` do CPF); CEP e UF ficam em texto puro porque são a base do frete. Toda gravação que mexe em mais de uma linha (trocar o principal, remover o principal e promover outro) roda em transação.
- Endereços usam exclusão lógica (`deleted_at`): um pedido antigo pode precisar do endereço depois.
- O primeiro endereço do cliente vira principal sozinho e remover o principal promove o mais antigo que sobrou. Desmarcar a caixa em quem já é principal não tira a marca: o cadastro nunca fica sem endereço de referência.
- O campo de CEP aceita só dígitos e coloca o hífen sozinho (`01310-100`): a máscara é só estética, o valor gravado continua sendo os 8 números, e backspace logo depois do hífen apaga o quinto dígito em vez de ficar preso nele.
- O CEP do formulário de endereço consulta a [BrasilAPI](https://brasilapi.com.br) direto do navegador (`https://brasilapi.com.br/api/cep/v2/{cep}`, que libera CORS) assim que os oito dígitos estão completos: rua, bairro, cidade e UF são preenchidos automaticamente e número e complemento continuam manuais. Uma consulta por CEP é feita e o resultado aparece em `[data-cep-aviso]` (`aria-live`), separando os casos: `404` da API vira “CEP não encontrado. Confira os números.”, enquanto falha de rede ou erro do serviço vira “Não foi possível buscar o CEP agora. Preencha manualmente.” — nenhum dos dois bloqueia o envio, e o campo volta a consultar quando o CEP muda. Sem JavaScript o formulário funciona como antes.
- `App\Services\AccountService` valida perfil e endereço (nome, telefone com DDD, CEP de 8 dígitos, UF na lista oficial e limites de tamanho) e devolve os erros por campo, no formato que as views já usam.
- "Compras" lista os pedidos do mais novo para o mais antigo, com número, data, situação, itens e o endereço de entrega registrado na compra (seção 23). A tabela de avaliações e a moderação no painel ficaram registradas no roadmap como tarefas futuras.
- **LGPD — exportar dados**: `POST /conta/dados` responde um JSON para download (`Content-Disposition: attachment`, `no-store`) com os dados da conta (nome, e-mail, CPF, telefone e data de criação), os endereços salvos e todas as compras, cada uma com itens, valores em centavos, situação, rastreio e endereço de entrega. O histórico sai completo, sem o corte de 50 da tela (`OrderService::exportForUser()`), e o hash da senha nunca entra no arquivo. O POST com CSRF evita que um link aberto em outra aba baixe o arquivo.
- **LGPD — excluir a conta**: `POST /conta/excluir` pede a senha atual e a palavra `EXCLUIR` digitada. `App\Services\PrivacyService` recusa a exclusão enquanto houver pedido em andamento (`aguardando_pagamento`, `pago` ou `enviado`), porque a entrega ainda depende desses dados; pedidos `entregue` e `cancelado` seguem normalmente. A mensagem acompanha o que o cliente consegue fazer (`OrderService::openStatusesForUser()`): só o pedido aguardando pagamento é apontado como cancelável na aba Compras; pago ou enviado aparece como "segue para a entrega e não pode ser cancelado pelo site", com o caminho do atendimento. Numa transação só: a linha de `users` é anonimizada (`UserRepository::anonymize()` — nome "Cliente removido", CPF e telefone zerados, e-mail `removido-{id}@obsyrium.invalid`, senha aleatória, `deleted_at` e `is_active = 0`), o endereço copiado em cada pedido vira texto genérico (`OrderService::anonymizeAddresses()`, mantendo itens, valores, situação e UF), os endereços são apagados de vez e o carrinho também. As falhas de login daquele e-mail são limpas. Ao final a sessão é encerrada e a loja volta para a home com o aviso.
- A conta excluída continua existindo como linha em `users` (anonimizada), porque `orders.user_id` precisa dela. A migration `2026_11_28_000028_orders_user_restrict.php` troca o `ON DELETE CASCADE` dessa FK por `ON DELETE RESTRICT`: nenhum DELETE físico de cliente pode apagar pedidos por acidente. O painel continua listando os pedidos, agora ligados a "Cliente removido".
- O bloco de privacidade fica no fim de "Meus dados" (`account__danger` em `account.css`): o botão de download e a exclusão recolhida em `<details>`, que abre sozinha quando a exclusão volta com erro.
- O levantamento completo do que a loja guarda e por quanto tempo continua no roadmap (Fase 8).
## 22. Finalização da compra

`/checkout` deixou de ser só um portão de login e virou página: resumo dos itens, totais e escolha do endereço de entrega.

- `GET /checkout` exige carrinho com itens (senão volta para `/carrinho` com aviso) e cliente logado (senão vai para `/login?compra=1`, a porta do checkout descrita na seção 19, que mostra login e cadastro lado a lado sem mensagem de erro). A página mostra cada linha do carrinho com imagem, nome, tamanho, quantidade e valor da linha, o resumo de valores (peças, subtotal, frete “a calcular” e total) e os endereços salvos no perfil em cartões de rádio, com o principal marcado.
- `POST /checkout` confere o CSRF e se o endereço escolhido pertence ao cliente; endereço de outra conta ou inexistente volta com “Escolha um endereço de entrega da sua conta.” e mantém a escolha anterior. Confirmar grava o pedido (seção 23), esvazia o carrinho e leva para a confirmação em `/pedido/{número}/confirmacao` (seção 31). Sem endereço salvo, a página mostra o estado vazio com link para `/conta/enderecos`.
- `CheckoutController` monta os dados: `CartService::itemsForDisplay()` para as linhas, `AccountService::addressesFor()` para os endereços, e o total somando `price_cents × quantity`. O endereço principal já vem marcado; na falta dele, o primeiro da lista.
- Layout em `public/assets/css/checkout.css`: uma coluna no celular e duas no computador (conteúdo à esquerda, resumo de valores numa coluna de 20 rem que acompanha a rolagem). O endereço marcado ganha a borda dourada e o fundo do acento.
- Pagamento não existe ainda: o botão grava o pedido como `aguardando_pagamento` e o texto avisa que nada é cobrado agora. Carrinho e checkout continuam sem frete calculado.

## 23. Pedidos e histórico de compras

O fechamento do carrinho virou pedido: o checkout grava `orders` + `order_items`, baixa o estoque e esvazia o carrinho numa transação só; a aba Compras lista o histórico.

- Migration `database/migrations/2026_11_16_000011_create_orders_tables.php` cria `orders`, `order_items` e `payments`. As migrations `000041` a `000045` evoluíram `payments` e criaram tentativas, transações, reembolsos e inconsistências (seção 10.2); o checkout ainda não grava cobrança.
- `orders` guarda o retrato da venda: número legível (`OBS-000042`, derivado do id), situação (`aguardando_pagamento`, `pago`, `enviado`, `entregue`, `cancelado`), peças, subtotal, frete (0 por enquanto), total e o endereço de entrega copiado cifrado (`ship_*`). Mudar o endereço no perfil depois não altera pedido antigo.
- `order_items` copia nome, slug, tamanho, SKU, preço unitário e total da linha. `variant_id` aceita `NULL` (`ON DELETE SET NULL`) para o histórico sobreviver à exclusão de uma variação.
- `App\Services\OrderService::place()` cuida do fechamento dentro da transação: trava as linhas do carrinho (`FOR UPDATE`, em ordem de `variant_id` para não cruzar com o `CartService`), confere produto ativo e estoque disponível, grava pedido e itens, debita `stock.quantity` com a mesma condição no `WHERE` e apaga os itens do carrinho. Qualquer falha desfaz tudo e o aviso diz qual item precisa de ajuste.
- Preço, quantidade e estoque saem sempre do banco; o formulário só manda o `address_id`, conferido contra o dono. Somamos sempre em centavos inteiros.
- `POST /checkout` virou `CheckoutController::place()`: grava o pedido e manda para a confirmação em `/pedido/{número}/confirmacao`, com o número e o resumo. O pedido nasce `aguardando_pagamento` — nada é cobrado.
- `GET /conta/compras` usa `OrderService::ordersForUser()` (50 mais recentes, itens em uma consulta só) e mostra um cartão por pedido com número, data, peças, situação, itens, endereço de entrega e totais. O cartão fica no partial `resources/views/partials/order-card.php`, reaproveitado pela confirmação do checkout. A situação aparece por extenso (“Aguardando pagamento”) e a cor só reforça.
- Estilos em `public/assets/css/account.css` (bloco `order*`): cartões no mesmo desenho dos endereços, itens em lista e endereço/totais lado a lado a partir de 40 rem.
- O estoque é baixado na hora da compra. Reserva que expira e pagamento pendente ficaram para as próximas etapas.

## 24. Painel administrativo de pedidos

A administração tem barra, layout e sessão próprios em `/admin` — nada do cabeçalho da loja, e `noindex`.

- Contas ficam em `admins` (migration `2026_11_16_000012_create_admins_table.php`), separadas de `users`: administrador não compra, não tem CPF e não herda o perfil do cliente. A conta nasce pelo terminal, nunca por formulário público:
  - `php database/admin.php criar "Nome" email@daloja.com "senha com 10+"`
  - `php database/admin.php senha email@daloja.com "nova senha"`
  - `php database/admin.php listar`
- `App\Services\AdminAuthService` usa Argon2id, rehash automático, o mesmo `LoginThrottle` do cliente (5 falhas por conta ou 20 por IP em 15 minutos) e mensagem de erro genérica. A sessão do painel é a chave `admin_id` (`Session::loginAdmin()`/`adminLogout()`), então abrir o painel não transforma o navegador em cliente logado e sair do painel não derruba a conta da loja.
- Rotas: `GET /admin` (dashboard) e `GET /admin/pedidos` (lista com busca, período, situação e paginação), `GET /admin/pedidos/exportar` (CSV dos filtros atuais), `GET /admin/pedidos/{number}/separacao` (lista de separação para imprimir), `GET /admin/pedidos/{number}` (detalhe), `POST /admin/pedidos/{number}/status` (troca de situação), `GET|POST /admin/login`, `POST /admin/logout`. A rota do CSV é declarada antes de `{number}`, senão o roteador trataria "exportar" como número de pedido. Sem sessão de administrador, tudo além do login responde 303 para `/admin/login` com aviso.
- `OrderService::adminOrders()` devolve uma página de 25 pedidos com nome e e-mail do cliente, com busca por número, nome ou e-mail (`q`) e filtro por período (`de` e `ate`, comparados com o dia inteiro de `created_at`), além da situação. O serviço normaliza o que vem da query string — situação fora da lista, busca vazia ou data inexistente (2026-02-30) não entram no `WHERE` —, conta o total com os mesmos filtros e devolve `itens`, `total`, `pagina`, `paginas`, `inicio`, `fim` e os filtros já limpos, que preenchem o formulário. Os links das abas de situação e da paginação repetem `q`/`de`/`ate`, então trocar de página não perde a busca. `adminOrder()` monta o detalhe com itens, endereço decifrado e totais.
- `GET /admin/pedidos/exportar` baixa em CSV o resultado dos mesmos filtros da lista (situação, `q`, `de` e `ate`), sem paginação: `adminOrdersForExport()` usa o mesmo `adminOrderFilters()` da listagem, então tela e arquivo nunca divergem. Sai com BOM, separado por `;` e valores em reais com vírgula, que é o formato do Excel em português; textos que começam com `=`, `+`, `-` ou `@` ganham apóstrofo para a planilha não executar fórmula, e o arquivo vem com `Cache-Control: no-store` porque carrega dados de cliente. Colunas: pedido, data, situação, cliente, e-mail, peças, subtotal, frete, total, entrega, rastreio, cidade e UF.
- A faixa de situações quebra em linhas em vez de rolar na horizontal, para a pílula ativa continuar visível no celular quando há filtro aplicado.
- `GET /admin/pedidos/{number}/separacao` imprime a lista de separação: folha própria em `layouts/print.php` com `assets/css/print.css`, sem o tema escuro do painel (papel branco, texto escuro). Traz número, data, situação, peças, método de envio, destinatário completo, uma linha por item (peça, tamanho, SKU e quantidade) com quadradinho para riscar, total de peças e os campos de separado/conferido/data. O CSS usa `@page A4` e medidas em milímetros; a faixa com a dica de Ctrl+P (⌘P) só aparece na tela e desaparece no papel. O botão "Lista de separação" no detalhe abre em outra aba e a rota confere a sessão de administrador como as demais.
- Transições em `OrderService::NEXT_STATUSES`: aguardando pagamento → pago/cancelado, pago → enviado/cancelado, enviado → entregue, e entregue/cancelado são finais. O formulário só oferece o que o servidor aceita e o servidor confere de novo.
- `changeStatus()` roda em transação com a linha do pedido travada (`FOR UPDATE`): dois cliques em "cancelar" não somam estoque duas vezes. Cancelar devolve as peças com um `UPDATE stock ... + oi.quantity` a partir de `order_items`, ignorando itens cuja variação já não existe.
- Views em `resources/views/admin/` (`login`, `orders`, `order`) sobre `layouts/admin.php`; estilos em `public/assets/css/admin.css`. A tabela rola na horizontal abaixo de 56 rem e o detalhe empilha itens e colunas laterais.
- Situação aparece por extenso; a cor do selo só reforça. O aviso de cancelamento (“Cancelar devolve as peças deste pedido ao estoque.”) fica visível junto do formulário.
- O painel ainda não cobre produtos, estoque, cupons nem pagamentos — só pedidos, como primeiro passo.

## 25. Dashboard e navegação do painel

`/admin` abre no dashboard e a navegação virou barra lateral com dashboard, pedidos e estoque.

- `App\Services\DashboardService::summary()` devolve os seis últimos meses (meses sem venda entram zerados), o total de peças vendidas, o faturamento acumulado e quantos clientes ativos existem. Só entra nas contas o pedido `pago`, `enviado` ou `entregue` (lista em `DashboardService::VENDIDOS`): `aguardando_pagamento` e `cancelado` ficam de fora do faturamento, das peças e da contagem de pedidos, tanto no total quanto no mês.
- O topo do dashboard abre com dois avisos de estoque: `DashboardService::summary()` devolve `estoque.baixo` e `estoque.esgotados`, cada um com a contagem completa e até cinco tamanhos (produto, tamanho e disponível). A régua é a mesma da central de estoque — só produto ativo, disponível = `quantity - reserved` (peça reservada já está vendida) e o corte de baixo em `StockService::LOW_STOCK` —, então o painel e o estoque não discordam. O cartão leva para `/admin/estoque` já na aba certa: estoque baixo ordenado pelo disponível e esgotados na aba de esgotados.
- Gráficos em SVG montado na view (`resources/views/admin/dashboard.php`), sem biblioteca: barras para pedidos por mês e linha com área para o faturamento mensal, ambos com `viewBox` fixo e valores calculados a partir do dado. Cada ponto tem o valor em texto na legenda abaixo, então o gráfico não depende só da cor nem do traço.
- Cards numéricos: peças vendidas e clientes, mais o faturamento acumulado. `public/assets/css/admin.css` traz `admin-stats`, `admin-stat`, `admin-charts` e `chart*`.
- `layouts/admin.php` ganhou `.admin-shell` em grid: barra no topo, lateral de 13 rem e conteúdo. Abaixo de 56 rem a lateral vira faixa de abas que rola na horizontal, com o item atual marcado por `aria-current="page"`.
- `GET /admin/estoque` lista as variações com saldo, reservado e disponível, e marca a situação: disponível, estoque baixo (até 2) ou esgotado. É só leitura — a edição de saldo entra com o cadastro de produtos.
- Os estilos de campo (`.field`, `.field__input`, `.field__label`, `.field__hint`, `.field__error`) saíram do `auth.css` para o `components.css`, carregado por todas as páginas: antes o login do painel e o seletor de situação ficavam sem estilo porque o layout admin não carrega `auth.css`.

## 26. Estoque editável

`/admin/estoque` deixou de ser só leitura: cada variação tem um campo com o saldo e um botão `Salvar`.

- `POST /admin/estoque/saldo` recebe `variant_id`, `quantity` e `atual` (o saldo que estava na tela). Exige sessão de administrador e CSRF, e o redirecionamento é 303.
- `App\Services\StockService::update()` valida no servidor: variação existente, saldo em inteiro de 0 a 99999 e nunca abaixo das peças reservadas (a tabela `stock` também tem o `CHECK reserved <= quantity`). O ajuste é absoluto — o administrador digita o saldo, não a diferença.
- Concorrência: a linha é travada (`FOR UPDATE`) e a gravação só acontece se o saldo do banco ainda for o `atual` enviado. Se uma compra mudou o saldo enquanto a página estava aberta, o painel avisa “O saldo mudou enquanto você editava. Recarregue a página e tente de novo.” em vez de sobrescrever a venda.
- `INSERT … ON DUPLICATE KEY UPDATE` cobre a variação que ainda não tem linha em `stock`.
- A leitura do estoque passou de `DashboardService` para `StockService::all()`; o dashboard ficou só com os indicadores.
- Cada campo tem `label` associado (visualmente escondido, porque a coluna já diz o que é), e o formulário manda o token CSRF junto.

## 27. Estoque com abas, paginação e linha

`/admin/estoque` virou a central de estoque: abas por situação, colunas ordenáveis, 10 linhas por página e o interruptor de linha do produto.

- Abas (`StockService::TABS`): **Em estoque** (`is_active = 1` e disponível > 0), **Esgotados** (`is_active = 1` e disponível ≤ 0), **Fora de linha** (`is_active = 0`) e **Todos** (`is_active = 1`, sem os fora de linha). Cada aba mostra o contador no botão.
- Ordenação: `?ordem=…&direcao=asc|desc` com lista branca em `StockService::SORTABLE` — produto, tamanho (ordem real PP/P/M/G/GG via `FIELD`), SKU, preço, promocional, reservado, saldo e disponível. O cabeçalho é um link que inverte a direção e marca `aria-sort`; nada de SQL vindo da URL.
- Paginação de 10 (`PER_PAGE`) com `LIMIT/OFFSET`, contagem total e “Mostrando 1–10 de 24”. Página fora do intervalo cai na última; os links preservam aba, coluna e direção.
- Colunas de preço: **Preço** = valor cheio (`compare_price_cents`, ou `price_cents` quando não há comparação) e **Promocional** = valor cobrado (`price_cents`), com o selo de desconto quando os dois diferem. É o mesmo par que a loja usa no produto.
- A célula **Produto** mostra a **foto principal** ao lado do nome: uma subconsulta pega a primeira imagem do produto (`position`, depois `id`) e a tabela cai no `/assets/images/placeholder.svg` quando ainda não há foto. A miniatura tem 2 × 2,5 rem, `alt` vazio (o nome já está escrito ao lado) e `loading="lazy"`; o respiro lateral da tabela de estoque foi reduzido para 12 px para a foto não empurrar as outras colunas.
- A lixeira de cada linha age no **modelo**: `products.is_active = 0`. O produto sai da loja e das abas de produtos ativos, e o saldo não muda. Na aba Fora de linha o ícone vira **carrinho**, que devolve o produto (`is_active = 1`): se não houver saldo ele volta esgotado, como esperado.
- Ações em `POST /admin/estoque/fora-de-linha` e `POST /admin/estoque/voltar`, com CSRF e redirecionamento 303 para a mesma aba/ordem/página de origem (reconstruída só com valores da lista branca).
## 28. Edição do produto e fotos

O lápis ao lado da lixeira (e do carrinho, na aba fora de linha) abre `/admin/estoque/produto/{id}`: a mesma composição da página do item na loja — galeria à esquerda, informações à direita — só que com tudo editável.

- Campos: nome, endereço (slug), categoria, cor, material, descrição, preço promocional, preço cheio e o interruptor "na loja" (o mesmo `products.is_active` da lixeira). O slug em branco é gerado pelo nome; endereço repetido é recusado.
- Preços entram em reais, com vírgula (`129,90`), e são gravados em centavos. O preço cheio é opcional e precisa ser maior que o promocional — é ele que vira o "de" na loja.
- Erros de validação voltam para a mesma tela com a lista de problemas e os valores digitados preservados; nada é gravado pela metade.
- Fotos: upload em `public/uploads/produtos` (JPG, PNG ou WebP, até 12 MB ou o limite do PHP, o que for menor — neste servidor `upload_max_filesize` é 16M), com nome sorteado por nós, conferência de conteúdo por `getimagesize` + `finfo` e gravação em `product_images` (`path`, `alt`, `position`). A primeira da lista é a foto principal da vitrine e da página do item.
- **Mais de uma foto por envio**: tanto `Criar modelo` (`photos[]`) quanto o envio da página de edição (`imagens[]`) aceitam vários arquivos de uma vez; `ProductAdminService::uploadMany()` passa cada arquivo pelo mesmo `upload()` e devolve quantas entraram e as recusas, para o aviso do painel dizer o que passou e o que falhou.
- **Ordem e descrição das fotos**: cada foto da página de edição é um card com as setas ↑ ↓ (`POST /admin/estoque/produto/{id}/foto/{image}/subir|descer`), que trocam `position` e renumeram de 0 a n-1 — a primeira é a principal da vitrine e do item. O campo `Descrição` (`POST /admin/estoque/produto/{id}/foto/{image}`, até 160 caracteres) grava o `alt` usado na loja; toda escrita exige CSRF e volta para a mesma tela com os filtros do estoque preservados.
- A primeira foto de verdade apaga a linha do placeholder compartilhado (`/assets/images/placeholder.svg`), que nunca é removido do disco; o placeholder também nunca é apagado como arquivo, só a linha dele.
- Remover foto apaga a linha e o arquivo — apenas quando o caminho está dentro de `/uploads/produtos/`.
- O "Voltar" e o retorno depois de salvar preservam aba, coluna, direção e página do estoque.
- Tamanhos: o saldo de cada tamanho é editável na própria tela do produto (`POST /admin/estoque/produto/{id}/saldo`), com a mesma trava otimista da tela de estoque — se o saldo mudar enquanto a página está aberta, o POST é recusado com aviso e nada é gravado.
MD
## 29. Categorias, subcategorias e cadastro de modelo

O estoque ganhou o botão **Novo modelo** e a lateral ganhou **Categorias**.

  - **Novo modelo** (`/admin/estoque/novo`) usa a mesma tela e o mesmo desenho do produto — galeria à esquerda, dados à direita —, com os tamanhos (PP a GG) e um saldo inicial aplicado a cada tamanho marcado dentro do formulário. O SKU de cada tamanho é gerado como `SLUG-TAMANHO`.
  - **Cor digitada no próprio campo**: `input name="color"` funciona como um combo — ao focar, abre dentro dele a lista das cores de `product_colors` (as 12 de fábrica de `ProductAdminService::COLORS` mais tudo o que o painel já cadastrou). Clicar numa linha preenche o campo; digitar filtra a lista, e um texto novo já vale como cor, sem campo separado de "nova cor". Ao salvar, `ProductAdminService::guardarCor()` grava a cor em `product_colors` e ela passa a aparecer na lista dos próximos produtos; se o nome digitado já existe, entra com o nome cadastrado, sem diferenciar maiúsculas (`corCadastrada()`). Sem JavaScript o campo é um texto comum com o valor atual — digitar continua funcionando, só a lista não abre. O campo é obrigatório (`Informe a cor do produto, com 2 a 40 caracteres`).
  - **Tabela `product_colors`** (migration `2026_11_17_000014`): `name` único, `position` para a ordem de exibição e `created_at`. A migration semeia as cores de fábrica e depois as que já estavam em uso nos produtos.
  - **Apagar cor**: cada linha da lista de cores tem um × que envia o formulário para `POST /admin/estoque/produto/{id}/cor/apagar` (ou `/admin/estoque/novo/cor/apagar` no cadastro) com `formaction`/`formnovalidate` e `name="cor_apagar"` — não valida o resto do formulário e funciona sem JavaScript. `ProductAdminService::deleteColor()` soma `stock.quantity` das camisas daquela cor: com peça em estoque a cor **não** sai da lista e o painel avisa quantas peças existem; sem estoque, a linha de `product_colors` é apagada. Produtos antigos que ainda usam a cor continuam válidos: a cor atual fica no campo mesmo sem estar na lista. Com JavaScript o × pede confirmação antes de enviar.
  - **Arrastar e soltar**: os dois blocos de foto (cadastro e edição) aceitam a imagem arrastada do computador. O `admin.js` escuta `dragover`/`dragleave`/`drop` no `.admin-upload`, destaca o bloco com `.is-dragover` (tinta de acento e contorno tracejado) e entrega os arquivos ao mesmo `<input type="file">` por `DataTransfer`; arquivos que não são imagem são ignorados e, num campo de uma foto só, fica a primeira. Nada muda no servidor: o envio continua sendo o do formulário, e sem JavaScript o campo segue funcionando pelo botão de escolher arquivo.
  - **Fotos no cadastro**: o painel da esquerda tem um `<input type="file" multiple name="photos[]">` ligado ao formulário por `form="produto-form"` (o formulário é `multipart/form-data`). Ao criar, `AdminController::enviarFotosDoModelo()` percorre as listas paralelas de `$_FILES`, envia cada arquivo pelo mesmo `ProductAdminService::upload()` da edição e o modelo já nasce com galeria; depois o painel cai na edição do produto, onde dá para remover ou acrescentar fotos uma a uma.
- **Categorias** (`/admin/categorias`) segue o desenho do estoque: abas por categoria, os modelos da categoria escolhida em tabela (com situação e atalho para a edição) e, quando a categoria tem filhas, uma segunda linha de abas para cada subcategoria. A escolha fica na URL (`?categoria=ID`).
- **Editar a categoria aberta**: o painel mostra nome, endereço (`/categoria/<slug>`), a categoria principal (só para quem não tem subcategorias, para a árvore ficar em dois níveis) e a marca **Mostrar na loja** (`POST /admin/categorias/{id}`, CSRF e 303 de volta para a aba). Renomear refaz o slug; um nome que colide com outra categoria é recusado em vez de ganhar sufixo. As setas ↑ ↓ sobem e descem a categoria entre as irmãs (`POST /admin/categorias/{id}/subir|descer`) e renumeram `position` do grupo; mudar de categoria principal coloca a categoria no fim da nova lista. O botão **Apagar categoria** fica na mesma seção e usa a mesma regra de antes (só sai vazia).
- **Desativar** tira a categoria da loja sem apagar nada: `CatalogService::categories()` e `findCategory()` filtram `is_active = 1`, então a categoria some do catálogo, dos filtros e a página `/categoria/<slug>` responde 404 — os produtos e as subcategorias continuam ligados a ela e voltam junto quando for reativada. No painel a categoria desativada ganha o selo `fora` e continua editável.
- O formulário de nova categoria tem a marca **Subcategoria**: marcada, aparece o "Subcategoria de", que só lista categorias principais (subcategoria não pode ter subcategoria); desmarcada, a categoria é criada como principal e o seletor é ignorado pelo servidor.
- **Mais de uma categoria por produto**: `product_categories` guarda todos os vínculos. `products.category_id` continua sendo a principal (a primeira marcada), que é o que a vitrine e a página do item mostram — por isso nada mudou nas consultas da loja.
- **Categorias no formulário**: o campo é um menu de marcas no mesmo desenho do campo de cor — `<details>` com as categorias em caixas de marcar (`name="categories[]"`), então aceita mais de uma e, sem JavaScript, abre e marca sozinho. As escolhidas viram etiquetas (`.field__chip`) lado a lado, cada uma com um × que desmarca; o resumo do menu mostra quantas estão marcadas. Cada linha do menu também tem um × que **apaga a categoria** (`POST /admin/categorias/apagar`, com `voltar_para` validado para voltar ao próprio formulário): `CategoryService::delete()` recusa quando a categoria tem subcategorias ou algum produto ligado (`products.category_id` ou `product_categories`), avisando o motivo; sem vínculo, a linha é apagada. Sem JavaScript o envio do × funciona igual, só não pede confirmação. A subcategoria de cada categoria com filhas aparece **abaixo** das etiquetas (`[data-category-sub-for]`), e o `admin.js` só a mostra quando a categoria está marcada, limpando a escolha ao desmarcar; sem JavaScript ela fica visível e o servidor ignora subcategoria de categoria não marcada. Escolhendo uma subcategoria, o vínculo é com ela; sem escolha, fica na raiz.
- A tela de categorias conta só os vínculos diretos: um produto na subcategoria aparece na subcategoria, não na mãe.
- Migration `2026_11_16_000013_add_category_tree_and_product_categories.php` cria `categories.parent_id`, a tabela `product_categories` e copia os vínculos antigos de `products.category_id`.
MD

## 30. Catálogo

`/catalogo` lista todos os produtos ativos, sem depender da vitrine de oito da home. Cabeçalho centrado — título, sem sobretítulo, e um texto sobre a marca (estampas autorais, estoque disponível) — e, no computador, filtros numa coluna de 17 rem à esquerda com a grade à direita.

- **Filtros** num formulário `GET`: **categoria** em `select` no topo do painel (com o total de cada uma), **subcategoria** num segundo `select` que só aparece quando a categoria escolhida tem filhas, **cor** em `select` com a contagem de cada uma, tamanho e disponibilidade em pílulas de rádio e **faixa de preço digitada** em dois campos (De/Até, em reais, cada ponta opcional). A árvore de categorias vai num `<script type="application/json" data-catalog-tree>` e o `site.js` monta as opções do menu de subcategorias na hora, sem nova consulta; sem script o servidor já entrega o menu da categoria da URL, e escolher categoria com filhas não envia o formulário sozinho — espera a subcategoria ou o "Aplicar filtros". Os campos de preço são `type="text"` com `inputmode="decimal"`: um `type="number"` recusa a vírgula e engolia `149,90` no envio. Com `data-money`, a máscara de `site.js` já deixa o campo em `,00` no foco e a pessoa digita só a parte inteira antes da vírgula (`129` vira `129,00`); os centavos continuam editáveis clicando depois da vírgula. Sem script o campo é texto livre, e quem converte reais para centavos é sempre o servidor (`149`, `149,90` e `149.90` entram igual). O botão "Aplicar filtros" funciona sem JavaScript; com script, o formulário se envia sozinho ao mudar um campo (`data-filter-form` em `site.js`).
- **Ordenação**: novidades (padrão), menor preço, maior preço e nome de A a Z, num menu recolhível com ícone que mostra a ordem atual; clicar escolhe a ordem e o menu fecha ao clicar fora ou com Escape.
- **Filtros ativos**: uma faixa de pílulas removíveis acima da grade — cada uma tira só aquele filtro — mais o atalho "Limpar tudo".
- **Busca**: `?q=` procura no nome, na cor, no material, na descrição e no nome das categorias do produto (`CatalogService::conditions()`), com `%` e `_` escapados para o que foi digitado não virar padrão. O campo fica no cabeçalho no computador (`form.site-search`, que envia `GET /catalogo`) e dentro dos filtros em todas as telas; no celular o ícone do cabeçalho leva ao catálogo, onde o campo aparece. O termo acompanha ordenação, paginação e filtros, vira pílula removível e aparece no título; `q=` vazio é ignorado.
- **Estado na URL**: `/catalogo?cor=Preta&tamanho=M&preco_min=100&preco_max=149.90&ordem=preco-asc&pagina=2`. Categoria e subcategoria escolhidas no painel não ficam na query: o formulário envia para `/catalogo` e o controlador responde 301 para o caminho canônico (`/categoria/{categoria}[/{sub}]`), levando o resto dos filtros. Valores padrão não entram na URL, então `/catalogo` é o catálogo inteiro. O servidor valida tudo: categoria, subcategoria (precisa ser filha da escolhida), tamanho, cor (comparada sem diferenciar maiúsculas, só entre as cores existentes), preço (convertido de reais para centavos, com vírgula ou ponto, teto de R$ 100 mil) e ordenação que não existem são ignorados. Faixa invertida é trocada de lado.
- **Cor** sai da coluna `products.color` (já existia, preenchida no painel em Produto → Cor); o filtro só lista cores de produtos ativos.
- **Paginação** de 12 por página, com a faixa "1–12 de 14" e o resumo das páginas (primeira, atual, última e vizinhas).
- **Contagem das categorias** usa `COUNT(DISTINCT ...)` com as filhas na mesma subconsulta: produto ligado à categoria e a uma subcategoria conta uma vez só.
- **Celular**: o painel de filtros é um `<details>` que nasce recolhido (`site.js` fecha quando não há filtro ativo) e abre com o toque; com filtro ligado já vem aberto e mostra um selo com a quantidade.
- O card da vitrine virou o partial `resources/views/partials/product-card.php` e o formato do card saiu para `App\Support\ProductCard`, usados pela home e pelo catálogo.
- O menu ganhou **Catálogo** (marcado como página atual) e o "Ver todos" da vitrine aponta para ele. `Navegacao` passou a aceitar `/catalogo` e `/categoria/...` como origem, então adicionar ao carrinho a partir do catálogo ou de uma categoria devolve o cliente para lá.
- **Categorias na loja**: `GET /categoria/{slug}` (`CatalogController::category()`) e `GET /categoria/{categoria}/{sub}` (`subcategory()`) usam a mesma view e o mesmo serviço do catálogo. `CatalogService::categoryWithChildren()` resolve a categoria (ela, a mãe e as filhas) e `stateForCategory()` prende o estado a ela — o resto dos filtros (cor, tamanho, preço, disponibilidade, ordenação) continua valendo dentro da categoria. Categoria principal traz também o que está nas filhas; subcategoria traz só o que está nela.
- O caminho da subcategoria é canônico com a mãe: `/categoria/{filha}` responde 301 para `/categoria/{mãe}/{filha}`, e `/categoria/{mãe}/{outra}` responde 404, igual a slug inexistente. Na página da categoria o painel de filtros continua completo — o menu de categoria vem com a atual marcada e, quando ela tem filhas, o menu de subcategoria aparece com a filha escolhida —, a busca funciona dentro da categoria e "Limpar tudo" volta para ela sem os filtros.
- Categoria e subcategoria não viram pílulas acima da grade: elas moram nos menus do painel, que cresce em altura e não em fileiras quando a loja ganhar mais categorias. O caminho `Início / Catálogo / Categoria` fica no cabeçalho da página, e a página sem filtros e sem produto diz que a categoria ainda está vazia.

## 31. Confirmação do pedido e páginas institucionais

Fechar a compra termina numa página própria: `/pedido/OBS-000004/confirmacao`.

- `POST /checkout` responde 303 para `/pedido/{número}/confirmacao`; o aviso de sucesso que antes aparecia em Compras virou a própria página.
- `GET /pedido/{number}/confirmacao` (`CheckoutController::confirmation()`) exige cliente logado (senão 303 para `/login`) e procura o pedido com `OrderService::orderForUser()`, que filtra por `user_id` **e** pelo número. Pedido de outra conta responde 404 igual a um número inexistente, sem revelar de quem é.
- A página traz o número em destaque, o mesmo cartão de pedido de Compras (`partials/order-card.php`) com itens, endereço e totais, a lista de próximos passos (pagamento, separação e envio, acompanhamento em Compras) e os atalhos "Ir para Compras" e "Continuar comprando".
- `public/assets/css/checkout.css` ganhou o bloco `confirm*`: uma coluna no celular e duas no computador (resumo à esquerda, passos numa coluna de 20 rem à direita), com o check dourado no topo.
- O cartão de pedido saiu de `resources/views/account/orders.php` para o partial, usado pelas duas telas — mesmo desenho, uma fonte só.

### Páginas Sobre e Contato

- `GET /sobre` e `GET /contato` (`App\Controllers\PageController`) montam páginas no layout do site. O Contato continua em `resources/views/pages/contact.php`; o Sobre passou a vir do banco, como as demais institucionais.
- Sobre apresenta a marca, o cuidado com cada peça, como a compra funciona e o cuidado com a estampa.
- Contato reúne o horário de atendimento (segunda a sexta, 9h às 18h), os cartões de **WhatsApp** e **Instagram** e o **formulário de mensagem** (`POST /contato`).
- `App\Services\ContactService` lê os canais da tabela `settings` (chaves `contact_whatsapp` e `contact_instagram`), normaliza o número para só dígitos e o @ sem link e monta o `wa.me` e o `instagram.com`. Canal vazio não aparece com botão: o cartão avisa que ainda não foi publicado.
- O formulário exige CSRF, valida nome (2–120), telefone (10–13 dígitos, com DDD) e mensagem (10–4000), e grava em `contact_messages` com `source = 'contato'` — o telefone fica só com dígitos. O e-mail é opcional: em branco, fica vazio e some dos links de resposta; preenchido, precisa ser válido. O campo `data-phone-mask` mostra `(11) 99999-9999` enquanto a pessoa digita. Com erro, a página volta preenchida com 422; com sucesso, 303 para `/contato` e o aviso no layout. Não há envio de e-mail enquanto o domínio não existir — a mensagem fica no painel.
- **Anti-spam**: o campo armadilha `website` fica fora da tela (`contact__honeypot`, `aria-hidden`, `tabindex="-1"`). Se vier preenchido, o controlador responde igual ao sucesso e não grava nada. Além disso, no máximo 5 envios por IP a cada 60 minutos (`ContactService::MAX_SENDS_PER_WINDOW`/`WINDOW_MINUTES`): o IP entra só como SHA-256 em `contact_attempts`, o excedente recebe 429 com “Muitas mensagens em pouco tempo” e as linhas com mais de um dia são apagadas no próximo envio.
- **Tem alguma ideia?**: o formulário da home posta em `/ideia` (`HomeController::requestIdea()`) e reaproveita `ContactService::send()` com `source = 'ideia'` — mesmas validações, armadilha de robô e limite por IP do contato. Com erro, a home volta preenchida com 422; com sucesso, 303 para `/#ideia` e o aviso no layout. A ideia chega na aba Mensagens, na aba **Ideias**, e leva o selo "Ideia de estampa" nas demais.
- **Responder em um clique**: cada linha da aba Mensagens traz “Responder por e-mail” (`mailto:` com assunto e a mensagem citada, só quando o cliente deixou e-mail) e “WhatsApp” (`wa.me` com o texto pronto), montados por `ContactService::replyLinks()`. A citação é cortada em 600 caracteres para a URL não ficar enorme; sem telefone, o link do WhatsApp não aparece.
- `GET /admin/contato` (`AdminController::contact()`) edita os dois canais (`POST /admin/contato`, com CSRF). A seção entrou na navegação lateral do painel.
- `GET /admin/pagina-inicial` (`AdminController::home()`) é a aba **Página inicial**: envia fotos para o topo (`/admin/pagina-inicial/foto`, multipart, JPG/PNG/WebP até 12 MB, no máximo 6 — o PHP precisa aceitar o tamanho: `upload_max_filesize` 16M e `post_max_size` 24M no `php.ini`), edita os textos de cada foto (`/admin/pagina-inicial/{id}`) e apaga (`/admin/pagina-inicial/{id}/remover`) — toda escrita exige CSRF e responde 303 de volta para a aba. As fotos aparecem como cards com miniatura, número, título e o selo "Escondida"; as setas de cada card sobem e descem a foto (`POST /admin/pagina-inicial/{id}/subir` e `/descer`), que renumeram `position` de 0 a n-1 — a primeira foto é a que abre a página. Clicar no card abre uma janela (`<dialog>`) com a prévia do topo no alto, que acompanha os campos enquanto o administrador digita (textos, botão e o aviso de foto escondida), e os campos abaixo. Sobre a prévia, no canto superior direito, o **lápis** abre o seletor de arquivo e envia a foto nova assim que ela é escolhida (`POST /admin/pagina-inicial/{id}/foto`): `HomeHeroService::replaceImage()` guarda o arquivo, aponta a linha para ele e apaga o antigo, mantendo textos, descrição, ordem e visibilidade. A validação é a mesma do envio (JPG/PNG/WebP, até 12 MB, tipo conferido pelo conteúdo). Fechar sem salvar devolve os campos ao que está gravado; sem JavaScript a janela não abre. Os textos são opcionais: com todos vazios, a foto aparece sozinha; o botão exige rótulo e link juntos, e o link só aceita `/`, `#` ou `http`. As imagens ficam em `public/uploads/hero` e são apagadas junto com a linha.
- `GET /admin/mensagens` (`AdminController::messages()`) é a aba **Mensagens**, com as abas Todas, Contatos, Ideias, Não lidas e Lixeira e a contagem de cada uma — as mensagens do formulário e as ideias de estampa não se misturam. Mostra nome, e-mail (quando informado), telefone formatado, texto e data; mensagem não lida ganha o selo "Nova" e ideia de estampa ganha o selo "Ideia de estampa" fora da aba Ideias, para separar do que veio do Contato.
- A aba **Mensagens** do menu lateral mostra um contador com as não lidas. `AdminController::render()` calcula o número (reaproveitando as contagens quando a própria aba já consultou) e o layout desenha `admin-nav__count`; com zero, o selo desaparece. Mensagens na lixeira não entram na conta.
- Ações por linha, cada uma no próprio formulário com CSRF: marcar como lida/não lida (`/admin/mensagens/ler`), mover para a lixeira (`/admin/mensagens/lixeira`), restaurar (`/admin/mensagens/restaurar`) e apagar de vez (`/admin/mensagens/apagar`, só a partir da lixeira). A lixeira é `deleted_at` (soft delete) e o `admin.js` pede confirmação nas duas ações destrutivas. Cada ação volta para a aba de origem (`voltar`).
- Migrations: `2026_11_17_000015_create_settings_and_contact_messages.php` cria `settings` (chave/valor, já com os dois canais vazios) e `contact_messages`; `2026_11_17_000016_add_contact_message_status.php` acrescenta `phone`, `is_read` e `deleted_at` com índice para as abas; `2026_11_17_000017_create_contact_attempts_table.php` cria `contact_attempts` (`ip_hash`, `created_at`); `2026_11_18_000018_add_contact_message_source.php` acrescenta `source` (padrão `contato`) para separar as mensagens das ideias de estampa; `2026_11_18_000019_create_hero_slides_table.php` cria `hero_slides` (foto do topo, ordem, textos opcionais, botão e o "no ar"); `2026_11_18_000020_add_category_active_flag.php` acrescenta `is_active` às categorias, para esconder uma categoria da loja sem apagar os vínculos.
- O menu do topo ganhou os links reais, com `aria-current` nas duas páginas, e o "Fale conosco" do rodapé aponta para `/contato`. Nenhum link do menu ficou em `#`.
- Estilos em `public/assets/css/pages.css`, carregado no layout do site: blocos em duas colunas a partir de 48 rem, canais de contato lado a lado e formulário com nome, e-mail e telefone na mesma linha no computador (mensagem e botão ocupam a largura toda). O painel usa `admin-contact*` em `admin.css`.

### Páginas institucionais editáveis

As seis páginas institucionais ficam no banco e são editadas no painel: Sobre, Perguntas frequentes, Entrega, Pagamento, Termos e Privacidade.

| Rota | Slug | Layout |
| --- | --- | --- |
| `/sobre` | `sobre` | blocos |
| `/perguntas-frequentes` | `perguntas-frequentes` | `faq` |
| `/entrega` | `entrega` | blocos |
| `/pagamento` | `pagamento` | blocos |
| `/termos` | `termos` | blocos |
| `/privacidade` | `privacidade` | blocos |

- **Banco**: `pages` guarda o cabeçalho de cada página (slug único, linha de cima, título, introdução e a nota do fim) e `page_blocks` os blocos na ordem (`position`), com título, texto e um link opcional. A migration `2026_11_18_000021_create_pages_tables.php` cria as duas tabelas com o conteúdo que estava nas views, para a loja não perder o texto.
- **Texto dos blocos**: é texto puro, sem HTML. Linha em branco separa parágrafos, linha começando com `- ` vira item de lista e `[rótulo](/caminho)` vira link. `PageService::renderBody()` escapa todo o texto **antes** de montar as tags; depois só os links no formato conhecido viram `<a class="page__link">`, e apenas quando o destino começa com `/`, `#` ou `http(s)` — o resto fica como texto.
- **Na loja**: `PageController::renderPage()` procura a página pelo slug e desenha `resources/views/pages/page.php`, que usa `<details class="faq__item">` no layout `faq` (a primeira pergunta aberta) e `page__block` nos demais. Sem a página no banco, responde 404. As ações do fim de cada página ("Falar com a loja", "Política de entrega" etc.) continuam no código, no mapa `PageController::ACOES`.
- **No painel**: `GET /admin/paginas` é a aba **Páginas**, com abas por página e o endereço na URL (`?pagina=ID`). O primeiro formulário salva o cabeçalho (`POST /admin/paginas/{id}`); cada bloco tem o próprio formulário (`POST /admin/paginas/{id}/blocos/{block}`), as setas que sobem e descem (`/subir` e `/descer`), o botão de apagar (`/remover`) e o **Novo bloco** no fim (`POST /admin/paginas/{id}/blocos`, cria um bloco vazio para preencher). Toda escrita exige CSRF e responde 303 de volta para a mesma página; a ordem é renumerada de 0 a n-1 a cada movimento.
- **Validação**: título da página de 2 a 140 caracteres, linha de cima até 60, introdução até 400, nota até 500, título do bloco até 160 e texto até 6000. O link exige rótulo e endereço juntos, aceita só `/`, `#` ou `http(s)` e é recusado se vier pela metade.
- `pages.css` já desenhava `page__block`, `page__note` e o bloco `faq*` (pergunta com `+`/`−` no CSS); a view nova reaproveita tudo. O painel ganhou `admin-pages*` em `admin.css` para o cabeçalho, os cards de bloco e a linha de ações.

### Guia de medidas

- `size_guides` (migration `2026_11_18_000022_create_size_guides_table.php`) tem uma linha por tamanho (PP a XG), com `chest_cm` e `length_cm` **nulos** — as medidas são da peça real, quem mede é a loja.
- `GET /admin/guia-de-medidas` é a aba **Guia de medidas**, com os dois campos por tamanho e um aviso enquanto nada estiver preenchido; `POST` para a mesma rota salva (`AdminController::saveSizeGuide()`). O `SizeGuideService` valida número inteiro entre 20 e 150 cm, aceita campo vazio e grava tudo em transação; texto e valor fora da faixa voltam com o formulário preenchido, e sem CSRF é 403.
- Na loja, `ProductController::show()` passa `$guia` com só os tamanhos que têm alguma medida; a medida que falta vira "—" na tabela. Enquanto todas estiverem vazias, nem o link nem a janela são renderizados.

## 32. SEO do site

- **Título e descrição**: cada controller público passa `$title`, `$metaDescription` e `$canonical` para `resources/views/layouts/site.php`, que só imprime o que veio. `Seo::description()` tira as tags, junta os espaços, corta em 160 caracteres e cai no texto padrão quando não há conteúdo — produto sem descrição usa "nome em material, na cor X".
- **Canônica e endereço base**: `Seo::canonical()` monta o endereço absoluto com `APP_URL` do `.env` (o endereço da VM, no ambiente local), sem nada fixo no código. Mudou o domínio, muda o `.env` e o sitemap inteiro acompanha.
- **`robots.txt` e `sitemap.xml`**: vêm do `SitemapController` (`GET /robots.txt` e `GET /sitemap.xml`), não de arquivos em `public/`, porque o `Sitemap:` do robots precisa do endereço base. O robots bloqueia `/admin`, `/carrinho`, `/checkout`, `/conta`, `/pedido`, `/login` e `/cadastro`. O sitemap lista home, catálogo, contato, as seis institucionais, as categorias ativas (a filha sob o caminho da mãe) e os produtos ativos, com `lastmod`; `SitemapService` deixa de fora categoria fora do ar, filha de categoria fora do ar e produto fora do ar.
- **Dados estruturados**: a página do produto imprime um `<script type="application/ld+json">` no formato schema.org/Product — nome, descrição, fotos absolutas, marca e a oferta (BRL, preço com dois decimais, `InStock`/`OutOfStock` conforme o estoque somado). O bloco sai de `Seo::product()`.
- **Telas de passagem**: carrinho, checkout, conta e login/cadastro levam `$metaRobots = 'noindex, follow'`, porque não têm por que aparecer na busca.

## 33. Frete próprio, rastreio e cancelamento

- **Tabela de frete**: `shipping_rates` (migration `2026_11_18_000023_create_shipping_rates.php`) tem uma linha por estado com `price_cents`, `min_days` e `max_days`, semeada com as 27 UFs **em zero** — entrega grátis, prazo a combinar. Assim o checkout fecha pedido antes de a loja configurar, e o código não inventa preço no lugar dela. A mesma migration criou `orders.shipping_label`.
- **Regras da loja**: `settings` guarda `shipping_free_from_cents` (zero desliga), `shipping_pickup_enabled` e `shipping_pickup_text`. O frete grátis olha o subtotal; a retirada entra como opção sem custo.
- **Checkout**: `CheckoutController` pede ao `ShippingService` as opções do CEP de cada endereço (`optionsForCep()`), e cada cartão de endereço lista as opções com preço e prazo. Um script pequeno atualiza o total quando o cliente troca endereço ou forma de entrega, mas quem decide é o servidor: a cotação de cada endereço é guardada na sessão (`checkout_quotes`) e `OrderService::place()` confere o retrato — usuário, endereço, CEP/UF, itens, quantidades, preços, pesos, configuração do frete e expiração — antes de gravar. Cotação vencida ou divergência derrubam o pedido com o aviso para revisar o checkout, e a modalidade pedida nunca é trocada por outra. O retrato guarda também o cupom aplicado, o desconto em centavos e o total de cada modalidade; um id opaco por renderização (`checkout_token`) amarra o formulário à página que mostrou os valores, então uma aba antiga não fecha. Antes de gravar, `OrderService::place()` recalcula desconto e total e recusa o que divergir do apresentado — sem pedido, sem consumo de cupom e sem baixa de estoque.
- **Pedido**: grava `shipping_cents`, `shipping_label` ("Entrega · SP · 5 a 9 dias úteis" ou "Retirada na loja") e o total com frete. Mudar a tabela depois não reescreve o que já foi vendido; `ship_label` continua sendo o rótulo do endereço ("Casa").
- **Valores**: `App\Support\Price` concentra a conta em centavos inteiros — linha (`lineTotal`), subtotal, desconto limitado às peças, total (`max(0, subtotal − desconto) + frete`) e parcelas —, usada pela vitrine, pelo carrinho, pelo checkout e pelo pedido. O script do checkout só formata os centavos que o servidor manda, e as parcelas com resto aparecem como faixa ("3x de R$ 33,33 a R$ 33,34") para a soma bater com o preço anunciado.
- **Painel**: a aba **Frete** (`/admin/frete`) edita valor e prazo dos 27 estados, o valor do frete grátis e a retirada. `Price::parse()` lê "25,90", "1.234,56" e "R$ 0"; campo vazio vale zero, o prazo vai até 90 dias e o máximo não pode ser menor que o mínimo.
- **Rastreio**: `orders.tracking_code` (migration `2026_11_18_000024_add_order_tracking_code.php`) é preenchido no detalhe do pedido, no painel (`POST /admin/pedidos/{number}/rastreio`), e aparece na aba Compras do cliente, junto da entrega escolhida.
- **Cancelamento pelo cliente**: `POST /conta/compras/cancelar` só aceita pedido em `aguardando_pagamento`. `OrderService::cancelForUser()` trava a linha, marca `cancelado` e devolve as peças ao estoque na mesma transação. O botão só aparece na aba Compras quando o cancelamento é válido.

## 34. Frete automático por CEP (Melhor Envio)

- **CEP → UF sem internet**: `App\Support\Cep` normaliza, valida e formata o CEP e devolve a UF pelas faixas oficiais (as 27, incluindo as faixas duplas de AM, DF e GO). `Cep::stateFor()` é o que faz o carrinho e o checkout escolherem o estado certo mesmo quando a cotação externa não está ligada.
- **Dois modos, no painel**: `settings.shipping_mode` vale `estado` (tabela própria, padrão) ou `melhorenvio` (cotação real). `ShippingService::optionsForCep()` decide: no modo `melhorenvio` chama o `MelhorEnvioService`; se a cotação voltar vazia (conta não conectada, API fora do ar, trecho sem transportadora), cai na tabela por estado — o cliente nunca fica sem entrega. `ShippingService::lastError()` guarda o motivo para o painel.
- **OAuth com o Melhor Envio**: o aplicativo é criado no painel do Melhor Envio com o endereço de retorno `APP_URL/admin/frete/melhor-envio/callback`. O `APP_URL` do `.env` tem de ser o domínio oficial em https (`https://loja.obsyrium.com.br`): o Melhor Envio recusa (403) um `redirect_uri` diferente do cadastrado, e a sessão do painel vale por host, então **Conectar** só funciona aberto por esse mesmo endereço — aberto pelo IP da rede, o painel redireciona a conexão para o domínio. As credenciais precisam ser do mesmo ambiente do aplicativo: um Client ID de produção não é aceito no sandbox e vice-versa. No painel da loja entram Client ID, Client Secret (cifrado com `Crypto`) e o e-mail de contato; o botão **Conectar** manda para `/oauth/authorize` com o escopo `shipping-calculate` e um `state` guardado na sessão, e o retorno troca o `code` em `/oauth/token`. O access token (30 dias) e o refresh token (45 dias) ficam em `settings`, cifrados (a coluna `value` virou `TEXT` na migration `000027`, porque o valor cifrado passa dos 255 caracteres do `varchar`); `MelhorEnvioService::token()` renova sozinho quando faltam dois minutos. **Desconectar** apaga os tokens. **Testar credenciais** faz um `POST /oauth/token` com `grant_type=refresh_token` e um token de teste: se o par Client ID/Secret vale, o erro é do grant (refresh inválido); se não vale, volta `invalid_client`. O `code` da autorização é de uso único e expira rápido — quando a troca falha, o caminho é clicar em **Conectar** de novo.
- **Cotação**: `POST /api/v2/me/shipment/calculate` com `from`/`to` por CEP e uma linha por peça (`products`: medidas em cm, peso em kg, `insurance_value` unitário e quantidade), com `Accept`, `Content-Type`, `Authorization: Bearer` e o `User-Agent` obrigatório com nome do app e e-mail. A resposta usa `custom_price` e `custom_delivery_time` (os valores com as regras da conta) e ignora serviço que voltou com `error`. Transportadoras sem preço são descartadas. O resultado fica em `shipping_quotes` por 6 horas, com chave por ambiente (sandbox ou produção), conta (Client ID), autorização OAuth (um id que muda ao conectar de novo ou desconectar, e não na renovação dos tokens), CEP de origem e destino, subtotal e peso/medidas das peças; o `expires_at` gravado é o que vale — reaproveitar o cache não renova as 6 horas.
- **Peso**: `products.weight_grams` (padrão 300 g, o mínimo das transportadoras) é editado na tela do produto; o carrinho soma peso × quantidade e `ShippingService::weightForItems()` manda o total, usando o peso padrão do pacote (`shipping_default_weight_grams`) quando não há como somar.
- **Carrinho**: o bloco **Calcular frete** volta para `/carrinho?cep=...` e lista as opções daquele CEP com preço e prazo — a mesma conta do checkout, sem precisar de cadastro.
- **Checkout**: as opções são montadas por endereço com `optionsForCep()`, fora da transação — é a única hora em que o Melhor Envio é chamado e o OAuth pode ser renovado. `OrderService::place()` revalida a cotação só com dados locais (`ShippingService::quoteSignature()` e `revalidatedOption()`): configuração do frete, tabela da UF, retirada, estoque, produto ativo e cupom. Cotar de dentro de uma transação é recusado pelo próprio `ShippingService`, e o `shipping_label` do pedido guarda a transportadora escolhida (por exemplo, "PAC · Correios").
- **Painel**: a aba **Frete** tem o painel *Cálculo automático (Melhor Envio)* com modo, CEP de origem, Client ID, Client Secret, e-mail, sandbox, peso padrão, o status da conexão (com validade do token) e o endereço de retorno para cadastrar no aplicativo. A tabela por estado continua ali como plano B, e o **Testar um CEP** faz a mesma conta do carrinho e mostra o erro do Melhor Envio quando falha.
## 35. Motivo do cancelamento e histórico do pedido

- **Tabela**: `order_events` (migration `2026_11_28_000029_create_order_events.php`) guarda uma linha por mudança de situação: `from_status`, `to_status`, `actor` (`cliente` ou `loja`), `actor_name` (o nome de quem estava no painel, copiado como texto), `reason` e `created_at`. A linha cai junto com o pedido (CASCADE), mas o nome do administrador sobrevive à remoção da conta.
- **Motivo obrigatório**: `OrderService::cancelForUser()` recebe o motivo contado pelo cliente e `OrderService::changeStatus()` exige motivo quando a nova situação é `cancelado`. O texto é aparado, tem os espaços repetidos juntados e precisa ter de 3 a 200 caracteres; fora disso o cancelamento não acontece e a mensagem volta para a tela.
- **Cliente**: o cancelamento não fica mais no cartão do pedido (que aparece na confirmação da compra). Quem quiser desfazer abre o pedido em `GET /conta/compras/{number}` (`account/order.php`), rola até o fim e encontra o bloco recolhido **Precisa cancelar este pedido?**; só ao abri-lo aparecem o campo **Motivo do cancelamento** (`required`, `minlength=3`, `maxlength=200`) e o botão. `POST /conta/compras/cancelar` manda o motivo ao serviço, que grava o evento na mesma transação do cancelamento e da devolução ao estoque, e a resposta volta para o detalhe do pedido. O cartão da lista e da confirmação mostra apenas o link **Abrir pedido**.
- **Painel**: o formulário de situação no detalhe do pedido tem o campo **Motivo** (obrigatório ao cancelar, opcional nas demais mudanças) e um painel **Histórico** com data, transição ("Pago → Cancelado"), autor ("Cliente" ou "Loja · Felipe") e o motivo entre aspas. `OrderService::historyForOrder()` devolve o histórico em ordem cronológica, com os rótulos prontos, e `adminOrder()` entrega junto do pedido.
- **Banco antigo**: pedidos fechados antes da tabela continuam sem eventos; o painel mostra a data do pedido no topo da lista e o histórico começa na primeira mudança registrada.
- **Testes**: motivo curto e motivo acima de 200 recusados sem gravar evento, cancelamento do cliente e da loja gravando autor e motivo, segundo clique sem duplicar histórico, estoque devolvido junto do evento e as duas telas renderizando o campo e o histórico.
## 36. Recuperação de senha por e-mail

| Rota | Método | Ação |
|---|---|---|
| `/esqueci-a-senha` | GET | Formulário com o e-mail da conta |
| `/esqueci-a-senha` | POST | Gera o link e envia (resposta sempre igual) |
| `/redefinir-senha/{token}` | GET | Formulário de senha nova, se o link valer |
| `/redefinir-senha` | POST | Grava a senha nova e gasta o link |

- **Configuração no `.env`**: `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION` (`tls`, `ssl` ou `none`), `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` e `PASSWORD_RESET_TTL_MINUTES`. Nenhuma conta, host ou senha aparece no código: `Config\Mail::smtp()` lê o arquivo e `MailService` monta a conexão. `MAIL_FROM_ADDRESS` vazio cai no próprio usuário do SMTP, e `MAIL_FROM_NAME` vazio vira "Obsyrium Store".
- **Senha de app do Gmail**: a conta configurada em `MAIL_USERNAME` precisa de verificação em duas etapas e de uma **senha de app** de 16 caracteres (Conta Google → Segurança → Senhas de app). Ela vai em `MAIL_PASSWORD`, sem espaços. Com o campo vazio, o app não tenta enviar: registra `[mail] SMTP sem configuração completa` em `storage/logs/app.log` e a tela continua respondendo a mesma mensagem.
- **Envio**: `App\Services\MailService` usa PHPMailer em SMTP com STARTTLS na 587 (ou SSL na 465), UTF-8 e corpo em HTML + texto. A conta de envio é sempre a autenticada, que é o que o Gmail exige. Falha de envio vira `RuntimeException` com mensagem genérica; o detalhe do servidor fica no log.
- **E-mail**: `resources/views/emails/password-reset.php` desenha o corpo do e-mail com o botão dourado, o link em texto e o aviso de validade, dentro da moldura comum `emails/layout.php` (seção 37). O assunto é "Redefinir sua senha — Obsyrium Store".
- **Tokens**: `password_resets` (migration `2026_11_29_000030_create_password_resets.php`) guarda `token_hash` (SHA-256 do token de 32 bytes), `expires_at`, `used_at` e `created_at`. O token do e-mail nunca é gravado como veio, vale uma vez, por 60 minutos (`PASSWORD_RESET_TTL_MINUTES`, mínimo 5) e um pedido novo apaga os anteriores do mesmo cliente.
- **Relógio**: validade e intervalo de pedido são calculados pelo MySQL (`TIMESTAMPADD` e `TIMESTAMPDIFF` contra `NOW()`), porque o fuso do PHP e o do banco não são necessariamente o mesmo.
- **Sem revelar cadastro**: `PasswordResetService::request()` só age quando encontra conta ativa e não excluída, e só manda um link a cada 60 segundos por conta. A tela responde sempre "Se este e-mail estiver cadastrado…", com conta, sem conta ou com o SMTP fora do ar.
- **Redefinição**: `PasswordResetService::reset()` confere o token no banco, aplica a mesma régua de senha do cadastro (`App\Support\Password`, 8+ caracteres e confirmação igual), grava o hash Argon2id via `UserRepository::updatePasswordHash()` (que também atualiza `password_changed_at`), marca o token como usado e apaga os demais. Depois manda para `/login` com a mensagem de sucesso; entrar com a senha nova já funciona.
- **Telas**: `auth/forgot-password.php` e `auth/reset-password.php` seguem o card de login, com `noindex`. O login ganhou o link "Esqueci minha senha" embaixo do campo de senha.
- **Testes desta entrega**: SMTP falso local aceitando AUTH LOGIN e recebendo o e-mail (remetente, destinatário, assunto, link e HTML), token único e com prazo, pedido repetido sem trocar o token, senha curta e confirmação diferente recusadas, senha nova gravada e login funcionando, link usado duas vezes e link vencido recusados, e-mail sem conta e conta desativada sem token, e SMTP sem senha sem deixar link pendurado. No Gmail, o teste sem credenciais confirmou `STARTTLS 220` e `AUTH LOGIN PLAIN` anunciados na 587.
## 37. Avisos transacionais

| Aviso | Gatilho | Assunto |
|---|---|---|
| Conta criada | `AuthService::register()` depois de gravar a conta | Bem-vindo à Obsyrium Store |
| Pedido recebido | `CheckoutController::place()` depois do commit | Pedido OBS-000000 recebido — Obsyrium Store |
| Pagamento aprovado | `AdminController::changeStatus()` quando a situação vira `pago` | Pagamento aprovado — pedido OBS-000000 — Obsyrium Store |
| Pedido enviado | `AdminController::changeStatus()` quando a situação vira `enviado` | Pedido OBS-000000 enviado — Obsyrium Store |
| Pedido cancelado | `AdminController::changeStatus()` quando vira `cancelado` e `AccountController::cancelOrder()` depois do cancelamento do cliente | Pedido OBS-000000 cancelado — Obsyrium Store |
| Pedido entregue | `AdminController::changeStatus()` quando a situação vira `entregue` | Pedido OBS-000000 entregue — Obsyrium Store |

- **Moldura única**: `resources/views/emails/layout.php` guarda o emblema, a assinatura da marca, o fio dourado, o card e o rodapé. Cada aviso é só o corpo (`account-created.php`, `order-placed.php`, `order-paid.php`, `order-shipped.php`, `order-cancelled.php`, `order-delivered.php`) e entra na moldura por `MailService::renderEmail()`. O resumo de itens, subtotal, entrega e total fica em `emails/partials/order-summary.php`, usado pelos cinco e-mails de pedido.
- **Identidade**: os mesmos tokens do site — fundo `#080707`, card `#141110`, borda `#2a241f`, dourado `#c9a063`, serifada Georgia nas manchetes e Arial no corpo. O emblema e todos os links saem de `APP_URL`, então o mesmo template serve qualquer domínio configurado, sem endereço escrito no código.
- **Dados**: os e-mails de pedido recebem o pedido já montado por `OrderService::orderForUser()` (checkout) ou `OrderService::adminOrder()` (painel), com itens e valores formatados. Nada é recalculado no envio: o que o cliente lê é o que ficou gravado. Todo campo vindo do banco passa por `htmlspecialchars`.
- **Sem travar a resposta**: `App\Support\AfterResponse::run()` registra o envio para depois da resposta. Com PHP-FPM, `fastcgi_finish_request()` entrega o redirecionamento antes de abrir o SMTP. No mod_php (Apache deste servidor), o mesmo módulo fecha a sessão, recolhe os buffers, anuncia o `Content-Length` e faz o flush antes da tarefa — sem isso o `303` do cadastro só chegava depois do SMTP (~4 s) e um segundo clique em "Criar conta" caía numa requisição com o token CSRF já rotacionado pelo login, mostrando a página 403 com a conta criada. Os formulários `.auth__form` também ignoram o segundo envio enquanto o primeiro está a caminho. Falha de envio nunca desfaz cadastro, pedido ou mudança de situação: vira uma linha `[mail]` em `storage/logs/app.log`.
- **Cancelamento**: o aviso sai tanto pelo painel quanto pelo cliente, depois do commit, e lê o motivo do histórico com `OrderService::cancelReasonFromHistory()` — o texto do e-mail é exatamente o que ficou registrado no pedido. A frase de apoio muda conforme a origem: quem cancelou no painel pode ter recebido pagamento antes e é convidado a responder para acertar a devolução; no cancelamento do cliente a mensagem diz que nada será cobrado.
- **Ciclo completo**: pagamento aprovado, envio, cancelamento e entrega saem nas transições que o cliente precisa acompanhar, e só nelas. O aviso de envio usa o código de rastreio apenas se o painel já o tiver salvo; o de entrega não repete o rastreio e convida o cliente a responder se alguma peça não chegou como esperado.
- **Testes desta entrega**: envio real pelo Gmail dos quatro avisos para um endereço de teste, usando o pedido OBS-000063 somente como leitura (1 item, total R$ 119,13) e um código de rastreio fictício só no aviso de envio; nenhum pedido, situação ou estoque foi alterado. O mecanismo de resposta adiada foi verificado em CLI: o script imprime a resposta e só então executa a tarefa. Não foi criada conta de teste na base, então o gatilho do cadastro foi validado pelo método de envio, não por um cadastro real.
- **Teste do aviso de cancelamento**: envio real para o endereço de teste com o pedido OBS-000063 somente como leitura e um motivo fictício, em 4,04 s. `OrderService::cancelReasonFromHistory()` foi exercitado com histórico sintético: a última linha de cancelamento vence e um histórico sem cancelamento devolve string vazia. O gatilho do painel não foi disparado para não cancelar o pedido real — ele chama a mesma função de envio, que já foi testada.
- **Teste do aviso de entrega**: envio real para o endereço de teste com o pedido OBS-000063 somente como leitura e `sendOrderDelivered()`; o gatilho do painel (`enviado` → `entregue`) chama a mesma função, mas não foi disparado para não mudar a situação do pedido real. A moldura e o resumo são os mesmos dos demais avisos.

## 38. Páginas de erro

- **Uma moldura para 403, 404, 405 e 500**: `resources/views/errors/layout.php` monta a página inteira na identidade da loja — marca no topo, número grande em dourado, título, uma frase de contexto, dica e os botões **Voltar para a vitrine** e **Falar com a loja**. Cada erro é só um arquivo curto (`403.php`, `404.php`, `405.php`, `500.php`) que define status, título, mensagem e dica antes de incluir a moldura.
- **Sem depender da sessão**: a página carrega apenas `tokens.css`, `base.css`, `components.css` e `errors.css` (com `?v=` por `filemtime`), sem cabeçalho, carrinho, flash ou consulta ao banco — o erro pode acontecer antes de qualquer uma dessas peças existir.
- **Mensagens**: o 403 mantém o texto de envio inválido (token CSRF vencido ou sessão expirada); o 404 não revela rota nem dado; o 405 só diz que o caminho não aceita aquele envio, e os métodos que aceita vão no cabeçalho `Allow`; o 500 não mostra detalhe técnico, que continua indo para `storage/logs/app.log`.
- **Status HTTP**: cada chamador continua definindo o código (`http_response_code(403/404/405/500)`) antes de incluir a view; a moldura não altera o status.
- **HEAD**: a rota de leitura atende `HEAD` como `GET`; o front controller prende a saída num buffer, manda o tamanho dela em `Content-Length` e descarta o corpo.
- **Acessibilidade**: `main` com `id="conteudo"`, `h1` único, número decorativo com `aria-hidden`, `noindex, nofollow` e os botões empilhados no celular.
- **Testes desta entrega**: 404 real em rota inexistente e 403 real em `POST /cadastro` sem token, ambos com o HTML novo e o status correto; 500 renderizado por inclusão direta da view, sem aviso de PHP; `errors.css` servido com 200.

## 39. Aviso de retorno (toast)

- **Um componente para site e painel**: `resources/views/partials/flash.php` desenha o toast — ícone, título ("Tudo certo" / "Atenção"), mensagem, botão de fechar e barra de progresso. O site inclui o partial no `layouts/site.php` e o painel no `layouts/admin.php`; o tipo `cart` continua com o toast próprio do carrinho.
- **Estilo compartilhado**: as regras do toast saíram de `layout.css` e moram em `components.css`, que os dois layouts já carregam. O painel não depende mais de `.admin-flash` (bloco removido de `admin.css`).
- **Comportamento**: `assets/js/flash.js`, carregado pelos dois layouts, fecha pelo botão e, no sucesso, sozinho em sete segundos; passar o mouse ou focar pausa a contagem e a barra. O erro não fecha sozinho. Com `prefers-reduced-motion`, entram e saída ficam sem animação, mas o fechamento automático continua.
- **No painel**: o toast fica no mesmo lugar do site (canto superior direito, abaixo da barra do admin), com o mesmo visual escuro e dourado, em vez da faixa cinza dentro do conteúdo.
- **Testes desta entrega**: `layouts/admin.php` renderizado com flash de sucesso em CLI, conferindo o markup do toast, `flash.js` versionado e a ausência de `admin-flash`; home conferida com `flash.js`, `components.css` contendo as regras e `layout.css` sem elas.

## 40. Movimentação de estoque

- **Tabela `stock_movements`** (migration `2026_11_29_000031`): uma linha por mudança de saldo, com `variant_id`, `order_id` opcional, `type` (`venda`, `cancelamento` ou `ajuste`), `quantity_delta` (negativo na saída), `balance_after`, `reason`, `actor` (`loja`, `cliente` ou `sistema`), `actor_name` e `created_at`. Os índices cobrem variação + data e pedido.
- **Quem grava**: `App\Repositories\StockMovementRepository::record()` insere dentro da transação que mudou o estoque — se a gravação falhar, a baixa ou a devolução também desfaz. A variação é `ON DELETE CASCADE`; o pedido é `ON DELETE SET NULL`, para o movimento não sumir junto com uma limpeza futura.
- **Venda**: em `OrderService::place()`, cada baixa de `debitStock()` gera um movimento `venda` com a quantidade negativa, o saldo restante, o pedido e o motivo `Pedido OBS-…`; o responsável é `cliente`.
- **Cancelamento**: `returnStock()` devolve as peças e grava `cancelamento` com a quantidade positiva, o saldo novo e o motivo `Pedido cancelado: …`. Quando o admin cancela, o responsável é `loja` e `actor_name` guarda o nome dele; quando o cliente cancela em Minhas compras, é `cliente`.
- **Ajuste manual**: os formulários de saldo do painel (Estoque e tela do produto) ganharam o campo **Motivo** (opcional, até 120 caracteres); em branco vira `Ajuste manual`. `StockService::update()` calcula a diferença entre o saldo novo e o antigo e grava `ajuste` com o nome do administrador logado. Saldo igual não gera linha.
- **Leitura**: `/admin/estoque/movimentacoes` (atalho **Histórico** no topo de Estoque) lista do mais novo para o mais antigo, 20 por página, com data, produto/tamanho, tipo, quantidade com sinal, saldo depois, motivo, responsável (`actor_name` quando é a loja) e link para o pedido. `StockMovementRepository::page()` faz a consulta e a paginação; a página fora do intervalo cai na última.
- **Testes da gravação**: 18 checagens num banco descartável criado só para o teste (todas as migrations aplicadas), cobrindo venda, cancelamento do cliente, cancelamento pela loja e ajuste manual — quantidade, saldo depois, motivo e responsável —, além de saldo igual sem linha e tipo inválido recusado. O banco de teste foi apagado ao final.
- **Testes da tela**: 19 checagens no mesmo tipo de banco descartável, com 25 movimentos: paginação (20 + 5), intervalo exibido, página fora do intervalo, ordem do mais novo para o mais antigo, os três tipos, sinais das quantidades, motivo, responsável, data, links dos pedidos e estado da página 1. A view foi renderizada diretamente; a rota sem sessão responde 303 para `/admin/login`.

## 41. Testes automatizados

- **Onde ficam**: `tests/`, com PHPUnit 11 (`phpunit.xml` e `composer.json`). `composer test` roda `vendor/bin/phpunit`. O bootstrap (`tests/bootstrap.php`) apaga as tabelas do banco de teste e aplica todas as migrations; o `Tests\Support\TestCase` limpa os dados antes de cada caso. `Tests\Support\Fixtures` cria cliente, administrador, produto com estoque, endereço e item de carrinho.
- **Banco descartável**: o mesmo usuário do `.env`, mas num banco separado — padrão `obsyrium_store_test`, trocável por `TEST_DB_DATABASE`. O nome precisa terminar em `_test` e ser diferente de `DB_DATABASE`; se não for, a suíte para antes de qualquer escrita. Criar uma vez:

  ```sql
  CREATE DATABASE obsyrium_store_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  GRANT ALL ON obsyrium_store_test.* TO 'obsyrium'@'localhost';
  ```

- **Cobertura atual (361 testes, 4.046 asserções)**:
  - **Pedidos**: fechamento com baixa de estoque e movimento de venda, carrinho esvaziado e totais gravados; recusa por saldo insuficiente e por produto fora de linha; cancelamento pelo cliente e pela loja devolvendo estoque e registrando histórico; pedido pago que o cliente não pode cancelar; transição de situação inválida recusada; **checkout concorrente da última peça** em dois processos separados, repetido três vezes, com só um pedido fechando, estoque zerado, uma única venda no histórico e o carrinho do perdedor intacto; e **corrida pelo último uso do cupom** entre dois compradores com produtos, variantes e estoques distintos, parados dentro da transação antes de travar o cupom (`tests/Support/BarrierPdo.php`), com um pedido, um resgate, uma venda no histórico e o carrinho do recusado intacto (`tests/Support/checkout-worker.php`).
  - **Carrinho**: limite de 5 por item somando o que já está no carrinho, recusa acima do disponível já descontando `reserved`, item esgotado, produto fora de linha, atualização/remoção, persistência do carrinho do cliente no banco e fusão do carrinho de visitante no login — sem duplicar linha e respeitando limite e estoque.
  - **Conta**: perfil com telefone normalizado e telefone apagado, recusa de nome/telefone inválidos, troca de e-mail com senha atual e unicidade, troca de senha com senha atual e recusa de repetir a antiga, primeiro endereço principal, posse do endereço em edição/remoção, troca do principal e promoção de outro ao remover o principal. Pela HTTP, `/conta`, `/conta/compras` e `/conta/enderecos` sem sessão caem em `/login`; exclusão e exportação sem CSRF ou com token errado respondem 403 sem alterar conta, endereço ou carrinho; exportação com CSRF entrega o JSON sem o hash da senha.
  - **Privacidade (LGPD)**: exportação com conta, endereços e pedidos sem o hash da senha; exclusão exigindo senha e a palavra EXCLUIR; bloqueio enquanto há pedido em andamento; e anonimização de nome, CPF, telefone, e-mail e senha, apagando endereços e carrinho e mantendo o pedido fechado com endereço genérico.
  - **Contato**: validação dos campos com e-mail opcional, honeypot que finge sucesso sem gravar, telefone normalizado, origem contato/ideia, limite de cinco envios por IP na janela, filtros, lida/não lida, lixeira, restauração e exclusão definitiva, além dos canais de WhatsApp e Instagram.
  - **Pedidos (complemento)**: código de rastreio validado e gravado, histórico e detalhe restritos ao dono do pedido e situações em aberto deixando de contar depois de entregue.
  - **Redefinição de senha (limite)**: novo pedido dentro de 60 segundos mantém o mesmo token e não manda outro e-mail; depois da janela, o token é trocado e o anterior deixa de valer.
  - **Frete**: taxa e prazo por estado, estado sem taxa (grátis, prazo a combinar), frete grátis a partir do valor configurado, CEP convertido em UF com queda para o estado informado, retirada como segunda opção, Melhor Envio sem conta conectada caindo na tabela e peso do carrinho (ou pacote mínimo).
  - **Redefinição de senha**: pedido para e-mail inexistente ou conta inativa não cria token nem abre SMTP; e-mail com link válido gera token de uso único (SMTP local no teste), troca a senha e invalida o link; token expirado é recusado; conta desativada depois do pedido não usa mais o link; senha fraca/confirmação diferente não consome o token. Pela HTTP, e-mail existente e inexistente devolvem a mesma resposta e o link do e-mail abre a tela; POST sem token CSRF ou com token errado responde 403 sem trocar a senha; link expirado redireciona para o pedido e também não pode ser postado.
  - **Painel (HTTP real)**: servidor embutido com o banco de teste (o roteador também recusa banco sem `_test` ou igual ao da loja); todas as rotas `/admin/*` sem sessão respondem 303 para `/admin/login`; POST de login e de ação sem token ou com token errado respondem 403; com token válido a ação passa; administrador desativado tem a sessão encerrada pelo middleware.
  - **Estoque**: ajuste com movimento (quantidade, saldo, motivo e responsável), saldo igual sem linha, saldo abaixo do reservado, números negativos e acima do máximo, saldo defasado, paginação do histórico e tipo de movimento inválido.
  - **Autenticação**: cadastro válido com sessão aberta, validações de CPF/senha/termos, mensagem igual para e-mail desconhecido e senha errada, bloqueio depois de cinco falhas, conta inativa, login de administração e sessões de cliente e admin separadas.
- **Checkout (HTTP real)**: visitante sem item volta ao carrinho e com item cai em `/login?compra=1`; POST sem token ou com token errado responde 403 sem criar pedido nem esvaziar o carrinho; POST válido grava o pedido com totais e baixa de estoque, esvazia o carrinho, redireciona para `/pedido/{número}/confirmacao` e dispara o aviso de pedido recebido pelo SMTP local; a confirmação abre para o dono, responde 404 para outro cliente e 303 para quem não está logado; POST sem o `checkout_token` da renderização atual (aba antiga ou página refeita) volta para revisão sem gravar nada, e valores de total, desconto ou frete enviados pelo navegador são ignorados.
- **Upload de imagens (HTTP real, multipart)**: foto de produto grava arquivo com nome sorteado, linha com descrição automática e posição, recusa conteúdo que não é imagem e o nono envio, atualiza a descrição respeitando o limite de 160 caracteres, sobe e desce a ordem e apaga linha e arquivo juntos; foto do topo cria o slide ativo, apaga só o que o teste criou e recusa o sétimo envio.
- **E-mails transacionais (SMTP local)**: pedido recebido com itens, subtotal, entrega, total e link de compras; pagamento aprovado; envio com e sem código de rastreio; cancelamento pela loja (motivo e devolução) e pelo cliente (sem cobrança); entrega; conta criada com o endereço de acesso; SMTP sem configuração e conexão recusada viram mensagem genérica, sem vazar host ou porta.
- **Criptografia e CPF**: ida e volta do texto cifrado com versão de chave e nonce novo a cada gravação, payload adulterado/truncado/sem versão e versão de chave desconhecida recusados, texto cifrado com contexto abrindo só no próprio campo e gravação antiga sem contexto ainda legível, índice cego determinístico e separado por contexto, `cpfIndex` ignorando pontuação, `decodeKey` recusando chaves fora de 32 bytes e `generateKey` gerando chave utilizável; validação de CPF com e sem pontuação, dígito verificador errado, dígitos repetidos e tamanho inválido, além de `digits` e `format`.
- **Condições de pagamento**: padrões de instalação nova, persistência tipada das seis chaves, valores corrompidos caindo no padrão, recusa de percentual fora de 0–100, parcelas fora de 1–12, parcela mínima zero/negativa/acima do teto, booleanos que não são `0`/`1`, arrays e campo ausente, exigência de ao menos uma modalidade ligada, gravação recusada desfazendo a transação sem deixar chave pela metade e descrição da auditoria com valor anterior → novo; no painel (HTTP real), página com campos, provedor, moeda, validade e o aviso de gateway não integrado, menu só para administrador, 403 para operador e para POST sem CSRF, 303 para visitante, salvamento com auditoria (autor, data e mudança) e formulário inválido sem gravar nem auditar. Na vitrine, desconto do Pix em centavos (5%, 10% e zero), parcela mínima escondendo o parcelamento sem esconder o pagamento à vista, cartão desligado removendo o “sem juros”, Pix desligado sumindo da home, do catálogo e da página do produto, e mudanças refletidas em todas elas; a leitura de `settings` acontece uma vez por requisição.
- **Cabeçalhos de segurança (HTTP)**: vitrine, 404 e login do painel com a mesma política de conteúdo, `nosniff`, `DENY`, `Referrer-Policy`, `Permissions-Policy` e `Cross-Origin-Opener-Policy`; HSTS ausente sob HTTP; nenhum `<script>` executável sem `src` no HTML.
- **Cadastro e sessão (endurecimento)**: mesma resposta para e-mail e CPF repetidos (sem gravar a segunda conta), limite de dez cadastros válidos por IP e cota não gasta por campo inválido, hash falso nunca aceitando senha; modo estrito de sessão, cookie com prefixo `__Host-` sob HTTPS, expiração por inatividade e por vida máxima com identificador novo, e relógio reiniciado no login.
- **Catálogo e vitrine (serviço)**: só produto ativo entra; categoria principal traz as filhas e deixa as irmãs de fora; subcategoria é exata e a de outra mãe é ignorada; filtros de tamanho (exigindo saldo), cor e disponibilidade; faixa de preço lida como dinheiro, com pontas trocadas quando invertidas e zero valendo "sem limite"; busca em nome, cor, material, descrição e nome da categoria, com `%` e `_` procurados como texto; ordenação por novidades, preço e nome; paginação com página fora do intervalo caindo na última; contagem da árvore contando uma vez o produto ligado à mãe e à filha; menor/maior preço e total só de ativos; estado preso à categoria do caminho.
- **Vitrine (HTTP real)**: `/catalogo?categoria=` responde 301 para `/categoria/{slug}` levando o resto da query e descartando a página; subcategoria pedida só pela filha responde 301 para o caminho com a mãe; mãe errada, categoria inexistente e categoria desativada respondem 404; produto ativo abre com estoque por tamanho e etiqueta de últimas unidades, esgotado mostra o aviso e produto descontinuado ou inexistente responde 404; catálogo filtra por cor e mostra o estado vazio da busca; home mostra só as fotos ativas do topo, na ordem da coluna, e a vitrine fica nas oito mais novas.
- **Páginas institucionais**: conteúdo lido do banco (título, introdução, blocos, lista e link) e página sem linha respondendo 404; `renderBody` separando parágrafos e linhas, montando listas, transformando link interno, externo e âncora em `<a>`, escapando HTML antes de qualquer tag e deixando `javascript:` e `data:` como texto; blocos na ordem gravada.
- **Sitemap e robots**: rotas fixas, páginas do banco com `lastmod`, categorias ativas (filha no caminho da mãe) e produtos ativos; categoria desativada, produto fora de linha e filha de mãe desativada ficam de fora; `robots.txt` em texto com `Disallow` e a linha do sitemap; `sitemap.xml` em XML com os endereços a partir do `APP_URL`.
- **Exportação CSV de pedidos**: BOM, cabeçalho separado por ponto e vírgula, número, cliente, situação, valores em reais com vírgula, cidade e UF; nome de cliente começando com `=` sai com apóstrofo, para a planilha não executar fórmula; filtros de situação, busca por número, nome e e-mail e intervalo de datas, com data que não existe virando filtro vazio.
- **Dashboard**: só pedido pago, enviado ou entregue conta pedidos, peças e faturamento; cliente ativo é contado e inativo/deletado fica fora; a janela de meses mantém mês sem venda zerado e o total geral não é limitado por ela; alerta de estoque usa o disponível (`quantity - reserved`), ignora produto fora de linha e traz contagem e primeiros itens de baixa e esgotado; a página `/admin` mostra o faturamento já formatado.
- **Conteúdo do painel**: cabeçalho da página com limites de tamanho, bloco recusando texto vazio, link sem par, esquema perigoso e texto acima do limite, bloco de outra página recusado, mover/remover renumerando posições; textos do topo com par botão/link obrigatório, limites de cada campo, ordem renumerada e remoção apagando o arquivo da foto. Pela HTTP: página e blocos gravados pelas rotas, guia de medidas salvo pelo painel aparecendo na página do produto, e slide salvo e removido com o arquivo.
- **Guia de medidas**: tabela só com tamanhos que têm pelo menos uma medida, número inteiro entre 20 e 150 cm validado sem gravar nada no erro, e campo vazio gravado como `NULL` em vez de zero.
- **Melhor Envio (OAuth e cotação)**: endereço de autorização com escopo, `state` e retorno; credencial ausente recusada; troca de código guardando os tokens cifrados e explicando código já usado ou credencial recusada; renovação automática do token; desconexão apagando tudo; cotação lida por transportadora, descartando linha sem preço ou com erro; cache servindo a cotação com a API fora do ar; CEP de origem/destino e carrinho vazio recusados. A API oficial é substituída por `tests/Support/melhor-envio-server.php`, sem chamada externa.
- **OAuth do Melhor Envio (HTTP)**: rotas exigindo a sessão do painel; conexão sem Client ID/Secret diz o que falta; com credenciais, leva ao painel do Melhor Envio com `redirect_uri` do próprio host e `state` de 32 hex; callback sem código, com `state` repetido, sem `state` guardado ou com autorização recusada devolve o aviso certo e volta ao frete; desconexão apaga os tokens; o teste de credenciais exige os dois campos.
- **Sessão e middleware**: cookie `HttpOnly`, `SameSite=Lax` e `Secure` só sob HTTPS; login regenera o identificador e troca o token CSRF; cliente e administrador independentes (sair de um não fecha o outro); logout limpa e destrói a sessão; flash lido uma vez; cliente ativo resolvido, desativado e excluído esquecidos no meio da sessão, administrador desativado deslogado e identidade antiga zerada a cada requisição. Pela HTTP, conta desativada ou excluída cai em `/login` na requisição seguinte.
- **Router**: rota fixa, um e dois parâmetros, consulta na URL ignorada, barra final e método em qualquer caixa; rota inexistente e método errado não despacham; a primeira rota vence; parâmetro não atravessa barra; handler sem classe/método e chave não fechada recusados com exceção.
- **SEO**: canônico absoluto a partir do `APP_URL` e relativo sem ele; descrição sem tags, com espaços colapsados, queda para o padrão e corte em 160 caracteres contando acento; dados estruturados do produto com preço, moeda, disponibilidade e imagens canônicas; áreas privadas fora do índice.
- **AfterResponse**: em processo separado, a tarefa roda depois do corpo (o `corpo` sai antes e o arquivo é gravado depois) e uma tarefa que lança exceção não muda a resposta nem o código de saída, deixando o registro no log.
- **CRUD de produtos (HTTP)**: cadastro com nome, endereço, cor, material, peso, preços, subcategoria, tamanhos, saldo por tamanho e foto no mesmo POST — preço em centavos, SKU `SLUG-TAMANHO`, vínculo de categoria, arquivo no disco e aviso de modelo criado; validações de nome, endereço, cor, material, peso, preço, saldo e categoria devolvendo o formulário sem gravar; endereço de outro produto recusado; foto falsa mantém o modelo e avisa; edição trocando campos, tirando da loja e movendo a categoria; subcategoria como raiz e filha de outra mãe recusadas; rotas exigindo sessão e CSRF.
- **CRUD de categorias (HTTP)**: raiz e subcategoria com slug automático e posição; nome curto, slug repetido, subcategoria sem mãe e neta recusados; edição renomeando (muda o slug), escondendo da loja e recusando categoria dentro dela mesma ou que tem filhas; subir/descer entre irmãs; exclusão só de categoria vazia, com bloqueio por subcategoria e por produto; sessão e CSRF exigidos.
- **Backup e restauro**: dump do banco de teste, banco esvaziado e restore devolvendo cliente, endereço, produto, preço e estoque; retenção deixando só o número configurado de arquivos; restore recusando o banco da loja sem `--force`; cópia para fora do servidor feita e falha de envio interrompendo o comando sem apagar o arquivo local. O arquivo de credenciais do cliente só desativa o TLS (`ssl=0`) quando `DB_HOST` é `localhost`, `127.0.0.1` ou `::1`, porque o MariaDB 10.10+ tenta TLS por padrão e o banco local não usa TLS. Para host remoto o cliente negocia TLS normalmente, sem desativação nem fallback inseguro automático. A regra fica em `Config\Database::mysqlClientsDisableTls()` e vale para backup e restore.
- **Ambiente de produção**: `bin/check-env.php` aprovando um `.env` completo e recusando debug ligado, URL sem HTTPS e usuário de migrations igual ao da aplicação.
- **Seeder sem DDL**: seed rodando com o usuário da aplicação no banco de teste (duas vezes seguidas, sem `TRUNCATE`), preenchendo 2 categorias, 8 produtos, 40 variações e 40 linhas de estoque, e recusando um banco que não termina em `_test`/`_restore`.
- **Papéis do painel**: operador abrindo dashboard, pedidos, estoque, clientes e mensagens, e recebendo 403 em catálogo, conteúdo, frete, equipe e auditoria; escrita no catálogo barrada mesmo com token CSRF válido; ajuste de estoque liberado; menu escondendo o que o papel não abre e mostrando o papel na barra; toda ação pública do `AdminController` com permissão no mapa (teste por reflexão) e chamando `admin()` com essa mesma permissão (teste lendo o arquivo).
- **Auditoria**: criação de produto e de categoria, edição de categoria, cabeçalho de página, bloco e guia de medidas deixando a linha correspondente, com o id do alvo em `target_id`.
- **Auditoria de frete, contato e mensagens**: salvar a tabela de frete e os canais de contato, mover uma mensagem para a lixeira e apagá-la de vez, conferindo ação, alvo e descrição em `admin_audit_logs`.
- **Dados da loja e etiqueta**: validação de CEP, UF, CNPJ/CPF e campos obrigatórios; tela do painel salvando com auditoria `loja.dados` e recusando operador; etiqueta com remetente, destinatário, peças e rastreio, 404 para pedido inexistente e `no-store`.
- **Troca de senha do painel**: senha atual exigida, régua de senha (8 caracteres e confirmação), recusa de senha igual à antiga, sessão girada no sucesso, auditoria `conta.senha` e CSRF obrigatório; operador troca a própria senha; cinco erros de senha atual no par conta + IP travam o formulário por 15 minutos, mesmo com a senha certa.
- **Cupons**: porcentagem e valor fixo calculados sobre o subtotal, mínimo de compra, janela de datas, limite de usos contado por pedido, primeira compra, código sem diferenciar maiúsculas, aplicação/remoção no checkout, pedido com desconto e redenção gravados, cupom vencido derrubado ao abrir a página, painel com cadastro, uso por cupom e ativar/desativar, permissão só de administrador, auditoria, CSRF e bloqueio depois de oito códigos errados (o código certo também é recusado no bloqueio).
- **Login com Google**: URL de autorização com `state`, `redirect_uri` e escopo; troca de código e leitura de perfil com transporte simulado; recusa de e-mail não verificado, de resposta HTTP com erro e de loja sem credenciais; conta só entra se existir, estiver ativa e não anonimizada; redirecionamento com `state`, callback sem código, `state` de uso único e botão desligado sem credenciais.
- **Avaliações**: nota de 1 a 5 e comentário de 10 a 1000 caracteres, exigência de compra não cancelada, uma avaliação por cliente por peça, envio logado com CSRF, avaliação pendente escondida da página, aprovação/recusa no painel com auditoria, média e lista só com aprovadas, primeiro nome como autor, operador moderando e visitante sem formulário.
- **Clientes no painel**: lista com busca, pedidos e total gasto; ficha com CPF e telefone mascarados (`***.***.***-25`, `(11) *****-8888`) sem o documento cru na página, endereço decifrado e pedidos; desativar mantendo a conta e reativar; cada mudança deixando linha na auditoria.
- **Equipe e auditoria**: criação de acesso com papel e senha em hash, validação de nome, e-mail e senha, e-mail repetido recusado; troca de papel de outra pessoa registrada; ninguém desativa ou rebaixa a própria conta; auditoria listando e filtrando as ações com autor e IP.
- **Dependência**: a suíte precisa de `ext-dom`/`ext-xml` no PHP (no Debian, `php8.2-xml`) e dos binários `mysqldump` e `mysql` para o teste de backup.
- **Antes do push**: o hook versionado `.githooks/pre-push` roda `php -l` em todo PHP versionado e depois `composer test` contra `obsyrium_store_test`; qualquer falha aborta o push. Ative uma vez por clone com `git config core.hooksPath .githooks` (já ativo no servidor). O hook exige `vendor/bin/phpunit` instalado (`composer install`, sem `--no-dev`). Em produção operada como root, ele define `COMPOSER_ALLOW_SUPERUSER=1` só para o Composer. Para testar sem enviar nada: `git hook run pre-push`.
- **CI (GitHub Actions)**: `.github/workflows/ci.yml` roda em push e pull request para `main`, com PHP 8.2 e MariaDB 10.11: `composer install` a partir do `composer.lock` (com cache), `php -l` em todo PHP versionado, `composer audit` e `composer test`. O ambiente é criado só para a execução — `obsyrium_store` e `obsyrium_store_test` num MariaDB descartável, usuário próprio e `APP_KEY`/`APP_INDEX_KEY` geradas na hora — e o bootstrap continua sendo o mesmo da suíte. A auditoria é bloqueante e está limpa com o PHPMailer 7.4.1; o workflow está aprovado no GitHub Actions. O hook `.githooks/pre-push` continua valendo para o push local.

## 42. Papéis, clientes e auditoria

### 42.1 Papéis

| Papel | Abre | Não abre |
|---|---|---|
| `admin` (Administrador) | tudo, incluindo equipe e auditoria | — |
| `operador` (Operador) | dashboard, pedidos, estoque, clientes (leitura) e mensagens | catálogo, categorias, conteúdo, frete, equipe e auditoria |

O papel fica em `admins.role`. Contas criadas antes da migration `000035` continuam como `admin`.

A permissão é por capacidade, não por rota: `App\Support\AdminRole` guarda o mapa ação → capacidade, e cada ação do `AdminController` chama `admin('<capacidade>')` de forma explícita antes de qualquer leitura. Quem lê o método vê o que ele exige, sem depender de pilha de chamadas.

Os helpers privados não repetem a conferência: a ação é o único lugar que declara a capacidade, e um teste garante que nenhum método privado volte a chamar `admin()`. Dois testes cuidam do mapa: `AdminPermissionTest` percorre o controller por reflexão e falha se aparecer ação pública sem capacidade declarada; outro lê o arquivo e exige que cada ação chame `admin()` **com a capacidade do mapa**, para código e mapa não divergirem. O menu lateral usa as mesmas capacidades, então o link escondido é conveniência; a proteção está no controller.

### 42.2 Clientes

`/admin/clientes` lista por nome ou e-mail com quantidade de pedidos e total comprado (pedido cancelado não conta). `/admin/clientes/{id}` mostra a ficha: contato com **CPF e telefone mascarados**, endereços decifrados e os últimos 20 pedidos.

Desativar a conta grava `users.is_active = 0` sem apagar nada: o `AuthenticationMiddleware` encerra a sessão do cliente na requisição seguinte e os pedidos continuam presos à conta (`ON DELETE RESTRICT`). Conta excluída pelo próprio cliente aparece como “Conta excluída” e não pode ser reativada por aqui.

### 42.3 Auditoria

`/admin/auditoria` mostra as ações gravadas em `admin_audit_logs`, com filtro por tipo. Cada linha guarda o autor (id e e-mail copiado), a ação, o alvo, a descrição, o IP e o horário. A tabela é só de acréscimo — nenhum fluxo do painel edita ou apaga um registro.

O que entra hoje: produto (criação e edição), categoria (criação, edição e exclusão), pedido (situação e rastreio), ajuste de estoque, conteúdo do site (cabeçalho de página, blocos, guia de medidas, topo da home e canais de contato), frete (tabela e conexão/desconexão do Melhor Envio), mensagens (lida/não lida, lixeira, restauração e exclusão), situação de cliente, equipe (criação, papel e acesso) e dados da loja. O registro só acontece depois de a mudança dar certo: tentativa recusada não gera linha.

## 43. Dados da loja e etiqueta de envio

### 43.1 Dados da loja

`/admin/loja` guarda razão social, CNPJ/CPF, telefone e endereço do remetente em `settings` (chaves `store_*`). É o bloco que vai impresso na etiqueta para o pacote voltar se a entrega falhar — não confundir com o CEP de origem da aba Frete, que serve só para cotação.

A capacidade é `loja.gerir`, exclusiva de `admin`: o operador não muda o remetente. A validação confere nome e endereço, CEP de oito dígitos (`Cep::isValid`), UF na lista de `ShippingService::STATES`, telefone de 10 a 13 dígitos e CNPJ/CPF pelos dígitos verificadores — documento e telefone são opcionais. Toda gravação deixa uma linha `loja.dados` na auditoria.

### 43.2 Etiqueta de envio

`/admin/pedidos/{number}/etiqueta` imprime a folha que vai colada no pacote: remetente vindo dos dados da loja, destinatário em corpo grande (do endereço copiado no pedido, não do perfil atual), pedido, peças, entrega e rastreio quando houver. Sai pelo layout de impressão (`layouts/print.php`, CSS em `print.css`), aberta em outra aba pelo botão **Etiqueta** ao lado da lista de separação.

A rota usa `pedidos.ver` (o operador imprime), responde `404` para número inexistente e manda `Cache-Control: no-store`. Loja sem cadastro ainda imprime a folha, com um aviso no lugar do remetente.

## 44. Conta do administrador

`/admin/conta` mostra nome, e-mail e papel (só leitura) e o formulário de troca de senha. A capacidade é `painel.ver`: administrador e operador trocam a própria senha; mudar papel ou acesso de outra pessoa continua sendo assunto da aba Equipe.

A senha atual é exigida mesmo com a sessão aberta — é o que impede um navegador destravado de virar troca de senha. A senha nova passa pela mesma régua de `Password` usada no cadastro (8 caracteres e confirmação igual) e precisa ser diferente da atual. No sucesso, `AdminRepository::updatePassword` grava Argon2id, `Session::loginAdmin` gira o id da sessão e o token CSRF (cookie copiado antes da troca deixa de valer) e a mudança vira linha `conta.senha` na auditoria.

A verificação em duas etapas foi avaliada e ficou de fora: entra quando o login do painel for endurecido de novo, junto com o domínio próprio.

Como o formulário recebe a senha atual, ele também é um alvo de adivinhação: cinco erros no par conta + IP, em quinze minutos, travam novas tentativas — inclusive a que traria a senha certa — e acertar limpa o contador. As falhas ficam em `admin_password_attempts`, em tabela própria, para não misturar com o bloqueio de login de outras contas.

## 45. Cupons de desconto

Cupom tem código (salvo em maiúsculas), tipo — porcentagem ou valor fixo —, valor, mínimo de compra, limite de usos, janela de datas e a opção de valer só na primeira compra. O desconto incide sobre o subtotal das peças, nunca sobre o frete, e o frete grátis continua sendo decidido pelo subtotal antes do desconto.

No checkout o cliente digita o código e o servidor confere na hora: cupom desconhecido, desativado, fora da janela, abaixo do mínimo, esgotado ou de primeira compra recusado viram mensagem no topo da página. O código aplicado fica na sessão, é reconferido a cada visita (se o carrinho mudou e o cupom deixou de valer, ele cai sozinho) e pode ser removido. Como o aviso do topo tem um slot só, a queda do cupom não grava por cima de um aviso que já estava esperando a página (`Session::hasFlash()`): a mensagem de boas-vindas do login/cadastro continua na frente e a saída do cupom aparece numa linha discreta no resumo (`O cupom X saiu do pedido. Este cupom expirou.`, `.checkout__coupon-note`). Sem aviso na frente, o erro continua no topo, como antes. No fechamento do pedido a linha do cupom é travada (`FOR UPDATE`) e o limite de usos é conferido numa leitura travada dos resgates, não no retrato que a transação já tinha: o REPEATABLE READ do MariaDB não deixa a contagem enxergar o resgate que outra compra acabou de gravar, e dois checkouts simultâneos consumiriam o último uso duas vezes.

No fechamento, `OrderService` confere o cupom de novo com a linha travada dentro da transação — é o que impede dois pedidos passarem pelo último uso — e grava `coupon_id`, uma cópia de `coupon_code`, `discount_cents` e o total já com o desconto. O uso vira uma linha em `coupon_redemptions`, com chave única por pedido, e é essa contagem que alimenta o limite. O pedido guarda a cópia do código justamente para o histórico continuar legível se o cupom for desativado.

O painel em `/admin/cupons` (capacidade `cupons.gerir`, só administrador) lista os cupons com o uso de cada um e cadastra novos na mesma tela. Não existe remover: desativar tira do checkout e preserva o histórico. Criação e mudança de situação viram `cupom.criado` e `cupom.situacao` na auditoria.

O formulário de cupom também não pode virar oráculo: cada erro responde com um motivo diferente, e quem varre códigos descobre o que existe e qual a regra de cada um. Oito erros por conta + IP em quinze minutos travam o formulário — inclusive para o código certo —, em `coupon_attempts`; acertar limpa o contador. O limite é um `CouponThrottle`, separado do serviço de cupom.

## 46. Avaliações de produto

Só cliente logado avalia, e só quem já comprou a peça: `ReviewService::hasPurchased` procura um pedido do cliente, não cancelado, com o produto entre os itens. A regra evita nota de quem nunca recebeu a peça e é a mesma que a página usa para mostrar ou esconder o formulário — o POST repete a checagem, porque esconder o campo não é proteção.

A nota vai de 1 a 5 e o comentário de 10 a 1000 caracteres. Cada cliente avalia a mesma peça uma vez (chave única em `product_reviews`), então a média não sobe por repetição. Toda avaliação nasce **pendente**: a página do produto lista só as aprovadas, com média e primeiro nome do autor; o comentário completo e o e-mail ficam no painel.

A moderação vive em `/admin/avaliacoes` (capacidade `avaliacoes.gerir`, administrador e operador), com abas por situação e contagem. Aprovar publica na vitrine e recusar mantém o registro fora dela; as duas decisões viram `avaliacao.aprovada` e `avaliacao.recusada` na auditoria.

## 47. Login com Google

O fluxo usa **authorization code**. `/login/google` gera um `state` de 64 caracteres hexadecimais, guarda na sessão com o destino (`/checkout` quando veio da porta do checkout), e manda o visitante para `accounts.google.com`. O callback confere o `state` em `hash_equals`, apaga antes de decidir (uso único), trata `error=access_denied` como cancelamento e só então troca o código por token e busca o perfil. Antes de redirecionar, o carrinho de visitante é mesclado na conta: quem entrou pelo Google com peças no carrinho cai no `/checkout` com os itens, nunca numa tela vazia.

O transporte HTTP usa streams (`file_get_contents` com contexto), como o Melhor Envio — cURL não é pré-requisito da loja —, e continua injetável para os testes.

Duas regras de segurança:

- **e-mail verificado**: `email_verified` precisa ser verdadeiro; sem isso não há prova de posse do endereço;
- **conta existente e ativa**: conta desativada ou anonimizada (LGPD) recebe mensagem própria e não entra.

E-mail sem conta não vira cliente pela metade. O callback guarda na sessão o e-mail e o nome que o Google confirmou e leva para `/cadastro/google`, uma tela que pede apenas CPF, telefone e o aceite dos termos. O e-mail não é campo do formulário (qualquer um poderia trocá-lo por um endereço sem prova de posse), a senha nasce aleatória — a entrada dessa conta é pelo Google, e quem quiser também usar senha cria uma pela recuperação de senha —, `email_verified_at` fica preenchido, o carrinho de visitante é mesclado na conta nova e a volta é o `/checkout`. O consentimento pendente vale 30 minutos (`GoogleSignupService`); CPF já usado responde com a mesma mensagem neutra do cadastro por formulário.

### O que depende de credenciais

Sem `GOOGLE_CLIENT_ID` e `GOOGLE_CLIENT_SECRET` o botão continua desabilitado com o aviso "em breve" e as duas rotas respondem “Login com Google ainda não está configurado nesta loja.” — nada quebra. Para ligar, no Google Cloud:

1. criar um projeto e configurar a tela de consentimento (externo, escopos `email` e `profile`);
2. criar um cliente OAuth do tipo **Aplicativo da Web**;
3. cadastrar as URIs de redirecionamento autorizadas: `http://localhost/login/google/callback` para desenvolvimento e `https://SEU-DOMINIO/login/google/callback` para produção (uma por ambiente, exatas);
4. copiar as duas chaves para o `.env` do servidor e limpar o cache de configuração.

Se `APP_URL` não for o endereço pelo qual o navegador acessa a loja, defina `GOOGLE_REDIRECT_URI` explicitamente. `GOOGLE_TOKEN_URL` e `GOOGLE_USERINFO_URL` existem só para apontar a um proxy; deixe vazias.

**Não testado com o Google de verdade**: a suíte cobre a montagem da URL, a troca de código com transporte simulado, as recusas e as guardas de sessão. O ida-e-volta real (consentimento, callback com `code` válido, login efetivo) só pode ser conferido depois das credenciais.


## 48. Navegação e apresentação do painel

O menu do painel é montado em `resources/views/layouts/admin.php` a partir de uma lista única de itens, cada um com rótulo, endereço, permissão, **grupo** e **ícone**. A ordem dos grupos é a ordem da lista: Visão geral, Vendas (pedidos, clientes, cupons, avaliações), Catálogo (estoque, categorias, guia de medidas), Conteúdo (página inicial, páginas, contato, mensagens), Operação (frete, loja, equipe, auditoria) e Conta. O `array_filter` por `AdminRole::allows` continua sendo o que decide o que aparece — o agrupamento não afrouxa permissão nenhuma.

Cada página abre com o nome do grupo no `admin-head__eyebrow`, então o cabeçalho, o item marcado no menu e o endereço contam a mesma história.

**No celular** a coluna lateral vira uma gaveta: o botão "Menu" da barra abre, o fundo escuro ou o "Fechar" fecha. A gaveta é um `checkbox` escondido com `label`, então funciona sem JavaScript; no desktop o botão e o fundo somem e a coluna fica fixa. Com a gaveta aberta o conteúdo de trás não rola (`body:has(...)`).

**Estados vazios** usam `resources/views/partials/admin-empty.php`: ícone, título e, quando existe próximo passo, um botão. Cada tela monta o array `$vazio` (`titulo`, `texto`, `acao`, `icone`) antes do `require`. Busca sem resultado ganha "Limpar busca"; lista sem registro aponta para o cadastro.

As tabelas ganharam cabeçalho fixo, zebra discreta e o mesmo realce de linha no hover; os rótulos e as ajudas dos formulários do painel ficaram um tom mais claros, porque são lidos o tempo todo. O dashboard abre com quatro atalhos (novo modelo, pedidos, estoque e mensagens, com o contador de não lidas).

Nada disso muda rota, permissão ou regra de negócio: é apresentação. `tests/Feature/AdminNavigationTest.php` confere os grupos, o item atual marcado, o botão da gaveta e o estado vazio dos pedidos.

### Página por página

- **Pedido**: o detalhe abre com a linha de etapas (aguardando pagamento → pago → enviado → entregue), a atual destacada e as anteriores marcadas como cumpridas; cancelado troca a linha por uma faixa vermelha. O e-mail do cliente virou link.
- **Avaliações**: nota em estrelas (com rótulo para leitor de tela), situação como selo colorido e estado vazio próprio por filtro.
- **Cliente**: a ficha abre com "Enviar e-mail"; contato em lista de rótulo e valor, não em campos com cara de formulário.
- **Contato**: canais e mensagens em painéis iguais aos do resto do painel. A seção mostra as cinco mensagens mais recentes e o total, com link para a caixa completa — antes ela era sempre vazia, porque o controller não passava as mensagens para a view. A data passou a usar um formatador local, que também faltava na view.
- **Minha conta**: dados de acesso em lista de rótulo e valor, deixando claro que nome, e-mail e papel não são editáveis ali.
- **Mensagens**: no celular cada mensagem vira cartão, com contato, texto e ações na vertical.

### Fluxo das telas de catálogo, conteúdo e frete

- **Categorias**: a tela abre com o resumo do catálogo (principais, subcategorias, produtos vinculados e quantas estão fora da loja). "Nova categoria" virou um bloco recolhível — abre sozinho quando há erro no formulário ou quando ainda não existe categoria nenhuma.
- **Página inicial**: com fotos no topo, a galeria vem primeiro e "Adicionar foto" fica recolhido, mostrando "N de 6 no topo"; sem foto, o envio aparece aberto. A contagem também aparece no título da seção.
- **Páginas**: cada bloco mostra título e começo do texto sempre visíveis, com o editor recolhido em "Editar texto"; bloco com erro abre o editor automaticamente. A ordem e o apagar continuam no cabeçalho do bloco.
- **Frete**: o painel do Melhor Envio mostra "Conectado"/"Não conectado" no título, o passo a passo ficou em "Como conectar", e o "Salvar frete" agora acompanha a rolagem (são 27 estados na tabela).
- **Produto**: sem seções de formulário — cadastro e edição são a própria página do item, com cada campo onde o texto aparece na loja (subseção seguinte).

### Cadastro e edição como a página do item

"Novo modelo" e a edição de um modelo (`resources/views/admin/produto-pdp.php`, a mesma view nos dois modos) não têm prévia nem coluna de dados: a tela é a própria página de compra e cada campo fica onde o texto aparece na loja. Não há um formulário à esquerda e um espelho à direita.

- A foto é a moldura da galeria (`3 / 4` no celular), com o mesmo `.admin-drop` de arrastar ou clicar.
- A categoria é o "eyebrow" — o combobox de sempre, com as subcategorias aparecendo para a raiz marcada.
- O nome é um campo de texto com a serifa do título; cor e material são campos que acompanham o texto digitado (`field-sizing: content`), na linha de apoio.
- O preço cheio fica riscado e o preço é o número grande; o valor no pix e o selo `-n%` são calculados no `input` por `[data-pdp]`, sem campo extra. O desconto do Pix sai de `Price::PIX_DISCOUNT_PERCENT` (a tela passa o número em `data-pix-discount`) e o rótulo de `Price::pixLabel()`, para a conta e o texto não divergirem.
- Os tamanhos são as pílulas de sempre (todos marcados no cadastro) e o saldo inicial é uma linha só, "n peças por tamanho".
- A descrição ocupa o lugar de "Detalhes", e o botão diz "Criar modelo" onde a loja mostra "Adicionar ao carrinho".
- O que não aparece na página — endereço, peso, "na loja" e as cores já usadas — fica em "Ajustes do catálogo", um `<details>` fechado no fim: continua no mesmo POST, mas longe do que é visual.

Nada é enviado por JavaScript: são inputs de verdade dentro do mesmo formulário (`id="produto-form"`), com CSRF, `voltar` e `enctype` de sempre.

Na edição (`$adminProduto` preenchido) a moldura da foto dá lugar à galeria — foto principal, miniaturas com ordem, descrição de cada foto e exclusão e o envio de novas, cada uma no seu `<form>`, fora do formulário principal para não aninhar forms — e as pílulas de tamanho viram texto, porque quem manda no tamanho é a tabela de saldo logo abaixo do cartão. O saldo de cada tamanho continua no mesmo POST `/saldo`, com motivo e auditoria. As cores usadas ficam em "Ajustes do catálogo" com o `×` que as apaga da lista.

### Envio de fotos

Toda tela que recebe imagem (fotos do produto, novo modelo e fotos do topo da página inicial) usa o mesmo componente: `.admin-drop`, uma moldura tracejada com um "+" que aceita a foto arrastada ou o clique em qualquer ponto dela. O `<input type="file">` continua sendo o campo de verdade — o componente é só apresentação, então o envio segue o formulário de sempre, sem rota nova e sem JavaScript obrigatório.

Com JavaScript (`[data-upload]` em `public/assets/js/admin.js`):

- a prévia de cada foto aparece na hora, com o nome do arquivo e um "×" para tirar da lista antes de enviar;
- arrastar de novo soma às fotos já escolhidas, em vez de trocar a seleção;
- o botão de enviar nasce desabilitado e só habilita quando há arquivo (sem script, ele nasce ativo e o `required` do campo faz o resto);
- a moldura encolhe para uma faixa fina quando já existe foto escolhida, deixando a prévia em destaque.

A prévia usa `URL.createObjectURL`, que precisa de `blob:` no `img-src` da CSP — é o único acréscimo em `SecurityHeaders`.

### Passe de usabilidade (computador e celular)

Revisão feita com uma conta de administrador temporária, tela por tela, em 1440 px e 390 px. O que mudou:

- **Estoque**: a tabela pedia 1564 px e era cortada em 1440, escondendo situação e ações. SKU e reservado agora só aparecem a partir de 118 rem; abaixo disso o ajuste de saldo quebra em duas linhas (número e motivo, depois salvar) e a tabela cabe inteira, sem rolagem lateral.
- **Clientes** e **Equipe**: no celular as tabelas viram cartões — nome e e-mail em cima, números e situação com rótulo embaixo, e os controles de papel numa linha só. Antes a coluna de ações ficava fora da tela.
- **Página inicial**: as fotos do topo usam `auto-fit`; com três fotos elas ocupam a linha em vez de deixar duas colunas vazias.
- **Páginas**: as abas quebram de linha no computador em vez de ficarem cortadas na borda (no celular a faixa continua rolando na horizontal).
- **Frete** e **Produto**: a barra de salvar virou uma faixa com contorno e desfoque, em vez de um botão solto por cima do conteúdo; no celular ela volta para o fim do formulário, que era onde cobria o começo do painel seguinte.
- **Produto no celular**: as fotos param em 17 rem de altura, então o formulário aparece sem três rolagens de galeria.
- **Contato**: os dois canais ficam lado a lado no computador e o formulário perdeu o cartão dentro do cartão.
- **Clientes (busca)**: a barra de filtro usa duas colunas, no lugar da grade larga de pedidos.
- O botão nativo de escolher arquivo passou a seguir o tema escuro.

## 49. Acessibilidade revisada

Revisão feita sobre o layout como ele está: nenhuma cor, fonte, espaçamento ou estrutura da identidade foi alterada. O que foi conferido e o resultado:

- **Contraste medido** (WCAG 2.1, luminância relativa): texto `#f2ece3` sobre o fundo `#080707` = 17,13:1; secundário `#a89b8b` = 7,40:1, e 6,91:1 sobre `surface`; dourado `#c9a063` = 8,33:1, e 7,78:1 sobre `surface`; preto sobre o dourado = 8,33:1; `danger` = 5,40:1; `success` = 8,06:1; `warning` = 8,83:1 — todos acima de 4,5:1 para texto normal (3:1 para texto grande).
- **Único ponto fora do AA**: `--color-text-subtle` (`#7a6f63`) dá 4,10:1 sobre o fundo e 3,83:1 sobre `surface`, em legendas e textos de apoio da conta e do painel. Corrigir exige mexer na paleta, então a decisão ficou para a onda 9, junto do restante da acessibilidade; nada foi alterado nesta revisão.
- **Foco visível**: `base.css` aplica `:focus-visible` em todo o site com anel de 2 px (`--focus-ring-width`) na cor de acento (`--focus-ring-color`), e os componentes que escondem o controle nativo (`.size-option`, `.field__input`, `.catalog-field__input`, `.flash__close`, chips e selects do painel) repetem o anel no rótulo.
- **Teclado**: atalho “Ir para o conteúdo” no cabeçalho; o menu do celular, a gaveta do carrinho, os menus do painel e os diálogos do hero fecham com `Esc` (`site.js` e `admin.js`).
- **Imagens**: toda `<img>` da vitrine, do produto e da galeria recebe `alt` do banco (o texto alternativo de cada foto é editável no painel); miniaturas decorativas usam `alt=""`.
- **Tabelas**: cabeçalhos com `scope="col"` nas listas do painel.
- **Formulários**: campo visível com `<label>` associado, inclusive quando o rótulo é visualmente escondido porque a coluna da tabela já diz o que é.
- **Estrutura e idioma**: `lang="pt-BR"` nos layouts do site, do painel, de impressão e das páginas de erro; `main` com `id="conteudo"`; páginas de erro com `noindex, nofollow`.
