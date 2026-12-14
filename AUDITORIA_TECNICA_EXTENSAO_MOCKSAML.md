# Auditoria técnica — extensão do MockSAML 1.5.0 para perfis de teste

Auditoria somente de leitura. Nenhum arquivo de aplicação, `.env`, imagem, container, Redis ou Oracle foi alterado. Nenhuma autenticação contra o SP, o PZM ou o ACS foi feita.

Há três tipos de evidência neste texto:

- **Fato:** lido no repositório, na imagem em execução ou no fonte da tag `v1.5.0`.
- **Inferência:** conclusão a partir desses fatos, sem execução do fluxo HTTP.
- **Não confirmado:** ponto que exigiria outra leitura ou um teste que não foi feito.

## 1. Fluxo atual

**Fato.** O serviço `mocksaml` do laboratório usa a imagem `boxyhq/mock-saml:1.5.0` (`docker-compose.yml` linhas 58–70). O pacote dentro do container é `mock-saml` 1.5.0 com `@boxyhq/saml20` 2.0.0. Não há catálogo de usuários nem variável de atributos. As variáveis lidas pelo processo são `APP_URL`, `ENTITY_ID`, `ALLOWED_EMAIL_DOMAINS`, `PUBLIC_KEY` e `PRIVATE_KEY`.

**Fato.** O fonte da tag `v1.5.0` em `https://github.com/boxyhq/mock-saml` (repositório também publicado como `ory/mocksaml`) corresponde ao JavaScript compilado da imagem. Os sourcemaps das páginas `/app/.next/server/pages/api/saml/auth.js.map`, `sso.js.map` e `saml/login.js.map` existem e estão vazios (`sources: []`). Os chunks citam um `sourceMappingURL`, mas esses `.map` não estão na imagem. A correspondência foi feita pelo fonte da tag, não por sourcemap.

Sequência do login iniciado pelo SP:

1. `GET` ou `POST /api/saml/sso` recebe `SAMLRequest` e `RelayState`. Fonte: `pages/api/saml/sso.ts`, função `processSAMLRequest`.
2. `saml.parseSAMLRequest` devolve `id`, `audience`, `acsUrl` e `providerName`. Em `/app/node_modules/@boxyhq/saml20/dist/request.js` linha 130, `acsUrl` é `AssertionConsumerServiceURL`.
3. O handler responde 302 para `/saml/login` com esses valores na query. Não escolhe usuário nem atributo.
4. `pages/saml/login.tsx` renderiza o formulário. Com `acsUrl` na query, ACS e audience ficam em campos `hidden`. Sem isso, o formulário mostra os dois campos editáveis, com padrão da BoxyHQ. Esse segundo caso é login iniciado pelo IdP.
5. O formulário faz `POST` para `/api/saml/auth` (ou `/api/namespace/{nome}/saml/auth`). Os campos enviados são `username`, `domain` e os ocultos `id`, `providerName`, `relayState`, `acsUrl` e `audience`. O campo de senha não tem `name`.
6. `pages/api/saml/auth.ts`, função `handler`, monta o e-mail, o objeto de claims e chama `createSAMLResponse`.
7. A biblioteca grava o XML, assina a `Assertion` e assina o `Response`.
8. O handler devolve HTML com `SAMLResponse` em Base64 e, se houver, `RelayState`. `createPostForm` não altera atributos.

**Fato.** O handler só aceita `POST`. Lê `username`, `domain`, `audience`, `acsUrl`, `id` e `relayState`. O e-mail é `req.body.email` ou, na ausência dele, `username@domain`. O formulário não envia `email`; um POST manual pode enviar. `username` com `@` recebe HTTP 400. E-mail vazio recebe HTTP 400. Domínio fora de `ALLOWED_EMAIL_DOMAINS` recebe HTTP 403. No Compose o valor é `*`.

**Fato.** O objeto assinado é sempre:

```ts
const user = {
  id: sha256(email),
  email,
  firstName: email.split('@')[0],
  lastName: email.split('@')[0],
};
claims = { email: user.email, raw: user };
```

Qualquer outro campo do POST é ignorado. Não há passo entre esse objeto e `createSAMLResponse` que filtre, renomeie ou complete atributos.

**Fato.** O mesmo `handler` atende o prefixo `/namespace/{nome}`. `getEntityId` só acrescenta o namespace ao issuer. Não troca o mapa de atributos. O metadata do laboratório aponta para o issuer sem namespace (`simplesamlphp-config/metadata/saml20-idp-remote.php` e `authsources.php` linhas 18–21).

**Fato.** O arquivo `pages/api/saml/auth.ts` em `main`, consultado nesta auditoria, é o mesmo da tag `v1.5.0`. O `.env.example` dessa tag não declara atributos. A issue pública de atributos personalizados continua em aberto. Não há, nesta versão, configuração pronta para perfis.

## 2. Arquivos e funções

| Peça | Onde | Função |
|---|---|---|
| SSO | `pages/api/saml/sso.ts`, `processSAMLRequest` | Decodifica o AuthnRequest e redireciona ao login. |
| Login | `pages/saml/login.tsx` | Formulário. Não envia atributos. |
| Auth | `pages/api/saml/auth.ts`, `handler` | Único ponto que monta `claims.raw` e chama `createSAMLResponse`. |
| Ambiente | `lib/env.ts` | `appUrl`, `entityId`, `allowedEmailDomains`, chaves. |
| Domínios | `lib/allowed-domains.ts` | `isAllowedEmail`. |
| Namespace | `lib/namespace.ts` | `parseNamespace`, `getEntityId`, `namespacePath`. |
| XML e assinatura | `@boxyhq/saml20` `dist/response.js` `createSAMLResponse` | Monta a assertion e assina. |
| Assinatura | `dist/sign.js`, função `sign` | `xml-crypto`, RSA-SHA256, assinatura enveloped. |
| Imagem | `Dockerfile` da tag `v1.5.0` | Build Next em standalone. O runtime é `node server.js`. |
| Laboratório | `docker-compose.yml` linhas 58–70 | Usa a imagem pronta. Não há `build` neste serviço. |

Na imagem, o handler compilado está no chunk `/app/.next/server/chunks/[root-of-the-server]__1mqpmo55th6qh._.js`. As páginas `auth.js` e `sso.js` têm 6 linhas e só encaminham para esse chunk.

`createSAMLResponse` (`response.js`):

- Linhas 328–330: `NameID` com formato `emailAddress` e texto `claims.email`.
- Linhas 361–382: cada chave de `claims.raw` vira `saml:Attribute`. Array vira vários `AttributeValue` porque `flattenArray` permanece `false` (linha 287). String vira um único valor.
- Linhas 387–390: o XML é gerado e só então `sign` é chamado duas vezes. A primeira referência é `//*[local-name(.)="Assertion"]`. A segunda é o `Response`. `sign.js` linhas 8–32 inserem a assinatura depois do `Issuer`.

Não há transformação de atributos depois da assinatura.

## 3. Pontos de extensão

O único ponto em que o conjunto de atributos pode mudar, e ainda entrar na assinatura, é a montagem de `claims` em `pages/api/saml/auth.ts`, imediatamente antes de `createSAMLResponse`.

`claims.email` e `claims.raw` são independentes. O primeiro alimenta só o `NameID`. O segundo alimenta só o `AttributeStatement`.

**Fato, sonda local.** Foi chamada `createSAMLResponse` dentro do container, com um par RSA gerado na memória. A chave do `.mocksaml.env` não foi lida. Não houve POST ao ACS. Resultado:

| Entrada | XML resultante |
|---|---|
| `raw` sem a chave `email`, `claims.email` preenchido | NameID com esse texto. Atributos `id`, `firstName`, `lastName`. Sem atributo `email`. Dois elementos `Signature`. |
| `lastName: ''` | Atributo `lastName` com `AttributeValue` vazio, tag sem texto. |
| `groups: ['PZMAPP-9011', 'PZMAPP-9081-12-2']` | Um atributo `groups` com dois `AttributeValue`. |
| `groups: []` | Atributo `groups` presente, sem `AttributeValue`. |
| `raw: {}` | Nenhum atributo. NameID preservado. |
| `claims.email` ausente | `NameID` existe, formato `emailAddress`, tag sem texto. |

**Inferência.** Omitir a chave em `raw` é o modo de ausentar um atributo. String vazia emite o atributo com valor vazio. Lista vazia emite o atributo sem valores. Para o NameID continuar válido quando o atributo de e-mail falta, `claims.email` precisa continuar preenchido.

**Não confirmado.** Como o SimpleSAMLphp representa, em `getAttributes()`, um `AttributeValue` vazio e um `Attribute` sem valores. Essa leitura no SP não foi executada.

## 4. As três alternativas

### A — Catálogo dentro do handler

O `handler` consulta uma tabela no próprio código, indexada pelo `username`, e monta `raw` a partir dela. Identidade ausente mantém o objeto atual.

| Critério | Avaliação |
|---|---|
| Arquivos | `pages/api/saml/auth.ts` num fork da tag `v1.5.0`. O formulário, o SSO, o `saml20` e o SAML-Lab PHP ficam como estão. `docker-compose.yml` passa de `image` para `build`. |
| Complexidade | Baixa. A mudança é local. |
| Segurança | Boa, se o catálogo for constante de servidor e campos extras do POST continuarem ignorados. |
| Manutenção | Fraca. Cada perfil novo é alteração de código e rebuild. |
| Compatibilidade 1.5.0 | Alta. Não muda a assinatura da biblioteca. |
| Atualização da imagem | Um `docker pull` da imagem oficial apaga o patch se ele tiver sido feito no container em execução. Um fork com `build` sobrevive ao pull e precisa ser reconciliado quando a tag upstream mudar. |
| Independência do MockSAML | Baixa. O catálogo mora no código do IdP. |

### B — Catálogo em arquivo externo

O mesmo ponto do handler lê um JSON cujo caminho vem de variável de ambiente, por exemplo um arquivo montado no container. A chave de busca é o `username` já aceito pelo formulário. O arquivo só existe no servidor.

| Critério | Avaliação |
|---|---|
| Arquivos | No fork: `pages/api/saml/auth.ts` e um módulo novo, por exemplo `lib/profiles.ts`. No laboratório: o JSON e o serviço `mocksaml` em `docker-compose.yml` (`build` ou imagem própria, mais o volume do JSON). |
| Complexidade | Moderada. Continua um único ponto de código, e os cenários ficam em dados. |
| Segurança | Boa, com as mesmas regras da alternativa A. O JSON não pode ser aceito do POST. Arquivo ausente ou inválido deve cair no comportamento atual, sem emitir atributos parciais de uma leitura falha. |
| Manutenção | Melhor que A. Perfil novo é edição do JSON. Se a leitura for por caminho em variável, não por import estático, trocar o arquivo não exige recompilar o Next. |
| Compatibilidade 1.5.0 | Alta. `createSAMLResponse` já aceita o mapa. |
| Atualização da imagem | Igual à A para o código do fork. O JSON montado por volume não entra na imagem e não se perde num rebuild, desde que o código novo continue lendo esse caminho. |
| Independência do MockSAML | Parcial. A interpretação dos grupos continua fora do IdP. A emissão ainda depende de um patch pequeno no handler, porque a imagem oficial não lê arquivo de perfis. |

**Inferência.** O runtime é `node server.js` no artefato standalone. Uma leitura `fs` de caminho vindo do ambiente enxerga um volume montado. Isso não foi executado. Import estático do JSON seria incluído no build e exigiria rebuild a cada edição.

### C — Camada de perfis no SAML-Lab

O laboratório guardaria os perfis e os entregaria ao mecanismo que produz a resposta SAML.

| Critério | Avaliação |
|---|---|
| Arquivos | Não há, no laboratório, chamada a `createSAMLResponse`. O PHP só recebe a assertion já assinada. Para esta alternativa funcionar seria preciso um IdP próprio ou um proxy que reescreva o `SAMLResponse`. |
| Complexidade | Alta. Reimplementa ou intercepta o IdP. |
| Segurança | Reescrever atributos depois da assinatura invalida a assertion. Reassinar no laboratório transforma o laboratório em IdP e muda o certificado que o SP confia. |
| Manutenção | Duas implementações de SAML. |
| Compatibilidade 1.5.0 | Baixa. A imagem não oferece gancho para receber um mapa externo. |
| Atualização da imagem | O proxy quebra quando o formato do POST HTML do MockSAML mudar. |
| Independência do MockSAML | Aparente apenas. Na prática a camada precisa falar o protocolo do IdP ou substituí-lo. |

**Fato.** O SAML-Lab valida, extrai e, no desenho já adotado, interpretará claims. Ele não monta a assertion. Colocar o catálogo no PHP não faz os atributos entrarem na assinatura do MockSAML.

## 5. Riscos

**Fato.** Hoje um POST manual pode definir `email` e, com isso, os quatro valores derivados. Não pode definir `groups`, `firstName` nem nomes de claim: o handler não lê esses campos. O formulário também não os envia.

**Risco a evitar na implementação.** Selecionar o perfil por um campo novo enviado pelo navegador, ou copiar chaves arbitrárias do `req.body` para `claims.raw`. O `username` pode escolher um perfil pré-escrito. Os valores assinados têm de sair só do catálogo.

**Risco existente, fora dos atributos.** No login iniciado pelo SP, `acsUrl` e `audience` viajam em campos ocultos e o navegador pode alterá-los antes do POST. Isso já ocorre na 1.5.0. O catálogo não deve ser pendurado nesses campos.

**Risco de assinatura.** Alterar o XML depois de `sign` quebra as duas referências. O patch precisa terminar na montagem de `claims`.

**Risco operacional.** Editar o chunk dentro do container `saml-lab-mocksaml` se perde na recriação. A imagem do Compose não tem contexto de build.

**Risco de NameID.** Deixar `claims.email` vazio para simular e-mail ausente produz um `NameID` sem texto, ainda com formato `emailAddress`. O SP pode recusar a assertion. O perfil de e-mail ausente deve omitir a chave em `raw` e manter `claims.email` com o identificador.

**Não confirmado.** Se o SimpleSAMLphp do laboratório aceita `NameID` sem texto, `AttributeValue` vazio e atributo sem valores. Também não foi confirmado o nome de claim configurado no tenant do PZM.

## 6. Recomendação

Adotar a alternativa B, implementada como fork mínimo da tag `v1.5.0`, com o encaixe da alternativa A limitado ao carregamento do arquivo.

O handler continua sendo o único código do IdP que muda. Depois de validar `username` e domínio:

- se o `username` existir no JSON, `claims.raw` sai desse registro e `claims.email` sai de um campo de NameID do mesmo registro, separado dos atributos;
- se não existir, permanece o objeto atual (`id`, `email`, `firstName`, `lastName`);
- em ambos os casos, `groups` e demais atributos do POST são ignorados;
- quando houver perfil, `req.body.email` também é ignorado, para o POST não substituir a identidade cadastrada.

O JSON descreve só dados de teste do IdP: identidade e atributos. Não descreve código de aplicação, concessão de acesso, usuário Oracle nem sessão. O SAML-Lab segue responsável por validar a assertion, ler os atributos e interpretar `PZMAPP-*`. O PZM segue responsável por buscar e criar usuário, gravar grupos e departamentos, montar a sessão e autorizar telas.

Perfis que o arquivo precisará conseguir representar, sem que isso seja regra de negócio do PZM:

| Identidade digitada | Efeito em `claims.raw` |
|---|---|
| ausente do arquivo | comportamento atual |
| simples | `email`, `firstName`, `lastName`, sem `groups` |
| vários grupos | `groups` com duas ou mais strings `PZMAPP-*` |
| departamento | `groups` com `PZMAPP-9081-12-2` |
| desconhecido | `groups` com `PZMAPP-0000` |
| sem e-mail | chave `email` omitida; NameID conservado em `claims.email` |
| valor vazio | string `""` na chave que deve aparecer vazia |
| outro nome de claim | chaves com os nomes que o teste precisar, no lugar de `email` / `firstName` / `lastName` |

A alternativa A sozinha resolve a emissão, mas mistura cenário de teste com código. A alternativa C coloca a emissão no componente que não assina a resposta.

## 7. Arquivos de uma implementação futura

Nada disso deve ser alterado nesta auditoria.

No fork do MockSAML, a partir da tag `v1.5.0`:

- `pages/api/saml/auth.ts`
- módulo novo de leitura do catálogo, ao lado de `lib/env.ts`
- arquivo JSON de perfis, fora do POST
- menção do caminho do arquivo em `.env.example`, sem segredo

No SAML-Lab:

- `docker-compose.yml`, serviço `mocksaml`, para construir ou apontar a imagem do fork e montar o JSON

Não entram nessa mudança: `pages/saml/login.tsx`, `pages/api/saml/sso.ts`, `@boxyhq/saml20`, metadata do SP, bridge PHP, `redeem`, mapeamento de grupos do laboratório e qualquer arquivo do PZM.

## 8. Estratégia de testes

Quando houver implementação, a prova da assertion pode ficar no IdP, sem login no PZM e sem escrita no Oracle.

1. Chamar o handler ou `createSAMLResponse` com o JSON de teste e uma chave de teste.
2. Decodificar o `SAMLResponse` e conferir os nomes e os valores dos atributos, inclusive ausência de chave, string vazia e lista com vários `AttributeValue`.
3. Conferir que um POST com `groups` ou com atributos extras não altera o XML quando a identidade não tem perfil e, quando tem, não substitui o catálogo.
4. Validar as duas assinaturas com a chave pública correspondente, pela biblioteca `xml-crypto` ou pelo SimpleSAMLphp, usando o certificado do metadata. Contar elementos `Signature` não substitui essa validação.
5. Só depois, um login de laboratório até `getAttributes()`, para ver como o SP entrega valor vazio e atributo sem valores. Esse passo ainda não fala com o Oracle.

A sonda já feita nesta auditoria cobre o passo 2 para a biblioteca 2.0.0, com chave efêmera. Não cobre o handler com catálogo, porque o catálogo não existe, nem a validação criptográfica da assinatura.

## 9. Pontos ainda em aberto

- Forma exata com que o SimpleSAMLphp deste laboratório devolve `AttributeValue` vazio e `Attribute` sem valores.
- Se o artefato standalone do Next inclui, sem rebuild, um arquivo lido por caminho de ambiente. A inferência é que sim; não houve montagem de volume nem restart.
- Nomes de claim configurados no tenant do PZM. Não foram lidos.
- Se uma release posterior à `v1.5.0` passar a ler atributos do ambiente. Em `main`, no momento desta leitura, `pages/api/saml/auth.ts` ainda não faz isso.

## 10. Separação que a recomendação preserva

O MockSAML continua só simulando o IdP e emitindo identidade e atributos de teste. O SAML-Lab continua validando o SAML, extraindo atributos, interpretando claims e grupos e preparando o resultado para o PZM. O PZM continua buscando e validando usuários, criando usuário quando a regra dele permitir, persistindo grupos e departamentos, montando a sessão e aplicando a autorização da aplicação. Nenhuma dessas regras do PZM foi colocada no catálogo proposto.
