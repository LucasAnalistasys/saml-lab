<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

config([
    'saml.redeem_secret' => getenv('SAML_REDEEM_SECRET'),
    'saml.redeem_client' => getenv('SAML_REDEEM_CLIENT'),
    'saml.bridge_redis_prefix' => getenv('SAML_BRIDGE_REDIS_PREFIX'),
]);

$request = Request::create(
    '/saml/redeem',
    'POST',
    [],
    [],
    [],
    [
        'HTTP_AUTHORIZATION' => 'Bearer '.getenv('SAML_REDEEM_SECRET'),
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
    ],
    json_encode([
        'code' => getenv('CODE'),
        'state' => getenv('STATE'),
        'client' => getenv('CLIENT'),
    ], JSON_THROW_ON_ERROR),
);

$response = $kernel->handle($request);
echo $response->getStatusCode().' '.$response->getContent();
$kernel->terminate($request, $response);
