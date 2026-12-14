# Relatório da integração SAML — PZM, clone original e laboratório

Data da leitura: 11 de dezembro de 2026. Nenhum container, volume, configuração ou código de aplicação foi alterado. Segredos, senhas, `secretsalt`, conteúdo de chave privada e conteúdo de certificado não são reproduzidos aqui.

Legenda usada abaixo:

- **Fato:** lido em arquivo, na saída de um comando ou na configuração efetivamente montada no container.
- **Hipótese:** consequência plausível, não executada.
- **Recomendação:** o que fazer depois, ainda sem implementar.

## Conclusão

O AuthSource de teste que existe no clone é **`pzmapp-marista`**. Ele é um `saml:SP` apontando para um IdP Azure AD (`https://sts.windows.net/8a1ef6c3-8324-4103-bf4a-1328c5dc3653/`), com assinatura de AuthnRequest e de logout ligadas, criptografia de assertion desligada, e par de chaves em `cert/my.pem` e `cert/my.key`.

Esse AuthSource **não autentica sozinho**. Em `metadata/saml20-idp-remote.php` do clone só há o comentário de cabeçalho. Não há `SingleSignOnService`, certificado do IdP nem `SingleLogoutService`. Sem esse metadata, o SimpleSAMLphp não tem para onde enviar o AuthnRequest.

O laboratório roda SimpleSAMLphp **2.4.13**. O clone é **1.18.7**. As chaves usadas pelo AuthSource (`privatekey`, `certificate`, `redirect.sign`, `sign.logout`, `assertion.encryption`, `signature.algorithm`) ainda são lidas pelo 2.4.13. O que não dá para copiar às cegas é o processo PHP 1.18, o `baseurlpath` relativo `pzmsaml/www/` e o `entityID` de produção.

O PZM deste ambiente **não inicia SAML**. `legacy/saml_auth/auth.php` faz `require` de `C:/inetpub/wwwroot/simplesamlphp-2.4.1/src/_autoload.php`. Esse caminho não existe no container `pzmweb-php`. O nome do AuthSource não está no código: vem de `pzmenv('SAML_TENANT')`, gravado na tabela `environment_config` do tenant. O valor efetivo deste banco **não foi consultado**. A migration que cria o parâmetro grava string vazia.

A arquitetura viável é: o navegador sai do PZM, o bridge do laboratório carrega só o autoload do SimpleSAMLphp 2.4.13, usa o AuthSource `pzmapp-marista` depois que o metadata do IdP existir, e devolve atributos ao PZM por um código de uso único. O processo PHP do PZM não deve carregar o SimpleSAMLphp.

Há um conflito DNS já observável: nas duas redes em que o `saml-lab-php` está, o alias `php` coincide com o `pzmweb-php`. O nginx do PZM usa `fastcgi_pass php:9000`.

---

## 1. O que foi lido

| Ambiente | Caminho no host | Como foi confirmado |
|---|---|---|
| PZM | `/var/www/html/pzmweb` | Diretório no host. O container `pzmweb-php` monta esse caminho em `/var/www/html/pzmweb`. |
| Clone | `/home/lucas_fernandes/simplesamlpzm/pzmweb.simplesaml` | Diretório no host. Não há container servindo essa árvore. |
| Laboratório | `/home/lucas_fernandes/projects/saml-lab` | Diretório no host. Os caminhos efetivos foram conferidos com `docker inspect` e `docker exec` em `saml-lab-php` e `saml-lab-nginx`. |

Containers em execução (`docker ps`), sem reinício:

| Container | Imagem | Portas publicadas |
|---|---|---|
| `pzmweb-nginx` | `pzmweb-nginx` | `0.0.0.0:9090->80/tcp` |
| `pzmweb-php` | `pzmweb-php` | `9000/tcp` (não publicada) |
| `pzmweb-oracle` | `container-registry-saopaulo.oracle.com/database/enterprise:21.3.0.0` | `1523->1521`, `5500->5500` |
| `saml-lab-nginx` | `nginx:alpine` | `0.0.0.0:8088->80/tcp` |
| `saml-lab-php` | `saml-lab-php` | `9000/tcp` (não publicada) |
| `saml-lab-redis` | `redis:7-alpine` | `6379/tcp` (não publicada) |
| `saml-lab-mocksaml` | `boxyhq/mock-saml:1.5.0` | `0.0.0.0:4000->4000/tcp` |

---

## 2. Ambiente A — PZM

### 2.1 Processo e versão

**Fato.** `composer.json` do PZM exige `php: ^8.3` e `laravel/framework: ^12.0`. Dentro de `pzmweb-php`, `php -v` retornou **PHP 8.4.27**. O PHP do host WSL, fora do container, é 8.3.6 e não é o PHP que atende o nginx.

**Fato.** O nginx carregado no container (`docker exec pzmweb-nginx sed` em `/etc/nginx/conf.d/default.conf`) não é o `default.conf` da raiz do repositório. O do container:

- escuta 80;
- `root /var/www/html/$app_root/legacy`;
- o primeiro segmento da URL é o tenant (`map $request_uri $tenant_id`);
- `location = /up` responde `healthy` sem PHP;
- `fastcgi_pass php:9000` em `/anexosHandler.php` e em `/index.php`;
- qualquer outro `.php` sofre rewrite para `/index.php`.

**Fato.** `GET http://localhost:9090/login.php` respondeu `400`/`404` com `X-Powered-By: PHP/8.4.27` e `Set-Cookie: laravel_session` (`path=/`, `HttpOnly`, `SameSite=lax`). O log do nginx já tinha `GET /grupopzm/login.php` com `200`. O login do tenant passa por `/{tenant}/login.php`, não por `/login.php`.

**Fato.** `config/session.php` usa `env('SESSION_DRIVER', 'file')`. Não há `SESSION_DRIVER` em `/var/www/html/pzmweb/.env` nem em `.env.local`. Não há `APP_NAME` no `.env`. O cookie observado (`laravel_session`) coincide com o padrão `Str::slug(env('APP_NAME', 'laravel'), '_').'_session'`.

### 2.2 De onde sai o nome do AuthSource

**Fato.** `legacy/Utils/pzmenv.php` lê `tenant()->getParameter($parameter)->getValue()`. Não lê o POST.

**Fato.** `legacy/login.php` coloca o valor num hidden, mas `legacy/saml_auth/auth.php` não lê `$_POST['SAML_TENANT']`. O AuthSource é só `pzmenv('SAML_TENANT')`.

**Fato.** A migration `legacy/database/versions/archive/VDB.00008/migration/migration.sql` insere `SAML_TENANT`, `SAML_EMAIL_ADDRESS`, `SAML_GIVEN_NAME`, `SAML_SAM_ACCOUNT_NAME`, `SAML_GROUP` e `SAML_SIMPLESAML_PATH` com valor vazio. `VDB.00027` insere `SAML_SUR_NAME` nulo. `VDB.000127` apaga `SAML_SIMPLESAML_V2_ACTIVE`, `SAML_SIMPLESAML_AUTOLAD_PATH` e `SAML_REDIRECT_FROM_LOGOUT`.

**Fato.** Nenhum arquivo de ambiente versionado ou local contém `SAML_TENANT=...`. O valor do tenant em uso está no Oracle, na tabela `environment_config`, e **não foi lido**.

**Hipótese.** O tenant de teste do clone (`pzmapp-marista`) é o valor que a operação grava em `SAML_TENANT` na instalação original. Isso não está comprovado neste banco.

### 2.3 Fluxo do formulário até os atributos

**Fato.** `legacy/globlib_constants.php` define `_AUTH_SAML_SIMPLE = 5` e `_AUTH_SAML_AUTO = 6`. `legacy/globlib_arrays.php` mostra os rótulos "SAML SIMPLES" e "SAML AUTO".

**Fato.** `legacy/login.php` monta o `<select name="auth_method">` com a lista de `pzmenv('AUTH_METHOD_LIST')` (constantes separadas por `;`) ou com `$aAuthMethod` inteiro. O método padrão é `pzmenv('DEFAULT_AUTH_METHOD')`. Esses dois valores também estão no banco e não foram lidos.

**Fato.** `legacy/scripts/slogin.php` muda o `action` do formulário. Para os métodos 5 e 6 o action é `pzmenv('SAML_URL')` ou, se vazio, `./saml_auth/auth.php`. Os dois métodos usam a mesma URL. O método 5 não exige usuário e senha (`login()` dá `break` sem validar campos). O método 6 não tem `case` próprio dentro de `login()`; também segue sem pedir senha.

**Fato.** `legacy/saml_auth/auth.php` faz, nesta ordem:

1. `require` do autoload do Laravel (`vendor/autoload.php`) e de `loader.php`.
2. Se a condição da linha 10 for verdadeira, `require_once 'C:/inetpub/wwwroot/simplesamlphp-2.4.1/src/_autoload.php'`.
3. `new \SimpleSAML\Auth\Simple(pzmenv('SAML_TENANT'))`.
4. `requireAuth()` sem `ReturnTo`. O retorno padrão do SimpleSAMLphp é a própria URL.
5. `getAttributes()`.
6. Lê e-mail, nome, sobrenome e grupos pelas chaves configuradas em `SAML_EMAIL_ADDRESS`, `SAML_GIVEN_NAME`, `SAML_SUR_NAME` e `SAML_GROUP`.
7. No método 6, traduz grupos `PZMAPP-` mais quatro dígitos para os códigos numéricos do PZM. Se `SAML_SIMPLESAML_PATH` apontar para um JSON, também procura o valor cru do AD dentro desse arquivo.
8. Envia um formulário POST automático para `pzmenv('SAML_REDIRECT_URL')` ou `../auth.php`, com `txtLogin`, `givenname`, `emailaddress`, `AD_RETURNED_GROUPS`, `USER_GRANTED_GROUPS`, `auth_method`, `CB_AMB`, `IDIOMA` e `atualiza_departamentos_no_login`.

**Fato.** `loader.php` não existe em `legacy/saml_auth/`. O `require_once 'loader.php'` depende do `include_path` ou quebra antes do SAML. Não foi executado.

**Fato.** No container, o caminho Windows do passo 2 não existe (`php -r file_exists` imprimiu `win path ausente`).

### 2.4 Método 5 e método 6

**Fato.** Os dois métodos saem do login para o mesmo script. A diferença está depois, em `legacy/auth.php` e `legacy/appconn_flx.php`.

Quando o usuário não existe em `USU_USER_SEC`:

- método 5 (`auth.php`, case `_AUTH_SAML_SIMPLE`): mensagem "Usuário não encontrado. Contate a equipe de identidades" e volta ao login. Não cria usuário.
- método 6 (case `_AUTH_SAML_AUTO`): chama `_createUserAutomatically()`. Se o insert funcionar, pede para autenticar de novo. Não entra na sessão nesse primeiro POST.

Quando o usuário existe, `validateLogin()`:

- se `auth_method == 6`, chama `updateUserGroups()` com `USER_GRANTED_GROUPS` (lista separada por `*`) e, se `atualiza_departamentos_no_login === '1'`, `updateUserDepartments()`.
- o método 5 não entra nesse `if`. Grupos do AD não alteram `AGRUPE_USU_GRP`.

`_createUserAutomatically()` (`appconn_flx.php`, por volta da linha 600) insere em `USU_USER_SEC` com nome vindo de `givenname`, e-mail de `emailaddress` e login `md5` de `txtLogin`. Não associa grupos nesse insert. A associação ocorre no login seguinte, dentro de `validateLogin`, só para o método 6.

`updateUserGroups()` compara os grupos concedidos com `AGRUPE_USU_GRP`. Inclui e revoga. Se o AD não devolver grupo e o usuário tinha grupos, remove os existentes.

`updateUserDepartments()` só entende grupos no formato `PZMAPP-908{d}-{departamento}-{nível 1 a 4}`. Apaga `crn_dep_usu` do usuário e reinsere. O flag `atualiza_departamentos_no_login` vem de `isDepartmentGroupFormat()` em `saml_auth/auth.php`, padrão `^PZMAPP-\d{4}-\d+-[1-4]$`.

`_CheckAcessUser()` usa `_AcessUserAD` quando a sessão tem `cb_aut == 6`. O método 5 continua no controle de acesso comum do PZM.

JSONs em `legacy/saml_auth/` (`pzmweb_b3rh_groups.json`, `pzmweb_csn_groups.json`, `pzmweb_fastshop_groups.json`, `pzmweb_fource_groups.json`, `pzmweb_gpa_groups.json`, `pzmweb_solar_groups.json`) mapeiam código `PZMAPP-NNNN` para um nome de grupo de diretório. São lidos só se `SAML_SIMPLESAML_PATH` apontar para um deles. Nenhum desses arquivos se chama marista.

### 2.5 Bugs encontrados, sem correção

**Fato, impacto alto.** `legacy/saml_auth/auth.php` linha 10:

```php
if (isset($_POST['auth_method']) && $_POST['auth_method'] == '5' || '6') {
```

A precedência é `(isset(...) && metodo == '5') || '6'`. A string `'6'` é sempre verdadeira. O `else` que devolveria o navegador ao `login.php` não roda. Qualquer POST que chegue a esse script entra no fluxo SAML, desde que o `require` do autoload não tenha falhado antes.

**Fato, impacto alto.** Linha 48 do mesmo arquivo:

```php
if ($_POST['auth_method'] = 6) {
```

Isso atribui `6` a `$_POST['auth_method']`. Não compara. O bloco de grupos do método 6 roda também para o método 5. O hidden do formulário seguinte usa `$_REQUEST['auth_method']`, que o PHP não atualiza junto com `$_POST`. O `auth.php` legado ainda recebe o método original. Efeito prático: o método 5 calcula `USER_GRANTED_GROUPS`, mas `validateLogin()` ignora esses grupos porque o método continua 5. O método 6 calcula e aplica.

**Fato.** O log do SAM-Account-Name grava de novo o e-mail (`$returned_emailaddress_from_ad`). Não lê `SAML_SAM_ACCOUNT_NAME` nos atributos. O parâmetro existe na tela de ambiente e não entra na identificação do usuário.

**Fato.** O script carrega o autoload do Laravel e, em seguida, o autoload do SimpleSAMLphp no mesmo processo. No laboratório isso já foi evitado de propósito: Symfony do Laravel e Symfony do SimpleSAMLphp 2.4 não convivem no mesmo processo. Aqui o caminho do SimpleSAMLphp nem existe, então a colisão não chega a acontecer. Se o caminho for apontado para o 2.4.13 do laboratório dentro do `pzmweb-php`, a colisão volta.

**Fato.** `_createUserAutomatically()` concatena `givenname`, `emailaddress` e `txtLogin` no SQL. Isso é o contrato atual do primeiro acesso do método 6. Não é um canal seguro se esses campos puderem ser postados sem passar pelo SimpleSAMLphp.

**Fato.** `SAML_URL` vazio manda o browser para `./saml_auth/auth.php` no próprio PZM. Não há hoje um endpoint do laboratório nesse parâmetro.

---

## 3. Ambiente B — clone `pzmweb.simplesaml`

Este diretório não é o laboratório. O AuthSource `mock-sp` não existe aqui.

### 3.1 Versão e autoload

**Fato.** `composer.json` declara `"version": "1.18.7"` e `"php": ">=5.6"`. `composer.lock` tem `simplesamlphp/saml2` **v3.4.4** e `symfony/http-foundation` **v3.4.36**.

**Fato.** O autoload desta árvore é `lib/_autoload.php` mais `vendor/autoload.php`. Não existe `src/_autoload.php`. O `require` do PZM (`src/_autoload.php` do 2.4.1) não serve para esta árvore.

**Fato.** Não há container com essa instalação montada. Ela não responde em porta nenhuma.

### 3.2 AuthSources

**Fato.** `config/authsources.php` tem exatamente duas entradas: `admin` (`core:AdminPassword`) e `pzmapp-marista`.

Configuração não sensível de `pzmapp-marista`:

| Parâmetro | Valor |
|---|---|
| Classe | `saml:SP` |
| `entityID` | `https://www.pzmapp.com.br/pzmsaml2/www/module.php/saml/sp/metadata.php/pzmapp-marista` |
| `idp` | `https://sts.windows.net/8a1ef6c3-8324-4103-bf4a-1328c5dc3653/` |
| `discoURL` | `null` |
| `sign.logout` | `TRUE` |
| `redirect.sign` | `TRUE` |
| `assertion.encryption` | `FALSE` |
| `privatekey` | nome de arquivo `my.key` (relativo a `certdir`) |
| `certificate` | nome de arquivo `my.pem` |
| `signature.algorithm` | `http://www.w3.org/2001/04/xmldsig-more#rsa-sha256` |
| `NameIDPolicy` | `null` |

Não há `authproc`, `attributes`, `RelayState`, `ForceAuthn`, `IsPassive` nem `NameIDFormat` nessa fonte.

**Fato.** `config/config.php`:

- `baseurlpath` = `pzmsaml/www/` (caminho relativo, não URL absoluta);
- `certdir` = `cert/`;
- `store.type` = `phpsession`;
- `session.cookie.lifetime` = 12 horas;
- `session.cookie.path` = `/`;
- `session.cookie.domain` = `null`;
- `session.cookie.secure` = `false`;
- `session.cookie.samesite` = `null`;
- `session.phpsession.savepath` = `null` (diretório padrão do PHP);
- `trusted.url.domains` = `[]`;
- `language.default` = `pt-br`.

`secretsalt` e `auth.adminpassword` existem. Os valores não são reproduzidos. No 1.18 a senha de admin costuma ser texto; no 2.4 do laboratório o exemplo exige hash Argon2id. Isso é diferença de versão, não um valor a copiar.

### 3.3 URLs que essa instalação produziria

Com `baseurlpath` relativo, o host depende de quem servir a pasta `www/`. Os caminhos, a partir desse base, seriam:

| Função | Caminho |
|---|---|
| ACS | `{origem}/pzmsaml/www/module.php/saml/sp/saml2-acs.php/pzmapp-marista` |
| SLS | `{origem}/pzmsaml/www/module.php/saml/sp/saml2-logout.php/pzmapp-marista` |
| Metadata do SP | o próprio `entityID`, em `.../module.php/saml/sp/metadata.php/pzmapp-marista` |

**Fato.** O `entityID` usa o prefixo de produção `https://www.pzmapp.com.br/pzmsaml2/www/`. O `baseurlpath` local é `pzmsaml/www/`, sem o `2`. São dois caminhos diferentes. O ACS que o Azure AD tem registrado, se seguir o `entityID`, não é o `baseurlpath` deste clone.

### 3.4 Metadata

**Fato.** `metadata/saml20-idp-remote.php` tem 214 bytes e 10 linhas. É só o comentário inicial. Não há entidade, SSO, SLO nem certificado. A busca por `pzmapp-marista` e pelo tenant `8a1ef6c3-...` no clone, fora de `vendor/`, `tests/` e `modules/`, só encontra `config/authsources.php` e `www/atributes_pzm.txt`.

**Fato.** `metadata/saml20-sp-remote.php` existe e contém os exemplos de fábrica (`https://saml2sp.example.org`, `google.com`, `https://legacy.example.edu`). Não descreve o SP `pzmapp-marista`.

**Fato.** `metadata/saml20-idp-hosted.php` é o template `__DYNAMIC:1__`, com `auth` = `example-userpass` e arquivos `server.pem` / `server.crt`, que não estão em `cert/`. Este clone não está configurado como IdP.

### 3.5 Certificados

**Fato.** Presentes:

| Arquivo | Tamanho | Finalidade |
|---|---|---|
| `cert/my.pem` | 1488 bytes | Certificado citado por `certificate` |
| `cert/my.key` | 1703 bytes | Chave privada citada por `privatekey` |

`openssl x509 -noout -subject -issuer -dates` no `my.pem`: certificado autoassinado (subject igual ao issuer), organização `PZM-ENTERPRISE`, OU `PZM-DEV`, válido de 27 de julho de 2020 a 27 de julho de 2030. A chave privada é RSA 2048 (`openssl pkey -text`). O CN e o e-mail do subject identificam uma pessoa e ficam de fora deste relatório. A impressão SHA-256 do certificado público é `65:31:65:72:6E:B6:48:34:0A:A0:7B:91:A8:07:56:87:DF:B4:E0:12:F5:82:5A:DC:3E:EB:68:FE:02:E0:AB:47`.

Não há `server.pem` nem `server.crt`. A conferência de modulus entre `my.pem` e `my.key` não completou: `openssl pkey -modulus` falhou neste OpenSSL. A correspondência do par **não foi confirmada**.

### 3.6 Arquivo `www/atributes_pzm.txt`

**Fato.** É um dump de atributos no formato `print_r` do PHP, não configuração. Os nomes de claim presentes:

- `http://schemas.microsoft.com/identity/claims/tenantid`
- `http://schemas.microsoft.com/identity/claims/objectidentifier`
- `http://schemas.microsoft.com/identity/claims/identityprovider`
- `http://schemas.microsoft.com/claims/authnmethodsreferences`
- `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname`
- `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname`
- `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress`
- `http://schemas.xmlsoap.org/ws/2008/06/identity/claims/groups`

Os grupos de exemplo seguem `PZMAPP-` e quatro dígitos. Valores pessoais (e-mail, nome, object id) não são copiados aqui.

**Fato, e não é o mesmo IdP do AuthSource.** O `identityprovider` desse dump é `https://sts.windows.net/45d567d2-8203-43c1-9bcb-6ed4d14cd059/`. O `tenantid` do dump é `52d7731d-d4ff-4678-b0d6-f2b170a06a91`. O `idp` de `pzmapp-marista` é `https://sts.windows.net/8a1ef6c3-8324-4103-bf4a-1328c5dc3653/`. São três identificadores diferentes. O dump não substitui o metadata do AuthSource de teste.

### 3.7 O que dá para levar ao laboratório

**Fato.** As chaves do AuthSource ainda existem no código do 2.4.13 empacotado em `simplesamlphp-2.4.13-full.tar.gz`:

- `src/SimpleSAML/Utils/Crypto.php` lê `{prefix}privatekey`;
- `modules/saml/src/Message.php` lê `signature.algorithm`, `sign.logout` e `assertion.encryption`;
- `modules/saml/src/Auth/Source/SP.php` lê `redirect.sign` e `NameIDPolicy`.

**Hipótese, não executada.** `'NameIDPolicy' => null` pode não ser aceito pelo `getOptionalArray` do 2.4. No 1.18, `null` desligava a política. No laboratório convém omitir a chave ou usar um array vazio, e só então subir o SP. Não foi testado.

**Fato.** Copiar o AuthSource sem o metadata do IdP deixa o SP sem endpoint. Copiar o `entityID` de produção para um ACS em `localhost:8088` faz o Azure AD rejeitar a resposta, a menos que o reply URL do laboratório seja registrado nesse aplicativo empresarial. Isso depende da equipe do IdP. Não está neste repositório.

**Fato.** Dá para testar a mecânica do PZM e do bridge sem o Azure, usando o MockSAML do laboratório. Isso não exercita `pzmapp-marista`. São testes diferentes.

---

## 4. Ambiente C — laboratório

### 4.1 O que o container realmente usa

**Fato.** `docker exec saml-lab-php` leu `/var/www/simplesamlphp/composer.json` com `"version": "v2.4.13"`. `php -v` no container é **PHP 8.4.28**.

**Fato.** `docker inspect saml-lab-php` mostra estes mounts:

| Origem | Destino no container | Escrita |
|---|---|---|
| `/home/lucas_fernandes/projects/saml-lab/app` | `/var/www/html` | sim |
| volume `saml-lab_simplesamlphp-data` | `/var/www/simplesamlphp` | sim |
| bind de `simplesamlphp-config` | `/var/www/simplesamlphp/config` | não |
| bind de `simplesamlphp-config/metadata` | `/var/www/simplesamlphp/metadata` | sim |
| `sp-bridge/public` | `/var/www/sp-bridge` | não |

O PHP do container leu `authsources.php` efetivo: chaves `admin` e `mock-sp`. `baseurlpath` efetivo: `http://localhost:8088/simplesaml/`. `store.type` efetivo: `phpsession`. Isso coincide com os arquivos do host `simplesamlphp-config/authsources.php` e `config.php`, que estão montados por cima do volume.

**Fato.** `mock-sp` no host e no container:

- classe `saml:SP`;
- `entityID` `http://localhost:8088/simplesaml/module.php/saml/sp/metadata.php/mock-sp`;
- `idp` `https://saml.example.com/entityid`;
- sem `privatekey`, sem `certificate`, sem `redirect.sign`, sem `sign.logout`.

**Fato.** O metadata montado, `simplesamlphp-config/metadata/saml20-idp-remote.php`, tem uma entidade, `https://saml.example.com/entityid`, SSO Redirect e POST em `http://localhost:4000/api/saml/sso`, `certData` presente, e nenhum `SingleLogoutService`. Não há `saml20-sp-remote.php` nesse diretório.

**Fato.** Não há diretório `cert/` no `simplesamlphp-config` do laboratório. O SP de teste não tem par de chaves.

### 4.2 Compose, redes e fluxo que já funciona

**Fato.** `docker-compose.yml` define `php`, `nginx`, `redis` e `mocksaml` na rede `saml-network`. Só o serviço `php` entra também na rede externa `pzmweb_default`. O nginx do laboratório **não** está na `pzmweb_default`. O alias do nginx na `saml-network` é `saml-lab-nginx`.

**Fato.** O fluxo do laboratório, já implementado no código:

1. `GET /` mostra `home.blade.php`. O link é `/saml/login`.
2. `SamlController::login` grava `saml_state` na sessão Laravel e redireciona para `/sp-bridge/login.php?state=`.
3. `sp-bridge/public/login.php` exige state `[A-Za-z0-9]{32,64}`, monta `ReturnTo` com `BRIDGE_PUBLIC_URL` (só `http://localhost:<porta>`) e chama `SimpleSAML\Auth\Simple('mock-sp')->requireAuth`.
4. O SimpleSAMLphp envia o navegador ao MockSAML em `:4000`.
5. O ACS do SP recebe a resposta. O bridge grava `{state, attributes, iat}` no Redis por 60 segundos, chave `SAML_BRIDGE_REDIS_PREFIX` + `saml_bridge:` + código, sem `OPT_PREFIX`.
6. `SamlController::callback` faz `GETDEL`, confere o state com `hash_equals`, exige o atributo `email`, monta o nome com `firstName` e `lastName`, grava `User` na conexão Oracle e abre sessão Laravel.
7. O logout Laravel redireciona para `/sp-bridge/logout.php`. O metadata do MockSAML não tem SLO, então a sessão do IdP permanece.

**Fato.** `GET http://localhost:8088/` respondeu `200`, `PHP/8.4.28`, cookies `XSRF-TOKEN` e `laravel-session`, ambos `path=/` e `SameSite=lax`. Os valores dos cookies não são reproduzidos.

**Fato.** Sessão Laravel do laboratório, no `.env`: `SESSION_DRIVER=redis`, lifetime 120 minutos, sem criptografia. Redis do Compose, database 0. O código SAML usa um cliente phpredis próprio (`SamlService::take`), não o facade, para não aplicar `REDIS_PREFIX` duas vezes.

### 4.3 O que está completo e o que não serve para o PZM

Completo para o laboratório, com MockSAML e um único SP:

- login, ACS, código de uso único, state, criação do usuário local, logout local.

Incompleto ou inexistente para o objetivo PZM:

- nenhum AuthSource além de `admin` e `mock-sp`;
- `login.php` do bridge instancia a string `mock-sp`;
- não há parâmetro de tenant nem de aplicação de origem;
- o callback entrega a sessão ao Laravel do laboratório, não ao `auth.php` do PZM;
- não há SLS;
- não há chave de assinatura do SP;
- `BRIDGE_PUBLIC_URL` recusa qualquer host que não seja `localhost`;
- os atributos esperados são `email`, `firstName` e `lastName`, não os claims URI da Microsoft que o PZM configura em `SAML_EMAIL_ADDRESS` e `SAML_GROUP`.

---

## 5. Comparação

| Item | PZM | Clone original | Laboratório |
|---|---|---|---|
| Versão PHP | 8.4.27 no container `pzmweb-php`. Composer pede `^8.3`. Laravel 12. | Não há container. O `composer.json` aceita PHP `>=5.6`. Não foi executado. | 8.4.28 no container `saml-lab-php`. |
| Versão SimpleSAMLphp | O código pede a árvore `simplesamlphp-2.4.1` em caminho Windows. Essa árvore não está no container. | **1.18.7** (`composer.json`). Biblioteca `saml2` v3.4.4. | **2.4.13**, lido em `/var/www/simplesamlphp/composer.json` dentro do container. |
| Autoloader | Composer do Laravel (`vendor/autoload.php`). O SAML pede `src/_autoload.php`, ausente. | `lib/_autoload.php` e `vendor/autoload.php`. Não há `src/_autoload.php`. | O bridge faz `require` de `/var/www/simplesamlphp/src/_autoload.php`. O Laravel do laboratório não carrega esse arquivo. |
| AuthSources disponíveis | Nenhum arquivo local. O nome vem de `SAML_TENANT` no banco. Valor deste ambiente: não lido. Default da migration: vazio. | `admin`, `pzmapp-marista`. | `admin`, `mock-sp` (lido no container). |
| Tenant de teste | Não confirmado no banco. O hidden `SAML_TENANT` não é o que `auth.php` usa. | O único SP é `pzmapp-marista`. | Não há tenant. `mock-sp` é o SP do MockSAML, não o da PZM. |
| EntityID | Não configurado em arquivo. | `https://www.pzmapp.com.br/pzmsaml2/www/module.php/saml/sp/metadata.php/pzmapp-marista` | `http://localhost:8088/simplesaml/module.php/saml/sp/metadata.php/mock-sp` |
| IdP configurado | Nenhum no código. | `https://sts.windows.net/8a1ef6c3-8324-4103-bf4a-1328c5dc3653/` | `https://saml.example.com/entityid` (MockSAML) |
| Metadata do IdP | Não existe no PZM. | Arquivo presente e **vazio** de entidades. | Uma entidade, SSO em `http://localhost:4000/api/saml/sso`, com `certData`. |
| ACS | Seria o da instalação apontada por `SAML_URL`. Hoje o script local nem carrega. | `{host}/pzmsaml/www/module.php/saml/sp/saml2-acs.php/pzmapp-marista` | `http://localhost:8088/simplesaml/module.php/saml/sp/saml2-acs.php/mock-sp` |
| SLS | Não há chamada de logout SAML no fluxo lido. | O caminho do módulo existiria sob o mesmo `baseurlpath`. Não há endpoint de IdP no metadata. | Logout do bridge chama `logout()` do SP. O metadata do MockSAML não tem `SingleLogoutService`. |
| baseurlpath | Não se aplica: o SSP não está instalado aqui. | `pzmsaml/www/` | `http://localhost:8088/simplesaml/` |
| Certificado SP | Ausente. | `cert/my.pem` presente. Autoassinado, RSA, 2020–2030. | Ausente para `mock-sp`. |
| Chave privada SP | Ausente. | `cert/my.key` presente, RSA 2048. Par com o certificado: não confirmado. | Ausente. |
| Assinatura de requisição | Não há SP. | `redirect.sign` = TRUE, algoritmo RSA-SHA256. | Desligada. `mock-sp` não tem `redirect.sign` nem chave. |
| Criptografia de assertion | Não há SP. | `assertion.encryption` = FALSE. | Não configurada. O padrão do 2.4.13 em `Message.php` também é falso. |
| Gerenciamento de sessão | Sessão Laravel. Cookie observado: `laravel_session`, path `/`. | Sessão PHP do SimpleSAMLphp, cookie path `/`, secure falso, 12 h. Não está em execução. | Duas sessões: Laravel (`laravel-session`, Redis) e SimpleSAMLphp (`phpsession` no container). |
| Armazenamento de sessão | `SESSION_DRIVER` ausente no `.env`. O padrão do config é `file`. | `store.type` = `phpsession`, save path padrão do PHP. | Laravel no Redis do Compose. Estado do AuthnRequest no `phpsession` do container, não no Redis. |
| Endpoint HTTP acessível pelo PZM | O próprio nginx em `:9090` no host. De dentro do `pzmweb-php`, `saml-lab-nginx` **não resolve**. | Nenhum. | No host, `:8088`. De dentro do `pzmweb-php`, o nome `saml-lab-nginx` falha; `http://172.19.0.5/up` e `http://host.docker.internal:8088/up` responderam. |
| Redes Docker | Só `pzmweb_default`. Aliases `php` e `nginx`. | Nenhuma. | `saml-lab-php` em `pzmweb_default` **e** `saml-lab_saml-network`, com alias `php` nas duas. `saml-lab-nginx` só na `saml-network`, alias `saml-lab-nginx`. |

---

## 6. Comunicação entre os containers

**Fato.** Redes (`docker network ls`): `pzmweb_default` e `saml-lab_saml-network`.

**Fato.** `docker inspect`:

- `pzmweb-php`: só `pzmweb_default`, IP `172.18.0.4`, aliases `pzmweb-php` e `php`.
- `pzmweb-nginx`: só `pzmweb_default`, IP `172.18.0.5`, aliases `pzmweb-nginx` e `nginx`.
- `saml-lab-php`: `pzmweb_default` IP `172.18.0.3` aliases `saml-lab-php` e `php`; `saml-network` IP `172.19.0.4` aliases `saml-lab-php` e `php`.
- `saml-lab-nginx`: só `saml-network`, IP `172.19.0.5`, aliases `saml-lab-nginx` e `nginx`.
- `saml-lab-redis`: só `saml-network` (resolvido como `redis` = `172.19.0.3` a partir do `saml-lab-php`).

**Fato.** `getent hosts php` dentro de `pzmweb-php` devolveu **dois** endereços: `172.18.0.4` e `172.18.0.3`. Dentro de `pzmweb-nginx`, `getent hosts php` devolveu só `172.18.0.3`, que é o `saml-lab-php`. O `fastcgi_pass` do PZM é `php:9000`.

**Fato.** A resposta medida em `http://localhost:9090/login.php` veio com PHP **8.4.27**, que é o `pzmweb-php`, não o 8.4.28 do laboratório. Nesta amostra o FPM do PZM atendeu. O DNS continua com dois registros para o mesmo nome. Isso não é uma rota estável.

**Fato.** De `pzmweb-php`:

| Destino | Resultado |
|---|---|
| `http://saml-lab-nginx/up` | falhou (nome inexistente na `pzmweb_default`) |
| `http://172.19.0.5/up` | respondeu (IP atual do nginx do laboratório) |
| `http://host.docker.internal:8088/up` | respondeu |
| `http://172.18.0.5/up` | respondeu 8 bytes (`healthy` do nginx do PZM) |

**Fato.** Os dois PHP escutam 9000 na mesma rede, com o mesmo alias. Um `fastcgi_pass php:9000` pode cair no FPM que não tem `/var/www/html/pzmweb` montado. O `saml-lab-php` não monta o código do PZM. Se o nginx acertar nele, o script do PZM não existe nesse filesystem.

**Fato.** Cookies não incluem porta. `localhost:9090` e `localhost:8088` compartilham cookies de `localhost` com `path=/`. Os nomes hoje são diferentes (`laravel_session` e `laravel-session`), então um não sobrescreve o outro. O cookie `SimpleSAML` do laboratório, path `/`, seria enviado também ao PZM em `localhost` se os dois forem usados no mesmo navegador. O PZM ainda não grava esse cookie, porque o SSP não sobe lá.

**Fato.** O `phpsession` do SimpleSAMLphp do laboratório fica no container `saml-lab-php`, não no Redis e não no PZM. Está isolado do `laravel_session` do PZM. Não está isolado de um segundo processo que passasse a usar o mesmo save path dentro desse container.

**Recomendação.** Antes de qualquer prova cruzada, o `saml-lab-php` precisa perder o alias `php` na `pzmweb_default`. O nginx do PZM deve continuar resolvendo `php` só para `172.18.0.4`. O PHP do PZM deve chamar o laboratório por um nome estável (`saml-lab-nginx`) numa rede em que esse nome exista, não pelo IP `172.19.0.5`, que muda.

---

## 7. O AuthSource de teste, ponto a ponto

| Pergunta | Resposta confirmada |
|---|---|
| Nome exato | `pzmapp-marista` |
| Tenant que representa | O nome do AuthSource é o tenant SAML. Não há outro campo "tenant" no arquivo. A ligação com o `SAML_TENANT` do PZM é por convenção: o PZM passa esse nome a `Auth\Simple`. O valor no Oracle local não foi lido. |
| IdP | Azure AD `https://sts.windows.net/8a1ef6c3-8324-4103-bf4a-1328c5dc3653/` |
| Metadata suficiente para autenticar? | Não. `saml20-idp-remote.php` não tem essa entidade. |
| URLs e certificados necessários | Certificado e chave do SP estão em `cert/`. URL de SSO, SLO e certificado de assinatura do IdP não estão. |
| Depende de arquivos externos? | Sim: `cert/my.key`, `cert/my.pem`, e o metadata do IdP, que falta. `SAML_SIMPLESAML_PATH` do PZM é outro arquivo, de grupos, e não faz parte do AuthSource. |
| Pode ser reproduzido no laboratório? | A entrada de `authsources.php` e os arquivos de certificado podem ser montados no 2.4.13. Sem o metadata do IdP e sem um ACS registrado no Azure, o login real não completa. |
| Parâmetros incompatíveis | `baseurlpath` relativo do 1.18 não descreve o host do laboratório. `entityID` absoluto de produção não pode ser trocado sem o IdP. `NameIDPolicy => null` precisa de prova no 2.4. Senha de admin e `secretsalt` do 1.18 não devem ser copiados. O autoload `lib/_autoload.php` não serve no 2.4. |
| O que adaptar | `baseurlpath` do laboratório para a URL pública em que o ACS vai atender; copiar o par `my.pem`/`my.key` para o `certdir` do 2.4; gerar `saml20-idp-remote.php` a partir do federation metadata desse tenant Azure; manter `redirect.sign`, `sign.logout`, `assertion.encryption` e o algoritmo. Não reutilizar `mock-sp` para esse teste. |
| O que pedir ao time do IdP | Federation metadata do tenant `8a1ef6c3-8324-4103-bf4a-1328c5dc3653` (ou a URL de metadata). Confirmar o reply URL (ACS) registrado. Incluir o ACS do laboratório se o teste for feito fora de `www.pzmapp.com.br`. Confirmar se o AuthnRequest tem de ir assinado com o certificado `my.pem` de 2020. Confirmar os nomes dos claims de e-mail, nome e grupo, porque o dump em `atributes_pzm.txt` é de outro tenant (`45d567d2-...`). |
| Dá para testar sem a instalação de produção? | A mecânica PZM → bridge → MockSAML, sim, no laboratório, sem esse AuthSource. O login real `pzmapp-marista`, não: faltam metadata e o reply URL, e o clone não está no ar. Não é necessário entrar no servidor de produção para ler o que já está neste clone; é necessário obter o metadata do IdP, que o clone não trouxe. |

---

## 8. Bridge HTTP

### 8.1 O que ela faz hoje

**Fato.** `sp-bridge/public/login.php` não recebe AuthSource, tenant nem URL de retorno do cliente. O AuthSource é a constante `mock-sp`. O `ReturnTo` é montado no servidor com `BRIDGE_PUBLIC_URL`. Isso impede open redirect no trecho do bridge: o destino não vem do navegador.

**Fato.** O ACS não é uma rota Laravel. É o SimpleSAMLphp em `/simplesaml/module.php/saml/sp/saml2-acs.php/mock-sp`. O bridge só volta a rodar quando o SP redireciona para o `ReturnTo`.

**Fato.** Os atributos saem de `getAttributes()` e entram no Redis. O Laravel recupera com `GETDEL`. A segunda leitura falha. O state da sessão Laravel tem de ser igual ao state guardado junto dos atributos.

**Fato.** A "aplicação que iniciou" é sempre este Laravel. Não há identificador de cliente.

**Fato.** O nginx só executa `login.php` e `logout.php`. `bridge.php` não é endpoint HTTP.

### 8.2 Pode atender o PZM?

**Recomendação.** Pode, se deixar de conhecer `mock-sp` e o `User` do laboratório. O PZM não deve receber os atributos num formulário montado pelo browser como fonte de confiança. O formulário oculto de `saml_auth/auth.php` é o contrato legado; a adaptação segura é o PZM, no servidor, trocar um código por esses mesmos campos e só então chamar a lógica que hoje está em `auth.php` / `validateLogin()`.

O processo do PZM continua sem `require` do `_autoload.php`.

### 8.3 Contrato proposto, sem implementação

Pré-condição: `SAML_TENANT` do PZM está numa lista que o bridge também conhece. Para o teste, o único nome novo é `pzmapp-marista`. `mock-sp` permanece para o MockSAML.

**1. O PZM abre o fluxo.** O browser é enviado ao laboratório. O state nasce na sessão do PZM.

```http
GET /sp-bridge/login.php?authsource=pzmapp-marista&state=STATE40&client=pzm HTTP/1.1
Host: saml-lab-nginx
```

`state` continua `[A-Za-z0-9]{32,64}`. `authsource` só é aceito se estiver na lista do bridge. `client` escolhe a URL de volta, também numa lista fixa no bridge (por exemplo `http://localhost:9090/grupopzm/saml/callback`). O bridge não usa `ReturnTo` vindo da query.

**2. Depois do ACS**, o bridge grava o mesmo JSON de hoje e devolve o browser ao PZM:

```http
HTTP/1.1 303
Location: http://localhost:9090/grupopzm/saml/callback?code=CODIGO64
```

**3. O PHP do PZM resgata o código.** Chamada de servidor para servidor, não do browser.

```http
POST /sp-bridge/redeem.php HTTP/1.1
Host: saml-lab-nginx
Content-Type: application/json

{"code":"CODIGO64","state":"STATE40","client":"pzm"}
```

Resposta, uma vez só (`GETDEL`):

```json
{
  "state": "STATE40",
  "attributes": {
    "http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress": ["usuario@exemplo"],
    "http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname": ["Nome"],
    "http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname": ["Sobrenome"],
    "http://schemas.xmlsoap.org/ws/2008/06/identity/claims/groups": ["PZMAPP-9014"]
  }
}
```

Os nomes dos claims são os que o IdP mandar. O PZM continua escolhendo qual chave ler via `SAML_EMAIL_ADDRESS`, `SAML_GIVEN_NAME`, `SAML_SUR_NAME` e `SAML_GROUP`. O bridge não traduz grupo para código PZM. Essa regra fica em `saml_auth/auth.php`.

**4. O PZM monta, no servidor, o mesmo conjunto que o formulário oculto monta hoje:** `txtLogin`, `givenname`, `emailaddress`, `AD_RETURNED_GROUPS`, `USER_GRANTED_GROUPS`, `auth_method` 5 ou 6. Aí entra o `auth.php` legado. O browser não posta esses campos a partir do IdP.

O `redeem.php` precisa ser uma rota explícita no nginx, hoje bloqueada pelo `deny` de qualquer `.php` que não seja `login` ou `logout`. Isso é alteração futura, não feita aqui.

Estado, TTL de 60 segundos, `GETDEL` e `hash_equals` já existem em `SamlService` e `bridge_store`. Open redirect continua impedido se a URL de volta do `client=pzm` for constante no bridge, no mesmo estilo de `bridge_public_url()`.

---

## 9. Arquitetura

### 9.1 Atual

```mermaid
flowchart LR
  browser[Navegador]
  pzmNginx[pzmweb-nginx :9090]
  pzmPhp[pzmweb-php alias php]
  oracle[(Oracle PZM)]
  labNginx[saml-lab-nginx :8088]
  labPhp[saml-lab-php alias php]
  ssp[SimpleSAMLphp 2.4.13 mock-sp]
  mock[MockSAML :4000]
  redis[(Redis do laboratório)]

  browser --> pzmNginx --> pzmPhp --> oracle
  browser --> labNginx --> labPhp --> ssp --> mock
  labPhp --> redis
  pzmPhp -. alias php na mesma rede .-> labPhp
```

O PZM e o laboratório não formam um fluxo só. O clone 1.18 está fora desse desenho: é um diretório no host.

### 9.2 Recomendada

```mermaid
sequenceDiagram
  participant U as Navegador
  participant P as PZM :9090
  participant B as Bridge no laboratório
  participant S as SimpleSAMLphp 2.4.13
  participant I as IdP

  U->>P: POST login método 5 ou 6
  P->>U: redirect /sp-bridge/login.php?authsource=pzmapp-marista&state=
  U->>B: GET login
  B->>S: requireAuth do AuthSource pzmapp-marista
  S->>U: redirect AuthnRequest assinado
  U->>I: autentica
  I->>U: POST SAMLResponse no ACS do laboratório
  U->>S: ACS
  S->>B: volta ao ReturnTo fixo do bridge
  B->>U: 303 para o callback do PZM com code
  U->>P: GET callback?code=
  P->>B: POST redeem code+state
  B-->>P: atributos, uma vez
  P->>P: regras atuais de usuário e grupo
  P->>U: sessão PZM em main.php
```

### 9.3 Responsabilidades

| Ambiente | Fica com | Não fica com |
|---|---|---|
| PZM | Escolher método 5 ou 6, guardar state, resgatar atributos, criar usuário, associar grupos, sessão da aplicação. | Autoload do SimpleSAMLphp. |
| Clone 1.18 | Fonte da configuração `pzmapp-marista` e do par de chaves. | Atender HTTP. Não subir esse PHP ao lado do Laravel. |
| Laboratório | SimpleSAMLphp 2.4.13, bridge, Redis do código, MockSAML só para teste. | `USU_USER_SEC` e grupos do PZM. |
| IdP | Metadata, reply URL, claims. | Nada deste repositório substitui isso. |

### 9.4 O que alterar, quando for a hora

- Compose do laboratório: tirar o alias `php` do serviço na `pzmweb_default`. Colocar o nginx do laboratório acessível por DNS a partir do `pzmweb-php`.
- `sp-bridge/public/login.php`: AuthSource vindo da lista, não a string `mock-sp`.
- Nginx do laboratório: um endpoint de resgate, se for arquivo PHP novo.
- `simplesamlphp-config`: segunda authsource, certificados, metadata do Azure. `mock-sp` permanece para o MockSAML.
- PZM: `SAML_URL` apontando ao bridge; um callback que resgata o código e reentra no `auth.php`. Não apontar o `require` para o `_autoload.php`.

O que permanece isolado: processo PHP do PZM, processo PHP do laboratório, volume `saml-lab_simplesamlphp-data`, Redis do código SAML, sessão do PZM, Oracle do PZM, container Oracle.

### 9.5 Riscos

- Alias `php` duplicado pode fazer o nginx do PZM entregar pedido ao FPM do laboratório.
- `entityID` e ACS de produção, se apontados para `localhost`, falham no Azure ou, pior, passam a receber tráfego de teste no aplicativo real. O teste precisa de reply URL próprio, combinado com o IdP.
- Certificado de 2020 pode não ser o que o Azure tem cadastrado hoje. Só o time do IdP confirma.
- Os três GUIDs Azure diferentes (`8a1ef6c3`, `45d567d2`, `52d7731d`) mostram que o dump de atributos não é o tenant do AuthSource. Configurar claims a partir desse dump, no tenant `8a1ef6c3`, é hipótese falsa.
- Cookie `SimpleSAML` com path `/` em `localhost` atravessa as portas 9090 e 8088.
- `phpsession` não sobrevive a mais de um PHP do laboratório.
- Copiar `secretsalt` e senha de admin do 1.18 para o 2.4 mistura segredo antigo com formato novo. Gerar segredos novos no laboratório.
- A chave privada `my.key` não pode ir para o Git.
- Os bugs das linhas 10 e 48 de `saml_auth/auth.php` continuam valendo quando o PZM voltar a receber o POST legado. O contrato do redeem evita depender do formulário oculto, mas o código antigo segue no caminho se alguém chamar `saml_auth/auth.php` direto.

### 9.6 Dependências externas

- Metadata de federação do tenant `8a1ef6c3-8324-4103-bf4a-1328c5dc3653`.
- Reply URL do ACS do laboratório registrado nesse aplicativo, se o teste não for na URL `www.pzmapp.com.br`.
- Confirmação de que a assinatura deve usar o certificado `my.pem` presente no clone.
- Nomes dos claims de e-mail, givenName, surname e groups para esse tenant, gravados depois em `SAML_EMAIL_ADDRESS`, `SAML_GIVEN_NAME`, `SAML_SUR_NAME` e `SAML_GROUP` do tenant PZM.
- Valor atual de `SAML_TENANT` no Oracle do tenant local. Não está nos arquivos.

---

## 10. Plano

A ordem abaixo começa pelo conflito que já aparece no DNS. O MockSAML não depende do Azure e pode ser provado em paralelo, mas não substitui a etapa do metadata.

### Etapa 1 — DNS do PHP

- Objetivo: `php` na rede do PZM resolve só o `pzmweb-php`.
- Arquivos: `docker-compose.yml` do laboratório (alias de rede). Nenhum arquivo do PZM.
- Alteração: remover o alias `php` do `saml-lab-php` na `pzmweb_default`. Não recrear o Oracle. Recriar só o PHP do laboratório quando essa mudança for feita, fora desta investigação.
- Dependência: nenhuma do IdP.
- Conclusão: `docker exec pzmweb-nginx getent hosts php` mostra um único IP, o do `pzmweb-php`, e `GET /grupopzm/login.php` continua 200 com PHP 8.4.27.
- Risco: se o nginx já tiver resolvido `php` para o laboratório, o PZM fica instável até o alias sair. A amostra desta leitura ainda veio do PHP 8.4.27.

### Etapa 2 — Nome estável até o nginx do laboratório

- Objetivo: o `pzmweb-php` resolve `saml-lab-nginx` e recebe 200 em `/up`.
- Arquivos: `docker-compose.yml` (rede do nginx).
- Alteração: colocar `saml-lab-nginx` na `pzmweb_default` com alias `saml-lab-nginx`, ou uma rede interna só dos dois. Não usar o IP 172.19.0.5 como contrato.
- Dependência: etapa 1, para não criar outro alias `nginx` ambíguo. O PZM já tem alias `nginx`.
- Conclusão: de dentro do `pzmweb-php`, `getent hosts saml-lab-nginx` e `GET http://saml-lab-nginx/up` retornam o Laravel do laboratório (PHP 8.4.28).
- Risco: alias `nginx` nos dois projetos. O nome a publicar para o PZM é `saml-lab-nginx`, nunca `nginx`.

### Etapa 3 — MockSAML pelo browser do host

- Objetivo: provar que o bridge atual continua íntegro antes de mexer no AuthSource.
- Arquivos: nenhum, se o fluxo atual for só executado.
- Alteração: nenhuma.
- Dependência: laboratório no ar em `:8088` e MockSAML em `:4000`.
- Conclusão: login `laravel` / `lab.local` abre sessão no laboratório; o mesmo `code` na segunda vez responde 403; logout local responde 401 em `/saml/me`.
- Risco: baixo. Não exercita o PZM nem o Azure.

### Etapa 4 — AuthSource do clone no SimpleSAMLphp 2.4.13

- Objetivo: o container do laboratório enxergar `pzmapp-marista` além de `mock-sp`, com o par de chaves e sem subir o PHP 1.18.
- Arquivos: `simplesamlphp-config/authsources.php` (ou um arquivo incluído por ele), `certdir` do 2.4, `metadata/saml20-idp-remote.php`.
- Alteração: copiar os parâmetros não sensíveis da tabela da seção 3.2; colocar `my.pem` e `my.key` fora do Git; obter o metadata do IdP e gravar a entidade `https://sts.windows.net/8a1ef6c3-...`. Ajustar `baseurlpath` para a URL pública do laboratório. Não copiar `secretsalt` nem a senha de admin do 1.18. Tratar `NameIDPolicy` nulo como ponto de prova.
- Dependência: metadata entregue pelo time do IdP. Sem ele, a etapa não fecha.
- Conclusão: a administração do SimpleSAMLphp lista `pzmapp-marista`; o metadata do SP mostra `redirect.sign` e o certificado; o metadata remoto tem SSO e certificado de assinatura. Um AuthnRequest de teste sai assinado. O login no Azure só é critério da etapa 5.
- Risco: entityID de produção apontando para ACS de laboratório sem o IdP saber. Não publicar esse ACS no lugar do ACS de `www.pzmapp.com.br`.

### Etapa 5 — Login real no IdP

- Objetivo: um usuário de teste do tenant `8a1ef6c3` volta atributos ao bridge.
- Arquivos: os da etapa 4 e o `login.php` do bridge, quando o AuthSource deixar de ser fixo.
- Alteração: reply URL do laboratório registrado no Azure. AuthSource selecionável. `mock-sp` intacto.
- Dependência: etapas 2 e 4, e o time do IdP.
- Conclusão: o ACS do laboratório recebe a resposta, a assinatura confere com o certificado do metadata, e o Redis fica com os claims reais. O código não é aceito duas vezes.
- Risco: certificado `my.pem` rejeitado pelo Azure; claims com nomes diferentes dos do dump `atributes_pzm.txt`.

### Etapa 6 — PZM consome o código

- Objetivo: o PZM recebe atributos sem carregar o SimpleSAMLphp.
- Arquivos: parâmetro `SAML_URL` do tenant; um callback novo no PZM; `sp-bridge` no laboratório; nginx do laboratório.
- Alteração: `SAML_URL` passa a ser o login do bridge. O callback resgata o código e preenche o contrato que `auth.php` já espera (`txtLogin`, `givenname`, `emailaddress`, grupos, `auth_method`).
- Dependência: etapas 1, 2 e 5. Para um ensaio sem Azure, a etapa 3 no lugar da 5, com atributos do MockSAML e mapeamento explícito. Esse ensaio não valida claims Microsoft.
- Conclusão: o log do `pzmweb-php` não contém `require` de `_autoload.php`. O usuário de teste atravessa até `validateLogin`.
- Risco: os bugs das linhas 10 e 48 continuam se o callback reutilizar `saml_auth/auth.php` sem passar pelo redeem.

### Etapa 7 — Métodos 5 e 6 e grupos

- Objetivo: método 5 não cria usuário e não mexe em grupo; método 6 cria no primeiro acesso e sincroniza `AGRUPE_USU_GRP` e, quando o grupo casa o padrão de departamento, `crn_dep_usu`.
- Arquivos: `legacy/auth.php`, `legacy/appconn_flx.php`, `legacy/saml_auth/auth.php`. A correção dos bugs fica nesta etapa, não antes, para o teste mostrar o comportamento atual.
- Alteração: só depois que o redeem estiver estável. Ajustar a condição da linha 10 e a atribuição da linha 48 se o teste mostrar o método 5 aplicando grupo.
- Dependência: etapa 6 e um usuário de teste com grupos `PZMAPP-NNNN` conhecidos. `SAML_GROUP` tem de ser a claim certa. `SAML_SIMPLESAML_PATH` só entra se o teste usar um dos JSON já existentes.
- Conclusão: usuário inexistente no método 5 recebe a mensagem de identidades e não ganha linha em `USU_USER_SEC`. No método 6, a segunda autenticação entra e os grupos do POST batem com o banco.
- Risco: `_createUserAutomatically()` grava o que vier nos campos. O teste tem de usar só atributos resgatados do bridge, não um POST manual com nome de grupo.

---

## 11. O que não foi feito

- Não foi lida a tabela `environment_config` no Oracle. `SAML_TENANT`, `SAML_URL`, `AUTH_METHOD_LIST` e `DEFAULT_AUTH_METHOD` do tenant local continuam desconhecidos.
- Não foi baixado o federation metadata da Microsoft.
- Não foi confirmado que `my.key` e `my.pem` formam um par (o comando de modulus falhou).
- Não foi executado o login SAML do PZM. O caminho do autoload está ausente; a execução quebraria no `require`.
- Não foi alterado alias, rede, volume nem arquivo de configuração. O único arquivo escrito por este trabalho é este relatório.
