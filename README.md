# SAML Lab

Laboratório local para testar autenticação SAML com Laravel, SimpleSAMLphp, Redis e Oracle.

## Pré-requisitos

- Docker com Compose.
- Rede Docker externa `pzmweb_default` e o Oracle acessível como `pzmweb-oracle:1521` (serviço `ORCLPDB1`, usuário `saml_lab`). Este repositório não sobe o Oracle.
- ZIPs do Oracle Instant Client em `docker/oracle/`, ignorados pelo Git:
  - `instantclient-basic-linux.x64-23.26.3.0.0.zip`
  - `instantclient-sdk-linux.x64-23.26.3.0.0.zip`

## Primeira subida

Na raiz do repositório:

```bash
cp simplesamlphp-config/config.php.example simplesamlphp-config/config.php
cp simplesamlphp-config/authsources.php.example simplesamlphp-config/authsources.php
cp app/.env.example app/.env
```

`config.php`, `authsources.php` e `app/.env` não entram no Git.

Gere o `secretsalt` e o `assets.salt` e substitua os placeholders em `simplesamlphp-config/config.php`:

```bash
openssl rand -hex 32
```

Gere o hash de `auth.adminpassword` dentro do container, depois que a imagem existir. O script pede a senha no terminal e imprime só o hash:

```bash
docker compose build
docker compose run --rm php php /var/www/simplesamlphp/bin/pwgen.php
```

Cole o hash no lugar de `REPLACE_WITH_ARGON2ID_HASH`.

Gere as chaves do MockSAML e a chave do Laravel, e suba os serviços:

```bash
./scripts/generate-mocksaml-env.sh
```

```bash
docker compose run --rm php php artisan key:generate
docker compose up -d
```

A aplicação responde em `http://localhost:8088`. A instalação do SimpleSAMLphp responde em `http://localhost:8088/simplesaml/`.

O PHP-FPM roda como `www-data` com o UID e o GID de quem fez o build (padrão `1000`). `storage/`, `bootstrap/cache/` e `database/` (incluindo `database.sqlite`) ficam graváveis porque pertencem a esse usuário. Se o UID local for outro:

```bash
WWW_UID=$(id -u) WWW_GID=$(id -g) docker compose build php
```

A configuração do SimpleSAMLphp é montada pelo diretório `simplesamlphp-config`, não por arquivo solto. `docker compose restart php` falha no Docker Desktop quando um bind mount de arquivo único fica obsoleto (o inode do arquivo foi trocado). Nesse caso recrie o container, sem apagar volumes:

```bash
docker compose up -d --force-recreate php
```

## MockSAML

O IdP de teste é a imagem `boxyhq/mock-saml:1.5.0`, publicada em `http://localhost:4000`. Antes do `up`, gere o par de chaves local, que não entra no Git:

```bash
./scripts/generate-mocksaml-env.sh
```

O script é idempotente. As variáveis publicadas pelo Compose são `APP_URL=http://localhost:4000`, `ENTITY_ID=https://saml.example.com/entityid` e `ALLOWED_EMAIL_DOMAINS=*`. Qualquer domínio de e-mail é aceito.

O metadata real, conferido em `http://localhost:4000/api/saml/metadata`, declara:

- entityID: `https://saml.example.com/entityid`
- SingleSignOnService (Redirect e POST): `http://localhost:4000/api/saml/sso`
- `WantAuthnRequestsSigned=false`
- um certificado X.509
- nenhum SingleLogoutService

De dentro da rede Docker o mesmo serviço atende em `http://mocksaml:4000`. Essa URL interna não entra no metadata.

## SimpleSAMLphp como SP

O diretório `simplesamlphp-config/metadata` é montado sobre `/var/www/simplesamlphp/metadata` no container PHP. O restante do volume nomeado permanece. Depois que o MockSAML estiver no ar, atualize o certificado público do IdP:

```bash
./scripts/sync-mocksaml-metadata.sh
```

A fonte `mock-sp` em `authsources.php` aponta para o entityID `https://saml.example.com/entityid`. O AuthnRequest não é assinado. O teste fica em Administração → Test → `mock-sp`.

- ACS: `http://localhost:8088/simplesaml/module.php/saml/sp/saml2-acs.php/mock-sp`
- Audience: `http://localhost:8088/simplesaml/module.php/saml/sp/metadata.php/mock-sp`

O login do MockSAML pede usuário e domínio, sem senha real. O campo de senha não tem `name` e não é enviado. Com `ALLOWED_EMAIL_DOMAINS=*`, qualquer domínio funciona. Os atributos devolvidos, conferidos no teste do SP, são `id` (SHA-256 do e-mail), `email`, `firstName` e `lastName`. O NameID usa `urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress`.

## Bridge do SP

O Laravel não carrega o autoload do SimpleSAMLphp. `sp-bridge/public` é montado em `/var/www/sp-bridge` e publicado em `/sp-bridge/`. Só `login.php` e `logout.php` executam PHP.

`login.php` exige `state` com 32 a 64 caracteres alfanuméricos. Sem sessão do SP, redireciona ao MockSAML e volta para `http://localhost:8088/sp-bridge/login.php?state=<state>`. Essa URL é montada no servidor a partir de `BRIDGE_PUBLIC_URL`. Depois grava no Redis, por 60 segundos, `{state, attributes, iat}` e redireciona para `/saml/callback?code=<code>`.

A chave física é `SAML_BRIDGE_REDIS_PREFIX` + `saml_bridge:<code>`. O valor deste laboratório é `laravel-database-`, no database `0`. O bridge grava a chave inteira, sem `OPT_PREFIX`. O Laravel abre um phpredis próprio pelo mesmo motivo: o cliente do framework aplicaria `REDIS_PREFIX` por cima. Sem `SAML_BRIDGE_REDIS_PREFIX`, o bridge responde 500 e o Laravel lança `SAML_BRIDGE_REDIS_PREFIX ausente`. `REDIS_PREFIX` e `APP_NAME` não entram nessa chave.

`logout.php` chama o logout do SP com retorno `http://localhost:8088/`. O metadata do MockSAML 1.5.0 não tem `SingleLogoutService`, então esse logout encerra a sessão local do SimpleSAMLphp e não a sessão do IdP.

Há duas sessões independentes no mesmo host `localhost:8088`. O SimpleSAMLphp usa o cookie `SimpleSAML`. O Laravel usa o cookie de sessão dele, gravado no Redis.

## Laravel

`GET /saml/login` gera um `state`, guarda em `saml_state` e redireciona para `/sp-bridge/login.php`. `GET /saml/callback` lê e apaga o código no Redis com `GETDEL`. Responde 403 se o código não existe, expirou, já foi usado, ou se o `state` não é o da sessão. Com o código válido, cria o usuário pelo e-mail (`firstName` e `lastName` formam o nome) e abre a sessão do Laravel. `GET /saml/logout` encerra essa sessão e segue para `/sp-bridge/logout.php`. `GET /saml/me` devolve o usuário autenticado em JSON.

O usuário de demonstração do MockSAML é `laravel` no domínio `lab.local`, portanto `laravel@lab.local`.

`DB_CONNECTION` continua `sqlite`. O model `User` usa a conexão `oracle` (tabela `SAML_LAB.USERS`, `ID` identity). Durante o PHPUnit, `getConnectionName()` volta para a conexão padrão, em memória, para os testes de feature não alcançarem o Oracle. A fila usa Redis (`QUEUE_CONNECTION=redis`). `max_name_len` da conexão Oracle é 128.

Os testes de feature não falam com o bridge. O grupo `integration` só roda com a stack no ar e fica de fora do `php artisan test`:

```bash
docker compose exec php php artisan test
docker compose exec php php artisan test --group=integration
```

O teste do bridge chama `http://saml-lab-nginx`. O nome `nginx` também existe na rede externa `pzmweb_default` e não é este laboratório.
