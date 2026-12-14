# Auditoria de arquitetura: SAML no PZMWeb e no SAML-Lab

Leitura em 11 de dezembro de 2026. Nenhum arquivo de aplicação foi alterado. Nenhuma escrita foi feita no Oracle. Nenhum segredo é reproduzido.

## Branches inspecionadas

| Repositório | Branch em uso | Commit | Observação |
|---|---|---|---|
| `/var/www/html/pzmweb` | `pzm-saml-lab` | `a37786fd34` | Acompanha `origin/pzm-saml-lab`. Há alteração local em `.env.local`, não lida nesta auditoria. |
| `~/projects/saml-lab` | `main` | `880c082` | Acompanha `origin/main`. |

Fatos sobre nomes pedidos e não encontrados no clone local:

- Não existe branch `pzm-lab-saml`. A branch de integração inspecionada chama-se `pzm-saml-lab`.
- Não existe branch `refatoracao-auth`. Existem `refatoracao-auth-ddd` e `refatoracao-auth-ddd-clean`, locais e em `origin`. Elas não foram abertas. O conteúdo delas não faz parte desta auditoria.
- `infra/next` existe e é ancestral conhecida de `pzm-saml-lab`. Não foi aberta.
- `saml-auth` e `origin/saml-remote-auth` existem. Não foram abertas.

Classificação usada no texto: **fato** é o que o código da branch inspecionada faz; **não confirmado** é o que depende de configuração, de outro processo ou de execução; **hipótese** é uma leitura que o código sugere e que não foi provada em runtime.

## 1. Resumo executivo

O formulário de login do PZM, nesta branch, envia os métodos 5 e 6 para `POST /saml/start`. O PZM grava state, método e tenant na própria sessão e manda o navegador ao bridge do SAML-Lab. O laboratório fala com o MockSAML, o SimpleSAMLphp valida a assertion e o bridge devolve ao PZM somente um `code`. O PZM resgata os atributos por HTTP, com Bearer, e inclui `legacy/auth.php` na sessão já aberta.

As regras de usuário, grupo, departamento, permissão e sessão continuam no PZM, em `legacy/auth.php` e `legacy/appconn_flx.php`. O laboratório não consulta o Oracle do PZM nesse caminho e não traduz `PZMAPP-*` para id numérico.

`legacy/saml_auth/auth.php` ainda implementa o SimpleSAMLphp dentro do PZM. O formulário atual não aponta para ele. `SAML_URL` não aparece mais no código.

O MockSAML 1.5.0 assina a assertion, mas emite só `id`, `email`, `firstName` e `lastName`, com nome e sobrenome iguais ao trecho do e-mail antes do `@`. Grupos, sobrenome distinto, atributo ausente e claim URI não saem desse IdP. Um catálogo de personas só é necessário para testes que dependam dessas formas. Não é peça da regra de negócio nem do contrato de produção com ADFS ou Azure.

## 2. Diagrama do fluxo atual

```mermaid
sequenceDiagram
    participant U as Navegador
    participant L as PZM login.php
    participant S as POST /saml/start
    participant B as pzm-login.php
    participant SP as SimpleSAMLphp mock-sp
    participant I as MockSAML :4000
    participant R as Redis do laboratório
    participant C as GET /saml/callback
    participant A as legacy/auth.php

    U->>L: escolhe método 5 ou 6
    L->>S: POST auth_method, Evento, _token, IDIOMA
    S->>S: sessão pzm_saml_lab com state, método e tenant
    S->>U: 302 para /sp-bridge/pzm-login.php?state=
    U->>B: state
    B->>SP: requireAuth mock-sp
    SP->>U: 303 SSO
    U->>I: usuário e domínio
    I->>U: SAMLResponse assinado
    U->>SP: ACS
    SP->>B: getAttributes
    B->>R: SET client, state, attributes, iat, EX 60
    B->>U: 303 callback do PZM?code=
    U->>C: code
    C->>C: apaga pzm_saml_lab
    C->>R: POST /saml/redeem Bearer, code, state, client
    R-->>C: attributes
    C->>A: include com $_POST montado
    A->>A: busca, regras, sessão ou acusu.php
```

O trecho entre o redirect ao laboratório e a volta com `code` não cria sessão de usuário no PZM. A sessão autenticada só nasce dentro de `legacy/auth.php`, depois de `validateLogin()` devolver verdadeiro.

## 3. Inventário

### Código novo da integração, em uso

| Arquivo | Responsabilidade |
|---|---|
| `legacy/scripts/slogin.php`, `handleChangeAuthenticationMethod` | Métodos 5 e 6 passam a ter action `saml/start`. |
| `legacy/login.php` | Formulário POST. Inclui `_token` para o CSRF do grupo `web`. |
| `routes/tenant/web.php` | `POST /saml/start` e `GET /saml/callback`, sob `SetTenant`. |
| `app/Http/Controllers/SamlLabStartController.php` | State, restrição ao tenant `grupopzm`, redirect ao laboratório. |
| `app/Http/Controllers/SamlLabCallbackController.php` | Valida `code`, apaga o state, resgata, mapeia e faz o handoff. |
| `app/Application/SamlLab/SamlLabSession.php` | Chave de sessão `pzm_saml_lab`. |
| `app/Application/SamlLab/SamlLabAttributeMapper.php` | Atributos resgatados viram o `$_POST` de `auth.php`. |
| `app/Infrastructure/SamlLab/SamlLabRedeemer.php` | POST servidor-servidor ao laboratório. |
| `app/Infrastructure/SamlLab/LegacyAuthHandoff.php` | Inclui `legacy/auth.php` sem chamar `laravel_loader()` de novo. |
| `config/saml_lab.php` | URLs, cliente e segredo lidos do ambiente. O valor do segredo não é documentado aqui. |
| `legacy/Utils/saml_bound_sql.php` | Predicado de e-mail e INSERT parametrizado do método 6. |
| `legacy/auth.php` | Busca dos métodos 5 e 6 por bind. O restante do login é o legado. |
| `legacy/appconn_flx.php` | Criação em uma transação. Grupos e departamentos continuam as funções antigas. |
| `legacy/Utils/database.php` | Helpers de bind, transação e liberação de cursor. |
| `legacy/Core/Database/ora_2_oci.php`, `ora_exec_sem_commit` | Execução sem commit automático, agora capturando `Throwable`. |

### Código legado ainda usado por esse fluxo

| Arquivo | Onde entra |
|---|---|
| `legacy/index.php` e `legacy/loader.php` | Abrem a tela `login.php` e qualquer `.php` legado. |
| `legacy/Utils/laravel_loader.php` | Cria a sessão Laravel antes do script legado. |
| `legacy/Utils/path_identification.php`, `identifyRequestPath` | No modo `path`, tira o tenant do primeiro segmento. |
| `legacy/Utils/pzmenv.php` | Lê parâmetro do tenant já resolvido. |
| `legacy/globlib.php`, `globlib_constants.php`, `globlib_arrays.php`, `globlib_js.php` | Constantes, catálogo `$aAplGrp`, alertas e redirects. |
| `legacy/appconn_flx.php`, `validateLogin`, `updateUserGroups`, `updateUserDepartments`, `_CheckAcessUser` | Regras depois que o `$_POST` existe. |
| `legacy/Utils/session_guard.php`, `pzmSendSessionCookie` | Reenvia o cookie depois de `session()->regenerate()`. |
| `app/Http/Middleware/SetTenant.php` | Chama `TenantBootstrapper` nas rotas Laravel. |
| `modules/Shared/.../TenantBootstrapper.php` | Identifica o tenant, liga o banco e carrega parâmetros. |

### Código legado que não participa do fluxo atual

| Arquivo | Por que está fora |
|---|---|
| `legacy/saml_auth/auth.php` | Nenhum formulário nem rota inspecionada inclui esse script. `slogin.php` não cita `saml_auth`. Busca por `SAML_URL` no código não retorna ocorrências. |
| SimpleSAMLphp em `C:/inetpub/wwwroot/simplesamlphp-2.4.1` | Caminho fixo só dentro de `legacy/saml_auth/auth.php`. |

Esse arquivo antigo continua no repositório. Existir não significa participar. A condição da linha 10 é sempre verdadeira por causa de `|| '6'`. A linha 48 atribui `auth_method = 6` em vez de comparar. São fatos do arquivo, não do fluxo que o navegador percorre agora.

### Código do SAML-Lab

| Arquivo | Responsabilidade no fluxo do PZM |
|---|---|
| `sp-bridge/public/pzm-login.php` | Inicia `mock-sp`, grava o código com `client` e redireciona só com `code`. |
| `sp-bridge/public/bridge.php` | State, AuthSource, cliente, callback fixo, Redis. |
| `sp-bridge/public/login.php` e `app/app/Http/Controllers/SamlController.php` | Fluxo antigo do próprio laboratório. Não é o callback do PZM. |
| `app/app/Http/Controllers/SamlRedeemController.php` e `SamlService::redeem` | Resgate. Não abre sessão e não cria `User`. |
| `simplesamlphp-config/authsources.php.example` | SP `mock-sp`. |
| `simplesamlphp-config/metadata/saml20-idp-remote.php` | SSO do MockSAML. |
| `docker-compose.yml`, `docker/nginx/default.conf` | Portas, rede e `SERVER_PORT` público. |

Sobreposição: os dois logins do laboratório (`login.php` e `pzm-login.php`) chamam o mesmo `requireAuth()` e gravam no mesmo prefixo Redis. A diferença é a presença de `client` e o destino do redirect. `SamlController::callback` exige as chaves `email`, `firstName` e `lastName` e cria usuário no Oracle do schema do laboratório. O PZM não passa por essa classe.

## 4. Métodos 5 e 6

Constantes em `legacy/globlib_constants.php`: `_AUTH_SAML_SIMPLE` é 5, `_AUTH_SAML_AUTO` é 6.

### Caminho comum até o `$_POST`

1. `legacy/login.php` lista os métodos de `AUTH_METHOD_LIST` ou, se o parâmetro estiver vazio, o array `$aAuthMethod`. O padrão inicial é `DEFAULT_AUTH_METHOD`. O formulário envia `auth_method`, `Evento=1`, `_token`, `IDIOMA`, `SAML_TENANT`, `return_url` e `TRY`. Não há campo `Lang`.
2. `slogin.php` define a action `saml/start` para os dois métodos. O clique não exige usuário nem senha.
3. `SamlLabStartController` só aceita o identificador de tenant `grupopzm`. Outro tenant recebe 403. Método diferente de 5 ou 6 recebe 422. Segredo vazio, cliente vazio ou URL inválida recebem 403. O campo `SAML_TENANT` do formulário não é lido.
4. A sessão guarda `state`, `auth_method`, `tenant`, `idioma` e `lang` em `pzm_saml_lab`.
5. O navegador vai a `SAML_LAB_LOGIN_URL?state=`. O padrão de `config/saml_lab.php` é `http://localhost:8088/sp-bridge/pzm-login.php`.
6. No retorno, `SamlLabCallbackController` aceita só a query `code`, com 64 hexadecimais. Apaga `pzm_saml_lab` antes do resgate. State, método ou tenant divergentes respondem 403.
7. `SamlLabRedeemer::redeem` envia `code`, `state` e `client` com Bearer. Falha de rede, status diferente de 200 ou corpo sem `attributes` voltam para `/{tenant}/login.php`.
8. `SamlLabAttributeMapper::postFields` lê as chaves configuradas no tenant:

| Parâmetro | Efeito comprovado |
|---|---|
| `SAML_EMAIL_ADDRESS` | Primeiro valor vira `txtLogin` e `emailaddress`. Vazio ou ausente: o mapper devolve null e o callback volta ao login. |
| `SAML_GIVEN_NAME` | Base de `givenname`. Mesma recusa se faltar. |
| `SAML_SUR_NAME` | Se houver valor, é acrescentado a `givenname` com um espaço. |
| `SAML_GROUP` | Lista usada em grupos e departamentos. Vazio: lista vazia. |
| `SAML_SIMPLESAML_PATH` | JSON local de apelidos, só no método 6 e só quando o valor não casa `PZMAPP-` mais quatro dígitos. |

`SAML_SAM_ACCOUNT_NAME` e `SAML_TENANT` não entram nesse mapper. `SAML_TENANT` só é o AuthSource dentro de `legacy/saml_auth/auth.php`, arquivo fora do fluxo.

O método 6 preenche `USER_GRANTED_GROUPS` com ids separados por `*`. O método 5 grava esse campo vazio. `atualiza_departamentos_no_login` vale `1` se algum grupo casa `^PZMAPP-\d{4}-\d+-[1-4]$`. O laboratório não faz essa tradução. Ela está em `SamlLabAttributeMapper::grantedGroups` e `hasDepartmentGroup`.

`LegacyAuthHandoff::transfer` copia esse array para `$_POST` e inclui `legacy/auth.php`.

### Busca e normalização do e-mail

`legacy/auth.php` aplica `strtoupper` em `txtLogin` antes da busca. Para os métodos 5 e 6 o predicado é `pzm_saml_email_lookup_where()`:

`UPPER(regexp_replace(usu_email, '[[:space:]]+', '')) = UPPER(:saml_login)`

Os espaços da coluna são removidos. Os espaços do valor enviado não são. **Fato de código.** O efeito com um e-mail real no Oracle não foi executado.

A consulta lê `USU_USER_SEC`, `UPW_PUSU` e `PER_PERIODO`. Não seleciona `ORG_ID`, `EMP_ID`, `DIV_ID`, nomes de organização, `DIV_UK` nem `USU_TIPO`. A gravação da sessão, mais adiante, lê essas chaves do array do fetch. **Não confirmado** se o OCI as preenche por outro mecanismo ou se ficam nulas.

### Quando o usuário existe

Os dois métodos chamam `validateLogin()`. Não há verificação de senha SAML.

`validateLogin` impede o login, com alerta e script para `login.php`, quando `USU_STATUS` é `_BLOQUEADO`. Devolve `false`. `auth.php` então apenas retorna. Não cai no `acusu.php` desse outro ramo.

Status diferente de ativo e de bloqueado invalida a sessão e emite script para `acusu.php` com o texto do status.

Usuário ativo expirado ou inativo além de `INATV_USU_DIAS` recebe alerta. Essa ramo não dá `return`. A execução pode continuar. `$Status` só é definido em alguns caminhos. A comparação com `_EXPIRADO` pode usar variável indefinida. **Não confirmado em runtime.**

Se `USU_GRUPO` está vazio, há checagem de dia e horário em `PER_PERIODO`. O INSERT automático grava `USU_GRUPO` 1, então o usuário recém-criado não entra nessa checagem na autenticação seguinte.

No sucesso, os dois métodos atualizam `USU_DATA_ULOG`, `USU_HORA_ULOG`, `USU_LOGIN_ERRO`, `USU_REMOTO_UIP` e `USU_REMOTO_UHOST`.

Só o método 6, ainda dentro de `validateLogin`, chama `updateUserGroups`. Departamentos só se `atualiza_departamentos_no_login === '1'`.

### Quando o usuário não existe

Método 5: alerta “Usuário não encontrado. Contate a equipe de identidades” e script para `login.php`. Não cria registro.

Método 6: `_createUserAutomatically()`. Sucesso mostra o alerta de primeiro acesso. Falha mostra que o usuário não foi habilitado. Os dois casos emitem script para `login.php`.

Nenhum dos `case` dá `return`. Em seguida `auth.php` invalida a sessão e emite `location.href='acusu.php'`. `_MsgBox` e `_NavigatePage` só escrevem `<script>`. O último `location.href` é `acusu.php`. **Fato da ordem dos scripts.** O navegador não foi executado nesta auditoria.

A criação não abre sessão e não aplica grupos. Grupos e departamentos esperam uma autenticação posterior, quando o e-mail já existe e `validateLogin` roda.

### Criação automática

`_createUserAutomatically` obtém `USU_ID` pela sequence. Se o retorno não for numérico, devolve `false`.

Três comandos na mesma conexão, commit só no fim, em `_DBExecBoundTransaction`:

- `USU_USER_SEC`, com binds de `pzm_saml_automatic_user_insert`.
- `UPW_PUSU` (`USU_ID`, `UPW_SEQ` 0).
- `UPW_PUSU_HASH` (`USU_ID`, `UPW_SEQ` 0).

Falha em qualquer um desfaz a transação. A conexão é fechada no `finally`. Não há INSERT em `AGRUPE_USU_GRP`, `GAPP_USU` nem `CRN_DEP_USU`.

Valores comprovados no INSERT de `USU_USER_SEC`:

| Campo | Origem |
|---|---|
| `USU_NOME` | `givenname`, já com sobrenome quando ele existe |
| `USU_EMAIL` | e-mail em maiúsculas, sem espaços |
| `USU_GE` | `txtLogin` já em maiúsculas |
| `USU_LOGIN` | `md5` desse `txtLogin`. A busca SAML seguinte não usa essa coluna |
| `USU_NIVEL` | `_NV_DIV` (3) |
| `USU_STATUS` | `_ATIVO` (1) |
| `USU_TIPO` | `_USUARIO` (1) |
| `USU_VINCULO` | literal 1 |
| `EH_ID` | literal 265 |
| `USU_EXPIRA` | 0 |
| `USU_MOD_PASS`, `USU_MOD_AS`, `USU_AUTH` | 0 |
| `USU_GRUPO` | 1 |
| `USU_PERIODO` | 0 |
| `USU_AUDIT` | 1 |
| `USU_RENOVA_PWD` | 0 |
| Datas | início hoje; fim o mesmo dia e mês daqui a 100 anos |

O mapper novo não envia as chaves de flag. Valem os padrões de `pzm_saml_bound_default`. `EH_ID` 265 não tem, neste código, a entidade de negócio nomeada. É um literal.

### Grupos

`updateUserGroups` compara `USER_GRANTED_GROUPS` com `AGRUPE_USU_GRP`. Inclui o que falta e remove o que sobra. `$aAplGrp`, em `legacy/globlib_arrays.php`, traduz o id `9011` para o aplicativo. O último dígito do id é o nível gravado em `GAPP_USU`.

Lista do AD vazia e usuário com grupos: todos os grupos são removidos. Listas iguais: as tabelas de grupo não mudam, mas `_SetUserAppAccess` ainda roda. Sem grupo restante, essa função emite alerta e script para `login.php?action=blocked` e não faz `validateLogin` devolver `false`. A função segue, atualiza o último login e devolve `true`. A sessão autenticada ainda pode ser gravada, e `auth.php` emite outro script para `main.php`. **Fato de controle.** Qual tela o navegador mostra depende da ordem dos scripts.

O catálogo do mapper gera `9011`–`9015` e, para os prefixos 902, 903, 904, 905, 906, 907, 908, 909, 910, 911, 912, 913, 914, 916, 918, 922, 926, 927 e 929, os níveis 1 a 4. A regex `PZMAPP-` mais quatro dígitos também casa o começo de `PZMAPP-9081-12-2`, então esse valor concede o grupo `9081` e marca departamento.

### Departamentos

`updateUserDepartments` só roda no método 6 com o flag `1`. Apaga todas as linhas de `CRN_DEP_USU` daquele `usu_id`. Relê grupos no padrão `PZMAPP-908` mais um dígito, código e nível 1–4. Departamento ausente em `CRN_DEP_DEPARTAMENTO` é ignorado. Dois grupos com o mesmo código ficam com o nível do último.

### Permissão depois da sessão

`_CheckAcessUser` usa `_AcessUserAD` quando `session('cb_aut')` é 6. O método 5 usa `_AcessUser`. `_AcessUserAD` chama `UserPermissionManager::retonar_permissoes` com `session('APL_ID')`. Isso é autorização de tela, não a autenticação SAML.

### Fim do fluxo autenticado

Com `validateLogin` verdadeiro, `auth.php` grava a sessão, regenera o id se os headers ainda não foram enviados, reenvia o cookie e emite script para `main.php?bPanel=0&popup=1`. Renovação de senha por prazo só vale para `_AUTH_LOCAL`. `USU_MOD_AS == 1` desvia para `frm_mod_pass_as.php`, salvo quando `$_POST['CB_AUT']` é 2FA. O mapper não envia `CB_AUT`. Usuário SAML com `USU_MOD_AS` 1 cai nessa tela. `return_url` só é honrado se `isValidUrl` e `isValidTenantPath` aceitarem. O mapper também não envia `return_url`.

### Diferença entre 5 e 6

| Ponto | Método 5 | Método 6 |
|---|---|---|
| Início | `saml/start` | `saml/start` |
| Busca | e-mail com bind | o mesmo predicado |
| Usuário ausente | não cria; termina em `acusu.php` | cria o registro e também termina em `acusu.php`, sem sessão |
| `USER_GRANTED_GROUPS` | vazio | ids separados por `*` |
| Grupos e aplicativos | não altera | diferença em `validateLogin` |
| Departamentos | não altera | só com flag `1` |
| Autorização de tela | `_AcessUser` | `_AcessUserAD` |
| Sessão autenticada | só se o usuário já existir e `validateLogin` for verdadeiro | igual; portanto não na criação |

## 5. Banco de dados

Nenhuma destas operações foi executada nesta auditoria. A lista é o que as funções chamam.

| Operação | Objeto | Função |
|---|---|---|
| SELECT | `USU_USER_SEC`, `UPW_PUSU`, `PER_PERIODO` | `legacy/auth.php`, busca do login |
| SELECT | `USU_USER_SEC` de novo, no ramo de hash antigo | o mesmo arquivo, se o primeiro fetch não acha linha. Nos métodos 5 e 6 o `$where` da primeira busca permanece o predicado de e-mail |
| UPDATE | `USU_USER_SEC` último acesso e, no bloqueio local, status | `validateLogin` e o ramo de senha local. O bloqueio por tentativas é só `_AUTH_LOCAL` |
| SEQUENCE | `USU_ID` | `_DBSeqCod` dentro de `_createUserAutomatically` |
| INSERT | `USU_USER_SEC`, `UPW_PUSU`, `UPW_PUSU_HASH` | transação do método 6 |
| SELECT, INSERT, DELETE | `AGRUPE_USU_GRP` | `_GetUserAccessGroups`, `_UserGrantAccessGroup`, `_UserRevokeAccessGroup` |
| SELECT, INSERT, UPDATE, DELETE | `GAPP_USU` | `_SetAppAccess`, `_RevokeAppAccess` |
| SELECT | `CRN_DEP_USU` com `CRN_DEP_DEPARTAMENTO` | log dos departamentos atuais |
| DELETE, INSERT | `CRN_DEP_USU` | `updateUserDepartments` |
| SELECT | `CRN_DEP_DEPARTAMENTO` | achar `CRN_DEP_ID` pelo código |

Transação comprovada: só os três INSERTs da criação. `_DBExecBoundTransaction` faz commit no fim ou rollback se um comando devolve falso ou lança. Grupos e departamentos usam `_DBExecSQL`, que commita cada comando. **Fato do helper usado.** Não há procedure nem function Oracle no caminho rastreado. Bind comprovado: `:saml_login` na busca e os binds do INSERT (`:usu_nome`, `:usu_email`, `:usu_ge`, `:usu_login` e os flags). Vários UPDATEs e os comandos de grupo interpolam ids numéricos na SQL.

Falha de `_DBLogon` encerra o processo no helper de banco. O texto exibido não foi reexecutado.

O SAML-Lab, no fluxo do PZM, não abre essas tabelas. O fluxo antigo do laboratório grava `User` na conexão Oracle do próprio schema `SAML_LAB`, em `SamlController::callback`. Isso não é o login do PZM.

## 6. Sessão

Há três momentos diferentes.

**Sessão HTTP anônima, ao abrir `login.php`.** `legacy/index.php` inclui `loader.php`, que chama `laravel_loader()`. Essa função inicia o driver de sessão, usa o cookie existente ou gera um id, e envia o cookie se o pedido ainda não tinha cookie. `login.php` grava `IDIOMA` a partir da query.

**Sessão pendente do SAML.** `SamlLabStartController` grava `pzm_saml_lab` na sessão Laravel já aberta pelo middleware `web`. O callback apaga essa chave antes do resgate. Um resgate que falha não restaura o state.

**Sessão autenticada.** Só `legacy/auth.php`, depois de `validateLogin` verdadeiro, grava `LAST_ACTIVITY`, `LANG`, `IDIOMA`, `ST_ACC` (`CUSTOMER_ID` do tenant), dados de organização, empresa e divisão, `usu_id`, `grp_id`, `usu_nome`, `usu_nivel`, `nivel_grupo`, `div_uk`, `audita`, `usu_tipo`, `adm_local`, `eh_id`, `login` e `cb_aut`. Em seguida `session()->regenerate()` e `pzmSendSessionCookie`, se os headers ainda não foram enviados.

O cookie usa nome, path, `secure`, `httponly`, domínio e `SameSite` de `config/session.php`. O nome padrão é o slug de `APP_NAME` mais `_session`. A duração padrão é 120 minutos. `bootstrap/app.php` deixa esse cookie fora da criptografia, para o legado ler o mesmo valor.

`loader.php` recusa a sessão se `usu_id` existir sem `ST_ACC`, se o usuário não pertencer ao tenant atual, ou se `pzm_revoke_inactive_session` disparar.

O tenant das rotas Laravel vem de `TenantBootstrapper` e da estratégia em `TENANCY_STRATEGY`. No modo `path`, `identifyRequestPath` descarta o primeiro segmento. Qual estratégia está ativa neste ambiente é configuração. Não foi lida de um `.env`.

Autenticação SAML, neste desenho, é a assertion validada no laboratório mais o resgate. Autorização é `_CheckAcessUser` e as tabelas de grupo, depois que `cb_aut` já está na sessão. A sessão HTTP autenticada é o terceiro passo e só existe se `validateLogin` devolver verdadeiro.

Funções que leem essa forma de sessão, entre as rastreadas: `_CheckAcessUser`, `_AcessUserAD`, `UserPermissionManager` (comparação com `_AUTH_SAML_AUTO` em `legacy/Utils/UserPermissionManager.php`) e `loader.php`.

## 7. SAML-Lab

### SimpleSAMLphp

O SP versionado em `authsources.php.example` é `mock-sp`. O entityID é `http://localhost:8088/simplesaml/module.php/saml/sp/metadata.php/mock-sp`. O IdP é `https://saml.example.com/entityid`. Não há `authproc` nem mapa de atributos nessa fonte. `config.php` e `authsources.php` reais não entram no Git. O exemplo usa `baseurlpath` relativo `simplesaml/` e `trusted.url.domains` vazio.

O metadata remoto aponta o SSO Redirect e POST para `http://localhost:4000/api/saml/sso`. Não há `SingleLogoutService`. O certificado público está no arquivo. O corpo não é copiado aqui.

O Nginx publica `8088` e passa a porta do cabeçalho `Host` como `SERVER_PORT` tanto no PHP do SimpleSAMLphp quanto no do bridge. Isso mantém `:8088` no ACS quando o navegador pede `localhost:8088`.

`pzm-login.php` chama `requireAuth(['ReturnTo' => ...])` e, na volta, `getAttributes()`. A validação da assinatura, do destinatário e do horário é do SimpleSAMLphp, não de código do bridge. Os atributos são gravados sem renomear.

### MockSAML 1.5.0

IdP de teste na porta 4000. No fluxo do SP, a tela só pede usuário e domínio. A senha não é enviada. O handler `/api/saml/auth` monta `id`, `email`, `firstName` e `lastName`. Nome e sobrenome são o trecho local do e-mail. Não há grupos nem claims URI. `createSAMLResponse`, em `@boxyhq/saml20` 2.0.0, coloca `claims.raw` no `AttributeStatement` e assina a assertion e o `Response`.

O navegador escolhe o e-mail. Não escolhe o mapa de atributos. `ALLOWED_EMAIL_DOMAINS=*` no Compose aceita qualquer domínio.

### Bridge e Redis

`bridge_state_valid` exige `[A-Za-z0-9]{32,64}`. AuthSource só pode ser vazio ou `mock-sp`. `callback` e `authsource` na query são ignorados. O destino do PZM sai de `PZM_SAML_CALLBACK_URL`.

A chave é `SAML_BRIDGE_REDIS_PREFIX` + `saml_bridge:` + 64 hex. O valor é `{state, client, attributes, iat}`. O TTL do Redis é 60 segundos. O prefixo do Compose é `laravel-database-`. O cliente phpredis do bridge não usa `OPT_PREFIX`.

`POST /saml/redeem` não usa sessão nem CSRF. Bearer com `hash_equals`. Corpo `code`, `state`, `client`. O cliente tem de ser o configurado, padrão `pzm`. A Lua só apaga a chave quando state, client e prazo conferem. Divergência mantém a chave. Segundo uso, com a chave já apagada, responde `not_found`. Código com `client` não é consumido por `SamlService::pull`, usado no callback antigo do laboratório.

Erros do resgate: 401 sem Bearer válido, 422 com formato ou cliente rejeitados, 404 para `not_found` e `expired`, 409 para `state_mismatch`, `client_mismatch` e `invalid_payload`.

### O que cada lado faz

| Laboratório | PZM |
|---|---|
| Redirect ao IdP, ACS, assinatura, atributos crus, código de uso único | Tenant, método 5 ou 6, nomes das claims, tradução de grupos, busca, criação, permissão, sessão |

## 8. Dependências e acoplamentos

Isto é o que impede o laboratório de assumir sozinho as regras hoje executadas no PZM. Não é uma proposta de correção.

**Funções legadas.** `validateLogin`, `_createUserAutomatically`, `updateUserGroups`, `updateUserDepartments`, `_CheckAcessUser` e os redirects em JavaScript estão em `appconn_flx.php` e `globlib_js.php`. O handoff as alcança incluindo o arquivo, não por uma interface.

**Sessão.** O resultado útil do login é um conjunto fixo de chaves (`usu_id`, `cb_aut`, `ST_ACC`, organização, grupo). Telas legadas leem essas chaves. O laboratório não as conhece e, pela restrição desta auditoria, não deve passar a conhecê-las.

**Tenant.** `pzmenv` só existe com o tenant já resolvido no PZM. Os nomes `SAML_EMAIL_ADDRESS`, `SAML_GIVEN_NAME`, `SAML_SUR_NAME`, `SAML_GROUP` e `SAML_SIMPLESAML_PATH` estão no cadastro de parâmetros do PZM. O start só aceita o identificador `grupopzm`.

**Configuração.** `config/saml_lab.php` no PZM e o ambiente do PHP no laboratório precisam concordar em URL, cliente e segredo. O segredo não viaja no código versionado do Compose do laboratório. Ele entra pelo ambiente do Laravel.

**Oracle.** Sequence, tabelas e o literal `EH_ID` 265 são esquema do PZM. O PHP do laboratório está na rede `pzmweb_default` por causa do fluxo antigo que grava `User` no schema `SAML_LAB`. O resgate do PZM não usa essa conexão. Passar a criação de usuário para o laboratório criaria dependência direta desse esquema.

**Redis.** Só o laboratório guarda o código. O PZM não fala com esse Redis. Fala HTTP com `/saml/redeem`.

**Estruturas internas.** `$aAplGrp`, `_NV_DIV`, `_ATIVO`, o padrão `PZMAPP-908{d}-{código}-{nível}` e o flag `atualiza_departamentos_no_login` são vocabulário do PZM. O mapper novo já duplica o catálogo de grupos que o arquivo `saml_auth/auth.php` tinha escrito à mão.

**SimpleSAMLphp.** O SP do laboratório está acoplado ao entityID, ao certificado e à URL de SSO do MockSAML. `requireAuth` e `getAttributes` são a borda. O bridge não interpreta XML.

**MockSAML.** A assertion real não contém os atributos de que os métodos 5 e 6 precisam para um teste fiel de grupos e sobrenome. A biblioteca aceitaria um mapa em `claims.raw`. A aplicação 1.5.0 não oferece esse mapa.

## 9. Fluxo antigo e fluxo atual

| Etapa | Arquivo antigo `legacy/saml_auth/auth.php` | Fluxo desta branch |
|---|---|---|
| Quem inicia | O próprio script, se fosse o action do formulário | `slogin.php` aponta para `saml/start` |
| IdP | SimpleSAMLphp no caminho Windows fixo, AuthSource `SAML_TENANT` | MockSAML, AuthSource `mock-sp` do laboratório |
| Volta | Formulário POST para `SAML_REDIRECT_URL` ou `../auth.php`, com atributos em campos hidden | Navegador só leva `code`. Atributos vêm do resgate |
| Grupos | Traduzidos nesse arquivo, e a atribuição da linha 48 faz o bloco rodar mesmo no método 5 | Traduzidos em `SamlLabAttributeMapper`, só no método 6 |
| Criação e sessão | Iguais, porque os dois caminhos incluem ou postam para `legacy/auth.php` | Igual no miolo de `auth.php` |

O miolo de negócio não foi substituído. Foi trocada a origem do `$_POST`.

## 10. Arquitetura futura, só a partir do que o código mostra

O contrato que já existe separa protocolo e sessão. O laboratório entrega atributos. O PZM decide o usuário e grava a sessão. A restrição de não depender do legado nem do DDD do PZM impede o laboratório de incluir `auth.php`, de chamar `pzmenv` ou de usar as classes `SamlLab*` do PZM.

O que pode migrar para o laboratório sem levar sessão nem Oracle:

- escolha do IdP, hoje presa a `mock-sp` e ao metadata do MockSAML;
- leitura da assertion, já feita pelo SimpleSAMLphp;
- seleção das claims por nome, hoje em `SamlLabAttributeMapper` e nos parâmetros do tenant;
- a tradução de strings `PZMAPP-*` para ids e para o flag de departamento, hoje duplicada entre o mapper e o arquivo antigo.

Essa tradução é regra do PZM expressa em strings. Se ela for centralizada no laboratório, o laboratório precisa receber os nomes das claims e devolver um resultado já decidido: e-mail, nome, lista de ids de grupo e lista de departamentos. Quem aplica isso em `USU_USER_SEC`, `AGRUPE_USU_GRP`, `GAPP_USU` e `CRN_DEP_USU` continua sendo o PZM, porque essas tabelas e a sessão são dele. Mover o SQL para o laboratório acoplaria o laboratório ao esquema e à sequence `USU_ID`.

O que permanece no PZM:

- identificar o tenant e guardar o método 5 ou 6 escolhido na tela;
- estabelecer `usu_id`, `cb_aut`, `ST_ACC` e o cookie;
- executar a escrita Oracle e `_CheckAcessUser` enquanto as telas lerem a sessão legada.

Contrato necessário, ainda não existente como API de negócio:

- entrada: state de uso único e o contexto mínimo do tenant (nomes das claims, não o objeto Tenant do PZM);
- saída: atributos crus ou, quando a regra tiver migrado, e-mail, nome e as listas já interpretadas;
- o PZM não aceita e-mail, nome ou grupos vindos da query string. Isso já é verdade no callback atual.

ADFS ou Azure entram como outro metadata de IdP no SimpleSAMLphp do laboratório. O bridge e o resgate não precisam conhecer o fornecedor. O MockSAML permanece o IdP de teste enquanto o entityID de teste for o dele.

Catálogo de personas: não é requisito da regra nem do consumidor futuro. É requisito só dos testes que precisem de sobrenome distinto, grupos `PZMAPP-9011` e `PZMAPP-9081-12-2`, grupo desconhecido, repetido, atributo ausente ou claim URI. O MockSAML 1.5.0 não emite essas formas. Sem esse catálogo no IdP, esses casos não atravessam uma assertion assinada. Testes que só variam o e-mail de um usuário já existente ou inexistente no Oracle do PZM dispensam persona: o e-mail livre do MockSAML basta, e a existência continua sendo dado do PZM.

A branch que esta auditoria viu é `pzm-saml-lab`. Ela é a integração temporária de fato. `refatoracao-auth` não está neste clone. O consumidor definitivo não pôde ser comparado. Qualquer sessão nova teria de continuar produzindo as chaves que `loader.php` e `_CheckAcessUser` leem, ou essas telas teriam de mudar junto. Isso não foi verificado na branch `refatoracao-auth-ddd`.

## 11. Lacunas e riscos

- Vários `location.href` na mesma resposta. A ordem está no código. O navegador não foi medido. O último script do usuário inexistente é `acusu.php`, mesmo depois do alerta de primeiro acesso do método 6.
- Usuário sem grupos no método 6 pode receber sessão e também o script de `login.php?action=blocked`, porque `_SetUserAppAccess` não interrompe `validateLogin`.
- O ramo de login expirado não retorna. **Não confirmado** se a sessão chega a ser criada.
- `ORG_ID` e colunas vizinhas são gravadas na sessão sem estar no `SELECT`.
- `EH_ID` 265 e `USU_VINCULO` 1 são literais sem documentação no código do INSERT.
- O tenant de start está fixo em `grupopzm`.
- Os nomes reais das claims dependem do parâmetro do tenant. Não foram lidos do banco.
- O roteamento do Nginx que manda `login.php` para `legacy/index.php` e `/saml/start` para o `public/index.php` não foi aberto nesta auditoria. O código prevê os dois despachos.
- O MockSAML pode reutilizar a sessão do IdP. O metadata não tem logout. Um segundo login pode não pedir usuário.
- `logout.php` do bridge ainda fixa `mock-sp` e devolve a mensagem interna da exceção.
- `.env.local` do PZM está modificado e ficou de fora de propósito.

## 12. Ordem recomendada de migração

1. Manter o contrato atual: navegador só com `code`; atributos só no resgate; sessão só no PZM. Não incluir `auth.php` a partir do laboratório.
2. Só se os testes de grupo e sobrenome forem necessários: emitir essas claims na assertion, por catálogo no IdP. Não gravar a persona no Redis e não reescrever `getAttributes()`.
3. Extrair a leitura das claims e a tradução `PZMAPP-*` para um resultado explícito, ainda aplicado pelo PZM nas tabelas e na sessão.
4. Trocar o metadata do IdP quando ADFS ou Azure entrarem. O resgate e o `$_POST` de `auth.php` permanecem.
5. Quando o consumidor definitivo da sessão existir, fazê-lo gravar as mesmas chaves que `loader.php` e `_CheckAcessUser` leem, ou alterar esses leitores no mesmo passo. A branch `refatoracao-auth-ddd` precisa ser lida antes desse passo. Ela não foi lida aqui.
6. Deixar `legacy/saml_auth/auth.php` fora do caminho até decidir removê-lo. Hoje ele não é chamado, mas continua no repositório com o comportamento descrito na seção 3.
