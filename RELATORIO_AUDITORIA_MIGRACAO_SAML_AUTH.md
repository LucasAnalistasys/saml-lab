# Auditoria de aderência: `saml_auth/auth.php` e o SAML-Lab

Leitura do código em 14 de dezembro de 2026. Nenhum arquivo de aplicação foi alterado. Nenhum teste foi executado. Nenhum segredo é reproduzido.

Escopo: o que o repositório `~/projects/saml-lab` faz hoje, comparado com as responsabilidades de `/var/www/html/pzmweb/legacy/saml_auth/auth.php`. Código do PZM só entra para mostrar quem consome o laboratório e para não contar como implementação do laboratório uma classe que mora no PZM.

Classificação: **fato** é o que o arquivo faz; **inferência** é consequência arquitetural desse fato; **não confirmado** é o que dependeria de configuração ou de execução.

## 1. Resumo executivo

O SAML-Lab já substitui a parte de protocolo de `saml_auth/auth.php`: inicia o SimpleSAMLphp, obtém os atributos do IdP e devolve o resultado ao PZM por um código de uso único, sem formulário HTML oculto. O resgate entrega o mapa cru de atributos. Não entrega e-mail, nome, grupos concedidos nem o flag de departamento já interpretados.

O arquivo original também escolhe o método 5 ou 6, lê os nomes das claims nos parâmetros do tenant, traduz `PZMAPP-*` para os códigos 9011–9294, consulta o JSON de apelidos, detecta grupo de departamento e monta os campos que `legacy/auth.php` consome. Nenhuma dessas regras existe no SAML-Lab. A tradução correspondente que existe nesta integração está em `SamlLabAttributeMapper`, no PZM, não no laboratório.

Enquanto isso permanecer no PZM, apagar `saml_auth/auth.php` não move a responsabilidade para o laboratório. Move para outra classe do PZM. O PZM deve continuar buscando usuário, gravando Oracle e montando a sessão. O que falta no laboratório é o resultado estruturado que hoje o formulário oculto produzia.

## 2. Arquitetura e fluxo atual

Há dois fluxos no laboratório. Só um fala com o PZM.

### Fluxo usado pelo PZM

Fato. `routes/web.php` linhas 18–23 registram `POST /saml/redeem` sem sessão e sem CSRF. Não há rota de início do PZM dentro do Laravel do laboratório. O início é `sp-bridge/public/pzm-login.php`.

1. O PZM, fora deste repositório, redireciona o navegador para `/sp-bridge/pzm-login.php?state=`.
2. `pzm-login.php` linhas 7–9 recusam state fora de `[A-Za-z0-9]{32,64}`.
3. Linhas 18–20 carregam o SimpleSAMLphp e chamam `requireAuth` na fonte `mock-sp`.
4. Na volta, linhas 21–26 gravam no Redis `state`, `client`, `attributes` de `getAttributes()` e `iat`. Não há renomeação.
5. Linhas 33–34 respondem `303` para `PZM_SAML_CALLBACK_URL?code=`.
6. O PZM chama `POST /saml/redeem`. `SamlRedeemController` linhas 47–48 respondem `{"attributes": ...}` e nada mais.

Inferência. O PZM só recebe o que o IdP colocou na assertion, com os nomes que o IdP usou.

### Fluxo antigo do próprio laboratório

Fato. `GET /saml/login` (`routes/web.php` linha 14) grava um state na sessão Laravel e redireciona para `/sp-bridge/login.php`. Esse script grava o mesmo tipo de registro sem `client` e volta para `GET /saml/callback`. `SamlController::callback` (`app/app/Http/Controllers/SamlController.php` linhas 20–57) exige a chave `email`, monta o nome com `firstName` e `lastName`, cria `User` e abre sessão do laboratório.

Esse fluxo está ativo para quem chama `/saml/login`. Não é o caminho do PZM. `SamlService::take` (`SamlService.php` linhas 80–91) recusa apagar um registro que tenha `client`, então o callback antigo não consome o código do PZM.

Não há repository de SAML. A persistência temporária é Redis, nas funções `bridge_store` e `SamlService::redeem`.

## 3. Inventário

| Arquivo | Papel neste diagnóstico |
|---|---|
| `/var/www/html/pzmweb/legacy/saml_auth/auth.php` | Especificação de referência. Linhas 1–260. Não é chamado pelo formulário atual do PZM. |
| `sp-bridge/public/pzm-login.php` | Início SAML do consumidor PZM. |
| `sp-bridge/public/bridge.php` | State, fonte, cliente, callback, Redis. |
| `sp-bridge/public/login.php` | Início do fluxo antigo do laboratório. |
| `sp-bridge/public/logout.php` | Encerra a sessão local do SimpleSAMLphp na fonte fixa `mock-sp`. |
| `app/routes/web.php` | Login antigo, callback antigo e redeem. |
| `app/app/Http/Controllers/SamlRedeemController.php` | Contrato HTTP do resgate. |
| `app/app/Services/SamlService.php` | Lua de consumo do código. |
| `app/app/Http/Controllers/SamlController.php` | Callback antigo, acoplado a `email`, `firstName` e `lastName`. |
| `app/config/saml.php` | TTL 60, segredo e cliente do redeem. Sem nomes de claims. |
| `simplesamlphp-config/authsources.php.example` | SP `mock-sp`, sem mapa de atributos. |
| `simplesamlphp-config/metadata/saml20-idp-remote.php` | SSO do MockSAML. |
| `docker-compose.yml` linhas 59–70 | Imagem `boxyhq/mock-saml:1.5.0`. |

Não encontrado no SAML-Lab, em arquivos PHP: `PZMAPP`, `USER_GRANTED_GROUPS`, `AD_RETURNED_GROUPS`, `auth_method`, `SAML_EMAIL_ADDRESS`, `SAML_GROUP`, `SAML_SIMPLESAML_PATH`, `isDepartmentGroupFormat`. A busca desses termos só encontra relatórios Markdown.

## 4. Comparação com `saml_auth/auth.php`

### 4.1. Método 5 e método 6

Fato no original, linhas 10 e 48. A primeira condição é sempre verdadeira porque `|| '6'` não compara o método. A segunda atribui `6` em vez de comparar. O bloco de grupos entra também quando o pedido era o método 5. O hidden do formulário, linha 212, lê `$_REQUEST['auth_method']`, que essa atribuição não altera.

Fato no laboratório. `pzm-login.php` não lê `auth_method`. `bridge_store` não grava método. O JSON de sucesso do redeem, linhas 47–48 do controller, não tem método. O state é uma string opaca guardada e devolvida. O laboratório não sabe se o PZM escolheu 5 ou 6.

Inferência. Sem um canal em que o PZM informe o método ao laboratório, e sem o navegador poder forjar grupos, o laboratório não tem como aplicar a regra só no método 6.

### 4.2. Autenticação e atributos

| Responsabilidade do original | Onde está | No laboratório |
|---|---|---|
| Carregar SimpleSAMLphp | `auth.php` linha 11, caminho Windows fixo | `pzm-login.php` linha 18, `/var/www/simplesamlphp/src/_autoload.php` |
| Escolher a fonte | linha 13, `pzmenv('SAML_TENANT')` | `bridge_authsource()`, `bridge.php` linhas 23–33: vazio ou `mock-sp`. Outro valor responde 500 |
| `isAuthenticated` e log antes do redirect | linhas 18–24 | Não existe |
| `requireAuth` | linha 26, sem `ReturnTo` | linha 20, com `ReturnTo` montado no servidor |
| `Session::cleanup` | linhas 28–29 | Não existe. Nenhuma chamada a `cleanup` no bridge |
| `getAttributes` | linha 31 | linha 25, gravado sem transformação |

Fato. O processamento posterior aos atributos não existe no fluxo do PZM. O que existe é independente do MockSAML no sentido estreito de usar `getAttributes()`. A fonte configurada e o metadata apontam para o MockSAML. O fluxo antigo do laboratório não é independente: `SamlController.php` linhas 35–43 leem as chaves `email`, `firstName` e `lastName`.

Não confirmado. Se a sessão SimpleSAMLphp permanece depois do `getAttributes()` a ponto de o próximo login pular o IdP. O original limpava a sessão. O laboratório não limpa. O README do laboratório descreve a ausência de `SingleLogoutService` no metadata. Isso não foi reexecutado nesta auditoria.

### 4.3. Nomes dos atributos

Fato no original, linhas 33–37:

- e-mail: índice 0 da chave `SAML_EMAIL_ADDRESS`, ou o texto `Email não retornado`;
- nome: índice 0 de `SAML_GIVEN_NAME`, ou `Nome não retornado`;
- sobrenome: índice 0 de `SAML_SUR_NAME`, com um espaço na frente, ou string vazia; é concatenado ao nome;
- grupos: o array inteiro de `SAML_GROUP`, ou um array de um elemento com o texto `Grupo de acesso não retornado`;
- `SAML_SAM_ACCOUNT_NAME`: só entra no log, linha 43, e o valor escrito é de novo o e-mail. Não identifica o login.

Fato no laboratório. `app/config/saml.php` não tem essas chaves. Não há configuração por tenant ou por cliente para nomes de claims. O fluxo do PZM não escolhe índice 0, não distingue obrigatório de opcional e não substitui ausência por texto. Guarda o mapa inteiro. Vários valores de uma mesma chave permanecem como o SimpleSAMLphp os entregou, em geral uma lista. O redeem os devolve assim.

O fluxo antigo trata `email` como obrigatório (`SamlController.php` linhas 35–38, HTTP 422) e usa só o primeiro valor (`first`, linhas 86–90). `firstName` e `lastName` são opcionais nesse callback: se faltarem, o nome vira o e-mail (linhas 40–48).

Inferência. Os textos `Email não retornado` e `Nome não retornado` não devem ser copiados. No original eles seguiriam para `txtLogin`. Não são atributos ausentes de verdade.

Não confirmado. Os nomes reais configurados no tenant do PZM. Não foram lidos do banco e não estão neste repositório.

### 4.4. Tabela de grupos

Fato no original, linhas 50–153 e 157–176. A tabela contém 9011–9015 e, para 902, 903, 904, 905, 906, 907, 908, 909, 910, 911, 912, 913, 914, 916, 918, 922, 926, 927 e 929, os sufixos 1 a 4. Não há 915x, 917x, 919x, 920x, 921x, 923x–925x nem 928x. A regex é `/PZMAPP-[\d]{4}/`, sensível a maiúsculas. `strtoupper` só é aplicado no `in_array`, que não é estrito. `array_search` do padrão também não é estrito. Grupo fora da tabela é ignorado. `array_unique` e `asort` acontecem nas linhas 196–198. O formato final é os códigos unidos por `*`.

Fato no laboratório. Nenhum código dessa tabela aparece em PHP. Não há regex `PZMAPP`. Não há ordenação nem remoção de duplicata. O redeem não produz `USER_GRANTED_GROUPS`.

A mesma tabela foi reimplementada no PZM, em `SamlLabAttributeMapper::accessGroups`. Isso não conta como implementação do SAML-Lab.

### 4.5. JSON de apelidos

Fato no original, linhas 160–189. Se `SAML_SIMPLESAML_PATH` for verdadeiro, o arquivo é lido com `file_get_contents` e `json_decode`. Só entra no `else` do padrão `PZMAPP-` mais quatro dígitos. A comparação com os apelidos é estrita. A chave do JSON é procurada na tabela com `array_search` estrito. Sem correspondência, o grupo não entra.

Não há tratamento explícito para arquivo ausente ou JSON inválido. `file_get_contents` em caminho inválido emite aviso e `json_decode` de não-string tende a `null`, e o `if ($groups_json)` seguinte não percorre. Não confirmado o aviso exato nesta versão de PHP, porque não foi executado.

Fato no laboratório. Não há parâmetro, caminho, leitura de JSON nem teste desse mecanismo.

### 4.6. Grupo de departamento

Fato no original, linhas 243–259. O padrão é `^PZMAPP-\d{4}-\d+-[1-4]$`. Em array, o primeiro casamento faz a função devolver `true`. Não exige que todos casem, embora o comentário das linhas 241–242 diga o contrário. String única usa a mesma regex. O formulário, linha 218, imprime `1` quando verdadeiro e string vazia quando falso.

Grupo comum é o que casa `PZMAPP-` mais quatro dígitos e vira código interno. Grupo de departamento é outro teste, no valor inteiro. `PZMAPP-9081-12-2` casa os dois: o primeiro padrão pega `PZMAPP-9081` e o segundo casa a string inteira.

Fato no laboratório. A função não existe. O redeem não envia `atualiza_departamentos_no_login`. A persistência em `CRN_DEP_USU` não está no laboratório e não deve passar a estar.

### 4.7. Campos que o original entrega

| Campo | Original, linhas 208–218 | SAML-Lab no fluxo do PZM | Natureza |
|---|---|---|---|
| `CB_AMB` | repassado de `$_REQUEST` | não | contexto da tela PZM |
| `IDIOMA` | repassado de `$_REQUEST` | não | contexto da tela PZM |
| `Evento` | fixo `1` | não | gatilho de `legacy/auth.php` |
| `auth_method` | `$_REQUEST` | não | escolha do PZM |
| `AD_RETURNED_GROUPS` | grupos crus unidos por vírgula | não; os valores crus estão dentro de `attributes`, se o IdP os enviou | resultado SAML |
| `USER_GRANTED_GROUPS` | códigos unidos por `*` | não | resultado da interpretação |
| `txtLogin` | e-mail interpretado | não | resultado da interpretação |
| `givenname` | nome mais sobrenome | não | resultado da interpretação |
| `emailaddress` | o mesmo e-mail | não | resultado da interpretação |
| `atualiza_departamentos_no_login` | `1` ou vazio | não | resultado da interpretação |

Fato. O transporte do PZM não é o formulário oculto. É o redeem. Esse transporte ainda não carrega o resultado interpretado. Carrega o mapa cru.

`CB_AMB`, `IDIOMA` e `Evento` não precisam ser produzidos pelo laboratório. O PZM já os tem na própria requisição ou pode fixar `Evento` ao incluir `auth.php`.

### 4.8. Redeem

Fato, já no laboratório e suficiente para o mapa cru:

- código de 64 hex, `random_bytes(32)` em `pzm-login.php` linha 21;
- chave `SAML_BRIDGE_REDIS_PREFIX` + `saml_bridge:` + código, TTL 60 em `bridge.php` linhas 5 e 119–124;
- o registro do PZM inclui `state`, `client`, `attributes` e `iat`;
- Lua em `SamlService.php` linhas 158–191 só apaga quando state, client e prazo conferem;
- Bearer com `hash_equals` em `SamlRedeemController.php` linhas 59–72; segredo vazio não autentica;
- segundo uso encontra a chave ausente e responde `not_found`;
- state ou client divergentes respondem 409 e deixam a chave.

Fato. O corpo de sucesso não tem campos para grupos concedidos, flag de departamento, e-mail já escolhido nem método. Para o arquivo original deixar de existir, o resultado precisa passar a incluir o que a seção 4.7 marca como resultado da interpretação. O mecanismo de código, state, client e TTL pode permanecer.

## 5. Matriz de aderência

| Responsabilidade de `saml_auth/auth.php` | Status no SAML-Lab |
|---|---|
| Iniciar SAML e obter atributos | Implementado em `pzm-login.php` linhas 18–25 |
| Entregar o resultado sem formulário oculto | Implementado para o mapa cru, redeem linhas 47–48 |
| Código de uso único, state, client, TTL e replay | Implementado |
| Limpar a sessão SimpleSAMLphp | Não implementado |
| Distinguir método 5 e método 6 sem os bugs das linhas 10 e 48 | Não implementado |
| Nomes de claims configuráveis por tenant | Não implementado |
| E-mail, nome e sobrenome a partir dessas chaves | Não implementado |
| Vários valores: primeiro para e-mail e nome, todos para grupo | Não implementado no fluxo do PZM. Parcial no callback antigo, só para `email`, `firstName` e `lastName` |
| Atributo ausente | Parcial: o fluxo do PZM guarda ausência como mapa sem a chave; não decide obrigatório. O original inventa texto |
| `SAML_SAM_ACCOUNT_NAME` não usado como login | Não aplicável: o laboratório também não o usa, porque não lê claim nenhuma |
| Tabela 9011–9015 e demais códigos listados na seção 4.4 | Não implementado. Nenhum código |
| Padrão `PZMAPP-` mais quatro dígitos, ignição de desconhecido, unicidade e ordenação | Não implementado |
| JSON de `SAML_SIMPLESAML_PATH` | Não implementado |
| `isDepartmentGroupFormat` | Não implementado |
| `USER_GRANTED_GROUPS`, `AD_RETURNED_GROUPS`, `txtLogin`, `givenname`, `emailaddress`, flag de departamento | Não implementado |
| `CB_AMB`, `IDIOMA`, `Evento` | Não aplicável ao laboratório |
| Busca Oracle, criação de usuário, sessão HTTP | Não aplicável. Permanecem no PZM. O fluxo antigo do laboratório cria `User` local e não deve ser confundido com isso |

## 6. Diferenças funcionais

- O original interpreta e o laboratório repassa. O PZM voltou a interpretar em `SamlLabAttributeMapper`. São duas cópias conceituais da mesma regra, e nenhuma das duas está no lugar decidido para ficar, que é o laboratório.
- O original preenche e-mail ou nome ausente com uma frase. O laboratório, no fluxo do PZM, não preenche.
- O original calcula grupos também no método 5, por causa da atribuição. O comportamento a preservar é o da especificação corrigida: grupos concedidos só no método 6. O laboratório hoje não calcula em método nenhum.
- O original junta os grupos crus com vírgula. Um valor que já contenha vírgula não sobrevive a ida e volta. O redeem, se passar a lista como array, evita esse corte. Inferência sobre o formato, não um bug observado em execução.
- O comentário de `isDepartmentGroupFormat` não descreve o `return true` do primeiro casamento. A regra a levar é a do código, não a do comentário.
- `array_search` do padrão `PZMAPP` no original não é estrito. A chave numérica pode ser confundida com outro valor em casos limites de tipo. Não confirmado com um grupo real. A implementação nova deve usar comparação estrita.

## 7. Segurança

Fatos do fluxo atual, que já protegem o mapa cru:

- o navegador não envia atributos ao redeem; envia `code`;
- o callback do PZM é fixo no servidor (`bridge.php` linhas 46–61);
- `callback` e `authsource` na query não mudam fonte nem destino;
- Bearer ausente ou diferente não lê o Redis a ponto de apagar o código;
- state divergente não apaga o código.

Fatos do original que o laboratório não deve repetir:

- o resultado viaja em campos hidden que o navegador pode alterar antes do `auth.php`, se aquele formulário for o canal;
- e-mail ausente vira o texto `Email não retornado` e seguiria como login.

Lacuna. Quando a interpretação for para o laboratório, o método 5 ou 6 não pode chegar como campo livre junto com grupos escolhidos pelo navegador. O método precisa entrar por um canal que o PZM assine ou que fique associado ao `state` no servidor. Isso ainda não existe. Inferência de desenho, a partir da ausência do método no `pzm-login.php`.

`logout.php` linhas 9–12 fixam a fonte `mock-sp` e devolvem a mensagem da exceção ao navegador. O `pzm-login.php` linhas 28–30 já escondem a mensagem.

## 8. Dependência do MockSAML

Fato. O IdP configurado é o MockSAML: entityID `https://saml.example.com/entityid`, SSO `http://localhost:4000/api/saml/sso`, imagem `boxyhq/mock-saml:1.5.0`. A assertion que esse IdP monta usa `id`, `email`, `firstName` e `lastName`, com nome e sobrenome iguais ao trecho local do e-mail. Não emite grupos.

Fato. Não há, no laboratório, função de mapeamento que mencione esses nomes no fluxo do PZM. Trocar o metadata do IdP não exige mudar uma regra de grupo, porque a regra não está lá. O que quebra na troca é só o fluxo antigo, `SamlController.php` linhas 35–43.

Inferência. A regra nova deve ficar depois de `getAttributes()` e antes do `bridge_store`, ou na montagem da resposta do redeem a partir do que foi armazenado. Não deve ficar dentro do MockSAML. ADFS ou Azure passam a ser outro metadata e outra fonte, com os nomes das claims configuráveis. A tabela `PZMAPP` e o regex de departamento não mudam com o fornecedor.

## 9. Lacunas de testes

Nenhum teste foi executado nesta auditoria.

| Comportamento | Classificação | Onde |
|---|---|---|
| Início do fluxo PZM até o SSO do MockSAML | Coberto | `PzmBridgeTest.php` linhas 150–162 |
| State inválido antes do SimpleSAMLphp | Coberto | linhas 64–72 |
| Query `callback` e `authsource` ignoradas | Coberto | linhas 75–86 e 150–162 |
| Redeem com state, client, TTL, um consumo e sem criar `User` | Coberto | linhas 89–131 |
| Replay, prazo, state errado, client errado, Bearer, concorrência | Coberto | `SamlRedeemTest.php` linhas 51–156 |
| Callback antigo exige `email` e cria `User` | Coberto para o fluxo antigo | `SamlTest.php` linhas 42–67 |
| Método 5 e método 6 | Sem teste | não há método no laboratório |
| Extração por nome de claim configurável | Sem teste | |
| Tabela completa de grupos | Sem teste | |
| JSON de apelidos | Sem teste | |
| Grupo de departamento | Sem teste | |
| Atributo ausente no fluxo do PZM | Sem teste | |
| Grupo desconhecido, duplicado ou múltiplo | Sem teste | |
| `SAML_SAM_ACCOUNT_NAME` | Não aplicável | não é identificador |
| Oracle de usuário, grupo e departamento do PZM | Não aplicável ao laboratório | |

Os testes do redeem usam `email`, `firstName` e `lastName` montados direto no Redis (`PzmBridgeTest.php` linhas 94–98). Não atravessam uma assertion com `PZMAPP-9011`.

## 10. O que implementar, em ordem

1. Receber o método 5 ou 6 por um canal que o navegador não altere, associado ao `state`, e preservá-lo até o redeem. Rejeitar qualquer outro método. Não repetir a condição da linha 10 nem a atribuição da linha 48 de `auth.php`.
2. Configurar, por cliente, as chaves `SAML_EMAIL_ADDRESS`, `SAML_GIVEN_NAME`, `SAML_SUR_NAME` e `SAML_GROUP`. Não usar `SAML_SAM_ACCOUNT_NAME` como login.
3. Extrair o primeiro valor de e-mail e de nome. Tratar ausência como ausência, sem frase substituta. Concatenar o sobrenome só quando o primeiro valor existir. Grupos: todos os valores, ou lista vazia.
4. No método 6, aplicar a tabela completa da seção 4.4, a regex `PZMAPP-` mais quatro dígitos, ignorar desconhecido, unificar, ordenar e produzir os códigos. Comparação estrita.
5. No método 6, se houver caminho de JSON configurado e o valor não casar o padrão, aplicar a busca de apelido do original. Arquivo ausente ou JSON inválido não concede grupo. No método 5, não calcular códigos.
6. Aplicar `isDepartmentGroupFormat` como o código faz, não como o comentário descreve, e devolver booleano. Não gravar departamento.
7. Incluir esse resultado no JSON do redeem, junto do mapa cru se ainda for útil para diagnóstico. Manter código, state, client, TTL e o apagar atômico.
8. Só então o PZM deixa de interpretar claims e o arquivo `saml_auth/auth.php` pode ser removido de lá. O `SamlLabAttributeMapper` do PZM, que hoje faz essa interpretação, também deixa de ser a fonte da regra.
9. Testes no laboratório para cada código da tabela, para um código fora dela, para duplicata, para o JSON, para o padrão de departamento, para método 5 sem códigos concedidos e para claim ausente. Sem escrever no Oracle do PZM.

## 11. Contrato recomendado

O PZM continua dono de `CB_AMB`, `IDIOMA`, `Evento`, da busca, da criação, dos UPDATEs, da sessão e de `_CheckAcessUser`.

O laboratório, depois do redeem autorizado, devolve um resultado neste formato. Os nomes são proposta. Os significados são os do arquivo original, sem os bugs.

- `auth_method`: `5` ou `6`, o mesmo que o PZM associou ao state.
- `email`: primeiro valor da claim configurada, ou null.
- `given_name`: nome, com sobrenome acrescentado só quando houver, ou null.
- `groups`: lista completa dos valores da claim de grupo, na ordem recebida. É o que hoje vai em `AD_RETURNED_GROUPS`, sem juntar por vírgula.
- `granted_group_ids`: lista de inteiros já únicos e ordenados. Vazia no método 5. É o que hoje vai em `USER_GRANTED_GROUPS`.
- `update_departments`: booleano da regex de departamento.

O PZM, se `email` ou `given_name` vierem null, não chama a criação de usuário e não trata essa ausência como um login textual. Se o método for 6 e a lista concedida vier preenchida, aí sim `updateUserGroups` e, quando o booleano for verdadeiro, `updateUserDepartments`. Essas duas funções continuam no PZM.

O mapa cru pode continuar no JSON para auditoria. A decisão de grupo não deve ser relida desse mapa no PZM, senão a regra fica nos dois lados.

## 12. Confirmação

Nenhuma regra de negócio de autenticação do PZM foi recomendada para o laboratório. Permanecem no PZM a busca do usuário no Oracle, a criação quando o método 6 não encontra o usuário, a validação de status e horário, a atualização do último acesso, a gravação de grupos e departamentos, a montagem da sessão HTTP e a autorização das telas.

O que se recomenda mover é somente o que `legacy/saml_auth/auth.php` já faz antes de postar para `legacy/auth.php`: protocolo SAML, leitura das claims, tabela de grupos, JSON de apelidos, detecção de departamento e a montagem do resultado. A escrita desse resultado no Oracle não faz parte dessa lista.
