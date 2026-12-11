<?php

declare(strict_types=1);

require __DIR__.'/bridge.php';

$state = $_GET['state'] ?? '';
if (! is_string($state) || ! bridge_state_valid($state)) {
    bridge_fail(400, 'state invalido');
}

$returnTo = bridge_public_url().'/sp-bridge/login.php?state='.$state;

try {
    require_once '/var/www/simplesamlphp/src/_autoload.php';
    $auth = new SimpleSAML\Auth\Simple(bridge_authsource());
    $auth->requireAuth(['ReturnTo' => $returnTo]);
    $code = bin2hex(random_bytes(32));
    bridge_store($code, [
        'state' => $state,
        'attributes' => $auth->getAttributes(),
        'iat' => time(),
    ]);
} catch (Throwable $exception) {
    error_log('sp-bridge: '.$exception->getMessage());
    bridge_fail(500, 'falha na autenticacao SAML');
}

header('Location: '.bridge_public_url().'/saml/callback?code='.$code, true, 303);
exit;
