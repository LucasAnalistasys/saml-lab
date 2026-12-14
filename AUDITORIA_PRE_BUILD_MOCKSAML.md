# Auditoria pré-build — fork MockSAML com catálogo

Leitura do repositório. Não houve build, criação de imagem, subida ou parada de container, autenticação nem envio ao ACS. O daemon Docker não foi consultado de novo nesta etapa.

Cada item está marcado como **fato**, **inferência** ou **depende de execução**.

## 1. Arquivos revisados

| Arquivo | Papel |
|---|---|
| `mocksaml/pages/api/saml/auth.ts` | Handler do `POST /api/saml/auth`. |
| `mocksaml/lib/profiles.ts` | Leitura e validação do catálogo. |
| `mocksaml/pages/api/namespace/[namespace]/saml/auth.ts` | Reexporta o mesmo handler. |
| `mocksaml/pages/saml/login.tsx` | Formulário, sem campo de perfil. |
| `mocksaml/Dockerfile` | Build em três estágios, runtime standalone. |
| `mocksaml/.dockerignore` | O que não entra no contexto. |
| `mocksaml/package.json` | Next 16.4.3, Node `>=22.12.0`, sem dependência nova. |
| `mocksaml/next.config.js` | `output: 'standalone'`. |
| `mocksaml/public/` | Só `favicon.ico` e uma imagem de preview. |
| `docker-compose.yml` | Serviço `mocksaml`, linhas 58–76. |
| `docker/mocksaml/profiles.json` | Catálogo fora do contexto de build. |
| `mocksaml/tests/api/profiles.test.ts` e `mocksaml/tests/lib/profiles.test.ts` | Cobertura do catálogo. |

O `Dockerfile` é o da tag `v1.5.0`, sem alteração de estágio. O commit de origem está em `mocksaml/UPSTREAM`.

## 2. Código

**Fato.** O fluxo até a assinatura permanece o de antes, com um desvio só na montagem de `claims`. Namespace, audience, `acsUrl`, `requestId` e `RelayState` seguem para `createSAMLResponse` (`auth.ts` linhas 46–54). O HTML de auto-post continua em `createPostForm` (linhas 56–60). `@boxyhq/saml20` não foi editado. SSO, metadata e a página de login não leem o catálogo.

**Fato.** A identidade sai só de `username` e `domain` (linhas 26–29). `req.body.email` não é lido. O corpo é desestruturado em `username`, `domain`, `audience`, `acsUrl`, `id` e `relayState` (linha 20). Grupos ou atributos extras do POST não entram em `claims`.

**Fato.** O domínio continua em `isAllowedEmail` antes do catálogo (linhas 35–37). `username` com `@` continua HTTP 400 (linhas 22–24). Sem usuário ou domínio, HTTP 400 (linhas 31–33).

**Fato.** `readCatalog(process.env.SAML_PROFILES_PATH)` está dentro do handler (linha 39), não no carregamento do módulo. Arquivo ausente ou variável vazia devolve o fallback. Arquivo inválido devolve HTTP 500 com o texto `SAML profile catalog is invalid`, sem caminho, sem conteúdo do JSON e sem `createSAMLResponse`.

**Fato.** O fallback em `defaultClaims` (`profiles.ts` linhas 59–70) é o objeto original: `id` SHA-256 do e-mail, `email`, `firstName` e `lastName` iguais ao trecho local. A diferença intencional é que um POST só com `email` não monta mais essa identidade.

**Fato.** Com perfil, `claims.email` é o `nameId` e `claims.raw` é a cópia de `attributes` (linhas 73–82). Não se completa atributo faltante e o `nameId` não entra em `raw`. Um registro inválido invalida o arquivo inteiro (`parseCatalog`, linhas 91–99), então nenhuma outra identidade daquele request recebe assertion parcial.

**Fato.** O formulário ainda envia `username` e `domain` (`login.tsx` linhas 121 e 140). O campo de senha segue sem `name`. Não há campo de perfil nem de grupos.

## 3. Docker

**Fato.** O contexto é `./mocksaml` e o arquivo é `mocksaml/Dockerfile` (`docker-compose.yml` linhas 59–61). A tag declarada é `saml-lab-mocksaml:1.5.0-profiles`, diferente de `boxyhq/mock-saml:1.5.0`.

**Fato.** O volume é `./docker/mocksaml:/etc/mocksaml:ro` (linha 74). A variável `SAML_PROFILES_PATH=/etc/mocksaml/profiles.json` está em `environment` (linha 72), que no Compose prevalece sobre `env_file`. O JSON não está em `mocksaml/`. O `.dockerignore` ainda lista `profiles.json`, `node_modules`, `.env` e `.env.example`.

**Fato.** No host, o diretório `docker/mocksaml` está `755` e `profiles.json` está `644`. O runtime da imagem usa `USER nextjs`, uid 1001 (`Dockerfile` linhas 29–39). Esse uid não é o dono do arquivo. O modo `644`/`755` permite leitura por qualquer usuário do container, se o bind preservar esses bits.

**Fato.** `public/` não contém o catálogo. Nenhuma rota importa o JSON para resposta HTTP. O arquivo montado fica em `/etc/mocksaml`, fora de `/app/public` e de `.next/static`.

**Inferência.** `docker compose build mocksaml` gera a tag nova e não recria o container que já está no ar. A tag oficial não é reescrita, porque o nome da imagem nova é outro. Quem troca o processo é `docker compose up` desse serviço. O build em si baixa pacotes no estágio `npm ci` e ocupa disco. Isso não foi executado.

**Dependente da etapa anterior.** Na implementação, `docker inspect` mostrou o container `saml-lab-mocksaml` em execução com `boxyhq/mock-saml:1.5.0`, e a tag nova não existia. Esta auditoria não repetiu essa consulta. O `docker-compose.yml` atual, sozinho, não altera um container já criado.

## 4. Standalone

**Fato.** `next.config.js` define `output: 'standalone'`. O runner copia só `.next/standalone`, `.next/static` e `public` (`Dockerfile` linhas 32–37). O comando é `node server.js`. A imagem base do runner é `node:26.13.0-alpine3.24`, que traz `fs` e `crypto`. `lib/profiles.ts` não acrescenta pacote npm: usa esses dois módulos nativos e `JSON.parse`.

**Fato.** O import de `lib/profiles` em `auth.ts` é estático. O build precisa compilá-lo junto da rota. `SAML_PROFILES_PATH` não existe no estágio de build. O `npm ci` do Dockerfile não recebe o catálogo, o `.env` do host nem `node_modules` local.

**Inferência.** O argumento de `readFileSync` é uma variável, não um caminho literal. O tracing do Next não embute `/etc/mocksaml/profiles.json` na imagem e não transforma essa leitura em constante de build. A chamada permanece em tempo de requisição. Rotas `pages/api` são de servidor, então `fs` não deve ser trocado pelo stub de browser.

**Dependente de execução.** Só o `next build` mostra o chunk gerado e confirma que `readFileSync` sobreviveu no servidor standalone. Só um processo da imagem nova, com o volume montado, confirma a leitura de `/etc/mocksaml/profiles.json` pelo uid 1001.

**Fato, efeito se a leitura falhar depois do build.** `ENOENT` vira fallback silencioso. `EACCES` não é `ENOENT` (`profiles.ts` linhas 32–37) e vira HTTP 500 para todo login, sem assertion. O arquivo hoje é legível por outros; isso não foi provado de dentro do usuário `nextjs`.

**Fato.** O estágio builder faz `COPY . .`. Os certificados de teste em `mocksaml/tests/fixtures/` entram nesse estágio. O runner não copia `tests/`. A imagem final só os incluiria se o tracing os referenciasse. O handler não os importa.

## 5. Segurança

**Fato.** Identidade, grupos e atributos assinados não vêm do POST. O domínio é filtrado. O 500 não devolve o JSON nem o caminho. O catálogo não está em `public/` e o volume é `:ro`. O JSON não faz parte do contexto de build.

**Fato.** Audience e ACS continuam saindo do corpo, como na 1.5.0. No fluxo iniciado pelo SP eles nascem do AuthnRequest e viajam em campo oculto, que o navegador ainda pode alterar antes do POST. Isso não foi introduzido pelo catálogo.

**Inferência.** Nenhuma rota do Next serve `/etc/mocksaml`. O processo Node consegue abrir esse caminho se a permissão do bind permitir. O `:ro` impede o processo de gravar o arquivo.

## 6. Testes já comprovados

A suíte tem 60 casos `it`. Na implementação anterior, `npm test` no fonte, via `tsx`, terminou com 60 aprovações. Esta auditoria não reexecutou.

O que esses casos exercitam, no processo do teste e não na imagem:

| Nível | O que fica demonstrado |
|---|---|
| `tests/lib/profiles.test.ts` | Arquivo ausente, vazio, JSON inválido, tipos rejeitados, `nameId` separado dos atributos, fallback de e-mail desconhecido. |
| `tests/api/profiles.test.ts` | O handler, com o catálogo real, emite os sete perfis. O XML tem string vazia, atributo sem valores, chave ausente e dois `AttributeValue`. POST com `email` ou `groups` não muda o XML. Arquivo inválido e perfil malformado respondem 500 sem `SAMLResponse`. |
| Assinatura | `saml.validate` com o certificado de teste confere a assinatura, audience, destinatário e `InResponseTo`. O XML tem dois elementos `Signature`. |
| `tests/api/auth.test.ts` | Sem catálogo, usuário e domínio ainda geram o auto-post assinado. E-mail de domínio fora da lista continua 403. |

## 7. O que cada nível ainda não comprova

| Nível | Lacuna |
|---|---|
| Teste do handler com `tsx` | Não passa pelo `next build` nem por `node server.js`. |
| Build standalone | Não foi feito. Não há chunk inspecionado. |
| Imagem em execução | A tag nova não foi criada nem o container foi recriado. |
| Volume e uid 1001 | A leitura como usuário `nextjs` não foi feita. `EACCES` não tem teste. |
| SimpleSAMLphp | Nenhum `SAMLResponse` foi enviado ao ACS. `getAttributes()` não viu string vazia, atributo sem valores nem as URIs. |
| PZM | Os nomes do JSON não são os do tenant. Os parâmetros Oracle continuam `NULL`. |

## 8. Riscos

1. **Dependente de execução.** O bundler do Next 16.4.3 pode, em tese, falhar ou externalizar `fs` de um jeito que a rota não leia o arquivo. O código não configura `outputFileTracingIncludes` nem marca `fs` como externo. O padrão de rota `pages/api` com import estático não indica bloqueio, mas o artefato não existe.
2. **Fato do código, não exercitado no container.** Se o bind negar leitura, todo login passa a 500. Não há fallback nesse erro.
3. **Fato.** `docker compose up` do serviço recria o IdP. `docker compose build mocksaml`, isolado, não deve fazer isso. Nenhum dos dois foi executado.
4. **Fato.** Certificados de teste entram no contexto do builder. Não há evidência de que entrem na imagem final.
5. **Fato.** Um único registro malformado recusa o arquivo inteiro.

## 9. Veredito

**Pronto para build, com ressalvas.**

O fork tem contexto, Dockerfile e tag próprios. O catálogo fica fora da imagem, o volume é somente leitura e a escolha dos claims acontece antes de `createSAMLResponse`. Não há bloqueio de fonte ou de configuração que impeça `docker compose build mocksaml`.

As ressalvas são o que o build e a imagem ainda não mostraram: o chunk standalone com `readFileSync` dinâmico, a leitura de `/etc/mocksaml/profiles.json` pelo uid 1001, e o consumo da assertion pelo SimpleSAMLphp. Nenhuma delas exige mudança de código antes de tentar o build.
