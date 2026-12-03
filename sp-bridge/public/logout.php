<?php

declare(strict_types=1);

require __DIR__.'/bridge.php';

try {
    require_once '/var/www/simplesamlphp/src/_autoload.php';
    $auth = new SimpleSAML\Auth\Simple('mock-sp');
    $auth->logout(bridge_public_url().'/');
} catch (Throwable $exception) {
    bridge_fail(500, $exception->getMessage());
}
