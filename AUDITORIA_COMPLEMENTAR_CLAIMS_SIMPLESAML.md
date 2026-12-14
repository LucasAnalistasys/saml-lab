# Auditoria complementar — claims do PZM e interpretação no SimpleSAMLphp

Leitura apenas. Nenhum arquivo de aplicação, `.env`, Compose, imagem, container, Redis ou Oracle foi alterado. Nenhuma autenticação foi feita e nenhuma assertion foi enviada ao ACS.

Cada conclusão abaixo está marcada como **fato**, **inferência** ou **não confirmado**.

## 1. Versões e arquivos

**Fato.** SimpleSAMLphp no container `saml-lab-php`: `simplesamlphp/simplesamlphp` `v2.4.13`, PHP 8.4.28. A classe carregada por `\SAML2\Assertion` é `vendor/simplesamlphp/saml2-legacy/src/SAML2/Assertion.php`. O pacote `simplesamlphp/saml2` instalado é `v5.0.16`; o ACS não usa o `getAttributes` dessa árvore. `AttributeValue.php` dessa versão 5 existe, mas não é o parser do fluxo do laboratório.

**Fato.** MockSAML em execução: imagem `boxyhq/mock-saml:1.5.0`. O serviço no `docker-compose.yml` (linhas 58–70) não monta volume e não declara caminho de catálogo.

Arquivos lidos:

| Arquivo | Uso nesta auditoria |
|---|---|
| `/var/www/html/pzmweb/legacy/Utils/pzmenv.php` | Origem de `pzmenv`. |
| `/var/www/html/pzmweb/modules/Shared/src/Infrastructure/Tenancy/Persistence/Oracle/Repository/OracleTenantParameterRepository.php` | Tabela `environment_config`. |
| `/var/www/html/pzmweb/app/Application/SamlLab/SamlLabAttributeMapper.php` | Nomes de claim e métodos 5 e 6. |
| `/var/www/html/pzmweb/app/Http/Controllers/SamlLabStartController.php` | Tenant `grupopzm` e método. |
| `/var/www/html/pzmweb/legacy/database/versions/archive/VDB.00008/migration/migration.sql` | Insert inicial dos parâmetros, valor vazio. |
| `/var/www/html/pzmweb/legacy/database/versions/archive/VDB.00027/migration/migration.sql` | `SAML_SUR_NAME` inserido como `null`. |
| `/var/www/html/pzmweb/legacy/saml_auth/auth.php` | Leitura original dos mesmos parâmetros. |
| `/var/www/html/pzmweb/tests/SamlLab/SamlLabFlowTest.php` | Nomes usados só no teste. |
| `/var/www/simplesamlphp/modules/saml/src/Controller/ServiceProvider.php` | Junta os atributos da assertion. |
| `/var/www/simplesamlphp/modules/saml/src/Message.php` | Devolve `\SAML2\Assertion`. |
| `/var/www/simplesamlphp/src/SimpleSAML/Auth/Simple.php` | `getAttributes`. |
| `/var/www/simplesamlphp/vendor/simplesamlphp/saml2-legacy/src/SAML2/Assertion.php` | Converte XML em array. |
| `simplesamlphp-config/config.php` | Filtro `authproc.sp` ativo. |
| `simplesamlphp-config/authsources.php` | SP `mock-sp`, sem filtro próprio. |
| `README.md` do SAML-Lab, linha 175 | Bind de arquivo único no Docker Desktop. |

## 2. Claims configuradas no PZM

**Fato.** Os nomes não estão no código nem em variável de ambiente. `pzmenv` lê `tenant()->getParameter($nome)->getValue()`. O repositório carrega todas as linhas de `environment_config` do schema do tenant. `.env` e `.env.example` do PZM não têm `SAML_EMAIL_ADDRESS`, `SAML_GIVEN_NAME`, `SAML_SUR_NAME`, `SAML_GROUP`, `SAML_SAM_ACCOUNT_NAME` nem `SAML_SIMPLESAML_PATH`. O `.env.local` tem só as chaves de integração com o laboratório (`SAML_LAB_LOGIN_URL`, `SAML_LAB_REDEEM_URL`, `SAML_REDEEM_CLIENT` e o segredo de redeem). O segredo não é reproduzido aqui.

**Fato.** A migration `VDB.00008` cria esses parâmetros com string vazia. `VDB.00027` insere `SAML_SUR_NAME` com `null`. Nenhuma migration posterior encontrada grava um nome de claim. Não há URI da Microsoft no código do PZM.

**Não confirmado.** O valor efetivo hoje no tenant `grupopzm`. Ele só existe em `environment_config`, no Oracle. Esta auditoria não consultou o banco. Sem essa leitura, não dá para afirmar se o tenant espera `email` / `firstName` / `lastName` / `groups` ou URIs.

**Fato.** O teste `SamlLabFlowTest.php` (linhas 284–287) usa `email`, `firstName`, `lastName` e `groups`. Isso é dado do teste, não configuração do tenant.

**Fato.** Método 5 e método 6 usam os mesmos parâmetros. `SamlLabStartController` aceita só o tenant `grupopzm` e só os métodos `5` e `6`. O método fica na sessão do PZM, não na assertion. No mapper:

- e-mail e nome são obrigatórios; parâmetro vazio ou atributo ausente ou string vazia faz `postFields` devolver `null`;
- sobrenome só entra se `SAML_SUR_NAME` não for vazio e o primeiro valor não for vazio; é concatenado ao nome com um espaço;
- grupos só são lidos se `SAML_GROUP` não for vazio;
- `USER_GRANTED_GROUPS` é calculado só quando o método é `6`; no método `5` o campo vai vazio, mesmo que a assertion traga grupos;
- `SAML_SAM_ACCOUNT_NAME` não é lido pelo mapper. Em `legacy/saml_auth/auth.php` o parâmetro aparece no log, e o valor registrado ali é de novo o e-mail.

**Inferência.** O catálogo do MockSAML não deve ter um campo de método. O mesmo perfil com grupos serve aos dois métodos: o PZM é quem decide se interpreta. Os nomes das chaves do JSON têm de ser os valores de `environment_config`, lidos antes da implementação. Usar os nomes do teste sem essa leitura pode produzir uma assertion que o mapper descarta.

## 3. SimpleSAMLphp — o que o código faz

**Fato.** `Auth\Simple::getAttributes` (`Simple.php` linhas 260–263) devolve o array `Attributes` da sessão, ou `[]` se a chave não existir. Quem monta esse array é o ACS.

**Fato.** `ServiceProvider.php` linha 461 faz `$attributes = array_merge($attributes, $assertion->getAttributes())`. `Message.php` trata a assertion como `\SAML2\Assertion`. O parser está em `saml2-legacy`, `parseAttributes` e `parseAttributeValue` (`Assertion.php` linhas 525–612).

Comportamento desse parser, por leitura:

| XML | Array em `getAttributes()` |
|---|---|
| Atributo inexistente | A chave não é criada. |
| `<saml:Attribute Name="groups">` sem nenhum `AttributeValue` | A chave existe e o valor é `[]`. A lista é criada na linha 548, antes de ler os valores. |
| `AttributeValue` sem texto, inclusive tag vazia | Um item `""`. `textContent` passa por `trim`. |
| Vários `AttributeValue` | Vários itens, na ordem do XML. |
| Dois `Attribute` com o mesmo `Name` | Os valores são acrescentados na mesma lista. |
| Texto só com espaços | `trim` reduz a `""`. |
| `xsi:type="xs:integer"` | Inteiro. O MockSAML emite `xs:string`. |
| `xsi:nil` | Não há ramo para nil. Texto vazio vira `""`. Este parser não grava `null`. |

A chave do array é o atributo XML `Name`, com distinção de maiúsculas. `FriendlyName` não vira chave. `Name` vazio lança exceção.

**Fato.** O `authproc.sp` ativo no `config.php` do laboratório (linha 1080) é só `core:LanguageAdaptor`. `AttributeMap`, `AttributeLimit` no SP e `AttributeAdd` estão comentados. O SP `mock-sp` não declara filtro próprio. O `LanguageAdaptor` não remove atributos. Se já existe cookie de idioma e não existe `preferredLanguage`, ele acrescenta `preferredLanguage` com o idioma do cookie. Se o atributo veio na assertion e o cookie não existe, ele grava o cookie e mantém o atributo.

**Fato.** O bridge grava só o retorno de `getAttributes()`. O `NameID` não entra nesse mapa. Um perfil sem a claim de e-mail continua podendo ter `NameID`, e o PZM não vê esse `NameID`.

**Fato.** No mapper, ausência e string vazia produzem o mesmo resultado para e-mail e nome: `postFields` devolve `null`. Para grupos, chave ausente e array vazio também caem em lista vazia. A diferença entre “não veio” e “veio vazio” existe no array do SimpleSAMLphp e desaparece no mapper.

## 4. O que não foi confirmado no SimpleSAMLphp

**Não confirmado por execução.** Nenhum XML foi submetido ao ACS. A tabela da seção 3 é o caminho do código, não uma sessão real.

**Não confirmado.** O efeito do `LanguageAdaptor` numa sessão que já tenha cookie. O código mostra o acréscimo de `preferredLanguage`; não houve request.

**Não confirmado.** Como um `Attribute` sem `AttributeValue` aparece depois do `array_merge` quando outra assertion também traz a mesma chave. O laboratório recebe uma assertion do MockSAML. O caso de duas assertions não foi acompanhado.

**Fato complementar, fora do ACS.** A classe nova `SimpleSAML\SAML2\XML\saml\AttributeValue::fromXML` converte `xsi:nil="true"` em `null`. Esse método não está no caminho `\SAML2\Assertion` usado pelo ACS 2.4.13.

## 5. Estrutura recomendada do JSON

**Inferência.** O arquivo é dado de teste do IdP. Não leva método, regra de concessão, usuário Oracle nem sessão.

```json
{
  "ada@lab.local": {
    "nameId": "ada@lab.local",
    "attributes": {
      "email": "ada@lab.local",
      "firstName": "Ada",
      "lastName": "Lovelace",
      "groups": ["PZMAPP-9011", "PZMAPP-9061"]
    }
  }
}
```

Os nomes `email`, `firstName`, `lastName` e `groups` são exemplo. Os nomes reais saem de `environment_config` e ainda não foram lidos.

Regras do registro:

- A chave do objeto é o e-mail completo, montado no servidor como `username + "@" + domain`.
- `nameId` é string não vazia. Vai para `claims.email` e vira o texto do `NameID`. Não é copiado para os atributos.
- `attributes` é um objeto. Cada valor é string, inclusive `""`, ou lista de strings. Lista vazia significa atributo presente sem valores. Chave ausente significa atributo omitido.
- Não aceitar `null`, número, booleano ou objeto aninhado. O MockSAML não emite `xsi:nil`, e o parser do laboratório não devolve `null`.
- Não aceitar chave desconhecida ao lado de `nameId` e `attributes`.
- O conjunto de `attributes` é usado inteiro como `claims.raw`. Não se parte do usuário padrão para completar buraco. Se o perfil não tem `email`, a claim não sai; o `NameID` continua saindo de `nameId`.

## 6. Chave de seleção

**Fato.** O formulário envia `username` e `domain`. O handler atual aceita qualquer domínio porque `ALLOWED_EMAIL_DOMAINS` é `*`. Um POST manual pode ainda mandar `email` e substituir a identidade derivada. O formulário não envia grupos.

**Inferência.** `username` sozinho não distingue `ada@lab.local` de `ada@outro.exemplo`. A chave tem de ser o e-mail completo calculado no servidor, depois da checagem de domínio. O navegador não envia o nome do perfil nem os grupos. Não criar campo de perfil no formulário.

Colisão: um objeto JSON não tem duas chaves iguais. Dois registros com o mesmo e-mail não coexistem. Perfis de domínios diferentes não se misturam.

Perfil sem claim de e-mail: `nameId` continua obrigatório. Sem `nameId` não vazio, o registro é inválido e nenhuma assertion é emitida. O `NameID` vazio foi observado na biblioteca como tag sem texto; o SP pode recusar essa assertion. Isso não foi enviado ao ACS.

## 7. Fallback e erro

Montar o objeto `claims` por completo e só então chamar `createSAMLResponse`. Qualquer falha acontece antes dessa chamada.

| Situação | Resposta |
|---|---|
| Arquivo ausente | Sem catálogo. Vale o comportamento atual: `id`, `email`, `firstName` e `lastName` derivados do e-mail. |
| Arquivo ilegível, vazio ou JSON inválido | HTTP 500. Nenhuma assertion. Não dá para saber quais identidades estavam cadastradas, então o fallback padrão esconderia a quebra. |
| E-mail encontrado, registro malformado | HTTP 500. Nenhuma assertion. Não completar com nome derivado. |
| E-mail ausente do objeto, arquivo válido | Comportamento atual. |
| POST com `groups`, `firstName` ou outro atributo | Ignorado, com ou sem perfil. |
| POST com `email` quando o e-mail calculado tem perfil | Ignorado. Os valores saem só do arquivo. |
| POST com `email` quando não há perfil | Manter o comportamento atual só se a decisão for explícita na implementação. O mais fechado é ignorar `req.body.email` sempre e usar somente `username` e `domain`. |

**Inferência.** Ignorar `req.body.email` em todos os casos é o que impede o POST de escolher a identidade assinada por fora do par usuário/domínio. Hoje esse campo ainda altera os quatro atributos.

## 8. Docker

**Fato.** A imagem 1.5.0 não lê catálogo. Declarar `SAML_PROFILES_PATH` no Compose atual não muda a assertion. O volume também não, até existir o fork que leia o caminho.

**Inferência.** Quando o fork existir:

- Montar um diretório, não um arquivo: `./mocksaml:/etc/mocksaml:ro`. O README do laboratório (linha 175) registra que bind de arquivo único no Docker Desktop fica com inode velho e quebra no restart. Os binds deste projeto são diretórios.
- Caminho dentro do container: `/etc/mocksaml/profiles.json`.
- Variável: `SAML_PROFILES_PATH=/etc/mocksaml/profiles.json`.
- Esse caminho fica fora de `/app/public` e fora de `/app/.next`. O Next da imagem serve o que está em `public` e nas rotas compiladas. Um JSON em `/etc/mocksaml` não tem rota. Colocar o arquivo em `public/` o tornaria URL.
- Ler e validar o arquivo dentro do `POST /api/saml/auth`, a cada request. Não ler no carregamento do módulo. Assim, editar o JSON não pede restart nem rebuild. O processo em execução da imagem oficial não faz essa leitura.
- O arquivo no host não entra na imagem. Rebuild do fork não apaga o catálogo.

**Não confirmado.** A visibilidade imediata de uma escrita no bind mount do Docker Desktop para o `fs.readFileSync` do Next, sem restart. A recomendação é essa leitura por request; o atraso de consistência do bind no Windows não foi medido.

## 9. Riscos e pendências

1. Ler no Oracle, só as colunas `name` e `value` de `SAML_EMAIL_ADDRESS`, `SAML_GIVEN_NAME`, `SAML_SUR_NAME`, `SAML_GROUP`, `SAML_SAM_ACCOUNT_NAME` e `SAML_SIMPLESAML_PATH` do tenant `grupopzm`, e usar esses valores como nomes no JSON. Sem isso, o catálogo pode assinar claims que o mapper não procura.
2. O filtro `LanguageAdaptor` pode acrescentar `preferredLanguage` quando houver cookie. Um teste de igualdade exata do mapa de atributos precisa considerar essa chave.
3. `trim` no parser faz espaço e string vazia chegarem iguais ao PHP. O catálogo não consegue representar “só espaços” de forma distinta.
4. O mapper trata claim ausente e string vazia como falha de e-mail e de nome. Para observar a diferença, o teste tem de olhar `getAttributes()` antes do mapper.
5. A imagem oficial ignora o volume até o fork passar a ler `SAML_PROFILES_PATH`.
6. Nenhuma regra de busca de usuário, criação, gravação de grupo, departamento ou sessão do PZM entra no JSON. O catálogo só descreve o que o IdP assina.
