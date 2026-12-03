<?php

declare(strict_types=1);

require __DIR__.'/bridge.php';

$state = $_GET['state'] ?? '';
if (! is_string($state) || preg_match('/\A[A-Za-z0-9]{32,64}\z/', $state) !== 1) {
    bridge_fail(400, 'state invalido');
}

$returnTo = bridge_public_url().'/sp-bridge/login.php?state='.$state;

try {
    require_once '/var/www/simplesamlphp/src/_autoload.php';
    $auth = new SimpleSAML\Auth\Simple('mock-sp');
    $auth->requireAuth(['ReturnTo' => $returnTo]);
    $code = bin2hex(random_bytes(32));
    bridge_store($code, [
        'state' => $state,
        'attributes' => $auth->getAttributes(),
        'iat' => time(),
    ]);
} catch (Throwable $exception) {
    bridge_fail(500, $exception->getMessage());
}

header('Location: '.bridge_public_url().'/saml/callback?code='.$code, true, 303);
exit;
