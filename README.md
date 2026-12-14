# SAML Lab

Laboratório local: o navegador autentica no MockSAML, o SimpleSAMLphp valida a asserção e o Laravel abre a sessão da aplicação. O Laravel não carrega o autoload do SimpleSAMLphp. As duas árvores usam Symfony incompatível (Laravel 13.45 em Symfony 8.2, SimpleSAMLphp 2.4.13 em Symfony 6.4) e misturá-las derruba a classe `ResponseHeaderBag`.

```mermaid
sequenceDiagram
    participant B as Browser
    participant L as Laravel :HTTP_PORT
    participant BR as Bridge
    participant SP as SimpleSAMLphp
    participant IDP as MockSAML :MOCKSAML_PORT
    participant R as Redis
    B->>L: GET /saml/login
    L->>B: state na sessão, redirect /sp-bridge/login.php
    B->>BR: GET login.php?state=
    BR->>SP: requireAuth
    SP->>B: 303 SSO
    B->>IDP: autentica
    IDP->>B: SAMLResponse
    B->>SP: ACS
    SP->>BR: volta com o mesmo state
    BR->>R: SET prefixo saml_bridge:code TTL 60s
    BR->>B: redirect /saml/callback?code=
    B->>L: GET /saml/callback
    L->>R: GETDEL
    L->>B: sessão Laravel
```

## Pré-requisitos

- Docker com Compose.
- Oracle Instant Client para Linux x86-64, versão 23.26.3.0.0, baixado em [Instant Client for Linux x86-64](https://www.oracle.com/database/technologies/instant-client/linux-x86-64-downloads.html). Os ZIPs não entram no Git. Coloque-os em `docker/oracle/`:
  - `instantclient-basic-linux.x64-23.26.3.0.0.zip`
  - `instantclient-sdk-linux.x64-23.26.3.0.0.zip`
- Rede Docker externa `pzmweb_default` e o container `pzmweb-oracle` em `pzmweb-oracle:1521`, serviço `ORCLPDB1`, usuário `saml_lab`, schema `SAML_LAB`. Este repositório não sobe o Oracle. A senha fica só em `app/.env`.
- As migrations do schema já aplicadas em `SAML_LAB` (`users`, `migrations` e `SAML_LAB_TESTS`).

## Primeira subida

Exporte, antes do bloco, `SAML_ADMIN_PASSWORD` (senha escolhida para `/simplesaml`) e `ORACLE_PASSWORD` (senha externa do usuário `saml_lab`). Nenhuma das duas entra no Git.

Para uma segunda instância, sem ocupar as portas nem os nomes da instância principal, exporte isto antes:

```bash
export HTTP_PORT=18088
export MOCKSAML_PORT=14000
export COMPOSE_PROJECT_NAME=saml-lab-clean
```

Na raiz do repositório:

```bash
export HTTP_PORT="${HTTP_PORT:-8088}"
export MOCKSAML_PORT="${MOCKSAML_PORT:-4000}"
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-saml-lab}"
```

```bash
cp simplesamlphp-config/config.php.example simplesamlphp-config/config.php
cp simplesamlphp-config/authsources.php.example simplesamlphp-config/authsources.php
cp app/.env.example app/.env
```

```bash
SALT=$(openssl rand -hex 32)
ASSETS=$(openssl rand -hex 32)
SALT="$SALT" ASSETS="$ASSETS" python3 - << 'PY'
import os
from pathlib import Path
path = Path("simplesamlphp-config/config.php")
text = path.read_text()
text = text.replace("REPLACE_WITH_RANDOM_SECRET", os.environ["SALT"], 1)
text = text.replace("REPLACE_WITH_RANDOM_ASSETS_SALT", os.environ["ASSETS"], 1)
path.write_text(text)
PY
```

```bash
python3 - << 'PY'
import os
from pathlib import Path
http_port = os.environ["HTTP_PORT"]
for name in ("simplesamlphp-config/config.php", "simplesamlphp-config/authsources.php", "app/.env"):
    path = Path(name)
    path.write_text(path.read_text().replace("http://localhost:8088", f"http://localhost:{http_port}"))
text = Path("app/.env").read_text().replace("ORACLE_PASSWORD=", "ORACLE_PASSWORD=" + os.environ["ORACLE_PASSWORD"], 1)
Path("app/.env").write_text(text)
PY
```

```bash
WWW_UID=$(id -u) WWW_GID=$(id -g) docker compose -p "$COMPOSE_PROJECT_NAME" build
```

```bash
HASH=$(printf '%s\n' "$SAML_ADMIN_PASSWORD" | docker compose -p "$COMPOSE_PROJECT_NAME" run --rm -T php php /var/www/simplesamlphp/bin/pwgen.php | sed -n 's/^\$argon2id.*/&/p')
HASH="$HASH" python3 - << 'PY'
import os
from pathlib import Path
path = Path("simplesamlphp-config/config.php")
path.write_text(path.read_text().replace("REPLACE_WITH_ARGON2ID_HASH", os.environ["HASH"], 1))
PY
```

```bash
./scripts/generate-mocksaml-env.sh
touch app/database/database.sqlite
docker compose -p "$COMPOSE_PROJECT_NAME" run --rm -T php composer install --no-interaction --prefer-dist
docker compose -p "$COMPOSE_PROJECT_NAME" run --rm -T php php artisan key:generate
docker compose -p "$COMPOSE_PROJECT_NAME" up -d
```

```bash
MOCKSAML_METADATA_URL="http://localhost:${MOCKSAML_PORT}/api/saml/metadata" ./scripts/sync-mocksaml-metadata.sh
docker compose -p "$COMPOSE_PROJECT_NAME" exec -T php php artisan migrate --force --no-interaction
docker compose -p "$COMPOSE_PROJECT_NAME" exec -T php php artisan migrate --database=oracle --force --no-interaction
```

Saída esperada da migration SQLite: as tabelas padrão e `2026_12_03_154859_create_saml_lab_tests_table` em `DONE`. A migration do Oracle, quando o schema já existe, imprime `Nothing to migrate.` A tabela `SAML_LAB_TESTS` não é recriada se já estiver no schema.

Conferência:

```bash
curl -fsS -o /dev/null -w "%{http_code}\n" "http://localhost:${HTTP_PORT}/up"
curl -fsS "http://localhost:${MOCKSAML_PORT}/api/saml/metadata"
curl -sS -D - -o /dev/null "http://localhost:${HTTP_PORT}/sp-bridge/login.php?state=$(python3 -c 'print("a"*40)')"
```

O primeiro imprime `200`. O metadata contém `EntityDescriptor`, `SingleSignOnService` em `http://localhost:${MOCKSAML_PORT}/api/saml/sso` e um certificado. O terceiro responde `303` para esse SSO e envia `Set-Cookie: SimpleSAML`.

`config.php`, `authsources.php`, `app/.env` e `.mocksaml.env` não entram no Git.

## URLs

- Laravel: `http://localhost:${HTTP_PORT}`
- Administração do SimpleSAMLphp: `http://localhost:${HTTP_PORT}/simplesaml/module.php/admin/`
- MockSAML: `http://localhost:${MOCKSAML_PORT}`
- entityID do IdP: `https://saml.example.com/entityid`
- SSO: `http://localhost:${MOCKSAML_PORT}/api/saml/sso`
- Usuário de demonstração: `laravel` no domínio `lab.local`, e-mail `laravel@lab.local`. O campo de senha do MockSAML não é enviado.

O teste do SP fica em Administração → Test → `mock-sp`. Sem perfil no catálogo, os atributos continuam `id`, `email`, `firstName` e `lastName`.

O código do IdP está em `mocksaml/`, a partir da tag `v1.5.0`. O catálogo fica em `docker/mocksaml/profiles.json` e é montado em `/etc/mocksaml/profiles.json`. Editar esse JSON não pede rebuild. A imagem em execução só passa a lê-lo depois do build descrito em `IMPLEMENTACAO_CATALOGO_MOCKSAML.md`. Os nomes do arquivo são aliases de teste. No tenant `grupopzm` os parâmetros SAML do Oracle estão `NULL`.

## Como o fluxo funciona

`GET /saml/login` grava `saml_state` (40 caracteres alfanuméricos) e redireciona para `/sp-bridge/login.php?state=`. O bridge recusa state fora de `[A-Za-z0-9]{32,64}`. O retorno do SP é montado no servidor com `BRIDGE_PUBLIC_URL` (`http://localhost:<porta>`), nunca com um destino vindo do navegador.

Depois da asserção, o bridge grava `{state, attributes, iat}` por 60 segundos e redireciona para `/saml/callback?code=`. A chave física é `SAML_BRIDGE_REDIS_PREFIX` + `saml_bridge:<code>`, no database `0`. Neste laboratório o prefixo é `laravel-database-`. O bridge não usa `OPT_PREFIX`. O Laravel abre um phpredis próprio e apaga a chave com `GETDEL`, porque o cliente do framework aplicaria `REDIS_PREFIX` por cima. Sem `SAML_BRIDGE_REDIS_PREFIX`, o bridge responde 500 e o Laravel lança `SAML_BRIDGE_REDIS_PREFIX ausente`. Trocar `REDIS_PREFIX` ou `APP_NAME` não muda essa chave.

O callback responde 403 se o código não existe, expirou, já foi usado, ou se o state não é o da sessão. O código usado uma segunda vez é rejeitado.

## Duas sessões

No mesmo host há dois cookies. `SimpleSAML` é a sessão nativa do PHP do SimpleSAMLphp. O cookie do Laravel guarda a sessão no Redis. O metadata do MockSAML 1.5.0 não tem `SingleLogoutService`. `GET /saml/logout` encerra a sessão do Laravel e a sessão local do SimpleSAMLphp, e não a sessão do IdP. Um novo "Entrar" pode voltar autenticado sem pedir usuário e domínio. Isso é o comportamento desta versão do IdP, não uma falha do laboratório.

## Testes

O grupo `integration` fala com Nginx, Oracle e Redis. Fica de fora do comando sem grupo. O teste do bridge usa o alias `saml-lab-nginx` na rede do projeto. O nome `nginx` também existe na rede externa `pzmweb_default` e aponta para outro serviço.

```bash
docker compose -p "$COMPOSE_PROJECT_NAME" exec -T php php artisan test
docker compose -p "$COMPOSE_PROJECT_NAME" exec -T php php artisan test --group=integration
```

Nos testes de feature, `User` usa SQLite em memória. No grupo `integration`, `User::on('oracle')` grava em `SAML_LAB.USERS` e apaga a linha no `finally`.

## Operação

Quando a configuração do PHP mudar, recrie o container sem apagar volumes:

```bash
docker compose -p "$COMPOSE_PROJECT_NAME" up -d --force-recreate php
```

`docker compose restart php` falha no Docker Desktop se um bind mount de arquivo único ficou com o inode antigo. Este projeto monta diretórios (`simplesamlphp-config`, `docker/nginx`, `sp-bridge/public`).

O volume `<projeto>_simplesamlphp-data` guarda a instalação do SimpleSAMLphp. Trocar o tarball na imagem não atualiza um volume que já existe. Para recriá-lo, pare só esta instância e apague os volumes dela:

```bash
docker compose -p "$COMPOSE_PROJECT_NAME" down -v
```

Não use esse comando na instância que você quer conservar. O PHP-FPM roda como `www-data` com o UID e o GID de quem fez o build (padrão 1000), para gravar `storage/`, `bootstrap/cache/` e `database/database.sqlite`.

## Limitações

- O AuthnRequest do SP não é assinado.
- O SP não tem par de chaves. `cert/` não é versionado.
- Não há logout no IdP.
- A imagem do IdP é `boxyhq/mock-saml:1.5.0`, sem tag `latest`.
