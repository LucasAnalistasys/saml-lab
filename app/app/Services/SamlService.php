<?php

namespace App\Services;

use Illuminate\Support\Str;
use RuntimeException;

class SamlService
{
    public const STATE_KEY = 'saml_state';

    public function issueState(): string
    {
        $state = Str::random(40);
        session([self::STATE_KEY => $state]);

        return $state;
    }

    public function loginUrl(string $state): string
    {
        return url('/sp-bridge/login.php?'.http_build_query(['state' => $state]));
    }

    public function logoutUrl(): string
    {
        return url('/sp-bridge/logout.php');
    }

    /**
     * @return array{state: string, attributes: array<string, list<string>>, iat: int}|null
     */
    public function pull(string $code): ?array
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $code) !== 1) {
            return null;
        }

        $raw = $this->take($code);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $payload = json_decode($raw, true);
        if (
            ! is_array($payload)
            || ! is_string($payload['state'] ?? null)
            || ! is_array($payload['attributes'] ?? null)
        ) {
            return null;
        }

        /** @var array{state: string, attributes: array<string, list<string>>, iat: int} $payload */
        return $payload;
    }

    /**
     * phpredis próprio, sem OPT_PREFIX. O prefixo do Laravel não entra na chave.
     */
    private function take(string $code): mixed
    {
        $prefix = config('saml.bridge_redis_prefix');
        if (! is_string($prefix) || $prefix === '') {
            throw new RuntimeException('SAML_BRIDGE_REDIS_PREFIX ausente.');
        }

        $redis = new \Redis();
        $redis->connect(
            (string) config('database.redis.default.host'),
            (int) config('database.redis.default.port'),
            1.5,
        );
        $password = config('database.redis.default.password');
        if (is_string($password) && $password !== '' && $password !== 'null') {
            $redis->auth($password);
        }
        $redis->select((int) config('database.redis.default.database'));

        try {
            return $redis->getDel($prefix.'saml_bridge:'.$code);
        } finally {
            $redis->close();
        }
    }
}
