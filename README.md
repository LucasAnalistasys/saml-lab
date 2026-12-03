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

Gere a chave do Laravel e suba os serviços:

```bash
docker compose run --rm php php artisan key:generate
docker compose up -d
```

A aplicação responde em `http://localhost:8088`. A instalação do SimpleSAMLphp responde em `http://localhost:8088/simplesaml/`.
