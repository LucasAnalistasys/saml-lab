# Implementação — catálogo de perfis do MockSAML

O fonte da tag `v1.5.0` entrou no repositório e o `POST /api/saml/auth` passou a montar `claims` antes de `createSAMLResponse`. A imagem em execução não foi trocada. O container `saml-lab-mocksaml` continua `boxyhq/mock-saml:1.5.0` e em execução. A imagem `saml-lab-mocksaml:1.5.0-profiles` não existe. Não houve autenticação, envio ao ACS, acesso ao Oracle, alteração de Redis, commit ou push.

## Fonte

O arquivo compilado do container não é o fork. A cópia reproduzível é o tarball da tag `v1.5.0`, commit `f2d89be99289ffcc5fd178913fd6eacd78f9ff06`, registrado em `mocksaml/UPSTREAM`. O `Dockerfile` dessa tag continua sendo o build. A rota com namespace reexporta o mesmo handler (`pages/api/namespace/[namespace]/saml/auth.ts`).

## O que o handler faz

`pages/api/saml/auth.ts` calcula o e-mail só com `username` e `domain`. `req.body.email`, grupos e qualquer outro campo do navegador não entram na assertion. O domínio continua passando por `isAllowedEmail`. Audience, ACS URL e RelayState seguem o mesmo caminho de antes.

`lib/profiles.ts` lê `SAML_PROFILES_PATH` em toda requisição.

| Situação | Resultado |
|---|---|
| Variável ausente ou arquivo inexistente | Sem catálogo. Atributos derivados: `id`, `email`, `firstName`, `lastName`. |
| Arquivo vazio, ilegível ou JSON inválido | HTTP 500, sem `SAMLResponse`. |
| Qualquer registro malformado | O arquivo inteiro é inválido. HTTP 500, sem assertion, também para as outras identidades. |
| E-mail ausente de um arquivo válido | Mesmo fallback derivado. |
| E-mail presente | `claims.email` é só o `nameId`. `claims.raw` é só `attributes`, sem completar buracos e sem copiar o `nameId`. |

String vazia e array vazio são aceitos. `null`, número, booleano, objeto aninhado, chave desconhecida, `nameId` vazio e nome de atributo vazio rejeitam o arquivo. Não há conversão silenciosa.

A biblioteca `@boxyhq/saml20` não foi alterada. A assinatura continua dentro de `createSAMLResponse`, depois da montagem de `claims`.

## Catálogo

`docker/mocksaml/profiles.json` fica fora do contexto de build. O Compose monta o diretório em `/etc/mocksaml` como somente leitura e define `SAML_PROFILES_PATH=/etc/mocksaml/profiles.json`. O `.dockerignore` também ignora `profiles.json`, para o caso de alguém copiar o arquivo para dentro de `mocksaml/`.

Os sete perfis usam endereços `@lab.local`. Os nomes `email`, `firstName`, `lastName`, `groups` e as URIs do perfil `uri` são aliases de teste. No tenant `grupopzm` os seis parâmetros SAML do Oracle estão `NULL`. O catálogo não tem `auth_method`. `sem-email@lab.local` usa `nameId` `nameid-sem-email@lab.local` e não tem atributo `email`.

Como acrescentar um perfil está em `docker/mocksaml/PERFIS.md`. Editar o JSON não exige rebuild. Exige o processo novo, que ainda não está no ar.

## Arquivos

| Arquivo | Papel |
|---|---|
| `mocksaml/` | Fonte `v1.5.0` mais a extensão. |
| `mocksaml/lib/profiles.ts` | Leitura, validação e escolha dos claims. |
| `mocksaml/pages/api/saml/auth.ts` | Único ponto alterado no fluxo de assinatura. |
| `mocksaml/tests/api/auth.test.ts` | Login sem perfil agora usa `username` e `domain`. |
| `mocksaml/tests/api/profiles.test.ts` | Perfis, XML, assinatura e POST manual. |
| `mocksaml/tests/lib/profiles.test.ts` | Arquivo ausente, inválido e registro malformado. |
| `mocksaml/tests/setup.ts` | Inclui `lab.local` nos domínios do teste e limpa o caminho do catálogo. |
| `mocksaml/.env.example` | Documenta `SAML_PROFILES_PATH`. |
| `mocksaml/.dockerignore` | Impede que um `profiles.json` no contexto entre na imagem. |
| `docker/mocksaml/profiles.json` | Catálogo inicial. |
| `docker/mocksaml/PERFIS.md` | Como editar perfis. |
| `docker-compose.yml` | Build do fork, volume e variável. |
| `README.md` | Aponta o catálogo e o fato de a imagem atual ainda ser a oficial. |

`mocksaml/node_modules` foi criado só para rodar os testes e está coberto pelo `.gitignore` do fork.

## Testes executados

Container descartável, a partir da imagem oficial já presente, sem substituir o IdP em execução:

```bash
docker run --rm --user "$(id -u):$(id -g)" --entrypoint sh \
  -e HOME=/tmp -e NODE_ENV=development \
  -v /home/lucas_fernandes/projects/saml-lab/mocksaml:/src -w /src \
  boxyhq/mock-saml:1.5.0 -c 'rm -rf node_modules && npm ci --ignore-scripts && npm test'
```

A segunda execução, com o repositório montado para o teste enxergar `docker/mocksaml/profiles.json`:

```bash
docker run --rm --user "$(id -u):$(id -g)" --entrypoint sh \
  -e HOME=/tmp -e NODE_ENV=development \
  -v /home/lucas_fernandes/projects/saml-lab:/work -w /work/mocksaml \
  boxyhq/mock-saml:1.5.0 -c 'npm test'
```

Resultado da segunda execução: 60 testes, 60 aprovações, 0 falhas.

A prova criptográfica é `saml.validate` com o certificado de teste do próprio MockSAML, conferindo assinatura, audience, destinatário e `InResponseTo`, além de dois elementos `Signature` no XML. Isso não passa pelo ACS nem pelo SimpleSAMLphp. A forma dos atributos vazios, ausentes e repetidos foi lida no XML: string vazia vira `AttributeValue` sem texto, array vazio vira `Attribute` sem valores, chave ausente não aparece, e dois grupos viram dois `AttributeValue`.

Não foi feito login no PZM, não foi enviado `SAMLResponse` ao ACS e o `getAttributes()` do SimpleSAMLphp não entrou nesta execução.

## Ativar depois

Ainda não executar nesta etapa. Quando for a hora:

```bash
docker compose build mocksaml
docker compose up -d mocksaml
```

Isso recria o container do IdP. Até lá, o processo que está no ar ignora o JSON. O build do Next em modo `standalone` também não foi executado, então a leitura de `/etc/mocksaml/profiles.json` pelo servidor compilado fica para essa ativação. Os testes chamaram o mesmo `handler` TypeScript que o build compila.

## Limitações

- Os nomes do catálogo não são os do tenant. Os parâmetros Oracle continuam `NULL`.
- Um registro inválido invalida o arquivo inteiro, em vez de ignorar só aquela identidade.
- Chaves JSON duplicadas ficam com o último valor, porque é o comportamento de `JSON.parse`.
- O `LanguageAdaptor` do SimpleSAMLphp pode acrescentar `preferredLanguage` quando houver cookie. Estes testes não passam pelo SP.
