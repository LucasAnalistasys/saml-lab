<?php

declare(strict_types=1);

const BRIDGE_CODE_TTL_SECONDS = 60;
const BRIDGE_KEY_PREFIX = 'saml_bridge:';

function bridge_fail(int $status, string $message): never
{
    error_log('sp-bridge: '.$message);
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $message;

    exit;
}

function bridge_public_url(): string
{
    $url = getenv('BRIDGE_PUBLIC_URL');
    if (! is_string($url) || preg_match('#\Ahttp://localhost:[0-9]{2,5}\z#', $url) !== 1) {
        bridge_fail(500, 'BRIDGE_PUBLIC_URL invalida');
    }

    return $url;
}

function bridge_redis_prefix(): string
{
    $prefix = getenv('SAML_BRIDGE_REDIS_PREFIX');
    if (! is_string($prefix) || $prefix === '') {
        bridge_fail(500, 'SAML_BRIDGE_REDIS_PREFIX ausente');
    }

    return $prefix;
}

function bridge_redis(): Redis
{
    if (! class_exists(Redis::class)) {
        bridge_fail(500, 'extensao phpredis ausente');
    }

    $prefix = getenv('SAML_BRIDGE_REDIS_PREFIX');
    $host = getenv('REDIS_HOST');
    $port = getenv('REDIS_PORT');
    $database = getenv('REDIS_DB');
    if (! is_string($prefix) || $prefix === '') {
        bridge_fail(500, 'SAML_BRIDGE_REDIS_PREFIX ausente');
    }
    if (
        ! is_string($host) || $host === ''
        || ! is_string($port) || preg_match('/\A[0-9]+\z/', $port) !== 1
        || ! is_string($database) || preg_match('/\A[0-9]+\z/', $database) !== 1
    ) {
        bridge_fail(500, 'variaveis Redis do bridge ausentes');
    }

    try {
        $redis = new Redis();
        $redis->connect($host, (int) $port, 1.5);
        $redis->select((int) $database);
    } catch (Throwable $exception) {
        bridge_fail(500, 'redis: '.$exception->getMessage());
    }

    return $redis;
}

/**
 * @param  array{state: string, attributes: array<string, mixed>, iat: int}  $payload
 */
function bridge_store(string $code, array $payload): void
{
    $stored = bridge_redis()->set(
        bridge_redis_prefix().BRIDGE_KEY_PREFIX.$code,
        json_encode($payload, JSON_THROW_ON_ERROR),
        ['ex' => BRIDGE_CODE_TTL_SECONDS],
    );

    if ($stored !== true) {
        bridge_fail(500, 'falha ao gravar o codigo SAML');
    }
}
