# Comunicação Docker entre PZMWeb e SAML-Lab

Investigação somente de leitura, em 11/12/2026. Nenhum arquivo de configuração foi alterado. Nenhum container foi recriado, desligado ou desconectado. Nenhuma porta foi mudada.

Legenda usada em cada conclusão:

- **Confirmado:** visto no arquivo ou no container em execução.
- **Hipótese:** ainda depende de uma prova que esta rodada não fechou.
- **Recomendação:** mudança futura, não aplicada.

## 1. Estado atual da infraestrutura

Os dois projetos sobem por Compose e já estão no ar.

**Confirmado.** O PZMWeb em execução usa os containers `pzmweb-oracle`, `pzmweb-php` e `pzmweb-nginx`. O arquivo que os declara é `/var/www/html/pzmweb/docker-compose.yml`. Esse arquivo não declara redes: o Compose cria a rede do projeto, e os containers estão na rede `pzmweb_default`. O override `/var/www/html/pzmweb/docker-compose.oracle-enterprise.yml` só altera o serviço `oracle`. Não declara PHP, Nginx nem redes.

**Confirmado.** O SAML-Lab em execução usa `saml-lab-php`, `saml-lab-nginx`, `saml-lab-redis` e `saml-lab-mocksaml`. O arquivo é `docker-compose.yml` deste repositório. A rede própria é `saml-network`. O serviço `php` também entra na rede externa `pzmweb_default`.

**Confirmado.** O PHP do laboratório precisa dessa segunda rede para o Oracle. Em `app/.env`, `ORACLE_HOST=pzmweb-oracle`. Esse nome só existe em `pzmweb_default`.

**Confirmado.** Nada publica PHP-FPM (`9000`) nem Redis (`6379`). O que está publicado:

| Container | Publicação no arquivo | Função |
| --- | --- | --- |
| `pzmweb-nginx` | `9090:80` | HTTP do PZM |
| `pzmweb-oracle` | `1521:1521` e `5500:5500` | Banco |
| `saml-lab-nginx` | `${HTTP_PORT:-8088}:80` | HTTP do laboratório |
| `saml-lab-mocksaml` | `${MOCKSAML_PORT:-4000}:4000` | IdP de teste |

O comentário no topo do Compose do PZM cita `http://localhost:8080`. A porta efetiva do arquivo e do container é `9090`.

## 2. Redes e containers de cada projeto

Endereços observados nesta sessão. São evidência, não endereço para configuração.

### `pzmweb_default`

| Container | IP observado | Aliases observados |
| --- | --- | --- |
| `pzmweb-oracle` | `172.18.0.2` | `pzmweb-oracle`, `oracle` |
| `saml-lab-php` | `172.18.0.3` | `saml-lab-php`, `php` |
| `pzmweb-php` | `172.18.0.4` | `pzmweb-php`, `php` |
| `pzmweb-nginx` | `172.18.0.5` | `pzmweb-nginx`, `nginx` |

`saml-lab-nginx`, `saml-lab-redis` e `saml-lab-mocksaml` não estão nesta rede.

### `saml-lab_saml-network`

| Container | IP observado | Aliases observados |
| --- | --- | --- |
| `saml-lab-mocksaml` | `172.19.0.2` | `saml-lab-mocksaml`, `mocksaml` |
| `saml-lab-redis` | `172.19.0.3` | `saml-lab-redis`, `redis` |
| `saml-lab-php` | `172.19.0.4` | `saml-lab-php`, `php` |
| `saml-lab-nginx` | `172.19.0.5` | `saml-lab-nginx`, `nginx` |

### De onde vem cada alias

**Confirmado.** No Compose do PZM os serviços se chamam `php`, `nginx` e `oracle`, com `container_name` `pzmweb-php`, `pzmweb-nginx` e `pzmweb-oracle`. Não há bloco `aliases`. Os dois nomes aparecem na rede.

**Confirmado.** No Compose do laboratório o serviço do FPM se chama `php` e o `container_name` é `saml-lab-php`. Não há `aliases` nesse serviço. Ainda assim, nas duas redes, os aliases são `saml-lab-php` e `php`. O nome do serviço vira alias em toda rede em que o container entra.

**Confirmado.** O Nginx do laboratório tem `aliases: [saml-lab-nginx]` só em `saml-network`. A inspeção também mostra o alias `nginx`, que é o nome do serviço, além de `saml-lab-nginx` repetido. O alias explícito não substitui o nome do serviço. Ele soma.

### Configuração efetiva do Nginx do PZM

**Confirmado.** O container usa a imagem construída por `docker/Dockerfile.nginx`. O template `docker/nginx/default.conf.template` contém `fastcgi_pass ${PHP_FPM_HOST}:9000` em `/anexosHandler.php` e em `/index.php`. O Compose define `PHP_FPM_HOST: php`. Dentro do container, `/etc/nginx/conf.d/default.conf` já está renderizado com `fastcgi_pass php:9000`.

O arquivo do repositório `/var/www/html/pzmweb/default.conf` não é o que esse Nginx executa. O volume monta o código da aplicação; a configuração do Nginx vem da imagem.

`/up` no template responde `healthy` no próprio Nginx, sem FastCGI.

### Configuração efetiva do Nginx do laboratório

**Confirmado.** `docker/nginx/default.conf` está montado em `/etc/nginx/conf.d` e usa `fastcgi_pass php:9000` para SimpleSAMLphp, para `sp-bridge/login.php` e `logout.php`, e para o Laravel. Esse Nginx só está em `saml-network`, então esse `php` é o FPM do laboratório. Redis e MockSAML ficam só nessa rede. O PHP do laboratório chama o Redis pelo hostname `redis`.

## 3. Comunicação atual

Provas executadas de dentro dos containers, sem alterar redes.

### Hostname `php`

**Confirmado.** Há dois registros `php` em `pzmweb_default`: `172.18.0.4` (`pzmweb-php`) e `172.18.0.3` (`saml-lab-php`).

**Confirmado.** No `pzmweb-php`, `getent hosts php` devolveu os dois endereços.

**Confirmado.** No `pzmweb-nginx`, duas consultas na mesma sessão devolveram resultados diferentes: primeiro só `172.18.0.4`; depois só `172.18.0.3`. O nome não é estável.

**Confirmado.** No `saml-lab-php`, que participa das duas redes, `getent hosts php` devolveu `172.18.0.3` e `172.18.0.4`. O hostname `nginx`, visto desse container, devolveu só `172.18.0.5`, que é o Nginx do PZM. O Nginx do laboratório foi encontrado por `saml-lab-nginx` (`172.19.0.5`), não por `nginx`.

**Confirmado.** No `saml-lab-nginx`, que só está em `saml-network`, `getent hosts php` devolveu só `172.19.0.4`. O FastCGI interno do laboratório, hoje, não enxerga o PHP do PZM.

### O PZM alcança o Nginx do laboratório?

**Confirmado.** No `pzmweb-php`, `getent hosts saml-lab-nginx` falhou (código 2). Um `curl` para `http://saml-lab-nginx/up` estourou o tempo em resolução de nome.

**Confirmado.** O mesmo container recebeu HTTP 200 de `http://172.19.0.5/up`, com `X-Powered-By: PHP/8.4.28`. O caminho de rede até o IP atual existe. O hostname estável não existe. Esse IP não pode entrar em configuração: muda quando o container é recriado.

**Confirmado.** No `pzmweb-php`, `http://host.docker.internal:8088/up` respondeu HTTP 200 (1828 bytes). `http://saml-lab-nginx/up`, na mesma prova, falhou. A URL pelo host depende da porta publicada e não serve como contrato entre containers.

### O laboratório alcança o PZM?

**Confirmado.** No `saml-lab-php`, `pzmweb-nginx` e `pzmweb-php` resolvem. `http://pzmweb-nginx/up` respondeu HTTP 200, corpo de 8 bytes, que é o health check do Nginx do PZM. Isso acontece porque o PHP do laboratório está em `pzmweb_default`, não porque exista uma rede desenhada para essa chamada.

**Confirmado.** `redis` (`172.19.0.3`) e `mocksaml` (`172.19.0.2`) resolvem no `saml-lab-php`. Não foram procurados com sucesso a partir do PZM: o `getent` de vários nomes para no primeiro nome ausente, e `saml-lab-nginx` já falha antes. Como esses dois containers não estão em `pzmweb_default`, o PZM não tem registro DNS deles.

### Qual FPM o Nginx do PZM está usando agora

**Confirmado.** Os três containers subiram nesta ordem: `saml-lab-php` às 12:41:00Z, `pzmweb-php` às 12:41:04Z, `pzmweb-nginx` às 12:42:09Z. Quando o Nginx do PZM carregou a configuração, os dois aliases `php` já existiam. O arquivo renderizado continua com o nome literal `php:9000`.

**Hipótese.** O Nginx resolve `fastcgi_pass` com hostname literal na carga da configuração e mantém esse IP até um reload. O `getent` de agora não prova qual IP o worker fixou às 12:42. A leitura de `/var/log/nginx/error.log` não retornou nesta rodada, então o upstream efetivo do processo atual ficou sem confirmação. O fato operacional é outro: o nome usado pela configuração é ambíguo, e uma consulta feita dentro do próprio Nginx já devolveu o IP do laboratório.

## 4. Diagnóstico do alias `php`

**Confirmado.** O conflito não é um `aliases:` escrito para o FPM do laboratório. O serviço se chama `php`. O Compose registra esse nome em cada rede do serviço. Como o serviço também entra em `pzmweb_default`, o Nginx do PZM, que faz `fastcgi_pass php:9000`, passa a ter dois destinos possíveis.

**Confirmado.** Acrescentar outro alias, ou repetir `saml-lab-php`, não remove `php`. A inspeção do Nginx do laboratório mostra os dois tipos ao mesmo tempo: o alias declarado (`saml-lab-nginx`) e o nome do serviço (`nginx`).

**Confirmado.** O FPM do laboratório não tem o código do PZM. O volume do `pzmweb-php` é o repositório em `/var/www/html/pzmweb`. O volume do `saml-lab-php` é o Laravel do laboratório em `/var/www/html`. Uma requisição FastCGI que caia no container errado não executa o PZM.

**Confirmado.** O motivo de o `saml-lab-php` estar na rede do PZM é o hostname `pzmweb-oracle`, não a futura integração HTTP. Tirar o container dessa rede, sem outro caminho até o Oracle, derruba `ORACLE_HOST`.

**Confirmado.** Colocar o serviço chamado `nginx` do laboratório em `pzmweb_default`, sem renomear o serviço, criaria o mesmo tipo de conflito com o alias `nginx` do `pzmweb-nginx`.

## 5. Arquitetura de rede recomendada

**Recomendação.** Manter `pzmweb_default` como rede do PZM e `saml-network` como rede privada do laboratório. Usar a `pzmweb_default` também como a rede compartilhada do HTTP, com um único nome novo: `saml-lab-nginx`. Não criar rede nova e não mexer no serviço `oracle`.

Uma rede nova só para o HTTP exigiria alterar o Compose do PZM para ligar o `pzmweb-php`. Uma rede nova só para o Oracle exigiria alterar o serviço `oracle` e, no próximo `up`, recriar o `pzmweb-oracle`. Esse custo não se justifica para a primeira comunicação.

Quem entra na rede compartilhada:

| Container | `pzmweb_default` | `saml-network` | Nome que deve existir |
| --- | --- | --- | --- |
| `pzmweb-php` | permanece | não | `php` e `pzmweb-php` |
| `pzmweb-nginx` | permanece | não | `nginx` e `pzmweb-nginx` |
| `pzmweb-oracle` | permanece, sem mudança | não | `oracle` e `pzmweb-oracle` |
| `saml-lab-nginx` | passa a entrar | permanece | somente `saml-lab-nginx` |
| `saml-lab-php` | permanece, por causa do Oracle | permanece | `saml-lab-php` nas duas; `php` só em `saml-network` |
| `saml-lab-redis` | não | permanece | `redis` |
| `saml-lab-mocksaml` | não | permanece | `mocksaml` |

**Recomendação.** Só o Nginx do laboratório precisa ser alcançado pelo PZM. Redis, MockSAML e a porta 9000 do FPM não entram no contrato. O FPM continua na `pzmweb_default` porque é o mesmo container que fala com o Oracle; o que sai dessa rede é o alias genérico `php`, não o container. Quem for chamar o laboratório usa `http://saml-lab-nginx`, nunca a porta 9000.

**Recomendação.** Renomear os serviços do laboratório de `php` e `nginx` para `saml-lab-php` e `saml-lab-nginx`. O `container_name` atual já é esse nome e não muda. No serviço `saml-lab-php`, declarar o alias `php` apenas dentro de `saml-network`, para o `fastcgi_pass php:9000` do próprio laboratório continuar válido sem publicar esse nome na rede do PZM.

**Recomendação.** No Compose do PZM, trocar `PHP_FPM_HOST: php` por `PHP_FPM_HOST: pzmweb-php`. O alias `pzmweb-php` já existe e aponta só para o FPM do PZM. O hostname `php` continua existindo para o `pzmweb-php`. O Nginx deixa de depender do nome ambíguo. Isso é defesa em profundidade, feita antes de recriar os containers do laboratório.

Não usar IP, não usar `host.docker.internal` e não criar alias `php`, `nginx`, `redis` ou `mocksaml` na rede compartilhada.

## 6. Arquivos que precisariam ser modificados

Nenhum foi modificado agora.

| Arquivo | Papel | Precisa mudar? |
| --- | --- | --- |
| `docker-compose.yml` deste repositório | Redes, nomes e alias do laboratório | Sim |
| `/var/www/html/pzmweb/docker-compose.yml` | `PHP_FPM_HOST` do Nginx do PZM | Sim, uma variável |
| `docker/nginx/default.conf` deste repositório | `fastcgi_pass php:9000` interno | Não, se o alias `php` ficar só em `saml-network` |
| `/var/www/html/pzmweb/docker/nginx/default.conf.template` | Já usa `${PHP_FPM_HOST}` | Não |
| `/var/www/html/pzmweb/docker-compose.oracle-enterprise.yml` | Override do Oracle | Não |
| Código PHP, Laravel, SimpleSAMLphp, portas publicadas | Fora desta tarefa | Não |

O README deste repositório não referencia `docker compose exec php`. O nome antigo do serviço deixaria de funcionar nesse comando; `docker exec saml-lab-php` continua válido porque o `container_name` não muda.

## 7. Alterações propostas

Não aplicadas. Existem para revisão.

### `docker-compose.yml` do SAML-Lab

Trocar a chave do serviço `php` por `saml-lab-php` e limitar o alias `php` à rede interna:

```yaml
services:
  saml-lab-php:
    # demais chaves do serviço php permanecem, inclusive container_name
    networks:
      saml-network:
        aliases:
          - php
      pzmweb_default:
```

Trocar a chave do serviço `nginx` por `saml-lab-nginx`, apontar `depends_on` para o novo nome e entrar nas duas redes sem alias genérico:

```yaml
  saml-lab-nginx:
    # demais chaves do serviço nginx permanecem, inclusive container_name e portas
    depends_on:
      - saml-lab-php
    networks:
      - saml-network
      - pzmweb_default
```

O bloco atual `aliases: [saml-lab-nginx]` deixa de ser necessário: o nome do serviço já registra esse hostname nas duas redes. Redis, MockSAML, volumes e a rede externa `pzmweb_default` permanecem como estão.

Justificativa: só a troca do nome do serviço retira `php` e `nginx` da rede do PZM. Um alias extra não apaga o nome do serviço. O alias `php` restrito a `saml-network` preserva o Nginx do laboratório e o arquivo `docker/nginx/default.conf`.

### Compose do PZM

```yaml
services:
  nginx:
    environment:
      PHP_FPM_HOST: pzmweb-php
```

Justificativa: o template já interpola essa variável. `pzmweb-php` é um alias que a inspeção mostrou só no FPM do PZM. A imagem do Nginx precisa ser recriada só no container do Nginx, para renderizar de novo o `default.conf`. O template e as portas não mudam.

## 8. Sequência segura de aplicação

Só depois de autorização. Não usar `docker compose down`, `-v`, `--remove-orphans` nem apagar volume. O volume `simplesamlphp-data` e o volume do Oracle ficam de fora.

1. No Compose do PZM, definir `PHP_FPM_HOST: pzmweb-php`.
2. Recriar somente o Nginx do PZM, a partir de `/var/www/html/pzmweb`: `docker compose up -d --no-deps nginx`. Isso não recria `pzmweb-php` nem `pzmweb-oracle`.
3. Validar o PZM antes de mexer no laboratório: `/up` em `127.0.0.1:9090` e um GET de login com `X-Powered-By: PHP/8.4.27`. Conferir dentro do container que o `fastcgi_pass` ficou `pzmweb-php:9000`.
4. Aplicar o Compose do laboratório como na seção 7.
5. No diretório deste repositório, `docker compose up -d`, sem `-v` e sem `down`. O Compose deve recriar só os serviços cujo nome ou rede mudou (`saml-lab-php` e `saml-lab-nginx`). Redis e MockSAML não mudam de definição. Se o Compose parar porque o `container_name` já existe, interromper e revisar. Não remover volume para destravar.
6. Rodar a validação da seção 9.
7. Se o passo 2 não tiver sido feito, o Nginx do PZM pode continuar com o IP antigo de `php` em memória. Nesse caso, `docker exec pzmweb-nginx nginx -s reload` depois que o alias `php` do laboratório já tiver saído da `pzmweb_default`. Com o passo 2 feito, esse reload deixa de ser o mecanismo de correção.

Rollback do Nginx do PZM: devolver `PHP_FPM_HOST: php` e recriar só esse container. Esse rollback só é seguro depois que existir um único `php` na `pzmweb_default`. Rollback do laboratório: restaurar o Compose anterior e `docker compose up -d`, de novo sem `down` e sem `-v`.

## 9. Comandos para validar depois da alteração

Não foram executados como prova final, porque a alteração não foi feita.

```bash
docker exec pzmweb-nginx getent hosts php
docker exec pzmweb-php getent hosts php
docker exec pzmweb-php getent hosts saml-lab-nginx
docker exec pzmweb-php getent hosts redis ; echo "redis-no-pzm:$?"
docker exec pzmweb-php getent hosts mocksaml ; echo "mocksaml-no-pzm:$?"

docker exec saml-lab-nginx getent hosts php
docker exec saml-lab-php getent hosts pzmweb-oracle
docker exec saml-lab-php getent hosts redis
docker exec saml-lab-php getent hosts php

docker exec pzmweb-nginx grep fastcgi_pass /etc/nginx/conf.d/default.conf

curl -sS -m 5 -D - http://127.0.0.1:9090/up -o /dev/null
curl -sS -m 5 -D - http://127.0.0.1:8088/up -o /dev/null
docker exec pzmweb-php curl -sS -m 5 -D - http://saml-lab-nginx/up -o /dev/null
```

Resultado esperado:

- `php` no `pzmweb-nginx` e no `pzmweb-php`: somente `172.18.0.4`, ou o IP que o `pzmweb-php` tiver depois de um recreate futuro. Um único endereço, e tem de ser o do `pzmweb-php`.
- `saml-lab-nginx` no `pzmweb-php`: um endereço, HTTP 200 em `/up`.
- `redis` e `mocksaml` no `pzmweb-php`: falha de resolução.
- `php` no `saml-lab-nginx`: somente o IP do `saml-lab-php` na `saml-network`.
- `pzmweb-oracle` e `redis` no `saml-lab-php`: continuam resolvendo.
- `fastcgi_pass` do PZM: `pzmweb-php:9000`.
- `127.0.0.1:9090/up` e `127.0.0.1:8088/up`: HTTP 200.

## 10. Riscos e impacto

**Confirmado hoje, antes de qualquer mudança.** O nome `php` na rede do PZM já alternou entre os dois FPM nesta sessão. Enquanto o alias existir, um reload ou um recreate do `pzmweb-nginx` pode fixar o FPM do laboratório.

**Recomendação.** A aplicação recria o `pzmweb-nginx` e, em seguida, o `saml-lab-php` e o `saml-lab-nginx`. Há uma janela curta sem HTTP em `9090` e em `8088`. Sessões PHP em memória do laboratório caem, porque o FPM recria. O Redis não precisa recriar; os códigos da bridge expiram em 60 segundos de qualquer forma. O volume `simplesamlphp-data` permanece se o comando não levar `-v` nem `down`.

**Recomendação.** Não incluir o serviço `oracle` na mudança. Recriar `pzmweb-oracle` não faz parte deste desenho e não deve ser efeito colateral de um `up` do PZM. O comando do passo 2 usa `--no-deps` por isso.

**Confirmado como resíduo aceito.** Depois da correção, o container `saml-lab-php` continua em `pzmweb_default` para resolver `pzmweb-oracle`. A porta 9000 não fica publicada no host, mas outro container dessa rede ainda pode abrir `saml-lab-php:9000` se usar esse nome de propósito. O que deixa de existir é o nome genérico `php` apontando para ele. Separar o Oracle numa rede própria exigiria editar e recriar o Oracle; fica fora desta etapa.

**Confirmado.** `saml-lab-nginx`, uma vez na `pzmweb_default`, também enxerga `pzmweb-oracle` e `pzmweb-php` pelo DNS. Não é o caminho do protocolo. O contrato é HTTP no hostname `saml-lab-nginx`. Não há mudança de autenticação, de código ou de porta nesta proposta.

**Hipótese.** O worker atual do Nginx do PZM pode já estar preso ao IP do laboratório desde as 12:42Z. O passo 2, ao recriar esse Nginx com `pzmweb-php`, cobre esse caso sem precisar descobrir o IP fixado.
