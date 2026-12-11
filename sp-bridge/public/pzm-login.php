<?php

declare(strict_types=1);

require __DIR__.'/bridge.php';

$state = $_GET['state'] ?? '';
if (! is_string($state) || ! bridge_state_valid($state)) {
    bridge_fail(400, 'state invalido');
}

$returnTo = bridge_public_url().'/sp-bridge/pzm-login.php?state='.$state;
$source = bridge_authsource();
$client = bridge_client();
$callback = bridge_pzm_callback();

try {
    require_once '/var/www/simplesamlphp/src/_autoload.php';
    $auth = new SimpleSAML\Auth\Simple($source);
    $auth->requireAuth(['ReturnTo' => $returnTo]);
    $code = bin2hex(random_bytes(32));
    bridge_store($code, [
        'state' => $state,
        'client' => $client,
        'attributes' => $auth->getAttributes(),
        'iat' => time(),
    ]);
} catch (Throwable $exception) {
    error_log('sp-bridge: '.$exception->getMessage());
    bridge_fail(500, 'falha na autenticacao SAML');
}

header('Location: '.$callback.'?code='.$code, true, 303);
exit;
