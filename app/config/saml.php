<?php

return [

    /*
    | O cliente Redis do Laravel grava OPT_PREFIX com REDIS_PREFIX em
    | qualquer conexão. O código do bridge não usa esse prefixo: a chave
    | física é SAML_BRIDGE_REDIS_PREFIX + "saml_bridge:<code>".
    | Sem a variável, o valor fica null e o login falha de propósito.
    */
    'bridge_redis_prefix' => env('SAML_BRIDGE_REDIS_PREFIX'),

    'bridge_code_ttl' => 60,

    'redeem_secret' => env('SAML_REDEEM_SECRET'),

    'redeem_client' => env('SAML_REDEEM_CLIENT'),

];
