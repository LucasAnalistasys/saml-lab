# Perfis de teste do MockSAML

O arquivo `profiles.json` neste diretório é lido a cada `POST /api/saml/auth`. Ele não entra na imagem. Alterar o JSON não exige rebuild nem cópia para dentro do container. O processo precisa estar com o volume `./docker/mocksaml:/etc/mocksaml:ro` e com `SAML_PROFILES_PATH=/etc/mocksaml/profiles.json`.

A chave de cada registro é o e-mail `username@domain` calculado no servidor. O navegador não envia o nome do perfil, os grupos nem os atributos. `nameId` vira o NameID. `attributes` vira o `AttributeStatement`, sem completar campos ausentes e sem receber o `nameId`.

Um arquivo ausente mantém os quatro atributos derivados do e-mail. Um arquivo vazio, ilegível ou com qualquer registro inválido responde HTTP 500 e não emite assertion. Vale o mesmo para `null`, número, booleano, objeto aninhado, chave desconhecida, `nameId` vazio e nome de atributo vazio. String vazia e array vazio são válidos.

Os nomes `email`, `firstName`, `lastName`, `groups` e as URIs do perfil `uri` são aliases deste laboratório. No tenant `grupopzm` os parâmetros SAML do Oracle estão `NULL`. Não são a configuração de produção. O catálogo não tem `auth_method`.

Para incluir uma identidade, acrescente uma chave com o e-mail completo:

```json
"nova@lab.local": {
  "nameId": "nova@lab.local",
  "attributes": {
    "email": "nova@lab.local",
    "firstName": "Nova",
    "lastName": "Teste"
  }
}
```

O domínio precisa ser aceito por `ALLOWED_EMAIL_DOMAINS`. No Compose do laboratório esse valor é `*`.
